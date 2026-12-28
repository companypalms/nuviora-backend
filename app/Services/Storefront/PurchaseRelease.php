<?php

namespace App\Services\Storefront;

use App\Constants\OrderStatus;
use App\Jobs\SendStorefrontEvent;
use App\Models\StorefrontOrder;
use App\Services\Orders\DeliveryCase;
use Illuminate\Support\Facades\DB;

/**
 * El Purchase espera a que el pago esté validado (dueño, 28/12/2026). Vale para el pedido del formulario que pagó por adelantado
 * con pago móvil, y para el que pidió ayuda porque no pudo subir su comprobante (todavía no ha pagado): storefront_orders.
 * purchase_receipt = waiting. Sale una sola vez, por la cola y solo por la API, cuando:
 * - su pago queda bien (los comprobantes «Verificado» o aprobados: PrepaidMessages::state), en la vuelta de cada minuto; o
 * - la agencia lo entregó (StorefrontDelivered), por si nadie validó el comprobante.
 * Cancelado o rechazado, no sale; si se reabre y se valida, sí. Si Meta falló al recibirla, se vuelve a intentar (RETRY_DAYS).
 */
final class PurchaseRelease
{
    public const WAITING = 'waiting';
    public const RELEASED = 'released';
    private const DEAD = [OrderStatus::CANCELADO, OrderStatus::RECHAZADO];

    /** Hasta cuándo se mira si ya se validó: como el pedido que espera stock. */
    private const DAYS = PrepaidMessages::STOCK_DAYS;

    /** La que Meta no recibió se vuelve a mandar mientras se pueda con la hora del pedido (6 días), cada 10 minutos como mucho. */
    private const RETRY_DAYS = 6;
    private const RETRY_MINUTES = 10;

    /**
     * Con qué entra el pedido. Sin píxel o clave no se podría mandar después: el que pagó sale al pedir, como antes. El que pidió
     * ayuda no ha pagado: espera siempre (sin clave, su compra no sale nunca, que es mejor que contarla sin pago).
     *
     * @param array $settings las de la tienda del pedido
     */
    public static function initial(string $payment, bool $help, array $settings): ?string
    {
        if ($help) {
            return self::WAITING;
        }

        return $payment === StorefrontOrder::PREPAID && ReceiptGate::on() && $settings['pixel_id'] !== '' && StorefrontCatalog::capiToken($settings) !== null
            ? self::WAITING : null;
    }

    /** Los que ya se validaron: su Purchase, a la cola. Devuelve cuántos. */
    public static function run(bool $dryRun = false): int
    {
        $n = 0;
        $fronts = StorefrontOrder::with('order.status')->where('purchase_receipt', self::WAITING)->whereNotNull('order_id')
            ->where('created_at', '>=', now()->subDays(self::DAYS))->orderBy('id')->get();
        foreach ($fronts as $front) {
            // uno que falle no frena a los demás
            $n += rescue(fn () => self::validated($front) && ($dryRun || self::release($front)), false) ? 1 : 0;
        }
        if (!$dryRun) {
            self::retry();
        }

        return $n;
    }

    /** ¿Pagó y su pago está validado? */
    private static function validated(StorefrontOrder $front): bool
    {
        $order = $front->order;

        return $order !== null && !in_array($order->status?->description, self::DEAD, true)
            && ($order->prepaid_at !== null || ($front->payment === StorefrontOrder::ADVISOR && self::paidDigital((int) $order->id, (float) $order->current_total_price)))
            && PrepaidMessages::state((int) $order->id) === 'ok';
    }

    /**
     * El que pidió ayuda y pagó después: a domicilio no queda «Ya pagó» (solo las encomiendas), así que se mira si sus pagos que no
     * son en efectivo cubren el total.
     */
    private static function paidDigital(int $orderId, float $total): bool
    {
        return $total > 0 && (float) DB::table('order_payments')->where('order_id', $orderId)->whereNotIn('method', DeliveryCase::CASH)->sum('amount') + 0.005 >= $total;
    }

    /** Las que ya salieron y Meta no recibió (estuvo caída más que los 3 intentos): otra vez, con el mismo número de evento. */
    private static function retry(): void
    {
        $fronts = StorefrontOrder::with('order.status')->where('purchase_receipt', self::RELEASED)->where('capi_status', 'failed')
            ->where('created_at', '>=', now()->subDays(self::RETRY_DAYS))->where('updated_at', '<', now()->subMinutes(self::RETRY_MINUTES))->get();
        foreach ($fronts as $front) {
            if (!in_array($front->order?->status?->description, self::DEAD, true)) {
                $front->touch();
                rescue(fn () => self::queue($front));
            }
        }
    }

    /** Manda el Purchase de un pedido que esperaba. Dos a la vez (la vuelta y la entrega): solo una lo manda. */
    public static function release(StorefrontOrder $front): bool
    {
        $settings = StorefrontCatalog::settingsForOrder($front);
        if ($settings['pixel_id'] === '' || StorefrontCatalog::capiToken($settings) === null) {
            return false; // sin el píxel o la clave de su tienda: sigue esperando
        }
        if (StorefrontOrder::whereKey($front->id)->where('purchase_receipt', self::WAITING)->update(['purchase_receipt' => self::RELEASED]) !== 1) {
            return false;
        }
        try {
            self::queue($front);
        } catch (\Throwable $e) {
            StorefrontOrder::whereKey($front->id)->update(['purchase_receipt' => self::WAITING]); // no quedó en la cola: en la otra vuelta
            report($e);

            return false;
        }

        return true;
    }

    private static function queue(StorefrontOrder $front): void
    {
        SendStorefrontEvent::dispatch($front->id, MetaCapi::PURCHASE, StorefrontRules::deliveredTime($front->created_at?->timestamp ?? time(), time()))->afterCommit();
    }
}

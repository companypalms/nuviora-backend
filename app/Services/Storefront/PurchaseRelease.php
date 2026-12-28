<?php

namespace App\Services\Storefront;

use App\Constants\OrderStatus;
use App\Jobs\SendStorefrontEvent;
use App\Models\StorefrontOrder;

/**
 * El Purchase espera a que el pago esté validado (dueño, 28/12/2026). Vale para el pedido del formulario que pagó por adelantado
 * con pago móvil, y para el que pidió ayuda porque no pudo subir su comprobante (todavía no ha pagado): storefront_orders.
 * purchase_receipt = waiting. Sale una sola vez, por la cola y solo por la API, cuando:
 * - su pago queda bien (los comprobantes «Verificado» o aprobados: PrepaidMessages::state), en la vuelta de cada minuto; o
 * - la agencia lo entregó (StorefrontDelivered), por si nadie validó el comprobante.
 * Cancelado o rechazado, no sale; si se reabre y se valida, sí.
 */
final class PurchaseRelease
{
    public const WAITING = 'waiting';
    public const RELEASED = 'released';

    /** Hasta cuándo se mira si ya se validó: como el pedido que espera stock. */
    private const DAYS = PrepaidMessages::STOCK_DAYS;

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
            $order = $front->order;
            if (!$order?->prepaid_at || in_array($order->status?->description, [OrderStatus::CANCELADO, OrderStatus::RECHAZADO], true)
                || PrepaidMessages::state((int) $order->id) !== 'ok') {
                continue;
            }
            $n += $dryRun || self::release($front) ? 1 : 0;
        }

        return $n;
    }

    /** Manda el Purchase de un pedido que esperaba. Dos a la vez (la vuelta y la entrega): solo una lo manda. */
    public static function release(StorefrontOrder $front): bool
    {
        if (StorefrontCatalog::capiToken(StorefrontCatalog::settingsForOrder($front)) === null) {
            return false; // sin la clave de su tienda: sigue esperando
        }
        if (StorefrontOrder::whereKey($front->id)->where('purchase_receipt', self::WAITING)->update(['purchase_receipt' => self::RELEASED]) !== 1) {
            return false;
        }
        SendStorefrontEvent::dispatch($front->id, MetaCapi::PURCHASE, StorefrontRules::deliveredTime($front->created_at?->timestamp ?? time(), time()))->afterCommit();

        return true;
    }
}

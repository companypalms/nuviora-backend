<?php

namespace App\Services\Storefront;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\StorefrontOrder;

/**
 * `.168`: lo que ve la vendedora de un pedido pagado por adelantado en el formulario de la tienda: que ya pagó (no se le
 * cobra) y cómo va su pago: validando, validado (y si ya se le avisó por WhatsApp o tiene que escribirle ella), o con un
 * problema en el comprobante.
 *
 * `.223`: si pagó con una tasa que se aleja más de 5 % de la Binance del sistema, "Revisar pago" (rate, o rate_manual con la
 * revisión automática apagada), también antes de "escríbele que ya confirmamos". Y si se valida cuando ya pasaron los 3 días
 * en que el sistema le escribe (por ejemplo, aprobado tarde), "escríbele que ya confirmamos" en vez de "en unos minutos le llega".
 * Lo mismo si se valida con el pedido ya entregado (dueño, 14/12): el sistema ya no le manda el "ya confirmamos".
 */
final class PrepaidState
{
    /** @return ?array{at: string, state: string, confirm_sent_at: ?string, source: string, location_missing?: bool} */
    public static function of(Order $order): ?array
    {
        if (!$order->prepaid_at) {
            return null;
        }
        $front = StorefrontOrder::where('order_id', $order->id)->first(['payment', 'confirm_status', 'confirm_sent_at', 'created_at']);
        $receipt = PrepaidMessages::state($order->id);
        // .173: la encomienda que cobró la vendedora (no fue el pago móvil del formulario): el sistema no le escribe al cliente
        if ($front?->payment !== StorefrontOrder::PREPAID) {
            return ['at' => $order->prepaid_at->toDateTimeString(), 'state' => $receipt === 'review' ? 'review' : 'registered',
                'confirm_sent_at' => null, 'source' => 'seller'];
        }
        $hold = self::rateHold($order->id) !== null; // .223
        $state = match (true) {
            $front?->confirm_status === 'sent' => 'confirmed',  // ya se le avisó por WhatsApp
            $hold && $receipt === 'manual' => 'rate_manual',    // .223: la tasa se alejó y la revisión automática está apagada
            $hold && $receipt !== 'ok' => 'rate',               // .223: la tasa se alejó: lo revisa administración en «Por aprobar»
            $front?->confirm_status === 'seller', $receipt === 'manual' => 'seller', // validado sin poder avisarle, o sin revisión automática
            $receipt === 'review' => 'review',                  // el comprobante tiene un problema
            // .223: validado (p. ej., aprobado tarde) cuando ya pasaron los días en que el sistema le escribe, o con el pedido ya
            // entregado (dueño, 14/12: ahí el sistema no le escribe, "ya tiene su producto"): se lo confirma ella
            $receipt === 'ok' && ($front?->created_at?->lt(now()->subDays(PrepaidMessages::DAYS))
                || $order->status?->description === OrderStatus::ENTREGADO) => 'seller',
            $receipt === 'ok' => 'validated',                   // validado: el aviso sale en unos minutos
            default => 'validating',
        };

        return ['at' => $order->prepaid_at->toDateTimeString(), 'state' => $state, 'confirm_sent_at' => $front?->confirm_sent_at?->toDateTimeString(),
            'source' => 'form', 'location_missing' => PrepaidMessages::locationMissing($order)]; // .182
    }

    /**
     * `.223` (dueño, 14/12: "si la tasa de la tienda se aleja >5 % de Binance → «Revisar pago», sin confirmación automática"):
     * el pedido del formulario que pagó por adelantado con una tasa que se aleja más de 5 % de la Binance del sistema (o sin
     * ella), mientras algún pago en bolívares siga a esa tasa (si lo volvieron a anotar con otra, manda la comparación del
     * monto). La regla en un solo lugar: la usan ReceiptChecker, PrepaidMessages, of() y "Formulario de la tienda".
     */
    public static function rateHold(int $orderId): ?StorefrontOrder
    {
        $front = StorefrontOrder::where('order_id', $orderId)->where('payment', StorefrontOrder::PREPAID)->first(['id', 'order_id', 'rate', 'system_rate', 'total_usd']);
        if (!$front || !StorefrontRules::rateOff($front->rate, $front->system_rate)) {
            return null;
        }
        // sin tasa (el sistema no tenía y la landing no mandó la suya), el pago también quedó sin tasa
        $still = OrderPayment::where('order_id', $orderId)->whereIn('method', ['PAGOMOVIL', 'TRANSFERENCIA_BANCARIA_BOLIVARES'])->pluck('rate')
            ->contains(fn ($r) => $front->rate === null ? $r === null : ($r !== null && abs((float) $r - (float) $front->rate) < 0.0001));

        return $still ? $front : null;
    }
}

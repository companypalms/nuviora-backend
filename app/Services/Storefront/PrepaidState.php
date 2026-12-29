<?php

namespace App\Services\Storefront;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderPayment;
use App\Models\ReceiptCheck;
use App\Models\StorefrontOrder;
use App\Services\Payments\UndeliveredRefunds;

/**
 * `.168`: lo que ve la vendedora de un pedido pagado por adelantado en el formulario de la tienda: que ya pagó (no se le
 * cobra) y cómo va su pago: validando, validado (y si ya se le avisó por WhatsApp o tiene que escribirle ella), o con un
 * problema en el comprobante.
 *
 * `.223`: si pagó con una tasa que se aleja más de 5 % de la Binance del sistema, "Revisar pago" (rate, o rate_manual con la
 * revisión automática apagada), también antes de "escríbele que ya confirmamos". Y si se valida cuando ya pasaron los 3 días
 * en que el sistema le escribe (por ejemplo, aprobado tarde), "escríbele que ya confirmamos" en vez de "en unos minutos le llega".
 * Lo mismo si se valida con el pedido ya entregado (dueño, 14/12): el sistema ya no le manda el "ya confirmamos".
 *
 * `.286` (dueño, 23/12/2026, «Sí, apruebo la ficha»): si no hay stock, el recuadro lo dice: no_stock (el sistema le escribe solo
 * cuando llegue), no_stock_sent (ya se le dijo «preparamos tu envío») y no_stock_seller (le escribe la vendedora).
 *
 * `.234` (dueño, 14/12/2026: «Que no se entregue sin mi aprobación»; 15/12/2026: «Solo yo… soy el único que tiene ese
 * poder»): con la tasa rara, el pedido no se marca «Entregado» hasta que el Admin apruebe el pago (needsRateApproval,
 * deliveryHold). Ya entregado y sin problema en el comprobante: «delivered» («no hace falta escribirle»).
 */
final class PrepaidState
{
    /**
     * Dueño, 23/12/2026 (devolver lo pagado): lo mismo que of(), y en un «Cancelado» o «Rechazado», cuánto se le devolvió (solo a quien lo
     * ve). El panel no muestra ahí los textos de of() («en unos minutos le llega», «NO COBRAR»), pero los guarda por si se reabre.
     */
    public static function forViewer(Order $order, ?\App\Models\User $user): ?array
    {
        $box = self::of($order);
        if ($box === null || !UndeliveredRefunds::applies($order)) {
            return $box;
        }

        return $box + ['refunded_usd' => UndeliveredRefunds::visibleTo($user) ? round((float) UndeliveredRefunds::live((int) $order->id)->sum('amount_usd'), 2) : 0.0];
    }

    /** @return ?array{at: string, state: string, confirm_sent_at: ?string, source: string, location_missing?: bool, receipt_missing?: bool} */
    public static function of(Order $order): ?array
    {
        // Dueño, 28/12/2026: sin comprobante no dice «NO COBRAR», dice «Falta el comprobante» (también la encomienda que todavía no
        // tiene la marca, con los pagos anotados completos)
        $missing = $order->payment_receipt_missing;
        $box = self::box($order);
        if ($missing) {
            $box ??= ['at' => null, 'state' => 'registered', 'confirm_sent_at' => null, 'source' => 'seller'];
        }

        return $box === null ? null : $box + ['receipt_missing' => $missing];
    }

    private static function box(Order $order): ?array
    {
        if (!$order->prepaid_at) {
            return null;
        }
        $front = StorefrontOrder::where('order_id', $order->id)->first(['payment', 'confirm_status', 'confirm_sent_at', 'created_at']);
        $receipt = PrepaidMessages::state($order->id);
        // .173: la encomienda que cobró la vendedora (no fue el pago móvil del formulario): el sistema no le escribe al cliente
        if ($front?->payment !== StorefrontOrder::PREPAID) {
            // .286: sin stock, le escribe ella (ya entregado, short() da false: su pieza salió)
            return ['at' => $order->prepaid_at->toDateTimeString(), 'state' => match (true) {
                $receipt === 'review' => 'review',
                $order->status?->description !== OrderStatus::ENTREGADO && PrepaidMessages::short($order) => 'no_stock_seller',
                default => 'registered',
            },
                'confirm_sent_at' => null, 'source' => 'seller'];
        }
        // .223; .234: mientras el Admin no apruebe el pago (volver a guardar los pagos ya no lo suelta)
        $holdFront = self::needsRateApproval((int) $order->id);
        $hold = $holdFront !== null;
        $delivered = $order->status?->description === OrderStatus::ENTREGADO;
        // .286: sin stock; el que ya lo esperó tiene hasta STOCK_DAYS para que el sistema le escriba solo
        $short = !$delivered && in_array($receipt, ['ok', 'manual'], true) && PrepaidMessages::short($order);
        $waited = $front?->confirm_status === null && $front?->created_at?->gte(now()->subDays(PrepaidMessages::STOCK_DAYS))
            && (($short && ($front->created_at->gte(now()->subDays(PrepaidMessages::DAYS)) || $order->status?->description === OrderStatus::SIN_STOCK))
                || OrderActivityLog::where('order_id', $order->id)->where('action', PrepaidMessages::NO_STOCK)->exists());
        $state = match (true) {
            $short && $front?->confirm_status === 'sent' => 'no_stock_sent',
            $front?->confirm_status === 'sent' => 'confirmed',  // ya se le avisó por WhatsApp
            // .223: la tasa se alejó: la aprueba el Admin («Aprobar el pago»). .234: «todavía no se puede marcar Entregado»
            // no vale para uno que la agencia ya entregó antes de esta versión (la .223 no frenaba): ese sigue como «review»
            $hold && !$delivered && $receipt === 'manual' => 'rate_manual', // con la revisión automática apagada
            $hold && !$delivered => 'rate',
            // .234 (el punto 1 que dejó la .223): ya entregado y sin problema en el comprobante: no hace falta escribirle
            $delivered && in_array($receipt, ['ok', 'manual'], true) => 'delivered',
            $short => $receipt === 'ok' && $waited ? 'no_stock' : 'no_stock_seller',
            $front?->confirm_status === 'seller', $receipt === 'manual' => 'seller', // validado sin poder avisarle, o sin revisión automática
            $receipt === 'review' => 'review',                  // el comprobante tiene un problema
            // .223: validado (p. ej., aprobado tarde) cuando ya pasaron los días en que el sistema le escribe: se lo confirma ella
            $receipt === 'ok' && !$waited && $front?->created_at?->lt(now()->subDays(PrepaidMessages::DAYS)) => 'seller',
            $receipt === 'ok' => 'validated',                   // validado: el aviso sale en unos minutos
            default => 'validating',
        };

        return ['at' => $order->prepaid_at->toDateTimeString(), 'state' => $state, 'confirm_sent_at' => $front?->confirm_sent_at?->toDateTimeString(),
            'source' => 'form', 'location_missing' => PrepaidMessages::locationMissing($order), // .182
            // .234: las dos tasas, para «Aprobar el pago» (solo el Admin lo ve)
            'rate_hold' => $holdFront ? ['rate' => $holdFront->rate, 'system_rate' => $holdFront->system_rate,
                'gap_pct' => StorefrontRules::rateGap($holdFront->rate, $holdFront->system_rate), 'text' => self::rateText($holdFront)] : null];
    }

    /**
     * `.234`, la decisión del dueño (14/12/2026: «Que no se entregue sin mi aprobación»): el pedido del formulario que pagó
     * por adelantado con una tasa que se aleja más de 5 % de la Binance del sistema (o sin ella), mientras el Admin no apruebe
     * su pago. Mira las tasas que guardó el formulario (storefront_orders), no las de los pagos: volver a guardar los pagos con
     * la tasa de hoy no lo suelta. Los pedidos de antes de la `.223` no se comparan.
     */
    public static function needsRateApproval(int $orderId): ?StorefrontOrder
    {
        $front = StorefrontOrder::where('order_id', $orderId)->where('payment', StorefrontOrder::PREPAID)->first();
        if (!$front || !StorefrontRules::rateOff($front->rate, $front->system_rate) || self::rateApproved($orderId, $front)) {
            return null;
        }

        return $front;
    }

    /**
     * `.234`: el pago con la tasa rara ya se aprobó: el Admin tocó «Aprobar el pago» (rate_approved_at), o alguien aprobó a
     * mano un comprobante del pedido (lo que ya valía en la `.223`; desde esta versión, con la tasa rara, solo el Admin puede).
     */
    public static function rateApproved(int $orderId, ?StorefrontOrder $front = null): bool
    {
        $front ??= StorefrontOrder::where('order_id', $orderId)->first();
        if ($front?->rate_approved_at) {
            return true;
        }

        return ReceiptCheck::where('order_id', $orderId)->whereNotNull('reviewed_at')->exists();
    }

    /**
     * `.234`: lo que frena «Entregado» por la tasa rara, en los tres modos de la revisión y para todos los roles (también
     * el Admin), o null. P2 (dueño, 15/12/2026: «no se puede marcar entregado si no está bien el comprobante»): solo
     * «Entregado»; «Asignar a agencia» sigue. Un cambio o una devolución nunca.
     *
     * Revisión de la .234 (15/12/2026): el texto depende de quién lo lee ($role; null = el del Admin). Solo el Admin tiene
     * «Aprobar el pago»; el repartidor y la agencia, en la puerta del cliente, leen qué hacer en palabras simples (sin las dos
     * tasas ni el recuadro, que la app del repartidor no tiene): no entregar («Que no se entregue sin mi aprobación»), avisar y
     * volver a marcar «Entregado» cuando lo aprueben.
     */
    public static function deliveryHold(Order $order, ?string $role = null): ?string
    {
        if ($order->is_return || $order->is_exchange || !$order->prepaid_at) {
            return null;
        }
        $front = self::needsRateApproval((int) $order->id);
        if (!$front) {
            return null;
        }

        return match (true) {
            $role === null || $role === 'Admin' => 'No se puede entregar todavía: ' . self::rateText($front)
                . ' Solo el Admin aprueba ese pago («Aprobar el pago», en el recuadro «YA PAGÓ POR ADELANTADO» del pedido).',
            in_array($role, ['Repartidor', 'Agencia'], true) => 'No se puede entregar todavía: el cliente pagó por adelantado con otra tasa y ese pago lo'
                . ' tiene que aprobar el Admin. No entregues el producto: avísale a la vendedora o al Admin y, cuando lo aprueben, vuelve a marcar «Entregado».',
            default => 'No se puede entregar todavía: ' . self::rateText($front)
                . ' Ese pago lo tiene que aprobar el Admin: avísale y, cuando lo apruebe, vuelve a marcar «Entregado».',
        };
    }

    /** «el cliente pagó con la tasa de la tienda (Bs 300,00), un 25 % lejos de la Binance del sistema (Bs 400,00).» */
    public static function rateText(StorefrontOrder $front): string
    {
        $bs = fn (float $n) => 'Bs ' . number_format($n, 2, ',', '.');
        if ($front->system_rate === null || $front->system_rate <= 0) {
            return $front->rate === null || $front->rate <= 0
                ? 'el sistema no tenía la tasa Binance del día y la tienda no mandó la suya: no se sabe cuántos Bs tenía que pagar el cliente.'
                : 'el sistema no tenía la tasa Binance del día, así que no se pudo comparar la tasa de la tienda (' . $bs($front->rate) . ').';
        }
        if ($front->rate === null) {
            return 'la tienda no mandó su tasa, así que no se pudo comparar con la Binance del sistema (' . $bs($front->system_rate) . ').';
        }
        $gap = abs((float) StorefrontRules::rateGap($front->rate, $front->system_rate));

        return 'el cliente pagó con la tasa de la tienda (' . $bs($front->rate) . '), un ' . str_replace(',0', '', number_format($gap, 1, ',', '.'))
            . ' % lejos de la Binance del sistema (' . $bs($front->system_rate) . ').';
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

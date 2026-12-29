<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\StorefrontOrder;
use App\Services\Storefront\PrepaidMessages;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;

/**
 * `.173` (dueño, 2026-11-21: "tenemos que cambiar todo el flujo de n8n dependiendo de cómo paga el cliente y cómo va a
 * recibir"): el caso de cada pedido, para que n8n le mande a cada uno lo suyo. Una encomienda siempre se paga antes: con el
 * pago móvil del formulario, o con la asesora (la vendedora registra el pago y queda "✅ Ya pagó" sola). La guía es una foto
 * que sube la agencia que lleva el paquete a la oficina (en la logística propia, la operadora); sin ella no se entrega.
 */
final class DeliveryCase
{
    public const HOME_COD = 'domicilio_al_recibir';
    public const HOME_PAID = 'domicilio_pagado';
    public const COURIER_PAID = 'encomienda_pagada';
    public const COURIER_UNPAID = 'encomienda_por_pagar';

    /** Quienes suben la foto de la guía: la agencia, la operadora de la logística propia y la vendedora, su líder o administración. */
    public const GUIDE_UPLOADERS = ['Agencia', 'Operador logístico', 'Vendedor', 'Gerente', 'Admin', 'Master'];

    public const GUIDE_MISSING = 'Falta la foto de la guía de la encomienda. La sube la agencia en el pedido (en la logística propia, la operadora en la Torre de control).';

    public static function of(bool $courier, bool $paid): string
    {
        return match (true) {
            $courier && $paid => self::COURIER_PAID,
            $courier => self::COURIER_UNPAID,
            $paid => self::HOME_PAID,
            default => self::HOME_COD,
        };
    }

    /** Lo que lee n8n de un pedido (check-window): su caso, si se cobra al entregar y los datos de la encomienda. */
    public static function forOrder(Order $order): array
    {
        $courier = (bool) $order->courier_shipment;
        $paid = $order->prepaid_at !== null;

        return [
            'case' => self::of($courier, $paid),
            'delivery' => $courier ? 'encomienda' : 'domicilio',
            'paid' => $paid,
            'collect_on_delivery' => !$courier && !$paid,
            'courier' => $courier ? [
                'company' => $order->courier_company,
                'office' => $order->courier_office,
                'recipient_name' => $order->courier_recipient_name,
                'recipient_id_number' => $order->courier_recipient_id_number,
                // n8n se la manda al cliente: el link vence a los 7 días
                'guide_photo_url' => self::guidePhotoUrl($order, 7 * 24),
                'guide_at' => $order->courier_guide_at?->toDateTimeString(),
            ] : null,
        ];
    }

    /** El link de la foto de la guía (firmado, como los comprobantes), o null si todavía no la tiene. */
    public static function guidePhotoUrl(Order $order, int $hours = 12): ?string
    {
        return $order->courier_guide_photo
            ? URL::temporarySignedRoute('courier.guide', now()->addHours($hours), ['order' => $order->id])
            : null;
    }

    /** Por qué no puede pasar a Entregado: una encomienda sin la foto de su guía (dueño, 21/11). Null si puede. */
    public static function deliveryBlock(bool $courier, ?string $photo): ?string
    {
        return $courier && !$photo ? self::GUIDE_MISSING : null;
    }

    /**
     * Si los pagos que se registraron dejan la encomienda "Ya pagó" (true), se lo quitan (false) o no cambian nada (null).
     * Dueño, 28/12/2026 («si ya pago debe aparecer en comprobante de pago de una vez en la orden, sino no ha pagado nada»): además de
     * cubrir el total, tiene que haber un comprobante subido (no espera a que se apruebe).
     * Solo en encomiendas (dueño, 21/11: "sí, solo"); el pago por adelantado del formulario no se quita aquí (a domicilio y pasado a efectivo: syncFormPrepaid).
     */
    public static function prepaidByPayments(bool $courier, bool $prepaid, bool $fromForm, float $paid, float $total, bool $hasReceipt = true): ?bool
    {
        if (!$courier || $fromForm) {
            return null;
        }
        $covers = $hasReceipt && self::covers($paid, $total);

        return match (true) {
            $covers && !$prepaid => true,
            !$covers && $prepaid => false,
            default => null,
        };
    }

    private const FINISHED = [OrderStatus::ENTREGADO, OrderStatus::CANCELADO, OrderStatus::RECHAZADO];

    private static function covers(float $paid, float $total): bool
    {
        return $total > 0 && $paid + 0.005 >= $total;
    }

    /** La encomienda con los pagos anotados que cubren el total, tenga o no el comprobante: el cierre no la cancela. */
    public static function courierPaymentsCover(Order $order): bool
    {
        return $order->courier_shipment && !$order->is_return && !$order->is_exchange
            && self::covers((float) ($order->relationLoaded('payments') ? $order->payments->sum('amount') : $order->payments()->sum('amount')),
                (float) $order->current_total_price);
    }

    /**
     * Lo mismo, en una consulta de pedidos: los «Ya pagó» y las encomiendas con los pagos anotados completos a las que les falta el
     * comprobante. Para lo que no depende de que el pago esté comprobado: «Tu día», el aviso de «Sin Stock» y su cuenta de pago móvil.
     */
    public static function wherePaidOrNoted($query)
    {
        // sin nulos en la cuenta, para poder usarla también negada (PaymentAccounts)
        return $query->where(fn ($q) => $q->whereNotNull('orders.prepaid_at')->orWhereRaw('(coalesce(orders.courier_shipment, 0) = 1'
            . ' and coalesce(orders.is_return, 0) = 0 and coalesce(orders.is_exchange, 0) = 0 and coalesce(orders.current_total_price, 0) > 0'
            . ' and (select coalesce(sum(op.amount), 0) from order_payments op where op.order_id = orders.id) + 0.005 >= coalesce(orders.current_total_price, 0))'));
    }

    /**
     * Si tiene un comprobante del pago. En una encomienda vale también la foto que el cliente mandó al reenviar el formulario
     * (solo está en la galería): la vendedora no la puede volver a subir, porque la misma foto no se guarda dos veces.
     */
    public static function hasReceipt(Order $order): bool
    {
        return (bool) $order->payment_receipt || ($order->courier_shipment
            && ($order->relationLoaded('paymentReceipts') ? $order->paymentReceipts->isNotEmpty() : $order->paymentReceipts()->exists()));
    }

    /**
     * «Falta el comprobante» (dueño, 28/12/2026): el pedido dice que está pagado (la marca «Ya pagó», o una encomienda con los pagos
     * anotados completos) y no tiene ningún comprobante. Solo avisa, no frena. Va en cada pedido (Order::payment_receipt_missing): es la
     * misma respuesta para el tablero, la ventana, el resumen de la agencia y la app. Terminado el pedido, ya no aplica.
     */
    public static function receiptMissing(Order $order): bool
    {
        // un pedido leído con pocas columnas (sin la del comprobante) no puede decir que falta
        if (!array_key_exists('payment_receipt', $order->getAttributes()) || $order->payment_receipt || $order->is_return || $order->is_exchange
            || (!$order->prepaid_at && !$order->courier_shipment)) {
            return false;
        }

        return ($order->prepaid_at || self::courierPaymentsCover($order)) && !self::hasReceipt($order)
            && !in_array($order->status?->description, self::FINISHED, true);
    }

    /** Después de guardar los pagos, o de subir o borrar un comprobante: la encomienda pagada completa queda "Ya pagó" (o deja de estarlo). */
    public static function syncPrepaid(Order $order, float $paid): ?bool
    {
        $fromForm = $order->prepaid_at !== null
            && StorefrontOrder::where('order_id', $order->id)->where('payment', StorefrontOrder::PREPAID)->exists();
        $change = self::prepaidByPayments((bool) $order->courier_shipment, $order->prepaid_at !== null, $fromForm, $paid,
            (float) $order->current_total_price, $order->courier_shipment && (self::hasReceipt($order)
                // a uno ya terminado no se le quita la marca por falta de foto: cambiaría lo que cuentan las métricas
                || ($order->prepaid_at && in_array($order->status?->description, self::FINISHED, true))));
        if ($change === null) {
            return null;
        }
        $order->forceFill(['prepaid_at' => $change ? now() : null])->save();
        OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => 'courier_prepaid',
            'description' => match (true) {
                $change => 'La encomienda quedó pagada completa y con su comprobante: «✅ Ya pagó» (la agencia no cobra).',
                self::covers($paid, (float) $order->current_total_price) => 'La encomienda no tiene comprobante del pago: se quitó «Ya pagó».',
                default => 'Los pagos ya no cubren el total de la encomienda: se quitó «Ya pagó».',
            }]);

        return $change;
    }

    /**
     * Dueño, 23/12/2026: «Una encomienda no debería poder ser pagada en efectivo. Solamente se puede pagar con dinero digital».
     * Zelle no está: hoy no lo tenemos activo («no lo tomes en cuenta»). El día que se active, se agrega aquí y en su gemela del
     * panel (courierMethods.ts).
     */
    public const COURIER_METHODS = ['PAGOMOVIL', 'TRANSFERENCIA_BANCARIA_BOLIVARES', 'BINANCE', 'ZINLI', 'PAYPAL'];

    /** Los nombres de los métodos de estos pagos que una encomienda no acepta (vacío: todo bien). @return list<string> */
    public static function notForCourier(iterable $payments): array
    {
        return collect($payments)->map(fn ($p) => (string) data_get($p, 'method'))->reject(fn ($m) => in_array($m, self::COURIER_METHODS, true))
            ->unique()->map(fn ($m) => \App\Services\Payments\ReceiptChecker::PAYMENT_LABEL[$m] ?? $m)->values()->all();
    }

    /** Por qué no se guardan estos pagos en una encomienda, o null. */
    public static function courierPaymentBlock(iterable $payments): ?string
    {
        $bad = self::notForCourier($payments);

        return $bad === [] ? null : 'Una encomienda se paga antes de salir y solo con dinero digital: pago móvil, transferencia, Binance, Zinli o PayPal. No acepta: '
            . implode(', ', $bad) . '.';
    }

    /** Los pagos en billetes: con todos así, el pedido lo cobra quien entrega. */
    public const CASH = ['DOLARES_EFECTIVO', 'BOLIVARES_EFECTIVO', 'EUROS_EFECTIVO'];

    /** El historial: el pedido del formulario dejó de estar «Ya pagó» porque pasó a efectivo. */
    public const FORM_PREPAID_OFF = 'form_prepaid_removed';

    public const FORM_PREPAID_ON = 'form_prepaid_restored';

    /**
     * Dueño, 23/12/2026 («Sí, quítala»): un pedido del formulario a domicilio, pagado por adelantado, que pasa a efectivo pierde
     * «✅ Ya pagó»: la agencia le cobra al entregar. Antes la marca se quedaba y la app del repartidor decía «NO le cobres»
     * mientras el sistema le anotaba ese efectivo a la agencia.
     * - La marca falta SOLO mientras todos sus pagos sean en billetes: no depende de por dónde pasó antes. Con una parte digital
     *   (mixto) la conserva, como siempre.
     * - Si vuelve a tener un pago digital, la recupera con su hora. Con ella vuelven sus frenos: la tasa rara que solo aprueba el
     *   Admin (PrepaidState) mira prepaid_at, y sin esto «efectivo y otra vez pago móvil» se la saltaba.
     * - Una encomienda no la pierde: se paga antes de salir y en la oficina no se cobra (la regla de syncPrepaid). Si deja de ser
     *   encomienda, se mira otra vez (OrderController::updateCourier).
     *
     * @return ?string lo que se le dice a quien hizo el cambio (null: no cambió nada)
     */
    public static function syncFormPrepaid(Order $order, iterable $payments): ?string
    {
        if ($order->is_return || $order->is_exchange) {
            return null;
        }
        $methods = collect($payments)->map(fn ($p) => data_get($p, 'method'));
        if ($methods->isEmpty()) {
            return null;
        }
        $cash = $methods->every(fn ($m) => in_array($m, self::CASH, true));

        if ($order->prepaid_at !== null) {
            if (!$cash || $order->courier_shipment
                || !StorefrontOrder::where('order_id', $order->id)->where('payment', StorefrontOrder::PREPAID)->exists()) {
                return null;
            }
            $was = $order->prepaid_at->toDateTimeString();
            $order->forceFill(['prepaid_at' => null])->save();
            OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => self::FORM_PREPAID_OFF,
                'description' => 'El pedido pasó a efectivo: se quitó «✅ Ya pagó». La agencia le cobra al cliente al entregar.',
                'properties' => ['prepaid_at' => $was, 'receipt' => PrepaidMessages::state((int) $order->id)]]);

            return 'Se quitó «✅ Ya pagó»: ahora la agencia le cobra al cliente al entregar.';
        }

        if ($cash) {
            return null;
        }
        $last = OrderActivityLog::where('order_id', $order->id)->whereIn('action', [self::FORM_PREPAID_OFF, self::FORM_PREPAID_ON])->latest('id')->first();
        if ($last?->action !== self::FORM_PREPAID_OFF || empty($last->properties['prepaid_at'])) {
            return null;
        }
        $order->forceFill(['prepaid_at' => $last->properties['prepaid_at']])->save();
        OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => self::FORM_PREPAID_ON,
            'description' => 'El pedido ya no es solo en efectivo: quedó otra vez «✅ Ya pagó» (la agencia no cobra).']);

        return 'El pedido quedó otra vez «✅ Ya pagó»: la agencia no cobra.' . (($last->properties['receipt'] ?? null) === 'review'
            ? ' Ojo: su comprobante tenía algo por revisar. Si el cliente todavía no pagó, déjalo en efectivo.' : '');
    }
}

<?php

namespace App\Services\Storefront;

use App\Jobs\SendStorefrontEvent;
use App\Models\Order;
use App\Models\StorefrontOrder;

/**
 * `.168` (dueño, 2026-11-21: "si por el contrario es pago contraentrega o quiere primero hablar con una vendedora, entonces
 * el evento purchase se enviaría a facebook cuando el pedido esté entregado en el sistema"): al pasar a Entregado (por
 * cualquier camino: el panel, el motorizado, la revisión de entrega), el pedido de una campaña "al entregar" manda su
 * Purchase. Una sola vez: un retorno o un cambio no cuentan, y uno que ya lo mandó (pagó por adelantado) no lo repite.
 */
final class StorefrontDelivered
{
    public static function handle(Order $order): void
    {
        if ($order->is_return || $order->is_exchange) {
            return;
        }
        // Sin ninguna clave (la de «Tu tienda» o la de otra), no hay nada que buscar
        $s = StorefrontCatalog::settings();
        if (array_filter([$s['capi_token'], ...array_column($s['stores'], 'capi_token')]) === []) {
            return;
        }
        $front = StorefrontOrder::where('order_id', $order->id)->first();
        if (!$front || ($front->purchase_mode !== 'delivery' && $front->purchase_receipt === null) || $front->capi_status === 'sent') {
            return;
        }
        // El formulario por tienda: la clave de la tienda con la que entró el pedido (sin ella, nada: nunca la de otra)
        if (StorefrontCatalog::capiToken(StorefrontCatalog::settingsForOrder($front, $s)) === null) {
            return;
        }
        // Esperaba a que se validara el pago y ya se entregó: sale ahora
        if ($front->purchase_receipt === PurchaseRelease::WAITING) {
            PurchaseRelease::release($front);

            return;
        }
        $created = $front->created_at?->timestamp ?? time();
        SendStorefrontEvent::dispatch($front->id, MetaCapi::PURCHASE, StorefrontRules::deliveredTime($created, time()))->afterCommit();
    }
}

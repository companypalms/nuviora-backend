<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Orders\OrderStateRules;

/**
 * .222: las reglas del estado de la orden que valen en cualquier guardado con Eloquent (applyStatus, el reparto de
 * agencias, "Cambiar ciudad o agencia", assignAgency, el pase en bloque, "Reasignar Agente" del chat…). Los cambios en
 * bloque con el query builder, como el cierre de la jornada, no pasan por aquí.
 */
class OrderStateObserver
{
    public function updating(Order $order): void
    {
        // pedidos-1: ya se confirmó (tiene received_at): la marca «Día anterior» se borra y el cierre no la cancela
        OrderStateRules::clearClosingMark($order);
        // 23/12/2026 (dueño): un "Nuevo" no recibe vendedora, por ningún camino, mientras su agencia no firme el inventario
        if ($order->isDirty('agent_id') && $order->agent_id && !$order->getOriginal('agent_id')
            && (int) $order->getOriginal('status_id') === (int) OrderStateRules::newStatusId()
            && app(\App\Services\Inventory\InventoryPause::class)->orderStop($order) !== null) {
            $order->agent_id = null;
            $order->status_id = $order->getOriginal('status_id');
            app(\App\Services\Agencies\WorkingHours::class)->holdIfStopped($order);
        }
        // pedidos-6: un "Nuevo" que recibe vendedora pasa a "Asignado a vendedor", donde ella lo ve
        OrderStateRules::sellerLeavesNew($order);
    }
}

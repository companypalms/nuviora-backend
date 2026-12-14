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
        // pedidos-6: un "Nuevo" que recibe vendedora pasa a "Asignado a vendedor", donde ella lo ve
        OrderStateRules::sellerLeavesNew($order);
    }
}

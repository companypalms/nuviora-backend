<?php

namespace App\Observers;

use App\Models\Order;

class OrderTrackingObserver
{
    /**
     * pedidos-8 «Reabrir jornada»: mientras es true, los cambios no dejan fila en la lista de cambios de estado. El cierre de
     * la jornada cambia los pedidos en bloque y no deja fila; deshacerlo tampoco: si la dejara, «Equipo» le contaría otra vez
     * el pedido a la vendedora (SellerKpis: «se lo dieron») y las alarmas y los relojes de las piezas que leen cuándo entró a
     * su estado (HoldRelease, CustodyCases, TheftAlarms) empezarían de nuevo. Lo pone BusinessService::reopenShop.
     */
    public static bool $muted = false;

    /**
     * Handle the Order "created" event.
     */
    public function created(Order $order): void
    {
        \App\Models\OrderTrackingComprehensiveLog::log($order, $order->status_id);
    }

    /**
     * Handle the Order "updated" event.
     */
    public function updated(Order $order): void
    {
        if (self::$muted) {
            return;
        }
        if ($order->wasChanged('status_id') || $order->wasChanged('agent_id')) {
            \App\Models\OrderTrackingComprehensiveLog::log($order, $order->status_id);
        }
    }

    /**
     * Handle the Order "deleted" event.
     */
    public function deleted(Order $order): void
    {
        //
    }

    /**
     * Handle the Order "restored" event.
     */
    public function restored(Order $order): void
    {
        //
    }

    /**
     * Handle the Order "force deleted" event.
     */
    public function forceDeleted(Order $order): void
    {
        //
    }
}

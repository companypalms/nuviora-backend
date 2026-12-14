<?php

namespace App\Services\Orders;

use App\Models\Order;

/**
 * .222 (pedidos-1, dueño 14/12/2026: "Por el momento solo arreglemos esas graves y medianas…"): la marca «Día anterior»
 * (reset_count) es de los pedidos que llegaron al cierre de la jornada sin resolverse y nunca se confirmaron. Un pedido se
 * confirmó cuando tiene received_at: lo pone el paso a "Asignar a agencia" o a "En ruta", y nadie lo borra.
 * - El cierre cancela solo los que tienen la marca y nunca se confirmaron (closingCancels). Antes también cancelaba los
 *   que ya habían ido a la agencia y volvían sin resolverse (de una novedad a "Programado para mas tarde", por ejemplo).
 * - La marca se borra al confirmarse (clearClosingMark, en OrderStateObserver: cualquier camino que guarde con Eloquent).
 *   Los cambios en bloque con el query builder, como el cierre, no pasan por ahí.
 */
final class OrderStateRules
{
    /** El cierre de la jornada lo cancela: ya llegó así a otro cierre y nunca se confirmó. Sirve con un Order o una fila. */
    public static function closingCancels(object $order): bool
    {
        return (int) ($order->reset_count ?? 0) > 0 && empty($order->received_at);
    }

    /** Ya se confirmó: la marca «Día anterior» se borra (no guarda). */
    public static function clearClosingMark(Order $order): void
    {
        if ((int) $order->reset_count > 0 && !empty($order->received_at)) {
            $order->reset_count = 0;
        }
    }
}

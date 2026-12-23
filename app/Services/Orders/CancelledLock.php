<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Payments\UndeliveredRefunds;

/**
 * .241 (pedidos-4; el dueño, 15/12/2026, por el chat, a la pregunta 4 del cruce: «De la 4 estoy de acuerdo con la A»): un
 * pedido «Cancelado» lo saca SOLO el dueño (rol Admin), a cualquier estado, no solo a un Programado. Es la opción (b) del
 * documento del cruce; hasta ahora la rama dejaba al Gerente y al Master sacarlo desde el menú de estados (la (a)).
 *
 * La única excepción: la vendedora del pedido, una vez, a «Llamado 1», si el cliente tocó «Todavía lo quiero» en las 72 horas
 * de la pregunta «¿Te lo entregaron?» (StillWantsReopen).
 *
 * Vale para cada camino por el que una PERSONA cambia el estado de un pedido: el menú de estados (PUT /orders/{id}/status y la
 * lista de GET /orders/{id}/available-statuses), «Postponer Orden» (PostponeRules), «Asignar Repartidor», las aprobaciones
 * viejas de entrega, rechazo y ubicación, y «Escalar a la vendedora» en la torre de la logística propia. Un intento negado se
 * corta antes de guardar nada: no deja historial y n8n no se entera. Lo que hace el sistema solo (el cierre de la jornada, el
 * reparto, el stock, Shopify) no pasa por aquí.
 */
final class CancelledLock
{
    public const MESSAGE = 'Solo el dueño puede sacar un pedido de «Cancelado».';

    /** Si a este usuario el pedido le queda cerrado: está «Cancelado» y no es el Admin (la excepción se mira aparte, con target). */
    public static function locked(?User $user, Order $order): bool
    {
        return self::current($order) === OrderStatus::CANCELADO && $user?->role?->description !== 'Admin';
    }

    /**
     * Por qué este usuario no puede pasar el pedido de «Cancelado» a $target, o null si puede (o si el pedido no está
     * cancelado, o si $target es «Cancelado»: eso no lo saca). A la vendedora que tiene la excepción, el mensaje le dice cómo
     * reabrirlo.
     */
    public static function problem(?User $user, Order $order, string $target): ?string
    {
        // Dueño, 23/12/2026: con el dinero devuelto no se reabre, tampoco un «Rechazado» ni el Admin (se entregaría gratis)
        if ($refunded = UndeliveredRefunds::reopenProblem($order, $target)) {
            return $refunded;
        }
        if ($target === OrderStatus::CANCELADO || !self::locked($user, $order)) {
            return null;
        }
        $reopen = StillWantsReopen::allows($user, $order);
        if ($reopen && $target === StillWantsReopen::TARGET) {
            return null;
        }

        return self::MESSAGE . ($reopen
            ? ' Como el cliente tocó «Todavía lo quiero», tú lo puedes reabrir: pásalo a «' . StillWantsReopen::TARGET . '» en el menú de estados.'
            : '');
    }

    /** El estado del pedido, como lo ve applyStatus: sin estado cuenta como «Nuevo». */
    private static function current(Order $order): string
    {
        return $order->status?->description ?? OrderStatus::NUEVO;
    }
}

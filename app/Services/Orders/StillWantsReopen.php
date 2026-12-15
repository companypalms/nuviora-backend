<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\User;
use App\Services\Clients\DeliveryQuestion;
use App\Support\SchemaCheck;
use Carbon\Carbon;

/**
 * .229 (pedidos-4, la única excepción a «revivir un cancelado, solo el Admin»; pregunta 10 del estudio de la seguridad del
 * inventario y pregunta 58 de trabajo/PENDIENTES.md, con la opción recomendada mientras el dueño contesta, 15/12/2026): la
 * vendedora del pedido puede reabrir un pedido cancelado cuando el cliente tocó «Todavía lo quiero» en la pregunta «¿Te lo
 * entregaron?» (Clients\DeliveryQuestion) y no pasaron las 72 horas desde que se le mandó la pregunta. Lo pasa a «Llamado 1»
 * desde el menú de estados, y desde ahí sigue su flujo (regla 7). Reprogramarlo directo («Postponer Orden» o un «Programado…»)
 * sigue siendo solo del Admin.
 *
 * Cuenta la última pregunta del pedido: si volvió a salir y se canceló otra vez, la «Todavía lo quiero» de la salida anterior ya
 * no vale. Sin la tabla de la pregunta (el código antes que su migración) no hay excepción.
 */
final class StillWantsReopen
{
    public const TARGET = OrderStatus::LLAMADO_1;

    /** La última pregunta del pedido cancelado, si el cliente tocó «Todavía lo quiero» y la pregunta salió hace 72 horas o menos. */
    public static function check(Order $order): ?DeliveryCheck
    {
        if ($order->status?->description !== OrderStatus::CANCELADO || !SchemaCheck::hasTable('delivery_checks')) {
            return null;
        }
        $check = DeliveryCheck::where('order_id', $order->id)->latest('id')->first();

        return $check && $check->answer === 'wants' && $check->sent_at
            && $check->sent_at->gte(now()->subHours(DeliveryQuestion::LINK_HOURS)) ? $check : null;
    }

    /** Hasta cuándo se puede reabrir (las 72 horas de la pregunta), o null si hoy no se puede. */
    public static function until(Order $order): ?Carbon
    {
        return self::check($order)?->sent_at?->copy()->addHours(DeliveryQuestion::LINK_HOURS);
    }

    /** Si este usuario (la vendedora del pedido) lo puede pasar de «Cancelado» a «Llamado 1». */
    public static function allows(?User $user, Order $order): bool
    {
        return $user !== null && $user->role?->description === 'Vendedor' && (int) $order->agent_id === (int) $user->id
            && self::check($order) !== null;
    }
}

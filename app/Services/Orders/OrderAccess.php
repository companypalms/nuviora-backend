<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\User;

/**
 * Quién puede ver o tocar un pedido. Es la misma regla de las listas de pedidos (OrderController@index):
 *  - Admin, Gerente y Master: todos.
 *  - Vendedora: los suyos. La Líder, además, los de su grupo.
 *  - Agencia: los de su agencia, nunca los cancelados.
 *  - Repartidor: los suyos.
 *  - Operador logístico: los que pasan por su centro (logística propia, §3).
 *  - Chofer entre ciudades (.295): ninguno.
 *  - Otros roles internos: permitido (como hasta ahora).
 */
final class OrderAccess
{
    private const SUPER_ROLES = ['admin', 'manager', 'gerente', 'master'];

    public static function can(?User $user, Order $order): bool
    {
        if (!$user) {
            return false;
        }
        $role = $user->role ? strtolower(trim($user->role->description)) : '';

        if (in_array($role, self::SUPER_ROLES, true)) {
            return true;
        }

        if (str_contains($role, 'vende')) {
            if ((int) $order->agent_id === (int) $user->id) {
                return true;
            }
            $group = $order->agent_id ? $user->ledGroup() : null;

            return $group !== null && $group->openMembers()->where('user_id', $order->agent_id)->exists();
        }

        if ($role === 'agencia') {
            return (int) $order->agency_id === (int) $user->id
                && $order->status?->description !== 'Cancelado';
        }

        if ($role === 'repartidor') {
            return (int) $order->deliverer_id === (int) $user->id;
        }

        if ($role === 'chofer') {
            return false;
        }

        // Logística propia (§3): el operador, las órdenes que pasan por su centro
        if ($role === 'operador logístico') {
            return \App\Models\LogisticsOrder::where('order_id', $order->id)
                ->whereIn('center_id', \Illuminate\Support\Facades\DB::table('logistics_center_operators')->where('user_id', $user->id)->select('center_id'))
                ->exists();
        }

        return true;
    }

    /**
     * Quién escucha en vivo el chat de WhatsApp de un pedido (el canal orders.{id}): el Admin, el Gerente y el Master y la
     * vendedora del pedido. CLIENTE (S4, el estudio de la seguridad del inventario: «la agencia nunca se entera de lo que
     * respondió el cliente»): la agencia ya no, porque no usa el chat de WhatsApp (no tiene esa pestaña ni puede leer esos
     * mensajes) y por ese canal le llegaba la respuesta a «¿Te lo entregaron?». Revisión: el repartidor de la logística propia
     * tampoco (es el motorizado; su app no usa este canal y por REST no lee el chat).
     */
    public static function canListenToOrder(?User $user, int $orderId): bool
    {
        if (!$user) {
            return false;
        }
        if (in_array($user->role?->description, ['Admin', 'Gerente', 'Master'], true)) {
            return true;
        }
        $order = Order::find($orderId);
        if (!$order) {
            return false;
        }

        return (int) $order->agent_id === (int) $user->id;
    }
}

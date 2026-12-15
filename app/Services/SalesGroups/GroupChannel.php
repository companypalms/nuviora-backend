<?php

namespace App\Services\SalesGroups;

use App\Models\SalesGroupMember;
use App\Models\User;

/**
 * cadenas-4: el canal en vivo de un grupo de venta, orders.group.{id} (roles-y-permisos › regla 13). Cada aviso de un pedido
 * (App\Events\OrderUpdated) sale también por el canal del grupo de su vendedora, y a ese canal solo entra la líder de ese
 * grupo: así su Kanban, con «Mi grupo», se mueve al instante como el del Admin. Cada persona está en un solo grupo a la vez
 * (unique open_user_id de sales_group_members).
 */
final class GroupChannel
{
    public const PREFIX = 'orders.group.';

    /**
     * El grupo activo en el que está hoy la vendedora (o la líder), o null. Un fallo al buscarlo nunca frena el aviso del
     * pedido: sale igual, sin el canal del grupo.
     */
    public static function groupOf(?int $agentId): ?int
    {
        if (!$agentId) {
            return null;
        }

        return rescue(function () use ($agentId) {
            $id = SalesGroupMember::open()
                ->where('user_id', $agentId)
                ->whereHas('group', fn ($q) => $q->where('is_active', true))
                ->value('sales_group_id');

            return $id ? (int) $id : null;
        }, null, false);
    }

    /** Solo la líder de ese grupo escucha su canal. */
    public static function canJoin(User $user, int|string $groupId): bool
    {
        if ($user->role?->description !== 'Vendedor') {
            return false;
        }
        $led = $user->ledGroup();

        return $led !== null && (int) $led->id === (int) $groupId;
    }
}

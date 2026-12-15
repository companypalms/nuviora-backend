<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('orders', function ($user) {
    return in_array($user->role?->description, ['Admin', 'Gerente', 'Master']);
});

Broadcast::channel('orders.agency.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id && $user->role?->description === 'Agencia';
});

Broadcast::channel('orders.agent.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id && $user->role?->description === 'Vendedor';
});

Broadcast::channel('orders.deliverer.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id && $user->role?->description === 'Repartidor';
});

// cadenas-4: la Líder escucha en vivo las órdenes de su grupo (solo la líder de ese grupo)
Broadcast::channel('orders.group.{groupId}', fn ($user, $groupId) => \App\Services\SalesGroups\GroupChannel::canJoin($user, $groupId));

// El canal del chat de WhatsApp de un pedido (CLIENTE, S4: la agencia ya no lo escucha; las reglas, en OrderAccess)
Broadcast::channel('orders.{id}', fn ($user, $id) => \App\Services\Orders\OrderAccess::canListenToOrder($user, (int) $id));
Broadcast::channel('whatsapp', function ($user) {
    return in_array($user->role?->description, ['Admin', 'Gerente', 'Master', 'SuperAdmin', 'Vendedor']);
});

// Chat interno vendedora <-> agencia. Participantes del hilo + supervisión Admin/Gerente/Master.
Broadcast::channel('internal-chat.{conversationId}', function ($user, $conversationId) {
    if (!$user) return false;

    if (in_array($user->role?->description, ['Admin', 'Gerente', 'Master'])) {
        return true;
    }

    $conversation = \App\Models\InternalConversation::find($conversationId);
    if (!$conversation) return false;

    if ($conversation->hasParticipant($user->id)) return true;

    // La Líder sigue en vivo los hilos de las órdenes de su grupo (Fran, 2026-10-02)
    $agentId = $conversation->order?->agent_id;
    $group = $agentId ? $user->ledGroup() : null;

    return $group !== null && $group->openMembers()->where('user_id', $agentId)->exists();
});

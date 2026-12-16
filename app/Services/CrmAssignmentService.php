<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Models\BusinessDay;
use App\Models\WhatsappChatHandoff;
use App\Services\WhatsApp\ChatOwner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CrmAssignmentService
{
    /**
     * .240 (whatsapp-2, regla 57; dueño, 14/12/2026): el reparto al abrir. Quien escribió en estas horas sin pedido y sin
     * vendedora (o con su vendedora desactivada) recibe una del turno cuando hay alguna tienda abierta.
     */
    public const WAITING_HOURS = 72;
    /** Cuántos por pasada (cada minuto): la primera mañana pueden ser muchos. */
    public const BATCH = 200;
    /** «Repartir al abrir» ('1' encendido; lo pone encendido su migración al publicar y lo cambia el Admin en «WhatsApp CRM»). */
    public const SETTING_SWITCH = 'whatsapp.repartir_al_abrir';

    /**
     * Returns true if at least one shop has an open BusinessDay record today.
     */
    public static function isAnyShopOpen(): bool
    {
        return BusinessDay::where('date', now()->toDateString())
            ->whereNotNull('open_at')
            ->whereNull('close_at')
            ->exists();
    }

    /** La vendedora del cliente ya no trabaja (cuenta desactivada, paso 6): el lead se vuelve a asignar. */
    public static function agentIsGone(?int $agentId): bool
    {
        return $agentId !== null && User::whereKey($agentId)->whereNotNull('deactivated_at')->exists();
    }

    /**
     * Le da vendedora por turnos al chat que no tiene dueña o cuya dueña está desactivada (.240: la dueña es la de
     * WhatsApp\ChatOwner, no solo clients.agent_id). Con todo cerrado no hace nada: lo reparte al abrir distributeWaiting().
     */
    public static function assignNextAgent($client, ?int $by = null)
    {
        // Si ya tiene dueña y trabaja, nada (si está desactivada, va a otra del turno)
        $owner = ChatOwner::of($client);
        if ($owner) {
            $current = User::find($owner);
            if ($current && !$current->isDeactivated()) {
                return $current;
            }
        }

        // 🛑 NO ASIGNAR SI TODAS LAS TIENDAS ESTÁN CERRADAS
        // Esto previene asignaciones por mensajes de WhatsApp fuera de horario.
        if (!self::isAnyShopOpen()) {
            Log::info("CrmAssignmentService: Todas las tiendas están cerradas. Lead #{$client->id} ({$client->phone}) no se asigna fuera de horario.");
            return null;
        }

        $agent = self::nextAgent();
        if (!$agent) {
            Log::warning("CrmAssignmentService: No active agents found for assignment. Lead #{$client->id} remains unassigned.");
            return null;
        }

        self::giveChat($client, $agent, ChatOwner::reasonFor($client, false), $owner, $by);

        return $agent;
    }

    /**
     * La siguiente del turno: las del roster activo de hoy en cualquier tienda (Vendedor, Gerente, Admin o Master), sin las
     * desactivadas, por turnos (la misma cuenta de siempre, crm_assignment_last_index).
     */
    public static function nextAgent(): ?User
    {
        $activeAgents = self::rosterAgents();
        if ($activeAgents->isEmpty()) {
            return null;
        }

        // Round Robin index management
        $lastIndex = Cache::get('crm_assignment_last_index', -1);
        $nextIndex = ($lastIndex + 1) % $activeAgents->count();
        Cache::forever('crm_assignment_last_index', $nextIndex);

        return $activeAgents[$nextIndex];
    }

    /** Las vendedoras del roster de hoy que pueden recibir chats. */
    private static function rosterAgents()
    {
        $activeRosters = \App\Models\DailyAgentRoster::with('agent.role')
            ->where('date', now()->toDateString())
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        return $activeRosters->pluck('agent')->filter(function ($agent) {
            // La cuenta «Atención automática» nunca recibe chats del turno, aunque alguien la marque en el roster
            if (!$agent || !$agent->role || $agent->isDeactivated() || \App\Services\Attention\AutoAccount::is($agent->id)) return false;
            return in_array($agent->role->description, ['Vendedor', 'Gerente', 'Admin', 'Master']);
        })->unique('id')->values();
    }

    /**
     * Le da el chat a esa vendedora: clients.agent_id como siempre; la dueña puesta (chat_agent_id) solo si el cliente tuvo
     * pedidos con vendedora (un lead sigue con la regla 5: el número de pedido en el mensaje lo pasa); la conversación abierta;
     * y el traspaso anotado.
     */
    public static function giveChat(Client $client, User $agent, string $reason, ?int $from = null, ?int $by = null): void
    {
        $client->update(['agent_id' => $agent->id]);
        if (ChatOwner::enabled() && ChatOwner::hasAssignedOrders($client)) {
            // con el query builder: no escribe una línea en el historial de cada pedido (ClientObserver)
            Client::whereKey($client->id)->update(['chat_agent_id' => $agent->id]);
            $client->setRawAttributes(array_merge($client->getAttributes(), ['chat_agent_id' => $agent->id]), true);
        }

        // Sync active conversation if it exists
        \App\Models\WhatsappConversation::where('client_id', $client->id)
            ->where('status', 'open')
            ->update(['agent_id' => $agent->id]);

        ChatOwner::logHandoff((int) $client->id, $from, (int) $agent->id, $reason, $by);

        Log::info("CrmAssignmentService: chat del cliente #{$client->id} a la vendedora #{$agent->id} ({$agent->names}) [{$reason}]");
    }

    /** ¿Está encendido «Repartir al abrir»? */
    public static function distributeOn(): bool
    {
        try {
            return (string) Setting::where('key', self::SETTING_SWITCH)->value('value') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * .240 (whatsapp-2, regla 57): al abrir, los que escribieron sin vendedora. Con «Repartir al abrir» encendido, alguna tienda
     * abierta y vendedoras en el roster, reparte por turnos a quienes escribieron en las últimas 72 horas y no tienen dueña (o
     * la tienen desactivada): los leads sin pedido y los clientes de una desactivada. No toca a quien tiene un pedido abierto
     * sin vendedora: a ese lo reparte su pedido (pedidos-y-reparto › reglas 18 y 19). Correrlo otra vez no reparte a nadie más.
     *
     * @return array{assigned: int, opening: int, deactivated: int, skipped?: string}
     */
    public static function distributeWaiting(bool $dryRun = false): array
    {
        $out = ['assigned' => 0, 'opening' => 0, 'deactivated' => 0];
        if (!self::distributeOn()) {
            return $out + ['skipped' => 'apagado'];
        }
        if (!self::isAnyShopOpen()) {
            return $out + ['skipped' => 'tiendas cerradas'];
        }
        if (self::rosterAgents()->isEmpty()) {
            return $out + ['skipped' => 'sin vendedoras en el roster'];
        }

        $gone = User::whereNotNull('deactivated_at')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $terminal = [\App\Constants\OrderStatus::ENTREGADO, \App\Constants\OrderStatus::CANCELADO, \App\Constants\OrderStatus::RECHAZADO];

        $candidates = Client::where('last_whatsapp_received_at', '>=', now()->subHours(self::WAITING_HOURS))
            ->whereDoesntHave('orders', fn ($q) => $q->whereNull('orders.agent_id')
                ->whereHas('status', fn ($s) => $s->whereNotIn('description', $terminal)))
            ->where(fn ($q) => self::ownerless($q, $gone))
            ->orderBy('last_whatsapp_received_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();

        foreach ($candidates as $client) {
            $reason = ChatOwner::reasonFor($client, true);
            if (!$dryRun) {
                $agent = self::nextAgent();
                if (!$agent) {
                    break;
                }
                self::giveChat($client, $agent, $reason, ChatOwner::of($client), null);
            }
            $out[$reason === WhatsappChatHandoff::DEACTIVATED ? 'deactivated' : 'opening']++;
            $out['assigned']++;
        }

        return $out;
    }

    /**
     * Sin dueña que trabaje (la misma regla de ChatOwner, en SQL): la dueña puesta es una desactivada; o no hay dueña puesta y
     * el último pedido con vendedora es de una desactivada; o no hay ningún pedido con vendedora y el lead no tiene vendedora o
     * es de una desactivada.
     *
     * @param  int[]  $gone  las cuentas desactivadas
     */
    private static function ownerless($q, array $gone): void
    {
        $lastAssignedIsGone = function ($w) use ($gone) {
            $w->whereHas('orders', function ($oq) use ($gone) {
                $oq->whereIn('orders.agent_id', $gone)
                   ->whereRaw('orders.id = (SELECT MAX(o2.id) FROM orders o2 WHERE o2.client_id = orders.client_id AND o2.agent_id IS NOT NULL)');
            });
        };
        $leadWithoutOwner = function ($w) use ($gone) {
            $w->whereDoesntHave('orders', fn ($oq) => $oq->whereNotNull('orders.agent_id'))
              ->where(fn ($a) => $a->whereNull('clients.agent_id')->orWhereIn('clients.agent_id', $gone));
        };
        $byOrders = fn ($w) => $w->where($lastAssignedIsGone)->orWhere($leadWithoutOwner);

        if (!ChatOwner::enabled()) {
            $q->where($byOrders);

            return;
        }
        $q->whereIn('clients.chat_agent_id', $gone)
          ->orWhere(fn ($w) => $w->whereNull('clients.chat_agent_id')->where($byOrders));
    }
}

<?php

namespace App\Services\WhatsApp;

use App\Events\OrderUpdated;
use App\Events\WhatsappChatRead;
use App\Models\Client;
use App\Models\Order;
use App\Models\WhatsappChatHandoff;
use App\Models\WhatsappMessage;
use App\Services\Clients\DeliveryQuestion;
use App\Support\SchemaCheck;

/**
 * Chats de WhatsApp (plan `.232`; dueño, 14/12/2026): la DUEÑA de cada chat, con la misma regla en todos lados (quién ve el chat
 * en «WhatsApp CRM», a quién le llega el aviso en vivo, quién lo marca leído y el reparto).
 *
 * La dueña es:
 *  1. la puesta a mano o por reemplazo (clients.chat_agent_id): «Reasignar Agente» con el pedido cerrado, o el cliente de una
 *     vendedora desactivada que escribió y pasó a otra del turno (whatsapp-y-n8n › reglas 4 y 8);
 *  2. si no hay, la del último pedido con vendedora (aunque un pedido más nuevo haya quedado sin vendedora);
 *  3. si el cliente nunca tuvo un pedido con vendedora, la de su lead (clients.agent_id).
 * El Admin y el Gerente ven todos; la líder, además, los de su grupo (eso lo decide quien llama, con la lista de ids).
 * Un pedido nuevo con vendedora, o un cambio de vendedora de un pedido, borra la dueña puesta (OrderObserver): el chat vuelve a
 * seguir al pedido (regla 3).
 *
 * Si la columna todavía no existe (el código llegó antes que su migración), todo funciona como antes de la `.232`.
 */
final class ChatOwner
{
    /** ¿Ya está la columna de la dueña puesta? */
    public static function enabled(): bool
    {
        return SchemaCheck::hasColumn('clients', 'chat_agent_id');
    }

    /** ¿Ya está la tabla de los traspasos? */
    public static function logsHandoffs(): bool
    {
        return SchemaCheck::hasTable('whatsapp_chat_handoffs');
    }

    /**
     * Los clientes cuyo chat es de alguna de esas vendedoras (sobre un query de Client).
     *
     * @param  int[]  $ids
     */
    public static function scope($query, array $ids): void
    {
        $ids = array_values(array_map('intval', $ids));
        // La regla de antes de la .232 (la orden manda, no clients.agent_id):
        //  A. con algún pedido con vendedora: la del ÚLTIMO pedido que tuvo vendedora;
        //  B. sin ningún pedido con vendedora (un lead, o un pedido todavía sin tomar): la del lead.
        $byOrders = function ($q) use ($ids) {
            $q->whereHas('orders', function ($oq) use ($ids) {
                $oq->whereIn('orders.agent_id', $ids)
                   ->whereRaw('orders.id = (SELECT MAX(o2.id) FROM orders o2 WHERE o2.client_id = orders.client_id AND o2.agent_id IS NOT NULL)');
            })->orWhere(function ($sub) use ($ids) {
                $sub->whereIn('clients.agent_id', $ids)
                    ->whereDoesntHave('orders', fn ($oq) => $oq->whereNotNull('orders.agent_id'));
            });
        };
        if (!self::enabled()) {
            $query->where($byOrders);

            return;
        }
        $query->where(fn ($q) => $q->whereIn('clients.chat_agent_id', $ids)
            ->orWhere(fn ($q2) => $q2->whereNull('clients.chat_agent_id')->where($byOrders)));
    }

    /** La dueña del chat (su id), o null si no tiene. */
    public static function of(Client $client): ?int
    {
        $chat = self::chatAgentId($client);
        if ($chat) {
            return $chat;
        }
        $fromOrder = Order::where('client_id', $client->id)->whereNotNull('agent_id')->orderByDesc('id')->value('agent_id');
        if ($fromOrder) {
            return (int) $fromOrder;
        }

        return $client->agent_id ? (int) $client->agent_id : null;
    }

    /** La dueña puesta a mano o por reemplazo (clients.chat_agent_id), leída de la base si el modelo no la trae. */
    public static function chatAgentId(Client $client): ?int
    {
        if (!self::enabled()) {
            return null;
        }
        $attributes = $client->getAttributes();
        $value = array_key_exists('chat_agent_id', $attributes) ? $attributes['chat_agent_id'] : Client::whereKey($client->id)->value('chat_agent_id');

        return $value ? (int) $value : null;
    }

    /** ¿Tuvo el cliente algún pedido con vendedora? */
    public static function hasAssignedOrders(Client $client): bool
    {
        return Order::where('client_id', $client->id)->whereNotNull('agent_id')->exists();
    }

    /**
     * El motivo de un traspaso que no es «Reasignar Agente». Es la ÚNICA definición (el webhook, el reparto al abrir, la línea
     * de la líder y, más adelante, las métricas de atención la usan):
     * - `deactivated`: tenía una dueña de verdad (el chat puesto o algún pedido con vendedora) y esa cuenta está desactivada;
     * - si no (un lead sin pedidos con vendedora, con el agent_id vacío o de una desactivada): `opening` al abrir, `lead` al
     *   escribir con la tienda abierta.
     */
    public static function reasonFor(Client $client, bool $atOpening): string
    {
        if (self::chatAgentId($client) || self::hasAssignedOrders($client)) {
            return WhatsappChatHandoff::DEACTIVATED;
        }

        return $atOpening ? WhatsappChatHandoff::OPENING : WhatsappChatHandoff::LEAD;
    }

    /** Deja anotado un traspaso (si la tabla ya existe). */
    public static function logHandoff(int $clientId, ?int $from, int $to, string $reason, ?int $by = null): void
    {
        if (!self::logsHandoffs()) {
            return;
        }
        WhatsappChatHandoff::create(['client_id' => $clientId, 'from_agent_id' => $from, 'to_agent_id' => $to, 'reason' => $reason, 'by_user_id' => $by]);
    }

    /**
     * Contestar deja leído el chat para todas (whatsapp-12, regla 7): marca leídos los mensajes del cliente y, si cambió algo,
     * avisa en vivo a «WhatsApp CRM» (WhatsappChatRead, a la dueña) y al botón verde de «Órdenes» (OrderUpdated de cada pedido
     * de esos mensajes, que trae whatsapp_unread_count). Se llama después de ConversationBucketService::recalculate, con la
     * pestaña que devolvió.
     * Lo privado de la .229 (regla 65): un pedido con «¿Te lo entregaron?», o lo de ese teléfono en las 72 horas después de la
     * pregunta, no manda OrderUpdated, porque ese aviso también llega al canal de la agencia y del repartidor y les diría cuándo
     * se habló con el cliente. La vendedora lo ve al recargar «Órdenes»; «WhatsApp CRM» se apaga igual.
     */
    public static function readOnReply(Client $client, ?string $bucket): void
    {
        $unread = WhatsappMessage::where('client_id', $client->id)->where('is_from_client', true)->where('status', '!=', 'read');
        $orderIds = (clone $unread)->whereNotNull('order_id')->distinct()->pluck('order_id')->map(fn ($id) => (int) $id)->all();
        $changed = $unread->update(['status' => 'read']);
        if ($changed === 0) {
            return;
        }
        event(new WhatsappChatRead((int) $client->id, self::of($client), $bucket));
        foreach (Order::whereIn('id', $orderIds)->get() as $order) {
            if (self::isPrivateForAgency($order, $client)) {
                continue;
            }
            event(new OrderUpdated($order));
        }
    }

    /** ¿Diría algo de lo privado de la .229 un aviso en vivo de este pedido, ahora? */
    private static function isPrivateForAgency(Order $order, Client $client): bool
    {
        try {
            return DeliveryQuestion::isPrivate(new WhatsappMessage(['order_id' => $order->id, 'client_id' => $client->id, 'sent_at' => now()]));
        } catch (\Throwable $e) {
            report($e);

            return true; // ante la duda, no se avisa en vivo (la vendedora lo ve al recargar)
        }
    }
}

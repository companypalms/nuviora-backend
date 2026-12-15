<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WhatsappMessageReceived implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $message;

    /**
     * Create a new event instance.
     */
    public function __construct($message)
    {
        $this->message = $message;
        if (!$this->message->relationLoaded('order')) {
            $this->message->load('order');
        }
        // Cargar el cliente para que el frontend pueda mostrar su nombre en notificaciones
        if (!$this->message->relationLoaded('client')) {
            $this->message->load('client');
        }
    }

    public function broadcastWith(): array
    {
        $client = $this->message->client;
        $clientId = $this->message->client_id ?? $this->message->order?->client_id;

        // .240 (whatsapp-16): la pestaña se calcula con la regla de las pestañas (solo cuenta lo de una persona). Antes salía de
        // la conversación guardada, y con «Orden Entregado» (que la cierra) mandaba 'follow_up' por defecto
        $bucket = 'follow_up';
        // .240 (whatsapp-1): la dueña del chat (WhatsApp\ChatOwner), la misma regla de «WhatsApp CRM». Con clients.agent_id
        // desincronizado, la vendedora perdía el botón verde y la campanita de un cliente suyo (BroadcastMonitor lo descarta)
        $agentId = $client?->agent_id ?? $this->message->order?->agent_id;
        try {
            if ($clientId) {
                $bucket = \App\Services\ConversationBucketService::bucketFor((int) $clientId);
            }
            if ($client) {
                $agentId = \App\Services\WhatsApp\ChatOwner::of($client) ?? $this->message->order?->agent_id;
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return [
            'message' => array_merge($this->message->toArray(), [
                'client_id'           => $clientId,
                'agent_id'            => $agentId,
                'agency_id'           => $this->message->order?->agency_id,
                'conversation_bucket' => $bucket,
                // Incluir datos del cliente para el toast de notificacion y para identificar el contacto
                'client' => $client ? [
                    'id'    => $client->id,
                    'names' => trim(($client->first_name ?? '') . ' ' . ($client->last_name ?? '')),
                    'first_name' => $client->first_name,
                    'last_name'  => $client->last_name,
                    'phone'      => $client->phone,
                ] : null,
            ])
        ];
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        $order = $this->message->order;
        $channels = [
            new PrivateChannel('orders'),
            new PrivateChannel('whatsapp')
        ];

        // CLIENTE (S4): la agencia (y el repartidor) nunca se enteran de lo que respondió el cliente a «¿Te lo entregaron?»: ni la
        // pregunta, ni las gracias, ni lo que escribe después van a su canal (el motorizado sabe dónde vive)
        $private = false;
        try {
            $private = \App\Services\Clients\DeliveryQuestion::isPrivate($this->message);
        } catch (\Throwable $e) {
            report($e);
        }
        if ($order && $order->agency_id && !$private) {
            $channels[] = new PrivateChannel('orders.agency.' . $order->agency_id);
        }
        if ($order && $order->agent_id) {
            $channels[] = new PrivateChannel('orders.agent.' . $order->agent_id);
        }
        if ($order && $order->deliverer_id && !$private) {
            $channels[] = new PrivateChannel('orders.deliverer.' . $order->deliverer_id);
        }
        if ($order) {
            $channels[] = new PrivateChannel('orders.' . $order->id);
        }

        return $channels;
    }
}


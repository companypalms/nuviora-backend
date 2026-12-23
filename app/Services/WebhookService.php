<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Webhook;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebhookService
{
    /**
     * Webhook del estado ACTUAL de una orden (lo mismo que recibe n8n en cada cambio de estado).
     * Se usa al terminar el alta de una orden para avisar "Nuevo" antes de asignarla.
     * Respeta OrderObserver::$muteWebhooks.
     */
    public function triggerOrderStatus(Order $order): void
    {
        if (\App\Observers\OrderObserver::$muteWebhooks) return;

        $order->unsetRelation('status');
        $order->load('status');
        $this->trigger('order.status_changed', $order);
    }

    /**
     * Trigger webhooks for a specific event and data.
     */
    public function trigger(string $eventType, $data)
    {
        // 23/12/2026 (dueño): mientras la agencia no firme su inventario, n8n no se entera de lo que le escribe al cliente; se le avisa al firmar
        if ($eventType === 'order.status_changed' && $data instanceof Order && app(\App\Services\Inventory\InventoryPause::class)->holdWebhook($data)) {
            return;
        }

        $webhooks = Webhook::where('event_type', $eventType)
            ->where('is_active', true)
            ->get();

        // Revisión de la .224: el motorizado de la agencia (rider_name, rider_at) es solo para el panel; no viaja a n8n. En una
        // copia: si se escondiera en el mismo pedido, la respuesta al panel perdería el nombre («Lo lleva: Pedro»).
        $payload = $data instanceof Order ? (clone $data)->makeHidden(['rider_name', 'rider_at']) : $data;

        foreach ($webhooks as $webhook) {
            try {
                // If it's an order and the webhook has a specific status filter
                if ($data instanceof \App\Models\Order && $webhook->status_id && $webhook->status_id != $data->status_id) {
                    continue;
                }

                // .197 (dueño, 03/12/2026: "el sistema está lento"): n8n contesta "recibido" al instante y sus esperas
                // (horas o días) pasan adentro de n8n; aquí solo se espera ese "recibido". Antes, sin límite propio, eran
                // 30 s: si n8n se trababa, el cambio de estado dejaba colgada a la persona (y a uno de los trabajadores
                // del servidor). Si tarda más de 2 s queda anotado, para saber si n8n es parte de la lentitud.
                $startedAt = microtime(true);
                Http::connectTimeout(5)->timeout(10)->post($webhook->url, [
                    'event' => $eventType,
                    'timestamp' => now()->toIso8601String(),
                    'data' => $payload,
                ]);
                $seconds = round(microtime(true) - $startedAt, 1);
                if ($seconds > 2) {
                    Log::warning('Webhook lento', ['url' => $webhook->url, 'event' => $eventType, 'segundos' => $seconds]);
                }

                Log::info("Webhook sent successfully", ['url' => $webhook->url, 'event' => $eventType]);
            } catch (\Exception $e) {
                Log::error("Webhook failed", [
                    'url' => $webhook->url, 
                    'error' => $e->getMessage(),
                    'event' => $eventType
                ]);
            }
        }
    }
}

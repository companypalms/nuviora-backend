<?php
// app/Observers/OrderObserver.php
namespace App\Observers;

use App\Models\Order;
use App\Services\Assignment\AssignOrderService;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Log;
use App\Constants\OrderStatus;
use App\Models\WhatsappMessage;

class OrderObserver
{
    protected $whatsappService;
    protected $webhookService;

    /**
     * Flag to temporarily mute outgoing webhooks during batch/system processes.
     */
    public static $muteWebhooks = false;

    /**
     * 🔥 Tarea 2: si es true, created() solo registra la actividad. El flujo que crea la orden
     * (webhook de Shopify, alta manual) revisa stock, avisa "Nuevo" a n8n y asigna AL FINAL,
     * cuando ya existen los productos. Antes se asignaba aquí, sin productos, y con la tienda
     * abierta la orden saltaba a "Asignado a vendedor" sin que n8n recibiera nunca "Nuevo".
     */
    public static $deferIntake = false;

    public function __construct(WhatsAppService $whatsappService, \App\Services\WebhookService $webhookService)
    {
        $this->whatsappService = $whatsappService;
        $this->webhookService = $webhookService;
    }

    public function created(Order $order): void
    {
        // Log creation
        \App\Models\OrderActivityLog::create([
            'order_id' => $order->id,
            'user_id' => auth()->id(),
            'action' => 'created',
            'description' => 'Orden creada/importada.',
        ]);

        // .240 (whatsapp-1, regla 3): un pedido nuevo con vendedora vuelve a mandar en el chat: se borra la dueña puesta a mano
        // o por reemplazo (con el query builder: no escribe una línea en el historial de cada pedido)
        if ($order->agent_id && $order->client_id && \App\Services\WhatsApp\ChatOwner::enabled()) {
            \App\Models\Client::whereKey($order->client_id)->whereNotNull('chat_agent_id')->update(['chat_agent_id' => null]);
        }

        if (self::$deferIntake) return;

        $originalStatusId = $order->status_id;

        try {
            app(AssignOrderService::class)->assignOne($order);
        } catch (\Throwable $e) {
            Log::error('Auto-assign failed: ' . $e->getMessage(), ['order_id' => $order->id]);
        }

        // 🔥 CLIENT FIX: Trigger event for "Nuevo" status AFTER auto-assignment
        // to prevent n8n from receiving "Nuevo" and "Sin Stock" almost simultaneously.
        if (!self::$muteWebhooks) {
            $order->refresh(); // Reload to check if assignOne changed the status
            
            // Only trigger "Nuevo" webhook if it didn't instantly transition to another status
            if ($order->status_id === $originalStatusId) {
                $order->unsetRelation('status');
                $order->load('status');
                $this->webhookService->trigger('order.status_changed', $order);
            }
        }
    }

    public function updated(Order $order): void
    {
        $changes = $order->getChanges();
        unset($changes['updated_at']);

        if (empty($changes)) return;

        $descriptions = [];
        $properties = [];

        $fieldNames = [
            'status_id'           => 'Estado',
            'location'            => 'Ubicación',
            'agent_id'            => 'Vendedor',
            'agency_id'           => 'Agencia',
            'deliverer_id'        => 'Repartidor',
            'city_id'             => 'Ciudad',
            'current_total_price' => 'Total',
            'novedad_type'        => 'Tipo de Novedad',
            'novedad_description' => 'Descripción de Novedad',
            'novedad_resolution'  => 'Resolución de Novedad',
            'payment_receipt'     => 'Comprobante de Pago',
            'ves_price'           => 'Monto en VES',
            'cash_received'       => 'Efectivo Recibido',
            'change_amount'       => 'Vuelto',
            'reminder_at'         => 'Recordatorio',
            'was_shipped'         => 'Marcado como enviado',
        ];

        foreach ($changes as $key => $newValue) {
            // panel-y-reportes-12: el motivo del rechazo ya tiene su propia línea («Rechazado en la puerta: …»), sin la clave técnica
            if ($key === 'rejection_reason' || $key === 'rejection_note') {
                continue;
            }
            $oldValue = $order->getOriginal($key);
            $fieldName = $fieldNames[$key] ?? $key;

            if ($key === 'status_id') {
                $oldStatusDesc = \App\Models\Status::find($oldValue)?->description ?? 'N/A';
                $newStatusDesc = \App\Models\Status::find($newValue)?->description ?? 'N/A';
                $descriptions[] = "Estado cambió de '{$oldStatusDesc}' a '{$newStatusDesc}'";

                // --- Automatización del Embudo de WhatsApp ---
                // Si la orden llegó a su punto final, cerramos el chat para liberar la pestaña "Seguimiento".
                if (in_array($newStatusDesc, [\App\Constants\OrderStatus::ENTREGADO, \App\Constants\OrderStatus::CANCELADO, \App\Constants\OrderStatus::RECHAZADO])) {
                    if ($order->client_id) {
                        \App\Services\ConversationBucketService::closeBucket($order->client_id);
                        
                        // Enviar socket (usamos un msg dummy tipo system_event para que actualice el UI en tiempo real)
                        $dummyMsg = \App\Models\WhatsappMessage::create([
                            'order_id' => $order->id,
                            'client_id' => $order->client_id,
                            'body' => "Orden " . $newStatusDesc,
                            'is_from_client' => false,
                            'message_type' => \App\Models\WhatsappMessage::TYPE_SYSTEM,
                            'status' => 'sent',
                            'sent_at' => now(),
                        ]);
                        event(new \App\Events\WhatsappMessageReceived($dummyMsg));
                    }
                }

                // .168: el Purchase de Meta de un pedido del formulario en una campaña "al entregar"
                if ($newStatusDesc === \App\Constants\OrderStatus::ENTREGADO) {
                    try {
                        \App\Services\Storefront\StorefrontDelivered::handle($order);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }

                // --- Automated WhatsApp Notifications (DESACTIVADO temporalmente por solicitud del cliente) ---
                // $this->handleStatusWhatsApp($order, $newStatusDesc);
            } elseif ($key === 'agent_id') {
                $oldVal = \App\Models\User::find($oldValue)?->names ?? 'Nadie';
                $newVal = \App\Models\User::find($newValue)?->names ?? 'Nadie';
                $descriptions[] = "Cambió el vendedor de '{$oldVal}' a '{$newVal}'";

                // --- Sync CRM: Actualizar la propiedad del cliente y de la conversación ---
                if ($order->client_id && $newValue) {
                    // .240 (whatsapp-1): el chat vuelve a seguir al pedido (se borra la dueña puesta a mano o por reemplazo)
                    \App\Models\Client::where('id', $order->client_id)->update(['agent_id' => $newValue]
                        + (\App\Services\WhatsApp\ChatOwner::enabled() ? ['chat_agent_id' => null] : []));
                    \App\Models\WhatsappConversation::where('client_id', $order->client_id)
                        ->where('status', 'open')
                        ->update(['agent_id' => $newValue]);
                }
            } elseif ($key === 'agency_id') {
                $oldVal = \App\Models\User::find($oldValue)?->names ?? 'Ninguna';
                $newVal = \App\Models\User::find($newValue)?->names ?? 'Ninguna';
                $descriptions[] = "Cambió la agencia de '{$oldVal}' a '{$newVal}'";
            } elseif ($key === 'deliverer_id') {
                $oldVal = \App\Models\User::find($oldValue)?->names ?? 'Nadie';
                $newVal = \App\Models\User::find($newValue)?->names ?? 'Nadie';
                $descriptions[] = "Cambió el repartidor de '{$oldVal}' a '{$newVal}'";
            } elseif ($key === 'city_id') {
                $oldVal = \App\Models\City::find($oldValue)?->name ?? 'Ninguna';
                $newVal = \App\Models\City::find($newValue)?->name ?? 'Ninguna';
                $descriptions[] = "Cambió la ciudad de '{$oldVal}' a '{$newVal}'";
            } elseif ($key === 'rider_at') {
                continue; // revisión de la .224: la hora en que se anotó el motorizado va con su nombre (abajo), no aparte
            } elseif ($key === 'rider_name') {
                // revisión de la .224: el motorizado de la agencia en cada salida (Agencies\AgencyRiders), en palabras
                $descriptions[] = match (true) {
                    $oldValue === null || $oldValue === '' => "Anotó el motorizado: '{$newValue}'",
                    $newValue === null || $newValue === '' => "Borró el motorizado '{$oldValue}'",
                    default => "Cambió el motorizado de '{$oldValue}' a '{$newValue}'",
                };
            } elseif ($key === 'reset_count' && (int) $newValue === 0) {
                // .222: la borra OrderStateObserver cuando el pedido se confirma (pedidos-1) o ya pagó por adelantado (.286)
                $descriptions[] = 'Se borró la marca «Día anterior»: ' . ($order->received_at ? 'el pedido ya se confirmó' : ($order->prepaid_at ? 'el cliente ya pagó por adelantado' : 'la encomienda tiene los pagos anotados completos'))
                    . ' y el cierre de la jornada no lo cancela.';
            } else {
                $descriptions[] = "Actualizó '{$fieldName}' de '{$oldValue}' a '{$newValue}'";
            }

            $properties[$key] = [
                'old' => $oldValue,
                'new' => $newValue
            ];
        }

        if (!empty($descriptions)) {
            \App\Models\OrderActivityLog::create([
                'order_id'    => $order->id,
                'user_id'     => auth()->id(),
                'action'      => 'updated',
                'description' => implode(' | ', $descriptions),
                'properties'  => $properties,
            ]);
        }

        // Trigger Outgoing Webhooks if status changed
        if ($order->wasChanged('status_id') && !self::$muteWebhooks) {
            // Reload status relation to ensure it matches the new status_id (avoids stale cache bug)
            $order->unsetRelation('status');
            $order->load('status');
            $this->webhookService->trigger('order.status_changed', $order);
        }
    }

    /**
     * Send automated messages to the client based on status
     */
    protected function handleStatusWhatsApp(Order $order, string $status)
    {
        $message = null;
        $orderNum = $order->name ?? $order->order_number;
        $shopName = $order->shop?->name ?? 'tu tienda de confianza';

        switch ($status) {
            case OrderStatus::ASIGNADO_VENDEDOR:
                $message = "¡Hola {$order->client->first_name}! 👋 Gracias por elegir a {$shopName}. Te confirmamos que hemos recibido tu orden {$orderNum} y ya está siendo procesada por nuestro equipo. ¡Muy pronto estaremos en contacto contigo! 🛒✨";
                break;
            case OrderStatus::EN_RUTA:
                $message = "¡Buenas noticias! Tu pedido {$orderNum} en {$shopName} ya está en ruta con nuestro repartidor 🏍️. Favor estar atento!";
                break;
            case OrderStatus::ENTREGADO:
                $message = "¡Tu pedido {$orderNum} ha sido entregado con éxito! 🎉 Muchas gracias por confiar en {$shopName}. ¡Que lo disfrutes!";
                break;
            case OrderStatus::PROGRAMADO_OTRO_DIA:
            case OrderStatus::REPROGRAMADO_HOY:
                $date = $order->scheduled_for ? $order->scheduled_for->format('d/m/Y') : 'pronto';
                $message = "¡Hola! Hemos agendado la entrega de tu orden {$orderNum} en {$shopName} para la fecha: {$date}. ¡Nos vemos luego!";
                break;
        }

        if ($message && $order->client && $order->client->phone) {
            $msgRecord = \App\Models\WhatsappMessage::create([
                'order_id' => $order->id,
                'body' => $message,
                'is_from_client' => false,
                'status' => 'sending',
                'sent_at' => now(),
            ]);

            $result = $this->whatsappService->sendMessage($order->client->phone, $message);
            
            if ($result && isset($result['messages'][0]['id'])) {
                $msgRecord->update([
                    'message_id' => $result['messages'][0]['id'],
                    'status' => 'sent'
                ]);
            } else {
                $msgRecord->update(['status' => 'failed']);
            }

            // Sync Frontend UI
            event(new \App\Events\WhatsappMessageReceived($msgRecord));
        }
    }
}


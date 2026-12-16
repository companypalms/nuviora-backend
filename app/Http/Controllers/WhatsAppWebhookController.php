<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\WhatsappMessage;
use App\Services\ConversationBucketService;

class WhatsAppWebhookController extends Controller
{
    /**
     * Webhook verification for Meta (GET)
     */
    public function verify(Request $request)
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($mode && $token) {
            if ($mode === 'subscribe' && $token === config('services.whatsapp.verify_token')) {
                return response($challenge, 200);
            }
        }

        return response('Forbidden', 403);
    }

    /**
     * Handle incoming notifications from Meta (POST)
     */
    public function handle(Request $request)
    {
        try {
            $payload = $request->all();
            \Illuminate\Support\Facades\Log::info('WhatsApp Webhook Payload Received: ' . json_encode($payload));
            // La IA en WhatsApp, etapa D: si el aviso trae la firma de Meta (solo se mira; la entrada acepta todo como hoy, hasta
            // el plan «.231»). La IA solo le contesta sola a un mensaje con la firma buena
            $signature = \App\Services\WhatsApp\WebhookSignature::check($request);

            // Lo que Meta contesta de los mensajes que salen: entregado, leído o rechazado con su motivo (15/10/2026)
            try {
                \App\Services\WhatsAppDeliveryStatus::handlePayload($payload);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('WA_HOOK_STATUS_ERROR: ' . $e->getMessage());
            }

            if (!isset($payload['entry'][0]['changes'][0]['value']['messages'][0])) {
                return response()->json(['status' => 'no_messages']);
            }

            $messageData = $payload['entry'][0]['changes'][0]['value']['messages'][0];
            $from        = $messageData['from'] ?? '';
            $type        = $messageData['type'] ?? 'text';
            $messageId   = $messageData['id'] ?? null;
            
            $body        = '';
            $mediaPath   = null;
            $buttonId    = null;
            $buttonText  = null;
            $location    = null; // .182: [lat, lng] si mandó su ubicación
            // CLIENTE (S4): el mensaje nuestro al que contesta (el botón de una plantilla lo trae siempre)
            $contextId   = $messageData['context']['id'] ?? null;

            // 1. Extraer contenido según el tipo
            if (isset($messageData['text'])) {
                $body = $messageData['text']['body'] ?? '';
            } elseif (isset($messageData['location'])) {
                $lat = $messageData['location']['latitude'] ?? '';
                $lng = $messageData['location']['longitude'] ?? '';
                $name = $messageData['location']['name'] ?? '';
                $addr = $messageData['location']['address'] ?? '';
                $body = "📍 Ubicación: https://www.google.com/maps?q={$lat},{$lng}";
                $location = [$lat, $lng];
                if ($name) $body .= "\nNombre: {$name}";
                if ($addr) $body .= "\nDir: {$addr}";
            } elseif (isset($messageData['interactive'])) {
                $iType = $messageData['interactive']['type'] ?? '';
                if ($iType === 'button_reply') {
                    $buttonText = $messageData['interactive']['button_reply']['title'] ?? 'Botón presionado';
                    $buttonId   = $messageData['interactive']['button_reply']['id'] ?? '';
                    $body = $buttonText;
                } elseif ($iType === 'list_reply') {
                    $body = $messageData['interactive']['list_reply']['title'] ?? 'Opción de lista';
                    $desc = $messageData['interactive']['list_reply']['description'] ?? '';
                    if ($desc) $body .= " ({$desc})";
                }
            } elseif ($type === 'button' || isset($messageData['button'])) {
                $buttonText = $messageData['button']['text'] ?? '';
                $buttonId   = $messageData['button']['payload'] ?? '';
                $body = $buttonText;
            } elseif (isset($messageData['image'])) {
                $imageId = $messageData['image']['id'] ?? null;
                $caption = $messageData['image']['caption'] ?? '';
                $token = config('services.whatsapp.access_token');
                if ($token && $imageId) {
                    $response = \Illuminate\Support\Facades\Http::withToken($token)->get("https://graph.facebook.com/v21.0/{$imageId}");
                    if ($response->successful() && isset($response['url'])) {
                        $mediaResponse = \Illuminate\Support\Facades\Http::withToken($token)->withHeaders(['User-Agent' => 'Mozilla/5.0'])->get($response['url']);
                        if ($mediaResponse->successful()) {
                            $filename = 'whatsapp_media/' . uniqid('wa_img_') . '.jpg';
                            \Illuminate\Support\Facades\Storage::disk('public')->put($filename, $mediaResponse->body());
                            $mediaPath = url('storage/' . $filename);
                            $body = $caption ?: '📷 Imagen';
                        }
                    }
                }
            } elseif (isset($messageData['video'])) {
                $videoId = $messageData['video']['id'] ?? null;
                $caption = $messageData['video']['caption'] ?? '';
                $token = config('services.whatsapp.access_token');
                if ($token && $videoId) {
                    $response = \Illuminate\Support\Facades\Http::withToken($token)->get("https://graph.facebook.com/v21.0/{$videoId}");
                    if ($response->successful() && isset($response['url'])) {
                        $mediaResponse = \Illuminate\Support\Facades\Http::withToken($token)->withHeaders(['User-Agent' => 'Mozilla/5.0'])->timeout(60)->get($response['url']);
                        if ($mediaResponse->successful()) {
                            $filename = 'whatsapp_media/' . uniqid('wa_vid_') . '.mp4';
                            \Illuminate\Support\Facades\Storage::disk('public')->put($filename, $mediaResponse->body());
                            $mediaPath = url('storage/' . $filename);
                            $body = $caption ?: '🎥 Video';
                        }
                    }
                }
            } elseif (isset($messageData['audio']) || isset($messageData['voice'])) {
                $audioData = $messageData['audio'] ?? ($messageData['voice'] ?? []);
                $audioId   = $audioData['id'] ?? null;
                $token     = config('services.whatsapp.access_token');
                if ($token && $audioId) {
                    $response = \Illuminate\Support\Facades\Http::withToken($token)->get("https://graph.facebook.com/v21.0/{$audioId}");
                    if ($response->successful() && isset($response['url'])) {
                        $mediaResponse = \Illuminate\Support\Facades\Http::withToken($token)->withHeaders(['User-Agent' => 'Mozilla/5.0'])->get($response['url']);
                        if ($mediaResponse->successful()) {
                            $filename = 'whatsapp_media/' . uniqid('wa_audio_') . '.ogg';
                            \Illuminate\Support\Facades\Storage::disk('public')->put($filename, $mediaResponse->body());
                            $mediaPath = url('storage/' . $filename);
                            $body = '🎵 Nota de voz';
                        }
                    }
                }
            } elseif (isset($messageData['document'])) {
                $docId = $messageData['document']['id'] ?? null;
                $fileNameOrig = $messageData['document']['filename'] ?? 'documento';
                $token = config('services.whatsapp.access_token');
                if ($token && $docId) {
                    $response = \Illuminate\Support\Facades\Http::withToken($token)->get("https://graph.facebook.com/v21.0/{$docId}");
                    if ($response->successful() && isset($response['url'])) {
                        $mediaResponse = \Illuminate\Support\Facades\Http::withToken($token)->withHeaders(['User-Agent' => 'Mozilla/5.0'])->timeout(60)->get($response['url']);
                        if ($mediaResponse->successful()) {
                            $filename = 'whatsapp_media/' . uniqid('wa_doc_') . '_' . $fileNameOrig;
                            \Illuminate\Support\Facades\Storage::disk('public')->put($filename, $mediaResponse->body());
                            $mediaPath = url('storage/' . $filename);
                            $body = "📄 {$fileNameOrig}";
                        }
                    }
                }
            } elseif (isset($messageData['sticker'])) {
                $stickerId = $messageData['sticker']['id'] ?? null;
                $isAnimated = $messageData['sticker']['animated'] ?? false;
                $token = config('services.whatsapp.access_token');
                if ($token && $stickerId) {
                    $response = \Illuminate\Support\Facades\Http::withToken($token)->get("https://graph.facebook.com/v21.0/{$stickerId}");
                    if ($response->successful() && isset($response['url'])) {
                        $mediaResponse = \Illuminate\Support\Facades\Http::withToken($token)
                            ->withHeaders(['User-Agent' => 'Mozilla/5.0'])
                            ->withOptions(['allow_redirects' => true])
                            ->timeout(60)
                            ->get($response['url']);
                        if ($mediaResponse->successful()) {
                            $prefix = $isAnimated ? 'wa_sticker_anim_' : 'wa_sticker_';
                            $filename = 'whatsapp_media/' . uniqid($prefix) . '.webp';
                            \Illuminate\Support\Facades\Storage::disk('public')->put($filename, $mediaResponse->body());
                            $mediaPath = url('storage/' . $filename);
                            $body = $isAnimated ? '🎬 Sticker animado' : '🎨 Sticker';
                        }
                    }
                }
            } elseif ($type === 'unsupported') {
                $body = '⚠️ Sticker o documento no soportado';
            }

            if (!$from || !$messageId) {
                return response()->json(['status' => 'ignored']);
            }

            // Client/Lead
            $cleanPhone = preg_replace('/[^0-9]/', '', $from);
            $last10     = substr($cleanPhone, -10);
            // .240 (whatsapp-4): si dos clientes comparten esos 10 dígitos, el más viejo, como Shopify, el formulario y el pedido a mano
            $client = \App\Models\Client::where('phone', 'like', "%{$last10}")->orderBy('id')->first();

            if (!$client) {
                $tempId = (int) (microtime(true) * 1000); 
                $client = \App\Models\Client::create([
                    'phone' => '+' . $cleanPhone,
                    'customer_id' => $tempId,
                    'customer_number' => $tempId,
                    'first_name' => '📱 Lead ' . $last10,
                ]);
            }

            // El formulario sin terminar (5B): «No, gracias» para todo. Se anota ANTES del reparto y sin anotar que escribió
            // (last_whatsapp_received_at): no se le busca vendedora, ni ahora ni con «Repartir al abrir», y el chat no va a
            // «Atención» (no hay nada que hacer). Si algo de esto falla, el mensaje sigue el camino de siempre
            try {
                if (\App\Services\Storefront\AbandonedMessages::isNoThanks($buttonId, $buttonText, $contextId)) {
                    app(\App\Services\Storefront\AbandonedMessages::class)->noThanks($client, $from, $buttonId, $messageId, $body);

                    return response()->json(['status' => 'success']);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('WA_HOOK_ABANDONED_NO_THANKS_ERROR: ' . $e->getMessage());
            }

            // REGLA DE ASIGNACIÓN POR NÚMERO DE ORDEN EN EL MENSAJE
            // 🛑 Solo reasignar si hay alguna tienda abierta ahora mismo.
            // .182: una ubicación ("📍 Ubicación: …maps?q=10.4806,…") no trae un número de pedido: sus cifras no reasignan el chat
            if (!empty($body) && $location === null && \App\Services\CrmAssignmentService::isAnyShopOpen()) {
                // Buscar patrón #1234 o solo 1234 (mínimo 4 dígitos)
                if (preg_match('/#?(\d{4,10})/', $body, $matches)) {
                    $orderNum = $matches[1];
                    $foundOrder = \App\Models\Order::where('order_number', $orderNum)
                        ->orWhere('id', $orderNum)
                        ->first();
                    
                    if ($foundOrder && $foundOrder->agent_id && !\App\Services\CrmAssignmentService::agentIsGone($foundOrder->agent_id)) {
                        $client->update(['agent_id' => $foundOrder->agent_id]);
                        
                        // Sync active conversation
                        \App\Models\WhatsappConversation::where('client_id', $client->id)
                            ->where('status', 'open')
                            ->update(['agent_id' => $foundOrder->agent_id]);

                        \Illuminate\Support\Facades\Log::info("WA_HOOK: Re-asignado cliente {$client->id} y conversación al agente {$foundOrder->agent_id} por mención de orden #{$orderNum}");
                    }
                }
            }

            // assignNextAgent() internamente también verifica si hay tiendas abiertas.
            // .240 (whatsapp-1): manda la dueña del chat (WhatsApp\ChatOwner), no solo clients.agent_id. Si no tiene, o es una
            // vendedora desactivada (también la de un cliente que ya compró), pasa a otra del turno. Con todo cerrado espera al
            // reparto al abrir (whatsapp:repartir-leads, regla 57)
            $owner = \App\Services\WhatsApp\ChatOwner::of($client);
            if ($owner === null || \App\Services\CrmAssignmentService::agentIsGone($owner)) {
                \App\Services\CrmAssignmentService::assignNextAgent($client);
            }

            $receivedAt = now();
            $client->update(['last_whatsapp_received_at' => $receivedAt, 'last_interaction_at' => $receivedAt]);

            // Link to active order if exists
            $order = \App\Models\Order::where('client_id', $client->id)
                ->whereHas('status', function($q) { 
                    $q->whereNotIn('description', ['Entregado', 'Cancelado', 'Rechazado']); 
                })
                ->orderBy('created_at', 'desc')->first();

            $orderId = $order ? $order->id : null;

            // CLIENTE (S4 «¿Te lo entregaron?»): lo que contesta a la pregunta va a ESE pedido aunque esté cancelado; y lo que
            // escribe en las 72 horas siguientes, si no tiene otro pedido abierto, también (para que lo lea su vendedora)
            // (revisión 2: todo adentro del try: si algo de esto falla, el mensaje del cliente igual se guarda)
            $question = null;
            $deliveryCheck = null;
            try {
                $question = app(\App\Services\Clients\DeliveryQuestion::class);
                // por el teléfono que escribe (no por el registro del cliente: puede estar repetido)
                $deliveryCheck = $question->checkFor($contextId, $from);
                if ($deliveryCheck) {
                    $orderId = (int) $deliveryCheck->order_id;
                } elseif (!$orderId && ($recent = $question->recentCheck($from))) {
                    $orderId = (int) $recent->order_id;
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('WA_HOOK_DELIVERY_CHECK_ERROR: ' . $e->getMessage());
            }
            
            // El formulario sin terminar (5B): si le escribimos por un formulario sin terminar, la tanda se para y, una vez, una
            // línea gris del sistema antes de su mensaje dice qué dejó (que toque «Terminar mi pedido»)
            try {
                app(\App\Services\Storefront\AbandonedMessages::class)->onReply($client, $from);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('WA_HOOK_ABANDONED_REPLY_ERROR: ' . $e->getMessage());
            }

            // Save Message — always mark as incoming_message (activates requires_attention)
            $msg = WhatsappMessage::updateOrCreate(['message_id' => $messageId], [
                'order_id'       => $orderId,
                'client_id'      => $client->id,
                'body'           => $body ?: '',
                'media'          => $mediaPath ? ['link' => $mediaPath, 'type' => $type] : null,
                'is_from_client' => true,
                'message_type'   => WhatsappMessage::TYPE_INCOMING,
                'status'         => 'delivered',
                'sent_at'        => $receivedAt,
            ]);

            // Recalculate bucket → requires_attention because client just wrote
            ConversationBucketService::recalculate($client->id);

            $msg->refresh()->load('client', 'order');

            // .182: la ubicación que manda el cliente queda sola en su pedido a domicilio (la vendedora ya no la copia)
            if ($location !== null && $order) {
                try {
                    app(\App\Services\Orders\WhatsappLocation::class)->apply($order, $location[0], $location[1]);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('WA_HOOK_LOCATION_ERROR: ' . $e->getMessage());
                }
            }

            // CLIENTE (S4): el botón de la pregunta se anota («Sí, me lo entregaron»: las gracias y la alarma, una vez por pedido);
            // un texto queda para que lo lea una persona. Antes del aviso en vivo, para que no le llegue a la agencia
            try {
                $question?->onIncoming($msg, $deliveryCheck, $buttonId, $buttonText);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('WA_HOOK_DELIVERY_ANSWER_ERROR: ' . $e->getMessage());
            }

            // La IA como primera línea, etapa B («Confirmar con el botón», sin IA): el «Sí, confirmar pedido» de la confirmación
            // de n8n, la respuesta a cómo paga y la ubicación; cualquier otra cosa que escriba pasa el pedido a su vendedora. Antes
            // del aviso en vivo, para que le llegue a quien queda con el pedido. Si falla, el mensaje igual queda guardado
            try {
                app(\App\Services\Attention\ConfirmByButton::class)->onIncoming($msg, $contextId, $buttonId, $buttonText, $location);
                $msg->load('client', 'order');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('WA_HOOK_BUTTON_CONFIRM_ERROR: ' . $e->getMessage());
            }

            // La IA en WhatsApp, etapa D («La IA atiende sola», de noche y en lo simple): solo anota el mensaje; decide y contesta
            // atencion:responder-sola, cada minuto (nunca desde aquí). Apagada, en horario o sin la clave de la firma, nada.
            // Cuántos mensajes traía el aviso: de cada aviso se guarda solo el primero (whatsapp-7) y no se contesta a medias
            try {
                $batch = 0;
                foreach ((array) ($payload['entry'] ?? []) as $entry) {
                    foreach ((array) ($entry['changes'] ?? []) as $change) {
                        $batch += count((array) ($change['value']['messages'] ?? []));
                    }
                }
                $tapped = trim((string) $buttonId) !== '' || trim((string) $buttonText) !== '' || isset($messageData['interactive']);
                app(\App\Services\Attention\NightAttendant::class)->onIncoming($msg, $signature, $tapped, $batch);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('WA_HOOK_NIGHT_ATTENDANT_ERROR: ' . $e->getMessage());
            }

            event(new \App\Events\WhatsappMessageReceived($msg));
            
            // 🚀 OFFICIAL BRIDGE: Trigger system webhooks for this event
            try {
                $webhookService = new \App\Services\WebhookService();
                
                $webhookData = [
                    'message_id'   => $messageId,
                    'from'         => $from,
                    'body'         => $body,
                    'type'         => $buttonId ? 'button' : $type,
                    'received_at'  => $receivedAt->toDateTimeString(),
                    'client'       => [
                        'id'    => $client->id,
                        'name'  => $client->first_name . ' ' . $client->last_name,
                        'phone' => $client->phone,
                    ],
                    'order' => $order ? [
                        'id'           => $order->id,
                        'order_id'     => $order->order_id,
                        'order_number' => $order->order_number,
                        'status'       => $order->status?->description,
                    ] : null,
                    'agent' => $client->agent_id ? [
                        'id'   => $client->agent_id,
                        'name' => $client->agent?->name,
                    ] : null,
                    'raw_payload'  => $payload
                ];

                if ($buttonId) {
                    $webhookData['button_id']   = $buttonId;
                    $webhookData['button_text'] = $buttonText;
                }

                $webhookService->trigger('whatsapp.message_received', $webhookData);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning("WhatsApp_Webhook_Bridge_Error: " . $e->getMessage());
            }

            return response()->json(['status' => 'success']);

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('WA_HOOK_ERROR: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

}


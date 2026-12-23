<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\WhatsappMessage;
use App\Models\Order;
use App\Services\Attention\ReplySuggester;
use App\Services\WhatsAppService;
use App\Services\WhatsApp\ChatOwner;

class WhatsappMessageController extends Controller
{
    public function index(Request $request, $orderId)
    {
        $perPage = $request->query('per_page', 20);
        $order = Order::findOrFail($orderId);
        
        $user = auth()->user();
        if (!$user->relationLoaded('role')) $user->load('role');
        $isAdmin = in_array($user->role->description ?? '', ['Admin', 'Manager', 'Gerente', 'Master']);

        // Permission check
        if (!$isAdmin) {
            $isOrderAgent = (int)$order->agent_id === (int)$user->id;
            
            $isClientAgent = \App\Models\Client::where('id', $order->client_id)
                ->where(function ($q) use ($user) {
                    $q->where('agent_id', $user->id)
                      ->orWhereHas('whatsappConversations', function ($cq) use ($user) {
                          $cq->where('agent_id', $user->id)
                             ->where('status', 'open');
                      });
                })->exists();

            if (!$isOrderAgent && !$isClientAgent) {
                return response()->json(['message' => 'No tienes permiso para ver los mensajes de esta orden.'], 403);
            }
        }

        $messages = WhatsappMessage::where('client_id', $order->client_id)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json($messages);
    }

    public function store(Request $request, $orderId)
    {
        $request->validate([
            'body' => 'required|string',
            'is_from_client' => 'boolean',
            'template_name' => 'nullable|string',
            'vars' => 'nullable|array',
            'header_vars' => 'nullable|array', // los del título, aparte (23/12/2026)
        ]);

        $order = Order::with('client')->findOrFail($orderId);
        
        $user = auth()->user();
        if (!$user->relationLoaded('role')) $user->load('role');
        $isAdmin = in_array($user->role->description ?? '', ['Admin', 'Manager', 'Gerente', 'Master']);

        if (!$isAdmin) {
            $isOrderAgent = (int)$order->agent_id === (int)$user->id;
            $isClientAgent = \App\Models\Client::where('id', $order->client_id)
                ->where(function ($q) use ($user) {
                    $q->where('agent_id', $user->id)
                      ->orWhereHas('whatsappConversations', function ($cq) use ($user) {
                          $cq->where('agent_id', $user->id)
                             ->where('status', 'open');
                      });
                })->exists();

            if (!$isOrderAgent && !$isClientAgent) {
                return response()->json(['message' => 'No tienes permiso para enviar mensajes en esta orden.'], 403);
            }
        }

        $renderedBody = $request->body;
        $components = [];
        $vars = $request->vars ?? [];
        $headerVars = $request->header_vars;
        $tpl = null;
        $service = new WhatsAppService();

        if ($request->filled('template_name')) {
            $tpl = \App\Models\WhatsappTemplate::where('name', $request->template_name)->first();
            // El título largo se frena antes de crear el mensaje: Meta lo rechaza y el chat quedaba como contestado
            if (!$request->boolean('is_from_client') && ($problem = \App\Models\WhatsappTemplate::headerProblem($tpl, $vars, $headerVars))) {
                return response()->json(['message' => $problem], 422);
            }
            if ($tpl) {
                $renderedBody = $tpl->render($vars, $headerVars);
            }
        }

        $message = WhatsappMessage::create([
            'order_id' => $order->id,
            'client_id' => $order->client_id,
            'body' => $renderedBody,
            'is_from_client' => $request->input('is_from_client', false),
            'message_type'   => $request->input('is_from_client', false) ? WhatsappMessage::TYPE_INCOMING : WhatsappMessage::TYPE_AGENT,
            'status' => 'sending',
            'sent_at' => now(),
        ]);

        if (!$message->is_from_client) {
            if ($request->filled('template_name')) {
                // .240 (whatsapp-14): la plantilla se arma igual que en «WhatsApp CRM» (WhatsappTemplate::sendComponents). Antes
                // aquí se le ponía vars[0] a un encabezado de texto fijo (sin {{n}}) y Meta la rechazaba. Una plantilla con foto en
                // el encabezado sigue sin salir, como en el CRM (ver sendComponents)
                $components = \App\Models\WhatsappTemplate::sendComponents($tpl, is_array($vars) ? $vars : [], $headerVars);
                $result = $service->sendTemplate($order->client->phone, $request->template_name, 'es', $components);
            } else {
                $result = $service->sendMessage($order->client->phone, $message->body);
            }

            if ($result && isset($result['messages'][0]['id'])) {
                $message->update(['message_id' => $result['messages'][0]['id'], 'status' => 'sent']);
            } else {
                $message->update(['status' => 'failed'] + WhatsAppService::failureFields($result));
            }
        }

        $message->refresh();
        // La IA en WhatsApp, etapa C: lo que hizo la vendedora con la sugerencia (la usó tal cual, la cambió o la ignoró)
        if (!$message->is_from_client) {
            ReplySuggester::resolve($message, $request->integer('suggestion_id') ?: null, (int) $user->id);
        }
        $bucket = \App\Services\ConversationBucketService::recalculate($order->client_id);
        // .240 (whatsapp-12): contestar desde el chat del pedido también deja leído el chat para todas, con el aviso en vivo
        if (!$message->is_from_client && $order->client) {
            ChatOwner::readOnReply($order->client, $bucket);
        }
        event(new \App\Events\WhatsappMessageReceived($message));

        return response()->json($message, 201);
    }

    public function sendMedia(Request $request, $orderId)
    {
        $request->validate(['file' => 'required|file|max:15000']);
        $order = Order::with('client')->findOrFail($orderId);

        $user = auth()->user();
        if (!$user->relationLoaded('role')) $user->load('role');
        $isAdmin = in_array($user->role->description ?? '', ['Admin', 'Manager', 'Gerente', 'Master']);

        if (!$isAdmin) {
            $isOrderAgent = (int)$order->agent_id === (int)$user->id;
            $isClientAgent = \App\Models\Client::where('id', $order->client_id)
                ->where(function ($q) use ($user) {
                    $q->where('agent_id', $user->id)
                      ->orWhereHas('whatsappConversations', function ($cq) use ($user) {
                          $cq->where('agent_id', $user->id)
                             ->where('status', 'open');
                      });
                })->exists();

            if (!$isOrderAgent && !$isClientAgent) {
                return response()->json(['message' => 'No tienes permiso para enviar multimedia en esta orden.'], 403);
            }
        }
        $file = $request->file('file');
        $path = $file->store('whatsapp_media', 'public');
        
        $service = new WhatsAppService();
        $fullPath = storage_path('app/public/' . $path);

        // 🔥 Tarea 11: formato que acepte WhatsApp (convierte videos .mov/.webm/HEVC a MP4)
        try {
            [$fullPath, $mime, $type] = $service->prepareMedia($fullPath, $file->getMimeType());
            $path = dirname($path) . '/' . basename($fullPath);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $upload = $service->uploadMedia($fullPath, $mime);
        if ($upload && isset($upload['id'])) {
            $result = $service->sendMedia($order->client->phone, $upload['id'], $type, $request->caption);
            if ($result && isset($result['messages'][0]['id'])) {
                $msg = WhatsappMessage::create([
                    'order_id' => $order->id,
                    'client_id' => $order->client_id,
                    'is_from_client' => false,
                    'message_type'   => WhatsappMessage::TYPE_AGENT,
                    'body' => $request->caption ?? "Archivo {$type}",
                    'media' => asset('storage/' . $path),
                    'status' => 'sent',
                    'message_id' => $result['messages'][0]['id'],
                    'sent_at' => now(),
                ]);
                // un archivo también es contestar: la sugerencia de la IA, si había una, quedó ignorada
                ReplySuggester::resolve($msg, null, (int) $user->id);
                $bucket = \App\Services\ConversationBucketService::recalculate($order->client_id);
                // .240 (whatsapp-12): mandar un archivo también es contestar: el chat queda leído para todas
                if ($order->client) {
                    ChatOwner::readOnReply($order->client, $bucket);
                }
                event(new \App\Events\WhatsappMessageReceived($msg));
                return response()->json($msg, 201);
            }
        }
        $error = $service->lastError ? "WhatsApp rechazó el archivo: {$service->lastError}" : 'Error al enviar el archivo.';
        return response()->json(['error' => $error, 'message' => $error], 500);
    }

    /**
     * La IA en WhatsApp, etapa C: la respuesta que sugiere la IA para el último mensaje del cliente, la misma que en «WhatsApp
     * CRM» (una sola por mensaje). La piden quienes usan este chat (las mismas reglas que ver los mensajes): nunca la agencia
     * ni el repartidor. La IA no manda nada.
     */
    public function suggestion($orderId)
    {
        $order = Order::with('client')->findOrFail($orderId);
        $user = auth()->user();
        if (!$this->canUseChat($order, $user)) {
            return response()->json(['message' => 'No tienes permiso para ver los mensajes de esta orden.'], 403);
        }
        if (!$order->client) {
            return response()->json(['state' => 'nothing', 'message_id' => null, 'suggestion' => null]);
        }

        return response()->json(app(ReplySuggester::class)->forClient($order->client, $order, $user));
    }

    /** Quién usa el chat del pedido: el Admin, el Gerente y el Master; la vendedora del pedido o la del cliente (como index). */
    private function canUseChat(Order $order, $user): bool
    {
        if (!$user->relationLoaded('role')) {
            $user->load('role');
        }
        if (in_array($user->role->description ?? '', ['Admin', 'Manager', 'Gerente', 'Master'], true)) {
            return true;
        }
        if ((int) $order->agent_id === (int) $user->id) {
            return true;
        }

        return \App\Models\Client::where('id', $order->client_id)
            ->where(fn ($q) => $q->where('agent_id', $user->id)
                ->orWhereHas('whatsappConversations', fn ($cq) => $cq->where('agent_id', $user->id)->where('status', 'open')))
            ->exists();
    }

    public function markAsRead($orderId)
    {
        $order = Order::findOrFail($orderId);
        
        $user = auth()->user();
        if (!$user->relationLoaded('role')) $user->load('role');
        $isAdmin = in_array($user->role->description ?? '', ['Admin', 'Manager', 'Gerente', 'Master']);

        if (!$isAdmin) {
            $isOrderAgent = (int)$order->agent_id === (int)$user->id;
            $isClientAgent = \App\Models\Client::where('id', $order->client_id)
                ->where(function ($q) use ($user) {
                    $q->where('agent_id', $user->id)
                      ->orWhereHas('whatsappConversations', function ($cq) use ($user) {
                          $cq->where('agent_id', $user->id)
                             ->where('status', 'open');
                      });
                })->exists();

            if (!$isOrderAgent && !$isClientAgent) {
                return response()->json(['message' => 'Unauthorized'], 403);
            }
        }

        // .240 (whatsapp-12; dueño, 14/12/2026): al abrirlo, solo la vendedora del pedido o la dueña del chat marca leído. El
        // Admin, el Gerente y el Master que solo miran no se lo quitan a la vendedora (contestar sí: ChatOwner::readOnReply)
        $client = $order->client_id ? \App\Models\Client::find($order->client_id) : null;
        $isOwner = (int) $order->agent_id === (int) $user->id || ($client && ChatOwner::of($client) === (int) $user->id);
        if (!$isOwner) {
            return response()->json(['status' => 'success', 'marked' => false]);
        }

        WhatsappMessage::where('order_id', $orderId)->where('is_from_client', true)->update(['status' => 'read']);
        \App\Services\ConversationBucketService::recalculate($order->client_id);
        event(new \App\Events\OrderUpdated($order));
        return response()->json(['status' => 'success', 'marked' => true]);
    }
}

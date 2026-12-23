<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Client;
use App\Models\Order;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappChatHandoff;
use App\Services\Attention\ReplySuggester;
use App\Services\ConversationBucketService;
use App\Services\WhatsApp\ChatOwner;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

/**
 * WhatsApp CRM v2 — Lógica de permisos simplificada y robusta.
 *
 * REGLA DE ORO (la ORDEN manda, no clients.agent_id):
 *  - Un agente ve un chat si la ÚLTIMA ORDEN CON DUEÑA del cliente tiene agent_id = user.id.
 *    (Una orden posterior sin asignar NO le quita la propiedad a la última dueña real.)
 *  - Si el cliente NO tiene ninguna orden asignada (lead puro o pedido aún sin vendedora)
 *    y clients.agent_id = user.id, también lo ve.
 *  - Admin/Gerente ven TODO.
 *  - La Líder ve, además, los chats de las vendedoras de su grupo (Fran, 2026-10-02): con
 *    ?scope=group todos, o con ?seller_id= los de una, igual que en el Kanban.
 *
 * clients.agent_id se desincroniza (round-robin de leads + mass-updates de cierre de
 * tienda), por eso NO se usa para decidir propiedad de clientes que ya tienen órdenes.
 * Esta regla se aplica igual en TODOS los métodos.
 *
 * .240 (dueño, 14/12/2026): antes de todo eso manda la dueña puesta a mano o por reemplazo (clients.chat_agent_id:
 * «Reasignar Agente» con el pedido cerrado, o el cliente de una vendedora desactivada que escribió). La regla vive en un solo
 * lugar, WhatsApp\ChatOwner (también el aviso en vivo, el leído y el reparto).
 */
class WhatsappCrmController extends Controller
{
    // ─── Roles que ven todo sin restricción ──────────────────────────────────
    private const SUPER_ROLES = ['admin', 'manager', 'gerente', 'master'];

    /**
     * Determina si el usuario autenticado tiene rol de super-admin.
     */
    private function isAdmin(): bool
    {
        $user = Auth::user();
        if (!$user->relationLoaded('role')) {
            $user->load('role');
        }
        $roleName = $user->role ? strtolower(trim($user->role->description)) : '';
        return in_array($roleName, self::SUPER_ROLES);
    }

    /** Vendedoras del grupo que lidera (ella incluida), o null si no es Líder. */
    private function teamIds($user): ?array
    {
        $role = $user->role ? strtolower(trim($user->role->description)) : '';
        if (!str_contains($role, 'vende') || !($group = $user->ledGroup())) {
            return null;
        }

        return $group->openMembers()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * De quién pide ver chats una vendedora: los suyos, o si es Líder y pide ?scope=group, los de su
     * grupo (o con ?seller_id= los de una de ellas). Un seller_id de fuera del grupo no devuelve nada.
     *
     * @return int[]
     */
    private function requestedOwners(Request $request, $user): array
    {
        if ($request->query('scope') !== 'group' || ($team = $this->teamIds($user)) === null) {
            return [(int) $user->id];
        }
        if ($request->filled('seller_id')) {
            $seller = (int) $request->query('seller_id');

            return in_array($seller, $team, true) ? [$seller] : [];
        }

        return $team;
    }

    /**
     * Aplica el filtro de visibilidad al query de Client.
     * Centralizado para ser reutilizado en todos los métodos.
     *
     * .240: la regla vive en WhatsApp\ChatOwner::scope (la dueña puesta a mano o por reemplazo; si no hay, la ORDEN manda,
     * como dice el comentario de arriba: la del último pedido con vendedora, o la del lead si nunca tuvo uno).
     *
     * @param  mixed  $userOrId  una usuaria, un id o una lista de ids (la Líder con su grupo)
     */
    private function applyVisibilityScope($query, $userOrId): void
    {
        $userId = is_object($userOrId) ? [(int) $userOrId->id] : array_map('intval', (array) $userOrId);

        ChatOwner::scope($query, $userId);
    }

    /**
     * Aplica el filtro de bucket (atención / seguimiento / cerrado) a un query de Client.
     * Refleja exactamente la lógica de ConversationBucketService::calculateBucket en SQL.
     * Centralizado para reutilizar tanto en el listado como en el conteo de badges.
     *
     * .240 (whatsapp-16; dueño, 14/12/2026: «persona contra automático»): se mira el último mensaje QUE CUENTA
     * (WhatsappMessage::countsForBucket: del cliente o de una persona nuestra), no el último de cualquiera. «Seguimiento» y
     * «Cerrados» también toman al chat sin ningún mensaje que cuente (por ejemplo, un cliente que nunca escribió y solo recibió
     * la confirmación de n8n y «Orden Entregado»), como calculateBucket.
     */
    private function applyBucketFilter($query, string $bucket, ?string $since = null): void
    {
        $since ??= WhatsappMessage::humanOnlySince();
        [$last, $lastBindings] = WhatsappMessage::lastCountingSql($since);
        [$exists, $existsBindings] = WhatsappMessage::countingExistsSql($since);

        $query->where(function ($q) use ($bucket, $last, $lastBindings, $exists, $existsBindings) {
            // CASO A: El bucket está forzado manualmente en la tabla whatsapp_conversations
            $q->whereExists(function ($sub) use ($bucket) {
                $sub->select(DB::raw(1))
                    ->from('whatsapp_conversations')
                    ->whereColumn('whatsapp_conversations.client_id', 'clients.id')
                    ->where('whatsapp_conversations.status', 'open')
                    ->where('whatsapp_conversations.is_manual_bucket', true)
                    ->where('whatsapp_conversations.conversation_bucket', $bucket);
            })
            // CASO B: No es manual (o no tiene registro manual), seguimos la lógica automática
            ->orWhere(function ($sq) use ($bucket, $last, $lastBindings, $exists, $existsBindings) {
                // Asegurar que NO haya un bloqueo manual de OTRO bucket
                $sq->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('whatsapp_conversations')
                        ->whereColumn('whatsapp_conversations.client_id', 'clients.id')
                        ->where('whatsapp_conversations.status', 'open')
                        ->where('whatsapp_conversations.is_manual_bucket', true);
                });

                // Respuesta nuestra (lo último que cuenta), o todavía nada que cuente
                $ours = fn ($w) => $w->whereRaw("0 = {$last}", $lastBindings)->orWhereRaw("NOT {$exists}", $existsBindings);

                // Lógica automática según el bucket solicitado
                if ($bucket === 'requires_attention') {
                    $sq->whereRaw("1 = {$last}", $lastBindings);
                } elseif ($bucket === 'closed') {
                    $sq->where($ours)
                       ->whereHas('latestOrder.status', function ($osq) {
                           $osq->whereIn('description', ['Entregado', 'Cancelado', 'Rechazado']);
                       });
                } elseif ($bucket === 'follow_up') {
                    $sq->where($ours)
                    // Y NO debe ser un pedido cerrado (porque cerrado gana a seguimiento)
                    ->whereDoesntHave('latestOrder.status', function ($osq) {
                        $osq->whereIn('description', ['Entregado', 'Cancelado', 'Rechazado']);
                    });
                }
            });
        });
    }

    /**
     * Verifica si el agente tiene acceso a un cliente específico.
     * Retorna true si tiene acceso, false si no.
     */
    private function hasAccessToClient(int $clientId, $user): bool
    {
        if ($this->isAdmin()) {
            return Client::where('id', $clientId)->exists();
        }

        $query = Client::where('id', $clientId);
        // La Líder también abre y contesta los chats de su grupo
        $this->applyVisibilityScope($query, $this->teamIds($user) ?? $user);
        
        return $query->exists();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /whatsapp-crm/conversations
    // ─────────────────────────────────────────────────────────────────────────
    /**
     * Lista de conversaciones para la sidebar del CRM v2.
     * El servidor filtra por permisos — el frontend recibe SOLO lo que le corresponde.
     */
    public function index(Request $request)
    {
        $user     = Auth::user();
        $isAdmin  = $this->isAdmin();

        $search    = $request->query('search');
        $bucket    = $request->query('bucket', 'all');
        $agentId   = $request->query('agent_id');
        $startDate = $request->query('start_date');
        $endDate   = $request->query('end_date');

        $query = Client::query();

        // 1. Solo clientes con al menos un mensaje de WhatsApp
        $query->whereHas('whatsappMessages');

        // 2. Visibilidad — el núcleo del nuevo sistema
        $owners = $isAdmin ? null : $this->requestedOwners($request, $user);
        if (!$isAdmin) {
            $this->applyVisibilityScope($query, $owners);
        } else {
            // Admin puede filtrar por agente específico
            if ($agentId) {
                $this->applyVisibilityScope($query, $agentId);
            }
        }

        // 3. Búsqueda por nombre, teléfono o número de orden
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('phone', 'like', "%{$search}%")
                  ->orWhere('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhereHas('orders', function ($oq) use ($search) {
                      $oq->where('name', 'like', "%{$search}%")
                         ->orWhere('order_number', 'like', "%{$search}%");
                  });
            });
        }

        // 4. Filtro por bucket (BASADO EN ÚLTIMA INTERACCIÓN + MANUAL)
        // .240: desde cuándo cuenta solo lo de una persona (un solo ajuste leído para todo el listado)
        $since = WhatsappMessage::humanOnlySince();
        if ($bucket && $bucket !== 'all') {
            $this->applyBucketFilter($query, $bucket, $since);
        }

        // 5. Filtro por rango de fecha
        if ($startDate) {
            $query->where('last_interaction_at', '>=', $startDate . ' 00:00:00');
        }
        if ($endDate) {
            $query->where('last_interaction_at', '<=', $endDate . ' 23:59:59');
        }

        // 6. Contadores de mensajes no leídos
        $query->withCount(['whatsappMessages as unread_count' => function ($q) {
            $q->where('is_from_client', true)->where('status', '!=', 'read');
        }]);
        
        $sortBy = $request->query('sort_by', 'latency');

        // 7. Orden dinámico
        if ($sortBy === 'unread') {
            // .240 (whatsapp-16): las prioridades miran el último mensaje QUE CUENTA, como las pestañas. Igual que antes, los
            // cerrados van con «Seguimiento» (prioridad 2)
            [$last, $lastBindings] = WhatsappMessage::lastCountingSql($since);
            [$exists, $existsBindings] = WhatsappMessage::countingExistsSql($since);
            $query->orderByRaw("CASE
                /* PRIORIDAD 1: Atención (Manual o Automático) */
                WHEN (
                    EXISTS (SELECT 1 FROM whatsapp_conversations WHERE client_id = clients.id AND status = 'open' AND is_manual_bucket = 1 AND conversation_bucket = 'requires_attention')
                    OR (
                        NOT EXISTS (SELECT 1 FROM whatsapp_conversations WHERE client_id = clients.id AND status = 'open' AND is_manual_bucket = 1)
                        AND 1 = {$last}
                    )
                ) THEN 1
                /* PRIORIDAD 2: Seguimiento (Manual o Automático) */
                WHEN (
                    EXISTS (SELECT 1 FROM whatsapp_conversations WHERE client_id = clients.id AND status = 'open' AND is_manual_bucket = 1 AND conversation_bucket = 'follow_up')
                    OR (
                        NOT EXISTS (SELECT 1 FROM whatsapp_conversations WHERE client_id = clients.id AND status = 'open' AND is_manual_bucket = 1)
                        AND (
                            0 = {$last}
                            OR NOT {$exists}
                        )
                    )
                ) THEN 2
                ELSE 3 END", array_merge($lastBindings, $lastBindings, $existsBindings))
                ->orderBy('unread_count', 'desc');
        }
        
        $query->orderByRaw('COALESCE(last_interaction_at, last_whatsapp_received_at, created_at) DESC');

        // 8. Eager load relaciones necesarias
        $paginator = $query
            ->with(array_merge([
                'activeWhatsappConversation', // Usar la relación activa que creamos
                'latestWhatsappMessage',
                'latestOrder.status',
                'latestOrder.agent',
                'latestOrder.products.product',
                'latestOrder.city',
                'latestOrder.province',
                'latestOrder.client',
                'agent',
                // .240: la pestaña sale del último mensaje que cuenta; la dueña del chat (puesta, o la del último pedido con vendedora)
                'latestCountingWhatsappMessage',
                'lastAssignedOrder.agent',
            ], ChatOwner::enabled() ? ['chatAgent'] : []))
            ->paginate(50);

        // 9. Transformar la respuesta
        $bucketCounts = ['requires_attention' => 0, 'follow_up' => 0, 'closed' => 0];
        // .240: «Ver Orden» solo si el pedido es de quien mira (o de su grupo, la líder), o si mira el Admin o el Gerente (la misma
        // regla de OrderAccess::can, sin una consulta por fila). La nueva dueña de un chat cuyo pedido cerrado es de otra no lo abre
        $canOpen = $isAdmin ? null : ($this->teamIds($user) ?? [(int) $user->id]);
        // negocio-3: los pedidos de antes del último de cada cliente de la página, en una sola consulta (la línea de arriba del chat)
        $histories = app(\App\Services\Orders\ClientHistory::class)->forOrders($paginator->getCollection()->pluck('latestOrder')->filter()->all());

        $paginator->getCollection()->transform(function ($client) use (&$bucketCounts, $canOpen, $histories) {
            $conversation = $client->activeWhatsappConversation;
            $latestMsg    = $client->latestWhatsappMessage;
            $order        = $client->latestOrder;
            // .240 (whatsapp-1): la dueña del chat, como ChatOwner::of pero con lo que ya se cargó
            $owner        = ($client->chat_agent_id ? $client->chatAgent : null)
                ?? $client->lastAssignedOrder?->agent
                ?? $client->agent;

            // Lógica CENTRALIZADA Y ESTRICTA (Vía Service)
            // .240 (whatsapp-16): con el último mensaje que cuenta (lo de una persona), no con el último de cualquiera
            $bucketName = ConversationBucketService::calculateBucket(
                $conversation ?? new WhatsappConversation(['client_id' => $client->id]),
                $client->latestCountingWhatsappMessage,
                $order
            );

            if (isset($bucketCounts[$bucketName])) $bucketCounts[$bucketName]++;

            $productsTitle = '';
            if ($order && $order->products) {
                $productsTitle = $order->products->map(function ($p) {
                    return ($p->product->name ?? 'Producto') . " (x{$p->quantity})";
                })->implode(', ');
            }

            return [
                'client_id'           => $client->id,
                'client_name'         => trim($client->first_name . ' ' . $client->last_name),
                'client_phone'        => $client->phone,
                'agent_id'            => $client->agent_id,
                'agent_name'          => $client->agent?->names,
                'chat_agent_id'       => $owner?->id,
                'chat_agent_name'     => $owner?->names,
                'is_lead'             => !$order,
                'is_window_open'      => $client->isWhatsappWindowOpen(),
                'unread_count'        => $client->unread_count,
                'last_message'        => $latestMsg?->body ?? 'Sin mensajes',
                'last_message_at'     => $latestMsg?->sent_at ?? $client->created_at,
                // Revisión en pantalla (16/12/2026): el tipo de verdad (de una persona, automático o aviso del sistema): la tarjeta
                // ponía «Tú:» delante de cualquier mensaje que no era del cliente
                'last_message_type'   => !$latestMsg ? WhatsappMessage::TYPE_AGENT
                    : ($latestMsg->is_from_client ? WhatsappMessage::TYPE_INCOMING
                        : (in_array($latestMsg->message_type, [WhatsappMessage::TYPE_AUTOMATED, WhatsappMessage::TYPE_SYSTEM], true)
                            ? $latestMsg->message_type : WhatsappMessage::TYPE_AGENT)),
                'conversation_bucket' => $bucketName,
                'conversation_id'     => $conversation?->id,
                // negocio-3: los pedidos de antes de su último pedido (el del chat); si el último es un cambio o una devolución, todos los
                // normales; null en un lead
                'history'             => $order ? ($histories[$order->id] ?? null) : null,
                'order'               => $order ? [
                    'id'              => $order->id,
                    'order_number'    => $order->order_number ?? $order->name,
                    'status'          => $order->status?->description,
                    'status_id'       => $order->status_id,
                    'products_summary'=> $productsTitle,
                    'total_usd'       => $order->current_total_price,
                    'total_ves'       => $order->ves_price,
                    'bcv_equivalence' => $order->bcv_equivalence,
                    'agent_name'      => $order->agent?->names,
                    'created_at'      => $order->created_at,
                    'reset_count'     => $order->reset_count ?? 0,
                    'location'        => $order->city?->name ?? '-',
                    'address1'        => $order->client?->address1 ?? null,
                    'address2'        => $order->client?->address2 ?? null,
                    'can_open'        => $canOpen === null || in_array((int) $order->agent_id, $canOpen, true),
                ] : null,
            ];
        });

        // ── Contadores de buckets GLOBALES (para los badges del header) ─────────────────
        // Se cuentan a nivel de base de datos (1 query por bucket) en lugar de cargar
        // TODOS los clientes en memoria, lo que agotaba la RAM de PHP a medida que crecía
        // el volumen de conversaciones.
        $buildStatsQuery = function () use ($isAdmin, $owners, $agentId) {
            $q = Client::whereHas('whatsappMessages');
            if (!$isAdmin) { $this->applyVisibilityScope($q, $owners); }
            elseif ($agentId) { $this->applyVisibilityScope($q, $agentId); }
            return $q;
        };

        $totalCounts = [];
        foreach (['requires_attention', 'follow_up', 'closed'] as $b) {
            $bq = $buildStatsQuery();
            $this->applyBucketFilter($bq, $b, $since);
            $totalCounts[$b] = $bq->count();
        }

        return response()->json(array_merge($paginator->toArray(), [
            'bucket_counts' => $totalCounts,
        ], $this->isOwnerAdmin($user) ? [
            // .240 (whatsapp-2): el interruptor «Repartir al abrir», solo para el Admin
            'settings' => ['repartir_al_abrir' => \App\Services\CrmAssignmentService::distributeOn()],
        ] : []));
    }

    /** Solo el rol «Admin» (no el Gerente ni el Master): el interruptor «Repartir al abrir» (.240). */
    private function isOwnerAdmin($user): bool
    {
        if (!$user->relationLoaded('role')) {
            $user->load('role');
        }

        return $user->role?->description === 'Admin';
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PUT /whatsapp-crm/settings
    // ─────────────────────────────────────────────────────────────────────────
    /**
     * .240 (whatsapp-2, regla 57; dueño, 14/12/2026): «Repartir al abrir» encendido o apagado. Solo el Admin. Cada cambio
     * queda en la auditoría, como los interruptores de la .229.
     */
    public function updateSettings(Request $request)
    {
        $user = Auth::user();
        if (!$this->isOwnerAdmin($user)) {
            return response()->json(['message' => 'Solo el Admin cambia esto.'], 403);
        }
        $request->validate(['repartir_al_abrir' => 'required|boolean']);
        $before = \App\Services\CrmAssignmentService::distributeOn();
        $on = $request->boolean('repartir_al_abrir');
        if ($on !== $before) {
            \App\Models\Setting::set(\App\Services\CrmAssignmentService::SETTING_SWITCH, $on ? '1' : '0');
            try {
                \App\Models\InventoryAuditLog::record($on ? 'whatsapp_repartir_on' : 'whatsapp_repartir_off', 'setting', null, ['on' => $before], ['on' => $on]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'status' => true,
            'message' => $on ? 'Repartir al abrir: Encendido.' : 'Repartir al abrir: Apagado.',
            'settings' => ['repartir_al_abrir' => $on],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /whatsapp-crm/conversations/{client}/messages
    // ─────────────────────────────────────────────────────────────────────────
    public function show(int $clientId)
    {
        $user = Auth::user();

        if (!$this->hasAccessToClient($clientId, $user)) {
            return response()->json(['message' => 'Acceso denegado a este chat.'], 403);
        }

        $messages = WhatsappMessage::where('client_id', $clientId)
            ->orderBy('sent_at', 'asc')
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json($messages);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /whatsapp-crm/conversations/{client}/messages
    // ─────────────────────────────────────────────────────────────────────────
    public function store(Request $request, int $clientId)
    {
        $user = Auth::user();

        if (!$this->hasAccessToClient($clientId, $user)) {
            return response()->json(['message' => 'No tienes permiso para enviar mensajes a este cliente.'], 403);
        }

        $client = Client::findOrFail($clientId);

        // Validar ventana de 24h (solo para mensajes libres, no plantillas)
        if (!$request->filled('template_name')) {
            if (!$client->isWhatsappWindowOpen()) {
                // .240 (whatsapp-10): window_closed para que la pantalla pase a «24h vencida» y deje el texto en el cuadro
                return response()->json(['message' => 'Ventana de 24 horas cerrada. Usa una plantilla oficial.', 'window_closed' => true], 403);
            }
        }

        $latestOrder = Order::where('client_id', $client->id)
            ->orderBy('created_at', 'desc')
            ->first();

        $renderedBody = $request->body;
        $components   = [];
        $vars         = $request->vars ?? [];
        $headerVars   = is_array($request->header_vars) ? $request->header_vars : null; // los del título, aparte (23/12/2026)
        $tpl          = null;
        $service      = new \App\Services\WhatsAppService();

        if ($request->filled('template_name')) {
            $tpl = \App\Models\WhatsappTemplate::where('name', $request->template_name)->first();
            // El título largo se frena antes de crear el mensaje: Meta lo rechaza y el chat quedaba como contestado
            if ($problem = \App\Models\WhatsappTemplate::headerProblem($tpl, is_array($vars) ? $vars : [], $headerVars)) {
                return response()->json(['message' => $problem], 422);
            }
            if ($tpl) {
                $renderedBody = $tpl->render($vars, $headerVars);
            }
        }

        $message = WhatsappMessage::create([
            'order_id'       => $latestOrder?->id,
            'client_id'      => $client->id,
            'body'           => $renderedBody,
            'is_from_client' => false,
            'message_type'   => WhatsappMessage::TYPE_AGENT,
            'status'         => 'sending',
            'sent_at'        => now(),
        ]);

        // Enviar via API de WhatsApp
        if ($request->filled('template_name')) {
            // .240 (whatsapp-14): armada igual que en el chat del pedido (WhatsappTemplate::sendComponents)
            $components = \App\Models\WhatsappTemplate::sendComponents($tpl, is_array($vars) ? $vars : [], $headerVars);
            $result = $service->sendTemplate($client->phone, $request->template_name, 'es', $components);
        } else {
            $result = $service->sendMessage($client->phone, $message->body);
        }

        if ($result && isset($result['messages'][0]['id'])) {
            $message->update(['message_id' => $result['messages'][0]['id'], 'status' => 'sent']);
        } else {
            $message->update(['status' => 'failed'] + \App\Services\WhatsAppService::failureFields($result));
            Log::error('WHATSAPP_CRM_SEND_ERROR: ' . json_encode($result));
        }

        $client->update(['last_interaction_at' => now()]);
        $message->refresh();
        // La IA en WhatsApp, etapa C: lo que hizo la vendedora con la sugerencia (la usó tal cual, la cambió o la ignoró)
        ReplySuggester::resolve($message, $request->integer('suggestion_id') ?: null, (int) $user->id);

        $bucket = ConversationBucketService::recalculate($client->id);
        // .240 (whatsapp-12): contestar deja leído el chat para todas, y se avisa en vivo (la lista y el botón verde de «Órdenes»)
        ChatOwner::readOnReply($client, $bucket);
        event(new \App\Events\WhatsappMessageReceived($message));

        return response()->json($message, 201);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /whatsapp-crm/conversations/{client}/suggestion
    // ─────────────────────────────────────────────────────────────────────────
    /**
     * La IA en WhatsApp, etapa C: la respuesta que sugiere la IA para el último mensaje del cliente (una sola por mensaje).
     * La pide quien puede contestar este chat; la IA no manda nada: «Usar» la manda la vendedora como un mensaje suyo.
     * Apagada, sin nada que sugerir o en lo privado de «¿Te lo entregaron?», no trae sugerencia (state dice por qué).
     */
    public function suggestion(int $clientId)
    {
        $user = Auth::user();

        if (!$this->hasAccessToClient($clientId, $user)) {
            return response()->json(['message' => 'Acceso denegado a este chat.'], 403);
        }

        return response()->json(app(ReplySuggester::class)->forClient(Client::findOrFail($clientId), null, $user));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /whatsapp-crm/conversations/{client}/media
    // ─────────────────────────────────────────────────────────────────────────
    public function sendMedia(Request $request, int $clientId)
    {
        $request->validate(['file' => 'required|file|max:16384']);

        $user = Auth::user();

        if (!$this->hasAccessToClient($clientId, $user)) {
            return response()->json(['message' => 'No tienes permiso para enviar archivos a este cliente.'], 403);
        }

        $client  = Client::findOrFail($clientId);
        $file    = $request->file('file');
        $path    = $file->store('whatsapp_media', 'public');
        $fullPath = storage_path('app/public/' . $path);

        $service = new \App\Services\WhatsAppService();

        // 🔥 Tarea 11: formato que acepte WhatsApp (convierte videos .mov/.webm/HEVC a MP4)
        try {
            [$fullPath, $mime, $type] = $service->prepareMedia($fullPath, $file->getMimeType());
            $path = dirname($path) . '/' . basename($fullPath);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $upload = $service->uploadMedia($fullPath, $mime);

        if ($upload && isset($upload['id'])) {
            $send = $service->sendMedia($client->phone, $upload['id'], $type, $request->caption);
            if ($send && isset($send['messages'][0]['id'])) {
                $latestOrder = Order::where('client_id', $client->id)->orderBy('created_at', 'desc')->first();

                $msg = WhatsappMessage::create([
                    'order_id'       => $latestOrder?->id,
                    'client_id'      => $client->id,
                    'message_id'     => $send['messages'][0]['id'],
                    'body'           => $request->caption ?? "Archivo {$type}",
                    'is_from_client' => false,
                    'message_type'   => WhatsappMessage::TYPE_AGENT,
                    'status'         => 'sent',
                    'sent_at'        => now(),
                    'media'          => asset('storage/' . $path),
                ]);

                // un archivo también es contestar: la sugerencia de la IA, si había una, quedó ignorada
                ReplySuggester::resolve($msg, null, (int) $user->id);
                // .240 (whatsapp-12): contestar deja leído el chat para todas, con el aviso en vivo
                $bucket = ConversationBucketService::recalculate($client->id);
                ChatOwner::readOnReply($client, $bucket);
                event(new \App\Events\WhatsappMessageReceived($msg));

                return response()->json($msg, 201);
            }
        }

        return response()->json(['message' => $service->lastError ? "WhatsApp rechazó el archivo: {$service->lastError}" : 'Error al enviar el archivo.'], 500);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /whatsapp-crm/conversations/{client}/read
    // ─────────────────────────────────────────────────────────────────────────
    public function markAsRead(int $clientId)
    {
        $user = Auth::user();

        if (!$this->hasAccessToClient($clientId, $user)) {
            return response()->json(['message' => 'Acceso denegado.'], 403);
        }

        $client = Client::findOrFail($clientId);

        // .240 (whatsapp-12; dueño, 14/12/2026): solo la dueña del chat lo marca leído al abrirlo. El Admin, el Gerente, el Master
        // y la líder que solo miran no se lo quitan a la vendedora (antes la excepción era solo de la líder). Contestar sí lo
        // deja leído para todas (ChatOwner::readOnReply). Si el Admin es la dueña (un lead que le tocó en el roster), sí marca
        $own = Client::where('id', $clientId);
        $this->applyVisibilityScope($own, $user);
        if (!$own->exists()) {
            return response()->json(['status' => true, 'marked' => false, 'message' => 'Solo miraste el chat: sigue sin leer para su vendedora.']);
        }

        WhatsappMessage::where('client_id', $clientId)
            ->where('is_from_client', true)
            ->where('status', '!=', 'read')
            ->update(['status' => 'read']);

        // Recalcular bucket: al leer, si la vendedora ya respondió antes → follow_up
        // Si la orden está Entregada/Cancelada → closed
        $newBucket = ConversationBucketService::recalculate($clientId);

        // .240: el aviso va a la dueña del chat (antes a clients.agent_id, que se desincroniza)
        event(new \App\Events\WhatsappChatRead((int)$clientId, ChatOwner::of($client), $newBucket));

        return response()->json([
            'status' => true,
            'marked' => true,
            'message' => 'Mensajes marcados como leídos',
            'conversation_bucket' => $newBucket
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /whatsapp-crm/conversations/{client}/move
    // ─────────────────────────────────────────────────────────────────────────
    public function moveToBucket(Request $request, int $clientId)
    {
        $request->validate(['bucket' => 'required|in:requires_attention,follow_up,closed']);

        $user = Auth::user();

        if (!$this->hasAccessToClient($clientId, $user)) {
            return response()->json(['message' => 'Acceso denegado.'], 403);
        }

        $conv = WhatsappConversation::firstOrCreate(
            ['client_id' => $clientId, 'status' => 'open'],
            ['conversation_bucket' => $request->bucket]
        );

        $conv->update([
            'conversation_bucket' => $request->bucket,
            'is_manual_bucket'    => true,
        ]);

        event(new \App\Events\WhatsappChatRead((int)$clientId, $user->id, $request->bucket));

        return response()->json([
            'status'       => true,
            'message'      => 'Chat movido a ' . $request->bucket,
            'conversation' => $conv,
        ]);
    }

    /**
     * Reasignar una conversación específica (y opcionalmente el cliente/orden).
     *
     * .240 (whatsapp-1; dueño, 14/12/2026): le da el CHAT a otra vendedora aunque el último pedido esté cerrado. Si el último
     * pedido sigue abierto, ese pedido también pasa (y si estaba en «Nuevo», pasa a «Asignado a vendedor»: OrderStateObserver,
     * .222); el chat vuelve a seguir al pedido. Si está cerrado (o no hay pedidos), el pedido y su comisión siguen siendo de la
     * anterior y la nueva queda como dueña del chat (clients.chat_agent_id) hasta que un pedido del cliente reciba otra
     * vendedora. Un pedido más viejo que siga abierto no se mueve: el dueño decidió sobre el chat, no sobre los pedidos.
     */
    public function assignAgent(Request $request, $clientId)
    {
        if (!$this->isAdmin()) {
            return response()->json(['message' => 'No tienes permiso para reasignar chats.'], 403);
        }

        $request->validate(['agent_id' => 'required|exists:users,id']);
        $agentId = (int) $request->agent_id;
        if (\App\Services\CrmAssignmentService::agentIsGone($agentId)) {
            return response()->json(['status' => false, 'message' => 'Esa cuenta está desactivada: elige otra vendedora.'], 422);
        }
        $client = Client::find($clientId);
        if (!$client) {
            return response()->json(['status' => false, 'message' => 'No se encontró ese cliente.'], 404);
        }
        $agent = \App\Models\User::find($agentId);
        $from = ChatOwner::of($client);

        $conv = WhatsappConversation::firstOrCreate(
            ['client_id' => $client->id, 'status' => 'open'],
            ['agent_id' => $agentId]
        );

        $conv->update(['agent_id' => $agentId]);

        // Sync client
        $client->update(['agent_id' => $agentId]);

        // Sync latest active order
        $movedOrder = null;
        $latestOrder = Order::where('client_id', $client->id)->orderBy('created_at', 'desc')->first();
        if ($latestOrder) {
            $latestOrder->load('status');
            $terminalStatuses = ['Entregado', 'Cancelado', 'Rechazado'];
            if (!$latestOrder->status || !in_array($latestOrder->status->description, $terminalStatuses)) {
                $latestOrder->update(['agent_id' => $agentId]);
                event(new \App\Events\OrderUpdated($latestOrder));
                $movedOrder = $latestOrder;
            }
        }
        if (ChatOwner::enabled()) {
            // con el query builder: no escribe una línea en el historial de cada pedido (ClientObserver)
            if ($movedOrder) {
                Client::whereKey($client->id)->update(['chat_agent_id' => null]); // el chat sigue a su pedido abierto
            } elseif (ChatOwner::hasAssignedOrders($client)) {
                Client::whereKey($client->id)->update(['chat_agent_id' => $agentId]);
            }
        }
        ChatOwner::logHandoff((int) $client->id, $from, $agentId, WhatsappChatHandoff::MANUAL, Auth::id());

        $clientName = trim(($client->first_name ?? '') . ' ' . ($client->last_name ?? '')) ?: 'este cliente';
        $agentName = trim(($agent?->names ?? '') . ' ' . ($agent?->surnames ?? ''));
        $message = "Listo: el chat de {$clientName} ahora es de {$agentName}."
            . ($movedOrder ? ' También su pedido ' . ($movedOrder->name ?: "#{$movedOrder->order_number}") . '.' : '');

        return response()->json([
            'status' => true,
            'message' => $message,
            'chat_agent_id' => $agentId,
            'chat_agent_name' => $agent?->names,
            'conversation' => $conv->load('agent')
        ]);
    }
}

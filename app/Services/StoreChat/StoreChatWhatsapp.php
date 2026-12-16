<?php

namespace App\Services\StoreChat;

use App\Models\Client;
use App\Models\InventoryAuditLog;
use App\Models\OrderActivityLog;
use App\Models\StoreChatCallback;
use App\Models\StoreChatConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappOptOut;
use App\Services\Calendar\Calendar;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\CrmAssignmentService;
use App\Services\Storefront\StorefrontRules;
use App\Services\WhatsAppService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * El chat en las landings, paso 3: lo que el chat no sabe, por WhatsApp (dueño, 15/12/2026, pregunta 2, la A: «Guarda el
 * WhatsApp del cliente (aunque no se lo pida) y el sistema le escribe solo con una plantilla de Meta; lo atiende la vendedora
 * del turno en «WhatsApp CRM»»; ficha guias/trabajo/proyectos-1512/3-chat-en-landings.md, paso 3).
 *
 * - Con «Escribirle solo por WhatsApp» prendido (nace apagado; no se prende sin la plantilla «Activa» en Meta; queda en la
 *   auditoría), el cliente de la tienda que deja su celular nace «por escribirle», sin campanita (StoreChatCallbacks::create).
 *   Los de «Pruébalo» (las pruebas del dueño) nunca: ahí se escriben números de mentira.
 * - Cada minuto (`tienda:chat-whatsapp`), a cada uno, una sola vez:
 *   - si tiene un pedido abierto: no se le escribe; la pregunta queda en el historial de su pedido, para su vendedora;
 *   - si ese día (24 horas) ya se le escribió por otra duda: una sola plantilla; la pregunta nueva queda en su chat;
 *   - si no es un celular de Venezuela, o pidió no recibir más mensajes nuestros («No, gracias» o bloqueó la publicidad), o se
 *     llegó al tope del día, o la plantilla no está «Activa» en Meta: no sale y vuelve al dueño («Por contactar» y «Tu día»);
 *   - si no: con la tienda abierta (de lunes a sábado en el horario del equipo, nunca un feriado, y con la jornada abierta,
 *     para que al contestar le toque una vendedora del turno), la plantilla duda_del_chat. Con la tienda cerrada espera a la
 *     apertura; si en 3 días no pudo salir, vuelve al dueño. Si Meta avisa después que no la entregó (un número sin
 *     WhatsApp), también vuelve al dueño, sin otra plantilla.
 * - La plantilla lleva solo el nombre del producto, nunca lo que escribió el visitante: la página es pública y cualquiera puede
 *   escribir el número de otra persona; así nadie hace que el WhatsApp de la tienda le mande su texto (un enlace, una cuenta
 *   para pagar…) a un tercero. La pregunta queda debajo, en una línea gris del sistema que solo ve quien atiende el chat.
 * - El cliente que contesta entra a «WhatsApp CRM» como cualquier lead («📱 Lead…», una vendedora del turno; con la IA de
 *   WhatsApp si está prendida). Apagar el interruptor devuelve al dueño los que esperaban.
 * Sin montos, sin dólares ni la tasa, sin nombrar a una IA y sin decir quién contesta.
 */
class StoreChatWhatsapp
{
    public const TEMPLATE = 'duda_del_chat';

    /**
     * El texto exacto que el dueño crea en Meta (WhatsApp Manager › Plantillas de mensajes › Crear plantilla; categoría
     * «Utilidad», idioma «Español (es)», sin botones). {{1}} = el producto. En el chat queda el texto que tiene Meta; si no se
     * pudo leer, este.
     */
    public const TEXT = "¡Hola! 😊 Te escribimos de la tienda por la duda que nos dejaste en nuestra página sobre {{1}}.\n\nRespóndenos por aquí y te ayudamos con gusto. 💙";

    /** El ejemplo que pide Meta para {{1}}. */
    public const EXAMPLES = ['Solo Brillo'];

    /**
     * «Utilidad»: contesta lo que el cliente pidió (dejó su duda y su número para que le escribamos), sin ofertas ni precios.
     * Si Meta la pasa a «Marketing», sale igual (cuesta más).
     */
    public const CATEGORY = 'Utilidad';

    /** Con la tienda cerrada espera a la apertura; si en 3 días no salió (un fin de semana largo con feriados), vuelve al dueño. */
    public const EXPIRE_HOURS = 72;

    /** Una sola plantilla por cliente: si en estas horas ya se le escribió por otra duda, la nueva va a su chat. */
    public const JOIN_HOURS = 24;

    /** «Por WhatsApp» en «Por contactar»: los de estos días. */
    public const RECENT_DAYS = 7;

    /** Lo largo del nombre del producto en la plantilla. */
    private const PRODUCT_MAX = 80;

    public function __construct(private WhatsAppService $whatsapp, private ClientTemplates $templates)
    {
    }

    /** Si el cliente que deja su celular en el chat va por WhatsApp: solo el de la tienda (nunca una prueba) y con el interruptor prendido. */
    public static function takes(StoreChatConversation $conversation): bool
    {
        return $conversation->source === StoreChatConversation::STORE && StoreChat::settings()['whatsapp'];
    }

    /**
     * Le escribe a cada uno «por escribirle», o lo deja como se explica arriba. Con --dry-run solo dice lo que haría, sin mandar
     * ni cambiar nada. Sin nombres ni teléfonos en lo que devuelve.
     *
     * @return array{sent: int, order: int, joined: int, failed: int, waiting: int, back: int, items: list<string>}
     */
    public function run(bool $dryRun = false): array
    {
        $out = ['sent' => 0, 'order' => 0, 'joined' => 0, 'failed' => 0, 'waiting' => 0, 'back' => 0, 'items' => []];
        $this->undelivered($out, $dryRun);
        $list = StoreChatCallback::with('product')->where('status', StoreChatCallback::PENDING)->where('wa_status', StoreChatCallback::WA_WAITING)
            ->orderBy('id')->get();
        if ($list->isEmpty()) {
            if (!$dryRun && $out['failed'] > 0) {
                Calendar::forgetToday();
            }

            return $out;
        }
        $settings = StoreChat::settings();
        if (!$settings['whatsapp']) {
            // apagado mientras esperaban: vuelven al dueño, como antes
            $out['back'] = $list->count();
            $out['items'][] = "Apagado: {$list->count()} vuelven a «Por contactar» para escribirles a mano";
            if (!$dryRun) {
                self::backToOwner();
            }

            return $out;
        }

        $now = now();
        $open = self::openNow($now);
        $template = null; // a Meta se le pregunta solo si hay a quién escribirle ahora
        $sentToday = self::sentToday();
        foreach ($list as $c) {
            $label = "Por contactar #{$c->id}";
            $phone = StorefrontRules::phone($c->phone);
            if ($c->created_at !== null && $c->created_at->lte($now->copy()->subHours(self::EXPIRE_HOURS))) {
                $this->fail($c, 'Pasaron 3 días sin poder escribirle (la tienda estuvo cerrada o Meta no contestó): escríbele tú.', $out, $label, $dryRun);
                continue;
            }
            if ($phone === null) {
                $this->fail($c, 'No es un celular de Venezuela: el sistema solo le escribe a 0412, 0414, 0416, 0422, 0424 y 0426. Escríbele tú.', $out, $label, $dryRun);
                continue;
            }
            $last10 = StorefrontRules::last10($phone);
            $clients = Client::where('phone', 'like', "%{$last10}")->orderBy('id')->pluck('id')->all();
            if (($orderId = self::openOrder($clients)) !== null) {
                $out['order']++;
                $out['items'][] = "{$label}: tiene un pedido abierto, la pregunta queda en su pedido";
                if (!$dryRun) {
                    $this->toOrder($c, $orderId, $clients[0]);
                }
                continue;
            }
            if (self::writtenRecently($clients, $now)) {
                $out['joined']++;
                $out['items'][] = "{$label}: hoy ya se le escribió por otra duda, la pregunta queda en su chat";
                if (!$dryRun) {
                    $this->toChat($c, $clients[0]);
                }
                continue;
            }
            if (WhatsappOptOut::where('phone_last10', $last10)->exists()) {
                $this->fail($c, 'Pidió no recibir más mensajes nuestros («No, gracias» o bloqueó la publicidad en WhatsApp): escríbele tú si hace falta.', $out, $label, $dryRun);
                continue;
            }
            if (!$open) {
                $out['waiting']++;
                continue;
            }
            if ($sentToday >= $settings['whatsapp_daily']) {
                $this->fail($c, "Se llegó al tope de hoy ({$settings['whatsapp_daily']} mensajes): escríbele tú.", $out, $label, $dryRun);
                continue;
            }
            $template ??= $this->templates->status(self::TEMPLATE);
            if (!$template['active']) {
                if (!empty($template['unreachable'])) {
                    $out['waiting']++; // Meta no contestó: se vuelve a preguntar al minuto
                    continue;
                }
                $this->fail($c, 'La plantilla «' . self::TEMPLATE . '» no está «Activa» en Meta: ' . rtrim((string) $template['status'], '. ') . '. Escríbele tú.',
                    $out, $label, $dryRun);
                continue;
            }
            $out['items'][] = "{$label}: se le escribe con «" . self::TEMPLATE . '»';
            $sentToday++;
            if ($dryRun) {
                $out['sent']++;
                continue;
            }
            $error = $this->send($c, $phone, (string) ($template['language'] ?? 'es'));
            $error === null ? $out['sent']++ : $out['failed']++;
        }
        if (!$dryRun && $out['sent'] + $out['order'] + $out['joined'] + $out['failed'] > 0) {
            Calendar::forgetToday();
        }

        return $out;
    }

    /**
     * Ahora se le puede escribir a un cliente: de lunes a sábado en el horario del equipo (8:00 a 19:00, hora de Venezuela), nunca
     * un feriado (el ajuste «business.holidays»), como n8n (secciones/whatsapp-y-n8n › regla 18); y con la jornada abierta en
     * alguna tienda, para que al contestar le toque una vendedora del turno.
     */
    public static function openNow(Carbon $now): bool
    {
        $window = DeliveryQuestion::windowToday(null, $now);
        $hour = $now->hour + $now->minute / 60;

        return $window !== null && $hour >= $window[0] && $hour < $window[1] && CrmAssignmentService::isAnyShopOpen();
    }

    /** Los mensajes de hoy con esta plantilla (también los que Meta rechazó): el tope del día. */
    public static function sentToday(): int
    {
        return WhatsappMessage::where('template_name', self::TEMPLATE)->where('created_at', '>=', now()->startOfDay())->count();
    }

    /** {{1}}: el nombre del producto para el cliente, en una línea (Meta no manda una variable vacía ni con saltos de línea). */
    public static function productParam(?string $name): string
    {
        $name = trim((string) preg_replace(['/\p{Cf}/u', '/\s+/u'], ['', ' '], (string) $name));

        return $name !== '' ? mb_strimwidth($name, 0, self::PRODUCT_MAX, '…') : 'el producto que viste';
    }

    /** Cómo está, para «Chat de la tienda» › «Ajustes»: el interruptor, el tope, los de hoy y la plantilla (con su texto para Meta). */
    public function state(bool $askMeta = true): array
    {
        $s = StoreChat::settings();
        $template = $askMeta ? $this->templates->status(self::TEMPLATE) : ['active' => false, 'status' => 'Sin revisar.'];

        return [
            'on' => $s['whatsapp'],
            'daily' => $s['whatsapp_daily'],
            'daily_max' => StoreChatRules::WHATSAPP_DAILY_MAX,
            'today' => self::sentToday(),
            'open' => self::openNow(now()),
            'waiting' => StoreChatCallback::where('status', StoreChatCallback::PENDING)->where('wa_status', StoreChatCallback::WA_WAITING)->count(),
            'template' => [
                'name' => self::TEMPLATE, 'active' => (bool) $template['active'], 'status' => (string) $template['status'],
                'unreachable' => !empty($template['unreachable']), 'text' => self::TEXT, 'examples' => self::EXAMPLES, 'category' => self::CATEGORY,
                'language' => 'Español (es)',
            ],
        ];
    }

    /**
     * El dueño lo prende o lo apaga y cambia el tope del día (queda en la auditoría). No se prende sin la plantilla «Activa» en
     * Meta. Al apagarlo, los que esperaban vuelven a él.
     */
    public function set(bool $on, int $daily): array
    {
        $before = StoreChat::settings();
        $daily = min(StoreChatRules::WHATSAPP_DAILY_MAX, max(1, $daily));
        if ($on && !$before['whatsapp']) {
            $template = $this->templates->status(self::TEMPLATE);
            abort_unless($template['active'], 422, 'La plantilla «' . self::TEMPLATE . "» no está «Activa» en Meta: {$template['status']} "
                . 'Créala con el texto de abajo y, cuando Meta la apruebe, prende esto.');
        }
        StoreChat::saveSettings(['whatsapp' => $on, 'whatsapp_daily' => $daily]);
        if ($on !== $before['whatsapp'] || $daily !== $before['whatsapp_daily']) {
            try {
                $action = $on === $before['whatsapp'] ? 'store_chat_whatsapp_daily' : ($on ? 'store_chat_whatsapp_on' : 'store_chat_whatsapp_off');
                InventoryAuditLog::record($action, 'setting', null,
                    ['on' => $before['whatsapp'], 'daily' => $before['whatsapp_daily']], ['on' => $on, 'daily' => $daily],
                    'Cambiado en «Chat de la tienda» › «Ajustes» («Escribirle solo por WhatsApp»).');
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if (!$on && $before['whatsapp']) {
            self::backToOwner();
        }

        return $this->state();
    }

    /**
     * Meta acepta la plantilla y avisa después si no la pudo entregar (por ejemplo, ese número no tiene WhatsApp: el cliente se
     * equivocó al escribirlo). Esos vuelven al dueño con el motivo, sin otra plantilla. Se mira lo de los últimos 3 días.
     */
    private function undelivered(array &$out, bool $dryRun): void
    {
        $sent = StoreChatCallback::where('status', StoreChatCallback::DONE)->where('wa_status', StoreChatCallback::WA_SENT)->whereNotNull('client_id')
            ->where('wa_sent_at', '>=', now()->subHours(self::EXPIRE_HOURS))->orderBy('id')->get();
        if ($sent->isEmpty()) {
            return;
        }
        // la plantilla de cada uno: la última de ese cliente hasta el momento en que se le escribió (una sola por día)
        $messages = WhatsappMessage::whereIn('client_id', $sent->pluck('client_id')->unique()->all())->where('template_name', self::TEMPLATE)
            ->where('is_from_client', false)->where('created_at', '>=', now()->subHours(self::EXPIRE_HOURS + 1))
            ->orderByDesc('id')->get(['id', 'client_id', 'status', 'error_reason', 'created_at'])->groupBy('client_id');
        foreach ($sent as $c) {
            $m = ($messages[$c->client_id] ?? collect())->first(fn ($m) => $m->created_at !== null && $m->created_at->lte($c->wa_sent_at));
            if ($m === null || $m->status !== 'failed') {
                continue;
            }
            $out['failed']++;
            $out['items'][] = "Por contactar #{$c->id}: Meta no lo entregó, vuelve al dueño";
            if (!$dryRun) {
                $c->forceFill(['status' => StoreChatCallback::PENDING, 'wa_status' => StoreChatCallback::WA_FAILED, 'contacted_at' => null,
                    'wa_error' => mb_substr('Meta no lo entregó: ' . rtrim((string) ($m->error_reason ?: 'no dio el motivo'), '. ') . '. Escríbele tú.', 0, 300)])->save();
            }
        }
    }

    /** Los que esperaban vuelven al dueño («Por contactar» y «Tu día»), como antes del paso 3. */
    private static function backToOwner(): void
    {
        StoreChatCallback::where('status', StoreChatCallback::PENDING)->where('wa_status', StoreChatCallback::WA_WAITING)->update(['wa_status' => null]);
        Calendar::forgetToday();
    }

    /**
     * El pedido abierto más nuevo de ese teléfono (no entregado, cancelado ni rechazado), o null.
     *
     * @param list<int> $clients
     */
    private static function openOrder(array $clients): ?int
    {
        if ($clients === []) {
            return null;
        }
        $id = DB::table('orders')->join('statuses', 'statuses.id', '=', 'orders.status_id')->whereIn('orders.client_id', $clients)
            ->whereNotIn('statuses.description', ['Entregado', 'Cancelado', 'Rechazado'])->orderByDesc('orders.id')->value('orders.id');

        return $id !== null ? (int) $id : null;
    }

    /** @param list<int> $clients si en las últimas 24 horas ya se le mandó esta plantilla (y Meta no la rechazó) */
    private static function writtenRecently(array $clients, Carbon $now): bool
    {
        return $clients !== [] && WhatsappMessage::whereIn('client_id', $clients)->where('template_name', self::TEMPLATE)
            ->where('created_at', '>=', $now->copy()->subHours(self::JOIN_HOURS))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))->exists();
    }

    private function fail(StoreChatCallback $c, string $reason, array &$out, string $label, bool $dryRun): void
    {
        $out['failed']++;
        $out['items'][] = "{$label}: no sale ({$reason})";
        if (!$dryRun) {
            $c->forceFill(['wa_status' => StoreChatCallback::WA_FAILED, 'wa_error' => mb_substr($reason, 0, 300)])->save();
        }
    }

    /** Tenía un pedido abierto: la pregunta va al historial de ese pedido (la lee su vendedora) y deja de esperar al dueño. */
    private function toOrder(StoreChatCallback $c, int $orderId, int $clientId): void
    {
        OrderActivityLog::create(['order_id' => $orderId, 'action' => 'store_chat_question',
            'description' => 'Preguntó en el chat de la página de ' . self::productName($c) . ": «{$c->question}». El chat no supo responderle: escríbele por WhatsApp."]);
        $this->handled($c, StoreChatCallback::WA_ORDER, $clientId);
    }

    /** Ese día ya se le escribió por otra duda: una sola plantilla; la pregunta nueva queda en su chat, en una línea del sistema. */
    private function toChat(StoreChatCallback $c, int $clientId): void
    {
        $this->line($clientId, '❓ Otra duda que dejó en el chat de la página de ' . self::productName($c) . ": «{$c->question}». Respóndele por aquí.");
        $this->handled($c, StoreChatCallback::WA_JOINED, $clientId);
    }

    /** Manda la plantilla (al cliente del CRM con ese teléfono, o a uno nuevo «📱 Lead…»); null si salió, o el motivo. */
    private function send(StoreChatCallback $c, string $phone, string $language): ?string
    {
        $client = Client::byPhone($phone) ?? self::newLead($phone);
        $params = [self::productParam(self::productName($c))];
        $message = WhatsappMessage::create(['order_id' => null, 'client_id' => $client->id, 'body' => $this->templates->render(self::TEMPLATE, $params),
            'is_from_client' => false, 'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'template_name' => self::TEMPLATE, 'status' => 'sending', 'sent_at' => now()]);
        $result = $this->whatsapp->sendTemplate($phone, self::TEMPLATE, $language,
            [['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => $p], $params)]]);
        $waId = $result['messages'][0]['id'] ?? null;
        if (!$waId) {
            $fields = WhatsAppService::failureFields($result);
            $message->update(['status' => 'failed'] + $fields);
            $c->forceFill(['wa_status' => StoreChatCallback::WA_FAILED, 'wa_error' => mb_substr('Meta no lo aceptó: ' . rtrim((string) $fields['error_reason'], '. ') . '. Escríbele tú.', 0, 300),
                'client_id' => $client->id])->save();

            return (string) $fields['error_reason'];
        }
        $message->update(['message_id' => $waId, 'status' => 'sent']);
        $this->broadcast($message);
        // la duda, debajo, para quien atienda el chat (el cliente no la ve)
        $this->line($client->id, '❓ Su duda en el chat de la página de ' . self::productName($c) . ": «{$c->question}». Respóndele por aquí cuando escriba.");
        $this->handled($c, StoreChatCallback::WA_SENT, $client->id);

        return null;
    }

    /** Ya no espera al dueño: el sistema lo resolvió (contacted_by vacío: no lo contactó una persona). */
    private function handled(StoreChatCallback $c, string $status, int $clientId): void
    {
        $c->forceFill(['wa_status' => $status, 'wa_sent_at' => now(), 'wa_error' => null, 'client_id' => $clientId,
            'status' => StoreChatCallback::DONE, 'contacted_at' => now()])->save();
    }

    /** Una línea gris del sistema en el chat del cliente (no le llega al cliente ni cambia la pestaña). */
    private function line(int $clientId, string $text): void
    {
        $this->broadcast(WhatsappMessage::create(['order_id' => null, 'client_id' => $clientId, 'is_from_client' => false,
            'message_type' => WhatsappMessage::TYPE_SYSTEM, 'body' => $text, 'status' => 'delivered', 'sent_at' => now()]));
    }

    private function broadcast(WhatsappMessage $message): void
    {
        try {
            event(new \App\Events\WhatsappMessageReceived($message->fresh()->load('client', 'order')));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Un cliente nuevo con ese celular, como el que escribe por primera vez (WhatsAppWebhookController): «📱 Lead …». */
    private static function newLead(string $phone): Client
    {
        $digits = (string) preg_replace('/\D/', '', $phone);
        $tempId = (int) (microtime(true) * 1000);
        while (Client::where('customer_id', $tempId)->exists()) {
            $tempId++;
        }

        return Client::create(['phone' => '+' . $digits, 'customer_id' => $tempId, 'customer_number' => $tempId,
            'first_name' => '📱 Lead ' . substr($digits, -10)]);
    }

    private static function productName(StoreChatCallback $c): string
    {
        return $c->product ? StoreChatFacts::name($c->product) : 'un producto';
    }
}

<?php

namespace App\Services\Attention;

use App\Constants\OrderStatus;
use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\Client;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\OrderAssignedNotification;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Inventory\Watch\TheftAlarms;
use App\Services\Orders\DeliveryCase;
use App\Services\StoreChat\StoreChatFacts;
use App\Services\StoreChat\StoreChatRules;
use App\Services\WhatsApp\ChatOwner;
use App\Services\WhatsApp\WebhookSignature;
use App\Support\SchemaCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * La IA en WhatsApp, etapa D: «La IA atiende sola, de noche y en lo simple» (proyecto 4; el dueño aprobó la ficha el 15/12/2026
 * con «apruebo todo»: guias/trabajo/proyectos-1512/4-ia-primera-linea.md). Fuera del horario del equipo (de noche, los domingos y
 * los feriados), cuando hoy nadie contesta, la IA le contesta sola al cliente que escribió, pero solo en lo simple y solo con lo
 * que el dueño ya aprobó. Todo lo demás queda para la vendedora al abrir, sin ninguna respuesta inventada.
 *
 * Se construye sobre lo que ya existe: el «Manual de atención» (etapa A: los temas que aprobó el dueño), la cuenta «Atención
 * automática» y «Confirmar con el botón» (etapa B: lo que está confirmando el botón no se toca) y la sugerencia de la etapa C
 * (ReplySuggester::compose: lo mismo que recibe la IA, tapado, y la misma revisión antes de mostrarla).
 *
 * Las reglas que no tienen excepción:
 * - nace APAGADA: el interruptor «La IA atiende sola» (ajuste attention.auto_reply) lo prende el dueño, y cada cambio queda en
 *   la auditoría. Además, tema por tema: solo contesta con los temas del manual aprobados (o corregidos) que el dueño marcó
 *   «La IA puede contestar sola» (solo los grupos con respuesta para el cliente: lo que preguntan y lo que frena la compra);
 * - solo fuera del horario del equipo (DeliveryQuestion::windowToday sin agencia: de lunes a sábado de 8:00 a 19:00, nunca un
 *   domingo ni un feriado). En horario no hace nada: atiende la vendedora, como siempre;
 * - solo con la firma de Meta comprobada (WhatsApp\WebhookSignature, hallazgo `whatsapp-5`): sin la clave secreta en el
 *   servidor no contesta nada, y un aviso sin firma buena pasa a una persona (si no, cualquiera podría hacerla hablar);
 * - solo en lo simple (lo decide el código, antes de llamar a la IA): un texto (no una foto, una nota de voz, una ubicación ni
 *   un botón), de un cliente con un solo pedido abierto, a domicilio y que paga al recibir, todavía sin trabajar («Nuevo»,
 *   «Asignado a vendedor», «Llamado 1» a «Llamado 3»), de un solo producto con su ficha. Si una vendedora le escribió en la
 *   última media hora, está conversando con él: la IA no se mete;
 * - si el cliente pregunta si es un robot (o una IA, o una persona), pasa a la vendedora sin contestar eso (pregunta 4 de la
 *   ficha, la A). Lo que siempre atiende una persona (una queja, una llamada, un cambio, una devolución, un pago, una cuenta, un
 *   comprobante), lo privado de «¿Te lo entregaron?» y «Antes de recibir», y lo que está confirmando el botón, también;
 * - responde solo a lo que el cliente escribió y dentro de sus 24 horas, en texto libre (pregunta 3, la A); nunca empieza un
 *   contacto ni manda una plantilla;
 * - la respuesta pasa la revisión de la etapa C (nunca dólares ni la tasa, nunca decir IA ni persona, ningún número que no esté
 *   en los datos, ningún médico ni garantía que no diga la ficha, ningún pago dado por recibido, ningún dato tapado) y además
 *   tiene que citar un tema marcado y no apartarse de su respuesta aprobada. Lo que la revisión frena no sale: queda para la
 *   vendedora con su porqué;
 * - los datos personales se tapan antes de mandar nada a OpenAI (lo hace compose, como en la etapa C);
 * - tope de llamadas a la IA por día (el gasto);
 * - cada respuesta queda en el chat marcada «Respondida sola» (whatsapp_messages.auto_reply), como un mensaje automático: no
 *   saca el chat de «Atención», así que la vendedora la ve al abrir. Si el cliente no vuelve a escribir, a la hora de trabajo
 *   pasa a su vendedora (su campanita) para que lo llame (pregunta 6, la A);
 * - la IA nunca confirma, cancela ni mueve un pedido, ni cobra (principio 16): solo contesta. Los pedidos que cierra el sistema
 *   siguen siendo los del botón de la etapa B («Atención automática», sin comisión).
 *
 * Cómo corre: la entrada de Meta solo anota el mensaje (onIncoming, en un instante). Cada minuto, atencion:responder-sola espera
 * unos segundos a que el cliente termine de escribir, decide con su último mensaje y contesta (run). Así la IA nunca contesta
 * desde la entrada de Meta ni a medias.
 */
final class NightAttendant
{
    public const SETTING = 'attention.auto_reply';

    /** Nace apagada. El tope del día: como mucho tantas llamadas a la IA (cada una, del modelo económico). */
    public const DEFAULTS = ['enabled' => false, 'daily' => 100];
    public const DAILY_MIN = 5;
    public const DAILY_MAX = 1000;

    /** Espera a que el cliente termine de escribir: decide con su último mensaje, cuando ya tiene estos segundos. */
    public const GATHER_SECONDS = 40;

    /** Una vendedora que le escribió hace menos de esto está conversando con él: la IA no se mete. */
    public const LIVE_MINUTES = 30;

    /** Si no vuelve a escribir, a la hora de trabajo pasa a su vendedora (dueño, pregunta 6: «1 hora, dentro del horario»). */
    public const FOLLOW_MINUTES = 60;

    /** Como mucho tantos clientes por vuelta (cada uno puede esperar a la IA hasta 30 segundos). */
    public const PER_RUN = 15;

    /**
     * Una conversación larga no es lo simple: a un mismo cliente, como mucho tantas respuestas solas en MAX_PER_CLIENT_HOURS
     * horas (una noche); lo que siga escribiendo lo atiende la vendedora al abrir.
     */
    public const MAX_PER_CLIENT = 3;
    public const MAX_PER_CLIENT_HOURS = 12;

    /** Lo que mira el marcador. */
    public const DAYS = 30;

    /** Lo «simple»: el pedido todavía no lo trabajó nadie. */
    public const SIMPLE_STATUSES = [OrderStatus::NUEVO, OrderStatus::ASIGNADO_VENDEDOR, OrderStatus::LLAMADO_1, OrderStatus::LLAMADO_2, OrderStatus::LLAMADO_3];

    /** Lo que cierra un pedido: los demás están abiertos. */
    private const CLOSED = [OrderStatus::ENTREGADO, OrderStatus::CANCELADO, OrderStatus::RECHAZADO];

    /** Si pregunta si habla con un robot, una IA o una persona (sin acentos ni mayúsculas): no se le contesta eso. */
    private const ROBOT = '/\b(?:robots?|bots?|chatbot|ia|inteligencia artificial|automatic[oa]s?|contestadora|humano|humana|persona real'
        . '|personas? de verdad|eres (?:una )?persona|es una persona|eres real'
        . '|(?:eres|es|hablo con|estoy hablando con|me contesta) (?:una |un )?(?:maquina|programa|sistema))\b/u';

    /** Lo que no cuenta para ver si la respuesta se aparta de la aprobada (saludos y palabras de todos los días). */
    private const FILLER = ['hola', 'buenas', 'buenos', 'gracias', 'claro', 'perfecto', 'listo', 'saludos', 'dias', 'tardes', 'noches', 'amiga', 'amigo',
        'querida', 'querido', 'senora', 'senor', 'estimada', 'estimado', 'cualquier', 'duda', 'aqui', 'estoy', 'estamos', 'para', 'servirte', 'como',
        'esta', 'este', 'todo', 'bien', 'sigue', 'pendiente', 'gusto', 'encantada', 'feliz', 'noche'];

    /** Cuánto de lo que escribió la IA (sin saludos) tiene que venir de la respuesta aprobada, del producto o del nombre. */
    public const CLOSE_TO_APPROVED = 0.6;

    /** El porqué de cada fila que pasó a una persona (o que no le tocaba), para el dueño. */
    public const REASONS = [
        'robot' => 'Preguntó si habla con un robot o con una persona: eso no se le contesta, lo atiende la vendedora.',
        'person' => 'Pidió algo que siempre atiende una persona (una llamada, una queja, un cambio, una devolución o un pago).',
        'not_text' => 'Mandó una foto, una nota de voz, un archivo o su ubicación.',
        'button' => 'Tocó un botón de un mensaje automático.',
        'private' => 'Es de «¿Te lo entregaron?» o de «Antes de recibir»: lo atiende una persona.',
        'auto' => 'Lo está confirmando el botón («Atención automática»).',
        'seller_live' => 'Una vendedora estaba conversando con el cliente.',
        'no_order' => 'No tiene un pedido con un producto que tenga ficha.',
        'not_simple' => 'No es un caso simple.',
        'not_allowed' => 'La IA no tenía una respuesta aprobada y marcada para esto.',
        'review' => 'La revisión frenó la respuesta.',
        'limit' => 'Se llegó al tope de respuestas de hoy.',
        'failed' => 'La IA no contestó o el mensaje no salió.',
        'unsigned' => 'El aviso no traía la firma de Meta comprobada.',
        'batch' => 'Llegaron varios mensajes juntos y el sistema solo guarda el primero.',
        'window' => 'Pasaron más de 24 horas desde que escribió.',
        'opening' => 'Llegó la hora de abrir: lo atiende la vendedora.',
        'unavailable' => 'La IA no está configurada en este servidor.',
        // no cuentan en el marcador
        'off' => 'Se apagó «La IA atiende sola».',
        'answered' => 'Ya le contestó alguien.',
        'merged' => 'El cliente siguió escribiendo: se decidió con su último mensaje.',
    ];

    public function __construct(private ReplySuggester $suggester, private StoreChatFacts $facts, private ConfirmTemplates $templates)
    {
    }

    // ── El interruptor y el tope (los cambia el dueño en «IA en WhatsApp» › «Atiende sola») ──────────────────────────────

    /** @return array{enabled: bool, daily: int} */
    public static function settings(): array
    {
        try {
            $raw = SchemaCheck::hasTable('settings') ? Setting::get(self::SETTING) : null;
        } catch (\Throwable) {
            $raw = null;
        }
        $raw = is_array($raw) ? $raw : [];

        return ['enabled' => (bool) ($raw['enabled'] ?? self::DEFAULTS['enabled']), 'daily' => self::daily($raw['daily'] ?? self::DEFAULTS['daily'])];
    }

    /** Lo que cambia el dueño (lo que no viene queda como estaba). Cada cambio queda en la auditoría. */
    public static function save(array $changes): array
    {
        $before = self::settings();
        $after = [
            'enabled' => array_key_exists('enabled', $changes) ? (bool) $changes['enabled'] : $before['enabled'],
            'daily' => array_key_exists('daily', $changes) ? self::daily($changes['daily']) : $before['daily'],
        ];
        if ($after === $before) {
            return $after;
        }
        Setting::set(self::SETTING, $after);
        if ($after['enabled'] !== $before['enabled']) {
            self::audit($after['enabled'] ? 'ia_atiende_sola_on' : 'ia_atiende_sola_off', 'setting', null, ['on' => $before['enabled']], ['on' => $after['enabled']]);
            if (!$after['enabled']) {
                self::dropQueued(); // lo que esperaba no sale: queda para la vendedora, como antes
            }
        }
        if ($after['daily'] !== $before['daily']) {
            self::audit('ia_atiende_sola_tope', 'setting', null, ['daily' => $before['daily']], ['daily' => $after['daily']]);
        }

        return $after;
    }

    /**
     * «La IA puede contestar sola» de un tema del manual. Solo un tema aprobado (o corregido) de lo que preguntan o de lo que
     * frena la compra (los otros dos grupos son consejos para la vendedora, no respuestas). Queda en la auditoría.
     *
     * @return string|null por qué no se puede (null: hecho)
     */
    public static function setTopic(AttentionManualItem $item, bool $on, ?int $by = null): ?string
    {
        if ($on && !in_array($item->status, [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED], true)) {
            return 'Primero aprueba (o corrige) el tema en «Manual de atención».';
        }
        if ($on && !in_array($item->kind, AttentionManualItem::AUTO_KINDS, true)) {
            return 'Solo los temas de «Lo que más preguntan» y «Lo que frena la compra» tienen una respuesta para el cliente.';
        }
        if ($on && ReplySuggester::answerOf($item) === '') {
            return 'El tema no tiene una respuesta aprobada.';
        }
        if ((bool) $item->auto_reply === $on) {
            return null;
        }
        $item->forceFill(['auto_reply' => $on, 'auto_reply_by' => $by, 'auto_reply_at' => now()])->save();
        self::audit('ia_atiende_sola_tema', 'attention_manual_item', (int) $item->id, ['on' => !$on], ['on' => $on], mb_substr((string) $item->topic, 0, 200));

        return null;
    }

    /**
     * Un tema que deja de estar aprobado (se quitó o volvió a «por aprobar») pierde «La IA puede contestar sola»: si el dueño lo
     * vuelve a aprobar, lo vuelve a marcar él (así nunca sale solo algo que no volvió a mirar).
     */
    public static function unapproved(AttentionManualItem $item): void
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'auto_reply') || !$item->auto_reply) {
            return;
        }
        $item->forceFill(['auto_reply' => false, 'auto_reply_at' => now()])->save();
        self::audit('ia_atiende_sola_tema', 'attention_manual_item', (int) $item->id, ['on' => true], ['on' => false],
            'Dejó de estar aprobado en el manual: ya no lo contesta sola.');
    }

    /** ai: con clave; example: sin clave en la PC de pruebas; off: sin clave en el servidor (no contesta nada). */
    public static function mode(): string
    {
        return ReplySuggester::mode();
    }

    /** ¿Está fuera del horario del equipo? (de lunes a sábado de 8:00 a 19:00; nunca un domingo ni un feriado) */
    public static function offHours(?Carbon $at = null): bool
    {
        $at ??= now();
        $window = DeliveryQuestion::windowToday(null, $at);
        $hour = $at->hour + $at->minute / 60;

        return $window === null || $hour < $window[0] || $hour >= $window[1];
    }

    /** Las llamadas a la IA de hoy (hora de Venezuela): es lo que cuenta el tope. */
    public static function todayAsked(): int
    {
        return AttentionAutoReply::where('asked_at', '>=', now()->startOfDay())->count();
    }

    /** Los temas que puede contestar sola, de este producto o para todos (los más vistos primero). */
    public static function allowedTopics(int $productId): Collection
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'auto_reply')) {
            return collect();
        }

        return AttentionManualItem::whereIn('status', [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED])
            ->whereIn('kind', AttentionManualItem::AUTO_KINDS)->where('auto_reply', true)
            ->where(fn ($q) => $q->whereNull('product_id')->orWhere('product_id', $productId))
            ->orderByDesc('seen')->orderBy('id')->limit(ReplySuggester::MAX_TOPICS)->get()
            ->filter(fn (AttentionManualItem $t) => ReplySuggester::answerOf($t) !== '')->values();
    }

    private static function daily(mixed $value): int
    {
        return min(self::DAILY_MAX, max(self::DAILY_MIN, (int) $value));
    }

    private static function audit(string $action, string $type, ?int $id, array $before, array $after, ?string $reason = null): void
    {
        try {
            InventoryAuditLog::record($action, $type, $id, $before, $after, $reason);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ── Lo que llega de Meta (WhatsAppWebhookController, después de guardar el mensaje y de la etapa B) ─────────────────────

    /**
     * Anota el mensaje del cliente para decidir en unos segundos (run). No llama a nadie: la entrada de Meta tiene que contestar
     * al instante. Solo con el interruptor encendido, fuera del horario del equipo y con la clave de la firma en el servidor; si
     * no, no deja rastro (atiende la vendedora, como hoy).
     *
     * @param  string  $signature  lo que dijo WebhookSignature::check del aviso
     * @param  bool  $tapped  tocó un botón (o una opción de una lista) de un mensaje nuestro
     * @param  int  $batch  cuántos mensajes traía el aviso de Meta
     */
    public function onIncoming(WhatsappMessage $message, string $signature, bool $tapped, int $batch): void
    {
        if (!$message->is_from_client || !$message->client_id || !SchemaCheck::hasTable('attention_auto_replies')
            || !self::settings()['enabled'] || !self::offHours() || !WebhookSignature::hasSecret()) {
            return;
        }
        try {
            AttentionAutoReply::firstOrCreate(['message_id' => $message->id], [
                'client_id' => $message->client_id, 'order_id' => $message->order_id, 'status' => AttentionAutoReply::QUEUED,
                'signed' => $signature === WebhookSignature::OK, 'button' => $tapped, 'batch' => max(1, min(255, $batch)),
            ]);
        } catch (QueryException) {
            // Meta reenvió el mismo aviso: ya estaba anotado
        }
    }

    /** Apagado: lo que esperaba no sale (no cuenta en el marcador). */
    private static function dropQueued(): void
    {
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return;
        }
        AttentionAutoReply::where('status', AttentionAutoReply::QUEUED)
            ->update(['status' => AttentionAutoReply::SKIPPED, 'reason_code' => 'off', 'reason' => self::REASONS['off'], 'updated_at' => now()]);
    }

    // ── Cada minuto (atencion:responder-sola) ─────────────────────────────────────────────────────────────────────────

    /** @return array{sent: int, person: int, skipped: int, waiting: int, followed: int} */
    public function run(): array
    {
        $out = ['sent' => 0, 'person' => 0, 'skipped' => 0, 'waiting' => 0, 'followed' => 0];
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return $out;
        }
        $this->answerQueued($out);
        $this->follow($out);

        return $out;
    }

    /** Los mensajes anotados: por cliente, se decide con su último mensaje (los anteriores quedan juntos con él). */
    private function answerQueued(array &$out): void
    {
        $rows = AttentionAutoReply::where('status', AttentionAutoReply::QUEUED)->orderBy('id')->limit(300)->get();
        $done = 0;
        foreach ($rows->groupBy('client_id') as $clientId => $group) {
            if ($done >= self::PER_RUN) {
                break;
            }
            $latest = $group->sortByDesc('message_id')->first();
            foreach ($group as $row) {
                if ($row->id !== $latest->id) {
                    $this->finish($row, AttentionAutoReply::SKIPPED, 'merged');
                    $out['skipped']++;
                }
            }
            $message = WhatsappMessage::find($latest->message_id);
            $newest = (int) WhatsappMessage::where('client_id', $clientId)->where('is_from_client', true)->max('id');
            if (!$message || $newest > (int) $message->id) {
                $this->finish($latest, AttentionAutoReply::SKIPPED, 'merged');
                $out['skipped']++;
                continue;
            }
            if (($message->created_at ?? now())->gt(now()->subSeconds(self::GATHER_SECONDS))) {
                $out['waiting']++;
                continue; // todavía puede estar escribiendo
            }
            $done++;
            $lock = Cache::lock("attention-alone:{$clientId}", ReplySuggester::TIMEOUT + 60);
            if (!$lock->get()) {
                $out['waiting']++;
                continue;
            }
            try {
                $latest->refresh();
                if ($latest->status === AttentionAutoReply::QUEUED) {
                    $status = $this->decide($latest, $message);
                    $out[$status === AttentionAutoReply::QUEUED ? 'waiting' : $status]++;
                }
            } catch (\Throwable $e) {
                report($e);
                $this->finish($latest, AttentionAutoReply::PERSON, 'failed', 'Algo falló al decidir: lo atiende la vendedora.');
                $out['person']++;
            } finally {
                $lock->release();
            }
        }
    }

    /** Lo que pasa con el último mensaje del cliente: la IA le contesta sola, o queda para una persona con su porqué. */
    private function decide(AttentionAutoReply $row, WhatsappMessage $message): string
    {
        $client = Client::find($row->client_id);
        $person = fn (string $code, ?string $reason = null) => $this->finish($row, AttentionAutoReply::PERSON, $code, $reason);
        $skip = fn (string $code) => $this->finish($row, AttentionAutoReply::SKIPPED, $code);

        // lo que no le toca (no cuenta en el marcador)
        if (!self::settings()['enabled']) {
            return $skip('off');
        }
        if (!$client || ReplySuggester::answered($message)) {
            return $skip('answered');
        }
        // lo que decide el código, sin gastar
        $at = $message->sent_at ?? $message->created_at;
        $why = match (true) {
            !self::offHours() => ['opening', null],
            !$row->signed => ['unsigned', null],
            $row->batch > 1 => ['batch', null],
            (bool) $row->button => ['button', null],
            $at === null || $at->lt(now()->subHours(ReplySuggester::WINDOW_HOURS)) => ['window', null],
            !ReplySuggester::isText($message) => ['not_text', null],
            ReplySuggester::isPrivate($message) => ['private', null],
            $this->asksRobot($message) => ['robot', null],
            ReplySuggester::needsPerson($message) => ['person', null],
            ReplySuggester::byAutoAttention($client) => ['auto', null],
            $this->sellerLive($message) => ['seller_live', null],
            default => null,
        };
        if ($why !== null) {
            return $person(...$why);
        }
        [$order, $product] = $this->suggester->orderAndProduct($client, $message, null);
        if (!$order || !$product) {
            return $person('no_order');
        }
        $row->forceFill(['order_id' => $order->id, 'product_id' => $product->id]);
        if (($simple = $this->notSimple($order)) !== null) {
            return $person('not_simple', $simple);
        }
        if (AttentionAutoReply::where('client_id', $client->id)->where('status', AttentionAutoReply::SENT)
            ->where('sent_at', '>=', now()->subHours(self::MAX_PER_CLIENT_HOURS))->count() >= self::MAX_PER_CLIENT) {
            return $person('not_simple', 'Ya le contestó sola ' . self::MAX_PER_CLIENT . ' veces esta noche: una conversación larga la sigue la vendedora.');
        }
        $facts = $this->facts->for($product, CarbonImmutable::now());
        if (!StoreChatRules::hasFicha($facts['ficha'])) {
            return $person('no_order', 'El producto no tiene ficha: la IA no sabe qué decir de él.');
        }
        $topics = self::allowedTopics((int) $product->id);
        if ($topics->isEmpty()) {
            return $person('not_allowed', 'Ningún tema de ' . StoreChatFacts::name($product) . ' está marcado «La IA puede contestar sola».');
        }
        $mode = self::mode();
        if ($mode === 'off') {
            return $person('unavailable');
        }
        if (self::todayAsked() >= self::settings()['daily']) {
            return $person('limit');
        }

        // la IA (o el ejemplo, sin clave en la PC de pruebas), con la misma revisión de la etapa C
        $row->forceFill(['asked_at' => now()])->save();
        $draft = $this->suggester->compose($client, $message, $order, $product, $facts, $mode === 'example', $topics, true);
        $row->forceFill(['example' => $draft['example'], 'model' => $draft['model'], 'tokens_in' => $draft['tokens_in'], 'tokens_out' => $draft['tokens_out'],
            'raw_text' => $draft['raw_text'], 'item_ids' => $draft['item_ids']]);
        $cited = $topics->whereIn('id', $draft['item_ids'])->values();
        $why = match (true) {
            $draft['status'] === \App\Models\AttentionSuggestion::FAILED => ['failed', 'La IA no contestó (ya quedó contado en «La IA falló N veces hoy»).'],
            $draft['status'] === \App\Models\AttentionSuggestion::NONE => ['not_allowed', null],
            $draft['status'] === \App\Models\AttentionSuggestion::BLOCKED => ['review', 'La revisión la frenó: ' . ($draft['reason'] ?? 'no pasó')],
            $draft['status'] !== \App\Models\AttentionSuggestion::READY || trim((string) $draft['text']) === '' => ['not_allowed', null],
            $cited->isEmpty() => ['not_allowed', 'La IA no usó ningún tema marcado: no se manda sola.'],
            !self::closeToApproved((string) $draft['text'], $cited, $facts, $client) => ['review', 'Se aparta de la respuesta aprobada del tema: no se manda sola.'],
            default => null,
        };
        if ($why !== null) {
            return $person(...$why);
        }

        // mientras la IA pensaba: alguien le contestó, el cliente volvió a escribir o abrió el horario
        if (ReplySuggester::answered($message)) {
            return $skip('answered');
        }
        if ((int) WhatsappMessage::where('client_id', $client->id)->where('is_from_client', true)->max('id') > (int) $message->id) {
            return $skip('merged');
        }
        if (!self::offHours()) {
            return $person('opening');
        }

        $text = (string) $draft['text'];
        $extra = SchemaCheck::hasColumn('whatsapp_messages', 'auto_reply') ? ['auto_reply' => true] : [];
        try {
            [$sent, $waId, $error] = $this->templates->sendText($order->setRelation('client', $client), $text, $extra);
        } catch (\Throwable $e) {
            report($e);
            [$sent, $waId, $error] = [null, null, 'se cortó al mandarlo'];
        }
        if (!$waId) {
            if ($sent) {
                $row->reply_message_id = $sent->id;
            }

            return $person('failed', 'No salió el mensaje (' . rtrim((string) $error, '.') . '): lo atiende la vendedora.');
        }
        $row->forceFill(['status' => AttentionAutoReply::SENT, 'reason_code' => null, 'reason' => null, 'text' => $text, 'reply_message_id' => $sent->id,
            'sent_at' => now(), 'follow_due_at' => self::dueAfter(now(), self::FOLLOW_MINUTES)])->save();
        $this->log($order, 'ia_respondio_sola', 'Fuera de horario, la IA le contestó sola al cliente por WhatsApp ('
            . $cited->pluck('topic')->map(fn ($t) => "«{$t}»")->implode(', ') . '). Míralo en el chat: dice «Respondida sola».');

        return AttentionAutoReply::SENT;
    }

    /** Cierra la fila con su estado y su porqué. Devuelve el estado. */
    private function finish(AttentionAutoReply $row, string $status, string $code, ?string $reason = null): string
    {
        $row->forceFill(['status' => $status, 'reason_code' => $code, 'reason' => mb_substr($reason ?? self::REASONS[$code] ?? $code, 0, 300)])->save();

        return $status;
    }

    /** ¿Preguntó si habla con un robot, una IA o una persona (en lo que escribió desde la última respuesta de una persona)? */
    private function asksRobot(WhatsappMessage $last): bool
    {
        foreach ($this->clientTexts($last) as $body) {
            if (preg_match(self::ROBOT, TheftAlarms::fold((string) $body))) {
                return true;
            }
        }

        return false;
    }

    /** Lo que escribió el cliente desde la última respuesta de una persona, en las últimas 24 horas (como needsPerson). */
    private function clientTexts(WhatsappMessage $last): Collection
    {
        $lastReply = (int) WhatsappMessage::where('client_id', $last->client_id)->where('message_type', WhatsappMessage::TYPE_AGENT)
            ->where('id', '<', $last->id)->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))->max('id');

        return WhatsappMessage::where('client_id', $last->client_id)->where('is_from_client', true)->where('id', '>', $lastReply)
            ->where('id', '<=', $last->id)->where('created_at', '>=', now()->subHours(ReplySuggester::WINDOW_HOURS))
            ->orderByDesc('id')->limit(ReplySuggester::HISTORY)->pluck('body')->push($last->body);
    }

    /** ¿Una persona le escribió hace poco? Está conversando con él: la IA no se mete. */
    private function sellerLive(WhatsappMessage $last): bool
    {
        return WhatsappMessage::where('client_id', $last->client_id)->where('message_type', WhatsappMessage::TYPE_AGENT)
            ->where('created_at', '>=', now()->subMinutes(self::LIVE_MINUTES))->exists();
    }

    /** Por qué el pedido no es un caso simple (null: lo es). */
    private function notSimple(Order $order): ?string
    {
        $status = (string) DB::table('statuses')->where('id', $order->status_id)->value('description');
        if (!in_array($status, self::SIMPLE_STATUSES, true)) {
            return "El pedido está en «{$status}»: ya lo está trabajando alguien.";
        }
        if (\App\Services\Attention\ConversationSample::caseOf($order) !== DeliveryCase::HOME_COD) {
            return 'No es un pedido a domicilio que paga al recibir.';
        }
        if (DB::table('order_products')->where('order_id', $order->id)->whereNotNull('product_id')->distinct()->count('product_id') !== 1) {
            return 'El pedido tiene más de un producto.';
        }
        $closed = DB::table('statuses')->whereIn('description', self::CLOSED)->pluck('id');
        if (Order::where('client_id', $order->client_id)->where('id', '!=', $order->id)->whereNotIn('status_id', $closed)->exists()) {
            return 'Tiene otro pedido abierto: lo revisa la vendedora.';
        }
        // lo empezó «Confirmar con el botón» (etapa B) y volvió a la vendedora, o ya tiene pagos anotados: va a medias, lo sigue ella
        if (SchemaCheck::hasTable('button_confirmations') && \App\Models\ButtonConfirmation::where('order_id', $order->id)->exists()) {
            return 'Lo empezó a confirmar el botón: lo sigue la vendedora.';
        }
        if (SchemaCheck::hasTable('order_payments') && $order->payments()->exists()) {
            return 'Ya tiene pagos anotados: lo sigue la vendedora.';
        }

        return null;
    }

    /**
     * ¿Se queda cerca de la respuesta aprobada? De las palabras que escribió la IA (de 4 letras o más, sin saludos), al menos
     * CLOSE_TO_APPROVED tienen que venir de las respuestas de los temas que citó, del nombre del producto, del precio de hoy o
     * del nombre del cliente. Así una promesa que no está en el manual no sale sola aunque no traiga números.
     */
    public static function closeToApproved(string $text, Collection $cited, array $facts, ?Client $client = null): bool
    {
        $words = fn (string $s) => array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', TheftAlarms::fold($s), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn ($w) => mb_strlen($w) >= 4 && !in_array($w, self::FILLER, true))));
        $mine = $words($text);
        if ($mine === []) {
            return true;
        }
        $source = $cited->map(fn (AttentionManualItem $t) => ReplySuggester::answerOf($t))->implode(' ')
            . ' ' . ($facts['name'] ?? '') . ' ' . ($client?->first_name ?? '')
            . ' ' . (($facts['price_bs'] ?? null) !== null ? StoreChatRules::bs((int) $facts['price_bs']) : '');
        $known = $words($source);

        return count(array_intersect($mine, $known)) >= self::CLOSE_TO_APPROVED * count($mine);
    }

    /** El momento en que se cumplen $minutes minutos de horario del equipo desde $from (salta noches, domingos y feriados). */
    public static function dueAfter(Carbon $from, int $minutes): Carbon
    {
        $left = $minutes;
        for ($i = 0; $i <= 14; $i++) {
            $day = $from->copy()->startOfDay()->addDays($i);
            $window = DeliveryQuestion::windowToday(null, $day->copy()->setTime(12, 0));
            if ($window === null) {
                continue;
            }
            $start = $day->copy()->addMinutes((int) round($window[0] * 60));
            $end = $day->copy()->addMinutes((int) round($window[1] * 60));
            $begin = $start->max($from);
            if ($begin->gte($end)) {
                continue;
            }
            $available = (int) $begin->diffInMinutes($end);
            if ($available >= $left) {
                return $begin->copy()->addMinutes($left);
            }
            $left -= $available;
        }

        return $from->copy()->addMinutes($minutes);
    }

    // ── Si no vuelve a escribir ───────────────────────────────────────────────────────────────────────────────────────

    /**
     * La respuesta salió y pasó una hora de trabajo: si el cliente no volvió a escribir y nadie le escribió, pasa a su vendedora
     * (la dueña del chat o la del pedido) con su campanita, para que lo llame. Si volvió a escribir, o ya le escribió alguien,
     * no hace falta: el chat está en «Atención» de quien le toca.
     */
    private function follow(array &$out): void
    {
        $rows = AttentionAutoReply::where('status', AttentionAutoReply::SENT)->whereNull('followed_at')->whereNotNull('follow_due_at')
            ->where('follow_due_at', '<=', now())->orderBy('id')->limit(100)->get();
        foreach ($rows as $row) {
            $after = (int) ($row->reply_message_id ?: $row->message_id);
            $attended = WhatsappMessage::where('client_id', $row->client_id)->where('message_type', WhatsappMessage::TYPE_AGENT)->where('id', '>', $after)
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))->exists();
            $wrote = WhatsappMessage::where('client_id', $row->client_id)->where('is_from_client', true)->where('id', '>', $after)->exists()
                || AttentionAutoReply::where('client_id', $row->client_id)->where('status', AttentionAutoReply::SENT)->where('id', '>', $row->id)->exists();
            if ($attended || $wrote) {
                $row->forceFill(['followed_at' => now(), 'follow' => $attended ? AttentionAutoReply::FOLLOW_ATTENDED : AttentionAutoReply::FOLLOW_REPLIED])->save();
                $out['followed']++;
                continue;
            }
            $to = $this->sellerFor($row);
            $order = $row->order_id ? Order::find($row->order_id) : null;
            $row->forceFill(['followed_at' => now(), 'follow' => AttentionAutoReply::FOLLOW_SELLER, 'follow_to' => $to?->id])->save();
            $out['followed']++;
            if (!$order) {
                continue;
            }
            $this->log($order, 'ia_respondio_sola_sin_respuesta', 'La IA le contestó sola fuera de horario y el cliente no volvió a escribir en 1 hora de trabajo: '
                . ($to ? "pasa a {$to->names} para que lo llame." : 'pasa a la vendedora que le toque para que lo llame.'));
            if ($to) {
                try {
                    $to->notify(new OrderAssignedNotification($order, "La IA le contestó sola de noche al cliente de {$order->name} y no volvió a escribir: llámalo o escríbele para cerrar el pedido."));
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
    }

    /** A quién le toca: la dueña del chat o la del pedido (nunca «Atención automática» ni una cuenta desactivada). */
    private function sellerFor(AttentionAutoReply $row): ?User
    {
        $client = Client::find($row->client_id);
        $order = $row->order_id ? Order::find($row->order_id) : null;
        foreach (array_filter([$client ? ChatOwner::of($client) : null, $order?->agent_id]) as $id) {
            $user = User::find($id);
            if ($user && !AutoAccount::is($user->id) && !$user->isDeactivated()) {
                return $user;
            }
        }

        return null;
    }

    private function log(Order $order, string $action, string $text): void
    {
        try {
            OrderActivityLog::create(['order_id' => $order->id, 'user_id' => null, 'action' => $action, 'description' => $text]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ── El marcador del dueño ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Lo de los últimos DAYS días: cuántas respondió sola, cuántas pasaron a una persona (por qué) y qué pasó después con esos
     * pedidos (entregados, cancelados o rechazados, y los que siguen en marcha), contado por pedido.
     */
    public static function score(): array
    {
        $empty = ['sent' => 0, 'person' => 0, 'reasons' => [], 'after' => ['sent' => self::outcomes([]), 'person' => self::outcomes([])],
            'follow' => ['seller' => 0, 'replied' => 0, 'attended' => 0]];
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return $empty;
        }
        $rows = AttentionAutoReply::where('created_at', '>=', now()->subDays(self::DAYS))->whereIn('status', [AttentionAutoReply::SENT, AttentionAutoReply::PERSON])
            ->get(['id', 'status', 'reason_code', 'order_id', 'follow']);
        $sent = $rows->where('status', AttentionAutoReply::SENT);
        $person = $rows->where('status', AttentionAutoReply::PERSON);
        $sentOrders = $sent->pluck('order_id')->filter()->unique()->values()->all();
        // un pedido que la IA atendió alguna vez cuenta en «respondidas solas», no también en «pasaron a una persona»
        $personOrders = $person->pluck('order_id')->filter()->unique()->diff($sentOrders)->values()->all();

        return [
            'sent' => $sent->count(),
            'person' => $person->count(),
            'reasons' => $person->groupBy('reason_code')->map(fn ($g, $code) => ['code' => (string) $code, 'label' => self::REASONS[$code] ?? (string) $code, 'n' => $g->count()])
                ->sortByDesc('n')->values()->all(),
            'after' => ['sent' => self::outcomes($sentOrders), 'person' => self::outcomes($personOrders)],
            'follow' => ['seller' => $sent->where('follow', AttentionAutoReply::FOLLOW_SELLER)->count(), 'replied' => $sent->where('follow', AttentionAutoReply::FOLLOW_REPLIED)->count(),
                'attended' => $sent->where('follow', AttentionAutoReply::FOLLOW_ATTENDED)->count()],
        ];
    }

    /** @return array{orders: int, delivered: int, lost: int, open: int} */
    private static function outcomes(array $orderIds): array
    {
        if ($orderIds === []) {
            return ['orders' => 0, 'delivered' => 0, 'lost' => 0, 'open' => 0];
        }
        $byStatus = Order::whereIn('orders.id', $orderIds)->join('statuses', 'statuses.id', '=', 'orders.status_id')
            ->selectRaw('statuses.description AS s, COUNT(*) AS n')->groupBy('statuses.description')->pluck('n', 's');
        $delivered = (int) ($byStatus[OrderStatus::ENTREGADO] ?? 0);
        $lost = (int) ($byStatus[OrderStatus::CANCELADO] ?? 0) + (int) ($byStatus[OrderStatus::RECHAZADO] ?? 0);
        $orders = count($orderIds);

        return ['orders' => $orders, 'delivered' => $delivered, 'lost' => $lost, 'open' => max(0, $orders - $delivered - $lost)];
    }
}

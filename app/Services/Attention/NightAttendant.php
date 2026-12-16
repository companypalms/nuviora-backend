<?php

namespace App\Services\Attention;

use App\Constants\OrderStatus;
use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\AttentionSuggestion;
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
 * - lo que sale es la respuesta aprobada de UN tema marcado, TAL CUAL (con el nombre y el precio de hoy que pone el sistema):
 *   la IA solo elige el tema. Lo que escribió la IA tiene que ser esa respuesta (approvedMatch: casi toda y nada nuevo) y pasar
 *   la revisión de la etapa C (nunca dólares ni la tasa, nunca decir IA ni persona, ningún número que no esté en los datos,
 *   ningún médico ni garantía que no diga la ficha, ningún pago dado por recibido, ningún dato tapado); la respuesta aprobada
 *   también la pasa. Lo que la revisión frena no sale: queda para la vendedora con su porqué;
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
 *
 * Etapa E («La IA atiende a todos», AlwaysAttendant): la misma decisión, también en horario, con los temas que el dueño marcó
 * «La IA lo atiende siempre» y su propio interruptor y tope. Cada fila dice de qué etapa es (scope: NIGHT o ALWAYS) y eso no
 * cambia nunca: con «Atiende sola» encendida, lo que llega fuera de horario es de la D (contesta con sus temas y, si la E está
 * encendida, también con los de la E; cuenta en su tope, su gasto y su marcador); lo demás, con la E encendida, es de la E. Lo
 * propio de la E: solo anota lo de un producto con algún tema soltado (lo demás es la atención de siempre y no se cuenta); en
 * horario no hay «llegó la hora de abrir»; una vendedora que le cambió el estado al pedido hace poco lo está trabajando (no se
 * mete); una conversación larga son 3 respuestas en 24 horas; al contestar, el chat pasa a «Seguimiento» (la vendedora solo
 * recibe lo difícil) y se queda ahí aunque alguien lo abra (holdsChat) hasta que el cliente vuelva a escribir o, si a la hora de
 * trabajo no volvió a escribir, vuelve a «Atención» de su vendedora con la campanita (también si Meta avisa que no le llegó); y
 * el freno por tema (AlwaysAttendant::brakes, cada 10 minutos desde run). En las dos: la misma respuesta aprobada nunca le sale
 * dos veces al mismo cliente en 24 horas (si vuelve a preguntar lo mismo, lo sigue la vendedora), y al contestar la IA, la
 * sugerencia de la etapa C que quedó abierta para ese mensaje se vence (no cuenta como «ignorada»).
 */
final class NightAttendant
{
    public const SETTING = 'attention.auto_reply';

    /** De qué etapa es cada fila (attention_auto_replies.scope): la D, de noche, o la E, «La IA atiende a todos». Vacío: de noche. */
    public const NIGHT = 'night';
    public const ALWAYS = 'always';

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
     * Una conversación larga no es lo simple: a un mismo cliente, como mucho tantas respuestas solas en una misma noche (desde
     * que cerró el horario del equipo: nightStart; un sábado con su domingo, o un feriado, cuentan como una sola noche). Lo que
     * siga escribiendo lo atiende la vendedora al abrir.
     */
    public const MAX_PER_CLIENT = 3;

    /**
     * La misma respuesta aprobada dos veces al mismo cliente suena a robot: si en estas horas ya le salió la de ese tema y vuelve a
     * preguntar lo mismo, lo sigue la vendedora (la respuesta aprobada no le bastó).
     */
    public const REPEAT_HOURS = 24;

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

    /**
     * Lo que no cuenta para ver si lo que escribió la IA es la respuesta aprobada (saludos y palabras de todos los días que no
     * prometen nada). Igual nunca le llegan al cliente: lo que sale es la respuesta aprobada tal cual.
     */
    private const FILLER = ['hola', 'buenas', 'buenos', 'gracias', 'claro', 'perfecto', 'listo', 'saludos', 'dias', 'tardes', 'noches', 'amiga', 'amigo',
        'querida', 'querido', 'senora', 'senor', 'estimada', 'estimado', 'cualquier', 'duda', 'aqui', 'estoy', 'estamos', 'para', 'servirte', 'como',
        'esta', 'este', 'todo', 'bien', 'sigue', 'pendiente', 'gusto', 'encantada', 'feliz', 'noche', 'pedido', 'pedidos', 'producto', 'tranquila',
        'tranquilo', 'ayudarte', 'atenta', 'atento', 'quedo'];

    /**
     * Para soltar la respuesta aprobada de un tema, lo que escribió la IA tiene que ser esa respuesta: traer al menos esta parte
     * de sus palabras (las de 4 letras o más, sin saludos) y ninguna palabra nueva fuera del nombre, el producto y el precio.
     */
    public const COVERS_APPROVED = 0.8;

    /** El porqué de cada fila que pasó a una persona (o que no le tocaba), para el dueño. */
    public const REASONS = [
        'robot' => 'Preguntó si habla con un robot o con una persona: eso no se le contesta, lo atiende la vendedora.',
        'person' => 'Pidió algo que siempre atiende una persona (una llamada, una queja, un cambio, una devolución o un pago).',
        'not_text' => 'Mandó una foto, una nota de voz, un archivo o su ubicación.',
        'button' => 'Tocó un botón de un mensaje automático.',
        'private' => 'Es de «¿Te lo entregaron?» o de «Antes de recibir»: lo atiende una persona.',
        'auto' => 'Lo está confirmando el botón («Atención automática»).',
        'seller_live' => 'Una vendedora estaba conversando con el cliente.',
        'seller_busy' => 'Una vendedora está trabajando el pedido (le cambió el estado hace poco).',
        'no_order' => 'No tiene un pedido con un producto que tenga ficha.',
        'not_simple' => 'No es un caso simple.',
        'long' => 'Ya le contestó sola ' . self::MAX_PER_CLIENT . ' veces esta noche: una conversación larga la sigue la vendedora.',
        'not_allowed' => 'La IA no tenía una respuesta aprobada y marcada para esto.',
        'repeat' => 'Ya le había salido esa misma respuesta en las últimas 24 horas y volvió a preguntar: lo sigue la vendedora.',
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
        'no_topics' => 'Ningún tema de su producto lo atiende la IA: lo atiende la vendedora, como siempre.',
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
                self::dropQueued(self::NIGHT); // lo que esperaba no sale: queda para la vendedora, como antes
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
        AlwaysAttendant::unapproved($item); // etapa E: tampoco lo atiende siempre
        if (!SchemaCheck::hasColumn('attention_manual_items', 'auto_reply') || !$item->auto_reply) {
            return;
        }
        $item->forceFill(['auto_reply' => false, 'auto_reply_at' => now()])->save();
        self::audit('ia_atiende_sola_tema', 'attention_manual_item', (int) $item->id, ['on' => true], ['on' => false],
            'Dejó de estar aprobado en el manual: ya no lo contesta sola.');
    }

    /**
     * Etapa E: con qué alcance se anota un mensaje que llega ahora (null: ninguna de las dos lo atiende). La E, encendida pero sin
     * ningún tema soltado, no anota nada (no tiene con qué contestar).
     */
    public static function scopeNow(): ?string
    {
        if (self::settings()['enabled'] && self::offHours()) {
            return self::NIGHT;
        }

        return AlwaysAttendant::on() && AlwaysAttendant::anyTopic() ? self::ALWAYS : null;
    }

    /** ¿Está encendida la etapa de ese alcance? */
    public static function scopeOn(string $scope): bool
    {
        return $scope === self::ALWAYS ? AlwaysAttendant::on() : self::settings()['enabled'];
    }

    /** El alcance de una fila (vacía o sin la columna: de noche). */
    public static function scopeOf(AttentionAutoReply $row): string
    {
        return ($row->scope ?? null) === self::ALWAYS ? self::ALWAYS : self::NIGHT;
    }

    /** Solo las filas de ese alcance (sin la columna, todas son de noche). */
    public static function ofScope($query, string $scope)
    {
        if (!SchemaCheck::hasColumn('attention_auto_replies', 'scope')) {
            return $scope === self::ALWAYS ? $query->whereRaw('1 = 0') : $query;
        }

        return $scope === self::ALWAYS ? $query->where('scope', self::ALWAYS) : $query->where(fn ($q) => $q->whereNull('scope')->orWhere('scope', self::NIGHT));
    }

    /**
     * Los temas con que puede contestar una fila de ese alcance: de noche, los que el dueño marcó «La IA puede contestar sola» y,
     * con la E encendida, también los que atiende siempre; con la E, solo los que atiende siempre.
     */
    public static function topicsFor(int $productId, string $scope): Collection
    {
        $always = AlwaysAttendant::on() ? AlwaysAttendant::topics($productId) : collect();
        if ($scope === self::ALWAYS) {
            return $always;
        }
        $night = self::settings()['enabled'] ? self::allowedTopics($productId) : collect();

        return $night->concat($always)->unique('id')->sortBy([['seen', 'desc'], ['id', 'asc']])->take(ReplySuggester::MAX_TOPICS)->values();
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

    /** Las llamadas a la IA de hoy (hora de Venezuela) de esa etapa: es lo que cuenta su tope. */
    public static function todayAsked(string $scope = self::NIGHT): int
    {
        return self::ofScope(AttentionAutoReply::where('asked_at', '>=', now()->startOfDay()), $scope)->count();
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
     * al instante. Solo con el interruptor encendido, fuera del horario del equipo (o, con la etapa E encendida, a cualquier hora:
     * scopeNow) y con la clave de la firma en el servidor; si no, no deja rastro (atiende la vendedora, como hoy).
     *
     * @param  string  $signature  lo que dijo WebhookSignature::check del aviso
     * @param  bool  $tapped  tocó un botón (o una opción de una lista) de un mensaje nuestro
     * @param  int  $batch  cuántos mensajes traía el aviso de Meta
     */
    public function onIncoming(WhatsappMessage $message, string $signature, bool $tapped, int $batch): void
    {
        if (!$message->is_from_client || !$message->client_id || !self::says($message) || !SchemaCheck::hasTable('attention_auto_replies')
            || !WebhookSignature::hasSecret() || ($scope = self::scopeNow()) === null) {
            return; // una reacción (un 👍 sobre un mensaje) llega vacía: no es algo que contestar
        }
        try {
            AttentionAutoReply::firstOrCreate(['message_id' => $message->id], [
                'client_id' => $message->client_id, 'order_id' => $message->order_id, 'status' => AttentionAutoReply::QUEUED,
                'signed' => $signature === WebhookSignature::OK, 'button' => $tapped, 'batch' => max(1, min(255, $batch)),
            ] + (SchemaCheck::hasColumn('attention_auto_replies', 'scope') ? ['scope' => $scope] : []));
        } catch (QueryException) {
            // Meta reenvió el mismo aviso: ya estaba anotado
        }
    }

    /**
     * ¿El mensaje del cliente dice algo (un texto o un archivo)? Una reacción (un emoji sobre un mensaje) u otro aviso sin nada
     * que leer se guarda vacío: no es un mensaje nuevo ni cuenta como que «volvió a escribir».
     */
    private static function says(WhatsappMessage $m): bool
    {
        return trim((string) $m->body) !== '' || !empty($m->media);
    }

    /** Lo mismo, en la consulta: solo los mensajes del cliente que dicen algo. */
    private static function saying($query)
    {
        return $query->where('is_from_client', true)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('body')->where('body', '!=', ''))->orWhereNotNull('media'));
    }

    /** Apagada esa etapa: lo que esperaba de ella no sale (no cuenta en el marcador). */
    public static function dropQueued(string $scope = self::NIGHT): void
    {
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return;
        }
        self::ofScope(AttentionAutoReply::where('status', AttentionAutoReply::QUEUED), $scope)->update(['status' => AttentionAutoReply::SKIPPED, 'reason_code' => 'off',
            'reason' => $scope === self::ALWAYS ? 'Se apagó «La IA atiende a todos».' : self::REASONS['off'], 'updated_at' => now()]);
    }

    // ── Cada minuto (atencion:responder-sola) ─────────────────────────────────────────────────────────────────────────

    /** @return array{sent: int, person: int, skipped: int, waiting: int, followed: int} */
    public function run(): array
    {
        $out = ['sent' => 0, 'person' => 0, 'skipped' => 0, 'waiting' => 0, 'followed' => 0];
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return $out;
        }
        $this->undelivered($out);
        $this->answerQueued($out);
        $this->follow($out);
        // etapa E: el freno por tema (cada 10 minutos; solo mira los temas que la IA atiende siempre)
        try {
            AlwaysAttendant::brakes();
        } catch (\Throwable $e) {
            report($e);
        }

        return $out;
    }

    /**
     * Una respuesta que Meta aceptó y después avisó que no le llegó al cliente («fallido», WhatsAppDeliveryStatus): no fue una
     * respondida sola. Pasa a una persona (no cuenta en «Respondidas solas» ni en lo que pasó con sus pedidos, y a la hora de
     * trabajo no sale la campanita de «no volvió a escribir»). De noche (la D) el chat nunca salió de «Atención» de su vendedora.
     * La E lo había pasado a «Seguimiento»: vuelve a «Atención» y suena la campanita de su vendedora, porque el cliente no recibió
     * nada (si no, se quedaría escondido hasta que vuelva a escribir; por ejemplo, con el 131042 de Meta fallan todas).
     */
    private function undelivered(array &$out): void
    {
        $rows = AttentionAutoReply::where('status', AttentionAutoReply::SENT)->whereNotNull('reply_message_id')
            ->where('sent_at', '>=', now()->subDays(2))->get();
        if ($rows->isEmpty()) {
            return;
        }
        $failed = WhatsappMessage::whereIn('id', $rows->pluck('reply_message_id')->all())->where('status', 'failed')->pluck('id')->all();
        foreach ($rows->whereIn('reply_message_id', $failed) as $row) {
            $always = self::scopeOf($row) === self::ALWAYS;
            $this->finish($row, AttentionAutoReply::PERSON, 'failed', 'Meta avisó que la respuesta no le llegó al cliente: lo atiende la vendedora.');
            $out['person']++;
            $order = $row->order_id ? Order::find($row->order_id) : null;
            if ($order) {
                $this->log($order, 'ia_respondio_sola_no_llego', ($always ? 'La respuesta que la IA le mandó sola («La IA atiende a todos»)'
                    : 'La respuesta que la IA le mandó sola fuera de horario') . ' no le llegó al cliente (Meta la rechazó): lo atiende la vendedora.');
            }
            if (!$always) {
                continue;
            }
            self::recalculateChat((int) $row->client_id); // la fila ya no es «enviada»: el chat vuelve a «Atención» (holdsChat)
            $to = $order ? $this->sellerFor($row) : null;
            if ($to) {
                try {
                    $to->notify(new OrderAssignedNotification($order, "La respuesta que la IA le mandó sola al cliente de {$order->name} no le llegó (Meta la rechazó): "
                        . 'escríbele o llámalo.'));
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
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
            $newest = (int) self::saying(WhatsappMessage::where('client_id', $clientId))->max('id');
            if (!$message || $newest > (int) $message->id) {
                $this->finish($latest, AttentionAutoReply::SKIPPED, 'merged');
                $out['skipped']++;
                continue;
            }
            if (($message->created_at ?? now())->gt(now()->subSeconds(self::GATHER_SECONDS))) {
                $out['waiting']++;
                continue; // todavía puede estar escribiendo
            }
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
            // PER_RUN cuenta solo lo que esperó a la IA: lo que se decide sin llamarla (con la E encendida, la mayoría de los
            // mensajes del día: otro producto, un pedido en ruta, una vendedora conversando) no atrasa a los demás
            if ($latest->asked_at !== null) {
                $done++;
            }
        }
    }

    /**
     * Lo que pasa con el último mensaje del cliente: la IA le contesta sola, o queda para una persona con su porqué. Lo que sale
     * es la respuesta aprobada de UN tema marcado, tal cual (ReplySuggester::approvedText): la IA solo elige cuál, y lo que
     * escribió tiene que ser esa respuesta (approvedMatch). Así una promesa corta de la IA («Sí, hoy», «Envío gratis») nunca
     * le llega al cliente. Con el alcance de la fila (de noche, la D; siempre, la E): sus temas, su interruptor y su tope.
     */
    private function decide(AttentionAutoReply $row, WhatsappMessage $message): string
    {
        $scope = self::scopeOf($row);
        $always = $scope === self::ALWAYS;
        $client = Client::find($row->client_id);
        // ¿le tocaba? (un pedido simple de un producto con ficha): el marcador compara solo esos (null: se mira al cerrar la fila)
        $candidate = null;
        $person = function (string $code, ?string $reason = null) use ($row, $client, $message, &$candidate) {
            $this->setCandidate($row, $candidate ?? $this->isCandidate($client, $message));

            return $this->finish($row, AttentionAutoReply::PERSON, $code, $reason);
        };
        $skip = fn (string $code) => $this->finish($row, AttentionAutoReply::SKIPPED, $code,
            $code === 'off' && $always ? 'Se apagó «La IA atiende a todos».' : null);

        // lo que no le toca (no cuenta en el marcador)
        if (!self::scopeOn($scope)) {
            return $skip('off');
        }
        if (!$client || ReplySuggester::answered($message)) {
            return $skip('answered');
        }
        [$order, $product] = $this->suggester->orderAndProduct($client, $message, null);
        // etapa E: solo atiende lo de un producto con algún tema soltado. Lo demás es la atención de siempre de la vendedora: no
        // se cuenta como que «pasó a una vendedora» (si no, el marcador contaría casi todo lo que pasa en horario)
        if ($always && (!$order || !$product || self::topicsFor((int) $product->id, self::ALWAYS)->isEmpty())) {
            return $skip('no_topics');
        }
        // lo que decide el código, sin gastar
        $at = $message->sent_at ?? $message->created_at;
        $why = match (true) {
            !$always && !self::offHours() => ['opening', null],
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
            if ($always && $why[0] === 'seller_live') {
                $candidate = false; // etapa E: una vendedora conversando con él es la atención de siempre, no algo que le tocaba a la IA
            }

            return $person(...$why);
        }
        if (!$order || !$product) {
            $candidate = false;

            return $person('no_order');
        }
        $row->forceFill(['order_id' => $order->id, 'product_id' => $product->id]);
        if (($simple = self::notSimple($order)) !== null) {
            $candidate = false;

            return $person('not_simple', $simple);
        }
        $facts = $this->facts->for($product, CarbonImmutable::now());
        if (!StoreChatRules::hasFicha($facts['ficha'])) {
            $candidate = false;

            return $person('no_order', 'El producto no tiene ficha: la IA no sabe qué decir de él.');
        }
        $candidate = true;
        // etapa E (en horario la vendedora está trabajando): si una persona le cambió el estado al pedido hace poco, lo está
        // atendiendo (por ejemplo, lo llamó y lo pasó a «Llamado 1»): la IA no se mete. En la E, eso es la atención de siempre
        // (no le tocaba a la IA); de noche (la D), sí cuenta como que pasó a una persona
        if ($this->sellerBusy($order)) {
            $candidate = !$always;

            return $person('seller_busy');
        }
        // una conversación larga: de noche, 3 respuestas desde que cerró el horario; con la E, 3 en 24 horas
        $since = $always ? now()->subHours(AlwaysAttendant::LONG_HOURS) : self::nightStart(now());
        if (AttentionAutoReply::where('client_id', $client->id)->where('status', AttentionAutoReply::SENT)->where('sent_at', '>=', $since)->count() >= self::MAX_PER_CLIENT) {
            return $person('long', $always ? 'Ya le contestó sola ' . self::MAX_PER_CLIENT . ' veces en 24 horas: una conversación larga la sigue la vendedora.' : null);
        }
        $topics = self::topicsFor((int) $product->id, $scope);
        if ($topics->isEmpty()) {
            return $person('not_allowed', 'Ningún tema de ' . StoreChatFacts::name($product) . ' está marcado '
                . ($always ? '«La IA lo atiende siempre».' : '«La IA puede contestar sola».'));
        }
        $mode = self::mode();
        if ($mode === 'off') {
            return $person('unavailable');
        }
        if (self::todayAsked($scope) >= ($always ? AlwaysAttendant::settings()['daily'] : self::settings()['daily'])) {
            return $person('limit');
        }

        // la IA (o el ejemplo, sin clave en la PC de pruebas), con la misma revisión de la etapa C
        $row->forceFill(['asked_at' => now()])->save();
        $draft = $this->suggester->compose($client, $message, $order, $product, $facts, $mode === 'example', $topics, true, $always ? AlwaysAttendant::FORMAT : null);
        $row->forceFill(['example' => $draft['example'], 'model' => $draft['model'], 'tokens_in' => $draft['tokens_in'], 'tokens_out' => $draft['tokens_out'],
            'raw_text' => $draft['raw_text'], 'item_ids' => $draft['item_ids']]);
        $cited = $topics->whereIn('id', $draft['item_ids'])->values();
        $why = match (true) {
            $draft['status'] === AttentionSuggestion::FAILED => ['failed', 'La IA no contestó (ya quedó contado en «La IA falló N veces hoy»).'],
            $draft['status'] === AttentionSuggestion::NONE => ['not_allowed', null],
            $draft['status'] === AttentionSuggestion::BLOCKED => ['review', 'La revisión la frenó: ' . ($draft['reason'] ?? 'no pasó')],
            $draft['status'] !== AttentionSuggestion::READY || trim((string) $draft['text']) === '' => ['not_allowed', null],
            $cited->isEmpty() => ['not_allowed', 'La IA no usó ningún tema marcado: no se manda sola.'],
            default => null,
        };
        if ($why !== null) {
            return $person(...$why);
        }
        $match = self::approvedMatch((string) $draft['text'], $cited, $facts, $client);
        if ($match === null) {
            return $person('review', 'Lo que escribió la IA no es la respuesta aprobada del tema (le falta parte o le agrega algo): no se manda sola.');
        }
        // la misma respuesta aprobada dos veces al mismo cliente suena a robot: si vuelve a preguntar lo mismo, lo sigue la vendedora
        if (self::repeated((int) $client->id, (int) $match->id)) {
            return $person('repeat');
        }
        // lo que sale: la respuesta aprobada del tema tal cual, con el nombre y el precio de hoy que pone el sistema
        $text = ReplySuggester::approvedText($match, $client, $facts);
        if (($problem = ReplySuggester::reviewApproved($text, $match, $facts)) !== null) {
            return $person('review', 'La revisión frenó la respuesta aprobada del tema: ' . $problem);
        }

        // mientras la IA pensaba: alguien le contestó, el cliente volvió a escribir o abrió el horario
        if (ReplySuggester::answered($message)) {
            return $skip('answered');
        }
        if ((int) self::saying(WhatsappMessage::where('client_id', $client->id))->max('id') > (int) $message->id) {
            return $skip('merged');
        }
        if (!$always && !self::offHours()) {
            return $person('opening');
        }
        // mientras la IA pensaba, el dueño la apagó (lo que esperaba ya quedó «Se apagó»), desmarcó el tema o cambió su respuesta
        if (!self::scopeOn($scope) || AttentionAutoReply::whereKey($row->id)->value('status') !== AttentionAutoReply::QUEUED) {
            return $skip('off');
        }
        $still = self::topicsFor((int) $product->id, $scope)->firstWhere('id', $match->id);
        if (!$still || ReplySuggester::answerOf($still) !== ReplySuggester::answerOf($match)) {
            return $person('not_allowed', 'Mientras la IA pensaba, el tema dejó de estar marcado o cambió su respuesta: no se manda sola.');
        }

        // la fila sigue siendo de su etapa (scope no cambia): de noche, con «Atiende sola» encendida, la respuesta con un tema que la
        // IA atiende siempre es de la D (contó en su tope y en su gasto); el freno de ese tema la mira igual (AlwaysAttendant::current)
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
            if ($always) {
                self::recalculateChat((int) $client->id); // lo que no salió no cuenta: el chat sigue en «Atención» de su vendedora
            }

            return $person('failed', 'No salió el mensaje (' . rtrim((string) $error, '.') . '): lo atiende la vendedora.');
        }
        $this->setCandidate($row, true);
        $row->forceFill(['status' => AttentionAutoReply::SENT, 'reason_code' => null, 'reason' => null, 'text' => $text, 'item_ids' => [(int) $match->id],
            'reply_message_id' => $sent->id, 'sent_at' => now(), 'follow_due_at' => self::dueAfter(now(), self::FOLLOW_MINUTES)])->save();
        // etapa E: el chat pasa a «Seguimiento» (la vendedora solo recibe lo difícil) y se queda ahí hasta que el cliente vuelva a
        // escribir o pase la hora sin respuesta (holdsChat; va después de guardar la fila «enviada», que es lo que lo sostiene)
        if ($always) {
            self::moveChat((int) $client->id, 'follow_up');
        }
        // la sugerencia de la etapa C que quedó abierta para este mensaje (la vendedora abrió el chat antes de que contestara la IA)
        // ya no cuenta: si la vendedora escribe después, no es que la ignoró
        self::expireSuggestions((int) $client->id, (int) $message->id);
        $this->log($order, 'ia_respondio_sola', ($always
            ? "La IA le contestó sola al cliente por WhatsApp («La IA atiende a todos») con la respuesta aprobada de «{$match->topic}». "
            : "Fuera de horario, la IA le contestó sola al cliente por WhatsApp con la respuesta aprobada de «{$match->topic}». ")
            . 'Míralo en el chat: dice «Respondida sola».');

        return AttentionAutoReply::SENT;
    }

    /** ¿Ya le salió a este cliente la respuesta aprobada de ese tema en las últimas REPEAT_HOURS horas (de día o de noche)? */
    private static function repeated(int $clientId, int $itemId): bool
    {
        return AttentionAutoReply::where('client_id', $clientId)->where('status', AttentionAutoReply::SENT)
            ->where('sent_at', '>=', now()->subHours(self::REPEAT_HOURS))->pluck('item_ids')
            ->contains(fn ($ids) => in_array($itemId, array_map('intval', (array) $ids), true));
    }

    /** Las sugerencias de la etapa C todavía abiertas de este cliente, hasta ese mensaje: se vencen (EXPIRED: no cuentan). */
    private static function expireSuggestions(int $clientId, int $messageId): void
    {
        if (!SchemaCheck::hasTable('attention_suggestions')) {
            return;
        }
        try {
            AttentionSuggestion::where('client_id', $clientId)->where('status', AttentionSuggestion::READY)->whereNull('outcome')
                ->where('message_id', '<=', $messageId)->update(['outcome' => AttentionSuggestion::EXPIRED, 'outcome_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Cierra la fila con su estado y su porqué. Devuelve el estado. Si mientras tanto el dueño la apagó (dropQueued ya la dejó
     * «Se apagó»), queda así: no cuenta como que pasó a una persona.
     */
    private function finish(AttentionAutoReply $row, string $status, string $code, ?string $reason = null): string
    {
        if ($status !== AttentionAutoReply::SKIPPED && $row->exists
            && AttentionAutoReply::whereKey($row->id)->where('status', AttentionAutoReply::SKIPPED)->where('reason_code', 'off')->exists()) {
            [$status, $code, $reason] = [AttentionAutoReply::SKIPPED, 'off', null];
        }
        $row->forceFill(['status' => $status, 'reason_code' => $code, 'reason' => mb_substr($reason ?? self::REASONS[$code] ?? $code, 0, 300)])->save();

        return $status;
    }

    /**
     * ¿Le tocaba a la IA? Un pedido simple (SIMPLE_STATUSES, a domicilio y pagando al recibir, un solo producto, sin otro pedido
     * abierto, sin el botón ni pagos) de un producto con ficha. Lo que pasó a una persona sin que le tocara (un pedido en ruta,
     * un lead, lo privado, lo del botón) no se compara con lo que contestó sola: casi siempre se entrega y engañaría al dueño.
     */
    private function isCandidate(?Client $client, WhatsappMessage $message): bool
    {
        if (!$client) {
            return false;
        }
        try {
            [$order, $product] = $this->suggester->orderAndProduct($client, $message, null);

            return $order && $product && self::notSimple($order) === null
                && StoreChatRules::hasFicha($this->facts->for($product, CarbonImmutable::now())['ficha']);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function setCandidate(AttentionAutoReply $row, bool $candidate): void
    {
        if (SchemaCheck::hasColumn('attention_auto_replies', 'candidate')) {
            $row->candidate = $candidate;
        }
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

    /**
     * Etapa E: ¿una persona le cambió el estado al pedido hace poco (LIVE_MINUTES)? Lo está trabajando (lo llamó, lo pasó a
     * «Llamado 1»…): la IA no se mete. No cuenta lo que mueve el sistema solo ni «Atención automática».
     */
    private function sellerBusy(Order $order): bool
    {
        try {
            $auto = AutoAccount::id();

            return OrderActivityLog::where('order_id', $order->id)->where('action', 'status_changed')->whereNotNull('user_id')
                ->when($auto, fn ($q, $id) => $q->where('user_id', '!=', $id))
                ->where('created_at', '>=', now()->subMinutes(self::LIVE_MINUTES))->exists();
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Etapa E: el chat a una pestaña de «WhatsApp CRM», como si la vendedora lo moviera a mano («Mover a…»): al contestar la IA,
     * a «Seguimiento»; si el cliente no vuelve a escribir, a la hora de trabajo vuelve a «Atención». Mientras tanto, volver a
     * calcular el chat (abrirlo, un automático, el chat del pedido) lo deja en «Seguimiento» (holdsChat). Cuando el cliente
     * escribe, el chat se vuelve a calcular solo (vuelve a «Atención»). Nunca rompe la respuesta.
     */
    private static function moveChat(int $clientId, string $bucket): void
    {
        if (!SchemaCheck::hasTable('whatsapp_conversations')) {
            return;
        }
        try {
            $conv = \App\Models\WhatsappConversation::firstOrCreate(['client_id' => $clientId, 'status' => 'open'], ['conversation_bucket' => $bucket]);
            $conv->update(['conversation_bucket' => $bucket, 'is_manual_bucket' => true]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Etapa E: ¿el chat se queda en «Seguimiento» porque la IA le contestó sola («La IA atiende a todos») y el cliente todavía no
     * volvió a escribir? Lo pregunta ConversationBucketService::recalculate: como la respuesta de la IA es un automático (desde la
     * `.240` no cuenta para las pestañas), sin esto el chat volvería a «Atención» apenas la vendedora lo abre y parecería sin
     * contestar. Se sostiene mientras: la respuesta salió y no falló, todavía no pasó su hora de trabajo (follow_due_at; ahí lo
     * decide follow), el cliente no escribió después y el pedido sigue en lo simple (si ya lo trabajaron, la regla de siempre).
     */
    public static function holdsChat(int $clientId): bool
    {
        if (!SchemaCheck::hasColumn('attention_auto_replies', 'scope')) {
            return false;
        }
        try {
            $row = AttentionAutoReply::where('client_id', $clientId)->where('status', AttentionAutoReply::SENT)->where('scope', self::ALWAYS)
                ->whereNull('followed_at')->whereNotNull('reply_message_id')->where('follow_due_at', '>', now())->orderByDesc('id')->first();
            if (!$row) {
                return false;
            }
            $reply = WhatsappMessage::whereKey($row->reply_message_id)->first(['id', 'status']);
            if (!$reply || $reply->status === 'failed' || self::saying(WhatsappMessage::where('client_id', $clientId))->where('id', '>', $reply->id)->exists()) {
                return false;
            }
            $order = $row->order_id ? Order::find($row->order_id) : null;

            return $order !== null
                && in_array((string) DB::table('statuses')->where('id', $order->status_id)->value('description'), self::SIMPLE_STATUSES, true);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** El chat vuelve a calcularse con la regla de las pestañas (lo que no salió no cuenta). */
    private static function recalculateChat(int $clientId): void
    {
        if (!SchemaCheck::hasTable('whatsapp_conversations')) {
            return;
        }
        try {
            \App\Services\ConversationBucketService::recalculate($clientId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Por qué el pedido no es un caso simple (null: lo es). */
    public static function notSimple(Order $order): ?string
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
     * ¿Lo que escribió la IA es la respuesta aprobada de uno de los temas que citó? Devuelve ese tema (null: no lo es, no sale
     * nada). Se miran las palabras de 4 letras o más, sin saludos, en los dos sentidos:
     * - tiene que traer al menos COVERS_APPROVED de las palabras de esa respuesta (con el precio de hoy ya puesto);
     * - y ninguna palabra nueva: todo lo demás viene de esa respuesta, del nombre del producto, del precio o del nombre del cliente.
     * Si no escribió ninguna palabra que cuente («Sí», «¡Claro! 😊», «Sí, hoy.»), no es la respuesta aprobada. Igual, lo que
     * sale es la respuesta aprobada tal cual (ReplySuggester::approvedText), nunca lo que escribió la IA.
     */
    public static function approvedMatch(string $text, Collection $cited, array $facts, ?Client $client = null): ?AttentionManualItem
    {
        $words = fn (string $s) => array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', TheftAlarms::fold($s), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn ($w) => mb_strlen($w) >= 4 && !in_array($w, self::FILLER, true))));
        $mine = $words($text);
        if ($mine === []) {
            return null;
        }
        $price = ($facts['price_bs'] ?? null) !== null ? StoreChatRules::bs((int) $facts['price_bs']) : '';
        $always = $words(($facts['name'] ?? '') . ' ' . ($client?->first_name ?? '') . ' ' . $price);
        foreach ($cited as $topic) {
            // la respuesta aprobada como la vería el cliente: el precio de hoy puesto y sin lo que va entre corchetes ([nombre])
            $answer = (string) preg_replace('/\[\s*precio de hoy en bs\.?\s*\]/iu', $price, ReplySuggester::answerOf($topic));
            $theirs = $words((string) preg_replace('/\[[^\[\]]*\]/u', ' ', $answer));
            if ($theirs === [] || array_diff($mine, $theirs, $always) !== []) {
                continue;
            }
            if (count(array_intersect($theirs, $mine)) >= self::COVERS_APPROVED * count($theirs)) {
                return $topic;
            }
        }

        return null;
    }

    /** ¿Es la respuesta aprobada de alguno de los temas citados? (approvedMatch) */
    public static function closeToApproved(string $text, Collection $cited, array $facts, ?Client $client = null): bool
    {
        return self::approvedMatch($text, $cited, $facts, $client) !== null;
    }

    /**
     * Cuándo empezó «esta noche»: la última vez que cerró el horario del equipo antes de $at (de lunes a sábado a las 19:00). Un
     * domingo o un feriado no abren: el sábado a las 19:00 empieza una noche que dura hasta el lunes a las 8:00.
     */
    public static function nightStart(Carbon $at): Carbon
    {
        for ($i = 0; $i <= 14; $i++) {
            $day = $at->copy()->startOfDay()->subDays($i);
            $window = DeliveryQuestion::windowToday(null, $day->copy()->setTime(12, 0));
            if ($window === null) {
                continue;
            }
            $end = $day->copy()->addMinutes((int) round($window[1] * 60));
            if ($end->lte($at)) {
                return $end;
            }
        }

        return $at->copy()->subDays(14);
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
     * La respuesta salió y pasó una hora de trabajo: si el cliente no volvió a escribir (una reacción no cuenta), nadie le escribió
     * y nadie trabajó el pedido (workedSince), pasa a su vendedora (la dueña del chat o la del pedido) con su campanita, para
     * que lo llame. Si volvió a escribir, o ya lo atendió alguien, no hace falta: el chat está en «Atención» de quien le toca.
     */
    private function follow(array &$out): void
    {
        $rows = AttentionAutoReply::where('status', AttentionAutoReply::SENT)->whereNull('followed_at')->whereNotNull('follow_due_at')
            ->where('follow_due_at', '<=', now())->orderBy('id')->limit(100)->get();
        foreach ($rows as $row) {
            $after = (int) ($row->reply_message_id ?: $row->message_id);
            $attended = WhatsappMessage::where('client_id', $row->client_id)->where('message_type', WhatsappMessage::TYPE_AGENT)->where('id', '>', $after)
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))->exists();
            // una reacción (un 👍 sobre la respuesta) llega vacía: no es que volvió a escribir
            $wrote = self::saying(WhatsappMessage::where('client_id', $row->client_id))->where('id', '>', $after)->exists()
                || AttentionAutoReply::where('client_id', $row->client_id)->where('status', AttentionAutoReply::SENT)->where('id', '>', $row->id)->exists();
            $order = $row->order_id ? Order::find($row->order_id) : null;
            // lo atendió alguien sin escribir en el chat: lo llamó y lo pasó de estado (o se canceló, o ya no es un caso simple)
            $attended = $attended || ($order !== null && $this->workedSince($order, $row->sent_at ?? $row->created_at));
            if ($attended || $wrote) {
                $row->forceFill(['followed_at' => now(), 'follow' => $attended ? AttentionAutoReply::FOLLOW_ATTENDED : AttentionAutoReply::FOLLOW_REPLIED])->save();
                $out['followed']++;
                continue;
            }
            $to = $this->sellerFor($row);
            $row->forceFill(['followed_at' => now(), 'follow' => AttentionAutoReply::FOLLOW_SELLER, 'follow_to' => $to?->id])->save();
            $out['followed']++;
            $always = self::scopeOf($row) === self::ALWAYS;
            if ($always) {
                self::moveChat((int) $row->client_id, 'requires_attention'); // etapa E: el chat vuelve a «Atención» de su vendedora
            }
            if (!$order) {
                continue;
            }
            $this->log($order, 'ia_respondio_sola_sin_respuesta', ($always ? 'La IA le contestó sola' : 'La IA le contestó sola fuera de horario')
                . ' y el cliente no volvió a escribir en 1 hora de trabajo: '
                . ($to ? "pasa a {$to->names} para que lo llame." : 'pasa a la vendedora que le toque para que lo llame.'));
            if ($to) {
                try {
                    $to->notify(new OrderAssignedNotification($order, ($always ? "La IA le contestó sola al cliente de {$order->name}" : "La IA le contestó sola de noche al cliente de {$order->name}")
                        . ' y no volvió a escribir: llámalo o escríbele para cerrar el pedido.'));
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
    }

    /**
     * ¿Alguien ya trabajó el pedido después de la respuesta sola, aunque no escribiera en el chat? Ya no está en lo simple
     * (lo confirmaron, se fue a la agencia, se canceló…) o una persona le cambió el estado (por ejemplo, a «Llamado 1»: ya lo
     * llamó). Entonces la campanita de «llámalo» sobra.
     */
    private function workedSince(Order $order, ?\Carbon\CarbonInterface $since): bool
    {
        $status = (string) DB::table('statuses')->where('id', $order->status_id)->value('description');
        if (!in_array($status, self::SIMPLE_STATUSES, true)) {
            return true;
        }
        try {
            return $since !== null && OrderActivityLog::where('order_id', $order->id)->where('action', 'status_changed')->whereNotNull('user_id')
                ->where('created_at', '>', $since)->exists();
        } catch (\Throwable $e) {
            report($e);

            return false;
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
     * Lo de los últimos DAYS días: cuántas respondió sola, cuántas le tocaban (un pedido simple de un producto con ficha) y
     * pasaron a una persona (por qué), cuántas no le tocaban (un pedido ya trabajado, un lead, lo privado, lo del botón: no se
     * comparan) y qué pasó después con esos pedidos (entregados, cancelados o rechazados, y los que siguen en marcha), contado
     * por pedido. Así «qué pasó con los que contestó sola» se compara con pedidos parecidos, no con pedidos que ya iban en ruta.
     * $scope: de qué etapa (de noche, la D; siempre, la E «La IA atiende a todos»).
     */
    public static function score(string $scope = self::NIGHT): array
    {
        $empty = ['sent' => 0, 'person' => 0, 'not_theirs' => 0, 'reasons' => [], 'not_theirs_reasons' => [],
            'after' => ['sent' => self::outcomes([]), 'person' => self::outcomes([])], 'follow' => ['seller' => 0, 'replied' => 0, 'attended' => 0]];
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return $empty;
        }
        $hasCandidate = SchemaCheck::hasColumn('attention_auto_replies', 'candidate');
        $rows = self::ofScope(AttentionAutoReply::where('created_at', '>=', now()->subDays(self::DAYS))->whereIn('status', [AttentionAutoReply::SENT, AttentionAutoReply::PERSON]), $scope)
            ->get(array_merge(['id', 'status', 'reason_code', 'order_id', 'follow'], $hasCandidate ? ['candidate'] : []));
        $sent = $rows->where('status', AttentionAutoReply::SENT);
        $person = $rows->where('status', AttentionAutoReply::PERSON);
        // sin la columna (la migración todavía no corrió), todo lo que pasó a una persona cuenta como antes
        [$theirs, $notTheirs] = $hasCandidate ? $person->partition(fn (AttentionAutoReply $r) => (bool) $r->candidate) : [$person, collect()];
        $sentOrders = $sent->pluck('order_id')->filter()->unique()->values()->all();
        // un pedido que la IA atendió alguna vez cuenta en «respondidas solas», no también en «pasaron a una persona»
        $personOrders = $theirs->pluck('order_id')->filter()->unique()->diff($sentOrders)->values()->all();
        $reasons = fn (Collection $group) => $group->groupBy('reason_code')
            ->map(fn ($g, $code) => ['code' => (string) $code, 'label' => self::reasonLabel((string) $code, $scope), 'n' => $g->count()])
            ->sortByDesc('n')->values()->all();

        return [
            'sent' => $sent->count(),
            'person' => $theirs->count(),
            'not_theirs' => $notTheirs->count(),
            'reasons' => $reasons($theirs),
            'not_theirs_reasons' => $reasons($notTheirs),
            'after' => ['sent' => self::outcomes($sentOrders), 'person' => self::outcomes($personOrders)],
            'follow' => ['seller' => $sent->where('follow', AttentionAutoReply::FOLLOW_SELLER)->count(), 'replied' => $sent->where('follow', AttentionAutoReply::FOLLOW_REPLIED)->count(),
                'attended' => $sent->where('follow', AttentionAutoReply::FOLLOW_ATTENDED)->count()],
        ];
    }

    /** El porqué de un código, para el dueño (en la etapa E, «esta noche» no aplica). */
    public static function reasonLabel(string $code, string $scope = self::NIGHT): string
    {
        if ($scope === self::ALWAYS && $code === 'long') {
            return 'Ya le contestó sola ' . self::MAX_PER_CLIENT . ' veces en 24 horas: una conversación larga la sigue la vendedora.';
        }

        return self::REASONS[$code] ?? $code;
    }

    /** @return array{orders: int, delivered: int, lost: int, open: int} */
    public static function outcomes(array $orderIds): array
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

<?php

namespace App\Services\Attention;

use App\Constants\OrderStatus;
use App\Http\Controllers\AttentionSuggestionController;
use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\AttentionSuggestion;
use App\Models\CalendarMark;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Services\Inventory\Watch\TheftAlarms;
use App\Services\StoreChat\StoreChatFacts;
use App\Support\SchemaCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * La IA en WhatsApp, etapa E: «La IA atiende a todos» (proyecto 4; el dueño aprobó la ficha el 15/12/2026 con «apruebo todo»:
 * guias/trabajo/proyectos-1512/4-ia-primera-linea.md). Lo de la etapa D (NightAttendant), también en horario y de noche, para
 * todos los clientes, pero SOLO por tema: un tema del «Manual de atención» pasa a «La IA lo atiende siempre» cuando el dueño lo
 * prende. Se le recomienda prenderlo solo cuando la medición lo justifica: «Listo para soltar» (la meta de la etapa C: las
 * vendedoras usan su sugerencia tal cual) y que lo que contestó sola de noche (la etapa D) no se cayó más que lo de las vendedoras.
 *
 * La decisión de cada mensaje (lo simple, lo que siempre atiende una persona, la revisión, la respuesta aprobada tal cual, el tope,
 * la hora sin respuesta) es la de la etapa D: NightAttendant, con el alcance «siempre» (NightAttendant::ALWAYS). Aquí vive lo
 * propio de la E:
 * - el interruptor general «La IA atiende a todos» (ajuste attention.always): nace APAGADO, con su tope por día y la auditoría
 *   (ia_atiende_todos_on, _off, _tope);
 * - tema por tema, «La IA lo atiende siempre» (attention_manual_items.always), con la auditoría (ia_atiende_todos_tema). Al
 *   prenderlo se guarda lo medido antes (baseline): cuántos pedidos se cayeron, cuántas quejas y cuántos pases a una persona
 *   hubo después de responder ese tema (lo que respondieron las vendedoras, etapa C, y la IA de noche, etapa D);
 * - el FRENO por tema (brakes, cada 10 minutos desde atencion:responder-sola): si un tema que atiende la IA empeora contra lo
 *   medido antes (más pedidos que se caen, más quejas o más pases a una persona), se apaga solo ese tema (también su «La IA puede
 *   contestar sola» de la etapa D: esos mensajes vuelven de verdad a las vendedoras, de día y de noche), queda en la auditoría
 *   (ia_atiende_todos_freno) y el dueño lo ve en «Tu día» («La IA dejó de atender un tema») hasta que lo marca. Nunca lo vuelve
 *   a prender solo;
 * - lo que ve el dueño en «IA en WhatsApp» › «Atiende a todos» (AttentionAlwaysController).
 *
 * Las reglas que no cambian (las de la D): la IA nunca empieza un contacto (solo responde lo que escribió el cliente, dentro de sus
 * 24 horas, en texto libre); si pregunta si es un robot, pasa a una vendedora sin contestar eso; nunca dólares ni la tasa, nunca
 * dice IA ni persona, nunca inventa promesas (sale la respuesta aprobada del tema tal cual); los datos personales van tapados;
 * la IA nunca confirma ni mueve un pedido (los que cierra el sistema son los del botón de la etapa B, de «Atención automática»,
 * sin comisión); si el cliente no vuelve a escribir, a la hora de trabajo pasa a su vendedora; la vendedora ve en el chat lo que
 * respondió sola («Respondida sola»).
 */
final class AlwaysAttendant
{
    public const SETTING = 'attention.always';

    /** Nace apagada. El tope del día: como mucho tantas consultas a la IA (en horario llegan muchos más mensajes que de noche). */
    public const DEFAULTS = ['enabled' => false, 'daily' => 300];
    public const DAILY_MIN = 10;
    public const DAILY_MAX = 5000;

    /** Su nombre en la llamada a la IA (AiHealth lo cuenta como «la IA que atiende a todos»). */
    public const FORMAT = 'respuesta_siempre';

    /** Lo que mira el marcador, y lo medido antes de prender un tema. */
    public const DAYS = 30;

    /** Una conversación larga no es lo simple: como mucho NightAttendant::MAX_PER_CLIENT respuestas solas a un cliente en estas horas. */
    public const LONG_HOURS = 24;

    // ── El freno por tema (los números de entrada los puso quien programó: esperan el «sí» del dueño) ──────────────────────

    /** Lo que mira el freno: las respuestas del tema de los últimos 7 días (desde que se prendió). */
    public const BRAKE_DAYS = 7;
    /**
     * Un pedido se compara cuando su respuesta tiene al menos 3 días: los que se cancelan lo hacen rápido y los que se entregan
     * tardan, así que en los primeros días casi todo lo cerrado son cancelaciones y el freno se apagaría sin razón.
     */
    public const SETTLE_DAYS = 3;
    /** Para quejas y pases a una persona: al menos tantas respuestas de la IA con el tema. */
    public const MIN_ANSWERS = 20;
    /** Para los pedidos que se caen: al menos tantos pedidos ya cerrados (entregados, cancelados o rechazados). */
    public const MIN_CLOSED = 15;
    /** Cuánto peor que antes para apagarlo (puntos del porcentaje). */
    public const LOST_POINTS = 10;
    public const COMPLAINT_POINTS = 5;
    public const HANDOFF_POINTS = 15;
    /** Y al menos tantas quejas (una o dos pueden pasar siempre). */
    public const COMPLAINT_MIN = 3;
    /** Lo medido antes de un tema vale con al menos tantas respuestas (o pedidos cerrados); si no, lo general; si no, el de entrada. */
    public const BASE_MIN = 10;
    /** Los de entrada, si todavía no hay nada medido (en %). */
    public const DEFAULT_COMPLAINT = 5;
    public const DEFAULT_HANDOFF = 40;
    /** Cada cuánto mira el freno. */
    public const BRAKE_EVERY_MINUTES = 10;
    /** «Tu día» muestra un freno desde ese día hasta que el dueño marca el recordatorio, como mucho tantos días. */
    public const BRAKE_NOTICE_DAYS = 7;
    /** El recordatorio de «Tu día» (calendar_marks.item_key). */
    public const BRAKE_REMINDER = 'rule:ai_topic_brake';

    /** Lo de noche que ya se cayó más que lo de las vendedoras: no se recomienda soltarlo (los mismos puntos del freno). */
    public const NIGHT_MIN_CLOSED = 10;

    /**
     * Una queja después de una respuesta (sin acentos ni mayúsculas): lo de las quejas que ya frena la etapa C (needsPerson) y
     * lo que dice un cliente al que le contestaron otra cosa («no te pregunté eso», «nadie me responde»).
     */
    private const COMPLAINT = '/\b(?:quej\w*|reclam\w*|molest\w*|estaf\w*|enojad\w*|arrech\w*|pesim[oa]s?|horrible|indignad\w*|denunci\w*|robo|robaron'
        . '|mal servicio|no sirve|no funciona|no entiendo|no entendi|no (?:te|le|les) pregunte|eso no (?:es|fue) lo que|no me (?:respond\w*|contest\w*)'
        . '|nadie (?:me )?(?:respond\w*|contest\w*)|que fastidio|ladron\w*|mentira\w*|mentiros\w*)\b/u';

    /** Los porqués del freno, para el dueño. */
    public const BRAKE_KINDS = ['lost' => 'Se cayeron más pedidos', 'complaints' => 'Más quejas', 'handoffs' => 'Más pases a una persona'];

    // ── El interruptor y el tope (los cambia el dueño en «IA en WhatsApp» › «Atiende a todos») ──────────────────────────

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

    public static function on(): bool
    {
        return self::settings()['enabled'] && SchemaCheck::hasColumn('attention_manual_items', 'always');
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
            self::audit($after['enabled'] ? 'ia_atiende_todos_on' : 'ia_atiende_todos_off', 'setting', null, ['on' => $before['enabled']], ['on' => $after['enabled']]);
            if (!$after['enabled']) {
                NightAttendant::dropQueued(NightAttendant::ALWAYS); // lo que esperaba no sale: queda para la vendedora, como antes
            }
        }
        if ($after['daily'] !== $before['daily']) {
            self::audit('ia_atiende_todos_tope', 'setting', null, ['daily' => $before['daily']], ['daily' => $after['daily']]);
        }

        return $after;
    }

    /**
     * «La IA lo atiende siempre» de un tema del manual. Las mismas condiciones que «La IA puede contestar sola» de la etapa D (un
     * tema aprobado o corregido, con respuesta para el cliente). Al prenderlo se guarda lo medido antes (para el freno). El dueño
     * decide: se puede prender aunque todavía no esté «Listo para soltar» (la pantalla se lo pregunta antes). Queda en la auditoría.
     *
     * @return string|null por qué no se puede (null: hecho)
     */
    public static function setTopic(AttentionManualItem $item, bool $on, ?int $by = null): ?string
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'always')) {
            return 'Falta actualizar la base de datos (la migración de la etapa E).';
        }
        if ($on && !in_array($item->status, [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED], true)) {
            return 'Primero aprueba (o corrige) el tema en «Manual de atención».';
        }
        if ($on && !in_array($item->kind, AttentionManualItem::AUTO_KINDS, true)) {
            return 'Solo los temas de «Lo que más preguntan» y «Lo que frena la compra» tienen una respuesta para el cliente.';
        }
        if ($on && ReplySuggester::answerOf($item) === '') {
            return 'El tema no tiene una respuesta aprobada.';
        }
        if ((bool) $item->always === $on) {
            return null;
        }
        $ready = $on ? self::readiness($item)['state'] : null;
        $item->forceFill(['always' => $on, 'always_by' => $by, 'always_at' => now()] + ($on ? ['always_baseline' => self::baseline($item)] : []))->save();
        self::audit('ia_atiende_todos_tema', 'attention_manual_item', (int) $item->id, ['on' => !$on], ['on' => $on] + ($on ? ['ready' => $ready === 'ready'] : []),
            mb_substr((string) $item->topic, 0, 200));

        return null;
    }

    /** Un tema que deja de estar aprobado en el manual pierde también «La IA lo atiende siempre» (lo llama NightAttendant::unapproved). */
    public static function unapproved(AttentionManualItem $item): void
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'always') || !$item->always) {
            return;
        }
        $item->forceFill(['always' => false, 'always_at' => now()])->save();
        self::audit('ia_atiende_todos_tema', 'attention_manual_item', (int) $item->id, ['on' => true], ['on' => false],
            'Dejó de estar aprobado en el manual: la IA ya no lo atiende siempre.');
    }

    /** ¿Hay algún tema que la IA atiende siempre? (sin ninguno, la E no anota nada: no tiene con qué contestar) */
    public static function anyTopic(): bool
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'always')) {
            return false;
        }

        return AttentionManualItem::where('always', true)->whereIn('status', [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED])
            ->whereIn('kind', AttentionManualItem::AUTO_KINDS)->exists();
    }

    /** Los temas que la IA atiende siempre, de este producto o para todos (los más vistos primero). */
    public static function topics(int $productId): Collection
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'always')) {
            return collect();
        }

        return AttentionManualItem::whereIn('status', [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED])
            ->whereIn('kind', AttentionManualItem::AUTO_KINDS)->where('always', true)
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

    // ── «Listo para soltar» ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Cómo está un tema para la etapa E (la guía del dueño; no la necesita para funcionar):
     * - on: la IA lo atiende siempre;
     * - braked: el freno lo apagó solo (y el dueño no lo volvió a prender);
     * - worse: de noche (etapa D) la IA lo contestó y esos pedidos se cayeron más que los de las vendedoras: no se recomienda;
     * - ready: «Listo para soltar»: las vendedoras usan su sugerencia tal cual (la meta de la etapa C) y de noche no se cayó más;
     * - measuring: todavía no llega a la meta de la etapa C.
     *
     * @param  array|null  $c  lo de la etapa C para este tema (used, edited, ignored); null: se mide aquí
     * @param  array|null  $general  con qué se compara lo de noche (referenceLost); null: se mide aquí
     * @return array{state: string, suggestions: array, night: array}
     */
    public static function readiness(AttentionManualItem $item, ?array $c = null, ?array $general = null): array
    {
        $c ??= (SchemaCheck::hasTable('attention_suggestions') ? AttentionSuggestionController::measure()['by_topic'][$item->id] ?? null : null)
            ?? ['used' => 0, 'edited' => 0, 'ignored' => 0];
        $c = ['used' => (int) ($c['used'] ?? 0), 'edited' => (int) ($c['edited'] ?? 0), 'ignored' => (int) ($c['ignored'] ?? 0)];
        $night = self::nightOf((int) $item->id);
        $general ??= self::referenceLost();
        $worse = $night['closed'] >= self::NIGHT_MIN_CLOSED && $general['rate'] !== null && self::rate($night['lost'], $night['closed']) >= $general['rate'] + self::LOST_POINTS;
        $readyC = AttentionSuggestionController::ready($c);
        $state = match (true) {
            (bool) $item->always => 'on',
            $item->always_brake_at !== null && ($item->always_at === null || $item->always_brake_at->gte($item->always_at)) => 'braked',
            $worse => 'worse',
            $readyC => 'ready',
            default => 'measuring',
        };

        return ['state' => $state, 'suggestions' => $c + ['ready' => $readyC], 'night' => $night + ['worse' => $worse]];
    }

    /**
     * Lo que contestó sola de noche (etapa D) con este tema en los últimos DAYS días, y qué pasó con esos pedidos (los que ya
     * tienen SETTLE_DAYS días: los de antes todavía van en camino).
     *
     * @return array{sent: int, orders: int, closed: int, delivered: int, lost: int}
     */
    public static function nightOf(int $itemId): array
    {
        $out = ['sent' => 0, 'orders' => 0, 'closed' => 0, 'delivered' => 0, 'lost' => 0];
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return $out;
        }
        $rows = NightAttendant::ofScope(AttentionAutoReply::where('status', AttentionAutoReply::SENT)->where('sent_at', '>=', now()->subDays(self::DAYS)), NightAttendant::NIGHT)
            ->get(['id', 'order_id', 'item_ids', 'sent_at'])->filter(fn ($r) => self::cites($r->item_ids, $itemId));
        $settled = $rows->filter(fn ($r) => $r->sent_at && $r->sent_at->lte(now()->subDays(self::SETTLE_DAYS)));
        $after = NightAttendant::outcomes($settled->pluck('order_id')->filter()->unique()->values()->all());

        return ['sent' => $rows->count(), 'orders' => $after['orders'], 'closed' => $after['delivered'] + $after['lost'], 'delivered' => $after['delivered'], 'lost' => $after['lost']];
    }

    /**
     * «Lo de las vendedoras»: con qué se comparan los pedidos de un tema que solo tiene poco medido (y lo que la IA contestó de
     * noche): los pedidos de lo que respondieron las vendedoras con la sugerencia en los últimos DAYS días, de cualquier tema,
     * pero solo los que eran simples cuando se pidió la sugerencia (attention_suggestions.simple: todavía no los trabajaba nadie,
     * como los que contesta la IA; uno que ya iba en ruta casi siempre se entrega y haría ver peor a la IA); si no hay BASE_MIN
     * cerrados, todos los pedidos que tuvieron vendedora (generalLost).
     *
     * @return array{closed: int, lost: int, rate: ?float, source: string}
     */
    public static function referenceLost(): array
    {
        $all = self::lostOf(self::beforeAnswers(null, false));
        if ($all['closed'] >= self::BASE_MIN) {
            return $all + ['rate' => self::rate($all['lost'], $all['closed']), 'source' => 'answers'];
        }
        $g = self::generalLost();

        return $g + ['source' => $g['rate'] !== null ? 'sellers' : 'none'];
    }

    /**
     * Los pedidos de las vendedoras: de los que se hicieron en los últimos DAYS días (y tienen al menos SETTLE_DAYS) y tuvieron
     * vendedora, cuántos ya cerraron y cuántos se cancelaron o rechazaron. Es «lo de antes» cuando no hay nada más medido.
     *
     * @return array{closed: int, lost: int, rate: ?float}
     */
    public static function generalLost(): array
    {
        $byStatus = Order::query()->where('orders.created_at', '>=', now()->subDays(self::DAYS + self::SETTLE_DAYS))->where('orders.created_at', '<=', now()->subDays(self::SETTLE_DAYS))
            ->whereNotNull('orders.agent_id')
            ->join('statuses', 'statuses.id', '=', 'orders.status_id')
            ->whereIn('statuses.description', [OrderStatus::ENTREGADO, OrderStatus::CANCELADO, OrderStatus::RECHAZADO])
            ->selectRaw('statuses.description AS s, COUNT(*) AS n')->groupBy('statuses.description')->pluck('n', 's');
        $lost = (int) ($byStatus[OrderStatus::CANCELADO] ?? 0) + (int) ($byStatus[OrderStatus::RECHAZADO] ?? 0);
        $closed = $lost + (int) ($byStatus[OrderStatus::ENTREGADO] ?? 0);

        return ['closed' => $closed, 'lost' => $lost, 'rate' => $closed >= self::BASE_MIN ? self::rate($lost, $closed) : null];
    }

    // ── Lo medido antes y el freno ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * Lo medido ANTES de prender un tema (se guarda en always_baseline y no cambia hasta que se vuelva a prender): después de
     * responder ese tema (lo que respondieron las vendedoras con su sugerencia en la etapa C, y la IA de noche en la etapa D, en
     * los últimos DAYS días):
     * - lost: de esos pedidos ya cerrados, cuántos se cancelaron o rechazaron (con pocos, referenceLost: los de todas las
     *   respuestas o, si tampoco, los de las vendedoras);
     * - complaints: en cuántas respuestas el cliente se quejó después, en 24 horas;
     * - handoffs: en cuántas el cliente pidió después algo que siempre atiende una persona (un robot, una llamada, un pago, un
     *   cambio…: ReplySuggester::asksForPerson), en 24 horas.
     * Con menos de BASE_MIN, lo de todos los temas; si tampoco alcanza, el número de entrada (DEFAULT_*). Cada uno dice de dónde salió.
     */
    public static function baseline(AttentionManualItem $item): array
    {
        $topic = self::measure(self::beforeAnswers((int) $item->id));
        $all = null;
        $general = fn () => $all ??= self::measure(self::beforeAnswers(null));

        $lost = $topic['closed'] >= self::BASE_MIN
            ? ['closed' => $topic['closed'], 'lost' => $topic['lost'], 'rate' => self::rate($topic['lost'], $topic['closed']), 'source' => 'topic']
            : self::referenceLost();
        $pick = function (string $key, int $default) use ($topic, $general) {
            if ($topic['answers'] >= self::BASE_MIN) {
                return ['answers' => $topic['answers'], 'n' => $topic[$key], 'rate' => self::rate($topic[$key], $topic['answers']), 'source' => 'topic'];
            }
            $g = $general();
            if ($g['answers'] >= self::BASE_MIN) {
                return ['answers' => $g['answers'], 'n' => $g[$key], 'rate' => self::rate($g[$key], $g['answers']), 'source' => 'general'];
            }

            return ['answers' => 0, 'n' => 0, 'rate' => (float) $default, 'source' => 'default'];
        };

        return ['at' => now()->toIso8601String(), 'lost' => $lost, 'complaints' => $pick('complaints', self::DEFAULT_COMPLAINT),
            'handoffs' => $pick('handoffs', self::DEFAULT_HANDOFF)];
    }

    /**
     * Lo de AHORA de un tema que la IA atiende siempre: todas las respuestas que salieron solas con ese tema desde que se prendió,
     * de los últimos BRAKE_DAYS días: las de la E y también las de la D de noche (con «Atiende sola» encendida, lo de noche es de
     * la D aunque conteste con un tema de la E; el freno lo apaga en las dos, así que mira las dos). Para los pedidos que se caen,
     * las que tienen al menos SETTLE_DAYS días.
     *
     * @return array{answers: int, complaints: int, handoffs: int, complaint_clients: int, handoff_clients: int, closed: int, lost: int}
     */
    public static function current(AttentionManualItem $item): array
    {
        $empty = ['answers' => 0, 'complaints' => 0, 'handoffs' => 0, 'complaint_clients' => 0, 'handoff_clients' => 0, 'closed' => 0, 'lost' => 0];
        if (!$item->always_at || !SchemaCheck::hasColumn('attention_auto_replies', 'scope')) {
            return $empty;
        }
        $from = Carbon::parse($item->always_at)->max(now()->subDays(self::BRAKE_DAYS + self::SETTLE_DAYS));
        $rows = AttentionAutoReply::where('status', AttentionAutoReply::SENT)->where('sent_at', '>=', $from)
            ->get(['id', 'client_id', 'order_id', 'item_ids', 'reply_message_id', 'sent_at'])->filter(fn ($r) => self::cites($r->item_ids, (int) $item->id));
        $recentFrom = Carbon::parse($item->always_at)->max(now()->subDays(self::BRAKE_DAYS));
        $answers = fn (Collection $rs) => $rs->map(fn ($r) => ['client_id' => (int) $r->client_id, 'order_id' => $r->order_id ? (int) $r->order_id : null,
            'reply_id' => (int) $r->reply_message_id, 'at' => $r->sent_at])->values();
        $recent = self::measure($answers($rows->filter(fn ($r) => $r->sent_at->gte($recentFrom))));
        $settled = self::measure($answers($rows->filter(fn ($r) => $r->sent_at->lte(now()->subDays(self::SETTLE_DAYS)))));

        return ['answers' => $recent['answers'], 'complaints' => $recent['complaints'], 'handoffs' => $recent['handoffs'],
            'complaint_clients' => $recent['complaint_clients'], 'handoff_clients' => $recent['handoff_clients'], 'closed' => $settled['closed'], 'lost' => $settled['lost']];
    }

    /**
     * ¿Empeoró? Devuelve el porqué del freno (null: sigue). Lo primero que pasa su raya:
     * - lost: al menos MIN_CLOSED pedidos cerrados y LOST_POINTS puntos más de caídos que antes;
     * - complaints: al menos MIN_ANSWERS respuestas, quejas de COMPLAINT_MIN clientes distintos (uno enojado no apaga un tema) y
     *   COMPLAINT_POINTS puntos más que antes;
     * - handoffs: al menos MIN_ANSWERS respuestas y HANDOFF_POINTS puntos más de pases a una persona que antes.
     * Cada mensaje del cliente cuenta una sola vez (measure): una queja después de 3 respuestas es una queja, no tres.
     */
    public static function verdict(array $base, array $now): ?array
    {
        $lostBase = $base['lost']['rate'] ?? null;
        if ($lostBase !== null && $now['closed'] >= self::MIN_CLOSED && self::rate($now['lost'], $now['closed']) >= $lostBase + self::LOST_POINTS) {
            return ['kind' => 'lost', 'before' => $lostBase, 'after' => self::rate($now['lost'], $now['closed']), 'n' => $now['lost'], 'of' => $now['closed'],
                'source' => $base['lost']['source'] ?? 'topic'];
        }
        $complaintBase = (float) ($base['complaints']['rate'] ?? self::DEFAULT_COMPLAINT);
        $complainers = (int) ($now['complaint_clients'] ?? $now['complaints']);
        if ($now['answers'] >= self::MIN_ANSWERS && $complainers >= self::COMPLAINT_MIN
            && self::rate($now['complaints'], $now['answers']) >= $complaintBase + self::COMPLAINT_POINTS) {
            return ['kind' => 'complaints', 'before' => $complaintBase, 'after' => self::rate($now['complaints'], $now['answers']), 'n' => $now['complaints'],
                'clients' => $complainers, 'of' => $now['answers'], 'source' => $base['complaints']['source'] ?? 'default'];
        }
        $handoffBase = (float) ($base['handoffs']['rate'] ?? self::DEFAULT_HANDOFF);
        if ($now['answers'] >= self::MIN_ANSWERS && self::rate($now['handoffs'], $now['answers']) >= $handoffBase + self::HANDOFF_POINTS) {
            return ['kind' => 'handoffs', 'before' => $handoffBase, 'after' => self::rate($now['handoffs'], $now['answers']), 'n' => $now['handoffs'],
                'clients' => (int) ($now['handoff_clients'] ?? $now['handoffs']), 'of' => $now['answers'], 'source' => $base['handoffs']['source'] ?? 'default'];
        }

        return null;
    }

    /**
     * El porqué del freno en palabras, para el dueño (en «Tu día» y en la pantalla). Dice «N clientes» solo cuando son N clientes
     * distintos; si un mismo cliente se quejó después de dos respuestas, lo dice así.
     */
    public static function brakeText(array $v): string
    {
        $pct = fn (float $x) => number_format($x, 0, ',', '.') . ' %';
        $where = match ($v['source'] ?? '') {
            'topic' => 'con este tema',
            'sellers' => 'de todos los pedidos de las vendedoras',
            'general' => 'con todos los temas',
            'answers' => 'de lo que respondieron las vendedoras, con todos los temas',
            default => 'el número de entrada, sin nada medido',
        };
        $n = (int) $v['n'];
        $clients = (int) ($v['clients'] ?? $n);
        $people = fn (int $c) => $c === 1 ? '1 cliente' : "{$c} clientes";

        return match ($v['kind']) {
            'lost' => "Se cayeron más pedidos: de los {$v['of']} pedidos ya cerrados que atendió la IA con este tema, se cancelaron o rechazaron {$n} ({$pct($v['after'])}); "
                . "antes, {$pct($v['before'])} ({$where}).",
            'complaints' => "Más quejas: después de {$v['of']} respuestas de la IA con este tema, "
                . ($clients === $n ? "{$people($n)} se quejaron" : "hubo una queja en {$n} de ellas, de {$people($clients)}")
                . " ({$pct($v['after'])}); antes, {$pct($v['before'])} ({$where}).",
            default => "Más pases a una persona: después de {$v['of']} respuestas de la IA con este tema, "
                . ($clients === $n ? "{$people($n)} pidieron algo que atiende una persona" : "en {$n} de ellas el cliente pidió algo que atiende una persona ({$people($clients)})")
                . " (una llamada, un pago, un cambio, un robot…: {$pct($v['after'])}); antes, {$pct($v['before'])} ({$where}).",
        };
    }

    /**
     * El freno: cada BRAKE_EVERY_MINUTES (lo llama NightAttendant::run), cada tema que la IA atiende siempre se compara con lo
     * medido antes de prenderlo. Si empeoró, se apaga SOLO ese tema (always = false, con su porqué), queda en la auditoría y sale
     * en «Tu día» («La IA dejó de atender un tema»). Si además estaba marcado «La IA puede contestar sola» (etapa D), también se
     * desmarca, con su línea en la auditoría: así esos mensajes vuelven de verdad a las vendedoras, también de noche (el dueño,
     * con la opción recomendada; espera su «sí»). Nunca lo vuelve a prender: eso lo decide el dueño.
     *
     * @param  bool  $force  sin esperar los 10 minutos (las pruebas)
     * @return list<int> los temas que se apagaron
     */
    public static function brakes(bool $force = false): array
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'always') || !SchemaCheck::hasColumn('attention_auto_replies', 'scope') || !self::on()) {
            return []; // apagada, la IA no atiende ningún tema: no hay nada que frenar
        }
        if (!$force && !Cache::add('attention-always-brakes', true, self::BRAKE_EVERY_MINUTES * 60)) {
            return [];
        }
        $braked = [];
        foreach (AttentionManualItem::where('always', true)->orderBy('id')->get() as $item) {
            try {
                $base = is_array($item->always_baseline) && isset($item->always_baseline['lost']) ? $item->always_baseline : null;
                if ($base === null) {
                    $base = self::baseline($item);
                    $item->forceFill(['always_baseline' => $base])->save();
                }
                $v = self::verdict($base, self::current($item));
                if ($v === null) {
                    continue;
                }
                $night = SchemaCheck::hasColumn('attention_manual_items', 'auto_reply') && (bool) $item->auto_reply;
                $text = self::brakeText($v) . ($night ? ' También dejó de contestarlo sola de noche («Atiende sola»).' : '');
                $item->forceFill(['always' => false, 'always_brake_at' => now(), 'always_brake' => $v + ['text' => $text, 'night' => $night]]
                    + ($night ? ['auto_reply' => false, 'auto_reply_at' => now()] : []))->save();
                self::audit('ia_atiende_todos_freno', 'attention_manual_item', (int) $item->id, ['on' => true], ['on' => false, 'kind' => $v['kind']],
                    mb_substr("«{$item->topic}»: {$text}", 0, 1000));
                if ($night) {
                    self::audit('ia_atiende_sola_tema', 'attention_manual_item', (int) $item->id, ['on' => true], ['on' => false],
                        'El freno de «Atiende a todos» lo apagó: tampoco lo contesta sola de noche.');
                }
                $braked[] = (int) $item->id;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $braked;
    }

    /**
     * Para «Tu día»: los temas que el freno apagó y el dueño todavía no vio, con su porqué. El freno corre a toda hora (la E también
     * contesta de noche): uno de las 22:00 no puede quedar solo hasta las 23:59. Sale el de hoy, y el de un día anterior (de los
     * últimos BRAKE_NOTICE_DAYS) mientras el dueño no haya marcado el recordatorio («Hecho» o «Descartar») después de ese freno.
     * No sale si el dueño ya lo volvió a soltar.
     *
     * @return list<array{id: int, topic: string, product: ?string, text: string, at: string}>
     */
    public static function brakesForDay(CarbonImmutable|Carbon|null $now = null): array
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'always_brake_at')) {
            return [];
        }
        $now ??= now();
        $start = $now->copy()->startOfDay();
        $items = AttentionManualItem::where('always_brake_at', '>=', $start->copy()->subDays(self::BRAKE_NOTICE_DAYS))->where('always_brake_at', '<=', $now)
            ->orderBy('always_brake_at')->get()
            ->reject(fn (AttentionManualItem $i) => $i->always && $i->always_at && $i->always_at->gt($i->always_brake_at)); // lo volvió a soltar
        $older = $items->filter(fn (AttentionManualItem $i) => $i->always_brake_at->lt($start));
        if ($older->isNotEmpty()) {
            $marks = SchemaCheck::hasTable('calendar_marks')
                ? CalendarMark::where('item_key', self::BRAKE_REMINDER)->whereIn('status', ['done', 'dismissed'])
                    ->where('updated_at', '>=', $older->min('always_brake_at'))->pluck('updated_at')
                : collect();
            $items = $items->reject(fn (AttentionManualItem $i) => $i->always_brake_at->lt($start)
                && $marks->contains(fn ($at) => Carbon::parse($at)->gte($i->always_brake_at)));
        }
        $names = self::productNames($items->pluck('product_id')->filter()->unique()->all());

        return $items->map(fn (AttentionManualItem $i) => ['id' => (int) $i->id, 'topic' => (string) $i->topic,
            'product' => $i->product_id ? ($names[$i->product_id] ?? null) : null, 'text' => (string) ($i->always_brake['text'] ?? ''),
            'at' => $i->always_brake_at->format('Y-m-d H:i')])->values()->all();
    }

    /**
     * Las respuestas a un tema ANTES de la etapa E (en los últimos DAYS días): las de las vendedoras con la sugerencia del tema
     * (etapa C: la usaron, la cambiaron o la ignoraron y contestaron otra cosa: igual contestó una persona) y las de la IA de noche
     * (etapa D; sin $night, solo las de las vendedoras). $itemId null: de todos los temas (y las sugerencias sin tema).
     * De las vendedoras, solo las de pedidos que eran simples cuando se pidió la sugerencia (la C sugiere en cualquier estado,
     * pero la IA solo contesta lo simple: así se compara parejo). Las de antes de anotarlo (simple vacío) no cuentan.
     *
     * @return Collection<int, array{client_id: int, order_id: ?int, reply_id: int, at: \Carbon\CarbonInterface}>
     */
    private static function beforeAnswers(?int $itemId, bool $night = true): Collection
    {
        $since = now()->subDays(self::DAYS);
        $out = collect();
        if (SchemaCheck::hasTable('attention_suggestions')) {
            $rows = AttentionSuggestion::where('created_at', '>=', $since)->where('status', AttentionSuggestion::READY)
                ->whereIn('outcome', [AttentionSuggestion::USED, AttentionSuggestion::EDITED, AttentionSuggestion::IGNORED])->whereNotNull('reply_message_id')
                ->when(SchemaCheck::hasColumn('attention_suggestions', 'simple'), fn ($q) => $q->where('simple', true))
                ->get(['id', 'client_id', 'order_id', 'item_ids', 'reply_message_id', 'outcome_at', 'created_at']);
            foreach ($rows as $r) {
                if ($itemId === null || self::cites($r->item_ids, $itemId)) {
                    $out->push(['client_id' => (int) $r->client_id, 'order_id' => $r->order_id ? (int) $r->order_id : null, 'reply_id' => (int) $r->reply_message_id,
                        'at' => $r->outcome_at ?? $r->created_at]);
                }
            }
        }
        if ($night && SchemaCheck::hasTable('attention_auto_replies')) {
            $rows = NightAttendant::ofScope(AttentionAutoReply::where('status', AttentionAutoReply::SENT)->where('sent_at', '>=', $since), NightAttendant::NIGHT)
                ->whereNotNull('reply_message_id')->get(['id', 'client_id', 'order_id', 'item_ids', 'reply_message_id', 'sent_at']);
            foreach ($rows as $r) {
                if ($itemId === null || self::cites($r->item_ids, $itemId)) {
                    $out->push(['client_id' => (int) $r->client_id, 'order_id' => $r->order_id ? (int) $r->order_id : null, 'reply_id' => (int) $r->reply_message_id,
                        'at' => $r->sent_at]);
                }
            }
        }

        return $out->filter(fn ($a) => $a['at'] !== null)->values();
    }

    /**
     * Lo que pasó después de unas respuestas: cuántas tuvieron una queja o un pedido de una persona del cliente en las 24 horas
     * siguientes (mirando lo que escribió después de la respuesta), y de cuántos clientes distintos; y de sus pedidos con la
     * respuesta de al menos SETTLE_DAYS días, cuántos cerraron y cuántos se cayeron (cada pedido cuenta una vez). Cada mensaje del
     * cliente cuenta una sola vez: para la última respuesta antes de él (si la IA le contestó 3 veces y al final se quejó una vez,
     * es una queja, no tres).
     *
     * @param  Collection<int, array{client_id: int, order_id: ?int, reply_id: int, at: \Carbon\CarbonInterface}>  $answers
     * @return array{answers: int, complaints: int, handoffs: int, complaint_clients: int, handoff_clients: int, closed: int, lost: int}
     */
    private static function measure(Collection $answers): array
    {
        $out = ['answers' => $answers->count(), 'complaints' => 0, 'handoffs' => 0, 'complaint_clients' => 0, 'handoff_clients' => 0];
        if ($answers->isEmpty()) {
            return $out + ['closed' => 0, 'lost' => 0];
        }
        $after = WhatsappMessage::whereIn('client_id', $answers->pluck('client_id')->unique()->values()->all())->where('is_from_client', true)
            ->where('id', '>', (int) $answers->min('reply_id'))->where('created_at', '>=', Carbon::parse($answers->min('at')))
            ->where('created_at', '<=', Carbon::parse($answers->max('at'))->addHours(ReplySuggester::WINDOW_HOURS))
            ->whereNotNull('body')->orderBy('id')->get(['id', 'client_id', 'body', 'created_at'])->groupBy('client_id');
        $complainers = $handoffers = [];
        foreach ($answers->groupBy('client_id') as $clientId => $mine) {
            $mine = $mine->sortBy('reply_id')->values();
            foreach ($mine as $k => $a) {
                $until = Carbon::parse($a['at'])->addHours(ReplySuggester::WINDOW_HOURS);
                $next = $mine->get($k + 1); // lo que escribió después de la siguiente respuesta ya es de ella
                $complaint = $handoff = false;
                foreach ($after->get($clientId, collect()) as $m) {
                    if ((int) $m->id <= $a['reply_id'] || ($next !== null && (int) $m->id > $next['reply_id']) || ($m->created_at && $m->created_at->gt($until))) {
                        continue;
                    }
                    $text = TheftAlarms::fold((string) $m->body);
                    $complaint = $complaint || preg_match(self::COMPLAINT, $text) === 1;
                    $handoff = $handoff || ReplySuggester::asksForPerson((string) $m->body);
                }
                if ($complaint) {
                    $out['complaints']++;
                    $complainers[$clientId] = true;
                }
                if ($handoff) {
                    $out['handoffs']++;
                    $handoffers[$clientId] = true;
                }
            }
        }
        $out['complaint_clients'] = count($complainers);
        $out['handoff_clients'] = count($handoffers);

        return $out + self::lostOf($answers);
    }

    /**
     * De los pedidos de unas respuestas que ya tienen SETTLE_DAYS días, cuántos cerraron y cuántos se cayeron (cada pedido una vez).
     *
     * @return array{closed: int, lost: int}
     */
    private static function lostOf(Collection $answers): array
    {
        $settled = $answers->filter(fn ($a) => Carbon::parse($a['at'])->lte(now()->subDays(self::SETTLE_DAYS)))->pluck('order_id')->filter()->unique()->values()->all();
        $o = NightAttendant::outcomes($settled);

        return ['closed' => $o['delivered'] + $o['lost'], 'lost' => $o['lost']];
    }

    /** ¿La fila cita ese tema? (item_ids, una lista de números) */
    private static function cites(mixed $ids, int $itemId): bool
    {
        return in_array($itemId, array_map('intval', (array) $ids), true);
    }

    /** El porcentaje, con un decimal (0 sin nada). */
    public static function rate(int $n, int $of): float
    {
        return $of > 0 ? round($n * 100 / $of, 1) : 0.0;
    }

    /** @return array<int, string> */
    public static function productNames(array $ids): array
    {
        $ids = array_values(array_filter($ids));

        return $ids === [] ? [] : Product::whereIn('id', $ids)->get()->mapWithKeys(fn (Product $p) => [$p->id => StoreChatFacts::name($p)])->all();
    }
}

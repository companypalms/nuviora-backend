<?php

namespace App\Http\Controllers;

use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\InventoryAuditLog;
use App\Services\Attention\AlwaysAttendant;
use App\Services\Attention\NightAttendant;
use App\Services\Attention\ReplySuggester;
use App\Services\Clients\DeliveryQuestion;
use App\Services\WhatsApp\WebhookSignature;
use App\Support\SchemaCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «IA en WhatsApp» › «Atiende a todos» (la etapa E de la IA en WhatsApp: la IA atiende a todos, también en horario, pero solo los
 * temas que el dueño suelta). Solo el Admin (las rutas van con role:Admin). Responde «¿Qué temas atiende ya la IA, cuáles están
 * listos para soltar, y cómo le va?»:
 * - GET: el interruptor general (nace apagado) con quién lo cambió y cuándo, lo que falta para que conteste (la clave de la firma
 *   de Meta, la IA, algún tema), el tope y lo gastado hoy; el marcador de los últimos 30 días (atendidas por la IA, pasaron a una
 *   vendedora y qué pasó con esos pedidos); cada tema con su estado («La atiende siempre», «Listo para soltar», «Midiendo», «De
 *   noche se cayó más», «Se frenó solo»), la guía de las etapas C y D, lo medido antes y lo de ahora (el freno); los frenos de los
 *   últimos días; y lo último que pasó (sin datos del cliente).
 * - PUT settings: prender o apagar y cambiar el tope. PUT topics/{item}: «La IA lo atiende siempre». Todo queda en la auditoría.
 */
class AttentionAlwaysController extends Controller
{
    /** Los frenos que se muestran (de los últimos DAYS días). */
    public const BRAKES = 10;

    public function index(): JsonResponse
    {
        return response()->json($this->board());
    }

    public function update(Request $request): JsonResponse
    {
        $range = 'El tope va de ' . AlwaysAttendant::DAILY_MIN . ' a ' . number_format(AlwaysAttendant::DAILY_MAX, 0, ',', '.') . ' respuestas por día.';
        $data = $request->validate([
            'enabled' => 'sometimes|boolean',
            'daily' => 'sometimes|integer|min:' . AlwaysAttendant::DAILY_MIN . '|max:' . AlwaysAttendant::DAILY_MAX,
        ], ['daily.min' => $range, 'daily.max' => $range]);
        AlwaysAttendant::save($data);

        return response()->json($this->board());
    }

    public function topic(Request $request, AttentionManualItem $item): JsonResponse
    {
        $data = $request->validate(['on' => 'required|boolean']);
        $why = AlwaysAttendant::setTopic($item, (bool) $data['on'], $request->user()?->id);
        if ($why !== null) {
            return response()->json(['message' => $why, 'errors' => ['on' => [$why]]], 422);
        }

        return response()->json($this->board());
    }

    /** Todo lo de la pantalla. */
    private function board(): array
    {
        $settings = AlwaysAttendant::settings();
        $topics = $this->topics();

        return [
            'mode' => NightAttendant::mode(),
            'settings' => $settings,
            'daily_range' => [AlwaysAttendant::DAILY_MIN, AlwaysAttendant::DAILY_MAX],
            'switched' => $this->switched(),
            'secret' => WebhookSignature::hasSecret(),
            'migrated' => SchemaCheck::hasColumn('attention_manual_items', 'always') && SchemaCheck::hasColumn('attention_auto_replies', 'scope'),
            'hours' => ['from' => DeliveryQuestion::TEAM_FROM, 'to' => DeliveryQuestion::TEAM_TO, 'off_now' => NightAttendant::offHours()],
            'night_on' => NightAttendant::settings()['enabled'],
            'marked' => collect($topics)->where('on', true)->count(),
            'ready' => collect($topics)->where('state', 'ready')->count(),
            'today' => AttentionAloneController::today(NightAttendant::ALWAYS) + ['daily' => $settings['daily']],
            'days' => AlwaysAttendant::DAYS,
            'goal' => ['uses' => AttentionSuggestionController::READY_USES, 'rate' => AttentionSuggestionController::READY_RATE],
            'brake_rules' => [
                'days' => AlwaysAttendant::BRAKE_DAYS, 'settle_days' => AlwaysAttendant::SETTLE_DAYS, 'min_answers' => AlwaysAttendant::MIN_ANSWERS,
                'min_closed' => AlwaysAttendant::MIN_CLOSED, 'lost_points' => AlwaysAttendant::LOST_POINTS, 'complaint_points' => AlwaysAttendant::COMPLAINT_POINTS,
                'complaint_min' => AlwaysAttendant::COMPLAINT_MIN, 'handoff_points' => AlwaysAttendant::HANDOFF_POINTS,
            ],
            'score' => NightAttendant::score(NightAttendant::ALWAYS),
            'topics' => $topics,
            'brakes' => $this->brakes(),
            'recent' => AttentionAloneController::recent(NightAttendant::ALWAYS),
        ];
    }

    /**
     * Los temas aprobados (o corregidos) con una respuesta para el cliente, en un orden fijo (al prender uno no salta de lugar),
     * cada uno con su estado y su guía: cuánto usaron las vendedoras su sugerencia tal cual (etapa C), lo que contestó sola de
     * noche (etapa D) y, si la IA lo atiende siempre, lo medido antes y lo de ahora (lo que mira el freno).
     */
    private function topics(): array
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'always')) {
            return [];
        }
        $items = AttentionManualItem::whereIn('status', [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED])
            ->whereIn('kind', AttentionManualItem::AUTO_KINDS)->orderByDesc('seen')->orderBy('id')->get()
            ->filter(fn (AttentionManualItem $i) => ReplySuggester::answerOf($i) !== '')->values();
        $byTopic = SchemaCheck::hasTable('attention_suggestions') ? AttentionSuggestionController::measure()['by_topic'] : [];
        $general = AlwaysAttendant::referenceLost();
        $sent = [];
        if (SchemaCheck::hasTable('attention_auto_replies')) {
            $rows = AttentionAutoReply::where('status', AttentionAutoReply::SENT)->where('created_at', '>=', now()->subDays(AlwaysAttendant::DAYS));
            foreach (NightAttendant::ofScope($rows, NightAttendant::ALWAYS)->pluck('item_ids') as $ids) {
                foreach (array_unique(array_map('intval', (array) $ids)) as $id) {
                    $sent[$id] = ($sent[$id] ?? 0) + 1;
                }
            }
        }
        $names = AlwaysAttendant::productNames($items->pluck('product_id')->filter()->unique()->all());

        return $items->map(function (AttentionManualItem $i) use ($byTopic, $general, $sent, $names) {
            $r = AlwaysAttendant::readiness($i, $byTopic[$i->id] ?? null, $general);
            $base = is_array($i->always_baseline) ? $i->always_baseline : null;

            return [
                'id' => (int) $i->id,
                'kind' => (string) $i->kind,
                'topic' => (string) $i->topic,
                'product' => $i->product_id ? ($names[$i->product_id] ?? null) : null,
                'answer' => ReplySuggester::answerOf($i),
                'on' => (bool) $i->always,
                'on_at' => $i->always_at?->toIso8601String(),
                'night' => (bool) $i->auto_reply,
                'state' => $r['state'],
                'suggestions' => $r['suggestions'],
                'night_measure' => $r['night'],
                'sent' => (int) ($sent[$i->id] ?? 0),
                'baseline' => $i->always && $base ? [
                    'lost' => $base['lost']['rate'] ?? null, 'lost_source' => $base['lost']['source'] ?? null,
                    'complaints' => $base['complaints']['rate'] ?? null, 'complaints_source' => $base['complaints']['source'] ?? null,
                    'handoffs' => $base['handoffs']['rate'] ?? null, 'handoffs_source' => $base['handoffs']['source'] ?? null,
                ] : null,
                'now' => $i->always ? AlwaysAttendant::current($i) : null,
                'brake' => $i->always_brake_at ? ['at' => $i->always_brake_at->toIso8601String(), 'kind' => $i->always_brake['kind'] ?? null,
                    'label' => AlwaysAttendant::BRAKE_KINDS[$i->always_brake['kind'] ?? ''] ?? null, 'text' => $i->always_brake['text'] ?? null] : null,
            ];
        })->values()->all();
    }

    /** Los frenos de los últimos DAYS días (de la auditoría: cada vez que el freno apagó un tema), los más nuevos primero. */
    private function brakes(): array
    {
        try {
            return InventoryAuditLog::where('action', 'ia_atiende_todos_freno')->where('created_at', '>=', now()->subDays(AlwaysAttendant::DAYS))
                ->orderByDesc('id')->limit(self::BRAKES)->get(['id', 'entity_id', 'reason', 'after', 'created_at'])
                ->map(fn ($l) => ['id' => (int) $l->id, 'item_id' => (int) $l->entity_id, 'at' => $l->created_at?->toIso8601String(), 'text' => (string) $l->reason])
                ->values()->all();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** El último cambio del interruptor (de la auditoría): prendido o apagado, cuándo y quién. */
    private function switched(): ?array
    {
        try {
            $log = InventoryAuditLog::with('user:id,names')->whereIn('action', ['ia_atiende_todos_on', 'ia_atiende_todos_off'])->orderByDesc('id')->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $log ? ['on' => $log->action === 'ia_atiende_todos_on', 'at' => $log->created_at?->toIso8601String(), 'by' => $log->user?->names] : null;
    }
}

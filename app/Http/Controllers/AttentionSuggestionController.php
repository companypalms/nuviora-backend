<?php

namespace App\Http\Controllers;

use App\Models\AttentionManualItem;
use App\Models\AttentionSuggestion;
use App\Models\InventoryAuditLog;
use App\Models\Product;
use App\Services\Attention\ReplySuggester;
use App\Services\StoreChat\StoreChatCost;
use App\Services\StoreChat\StoreChatFacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «IA en WhatsApp» › «Sugerencias» (la etapa C de la IA en WhatsApp). Solo el Admin (las rutas van con role:Admin). Responde
 * «¿Mis vendedoras usan lo que sugiere la IA?»:
 * - GET: el interruptor (nace apagado) con quién lo cambió y cuándo, el tope del día y lo gastado hoy, el marcador de los
 *   últimos 30 días (tal cual, cambiadas, ignoradas), lo mismo por tema del manual con su meta («Listo para soltar») y lo
 *   último que frenó la revisión.
 * - PUT: prender o apagar y cambiar el tope. Cada cambio queda en la auditoría (ReplySuggester::save).
 */
class AttentionSuggestionController extends Controller
{
    /** El marcador mira los últimos 30 días. */
    public const DAYS = 30;

    /**
     * La meta de cada tema del manual (la ficha: «La usaron tal cual 41 de 50» hasta «Listo para soltar»): al menos tantas
     * sugerencias que la vendedora usó, cambió o ignoró, y de ellas al menos este porcentaje tal cual. Un tema que la pasa ya
     * sabe contestar solo: es el que la etapa D podría soltar. Son los números de entrada (los de la ficha): si el dueño pide
     * otros, se cambian aquí.
     */
    public const READY_USES = 50;
    public const READY_RATE = 80;

    public function index(): JsonResponse
    {
        return response()->json($this->board());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => 'sometimes|boolean',
            'daily' => 'sometimes|integer|min:' . ReplySuggester::DAILY_MIN . '|max:' . ReplySuggester::DAILY_MAX,
        ], [
            'daily.min' => 'El tope va de ' . ReplySuggester::DAILY_MIN . ' a ' . number_format(ReplySuggester::DAILY_MAX, 0, ',', '.') . ' sugerencias por día.',
            'daily.max' => 'El tope va de ' . ReplySuggester::DAILY_MIN . ' a ' . number_format(ReplySuggester::DAILY_MAX, 0, ',', '.') . ' sugerencias por día.',
        ]);
        ReplySuggester::save($data);

        return response()->json($this->board());
    }

    /** Todo lo de la pantalla. */
    private function board(): array
    {
        ['score' => $score, 'by_topic' => $byTopic, 'no_topic' => $noTopic] = self::measure();
        $empty = ['used' => 0, 'edited' => 0, 'ignored' => 0];

        $items = AttentionManualItem::query()
            ->where(fn ($q) => $q->whereIn('status', [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED])->orWhereIn('id', array_keys($byTopic) ?: [0]))
            ->get(['id', 'kind', 'topic', 'product_id', 'status']);
        $names = $this->productNames($items->pluck('product_id')->filter()->unique()->all());
        $topics = $items->map(fn (AttentionManualItem $i) => ['id' => (int) $i->id, 'topic' => (string) $i->topic, 'kind' => (string) $i->kind,
            'product' => $i->product_id ? ($names[$i->product_id] ?? null) : null] + ($byTopic[$i->id] ?? $empty) + ['ready' => self::ready($byTopic[$i->id] ?? $empty)])
            ->sort(fn ($a, $b) => ($b['used'] + $b['edited'] + $b['ignored']) <=> ($a['used'] + $a['edited'] + $a['ignored']) ?: $a['id'] <=> $b['id'])
            ->values()->all();

        $settings = ReplySuggester::settings();

        return [
            'mode' => ReplySuggester::mode(),
            'settings' => $settings,
            'daily_range' => [ReplySuggester::DAILY_MIN, ReplySuggester::DAILY_MAX],
            'switched' => $this->switched(),
            'approved_topics' => AttentionManualItem::whereIn('status', [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED])->count(),
            'today' => $this->today() + ['daily' => $settings['daily']],
            'days' => self::DAYS,
            'goal' => ['uses' => self::READY_USES, 'rate' => self::READY_RATE],
            'score' => $score,
            'topics' => $topics,
            'no_topic' => $noTopic,
            'blocked' => AttentionSuggestion::where('status', AttentionSuggestion::BLOCKED)->orderByDesc('id')->limit(5)->get()
                ->map(fn (AttentionSuggestion $s) => ['id' => (int) $s->id, 'at' => $s->created_at?->toIso8601String(), 'reason' => $s->reason, 'text' => $s->raw_text])
                ->values()->all(),
        ];
    }

    /**
     * Lo que hicieron las vendedoras con las sugerencias de los últimos DAYS días: en total (tal cual, cambiadas, ignoradas y
     * aparte las pendientes, frenadas, sin respuesta y fallidas), por tema del manual y sin tema. Lo usa también la pestaña
     * «Atiende sola» (etapa D) como guía para elegir qué temas suelta.
     *
     * @return array{score: array<string, int>, by_topic: array<int, array{used: int, edited: int, ignored: int}>, no_topic: array{used: int, edited: int, ignored: int}}
     */
    public static function measure(): array
    {
        $rows = AttentionSuggestion::where('created_at', '>=', now()->subDays(self::DAYS))->get(['id', 'status', 'outcome', 'item_ids']);
        $score = ['used' => 0, 'edited' => 0, 'ignored' => 0, 'pending' => 0, 'blocked' => 0, 'none' => 0, 'failed' => 0];
        $empty = ['used' => 0, 'edited' => 0, 'ignored' => 0];
        $byTopic = [];
        $noTopic = $empty;
        foreach ($rows as $r) {
            if ($r->status !== AttentionSuggestion::READY) {
                if (isset($score[$r->status])) {
                    $score[$r->status]++;
                }
                continue;
            }
            if ($r->outcome === null) {
                $score['pending']++;
                continue;
            }
            if (!isset($empty[$r->outcome])) {
                continue; // quedó vieja (el cliente volvió a escribir antes de que alguien contestara): no cuenta
            }
            $score[$r->outcome]++;
            $ids = array_values(array_unique(array_map('intval', $r->item_ids ?? [])));
            if ($ids === []) {
                $noTopic[$r->outcome]++;
            }
            foreach ($ids as $id) {
                $byTopic[$id] = ($byTopic[$id] ?? $empty);
                $byTopic[$id][$r->outcome]++;
            }
        }

        return ['score' => $score, 'by_topic' => $byTopic, 'no_topic' => $noTopic];
    }

    /**
     * Lo de hoy (hora de Venezuela): cuántas sugerencias, los tokens y lo que costó en dólares solo si cada modelo tiene su
     * precio escrito (openai.prices); un precio nunca se inventa: sin él, null y la pantalla muestra solo los tokens.
     *
     * @return array{count: int, tokens_in: int, tokens_out: int, usd: ?float}
     */
    private function today(): array
    {
        $rows = AttentionSuggestion::where('created_at', '>=', now()->startOfDay())->get(['model', 'tokens_in', 'tokens_out']);
        $usd = null;
        foreach ($rows->groupBy(fn ($r) => (string) $r->model) as $model => $group) {
            $in = (int) $group->sum('tokens_in');
            $out = (int) $group->sum('tokens_out');
            if ($in + $out === 0) {
                continue;
            }
            $cost = StoreChatCost::usd($model !== '' ? $model : null, $in, 0, $out);
            if ($cost === null) {
                $usd = null;
                break;
            }
            $usd = ($usd ?? 0.0) + $cost;
        }

        return ['count' => $rows->count(), 'tokens_in' => (int) $rows->sum('tokens_in'), 'tokens_out' => (int) $rows->sum('tokens_out'),
            'usd' => $usd !== null ? round($usd, 4) : null];
    }

    /** El último cambio del interruptor (de la auditoría): prendido o apagado, cuándo y quién. */
    private function switched(): ?array
    {
        try {
            $log = InventoryAuditLog::with('user:id,names')->whereIn('action', ['ia_sugerencias_on', 'ia_sugerencias_off'])->orderByDesc('id')->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $log ? ['on' => $log->action === 'ia_sugerencias_on', 'at' => $log->created_at?->toIso8601String(), 'by' => $log->user?->names] : null;
    }

    /** ¿Pasó la meta? Al menos READY_USES decididas y, de ellas, al menos READY_RATE % tal cual. */
    public static function ready(array $c): bool
    {
        $decided = $c['used'] + $c['edited'] + $c['ignored'];

        return $decided >= self::READY_USES && $c['used'] * 100 >= self::READY_RATE * $decided;
    }

    /** @return array<int, string> */
    private function productNames(array $ids): array
    {
        $ids = array_values(array_filter($ids));

        return $ids === [] ? [] : Product::whereIn('id', $ids)->get()->mapWithKeys(fn (Product $p) => [$p->id => StoreChatFacts::name($p)])->all();
    }
}

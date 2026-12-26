<?php

namespace App\Services\Inventory\Watch;

use App\Models\CustodyCase;
use App\Models\StockCount;
use App\Models\User;
use App\Services\Inventory\AgencyCharges;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\Receipts;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * .208 El sistema aprende (dueño, 05/12/2026, «apruebo»):
 *
 * - De cada «Es real» o «Falsa alarma» del dueño: cuánto se puede creer cada tipo de alerta en cada agencia
 *   ((reales + 1) ÷ (reales + falsas + 2)). Las alertas salen ordenadas por lo grave y por eso; la que casi siempre fue falsa
 *   alarma sale abajo, con su nota. No se esconde nada.
 * - El riesgo de cada agencia y de cada producto, cada semana (8 semanas): los faltantes en $, las devoluciones a tiempo,
 *   las recepciones con diferencias, las alertas reales y cuánto cuadra en sus conteos. Bajo, medio o alto, con el porqué.
 * - El conteo sorpresa: cada miércoles propone contar en cada agencia los 3 productos con más riesgo; solo se cuenta si el
 *   dueño lo aprueba.
 * - La radiografía de cada agencia, cada lunes (la IA; sin IA, los números): qué pasa, qué se repite, qué hacer y lo que
 *   convendría cambiar (solo propuestas: nada cambia solo).
 */
class Learner
{
    public const SURPRISE_DAY = 3;      // miércoles (ISO)
    public const RADIOGRAPHY_DAY = 1;   // lunes
    public const SURPRISE_PRODUCTS = 3;

    public function __construct(private WatchAi $ai)
    {
    }

    /** @return array{risk: int, proposals: int, radiographies: int} */
    public function run(): array
    {
        $out = ['risk' => 0, 'proposals' => 0, 'radiographies' => 0];
        if (!Watchman::enabled() || !StockCounts::enabled()) {
            return $out;
        }
        $out['risk'] = $this->risk();
        if (now()->dayOfWeekIso === self::SURPRISE_DAY) {
            $out['proposals'] = $this->proposeSurprise();
        }
        if (now()->dayOfWeekIso === self::RADIOGRAPHY_DAY) {
            $out['radiographies'] = $this->radiographies();
        }

        return $out;
    }

    // ── Lo que aprende de las decisiones ───────────────────────────────────────────────────────────────────────────

    /** Por "agencia|tipo" (y "*|tipo" para todas): las reales, las falsas y cuánto se puede creer. */
    public static function weights(): array
    {
        $out = [];
        foreach (DB::table('custody_alerts')->whereIn('status', ['real', 'false_alarm'])->get(['agency_id', 'kind', 'status']) as $a) {
            foreach ([(int) $a->agency_id . "|{$a->kind}", "*|{$a->kind}"] as $key) {
                $out[$key] ??= ['real' => 0, 'false' => 0];
                $out[$key][$a->status === 'real' ? 'real' : 'false']++;
            }
        }
        foreach ($out as $key => $w) {
            $out[$key]['weight'] = round(($w['real'] + 1) / ($w['real'] + $w['false'] + 2), 2);
        }

        return $out;
    }

    /**
     * Las alertas abiertas, ordenadas por lo grave y por lo que el dueño decidió antes; con la nota de las que casi siempre
     * fueron falsa alarma.
     */
    public static function rank(Collection $alerts): Collection
    {
        $weights = self::weights();

        return $alerts->map(function ($a) use ($weights) {
            $w = $weights[(int) $a->agency_id . "|{$a->kind}"] ?? $weights["*|{$a->kind}"] ?? ['real' => 0, 'false' => 0, 'weight' => 0.5];
            $a->weight = $w['weight'];
            $a->rank = round((int) $a->score * (0.5 + $w['weight']), 1);
            $total = $w['real'] + $w['false'];
            $a->learned = $total >= 3 && $w['weight'] < 0.35 ? "De {$total} parecidas, {$w['false']} fueron falsa alarma."
                : ($total >= 3 && $w['weight'] > 0.65 ? "De {$total} parecidas, {$w['real']} fueron reales." : null);

            return $a;
        })->sortByDesc('rank')->values();
    }

    // ── El riesgo ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** El riesgo de la semana de cada agencia y de cada uno de sus productos. Devuelve cuántas filas guardó. */
    public function risk(): int
    {
        $week = now()->startOfWeek()->toDateString();
        $from = now()->subWeeks(8);
        $n = 0;
        foreach (StockCounts::agencyWarehouses() as $w => $agencyId) {
            $agency = $this->agencyRisk((int) $agencyId, (int) $w, $from);
            $this->saveRisk($week, (int) $agencyId, 0, $agency['score'], $agency['parts']);
            $n++;
            foreach ($this->productRisks((int) $agencyId, (int) $w, $from) as $productId => $r) {
                $this->saveRisk($week, (int) $agencyId, (int) $productId, $r['score'], $r['parts']);
                $n++;
            }
        }

        return $n;
    }

    /** @return array{score: int, parts: string[]} */
    public function agencyRisk(int $agencyId, int $warehouseId, Carbon $from): array
    {
        $shorts = $this->shortages($agencyId, $from);
        $value = round($shorts->sum(fn ($c) => CustodyCases::shortPieces($c) * AgencyCharges::salePrice($c)), 2);
        // S1 (inventario-4): la misma regla de «a tiempo» que el tablero de la agencia (CustodyCases::onTime)
        $returns = CustodyCase::where('agency_id', $agencyId)->whereIn('kind', CustodyCases::RIDER_KINDS)->where('created_at', '>=', $from)
            ->whereNotIn('status', CustodyCases::OPEN)->get(['status', 'confirmed_at', 'due_at', 'owed_closed_how', 'damaged_at']); // P1S2: con la dañada
        $rate = CustodyCases::onTime($returns);
        $onTime = $rate['total'] ? 100 * $rate['on_time'] / $rate['total'] : 100;
        $receipts = CustodyCase::where('agency_id', $agencyId)->whereIn('kind', Receipts::KINDS)->where('created_at', '>=', $from)->count();
        $real = DB::table('custody_alerts')->where('agency_id', $agencyId)->where('status', 'real')->where('created_at', '>=', $from)->count();
        $accuracy = StockCount::where('warehouse_id', $warehouseId)->where('status', 'accepted')->where('kind', '<>', \App\Services\Inventory\StockCounts::FIX)->orderByDesc('accepted_at')->limit(4)->pluck('accuracy');
        $acc = $accuracy->isNotEmpty() ? (float) $accuracy->avg() : 100.0;

        $points = [
            [min(40, $value / 10), $value > 0 ? 'Faltantes de 8 semanas: $' . number_format($value, 2, ',', '.') . ' (' . (int) $shorts->sum('quantity') . ' piezas)' : null],
            [(100 - $onTime) * 0.2, $rate['total'] ? 'Devoluciones a tiempo: ' . (int) round($onTime) . ' %' : null],
            [min(15, $receipts * 5), $receipts ? "Recepciones con diferencias: {$receipts}" : null],
            [min(20, $real * 10), $real ? "Alertas que resultaron reales: {$real}" : null],
            [(100 - $acc) * 0.15, $accuracy->isNotEmpty() ? 'Cuadra en sus conteos: ' . (int) round($acc) . ' %' : null],
        ];

        return ['score' => (int) min(100, round(array_sum(array_column($points, 0)))), 'parts' => array_values(array_filter(array_column($points, 1)))];
    }

    /** @return array<int, array{score: int, parts: string[]}> por producto (solo los que tienen algo) */
    public function productRisks(int $agencyId, int $warehouseId, Carbon $from): array
    {
        $out = [];
        $add = function (int $p, float $pts, string $why) use (&$out) {
            $out[$p] ??= ['score' => 0.0, 'parts' => []];
            $out[$p]['score'] += $pts;
            $out[$p]['parts'][] = $why;
        };
        foreach ($this->shortages($agencyId, $from)->groupBy('product_id') as $p => $group) {
            $pieces = (int) $group->sum(fn ($c) => CustodyCases::shortPieces($c));
            $add((int) $p, $pieces * 10, "Faltaron {$pieces} en 8 semanas");
        }
        foreach (DB::table('custody_alerts')->where('agency_id', $agencyId)->where('status', 'real')->whereNotNull('product_id')->where('created_at', '>=', $from)
            ->get(['product_id'])->groupBy('product_id') as $p => $group) {
            $add((int) $p, $group->count() * 15, 'Alertas reales: ' . $group->count());
        }
        foreach (CustodyCase::where('agency_id', $agencyId)->where('kind', 'return')->where('created_at', '>=', $from)->get(['product_id'])->groupBy('product_id') as $p => $group) {
            if ($group->count() >= 3) {
                $add((int) $p, $group->count() * 2, 'Volvió de la calle ' . $group->count() . ' veces');
            }
        }
        // Lo que tiene stock y nunca se contó en un conteo aceptado
        $counted = DB::table('stock_count_lines as l')->join('stock_counts as c', 'c.id', '=', 'l.count_id')->where('c.warehouse_id', $warehouseId)
            ->where('c.status', 'accepted')->distinct()->pluck('l.product_id')->flip();
        foreach (DB::table('inventories')->where('warehouse_id', $warehouseId)->where('quantity', '>', 0)->get(['product_id', 'quantity']) as $inv) {
            if (!isset($counted[$inv->product_id])) {
                $add((int) $inv->product_id, 8, 'Nunca se contó en un conteo firmado');
            }
        }

        return array_map(fn ($r) => ['score' => (int) min(100, round($r['score'])), 'parts' => $r['parts']], $out);
    }

    public static function level(int $score): string
    {
        return $score >= 50 ? 'alto' : ($score >= 25 ? 'medio' : 'bajo');
    }

    /** El riesgo de esta semana de una agencia (la agencia entera). */
    public static function agencyLevel(int $agencyId): ?array
    {
        $r = DB::table('custody_risk_scores')->where('agency_id', $agencyId)->where('product_id', 0)->orderByDesc('week_start')->first();

        return $r ? ['score' => (int) $r->score, 'level' => $r->level, 'parts' => json_decode((string) $r->parts, true) ?: []] : null;
    }

    // ── El conteo sorpresa ─────────────────────────────────────────────────────────────────────────────────────────

    /** Los miércoles: en cada agencia, los 3 productos con más riesgo (con stock). Solo se cuentan si el dueño lo aprueba. */
    public function proposeSurprise(): int
    {
        $week = now()->startOfWeek()->toDateString();
        $n = 0;
        foreach (StockCounts::agencyWarehouses() as $w => $agencyId) {
            if (DB::table('count_proposals')->where('week_start', $week)->where('warehouse_id', $w)->exists()) {
                continue;
            }
            $withStock = DB::table('inventories')->where('warehouse_id', $w)->where('quantity', '>', 0)->pluck('product_id')->flip();
            $top = DB::table('custody_risk_scores')->where('week_start', $week)->where('agency_id', $agencyId)->where('product_id', '>', 0)
                ->orderByDesc('score')->get()->filter(fn ($r) => isset($withStock[$r->product_id]))->take(self::SURPRISE_PRODUCTS);
            if ($top->isEmpty()) {
                continue;
            }
            DB::table('count_proposals')->insert([
                'week_start' => $week, 'warehouse_id' => $w, 'agency_id' => $agencyId, 'status' => 'proposed', 'created_at' => now(), 'updated_at' => now(),
                'products' => json_encode($top->map(fn ($r) => ['product_id' => (int) $r->product_id, 'product' => $this->productName((int) $r->product_id),
                    'why' => implode(' · ', json_decode((string) $r->parts, true) ?: [])])->values()->all(), JSON_UNESCAPED_UNICODE),
            ]);
            $n++;
        }

        return $n;
    }

    /** «Aprobar el conteo sorpresa»: la agencia cuenta esos productos (un conteo pedido). */
    public function approve(int $proposalId, int $by): ?StockCount
    {
        $p = DB::table('count_proposals')->where('id', $proposalId)->where('status', 'proposed')->first();
        if (!$p) {
            return null;
        }
        $ids = array_column(json_decode((string) $p->products, true) ?: [], 'product_id');
        $count = app(StockCounts::class)->requestSpot((int) $p->warehouse_id, $ids, 'Conteo sorpresa');
        DB::table('count_proposals')->where('id', $proposalId)->update(['status' => 'approved', 'count_id' => $count->id, 'decided_by' => $by, 'decided_at' => now(), 'updated_at' => now()]);

        return $count;
    }

    public function dismiss(int $proposalId, int $by): bool
    {
        return (bool) DB::table('count_proposals')->where('id', $proposalId)->where('status', 'proposed')
            ->update(['status' => 'dismissed', 'decided_by' => $by, 'decided_at' => now(), 'updated_at' => now()]);
    }

    /** Las propuestas de esta semana por aprobar (para Tu día y la pantalla). */
    public static function pendingProposals(): array
    {
        $names = User::pluck('names', 'id');

        return DB::table('count_proposals')->where('status', 'proposed')->where('week_start', now()->startOfWeek()->toDateString())->get()
            ->map(fn ($p) => ['id' => (int) $p->id, 'agency_id' => (int) $p->agency_id, 'agency' => (string) ($names[$p->agency_id] ?? ''),
                'products' => json_decode((string) $p->products, true) ?: []])->values()->all();
    }

    // ── La radiografía de los lunes ────────────────────────────────────────────────────────────────────────────────

    public function radiographies(): int
    {
        $week = now()->startOfWeek()->toDateString();
        $names = User::pluck('names', 'id');
        $n = 0;
        foreach (StockCounts::agencyWarehouses() as $w => $agencyId) {
            if (DB::table('custody_radiographies')->where('week_start', $week)->where('agency_id', $agencyId)->exists()) {
                continue;
            }
            $facts = $this->agencyFacts((int) $agencyId, (int) $w, (string) ($names[$agencyId] ?? ''));
            $content = $this->plainRadiography($facts);
            $source = 'numbers';
            $answer = $this->ai->ask('radiografia_agencia', self::RADIOGRAPHY_INSTRUCTIONS, self::RADIOGRAPHY_SCHEMA, json_encode($facts, JSON_UNESCAPED_UNICODE));
            if ($answer !== null) {
                $content = $answer;
                $source = 'ai';
            }
            DB::table('custody_radiographies')->insert(['week_start' => $week, 'agency_id' => $agencyId, 'summary' => mb_substr((string) $content['que_pasa'], 0, 1000),
                'content' => json_encode($content, JSON_UNESCAPED_UNICODE), 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);
            $n++;
        }

        return $n;
    }

    /** La última radiografía de cada agencia. */
    public static function latestRadiographies(): array
    {
        $names = User::pluck('names', 'id');

        return DB::table('custody_radiographies')->where('week_start', '>=', now()->subWeeks(2)->startOfWeek()->toDateString())->orderByDesc('week_start')->get()
            ->unique('agency_id')->mapWithKeys(fn ($r) => [(int) $r->agency_id => ['agency' => (string) ($names[$r->agency_id] ?? ''),
                'week' => Carbon::parse($r->week_start)->format('d/m'), 'content' => json_decode((string) $r->content, true) ?: [], 'source' => $r->source,
                'this_week' => (string) $r->week_start === now()->startOfWeek()->toDateString()]])->all();
    }

    public const RADIOGRAPHY_INSTRUCTIONS = 'Eres el vigilante del inventario de una tienda que entrega con agencias de motorizados en Venezuela. '
        . 'Cada lunes escribes la radiografía de una agencia para el dueño (que no es programador), en español simple: qué está pasando con la '
        . 'mercancía en esa agencia, qué se repite y qué conviene hacer (pasos concretos en el sistema). Si ves que convendría endurecer una regla '
        . '(por ejemplo, el plazo para devolver), ponlo en propuestas: el dueño decide. Usa solo los datos del JSON y las notas del dueño; no '
        . 'inventes ni acuses a nadie sin prueba.';

    public const RADIOGRAPHY_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['que_pasa', 'se_repite', 'que_hacer', 'propuestas'],
        'properties' => [
            'que_pasa' => ['type' => 'string'],
            'se_repite' => ['type' => 'string'],
            'que_hacer' => ['type' => 'array', 'items' => ['type' => 'string']],
            'propuestas' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

    public function agencyFacts(int $agencyId, int $warehouseId, string $name): array
    {
        $risk = $this->agencyRisk($agencyId, $warehouseId, now()->subWeeks(8));

        return [
            'agencia' => $name,
            'riesgo' => ['nivel' => self::level($risk['score']), 'puntos' => $risk['score'], 'por_que' => $risk['parts']],
            'alertas_de_8_semanas' => DB::table('custody_alerts')->where('agency_id', $agencyId)->where('created_at', '>=', now()->subWeeks(8))
                ->orderByDesc('id')->limit(15)->get(['title', 'status', 'note', 'evidence'])
                // S8 (revisión): sin el nombre del motorizado. Cierre de la S8: el comentario se había comido «decision_del_dueno»
                ->map(fn ($a) => ['que' => Watchman::aiTitle($a),
                    'decision_del_dueno' => ['open' => 'sin decidir', 'real' => 'es real', 'false_alarm' => 'falsa alarma'][$a->status] ?? $a->status,
                    'nota' => $a->note])->all(),
            'faltantes' => $this->shortages($agencyId, now()->subWeeks(8))->map(fn ($c) => ['pieza' => $this->productName((int) $c->product_id), 'piezas' => CustodyCases::shortPieces($c),
                'por_que' => (string) $c->why, 'decision' => $c->decision])->take(15)->values()->all(),
            'conteos' => StockCount::where('warehouse_id', $warehouseId)->where('status', 'accepted')->where('kind', '<>', \App\Services\Inventory\StockCounts::FIX)->orderByDesc('accepted_at')->limit(4)->get(['kind', 'accuracy', 'accepted_at'])
                ->map(fn ($c) => ['tipo' => $c->kind, 'cuadro' => $c->accuracy . ' %', 'fecha' => $c->accepted_at?->format('d/m')])->all(),
        ];
    }

    public function plainRadiography(array $f): array
    {
        $level = $f['riesgo']['nivel'];

        return [
            'que_pasa' => "{$f['agencia']}: riesgo {$level}" . ($f['riesgo']['por_que'] ? ' (' . implode('; ', $f['riesgo']['por_que']) . ')' : ' (sin faltantes ni alertas)') . '.',
            'se_repite' => $f['faltantes'] ? 'Faltaron: ' . collect($f['faltantes'])->groupBy('pieza')->map(fn ($g, $p) => "{$p} (" . $g->sum('piezas') . ')')->implode(', ') . '.' : 'Nada se repite.',
            'que_hacer' => $level === 'bajo' ? ['Nada especial: sigue con el conteo del sábado.'] : ['Aprueba el conteo sorpresa del miércoles.', 'Revisa sus alertas en «Conteos de las agencias».'],
            'propuestas' => [],
        ];
    }

    // ── Piezas sueltas ─────────────────────────────────────────────────────────────────────────────────────────────

    /** Lo que faltó en esa agencia desde $from: en conteos, en recepciones y lo que no volvió de la calle. */
    private function shortages(int $agencyId, Carbon $from): Collection
    {
        // Revisión de la P1S2 (regresiones 3): también la «Falta» que el dueño dio por «Pérdida» o «Descontar»; la dañada no faltó
        return CustodyCase::where('agency_id', $agencyId)->where('created_at', '>=', $from)
            ->where(fn ($q) => $q->whereIn('kind', ['count_short', 'transfer_short', 'purchase_short'])->orWhereIn('status', ['lost', 'charged'])
                ->orWhereIn('owed_closed_how', ['lost', 'charged']))
            ->get()->filter(fn (CustodyCase $c) => CustodyCases::shortPieces($c) > 0)->values();
    }

    private function saveRisk(string $week, int $agencyId, int $productId, int $score, array $parts): void
    {
        DB::table('custody_risk_scores')->updateOrInsert(['week_start' => $week, 'agency_id' => $agencyId, 'product_id' => $productId],
            ['score' => $score, 'level' => self::level($score), 'parts' => json_encode($parts, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function productName(int $productId): string
    {
        $p = DB::table('products')->where('id', $productId)->first(['title', 'showable_name']);

        return trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$productId}")));
    }
}

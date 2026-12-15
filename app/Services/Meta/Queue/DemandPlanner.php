<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;

/**
 * `.88`: lo que necesita cada producto y para cuándo (DemandRules), con lo que ya está pedido en la base: aprobado, en
 * producción, en revisión o listo en la banca, y lo que el dueño descartó hoy (no se vuelve a pedir el mismo día). Solo lee.
 */
class DemandPlanner
{
    /**
     * @param array<int, array> $decisions MetaDecisions::compute
     * @param list<int> $skip los productos en testeo (piden sus batches de inicio aparte; `.233`: salvo el batch urgente de la escalera)
     * @return array<int, array{product: string, today: int, cities: array<string, string>, consumed: list<string>, why: ?string,
     *     slots: array{advance: array<int, string>, covered: array<int, string>, new: list<string>}}>
     */
    public static function plan(array $decisions, array $skip, array $s, string $today): array
    {
        $ids = [];
        foreach ($decisions as $pid => $d) {
            // En pausa, abandonados, en liquidación o sin trabajo (U5: sin stock, sin C ni BE) no reciben creativos nuevos. .139: un
            // producto Malo por su efectividad tampoco, mientras el dueño decide (con "No estoy de acuerdo", sí). .188: en liquidación,
            // sí mientras alguna ciudad tenga unidades de sobra (ahí va con las reglas de siempre)
            $mode = $d['product']['mode'] ?? 'normal';
            // .233 (meta-ads-3; dueño, 14/12/2026: "pedir el batch urgente también en testeo/sin stock/sin ficha"): una ciudad que
            // espera el batch urgente de la escalera lo recibe también si el producto está en testeo o sin trabajo (U5: sin stock)
            $await = BatchAsks::awaiting([$pid => $d]) !== [];
            if (($mode === 'normal' || $mode === 'liquidation' && !empty($d['product']['liquidation_open'])) && !($d['product']['worth']['stop'] ?? false)
                && ($await || ($d['plan']['urgency']['level'] ?? 5) < 5 && !in_array((int) $pid, $skip, true))) {
                $ids[] = (int) $pid;
            }
        }
        if ($ids === []) {
            return [];
        }
        $open = CreativeBatch::whereIn('product_id', $ids)
            ->where(fn ($q) => $q->whereIn('status', DemandRules::OPEN)->orWhere(fn ($q) => $q->where('status', 'discarded')->whereNotNull('number')
                ->whereNotNull('status_by')->where('status_at', '>=', now(config('app.timezone'))->startOfDay())))
            ->orderBy('id')->get(['id', 'product_id', 'status', 'due_date', 'number', 'testing_round'])
            // .233: los batches de la ronda de testeo no cubren el urgente de un producto en testeo (son de la ronda)
            ->reject(fn (CreativeBatch $b) => $b->testing_round !== null && in_array((int) $b->product_id, $skip, true))->groupBy('product_id');

        $out = [];
        foreach ($ids as $pid) {
            $t = DemandRules::today($decisions[$pid]);
            $rows = ($open[$pid] ?? collect())->map(fn (CreativeBatch $b) => ['id' => (int) $b->id, 'status' => $b->status,
                'due_date' => $b->due_date?->toDateString(), 'code' => $b->code()])->values()->all();
            $out[$pid] = $t + ['product' => (string) ($decisions[$pid]['product']['name'] ?? $pid),
                'slots' => DemandRules::slots($t['today'], min(1, max(0, (int) $s['bank_min'])), $rows, $t['consumed'], $today, (int) $s['reserve_due_days'])];
        }

        return $out;
    }
}

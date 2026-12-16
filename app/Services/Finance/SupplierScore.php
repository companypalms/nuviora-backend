<?php

namespace App\Services\Finance;

use App\Models\InventoryPurchase;
use Illuminate\Support\Facades\DB;

/**
 * La ficha de cada proveedor, «Cómo cumple» (dueño, 14/12/2026: inventario-19, «del proveedor no se mide lo que importa»). De
 * las compras que se anotaron «por recibir» (a mano o al aprobar el plan) y después se recibieron, compara lo que se esperaba con
 * lo que pasó:
 *
 * - «Llega completo»: de lo pedido, cuánto llegó (lo que llega de más no suma) y cuántas compras llegaron incompletas;
 * - «Atraso»: cuando llega tarde, cuántos días en promedio, y cuántas veces de cuántas;
 * - «Precio»: cuánto más o menos cobró por unidad que lo que se esperaba pagar al anotarla, en % y en $.
 *
 * Una compra que recibe una agencia contando (respuesta del dueño a la pregunta 1, la recomendada) se mide con el día en que se
 * tocó «Recibir» (arrived_at, no el del conteo) y con lo que la agencia contó y firmó (counted_quantity); el precio, con lo que se
 * facturó. No se miden las que se registraron al llegar (no tienen con qué compararse) ni las canceladas. También dice las que
 * hoy están atrasadas (por recibir, con la fecha pasada y sin haber tocado «Recibir»). Solo informa: no cambia el plan.
 */
class SupplierScore
{
    /**
     * Lo de un proveedor, sin tocar la base.
     *
     * @param list<array{status: string, count_required: bool, count_status: ?string, quantity: int, counted_quantity: ?int,
     *                   expected_quantity: ?int, expected_at: ?string, arrived_date: ?string, total_usd: float, expected_total_usd: ?float,
     *                   product: string}> $rows
     * @return array{measured: int, complete_pct: ?float, short: int, late: int, late_avg_days: ?float, price_usd: ?float,
     *               price_pct: ?float, overdue: list<array{product: string, expected_at: string, days: int}>, unmeasured: int, line: ?string}
     */
    public static function summarize(array $rows, string $today): array
    {
        $measured = 0;
        $asked = 0;
        $got = 0;
        $short = 0;
        $lateDays = [];
        $billed = 0.0;
        $expected = 0.0;
        $priced = 0;
        $unmeasured = 0;
        $overdue = [];
        foreach ($rows as $r) {
            $status = (string) ($r['status'] ?? '');
            if ($status === InventoryPurchase::CANCELLED) {
                continue;
            }
            $want = (int) ($r['expected_quantity'] ?? 0);
            $due = $r['expected_at'] ?? null;
            $arrived = $r['arrived_date'] ?? null;
            if ($status === InventoryPurchase::PENDING) {
                // atrasada: la fecha ya pasó, nadie tocó «Recibir» y no espera el conteo de una agencia
                if ($due && $due < $today && !$arrived && !in_array($r['count_status'] ?? null, ['awaiting', 'differs'], true)) {
                    $overdue[] = ['product' => (string) ($r['product'] ?? ''), 'expected_at' => $due, 'days' => self::days($due, $today)];
                }
                continue;
            }
            if ($want <= 0 || !$due || !$arrived) {
                $unmeasured++;
                continue;
            }
            $measured++;
            $quantity = (int) ($r['quantity'] ?? 0);
            $came = !empty($r['count_required']) && ($r['counted_quantity'] ?? null) !== null ? (int) $r['counted_quantity'] : $quantity;
            $asked += $want;
            $got += min($came, $want);
            if ($came < $want) {
                $short++;
            }
            if ($arrived > $due) {
                $lateDays[] = self::days($due, $arrived);
            }
            $plan = (float) ($r['expected_total_usd'] ?? 0);
            if ($plan > 0) {
                $billed += (float) ($r['total_usd'] ?? 0);
                $expected += $plan / $want * $quantity;
                $priced++;
            }
        }
        usort($overdue, fn ($a, $b) => [$b['days'], $a['product']] <=> [$a['days'], $b['product']]);
        $complete = $asked > 0 ? round($got / $asked * 100, 1) : null;
        $lateAvg = $lateDays ? round(array_sum($lateDays) / count($lateDays), 1) : null;
        $priceUsd = $priced > 0 ? round($billed - $expected, 2) : null;
        $pricePct = $priced > 0 && $expected > 0 ? round(($billed - $expected) / $expected * 100, 1) : null;

        return [
            'measured' => $measured,
            'complete_pct' => $complete,
            'short' => $short,
            'late' => count($lateDays),
            'late_avg_days' => $lateAvg,
            'price_usd' => $priceUsd,
            'price_pct' => $pricePct,
            'overdue' => $overdue,
            'unmeasured' => $unmeasured,
            'line' => $measured > 0 ? implode(' · ', array_filter([
                'Llega completo ' . self::number($complete) . ' %',
                $lateAvg === null ? 'a tiempo' : 'atraso ' . self::number($lateAvg) . ($lateAvg == 1.0 ? ' día' : ' días'),
                $pricePct === null ? null : (abs($pricePct) < 0.5 ? 'precio igual' : 'precio ' . ($pricePct > 0 ? '+' : '') . self::number($pricePct) . ' %'),
            ])) : null,
        ];
    }

    /**
     * La ficha de cada proveedor (o de los que se pidan), leída de sus compras (sin las canceladas).
     *
     * @param ?list<int> $ids
     * @return array<int, array> supplier_id => lo de summarize
     */
    public function forSuppliers(?array $ids = null): array
    {
        $rows = DB::table('inventory_purchases as p')->leftJoin('products as pr', 'pr.id', '=', 'p.product_id')
            ->where('p.status', '<>', InventoryPurchase::CANCELLED)
            ->when($ids !== null, fn ($q) => $q->whereIn('p.supplier_id', $ids ?: [0]))
            ->get(['p.supplier_id', 'p.status', 'p.count_required', 'p.count_status', 'p.quantity', 'p.counted_quantity', 'p.expected_quantity', 'p.expected_at',
                'p.arrived_at', 'p.total_usd', 'p.expected_total_usd', 'pr.title', 'pr.showable_name']);
        $by = [];
        foreach ($rows as $r) {
            $by[(int) $r->supplier_id][] = [
                'status' => (string) $r->status,
                'count_required' => (bool) $r->count_required,
                'count_status' => $r->count_status,
                'quantity' => (int) $r->quantity,
                'counted_quantity' => $r->counted_quantity !== null ? (int) $r->counted_quantity : null,
                'expected_quantity' => $r->expected_quantity !== null ? (int) $r->expected_quantity : null,
                'expected_at' => $r->expected_at ? substr((string) $r->expected_at, 0, 10) : null,
                'arrived_date' => $r->arrived_at ? substr((string) $r->arrived_at, 0, 10) : null,
                'total_usd' => (float) $r->total_usd,
                'expected_total_usd' => $r->expected_total_usd !== null ? (float) $r->expected_total_usd : null,
                'product' => (string) ($r->showable_name ?: $r->title),
            ];
        }
        $today = today()->toDateString();
        $out = [];
        foreach ($ids ?? array_keys($by) as $id) {
            $out[(int) $id] = self::summarize($by[(int) $id] ?? [], $today);
        }

        return $out;
    }

    private static function days(string $from, string $to): int
    {
        return (int) round((strtotime($to) - strtotime($from)) / 86400);
    }

    /** 92 → «92»; 2,5 → «2,5». */
    private static function number(?float $n): string
    {
        $n = (float) $n;

        return $n == round($n) ? number_format($n, 0, ',', '.') : number_format($n, 1, ',', '.');
    }
}

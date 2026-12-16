<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * El valor del inventario, uno solo (dueño, 14/12/2026: diseno-11, «dos valor del inventario que no se calculan igual»): lo que
 * queda de cada lote, a su costo más su logística (los viajes de traslado y los costos de traer su compra; §11, §14). Lo leen
 * Finanzas › «Inventario» (FinanceInventoryController) e Inventario › «Valoración» (InventoryValuationController): las dos
 * pantallas dicen el mismo número. Lo que está en revisión va aparte. Solo lee.
 */
class InventoryValue
{
    /**
     * Por producto: lo disponible (unidades, valor, logística y costo promedio) y lo que está en revisión.
     *
     * @return Collection<int, array{product_id: int, product: string, units: int, value: float, logistics: float, avg_unit_cost: ?float,
     *                         without_cost_units: int, review_units: int, review_value: float}>
     */
    public function products(): Collection
    {
        $productName = 'COALESCE(NULLIF(p.showable_name, \'\'), p.title)';
        $value = DB::table('inventory_lot_layers as l')->join('inventory_lots as lot', 'lot.id', '=', 'l.lot_id')
            ->join('products as p', 'p.id', '=', 'l.product_id')->where('l.quantity', '>', 0)
            ->groupBy('l.product_id', 'p.showable_name', 'p.title', 'l.state')
            ->selectRaw("l.product_id, {$productName} AS product, l.state, SUM(l.quantity) AS units,
                SUM(l.quantity * COALESCE(lot.unit_cost_usd, 0)) AS goods, SUM(l.quantity * l.landed_cost_per_unit) AS logistics,
                SUM(CASE WHEN lot.unit_cost_usd IS NULL THEN l.quantity ELSE 0 END) AS without_cost")
            ->get();

        return $value->groupBy('product_id')->map(function ($rows, $productId) {
            $available = $rows->firstWhere('state', 'available');
            $review = $rows->firstWhere('state', 'review');
            $units = (int) ($available->units ?? 0);
            $goods = (float) ($available->goods ?? 0);
            $logistics = (float) ($available->logistics ?? 0);

            return [
                'product_id' => (int) $productId,
                'product' => $rows->first()->product,
                'units' => $units,
                'value' => round($goods + $logistics, 2),
                'logistics' => round($logistics, 2),
                'avg_unit_cost' => $units > 0 ? round(($goods + $logistics) / $units, 4) : null,
                'without_cost_units' => (int) ($available->without_cost ?? 0),
                'review_units' => (int) ($review->units ?? 0),
                'review_value' => round((float) ($review->goods ?? 0) + (float) ($review->logistics ?? 0), 2),
            ];
        })->sortByDesc('value')->values();
    }

    /** Lo disponible por almacén. @return Collection<int, array{warehouse_id: int, warehouse: string, units: int, value: float}> */
    public function warehouses(): Collection
    {
        return DB::table('inventory_lot_layers as l')->join('inventory_lots as lot', 'lot.id', '=', 'l.lot_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')->where('l.quantity', '>', 0)->where('l.state', 'available')
            ->groupBy('w.id', 'w.name')
            ->selectRaw('w.id, w.name, SUM(l.quantity) AS units, SUM(l.quantity * (COALESCE(lot.unit_cost_usd, 0) + l.landed_cost_per_unit)) AS value')
            ->orderByDesc('value')->get()->map(fn ($r) => ['warehouse_id' => (int) $r->id, 'warehouse' => $r->name, 'units' => (int) $r->units,
                'value' => round((float) $r->value, 2)]);
    }

    /**
     * Lo disponible por producto y almacén: unidades, lo de los lotes, la logística, el valor y el costo promedio. Revisión
     * (16/12/2026): el costo promedio para el margen (costed_avg) es solo el de las unidades con costo (lo del corte sin costo no
     * cuenta como $0, que lo bajaría e inflaría el margen); null si ninguna tiene costo. Las sin costo van aparte. El valor no cambia.
     *
     * @return Collection<int, array{product_id: int, warehouse_id: int, units: int, goods: float, logistics: float, value: float, avg: float,
     *                         costed_units: int, costed_value: float, costed_avg: ?float, without_cost_units: int}>
     */
    public function byProductWarehouse(): Collection
    {
        return DB::table('inventory_lot_layers as l')->join('inventory_lots as lot', 'lot.id', '=', 'l.lot_id')
            ->where('l.quantity', '>', 0)->where('l.state', 'available')
            ->groupBy('l.product_id', 'l.warehouse_id')
            ->selectRaw('l.product_id, l.warehouse_id, SUM(l.quantity) AS units, SUM(l.quantity * COALESCE(lot.unit_cost_usd, 0)) AS goods,
                SUM(l.quantity * l.landed_cost_per_unit) AS logistics,
                SUM(CASE WHEN lot.unit_cost_usd IS NULL THEN 0 ELSE l.quantity END) AS costed_units,
                SUM(CASE WHEN lot.unit_cost_usd IS NULL THEN 0 ELSE l.quantity * (lot.unit_cost_usd + l.landed_cost_per_unit) END) AS costed_value')
            ->get()->map(function ($r) {
                $units = (int) $r->units;
                $value = (float) $r->goods + (float) $r->logistics;
                $costed = (int) $r->costed_units;

                return ['product_id' => (int) $r->product_id, 'warehouse_id' => (int) $r->warehouse_id, 'units' => $units, 'goods' => round((float) $r->goods, 2),
                    'logistics' => round((float) $r->logistics, 2), 'value' => round($value, 2), 'avg' => $units > 0 ? round($value / $units, 4) : 0.0,
                    'costed_units' => $costed, 'costed_value' => round((float) $r->costed_value, 4),
                    'costed_avg' => $costed > 0 ? round((float) $r->costed_value / $costed, 4) : null, 'without_cost_units' => $units - $costed];
            });
    }

    /** Los totales de arriba de Finanzas › «Inventario» (y el valor de «Valoración»). */
    public static function totals(Collection $products): array
    {
        return [
            'units' => $products->sum('units'),
            'value' => round($products->sum('value'), 2),
            'logistics' => round($products->sum('logistics'), 2),
            'without_cost_units' => $products->sum('without_cost_units'),
            'review_units' => $products->sum('review_units'),
            'review_value' => round($products->sum('review_value'), 2),
        ];
    }
}

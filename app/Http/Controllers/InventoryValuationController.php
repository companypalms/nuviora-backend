<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Finance\InventoryValue;
use App\Services\Finance\PurchaseCost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Phase 6 – Financial Inventory Valuation
 *
 * All endpoints are READ-ONLY. No writes to any table.
 *
 * Un solo valor del inventario (dueño, 14/12/2026: diseno-11): «Valoración» usa el mismo valor por lotes que Finanzas ›
 * «Inventario» (InventoryValue): lo que queda de cada lote, a su costo más su transporte y los costos de traer su compra. Ya no
 * lee las viejas «Órdenes de compra» (purchase_order_items; su API vieja, PurchaseOrderController, sigue igual). Lo que está en
 * revisión va aparte.
 */
class InventoryValuationController extends Controller
{
    private function authorizeAdmin()
    {
        $user = Auth::user();
        if (!in_array($user?->role?->description, ['Admin', 'Gerente', 'Master'])) {
            abort(403, 'Solo administradores pueden ver la valoración financiera.');
        }
    }

    /**
     * GET /reports/inventory-valuation
     *
     * Lo disponible en los lotes de cada producto y almacén, a su costo promedio (el lote más su transporte y los costos de
     * traer su compra):
     *   - sale_price        (products.price)
     *   - effective_cost    (el costo promedio de lo que queda en los lotes; cost_source 'lots')
     *   - total_value_usd   (lo que vale lo que queda: el mismo número que Finanzas › «Inventario»)
     *   - margin_usd        (sale_price − effective_cost)
     *   - margin_pct        (margin / sale_price × 100)
     * El resumen: el valor del inventario (summary.total_value_usd, el de Finanzas), lo que está en revisión aparte y las
     * unidades sin costo.
     */
    public function valuation(Request $request)
    {
        $this->authorizeAdmin();

        $inventory = app(InventoryValue::class);
        $cells = $inventory->byProductWarehouse();
        $products = Product::whereIn('id', $cells->pluck('product_id')->unique()->values()->all() ?: [0])->get()->keyBy('id');
        $warehouses = Warehouse::whereIn('id', $cells->pluck('warehouse_id')->unique()->values()->all() ?: [0])->pluck('name', 'id');

        $rows = $cells->map(function (array $c) use ($products, $warehouses) {
            $product = $products->get($c['product_id']);
            if (!$product) {
                return null;
            }
            $salePrice = (float) ($product->price ?? 0);
            $cost = (float) $c['avg'];
            $marginUsd = $salePrice > 0 ? $salePrice - $cost : null;
            $marginPct = ($salePrice > 0 && $cost > 0) ? (($salePrice - $cost) / $salePrice) * 100 : null;

            return [
                'product_id'         => (int) $product->id,
                'product_name'       => $product->title ?? $product->showable_name ?? $product->name,
                'sku'                => $product->sku,
                'warehouse_id'       => $c['warehouse_id'],
                'warehouse_name'     => $warehouses[$c['warehouse_id']] ?? '—',
                'quantity'           => $c['units'],
                'sale_price_usd'     => round($salePrice, 4),
                'effective_cost_usd' => round($cost, 4),
                'cost_source'        => 'lots',
                'logistics_usd'      => $c['logistics'],
                'total_value_usd'    => $c['value'],
                'margin_usd'         => $marginUsd !== null ? round($marginUsd, 4) : null,
                'margin_pct'         => $marginPct !== null ? round($marginPct, 2) : null,
            ];
        })->filter()->sortByDesc('total_value_usd')->values();

        $totals = InventoryValue::totals($inventory->products());
        $summary = [
            'total_products'     => $rows->pluck('product_id')->unique()->count(),
            'total_warehouses'   => $rows->pluck('warehouse_id')->unique()->count(),
            'total_units'        => $totals['units'],
            // el mismo número que «Valor (FIFO)» de Finanzas › «Inventario»
            'total_value_usd'    => $totals['value'],
            'review_value_usd'   => $totals['review_value'],
            'review_units'       => $totals['review_units'],
            'without_cost_units' => $totals['without_cost_units'],
            'avg_margin_pct'     => $rows->whereNotNull('margin_pct')->avg('margin_pct'),
        ];

        $byWarehouse = $inventory->warehouses()->map(fn (array $w) => [
            'warehouse_name'  => $w['warehouse'],
            'total_products'  => $rows->where('warehouse_id', $w['warehouse_id'])->pluck('product_id')->unique()->count(),
            'total_units'     => $w['units'],
            'total_value_usd' => $w['value'],
        ])->values();

        return response()->json([
            'success'      => true,
            'summary'      => $summary,
            'by_warehouse' => $byWarehouse,
            'rows'         => $rows,
        ]);
    }

    /**
     * GET /reports/profitability
     *
     * Por producto: el precio de venta contra el costo. Con stock, el costo promedio de lo que queda en sus lotes (el mismo de
     * Finanzas); sin stock, el de su última compra registrada (PurchaseCost); sin ninguna, sin costo.
     */
    public function profitability(Request $request)
    {
        $this->authorizeAdmin();

        $byProduct = app(InventoryValue::class)->products()->keyBy('product_id');
        $purchases = PurchaseCost::for();

        $rows = Product::all()->map(function ($p) use ($byProduct, $purchases) {
            $salePrice = (float) ($p->price ?? 0);
            $lots = $byProduct->get((int) $p->id);
            $stock = (int) ($lots['units'] ?? 0);
            $last = $purchases->at((int) $p->id);
            [$cost, $source] = match (true) {
                $stock > 0 => [(float) $lots['avg_unit_cost'], 'lots'],
                $last !== null => [(float) $last, 'last_purchase'],
                default => [0.0, null],
            };
            $marginUsd = $salePrice > 0 ? $salePrice - $cost : null;
            $marginPct = ($salePrice > 0 && $cost > 0) ? (($salePrice - $cost) / $salePrice) * 100 : null;

            return [
                'product_id'         => (int) $p->id,
                'product_name'       => $p->title ?? $p->showable_name ?? $p->name,
                'sku'                => $p->sku,
                'total_stock'        => $stock,
                'sale_price_usd'     => round($salePrice, 4),
                'effective_cost_usd' => round($cost, 4),
                'cost_source'        => $source,
                'total_value_usd'    => round((float) ($lots['value'] ?? 0), 2),
                'margin_usd'         => $marginUsd !== null ? round($marginUsd, 4) : null,
                'margin_pct'         => $marginPct !== null ? round($marginPct, 2) : null,
            ];
        })->filter(fn ($r) => $r['sale_price_usd'] > 0 || $r['total_stock'] > 0)
          ->sortByDesc('total_value_usd')
          ->values();

        return response()->json([
            'success' => true,
            'data'    => $rows,
        ]);
    }
}

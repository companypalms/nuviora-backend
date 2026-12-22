<?php

namespace App\Services\Finance;

use App\Models\Order;
use App\Models\OrderFinancial;
use App\Services\Agencies\CourierRuns;
use App\Support\SchemaCheck;
use Illuminate\Support\Facades\DB;

/**
 * «Lo que te deja este pedido» (dueño, 22/12/2026), solo para el Admin. No calcula nada propio: son los números de order_financials
 * (los que suman el P&L, el CPA y el Panel), separados en renglones. Si el pedido cambió hace un momento y su fila espera el
 * recálculo del minuto, se piden a OrderEconomics::preview, que es el mismo cálculo sin guardar.
 */
class OrderProfit
{
    public function __construct(private OrderEconomics $economics)
    {
    }

    public function of(Order $order): ?array
    {
        $row = DB::table('order_financials')->where('order_id', $order->id)->first();
        if (!$row || $row->stale_at !== null || $row->computed_at === null || !SchemaCheck::hasColumn('order_financials', 'courier_cost')) {
            $row = $this->economics->preview([(int) $order->id])[$order->id] ?? null;
        }
        if (!$row) {
            return null;
        }
        $f = (new OrderFinancial())->forceFill((array) $row);

        return [
            'outcome' => $f->outcome,
            'sale' => $f->netRevenue(),
            'refunded' => round((float) $f->revenue_refunded, 2),
            // el producto con lo que costó traerlo y moverlo entre almacenes
            'product' => round($f->cogs_main + $f->cogs_upsell + $f->logistics_cost, 2),
            'product_missing' => (int) $f->cogs_missing_lines > 0,
            'product_provisional' => $f->outcome === OrderFinancial::DELIVERED && (bool) $f->cogs_is_provisional,
            // como en «Carreras» de Finanzas: la carrera y la comisión del repartidor propio
            'trips' => $f->tripsCost(),
            'trips_count' => (int) $f->delivery_trips,
            'trip_shares' => $this->tripShares((int) $order->id),
            'trips_missing' => (int) $f->delivery_missing_trips,
            // el promedio de una carrera de su ciudad, solo la carrera (sin lo de MRW o Zoom)
            'trips_missing_usd' => (int) $f->delivery_missing_trips > 0
                ? round(TripCostAverage::fill((int) $f->delivery_missing_trips, $f->city_id !== null ? (int) $f->city_id : null, TripCostAverage::tripsOnlyForPanel(now()->toDateString())), 2) : 0.0,
            'courier' => round((float) $f->courier_cost, 2),
            'courier_source' => $f->courier_cost_source,
            'commissions' => round($f->commission_seller + $f->commission_upsell + $f->commission_leader + $f->commission_other, 2),
            'result' => round($f->netRevenue() - $f->totalCost(), 2),
        ];
    }

    /** Las carreras de encomiendas en las que fue: el total del viaje y entre cuántos pedidos («$3,00 ÷ 4»). */
    private function tripShares(int $orderId): array
    {
        $trips = DB::table('agency_trips')->where('order_id', $orderId)->whereNull('voided_at')->pluck('id')->all();

        return collect(app(CourierRuns::class)->costs($trips))->unique('run')->map(fn ($c) => ['total' => $c['total'], 'orders' => $c['orders']])->values()->all();
    }
}

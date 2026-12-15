<?php

namespace App\Services\Replenishment;

use App\Constants\OrderStatus;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\Setting;
use App\Models\Warehouse;
use App\Services\Finance\CashDashboard;
use App\Services\Finance\FinancialCpa;
use App\Services\Finance\OrderEconomics;
use App\Services\Finance\PurchaseCost;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\StockStatus;
use App\Services\Meta\MetaAdsData;
use Illuminate\Support\Facades\DB;

/**
 * Arma los datos del plan de inventario (Módulo 5 de Fran, entrega 3) desde la base, para PlanEngine. No calcula el plan:
 * solo junta lo que el §2 pide consumir de los otros módulos.
 * - Órdenes: unidades entregadas por día (fecha de entrega de order_financials, Módulo 4) en el almacén de su agencia;
 *   pedidos en "Sin Stock" por ciudad; pedidos de los últimos días todavía sin madurar; efectividad madura por producto
 *   (ventana madura del Módulo 4, §34).
 * - Inventario: las cifras de StockStatus (§14) y las compras por recibir con su fecha (§16).
 * - Meta (Módulo 2): gasto de los últimos 7 días contra los 7 anteriores, compras y campañas activas, por producto + ciudad.
 * - Finanzas (Módulo 4): CPA, Target y Break-even por producto + ciudad, costo del producto y caja disponible para
 *   inventario (§84).
 * - Configuración (entrega 2): valores, estado y ciudades por producto, proveedores y rutas.
 * Las líneas viejas sin talla de un producto que tiene tallas se reparten entre sus tallas según lo que se vende de cada
 * una (decisión nuestra: las órdenes de antes de la tarea 4 no guardaban la talla).
 */
class PlanData
{
    public function __construct(
        private StockStatus $stock,
        private ReplenishmentConfig $config,
        private MetaAdsData $meta,
        private FinancialCpa $cpa,
        private CashDashboard $cash,
    ) {
    }

    public function build(float $coverage, ?string $today = null): array
    {
        $today ??= today()->toDateString();
        $transit = Warehouse::transitId();
        $lag = max(1, (int) Setting::get(OrderEconomics::SETTING_MATURITY_LAG, 4));
        $from30 = date('Y-m-d', strtotime("{$today} -30 days"));
        $yesterday = date('Y-m-d', strtotime("{$today} -1 day"));
        $daysAgo = fn (string $date) => (int) round((strtotime($today) - strtotime(substr($date, 0, 10))) / 86400);

        $cities = DB::table('cities')->pluck('name', 'id');
        $warehouses = [];
        foreach (DB::table('warehouses')->where('is_active', true)->where('id', '<>', $transit)->orderBy('id')->get(['id', 'name', 'city_id', 'user_id']) as $w) {
            $warehouses[(int) $w->id] = ['id' => (int) $w->id, 'name' => $w->name, 'city_id' => $w->city_id !== null ? (int) $w->city_id : null,
                'city' => $w->city_id !== null ? ($cities[$w->city_id] ?? null) : null];
        }
        $agencyWarehouse = DB::table('warehouses')->whereNotNull('user_id')->where('id', '<>', $transit)->orderByDesc('is_active')->orderBy('id')
            ->get(['id', 'user_id'])->unique('user_id')->pluck('id', 'user_id');

        $variants = [];
        $variantsByProduct = [];
        foreach (DB::table('product_variants')->get(['id', 'product_id', 'title', 'is_active']) as $v) {
            $variants[(int) $v->id] = ['product_id' => (int) $v->product_id, 'title' => $v->title];
            if ($v->is_active) {
                $variantsByProduct[(int) $v->product_id][] = (int) $v->id;
            }
        }

        // ---- Stock (§14) y compras por recibir con su fecha (§16) ----
        $stock = [];
        foreach ($this->stock->rows() as $r) {
            if (!isset($warehouses[$r['warehouse_id']])) {
                continue;
            }
            $stock["{$r['warehouse_id']}|{$r['product_id']}|" . (int) $r['variant_id']] = [
                'available' => $r['available'], 'reserved' => $r['reserved'], 'physical' => $r['physical'], 'review' => $r['review'],
                'in_transit' => $r['in_transit'], 'incoming' => [],
            ];
        }
        // .210: una compra con más de 7 días de atraso ya no se cuenta como si fuera a llegar (sale aparte, con aviso)
        $overdue = [];
        $pendingAt = []; // plan «.227»: las compras que sí se cuentan => el día que llegan (null = hoy)
        $lateLimit = date('Y-m-d', strtotime("{$today} -" . self::OVERDUE_DAYS . ' days'));
        foreach (InventoryPurchase::where('status', InventoryPurchase::PENDING)->get(['id', 'warehouse_id', 'product_id', 'quantity', 'expected_variants', 'expected_at']) as $pp) {
            if ($pp->expected_at !== null && $pp->expected_at->format('Y-m-d') < $lateLimit) {
                $overdue[] = ['purchase_id' => (int) $pp->id, 'product_id' => (int) $pp->product_id, 'warehouse_id' => (int) $pp->warehouse_id,
                    'quantity' => (int) $pp->quantity, 'expected_at' => $pp->expected_at->format('Y-m-d')];
                continue;
            }
            $pendingAt[(int) $pp->id] = $pp->expected_at?->format('Y-m-d');
            $split = array_map('intval', (array) ($pp->expected_variants ?? []));
            $rest = (int) $pp->quantity - array_sum($split);
            if ($rest > 0) {
                $split[0] = $rest;
            }
            foreach ($split as $vid => $qty) {
                $k = "{$pp->warehouse_id}|{$pp->product_id}|" . (int) $vid;
                $stock[$k] ??= ['available' => 0, 'reserved' => 0, 'physical' => 0, 'review' => 0, 'in_transit' => 0, 'incoming' => []];
                $stock[$k]['incoming'][] = ['qty' => $qty, 'expected_at' => $pp->expected_at?->format('Y-m-d')];
            }
        }

        // .210: los traslados aprobados que todavía no salen: ya no están libres en el origen y ya vienen al destino.
        // Plan «.227» (inventario-10; dueño, 14/12/2026: «los traslados que esperan una compra se cuentan recién cuando la
        // compra llega»): el que reparte una compra que todavía no llegó no cuenta hoy ni en el origen ni en el destino. Cuenta
        // el día que llega la compra (sin fecha, hoy, como la compra): sale de lo que le llega al origen (va en negativo) y llega
        // al destino ese día (PlanEngine le suma lo que tarda la ruta). Si no, el plan volvería a comprar para el destino lo que
        // ya le va a llegar. Con la compra cancelada o con más de 7 días de atraso, no cuenta. Recibida, como cualquiera.
        foreach (DB::table('inventory_transfer_lines as l')->join('inventory_transfers as t', 't.id', '=', 'l.transfer_id')
            ->leftJoin('inventory_purchases as pu', 'pu.id', '=', 't.purchase_id')
            ->whereIn('t.status', InventoryTransfer::NOT_DISPATCHED)
            ->get(['t.from_warehouse_id', 't.to_warehouse_id', 't.purchase_id', 'pu.status as pu_status', 'pu.expected_at as pu_expected_at',
                'l.product_id', 'l.variant_id', 'l.quantity']) as $pt) {
            $v = (int) $pt->variant_id;
            $wait = InventoryTransfers::purchaseWait($pt->purchase_id ? (int) $pt->purchase_id : null, $pt->pu_status,
                $pt->pu_expected_at !== null ? (string) $pt->pu_expected_at : null, $today);
            if ($wait !== InventoryTransfers::WAITS_NOTHING) {
                if ($wait === InventoryTransfers::WAITS_PURCHASE && array_key_exists((int) $pt->purchase_id, $pendingAt)) {
                    $at = $pendingAt[(int) $pt->purchase_id];
                    foreach ([[(int) $pt->from_warehouse_id, -(int) $pt->quantity, []], [(int) $pt->to_warehouse_id, (int) $pt->quantity, ['from_warehouse_id' => (int) $pt->from_warehouse_id]]] as [$w, $qty, $extra]) {
                        if (!isset($warehouses[$w])) {
                            continue;
                        }
                        $k = "{$w}|{$pt->product_id}|{$v}";
                        $stock[$k] ??= ['available' => 0, 'reserved' => 0, 'physical' => 0, 'review' => 0, 'in_transit' => 0, 'incoming' => []];
                        $stock[$k]['incoming'][] = ['qty' => $qty, 'expected_at' => $at] + $extra;
                    }
                }
                continue;
            }
            foreach ([[(int) $pt->from_warehouse_id, -1], [(int) $pt->to_warehouse_id, 1]] as [$w, $sign]) {
                if (!isset($warehouses[$w])) {
                    continue;
                }
                $k = "{$w}|{$pt->product_id}|{$v}";
                $stock[$k] ??= ['available' => 0, 'reserved' => 0, 'physical' => 0, 'review' => 0, 'in_transit' => 0, 'incoming' => []];
                if ($sign < 0) {
                    $stock[$k]['available'] -= (int) $pt->quantity;
                } else {
                    $stock[$k]['in_transit'] += (int) $pt->quantity;
                }
            }
        }

        // ---- Entregas por día (§22, §27): order_financials.delivered_date; .210: en el almacén de donde salió la pieza ----
        $delivered = [];
        foreach ($this->deliveredRows($from30, $yesterday, $agencyWarehouse) as [$w, $p, $v, $day, $units]) {
            if (!isset($warehouses[$w])) {
                continue;
            }
            $k = "{$w}|{$p}|{$v}";
            $ago = $daysAgo($day);
            $delivered[$k][$ago] = ($delivered[$k][$ago] ?? 0) + $units;
        }
        $delivered = $this->spreadUnsized($delivered, $variantsByProduct);

        // .210: los días sin stock (de la foto diaria): empezó el día sin nada libre (la foto del día anterior) y no entregó
        // .211: y hace cuántos días empezó con stock libre por última vez (para "se quedó sin stock recientemente")
        // Plan «.227» (inventario-1): también talla por talla, en 'stockout_by_size'
        [$stockoutDays, $lastStock, $stockoutBySize] = $this->stockoutDays($today, $delivered, $variantsByProduct);

        // Días desde la última entrega (stock muerto, §74)
        $lastDelivery = [];
        $rows = DB::table('order_financials as f')->join('orders as o', 'o.id', '=', 'f.order_id')->join('order_products as op', 'op.order_id', '=', 'o.id')
            ->where('f.outcome', 'delivered')->where('f.kind', '<>', 'return')->whereNotNull('f.delivered_date')
            ->groupBy('o.agency_id', 'o.warehouse_id', 'op.product_id', 'op.variant_id')
            ->selectRaw('o.agency_id, o.warehouse_id, op.product_id, op.variant_id, MAX(f.delivered_date) AS last_day')->get();
        foreach ($rows as $r) {
            $w = $r->agency_id !== null ? ($agencyWarehouse[$r->agency_id] ?? null) : ($r->warehouse_id !== null ? (int) $r->warehouse_id : null);
            if ($w === null) {
                continue;
            }
            $ago = $daysAgo($r->last_day);
            $k = "{$w}|{$r->product_id}|" . (int) $r->variant_id;
            $lastDelivery[$k] = isset($lastDelivery[$k]) ? min($lastDelivery[$k], $ago) : $ago;
            if (!$r->variant_id && !empty($variantsByProduct[(int) $r->product_id])) {
                foreach ($variantsByProduct[(int) $r->product_id] as $vid) {
                    $kv = "{$w}|{$r->product_id}|{$vid}";
                    $lastDelivery[$kv] = isset($lastDelivery[$kv]) ? min($lastDelivery[$kv], $ago) : $ago;
                }
            }
        }

        // ---- Sin Stock (§24): pedidos que hoy están en "Sin Stock", por ciudad y día de creación (.211: también los de hoy,
        // porque son clientes que esperan) ----
        $sinStockId = DB::table('statuses')->where('description', OrderStatus::SIN_STOCK)->value('id');
        $sinStock = [];
        if ($sinStockId) {
            $rows = DB::table('orders as o')->join('order_products as op', 'op.order_id', '=', 'o.id')
                ->where('o.status_id', $sinStockId)->whereNotNull('o.city_id')
                ->whereBetween('o.created_at', [$from30 . ' 00:00:00', $today . ' 23:59:59'])
                ->groupBy('o.city_id', 'op.product_id', 'op.variant_id', DB::raw('DATE(o.created_at)'))
                ->selectRaw('o.city_id, op.product_id, op.variant_id, DATE(o.created_at) AS day, SUM(op.quantity) AS units')->get();
            foreach ($rows as $r) {
                $k = "{$r->city_id}|{$r->product_id}|" . (int) $r->variant_id;
                $ago = $daysAgo($r->day);
                $sinStock[$k][$ago] = ($sinStock[$k][$ago] ?? 0) + (float) $r->units;
            }
            $sinStock = $this->spreadUnsized($sinStock, $variantsByProduct);
        }

        // ---- Pedidos de los últimos días (§34, §35), por producto + ciudad ----
        $recent = [];
        $rows = DB::table('orders as o')->join('order_products as op', 'op.order_id', '=', 'o.id')->whereNotNull('o.city_id')
            ->where('o.created_at', '>=', date('Y-m-d', strtotime("{$today} -{$lag} days")) . ' 00:00:00')
            ->where('o.created_at', '<=', $yesterday . ' 23:59:59')
            ->groupBy('op.product_id', 'o.city_id')->selectRaw('op.product_id, o.city_id, SUM(op.quantity) AS units')->get();
        foreach ($rows as $r) {
            $recent["{$r->product_id}|{$r->city_id}"] = (float) $r->units;
        }

        // ---- Efectividad madura (§34): entregadas / creadas en la ventana madura del Módulo 4 ----
        $matureTo = date('Y-m-d', strtotime("{$today} -{$lag} days"));
        $matureFrom = date('Y-m-d', strtotime("{$matureTo} -14 days"));
        $eff = DB::table('order_financials')->where('kind', 'normal')->whereBetween('created_date', [$matureFrom, $matureTo])
            ->whereNotNull('product_id')->groupBy('product_id')
            ->selectRaw("product_id, COUNT(*) AS created, SUM(outcome = 'delivered') AS delivered")->get()->keyBy('product_id');
        $globalCreated = (int) $eff->sum('created');
        $globalEff = $globalCreated > 0 ? (float) $eff->sum('delivered') / $globalCreated : 0.5;

        // ---- Histórico de cada producto (§29): días desde su primer pedido ----
        $firstOrder = DB::table('order_products as op')->join('orders as o', 'o.id', '=', 'op.order_id')->groupBy('op.product_id')
            ->selectRaw('op.product_id, MIN(o.created_at) AS first_at')->pluck('first_at', 'product_id');

        // ---- Configuración, proveedor preferido y costo (§17–§20, §86) ----
        $settings = DB::table('product_inventory_settings')->get()->keyBy('product_id');
        $availability = DB::table('product_city_availability')->get()->groupBy('product_id');
        $suppliers = DB::table('supplier_products as sp')->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->where('sp.is_active', true)->where('s.is_active', true)
            ->orderByDesc('sp.is_preferred')->orderBy('sp.lead_time_days')->orderBy('sp.id')
            ->get(['sp.product_id', 'sp.supplier_id', 's.name', 'sp.lead_time_days', 'sp.receiving_warehouse_id', 'sp.city_id', 'sp.expected_unit_cost_usd',
                'sp.pack_size', 'sp.pack_mix', 's.min_order_units', 's.min_order_usd']) // .212: el bulto y el mínimo
            ->groupBy('product_id');
        $lastPurchase = PurchaseCost::for();
        // .217 (dueño, 07/12/2026: "el proveedor del producto… es el último que le compré"; «el de la última compra manda»): el
        // proveedor es el de la última compra no cancelada (de un proveedor activo), con su configuración en «Proveedores» si la
        // tiene; si no, llega donde llegó esa compra y tarda lo que tardó la última que llegó. Sin compras, el configurado.
        $buys = DB::table('inventory_purchases as ip')->join('suppliers as s', 's.id', '=', 'ip.supplier_id')
            ->where('ip.status', '<>', InventoryPurchase::CANCELLED)->where('s.is_active', true)->orderBy('ip.purchased_at')->orderBy('ip.id')
            ->get(['ip.product_id', 'ip.supplier_id', 'ip.warehouse_id', 'ip.unit_cost_usd', 's.name', 's.min_order_units', 's.min_order_usd']);
        $lastBuy = $buys->keyBy('product_id');
        $tookDays = DB::table('inventory_purchases')->where('status', InventoryPurchase::RECEIVED)->whereNotNull('received_at')
            ->orderBy('received_at')->orderBy('id')->get(['product_id', 'supplier_id', 'purchased_at', 'received_at'])
            ->keyBy(fn ($r) => "{$r->product_id}|{$r->supplier_id}")
            ->map(fn ($r) => max(1, (int) ceil((strtotime((string) $r->received_at) - strtotime((string) $r->purchased_at)) / 86400)));
        // .210: el estado de Meta Ads cuenta si es más estricto; la primera compra (en testeo o nunca comprado) la decide el dueño
        $metaMode = DB::table('product_ad_settings')->pluck('mode', 'product_id');
        $testing = DB::table('product_profiles')->where('phase', 'testing')->pluck('product_id')->flip();
        $bought = DB::table('inventory_purchases')->where('status', InventoryPurchase::RECEIVED)->distinct()->pluck('product_id')->flip();
        $products = [];
        foreach (DB::table('products')->get(['id', 'title', 'showable_name']) as $p) {
            $set = $settings->get($p->id);
            $configured = $suppliers->get($p->id) ?? collect();
            $last = $lastBuy->get($p->id);
            $sup = $last ? ($configured->firstWhere('supplier_id', $last->supplier_id) ?? (object) [
                'supplier_id' => $last->supplier_id, 'name' => $last->name, 'lead_time_days' => $tookDays["{$p->id}|{$last->supplier_id}"] ?? 1,
                'receiving_warehouse_id' => null, 'city_id' => null, 'expected_unit_cost_usd' => null, 'pack_size' => null, 'pack_mix' => null,
                'min_order_units' => $last->min_order_units, 'min_order_usd' => $last->min_order_usd,
            ]) : $configured->first();
            $receiving = $sup?->receiving_warehouse_id ? (int) $sup->receiving_warehouse_id : null;
            if ($sup && !$receiving && $last && isset($warehouses[(int) $last->warehouse_id])) {
                $receiving = (int) $last->warehouse_id; // .217: donde llegó la última compra
            }
            if ($sup && !$receiving && $sup->city_id) {
                // §20: sin almacén habitual, llega a un almacén de la ciudad del proveedor
                $receiving = collect($warehouses)->firstWhere('city_id', (int) $sup->city_id)['id'] ?? null;
            }
            $cost = $sup?->expected_unit_cost_usd ?? $lastPurchase->at((int) $p->id);
            $first = $firstOrder[$p->id] ?? null;
            $e = $eff->get($p->id);
            $products[(int) $p->id] = [
                'name' => $p->showable_name ?: $p->title,
                'status' => self::strictest($set->commercial_status ?? 'active', $metaMode[$p->id] ?? null),
                'first_purchase' => isset($testing[$p->id]) || !isset($bought[$p->id]),
                'coverage_days' => $set?->coverage_days !== null && $set !== null ? (float) $set->coverage_days : null,
                'safety_days' => $set?->safety_days !== null && $set !== null ? (float) $set->safety_days : null,
                // .210: lo que está en "Sin Stock" vale lo que de verdad se entrega de ese producto (o de todos)
                'sin_stock_pct' => $set?->sin_stock_pct !== null && $set !== null ? (int) $set->sin_stock_pct
                    : (int) round(100 * ($e && $e->created >= 10 ? (float) $e->delivered / (int) $e->created : $globalEff)),
                'cities' => ($availability->get($p->id) ?? collect())->mapWithKeys(fn ($a) => [(int) $a->city_id => (bool) $a->is_available])->all(),
                'has_variants' => !empty($variantsByProduct[(int) $p->id]),
                'history_days' => $first ? max(0, $daysAgo($first)) : 0,
                'effectiveness' => $e && $e->created >= 10 ? (float) $e->delivered / (int) $e->created : null,
                'unit_cost' => $cost !== null && (float) $cost > 0 ? round((float) $cost, 4) : null,
                'supplier' => $sup ? ['id' => (int) $sup->supplier_id, 'name' => $sup->name, 'lead_time_days' => (float) $sup->lead_time_days,
                    'receiving_warehouse_id' => $receiving,
                    // .212: el bulto (con sus tallas, si son fijas) y el mínimo del proveedor
                    'pack_size' => $sup->pack_size ? (int) $sup->pack_size : null,
                    'pack_mix' => array_map('intval', (array) json_decode((string) $sup->pack_mix, true)),
                    'min_units' => $sup->min_order_units ? (int) $sup->min_order_units : null,
                    'min_usd' => $sup->min_order_usd ? (float) $sup->min_order_usd : null] : null,
            ];
        }

        // Plan «.227» (inventario-11; dueño, 14/12/2026: «cambiar el proveedor rehace el plan con bulto, mínimo y plazo del
        // nuevo»): el motor es puro y el plan guardado se recalcula con sus datos, así que van todas las opciones: cada
        // proveedor activo (nombre y mínimo), lo de «Proveedores» de cada producto con cada proveedor, lo que tardó la última
        // compra recibida de ese producto a ese proveedor y dónde llegó la última (no cancelada). PlanEngine::supplierFor las usa.
        $supplierCatalog = [];
        foreach (DB::table('suppliers')->where('is_active', true)->orderBy('id')->get(['id', 'name', 'min_order_units', 'min_order_usd']) as $s) {
            $supplierCatalog[(int) $s->id] = ['name' => $s->name, 'min_units' => $s->min_order_units ? (int) $s->min_order_units : null,
                'min_usd' => $s->min_order_usd ? (float) $s->min_order_usd : null];
        }
        $supplierOptions = [];
        foreach ($suppliers as $pid => $rows) {
            foreach ($rows as $o) {
                $supplierOptions[(int) $pid][(int) $o->supplier_id] ??= ['lead_time_days' => (float) $o->lead_time_days,
                    'receiving_warehouse_id' => $o->receiving_warehouse_id ? (int) $o->receiving_warehouse_id : null,
                    'city_id' => $o->city_id ? (int) $o->city_id : null,
                    'expected_unit_cost_usd' => $o->expected_unit_cost_usd !== null ? (float) $o->expected_unit_cost_usd : null,
                    'pack_size' => $o->pack_size ? (int) $o->pack_size : null,
                    'pack_mix' => array_map('intval', (array) json_decode((string) $o->pack_mix, true))];
            }
        }
        $lastWarehouse = $buys->keyBy(fn ($r) => "{$r->product_id}|{$r->supplier_id}")->map(fn ($r) => (int) $r->warehouse_id)->all();
        // Plan «.227» (revisión del 15/12/2026): y lo que costó por unidad la última compra (no cancelada) de ese producto a ese
        // proveedor. Sin su costo en «Proveedores», el proveedor elegido toma este, nunca el del proveedor de antes.
        $lastCost = $buys->keyBy(fn ($r) => "{$r->product_id}|{$r->supplier_id}")->filter(fn ($r) => (float) $r->unit_cost_usd > 0)
            ->map(fn ($r) => round((float) $r->unit_cost_usd, 4))->all();

        // ---- Meta (Módulo 2) por producto + ciudad (§36–§39) ----
        $meta = [];
        $split = date('Y-m-d', strtotime("{$today} -7 days"));
        foreach ($this->meta->dailySpend(date('Y-m-d', strtotime("{$today} -14 days")), $yesterday, ['product', 'city']) as $r) {
            $k = "{$r['product_id']}|{$r['city_id']}";
            $meta[$k] ??= ['spend_recent' => 0.0, 'spend_prev' => 0.0, 'purchases_recent' => 0.0, 'campaigns' => 0, 'active' => 0];
            if ($r['date'] >= $split) {
                $meta[$k]['spend_recent'] += $r['spend'];
                $meta[$k]['purchases_recent'] += (float) ($r['purchases'] ?? 0);
            } else {
                $meta[$k]['spend_prev'] += $r['spend'];
            }
        }
        $campaigns = DB::table('meta_campaigns')->whereNotNull('product_id')->whereNotNull('city_id')->groupBy('product_id', 'city_id')
            ->selectRaw("product_id, city_id, COUNT(*) AS n, SUM(effective_status = 'ACTIVE') AS active")->get();
        foreach ($campaigns as $c) {
            $k = "{$c->product_id}|{$c->city_id}";
            $meta[$k] ??= ['spend_recent' => 0.0, 'spend_prev' => 0.0, 'purchases_recent' => 0.0, 'campaigns' => 0, 'active' => 0];
            $meta[$k]['campaigns'] = (int) $c->n;
            $meta[$k]['active'] = (int) $c->active;
        }

        // ---- CPA (Módulo 4) por producto + ciudad (§40–§43) ----
        $cpa = [];
        foreach ($this->cpa->latest() as $k => $v) {
            $cpa[$k] = ['target' => $v->target !== null ? (float) $v->target : null, 'break_even' => $v->break_even !== null ? (float) $v->break_even : null,
                'meta_cpa' => $v->meta_cpa !== null ? (float) $v->meta_cpa : null];
        }

        // ---- Caja disponible para inventario (§84) ----
        try {
            $cash = (float) ($this->cash->build($today, $today)['inventory_capital_usd'] ?? 0);
        } catch (\Throwable) {
            $cash = null;
        }

        $routes = [];
        foreach (DB::table('replenishment_routes')->where('is_active', true)->get() as $r) {
            $routes[] = ['id' => (int) $r->id, 'name' => $r->name, 'lead_time_days' => (float) $r->lead_time_days,
                'stops' => DB::table('replenishment_route_stops')->where('route_id', $r->id)->orderBy('position')->pluck('warehouse_id')->map(fn ($id) => (int) $id)->all()];
        }
        $avgTrip = DB::table('inventory_transfer_trips')->whereNull('voided_at')->where('trip_date', '>=', date('Y-m-d', strtotime("{$today} -90 days")))
            ->where('unit_cost_usd', '>', 0)->avg('unit_cost_usd');

        return [
            'today' => $today,
            'coverage_days' => $coverage,
            'settings' => $this->config->settings(),
            'maturity_lag_days' => $lag,
            'warehouses' => $warehouses,
            'routes' => $routes,
            'products' => $products,
            'variants' => $variants,
            'stock' => $stock,
            'delivered' => $delivered,
            'days_since_delivery' => $lastDelivery,
            'sin_stock' => $sinStock,
            'recent_created' => $recent,
            'global_effectiveness' => round($globalEff, 4),
            'meta' => $meta,
            'cpa' => $cpa,
            'cash_available' => $cash,
            'transfer_unit_cost' => $avgTrip !== null ? round((float) $avgTrip, 4) : null,
            'stockout_days' => $stockoutDays,  // .210
            'stockout_by_size' => $stockoutBySize, // plan «.227» (inventario-1)
            'last_stock' => $lastStock,        // .211
            'overdue_purchases' => $overdue,   // .210
            // plan «.227» (inventario-11): para rehacer las cuentas con el proveedor que elija el dueño
            'supplier_catalog' => $supplierCatalog,
            'supplier_options' => $supplierOptions,
            'took_days' => $tookDays->all(),
            'last_warehouse' => $lastWarehouse,
            'last_cost' => $lastCost,
        ];
    }

    /**
     * Las unidades entregadas entre dos fechas, con la misma atribución que el plan: el almacén de la agencia de la orden y
     * las unidades sin talla repartidas entre las tallas (entrega 4: consumo real del horizonte, §97, §98).
     *
     * @return array<string, float> "almacén|producto|variante" => unidades
     */
    public function deliveredBetween(string $from, string $to): array
    {
        $transit = Warehouse::transitId();
        $agencyWarehouse = DB::table('warehouses')->whereNotNull('user_id')->where('id', '<>', $transit)->orderByDesc('is_active')->orderBy('id')
            ->get(['id', 'user_id'])->unique('user_id')->pluck('id', 'user_id');
        $variantsByProduct = [];
        foreach (DB::table('product_variants')->where('is_active', true)->get(['id', 'product_id']) as $v) {
            $variantsByProduct[(int) $v->product_id][] = (int) $v->id;
        }
        $series = [];
        foreach ($this->deliveredRows($from, $to, $agencyWarehouse) as [$w, $p, $v, , $units]) {
            if ($w === $transit) {
                continue;
            }
            $series["{$w}|{$p}|{$v}"][0] = ($series["{$w}|{$p}|{$v}"][0] ?? 0) + $units;
        }

        return array_map(fn ($days) => array_sum($days), $this->spreadUnsized($series, $variantsByProduct));
    }

    /** .210: una compra con más de estos días de atraso no se cuenta como si fuera a llegar. */
    public const OVERDUE_DAYS = 7;

    /** .210: el estado más estricto entre el de Reabastecimiento y el de Meta Ads (liquidación o abandonado: no se compra). */
    public static function strictest(string $inventory, ?string $meta): string
    {
        $order = ['active' => 0, 'paused' => 1, 'liquidation' => 2, 'discontinued' => 3];
        $fromMeta = match ($meta) { 'paused' => 'paused', 'liquidation' => 'liquidation', 'abandoned' => 'discontinued', default => 'active' };

        return ($order[$fromMeta] ?? 0) > ($order[$inventory] ?? 0) ? $fromMeta : $inventory;
    }

    /**
     * .210: lo entregado entre dos fechas, en el almacén de donde salió la pieza (lo que apartó y no devolvió la orden); la
     * orden sin movimientos (de antes de que el stock fuera por orden), en el almacén de su agencia.
     *
     * @return list<array{0:int, 1:int, 2:int, 3:string, 4:float}> [almacén, producto, talla (0 sin talla), día, unidades]
     */
    private function deliveredRows(string $from, string $to, $agencyWarehouse): array
    {
        $orders = DB::table('order_financials as f')->join('orders as o', 'o.id', '=', 'f.order_id')
            ->where('f.outcome', 'delivered')->where('f.kind', '<>', 'return')->whereBetween('f.delivered_date', [$from, $to])
            ->get(['o.id', 'o.agency_id', 'o.warehouse_id', 'f.delivered_date'])->keyBy('id');
        $out = [];
        $withMoves = [];
        $warehouse = "CASE WHEN movement_type = 'out' THEN from_warehouse_id ELSE to_warehouse_id END";
        foreach (array_chunk($orders->keys()->all(), 1000) as $chunk) {
            $moves = DB::table('inventory_movements')->where('reference_type', \App\Services\Inventory\OrderStock::REFERENCE)->whereIn('reference_id', $chunk)
                ->where('status', 'completed')->whereIn('movement_type', ['out', 'in'])
                ->groupByRaw("reference_id, {$warehouse}, product_id, variant_id")
                ->selectRaw("reference_id, {$warehouse} AS w, product_id, variant_id, SUM(CASE WHEN movement_type = 'out' THEN quantity ELSE -quantity END) AS net")->get();
            foreach ($moves as $m) {
                $withMoves[(int) $m->reference_id] = true;
                if ((float) $m->net > 0 && $m->w !== null) {
                    $out[] = [(int) $m->w, (int) $m->product_id, (int) $m->variant_id, (string) $orders[$m->reference_id]->delivered_date, (float) $m->net];
                }
            }
        }
        $rest = $orders->keys()->reject(fn ($id) => isset($withMoves[$id]))->all();
        foreach (array_chunk($rest, 1000) as $chunk) {
            foreach (DB::table('order_products')->whereIn('order_id', $chunk)->get(['order_id', 'product_id', 'variant_id', 'quantity']) as $op) {
                $o = $orders[$op->order_id];
                $w = $o->agency_id !== null ? ($agencyWarehouse[$o->agency_id] ?? null) : ($o->warehouse_id !== null ? (int) $o->warehouse_id : null);
                if ($w !== null) {
                    $out[] = [(int) $w, (int) $op->product_id, (int) $op->variant_id, (string) $o->delivered_date, (float) $op->quantity];
                }
            }
        }

        return $out;
    }

    /**
     * .210: los días sin stock de los últimos 30, por "almacén|producto" (días atrás => true): el día empezó sin nada libre
     * (la foto del día anterior en 0 o menos) y no se entregó nada. Sin foto, el día no cuenta como sin stock.
     *
     * Plan «.227» (inventario-1; dueño, 14/12/2026: «el plan cuenta los días sin stock talla por talla»): además, para los
     * productos con tallas, por "almacén|producto|talla" (sus tallas activas): un día es sin stock para una talla si la foto de
     * la noche anterior la tenía en 0 (o sin fila: desde ese plan la foto guarda las tallas en 0) y ese día no se entregó nada
     * de ella. Dos casos se miran por el producto entero (suma en 0 y nada entregado del producto): los días que solo tienen el
     * relleno (el total del producto) y las noches en que el almacén tenía piezas sin talla libres (pueden ser de cualquier
     * talla; dueño, 15/12/2026, pregunta 3 (A): se quedan así y se les pone talla en el próximo conteo). Lo de "por producto"
     * sigue igual: lo usan los productos sin tallas, la línea sin talla, la regla de los 14 días (last_stock, por producto) y
     * los planes de antes.
     *
     * @return array{0: array<string, array<int, true>>, 1: array<string, int>, 2: array<string, array<int, true>>} los días sin
     *     stock por producto, hace cuántos días tuvo stock y los días sin stock por talla
     */
    private function stockoutDays(string $today, array $delivered, array $variantsByProduct = []): array
    {
        $out = [];
        $last = [];
        $bySize = [];
        try {
            $rows = DB::table('stock_daily_snapshots')->where('snapshot_date', '>=', date('Y-m-d', strtotime("{$today} -31 days")))
                ->where('snapshot_date', '<', $today)
                ->get(['snapshot_date', 'warehouse_id', 'product_id', 'variant_id', 'source', DB::raw('COALESCE(available, stock) AS free')]);
        } catch (\Throwable $e) {
            return [[], [], []];
        }
        $soldByDay = [];
        foreach ($delivered as $k => $days) {
            [$w, $p] = explode('|', $k);
            foreach ($days as $ago => $units) {
                $soldByDay["{$w}|{$p}"][$ago] = ($soldByDay["{$w}|{$p}"][$ago] ?? 0) + $units;
            }
        }
        // Cada noche, por almacén y producto: lo libre del producto, lo libre sin talla, lo de cada talla y si es la foto de la noche
        $nights = [];
        foreach ($rows as $r) {
            $day = substr((string) $r->snapshot_date, 0, 10);
            $nk = "{$day}|{$r->warehouse_id}|{$r->product_id}";
            $nights[$nk] ??= ['day' => $day, 'w' => (int) $r->warehouse_id, 'p' => (int) $r->product_id, 'free' => 0.0, 'unsized' => 0.0, 'sizes' => [], 'night' => true];
            $nights[$nk]['free'] += (float) $r->free;
            if ((int) $r->variant_id === 0) {
                $nights[$nk]['unsized'] += (float) $r->free;
            } else {
                $nights[$nk]['sizes'][(int) $r->variant_id] = ($nights[$nk]['sizes'][(int) $r->variant_id] ?? 0) + (float) $r->free;
            }
            if ($r->source !== 'night') {
                $nights[$nk]['night'] = false;
            }
        }
        foreach ($nights as $n) {
            // La foto de la noche del día D es como empezó el día D+1
            $ago = (int) round((strtotime($today) - strtotime($n['day'])) / 86400) - 1;
            $k = "{$n['w']}|{$n['p']}";
            $productOut = $n['free'] <= 0 && $ago >= 1 && $ago <= 30 && empty($soldByDay[$k][$ago]);
            if ($n['free'] > 0) {
                $last[$k] = min($last[$k] ?? $ago, $ago);
            } elseif ($productOut) {
                $out[$k][$ago] = true;
            }
            if ($ago < 1 || $ago > 30) {
                continue;
            }
            // Plan «.227»: talla por talla (con el relleno o con piezas sin talla libres, el producto entero)
            $whole = !$n['night'] || $n['unsized'] > 0;
            foreach ($variantsByProduct[$n['p']] ?? [] as $v) {
                $sizeOut = $whole ? $productOut : ($n['sizes'][$v] ?? 0) <= 0 && empty($delivered["{$k}|{$v}"][$ago]);
                if ($sizeOut) {
                    $bySize["{$k}|{$v}"][$ago] = true;
                }
            }
        }

        return [$out, $last, $bySize];
    }

    /**
     * Las unidades sin talla de un producto que tiene tallas se reparten entre sus tallas según lo que se vende de cada una
     * (en ese almacén o ciudad; si no hay, en todo el producto; si tampoco, en partes iguales).
     *
     * @param array<string, array<int, float>> $series  "lugar|producto|variante" => [días atrás => unidades]
     */
    private function spreadUnsized(array $series, array $variantsByProduct): array
    {
        $byProduct = [];
        foreach ($series as $k => $days) {
            [$place, $p, $v] = explode('|', $k);
            if ((int) $v) {
                $byProduct[(int) $p][(int) $v] = ($byProduct[(int) $p][(int) $v] ?? 0) + array_sum($days);
            }
        }
        foreach ($series as $k => $days) {
            [$place, $p, $v] = explode('|', $k);
            $p = (int) $p;
            if ((int) $v || empty($variantsByProduct[$p])) {
                continue;
            }
            $local = [];
            foreach ($variantsByProduct[$p] as $vid) {
                $local[$vid] = array_sum($series["{$place}|{$p}|{$vid}"] ?? []);
            }
            $weights = array_sum($local) > 0 ? $local : (array_sum($byProduct[$p] ?? []) > 0 ? array_intersect_key($byProduct[$p], $local) + array_fill_keys(array_keys($local), 0) : array_fill_keys(array_keys($local), 1));
            $total = array_sum($weights);
            if ($total <= 0) {
                continue;
            }
            foreach ($weights as $vid => $wgt) {
                if ($wgt <= 0) {
                    continue;
                }
                foreach ($days as $ago => $units) {
                    $series["{$place}|{$p}|{$vid}"][$ago] = ($series["{$place}|{$p}|{$vid}"][$ago] ?? 0) + $units * $wgt / $total;
                }
            }
            unset($series[$k]);
        }

        return $series;
    }
}

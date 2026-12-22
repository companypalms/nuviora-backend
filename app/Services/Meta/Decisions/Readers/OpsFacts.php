<?php

namespace App\Services\Meta\Decisions\Readers;

use App\Constants\OrderStatus;
use App\Models\CreativeBatch;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\Setting;
use App\Models\Status;
use App\Services\Finance\FinancialCpa;
use App\Services\Inventory\CityStock;
use App\Services\Meta\Products\TestingPhase;
use App\Services\Meta\Queue\BatchAsks;
use App\Services\Meta\Queue\EditorRules;
use App\Services\Meta\Queue\QueueRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lo que necesitan las acciones de campaña (Etapa 5, paso 2b), solo lectura, desde nuestra base:
 * - de cada campaña: el gasto y las compras por día, el historial de su presupuesto y estado (la foto que guarda la
 *   sincronización desde la v.33), los anuncios que se apagaron o entraron (las intervenciones del dueño) y los
 *   mínimos de gasto de sus ad sets;
 * - de cada producto: el stock en cada ciudad (y por talla), cuánto vende por día, si se vende en esa ciudad, su precio,
 *   si el precio cambió hace poco y la versión del CPA de finanzas (para el precio mínimo).
 * - `.137`: lo que viene en camino a cada ciudad (traslados y compras por recibir) y la fase del producto (En testeo o no).
 */
class OpsFacts
{
    /** `.117`: las misiones de prender una ciudad que el dueño descartó (su clave => la fecha). */
    public const DISMISSED = 'meta_dismissed_missions';

    /** `.101`: los pedidos que esperan stock se cuentan desde hace 14 días (los de hace meses ya no se van a entregar). */
    public const WAITING_DAYS = 14;

    public function __construct(private CityStock $stock = new CityStock())
    {
    }

    /**
     * @param string[] $campaignIds
     * @return array{history_since: ?string, today: string, yesterday: string, campaigns: array<string, array>}
     */
    public function campaigns(array $campaignIds): array
    {
        $tz = config('app.timezone');
        $today = now($tz)->toDateString();
        $yesterday = now($tz)->subDay()->toDateString();
        $out = ['history_since' => null, 'today' => $today, 'yesterday' => $yesterday, 'campaigns' => []];
        $campaignIds = array_values(array_unique(array_map('strval', $campaignIds)));
        if (!$campaignIds) {
            return $out;
        }
        $first = DB::table('meta_entity_snapshots')->min('recorded_at');
        $out['history_since'] = $first ? Carbon::parse($first)->setTimezone($tz)->toDateString() : null;
        $from = now($tz)->subDays(40)->toDateString();

        // .233 (meta-ads-3): el pedido urgente de la escalera que quedó anotado de verdad (o por qué no se pudo pedir)
        $asks = BatchAsks::open($campaignIds);
        foreach ($campaignIds as $id) {
            $out['campaigns'][$id] = ['daily' => [], 'budget_events' => [], 'status_events' => [], 'ad_pauses' => [], 'new_ads' => [], 'mins' => 0.0,
                'ask' => $asks[$id] ?? null];
        }
        $daily = DB::table('meta_insights_daily')->where('level', 'campaign')->whereIn('meta_id', $campaignIds)->where('date', '>=', $from)
            ->get(['meta_id', 'date', 'spend', 'purchases']);
        foreach ($daily as $r) {
            $out['campaigns'][(string) $r->meta_id]['daily'][substr((string) $r->date, 0, 10)] = ['spend' => (float) $r->spend, 'purchases' => (float) ($r->purchases ?? 0)];
        }

        // Presupuesto y estado de cada campaña: cada foto contra la anterior
        $snaps = DB::table('meta_entity_snapshots')->where('level', 'campaign')->whereIn('meta_id', $campaignIds)
            ->orderBy('recorded_at')->orderBy('id')->get(['meta_id', 'daily_budget', 'status', 'effective_status', 'recorded_at'])->groupBy('meta_id');
        foreach ($snaps as $id => $rows) {
            $prev = null;
            foreach ($rows as $r) {
                $at = Carbon::parse($r->recorded_at)->setTimezone($tz);
                if ($prev && $r->daily_budget !== null && $prev->daily_budget !== null && abs((float) $r->daily_budget - (float) $prev->daily_budget) >= 0.01) {
                    $out['campaigns'][(string) $id]['budget_events'][] = ['at' => $at->toDateTimeString(), 'date' => $at->toDateString(),
                        'from' => (float) $prev->daily_budget, 'to' => (float) $r->daily_budget];
                }
                if ($prev && $r->effective_status !== $prev->effective_status) {
                    $out['campaigns'][(string) $id]['status_events'][] = ['at' => $at->toDateTimeString(), 'date' => $at->toDateString(),
                        'from' => $prev->effective_status, 'to' => $r->effective_status, 'budget' => $r->daily_budget !== null ? (float) $r->daily_budget : null];
                }
                $prev = $r;
            }
        }

        // Anuncios apagados (ACTIVE → otro estado) y anuncios nuevos, por campaña
        $ads = DB::table('meta_ads')->whereIn('campaign_meta_id', $campaignIds)->get(['meta_id', 'campaign_meta_id', 'created_time']);
        $campaignOfAd = $ads->pluck('campaign_meta_id', 'meta_id')->map(fn ($v) => (string) $v)->all();
        foreach ($ads as $a) {
            if ($a->created_time && $a->created_time >= $from) {
                $out['campaigns'][(string) $a->campaign_meta_id]['new_ads'][] = Carbon::parse($a->created_time)->setTimezone($tz)->toDateString();
            }
        }
        $adSnaps = $ads->isEmpty() ? collect() : DB::table('meta_entity_snapshots')->where('level', 'ad')
            ->whereIn('meta_id', array_map('strval', array_keys($campaignOfAd)))->orderBy('recorded_at')->orderBy('id')
            ->get(['meta_id', 'status', 'recorded_at'])->groupBy('meta_id');
        foreach ($adSnaps as $adId => $rows) {
            $prev = null;
            foreach ($rows as $r) {
                if ($prev && $prev->status === 'ACTIVE' && $r->status !== 'ACTIVE') {
                    $out['campaigns'][$campaignOfAd[(string) $adId]]['ad_pauses'][] = Carbon::parse($r->recorded_at)->setTimezone($tz)->toDateString();
                }
                $prev = $r;
            }
        }

        // Los mínimos de gasto de los ad sets activos (CBO), en la moneda de la cuenta
        foreach (DB::table('meta_adsets')->whereIn('campaign_meta_id', $campaignIds)->where('effective_status', 'ACTIVE')->whereNull('missing_since')
            ->get(['campaign_meta_id', 'meta']) as $s) {
            $meta = json_decode((string) $s->meta, true) ?: [];
            if (isset($meta['daily_min_spend_target']) && is_numeric($meta['daily_min_spend_target'])) {
                $out['campaigns'][(string) $s->campaign_meta_id]['mins'] += (float) $meta['daily_min_spend_target'] / 100;
            }
        }

        return $out;
    }

    /**
     * @param int[] $productIds
     * @param int[] $cityIds
     * @return array<int, array> por producto: price, price_change, cities (stock, ventas por día, disponible), versions
     */
    public function products(array $productIds, array $cityIds): array
    {
        $out = [];
        if (!$productIds) {
            return $out;
        }
        $tz = config('app.timezone');
        $prices = DB::table('products')->whereIn('id', $productIds)->pluck('price', 'id');
        $versions = app(FinancialCpa::class)->latest();
        $unavailable = DB::table('product_city_availability')->whereIn('product_id', $productIds)->where('is_available', false)
            ->get(['product_id', 'city_id'])->map(fn ($r) => "{$r->product_id}|{$r->city_id}")->all();
        // Paso 4a: la banca (aprobados sin testear) y los que están listos para lanzar
        $bank = DB::table('creative_batches')->whereIn('product_id', $productIds)->whereIn('status', QueueRules::BANK)->whereNotNull('number')
            ->orderBy('position')->orderBy('number')->get(['id', 'product_id', 'number', 'status', 'testing_round', 'angle_code'])->groupBy('product_id');
        // .89: sus nombres exactos en Meta (el ad set "B0110 POSP" y sus anuncios "C0457 POSP"…)
        $pieces = DB::table('creative_batch_pieces')->whereIn('creative_batch_id', $bank->flatten()->pluck('id')->all() ?: [0])->whereNotNull('number')
            ->orderBy('position')->get(['creative_batch_id', 'number'])->groupBy('creative_batch_id');
        // .87: los que ya salieron en Meta (en test o testeados): siguen en banca para las ciudades donde no salieron
        $launched = DB::table('creative_batches')->whereIn('product_id', $productIds)->whereIn('status', ['testing', 'tested'])->whereNotNull('number')
            ->orderBy('number')->get(['product_id', 'number'])->groupBy('product_id');
        $since = now($tz)->subDays(7)->toDateString();
        $sales = DB::table('order_financials')->where('kind', 'normal')->where('created_date', '>=', $since)->whereIn('product_id', $productIds)
            ->groupBy('product_id', 'city_id')->selectRaw('product_id, city_id, COUNT(*) n, SUM(units_main) units')->get()
            ->mapWithKeys(fn ($r) => ["{$r->product_id}|{$r->city_id}" => ['orders' => (int) $r->n, 'units' => (float) $r->units]]);
        $warehouses = $this->stock->warehousesByCity();
        // .174: la zona "Resto de Venezuela" tiene el stock de las ciudades de donde salen las encomiendas (dueño, 22/12/2026: pueden
        // ser varias, «de donde haya»)
        if (($zone = \App\Services\Orders\CourierZone::id()) !== null) {
            $warehouses = \App\Services\Orders\CourierZone::withWarehouses($warehouses, $zone, \App\Services\Orders\CourierZone::originIds());
        }
        // .101: los pedidos que esperan stock ("Sin Stock") de los últimos 14 días, por producto y ciudad, y desde cuándo
        $waiting = DB::table('order_financials')->where('kind', 'normal')->whereIn('product_id', $productIds)
            ->where('status_id', (int) Status::where('description', OrderStatus::SIN_STOCK)->value('id'))
            ->where('created_date', '>=', now($tz)->subDays(self::WAITING_DAYS - 1)->toDateString())
            ->groupBy('product_id', 'city_id')->selectRaw('product_id, city_id, COUNT(*) n, MIN(created_date) since')->get()
            ->mapWithKeys(fn ($r) => ["{$r->product_id}|{$r->city_id}" => ['orders' => (int) $r->n, 'since' => substr((string) $r->since, 0, 10)]]);

        // .116: las iteraciones ya testeadas de cada creativo, para no seguir iterando lo que ya perdió
        // .117: las misiones que el dueño descartó con "No estoy de acuerdo": no se vuelven a sugerir
        $dismissed = (array) Setting::get(self::DISMISSED, []);
        // .137: lo que viene en camino a cada ciudad y si el producto está En testeo (se testea sin mercancía, .89)
        $incoming = $this->incoming($productIds, $warehouses);
        $phases = DB::table('product_profiles')->whereIn('product_id', $productIds)->pluck('phase', 'product_id');
        // .140: un cambio de precio de las últimas 2 semanas o que todavía se mide (Historial de cambios): no se recomienda otro
        $priceMeasuring = DB::table('meta_changes')->where('kind', 'price')->whereIn('product_id', $productIds)
            ->where(fn ($q) => $q->where('result', 'measuring')->orWhere('date', '>=', now($tz)->subDays(14)->toDateString()))
            ->pluck('product_id')->map(fn ($v) => (int) $v)->all();
        $iterations = CreativeBatch::whereIn('product_id', $productIds)->where('status', 'tested')->where('kind', 'iteration')->whereNotNull('reference_creative_id')->whereNotNull('tested_at')
            ->get(['id', 'product_id', 'number', 'status', 'reference_creative_id', 'result', 'tested_at'])->groupBy('product_id');

        foreach ($productIds as $pid) {
            $cities = [];
            $form = null;
            foreach ($cityIds as $cid) {
                $rows = $this->stock->forWarehouses($warehouses[$cid] ?? [], [$pid]);
                $row = $rows[0] ?? null;
                // Nunca «Agotado» (dueño, 22/12/2026): una ciudad sin stock puede estar vendiendo por encomienda desde otra; y al Resto
                // de Venezuela solo se le manda si un mismo almacén alcanza, no la suma de varios. Lo dice el formulario (formNow)
                $stock = (int) ($row['total'] ?? 0);
                if ($stock <= 0 || $cid === $zone) {
                    $form ??= self::formNow((int) $pid);
                    $stock = $cid === $zone && $form['on'] && !$form['ships'] ? 0 : $stock;
                }
                $sold = $sales["{$pid}|{$cid}"] ?? ['orders' => 0, 'units' => 0.0];
                $perDay = $sold['units'] / 7;
                $cities[$cid] = [
                    'available' => !in_array("{$pid}|{$cid}", $unavailable, true),
                    'stock' => $stock,
                    'units_per_day' => round($perDay, 2),
                    'days_of_stock' => $perDay > 0 ? round($stock / $perDay, 1) : null,
                    'sizes_out' => array_values(array_map(fn ($v) => $v['title'], array_filter($row['variants'] ?? [], fn ($v) => $v['available'] <= 0))),
                    'waiting' => $waiting["{$pid}|{$cid}"] ?? null,
                    'incoming' => $incoming["{$pid}|{$cid}"] ?? null,
                    'version' => $versions["{$pid}|{$cid}"] ?? null,
                ] + ($stock <= 0 && $cid !== $zone && $form['ships'] && in_array((int) $cid, $form['cities'], true) ? ['ships_from_other' => true] : []);
            }
            $out[$pid] = ['price' => isset($prices[$pid]) ? (float) $prices[$pid] : null, 'price_change' => $this->priceChange($pid),
                'cities' => $cities, 'version' => $versions["{$pid}|"] ?? null, 'phase' => (string) ($phases[$pid] ?? 'iterate'),
                'price_measuring' => in_array((int) $pid, $priceMeasuring, true),
                // .116: los ángulos de la ficha, lo que decidió el dueño y las iteraciones de cada creativo
                'angles' => TestingPhase::profileAngles((int) $pid),
                'dismissed' => $dismissed,
                'iterations' => self::iterations($iterations[$pid] ?? collect()),
                'bank' => ['codes' => ($bank[$pid] ?? collect())->map(fn ($b) => QueueRules::batchCode((int) $b->number))->values()->all(),
                    // .89: los del testeo se lanzan juntos ("Lanza el testeo"), no sueltos como reserva de una ciudad
                    'ready' => ($bank[$pid] ?? collect())->filter(fn ($b) => $b->status === 'bank' && $b->testing_round === null)
                        ->map(fn ($b) => QueueRules::batchCode((int) $b->number))->values()->all(),
                    'launched' => ($launched[$pid] ?? collect())->map(fn ($b) => QueueRules::batchCode((int) $b->number))->values()->all(),
                    'names' => ($bank[$pid] ?? collect())->mapWithKeys(fn ($b) => [QueueRules::batchCode((int) $b->number) => \App\Services\Meta\Naming::batch((int) $b->number,
                        $b->angle_code, ($pieces[$b->id] ?? collect())->pluck('number')->all())])->all()]];
        }

        return $out;
    }

    /**
     * Nunca «Agotado»: lo que el formulario de la tienda ofrece ahora de ese producto (StorefrontCatalog::stockNow, la misma cuenta):
     * si alguna ciudad puede mandarlo por encomienda (ships) y las ciudades con delivery donde no hay nada. on: false si no aplica (no
     * está en el formulario, está «En testeo», el interruptor está apagado o falló): todo como antes.
     *
     * @return array{on: bool, ships: bool, cities: list<int>}
     */
    private static function formNow(int $productId): array
    {
        $now = rescue(function () use ($productId) {
            $product = \App\Models\Product::find($productId);
            $catalog = app(\App\Services\Storefront\StorefrontCatalog::class);

            return $product && $catalog->enabledFor($product) ? $catalog->stockNow($product) : null;
        }, null, false);

        return ['on' => $now !== null, 'ships' => ($now['courier'] ?? null) !== null, 'cities' => array_map(fn ($c) => (int) $c['id'], array_values(array_filter($now['cities'] ?? [], fn ($c) => (int) $c['stock']['all'] <= 0)))];
    }

    /**
     * `.139`: la muestra con la que se juzga cada producto (ProductWorth). Sus pedidos maduros (como el C: hasta hace
     * maturity_lag + 1 días), sin cambios ni devoluciones y sin los que esperaron stock (los que están en "Sin Stock" o
     * estuvieron más de 12 horas: "no se pueden tomar en cuenta los tiempos que han estado sin stock"). Los de los últimos
     * worth_min_days días; si son menos de worth_full_orders, los más nuevos hasta juntarlos, como mucho de worth_max_days días.
     *
     * @param int[] $productIds
     * @return array<int, array{orders: int, delivered: int, since: ?string, to: string, left_out: int, cities: list<array{city_id: ?int, city: ?string, orders: int, delivered: int}>}>
     */
    public function worth(array $productIds, array $s): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if (!$productIds) {
            return [];
        }
        [$from, $to] = FinancialCpa::window(now(config('app.timezone')), (int) $s['worth_max_days']);
        $recent = $to->copy()->subDays(max(1, (int) $s['worth_min_days']) - 1)->toDateString();
        $sinStock = (int) Status::where('description', OrderStatus::SIN_STOCK)->value('id');
        $rows = DB::table('order_financials')->where('kind', 'normal')->whereIn('product_id', $productIds)
            ->whereBetween('created_date', [$from->toDateString(), $to->toDateString()])
            ->orderByDesc('created_date')->orderByDesc('order_id')->get(['order_id', 'product_id', 'city_id', 'created_date', 'outcome', 'status_id']);
        $long = array_flip(FinancialCpa::stockoutOrderIds($rows->pluck('order_id')->map(fn ($v) => (int) $v)->all(), $sinStock));
        $names = DB::table('cities')->pluck('name', 'id');
        $out = [];
        foreach ($rows->groupBy('product_id') as $pid => $all) {
            $ok = $all->filter(fn ($r) => (int) $r->status_id !== $sinStock && !isset($long[(int) $r->order_id]))->values();
            $sample = $ok->filter(fn ($r) => substr((string) $r->created_date, 0, 10) >= $recent);
            if ($sample->count() < (int) $s['worth_full_orders']) {
                $sample = $ok->take((int) $s['worth_full_orders']);
            }
            $out[(int) $pid] = ['orders' => $sample->count(), 'delivered' => $sample->where('outcome', 'delivered')->count(),
                'since' => $sample->isEmpty() ? null : substr((string) $sample->last()->created_date, 0, 10), 'to' => $to->toDateString(),
                'left_out' => $all->count() - $ok->count(),
                'cities' => $sample->groupBy(fn ($r) => (int) $r->city_id)->map(fn ($rs, $cid) => ['city_id' => $cid ?: null, 'city' => $names[$cid] ?? null, 'orders' => $rs->count(),
                    'delivered' => $rs->where('outcome', 'delivered')->count()])->sortByDesc('orders')->values()->all()];
        }

        return $out;
    }

    /**
     * `.137`: lo que viene en camino a cada ciudad, por producto: los traslados en tránsito hacia sus agencias y las compras
     * al proveedor por recibir (con la fecha más próxima). Como en StockStatus.
     *
     * @param array<int, int[]> $warehouses ciudad => almacenes de sus agencias
     * @return array<string, array{transit: int, purchase: int, at: ?string}> por "producto|ciudad"
     */
    private function incoming(array $productIds, array $warehouses): array
    {
        $citiesOf = [];
        foreach ($warehouses as $cid => $ids) {
            foreach ($ids as $w) {
                $citiesOf[$w][] = $cid;
            }
        }
        if ($citiesOf === []) {
            return [];
        }
        $out = [];
        $add = function (int $pid, int $w, int $qty, string $kind, ?string $at = null) use (&$out, $citiesOf) {
            foreach ($qty > 0 ? $citiesOf[$w] ?? [] : [] as $cid) {
                $key = "{$pid}|{$cid}";
                $out[$key] ??= ['transit' => 0, 'purchase' => 0, 'at' => null];
                $out[$key][$kind] += $qty;
                if ($at && ($out[$key]['at'] === null || $at < $out[$key]['at'])) {
                    $out[$key]['at'] = $at;
                }
            }
        };
        $transit = DB::table('inventory_transfer_lines as l')->join('inventory_transfers as t', 't.id', '=', 'l.transfer_id')
            ->where('t.status', InventoryTransfer::IN_TRANSIT)->whereIn('l.product_id', $productIds)->whereIn('t.to_warehouse_id', array_keys($citiesOf))
            ->groupBy('t.to_warehouse_id', 'l.product_id')->selectRaw('t.to_warehouse_id w, l.product_id p, SUM(l.quantity) q')->get();
        foreach ($transit as $r) {
            $add((int) $r->p, (int) $r->w, (int) $r->q, 'transit');
        }
        $pending = InventoryPurchase::where('status', InventoryPurchase::PENDING)->whereIn('product_id', $productIds)->whereIn('warehouse_id', array_keys($citiesOf))
            ->get(['product_id', 'warehouse_id', 'quantity', 'expected_at']);
        foreach ($pending as $p) {
            $add((int) $p->product_id, (int) $p->warehouse_id, (int) $p->quantity, 'purchase', $p->expected_at?->format('Y-m-d'));
        }

        return $out;
    }

    /** `.116`: por creativo, sus iteraciones con su resultado (para AngleRest). */
    private static function iterations($batches): array
    {
        $out = [];
        foreach ($batches as $b) {
            $date = $b->tested_at->setTimezone(config('app.timezone'))->toDateString();
            $out[(int) $b->reference_creative_id][] = ['code' => (string) $b->code(), 'launched' => $date, 'ended' => $date,
                'outcome' => ['Ganó' => 'won', 'Perdió' => 'lost'][EditorRules::result('tested', array_values($b->result['verdicts'] ?? []))] ?? 'tie'];
        }

        return $out;
    }

    /** ¿Cambió el precio hace poco? El precio por unidad de los pedidos de los últimos 3 días contra los 14 anteriores. */
    private function priceChange(int $productId): ?array
    {
        $tz = config('app.timezone');
        // El precio más repetido en las líneas de los pedidos al crearse (finanzas solo anota lo cobrado al entregar), sin
        // los upsells; no el promedio: las promociones lo moverían sin que cambie el precio
        $common = function (string $from, string $to) use ($productId, $tz): ?array {
            $rows = DB::table('order_products as op')->join('orders as o', 'o.id', '=', 'op.order_id')
                ->where('op.product_id', $productId)->where(fn ($q) => $q->whereNull('op.is_upsell')->orWhere('op.is_upsell', false))
                ->where('op.price', '>', 0)
                ->whereBetween('o.created_at', [Carbon::parse($from, $tz)->startOfDay(), Carbon::parse($to, $tz)->endOfDay()])
                ->selectRaw('ROUND(op.price, 2) p, COUNT(*) n')->groupBy('p')->orderByDesc('n')->get();
            $total = (int) $rows->sum('n');

            return $total >= 5 && $rows->isNotEmpty() ? ['price' => (float) $rows->first()->p, 'orders' => $total] : null;
        };
        $recent = $common(now($tz)->subDays(3)->toDateString(), now($tz)->subDay()->toDateString());
        $before = $common(now($tz)->subDays(17)->toDateString(), now($tz)->subDays(4)->toDateString());
        if (!$recent || !$before) {
            return null;
        }

        return abs($recent['price'] - $before['price']) >= 1 ? ['from' => $before['price'], 'to' => $recent['price']] : null;
    }
}

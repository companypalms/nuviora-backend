<?php

namespace App\Services\Replenishment;

use App\Models\InventoryAuditLog;
use App\Models\InventoryTransfer;
use App\Models\ProductCityAvailability;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Finance\InventoryPurchases;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\StockStatus;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aprobar un plan de inventario (Módulo 5 de Fran, entrega 4; §21, §58, §59, §86, §89–§92, §122).
 * - El Admin aprueba todo o en parte: cambia cantidades, quita movimientos, cambia origen o destino (§89). Se guarda lo
 *   aprobado junto a lo recomendado.
 * - Cada compra aprobada se vuelve una compra "por recibir" (entrega 1): proveedor, cantidad, almacén de recepción y costo
 *   que el Admin confirma o cambia (§21, §86, §90). No se le manda nada al proveedor.
 * - Cada traslado aprobado se vuelve un traslado "Pendiente" (§92), agrupado por origen y destino. Los que reparten lo
 *   comprado quedan atados a su compra y no pueden salir hasta que se reciba (§58, §59).
 * - Un plan se aprueba una sola vez.
 * - .209 (dueño, 05/12/2026, «apruebo»): solo el último plan y solo dentro de las 24 horas (PlanService::state). Al aprobar
 *   se revisa que cada origen tenga las piezas (lo disponible menos lo que ya está en traslados que no salen; desde la
 *   .235, sin los que esperan una compra que todavía no llegó: esas piezas salen de la compra). Si el dueño baja una
 *   compra, los traslados que la reparten bajan en la misma proporción (cada destino, también el que recibe, pierde su
 *   parte).
 * - Ajuste del dueño 1 (15/12/2026, la (B) de la pregunta 1): sin proveedor, los traslados que reparten la compra desde su
 *   «Llega a» no bajan a 0: quedan «por armar» (to_build_qty) y se crean solos cuando el dueño registra la compra
 *   (ToGetTransfers). Con el interruptor apagado, como antes (.217).
 */
class PlanApproval
{
    public function __construct(private InventoryPurchases $purchases, private InventoryTransfers $transfers)
    {
    }

    /**
     * @param array<int, array{id:int, qty:int, supplier_id?:?int, receiving_warehouse_id?:?int, unit_cost_usd?:?float, expected_at?:?string}> $purchaseInput
     * @param array<int, array{id:int, qty:int, from_warehouse_id?:?int, to_warehouse_id?:?int}> $transferInput
     */
    public function approve(int $forecastId, array $purchaseInput, array $transferInput): array
    {
        return DB::transaction(function () use ($forecastId, $purchaseInput, $transferInput) {
            $forecast = DB::table('inventory_forecasts')->where('id', $forecastId)->lockForUpdate()->first();
            abort_if(!$forecast, 404);
            if ($forecast->approved_at) {
                throw ValidationException::withMessages(['plan' => 'Este plan ya está aprobado. Genera uno nuevo si quieres otro.']);
            }
            // .209: solo vale el último plan, y solo un día
            $state = PlanService::state($forecast);
            if ($state !== 'live') {
                throw ValidationException::withMessages(['plan' => 'Este plan ya no vale (' . mb_strtolower(PlanService::STATE_TEXT[$state]) . '): genera uno nuevo.']);
            }
            $purchaseIn = collect($purchaseInput)->keyBy('id');
            $transferIn = collect($transferInput)->keyBy('id');
            $recPurchases = DB::table('forecast_purchase_recommendations')->where('forecast_id', $forecastId)->orderBy('id')->get();
            $recTransfers = DB::table('forecast_transfer_recommendations')->where('forecast_id', $forecastId)->orderBy('id')->get();
            $transit = Warehouse::transitId();
            $active = Warehouse::where('is_active', true)->where('id', '<>', $transit)->pluck('city_id', 'id');
            $note = "Plan de inventario #{$forecastId}";
            $summary = ['purchases' => [], 'transfers' => []];
            // 24/12/2026: el día del pedido, un proveedor que tarda 1 día o menos (también el que no tiene plazo puesto) entrega
            // hoy mismo: se le pregunta a qué hora la lleva. La mercancía tiene que dormir en el almacén antes del viaje
            $today = SupplierAnswers::ready() && app(TripDays::class)->tripToOrderOn(now()->toDateString()) !== null;

            // ---- Compras (§90). .212: una compra por recibir por producto, con todas sus tallas, y un pedido por proveedor ----
            $createdBySku = []; // "producto|variante" => [purchase_id, receiving]
            $wanted = [];       // "proveedor|producto|almacén|fecha" => lo aprobado de cada talla
            $toGetBySku = [];   // ajuste del dueño (15/12/2026): "producto|variante" => lo aprobado sin proveedor y dónde llega
            foreach ($recPurchases as $rec) {
                $in = $purchaseIn->get($rec->id);
                $qty = max(0, (int) ($in['qty'] ?? 0));
                $supplierId = (int) ($in['supplier_id'] ?? $rec->supplier_id ?? 0) ?: null;
                $receiving = (int) ($in['receiving_warehouse_id'] ?? $rec->receiving_warehouse_id ?? 0) ?: null;
                $cost = isset($in['unit_cost_usd']) && $in['unit_cost_usd'] !== null && $in['unit_cost_usd'] !== '' ? (float) $in['unit_cost_usd'] : ($rec->unit_cost_usd !== null ? (float) $rec->unit_cost_usd : null);
                $expected = null;
                if ($qty > 0 && !$supplierId) {
                    // .217 (dueño, 07/12/2026): sin proveedor no se frena el plan: queda «Por conseguir» (en «Pedidos») hasta que el
                    // dueño registre la compra; los traslados que la reparten bajan a 0 (abajo) y los calcula el próximo plan
                    $summary['to_get'][] = ['product_id' => (int) $rec->product_id, 'variant_id' => $rec->variant_id ? (int) $rec->variant_id : null, 'qty' => $qty];
                    $toGetBySku["{$rec->product_id}|" . (int) $rec->variant_id] = ['qty' => $qty, 'recommended' => (int) $rec->recommended_qty, 'receiving' => $receiving];
                } elseif ($qty > 0) {
                    $label = DB::table('products')->where('id', $rec->product_id)->value('title');
                    if (!Supplier::whereKey($supplierId)->exists()) {
                        throw ValidationException::withMessages(["purchases.{$rec->id}" => "Elige el proveedor de {$label}."]);
                    }
                    if (!$receiving || !$active->has($receiving)) { // .209: has, no isset (un almacén sin ciudad también vale)
                        throw ValidationException::withMessages(["purchases.{$rec->id}" => "Elige en qué almacén se recibe {$label}."]);
                    }
                    if ($cost === null || $cost <= 0) {
                        throw ValidationException::withMessages(["purchases.{$rec->id}" => "Escribe el costo por unidad de {$label} (§86)."]);
                    }
                    // .217: con el proveedor del plan, lo que tarda según el plan (también lo que tardó la última compra); con otro, el configurado
                    $planLead = (int) $supplierId === (int) $rec->supplier_id ? (json_decode((string) $rec->detail, true)['lead_time_days'] ?? null) : null;
                    $lead = (float) ($planLead ?? DB::table('supplier_products')->where('supplier_id', $supplierId)->where('product_id', $rec->product_id)->value('lead_time_days') ?? 1);
                    $expected = $in['expected_at'] ?? now()->addDays($today && $lead <= 1 ? 0 : max(0, (int) ceil($lead)))->toDateString();
                    $wanted["{$supplierId}|{$rec->product_id}|{$receiving}|{$expected}"][] = ['rec' => $rec, 'qty' => $qty, 'cost' => $cost];
                }
                DB::table('forecast_purchase_recommendations')->where('id', $rec->id)->update([
                    'approved_qty' => $qty, 'approved_supplier_id' => $supplierId, 'approved_receiving_warehouse_id' => $receiving,
                    'approved_unit_cost_usd' => $cost, 'approved_expected_at' => $expected, 'inventory_purchase_id' => null, 'updated_at' => now(),
                ]);
                $summary['purchases'][] = ['product_id' => $rec->product_id, 'variant_id' => $rec->variant_id, 'recommended' => $rec->recommended_qty, 'approved' => $qty];
            }
            $batches = []; // proveedor => el pedido
            foreach ($wanted as $gk => $items) {
                [$supplierId, $productId, $receiving, $expected] = explode('|', $gk);
                $batches[$supplierId] ??= ['id' => DB::table('purchase_batches')->insertGetId(['supplier_id' => (int) $supplierId, 'forecast_id' => $forecastId,
                    'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now()]), 'units' => 0, 'usd' => 0.0, 'expected' => $expected];
                $qty = array_sum(array_column($items, 'qty'));
                $total = array_sum(array_map(fn ($it) => $it['qty'] * $it['cost'], $items));
                $variants = [];
                foreach ($items as $it) {
                    if ($it['rec']->variant_id) {
                        $variants[(int) $it['rec']->variant_id] = ($variants[(int) $it['rec']->variant_id] ?? 0) + $it['qty'];
                    }
                }
                $purchase = $this->purchases->createPending([
                    'supplier_id' => (int) $supplierId, 'product_id' => (int) $productId, 'warehouse_id' => (int) $receiving, 'quantity' => $qty,
                    'variants' => $variants ?: null, 'total_amount' => round($total, 2), 'currency' => 'USD', 'expected_at' => $expected, 'notes' => $note,
                    // ajuste del 15/12/2026: la compra que nace del plan no arma los traslados de «Por conseguir» de otro plan
                    InventoryPurchases::FROM_PLAN => true,
                ]);
                DB::table('inventory_purchases')->where('id', $purchase->id)->update(['purchase_batch_id' => $batches[$supplierId]['id']]);
                DB::table('forecast_purchase_recommendations')->whereIn('id', array_map(fn ($it) => $it['rec']->id, $items))->update(['inventory_purchase_id' => $purchase->id]);
                foreach ($items as $it) {
                    $createdBySku["{$productId}|" . (int) $it['rec']->variant_id] = ['id' => $purchase->id, 'receiving' => (int) $receiving, 'qty' => $it['qty'],
                        'recommended' => (int) $it['rec']->recommended_qty];
                }
                $batches[$supplierId]['units'] += $qty;
                $batches[$supplierId]['usd'] += $total;
                $batches[$supplierId]['expected'] = max($batches[$supplierId]['expected'], $expected);
            }
            foreach ($batches as $b) {
                DB::table('purchase_batches')->where('id', $b['id'])->update(['total_units' => $b['units'], 'total_usd' => round($b['usd'], 2), 'expected_at' => $b['expected']]
                    + SupplierAnswers::tripColumn((string) $b['expected']));
            }
            $summary['batches'] = array_values(array_column($batches, 'id'));

            // ---- Traslados (§92): agrupados por origen, destino y compra de la que dependen ----
            $groups = [];
            $problems = [];
            $used = [];
            $summary['adjusted'] = [];
            $toBuildOn = ToGetTransfers::on();
            foreach ($recTransfers as $rec) {
                $in = $transferIn->get($rec->id);
                $qty = max(0, (int) ($in['qty'] ?? 0));
                // Ajuste del dueño 1 (15/12/2026): el traslado que reparte una compra «Por conseguir» desde su «Llega a» no se
                // crea ahora (no hay compra todavía): queda «por armar» con lo aprobado (bajado como en la .209 si se aprobó
                // comprar menos de lo recomendado) y se crea solo al registrar la compra (ToGetTransfers). Apagado: baja a 0 (.217)
                $toBuild = null;
                $toGet = $toGetBySku["{$rec->product_id}|" . (int) $rec->variant_id] ?? null;
                if ($rec->depends_on_purchase && $qty > 0 && $toGet !== null && $toBuildOn) {
                    $from = (int) ($in['from_warehouse_id'] ?? $rec->from_warehouse_id);
                    $to = (int) ($in['to_warehouse_id'] ?? $rec->to_warehouse_id);
                    $build = $toGet['recommended'] > 0 && $toGet['qty'] < $toGet['recommended']
                        ? min($qty, intdiv((int) $rec->quantity * $toGet['qty'], $toGet['recommended'])) : $qty;
                    // Lo que no podría salir (el mismo almacén, uno inactivo o una ciudad donde no se vende) no frena el plan
                    // (.217: «Por conseguir» nunca frena): queda como antes, en 0
                    $cityTo = $active[$to] ?? null;
                    $valid = $toGet['receiving'] && $from === (int) $toGet['receiving'] && $from !== $to && $active->has($from) && $active->has($to)
                        && !($cityTo !== null && ProductCityAvailability::where('product_id', $rec->product_id)->where('city_id', $cityTo)->where('is_available', false)->exists());
                    if ($valid && $build > 0) {
                        if ($build !== $qty) {
                            $summary['adjusted'][] = ['transfer_rec' => (int) $rec->id, 'from' => $qty, 'to' => $build];
                        }
                        $toBuild = $build;
                        $summary['to_build'][] = ['transfer_rec' => (int) $rec->id, 'product_id' => (int) $rec->product_id,
                            'variant_id' => $rec->variant_id ? (int) $rec->variant_id : null, 'from' => $from, 'to' => $to, 'qty' => $build];
                        $qty = 0; // no se crea ahora
                    }
                }
                // .209: si se bajó la compra que reparte, el traslado baja en la misma proporción
                if ($rec->depends_on_purchase && $qty > 0) {
                    $sku = "{$rec->product_id}|" . (int) $rec->variant_id;
                    $bought = $createdBySku[$sku]['qty'] ?? 0;
                    $recommended = (int) ($createdBySku[$sku]['recommended'] ?? $recPurchases->first(fn ($p) => "{$p->product_id}|" . (int) $p->variant_id === $sku)?->recommended_qty ?? 0);
                    if ($recommended > 0 && $bought < $recommended) {
                        $scaled = min($qty, (int) floor((int) $rec->quantity * $bought / $recommended));
                        if ($scaled !== $qty) {
                            $summary['adjusted'][] = ['transfer_rec' => (int) $rec->id, 'from' => $qty, 'to' => $scaled];
                            $qty = $scaled;
                        }
                    }
                }
                $from = (int) ($in['from_warehouse_id'] ?? $rec->from_warehouse_id);
                $to = (int) ($in['to_warehouse_id'] ?? $rec->to_warehouse_id);
                $purchaseId = null;
                if ($qty > 0) {
                    if ($from === $to || !$active->has($from) || !$active->has($to)) {
                        throw ValidationException::withMessages(["transfers.{$rec->id}" => 'El origen y el destino tienen que ser dos almacenes distintos y activos.']);
                    }
                    $cityTo = $active[$to];
                    if ($cityTo !== null && ProductCityAvailability::where('product_id', $rec->product_id)->where('city_id', $cityTo)->where('is_available', false)->exists()) {
                        throw ValidationException::withMessages(["transfers.{$rec->id}" => 'Ese producto no se vende en la ciudad de destino (§122).']);
                    }
                    if ($rec->depends_on_purchase) {
                        $created = $createdBySku["{$rec->product_id}|" . (int) $rec->variant_id] ?? null;
                        if (!$created) {
                            throw ValidationException::withMessages(["transfers.{$rec->id}" => 'Este traslado reparte mercancía de una compra que no aprobaste: quítalo o aprueba la compra.']);
                        }
                        // Si sale del almacén donde llega la compra, espera la recepción (§58); si el Admin cambió el origen, sale cuando quiera
                        $purchaseId = $created['receiving'] === $from ? $created['id'] : null;
                    }
                    // .209: lo que no sale de una compra tiene que estar en el origen (sin lo que ya va en otros traslados)
                    if (!$rec->depends_on_purchase || $purchaseId === null) {
                        $key = "{$from}|{$rec->product_id}|" . (int) $rec->variant_id;
                        $free = $this->free($from, (int) $rec->product_id, $rec->variant_id ? (int) $rec->variant_id : null) - ($used[$key] ?? 0);
                        if ($qty > $free) {
                            $problems["transfers.{$rec->id}"] = Warehouse::whereKey($from)->value('name') . ' solo tiene ' . max(0, $free) . ' de '
                                . $this->label((int) $rec->product_id, $rec->variant_id ? (int) $rec->variant_id : null) . " para mandar (pediste {$qty}).";
                        }
                        $used[$key] = ($used[$key] ?? 0) + $qty;
                    }
                    $groups["{$from}|{$to}|" . ($purchaseId ?? 0)][] = ['rec' => $rec->id, 'product_id' => (int) $rec->product_id, 'variant_id' => $rec->variant_id ? (int) $rec->variant_id : null, 'quantity' => $qty];
                }
                DB::table('forecast_transfer_recommendations')->where('id', $rec->id)->update([
                    'approved_qty' => $qty, 'approved_from_warehouse_id' => $from, 'approved_to_warehouse_id' => $to, 'updated_at' => now(),
                ] + (ToGetTransfers::ready() ? ['to_build_qty' => $toBuild] : []));
                $summary['transfers'][] = ['product_id' => $rec->product_id, 'variant_id' => $rec->variant_id, 'from' => $from, 'to' => $to,
                    'recommended' => $rec->quantity, 'approved' => $qty];
            }
            if ($problems) {
                throw ValidationException::withMessages($problems);
            }
            foreach ($groups as $gk => $lines) {
                [$from, $to, $purchaseId] = array_map('intval', explode('|', $gk));
                $transfer = $this->transfers->create($from, $to, array_map(fn ($l) => array_diff_key($l, ['rec' => 1]), $lines), $note,
                    InventoryTransfer::PENDING, $purchaseId ?: null);
                DB::table('forecast_transfer_recommendations')->whereIn('id', array_column($lines, 'rec'))->update(['inventory_transfer_id' => $transfer->id]);
            }

            DB::table('inventory_forecasts')->where('id', $forecastId)->update(['status' => 'approved', 'approved_at' => now(), 'approved_by' => Auth::id(), 'updated_at' => now()]);
            InventoryAuditLog::record('plan_approved', 'inventory_forecast', $forecastId, null, $summary);

            return $summary;
        });
    }

    /**
     * .213: aprobar la versión del dueño. Si cambió algo, nace el plan hijo con sus cambios (PlanService::revise) y se
     * aprueba ese, con lo que el cálculo dice ahí y el proveedor, el costo y el almacén que eligió por producto; si no, el
     * plan tal cual. Todo o nada: si algo no deja aprobar (un origen sin piezas, un costo que falta), el hijo tampoco queda.
     */
    public function approveVersion(int $forecastId, array $constraints): array
    {
        return DB::transaction(function () use ($forecastId, $constraints) {
            $changed = (bool) array_filter($constraints, fn ($v) => $v !== null && $v !== [] && $v !== '' && $v !== 0);
            $id = $changed ? app(PlanService::class)->revise($forecastId, $constraints) : $forecastId;
            $pick = fn (string $key, $rec, $default) => $constraints[$key][$rec->product_id] ?? $constraints[$key][(string) $rec->product_id] ?? $default;
            $purchases = DB::table('forecast_purchase_recommendations')->where('forecast_id', $id)->orderBy('id')->get()->map(fn ($r) => [
                'id' => (int) $r->id, 'qty' => (int) $r->recommended_qty,
                'supplier_id' => $pick('supplier', $r, $r->supplier_id), 'receiving_warehouse_id' => $pick('receiving', $r, $r->receiving_warehouse_id),
                'unit_cost_usd' => $pick('cost', $r, $r->unit_cost_usd),
            ])->all();
            $transfers = DB::table('forecast_transfer_recommendations')->where('forecast_id', $id)->orderBy('id')->get()
                ->map(fn ($r) => ['id' => (int) $r->id, 'qty' => (int) $r->quantity])->all();

            return ['forecast_id' => $id] + $this->approve($id, $purchases, $transfers);
        });
    }

    /** .213: cuánto tiene libre el origen de cada traslado que no sale de una compra ("de|producto|variante" => piezas) */
    public function freeMap(array $transfers): array
    {
        $out = [];
        foreach ($transfers as $t) {
            if (!$t['depends_on_purchase']) {
                $k = "{$t['from_warehouse_id']}|{$t['product_id']}|" . (int) $t['variant_id'];
                $out[$k] ??= $this->free((int) $t['from_warehouse_id'], (int) $t['product_id'], $t['variant_id'] ? (int) $t['variant_id'] : null);
            }
        }

        return $out;
    }

    /**
     * .209: antes de aprobar, si el plan todavía vale y cuánto tiene libre el origen de cada traslado que no sale de una
     * compra (lo disponible menos lo que ya va en traslados que no salen, sin los que esperan una compra que todavía no
     * llegó: .235). id de la recomendación => piezas.
     */
    public function check(int $forecastId): array
    {
        $forecast = DB::table('inventory_forecasts')->where('id', $forecastId)->first();
        abort_if(!$forecast, 404);
        $free = [];
        foreach (DB::table('forecast_transfer_recommendations')->where('forecast_id', $forecastId)->where('depends_on_purchase', false)->get() as $rec) {
            $free[(int) $rec->id] = $this->free((int) $rec->from_warehouse_id, (int) $rec->product_id, $rec->variant_id ? (int) $rec->variant_id : null);
        }
        $state = PlanService::state($forecast);

        return ['state' => $state, 'state_text' => PlanService::STATE_TEXT[$state], 'free' => $free];
    }

    /**
     * Lo que un almacén puede mandar de un producto y talla: lo disponible menos lo que ya está en traslados que no salen.
     * .235 (inventario-10; dueño, 14/12/2026): sin los que esperan una compra que todavía no llegó (ni los de una
     * compra cancelada o atrasada, que tampoco pueden salir): esas piezas salen de la compra, no de lo que hay hoy. Es el
     * mismo número que «En X hay N libres» (check y freeMap) y que la revisión al aprobar.
     */
    private function free(int $warehouseId, int $productId, ?int $variantId): int
    {
        $this->stockRows[$warehouseId . '|' . $productId] ??= app(StockStatus::class)->rows($warehouseId, $productId);
        $row = $this->stockRows[$warehouseId . '|' . $productId]->first(fn ($r) => (int) $r['variant_id'] === (int) $variantId);
        $today = today()->toDateString();
        $pending = DB::table('inventory_transfer_lines as l')->join('inventory_transfers as t', 't.id', '=', 'l.transfer_id')
            ->leftJoin('inventory_purchases as pu', 'pu.id', '=', 't.purchase_id')
            ->where('t.from_warehouse_id', $warehouseId)->whereIn('t.status', InventoryTransfer::NOT_DISPATCHED)->where('l.product_id', $productId)
            ->where(fn ($q) => $variantId ? $q->where('l.variant_id', $variantId) : $q->whereNull('l.variant_id'))
            ->get(['l.quantity', 't.purchase_id', 'pu.status as pu_status', 'pu.expected_at as pu_expected_at'])
            ->filter(fn ($r) => InventoryTransfers::purchaseWait($r->purchase_id ? (int) $r->purchase_id : null, $r->pu_status,
                $r->pu_expected_at !== null ? (string) $r->pu_expected_at : null, $today) === InventoryTransfers::WAITS_NOTHING)
            ->sum('quantity');

        return max(0, (int) ($row['available'] ?? 0) - (int) $pending);
    }

    private array $stockRows = [];

    private function label(int $productId, ?int $variantId): string
    {
        $name = (string) DB::table('products')->where('id', $productId)->value('title');
        $size = $variantId ? DB::table('product_variants')->where('id', $variantId)->value('title') : null;

        return $name . ($size ? " (talla {$size})" : '');
    }
}

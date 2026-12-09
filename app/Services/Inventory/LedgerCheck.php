<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * .200 (dueño, 05/12/2026: "no quiero que nunca haya diferencias de ningún tipo"): cada noche se revisa que el inventario
 * cuadre consigo mismo. Lo que aparece nuevo (o empeora) sale una vez en "Tu día"; lo que ya se avisó y sigue igual no se
 * repite.
 *
 * Lo que se revisa, por almacén y producto:
 *  - el libro: lo que dice el sistema contra la suma de sus movimientos (como `inventory:audit`);
 *  - las tallas: lo repartido por talla no puede sumar más que el total;
 *  - lo que está en revisión no puede ser más que lo que hay (ni en el total ni en una talla);
 *  - el stock en negativo (puede pasar a propósito cuando el Admin se salta la revisión de stock de un pedido);
 *  - cada almacén de agencia activo tiene su ciudad (la usan el reparto, el formulario y Reabastecimiento);
 *  - .201: que ningún pedido cerrado siga apartando y que ninguno haya devuelto más de lo que sacó.
 */
class LedgerCheck
{
    public const SETTING = 'inventory.ledger_check';

    /**
     * .218 (dueño, 09/12/2026: «No vamos a tener limpieza ni punto cero»; aprobó dejar de avisar los apartados viejos): sin
     * el punto cero, los pedidos cerrados que siguen apartando desde antes de esta fecha ya no se avisan cada noche (no hay
     * nada que hacer con ellos). Los que aparezcan después, sí.
     */
    public const OLD_HOLDS_UNTIL = '2026-12-10 00:00:00';

    /**
     * Lo que el sistema debería tener según sus movimientos, por "almacén|producto":
     *  - entrada (in): suma en el destino; salida (out): resta en el origen;
     *  - traslado: resta en el origen; suma en el destino si no está pendiente; uno cancelado no cuenta;
     *  - ajuste: fija la cantidad nueva (de su nota "(Old: X, New: Y)").
     *
     * @return array{expected: array<string, int>, unparsed: int}
     */
    public function expected(?int $warehouseId = null): array
    {
        $expected = [];
        $unparsed = 0;
        DB::table('inventory_movements')
            ->when($warehouseId, fn ($q) => $q->where(fn ($w) => $w->where('from_warehouse_id', $warehouseId)->orWhere('to_warehouse_id', $warehouseId)))
            ->orderBy('created_at')->orderBy('id')
            ->select('id', 'product_id', 'from_warehouse_id', 'to_warehouse_id', 'quantity', 'movement_type', 'status', 'notes')
            ->chunk(2000, function ($rows) use (&$expected, &$unparsed) {
                foreach ($rows as $m) {
                    $q = (int) $m->quantity;
                    $from = $m->from_warehouse_id ? "{$m->from_warehouse_id}|{$m->product_id}" : null;
                    $to = $m->to_warehouse_id ? "{$m->to_warehouse_id}|{$m->product_id}" : null;
                    switch ($m->movement_type) {
                        case 'in':
                            if ($to) $expected[$to] = ($expected[$to] ?? 0) + $q;
                            break;
                        case 'out':
                            if ($from) $expected[$from] = ($expected[$from] ?? 0) - $q;
                            break;
                        case 'transfer':
                            if ($m->status === 'cancelled') break;
                            if ($from) $expected[$from] = ($expected[$from] ?? 0) - $q;
                            if ($to && $m->status !== 'pending') $expected[$to] = ($expected[$to] ?? 0) + $q;
                            break;
                        case 'adjustment':
                            if ($to && preg_match('/New:\s*(-?\d+)/', (string) $m->notes, $hit)) {
                                $expected[$to] = (int) $hit[1];
                            } else {
                                $unparsed++;
                            }
                            break;
                    }
                }
            });

        return ['expected' => $expected, 'unparsed' => $unparsed];
    }

    /**
     * Todo lo que no cuadra hoy. Cada uno: key (para saber si ya se avisó), size (cuánto: si crece, se vuelve a avisar),
     * where (almacén y producto) y text (en palabras).
     *
     * @return list<array{key: string, size: int, where: string, text: string}>
     */
    public function findings(): array
    {
        $out = [];
        $names = DB::table('warehouses')->pluck('name', 'id');
        $products = DB::table('products')->get(['id', 'title', 'showable_name'])->keyBy('id');
        $where = function ($w, $p) use ($names, $products) {
            $product = $products->get($p);

            return ($names[$w] ?? "almacén {$w}") . ' · ' . ($product ? ($product->showable_name ?: $product->title) : "producto {$p}");
        };

        $expected = $this->expected()['expected'];
        $inventories = DB::table('inventories')->get(['warehouse_id', 'product_id', 'quantity', 'defective_stock']);
        foreach ($inventories as $inv) {
            $w = (int) $inv->warehouse_id;
            $p = (int) $inv->product_id;
            $diff = (int) $inv->quantity - ($expected["{$w}|{$p}"] ?? 0);
            if ($diff !== 0) {
                $out[] = ['key' => "ledger|{$w}|{$p}", 'size' => abs($diff), 'where' => $where($w, $p),
                    'text' => "El sistema dice {$inv->quantity} y sus movimientos suman " . ($expected["{$w}|{$p}"] ?? 0) . ' (' . ($diff > 0 ? '+' : '') . "{$diff}): algo cambió el stock sin dejar movimiento."];
            }
            if ((int) $inv->defective_stock > max(0, (int) $inv->quantity)) {
                $out[] = ['key' => "review|{$w}|{$p}", 'size' => (int) $inv->defective_stock - max(0, (int) $inv->quantity), 'where' => $where($w, $p),
                    'text' => "Hay {$inv->defective_stock} en revisión pero el total es {$inv->quantity}: revisa esas piezas (vuelven a la venta o se dan de baja)."];
            }
            if ((int) $inv->quantity < 0) {
                $out[] = ['key' => "negative|{$w}|{$p}", 'size' => abs((int) $inv->quantity), 'where' => $where($w, $p),
                    'text' => "El stock está en negativo ({$inv->quantity}): salió más de lo que había."];
            }
        }

        $sizes = DB::table('inventory_variants as iv')
            ->leftJoin('inventories as i', fn ($j) => $j->on('i.warehouse_id', '=', 'iv.warehouse_id')->on('i.product_id', '=', 'iv.product_id'))
            ->groupBy('iv.warehouse_id', 'iv.product_id', 'i.quantity')
            ->selectRaw('iv.warehouse_id, iv.product_id, COALESCE(i.quantity, 0) AS total, SUM(iv.quantity) AS sized, SUM(CASE WHEN iv.quantity < 0 THEN 1 ELSE 0 END) AS negatives, SUM(CASE WHEN iv.defective_stock > iv.quantity THEN 1 ELSE 0 END) AS over_review')
            ->get();
        foreach ($sizes as $row) {
            $w = (int) $row->warehouse_id;
            $p = (int) $row->product_id;
            if ((int) $row->sized > (int) $row->total) {
                $out[] = ['key' => "sizes|{$w}|{$p}", 'size' => (int) $row->sized - (int) $row->total, 'where' => $where($w, $p),
                    'text' => "Las tallas suman {$row->sized} y el total es {$row->total}: hay tallas que dicen tener piezas que no están."];
            }
            if ((int) $row->negatives > 0) {
                $out[] = ['key' => "size_negative|{$w}|{$p}", 'size' => (int) $row->negatives, 'where' => $where($w, $p),
                    'text' => "{$row->negatives} talla(s) en negativo."];
            }
            if ((int) $row->over_review > 0) {
                $out[] = ['key' => "size_review|{$w}|{$p}", 'size' => (int) $row->over_review, 'where' => $where($w, $p),
                    'text' => "{$row->over_review} talla(s) con más piezas en revisión que las que tienen."];
            }
        }

        foreach ($this->holdFindings($names) as $finding) {
            $out[] = $finding;
        }

        $noCity = DB::table('warehouses as w')->join('users as u', 'u.id', '=', 'w.user_id')->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('r.description', 'Agencia')->where('w.is_active', true)->whereNull('w.city_id')->where('w.id', '<>', Warehouse::transitId())
            ->get(['w.id', 'w.name']);
        foreach ($noCity as $w) {
            $out[] = ['key' => "city|{$w->id}", 'size' => 1, 'where' => $w->name,
                'text' => 'Este almacén de agencia no tiene ciudad: ponla en Tarifas de delivery › Almacenes.'];
        }

        return $out;
    }

    /**
     * .201: los pedidos cerrados que siguen apartando y los que devolvieron más de lo que sacaron, uno por almacén. Después
     * del punto cero deberían ser cero: si aparece uno, algo no devolvió (o devolvió dos veces) su stock. La logística
     * propia no cuenta mientras el paquete está con el rider (vuelve cuando lo recibe el centro).
     *
     * @return list<array{key: string, size: int, where: string, text: string}>
     */
    private function holdFindings($names): array
    {
        if (!DB::table('inventory_movements')->where('reference_type', OrderStock::REFERENCE)->exists()) {
            return [];
        }
        $returns = DB::table('statuses')->whereIn('description', OrderStatus::RETURN_STATUSES)->pluck('id')->map(fn ($id) => (int) $id)->all() ?: [0];
        $net = "SUM(CASE WHEN m.movement_type = 'out' THEN m.quantity ELSE -m.quantity END)";
        $rows = DB::table('inventory_movements as m')->join('orders as o', 'o.id', '=', 'm.reference_id')
            ->where('m.reference_type', OrderStock::REFERENCE)->whereIn('m.movement_type', ['out', 'in'])
            ->groupByRaw('m.reference_id, COALESCE(m.from_warehouse_id, m.to_warehouse_id), o.status_id, o.is_return, o.name')
            ->havingRaw("({$net} > 0 AND (o.is_return = 1 OR o.status_id IN (" . implode(',', $returns) . "))) OR {$net} < 0")
            ->selectRaw("m.reference_id AS order_id, COALESCE(m.from_warehouse_id, m.to_warehouse_id) AS wh, o.name, {$net} AS q, MAX(m.created_at) AS last_at")
            ->get()
            ->filter(fn ($r) => PuntoCero::done() || (string) $r->last_at >= self::OLD_HOLDS_UNTIL); // .218
        if ($rows->isEmpty()) {
            return [];
        }
        $stock = app(OrderStock::class);
        $withRider = Order::whereIn('id', $rows->pluck('order_id')->unique()->all())->get()
            ->filter(fn (Order $o) => $stock->withRider($o))->pluck('id')->flip();
        $rows = $rows->reject(fn ($r) => isset($withRider[$r->order_id]));

        $out = [];
        $label = fn ($r) => '#' . ltrim((string) ($r->name ?? $r->order_id), '#');
        $some = fn ($c) => $c->take(5)->map($label)->implode(', ') . ($c->count() > 5 ? ' y ' . ($c->count() - 5) . ' más' : '');
        foreach ($rows->groupBy('wh') as $w => $group) {
            $where = $names[$w] ?? "almacén {$w}";
            $closed = $group->where('q', '>', 0)->values();
            if ($closed->isNotEmpty()) {
                $out[] = ['key' => "hold_closed|{$w}", 'size' => $closed->count(), 'where' => $where,
                    'text' => "{$closed->count()} pedido(s) cerrado(s) siguen apartando " . $closed->sum('q') . " pieza(s) aquí ({$some($closed)}): su stock no volvió."];
            }
            $extra = $group->where('q', '<', 0)->values();
            if ($extra->isNotEmpty()) {
                $out[] = ['key' => "hold_negative|{$w}", 'size' => $extra->count(), 'where' => $where,
                    'text' => "{$extra->count()} pedido(s) devolvieron más piezas de las que sacaron ({$some($extra)}): sobran " . abs((int) $extra->sum('q')) . ' en el sistema.'];
            }
        }

        return $out;
    }

    /**
     * La revisión de la noche: guarda lo de hoy y devuelve solo lo nuevo o lo que empeoró desde la última vez.
     *
     * @return list<array{key: string, size: int, where: string, text: string}>
     */
    public function run(): array
    {
        $previous = (array) (Setting::get(self::SETTING)['sizes'] ?? []);
        $findings = $this->findings();
        $new = array_values(array_filter($findings, fn ($f) => !isset($previous[$f['key']]) || $f['size'] > (int) $previous[$f['key']]));
        Setting::set(self::SETTING, [
            'date' => now()->toDateString(),
            'checked_at' => now()->format('Y-m-d H:i'),
            'sizes' => array_column($findings, 'size', 'key'),
            'new' => $new,
        ]);

        return $new;
    }

    /** Lo nuevo de la revisión de hoy, para "Tu día" (vacío si hoy no hubo revisión o todo cuadra). */
    public function latest(): array
    {
        $last = Setting::get(self::SETTING);

        return is_array($last) && ($last['date'] ?? null) === now()->toDateString() ? (array) ($last['new'] ?? []) : [];
    }
}

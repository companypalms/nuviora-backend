<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * .203 (dueño, 05/12/2026): la foto diaria del stock. A las 11:55 p. m. de Venezuela se guarda, por almacén, producto y
 * talla: el stock (sin lo apartado), lo en revisión y de eso lo "Por devolver", lo apartado en la bodega y lo que anda en la
 * calle con los motorizados. Cada producto que el almacén tiene (aunque esté en 0) deja al menos su fila: así un día sin
 * stock queda escrito.
 *
 * .235 (inventario-1; dueño, 14/12/2026: «la foto nocturna guarda también las tallas en 0 y el plan cuenta los días
 * sin stock talla por talla»): una talla en 0 deja su fila si tuvo stock en ese almacén en los 30 días anteriores (y el
 * almacén todavía tiene el producto). Una fila en 0 no alarga sola la ventana: solo cuenta la que tuvo stock. Así el plan ve
 * el día en que se agotó la 3XL aunque queden otras tallas.
 *
 * La primera noche (la tabla vacía) rellena los 60 días anteriores con lo que dicen los movimientos, desde el stock de hoy
 * hacia atrás: solo el total de cada producto (sin tallas ni revisión, que el historial no guarda). Un día que ya tiene su
 * foto nunca se pisa con el relleno. Se guarda 13 meses (400 días).
 */
class DailySnapshot
{
    public const BACKFILL_DAYS = 60;
    public const KEEP_DAYS = 400;

    /** La foto de hoy (o del día dado), con lo que hay en este momento. Si ese día ya tenía foto, la reemplaza. */
    public function take(?Carbon $day = null): int
    {
        $date = ($day ?? now())->toDateString();
        $rows = $this->current();
        // .235 (inventario-1): las tallas que tuvieron stock en cada almacén en los 30 días anteriores dejan su fila
        // aunque hoy estén en 0 (o ya no tengan fila en el almacén), si el almacén todavía tiene el producto
        $recent = $this->recentSizes($date);
        foreach ($recent as $key => [$w, $p, $v]) {
            if (!isset($rows[$key]) && isset($rows["{$w}|{$p}|0"])) {
                $rows[$key] = ['warehouse_id' => $w, 'product_id' => $p, 'variant_id' => $v, 'stock' => 0, 'review' => 0,
                    'to_return' => 0, 'held_shelf' => 0, 'held_street' => 0, 'absent' => 0];
            }
        }

        $stamp = now();
        $insert = [];
        foreach ($rows as $key => $r) {
            unset($r['absent']);
            $empty = !$r['stock'] && !$r['review'] && !$r['to_return'] && !$r['held_shelf'] && !$r['held_street'];
            if ($empty && $r['variant_id'] !== 0 && !isset($recent[$key])) {
                continue; // una talla en 0 sin stock en los 30 días anteriores no hace falta: el producto ya deja su fila
            }
            $insert[] = $r + ['snapshot_date' => $date, 'available' => $r['stock'] - $r['review'], 'source' => 'night', 'created_at' => $stamp];
        }

        DB::transaction(function () use ($date, $insert) {
            DB::table('stock_daily_snapshots')->where('snapshot_date', $date)->delete();
            foreach (array_chunk($insert, 500) as $chunk) {
                DB::table('stock_daily_snapshots')->insert($chunk);
            }
        });

        return count($insert);
    }

    /**
     * Lo que hay ahora, por "almacén|producto|talla" (0 = sin talla): el stock (sin lo apartado, con lo en revisión), lo en
     * revisión, lo por devolver (to_return), lo apartado en la bodega y en la calle, y (.205) lo que está en revisión pero no
     * en el estante (absent: lo por devolver y los faltantes de una recepción o de un conteo). Lo usa también el conteo.
     *
     * @return array<string, array{warehouse_id:int, product_id:int, variant_id:int, stock:int, review:int, to_return:int, held_shelf:int, held_street:int, absent:int}>
     */
    public function current(?int $warehouseId = null): array
    {
        $transit = Warehouse::transitId();
        $rows = [];
        $row = function (int $w, int $p, int $v) use (&$rows) {
            $key = "{$w}|{$p}|{$v}";
            $rows[$key] ??= ['warehouse_id' => $w, 'product_id' => $p, 'variant_id' => $v, 'stock' => 0, 'review' => 0,
                'to_return' => 0, 'held_shelf' => 0, 'held_street' => 0, 'absent' => 0];

            return $key;
        };

        // Lo del almacén por talla, y lo que sobra del total sin talla (como Inventory\StockStatus)
        $variants = DB::table('inventory_variants')->where('warehouse_id', '<>', $transit)
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->get(['warehouse_id', 'product_id', 'variant_id', 'quantity', 'defective_stock'])
            ->groupBy(fn ($r) => "{$r->warehouse_id}|{$r->product_id}");
        $inventories = DB::table('inventories')->where('warehouse_id', '<>', $transit)->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->get(['warehouse_id', 'product_id', 'quantity', 'defective_stock']);
        foreach ($inventories as $inv) {
            $w = (int) $inv->warehouse_id;
            $p = (int) $inv->product_id;
            $byVariant = $variants["{$w}|{$p}"] ?? collect();
            foreach ($byVariant as $iv) {
                $key = $row($w, $p, (int) $iv->variant_id);
                $rows[$key]['stock'] += (int) $iv->quantity;
                $rows[$key]['review'] += (int) $iv->defective_stock;
            }
            $key = $row($w, $p, 0);
            $rows[$key]['stock'] += (int) $inv->quantity - (int) $byVariant->sum('quantity');
            $rows[$key]['review'] += (int) $inv->defective_stock - (int) $byVariant->sum('defective_stock');
        }

        foreach ($this->held() as $h) {
            if ((int) $h->warehouse_id === $transit || ($warehouseId && (int) $h->warehouse_id !== $warehouseId)) {
                continue;
            }
            $rows[$row((int) $h->warehouse_id, (int) $h->product_id, (int) $h->variant_id)][$h->street ? 'held_street' : 'held_shelf'] += (int) $h->held;
        }

        // P1S2 (S2): la pieza que llegó dañada y espera la decisión del dueño está en el estante (en revisión): se cuenta
        $open = DB::table('custody_cases')->whereIn('status', CustodyCases::OPEN)->whereIn('kind', CustodyCases::IN_REVIEW_KINDS)
            ->when(CustodyCases::p1s2Ready(), fn ($q) => $q->whereNull('damaged_at'))
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->groupBy('warehouse_id', 'product_id', 'variant_id', 'kind')
            ->selectRaw('warehouse_id, product_id, variant_id, kind, SUM(quantity - quantity_back) AS n')->get();
        foreach ($open as $c) {
            $key = $row((int) $c->warehouse_id, (int) $c->product_id, (int) $c->variant_id);
            $rows[$key]['absent'] += (int) $c->n;
            if (in_array($c->kind, CustodyCases::RETURN_KINDS, true)) {
                $rows[$key]['to_return'] += (int) $c->n;
            }
        }
        // P1S2 (P1, «el conteo del sábado no la cuenta dos veces»): lo apartado por una «Falta» está en revisión pero no en el
        // estante (la tiene el motorizado): no se cuenta. Si no, el conteo la daría por faltante además de estar en «Falta»
        $short = !CustodyCases::p1s2Ready() ? collect() : DB::table('custody_cases')->where('owed_state', 'missing')->where('owed_held', '>', 0)
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->groupBy('warehouse_id', 'product_id', 'variant_id')
            ->selectRaw('warehouse_id, product_id, variant_id, SUM(owed_held) AS n')->get();
        // La pieza mala que la agencia no le dio al chofer: está en revisión, pero no en el estante
        $gone = !BadPieces::ready() ? collect() : DB::table('bad_pieces')->where('state', \App\Models\BadPiece::OWNER)->where('driver_said', 'missing')
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->groupBy('warehouse_id', 'product_id', 'variant_id')->selectRaw('warehouse_id, product_id, variant_id, COUNT(*) AS n')->get();
        foreach ($short->concat($gone) as $c) {
            $rows[$row((int) $c->warehouse_id, (int) $c->product_id, (int) $c->variant_id)]['absent'] += (int) $c->n;
        }

        return $rows;
    }

    /**
     * Rehace los $days días anteriores a hoy (solo los que no tienen foto) con el total de cada producto: parte del stock de
     * ahora y deshace los movimientos hacia atrás (entrada: resta; salida: suma; traslado: al revés; ajuste: vuelve a su
     * "Old: X"). Así lo de ayer es lo de hoy menos lo que pasó hoy, y un ajuste deja el número que tenía antes.
     *
     * @return int los días que llenó
     */
    public function backfill(int $days = self::BACKFILL_DAYS): int
    {
        $transit = Warehouse::transitId();
        $today = now()->startOfDay();
        $first = $today->copy()->subDays($days);
        $have = DB::table('stock_daily_snapshots')->where('snapshot_date', '>=', $first->toDateString())
            ->distinct()->pluck('snapshot_date')->map(fn ($d) => substr((string) $d, 0, 10))->flip();

        $cur = [];
        foreach (DB::table('inventories')->where('warehouse_id', '<>', $transit)->get(['warehouse_id', 'product_id', 'quantity']) as $inv) {
            $cur["{$inv->warehouse_id}|{$inv->product_id}"] = (int) $inv->quantity;
        }

        $moves = DB::table('inventory_movements')->where('created_at', '>=', $first->copy()->addDay())
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get(['product_id', 'from_warehouse_id', 'to_warehouse_id', 'quantity', 'movement_type', 'status', 'notes', 'created_at']);
        $i = 0;
        $filled = 0;
        $stamp = now();
        for ($day = $today->copy()->subDay(); $day->gte($first); $day->subDay()) {
            // Deshacer todo lo que pasó después de que terminó este día
            $end = $day->copy()->addDay()->format('Y-m-d H:i:s');
            while ($i < $moves->count() && (string) $moves[$i]->created_at >= $end) {
                $this->undo($cur, $moves[$i]);
                $i++;
            }
            $date = $day->toDateString();
            if (isset($have[$date])) {
                continue;
            }
            $insert = [];
            foreach ($cur as $key => $qty) {
                [$w, $p] = array_map('intval', explode('|', $key));
                if ($w === $transit) {
                    continue;
                }
                $insert[] = ['snapshot_date' => $date, 'warehouse_id' => $w, 'product_id' => $p, 'variant_id' => 0, 'stock' => $qty,
                    'review' => null, 'available' => null, 'to_return' => null, 'held_shelf' => null, 'held_street' => null,
                    'source' => 'backfill', 'created_at' => $stamp];
            }
            foreach (array_chunk($insert, 500) as $chunk) {
                DB::table('stock_daily_snapshots')->insert($chunk);
            }
            $filled++;
        }

        return $filled;
    }

    /**
     * .235 (inventario-1): las tallas que tuvieron stock (más de 0) en cada almacén en los 30 días anteriores a $date,
     * por "almacén|producto|talla". Solo las filas con stock cuentan: una talla que ya estaba en 0 no se arrastra para siempre.
     *
     * @return array<string, array{0:int, 1:int, 2:int}>
     */
    private function recentSizes(string $date): array
    {
        $out = [];
        $rows = DB::table('stock_daily_snapshots')->where('snapshot_date', '>=', date('Y-m-d', strtotime("{$date} -30 days")))
            ->where('snapshot_date', '<', $date)->where('variant_id', '<>', 0)->where('stock', '>', 0)
            ->distinct()->get(['warehouse_id', 'product_id', 'variant_id']);
        foreach ($rows as $r) {
            $out["{$r->warehouse_id}|{$r->product_id}|{$r->variant_id}"] = [(int) $r->warehouse_id, (int) $r->product_id, (int) $r->variant_id];
        }

        return $out;
    }

    /** Borra lo de más de 13 meses. */
    public function prune(): int
    {
        return DB::table('stock_daily_snapshots')->where('snapshot_date', '<', now()->subDays(self::KEEP_DAYS)->toDateString())->delete();
    }

    public function isEmpty(): bool
    {
        return !DB::table('stock_daily_snapshots')->exists();
    }

    /** Un movimiento al revés (lo contrario de LedgerCheck::expected). */
    private function undo(array &$cur, object $m): void
    {
        $q = (int) $m->quantity;
        $from = $m->from_warehouse_id ? "{$m->from_warehouse_id}|{$m->product_id}" : null;
        $to = $m->to_warehouse_id ? "{$m->to_warehouse_id}|{$m->product_id}" : null;
        switch ($m->movement_type) {
            case 'in':
                if ($to) $cur[$to] = ($cur[$to] ?? 0) - $q;
                break;
            case 'out':
                if ($from) $cur[$from] = ($cur[$from] ?? 0) + $q;
                break;
            case 'transfer':
                if ($m->status === 'cancelled') break;
                if ($from) $cur[$from] = ($cur[$from] ?? 0) + $q;
                if ($to && $m->status !== 'pending') $cur[$to] = ($cur[$to] ?? 0) - $q;
                break;
            case 'adjustment':
                if ($to && preg_match('/Old:\s*(-?\d+)/', (string) $m->notes, $hit)) {
                    $cur[$to] = (int) $hit[1];
                }
                break;
        }
    }

    /** Lo apartado por pedidos no entregados (como StockStatus::reserved), separado en bodega y calle. */
    private function held()
    {
        $delivered = (int) DB::table('statuses')->where('description', OrderStatus::ENTREGADO)->value('id');
        $street = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $warehouse = "CASE WHEN m.movement_type = 'out' THEN m.from_warehouse_id ELSE m.to_warehouse_id END";
        $isStreet = $street ? 'CASE WHEN o.status_id IN (' . implode(',', $street) . ') THEN 1 ELSE 0 END' : '0';

        return DB::table('inventory_movements as m')
            ->join('orders as o', 'o.id', '=', 'm.reference_id')
            ->where('m.reference_type', OrderStock::REFERENCE)
            ->where('m.status', 'completed')
            ->whereIn('m.movement_type', ['out', 'in'])
            ->where(fn ($q) => $q->whereNull('o.status_id')->orWhere('o.status_id', '<>', $delivered))
            ->groupByRaw("{$warehouse}, m.product_id, m.variant_id" . ($street ? ", {$isStreet}" : ''))
            ->selectRaw("{$warehouse} AS warehouse_id, m.product_id, COALESCE(m.variant_id, 0) AS variant_id, {$isStreet} AS street,
                SUM(CASE WHEN m.movement_type = 'out' THEN m.quantity ELSE -m.quantity END) AS held")
            ->havingRaw("SUM(CASE WHEN m.movement_type = 'out' THEN m.quantity ELSE -m.quantity END) <> 0")
            ->get();
    }
}

<?php

namespace App\Services\Inventory;

use App\Models\InventoryTransfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S10 «A ciegas de verdad» (estudio de seguridad, S10 punto 2: «mientras haya un conteo o una recepción abierta, la agencia no
 * ve las cantidades de esos productos en «Inventario» ni en «En camino»»; parte 1, punto 8: «Una agencia cómplice copia el
 * número»). Lo que la agencia no ve mientras tanto, producto por producto:
 * - lo que viene hacia su bodega y espera que ella lo cuente y lo firme (traslados en camino y compras: Receipts);
 * - con su recepción firmada encendida (Receipts::switchOn), lo de su conteo abierto y lo de la pregunta de un número que
 *   todavía no respondió (ShelfChecks). Sin el interruptor, un conteo se ve como antes.
 * La agencia sigue viendo que el producto existe, sin el número («Por contar»). Cuando cuenta y firma, vuelve a ver todo. El
 * dueño y los demás roles ven todo siempre. Quien la manda (la agencia de origen) ve lo que manda.
 * Revisión de la S10: tampoco en la ficha del pedido («Disp:» y lo que hay de cada talla: orderItem, hideVariants).
 */
final class Blind
{
    /** Los productos que esa agencia no ve ahora (ids). */
    public static function products(int $agencyId): array
    {
        $warehouses = self::warehouses($agencyId);
        if (!$warehouses) {
            return [];
        }
        $ids = array_keys(self::receiving($agencyId));
        if ((Receipts::switchOn($agencyId) || PuntoCero::done()) && self::has('stock_count_lines')) {
            $ids = [...$ids, ...DB::table('stock_count_lines as l')->join('stock_counts as c', 'c.id', '=', 'l.count_id')
                ->whereIn('c.warehouse_id', $warehouses)->whereIn('c.status', ['open', 'recount'])->where('c.opens_at', '<=', now())
                ->pluck('l.product_id')->all()];
        }
        $ids = [...$ids, ...ShelfChecks::pendingProducts($agencyId)];

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Lo que viene hacia las bodegas de la agencia y espera que ella lo cuente y lo firme, por producto: producto => [«Traslado
     * #45», «Compra #12»]. Revisión de la S10: la pregunta de un número no se hace de esos productos (la caja puede estar en el
     * estante sin firmar).
     *
     * @return array<int, list<string>>
     */
    public static function receiving(int $agencyId): array
    {
        $warehouses = self::warehouses($agencyId);
        $out = [];
        if (!$warehouses) {
            return $out;
        }
        if (self::has('inventory_transfer_lines')) {
            foreach (DB::table('inventory_transfer_lines as l')->join('inventory_transfers as t', 't.id', '=', 'l.transfer_id')
                ->whereIn('t.to_warehouse_id', $warehouses)->where('t.status', InventoryTransfer::IN_TRANSIT)
                ->where('t.count_required', true)->whereNull('t.counted_at')->orderBy('t.id')->get(['l.product_id', 't.id']) as $r) {
                $out[(int) $r->product_id][] = "Traslado #{$r->id}";
            }
        }
        if (self::has('inventory_purchases')) {
            foreach (DB::table('inventory_purchases')->whereIn('warehouse_id', $warehouses)->where('status', 'pending')
                ->where('count_status', 'awaiting')->orderBy('id')->get(['product_id', 'id']) as $r) {
                $out[(int) $r->product_id][] = "Compra #{$r->id}";
            }
        }

        return array_map(fn (array $labels) => array_values(array_unique($labels)), $out);
    }

    /** Para quien mira: si es una agencia, lo que no ve; si no, nada. */
    public static function forViewer(?User $user): array
    {
        return $user?->role?->description === 'Agencia' ? self::products((int) $user->id) : [];
    }

    /**
     * Una fila de stock sin sus números: el producto se ve, la cantidad no («Por contar»). Pone en 0 lo que la fila traiga
     * (cantidad, en revisión, por devolver, sin talla, disponible) y vacía las tallas.
     */
    public static function mask(array $row): array
    {
        foreach (['quantity', 'defective_stock', 'to_return', 'unassigned', 'stock_available'] as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = 0;
            }
        }
        if (array_key_exists('variants_stock', $row)) {
            $row['variants_stock'] = [];
        }
        $row['blind'] = true;

        return $row;
    }

    /**
     * Revisión de la S10 (trampa 1 y regresiones 1: «abre cualquier pedido de Wake Easy y ve «Disp: 3» o «S · hay 3»»): una
     * línea de la ficha del pedido para la agencia. De lo que tiene por contar va sin el número («Por contar»): ni lo
     * disponible ni lo que hay de cada talla. Si hay o no hay (has_stock) se sigue viendo: no dice cuántas.
     *
     * @param  list<int>  $blind  lo que no ve (forViewer)
     */
    public static function orderItem(array $item, array $blind): array
    {
        if (!in_array((int) ($item['product_id'] ?? 0), $blind, true)) {
            return $item + ['stock_blind' => false];
        }
        $item['stock_available'] = null;
        $item['stock_blind'] = true;
        if (isset($item['variants']) && is_array($item['variants'])) {
            $item['variants'] = self::hideVariants($item['variants']);
        }

        return $item;
    }

    /** Las tallas sin lo que hay de cada una (available null, blind). */
    public static function hideVariants(iterable $variants): array
    {
        $out = [];
        foreach ($variants as $v) {
            $out[] = array_merge((array) $v, ['available' => null, 'blind' => true]);
        }

        return $out;
    }

    /**
     * ¿Este traslado hacia una bodega de la agencia va sin cantidades? El que está en camino y espera su conteo, y el que
     * todavía no sale hacia una agencia que cuenta lo que le llega (al salir, lo va a contar).
     *
     * @param  list<int>  $ownWarehouses  las bodegas de la agencia que mira
     */
    public static function hidesTransfer(InventoryTransfer $t, array $ownWarehouses): bool
    {
        if (!in_array((int) $t->to_warehouse_id, $ownWarehouses, true)) {
            return false;
        }
        if ($t->status === InventoryTransfer::IN_TRANSIT) {
            return (bool) $t->count_required && $t->counted_at === null;
        }

        return in_array($t->status, InventoryTransfer::NOT_DISPATCHED, true) && Receipts::needsCount((int) $t->to_warehouse_id);
    }

    /** Las bodegas de la agencia (ids). */
    private static function warehouses(int $agencyId): array
    {
        return DB::table('warehouses')->where('user_id', $agencyId)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** ¿Existe la tabla? (si el código llega antes que su migración, nada se rompe). */
    private static function has(string $table): bool
    {
        return Schema::hasTable($table);
    }
}

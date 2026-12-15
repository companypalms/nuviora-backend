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
 */
final class Blind
{
    /** Los productos que esa agencia no ve ahora (ids). */
    public static function products(int $agencyId): array
    {
        $warehouses = DB::table('warehouses')->where('user_id', $agencyId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!$warehouses) {
            return [];
        }
        $ids = [];
        if (Schema::hasTable('inventory_transfer_lines')) {
            $ids = DB::table('inventory_transfer_lines as l')->join('inventory_transfers as t', 't.id', '=', 'l.transfer_id')
                ->whereIn('t.to_warehouse_id', $warehouses)->where('t.status', InventoryTransfer::IN_TRANSIT)
                ->where('t.count_required', true)->whereNull('t.counted_at')->pluck('l.product_id')->all();
        }
        if (Schema::hasTable('inventory_purchases')) {
            $ids = [...$ids, ...DB::table('inventory_purchases')->whereIn('warehouse_id', $warehouses)->where('status', 'pending')
                ->where('count_status', 'awaiting')->pluck('product_id')->all()];
        }
        if ((Receipts::switchOn($agencyId) || PuntoCero::done()) && Schema::hasTable('stock_count_lines')) {
            $ids = [...$ids, ...DB::table('stock_count_lines as l')->join('stock_counts as c', 'c.id', '=', 'l.count_id')
                ->whereIn('c.warehouse_id', $warehouses)->whereIn('c.status', ['open', 'recount'])->where('c.opens_at', '<=', now())
                ->pluck('l.product_id')->all()];
        }
        $ids = [...$ids, ...ShelfChecks::pendingProducts($agencyId)];

        return array_values(array_unique(array_map('intval', $ids)));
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
}

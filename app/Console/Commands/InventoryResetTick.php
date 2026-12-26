<?php

namespace App\Console\Commands;

use App\Services\Inventory\InventoryReset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * El reseteo del inventario (dueño, 23/12/2026): el aviso del día, el cierre de las 11:30 p. m. y el inventario completo de la mañana
 * siguiente. Con --mirar dice qué soltaría ahora, sin cambiar nada. Las reglas, en Inventory\InventoryReset.
 */
class InventoryResetTick extends Command
{
    protected $signature = 'inventory:reseteo {--mirar : Solo dice qué haría el cierre ahora}';
    protected $description = 'El reseteo del inventario: suelta lo apartado a su hora y pide el inventario completo a cada agencia';

    public function handle(InventoryReset $reset): int
    {
        if ($this->option('mirar')) {
            $p = $reset->preview();
            $this->info("A «Llamado 1» o «Nuevo»: {$p['move']->count()}. Esperan que la agencia diga si se entregaron: {$p['ask']->count()}. Sueltan la pieza y siguen igual: {$p['release']->count()}. "
                . "Se cierran sin tocar el stock: {$p['drop']->count()}. En la calle (no se tocan): {$p['street']}.");

            $name = fn (string $table, string $col) => DB::table($table)->pluck($col, 'id');
            $products = DB::table('products')->get(['id', 'title', 'showable_name'])->mapWithKeys(fn ($r) => [$r->id => $r->showable_name ?: $r->title]);
            $warehouses = $name('warehouses', 'name');
            $this->table(['Almacén', 'Producto', 'Se da por buena', 'Queda en revisión (tiene un caso)'], collect($reset->inReview())->groupBy(fn ($r) => "{$r['warehouse_id']}|{$r['product_id']}")
                ->map(fn ($g) => [$warehouses[$g[0]['warehouse_id']] ?? '', $products[$g[0]['product_id']] ?? '', $g->sum('free'), $g->sum('kept')])->values()->all());
            // Por qué sigue cada una: el motivo de su tarjeta
            $this->table(['Almacén', 'Producto', 'Motivo', 'Estado', 'Piezas'], DB::table('custody_cases')->whereIn('status', \App\Services\Inventory\CustodyCases::OPEN)
                ->whereIn('kind', \App\Services\Inventory\CustodyCases::IN_REVIEW_KINDS)->groupBy('warehouse_id', 'product_id', 'kind', 'status')
                ->selectRaw('warehouse_id, product_id, kind, status, SUM(quantity - quantity_back) AS n')->get()
                ->map(fn ($c) => [$warehouses[$c->warehouse_id] ?? '', $products[$c->product_id] ?? '', $c->kind, $c->status, (int) $c->n])->all());
            // Las compras de los últimos días que todavía no entraron a la venta: esperan el conteo de la agencia o no cuadraron
            $this->table(['Compra', 'Producto', 'Almacén', 'Piezas', 'Estado', 'Conteo'], DB::table('inventory_purchases')->where('created_at', '>=', now()->subDays(10))->where('status', 'pending')
                ->orderBy('id')->get()->map(fn ($p) => [$p->id, $products[$p->product_id] ?? '', $warehouses[$p->warehouse_id] ?? '', $p->quantity, $p->status, $p->count_status ?? '—'])->all());

            return self::SUCCESS;
        }
        $o = $reset->tick();
        $this->info("De revisión a bueno: {$o['good']}. Avisadas: {$o['warned']}. Cierre: " . ($o['closed'] ? json_encode($o['closed'], JSON_UNESCAPED_UNICODE) : 'no toca') . ". Conteos abiertos: {$o['opened']}. Recordados: {$o['reminded']}.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Inventory\LedgerCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Mide el desfase del inventario (tarea 3a): rehace, movimiento por movimiento, lo que cada almacén
 * debería tener de cada producto y lo compara con lo que dice el sistema (LedgerCheck::expected). Solo lee.
 * Si un producto tuvo cambios que no dejaron movimiento (el sistema anterior), aparece como diferencia:
 * eso es justo lo que hay que revisar en el conteo físico.
 *
 * Con --check (.200, cada noche a las 03:40) hace la revisión completa de LedgerCheck (el libro, las tallas, lo que está en
 * revisión, los negativos y la ciudad de cada agencia), guarda el resultado y deja lo nuevo para "Tu día".
 */
class AuditInventory extends Command
{
    protected $signature = 'inventory:audit {--warehouse= : Solo este almacén (id)} {--all : Mostrar también los que cuadran} {--check : La revisión de la noche: guarda el resultado y avisa lo nuevo en Tu día}';
    protected $description = 'Compara el inventario de cada almacén con la suma de sus movimientos (solo lectura; con --check guarda la revisión de la noche)';

    public function handle(LedgerCheck $check): int
    {
        if ($this->option('check')) {
            $new = $check->run();
            $this->info($new ? count($new) . ' cosa(s) nueva(s) que no cuadran (salen en Tu día):' : 'Nada nuevo: todo lo que no cuadraba ya estaba avisado, o todo cuadra.');
            foreach ($new as $f) {
                $this->line("  - {$f['where']}: {$f['text']}");
            }

            return self::SUCCESS;
        }

        $warehouseId = $this->option('warehouse') ? (int) $this->option('warehouse') : null;
        ['expected' => $expected, 'unparsed' => $unparsed] = $check->expected();

        $inventories = DB::table('inventories')
            ->join('warehouses', 'warehouses.id', '=', 'inventories.warehouse_id')
            ->join('products', 'products.id', '=', 'inventories.product_id')
            ->when($warehouseId, fn ($q) => $q->where('inventories.warehouse_id', $warehouseId))
            ->orderBy('warehouses.name')->orderBy('products.title')
            ->get(['inventories.warehouse_id', 'inventories.product_id', 'inventories.quantity', 'inventories.defective_stock', 'warehouses.name as warehouse', 'products.title as product']);

        $rows = [];
        $off = 0;
        $units = 0;
        foreach ($inventories as $inv) {
            $key = "{$inv->warehouse_id}|{$inv->product_id}";
            $should = $expected[$key] ?? 0;
            $diff = (int) $inv->quantity - $should;
            if ($diff !== 0) {
                $off++;
                $units += abs($diff);
            }
            if ($diff !== 0 || $this->option('all')) {
                $rows[] = [$inv->warehouse, $inv->product, (int) $inv->quantity, $should, $diff > 0 ? "+{$diff}" : (string) $diff, (int) $inv->defective_stock];
            }
        }

        if ($rows) {
            $this->table(['Almacén', 'Producto', 'Sistema', 'Según movimientos', 'Diferencia', 'Defectuosas'], $rows);
        }
        $this->info("Revisados {$inventories->count()} inventarios: {$off} no cuadran ({$units} unidades de diferencia en total).");
        if ($unparsed) {
            $this->warn("{$unparsed} ajustes sin cantidad nueva en la nota no se pudieron rehacer.");
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Inventory\Watch\Watchman;
use Illuminate\Console\Command;

/**
 * .207 (dueño, 05/12/2026: "necesito que el agente de ia vea cualquier cosa sospechosa y me haga un reporte en mi
 * calendario"): cada noche, el vigilante del inventario: las señales, las conversaciones de los pedidos que volvieron, la
 * explicación de los faltantes y el reporte de la mañana. Las reglas, en Inventory\Watch\Watchman.
 */
class InventoryWatch extends Command
{
    protected $signature = 'inventory:vigilar';
    protected $description = 'El vigilante del inventario: alertas con su prueba y el reporte de la mañana para Tu día';

    public function handle(Watchman $watchman): int
    {
        $out = $watchman->run();
        $this->info("Alertas nuevas: {$out['alerts']}. Conversaciones revisadas: {$out['checked']}. Faltantes explicados: {$out['explained']}. Veredicto: " . ($out['verdict'] ?? 'apagado') . '.');

        return self::SUCCESS;
    }
}

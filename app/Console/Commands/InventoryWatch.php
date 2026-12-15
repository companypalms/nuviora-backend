<?php

namespace App\Console\Commands;

use App\Services\Inventory\Watch\TheftAlarms;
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
        // S8 (revisión): sin el punto cero corren solo las alarmas de robo (con su interruptor): no es «apagado»
        $verdict = $out['verdict'] !== null ? "Veredicto: {$out['verdict']}."
            : (TheftAlarms::on() ? 'Reporte completo: no (sin el punto cero solo corren las alarmas de robo).' : 'Veredicto: apagado.');
        $this->info("Alertas nuevas: {$out['alerts']}. Conversaciones revisadas: {$out['checked']}. Faltantes explicados: {$out['explained']}. {$verdict}");

        return self::SUCCESS;
    }
}

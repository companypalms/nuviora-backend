<?php

namespace App\Console\Commands;

use App\Services\Replenishment\Coverage;
use App\Services\Replenishment\PlanMeasure;
use Illuminate\Console\Command;

/**
 * .214 (dueño, 05/12/2026, «apruebo»): cada noche, a las 04:00, el plan se mide solo (lo que habría pronosticado hace 7 y 14
 * días contra lo que de verdad se entregó) y vuelve a calcular lo que vende cada línea, para el número único de «días de
 * stock» (Coverage). Solo mide: no compra, no mueve y no cambia la configuración.
 */
class ReplenishmentMeasure extends Command
{
    protected $signature = 'replenishment:medir {--fecha= : Medir como si hoy fuera esta fecha (AAAA-MM-DD)}';

    protected $description = 'Mide cuánto acierta el pronóstico del plan y actualiza los días de stock de todo el sistema (.214)';

    public function handle(PlanMeasure $measure, Coverage $coverage): int
    {
        $start = microtime(true);
        $rows = $measure->measure($this->option('fecha') ?: null);
        $coverage->refresh();
        $this->info("{$rows} mediciones guardadas; días de stock al día (" . round(microtime(true) - $start, 1) . ' s).');

        return self::SUCCESS;
    }
}

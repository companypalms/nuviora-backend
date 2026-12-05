<?php

namespace App\Console\Commands;

use App\Services\Inventory\StockCounts;
use Illuminate\Console\Command;

/**
 * .205 (dueño, 05/12/2026: "que cuenten todos los sábados al finalizar la jornada"): cada 15 minutos abre el conteo del sábado
 * al cierre de cada agencia, avisa lo vencido (cada hora mientras la agencia trabaja) y deja como cierto lo que quedó en 0.
 * No hace nada antes del punto cero. Las reglas, en Inventory\StockCounts.
 */
class StockCountTick extends Command
{
    protected $signature = 'inventory:conteos';
    protected $description = 'El conteo del sábado de cada agencia: abrirlo, recordarlo y lo que quedó en 0 pasa a cierto';

    public function handle(StockCounts $counts): int
    {
        $out = $counts->tick();
        $this->info("Abiertos: {$out['opened']}. Vencidos ahora: {$out['overdue']}. Recordados: {$out['reminded']}. En 0, ya ciertos: {$out['verified']}.");

        return self::SUCCESS;
    }
}

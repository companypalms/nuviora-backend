<?php

namespace App\Console\Commands;

use App\Services\Inventory\Watch\Learner;
use Illuminate\Console\Command;

/**
 * .208 (dueño, 05/12/2026, «apruebo»): el sistema aprende. Cada mañana, el riesgo de cada agencia y producto; los miércoles,
 * la propuesta del conteo sorpresa; los lunes, la radiografía de cada agencia. Las reglas, en Inventory\Watch\Learner.
 */
class InventoryLearn extends Command
{
    protected $signature = 'inventory:aprender';
    protected $description = 'El riesgo de cada agencia y producto, el conteo sorpresa de los miércoles y la radiografía de los lunes';

    public function handle(Learner $learner): int
    {
        $out = $learner->run();
        $this->info("Riesgos: {$out['risk']}. Conteos sorpresa propuestos: {$out['proposals']}. Radiografías: {$out['radiographies']}.");

        return self::SUCCESS;
    }
}

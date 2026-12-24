<?php

namespace App\Console\Commands;

use App\Services\Replenishment\OwnerBell;
use App\Services\Replenishment\ReplenishmentConfig;
use App\Services\Replenishment\SupplierAnswers;
use Illuminate\Console\Command;

/**
 * El día en que se pide la mercancía de un viaje (dueño, 24/12/2026), a las 10:00 a. m., 12:00 p. m. y 5:00 p. m.: avisa solo si
 * algo va mal (quién no contestó, qué no tiene nadie, qué no llegó). Nunca le escribe a un proveedor.
 */
class ReplenishmentOrderDay extends Command
{
    protected $signature = 'replenishment:order-day';

    protected $description = 'Avisa al dueño si algo va mal con la mercancía del viaje siguiente';

    public function handle(ReplenishmentConfig $config, SupplierAnswers $answers): int
    {
        $problems = (int) $config->settings()['order_day_plan'] ? $answers->problems() : null;
        if (!$problems) {
            $this->info('Todo en orden, o hoy no toca pedir.');

            return self::SUCCESS;
        }
        $lines = array_map(fn ($l) => "{$l['label']}: {$l['value']}", $problems['lines']);
        $more = count($lines) - 4;
        OwnerBell::ring("La mercancía del viaje del {$problems['trip']}", implode('. ', array_slice($lines, 0, 4)) . '.' . ($more > 0 ? " Y {$more} más." : ''), '/reabastecimiento?tab=orders');
        $this->info((count($lines) === 1 ? '1 cosa' : count($lines) . ' cosas') . ' por resolver.');

        return self::SUCCESS;
    }
}

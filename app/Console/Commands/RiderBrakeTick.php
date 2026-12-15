<?php

namespace App\Console\Commands;

use App\Services\Agencies\RiderBrakes;
use Illuminate\Console\Command;

/**
 * S7 «Sin devolver, no sale» (dueño, 15/12/2026): cada hora, la pieza vencida que espera la decisión del dueño más de 48
 * horas deja de frenar a su motorizado («tu demora no castiga a la agencia») y se le avisa al dueño una vez. Solo con el freno
 * encendido. Las reglas, en Agencies\RiderBrakes.
 */
class RiderBrakeTick extends Command
{
    protected $signature = 'riders:avisos';
    protected $description = 'S7: avisa al dueño de las piezas que dejaron de frenar a su motorizado porque esperan su decisión más de 48 horas';

    public function handle(RiderBrakes $brakes): int
    {
        $this->info('Avisos al dueño: ' . $brakes->tick() . '.');

        return self::SUCCESS;
    }
}

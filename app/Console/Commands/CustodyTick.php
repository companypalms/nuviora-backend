<?php

namespace App\Console\Commands;

use App\Services\Inventory\CustodyCases;
use Illuminate\Console\Command;

/**
 * .202 (dueño, 05/12/2026): cada 15 minutos, lo por devolver. Al cierre de cada agencia le avisa lo que falta; lo que pasa un
 * día sin respuesta o vence el plazo extra queda "vencido", y lo vencido le llega a la agencia cada hora mientras trabaja.
 * No hace nada antes del punto cero. Las reglas, en Inventory\CustodyCases.
 */
class CustodyTick extends Command
{
    protected $signature = 'custody:tick';
    protected $description = 'Lo por devolver: el aviso al cierre, lo vencido y el recordatorio de cada hora a la agencia';

    public function handle(CustodyCases $custody): int
    {
        $out = $custody->tick();
        $this->info("Avisadas al cierre: {$out['due']}. Vencidas ahora: {$out['late']}. Recordadas: {$out['reminded']}.");

        return self::SUCCESS;
    }
}

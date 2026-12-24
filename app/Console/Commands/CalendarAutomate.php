<?php

namespace App\Console\Commands;

use App\Services\Calendar\Automation\AutomationBoard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** «Qué automatizar»: cada lunes la IA les busca la manera a las notas que se repiten y a lo que pidió el dueño y quedó sin respuesta. */
class CalendarAutomate extends Command
{
    protected $signature = 'calendar:automatizar';

    protected $description = 'La IA busca cómo automatizar las notas que se repiten y lo que pidió el dueño';

    public function handle(AutomationBoard $board): int
    {
        $r = $board->weekly(CarbonImmutable::now());
        $this->info("Escritas: {$r['done']}. Sin respuesta: {$r['failed']}.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\StoreChat\StoreChatVerdict;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * El chat en las landings (paso 2; dueño 15/12/2026, pregunta 4, la A): cada mañana decide «¿Vende más con el chat?» de cada
 * producto que se mide en la mitad de las visitas (StoreChat\StoreChatVerdict). Con --dry-run dice lo que haría, sin cambiar
 * nada ni avisar.
 */
class StoreChatVerdictCommand extends Command
{
    protected $signature = 'tienda:chat-veredicto {--dry-run : Dice lo que haría, sin cambiar nada ni avisar}';

    protected $description = 'Chat de la tienda: si vende igual o más con el chat pasa a todos; si vende 15 % menos, se apaga solo';

    public function handle(StoreChatVerdict $verdict): int
    {
        foreach ($verdict->run(CarbonImmutable::now(), (bool) $this->option('dry-run')) as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}

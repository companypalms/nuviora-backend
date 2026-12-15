<?php

namespace App\Console\Commands;

use App\Services\Storefront\StoreDomains;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * tienda-11 (dueño, 14/12/2026): cada mañana lee en el registro público cuándo vence cada dominio de la tienda y avisa 30, 7 y
 * 1 día antes (Storefront\StoreDomains). Con --dry-run lee las fechas y las muestra, sin guardar ni avisar.
 */
class StoreDomainsCommand extends Command
{
    protected $signature = 'tienda:dominios {--dry-run : Lee las fechas y las muestra, sin guardar ni avisar}';

    protected $description = 'Tienda: cuándo vence cada dominio de la tienda, con aviso 30, 7 y 1 día antes';

    public function handle(StoreDomains $domains): int
    {
        $r = $domains->run(CarbonImmutable::now(), (bool) $this->option('dry-run'));
        if (!$r['enabled']) {
            $this->line('Apagado: «Renovar el dominio» está apagado en «Tu día» › «Recordatorios fijos». No se leyó ningún dominio.');

            return self::SUCCESS;
        }
        if ($r['lines'] === []) {
            $this->line('Ningún dominio para mirar todavía.');
        }
        foreach ($r['lines'] as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}

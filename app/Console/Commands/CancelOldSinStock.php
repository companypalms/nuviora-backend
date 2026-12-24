<?php

namespace App\Console\Commands;

use App\Services\Business\Holidays;
use App\Services\Orders\StaleSinStock;
use Illuminate\Console\Command;

/**
 * .198 (dueño, 04/12/2026): cada noche cancela los pedidos que llevan más de 30 días en "Sin Stock" (no los que ya
 * pagaron). `.307` (dueño, 24/12/2026: «que ningún cliente se pase a otro estatus»): ni en un feriado ni en la madrugada que le sigue,
 * porque nadie pudo atenderlos; se cancelan la noche después de volver a trabajar. Con --dry-run solo dice cuántos cancelaría, sin cambiar nada. Las reglas, en Orders\StaleSinStock.
 */
class CancelOldSinStock extends Command
{
    protected $signature = 'orders:cancel-old-sin-stock {--dry-run : Solo cuenta, sin cambiar nada}';
    protected $description = 'Cancela los pedidos que llevan más de 30 días en "Sin Stock" (los que ya pagaron no)';

    public function handle(StaleSinStock $stale): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (!$dryRun && (Holidays::isHoliday(now()) || Holidays::isHoliday(now()->subDay()))) {
            $this->info('Feriado: hoy no se cancela nada. Sigue la noche después de volver a trabajar.');

            return self::SUCCESS;
        }
        $result = $stale->run($dryRun);

        $this->info(($dryRun ? 'Se cancelarían: ' : 'Cancelados: ') . $result['cancelled']
            . ". Ya pagaron y siguen esperando (no se tocan): {$result['paid']}." . ($dryRun ? ' No se cambió nada.' : ''));

        return self::SUCCESS;
    }
}

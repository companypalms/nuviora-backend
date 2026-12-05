<?php

namespace App\Console\Commands;

use App\Services\Inventory\DailySnapshot;
use Illuminate\Console\Command;

/**
 * .203 (dueño, 05/12/2026): la foto diaria del stock, a las 11:55 p. m. de Venezuela. La primera vez (sin ninguna foto)
 * rellena sola los 60 días anteriores. Las reglas, en Inventory\DailySnapshot.
 */
class DailySnapshotCommand extends Command
{
    protected $signature = 'inventory:foto-diaria {--backfill= : rehacer estos días anteriores (solo los que no tienen foto)}';
    protected $description = 'La foto diaria del stock por almacén, producto y talla (y el relleno de los días anteriores)';

    public function handle(DailySnapshot $snapshot): int
    {
        $days = $this->option('backfill') !== null ? (int) $this->option('backfill') : ($snapshot->isEmpty() ? DailySnapshot::BACKFILL_DAYS : 0);
        if ($days > 0) {
            $this->info('Días anteriores rellenados: ' . $snapshot->backfill($days) . '.');
        }
        $this->info('Foto de hoy: ' . $snapshot->take() . ' filas. Borradas por viejas: ' . $snapshot->prune() . '.');

        return self::SUCCESS;
    }
}

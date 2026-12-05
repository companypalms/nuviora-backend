<?php

namespace App\Console\Commands;

use App\Services\Inventory\HoldRelease;
use Illuminate\Console\Command;

/**
 * .201 (dueño, 05/12/2026): cada hora suelta las piezas que ya deberían estar libres: las de "Programado para otro día" y
 * las que llevan más de 48 horas apartadas en la bodega. No hace nada antes del punto cero. Las reglas, en
 * Inventory\HoldRelease.
 */
class ReleaseHolds extends Command
{
    protected $signature = 'orders:soltar-apartados';
    protected $description = 'Suelta las piezas apartadas de más (Programado para otro día y más de 48 horas en la bodega)';

    public function handle(HoldRelease $release): int
    {
        $this->info("Piezas que volvieron a la venta: {$release->run()}.");

        return self::SUCCESS;
    }
}

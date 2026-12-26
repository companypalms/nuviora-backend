<?php

namespace App\Console\Commands;

use App\Services\Agencies\WorkingHours;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Fran (2026-10-17): las órdenes que no pasaron a vendedora porque su ciudad estaba apagada o fuera de horario se
 * reparten en cuanto vuelve a trabajar. Corre cada minuto (para el horario); al encender una ciudad o agencia también.
 */
class ReleaseWaitingCityOrders extends Command
{
    protected $signature = 'agencies:release-waiting';

    protected $description = 'Reparte las órdenes que esperaban que su ciudad volviera a trabajar';

    public function handle(WorkingHours $hours): int
    {
        // 25/12/2026 (dueño): la agencia que ya dejó todo en orden se anota (y no se vuelve a frenar hasta el próximo inventario completo)
        rescue(fn () => app(\App\Services\Inventory\ReadyToStart::class)->settle());
        // 23/12/2026 (dueño): primero se avisa a n8n de los que esperaban la firma del inventario («Nuevo»), y después se reparten
        $told = app(\App\Services\Inventory\InventoryPause::class)->release();
        if ($told > 0) {
            Log::info("agencies:release-waiting: {$told} avisos a n8n al firmar la agencia su inventario.");
        }
        $released = $hours->release();
        if ($released > 0) {
            Log::info("agencies:release-waiting: {$released} órdenes repartidas al volver a trabajar su ciudad.");
        }
        // .307 (dueño, 24/12/2026): en un feriado, a los que siguen esperando la firma se les dice cuándo les escribimos.
        // Al final: si WhatsApp tarda, el reparto ya salió
        $noticed = rescue(fn () => app(\App\Services\Inventory\HolidayNotice::class)->run(app(\App\Services\Inventory\InventoryPause::class)->heldIds()), 0);
        if ($noticed > 0) {
            Log::info("agencies:release-waiting: {$noticed} avisos de feriado a clientes cuya agencia no ha firmado.");
        }

        return self::SUCCESS;
    }
}

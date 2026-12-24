<?php

namespace App\Console\Commands;

use App\Services\Replenishment\OwnerBell;
use App\Services\Replenishment\PlanService;
use App\Services\Replenishment\ReplenishmentConfig;
use App\Services\Replenishment\TripDays;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * El plan del día del pedido (dueño, 24/12/2026): la mercancía de cada viaje se pide el día de trabajo anterior. Ese día, a las
 * 7:00 a. m., el plan sale solo y al dueño le llega el aviso. No se aprueba solo: aprobar sigue siendo del Admin (§89, §130).
 * Antes (Módulo 5, §66, §107) salía a las 9:00 p. m. de la noche anterior al viaje: ya era tarde para comprar.
 */
class ReplenishmentAutoPlan extends Command
{
    protected $signature = 'replenishment:auto-plan';

    protected $description = 'Genera el plan de inventario el día en que se pide la mercancía de un viaje, si está activado';

    public function handle(ReplenishmentConfig $config, PlanService $plans, TripDays $trips): int
    {
        if (!(int) $config->settings()['order_day_plan']) {
            $this->info('El plan del día del pedido está apagado.');

            return self::SUCCESS;
        }
        $trip = $trips->tripToOrderOn(now()->toDateString());
        if (!$trip) {
            $this->info('Hoy no toca pedir mercancía.');

            return self::SUCCESS;
        }
        // Nunca reemplaza el que el dueño está corrigiendo, ni pide otra vez lo que ya se aprobó hoy
        $last = DB::table('inventory_forecasts')->orderByDesc('id')->first();
        if ($last && (PlanService::state($last) === 'live' || ($last->approved_at && substr((string) $last->approved_at, 0, 10) === now()->toDateString()))) {
            $this->info("El plan #{$last->id} sigue vigente o se aprobó hoy: no se genera otro.");

            return self::SUCCESS;
        }
        $plan = $plans->generate();
        $label = TripDays::label($trip);
        OwnerBell::ring('El plan del viaje está listo', "Hoy se pide la mercancía del viaje del {$label}. Míralo y apruébalo para escribirles a los proveedores.", '/reabastecimiento');
        $this->info("Plan #{$plan['id']} generado para el viaje del {$label}.");

        return self::SUCCESS;
    }
}

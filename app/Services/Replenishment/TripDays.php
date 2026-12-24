<?php

namespace App\Services\Replenishment;

use App\Models\ReplenishmentRoute;
use App\Services\Business\Holidays;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

/**
 * Qué día sale el chofer y qué día hay que pedir la mercancía (dueño, 24/12/2026: «escribirle a los proveedores el día
 * anterior… para que el día siguiente el chofer vaya, retire y no tenga que esperar»). Los días de viaje son los «días
 * habituales» de las rutas activas. Se pide el día de trabajo anterior: ni domingo ni feriado.
 */
class TripDays
{
    private const DAY_NAMES = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];

    /** Hasta dónde se mira: dos semanas de feriados seguidas no existen. */
    private const LOOK_DAYS = 21;

    /** @return list<int> 1 = lunes … 7 = domingo */
    public function days(): array
    {
        return ReplenishmentRoute::where('is_active', true)->get(['usual_days'])->flatMap(fn ($r) => (array) $r->usual_days)
            ->map(fn ($d) => (int) $d)->filter(fn ($d) => $d >= 1 && $d <= 7)->unique()->sort()->values()->all();
    }

    /** El primer viaje después de ese día (un feriado no hay viaje). Null si las rutas no tienen días. */
    public function nextAfter(CarbonImmutable|string $day): ?CarbonImmutable
    {
        $days = $this->days();
        $from = CarbonImmutable::parse($day)->startOfDay();
        for ($i = 1; $days !== [] && $i <= self::LOOK_DAYS; $i++) {
            $d = $from->addDays($i);
            if (in_array($d->isoWeekday(), $days, true) && !Holidays::isHoliday($d->toDateString())) {
                return $d;
            }
        }

        return null;
    }

    /** El día en que se pide lo de ese viaje. */
    public function orderDay(CarbonImmutable $trip): CarbonImmutable
    {
        $holidays = Holidays::dates();
        $d = $trip->startOfDay()->subDay();
        for ($i = 0; $i < self::LOOK_DAYS && !Schedule::isWorkday($d, $holidays); $i++) {
            $d = $d->subDay();
        }

        return $d;
    }

    /** El viaje cuya mercancía se pide ese día, o null si ese día no toca pedir. */
    public function tripToOrderOn(CarbonImmutable|string $day): ?CarbonImmutable
    {
        $day = CarbonImmutable::parse($day)->startOfDay();
        $trip = $this->nextAfter($day);

        return $trip && $this->orderDay($trip)->isSameDay($day) ? $trip : null;
    }

    /** «martes 29/12» */
    public static function label(CarbonImmutable|string $day): string
    {
        $d = CarbonImmutable::parse($day);

        return self::DAY_NAMES[$d->isoWeekday()] . ' ' . $d->format('d/m');
    }
}

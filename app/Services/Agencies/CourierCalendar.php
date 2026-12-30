<?php

namespace App\Services\Agencies;

use App\Services\Business\Holidays;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Carbon;

/**
 * Qué día sale cada encomienda (dueño, 30/12/2026; FICHA-ENCOMIENDAS-DOS-VIAJES, paso 1): los días de viaje, la hora en que se cierra
 * la lista y la hora de salida. Todo en la hora de Venezuela. Los feriados (Business\Holidays) no hay viaje.
 */
final class CourierCalendar
{
    private const DAYS = [1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];

    /** @param list<int> $days 1 = lunes … 7 = domingo */
    public function __construct(public readonly string $cutoff, public readonly string $time, public readonly array $days)
    {
    }

    public static function fromSettings(?array $s = null): self
    {
        $s ??= StorefrontCatalog::settings();

        return new self($s['courier_cutoff'], $s['courier_trip_time'], $s['courier_trip_days']);
    }

    public function isTripDay(Carbon $day): bool
    {
        return in_array(self::local($day)->dayOfWeekIso, $this->days, true) && !Holidays::isHoliday($day);
    }

    public function cutoffOf(Carbon $day): Carbon
    {
        return self::local($day)->setTimeFromTimeString($this->cutoff);
    }

    /** El primer día de viaje desde ese (él incluido). */
    public function dayFrom(Carbon $day): Carbon
    {
        $d = self::local($day)->startOfDay();
        for ($i = 0; $i < 60 && !$this->isTripDay($d); $i++) {
            $d->addDay();
        }

        return $d;
    }

    /** El día de viaje después de ese. */
    public function dayAfter(Carbon $day): Carbon
    {
        return $this->dayFrom(self::local($day)->addDay());
    }

    /** En cuál viaje entra lo que quedó listo en ese momento: justo a la hora del cierre todavía entra. */
    public function dayFor(Carbon $ready): Carbon
    {
        $day = $this->dayFrom($ready);

        return self::local($ready)->isSameDay($day) && self::local($ready)->gt($this->cutoffOf($day)) ? $this->dayAfter($day) : $day;
    }

    /** «hoy», «mañana», «el lunes 04/01». */
    public static function label(Carbon $day): string
    {
        $d = self::local($day)->startOfDay();
        $today = self::local(now())->startOfDay();

        return match (true) {
            $d->isSameDay($today) => 'hoy',
            $d->isSameDay($today->copy()->addDay()) => 'mañana',
            default => 'el ' . self::DAYS[$d->dayOfWeekIso] . ' ' . $d->format('d/m'),
        };
    }

    /** «11:00 AM» */
    public static function clock(string|Carbon $time): string
    {
        return (is_string($time) ? Carbon::createFromFormat('H:i', $time) : self::local($time))->format('g:i A');
    }

    private static function local(Carbon $at): Carbon
    {
        return $at->copy()->setTimezone(config('app.timezone'));
    }
}

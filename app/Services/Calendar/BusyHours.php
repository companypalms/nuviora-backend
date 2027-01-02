<?php

namespace App\Services\Calendar;

use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\Rules\DayHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Las horas en que el dueño ya está ocupado fuera del trabajo (02/01/2027, dueño: «esta aplicación le va a decir al calendario de
 * Nuviora qué horarios ya tengo ocupado en el día para que él organice el día en los horarios libres»). Las manda su app personal,
 * «1 %», con un código que se crea y se borra en «Tu día»: solo de qué hora a qué hora, nunca con qué.
 *
 * Va en la tabla settings, en una fila propia: el código (solo su huella), cuándo se creó, la última vez que llegó algo y las horas.
 * Cada envío reemplaza al anterior. Sin código o sin horas para un día, «Tu día» funciona como siempre.
 */
class BusyHours
{
    public const SETTING = 'calendar_busy';

    /** Cuántos días de más, antes y después de hoy, se aceptan. */
    public const DAYS_BACK = 2;

    public const DAYS_AHEAD = 31;

    public function __construct(private CalendarSettings $settings)
    {
    }

    private function get(): array
    {
        $saved = Setting::get(self::SETTING);

        return is_array($saved) ? $saved : [];
    }

    /** Lo que ve el dueño: si está conectada y cuándo llegó lo último. @return array{linked: bool, seen_at: ?string, sending: bool} */
    public function state(): array
    {
        $saved = $this->get();

        return ['linked' => isset($saved['key']), 'seen_at' => $saved['seen_at'] ?? null, 'sending' => ($saved['hours'] ?? []) !== []];
    }

    /** Crea el código de conexión (se ve una sola vez; el de antes deja de valer). */
    public function link(User $by, CarbonImmutable $now): string
    {
        $key = 'horario_' . Str::random(48);
        Setting::set(self::SETTING, ['key' => hash('sha256', $key), 'made_at' => $now->toIso8601String(), 'by' => $by->id, 'seen_at' => null, 'hours' => []]);
        Calendar::forgetToday();

        return $key;
    }

    /** Desconecta la app: borra el código y las horas. */
    public function unlink(): void
    {
        Setting::where('key', self::SETTING)->delete();
        Calendar::forgetToday();
    }

    public function accepts(string $key): bool
    {
        $mine = $this->get()['key'] ?? null;

        return is_string($mine) && $mine !== '' && $key !== '' && hash_equals($mine, hash('sha256', $key));
    }

    /**
     * Guarda las horas que llegaron, en lugar de las de antes (vacío: deja de estar ocupado).
     *
     * @param list<array{start: string, end: string}> $hours con su zona ("2027-01-04T07:00:00+00:00")
     * @return int cuántas quedaron
     */
    public function receive(array $hours, CarbonImmutable $now): int
    {
        [$from, $to] = [$now->subDays(self::DAYS_BACK)->getTimestamp(), $now->addDays(self::DAYS_AHEAD)->getTimestamp()];
        $rows = [];
        foreach ($hours as $h) {
            [$start, $end] = [CarbonImmutable::parse($h['start'])->getTimestamp(), CarbonImmutable::parse($h['end'])->getTimestamp()];
            if ($end > $start && $end > $from && $start < $to) {
                $rows[] = [$start, $end];
            }
        }
        $saved = $this->get();
        if (!isset($saved['key'])) {
            return 0; // se desconectó mientras llegaba
        }
        $rows = self::joined($rows);
        Setting::set(self::SETTING, ['seen_at' => $now->toIso8601String(), 'hours' => $rows] + $saved);
        Calendar::forgetToday();

        return count($rows);
    }

    /** Las horas ocupadas de un día, en minutos de la hora del dueño y entre las 7:00 y las 19:00. @return list<array{0: int, 1: int}> */
    public function on(string $date): array
    {
        return $this->days([$date])[$date] ?? [];
    }

    /** Lo mismo para varios días (solo salen los que tienen algo). @return array<string, list<array{0: int, 1: int}>> */
    public function days(array $dates): array
    {
        $hours = $this->get()['hours'] ?? [];
        if ($hours === []) {
            return [];
        }
        $zone = $this->settings->timezone();
        $spans = array_map(fn (array $h) => [CarbonImmutable::createFromTimestamp($h[0], $zone), CarbonImmutable::createFromTimestamp($h[1], $zone)], $hours);
        $out = [];
        foreach ($dates as $date) {
            $at = fn (CarbonImmutable $t) => match ($t->toDateString() <=> $date) {
                -1 => 0,
                1 => 1440,
                default => $t->hour * 60 + $t->minute,
            };
            foreach ($spans as [$start, $end]) {
                [$a, $b] = [max(DayHours::START, $at($start)), min(DayHours::END, $at($end))];
                if ($b > $a) {
                    $out[$date][] = [$a, $b];
                }
            }
        }

        return $out;
    }

    /** En orden, y las que se tocan o se pisan, en una sola: así no se sabe dónde acaba una cosa y empieza otra. */
    private static function joined(array $rows): array
    {
        sort($rows);
        $out = [];
        foreach ($rows as $row) {
            $last = count($out) - 1;
            if ($last >= 0 && $row[0] <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $row[1]);
            } else {
                $out[] = $row;
            }
        }

        return $out;
    }
}

<?php

namespace App\Services\Calendar\Rules;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Las fechas del calendario del dueño (Etapa 3): en qué días aparece cada cosa. PHP puro, para probarlo sin la aplicación.
 *
 * Reglas del dueño (entrevista del 2026-10-29):
 * - Los domingos no se trabaja: lo que se repite y cae domingo se corre. Un pago se adelanta al sábado (para no pagar
 *   tarde); una tarea o una revisión pasa al lunes.
 * - Lo que el dueño anota para un solo día queda en el día que eligió, aunque sea domingo: lo eligió él.
 * - "Cada mes, el día 31" en un mes de 30 días es el último del mes; "el 15 y el último" es el 15 y el último día.
 * - Las tareas de todos los días van de lunes a sábado (el domingo no aparecen) y no se acumulan: la de hoy reemplaza a
 *   la de ayer. Lo demás (lo semanal, lo mensual, los pagos y las notas) sí queda atrasado hasta que se haga.
 *
 * `.129` (dueño, 2026-11-10: "más opciones de cuándo quiero que se repita: si todos los días, si dos días a la semana, si en
 * un rango de fechas"): todos los días (de lunes a sábado, y no se acumula, como las tareas de todos los días), los días de
 * la semana que marque cada 1 a 4 semanas (el domingo que marca él se queda el domingo), y cada 2 a 60 días.
 *
 * 24/12/2026 (dueño: «de lunes a viernes, o los lunes, miércoles y viernes… mucha flexibilidad»): «el primer jueves» o «el
 * último viernes» de cada mes ('monthly_weekday': repeat_days = el día, repeat_every = cuál, 5 = el último). Y lo que se hace
 * cinco días o más por semana, todas las semanas, es rutina (isRoutine): como lo de todos los días, el feriado no sale (no se
 * junta con la del día siguiente) y no se acumula.
 *
 * Cada aparición tiene dos fechas: "due" es el día que le toca de verdad (con esa se tilda, así no cambia si cambia la
 * regla del domingo) y "date" es el día en que se muestra.
 *
 * Ajuste del dueño (15/12/2026, por el chat: «Tu día» no sale los feriados: «ni la rutina, ni el bloque de Meta Ads, ni los
 * pagos»): un feriado de la lista «business.holidays» (Business\Holidays; hoy 24/12, 25/12, 31/12 y 01/01) es como un
 * domingo. Lo de todos los días ('daily') no sale; lo que sale también el domingo ('all_days', «La landing no abre», .243)
 * sale también el feriado; lo que se repite y cae feriado se corre igual que el domingo, saltando también los
 * domingos y los otros feriados (un pago al día de trabajo anterior: el del 25/12 al 23/12; una tarea o una revisión al
 * siguiente: la del 25/12 al sábado 26/12); y «el último día hábil» no es un feriado (el de diciembre es el 30). Como el
 * domingo, no se corre lo de un solo día (lo eligió el dueño). A diferencia del domingo, una nota de «algunos días de la
 * semana» sí se corre si su día cae feriado (el dueño marcó el jueves, no la Navidad). La lista llega como parámetro
 * ($holidays, fechas «AAAA-MM-DD»): sin ella, todo es como antes.
 */
final class Schedule
{
    /** Cuántos días se mira de más a cada lado con feriados: un pago o una tarea se puede correr hasta 3 días (feriados seguidos y el domingo). */
    private const HOLIDAY_REACH = 4;

    /** Cómo puede repetir el dueño una nota. "last_workday" es solo de los recordatorios del sistema. */
    public const REPEATS = [
        'none' => 'Solo ese día',
        'daily' => 'Todos los días (de lunes a sábado)',
        'weekly' => 'Algunos días de la semana',
        'every_days' => 'Cada cierto número de días',
        'monthly' => 'Cada mes',
        'monthly_weekday' => 'Cada mes, el primer lunes, el último viernes…',
        'twice_monthly' => 'El 15 y el último de cada mes',
    ];

    /** Cuál del mes en 'monthly_weekday'. */
    public const NTH = [1 => 'primer', 2 => 'segundo', 3 => 'tercer', 4 => 'cuarto', 5 => 'último'];

    /** Pago, tarea o revisión de números: cambia el color y la regla del domingo. */
    public const TYPES = ['payment' => 'Pago', 'task' => 'Tarea', 'review' => 'Revisión'];

    public const WEEKDAYS = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];

    /** Los que solo usan los recordatorios del sistema. 'all_days' (tienda-11): todos los días, también el domingo, sin correrse. */
    private const SYSTEM_REPEATS = ['daily', 'last_workday', 'all_days'];

    /**
     * Las apariciones de un patrón que se muestran entre dos días (incluidos), ya corridas por la regla del domingo.
     *
     * @param array{repeat: string, start: string, until?: ?string, type: string, weekday?: ?int, day?: ?int, days?: ?list<int>, every?: ?int} $pattern
     *        start: desde qué día existe (y, si no se dice otra cosa, de él salen el día de la semana y el del mes).
     *        days: `.129`, los días de la semana que marcó el dueño (1 = lunes … 7 = domingo); every: cada cuántas semanas o días.
     * @param list<string> $holidays ajuste del 15/12/2026: los feriados («AAAA-MM-DD»), que son como un domingo
     * @return list<array{date: string, due: string, moved: bool}>
     */
    public static function dates(array $pattern, CarbonImmutable $from, CarbonImmutable $to, array $holidays = []): array
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();
        $start = CarbonImmutable::parse($pattern['start'])->startOfDay();
        $until = !empty($pattern['until']) ? CarbonImmutable::parse($pattern['until'])->startOfDay() : null;
        $repeat = $pattern['repeat'];

        // Un día de más a cada lado: un domingo corrido puede caer adentro del rango (con feriados, hasta HOLIDAY_REACH)
        $reach = self::reach($holidays);
        $lo = $from->subDays($reach)->max($start);
        $hi = $to->addDays($reach);
        if ($until && $until->lt($hi)) {
            $hi = $until;
        }
        if ($lo->gt($hi)) {
            return [];
        }

        $out = [];
        // .129: el domingo que marcó el dueño entre los días de la semana se queda el domingo: lo eligió él
        $keepSunday = in_array($repeat, ['weekly', 'monthly_weekday'], true) && !empty($pattern['days']);
        $routine = self::isRoutine($pattern);
        foreach (self::dueDates($repeat, $pattern, $start, $lo, $hi, $holidays) as $due) {
            if ($routine && in_array($due->toDateString(), $holidays, true)) {
                continue;
            }
            $date = $routine ? $due : self::shift($due, $repeat, $pattern['type'], $holidays, $keepSunday);
            if ($date->gte($from) && $date->lte($to)) {
                $out[] = ['date' => $date->toDateString(), 'due' => $due->toDateString(), 'moved' => !$date->eq($due)];
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['date'], $b['date']));

        return $out;
    }

    /** Si una cosa tiene una aparición que le toca ese día (para tildarla: no se tilda un día que no le corresponde). */
    public static function isDue(array $pattern, string $due, array $holidays = []): bool
    {
        $day = CarbonImmutable::parse($due);
        $reach = self::reach($holidays) + 1;
        foreach (self::dates($pattern, $day->subDays($reach), $day->addDays($reach), $holidays) as $d) {
            if ($d['due'] === $due) {
                return true;
            }
        }

        return false;
    }

    /**
     * El domingo: el pago se adelanta al sábado, lo demás pasa al lunes. Lo de un solo día no se corre.
     * Ajuste del 15/12/2026: un feriado ($holidays) también: el pago se adelanta al día de trabajo anterior y lo demás pasa al
     * siguiente, saltando domingos y feriados (sin feriados, es lo de siempre). $keepSunday: el domingo que marcó el dueño en
     * una nota de «algunos días de la semana» se queda el domingo (.129); si cae feriado, se corre igual.
     */
    public static function shift(CarbonImmutable $due, string $repeat, string $type, array $holidays = [], bool $keepSunday = false): CarbonImmutable
    {
        if ($repeat === 'none' || in_array($repeat, self::SYSTEM_REPEATS, true)) {
            return $due;
        }
        $off = fn (CarbonImmutable $d) => ($d->isSunday() && !$keepSunday) || in_array($d->toDateString(), $holidays, true);
        $date = $due;
        for ($i = 0; $i < 7 && $off($date); $i++) {
            $date = $type === 'payment' ? $date->subDay() : $date->addDay();
        }

        return $date;
    }

    /** Ajuste del 15/12/2026: ¿se trabaja ese día? (ni domingo ni feriado). */
    public static function isWorkday(CarbonImmutable $day, array $holidays = []): bool
    {
        return !$day->isSunday() && !in_array($day->toDateString(), $holidays, true);
    }

    /** 24/12/2026: lo que se hace casi todos los días (cinco o más por semana, todas las semanas): la de hoy reemplaza a la de ayer. */
    public static function isRoutine(array $pattern): bool
    {
        return $pattern['repeat'] === 'daily'
            || ($pattern['repeat'] === 'weekly' && count($pattern['days'] ?? []) >= 5 && (int) ($pattern['every'] ?? 1) <= 1);
    }

    /**
     * El estado de una aparición: hecha o descartada (si se marcó); si no, pendiente, o atrasada si su día ya pasó. Las
     * que no se acumulan (las de todos los días) quedan "missed": pasaron sin hacerse, pero ya no se piden.
     */
    public static function status(?string $mark, string $date, string $today, bool $accumulates): string
    {
        if ($mark === 'done' || $mark === 'dismissed') {
            return $mark;
        }
        if ($date >= $today) {
            return 'pending';
        }

        return $accumulates ? 'overdue' : 'missed';
    }

    /**
     * Una aparición en una frase, para leerla sin mirar la pantalla (la usará el asistente de IA): lo que es, si se corrió
     * por un domingo y cómo está. "Pago: Editores. El 15/11 cae domingo: se adelantó al sábado. Atrasado: era del sábado 14/11."
     */
    public static function sentence(string $text, string $date, string $due, string $status): string
    {
        if ($due !== $date) {
            $text .= ' ' . self::movedText($due, $date);
        }

        return $text . match ($status) {
            'done' => ' Hecho.',
            'dismissed' => ' Descartado.',
            'overdue' => ' Atrasado: era del ' . self::dayName($date) . '.',
            'missed' => ' Ese día pasó sin hacerse.',
            default => '',
        };
    }

    /** "Cada semana, los jueves", "Cada mes, el día 5", "El 15 y el último de cada mes"… con "hasta" si termina. */
    public static function label(array $pattern): string
    {
        $start = CarbonImmutable::parse($pattern['start']);
        $label = match ($pattern['repeat']) {
            'none' => 'Solo el ' . $start->format('d/m/Y'),
            'weekly' => self::weeklyLabel(($pattern['days'] ?? null) ?: [(int) ($pattern['weekday'] ?? $start->dayOfWeekIso)], (int) ($pattern['every'] ?? 1)),
            'every_days' => 'Cada ' . max(2, (int) ($pattern['every'] ?? 2)) . ' días, desde el ' . $start->format('d/m/Y'),
            'monthly' => self::monthlyLabel((int) ($pattern['day'] ?? $start->day)),
            'monthly_weekday' => 'Cada mes, el ' . (self::NTH[(int) ($pattern['every'] ?? 1)] ?? 'primer') . ' ' . self::WEEKDAYS[(int) (($pattern['days'] ?? [])[0] ?? $start->dayOfWeekIso)],
            'twice_monthly' => 'El 15 y el último de cada mes',
            'daily' => 'De lunes a sábado',
            'all_days' => 'Todos los días, también el domingo',
            'last_workday' => 'El último día hábil de cada mes',
            default => '',
        };
        if ($pattern['repeat'] !== 'none' && !empty($pattern['until'])) {
            $label .= ', hasta el ' . CarbonImmutable::parse($pattern['until'])->format('d/m/Y');
        }

        return $label;
    }

    /** "jueves 5/11" (para los textos). */
    public static function dayName(string $ymd): string
    {
        $d = CarbonImmutable::parse($ymd);

        return self::WEEKDAYS[$d->dayOfWeekIso] . ' ' . $d->format('j/n');
    }

    /**
     * Por qué se corrió: "El 15 cae domingo: se adelantó al sábado." Ajuste del 15/12/2026: el feriado dice a qué día
     * ("El 25/12 es feriado: se adelantó al miércoles 23/12."), y también el domingo que saltó un feriado.
     */
    public static function movedText(string $due, string $date): string
    {
        $d = CarbonImmutable::parse($due);
        $to = CarbonImmutable::parse($date);
        if ($d->isSunday() && abs((int) round($d->diffInDays($to))) === 1) {
            return 'El ' . $d->format('j/n') . ' cae domingo: ' . ($to->lt($d) ? 'se adelantó al sábado.' : 'pasó al lunes.');
        }

        return 'El ' . $d->format('j/n') . ($d->isSunday() ? ' cae domingo: ' : ' es feriado: ') . ($to->lt($d) ? 'se adelantó al ' : 'pasó al ') . self::dayName($date) . '.';
    }

    /**
     * Cuántos días se mira de más a cada lado para encontrar lo que se corrió: 1 por el domingo; con feriados, HOLIDAY_REACH.
     * La usan Calendar\Calendar y el asistente al tildar (CalendarMarkTool).
     */
    public static function reach(array $holidays): int
    {
        return $holidays === [] ? 1 : self::HOLIDAY_REACH;
    }

    /** @return list<CarbonImmutable> los días que le tocan, entre lo y hi (incluidos), sin correr. */
    private static function dueDates(string $repeat, array $pattern, CarbonImmutable $start, CarbonImmutable $lo, CarbonImmutable $hi, array $holidays = []): array
    {
        $days = [];
        switch ($repeat) {
            case 'none':
                if ($start->gte($lo) && $start->lte($hi)) {
                    $days[] = $start;
                }
                break;
            case 'weekly':
                // .129: los días que marcó el dueño (en las de antes, el de la fecha de inicio), cada 1 a 4 semanas desde la de inicio
                $weekdays = ($pattern['days'] ?? null) ?: [(int) ($pattern['weekday'] ?? $start->dayOfWeekIso)];
                $every = max(1, (int) ($pattern['every'] ?? 1));
                $week0 = $start->startOfWeek(CarbonInterface::MONDAY);
                for ($d = $lo; $d->lte($hi); $d = $d->addDay()) {
                    $week = intdiv((int) round(abs($week0->diffInDays($d->startOfWeek(CarbonInterface::MONDAY)))), 7);
                    if (in_array($d->dayOfWeekIso, $weekdays, true) && $week % $every === 0) {
                        $days[] = $d;
                    }
                }
                break;
            case 'every_days':
                $every = max(2, (int) ($pattern['every'] ?? 2));
                for ($d = $lo; $d->lte($hi); $d = $d->addDay()) {
                    if ((int) round(abs($start->diffInDays($d))) % $every === 0) {
                        $days[] = $d;
                    }
                }
                break;
            case 'daily':
                // ajuste del 15/12/2026: ni el domingo ni un feriado
                for ($d = $lo; $d->lte($hi); $d = $d->addDay()) {
                    if (self::isWorkday($d, $holidays)) {
                        $days[] = $d;
                    }
                }
                break;
            case 'all_days':
                for ($d = $lo; $d->lte($hi); $d = $d->addDay()) {
                    $days[] = $d;
                }
                break;
            case 'monthly':
            case 'monthly_weekday':
            case 'twice_monthly':
            case 'last_workday':
                for ($m = $lo->startOfMonth(); $m->lte($hi); $m = $m->addMonthNoOverflow()) {
                    foreach (self::monthDays($repeat, $pattern, $start, $m, $holidays) as $d) {
                        if ($d->gte($lo) && $d->lte($hi)) {
                            $days[] = $d;
                        }
                    }
                }
                break;
        }

        return $days;
    }

    /** @return list<CarbonImmutable> */
    private static function monthDays(string $repeat, array $pattern, CarbonImmutable $start, CarbonImmutable $month, array $holidays = []): array
    {
        $last = $month->endOfMonth()->startOfDay();
        // ajuste del 15/12/2026: el último día hábil tampoco es un feriado (el de diciembre de 2026 es el 30)
        $workday = $last;
        for ($i = 0; $i < 7 && !self::isWorkday($workday, $holidays); $i++) {
            $workday = $workday->subDay();
        }

        return match ($repeat) {
            'monthly' => [$month->addDays(min((int) ($pattern['day'] ?? $start->day), $month->daysInMonth) - 1)],
            'monthly_weekday' => [self::nthWeekday($month, (int) ($pattern['every'] ?? 1), (int) (($pattern['days'] ?? [])[0] ?? $start->dayOfWeekIso))],
            'twice_monthly' => [$month->addDays(14), $last],
            'last_workday' => [$workday],
            default => [],
        };
    }

    /** El primer jueves de ese mes (5: el último). */
    private static function nthWeekday(CarbonImmutable $month, int $nth, int $weekday): CarbonImmutable
    {
        $first = $month->addDays(($weekday - $month->dayOfWeekIso + 7) % 7);
        $day = $first->addWeeks($nth - 1);

        return $day->isSameMonth($month) ? $day : $first->addWeeks(3);
    }

    /** "Cada semana, los jueves", "Cada semana, los martes y jueves", "Cada 2 semanas, los lunes", "De lunes a viernes". */
    private static function weeklyLabel(array $weekdays, int $every): string
    {
        sort($weekdays);
        $range = [5 => 'De lunes a viernes', 6 => 'De lunes a sábado', 7 => 'Todos los días, también el domingo'][count($weekdays)] ?? null;
        if ($range !== null && $weekdays === range(1, count($weekdays))) {
            return $range . ($every > 1 ? ", cada {$every} semanas" : '');
        }
        $names = array_map(fn ($d) => self::plural(self::WEEKDAYS[(int) $d]), $weekdays);
        $list = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' y ' . end($names) : $names[0];

        return ($every > 1 ? "Cada {$every} semanas" : 'Cada semana') . ", los {$list}";
    }

    private static function monthlyLabel(int $day): string
    {
        return $day >= 31 ? 'Cada mes, el último día' : "Cada mes, el día {$day}";
    }

    private static function plural(string $weekday): string
    {
        return in_array($weekday, ['sábado', 'domingo'], true) ? $weekday . 's' : $weekday;
    }
}

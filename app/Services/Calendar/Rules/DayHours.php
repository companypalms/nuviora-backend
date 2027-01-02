<?php

namespace App\Services\Calendar\Rules;

use App\Services\Calendar\CalendarSettings;
use Carbon\CarbonImmutable;

/**
 * «Tu día» por horas (dueño, 24/12/2026). Las cuentas, en PHP puro: a qué hora va cada cosa, qué pasa cuando dos chocan y cómo
 * se llenan los huecos. Las horas son minutos desde la medianoche en la hora del dueño (540 = 9:00).
 *
 * - La hora de un día gana sobre la de «todos los lunes», y esa sobre la de siempre (resolve).
 * - Un bloque es lo que empieza a la misma hora: dura lo que su tarea más larga (blocks).
 * - Soltar una cosa encima de otra las junta; si choca con lo que sigue, lo que sigue se corre; lo que ya no cabe antes de las
 *   19:00 queda sin hora (place).
 * - «Acomodar mi día» llena los huecos en orden y respeta lo que ya tiene hora, salvo lo que quedó antes de la hora en que se
 *   empieza, que ya no se puede hacer a esa hora (arrange).
 *
 * Cada cosa entra como {id, key, title, start: ?int, minutes, open: bool, earliest: ?int, after?: ?int}; lo hecho no se corre ni estorba.
 * after: antes de esa hora no se acomoda sola (espera a que abran en Venezuela), pero el dueño sí la puede poner antes.
 *
 * $taken (02/01/2027): las horas en que el dueño ya está ocupado fuera del trabajo ([desde, hasta]; BusyHours). Nada se acomoda ni se
 * corre ahí; él sí puede poner algo a mano. Vacío: todo sigue como siempre.
 */
final class DayHours
{
    /** El día va de 7:00 a 19:00, de a 15 minutos. */
    public const START = 420;

    public const END = 1140;

    public const STEP = 15;

    /** Lo que se guarda para decir «sin hora» (null es «como diga lo de siempre»). */
    public const NONE = -1;

    /** «Hoy empiezo a las…»: de 7:00 a 16:00, cada media hora. */
    public const LAST_DAY_START = 960;

    public const ALARMS = ['both' => 'Al empezar y al terminar', 'end' => 'Solo al terminar', 'none' => 'Sin alarma'];

    public const SCOPES = ['day', 'weekday', 'always'];

    /** Lo que no se puede hacer antes de que el sistema lo tenga listo, en la hora del negocio. */
    private const READY = ['rule:reconciliation' => '06:00'];

    public static function minutesOf(?string $hm): ?int
    {
        if ($hm === null || !preg_match('/^(\d{1,2}):(\d{2})/', $hm, $m)) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    /** 540 → "09:00" (como se guarda la hora de una nota). */
    public static function hm(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** 540 → "9:00" (como se lee). */
    public static function label(int $minutes): string
    {
        return intdiv($minutes, 60) . ':' . sprintf('%02d', $minutes % 60);
    }

    /** Desde qué hora se puede hacer algo ese día, en la zona del dueño (la conciliación está lista a las 6:00 de Venezuela). */
    public static function earliest(string $itemKey, string $date, string $zone): ?int
    {
        $ready = self::READY[$itemKey] ?? null;

        return $ready === null ? null : self::inZone($date, $ready, $zone);
    }

    /** Una hora del negocio de ese día, en minutos de la zona del dueño (06:00 de Venezuela: 10:00 en Portugal; en verano, 11:00). */
    public static function inZone(string $date, string $businessHm, string $zone): int
    {
        $at = CarbonImmutable::parse("{$date} {$businessHm}", CalendarSettings::BUSINESS_ZONE)->setTimezone($zone);

        return (int) round((CarbonImmutable::parse($at->format('Y-m-d H:i'), 'UTC')->getTimestamp() - CarbonImmutable::parse($date, 'UTC')->getTimestamp()) / 60);
    }

    /**
     * La hora, los minutos, la prioridad y la alarma de una cosa: por cada una gana el día, después el día de la semana y
     * después lo de siempre. "scope" dice de dónde salió la hora.
     *
     * @param array{start?: ?int, minutes?: ?int, priority?: ?string, alarm?: ?string} ...$layers en ese orden, por alcance
     * @return array{start: ?int, minutes: ?int, priority: ?string, alarm: string, scope: ?string}
     */
    public static function resolve(array $day, array $weekday, array $always, ?int $earliest = null): array
    {
        $out = ['start' => null, 'minutes' => null, 'priority' => null, 'alarm' => null, 'scope' => null];
        foreach (['day' => $day, 'weekday' => $weekday, 'always' => $always] as $scope => $layer) {
            foreach (['start', 'minutes', 'priority', 'alarm'] as $field) {
                if ($out[$field] === null && isset($layer[$field])) {
                    $out[$field] = $layer[$field];
                    $out['scope'] = $field === 'start' ? $scope : $out['scope'];
                }
            }
        }
        if ($out['start'] === self::NONE) {
            $out['start'] = null;
        } elseif ($out['start'] !== null && $earliest !== null) {
            $out['start'] = max($out['start'], $earliest);
        }
        $out['alarm'] ??= 'both';

        return $out;
    }

    /**
     * Los bloques con hora, de la mañana a la tarde: lo que empieza a la misma hora va junto y dura lo que la más larga.
     *
     * @param list<array> $items
     * @return list<array{start: int, end: int, items: list<array>}>
     */
    public static function blocks(array $items): array
    {
        $at = [];
        foreach ($items as $item) {
            if ($item['start'] !== null) {
                $at[$item['start']][] = $item;
            }
        }
        ksort($at);

        return array_map(fn (int $s, array $list) => ['start' => $s, 'end' => $s + max(array_column($list, 'minutes')), 'items' => $list], array_keys($at), $at);
    }

    /**
     * Pone una cosa (o un bloque entero, si $ids trae varias) a una hora y corre lo que choca.
     *
     * @param list<array> $items lo del día
     * @param list<string> $ids las que se mueven
     * @param bool $join si se suelta encima de otra, se juntan (false: la otra se corre)
     * @param bool $room hacer sitio (la semana): también se corre la que ya había empezado y chocaba, y ninguna se junta
     * @param list<array{0: int, 1: int}> $taken
     * @return array{start: int, joined: ?string, waited: bool, changes: array<string, ?int>, pushed: list<string>, out: list<string>}
     *         changes: la hora nueva de las demás (null: quedó sin hora); pushed y out: sus títulos
     */
    public static function place(array $items, array $ids, int $start, bool $join = true, bool $room = false, array $taken = []): array
    {
        $mine = array_values(array_filter($items, fn ($i) => in_array($i['id'], $ids, true)));
        $others = array_values(array_filter($items, fn ($i) => $i['open'] && !in_array($i['id'], $ids, true)));
        $length = max(array_column($mine, 'minutes'));
        $earliest = max(array_map(fn ($i) => $i['earliest'] ?? self::START, $mine));
        $was = min(array_map(fn ($i) => $i['start'] ?? $start, $mine));

        $start = max(self::START, min(self::END - $length, intdiv($start, self::STEP) * self::STEP));
        $waited = $start < $earliest;
        $start = max($start, $earliest);
        $joined = null;
        if ($join && !$room) {
            foreach (self::blocks($others) as $b) {
                if ($b['start'] <= $start && $start < $b['end'] && $b['start'] >= $earliest) {
                    $joined = $b['items'][0]['title'];
                    $start = $b['start'];
                    $length = max($length, $b['end'] - $b['start']);
                    $others = array_values(array_filter($others, fn ($i) => $i['start'] !== $b['start']));
                    break;
                }
            }
        }
        [$changes, $pushed, $out] = [[], [], []];
        // Lo que ya quedó puesto: lo que se corre va detrás, y salta lo ocupado sin arrastrar lo que no estorba
        $put = [[$start, self::up($start + $length)]];
        foreach (self::blocks($others) as $b) {
            $before = !$room && ($b['start'] < min($was, $start) || ($join && $b['start'] < $start));
            if ($before || $b['end'] <= $start) {
                continue;
            }
            $hit = array_filter($put, fn ($p) => $b['start'] < $p[1] && $b['end'] > $p[0]);
            if ($hit === []) {
                continue;
            }
            $size = $b['end'] - $b['start'];
            $to = self::spot([...$taken, ...$put], $size, min(array_column($hit, 1)));
            foreach ($b['items'] as $i) {
                $changes[$i['id']] = $to;
                $to === null ? $out[] = $i['title'] : $pushed[] = $i['title'];
            }
            if ($to !== null) {
                $put[] = [$to, self::up($to + $size)];
            }
        }

        return ['start' => $start, 'joined' => $joined, 'waited' => $waited, 'changes' => $changes, 'pushed' => $pushed, 'out' => $out];
    }

    /**
     * «Acomodar mi día»: pone a la primera hora libre, desde $from, lo que no tiene hora y lo que quedó antes de $from sin
     * hacerse. Entra en el orden en que se hace; lo demás no se toca.
     *
     * @param list<array> $items
     * @param list<array{0: int, 1: int}> $taken
     * @return array{changes: array<string, ?int>, out: list<string>}
     */
    public static function arrange(array $items, int $from, array $taken = []): array
    {
        $from = max(self::START, self::up($from));
        $open = array_values(array_filter($items, fn ($i) => $i['open']));
        $kept = [];
        $groups = [];
        foreach ($open as $n => $i) {
            // Lo que ya empezó y todavía corre se queda; lo que terminaba antes de $from ya no se hizo a esa hora
            if ($i['start'] !== null && ($i['start'] >= $from || $i['start'] + $i['minutes'] > $from)) {
                $kept[] = $i;
            } else {
                $groups[$i['start'] === null ? "n{$n}" : "s{$i['start']}"][] = $i;
            }
        }
        $busy = [...$taken, ...array_map(fn ($b) => [$b['start'], $b['end']], self::blocks($kept))];
        [$changes, $out] = [[], []];
        foreach ($groups as $group) {
            $length = max(array_column($group, 'minutes'));
            $spot = self::spot($busy, $length, max($from, ...array_map(fn ($i) => max($i['earliest'] ?? 0, $i['after'] ?? 0), $group)));
            if ($spot !== null) {
                $busy[] = [$spot, $spot + $length];
            }
            foreach ($group as $i) {
                $spot === null ? $out[] = $i['title'] : null;
                if ($spot !== $i['start']) {
                    $changes[$i['id']] = $spot;
                }
            }
        }

        return ['changes' => $changes, 'out' => $out];
    }

    /** La primera hora libre desde $from donde cabe completo algo de esos minutos, con lo que ya tiene hora (null: no cabe). */
    public static function gap(array $items, int $minutes, int $from, array $taken = []): ?int
    {
        $open = array_filter($items, fn ($i) => $i['open'] ?? true);

        return self::spot([...$taken, ...array_map(fn ($b) => [$b['start'], $b['end']], self::blocks(array_values($open)))], $minutes, max(self::START, self::up($from)));
    }

    /** Cuántos minutos libres quedan desde $from hasta las 19:00, sin las horas ocupadas (que no se pisan entre sí). */
    public static function free(int $from, array $taken = []): int
    {
        $from = max(self::START, $from);
        $busy = array_sum(array_map(fn ($b) => max(0, min(self::END, $b[1]) - max($from, $b[0])), $taken));

        return max(0, self::END - $from - $busy);
    }

    /** @param list<array{0: int, 1: int}> $busy */
    private static function spot(array $busy, int $length, int $from): ?int
    {
        for ($t = $from; $t + $length <= self::END; $t += self::STEP) {
            if (!array_filter($busy, fn ($b) => $t < $b[1] && $t + $length > $b[0])) {
                return $t;
            }
        }

        return null;
    }

    /**
     * «Una u otra»: hecha una, las demás de su bloque quedan sin hora.
     *
     * @param list<array> $items con "done": si se hizo (descartada no cuenta)
     * @param array<string, true> $choices los grupos en que se hace una o la otra (groupKey)
     * @return array<string, string> id de la que quedó libre => el título de la que se hizo
     */
    public static function freed(array $items, array $choices): array
    {
        $free = [];
        foreach (self::blocks($items) as $b) {
            if (count($b['items']) < 2 || !isset($choices[self::groupKey(array_column($b['items'], 'key'))])) {
                continue;
            }
            $done = array_values(array_filter($b['items'], fn ($i) => $i['done'] ?? false));
            foreach ($done === [] ? [] : $b['items'] as $i) {
                if ($i['open']) {
                    $free[$i['id']] = $done[0]['title'];
                }
            }
        }

        return $free;
    }

    /** Las del bloque, en una sola clave que no depende del orden. */
    public static function groupKey(array $itemKeys): string
    {
        $keys = array_values(array_unique($itemKeys));
        sort($keys);

        return implode(',', $keys);
    }

    /** Qué está mal en lo que llegó (vacío: se puede guardar). */
    public static function problems(array $patch): array
    {
        $problems = [];
        $start = $patch['start'] ?? null;
        if ($start !== null && ($start < self::START || $start >= self::END)) {
            $problems['start'] = 'Elige una hora entre las 7:00 y las 19:00.';
        }
        if (isset($patch['alarm']) && !isset(self::ALARMS[$patch['alarm']])) {
            $problems['alarm'] = 'Elige la alarma: al empezar y al terminar, solo al terminar o sin alarma.';
        }

        return $problems + DayPlan::problems($patch['priority'] ?? null, $patch['minutes'] ?? null);
    }

    /** El cuarto de hora que sigue (10:05 → 10:15). */
    public static function up(int $minutes): int
    {
        return (int) ceil($minutes / self::STEP) * self::STEP;
    }
}

<?php

namespace App\Services\Calendar;

use App\Models\CalendarBlock;
use App\Models\CalendarDayHour;
use App\Models\CalendarHour;
use App\Services\Calendar\Interview\InterviewRules;
use App\Services\Calendar\Rules\DayGroups;
use App\Services\Calendar\Rules\DayHours;
use App\Services\Calendar\Rules\NoteRules;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

/**
 * Las horas guardadas de «Tu día» (24/12/2026): las lee para ponérselas a cada cosa del calendario (dress) y las escribe según
 * el alcance (solo ese día, todos los lunes, siempre). Las cuentas están en Rules\DayHours; lo que se hace con ellas (mover,
 * correr, acomodar, deshacer), en DayBoard.
 *
 * A cada cosa le suma: start (minutos desde la medianoche en la hora del dueño, null sin hora), time (la misma, "09:00"), alarm,
 * hour_scope (de dónde salió la hora: day, weekday o always), earliest (desde qué hora se puede) y sus minutos y su prioridad
 * si ese día o ese día de la semana tiene otros. Y venezuela: si espera la respuesta de alguien de allá; after, desde qué hora contestan.
 */
class HourBook
{
    public function __construct(private CalendarSettings $settings)
    {
    }

    /**
     * Les pone su hora a las cosas del calendario. $on: el día en que se ven, si no es el suyo (lo atrasado, hoy): ahí solo
     * vale la hora que se le puso para ese día, no la de siempre.
     *
     * @param list<array> $items
     * @return list<array>
     */
    public function dress(array $items, ?string $on = null): array
    {
        if ($items === []) {
            return [];
        }
        $keys = array_values(array_unique(array_column($items, 'item_key')));
        $always = $weekly = $days = [];
        foreach (CalendarHour::whereIn('item_key', $keys)->get() as $row) {
            $row->weekday === 0 ? $always[$row->item_key] = $row->toArray() : $weekly[$row->item_key][$row->weekday] = $row->toArray();
        }
        foreach (CalendarDayHour::whereIn('item_key', $keys)->get() as $row) {
            $days[$row->item_key . '|' . $row->occurs_on->toDateString()] = $row;
        }
        $zone = $this->settings->timezone();

        return array_map(function (array $item) use ($always, $weekly, $days, $on, $zone) {
            $date = $on ?? $item['date'];
            $key = $item['item_key'];
            $row = $days["{$key}|{$item['due_date']}"] ?? null;
            $day = $row !== null && $row->date->toDateString() === $date ? $row->only(['start', 'minutes', 'alarm']) : [];
            // La hora de siempre de una nota es la que se anotó con ella
            $base = $on === null ? (['start' => DayHours::minutesOf($item['time'] ?? null)] + ($always[$key] ?? [])) : ['alarm' => $always[$key]['alarm'] ?? null];
            if ($on === null && $base['start'] === null) {
                $base['start'] = $always[$key]['start'] ?? null;
            }
            $week = $on === null ? ($weekly[$key][CarbonImmutable::parse($date)->dayOfWeekIso] ?? []) : [];
            $earliest = DayHours::earliest($key, $date, $zone);
            $hours = DayHours::resolve($day, $week, $base, $earliest);

            $time = $hours['start'] === null ? ($on === null ? null : $item['time']) : DayHours::hm($hours['start']);
            if (($item['note_fields'] ?? null) !== null && $time !== $item['time'] && isset($item['text'])) {
                $item['text'] = self::sentence(NoteRules::text(['time' => $time] + $item['note_fields']), $item);
            }

            return array_filter(['minutes' => $hours['minutes'], 'priority' => $hours['priority']], fn ($v) => $v !== null) + [
                'time' => $time,
                'start' => $hours['start'],
                'alarm' => $hours['alarm'],
                'hour_scope' => $hours['scope'],
                'earliest' => $earliest,
                'venezuela' => $waits = (bool) ($always[$key]['venezuela'] ?? false),
                'after' => $waits ? DayHours::inZone($date, InterviewRules::OPENS, $zone) : null,
            ] + $item;
        }, $items);
    }

    /** Las cosas del calendario como las lee DayHours. */
    public static function cards(array $items): array
    {
        return array_map(fn (array $i) => [
            'id' => $i['item_key'] . '|' . $i['due_date'],
            'key' => $i['item_key'],
            'title' => $i['title'],
            'start' => $i['start'] ?? null,
            'minutes' => max(1, (int) ($i['minutes'] ?? 0)),
            'open' => DayGroups::isOpen($i),
            'done' => $i['status'] === 'done',
            'earliest' => $i['earliest'] ?? null,
            'after' => $i['after'] ?? null,
        ], $items);
    }

    /** La cosa en una frase; si el dueño la pasó de día, lo dice (Schedule::sentence, si se corrió por un domingo o un feriado). */
    public static function sentence(string $text, array $item): string
    {
        $moved = $item['moved_by_owner'] ?? false;

        return Schedule::sentence($text, $item['date'], $moved ? $item['date'] : $item['due_date'], $item['status'])
            . ($moved ? ' La pasaste del ' . Schedule::dayName($item['due_date']) . '.' : '');
    }

    /** Si una cosa espera la respuesta de alguien en Venezuela: vale para siempre. */
    public function waits(string $itemKey, bool $on, ?int $by): void
    {
        CalendarHour::updateOrCreate(['item_key' => $itemKey, 'weekday' => 0], ['venezuela' => $on, 'updated_by' => $by]);
    }

    /** Lo que cambió para el día (o para siempre) de una cosa. Solo los campos que vienen; start null es «sin hora». */
    public function write(string $scope, string $itemKey, string $due, string $date, array $patch, ?int $by): void
    {
        if ($patch === []) {
            return;
        }
        if (array_key_exists('start', $patch) && $patch['start'] === null) {
            $patch['start'] = DayHours::NONE;
        }
        if ($scope === 'day') {
            // Una nota pasada a otro día sigue pasada; lo que valía para otro día (una atrasada de ayer) ya no cuenta
            $row = CalendarDayHour::where('item_key', $itemKey)->whereDate('occurs_on', $due)->first() ?? new CalendarDayHour(['item_key' => $itemKey, 'occurs_on' => $due]);
            if ($row->exists && $row->date->toDateString() !== $date) {
                $row->fill(['start' => null, 'minutes' => null, 'alarm' => null, 'moved' => false]);
            }
            $row->fill($patch + ['date' => $date, 'updated_by' => $by])->save();

            return;
        }
        $weekday = $scope === 'weekday' ? CarbonImmutable::parse($date)->dayOfWeekIso : 0;
        $this->forget($itemKey, array_keys($patch), $weekday);
        CalendarHour::updateOrCreate(['item_key' => $itemKey, 'weekday' => $weekday], $patch + ['updated_by' => $by]);
    }

    /**
     * Lo que se elige «siempre» gana: se olvida lo que ese campo tenía por día de la semana y por día, de hoy en adelante. Con
     * $weekday, solo lo de esos días.
     *
     * @param list<string> $fields
     */
    public function forget(string $itemKey, array $fields, int $weekday = 0): void
    {
        $blank = array_fill_keys(array_intersect($fields, ['start', 'minutes', 'alarm']), null);
        if ($blank !== []) {
            foreach (CalendarDayHour::where('item_key', $itemKey)->whereDate('date', '>=', CarbonImmutable::now()->toDateString())->get() as $row) {
                if ($weekday === 0 || $row->date->dayOfWeekIso === $weekday) {
                    $row->update($blank);
                }
            }
        }
        if ($weekday === 0) {
            CalendarHour::where('item_key', $itemKey)->where('weekday', '>', 0)->update(array_fill_keys(array_intersect($fields, ['start', 'minutes', 'alarm', 'priority']), null));
        }
    }

    /**
     * Las notas que el dueño pasó a otro día: el día que les tocaba => el día en que salen.
     *
     * @return array<string, array<string, string>>
     */
    public function moved(): array
    {
        $out = [];
        foreach (CalendarDayHour::where('moved', true)->get() as $row) {
            $out[$row->item_key][$row->occurs_on->toDateString()] = $row->date->toDateString();
        }

        return $out;
    }

    /** Los grupos en que se hace una o la otra (DayHours::groupKey => true). */
    public function choices(): array
    {
        return CalendarBlock::pluck('item_keys')->mapWithKeys(fn (string $k) => [$k => true])->all();
    }

    /** Deja un grupo en «una u otra» o en «las dos a la vez». */
    public function choose(array $itemKeys, bool $either, ?int $by): void
    {
        $key = DayHours::groupKey($itemKeys);
        $either ? CalendarBlock::updateOrCreate(['hash' => sha1($key)], ['item_keys' => $key, 'updated_by' => $by]) : CalendarBlock::where('hash', sha1($key))->delete();
    }

    /**
     * «Una u otra»: hecha una, la otra queda sin hora y dice con cuál quedó libre (freed_by).
     *
     * @param list<array> $items las del mismo día
     */
    public function free(array $items): array
    {
        $free = DayHours::freed(self::cards($items), $this->choices());

        return $free === [] ? $items : array_map(function (array $item) use ($free) {
            $title = $free[$item['item_key'] . '|' . $item['due_date']] ?? null;

            return $title === null ? $item : ['start' => null, 'time' => null, 'freed_by' => $title] + $item;
        }, $items);
    }
}

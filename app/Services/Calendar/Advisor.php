<?php

namespace App\Services\Calendar;

use App\Models\CalendarAdvice;
use App\Services\Business\Holidays;
use App\Services\Calendar\Rules\Advice;
use App\Services\Calendar\Rules\DayGroups;
use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

/**
 * «Tu asistente» en «Tu día» (dueño, 24/12/2026): junta lo de hoy (Calendar::today) con las reglas de los consejos (Rules\Advice)
 * y con lo que la IA escribió ese día, una sola vez (AdviceWriter, en calendar_advices). No cambia nada del calendario.
 */
class Advisor
{
    /** Cuántas veces al día se le pide a la IA, si falla, y cada cuánto (también evita que dos equipos la pidan a la vez). */
    public const MAX_TRIES = 3;

    private const RETRY_MINUTES = 30;

    /** Cuántas tareas lee la IA, como mucho. */
    private const MAX_TASKS = 25;

    public function __construct(private Calendar $calendar, private CalendarSettings $settings, private AdviceWriter $writer)
    {
    }

    /** Los consejos de ahora, para la pantalla. $today: lo que devolvió Calendar::today. */
    public function show(array $today, CarbonImmutable $now): array
    {
        $advice = $this->build($today, $now);
        $on = $this->settings->adviceAi();
        // Si la tabla todavía no existe, los consejos salen igual
        $row = $on ? rescue(fn () => $this->row($now), null, false) : null;
        $says = $row?->mind !== null && !$advice['off'];
        if ($says) {
            $advice['mind'] = $row->mind;
            if ($row->why !== null && $advice['first'] !== null && $row->first_id === $advice['first']['id']) {
                $advice['first']['reason'] = $row->why;
            }
        }
        $items = collect(array_merge($today['overdue'], $today['items']))->keyBy(fn ($i) => self::idOf($i));
        $next = self::nextWorkday($now);

        return array_merge($advice, [
            'wait' => $advice['wait'] === [] ? null : [
                'items' => array_map(fn (string $id) => ['item_key' => $items[$id]['item_key'], 'due_date' => $items[$id]['due_date'], 'title' => $items[$id]['title']], $advice['wait']),
                'to' => $next->toDateString(),
                'label' => $next->isSameDay($now->addDay()) ? 'a mañana' : 'al ' . Schedule::WEEKDAYS[$next->dayOfWeekIso],
            ],
            'written' => $says,
            // La pantalla lo pide una vez cuando hace falta (POST /calendar/advice)
            'ask' => $on && !$advice['off'] && $advice['first'] !== null && AdviceWriter::ready() && $this->canAsk($row, $now),
            'ai' => $on,
        ]);
    }

    /** La IA escribe lo de hoy, si está encendida y falta. Devuelve si quedó escrito. */
    public function write(CarbonImmutable $now): bool
    {
        if (!$this->settings->adviceAi() || !AdviceWriter::ready()) {
            return false;
        }
        $today = $this->calendar->today($now);
        $advice = $this->build($today, $now);
        if ($advice['off'] || $advice['first'] === null) {
            return false;
        }
        $day = $now->toDateString();
        // Dos equipos a la vez: el segundo no la puede crear y lee la del primero. Sin la tabla, no se pide
        $find = fn () => rescue(fn () => $this->row($now), null, false);
        $row = $find() ?? rescue(fn () => CalendarAdvice::create(['date' => $day, 'tries' => 0]), null, false) ?? $find();
        // Uno solo la pide: el que logra anotar el intento
        $mine = $row !== null && $this->canAsk($row, $now) && CalendarAdvice::whereKey($row->id)->whereNull('mind')->where('tries', $row->tries)
            ->update(['tries' => $row->tries + 1, 'asked_at' => $now]) === 1;
        if (!$mine) {
            return $row?->mind !== null;
        }
        try {
            $said = $this->writer->write($this->tasks($today, $advice['first']['id'], $now), $today['phrase'], $advice['full'] !== null);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
        CalendarAdvice::whereKey($row->id)->update(['mind' => $said['mind'], 'why' => $said['why'], 'first_id' => $advice['first']['id'],
            'model' => $said['model'], 'tokens_in' => $said['in'], 'tokens_out' => $said['out']]);

        return true;
    }

    private function build(array $today, CarbonImmutable $now): array
    {
        $day = $now->startOfDay();

        return Advice::build($this->items($today), [
            'now' => $this->calendar->minuteOfDay($now),
            'day_start' => $this->settings->dayStart(),
            'minutes_left' => (int) $today['minutes_left'],
            'phrase' => (string) $today['phrase'],
            'off' => !Schedule::isWorkday($day, Holidays::dates()),
            'day' => $day->dayOfYear,
        ]);
    }

    /** Lo que falta hoy, en el orden de «Tu día», como lo leen las reglas. @return list<array> */
    private function items(array $today): array
    {
        $late = array_flip(array_map([self::class, 'idOf'], $today['overdue']));
        $all = collect(array_merge($today['overdue'], $today['items']))->keyBy(fn ($i) => self::idOf($i));
        $out = [];
        foreach ($today['plan'] as $stage) {
            foreach ($stage['items'] as $entry) {
                $id = self::idOf($entry);
                $i = $all[$id] ?? null;
                if ($i === null) {
                    continue;
                }
                $open = array_filter($i['children'] ?? [], [DayGroups::class, 'isOpen']);
                $out[] = [
                    'id' => $id,
                    'title' => $i['title'],
                    'start' => $i['start'] ?? null,
                    'minutes' => max(1, (int) $i['minutes']),
                    'earliest' => $i['earliest'] ?? null,
                    'stage' => $stage['key'],
                    'late' => isset($late[$id]),
                    'pay' => $i['type'] === 'payment',
                    'waiting' => array_filter([$i['item_key'], ...array_column($open, 'item_key')], fn ($k) => in_array(substr($k, 5), Advice::WAITING, true)) !== [],
                    'group' => $i['item_key'] === DayGroups::DECISIONS,
                    'once' => ($i['note_fields']['repeat'] ?? null) === 'none',
                    'later' => ($today['timers'][$id]['later_at'] ?? null) !== null,
                    'date' => $i['date'],
                    'reason' => $entry['reason'],
                ];
            }
        }

        return $out;
    }

    /** Lo que lee la IA: título, prioridad, minutos y si está atrasada. */
    private function tasks(array $today, string $first, CarbonImmutable $now): array
    {
        $name = fn (string $stage) => mb_strtolower($stage === 'later' ? 'a su hora' : DayPlan::STAGES[$stage]);

        return array_map(fn (array $i) => ['title' => $i['title'], 'priority' => $name($i['stage']), 'minutes' => $i['minutes'], 'late' => $i['late'], 'first' => $i['id'] === $first],
            array_slice(Advice::ranked($this->items($today), $this->calendar->minuteOfDay($now)), 0, self::MAX_TASKS));
    }

    private function row(CarbonImmutable $now): ?CalendarAdvice
    {
        return CalendarAdvice::whereDate('date', $now->toDateString())->first();
    }

    private function canAsk(?CalendarAdvice $row, CarbonImmutable $now): bool
    {
        return $row === null || ($row->mind === null && $row->tries < self::MAX_TRIES && ($row->asked_at === null || $row->asked_at->lte($now->subMinutes(self::RETRY_MINUTES))));
    }

    private static function nextWorkday(CarbonImmutable $now): CarbonImmutable
    {
        $holidays = Holidays::dates();
        for ($d = $now->startOfDay()->addDay(); !Schedule::isWorkday($d, $holidays); $d = $d->addDay());

        return $d;
    }

    private static function idOf(array $i): string
    {
        return $i['item_key'] . '|' . $i['due_date'];
    }
}

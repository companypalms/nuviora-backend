<?php

namespace App\Services\Calendar;

use App\Models\CalendarDayHour;
use App\Models\CalendarDayPlan;
use App\Models\CalendarHour;
use App\Models\CalendarItemPlan;
use App\Models\CalendarNote;
use App\Models\CalendarTimer;
use App\Models\User;
use App\Services\Business\Holidays;
use App\Services\Calendar\Rules\DayHours;
use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\Schedule;
use App\Services\Calendar\Rules\TimerRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lo que el dueño hace con las horas de «Tu día» (24/12/2026): ponerle hora a una cosa (sola o con otra), acomodar el día,
 * o la semana, quitar las horas, pasar una nota a otro día (con su hora) y deshacer. Solo cambia cuándo se hace cada cosa: nunca la marca ni la borra.
 *
 * Lo que se corre por un choque se corre solo ese día. Cada cambio devuelve un mensaje en palabras simples y la clave para
 * deshacerlo, que dura unos minutos.
 */
class DayBoard
{
    public const UNDO_MINUTES = 15;

    public function __construct(private Calendar $calendar, private HourBook $book, private CalendarSettings $settings, private BusyHours $busy)
    {
    }

    /**
     * Cambia la hora, los minutos, la prioridad o la alarma de una cosa ese día, todos los lunes o siempre ($scope).
     *
     * $patch: start (minutos o null: sin hora), minutes, priority, alarm; solo lo que cambia. $whole: el bloque entero (la
     * alarma: «En 15 minutos» corre también las que van con ella). $join: si cae encima de otra, se juntan. $room (la semana):
     * no se junta con ninguna, las que chocan se corren.
     *
     * @return array{message: string, undo: string}
     */
    public function save(string $itemKey, string $due, string $date, string $scope, array $patch, bool $whole, bool $join, User $by, CarbonImmutable $now, bool $room = false): array
    {
        $this->stop(DayHours::problems($patch) + ($date < $now->toDateString() ? ['date' => 'Ese día ya pasó.'] : []));
        $items = $this->items($date, $now);
        $id = "{$itemKey}|{$due}";
        $cards = HourBook::cards($items);
        $mine = collect($cards)->firstWhere('id', $id);
        $item = collect($items)->first(fn ($i) => "{$i['item_key']}|{$i['due_date']}" === $id);
        if ($mine === null || !$mine['open']) {
            $this->stop(['item_key' => $mine === null ? 'Eso ya no está en ese día. Actualiza la página.' : 'Esa ya está hecha. Si quieres moverla, primero toca «Deshacer».']);
        }
        $undo = $this->remember(array_column($cards, 'key'), $by);
        $scope = $this->scopeFor($item, $scope);
        $ids = $whole && $mine['start'] !== null
            ? array_column(array_filter($cards, fn ($c) => $c['open'] && $c['start'] === $mine['start']), 'id') : [$id];

        $minutes = isset($patch['minutes']) ? (int) $patch['minutes'] : null;
        if ($minutes !== null) {
            $cards = array_map(fn ($c) => $c['id'] === $id ? ['minutes' => $minutes] + $c : $c, $cards);
        }
        $timed = array_key_exists('start', $patch);
        $start = $timed ? $patch['start'] : $mine['start'];
        // Con la hora o los minutos nuevos, lo que choca se corre (solo ese día)
        $placed = $start !== null && ($timed || $minutes !== null) ? DayHours::place($cards, $timed ? $ids : $this->together($cards, $mine), $start, $timed && $join && !$room, $timed && $room, $this->busy->on($date)) : null;
        if ($timed && $placed !== null) {
            $placed['start'] = $this->besideDone($cards, $ids, $placed['start']);
        }

        DB::transaction(function () use ($patch, $placed, $timed, $scope, $itemKey, $due, $date, $ids, $id, $item, $by, $now, $minutes) {
            if ($timed) {
                foreach ($ids as $one) {
                    [$key, $oneDue] = explode('|', $one);
                    $this->writeStart($one === $id ? $scope : 'day', $key, $oneDue, $date, $placed['start'] ?? null, $by);
                }
            }
            foreach ($placed['changes'] ?? [] as $other => $to) {
                [$key, $otherDue] = explode('|', $other);
                $this->book->write('day', $key, $otherDue, $date, ['start' => $to], $by->id);
            }
            if ($minutes !== null) {
                $scope === 'always' ? $this->calendar->savePlan([['item_key' => $itemKey, 'minutes' => $minutes]], $by)
                    : $this->book->write($scope, $itemKey, $due, $date, ['minutes' => $minutes], $by->id);
                $this->stretchTimer($itemKey, $due, $minutes - (int) $item['minutes'], $now);
            }
            if (isset($patch['alarm'])) {
                $this->book->write($scope, $itemKey, $due, $date, ['alarm' => $patch['alarm']], $by->id);
            }
            if (isset($patch['priority'])) {
                $this->writePriority($scope, $itemKey, $due, $date, $patch['priority'], $by, $now);
            }
        });
        Calendar::forgetToday();

        return ['message' => $this->message($item, $patch, $placed, $scope, $date, $now), 'undo' => $undo];
    }

    /** «Acomodar mi día»: le pone hora a lo que no tiene, en el orden en que se hace. */
    public function arrange(string $date, User $by, CarbonImmutable $now): array
    {
        $this->stop($date < $now->toDateString() ? ['date' => 'Ese día ya pasó.'] : []);
        [$cards, $plan] = $this->plan($date, $now);
        $undo = $this->remember(array_column($cards, 'key'), $by);
        $this->writeDay($plan['changes'], $date, $by);
        $placed = count(array_filter($plan['changes'], fn ($s) => $s !== null));
        $left = count($plan['out']);

        return ['message' => match (true) {
            $placed === 0 && $left === 0 => 'Todo tiene su hora. Quita una para volver a acomodar.',
            $placed === 0 => $left === 1 ? 'No cabe nada más hoy: 1 queda sin hora.' : "No cabe nada más: {$left} quedan sin hora.",
            $left > 0 => "Acomodado. {$left} no " . ($left === 1 ? 'cabe' : 'caben') . ($this->busy->on($date) === [] ? ' antes de las 19:00: ' : ' en tus horas libres: ') . ($left === 1 ? 'quedó' : 'quedaron') . ' sin hora.',
            default => 'Listo: llené los huecos y respeté las horas que ya pusiste.',
        }, 'undo' => $undo];
    }

    /**
     * «Acomodar mi semana»: lo mismo, día por día, desde hoy hasta $to (los domingos y los feriados no). No pasa nada de un día
     * a otro, y se deshace todo junto.
     */
    public function arrangeWeek(string $date, string $to, User $by, CarbonImmutable $now): array
    {
        $this->stop($to < $now->toDateString() ? ['to' => 'Esa semana ya pasó.'] : []);
        $holidays = Holidays::dates();
        [$keys, $days, $placed, $late, $left] = [[], [], 0, 0, 0];
        for ($d = CarbonImmutable::parse(max($date, $now->toDateString())); $d->toDateString() <= $to; $d = $d->addDay()) {
            if (!Schedule::isWorkday($d, $holidays)) {
                continue;
            }
            [$cards, $plan] = $this->plan($d->toDateString(), $now);
            $had = array_column(array_filter($cards, fn ($c) => $c['start'] !== null), 'id', 'id');
            $keys = array_merge($keys, array_column($cards, 'key'));
            $days[$d->toDateString()] = $plan['changes'];
            $put = array_filter($plan['changes'], fn ($s) => $s !== null);
            $placed += count($put);
            $late += count(array_intersect_key($put, $had));
            $left += count($plan['out']);
        }
        $undo = $this->remember($keys, $by);
        DB::transaction(function () use ($days, $by) {
            foreach ($days as $day => $changes) {
                $this->writeDay($changes, $day, $by);
            }
        });

        return ['message' => match (true) {
            $placed === 0 && $left === 0 => 'Todo tiene su hora.',
            $placed === 0 => $left === 1 ? 'No cabe nada más: 1 queda sin hora.' : "No cabe nada más: {$left} quedan sin hora.",
            $left > 0 => "Le puse hora a {$placed}. {$left} no " . ($left === 1 ? 'cabe en su día: quedó' : 'caben en su día: quedaron') . ' sin hora.',
            $late > 0 => "Listo: le puse hora a {$placed}. Hoy corrí lo que ya se había pasado de hora.",
            default => "Listo: le puse hora a {$placed}. Las que ya tenían quedaron igual.",
        }, 'undo' => $undo];
    }

    /** Cómo quedaría un día acomodado, sin guardarlo. @return array{0: list<array>, 1: array{changes: array<string, ?int>, out: list<string>}} */
    private function plan(string $date, CarbonImmutable $now): array
    {
        $order = array_flip($this->order($date, $now));
        $cards = HourBook::cards($this->items($date, $now));
        usort($cards, fn ($a, $b) => ($order[$a['id']] ?? 999) <=> ($order[$b['id']] ?? 999));
        $from = max($this->settings->dayStart(), $date === $now->toDateString() ? $this->calendar->minuteOfDay($now) : 0);

        return [$cards, DayHours::arrange($cards, $from, $this->busy->on($date))];
    }

    /** «Quitar las horas»: todo lo que falta ese día queda sin hora (las de siempre no cambian). */
    public function clear(string $date, User $by, CarbonImmutable $now): array
    {
        $this->stop($date < $now->toDateString() ? ['date' => 'Ese día ya pasó.'] : []);
        $cards = array_filter(HourBook::cards($this->items($date, $now)), fn ($c) => $c['open'] && $c['start'] !== null);
        $undo = $this->remember(array_column($cards, 'key'), $by);
        $this->writeDay(array_fill_keys(array_column($cards, 'id'), null), $date, $by);

        return ['message' => $cards === [] ? 'No había ninguna hora puesta.' : 'Quité las horas, solo por ese día.', 'undo' => $undo];
    }

    /**
     * Pasa una nota a otro día. Los recordatorios fijos no: su día se cambia donde se cambia hoy. Llega sin hora, salvo que
     * venga en $patch (la semana; también minutos, prioridad y alarma, como en save): las que chocan se corren ($room) o se
     * juntan. Todo en un solo paso, con un solo «Deshacer».
     */
    public function moveDay(string $itemKey, string $due, string $to, User $by, CarbonImmutable $now, array $patch = [], bool $room = false): array
    {
        $note = preg_match('/^note:(\d+)$/', $itemKey, $m) ? CalendarNote::active()->find((int) $m[1]) : null;
        $holidays = Holidays::dates();
        $this->stop(match (true) {
            $note === null => ['item_key' => 'Esta no se pasa de día: si hoy no la haces, mañana sale como atrasada.'],
            $to < $now->toDateString() => ['to' => 'Ese día ya pasó.'],
            CarbonImmutable::parse($to)->isSunday() => ['to' => 'El domingo no se trabaja. Elige otro día.'],
            in_array($to, $holidays, true) => ['to' => 'Ese día es feriado: no se trabaja. Elige otro.'],
            !Schedule::isDue($note->pattern(), $due, $holidays) => ['item_key' => 'Eso ya no está en el calendario en esa fecha. Actualiza la página.'],
            default => [],
        });
        $day = CarbonImmutable::parse($to);
        $there = collect($this->calendar->range($day, $day, $now, true)['days'][$to] ?? [])->first(fn ($i) => $i['item_key'] === $itemKey && $i['due_date'] !== $due);
        $this->stop($there === null ? [] : ['to' => 'Ese día ya sale esta misma tarea. Si no la vas a hacer, toca «Descartar».']);

        // Sin hora ya queda al pasar: solo cuenta lo que se le pone
        $patch = array_filter($patch, fn ($v) => $v !== null);
        $undo = $this->remember([$itemKey, ...($patch === [] ? [] : array_column($this->items($to, $now), 'item_key'))], $by);
        try {
            $said = DB::transaction(function () use ($note, $itemKey, $due, $to, $by, $now, $patch, $room, $holidays) {
                $once = $note->repeat === 'none';
                if ($once) {
                    CalendarDayHour::where('item_key', $itemKey)->delete();
                    $note->update(['date' => $to, 'time' => null, 'updated_by' => $by->id]);
                } else {
                    // De vuelta en el día que le tocaba, ya no está pasada
                    $own = array_column(Schedule::dates($note->pattern(), CarbonImmutable::parse($to), CarbonImmutable::parse($to), $holidays), 'due');
                    $row = CalendarDayHour::where('item_key', $itemKey)->whereDate('occurs_on', $due)->first() ?? new CalendarDayHour(['item_key' => $itemKey, 'occurs_on' => $due]);
                    $row->fill(['date' => $to, 'moved' => !in_array($due, $own, true), 'start' => DayHours::NONE, 'updated_by' => $by->id])->save();
                }

                return $patch === [] ? '' : ' ' . $this->save($itemKey, $once ? $to : $due, $to, 'day', $patch, false, true, $by, $now, $room)['message'];
            });
        } finally {
            Calendar::forgetToday();
        }

        return ['message' => 'Pasó al ' . Schedule::dayName($to) . '.' . $said, 'undo' => $undo];
    }

    /**
     * Pasa varias notas al mismo día («Puede esperar», de «Tu asistente»): todas o ninguna, y se deshacen juntas.
     *
     * @param list<array{item_key: string, due_date: string}> $items
     */
    public function moveDays(array $items, string $to, User $by, CarbonImmutable $now): array
    {
        $undo = $this->remember(array_column($items, 'item_key'), $by);
        try {
            $moved = DB::transaction(fn () => array_map(fn (array $i) => $this->moveDay($i['item_key'], $i['due_date'], $to, $by, $now), $items));
        } finally {
            Calendar::forgetToday();
        }
        $n = count($moved);

        return ['message' => $n === 1 ? $moved[0]['message'] : "Pasé {$n} notas al " . Schedule::dayName($to) . '.', 'undo' => $undo];
    }

    /** Las de un bloque: una u otra, o las dos a la vez. */
    public function choose(array $itemKeys, bool $either, User $by): string
    {
        $this->stop(count(array_unique($itemKeys)) < 2 ? ['item_keys' => 'Hacen falta dos tareas en el mismo bloque.'] : []);
        $this->book->choose($itemKeys, $either, $by->id);
        Calendar::forgetToday();

        return $either ? 'Una u otra: al terminar una, la otra queda libre.' : (count($itemKeys) === 2 ? 'Las dos a la vez, en el mismo bloque.' : 'Todas a la vez, en el mismo bloque.');
    }

    /** Si espera la respuesta de alguien en Venezuela: «Acomodar mi día» no la pone antes de que allá abran. No mueve la hora que ya tiene. */
    public function waits(string $itemKey, bool $on, User $by): string
    {
        $this->book->waits($itemKey, $on, $by->id);
        Calendar::forgetToday();

        return $on ? 'Listo: al acomodar tu día va después de las 8:00 de Venezuela.' : 'Listo: puede ir a cualquier hora.';
    }

    /** «Deshacer» el último cambio de horas. */
    public function undo(string $undo, User $by): void
    {
        $was = Cache::pull("calendar.hours.undo.{$undo}");
        if (!is_array($was) || $was['by'] !== $by->id) {
            $this->stop(['undo' => 'Ese cambio ya no se puede deshacer. Muévela otra vez a donde estaba.']);
        }
        DB::transaction(function () use ($was) {
            foreach ([CalendarHour::class => 'hours', CalendarDayHour::class => 'days', CalendarItemPlan::class => 'plans', CalendarDayPlan::class => 'day_plans'] as $model => $rows) {
                $model::whereIn('item_key', $was['keys'])->delete();
                foreach ($was[$rows] as $row) {
                    $model::create($row);
                }
            }
            foreach ($was['notes'] as $id => $fields) {
                CalendarNote::whereKey($id)->update($fields);
            }
        });
        Calendar::forgetToday();
    }

    /** Lo de ese día: hoy, también lo atrasado. */
    private function items(string $date, CarbonImmutable $now): array
    {
        if ($date === $now->toDateString()) {
            $today = $this->calendar->today($now, true);

            return array_merge($today['overdue'], $today['items']);
        }
        $day = CarbonImmutable::parse($date);

        return $this->calendar->range($day, $day, $now)['days'][$date] ?? [];
    }

    /** En qué orden se hace lo de ese día: por prioridad (lo atrasado, primero), como sale en la pantalla. @return list<string> */
    private function order(string $date, CarbonImmutable $now): array
    {
        $rank = array_flip(array_keys(DayPlan::STAGES));
        $place = [];
        $plan = $date === $now->toDateString() ? $this->calendar->today($now)['plan'] : ($this->calendar->range(CarbonImmutable::parse($date), CarbonImmutable::parse($date), $now)['plans'][$date] ?? []);
        foreach ($plan as $stage) {
            foreach ($stage['items'] as $n => $i) {
                $place["{$i['item_key']}|{$i['due_date']}"] = [$rank[$stage['key']], $n];
            }
        }
        // Lo que tenía hora vuelve a su prioridad: si se le pasó la hora, no salta delante de lo urgente
        foreach ($this->items($date, $now) as $i) {
            $id = "{$i['item_key']}|{$i['due_date']}";
            if (isset($place[$id]) && ($i['start'] ?? null) !== null) {
                $place[$id][0] = $rank[DayPlan::stage($i['day_priority'] ?? $i['priority'])];
            }
        }
        uasort($place, fn ($a, $b) => $a <=> $b);

        return array_keys($place);
    }

    /** Las que van en su mismo bloque (ella incluida): con otros minutos, el bloque entero se queda donde está. */
    private function together(array $cards, array $mine): array
    {
        return array_column(array_filter($cards, fn ($c) => $c['open'] && $c['start'] === $mine['start']), 'id');
    }

    /** Al lado de una ya hecha de su «una u otra» quedaría libre otra vez: va 15 minutos después. */
    private function besideDone(array $cards, array $ids, int $start): int
    {
        $keys = array_column(array_filter($cards, fn ($c) => in_array($c['id'], $ids, true)), 'key');
        $done = array_filter($cards, fn ($c) => $c['done'] && $c['start'] === $start);
        $choice = $done !== [] && isset($this->book->choices()[DayHours::groupKey(array_merge($keys, array_column($done, 'key')))]);

        return $choice ? $start + DayHours::STEP : $start;
    }

    /** Una nota de un solo día no tiene «siempre» ni «todos los lunes»; una atrasada, solo hoy. */
    private function scopeFor(array $item, string $scope): string
    {
        if ($item['status'] === 'overdue') {
            return 'day';
        }

        return ($item['note_fields']['repeat'] ?? null) === 'none' ? 'always' : $scope;
    }

    private function writeStart(string $scope, string $itemKey, string $due, string $date, ?int $start, User $by): void
    {
        if ($scope === 'always' && preg_match('/^note:(\d+)$/', $itemKey, $m)) {
            $this->book->forget($itemKey, ['start']);
            CalendarNote::whereKey((int) $m[1])->update(['time' => $start === null ? null : DayHours::hm($start), 'updated_by' => $by->id]);

            return;
        }
        $this->book->write($scope, $itemKey, $due, $date, ['start' => $start], $by->id);
    }

    private function writePriority(string $scope, string $itemKey, string $due, string $date, string $priority, User $by, CarbonImmutable $now): void
    {
        if ($scope === 'weekday') {
            CalendarDayPlan::where('item_key', $itemKey)->whereDate('date', $date)->delete();
            $this->book->write('weekday', $itemKey, $due, $date, ['priority' => $priority], $by->id);

            return;
        }
        $this->calendar->move($itemKey, $due, $priority, $scope === 'day' ? 'today' : 'always', [], CarbonImmutable::parse($date), $by, $now);
    }

    /** Si su reloj ya corre, los minutos nuevos también cuentan en él. */
    private function stretchTimer(string $itemKey, string $due, int $more, CarbonImmutable $now): void
    {
        $timer = CalendarTimer::where('item_key', $itemKey)->whereDate('occurs_on', $due)->whereNull('finished_at')->first();
        if ($timer !== null && $more > 0) {
            $timer->update(['extra_minutes' => min(TimerRules::MAX_EXTRA, (int) $timer->extra_minutes + $more)]);
        }
    }

    /** @param array<string, ?int> $changes */
    public function writeDay(array $changes, string $date, User $by): void
    {
        DB::transaction(function () use ($changes, $date, $by) {
            foreach ($changes as $id => $start) {
                [$key, $due] = explode('|', $id);
                $this->book->write('day', $key, $due, $date, ['start' => $start], $by->id);
            }
        });
        Calendar::forgetToday();
    }

    /** Guarda cómo estaba todo lo de esas cosas para poder deshacer. */
    public function remember(array $keys, User $by): string
    {
        $undo = (string) Str::uuid();
        $keys = array_values(array_unique($keys));
        $rows = fn (string $model, array $fields) => $model::whereIn('item_key', $keys)->get($fields)->toArray();
        $notes = array_filter(array_map(fn ($k) => str_starts_with($k, 'note:') ? (int) substr($k, 5) : null, $keys));
        Cache::put("calendar.hours.undo.{$undo}", [
            'by' => $by->id,
            'keys' => $keys,
            'hours' => CalendarHour::whereIn('item_key', $keys)->get()->map(fn (CalendarHour $h) => array_filter(
                $h->only(['item_key', 'weekday', 'start', 'minutes', 'priority', 'alarm', 'venezuela', 'updated_by']), fn ($v) => $v !== null))->all(),
            'days' => $rows(CalendarDayHour::class, ['item_key', 'occurs_on', 'date', 'moved', 'start', 'minutes', 'alarm', 'updated_by']),
            'plans' => $rows(CalendarItemPlan::class, ['item_key', 'priority', 'minutes', 'rank', 'keep_late', 'updated_by']),
            'day_plans' => $rows(CalendarDayPlan::class, ['date', 'item_key', 'occurs_on', 'priority', 'rank', 'updated_by']),
            'notes' => CalendarNote::whereKey($notes)->get()->mapWithKeys(fn (CalendarNote $n) => [$n->id => ['date' => $n->date->toDateString(), 'time' => $n->time]])->all(),
        ], now()->addMinutes(self::UNDO_MINUTES));

        return $undo;
    }

    /** Qué pasó, en una frase: «Junto con «Contestar al equipo», a las 10:00, solo hoy. Corrí 2 que chocaban.» */
    private function message(array $item, array $patch, ?array $placed, string $scope, string $date, CarbonImmutable $now): string
    {
        $when = ($item['note_fields']['repeat'] ?? null) === 'none' ? '' : match ($scope) {
            'day' => $date === $now->toDateString() ? ', solo hoy' : ', solo ese día',
            'weekday' => ', todos los ' . self::plural(CarbonImmutable::parse($date)->dayOfWeekIso),
            default => ', siempre',
        };
        $said = [];
        if (array_key_exists('start', $patch)) {
            $said[] = match (true) {
                $placed === null => "Sin hora{$when}.",
                $placed['joined'] !== null => "Junto con «{$placed['joined']}», a las " . DayHours::label($placed['start']) . "{$when}.",
                default => 'A las ' . DayHours::label($placed['start']) . "{$when}.",
            };
            if ($placed['waited'] ?? false) {
                $said[] = 'Está lista desde esa hora.';
            }
            if ($placed !== null && ($item['after'] ?? null) !== null && $placed['start'] < $item['after']) {
                $said[] = 'En Venezuela abren a las ' . DayHours::label($item['after']) . ' de tu hora: puede que todavía no te contesten.';
            }
        } elseif (isset($patch['minutes'])) {
            $said[] = ltrim(DayPlan::minutesLabel((int) $patch['minutes']), '~') . "{$when}.";
        } elseif (isset($patch['priority'])) {
            $said[] = DayPlan::PRIORITIES[$patch['priority']] . "{$when}.";
        } else {
            $said[] = 'Alarma guardada' . $when . '.';
        }
        if (array_key_exists('start', $patch) && isset($patch['priority'])) {
            $said[] = 'Va en ' . DayPlan::PRIORITIES[$patch['priority']] . '.';
        }
        if ($n = count($placed['pushed'] ?? [])) {
            $said[] = $n === 1 ? "Corrí «{$placed['pushed'][0]}»." : "Corrí {$n} que chocaban.";
        }
        if (($placed['out'] ?? []) !== []) {
            $said[] = 'No cabe antes de las 19:00: «' . implode('», «', $placed['out']) . '». ' . (count($placed['out']) === 1 ? 'Quedó' : 'Quedaron') . ' sin hora.';
        }

        return implode(' ', $said);
    }

    private static function plural(int $weekday): string
    {
        return Schedule::WEEKDAYS[$weekday] . ($weekday > 5 ? 's' : '');
    }

    private function stop(array $problems): void
    {
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
    }
}

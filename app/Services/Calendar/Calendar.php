<?php

namespace App\Services\Calendar;

use App\Models\CalendarDay;
use App\Models\CalendarDayPlan;
use App\Models\CalendarItemPlan;
use App\Models\CalendarMark;
use App\Models\CalendarNote;
use App\Models\CalendarTimer;
use App\Models\RecurringExpense;
use App\Models\User;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Automation\TaskLog;
use App\Services\Calendar\Rules\AgentDay;
use App\Services\Calendar\Rules\DayGroups;
use App\Services\Calendar\Rules\DayHours;
use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\ExpenseRules;
use App\Services\Calendar\Rules\NoteRules;
use App\Services\Finance\OtherPayments;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Calendar\Rules\Schedule;
use App\Services\Calendar\Rules\TimerRules;
use App\Services\Metrics\PersonName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * El calendario del dueño (Etapa 3): junta lo que hay que hacer cada día y lo que ya se hizo. Solo el Admin (la ruta).
 *
 * Cada cosa del calendario es una "aparición" con la misma forma, venga de una nota del dueño, de un recordatorio del
 * sistema (ReminderRules) o de un gasto fijo de Finanzas (ExpenseRules). Es la misma forma que leerá el asistente de IA
 * (guias/CALENDARIO.md):
 *   item_key   de quién es: "note:12", "rule:rate", "rule:sellers_pay", "expense:5" (el gasto recurrente 5)
 *   date       el día en que se muestra; due_date el día que le tocaba de verdad (distinto si se corrió por un domingo)
 *   type       payment | task | review;  group "daily" = la rutina de todos los días
 *   source     owner | assistant | system
 *   title, details, time, repeat_label, help (por qué importa), text (todo en una frase), link, actions (botones: link,
 *              mark "done" o pay = el gasto recurrente que se paga), lines (el detalle: cada vendedora o agencia y su monto)
 *   status     pending | done | dismissed | overdue (atrasada)
 *   auto       si se tilda sola; mark: quién la marcó (source "auto": se tildó sola), cuándo y con qué nota
 *   priority   urgente | alta | normal | baja; minutes cuánto toma; rank el lugar que le puso el dueño arrastrando (.107, DayPlan)
 *   day_priority, day_rank   la prioridad y el lugar «solo hoy» (24/12/2026); stage en qué etapa del día quedó
 *   start, alarm, hour_scope, earliest, freed_by   su hora en «Tu día» (24/12/2026, HourBook); time es la misma, "09:00"
 *   children   lo que va dentro de una línea que junta varias (24/12/2026, DayGroups): «Decisiones de hoy (3)»
 * Lo de hoy trae además (.108) el reloj de cada tarea (timers), cuánto sueles tardar (usual), lo hecho a tiempo y la racha
 * (score), y la hora del servidor (server_now) para que el reloj de la pantalla no se adelante ni se atrase.
 * Las de todos los días que pasaron sin hacerse no se muestran: no se acumulan.
 */
class Calendar
{
    /** Las atrasadas se buscan hasta este número de días atrás (y nunca antes del primer día del calendario). */
    public const OVERDUE_DAYS = 60;

    /** El rango más largo que se pide de una vez (un mes con sus semanas de los bordes). */
    public const MAX_RANGE_DAYS = 62;

    /** Cuánto se guarda lo de hoy (el número de arriba lo pide cada pantalla). */
    public const TODAY_CACHE_SECONDS = 60;

    /**
     * .250 (dinero-13 = calendario-6): las tareas que se tildan solas con los pagos registrados («Registrar pago»): a
     * mano no se marcan como hechas (ni con la casilla, ni por la API, ni con el asistente); «Descartar hoy» sí. Las marcas
     * «hecho» que ya existen son de antes (pagos hechos a mano) y siguen valiendo.
     */
    public const PAID_BY_PAYMENT = ['rule:sellers_pay', 'rule:editor_leader_pay'];

    /** La prioridad libre: cuánto dura «Deshacer» de un cambio de lugar. */
    private const UNDO_MINUTES = 15;

    private const TYPE_ORDER = ['payment' => 0, 'task' => 1, 'review' => 2];

    /** Primero lo propio del día, después Meta Ads y los editores (.67) y al final la rutina de todos los días. */
    private const GROUP_ORDER = ['meta' => 1, 'daily' => 2];

    public function __construct(private CalendarSettings $settings, private ReminderFacts $facts, private HourBook $book, private TaskLog $log, private BusyHours $busy)
    {
    }

    /**
     * Los días entre dos fechas, cada uno con sus apariciones y su estado. $apart: cada cosa en su línea, sin juntar (para
     * buscar una por su clave: el asistente al marcarla).
     */
    public function range(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now, bool $apart = false): array
    {
        $today = $now->toDateString();
        $days = [];
        for ($d = $from->startOfDay(); $d->lte($to); $d = $d->addDay()) {
            $days[$d->toDateString()] = [];
        }
        $all = $this->withStatus($this->occurrences($from, $to, $now), $today);
        foreach ($apart ? $all : $this->folded($all, $today) as $item) {
            $days[$item['date']][] = $item;
        }
        if (!$apart) {
            $days = array_map([$this->book, 'free'], $days);
        }
        // .107: cada día en el orden en que se hace (lo atrasado sale en el de hoy, con today())
        $plans = [];
        foreach ($days as $date => $items) {
            $plans[$date] = DayPlan::order(self::pendingOf($items), [], $date === $today ? $this->clock($now) : null);
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'today' => $today,
            'started_on' => $this->settings->startedOn($now),
            'days' => $days,
            'plans' => $plans,
            'zone' => $this->settings->zone(),
            // ajuste del 15/12/2026: los feriados de ese rango (la pantalla dice «Feriado: no se trabaja.»)
            'holidays' => self::holidaysBetween($from->toDateString(), $to->toDateString()),
            // 24/12/2026, el día por horas: lo programado de la IA cada día, y los bloques en que se hace una u otra
            'agent' => array_map(fn (string $date) => $this->agentOf($date, $days[$date]), array_combine(array_keys($days), array_keys($days))),
            'choices' => array_keys($this->book->choices()),
            'day_start' => $this->settings->dayStart(),
            // 02/01/2027: a qué horas ya está ocupado el dueño cada día (solo los días con algo)
            'taken' => (object) $this->busy->days(array_keys($days)),
        ];
    }

    /**
     * Lo de hoy, las atrasadas y cuántas quedan, para el calendario, el Dashboard, el número de arriba y el asistente. Se
     * guarda un minuto (el número de arriba lo pide cada pantalla); se borra al tildar, anotar o cambiar los recordatorios.
     * "fresh" lo calcula de nuevo (el calendario, que acaba de cambiar algo).
     */
    public function today(CarbonImmutable $now, bool $fresh = false): array
    {
        $key = self::todayCacheKey($now);
        if ($fresh) {
            Cache::forget($key);
        }

        // .108: la hora del servidor va aparte de lo guardado (el reloj de la pantalla la usa para no correrse)
        return Cache::remember($key, self::TODAY_CACHE_SECONDS, fn () => $this->computeToday($now)) + ['server_now' => $now->toIso8601String()];
    }

    /** Lo de hoy se vuelve a calcular la próxima vez que se pida. */
    public static function forgetToday(): void
    {
        Cache::forget(self::todayCacheKey(CarbonImmutable::now()));
    }

    private static function todayCacheKey(CarbonImmutable $now): string
    {
        return 'calendar.today.' . $now->toDateString();
    }

    private function computeToday(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $items = $this->folded($this->withStatus($this->occurrences($today, $today, $now), $today->toDateString()), $today->toDateString());
        [$overdue, $resolved] = $this->pastOpen($now, $items);
        // «Una u otra»: lo atrasado que se hace hoy también puede ir en un bloque con lo de hoy
        $freed = $this->book->free(array_merge($items, $overdue));
        [$items, $overdue] = [array_slice($freed, 0, count($items)), array_slice($freed, count($items))];
        // 24/12/2026: en qué etapa quedó cada una (la pantalla cuenta con esto lo hecho de cada etapa)
        $clock = $this->clock($now);
        $staged = fn (array $list, bool $late) => array_map(fn (array $i) => $i + ['stage' => DayPlan::stageOf($i, $late, self::closed($i) ? null : $clock)], $list);
        [$items, $overdue, $resolved] = [$staged($items, false), $staged($overdue, true), $staged($resolved, true)];
        $this->finishGroupTimers($items, $now);
        // «Qué automatizar»: qué tareas salieron hoy por hacer y cuáles quedaron resueltas
        rescue(fn () => $this->log->record(array_merge($items, $overdue, $resolved), $this->settings->rules(), $now)); // si falla, «Tu día» sigue
        $open = self::pendingOf($items);
        // .219: lo que no frena nada sale en el plan, pero no cuenta como pendiente (ni en la campanita, ni para la racha)
        $pending = count(array_filter($open, fn ($i) => !($i['optional'] ?? false)));
        $done = count(array_filter($items, fn ($i) => $i['status'] === 'done'));
        // .108: el reloj de cada tarea; la que se dejó "Más tarde" va al final de su etapa
        $timers = $this->timersOf(array_merge($items, $overdue, $resolved));
        $later = fn (array $i) => $i + ['later' => $timers[self::planKeyOf($i)]['later_at'] ?? null];
        $score = $this->score($items, $overdue, $now);
        $plan = DayPlan::order(array_map($later, $open), array_map($later, $overdue), $clock);

        return [
            'date' => $today->toDateString(),
            'label' => ucfirst(Schedule::dayName($today->toDateString())),
            // ajuste del 15/12/2026: hoy es feriado («Es feriado: no se trabaja.») y los de los próximos días («Mañana»)
            'holiday' => in_array($today->toDateString(), self::holidays(), true),
            'holidays' => self::holidaysBetween($today->toDateString(), $today->addDays(7)->toDateString()),
            'items' => $items,
            'overdue' => $overdue,
            'counts' => ['pending' => $pending, 'overdue' => count($overdue), 'done' => $done],
            'text' => self::summary($pending, count($overdue)),
            // .107 "Tu día": en qué orden se hace (por etapas) y cuántos minutos de trabajo faltan
            // .108: "ya es la hora" en la hora del dueño (sus notas tienen la hora de su zona)
            'plan' => $plan,
            // 24/12/2026: la de ahora (la que tiene el reloj, la de este bloque de horas o la primera del plan)
            'focus' => $this->focus(array_merge($overdue, $open), $timers, $plan, $now),
            'agent' => $this->agentOf($today->toDateString(), array_merge($items, $overdue)),
            'choices' => array_keys($this->book->choices()),
            'day_start' => $this->settings->dayStart(),
            'minutes_left' => array_sum(array_column($open, 'minutes')) + array_sum(array_column($overdue, 'minutes')),
            // .108: lo atrasado que se resolvió hoy (cuenta en lo hecho de hoy y en su barra)
            'resolved' => $resolved,
            'timers' => $timers,
            'usual' => $this->usual(array_column(array_merge($items, $overdue), 'item_key')),
            'score' => $score,
            'zone' => $this->settings->zone(),
            // 24/12/2026: la frase que el dueño puso arriba de su día
            'phrase' => $this->settings->phrase(),
            // 02/01/2027: a qué horas ya está ocupado hoy, según su app
            'taken' => $this->busy->on($today->toDateString()),
        ];
    }

    /** Lo que quedó sin hacer en días anteriores y se acumula, de lo más viejo a lo más nuevo. */
    public function overdue(CarbonImmutable $now): array
    {
        return $this->pastOpen($now, [])[0];
    }

    /**
     * Lo atrasado (como overdue()) y, .108, lo atrasado que se hizo o descartó hoy (para que cuente en lo hecho de hoy).
     *
     * 24/12/2026: de una revisión o unas metas atrasadas solo queda la última vez, y ninguna si la de hoy ya salió
     * ($todayItems); los pagos y las notas, todos.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private function pastOpen(CarbonImmutable $now, array $todayItems): array
    {
        $started = CarbonImmutable::parse($this->settings->startedOn($now));
        $from = $now->startOfDay()->subDays(self::OVERDUE_DAYS)->max($started);
        $to = $now->startOfDay()->subDay();
        if ($from->gt($to)) {
            return [[], []];
        }
        $today = $now->toDateString();
        $items = $this->withDayPlan($this->folded($this->withStatus($this->occurrences($from, $to, $now), $today), $today, $today), $today);
        $overdue = DayGroups::onlyLatest(array_values(array_filter($items, fn ($i) => $i['status'] === 'overdue')), array_merge($items, $todayItems));
        usort($overdue, fn ($a, $b) => strcmp($a['date'], $b['date']));
        $resolved = array_filter($items, fn ($i) => $i['accumulates'] && in_array($i['status'], ['done', 'dismissed'], true)
            && $i['mark'] !== null && $i['mark']['source'] !== 'auto' && str_starts_with((string) $i['mark']['at'], $today));

        return [array_values($overdue), array_values($resolved)];
    }

    /** Los recordatorios del sistema, con lo que hacen y si están encendidos (la ventana "Recordatorios fijos"). */
    public function settings(): array
    {
        $rules = $this->settings->rules();
        $plans = $this->plans(array_merge(array_map(fn ($k) => "rule:{$k}", array_keys(ReminderRules::RULES)), [DayPlan::ALL_EXPENSES]));
        $plan = fn (string $itemKey) => array_intersect_key(DayPlan::resolve($itemKey, $plans[$itemKey] ?? null), ['priority' => 0, 'minutes' => 0]);

        return [
            'rules' => array_map(fn (string $key) => $plan("rule:{$key}") + [
                'key' => $key,
                'title' => ReminderRules::RULES[$key]['title'],
                'help' => ReminderRules::RULES[$key]['help'],
                'type' => ReminderRules::RULES[$key]['type'],
                'schedule' => Schedule::label(ReminderRules::pattern($key, $rules)),
                'auto' => ReminderRules::RULES[$key]['auto'],
                'on' => $rules[$key]['on'],
                'weekday' => $rules[$key]['weekday'] ?? null,
                // 24/12/2026: dentro de qué línea sale (null: siempre en la suya) y si el dueño la sacó aparte
                'inside' => isset(DayGroups::PARENTS[$key]) ? DayGroups::LABELS[DayGroups::PARENTS[$key]] : null,
                'apart' => $rules[$key]['apart'] ?? false,
            ], array_keys(ReminderRules::RULES)),
            'weekdays' => array_slice(Schedule::WEEKDAYS, 0, 6, true),
            // .107: los minutos y la prioridad de los gastos fijos que no tienen los suyos
            'expenses' => $plan(DayPlan::ALL_EXPENSES),
            // .108: "Tu hora" y las que se pueden elegir
            'timezone' => $this->settings->zone() + ['zones' => array_map(fn ($k, $l) => ['key' => $k, 'label' => $l], array_keys(CalendarSettings::ZONES), CalendarSettings::ZONES)],
        ];
    }

    /** .108 "Tu hora": la zona en que el dueño ve y anota las horas del calendario (todo lo demás sigue en la del negocio). */
    public function saveTimezone(string $zone, User $by, CarbonImmutable $now): void
    {
        $this->settings->saveTimezone($zone, $by, $now);
        self::forgetToday();
    }

    /** 24/12/2026: la frase en grande de arriba de «Tu día» (vacía: sin frase). */
    public function savePhrase(string $phrase, User $by, CarbonImmutable $now): string
    {
        $saved = $this->settings->savePhrase($phrase, $by, $now);
        self::forgetToday();

        return $saved;
    }

    /** «Hoy empiezo a las…»: desde esa hora se acomoda el día. */
    public function saveDayStart(int $start, User $by, CarbonImmutable $now): void
    {
        $this->settings->saveDayStart($start, $by, $now);
        self::forgetToday();
    }

    /** Los minutos desde la medianoche, en la hora del dueño. */
    public function minuteOfDay(CarbonImmutable $now): int
    {
        return (int) DayHours::minutesOf($this->clock($now));
    }

    /**
     * La hora de ahora ("13:05") en la zona del dueño. El día es el del negocio: pasada la medianoche del dueño y mientras
     * en Venezuela sigue siendo el mismo día, es el final del día (no su madrugada).
     */
    private function clock(CarbonImmutable $now): string
    {
        $there = $now->setTimezone($this->settings->timezone());

        return match ($there->toDateString() <=> $now->toDateString()) {
            1 => '23:59',
            -1 => '00:00',
            default => $there->format('H:i'),
        };
    }

    /** Lo programado de la IA ese día; la conciliación, a la hora en que el dueño puso la suya. */
    private function agentOf(string $date, array $items): array
    {
        $reconciliation = collect($items)->firstWhere('item_key', 'rule:reconciliation');

        return AgentDay::on($date, $this->settings->timezone(), $reconciliation['start'] ?? null);
    }

    /** Lo que toca ahora: lo que tiene el reloj andando, lo de este bloque de horas (la más larga) o lo primero del plan. */
    private function focus(array $open, array $timers, array $plan, CarbonImmutable $now): ?string
    {
        foreach ($open as $item) {
            if (($timers[self::planKeyOf($item)]['started_at'] ?? null) !== null) {
                return self::planKeyOf($item);
            }
        }
        $minute = $this->minuteOfDay($now);
        foreach (DayHours::blocks(HourBook::cards($open)) as $block) {
            if ($block['start'] <= $minute && $minute < $block['end']) {
                $longest = $block['items'];
                usort($longest, fn ($a, $b) => $b['minutes'] <=> $a['minutes']);

                return $longest[0]['id'];
            }
        }
        $first = $plan[0]['items'][0] ?? null;

        return $first === null ? null : "{$first['item_key']}|{$first['due_date']}";
    }

    /**
     * .107: guarda la prioridad o los minutos de una o varias cosas, para todos los días ("Alta · 5 min" en Tu día, o la
     * ventana de los recordatorios fijos). Cambiar la prioridad la pone al final de su nuevo grupo (sin lugar propio).
     *
     * @param list<array{item_key: string, priority?: ?string, minutes?: ?int}> $items
     */
    public function savePlan(array $items, User $by): void
    {
        $problems = [];
        foreach (array_values($items) as $i => $row) {
            if (!$this->knownKey((string) ($row['item_key'] ?? ''))) {
                $problems["items.{$i}.item_key"] = 'Eso ya no está en el calendario. Actualiza la página.';
            }
            $problems += DayPlan::problems($row['priority'] ?? null, $row['minutes'] ?? null, "items.{$i}.");
        }
        if ($problems) {
            throw ValidationException::withMessages($problems);
        }
        $saved = $this->plans(array_column($items, 'item_key'));
        $all = $this->plans([DayPlan::ALL_EXPENSES])[DayPlan::ALL_EXPENSES] ?? null;
        foreach ($items as $row) {
            $key = $row['item_key'];
            $current = DayPlan::resolve($key, $saved[$key] ?? null, $key === DayPlan::ALL_EXPENSES ? null : $all);
            $priority = $row['priority'] ?? $current['priority'];
            $minutes = (int) ($row['minutes'] ?? $current['minutes']);
            CalendarItemPlan::updateOrCreate(['item_key' => $key], [
                'priority' => $priority,
                'minutes' => $minutes,
                'rank' => $priority === $current['priority'] ? $current['rank'] : null,
                'updated_by' => $by->id,
            ]);
            // La prioridad de siempre que se acaba de elegir gana sobre la que tenía «solo hoy»
            if (isset($row['priority'])) {
                CalendarDayPlan::where('item_key', $key)->delete();
            }
            // Y también sobre las que tenía por horas (todos los lunes, un día)
            $this->book->forget($key, array_keys(array_filter(['priority' => $row['priority'] ?? null, 'minutes' => $row['minutes'] ?? null], fn ($v) => $v !== null)));
            if ($key === DayPlan::ALL_EXPENSES) {
                $all = ['priority' => $priority, 'minutes' => $minutes];
            }
        }
        self::forgetToday();
    }

    /**
     * .107: el orden que puso el dueño arrastrando, para todos los días. $itemKeys es el grupo de esa prioridad entero, de
     * arriba hacia abajo; la que llegó de otro grupo toma esta prioridad. Devuelve si algo cambió para siempre (false: todo
     * el grupo estaba acomodado «solo hoy»).
     */
    public function reorder(string $priority, array $itemKeys, User $by): bool
    {
        $problems = DayPlan::problems($priority, null);
        foreach (array_values($itemKeys) as $i => $key) {
            if (!is_string($key) || $key === DayPlan::ALL_EXPENSES || !$this->knownKey($key)) {
                $problems["item_keys.{$i}"] = 'Eso ya no está en el calendario. Actualiza la página.';
            }
        }
        if ($problems) {
            throw ValidationException::withMessages($problems);
        }
        $saved = $this->plans($itemKeys);
        $all = $this->plans([DayPlan::ALL_EXPENSES])[DayPlan::ALL_EXPENSES] ?? null;
        $always = false;
        foreach (array_values(array_unique($itemKeys)) as $i => $key) {
            // Lo que está en este grupo «solo hoy» cambia de lugar hoy, no para siempre
            if (CalendarDayPlan::where('item_key', $key)->whereDate('date', CarbonImmutable::now()->toDateString())->where('priority', $priority)->update(['rank' => $i + 1])) {
                continue;
            }
            CalendarItemPlan::updateOrCreate(['item_key' => $key], [
                'priority' => $priority,
                'minutes' => DayPlan::resolve($key, $saved[$key] ?? null, $all)['minutes'],
                'rank' => $i + 1,
                'updated_by' => $by->id,
            ]);
            $always = true;
        }
        self::forgetToday();

        return $always;
    }

    /**
     * La prioridad libre (dueño, 24/12/2026: «una tarea urgente yo la debería poder pasar a alta o normal»): pasa una cosa a
     * otra etapa, también una atrasada o una que ya es su hora.
     *
     * - "today": solo ese día (calendar_day_plans). Con $order (el grupo donde se soltó, entero y de arriba hacia abajo), todo
     *   el grupo guarda ese lugar solo por ese día; lo de siempre no cambia.
     * - "always": para siempre (calendar_item_plans). Si venía de Urgente por atrasada o por su hora, queda en su prioridad
     *   también las próximas veces (keep_late).
     *
     * Devuelve la clave para deshacerlo (undoMove), que dura unos minutos.
     *
     * @param list<string> $order claves "item_key|due_date"
     */
    public function move(string $itemKey, string $due, string $priority, string $scope, array $order, CarbonImmutable $day, User $by, CarbonImmutable $now): string
    {
        $date = $day->toDateString();
        $moved = "{$itemKey}|{$due}";
        $rows = array_values(array_unique($order === [] ? [$moved] : $order));
        $problems = DayPlan::problems($priority, null);
        if ($date < $now->toDateString()) {
            $problems['date'] = 'Ese día ya pasó.';
        }
        if (!in_array($moved, $rows, true)) {
            $problems['order'] = 'El orden no trae la tarea que se movió. Actualiza la página.';
        }
        foreach ($rows as $row) {
            [$key, $rowDue] = array_pad(explode('|', (string) $row, 2), 2, '');
            if ($key === DayPlan::ALL_EXPENSES || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $rowDue) || !$this->knownKey($key)) {
                $problems['item_key'] = 'Eso ya no está en el calendario. Actualiza la página.';
            }
        }
        if ($problems) {
            throw ValidationException::withMessages($problems);
        }
        $keys = array_values(array_unique(array_map(fn ($row) => explode('|', $row)[0], $rows)));
        $undo = $this->rememberPlaces($keys, $date, $by);
        $fromUrgent = $priority !== 'urgente' && $this->autoUrgent($moved, $now);

        DB::transaction(function () use ($rows, $keys, $moved, $priority, $scope, $order, $date, $by, $fromUrgent) {
            $saved = $this->plans($keys);
            $all = $this->plans([DayPlan::ALL_EXPENSES])[DayPlan::ALL_EXPENSES] ?? null;
            foreach ($rows as $i => $row) {
                [$key, $rowDue] = explode('|', $row);
                $rank = $order === [] ? null : $i + 1;
                $dayPlan = CalendarDayPlan::whereDate('date', $date)->where('item_key', $key)->whereDate('occurs_on', $rowDue)->first();
                if ($scope === 'today') {
                    ($dayPlan ?? new CalendarDayPlan(['date' => $date, 'item_key' => $key, 'occurs_on' => $rowDue]))
                        ->fill(['priority' => $priority, 'rank' => $rank, 'updated_by' => $by->id])->save();
                    continue;
                }
                $plan = DayPlan::resolve($key, $saved[$key] ?? null, $all);
                if ($row !== $moved && ($dayPlan !== null || $plan['priority'] !== $priority)) {
                    // Las demás del grupo que están ahí solo por hoy (o por atrasadas) no cambian su prioridad de siempre
                    $dayPlan?->update(['rank' => $rank]);
                    continue;
                }
                CalendarItemPlan::updateOrCreate(['item_key' => $key], [
                    'priority' => $priority,
                    'minutes' => $plan['minutes'],
                    'rank' => $rank,
                    'updated_by' => $by->id,
                ] + ($row === $moved && $fromUrgent ? ['keep_late' => true] : []));
                if ($row === $moved) {
                    $this->book->forget($key, ['priority']);
                    $dayPlan?->delete();
                }
            }
        });
        self::forgetToday();

        return $undo;
    }

    /** «Deshacer» un cambio de lugar: la cosa y su grupo vuelven a como estaban. */
    public function undoMove(string $undo, User $by): void
    {
        $was = Cache::pull("calendar.undo.{$undo}");
        if (!is_array($was) || $was['by'] !== $by->id) {
            throw ValidationException::withMessages(['undo' => 'Ese cambio ya no se puede deshacer. Muévela otra vez a donde estaba.']);
        }
        DB::transaction(function () use ($was) {
            CalendarDayPlan::whereDate('date', $was['date'])->whereIn('item_key', $was['keys'])->delete();
            CalendarItemPlan::whereIn('item_key', $was['keys'])->whereNotIn('item_key', array_column($was['plans'], 'item_key'))->delete();
            foreach ($was['plans'] as $row) {
                CalendarItemPlan::updateOrCreate(['item_key' => $row['item_key']], $row);
            }
            foreach ($was['days'] as $row) {
                CalendarDayPlan::create($row);
            }
        });
        self::forgetToday();
    }

    /** Guarda cómo estaban esas cosas (lo de siempre y lo de ese día) para poder deshacer. */
    private function rememberPlaces(array $keys, string $date, User $by): string
    {
        $undo = (string) Str::uuid();
        Cache::put("calendar.undo.{$undo}", [
            'by' => $by->id,
            'date' => $date,
            'keys' => $keys,
            'plans' => CalendarItemPlan::whereIn('item_key', $keys)->get(['item_key', 'priority', 'minutes', 'rank', 'keep_late', 'updated_by'])->toArray(),
            'days' => CalendarDayPlan::whereDate('date', $date)->whereIn('item_key', $keys)->get(['date', 'item_key', 'occurs_on', 'priority', 'rank', 'updated_by'])->toArray(),
        ], now()->addMinutes(self::UNDO_MINUTES));

        return $undo;
    }

    /** Si hoy está en Urgente sin que nadie la pusiera ahí: por atrasada o porque ya es su hora. */
    private function autoUrgent(string $planKey, CarbonImmutable $now): bool
    {
        $today = $this->today($now);
        foreach ([[$today['overdue'], true], [$today['items'], false]] as [$list, $late]) {
            foreach ($list as $item) {
                if (self::planKeyOf($item) === $planKey) {
                    return DayPlan::stageOf(['day_priority' => null, 'keep_late' => false, 'priority' => 'normal'] + $item, $late, $this->clock($now)) === 'urgent';
                }
            }
        }

        return false;
    }

    /**
     * .107 "Volver al orden automático": se olvida el orden arrastrado (las prioridades y los minutos quedan). 24/12/2026:
     * también lo que se cambió solo por hoy, y lo atrasado vuelve a pasar solo a Urgente.
     */
    public function resetOrder(): void
    {
        CalendarItemPlan::whereNotNull('rank')->orWhere('keep_late', true)->update(['rank' => null, 'keep_late' => false]);
        CalendarDayPlan::query()->delete();
        self::forgetToday();
    }

    public function saveSettings(array $rules, User $by, CarbonImmutable $now): array
    {
        $this->settings->saveRules($rules, $by, $now);
        self::forgetToday();

        return $this->settings();
    }

    /** Marca una aparición como hecha o descartada (con una nota si se quiere). Solo un día que le toca. */
    public function mark(string $itemKey, string $due, string $status, ?string $note, User $by, string $source = 'owner'): void
    {
        if ($status === 'done' && in_array($itemKey, self::PAID_BY_PAYMENT, true)) {
            throw ValidationException::withMessages(['status' => 'Esto se tilda solo cuando registras los pagos: usa «Registrar pago».']);
        }
        if (!$this->exists($itemKey, $due)) {
            throw ValidationException::withMessages(['item_key' => 'Eso ya no está en el calendario en esa fecha. Actualiza la página.']);
        }
        if ($itemKey === DayGroups::DECISIONS) {
            $this->dismissDecisions($due, $status, $by, $source);

            return;
        }
        DB::transaction(function () use ($itemKey, $due, $status, $note, $source, $by) {
            CalendarMark::updateOrCreate(
                ['item_key' => $itemKey, 'occurs_on' => $due],
                ['status' => $status, 'note' => $note, 'source' => $source, 'marked_by' => $by->id],
            );
            // .108: al hacerla, su reloj termina (y queda si fue a tiempo); al descartarla, se pausa
            if ($timer = $this->timerOf($itemKey, $due)) {
                $now = CarbonImmutable::now();
                $elapsed = TimerRules::elapsed($timer->spent_seconds, self::immutable($timer->started_at), $now);
                $timer->fill(['spent_seconds' => $elapsed, 'started_at' => null]);
                if ($status === 'done') {
                    $timer->fill(['finished_at' => $now, 'on_time' => TimerRules::onTime($elapsed, $timer->minutes)]);
                }
                $timer->save();
            }
        });
        self::forgetToday();
    }

    /** "Deshacer": la aparición vuelve a quedar pendiente (si se había tildado sola, sigue tildada). */
    public function unmark(string $itemKey, string $due): void
    {
        if ($itemKey === DayGroups::DECISIONS) {
            CalendarMark::whereDate('occurs_on', $due)->where('note', DayGroups::TOGETHER)->whereIn('item_key', self::decisionKeys())->delete();
            self::forgetToday();

            return;
        }
        CalendarMark::where('item_key', $itemKey)->whereDate('occurs_on', $due)->delete();
        // .108: si tenía reloj, vuelve a quedar en pausa con lo que corrió
        $this->timerOf($itemKey, $due)?->update(['finished_at' => null, 'on_time' => null]);
        self::forgetToday();
    }

    /**
     * «Descartar hoy» en «Decisiones de hoy»: descarta las que quedan (las que lleguen después salen igual). Hecha no se
     * marca: cada decisión se resuelve con sus botones y la línea se termina sola.
     */
    private function dismissDecisions(string $due, string $status, User $by, string $source): void
    {
        if ($status === 'done') {
            throw ValidationException::withMessages(['status' => 'Esto se termina solo cuando resuelves cada decisión: ábrela y usa sus botones.']);
        }
        $day = CarbonImmutable::parse($due);
        $group = collect($this->range($day, $day, CarbonImmutable::now())['days'][$due] ?? [])->firstWhere('item_key', DayGroups::DECISIONS);
        DB::transaction(function () use ($group, $by, $source) {
            foreach (array_filter($group['children'] ?? [], [DayGroups::class, 'isOpen']) as $child) {
                CalendarMark::updateOrCreate(['item_key' => $child['item_key'], 'occurs_on' => $child['due_date']],
                    ['status' => 'dismissed', 'note' => DayGroups::TOGETHER, 'source' => $source, 'marked_by' => $by->id]);
            }
        });
        self::forgetToday();
    }

    /** @return list<string> */
    private static function decisionKeys(): array
    {
        return array_map(fn ($k) => "rule:{$k}", array_keys(DayGroups::PARENTS, 'decisions', true));
    }

    /**
     * .108: el reloj de una tarea de hoy (o atrasada): "start" (empezar o seguir; el que corría se pausa: uno a la vez),
     * "pause", "extend" (+5 min) y "later" ("Más tarde": se pausa y va al final de su etapa). "Hecho" es mark().
     */
    public function timer(string $action, string $itemKey, string $due, User $by, CarbonImmutable $now): void
    {
        if ($due > $now->toDateString() || !$this->exists($itemKey, $due)) {
            throw ValidationException::withMessages(['item_key' => 'Eso no está para hoy en el calendario. Actualiza la página.']);
        }
        $timer = $this->timerOf($itemKey, $due);
        if ($timer?->finished_at !== null && $timer !== null) {
            throw ValidationException::withMessages(['item_key' => 'Esa ya está hecha. Si quieres seguirla, primero toca "Deshacer".']);
        }
        DB::transaction(function () use ($action, $itemKey, $due, $by, $now, $timer) {
            $timer ??= new CalendarTimer(['item_key' => $itemKey, 'occurs_on' => $due, 'minutes' => $this->minutesOf($itemKey, $due, $now), 'user_id' => $by->id]);
            if ($action === 'start') {
                CalendarTimer::whereNotNull('started_at')->whereNull('finished_at')->when($timer->exists, fn ($q) => $q->whereKeyNot($timer->getKey()))
                    ->get()->each(fn (CalendarTimer $other) => self::pause($other, $now)->save());
                $timer->fill(['started_at' => $timer->started_at ?? $now, 'later_at' => null]);
            } elseif ($action === 'pause') {
                self::pause($timer, $now);
            } elseif ($action === 'extend') {
                $timer->extra_minutes = min(TimerRules::MAX_EXTRA, (int) $timer->extra_minutes + TimerRules::EXTEND);
            } else {
                self::pause($timer, $now)->later_at = $now;
            }
            $timer->save();
        });
        self::forgetToday();
    }

    private static function pause(CalendarTimer $timer, CarbonImmutable $now): CalendarTimer
    {
        if ($timer->started_at !== null) {
            $timer->fill(['spent_seconds' => TimerRules::elapsed((int) $timer->spent_seconds, self::immutable($timer->started_at), $now), 'started_at' => null]);
        }

        return $timer;
    }

    /** Anota una nota nueva (del dueño o, más adelante, del asistente). */
    public function createNote(array $input, User $by, string $source = 'owner'): CalendarNote
    {
        $fields = $this->checked($input);
        $plan = $this->checkedPlan($input);
        $note = CalendarNote::create($fields + ['source' => $source, 'created_by' => $by->id, 'updated_by' => $by->id]);
        CalendarItemPlan::updateOrCreate(['item_key' => $note->itemKey()], $plan + DayPlan::NOTE_DEFAULT + ['updated_by' => $by->id]);
        self::forgetToday();

        return $note;
    }

    public function updateNote(CalendarNote $note, array $input, User $by): CalendarNote
    {
        $fields = $this->checked($input);
        $plan = $this->checkedPlan($input);
        if ($fields['time'] !== $note->fields()['time']) {
            $this->book->forget($note->itemKey(), ['start']);
        }
        $note->update($fields + ['updated_by' => $by->id]);
        if ($plan !== []) {
            $this->savePlan([['item_key' => $note->itemKey()] + $plan], $by);
        }
        self::forgetToday();

        return $note;
    }

    /** "Borrar" una nota: se archiva y deja de salir en el calendario (lo que se tildó queda guardado). */
    public function archiveNote(CalendarNote $note, User $by): void
    {
        $note->update(['archived_at' => now(), 'archived_by' => $by->id]);
        self::forgetToday();
    }

    /** Hoy en una frase: "Hoy tienes 3 cosas por hacer y 1 atrasada." */
    public static function summary(int $pending, int $overdue): string
    {
        if ($pending === 0 && $overdue === 0) {
            return 'Hoy no tienes nada pendiente.';
        }
        $parts = [];
        if ($pending > 0) {
            $parts[] = $pending === 1 ? '1 cosa por hacer' : "{$pending} cosas por hacer";
        }
        if ($overdue > 0) {
            $parts[] = $overdue === 1 ? '1 atrasada' : "{$overdue} atrasadas";
        }

        return 'Hoy tienes ' . implode(' y ', $parts) . '.';
    }

    /** Lo que mandó la pantalla, limpio y revisado; si algo está mal, avisa qué casilla. */
    private function checked(array $input): array
    {
        $fields = NoteRules::normalize($input);
        if ($problems = NoteRules::problems($fields)) {
            throw ValidationException::withMessages($problems);
        }

        return $fields;
    }

    private function timerOf(string $itemKey, string $due): ?CalendarTimer
    {
        return CalendarTimer::where('item_key', $itemKey)->whereDate('occurs_on', $due)->first();
    }

    /** Los minutos que toma una cosa ahora (los del dueño o los de siempre): con eso empieza su reloj. */
    private function minutesOf(string $itemKey, string $due, CarbonImmutable $now): int
    {
        // 24/12/2026: los que se ven hoy (una línea que junta varias toma la suma de lo que falta adentro; por horas, los de ese día)
        $today = $this->today($now);
        foreach (array_merge($today['items'], $today['overdue']) as $item) {
            if (self::planKeyOf($item) === "{$itemKey}|{$due}") {
                return max(1, min(DayPlan::MAX_MINUTES, (int) $item['minutes']));
            }
        }
        $plans = $this->plans([$itemKey, DayPlan::ALL_EXPENSES]);

        return DayPlan::resolve($itemKey, $plans[$itemKey] ?? null, $plans[DayPlan::ALL_EXPENSES] ?? null)['minutes'];
    }

    /**
     * .108: el reloj de cada cosa de la lista, por "item_key|due_date": sus minutos, los "+5", lo que corrió, desde cuándo
     * corre (null: en pausa), cuándo se acaba, si se dejó para después y si se hizo a tiempo.
     */
    private function timersOf(array $items): array
    {
        if ($items === []) {
            return [];
        }
        $wanted = array_flip(array_map([self::class, 'planKeyOf'], $items));
        $out = [];
        $rows = CalendarTimer::whereIn('item_key', array_unique(array_column($items, 'item_key')))
            ->whereIn('occurs_on', array_unique(array_column($items, 'due_date')))->get();
        foreach ($rows as $t) {
            $key = $t->item_key . '|' . $t->occurs_on->toDateString();
            if (!isset($wanted[$key])) {
                continue;
            }
            $started = self::immutable($t->started_at);
            $out[$key] = [
                'minutes' => $t->minutes,
                'extra_minutes' => $t->extra_minutes,
                'spent_seconds' => $t->spent_seconds,
                'started_at' => $started?->toIso8601String(),
                'ends_at' => TimerRules::endsAt($t->minutes, $t->extra_minutes, $t->spent_seconds, $started)?->toIso8601String(),
                'later_at' => $t->later_at?->toIso8601String(),
                'finished' => $t->finished_at !== null,
                'on_time' => $t->on_time,
            ];
        }

        return $out;
    }

    /** .108: cuánto sueles tardar en cada cosa (desde la 3.ª vez con el reloj), en minutos. */
    public function usual(array $itemKeys): array
    {
        if ($itemKeys === []) {
            return [];
        }
        $seconds = [];
        CalendarTimer::whereIn('item_key', array_values(array_unique($itemKeys)))->whereNotNull('finished_at')
            ->orderByDesc('finished_at')->limit(1000)->get(['item_key', 'spent_seconds'])
            ->each(function (CalendarTimer $t) use (&$seconds) { $seconds[$t->item_key][] = $t->spent_seconds; });

        return array_filter(array_map([TimerRules::class, 'usual'], $seconds), fn ($m) => $m !== null);
    }

    /**
     * .108: lo de hoy en números de verdad (hechas a tiempo con el reloj y la racha), y el resumen del día guardado (de ahí
     * sale la racha de mañana). El día queda completo cuando no falta nada, ni de hoy ni atrasado.
     */
    private function score(array $items, array $overdue, CarbonImmutable $now): array
    {
        $today = $now->toDateString();
        $finished = CalendarTimer::whereBetween('finished_at', [$now->startOfDay(), $now->endOfDay()])->get(['on_time']);
        $onTime = $finished->where('on_time', true)->count();
        // Dueño, 15/12/2026: «La landing no abre» no cuenta para la racha: no frena el día completo y, sola (un domingo), no
        // lo hace completo (ReminderRules::countsForStreak)
        $counted = array_filter($items, fn ($i) => ($i['streak'] ?? true) !== false);
        $allDone = $counted !== [] && $overdue === [] && !array_filter($counted, fn ($i) => $i['status'] === 'pending' && !($i['optional'] ?? false));
        $day = CalendarDay::whereDate('date', $today)->first() ?? new CalendarDay(['date' => $today]);
        $day->fill([
            'total' => count($items),
            'done' => count(array_filter($items, fn ($i) => $i['status'] === 'done')),
            'timed' => $finished->count(),
            'on_time' => $onTime,
            'all_done_at' => $allDone ? ($day->all_done_at ?? $now) : null,
        ])->save();

        $days = CalendarDay::where('date', '>=', $now->subDays(400)->toDateString())->get(['date', 'all_done_at'])
            ->mapWithKeys(fn (CalendarDay $d) => [$d->date->toDateString() => $d->all_done_at !== null])->all();

        // n8n-6 (dueño, 15/12/2026: «No voy a trabajar ninguno de los 4 días de los feriados que tocan»): un feriado no corta la racha
        $holidays = \App\Services\Business\Holidays::dates();

        return ['on_time' => $onTime, 'timed' => $finished->count(), 'streak' => TimerRules::streak($days, $today, $holidays), 'best' => TimerRules::best($days, $holidays)];
    }

    /**
     * Ajuste del dueño (15/12/2026, por el chat: «Tu día» no sale los feriados: ni la rutina, ni el bloque de Meta Ads, ni los
     * pagos; y la racha no se corta): la lista de feriados del sistema (Business\Holidays, «business.holidays»). Un feriado es
     * como un domingo (Rules\Schedule): lo de todos los días no sale y lo que se repite se corre. La única excepción es la
     * misma del domingo: «La landing no abre» (.243, repetición 'all_days', no cuenta para la racha) sale todos los días,
     * también el domingo y el feriado, porque mientras no abra los anuncios gastan sin traer pedidos. Lo atrasado de los días
     * anteriores se sigue viendo, como un domingo.
     *
     * @return list<string>
     */
    private static function holidays(): array
    {
        return \App\Services\Business\Holidays::dates();
    }

    /** Cuántos días se leen de más a cada lado (lo que se corre por un domingo o un feriado puede caer adentro). */
    private static function reach(array $holidays): int
    {
        return Schedule::reach($holidays);
    }

    /** Ajuste del 15/12/2026: los feriados de la lista que caen entre dos días (para que la pantalla diga «Es feriado»). */
    private static function holidaysBetween(string $from, string $to): array
    {
        return array_values(array_filter(self::holidays(), fn (string $d) => $d >= $from && $d <= $to));
    }

    private static function planKeyOf(array $item): string
    {
        return $item['item_key'] . '|' . $item['due_date'];
    }

    private static function immutable(mixed $date): ?CarbonImmutable
    {
        return $date ? CarbonImmutable::parse($date) : null;
    }

    /** .107: la prioridad y los minutos que llegaron con una nota (solo los que vinieron), revisados. */
    private function checkedPlan(array $input): array
    {
        $plan = array_filter([
            'priority' => $input['priority'] ?? null,
            'minutes' => ($input['minutes'] ?? '') !== '' ? $input['minutes'] : null,
        ], fn ($v) => $v !== null);
        if ($problems = DayPlan::problems($plan['priority'] ?? null, $plan['minutes'] ?? null)) {
            throw ValidationException::withMessages($problems);
        }
        if (isset($plan['minutes'])) {
            $plan['minutes'] = (int) $plan['minutes'];
        }

        return $plan;
    }

    /** .107: si esa cosa existe en el calendario (sin importar el día), para guardarle su prioridad y sus minutos. */
    private function knownKey(string $itemKey): bool
    {
        if ($itemKey === DayPlan::ALL_EXPENSES || $itemKey === DayGroups::DECISIONS) {
            return true;
        }
        if (preg_match('/^note:(\d+)$/', $itemKey, $m)) {
            return CalendarNote::active()->whereKey((int) $m[1])->exists();
        }
        if (preg_match('/^rule:(\w+)$/', $itemKey, $m)) {
            return isset(ReminderRules::RULES[$m[1]]);
        }
        if (preg_match('/^expense:(\d+)$/', $itemKey, $m)) {
            return RecurringExpense::whereKey((int) $m[1])->exists();
        }

        return false;
    }

    /** @return array<string, array{priority: string, minutes: int, rank: ?int, keep_late: bool}> lo que guardó el dueño, por cosa */
    private function plans(array $itemKeys): array
    {
        if ($itemKeys === []) {
            return [];
        }

        return CalendarItemPlan::whereIn('item_key', array_values(array_unique($itemKeys)))->get(['item_key', 'priority', 'minutes', 'rank', 'keep_late'])
            ->mapWithKeys(fn (CalendarItemPlan $p) => [$p->item_key => ['priority' => $p->priority, 'minutes' => $p->minutes, 'rank' => $p->rank, 'keep_late' => (bool) $p->keep_late]])
            ->all();
    }

    /** Los minutos de cada cosa: los que puso el dueño, o los de siempre. @return array<string, int> */
    public function minutesFor(array $itemKeys): array
    {
        $plans = $this->plans(array_merge($itemKeys, [DayPlan::ALL_EXPENSES]));
        $out = [];
        foreach ($itemKeys as $key) {
            $out[$key] = DayPlan::resolve($key, $plans[$key] ?? null, $plans[DayPlan::ALL_EXPENSES] ?? null)['minutes'];
        }

        return $out;
    }

    /** .107: a cada cosa, su prioridad, sus minutos y su lugar (lo del dueño, o lo de siempre). */
    private function withPlan(array $items): array
    {
        $plans = $this->plans(array_merge(array_column($items, 'item_key'), [DayPlan::ALL_EXPENSES]));
        $all = $plans[DayPlan::ALL_EXPENSES] ?? null;

        // El que ya trae sus minutos («Decisiones de hoy»: la suma) se queda con ellos
        return array_map(fn (array $item) => $item + DayPlan::resolve($item['item_key'], $plans[$item['item_key']] ?? null, $all)
            + ['keep_late' => $plans[$item['item_key']]['keep_late'] ?? false], $items);
    }

    /**
     * 24/12/2026: junta lo que va en una sola línea (DayGroups) y le pone lo que el dueño cambió «solo hoy». Lo atrasado se
     * junta por su día y toma lo de hoy después (pastOpen): $late es el día en que se ve.
     */
    private function folded(array $items, string $today, ?string $late = null): array
    {
        $items = DayGroups::fold($items, $this->settings->rules(), $today);
        if (in_array(DayGroups::DECISIONS, array_column($items, 'item_key'), true)) {
            $plan = $this->withPlan([['item_key' => DayGroups::DECISIONS]])[0];
            $items = array_map(fn ($i) => $i['item_key'] === DayGroups::DECISIONS ? $i + $plan : $i, $items);
        }

        $items = $this->book->dress($items, $late);

        return $late === null ? $this->withDayPlan($items) : $items;
    }

    /** La prioridad y el lugar que el dueño puso «solo hoy»: $on es ese día (sin él, el día en que se muestra cada cosa). */
    private function withDayPlan(array $items, ?string $on = null): array
    {
        if ($items === []) {
            return [];
        }
        $rows = CalendarDayPlan::whereIn('item_key', array_values(array_unique(array_column($items, 'item_key'))))
            ->when($on !== null, fn ($q) => $q->whereDate('date', $on))->get()
            ->keyBy(fn (CalendarDayPlan $p) => $p->date->toDateString() . '|' . $p->item_key . '|' . $p->occurs_on->toDateString());

        return array_map(function (array $item) use ($rows, $on) {
            $row = $rows->get(($on ?? $item['date']) . '|' . self::planKeyOf($item));

            return $item + ['day_priority' => $row?->priority, 'day_rank' => $row?->rank];
        }, $items);
    }

    /** Una línea que junta varias se termina sola con la última: ahí para su reloj (y queda si fue a tiempo). */
    private function finishGroupTimers(array $items, CarbonImmutable $now): void
    {
        foreach ($items as $item) {
            if (!isset($item['children']) || !self::closed($item)) {
                continue;
            }
            $timer = $this->timerOf($item['item_key'], $item['due_date']);
            if ($timer === null || $timer->started_at === null || $timer->finished_at !== null) {
                continue;
            }
            $elapsed = TimerRules::elapsed((int) $timer->spent_seconds, self::immutable($timer->started_at), $now);
            $timer->fill(['spent_seconds' => $elapsed, 'started_at' => null]);
            if ($item['status'] === 'done') {
                $timer->fill(['finished_at' => $now, 'on_time' => TimerRules::onTime($elapsed, $timer->minutes)]);
            }
            $timer->save();
        }
    }

    /** Lo que queda por hacer de una lista (pendiente), en su orden. */
    private static function pendingOf(array $items): array
    {
        return array_values(array_filter($items, fn ($i) => $i['status'] === 'pending'));
    }

    /** Si esa cosa existe y le toca ese día. */
    private function exists(string $itemKey, string $due): bool
    {
        if (preg_match('/^note:(\d+)$/', $itemKey, $m)) {
            $note = CalendarNote::active()->find((int) $m[1]);

            return $note !== null && Schedule::isDue($note->pattern(), $due, self::holidays());
        }
        if ($itemKey === DayGroups::DECISIONS) {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1 && $due >= $this->settings->startedOn(CarbonImmutable::now());
        }
        if (preg_match('/^rule:(\w+)$/', $itemKey, $m) && isset(ReminderRules::RULES[$m[1]])) {
            $rules = $this->settings->rules();

            return $rules[$m[1]]['on'] && $due >= $this->settings->startedOn(CarbonImmutable::now())
                && Schedule::isDue(ReminderRules::pattern($m[1], $rules), $due, self::holidays());
        }
        if (preg_match('/^expense:(\d+)$/', $itemKey, $m)) {
            $recurring = RecurringExpense::where('is_active', true)->find((int) $m[1]);

            return $recurring !== null
                && in_array($due, array_column(app(OtherPayments::class)->dueDates($recurring, $due), 'due_date'), true);
        }

        return false;
    }

    /**
     * Las apariciones que se muestran entre dos días, todavía sin estado: las notas del dueño y los recordatorios del
     * sistema que están encendidos.
     *
     * @return list<array>
     */
    private function occurrences(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        return array_merge($this->noteOccurrences($from, $to), $this->ruleOccurrences($from, $to, $now), $this->expenseOccurrences($from, $to, $now));
    }

    /**
     * Los vencimientos de los gastos fijos de Finanzas (paso 3): en su día de pago, o el sábado antes si cae domingo. Desde
     * el primer día del calendario (antes, lo vencido se ve en Finanzas).
     *
     * @return list<array>
     */
    private function expenseOccurrences(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $started = $this->settings->startedOn($now);
        $today = $now->toDateString();
        $items = [];
        // Ajuste del 15/12/2026: un pago que cae feriado se adelanta al día de trabajo anterior (el del 1/1 al 30/12)
        $holidays = self::holidays();
        $reach = self::reach($holidays);
        foreach ($this->facts->expenses($to->addDays($reach)) as $expense) {
            foreach ($expense['dues'] as $due) {
                $date = Schedule::shift(CarbonImmutable::parse($due['due_date']), $expense['frequency'], 'payment', $holidays)->toDateString();
                if ($due['due_date'] < $started || $date < $from->toDateString() || $date > $to->toDateString()) {
                    continue;
                }
                $o = ExpenseRules::occurrence($expense['id'], $expense['name'], $expense['category'], $due, $today);
                $items[] = [
                    'item_key' => 'expense:' . $expense['id'],
                    'date' => $date,
                    'due_date' => $due['due_date'],
                    'type' => 'payment',
                    'group' => null,
                    'source' => 'system',
                    'title' => $o['title'],
                    'details' => $o['details'],
                    'time' => null,
                    'repeat_label' => $expense['schedule'],
                    'help' => ExpenseRules::HELP,
                    'base_text' => 'Pago: ' . $o['title'] . '. ' . $o['details'],
                    'accumulates' => true,
                    'auto' => true,
                    'auto_done' => $o['auto_done'],
                    'auto_note' => $o['auto_note'],
                    'link' => '/finanzas?tab=recurring',
                    'actions' => $o['actions'],
                    'lines' => [],
                    'note_id' => null,
                    'note_fields' => null,
                ];
            }
        }

        return $items;
    }

    /** @return list<array> */
    private function noteOccurrences(CarbonImmutable $from, CarbonImmutable $to): array
    {
        // Un día de más a cada lado: lo que cae domingo se corre al sábado o al lunes (con feriados, hasta 4: ajuste del 15/12/2026)
        $holidays = self::holidays();
        $reach = self::reach($holidays);
        $lo = $from->subDays($reach)->toDateString();
        $hi = $to->addDays($reach)->toDateString();
        $moved = $this->book->moved();
        $notes = CalendarNote::active()
            ->where(fn ($q) => $q->whereIn('id', array_map(fn ($k) => (int) substr($k, 5), array_keys($moved)))->orWhere(fn ($q) => $q
                ->where('date', '<=', $hi)
                ->where(fn ($q) => $q->where('repeat', '!=', 'none')->orWhere('date', '>=', $lo))
                ->where(fn ($q) => $q->whereNull('repeat_until')->orWhere('repeat_until', '>=', $lo))))
            ->get();

        $items = [];
        foreach ($notes as $note) {
            $fields = $note->fields();
            $pattern = $note->pattern();
            $away = $moved[$note->itemKey()] ?? [];
            // 24/12/2026: las que el dueño pasó de día salen en el que eligió, no en el suyo
            $dates = array_filter(Schedule::dates($pattern, $from, $to, $holidays), fn ($d) => !isset($away[$d['due']]));
            foreach ($away as $due => $date) {
                if ($date >= $from->toDateString() && $date <= $to->toDateString() && Schedule::isDue($pattern, $due, $holidays)) {
                    $dates[] = ['date' => $date, 'due' => $due, 'owner' => true];
                }
            }
            foreach ($dates as $d) {
                $items[] = [
                    'item_key' => $note->itemKey(),
                    'date' => $d['date'],
                    'due_date' => $d['due'],
                    'moved_by_owner' => $d['owner'] ?? false,
                    'type' => $fields['kind'],
                    'group' => null,
                    'source' => $note->source,
                    'title' => $fields['title'],
                    'details' => $fields['details'],
                    'time' => $fields['time'],
                    'repeat_label' => Schedule::label($pattern),
                    'help' => null,
                    'base_text' => NoteRules::text($fields),
                    // .129 (dueño: "no se acumula"): la de todos los días es como las tareas de todos los días: la de hoy reemplaza a la de ayer
                    // 24/12/2026: tampoco la de lunes a viernes (cinco días o más por semana)
                    'accumulates' => !Schedule::isRoutine($pattern),
                    'auto' => false,
                    'auto_done' => false,
                    'auto_note' => null,
                    'link' => null,
                    'actions' => [],
                    'lines' => [],
                    'note_id' => $note->id,
                    'note_fields' => $fields,
                ];
            }
        }

        return $items;
    }

    /** @return list<array> */
    private function ruleOccurrences(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $rules = $this->settings->rules();
        $today = $now->toDateString();
        // Los recordatorios del sistema existen desde que existe el calendario: antes no hay nada que hacer ni atrasado
        $started = $this->settings->startedOn($now);
        // Ajuste del 15/12/2026: la rutina y el bloque de Meta Ads no salen un feriado; lo demás se corre como el domingo
        $holidays = self::holidays();
        $reach = self::reach($holidays);
        $facts = $this->facts->forRange($from->subDays($reach), $to->addDays($reach));
        // Lo de ahora (conciliación, por aprobar, inventario) solo hace falta si hoy está en el rango
        if ($today >= $from->toDateString() && $today <= $to->toDateString()) {
            $facts += $this->facts->now($now);
        }

        // Las fechas de cada recordatorio encendido; los pagos de la semana piden los datos de su semana
        $dates = [];
        $weeks = ['sellers_pay' => [], 'agencies_pay' => []];
        foreach (ReminderRules::RULES as $key => $rule) {
            if (!$rules[$key]['on']) {
                continue;
            }
            $dates[$key] = array_values(array_filter(Schedule::dates(ReminderRules::pattern($key, $rules), $from, $to, $holidays), fn ($d) => $d['due'] >= $started));
            if (isset($weeks[$key])) {
                foreach ($dates[$key] as $d) {
                    $weeks[$key][] = ReminderRules::lastWeek(CarbonImmutable::parse($d['due']))[0]->toDateString();
                }
            }
        }
        if ($weeks['sellers_pay'] !== [] || $weeks['agencies_pay'] !== []) {
            $facts += $this->facts->weeks($weeks['sellers_pay'], $weeks['agencies_pay']);
        }
        // .153: la comisión del líder de editores de cada quincena que sale
        if (($dates['editor_leader_pay'] ?? []) !== []) {
            $facts += $this->facts->editorCommissions(array_column($dates['editor_leader_pay'], 'due'), $now);
        }
        // .67: el trabajo de los editores (la semana que se revisa) y lo que aprendimos (los 7 días antes), si ya empezó
        $editorWeeks = array_values(array_filter(array_map(fn ($d) => ReminderRules::lastWeek(CarbonImmutable::parse($d['due']))[0]->toDateString(), $dates['editors_week'] ?? []),
            fn ($monday) => $monday <= $today));
        $learningDays = array_values(array_filter(array_column($dates['learnings_week'] ?? [], 'due'), fn ($due) => $due <= $today));
        if ($editorWeeks !== [] || $learningDays !== []) {
            $facts += $this->facts->metaWeeks($editorWeeks, $learningDays);
        }
        // .108: las horas de lo que pasó (entregó, aprobó…) se dicen en la hora del dueño
        $facts += ['zone' => $this->settings->timezone(), 'business_zone' => CalendarSettings::BUSINESS_ZONE];

        $items = [];
        foreach ($dates as $key => $list) {
            $rule = ReminderRules::RULES[$key];
            $pattern = ReminderRules::pattern($key, $rules);
            foreach ($list as $d) {
                $o = ReminderRules::occurrence($key, $d['due'], $today, $facts);
                if ($o['hidden'] ?? false) {
                    continue;
                }
                $items[] = [
                    'item_key' => "rule:{$key}",
                    'date' => $d['date'],
                    'due_date' => $d['due'],
                    'type' => $rule['type'],
                    'group' => $rule['group'],
                    'source' => 'system',
                    'title' => $o['title'],
                    'details' => $o['details'],
                    'time' => null,
                    'repeat_label' => Schedule::label($pattern),
                    'help' => $rule['help'],
                    'base_text' => Schedule::TYPES[$rule['type']] . ': ' . $o['title'] . '. ' . $o['details'],
                    'accumulates' => $rule['accumulates'],
                    'auto' => $rule['auto'],
                    // .219: lo que no frena nada (no cuenta para la racha ni para «Día completo»)
                    'optional' => $rule['optional'] ?? false,
                    // Dueño, 15/12/2026: lo que no cuenta para la racha («La landing no abre»); la pantalla lo usa para «Día completo»,
                    // como score
                    'streak' => ReminderRules::countsForStreak("rule:{$key}"),
                    'auto_done' => $o['auto_done'],
                    'auto_note' => $o['auto_note'],
                    'link' => $o['link'],
                    'actions' => $o['actions'],
                    'lines' => $o['lines'],
                    'note_id' => null,
                    'note_fields' => null,
                ];
            }
        }

        return $items;
    }

    /**
     * Les suma a las apariciones cómo están (hecha, descartada, pendiente, atrasada) y su frase, y las ordena. Lo que se
     * tildó solo cuenta como hecho; lo de todos los días que pasó sin hacerse no se muestra.
     */
    private function withStatus(array $items, string $today): array
    {
        if ($items === []) {
            return [];
        }
        $items = $this->withPlan($items);
        $zone = $this->settings->timezone();
        $marks = CalendarMark::with('marker:id,names,surnames')
            ->whereIn('item_key', array_unique(array_column($items, 'item_key')))
            ->whereIn('occurs_on', array_unique(array_column($items, 'due_date')))
            ->get()
            ->keyBy(fn (CalendarMark $m) => $m->item_key . '|' . $m->occurs_on->toDateString());

        $out = [];
        foreach ($items as $item) {
            $mark = $marks->get($item['item_key'] . '|' . $item['due_date']);
            $status = $mark?->status ?? ($item['auto_done'] ? 'done' : null);
            $item['status'] = Schedule::status($status, $item['date'], $today, $item['accumulates']);
            if ($item['status'] === 'missed') {
                continue;
            }
            $item['text'] = HourBook::sentence($item['base_text'], $item);
            $item['mark'] = $mark ? [
                'status' => $mark->status,
                'note' => $mark->note,
                'source' => $mark->source,
                'by' => $mark->marker ? PersonName::of($mark->marker->names, $mark->marker->surnames) : null,
                'at' => $mark->updated_at?->format('Y-m-d H:i'),
                // .108: la misma, en la hora del dueño (lo que se ve)
                'at_zone' => $mark->updated_at?->copy()->setTimezone($zone)->format('Y-m-d H:i'),
            ] : ($item['auto_done'] ? ['status' => 'done', 'note' => $item['auto_note'], 'source' => 'auto', 'by' => null, 'at' => null, 'at_zone' => null] : null);
            unset($item['base_text'], $item['auto_done'], $item['auto_note']);
            $out[] = $item;
        }

        // Primero lo pendiente; después lo propio del día, Meta Ads y la rutina, por hora (sin hora al final), tipo y título
        usort($out, fn ($a, $b) => [self::closed($a), self::GROUP_ORDER[$a['group']] ?? 0, $a['time'] ?? '99:99', self::metaOrder($a), self::TYPE_ORDER[$a['type']] ?? 9, $a['title']]
            <=> [self::closed($b), self::GROUP_ORDER[$b['group']] ?? 0, $b['time'] ?? '99:99', self::metaOrder($b), self::TYPE_ORDER[$b['type']] ?? 9, $b['title']]);

        return $out;
    }

    /** .67: el bloque de Meta Ads va en el orden del trabajo (análisis, aprobar, entregas, al día, banca), no por tipo. */
    private static function metaOrder(array $item): int
    {
        return $item['group'] === 'meta' ? (int) array_search(substr($item['item_key'], 5), array_keys(ReminderRules::RULES), true) : 0;
    }

    private static function closed(array $item): int
    {
        return in_array($item['status'], ['done', 'dismissed'], true) ? 1 : 0;
    }
}

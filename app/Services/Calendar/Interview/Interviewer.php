<?php

namespace App\Services\Calendar\Interview;

use App\Models\CalendarInterview;
use App\Models\User;
use App\Services\Business\Holidays;
use App\Services\Calendar\Advisor;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\BusyHours;
use App\Services\Calendar\CalendarSettings;
use App\Services\Calendar\DayItems;
use App\Services\Calendar\Rules\DayHours;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * «Tu entrevista de la mañana» en «Tu día» (dueño, 24/12/2026: «que todos los días la IA me haga como una pequeña entrevista… que me
 * ayude a ordenar mis prioridades… si lo que voy a hacer va a sumar para mis metas o no»). Lleva los pasos de hoy y guarda cada
 * respuesta, para seguir donde iba en cualquier equipo.
 *
 * La IA separa las tareas y opina qué suma (InterviewWriter); qué va hoy y las horas salen de reglas fijas (InterviewRules), y él las
 * cambia. Nada toca su día hasta «Ponerlo en mi día» (InterviewKeeper). Sin la IA, o si falla, se hace igual: él marca qué suma.
 */
class Interviewer
{
    /** Cuántas consultas a la IA al día, como mucho. */
    public const MAX_ASKS = 12;

    /** Cuántas tareas lee la IA para decir qué suma. */
    private const MAX_JUDGED = 25;

    /** Desde cuántos minutos antes del final del día ya no se ofrece. */
    private const TOO_LATE = 60;

    public function __construct(private Calendar $calendar, private CalendarSettings $settings, private InterviewGoals $goals, private InterviewWriter $writer, private BusyHours $busy)
    {
    }

    /** Lo que «Tu día» necesita saber (null: hoy no toca). $today: lo que devolvió Calendar::today. */
    public function brief(array $today, CarbonImmutable $now): ?array
    {
        $row = CalendarInterview::ofDay($now->toDateString());
        $status = $row->status ?? 'new';
        if ($status !== 'done' && (!Schedule::isWorkday($now->startOfDay(), Holidays::dates()) || $this->calendar->minuteOfDay($now) > DayHours::END - self::TOO_LATE)) {
            return null;
        }
        $out = ['status' => $status, 'step' => $row?->step, 'ai' => $this->settings->interviewAi(), 'goals' => $this->settings->goals()['list'], 'day' => null];
        $saved = $row?->data['saved'] ?? null;
        if ($status !== 'done' || $saved === null) {
            return $out;
        }
        $items = collect(array_merge($today['overdue'], $today['items'], $today['resolved'] ?? []))->keyBy(fn ($i) => DayItems::idOf($i));
        $adds = array_values(array_filter($saved['tasks'], fn ($t) => $t['group'] === 'suma' && isset($items[$t['id']]) && $items[$t['id']]['status'] !== 'dismissed'));
        $done = array_filter($adds, fn ($t) => $items[$t['id']]['status'] === 'done');
        $minutes = fn (array $list) => array_sum(array_map(fn ($t) => (int) $items[$t['id']]['minutes'], $list));
        $top = $items[$saved['top'] ?? ''] ?? null;

        return ['day' => [
            // Cuánto de hoy suma a sus metas y cuánto de eso ya hizo
            'adds' => $minutes($adds),
            'done' => $minutes($done),
            'top' => $top === null ? null : ['id' => $saved['top'], 'title' => $top['title'], 'done' => $top['status'] === 'done'],
            'marks' => (object) array_column($adds, 'goal', 'id'),
            'undo' => ($row->data['undo']['until'] ?? 0) > $now->getTimestamp() ? $row->data['undo']['key'] : null,
        ]] + $out;
    }

    /** La entrevista entera, para contestarla. */
    public function show(CarbonImmutable $now): array
    {
        return $this->full(CalendarInterview::ofDay($now->toDateString()), $now);
    }

    /** «Empezar» (o volver a hacerla): la primera vez y al empezar cada mes, primero pregunta sus metas. */
    public function begin(CarbonImmutable $now): array
    {
        return $this->alone(function () use ($now) {
            $row = CalendarInterview::ofDay($now->toDateString()) ?? new CalendarInterview(['date' => $now->toDateString(), 'asks' => 0]);
            if (!$row->exists || $row->status !== 'open') {
                // Volver a hacerla empieza de cero: lo que ya puso en su día queda como tarea de hoy
                $row->fill(['status' => 'open', 'step' => $this->settings->goals()['month'] !== $now->format('Y-m') ? 'metas' : 'todo', 'data' => [], 'finished_at' => null])->save();
            }

            return $this->full($row, $now);
        });
    }

    /** «Hoy no»: el día sale como siempre y no insiste. */
    public function skip(CarbonImmutable $now): void
    {
        $this->alone(fn () => (CalendarInterview::ofDay($now->toDateString()) ?? new CalendarInterview(['date' => $now->toDateString()]))->fill(['status' => 'skipped'])->save());
    }

    /** @param list<string> $goals sus metas en sus palabras (ninguna también vale) */
    public function saveGoals(array $goals, User $by, CarbonImmutable $now): array
    {
        $goals = array_values(array_unique(array_filter(array_map(fn ($g) => trim((string) preg_replace('/\s+/u', ' ', (string) $g)), $goals))));
        $this->settings->saveGoals(array_slice($goals, 0, InterviewRules::MAX_GOALS), $by, $now);

        return $this->change($now, fn (CalendarInterview $row) => $row->step = $row->step === 'metas' ? 'todo' : $row->step);
    }

    /** Los segundos de voz que lleva hoy (con la entrevista abierta). */
    public function spoken(CarbonImmutable $now): int
    {
        return (int) ($this->opened($now)->usage[InterviewVoice::USAGE] ?? 0);
    }

    public function addSpoken(int $seconds, CarbonImmutable $now): void
    {
        $this->alone(function () use ($seconds, $now) {
            $row = $this->opened($now);
            $row->usage = [InterviewVoice::USAGE => (int) ($row->usage[InterviewVoice::USAGE] ?? 0) + $seconds] + ($row->usage ?? []);
            $row->save();
        });
    }

    /** Paso 1: lo que tiene en la cabeza, separado en tareas. Vacío: hoy solo lo que ya está en su día. */
    public function said(string $said, CarbonImmutable $now): array
    {
        return $this->change($now, function (CalendarInterview $row, array &$data) use ($said, $now) {
            $said = trim($said);
            $data['notice'] = null;
            if ($said !== ($data['said'] ?? null) || !isset($data['new']) || ($data['again'] ?? false)) {
                $data = $this->separate($row, $data, $said, $this->open($now));
            }
            if ($data['new'] === [] && $this->open($now) === []) {
                throw ValidationException::withMessages(['said' => 'Tu día está vacío: escribe al menos una cosa que quieras hacer.']);
            }
            $row->step = 'top';
        });
    }

    /** Paso 2: si hoy solo terminara una. Si no queda nada por preguntar, pasa a lo que suma. */
    public function top(string $id, CarbonImmutable $now): array
    {
        return $this->change($now, function (CalendarInterview $row, array &$data) use ($id, $now) {
            $this->find($this->tasks($data, $now), $id);
            $data['top'] = $id;
            $data['notice'] = null;
            $data['questions'] = InterviewRules::questions($data['new'] ?? [], $id);
            if ($data['questions'] !== []) {
                $row->step = 'falta';

                return;
            }
            $this->weigh($row, $data, $now);
        });
    }

    /** Paso 3: lo que no quedó claro. @param array<string, int|bool|null> $answers id => minutos (0: no sé) o si espera a Venezuela */
    public function answers(array $answers, CarbonImmutable $now): array
    {
        return $this->change($now, function (CalendarInterview $row, array &$data) use ($answers, $now) {
            foreach ($data['questions'] ?? [] as $n => $q) {
                $value = $answers[$q['id']] ?? null;
                if ($value === null) {
                    throw ValidationException::withMessages(['answers' => 'Falta contestar una pregunta.']);
                }
                $data['questions'][$n]['answer'] = $q['kind'] === 'tiempo' ? max(0, min(240, (int) $value)) : (bool) $value;
                if ($q['kind'] === 'persona') {
                    $data['marks'][$q['id']]['venezuela'] = (bool) $value;
                } elseif ((int) $value > 0) {
                    $data['marks'][$q['id']]['minutes'] = max(5, min(240, (int) $value));
                }
            }
            $data['notice'] = null;
            $this->weigh($row, $data, $now);
        });
    }

    /** Lo que él cambia de una tarea: hoy, otro día o no va; si suma; si espera a Venezuela; su hora; cuánto toma. */
    public function task(string $id, array $patch, CarbonImmutable $now): array
    {
        return $this->change($now, function (CalendarInterview $row, array &$data) use ($id, $patch, $now) {
            $task = $this->find($this->tasks($data, $now), $id);
            $when = $patch['when'] ?? null;
            if ($when !== null && ($task['fixed'] || ($when === 'other' && !$task['once']))) {
                throw ValidationException::withMessages(['when' => $task['fixed'] ? 'Esta es fija de hoy.' : 'Esta se repite: solo puede ir hoy o no ir.']);
            }
            if (array_key_exists('start', $patch) && $patch['start'] !== null) {
                $start = (int) $patch['start'];
                if ($start % DayHours::STEP !== 0 || $start < max(DayHours::START, $task['earliest'] ?? 0) || $start + $task['minutes'] > DayHours::END) {
                    throw ValidationException::withMessages(['start' => 'A esa hora no cabe antes de las 19:00, o todavía no está lista.']);
                }
            }
            $mark = array_intersect_key($patch, array_flip(['when', 'adds', 'venezuela', 'start', 'minutes'])) + ($data['marks'][$id] ?? []);
            if (isset($patch['venezuela']) || $when !== null || isset($patch['minutes'])) {
                // Con otro dato, la hora se busca de nuevo
                $mark['start'] = $patch['start'] ?? null;
            }
            $data['marks'][$id] = array_filter($mark, fn ($v) => $v !== null);
        });
    }

    /** Ir a un paso ya contestado, o al siguiente si no falta nada. */
    public function step(string $step, CarbonImmutable $now): array
    {
        return $this->change($now, function (CalendarInterview $row, array &$data) use ($step) {
            $ready = match ($step) {
                'metas', 'todo' => true,
                'top' => isset($data['new']),
                'falta' => ($data['questions'] ?? []) !== [],
                default => isset($data['weighed']),
            };
            if (!$ready) {
                throw ValidationException::withMessages(['step' => 'Primero contesta el paso anterior.']);
            }
            $row->step = $step;
        });
    }

    /**
     * Las tareas de la entrevista: las nuevas y lo que ya está hoy en su día, con lo que opinó la IA y lo que él cambió.
     *
     * @return list<array>
     */
    public function tasks(array $data, CarbonImmutable $now): array
    {
        $new = array_map(fn (array $n) => $n + ['key' => null, 'due' => null, 'start' => null, 'earliest' => null, 'stage' => 'normal', 'late' => false, 'pay' => false,
            'note' => true, 'waiting' => false, 'once' => true, 'new' => true], $data['new'] ?? []);
        $mentioned = $data['mentioned'] ?? [];

        return array_map(function (array $t) use ($data, $mentioned) {
            $mark = $data['marks'][$t['id']] ?? [];
            $said = $data['judged'][$t['id']] ?? [];
            $fixed = !$t['note'] || $t['pay'];
            $adds = $mark['adds'] ?? null;
            $group = $adds === true ? 'suma' : ($said['group'] ?? 'debe');
            if (($adds === false && $group === 'suma') || ($fixed && $group === 'no')) {
                $group = 'debe';
            }
            $goal = $group === 'suma' ? ($said['goal'] ?? null) : null;
            $task = [
                'id' => $t['id'], 'key' => $t['key'], 'due' => $t['due'], 'title' => $t['title'], 'minutes' => (int) ($mark['minutes'] ?? $t['minutes']),
                'new' => $t['new'] ?? false, 'mine' => !$fixed, 'fixed' => $fixed, 'said' => ($t['new'] ?? false) || in_array($t['id'], $mentioned, true),
                'once' => $t['once'], 'late' => $t['late'], 'pay' => $t['pay'], 'waiting' => $t['waiting'], 'stage' => $t['stage'],
                'start' => isset($mark['start']) ? (int) $mark['start'] : (isset($mark['venezuela']) || isset($mark['minutes']) ? null : $t['start']), 'own_start' => $t['start'], 'earliest' => $t['earliest'],
                'venezuela' => (bool) ($mark['venezuela'] ?? $t['venezuela']), 'was_venezuela' => ($t['new'] ?? false) ? false : $t['venezuela'],
                'group' => $group, 'goal' => $goal, 'top' => $t['id'] === ($data['top'] ?? null),
                'why' => ($said['group'] ?? null) === $group && ($said['why'] ?? null) !== null ? $said['why'] : InterviewRules::why($group, $goal),
            ];
            $task['when'] = $fixed ? 'today' : ($mark['when'] ?? InterviewRules::when($task));

            return $task;
        }, [...$new, ...$this->open($now)]);
    }

    /** Las horas de lo que va hoy: id => minutos desde la medianoche (null: no cabe). */
    public function hours(array $tasks, CarbonImmutable $now): array
    {
        return InterviewRules::hours(array_values(array_filter($tasks, fn ($t) => $t['when'] === 'today')), $this->from($now), $this->opens($now), $this->busy->on($now->toDateString()));
    }

    /** Uno solo a la vez: dos equipos, o dos toques seguidos, no se pisan. */
    public function alone(callable $run): mixed
    {
        $lock = Cache::lock('calendar.interview', 150);
        for ($n = 0; !$lock->get(); $n++) {
            if ($n >= 20) {
                throw ValidationException::withMessages(['busy' => 'Tu entrevista se está preparando en otra ventana. Espera unos segundos y vuelve a intentar.']);
            }
            usleep(150_000);
        }
        try {
            return $run();
        } finally {
            $lock->release();
        }
    }

    public function full(?CalendarInterview $row, CarbonImmutable $now): array
    {
        $data = $row->data ?? [];
        $goals = $this->goals->show($now);
        $tasks = $this->tasks($data, $now);
        $hours = $this->hours($tasks, $now);
        $next = Advisor::nextWorkday($now);
        $opens = $this->opens($now);
        $from = $this->from($now);

        return [
            'status' => $row->status ?? 'new',
            'step' => $row->step ?? 'todo',
            'ai' => $this->settings->interviewAi() && InterviewWriter::ready(),
            // Si aquí se puede contestar hablando
            'voice' => InterviewVoice::ready(),
            // Si la IA dijo qué suma, o lo marca él
            'judged' => ($data['judged'] ?? []) !== [],
            'notice' => $data['notice'] ?? null,
            'goals' => $goals,
            'said' => $data['said'] ?? '',
            'questions' => array_map(fn (array $q) => $q + ['answer' => null, 'title' => collect($tasks)->firstWhere('id', $q['id'])['title'] ?? '',
                'minutes' => collect($data['new'] ?? [])->firstWhere('id', $q['id'])['minutes'] ?? null], $data['questions'] ?? []),
            'tasks' => array_map(fn (array $t) => array_intersect_key($t, array_flip(['id', 'title', 'minutes', 'mine', 'said', 'fixed', 'once', 'late', 'earliest', 'venezuela', 'group', 'goal', 'why', 'when', 'top']))
                // held: a esa hora la puso él, y no se mueve
                + ['start' => $hours[$t['id']] ?? null, 'held' => $t['start'] !== null && ($hours[$t['id']] ?? null) === $t['start']], $tasks),
            'from' => $from,
            'opens' => $opens,
            'next' => $next->isSameDay($now->addDay()) ? 'mañana' : 'el ' . Schedule::WEEKDAYS[$next->dayOfWeekIso],
        ];
    }

    /** La de hoy, si se está contestando. */
    private function opened(CarbonImmutable $now): CalendarInterview
    {
        $row = CalendarInterview::ofDay($now->toDateString());
        if ($row === null || $row->status !== 'open') {
            throw ValidationException::withMessages(['status' => $row?->status === 'done' ? 'Ya lo pusiste en tu día. Actualiza la página.' : 'Toca «Empezar» para hacer tu entrevista de hoy.']);
        }

        return $row;
    }

    /** Cambia la entrevista de hoy y devuelve cómo quedó. */
    private function change(CarbonImmutable $now, callable $edit): array
    {
        return $this->alone(function () use ($now, $edit) {
            $row = $this->opened($now);
            $data = $row->data ?? [];
            $edit($row, $data);
            $row->data = $data;
            $row->save();

            return $this->full($row, $now);
        });
    }

    /** Separa lo que escribió. Una tarea que ya estaba en su día no se repite; una que ya había separado antes conserva lo que él le cambió. */
    private function separate(CalendarInterview $row, array $data, string $said, array $open): array
    {
        $codes = [];
        foreach (array_slice($open, 0, 40) as $n => $i) {
            $codes['E' . ($n + 1)] = $i;
        }
        $answer = $said === '' ? null : $this->ask($row, $data, 'La IA no contestó: separé lo que escribiste por comas y renglones. Revisa que esté bien.',
            fn () => $this->writer->split($said, array_map(fn ($i) => $i['title'], $codes)));
        $tasks = $answer['tasks'] ?? InterviewRules::split($said);
        if ($tasks === [] && $said !== '') {
            throw ValidationException::withMessages(['said' => 'Ahí no encontré ninguna tarea. Escribe qué quieres hacer, por ejemplo: «llamar al proveedor».']);
        }
        if (count($tasks) > InterviewRules::MAX_TASKS) {
            $data['notice'] = 'Son muchas cosas para un día: tomé las primeras ' . InterviewRules::MAX_TASKS . '. Las demás anótalas aparte, con «Anotar».';
            $tasks = array_slice($tasks, 0, InterviewRules::MAX_TASKS);
        }
        $before = collect($data['new'] ?? [])->keyBy(fn ($n) => InterviewRules::same($n['title']));
        $same = collect($open)->keyBy(fn ($i) => InterviewRules::same($i['title']));
        [$new, $mentioned, $seq] = [[], [], (int) ($data['seq'] ?? 0)];
        foreach ($tasks as $t) {
            $there = $codes[$t['repeats'] ?? ''] ?? $same[InterviewRules::same($t['title'])] ?? null;
            if ($there !== null) {
                $mentioned[] = $there['id'];
                continue;
            }
            $id = $before[InterviewRules::same($t['title'])]['id'] ?? 'n' . ++$seq;
            $new[] = ['id' => $id] + array_diff_key($t, ['repeats' => 0]);
        }
        $ids = array_flip([...array_column($new, 'id'), ...array_column($open, 'id')]);
        $data = ['said' => $said, 'new' => $new, 'mentioned' => array_values(array_unique($mentioned)), 'seq' => $seq,
            // si falló, al volver a tocar «Seguir» se le pregunta otra vez
            'again' => $answer === null && $said !== '' && $this->settings->interviewAi()] + $data;
        $data['marks'] = array_intersect_key($data['marks'] ?? [], $ids);
        if (!isset($ids[$data['top'] ?? ''])) {
            unset($data['top']);
        }
        unset($data['questions'], $data['weighed']);

        return $data;
    }

    /** Paso 4: qué suma a sus metas. Si nada cambió desde la última vez, no se vuelve a preguntar. */
    private function weigh(CalendarInterview $row, array &$data, CarbonImmutable $now): void
    {
        $row->step = 'suma';
        $data['weighed'] = true;
        $goals = $this->goals->show($now);
        $names = [...$goals['own'], ...array_column($goals['month'], 'name')];
        if (!$this->settings->interviewAi()) {
            $data['judged'] = [];

            return;
        }
        if ($names === []) {
            $data['judged'] = [];
            $data['notice'] = 'Todavía no has puesto tus metas. Ponlas y te digo qué suma, o márcalo tú.';

            return;
        }
        // Primero lo suyo: es lo que puede cambiar de día
        $tasks = collect($this->tasks(['judged' => []] + $data, $now))->sortByDesc('mine')->take(self::MAX_JUDGED)->values()->all();
        $asked = sha1(json_encode([$names, array_map(fn ($t) => [$t['id'], $t['title'], $t['minutes']], $tasks)]));
        if (($data['asked'] ?? null) === $asked && ($data['judged'] ?? []) !== []) {
            return;
        }
        $labels = [...$goals['own'], ...array_map(fn ($m) => $m['name'] . ($m['pace'] === null ? '' : " ({$m['pace']})"), $goals['month'])];
        $stage = ['urgent' => 'urgente', 'later' => 'a su hora'];
        $said = $this->ask($row, $data, 'La IA no contestó. Marca tú lo que suma a tus metas.', fn () => $this->writer->judge($labels, array_map(fn ($t) => [
            'title' => $t['title'], 'minutes' => $t['minutes'], 'priority' => $stage[$t['stage']] ?? $t['stage'], 'late' => $t['late'], 'waiting' => $t['waiting'] || $t['pay'],
        ], $tasks)));
        $data['judged'] = [];
        foreach ($said['verdicts'] ?? [] as $n => $v) {
            $goal = array_search($v['goal'], $labels, true);
            $data['judged'][$tasks[$n]['id']] = ['goal' => $goal === false ? null : $names[$goal]] + $v;
        }
        $data['asked'] = $said === null ? null : $asked;
    }

    /** Una consulta a la IA, contada. Null: apagada, sin consultas o falló (y queda dicho en $data['notice']). */
    private function ask(CalendarInterview $row, array &$data, string $failed, callable $run): ?array
    {
        if (!$this->settings->interviewAi() || !InterviewWriter::ready()) {
            return null;
        }
        if ($row->asks >= self::MAX_ASKS) {
            $data['notice'] = 'Hoy ya se usaron todas las consultas de la IA. Puedes seguir sin ella.';

            return null;
        }
        $row->asks++;
        $row->exists && CalendarInterview::whereKey($row->id)->update(['asks' => $row->asks]); // cuenta aunque después falle
        try {
            $said = $run();
        } catch (\Throwable $e) {
            report($e);
            $data['notice'] = $failed;

            return null;
        }
        if ($said['usage'] !== null) {
            [$model, $in, $out] = $said['usage'];
            $usage = $row->usage ?? [];
            $usage[$model] = [($usage[$model][0] ?? 0) + $in, ($usage[$model][1] ?? 0) + $out];
            $row->usage = $usage;
        }

        return $said;
    }

    /**
     * Lo que falta hoy en su día. Una nota suya que se repite y tiene varios días atrasados sale una sola vez, la más nueva: es una
     * sola cosa por decidir. Los pagos salen todos, porque cada uno es una deuda distinta. @return list<array>
     */
    private function open(CarbonImmutable $now): array
    {
        $open = DayItems::open($this->calendar->today($now));
        $last = [];
        foreach ($open as $t) {
            $last[$t['key']] = max($last[$t['key']] ?? '', $t['due']);
        }

        return array_values(array_filter($open, fn ($t) => $t['pay'] || !$t['note'] || $t['due'] === $last[$t['key']]));
    }

    private function find(array $tasks, string $id): array
    {
        return collect($tasks)->firstWhere('id', $id) ?? throw ValidationException::withMessages(['id' => 'Esa tarea ya no está en tu día. Actualiza la página.']);
    }

    /** Desde qué hora se acomoda: la que él eligió para empezar, o ahora si ya pasó. */
    private function from(CarbonImmutable $now): int
    {
        return max($this->settings->dayStart(), DayHours::up($this->calendar->minuteOfDay($now)));
    }

    /** Las 8:00 de Venezuela en la hora del dueño (12:00 en Portugal en invierno, 13:00 en verano). */
    private function opens(CarbonImmutable $now): int
    {
        return DayHours::inZone($now->toDateString(), InterviewRules::OPENS, $this->settings->timezone());
    }
}

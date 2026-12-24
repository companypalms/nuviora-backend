<?php

namespace App\Services\Calendar\Interview;

use App\Models\CalendarInterview;
use App\Models\CalendarMark;
use App\Models\CalendarNote;
use App\Models\User;
use App\Services\Calendar\Advisor;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\DayBoard;
use App\Services\Calendar\HourBook;
use App\Services\Calendar\Rules\DayHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Ponerlo en mi día» y su «Deshacer»: lo único de la entrevista que toca el calendario. Anota lo nuevo, pasa a otro día o descarta
 * lo que él dijo, pone las horas y deja primero lo más importante. Todo o nada.
 */
class InterviewKeeper
{
    public function __construct(private Interviewer $interview, private Calendar $calendar, private DayBoard $board, private HourBook $book)
    {
    }

    /** @return array{message: string, undo: string} */
    public function save(User $by, CarbonImmutable $now): array
    {
        return $this->interview->alone(function () use ($by, $now) {
            $row = CalendarInterview::ofDay($now->toDateString());
            if ($row === null || $row->status !== 'open' || !isset($row->data['weighed'])) {
                throw ValidationException::withMessages(['status' => $row?->status === 'done' ? 'Ya lo pusiste en tu día desde otra ventana. Actualiza la página.' : 'Primero termina tu entrevista.']);
            }
            Calendar::forgetToday(); // lo que se acaba de tildar en otro lado ya no se acomoda
            $tasks = $this->interview->tasks($row->data, $now);
            $hours = $this->interview->hours($tasks, $now);
            $undo = $this->board->remember(array_filter(array_column($tasks, 'key')), $by);
            try {
                $done = DB::transaction(fn () => $this->put($tasks, $hours, $by, $now));
                $row->fill(['status' => 'done', 'finished_at' => $now, 'data' => ['saved' => $done['saved'],
                    'undo' => ['key' => $undo, 'until' => $now->addMinutes(DayBoard::UNDO_MINUTES)->getTimestamp(), 'notes' => $done['notes'], 'dropped' => $done['dropped'], 'step' => 'dia']] + $row->data])->save();
            } finally {
                Calendar::forgetToday();
            }

            return ['message' => 'Listo. Este es tu día.', 'undo' => $undo];
        });
    }

    /** Todo vuelve a como estaba y la entrevista queda abierta en el último paso. Una nota nueva que ya hizo no se borra. */
    public function undo(string $key, User $by, CarbonImmutable $now): void
    {
        $this->interview->alone(function () use ($key, $by, $now) {
            $row = CalendarInterview::ofDay($now->toDateString());
            $was = $row?->data['undo'] ?? null;
            if ($row?->status !== 'done' || ($was['key'] ?? null) !== $key || $was['until'] < $now->getTimestamp()) {
                throw ValidationException::withMessages(['undo' => 'Ya pasó el tiempo para deshacerlo. Puedes mover cada tarea en tu día.']);
            }
            DB::transaction(function () use ($row, $was, $key, $by) {
                $this->board->undo($key, $by);
                foreach ($was['dropped'] as [$item, $due]) {
                    $this->calendar->unmark($item, $due);
                }
                $finished = CalendarMark::whereIn('item_key', array_map(fn ($id) => "note:{$id}", $was['notes']))->pluck('item_key')->all();
                foreach (CalendarNote::active()->whereKey($was['notes'])->get() as $note) {
                    if (!in_array($note->itemKey(), $finished, true)) {
                        $this->calendar->archiveNote($note, $by);
                    }
                }
                $row->fill(['status' => 'open', 'step' => 'dia', 'finished_at' => null, 'data' => array_diff_key($row->data, ['saved' => 0, 'undo' => 0])])->save();
            });
            Calendar::forgetToday();
        });
    }

    /** @return array{saved: array, notes: list<int>, dropped: list<array{0: string, 1: string}>} */
    private function put(array $tasks, array $hours, User $by, CarbonImmutable $now): array
    {
        $today = $now->toDateString();
        $next = Advisor::nextWorkday($now)->toDateString();
        [$notes, $dropped, $changes, $saved, $first, $top] = [[], [], [], [], [], null];
        foreach ($tasks as $t) {
            $id = $t['id'];
            if ($t['new']) {
                if ($t['when'] === 'drop') {
                    continue;
                }
                $start = $t['when'] === 'today' ? $hours[$id] ?? null : null;
                $note = $this->calendar->createNote(['title' => $t['title'], 'date' => $t['when'] === 'today' ? $today : $next, 'time' => $start === null ? null : DayHours::hm($start),
                    'kind' => 'task', 'repeat' => 'none', 'minutes' => $t['minutes'], 'priority' => InterviewRules::priority($t)], $by);
                $notes[] = $note->id;
                $t['key'] = $note->itemKey();
                $id = "{$t['key']}|{$today}";
            } elseif ($t['when'] === 'other') {
                $this->board->moveDay($t['key'], $t['due'], $next, $by, $now);
            } elseif ($t['when'] === 'drop') {
                $this->calendar->mark($t['key'], $t['due'], 'dismissed', null, $by);
                $dropped[] = [$t['key'], $t['due']];
            } elseif (($hours[$id] ?? null) !== $t['own_start']) {
                $changes[$id] = $hours[$id] ?? null;
            }
            if ($t['venezuela'] !== $t['was_venezuela']) {
                $this->book->waits($t['key'], $t['venezuela'], $by->id);
            }
            if ($t['when'] !== 'today') {
                continue;
            }
            $saved[] = ['id' => $id, 'title' => $t['title'], 'group' => $t['group'], 'goal' => $t['goal']];
            if ($t['top']) {
                $top = $t;
                $first = [$id, ...$first];
            } elseif ($t['new'] ? InterviewRules::priority($t) === 'alta' : $t['stage'] === 'alta') {
                $first[] = $id;
            }
        }
        $this->board->writeDay($changes, $today, $by);
        // Lo más importante, primero en Alta, solo por hoy. Si ya es urgente, se queda ahí
        if ($top !== null && $top['stage'] !== 'urgent') {
            [$key, $due] = explode('|', $first[0]);
            $this->calendar->move($key, $due, 'alta', 'today', $first, $now->startOfDay(), $by, $now);
        }

        return ['saved' => ['tasks' => $saved, 'top' => $top === null ? null : $first[0]], 'notes' => $notes, 'dropped' => $dropped];
    }
}

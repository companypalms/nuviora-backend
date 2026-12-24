<?php

namespace App\Services\Calendar\Automation;

use App\Models\CalendarAutomation;
use App\Models\CalendarNote;
use App\Models\CalendarTaskDay;
use App\Models\User;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\Rules\Automation;
use App\Services\Calendar\Rules\DayGroups;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * «Qué automatizar», debajo de las horas de «Tu día»: qué tareas le quitan más tiempo al dueño, cómo dejaría de hacerlas (la IA,
 * un sistema o una persona) y cuántas horas al mes dependen de él. Solo propone: contestar «Me interesa» no enciende nada.
 *
 * Las veces salen de TaskLog (los últimos 30 días); los minutos, del reloj si ya usó 3 veces, y si no, de los que tiene puestos
 * (y se dice). Con menos de 14 días contados no se dan horas.
 */
class AutomationBoard
{
    public const IDEA_MAX = 100;

    public const IDEAS_PER_DAY = 10;

    /** Cuántas notas lee la IA cada lunes, como mucho. */
    public const NOTES_PER_WEEK = 5;

    public function __construct(private Calendar $calendar, private AutomationWriter $writer)
    {
    }

    public function show(CarbonImmutable $now): array
    {
        $saved = CalendarAutomation::whereNull('archived_at')->orderBy('id')->get()->keyBy('key');
        $answers = $saved->map(fn (CalendarAutomation $a) => Automation::answerNow($a->answer, $a->answered_at, $now));
        $ideas = $saved->filter(fn ($a, string $key) => str_starts_with($key, 'idea:'));
        $count = $this->count($now);

        $recs = [];
        if ($count['ready']) {
            foreach (Automation::CATALOG as $key => $c) {
                $sum = $count['groups']["cat:{$key}"] ?? null;
                if ($sum !== null) {
                    $recs[] = self::rec("cat:{$key}", $c['title'], $c, $sum, $c['left'], 'system');
                }
            }
            foreach ($count['notes'] as $key => $sum) {
                $row = $saved->get($key);
                if ($row?->advice && $row->title === $sum['title'] && $sum['total'] >= Automation::MIN_NOTE_MINUTES) {
                    $recs[] = self::rec($key, $sum['title'], $row->advice, $sum, null, 'note');
                }
            }
        }
        $free = array_sum(array_map(fn ($r) => ($answers[$r['id']] ?? null) === 'mine' ? 0 : (int) $r['back'], $recs));
        $weight = fn (array $r) => $r['back'] ?? $r['total'];
        usort($recs, fn ($a, $b) => $weight($b) <=> $weight($a));

        $chosen = array_values(array_filter($recs, fn ($r) => ($answers[$r['id']] ?? null) === 'yes'));
        $open = array_values(array_filter($recs, fn ($r) => ($answers[$r['id']] ?? null) === null));
        $more = max(0, count($open) - Automation::MAX_SHOWN);
        $open = array_slice($open, 0, Automation::MAX_SHOWN);
        $waiting = [];
        foreach ($ideas as $key => $idea) {
            if (!$idea->advice) {
                $waiting[] = ['id' => $key, 'title' => $idea->title];
                continue;
            }
            $rec = self::rec($key, (string) $idea->title, $idea->advice, null, null, 'idea');
            match ($answers[$key]) {
                'yes' => $chosen[] = $rec,
                null => $open[] = $rec,
                default => null,
            };
        }

        return [
            'ready' => $count['ready'],
            'days' => $count['days'],
            'needed_days' => Automation::NEEDED_DAYS,
            'recs' => $open,
            'more' => $more,
            'chosen' => array_map(fn ($r) => ['id' => $r['id'], 'title' => $r['title'], 'best' => $r['best']], $chosen),
            'waiting' => $waiting,
            'time' => $count['ready'] ? [
                'total' => $count['total'],
                'free' => $free,
                'previous' => $count['previous'],
                'estimated' => $count['estimated'],
            ] : null,
            'mine' => $count['ready'] ? $this->mine($count, $recs, $answers) : [],
            'idea_max' => self::IDEA_MAX,
        ];
    }

    /** Lo que contestó de una recomendación; null la devuelve a la lista. */
    public function answer(string $id, ?string $answer, User $by, CarbonImmutable $now): string
    {
        $row = CalendarAutomation::where('key', $id)->whereNull('archived_at')->first();
        $known = match (true) {
            str_starts_with($id, 'cat:') => isset(Automation::CATALOG[substr($id, 4)]),
            default => $row !== null, // una nota o una idea se contesta cuando la IA ya la leyó
        };
        if (!$known) {
            throw ValidationException::withMessages(['id' => 'Eso ya no está en la lista. Actualiza la página.']);
        }
        $row ??= new CalendarAutomation(['key' => $id]);
        $row->fill(['answer' => $answer, 'answered_at' => $answer === null ? null : $now, 'user_id' => $by->id])->save();

        return match ($answer) {
            'yes' => 'Anotado. Díselo a Claude y te prepara el plan antes de tocar nada.',
            'later' => 'No te la muestro por un mes.',
            'mine' => 'Queda como tuya. No te la vuelvo a proponer.',
            default => 'Volvió a la lista.',
        };
    }

    /** «¿Algo que quieras dejar de hacer?» */
    public function addIdea(string $text, User $by, CarbonImmutable $now): CalendarAutomation
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            throw ValidationException::withMessages(['text' => 'Escribe qué quieres dejar de hacer.']);
        }
        if (mb_strlen($text) > self::IDEA_MAX) {
            throw ValidationException::withMessages(['text' => 'Escríbelo en ' . self::IDEA_MAX . ' letras o menos.']);
        }
        if (CalendarAutomation::where('key', 'like', 'idea:%')->where('created_at', '>=', $now->startOfDay())->count() >= self::IDEAS_PER_DAY) {
            throw ValidationException::withMessages(['text' => 'Ya anotaste ' . self::IDEAS_PER_DAY . ' hoy. Sigue mañana.']);
        }

        return CalendarAutomation::create(['key' => 'idea:' . Str::ulid(), 'title' => $text, 'user_id' => $by->id]);
    }

    public function removeIdea(string $id, CarbonImmutable $now): void
    {
        $this->idea($id)->update(['archived_at' => $now]);
    }

    /** La IA le busca la manera a lo que anotó. Devuelve si pudo; si no, queda anotado y se intenta otra vez el lunes. */
    public function adviseIdea(string $id): bool
    {
        $row = $this->idea($id);

        return $row->advice !== null || $this->advise($row, null, null);
    }

    /** El repaso de los lunes: lo que él pidió y quedó sin respuesta, y sus notas que se repiten y le quitan tiempo. */
    public function weekly(CarbonImmutable $now): array
    {
        $done = $failed = 0;
        $tally = function (bool $ok) use (&$done, &$failed) { $ok ? $done++ : $failed++; };
        CalendarAutomation::where('key', 'like', 'idea:%')->whereNull('archived_at')->whereNull('advice')->orderBy('id')->limit(self::IDEAS_PER_DAY)->get()
            ->each(fn (CalendarAutomation $a) => $tally($this->advise($a, null, null)));

        $count = $this->count($now);
        $notes = $count['ready'] ? array_filter($count['notes'], fn ($n) => $n['total'] >= Automation::MIN_NOTE_MINUTES) : [];
        uasort($notes, fn ($a, $b) => $b['total'] <=> $a['total']);
        $left = self::NOTES_PER_WEEK;
        foreach ($notes as $key => $n) {
            $row = CalendarAutomation::firstOrNew(['key' => $key]);
            if ($left === 0 || in_array($row->answer, ['yes', 'mine'], true) || ($row->advice && $row->title === $n['title'])) {
                continue;
            }
            $row->title = $n['title'];
            $tally($this->advise($row, $n['times'], $n['minutes']));
            $left--;
        }

        return ['done' => $done, 'failed' => $failed];
    }

    private function advise(CalendarAutomation $row, ?int $times, ?int $minutes): bool
    {
        try {
            $row->advice = $this->writer->advise((string) $row->title, $times, $minutes);
            $row->save();

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function idea(string $id): CalendarAutomation
    {
        return CalendarAutomation::where('key', $id)->where('key', 'like', 'idea:%')->whereNull('archived_at')->first()
            ?? throw ValidationException::withMessages(['id' => 'Eso ya no está en la lista. Actualiza la página.']);
    }

    /**
     * Cuánto le quitan sus tareas en los últimos 30 días (y en los 30 de antes, si ya se contaban enteros).
     *
     * @return array{ready: bool, days: int, groups: array<string, array>, notes: array<string, array>, total: int, previous: ?int, estimated: bool}
     */
    private function count(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $since = CalendarTaskDay::min('date');
        $days = $since === null ? 0 : (int) CarbonImmutable::parse($since)->startOfDay()->diffInDays($today) + 1;
        $out = ['ready' => $days >= Automation::NEEDED_DAYS, 'days' => $days, 'groups' => [], 'notes' => [], 'total' => 0, 'previous' => null, 'estimated' => false];
        if (!$out['ready']) {
            return $out;
        }
        $times = fn (CarbonImmutable $from, CarbonImmutable $to): Collection => CalendarTaskDay::whereNotNull('closed_at')
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('item_key, count(*) as n')->groupBy('item_key')->pluck('n', 'item_key');
        $current = $times($today->subDays(Automation::MONTH - 1), $today);
        $before = $days >= 2 * Automation::MONTH ? $times($today->subDays(2 * Automation::MONTH - 1), $today->subDays(Automation::MONTH)) : null;
        $keys = $current->keys()->merge($before?->keys() ?? [])->unique()->values()->all();
        [$minutes, $clocked] = $this->minutes($keys);
        $titles = CalendarNote::active()->whereIn('id', array_map(fn ($k) => (int) substr($k, 5), array_filter($keys, fn ($k) => str_starts_with($k, 'note:'))))->pluck('title', 'id');

        foreach ($current as $key => $n) {
            $n = Automation::perMonth((int) $n, $days);
            [$kind, $group] = Automation::groupOf($key);
            $title = $kind === 'note' ? $titles->get((int) substr($key, 5)) : null;
            $list = $title !== null ? 'notes' : 'groups';
            $id = $title !== null ? $key : ($kind === 'note' ? 'others:' : "{$kind}:{$group}");
            $sum = $out[$list][$id] ?? ['title' => $title, 'times' => 0, 'total' => 0, 'clock' => true];
            $total = $n * $minutes[$key];
            $out[$list][$id] = ['title' => $title, 'times' => $sum['times'] + $n, 'total' => $sum['total'] + $total, 'clock' => $sum['clock'] && isset($clocked[$key])];
            $out['total'] += $total;
            $out['estimated'] = $out['estimated'] || !isset($clocked[$key]);
        }
        foreach (['groups', 'notes'] as $list) {
            $out[$list] = array_map(fn ($s) => $s + ['minutes' => $s['times'] > 0 ? (int) round($s['total'] / $s['times']) : 0], array_filter($out[$list], fn ($s) => $s['total'] > 0));
        }
        $out['previous'] = $before === null ? null : (int) $before->map(fn ($n, $key) => (int) $n * $minutes[$key])->sum();

        return $out;
    }

    /**
     * Los minutos de cada tarea: lo que suele tardar con el reloj o los que tiene puestos. El reloj de una revisión ya incluye
     * lo que va adentro, así que esas partes no se suman otra vez.
     *
     * @return array{0: array<string, int>, 1: array<string, true>}
     */
    private function minutes(array $keys): array
    {
        $parents = array_map(fn ($p) => "rule:{$p}", array_diff(array_unique(array_values(DayGroups::PARENTS)), ['decisions']));
        $usual = $this->calendar->usual(array_values(array_unique(array_merge($keys, $parents))));
        $minutes = $this->calendar->minutesFor($keys);
        $clocked = [];
        foreach ($keys as $key) {
            $parent = DayGroups::PARENTS[str_starts_with($key, 'rule:') ? substr($key, 5) : ''] ?? null;
            if (isset($usual[$key])) {
                [$minutes[$key], $clocked[$key]] = [$usual[$key], true];
            } elseif ($parent !== null && $parent !== 'decisions' && isset($usual["rule:{$parent}"])) {
                [$minutes[$key], $clocked[$key]] = [0, true];
            }
        }

        return [$minutes, $clocked];
    }

    /** Lo que sigue siendo suyo: lo que decide el negocio, lo que él dijo «Esta la hago yo» y lo suelto. */
    private function mine(array $count, array $recs, Collection $answers): array
    {
        $out = [];
        foreach (Automation::MINE as $key => $m) {
            if ($sum = $count['groups']["mine:{$key}"] ?? null) {
                $out[] = ['id' => null, 'title' => $m['title'], 'total' => $sum['total']];
            }
        }
        $proposed = [];
        foreach ($recs as $r) {
            $proposed[$r['id']] = true;
            if (($answers[$r['id']] ?? null) === 'mine') {
                $out[] = ['id' => $r['id'], 'title' => $r['title'], 'total' => $r['total']];
            }
        }
        // Las notas que todavía no se le proponen y los avisos sueltos
        $others = ($count['groups']['others:']['total'] ?? 0) + array_sum(array_column(array_diff_key($count['notes'], $proposed), 'total'));
        if ($others > 0) {
            $out[] = ['id' => null, 'title' => Automation::OTHERS, 'total' => $others];
        }

        return $out;
    }

    private static function rec(string $id, string $title, array $a, ?array $sum, ?int $left, string $source): array
    {
        return [
            'id' => $id, 'title' => $title, 'source' => $source, 'best' => $a['best'] ?? null,
            'times' => $sum['times'] ?? null, 'minutes' => $sum['minutes'] ?? null, 'clock' => $sum['clock'] ?? false, 'total' => $sum['total'] ?? null,
            'back' => $sum === null ? null : ($left === null ? null : max(0, $sum['total'] - $sum['times'] * $left)),
        ] + array_intersect_key($a, array_flip(['why', 'ia', 'sistema', 'persona', 'first', 'care', 'you']));
    }
}

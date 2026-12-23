<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchDelivery;
use App\Models\CreativeBatchPiece;
use App\Models\CreativeOwnerReview;
use App\Models\CreativePieceFailure;
use App\Models\CreativePointLesson;
use App\Models\Setting;
use App\Services\Metrics\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * ¿Está funcionando? (paso 22 de PLAN-CALIDAD-DE-CREATIVOS): las piezas limpias de cada editor, lo que se le pasó al líder, quién repite
 * la misma falla y cómo vamos comparado con antes. Solo lee: no guarda nada.
 *  - Limpia: se aprobó en su primera entrega, sin ninguna falla (PieceFailures::outcomes).
 *  - «Dijo que cumplía y no era verdad»: se la devolvieron por un punto que había marcado como cumplido.
 * Lo que ven los editores va sin dinero.
 */
final class PieceResults
{
    /** Las metas a las 4 semanas (parte C10 del plan). */
    public const GOALS = ['sample' => ['label' => 'Muestras del día que estaban bien', 'goal' => 90, 'better' => 'higher'],
        'first' => ['label' => 'Aprobados en su primera entrega', 'goal' => 80, 'better' => 'higher'],
        'bank' => ['label' => 'De la banca, los que devolviste', 'goal' => 10, 'better' => 'lower']];

    /**
     * @param list<int> $ids
     * @return array<int, array{clean: int, judged: int, said_ok: int}>
     */
    public static function quality(Period $period, array $ids): array
    {
        if (!PieceFailures::ready() || !PieceChecks::ready()) {
            return [];
        }
        $out = [];
        $said = CreativePieceFailure::whereIn('editor_id', $ids)->where('said', 'ok')->whereBetween('created_at', [$period->start, $period->end])->get(['editor_id', 'creative_batch_piece_id', 'point'])
            ->groupBy('editor_id')->map(fn ($g) => $g->unique(fn ($f) => "{$f->creative_batch_piece_id}|{$f->point}")->count());
        foreach ($ids as $id) {
            $in = array_filter(PieceFailures::outcomes($id), fn (array $o) => $o['at'] !== '' && Carbon::parse($o['at'])->between($period->start, $period->end));
            $out[$id] = ['clean' => count(array_filter($in, fn (array $o) => $o['state'] === 'clean')), 'judged' => count(array_filter($in, fn (array $o) => $o['state'] !== 'known')), 'said_ok' => (int) ($said[$id] ?? 0)];
        }

        return $out;
    }

    /** Lo suyo, para «Mis resultados»: cuántas limpias seguidas lleva y qué le conviene cuidar. */
    public static function mine(int $editorId): ?array
    {
        if (!PieceFailures::ready() || !PieceChecks::ready()) {
            return null;
        }
        $all = PieceFailures::outcomes($editorId);
        $care = PieceLessons::care($editorId, $all);

        return ['streak' => PieceFailures::streak($all), 'judged' => count($all), 'care' => $care['video'], 'care_mine' => $care['mine']];
    }

    /** Lo que más le conviene cuidar, en palabras: para el líder y el dueño. Solo si ya hay de qué hablar. */
    public static function careNames(int $editorId): array
    {
        $care = PieceFailures::ready() && PieceChecks::ready() ? PieceLessons::care($editorId) : ['mine' => false];

        return $care['mine'] ? array_column($care['video'], 'name') : [];
    }

    /**
     * «Se te pasaron»: lo que aprobó el líder y devolvió el dueño, pieza por pieza.
     *
     * @return list<array{code: string, points: list<string>}>
     */
    public static function missed(Period $period): array
    {
        if (!PieceFailures::ready() || !Schema::hasColumn('creative_piece_failures', 'leader_missed')) {
            return [];
        }
        $rows = CreativePieceFailure::where('leader_missed', true)->whereBetween('created_at', [$period->start, $period->end])->orderByDesc('id')->get()->groupBy('creative_batch_piece_id');
        $pieces = CreativeBatchPiece::whereIn('id', $rows->keys())->get()->keyBy('id');

        return $rows->map(fn ($g, $id) => ['code' => $pieces->get($id)?->code() ?? 'Una pieza', 'points' => $g->sortBy('id')->map(fn (CreativePieceFailure $f) => PieceCatalog::NAMES[$f->point] ?? $f->text ?? $f->point)->unique()->values()->all()])->values()->all();
    }

    /**
     * Quién repitió la misma falla en los últimos 60 días, también si es el líder.
     *
     * @return list<array{name: string, leader: bool, point: string, times: int, alerts: int, talked: bool, at: string}>
     */
    public static function repeats(): array
    {
        if (!PieceLessons::ready()) {
            return [];
        }
        $people = collect(EditorWork::editors())->keyBy('id');

        return CreativePointLesson::whereIn('user_id', $people->keys())->where('asked_at', '>=', now()->subDays(60))->orderByDesc('id')->get()->groupBy(fn ($l) => "{$l->user_id}|{$l->point}")
            ->map(fn ($g) => ['name' => $people[$g[0]->user_id]['name'], 'leader' => (bool) $people[$g[0]->user_id]['leader'], 'point' => PieceCatalog::NAMES[$g[0]->point] ?? $g[0]->point,
                'times' => (int) $g[0]->times, 'alerts' => $g->count(), 'talked' => $g[0]->talked_at !== null, 'at' => $g[0]->asked_at->toDateString()])->values()->all();
    }

    /** Desde cuándo se compara: el día en que la meta empezó a contar lo aprobado, que es cuando salió todo esto. */
    private static function since(): ?CarbonImmutable
    {
        $at = Setting::get(EditorGoals::SINCE);

        return $at ? CarbonImmutable::parse($at)->setTimezone(config('app.timezone'))->startOfDay() : null;
    }

    /** @return array<string, array{ok: int, total: int, pct: ?int}> de lo que pasó entre esas dos fechas */
    private static function window(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rate = fn (int $ok, int $total) => ['ok' => $ok, 'total' => $total, 'pct' => $total > 0 ? (int) round($ok / $total * 100) : null];
        // Lo que entrega el líder pasa solo: ahí nadie aprobó nada
        $first = CreativeBatchDelivery::where('version', 1)->whereIn('review', ['approved', 'returned'])->where('reviewed_at', '>=', $from)->where('reviewed_at', '<', $to)->get(['editor_id', 'reviewed_by', 'review'])
            ->reject(fn ($d) => $d->reviewed_by !== null && (int) $d->reviewed_by === (int) $d->editor_id);
        $reviews = Schema::hasTable('creative_owner_reviews') ? CreativeOwnerReview::where('created_at', '>=', $from)->where('created_at', '<', $to)->pluck('verdict') : collect();
        $samples = Schema::hasTable('creative_owner_reviews') && Schema::hasColumn('creative_batches', 'sample_on')
            ? CreativeBatch::where('sample_on', '>=', $from->toDateString())->where('sample_on', '<', $to->toDateString())->get(['id', 'sample_on']) : collect();
        $seen = $samples->isEmpty() ? collect() : CreativeOwnerReview::whereIn('creative_batch_id', $samples->pluck('id'))->orderBy('id')->get(['creative_batch_id', 'verdict', 'created_at'])->groupBy('creative_batch_id');
        $verdicts = $samples->map(fn (CreativeBatch $b) => $seen->get($b->id, collect())->first(fn ($r) => $r->created_at->gte($b->sample_on->startOfDay()))?->verdict)->filter();

        return ['sample' => $rate($verdicts->filter(fn ($v) => $v === 'approved')->count(), $verdicts->count()), 'first' => $rate($first->where('review', 'approved')->count(), $first->count()),
            'bank' => $rate($reviews->filter(fn ($v) => $v === 'returned')->count(), $reviews->count())];
    }

    /** Todo lo del dueño, para «Panel del dueño» › Equipo › Editores de video. */
    public static function owner(Period $period): array
    {
        $since = self::since();
        $today = CarbonImmutable::now(config('app.timezone'));
        $steps = $since === null ? [] : [['Antes', $since->subDays(28), $since], ['Primeras 2 semanas', $since, $since->addDays(14)], ['Semanas 3 y 4', $since->addDays(14), $since->addDays(28)]];
        // Pasado el mes, lo último
        if ($since !== null && $today->gte($since->addDays(28))) {
            $steps[] = ['Últimas 4 semanas', $today->startOfDay()->subDays(27), $today->startOfDay()->addDay()];
        }
        $stats = PieceWatch::ready() ? array_filter(PieceWatch::stats(), fn (array $a) => $a['show'] !== 'off') : [];
        $rate = function (array $rows) {
            [$hits, $n] = [array_sum(array_column($rows, 'hits')), array_sum(array_column($rows, 'hits')) + array_sum(array_column($rows, 'wrong'))];

            return ['ok' => $hits, 'total' => $n, 'pct' => $n > 0 ? (int) round($hits / $n * 100) : null];
        };

        return [
            'since' => $since?->toDateString(),
            'goals' => array_map(fn (string $k, array $g) => ['key' => $k] + $g, array_keys(self::GOALS), self::GOALS),
            'windows' => array_map(fn (array $w) => ['label' => $w[0], 'from' => $w[1]->toDateString(), 'to' => $w[2]->subDay()->toDateString(), 'started' => $w[1]->lte($today), 'done' => $w[2]->lte($today),
                'values' => $w[1]->lte($today) ? self::window($w[1], $w[2]) : null], $steps),
            'alerts' => ['all' => $rate($stats), 'ai' => $rate(array_filter($stats, fn (array $a) => $a['by'] === 'ai')), 'month' => PieceReviewer::month()],
            'repeats' => self::repeats(),
            'missed' => self::missed($period),
        ];
    }
}

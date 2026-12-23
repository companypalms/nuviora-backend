<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativePieceFailure;
use App\Models\CreativePointLesson;
use App\Models\User;
use App\Services\Meta\Decisions\DecisionSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Lo que aprende cada editor de sus propias piezas (dueño, 22/12/2026, pasos 13 y 14 de PLAN-CALIDAD-DE-CREATIVOS):
 *  - «Cuida esto»: los 2 puntos que más le conviene mirar, con un ejemplo bien y uno mal;
 *  - si el mismo punto se repite, ve los dos ejemplos antes de subir el primer archivo de su próximo encargo, y su líder habla con él;
 *  - con varias piezas limpias seguidas, su lista es más corta.
 * No cuenta lo que él mismo avisó, ni «Otra cosa».
 */
final class PieceLessons
{
    /** Mientras no haya de qué aprender: lo que el dueño más cuida. */
    private const START = ['video' => ['ritmo', 'voz'], 'image' => ['producto', 'legible']];

    /** Lo del equipo se mira en estos días. */
    private const TEAM_DAYS = 60;

    public static function ready(): bool
    {
        return Schema::hasTable('creative_point_lessons');
    }

    /** @return array{repeat: int, window: int, short: int} */
    private static function limits(): array
    {
        $s = (new DecisionSettings())->get();

        return ['repeat' => (int) $s['piece_repeat'], 'window' => (int) $s['piece_repeat_window'], 'short' => (int) $s['piece_short_after']];
    }

    /** Las últimas piezas suyas de las que ya se supo cómo salieron. */
    private static function recent(array $outcomes, int $window): array
    {
        uasort($outcomes, fn (array $a, array $b) => $b['at'] <=> $a['at']);

        return array_slice(array_keys($outcomes), 0, $window);
    }

    private static function failures(): \Illuminate\Database\Eloquent\Builder
    {
        return CreativePieceFailure::where('point', '!=', PieceCatalog::OTHER)->where(fn ($q) => $q->whereNull('said')->orWhere('said', '!=', 'note'));
    }

    /** Los puntos, del que está en más piezas al que está en menos; en empate, el más reciente. La prueba de una referencia cuenta una vez por entrega. */
    private static function ranked(Collection $rows): array
    {
        return $rows->groupBy('point')->map(fn (Collection $g, string $point) => [
            'n' => $g->unique($point === PieceCatalog::ORIGIN ? 'delivery_id' : 'creative_batch_piece_id')->count(), 'last' => $g->max('id')])
            ->sort(fn (array $a, array $b) => [$b['n'], $b['last']] <=> [$a['n'], $a['last']])->keys()->all();
    }

    /**
     * «Cuida esto», para un video y para una imagen: lo suyo si ya tiene piezas suficientes; si no, lo que más se devuelve en el equipo, sin
     * decir de quién.
     *
     * @return array{video: list<array>, image: list<array>, mine: bool}
     */
    public static function care(int $editorId, ?array $outcomes = null): array
    {
        $limits = self::limits();
        $ids = self::recent($outcomes ?? PieceFailures::outcomes($editorId), $limits['window']);
        $mine = count($ids) >= $limits['window'];
        $ready = PieceFailures::ready();
        $points = self::ranked(match (true) {
            !$ready => collect(),
            // Lo suyo: lo que le devolvieron y lo que corrigió a tiempo por un aviso
            $mine => self::failures()->where('editor_id', $editorId)->whereIn('creative_batch_piece_id', $ids)->get()->toBase()->merge(PieceWatch::fixedBy($editorId, $ids)),
            default => self::failures()->where('created_at', '>=', now()->subDays(self::TEAM_DAYS))->get(),
        });
        $out = ['mine' => $mine];
        foreach (['video', 'image'] as $kind) {
            $list = array_values(array_filter($points, fn (string $p) => PieceExamples::applies($p, $kind)));
            $list = array_slice($mine ? $list : array_values(array_unique([...$list, ...self::START[$kind]])), 0, 2);
            $out[$kind] = array_map(fn (string $p) => PieceExamples::of($p, $kind), $list);
        }

        return $out;
    }

    /** Se devolvió algo: si a alguien se le repitió el mismo punto, queda anotado y esa cuenta empieza de cero. */
    public static function detect(array $editorIds): void
    {
        if (!self::ready() || !PieceFailures::ready()) {
            return;
        }
        $limits = self::limits();
        foreach (array_unique(array_filter(array_map('intval', $editorIds))) as $id) {
            $rows = self::failures()->where('editor_id', $id)->whereIn('creative_batch_piece_id', self::recent(PieceFailures::outcomes($id), $limits['window']))->orderBy('id')->get()->groupBy('point');
            foreach ($rows as $point => $list) {
                $since = CreativePointLesson::where(['user_id' => $id, 'point' => $point])->max('asked_at');
                $list = $since ? $list->filter(fn (CreativePieceFailure $f) => $f->created_at->gt($since)) : $list;
                $n = $list->unique($point === PieceCatalog::ORIGIN ? 'delivery_id' : 'creative_batch_piece_id')->count();
                if ($n >= $limits['repeat'] && isset(PieceExamples::LINES[$point])) {
                    $kind = $list->last()->kind === 'image' ? 'image' : 'video';
                    CreativePointLesson::create(['user_id' => $id, 'point' => $point, 'kind' => PieceExamples::applies($point, $kind) ? $kind : ($kind === 'image' ? 'video' : 'image'), 'times' => $n, 'asked_at' => now()]);
                }
            }
        }
    }

    /** ¿De qué son las piezas que pide ese encargo? */
    private static function kinds(CreativeBatch $b): array
    {
        return $b->pieces->map(fn ($p) => ($p->asked_style ?: $p->style) === 'imagen' ? 'image' : 'video')->unique()->values()->all();
    }

    /** Todavía no se entregó ni se subió nada de ese encargo. */
    private static function untouched(CreativeBatch $b, bool $drafts): bool
    {
        return !$drafts && $b->deliveries->isEmpty() && $b->pieces->every(fn ($p) => $p->file_id === null && $p->link === null);
    }

    /**
     * Lo que tiene que mirar antes de subir el primer archivo de ese encargo. Uno por vez, el más viejo.
     *
     * @param Collection<int, CreativePointLesson> $waiting los suyos sin ver (waiting())
     */
    public static function before(CreativeBatch $b, Collection $waiting, bool $drafts): ?array
    {
        $lesson = $waiting->isNotEmpty() && self::untouched($b, $drafts) ? $waiting->first(fn (CreativePointLesson $l) => in_array($l->kind, self::kinds($b), true)) : null;

        return $lesson ? ['id' => $lesson->id, 'times' => $lesson->times] + PieceExamples::of($lesson->point, $lesson->kind) : null;
    }

    public static function waiting(int $editorId): Collection
    {
        return self::ready() ? CreativePointLesson::where('user_id', $editorId)->whereNull('passed_at')->orderBy('id')->get() : collect();
    }

    /** Sin «Listo, lo cuido» no sube el primer archivo. */
    public static function gate(CreativeBatch $b, User $actor): void
    {
        $b->loadMissing(['pieces', 'deliveries']);
        $drafts = PieceDrafts::ready() && \App\Models\CreativePieceCheck::whereIn('creative_batch_piece_id', $b->pieces->pluck('id'))->where(fn ($q) => $q->whereNotNull('stored_file_id')->orWhereNotNull('link'))->exists();
        if (self::before($b, self::waiting((int) $actor->id), $drafts) !== null) {
            throw ValidationException::withMessages(['lesson' => 'Mira primero los dos ejemplos y toca «Listo, lo cuido». Si no los ves, recarga la página.']);
        }
    }

    public static function pass(CreativePointLesson $lesson, User $actor): void
    {
        abort_unless((int) $lesson->user_id === (int) $actor->id, 403, 'Esto es de otra persona.');
        $lesson->forceFill(['passed_at' => $lesson->passed_at ?? now()])->save();
    }

    /**
     * «Habla con María: 3 veces tomas largas», para el líder. Lo del propio líder lo ve el dueño en los resultados.
     *
     * @return list<array{id: int, name: string, point: string, times: int, nth: int}>
     */
    public static function talks(): array
    {
        if (!self::ready()) {
            return [];
        }
        $editors = collect(EditorWork::editors())->where('leader', false)->keyBy('id');
        $rows = CreativePointLesson::whereIn('user_id', $editors->keys())->where('asked_at', '>=', now()->subDays(60))->orderBy('id')->get();

        return $rows->whereNull('talked_at')->map(fn (CreativePointLesson $l) => ['id' => $l->id, 'name' => $editors[$l->user_id]['name'], 'point' => PieceCatalog::NAMES[$l->point] ?? $l->point, 'times' => $l->times,
            // La segunda vez en un mes se dice
            'nth' => $rows->filter(fn (CreativePointLesson $x) => $x->user_id === $l->user_id && $x->point === $l->point && $x->id <= $l->id && $x->asked_at->gte($l->asked_at->copy()->subDays(30)))->count()])->values()->all();
    }

    public static function talked(CreativePointLesson $lesson, User $leader): void
    {
        $lesson->forceFill(['talked_at' => $lesson->talked_at ?? now(), 'talked_by' => $lesson->talked_by ?? $leader->id])->save();
    }

    /** Con varias limpias seguidas, la lista corta. Una falla la devuelve entera. */
    public static function short(int $editorId, ?array $outcomes = null): bool
    {
        return self::ready() && PieceFailures::streak($outcomes ?? PieceFailures::outcomes($editorId)) >= self::limits()['short'];
    }
}

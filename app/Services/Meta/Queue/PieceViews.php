<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativePieceCheck;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Verlo completo antes de aprobar o devolver (dueño, 22/12/2026, paso 9 de PLAN-CALIDAD-DE-CREATIVOS). La pantalla cuenta lo que se
 * reproduce con sonido, hasta 1,5 de velocidad y con la pestaña a la vista (watch.ts del panel). Queda guardado en ese archivo: no
 * se pide dos veces el mismo. Se le exige solo al líder; al dueño no.
 */
final class PieceViews
{
    /** Desde cuánto cuenta como «visto completo». */
    public const MIN = 95;

    /** Lo que se rehace entero: para devolverlo no hace falta terminar de verlo. */
    private const REDO = ['orden', 'producto'];

    public static function ready(): bool
    {
        return PieceChecks::ready() && Schema::hasColumn('creative_piece_checks', 'reviewer_seen_pct');
    }

    /**
     * De cada pieza entregada, si hay que verla y si ya se vio. Una imagen, o lo que se entregó antes de la checklist, no se pide.
     *
     * @return callable(array): array{needed: bool, done: bool, by_hand: bool}
     */
    public static function of(CreativeBatch $b): callable
    {
        $key = fn (?int $fileId, mixed $pieceId, ?string $link) => $fileId ? "f{$fileId}" : "p{$pieceId}:{$link}";
        $rows = self::ready() ? CreativePieceCheck::whereIn('creative_batch_piece_id', $b->pieces->pluck('id'))->whereNotNull('delivered_at')->where('kind', 'video')->orderBy('id')->get()
            ->keyBy(fn (CreativePieceCheck $c) => $key($c->stored_file_id, $c->creative_batch_piece_id, $c->link)) : collect();

        return function (array $p) use ($rows, $key) {
            $c = $rows[$key((int) ($p['file_id'] ?? 0) ?: null, $p['piece_id'] ?? 0, $p['link'] ?? null)] ?? null;

            return ['needed' => $c !== null, 'done' => $c !== null && ($c->reviewer_seen_by_hand || $c->reviewer_seen_pct >= self::MIN), 'by_hand' => (bool) $c?->reviewer_seen_by_hand];
        };
    }

    /** El líder terminó de ver una pieza (o la vio en su programa, porque el navegador no pudo). Quien llama ya comprobó que la revisa él. */
    public static function save(array $piece, int $pct, bool $byHand): void
    {
        if (!self::ready()) {
            return;
        }
        $check = PieceFailures::checkOf($piece);
        if ($check !== null) {
            $check->fill(['reviewer_seen_pct' => max((int) $check->reviewer_seen_pct, min(100, max(0, $pct))), 'reviewer_seen_at' => now(),
                'reviewer_seen_by_hand' => $check->reviewer_seen_by_hand || $byHand])->save();
        }
    }

    /**
     * Para devolver también se pide: así lo dice todo de una vez y no hay tres vueltas. Menos la pieza que se rehace entera.
     *
     * @param list<array> $pieces las de la entrega
     * @param list<array> $rows lo que no cumple (PieceFailures::parse)
     */
    public static function require(CreativeBatch $b, array $pieces, User $actor, bool $approve, array $rows): void
    {
        if (EditorWork::who($actor)['role'] !== EditorRules::LEADER) {
            return;
        }
        $of = self::of($b);
        $redo = $approve ? [] : array_column(array_filter($rows, fn (array $r) => in_array($r['point'], self::REDO, true)), 'piece_id');
        foreach ($pieces as $p) {
            $seen = $of($p);
            if ($seen['needed'] && !$seen['done'] && !in_array((int) $p['piece_id'], $redo, true)) {
                throw ValidationException::withMessages(['seen' => ($p['code'] ?? 'Una pieza') . ': falta verla completa, con sonido. Así dices todo de una sola vez. Si no te aparece, recarga la página.']);
            }
        }
    }
}

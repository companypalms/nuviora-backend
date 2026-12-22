<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchDelivery;
use App\Models\CreativeBatchPiece;
use App\Models\CreativeOwnerReview;
use App\Models\CreativePieceCheck;
use App\Models\CreativePieceFailure;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Files\StoredFileRules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Devolver con los mismos puntos de la checklist (dueño, 22/12/2026, paso 5 de PLAN-CALIDAD-DE-CREATIVOS): quien revisa toca lo que
 * no cumple cada pieza y el sistema arma el comentario, guarda cada falla (creativos-11), le dice al editor qué corregir y cuenta
 * las piezas limpias. Las frases salen de PieceCatalog::asks.
 */
final class PieceFailures
{
    public const NOTE_MIN = 3;

    public const NOTE_MAX = 600;

    public const MARKS_MAX = 10;

    /** La tabla existe (si el código llega antes que su migración, se devuelve igual, con el comentario). */
    public static function ready(): bool
    {
        return Schema::hasTable('creative_piece_failures');
    }

    /** ¿Ese archivo es un video o una imagen? Con Drive no se sabe: manda el formato que eligió. */
    private static function kind(array $row, ?string $mime): string
    {
        return ($mime !== null ? StoredFileRules::type($mime) === 'image' : ($row['style'] ?? null) === 'imagen') ? 'image' : 'video';
    }

    /**
     * Las frases que puede tocar quien revisa, por pieza de una entrega.
     *
     * @param array<int, array{mime?: ?string}> $files el archivo de cada una, por id (StoredFile::payloads)
     * @return array<int, list<array>> pieza => PieceCatalog::asks
     */
    public static function asks(CreativeBatch $b, CreativeBatchDelivery $d, array $files, ?string $angleName): array
    {
        $contexts = PieceChecks::contexts($b, $angleName);
        $out = [];
        foreach ((array) $d->pieces as $row) {
            $id = (int) ($row['piece_id'] ?? 0);
            if (isset($contexts[$id])) {
                $out[$id] = PieceCatalog::asks(self::kind($row, $files[$row['file_id'] ?? 0]['mime'] ?? null), $contexts[$id], $row['source'] ?? null);
            }
        }

        return $out;
    }

    /** Las frases de una pieza por su clave; las que tienen opciones, cada opción. */
    private static function flat(array $groups): array
    {
        $out = [];
        foreach (array_merge(...array_column($groups, 'asks')) as $a) {
            foreach ($a['options'] ?: [[]] as $o) {
                $row = array_replace($a, $o);
                $out[$row['key']] = $row;
            }
        }

        return $out;
    }

    /**
     * Lo que tocó quien revisa, comprobado, en el orden de las piezas y de las frases.
     *
     * @param list<array{piece_id: int, ask: string, note?: ?string, marks?: list<array{from: float, to?: ?float}>}> $given
     * @return list<array{piece_id: int, code: string, kind: string, point: string, ask: string, text: string, short: string, note: ?string, marks: list<array>}>
     */
    public static function parse(CreativeBatch $b, CreativeBatchDelivery $d, array $files, ?string $angleName, array $given): array
    {
        $asks = array_map(fn (array $g) => self::flat($g), self::asks($b, $d, $files, $angleName));
        $rows = collect((array) $d->pieces)->keyBy('piece_id');
        $found = [];
        foreach ($given as $i => $g) {
            $id = (int) ($g['piece_id'] ?? 0);
            $ask = $asks[$id][(string) ($g['ask'] ?? '')] ?? null;
            if ($ask === null) {
                throw ValidationException::withMessages(["failures.{$i}" => 'Algo de este encargo cambió: ciérralo y vuelve a abrirlo.']);
            }
            $code = (string) ($rows[$id]['code'] ?? 'Pieza');
            $note = mb_substr(trim((string) ($g['note'] ?? '')), 0, self::NOTE_MAX);
            if ($ask['key'] === PieceCatalog::OTHER && mb_strlen($note) < self::NOTE_MIN) {
                throw ValidationException::withMessages(["failures.{$i}.note" => "{$code}: escribe qué es la «Otra cosa» que hay que corregir."]);
            }
            $marks = [];
            foreach (array_slice((array) ($g['marks'] ?? []), 0, self::MARKS_MAX) as $m) {
                $from = round(max(0, (float) ($m['from'] ?? 0)), 1);
                $marks[] = ['from' => $from, 'to' => isset($m['to']) && (float) $m['to'] > $from ? round((float) $m['to'], 1) : null];
            }
            $found[$id][$ask['key']] = ['piece_id' => $id, 'code' => $code, 'kind' => self::kind($rows[$id], $files[$rows[$id]['file_id'] ?? 0]['mime'] ?? null),
                'point' => $ask['point'], 'ask' => $ask['key'], 'text' => (string) ($ask['text'] ?? $ask['label']), 'short' => $ask['short'],
                'note' => $note !== '' ? $note : null, 'marks' => $marks];
        }
        $out = [];
        foreach ($rows->keys() as $id) {
            foreach (array_intersect_key($asks[$id] ?? [], $found[$id] ?? []) as $key => $_) {
                $out[] = $found[$id][$key];
            }
        }

        return $out;
    }

    /**
     * El comentario de la entrega, armado con lo que tocó: lo leen las pantallas, los avisos y el asistente de siempre.
     * "C0161: Hay tomas de más de 3 segundos sin un cambio (0:07). El inicio."
     *
     * @param list<array> $rows de parse() o de la tabla, en orden
     */
    public static function text(array $rows): string
    {
        $pieces = [];
        foreach ($rows as $r) {
            $at = $r['marks'] ? ' (' . implode(', ', array_map(fn (array $m) => OwnerReview::markLabel($m + ['to' => null]), $r['marks'])) . ')' : '';
            $pieces[$r['code']][] = $r['ask'] === PieceCatalog::OTHER ? $r['note'] . $at : $r['text'] . $at . ($r['note'] !== null ? ". {$r['note']}" : '');
        }

        return implode("\n", array_map(fn (string $code, array $lines) => "{$code}:" . (count($lines) === 1 ? " {$lines[0]}" : "\n· " . implode("\n· ", $lines)), array_keys($pieces), $pieces));
    }

    /** Se devolvió: queda cada falla, con quién hizo ese archivo y lo que había contestado de ese punto. */
    public static function save(CreativeBatch $b, CreativeBatchDelivery $d, User $reviewer, array $rows): void
    {
        if (!self::ready()) {
            return;
        }
        $pieces = collect((array) $d->pieces)->keyBy('piece_id');
        $deliveries = $b->deliveries()->reorder('version')->get();
        $by = EditorWork::who($reviewer)['role'] === EditorRules::ADMIN ? 'owner' : 'leader';
        foreach ($rows as $r) {
            $p = $pieces[$r['piece_id']];
            $check = self::checkOf($p);
            // Sin checklist: quien entregó ese archivo la primera vez
            $maker = $check?->editor_id ?? $deliveries->first(fn (CreativeBatchDelivery $x) => collect((array) $x->pieces)->contains(fn ($q) => self::sameFile($q, $p)))?->editor_id;
            CreativePieceFailure::create(array_intersect_key($r, array_flip(['kind', 'point', 'ask', 'text', 'note', 'marks'])) + [
                'creative_batch_id' => $b->id, 'creative_batch_piece_id' => $r['piece_id'], 'delivery_id' => $d->id, 'check_id' => $check?->id, 'editor_id' => $maker,
                'by' => $by, 'reviewer_id' => $reviewer->id, 'said' => PieceChecks::clean($check?->points)[$r['point']]['state'] ?? null]);
        }
    }

    private static function sameFile(array $a, array $b): bool
    {
        return (int) ($a['piece_id'] ?? 0) === (int) ($b['piece_id'] ?? 0)
            && (($b['file_id'] ?? null) ? (int) ($a['file_id'] ?? 0) === (int) $b['file_id'] : ($a['link'] ?? null) === ($b['link'] ?? null));
    }

    /** La revisión del editor de ese archivo, si la llevaba. */
    private static function checkOf(array $piece): ?CreativePieceCheck
    {
        return PieceChecks::ready() ? CreativePieceCheck::whereNotNull('delivered_at')->where(fn ($q) => ($piece['file_id'] ?? null) ? $q->where('stored_file_id', $piece['file_id'])
            : $q->whereNull('stored_file_id')->where('creative_batch_piece_id', $piece['piece_id'])->where('link', $piece['link'] ?? null))->latest('id')->first() : null;
    }

    /** Las fallas de una entrega devuelta, en orden, con el código de su pieza. */
    private static function of(CreativeBatchDelivery $d): Collection
    {
        $order = array_flip(array_column((array) $d->pieces, 'piece_id'));
        $codes = array_column((array) $d->pieces, 'code', 'piece_id');

        return CreativePieceFailure::where('delivery_id', $d->id)->orderBy('id')->get()
            ->sortBy(fn (CreativePieceFailure $f) => [$order[$f->creative_batch_piece_id] ?? 99, $f->id])->values()
            ->each(fn (CreativePieceFailure $f) => $f->setAttribute('code', (string) ($codes[$f->creative_batch_piece_id] ?? 'Pieza')));
    }

    /**
     * Las piezas que tienen que cambiar de archivo antes de volver a entregar: las devueltas en la última entrega. Si solo se tocó
     * «Otra cosa», puede ser algo que no está en el archivo (el formato que eligió) y no se exige.
     *
     * @return list<int>
     */
    public static function needFile(?CreativeBatchDelivery $last): array
    {
        return $last?->review === 'returned' && self::ready() && PieceChecks::on()
            ? CreativePieceFailure::where('delivery_id', $last->id)->where('point', '!=', PieceCatalog::OTHER)->distinct()->pluck('creative_batch_piece_id')->map(fn ($id) => (int) $id)->all() : [];
    }

    /**
     * Lo que hay que corregir, pieza por pieza, para quien ve el encargo devuelto. Null si se devolvió sin tocar puntos (antes de
     * esta versión, o con la página sin recargar): ahí vale el comentario.
     *
     * @param array<int, array> $files el archivo de cada pieza de esa entrega
     * @return array{general: ?string, pieces: list<array{piece_id: int, code: string, file: ?array, link: ?string, new_file: bool, items: list<array>}>}|null
     */
    public static function present(CreativeBatch $b, CreativeBatchDelivery $d, array $files, ?string $angleName): ?array
    {
        $rows = self::ready() ? self::of($d) : collect();
        if ($rows->isEmpty()) {
            return null;
        }
        $asks = array_map(fn (array $g) => self::flat($g), self::asks($b, $d, $files, $angleName));
        $need = self::needFile($d);
        $text = self::text($rows->map(fn ($f) => $f->only(['code', 'ask', 'text', 'note']) + ['marks' => (array) $f->marks])->all());
        $sent = collect((array) $d->pieces)->keyBy('piece_id');

        return [
            // Lo que se escribió para todo el encargo: lo que sigue a lo armado
            'general' => str_starts_with((string) $d->comment, $text) ? (trim(mb_substr((string) $d->comment, mb_strlen($text))) ?: null) : null,
            'pieces' => $rows->groupBy('creative_batch_piece_id')->map(fn (Collection $g, int $id) => [
                'piece_id' => $id, 'code' => $g[0]->code, 'file' => $files[$sent[$id]['file_id'] ?? 0] ?? null, 'link' => $sent[$id]['link'] ?? null,
                'new_file' => in_array($id, $need, true),
                'items' => $g->map(fn (CreativePieceFailure $f) => ['ask' => $f->ask, 'text' => $f->ask === PieceCatalog::OTHER ? null : $f->text, 'note' => $f->note,
                    'marks' => (array) $f->marks, 'said' => $f->said, 'grave' => in_array($f->point, PieceCatalog::GRAVE, true), 'help' => $asks[$id][$f->ask]['help'] ?? null])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** "Te devolvieron C0161: tomas largas, 0:07. Habías dicho que cumplía. Toca para corregirla." Un error del aviso no frena nada. */
    public static function tellReturned(CreativeBatch $b, CreativeBatchDelivery $d, array $rows): void
    {
        self::safely(function () use ($b, $d, $rows) {
            $editor = self::active($b->editor_id ?? $d->editor_id);
            if ($editor === null || $rows === []) {
                return;
            }
            $codes = array_values(array_unique(array_column($rows, 'code')));
            if (count($codes) > 1) {
                $editor->notify(new MetaWorkNotification('piece_returned', 'Te devolvieron ' . count($codes) . " piezas de {$b->code()}: " . self::join($codes) . '. Toca para ver qué corregir.', '/editor'));

                return;
            }
            $what = array_map(fn (array $r) => $r['short'] . ($r['marks'] ? ', ' . OwnerReview::markLabel($r['marks'][0]) : ''), array_slice($rows, 0, 3));
            $more = count($rows) - count($what);
            $said = self::ready() ? CreativePieceFailure::where('delivery_id', $d->id)->pluck('said')->all() : [];
            $tail = $said !== [] && array_unique($said) === ['ok'] ? ' Habías dicho que cumplía.' : '';
            $editor->notify(new MetaWorkNotification('piece_returned', "Te devolvieron {$codes[0]}: " . implode('; ', $what) . ($more > 0 ? " y {$more} más" : '') . ".{$tail} Toca para corregirla.", '/editor'));
        });
    }

    /** "C0161 salió limpia. Van 6 seguidas." a quien la hizo, la primera vez que se aprueba el encargo. */
    public static function tellClean(CreativeBatch $b, CreativeBatchDelivery $d): void
    {
        self::safely(function () use ($b, $d) {
            if (!self::ready() || !PieceChecks::ready() || $b->deliveries()->where('review', 'approved')->where('id', '!=', $d->id)->exists()) {
                return;
            }
            $codes = array_column((array) $d->pieces, 'code', 'piece_id');
            $makers = CreativePieceCheck::whereIn('creative_batch_piece_id', array_keys($codes))->where('version', 1)->whereNotNull('delivered_at')->whereNotNull('points')->distinct()->pluck('editor_id')->filter();
            foreach ($makers as $id) {
                $editor = self::active((int) $id);
                // Lo del líder solo lo puede decir el dueño (paso 6)
                if ($editor === null || EditorWork::who($editor)['role'] === EditorRules::LEADER) {
                    continue;
                }
                $all = self::outcomes((int) $id);
                $clean = array_values(array_intersect_key($codes, array_filter($all, fn (array $o) => $o['state'] === 'clean')));
                if ($clean === []) {
                    continue;
                }
                $streak = self::streak($all);
                $editor->notify(new MetaWorkNotification('piece_clean', self::join($clean) . (count($clean) === 1 ? ' salió limpia.' : ' salieron limpias.')
                    . ($streak > 1 ? " Van {$streak} seguidas." : ''), '/editor/resultados'));
            }
        });
    }

    /**
     * Cómo le fue a cada pieza que esa persona entregó con checklist en su primera entrega (C10 del plan). Lo que todavía no se
     * decidió no sale.
     *  - clean: se aprobó el mismo archivo de su primera entrega, sin ninguna falla. Que devuelvan el encargo por otra pieza no la ensucia.
     *  - known: solo se la devolvieron por algo que él mismo había avisado: ni suma ni corta.
     *  - dirty: lo demás (también si el dueño la devolvió después de aprobada).
     *
     * @return array<int, array{state: string, at: string}> pieza => cómo le fue y cuándo se supo
     */
    public static function outcomes(int $editorId): array
    {
        if (!self::ready() || !PieceChecks::ready()) {
            return [];
        }
        $checks = CreativePieceCheck::where('editor_id', $editorId)->where('version', 1)->whereNotNull('delivered_at')->whereNotNull('points')
            ->orderByDesc('id')->limit(300)->get()->keyBy('creative_batch_piece_id');
        $pieces = CreativeBatchPiece::whereIn('id', $checks->keys())->get()->keyBy('id');
        $batchIds = $pieces->pluck('creative_batch_id')->unique()->values();
        $deliveries = CreativeBatchDelivery::whereIn('creative_batch_id', $batchIds)->orderBy('version')->get()->groupBy('creative_batch_id');
        $failures = CreativePieceFailure::whereIn('creative_batch_piece_id', $checks->keys())->orderBy('id')->get()->groupBy('creative_batch_piece_id');
        $batches = CreativeBatch::whereIn('id', $batchIds)->get()->keyBy('id');
        $owner = Schema::hasTable('creative_owner_reviews') ? CreativeOwnerReview::whereIn('creative_batch_id', $batchIds)->where('verdict', 'returned')->orderBy('id')->get()->groupBy('creative_batch_id') : collect();
        $out = [];
        foreach ($checks as $id => $check) {
            $piece = $pieces->get($id);
            if ($piece === null) {
                continue;
            }
            $batch = $batches->get($piece->creative_batch_id);
            $mine = $failures->get($id, collect());
            // Lo que devolvió el dueño desde la banca: hasta el paso 6 no queda como falla, sino en su revisión o en el encargo
            $sent = $owner->get($piece->creative_batch_id, collect())->first(fn (CreativeOwnerReview $r) => collect((array) $r->pieces)
                ->contains(fn ($p) => (int) ($p['piece_id'] ?? 0) === (int) $id && ($p['verdict'] ?? null) === 'change'))?->created_at;
            if ($sent === null && $batch?->sent_back_at !== null && in_array($piece->code(), (array) $batch->sent_back_pieces, true)) {
                $sent = $batch->sent_back_at;
            }
            $sent = $sent !== null && $sent->gte($check->delivered_at) ? $sent : null;
            $bad = $mine->first(fn (CreativePieceFailure $f) => $f->said !== 'note')?->created_at;
            $all = $deliveries->get($piece->creative_batch_id, collect());
            $approved = $all->first(fn (CreativeBatchDelivery $d) => $d->review === 'approved');
            $kept = $approved !== null && collect((array) $approved->pieces)->contains(fn ($p) => self::sameFile($p, ['piece_id' => $id, 'file_id' => $check->stored_file_id, 'link' => $check->link]));
            $row = match (true) {
                $bad !== null || $sent !== null => ['dirty', collect([$bad, $sent])->filter()->min()],
                $approved === null => null, // en revisión, o devuelto por otra pieza
                $mine->isNotEmpty() => ['known', $approved->reviewed_at],
                $kept => ['clean', $approved->reviewed_at],
                default => ['dirty', $approved->reviewed_at], // cambió de archivo: se devolvió sin tocar puntos
            };
            if ($row !== null) {
                $out[(int) $id] = ['state' => $row[0], 'at' => (string) $row[1]?->toIso8601String()];
            }
        }

        return $out;
    }

    /** Las limpias seguidas, desde la última que no lo fue. */
    public static function streak(array $outcomes): int
    {
        // Si se supo a la vez, cuenta primero la que no salió limpia: la limpia de la misma entrega ya es de la cuenta nueva
        uasort($outcomes, fn (array $a, array $b) => [$b['at'], $a['state'] === 'clean' ? 0 : 1] <=> [$a['at'], $b['state'] === 'clean' ? 0 : 1]);
        $n = 0;
        foreach ($outcomes as $o) {
            if ($o['state'] === 'dirty') {
                break;
            }
            $n += $o['state'] === 'clean' ? 1 : 0;
        }

        return $n;
    }

    private static function active(?int $id): ?User
    {
        return $id ? User::whereNull('deactivated_at')->find($id) : null;
    }

    /** "C0161", "C0161 y C0162", "C0161, C0162 y C0163". */
    private static function join(array $codes): string
    {
        $last = array_pop($codes);

        return $codes === [] ? (string) $last : implode(', ', $codes) . " y {$last}";
    }

    private static function safely(\Closure $do): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

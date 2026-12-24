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
        return SchemaMemo::has('creative_piece_failures');
    }

    /** ¿Ese archivo es un video o una imagen? Con Drive no se sabe: manda el formato que eligió. */
    private static function kind(array $row, ?string $mime): string
    {
        return ($mime !== null ? StoredFileRules::type($mime) === 'image' : ($row['style'] ?? null) === 'imagen') ? 'image' : 'video';
    }

    /**
     * Las frases que puede tocar quien revisa, por pieza de una entrega.
     *
     * @param list<array> $rows las piezas de la entrega (con un batch cargado, que no tiene entrega, las del batch)
     * @param array<int, array{mime?: ?string}> $files el archivo de cada una, por id (StoredFile::payloads)
     * @return array<int, list<array>> pieza => PieceCatalog::asks
     */
    public static function asks(CreativeBatch $b, array $rows, array $files, ?string $angleName): array
    {
        $contexts = PieceChecks::contexts($b, $angleName);
        $out = [];
        foreach ($rows as $row) {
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
                $row = array_replace($a, $o, $o === [] ? [] : ['label' => $o['text']]); // «Le falta el interés», no «Interés»
                $out[$row['key']] = $row;
            }
        }

        return $out;
    }

    /**
     * Lo que tocó quien revisa, comprobado, en el orden de las piezas y de las frases.
     *
     * @param list<array{piece_id: int, ask: string, note?: ?string, marks?: list<array{from: float, to?: ?float}>}> $given
     * @return list<array{piece_id: int, code: string, kind: string, point: string, ask: string, label: string, text: string, short: string, help: ?string, note: ?string, marks: list<array>}>
     */
    public static function parse(CreativeBatch $b, array $pieces, array $files, ?string $angleName, array $given): array
    {
        $asks = array_map(fn (array $g) => self::flat($g), self::asks($b, $pieces, $files, $angleName));
        $rows = collect($pieces)->keyBy('piece_id');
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
                'point' => $ask['point'], 'ask' => $ask['key'], 'label' => $ask['label'], 'text' => (string) ($ask['text'] ?? $ask['label']), 'short' => $ask['short'], 'help' => $ask['help'],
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

    /** Lo que no cumple a partir de un punto que avisó el editor y se pidió corregir (PieceAlerts). */
    public static function fromPoint(CreativeBatch $b, array $pieces, array $files, ?string $angleName, int $pieceId, string $point, string $label, array $spans = []): array
    {
        $row = collect($pieces)->firstWhere('piece_id', $pieceId);
        // «Le falta una parte»: no se sabe cuál, así que se dice entera
        $ask = $point === 'aida' ? null : collect(self::flat(self::asks($b, [$row], $files, $angleName)[$pieceId] ?? []))->firstWhere('point', $point);
        $text = $point === 'aida' ? 'Le falta una parte de AIDA' : (string) ($ask['text'] ?? $label);

        return ['piece_id' => $pieceId, 'code' => (string) ($row['code'] ?? 'Pieza'), 'kind' => self::kind($row, $files[$row['file_id'] ?? 0]['mime'] ?? null), 'point' => $point,
            'ask' => $ask['key'] ?? $point, 'label' => $ask['label'] ?? $text, 'text' => $text, 'short' => $ask['short'] ?? mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1),
            'help' => $ask['help'] ?? null, 'note' => null, 'marks' => array_slice($spans, 0, self::MARKS_MAX)];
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
        // El dueño devuelve de la banca lo que el líder le había aprobado a otro
        $missed = $by === 'owner' && $d->review === 'approved' && $d->reviewed_by !== null && (int) $d->reviewed_by !== (int) $d->editor_id
            && EditorWork::who(User::with('role')->find($d->reviewed_by) ?? $reviewer)['role'] === EditorRules::LEADER;
        $extra = $missed && Schema::hasColumn('creative_piece_failures', 'leader_missed') ? ['leader_missed' => true] : [];
        foreach ($rows as $r) {
            $p = $pieces->get($r['piece_id']);
            if ($p === null) {
                continue;
            }
            $check = self::checkOf($p);
            // Sin checklist: quien entregó ese archivo la primera vez
            $maker = $check?->editor_id ?? $deliveries->first(fn (CreativeBatchDelivery $x) => collect((array) $x->pieces)->contains(fn ($q) => self::sameFile($q, $p)))?->editor_id;
            CreativePieceFailure::create($extra + array_intersect_key($r, array_flip(['kind', 'point', 'ask', 'text', 'note', 'marks'])) + [
                'creative_batch_id' => $b->id, 'creative_batch_piece_id' => $r['piece_id'], 'delivery_id' => $d->id, 'check_id' => $check?->id, 'editor_id' => $r['maker'] ?? $maker,
                'by' => $by, 'reviewer_id' => $reviewer->id, 'said' => $r['said'] ?? self::answered($check, $r['point'])]);
        }
        self::safely(fn () => PieceLessons::detect(CreativePieceFailure::where('delivery_id', $d->id)->pluck('editor_id')->all()));
    }

    /** Lo que había contestado de ese punto quien entregó el archivo: ok, note o nada. */
    public static function said(array $piece, string $point): ?string
    {
        return self::answered(self::checkOf($piece), $point);
    }

    private static function answered(?CreativePieceCheck $check, string $point): ?string
    {
        // Dejó un aviso así a propósito y contó por qué: lo avisó, igual que con una nota
        if ($check && PieceWatch::explained($check, $point)) {
            return 'note';
        }

        return ($point === 'aida' && $check ? PieceLook::said($check) : null) ?? PieceChecks::clean($check?->points)[$point]['state'] ?? null;
    }

    public static function sameFile(array $a, array $b): bool
    {
        return (int) ($a['piece_id'] ?? 0) === (int) ($b['piece_id'] ?? 0)
            && (($b['file_id'] ?? null) ? (int) ($a['file_id'] ?? 0) === (int) $b['file_id'] : ($a['link'] ?? null) === ($b['link'] ?? null));
    }

    /** La revisión del editor de ese archivo, si la llevaba. */
    public static function checkOf(array $piece): ?CreativePieceCheck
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
     * «Otra cosa», puede ser algo que no está en el archivo (el formato que eligió) y no se exige; la prueba de una referencia y la BOFU que marcó el editor tampoco (la que vio la IA, sí). Vale igual para lo que devolvió el
     * dueño desde la banca, mientras nadie lo haya entregado otra vez.
     *
     * @return list<int>
     */
    public static function needFile(CreativeBatch $b, ?CreativeBatchDelivery $last): array
    {
        return $last !== null && ($last->review === 'returned' || self::sentBack($b, $last)) && self::ready() && PieceChecks::on()
            ? CreativePieceFailure::where('delivery_id', $last->id)->whereNotIn('point', [PieceCatalog::OTHER, PieceCatalog::ORIGIN])->where('ask', '!=', PieceCatalog::STAGE)->distinct()->pluck('creative_batch_piece_id')->map(fn ($id) => (int) $id)->all() : [];
    }

    /** ¿Esa entrega es la que el dueño devolvió desde la banca, y todavía no hay otra? */
    private static function sentBack(CreativeBatch $b, CreativeBatchDelivery $last): bool
    {
        return $b->sent_back_at !== null && in_array($b->status, ['approved', 'production'], true) && $last->created_at <= $b->sent_back_at;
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
        // Lo que el dueño dejó solo en una nota o en su voz ya se ve con su revisión (OwnerReview::notesFor), a quien él dijo
        $rows = self::ready() ? self::of($d)->reject(fn (CreativePieceFailure $f) => $f->by === 'owner' && $f->ask === PieceCatalog::OTHER && $f->note === null)->values() : collect();
        if ($rows->isEmpty()) {
            return null;
        }
        $asks = array_map(fn (array $g) => self::flat($g), self::asks($b, (array) $d->pieces, $files, $angleName));
        $need = self::needFile($b, $d);
        $text = self::text($rows->map(fn ($f) => $f->only(['code', 'ask', 'text', 'note']) + ['marks' => (array) $f->marks])->all());
        $sent = collect((array) $d->pieces)->keyBy('piece_id');

        return [
            // Lo que se escribió para todo el encargo: lo que sigue a lo armado
            'general' => $d->review === 'returned' && str_starts_with((string) $d->comment, $text) ? (trim(mb_substr((string) $d->comment, mb_strlen($text))) ?: null) : null,
            'pieces' => $rows->groupBy('creative_batch_piece_id')->map(fn (Collection $g, int $id) => [
                'piece_id' => $id, 'code' => $g[0]->code, 'file' => $files[$sent[$id]['file_id'] ?? 0] ?? null, 'link' => $sent[$id]['link'] ?? null,
                'new_file' => in_array($id, $need, true),
                'items' => $g->map(fn (CreativePieceFailure $f) => ['ask' => $f->ask, 'text' => $f->ask === PieceCatalog::OTHER ? null : $f->text, 'note' => $f->note,
                    'marks' => (array) $f->marks, 'said' => $f->said, 'grave' => in_array($f->point, PieceCatalog::GRAVE, true), 'help' => match ($f->point) {
                        PieceCatalog::ORIGIN => PieceCatalog::ORIGIN_HELP, PieceCatalog::STAGE => $f->ask === PieceCatalog::STAGE_FILE ? PieceCatalog::STAGE_FILE_HELP : PieceCatalog::STAGE_HELP, default => $asks[$id][$f->ask]['help'] ?? null,
                    }])->values()->all(),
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
            // Lo del líder entra directo a la banca: se le dice cuando lo aprueba el dueño
            if (self::ownOf($d) && !self::ownerSaw($b, $d)) {
                return;
            }
            $codes = array_column((array) $d->pieces, 'code', 'piece_id');
            $makers = CreativePieceCheck::whereIn('creative_batch_piece_id', array_keys($codes))->where('version', 1)->whereNotNull('delivered_at')->whereNotNull('points')->distinct()->pluck('editor_id')->filter();
            foreach ($makers as $id) {
                $editor = self::active((int) $id);
                if ($editor === null) {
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
     * La del líder se decide cuando la mira el dueño: antes nadie más la vio.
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
        $reviews = Schema::hasTable('creative_owner_reviews') ? CreativeOwnerReview::whereIn('creative_batch_id', $batchIds)->orderBy('id')->get() : collect();
        $owner = $reviews->where('verdict', 'returned')->groupBy('creative_batch_id');
        $seen = $reviews->where('verdict', 'approved')->groupBy('creative_batch_id');
        $out = [];
        foreach ($checks as $id => $check) {
            $piece = $pieces->get($id);
            if ($piece === null) {
                continue;
            }
            $batch = $batches->get($piece->creative_batch_id);
            // La prueba de una referencia es de quien la puso: a quien solo la usó no le corta nada
            [$others, $mine] = $failures->get($id, collect())->partition(fn (CreativePieceFailure $f) => $f->point === PieceCatalog::ORIGIN && (int) $f->editor_id !== $editorId);
            // Lo que devolvió el dueño desde la banca sin tocar puntos (antes de la .279): está en su revisión o en el encargo
            $sent = $owner->get($piece->creative_batch_id, collect())->first(fn (CreativeOwnerReview $r) => collect((array) $r->pieces)
                ->contains(fn ($p) => (int) ($p['piece_id'] ?? 0) === (int) $id && ($p['verdict'] ?? null) === 'change'))?->created_at;
            if ($sent === null && $batch?->sent_back_at !== null && in_array($piece->code(), (array) $batch->sent_back_pieces, true)) {
                $sent = $batch->sent_back_at;
            }
            $sent = $sent !== null && $sent->gte($check->delivered_at) && !$mine->contains(fn (CreativePieceFailure $f) => $f->by === 'owner') ? $sent : null;
            $bad = $mine->first(fn (CreativePieceFailure $f) => $f->said !== 'note')?->created_at;
            $all = $deliveries->get($piece->creative_batch_id, collect());
            $approved = $all->first(fn (CreativeBatchDelivery $d) => $d->review === 'approved');
            $when = $approved?->reviewed_at;
            if ($approved !== null && self::ownOf($approved)) {
                $when = $seen->get($piece->creative_batch_id, collect())->first(fn (CreativeOwnerReview $r) => $r->created_at >= $approved->created_at)?->created_at;
                $approved = $when === null ? null : $approved;
            }
            $kept = $approved !== null && collect((array) $approved->pieces)->contains(fn ($p) => self::sameFile($p, ['piece_id' => $id, 'file_id' => $check->stored_file_id, 'link' => $check->link]));
            $row = match (true) {
                $bad !== null || $sent !== null => ['dirty', collect([$bad, $sent])->filter()->min()],
                $approved === null => null, // en revisión, o devuelto por otra pieza
                $mine->isNotEmpty() => ['known', $when],
                $kept => ['clean', $when],
                $others->isNotEmpty() => ['known', $when],
                default => ['dirty', $when], // cambió de archivo: se devolvió sin tocar puntos
            };
            if ($row !== null) {
                $out[(int) $id] = ['state' => $row[0], 'at' => (string) $row[1]?->toIso8601String()];
            }
        }

        return $out;
    }

    /** La hizo el líder y se aprobó sola. */
    private static function ownOf(CreativeBatchDelivery $d): bool
    {
        return $d->review === 'approved' && $d->reviewed_by !== null && (int) $d->reviewed_by === (int) $d->editor_id;
    }

    private static function ownerSaw(CreativeBatch $b, CreativeBatchDelivery $d): bool
    {
        return Schema::hasTable('creative_owner_reviews') && CreativeOwnerReview::where('creative_batch_id', $b->id)->where('verdict', 'approved')->where('created_at', '>=', $d->created_at)->exists();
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

<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchDelivery;
use App\Models\CreativeBatchPiece;
use App\Models\CreativeOwnerReview;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Files\Uploads;
use App\Services\Meta\Decisions\DecisionSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * `.219` «Revisa los batches nuevos» (dueño, 11/12/2026: "necesito poder revisar todos los creativos que hacen mis editores
 * para que yo publique… si yo por casualidad no lo reviso, pues no pasa absolutamente nada… si lo reviso y no lo apruebo, se
 * le tiene que reenviar otra vez al editor líder con la corrección… una nota de voz… marcar segundos de los videos").
 *
 * - Cada batch que llega a la banca queda «por revisar» para el dueño (si lo pasó él mismo, ya lo vio). Nada espera por
 *   eso: el batch se lanza igual, y al salir de la banca (a Meta, descartado o devuelto) deja de esperar.
 * - Lo que no cumple se toca con los mismos puntos de la checklist (PieceFailures; paso 6 de PLAN-CALIDAD-DE-CREATIVOS). También puede
 *   devolver solo con una nota, un segundo o su voz: eso es «Otra cosa».
 * - El orden (paso 7): primero lo que pasó con algo grave, después lo que hizo el líder, la «Muestra del día», lo cargado sin
 *   checklist y lo demás (marks()).
 * - Aprobado: queda así. Devuelto: vuelve al líder como «Devolver al líder» (EditorWork::sendBack, `.148`), con lo que dijo
 *   el dueño pieza por pieza: los motivos, los segundos marcados, la nota y la nota de voz.
 * - Dueño, 11/12/2026: "debo poder decidir yo quiero que lea o escuche x cosas en particular, o ambos": cada nota (escrita o
 *   de voz) dice para quién es: los dos, el líder o el editor. Los motivos y los segundos los ven los dos.
 * - Se apaga en Meta Ads › Configuración › «Cola y banca» (DecisionSettings, owner_review).
 */
final class OwnerReview
{
    public const AUDIENCES = ['both' => 'Los dos', 'leader' => 'Solo el líder', 'editor' => 'Solo el editor'];

    public const NOTE_MAX = 600;

    public const GENERAL_MAX = 800;

    public const MARKS_MAX = 20;

    public static function enabled(): bool
    {
        return (bool) ((new DecisionSettings())->get()['owner_review'] ?? true);
    }

    /** Llegó a la banca: queda por revisar. Si lo pasó el dueño (revisó la entrega o lo movió él), ya lo vio. */
    public static function arrived(CreativeBatch $batch): void
    {
        if ($batch->status !== 'bank' || $batch->number === null || !self::enabled()) {
            return;
        }
        $byOwner = $batch->status_by !== null && User::with('role')->find($batch->status_by)?->role?->description === 'Admin';
        $batch->forceFill(['owner_review' => $byOwner ? 'approved' : 'pending', 'owner_review_at' => now()])->save();
    }

    /** Los que esperan al dueño, en el orden en que llegaron. */
    public static function waitingQuery()
    {
        return CreativeBatch::where('status', 'bank')->where('owner_review', 'pending')->whereNotNull('number')
            ->orderBy('owner_review_at')->orderBy('id');
    }

    /**
     * Para el calendario: cada batch por revisar en una línea.
     *
     * @param array<int, string> $names los productos (id => nombre)
     * @return list<array{id: int, code: string, product: ?string, pieces: int, kind: string, mark: ?string}>
     */
    public static function waiting(array $names): array
    {
        if (!self::enabled()) {
            return [];
        }

        $batches = self::waitingQuery()->with(['pieces', 'deliveries'])->withCount('pieces')->get();
        $marks = self::marks($batches);

        return self::sorted($batches, $marks)
            ->map(fn (CreativeBatch $b) => ['id' => (int) $b->id, 'code' => (string) $b->code(), 'product' => $names[$b->product_id] ?? null,
                'pieces' => (int) $b->pieces_count, 'kind' => self::kindLabel($b), 'mark' => $marks[$b->id]['label']])
            ->values()->all();
    }

    /**
     * Por qué conviene mirar cada uno, de lo más grave a lo de siempre.
     *
     * @param Collection<int, CreativeBatch> $batches los que esperan, con pieces y deliveries
     * @return array<int, array{key: string, label: ?string, rank: int}>
     */
    public static function marks(Collection $batches): array
    {
        $alerts = PieceChecks::alertsOf($batches);
        $out = [];
        foreach ($batches as $b) {
            $last = $b->deliveries->first();
            $said = $last ? array_merge(...array_map($alerts, (array) $last->pieces ?: [[]])) : [];
            $own = $last !== null && $last->editor_id !== null && (int) $last->editor_id === (int) $last->reviewed_by;
            $out[$b->id] = match (true) {
                array_filter($said, fn (array $a) => ($a['answer'] ?? null) === 'asked') !== [] => ['key' => 'grave', 'label' => 'El líder pide que se lo devuelvas', 'rank' => 0],
                array_filter($said, fn (array $a) => $a['grave']) !== [] => ['key' => 'grave', 'label' => 'Pasó con algo grave', 'rank' => 0],
                // Primero lo que dejó con algo sin corregir
                $own => ['key' => 'leader', 'label' => 'Lo hizo el líder: nadie más lo vio', 'rank' => $said !== [] ? 1 : 2],
                $last === null => ['key' => 'loaded', 'label' => 'Cargado sin checklist', 'rank' => 4],
                default => ['key' => 'rest', 'label' => null, 'rank' => 5],
            };
        }
        $sample = self::sample($batches->filter(fn (CreativeBatch $b) => $out[$b->id]['key'] === 'rest'));
        if ($sample !== null) {
            $out[$sample] = ['key' => 'sample', 'label' => 'Muestra del día', 'rank' => 3];
        }

        return $out;
    }

    /**
     * La «Muestra del día»: uno al azar de los que pasaron sin nada. Se elige una sola vez al día y queda guardado; si la de antes
     * sigue sin mirar, es esa: no se juntan.
     */
    private static function sample(Collection $clean): ?int
    {
        if ($clean->isEmpty() || !Schema::hasColumn('creative_batches', 'sample_on')) {
            return null;
        }
        $chosen = $clean->first(fn (CreativeBatch $b) => $b->sample_on !== null);
        $today = now(config('app.timezone'))->toDateString();
        if ($chosen === null && !CreativeBatch::whereDate('sample_on', $today)->exists()) {
            $chosen = $clean->sortBy(fn (CreativeBatch $b) => crc32("{$today}|{$b->id}"))->first();
            CreativeBatch::whereKey($chosen->id)->update(['sample_on' => $today]);
        }

        return $chosen?->id;
    }

    private static function sorted(Collection $batches, array $marks): Collection
    {
        // sortBy no cambia el orden de llegada entre los que valen lo mismo
        return $batches->sortBy(fn (CreativeBatch $b) => $marks[$b->id]['rank'])->values();
    }

    /**
     * Lo grave con lo que pasó un batch que todavía no se lanzó, para decirlo en la misión de lanzarlo. Lo que el dueño ya aprobó no sale.
     *
     * @param list<string> $codes
     * @return array<string, array{id: int, lines: list<string>}> por código (B0123)
     */
    public static function graveOf(array $codes): array
    {
        $numbers = array_filter(array_map(fn ($c) => preg_match('/^B(\d+)$/', (string) $c, $m) ? (int) $m[1] : null, $codes));
        if ($numbers === [] || !PieceChecks::ready()) {
            return [];
        }
        $batches = CreativeBatch::with(['pieces', 'deliveries'])->whereIn('number', $numbers)->where('status', 'bank')
            ->where(fn ($q) => $q->whereNull('owner_review')->orWhere('owner_review', '!=', 'approved'))->get();
        $alerts = PieceChecks::alertsOf($batches);
        $out = [];
        foreach ($batches as $b) {
            foreach ((array) ($b->deliveries->first()?->pieces ?? []) as $p) {
                foreach (array_filter($alerts($p), fn (array $a) => $a['grave']) as $a) {
                    $out[(string) $b->code()]['id'] = (int) $b->id;
                    $out[(string) $b->code()]['lines'][] = ($p['code'] ?? $b->code()) . ' · ' . ($a['text'] ?? $a['label']) . (($a['spans'] ?? []) ? ' (' . self::markLabel($a['spans'][0] + ['note' => null]) . ')' : '') . ($a['reason'] ? ": «{$a['reason']}»" : '');
                }
            }
        }

        return $out;
    }

    /** Qué pasó con un aviso que no se corrigió, para el dueño. */
    private static function happened(array $a, bool $own): string
    {
        return match (true) {
            $a['verdict'] === 'keep' => 'El líder dijo que se queda así',
            $a['verdict'] === 'ai_wrong' => 'El líder dijo que la IA se equivocó',
            ($a['answer'] ?? null) === 'asked' => 'El líder pide que se lo devuelvas',
            $a['late'] ?? false => 'Llegó después',
            $own => 'Lo hizo el líder',
            default => 'Nadie lo decidió',
        };
    }

    private static function kindLabel(CreativeBatch $b): string
    {
        return match (true) {
            $b->source === 'imported' => 'Cargado',
            $b->testing_round !== null => 'Testeo',
            default => QueueRules::KINDS[$b->kind] ?? (string) $b->kind,
        };
    }

    /**
     * La fila del dueño: cada batch con todo el encargo (lo que se pidió, el ángulo, la hipótesis, la referencia o el
     * ganador que se itera), la entrega que llegó a la banca y, si ya lo había devuelto, lo que pidió esa vez.
     */
    public function queue(User $owner): array
    {
        if (!self::enabled()) {
            return ['batches' => [], 'on' => false, 'audiences' => self::AUDIENCES];
        }
        $batches = self::waitingQuery()->with(EditorWork::WITH)->get();
        $rows = EditorWork::present($batches, EditorWork::who($owner));
        $byId = $batches->keyBy('id');
        $marks = self::marks($batches);
        $rows = array_map(function (array $row) use ($byId, $marks) {
            $b = $byId[$row['id']];

            return $row + self::reviewing($b, $row) + ['mark' => ['key' => $marks[$b->id]['key'], 'label' => $marks[$b->id]['label']]];
        }, $rows);
        // Primero lo más grave y, entre iguales, en el orden en que llegaron a la banca (present ordena por fecha de entrega)
        $order = self::sorted($batches, $marks)->pluck('id')->flip();
        usort($rows, fn ($a, $b) => $order[$a['id']] <=> $order[$b['id']]);

        return ['batches' => $rows, 'on' => true, 'audiences' => self::AUDIENCES];
    }

    /** Un batch de la banca para devolverlo desde la misión de lanzarlo (aunque ya lo haya aprobado, o la revisión esté apagada). */
    public function one(CreativeBatch $batch, User $owner): array
    {
        $b = CreativeBatch::with(EditorWork::WITH)->findOrFail($batch->id);
        if ($b->status !== 'bank') {
            throw ValidationException::withMessages(['batch' => self::gone($b)]);
        }
        $row = EditorWork::present(collect([$b]), EditorWork::who($owner))[0];

        return $row + self::reviewing($b, $row);
    }

    /** Lo que ve el dueño además del encargo: la entrega que mira, con lo que puede tocar, y lo que pidió la vez pasada. */
    private static function reviewing(CreativeBatch $b, array $row): array
    {
        $delivery = self::delivery($b, $row);
        $files = collect($delivery['pieces'])->filter(fn ($p) => $p['file'] ?? null)->mapWithKeys(fn ($p) => [(int) $p['file_id'] => $p['file']])->all();
        $asks = PieceFailures::asks($b, $delivery['pieces'], $files, EditorWork::angleName($b));
        $alerts = PieceChecks::alertsOf($b);
        $last = $b->deliveries->first();
        $own = $last !== null && $last->editor_id !== null && (int) $last->editor_id === (int) $last->reviewed_by;
        $delivery['pieces'] = array_map(fn (array $p) => ['asks' => self::withoutOther($asks[$p['piece_id']] ?? []),
            'alerts' => array_map(fn (array $a) => $a + ['happened' => self::happened($a, $own)], $alerts($p))] + $p, $delivery['pieces']);

        return ['review_delivery' => $delivery, 'previous' => self::previous($b), 'owner_review' => $b->owner_review, 'owner_review_at' => $b->owner_review_at?->toIso8601String()];
    }

    /** «Otra cosa» no le sale al dueño: para eso tiene la nota y la voz, con su «para quién es». */
    private static function withoutOther(array $groups): array
    {
        return array_values(array_filter($groups, fn (array $g) => array_column($g['asks'], 'key') !== [PieceCatalog::OTHER]));
    }

    private static function gone(CreativeBatch $b): string
    {
        return $b->code() . ' salió de la banca (' . (QueueRules::STATUSES[$b->status] ?? $b->status) . ').';
    }

    /** La entrega que se ve: la última (la que aprobó el líder); un batch cargado no tiene entrega: sus piezas con su video. */
    private static function delivery(CreativeBatch $b, array $row): array
    {
        $last = $row['deliveries'][0] ?? null;
        if ($last) {
            return $last;
        }

        return ['id' => 0, 'version' => 'V01', 'editor' => $row['editor'] ?? null, 'delivered_at' => $b->status_at?->toIso8601String(),
            'concept' => null, 'angle' => null, 'notes' => null, 'review' => 'approved', 'review_label' => 'Aprobada', 'reviewed_by' => null,
            'reviewed_at' => null, 'comment' => null,
            'pieces' => array_map(fn (array $p) => ['piece_id' => $p['id'], 'code' => $p['code'], 'link' => $p['link'], 'file_id' => $p['file']['id'] ?? null,
                'file' => $p['file'], 'hook' => $p['hook'], 'style' => $p['style'], 'style_label' => $p['style_label'], 'source' => $p['source'],
                'reference' => null, 'source_label' => null], $row['pieces'])];
    }

    /** Si el dueño ya lo había devuelto: lo que pidió esa vez (todo: es suyo), para ver si se corrigió. */
    private static function previous(CreativeBatch $b): ?array
    {
        $review = CreativeOwnerReview::where('creative_batch_id', $b->id)->where('verdict', 'returned')->latest('id')->first();

        return $review ? self::shape($review, null) : null;
    }

    /**
     * Guardar lo que opinó el dueño. Aprobado: queda así. Devuelto: vuelve al líder (EditorWork::sendBack) con las piezas
     * marcadas «Cambiar algo».
     *
     * @param array{approve: bool, pieces?: list<array>, note?: ?string, note_for?: ?string, voice_file_id?: ?int, voice_for?: ?string} $data
     */
    public function decide(CreativeBatch $batch, User $owner, array $data, EditorWork $work): CreativeBatch
    {
        $approve = (bool) $data['approve'];

        // Todo junto: si algo falla al devolverlo, no queda la revisión a medias
        return DB::transaction(function () use ($batch, $owner, $data, $approve, $work) {
            $batch = CreativeBatch::with('pieces')->lockForUpdate()->findOrFail($batch->id);
            if ($batch->status !== 'bank') {
                throw ValidationException::withMessages(['batch' => self::gone($batch)]);
            }
            // Lo que ya aprobó lo puede devolver mientras siga en la banca (desde la misión de lanzarlo)
            if ($approve && $batch->owner_review !== 'pending') {
                throw ValidationException::withMessages(['batch' => $batch->code() . ' ya no está por revisar: ya lo revisaste.']);
            }
            $pieces = $batch->pieces->keyBy('id');
            $voices = $this->voices($owner, [...array_column($data['pieces'] ?? [], 'voice_file_id'), $data['voice_file_id'] ?? null]);
            $rows = [];
            foreach ($data['pieces'] ?? [] as $i => $p) {
                $piece = $pieces->get((int) ($p['piece_id'] ?? 0));
                if (!$piece) {
                    throw ValidationException::withMessages(["pieces.{$i}" => 'Hay una pieza que no es de este batch: vuelve a abrirlo.']);
                }
                $rows[] = self::pieceRow($piece, $p, $voices);
            }
            $delivery = $batch->deliveries()->first();
            $sent = array_column((array) $delivery?->pieces, null, 'piece_id');
            $points = $this->points($batch, $delivery, $data['pieces'] ?? [], $owner);
            $rows = array_map(fn (array $r) => $r['verdict'] === 'change' ? self::withPoints($r, $points, $sent[$r['piece_id']] ?? ['piece_id' => $r['piece_id']]) : $r, $rows);
            $changed = array_values(array_filter($rows, fn ($r) => $r['verdict'] === 'change'));
            $general = trim((string) ($data['note'] ?? ''));
            $generalVoice = isset($voices[(int) ($data['voice_file_id'] ?? 0)]) ? (int) $data['voice_file_id'] : null;
            if (!$approve) {
                if ($changed === []) {
                    throw ValidationException::withMessages(['pieces' => 'Toca «Cambiar algo» en la pieza que hay que corregir.']);
                }
                $empty = array_filter($changed, fn ($r) => $r['items'] === [] && $r['reasons'] === [] && $r['note'] === null && $r['marks'] === [] && $r['voice_file_id'] === null);
                if ($empty !== []) {
                    throw ValidationException::withMessages(['pieces' => implode(', ', array_column($empty, 'code')) . ': toca lo que no cumple, marca un segundo, escribe o graba.']);
                }
            }
            $review = CreativeOwnerReview::create([
                'creative_batch_id' => $batch->id, 'version' => $batch->deliveries()->max('version'),
                'verdict' => $approve ? 'approved' : 'returned', 'pieces' => $rows,
                'note' => $general !== '' ? mb_substr($general, 0, self::GENERAL_MAX) : null,
                'note_for' => $general !== '' ? self::audience($data['note_for'] ?? null) : null,
                'voice_file_id' => $generalVoice, 'voice_for' => $generalVoice ? self::audience($data['voice_for'] ?? null) : null,
                'reviewed_by' => $owner->id,
            ]);
            if ($approve) {
                $batch->forceFill(['owner_review' => 'approved'])->save();
                if ($delivery !== null && $delivery->editor_id !== null && (int) $delivery->editor_id === (int) $delivery->reviewed_by) {
                    PieceFailures::tellClean($batch, $delivery); // lo hizo el líder: nadie más se lo había aprobado
                }

                return $batch->fresh();
            }
            // Un batch cargado no tiene entrega: no se sabe quién lo hizo y no queda como falla de nadie
            if ($delivery !== null) {
                PieceFailures::save($batch, $delivery, $owner, self::failures($changed, $points, $delivery));
            }
            // Vuelve al líder como «Devolver al líder»: sin asignar, primero, con su plazo y el aviso en la campanita
            $sent = $work->sendBack($batch, $owner, self::sendBackNote($changed, $review), array_column($changed, 'piece_id'));
            $sent->forceFill(['owner_review' => 'returned'])->save();

            return $sent->fresh();
        });
    }

    /**
     * Los puntos que tocó, comprobados con los de cada pieza.
     *
     * @return array<int, list<array>> pieza => filas de PieceFailures::parse
     */
    private function points(CreativeBatch $b, ?CreativeBatchDelivery $delivery, array $given, User $owner): array
    {
        $touched = [];
        $change = [];
        foreach ($given as $p) {
            $change[(int) ($p['piece_id'] ?? 0)] = ($p['verdict'] ?? 'ok') === 'change';
            foreach (($p['verdict'] ?? 'ok') === 'change' ? (array) ($p['failures'] ?? []) : [] as $f) {
                $touched[] = ['note' => null] + $f + ['piece_id' => (int) $p['piece_id']];
            }
        }
        if (!array_filter($change)) {
            return [];
        }
        $rows = $delivery ? (array) $delivery->pieces : $b->pieces->map(fn (CreativeBatchPiece $p) => ['piece_id' => $p->id, 'code' => $p->code(), 'link' => $p->link,
            'file_id' => $p->file_id, 'style' => $p->style, 'source' => $p->source])->all();
        $found = PieceFailures::parse($b, $rows, StoredFile::payloads(array_column($rows, 'file_id')), EditorWork::angleName($b), $touched);
        // Lo que dijo que no es verdad al comprobar una referencia, en las piezas que devuelve
        $found = ReferenceProofs::judge(array_values(array_filter($rows, fn ($p) => $change[(int) $p['piece_id']] ?? false)), EditorWork::who($owner), false, $found);

        return collect($found)->groupBy('piece_id')->map(fn ($g) => $g->all())->all();
    }

    /** La pieza con lo que tocó: 'reasons' en corto (lo leen las pantallas y el aviso de siempre) e 'items' con todo. */
    private static function withPoints(array $r, array $points, array $row): array
    {
        $items = $points[$r['piece_id']] ?? [];

        return ['reasons' => array_values(array_unique([...array_column($items, 'label'), ...$r['reasons']])),
            'items' => array_map(fn (array $i) => array_intersect_key($i, array_flip(['ask', 'point', 'label', 'text', 'help', 'marks'])) + ['said' => $i['said'] ?? PieceFailures::said($row, $i['point'])], $items)] + $r;
    }

    /** Lo que queda como falla: cada punto y, si solo dejó una nota, un segundo o su voz, «Otra cosa» (la nota no se copia: es para quien él diga). */
    private static function failures(array $changed, array $points, CreativeBatchDelivery $delivery): array
    {
        $kinds = StoredFile::payloads(array_column((array) $delivery->pieces, 'file_id'));
        $files = array_column((array) $delivery->pieces, 'file_id', 'piece_id');

        return array_merge(...array_map(fn (array $r) => $points[$r['piece_id']] ?? [['piece_id' => $r['piece_id'], 'code' => $r['code'],
            'kind' => ($kinds[$files[$r['piece_id']] ?? 0]['type'] ?? 'video') === 'image' ? 'image' : 'video', 'point' => PieceCatalog::OTHER, 'ask' => PieceCatalog::OTHER,
            'text' => 'Otra cosa', 'note' => null, 'marks' => $r['marks']]], $changed));
    }

    /** Una pieza como se guarda: lo que se puede leer limpio y sin repetir. */
    private static function pieceRow(CreativeBatchPiece $piece, array $p, array $voices): array
    {
        $change = ($p['verdict'] ?? 'ok') === 'change';
        $note = trim((string) ($p['note'] ?? ''));
        $voice = $change && isset($voices[(int) ($p['voice_file_id'] ?? 0)]) ? (int) $p['voice_file_id'] : null;
        $marks = [];
        foreach (array_slice((array) ($p['marks'] ?? []), 0, self::MARKS_MAX) as $m) {
            $from = round(max(0, (float) ($m['from'] ?? 0)), 1);
            $to = isset($m['to']) && $m['to'] !== null && (float) $m['to'] > $from ? round((float) $m['to'], 1) : null;
            $marks[] = ['from' => $from, 'to' => $to];
        }

        return [
            'piece_id' => (int) $piece->id, 'code' => $piece->code(), 'verdict' => $change ? 'change' : 'ok',
            'items' => [], // los puntos que tocó (withPoints)
            'reasons' => $change ? array_values(array_unique(array_filter(array_map(fn ($r) => mb_substr(trim((string) $r), 0, 60), (array) ($p['reasons'] ?? []))))) : [],
            'note' => $change && $note !== '' ? mb_substr($note, 0, self::NOTE_MAX) : null,
            'note_for' => $change && $note !== '' ? self::audience($p['note_for'] ?? null) : null,
            'marks' => $change ? $marks : [],
            'voice_file_id' => $voice, 'voice_for' => $voice ? self::audience($p['voice_for'] ?? null) : null,
        ];
    }

    private static function audience(?string $for): string
    {
        return isset(self::AUDIENCES[(string) $for]) ? (string) $for : 'both';
    }

    /**
     * Las notas de voz que se pueden usar: del dueño, ya subidas y de nota de voz.
     *
     * @return array<int, true>
     */
    private function voices(User $owner, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $ok = StoredFile::whereIn('id', $ids)->where('kind', 'voice')->where('status', 'ready')->where('uploaded_by', $owner->id)->pluck('id')->all();
        if (count($ok) !== count($ids)) {
            throw ValidationException::withMessages(['voice' => 'Una nota de voz no terminó de subirse: grábala otra vez.']);
        }

        return array_fill_keys(array_map('intval', $ok), true);
    }

    /**
     * La nota de «Devolver al líder» (la lee el líder en la campanita y los dos en el encargo): solo lo que es para los dos.
     * Lo que es solo para uno va aparte (notesFor). "C0145: Hook flojo · 0:03–0:07. El texto tapa la cara".
     */
    private static function sendBackNote(array $changed, CreativeOwnerReview $review): string
    {
        $lines = [];
        foreach ($changed as $r) {
            // "Lento (0:07), No convence": cada punto con su segundo
            $at = collect($r['items'])->mapWithKeys(fn (array $i) => [$i['label'] => $i['marks'] ? ' (' . implode(', ', array_map(fn ($m) => self::markLabel($m), $i['marks'])) . ')' : '']);
            $parts = array_filter([
                implode(', ', array_map(fn (string $x) => $x . ($at[$x] ?? ''), $r['reasons'])),
                implode(', ', array_map(fn ($m) => self::markLabel($m), $r['marks'])),
            ]);
            $text = implode(' · ', $parts);
            if ($r['note'] !== null && $r['note_for'] === 'both') {
                $text = trim($text . ($text !== '' ? '. ' : '') . $r['note']);
            }
            $private = ($r['note'] !== null && $r['note_for'] !== 'both') || $r['voice_file_id'] !== null;
            $lines[] = "{$r['code']}: " . ($text !== '' ? $text : 'mira la nota del dueño en el encargo') . ($text !== '' && $private ? ' (y su nota en el encargo)' : '');
        }
        if ($review->note !== null && $review->note_for === 'both') {
            $lines[] = $review->note;
        }
        // Termina en punto: en la campanita sigue "Asígnalo para corregirlo."
        $text = implode("\n", $lines);

        return preg_match('/[.!?]$/u', $text) ? $text : "{$text}.";
    }

    /** 3.4 → "0:03"; con hasta → "0:03–0:07" (dentro del mismo segundo, "0:03"). */
    public static function markLabel(array $m): string
    {
        $c = fn (float $s) => intdiv((int) floor($s), 60) . ':' . str_pad((string) ((int) floor($s) % 60), 2, '0', STR_PAD_LEFT);
        $to = $m['to'] !== null && floor((float) $m['to']) > floor((float) $m['from']) ? $c((float) $m['to']) : null;

        return $c((float) $m['from']) . ($to !== null ? "–{$to}" : '');
    }

    /**
     * Lo que dijo el dueño, como lo ve cada uno, mientras el batch se corrige (hasta que vuelve a la banca): el líder, lo de los
     * dos y lo suyo; el editor, lo de los dos y lo suyo (sin montos); el dueño, todo.
     *
     * @param array{id: int, role: ?string} $who
     */
    public static function notesFor(CreativeBatch $b, array $who): ?array
    {
        if ($b->sent_back_at === null || $b->owner_review !== 'returned' || !in_array($b->status, ['approved', 'production', 'review'], true)) {
            return null;
        }
        $review = CreativeOwnerReview::where('creative_batch_id', $b->id)->where('verdict', 'returned')->latest('id')->first();
        if (!$review) {
            return null;
        }
        $viewer = match ($who['role']) {
            EditorRules::LEADER => 'leader',
            'Admin' => null,
            default => 'editor',
        };

        return self::shape($review, $viewer);
    }

    /**
     * Una revisión para la pantalla: las piezas con algo que cambiar, con sus segundos y lo que le toca ver a quien mira
     * ($viewer: leader, editor o null = todo).
     */
    private static function shape(CreativeOwnerReview $review, ?string $viewer): array
    {
        $sees = fn (?string $for) => $for !== null && ($viewer === null || $for === 'both' || $for === $viewer);
        // El líder y los editores no ven montos (`.69`): en una nota del dueño se tapa el monto, no la frase (si no, se pierde lo que pidió)
        $clean = fn (?string $v) => $viewer !== null ? self::noAmounts($v) : $v;
        $pieces = array_values(array_filter((array) $review->pieces, fn ($p) => ($p['verdict'] ?? 'ok') === 'change'));
        $voiceIds = [...array_column($pieces, 'voice_file_id'), $review->voice_file_id];
        $files = StoredFile::payloads(array_values(array_filter($voiceIds)));
        $voice = fn (?int $id, ?string $for) => $id && $sees($for) && isset($files[$id]) ? $files[$id] + ['for' => $for, 'for_label' => self::AUDIENCES[$for] ?? null] : null;

        return [
            'at' => $review->created_at?->toIso8601String(),
            'version' => $review->version ? EditorRules::version((int) $review->version) : null,
            'pieces' => array_map(fn ($p) => [
                'piece_id' => (int) $p['piece_id'], 'code' => $p['code'] ?? null, 'reasons' => $p['reasons'] ?? [],
                // Cada punto con sus segundos, cómo se hace bien y lo que había dicho quien lo entregó (vacío: de antes de la .279)
                'items' => array_map(fn (array $i) => ['ask' => $i['ask'], 'text' => $i['text'], 'note' => null, 'marks' => $i['marks'], 'said' => $i['said'] ?? null,
                    'grave' => in_array($i['point'], PieceCatalog::GRAVE, true), 'help' => $i['help'] ?? null], $p['items'] ?? []),
                'marks' => array_map(fn ($m) => $m + ['label' => self::markLabel($m)], $p['marks'] ?? []),
                'note' => $sees($p['note_for'] ?? null) ? $clean($p['note']) : null,
                'note_for' => $sees($p['note_for'] ?? null) ? $p['note_for'] : null,
                'note_for_label' => $sees($p['note_for'] ?? null) ? (self::AUDIENCES[$p['note_for']] ?? null) : null,
                'voice' => $voice($p['voice_file_id'] ?? null, $p['voice_for'] ?? null),
            ], $pieces),
            'note' => $sees($review->note_for) ? $clean($review->note) : null,
            'note_for_label' => $sees($review->note_for) ? (self::AUDIENCES[$review->note_for] ?? null) : null,
            'voice' => $voice($review->voice_file_id, $review->voice_for),
        ];
    }

    /** "Quita el precio de $29,90" → "Quita el precio de [monto]". */
    public static function noAmounts(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $money = '(?:US\$|\$|USD|€|Bs\.?|bol[ií]vares|d[oó]lares|euros)';

        return preg_replace('/' . $money . '\s?\d[\d.,]*|\d[\d.,]*\s?' . $money . '(?![\p{L}])/iu', '[monto]', $text);
    }

    /** Empezar a subir una nota de voz (el navegador la sube directo; después se confirma). */
    public function startVoice(CreativeBatch $batch, User $owner, array $data): array
    {
        return app(Uploads::class)->start(['kind' => 'voice', 'name' => (string) $data['name'], 'product_id' => $batch->product_id, 'batch' => $batch->code()],
            (string) ($data['mime'] ?? ''), (int) $data['size'], $owner);
    }
}

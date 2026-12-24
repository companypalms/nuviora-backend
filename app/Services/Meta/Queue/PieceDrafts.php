<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Files\StoredFileRules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * El borrador de una entrega (dueño, 22/12/2026, paso 2 de PLAN-CALIDAD-DE-CREATIVOS: "lo que se sube queda guardado, aunque
 * cierre"): cada archivo que termina de subir, el formato, de dónde salió, el enlace de Drive y la nota quedan guardados hasta
 * que se entrega. Es de la próxima versión: al entregar, lo que sobró (un archivo que se cambió) ya no se muestra. Un borrador
 * no es una entrega: no cuenta para nada y solo lo ve quien tiene el encargo.
 */
class PieceDrafts
{
    /** Lo que se guarda del encargo entero (no de una pieza): va con la primera pieza. */
    private const BATCH_FIELDS = ['notes', 'concept', 'angle'];

    /** La tabla existe (si el código llega antes que su migración, se entrega como siempre, sin borrador). */
    public static function ready(): bool
    {
        return SchemaMemo::has('creative_piece_checks');
    }

    /** Terminó de subir el archivo de una pieza: queda en su borrador, con lo que ya había elegido. */
    public static function uploaded(StoredFile $file, User $actor): void
    {
        $piece = $file->kind === 'piece' && $file->status === 'ready' ? CreativeBatchPiece::find($file->creative_batch_piece_id) : null;
        if ($piece === null || !self::ready()) {
            return;
        }
        $row = DB::transaction(function () use ($file, $actor, $piece) {
            $batch = CreativeBatch::lockForUpdate()->find($piece->creative_batch_id);
            // Un batch ya hecho que se está cargando no es un encargo; y si se lo pasaron a otro mientras subía, no se mezcla
            if ($batch === null || $batch->isLoading() || (int) $batch->editor_id !== (int) $actor->id
                || CreativePieceCheck::where('stored_file_id', $file->id)->exists()) {
                return null;
            }
            $version = (int) $file->version;
            $now = self::current([$piece->id], $version)->get($piece->id);
            $row = $now !== null && $now->stored_file_id === null ? $now
                : new CreativePieceCheck(['creative_batch_piece_id' => $piece->id, 'version' => $version, 'answers' => $now?->answers]);
            // Otro archivo de la misma persona: se queda con lo que ya había contestado, menos haberlo visto completo
            $points = PieceChecks::ready() ? ['points' => (int) $now?->editor_id === (int) $actor->id ? PieceChecks::kept($now->points) : null] : [];
            $row->fill($points + ['stored_file_id' => $file->id, 'link' => null, 'editor_id' => $actor->id, 'kind' => StoredFileRules::type($file->mime)])->save();
            PieceFunnel::replaced($piece);

            return $row;
        });
        if ($row !== null) {
            PieceWatch::start($row); // se mide y se mira aparte: nadie espera por esto
            PiecePurpose::start($row);
            PieceWinner::start($row);
        }
    }

    /**
     * Lo que eligió o escribió, sin entregar todavía. Solo llega lo que cambió. Quien llama ya comprobó que el encargo es suyo y
     * lo tiene tomado (EditorWork::saveDraft).
     *
     * @param array{pieces?: list<array{id: int, style?: ?string, source?: ?string, reference_id?: ?int, idea_why?: ?string, idea_reference_ids?: ?array, hook_reference_id?: ?int, funnel?: ?string, link?: ?string, points?: ?array, look?: ?array}>, notes?: ?string, concept?: ?string, angle?: ?string} $data
     */
    public static function save(CreativeBatch $batch, User $actor, array $data): void
    {
        $ids = $batch->pieces()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $version = self::nextVersion($batch);
        $rows = self::current($ids, $version);
        $change = function (int $pieceId, array $answers, array $fields = []) use ($rows, $version, $actor) {
            $row = $rows->get($pieceId) ?? new CreativePieceCheck(['creative_batch_piece_id' => $pieceId, 'version' => $version, 'editor_id' => $actor->id]);
            if (PieceChecks::ready() && (int) $row->editor_id !== (int) $actor->id) {
                $fields += ['points' => null] + (PieceLook::on() ? ['aida' => null, 'seen_pct' => null, 'seen_by_hand' => false] : []); // la checklist la llena quien entrega: la de otra persona no vale
                $row->editor_id = $actor->id;
            }
            $row->fill($fields + ['answers' => array_replace((array) $row->answers, $answers)])->save();
            $rows->put($pieceId, $row);
        };
        foreach ($data['pieces'] ?? [] as $p) {
            if (!in_array((int) $p['id'], $ids, true)) {
                continue;
            }
            // Para quién es no espera a la entrega: una BOFU le sale al líder ya, para que nadie la trabaje en vano
            if (isset($p['funnel'])) {
                PieceFunnel::mark($batch, $batch->pieces()->findOrFail((int) $p['id']), $actor, $p['funnel']);
            }
            $source = $batch->iteratesId() ? null : ($p['source'] ?? null); // en una iteración la fija el sistema
            $change((int) $p['id'], [
                'style' => isset(EditorRules::deliveryStyles()[(string) ($p['style'] ?? '')]) ? $p['style'] : null,
                'source' => $source, 'reference_id' => $first = in_array($source, ['reference', PieceIdea::SOURCE], true) ? ((int) ($p['reference_id'] ?? 0) ?: null) : null,
                'idea_why' => $source === PieceIdea::SOURCE ? PieceIdea::why($p['idea_why'] ?? null) : null,
                'idea_reference_ids' => $source === PieceIdea::SOURCE ? PieceIdea::more($p['idea_reference_ids'] ?? null, $first) : [],
                'hook_reference_id' => (int) ($p['hook_reference_id'] ?? 0) ?: null,
            ], (array_key_exists('link', $p) ? ['link' => trim((string) $p['link']) ?: null] : [])
                + (array_key_exists('points', $p) && PieceChecks::ready() ? ['points' => PieceChecks::clean($p['points'])] : [])
                + (array_key_exists('look', $p) && PieceLook::on() ? PieceLook::clean($p['look']) : []));
        }
        // Ya eligió de dónde sale: con eso se puede comprobar si cumple lo que se pidió
        foreach ($rows->whereIn('creative_batch_piece_id', array_map(fn (array $p) => (int) $p['id'], $data['pieces'] ?? [])) as $row) {
            PiecePurpose::start($row);
            PieceWinner::start($row);
        }
        if ($ids !== [] && $general = array_intersect_key($data, array_flip(self::BATCH_FIELDS))) {
            $change($ids[0], $general);
        }
    }

    /** La fila de lo que se va a entregar de una pieza: la de ese archivo (no siempre es el último que subió) o, con Drive, su borrador. */
    public static function rowOf(CreativeBatch $batch, int $pieceId, ?int $fileId): ?CreativePieceCheck
    {
        if (!self::ready()) {
            return null;
        }

        return $fileId ? CreativePieceCheck::where('stored_file_id', $fileId)->whereNull('delivered_at')->first()
            : self::current([$pieceId], self::nextVersion($batch))->get($pieceId);
    }

    /**
     * Se entregó: los borradores de lo entregado quedan con su fecha y con lo que se eligió al final. Lo demás no se toca.
     *
     * @param array<int, array{kind: string, asked: array, points: array}> $checks la checklist de las piezas que la llevaban
     */
    public static function delivered(CreativeBatch $batch, int $version, array $rows, array $checks = [], ?User $actor = null): void
    {
        if (!self::ready()) {
            return;
        }
        $current = self::current(array_column($rows, 'piece_id'), $version);
        foreach ($rows as $r) {
            // Con archivo, la fila de ese archivo (no siempre es el último que subió); con Drive, el borrador de la pieza
            $row = $r['file_id'] ? CreativePieceCheck::where('stored_file_id', $r['file_id'])->whereNull('delivered_at')->first() : $current->get($r['piece_id']);
            $check = $checks[$r['piece_id']] ?? null;
            if ($check !== null) {
                // Si el borrador no se llegó a guardar, la checklist queda igual
                $row ??= new CreativePieceCheck(['creative_batch_piece_id' => $r['piece_id'], 'stored_file_id' => $r['file_id'], 'answers' => []]);
                $row->fill($check + ['editor_id' => $actor?->id]);
            }
            $row?->fill(['link' => $r['link'], 'version' => $version, 'delivered_at' => now(),
                'answers' => array_replace((array) $row->answers, ['style' => $r['style'], 'source' => $r['source'], 'reference_id' => $r['reference_id'], 'hook_reference_id' => $r['hook_reference_id'] ?? null,
                    'idea_why' => $r['idea_why'] ?? null, 'idea_reference_ids' => $r['idea_reference_ids'] ?? []])])->save();
            if ($check !== null) {
                PieceChecks::alert($row);
            }
            if ($row !== null) {
                PiecePurpose::start($row);
                PieceWinner::start($row);
            }
        }
    }

    /**
     * El borrador de cada encargo de quien mira: por pieza, su archivo y lo que eligió; y lo del encargo entero.
     *
     * @param Collection<int, CreativeBatch> $batches con sus piezas y sus entregas
     * @return array<int, array{pieces: array<int, array>, general: ?array}>
     */
    public static function of(Collection $batches, array $who): array
    {
        $mine = $batches->filter(fn (CreativeBatch $b) => EditorRules::can('deliver', $who, ['status' => $b->status, 'editor_id' => $b->editor_id, 'pending_by' => null]));
        if ($mine->isEmpty() || !self::ready()) {
            return [];
        }
        $all = CreativePieceCheck::whereIn('creative_batch_piece_id', $mine->flatMap(fn (CreativeBatch $b) => $b->pieces->pluck('id')))->whereNull('delivered_at')->get();
        $rows = $mine->mapWithKeys(fn (CreativeBatch $b) => [$b->id => self::latest($all->whereIn('creative_batch_piece_id', $b->pieces->pluck('id'))
            ->where('version', (int) $b->deliveries->max('version') + 1))]);
        $files = StoredFile::payloads($rows->flatMap(fn (Collection $r) => $r->pluck('stored_file_id'))->all());

        $checklist = PieceChecks::on();
        $watch = PieceWatch::of($rows->flatten(1)->filter(fn (CreativePieceCheck $c) => (int) $c->editor_id === (int) $who['id']));
        $uploaded = $checklist ? StoredFile::whereIn('id', array_keys($files))->pluck('created_at', 'id') : [];

        return $mine->mapWithKeys(function (CreativeBatch $b) use ($rows, $files, $who, $checklist, $uploaded, $watch) {
            $general = array_filter(array_intersect_key((array) $rows[$b->id]->get($b->pieces->first()?->id)?->answers, array_flip(self::BATCH_FIELDS)), fn ($v) => $v !== null);

            return [$b->id => [
                'pieces' => $rows[$b->id]->map(fn (CreativePieceCheck $c) => ['file' => $files[$c->stored_file_id] ?? null, 'link' => $c->link,
                    'style' => $c->answers['style'] ?? null, 'source' => $c->answers['source'] ?? null, 'reference_id' => $c->answers['reference_id'] ?? null,
                    'idea_why' => $c->answers['idea_why'] ?? null, 'idea_reference_ids' => $c->answers['idea_reference_ids'] ?? [],
                    'hook_reference_id' => $c->answers['hook_reference_id'] ?? null, 'watch' => $watch[$c->id] ?? null]
                    + ($checklist ? ['points' => (int) $c->editor_id === (int) $who['id'] ? PieceChecks::clean($c->points) : [],
                        'look' => PieceLook::on() && (int) $c->editor_id === (int) $who['id'] ? PieceLook::clean($c->only(['aida', 'seen_pct', 'seen_by_hand'])) : null,
                        // Subido antes de que existiera la checklist: se entrega sin ella
                        'before' => PieceChecks::before($c->stored_file_id ? $uploaded[$c->stored_file_id] ?? null : $c->created_at)] : []))->all(),
                'general' => $general ?: null,
            ]];
        })->all();
    }

    /** La versión que se está preparando: la que sigue a la última entregada. */
    private static function nextVersion(CreativeBatch $batch): int
    {
        return (int) $batch->deliveries()->max('version') + 1;
    }

    /** @return Collection<int, CreativePieceCheck> el borrador de ahora de cada pieza, por pieza */
    private static function current(array $pieceIds, int $version): Collection
    {
        return self::latest(CreativePieceCheck::whereIn('creative_batch_piece_id', $pieceIds)->where('version', $version)->whereNull('delivered_at')->get());
    }

    /** Si cambió el archivo hay más de una fila: vale la del último que empezó a subir (no la del último que terminó). */
    private static function latest(Collection $rows): Collection
    {
        return $rows->sortBy(fn (CreativePieceCheck $c) => [(int) $c->stored_file_id, $c->id])->keyBy('creative_batch_piece_id');
    }
}

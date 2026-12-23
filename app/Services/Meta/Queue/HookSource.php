<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\MetaCreative;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Files\FileStore;
use App\Services\Files\Uploads;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * De dónde salió el hook, y el video original que se varía (dueño, 22/12/2026, paso 12 de PLAN-CALIDAD-DE-CREATIVOS). En una variación de
 * hook el video sale del creativo que se varía, pero el hook nuevo sale de otra referencia: se dice cuál. Si el original no está en
 * el sistema (los de antes, en Drive), lo sube quien lo está editando, una sola vez.
 */
final class HookSource
{
    /** Las órdenes que piden un hook nuevo. */
    private const TESTS = ['hook', 'fatigue', 'winner_hook'];

    public static function ready(): bool
    {
        return SchemaMemo::has('creative_batch_pieces', 'hook_reference_id');
    }

    /** ¿Tiene que decir de dónde sacó el hook? En las demás se puede decir, si salió de otro video. */
    public static function asks(CreativeBatch $b, CreativeBatchPiece $p): bool
    {
        return self::ready() && $b->iteratesId() !== null && in_array($p->test, self::TESTS, true);
    }

    /** El original que alguien subió, por creativo. */
    public static function original(int $creativeId): ?int
    {
        return self::ready() ? StoredFile::where('kind', 'original')->where('meta_creative_id', $creativeId)->where('status', 'ready')->latest('id')->value('id') : null;
    }

    /** ¿Hay que subir el original antes de entregar? Solo en la primera entrega de una variación. */
    public static function needsOriginal(CreativeBatch $b, ?array $iteration): bool
    {
        return self::ready() && FileStore::on() && $b->iteratesId() !== null && $iteration !== null && $iteration['file'] === null
            && $b->original_missing_at === null && !$b->deliveries()->exists()
            // Un batch cargado no tiene entregas, pero sus piezas ya están hechas
            && !$b->pieces->contains(fn (CreativeBatchPiece $p) => $p->file_id !== null || $p->link !== null);
    }

    /** El enlace para subir el original: quien tiene un encargo que lo varía, o el líder. */
    public static function upload(MetaCreative $creative, User $actor, array $data): array
    {
        abort_unless(self::ready(), 404);
        $who = EditorWork::who($actor);
        $batch = CreativeBatch::where('kind', 'iteration')->where('reference_creative_id', $creative->id)->whereIn('status', ['approved', 'production', 'review'])
            ->when($who['role'] !== EditorRules::LEADER, fn ($q) => $q->where('editor_id', $actor->id))->first();
        if ($batch === null) {
            throw new HttpResponseException(response()->json(['status' => false, 'message' => 'El original lo sube quien tiene el encargo.'], 403));
        }

        return app(Uploads::class)->start(['kind' => 'original', 'name' => $data['name'], 'display' => 'Original ' . (EditorWork::referenceName($creative) ?? $creative->id),
            'product_id' => $batch->product_id, 'meta_creative_id' => $creative->id], (string) ($data['mime'] ?? ''), (int) $data['size'], $actor);
    }

    /** «No lo encuentro», con su porqué: el líder lo ve al revisar. */
    public static function missing(CreativeBatch $b, User $actor, string $reason): void
    {
        $b->forceFill(['original_missing_at' => now(), 'original_missing_by' => $actor->id, 'original_missing_reason' => $reason])->save();
    }
}

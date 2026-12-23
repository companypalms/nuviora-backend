<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
use Throwable;

/** El video que se varía, medido, para saber si quedó igual lo que tenía que quedar igual (paso 17 de PLAN-CALIDAD-DE-CREATIVOS). */
final class PieceOriginal
{
    /** @return ?array{part: ?string, prints: list<string>, close: ?float} null: no es una variación, o el original no está en el sistema */
    public static function of(CreativePieceCheck $check, PieceMeasurer $measurer): ?array
    {
        $b = CreativeBatch::with('pieces')->whereHas('pieces', fn ($q) => $q->whereKey($check->creative_batch_piece_id))->first();
        if ($b === null || !$b->iteratesId()) {
            return null;
        }
        $orders = array_column(EditorWork::withOrders([['id' => (int) $check->creative_batch_piece_id]], $b, EditorWork::angleName($b)), 'order', 'id');
        $part = $orders[$check->creative_batch_piece_id]['part'] ?? null;
        $original = in_array($part, ['hook', 'after_hook', 'middle', 'close'], true) ? EditorWork::iteration($b) : null;
        $file = isset($original['file']['id']) && $original['file']['type'] === 'video' ? StoredFile::find($original['file']['id']) : null;
        if ($file === null) {
            return null;
        }
        $known = CreativePieceCheck::where('stored_file_id', $file->id)->where('measure_status', 'done')->first();
        try {
            $prints = $known?->measures['prints'] ?? $measurer->with($file, fn (string $path) => $measurer->picture($path)['prints']);
        } catch (Throwable $e) {
            report($e); // sin el original se avisa lo demás

            return null;
        }

        return ['part' => $part, 'prints' => $prints, 'close' => $original['parts']['close'] ?? null];
    }
}

<?php

namespace App\Jobs;

use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Queue\PieceMeasurer;
use App\Services\Meta\Queue\PieceMeasures;
use App\Services\Meta\Queue\PieceOriginal;
use App\Services\Meta\Queue\PieceWatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mide un video recién subido (PieceMeasurer) y guarda sus avisos (PieceWatch). En su propia fila, de a uno: nadie espera por esto, y si
 * falla, se entrega igual.
 */
class MeasurePieceFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $checkId)
    {
    }

    public function handle(PieceMeasurer $measurer): void
    {
        $check = CreativePieceCheck::find($this->checkId);
        $file = $check ? StoredFile::where('status', 'ready')->find($check->stored_file_id) : null;
        if ($file === null || $check->measure_status !== 'pending') {
            return;
        }
        PieceMeasurer::sweep();
        if ($file->size > PieceMeasurer::MAX_BYTES) {
            $this->finish($check, 'skipped', ['skip' => 'big']);
            PieceWatch::review($check->fresh()); // la IA tampoco lo mira, pero lo cierra: nadie se queda esperando

            return;
        }
        $measurer->with($file, function (string $path) use ($check, $measurer) {
            $hash = hash_file('sha256', $path);
            $same = CreativePieceCheck::where('creative_batch_piece_id', $check->creative_batch_piece_id)->where('id', '!=', $check->id)->where('file_hash', $hash)->where('measure_status', 'done')->latest('id')->first();
            if ($same !== null) {
                // El mismo archivo subido otra vez: lo que ya se sabía de él
                $this->finish($check, 'done', (array) $same->measures, $hash);
                foreach (CreativePieceAlert::where('check_id', $same->id)->where('origin', 'measured')->get() as $a) {
                    $a->replicate(['verdict', 'verdict_by', 'verdict_at'])->fill(['check_id' => $check->id])->save();
                }

                return;
            }
            $m = $measurer->measure($path);
            $this->finish($check, isset($m['skip']) ? 'skipped' : 'done', $m, $hash);
            if (!isset($m['skip'])) {
                $s = (new DecisionSettings())->get();
                $found = PieceMeasures::alerts($m, ['shot' => $s['piece_shot_max'], 'gap' => $s['piece_gap_max']], PieceOriginal::of($check, $measurer));
                PieceWatch::record($check, array_map(fn (array $f) => array_replace($f, ['data' => $f['data'] + match ($f['code']) {
                    'toma_larga' => ['max' => $s['piece_shot_max']], 'hueco_voz' => ['max' => $s['piece_gap_max']], default => [],
                }]), $found), 'measured');
            }
        });
        PieceWatch::review($check->fresh());
    }

    private function finish(CreativePieceCheck $check, string $status, array $measures, ?string $hash = null): void
    {
        $check->forceFill(['measure_status' => $status, 'measures' => $measures, 'measured_at' => now()] + ($hash ? ['file_hash' => $hash] : []))->save();
    }

    public function failed(?Throwable $e): void
    {
        Log::warning("Medir el video de la revisión {$this->checkId} falló: " . $e?->getMessage());
        $check = CreativePieceCheck::find($this->checkId);
        if ($check?->measure_status === 'pending') {
            $check->forceFill(['measure_status' => 'failed', 'measured_at' => now()])->save();
        }
        if ($check !== null) {
            PieceWatch::review($check);
        }
    }
}

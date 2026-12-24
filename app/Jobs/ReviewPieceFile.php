<?php

namespace App\Jobs;

use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
use App\Services\Meta\Queue\PieceFunnel;
use App\Services\Meta\Queue\PieceMeasurer;
use App\Services\Meta\Queue\PieceReviewer;
use App\Services\Meta\Queue\PieceStage;
use App\Services\Meta\Queue\PieceWatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** La IA mira un archivo recién subido (PieceReviewer) y guarda sus avisos (PieceWatch). Si falla o llegó al tope, se entrega igual. */
class ReviewPieceFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 420;

    public function __construct(public int $checkId)
    {
    }

    public function handle(PieceMeasurer $measurer): void
    {
        $check = CreativePieceCheck::find($this->checkId);
        $file = $check ? StoredFile::where('status', 'ready')->find($check->stored_file_id) : null;
        if ($file === null || $check->ai_status !== 'pending') {
            return;
        }
        // Lo apagaron mientras esperaba, el archivo es muy grande, o ya se llegó a un tope
        $why = !PieceReviewer::on() ? 'off' : ($file->size > PieceMeasurer::MAX_BYTES || $check->measure_status === 'skipped' ? 'long' : PieceReviewer::limit($check));
        if ($why !== null) {
            $this->finish($check, 'skipped', ['why' => $why]);

            return;
        }
        PieceMeasurer::sweep();
        $reviewer = new PieceReviewer($measurer);
        $reviewer->keep = true;
        // Lo gastado se anota en cada llamada: si se corta a la mitad, igual cuenta para el tope del mes
        $reviewer->onSpent = fn (array $usage) => $check->forceFill(['ai_usage' => $usage, 'ai_at' => now()])->save();
        try {
            $measurer->with($file, function (string $path) use ($check, $reviewer) {
                $hash = $check->file_hash ?? hash_file('sha256', $path);
                $check->forceFill(['file_hash' => $hash])->save();
                $same = CreativePieceCheck::where('creative_batch_piece_id', $check->creative_batch_piece_id)->where('id', '!=', $check->id)->where('file_hash', $hash)->where('ai_status', 'done')->latest('id')->first();
                if ($same !== null) {
                    PieceStage::copy($same, $check);
                    $this->finish($check, 'done', ['same' => $same->id]);
                    foreach (CreativePieceAlert::where('check_id', $same->id)->where('origin', 'ai')->get() as $a) {
                        $a->replicate(['verdict', 'verdict_by', 'verdict_at'])->fill(['check_id' => $check->id])->save();
                    }
                    PieceFunnel::seen($check);

                    return;
                }
                $found = $reviewer->review($check, $path);
                PieceStage::save($check, $reviewer->stage); // antes de decir que terminó: quien pregunta ya lo encuentra
                $this->finish($check, 'done', $reviewer->usage);
                PieceWatch::record($check, $found, 'ai');
                PieceFunnel::seen($check);
            });
        } catch (Throwable $e) {
            Log::warning("La IA no pudo mirar la revisión {$this->checkId}: " . $e->getMessage());
            // Lo que ya se gastó cuenta para el tope
            $this->finish($check, 'failed', $reviewer->usage + ['why' => 'error']);
        }
    }

    private function finish(CreativePieceCheck $check, string $status, array $usage): void
    {
        $check->forceFill(['ai_status' => $status, 'ai_usage' => $usage, 'ai_at' => now()])->save();
    }

    /** Se cortó por tiempo. */
    public function failed(?Throwable $e): void
    {
        $check = CreativePieceCheck::find($this->checkId);
        if ($check?->ai_status === 'pending') {
            $this->finish($check, 'failed', ['why' => 'time'] + (array) $check->ai_usage);
        }
    }
}

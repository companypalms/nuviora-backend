<?php

namespace App\Jobs;

use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
use App\Services\Meta\Queue\PieceMeasurer;
use App\Services\Meta\Queue\PieceWinner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Mide una sola vez el ganador que se copia (PieceWinner), y quita los avisos de lo que él también tiene. Si falla, los avisos se quedan. */
class MeasureWinner implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $checkId, public int $fileId)
    {
    }

    public function handle(PieceMeasurer $measurer): void
    {
        $file = StoredFile::where('status', 'ready')->find($this->fileId);
        if ($file !== null && PieceWinner::measured($file->id) === null) {
            PieceMeasurer::sweep();
            PieceWinner::keep($file->id, $measurer->with($file, fn (string $path) => $measurer->measure($path)));
        }
        if ($check = CreativePieceCheck::find($this->checkId)) {
            PieceWinner::apply($check);
        }
    }
}

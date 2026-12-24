<?php

namespace App\Jobs;

use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
use App\Services\Meta\Queue\PieceMeasurer;
use App\Services\Meta\Queue\PiecePurpose;
use App\Services\Meta\Queue\PieceWatch;
use App\Services\Meta\Queue\PieceWinner;
use App\Services\Meta\Queue\PurposeReviewer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** La IA comprueba si un archivo cumple lo que pedía su batch (PiecePurpose). Si falla o llegó al tope, se entrega y se revisa igual. */
class JudgePiecePurpose implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 420;

    /** @param string $token con qué se iba a comparar: si ya cambió, le toca a otro trabajo */
    public function __construct(public int $checkId, public string $token)
    {
    }

    public function handle(PieceMeasurer $measurer): void
    {
        $check = $this->mine();
        if ($check === null) {
            return;
        }
        $file = StoredFile::where('status', 'ready')->find($check->stored_file_id);
        $why = !PiecePurpose::on() || $file === null ? 'off' : ($file->size > PieceMeasurer::MAX_BYTES ? 'long' : PiecePurpose::limit($check));
        if ($why !== null) {
            $this->finish($check, 'skipped', ['why' => $why]);

            return;
        }
        PieceMeasurer::sweep();
        $spent = (array) $check->ai_purpose_usage;
        $before = (float) ($spent['usd'] ?? 0);
        $runs = (int) ($spent['runs'] ?? 0) + 1;
        $reviewer = new PurposeReviewer($measurer);
        $reviewer->keep = true;
        // Lo gastado se anota en cada llamada: si se corta a la mitad, igual cuenta para el tope del mes
        $reviewer->onSpent = fn (array $u) => $check->forceFill(['ai_purpose_usage' => ['usd' => round($before + $u['usd'], 5), 'runs' => $runs, 'calls' => $u['calls']], 'ai_purpose_at' => now()])->save();
        try {
            $measurer->with($file, function (string $path) use ($check, $reviewer) {
                $check->forceFill(['file_hash' => $check->file_hash ?? hash_file('sha256', $path)])->save();
                if ($same = PiecePurpose::same($check, $this->token)) {
                    $check->forceFill($same->only(['ai_purpose', 'ai_purpose_answer', 'ai_purpose_answer_by', 'ai_purpose_answer_at']))->save();
                    $this->finish($check, 'done', array_diff_key((array) $same->ai_purpose_data, ['with' => 1]));
                    foreach (CreativePieceAlert::where('check_id', $same->id)->whereIn('origin', [PiecePurpose::ORIGIN, PiecePurpose::COMPARE])->get() as $a) {
                        $a->replicate(['verdict', 'verdict_by', 'verdict_at'])->fill(['check_id' => $check->id])->save();
                    }

                    return;
                }
                $b = PiecePurpose::batch($check);
                $plan = $b ? PiecePurpose::plan($b, $check) : null;
                if ($plan === null) {
                    $this->finish($check, 'skipped', ['why' => 'off']);

                    return;
                }
                $seen = $reviewer->judge($b, $check, $path, $plan);
                // Mientras miraba, eligió otra referencia: eso ya no vale
                if ($this->mine() === null) {
                    return;
                }
                $check->forceFill(['ai_purpose' => $seen['value']]);
                $this->finish($check, 'done', ['points' => $seen['points'], 'whys' => $seen['why']]);
                CreativePieceAlert::where('check_id', $check->id)->whereIn('origin', [PiecePurpose::ORIGIN, PiecePurpose::COMPARE])->whereNull('verdict')->whereNull('editor_answer')->delete(); // lo de la vuelta anterior de este mismo archivo
                PieceWatch::record($check, PiecePurpose::alert($seen), PiecePurpose::ORIGIN);
                PieceWatch::record($check, $seen['details'], PiecePurpose::COMPARE);
                PieceWinner::start($check); // ya se sabe si la referencia lleva subtítulos
            });
        } catch (Throwable $e) {
            Log::warning("La IA no pudo comprobar el propósito de la revisión {$this->checkId}: " . $e->getMessage());
            if ($this->mine() !== null) {
                $this->finish($check, 'failed', ['why' => 'error']);
            }
        }
    }

    /** La fila, si todavía le toca a este trabajo. */
    private function mine(): ?CreativePieceCheck
    {
        $check = CreativePieceCheck::find($this->checkId);

        return $check?->ai_purpose_status === 'pending' && ($check->ai_purpose_data['with'] ?? null) === $this->token ? $check : null;
    }

    private function finish(CreativePieceCheck $check, string $status, array $data): void
    {
        $check->forceFill(['ai_purpose_status' => $status, 'ai_purpose_data' => ['with' => $this->token] + $data, 'ai_purpose_at' => now()])->save();
    }

    /** Se cortó por tiempo. */
    public function failed(?Throwable $e): void
    {
        if ($check = $this->mine()) {
            $this->finish($check, 'failed', ['why' => 'time']);
        }
    }
}

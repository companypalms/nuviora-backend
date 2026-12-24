<?php

namespace App\Console\Commands;

use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
use App\Services\Meta\Queue\PieceFunnel;
use App\Services\Meta\Queue\PieceMeasurer;
use App\Services\Meta\Queue\PieceReviewer;
use App\Services\Meta\Queue\PieceStage;
use Illuminate\Console\Command;
use Throwable;

/**
 * Prueba si la IA distingue TOFU, MOFU y BOFU con creativos ya entregados, antes de encenderlo (dueño, 24/12/2026). No guarda ni avisa nada:
 * solo muestra lo que contestó y cuánto costó. Cada archivo gasta en OpenAI.
 */
class TryPieceStage extends Command
{
    protected $signature = 'creativos:probar-etapa {codigos?* : C0161 C0162…; sin decirlo, los últimos entregados} {--limite=6 : cuántos, como mucho 20}';

    protected $description = 'Muestra qué etapa (TOFU, MOFU o BOFU) ve la IA en creativos ya entregados. No guarda nada; gasta en OpenAI.';

    public function handle(PieceMeasurer $measurer): int
    {
        if ($problem = PieceStage::ready() ? PieceReviewer::problem() : 'Falta la migración de esta versión.') {
            $this->error($problem);

            return self::FAILURE;
        }
        $month = PieceReviewer::month();
        if ($month['usd'] >= $month['max']) {
            $this->error('Ya se llegó al tope de este mes.');

            return self::FAILURE;
        }
        $numbers = array_filter(array_map(fn ($c) => (int) preg_replace('/\D/', '', (string) $c), $this->argument('codigos')));
        $limit = max(1, min(20, (int) $this->option('limite')));
        $pieces = CreativeBatchPiece::whereNotNull('file_id')->when($numbers, fn ($q) => $q->whereIn('number', $numbers))->orderByDesc('file_id')->limit($limit)->get();
        $total = 0.0;
        foreach ($pieces as $p) {
            $file = StoredFile::where('status', 'ready')->find($p->file_id);
            $kind = $file ? \App\Services\Files\StoredFileRules::type($file->mime) : null;
            if ($file === null || !in_array($kind, ['video', 'image'], true) || $file->size > PieceMeasurer::MAX_BYTES) {
                $this->line("{$p->code()} · no se puede mirar su archivo");

                continue;
            }
            $check = CreativePieceCheck::where('stored_file_id', $file->id)->latest('id')->first();
            $before = $check?->ai_status === 'done' ? (float) ($check->ai_usage['usd'] ?? 0) : 0.0;
            $reviewer = new PieceReviewer($measurer);
            try {
                $try = new CreativePieceCheck(['creative_batch_piece_id' => $p->id, 'stored_file_id' => $file->id, 'kind' => $kind, 'answers' => $check?->answers]);
                $measurer->with($file, fn (string $path) => $reviewer->review($try, $path, true));
                $s = $reviewer->stage;
                $this->line("{$p->code()} · dijeron " . (PieceFunnel::STAGES[$p->funnel][0] ?? 'nada') . ' · la IA ve ' . ($s ? PieceFunnel::STAGES[$s['stage']][0] . ($s['from'] !== null ? " ({$s['from']} s)" : '') . ": {$s['evidence']}" : 'que no está segura'));
            } catch (Throwable $e) {
                $this->line("{$p->code()} · no se pudo: " . mb_substr($e->getMessage(), 0, 160));
            }
            $total += $reviewer->usage['usd'];
            $this->line(sprintf('        costó $%.4f%s', $reviewer->usage['usd'], $before > 0 ? sprintf(' (sin esto había costado $%.4f)', $before) : ''));
        }
        $this->info($pieces->count() . sprintf(' archivos · $%.4f en total. No se guardó nada.', $total));

        return self::SUCCESS;
    }
}

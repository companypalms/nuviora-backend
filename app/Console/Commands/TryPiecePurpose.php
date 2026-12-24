<?php

namespace App\Console\Commands;

use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
use App\Services\Files\StoredFileRules;
use App\Services\Meta\Queue\PieceAlertCatalog;
use App\Services\Meta\Queue\PieceMeasurer;
use App\Services\Meta\Queue\PiecePurpose;
use App\Services\Meta\Queue\PieceReviewer;
use App\Services\Meta\Queue\PurposeReviewer;
use Illuminate\Console\Command;
use Throwable;

/**
 * Prueba si la IA sabe decir si un creativo cumple lo que pedía su batch, con creativos ya entregados, antes de encenderlo (dueño, 24/12/2026).
 * No guarda ni avisa nada: solo muestra lo que contestó y cuánto costó. Cada archivo gasta en OpenAI.
 */
class TryPiecePurpose extends Command
{
    protected $signature = 'creativos:probar-proposito {codigos?* : C0161 C0162…; sin decirlo, los últimos entregados} {--limite=6 : cuántos, como mucho 20}';

    protected $description = 'Muestra si la IA ve que cada creativo cumple lo que pedía su batch. No guarda nada; gasta en OpenAI.';

    private const SAYS = ['yes' => 'CUMPLE', 'no' => 'NO CUMPLE', 'unknown' => 'NO SE PUDO SABER'];

    public function handle(PieceMeasurer $measurer): int
    {
        if ($problem = PiecePurpose::ready() ? PieceReviewer::problem() : 'Falta la migración de esta versión.') {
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
        $reviewer = new PurposeReviewer($measurer); // el mismo para todos: una referencia repetida se lee una vez
        foreach ($pieces as $p) {
            $file = StoredFile::where('status', 'ready')->find($p->file_id);
            $kind = $file ? StoredFileRules::type($file->mime) : null;
            if ($file === null || !in_array($kind, ['video', 'image'], true) || $file->size > PieceMeasurer::MAX_BYTES) {
                $this->line("{$p->code()} · no se puede mirar su archivo");

                continue;
            }
            $check = CreativePieceCheck::where('stored_file_id', $file->id)->latest('id')->first();
            // Sin fila propia: se mira una copia, para no escribir en la de verdad
            $try = new CreativePieceCheck(['creative_batch_piece_id' => $p->id, 'stored_file_id' => $file->id, 'kind' => $kind,
                'answers' => $check?->answers ?? ['source' => $p->source, 'reference_id' => $p->source_reference_id]]);
            $b = PiecePurpose::batch($try);
            $plan = $b ? PiecePurpose::plan($b, $try) : null;
            if ($plan === null || $plan['points'] === []) {
                $this->line("{$p->code()} · no se le pidió nada que comprobar");

                continue;
            }
            $before = $reviewer->usage['usd'];
            try {
                $r = $measurer->with($file, fn (string $path) => $reviewer->judge($b, $try, $path, $plan));
                $this->line("{$p->code()} · {$plan['title']} · " . self::SAYS[$r['value']] . ($r['why'] ? ' · ' . implode(' ', $r['why']) : ''));
                foreach ($r['points'] as $x) {
                    $this->line('        ' . ($x['ok'] === null ? '¿?' : ($x['ok'] ? 'sí' : 'NO')) . " · {$x['text']}" . ($x['from'] !== null ? " ({$x['from']} s)" : '') . ($x['evidence'] !== '' ? ": {$x['evidence']}" : ''));
                }
                foreach ($r['details'] as $x) {
                    $this->line('        además · ' . PieceAlertCatalog::text($x['code'], $x['data']) . (($x['evidence'] ?? '') !== '' ? ": {$x['evidence']}" : ''));
                }
            } catch (Throwable $e) {
                $this->line("{$p->code()} · no se pudo: " . mb_substr($e->getMessage(), 0, 160));
            }
            $this->line(sprintf('        costó $%.4f', $reviewer->usage['usd'] - $before));
        }
        $this->info($pieces->count() . sprintf(' archivos · $%.4f en total. No se guardó nada.', $reviewer->usage['usd']));

        return self::SUCCESS;
    }
}

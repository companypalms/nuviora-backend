<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceCheck;
use App\Models\User;
use App\Services\Meta\Decisions\DecisionSettings;

/**
 * Lo que ve la IA de cada archivo: si es TOFU, MOFU o BOFU (dueño, 24/12/2026: "necesito que la IA pueda determinar si el contenido es tofu,
 * mofu o bofu"). Sale de la misma mirada de PieceReviewer. Qué se hace con eso (la alarma y las respuestas), en PieceFunnel.
 */
final class PieceStage
{
    /** Con menos seguridad que esto, vale lo que dijo quien la hace. */
    private const SURE = 0.7;

    /** Lo que se le pregunta a la IA. Cerrar con «paga al recibir» no la hace BOFU: casi todos los anuncios cierran así. */
    public const QUESTION = <<<'T'
¿PARA QUIÉN ES ESTE ANUNCIO? Contéstalo en "stage".
Decide por a quién le habla el anuncio completo: sobre todo cómo empieza y de qué trata la mayor parte. No decidas por cómo termina.
tofu: le habla a quien todavía no conoce el problema ni el producto. Lo atrapa con un dolor, una situación o una curiosidad en la que se reconoce.
mofu: le habla a quien conoce el problema y busca cómo resolverlo. La mayor parte muestra el producto como solución: cómo se usa, cómo funciona, en qué se diferencia o qué le pasó a quien lo usó.
bofu: le habla a quien ya conoce el producto y le falta decidirse. Casi todo es la oferta, el envío, el pago, la garantía, las dudas de último momento o volver por lo que dejó, y casi no explica el problema ni el producto.
Casi todos los anuncios terminan con «pide el tuyo y paga al recibir» o con una oferta corta: eso solo NO lo hace bofu.
En "value" pon una de las tres, o null si no se puede saber. En "sure", qué tan seguro estás (de 0 a 1). En "from" y "to", los segundos que mejor lo muestran. En "evidence", qué se dice o se ve ahí, en una línea y con las palabras del anuncio, sin escribir ningún precio ni monto.
T;

    public static function ready(): bool
    {
        return SchemaMemo::has('creative_batch_pieces', 'bofu_check_id');
    }

    /** ¿Se le pregunta a la IA? Además tiene que estar encendida la IA que mira los creativos. */
    public static function on(): bool
    {
        return self::ready() && (new DecisionSettings())->get()['piece_ai_stage'];
    }

    /** Lo que contestó la IA, comprobado; null si no está segura. @return array{stage: string, from: ?float, to: ?float, evidence: string}|null */
    public static function clean(mixed $answer, float $seconds): ?array
    {
        $a = is_array($answer) ? $answer : [];
        if (!isset(PieceFunnel::STAGES[(string) ($a['value'] ?? '')]) || (float) ($a['sure'] ?? 0) < self::SURE) {
            return null;
        }
        $from = (float) ($a['from'] ?? 0);
        $seen = trim((string) ($a['evidence'] ?? ''));
        $where = $seconds > 0 && $from >= 0 && $from < $seconds; // un segundo que no existe no se guarda

        return ['stage' => $a['value'], 'from' => $where ? round($from, 1) : null, 'to' => $where ? round(max($from, min((float) ($a['to'] ?? $from), $seconds)), 1) : null,
            // Lo lee el líder, que no ve precios
            'evidence' => $seen === '' ? '' : mb_substr(QueueRules::withoutPrices($seen) ?? 'Ahí se habla del precio', 0, 300)];
    }

    /** @param array{stage: string, from: ?float, to: ?float, evidence: string}|null $seen */
    public static function save(CreativePieceCheck $check, ?array $seen): void
    {
        if (self::ready()) {
            $check->forceFill(['ai_stage' => $seen['stage'] ?? null, 'ai_stage_data' => $seen ? array_diff_key($seen, ['stage' => 1]) : null])->save();
        }
    }

    /** El mismo archivo, subido otra vez: vale lo que ya se vio y lo que ya contestó el líder. */
    public static function copy(CreativePieceCheck $from, CreativePieceCheck $to): void
    {
        if (self::ready()) {
            $to->forceFill($from->only(['ai_stage', 'ai_stage_data', 'ai_stage_answer', 'ai_stage_by', 'ai_stage_at']))->save();
        }
    }

    /** Otro archivo de la misma pieza: si el líder ya dijo que la IA se equivocaba al verla BOFU, no se le pregunta otra vez. */
    public static function inherit(CreativePieceCheck $check): void
    {
        $last = $check->ai_stage_answer === null ? CreativePieceCheck::where('creative_batch_piece_id', $check->creative_batch_piece_id)->where('id', '<', $check->id)->whereNotNull('ai_stage_answer')->latest('id')->first() : null;
        if ($last?->ai_stage_answer === 'wrong') {
            $check->forceFill($last->only(['ai_stage_answer', 'ai_stage_by', 'ai_stage_at']))->save();
        }
    }

    /** Lo que vio en el archivo que hoy tiene la pieza (o en ese); null si no lo miró o no está segura. */
    public static function of(CreativeBatch $b, CreativeBatchPiece $p, ?int $fileId = null): ?CreativePieceCheck
    {
        if (!self::ready()) {
            return null;
        }
        $fileId ??= $b->status === 'review' ? (int) $p->file_id : null;
        $check = CreativePieceCheck::where('creative_batch_piece_id', $p->id)->whereNotNull('stored_file_id')->when($fileId !== null, fn ($q) => $q->where('stored_file_id', $fileId))
            ->orderByDesc('stored_file_id')->orderByDesc('id')->first();

        return $check?->ai_stage !== null ? $check : null;
    }

    /** Lo que dijo el líder de una BOFU que vio la IA: yes (la acepta), no (que la cambien) o wrong (la IA se equivocó). */
    public static function answer(CreativePieceCheck $check, string $answer, User $by): void
    {
        $check->forceFill(['ai_stage_answer' => $answer, 'ai_stage_by' => $by->id, 'ai_stage_at' => now()])->save();
    }

    /** Para el líder y el dueño. @return array{stage: string, from: ?float, to: ?float, evidence: ?string, answer: ?string}|null */
    public static function show(?CreativePieceCheck $c): ?array
    {
        return $c?->ai_stage === null ? null : ['stage' => $c->ai_stage, 'from' => $c->ai_stage_data['from'] ?? null, 'to' => $c->ai_stage_data['to'] ?? null,
            'evidence' => ($c->ai_stage_data['evidence'] ?? '') ?: null, 'answer' => $c->ai_stage_answer];
    }

    /** Cuántas veces acertó al ver una BOFU, según el líder. @return array{hits: int, wrong: int} */
    public static function stats(): array
    {
        $by = self::ready() ? CreativePieceCheck::whereNotNull('ai_stage_answer')->selectRaw('ai_stage_answer as a, count(distinct creative_batch_piece_id) as n')->groupBy('ai_stage_answer')->pluck('n', 'a') : collect();

        return ['hits' => (int) ($by['yes'] ?? 0) + (int) ($by['no'] ?? 0), 'wrong' => (int) ($by['wrong'] ?? 0)];
    }
}

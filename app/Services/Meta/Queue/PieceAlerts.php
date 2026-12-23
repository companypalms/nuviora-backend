<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativePieceAlert;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Lo que se decide de cada aviso al revisar (dueño, 22/12/2026, paso 7 de PLAN-CALIDAD-DE-CREATIVOS). El líder no aprueba con algo
 * grave sin decidir, ni con un «Que lo corrija». Al dueño no se le exige: él ve lo grave y decide lo que quiera.
 */
final class PieceAlerts
{
    public const VERDICTS = ['keep' => 'Se queda así', 'fix' => 'Que lo corrija', 'ai_wrong' => 'La IA se equivocó'];

    /** Están las columnas (si el código llega antes que su migración, se revisa como antes). */
    public static function ready(): bool
    {
        return PieceChecks::ready() && Schema::hasColumn('creative_piece_alerts', 'verdict');
    }

    /**
     * Guarda lo que decidió y devuelve lo que no cumple con lo que pidió corregir: un «Que lo corrija» es una falla de ese punto.
     *
     * @param list<array> $pieces las piezas de la entrega
     * @param ?list<array{alert_id: int, verdict: string}> $given null: una página sin recargar
     * @param list<array> $rows PieceFailures::parse
     * @return list<array>
     */
    public static function decide(CreativeBatch $b, array $pieces, User $actor, bool $approve, ?array $given, array $rows, array $files, ?string $angleName): array
    {
        if (!self::ready()) {
            return $rows;
        }
        $of = PieceChecks::alertsOf($b);
        $alerts = [];
        foreach ($pieces as $p) {
            foreach ($of($p) as $a) {
                $alerts[$a['id']] = $a + ['piece_id' => (int) $p['piece_id'], 'code' => (string) ($p['code'] ?? 'Pieza')];
            }
        }
        $new = [];
        foreach ($given ?? [] as $i => $g) {
            $a = $alerts[(int) ($g['alert_id'] ?? 0)] ?? null;
            $verdict = $g['verdict'] ?? null;
            if ($a === null || !isset(self::VERDICTS[$verdict]) || ($verdict === 'ai_wrong' && $a['origin'] === 'self')) {
                throw ValidationException::withMessages(["verdicts.{$i}" => 'Algo de este encargo cambió: ciérralo y vuelve a abrirlo.']);
            }
            $new[$a['id']] = $verdict;
        }
        $touched = array_fill_keys(array_map(fn (array $r) => $r['piece_id'] . ':' . $r['point'], $rows), true);
        if (!$approve) {
            // Tocó ese punto en la lista: es lo mismo que «Que lo corrija»
            foreach ($alerts as $id => $a) {
                if (isset($touched[$a['piece_id'] . ':' . $a['point']])) {
                    $new[$id] = 'fix';
                }
            }
        }
        $final = array_map(fn (array $a) => $new[$a['id']] ?? $a['verdict'], $alerts);
        if ($approve && EditorWork::who($actor)['role'] === EditorRules::LEADER) {
            foreach ($alerts as $id => $a) {
                if ($a['grave'] && $final[$id] === null) {
                    throw ValidationException::withMessages(['verdicts' => "{$a['code']}: antes de aprobar, di qué se hace con «{$a['label']}»." . ($given === null ? ' Recarga la página para ver los botones.' : '')]);
                }
                if ($final[$id] === 'fix') {
                    throw ValidationException::withMessages(['verdicts' => "{$a['code']}: dijiste «Que lo corrija» en «{$a['label']}». Devuélvelo, o cambia esa respuesta."]);
                }
            }
        }
        foreach ($new as $id => $verdict) {
            if ($alerts[$id]['verdict'] !== $verdict) {
                CreativePieceAlert::whereKey($id)->update(['verdict' => $verdict, 'verdict_by' => $actor->id, 'verdict_at' => now()]);
            }
        }
        if ($approve) {
            return $rows;
        }
        $asked = array_filter($alerts, fn (array $a) => ($new[$a['id']] ?? null) === 'fix' && !isset($touched[$a['piece_id'] . ':' . $a['point']]));

        // Dos avisos del mismo punto en la misma pieza son una sola falla, con los segundos de los dos
        $byPoint = collect($asked)->groupBy(fn (array $a) => $a['piece_id'] . ':' . $a['point'])->map(fn ($g) => $g[0] + ['at' => $g->flatMap(fn (array $a) => $a['spans'] ?? [])->all()])->values();

        return [...$rows, ...$byPoint->map(fn (array $a) => PieceFailures::fromPoint($b, $pieces, $files, $angleName, $a['piece_id'], $a['point'], $a['text'] ?? $a['label'], $a['at']))->all()];
    }
}

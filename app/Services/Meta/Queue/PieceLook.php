<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativePieceCheck;

/**
 * La última mirada (dueño, 22/12/2026, paso 10 de PLAN-CALIDAD-DE-CREATIVOS): el editor ve su video completo y con sonido, y mientras
 * corre marca dónde empieza el interés, el deseo y el llamado a comprar. La atención siempre empieza en 0:00. «No tiene esta parte»
 * también es una respuesta, con su porqué: le sale al líder como algo grave. Solo en video. Reemplaza los dos puntos que antes se
 * marcaban a mano (las partes de AIDA y haberlo visto completo).
 */
final class PieceLook
{
    /** En el orden en que van en el video. */
    public const PARTS = ['interes' => 'el interés', 'deseo' => 'el deseo', 'llamado' => 'el llamado a comprar'];

    /** Los puntos de la checklist que ya no se marcan a mano. */
    public const REPLACES = ['aida', PieceCatalog::SEEN];

    /** Más corto que en los demás puntos: las tres partes van juntas en un solo aviso, que guarda hasta 500 letras. */
    public const REASON_MAX = 140;

    public static function on(): bool
    {
        return PieceChecks::ready() && SchemaMemo::has('creative_piece_checks', 'aida');
    }

    /**
     * Lo marcado, limpio. "total": cuánto dura el video (para la barra).
     *
     * @return array{aida: array, seen_pct: int, seen_by_hand: bool}
     */
    public static function clean(mixed $look): array
    {
        $look = is_array($look) ? $look : [];
        $aida = [];
        foreach (array_keys(self::PARTS) as $key) {
            $p = $look['aida'][$key] ?? null;
            if (is_array($p) && ($p['none'] ?? false)) {
                $aida[$key] = ['none' => true, 'reason' => mb_substr(trim((string) ($p['reason'] ?? '')), 0, self::REASON_MAX)];
            } elseif (is_array($p) && is_numeric($p['at'] ?? null) && $p['at'] > 0) {
                $aida[$key] = ['at' => round(min(36000, (float) $p['at']), 1)];
            }
        }
        if ($aida !== [] && is_numeric($look['aida']['total'] ?? null) && $look['aida']['total'] > 0) {
            $aida['total'] = round(min(36000, (float) $look['aida']['total']), 1);
        }

        return ['aida' => $aida, 'seen_pct' => (int) min(100, max(0, (int) ($look['seen_pct'] ?? 0))), 'seen_by_hand' => (bool) ($look['seen_by_hand'] ?? false)];
    }

    /** Lo que falta, para decírselo a quien entrega; null si está completa. */
    public static function problem(array $look): ?string
    {
        if (!$look['seen_by_hand'] && $look['seen_pct'] < PieceViews::MIN) {
            return 'falta verlo completo, con sonido.' . ($look['aida'] === [] && $look['seen_pct'] === 0 ? ' Si no te aparece, recarga la página: lo que subiste sigue ahí.' : '');
        }
        $last = 0.0;
        foreach (self::PARTS as $key => $name) {
            $p = $look['aida'][$key] ?? null;
            if ($p === null) {
                return "falta marcar dónde empieza {$name}, o decir que no lo tiene.";
            }
            if ($p['none'] ?? false) {
                if (mb_strlen($p['reason']) < PieceChecks::REASON_MIN) {
                    return "cuenta por qué no tiene {$name} (" . PieceChecks::REASON_MIN . ' letras o más).';
                }
                continue;
            }
            if ($p['at'] <= $last) {
                return "{$name} tiene que empezar después de la parte anterior. Márcalo otra vez.";
            }
            $last = $p['at'];
        }

        return null;
    }

    /** Las partes que dijo que no tiene, con su porqué: es un solo aviso, de los graves. */
    public static function missing(mixed $aida): ?string
    {
        $aida = is_array($aida) ? $aida : [];
        $out = [];
        foreach (self::PARTS as $key => $name) {
            if ($aida[$key]['none'] ?? false) {
                $out[] = "No tiene {$name}: " . ($aida[$key]['reason'] ?? '');
            }
        }

        return $out ? implode("\n", $out) : null;
    }

    /** Lo que había dicho de las partes, como en los demás puntos. */
    public static function said(CreativePieceCheck $check): ?string
    {
        return self::on() && $check->aida ? (self::missing($check->aida) === null ? 'ok' : 'note') : null;
    }

    /**
     * Dónde empieza cada parte de un archivo entregado, para saltar ahí y para saber cuál es «el medio» y «el cierre» de ese video.
     *
     * @return array{parts: list<array{key: string, label: string, at: float}>, close: ?float, total: ?float, by_hand: bool}|null
     */
    public static function present(?CreativePieceCheck $check): ?array
    {
        if ($check === null || !self::on() || !$check->aida) {
            return null;
        }
        $labels = ['interes' => 'Interés', 'deseo' => 'Deseo', 'llamado' => 'Llamado a comprar'];
        $parts = [['key' => 'atencion', 'label' => 'Atención', 'at' => 0.0]];
        foreach ($labels as $key => $label) {
            if (isset($check->aida[$key]['at'])) {
                $parts[] = ['key' => $key, 'label' => $label, 'at' => (float) $check->aida[$key]['at']];
            }
        }

        return ['parts' => $parts, 'close' => isset($check->aida['llamado']['at']) ? (float) $check->aida['llamado']['at'] : null,
            'total' => isset($check->aida['total']) ? (float) $check->aida['total'] : null, 'by_hand' => (bool) $check->seen_by_hand];
    }

    /** @return callable(array): ?array de una pieza de una entrega */
    public static function of(CreativeBatch $b): callable
    {
        if (!self::on()) {
            return fn () => null;
        }
        $key = fn (?int $fileId, mixed $pieceId, ?string $link) => $fileId ? "f{$fileId}" : "p{$pieceId}:{$link}";
        $rows = CreativePieceCheck::whereIn('creative_batch_piece_id', $b->pieces->pluck('id'))->whereNotNull('delivered_at')->whereNotNull('aida')->orderBy('id')->get()
            ->keyBy(fn (CreativePieceCheck $c) => $key($c->stored_file_id, $c->creative_batch_piece_id, $c->link));

        return fn (array $p) => self::present($rows[$key((int) ($p['file_id'] ?? 0) ?: null, $p['piece_id'] ?? 0, $p['link'] ?? null)] ?? null);
    }

    /** Las partes de un archivo del sistema (el original que se varía). */
    public static function ofFile(?int $fileId): ?array
    {
        return $fileId && self::on() ? self::present(CreativePieceCheck::where('stored_file_id', $fileId)->whereNotNull('delivered_at')->first()) : null;
    }
}

<?php

namespace App\Services\Meta\Queue;

use Carbon\CarbonImmutable;

/**
 * ¿Esa referencia es de verdad un ganador? (dueño, 22/12/2026, paso 11 de PLAN-CALIDAD-DE-CREATIVOS). PHP puro: de lo que vio quien la
 * eligió (desde cuándo está activa, cuántos anuncios la usan, cuántas vistas tiene) salen el color y el texto. No bloquea: en rojo
 * pide el motivo. Los días se cuentan hasta el día en que contestó.
 */
final class ReferenceProof
{
    public const ORIGINS = ['library' => 'Biblioteca de anuncios', 'tiktok' => 'TikTok', 'instagram' => 'Instagram', 'other' => 'Otro'];

    /** Lo que decide quien la comprueba abriendo el original. */
    public const VERDICTS = ['yes' => 'Es verdad', 'no' => 'No es verdad', 'dead' => 'El link no abre'];

    public const REASON_MIN = 10;

    public const REASON_MAX = 300;

    /**
     * @param array{started_on?: ?string, copies?: ?int, views?: ?int} $p
     * @param array{days: int, copies: int, views: int} $limits
     * @param string $on el día en que contestó
     * @return array{level: string, title: string, hint: ?string, facts: string}
     */
    public static function assess(array $p, array $limits, string $on, bool $won = false): array
    {
        [$days, $copies, $views] = [self::days($p['started_on'] ?? null, $on), self::number($p['copies'] ?? null), self::number($p['views'] ?? null)];
        $facts = self::facts($days, $copies, $views);
        [$old, $many, $seen] = [$days !== null && $days >= $limits['days'], $copies !== null && $copies >= $limits['copies'], $views !== null && $views >= $limits['views']];
        if ($won || ($old && $many)) {
            return ['level' => 'green', 'title' => 'Probado', 'hint' => null, 'facts' => $facts];
        }
        if (!$old && !$many && !$seen) {
            return ['level' => 'red', 'title' => 'Falta prueba', 'facts' => $facts,
                'hint' => ($facts !== '' ? "Con {$facts} no se sabe si vende." : 'No se sabe si vende.') . ' Busca otro, o di por qué usas este.'];
        }
        $hint = match (true) {
            $old && $copies === null => "Lleva {$days} días. ¿Cuántas copias tiene?",
            $old => "Lleva {$days} días y tiene " . self::count($copies, 'copia', 'copias') . ". Con {$limits['copies']} queda probado.",
            $many && $days === null => "Tiene {$copies} copias. ¿Desde qué fecha está activo?",
            $many => "Tiene {$copies} copias y lleva " . self::count($days, 'día', 'días') . ". Con {$limits['days']} días queda probado.",
            default => 'Muchas vistas no siempre es muchas ventas. Si sabes desde cuándo está activo y cuántas copias tiene, agrégalo.',
        };

        return ['level' => 'amber', 'title' => 'Probado a medias', 'hint' => $hint, 'facts' => $facts];
    }

    /** Lo que falta o no puede ser, por casilla. */
    public static function errors(array $p, array $limits, string $today, bool $hasLink): array
    {
        $errors = [];
        if (!isset(self::ORIGINS[(string) ($p['origin'] ?? '')])) {
            $errors['origin'] = 'Toca de dónde lo sacaste.';
        }
        if (!$hasLink) {
            $errors['link'] = 'Pega el link de donde salió (empieza con https://).';
        }
        $started = $p['started_on'] ?? null;
        if ($started !== null && $started > $today) {
            $errors['started_on'] = 'Esa fecha todavía no llega. Revísala.';
        } elseif ($started !== null && $started < '2010-01-01') {
            $errors['started_on'] = 'Revisa el año de esa fecha.';
        }
        if ($started === null && self::number($p['copies'] ?? null) === null && self::number($p['views'] ?? null) === null) {
            $errors['proof'] = 'Pon al menos una: desde cuándo está activo, cuántas copias tiene o cuántas vistas.';
        }
        if ($errors === [] && self::assess($p, $limits, $today)['level'] === 'red' && mb_strlen(trim((string) ($p['reason'] ?? ''))) < self::REASON_MIN) {
            $errors['reason'] = 'Cuenta por qué usas este (' . self::REASON_MIN . ' letras o más).';
        }

        return $errors;
    }

    /** "45 días, 8 copias y 620.000 vistas". */
    public static function facts(?int $days, ?int $copies, ?int $views): string
    {
        $out = array_values(array_filter([
            $days !== null ? self::count($days, 'día', 'días') . ' activo' : null,
            $copies !== null ? self::count($copies, 'copia', 'copias') : null,
            $views !== null ? number_format($views, 0, ',', '.') . ' vistas' : null,
        ]));
        $last = array_pop($out);

        return $out === [] ? (string) $last : implode(', ', $out) . " y {$last}";
    }

    private static function days(?string $from, string $on): ?int
    {
        return $from === null ? null : max(0, (int) CarbonImmutable::parse($from)->startOfDay()->diffInDays(CarbonImmutable::parse($on)->startOfDay(), false));
    }

    private static function number(mixed $n): ?int
    {
        return is_numeric($n) && (int) $n > 0 ? (int) $n : null;
    }

    private static function count(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }
}

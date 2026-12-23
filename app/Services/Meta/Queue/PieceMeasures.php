<?php

namespace App\Services\Meta\Queue;

/**
 * Lo que se mide de un video, sin IA (dueño, 22/12/2026, pasos 16 a 18 de PLAN-CALIDAD-DE-CREATIVOS). PHP puro: recibe lo que sacaron los
 * programas (PieceMeasurer) y dice qué encontró.
 *
 * - Las tomas: el video entero en cuadros chiquitos y grises, 10 por segundo, sin la zona de los subtítulos. Un cambio es un cuadro que se
 *   aparta de golpe de los de al lado: un corte, un acercamiento o algo que aparece. Un acercamiento lento no se nota: por eso es «Míralo».
 * - La voz: si está el programa que la reconoce, sus tramos. Si no está, solo se dice lo seguro: los silencios de verdad. Con música de
 *   fondo nunca hay silencio, así que ahí no se dice nada.
 */
final class PieceMeasures
{
    public const WIDTH = 36;

    public const HEIGHT = 40;

    /** Cuadros por segundo que se miran. */
    public const FPS = 10;

    /** La voz: muestras por segundo, y cuántas van en cada medida (50 ms). */
    public const RATE = 8000;

    private const WINDOW = 400;

    /** Cuánto se tiene que apartar un cuadro de sus vecinos para ser un cambio (de 0 a 255). Medido con videos hechos a propósito. */
    private const CUT = 5.0;

    /** Lo que se perdona al medir: un cambio puede caer un poco antes o después. */
    private const SLACK = 0.3;

    /** Debajo de esto no se oye nada. */
    private const SILENCE_DB = -50.0;

    /**
     * Lo que se ve: los cambios de toma, lo negro, lo quieto y una huella del video, para compararlo con otro.
     *
     * @param string $raw los cuadros en gris, uno detrás de otro (WIDTH × HEIGHT bytes cada uno)
     * @return array{seconds: float, cuts: list<float>, black: list<array{0: float, 1: float}>, still: list<array{0: float, 1: float}>, prints: list<string>}
     */
    public static function picture(string $raw): array
    {
        $size = self::WIDTH * self::HEIGHT;
        $n = intdiv(strlen($raw), $size);
        $diff = [0.0];
        $dark = $prints = [];
        $before = null;
        for ($i = 0; $i < $n; $i++) {
            $now = unpack('C*', substr($raw, $i * $size, $size));
            $sum = array_sum($now);
            $dark[$i] = $sum / $size < 18 && max($now) < 40;
            if ($before !== null) {
                $d = 0;
                foreach ($now as $k => $v) {
                    $d += $v > $before[$k] ? $v - $before[$k] : $before[$k] - $v;
                }
                $diff[$i] = $d / $size;
            }
            if ($i % intdiv(self::FPS, 2) === 0) {
                $prints[] = self::print($now);
            }
            $before = $now;
        }
        $cuts = [];
        for ($i = 1; $i < $n; $i++) {
            $near = [...array_slice($diff, max(1, $i - 5), $i - max(1, $i - 5)), ...array_slice($diff, $i + 1, 5)];
            sort($near);
            $jump = $diff[$i] - ($near[intdiv(count($near), 2)] ?? 0);
            if ($jump > self::CUT && $diff[$i] >= max($diff[$i - 1], $diff[$i + 1] ?? 0)) {
                $at = round($i / self::FPS, 1);
                if ($cuts === [] || $at - end($cuts) >= 0.3) {
                    $cuts[] = $at;
                }
            }
        }

        return ['seconds' => round($n / self::FPS, 1), 'cuts' => $cuts, 'black' => self::runs($dark, 1 / self::FPS, 0.4),
            'still' => self::runs(array_map(fn (int $i) => $i > 0 && $diff[$i] < 0.05 && !$dark[$i], array_keys($diff)), 1 / self::FPS, 2.0), 'prints' => $prints];
    }

    /** La huella de un cuadro: 64 señales de si un pedazo es más claro que el de al lado. Aguanta que se haya exportado otra vez. */
    private static function print(array $px): string
    {
        $cell = [];
        for ($y = 0; $y < self::HEIGHT; $y++) {
            for ($x = 0; $x < self::WIDTH; $x++) {
                $k = intdiv($y, 5) * 9 + intdiv($x, 4);
                $cell[$k] = ($cell[$k] ?? 0) + $px[$y * self::WIDTH + $x + 1];
            }
        }
        $hex = '';
        for ($y = 0; $y < 8; $y++) {
            $byte = 0;
            for ($x = 0; $x < 8; $x++) {
                $byte = $byte << 1 | ($cell[$y * 9 + $x] > $cell[$y * 9 + $x + 1] ? 1 : 0);
            }
            $hex .= sprintf('%02x', $byte);
        }

        return $hex;
    }

    /**
     * Los ratos seguidos en que algo pasa.
     *
     * @param list<bool> $flags
     * @return list<array{0: float, 1: float}>
     */
    private static function runs(array $flags, float $step, float $min): array
    {
        $out = [];
        $from = null;
        foreach ([...$flags, false] as $i => $on) {
            if ($on) {
                $from ??= $i;
            } elseif ($from !== null) {
                if (($i - $from) * $step >= $min - 0.001) {
                    $out[] = [round($from * $step, 2), round($i * $step, 2)];
                }
                $from = null;
            }
        }

        return $out;
    }

    /**
     * El volumen cada 50 ms, en decibelios (0 es lo más fuerte).
     *
     * @param string $pcm la voz, 16 bits, un canal, RATE
     * @return list<float>
     */
    public static function levels(string $pcm): array
    {
        $out = [];
        $bytes = self::WINDOW * 2;
        for ($i = 0; $i + $bytes <= strlen($pcm); $i += $bytes) {
            $sum = 0;
            foreach (unpack('s*', substr($pcm, $i, $bytes)) as $v) {
                $sum += $v * $v;
            }
            $out[] = round(20 * log10(max(1.0, sqrt($sum / self::WINDOW)) / 32768), 1);
        }

        return $out;
    }

    /**
     * Los tramos con voz, de lo que escribe el programa que la reconoce ("Speech segment 0: start = 0.29, end = 2.21"). Unas versiones los dan
     * en segundos (0.29) y otras en centésimas, siempre enteras (29.00): la que instala comando-detector-de-voz.txt, la 1.9.6.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function speech(string $output): array
    {
        preg_match_all('/start\s*=\s*([\d.]+)\s*,\s*end\s*=\s*([\d.]+)/', $output, $m, PREG_SET_ORDER);
        $rows = array_map(fn (array $r) => [(float) $r[1], (float) $r[2]], $m);
        $scale = array_filter($rows, fn (array $r) => fmod($r[0], 1) != 0 || fmod($r[1], 1) != 0) === [] ? 100 : 1;

        return array_map(fn (array $r) => [round($r[0] / $scale, 2), round($r[1] / $scale, 2)], $rows);
    }

    /**
     * Lo que se oye: dónde se calla y si hay música.
     *
     * @param list<float> $levels
     * @param ?list<array{0: float, 1: float}> $speech null: no está el programa que reconoce la voz
     * @return array{gaps: list<array{0: float, 1: float}>, voice: ?bool, music: ?bool, covered: ?bool, vad: bool}
     */
    public static function sound(array $levels, ?array $speech): array
    {
        $step = self::WINDOW / self::RATE;
        $sorted = $levels;
        sort($sorted);
        $at = fn (float $p) => $sorted[(int) ((count($sorted) - 1) * $p)] ?? -90.0;
        $loud = $at(0.85) > self::SILENCE_DB;
        if ($speech === null) {
            $quiet = self::runs(array_map(fn (float $l) => $l < self::SILENCE_DB, $levels), $step, 0.2);
            $end = count($levels) * $step;

            return ['gaps' => $loud ? array_values(array_filter($quiet, fn (array $g) => $g[0] > 0 && $g[1] < $end - $step)) : [], 'voice' => $loud ? null : false,
                'music' => $loud && $at(0.05) < self::SILENCE_DB ? false : null, 'covered' => null, 'vad' => false];
        }
        $gaps = [];
        foreach ($speech as $i => $s) {
            if ($i > 0 && $s[0] > $speech[$i - 1][1]) {
                $gaps[] = [$speech[$i - 1][1], $s[0]];
            }
        }
        $median = function (array $spans) use ($levels, $step) {
            $in = array_merge([], ...array_map(fn (array $s) => array_slice($levels, (int) ceil($s[0] / $step), max(0, (int) floor(($s[1] - $s[0]) / $step))), $spans));
            sort($in);

            return count($in) >= 6 ? $in[intdiv(count($in), 2)] : null; // menos de 0,3 s no dice nada
        };
        [$voice, $rest] = [$median($speech), $median($gaps)];

        return ['gaps' => $gaps, 'voice' => array_sum(array_map(fn (array $s) => $s[1] - $s[0], $speech)) >= 1, 'music' => $rest === null ? null : $rest >= self::SILENCE_DB,
            'covered' => $voice !== null && $rest !== null && $rest >= self::SILENCE_DB ? $voice - $rest < 6 : null, 'vad' => true];
    }

    /** Las tomas, de un cambio al siguiente. @return list<array{0: float, 1: float}> */
    public static function shots(array $m): array
    {
        $at = [0.0, ...$m['cuts'], (float) $m['seconds']];
        $out = [];
        for ($i = 1; $i < count($at); $i++) {
            if ($at[$i] > $at[$i - 1]) {
                $out[] = [$at[$i - 1], $at[$i]];
            }
        }

        return $out;
    }

    /**
     * Cuánto se parecen dos ratos de dos videos (0 a 1): de cada medio segundo del nuevo, si ese cuadro está en el original.
     *
     * @param list<string> $new las huellas de ese rato del video nuevo
     * @param list<string> $original las del original donde buscarlas
     */
    public static function likeness(array $new, array $original): ?float
    {
        if ($new === [] || $original === []) {
            return null;
        }
        $same = 0;
        foreach ($new as $a) {
            foreach ($original as $b) {
                if (self::distance($a, $b) <= 10) {
                    $same++;
                    break;
                }
            }
        }

        return round($same / count($new), 2);
    }

    private static function distance(string $a, string $b): int
    {
        return substr_count(implode('', array_map(fn (string $x) => decbin(ord($x)), str_split(hex2bin($a) ^ hex2bin($b)))), '1');
    }

    /**
     * Los avisos de un video.
     *
     * @param array $m lo medido (PieceMeasurer): width, height, sound (bool), seconds, cuts, black, still, prints, audio (sound())
     * @param array{shot: float, gap: float} $limits
     * @param ?array{part: ?string, prints: list<string>, close: ?float} $original el video que se varía y qué parte había que cambiar
     * @return list<array{code: string, spans: list<array{from: float, to: float}>, data: array}>
     */
    public static function alerts(array $m, array $limits, ?array $original = null): array
    {
        $out = [];
        $add = function (string $code, array $spans = [], array $data = []) use (&$out) {
            $out[] = ['code' => $code, 'spans' => array_map(fn (array $s) => ['from' => round($s[0], 1), 'to' => round($s[1], 1)], array_values($spans)), 'data' => $data];
        };
        $longest = fn (array $spans) => $spans === [] ? 0 : max(array_map(fn (array $s) => $s[1] - $s[0], $spans));
        $audio = $m['audio'] ?? null;

        $bad = array_keys(array_filter(['acostado' => $m['width'] > $m['height'], 'borroso' => min($m['width'], $m['height']) < 540, 'mudo' => !$m['sound'] || ($audio['voice'] ?? null) === false && ($audio['vad'] ?? false) === false]));
        if ($bad !== []) {
            $add('archivo_mal', [], ['what' => $bad]);
        }
        $long = array_filter(self::shots($m), fn (array $s) => $s[1] - $s[0] > $limits['shot'] + self::SLACK);
        if ($long !== []) {
            $add('toma_larga', $long, ['n' => round($longest($long), 1)]);
        }
        $stopped = [...$m['black'], ...$m['still']];
        if ($stopped !== []) {
            usort($stopped, fn (array $a, array $b) => $a[0] <=> $b[0]);
            $add('pantalla_parada', $stopped, ['n' => round($longest($stopped), 1)]);
        }
        if ($audio !== null && $m['sound']) {
            if (($audio['vad'] ?? false) && !$audio['voice']) {
                $add('sin_voz');
            }
            $gaps = array_filter($audio['gaps'], fn (array $g) => $g[1] - $g[0] >= $limits['gap'] + 0.1);
            if ($gaps !== []) {
                $add('hueco_voz', $gaps, ['n' => round($longest($gaps), 1)]);
            }
            if ($audio['covered'] === true) {
                $add('voz_tapada');
            }
            if ($audio['music'] === false) {
                $add('sin_musica');
            }
        }
        if ($original !== null && $original['prints'] !== []) {
            $two = fn (float $s) => (int) round($s * 2); // dos huellas por segundo
            [$new, $old] = [$m['prints'], $original['prints']];
            if ($original['part'] === 'hook') {
                if ((self::likeness(array_slice($new, 0, 6), array_slice($old, 0, 6)) ?? 0) >= 0.8) {
                    $add('hook_sin_cambio', [[0, 3]]);
                }
                $same = [array_slice($new, 8), 4.0, $m['seconds']];
            } elseif ($original['part'] === 'after_hook' || $original['part'] === 'middle') {
                $same = [array_slice($new, 0, 5), 0.0, 3.0];
            } elseif ($original['part'] === 'close' && $original['close'] !== null) {
                $same = [array_slice($new, 0, max(0, $two($original['close']) - 2)), 0.0, $original['close']];
            }
            if (isset($same) && count($same[0]) >= 4 && (self::likeness($same[0], $old) ?? 1) < 0.5) {
                $add('cambio_de_mas', [[$same[1], $same[2]]]);
            }
        }

        return $out;
    }
}

<?php

namespace App\Services\Meta\Queue;

/**
 * La orden de una pieza, en una frase: qué hay que cambiar, por qué y qué parte del video cambia. La leen igual el editor (en su
 * encargo y al entregar), el líder y el dueño (al revisar): todos juzgan contra lo mismo. PHP puro. Los textos largos de una
 * variación (la hipótesis y cómo hacerlo) siguen en BatchTask, dentro de «Ver todo el encargo».
 *
 * Nunca dice qué poner (`.128`) ni lo que redactó la IA; lo que escribió el dueño en la pieza va aparte ('note'), tal cual.
 */
final class PieceOrder
{
    /** Las que cambian solo los primeros 3 segundos. */
    private const HOOKS = ['hook', 'fatigue', 'winner_hook'];

    /** Las de un encargo que no es la variación de un creativo. */
    private const NEW = ['new_concept', 'new_angle', 'top_funnel'];

    /** La parte del video que cambia: su clave (para la barra) y cómo se dice. */
    public const PARTS = [
        'hook' => 'Cambia de 0:00 a 0:03; lo demás queda igual',
        'after_hook' => 'Cambia de 0:03 en adelante; el hook queda igual',
        'middle' => 'Cambia de 0:03 al llamado a comprar; el inicio queda igual',
        'close' => 'Cambia del llamado a comprar al final; lo de antes queda igual',
        'form' => 'Cambia todo: la forma, no el mensaje',
        'new' => 'Todo es nuevo',
    ];

    private const WHY = [
        'hook' => 'Poca gente se quedaba a verlo.',
        'fatigue' => 'La gente ya lo vio mucho.',
        'winner_hook' => 'Es ganador y queremos que dure más.',
        'after_hook' => 'El hook funcionó, pero la gente se iba después.',
        'middle' => 'La gente se iba a la mitad.',
        'close' => 'La gente se iba antes del final.',
        'click' => 'Lo veían, pero pocos lo tocaban.',
        'format' => 'Probamos otra forma de contarlo.',
        'new_angle' => 'Todavía no lo probamos en este producto.',
        'top_funnel' => 'Primero el problema, después el producto.',
    ];

    /** Un encargo de las reglas que no guardó qué había que variar: no se inventa el porqué. */
    private const UNKNOWN_WHY = 'Queremos probar otro hook.';

    /**
     * @param array{kind: ?string, test: ?string, rules?: bool, imported?: bool, iterates: ?string, angle: ?string, asked_style?: ?string,
     *     image?: bool, change?: ?string, test_idea?: ?string} $p iterates: el creativo que se varía (null: no es una variación, aunque
     *     tenga una referencia, regla 27); rules: lo pidieron las reglas; change: lo que escribió el dueño en la pieza
     * @return array{key: string, title: string, why: ?string, note: ?string, part: ?string, part_label: ?string}|null null: un batch
     *     ya hecho que se cargó y no es una variación (no se le pidió nada a nadie)
     */
    public static function of(array $p): ?array
    {
        $rules = (bool) ($p['rules'] ?? false);
        $imported = (bool) ($p['imported'] ?? false);
        $of = $p['iterates'] ?? null;
        if ($imported && $of === null) {
            return null;
        }
        $image = (bool) ($p['image'] ?? false);
        $key = self::key($p['kind'] ?? null, $p['test'] ?? null, $of !== null, $rules);
        $known = $key !== 'unknown_hook';
        $key = $known ? $key : 'hook';
        $why = match (true) {
            $imported => null, // «hook» en un cargado no quiere decir que sea ganador (BatchQueue::IMPORT_CHANGES)
            !$known => self::UNKNOWN_WHY,
            $key === 'new_concept' => self::text($p['test_idea'] ?? null) ?? (($p['angle'] ?? null) ? null : 'El ángulo lo eliges tú con la ficha del producto.'),
            default => self::WHY[$key] ?? null,
        };
        $part = $image ? null : self::part($key);

        return ['key' => $key, 'title' => self::title($key, $of, $p['angle'] ?? null, $p['asked_style'] ?? null, $image), 'why' => $why,
            // .128: lo que escribió la IA en una pieza no le llega a nadie
            'note' => $rules ? null : self::text($p['change'] ?? null), 'part' => $part, 'part_label' => $part ? self::PARTS[$part] : null];
    }

    /** Qué se pide de verdad: lo que prueba la pieza o, si no lo guardó, el tipo del encargo. */
    private static function key(?string $kind, ?string $test, bool $iterates, bool $rules): string
    {
        if (!$iterates) {
            // Un tipo de variación en un encargo sin creativo que variar no dice nada: manda el tipo del encargo
            return match (true) {
                in_array($test, self::NEW, true) => $test,
                in_array($kind, self::NEW, true) => $kind,
                default => 'iteration',
            };
        }

        return match (true) {
            in_array($test, [...self::HOOKS, 'after_hook', 'middle', 'close', 'click', 'format'], true) => $test,
            $rules => 'unknown_hook', // como decide BatchTask con un encargo viejo de las reglas
            default => 'iteration',
        };
    }

    private static function title(string $key, ?string $of, ?string $angle, ?string $style, bool $image): string
    {
        $de = $of !== null ? BatchTask::de($of) : ($angle ? "del ángulo {$angle}" : null);

        return match (true) {
            in_array($key, self::HOOKS, true) => $image ? "Cambiar lo primero que se ve y se lee {$de}" : "Cambiar solo el hook {$de}",
            $key === 'after_hook' => "Mejorar el hold rate {$de} (cuánta gente se queda después del hook)",
            $key === 'middle' => "Mejorar el medio {$de}",
            $key === 'close' => "Mejorar el cierre {$de}",
            $key === 'click' => "Cambiar solo el llamado a comprar {$de}",
            $key === 'format' => "El mismo mensaje {$de}, en " . (self::styleName($style) ?? 'otro formato'),
            $key === 'new_concept' => 'Una idea nueva' . ($angle ? " del ángulo {$angle}" : ''),
            $key === 'new_angle' => $angle ? "Probar el ángulo {$angle}" : 'Probar un ángulo nuevo',
            $key === 'top_funnel' => 'Para gente que todavía no conoce el problema' . ($angle ? " (ángulo {$angle})" : ''),
            default => trim("Una variación {$de}"),
        };
    }

    private static function part(string $key): ?string
    {
        return match (true) {
            in_array($key, self::HOOKS, true) => 'hook',
            in_array($key, ['after_hook', 'middle', 'close'], true) => $key,
            $key === 'click' => 'close',
            $key === 'format' => 'form',
            in_array($key, self::NEW, true) => 'new',
            default => null,
        };
    }

    /** "UGC", "testimonio", "animación con IA"; null si no se sabe cuál se pidió. */
    private static function styleName(?string $style): ?string
    {
        $label = $style === 'otro' ? null : PieceRules::formatLabel($style);

        return $label === null || $label === 'UGC' ? $label : mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1);
    }

    /** Lo que leen los editores nunca lleva precios (`.69`). */
    private static function text(?string $text): ?string
    {
        return QueueRules::withoutPrices($text);
    }
}

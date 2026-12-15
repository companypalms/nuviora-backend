<?php

namespace App\Services\StoreChat;

/**
 * Lo que cuesta cada respuesta del chat de la tienda, en dólares (hallazgo `ia-3`, la parte del chat). PHP puro.
 *
 * El precio de cada modelo vive en `config/services.php` (`openai.prices`, por millón de tokens, con su fecha y de dónde
 * salió). **Nunca se inventa:** un modelo sin precio da null y la página muestra los tokens y «sin precio».
 *
 * OpenAI cuenta los reutilizados dentro de los de entrada (`input_tokens` los incluye), así que se cobran aparte:
 * (entrada − reutilizados) × precio de entrada + reutilizados × precio reutilizado + salida × precio de salida, ÷ 1.000.000.
 */
final class StoreChatCost
{
    /** @return ?array{input: float, cached: float, output: float, date: ?string, source: ?string} el precio del modelo (null: sin precio) */
    public static function price(?string $model, ?array $prices = null): ?array
    {
        $prices ??= (array) config('services.openai.prices', []);
        $p = $model !== null ? ($prices[$model] ?? null) : null;
        if (!is_array($p) || !is_numeric($p['input'] ?? null) || !is_numeric($p['output'] ?? null)) {
            return null;
        }

        return ['input' => (float) $p['input'], 'cached' => is_numeric($p['cached'] ?? null) ? (float) $p['cached'] : (float) $p['input'],
            'output' => (float) $p['output'], 'date' => isset($p['date']) ? (string) $p['date'] : null, 'source' => isset($p['source']) ? (string) $p['source'] : null];
    }

    /** Lo que costó una respuesta, en dólares (null: el modelo no tiene precio o no hay tokens, como las respuestas de ejemplo). */
    public static function usd(?string $model, ?int $in, ?int $cached, ?int $out, ?array $prices = null): ?float
    {
        $p = self::price($model, $prices);
        if ($p === null || $in === null || $out === null) {
            return null;
        }
        $cached = max(0, min((int) $cached, $in));

        return (($in - $cached) * $p['input'] + $cached * $p['cached'] + $out * $p['output']) / 1_000_000;
    }
}

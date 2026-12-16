<?php

namespace App\Services\Inventory\Watch;

use Illuminate\Support\Facades\Http;

/**
 * .207: la IA del vigilante del inventario. El mismo camino que el análisis de cancelaciones (Metrics\Insights\
 * CancellationInsights): la Responses API con un esquema estricto y sin guardar (store: false). Sin clave, o si falla,
 * devuelve null y el vigilante sigue con los números.
 *
 * El «Manual de atención» va por el mismo camino con askWithUsage(), que además devuelve los tokens gastados (secciones/ia ›
 * regla 26); ask() da lo mismo que antes. La sugerencia a la vendedora (etapa C) también, con su propio tiempo de espera: la
 * vendedora la espera con el chat abierto.
 */
class WatchAi
{
    public static function available(): bool
    {
        return (string) config('services.openai.key') !== '';
    }

    public function ask(string $name, string $instructions, array $schema, string $input): ?array
    {
        return $this->askWithUsage($name, $instructions, $schema, $input)['data'];
    }

    /**
     * Como ask(), y además lo que gastó. $timeout: cuánto se espera a OpenAI, en segundos (90 de siempre).
     *
     * @return array{data: ?array, tokens_in: int, tokens_out: int, model: string}
     */
    public function askWithUsage(string $name, string $instructions, array $schema, string $input, int $timeout = 90): array
    {
        $model = (string) config('services.openai.insights_model', 'gpt-6-luna');
        $out = ['data' => null, 'tokens_in' => 0, 'tokens_out' => 0, 'model' => $model];
        if (!self::available()) {
            return $out;
        }
        try {
            $response = Http::withToken((string) config('services.openai.key'))->acceptJson()->timeout($timeout)
                ->post('https://api.openai.com/v1/responses', [
                    'model' => $model,
                    'store' => false,
                    'reasoning' => ['effort' => 'low'],
                    'instructions' => $instructions,
                    'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $input]]]],
                    'text' => ['format' => ['type' => 'json_schema', 'name' => $name, 'strict' => true, 'schema' => $schema]],
                ]);
            if ($response->failed()) {
                return $out;
            }
            $out['tokens_in'] = (int) ($response->json('usage.input_tokens') ?? 0);
            $out['tokens_out'] = (int) ($response->json('usage.output_tokens') ?? 0);
            foreach ($response->json('output') ?? [] as $item) {
                foreach (($item['type'] ?? null) === 'message' ? ($item['content'] ?? []) : [] as $content) {
                    if (($content['type'] ?? null) === 'output_text') {
                        $data = json_decode((string) $content['text'], true);
                        $out['data'] = is_array($data) && !array_diff($schema['required'], array_keys($data)) ? $data : null;

                        return $out;
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $out;
    }
}

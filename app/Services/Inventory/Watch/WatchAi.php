<?php

namespace App\Services\Inventory\Watch;

use Illuminate\Support\Facades\Http;

/**
 * .207: la IA del vigilante del inventario. El mismo camino que el análisis de cancelaciones (Metrics\Insights\
 * CancellationInsights): la Responses API con un esquema estricto y sin guardar (store: false). Sin clave, o si falla,
 * devuelve null y el vigilante sigue con los números.
 */
class WatchAi
{
    public static function available(): bool
    {
        return (string) config('services.openai.key') !== '';
    }

    public function ask(string $name, string $instructions, array $schema, string $input): ?array
    {
        if (!self::available()) {
            return null;
        }
        try {
            $response = Http::withToken((string) config('services.openai.key'))->acceptJson()->timeout(90)
                ->post('https://api.openai.com/v1/responses', [
                    'model' => config('services.openai.insights_model', 'gpt-6-luna'),
                    'store' => false,
                    'reasoning' => ['effort' => 'low'],
                    'instructions' => $instructions,
                    'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $input]]]],
                    'text' => ['format' => ['type' => 'json_schema', 'name' => $name, 'strict' => true, 'schema' => $schema]],
                ]);
            if ($response->failed()) {
                return null;
            }
            foreach ($response->json('output') ?? [] as $item) {
                foreach (($item['type'] ?? null) === 'message' ? ($item['content'] ?? []) : [] as $content) {
                    if (($content['type'] ?? null) === 'output_text') {
                        $data = json_decode((string) $content['text'], true);

                        return is_array($data) && !array_diff($schema['required'], array_keys($data)) ? $data : null;
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }
}

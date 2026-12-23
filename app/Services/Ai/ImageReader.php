<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * La llamada a OpenAI para leer una foto (Responses API, la imagen y un JSON Schema estricto; nada se guarda en OpenAI). Salió de
 * ReceiptReader, sin cambios, para que los comprobantes de pago y las guías de MRW o Zoom la compartan.
 */
final class ImageReader
{
    private const MIME = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /**
     * Manda la imagen (del disco público) con las instrucciones y el JSON Schema, y devuelve lo leído y lo que se gastó.
     * $detail: "high" (la imagen reducida) u "original" (completa: más tokens, lee mejor los dígitos chicos).
     *
     * @return array{data: array, model: string, response_id: ?string, input_tokens: ?int, output_tokens: ?int, cached_tokens: ?int}
     */
    public static function ask(?string $path, string $instructions, string $prompt, string $name, array $schema, string $detail, string $model,
        int $timeout = 60, string $missing = 'No se encontró la imagen.'): array
    {
        $key = config('services.openai.key');
        if (!$key) {
            throw new RuntimeException('Falta OPENAI_API_KEY en el .env.');
        }

        $disk = Storage::disk('public');
        if (!$path || !$disk->exists($path)) {
            throw new RuntimeException($missing);
        }
        $mime = $disk->mimeType($path) ?: 'image/jpeg';
        if (!in_array($mime, self::MIME, true)) {
            throw new RuntimeException("Formato de imagen no soportado ({$mime}).");
        }
        $dataUrl = 'data:' . $mime . ';base64,' . base64_encode($disk->get($path));

        return self::send([
            ['type' => 'input_text', 'text' => $prompt],
            ['type' => 'input_image', 'image_url' => $dataUrl, 'detail' => $detail],
        ], $instructions, $name, $schema, $model, $timeout);
    }

    /**
     * La llamada, con lo que haya que mandar (textos e imágenes en orden). La usa también la revisión de los creativos (PieceReviewer).
     *
     * @param list<array> $content
     * @param ?callable(?int, ?int, ?int): void $paid lo que cobró (entrada, en caché, salida), aunque la respuesta venga mal
     * @return array{data: array, model: string, response_id: ?string, input_tokens: ?int, output_tokens: ?int, cached_tokens: ?int}
     */
    public static function send(array $content, string $instructions, string $name, array $schema, string $model, int $timeout = 60, ?callable $paid = null): array
    {
        $key = config('services.openai.key');
        if (!$key) {
            throw new RuntimeException('Falta OPENAI_API_KEY en el .env.');
        }
        $response = Http::withToken($key)
            ->acceptJson()
            ->timeout($timeout)
            ->post('https://api.openai.com/v1/responses', [
                'model' => $model,
                'store' => false, // las fotos traen datos de los clientes
                'reasoning' => ['effort' => 'none'],
                'instructions' => $instructions,
                'input' => [[
                    'role' => 'user',
                    'content' => $content,
                ]],
                'text' => ['format' => [
                    'type' => 'json_schema',
                    'name' => $name,
                    'strict' => true,
                    'schema' => $schema,
                ]],
            ]);

        if ($response->failed()) {
            $message = $response->json('error.message') ?? $response->body();
            throw new RuntimeException('OpenAI respondió ' . $response->status() . ': ' . mb_strimwidth((string) $message, 0, 300));
        }

        $json = $response->json();
        if ($paid) {
            $paid($json['usage']['input_tokens'] ?? null, $json['usage']['input_tokens_details']['cached_tokens'] ?? null, $json['usage']['output_tokens'] ?? null);
        }
        $text = null;
        foreach ($json['output'] ?? [] as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $content) {
                if (($content['type'] ?? null) === 'refusal') {
                    throw new RuntimeException('El modelo no quiso leer la imagen: ' . ($content['refusal'] ?? ''));
                }
                if (($content['type'] ?? null) === 'output_text') {
                    $text = $content['text'];
                }
            }
        }
        $data = $text !== null ? json_decode($text, true) : null;
        if (!is_array($data) || array_diff($schema['required'], array_keys($data))) {
            throw new RuntimeException('Respuesta sin el formato esperado (estado ' . ($json['status'] ?? '?') . ').');
        }

        return [
            'data' => $data,
            'model' => $json['model'] ?? $model,
            'response_id' => $json['id'] ?? null,
            'input_tokens' => $json['usage']['input_tokens'] ?? null,
            'output_tokens' => $json['usage']['output_tokens'] ?? null,
            'cached_tokens' => $json['usage']['input_tokens_details']['cached_tokens'] ?? null,
        ];
    }
}

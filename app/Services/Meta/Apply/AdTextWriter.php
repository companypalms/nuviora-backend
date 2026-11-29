<?php

namespace App\Services\Meta\Apply;

use App\Models\Product;
use App\Services\Meta\Products\ProductProfileRules;
use App\Services\Meta\Products\ProductProfiles;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * `.193`: la IA propone el texto principal y el título de los anuncios de un producto nuevo, con su ficha, para las campañas
 * nuevas del testeo (MetaNewCampaigns). Es solo una propuesta: el dueño la lee, la cambia si quiere y la aprueba. Sin clave
 * de OpenAI (esta PC) o sin ficha, no propone nada y lo dice.
 */
class AdTextWriter
{
    private const INSTRUCTIONS = <<<'TXT'
Eres el redactor de anuncios de una tienda online de Venezuela que vende con anuncios de Facebook e Instagram. Escribes el texto principal y el título de los anuncios de un producto nuevo, en español de Venezuela, sencillo y directo.
Recibes la FICHA DEL PRODUCTO (qué es, para qué sirve, cómo funciona, lo que NO es, datos clave y sus buyer personas). Todo tiene que ser fiel a la ficha: nunca contradigas "lo que NO es", no le agregues usos ni beneficios que no estén ahí y no supongas para qué sirve un producto por su nombre.
El tono es el que pide el dueño: fuerte y agresivo, con promesas claras de resultado y de alivio. Nada tibio.
Reglas que no puedes romper:
- Las promesas son las del dueño: usa las de la ficha tal cual, aunque sean fuertes o de salud (por ejemplo, que trata un problema del cuerpo o que hace rebajar). No las suavices, no les agregues advertencias ni "consulta a tu médico" y no digas que necesitan respaldo médico: el dueño decide lo que dice su producto.
- No inventes por tu cuenta médicos, estudios, certificaciones, avales ni testimonios. Usa solo los que vienen en la ficha, tal cual.
- No inventes números: precios, descuentos, cantidades y tiempos solo los que vienen en la ficha.
- No hables de inteligencia artificial ni de quién escribió el texto.
- El mismo texto va a todas las ciudades: no nombres una ciudad ni la forma de pago, salvo que la ficha lo diga para todas.
Escribe:
- texto: el texto principal del anuncio, de 3 a 6 líneas cortas: el dolor, la promesa, cómo funciona en una frase y el cierre que invita a pedirlo. Puedes usar 2 o 3 emojis.
- titulo: el título, una frase corta (40 caracteres como mucho) con la promesa principal.
TXT;

    private const SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['texto', 'titulo'],
        'properties' => ['texto' => ['type' => 'string'], 'titulo' => ['type' => 'string']],
    ];

    /** Lo que lee la IA: el nombre y la ficha. Sin ficha, vacío. */
    public static function input(int $productId): string
    {
        $f = ProductProfiles::get($productId);
        $profile = ProductProfileRules::forAi($f['profile'], $f['personas']);
        if (trim($profile) === '') {
            return '';
        }
        $product = Product::find($productId, ['id', 'title', 'showable_name']);

        return implode("\n", ['PRODUCTO: ' . ($product?->showable_name ?: $product?->title ?: "Producto {$productId}"), 'Ficha del producto:', $profile]);
    }

    /** @return array{title: string, body: string, model: string} */
    public function write(int $productId): array
    {
        if (!config('services.openai.key')) {
            throw new RuntimeException('Este servidor no tiene la IA conectada: escribe el texto tú.');
        }
        $input = self::input($productId);
        if ($input === '') {
            throw new RuntimeException('El producto no tiene ficha: complétala (Meta Ads › Productos) para que la IA proponga el texto, o escríbelo tú.');
        }
        $model = (string) config('services.openai.meta_analysis_model', config('services.openai.insights_model', 'gpt-6-luna'));
        $response = Http::withToken((string) config('services.openai.key'))
            ->acceptJson()
            ->timeout(60)
            ->post('https://api.openai.com/v1/responses', [
                'model' => $model,
                'store' => false,
                'reasoning' => ['effort' => 'low'],
                'instructions' => self::INSTRUCTIONS,
                'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $input]]]],
                'text' => ['format' => ['type' => 'json_schema', 'name' => 'texto_anuncio', 'strict' => true, 'schema' => self::SCHEMA]],
            ]);
        if ($response->failed()) {
            throw new RuntimeException('La IA no respondió (' . $response->status() . '): vuelve a intentarlo o escribe el texto tú.');
        }
        $text = null;
        foreach ($response->json('output') ?? [] as $item) {
            foreach (($item['type'] ?? null) === 'message' ? ($item['content'] ?? []) : [] as $content) {
                if (($content['type'] ?? null) === 'refusal') {
                    throw new RuntimeException('La IA no quiso escribir el texto: escríbelo tú.');
                }
                if (($content['type'] ?? null) === 'output_text') {
                    $text = $content['text'];
                }
            }
        }
        $data = $text !== null ? json_decode($text, true) : null;
        $body = trim((string) ($data['texto'] ?? ''));
        if ($body === '') {
            throw new RuntimeException('La IA respondió sin el texto: vuelve a intentarlo o escríbelo tú.');
        }

        return ['title' => mb_substr(trim((string) ($data['titulo'] ?? '')), 0, 120), 'body' => mb_substr($body, 0, MetaNewCampaigns::BODY_MAX), 'model' => $model];
    }
}

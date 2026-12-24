<?php

namespace App\Services\Calendar\Interview;

use App\Services\Assistant\Assistant;
use App\Services\Assistant\Voice\ExampleTranscriber;
use App\Services\Assistant\Voice\OpenAiTranscriber;
use App\Services\Assistant\Voice\Transcriber;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Contestar la entrevista hablando (dueño, 24/12/2026: «que pueda contestar hablando de una vez»). Lo que dice sale escrito en la
 * casilla: él lo revisa y toca «Seguir». El audio no se guarda. Solo se usa cuando él toca el micrófono, por eso no depende del
 * interruptor de la IA de la entrevista. Es la misma voz del asistente (Assistant\Voice), con las palabras de su día.
 */
class InterviewVoice
{
    /** Dónde se cuentan los segundos en calendar_interviews.usage. */
    public const USAGE = 'voz';

    /** Cuánto puede hablar por vez y por día, en segundos. */
    public const MAX_SECONDS = 300;

    public const MAX_DAY = 600;

    private const PROMPT = 'Mensaje de voz en español del dueño de Nuviora, una tienda online de Venezuela, contando qué quiere hacer hoy o cuáles son sus metas: tareas, llamadas, pagos, productos, anuncios, su editor y las agencias.';

    private const KEYWORDS = ['Nuviora', 'Shopify', 'Meta', 'landing', 'batch', 'creativos', 'editor', 'agencias', 'proveedor', 'Banesco', 'Bancamiga', 'Binance', 'MRW', 'Zoom'];

    private const EXAMPLES = [
        'todo' => 'Llamar al editor para el video nuevo, montar la página del producto, revisar los anuncios de Caracas.',
        'meta' => 'Vender más este mes',
    ];

    public function __construct(private Interviewer $interview)
    {
    }

    public static function ready(): bool
    {
        return InterviewWriter::ready();
    }

    /**
     * @param string $for todo (lo que tiene en la cabeza) | meta (una de sus metas)
     * @return array{text: string, example: bool}
     */
    public function write(UploadedFile $audio, int $seconds, string $for, CarbonImmutable $now): array
    {
        abort_unless(self::ready(), 503, 'La IA no está conectada en este servidor. Escribe tu respuesta.');
        if ($this->interview->spoken($now) >= self::MAX_DAY) {
            throw ValidationException::withMessages(['audio' => 'Hoy ya hablaste ' . self::MAX_DAY / 60 . ' minutos, que es el tope del día. Puedes seguir escribiendo.']);
        }
        $format = Assistant::AUDIO_FORMATS[(string) $audio->getMimeType()] ?? null;
        if ($format === null) {
            throw ValidationException::withMessages(['audio' => 'Este navegador graba de una forma que no puedo leer. Prueba con Chrome, o escribe tu respuesta.']);
        }

        $transcriber = $this->transcriber($for);
        try {
            $text = trim($transcriber->transcribe($audio->getRealPath(), $format));
        } catch (\Throwable $e) {
            report($e);
            abort(502, 'No pude convertir tu voz en texto.');
        }
        $this->interview->addSpoken(max(1, min(self::MAX_SECONDS, $seconds)), $now);
        if ($text === '') {
            throw ValidationException::withMessages(['audio' => 'No se escuchó nada. Prueba de nuevo, más cerca del micrófono.']);
        }

        return ['text' => $for === 'meta' ? rtrim(mb_substr($text, 0, 120), ' .') : mb_substr($text, 0, InterviewRules::MAX_SAID), 'example' => $transcriber instanceof ExampleTranscriber];
    }

    private function transcriber(string $for): Transcriber
    {
        return config('services.openai.key') ? new OpenAiTranscriber(self::PROMPT, self::KEYWORDS) : new ExampleTranscriber(self::EXAMPLES[$for]);
    }
}

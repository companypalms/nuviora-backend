<?php

namespace App\Services\Ai;

use App\Models\AiFailure;
use App\Models\ReceiptCheck;
use App\Services\Payments\ApprovalQueues;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;

/**
 * `.234` (dinero-3 = ia-2; dueño, 14/12/2026): si OpenAI falla, las entregas siguen frenadas en «enforce» (no se pasa solo
 * a «observe»), pero «Tu día» lo dice: «La IA falló N veces hoy», con cuántas en cada parte y lo último que respondió.
 *
 * Se cuenta sin tocar los 18 lugares que llaman a OpenAI: un oyente de las llamadas del cliente HTTP de Laravel (registrado en
 * AppServiceProvider) anota en ai_failures cada respuesta de api.openai.com con error (429, 401, 500…) y cada llamada sin
 * conexión. Cuenta también los intentos que el sistema repite. No cuenta una respuesta que llegó con otro formato, ni el corte
 * por tiempo de la lectura del repartidor al momento (quietConnections: esa lectura sigue en la cola, y si ahí falla, sí se
 * cuenta). Se guarda solo el mensaje de error de OpenAI, nunca lo que se le mandó. Nunca rompe la llamada que la disparó.
 *
 * Una IA nueva se cuenta sola si va por Http:: a api.openai.com, pero su text.format.name hay que sumarlo a AREAS (si no,
 * cuenta en «otras»).
 */
final class AiHealth
{
    /** El nombre del formato de cada IA → la parte del sistema que se le dice al dueño. */
    public const AREAS = [
        'comprobante_de_pago' => 'comprobantes',
        'relectura' => 'comprobantes',
        'foto_comprobante' => 'comprobantes',
        'guia_encomienda' => 'guías de encomiendas',
        'columnas_cierre' => 'cierres de agencias',
        'carreras_pdf' => 'cierres de agencias',
        'coincidencias_cierre' => 'cierres de agencias',
        'analisis_campanas' => 'análisis de campañas',
        'encargos_creativos' => 'encargos',
        'encargos_landing' => 'encargos',
        'angulo_nuevo' => 'ángulos y textos de anuncios',
        'angulos' => 'ángulos y textos de anuncios',
        'texto_anuncio' => 'ángulos y textos de anuncios',
        'lo_que_sabemos' => 'lo que sabemos',
        'reporte_negocio' => 'reportes',
        'analisis_cancelaciones' => 'motivos de cancelación',
        'respuesta_tienda' => 'chat de la tienda',
        'revision_entrega' => 'inventario',
        'explicacion_faltante' => 'inventario',
        'reporte_inventario' => 'inventario',
        'radiografia_agencia' => 'inventario',
        'revision_plan' => 'plan de compras',
        'conversacion_atencion' => 'manual de atención',
        'manual_atencion' => 'manual de atención',
        'sugerencia_respuesta' => 'sugerencias a las vendedoras',
        'respuesta_sola' => 'la IA que atiende sola de noche',
        'respuesta_siempre' => 'la IA que atiende a todos',
        'revision_creativo' => 'revisión de los creativos',
        'segunda_mirada_creativo' => 'revisión de los creativos',
        'que_automatizar' => 'qué automatizar',
        'consejos_del_dia' => 'los consejos de tu día',
        'entrevista_tareas' => 'tu entrevista de la mañana',
        'entrevista_metas' => 'tu entrevista de la mañana',
    ];

    private const HOST = 'api.openai.com';

    /** Mientras corre quietConnections() no se anota la llamada sin conexión (el corte por tiempo de la lectura al momento). */
    private static bool $quiet = false;

    /** Los dos oyentes. Se registran una vez, en AppServiceProvider::boot. */
    public static function listen(): void
    {
        Event::listen(ResponseReceived::class, function (ResponseReceived $e) {
            try {
                if (!self::isOpenAi($e->request) || !$e->response->failed()) {
                    return;
                }
                // Una foto dañada que subió un cliente (400) no es que la IA falle: la ruta es pública y llenaría el aviso del dueño
                if ($e->response->status() === 400 && ($e->request->data()['text']['format']['name'] ?? null) === 'foto_comprobante') {
                    \Illuminate\Support\Facades\Log::info('OpenAI no pudo leer la foto de un comprobante (400).');

                    return;
                }
                $message = $e->response->json('error.message');
                $text = is_string($message) && trim($message) !== '' ? $message : 'OpenAI respondió ' . $e->response->status();
                self::record($e->request, $e->response->status(), $text);
            } catch (\Throwable) {
                // nunca rompe la llamada a OpenAI
            }
        });
        Event::listen(ConnectionFailed::class, function (ConnectionFailed $e) {
            try {
                if (self::$quiet || !self::isOpenAi($e->request)) {
                    return;
                }
                self::record($e->request, null, 'Sin conexión: ' . $e->exception->getMessage());
            } catch (\Throwable) {
                // nunca rompe la llamada a OpenAI
            }
        });
    }

    /**
     * Corre $fn sin anotar las llamadas sin conexión (las respuestas con error sí se anotan). Solo la usa la lectura del
     * repartidor al momento (AnalyzePaymentReceipt::readNow): un corte por tiempo de una lectura sana pero lenta no es una
     * falla de OpenAI. La bandera se apaga sola, también si $fn lanza una excepción.
     */
    public static function quietConnections(callable $fn): mixed
    {
        $before = self::$quiet;
        self::$quiet = true;
        try {
            return $fn();
        } finally {
            self::$quiet = $before;
        }
    }

    /** La parte del sistema de una llamada: por el nombre del formato, el audio, las herramientas o la ayuda de los editores. */
    public static function area(Request $request): array
    {
        if (str_contains($request->url(), '/audio/')) {
            return ['voz y videos', 'voz'];
        }
        $data = [];
        try {
            $data = $request->isJson() ? (array) $request->data() : [];
        } catch (\Throwable) {
            // un cuerpo que no se lee: «otras»
        }
        $format = $data['text']['format']['name'] ?? null;
        if (is_string($format) && $format !== '') {
            return [self::AREAS[$format] ?? 'otras', mb_substr($format, 0, 60)];
        }
        if (!empty($data['tools'])) {
            return ['asistente', 'asistente'];
        }
        if (str_contains($request->url(), '/v1/responses')) {
            return ['ayuda de los editores', 'ayuda']; // hoy, solo EditorHelp va sin formato ni herramientas
        }

        return ['otras', 'otra'];
    }

    /**
     * Lo de hoy (el día de Venezuela, app.timezone), para «Tu día».
     *
     * @return array{total: int, by_area: array<string, int>, last_at: ?string, last_message: ?string, receipts_unreviewed: int}
     */
    public function today(): array
    {
        $start = now()->startOfDay();
        $rows = AiFailure::where('created_at', '>=', $start)->orderBy('id')->get(['area', 'message', 'status', 'created_at']);
        $last = $rows->last();
        $unreviewed = 0;
        if ($rows->isNotEmpty()) {
            $unreviewed = (int) rescue(fn () => app(ApprovalQueues::class)->receipts()->where('status', ReceiptCheck::ERROR)->where('updated_at', '>=', $start)->count(), 0);
        }

        return [
            'total' => $rows->count(),
            'by_area' => $rows->countBy('area')->sortDesc()->all(),
            'last_at' => $last?->created_at?->setTimezone(config('app.timezone'))->format('H:i'),
            'last_message' => $last ? ($last->status && !str_starts_with((string) $last->message, 'OpenAI respondió') ? "OpenAI respondió {$last->status}: " : '') . $last->message : null,
            'receipts_unreviewed' => $unreviewed,
        ];
    }

    private static function isOpenAi(Request $request): bool
    {
        return parse_url($request->url(), PHP_URL_HOST) === self::HOST;
    }

    private static function record(Request $request, ?int $status, string $message): void
    {
        [$area, $place] = self::area($request);
        AiFailure::create(['area' => $area, 'place' => $place, 'status' => $status, 'message' => mb_strimwidth($message, 0, 300)]);
    }
}

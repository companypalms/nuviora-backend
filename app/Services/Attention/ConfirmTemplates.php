<?php

namespace App\Services\Attention;

use App\Models\Order;
use App\Models\WhatsappMessage;
use App\Services\Storefront\StorefrontRules;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;

/**
 * Las plantillas de Meta de «Confirmar con el botón» (etapa B de la IA como primera línea; dueño, 15/12/2026). Lo que empieza
 * un contacto va con plantilla (secciones/whatsapp-y-n8n › regla 12):
 * - `pedido_confirmado_como_pagas` (NUEVA: la crea el dueño en Meta con este texto exacto, Utilidad, Español): «¡Listo! Tu
 *   pedido quedó confirmado… ¿cómo vas a pagar al recibir?», con 3 botones de respuesta rápida, en este orden: «Pago móvil»,
 *   «Efectivo», «Otra forma de pago». Sin montos, sin dólares, sin la tasa y sin nombrar a una IA.
 * - `recordatorio_ubicacion` (ya existe, `.182`): le pide la ubicación (su texto no habla de pago).
 * Sin la plantilla «Activa» en Meta (aprobada, en español, con sus variables y, la nueva, con sus 3 botones exactos y en su
 * orden), el sistema no confirma solo: el pedido sigue con la vendedora, como hoy. Se le pregunta a Meta como en la `.229`
 * (ClientTemplates), cada 10 minutos (si Meta no contesta, al minuto).
 *
 * La respuesta corta al final («Ya tenemos todo…») va como texto libre: es la respuesta a lo que el cliente acaba de mandar,
 * dentro de sus 24 horas (dueño, 15/12/2026, pregunta 3 de la ficha: «las respuestas a lo que el cliente escribió, dentro de las
 * 24 h, pueden ir libres»).
 */
class ConfirmTemplates
{
    public const PAY = 'pedido_confirmado_como_pagas';
    public const LOCATION = 'recordatorio_ubicacion';

    /** El texto para crearla en Meta (y el que queda en el chat si no se pudo leer el de Meta). */
    public const PAY_TEXT = "¡Listo, {{1}}! ✅ Tu pedido de {{2}} quedó confirmado.\n\nPara terminar, ¿cómo vas a pagar al recibir? Toca una opción 👇🏻";

    /** Los 3 botones, en el orden en que están en Meta, con el código que viaja en cada uno. */
    public const BUTTONS = ['PAGOMOVIL' => 'Pago móvil', 'EFECTIVO' => 'Efectivo', 'OTRA' => 'Otra forma de pago'];

    /** Los ejemplos que pide Meta al crearla (no son datos de nadie). */
    public const PAY_EXAMPLES = ['María', 'Solo Brillo'];

    public const VARIABLES = [self::PAY => 2, self::LOCATION => 2];

    public const CHECK_MINUTES = 10;
    public const RETRY_MINUTES = 1;

    /** La respuesta al final (texto libre, dentro de las 24 horas). Sin montos ni promesas de hora. */
    public const DONE_TEXT = '¡Gracias, {{1}}! 🙌 Ya tenemos todo: tu pedido pasó a la ruta de entrega. Te avisamos por aquí cuando vaya en camino 🚚';

    public function __construct(private WhatsAppService $whatsapp)
    {
    }

    public static function text(string $name): string
    {
        return $name === self::PAY ? self::PAY_TEXT : StorefrontRules::TEMPLATES['location_reminder']['text'];
    }

    /**
     * Si Meta tiene aprobada la plantilla, con sus variables y (la nueva) sus 3 botones en su orden. Se guarda unos minutos; si
     * Meta no contestó, un minuto y con `unreachable`.
     * @return array{active: bool, status: string, text?: string, language?: string, unreachable?: bool}
     */
    public function status(string $name): array
    {
        $key = "attention_template_status:{$name}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $status = $this->askMeta($name);
        Cache::put($key, $status, now()->addMinutes(!empty($status['unreachable']) ? self::RETRY_MINUTES : self::CHECK_MINUTES));

        return $status;
    }

    /** Olvida lo que dijo Meta (el dueño acaba de crearla o aprobarla: «Revisar en Meta»). */
    public static function forget(): void
    {
        foreach (array_keys(self::VARIABLES) as $name) {
            Cache::forget("attention_template_status:{$name}");
        }
    }

    private function askMeta(string $name): array
    {
        $list = $this->whatsapp->getMetaTemplates($name);
        if (!isset($list['data'])) {
            return ['active' => false, 'unreachable' => true, 'status' => 'No se pudo preguntar a Meta si la plantilla está activa (se vuelve a intentar al minuto).'];
        }
        $templates = collect($list['data'])->filter(fn ($t) => ($t['name'] ?? null) === $name && str_starts_with((string) ($t['language'] ?? ''), 'es'));
        $template = $templates->firstWhere('language', 'es') ?? $templates->first();
        if (!$template) {
            return ['active' => false, 'status' => 'La plantilla todavía no existe en Meta.'];
        }
        if (($template['status'] ?? '') !== 'APPROVED') {
            return ['active' => false, 'status' => 'Meta todavía no la aprueba (' . ($template['status'] ?? 'sin estado') . ').'];
        }
        $components = collect($template['components'] ?? []);
        $body = (string) ($components->firstWhere('type', 'BODY')['text'] ?? '');
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $body, $m);
        $vars = count(array_unique($m[1]));
        if ($vars !== self::VARIABLES[$name]) {
            return ['active' => false, 'status' => "La plantilla en Meta tiene {$vars} variables y el sistema le manda " . self::VARIABLES[$name] . ': revísala.'];
        }
        if ($name === self::PAY) {
            $buttons = collect($components->firstWhere('type', 'BUTTONS')['buttons'] ?? [])->where('type', 'QUICK_REPLY')->pluck('text')
                ->map(fn ($t) => trim((string) $t))->values()->all();
            // El código de cada botón va por su lugar: si en Meta están en otro orden o con otro texto, tocar «Efectivo»
            // anotaría «Pago móvil». No se usa hasta que estén como aquí
            if ($buttons !== array_values(self::BUTTONS)) {
                return ['active' => false, 'status' => 'Los botones en Meta no son los 3 de respuesta rápida «' . implode('», «', self::BUTTONS) . '», en ese orden.'];
            }
        }

        return ['active' => true, 'status' => 'Activa en Meta.', 'text' => $body, 'language' => (string) ($template['language'] ?? 'es')];
    }

    /** El texto que le llegó, con las variables puestas (el de Meta si se pudo leer; si no, el de aquí). */
    public function render(string $name, array $params): string
    {
        $text = (string) ($this->status($name)['text'] ?? '') ?: self::text($name);

        return self::fill($text, $params);
    }

    public static function fill(string $text, array $params): string
    {
        return preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', fn ($m) => (string) ($params[(int) $m[1] - 1] ?? ''), $text);
    }

    /** Los 3 botones con su código (la fila de esta confirmación), en su orden. */
    public static function payButtons(int $rowId): array
    {
        $out = [];
        foreach (array_keys(self::BUTTONS) as $i => $code) {
            $out[] = ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $i,
                'parameters' => [['type' => 'payload', 'payload' => "COMOPAGA|{$rowId}|{$code}"]]];
        }

        return $out;
    }

    /**
     * Manda una plantilla y deja en el chat lo que le llegó. Devuelve [mensaje, número en Meta o null, motivo si falló].
     * @param list<string> $params
     */
    public function send(Order $order, string $name, array $params, array $buttons = []): array
    {
        $message = WhatsappMessage::create([
            'order_id' => $order->id, 'client_id' => $order->client_id, 'body' => $this->render($name, $params), 'is_from_client' => false,
            'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'template_name' => $name, 'status' => 'sending', 'sent_at' => now(),
        ]);
        $result = $this->whatsapp->sendTemplate((string) $order->client?->phone, $name, (string) ($this->status($name)['language'] ?? 'es'),
            array_merge([['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], $params)]], $buttons));

        return $this->finish($message, $result);
    }

    /**
     * La respuesta corta en texto libre (solo con la ventana de 24 horas abierta: quien llama lo revisa). $extra: lo que se le
     * suma al mensaje del chat (la etapa D lo marca «Respondida sola» con auto_reply).
     */
    public function sendText(Order $order, string $body, array $extra = []): array
    {
        $message = WhatsappMessage::create($extra + [
            'order_id' => $order->id, 'client_id' => $order->client_id, 'body' => $body, 'is_from_client' => false,
            'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'status' => 'sending', 'sent_at' => now(),
        ]);

        return $this->finish($message, $this->whatsapp->sendMessage((string) $order->client?->phone, $body));
    }

    private function finish(WhatsappMessage $message, mixed $result): array
    {
        $waId = is_array($result) ? ($result['messages'][0]['id'] ?? null) : null;
        if (!$waId) {
            $fields = WhatsAppService::failureFields($result);
            $message->update(['status' => 'failed'] + $fields);

            return [$message, null, $fields['error_reason']];
        }
        $message->update(['message_id' => $waId, 'status' => 'sent']);
        try {
            event(new \App\Events\WhatsappMessageReceived($message->fresh()->load('client', 'order')));
        } catch (\Throwable $e) {
            report($e);
        }

        return [$message, $waId, null];
    }
}

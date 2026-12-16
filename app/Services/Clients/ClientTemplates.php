<?php

namespace App\Services\Clients;

use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\Setting;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;

/**
 * CLIENTE (S4 + S9 del estudio de la seguridad del inventario, dueño 15/12/2026): las tres plantillas de Meta que manda el
 * sistema para que el cliente nos diga la verdad y sepa a quién pagar, y sus dos interruptores. El dueño las creó en Meta
 * (Utilidad, Español) con estos textos; la de efectivo no existe («Solo pago móvil»).
 *
 * - `pregunta_entrega_pedido` (S4): «¿Te lo entregaron?», con 3 botones de respuesta rápida. Sale después de que la vendedora
 *   cancela (o el Admin rechaza) un pedido que salió con el motorizado (DeliveryQuestion).
 * - `gracias_por_avisarnos` (S4): solo cuando el cliente toca «Sí, me lo entregaron» en esa pregunta, una vez por pedido. Pide
 *   el capture o el nombre o número de quien se lo entregó, «para llevar un control en nuestro sistema».
 * - `antes_de_recibir_pago_movil` (S9): al pasar a «En ruta», a quien paga por pago móvil: la cuenta de la tienda y el monto en
 *   bolívares («Nunca» el monto en dólares, la tasa ni el BCV).
 *
 * Los interruptores: «Preguntar al cliente» (S4) y «Avisar al cliente antes de recibir» (S9). CLIENTE (revisión 2; dueño,
 * 15/12/2026: «dame la versión ya con los interruptores encendidos para yo no tener que hacer mucho»): al publicar quedan
 * ENCENDIDOS (la migración 2026_12_15_093723_clients_switches_on_at_publish); el dueño los apaga en «Piezas en la calle» o con
 * `php artisan clientes:interruptores --apagar`. Encendidos, si la plantilla no está «Activa» (aprobada) en Meta, no se manda
 * nada y la pantalla lo dice. Con el flujo viejo de n8n, al cliente le llega `cancelado_basico` y la pregunta no sale (un solo
 * mensaje, DeliveryQuestion::n8nSentCancelled): sale cuando el dueño importa el flujo nuevo. Ninguna nombra a una IA.
 */
class ClientTemplates
{
    public const QUESTION = 'pregunta_entrega_pedido';
    public const THANKS = 'gracias_por_avisarnos';
    public const PAY = 'antes_de_recibir_pago_movil';

    /** Los textos aprobados por el dueño (15/12/2026). En el chat queda el texto que tiene Meta; si no se pudo leer, este. */
    public const TEXTS = [
        self::QUESTION => 'Hola {{1}}, te escribimos por tu pedido de {{2}}. ¿Te lo entregaron?',
        self::THANKS => "¡Gracias por avisarnos, {{1}}! 🙏\n\nPara llevar el control de tu pedido en nuestro sistema, ¿nos ayudas con uno de estos datos?\n\n"
            . "📲 Si pagaste por pago móvil o transferencia: el capture del pago.\n💵 Si pagaste en efectivo: el nombre o el número de teléfono de la persona que te lo entregó.\n\n"
            . 'Puedes mandarlo por aquí mismo. No tienes que pagar nada más. ¡Gracias por tu ayuda!',
        self::PAY => "Hola {{1}} 👋\n\nTu pedido de {{2}} ya va en camino 📦\n\nAl recibirlo, págalo a la cuenta de la tienda:\n{{3}}\n\nMonto: {{4}} Bs\n\n"
            . "🙏 Un favor muy importante: haz tu pago solo a esta cuenta, aunque en el momento te indiquen otra. Así tu pago queda registrado a tu nombre y podemos ayudarte si algo pasa.\n\n"
            . '¡Gracias por tu confianza! 💙',
    ];

    /** Cuántas variables tiene cada una (Meta no manda una plantilla con una variable de más o de menos). */
    public const VARIABLES = [self::QUESTION => 2, self::THANKS => 1, self::PAY => 4];

    /** Los 3 botones de la pregunta, en el orden en que están en Meta, con el código que viaja en cada uno. */
    public const BUTTONS = ['SI' => 'Sí, me lo entregaron', 'NO' => 'No me lo entregaron', 'QUIERO' => 'Todavía lo quiero'];

    /** Lo que guarda delivery_checks.answer de cada botón. */
    public const ANSWERS = ['SI' => 'yes', 'NO' => 'no', 'QUIERO' => 'wants'];

    public const SWITCH_QUESTION = 'clients.ask_delivery_on_at';
    public const SWITCH_PAY = 'clients.pay_notice_on_at';

    /** El interruptor y las plantillas que necesita. */
    public const SWITCHES = [
        'question' => ['setting' => self::SWITCH_QUESTION, 'templates' => [self::QUESTION, self::THANKS], 'label' => 'Preguntar al cliente'],
        'pay' => ['setting' => self::SWITCH_PAY, 'templates' => [self::PAY], 'label' => 'Avisar al cliente antes de recibir'],
    ];

    /** Cada cuánto se le vuelve a preguntar a Meta si la plantilla está aprobada (el comando corre cada minuto). */
    public const CHECK_MINUTES = 10;

    /**
     * CLIENTE (revisión): si Meta no contestó, se vuelve a preguntar al minuto siguiente. Un fallo de un momento no salta para
     * siempre la pregunta, el aviso ni las gracias: esperan (`unreachable`) hasta que Meta conteste.
     */
    public const RETRY_MINUTES = 1;

    public function __construct(private WhatsAppService $whatsapp)
    {
    }

    public static function on(string $switch): bool
    {
        try {
            return (string) (Setting::get(self::SWITCHES[$switch]['setting']) ?? '') !== '';
        } catch (\Throwable) {
            return false; // sin la tabla de configuración (o sin base): apagado
        }
    }

    /** Cómo está un interruptor, con sus plantillas (para «Piezas en la calle»). */
    public function state(string $switch, bool $askMeta = true): array
    {
        $since = (string) (Setting::get(self::SWITCHES[$switch]['setting']) ?? '');
        $templates = array_map(fn (string $name) => ['name' => $name] + ($askMeta ? $this->status($name) : ['active' => false, 'status' => 'Sin revisar.']),
            self::SWITCHES[$switch]['templates']);

        return [
            'key' => $switch,
            'label' => self::SWITCHES[$switch]['label'],
            'on' => $since !== '',
            'since' => $since !== '' ? $since : null,
            'templates' => $templates,
            // Encendido, pero sin la plantilla aprobada: no manda nada (y lo dice)
            'ready' => $since !== '' && collect($templates)->every(fn ($t) => $t['active']),
            // CLIENTE (revisión 2): las preguntas de los últimos 7 días que no salieron porque n8n todavía tiene el flujo viejo
            // (al cliente le llegó `cancelado_basico`): mientras haya, al dueño le falta importar el flujo nuevo
            'n8n_old' => $switch === 'question' ? self::oldN8nSkips() : 0,
        ];
    }

    /** Cuántas preguntas de los últimos 7 días no salieron porque ya le había llegado `cancelado_basico` de n8n (el flujo viejo). */
    public static function oldN8nSkips(): int
    {
        try {
            return \App\Support\SchemaCheck::hasTable('delivery_checks')
                ? \App\Models\DeliveryCheck::where('status', 'skipped')->where('skip_reason', 'like', 'Ya le llegó «' . DeliveryQuestion::N8N_CANCELLED . '»%')
                    ->where('updated_at', '>=', now()->subDays(7))->count()
                : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** El dueño lo enciende o lo apaga. Queda en el registro del inventario, como «Por devolver». */
    public function set(string $switch, bool $on): array
    {
        $before = $this->state($switch, false);
        if ($on !== $before['on']) {
            Setting::set(self::SWITCHES[$switch]['setting'], $on ? now()->format('Y-m-d H:i:s') : '');
            try {
                InventoryAuditLog::record($on ? "clients_{$switch}_on" : "clients_{$switch}_off", 'setting', null, ['on' => $before['on']], ['on' => $on]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->state($switch);
    }

    /**
     * Si Meta tiene aprobada la plantilla, con sus variables (y, la pregunta, con sus 3 botones en su orden). Se guarda unos
     * minutos; si Meta no contestó, solo un minuto y con `unreachable` (quien la usa espera en vez de saltarla).
     * @return array{active: bool, status: string, text?: string, language?: string, unreachable?: bool}
     */
    public function status(string $name): array
    {
        $key = "client_template_status:{$name}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $status = $this->askMeta($name);
        Cache::put($key, $status, now()->addMinutes(!empty($status['unreachable']) ? self::RETRY_MINUTES : self::CHECK_MINUTES));

        return $status;
    }

    private function askMeta(string $name): array
    {
        $list = $this->whatsapp->getMetaTemplates($name);
        if (!isset($list['data'])) {
            return ['active' => false, 'unreachable' => true, 'status' => 'No se pudo preguntar a Meta si la plantilla está activa (se vuelve a intentar al minuto).'];
        }
        // El español que tenga en Meta (se manda con ese mismo idioma); si tiene varios, el «es» a secas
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
        $expected = self::variables($name);
        if ($vars !== $expected) {
            return ['active' => false, 'status' => "La plantilla en Meta tiene {$vars} variables y el sistema le manda {$expected}: revísala."];
        }
        // El formulario sin terminar (5B): «Terminar mi pedido» (el enlace con el código al final) y «No, gracias», en ese orden. Si
        // no, el botón no abre su formulario o «No, gracias» no llega con su código: no se usa hasta que estén así
        if (\App\Services\Storefront\AbandonedMessages::isTemplate($name)) {
            $b = collect($components->firstWhere('type', 'BUTTONS')['buttons'] ?? [])->values();
            $ok = $b->count() === 2
                && strtoupper((string) ($b[0]['type'] ?? '')) === 'URL' && trim((string) ($b[0]['text'] ?? '')) === \App\Services\Storefront\AbandonedMessages::BUTTON_URL
                && preg_match('#/tienda/volver/\{\{1\}\}$#', trim((string) ($b[0]['url'] ?? '')))
                && strtoupper((string) ($b[1]['type'] ?? '')) === 'QUICK_REPLY' && trim((string) ($b[1]['text'] ?? '')) === \App\Services\Storefront\AbandonedMessages::BUTTON_NO;
            if (!$ok) {
                return ['active' => false, 'status' => 'Los botones en Meta deben ser «' . \App\Services\Storefront\AbandonedMessages::BUTTON_URL
                    . '» (Visitar sitio web, dinámico, con …/tienda/volver/{{1}}) y «' . \App\Services\Storefront\AbandonedMessages::BUTTON_NO . '» (Respuesta rápida), en ese orden.'];
            }
        }
        if ($name === self::QUESTION) {
            $buttons = collect($components->firstWhere('type', 'BUTTONS')['buttons'] ?? [])->where('type', 'QUICK_REPLY')->pluck('text')
                ->map(fn ($t) => trim((string) $t))->values()->all();
            if (count($buttons) !== 3) {
                return ['active' => false, 'status' => 'La plantilla en Meta no tiene los 3 botones de respuesta rápida.'];
            }
            // CLIENTE (revisión): el código de cada botón va por su lugar (el primero es «Sí»). Si en Meta están en otro orden o
            // con otro texto, tocar «No» mandaría el código del «Sí»: no se usa hasta que estén como los aprobó el dueño
            if ($buttons !== array_values(self::BUTTONS)) {
                return ['active' => false, 'status' => 'Los botones en Meta están en otro orden o con otro texto: deben ser «'
                    . implode('», «', self::BUTTONS) . '», en ese orden.'];
            }
        }

        return ['active' => true, 'status' => 'Activa en Meta.', 'text' => $body, 'language' => (string) ($template['language'] ?? 'es')];
    }

    /**
     * Cuántas variables manda el sistema en esa plantilla (también las del formulario sin terminar, la 5B, y la del chat de las
     * landings, duda_del_chat: solo el producto).
     */
    public static function variables(string $name): int
    {
        if (isset(self::VARIABLES[$name])) {
            return self::VARIABLES[$name];
        }
        if ($name === \App\Services\StoreChat\StoreChatWhatsapp::TEMPLATE) {
            return 1;
        }
        $n = \App\Services\Storefront\AbandonedMessages::numberOf($name);

        return $n !== null ? 2 : 0;
    }

    /** El texto aprobado de una plantilla (si Meta no deja leer el suyo). */
    public static function approvedText(string $name): string
    {
        if ($name === \App\Services\StoreChat\StoreChatWhatsapp::TEMPLATE) {
            return \App\Services\StoreChat\StoreChatWhatsapp::TEXT;
        }
        $n = \App\Services\Storefront\AbandonedMessages::numberOf($name);

        return self::TEXTS[$name] ?? ($n !== null ? \App\Services\Storefront\AbandonedMessages::TEMPLATES[$n]['text'] : '');
    }

    /** El texto que le llegó, con las variables puestas (el de Meta si se pudo leer; si no, el aprobado). */
    public function render(string $name, array $params): string
    {
        $text = (string) ($this->status($name)['text'] ?? '') ?: self::approvedText($name);

        return preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', fn ($m) => $params[(int) $m[1] - 1] ?? '', $text);
    }

    /** El primer nombre del cliente (si falta, «Cliente»: Meta no manda una variable vacía). */
    public static function firstName(?Order $order): string
    {
        $name = trim(explode(' ', trim((string) $order?->client?->first_name))[0] ?? '');
        // Un pedido de Shopify sin nombre guarda «Guest», y un lead de WhatsApp «📱 Lead …»: van como «Cliente»
        if ($name === '' || strcasecmp($name, 'Guest') === 0 || !preg_match('/\p{L}/u', $name)) {
            return 'Cliente';
        }

        return mb_substr($name, 0, 40);
    }

    /** Los productos del pedido (si no tiene, «tu pedido»). */
    public static function products(Order $order): string
    {
        $names = $order->products()->with('product')->get()
            // como n8n (check-window): el nombre para mostrar de la línea; si no tiene, el del producto
            ->map(fn ($op) => trim(preg_replace('/\p{Cf}/u', '', (string) ($op->showable_name ?: ($op->name ?: ($op->title ?: ($op->product?->showable_name ?: $op->product?->title)))))))
            ->filter()->unique()->values();

        return $names->isEmpty() ? 'tu pedido' : mb_substr($names->implode(', '), 0, 120);
    }

    /**
     * Manda una plantilla y deja en el chat lo que le llegó. Devuelve [mensaje, número en Meta o null, motivo si falló].
     * @param list<string> $params
     * @param list<array> $buttons los componentes de los botones (la pregunta)
     */
    public function send(Order $order, string $phone, string $name, array $params, array $buttons = []): array
    {
        $message = \App\Models\WhatsappMessage::create([
            'order_id' => $order->id, 'client_id' => $order->client_id, 'body' => $this->render($name, $params), 'is_from_client' => false,
            'message_type' => \App\Models\WhatsappMessage::TYPE_AUTOMATED, 'template_name' => $name, 'status' => 'sending', 'sent_at' => now(),
        ]);
        // Con el idioma que tiene en Meta (si se manda con otro, Meta no la encuentra)
        $result = $this->whatsapp->sendTemplate($phone, $name, (string) ($this->status($name)['language'] ?? 'es'),
            array_merge([['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => $p], $params)]], $buttons));
        $waId = $result['messages'][0]['id'] ?? null;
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

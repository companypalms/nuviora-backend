<?php

namespace App\Services\Attention;

use App\Constants\OrderStatus;
use App\Http\Controllers\OrderController;
use App\Models\ButtonConfirmation;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderAssignmentLog;
use App\Models\OrderProduct;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Status;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\OrderAssignedNotification;
use App\Services\Agencies\AgencyRouter;
use App\Services\Assignment\AssignOrderService;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\CommissionService;
use App\Services\CrmAssignmentService;
use App\Services\Inventory\StockCheck;
use App\Services\Logistics\Centers;
use App\Services\Orders\DeliveryCase;
use App\Services\Orders\WhatsappLocation;
use App\Support\SchemaCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * La IA como primera línea, etapa B: «Confirmar con el botón» (sin IA). El dueño, 15/12/2026, «apruebo todo» a la ficha
 * guias/trabajo/proyectos-1512/4-ia-primera-linea.md («B. Confirmar con un toque»), con las respuestas recomendadas.
 *
 * Cuando el cliente toca «Sí, confirmar pedido» en la confirmación de n8n (o en un recordatorio), el sistema confirma solo el
 * pedido que puede salir hoy, como lo haría la vendedora, y lo deja en «Asignar a agencia»:
 * 1. Solo si: el interruptor está encendido y TODOS los productos del pedido lo tienen; es a domicilio y paga al recibir; el
 *    pedido sigue en «Nuevo» o «Asignado a vendedor» y la vendedora todavía no le escribió (ni el cliente escribió antes del
 *    botón); tiene la talla de cada producto con tallas; es horario (el del equipo cruzado con el de la agencia, nunca un
 *    domingo ni un feriado, con la jornada de la tienda abierta); su ciudad tiene una agencia trabajando con stock para todo el
 *    pedido; y las plantillas están «Activa» en Meta. Si no, sigue con la vendedora, como hoy, y el pedido dice por qué.
 * 2. El pedido pasa a la cuenta «Atención automática» (AutoAccount: sin comisión, se mide en Equipo como una vendedora más) y
 *    el cliente recibe `pedido_confirmado_como_pagas`: «¿cómo vas a pagar al recibir?» con 3 botones.
 * 3. «Pago móvil» o «Efectivo»: el sistema anota el pago por el total, como la vendedora (el pago móvil con la tasa Binance
 *    del sistema: le da su cuenta y es la base del aviso «Antes de recibir» de la `.229`). «Otra forma de pago» pasa a la
 *    vendedora.
 * 4. Si el pedido no tiene ubicación, se la pide con `recordatorio_ubicacion`; la que manda por WhatsApp entra sola (`.182`).
 * 5. Con todo, pasa a «Asignar a agencia» por el mismo camino que la vendedora (OrderController: la talla, el link, el stock,
 *    la agencia por % y cupo, el centro logístico…) y el cliente recibe una respuesta corta, libre, dentro de sus 24 horas.
 * Pasa a una vendedora (la que lo tenía; si ya no trabaja, la siguiente del turno), con el motivo en el pedido y su campanita:
 * si el cliente escribe cualquier cosa (también «Modificar datos», una nota de voz o «¿eres un robot?»: nunca se le contesta
 * eso) o cambia cómo paga, si no contesta en 1 hora de trabajo, si alguien movió el pedido a mano, si al final ya no hay stock
 * en su ciudad, si algo falla, o si el dueño apaga el interruptor o le quita el producto.
 * Después de confirmado, lo que necesita una persona (una novedad que reporta la agencia, un pedido que volvió atrás, uno
 * cancelado o rechazado: ahí llega «Todavía lo quiero» de la `.229`) pasa solo a la vendedora que lo tenía, cada minuto
 * (rescue): «Atención automática» solo se queda con lo que está con la agencia o se entregó.
 * Lo que está en marcha no lo toca el cierre de la jornada (BusinessService::closingGroups): sigue al abrir, con su hora de espera.
 * Nada lo decide una IA: lo decide el botón del cliente y estas reglas. Nunca le escribe fuera de horario.
 */
class ConfirmByButton
{
    public const SWITCH = 'attention.confirm_on_at';
    public const PRODUCTS = 'attention.confirm_products';

    /** Cuánto espera una respuesta del cliente, en minutos de trabajo (dueño, pregunta 6: «1 hora, dentro del horario»). */
    public const WAIT_MINUTES = 60;

    /** Las plantillas de n8n del pedido nuevo cuyo botón «Sí, confirmar…» cuenta (por cómo empieza su nombre). */
    public const N8N_FAMILY = ['confirmacion', 'no_respondio_confirmacion', 'seguimiento_pedido_segundo_dia', 'ultimo_aviso_pedido'];

    /** Mientras el pedido está aquí, nadie lo trabajó todavía. */
    public const TAKE_FROM = [OrderStatus::NUEVO, OrderStatus::ASIGNADO_VENDEDOR];

    /** Lo que anota cada botón (el pago por el total, como la vendedora). «Efectivo» se anota en dólares, como lo cobran hoy. */
    public const METHODS = ['PAGOMOVIL' => 'PAGOMOVIL', 'EFECTIVO' => 'DOLARES_EFECTIVO'];

    public const BS_METHODS = ['PAGOMOVIL'];

    /** Un pedido del mismo cliente de estos últimos días que sigue abierto puede ser un repetido: lo revisa la vendedora. */
    public const OPEN_ORDER_DAYS = 30;

    /** Una fila en marcha sin hora de espera (el proceso se cortó a mitad) pasa a la vendedora después de estos minutos. */
    public const STUCK_MINUTES = 10;

    public function __construct(private ConfirmTemplates $templates, private AssignOrderService $business, private AgencyRouter $router)
    {
    }

    // ===== El interruptor y los productos =====

    public static function on(): bool
    {
        try {
            return SchemaCheck::hasTable('settings') && (string) (Setting::get(self::SWITCH) ?? '') !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<int> */
    public static function products(): array
    {
        try {
            $value = SchemaCheck::hasTable('settings') ? Setting::get(self::PRODUCTS) : [];
        } catch (\Throwable) {
            return [];
        }
        $ids = array_map('intval', array_filter(is_array($value) ? $value : [], fn ($v) => is_numeric($v) && (int) $v > 0));

        return array_values(array_unique($ids));
    }

    /**
     * Los pedidos que «Atención automática» está confirmando ahora. El cierre de la jornada no los toca: si no, cancelaría (o
     * devolvería a «Nuevo») un pedido que el cliente ya confirmó con el botón; siguen al abrir, con su hora de espera.
     *
     * @return list<int>
     */
    public static function activeOrderIds(): array
    {
        try {
            return SchemaCheck::hasTable('button_confirmations')
                ? ButtonConfirmation::whereIn('status', ButtonConfirmation::ACTIVE)->pluck('order_id')->map(fn ($id) => (int) $id)->values()->all()
                : [];
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** El dueño lo enciende o lo apaga. Queda en la auditoría; apagado, lo que estaba en marcha pasa a las vendedoras. */
    public function setOn(bool $on): void
    {
        $before = self::on();
        if ($on === $before) {
            return;
        }
        if ($on) {
            AutoAccount::get();
        }
        Setting::set(self::SWITCH, $on ? now()->format('Y-m-d H:i:s') : '');
        $this->audit($on ? 'auto_confirm_on' : 'auto_confirm_off', ['on' => $before], ['on' => $on]);
        if (!$on) {
            foreach ($this->activeRows() as $row) {
                $this->handOff($row, 'Se apagó «Confirmar con el botón».');
            }
        }
    }

    /** Los productos donde vale. Queda en la auditoría; el que se quita, lo que estaba en marcha pasa a las vendedoras. */
    public function setProducts(array $ids): void
    {
        $before = self::products();
        $after = array_values(array_unique(array_map('intval', array_filter($ids, fn ($v) => is_numeric($v) && (int) $v > 0))));
        sort($after);
        $sortedBefore = $before;
        sort($sortedBefore);
        if ($after === $sortedBefore) {
            return;
        }
        Setting::set(self::PRODUCTS, $after);
        $this->audit('auto_confirm_products', ['products' => $sortedBefore], ['products' => $after]);
        foreach ($this->activeRows() as $row) {
            $order = Order::find($row->order_id);
            if ($order && !$this->allEnabled($this->productIds($order), $after)) {
                $this->handOff($row, 'Le quitaste «Confirmar con el botón» a su producto.');
            }
        }
    }

    private function audit(string $action, array $before, array $after): void
    {
        try {
            InventoryAuditLog::record($action, 'setting', null, $before, $after);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ===== Lo que llega del cliente (WhatsAppWebhookController, después de guardar el mensaje y la ubicación) =====

    /**
     * @param array{0: mixed, 1: mixed}|null $location las coordenadas, si mandó su ubicación
     */
    public function onIncoming(WhatsappMessage $message, ?string $contextId, ?string $buttonId, ?string $buttonText, ?array $location = null): void
    {
        if (!SchemaCheck::hasTable('button_confirmations')) {
            return;
        }
        $isButton = trim((string) $buttonId) !== '' || trim((string) $buttonText) !== '';
        // Contesta «¿Te lo entregaron?» (de este o de otro pedido): lo anota DeliveryQuestion y es de lo privado de la .229. No
        // es que «escribió»: el pedido que se está confirmando sigue igual
        if ($isButton && $this->answersDeliveryQuestion($contextId)) {
            return;
        }
        if ($isButton && ($row = $this->rowForPayButton($contextId, $buttonId))) {
            $this->onPay($row, $buttonId, $buttonText, $message);

            return;
        }
        if ($isButton && self::isYes((string) ($buttonText ?: $buttonId)) && ($confirmation = $this->confirmationMessage($contextId))) {
            $this->onYes($confirmation, $message);

            return;
        }
        $row = $this->activeRowFor($message);
        if (!$row) {
            $this->chatToSeller($message);

            return;
        }
        if ($location !== null) {
            $this->onLocation($row, $location);

            return;
        }
        if ($isButton && self::isYes((string) ($buttonText ?: $buttonId))) {
            return; // otra vez «Sí»: ya se está confirmando
        }
        $this->handOff($row, self::wroteReason($message, $isButton ? (string) ($buttonText ?: $buttonId) : null));
    }

    /**
     * El cliente escribe después de que el sistema confirmó su pedido (por ejemplo, «¿a qué hora llega?»): el chat es de «Atención
     * automática» y nadie lo leería. Pasa a la vendedora que tenía el pedido (o a la siguiente del turno), solo el chat: el
     * pedido sigue de «Atención automática» (sin comisión) y con la agencia. Si no hay nadie en el turno, lo ve el dueño en
     * «WhatsApp CRM».
     */
    private function chatToSeller(WhatsappMessage $message): void
    {
        $client = $message->client;
        $auto = AutoAccount::id();
        if (!$client || !$message->is_from_client || !$auto || \App\Services\WhatsApp\ChatOwner::of($client) !== $auto) {
            return;
        }
        $row = ButtonConfirmation::where('client_id', $client->id)->orderByDesc('id')->first();
        $to = $this->sellerFrom($row?->from_agent_id ? (int) $row->from_agent_id : null);
        if (!$to) {
            return;
        }
        CrmAssignmentService::giveChat($client, $to, \App\Models\WhatsappChatHandoff::AUTO, $auto);
        $order = $row ? Order::with('status')->find($row->order_id) : null;
        if ($order) {
            $status = (string) $order->status?->description;
            $where = match (true) {
                $status === OrderStatus::ENTREGADO => 'ya se entregó',
                in_array($status, self::KEEP, true) => "sigue con la agencia («{$status}»)",
                default => "está en «{$status}»",
            };
            $this->log($order, 'auto_confirm_chat', "El cliente escribió después de que el sistema confirmó su pedido: el chat pasó a {$to->names}.");
            try {
                $to->notify(new OrderAssignedNotification($order, "El cliente de {$order->name} te escribió por WhatsApp: el pedido lo confirmó la atención automática y {$where}. Contéstale en «WhatsApp CRM»."));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** Si el mensaje contesta a una pregunta «¿Te lo entregaron?» (Clients\DeliveryQuestion), de cualquier pedido. */
    private function answersDeliveryQuestion(?string $contextId): bool
    {
        return $contextId !== null && trim($contextId) !== '' && SchemaCheck::hasTable('delivery_checks')
            && \App\Models\DeliveryCheck::where('wa_id', $contextId)->exists();
    }

    /** «Sí, confirmar pedido», «Si, confirmar pedido», «Si, Confirmar datos» (los botones de la confirmación y de los recordatorios). */
    public static function isYes(string $text): bool
    {
        return (bool) preg_match('/^si,?\s*confirmar\b/u', Str::lower(Str::ascii(trim($text))));
    }

    public static function isN8nFamily(?string $template): bool
    {
        foreach (self::N8N_FAMILY as $prefix) {
            if ($template !== null && str_starts_with($template, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function wroteReason(WhatsappMessage $message, ?string $button): string
    {
        if ($button !== null) {
            return Str::lower(Str::ascii($button)) === 'modificar datos'
                ? 'Tocó «Modificar datos»: quiere cambiar algo del pedido.'
                : 'Tocó «' . mb_substr($button, 0, 40) . '»: léelo en el chat.';
        }

        return !empty($message->media) ? 'Mandó una foto, un audio o un archivo: míralo en el chat.' : 'Escribió en el chat: léelo y contéstale.';
    }

    /** El mensaje nuestro (de n8n, del pedido nuevo) al que contestó con el botón. */
    private function confirmationMessage(?string $contextId): ?WhatsappMessage
    {
        if (!$contextId) {
            return null;
        }
        $message = WhatsappMessage::where('message_id', $contextId)->where('is_from_client', false)->whereNotNull('order_id')->latest('id')->first();

        return $message && self::isN8nFamily($message->template_name) ? $message : null;
    }

    private function rowForPayButton(?string $contextId, ?string $buttonId): ?ButtonConfirmation
    {
        if (preg_match('/^COMOPAGA\|(\d+)\|/', trim((string) $buttonId), $m)) {
            return ButtonConfirmation::find((int) $m[1]);
        }

        return $contextId ? ButtonConfirmation::where('pay_wa_id', $contextId)->first() : null;
    }

    /** La que está en marcha para el cliente que escribe (por su registro o por los últimos 10 dígitos de su teléfono). */
    private function activeRowFor(WhatsappMessage $message): ?ButtonConfirmation
    {
        $phone = self::last10((string) $message->client?->phone);

        return ButtonConfirmation::whereIn('status', ButtonConfirmation::ACTIVE)->orderByDesc('id')->get()
            ->first(fn (ButtonConfirmation $r) => (int) $r->client_id === (int) $message->client_id || ($phone !== '' && self::last10((string) $r->phone) === $phone));
    }

    private static function last10(string $phone): string
    {
        return substr(preg_replace('/\D/', '', $phone), -10);
    }

    // ===== 1 y 2: el «Sí» =====

    private function onYes(WhatsappMessage $confirmation, WhatsappMessage $tap): void
    {
        if (!self::on()) {
            return; // apagado: como hoy
        }
        $order = Order::with(['status', 'client'])->find($confirmation->order_id);
        $enabled = self::products();
        $productIds = $order ? $this->productIds($order) : [];
        if (!$order || $productIds === [] || array_intersect($productIds, $enabled) === []) {
            return; // ningún producto suyo lo tiene: como hoy, sin rastro
        }
        // Solo desde el teléfono del pedido (el botón de otro cliente no confirma este pedido)
        if (self::last10((string) $tap->client?->phone) !== self::last10((string) $order->client?->phone)) {
            return;
        }
        Cache::lock("button-confirm:{$order->id}", 30)->block(10, function () use ($order, $confirmation, $tap, $productIds, $enabled) {
            if (ButtonConfirmation::where('order_id', $order->id)->exists()) {
                return; // una vez por pedido (otro toque, o Meta lo reenvía)
            }
            $order->refresh()->load(['status', 'client']);
            $why = $this->whyNot($order, $tap, $productIds, $enabled);
            $row = ButtonConfirmation::create([
                'order_id' => $order->id, 'client_id' => $order->client_id, 'phone' => $order->client?->phone,
                'status' => $why === null ? ButtonConfirmation::WAITING_PAY : ButtonConfirmation::SKIPPED, 'reason' => $why,
                'from_agent_id' => $order->agent_id, 'to_agent_id' => $why === null ? null : $order->agent_id,
                'tap_message_id' => $tap->id, 'confirmation_message_id' => $confirmation->id,
                // La hora de espera desde ya: si el proceso se corta antes de mandar la pregunta, igual pasa a la vendedora (run)
                'due_at' => $why === null ? $this->dueAfter($order, now(), self::WAIT_MINUTES) : null,
            ]);
            if ($why !== null) {
                $this->log($order, 'auto_confirm_skipped', "El cliente tocó «Sí, confirmar pedido», pero el sistema no lo confirmó solo: {$why} Atiéndelo tú, como siempre.");

                return;
            }
            $this->take($row, $order);
        });
    }

    /** Por qué no se confirma solo (null: se puede). En este orden: lo primero que falla es lo que se dice. */
    private function whyNot(Order $order, WhatsappMessage $tap, array $productIds, array $enabled): ?string
    {
        $status = (string) $order->status?->description;
        $anchor = WhatsappMessage::where('order_id', $order->id)->where('is_from_client', false)->get(['template_name', 'sent_at'])
            ->filter(fn ($m) => self::isN8nFamily($m->template_name))->min('sent_at');

        return match (true) {
            !$this->allEnabled($productIds, $enabled) => 'No todos sus productos tienen «Confirmar con el botón».',
            DeliveryCase::forOrder($order)['case'] !== DeliveryCase::HOME_COD => 'No es un pedido a domicilio que paga al recibir.',
            !in_array($status, self::TAKE_FROM, true) => "Ya está en «{$status}»: lo trabaja la vendedora.",
            trim((string) $order->client?->phone) === '' => 'El pedido no tiene teléfono.',
            // Un repetido (pidió otra vez lo mismo) o uno de prueba: hoy la vendedora lo ve y lo cancela; solo saldrían dos entregas
            ($other = $this->otherOpenOrder($order)) !== null => "Tiene otro pedido en marcha ({$other}): revisa con el cliente si es repetido.",
            // «Guardar Pagos» borra los de antes: lo que ya está anotado lo revisa la vendedora
            $order->payments()->exists() => 'Ya tiene pagos anotados: los revisa la vendedora.',
            $anchor !== null && WhatsappMessage::where('client_id', $order->client_id)->where('message_type', WhatsappMessage::TYPE_AGENT)
                ->where('sent_at', '>=', $anchor)->exists() => 'La vendedora ya le escribió.',
            $anchor !== null && WhatsappMessage::where('client_id', $order->client_id)->where('is_from_client', true)
                ->where('sent_at', '>=', $anchor)->where('id', '!=', $tap->id)->exists() => 'El cliente escribió antes de tocar el botón: léelo en el chat.',
            ($size = $this->missingSize($order)) !== null => $size,
            !$this->openNow($order) => 'Lo tocó fuera de horario (de noche, un domingo, un feriado o con la jornada cerrada).',
            ($place = $this->deliverable($order)) !== null => $place,
            ($tpl = $this->templatesProblem($order)) !== null => $tpl,
            default => null,
        };
    }

    /** El pedido pasa a «Atención automática» y el cliente recibe la pregunta de cómo paga. */
    private function take(ButtonConfirmation $row, Order $order): void
    {
        $account = AutoAccount::get();
        $seller = $order->agent_id ? User::find($order->agent_id) : null;
        $order->agent_id = $account->id;
        if ($order->status?->description === OrderStatus::NUEVO && ($assigned = Status::where('description', OrderStatus::ASIGNADO_VENDEDOR)->value('id'))) {
            $order->status_id = $assigned;
        }
        $order->save();
        OrderAssignmentLog::create(['order_id' => $order->id, 'agent_id' => $account->id, 'strategy' => 'auto_attention', 'assigned_by' => null,
            'meta' => ['reason' => 'button_confirm', 'from_agent_id' => $row->from_agent_id]]);
        $this->log($order, 'auto_confirm_taken', 'El cliente tocó «Sí, confirmar pedido»: el sistema lo confirmó y lo pasó a «Atención automática», que le pregunta cómo va a pagar.'
            . ($seller ? " Si no contesta en 1 hora de trabajo, o escribe algo, vuelve a {$seller->names}." : ' Si no contesta en 1 hora de trabajo, o escribe algo, pasa a una vendedora.'));

        [, $waId, $error] = $this->templates->send($order, ConfirmTemplates::PAY, [ClientTemplates::firstName($order), ClientTemplates::products($order)],
            ConfirmTemplates::payButtons($row->id));
        if (!$waId) {
            $this->handOff($row, "No salió la pregunta de cómo va a pagar ({$error}).");

            return;
        }
        $row->update(['pay_wa_id' => $waId, 'due_at' => $this->dueAfter($order, now(), self::WAIT_MINUTES)]);
    }

    // ===== 3: cómo paga =====

    private function onPay(ButtonConfirmation $row, ?string $buttonId, ?string $buttonText, WhatsappMessage $message): void
    {
        Cache::lock("button-confirm:{$row->order_id}", 30)->block(10, function () use ($row, $buttonId, $buttonText, $message) {
            $row->refresh();
            $code = $this->payCode($row, $buttonId, $buttonText);
            if ($row->status !== ButtonConfirmation::WAITING_PAY) {
                $this->payAgain($row, $code, $message); // ya contestó (o ya pasó a una vendedora) y toca otro botón

                return;
            }
            // Si alguien lo movió a mano mientras esperaba (lo canceló, lo programó para otro día…), su botón no lo pisa
            $order = Order::with(['status', 'client'])->find($row->order_id);
            if (!$this->stillOurs($order)) {
                $this->reconcile($row);

                return;
            }
            if ($code === null) {
                $this->handOff($row, 'Tocó un botón que no coincide con su texto: míralo en el chat.');

                return;
            }
            $row->update(['pay_method' => $code, 'pay_answered_at' => now()]);
            if ($code === 'OTRA') {
                $this->handOff($row, 'Eligió «Otra forma de pago».');

                return;
            }
            $problem = $this->recordPayment($order, $code);
            if ($problem !== null) {
                $this->handOff($row, "No se pudo anotar el pago: {$problem}");

                return;
            }
            $this->log($order, 'auto_confirm_paid', 'El cliente eligió «' . ConfirmTemplates::BUTTONS[$code] . '» en WhatsApp: quedó anotado el pago por el total.');
            $this->afterPay($row, $order->fresh(['status', 'client']));
        });
    }

    /**
     * Vuelve a tocar un botón de cómo paga (los de la plantilla se pueden tocar otra vez). El mismo: nada cambia. Otro: lo que
     * anotó el sistema ya no vale y los pagos los ve una persona (como «Otra forma de pago»). Si todavía se estaba confirmando,
     * pasa el pedido; si ya está con la agencia, el pedido (y con él su chat), para que la vendedora corrija el pago antes de
     * «Antes de recibir». En lo demás (ya entregado, o ya era de la vendedora) es un mensaje más del chat.
     */
    private function payAgain(ButtonConfirmation $row, ?string $code, WhatsappMessage $message): void
    {
        if ($code !== null && $code === $row->pay_method) {
            return;
        }
        $order = Order::with(['status', 'client'])->find($row->order_id);
        $before = ConfirmTemplates::BUTTONS[$row->pay_method] ?? null;
        $live = $row->isActive() || ($row->status === ButtonConfirmation::DONE && $order && AutoAccount::is($order->agent_id)
            && $order->status?->description !== OrderStatus::ENTREGADO);
        if (!$order || $before === null || !isset(self::METHODS[$row->pay_method]) || !$live) {
            $this->chatToSeller($message);

            return;
        }
        $now = $code !== null ? ConfirmTemplates::BUTTONS[$code] : 'otro botón';
        $reason = "Tocó «{$now}» después de elegir «{$before}» (anotado en el pedido): confirma con él cómo va a pagar y corrige el pago.";
        if ($row->isActive()) {
            $this->handOff($row, $reason, $this->locationText($order));

            return;
        }
        $this->giveToSeller($order, $row->from_agent_id ? (int) $row->from_agent_id : null, $reason);
    }

    /** Sigue de «Atención automática» y como lo tomó (nadie lo movió a mano). */
    private function stillOurs(?Order $order): bool
    {
        return $order !== null && AutoAccount::is($order->agent_id) && in_array((string) $order->status?->description, self::TAKE_FROM, true);
    }

    /** El código del botón (por el que viaja en él y su texto). Si el código dice un botón y el texto otro, null. */
    private function payCode(ButtonConfirmation $row, ?string $buttonId, ?string $buttonText): ?string
    {
        $byText = array_search(trim((string) $buttonText), ConfirmTemplates::BUTTONS, true);
        if (preg_match('/^COMOPAGA\|(\d+)\|(PAGOMOVIL|EFECTIVO|OTRA)$/', trim((string) $buttonId), $m)) {
            if ((int) $m[1] !== (int) $row->id || (trim((string) $buttonText) !== '' && $byText !== $m[2])) {
                return null;
            }

            return $m[2];
        }

        return $byText === false ? null : $byText;
    }

    /** Anota el pago por el total, como la vendedora («Guardar Pagos»), con la cuenta «Atención automática». */
    private function recordPayment(Order $order, string $code): ?string
    {
        $method = self::METHODS[$code];
        $rate = (float) (Setting::get('rate_binance_usd', 0) ?? 0);
        $payment = ['method' => $method, 'amount' => round((float) $order->current_total_price, 2)];
        if (in_array($code, self::BS_METHODS, true) && $rate > 0) {
            $payment['rate'] = $rate;
        }
        if ($payment['amount'] <= 0) {
            return 'el pedido no tiene total.';
        }
        try {
            $response = $this->asAccount(fn () => app(OrderController::class)->updatePayment(Request::create("/api/orders/{$order->id}/payment", 'PUT', ['payments' => [$payment]]), $order));
        } catch (\Throwable $e) {
            report($e);

            return 'el sistema no lo guardó.';
        }
        $data = method_exists($response, 'getData') ? (array) $response->getData(true) : [];

        return !empty($data['status']) ? null : (string) ($data['message'] ?? 'el sistema no lo guardó.');
    }

    private function afterPay(ButtonConfirmation $row, Order $order): void
    {
        if (OrderController::locationProblem($order) === null) {
            $this->toAgency($row, $order);

            return;
        }
        // Contestó con todo cerrado (de noche): la ubicación se le pide al abrir (run), nunca fuera de horario
        if (!$this->openNow($order)) {
            $row->update(['status' => ButtonConfirmation::WAITING_LOCATION, 'location_asked_at' => null, 'due_at' => null]);

            return;
        }
        $this->askLocation($row, $order);
    }

    /** Le pide la ubicación con `recordatorio_ubicacion` y espera 1 hora de trabajo. */
    private function askLocation(ButtonConfirmation $row, Order $order): void
    {
        // Las mismas variables que la del pago por adelantado (.182): el nombre y el número del pedido
        [, $waId, $error] = $this->templates->send($order, ConfirmTemplates::LOCATION,
            [ClientTemplates::firstName($order), trim((string) $order->name) ?: 'tu pedido']);
        if (!$waId) {
            $this->handOff($row, "No salió el mensaje que le pide la ubicación ({$error}).");

            return;
        }
        $row->update(['status' => ButtonConfirmation::WAITING_LOCATION, 'location_asked_at' => now(), 'due_at' => $this->dueAfter($order, now(), self::WAIT_MINUTES)]);
    }

    // ===== 4: la ubicación =====

    private function onLocation(ButtonConfirmation $row, array $location): void
    {
        Cache::lock("button-confirm:{$row->order_id}", 30)->block(10, function () use ($row, $location) {
            $row->refresh();
            if (!in_array($row->status, [ButtonConfirmation::WAITING_PAY, ButtonConfirmation::WAITING_LOCATION], true)) {
                return;
            }
            $order = Order::with(['status', 'client'])->find($row->order_id);
            if (!$this->stillOurs($order)) {
                $this->reconcile($row); // alguien lo movió a mano mientras la esperaba: la ubicación no lo manda a la agencia

                return;
            }
            // El webhook la puso en el pedido abierto más nuevo del cliente; si es otro, va a este (si no tenía)
            if (trim((string) $order->location) === '') {
                app(WhatsappLocation::class)->apply($order, $location[0] ?? null, $location[1] ?? null);
                $order->refresh();
            }
            $row->update(['location_at' => now()]);
            if ($row->status === ButtonConfirmation::WAITING_LOCATION && OrderController::locationProblem($order) === null) {
                $this->toAgency($row, $order->fresh(['status', 'client']));
            }
        });
    }

    // ===== 5: a la agencia =====

    private function toAgency(ButtonConfirmation $row, Order $order): void
    {
        if (!$this->openNow($order)) {
            if ($row->status !== ButtonConfirmation::READY) {
                $row->update(['status' => ButtonConfirmation::READY, 'due_at' => null]);
                $this->log($order, 'auto_confirm_ready', 'Ya tiene cómo paga y su ubicación: pasa a «Asignar a agencia» apenas abra el horario.');
            }

            return;
        }
        // El stock y la agencia se revisaron al tocar «Sí»; desde entonces pudo pasar hasta una hora de trabajo (o la noche). Sin
        // esto, un pedido sin agencia con stock pasaba igual a «Asignar a agencia», sin agencia y sin nadie que lo viera
        if (($place = $this->deliverable($order)) !== null) {
            $this->handOff($row, "No pasó a «Asignar a agencia»: {$place}");

            return;
        }
        try {
            $response = $this->asAccount(fn () => app(OrderController::class)->updateStatus(
                Request::create("/api/orders/{$order->id}/status", 'PUT', ['status' => OrderStatus::ASIGNAR_A_AGENCIA]), $order, app(CommissionService::class)));
        } catch (\Throwable $e) {
            report($e);
            $response = null;
        }
        $data = $response && method_exists($response, 'getData') ? (array) $response->getData(true) : [];
        $order->refresh()->load(['status', 'client']);
        if (empty($data['status']) || $order->status?->description !== OrderStatus::ASIGNAR_A_AGENCIA) {
            $this->handOff($row, 'No pasó a «Asignar a agencia»: ' . rtrim((string) ($data['message'] ?? 'el sistema no lo dejó.'), '.') . '.');

            return;
        }
        // Sin agencia ni centro logístico nadie lo entrega: que lo vea la vendedora (y al cliente no se le dice que va en camino)
        if (!$order->agency_id && !$order->warehouse_id) {
            $this->handOff($row, 'Pasó a «Asignar a agencia», pero quedó sin agencia: elígela tú.');

            return;
        }
        $row->update(['status' => ButtonConfirmation::DONE, 'done_at' => now(), 'due_at' => null]);
        $this->log($order, 'auto_confirm_done', 'La atención automática lo pasó a «Asignar a agencia»: el cliente confirmó con el botón, eligió «'
            . (ConfirmTemplates::BUTTONS[$row->pay_method] ?? $row->pay_method) . '» y su ubicación está en el pedido.');
        // La respuesta corta, libre: solo dentro de las 24 horas que abrió el cliente
        if ($order->client && $order->client->isWhatsappWindowOpen()) {
            try {
                $this->templates->sendText($order, ConfirmTemplates::fill(ConfirmTemplates::DONE_TEXT, [ClientTemplates::firstName($order)]));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    // ===== Pasa a una vendedora =====

    /**
     * Vuelve a la vendedora que lo tenía (si ya no trabaja, a la siguiente del turno; si no hay, a «Nuevo» para el reparto).
     * $extra: lo que se le dice además del motivo (si no, lo que ya hizo el cliente y lo que falta).
     */
    public function handOff(ButtonConfirmation $row, string $reason, ?string $extra = null): void
    {
        $row->refresh();
        if (!$row->isActive()) {
            return;
        }
        $order = Order::with(['status', 'client'])->find($row->order_id);
        $to = null;
        if ($order && AutoAccount::is($order->agent_id)) {
            $to = $this->giveToSeller($order, $row->from_agent_id, $reason, $extra ?? $this->missingText($row, $order));
        }
        $row->update(['status' => ButtonConfirmation::SELLER, 'reason' => mb_substr($reason, 0, 500), 'to_agent_id' => $to?->id, 'handed_at' => now(), 'due_at' => null]);
    }

    /**
     * El pedido de «Atención automática» pasa a una persona: la vendedora que lo tenía (si ya no trabaja, la siguiente del turno);
     * si no hay nadie, queda sin vendedora para el reparto (de «Asignado a vendedor» vuelve a «Nuevo»). Con el motivo en el
     * historial y su campanita; uno cancelado o rechazado, sin campanita: todavía no hay nada que hacer, y si el cliente toca
     * «Todavía lo quiero» (.229) el aviso le llega a ella, que es quien lo puede reabrir. Devuelve a quién pasó.
     */
    private function giveToSeller(Order $order, ?int $from, string $reason, string $extra = ''): ?User
    {
        $to = $this->sellerFrom($from);
        $text = trim("{$reason} {$extra}");
        $quiet = in_array((string) $order->status?->description, [OrderStatus::CANCELADO, OrderStatus::RECHAZADO], true);
        if ($to) {
            $order->agent_id = $to->id;
            $order->save();
            OrderAssignmentLog::create(['order_id' => $order->id, 'agent_id' => $to->id, 'strategy' => 'auto_attention', 'assigned_by' => null,
                'meta' => ['reason' => 'button_confirm_handoff', 'why' => $reason]]);
            if (!$quiet) {
                try {
                    $to->notify(new OrderAssignedNotification($order, "Te lo pasó la atención automática ({$order->name}): {$text}"));
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        } else {
            $order->agent_id = null;
            if (($new = Status::where('description', OrderStatus::NUEVO)->value('id')) && $order->status?->description === OrderStatus::ASIGNADO_VENDEDOR) {
                $order->status_id = $new;
            }
            $order->save();
        }
        $this->log($order, 'auto_confirm_handoff', 'La atención automática se lo pasó a ' . ($to ? $to->names : 'la siguiente vendedora del reparto') . ": {$text}");

        return $to;
    }

    private function sellerFrom(?int $from): ?User
    {
        $before = $from ? User::find($from) : null;
        if ($before && !$before->isDeactivated() && !AutoAccount::is($before->id)) {
            return $before;
        }

        return CrmAssignmentService::nextAgent();
    }

    /** Lo que ya hizo el cliente y lo que falta, para la vendedora. */
    private function missingText(ButtonConfirmation $row, Order $order): string
    {
        $paid = $row->pay_method && isset(self::METHODS[$row->pay_method]);

        return ($paid ? 'Ya eligió «' . ConfirmTemplates::BUTTONS[$row->pay_method] . '» (anotado en el pedido).' : 'Falta saber cómo va a pagar.')
            . ' ' . $this->locationText($order);
    }

    private function locationText(Order $order): string
    {
        return OrderController::locationProblem($order) === null ? 'Su ubicación ya está en el pedido.' : 'Falta su ubicación.';
    }

    // ===== Cada minuto (atencion:confirmar) =====

    /** @return array{done: int, seller: int, waiting: int, items: list<string>} */
    public function run(bool $dryRun = false): array
    {
        $out = ['done' => 0, 'seller' => 0, 'waiting' => 0, 'items' => []];
        if (!SchemaCheck::hasTable('button_confirmations')) {
            return $out;
        }
        $on = self::on();
        foreach ($this->activeRows() as $row) {
            $order = Order::with(['status', 'client'])->find($row->order_id);
            $label = $order?->name ?? "#{$row->order_id}";
            $why = $this->decide($row, $order, $on);
            if ($why === null) {
                $out['waiting']++;
                continue;
            }
            $out['items'][] = "{$label}: " . match ($why) {
                'reconcile' => 'ya no es de «Atención automática»',
                'ready' => 'listo para la agencia',
                'ask' => 'se le pide la ubicación (abrió el horario)',
                default => $why,
            };
            if ($dryRun) {
                continue;
            }
            Cache::lock("button-confirm:{$row->order_id}", 30)->block(10, function () use ($row, $on, &$out) {
                $row->refresh();
                if (!$row->isActive()) {
                    return;
                }
                // Otra vez, ya con el candado: mientras esperaba, el cliente pudo contestar o el pedido pudo cambiar
                $order = Order::with(['status', 'client'])->find($row->order_id);
                $why = $this->decide($row, $order, $on);
                if ($why === null) {
                    $out['waiting']++;

                    return;
                }
                if ($why === 'reconcile') {
                    $this->reconcile($row);
                    $out['seller']++;
                } elseif ($why === 'ask') {
                    $this->askLocation($row, $order);
                    $out[$row->fresh()->status === ButtonConfirmation::SELLER ? 'seller' : 'waiting']++;
                } elseif ($why === 'ready') {
                    $this->toAgency($row, $order);
                    $row->refresh();
                    $out[$row->status === ButtonConfirmation::DONE ? 'done' : ($row->status === ButtonConfirmation::READY ? 'waiting' : 'seller')]++;
                } else {
                    $this->handOff($row, $why);
                    $out['seller']++;
                }
            });
        }
        $this->rescue($dryRun, $out);

        return $out;
    }

    /**
     * Qué toca con una fila en marcha (null: seguir esperando). 'reconcile', 'ready' y 'ask' son pasos; lo demás es el motivo
     * con que pasa a la vendedora.
     */
    private function decide(ButtonConfirmation $row, ?Order $order, bool $on): ?string
    {
        return match (true) {
            !$on => 'Se apagó «Confirmar con el botón».',
            !$this->stillOurs($order) => 'reconcile',
            !$this->allEnabled($this->productIds($order), self::products()) => 'Le quitaste «Confirmar con el botón» a su producto.',
            $row->status === ButtonConfirmation::READY => 'ready',
            $row->status === ButtonConfirmation::WAITING_LOCATION && $row->location_asked_at === null
                => trim((string) $order->location) !== '' ? 'ready' : ($this->openNow($order) ? 'ask' : null),
            // Sin hora de espera (el proceso se cortó a mitad): nunca se queda esperando para siempre
            $row->due_at === null => $row->created_at !== null && $row->created_at->lte(now()->subMinutes(self::STUCK_MINUTES))
                ? 'Algo falló mientras se confirmaba: atiéndelo tú.' : null,
            $row->due_at->lte(now()) => match (true) {
                $row->status === ButtonConfirmation::WAITING_PAY && !$row->pay_wa_id => 'No le llegó la pregunta de cómo va a pagar (algo falló al mandarla): llámalo.',
                $row->status === ButtonConfirmation::WAITING_PAY => 'No contestó cómo va a pagar en 1 hora de trabajo: llámalo.',
                default => 'No mandó su ubicación en 1 hora de trabajo: llámalo o pídesela.',
            },
            default => null,
        };
    }

    /**
     * Lo que «Atención automática» puede tener sin que nadie lo mire: lo que ya está con la agencia o entregado. Lo demás (una
     * novedad que reportó la agencia, uno cancelado o rechazado, un pedido que volvió atrás al reabrir la jornada, uno que
     * alguien le pasó a mano) necesita una persona: la ficha aprobada, «hay una novedad → «Novedades», «Novedad Solucionada»,
     * «Sin Stock», «Cancelado» o «Rechazado»».
     */
    public const KEEP = [OrderStatus::ASIGNAR_A_AGENCIA, OrderStatus::ASIGNAR_REPARTIDOR, OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::EN_RUTA,
        OrderStatus::ENTREGADO, OrderStatus::PENDIENTE_AGENCIA];

    /** Cada minuto: ningún pedido de «Atención automática» que necesite una persona se queda sin vendedora. */
    private function rescue(bool $dryRun, array &$out): void
    {
        $auto = AutoAccount::id();
        if (!$auto) {
            return;
        }
        $keep = Status::whereIn('description', self::KEEP)->pluck('id');
        $active = ButtonConfirmation::whereIn('status', ButtonConfirmation::ACTIVE)->pluck('order_id');
        $orders = Order::with(['status', 'client'])->where('agent_id', $auto)->whereNotIn('status_id', $keep)->whereNotIn('id', $active)
            ->orderBy('id')->limit(100)->get();
        foreach ($orders as $order) {
            $status = (string) $order->status?->description;
            $out['items'][] = "{$order->name}: está en «{$status}» y necesita una vendedora";
            if ($dryRun) {
                continue;
            }
            Cache::lock("button-confirm:{$order->id}", 30)->block(10, function () use ($order, &$out) {
                $order->refresh()->load(['status', 'client']);
                if (!AutoAccount::is($order->agent_id) || ButtonConfirmation::where('order_id', $order->id)->whereIn('status', ButtonConfirmation::ACTIVE)->exists()) {
                    return;
                }
                $status = (string) $order->status?->description;
                $from = ButtonConfirmation::where('order_id', $order->id)->value('from_agent_id');
                $this->giveToSeller($order, $from ? (int) $from : null, match ($status) {
                    OrderStatus::NOVEDADES => 'La agencia reportó una novedad: resuélvela con el cliente.',
                    OrderStatus::CANCELADO => 'Se canceló: queda a tu nombre por si el cliente todavía lo quiere.',
                    OrderStatus::RECHAZADO => 'El cliente lo rechazó en la puerta: queda a tu nombre por si todavía lo quiere.',
                    default => "Está en «{$status}»: necesita una vendedora.",
                });
                $out['seller']++;
            });
        }
    }

    /**
     * Alguien cambió el pedido por su lado (lo tomó una vendedora, lo canceló o lo programó el dueño, le quitaron la vendedora).
     * Si sigue de «Atención automática» en un estado que necesita una persona, pasa a la vendedora tal como quedó.
     */
    private function reconcile(ButtonConfirmation $row): void
    {
        $order = Order::with('status')->find($row->order_id);
        $status = (string) $order?->status?->description;
        if ($order && AutoAccount::is($order->agent_id) && !in_array($status, self::KEEP, true)) {
            $this->handOff($row, "Alguien lo pasó a «{$status}» a mano.");

            return;
        }
        $reason = match (true) {
            $order === null => 'El pedido ya no existe.',
            $order->agent_id === null => "Quedó sin vendedora en «{$status}»: vuelve a repartirse.",
            !AutoAccount::is($order->agent_id) => 'Lo tomó ' . (User::find($order->agent_id)?->names ?? 'otra persona') . ' a mano.',
            default => "Alguien lo pasó a «{$status}» a mano.",
        };
        $row->update(['status' => ButtonConfirmation::SELLER, 'reason' => $reason, 'to_agent_id' => $order && !AutoAccount::is($order->agent_id) ? $order->agent_id : null,
            'handed_at' => now(), 'due_at' => null]);
    }

    /** @return \Illuminate\Support\Collection<int, ButtonConfirmation> */
    private function activeRows()
    {
        return SchemaCheck::hasTable('button_confirmations')
            ? ButtonConfirmation::whereIn('status', ButtonConfirmation::ACTIVE)->orderBy('id')->limit(200)->get()
            : collect();
    }

    // ===== Las reglas que se repiten =====

    /** @return list<int> */
    private function productIds(Order $order): array
    {
        return OrderProduct::where('order_id', $order->id)->whereNotNull('product_id')->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function allEnabled(array $productIds, array $enabled): bool
    {
        return $productIds !== [] && array_diff($productIds, $enabled) === [];
    }

    /**
     * Otro pedido del mismo cliente (por su registro o por los últimos 10 dígitos de su teléfono) de los últimos
     * OPEN_ORDER_DAYS días que no se entregó, ni se canceló, ni se rechazó: su nombre, o null si no hay.
     */
    private function otherOpenOrder(Order $order): ?string
    {
        $clients = [(int) $order->client_id];
        $last10 = self::last10((string) $order->client?->phone);
        if (strlen($last10) >= 7) {
            $clients = array_merge($clients, \App\Models\Client::where('phone', 'like', "%{$last10}")->pluck('id')->map(fn ($id) => (int) $id)->all());
        }
        $closed = Status::whereIn('description', [OrderStatus::ENTREGADO, OrderStatus::CANCELADO, OrderStatus::RECHAZADO])->pluck('id');
        $other = Order::whereIn('client_id', array_values(array_unique(array_filter($clients))))->where('id', '!=', $order->id)
            ->whereNotIn('status_id', $closed)->where('created_at', '>=', now()->subDays(self::OPEN_ORDER_DAYS))
            ->orderByDesc('id')->first(['id', 'name']);

        return $other ? (trim((string) $other->name) ?: "#{$other->id}") : null;
    }

    /** Como «Asignar a agencia» de la vendedora (OrderController::missingSizeMessage): la talla de cada producto con tallas. */
    private function missingSize(Order $order): ?string
    {
        $lines = OrderProduct::where('order_id', $order->id)->whereNull('variant_id')->get(['product_id', 'title', 'showable_name']);
        if ($lines->isEmpty()) {
            return null;
        }
        $withSizes = ProductVariant::whereIn('product_id', $lines->pluck('product_id')->filter()->unique())->where('is_active', true)->distinct()->pluck('product_id')->all();
        $names = $lines->filter(fn ($l) => in_array($l->product_id, $withSizes))->map(fn ($l) => $l->showable_name ?: $l->title)->unique()->values();

        return $names->isEmpty() ? null : 'Le falta la talla de ' . $names->implode(', ') . ': la elige la vendedora con el cliente.';
    }

    /** La agencia que entrega el pedido (o la principal de su ciudad), como n8n (check-window). */
    private function agencyFor(Order $order): ?User
    {
        $id = $order->agency_id ?: $this->router->cityFor($order)?->agency_id;

        return $id ? User::find($id) : null;
    }

    /**
     * Si ahora se trabaja para este pedido: el horario de la regla 18 de secciones/whatsapp-y-n8n (el del equipo, de lunes a
     * sábado de 8:00 a 19:00, cruzado con el de su agencia; nunca un domingo ni un feriado, DeliveryQuestion::windowToday) y la
     * jornada de su tienda abierta.
     */
    public function openNow(Order $order): bool
    {
        $now = now();
        $window = DeliveryQuestion::windowToday($this->agencyFor($order), $now);
        $hour = $now->hour + $now->minute / 60;
        if ($window === null || $hour < $window[0] || $hour >= $window[1]) {
            return false;
        }

        return !$order->shop_id || $this->business->isBusinessOpen($order->shop_id);
    }

    /** El momento en que se cumplen $minutes minutos de trabajo desde $from (saltando las noches, los domingos y los feriados). */
    public function dueAfter(Order $order, Carbon $from, int $minutes): Carbon
    {
        $agency = $this->agencyFor($order);
        $left = $minutes;
        for ($i = 0; $i <= 14; $i++) {
            $day = $from->copy()->startOfDay()->addDays($i);
            $window = DeliveryQuestion::windowToday($agency, $day->copy()->setTime(12, 0));
            if ($window === null) {
                continue;
            }
            $start = $day->copy()->addMinutes((int) round($window[0] * 60));
            $end = $day->copy()->addMinutes((int) round($window[1] * 60));
            $begin = $start->max($from);
            if ($begin->gte($end)) {
                continue;
            }
            $available = (int) $begin->diffInMinutes($end);
            if ($available >= $left) {
                return $begin->copy()->addMinutes($left);
            }
            $left -= $available;
        }

        return $from->copy()->addMinutes($minutes);
    }

    /** Si hay quien lo entregue hoy: el centro logístico de su ciudad con stock, o una agencia de su ciudad trabajando con stock. */
    private function deliverable(Order $order): ?string
    {
        if ($waits = app(\App\Services\Inventory\InventoryPause::class)->orderStop($order)) {
            return mb_strtoupper(mb_substr($waits, 0, 1)) . mb_substr($waits, 1) . '.'; // 23/12/2026
        }
        $center = app(Centers::class)->forOrder($order);
        if ($center) {
            return $center->warehouse_id && app(StockCheck::class)->at($order, (int) $center->warehouse_id)['ok']
                ? null : 'El centro logístico de su ciudad no tiene stock para todo el pedido.';
        }
        if ($order->agency_locked && $order->agency_id) {
            $agency = User::find($order->agency_id);
            $works = $agency && app(\App\Services\Agencies\WorkingHours::class)->agencyWorks($agency);

            return $works && $this->router->hasStockAt($order, (int) $agency->id)
                ? null : 'La agencia que se le eligió a mano no está trabajando o no tiene stock para todo el pedido.';
        }
        $city = $this->router->cityFor($order);
        if (!$city) {
            return 'No se reconoce su ciudad: la vendedora elige la agencia.';
        }
        $agencies = $this->router->cityAgencies($city);
        if ($agencies->isEmpty()) {
            return "Ninguna agencia de {$city->name} está trabajando ahora.";
        }

        return $agencies->contains(fn (User $a) => $this->router->hasStockAt($order, (int) $a->id))
            ? null : "Ninguna agencia de {$city->name} que esté trabajando tiene stock para todo el pedido.";
    }

    private function templatesProblem(Order $order): ?string
    {
        $needs = [ConfirmTemplates::PAY];
        if (OrderController::locationProblem($order) !== null) {
            $needs[] = ConfirmTemplates::LOCATION;
        }
        foreach ($needs as $name) {
            $status = $this->templates->status($name);
            if (empty($status['active'])) {
                return "La plantilla «{$name}» no está «Activa» en Meta: " . rtrim((string) $status['status'], '.') . '.';
            }
        }

        return null;
    }

    private function log(Order $order, string $action, string $text): void
    {
        OrderActivityLog::create(['order_id' => $order->id, 'user_id' => AutoAccount::id(), 'action' => $action, 'description' => $text]);
    }

    /** Hace lo de la vendedora con la cuenta «Atención automática» (las mismas reglas del servidor) y devuelve la sesión como estaba. */
    private function asAccount(callable $work): mixed
    {
        $guard = Auth::guard();
        $before = $guard->hasUser() ? $guard->user() : null;
        $guard->setUser(AutoAccount::get());
        try {
            return $work();
        } finally {
            $before ? $guard->setUser($before) : $guard->forgetUser();
        }
    }
}

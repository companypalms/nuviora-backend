<?php

namespace App\Services\Clients;

use App\Constants\OrderStatus;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\SalesGroupMember;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\ClientStillWantsNotification;
use App\Notifications\DeliveryAlarmNotification;
use App\Services\Assignment\AssignOrderService;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\OrderStock;
use App\Support\SchemaCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * CLIENTE · S4 «¿Te lo entregaron?» (estudio de la seguridad del inventario; dueño, 15/12/2026).
 *
 * El flujo (dueño): «el pedido que lo tiene la agencia pasa en ruta… si el cliente no lo quiere o hay algún tipo de problema con
 * el producto debe pasar a novedad para que la vendedora lo cancele… La agencia nunca cancela».
 * - Cuando la vendedora cancela (o el Admin rechaza) un pedido que salió con el motorizado, se programa la pregunta
 *   `pregunta_entrega_pedido` para 1 a 3 horas después, a una hora al azar: el motorizado ya no está al lado del cliente.
 *   «Salió» = pasó por «Asignado a repartidor» o «En ruta» desde que se apartó su pieza, o la agencia marcó la novedad
 *   directo desde «Asignar a agencia». Una por salida; nunca en encomiendas. Va al teléfono que tenía el pedido.
 * - Sale con la jornada de la tienda abierta y dentro del horario del equipo (lunes a sábado de 8:00 a 19:00, hora de
 *   Venezuela; nunca un domingo). No sale si para entonces el pedido ya no está cancelado ni rechazado, si «Preguntar al
 *   cliente» se apagó o si la plantilla no está «Activa» en Meta (y queda dicho por qué). Si Meta no contesta un momento, espera.
 * - Solo el BOTÓN «Sí, me lo entregaron» de ESA pregunta (la respuesta trae el número del mensaje al que contesta) dispara
 *   `gracias_por_avisarnos` y la alarma, una sola vez por pedido: «quiero que sea profesional y que tenga un control, no que si
 *   el cliente escribe cualquier vaina que medio se parezca, pues le envíe el mensaje ese automático». Un texto libre queda en
 *   el chat de ese pedido para que lo lea una persona (client_wrote_at), sin nada automático.
 * - La alarma le llega al dueño (campanita y «Tu día»: Seguridad del inventario) y a la líder de vendedoras del grupo de la
 *   vendedora del pedido («debe ser una alarma en su Kanban, algo bien visual… y buscarle una solución»), con el paso a paso.
 * - «No me lo entregaron» solo se anota (no prueba nada: el motorizado le pudo pedir que dijera eso). «Todavía lo quiero» le
 *   avisa a la vendedora. Sin respuesta en 24 horas: «Sin respuesta».
 * - La agencia nunca se entera de lo que respondió el cliente: nada de esto va a su canal en vivo ni a su historial, y lo
 *   retenido en su cierre no se calcula en el momento en que el cliente toca el botón (AgencyHolds, una vez al día).
 */
class DeliveryQuestion
{
    public const MIN_MINUTES = 60;
    public const MAX_MINUTES = 180;
    /** Al abrir la tienda, lo que esperaba sale a una hora al azar dentro de esta media hora (no todo junto). */
    public const OPENING_MINUTES = 30;
    public const NO_ANSWER_HOURS = 24;
    /** Lo que el cliente escribe después de la pregunta queda en ese pedido (si no tiene otro abierto) durante estas horas. */
    public const LINK_HOURS = 72;
    /** Una pregunta que no pudo salir en estos días ya no sale. */
    public const EXPIRE_DAYS = 2;
    /** El horario del equipo (secciones/whatsapp-y-n8n, regla 18): de lunes a sábado, de 8:00 a 19:00 (hora de Venezuela). */
    public const TEAM_FROM = 8;
    public const TEAM_TO = 19;
    /** El botón trae el código de esta pregunta, pero su texto dice otra cosa: no se adivina, lo revisa una persona. */
    private const MISMATCH = 'MISMATCH';

    public const ANSWER_LABELS = ['yes' => 'Sí, me lo entregaron', 'no' => 'No me lo entregaron', 'wants' => 'Todavía lo quiero', 'none' => 'Sin respuesta'];

    /** Lo que la líder encontró al revisarlo (lo elige con un botón; la nota es opcional). */
    public const FINDINGS = [
        'capture' => 'El cliente mandó el capture de un pago a otra cuenta',
        'named' => 'El cliente dijo quién se lo entregó (nombre o número)',
        'called' => 'Lo llamé y me confirmó que lo recibió',
        'company' => 'El cliente le pagó a la cuenta de la tienda',
        'confused' => 'El cliente se confundió: no lo recibió',
        'no_answer' => 'No logré hablar con el cliente',
    ];

    /** Las que cuentan como segunda señal para cobrarle la venta a la agencia (S5). */
    public const STRONG_FINDINGS = ['capture', 'named', 'called'];

    /** El paso a paso de la líder («un pequeño manual o tutorial de qué es lo que debe hacer ella como líder»). */
    public const LEADER_STEPS = [
        'Lee lo que pasó: el pedido salió con el motorizado, no se entregó (se canceló o se rechazó) y, horas después, el cliente tocó el botón «Sí, me lo entregaron». O sea: el cliente dice que tiene el producto, pero a la tienda no le llegó el dinero.',
        'Revisa el chat del cliente (está aquí abajo): si mandó el capture del pago, fíjate a qué cuenta le pagó. Si no es una cuenta de la tienda, le pagó al motorizado.',
        'Si pagó en efectivo, busca el nombre o el número de teléfono de la persona que se lo entregó. Si todavía no lo mandó, escríbele o llámalo con amabilidad: «Para llevar el control de tu pedido, ¿nos ayudas con el nombre de quien te lo entregó?».',
        'Mira el pedido y su motorizado: quién lo llevaba, qué agencia y qué pasó con la pieza (si volvió o no a la agencia).',
        'Nunca le digas al cliente ni a la agencia que es una alarma ni que sospechamos de alguien: solo pide los datos para el control.',
        'Cuando termines, toca «Marcar resuelto» y elige qué encontraste. El dueño decide si se le cobra la venta a la agencia: tu revisión es la prueba.',
    ];

    public function __construct(private ClientTemplates $templates, private AssignOrderService $business)
    {
    }

    // ── Programar la pregunta ─────────────────────────────────────────────────────────────────────────────────────

    /** Lo llama el observer en cada cambio de estado: programa la pregunta al cancelar o rechazar un pedido que salió. */
    public function onStatusChange(Order $order, string $to): ?DeliveryCheck
    {
        if (!in_array($to, [OrderStatus::CANCELADO, OrderStatus::RECHAZADO], true) || !SchemaCheck::hasTable('delivery_checks') || !ClientTemplates::on('question')) {
            return null;
        }

        return $this->schedule($order, $to);
    }

    public function schedule(Order $order, string $trigger): ?DeliveryCheck
    {
        $order->loadMissing('client');
        $phone = trim((string) $order->client?->phone);
        if ($order->courier_shipment || $phone === '') {
            return null;
        }
        $left = $this->leftAt($order);
        if (!$left) {
            return null; // nunca salió con el motorizado
        }

        return Cache::lock("delivery-check:{$order->id}", 10)->block(5, function () use ($order, $trigger, $left, $phone) {
            if (DeliveryCheck::where('order_id', $order->id)->where('left_at', $left->toDateTimeString())->exists()) {
                return null; // una sola pregunta por salida
            }
            // Una salida más nueva reemplaza la pregunta de la anterior que todavía no salió
            DeliveryCheck::where('order_id', $order->id)->where('status', 'scheduled')
                ->update(['status' => 'skipped', 'skip_reason' => 'El pedido volvió a salir y se canceló otra vez: se pregunta por la última salida.']);

            return DeliveryCheck::create([
                'order_id' => $order->id,
                'agency_id' => $order->agency_id,
                'agent_id' => $order->agent_id,
                'rider_name' => $order->rider_name ?? null,
                'trigger' => $trigger,
                'left_at' => $left,
                'triggered_at' => now(),
                'due_at' => now()->addMinutes(random_int(self::MIN_MINUTES, self::MAX_MINUTES)),
                'phone' => mb_substr($phone, 0, 40),
                'status' => 'scheduled',
            ]);
        });
    }

    /**
     * Cuándo salió con el motorizado la última vez: «Asignado a repartidor» o «En ruta» desde que se apartó su pieza
     * (CustodyCases::leftWithRider) o, si la agencia se saltó la calle, la novedad marcada desde «Asignar a agencia».
     */
    public function leftAt(Order $order): ?Carbon
    {
        $left = app(CustodyCases::class)->leftWithRider($order);
        if ($left) {
            return $left;
        }
        $lastOut = DB::table('inventory_movements')->where('reference_type', OrderStock::REFERENCE)->where('reference_id', $order->id)
            ->where('movement_type', 'out')->max('created_at');
        $novelty = DB::table('statuses')->where('description', OrderStatus::NOVEDADES)->value('id');
        if (!$lastOut || !$novelty) {
            return null;
        }
        $at = DB::table('order_tracking_comprehensive_logs')->where('order_id', $order->id)->where('to_status_id', $novelty)
            ->where('created_at', '>=', Carbon::parse($lastOut)->subMinute())->min('created_at');

        return $at ? Carbon::parse($at) : null;
    }

    // ── Mandarla (cada minuto) ────────────────────────────────────────────────────────────────────────────────────

    /** @return array{sent: int, skipped: int, waiting: int, failed: int, no_answer: int, thanks: int, items: list<string>} */
    public function run(bool $dryRun = false): array
    {
        $out = ['sent' => 0, 'skipped' => 0, 'waiting' => 0, 'failed' => 0, 'no_answer' => 0, 'thanks' => 0, 'items' => []];
        if (!SchemaCheck::hasTable('delivery_checks')) {
            return $out;
        }
        $on = ClientTemplates::on('question');
        foreach (DeliveryCheck::where('status', 'scheduled')->where('due_at', '<=', now())->orderBy('due_at')->limit(100)->get() as $check) {
            $order = Order::with(['status', 'client'])->find($check->order_id);
            $status = $order?->status?->description;
            $why = match (true) {
                !$order => 'El pedido ya no existe.',
                !$on => 'Se apagó «Preguntar al cliente» antes de que saliera.',
                !in_array($status, [OrderStatus::CANCELADO, OrderStatus::RECHAZADO], true) => "El pedido ya no está cancelado ni rechazado (está en «{$status}»).",
                $check->due_at->lt(now()->subDays(self::EXPIRE_DAYS)) => 'Pasaron más de 2 días sin poder mandarla: ya no se pregunta.',
                default => null,
            };
            if ($why === null) {
                $template = $this->templates->status(ClientTemplates::QUESTION);
                if (!empty($template['unreachable'])) {
                    // CLIENTE (revisión): Meta no contestó un momento: la pregunta espera al minuto siguiente (no se salta)
                    $out['items'][] = "{$order->name}: esperando a que Meta conteste";
                    $out['waiting']++;
                    continue;
                }
                if (!$template['active']) {
                    $why = 'La plantilla «' . ClientTemplates::QUESTION . "» no está «Activa» en Meta ({$template['status']}): no se mandó nada.";
                }
            }
            if ($why !== null) {
                $out['items'][] = "{$order?->name}: no sale ({$why})";
                $dryRun ?: $check->update(['status' => 'skipped', 'skip_reason' => mb_substr($why, 0, 300)]);
                $out['skipped']++;
                continue;
            }
            if (!$this->canAskNow($order)) {
                $dryRun || $check->waited_at ?: $check->update(['waited_at' => now()]);
                $out['waiting']++;
                continue;
            }
            if ($check->waited_at) {
                // Le tocaba con la tienda cerrada: al abrir, sale a una hora al azar en la primera media hora (no todas juntas)
                $dryRun ?: $check->update(['waited_at' => null, 'due_at' => now()->addMinutes(random_int(1, self::OPENING_MINUTES))]);
                $out['waiting']++;
                continue;
            }
            $out['items'][] = "{$order->name}: ¿te lo entregaron?";
            if ($dryRun) {
                continue;
            }
            $error = $this->send($check, $order);
            $out[$error === null ? 'sent' : 'failed']++;
        }

        if (!$dryRun) {
            $out['no_answer'] = DeliveryCheck::where('status', 'sent')->whereNull('answer')->where('sent_at', '<=', now()->subHours(self::NO_ANSWER_HOURS))
                ->update(['answer' => 'none']);
            $out['thanks'] = $this->retryThanks();
        }

        return $out;
    }

    /**
     * Si se le puede preguntar ahora: la jornada de la tienda abierta (el equipo está para leer lo que conteste) y dentro del
     * horario del equipo, de lunes a sábado de 8:00 a 19:00 (secciones/whatsapp-y-n8n, regla 18; nunca un domingo). No se
     * cruza con el horario de la agencia: la pregunta no es de la entrega, y mejor si el motorizado no está trabajando.
     */
    private function canAskNow(Order $order): bool
    {
        $now = now();
        if ($now->isSunday() || $now->hour < self::TEAM_FROM || $now->hour >= self::TEAM_TO) {
            return false;
        }

        return !$order->shop_id || $this->business->isBusinessOpen($order->shop_id);
    }

    /** Las gracias que no salieron porque Meta no contestó: salen en el minuto siguiente (hasta 2 días después). */
    private function retryThanks(): int
    {
        $sent = 0;
        foreach (DeliveryCheck::where('thanks_status', 'pending')->whereNotNull('alarm_at')->orderBy('alarm_at')->limit(50)->get() as $check) {
            $order = Order::with('client')->find($check->order_id);
            if (!$order || $check->alarm_at->lt(now()->subDays(self::EXPIRE_DAYS))) {
                $check->update(['thanks_status' => 'failed', 'thanks_error' => 'Meta no contestó en 2 días: no se mandaron las gracias.']);
                continue;
            }
            $sent += $this->sendThanks($check, $order) ? 1 : 0;
        }

        return $sent;
    }

    /** La manda con sus 3 botones: cada uno lleva el código de esta pregunta (ENTREGA|id|SI). Null si salió, o el motivo. */
    private function send(DeliveryCheck $check, Order $order): ?string
    {
        $buttons = [];
        foreach (array_keys(ClientTemplates::BUTTONS) as $i => $code) {
            $buttons[] = ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $i,
                'parameters' => [['type' => 'payload', 'payload' => "ENTREGA|{$check->id}|{$code}"]]];
        }
        [$message, $waId, $error] = $this->templates->send($order, $check->phone ?: (string) $order->client?->phone, ClientTemplates::QUESTION,
            [ClientTemplates::firstName($order), ClientTemplates::products($order)], $buttons);
        $check->update($waId
            ? ['status' => 'sent', 'sent_at' => now(), 'wa_id' => $waId, 'message_id' => $message->id]
            : ['status' => 'failed', 'skip_reason' => mb_substr("No salió por WhatsApp: {$error}", 0, 300), 'message_id' => $message->id]);

        return $error;
    }

    // ── Lo que contesta el cliente (el webhook de WhatsApp) ─────────────────────────────────────────────────────────

    /** Los últimos 10 dígitos de un teléfono (como el webhook busca al cliente): «+58 412-123.45.67» → «4121234567». */
    public static function last10(?string $phone): string
    {
        return substr(preg_replace('/\D/', '', (string) $phone), -10);
    }

    /**
     * La pregunta a la que contesta un mensaje (por el número del mensaje que trae la respuesta), si viene del teléfono al que
     * se mandó. CLIENTE (revisión): se compara el teléfono, no el registro del cliente, porque un mismo cliente puede estar
     * dos veces («0412…» y «+58412…»): el «Sí» no se pierde por eso.
     */
    public function checkFor(?string $contextId, ?string $fromPhone): ?DeliveryCheck
    {
        if (!$contextId || !SchemaCheck::hasTable('delivery_checks')) {
            return null;
        }
        $check = DeliveryCheck::where('wa_id', $contextId)->first();
        if (!$check) {
            return null;
        }
        $asked = self::last10($check->phone ?: Order::with('client')->find($check->order_id)?->client?->phone);

        return $asked !== '' && $asked === self::last10($fromPhone) ? $check : null;
    }

    /** La última pregunta que se le mandó a este teléfono en las últimas 72 horas (para unir su texto a ese pedido). */
    public function recentCheck(?string $phone): ?DeliveryCheck
    {
        $last10 = self::last10($phone);
        if (strlen($last10) < 7 || !SchemaCheck::hasTable('delivery_checks')) {
            return null;
        }

        return DeliveryCheck::where('status', 'sent')->where('sent_at', '>=', now()->subHours(self::LINK_HOURS))
            ->where('phone', 'like', "%{$last10}")->latest('sent_at')->first();
    }

    /**
     * Lo que llega del cliente: el botón de la pregunta se anota (y «Sí» dispara las gracias y la alarma, una vez por pedido);
     * cualquier otra cosa queda para que la lea una persona.
     */
    public function onIncoming(WhatsappMessage $message, ?DeliveryCheck $check, ?string $buttonId, ?string $buttonText): void
    {
        if (!SchemaCheck::hasTable('delivery_checks')) {
            return;
        }
        $isButton = ($buttonId ?? '') !== '' || ($buttonText ?? '') !== '';
        $code = $check && $isButton ? $this->codeFor($check, $buttonId, $buttonText) : null;
        if ($code === self::MISMATCH) {
            // CLIENTE (revisión): el código dice un botón y el texto otro (los botones en Meta en otro orden): nada automático
            $check->update(['client_wrote_at' => now()]);

            return;
        }
        if ($code) {
            $this->answer($check, $code, $message);

            return;
        }
        if ($isButton) {
            return; // un botón de otro mensaje (la confirmación del pedido, una pregunta vieja que no es esta…): nada
        }
        $target = $check ?? ($message->order_id ? $this->recentCheck($message->client?->phone) : null);
        if ($target && (int) $target->order_id === (int) $message->order_id) {
            $target->update(['client_wrote_at' => now()]);
        }
    }

    /**
     * El botón que tocó: por el código que viaja en él (de esta pregunta) o, si Meta no lo trae, por su texto exacto. Si trae
     * los dos y no coinciden (el código del «Sí» con el texto «No me lo entregaron»), no se adivina: MISMATCH.
     */
    private function codeFor(DeliveryCheck $check, ?string $buttonId, ?string $buttonText): ?string
    {
        $text = trim((string) $buttonText);
        $byText = array_search($text, ClientTemplates::BUTTONS, true);
        if (preg_match('/^ENTREGA\|(\d+)\|(SI|NO|QUIERO)$/', trim((string) $buttonId), $m)) {
            if ((int) $m[1] !== (int) $check->id) {
                return null;
            }

            return $text !== '' && $byText !== $m[2] ? self::MISMATCH : $m[2];
        }

        return $byText === false ? null : $byText;
    }

    private function answer(DeliveryCheck $check, string $code, WhatsappMessage $message): void
    {
        $answer = ClientTemplates::ANSWERS[$code];
        $before = $check->answer;
        if ($before === 'yes') {
            return; // «Sí, me lo entregaron» ya quedó: otro botón después no lo borra (el motorizado le pudo pedir que la cambiara)
        }
        $check->update(['answer' => $answer, 'answered_at' => now(), 'answer_message_id' => $message->id]);
        if ($answer === 'yes') {
            $this->alarm($check);
        } elseif ($answer === 'wants' && $before !== 'wants') {
            $this->notifySeller($check);
        }
    }

    /** «Sí, me lo entregaron»: la alarma y las gracias, una sola vez por pedido (aunque Meta reenvíe o el cliente toque otra vez). */
    private function alarm(DeliveryCheck $check): void
    {
        $fired = Cache::lock("delivery-alarm:{$check->order_id}", 10)->block(5, function () use ($check) {
            if (DeliveryCheck::where('order_id', $check->order_id)->whereNotNull('alarm_at')->exists()) {
                return false;
            }
            $check->update(['alarm_at' => now()]);

            return true;
        });
        if (!$fired) {
            return;
        }
        $order = Order::with('client')->find($check->order_id);
        if ($order) {
            $this->sendThanks($check, $order);
            $this->notifyAlarm($check, $order);
        }
        // CLIENTE (revisión): lo retenido en el cierre de la agencia NO se calcula aquí: si apareciera minutos después del botón,
        // la agencia (y su motorizado, que sabe dónde vive el cliente) sabría que el cliente habló. Se calcula una vez al día
        // (clientes:mensajes --retener) y la agencia lo ve en una sola línea por cierre (AgencyCharges::forAgencyView).
    }

    /** Las gracias. Si Meta no contesta, quedan «pending» y salen en el minuto siguiente (retryThanks). True si salieron. */
    private function sendThanks(DeliveryCheck $check, Order $order): bool
    {
        $template = $this->templates->status(ClientTemplates::THANKS);
        if (!empty($template['unreachable'])) {
            $check->update(['thanks_status' => 'pending', 'thanks_error' => mb_substr((string) $template['status'], 0, 300)]);

            return false;
        }
        if (!$template['active']) {
            $check->update(['thanks_status' => 'failed', 'thanks_error' => mb_substr('La plantilla «' . ClientTemplates::THANKS . "» no está «Activa» en Meta ({$template['status']}).", 0, 300)]);

            return false;
        }
        [$message, $waId, $error] = $this->templates->send($order, $check->phone ?: (string) $order->client?->phone, ClientTemplates::THANKS, [ClientTemplates::firstName($order)]);
        $check->update(['thanks_status' => $waId ? 'sent' : 'failed', 'thanks_error' => $waId ? null : mb_substr((string) $error, 0, 300), 'thanks_message_id' => $message->id]);

        return (bool) $waId;
    }

    private function notifyAlarm(DeliveryCheck $check, Order $order): void
    {
        $agency = $check->agency_id ? User::whereKey($check->agency_id)->value('names') : null;
        $rejected = $check->trigger === \App\Constants\OrderStatus::RECHAZADO;
        $owner = "El cliente de {$order->name} tocó «Sí, me lo entregaron». "
            . ($agency ? ($rejected ? "La agencia {$agency} lo había devuelto y se rechazó. " : "La agencia {$agency} lo había reportado como novedad. ") : '')
            . 'Decide qué hacer en «Piezas en la calle».';
        foreach ($this->owners() as $admin) {
            $this->notify($admin, new DeliveryAlarmNotification('Posible venta no reportada', $owner, '/piezas-en-la-calle'));
        }
        $leader = "Alarma: el cliente de {$order->name} dice que sí recibió su pedido, pero se " . ($rejected ? 'rechazó' : 'canceló')
            . '. Revísalo en tu Kanban: ahí tienes el paso a paso.';
        foreach ($this->leadersFor($check) as $user) {
            $this->notify($user, new DeliveryAlarmNotification('El cliente dice que sí lo recibió', $leader, '/orders'));
        }
    }

    private function notifySeller(DeliveryCheck $check): void
    {
        $order = Order::find($check->order_id);
        $seller = User::find($order?->agent_id ?: $check->agent_id);
        if ($order && $seller && !$seller->isDeactivated()) {
            $this->notify($seller, new ClientStillWantsNotification($order->id,
                "El cliente de {$order->name} tocó «Todavía lo quiero» después de que se canceló. Escríbele por WhatsApp para ver cómo lo quiere."));
        }
    }

    private function notify(User $user, $notification): void
    {
        try {
            $user->notify($notification);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** El dueño: las cuentas Admin activas. */
    private function owners()
    {
        return User::whereHas('role', fn ($q) => $q->where('description', 'Admin'))->whereNull('deactivated_at')->get();
    }

    /**
     * La líder del grupo de la vendedora del pedido. Si la vendedora no está en ningún grupo, todas las líderes (así ninguna
     * alarma se queda sin dueña).
     */
    public function leadersFor(DeliveryCheck $check)
    {
        $agentId = Order::whereKey($check->order_id)->value('agent_id') ?: $check->agent_id;
        $leaders = fn ($groups) => User::whereIn('id', SalesGroupMember::whereNull('ended_at')->where('role', SalesGroupMember::ROLE_LEADER)
            ->whereIn('sales_group_id', $groups)->select('user_id'))->whereNull('deactivated_at')->get();
        $active = DB::table('sales_groups')->where('is_active', true)->pluck('id');
        $mine = $agentId ? SalesGroupMember::whereNull('ended_at')->where('user_id', $agentId)->whereIn('sales_group_id', $active)->pluck('sales_group_id') : collect();

        return $leaders($mine->isNotEmpty() ? $mine : $active);
    }

    // ── La líder ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Las alarmas que le tocan a esta líder (las de su grupo y las de vendedoras sin grupo), sin resolver. CLIENTE (revisión):
     * sin lo que el dueño ya decidió (salvo «Esperar», que sigue abierto), y el grupo se lee una sola vez (no por cada alarma:
     * cada líder pregunta cada minuto).
     */
    public function forLeader(User $user): array
    {
        $checks = DeliveryCheck::whereNotNull('alarm_at')->whereNull('leader_done_at')
            ->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', 'wait'))->orderBy('alarm_at')->get();
        if ($checks->isEmpty()) {
            return [];
        }
        if (!in_array($user->role?->description, ['Admin', 'Gerente', 'Master'], true)) {
            $active = DB::table('sales_groups')->where('is_active', true)->pluck('id');
            $led = SalesGroupMember::whereNull('ended_at')->where('role', SalesGroupMember::ROLE_LEADER)->where('user_id', $user->id)
                ->whereIn('sales_group_id', $active)->pluck('sales_group_id');
            if ($led->isEmpty()) {
                return [];
            }
            $mine = SalesGroupMember::whereNull('ended_at')->whereIn('sales_group_id', $led)->pluck('user_id')->map(fn ($id) => (int) $id)->flip();
            $grouped = SalesGroupMember::whereNull('ended_at')->whereIn('sales_group_id', $active)->pluck('user_id')->map(fn ($id) => (int) $id)->flip();
            $agents = Order::whereIn('id', $checks->pluck('order_id'))->pluck('agent_id', 'id');
            // la de su grupo, o la de una vendedora sin grupo (esas les llegan a todas las líderes)
            $checks = $checks->filter(function (DeliveryCheck $c) use ($agents, $mine, $grouped) {
                $agent = (int) ($agents[$c->order_id] ?? 0) ?: (int) $c->agent_id;

                return isset($mine[$agent]) || !isset($grouped[$agent]);
            });
        }

        return $checks->map(fn (DeliveryCheck $c) => $this->presentAlarm($c))->values()->all();
    }

    public function leaderDone(DeliveryCheck $check, string $finding, ?string $note, User $by): array
    {
        if (!isset(self::FINDINGS[$finding])) {
            return ['ok' => false, 'message' => 'Elige qué encontraste.'];
        }
        if (!$check->alarm_at || $check->leader_done_at) {
            return ['ok' => false, 'message' => $check->leader_done_at ? 'Esa alarma ya estaba resuelta.' : 'Ese pedido no tiene alarma.'];
        }
        $check->update(['leader_done_at' => now(), 'leader_done_by' => $by->id, 'leader_finding' => $finding,
            'leader_note' => ($note = trim((string) $note)) !== '' ? mb_substr($note, 0, 500) : null]);

        return ['ok' => true, 'message' => 'Listo: le llega al dueño con lo que encontraste.'];
    }

    /** Todo lo que hace falta para revisarlo (la líder y el dueño): el pedido, el motorizado, la pieza y el chat desde la pregunta. */
    public function presentAlarm(DeliveryCheck $c): array
    {
        $order = Order::with(['client', 'agent', 'agency'])->find($c->order_id);
        $at = fn ($d) => $d ? Carbon::parse($d)->setTimezone(config('app.timezone'))->format('d/m H:i') : null;
        $reason = SchemaCheck::hasTable('order_cancellations')
            ? DB::table('order_cancellations')->where('order_id', $c->order_id)->latest('id')->value('reason') : null;
        $messages = $c->sent_at ? self::clientMessages($c)->orderBy('id')->limit(20)->get()
            ->map(fn (WhatsappMessage $m) => ['at' => $at($m->sent_at), 'body' => (string) $m->body,
                'media' => is_array($m->media) ? ['link' => $m->media['link'] ?? null, 'type' => $m->media['type'] ?? null] : null])->values()->all() : [];

        return [
            'id' => (int) $c->id,
            'order_id' => (int) $c->order_id,
            'order' => (string) ($order?->name ?? "#{$c->order_id}"),
            'client' => trim(($order?->client?->first_name ?? '') . ' ' . ($order?->client?->last_name ?? '')),
            'phone' => $c->phone,
            'products' => $order ? ClientTemplates::products($order) : null,
            'agency' => $order?->agency?->names ?? ($c->agency_id ? User::whereKey($c->agency_id)->value('names') : null),
            'rider' => $c->rider_name,
            'seller' => $order?->agent?->names,
            'trigger' => $c->trigger,
            'cancel_reason' => $reason,
            'novelty' => $order ? trim(implode(': ', array_filter([$order->novedad_type, $order->novedad_description]))) ?: null : null,
            'left_at' => $at($c->left_at),
            'cancelled_at' => $at($c->triggered_at),
            'asked_at' => $at($c->sent_at),
            'answered_at' => $at($c->answered_at),
            'alarm_at' => $at($c->alarm_at),
            'thanks' => $c->thanks_status,
            'piece' => $this->pieceState($c),
            'piece_back' => $this->pieceBack($c),
            'messages' => $messages,
            'leader_finding' => $c->leader_finding,
            'leader_finding_label' => $c->leader_finding ? self::FINDINGS[$c->leader_finding] ?? $c->leader_finding : null,
            'leader_note' => $c->leader_note,
            'leader_done_at' => $at($c->leader_done_at),
            'leader' => $c->leader_done_by ? User::whereKey($c->leader_done_by)->value('names') : null,
        ];
    }

    /**
     * Lo que escribió o mandó el cliente después de la pregunta: en ese pedido o desde el mismo teléfono (aunque el webhook lo
     * haya guardado en otro registro del mismo cliente o en otro pedido abierto).
     */
    public static function clientMessages(DeliveryCheck $c)
    {
        $last10 = self::last10($c->phone);
        $clients = strlen($last10) >= 7 ? \App\Models\Client::where('phone', 'like', "%{$last10}")->pluck('id') : collect();
        $clientId = Order::whereKey($c->order_id)->value('client_id');

        return WhatsappMessage::where('is_from_client', true)->where('sent_at', '>=', $c->sent_at)
            ->where(fn ($q) => $q->where('order_id', $c->order_id)->orWhereIn('client_id', $clients->push($clientId)->filter()->unique()->values()));
    }

    /** Los casos «Por devolver» de esa salida. */
    private function cases(DeliveryCheck $c)
    {
        return CustodyCase::where('order_id', $c->order_id)->whereIn('kind', CustodyCases::RETURN_KINDS)
            ->when($c->left_at, fn ($q) => $q->where('created_at', '>=', $c->left_at))->get();
    }

    /** Si la pieza de esa salida volvió a la agencia: true (volvió), false (todavía no) o null (no hay caso «Por devolver»). */
    public function pieceBack(DeliveryCheck $c): ?bool
    {
        if (!SchemaCheck::hasTable('custody_cases')) {
            return null;
        }
        $cases = $this->cases($c);
        if ($cases->isEmpty()) {
            return null;
        }

        return $cases->every(fn (CustodyCase $k) => !in_array($k->status, CustodyCases::OPEN, true));
    }

    /**
     * CLIENTE (revisión): si la pieza de esa salida no volvió y ya venció su plazo (vencida, perdida en la calle o «la tiene el
     * cliente»), con el mismo criterio que lo retenido (AgencyHolds::isOverdue). Una pieza que todavía está en su plazo no es
     * una señal: puede venir en camino.
     */
    public function pieceOverdue(DeliveryCheck $c): bool
    {
        return SchemaCheck::hasTable('custody_cases')
            && $this->cases($c)->contains(fn (CustodyCase $k) => \App\Services\Inventory\AgencyHolds::isOverdue($k));
    }

    private function pieceState(DeliveryCheck $c): ?string
    {
        return match ($this->pieceBack($c)) {
            true => 'La pieza volvió a la agencia.',
            false => $this->pieceOverdue($c) ? 'La pieza no volvió y ya se le venció el plazo a la agencia.' : 'La pieza todavía no ha vuelto a la agencia (está en su plazo).',
            null => null,
        };
    }

    // ── Para otras partes del sistema ──────────────────────────────────────────────────────────────────────────────

    /**
     * n8n (check-window): este pedido cancelado lleva la pregunta, así que no necesita también `cancelado_basico` (pregunta 9 del
     * estudio: «un solo mensaje»). Lo usa el generador de n8n cuando el dueño importe el flujo nuevo. CLIENTE (revisión): solo
     * si la pregunta de verdad va a salir: «Preguntar al cliente» encendido y la plantilla «Activa» en Meta. Si no, n8n manda
     * `cancelado_basico` como siempre (el cliente nunca se queda sin ningún mensaje).
     */
    public static function forN8n(Order $order): bool
    {
        if (!SchemaCheck::hasTable('delivery_checks') || !ClientTemplates::on('question')
            || !DeliveryCheck::where('order_id', $order->id)->whereIn('status', ['scheduled', 'sent'])->where('triggered_at', '>=', now()->subDays(3))->exists()) {
            return false;
        }

        return (bool) (app(ClientTemplates::class)->status(ClientTemplates::QUESTION)['active'] ?? false);
    }

    /**
     * Lo que no va al canal en vivo de la agencia ni del repartidor (la agencia nunca se entera de lo que respondió el
     * cliente): la pregunta, las gracias y todo lo que llega del cliente de ese pedido después de la pregunta.
     */
    public static function isPrivate(WhatsappMessage $m): bool
    {
        if (in_array($m->template_name, [ClientTemplates::QUESTION, ClientTemplates::THANKS], true)) {
            return true;
        }
        if (!SchemaCheck::hasTable('delivery_checks')) {
            return false;
        }
        $at = $m->sent_at ?? now();
        if ($m->order_id && DeliveryCheck::where('order_id', $m->order_id)->whereNotNull('sent_at')->where('sent_at', '<=', $at)->exists()) {
            return true;
        }
        // CLIENTE (revisión): lo que escribe ese teléfono en las 72 horas después de una pregunta, aunque caiga en otro pedido
        // abierto (el capture o el nombre del motorizado no le llegan a la agencia ni al repartidor de ese otro pedido)
        if (!$m->is_from_client || !$m->client_id) {
            return false;
        }
        $last10 = self::last10(\App\Models\Client::whereKey($m->client_id)->value('phone'));

        return strlen($last10) >= 7 && DeliveryCheck::whereNotNull('sent_at')->where('sent_at', '<=', $at)
            ->where('sent_at', '>=', Carbon::parse($at)->subHours(self::LINK_HOURS))->where('phone', 'like', "%{$last10}")->exists();
    }

    /** Para el pedido (el dueño y la vendedora; nunca la agencia): la última pregunta y lo que contestó. */
    public function forOrder(Order $order): ?array
    {
        if (!SchemaCheck::hasTable('delivery_checks')) {
            return null;
        }
        $c = DeliveryCheck::where('order_id', $order->id)->latest('id')->first();
        if (!$c) {
            return null;
        }
        $at = fn ($d) => $d ? Carbon::parse($d)->setTimezone(config('app.timezone'))->format('d/m H:i') : null;

        return [
            'status' => $c->status,
            'due_at' => $at($c->due_at),
            'sent_at' => $at($c->sent_at),
            'skip_reason' => $c->status === 'scheduled' ? null : $c->skip_reason,
            'answer' => $c->answer,
            'answer_label' => $c->answer ? self::ANSWER_LABELS[$c->answer] ?? $c->answer : null,
            'answered_at' => $at($c->answered_at),
            'client_wrote' => $c->client_wrote_at !== null,
            'alarm' => $c->alarm_at !== null,
            'leader_finding_label' => $c->leader_finding ? self::FINDINGS[$c->leader_finding] ?? null : null,
            'decision' => $c->decision,
        ];
    }
}

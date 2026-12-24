<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Agencies\AgencyRouter;
use App\Services\Business\Holidays;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Orders\DeliveryCase;
use App\Services\Storefront\StorefrontRules;
use App\Services\WhatsAppService;
use Illuminate\Support\Carbon;

/**
 * `.307` (dueño, 24/12/2026: «que no se le envíe… ningún mensaje malo, todo lo que sea con respecto a que no estamos trabajando sí»):
 * en un feriado, el pedido nuevo cuyo aviso a n8n espera la firma del inventario (InventoryPause) igual recibe «recibimos tu pedido; te
 * escribiremos el sábado 26/12», la misma plantilla que manda n8n. Lo manda el sistema y n8n sigue sin enterarse: si se le avisara ya y la
 * agencia firmara tarde, la confirmación y sus recordatorios saldrían juntos. Al firmar, n8n sigue como siempre y este aviso no se
 * repite (ExternalWhatsAppController::send). Uno por pedido: si Meta lo rechaza, no se reintenta. Corre cada minuto (agencies:release-waiting).
 */
class HolidayNotice
{
    public const TEMPLATE = 'pedido_recibido_fuera_de_horario';

    /** Un pedido de hace más de estos días que volvió a «Nuevo» no recibe «recibimos tu pedido». */
    private const DAYS = 2;

    /** Lo que se quedó esperando no sale de madrugada; el que acaba de pedir lo recibe al momento, como con n8n. */
    private const DAY_HOURS = [7, 21];

    private const JUST_ORDERED_MINUTES = 15;

    /** Si WhatsApp tarda, lo que falte sale al minuto siguiente (el candado del comando dura 10 minutos). */
    private const MAX_SECONDS = 45;

    public function __construct(private WhatsAppService $whatsapp)
    {
    }

    /** @param list<int> $orderIds los que esperan la firma (InventoryPause::heldIds) */
    public function run(array $orderIds): int
    {
        if ($orderIds === [] || !Holidays::isHoliday(now())) {
            return 0;
        }
        $n = 0;
        $startedAt = microtime(true);
        foreach ($orderIds as $id) {
            if (microtime(true) - $startedAt > self::MAX_SECONDS) {
                break;
            }
            try {
                $order = Order::with(['status', 'client', 'products'])->find($id);
                if ($order && $this->applies($order) && $this->send($order)) {
                    $n++;
                }
            } catch (\Throwable $e) {
                report($e); // uno que falla no frena a los demás ni el reparto
            }
        }

        return $n;
    }

    private function applies(Order $order): bool
    {
        $now = now();
        $justOrdered = $order->created_at?->gte($now->copy()->subMinutes(self::JUST_ORDERED_MINUTES));

        return $order->status?->description === OrderStatus::NUEVO
            && !$order->is_return && !$order->is_exchange
            && $order->created_at?->gte($now->copy()->subDays(self::DAYS))
            && ($justOrdered || ($now->hour >= self::DAY_HOURS[0] && $now->hour < self::DAY_HOURS[1]))
            && trim((string) $order->client?->phone) !== ''
            // la plantilla dice «Pagas al recibir»: ni el que ya pagó ni una encomienda
            && DeliveryCase::of((bool) $order->courier_shipment, $order->prepaid_at !== null) === DeliveryCase::HOME_COD
            // ni dos veces (tampoco si falló), ni al que ya le llegó la confirmación
            && !WhatsappMessage::where('order_id', $order->id)->where('is_from_client', false)->where('template_name', self::TEMPLATE)->exists()
            && !WhatsappMessage::where('order_id', $order->id)->where('is_from_client', false)->confirmationTemplate()->exists()
            // ni al que ya conversó con nosotros desde que pidió
            && !WhatsappMessage::where('client_id', $order->client_id)->where('created_at', '>=', $order->created_at)
                ->where(fn ($q) => $q->where('is_from_client', true)->orWhere('message_type', WhatsappMessage::TYPE_AGENT))->exists();
    }

    private function send(Order $order): bool
    {
        $city = $order->agency_id ? null : app(AgencyRouter::class)->cityFor($order);
        $agencyId = $order->agency_id ?: ($city?->agency_id ?: $city?->agencies()->wherePivot('is_active', true)->value('users.id'));
        $params = self::params($order, $agencyId ? User::find($agencyId) : null, now());
        if ($params === null) {
            return false;
        }
        // El registro primero: si el proceso se corta a la mitad, no se le escribe dos veces
        $message = WhatsappMessage::create(['order_id' => $order->id, 'client_id' => $order->client_id, 'body' => self::text($params), 'is_from_client' => false,
            'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'template_name' => self::TEMPLATE, 'status' => 'sending', 'sent_at' => now()]);
        $result = $this->whatsapp->sendTemplate($order->client->phone, self::TEMPLATE, 'es',
            [['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => $p], $params)]]);
        if (empty($result['messages'][0]['id'])) {
            $message->update(['status' => 'failed'] + WhatsAppService::failureFields($result));

            return false;
        }
        $message->update(['message_id' => $result['messages'][0]['id'], 'status' => 'sent']);
        rescue(fn () => event(new \App\Events\WhatsappMessageReceived($message->fresh()->load('client', 'order'))));

        return true;
    }

    /**
     * Las 4 variables, como las arma n8n (flujos-n8n/generador/libreria.js: primerNombre, productos, horarioTexto y cuandoEscribimos).
     * null si no hay un día de trabajo en 2 semanas.
     *
     * @return list<string>|null
     */
    public static function params(Order $order, ?User $agency, Carbon $now): ?array
    {
        $at = self::nextOpening($agency, $now);
        if ($at === null) {
            return null;
        }
        $clean = fn ($v) => trim((string) preg_replace('/\s+/u', ' ', (string) $v)); // Meta no acepta saltos de línea en una variable
        $first = explode(' ', $clean($order->client?->first_name . ' ' . $order->client?->last_name))[0];
        $products = $order->products->map(fn ($p) => $clean($p->showable_name ?: ($p->name ?: $p->title)))->filter()->implode(', ');
        $when = StorefrontRules::whenText($now->toDateTimeImmutable(), $at->toDateTimeImmutable(), Holidays::dates());

        return [$first ?: 'Cliente', $products ?: 'tu pedido', rtrim(self::hoursText($agency, $now), '.'), mb_strtolower(mb_substr($when, 0, 1)) . mb_substr($when, 1)];
    }

    /** Ya se le mandó a este pedido y la fecha que se le dijo no ha pasado: n8n no lo repite. Pasada, sí: hay una fecha nueva que decirle. */
    public static function alreadyTold(int $orderId): bool
    {
        $last = WhatsappMessage::where('order_id', $orderId)->where('is_from_client', false)->where('template_name', self::TEMPLATE)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))->latest('id')->first();

        return $last?->sent_at !== null && (bool) self::nextOpening(null, $last->sent_at)?->gt(now());
    }

    /** Cuándo vuelven a trabajar el equipo y la agencia (sin domingos ni feriados). */
    private static function nextOpening(?User $agency, Carbon $now): ?Carbon
    {
        for ($i = 0; $i <= 14; $i++) {
            $day = $now->copy()->startOfDay()->addDays($i);
            $window = DeliveryQuestion::windowToday($agency, $day);
            $at = $window ? $day->copy()->addMinutes((int) round($window[0] * 60)) : null;
            if ($at?->gt($now)) {
                return $at;
            }
        }

        return null;
    }

    /** «de lunes a viernes, de 9:00 a. m. a 7:00 p. m. y los sábados, de 9:00 a. m. a 5:00 p. m.»: una semana normal, sin feriados. */
    private static function hoursText(?User $agency, Carbon $now): string
    {
        $runs = [];
        foreach (range(1, 7) as $dow) {
            $day = $now->copy()->startOfWeek(Carbon::MONDAY)->addDays($dow - 1);
            while (Holidays::isHoliday($day)) {
                $day->addWeek();
            }
            $window = DeliveryQuestion::windowToday($agency, $day);
            if ($window === null) {
                continue;
            }
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last]['window'] === $window && end($runs[$last]['days']) === $dow - 1) {
                $runs[$last]['days'][] = $dow;
            } else {
                $runs[] = ['window' => $window, 'days' => [$dow]];
            }
        }
        $time = fn (float $h) => sprintf('%02d:%02d', intdiv((int) round($h * 60), 60), (int) round($h * 60) % 60);
        $texts = array_map(fn ($r) => StorefrontRules::hoursText($time($r['window'][0]), $time($r['window'][1]), $r['days']), $runs);

        return match (count($texts)) {
            0 => 'en horario de oficina',
            1 => $texts[0],
            default => implode(', ', array_slice($texts, 0, -1)) . ' y ' . end($texts),
        };
    }

    /**
     * Lo que le llega al cliente, para el chat de la vendedora (la plantilla aprobada: secciones/whatsapp-y-n8n/N8N-PASO-1.md).
     *
     * @param list<string> $p
     */
    private static function text(array $p): string
    {
        return "¡Hola {$p[0]}! 🙌 Recibimos tu pedido de {$p[1]} y quedó registrado con éxito.\n\nNuestro equipo atiende en tu zona {$p[2]}. "
            . "Te escribiremos {$p[3]}, por este mismo chat, para confirmar tu dirección y coordinar tu entrega. 🚚\n\nPagas al recibir. ¡Gracias por confiar en nosotros! 💙";
    }
}

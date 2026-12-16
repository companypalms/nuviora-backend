<?php

namespace App\Services\Attention;

use App\Models\WhatsappMessage;
use App\Services\Ai\PersonalMask;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Orders\DeliveryCase;
use App\Support\SchemaCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * El «Manual de atención» (proyecto 4, etapa A): el texto de una conversación para la IA, con todo tapado. Solo lee.
 *
 * - Los mensajes de ese cliente (o de ese pedido) desde 1 hora antes del pedido hasta que pasó a «Entregado» o «Cancelado»,
 *   en orden. Nunca entra lo privado de «¿Te lo entregaron?» (DeliveryQuestion::isPrivate: la pregunta, las gracias y lo que
 *   se escribe en las 72 horas siguientes) ni «Antes de recibir» (la plantilla y lo que sigue): son seguridad, no venta.
 * - Cada línea dice quién habla: «Cliente:», «Vendedora A:» (todo lo que escribió una persona va a nombre de la vendedora
 *   del pedido: el sistema no guarda quién escribió cada mensaje), «[plantilla: nombre]» (lo automático: el chat guarda
 *   «Hola {{1}}…» y no el texto real, hallazgo n8n-8) y «Sistema: Orden Entregado».
 * - Fotos, notas de voz y documentos van como «[foto]», «[nota de voz]», «[documento]» (las notas de voz no se transcriben).
 * - El tapado de PersonalMask: el nombre y la dirección del cliente, el motorizado, quien recibe la encomienda, el nombre de
 *   cada vendedora («[vendedora A]»), la cédula, los teléfonos, los correos, la ubicación y los enlaces.
 * - Se corta en 6.000 letras: lo último se queda (es donde se cierra o se pierde la venta).
 * - Al final, cómo recibe (a domicilio o por encomienda, si ya pagó) y cómo terminó según el sistema, nunca lo que adivine
 *   la IA.
 */
final class ConversationText
{
    public const MAX = 6000;
    public const BEFORE_MINUTES = 60;

    /** Cómo recibe el cliente, en palabras (el caso de DeliveryCase): la encomienda y el que ya pagó se atienden distinto. */
    public const CASES = [
        DeliveryCase::HOME_COD => 'a domicilio, paga al recibir',
        DeliveryCase::HOME_PAID => 'a domicilio, ya pagó',
        DeliveryCase::COURIER_PAID => 'por encomienda, ya pagó',
        DeliveryCase::COURIER_UNPAID => 'por encomienda, por pagar',
    ];

    /**
     * Desde cuándo y hasta cuándo se lee la conversación de un pedido: desde 1 hora antes de crearse hasta la última vez que
     * pasó a su estado final (o, sin ese registro, su última actualización).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function window(object $order): array
    {
        $from = Carbon::parse($order->created_at)->subMinutes(self::BEFORE_MINUTES);
        $end = null;
        if (SchemaCheck::hasTable('order_tracking_comprehensive_logs')) {
            $end = DB::table('order_tracking_comprehensive_logs')->where('order_id', $order->id)->where('to_status_id', $order->status_id)->max('created_at');
        }
        $to = Carbon::parse($end ?? $order->updated_at ?? $order->created_at);

        return [$from, $to->lt($from) ? $from->copy() : $to];
    }

    /**
     * @param  array<int, string>  $sellers  vendedora (id) → su letra en esta lectura («A», «B»…)
     * @return ?array{text: string, client_lines: list<string>, seller_lines: list<string>}  null si no queda una línea del
     *         cliente y una de la vendedora (sin eso no hay nada que aprender)
     */
    public function build(int $orderId, array $sellers): ?array
    {
        $order = DB::table('orders')->where('id', $orderId)->first();
        if (!$order) {
            return null;
        }
        $client = $order->client_id ? DB::table('clients')->where('id', $order->client_id)->first() : null;
        $letter = $sellers[(int) $order->agent_id] ?? 'A';
        $personal = PersonalMask::for($client->first_name ?? null, $client->last_name ?? null,
            [$client->address1 ?? null, $client->address2 ?? null], $this->others($order, $sellers));
        [$from, $to] = self::window($order);
        $messages = WhatsappMessage::query()
            ->where(fn ($q) => $q->where('order_id', $order->id)->when($order->client_id, fn ($w) => $w->orWhere('client_id', $order->client_id)))
            ->whereBetween('created_at', [$from, $to])->orderBy('created_at')->orderBy('id')->limit(400)->get();

        $lines = [];
        $clientLines = [];
        $sellerLines = [];
        foreach ($messages as $m) {
            if ($m->template_name === ClientTemplates::PAY) {
                break; // «Antes de recibir» (al pasar a «En ruta»): lo que sigue es seguridad, no venta
            }
            // lo privado se mira a la hora del mensaje: sin sent_at, isPrivate lo mira «ahora», y un mensaje viejo de un pedido
            // que después tuvo la pregunta saldría privado (el cambio no se guarda)
            $m->sent_at ??= $m->created_at;
            if (DeliveryQuestion::isPrivate($m)) {
                continue;
            }
            $text = self::content($m, $personal);
            if ($m->is_from_client || $m->message_type === WhatsappMessage::TYPE_INCOMING) {
                $lines[] = "Cliente: {$text}";
                $clientLines[] = $text;
            } elseif ($m->message_type === WhatsappMessage::TYPE_AGENT) {
                $lines[] = "Vendedora {$letter}: {$text}";
                $sellerLines[] = $text;
            } elseif ($m->message_type === WhatsappMessage::TYPE_SYSTEM) {
                $lines[] = 'Sistema: ' . PersonalMask::apply((string) $m->body, $personal);
            } else {
                $lines[] = self::automated($m);
            }
        }
        if ($clientLines === [] || $sellerLines === []) {
            return null;
        }
        $text = implode("\n", $lines);
        if (mb_strlen($text) > self::MAX) {
            $tail = mb_substr($text, mb_strlen($text) - self::MAX);
            $cut = mb_strpos($tail, "\n");
            $text = '[…]' . "\n" . ($cut !== false ? mb_substr($tail, $cut + 1) : $tail);
        }
        $status = (string) DB::table('statuses')->where('id', $order->status_id)->value('description');

        $case = self::CASES[ConversationSample::caseOf($order)];

        return ['text' => $text . "\nCómo recibe: {$case} (lo dice el sistema)\nTerminó: {$status} (lo dice el sistema)",
            'client_lines' => $clientLines, 'seller_lines' => $sellerLines];
    }

    /**
     * Los nombres que se tapan además del cliente: el motorizado del pedido, quien recibe la encomienda (su nombre completo;
     * su cédula la tapa PersonalMask::apply como cualquier cédula) y cada vendedora de la lectura con su letra.
     *
     * @return list<array{0: ?string, 1: string}>
     */
    private function others(object $order, array $sellers): array
    {
        $others = [[$order->rider_name ?? null, '[motorizado]'], [$order->courier_recipient_name ?? null, '[nombre]']];
        if (!empty($order->deliverer_id)) {
            $others[] = [(string) DB::table('users')->where('id', $order->deliverer_id)->value('names'), '[motorizado]'];
        }
        $ids = array_keys($sellers);
        $ids[] = (int) $order->agent_id;
        foreach (DB::table('users')->whereIn('id', array_unique($ids))->get() as $u) {
            $tag = '[vendedora ' . ($sellers[(int) $u->id] ?? 'A') . ']';
            $others[] = [trim(($u->names ?? '') . ' ' . ($u->surnames ?? '')), $tag];
        }

        return $others;
    }

    /** El texto de un mensaje para la IA: tapado, con «[foto]», «[nota de voz]»… delante. También lo usa la sugerencia a la vendedora. */
    public static function content(WhatsappMessage $m, \Closure $personal): string
    {
        $tag = self::attachment($m->media);
        $body = trim((string) $m->body);
        if ($body === '') {
            return $tag ?? '[mensaje sin texto]';
        }

        return trim(($tag ? "{$tag} " : '') . PersonalMask::apply($body, $personal));
    }

    /** Lo automático: el nombre de la plantilla, que dice en qué paso estaba el cliente (el texto guardado no sirve: n8n-8). */
    public static function automated(WhatsappMessage $m): string
    {
        $name = $m->template_name;
        if (!$name && preg_match('/^\s*Plantilla:\s*([\w.-]+)/u', (string) $m->body, $match)) {
            $name = $match[1];
        }

        return $name ? '[plantilla: ' . mb_substr((string) $name, 0, 80) . ']' : '[mensaje automático]';
    }

    public static function attachment(mixed $media): ?string
    {
        $media = is_string($media) ? json_decode($media, true) : $media;
        if (!is_array($media) || $media === []) {
            return null;
        }

        return match ((string) ($media['type'] ?? '')) {
            'image' => '[foto]',
            'video' => '[video]',
            'audio', 'voice' => '[nota de voz]',
            'document' => '[documento]',
            'sticker' => '[sticker]',
            'location' => '[ubicación]',
            default => '[adjunto]',
        };
    }
}

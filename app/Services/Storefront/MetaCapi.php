<?php

namespace App\Services\Storefront;

use App\Models\StorefrontOrder;
use Illuminate\Support\Facades\Http;

/**
 * `.164` (dueño, 2026-11-19: "el código de mi píxel y de mi API de conversiones está en Releasit"): la compra de un pedido de
 * nuestro formulario, por la API de conversiones de Meta, como la manda hoy Releasit. Lleva el mismo event_id que el
 * "Purchase" del píxel en la página, así Meta no la cuenta doble; los datos del cliente van cifrados (SHA-256), como pide
 * Meta. Sin la clave (la pone el dueño en el sistema) no se manda nada. Nunca guarda ni muestra la clave.
 *
 * `.168`: también el "pedido hecho" (AddPaymentInfo) de cada pedido, y el Purchase al entregar en las campañas marcadas, con
 * la hora del pedido si fue hace 6 días o menos (Meta acepta hasta 7) y el total del pedido entregado.
 *
 * `.223` (tienda-2): el código de prueba de eventos solo lo lleva test() ("Probar el Purchase al entregar"); lo que manda
 * send() por los pedidos de verdad nunca lo lleva.
 *
 * `.223` (tienda-3): si el "pedido hecho" no llega, queda anotado por qué (placed_capi_error), como el de la compra.
 */
class MetaCapi
{
    public const PURCHASE = 'Purchase';

    public const PLACED = 'AddPaymentInfo';

    /**
     * El evento, sin la clave (PHP puro).
     *
     * @param array{first_name: ?string, last_name: ?string, phone: ?string, city: ?string} $client
     */
    public static function payload(StorefrontOrder $front, array $client, string $contentId, int $time, ?string $testCode,
        string $event = self::PURCHASE, ?string $eventId = null, ?float $value = null): array
    {
        $hash = fn (?string $v) => ($v = mb_strtolower(trim((string) $v))) !== '' ? hash('sha256', $v) : null;
        $plain = fn (?string $v) => preg_replace('/[^a-z]/', '', \Illuminate\Support\Str::ascii(mb_strtolower((string) $v)));
        $userData = array_filter([
            'ph' => ($p = preg_replace('/\D+/', '', (string) $client['phone'])) !== '' ? [hash('sha256', $p)] : null,
            'fn' => ($v = $hash($client['first_name'])) ? [$v] : null,
            'ln' => ($v = $hash($client['last_name'])) ? [$v] : null,
            'ct' => ($v = $plain($client['city'])) !== '' ? [hash('sha256', $v)] : null,
            'country' => [hash('sha256', 've')],
            'external_id' => [hash('sha256', (string) $front->phone_last10)],
            'fbp' => $front->fbp ?: null,
            'fbc' => $front->fbc ?: null,
            'client_ip_address' => $front->ip ?: null,
            'client_user_agent' => $front->user_agent ?: null,
        ], fn ($v) => $v !== null);

        return array_filter([
            'data' => [[
                'event_name' => $event,
                'event_time' => $time,
                'event_id' => $eventId ?? $front->event_id,
                'action_source' => 'website',
                'event_source_url' => $front->page_url ?: $front->landing_url,
                'user_data' => $userData,
                'custom_data' => ['value' => round($value ?? (float) $front->total_usd, 2), 'currency' => 'USD', 'content_ids' => [$contentId],
                    'content_type' => 'product', 'num_items' => (int) $front->units + (int) $front->extra_units, 'order_id' => $front->order?->name],
            ]],
            'test_event_code' => $testCode ?: null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Manda el evento a Meta y anota cómo salió (sent, failed); sin la clave o sin el píxel, no hace nada.
     *
     * @param ?int $time null = la hora del pedido; el Purchase al entregar trae la suya
     */
    public function send(StorefrontOrder $front, string $event = self::PURCHASE, ?int $time = null): ?string
    {
        $column = $event === self::PLACED ? 'placed_capi_status' : 'capi_status';
        // .223: sin el código de prueba (aunque esté guardado)
        if ($front->{$column} === 'sent' || ($request = $this->build($front, $event, $time, null)) === null) {
            return null;
        }
        $late = $event === self::PURCHASE && $time !== null;
        $error = $event === self::PLACED ? 'placed_capi_error' : 'capi_error'; // .223: también por qué no llegó el "pedido hecho"
        try {
            $r = Http::timeout(15)->asJson()->post($request['url'], $request['payload']);
            $ok = $r->successful();
            $front->forceFill([$column => $ok ? 'sent' : 'failed', $error => $ok ? null : self::reason((string) ($r->json('error.message') ?? "HTTP {$r->status()}"))]
                + ($late && $ok ? ['purchase_sent_at' => now()] : []))->save();
        } catch (\Throwable $e) {
            $front->forceFill([$column => 'failed', $error => self::reason($e->getMessage())])->save();
        }

        return $front->{$column};
    }

    /**
     * `.223` (tienda-2): "Probar el Purchase al entregar". El Purchase del pedido como si se hubiera entregado ($time), con el
     * código de prueba y su propio número de evento ('nuv-web-N-prueba': nunca choca con el de verdad). Nunca escribe en el
     * pedido: se puede repetir y, al entregarlo de verdad, sale su Purchase.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function test(StorefrontOrder $front, int $time, string $testCode): array
    {
        $request = $this->build($front, self::PURCHASE, $time, $testCode, $front->event_id . '-prueba');
        if ($request === null) {
            return ['ok' => false, 'error' => null];
        }
        try {
            $r = Http::timeout(15)->asJson()->post($request['url'], $request['payload']);

            return $r->successful() ? ['ok' => true, 'error' => null]
                : ['ok' => false, 'error' => self::reason((string) ($r->json('error.message') ?? "HTTP {$r->status()}"))];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::reason($e->getMessage())];
        }
    }

    /**
     * `.223`: el motivo de una falla, como se guarda y se ve en «Pedidos del formulario» (cortado en 255). Sin la clave: el
     * error de conexión trae la dirección completa ("… for https://graph.facebook.com/…/events?access_token=EAA…").
     */
    private static function reason(string $text): string
    {
        return mb_substr(preg_replace('/access_token=[^&\s]*/', 'access_token=***', $text), 0, 255);
    }

    /**
     * `.223`: el evento listo para mandar (la dirección con la clave y lo que va); sin la clave o sin el píxel, null.
     *
     * @param ?string $eventId null = el de siempre ('nuv-pedido-N' el "pedido hecho", 'nuv-web-N' el Purchase)
     * @return ?array{url: string, payload: array}
     */
    private function build(StorefrontOrder $front, string $event, ?int $time, ?string $testCode, ?string $eventId = null): ?array
    {
        // El formulario por tienda: el píxel y la clave de la tienda con la que entró el pedido
        $s = StorefrontCatalog::settingsForOrder($front);
        $token = StorefrontCatalog::capiToken($s);
        if ($token === null || $s['pixel_id'] === '') {
            return null;
        }
        $front->loadMissing(['order.client', 'product']);
        $client = $front->order?->client;
        $variantShopify = $front->variant_id ? \App\Models\ProductVariant::whereKey($front->variant_id)->value('shopify_variant_id') : null;
        $productId = (string) ($front->product?->product_id ?? '');
        $contentId = StorefrontRules::contentId($s['content_id_format'], $s['content_region'], $productId,
            $variantShopify ? (string) $variantShopify : ($front->product?->variant_id ? (string) $front->product->variant_id : null));
        $late = $event === self::PURCHASE && $time !== null;
        $payload = self::payload($front, ['first_name' => $client?->first_name, 'last_name' => $client?->last_name, 'phone' => $client?->phone,
            'city' => $client?->province], $contentId, $time ?? $front->created_at?->timestamp ?? time(), $testCode, $event,
            $eventId ?? ($event === self::PLACED ? StorefrontRules::placedEventId((int) $front->id) : $front->event_id),
            // al entregar, lo que de verdad pagó (la vendedora pudo cambiar el pedido)
            $late && $front->order ? (float) $front->order->current_total_price : null);
        $version = config('services.meta.graph_version', 'v21.0');

        return ['url' => "https://graph.facebook.com/{$version}/{$s['pixel_id']}/events?access_token=" . urlencode($token), 'payload' => $payload];
    }
}

<?php

namespace App\Services\StoreChat;

use App\Models\City;
use App\Models\Product;
use App\Models\ProductProfile;
use App\Models\Setting;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * `.158`: lo que sabe el chat de la tienda de un producto, leído del sistema. Solo lee.
 * - la ficha (Meta Ads › Ficha del producto, `.64`); los buyer personas y "Lo que sabemos" no: son estrategia;
 * - `.159`: los "Más detalles" de la ficha (solo para el chat) y el teléfono de atención al cliente de los ajustes.
 *
 * Desde el chat en las landings (dueño, 15/12/2026: el chat dice lo mismo que el formulario; hallazgo `tienda-8`):
 * - el precio y las ofertas en bolívares con la tasa del formulario: la de la página; si no viene, la última que mandó la
 *   landing; si no, la Binance del sistema (`secciones/tienda` › reglas 15 y 81). La tasa nunca se le dice al cliente;
 * - «Cómo se pide hoy», con lo que el formulario ofrece hoy (StorefrontCatalog::chatFacts): dónde se paga al recibir (con
 *   agencia o centro logístico activos y stock), las encomiendas, pagar antes o con una asesora, las ofertas y las tallas;
 *   las demás ciudades, "por encomienda" o "hoy no llega". `.242`: un producto «En testeo» sin stock sale igual en todas sus
 *   ciudades (al recibir) y pagar ahora solo donde hay stock, como en el formulario;
 *   Nunca «Agotado» (dueño, 22/12/2026): cities son solo las ciudades donde hoy se paga al recibir; las que tienen delivery y
 *   hoy van por encomienda pagada antes, en courier_cities (y lo que va así por su oferta o su talla, en courier_when);
 * - lo que dice la landing (LandingText), si se sabe en qué página está el cliente y «Leer lo que dice tu landing» está
 *   prendido;
 * - el «Precio de hoy» es el de 1 unidad que cobra el formulario: si la oferta de 1 unidad tiene descuento, con el descuento.
 */
class StoreChatFacts
{
    public function __construct(private StorefrontCatalog $catalog, private LandingText $landing)
    {
    }

    /**
     * @param mixed $pageRate la tasa que manda la landing (como en el formulario)
     * @param ?string $pageUrl la página donde pregunta el cliente (o la que eligió el dueño en «Pruébalo»)
     * @return array{product_id: int, name: string, ficha: array<string, ?string>, price_usd: float, price_bs: ?int, rate: ?float,
     *               rate_source: ?string, rate_at: ?string, rate_fresh: bool, cities: list<string>, other_cities: list<string>,
     *               never_sold_out: bool, courier_cities: list<string>, courier_when: array<string, list<array>>, courier_only: ?list<array>,
     *               courier: ?list<string>, prepaid: bool, prepaid_cities: list<string>, advisor: bool, available: bool, form_on: bool, offers: list<array>,
     *               sizes: array{on: list<string>, out: list<string>}, details: ?string, support_phone: string, hours: string,
     *               price_issue: ?string, policies: string, landing: ?array}
     */
    public function for(Product $product, CarbonImmutable $now, mixed $pageRate = null, ?string $pageUrl = null): array
    {
        $profile = ProductProfile::where('product_id', $product->id)->first();
        $rate = self::rate($pageRate, $now, $product);
        $form = $this->catalog->chatFacts($product, $rate['rate']);
        // .174: la zona Resto de Venezuela no es una ciudad para el cliente
        $other = City::operational()->orderBy('name')->pluck('name')
            ->reject(fn ($c) => in_array($c, $form['cities'], true) || in_array($c, $form['courier_cities'], true))->values()->all();
        $settings = StoreChatRules::settings(Setting::get(StoreChatRules::SETTING));

        return [
            'product_id' => $product->id,
            'name' => self::name($product),
            'ficha' => [
                'what_it_is' => $profile?->what_it_is,
                'benefits' => $profile?->benefits,
                'mechanism' => $profile?->mechanism,
                'not_this' => $profile?->not_this,
                'key_info' => $profile?->key_info,
            ],
            'price_usd' => (float) $product->price,
            // el precio de 1 unidad que cobra el formulario (con el descuento de su oferta de 1 unidad, si tiene)
            'price_bs' => StoreChatRules::todayPrice(StoreChatRules::priceBs((float) $product->price, $rate['rate']), $form['offers']),
            // .162: por qué no hay precio (o si la tasa está vieja), para la página del dueño
            'price_issue' => match (true) {
                (float) $product->price <= 0 => 'no_price',
                $rate['rate'] === null => 'no_rate',
                !$rate['fresh'] => 'old_rate',
                default => null,
            },
            'rate' => $rate['rate'],
            'rate_source' => $rate['source'],
            'rate_at' => $rate['at'],
            'rate_fresh' => $rate['fresh'],
            'cities' => $form['cities'],
            'other_cities' => $other,
            'never_sold_out' => $form['never_sold_out'],
            'courier_cities' => $form['courier_cities'],
            'courier_when' => $form['courier_when'],
            'courier_only' => $form['courier_only'],
            'courier' => $form['courier'],
            'prepaid' => $form['prepaid'],
            'prepaid_cities' => $form['prepaid_cities'],
            'advisor' => $form['advisor'],
            'available' => $form['available'],
            'form_on' => $form['form_on'],
            'offers' => $form['offers'],
            'sizes' => $form['sizes'],
            'details' => $profile?->chat_details,
            'support_phone' => $settings['support_phone'],
            'hours' => $settings['hours'],
            'policies' => $settings['policies'],
            // «Leer lo que dice tu landing» (Ajustes): apagado, el chat responde solo con la ficha
            'landing' => $settings['read_landing'] ? $this->landing->read($pageUrl) : null,
        ];
    }

    /**
     * La tasa del precio en bolívares, como la del formulario: la de la página; si no viene, la última que mandó la landing
     * (se guarda 2 días); si no, la Binance del sistema (que sirve si es de hoy o de ayer: `.162`).
     *
     * El formulario por tienda: la última de la landing de la tienda de ese producto (sin producto, la de «Tu tienda»).
     *
     * @return array{rate: ?float, source: ?string, at: ?string, fresh: bool}
     */
    public static function rate(mixed $pageRate, CarbonImmutable $now, Product|int|null $product = null): array
    {
        if (StorefrontRules::rate($pageRate, 0.0) !== null) {
            return ['rate' => StorefrontRules::rate($pageRate, 0.0), 'source' => 'page', 'at' => $now->toDateTimeString(), 'fresh' => true];
        }
        $form = StorefrontCatalog::settingsFor($product);
        $saved = Cache::get(StorefrontCatalog::pageRateKey($form['shop_id'], $form));
        if (is_array($saved) && is_numeric($saved['rate'] ?? null) && (float) $saved['rate'] > 0) {
            $at = is_string($saved['at'] ?? null) ? $saved['at'] : null;

            return ['rate' => (float) $saved['rate'], 'source' => 'saved', 'at' => $at, 'fresh' => StoreChatRules::rateFresh($at, $now)];
        }
        $system = Setting::get('rate_binance_usd');
        $at = Setting::get('rate_updated_at');
        $at = is_string($at) && $at !== '' ? $at : null;
        if (is_numeric($system) && (float) $system > 0) {
            return ['rate' => (float) $system, 'source' => 'system', 'at' => $at, 'fresh' => StoreChatRules::rateFresh($at, $now)];
        }

        return ['rate' => null, 'source' => null, 'at' => null, 'fresh' => false];
    }

    public static function name(Product $product): string
    {
        return (string) ($product->showable_name ?: ($product->name ?: $product->title));
    }
}

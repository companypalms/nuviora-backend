<?php

namespace App\Services\Storefront;

use App\Models\City;
use App\Models\CourierOffice;
use App\Models\Shop;
use App\Services\Payments\PaymentAccounts;
use App\Models\LogisticsCenter;
use App\Models\Product;
use App\Models\ProductCityAvailability;
use App\Models\ProductOffer;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\StorefrontDesign;
use App\Models\StorefrontExtra;
use App\Models\StorefrontOrder;
use App\Services\Finance\PurchaseCost;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * `.164`: lo que necesita nuestro formulario en la landing de un producto (por su id de Shopify): si está prendido, las
 * ofertas con sus Bs (con la tasa de la página del dueño), las tallas, dónde se paga al recibir, el Delivery Express, el
 * diseño, el píxel y el WhatsApp. Lo que no depende de la tasa se guarda 30 segundos (cada visita de la landing lo pide).
 *
 * `.168`: también si se puede pagar por adelantado, hablar con una asesora o pedir por encomienda (MRW y Zoom, con sus
 * oficinas), la cuenta de pago móvil que le toca al cliente y el horario de atención (para el mensaje de fuera de horario).
 *
 * Ofertas por ciudad (dueño, 15/12/2026, «apruebo todo»): manda la ciudad del cliente. La página recibe el interruptor
 * (offers_by_city), la oferta activa más chica (min_units: con ella arma la lista de lugares, que ya no cambia con la oferta ni
 * con la talla) y de qué ciudad salen las encomiendas (courier.city_id: si se agota ahí, baja las dos). Al elegir su lugar, la
 * página deja solo las ofertas y tallas que ese almacén puede despachar hoy, con lo mismo que ya recibe (cuánto alcanza en cada
 * lugar, hasta la oferta más grande). El pedido se sigue revisando sin caché al confirmar (StorefrontOrders), sin cambios.
 *
 * La venta extra (dueño, 15/12/2026, «apruebo todo»): si el producto tiene su venta extra prendida y se puede ofrecer (otro
 * producto, con precio, sin tallas, con una compra registrada y sin quedar por debajo de su costo), la página recibe la casilla
 * (extra: su título y su precio en Bs) y, en cada lugar, stock_x: lo que alcanza del principal en los almacenes que también
 * tienen la venta extra (una sola agencia lleva el pedido entero). Donde la venta extra no se vende, stock_x en 0. Sin venta
 * extra, la configuración es la de antes.
 *
 * El formulario sin terminar (5A, dueño 15/12/2026): la página sabe si guarda el borrador de quien escribe su WhatsApp y no
 * envía (abandoned.on; sin casilla de permiso, por decisión del dueño). Apagado, la página no guarda nada, como antes.
 *
 * Lo agotado se ve y se cuenta (dueño, 14/12/2026): con «Mostrar lo agotado y contar a quien lo quiso», la página recibe el
 * interruptor (show_sold_out), las ciudades con delivery donde no alcanza ni la oferta más chica (cities_out) y, si las
 * encomiendas no tienen en su ciudad de origen, esa ciudad (courier_out). Un producto en testeo sin stock no tiene nada agotado.
 *
 * Nunca «Agotado» (dueño, 22/12/2026): con never_sold_out, la página recibe todas las ciudades con delivery (cada una con lo que
 * alcanza y su estado) y las encomiendas con lo más que tiene alguna de las ciudades que las mandan (courierOrigins); con eso y la
 * misma regla (StorefrontRules::deliveryMode) sabe cómo le llega a cada cliente. No recibe nada «Agotado». Un producto «En testeo»
 * sigue como antes (se pide igual en todas), y sus encomiendas también salen de cualquiera de ellas. Apagado, como antes.
 *
 * El formulario por tienda (dueño, 22/12/2026: «se vende en meloon.store y Meloon usa otro píxel»): settings() son los ajustes
 * tal como se guardan; settingsFor() (por el producto) y settingsForOrder() (por la tienda del pedido) los dan con la tienda, el
 * píxel, la clave y el código de prueba que tocan. Para esas cuatro cosas nunca se usa settings() directo.
 */
class StorefrontCatalog
{
    private const CACHE_SECONDS = 30;

    /** `.223`: la última tasa que mandó la landing ({rate, at}), para «La tasa de hoy» en «Formulario de la tienda» (2 días). */
    public const PAGE_RATE_KEY = 'storefront:page_rate';

    /**
     * Los ajustes, con las otras tiendas (que se guardan en su propia fila) ya unidas. Las dos filas se leen juntas, para no
     * mezclar lo de antes de un guardado con lo de después.
     *
     * Si se volvió a una versión anterior y ahí cambió «Tu tienda», manda lo que quedó en ella: si es una de las otras, deja de
     * ser otra (nunca dos veces la misma); y la que era «Tu tienda», si el píxel o la clave ya no son los suyos, se recuerda para
     * que sus pedidos no caigan en el píxel de la nueva.
     */
    public static function settings(): array
    {
        $rows = Setting::whereIn('key', [StorefrontRules::SETTING, StorefrontRules::STORES_SETTING])->pluck('value', 'key')
            ->map(fn ($v) => (array) json_decode((string) $v, true));
        $form = $rows[StorefrontRules::SETTING] ?? [];
        $own = $rows[StorefrontRules::STORES_SETTING] ?? null;
        if ($own === null) {
            return StorefrontRules::settings($form);
        }
        $s = StorefrontRules::settings(['stores' => $own['stores'] ?? [], 'past_shops' => $own['past_shops'] ?? []] + $form);
        $s['stores'] = array_values(array_filter($s['stores'], fn ($store) => $store['shop_id'] !== $s['shop_id']));
        $was = (int) ($own['default']['shop_id'] ?? 0);
        $moved = $was > 0 && $was !== $s['shop_id'] && ($own['default']['meta'] ?? null) !== self::metaMark($s);
        $s['past_shops'] = self::pastShops([...$s['past_shops'], ...($moved ? [$was] : [])], $s);

        return $s;
    }

    /** Las tiendas que se recuerdan, sin las que hoy están puestas. @return list<int> */
    private static function pastShops(array $ids, array $s): array
    {
        return array_values(array_diff(array_unique($ids), array_column($s['stores'], 'shop_id'), [$s['shop_id']]));
    }

    /** Una marca del píxel y la clave, para saber si son los mismos (también si se vuelve a escribir la misma clave). No sale del servidor. */
    private static function metaMark(array $s): string
    {
        return hash_hmac('sha256', json_encode([$s['pixel_id'], self::capiToken($s)]), (string) config('app.key'));
    }

    /**
     * El formulario por tienda: los ajustes con la tienda, el píxel, la clave y el código de prueba de la tienda de este
     * producto. Si no está en ninguna de las otras, los de «Tu tienda». Nunca se mezclan: a una tienda sin píxel o sin clave no se
     * le ponen los de otra.
     */
    public static function settingsFor(Product|int|null $product, ?array $settings = null): array
    {
        $s = $settings ?? self::settings();
        $id = $product instanceof Product ? (int) $product->id : (int) $product;
        foreach ($id > 0 ? $s['stores'] : [] as $store) {
            if (in_array($id, $store['product_ids'], true)) {
                return self::withStore($s, $store);
            }
        }

        return $s;
    }

    /**
     * El formulario por tienda: los ajustes de un pedido que ya entró, por la tienda con la que entró (aunque después el producto
     * haya pasado a otra). Sin tienda, por su producto. De una tienda que se quitó de los ajustes: sin píxel y sin clave (no se
     * manda nada, antes que mandarlo al píxel de otra). Cualquier otra, «Tu tienda», como siempre.
     */
    public static function settingsForOrder(StorefrontOrder $front, ?array $settings = null): array
    {
        $s = $settings ?? self::settings();
        if ($s['stores'] === [] && $s['past_shops'] === []) {
            return $s;
        }
        $shopId = (int) $front->order?->shop_id;
        if ($shopId === 0) {
            return self::settingsFor((int) $front->product_id, $s);
        }
        foreach ($s['stores'] as $store) {
            if ($store['shop_id'] === $shopId) {
                return self::withStore($s, $store);
            }
        }

        return $shopId !== $s['shop_id'] && in_array($shopId, $s['past_shops'], true)
            ? self::withStore($s, ['shop_id' => $shopId, 'pixel_id' => '', 'capi_token' => null, 'capi_test_code' => '']) : $s;
    }

    private static function withStore(array $s, array $store): array
    {
        return array_intersect_key($store, ['shop_id' => 1, 'pixel_id' => 1, 'capi_token' => 1, 'capi_test_code' => 1]) + $s;
    }

    /**
     * Los ajustes para la pantalla: sin ninguna clave (tampoco cifrada), solo si está puesta. Lo que se manda al panel sale
     * siempre de aquí.
     */
    public static function publicSettings(array $s): array
    {
        $hide = fn (array $x) => array_diff_key($x, ['capi_token' => 1, 'past_shops' => 1]) + ['capi_set' => $x['capi_token'] !== null];

        return ['stores' => array_map(fn ($x) => $hide($x) + ['capi_rev' => self::keyRevision($x['capi_token'])], $s['stores'])] + $hide($s);
    }

    /**
     * Un número que cambia cada vez que se guarda otra clave, para notar que se cambió en otra pantalla. No dice nada de la clave:
     * sale de lo cifrado (distinto cada vez, aunque la clave sea la misma) y con el secreto del servidor.
     */
    private static function keyRevision(?string $encrypted): ?string
    {
        return $encrypted === null ? null : substr(hash_hmac('sha256', $encrypted, (string) config('app.key')), 0, 16);
    }

    /**
     * ¿Las otras tiendas que una pantalla tenía al abrirse (como las manda publicSettings) son las guardadas hoy? Sin importar el
     * orden de las tiendas ni el de sus productos.
     */
    public static function sameStores(array $loaded, array $settings): bool
    {
        $plain = fn (array $stores) => collect($stores)->map(fn ($x) => [(int) $x['shop_id'], collect($x['product_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all(),
            (string) ($x['pixel_id'] ?? ''), (bool) ($x['capi_set'] ?? false), (string) ($x['capi_test_code'] ?? ''), (string) ($x['capi_rev'] ?? '')])
            ->sortBy(0)->values()->all();

        return $plain($loaded) === $plain(self::publicSettings($settings)['stores']);
    }

    /** Dónde se anota la última tasa de la landing: la de «Tu tienda», en la de siempre; la de otra tienda, en la suya. */
    public static function pageRateKey(?int $shopId = null, ?array $settings = null): string
    {
        $extra = $shopId !== null && in_array($shopId, array_column(($settings ?? self::settings())['stores'], 'shop_id'), true);

        return self::PAGE_RATE_KEY . ($extra ? ":{$shopId}" : '');
    }

    /** Guarda los ajustes; la clave de Meta solo cambia si llega una nueva (y se guarda encriptada). */
    public static function saveSettings(array $in): array
    {
        $current = self::settings();
        [$in, $token, $replaced] = self::newDefault($in, $current);
        if (array_key_exists('capi_token', $in)) {
            $new = trim((string) $in['capi_token']);
            $token = $new === '' ? $token : Crypt::encryptString($new);
        }
        if (!empty($in['capi_token_clear'])) {
            $token = null;
        }
        // Nunca «Agotado»: si cambia la ciudad de siempre y nadie marcó otra, la anterior no se queda marcada (un panel viejo no
        // manda las casillas): las encomiendas salen solo de la nueva
        if (!array_key_exists('courier_city_ids', $in) && $current['courier_city_ids'] === array_values(array_filter([$current['courier_origin_city_id']]))) {
            $in['courier_city_ids'] = null;
        }
        // El formulario por tienda: sin «stores» (un panel viejo o un guardado de otra parte), quedan las que estaban
        $stores = array_key_exists('stores', $in) ? self::storeTokens((array) $in['stores'], $current) : $current['stores'];
        $clean = StorefrontRules::settings(['capi_token' => $token, 'stores' => $stores, 'past_shops' => $current['past_shops']]
            + array_diff_key($in, ['capi_token' => 1, 'capi_token_clear' => 1]) + $current);
        // Con otras tiendas (alguna vez), si «Tu tienda» cambia y también su píxel o su clave, la anterior se recuerda: sus pedidos
        // pendientes no pueden caer en el píxel de la nueva. Si nunca hubo otras, o el píxel y la clave siguen, como siempre.
        $used = Setting::where('key', StorefrontRules::STORES_SETTING)->exists();
        if ($used && $current['shop_id'] !== null && $current['shop_id'] !== $clean['shop_id'] && self::metaMark($current) !== self::metaMark($clean)) {
            $replaced[] = $current['shop_id'];
        }
        // Las tiendas que se quitaron se recuerdan (sus pedidos ya no mandan nada a Meta), salvo que vuelvan a estar puestas
        $clean['past_shops'] = self::pastShops([...$current['past_shops'], ...array_column($current['stores'], 'shop_id'), ...$replaced], $clean);
        // Las otras tiendas, en su propia fila (con «Tu tienda» de hoy, para notar si una versión anterior la cambia); las dos, o ninguna
        DB::transaction(function () use ($clean, $used) {
            Setting::set(StorefrontRules::SETTING, array_diff_key($clean, ['stores' => 1, 'past_shops' => 1]));
            if ($used || $clean['stores'] !== [] || $clean['past_shops'] !== []) {
                Setting::set(StorefrontRules::STORES_SETTING, ['stores' => $clean['stores'], 'past_shops' => $clean['past_shops'],
                    'default' => ['shop_id' => $clean['shop_id'], 'meta' => self::metaMark($clean)]]);
            }
        });
        self::refresh();

        return $clean;
    }

    /**
     * El formulario por tienda: cuando «Tu tienda» pasa a ser una que era otra tienda, el píxel, la clave y el código generales son
     * los de la tienda anterior y no pueden recibir sus pedidos. Se usan los que esa tienda tenía (salvo los que lleguen distintos);
     * si ya se había quitado, no quedan guardados y entra sin ellos. La anterior pierde los suyos si no queda como otra tienda: se
     * recuerda, para que sus pedidos no caigan en el píxel de la nueva. Con cualquier otra tienda, «Meta» sigue igual, como siempre.
     *
     * @return array{0: array, 1: ?string, 2: list<int>} lo que llegó con lo de Meta puesto, la clave (cifrada) y la tienda que deja de tener la suya
     */
    private static function newDefault(array $in, array $current): array
    {
        $shopId = (int) ($in['shop_id'] ?? 0);
        $own = array_column($current['stores'], null, 'shop_id')[$shopId] ?? null;
        if ($shopId === 0 || $shopId === $current['shop_id'] || ($own === null && !in_array($shopId, $current['past_shops'], true))) {
            return [$in, $current['capi_token'], []];
        }
        foreach (['pixel_id', 'capi_test_code'] as $key) {
            if (!array_key_exists($key, $in) || (string) $in[$key] === $current[$key]) {
                $in[$key] = $own[$key] ?? '';
            }
        }

        return [$in, $own['capi_token'] ?? null, array_filter([$current['shop_id']])];
    }

    /**
     * El formulario por tienda: la clave de cada tienda se queda con SU tienda (por su número, nunca por su lugar en la lista):
     * si no llega una nueva ni se pide borrarla, la que tenía esa misma tienda (también si hasta hoy era «Tu tienda»); una tienda
     * recién puesta entra sin clave.
     */
    private static function storeTokens(array $stores, array $current): array
    {
        $saved = array_column([...$current['stores'], $current], 'capi_token', 'shop_id');

        return array_map(function ($store) use ($saved) {
            $store = (array) $store;
            $new = trim((string) ($store['capi_token'] ?? ''));
            $token = $new !== '' ? Crypt::encryptString($new) : ($saved[(int) ($store['shop_id'] ?? 0)] ?? null);

            return ['capi_token' => empty($store['capi_token_clear']) ? $token : null] + $store;
        }, $stores);
    }

    /**
     * La clave de la API de conversiones, solo para mandar el evento (nunca sale a la pantalla).
     *
     * @param ?array $settings los de una tienda (settingsFor o settingsForOrder); null = los de «Tu tienda»
     */
    public static function capiToken(?array $settings = null): ?string
    {
        $enc = ($settings ?? self::settings())['capi_token'];
        if ($enc === null) {
            return null;
        }
        try {
            return Crypt::decryptString($enc);
        } catch (\Throwable) {
            return null;
        }
    }

    public function product(string $shopifyId): ?Product
    {
        return ctype_digit($shopifyId) ? Product::where('product_id', $shopifyId)->first() : null;
    }

    /** Si el formulario va en este producto: prendido, con su tienda y el producto elegido. */
    public function enabledFor(?Product $product, ?array $settings = null): bool
    {
        $s = self::settingsFor($product, $settings);

        return $product !== null && $s['enabled'] && $s['shop_id'] !== null && in_array((int) $product->id, $s['product_ids'], true);
    }

    /**
     * La configuración que dibuja el formulario.
     *
     * @param mixed $pageRate la tasa de la landing (su metafield binance_rate)
     * @param mixed $pagePrice el precio en dólares que muestra la landing (para avisarle al dueño si no cuadra)
     * @param bool $note `.223`: anotar la tasa de la landing para «La tasa de hoy» (la vista previa del panel no cuenta)
     */
    public function config(Product $product, mixed $pageRate, mixed $pagePrice = null, bool $note = true): array
    {
        $s = self::settingsFor($product);
        $base = $this->base($product);
        $rate = StorefrontRules::rate($pageRate, (float) Setting::get('rate_binance_usd', 0));
        $price = (float) $product->price;
        if (is_numeric($pagePrice) && (float) $pagePrice > 0) {
            Cache::put("storefront:page_price:{$product->id}", round((float) $pagePrice, 2), now()->addDay());
        }
        // .223: la última tasa que mandó la landing. En producción la caché vive en la base de datos y esta es la ruta pública
        // más usada: una lectura por visita y, como mucho, una escritura cada 10 minutos (o cuando cambia la tasa)
        if ($note && is_numeric($pageRate)) {
            $r = round(max(0, (float) $pageRate), 4);
            $key = self::pageRateKey($s['shop_id'], $s); // cada tienda, la suya
            $prev = Cache::get($key);
            if (!is_array($prev) || (float) ($prev['rate'] ?? -1) !== $r || ($prev['at'] ?? '') < now()->subMinutes(10)->toDateTimeString()) {
                Cache::put($key, ['rate' => $r, 'at' => now()->toDateTimeString()], now()->addDays(2));
            }
        }
        $name = $base['name'];
        // .172: solo donde hay stock: cada ciudad con delivery, y la de las encomiendas (dueño: "no debería ofrecer si no hay stock").
        // .242 (negocio-1): un producto «En testeo» sale en todas sus ciudades con delivery, cada una con su stock real
        // (la página ofrece pagar ahora solo donde alcanza; donde no, al recibir, y el pedido entra a «Sin Stock»). La
        // encomienda sigue pidiendo stock en su ciudad de origen
        $origin = self::courierOn($s) ? (int) $s['courier_origin_city_id'] : null;
        $open = self::sellsWithoutStock((int) $product->id, $s);
        $never = $s['never_sold_out'] && !$open;
        ['cities' => $cities, 'courier' => $courier, 'min' => $min] = $this->places($product, $base, $s, $open);
        // Lo agotado (dueño, 14/12/2026): lo que no alcanza ni para la oferta más chica sale «Agotado» y se cuenta si lo tocan.
        // Un producto en testeo sin stock se pide igual: ahí no hay nada agotado. Recién publicado, lo que guardó el código de antes
        // (30 segundos) no trae sus textos: sin ellos, como antes (la página diría «Carabobo · undefined»)
        // Nunca «Agotado»: con el interruptor prendido no sale nada agotado
        $soldOut = $s['show_sold_out'] && !$never && !$open && array_diff(StorefrontRules::SOLD_OUT_TEXTS, array_keys((array) ($base['texts'] ?? []))) === [];
        $inList = array_column($cities, 'id');
        $citiesOut = $soldOut ? array_values(array_map(fn ($c) => ['id' => (int) $c['id'], 'name' => $c['name']],
            array_filter($base['cities'], fn ($c) => !in_array($c['id'], $inList, true)))) : [];
        $express = $s['express_usd'] > 0 ? ['usd' => $s['express_usd'], 'bs' => $rate !== null ? StorefrontRules::bs($s['express_usd'], $rate) : null] : null;
        // La venta extra: en cada lugar, lo del principal en los almacenes que también la tienen (places). Recién publicado, lo
        // guardado por el código de antes (30 segundos) no la trae: sin ella, como antes
        $extra = $base['extra'] ?? null;
        // El estilo del formulario (dueño, 22/12/2026). Recién publicado, lo guardado por el código de antes no lo trae: el de siempre.
        // En «Profesional», los títulos que arma el sistema van sin mayúsculas
        $style = $base['style'] ?? 'classic';
        $calm = $style === 'pro';
        $shown = fn (string $n) => $calm ? $n : mb_strtoupper($n);

        return [
            'enabled' => $this->enabledFor($product, $s),
            'product' => ['id' => (string) $product->product_id, 'name' => $name, 'image' => $base['image']],
            'rate' => $rate,
            'offers' => StorefrontRules::offers($price, $base['offers'], $rate, $shown($name), $calm),
            'variants' => $base['variants'],
            'cities' => $cities,
            // .172: sin stock en ninguna parte, el formulario no sale (y Releasit sigue escondido: nadie puede pedir). .242:
            // salvo un producto «En testeo» (no_stock_ok: todas sus ciudades salen, aunque no tengan stock). Nunca «Agotado»: sigue
            // diciendo si hay en alguna parte: la página nueva muestra igual el formulario (never_sold_out con ciudades) y una de
            // antes, todavía en caché, no lo muestra con la lista de lugares vacía
            'available' => $courier !== null || ($never ? array_filter($cities, fn ($c) => StorefrontRules::canDeliver(['sizes' => (array) $c['stock']['sizes']] + $c['stock'], $min)) : $cities) !== [],
            'no_stock_ok' => $open,
            // Nunca «Agotado»: la página hace la cuenta de StorefrontRules::deliveryMode con cities (todas las que tienen delivery) y
            // courier (un servidor de antes no lo manda: la página hace como antes)
            'never_sold_out' => $never,
            // Ofertas por ciudad: la página no pone nada en gris si no_stock_ok (un producto en testeo se pide igual)
            'offers_by_city' => $s['offers_by_city'],
            'min_units' => $min,
            // Lo agotado: la página muestra «Agotada» o «Agotado» lo que no alcanza ni para la oferta más chica y cuenta a quien lo
            // toca (un servidor de antes no lo manda: la página hace como antes). Las ciudades con delivery que no alcanzan
            // (cities_out) y, si las encomiendas no tienen en su ciudad de origen, de dónde salen (courier_out)
            'show_sold_out' => $soldOut,
            'cities_out' => $citiesOut,
            'courier_out' => $soldOut && $origin !== null && $courier === null ? ['city_id' => $origin] : null,
            'express' => $express,
            // Recién publicado, lo que guardó el código de antes (30 segundos) no trae los textos nuevos: los de entrada
            'texts' => $base['texts'] + StorefrontRules::TEXTS,
            'style' => $style,
            'colors' => $base['colors'],
            'font' => $base['font'],
            'radius' => $base['radius'],
            'css' => $base['css'],
            'pixel' => ['id' => $s['pixel_id'], 'initiate' => $s['send_initiate'], 'pageview' => $s['send_pageview'],
                'content_id' => StorefrontRules::contentId($s['content_id_format'], $s['content_region'], (string) $product->product_id, $product->variant_id ? (string) $product->variant_id : null)],
            'releasit' => $s['releasit_selector'],
            'pay' => ['prepaid' => $s['prepaid_enabled'], 'advisor' => $s['advisor_enabled'],
                // la foto del comprobante se mira al subirla (ReceiptGate); un servidor de antes no lo manda: la página no pregunta
                'check_receipt' => ReceiptGate::on()],
            'courier' => $courier,
            // La venta extra: la casilla antes del resumen (null = no tiene o está apagada)
            'extra' => $extra !== null ? ['id' => $extra['id'], 'name' => $extra['name'], 'image' => $extra['image']]
                + StorefrontRules::extra($extra['price'], $extra, $rate, $shown($extra['name']), $calm) : null,
            // El formulario sin terminar (5A): si guarda el borrador (un servidor de antes no lo manda: la página no guarda nada)
            'abandoned' => ['on' => $s['abandoned_on']],
            // .242 (tienda-5): «Tu WhatsApp», para quien ya pagó con pago móvil y no puede enviar el formulario
            'contact' => ($text = StorefrontRules::localPhone($s['whatsapp_number'])) !== null ? ['number' => $s['whatsapp_number'], 'text' => $text] : null,
            'ts' => $ts = now()->timestamp,
            'sig' => StorefrontRules::sign($ts, (string) config('app.key')),
        ];
    }

    /**
     * Lo que se puede entregar hoy en cada lugar, como lo recibe la página: las ciudades con delivery y las encomiendas, con lo que
     * alcanza hasta la oferta más grande (nunca cuánto hay) y, con venta extra, lo que alcanza en los almacenes que también la
     * tienen (stock_x: 0 donde no se vende). La usan la configuración (con la caché de un minuto) y el rechazo del pedido ($fresh).
     *
     * Nunca «Agotado» (dueño, 22/12/2026): con el interruptor (y sin estar «En testeo»), van todas las ciudades con delivery, con su
     * estado. Las encomiendas: lo más que tiene alguna de las ciudades que las mandan (la página no sabe cuáles son).
     *
     * @return array{cities: list<array>, courier: ?array{companies: list<string>, stock: array, city_id: int, stock_x?: array}, min: int}
     */
    private function places(Product $product, array $base, array $s, bool $open, bool $fresh = false): array
    {
        $never = $s['never_sold_out'] && !$open;
        $origins = self::courierOrigins($s);
        $units = array_column(array_filter($base['offers'], fn ($o) => $o['is_active']), 'units');
        [$min, $cap] = $units ? [min($units), max($units)] : [1, 1];
        $reader = app(StorefrontStock::class);
        $stock = $reader->byCity((int) $product->id, [...array_column($base['cities'], 'id'), ...$origins], $fresh);
        $cities = [];
        foreach ($base['cities'] as $c) {
            if ($open || $never || StorefrontRules::canDeliver($stock[$c['id']] ?? null, $min)) {
                $cities[] = $c + ['stock' => StorefrontRules::stockShown($stock[$c['id']] ?? ['all' => 0, 'sizes' => []], $cap)]
                    + ($never ? ['state' => StorefrontRules::stateOf($c['name'])] : []);
            }
        }
        $most = StorefrontRules::mostStock(array_map(fn ($id) => $stock[$id] ?? null, $origins));
        $courier = $origins !== [] && StorefrontRules::canDeliver($most, $min)
            ? ['companies' => $s['courier_companies'], 'stock' => StorefrontRules::stockShown($most, $cap), 'city_id' => (int) $s['courier_origin_city_id']] : null;
        $extra = $base['extra'] ?? null;
        if ($extra !== null) {
            $withX = $reader->byCityWith((int) $product->id, $extra['id'], $extra['units'], [...array_column($cities, 'id'), ...($courier ? $origins : [])], $fresh);
            $x = fn (int $id) => in_array($id, $extra['not_sold_in'], true) || !isset($withX[$id])
                ? ['all' => 0, 'sizes' => array_map(fn () => 0, $stock[$id]['sizes'] ?? [])] : $withX[$id];
            foreach ($cities as $i => $c) {
                $cities[$i]['stock_x'] = StorefrontRules::stockShown($x((int) $c['id']), $cap);
            }
            if ($courier !== null) {
                $courier['stock_x'] = StorefrontRules::stockShown(StorefrontRules::mostStock(array_map($x, $origins)), $cap);
            }
        }

        return ['cities' => $cities, 'courier' => $courier, 'min' => $min];
    }

    /**
     * Nunca «Agotado»: lo que hay en este momento (sin caché), para la página de un cliente al que el servidor le acaba de decir
     * que no: con eso vuelve a hacer la cuenta y le muestra la opción que sigue. null con el interruptor apagado o en un producto
     * «En testeo» (la página hace como antes).
     *
     * @return ?array{cities: list<array{id: int, stock: array, stock_x?: array}>, courier: ?array}
     */
    public function stockNow(Product $product): ?array
    {
        $s = self::settingsFor($product);
        if (!$s['never_sold_out'] || self::sellsWithoutStock((int) $product->id, $s)) {
            return null;
        }
        $places = $this->places($product, $this->base($product), $s, false, true);

        return ['cities' => array_map(fn ($c) => array_intersect_key($c, ['id' => 1, 'stock' => 1, 'stock_x' => 1]), $places['cities']), 'courier' => $places['courier']];
    }

    /**
     * Lo que el formulario ofrece hoy en la landing de un producto, para el chat de la tienda (dueño, 15/12/2026: el chat
     * dice lo mismo que el formulario; hallazgo `tienda-8`). Solo lee, con las mismas piezas de config(): las ciudades con
     * agencia o centro logístico activos y stock hoy (para la oferta más chica), si van las encomiendas y con qué empresas,
     * si se puede pagar antes o con una asesora, las ofertas que se pueden despachar en alguna parte (en Bs con esa tasa) y
     * las tallas (agotadas aparte). El Delivery Express no va: lo ofrece solo el formulario (dueño, `.164`: «no coloquemos
     * nada del express en el sistema»).
     *
     * `.242` (negocio-1), igual que config() y el cargador: un producto «En testeo» con «Productos en testeo sin stock: dejar
     * pedir igual» sale en todas sus ciudades con delivery (al recibir), con todas sus ofertas y tallas (sin «Agotada»), sin
     * decirle al cliente que no hay stock; pagar ahora con pago móvil, solo en las ciudades con stock (prepaid_cities). La
     * encomienda sigue pidiendo stock en alguna de las ciudades que las mandan.
     *
     * Nunca «Agotado» (dueño, 22/12/2026), con la misma regla del formulario (StorefrontRules::deliveryMode): cities son solo las
     * ciudades donde de verdad se paga al recibir (hay, o no hay en ninguna parte y entra a «Sin Stock»); courier_cities, las que
     * tienen delivery pero hoy van por encomienda pagada antes; courier_when, las ofertas o tallas que en una de cities van por
     * encomienda; y courier_only, lo que sale por encomienda si no es todo (null). Ninguna talla sale agotada.
     *
     * @return array{form_on: bool, available: bool, never_sold_out: bool, cities: list<string>, courier_cities: list<string>,
     *               courier_when: array<string, list<array{sizes: ?list<string>, units: ?list<int>}>>,
     *               courier_only: ?list<array{sizes: ?list<string>, units: ?list<int>}>,
     *               no_stock: list<string>, no_stock_ok: bool, courier: ?list<string>,
     *               prepaid: bool, prepaid_cities: list<string>, advisor: bool,
     *               offers: list<array{units: int, title: string, badge: ?string, discount_pct: float, price_bs: ?int, saving_bs: ?int}>,
     *               sizes: array{on: list<string>, out: list<string>}}
     */
    public function chatFacts(Product $product, ?float $rate): array
    {
        $s = self::settings();
        $base = $this->base($product);
        $origins = self::courierOrigins($s);
        $units = array_column(array_filter($base['offers'], fn ($o) => $o['is_active']), 'units');
        $min = $units ? min($units) : 1;
        $stock = app(StorefrontStock::class)->byCity((int) $product->id, [...array_column($base['cities'], 'id'), ...$origins]);
        $open = self::sellsWithoutStock((int) $product->id, $s);
        $never = $s['never_sold_out'] && !$open;
        $cities = [];
        $noStock = [];
        $stocked = [];
        $courierCities = [];
        $courierWhen = [];
        // Nunca «Agotado»: de cada oferta y talla, si en ese lugar (null: el resto del país) va por encomienda
        $byCourier = fn (?int $cityId) => self::combos($base['variants'], $units ?: [1],
            fn (int $u, ?int $v) => StorefrontRules::deliveryMode($cityId, $u, $v, $stock, $origins)['mode'] === StorefrontRules::MODE_COURIER);
        foreach ($base['cities'] as $c) {
            $has = StorefrontRules::canDeliver($stock[$c['id']] ?? null, $min);
            if ($never) {
                $combos = $byCourier((int) $c['id']);
                if ($combos['min']) {
                    // ni la oferta más chica de ninguna talla se paga ahí al recibir
                    $courierCities[] = $c['name'];

                    continue;
                }
                $cities[] = $c['name'];
                if ($has) {
                    $stocked[] = $c['name'];
                }
                if ($combos['groups'] !== []) {
                    $courierWhen[$c['name']] = $combos['groups'];
                }

                continue;
            }
            if ($has) {
                $stocked[] = $c['name'];
            }
            // .242: en testeo sin stock, la ciudad sale igual (al recibir), como en el formulario
            if ($has || $open) {
                $cities[] = $c['name'];
            } else {
                $noStock[] = $c['name'];
            }
        }
        $most = StorefrontRules::mostStock(array_map(fn ($id) => $stock[$id] ?? null, $origins));
        $courier = $origins !== [] && StorefrontRules::canDeliver($most, $min) ? $s['courier_companies'] : null;
        $shipped = $never && $courier !== null ? $byCourier(null) : null;
        // los lugares donde se puede entregar hoy (las ciudades con delivery y las de las encomiendas), como el cargador
        $places = array_values(array_filter([...array_map(fn ($c) => $stock[$c['id']] ?? null, $base['cities']), $courier !== null ? $most : null]));
        $sellable = function (int $units, ?int $variantId = null) use ($places, $open, $never, $base): bool {
            // .242: en testeo sin stock, con alguna ciudad con delivery salen todas las ofertas y tallas (canSell del cargador).
            // Nunca «Agotado»: igual, en una ciudad con delivery todo se puede pedir
            if (($open || $never) && $base['cities'] !== []) {
                return true;
            }
            foreach ($places as $p) {
                if (StorefrontRules::canDeliver($p, $units, $variantId)) {
                    return true;
                }
            }

            return false;
        };
        $offers = [];
        // las mismas que filtra offers(), para que cada una conserve su % de descuento
        $active = array_values(array_filter($base['offers'], fn ($o) => $o['is_active'] && (int) $o['units'] >= 1));
        foreach (StorefrontRules::offers((float) $product->price, $active, $rate, mb_strtoupper($base['name'])) as $i => $o) {
            if ($sellable($o['units'])) {
                $offers[] = ['units' => $o['units'], 'title' => $o['title'], 'badge' => $o['badge'],
                    'discount_pct' => (float) ($active[$i]['discount_pct'] ?? 0), 'price_bs' => $o['price_bs'], 'saving_bs' => $o['saving_bs']];
            }
        }
        $sizes = ['on' => [], 'out' => []];
        foreach ($base['variants'] as $v) {
            $on = $sellable($min, (int) $v['id']);
            // Nunca «Agotado»: una talla que hoy no se puede pedir no se nombra
            if ($on || !$never) {
                $sizes[$on ? 'on' : 'out'][] = $v['title'];
            }
        }

        return [
            'form_on' => $this->enabledFor($product, $s),
            // .172: sin stock en ninguna parte el formulario no sale
            'available' => $cities !== [] || $courier !== null,
            'never_sold_out' => $never,
            'cities' => $cities,
            'courier_cities' => $courierCities,
            'courier_when' => $courierWhen,
            'courier_only' => $shipped !== null && !$shipped['all'] ? $shipped['groups'] : null,
            'no_stock' => $noStock,
            'no_stock_ok' => $open,
            'courier' => $courier,
            'prepaid' => $s['prepaid_enabled'],
            // .242: «Pagar ahora» sale solo donde hay stock (en testeo sin stock, el resto de las ciudades paga al recibir)
            'prepaid_cities' => $s['prepaid_enabled'] ? $stocked : [],
            'advisor' => $s['advisor_enabled'],
            'offers' => $offers,
            'sizes' => $sizes,
        ];
    }

    /**
     * Nunca «Agotado»: las ofertas y tallas que cumplen algo ($is), juntas para decirlas en una línea: las tallas con las mismas
     * unidades van en un grupo; sizes null = todas las tallas (o no tiene) y units null = todas las ofertas. min: si la oferta más
     * chica lo cumple en todas las tallas; all: si lo cumple todo.
     *
     * @param list<array{id: int, title: string}> $variants
     * @param list<int> $units
     * @param \Closure(int, ?int): bool $is
     * @return array{groups: list<array{sizes: ?list<string>, units: ?list<int>}>, min: bool, all: bool}
     */
    private static function combos(array $variants, array $units, \Closure $is): array
    {
        $units = array_values(array_unique(array_map('intval', $units)));
        sort($units);
        $by = [];
        $min = true;
        foreach ($variants ?: [['id' => null, 'title' => '']] as $v) {
            $yes = array_values(array_filter($units, fn (int $u) => $is($u, $v['id'] !== null ? (int) $v['id'] : null)));
            $min = $min && in_array($units[0], $yes, true);
            $by[implode(',', $yes)][] = $v['title'];
        }
        $groups = [];
        foreach ($by as $key => $titles) {
            if ((string) $key !== '') {
                $yes = array_map('intval', explode(',', (string) $key));
                $groups[] = ['sizes' => $variants === [] || count($by) === 1 ? null : $titles, 'units' => $yes === $units ? null : $yes];
            }
        }

        return ['groups' => $groups, 'min' => $min, 'all' => $groups === [['sizes' => null, 'units' => null]]];
    }

    /** Lo del producto que no depende de la tasa (30 segundos). */
    private function base(Product $product): array
    {
        return Cache::remember("storefront:base:{$product->id}:" . (Cache::get('storefront:version') ?? 0), self::CACHE_SECONDS, function () use ($product) {
            $design = StorefrontDesign::where('product_id', $product->id)->first();

            return [
                'name' => (string) ($product->showable_name ?: $product->title),
                'image' => $product->image ?: null,
                'offers' => ProductOffer::where('product_id', $product->id)->orderBy('position')->orderBy('id')->get()
                    ->map(fn ($o) => ['id' => $o->id, 'units' => $o->units, 'discount_pct' => $o->discount_pct, 'title' => $o->title, 'badge' => $o->badge,
                        'is_default' => $o->is_default, 'is_active' => $o->is_active])->all(),
                'variants' => ProductVariant::where('product_id', $product->id)->where('is_active', true)->orderBy('id')->get(['id', 'title', 'shopify_variant_id'])
                    ->map(fn ($v) => ['id' => $v->id, 'title' => (string) $v->title, 'shopify_id' => $v->shopify_variant_id ? (string) $v->shopify_variant_id : null])->all(),
                'cities' => self::codCities((int) $product->id),
                'texts' => StorefrontRules::texts($design?->texts),
                'colors' => StorefrontRules::colors($design?->colors),
                'font' => StorefrontRules::font($design?->font),
                'radius' => $design?->radius ?? 10,
                'css' => StorefrontRules::css($design?->custom_css),
                'style' => self::style((int) $product->id),
                'extra' => self::extraFor($product),
            ];
        });
    }

    /**
     * La venta extra que se ofrece hoy en el formulario de este producto, o null: prendida y que se pueda ofrecer (extraProblem).
     *
     * @return ?array{id: int, name: string, image: ?string, price: float, units: int, discount_pct: float, title: ?string, not_sold_in: list<int>}
     */
    private static function extraFor(Product $product): ?array
    {
        $row = StorefrontExtra::where('product_id', $product->id)->where('is_active', true)->first();
        $extra = $row ? Product::find($row->extra_product_id) : null;
        if (!$row || !$extra || self::extraProblem($product, $extra, $row->discount_pct) !== null) {
            return null;
        }

        return ['id' => (int) $extra->id, 'name' => self::nameOf($extra), 'image' => $extra->image ?: null, 'price' => (float) $extra->price,
            'units' => $row->units, 'discount_pct' => $row->discount_pct, 'title' => $row->title, 'not_sold_in' => self::notSoldIn((int) $extra->id)];
    }

    /**
     * La venta extra: por qué ese producto no se puede ofrecer (el mensaje para el dueño), o null si se puede. Tiene que ser
     * otro producto; y, si se va a ofrecer ($offering), con precio, sin tallas, con una compra registrada y sin quedar por debajo
     * de lo que costó la última (NEGOCIO.md, principios 1 y 14). Apagada, se guarda igual aunque después le hayan puesto tallas
     * o quitado el precio: apagar siempre se puede (y no vuelve a salir sola cuando se corrige).
     */
    public static function extraProblem(Product $main, ?Product $extra, float $pct, bool $offering = true): ?string
    {
        if ($extra === null) {
            return 'Ese producto ya no está en el sistema: elige otro.';
        }
        if ((int) $extra->id === (int) $main->id) {
            return 'La venta extra tiene que ser otro producto.';
        }
        if (!$offering) {
            return null;
        }
        if ((float) $extra->price <= 0) {
            return 'Ese producto no tiene precio en el sistema: ponle el precio primero.';
        }
        if (ProductVariant::where('product_id', $extra->id)->where('is_active', true)->exists()) {
            return 'Ese producto tiene tallas: por ahora la venta extra va sin tallas.';
        }
        $cost = PurchaseCost::for([(int) $extra->id])->at((int) $extra->id);
        if ($cost === null) {
            return 'Ese producto todavía no tiene costo: registra una compra.';
        }
        $loss = StorefrontRules::extraLoss((float) $extra->price, $pct, $cost);

        return $loss !== null ? 'Con ese descuento pierdes $' . number_format($loss, 2, ',', '.') . ' por unidad: bájalo.' : null;
    }

    /** La venta extra: las ciudades donde ese producto no se vende («Se vende en»). @return list<int> */
    public static function notSoldIn(int $productId): array
    {
        return ProductCityAvailability::where('product_id', $productId)->where('is_available', false)->pluck('city_id')->map(fn ($v) => (int) $v)->values()->all();
    }

    /** Cómo se llama un producto para el cliente (el de la landing o la venta extra). */
    public static function nameOf(Product $product): string
    {
        return (string) ($product->showable_name ?: $product->title);
    }

    /** Dónde se paga al recibir este producto (las ciudades con agencia o centro logístico activos). @return list<array{id: int, name: string}> */
    public static function codCities(int $productId): array
    {
        $withAgency = DB::table('city_agency')->join('users', 'users.id', '=', 'city_agency.agency_id')->where('city_agency.is_active', true)
            ->whereNull('users.deactivated_at')->distinct()->pluck('city_agency.city_id')->map(fn ($v) => (int) $v)->all();
        $withCenter = LogisticsCenter::where('is_active', true)->pluck('city_id')->map(fn ($v) => (int) $v)->all();
        $unavailable = ProductCityAvailability::where('product_id', $productId)->where('is_available', false)->pluck('city_id')->map(fn ($v) => (int) $v)->all();

        return StorefrontRules::codCities(City::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->all(),
            $withAgency, $withCenter, $unavailable);
    }

    /**
     * .242 (negocio-1; NEGOCIO.md, principio 7: se testea sin mercancía): con «Productos en testeo sin stock: dejar pedir
     * igual» prendido y la ficha del producto «En testeo» (product_profiles.phase, la misma que mira el plan de compras), se
     * pide aunque no haya stock: al recibir, y el pedido entra a «Sin Stock» como uno de Releasit. La fase se guarda 30 segundos.
     */
    public static function sellsWithoutStock(int $productId, ?array $settings = null): bool
    {
        if (!($settings ?? self::settings())['testing_no_stock']) {
            return false;
        }

        return Cache::remember("storefront:testing:{$productId}:" . (Cache::get('storefront:version') ?? 0), self::CACHE_SECONDS,
            fn () => DB::table('product_profiles')->where('product_id', $productId)->value('phase') === 'testing');
    }

    /**
     * Nunca «Agotado» (dueño, 22/12/2026: «de donde haya: primero la ciudad de siempre; si no hay, la que tenga más»): las ciudades
     * que mandan encomiendas, la de siempre primero. Vacío si las encomiendas están apagadas. Con «Nunca decir «Agotado»» apagado,
     * solo la de siempre, como antes. Quien necesite el stock de las encomiendas usa esto, no courier_origin_city_id.
     *
     * @return list<int>
     */
    public static function courierOrigins(array $s): array
    {
        if (!self::courierOn($s)) {
            return [];
        }
        $always = (int) $s['courier_origin_city_id'];

        return $s['never_sold_out'] ? array_values(array_unique([$always, ...array_map('intval', (array) $s['courier_city_ids'])])) : [$always];
    }

    /** `.168`: las encomiendas van si el dueño las prendió y eligió de qué ciudad salen. */
    public static function courierOn(array $s): bool
    {
        return $s['courier_enabled'] && $s['courier_origin_city_id'] !== null;
    }

    /**
     * `.168`: las oficinas activas de una empresa, por estado (10 minutos).
     *
     * @return list<array{id: int, state: string, city: ?string, name: string, address: ?string}>
     */
    public static function offices(string $company): array
    {
        return Cache::remember("storefront:offices:{$company}:" . (Cache::get('storefront:version') ?? 0), 600, fn () => CourierOffice::where('company', $company)
            ->where('is_active', true)->orderBy('state')->orderBy('city')->orderBy('name')->get(['id', 'state', 'city', 'name', 'address'])
            ->map(fn ($o) => ['id' => $o->id, 'state' => $o->state, 'city' => $o->city, 'name' => $o->name, 'address' => $o->address])->all());
    }

    /**
     * `.168`: la cuenta de pago móvil que le toca ahora al cliente (la que menos Bs lleva hoy), con lo que ve: sus datos.
     * Va firmada: al llegar el pedido, la orden se queda con esa.
     *
     * @return ?array{id: string, name: string, details: list<array{label: string, value: string}>}
     */
    public static function account(): ?array
    {
        $account = app(PaymentAccounts::class)->suggest();
        if (!$account) {
            return null;
        }
        $shown = PaymentAccounts::present($account);

        return ['id' => $account->id . '.' . self::accountSig($account->id), 'name' => $account->name,
            'details' => array_map(fn ($d) => ['label' => (string) ($d['label'] ?? ''), 'value' => (string) ($d['value'] ?? '')], $shown['details'])];
    }

    /** "12.firma" → 12 si la firma es nuestra (así nadie elige otra cuenta a mano). */
    public static function accountId(?string $signed): ?int
    {
        [$id, $sig] = array_pad(explode('.', (string) $signed, 2), 2, '');

        return ctype_digit($id) && hash_equals(self::accountSig((int) $id), $sig) ? (int) $id : null;
    }

    private static function accountSig(int $id): string
    {
        return substr(hash_hmac('sha256', "nvf-acc|{$id}", (string) config('app.key')), 0, 24);
    }

    /**
     * `.168`: el horario de atención de la tienda para el cliente y cuándo se vuelve a atender. Sin horario automático, el
     * del equipo (de lunes a sábado, de 8:00 a. m. a 7:00 p. m., el mismo de los mensajes de n8n).
     *
     * @return array{text: string, when: string}
     */
    public static function hours(?int $shopId): array
    {
        $shop = $shopId ? Shop::find($shopId) : null;
        $auto = $shop && $shop->auto_schedule_enabled && $shop->auto_open_at && $shop->auto_close_at;
        $open = $auto ? (string) $shop->auto_open_at : '08:00';
        $close = $auto ? (string) $shop->auto_close_at : '19:00';
        $days = $auto ? (is_array($shop->auto_open_days) ? $shop->auto_open_days : null) : [1, 2, 3, 4, 5, 6];
        $now = now()->toDateTimeImmutable();
        $holidays = \App\Services\Business\Holidays::dates(); // .307: el 24/12 decía «mañana», y el 25 tampoco se trabaja

        return ['text' => StorefrontRules::hoursText($open, $close, $days) ?? 'en horario de oficina',
            'when' => StorefrontRules::whenText($now, StorefrontRules::nextOpening($now, $open, $days, $holidays), $holidays)];
    }

    /** El estilo del formulario de un producto: «pro» (Profesional) o «classic» (el de siempre). */
    public static function style(int $productId): string
    {
        return StorefrontRules::styles(Setting::get(StorefrontRules::STYLES_SETTING))[$productId] ?? 'classic';
    }

    /** Guarda el estilo de un producto sin tocar el de los demás (dos guardados a la vez no se pisan). */
    public static function saveStyle(int $productId, string $style): void
    {
        DB::transaction(function () use ($productId, $style) {
            $row = Setting::where('key', StorefrontRules::STYLES_SETTING)->lockForUpdate()->first();
            $styles = StorefrontRules::styles(json_decode((string) $row?->value, true));
            unset($styles[$productId]);
            Setting::set(StorefrontRules::STYLES_SETTING, (object) ($styles + ($style === 'pro' ? [$productId => 'pro'] : [])));
        });
    }

    /** Después de cambiar ofertas o diseño, el formulario los toma enseguida. */
    public static function refresh(): void
    {
        Cache::forever('storefront:version', (int) (Cache::get('storefront:version') ?? 0) + 1);
    }
}

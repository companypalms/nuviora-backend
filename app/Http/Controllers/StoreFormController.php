<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\CourierOffice;
use App\Models\InventoryAuditLog;
use App\Models\OrderActivityLog;
use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\StorefrontDesign;
use App\Models\StorefrontExtra;
use App\Models\StorefrontOrder;
use App\Services\Finance\PurchaseCost;
use App\Services\Storefront\MetaCapi;
use App\Services\Storefront\PrepaidState;
use App\Services\Storefront\ShopifyPermit;
use App\Services\Storefront\ShopifyPermitRules;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontDrafts;
use App\Services\Storefront\PurchaseModes;
use App\Services\Storefront\StorefrontCount;
use App\Services\Storefront\StorefrontKpis;
use App\Services\Storefront\StorefrontStock;
use App\Services\Storefront\StorefrontRules;
use App\Services\StoreChat\LandingText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * `.164` "Formulario de la tienda" (solo el Admin): prenderlo, la tienda y el producto, sus ofertas y su diseño, el píxel y
 * la API de conversiones (la clave solo se escribe: nunca vuelve a la pantalla), el WhatsApp, el código para pegar en la
 * landing, los KPIs y los pedidos que entraron por ahí.
 *
 * `.168`: el pago anticipado, la asesora y las encomiendas (de qué ciudad salen, dónde se deja el paquete y la lista de
 * oficinas de MRW y Zoom), los mensajes al cliente, y las campañas de cada producto que mandan el Purchase al entregar.
 *
 * `.223`: «La tasa de hoy» (la de la landing al lado de la Binance del sistema) y las dos tasas de cada pago por adelantado;
 * y en cada pedido, si el "pedido hecho" no llegó a Meta (y por qué) o si todavía se está mandando.
 *
 * La venta extra (dueño, 15/12/2026, «apruebo todo»): en «Ofertas de X», la venta extra de cada producto (el producto, las
 * unidades, el % y «Activa»), con su precio, lo que se gana por unidad con el costo de su última compra, dónde sale hoy y
 * «En 30 días: N de M pedidos la sumaron»; y «+ venta extra» en los pedidos que la sumaron.
 *
 * El formulario sin terminar (5A, dueño 15/12/2026): en «Ajustes», «Guardar el formulario sin terminar» (apagado de entrada,
 * con su auditoría); la tarjeta «Formularios sin terminar» (abandonaron, recuperados y el grupo sin mensajes, de los últimos 7
 * días); y «↩ Recuperado» en los pedidos que volvieron por un mensaje (la 5B).
 *
 * El formulario por tienda (dueño, 22/12/2026): hasta 3 tiendas más, cada una con sus productos, su píxel, su clave (que
 * tampoco vuelve a la pantalla) y su código de prueba; «La tasa de hoy» de cada una; y en cada pedido, su tienda y si esa tienda
 * manda a Meta.
 *
 * Nunca «Agotado» (dueño, 22/12/2026): el interruptor «Nunca decir «Agotado»», las ciudades con «Puede mandar encomiendas» y, en
 * cada producto, «Hoy sale en» con todas las ciudades que las mandan.
 *
 * El permiso de Shopify (dueño, 23/12/2026): la firma de cada dominio, para que Shopify deje pasar al vigilante y al chat. Se guarda
 * cifrada, y ni ella ni un pedazo vuelve a la pantalla, a un error o a la auditoría (Storefront\ShopifyPermit).
 */
class StoreFormController extends Controller
{
    public function index(Request $request, StorefrontKpis $kpis)
    {
        $s = StorefrontCatalog::settings();
        $ids = $s['product_ids'];
        $products = Product::whereNotNull('product_id')->orderBy('showable_name')->orderBy('title')->get(['id', 'title', 'showable_name', 'product_id', 'price', 'image', 'variant_id']);
        // La venta extra: para elegirla, si tiene tallas y lo que costó su última compra
        $sized = array_flip(ProductVariant::where('is_active', true)->distinct()->pluck('product_id')->map(fn ($v) => (int) $v)->all());
        $costs = PurchaseCost::for($products->pluck('id')->all());

        return response()->json([
            'settings' => StorefrontCatalog::publicSettings($s),
            'shops' => Shop::orderBy('name')->get(['id', 'name', 'shopify_domain']),
            'products' => $products->map(fn ($p) => ['id' => $p->id, 'name' => $p->showable_name ?: $p->title, 'shopify_id' => (string) $p->product_id,
                'price' => (float) $p->price, 'image' => $p->image, 'sizes' => isset($sized[(int) $p->id]),
                'cost' => ($c = $costs->at((int) $p->id)) !== null ? round($c, 2) : null])->values(),
            'selected' => $products->whereIn('id', $ids)->map(fn ($p) => $this->selected($p))->values(),
            'orders' => $this->orders($ids),
            'kpis' => $kpis->current($ids),
            'base_url' => rtrim($request->getSchemeAndHttpHost(), '/'),
            'texts' => StorefrontRules::TEXTS,
            // El estilo «Profesional»: de qué texto de siempre toma cada uno el suyo y cuáles se pueden dejar vacíos (la vista previa
            // hace la misma cuenta que StorefrontRules::texts)
            'text_from' => StorefrontRules::PRO_FROM,
            'text_optional' => StorefrontRules::OPTIONAL_TEXTS,
            'colors' => StorefrontRules::COLORS,
            'formats' => StorefrontRules::CONTENT_FORMATS,
            'rate' => (float) \App\Models\Setting::get('rate_binance_usd', 0),
            // .223: «La tasa de hoy»: la última tasa que mandó tu landing al lado de la Binance del sistema
            'rate_check' => StorefrontRules::rateCheck(Cache::get(StorefrontCatalog::PAGE_RATE_KEY), (float) \App\Models\Setting::get('rate_binance_usd', 0)),
            // El formulario por tienda: la misma tarjeta para cada una de las otras tiendas (cada landing manda su tasa)
            'store_rate_checks' => $this->storeRateChecks($s),
            // .168
            'cod_cities' => City::whereIn('id', $this->deliveryCities($ids))
                ->orderBy('name')->get(['id', 'name']),
            // Nunca «Agotado»: las marcadas con «Puede mandar encomiendas» que hoy no tienen delivery (se quedó sin agencia): se ven, para
            // poder desmarcarlas
            'courier_cities_off' => City::whereIn('id', array_diff($s['courier_city_ids'], [$s['courier_origin_city_id']], $this->deliveryCities($ids)))->orderBy('name')->get(['id', 'name']),
            'couriers' => StorefrontRules::COURIERS,
            'offices' => CourierOffice::groupBy('company')->selectRaw('company, COUNT(*) n, SUM(is_active) active')->get()
                ->map(fn ($r) => ['company' => $r->company, 'total' => (int) $r->n, 'active' => (int) $r->active])->values(),
            'messages' => ['whatsapp_message_prepaid' => StorefrontRules::WHATSAPP_PREPAID, 'whatsapp_message_advisor' => StorefrontRules::WHATSAPP_ADVISOR,
                'whatsapp_message_courier' => StorefrontRules::WHATSAPP_COURIER],
            // .181: lo que le escribe el sistema al cliente de los casos nuevos sale con estas plantillas de Meta
            'templates' => array_values(StorefrontRules::TEMPLATES),
            'experiment' => $kpis->experiment($ids),
            // El permiso de Shopify: cómo está el de cada dominio, sin la firma (si falla, la pantalla sale sin esta parte)
            'shopify_permits' => rescue(fn () => app(ShopifyPermit::class)->panel(), null),
            // El formulario sin terminar (5A): la tarjeta «Formularios sin terminar»
            'abandoned' => StorefrontDrafts::card($ids),
            // La 5B: los mensajes de WhatsApp (si Meta no contesta, la tarjeta sale sin esta parte)
            'abandoned_whatsapp' => rescue(fn () => app(\App\Services\Storefront\AbandonedMessages::class)->card($ids), null),
        ]);
    }

    /**
     * El formulario sin terminar (5B), en la tarjeta: «Escribirle por WhatsApp (n8n)» (no se prende sin «Guardar el formulario
     * sin terminar» ni sin las 2 plantillas «Activa» en Meta), el tope del día, lo que cobra Meta por cada mensaje (USD, de tu
     * factura) y el grupo sin mensajes. Cada cambio queda en la auditoría.
     */
    public function saveAbandoned(Request $request)
    {
        $data = $request->validate([
            'whatsapp_on' => 'sometimes|boolean',
            'daily_max' => 'sometimes|integer|min:10|max:1000',
            'price_usd' => 'sometimes|nullable|numeric|min:0|max:1',
            'control' => 'sometimes|boolean',
        ]);
        $messages = app(\App\Services\Storefront\AbandonedMessages::class);
        $before = StorefrontCatalog::settings();
        $map = ['daily_max' => 'abandoned_daily_max', 'price_usd' => 'abandoned_price_usd', 'control' => 'abandoned_control'];
        $in = [];
        foreach ($map as $key => $setting) {
            if (array_key_exists($key, $data)) {
                $in[$setting] = $data[$key];
            }
        }
        if ($in !== []) {
            $saved = StorefrontCatalog::saveSettings($in);
            foreach ($map as $setting) {
                if ($before[$setting] !== $saved[$setting]) {
                    \App\Models\InventoryAuditLog::record('storefront_' . $setting, 'setting', null, [$setting => $before[$setting]], [$setting => $saved[$setting]],
                        'Cambiado en «Formulario de la tienda» › «Formularios sin terminar».');
                }
            }
        }
        if (array_key_exists('whatsapp_on', $data)) {
            $error = $messages->setOn((bool) $data['whatsapp_on']);
            abort_if($error !== null, 422, $error);
        }
        $s = StorefrontCatalog::settings();

        return response()->json(['message' => $s['abandoned_whatsapp_on'] ? 'Guardado. Los mensajes del formulario sin terminar están prendidos.'
            : 'Guardado. Los mensajes del formulario sin terminar están apagados.', 'abandoned_whatsapp' => $messages->card($s['product_ids'])]);
    }

    /** El formulario por tienda: una pantalla abierta desde antes no pisa lo que se guardó en otra. */
    private const STORES_CHANGED = 'Las otras tiendas cambiaron en otra pantalla. Recarga esta página y vuelve a hacer el cambio: así no se borra nada de lo guardado.';

    public function saveSettings(Request $request)
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'shop_id' => 'nullable|integer|exists:shops,id',
            'product_ids' => 'present|array|max:20',
            'product_ids.*' => 'integer|exists:products,id',
            'express_usd' => 'required|numeric|min:0|max:50',
            'whatsapp_number' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9\s\-]{10,18}$/'],
            'whatsapp_message' => 'required|string|max:1000',
            'allowed_origins' => 'present|array|max:10',
            'allowed_origins.*' => 'string|max:120',
            'releasit_selector' => 'nullable|string|max:500',
            'pixel_id' => ['nullable', 'string', 'regex:/^\d{6,20}$/'],
            'capi_token' => 'nullable|string|max:600',
            'capi_token_clear' => 'sometimes|boolean',
            'capi_test_code' => 'nullable|string|max:40',
            'content_id_format' => 'required|in:' . implode(',', array_keys(StorefrontRules::CONTENT_FORMATS)),
            'content_region' => ['required', 'string', 'regex:/^[A-Za-z]{2}$/'],
            'send_initiate' => 'required|boolean',
            'send_pageview' => 'required|boolean',
            'daily_max' => 'required|integer|min:10|max:5000',
            // .168
            'prepaid_enabled' => 'sometimes|boolean',
            'advisor_enabled' => 'sometimes|boolean',
            'courier_enabled' => 'sometimes|boolean',
            'courier_companies' => 'sometimes|array',
            'courier_companies.*' => 'string|in:' . implode(',', StorefrontRules::COURIERS),
            'courier_origin_city_id' => 'nullable|integer|exists:cities,id',
            'courier_dropoff' => 'sometimes|array',
            'courier_dropoff.*' => 'nullable|string|max:500',
            'courier_fee_usd' => 'sometimes|nullable|numeric|min:0|max:100', // .174
            // el promedio propio de MRW o de Zoom (un panel viejo no lo manda: queda el que estaba)
            'courier_fee_by_company' => 'sometimes|array:' . implode(',', StorefrontRules::COURIERS),
            'courier_fee_by_company.*' => 'nullable|numeric|min:0|max:100',
            'courier_trip_usd' => 'sometimes|nullable|numeric|min:0.01|max:100', // la carrera de las encomiendas del día
            // Los dos viajes de encomiendas (un panel viejo no los manda: quedan los que estaban)
            'courier_trips_on' => 'sometimes|boolean',
            'courier_cutoff' => 'sometimes|required|date_format:H:i',
            'courier_trip_time' => 'sometimes|required|date_format:H:i',
            'courier_trip_days' => 'sometimes|required|array|min:1',
            'courier_trip_days.*' => 'integer|between:1,7',
            'whatsapp_message_prepaid' => 'sometimes|nullable|string|max:1000',
            'whatsapp_message_advisor' => 'sometimes|nullable|string|max:1000',
            'whatsapp_message_courier' => 'sometimes|nullable|string|max:1000',
            // .242: un producto «En testeo» sin stock se pide igual (negocio-1) y el tope por hora de una conexión (tienda-5)
            'testing_no_stock' => 'sometimes|boolean',
            'ip_hour_max' => 'sometimes|integer|min:10|max:200',
            // Ofertas por ciudad: «Las ofertas siguen la ciudad del cliente»
            'offers_by_city' => 'sometimes|boolean',
            // El formulario sin terminar (5A): «Guardar el formulario sin terminar»
            'abandoned_on' => 'sometimes|boolean',
            // Lo agotado: «Mostrar lo agotado y contar a quien lo quiso»
            'show_sold_out' => 'sometimes|boolean',
            // Nunca «Agotado» (dueño, 22/12/2026): el interruptor y las ciudades con «Puede mandar encomiendas» (un panel viejo no las
            // manda: quedan las que estaban)
            'never_sold_out' => 'sometimes|boolean',
            'courier_city_ids' => 'sometimes|nullable|array|max:50',
            'courier_city_ids.*' => 'integer|exists:cities,id',
            // El formulario por tienda: sin «stores» (un panel viejo), quedan las que estaban
            'stores' => 'sometimes|array|max:' . StorefrontRules::STORES_MAX,
            'stores.*.shop_id' => 'required|integer|exists:shops,id',
            'stores.*.product_ids' => 'present|array|max:50',
            'stores.*.product_ids.*' => 'integer|exists:products,id',
            'stores.*.pixel_id' => ['nullable', 'string', 'regex:/^\d{6,20}$/'],
            'stores.*.capi_token' => 'nullable|string|max:600',
            'stores.*.capi_token_clear' => 'sometimes|boolean',
            'stores.*.capi_test_code' => 'nullable|string|max:40',
            // las tiendas que esa pantalla tenía al abrirse, con lo suyo: si ya no son las guardadas, no se pisa lo de la otra pantalla
            'stores_loaded' => 'sometimes|array',
            'stores_loaded.*.shop_id' => 'required|integer',
            'stores_loaded.*.product_ids' => 'present|array',
            'stores_loaded.*.product_ids.*' => 'integer',
            'stores_loaded.*.pixel_id' => 'nullable|string',
            'stores_loaded.*.capi_set' => 'required|boolean',
            'stores_loaded.*.capi_test_code' => 'nullable|string',
            'stores_loaded.*.capi_rev' => 'nullable|string',
        ], [
            'courier_city_ids.*' => 'Una de las ciudades de «Puede mandar encomiendas» ya no está en el sistema. Recarga la página y vuelve a marcarlas.',
            'stores_loaded.*' => self::STORES_CHANGED,
            'courier_trip_usd.*' => 'El precio de la carrera de encomiendas va de $0,01 a $100. Déjalo vacío para usar la tarifa normal de la agencia.',
            'courier_cutoff.*' => 'Escribe a qué hora se cierra la lista de las encomiendas.',
            'courier_trip_time.*' => 'Escribe a qué hora salen los viajes de las encomiendas.',
            'courier_trip_days.*' => 'Elige al menos un día para los viajes de las encomiendas.',
            'courier_trip_days.*.*' => 'Elige al menos un día para los viajes de las encomiendas.',
            'stores.max' => 'Puedes tener hasta ' . StorefrontRules::STORES_MAX . ' tiendas más.',
            'stores.*.shop_id.*' => 'Elige cuál es la otra tienda.',
            'stores.*.product_ids.*.*' => 'Uno de los productos de la otra tienda ya no está en el sistema: quítalo.',
            'stores.*.product_ids.*' => 'Elige qué productos se venden en la otra tienda (hasta 50), o quita esa tienda.',
            'stores.*.pixel_id.*' => 'El número del píxel de la otra tienda lleva solo números (de 6 a 20).',
            'stores.*.capi_token.*' => 'La clave de la API de conversiones de la otra tienda no es válida (hasta 600 letras).',
            'stores.*.capi_test_code.*' => 'El código de prueba de la otra tienda no es válido (hasta 40 letras).',
        ]);
        abort_if($data['enabled'] && empty($data['shop_id']), 422, 'Elige tu tienda antes de prender el formulario.');
        abort_if($data['enabled'] && $data['product_ids'] === [], 422, 'Elige el producto donde va el formulario.');
        foreach ($data['allowed_origins'] as $o) {
            abort_if(StorefrontRules::origin($o) === null, 422, "«{$o}» no es una dirección de tu tienda (empieza con https://).");
        }
        // .168: las encomiendas salen de una ciudad donde se paga al recibir (con su agencia y su stock)
        if (!empty($data['courier_enabled'])) {
            abort_if(empty($data['courier_origin_city_id']), 422, 'Elige de qué ciudad salen las encomiendas.');
            abort_if(!in_array((int) $data['courier_origin_city_id'], $this->deliveryCities($data['product_ids']), true), 422, 'Las encomiendas salen de una ciudad con agencia (donde se paga al recibir).');
        }
        $noShopify = Product::whereIn('id', $data['product_ids'])->whereNull('product_id')->exists();
        abort_if($noShopify, 422, 'Ese producto no está unido a Shopify todavía: pásale su link a tu asistente.');
        $before = StorefrontCatalog::settings();
        abort_if(($data['courier_cutoff'] ?? $before['courier_cutoff']) > ($data['courier_trip_time'] ?? $before['courier_trip_time']), 422,
            'La lista de las encomiendas se cierra antes de que salga el viaje: revisa las dos horas.');
        $this->checkCourierCities($data, $before);
        abort_if(isset($data['stores'], $data['stores_loaded']) && !StorefrontCatalog::sameStores($data['stores_loaded'], $before), 422, self::STORES_CHANGED);
        $this->checkDefault($data, $before);
        $this->checkStores($data['stores'] ?? $before['stores'], !empty($data['shop_id']) ? (int) $data['shop_id'] : null, isset($data['stores']));
        $saved = StorefrontCatalog::saveSettings($data + ['releasit_selector' => '', 'pixel_id' => '', 'capi_test_code' => '']);
        StorefrontKpis::forget($saved['product_ids']);
        // .242: el interruptor del testeo sin stock y el tope por conexión quedan en la auditoría, como los demás
        // interruptores que se encienden al publicar; desde las ofertas por ciudad, también el suyo
        foreach (['testing_no_stock' => 'storefront_testing_no_stock', 'ip_hour_max' => 'storefront_ip_hour_max',
            'offers_by_city' => 'storefront_offers_by_city', 'abandoned_on' => 'storefront_abandoned', 'show_sold_out' => 'storefront_show_sold_out',
            'never_sold_out' => 'storefront_never_sold_out', 'courier_city_ids' => 'storefront_courier_cities',
            'courier_trip_usd' => 'storefront_courier_trip_usd', 'courier_trips_on' => 'storefront_courier_trips', 'courier_cutoff' => 'storefront_courier_cutoff',
            'courier_trip_time' => 'storefront_courier_trip_time', 'courier_trip_days' => 'storefront_courier_trip_days'] as $key => $action) {
            if ($before[$key] !== $saved[$key]) {
                \App\Models\InventoryAuditLog::record($action, 'setting', null, [$key => $before[$key]], [$key => $saved[$key]], 'Cambiado en «Formulario de la tienda» › «Ajustes».');
            }
        }
        // El formulario por tienda: qué cambió en las otras tiendas, sin las claves (solo si están puestas)
        if ($before['stores'] !== $saved['stores']) {
            $keys = fn (array $s) => array_column($s['stores'], 'capi_token', 'shop_id');
            $newKeys = array_keys(array_filter($keys($saved), fn ($token, $shopId) => $token !== null && $token !== ($keys($before)[$shopId] ?? null), ARRAY_FILTER_USE_BOTH));
            InventoryAuditLog::record('storefront_stores', 'setting', null, ['stores' => StorefrontCatalog::publicSettings($before)['stores']],
                ['stores' => StorefrontCatalog::publicSettings($saved)['stores']] + ($newKeys !== [] ? ['new_key_shops' => $newKeys] : []),
                'Cambiado en «Formulario de la tienda» › «Ajustes».');
        }

        return response()->json(['message' => $saved['enabled'] ? 'Guardado. El formulario está prendido.' : 'Guardado. El formulario está apagado.',
            'settings' => StorefrontCatalog::publicSettings($saved)]);
    }

    /** «Permiso de Shopify»: guarda la firma de un dominio. Antes la prueba; si Shopify no la acepta, no se guarda. */
    public function savePermit(Request $request, ShopifyPermit $permit)
    {
        $data = $request->validate(['host' => 'required|string|max:253', 'input' => 'required|string|max:' . ShopifyPermitRules::MAX,
            'signature' => 'required|string|max:' . ShopifyPermitRules::MAX], [
                '*.required' => 'Faltan los dos valores: «Signature-Input» y «Signature».',
                '*' => 'Eso no parece una firma de Shopify: cópiala otra vez, con su botón de copiar.',
            ]);
        $saved = $permit->save(strtolower($data['host']), $data['input'], $data['signature']);

        return $saved['error'] !== null ? response()->json(['message' => $saved['error']], 422)
            : response()->json(['message' => $saved['message'], 'permits' => $permit->panel()]);
    }

    /** «Probar ahora». */
    public function testPermit(Request $request, ShopifyPermit $permit)
    {
        $data = $request->validate(['host' => 'required|string|max:253']);

        return response()->json($permit->test(strtolower($data['host'])) + ['permits' => $permit->panel()]);
    }

    /** «Quitar el permiso»: el sistema vuelve a abrir las landings de ese dominio sin firma. */
    public function removePermit(Request $request, ShopifyPermit $permit)
    {
        $data = $request->validate(['host' => 'required|string|max:253']);
        $permit->remove(strtolower($data['host']));

        return response()->json(['message' => "Quitado el permiso de {$data['host']}.", 'permits' => $permit->panel()]);
    }

    /**
     * Las ciudades con delivery (con agencia o centro logístico) de alguno de estos productos.
     *
     * @return list<int>
     */
    private function deliveryCities(array $productIds): array
    {
        return collect($productIds)->flatMap(fn ($id) => array_column(StorefrontCatalog::codCities((int) $id), 'id'))->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Nunca «Agotado»: una ciudad que se marca con «Puede mandar encomiendas» tiene que tener agencia o centro logístico (de ahí sale
     * el paquete). Las que ya estaban marcadas no frenan el guardado si se quedaron sin agencia: ahí no hay stock y no se usan.
     */
    private function checkCourierCities(array $data, array $before): void
    {
        $known = [...$before['courier_city_ids'], (int) ($data['courier_origin_city_id'] ?? $before['courier_origin_city_id'])];
        $new = array_diff(array_map('intval', $data['courier_city_ids'] ?? []), $known);
        $bad = $new === [] ? [] : array_diff($new, $this->deliveryCities($data['product_ids']));
        abort_if($bad !== [], 422, '«' . City::whereIn('id', $bad)->orderBy('name')->pluck('name')->implode('», «')
            . '» no puede mandar encomiendas: tiene que ser una ciudad con agencia o centro logístico.');
    }

    /**
     * El formulario por tienda: lo que no puede quedar en las otras tiendas. También con las que ya estaban ($sent = false: un
     * panel viejo que no las manda), por si ahora «Tu tienda» es una de ellas.
     */
    private function checkStores(array $stores, ?int $defaultShop, bool $sent): void
    {
        $seen = [];
        $owner = [];
        $name = fn (int $id) => (string) Shop::whereKey($id)->value('name');
        foreach ($stores as $store) {
            $shopId = (int) $store['shop_id'];
            abort_if($shopId === $defaultShop, 422, "«{$name($shopId)}» no puede ser «Tu tienda» y otra tienda a la vez: elige una distinta.");
            if (!$sent) {
                continue;
            }
            abort_if(isset($seen[$shopId]), 422, "«{$name($shopId)}» está dos veces: déjala una sola vez.");
            $seen[$shopId] = true;
            abort_if($store['product_ids'] === [], 422, "Elige qué productos se venden en «{$name($shopId)}», o quita esa tienda.");
            foreach (array_unique(array_map('intval', $store['product_ids'])) as $id) {
                if (isset($owner[$id])) {
                    abort(422, '«' . StorefrontCatalog::nameOf(Product::findOrFail($id)) . "» está en dos tiendas («{$name($owner[$id])}» y «{$name($shopId)}»): déjalo en una sola.");
                }
                $owner[$id] = $shopId;
            }
        }
        abort_if($owner !== [] && Product::whereIn('id', array_keys($owner))->whereNull('product_id')->exists(), 422,
            'Uno de los productos de la otra tienda no está unido a Shopify todavía: pásale su link a tu asistente.');
    }

    /**
     * El formulario por tienda: una tienda que se quitó ya no tiene guardados su píxel ni su clave. Para ponerla como «Tu tienda»
     * hay que escribirlos (o borrar los que hay): los de la tienda anterior no le sirven.
     */
    private function checkDefault(array $data, array $before): void
    {
        $shopId = (int) ($data['shop_id'] ?? 0);
        if ($shopId === $before['shop_id'] || !in_array($shopId, $before['past_shops'], true)) {
            return;
        }
        $samePixel = $before['pixel_id'] !== '' && (string) ($data['pixel_id'] ?? '') === $before['pixel_id'];
        $sameKey = $before['capi_token'] !== null && trim((string) ($data['capi_token'] ?? '')) === '' && empty($data['capi_token_clear']);
        abort_if($samePixel || $sameKey, 422, '«' . Shop::whereKey($shopId)->value('name') . '» fue otra tienda y su píxel y su clave ya no están guardados: escríbelos en «Meta» '
            . '(o borra los que hay) antes de ponerla como «Tu tienda». Los de ahora son de otra tienda.');
    }

    /** El formulario por tienda: «La tasa de hoy» de cada una de las otras tiendas. */
    private function storeRateChecks(array $s): array
    {
        $names = Shop::whereIn('id', array_column($s['stores'], 'shop_id'))->pluck('name', 'id');
        $system = (float) \App\Models\Setting::get('rate_binance_usd', 0);

        return array_map(fn ($store) => ['shop_id' => $store['shop_id'], 'shop' => $names[$store['shop_id']] ?? null]
            + StorefrontRules::rateCheck(Cache::get(StorefrontCatalog::pageRateKey($store['shop_id'], $s)), $system), $s['stores']);
    }

    /** Las ofertas del producto, como las de Releasit (se reemplazan todas). */
    public function saveOffers(Request $request, Product $product)
    {
        $data = $request->validate([
            'offers' => 'present|array|max:6',
            'offers.*.units' => 'required|integer|min:1|max:10',
            'offers.*.discount_pct' => 'required|numeric|min:0|max:90',
            'offers.*.title' => 'nullable|string|max:120',
            'offers.*.badge' => 'nullable|string|max:60',
            'offers.*.is_default' => 'required|boolean',
            'offers.*.is_active' => 'required|boolean',
        ]);
        abort_if(count(array_filter($data['offers'], fn ($o) => $o['is_default'])) > 1, 422, 'Solo una oferta puede salir marcada.');
        DB::transaction(function () use ($product, $data) {
            ProductOffer::where('product_id', $product->id)->delete();
            foreach (array_values($data['offers']) as $i => $o) {
                ProductOffer::create(['product_id' => $product->id, 'position' => $i] + $o);
            }
        });
        StorefrontCatalog::refresh();

        return response()->json(['message' => 'Ofertas guardadas.', 'product' => $this->selected($product->fresh())]);
    }

    /**
     * La venta extra de este producto (dueño, 15/12/2026): otro producto, de 1 a 3 unidades y su % de descuento. Prendida
     * («Activa»), además con precio, sin tallas, con una compra registrada y sin quedar por debajo de su costo. Apagarla siempre se
     * puede, aunque al producto le hayan puesto tallas o quitado el precio. Una por producto. Cuando se prende o se apaga, queda en
     * la auditoría, como los otros interruptores.
     */
    public function saveExtra(Request $request, Product $product)
    {
        $data = $request->validate([
            'extra_product_id' => 'required|integer|exists:products,id',
            'units' => 'required|integer|min:1|max:3',
            'discount_pct' => 'required|numeric|min:0|max:90',
            'title' => 'nullable|string|max:120',
            'is_active' => 'required|boolean',
        ]);
        $problem = StorefrontCatalog::extraProblem($product, Product::find($data['extra_product_id']), (float) $data['discount_pct'], (bool) $data['is_active']);
        abort_if($problem !== null, 422, $problem);
        $was = (bool) StorefrontExtra::where('product_id', $product->id)->value('is_active');
        $row = StorefrontExtra::updateOrCreate(['product_id' => $product->id], ['extra_product_id' => (int) $data['extra_product_id'], 'units' => (int) $data['units'],
            'discount_pct' => round((float) $data['discount_pct'], 2), 'title' => trim((string) ($data['title'] ?? '')) ?: null, 'is_active' => (bool) $data['is_active']]);
        if ($was !== $row->is_active) {
            InventoryAuditLog::record('storefront_extra', 'product', (int) $product->id, ['is_active' => $was],
                ['is_active' => $row->is_active, 'extra_product_id' => $row->extra_product_id, 'discount_pct' => $row->discount_pct], 'Cambiado en «Formulario de la tienda» › «Venta extra».');
        }
        StorefrontCatalog::refresh();

        return response()->json(['message' => $row->is_active ? 'Venta extra guardada y prendida: sale donde la misma agencia tiene los dos productos.' : 'Venta extra guardada (apagada).',
            'product' => $this->selected($product->fresh())]);
    }

    /** El diseño del formulario en la landing de este producto. */
    public function saveDesign(Request $request, Product $product)
    {
        $data = $request->validate([
            'texts' => 'present|array',
            'texts.*' => 'nullable|string|max:300',
            'colors' => 'present|array',
            'colors.*' => ['nullable', 'string', 'regex:/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/'],
            'font' => ['nullable', 'string', 'regex:/^[A-Za-z0-9 ]{2,60}$/'],
            'radius' => 'nullable|integer|min:0|max:30',
            'custom_css' => 'nullable|string|max:20000',
            'style' => ['nullable', \Illuminate\Validation\Rule::in(StorefrontRules::STYLES)], // sin él (un panel de antes), no se toca
        ]);
        $texts = StorefrontRules::ownTexts($data['texts']);
        $colors = array_filter(array_intersect_key($data['colors'], StorefrontRules::COLORS), fn ($v, $k) => $v && strtoupper($v) !== StorefrontRules::COLORS[$k], ARRAY_FILTER_USE_BOTH);
        StorefrontDesign::updateOrCreate(['product_id' => $product->id], ['texts' => $texts ?: null, 'colors' => $colors ?: null,
            'font' => $data['font'] ?? null, 'radius' => $data['radius'] ?? null, 'custom_css' => $data['custom_css'] ?? null]);
        if (isset($data['style'])) {
            StorefrontCatalog::saveStyle((int) $product->id, $data['style']);
        }
        StorefrontCatalog::refresh();

        return response()->json(['message' => 'Diseño guardado.', 'product' => $this->selected($product->fresh())]);
    }

    /**
     * `.171` (dueño, 2026-11-21: "sin duplicar campañas"): "Purchase según cómo paga el cliente" en todo el producto, desde
     * hoy (al apagarlo, hoy queda como su último día).
     */
    public function savePurchaseMode(Request $request, Product $product)
    {
        $on = (bool) $request->validate(['on' => 'required|boolean'])['on'];
        PurchaseModes::setProduct($product->id, $on);
        StorefrontKpis::forget(StorefrontCatalog::settings()['product_ids']);
        $name = $product->showable_name ?: $product->title;

        return response()->json(['message' => $on
            ? "Prendido: desde hoy el Purchase de {$name} sale según cómo paga el cliente."
            : "Apagado: el Purchase de {$name} vuelve a salir al pedir, como siempre.", 'product' => $this->selected($product->fresh())]);
    }

    /**
     * «¿Funciona?» › «Corregir la fecha» (dueño, 28/12/2026): desde qué día se cuenta el formulario de un producto. Sin fecha,
     * vuelve a la que sale sola. No vale un día en que el formulario no estaba en la página.
     */
    public function saveCountFrom(Request $request, Product $product, StorefrontKpis $kpis)
    {
        $date = $request->validate(['date' => 'present|nullable|date_format:Y-m-d|before_or_equal:today|after_or_equal:2026-11-19'],
            ['date.*' => 'Elige un día que ya haya empezado, desde el 19/11/2026.'])['date'];
        $ids = StorefrontCatalog::settings()['product_ids'];
        abort_if(!in_array((int) $product->id, $ids, true), 422, 'Ese producto ya no usa el formulario. Recarga la página.');
        $before = StorefrontCount::saved()[$product->id] ?? null;
        if ($date !== null) {
            $ep = (new StorefrontCount())->for((int) $product->id, $date);
            abort_if($ep === null || !$ep['manual'] || $ep['from'] !== $date, 422, 'Ese día el formulario no estaba en la página: elige uno después.');
        }
        StorefrontCount::save((int) $product->id, $date);
        StorefrontKpis::forget($ids);
        if ($before !== $date) {
            InventoryAuditLog::record('storefront_count_from', 'product', (int) $product->id, ['count_from' => $before], ['count_from' => $date],
                'Cambiado en «Formulario de la tienda» › «¿Funciona?».');
        }

        return response()->json(['message' => $date ? 'Listo: se cuenta desde el ' . \Illuminate\Support\Carbon::parse($date)->format('d/m/Y') . '.' : 'Listo: vuelve la fecha automática.',
            'kpis' => $kpis->current($ids)]);
    }

    /**
     * `.170` (dueño, 2026-11-21: "quiero probar que podamos enviar bien los eventos de meta de purchase… antes de prender
     * campañas"): el Purchase de un pedido de prueba de una campaña "al entregar", como si ya se hubiera entregado (con su
     * hora y su total, por el mismo camino), sin cambiarle nada al pedido. Solo con el código de prueba de eventos puesto.
     *
     * `.223` (tienda-2): va por MetaCapi::test(), con su propio número de evento, y no escribe en el pedido: se puede repetir y,
     * al entregarlo de verdad, sale su Purchase real (sin el código de prueba).
     */
    public function testPurchase(StorefrontOrder $front)
    {
        // El formulario por tienda: el código, el píxel y la clave de la tienda del pedido
        $s = StorefrontCatalog::settingsForOrder($front);
        $why = match (true) {
            $s['capi_test_code'] === '' => 'Primero pon el «Código de prueba de eventos» de Meta y guarda.',
            StorefrontCatalog::capiToken($s) === null || $s['pixel_id'] === '' => 'Falta el número del píxel o la clave de la API de conversiones.',
            $front->purchase_mode !== 'delivery' || $front->payment === StorefrontOrder::PREPAID
                => 'Este pedido no espera la entrega: su Purchase salió al pedir.',
            $front->capi_status === 'sent' => 'Meta ya recibió el Purchase de este pedido.',
            default => null,
        };
        if ($why) {
            return response()->json(['message' => $why], 422);
        }
        $r = app(MetaCapi::class)->test($front, StorefrontRules::deliveredTime($front->created_at?->timestamp ?? time(), time()), $s['capi_test_code']);
        if (!$r['ok']) {
            return response()->json(['message' => 'Meta no recibió el Purchase: ' . rtrim($r['error'] ?: 'no respondió', '. ') . '.'], 422);
        }
        OrderActivityLog::create(['order_id' => $front->order_id, 'action' => 'storefront_test_purchase',
            'description' => 'Purchase de prueba mandado a Meta con el código de prueba (no cuenta para las campañas), como si el pedido se hubiera entregado. El pedido no cambió: al entregarlo de verdad sale su Purchase.']);

        return response()->json(['message' => 'Meta recibió el Purchase de prueba: míralo en «Probar eventos». Al entregarlo de verdad sale su Purchase normal.', 'orders' => $this->orders($s['product_ids'])]);
    }

    /** `.168`: las oficinas de encomienda de una empresa (para buscarlas, apagarlas o agregar una). */
    public function offices(Request $request)
    {
        $data = $request->validate(['company' => 'required|in:' . implode(',', StorefrontRules::COURIERS), 'q' => 'nullable|string|max:80']);
        $q = trim((string) ($data['q'] ?? ''));

        return response()->json(['offices' => CourierOffice::where('company', $data['company'])
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('city', 'like', "%{$q}%")->orWhere('state', 'like', "%{$q}%")
                ->orWhere('address', 'like', "%{$q}%")))
            ->orderBy('state')->orderBy('city')->orderBy('name')->limit(300)->get(['id', 'company', 'state', 'city', 'name', 'address', 'code', 'is_active', 'source'])]);
    }

    public function addOffice(Request $request)
    {
        $data = $request->validate(['company' => 'required|in:' . implode(',', StorefrontRules::COURIERS), 'state' => 'required|string|max:60',
            'city' => 'nullable|string|max:80', 'name' => 'required|string|max:120', 'address' => 'nullable|string|max:300']);
        $office = CourierOffice::create($data + ['code' => 'duenio-' . Str::lower(Str::random(10)), 'source' => 'dueño', 'is_active' => true]);
        StorefrontCatalog::refresh();

        return response()->json(['message' => 'Oficina agregada.', 'office' => $office]);
    }

    public function updateOffice(Request $request, CourierOffice $office)
    {
        $data = $request->validate(['is_active' => 'sometimes|boolean', 'state' => 'sometimes|string|max:60', 'city' => 'sometimes|nullable|string|max:80',
            'name' => 'sometimes|string|max:120', 'address' => 'sometimes|nullable|string|max:300']);
        $office->update($data);
        StorefrontCatalog::refresh();

        return response()->json(['message' => $office->is_active ? 'Oficina guardada.' : 'Oficina apagada: ya no sale en el formulario.', 'office' => $office]);
    }

    /** Un producto elegido: sus ofertas, su diseño, dónde se paga al recibir y si el precio de su página cuadra. */
    private function selected(Product $p): array
    {
        $design = StorefrontDesign::where('product_id', $p->id)->first();
        $page = Cache::get("storefront:page_price:{$p->id}");
        $warnings = array_values(array_filter([
            (float) $p->price <= 0 ? 'No tiene precio en el sistema: ponle el precio para que el formulario pueda calcular el total.' : null,
            $page !== null && abs((float) $page - (float) $p->price) >= 0.01
                ? 'Tu página dice $' . number_format((float) $page, 2, ',', '.') . ' y el sistema $' . number_format((float) $p->price, 2, ',', '.') . ': el formulario cobra el del sistema. Corrige el que esté mal.' : null,
            !$p->image ? 'No tiene foto en el sistema: las ofertas salen sin foto.' : null,
        ]));

        return ['id' => $p->id, 'name' => $p->showable_name ?: $p->title, 'shopify_id' => (string) $p->product_id, 'price' => (float) $p->price, 'image' => $p->image,
            'page_price' => $page, 'warnings' => $warnings,
            'offers' => ProductOffer::where('product_id', $p->id)->orderBy('position')->orderBy('id')->get(['id', 'units', 'discount_pct', 'title', 'badge', 'is_default', 'is_active']),
            'design' => ['texts' => (object) ($design?->texts ?? []), 'colors' => (object) ($design?->colors ?? []), 'font' => $design?->font, 'radius' => $design?->radius,
                'custom_css' => $design?->custom_css, 'style' => StorefrontCatalog::style((int) $p->id)],
            // La estética (22/12/2026): la página que abre «Copiar los colores de mi landing» (null = el dueño la pega)
            'landing_url' => $this->landingUrl($p),
            'cities' => StorefrontCatalog::codCities($p->id),
            // .171: desde cuándo manda el Purchase según cómo paga el cliente (null = apagado)
            'purchase_by_payment' => PurchaseModes::productSince($p->id),
            // .172: qué sale hoy en el formulario, con el stock de cada ciudad
            'stock' => $this->stockToday($p)] + $this->extraBlock($p);
    }

    /**
     * La landing del producto, para «Copiar los colores de mi landing»: la página de sus últimos pedidos del formulario (ahí está
     * el bloque) o, si no hay, la de más visitas de «Landings». Solo de «Direcciones de tu tienda» y sin UTM (queda `?view=`).
     */
    private function landingUrl(Product $p): ?string
    {
        $origins = StorefrontCatalog::settings()['allowed_origins'];
        foreach (StorefrontOrder::where('product_id', $p->id)->orderByDesc('id')->limit(20)->get(['page_url', 'landing_url']) as $o) {
            foreach ([$o->page_url, $o->landing_url] as $url) {
                if ($url && ($target = LandingText::target((string) $url, $origins)) !== null) {
                    return $target['fetch'];
                }
            }
        }
        // es una ayuda: si «Landings» no se puede leer, el dueño pega la dirección
        $url = rescue(fn () => app(LandingText::class)->defaultUrl($p), null, false);

        return $url ? LandingText::target((string) $url, $origins)['fetch'] ?? null : null;
    }

    /**
     * La venta extra del producto para «Ofertas de X»: la guardada, con su precio con el descuento (por unidad), el costo de
     * su última compra y lo que se gana por unidad (negativo: se pierde y no sale), y por qué no sale hoy (problem); dónde sale
     * hoy con la oferta más chica (un mismo almacén con las dos, y donde se vende); y en 30 días, cuántos pedidos la sumaron.
     */
    private function extraBlock(Product $p): array
    {
        $since = now()->subDays(30);
        $orders = fn () => StorefrontOrder::where('product_id', $p->id)->whereNotNull('order_id')->where('created_at', '>=', $since);
        $stats = ['with' => $orders()->whereNotNull('extra_product_id')->count(), 'total' => $orders()->count()];
        $row = StorefrontExtra::where('product_id', $p->id)->first();
        $x = $row ? Product::find($row->extra_product_id) : null;
        if (!$row || !$x) {
            return ['extra' => null, 'extra_today' => null, 'extra_stats' => $stats];
        }
        $cost = PurchaseCost::for([(int) $x->id])->at((int) $x->id);
        $unit = StorefrontRules::offerUsd((float) $x->price, 1, $row->discount_pct);
        $problem = StorefrontCatalog::extraProblem($p, $x, $row->discount_pct);
        // dónde sale hoy: con la oferta más chica, en un mismo almacén con la venta extra y donde se vende
        $s = StorefrontCatalog::settings();
        $cities = StorefrontCatalog::codCities($p->id);
        // Nunca «Agotado»: la encomienda la lleva si alguna de las ciudades que las mandan tiene las dos cosas
        $origins = StorefrontCatalog::courierOrigins($s);
        $withX = app(StorefrontStock::class)->byCityWith($p->id, (int) $x->id, $row->units, [...array_column($cities, 'id'), ...$origins], true);
        $min = (int) (ProductOffer::where('product_id', $p->id)->where('is_active', true)->min('units') ?? 1);
        $notSold = StorefrontCatalog::notSoldIn((int) $x->id);
        $line = fn (int $id, string $name) => ['name' => $name, 'ok' => $problem === null && !in_array($id, $notSold, true) && StorefrontRules::canDeliver($withX[$id] ?? null, $min)];
        $senders = $this->originLines($origins, $line);

        return ['extra' => ['product_id' => (int) $x->id, 'name' => StorefrontCatalog::nameOf($x), 'image' => $x->image ?: null, 'price' => (float) $x->price,
                'units' => $row->units, 'discount_pct' => $row->discount_pct, 'title' => $row->title, 'is_active' => $row->is_active, 'unit_usd' => $unit,
                'cost_usd' => $cost !== null ? round($cost, 2) : null, 'margin_usd' => $cost !== null ? round($unit - $cost, 2) : null, 'problem' => $problem],
            'extra_today' => ['cities' => array_map(fn ($c) => $line((int) $c['id'], $c['name']), $cities),
                'courier' => collect($senders)->firstWhere('ok', true) ?? $senders[0] ?? null],
            'extra_stats' => $stats];
    }

    /**
     * `.172`: cada ciudad con delivery y la de las encomiendas, con lo que puede entregar hoy (el almacén que más tiene; con
     * tallas, la talla que más tiene) y si sale en el formulario (alcanza para la oferta más chica).
     *
     * Nunca «Agotado» (dueño, 22/12/2026): couriers son todas las ciudades que mandan encomiendas, la de siempre primero (courier
     * sigue siendo la de siempre, para un panel abierto desde antes). Con never_sold_out, el panel dice con esto dónde va a
     * domicilio, dónde por encomienda y dónde entra a «Sin Stock», con la misma cuenta de StorefrontRules::deliveryMode.
     */
    private function stockToday(Product $p): array
    {
        $s = StorefrontCatalog::settings();
        $cities = StorefrontCatalog::codCities($p->id);
        $origins = StorefrontCatalog::courierOrigins($s);
        $stock = app(StorefrontStock::class)->byCity($p->id, [...array_column($cities, 'id'), ...$origins], true);
        $min = (int) (ProductOffer::where('product_id', $p->id)->where('is_active', true)->min('units') ?? 1);
        $line = fn (int $id, string $name) => ['name' => $name, 'ok' => StorefrontRules::canDeliver($stock[$id] ?? null, $min),
            'units' => ($x = $stock[$id] ?? null) === null ? 0 : ($x['sizes'] === [] ? $x['all'] : max(0, ...array_values($x['sizes'])))];
        $couriers = $this->originLines($origins, $line);
        $testing = StorefrontCatalog::sellsWithoutStock($p->id, $s);

        return ['cities' => array_map(fn ($c) => $line($c['id'], $c['name']), $cities),
            'courier' => $couriers[0] ?? null,
            'couriers' => $couriers,
            // con tallas, los números son los de la talla que más hay: otra talla puede ir de otra forma
            'sizes' => collect($stock)->contains(fn ($x) => ($x['sizes'] ?? []) !== []),
            // un producto «En testeo» sigue como antes (se pide igual en todas sus ciudades)
            'never_sold_out' => $s['never_sold_out'] && !$testing,
            // .242 (negocio-1): está «En testeo» con el ajuste prendido: donde no hay stock se pide igual (al recibir)
            'testing' => $testing];
    }

    /** Las ciudades que mandan encomiendas, en su orden (la de siempre primero), con su nombre: cada una con $line. */
    private function originLines(array $origins, callable $line): array
    {
        $names = $origins === [] ? [] : City::whereIn('id', $origins)->pluck('name', 'id');

        return array_map(fn (int $id) => $line($id, (string) ($names[$id] ?? '')), $origins);
    }

    /** Los últimos 30 pedidos del formulario. */
    private function orders(array $ids): array
    {
        $s = StorefrontCatalog::settings();

        return StorefrontOrder::with(['order:id,name,status_id,created_at,courier_company,courier_shipment,shop_id,prepaid_at', 'order.shop:id,name', 'order.status:id,description', 'product:id,title,showable_name', 'draft:id,status'])
            ->whereIn('product_id', $ids ?: [0])->whereNotNull('order_id')->latest('id')->limit(30)->get()
            ->map(fn ($f) => $this->storeOf($f, $s) + ['id' => $f->id, 'order_id' => $f->order_id, 'name' => $f->order?->name, 'at' => $f->created_at?->toDateTimeString(),
                'product' => $f->product?->showable_name ?: $f->product?->title, 'units' => $f->units, 'total_bs' => $f->total_bs, 'total_usd' => $f->total_usd,
                'express' => $f->express_fee !== null, 'city' => \App\Models\City::whereKey($f->city_id)->value('name'), 'status' => $f->order?->status?->description,
                'capi' => $f->capi_status, 'whatsapp' => $f->whatsapp_opened_at !== null,
                // La venta extra: «+ venta extra» en los que la sumaron
                'extra' => $f->extra_product_id !== null,
                // El formulario sin terminar: «↩ Recuperado» en los que volvieron por un mensaje
                'recovered' => $f->draft?->status === \App\Models\StorefrontDraft::RECUPERADO,
                // .168
                'payment' => $f->payment, 'purchase_mode' => $f->purchase_mode, 'placed' => $f->placed_capi_status, 'purchase_sent_at' => $f->purchase_sent_at?->toDateTimeString(),
                // .223 (tienda-3): por qué no llegó el "pedido hecho", y si es de los últimos 10 minutos (todavía se está
                // mandando por la cola); lo dice el servidor, no la hora del navegador (el dueño puede estar en Portugal)
                'placed_error' => $f->placed_capi_error, 'recent' => (bool) $f->created_at?->gt(now()->subMinutes(10)),
                // Pagó por adelantado y pasó a efectivo (23/12/2026): se cobra al entregar
                'to_cash' => $f->payment === StorefrontOrder::PREPAID && $f->order && !$f->order->prepaid_at && !$f->order->courier_shipment,
                'courier' => $f->order?->courier_company, 'confirm' => $f->confirm_status, 'after_hours' => (bool) $f->after_hours,
                // .223: las dos tasas y, si se alejaron más de 5 %, si falta revisar el pago (pending) o ya se revisó (done). "Ya se
                // revisó" solo cuando el pago quedó bien o aprobado: si volvieron a guardar el pago con la tasa de hoy, el aviso de la
                // tasa se va pero manda el monto ("Monto insuficiente"), y eso también falta revisarlo
                'rate' => $f->rate, 'system_rate' => $f->system_rate, 'rate_gap_pct' => StorefrontRules::rateGap($f->rate, $f->system_rate),
                // .234 (dueño, 14/12/2026: «Que no se entregue sin mi aprobación»): en cualquier modo de la revisión (también
                // apagada), «pending» hasta que el Admin apruebe el pago («Aprobar el pago», aquí o en el pedido)
                // Pasado a efectivo (ya no está «Ya pagó»): no hay pago que aprobar
                'rate_review' => $f->payment === StorefrontOrder::PREPAID && $f->order?->prepaid_at && StorefrontRules::rateOff($f->rate, $f->system_rate)
                    ? (PrepaidState::needsRateApproval((int) $f->order_id) === null ? 'done' : 'pending') : null])->all();
    }

    /** El formulario por tienda: la tienda del pedido y si esa tienda manda a Meta (con píxel y clave) o está en prueba. */
    private function storeOf(StorefrontOrder $front, array $settings): array
    {
        $s = StorefrontCatalog::settingsForOrder($front, $settings);

        return ['shop' => $front->order?->shop?->name, 'capi_on' => $s['pixel_id'] !== '' && $s['capi_token'] !== null, 'capi_test' => $s['capi_test_code'] !== ''];
    }
}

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
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontDrafts;
use App\Services\Storefront\PurchaseModes;
use App\Services\Storefront\StorefrontKpis;
use App\Services\Storefront\StorefrontStock;
use App\Services\Storefront\StorefrontRules;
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
            'settings' => array_diff_key($s, ['capi_token' => 1]) + ['capi_set' => $s['capi_token'] !== null],
            'shops' => Shop::orderBy('name')->get(['id', 'name', 'shopify_domain']),
            'products' => $products->map(fn ($p) => ['id' => $p->id, 'name' => $p->showable_name ?: $p->title, 'shopify_id' => (string) $p->product_id,
                'price' => (float) $p->price, 'image' => $p->image, 'sizes' => isset($sized[(int) $p->id]),
                'cost' => ($c = $costs->at((int) $p->id)) !== null ? round($c, 2) : null])->values(),
            'selected' => $products->whereIn('id', $ids)->map(fn ($p) => $this->selected($p))->values(),
            'orders' => $this->orders($ids),
            'kpis' => $kpis->current($ids),
            'base_url' => rtrim($request->getSchemeAndHttpHost(), '/'),
            'texts' => StorefrontRules::TEXTS,
            'colors' => StorefrontRules::COLORS,
            'formats' => StorefrontRules::CONTENT_FORMATS,
            'rate' => (float) \App\Models\Setting::get('rate_binance_usd', 0),
            // .223: «La tasa de hoy»: la última tasa que mandó tu landing al lado de la Binance del sistema
            'rate_check' => StorefrontRules::rateCheck(Cache::get(StorefrontCatalog::PAGE_RATE_KEY), (float) \App\Models\Setting::get('rate_binance_usd', 0)),
            // .168
            'cod_cities' => City::whereIn('id', collect($ids)->flatMap(fn ($id) => array_column(StorefrontCatalog::codCities((int) $id), 'id'))->unique()->values())
                ->orderBy('name')->get(['id', 'name']),
            'couriers' => StorefrontRules::COURIERS,
            'offices' => CourierOffice::groupBy('company')->selectRaw('company, COUNT(*) n, SUM(is_active) active')->get()
                ->map(fn ($r) => ['company' => $r->company, 'total' => (int) $r->n, 'active' => (int) $r->active])->values(),
            'messages' => ['whatsapp_message_prepaid' => StorefrontRules::WHATSAPP_PREPAID, 'whatsapp_message_advisor' => StorefrontRules::WHATSAPP_ADVISOR,
                'whatsapp_message_courier' => StorefrontRules::WHATSAPP_COURIER],
            // .181: lo que le escribe el sistema al cliente de los casos nuevos sale con estas plantillas de Meta
            'templates' => array_values(StorefrontRules::TEMPLATES),
            'experiment' => $kpis->experiment($ids),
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
        ]);
        abort_if($data['enabled'] && empty($data['shop_id']), 422, 'Elige tu tienda antes de prender el formulario.');
        abort_if($data['enabled'] && $data['product_ids'] === [], 422, 'Elige el producto donde va el formulario.');
        foreach ($data['allowed_origins'] as $o) {
            abort_if(StorefrontRules::origin($o) === null, 422, "«{$o}» no es una dirección de tu tienda (empieza con https://).");
        }
        // .168: las encomiendas salen de una ciudad donde se paga al recibir (con su agencia y su stock)
        if (!empty($data['courier_enabled'])) {
            abort_if(empty($data['courier_origin_city_id']), 422, 'Elige de qué ciudad salen las encomiendas.');
            $cod = collect($data['product_ids'])->flatMap(fn ($id) => array_column(StorefrontCatalog::codCities((int) $id), 'id'))->all();
            abort_if(!in_array((int) $data['courier_origin_city_id'], $cod, true), 422, 'Las encomiendas salen de una ciudad con agencia (donde se paga al recibir).');
        }
        $noShopify = Product::whereIn('id', $data['product_ids'])->whereNull('product_id')->exists();
        abort_if($noShopify, 422, 'Ese producto no está unido a Shopify todavía: pásale su link a tu asistente.');
        $before = StorefrontCatalog::settings();
        $saved = StorefrontCatalog::saveSettings($data + ['releasit_selector' => '', 'pixel_id' => '', 'capi_test_code' => '']);
        Cache::forget('storefront:kpis:' . implode(',', $saved['product_ids']));
        // .242: el interruptor del testeo sin stock y el tope por conexión quedan en la auditoría, como los demás
        // interruptores que se encienden al publicar; desde las ofertas por ciudad, también el suyo
        foreach (['testing_no_stock' => 'storefront_testing_no_stock', 'ip_hour_max' => 'storefront_ip_hour_max',
            'offers_by_city' => 'storefront_offers_by_city', 'abandoned_on' => 'storefront_abandoned', 'show_sold_out' => 'storefront_show_sold_out'] as $key => $action) {
            if ($before[$key] !== $saved[$key]) {
                \App\Models\InventoryAuditLog::record($action, 'setting', null, [$key => $before[$key]], [$key => $saved[$key]], 'Cambiado en «Formulario de la tienda» › «Ajustes».');
            }
        }

        return response()->json(['message' => $saved['enabled'] ? 'Guardado. El formulario está prendido.' : 'Guardado. El formulario está apagado.',
            'settings' => array_diff_key($saved, ['capi_token' => 1]) + ['capi_set' => $saved['capi_token'] !== null]]);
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
        ]);
        $texts = array_filter(array_intersect_key($data['texts'], StorefrontRules::TEXTS), fn ($v) => is_string($v) && trim($v) !== '' );
        $texts = array_filter($texts, fn ($v, $k) => $v !== StorefrontRules::TEXTS[$k], ARRAY_FILTER_USE_BOTH);
        $colors = array_filter(array_intersect_key($data['colors'], StorefrontRules::COLORS), fn ($v, $k) => $v && strtoupper($v) !== StorefrontRules::COLORS[$k], ARRAY_FILTER_USE_BOTH);
        StorefrontDesign::updateOrCreate(['product_id' => $product->id], ['texts' => $texts ?: null, 'colors' => $colors ?: null,
            'font' => $data['font'] ?? null, 'radius' => $data['radius'] ?? null, 'custom_css' => $data['custom_css'] ?? null]);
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
        Cache::forget('storefront:kpis:' . implode(',', StorefrontCatalog::settings()['product_ids']));
        $name = $product->showable_name ?: $product->title;

        return response()->json(['message' => $on
            ? "Prendido: desde hoy el Purchase de {$name} sale según cómo paga el cliente."
            : "Apagado: el Purchase de {$name} vuelve a salir al pedir, como siempre.", 'product' => $this->selected($product->fresh())]);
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
        $s = StorefrontCatalog::settings();
        $why = match (true) {
            $s['capi_test_code'] === '' => 'Primero pon el «Código de prueba de eventos» de Meta y guarda.',
            StorefrontCatalog::capiToken() === null || $s['pixel_id'] === '' => 'Falta el número del píxel o la clave de la API de conversiones.',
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
                'custom_css' => $design?->custom_css],
            'cities' => StorefrontCatalog::codCities($p->id),
            // .171: desde cuándo manda el Purchase según cómo paga el cliente (null = apagado)
            'purchase_by_payment' => PurchaseModes::productSince($p->id),
            // .172: qué sale hoy en el formulario, con el stock de cada ciudad
            'stock' => $this->stockToday($p)] + $this->extraBlock($p);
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
        $origin = StorefrontCatalog::courierOn($s) ? (int) $s['courier_origin_city_id'] : null;
        $withX = app(StorefrontStock::class)->byCityWith($p->id, (int) $x->id, $row->units, [...array_column($cities, 'id'), ...($origin !== null ? [$origin] : [])], true);
        $min = (int) (ProductOffer::where('product_id', $p->id)->where('is_active', true)->min('units') ?? 1);
        $notSold = StorefrontCatalog::notSoldIn((int) $x->id);
        $line = fn (int $id, string $name) => ['name' => $name, 'ok' => $problem === null && !in_array($id, $notSold, true) && StorefrontRules::canDeliver($withX[$id] ?? null, $min)];

        return ['extra' => ['product_id' => (int) $x->id, 'name' => StorefrontCatalog::nameOf($x), 'image' => $x->image ?: null, 'price' => (float) $x->price,
                'units' => $row->units, 'discount_pct' => $row->discount_pct, 'title' => $row->title, 'is_active' => $row->is_active, 'unit_usd' => $unit,
                'cost_usd' => $cost !== null ? round($cost, 2) : null, 'margin_usd' => $cost !== null ? round($unit - $cost, 2) : null, 'problem' => $problem],
            'extra_today' => ['cities' => array_map(fn ($c) => $line((int) $c['id'], $c['name']), $cities),
                'courier' => $origin !== null ? $line($origin, (string) City::whereKey($origin)->value('name')) : null],
            'extra_stats' => $stats];
    }

    /**
     * `.172`: cada ciudad con delivery y la de las encomiendas, con lo que puede entregar hoy (el almacén que más tiene; con
     * tallas, la talla que más tiene) y si sale en el formulario (alcanza para la oferta más chica).
     */
    private function stockToday(Product $p): array
    {
        $s = StorefrontCatalog::settings();
        $cities = StorefrontCatalog::codCities($p->id);
        $origin = StorefrontCatalog::courierOn($s) ? (int) $s['courier_origin_city_id'] : null;
        $stock = app(StorefrontStock::class)->byCity($p->id, [...array_column($cities, 'id'), ...($origin !== null ? [$origin] : [])], true);
        $min = (int) (ProductOffer::where('product_id', $p->id)->where('is_active', true)->min('units') ?? 1);
        $line = fn (int $id, string $name) => ['name' => $name, 'ok' => StorefrontRules::canDeliver($stock[$id] ?? null, $min),
            'units' => ($x = $stock[$id] ?? null) === null ? 0 : ($x['sizes'] === [] ? $x['all'] : max(0, ...array_values($x['sizes'])))];

        return ['cities' => array_map(fn ($c) => $line($c['id'], $c['name']), $cities),
            'courier' => $origin !== null ? $line($origin, (string) City::whereKey($origin)->value('name')) : null,
            // .242 (negocio-1): está «En testeo» con el ajuste prendido: donde no hay stock se pide igual (al recibir)
            'testing' => StorefrontCatalog::sellsWithoutStock($p->id, $s)];
    }

    /** Los últimos 30 pedidos del formulario. */
    private function orders(array $ids): array
    {
        return StorefrontOrder::with(['order:id,name,status_id,created_at,courier_company', 'order.status:id,description', 'product:id,title,showable_name', 'draft:id,status'])
            ->whereIn('product_id', $ids ?: [0])->whereNotNull('order_id')->latest('id')->limit(30)->get()
            ->map(fn ($f) => ['id' => $f->id, 'order_id' => $f->order_id, 'name' => $f->order?->name, 'at' => $f->created_at?->toDateTimeString(),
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
                'courier' => $f->order?->courier_company, 'confirm' => $f->confirm_status, 'after_hours' => (bool) $f->after_hours,
                // .223: las dos tasas y, si se alejaron más de 5 %, si falta revisar el pago (pending) o ya se revisó (done). "Ya se
                // revisó" solo cuando el pago quedó bien o aprobado: si volvieron a guardar el pago con la tasa de hoy, el aviso de la
                // tasa se va pero manda el monto ("Monto insuficiente"), y eso también falta revisarlo
                'rate' => $f->rate, 'system_rate' => $f->system_rate, 'rate_gap_pct' => StorefrontRules::rateGap($f->rate, $f->system_rate),
                // .234 (dueño, 14/12/2026: «Que no se entregue sin mi aprobación»): en cualquier modo de la revisión (también
                // apagada), «pending» hasta que el Admin apruebe el pago («Aprobar el pago», aquí o en el pedido)
                'rate_review' => $f->payment === StorefrontOrder::PREPAID && StorefrontRules::rateOff($f->rate, $f->system_rate)
                    ? (PrepaidState::needsRateApproval((int) $f->order_id) === null ? 'done' : 'pending') : null])->all();
    }
}

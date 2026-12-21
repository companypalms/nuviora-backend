<?php

namespace App\Http\Controllers;

use App\Models\CourierOffice;
use App\Models\StorefrontOrder;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontDrafts;
use App\Services\Storefront\StorefrontLimit;
use App\Services\Storefront\StorefrontOrders;
use App\Services\Storefront\StorefrontRules;
use App\Services\Storefront\StorefrontSoldOut;
use App\Services\StoreChat\StoreChatWidget;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * `.164`: lo público de nuestro formulario en la landing de la tienda (sin sesión ni cookies; `routes/tienda.php`). El
 * cargador, la configuración de un producto, el pedido y el embudo. Solo responde a la tienda: el navegador solo deja leer
 * las respuestas desde los dominios que el dueño puso en Ajustes. Si algo de aquí falla, la landing muestra Releasit.
 *
 * `.168`: la cuenta de pago móvil para pagar por adelantado, las oficinas de MRW y Zoom, y el pedido con su forma de pago,
 * la foto del comprobante y la encomienda.
 *
 * La venta extra (dueño, 15/12/2026): el pedido trae si el cliente la sumó (extra) y cuál vio (extra_id, y sus unidades y su
 * precio: extra_units y extra_usd); si ya no se puede, responde con su nombre (extra_stock) para que la página se la quite. A
 * Meta, todas las unidades. El embudo cuenta la casilla.
 *
 * El formulario sin terminar (5A, dueño 15/12/2026): el borrador de quien escribe su WhatsApp y no envía (draft, con la misma
 * firma y el mismo campo escondido que el pedido), el enlace para volver (back: a su página con el código después de #) y sus
 * datos para llenar el formulario (prefill: solo en los 30 minutos después del botón). El pedido trae su código (recover).
 *
 * Lo agotado se ve y se cuenta (dueño, 14/12/2026): el embudo recibe lo agotado que tocó el cliente (soldout) y el pedido que
 * no entra porque se agotó al confirmar también se cuenta (StorefrontSoldOut).
 *
 * El chat en las landings (paso 2, dueño 15/12/2026): la configuración trae el bloque chat (si sale el botón «¿Dudas?» y a
 * quién: StoreChatWidget); el embudo cuenta chat_on y chat_off (de qué lado de la comparación cayó la visita) y chat_open; y el
 * pedido trae chat_g (el lado) y chat_v (el visitante del chat). La ventanita y sus preguntas: StorefrontChatController.
 *
 * El formulario en 2 pasos (2A, dueño 21/12/2026): el pedido con pago por adelantado trae el teléfono desde donde pagó
 * (payer_phone: si viene mal, se dice; si no viene, entra igual), y la revisión antes de mostrarle la cuenta (check: los topes,
 * el formulario apagado y el stock, sin crear nada).
 */
class StorefrontController extends Controller
{
    /**
     * Los pasos del embudo que se cuentan (sin datos personales). .242 (tienda-5): send_failed (un envío con pago móvil
     * que no salió: el cliente se queda en el formulario) y contact (vio el número para mandar su comprobante). Los frenados por
     * muchos pedidos desde una conexión (ip_limit) los cuenta solo el servidor (busy).
     */
    private const EVENTS = ['view', 'start', 'submit', 'error', 'fallback', 'whatsapp', 'send_failed', 'contact', 'recover_open',
        // el chat en las landings: de qué lado cayó la visita y si abrió la ventanita (las preguntas y los «Espera un momento»
        // los cuenta el servidor: chat_ask y chat_espera)
        'chat_on', 'chat_off', 'chat_open',
        // El formulario en 2 pasos (2C): el paso 2, «Realiza tu pago». Cada uno una vez por página (sueltos: las cuentas salen de
        // restas y dan una idea). Diseñados junto con el G4 del M1a (PLAN-PAGO-ANTICIPADO-LISTO, todavía sin programar), que cuenta
        // lo mismo en el formulario de un paso, para que el «antes» y el «después» se puedan comparar (la equivalencia, también en
        // StorefrontTest › «2C: …el G4»):
        //  - paso2:continuar       tocó «CONTINUAR AL PAGO» (antes de que el servidor revise) = el G4 pago:ahora (y pago:asesora no
        //                          existe aquí: con la asesora no hay paso 2);
        //  - paso2:llego:<lugar>   llegó al paso 2 (la revisión lo dejó pasar), cargue o no la cuenta. También en la página que
        //                          volvió recargada. El borrador queda «llegó al pago» en este mismo momento;
        //  - paso2:sin_cuenta      en el paso 2, la cuenta no cargó = el G4 pago:sin_cuenta. Así el G4 pago:vio_datos:<lugar> =
        //                          paso2:llego:<lugar> − paso2:sin_cuenta (de ese lugar);
        //  - paso2:recargo         volvió al paso 2 con la página recargada (está dentro de paso2:llego; no existe en un paso). Sin
        //                          memoria del navegador (modo privado) no se sabe que recargó: esa recarga cuenta dos veces llego;
        //  - paso2:cambiar_datos   tocó «Cambiar mis datos» o «atrás» (no los regresos que hace el formulario por un error);
        //  - paso2:salio           la página quedó escondida en el paso 2: fue al banco u otra app, pero también recargó o cerró
        //                          la página (el navegador la esconde antes de descargarla);
        //  - paso2:volvio          después de salir, volvió a la misma página sin recargar;
        //  - paso2:foto            subió una foto que sirve = el G4 pago:foto_ok de quien paga por adelantado;
        //  - paso2:confirmo:<lugar> tocó «Confirmar pedido» en el paso 2 y pasó la revisión de la página = el G4 envio:ahora:<lugar>;
        //  - paso2:confirmo_sin_pago = el G4 envio:al_recibir_tras_ahora: llegó al paso 2, volvió y mandó el pedido sin pagar ahora
        //                          (al recibir o con la asesora; en el G4 solo a domicilio, aquí también la encomienda con la asesora).
        // «Se fue en el paso 2» = paso2:llego − paso2:recargo − paso2:confirmo − paso2:confirmo_sin_pago (StorefrontKpis); las
        // personas, en «Formularios sin terminar» (los borradores que llegaron al pago). <lugar> es domicilio o encomienda, como en el
        // G4. Son contadores de la página: /tienda/eventos no pide firma, así que se pueden inflar desde afuera (como todos los de aquí)
        'paso2:continuar', 'paso2:llego:domicilio', 'paso2:llego:encomienda', 'paso2:sin_cuenta', 'paso2:recargo', 'paso2:cambiar_datos', 'paso2:salio',
        'paso2:volvio', 'paso2:foto', 'paso2:confirmo:domicilio', 'paso2:confirmo:encomienda', 'paso2:confirmo_sin_pago'];

    /** 2B: también el teléfono desde donde pagó (payer_phone, en «Realiza tu pago»). Uno que no esté aquí se tira sin aviso. */
    private const FIELDS = ['offer', 'size', 'name', 'phone', 'city', 'address', 'reference', 'express', 'pay', 'receipt', 'company', 'state', 'office', 'id_number', 'where', 'extra',
        'payer_phone'];

    /** `.168`: la foto del comprobante (ya comprimida en el navegador). */
    private const RECEIPT_MAX_BYTES = 3 * 1024 * 1024;

    private const RECEIPT_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private StorefrontCatalog $catalog, private StoreChatWidget $chat)
    {
    }

    /** El cargador que pega el dueño en su landing: el mismo para todos los productos (lo que cambia viene en la config). */
    public function loader(Request $request): Response
    {
        $js = file_get_contents(resource_path('storefront/cargador.js'));
        $base = rtrim($request->getSchemeAndHttpHost(), '/');

        return response("window.__NUVIORA_BASE__=" . json_encode($base) . ";\n" . $js, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff', 'Access-Control-Allow-Origin' => '*',
        ]);
    }

    public function config(Request $request, string $shopifyId): Response
    {
        $product = $this->catalog->product($shopifyId);
        // La vista previa de "Formulario de la tienda" (desde el panel) se ve aunque el formulario esté apagado
        $preview = $product !== null && $request->query('prueba') === '1' && self::panel((string) $request->headers->get('Origin'));
        if (!$preview && !$this->catalog->enabledFor($product)) {
            return $this->json($request, ['enabled' => false], 200);
        }

        // .223: la vista previa manda la tasa del sistema: no se anota como la de la landing
        $config = ['enabled' => true] + $this->catalog->config($product, $request->query('tasa'), $preview ? null : $request->query('precio'), !$preview);
        // El chat en las landings: el botón «¿Dudas?» (si el chat no está en este producto, no va nada: la página hace como antes).
        // Si algo de esto falla, el formulario sale igual, sin chat
        $chat = rescue(fn () => $this->chat->block($product, $preview), null, true);

        return $this->json($request, $config + ($chat !== null ? ['chat' => $chat] : []));
    }

    public function order(Request $request, StorefrontOrders $orders): Response
    {
        $in = self::body($request);
        $product = $this->catalog->product((string) ($in['p'] ?? ''));
        if (!$this->catalog->enabledFor($product)) {
            return $this->json($request, ['ok' => false, 'message' => StorefrontOrders::LIMIT_DAY], 404);
        }
        if (($robot = $this->unsigned($request, $in)) !== null) {
            return $robot;
        }
        $s = StorefrontCatalog::settings();
        $cities = array_column(StorefrontCatalog::codCities((int) $product->id), 'id');
        // .168: la encomienda (otra ciudad del país) se paga por adelantado; la asesora puede no dar la dirección. .169: en la
        // encomienda, el pago es ahora con pago móvil o con una asesora (llena sus datos y paga por WhatsApp)
        $c = is_array($in['courier'] ?? null) && StorefrontCatalog::courierOn($s) ? $in['courier'] : null;
        $payment = (string) ($in['payment'] ?? ($c ? StorefrontOrder::PREPAID : StorefrontOrder::COD));
        $advisor = $s['advisor_enabled'] ? [StorefrontOrder::ADVISOR] : [];
        $allowed = $c ? [StorefrontOrder::PREPAID, ...$advisor]
            : [StorefrontOrder::COD, ...($s['prepaid_enabled'] ? [StorefrontOrder::PREPAID] : []), ...$advisor];
        $fields = [];
        if (!in_array($payment, $allowed, true)) {
            $fields[] = 'pay';
        }
        $v = Validator::make($in, [
            'name' => 'required|string|min:3|max:80',
            'phone' => ['required', 'string', 'max:30', fn ($a, $value, $fail) => StorefrontRules::phone($value) === null ? $fail('phone') : null],
            'city' => $c ? 'nullable' : ['required', 'integer', fn ($a, $value, $fail) => in_array((int) $value, $cities, true) ? null : $fail('city')],
            'address' => $c ? 'nullable' : ($payment === StorefrontOrder::ADVISOR ? 'nullable|string|max:250' : 'required|string|min:5|max:250'),
            'reference' => 'nullable|string|max:250',
            'offer' => 'nullable|integer',
            'variant' => 'nullable|integer',
            'express' => 'nullable|boolean',
            'extra' => 'nullable|boolean',
            'extra_id' => 'nullable|integer',
        ]);
        $fields = [...$fields, ...array_keys($v->errors()->toArray())];
        $courier = $c ? $this->courier($c, $in, $s, $fields) : null;
        $receipt = null;
        if ($payment === StorefrontOrder::PREPAID && ($receipt = self::receipt($in['receipt'] ?? null)) === null) {
            $fields[] = 'receipt';
        }
        // El formulario en 2 pasos (2A): el teléfono desde donde hizo el pago móvil. Si viene y está mal, se dice; si no viene
        // (un cargador viejo en caché), entra igual. Solo con pago por adelantado: en otro caso no se usa
        $payerPhone = null;
        if ($payment === StorefrontOrder::PREPAID && trim((string) (is_scalar($in['payer_phone'] ?? null) ? $in['payer_phone'] : '')) !== ''
            && ($payerPhone = StorefrontRules::phone((string) $in['payer_phone'])) === null) {
            $fields[] = 'payer_phone';
        }
        if ($fields) {
            return $this->json($request, ['ok' => false, 'fields' => array_values(array_unique($fields))], 422);
        }
        $hasVariants = \App\Models\ProductVariant::where('product_id', $product->id)->where('is_active', true)->exists();
        if ($hasVariants && empty($in['variant'])) {
            return $this->json($request, ['ok' => false, 'fields' => ['size']], 422);
        }
        try {
            $r = $orders->place($product, [
                'offer' => !empty($in['offer']) ? (int) $in['offer'] : null, 'variant' => !empty($in['variant']) ? (int) $in['variant'] : null,
                'name' => trim((string) $in['name']), 'phone' => (string) $in['phone'], 'city' => $c ? null : (int) $in['city'],
                'address' => trim((string) ($in['address'] ?? '')) ?: null,
                'reference' => trim((string) ($in['reference'] ?? '')) ?: null, 'express' => (bool) ($in['express'] ?? false), 'rate' => $in['rate'] ?? null,
                'visitor' => $in['visitor'] ?? null, 'landing' => $in['landing'] ?? null, 'referrer' => $in['referrer'] ?? null, 'page' => $in['page'] ?? null,
                'fbp' => $in['fbp'] ?? null, 'fbc' => $in['fbc'] ?? null,
                'payment' => $payment, 'account' => StorefrontCatalog::accountId($in['account'] ?? null), 'receipt' => $receipt, 'courier' => $courier,
                'payer_phone' => $payerPhone,
                // 2B (revisión): volvió del banco y el total ya no era el que vio antes de pagar (lo que vio, en Bs; el pedido lo anota)
                'seen_total' => $payment === StorefrontOrder::PREPAID && is_numeric($in['seen_total'] ?? null) ? (float) $in['seen_total'] : null,
                'extra' => (bool) ($in['extra'] ?? false), 'extra_id' => !empty($in['extra_id']) ? (int) $in['extra_id'] : null,
                // lo que vio de la venta extra (una página de antes no lo manda: no se compara)
                'extra_units' => is_numeric($in['extra_units'] ?? null) ? (int) $in['extra_units'] : null,
                'extra_usd' => is_numeric($in['extra_usd'] ?? null) ? (float) $in['extra_usd'] : null,
                // el formulario sin terminar: el código con el que volvió (el servidor revisa que sea de este producto y teléfono)
                'recover' => is_string($in['recover'] ?? null) ? $in['recover'] : null,
                // el chat en las landings: de qué lado venía la visita y su visitante (StorefrontOrders revisa los dos)
                'chat_group' => is_string($in['chat_g'] ?? null) ? $in['chat_g'] : null,
                'chat_visitor' => is_string($in['chat_v'] ?? null) ? $in['chat_v'] : null,
            ], ['ip' => $request->ip(), 'ua' => $request->userAgent()]);
        } catch (StorefrontLimit $e) {
            return $this->json($request, ['ok' => false, 'message' => $e->getMessage(), 'limit' => true], 429);
        } catch (\App\Services\Storefront\StorefrontNoStock $e) {
            // La venta extra: lo que ya no hay es la que sumó (no había pagado): la página se la quita y vuelve a tocar el botón
            if ($e->extra !== null) {
                return $this->json($request, ['ok' => false, 'fields' => ['extra'], 'extra_stock' => true, 'extra' => $e->extra, 'city' => $e->city], 422);
            }
            // .172: se agotó mientras llenaba el formulario (no había pagado): que elija otra opción. Lo agotado: se cuenta para el plan
            // de compras (su talla y la ciudad de donde salía: la suya, o la de origen de las encomiendas)
            rescue(fn () => app(StorefrontSoldOut::class)->rejected($product, !empty($in['variant']) ? (int) $in['variant'] : null,
                $c ? (int) $s['courier_origin_city_id'] : (int) ($in['city'] ?? 0)), null, true);

            return $this->json($request, ['ok' => false, 'fields' => ['where'], 'stock' => true, 'city' => $e->city,
                'courier' => !empty($in['courier'])], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return $this->json($request, ['ok' => false, 'fields' => ['offer']], 422);
        }
        $front = $r['storefront'];
        // .242 (tienda-4): en un reenvío con cambios, el WhatsApp y la respuesta van con la forma de pago que eligió esta
        // vez (el pedido no cambia: lo confirma la vendedora)
        $payment = (string) ($r['payment'] ?? $front->payment);
        $wa = StorefrontOrders::whatsapp($r['order'], $s, $payment);
        // La venta extra: todas las unidades (el valor ya es el total con ella)
        $value = ['value' => round((float) $front->total_usd, 2), 'currency' => 'USD', 'num_items' => (int) $front->units + (int) $front->extra_units];
        $purchase = StorefrontRules::purchaseNow((string) $front->purchase_mode, (string) $front->payment);
        $hours = $front->after_hours ? StorefrontCatalog::hours($s['shop_id']) : null;

        return $this->json($request, [
            'ok' => true, 'duplicate' => $r['duplicate'], 'changed' => (bool) ($r['changed'] ?? false), 'order' => $r['order']->name, 'id' => $front->id,
            'whatsapp' => $wa['link'],
            // .168: el Purchase solo si sale al pedir (un cargador viejo en caché solo mira este); el "pedido hecho" siempre
            'event' => $purchase ? ['id' => $front->event_id] + $value : null,
            'events' => array_values(array_filter([
                ['name' => 'AddPaymentInfo', 'id' => StorefrontRules::placedEventId((int) $front->id)] + $value,
                $purchase ? ['name' => 'Purchase', 'id' => $front->event_id] + $value : null,
            ])),
            'payment' => $payment, 'after_hours' => (bool) $front->after_hours, 'hours' => $hours['text'] ?? null, 'when' => $hours['when'] ?? null,
        ]);
    }

    /**
     * El formulario en 2 pasos (2A, pregunta 9 del dueño: «se revisa todo antes de mostrarle la cuenta»): al tocar «CONTINUAR AL
     * PAGO», ¿su pedido entraría? Mira, sin crear ni guardar nada, lo mismo que el pedido: el formulario prendido en ese producto,
     * la firma del formulario (la misma), los topes (3 pedidos por teléfono en 24 horas y el del día) y si todavía hay en su
     * ciudad (o en la de las encomiendas). Responde como el pedido (404/422/429 con lo mismo adentro) para que la página lo
     * trate igual; si entraría, {ok: true}. Con su propio tope por conexión (tienda-revisar). No cuenta nada en el embudo.
     */
    public function check(Request $request, StorefrontOrders $orders): Response
    {
        $in = self::body($request);
        $product = $this->catalog->product((string) ($in['p'] ?? ''));
        if (!$this->catalog->enabledFor($product)) {
            return $this->json($request, ['ok' => false, 'message' => StorefrontOrders::LIMIT_DAY], 404);
        }
        if (($robot = $this->unsigned($request, $in)) !== null) {
            return $robot;
        }
        $s = StorefrontCatalog::settings();
        $courier = is_array($in['courier'] ?? null) && StorefrontCatalog::courierOn($s);
        $payment = (string) ($in['payment'] ?? ($courier ? StorefrontOrder::PREPAID : StorefrontOrder::COD));
        $cities = array_column(StorefrontCatalog::codCities((int) $product->id), 'id');
        // Las mismas formas de pago que acepta el pedido (order): si no la aceptaría, se dice antes de que pague
        $advisor = $s['advisor_enabled'] ? [StorefrontOrder::ADVISOR] : [];
        $allowed = $courier ? [StorefrontOrder::PREPAID, ...$advisor]
            : [StorefrontOrder::COD, ...($s['prepaid_enabled'] ? [StorefrontOrder::PREPAID] : []), ...$advisor];
        $v = Validator::make($in, [
            'phone' => ['required', 'string', 'max:30', fn ($a, $value, $fail) => StorefrontRules::phone($value) === null ? $fail('phone') : null],
            'city' => $courier ? 'nullable' : ['required', 'integer', fn ($a, $value, $fail) => in_array((int) $value, $cities, true) ? null : $fail('city')],
            'offer' => 'nullable|integer',
            'variant' => 'nullable|integer',
        ]);
        $fields = [...(in_array($payment, $allowed, true) ? [] : ['pay']), ...array_keys($v->errors()->toArray())];
        if ($fields) {
            return $this->json($request, ['ok' => false, 'fields' => $fields], 422);
        }
        // Como el pedido: un producto con tallas necesita la talla. Los datos de la encomienda (empresa, oficina, quién retira)
        // no se revisan aquí: los revisa el pedido al confirmar (y el paso 1 de la página, en el 2B)
        if (\App\Models\ProductVariant::where('product_id', $product->id)->where('is_active', true)->exists() && empty($in['variant'])) {
            return $this->json($request, ['ok' => false, 'fields' => ['size']], 422);
        }
        try {
            $orders->check($product, ['phone' => (string) $in['phone'], 'city' => $courier ? null : (int) $in['city'],
                'offer' => !empty($in['offer']) ? (int) $in['offer'] : null, 'variant' => !empty($in['variant']) ? (int) $in['variant'] : null,
                'courier' => $courier ?: null, 'payment' => $payment]);
        } catch (StorefrontLimit $e) {
            return $this->json($request, ['ok' => false, 'message' => $e->getMessage(), 'limit' => true], 429);
        } catch (\App\Services\Storefront\StorefrontNoStock $e) {
            return $this->json($request, ['ok' => false, 'fields' => ['where'], 'stock' => true, 'city' => $e->city, 'courier' => $courier], 422);
        }

        return $this->json($request, ['ok' => true]);
    }

    /**
     * Un robot (llena el campo escondido, o manda el formulario antes de que una persona pueda llenarlo, o sin la firma) o una
     * página abierta de hace más de un día: la respuesta que corresponde; si no, null. La usan el pedido y su revisión (check).
     */
    private function unsigned(Request $request, array $in): ?Response
    {
        $ts = (int) ($in['ts'] ?? 0);
        $age = now()->timestamp - $ts;
        if (!empty($in['hp']) || !hash_equals(StorefrontRules::sign($ts, (string) config('app.key')), (string) ($in['sig'] ?? ''))
            || $age < StorefrontRules::MIN_SECONDS) {
            return $this->json($request, ['ok' => false, 'message' => StorefrontOrders::LIMIT_DAY], 422);
        }
        // .242 (tienda-5): con la firma buena y de hace más de un día no es un robot: la página quedó abierta. El cargador
        // pide una firma nueva y vuelve a enviar (uno viejo en caché lo sigue tratando como una falla, sin romperse)
        if ($age > StorefrontRules::SIGN_MAX_SECONDS) {
            return $this->json($request, ['ok' => false, 'expired' => true], 422);
        }

        return null;
    }

    /**
     * El formulario sin terminar (5A): lo que el cliente va escribiendo, cada tanto y al salir de la página (sendBeacon). Con
     * el interruptor prendido, el formulario en ese producto, la firma buena (de hace 3 segundos a un día) y el campo escondido
     * vacío, StorefrontDrafts guarda su nombre, su WhatsApp, su oferta, su talla y su lugar (nunca la dirección) y, si llegó al
     * paso 2 (2C), «llegó al pago» (solo la forma de pago; nunca la foto ni el teléfono del pago). Siempre 204:
     * la página no espera nada y un robot no aprende nada.
     */
    public function draft(Request $request, StorefrontDrafts $drafts): Response
    {
        $in = self::body($request);
        $product = $this->catalog->product((string) ($in['p'] ?? ''));
        $s = StorefrontCatalog::settings();
        $ts = (int) ($in['ts'] ?? 0);
        $age = now()->timestamp - $ts;
        $human = empty($in['hp']) && hash_equals(StorefrontRules::sign($ts, (string) config('app.key')), (string) ($in['sig'] ?? ''))
            && $age >= StorefrontRules::MIN_SECONDS && $age <= StorefrontRules::SIGN_MAX_SECONDS;
        if ($human && $s['abandoned_on'] && $this->catalog->enabledFor($product, $s)) {
            rescue(fn () => $drafts->save($product, $in), null, true);
        }

        return response('', 204, self::cors($request));
    }

    /**
     * El formulario sin terminar (5A): los datos de su borrador para llenar el formulario cuando vuelve con su código (?p=, el
     * producto de la página). Solo en los 30 minutos después de tocar «Terminar mi pedido» (StorefrontDrafts::prefill); si ya
     * pidió, su pedido. Si no, 404. Solo la tienda puede leer la respuesta (eso frena a otras páginas, no a quien tiene el
     * código: a ese lo frenan el código, la media hora y que no trae la dirección).
     */
    public function prefill(Request $request, StorefrontDrafts $drafts, string $codigo): Response
    {
        $product = $this->catalog->product((string) $request->query('p', ''));
        $s = StorefrontCatalog::settings();
        $data = $s['abandoned_on'] && $this->catalog->enabledFor($product, $s) ? $drafts->prefill($product, $codigo) : null;

        return $data === null ? $this->json($request, ['ok' => false], 404) : $this->json($request, $data);
    }

    /**
     * El formulario sin terminar (5A): «Terminar mi pedido» (https://api.nuviora.cloud/tienda/volver/{código}). Cuenta el toque y
     * lleva a su página, con las marcas de su anuncio y el código después de #. Nunca a una página que no sea de «Direcciones
     * de tu tienda».
     */
    public function back(StorefrontDrafts $drafts, string $codigo): Response
    {
        $url = $drafts->back($codigo, self::origins());
        abort_if($url === null, 404);

        return redirect()->away($url, 302, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    /** `.168`: la cuenta de pago móvil a la que paga el cliente que elige pagar por adelantado. */
    public function account(Request $request): Response
    {
        $product = $this->catalog->product((string) $request->query('p', ''));
        $s = StorefrontCatalog::settings();
        if (!$this->catalog->enabledFor($product, $s) || (!$s['prepaid_enabled'] && !StorefrontCatalog::courierOn($s))) {
            return $this->json($request, ['ok' => false], 404);
        }
        $account = StorefrontCatalog::account();

        return $this->json($request, $account ? ['ok' => true, 'account' => $account] : ['ok' => false], $account ? 200 : 503);
    }

    /** `.168`: las oficinas de una empresa de encomiendas, por estado. */
    public function offices(Request $request): Response
    {
        $s = StorefrontCatalog::settings();
        $company = (string) $request->query('empresa', '');
        if (!StorefrontCatalog::courierOn($s) || !in_array($company, $s['courier_companies'], true)) {
            return $this->json($request, ['ok' => false], 404);
        }

        return $this->json($request, ['ok' => true, 'company' => $company, 'offices' => StorefrontCatalog::offices($company)]);
    }

    /**
     * `.168`: los datos de la encomienda, limpios; lo que falta o no vale va a $fields.
     *
     * @return ?array{company: string, office_id: ?int, office_text: ?string, state: string, recipient_name: string, recipient_id: string, recipient_phone: string}
     */
    private function courier(array $c, array $in, array $s, array &$fields): ?array
    {
        $company = (string) ($c['company'] ?? '');
        if (!in_array($company, $s['courier_companies'], true)) {
            $fields[] = 'company';
        }
        $officeId = !empty($c['office_id']) ? (int) $c['office_id'] : null;
        $officeText = trim((string) ($c['office_text'] ?? ''));
        $office = $officeId ? CourierOffice::where('company', $company)->where('is_active', true)->find($officeId) : null;
        if (!$office && mb_strlen($officeText) < 4) {
            $fields[] = 'office';
        }
        $state = trim((string) ($office?->state ?? $c['state'] ?? ''));
        if ($state === '') {
            $fields[] = 'state';
        }
        $id = StorefrontRules::idNumber($c['id_number'] ?? null);
        if ($id === null) {
            $fields[] = 'id_number';
        }

        return ['company' => $company, 'office_id' => $office?->id, 'office_text' => $office ? null : mb_substr($officeText, 0, 200), 'state' => mb_substr($state, 0, 60),
            'recipient_name' => mb_substr(trim((string) ($c['recipient_name'] ?? '')) ?: trim((string) ($in['name'] ?? '')), 0, 150), 'recipient_id' => (string) $id,
            'recipient_phone' => StorefrontRules::phone($c['recipient_phone'] ?? null) ?? (string) StorefrontRules::phone($in['phone'] ?? null)];
    }

    /**
     * `.168`: la foto del comprobante que manda el formulario ("data:image/jpeg;base64,…"): solo una imagen de verdad, de
     * hasta 3 MB. @return ?array{bytes: string, ext: string}
     */
    public static function receipt(mixed $raw): ?array
    {
        if (!is_string($raw) || !preg_match('#^data:image/[a-z+]+;base64,(.+)$#s', $raw, $m)) {
            return null;
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::RECEIPT_MAX_BYTES) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return isset(self::RECEIPT_TYPES[$type]) ? ['bytes' => $bytes, 'ext' => self::RECEIPT_TYPES[$type]] : null;
    }

    /**
     * El embudo del formulario: cuántas veces se vio, se empezó, se tocó cada campo, se mandó, falló o pasó a WhatsApp. Lo agotado:
     * también lo agotado que tocó el cliente (soldout), aparte del embudo (no es «empezaron»).
     */
    public function events(Request $request): Response
    {
        $in = self::body($request);
        $product = $this->catalog->product((string) ($in['p'] ?? ''));
        if ($product === null) {
            return response('', 204);
        }
        $allowed = [...self::EVENTS, ...array_map(fn ($f) => "field:{$f}", self::FIELDS)];
        $kinds = array_values(array_unique(array_intersect(array_map('strval', (array) ($in['kinds'] ?? [])), $allowed)));
        $today = now()->toDateString();
        foreach (array_slice($kinds, 0, 12) as $kind) {
            DB::table('storefront_events')->upsert([['product_id' => $product->id, 'date' => $today, 'kind' => $kind, 'count' => 1]],
                ['product_id', 'date', 'kind'], ['count' => DB::raw('count + 1')]);
        }
        if (in_array('whatsapp', $kinds, true) && !empty($in['order'])) {
            StorefrontOrder::whereKey((int) $in['order'])->where('product_id', $product->id)->whereNull('whatsapp_opened_at')->update(['whatsapp_opened_at' => now()]);
        }
        // Lo agotado: lo que tocó el cliente (talla y ciudad). StorefrontSoldOut revisa que de verdad esté agotado y pone el tope
        if (is_array($in['soldout'] ?? null)) {
            rescue(fn () => app(StorefrontSoldOut::class)->record($product, $in['soldout'], (string) $request->ip()), null, true);
        }

        return $this->json($request, ['ok' => true]);
    }

    /**
     * .242 (tienda-5): la respuesta de los topes por conexión (5 pedidos por minuto y «Pedidos por hora desde una misma
     * conexión (tope)»), que la tienda ahora puede leer: sale de aquí con su permiso para la tienda, y el manejador de
     * bootstrap/app.php no lo quita. Quien ya pagó con pago móvil lee «Estamos recibiendo muchos pedidos desde tu conexión…» y
     * el número de contacto; quien paga al recibir pasa a Releasit. Sin 'message' a propósito: un cargador viejo en caché cae
     * a Releasit como antes. Cada frenado se cuenta (ip_limit) para la nota de «Técnico».
     *
     * @param array<string, mixed> $headers los del tope (Retry-After…)
     */
    public static function busy(Request $request, array $headers): Response
    {
        $p = (string) (self::body($request)['p'] ?? '');
        $productId = ctype_digit($p) ? \App\Models\Product::where('product_id', $p)->value('id') : null;
        if ($productId) {
            rescue(fn () => DB::table('storefront_events')->upsert([['product_id' => $productId, 'date' => now()->toDateString(), 'kind' => 'ip_limit', 'count' => 1]],
                ['product_id', 'date', 'kind'], ['count' => DB::raw('count + 1')]), null, true);
        }

        return response()->json(['ok' => false, 'busy' => true], 429, self::cors($request, $headers));
    }

    /**
     * El formulario en 2 pasos (2A): el tope por conexión de la revisión antes de pagar (tienda-revisar), que la tienda puede leer.
     * No se cuenta como ip_limit (esa nota es de los pedidos). La página sigue al pago igual: el pedido se revisa otra vez al confirmar.
     *
     * @param array<string, mixed> $headers los del tope (Retry-After…)
     */
    public static function checkBusy(Request $request, array $headers): Response
    {
        return response()->json(['ok' => false, 'busy' => true], 429, self::cors($request, $headers));
    }

    /** El formulario manda texto (así el navegador no pregunta antes por CORS): es un JSON. */
    public static function body(Request $request): array
    {
        $data = json_decode((string) $request->getContent(), true);

        return is_array($data) ? $data : $request->all();
    }

    /** Solo la tienda (los dominios de Ajustes) puede leer la respuesta. */
    private function json(Request $request, array $data, int $status = 200): Response
    {
        return response()->json($data, $status, self::cors($request));
    }

    private static function cors(Request $request, array $headers = []): array
    {
        $headers += ['Cache-Control' => 'no-store', 'Vary' => 'Origin'];
        $origin = (string) $request->headers->get('Origin');
        if ($origin !== '' && self::allowed($origin)) {
            $headers['Access-Control-Allow-Origin'] = $origin;
        }

        return $headers;
    }

    private static function allowed(string $origin): bool
    {
        $clean = StorefrontRules::origin($origin);
        if ($clean === null) {
            return false;
        }

        return in_array($clean, self::origins(), true) || self::panel($origin);
    }

    /** Las direcciones de la tienda («Direcciones de tu tienda»; en esta PC, también la landing de prueba). @return list<string> */
    public static function origins(): array
    {
        $list = StorefrontCatalog::settings()['allowed_origins'];

        return app()->environment('local') ? [...$list, 'http://127.0.0.1:8090', 'http://localhost:8090'] : $list;
    }

    /** El panel de Nuviora (la vista previa del formulario en "Formulario de la tienda"). */
    public static function panel(string $origin): bool
    {
        return $origin !== '' && in_array(rtrim($origin, '/'), array_map(fn ($o) => rtrim((string) $o, '/'), (array) config('cors.allowed_origins', [])), true);
    }
}

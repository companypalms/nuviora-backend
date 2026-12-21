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
        'chat_on', 'chat_off', 'chat_open'];

    /**
     * M1a (plan del pago anticipado, Paso M › M1, G2 a G5): lo que la página empieza a contar para medir, cada uno una vez por
     * página (sin datos personales; sueltos: las cuentas salen de restas y dan una idea). Además, error:<campo> (FIELDS y
     * office_text): en qué campo se equivocó el cliente antes de enviar (solo la revisión de la página; lo que rechaza el servidor
     * es falla:dato:<campo>). Los falla:* (G1) los cuenta solo el servidor (failure): no están aquí, para que nadie los infle.
     *  - G2, al enviar: envio:intento (el primer toque de «Confirmar pedido», con o sin errores), envio:reintento (un reintento
     *    automático), envio:firma_nueva, envio:sin_respuesta (sin red), envio:tiempo (se cortó por tiempo), envio:error_servidor
     *    (contestó con un error 5xx: el servidor caído o roto); por qué salió
     *    Releasit: releasit:carga, releasit:dibujo, releasit:envio; las visitas que no vieron el formulario: carga:agotado (sin
     *    stock en ninguna parte: ni formulario ni Releasit) y carga:sin_lugar (sin ciudades ni encomienda: queda Releasit).
     *  - G3: contacto:clic (tocó «Enviar mis datos por WhatsApp»).
     *  - G4, el camino del pago (solo los toques de verdad: a domicilio «al recibir» viene marcado y en la encomienda el pago
     *    móvil se marca solo): lugar:domicilio, lugar:encomienda (el lugar que la página recupera con «Terminar mi pedido» no
     *    cuenta); pago:ahora (tocó «Pagar ahora» a domicilio), pago:ahora_heredado (pasó de la encomienda a domicilio y le quedó
     *    marcado el pago móvil: pago:ahora + pago:ahora_heredado = todos los que tuvieron el pago móvil a domicilio), pago:asesora,
     *    pago:cambio_a_recibir (volvió a «al recibir» después de tener «Pagar ahora»); pago:vio_datos:<lugar> (vio el monto y la
     *    cuenta), pago:sin_cuenta (la cuenta no cargó y seguía sin cargar al tocar «Confirmar pedido» o al irse de la página),
     *    pago:foto_ok, pago:foto_mala; al enviar (pasó la revisión de la página): envio:al_recibir (todos los que pagan al
     *    recibir), envio:al_recibir_tras_ahora (de esos, los que habían tenido «Pagar ahora»), envio:ahora:<lugar>,
     *    envio:asesora. Son «páginas que tuvieron X», no pedidos: si un envío falla y cambia la forma de pago o el lugar, la misma
     *    página suma los dos envio:* (lo que intentó mandar, no lo que entró: lo que entró son los pedidos).
     *    El formulario en 2 pasos (rama 2C) NO es igual: pago:ahora es un toque en la opción, a domicilio y antes de llenar los
     *    datos; paso2:continuar es pasar la revisión del paso 1, en cualquier lugar con pago móvil (también la encomienda). Así
     *    pago:vio_datos ≠ paso2:llego − paso2:sin_cuenta y envio:al_recibir_tras_ahora ≠ paso2:confirmo_sin_pago. Al unir las
     *    ramas, los G4 (pago:*, envio:*) siguen prendidos también en 2 pasos y el antes y el después se comparan con ellos
     *    (pago:ahora con pago:ahora); los paso2:* quedan como extra (si se quiere comparar continuar, que sea paso2:continuar:<lugar>).
     *  Los G1 (falla:*) cuentan una vez por página (firma) y tipo, y los G2 una vez por página: no se suman entre sí como si
     *  fueran «motivos» (el B3 y el M1b no los suman). Un mismo hecho puede estar en los dos: una firma vieja que rechaza el
     *  servidor es falla:firma_vieja y además envio:firma_nueva.
     *  - G5, qué píxel usó la página (la primera vez que le mandó algo a Meta, no al abrir): pixel:propio (lo cargó el
     *    formulario), pixel:de_la_pagina (ya había uno), pixel:ninguno.
     */
    private const MEASURE = ['envio:intento', 'envio:reintento', 'envio:firma_nueva', 'envio:sin_respuesta', 'envio:tiempo', 'envio:error_servidor',
        'releasit:carga', 'releasit:dibujo', 'releasit:envio', 'carga:agotado', 'carga:sin_lugar', 'contacto:clic',
        'lugar:domicilio', 'lugar:encomienda', 'pago:ahora', 'pago:ahora_heredado', 'pago:asesora', 'pago:cambio_a_recibir', 'pago:vio_datos:domicilio',
        'pago:vio_datos:encomienda', 'pago:sin_cuenta', 'pago:foto_ok', 'pago:foto_mala', 'envio:al_recibir', 'envio:al_recibir_tras_ahora',
        'envio:ahora:domicilio', 'envio:ahora:encomienda', 'envio:asesora', 'pixel:propio', 'pixel:de_la_pagina', 'pixel:ninguno'];

    /** M1a (G1): cuánto se recuerda que ya se contó un motivo de esa página (o de esa conexión): un día, lo que vale la firma. */
    private const FAILURE_SECONDS = 86400;

    private const FIELDS = ['offer', 'size', 'name', 'phone', 'city', 'address', 'reference', 'express', 'pay', 'receipt', 'company', 'state', 'office', 'id_number', 'where', 'extra'];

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

    /**
     * M1a (G1): el pedido, y por qué el servidor no lo recibió, contado por producto y por día en storefront_events (failure).
     * Lo que hace el pedido está en receive(), sin cambios.
     */
    public function order(Request $request, StorefrontOrders $orders): Response
    {
        $response = $this->receive($request, $orders);
        if ($response->getStatusCode() !== 200) {
            rescue(fn () => $this->failure($request, $response), null, true);
        }

        return $response;
    }

    /**
     * M1a (G1): el motivo de un pedido que no entró, desde su respuesta (así el pedido no cambia): falla:apagado (el formulario
     * no está en ese producto), falla:robot, falla:firma_vieja, falla:dato:<campo> (uno por campo), falla:agotado,
     * falla:extra_agotada, falla:oferta (la oferta, la talla o la ciudad ya no existen), falla:tope_telefono y falla:tope_dia.
     * No se cuentan: el 409 «ya lo estamos guardando» (el envío que lo guarda ya cuenta), ni un error del servidor (la página lo
     * cuenta: envio:error_servidor), ni una visita del equipo (?nvf_equipo=1), ni un reintento automático de la página (intento
     * mayor que 0), ni una firma que sigue vieja después de renovarla (renovada). Los frenados por conexión ya son ip_limit (busy).
     * Contra los inflados (la ruta es pública): cada tipo una vez por firma y conexión (la página) en el día; falla:robot y
     * falla:apagado, que no traen una firma que sirva, una vez por conexión en el día (FAILURE_SECONDS). Riesgo conocido: con
     * firmas nuevas de /tienda/productos (públicas) y 3 segundos de espera, alguien todavía puede sumar falla:dato:* y otros,
     * frenado solo por el tope de la conexión; los contadores de /tienda/eventos tampoco llevan firma (como el embudo).
     */
    private function failure(Request $request, Response $response): void
    {
        $in = self::body($request);
        $product = $this->catalog->product((string) ($in['p'] ?? ''));
        $j = json_decode((string) $response->getContent(), true);
        if ($product === null || self::team($in) || !is_array($j) || (int) ($in['intento'] ?? 0) > 0) {
            return;
        }
        $status = $response->getStatusCode();
        $fields = is_array($j['fields'] ?? null) ? array_map('strval', $j['fields']) : [];
        $kinds = match (true) {
            $status === 404 => ['falla:apagado'],
            $status === 429 && !empty($j['limit']) => [($j['message'] ?? '') === StorefrontOrders::LIMIT_PHONE ? 'falla:tope_telefono' : 'falla:tope_dia'],
            $status !== 422 => [],
            !empty($j['expired']) => ['falla:firma_vieja'],
            !empty($j['extra_stock']) => ['falla:extra_agotada'],
            !empty($j['stock']) => ['falla:agotado'],
            // la oferta (o la talla, o la ciudad) se apagó mientras tenía la página abierta (ModelNotFoundException); la página
            // siempre manda la oferta como número, así que un «offer» solo no es un dato mal escrito
            $fields === ['offer'] => ['falla:oferta'],
            $fields !== [] => array_map(fn ($f) => 'falla:dato:' . mb_substr($f, 0, 28), $fields),
            default => ['falla:robot'],
        };
        if (!empty($in['renovada'])) {
            $kinds = array_diff($kinds, ['falla:firma_vieja']);
        }
        $ip = (string) $request->ip();
        $page = sha1($ip . '|' . (string) ($in['ts'] ?? '') . '|' . (string) ($in['sig'] ?? ''));
        $kinds = array_filter($kinds, fn ($k) => \Illuminate\Support\Facades\Cache::add('m1a:' . $product->id . ':' . now()->toDateString() . ':' . $k . ':'
            . (in_array($k, ['falla:robot', 'falla:apagado'], true) ? sha1($ip) : $page), 1, self::FAILURE_SECONDS));
        self::count((int) $product->id, $kinds);
    }

    /** M1a: suma 1 a cada tipo, por producto y por día (como el embudo). */
    private static function count(int $productId, array $kinds): void
    {
        $today = now()->toDateString();
        foreach (array_values(array_unique($kinds)) as $kind) {
            DB::table('storefront_events')->upsert([['product_id' => $productId, 'date' => $today, 'kind' => $kind, 'count' => 1]],
                ['product_id', 'date', 'kind'], ['count' => DB::raw('count + 1')]);
        }
    }

    /**
     * M1a (G9, una parte): la landing abierta con ?nvf_equipo=1 (el cargador lo recuerda ese día en ese navegador) manda
     * equipo: no se cuenta nada de esa visita (ni el embudo, ni lo agotado que toca, ni las fallas, ni los frenados por
     * conexión, ni las preguntas del chat: StorefrontChatController). El pedido, su paso a WhatsApp y Meta siguen igual; también
     * siguen igual, a propósito: el agotado al confirmar (StorefrontSoldOut::rejected: es del plan de compras, y no se toca el
     * pedido), el borrador del formulario sin terminar (/tienda/borrador: así el equipo puede probar «Terminar mi pedido»; su
     * borrador sí sale en los formularios sin terminar) y la conversación del chat guardada. Ojo: un enlace con ?nvf_equipo=1
     * reenviado a un cliente lo deja sin contar ese día en ese navegador (?nvf_equipo=0 lo apaga).
     */
    private static function team(array $in): bool
    {
        return !empty($in['equipo']);
    }

    private function receive(Request $request, StorefrontOrders $orders): Response
    {
        $in = self::body($request);
        $product = $this->catalog->product((string) ($in['p'] ?? ''));
        if (!$this->catalog->enabledFor($product)) {
            return $this->json($request, ['ok' => false, 'message' => StorefrontOrders::LIMIT_DAY], 404);
        }
        // Un robot: llena el campo escondido o lo manda antes de que una persona pueda llenarlo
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
        } catch (\App\Services\Storefront\StorefrontSaving) {
            // Píxel B (D2): otro envío de este pedido se está guardando (mala señal o n8n lento). 409 que la tienda puede leer:
            // la página espera y vuelve a enviar (el servidor lo trata como el mismo pedido); nunca lo lleva a Releasit. Sin
            // eventos y sin contar nada (ni el embudo ni el borrador): el envío que lo guarda ya cuenta
            return $this->json($request, ['ok' => false, 'saving' => true, 'message' => StorefrontOrders::SAVING], 409);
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
     * El formulario sin terminar (5A): lo que el cliente va escribiendo, cada tanto y al salir de la página (sendBeacon). Con
     * el interruptor prendido, el formulario en ese producto, la firma buena (de hace 3 segundos a un día) y el campo escondido
     * vacío, StorefrontDrafts guarda su nombre, su WhatsApp, su oferta, su talla y su lugar (nunca la dirección). Siempre 204:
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
        $allowed = [...self::EVENTS, ...array_map(fn ($f) => "field:{$f}", self::FIELDS),
            // M1a (G2 a G5): lo que la página cuenta para medir, y en qué campo se equivocó (también office_text, la agencia escrita a mano)
            ...self::MEASURE, ...array_map(fn ($f) => "error:{$f}", [...self::FIELDS, 'office_text'])];
        $kinds = array_values(array_unique(array_intersect(array_map('strval', (array) ($in['kinds'] ?? [])), $allowed)));
        // M1a: una visita del equipo (?nvf_equipo=1) no cuenta nada; lo demás (el paso a WhatsApp del pedido) sigue igual
        if (self::team($in)) {
            $kinds = [];
        }
        $today = now()->toDateString();
        foreach (array_slice($kinds, 0, 12) as $kind) {
            DB::table('storefront_events')->upsert([['product_id' => $product->id, 'date' => $today, 'kind' => $kind, 'count' => 1]],
                ['product_id', 'date', 'kind'], ['count' => DB::raw('count + 1')]);
        }
        if ((in_array('whatsapp', $kinds, true) || (self::team($in) && in_array('whatsapp', (array) ($in['kinds'] ?? []), true))) && !empty($in['order'])) {
            StorefrontOrder::whereKey((int) $in['order'])->where('product_id', $product->id)->whereNull('whatsapp_opened_at')->update(['whatsapp_opened_at' => now()]);
        }
        // Lo agotado: lo que tocó el cliente (talla y ciudad). StorefrontSoldOut revisa que de verdad esté agotado y pone el tope
        if (is_array($in['soldout'] ?? null) && !self::team($in)) {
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
        // M1a: una visita del equipo (?nvf_equipo=1) no se cuenta
        $productId = ctype_digit($p) && !self::team(self::body($request)) ? \App\Models\Product::where('product_id', $p)->value('id') : null;
        if ($productId) {
            rescue(fn () => DB::table('storefront_events')->upsert([['product_id' => $productId, 'date' => now()->toDateString(), 'kind' => 'ip_limit', 'count' => 1]],
                ['product_id', 'date', 'kind'], ['count' => DB::raw('count + 1')]), null, true);
        }

        return response()->json(['ok' => false, 'busy' => true], 429, self::cors($request, $headers));
    }

    /**
     * Píxel B (D2): el reenvío del mismo pedido (la misma conexión, el mismo teléfono y el mismo producto, en la media hora del
     * «repetido») no gasta el tope de pedidos de esa conexión: con mala señal la página reintenta sola y espera el 409 «ya lo
     * estamos guardando», y ese tope la mandaría a Releasit con el pedido ya hecho. El primer envío marca la clave; los que
     * siguen la devuelven y tienen su propio tope (AppServiceProvider, 'tienda-pedidos'). Null: un envío nuevo (o sin teléfono).
     */
    public static function resendKey(Request $request): ?string
    {
        $in = self::body($request);
        $phone = is_string($in['phone'] ?? null) ? StorefrontRules::phone($in['phone']) : null;
        $p = (string) ($in['p'] ?? '');
        if ($phone === null || $p === '') {
            return null;
        }
        $key = sha1($request->ip() . '|' . StorefrontRules::last10($phone) . '|' . $p);

        return \Illuminate\Support\Facades\Cache::add('tienda-envio:' . $key, true, now()->addMinutes(StorefrontRules::SAME_ORDER_MINUTES)) ? null : $key;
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

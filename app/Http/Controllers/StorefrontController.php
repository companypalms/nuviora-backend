<?php

namespace App\Http\Controllers;

use App\Models\CourierOffice;
use App\Models\StorefrontOrder;
use App\Services\Storefront\ReceiptGate;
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
 * Nunca «Agotado» (dueño, 22/12/2026): la encomienda de quien vive en una ciudad con delivery trae esa ciudad (from_city), y el
 * rechazo por stock trae lo que hay ahora (now), para que la página le muestre la opción que sigue.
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
        // restas y dan una idea). Son detalle EXTRA del paso 2: el G4 del M1a (MEASURE: pago:*, envio:*) sigue prendido también en
        // el formulario de 2 pasos, y el «antes» (un paso) y el «después» (2 pasos) se comparan con el G4 (pago:ahora con
        // pago:ahora; decidido el 21/12/2026 al unir las ramas, PLAN-FORMULARIO-DOS-PASOS, nota final). Lo que sí coincide en una
        // página de 2 pasos y lo que no, también en StorefrontTest › «2C: …el G4»:
        //  - paso2:continuar       pasó la revisión de la página en el paso 1 y tocó «CONTINUAR AL PAGO» (antes de que el servidor
        //                          revise), en cualquier lugar con pago móvil. NO es pago:ahora (un toque en «Pagar ahora», solo a
        //                          domicilio y antes de llenar los datos); si se quiere comparar por lugar, que sea paso2:continuar:<lugar>;
        //  - paso2:llego:<lugar>   llegó al paso 2 (la revisión lo dejó pasar), cargue o no la cuenta. También en la página que
        //                          volvió recargada. El borrador queda «llegó al pago» en este mismo momento. paso2:llego − paso2:sin_cuenta
        //                          se parece a pago:vio_datos:<lugar>, pero no es igual (pago:vio_datos cuenta cuando la cuenta carga);
        //  - paso2:sin_cuenta      en el paso 2, la cuenta no cargó y seguía sin cargar al confirmar o al irse = pago:sin_cuenta de
        //                          esa página (los dos salen juntos);
        //  - paso2:recargo         volvió al paso 2 con la página recargada (está dentro de paso2:llego; no existe en un paso). Sin
        //                          memoria del navegador (modo privado) no se sabe que recargó: esa recarga cuenta dos veces llego;
        //  - paso2:cambiar_datos   tocó «Cambiar mis datos» o «atrás» (no los regresos que hace el formulario por un error);
        //  - paso2:salio           la página quedó escondida en el paso 2: fue al banco u otra app, pero también recargó o cerró
        //                          la página (el navegador la esconde antes de descargarla);
        //  - paso2:volvio          después de salir, volvió a la misma página sin recargar;
        //  - paso2:foto            subió una foto que sirve en el paso 2 (= pago:foto_ok de esa página: en 2 pasos la foto solo se
        //                          sube ahí);
        //  - paso2:confirmo:<lugar> tocó «Confirmar pedido» en el paso 2 y pasó la revisión de la página (= envio:ahora:<lugar> de esa
        //                          página: salen en el mismo momento);
        //  - paso2:confirmo_sin_pago llegó al paso 2, volvió y mandó el pedido sin pagar ahora (al recibir o con la asesora). NO es
        //                          envio:al_recibir_tras_ahora (ese es de quien tuvo «Pagar ahora» a domicilio, llegara o no al paso 2).
        // «Se fue en el paso 2» = paso2:llego − paso2:recargo − paso2:confirmo − paso2:confirmo_sin_pago (StorefrontKpis); las
        // personas, en «Formularios sin terminar» (los borradores que llegaron al pago). <lugar> es domicilio o encomienda, como en el
        // G4. Son contadores de la página: /tienda/eventos no pide firma, así que se pueden inflar desde afuera (como todos los de aquí)
        'paso2:continuar', 'paso2:llego:domicilio', 'paso2:llego:encomienda', 'paso2:sin_cuenta', 'paso2:recargo', 'paso2:cambiar_datos', 'paso2:salio',
        'paso2:volvio', 'paso2:foto', 'paso2:confirmo:domicilio', 'paso2:confirmo:encomienda', 'paso2:confirmo_sin_pago'];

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
     *    Desde el 28/12/2026, releasit:carga además dice en qué se fue: carga_falla:tiempo (pasaron los 4 segundos), carga_falla:red (sin
     *    conexión, o una dirección sin permiso: el navegador no los distingue), carga_falla:servidor (contestó con un error),
     *    carga_falla:salio (el cliente se fue mientras cargaba; solo si la página alcanzó a avisarlo) y carga_falla:editor (el editor de
     *    Shopify). Y cuánto tardó cuando sí cargó: carga:menos_1s, carga:1_a_2s, carga:2_a_4s. Los frenados por el tope de cargas los
     *    cuenta solo el servidor (carga:tope, loadBusy): no están aquí.
     *  - G3: contacto:clic (tocó «Enviar mis datos por WhatsApp»).
     *  - G4, el camino del pago (solo los toques de verdad: a domicilio «al recibir» viene marcado y en la encomienda el pago
     *    móvil se marca solo): lugar:domicilio, lugar:encomienda (el lugar que la página recupera con «Terminar mi pedido» no
     *    cuenta); pago:ahora (tocó «Pagar ahora» a domicilio), pago:ahora_heredado (pasó de la encomienda a domicilio y le quedó
     *    marcado el pago móvil: pago:ahora + pago:ahora_heredado = todos los que tuvieron el pago móvil a domicilio), pago:asesora,
     *    pago:cambio_a_recibir (volvió a «al recibir» después de tener «Pagar ahora»); pago:vio_datos:<lugar> (vio el monto y la
     *    cuenta), pago:sin_cuenta (la cuenta no cargó y seguía sin cargar al tocar «Confirmar pedido» o al irse de la página),
     *    pago:foto_ok, pago:foto_mala, pago:foto_no (la foto no era un comprobante: ReceiptGate), pago:ayuda (después de eso, tocó
     *    «Hacer mi pedido con una asesora»); al enviar (pasó la revisión de la página): envio:al_recibir (todos los que pagan al
     *    recibir), envio:al_recibir_tras_ahora (de esos, los que habían tenido «Pagar ahora»), envio:ahora:<lugar>,
     *    envio:asesora. Son «páginas que tuvieron X», no pedidos: si un envío falla y cambia la forma de pago o el lugar, la misma
     *    página suma los dos envio:* (lo que intentó mandar, no lo que entró: lo que entró son los pedidos).
     *    En el formulario en 2 pasos (2B/2C) los G4 siguen prendidos igual, y el antes y el después se comparan con ellos
     *    (pago:ahora con pago:ahora); los paso2:* (EVENTS) son detalle extra del paso 2. Diferencias en 2 pasos: la cuenta carga
     *    recién en el paso 2 (pago:vio_datos = «llegó al paso 2 y vio la cuenta»), la foto solo se sube ahí, y envio:intento es el
     *    primer «Confirmar pedido» del paso 2 («CONTINUAR AL PAGO» no es un envío: es paso2:continuar); error:<campo> cuenta en
     *    los dos pasos (también payer_phone). Ojo con envio:intento (G2): en un paso cuenta el primer toque del botón aunque tenga
     *    errores; en 2 pasos, los toques de «CONTINUAR AL PAGO» con errores o que no pasan la revisión nunca lo son. No mide lo
     *    mismo: decidir con el dueño antes de que un reporte lo use para el antes y el después. Si la página se recarga al volver
     *    del banco, pago:vio_datos, pago:foto_ok, pago:foto_mala y pago:sin_cuenta no se cuentan otra vez (la página guarda lo ya
     *    contado con lo del paso 1, 2 horas), como lugar:* y pago:ahora. En 2 pasos, los rechazos de tienda/revisar también
     *    cuentan en el G1 (falla:*), una vez por página y tipo con los del pedido.
     *  Los G1 (falla:*) cuentan una vez por página (firma) y tipo, y los G2 una vez por página: no se suman entre sí como si
     *  fueran «motivos» (el B3 y el M1b no los suman). Un mismo hecho puede estar en los dos: una firma vieja que rechaza el
     *  servidor es falla:firma_vieja y además envio:firma_nueva.
     *  - G5, qué píxel usó la página (la primera vez que le mandó algo a Meta, no al abrir): pixel:propio (lo cargó el
     *    formulario), pixel:de_la_pagina (ya había uno), pixel:ninguno.
     */
    private const MEASURE = ['envio:intento', 'envio:reintento', 'envio:firma_nueva', 'envio:sin_respuesta', 'envio:tiempo', 'envio:error_servidor',
        'releasit:carga', 'releasit:dibujo', 'releasit:envio', 'carga:agotado', 'carga:sin_lugar',
        'carga_falla:tiempo', 'carga_falla:red', 'carga_falla:servidor', 'carga_falla:salio', 'carga_falla:editor', 'carga:menos_1s', 'carga:1_a_2s', 'carga:2_a_4s',
        'contacto:clic',
        'lugar:domicilio', 'lugar:encomienda', 'pago:ahora', 'pago:ahora_heredado', 'pago:asesora', 'pago:cambio_a_recibir', 'pago:vio_datos:domicilio',
        'pago:vio_datos:encomienda', 'pago:sin_cuenta', 'pago:foto_ok', 'pago:foto_mala', 'pago:foto_no', 'pago:ayuda', 'envio:al_recibir', 'envio:al_recibir_tras_ahora',
        'envio:ahora:domicilio', 'envio:ahora:encomienda', 'envio:asesora', 'pixel:propio', 'pixel:de_la_pagina', 'pixel:ninguno'];

    /** M1a (G1): cuánto se recuerda que ya se contó un motivo de esa página (o de esa conexión): un día, lo que vale la firma. */
    private const FAILURE_SECONDS = 86400;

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
     * M1a (G1): el motivo de un pedido que no entró (o, en 2 pasos, de una revisión de tienda/revisar que dijo que no entraría),
     * desde su respuesta (así el pedido no cambia): falla:apagado (el formulario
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
            $status === 429 && !empty($j['limit']) => [(string) $request->attributes->get('nvf_limit', $j['message'] ?? '') === StorefrontOrders::LIMIT_PHONE
                ? 'falla:tope_telefono' : 'falla:tope_dia'],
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
        if (($robot = $this->unsigned($request, $in)) !== null) {
            return $robot;
        }
        $s = StorefrontCatalog::settings();
        $cities = array_column(StorefrontCatalog::codCities((int) $product->id), 'id');
        // .168: la encomienda (otra ciudad del país) se paga por adelantado; la asesora puede no dar la dirección. .169: en la
        // encomienda, el pago es ahora con pago móvil o con una asesora (llena sus datos y paga por WhatsApp)
        // Nunca «Agotado»: si las encomiendas se apagaron con la página abierta, el pedido sigue siendo una encomienda: sin pagar no
        // entra, como sin stock, y con lo que hay ahora (la página le ofrece lo que sigue); ya pagado entra con su nota (place)
        $c = is_array($in['courier'] ?? null) && ($s['never_sold_out'] || StorefrontCatalog::courierOn($s)) ? $in['courier'] : null;
        $payment = (string) ($in['payment'] ?? ($c ? StorefrontOrder::PREPAID : StorefrontOrder::COD));
        $advisor = $s['advisor_enabled'] ? [StorefrontOrder::ADVISOR] : [];
        // La foto no era un comprobante y pidió ayuda: con una asesora, aunque esa opción esté apagada (dueño, 28/12/2026). Solo si a
        // esta página de verdad se le rechazó una foto
        // (help_ts y help_sig: la página estuvo abierta más de un día y renovó su firma). La compra de quien pide ayuda sale al entregar
        $help = $payment === StorefrontOrder::ADVISOR && !empty($in['help']);
        $advisor = $help && (ReceiptGate::refusedBefore($in) || ReceiptGate::refusedBefore(['ts' => $in['help_ts'] ?? '', 'sig' => $in['help_sig'] ?? ''] + $in)) ? [StorefrontOrder::ADVISOR] : $advisor;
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
        $fromCity = $c && is_numeric($in['from_city'] ?? null) && in_array((int) $in['from_city'], $cities, true) ? (int) $in['from_city'] : null;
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
        // Lo último antes de guardar: la foto claramente no es un comprobante. Casi siempre ya se miró al subirla (photo) y aquí solo se
        // recuerda; una página de antes, o quien se salta la página, se mira ahora. Si ese pedido ya entró con esa misma foto (se envía
        // otra vez porque no le llegó la respuesta), es el mismo pedido: nunca un «no»
        if ($receipt !== null && ReceiptGate::refuses($receipt, $request->ip()) && !$orders->alreadyIn($product, (string) $in['phone'], $receipt['bytes'])) {
            ReceiptGate::remember($in);

            return $this->json($request, ['ok' => false, 'fields' => ['receipt'], 'not_receipt' => true], 422);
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
                'payer_phone' => $payerPhone, 'help' => $help,
                // Nunca «Agotado»: la ciudad con delivery que eligió, si su pedido va por encomienda (otra cosa no se usa)
                'from_city' => $fromCity,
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
                return $this->json($request, ['ok' => false, 'fields' => ['extra'], 'extra_stock' => true, 'extra' => $e->extra, 'city' => $e->city]
                    + $this->now($product), 422);
            }
            // .172: se agotó mientras llenaba el formulario (no había pagado): que elija otra opción. Lo agotado: se cuenta para el plan
            // de compras (su talla y la ciudad de donde salía: la suya, o la de origen de las encomiendas). Nunca «Agotado»: la del
            // cliente también si iba por encomienda desde una ciudad con delivery
            $wanted = $c ? (($s['never_sold_out'] ? $fromCity : null) ?? (int) $s['courier_origin_city_id']) : (int) ($in['city'] ?? 0);
            if (!$c || StorefrontCatalog::courierOn($s)) { // con las encomiendas apagadas no es que falte stock
                rescue(fn () => app(StorefrontSoldOut::class)->rejected($product, !empty($in['variant']) ? (int) $in['variant'] : null, $wanted, (string) $request->ip()), null, true);
            }

            return $this->json($request, ['ok' => false, 'fields' => ['where'], 'stock' => true, 'city' => $e->city,
                'courier' => !empty($in['courier'])] + $this->now($product), 422);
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
        $hours = $front->after_hours ? StorefrontCatalog::hours(StorefrontCatalog::settingsForOrder($front, $s)['shop_id']) : null; // el de la tienda del pedido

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
     * trate igual; si entraría, {ok: true}. Con su propio tope por conexión (tienda-revisar). No cuenta nada en el embudo; el
     * rechazo sí cuenta en el G1 del M1a (failure, como el pedido): en 2 pasos, quien paga ahora recibe aquí los rechazos que en
     * un paso le daría el pedido. failure() cuenta cada tipo una vez por página: si la revisión y después el pedido rechazan por lo
     * mismo, suma uno solo.
     */
    public function check(Request $request, StorefrontOrders $orders): Response
    {
        $response = $this->review($request, $orders);
        if ($response->getStatusCode() !== 200) {
            rescue(fn () => $this->failure($request, $response), null, true);
        }

        return $response;
    }

    /** Lo que hace la revisión (check), sin cambios. */
    private function review(Request $request, StorefrontOrders $orders): Response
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
        $courier = is_array($in['courier'] ?? null) && ($s['never_sold_out'] || StorefrontCatalog::courierOn($s)); // como el pedido (receive)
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
            // M1a (G1): cuál tope fue de verdad (al cliente no se le dice: los dos responden lo mismo), solo para failure()
            $request->attributes->set('nvf_limit', $e->getPrevious()?->getMessage() ?? $e->getMessage());

            return $this->json($request, ['ok' => false, 'message' => $e->getMessage(), 'limit' => true], 429);
        } catch (\App\Services\Storefront\StorefrontNoStock $e) {
            return $this->json($request, ['ok' => false, 'fields' => ['where'], 'stock' => true, 'city' => $e->city, 'courier' => $courier] + $this->now($product), 422);
        }

        return $this->json($request, ['ok' => true]);
    }

    /**
     * Nunca «Agotado»: lo que hay en este momento, para sumarlo a un rechazo por stock (StorefrontCatalog::stockNow). Nada con el
     * interruptor apagado, en un producto «En testeo» o si falla: la página hace como antes.
     */
    private function now(\App\Models\Product $product): array
    {
        $now = rescue(fn () => $this->catalog->stockNow($product), null, true);

        return $now !== null ? ['now' => $now] : [];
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

    /**
     * La foto del comprobante, al subirla (dueño, 28/12/2026): ¿parece un comprobante? {ok, receipt: false} solo si claramente no lo
     * es; en todo lo demás (con la duda, si la IA tarda o falla, la firma vieja, muchas revisiones) la página sigue como siempre y el
     * pedido lo vuelve a mirar. No guarda la foto.
     */
    public function photo(Request $request): Response
    {
        $in = self::body($request);
        $product = $this->catalog->product((string) ($in['p'] ?? ''));
        if (!$this->catalog->enabledFor($product)) {
            return $this->json($request, ['ok' => false], 404);
        }
        if (($robot = $this->unsigned($request, $in)) !== null) {
            return $robot;
        }
        $receipt = self::receipt($in['receipt'] ?? null);
        if ($receipt === null || !ReceiptGate::refuses($receipt, $request->ip())) {
            return $this->json($request, ['ok' => true]);
        }
        ReceiptGate::remember($in);

        return $this->json($request, ['ok' => true, 'receipt' => false]);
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

    /**
     * Las cargas del formulario que frena el tope por conexión (120 por minuto): la página cae a Releasit como antes, pero su aviso
     * también lo frena el tope, así que se cuentan aquí (carga:tope). La vista previa del panel y las visitas del equipo no cuentan (el
     * cargador se pide antes de saber si es del equipo: ese sí).
     *
     * @param array<string, mixed> $headers los del tope (Retry-After…)
     */
    public static function loadBusy(Request $request, array $headers): Response
    {
        rescue(function () use ($request) {
            $id = (string) ($request->route('shopifyId') ?? $request->query('p'));
            $productId = ctype_digit($id) && $request->query('prueba') !== '1' && $request->query('equipo') !== '1' ? \App\Models\Product::where('product_id', $id)->value('id') : null;
            if ($productId) {
                self::count((int) $productId, ['carga:tope']);
            }
        }, null, true);

        return self::checkBusy($request, $headers);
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

<?php

namespace App\Services\Storefront;

/**
 * `.164` (dueño, 2026-11-19: "mejor olvida lo de medir el formulario de Releasit… vamos a utilizar solo nuestro nuevo
 * formulario"): las reglas de nuestro formulario de pedido en la landing, en PHP puro. Pago al recibir, como el de Releasit
 * del dueño: las mismas ofertas (unidades × precio × (1 − %)), los precios en bolívares con su tasa de Shopify (la cuenta y el
 * redondeo de su Liquid), el Delivery Express, el teléfono venezolano, los nombres de los pedidos (WEB-12), el Content ID de
 * su catálogo y el mensaje de WhatsApp después del pedido (los códigos de Releasit).
 *
 * `.168` (dueño, 2026-11-21): el pago anticipado (pago móvil con la foto del comprobante), las encomiendas a todo el país
 * (MRW y Zoom), "hablar con una asesora", el horario para el mensaje de fuera de horario, y cuándo sale el Purchase en las
 * campañas marcadas "al entregar". Nada de lo que ve o recibe el cliente nombra a una IA: "el cliente debe creer que lo
 * revisa una persona… así evitamos que nos busquen hacer fraudes y estafas".
 *
 * La venta extra (dueño, 15/12/2026, «apruebo todo»): el precio y el título de la casilla de la venta extra (extra), y cuánto
 * se perdería por unidad con su descuento contra lo que costó (extraLoss): nunca se ofrece por debajo del costo.
 *
 * El formulario sin terminar (5A, dueño 15/12/2026): su interruptor (abandoned_on, apagado de entrada), cuándo queda «sin
 * terminar» y cuánto duran sus datos, el código corto para volver (draftCode) y adónde lleva (backUrl).
 *
 * Lo agotado se ve y se cuenta (dueño, 14/12/2026: inventario-18 y negocio-7): su interruptor (show_sold_out, prendido de
 * entrada) y los textos de lo agotado que se puede tocar. Quién cuenta y cuándo: StorefrontSoldOut.
 *
 * Nunca «Agotado» (dueño, 22/12/2026: «no debería aparecer agotado el producto, pues nunca»): con «Nunca decir «Agotado»»
 * (never_sold_out, prendido de entrada), el formulario ofrece siempre lo que sí se puede: a domicilio si su ciudad alcanza;
 * encomienda pagada antes, si alcanza otra ciudad que manda encomiendas (courier_city_ids); y si no, a domicilio solo al recibir,
 * y el pedido entra a «Sin Stock». La regla es una sola (deliveryMode y bestOrigin) y la usan la configuración, el pedido y la
 * revisión; la página hace la misma cuenta con lo que recibe. Apagado, todo como antes (lo agotado de arriba).
 */
final class StorefrontRules
{
    public const SETTING = 'storefront_form';

    /** El formulario por tienda: las otras tiendas van en su propia fila, que una versión anterior no conoce y por eso no borra. */
    public const STORES_SETTING = 'storefront_stores';

    public const CONTENT_FORMATS = ['shopify' => 'shopify_{REGION}_{producto}_{variante}', 'product' => '{producto}', 'variant' => '{variante}'];

    /** El mensaje de WhatsApp del dueño en Releasit (19/11). */
    public const WHATSAPP_MESSAGE = '*Es importante enviar este mensaje* ¡Hola! Soy {first_name} y he realizado el pedido {order_id}. Deseo pagarlo al momento de recibirlo. Muchas gracias!';

    /** `.168`: las empresas de encomiendas (Tealca no, por ahora). */
    public const COURIERS = ['MRW', 'Zoom'];

    /** `.168`: el mensaje que manda el cliente según cómo pagó (los mismos códigos, más {courier}). */
    public const WHATSAPP_PREPAID = '*Es importante enviar este mensaje* ¡Hola! Soy {first_name} y he realizado el pedido {order_id}. Ya lo pagué por pago móvil y envié el comprobante. Muchas gracias!';

    public const WHATSAPP_ADVISOR = '*Es importante enviar este mensaje* ¡Hola! Soy {first_name} y quiero hablar con una asesora sobre mi pedido {order_id}. Muchas gracias!';

    public const WHATSAPP_COURIER = '*Es importante enviar este mensaje* ¡Hola! Soy {first_name} y he realizado el pedido {order_id} para retirar en {courier}. Ya lo pagué por pago móvil y envié el comprobante. Muchas gracias!';

    /**
     * `.168`: lo que le escribe el sistema al cliente de los casos nuevos, como si lo escribiera una persona. `.181` (dueño,
     * 26/11: "necesito que todos los mensajes para los casos nuevos que estamos agregando sean plantillas aprobadas por
     * meta"; "muchas personas no envían ese mensaje"): sale siempre con su plantilla de Meta (Utilidad, Español), nos haya
     * escrito o no. El texto es el mismo que el dueño crea en Meta: con él se guarda en el chat lo que le llegó.
     * - ack: pagó con la tienda cerrada (dueño, 21/11: "en nuestro horario laboral una asesora validará el pago y procederá a
     *   realizar el envío");
     * - confirm_home: su comprobante quedó bien y lo recibe en su casa (dueño, 26/11: "debe igualmente pedir la ubicación gps
     *   para que el repartidor llegue más fácil");
     *   (`.182`: primero le agradece la dirección del formulario: "qué bueno que nos mandó la ubicación… en el formulario, pero
     *   para que el repartidor llegue más rápido, que por favor nos envíe su ubicación por WhatsApp");
     * - location_reminder (`.182`): si 2 horas después todavía no la mandó, una vez;
     * - confirm_courier: igual, en una encomienda (la guía es una foto desde la `.173`);
     * - advisor: la encomienda que se paga con una asesora (no paga en el formulario): que nos responda para cobrarle.
     */
    public const TEMPLATES = [
        'ack' => ['name' => 'pago_recibido_fuera_de_horario', 'when' => 'Pagó con la tienda cerrada: 1 minuto después de pedir.',
            'text' => "¡Hola {{1}}! 🙌 Recibimos tu pedido {{2}} y tu comprobante de pago.\n\nNuestro horario de atención es {{3}}. Una asesora validará tu pago {{4}} y procederá con tu envío. Te escribiremos por aquí.\n\n¡Gracias por tu confianza! 💕",
            'examples' => ['María', 'WEB-12', 'de lunes a sábado, de 8:00 a. m. a 7:00 p. m', 'mañana a partir de las 8:00 a. m.']],
        'confirm_home' => ['name' => 'pago_confirmado_domicilio', 'when' => 'Su comprobante quedó bien y lo recibe en su casa: entre 5 y 15 minutos después, con la tienda abierta.',
            'text' => "¡Hola {{1}}! ✅ Ya confirmamos tu pago del pedido {{2}}. Estamos preparando tu envío y te avisaremos por aquí cuando salga.\n\n📍 Ya tenemos la dirección que nos dejaste. Para que el repartidor llegue más rápido, respóndenos con tu ubicación: toca el 📎 (o el +), elige «Ubicación» y «Enviar tu ubicación actual».\n\n¡Gracias por tu compra! 💕",
            'examples' => ['María', 'WEB-12']],
        'location_reminder' => ['name' => 'recordatorio_ubicacion', 'when' => 'Pagó por adelantado, lo recibe en su casa y 2 horas después de la confirmación todavía no mandó su ubicación: una vez, con la tienda abierta.',
            'text' => "¡Hola {{1}}! 📍 Para llevarte tu pedido {{2}} sin demoras, ¿nos ayudas con tu ubicación? Respóndenos por aquí: toca el 📎 (o el +), elige «Ubicación» y «Enviar tu ubicación actual».\n\n¡Gracias! 💕",
            'examples' => ['María', 'WEB-12']],
        'confirm_courier' => ['name' => 'pago_confirmado_encomienda', 'when' => 'Su comprobante quedó bien y es una encomienda: entre 5 y 15 minutos después, con la tienda abierta.',
            'text' => "¡Hola {{1}}! ✅ Ya confirmamos tu pago del pedido {{2}}. Estamos preparando tu envío por {{3}} y te mandaremos por aquí la foto de tu guía cuando salga.\n\n¡Gracias por tu compra! 💕",
            'examples' => ['María', 'WEB-12', 'MRW']],
        'advisor' => ['name' => 'pedido_encomienda_asesora', 'when' => 'Encomienda que paga con una asesora: 1 minuto después de pedir, con la tienda abierta (si está cerrada, al abrir).',
            'text' => "¡Hola {{1}}! 📦 Recibimos tu pedido {{2}} para enviarlo por {{3}}.\n\nRespóndenos este mensaje y una asesora te ayuda a hacer el pago móvil y a confirmar tu envío. ¡Gracias por tu confianza! 💕",
            'examples' => ['María', 'WEB-12', 'MRW']],
    ];

    /** `.182`: el recordatorio de la ubicación sale estas horas después de "ya confirmamos tu pago" (si todavía no la mandó). */
    public const LOCATION_REMINDER_HOURS = 2;

    /** El "ya confirmamos tu pago" sale entre estos minutos después de validar el comprobante (como si lo revisara una persona). */
    public const CONFIRM_MINUTES = [5, 15];

    /** Meta acepta un evento de la web hasta 7 días después: con un día de margen, después de eso sale con la hora de entrega. */
    public const LATE_EVENT_DAYS = 6;

    public const DEFAULTS = ['enabled' => false, 'shop_id' => null, 'product_ids' => [], 'express_usd' => 2.0, 'whatsapp_number' => '+584221792891',
        'whatsapp_message' => self::WHATSAPP_MESSAGE, 'allowed_origins' => [], 'releasit_selector' => '', 'pixel_id' => '', 'capi_token' => null,
        'capi_test_code' => '', 'content_id_format' => 'shopify', 'content_region' => 'VE', 'send_initiate' => true, 'send_pageview' => false,
        'daily_max' => 500, 'prepaid_enabled' => false, 'advisor_enabled' => false, 'courier_enabled' => false, 'courier_companies' => self::COURIERS,
        'courier_origin_city_id' => null, 'courier_dropoff' => ['MRW' => '', 'Zoom' => ''], 'whatsapp_message_prepaid' => self::WHATSAPP_PREPAID,
        'whatsapp_message_advisor' => self::WHATSAPP_ADVISOR, 'whatsapp_message_courier' => self::WHATSAPP_COURIER, 'courier_fee_usd' => null, 'courier_fee_by_company' => [],
        // «Precio de la carrera de encomiendas (USD)» (dueño, 22/12/2026): vacío = la tarifa normal de la agencia (Agencies\CourierRuns)
        'courier_trip_usd' => null,
        // Las encomiendas salen en dos viajes al día, uno a MRW y otro a Zoom (dueño, 30/12/2026; Agencies\CourierTrips): el interruptor,
        // la hora en que se cierra la lista, la de salida y los días (1 = lunes), en la hora de Venezuela
        'courier_trips_on' => true, 'courier_cutoff' => '10:00', 'courier_trip_time' => '11:00', 'courier_trip_days' => [1, 2, 3, 4, 5],
        // .242 (negocio-1): un producto «En testeo» sin stock se pide igual (al recibir), prendido de entrada; y el tope por
        // hora de una misma conexión (tienda-5), para subirlo sin versión nueva si «Técnico» muestra frenados
        'testing_no_stock' => true, 'ip_hour_max' => 20,
        // Ofertas por ciudad (dueño, 15/12/2026): manda la ciudad del cliente; prendido de entrada (apagado, como antes)
        'offers_by_city' => true,
        // Lo agotado se ve y se cuenta (dueño, 14/12/2026): «Mostrar lo agotado y contar a quien lo quiso», prendido de entrada
        'show_sold_out' => true,
        // Nunca «Agotado» (dueño, 22/12/2026): prendido de entrada; y las ciudades con «Puede mandar encomiendas» (null = solo
        // la de siempre, courier_origin_city_id)
        'never_sold_out' => true, 'courier_city_ids' => null,
        // El formulario sin terminar (5A): «Guardar el formulario sin terminar», apagado de entrada
        'abandoned_on' => false,
        // El formulario sin terminar (5B): «Escribirle por WhatsApp (n8n)», apagado de entrada (no se prende sin las 2 plantillas
        // «Activa» en Meta); desde cuándo está prendido (el freno solo cuenta lo de después); el tope del día; lo que cobra Meta
        // por cada mensaje de marketing (USD, lo pone el dueño de su factura; vacío = no se inventa el costo); el grupo sin
        // mensajes (1 de cada 5 hasta juntar 50); el freno que lo apagó solo; y el día en que el veredicto quedó listo
        'abandoned_whatsapp_on' => false, 'abandoned_whatsapp_since' => null, 'abandoned_daily_max' => 100, 'abandoned_price_usd' => null,
        'abandoned_control' => true, 'abandoned_brake' => null, 'abandoned_verdict_at' => null,
        // El formulario por tienda (dueño, 22/12/2026): las otras tiendas, cada una con sus productos, su píxel, su clave (cifrada)
        // y su código de prueba; un producto que no está en ninguna sigue con «Tu tienda». past_shops: las que fueron otra tienda y
        // se quitaron (lo lleva el sistema): sus pedidos no mandan nada a Meta, para no caer en el píxel de otra
        'stores' => [], 'past_shops' => []];

    /** El formulario por tienda: cuántas tiendas más, además de «Tu tienda». */
    public const STORES_MAX = 3;

    /** El formulario sin terminar (5A): tantos minutos sin tocar el formulario y sin pedido = «sin terminar». */
    public const ABANDONED_MINUTES = 15;

    /** El formulario sin terminar: a los 7 días se borran sus datos y el código ya no sirve. */
    public const DRAFT_DAYS = 7;

    /** El formulario sin terminar: sus datos solo se abren en los 30 minutos después de tocar «Terminar mi pedido», hasta 5 veces. */
    public const DRAFT_OPEN_MINUTES = 30;

    public const DRAFT_OPEN_MAX = 5;

    /** Las letras y números del código (sin 0, O, 1, I ni L, que se confunden). */
    public const DRAFT_CODE_CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Los celulares de Venezuela (Movilnet, Movistar y Digitel). */
    public const MOBILE = ['412', '414', '416', '422', '424', '426'];

    /** El mismo teléfono y el mismo producto en este tiempo es el mismo pedido (un doble toque o un reenvío). */
    public const SAME_ORDER_MINUTES = 30;

    /** Cuántos pedidos puede hacer un mismo teléfono en 24 horas (cada uno manda plantillas de WhatsApp). */
    public const PHONE_DAY_MAX = 3;

    /** Lo mínimo que tarda una persona en llenar el formulario (los robots lo mandan al instante). */
    public const MIN_SECONDS = 3;

    /**
     * .242 (tienda-5): la firma del formulario vale un día. Después no es un robot: es una página que quedó abierta, y el
     * cargador pide una firma nueva y vuelve a enviar (el servidor responde «expired»).
     */
    public const SIGN_MAX_SECONDS = 86400;

    /** .242 (tienda-4): cómo se dice cada forma de pago en la nota del reenvío. */
    public const PAYMENT_WORDS = ['cod' => 'al recibir', 'pago_movil' => 'pago móvil', 'asesora' => 'con una asesora'];

    /** Para que nunca choque con un número de Shopify (un id de pedido de Shopify tiene 13 dígitos). */
    public const ORDER_ID_BASE = 9_000_000_000_000_000;

    /**
     * Lo agotado: los textos que la página necesita para mostrarlo. Revisión (16/12/2026): recién publicado, lo del producto que
     * guardó el código de antes (30 segundos) no los trae; sin ellos, la página no recibe lo agotado (se ve como antes).
     */
    public const SOLD_OUT_TEXTS = ['size_sold_out_msg', 'where_sold_out', 'where_sold_out_msg', 'where_sold_out_courier', 'courier_sold_out', 'courier_sold_out_msg'];

    /**
     * Nunca «Agotado» (dueño, 22/12/2026): los textos que usa la página con never_sold_out. Ninguno dice que algo se agotó ni por
     * qué cambió la entrega.
     */
    public const NEVER_SOLD_OUT_TEXTS = ['courier_city_notice', 'courier_changed_offer', 'courier_changed_size', 'courier_state_label', 'courier_state_placeholder',
        'size_not_shipped', 'stock_changed', 'stock_retry', 'courier_gone', 'extra_gone', 'pay_seen'];

    /**
     * Los textos del formulario de Releasit del dueño (captura del 19/11); cada producto puede cambiar los suyos.
     * `.169` (dueño, 2026-11-21): en pasos numerados (la oferta solo si hay varias); primero sus datos y su estado o ciudad,
     * y según eso la entrega y el pago: en las ciudades con delivery, pagar al recibir o ahora; en el resto del país, por
     * MRW o Zoom, pagando ahora o con una asesora.
     */
    public const TEXTS = [
        'title' => 'PIDE EL TUYO Y PAGA AL RECIBIRLO 👇',
        'title_courier' => 'PIDE EL TUYO CON ENVÍO GRATIS 👇',
        'step_offer' => 'Elige tu oferta',
        'step_data' => 'Tus datos',
        'step_delivery' => 'Entrega y pago',
        'step_confirm' => 'Confirma tu pedido',
        'size_label' => 'Talla',
        'size_placeholder' => 'Elige tu talla',
        'size_sold_out' => 'Agotada',
        // Lo agotado se ve y se cuenta (dueño, 14/12/2026): lo que no alcanza ni para la oferta más chica sale «Agotada» o
        // «Agotado» y se puede tocar: no queda elegido, se le dice y se cuenta para el plan de compras (nunca cuánto stock hay)
        'size_sold_out_msg' => 'Esa talla está agotada por ahora. Elige otra.',
        'where_sold_out' => 'Agotado',
        'where_sold_out_msg' => 'Se agotó en {ciudad}.',
        'where_sold_out_courier' => 'Puedes pedirlo por envío MRW o Zoom: elige tu estado en «Resto del país».',
        'courier_sold_out' => 'Envío por MRW o Zoom · Agotado',
        'courier_sold_out_msg' => 'Por ahora no tenemos para enviar por MRW o Zoom.',
        // Ofertas por ciudad (dueño, 15/12/2026): al elegir su lugar, lo que ahí no hay sale en gris y, si su oferta no alcanza,
        // se la cambiamos por la más grande que sí hay y se lo decimos (nunca cuánto stock hay)
        'offer_not_here' => 'No disponible en {lugar}',
        'offer_changed' => 'En {lugar} hoy tenemos «{oferta}»: ya la elegimos por ti.',
        // Revisión en pantalla (16/12/2026): cuando lo que no alcanza es su talla (en su lugar otra talla sí alcanza), se le dice la
        // talla y no la ciudad: antes leía «No disponible en Caracas» aunque en Caracas, con otra talla, sí había
        'offer_not_here_size' => 'No disponible en talla {talla}',
        'offer_changed_size' => 'En talla {talla} hoy tenemos «{oferta}»: ya la elegimos por ti. Con otra talla puede haber más.',
        'size_not_here' => 'La talla {talla} se agotó en {lugar}: elige otra.',
        'place_courier' => 'envío por MRW o Zoom',
        // Nunca «Agotado» (dueño, 22/12/2026): su ciudad tiene delivery, pero hoy su pedido va por encomienda. Se le dice antes de
        // pagar (courier_city_notice) y, si cambió por la oferta o la talla que tocó, también (courier_changed_*)
        'courier_city_notice' => '📦 En {ciudad} lo recibes con envío gratis por MRW o Zoom y lo retiras en la oficina que elijas. Pagas tu pedido antes del envío.',
        'courier_changed_offer' => 'Con «{oferta}» tu envío es gratis por MRW o Zoom. Pagas tu pedido antes del envío.',
        'courier_changed_size' => 'Con la talla {talla} tu envío es gratis por MRW o Zoom. Pagas tu pedido antes del envío.',
        // si de su ciudad no se sabe el estado, se le pide antes de la oficina
        'courier_state_label' => 'Tu estado',
        'courier_state_placeholder' => 'Elige tu estado',
        // resto del país: la talla que eligió no se puede enviar (se borra) y, al confirmar, ya no hay cómo enviarlo
        'size_not_shipped' => 'La talla {talla} no la podemos enviar por MRW o Zoom por ahora: elige otra.',
        'courier_gone' => 'Por ahora no podemos enviar este pedido a ese lugar. Si puedes recibirlo en otra ciudad, elígela aquí.',
        'courier_try_city' => '¿Prefieres recibirlo en tu casa? En {ciudad} te lo llevamos gratis.',
        'courier_try_city_button' => 'Recibirlo en mi dirección',
        // al confirmar (o antes de pagar) cambió lo que se puede: ve la opción que sigue y vuelve a tocar el botón (stock_changed); si
        // para él todo sigue igual, stock_retry
        'stock_changed' => 'Actualizamos la entrega de tu pedido. Revísala y toca el botón para continuar.',
        'stock_retry' => 'No pudimos confirmar tu pedido. Revisa tu entrega y tu forma de pago, y toca otra vez el botón.',
        'extra_gone' => 'Tu pedido va sin {extra} y tu total ya está actualizado. Toca otra vez el botón para continuar.',
        // ya vio la cuenta para pagar (o subió su foto) y cambió a algo que solo se paga al recibir: que no pague dos veces
        'pay_seen' => 'Este pedido se paga al recibir. Si ya hiciste el pago móvil, vuelve a lo que habías elegido o escríbenos antes de confirmar.',
        'pay_not_now' => 'Esa forma de pago no está disponible en este momento. Revisa cómo quedó tu pago y toca el botón para continuar.',
        'pay_not_now_paid' => 'No pudimos registrar tu pago desde esta página. No pagues otra vez: escríbenos por WhatsApp con tu comprobante y te ayudamos.',
        'name_label' => 'Nombre y apellido',
        'name_placeholder' => 'Nombre completo',
        'phone_label' => 'Tu WhatsApp',
        'phone_placeholder' => 'Ej.: 0412 1234567',
        'phone_hint' => 'Por aquí te escribimos sobre tu pedido.',
        'where_label' => '¿Dónde quieres recibirlo?',
        'where_placeholder' => 'Elige tu estado o ciudad',
        'where_group_cod' => 'Delivery a domicilio',
        'where_group_courier' => 'Resto del país (envío por MRW o Zoom)',
        'delivery_wait' => 'Dinos dónde quieres recibirlo y preparamos tu entrega.',
        'delivery_wait_title' => 'Tu envío es gratis',
        'cod_notice' => '🚚 Te lo llevamos gratis a tu dirección en {ciudad}.',
        'address_label' => 'Dirección de entrega',
        'address_placeholder' => 'Urbanización, calle, casa o apto.',
        'reference_placeholder' => 'Puntos de referencia',
        'pay_label' => '¿Cómo quieres pagar?',
        'pay_label_one' => 'Así pagas tu pedido',
        'pay_cod' => 'Pagar al recibir',
        'pay_cod_note' => 'Pagas cuando te llegue el pedido.',
        'pay_now' => 'Pagar ahora con pago móvil',
        'pay_now_note' => 'Pagas desde la app de tu banco y subes aquí el comprobante.',
        // Las ventajas de pagar ahora, a domicilio (dueño, 26/12/2026): pegadas a «Pagar ahora». La primera frase va en negrita y la
        // línea vacía no sale. No dicen «sale primero»: eso es el Delivery Express
        'pay_why_title' => 'Ventajas de pagar ahora',
        'pay_why_1' => 'No tienes que estar en casa. Lo dejamos en vigilancia o con un familiar.',
        'pay_why_2' => 'Lo preparamos antes. Empezamos apenas validamos tu pago.',
        'pay_why_3' => 'Al recibir no pagas nada. Ni efectivo ni vuelto.',
        'courier_notice' => '📦 A {estado} te lo enviamos gratis por MRW o Zoom y lo retiras en la oficina que elijas. Pagas tu pedido antes del envío.',
        'courier_company_label' => 'Elige la empresa que prefieras',
        'courier_free' => 'Envío gratis',
        'courier_office_label' => 'Oficina {empresa} donde retiras',
        'courier_office_placeholder' => 'Elige tu oficina',
        'courier_office_hint' => '¿No ves tu ciudad? Elige la oficina que te quede más cerca.',
        'courier_office_none' => 'En {estado} no hay oficinas de {empresa}. Elige la que te quede más cerca.',
        'courier_office_all' => 'Ver oficinas de otros estados',
        'courier_office_missing' => 'No encuentro mi oficina',
        'courier_office_text_placeholder' => 'Escribe la oficina y la ciudad',
        'courier_office_loading' => 'Buscando las oficinas…',
        'courier_id_label' => 'Cédula de quien retira (para la guía de envío)',
        'courier_id_placeholder' => 'V-12345678',
        'courier_other' => '¿Retira otra persona?',
        'courier_name_label' => 'Nombre de quien retira',
        'courier_phone_label' => 'Teléfono de quien retira',
        'pay_courier_now' => 'Pagar ahora con pago móvil',
        'pay_courier_now_note' => 'Pagas desde la app de tu banco y subes aquí el comprobante.',
        'pay_advisor' => 'Pagar con ayuda de una asesora',
        'pay_advisor_note' => 'Una asesora te acompaña por WhatsApp con tu pago móvil y te confirma el envío.',
        'pm_title' => 'Datos para tu pago móvil',
        'pm_amount' => 'Monto exacto a pagar',
        'pm_copy' => 'Copiar',
        'pm_copied' => 'Copiado',
        'pm_loading' => 'Cargando los datos del pago…',
        'pm_error' => 'No pudimos mostrar los datos para pagar. Tu pedido sigue aquí: toca «Intentar de nuevo».',
        'pm_retry' => 'Intentar de nuevo',
        'receipt_label' => 'Foto del comprobante de pago',
        'receipt_button' => 'Subir foto del comprobante',
        'receipt_change' => 'Cambiar foto',
        'receipt_loading' => 'Preparando tu foto…',
        'receipt_ready' => 'Tu foto está lista',
        'receipt_note' => 'Nuestro equipo valida cada pago antes de enviar tu pedido.',
        'subtotal' => 'Subtotal',
        'delivery' => 'Delivery',
        'shipping_start' => 'Envío',
        'courier_shipping' => 'Envío por encomienda',
        'shipping_price' => 'Gratis',
        'total' => 'Total',
        'express_title' => '(OPCIONAL) Añade Delivery Express por solo {precio}',
        'express_note' => 'TU PEDIDO SE ENVIARÁ PRIMERO QUE TODOS LOS DEMÁS',
        // La venta extra (dueño, 15/12/2026): la casilla antes del resumen (solo en Bs) y su fila en el resumen
        'extra_box' => '(OPCIONAL) {titulo} por solo {precio}',
        'extra_sum' => 'Agregado',
        'button' => 'CONFIRMAR PEDIDO',
        'button_note' => 'PAGAR AL RECIBIR',
        'button_note_prepaid' => 'YA PAGUÉ · ENVIAR COMPROBANTE',
        'button_note_advisor' => 'UNA ASESORA TE AYUDA A PAGAR',
        'footnote' => 'Te atendemos por WhatsApp',
        'saving' => 'Ahorras {ahorro}',
        'thanks_title' => '¡Listo! Recibimos tu pedido {pedido}',
        'thanks_text' => 'Ahora te llevamos a WhatsApp: envía el mensaje para confirmar tu pedido.',
        'thanks_text_plain' => 'Gracias por tu confianza. Nuestro equipo te contactará para coordinar la entrega.',
        'thanks_prepaid_title' => '¡Listo! Recibimos tu pedido {pedido} y tu comprobante',
        'thanks_prepaid_open' => 'Estamos validando tu pago. Apenas lo confirmemos, te escribimos por WhatsApp.',
        'thanks_prepaid_closed' => 'Gracias por tu confianza. Nuestro horario de atención es {horario}. {cuando}, una asesora validará tu pago y procederá con tu envío. Te escribiremos por WhatsApp.',
        'thanks_advisor' => 'Te escribiremos por WhatsApp: respóndenos ahí y una asesora te acompaña con tu pago móvil y confirma tu envío.',
        'thanks_advisor_closed' => 'Tu pedido ya quedó registrado. {cuando}, te escribimos por WhatsApp y una asesora te acompaña con tu pago móvil.',
        'thanks_go_whatsapp' => 'Ahora te llevamos a WhatsApp con tu mensaje ya escrito. Envíalo y seguimos contigo por ahí.',
        'thanks_button' => 'Enviar mensaje por WhatsApp',
        'repeat_text' => 'Tu pedido {pedido} ya está registrado. No tienes que hacerlo ni pagarlo dos veces.',
        'repeat_done_text' => 'Todo está bien: ya tenemos tu pedido {pedido} y no se duplicó. Si aún no nos has escrito, envíanos el mensaje por WhatsApp.',
        // .242 (tienda-4): lo volvió a enviar con algo distinto (la foto de su pago, otra oferta, otro lugar…)
        'repeat_changed_text' => 'Ya tenemos tu pedido {pedido}. Guardamos lo que cambiaste y una asesora lo confirma contigo por WhatsApp.',
        // .242 (tienda-5): quien ya pagó con pago móvil nunca pasa a Releasit: el formulario se queda con sus datos y su
        // foto y, si sigue sin enviarse, le da el número de «Tu WhatsApp» con sus datos ya escritos
        'send_failed' => 'Tu pedido todavía no se confirmó. Tus datos siguen aquí: revisa tu conexión y toca otra vez el botón.',
        'send_failed_paid' => 'Tu pedido todavía no se confirmó. No pagues otra vez: tu foto y tus datos siguen aquí. Revisa tu conexión y toca otra vez el botón.',
        'send_busy' => 'Estamos recibiendo muchos pedidos a la vez. Tus datos siguen aquí: espera unos minutos y toca otra vez el botón.',
        'send_contact' => '¿Te ayudamos? Escríbenos por WhatsApp al {numero}: tus datos ya van escritos. Si ya pagaste, agrega la foto de tu comprobante.',
        'send_contact_button' => 'Escribir por WhatsApp',
        'send_contact_message' => '*Mi pedido no se pudo enviar desde la página* Hola, soy {nombre} ({telefono}). Quiero {oferta}{talla}. Entrega: {entrega}. Ya hice el pago móvil de {monto}: te envío la foto del comprobante.',
        'send_contact_message_check' => 'Hola, soy {nombre} ({telefono}). Necesito ayuda con mi pedido: {oferta}{talla}. Entrega: {entrega}. Total: {monto}.',
        'error_required' => 'Completa este dato',
        'error_size' => 'Elige tu talla',
        'error_name' => 'Escribe tu nombre y apellido',
        'error_address' => 'Escribe tu calle y casa o edificio, para llegar sin problemas',
        'error_phone' => 'Revisa tu WhatsApp. Escríbelo así: 0414 1234567',
        'error_where' => 'Dinos dónde quieres recibirlo',
        'error_state' => 'Elige tu estado para mostrarte las oficinas cercanas',
        'error_company' => 'Elige la empresa que te lo enviará',
        'error_receipt' => 'Sube la foto del comprobante de tu pago',
        'error_id' => 'Escribe la cédula de quien retira. Por ejemplo: V-12345678',
        'error_office' => 'Elige la oficina donde retiras',
        'error_stock' => 'Se nos acaba de agotar en {ciudad}. Elige otra opción.',
        // La venta extra se agotó (o se apagó) mientras llenaba: se la quitamos y vuelve a tocar el botón
        'error_extra' => '{extra} ya no está disponible. Lo quitamos de tu pedido y de tu total: toca otra vez el botón para continuar.',
        // El formulario en 2 pasos (2B, dueño 21/12/2026: «Paso 1… llena… todos sus datos… Paso 2, realiza el respectivo pago…
        // siempre debemos generar confianza y seguridad al cliente»). Solo para quien paga por adelantado con pago móvil: en el paso
        // 1, «CONTINUAR AL PAGO»; en el 2, lo de su pedido, el monto, la cuenta, los pasos para pagar, la foto y el teléfono desde
        // donde pagó. Solo bolívares; nunca la IA ni promesas que no son («Nuestro equipo valida cada pago…» es receipt_note)
        'step_pay' => 'Realiza tu pago',
        'continue_button' => 'CONTINUAR AL PAGO',
        'continue_note' => 'Todavía no pagas nada. En el siguiente paso ves los datos y pagas desde tu banco.',
        'continue_checking' => 'Revisando tu pedido…',
        'back_button' => 'Cambiar mis datos',
        'pay_summary' => 'Tu pedido: {oferta}{talla}',
        'pay_summary_where' => 'Lo recibes en: {lugar}',
        'pay_step_1' => 'Copia los datos y haz el pago móvil desde la app de tu banco.',
        'pay_step_2' => 'Cuando termines, vuelve a esta página: tus datos te esperan aquí.',
        'pay_step_3' => 'Sube la foto del comprobante y confirma tu pedido.',
        'pay_back' => 'Qué bueno que volviste. Tus datos siguen aquí. Si ya pagaste, no pagues otra vez: sube tu comprobante y confirma tu pedido.',
        'payer_phone_label' => 'Teléfono desde donde pagaste (para ubicar tu pago)',
        'payer_phone_placeholder' => 'Ej.: 0414 1234567',
        'payer_phone_same' => 'Es mi mismo WhatsApp',
        'error_payer_phone' => 'Escribe el teléfono desde donde hiciste el pago móvil (por ejemplo 0414 1234567)',
        // La foto que no es un comprobante (dueño, 28/12/2026). A la segunda, su pedido con una asesora: «si es una persona mayor y no
        // sabe cómo subir el comprobante… pues igual se puede atender»
        'receipt_checking' => 'Revisando tu comprobante…',
        'error_not_receipt' => 'Esa foto no parece un comprobante de pago. Sube la captura que te dio tu banco al hacer el pago móvil.',
        'pay_help' => '¿Necesitas ayuda con tu pago o con la foto? Haz tu pedido y una asesora te atiende por WhatsApp. Si ya pagaste, no pagues otra vez.',
        'pay_help_button' => 'Hacer mi pedido con una asesora',
        'error_receipt_file' => 'No pudimos usar ese archivo. Sube una foto o una captura de pantalla del comprobante.',
        // El B3 (PLAN-PAGO-ANTICIPADO-LISTO): el total cambió después de subir la foto: no se envía hasta volver a lo que pagó o
        // subir la foto del monto nuevo; y el botón dice «Enviando…» mientras envía
        'pay_amount_changed' => 'Tu comprobante es de {pagado} y tu pedido ahora suma {ahora}. No pagues dos veces: vuelve a lo que habías elegido o, si ya pagaste {ahora}, cambia la foto.',
        'button_sending' => 'Enviando…',
        // Volvió del banco (la página se recargó) y el monto ya no es el que vio (cambió la tasa de la landing o la oferta)
        'pay_amount_moved' => 'El monto a pagar se actualizó: ahora es {ahora}. Si ya pagaste {antes}, sube ese comprobante y te escribimos por WhatsApp si falta algo.',
        // Subió la foto de su pago y después eligió pagar al recibir o con una asesora: esa foto no se enviaría
        'pay_receipt_kept' => 'Ya subiste la foto de tu pago móvil. Si ya pagaste, elige pagar ahora con pago móvil para enviarla con tu pedido.',
        // Lo envió hace más de 30 minutos y no le llegó la respuesta: no se envía otra vez (sería otro pedido); el WhatsApp de la regla 83
        'pay_maybe_sent' => 'Puede que tu pedido ya haya entrado. Para no hacerlo dos veces, escríbenos por WhatsApp y te decimos si ya lo tenemos.',
        // La cuenta, «Copiar todos» y «Qué pasa después» (dueño, 22/12/2026: «que tenga la opción de copiar todos los datos»; «el
        // cliente debe saber qué va a pasar después de subir el comprobante»). En los dos estilos. Nada que no sea cierto: la
        // encomienda no se «lleva», se retira; y al recibir no se habla de comprobante
        'pay_total' => 'Total a pagar',
        'copy_all' => 'Copiar todos los datos',
        'copy_failed' => 'Tu teléfono no dejó copiar. Los datos están aquí: mantén presionado cada uno para copiarlo.',
        'next_title' => 'Qué pasa después',
        'next_receipt' => 'Recibimos tu comprobante',
        'next_receipt_note' => 'Te damos el número de tu pedido.',
        'next_check' => 'Nuestro equipo valida tu pago',
        'next_check_note' => 'Te lo confirmamos por WhatsApp.',
        // volvió del banco y el monto ya era otro: no se sabe cuál pagó
        'next_check_moved' => 'Te lo confirmamos por WhatsApp. Si falta algo, te escribimos.',
        'next_home' => 'Te llevamos tu pedido',
        'next_home_note' => 'Te pediremos tu ubicación por WhatsApp. Al recibir no pagas nada más.',
        'next_courier' => 'Enviamos tu pedido por {empresa}',
        'next_courier_note' => 'Te mandamos la foto de la guía por WhatsApp y lo retiras en la oficina que elegiste.',
        'done_receipt' => 'Comprobante recibido',
        'done_receipt_note' => '{monto} por pago móvil.',
        'done_order' => 'Pedido recibido',
        'done_order_note' => 'Tu número de pedido es {pedido}.',
        'done_confirm' => 'Confirmas por WhatsApp',
        'done_confirm_note' => 'El mensaje ya va escrito: solo tienes que enviarlo.',
        'done_home_note' => 'Pagas cuando lo recibes.',
        // El estilo «Profesional» (dueño, 22/12/2026: «debe parecer algo de una marca profesional»): los suyos, sin emoji ni
        // mayúsculas. Los que tienen uno de siempre que dice lo mismo toman el que cambió el dueño (PRO_FROM)
        'pro_title' => 'Completa tu pedido',
        'pro_sub' => 'Delivery gratis. Tú eliges cómo pagar.',
        'pro_sub_start' => 'Envío gratis a toda Venezuela.',
        'pro_sub_start_cities' => 'Envío gratis a toda Venezuela. Pagas al recibir en {ciudades}.',
        'pro_sub_cod' => 'Delivery gratis. Pagas al recibir.',
        'pro_sub_courier' => 'Envío gratis por {empresa}. Pagas tu pedido antes del envío.',
        'pro_guarantee' => '',
        'pro_support' => 'Te atendemos por WhatsApp',
        'pro_no_charge' => 'Todavía no pagas nada: primero ves los datos',
        'pro_continue' => 'Continuar al pago',
        'pro_button' => 'Confirmar mi pedido',
        'pro_button_cod' => 'Pagas al recibir',
        'pro_button_advisor' => 'Una asesora te ayuda a pagar',
        'pro_phone_label' => 'Tu WhatsApp',
        'pro_phone_placeholder' => '0412 000 0000',
        'pro_where_label' => '¿Dónde quieres recibirlo?',
        'pro_address_label' => 'Dirección',
        'pro_address_placeholder' => 'Urbanización, calle y casa',
        'pro_reference_label' => 'Punto de referencia',
        'pro_reference_placeholder' => 'Por ejemplo, frente a la plaza',
        'pro_pay_cod' => 'Al recibir',
        'pro_pay_cod_note' => 'Pagas cuando te lo entreguen',
        'pro_pay_now' => 'Pago móvil ahora',
        'pro_pay_now_note' => 'Pagas desde la app de tu banco',
        'pro_express' => 'Delivery Express',
        'pro_express_note' => 'Tu pedido sale primero',
        'pro_step_pay' => 'Tu pago',
        'pro_pay_title' => 'Realiza tu pago móvil',
        'pro_copy_title' => 'Copia los datos y paga desde tu banco',
        'pro_photo_title' => 'Sube tu comprobante',
        'pro_photo' => 'Elegir la foto',
        'pro_photo_note' => 'La captura que te dio tu banco',
        'pro_thanks_title' => 'Recibimos tu pedido',
        'pro_thanks_prepaid_title' => 'Recibimos tu pedido y tu comprobante',
        'pro_thanks_order' => 'Pedido {pedido}',
        'pro_thanks_check' => 'Estamos validando tu pago',
        'pro_thanks_check_note' => 'Apenas lo confirmemos, te escribimos por WhatsApp.',
    ];

    /** El estilo del formulario de cada producto (dueño, 22/12/2026): el de siempre o el «Profesional». */
    public const STYLES = ['classic', 'pro'];

    /** Los productos con el estilo «Profesional»: {"<id>": "pro"}, en su propia fila de ajustes (sin migración). Falta = el de siempre. */
    public const STYLES_SETTING = 'storefront_styles';

    /** Los textos que se pueden dejar vacíos a propósito: esa línea no sale (los demás, vacíos, vuelven al de siempre). */
    public const OPTIONAL_TEXTS = ['pro_sub', 'pro_guarantee', 'pro_support', 'pay_why_title', 'pay_why_1', 'pay_why_2', 'pay_why_3'];

    /**
     * «Profesional»: el texto de siempre que dice lo mismo. Si el dueño lo cambió en ese producto y no tocó el de «Profesional», se
     * respeta el suyo. El título no (el suyo suele ser el de la oferta, con mayúsculas y emoji): tiene su propio campo.
     */
    public const PRO_FROM = ['pro_support' => 'footnote', 'pro_no_charge' => 'continue_note', 'pro_continue' => 'continue_button', 'pro_button' => 'button',
        'pro_button_cod' => 'button_note', 'pro_button_advisor' => 'button_note_advisor', 'pro_phone_label' => 'phone_label',
        'pro_phone_placeholder' => 'phone_placeholder', 'pro_where_label' => 'where_label', 'pro_address_label' => 'address_label',
        'pro_address_placeholder' => 'address_placeholder', 'pro_reference_label' => 'reference_placeholder', 'pro_pay_cod' => 'pay_cod',
        'pro_pay_cod_note' => 'pay_cod_note', 'pro_pay_now' => 'pay_now', 'pro_pay_now_note' => 'pay_now_note', 'pro_express_note' => 'express_note',
        'pro_pay_title' => 'step_pay', 'pro_copy_title' => 'pm_title', 'pro_photo' => 'receipt_button', 'pro_thanks_title' => 'thanks_title',
        'pro_thanks_prepaid_title' => 'thanks_prepaid_title', 'pro_thanks_check_note' => 'thanks_prepaid_open',
        // sin elegir el lugar (dueño, 22/12/2026): si cambió la línea de su entrega, o la dejó vacía, vale también al empezar
        'pro_sub_start' => 'pro_sub', 'pro_sub_start_cities' => 'pro_sub'];

    /** Los colores del formulario de Releasit del dueño; cada producto puede cambiar los suyos. */
    public const COLORS = ['title' => '#1A73E8', 'button' => '#0A6CFF', 'button_text' => '#FFFFFF', 'background' => '#FFFFFF', 'text' => '#333333',
        'label' => '#5F6368', 'border' => '#D9D9D9', 'field_icon_bg' => '#E5E5E5', 'offer_selected' => '#2EA44F', 'offer_selected_bg' => '#E3F5E8',
        'badge' => '#2EA44F', 'badge_text' => '#FFFFFF', 'summary_bg' => '#F3F3F3', 'express_bg' => '#A8E6C1', 'express_border' => '#2EA44F',
        'error' => '#D93025'];

    public static function isTime(mixed $v): bool
    {
        return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1;
    }

    /** Los días de la semana que valen (1 = lunes … 7 = domingo), sin repetir y en orden. @return list<int> */
    private static function weekDays(mixed $v): array
    {
        $days = array_values(array_unique(array_filter(array_map('intval', is_array($v) ? $v : []), fn ($d) => $d >= 1 && $d <= 7)));
        sort($days);

        return $days;
    }

    /** Lo que se guarda: lo que no llega queda como estaba; la clave de Meta nunca se borra sin querer. */
    public static function settings(?array $raw): array
    {
        $raw = (array) $raw;
        $d = self::DEFAULTS;
        $origins = array_values(array_unique(array_filter(array_map(fn ($o) => self::origin((string) $o), (array) ($raw['allowed_origins'] ?? [])))));

        return [
            'enabled' => (bool) ($raw['enabled'] ?? $d['enabled']),
            'shop_id' => isset($raw['shop_id']) && (int) $raw['shop_id'] > 0 ? (int) $raw['shop_id'] : null,
            'product_ids' => self::ids($raw['product_ids'] ?? []),
            'express_usd' => round(min(50, max(0, (float) ($raw['express_usd'] ?? $d['express_usd']))), 2),
            'whatsapp_number' => self::waNumber((string) ($raw['whatsapp_number'] ?? $d['whatsapp_number'])),
            'whatsapp_message' => mb_substr(trim((string) ($raw['whatsapp_message'] ?? '')) ?: $d['whatsapp_message'], 0, 1000),
            'allowed_origins' => array_slice($origins, 0, 10),
            'releasit_selector' => mb_substr(trim((string) ($raw['releasit_selector'] ?? '')), 0, 500),
            ...self::meta($raw),
            'content_id_format' => array_key_exists($raw['content_id_format'] ?? '', self::CONTENT_FORMATS) ? $raw['content_id_format'] : $d['content_id_format'],
            'content_region' => preg_match('/^[A-Za-z]{2}$/', (string) ($raw['content_region'] ?? '')) ? strtoupper($raw['content_region']) : $d['content_region'],
            'send_initiate' => (bool) ($raw['send_initiate'] ?? $d['send_initiate']),
            'send_pageview' => (bool) ($raw['send_pageview'] ?? $d['send_pageview']),
            'daily_max' => min(5000, max(10, (int) ($raw['daily_max'] ?? $d['daily_max']))),
            'prepaid_enabled' => (bool) ($raw['prepaid_enabled'] ?? $d['prepaid_enabled']),
            'advisor_enabled' => (bool) ($raw['advisor_enabled'] ?? $d['advisor_enabled']),
            'courier_enabled' => (bool) ($raw['courier_enabled'] ?? $d['courier_enabled']),
            'courier_companies' => array_values(array_intersect(self::COURIERS, (array) ($raw['courier_companies'] ?? $d['courier_companies']))) ?: self::COURIERS,
            'courier_origin_city_id' => isset($raw['courier_origin_city_id']) && (int) $raw['courier_origin_city_id'] > 0 ? (int) $raw['courier_origin_city_id'] : null,
            'courier_dropoff' => array_combine(self::COURIERS, array_map(fn ($c) => mb_substr(trim((string) (((array) ($raw['courier_dropoff'] ?? []))[$c] ?? '')), 0, 500), self::COURIERS)),
            // .174: lo que cobra MRW o Zoom por envío, en promedio (null = el dueño todavía no lo puso)
            'courier_fee_usd' => isset($raw['courier_fee_usd']) && is_numeric($raw['courier_fee_usd']) && (float) $raw['courier_fee_usd'] >= 0
                ? round(min(100, (float) $raw['courier_fee_usd']), 2) : null,
            // El promedio propio de cada empresa (null = vale el de las dos, courier_fee_usd)
            'courier_fee_by_company' => array_combine(self::COURIERS, array_map(function ($c) use ($raw) {
                $fee = ((array) ($raw['courier_fee_by_company'] ?? []))[$c] ?? null;

                return is_numeric($fee) && (float) $fee >= 0 ? round(min(100, (float) $fee), 2) : null;
            }, self::COURIERS)),
            'courier_trip_usd' => is_numeric($raw['courier_trip_usd'] ?? null) && (float) $raw['courier_trip_usd'] > 0
                ? round(min(100, (float) $raw['courier_trip_usd']), 2) : null,
            'courier_trips_on' => (bool) ($raw['courier_trips_on'] ?? $d['courier_trips_on']),
            ...array_combine(['courier_cutoff', 'courier_trip_time'], array_map(fn ($k) => self::isTime($raw[$k] ?? null) ? $raw[$k] : $d[$k], ['courier_cutoff', 'courier_trip_time'])),
            'courier_trip_days' => self::weekDays($raw['courier_trip_days'] ?? null) ?: $d['courier_trip_days'],
            ...array_combine(['whatsapp_message_prepaid', 'whatsapp_message_advisor', 'whatsapp_message_courier'],
                array_map(fn ($k) => mb_substr(trim((string) ($raw[$k] ?? '')) ?: $d[$k], 0, 1000),
                    ['whatsapp_message_prepaid', 'whatsapp_message_advisor', 'whatsapp_message_courier'])),
            // .242
            'testing_no_stock' => (bool) ($raw['testing_no_stock'] ?? $d['testing_no_stock']),
            'ip_hour_max' => min(200, max(10, (int) ($raw['ip_hour_max'] ?? $d['ip_hour_max']))),
            // Ofertas por ciudad: «Las ofertas siguen la ciudad del cliente»
            'offers_by_city' => (bool) ($raw['offers_by_city'] ?? $d['offers_by_city']),
            // Lo agotado: «Mostrar lo agotado y contar a quien lo quiso»
            'show_sold_out' => (bool) ($raw['show_sold_out'] ?? $d['show_sold_out']),
            // Nunca «Agotado»: el interruptor y las ciudades que pueden mandar encomiendas (la de siempre va siempre y primero)
            'never_sold_out' => (bool) ($raw['never_sold_out'] ?? $d['never_sold_out']),
            'courier_city_ids' => self::ids([(int) ($raw['courier_origin_city_id'] ?? 0), ...(array) ($raw['courier_city_ids'] ?? [])]),
            // El formulario sin terminar (5A): «Guardar el formulario sin terminar»
            'abandoned_on' => (bool) ($raw['abandoned_on'] ?? $d['abandoned_on']),
            // El formulario sin terminar (5B): «Escribirle por WhatsApp (n8n)» y lo suyo
            'abandoned_whatsapp_on' => (bool) ($raw['abandoned_whatsapp_on'] ?? $d['abandoned_whatsapp_on']),
            'abandoned_whatsapp_since' => self::moment($raw['abandoned_whatsapp_since'] ?? null),
            'abandoned_daily_max' => min(1000, max(10, (int) ($raw['abandoned_daily_max'] ?? $d['abandoned_daily_max']))),
            'abandoned_price_usd' => isset($raw['abandoned_price_usd']) && is_numeric($raw['abandoned_price_usd']) && (float) $raw['abandoned_price_usd'] > 0
                ? round(min(1, (float) $raw['abandoned_price_usd']), 4) : null,
            'abandoned_control' => (bool) ($raw['abandoned_control'] ?? $d['abandoned_control']),
            'abandoned_brake' => is_array($raw['abandoned_brake'] ?? null) && self::moment($raw['abandoned_brake']['at'] ?? null) !== null
                ? ['at' => self::moment($raw['abandoned_brake']['at']), 'reason' => mb_substr((string) ($raw['abandoned_brake']['reason'] ?? ''), 0, 40),
                    'text' => mb_substr((string) ($raw['abandoned_brake']['text'] ?? ''), 0, 300)] : null,
            'abandoned_verdict_at' => self::moment($raw['abandoned_verdict_at'] ?? null),
            // El formulario por tienda
            'stores' => self::stores($raw['stores'] ?? []),
            'past_shops' => self::ids($raw['past_shops'] ?? []),
        ];
    }

    /** El píxel, la clave de la API de conversiones (ya cifrada) y el código de prueba de una tienda, limpios. */
    private static function meta(array $raw): array
    {
        return [
            'pixel_id' => preg_match('/^\d{6,20}$/', trim((string) ($raw['pixel_id'] ?? ''))) ? trim((string) $raw['pixel_id']) : '',
            'capi_token' => is_string($raw['capi_token'] ?? null) && $raw['capi_token'] !== '' ? $raw['capi_token'] : null,
            'capi_test_code' => mb_substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($raw['capi_test_code'] ?? '')), 0, 40),
        ];
    }

    /** @return list<int> */
    private static function ids(mixed $raw): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) $raw), fn (int $id) => $id > 0)));
    }

    /**
     * El formulario por tienda: las otras tiendas, limpias con las mismas reglas que «Tu tienda». Sin una tienda válida o
     * repetida, no va.
     *
     * @return list<array{shop_id: int, product_ids: list<int>, pixel_id: string, capi_token: ?string, capi_test_code: string}>
     */
    private static function stores(mixed $raw): array
    {
        $out = [];
        foreach ((array) $raw as $store) {
            $shopId = is_array($store) ? (int) ($store['shop_id'] ?? 0) : 0;
            if ($shopId > 0 && !isset($out[$shopId])) {
                $out[$shopId] = ['shop_id' => $shopId, 'product_ids' => self::ids($store['product_ids'] ?? [])] + self::meta($store);
            }
        }

        return array_slice(array_values($out), 0, self::STORES_MAX);
    }

    /**
     * .242 (tienda-4; dueño, 14/12/2026): lo que trae distinto un segundo envío del mismo pedido (el mismo teléfono y
     * producto en 30 minutos), en las palabras de la nota para la vendedora. Cuatro datos: la oferta (por unidades y título, no
     * por su número: las ofertas cambian de número cuando el dueño las vuelve a guardar), la talla, el lugar (la ciudad o la
     * oficina de la encomienda; si cambió, con la dirección nueva) y la forma de pago. Lo que no se sabe (una oferta que ya no
     * existe) no cuenta como cambio. La foto del comprobante la agrega StorefrontOrders.
     *
     * La venta extra (2B, la que va segunda de las dos: así lo dice la ficha): un quinto dato, si sumó o quitó la venta extra
     * (por su nombre; sin el dato, como antes).
     *
     * @param array{units: ?int, offer: ?string, size: ?string, place: ?string, address: ?string, payment: string, extra?: ?string} $before
     * @param array{units: ?int, offer: ?string, size: ?string, place: ?string, address: ?string, payment: string, extra?: ?string} $now
     * @return list<string>
     */
    public static function changes(array $before, array $now): array
    {
        $same = fn (?string $a, ?string $b) => mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));
        $out = [];
        if ($before['units'] !== null && $now['units'] !== null && ($before['units'] !== $now['units'] || !$same($before['offer'], $now['offer']))) {
            $out[] = "otra oferta: «{$now['offer']}» (antes «{$before['offer']}»)";
        }
        if (!$same($before['size'], $now['size'])) {
            $out[] = 'otra talla: ' . ($now['size'] ?: 'sin talla') . ' (antes ' . ($before['size'] ?: 'sin talla') . ')';
        }
        if ($before['place'] !== null && $now['place'] !== null && !$same($before['place'], $now['place'])) {
            $address = trim((string) ($now['address'] ?? ''));
            $out[] = "otro lugar: {$now['place']}" . ($address !== '' ? ", «{$address}»" : '') . " (antes {$before['place']})";
        }
        if ($before['payment'] !== $now['payment']) {
            $word = fn (string $p) => self::PAYMENT_WORDS[$p] ?? $p;
            $out[] = "otra forma de pago: {$word($now['payment'])} (antes {$word($before['payment'])})";
        }
        $wasExtra = trim((string) ($before['extra'] ?? ''));
        $isExtra = trim((string) ($now['extra'] ?? ''));
        if (!$same($wasExtra, $isExtra)) {
            $out[] = $isExtra !== '' ? "sumó la venta extra: {$isExtra}" . ($wasExtra !== '' ? " (antes {$wasExtra})" : '') : "quitó la venta extra: {$wasExtra}";
        }

        return $out;
    }

    /**
     * .242 (tienda-4): el título de una oferta como lo ve el cliente (sin título, «LLEVA 2 SOLO BRILLO»), igual que offers(). Con
     * $calm (el estilo «Profesional»), sin mayúsculas: «Lleva 2 Solo Brillo».
     */
    public static function offerTitle(?string $title, int $units, string $name, bool $calm = false): string
    {
        return trim((string) $title) ?: ($calm ? 'Lleva' : 'LLEVA') . " {$units} {$name}";
    }

    /**
     * .242 (tienda-5): el número de la tienda como lo escribe la gente en Venezuela, para el cliente que no pudo enviar:
     * "+584221792891" → "0422-1792891". Uno de otro país queda con su código; sin número, null.
     */
    public static function localPhone(?string $number): ?string
    {
        $d = self::waDigits((string) $number);
        if (strlen($d) === 12 && str_starts_with($d, '58')) {
            $d = '0' . substr($d, 2);
        }
        if (strlen($d) === 11 && $d[0] === '0') {
            return substr($d, 0, 4) . '-' . substr($d, 4);
        }

        return $d === '' ? null : "+{$d}";
    }

    /** La cédula de quien retira una encomienda: "v 12.345.678" → "V-12345678"; sin letra, V. Algo raro → null. */
    public static function idNumber(?string $raw): ?string
    {
        $v = strtoupper(preg_replace('/[\s.\-]+/', '', (string) $raw));
        if (!preg_match('/^([VE])?(\d{6,9})$/', $v, $m)) {
            return null;
        }

        return ($m[1] ?: 'V') . '-' . $m[2];
    }

    /**
     * Si un pedido nuevo manda el Purchase según cómo paga ('delivery': al entregar si paga al recibir o con la asesora) o al
     * pedir ('order', como siempre): según cómo paga si su producto lo tiene prendido ahora (`.171`) o si su campaña está
     * marcada ahora (`.168`). Al apagarlo, su último día queda en `to`.
     *
     * @param list<array{campaign: ?string, product?: ?int, from: string, to: ?string}> $ranges PurchaseModes::ranges()
     */
    public static function purchaseMode(?string $campaignId, array $ranges, string $date, ?int $productId = null): string
    {
        foreach ($ranges as $r) {
            $hit = ($campaignId !== null && $r['campaign'] !== null && (string) $r['campaign'] === $campaignId)
                || ($productId !== null && $r['campaign'] === null && ($r['product'] ?? null) === $productId);
            if ($hit && $r['from'] <= $date && $r['to'] === null) {
                return 'delivery';
            }
        }

        return 'order';
    }

    /**
     * Si ese día la campaña estuvo marcada (con su último día incluido): ese día el sistema la mide con el "pedido hecho".
     *
     * @param list<array{campaign: ?string, from: string, to: ?string}> $ranges
     */
    public static function markedOn(string $campaignId, string $date, array $ranges): bool
    {
        foreach ($ranges as $r) {
            if ($r['campaign'] !== null && (string) $r['campaign'] === $campaignId && $r['from'] <= $date && ($r['to'] === null || $r['to'] >= $date)) {
                return true;
            }
        }

        return false;
    }

    /** Si el Purchase sale al pedir: la campaña lo quiere al pedir, o el cliente ya pagó (pago móvil o encomienda). */
    public static function purchaseNow(string $mode, string $payment): bool
    {
        return $mode !== 'delivery' || $payment === 'pago_movil';
    }

    /** El "pedido hecho" (AddPaymentInfo) de cada pedido, para que el sistema siga contando pedidos. */
    public static function placedEventId(int $n): string
    {
        return "nuv-pedido-{$n}";
    }

    /** La hora del Purchase al entregar: la del pedido si fue hace 6 días o menos (más exacta); si no, la de ahora. */
    public static function deliveredTime(int $created, int $now): int
    {
        return $now - $created <= self::LATE_EVENT_DAYS * 86400 ? $created : $now;
    }

    /** Cuándo sale el "ya confirmamos tu pago": entre 5 y 15 minutos después ($rand de 0 a 1). */
    public static function confirmDue(int $now, float $rand): int
    {
        [$min, $max] = self::CONFIRM_MINUTES;

        return $now + (int) round(($min + max(0, min(1, $rand)) * ($max - $min)) * 60);
    }

    /** 8 → "8:00 a. m.", "19:30" → "7:30 p. m.". */
    public static function niceHour(string $hhmm): string
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm) + [0, 0]);

        return ($h % 12 === 0 ? 12 : $h % 12) . ':' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) . ($h < 12 ? ' a. m.' : ' p. m.');
    }

    private const DAYS = ['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];

    /**
     * El horario de atención para el cliente: "de lunes a sábado, de 8:00 a. m. a 7:00 p. m.". Sin horario → null.
     *
     * @param list<int>|null $days 1 = lunes … 7 = domingo; null = todos
     */
    public static function hoursText(?string $open, ?string $close, ?array $days): ?string
    {
        if (!$open || !$close) {
            return null;
        }
        $list = $days === null ? range(1, 7) : array_values(array_unique(array_map('intval', $days)));
        sort($list);
        if ($list === []) {
            return null;
        }
        $groups = [];
        foreach ($list as $d) {
            $last = count($groups) - 1;
            if ($last >= 0 && end($groups[$last]) === $d - 1) {
                $groups[$last][] = $d;
            } else {
                $groups[] = [$d];
            }
        }
        $parts = array_map(fn ($g) => count($g) === 1 ? 'los ' . self::DAYS[$g[0]] . (in_array($g[0], [6, 7], true) ? 's' : '')
            : (count($g) === 2 ? self::DAYS[$g[0]] . ' y ' . self::DAYS[$g[1]] : 'de ' . self::DAYS[$g[0]] . ' a ' . self::DAYS[end($g)]), $groups);
        $daysText = count($parts) === 1 ? $parts[0] : implode(', ', array_slice($parts, 0, -1)) . ' y ' . end($parts);

        return $daysText . ', de ' . self::niceHour(substr($open, 0, 5)) . ' a ' . self::niceHour(substr($close, 0, 5));
    }

    /**
     * Cuándo se vuelve a atender: la próxima apertura después de ahora (hasta 2 semanas), o null. `.307`: un feriado no se abre.
     *
     * @param list<int>|null $days
     * @param list<string> $holidays «AAAA-MM-DD» (Business\Holidays::dates)
     */
    public static function nextOpening(\DateTimeImmutable $now, ?string $open, ?array $days, array $holidays = []): ?\DateTimeImmutable
    {
        if (!$open) {
            return null;
        }
        [$h, $m] = array_map('intval', explode(':', $open) + [0, 0]);
        for ($i = 0; $i <= 14; $i++) {
            $at = $now->modify("+{$i} days")->setTime($h, $m);
            $dow = (int) $at->format('N');
            if (($days === null || in_array($dow, array_map('intval', $days), true)) && $at > $now && !in_array($at->format('Y-m-d'), $holidays, true)) {
                return $at;
            }
        }

        return null;
    }

    /**
     * "Mañana a partir de las 8:00 a. m.", "Hoy a partir de…", "El lunes a partir de…"; sin apertura, "Apenas abramos". `.307`: con un
     * feriado de por medio, con la fecha ("El sábado 26/12 a partir de…"), como n8n (libreria.js, cuandoEscribimos).
     *
     * @param list<string> $holidays «AAAA-MM-DD»
     */
    public static function whenText(\DateTimeImmutable $now, ?\DateTimeImmutable $at, array $holidays = []): string
    {
        if ($at === null) {
            return 'Apenas abramos';
        }
        $days = (int) $now->setTime(12, 0)->diff($at->setTime(12, 0))->days;
        $day = $days === 0 ? 'Hoy' : ($days === 1 ? 'Mañana' : 'El ' . self::DAYS[(int) $at->format('N')]);
        for ($i = 0; $days > 1 && $i < $days; $i++) {
            if (in_array($now->modify("+{$i} days")->format('Y-m-d'), $holidays, true)) {
                $day .= $at->format(' j/n');
                break;
            }
        }

        return "{$day} a partir de las " . self::niceHour($at->format('H:i'));
    }

    /** "https://mitienda.com/" → "https://mitienda.com"; lo que no es un origen https (o localhost) no vale. */
    public static function origin(string $url): ?string
    {
        $p = parse_url(trim($url));
        $host = strtolower((string) ($p['host'] ?? ''));
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        if ($host === '' || !in_array($scheme, ['https', 'http'], true) || ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1'], true))) {
            return null;
        }

        return "{$scheme}://{$host}" . (isset($p['port']) ? ':' . (int) $p['port'] : '');
    }

    /**
     * El WhatsApp del cliente, como lo guardan los pedidos de Shopify: "+58" y los 10 dígitos de un celular. "0414-123.45.67",
     * "+58 414 1234567", "584141234567", "4141234567" y "00584141234567" → "+584141234567". Un fijo o algo raro → null.
     */
    public static function phone(?string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $raw);
        $d = preg_replace('/^(00)?58/', '', $d);
        $d = ltrim($d, '0');

        return strlen($d) === 10 && in_array(substr($d, 0, 3), self::MOBILE, true) ? '+58' . $d : null;
    }

    /** Los últimos 10 dígitos (así se reconoce al mismo cliente en todo el sistema). */
    public static function last10(string $phone): string
    {
        return substr(preg_replace('/\D+/', '', $phone), -10);
    }

    /** "María José Pérez" → ["María", "José Pérez"]. @return array{0: string, 1: string} */
    public static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/u', trim($name), 2);

        return [$parts[0] ?? '', $parts[1] ?? ''];
    }

    /** El total en dólares de una oferta: unidades × precio × (1 − %), con centavos (como Releasit: 3 × $33 − 33 % = $66,33). */
    public static function offerUsd(float $price, int $units, float $pct): float
    {
        return round($units * $price * (1 - min(90, max(0, $pct)) / 100), 2);
    }

    /** Los bolívares como los calcula la landing del dueño: dólares × su tasa, redondeado (Math.round). */
    public static function bs(float $usd, float $rate): int
    {
        return (int) round($usd * $rate);
    }

    /** "Bs 12.345", como lo muestra su landing. */
    public static function bsText(int $bs): string
    {
        return 'Bs ' . number_format($bs, 0, ',', '.');
    }

    /** La tasa con que se calculan los Bs: la de su página (su metafield binance_rate) o, si no llega bien, la del sistema. */
    public static function rate(mixed $page, float $system): ?float
    {
        $r = is_numeric($page) ? (float) $page : 0.0;
        if ($r > 0 && $r < 10_000_000) {
            return $r;
        }

        return $system > 0 ? $system : null;
    }

    /**
     * `.223`: si la tasa de la landing se aleja más de este % de la Binance del sistema, el pago por adelantado queda en «Revisar».
     * .244: es el mismo 5 % de «¿Seguro?» al guardar la tasa del día (ExchangeRates::BIG_CHANGE_PCT), en un solo lugar.
     */
    public const RATE_GAP_MAX_PCT = \App\Services\Finance\ExchangeRates::BIG_CHANGE_PCT;

    /**
     * `.223` (dueño, 14/12: "con 5 %: si la tasa de la tienda se aleja >5 % de Binance → «Revisar pago», sin confirmación
     * automática"): cuánto se aleja la tasa de la landing de la del sistema, en % con un decimal (−5,0 = 5 % debajo); null si
     * no se puede comparar.
     */
    public static function rateGap(?float $page, ?float $system): ?float
    {
        if ($page === null || $system === null || $system <= 0) {
            return null;
        }

        return round(($page / $system - 1) * 100, 1);
    }

    /**
     * `.223`: si el pago por adelantado queda en «Revisar»: se aleja más de 5,0 % (para arriba o para abajo) o el sistema no
     * tenía tasa. Compara el % ya redondeado a un decimal, el mismo que se ve en pantalla (sin redondear, 380 contra 400 da
     * 5,000000000000004 %). Un pedido de antes de la `.223` (sin la del sistema guardada) no se compara. Sin la del sistema es
     * «Revisar» también si la landing no mandó la suya (el pedido queda sin tasa: no se sabe cuántos Bs eran).
     */
    public static function rateOff(?float $page, ?float $system): bool
    {
        if ($system === null) {
            return false;
        }
        if ($system <= 0) {
            return true;
        }

        return $page !== null && abs(self::rateGap($page, $system)) > self::RATE_GAP_MAX_PCT;
    }

    /** `.223`: el aviso del pago con la tasa que se alejó: las dos tasas y cuántos Bs serían con la del sistema (null si no se aleja). */
    public static function rateIssue(?float $page, ?float $system, float $usd): ?string
    {
        if (!self::rateOff($page, $system)) {
            return null;
        }
        if ($page === null) {
            return 'Revisar pago: el sistema no tenía la tasa Binance del día y la tienda no mandó la suya, así que no se pudo comparar ni saber cuántos Bs tenía que pagar. Revisa el pago antes de confirmarlo.';
        }
        $shop = 'Bs ' . number_format($page, 2, ',', '.');
        if ($system <= 0) {
            return "Revisar pago: el sistema no tenía la tasa Binance del día, así que no se pudo comparar la tasa de la tienda ({$shop} por dólar). Revisa el pago antes de confirmarlo.";
        }
        $gap = self::rateGap($page, $system);
        $pct = str_replace(',0', '', number_format(abs($gap), 1, ',', '.'));

        return "Revisar pago: el cliente pagó con la tasa de la tienda ({$shop} por dólar), un {$pct} % " . ($gap > 0 ? 'encima' : 'debajo')
            . ' de la Binance del sistema (Bs ' . number_format($system, 2, ',', '.') . '). Con la del sistema serían ' . self::bsText(self::bs($usd, $system))
            . ', no ' . self::bsText(self::bs($usd, $page)) . '. Revisa el pago antes de confirmarlo.';
    }

    /**
     * `.223`: «La tasa de hoy» en «Formulario de la tienda»: la última tasa que mandó la landing ({rate, at}, o null) al lado
     * de la Binance del sistema. Si la landing manda 0, el formulario usa la del sistema: no se compara. Sin la del sistema,
     * off siempre (cada pago por adelantado queda en «Revisar», mande lo que mande la landing).
     *
     * @param ?array{rate: float, at: string} $page
     * @return array{page: ?float, page_at: ?string, system: float, gap_pct: ?float, off: bool, max_pct: int}
     */
    public static function rateCheck(?array $page, float $system): array
    {
        $rate = is_numeric($page['rate'] ?? null) ? (float) $page['rate'] : null;
        $compared = $rate !== null && $rate > 0;

        return ['page' => $rate, 'page_at' => $rate !== null ? ($page['at'] ?? null) : null, 'system' => $system,
            'gap_pct' => $compared ? self::rateGap($rate, $system) : null, 'off' => $system <= 0 || ($compared && self::rateOff($rate, $system)),
            'max_pct' => self::RATE_GAP_MAX_PCT];
    }

    /**
     * Las ofertas de un producto, listas para el formulario: las activas en su orden, con su total en dólares y en Bs, lo que
     * ahorra y una sola marcada (la que el dueño marcó o, si no, la de 1 unidad). Sin ofertas, una: 1 unidad al precio.
     *
     * @param list<array{id: int, units: int, discount_pct: float, title: ?string, badge: ?string, is_default: bool, is_active: bool}> $offers
     * @return list<array{id: ?int, units: int, title: string, badge: ?string, is_default: bool, price_usd: float, price_bs: ?int, saving_bs: ?int}>
     */
    public static function offers(float $price, array $offers, ?float $rate, string $name, bool $calm = false): array
    {
        $list = array_values(array_filter($offers, fn ($o) => ($o['is_active'] ?? true) && (int) $o['units'] >= 1));
        if ($list === []) {
            $list = [['id' => null, 'units' => 1, 'discount_pct' => 0.0, 'title' => null, 'badge' => null, 'is_default' => true]];
        }
        $out = array_map(function ($o) use ($price, $rate, $name, $calm) {
            $usd = self::offerUsd($price, (int) $o['units'], (float) $o['discount_pct']);
            $full = round($price * (int) $o['units'], 2);

            return ['id' => $o['id'] !== null ? (int) $o['id'] : null, 'units' => (int) $o['units'],
                'title' => self::offerTitle($o['title'] ?? null, (int) $o['units'], $name, $calm),
                'badge' => trim((string) ($o['badge'] ?? '')) ?: null, 'is_default' => (bool) ($o['is_default'] ?? false), 'price_usd' => $usd,
                'price_bs' => $rate !== null ? self::bs($usd, $rate) : null,
                'saving_bs' => $rate !== null && $full > $usd ? self::bs($full, $rate) - self::bs($usd, $rate) : null];
        }, $list);
        $default = array_search(true, array_column($out, 'is_default'), true);
        if ($default === false) {
            $default = array_search(1, array_column($out, 'units'), true);
        }
        foreach ($out as $i => $o) {
            $out[$i]['is_default'] = $i === ($default === false ? 0 : $default);
        }

        return $out;
    }

    /**
     * La venta extra (dueño, 15/12/2026): la casilla como la ve el cliente, con la cuenta de las ofertas (unidades × precio ×
     * (1 − %)). Sin título, «AGREGA 1 TOALLA» y, con descuento, «… CON 20 % DE DESCUENTO». Los Bs con la tasa de su página.
     *
     * @param array{units: int, discount_pct: float, title: ?string} $e
     * @return array{units: int, title: string, price_usd: float, price_bs: ?int, saving_bs: ?int}
     */
    public static function extra(float $price, array $e, ?float $rate, string $name, bool $calm = false): array
    {
        $units = max(1, (int) $e['units']);
        $pct = min(90, max(0, (float) $e['discount_pct']));
        $usd = self::offerUsd($price, $units, $pct);
        $full = round($price * $units, 2);
        $pctText = str_replace('.', ',', rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.'));

        return ['units' => $units,
            'title' => trim((string) ($e['title'] ?? '')) ?: ($calm ? "Agrega {$units} {$name}" . ($pct > 0 ? " con {$pctText} % de descuento" : '')
                : "AGREGA {$units} {$name}" . ($pct > 0 ? " CON {$pctText} % DE DESCUENTO" : '')),
            'price_usd' => $usd, 'price_bs' => $rate !== null ? self::bs($usd, $rate) : null,
            'saving_bs' => $rate !== null && $full > $usd ? self::bs($full, $rate) - self::bs($usd, $rate) : null];
    }

    /**
     * La venta extra: si lo que el cliente vio (sus unidades y su precio en dólares, que manda la página) es lo de hoy. El dueño
     * pudo cambiarle las unidades, el % o el precio mientras llenaba. Al centavo; un dato que la página no manda no se compara.
     */
    public static function sameExtra(mixed $seenUnits, mixed $seenUsd, int $units, float $usd): bool
    {
        if ($seenUnits !== null && $seenUnits !== '' && (int) $seenUnits !== $units) {
            return false;
        }

        return $seenUsd === null || $seenUsd === '' || abs(round((float) $seenUsd, 2) - round($usd, 2)) < 0.005;
    }

    /**
     * La venta extra nunca por debajo de lo que costó (NEGOCIO.md, principios 1 y 14): cuánto se pierde por unidad con ese
     * descuento contra el costo de su última compra, al centavo; null si no se pierde (igual al costo no es perder).
     */
    public static function extraLoss(float $price, float $pct, float $cost): ?float
    {
        $loss = round($cost - self::offerUsd($price, 1, $pct), 2);

        return $loss > 0 ? $loss : null;
    }

    /**
     * Dónde se paga al recibir este producto: las ciudades con una agencia activa (o un centro logístico activo), salvo donde
     * el dueño lo marcó como no disponible.
     *
     * @param list<array{id: int, name: string}> $cities
     * @param list<int> $withAgency ciudades con una agencia activa en city_agency
     * @param list<int> $withCenter ciudades con un centro logístico activo
     * @param list<int> $unavailable ciudades donde este producto no se vende
     * @return list<array{id: int, name: string}>
     */
    public static function codCities(array $cities, array $withAgency, array $withCenter, array $unavailable): array
    {
        $ok = array_flip(array_map('intval', [...$withAgency, ...$withCenter]));
        $no = array_flip(array_map('intval', $unavailable));
        $out = array_values(array_filter($cities, fn ($c) => isset($ok[(int) $c['id']]) && !isset($no[(int) $c['id']])));
        usort($out, fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']));

        return array_map(fn ($c) => ['id' => (int) $c['id'], 'name' => (string) $c['name']], $out);
    }

    /**
     * `.172` (dueño, 2026-11-21: "no debería ofrecer si no hay stock"): cuánto puede entregar cada ciudad (PHP puro). Una
     * orden la entrega un solo almacén, así que vale el que más tiene: del producto ('all') y de cada talla (el menor entre el
     * producto y la talla en ese almacén, la misma regla de StockCheck).
     *
     * @param array<int, list<int>> $warehousesByCity city_id => sus almacenes
     * @param array<int, int> $productStock almacén => stock útil del producto
     * @param array<int, array<int, int>> $variantStock almacén => [talla => stock útil]
     * @param list<int> $variantIds las tallas activas del producto
     * @return array<int, array{all: int, sizes: array<int, int>}>
     */
    public static function stockByCity(array $warehousesByCity, array $productStock, array $variantStock, array $variantIds): array
    {
        $out = [];
        foreach ($warehousesByCity as $cityId => $warehouses) {
            $all = 0;
            $sizes = array_fill_keys($variantIds, 0);
            foreach ($warehouses as $w) {
                $p = (int) ($productStock[$w] ?? 0);
                $all = max($all, $p);
                foreach ($variantIds as $v) {
                    $sizes[$v] = max($sizes[$v], min($p, (int) ($variantStock[$w][$v] ?? 0)));
                }
            }
            $out[(int) $cityId] = ['all' => $all, 'sizes' => $sizes];
        }

        return $out;
    }

    /**
     * `.172`: si esa ciudad puede entregar esas piezas: de esa talla; sin talla elegida, de alguna; sin tallas, del producto.
     *
     * @param ?array{all: int, sizes: array<int, int>} $stock
     */
    public static function canDeliver(?array $stock, int $units, ?int $variantId = null): bool
    {
        return $stock !== null && self::unitsOf($stock, $variantId) >= $units;
    }

    /** Cuántas puede entregar: de esa talla; sin talla elegida, de la que más tenga; sin tallas, del producto. */
    private static function unitsOf(array $stock, ?int $variantId): int
    {
        if ($variantId !== null) {
            return (int) ($stock['sizes'][$variantId] ?? 0);
        }

        return (int) ($stock['sizes'] === [] ? $stock['all'] : max(0, ...array_values($stock['sizes'])));
    }

    /** Nunca «Agotado»: cómo le llega el pedido al cliente (deliveryMode). */
    public const MODE_HOME = 'home';

    public const MODE_COURIER = 'courier';

    public const MODE_HOME_NO_STOCK = 'home_no_stock';

    public const MODE_NONE = 'none';

    /**
     * Nunca «Agotado» (dueño, 22/12/2026), la regla entera, en PHP puro: cómo le llega y de qué ciudad sale.
     *  - En una ciudad con delivery ($cityId): si ahí alcanza, a domicilio (home). Si no, y alcanza en una ciudad que manda
     *    encomiendas, encomienda pagada antes desde ella (courier). Si no alcanza en ninguna que le sirva, a domicilio y solo al
     *    recibir: el pedido entra a «Sin Stock» (home_no_stock).
     *  - En el resto del país ($cityId null): encomienda si alguna alcanza; si no, no se ofrece (none).
     *
     * @param array<int, ?array{all: int, sizes: array<int, int>}> $stock ciudad => lo que puede entregar
     * @param list<int> $origins las ciudades que mandan encomiendas, la de siempre primero (vacío = encomiendas apagadas)
     * @param ?array<int, ?array{all: int, sizes: array<int, int>}> $withExtra con la venta extra marcada: ciudad => lo del principal en los
     *        almacenes que también la tienen (sin las ciudades donde no se vende)
     * @return array{mode: string, city: ?int}
     */
    public static function deliveryMode(?int $cityId, int $units, ?int $variantId, array $stock, array $origins, ?array $withExtra = null): array
    {
        if ($cityId !== null && self::canDeliver($stock[$cityId] ?? null, $units, $variantId)) {
            return ['mode' => self::MODE_HOME, 'city' => $cityId];
        }
        $origin = self::bestOrigin($origins, $units, $variantId, $stock, $withExtra);
        if ($origin !== null) {
            return ['mode' => self::MODE_COURIER, 'city' => $origin];
        }

        return $cityId !== null ? ['mode' => self::MODE_HOME_NO_STOCK, 'city' => $cityId] : ['mode' => self::MODE_NONE, 'city' => null];
    }

    /**
     * Nunca «Agotado»: de qué ciudad sale una encomienda (dueño, 22/12/2026: «primero la ciudad de siempre; si no hay, la que
     * tenga más»; si empatan, la primera de la lista), o null si ninguna alcanza. Con la venta extra marcada, primero las que
     * tienen las dos cosas en un mismo almacén, con ese mismo orden. Los parámetros, como en deliveryMode.
     */
    public static function bestOrigin(array $origins, int $units, ?int $variantId, array $stock, ?array $withExtra = null): ?int
    {
        foreach ($withExtra !== null ? [$withExtra, $stock] : [$stock] as $from) {
            $best = null;
            foreach (array_values($origins) as $i => $id) {
                if (!self::canDeliver($from[$id] ?? null, $units, $variantId)) {
                    continue;
                }
                if ($i === 0) {
                    return (int) $id;
                }
                if ($best === null || self::unitsOf($from[$id], $variantId) > self::unitsOf($from[$best], $variantId)) {
                    $best = (int) $id;
                }
            }
            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    /**
     * Nunca «Agotado»: lo que la página sabe de las encomiendas cuando pueden salir de varias ciudades: lo más que tiene
     * alguna, del producto y de cada talla. Como el servidor elige la ciudad, eso basta para saber si alguna alcanza.
     *
     * @param list<?array{all: int, sizes: array<int, int>}> $stocks
     * @return array{all: int, sizes: array<int, int>}
     */
    public static function mostStock(array $stocks): array
    {
        $out = ['all' => 0, 'sizes' => []];
        foreach (array_filter($stocks) as $s) {
            $out['all'] = max($out['all'], (int) $s['all']);
            foreach ($s['sizes'] as $v => $n) {
                $out['sizes'][$v] = max($out['sizes'][$v] ?? 0, (int) $n);
            }
        }

        return $out;
    }

    /** Los estados de Venezuela, como los escriben la página y la lista de oficinas de MRW y Zoom. */
    public const STATES = ['Amazonas', 'Anzoátegui', 'Apure', 'Aragua', 'Barinas', 'Bolívar', 'Carabobo', 'Cojedes', 'Delta Amacuro', 'Distrito Capital',
        'Falcón', 'Guárico', 'La Guaira', 'Lara', 'Mérida', 'Miranda', 'Monagas', 'Nueva Esparta', 'Portuguesa', 'Sucre', 'Táchira', 'Trujillo',
        'Yaracuy', 'Zulia'];

    /** Las capitales y las ciudades grandes, con su estado (sin acentos). San Antonio, Santa Rita y otras que se repiten no van. */
    private const CITY_STATES = [
        'caracas' => 'Distrito Capital', 'gran caracas' => 'Distrito Capital', 'puerto ayacucho' => 'Amazonas',
        'barcelona' => 'Anzoátegui', 'puerto la cruz' => 'Anzoátegui', 'lecheria' => 'Anzoátegui', 'lecherias' => 'Anzoátegui', 'el tigre' => 'Anzoátegui',
        'anaco' => 'Anzoátegui', 'guanta' => 'Anzoátegui', 'san fernando de apure' => 'Apure', 'san fernando' => 'Apure', 'guasdualito' => 'Apure', 'maracay' => 'Aragua',
        'turmero' => 'Aragua', 'cagua' => 'Aragua', 'la victoria' => 'Aragua', 'villa de cura' => 'Aragua', 'el limon' => 'Aragua', 'barinitas' => 'Barinas',
        'ciudad bolivar' => 'Bolívar', 'ciudad guayana' => 'Bolívar', 'puerto ordaz' => 'Bolívar', 'san felix' => 'Bolívar', 'upata' => 'Bolívar',
        'valencia' => 'Carabobo', 'puerto cabello' => 'Carabobo', 'guacara' => 'Carabobo', 'naguanagua' => 'Carabobo', 'san diego' => 'Carabobo', 'mariara' => 'Carabobo',
        'tocuyito' => 'Carabobo', 'moron' => 'Carabobo', 'san carlos' => 'Cojedes', 'tinaquillo' => 'Cojedes', 'tucupita' => 'Delta Amacuro', 'coro' => 'Falcón',
        'santa ana de coro' => 'Falcón', 'punto fijo' => 'Falcón', 'san juan de los morros' => 'Guárico', 'calabozo' => 'Guárico', 'valle de la pascua' => 'Guárico',
        'zaraza' => 'Guárico', 'vargas' => 'La Guaira', 'maiquetia' => 'La Guaira', 'catia la mar' => 'La Guaira', 'barquisimeto' => 'Lara', 'cabudare' => 'Lara',
        'carora' => 'Lara', 'el tocuyo' => 'Lara', 'quibor' => 'Lara', 'el vigia' => 'Mérida', 'tovar' => 'Mérida', 'ejido' => 'Mérida', 'los teques' => 'Miranda',
        'guarenas' => 'Miranda', 'guatire' => 'Miranda', 'charallave' => 'Miranda', 'cua' => 'Miranda', 'ocumare del tuy' => 'Miranda', 'santa teresa del tuy' => 'Miranda',
        'valles del tuy' => 'Miranda', 'altos mirandinos' => 'Miranda', 'san antonio de los altos' => 'Miranda', 'higuerote' => 'Miranda', 'petare' => 'Miranda',
        'chacao' => 'Miranda', 'baruta' => 'Miranda', 'maturin' => 'Monagas', 'punta de mata' => 'Monagas', 'la asuncion' => 'Nueva Esparta', 'porlamar' => 'Nueva Esparta',
        'pampatar' => 'Nueva Esparta', 'margarita' => 'Nueva Esparta', 'isla de margarita' => 'Nueva Esparta', 'guanare' => 'Portuguesa', 'acarigua' => 'Portuguesa',
        'araure' => 'Portuguesa', 'acarigua araure' => 'Portuguesa', 'cumana' => 'Sucre', 'carupano' => 'Sucre', 'san cristobal' => 'Táchira', 'tariba' => 'Táchira',
        'san antonio del tachira' => 'Táchira', 'rubio' => 'Táchira', 'valera' => 'Trujillo', 'bocono' => 'Trujillo', 'san felipe' => 'Yaracuy', 'yaritagua' => 'Yaracuy',
        'chivacoa' => 'Yaracuy', 'maracaibo' => 'Zulia', 'cabimas' => 'Zulia', 'ciudad ojeda' => 'Zulia', 'san francisco' => 'Zulia', 'machiques' => 'Zulia',
    ];

    /**
     * Nunca «Agotado»: el estado de Venezuela de una ciudad con delivery (la encomienda se retira en una oficina de su estado), sin
     * mirar acentos, mayúsculas ni un «Estado» o «Edo.» delante. null si no se reconoce: la página se lo pregunta.
     */
    public static function stateOf(?string $name): ?string
    {
        $plain = fn (string $v) => trim((string) preg_replace('/[^a-z]+/', ' ', strtr(mb_strtolower($v),
            ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n'])));
        $key = (string) preg_replace('/^(estado|edo) /', '', $plain((string) $name));
        foreach (self::STATES as $state) {
            if ($plain($state) === $key) {
                return $state;
            }
        }

        return self::CITY_STATES[$key] ?? null;
    }

    /** `.172`: lo que ve la página: hasta la oferta más grande (alcanza o no; no dice cuánto stock hay). */
    public static function stockShown(array $stock, int $cap): array
    {
        return ['all' => min($stock['all'], $cap), 'sizes' => (object) array_map(fn ($n) => min($n, $cap), $stock['sizes'])];
    }

    /** Si un pedido anterior del mismo teléfono y producto es el mismo pedido (un doble toque o un reenvío). */
    public static function samePedido(string $before, string $now): bool
    {
        return strtotime($now) - strtotime($before) <= self::SAME_ORDER_MINUTES * 60;
    }

    public static function orderName(int $n): string
    {
        return "WEB-{$n}";
    }

    public static function orderId(int $n): int
    {
        return self::ORDER_ID_BASE + $n;
    }

    public static function eventId(int $n): string
    {
        return "nuv-web-{$n}";
    }

    /** El Content ID del catálogo de Meta, con el formato que tenía en Releasit ("shopify_VE_7558816…_4521…"). */
    public static function contentId(string $format, string $region, string $productId, ?string $variantId): string
    {
        return match ($format) {
            'product' => $productId,
            'variant' => (string) ($variantId ?: $productId),
            default => 'shopify_' . strtoupper($region) . "_{$productId}" . ($variantId ? "_{$variantId}" : ''),
        };
    }

    /**
     * El mensaje que el cliente manda por WhatsApp después de pedir, con los códigos de Releasit: {first_name}, {last_name},
     * {order_id}, {order_number}, {order_total}, {product_title}, {product_quantity}, {products_summary_with_quantity},
     * {phone}, {address}, {address2}, {province}. Lo que no se conoce queda vacío.
     *
     * @param array<string, string> $vars
     */
    public static function whatsappMessage(string $template, array $vars): string
    {
        $text = preg_replace_callback('/\{([a-z0-9_]+)\}/', fn ($m) => (string) ($vars[$m[1]] ?? ''), $template);

        // .168: "…7:00 p. m.. El lunes": el punto de la abreviatura cierra la oración
        return trim(preg_replace('/(?<!\.)\.\.(?!\.)/u', '.', $text));
    }

    /**
     * `.181`: las variables de una plantilla, en el orden de {{1}}, {{2}}… Meta no manda una plantilla con una variable vacía
     * ni con saltos de línea en ella. El horario va sin su punto final ("…7:00 p. m" + "."), y cuándo abrimos, en minúscula
     * ("validará tu pago mañana a partir de las 8:00 a. m.").
     *
     * @param array<string, string> $vars los de StorefrontOrders::vars
     * @param array{text?: string, when?: string} $hours los de StorefrontCatalog::hours
     * @return list<string>
     */
    public static function templateParams(string $key, array $vars, array $hours = []): array
    {
        $clean = fn ($v, string $empty) => trim((string) preg_replace('/\s+/u', ' ', (string) $v)) ?: $empty;
        $first = [$clean($vars['first_name'] ?? '', 'cliente'), $clean($vars['order_id'] ?? '', 'tu pedido')];
        $when = $clean($hours['when'] ?? '', 'Apenas abramos');

        return match ($key) {
            'ack' => [...$first, rtrim($clean($hours['text'] ?? '', 'en horario de oficina'), '.'), mb_strtolower(mb_substr($when, 0, 1)) . mb_substr($when, 1)],
            'confirm_courier', 'advisor' => [...$first, $clean($vars['courier'] ?? '', 'encomienda')],
            default => $first,
        };
    }

    /** `.181`: el texto que le llega con su plantilla (para el chat de la vendedora). */
    public static function templateText(string $key, array $params): string
    {
        return preg_replace_callback('/\{\{(\d+)\}\}/', fn ($m) => (string) ($params[(int) $m[1] - 1] ?? ''), self::TEMPLATES[$key]['text']);
    }

    /** "https://wa.me/584221792891?text=…". */
    public static function waLink(string $number, string $message): ?string
    {
        $d = self::waDigits($number);

        return $d === '' ? null : "https://wa.me/{$d}?text=" . rawurlencode($message);
    }

    /** El origen del pedido con la forma de uno de Shopify, para guardarlo igual (OrderSources: anuncio, landing, utm). */
    public static function sourcePayload(?string $landing, ?string $referrer, ?string $page): array
    {
        return ['landing_site' => $landing ?: $page, 'referring_site' => $referrer, 'source_name' => 'nuviora_form'];
    }

    /** Los productos con «Profesional», limpios (lo que no se entiende, fuera). @return array<int, string> */
    public static function styles(mixed $raw): array
    {
        return array_filter(is_array($raw) ? $raw : [], fn ($v, $k) => $v === 'pro' && (int) $k > 0, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Los textos propios que se guardan: sin los iguales a los de siempre (salvo uno de «Profesional» que tapa el que tomaría de
     * PRO_FROM) y con los OPTIONAL_TEXTS que dejó vacíos a propósito.
     */
    public static function ownTexts(array $texts): array
    {
        $texts = array_map(fn ($v) => is_string($v) ? $v : '', array_intersect_key($texts, self::TEXTS));
        $own = array_filter($texts, fn ($v, $k) => trim($v) !== '' && $v !== self::TEXTS[$k], ARRAY_FILTER_USE_BOTH);

        return array_filter($texts, fn ($v, $k) => isset($own[$k])
            || (trim($v) === '' ? in_array($k, self::OPTIONAL_TEXTS, true) && self::TEXTS[$k] !== '' : isset($own[self::PRO_FROM[$k] ?? ''])), ARRAY_FILTER_USE_BOTH);
    }

    /** Los textos del formulario de un producto: los suyos sobre los de siempre (lo vacío vuelve al de siempre, salvo OPTIONAL_TEXTS). */
    public static function texts(?array $own): array
    {
        $out = self::TEXTS;
        foreach ((array) $own as $k => $v) {
            if (array_key_exists($k, self::TEXTS) && is_string($v) && (trim($v) !== '' || in_array($k, self::OPTIONAL_TEXTS, true))) {
                $out[$k] = mb_substr(trim($v), 0, 300);
            }
        }
        foreach (self::PRO_FROM as $pro => $classic) {
            if ($out[$pro] === self::TEXTS[$pro] && !isset($own[$pro]) && $out[$classic] !== self::TEXTS[$classic]) {
                $out[$pro] = $out[$classic];
            }
        }

        return $out;
    }

    /** Los colores de un producto: los suyos (solo #RGB o #RRGGBB) sobre los de siempre. */
    public static function colors(?array $own): array
    {
        $out = self::COLORS;
        foreach ((array) $own as $k => $v) {
            if (array_key_exists($k, self::COLORS) && is_string($v) && preg_match('/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/', trim($v))) {
                $out[$k] = strtoupper(trim($v));
            }
        }

        return $out;
    }

    /** Una letra de Google o la de la página (null). Solo letras, números y espacios: va dentro de un CSS. */
    public static function font(?string $font): ?string
    {
        $f = trim((string) $font);

        return $f !== '' && preg_match('/^[A-Za-z0-9 ]{2,60}$/', $f) ? $f : null;
    }

    /** El CSS del dueño, sin lo que podría salirse de su <style>. */
    public static function css(?string $css): string
    {
        return mb_substr(str_ireplace(['</style', '<script', '</script'], '', (string) $css), 0, 20000);
    }

    /** El formulario sin terminar (5B): un momento guardado en los ajustes, «AAAA-MM-DD HH:MM:SS»; lo demás → null. */
    public static function moment(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) ? $v : null;
    }

    /** El formulario sin terminar: el código para volver, 10 letras y números al azar (imposible de adivinar). */
    public static function draftCode(): string
    {
        $chars = self::DRAFT_CODE_CHARS;
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $out;
    }

    /**
     * El formulario sin terminar: adónde lleva «Terminar mi pedido». A la página donde se fue (si no se sabe, la de su primera
     * visita), solo si es de «Direcciones de tu tienda» (nunca a otra página: si la suya no lo es, la de su primera visita, y si
     * tampoco, null). Si esa página no trae las marcas del anuncio (utm_… o fbclid), le pone las de su primera visita: así el
     * pedido sigue con su campaña. Sin lo que traía después de # y con el código después de # (lo que va después de # no
     * viaja al servidor de la tienda). Sin código, sin #.
     *
     * @param list<string> $origins los orígenes permitidos ("https://mitienda.com")
     */
    public static function backUrl(?string $page, ?string $landing, ?string $code, array $origins): ?string
    {
        $allowed = function (?string $url) use ($origins): ?array {
            $url = trim((string) $url);
            $p = $url !== '' ? parse_url($url) : false;
            if (!is_array($p) || !isset($p['scheme'], $p['host']) || !preg_match('#^https?://#i', $url)) {
                return null;
            }
            $origin = self::origin($url);

            return $origin !== null && in_array($origin, $origins, true) ? $p + ['origin' => $origin] : null;
        };
        $base = $allowed($page) ?? $allowed($landing);
        if ($base === null) {
            return null;
        }
        // las marcas del anuncio, tal como vinieron (sin volver a escribirlas)
        $marks = fn (string $query) => array_values(array_filter(explode('&', $query), function (string $pair) {
            $key = strtolower(urldecode(explode('=', $pair, 2)[0]));

            return str_starts_with($key, 'utm_') || $key === 'fbclid';
        }));
        $q = (string) ($base['query'] ?? '');
        if ($marks($q) === []) {
            $fromAd = $marks((string) (parse_url((string) $landing, PHP_URL_QUERY) ?? ''));
            $q = implode('&', array_filter([$q, ...$fromAd], fn ($x) => $x !== ''));
        }

        return $base['origin'] . ($base['path'] ?? '') . ($q !== '' ? "?{$q}" : '') . ($code !== null && $code !== '' ? "#nvf={$code}" : '');
    }

    /**
     * El formulario sin terminar, al borrar sus datos (a los 7 días): de una dirección quedan la página y las marcas de la
     * campaña (utm_…, campaign_id, adset_id y ad_id), para los números. Se va todo lo demás: el fbclid (el mismo clic de Meta
     * que la cookie fbc, que también se borra), cualquier otro dato y lo que iba después de #. Lo que no es una dirección → null.
     */
    public static function campaignOnly(?string $url): ?string
    {
        $url = trim((string) $url);
        $p = $url !== '' ? parse_url($url) : false;
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || !preg_match('#^https?://#i', $url)) {
            return null;
        }
        $keep = array_values(array_filter(explode('&', (string) ($p['query'] ?? '')), function (string $pair) {
            $key = strtolower(urldecode(explode('=', $pair, 2)[0]));

            return str_starts_with($key, 'utm_') || in_array($key, ['campaign_id', 'adset_id', 'ad_id'], true);
        }));

        return strtolower($p['scheme']) . '://' . $p['host'] . (isset($p['port']) ? ':' . (int) $p['port'] : '') . ($p['path'] ?? '')
            . ($keep !== [] ? '?' . implode('&', $keep) : '');
    }

    /** La firma del momento en que se dibujó el formulario (para saber que no lo mandó un robot al instante). */
    public static function sign(int $ts, string $key): string
    {
        return substr(hash_hmac('sha256', "nvf|{$ts}", $key), 0, 32);
    }

    /** El WhatsApp de la tienda con su código de país: "0422-1792891" → "+584221792891". */
    private static function waNumber(string $n): string
    {
        $d = self::waDigits($n);
        if (strlen($d) === 11 && $d[0] === '0') {
            $d = '58' . substr($d, 1);
        }

        return $d !== '' ? "+{$d}" : '';
    }

    private static function waDigits(string $n): string
    {
        return preg_replace('/\D+/', '', $n);
    }
}

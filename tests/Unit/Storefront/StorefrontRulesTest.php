<?php

use App\Services\Orders\OrderSourceRules;
use App\Services\Storefront\StorefrontKpis;
use App\Services\Storefront\StorefrontOrders;
use App\Services\Storefront\StorefrontRules;

// .164 (dueño, 2026-11-19): nuestro formulario de pedido en la landing, igual al de Releasit (pago al recibir), con los
// precios en Bs con su tasa de Shopify y lo que mandaba Releasit a Meta y a WhatsApp.

describe('.164: el formulario de la tienda', function () {
    it('el WhatsApp del cliente queda como los de Shopify: +58 y un celular', function () {
        foreach (['0414-123.45.67', '+58 414 1234567', '584141234567', '4141234567', '00584141234567', '(0414) 1234567'] as $raw) {
            expect(StorefrontRules::phone($raw))->toBe('+584141234567');
        }
        foreach (['0412', '0416', '0422', '0424', '0426'] as $p) {
            expect(StorefrontRules::phone("{$p}5551234"))->toBe('+58' . substr($p, 1) . '5551234');
        }
        // un fijo, uno corto o letras no son un WhatsApp
        expect(StorefrontRules::phone('0212-5551234'))->toBeNull()
            ->and(StorefrontRules::phone('0414123'))->toBeNull()
            ->and(StorefrontRules::phone('hola'))->toBeNull()
            ->and(StorefrontRules::last10('+584141234567'))->toBe('4141234567')
            ->and(StorefrontRules::splitName('  María José   Pérez '))->toBe(['María', 'José   Pérez']);
    });

    it('las ofertas como las de Releasit: Solo Brillo a $33 da $66,33 y $49,50', function () {
        expect(StorefrontRules::offerUsd(33, 3, 33))->toBe(66.33)
            ->and(StorefrontRules::offerUsd(33, 2, 25))->toBe(49.5)
            ->and(StorefrontRules::offerUsd(33, 1, 0))->toBe(33.0);
        $offers = StorefrontRules::offers(33.0, [
            ['id' => 1, 'units' => 3, 'discount_pct' => 33, 'title' => 'LLEVA 3 GALONES CON 33% DE DESCUENTO', 'badge' => '🎁 EL DESCUENTO MÁXIMO', 'is_default' => false, 'is_active' => true],
            ['id' => 2, 'units' => 2, 'discount_pct' => 25, 'title' => 'LLEVA 2 GALONES CON 25% DE DESCUENTO', 'badge' => '🏆 LA OPCIÓN FAVORITA', 'is_default' => false, 'is_active' => true],
            ['id' => 3, 'units' => 1, 'discount_pct' => 0, 'title' => 'LLEVA 1 GALÓN', 'badge' => null, 'is_default' => false, 'is_active' => true],
            ['id' => 4, 'units' => 5, 'discount_pct' => 40, 'title' => 'APAGADA', 'badge' => null, 'is_default' => false, 'is_active' => false],
        ], 250.0, 'SOLO BRILLO');

        // la apagada no sale; sin una marcada por el dueño, sale marcada la de 1 unidad
        expect(array_column($offers, 'id'))->toBe([1, 2, 3])
            ->and(array_column($offers, 'is_default'))->toBe([false, false, true])
            ->and($offers[0]['price_bs'])->toBe(16583)
            ->and($offers[0]['saving_bs'])->toBe(24750 - 16583)
            ->and($offers[2]['saving_bs'])->toBeNull();
        // sin ofertas: 1 unidad al precio, marcada; sin tasa, sin Bs
        $one = StorefrontRules::offers(33.0, [], null, 'SOLO BRILLO');
        expect($one)->toHaveCount(1)->and($one[0]['title'])->toBe('LLEVA 1 SOLO BRILLO')->and($one[0]['is_default'])->toBeTrue()->and($one[0]['price_bs'])->toBeNull();
    });

    it('los bolívares como los muestra su landing: dólares × su tasa, redondeado y con punto de miles', function () {
        expect(StorefrontRules::bs(33, 254.37))->toBe(8394)
            ->and(StorefrontRules::bsText(8394))->toBe('Bs 8.394')
            ->and(StorefrontRules::bsText(1234567))->toBe('Bs 1.234.567')
            // la de su página manda; si no llega bien (0 o vacío), la del sistema
            ->and(StorefrontRules::rate('254.37', 240.0))->toBe(254.37)
            ->and(StorefrontRules::rate('0', 240.0))->toBe(240.0)
            ->and(StorefrontRules::rate('', 0.0))->toBeNull();
    });

    it('se paga al recibir donde hay una agencia o un centro logístico activo, salvo donde el producto no se vende', function () {
        $cities = [['id' => 1, 'name' => 'Distrito Capital'], ['id' => 2, 'name' => 'Carabobo'], ['id' => 3, 'name' => 'Aragua'], ['id' => 4, 'name' => 'Lara']];

        expect(StorefrontRules::codCities($cities, [1, 2], [3], [2]))->toBe([['id' => 3, 'name' => 'Aragua'], ['id' => 1, 'name' => 'Distrito Capital']])
            ->and(StorefrontRules::codCities($cities, [], [], []))->toBe([]);
    });

    it('los nombres del pedido, su número para Meta y su Content ID', function () {
        expect(StorefrontRules::orderName(12))->toBe('WEB-12')
            ->and(StorefrontRules::orderId(12))->toBe(9_000_000_000_000_012)
            ->and(StorefrontRules::eventId(12))->toBe('nuv-web-12')
            ->and(StorefrontRules::contentId('shopify', 've', '7558816', '4521'))->toBe('shopify_VE_7558816_4521')
            ->and(StorefrontRules::contentId('product', 'VE', '7558816', '4521'))->toBe('7558816')
            ->and(StorefrontRules::contentId('variant', 'VE', '7558816', null))->toBe('7558816')
            ->and(StorefrontRules::samePedido('2026-11-19 10:00:00', '2026-11-19 10:29:59'))->toBeTrue()
            ->and(StorefrontRules::samePedido('2026-11-19 10:00:00', '2026-11-19 10:30:01'))->toBeFalse();
    });

    it('el mensaje de WhatsApp del dueño con los códigos de Releasit', function () {
        $msg = StorefrontRules::whatsappMessage(StorefrontRules::WHATSAPP_MESSAGE, ['first_name' => 'María', 'order_id' => 'WEB-12']);

        expect($msg)->toBe('*Es importante enviar este mensaje* ¡Hola! Soy María y he realizado el pedido WEB-12. Deseo pagarlo al momento de recibirlo. Muchas gracias!')
            ->and(StorefrontRules::whatsappMessage('{first_name} {desconocido}', []))->toBe('')
            ->and(StorefrontRules::waLink('+58 422-179 2891', 'Hola María'))->toBe('https://wa.me/584221792891?text=Hola%20Mar%C3%ADa')
            ->and(StorefrontRules::waLink('', 'x'))->toBeNull();
    });

    it('de dónde vino el pedido se guarda como uno de Shopify (anuncio, fbclid)', function () {
        $p = OrderSourceRules::parse(StorefrontRules::sourcePayload('https://tienda.com/products/x?utm_content=120210000000001&fbclid=abc', 'https://facebook.com/', 'https://tienda.com/products/x'));

        expect($p['ad_meta_id'])->toBe('120210000000001')->and($p['has_fbclid'])->toBeTrue()->and($p['source_name'])->toBe('nuviora_form');
    });

    it('el diseño: lo del producto sobre lo de siempre, y solo lo que es seguro', function () {
        $t = StorefrontRules::texts(['title' => 'PIDE TU LEGUP', 'button' => '  ', 'otra' => 'x']);
        $c = StorefrontRules::colors(['button' => '#ff0000', 'title' => 'red', 'otra' => '#000']);

        expect($t['title'])->toBe('PIDE TU LEGUP')->and($t['button'])->toBe('CONFIRMAR PEDIDO')->and($t)->not->toHaveKey('otra')
            ->and($c['button'])->toBe('#FF0000')->and($c['title'])->toBe(StorefrontRules::COLORS['title'])
            ->and(StorefrontRules::font('Poppins'))->toBe('Poppins')->and(StorefrontRules::font("x'; } body{"))->toBeNull()
            ->and(StorefrontRules::css('.nvf{color:red}</style><script>alert(1)</script>'))->not->toContain('</style')->not->toContain('<script');
    });

    it('los ajustes: lo que no se ve bien vuelve al de siempre', function () {
        $s = StorefrontRules::settings(['enabled' => true, 'shop_id' => '3', 'product_ids' => ['5', 5, 'x'], 'express_usd' => 99, 'whatsapp_number' => '0422 179 2891',
            'allowed_origins' => ['https://tienda.com/', 'http://malo.com', 'https://x.myshopify.com'], 'pixel_id' => 'abc', 'content_region' => 've', 'daily_max' => 1]);

        expect($s['shop_id'])->toBe(3)->and($s['product_ids'])->toBe([5])->and($s['express_usd'])->toBe(50.0)
            ->and($s['whatsapp_number'])->toBe('+584221792891')
            ->and($s['allowed_origins'])->toBe(['https://tienda.com', 'https://x.myshopify.com'])
            ->and($s['pixel_id'])->toBe('')->and($s['content_region'])->toBe('VE')->and($s['daily_max'])->toBe(10)
            ->and($s['whatsapp_message'])->toBe(StorefrontRules::WHATSAPP_MESSAGE);
    });
});

describe('.164: los KPIs', function () {
    $web = fn (array $x = []) => $x + ['orders' => 100, 'visits' => 2000.0, 'meta_purchases' => 97.0, 'capi_sent' => 100, 'capi_failed' => 0, 'attributed' => 80,
        'delivered' => 50, 'closed' => 80, 'duplicates' => 2, 'express' => 25, 'fallback' => 0, 'days' => 14,
        'funnel' => ['view' => 900, 'start' => 300, 'submit' => 110, 'whatsapp' => 90], 'fields' => []];
    $base = ['orders' => 900, 'visits' => 20000.0, 'attributed' => 650, 'delivered' => 450, 'closed' => 760, 'duplicates' => 30, 'express' => 220, 'products' => 6];

    it('si conversión, Meta, anuncio identificado y efectividad salen bien, se pasa a más productos', function () use ($web, $base) {
        $r = StorefrontKpis::evaluate($web(), $base);
        $by = array_column($r['kpis'], null, 'key');

        expect($by['conversion']['value'])->toBe(5.0)->and($by['conversion']['base'])->toBe(4.5)->and($by['conversion']['state'])->toBe('ok')
            ->and($by['meta']['state'])->toBe('ok')->and($by['attribution']['state'])->toBe('ok')
            ->and($by['effectiveness']['value'])->toBe(62.5)->and($by['effectiveness']['state'])->toBe('ok')
            ->and($by['technical']['state'])->toBe('ok')
            ->and($r['verdict']['key'])->toBe('go');
    });

    it('con la conversión más de 10 % por debajo, se revisa el embudo; con pocos pedidos, se sigue midiendo', function () use ($web, $base) {
        expect(StorefrontKpis::evaluate($web(['orders' => 70, 'visits' => 2000.0]), $base)['verdict']['key'])->toBe('review')
            ->and(StorefrontKpis::evaluate($web(['orders' => 12, 'days' => 3, 'visits' => 200.0]), $base)['verdict']['key'])->toBe('measuring')
            ->and(StorefrontKpis::evaluate($web(['orders' => 0]), $base)['verdict']['key'])->toBe('empty')
            ->and(array_column(StorefrontKpis::evaluate($web(['fallback' => 1]), $base)['kpis'], 'state', 'key')['technical'])->toBe('bad');
    });

    it('.223: «Técnico» cuenta también los «pedido hecho» que no llegaron a la API de Meta', function () use ($web, $base) {
        $technical = array_column(StorefrontKpis::evaluate($web(['placed_failed' => 2]), $base)['kpis'], null, 'key')['technical'];

        expect($technical['value'])->toBe(2.0)
            ->and($technical['state'])->toBe('bad')
            ->and($technical['note'])->toContain('«Pedido hecho» que no llegó a la API de Meta: 2');
    });
});

// .168 (dueño, 2026-11-21): el pago anticipado, las encomiendas, el horario para el cliente y el Purchase al entregar.
describe('.168: pago anticipado, encomiendas y Purchase al entregar', function () {
    it('la cédula de quien retira queda limpia (V o E y los números); algo raro no vale', function () {
        expect(StorefrontRules::idNumber('v 12.345.678'))->toBe('V-12345678')
            ->and(StorefrontRules::idNumber('12345678'))->toBe('V-12345678')
            ->and(StorefrontRules::idNumber('E-8.123.456'))->toBe('E-8123456')
            ->and(StorefrontRules::idNumber('J-1'))->toBeNull()
            ->and(StorefrontRules::idNumber('12345'))->toBeNull()
            ->and(StorefrontRules::idNumber(null))->toBeNull();
    });

    it('una campaña marcada manda el Purchase al entregar desde su día; al desmarcarla, los pedidos nuevos vuelven a "al pedir"', function () {
        $ranges = [['campaign' => '111', 'from' => '2026-11-21', 'to' => null], ['campaign' => '222', 'from' => '2026-11-10', 'to' => '2026-11-20']];

        expect(StorefrontRules::purchaseMode('111', $ranges, '2026-11-21'))->toBe('delivery')
            ->and(StorefrontRules::purchaseMode('111', $ranges, '2026-11-20'))->toBe('order')
            ->and(StorefrontRules::purchaseMode('222', $ranges, '2026-11-15'))->toBe('order') // ya desmarcada
            ->and(StorefrontRules::purchaseMode(null, $ranges, '2026-11-21'))->toBe('order')
            // el sistema la mide con el "pedido hecho" en todos sus días marcados (el último incluido)
            ->and(StorefrontRules::markedOn('222', '2026-11-20', $ranges))->toBeTrue()
            ->and(StorefrontRules::markedOn('222', '2026-11-21', $ranges))->toBeFalse()
            ->and(StorefrontRules::markedOn('111', '2026-11-30', $ranges))->toBeTrue();
    });

    it('el Purchase sale al pedir salvo en una campaña "al entregar" sin pago adelantado', function () {
        expect(StorefrontRules::purchaseNow('order', 'cod'))->toBeTrue()
            ->and(StorefrontRules::purchaseNow('delivery', 'cod'))->toBeFalse()
            ->and(StorefrontRules::purchaseNow('delivery', 'asesora'))->toBeFalse()
            ->and(StorefrontRules::purchaseNow('delivery', 'pago_movil'))->toBeTrue()
            ->and(StorefrontRules::placedEventId(12))->toBe('nuv-pedido-12');
    });

    it('al entregar, la hora del pedido si fue hace 6 días o menos (Meta acepta 7); si no, la de ahora', function () {
        $t = 1_800_000_000;

        expect(StorefrontRules::deliveredTime($t, $t + 2 * 86400))->toBe($t)
            ->and(StorefrontRules::deliveredTime($t, $t + 6 * 86400))->toBe($t)
            ->and(StorefrontRules::deliveredTime($t, $t + 6 * 86400 + 1))->toBe($t + 6 * 86400 + 1);
    });

    it('"ya confirmamos tu pago" sale entre 5 y 15 minutos después', function () {
        expect(StorefrontRules::confirmDue(1000, 0.0))->toBe(1300)
            ->and(StorefrontRules::confirmDue(1000, 1.0))->toBe(1900)
            ->and(StorefrontRules::confirmDue(1000, 0.5))->toBe(1600);
    });

    it('el horario para el cliente, como lo diría una persona', function () {
        expect(StorefrontRules::hoursText('08:00:00', '19:00:00', [1, 2, 3, 4, 5, 6]))->toBe('de lunes a sábado, de 8:00 a. m. a 7:00 p. m.')
            ->and(StorefrontRules::hoursText('09:00', '18:30', [1, 2, 3, 4, 5]))->toBe('de lunes a viernes, de 9:00 a. m. a 6:30 p. m.')
            ->and(StorefrontRules::hoursText('09:00', '18:00', [1, 3, 6]))->toBe('los lunes, los miércoles y los sábados, de 9:00 a. m. a 6:00 p. m.')
            ->and(StorefrontRules::hoursText('09:00', '18:00', null))->toBe('de lunes a domingo, de 9:00 a. m. a 6:00 p. m.')
            ->and(StorefrontRules::hoursText(null, '18:00', null))->toBeNull()
            ->and(StorefrontRules::niceHour('12:15'))->toBe('12:15 p. m.')
            ->and(StorefrontRules::niceHour('00:30'))->toBe('12:30 a. m.');
    });

    it('cuándo vuelve a atender: hoy, mañana o el lunes (el domingo no se trabaja)', function () {
        $days = [1, 2, 3, 4, 5, 6];
        $at = fn (string $s) => new DateTimeImmutable($s);
        // viernes 20/11/2026 a las 6 a. m. → hoy a las 8; a las 10 p. m. → mañana; sábado en la noche → el lunes
        $when = fn (string $now) => StorefrontRules::whenText($at($now), StorefrontRules::nextOpening($at($now), '08:00', $days));

        expect($when('2026-11-20 06:00'))->toBe('Hoy a partir de las 8:00 a. m.')
            ->and($when('2026-11-20 22:00'))->toBe('Mañana a partir de las 8:00 a. m.')
            ->and($when('2026-11-21 21:00'))->toBe('El lunes a partir de las 8:00 a. m.')
            ->and(StorefrontRules::whenText($at('2026-11-20 06:00'), null))->toBe('Apenas abramos');
    });

    it('.307: un feriado no se abre, y con uno de por medio se dice la fecha', function () {
        $days = [1, 2, 3, 4, 5, 6];
        $holidays = ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01'];
        $at = fn (string $s) => new DateTimeImmutable($s);
        $when = fn (string $now) => StorefrontRules::whenText($at($now), StorefrontRules::nextOpening($at($now), '08:00', $days, $holidays), $holidays);

        expect($when('2026-12-23 07:00'))->toBe('Hoy a partir de las 8:00 a. m.')
            ->and($when('2026-12-23 20:00'))->toBe('El sábado 26/12 a partir de las 8:00 a. m.')
            ->and($when('2026-12-24 06:00'))->toBe('El sábado 26/12 a partir de las 8:00 a. m.')
            ->and($when('2026-12-25 12:00'))->toBe('Mañana a partir de las 8:00 a. m.')
            ->and($when('2026-12-26 20:00'))->toBe('El lunes a partir de las 8:00 a. m.')   // un fin de semana normal, sin fecha
            ->and($when('2026-12-31 12:00'))->toBe('El sábado 2/1 a partir de las 8:00 a. m.');
    });

    it('nada de lo que ve o recibe el cliente nombra a una IA (dueño: "la persona debe creer que es un ser humano")', function () {
        $customer = [...array_values(StorefrontRules::TEXTS), StorefrontRules::WHATSAPP_PREPAID, StorefrontRules::WHATSAPP_ADVISOR, StorefrontRules::WHATSAPP_COURIER,
            ...array_column(StorefrontRules::TEMPLATES, 'text')];
        // el chat en las landings (15/12/2026): también los textos fijos del chat que lee el cliente
        $chat = [\App\Services\StoreChat\StoreChatRules::FORM_NOTE, \App\Services\StoreChat\StoreChatRules::BUTTON, \App\Services\StoreChat\StoreChatRules::LIMIT,
            \App\Services\StoreChat\StoreChatRules::SAFE, \App\Services\StoreChat\StoreChatRules::ROBOT, \App\Services\StoreChat\StoreChatRules::DOLLARS,
            \App\Services\StoreChat\StoreChatRules::NO_PRICE, \App\Services\StoreChat\StoreChatRules::FAILED, \App\Services\StoreChat\StoreChatRules::POLICIES,
            \App\Services\StoreChat\StoreChatRules::askPhone('de 8 a 7'), \App\Services\StoreChat\StoreChatRules::phoneSaved('de 8 a 7'),
            // el botón en las landings (paso 2): los textos de la ventanita y sus preguntas de un toque
            ...array_filter(\App\Services\StoreChat\StoreChatRules::WIDGET, 'is_string'), ...\App\Services\StoreChat\StoreChatRules::WIDGET['quick'],
            // lo que no sabe, por WhatsApp (paso 3): la plantilla duda_del_chat
            \App\Services\StoreChat\StoreChatWhatsapp::TEXT];
        foreach ([...$customer, ...$chat] as $text) {
            // lo mismo que frena la revisión del chat y, en un texto fijo, "automático" en cualquier frase (antes se escapaba)
            expect(\App\Services\StoreChat\StoreChatRules::identity($text))->toBeNull($text)
                ->and(preg_match(\App\Services\StoreChat\StoreChatRules::AUTOMATIC, $text))->toBe(0, $text);
        }
        expect(StorefrontRules::TEMPLATES['ack']['text'])->toContain('Una asesora validará tu pago {{4}} y procederá con tu envío');
    });

    it('.181: las plantillas de los casos nuevos, con sus variables en orden y nunca vacías', function () {
        $vars = ['first_name' => " María\n", 'order_id' => 'WEB-12', 'courier' => 'MRW'];
        $hours = ['text' => 'de lunes a sábado, de 8:00 a. m. a 7:00 p. m.', 'when' => 'Mañana a partir de las 8:00 a. m.'];
        $ack = StorefrontRules::templateParams('ack', $vars, $hours);

        expect($ack)->toBe(['María', 'WEB-12', 'de lunes a sábado, de 8:00 a. m. a 7:00 p. m', 'mañana a partir de las 8:00 a. m.'])
            ->and(StorefrontRules::templateText('ack', $ack))->toContain("es de lunes a sábado, de 8:00 a. m. a 7:00 p. m. Una asesora validará tu pago mañana a partir de las 8:00 a. m. y procederá")
            ->and(StorefrontRules::templateText('confirm_home', StorefrontRules::templateParams('confirm_home', $vars)))
            ->toContain('¡Hola María! ✅ Ya confirmamos tu pago del pedido WEB-12.')->toContain('respóndenos con tu ubicación')
            ->and(StorefrontRules::templateText('confirm_courier', StorefrontRules::templateParams('confirm_courier', $vars)))->toContain('tu envío por MRW y te mandaremos por aquí la foto de tu guía')
            ->and(StorefrontRules::templateParams('advisor', ['first_name' => '', 'order_id' => 'WEB-3']))->toBe(['cliente', 'WEB-3', 'encomienda']);

        // lo que pide Meta: el nombre en minúsculas, una variable por cada {{n}}, sin empezar ni terminar con una variable
        foreach (StorefrontRules::TEMPLATES as $key => $t) {
            preg_match_all('/\{\{(\d+)\}\}/', $t['text'], $m);
            expect($t['name'])->toMatch('/^[a-z0-9_]+$/')
                ->and(array_map('intval', $m[1]))->toBe(range(1, count($t['examples'])), $key)
                ->and(count(StorefrontRules::templateParams($key, $vars, $hours)))->toBe(count($t['examples']), $key)
                ->and($t['text'])->not->toMatch('/^\{\{|\}\}$/u');
        }
    });

    it('los ajustes nuevos: sin Tealca, las encomiendas con su ciudad de origen y los mensajes de siempre si quedan vacíos', function () {
        $s = StorefrontRules::settings(['courier_companies' => ['MRW', 'Tealca'], 'courier_origin_city_id' => '2', 'courier_dropoff' => ['MRW' => ' https://maps.app/x ', 'Tealca' => 'y'],
            'whatsapp_message_prepaid' => '  ', 'confirm_message' => 'texto viejo', 'prepaid_enabled' => 1]);

        expect($s['courier_companies'])->toBe(['MRW'])
            ->and($s['courier_origin_city_id'])->toBe(2)
            ->and($s['courier_dropoff'])->toBe(['MRW' => 'https://maps.app/x', 'Zoom' => ''])
            ->and($s['whatsapp_message_prepaid'])->toBe(StorefrontRules::WHATSAPP_PREPAID)
            ->and(array_key_exists('confirm_message', $s))->toBeFalse() // .181: lo que le escribe el sistema va con su plantilla de Meta
            ->and($s['prepaid_enabled'])->toBeTrue()
            ->and(StorefrontRules::settings([])['courier_companies'])->toBe(['MRW', 'Zoom']);
    });

});

describe('.171: Purchase según cómo paga, por producto (sin duplicar campañas)', function () {
    it('un producto prendido manda según cómo paga en cualquier campaña (o sin campaña); apagado, al pedir', function () {
        $ranges = [['campaign' => null, 'product' => 9, 'from' => '2026-11-21', 'to' => null], ['campaign' => '555', 'product' => 9, 'from' => '2026-11-21', 'to' => null],
            ['campaign' => null, 'product' => 8, 'from' => '2026-11-10', 'to' => '2026-11-15']];

        expect(StorefrontRules::purchaseMode(null, $ranges, '2026-11-21', 9))->toBe('delivery')
            ->and(StorefrontRules::purchaseMode('999', $ranges, '2026-11-22', 9))->toBe('delivery')
            ->and(StorefrontRules::purchaseMode(null, $ranges, '2026-11-20', 9))->toBe('order') // antes de prenderlo
            ->and(StorefrontRules::purchaseMode(null, $ranges, '2026-11-21', 8))->toBe('order') // ya apagado
            ->and(StorefrontRules::purchaseMode(null, $ranges, '2026-11-21', 7))->toBe('order') // otro producto
            // el sistema mide por pedidos sus campañas de esos días (la fila del producto sola no es una campaña)
            ->and(StorefrontRules::markedOn('555', '2026-11-21', $ranges))->toBeTrue()
            ->and(StorefrontRules::markedOn('999', '2026-11-21', $ranges))->toBeFalse();
    });

    it('cada lado del experimento: la efectividad, cuánto de lo vendido se va en publicidad y el costo por entregado', function () {
        expect(StorefrontKpis::arm(300.0, 60, 40, 50, 1200.0, 12.344))->toBe(['spend' => 300.0, 'orders' => 60, 'delivered' => 40, 'closed' => 50,
            'revenue' => 1200.0, 'effectiveness' => 80.0, 'ad_share' => 25.0, 'cost_per_delivered' => 7.5, 'profit_per_day' => 12.34])
            ->and(StorefrontKpis::arm(0.0, 0, 0, 0, 0.0, null))->toMatchArray(['effectiveness' => null, 'ad_share' => null, 'cost_per_delivered' => null]);
    });

    it('el veredicto: con 14 días y 30 entregados, va mejor si la publicidad se come 15 % menos de lo vendido que antes', function () {
        $arm = fn (int $delivered, ?float $share, ?float $eff = 60.0) => ['delivered' => $delivered, 'ad_share' => $share, 'effectiveness' => $eff];
        $before = $arm(40, 30.0);

        expect(StorefrontKpis::experimentVerdict($before, $arm(35, 25.5), 14)['key'])->toBe('go')
            ->and(StorefrontKpis::experimentVerdict($before, $arm(35, 25.5), 14)['text'])
            ->toBe('Va mejor: la publicidad se come el 26 % de lo vendido (antes 30 %) y la efectividad es 60 % (antes 60 %). Puedes prenderlo en otro producto.')
            // casi igual de publicidad pero 5 puntos más de efectividad: también va mejor
            ->and(StorefrontKpis::experimentVerdict($before, $arm(35, 29.0, 65.0), 14)['key'])->toBe('go')
            ->and(StorefrontKpis::experimentVerdict($before, $arm(35, 33.0), 14)['key'])->toBe('back')
            ->and(StorefrontKpis::experimentVerdict($before, $arm(35, 33.0, 70.0), 14)['key'])->toBe('tie') // más publicidad pero más efectividad
            ->and(StorefrontKpis::experimentVerdict($before, $arm(35, 28.0), 14)['key'])->toBe('tie')
            ->and(StorefrontKpis::experimentVerdict($before, $arm(20, 10.0), 14)['key'])->toBe('measuring')
            ->and(StorefrontKpis::experimentVerdict($before, $arm(35, 10.0), 9)['key'])->toBe('measuring')
            ->and(StorefrontKpis::experimentVerdict(null, $arm(35, 10.0), 14)['text'])->toBe('No hay con qué comparar: faltan las ventas de antes o el gasto de Meta.');
    });
});

describe('.172: solo donde hay stock', function () {
    it('cada ciudad vale lo de su almacén que más tiene; por talla, el menor entre el producto y la talla en ese almacén', function () {
        $s = StorefrontRules::stockByCity([1 => [10, 11], 2 => [12], 3 => []], [10 => 3, 11 => 7, 12 => 2], [10 => [70 => 3, 71 => 1], 11 => [71 => 9], 12 => [70 => 5]], [70, 71]);

        expect($s)->toBe([1 => ['all' => 7, 'sizes' => [70 => 3, 71 => 7]], 2 => ['all' => 2, 'sizes' => [70 => 2, 71 => 0]], 3 => ['all' => 0, 'sizes' => [70 => 0, 71 => 0]]]);
    });

    it('si alcanza: de esa talla, de alguna talla si no eligió, o del producto si no tiene tallas', function () {
        $sizes = ['all' => 5, 'sizes' => [70 => 0, 71 => 2]];
        $plain = ['all' => 2, 'sizes' => []];

        expect(StorefrontRules::canDeliver($sizes, 2, 71))->toBeTrue()
            ->and(StorefrontRules::canDeliver($sizes, 1, 70))->toBeFalse()
            ->and(StorefrontRules::canDeliver($sizes, 2))->toBeTrue()
            ->and(StorefrontRules::canDeliver($sizes, 3))->toBeFalse() // el producto tiene 5, pero sin repartir por talla no se vende
            ->and(StorefrontRules::canDeliver($plain, 2))->toBeTrue()
            ->and(StorefrontRules::canDeliver($plain, 3))->toBeFalse()
            ->and(StorefrontRules::canDeliver(null, 1))->toBeFalse()
            ->and(json_encode(StorefrontRules::stockShown(['all' => 40, 'sizes' => [70 => 1, 71 => 9]], 3)))->toBe('{"all":3,"sizes":{"70":1,"71":3}}');
    });
});

// .223 (dueño, 14/12: "con 5 %: si la tasa de la tienda se aleja >5 % de Binance → «Revisar pago», sin confirmación
// automática; ver ambas tasas en Formulario de la tienda").
describe('.223: la tasa del pago por adelantado', function () {
    it('hasta 5,0 % igual, más de 5,0 % «Revisar» (redondeado a un decimal)', function () {
        expect(StorefrontRules::rateGap(380, 400))->toBe(-5.0)
            ->and(StorefrontRules::rateOff(380, 400))->toBeFalse()
            ->and(StorefrontRules::rateOff(420, 400))->toBeFalse() // +5,0 % (sin redondear, PHP da 5.000000000000004)
            ->and(StorefrontRules::rateOff(381, 400))->toBeFalse()
            ->and(StorefrontRules::rateOff(379, 400))->toBeTrue()  // −5,3 %
            ->and(StorefrontRules::rateOff(421, 400))->toBeTrue()  // +5,3 %
            ->and(StorefrontRules::rateOff(252, 240))->toBeFalse() // +5,0 %
            // los datos de siempre de StorefrontTest: 254,37 contra 240 se alejan 6 %
            ->and(StorefrontRules::rateGap(254.37, 240))->toBe(6.0)
            ->and(StorefrontRules::rateOff(254.37, 240))->toBeTrue()
            // sin la tasa del sistema no se puede comparar: «Revisar»
            ->and(StorefrontRules::rateOff(300, 0))->toBeTrue()
            ->and(StorefrontRules::rateGap(300, 0))->toBeNull()
            // un pedido de antes de la .223 (sin la tasa del sistema guardada) no se compara
            ->and(StorefrontRules::rateOff(300, null))->toBeFalse()
            ->and(StorefrontRules::rateOff(null, 400))->toBeFalse();
    });

    it('el aviso dice las dos tasas y los Bs con la del sistema', function () {
        expect(StorefrontRules::rateIssue(300, 400, 51.5))->toBe('Revisar pago: el cliente pagó con la tasa de la tienda (Bs 300,00 por dólar), un 25 % debajo de la '
            . 'Binance del sistema (Bs 400,00). Con la del sistema serían Bs 20.600, no Bs 15.450. Revisa el pago antes de confirmarlo.')
            ->and(StorefrontRules::rateIssue(421, 400, 51.5))->toContain('un 5,3 % encima')->toContain('Bs 421,00')
            ->and(StorefrontRules::rateIssue(380, 400, 51.5))->toBeNull()
            ->and(StorefrontRules::rateIssue(300, 0, 51.5))->toBe('Revisar pago: el sistema no tenía la tasa Binance del día, así que no se pudo comparar la tasa de '
                . 'la tienda (Bs 300,00 por dólar). Revisa el pago antes de confirmarlo.');
    });

    it('sin la tasa del sistema ni la de la landing, también «Revisar» (no se sabe cuántos Bs eran)', function () {
        expect(StorefrontRules::rateOff(null, 0))->toBeTrue()
            ->and(StorefrontRules::rateGap(null, 0))->toBeNull()
            ->and(StorefrontRules::rateIssue(null, 0, 51.5))->toBe('Revisar pago: el sistema no tenía la tasa Binance del día y la tienda no mandó la suya, así '
                . 'que no se pudo comparar ni saber cuántos Bs tenía que pagar. Revisa el pago antes de confirmarlo.')
            // un pedido de antes de la .223 sigue sin compararse
            ->and(StorefrontRules::rateOff(null, null))->toBeFalse()
            // en el panel, sin la del sistema siempre en rojo, mande lo que mande la landing (o si nadie la abrió todavía)
            ->and(StorefrontRules::rateCheck(['rate' => 0.0, 'at' => '2026-12-14 10:42:00'], 0)['off'])->toBeTrue()
            ->and(StorefrontRules::rateCheck(null, 0)['off'])->toBeTrue();
    });

    it('lo que ve el panel', function () {
        expect(StorefrontRules::rateCheck(['rate' => 380.0, 'at' => '2026-12-14 10:42:00'], 400))
            ->toBe(['page' => 380.0, 'page_at' => '2026-12-14 10:42:00', 'system' => 400.0, 'gap_pct' => -5.0, 'off' => false, 'max_pct' => 5])
            ->and(StorefrontRules::rateCheck(['rate' => 420.0, 'at' => '2026-12-14 10:42:00'], 400)['off'])->toBeFalse()
            ->and(StorefrontRules::rateCheck(['rate' => 300.0, 'at' => '2026-12-14 10:42:00'], 400)['gap_pct'])->toBe(-25.0)
            ->and(StorefrontRules::rateCheck(null, 400)['page'])->toBeNull()
            ->and(StorefrontRules::rateCheck(null, 400)['off'])->toBeFalse()
            ->and(StorefrontRules::rateCheck(['rate' => 300.0, 'at' => '2026-12-14 10:42:00'], 0)['off'])->toBeTrue()
            // la landing manda 0: el formulario usa la del sistema
            ->and(StorefrontRules::rateCheck(['rate' => 0.0, 'at' => '2026-12-14 10:42:00'], 400)['off'])->toBeFalse();
    });
});

// .242 (dueño, 14/12/2026: el formulario no pierde pedidos): lo que cambió en un reenvío (tienda-4), el número de
// contacto para quien pagó y no pudo enviar (tienda-5) y los dos ajustes nuevos (negocio-1 y el tope por conexión).
describe('.242: el formulario no pierde pedidos', function () {
    $antes = ['units' => 2, 'offer' => 'LLEVA 2 GALONES CON 25% DE DESCUENTO', 'size' => 'S', 'place' => 'Distrito Capital', 'address' => 'Urb. Las Acacias', 'payment' => 'cod'];

    it('los ajustes nuevos: en testeo sin stock se pide igual (prendido) y el tope por hora de una conexión, de 10 a 200', function () {
        expect(StorefrontRules::settings([])['testing_no_stock'])->toBeTrue()
            ->and(StorefrontRules::settings([])['ip_hour_max'])->toBe(20)
            ->and(StorefrontRules::settings(['ip_hour_max' => 5])['ip_hour_max'])->toBe(10)
            ->and(StorefrontRules::settings(['ip_hour_max' => 500])['ip_hour_max'])->toBe(200)
            ->and(StorefrontRules::settings(['ip_hour_max' => '35'])['ip_hour_max'])->toBe(35)
            ->and(StorefrontRules::settings(['testing_no_stock' => false])['testing_no_stock'])->toBeFalse()
            ->and(StorefrontRules::SIGN_MAX_SECONDS)->toBe(86400);
    });

    it('lo que cambió en el reenvío: oferta, talla, lugar y forma de pago; lo mismo no es un cambio', function () use ($antes) {
        expect(StorefrontRules::changes($antes, $antes))->toBe([])
            // la misma oferta con otro número (el dueño volvió a guardar las ofertas): mismas unidades y título
            ->and(StorefrontRules::changes($antes, ['offer' => 'lleva 2 galones con 25% de descuento'] + $antes))->toBe([])
            // la dirección sola no es otro lugar
            ->and(StorefrontRules::changes($antes, ['address' => 'Otra calle'] + $antes))->toBe([])
            ->and(StorefrontRules::changes($antes, ['payment' => 'pago_movil'] + $antes))->toBe(['otra forma de pago: pago móvil (antes al recibir)'])
            ->and(StorefrontRules::changes($antes, ['size' => 'M'] + $antes))->toBe(['otra talla: M (antes S)'])
            ->and(StorefrontRules::changes($antes, ['place' => 'Carabobo', 'address' => 'Av. Bolívar 10'] + $antes))
            ->toBe(['otro lugar: Carabobo, «Av. Bolívar 10» (antes Distrito Capital)'])
            ->and(StorefrontRules::changes($antes, ['units' => 1, 'offer' => 'LLEVA 1 GALÓN'] + $antes))
            ->toBe(['otra oferta: «LLEVA 1 GALÓN» (antes «LLEVA 2 GALONES CON 25% DE DESCUENTO»)'])
            // una encomienda no tiene dirección: el lugar es la oficina; con una asesora
            ->and(StorefrontRules::changes($antes, ['place' => 'encomienda MRW: retira en MRW Alto Barinas', 'address' => null, 'payment' => 'asesora'] + $antes))
            ->toBe(['otro lugar: encomienda MRW: retira en MRW Alto Barinas (antes Distrito Capital)', 'otra forma de pago: con una asesora (antes al recibir)'])
            // si no se sabe cuál era (una oferta que ya no existe), no se inventa un cambio
            ->and(StorefrontRules::changes(['units' => null, 'offer' => null] + $antes, ['units' => 1, 'offer' => 'LLEVA 1 GALÓN'] + $antes))->toBe([]);
    });

    it('el número de contacto como lo escribe la gente en Venezuela', function () {
        expect(StorefrontRules::localPhone('+584221792891'))->toBe('0422-1792891')
            ->and(StorefrontRules::localPhone('04141234567'))->toBe('0414-1234567')
            ->and(StorefrontRules::localPhone('+351912345678'))->toBe('+351912345678')
            ->and(StorefrontRules::localPhone(''))->toBeNull();
    });

    it('los textos nuevos del formulario: el reenvío con cambios y quien no pudo enviar (sin USD ni la tasa)', function () {
        foreach (['repeat_changed_text', 'send_failed', 'send_busy', 'send_contact', 'send_contact_button', 'send_contact_message'] as $k) {
            expect(StorefrontRules::TEXTS)->toHaveKey($k)
                ->and(mb_strlen(StorefrontRules::TEXTS[$k]))->toBeLessThanOrEqual(300) // lo que se puede guardar en «Diseño de X»
                ->and(StorefrontRules::TEXTS[$k])->not->toMatch('/USD|\$|tasa|d[oó]lar/iu');
        }
        expect(StorefrontRules::TEXTS['repeat_changed_text'])->toBe('Ya tenemos tu pedido {pedido}. Guardamos lo que cambiaste y una asesora lo confirma contigo por WhatsApp.')
            ->and(StorefrontRules::TEXTS['send_contact'])->toContain('{numero}')
            ->and(StorefrontRules::TEXTS['send_contact_message'])->toContain('{nombre}')->toContain('{telefono}')->toContain('{oferta}')->toContain('{entrega}')->toContain('{monto}');
    });

    it('«Técnico»: el valor no cambia (Releasit y lo que no llegó a Meta); la nota suma los envíos fallidos, el contacto y los frenados', function () {
        $web = ['orders' => 100, 'visits' => 2000.0, 'meta_purchases' => 97.0, 'capi_sent' => 100, 'capi_failed' => 1, 'placed_failed' => 0, 'attributed' => 80,
            'delivered' => 50, 'closed' => 80, 'duplicates' => 2, 'express' => 25, 'fallback' => 2, 'days' => 14, 'send_failed' => 1, 'contact' => 1, 'ip_limit' => 3,
            'funnel' => ['view' => 900, 'start' => 300, 'submit' => 110, 'whatsapp' => 90], 'fields' => []];
        $base = ['orders' => 900, 'visits' => 20000.0, 'attributed' => 650, 'delivered' => 450, 'closed' => 760, 'duplicates' => 30, 'express' => 220, 'products' => 6];
        $technical = fn (array $x) => array_column(StorefrontKpis::evaluate($x + $web, $base)['kpis'], null, 'key')['technical'];

        expect($technical([])['value'])->toBe(3.0)
            ->and($technical([])['note'])->toContain('Envíos con pago móvil que fallaron (el cliente se quedó en el formulario; muchos tocan otra vez y entra, así que no siempre es un pedido perdido): 1')
            ->toContain('Vieron el número para mandar su comprobante: 1')
            ->toContain('Frenados por muchos pedidos desde una misma conexión: 3')
            ->and($technical(['fallback' => 0, 'capi_failed' => 0, 'send_failed' => 2])['state'])->toBe('ok');
    });
});

// Ofertas por ciudad (dueño, 15/12/2026, «apruebo todo»: si en su ciudad no alcanza la oferta marcada, se la cambiamos sola
// por la más grande que sí hay y se lo decimos en una línea; las demás, en gris): manda la ciudad del cliente.
describe('Ofertas por ciudad: manda la ciudad del cliente', function () {
    it('el interruptor «Las ofertas siguen la ciudad del cliente» viene prendido y se puede apagar', function () {
        expect(StorefrontRules::DEFAULTS['offers_by_city'])->toBeTrue()
            ->and(StorefrontRules::settings([])['offers_by_city'])->toBeTrue()
            ->and(StorefrontRules::settings(['offers_by_city' => false])['offers_by_city'])->toBeFalse()
            ->and(StorefrontRules::settings(['offers_by_city' => '0'])['offers_by_city'])->toBeFalse()
            ->and(StorefrontRules::settings(['offers_by_city' => true])['offers_by_city'])->toBeTrue();
    });

    it('los 4 textos nuevos: la oferta en gris, el aviso del cambio, la talla y el nombre de la encomienda (sin USD ni la tasa)', function () {
        foreach (['offer_not_here', 'offer_changed', 'size_not_here', 'place_courier'] as $k) {
            expect(StorefrontRules::TEXTS)->toHaveKey($k)
                ->and(mb_strlen(StorefrontRules::TEXTS[$k]))->toBeLessThanOrEqual(300) // lo que se puede guardar en «Diseño de X»
                ->and(StorefrontRules::TEXTS[$k])->not->toMatch('/USD|\$|tasa|d[oó]lar/iu');
        }
        expect(StorefrontRules::TEXTS['offer_not_here'])->toBe('No disponible en {lugar}')
            ->and(StorefrontRules::TEXTS['offer_changed'])->toBe('En {lugar} hoy tenemos «{oferta}»: ya la elegimos por ti.')
            ->and(StorefrontRules::TEXTS['size_not_here'])->toBe('La talla {talla} se agotó en {lugar}: elige otra.')
            ->and(StorefrontRules::TEXTS['place_courier'])->toBe('envío por MRW o Zoom')
            // el dueño los cambia en «Diseño de X»; vacío vuelve al de siempre
            ->and(StorefrontRules::texts(['offer_changed' => ' Ya te pusimos «{oferta}» '])['offer_changed'])->toBe('Ya te pusimos «{oferta}»')
            ->and(StorefrontRules::texts(['place_courier' => '  '])['place_courier'])->toBe('envío por MRW o Zoom');
    });
});

// La venta extra (2B; dueño, 15/12/2026, «apruebo todo»): para cada producto, el dueño elige un segundo producto con su
// descuento (uno, sin tallas) y el formulario lo ofrece en una casilla antes del resumen, solo en bolívares y nunca por debajo
// de lo que costó.
describe('La venta extra (2B)', function () {
    it('extra(): con precio 10, 1 unidad y 20 % da $8,00, su título de entrada, sus Bs con la tasa y lo que ahorra', function () {
        expect(StorefrontRules::extra(10, ['units' => 1, 'discount_pct' => 20, 'title' => null], 254.37, 'TOALLA MICROFIBRA'))
            ->toBe(['units' => 1, 'title' => 'AGREGA 1 TOALLA MICROFIBRA CON 20 % DE DESCUENTO', 'price_usd' => 8.0, 'price_bs' => 2035, 'saving_bs' => 509])
            // sin descuento, sin «con descuento» ni lo que ahorra; con 12,5 %, con su coma
            ->and(StorefrontRules::extra(10, ['units' => 2, 'discount_pct' => 0, 'title' => ''], 254.37, 'TOALLA'))
            ->toBe(['units' => 2, 'title' => 'AGREGA 2 TOALLA', 'price_usd' => 20.0, 'price_bs' => 5087, 'saving_bs' => null])
            ->and(StorefrontRules::extra(10, ['units' => 1, 'discount_pct' => 12.5, 'title' => null], 254.37, 'TOALLA')['title'])->toBe('AGREGA 1 TOALLA CON 12,5 % DE DESCUENTO')
            // el título del dueño manda; sin tasa, sin Bs (el formulario dice «Bs --», como en las ofertas)
            ->and(StorefrontRules::extra(10, ['units' => 1, 'discount_pct' => 20, 'title' => '  Llévate la toalla  '], null, 'TOALLA'))
            ->toBe(['units' => 1, 'title' => 'Llévate la toalla', 'price_usd' => 8.0, 'price_bs' => null, 'saving_bs' => null]);
    });

    it('extraLoss(): cuánto se pierde por unidad con ese descuento contra el costo (null si no se pierde)', function () {
        expect(StorefrontRules::extraLoss(10, 20, 5.0))->toBeNull()
            ->and(StorefrontRules::extraLoss(10, 50, 5.0))->toBeNull() // igual al costo: no se pierde
            ->and(StorefrontRules::extraLoss(10, 60, 5.0))->toBe(1.0)
            ->and(StorefrontRules::extraLoss(10, 20, 8.4567))->toBe(0.46)
            ->and(StorefrontRules::extraLoss(10, 20, 8.004))->toBeNull(); // al centavo
    });

    it('los 3 textos nuevos: la casilla, la fila del resumen y el aviso si se agotó (sin USD ni la tasa)', function () {
        foreach (['extra_box', 'extra_sum', 'error_extra'] as $k) {
            expect(StorefrontRules::TEXTS)->toHaveKey($k)
                ->and(mb_strlen(StorefrontRules::TEXTS[$k]))->toBeLessThanOrEqual(300)
                ->and(StorefrontRules::TEXTS[$k])->not->toMatch('/USD|\$|tasa|d[oó]lar/iu');
        }
        expect(StorefrontRules::TEXTS['extra_box'])->toBe('(OPCIONAL) {titulo} por solo {precio}')
            ->and(StorefrontRules::TEXTS['extra_sum'])->toBe('Agregado')
            ->and(StorefrontRules::TEXTS['error_extra'])->toBe('{extra} ya no está disponible. Lo quitamos de tu pedido y de tu total: toca otra vez el botón para continuar.');
    });

    it('sameExtra(): es la que vio si coinciden las unidades y el precio (al centavo); una página que no lo manda, como antes', function () {
        expect(StorefrontRules::sameExtra(1, 8, 1, 8.0))->toBeTrue()
            ->and(StorefrontRules::sameExtra('1', '8.00', 1, 8.0))->toBeTrue()
            ->and(StorefrontRules::sameExtra(1, 8.004, 1, 8.0))->toBeTrue()
            // el dueño la pasó a 3 unidades, o le cambió el % (o el precio) mientras el cliente llenaba
            ->and(StorefrontRules::sameExtra(1, 8, 3, 24.0))->toBeFalse()
            ->and(StorefrontRules::sameExtra(1, 8, 1, 9.0))->toBeFalse()
            ->and(StorefrontRules::sameExtra(1, 8.01, 1, 8.0))->toBeFalse()
            // sin el dato no se compara (lo que sí mandó, sí)
            ->and(StorefrontRules::sameExtra(null, null, 3, 24.0))->toBeTrue()
            ->and(StorefrontRules::sameExtra(null, 8, 3, 24.0))->toBeFalse()
            ->and(StorefrontRules::sameExtra(3, null, 3, 24.0))->toBeTrue();
    });

    it('el reenvío dice si sumó o quitó la venta extra (el quinto dato de la .242); sin el dato, como antes', function () {
        $antes = ['units' => 1, 'offer' => 'LLEVA 1 GALÓN', 'size' => null, 'place' => 'Distrito Capital', 'address' => 'Urb. Las Acacias', 'payment' => 'cod'];

        expect(StorefrontRules::changes($antes + ['extra' => null], $antes + ['extra' => 'Toalla Microfibra']))->toBe(['sumó la venta extra: Toalla Microfibra'])
            ->and(StorefrontRules::changes($antes + ['extra' => 'Toalla Microfibra'], $antes + ['extra' => null]))->toBe(['quitó la venta extra: Toalla Microfibra'])
            ->and(StorefrontRules::changes($antes + ['extra' => 'Toalla Microfibra'], $antes + ['extra' => 'toalla microfibra']))->toBe([])
            ->and(StorefrontRules::changes($antes, $antes))->toBe([]);
    });
});

describe('El formulario sin terminar (5A)', function () {
    it('nace apagado y se prende; lo que no es sí o no, queda como estaba', function () {
        expect(StorefrontRules::settings([])['abandoned_on'])->toBeFalse()
            ->and(StorefrontRules::settings(['abandoned_on' => true])['abandoned_on'])->toBeTrue()
            ->and(StorefrontRules::settings(['abandoned_on' => 0])['abandoned_on'])->toBeFalse();
    });

    it('el código para volver: 10 letras y números al azar, sin los que se confunden (0, O, 1, I, L)', function () {
        $codes = array_map(fn () => StorefrontRules::draftCode(), range(1, 300));
        foreach ($codes as $c) {
            expect($c)->toMatch('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{10}$/');
        }
        expect(count(array_unique($codes)))->toBe(300);
    });

    it('la dirección para volver: su página, solo de «Direcciones de tu tienda», con las marcas del anuncio y el código después de #', function () {
        $origins = ['https://solobrillo.com', 'http://127.0.0.1:8090'];
        $ad = 'https://solobrillo.com/products/x?utm_campaign=120&utm_content=130&fbclid=abc&otro=1';

        // la página ya trae sus marcas: tal cual, sin lo que venía después de #
        expect(StorefrontRules::backUrl('https://solobrillo.com/products/x?utm_campaign=9#algo', $ad, 'K7P2QX9MHA', $origins))
            ->toBe('https://solobrillo.com/products/x?utm_campaign=9#nvf=K7P2QX9MHA')
            // la página sin marcas: las del anuncio de la primera visita (solo utm_ y fbclid)
            ->and(StorefrontRules::backUrl('https://solobrillo.com/products/x?variant=5', $ad, 'K7P2QX9MHA', $origins))
            ->toBe('https://solobrillo.com/products/x?variant=5&utm_campaign=120&utm_content=130&fbclid=abc#nvf=K7P2QX9MHA')
            ->and(StorefrontRules::backUrl('https://solobrillo.com/products/x', $ad, null, $origins))
            ->toBe('https://solobrillo.com/products/x?utm_campaign=120&utm_content=130&fbclid=abc')
            // sin página, la de la primera visita
            ->and(StorefrontRules::backUrl(null, $ad, 'K7P2QX9MHA', $origins))->toBe($ad . '#nvf=K7P2QX9MHA')
            // la landing de prueba (local)
            ->and(StorefrontRules::backUrl('http://127.0.0.1:8090/landing-de-prueba.html', null, 'K7P2QX9MHA', $origins))
            ->toBe('http://127.0.0.1:8090/landing-de-prueba.html#nvf=K7P2QX9MHA')
            // otra página o algo que no es una dirección: nunca
            ->and(StorefrontRules::backUrl('https://otra.com/x', 'https://otra.com/y?utm_campaign=1', 'K7P2QX9MHA', $origins))->toBeNull()
            ->and(StorefrontRules::backUrl('https://solobrillo.com.otra.com/x', null, 'K7P2QX9MHA', $origins))->toBeNull()
            ->and(StorefrontRules::backUrl('javascript:alert(1)', null, 'K7P2QX9MHA', $origins))->toBeNull()
            ->and(StorefrontRules::backUrl('//solobrillo.com/x', null, 'K7P2QX9MHA', $origins))->toBeNull()
            ->and(StorefrontRules::backUrl(null, null, 'K7P2QX9MHA', $origins))->toBeNull();
        // una página de otro lado pero la de la primera visita sí es de la tienda: esa
        expect(StorefrontRules::backUrl('https://otra.com/x', 'https://solobrillo.com/products/x?utm_campaign=1', 'K7P2QX9MHA', $origins))
            ->toBe('https://solobrillo.com/products/x?utm_campaign=1#nvf=K7P2QX9MHA');
    });

    it('al borrar sus datos, de sus direcciones quedan la página y la campaña: nunca el clic de Meta (fbclid) ni nada más', function () {
        expect(StorefrontRules::campaignOnly('https://solobrillo.com/products/x?utm_campaign=120&fbclid=CLICK123&utm_content=130&ad_id=140&otro=1#nvf=K7P2QX9MHA'))
            ->toBe('https://solobrillo.com/products/x?utm_campaign=120&utm_content=130&ad_id=140')
            ->and(StorefrontRules::campaignOnly('https://solobrillo.com/products/x?FBCLID=abc'))->toBe('https://solobrillo.com/products/x')
            ->and(StorefrontRules::campaignOnly('http://127.0.0.1:8090/landing-de-prueba.html?fbclid=abc'))->toBe('http://127.0.0.1:8090/landing-de-prueba.html')
            ->and(StorefrontRules::campaignOnly(null))->toBeNull()
            ->and(StorefrontRules::campaignOnly('javascript:alert(1)'))->toBeNull()
            ->and(StorefrontRules::campaignOnly('/products/x?fbclid=abc'))->toBeNull();
    });
});

// Lo agotado se ve y se cuenta (dueño, 14/12/2026: «contar intentos de talla/ciudad agotada»).
describe('Lo agotado se ve y se cuenta', function () {
    it('el interruptor «Mostrar lo agotado y contar a quien lo quiso» viene prendido y se puede apagar', function () {
        expect(StorefrontRules::DEFAULTS['show_sold_out'])->toBeTrue()
            ->and(StorefrontRules::settings([])['show_sold_out'])->toBeTrue()
            ->and(StorefrontRules::settings(['show_sold_out' => false])['show_sold_out'])->toBeFalse()
            ->and(StorefrontRules::settings(['show_sold_out' => '0'])['show_sold_out'])->toBeFalse();
    });

    it('los 6 textos nuevos (el dueño los cambia en «Diseño de X»; ninguno dice cuánto stock hay)', function () {
        expect(StorefrontRules::TEXTS['size_sold_out_msg'])->toBe('Esa talla está agotada por ahora. Elige otra.')
            ->and(StorefrontRules::TEXTS['where_sold_out'])->toBe('Agotado')
            ->and(StorefrontRules::TEXTS['where_sold_out_msg'])->toBe('Se agotó en {ciudad}.')
            ->and(StorefrontRules::TEXTS['where_sold_out_courier'])->toBe('Puedes pedirlo por envío MRW o Zoom: elige tu estado en «Resto del país».')
            ->and(StorefrontRules::TEXTS['courier_sold_out'])->toBe('Envío por MRW o Zoom · Agotado')
            ->and(StorefrontRules::TEXTS['courier_sold_out_msg'])->toBe('Por ahora no tenemos para enviar por MRW o Zoom.');
        foreach (['size_sold_out_msg', 'where_sold_out', 'where_sold_out_msg', 'where_sold_out_courier', 'courier_sold_out', 'courier_sold_out_msg'] as $k) {
            expect(mb_strlen(StorefrontRules::TEXTS[$k]))->toBeLessThanOrEqual(300)
                ->and(StorefrontRules::TEXTS[$k])->not->toMatch('/\d/u')
                ->and(StorefrontRules::texts([$k => '  '])[$k])->toBe(StorefrontRules::TEXTS[$k]);
        }
    });
});

// Revisión en pantalla (16/12/2026): los textos de fábrica con sus tildes, y el aviso de la oferta cuando lo que falta es la talla
describe('Revisión en pantalla: textos del formulario', function () {
    it('los de fábrica llevan sus tildes', function () {
        expect(StorefrontRules::TEXTS['phone_label'])->toBe('Tu WhatsApp')
            ->and(StorefrontRules::TEXTS['address_placeholder'])->toBe('Urbanización, calle, casa o apto.')
            ->and(StorefrontRules::TEXTS['express_note'])->toBe('TU PEDIDO SE ENVIARÁ PRIMERO QUE TODOS LOS DEMÁS');
    });

    it('la oferta que no alcanza por la talla tiene sus dos textos (sin montos), y el dueño los puede cambiar', function () {
        foreach (['offer_not_here_size', 'offer_changed_size'] as $k) {
            expect(StorefrontRules::TEXTS[$k])->toContain('{talla}')
                ->and(mb_strlen(StorefrontRules::TEXTS[$k]))->toBeLessThanOrEqual(300)
                ->and(StorefrontRules::TEXTS[$k])->not->toMatch('/USD|\$|tasa|d[oó]lar/iu');
        }
        expect(StorefrontRules::texts(['offer_not_here_size' => 'No hay en {talla}'])['offer_not_here_size'])->toBe('No hay en {talla}');
    });
});

// El formulario en 2 pasos (2B, dueño 21/12/2026): los textos de «Realiza tu pago», editables por producto
describe('2B: los textos del formulario en 2 pasos', function () {
    it('existen, caben en «Textos» (300 letras), solo en bolívares y sin prometer lo que no es', function () {
        $keys = ['step_pay', 'continue_button', 'continue_note', 'continue_checking', 'back_button', 'pay_summary', 'pay_summary_where', 'pay_step_1',
            'pay_step_2', 'pay_step_3', 'payer_phone_label', 'payer_phone_placeholder', 'payer_phone_same', 'error_payer_phone', 'error_receipt_file',
            'pay_amount_changed', 'button_sending', 'pay_amount_moved', 'pay_receipt_kept', 'pay_maybe_sent', 'pay_back', 'receipt_ready', 'send_failed_paid',
            'pay_not_now', 'pay_not_now_paid', 'pm_error', 'pm_retry'];
        foreach ($keys as $k) {
            expect(StorefrontRules::TEXTS)->toHaveKey($k)
                ->and(mb_strlen(StorefrontRules::TEXTS[$k]))->toBeLessThanOrEqual(300)
                ->and(StorefrontRules::TEXTS[$k])->not->toMatch('/USD|\$|tasa|d[oó]lar|\bIA\b|inteligencia|al instante|100 ?%|garantizad|certificad/iu');
        }
        expect(StorefrontRules::TEXTS['pay_summary'])->toContain('{oferta}')->toContain('{talla}')
            ->and(StorefrontRules::TEXTS['pay_summary_where'])->toContain('{lugar}')
            // el B3, como lo define su plan
            ->and(StorefrontRules::TEXTS['pay_amount_changed'])->toBe('Tu comprobante es de {pagado} y tu pedido ahora suma {ahora}. No pagues dos veces: vuelve a lo que habías elegido o, si ya pagaste {ahora}, cambia la foto.')
            ->and(StorefrontRules::TEXTS['pay_amount_moved'])->toContain('{antes}')->toContain('{ahora}')
            ->and(StorefrontRules::TEXTS['pay_maybe_sent'])->toStartWith('Puede que tu pedido ya haya entrado')
            // la frase de confianza no cambia (regla 62)
            ->and(StorefrontRules::TEXTS['receipt_note'])->toBe('Nuestro equipo valida cada pago antes de enviar tu pedido.');
    });
});

describe('El formulario por tienda: las otras tiendas', function () {
    it('viene sin otras tiendas; las que hay se limpian como «Tu tienda», sin una tienda válida ni repetida, hasta 3', function () {
        expect(StorefrontRules::settings([])['stores'])->toBe([])
            ->and(StorefrontRules::settings([])['past_shops'])->toBe([])
            ->and(StorefrontRules::settings(['stores' => 'x'])['stores'])->toBe([]);

        $s = StorefrontRules::settings(['past_shops' => ['8', 8, 'x', 9], 'stores' => [
            ['shop_id' => '5', 'product_ids' => ['8', 8, 'x'], 'pixel_id' => ' 2222222222 ', 'capi_token' => 'cifrada', 'capi_test_code' => 'TEST-5', 'otra' => 1],
            ['product_ids' => [9]], 'x', ['shop_id' => 0],
            ['shop_id' => 5, 'product_ids' => [10], 'pixel_id' => '3333333333'],
            ['shop_id' => 6, 'pixel_id' => 'abc', 'capi_token' => ''],
            ['shop_id' => 7], ['shop_id' => 8],
        ]]);
        expect($s['stores'])->toHaveCount(3)
            ->and($s['stores'][0])->toBe(['shop_id' => 5, 'product_ids' => [8], 'pixel_id' => '2222222222', 'capi_token' => 'cifrada', 'capi_test_code' => 'TEST5'])
            ->and($s['stores'][1])->toBe(['shop_id' => 6, 'product_ids' => [], 'pixel_id' => '', 'capi_token' => null, 'capi_test_code' => ''])
            ->and($s['past_shops'])->toBe([8, 9]);
    });
});

// Nunca «Agotado» (dueño, 22/12/2026; PLAN-FORMULARIO-NUNCA-AGOTADO, paso B)
describe('nunca «Agotado»: la regla', function () {
    /** Un lugar sin tallas con esas unidades; o con tallas (talla => unidades). */
    $hay = fn (int|array $n) => is_array($n) ? ['all' => max(0, ...array_values($n)), 'sizes' => $n] : ['all' => $n, 'sizes' => []];

    it('cada casilla de la tabla (ciudad 9; las encomiendas salen de la 1 y la 2)', function (?int $city, int $units, ?int $size, array $stock, array $origins, string $mode, ?int $from) use ($hay) {
        expect(StorefrontRules::deliveryMode($city, $units, $size, array_map($hay, $stock), $origins))->toBe(['mode' => $mode, 'city' => $from]);
    })->with([
        'hay en su ciudad' => [9, 1, null, [9 => 1, 1 => 5, 2 => 5], [1, 2], 'home', 9],
        'su ciudad también manda encomiendas: a domicilio' => [2, 1, null, [1 => 5, 2 => 1], [1, 2], 'home', 2],
        'solo en otra: la de siempre primero, aunque la otra tenga más' => [9, 1, null, [9 => 0, 1 => 1, 2 => 50], [1, 2], 'courier', 1],
        'la de siempre no alcanza para 2' => [9, 2, null, [9 => 1, 1 => 1, 2 => 2], [1, 2], 'courier', 2],
        'solo donde no se mandan (la 3): como que no hay' => [9, 1, null, [9 => 0, 1 => 0, 2 => 0, 3 => 50], [1, 2], 'home_no_stock', 9],
        'encomiendas apagadas' => [9, 1, null, [9 => 0, 1 => 50], [], 'home_no_stock', 9],
        'no se sabe nada de ninguna' => [9, 1, null, [], [1, 2], 'home_no_stock', 9],
        'resto del país, hay' => [null, 1, null, [1 => 0, 2 => 1], [1, 2], 'courier', 2],
        'resto del país, no hay' => [null, 1, null, [1 => 0, 2 => 0], [1, 2], 'none', null],
        'resto del país, encomiendas apagadas' => [null, 1, null, [1 => 9], [], 'none', null],
        'su talla, en su ciudad' => [9, 1, 71, [9 => [70 => 0, 71 => 1]], [1, 2], 'home', 9],
        'en su ciudad hay otra talla' => [9, 1, 71, [9 => [70 => 9, 71 => 0], 1 => [70 => 9, 71 => 0], 2 => [70 => 0, 71 => 1]], [1, 2], 'courier', 2],
        'su talla en ninguna' => [9, 2, 71, [9 => [70 => 9, 71 => 1], 1 => [70 => 9, 71 => 1], 2 => [71 => 1]], [1, 2], 'home_no_stock', 9],
        'sin elegir talla: la que más tenga' => [9, 2, null, [9 => [70 => 1, 71 => 1], 1 => [70 => 2, 71 => 0]], [1, 2], 'courier', 1],
    ]);

    it('de dónde sale: la de siempre; si no, la que tenga más de esa talla; si empatan, la primera; con la venta extra, primero la que tiene las dos', function () use ($hay) {
        $stock = array_map($hay, [1 => 0, 2 => 3, 3 => 8, 4 => 8]);
        expect(StorefrontRules::bestOrigin([1, 2, 3, 4], 1, null, $stock))->toBe(3)
            ->and(StorefrontRules::bestOrigin([1, 2, 4, 3], 1, null, $stock))->toBe(4)
            ->and(StorefrontRules::bestOrigin([1, 2], 4, null, $stock))->toBeNull()
            ->and(StorefrontRules::bestOrigin([], 1, null, $stock))->toBeNull();

        // cuenta su talla, no el producto
        $sizes = array_map($hay, [1 => [70 => 0], 2 => [70 => 2, 71 => 50], 3 => [70 => 3, 71 => 0]]);
        expect(StorefrontRules::bestOrigin([1, 2, 3], 1, 70, $sizes))->toBe(3)->and(StorefrontRules::bestOrigin([1, 2, 3], 1, 71, $sizes))->toBe(2);

        // la venta extra: la de siempre tiene el principal, pero solo la 2 tiene las dos; si ninguna las tiene, como sin ella
        $stock = array_map($hay, [1 => 5, 2 => 2, 3 => 9]);
        expect(StorefrontRules::bestOrigin([1, 2, 3], 1, null, $stock, [1 => $hay(0), 2 => $hay(2)]))->toBe(2)
            ->and(StorefrontRules::bestOrigin([1, 2, 3], 1, null, $stock, [1 => $hay(1), 2 => $hay(2)]))->toBe(1)
            ->and(StorefrontRules::bestOrigin([1, 2, 3], 1, null, $stock, []))->toBe(1);
    });

    it('lo que ve la página de las encomiendas (lo más de cada talla) contesta lo mismo que mirar ciudad por ciudad', function () use ($hay) {
        expect(StorefrontRules::mostStock([]))->toBe(['all' => 0, 'sizes' => []])->and(StorefrontRules::mostStock([null, $hay(2), $hay(5)]))->toBe(['all' => 5, 'sizes' => []]);
        mt_srand(270);
        for ($i = 0; $i < 300; $i++) {
            $stock = [];
            foreach ([1, 2, 3] as $id) {
                $stock[$id] = $hay([70 => mt_rand(0, 3), 71 => mt_rand(0, 3)]);
            }
            foreach ([null, 70, 71] as $size) {
                foreach ([1, 2, 3] as $units) {
                    expect(StorefrontRules::canDeliver(StorefrontRules::mostStock($stock), $units, $size))->toBe(StorefrontRules::bestOrigin([1, 2, 3], $units, $size, $stock) !== null);
                }
            }
        }
    });

    it('el estado de cada ciudad, sin mirar acentos ni mayúsculas; lo que no conoce, null', function () {
        foreach (StorefrontRules::STATES as $state) {
            expect(StorefrontRules::stateOf($state))->toBe($state)->and(StorefrontRules::stateOf('ESTADO ' . mb_strtoupper($state)))->toBe($state);
        }
        foreach (['Caracas' => 'Distrito Capital', 'VALENCIA' => 'Carabobo', 'Maracay' => 'Aragua', 'barquisimeto' => 'Lara', ' Maracaibo ' => 'Zulia', 'Mérida' => 'Mérida', 'tachira' => 'Táchira',
            'San Cristóbal' => 'Táchira', 'Maturín' => 'Monagas', 'Edo. Bolivar' => 'Bolívar', 'Vargas' => 'La Guaira', 'Distrito  capital' => 'Distrito Capital',
            'Bogotá' => null, '' => null, 'Resto de Venezuela' => null] as $name => $state) {
            expect(StorefrontRules::stateOf($name))->toBe($state);
        }
        expect(StorefrontRules::STATES)->toHaveCount(24)->and(StorefrontRules::stateOf(null))->toBeNull();
        // los mismos nombres que la lista de la página y la de las oficinas
        preg_match('/var STATES = \[(.*?)\];/s', file_get_contents(__DIR__ . '/../../../resources/storefront/cargador.js'), $m);
        preg_match_all("/'([^']+)'/", $m[1], $names);
        expect($names[1])->toBe(StorefrontRules::STATES);
    });

    it('viene prendido y solo con la ciudad de siempre; las marcadas se limpian y la de siempre va primero', function () {
        $s = StorefrontRules::settings([]);
        expect($s['never_sold_out'])->toBeTrue()->and($s['courier_city_ids'])->toBe([]);
        expect(StorefrontRules::settings(['courier_origin_city_id' => 4])['courier_city_ids'])->toBe([4])
            ->and(StorefrontRules::settings(['courier_origin_city_id' => 4, 'courier_city_ids' => ['2', 4, 'x', 2, -1, 7]])['courier_city_ids'])->toBe([4, 2, 7])
            ->and(StorefrontRules::settings(['never_sold_out' => false])['never_sold_out'])->toBeFalse();
    });

    it('sus textos caben, son solo en bolívares y no dicen que algo se agotó', function () {
        foreach (StorefrontRules::NEVER_SOLD_OUT_TEXTS as $k) {
            expect(StorefrontRules::TEXTS)->toHaveKey($k)->and(mb_strlen(StorefrontRules::TEXTS[$k]))->toBeLessThanOrEqual(300)
                ->and(StorefrontRules::TEXTS[$k])->not->toMatch('/agot|stock|no hay|USD|\$|tasa|d[oó]lar|\bIA\b/iu');
        }
    });
});

// Los textos y las secuencias del formulario (dueño, 22/12/2026)
describe('Los textos del formulario, revisados', function () {
    it('la oficina es «oficina», la encomienda se paga «antes del envío» y ninguno promete plazos ni nombra la tasa', function () {
        $textos = StorefrontRules::TEXTS;
        foreach ($textos as $k => $texto) {
            expect(mb_strlen($texto))->toBeLessThanOrEqual(300, $k)->and($texto)->not->toMatch('/agencia|en unos minutos|por adelantado|\btasa\b|\bUSD\b|\$/iu', $k);
        }
        foreach (['courier_notice', 'courier_city_notice', 'courier_changed_offer', 'courier_changed_size', 'pro_sub_courier'] as $k) {
            expect($textos[$k])->toContain('Pagas tu pedido antes del envío.');
        }
        // sin comprobante no se dice que pagó; y lo que no cambia
        expect($textos['send_contact_message_check'])->not->toMatch('/pagu|pago móvil|comprobante/iu')->toContain('{nombre}')->toContain('{entrega}')->toContain('{monto}')
            ->and($textos['receipt_note'])->toBe('Nuestro equipo valida cada pago antes de enviar tu pedido.')
            ->and($textos['pro_express_note'])->toBe('Tu pedido sale primero')
            ->and($textos['delivery_wait'])->toBe('Dinos dónde quieres recibirlo y preparamos tu entrega.')
            ->and(StorefrontOrders::LIMIT_PHONE)->toBe('Con este WhatsApp ya tenemos varios pedidos de hoy. Si quieres agregar otro, escríbenos en el chat de tu pedido y te ayudamos.')
            ->and(StorefrontOrders::LIMIT_DAY)->toBe('En este momento no podemos recibir tu pedido. Inténtalo de nuevo más tarde, por favor.');
    });

    it('si el dueño cambió la línea de debajo del título, o la quitó, vale también antes de elegir el lugar', function () {
        $t = StorefrontRules::texts(['pro_sub' => 'Envío gratis hoy']);
        expect($t['pro_sub_start'])->toBe('Envío gratis hoy')->and($t['pro_sub_start_cities'])->toBe('Envío gratis hoy')
            ->and(StorefrontRules::texts(['pro_sub' => ''])['pro_sub_start_cities'])->toBe('')
            ->and(StorefrontRules::texts(['pro_sub' => 'X', 'pro_sub_start' => 'Mío'])['pro_sub_start'])->toBe('Mío')
            ->and(StorefrontRules::texts([])['pro_sub_start'])->toBe('Envío gratis a toda Venezuela.');
    });
});

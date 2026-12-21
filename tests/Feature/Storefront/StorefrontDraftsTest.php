<?php

use App\Models\Order;
use App\Models\StorefrontDraft;
use App\Models\StorefrontOrder;
use App\Models\User;
use App\Services\Orders\OrderIntake;
use App\Services\Orders\OrderSources;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontDrafts;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\TiendaBase;

// El formulario sin terminar, la 5A (dueño, 15/12/2026; ficha guias/trabajo/proyectos-1512/5-formulario-abandonado.md, con sus
// respuestas): sin casilla de permiso, el formulario guarda el borrador de quien escribió su nombre y un WhatsApp válido y no
// envió (nombre, WhatsApp, oferta, talla y lugar; nunca la dirección, la cédula ni un pago). A los 15 minutos sin tocarlo y sin
// pedido queda «sin terminar»; el enlace con un código corto lo devuelve a su página y sus datos solo se abren en los 30
// minutos después del botón; el pedido recuperado toma la campaña del anuncio; a los 7 días se borran sus datos. Todavía no se
// le escribe a nadie (eso es la 5B). Con su interruptor, apagado de entrada.

beforeEach(function () {
    TiendaBase::armar();
    $this->intake = $this->mock(OrderIntake::class);
    $this->sources = $this->mock(OrderSources::class);
});

/** Prende «Guardar el formulario sin terminar» (viene apagado). */
function prender5a(): void
{
    StorefrontCatalog::saveSettings(['abandoned_on' => true]);
}

/** 2C: prende el borrador y el pago anticipado (sin un pago que exista, «llegó al pago» no se marca). */
function prender2c(array $x = []): void
{
    StorefrontCatalog::saveSettings($x + ['abandoned_on' => true, 'prepaid_enabled' => true]);
}

/** Lo que manda el cargador mientras el cliente escribe (un cliente que abrió la página hace 20 segundos). */
function borrador5a(array $x = []): array
{
    $ts = now()->subSeconds(20)->timestamp;

    return $x + ['p' => '7558816', 'visitor' => 'v-5a', 'name' => 'María José Pérez', 'phone' => '0414-123.45.67', 'offer' => 32, 'variant' => null,
        'city' => 1, 'state' => null, 'landing' => 'https://solobrillo.com/products/solo-brillo?utm_campaign=120200000000001&utm_content=120210000000001&fbclid=abc',
        'referrer' => 'https://m.facebook.com/', 'page' => 'https://solobrillo.com/products/solo-brillo', 'fbp' => 'fb.1.1.2', 'fbc' => 'fb.1.1.abc',
        'hp' => '', 'ts' => $ts, 'sig' => StorefrontRules::sign($ts, (string) config('app.key'))];
}

function guardar5a($test, array $x = [])
{
    return $test->call('POST', '/tienda/borrador', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode(borrador5a($x)));
}

/** El pedido del formulario (como pedido164 de StorefrontTest.php). */
function pedido5a($test, array $x = [])
{
    $ts = now()->subSeconds(30)->timestamp;
    $body = $x + ['p' => '7558816', 'offer' => 32, 'variant' => null, 'name' => 'María José Pérez', 'phone' => '0414-123.45.67', 'city' => 1,
        'address' => 'Urb. Las Acacias, calle 3, casa 12', 'reference' => 'Frente a la panadería', 'express' => false, 'rate' => '254.37',
        'visitor' => 'v-5a', 'landing' => 'https://solobrillo.com/products/solo-brillo', 'referrer' => null,
        'page' => 'https://solobrillo.com/products/solo-brillo', 'fbp' => null, 'fbc' => null, 'hp' => '', 'ts' => $ts,
        'sig' => StorefrontRules::sign($ts, (string) config('app.key'))];

    return $test->call('POST', '/tienda/pedidos', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode($body));
}

/** Un pedido que entró por otro lado (Shopify, Releasit o a mano) con ese teléfono. */
function pedidoShopify5a(string $phone, int $id = 900): void
{
    $client = DB::table('clients')->insertGetId(['phone' => $phone, 'first_name' => 'Otro', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('orders')->insert(['id' => $id, 'order_id' => 6_000_000 + $id, 'name' => "#{$id}", 'client_id' => $client, 'status_id' => 1, 'shop_id' => 4,
        'created_at' => now(), 'updated_at' => now()]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 7, 'quantity' => 1, 'price' => 33]);
}

describe('El formulario sin terminar (5A): el borrador', function () {
    it('nace apagado: la página no lo pide y el servidor no guarda nada', function () {
        expect(StorefrontCatalog::settings()['abandoned_on'])->toBeFalse()
            ->and($this->get('/tienda/productos/7558816?tasa=254')->json('abandoned'))->toBe(['on' => false]);
        guardar5a($this)->assertNoContent();
        expect(StorefrontDraft::count())->toBe(0);
    });

    // 2C: la letra de la regla 92 cambia: de quien llegó al pago se guarda la forma de pago (payment), nunca la foto ni la cuenta
    it('prendido: guarda el nombre, el WhatsApp, la oferta, la talla y el lugar; nunca la dirección, la cédula ni la foto del pago', function () {
        prender2c();
        expect($this->get('/tienda/productos/7558816?tasa=254')->json('abandoned'))->toBe(['on' => true]);
        guardar5a($this, ['address' => 'Urb. Las Acacias, calle 3', 'reference' => 'Frente a la panadería', 'id_number' => 'V-12345678',
            'receipt' => 'data:image/png;base64,QUJD', 'payment' => 'pago_movil', 'account' => '6.firma'])->assertNoContent();
        $d = StorefrontDraft::sole();

        expect($d->only(['name', 'phone', 'phone_last10', 'offer_id', 'units', 'variant_id', 'city_id', 'state', 'visitor_id', 'status']))
            ->toBe(['name' => 'María José Pérez', 'phone' => '+584141234567', 'phone_last10' => '4141234567', 'offer_id' => 32, 'units' => 2, 'variant_id' => null,
                'city_id' => 1, 'state' => null, 'visitor_id' => 'v-5a', 'status' => 'abierto'])
            ->and($d->code)->toMatch('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{10}$/')
            ->and($d->landing_url)->toContain('utm_campaign=120200000000001')
            ->and($d->last_activity_at)->not->toBeNull()
            // ni columnas ni datos de dirección, cédula o pago
            ->and(Schema::hasColumns('storefront_drafts', ['address', 'reference']))->toBeFalse()
            ->and(json_encode(DB::table('storefront_drafts')->first()))->not->toContain('Acacias')->not->toContain('12345678')->not->toContain('QUJD')
            ->not->toContain('firma')
            // 2C: solo la forma de pago («llegó al pago»)
            ->and($d->payment)->toBe('pago_movil');
    });

    it('uno por visitante y producto: lo actualiza (otra ciudad, la encomienda), y el mismo teléfono en otro navegador es el mismo', function () {
        prender5a();
        guardar5a($this);
        $this->travel(2)->minutes();
        guardar5a($this, ['city' => 2, 'offer' => 33]);
        $d = StorefrontDraft::sole();
        expect([$d->city_id, $d->offer_id, $d->units])->toBe([2, 33, 1])->and($d->last_activity_at->gt($d->created_at))->toBeTrue();

        guardar5a($this, ['city' => null, 'state' => 'Zulia']);
        expect(StorefrontDraft::sole()->only(['city_id', 'state']))->toBe(['city_id' => null, 'state' => 'Zulia']);

        guardar5a($this, ['visitor' => 'v-otro-navegador', 'phone' => '+58 414 1234567']);
        expect(StorefrontDraft::count())->toBe(1);
        // otra persona en la misma página: otro borrador
        guardar5a($this, ['visitor' => 'v-otra', 'phone' => '0424-7654321', 'name' => 'Pedro Gómez']);
        expect(StorefrontDraft::count())->toBe(2);
    });

    it('el que se fue y vuelve a escribir sin el código (su teléfono) sigue en el suyo: una persona cuenta una vez', function () {
        prender5a();
        guardar5a($this);
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar');
        $left = StorefrontDraft::sole()->abandoned_at;
        $this->travel(10)->minutes();
        guardar5a($this, ['city' => 2]); // vuelve a la página (sin el código), escribe y se va otra vez
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar');
        $d = StorefrontDraft::sole();

        expect([$d->status, $d->city_id])->toBe(['sin_terminar', 2])->and($d->abandoned_at->equalTo($left))->toBeTrue()
            ->and(StorefrontDrafts::card([7]))->toMatchArray(['drafts' => 1, 'abandoned' => 1, 'no_message' => 1, 'came_back' => 0]);

        // en ese navegador, otro teléfono es otra persona: otro borrador
        guardar5a($this, ['phone' => '0424-7654321', 'name' => 'Pedro Gómez']);
        expect(StorefrontDraft::count())->toBe(2);

        // y si pide (por Shopify), volvió solo: cuenta una vez, como «volvieron solos»
        pedidoShopify5a('+584141234567', 904);
        $this->artisan('tienda:sin-terminar');
        expect(StorefrontDraft::where('phone_last10', '4141234567')->sole()->only(['status', 'order_id']))->toBe(['status' => 'pidio', 'order_id' => 904])
            ->and(StorefrontDrafts::card([7]))->toMatchArray(['abandoned' => 1, 'came_back' => 1, 'ordered_first' => 0]);
    });

    it('sin un WhatsApp válido o con un nombre de menos de 3 letras, no guarda', function () {
        prender5a();
        guardar5a($this, ['phone' => '0212-5551234'])->assertNoContent();
        guardar5a($this, ['phone' => '0414-123'])->assertNoContent();
        guardar5a($this, ['name' => 'Ma'])->assertNoContent();
        expect(StorefrontDraft::count())->toBe(0);
    });

    it('un robot no guarda: el campo escondido, la firma mala, al instante o la firma de hace más de un día', function () {
        prender5a();
        $now = now()->timestamp;
        $old = now()->subDays(2)->timestamp;
        guardar5a($this, ['hp' => 'http://spam'])->assertNoContent();
        guardar5a($this, ['sig' => 'falsa'])->assertNoContent();
        guardar5a($this, ['ts' => $now, 'sig' => StorefrontRules::sign($now, (string) config('app.key'))])->assertNoContent();
        guardar5a($this, ['ts' => $old, 'sig' => StorefrontRules::sign($old, (string) config('app.key'))])->assertNoContent();
        expect(StorefrontDraft::count())->toBe(0);
    });

    it('otro producto o el formulario apagado: no guarda', function () {
        prender5a();
        guardar5a($this, ['p' => '999'])->assertNoContent();
        StorefrontCatalog::saveSettings(['enabled' => false]);
        guardar5a($this)->assertNoContent();
        expect(StorefrontDraft::count())->toBe(0);
    });

    it('tocó «CONFIRMAR PEDIDO» y no entró: queda bloqueado con su motivo (el primero) y nunca pasa a «sin terminar»', function () {
        prender5a();
        guardar5a($this);
        guardar5a($this, ['blocked' => 'send_failed']);
        guardar5a($this, ['blocked' => 'contact']);
        guardar5a($this, ['city' => 2]); // sigue escribiendo
        $d = StorefrontDraft::sole();
        expect([$d->status, $d->blocked_reason, $d->city_id])->toBe(['bloqueado', 'send_failed', 2]);

        $this->travel(20)->minutes();
        $this->artisan('tienda:sin-terminar')->assertSuccessful();
        expect(StorefrontDraft::sole()->status)->toBe('bloqueado')->and(StorefrontDraft::sole()->abandoned_at)->toBeNull();

        // un motivo que no es de la lista no bloquea
        guardar5a($this, ['visitor' => 'v-2', 'phone' => '0424-7654321', 'blocked' => 'inventado']);
        expect(StorefrontDraft::where('visitor_id', 'v-2')->value('status'))->toBe('abierto');
    });
});

describe('El formulario sin terminar (5A): «sin terminar», el pedido y el borrado', function () {
    it('a los 15 minutos sin tocarlo y sin pedido queda «sin terminar»; antes no; con un pedido de ese teléfono por otro lado, «pidió»', function () {
        prender5a();
        guardar5a($this);
        guardar5a($this, ['visitor' => 'v-b', 'phone' => '0424-7654321', 'name' => 'Pedro Gómez']);
        $this->travel(14)->minutes();
        $this->artisan('tienda:sin-terminar')->assertSuccessful();
        expect(StorefrontDraft::pluck('status')->all())->toBe(['abierto', 'abierto']);

        pedidoShopify5a('+584247654321');
        $this->travel(2)->minutes();
        $this->artisan('tienda:sin-terminar')->assertSuccessful();
        $a = StorefrontDraft::where('visitor_id', 'v-5a')->first();
        $b = StorefrontDraft::where('visitor_id', 'v-b')->first();

        expect($a->status)->toBe('sin_terminar')->and($a->abandoned_at)->not->toBeNull()->and($a->order_id)->toBeNull()
            ->and($b->status)->toBe('pidio')->and($b->order_id)->toBe(900)->and($b->ordered_at)->not->toBeNull()->and($b->abandoned_at)->toBeNull();
    });

    it('el que se fue y pide en los 7 días (por Shopify o el formulario) vuelve solo: «pidió», con cuándo se fue', function () {
        prender5a();
        guardar5a($this);
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar');
        $this->travel(1)->days();
        pedidoShopify5a('04141234567', 901);
        $this->artisan('tienda:sin-terminar');
        $d = StorefrontDraft::sole();

        expect([$d->status, $d->order_id])->toBe(['pidio', 901])->and($d->abandoned_at)->not->toBeNull();
    });

    it('si se pierde la marca de hasta dónde miró (se limpió la caché), mira los pedidos de los últimos 7 días', function () {
        prender5a();
        guardar5a($this);
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar');
        $this->travel(2)->hours();
        pedidoShopify5a('+58 414 123 4567', 903);
        Illuminate\Support\Facades\Cache::forget(App\Services\Storefront\StorefrontDrafts::CURSOR_KEY);
        $this->artisan('tienda:sin-terminar');

        expect(StorefrontDraft::sole()->only(['status', 'order_id']))->toBe(['status' => 'pidio', 'order_id' => 903]);
    });

    it('el pedido del formulario cierra el borrador de esa visita (y no lo cuenta como abandono)', function () {
        prender5a();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        guardar5a($this);
        pedido5a($this)->assertOk();
        $d = StorefrontDraft::sole();

        expect($d->status)->toBe('pidio')->and($d->order_id)->toBe(Order::first()->id)->and($d->abandoned_at)->toBeNull();
        $this->travel(20)->minutes();
        $this->artisan('tienda:sin-terminar');
        expect(StorefrontDraft::sole()->status)->toBe('pidio');
    });

    it('un borrador que llega cuando ese teléfono ya pidió ese producto no abre otro: ni «sin terminar» ni «bloqueado»', function () {
        prender5a();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        guardar5a($this);
        pedido5a($this)->assertOk();
        // corrigió su nombre justo antes de tocar «CONFIRMAR PEDIDO»: ese borrador llega cuando el pedido ya entró
        $this->travel(2)->seconds();
        guardar5a($this, ['name' => 'María José Pérez G'])->assertNoContent();
        // con pago móvil, el pedido entró pero la respuesta se perdió: a los 60 segundos la página dice «no se pudo enviar»
        $this->travel(60)->seconds();
        guardar5a($this, ['blocked' => 'send_failed'])->assertNoContent();
        guardar5a($this, ['blocked' => 'contact', 'visitor' => 'v-otro-navegador'])->assertNoContent();
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar')->assertSuccessful();

        expect(StorefrontDraft::sole()->only(['status', 'order_id', 'name']))->toBe(['status' => 'pidio', 'order_id' => Order::first()->id, 'name' => 'María José Pérez'])
            ->and(StorefrontDrafts::card([7]))->toMatchArray(['drafts' => 1, 'abandoned' => 0, 'no_message' => 0, 'ordered_first' => 1, 'blocked' => 0]);
    });

    it('sin borrador antes del pedido, el que llega después tampoco se guarda; otro teléfono sí, y pasada la media hora es otro pedido', function () {
        prender5a();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        pedido5a($this)->assertOk();
        $this->travel(2)->seconds();
        guardar5a($this);
        expect(StorefrontDraft::count())->toBe(0);

        // en la misma página, otra persona (otro teléfono): sí
        guardar5a($this, ['phone' => '0424-7654321', 'name' => 'Pedro Gómez']);
        expect(StorefrontDraft::sole()->phone_last10)->toBe('4247654321');

        // pasados los 30 minutos, el mismo teléfono ya no es el mismo pedido (el formulario haría uno nuevo): sí
        $this->travel(31)->minutes();
        guardar5a($this);
        expect(StorefrontDraft::where('phone_last10', '4141234567')->value('status'))->toBe('abierto');
    });

    it('el reenvío del mismo pedido cierra con él un borrador de ese teléfono que quedó abierto mientras el primero entraba', function () {
        prender5a();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        pedido5a($this)->assertOk();
        $stray = StorefrontDraft::create(['product_id' => 7, 'code' => 'K7P2QX9MHA', 'visitor_id' => 'v-5a', 'phone_last10' => '4141234567', 'phone' => '+584141234567',
            'name' => 'María José Pérez', 'status' => 'abierto', 'last_activity_at' => now()]);
        $this->travel(1)->minutes();
        expect(pedido5a($this)->assertOk()->json('duplicate'))->toBeTrue();

        expect($stray->fresh()->only(['status', 'order_id']))->toBe(['status' => 'pidio', 'order_id' => Order::first()->id])
            ->and(StorefrontOrder::count())->toBe(1)->and(StorefrontOrder::sole()->draft_id)->toBeNull();
    });

    it('a los 7 días se borran sus datos y la fila queda para los números', function () {
        prender5a();
        guardar5a($this, ['page' => 'https://solobrillo.com/products/solo-brillo?utm_campaign=120200000000001&fbclid=abc&variant=5',
            'referrer' => 'https://l.facebook.com/l.php?u=https%3A%2F%2Fsolobrillo.com&h=AT0xyz']);
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar');
        $this->travel(7)->days();
        $this->artisan('tienda:sin-terminar')->assertSuccessful();
        $d = StorefrontDraft::sole();

        expect($d->only(['name', 'phone', 'phone_last10', 'fbp', 'fbc', 'visitor_id']))
            ->toBe(['name' => null, 'phone' => null, 'phone_last10' => null, 'fbp' => null, 'fbc' => null, 'visitor_id' => null])
            ->and($d->erased_at)->not->toBeNull()->and($d->status)->toBe('sin_terminar')->and($d->abandoned_at)->not->toBeNull()
            // el clic de Meta (fbclid, el mismo de fbc) tampoco queda en sus direcciones; la página y su campaña sí, para los números
            ->and($d->landing_url)->toBe('https://solobrillo.com/products/solo-brillo?utm_campaign=120200000000001&utm_content=120210000000001')
            ->and($d->page_url)->toBe('https://solobrillo.com/products/solo-brillo?utm_campaign=120200000000001')
            ->and($d->referrer)->toBe('https://l.facebook.com')
            ->and(json_encode(DB::table('storefront_drafts')->first()))->not->toContain('fbclid')->not->toContain('v-5a')->not->toContain('AT0xyz');

        // ese navegador vuelve y escribe su WhatsApp: un borrador nuevo (la fila borrada no se une a nadie)
        guardar5a($this);
        expect(StorefrontDraft::count())->toBe(2)->and(StorefrontDraft::whereNotNull('erased_at')->sole()->name)->toBeNull();
    });
});

describe('El formulario sin terminar (5A): el enlace para volver', function () {
    beforeEach(function () {
        prender5a();
        guardar5a($this);
        $this->code = StorefrontDraft::sole()->code;
    });

    it('lleva a la misma página, con las marcas de su anuncio y el código después de #, y cuenta el toque', function () {
        $r = $this->get("/tienda/volver/{$this->code}")->assertRedirect();
        $d = StorefrontDraft::sole();

        expect($r->headers->get('Location'))->toBe("https://solobrillo.com/products/solo-brillo?utm_campaign=120200000000001&utm_content=120210000000001&fbclid=abc#nvf={$this->code}")
            ->and($d->opened_count)->toBe(1)->and($d->opened_at)->not->toBeNull()
            // en minúsculas también (un teclado que cambió las letras)
            ->and($this->get('/tienda/volver/' . strtolower($this->code))->headers->get('Location'))->toEndWith("#nvf={$this->code}");
    });

    it('un código inventado, uno vencido o con el interruptor apagado: la landing sin código; nunca a otra página', function () {
        expect($this->get('/tienda/volver/ZZZZZZZZZZ')->headers->get('Location'))->toBe('https://solobrillo.com');

        $this->travel(8)->days();
        expect($this->get("/tienda/volver/{$this->code}")->headers->get('Location'))->not->toContain('#nvf=')->toStartWith('https://solobrillo.com/products/solo-brillo');
        $this->travelBack();
        StorefrontCatalog::saveSettings(['abandoned_on' => false]);
        expect($this->get("/tienda/volver/{$this->code}")->headers->get('Location'))->not->toContain('#nvf=')
            ->and(StorefrontDraft::sole()->opened_count)->toBe(0);

        // una página que no es de «Direcciones de tu tienda» (la cambiaron después): a la primera dirección de la tienda
        StorefrontCatalog::saveSettings(['abandoned_on' => true]);
        DB::table('storefront_drafts')->update(['page_url' => 'https://otra.com/x', 'landing_url' => 'https://otra.com/x?utm_campaign=1']);
        expect($this->get("/tienda/volver/{$this->code}")->headers->get('Location'))->toBe('https://solobrillo.com');
    });

    it('los datos solo salen en los 30 minutos después del botón, hasta 5 veces, del mismo producto; nunca la dirección', function () {
        $prefill = fn (string $p = '7558816') => $this->get("/tienda/borrador/{$this->code}?p={$p}", ['Origin' => 'https://solobrillo.com']);
        $prefill()->assertNotFound();

        $this->get("/tienda/volver/{$this->code}");
        $r = $prefill()->assertOk();
        expect($r->json())->toBe(['name' => 'María José Pérez', 'phone' => '0414-1234567', 'offer' => 32, 'units' => 2, 'variant' => null, 'city' => 1, 'state' => null])
            ->and($r->headers->get('Access-Control-Allow-Origin'))->toBe('https://solobrillo.com')
            ->and($this->get("/tienda/borrador/{$this->code}?p=7558816", ['Origin' => 'https://otra.com'])->headers->get('Access-Control-Allow-Origin'))->toBeNull();
        $prefill('999')->assertNotFound();

        foreach (range(3, 5) as $i) {
            $prefill()->assertOk();
        }
        $prefill()->assertNotFound(); // la sexta
        expect(StorefrontDraft::sole()->prefill_count)->toBe(5);

        $this->travel(1)->hours();
        $this->get("/tienda/volver/{$this->code}");
        DB::table('storefront_drafts')->update(['prefill_count' => 0]);
        $this->travel(31)->minutes();
        $prefill()->assertNotFound();
    });

    it('si ya pidió, el código dice su pedido y no abre datos', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        pedido5a($this)->assertOk();
        $this->get("/tienda/volver/{$this->code}")->assertRedirect();

        expect($this->get("/tienda/borrador/{$this->code}?p=7558816")->assertOk()->json())->toBe(['ordered' => 'WEB-1']);
    });
});

describe('El formulario sin terminar (5A): el pedido recuperado sigue con su campaña', function () {
    beforeEach(function () {
        prender5a();
        guardar5a($this);
        $this->code = StorefrontDraft::sole()->code;
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar');
    });

    it('vuelve sin las marcas del anuncio (otro navegador): el pedido toma la campaña, las cookies de Meta y el borrador', function () {
        $this->sources->shouldReceive('record')->once()->withArgs(fn ($order, $payload) => str_contains((string) $payload['landing_site'], 'utm_campaign=120200000000001'));
        $this->intake->shouldReceive('finish');
        pedido5a($this, ['recover' => $this->code, 'visitor' => 'v-otro'])->assertOk();
        $front = StorefrontOrder::sole();
        $d = StorefrontDraft::sole();

        expect($front->draft_id)->toBe($d->id)->and($front->landing_url)->toContain('utm_campaign=120200000000001')
            ->and([$front->fbp, $front->fbc])->toBe(['fb.1.1.2', 'fb.1.1.abc'])
            // sin mensajes todavía (la 5B): volvió, pero no por un mensaje
            ->and([$d->status, $d->order_id])->toBe(['pidio', Order::first()->id])->and($d->ordered_at)->not->toBeNull();
    });

    it('con otro teléfono, el código no se une; con su propia campaña, la suya', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        pedido5a($this, ['recover' => $this->code, 'phone' => '0424-7654321', 'visitor' => 'v-otra'])->assertOk();
        expect(StorefrontOrder::sole()->draft_id)->toBeNull()->and(StorefrontDraft::sole()->status)->toBe('sin_terminar');

        pedido5a($this, ['recover' => $this->code, 'landing' => 'https://solobrillo.com/products/solo-brillo?utm_campaign=120200000000777'])->assertOk();
        $front = StorefrontOrder::latest('id')->first();
        expect($front->landing_url)->toContain('120200000000777')->and($front->draft_id)->toBe(StorefrontDraft::sole()->id)
            ->and(StorefrontDraft::sole()->status)->toBe('pidio');
    });

    it('un mensaje ya enviado (la 5B) lo deja «recuperado», con su nota en el historial; en «Pedidos del formulario», «↩ Recuperado»', function () {
        DB::table('storefront_drafts')->update(['sent' => json_encode([['n' => 1, 'template' => 'formulario_sin_terminar_1', 'at' => now()->toDateTimeString()]])]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        pedido5a($this, ['recover' => $this->code])->assertOk();

        expect(StorefrontDraft::sole()->status)->toBe('recuperado')
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_recovered')->value('description'))
            ->toBe('Pedido recuperado: volvió con el mensaje de WhatsApp del formulario sin terminar.');
        Sanctum::actingAs(User::find(1));
        expect($this->getJson('/api/store-form')->assertOk()->json('orders.0.recovered'))->toBeTrue();
    });
});

describe('El formulario sin terminar (5A): en «Formulario de la tienda»', function () {
    it('el interruptor (solo el Admin) se guarda con su auditoría; sin la clave (un panel viejo) no cambia', function () {
        Sanctum::actingAs(User::find(1));
        $s = $this->getJson('/api/store-form')->assertOk()->json('settings');
        expect($s['abandoned_on'])->toBeFalse();

        $saved = $this->putJson('/api/store-form/settings', ['abandoned_on' => true] + $s)->assertOk()->json('settings');
        expect($saved['abandoned_on'])->toBeTrue()
            ->and(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['storefront_abandoned'])
            ->and(json_decode((string) DB::table('inventory_audit_logs')->value('after'), true))->toBe(['abandoned_on' => true]);
        $this->putJson('/api/store-form/settings', array_diff_key($saved, ['abandoned_on' => 1]))->assertOk();
        expect(StorefrontCatalog::settings()['abandoned_on'])->toBeTrue()->and(DB::table('inventory_audit_logs')->count())->toBe(1);

        Sanctum::actingAs(User::find(2));
        $this->putJson('/api/store-form/settings', ['abandoned_on' => false] + $saved)->assertForbidden();
    });

    it('la tarjeta: abandonaron, recuperados y el grupo sin mensajes (con los que volvieron solos), de los últimos 7 días', function () {
        prender5a();
        foreach ([['v1', '0414-1111111'], ['v2', '0414-2222222'], ['v3', '0414-3333333'], ['v4', '0414-4444444']] as [$v, $p]) {
            guardar5a($this, ['visitor' => $v, 'phone' => $p]);
        }
        guardar5a($this, ['visitor' => 'v4', 'phone' => '0414-4444444', 'blocked' => 'limite']);
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar'); // v1, v2 y v3 se fueron; v4 tocó «Confirmar» y no entró
        pedidoShopify5a('04142222222', 902); // v2 vuelve solo
        $this->artisan('tienda:sin-terminar');
        Sanctum::actingAs(User::find(1));
        $card = $this->getJson('/api/store-form')->assertOk()->json('abandoned');

        expect($card)->toBe(['on' => true, 'days' => 7, 'drafts' => 4, 'abandoned' => 3, 'recovered' => 0, 'no_message' => 3, 'came_back' => 1,
            'ordered_first' => 0, 'blocked' => 1, 'blocked_ordered' => 0, 'pay_reached' => 0, 'pay_left' => 0, 'pay_left_ordered' => 0,
            'pay_blocked' => 0, 'pay_blocked_ordered' => 0]);
        // los de hace más de 7 días ya no cuentan
        $this->travel(8)->days();
        expect($this->getJson('/api/store-form')->json('abandoned.abandoned'))->toBe(0);
    });
});

// El formulario en 2 pasos, paso 2C (dueño, 21/12/2026; guias/trabajo/PLAN-FORMULARIO-DOS-PASOS.md): el borrador de quien llega al
// paso 2 («Realiza tu pago») queda «llegó al pago» (storefront_drafts.payment: solo la forma de pago, nunca la foto ni el teléfono
// del pago), la página lo refresca mientras paga (sin reloj para el cliente) y «Formularios sin terminar» los muestra aparte.
describe('2C: el borrador que llegó al pago', function () {
    it('guarda solo la forma de pago (el pago móvil); nunca la foto, el teléfono del pago ni la cuenta', function () {
        prender2c();
        guardar5a($this, ['payment' => 'pago_movil', 'payer_phone' => '0424 9998877', 'receipt' => 'data:image/png;base64,QUJD', 'account' => '6.firma']);
        $d = StorefrontDraft::sole();

        expect($d->payment)->toBe('pago_movil')
            ->and(json_encode(DB::table('storefront_drafts')->first()))->not->toContain('9998877')->not->toContain('QUJD')->not->toContain('firma')
            ->and(Schema::hasColumns('storefront_drafts', ['payer_phone', 'receipt']))->toBeFalse();
    });

    it('otra cosa no marca «llegó al pago», y una vez marcado no se borra (pudo haber pagado)', function () {
        prender2c();
        foreach (['cod', 'asesora', 'efectivo', ['pago_movil']] as $other) {
            guardar5a($this, ['payment' => $other]);
        }
        expect(StorefrontDraft::sole()->payment)->toBeNull();

        guardar5a($this, ['payment' => 'pago_movil']);
        guardar5a($this, ['payment' => null, 'city' => 2]); // volvió al paso 1 y cambió su ciudad
        guardar5a($this, ['payment' => 'cod', 'city' => 2]);
        $d = StorefrontDraft::sole();

        expect([$d->payment, $d->city_id])->toBe(['pago_movil', 2]);
    });

    it('mientras está en el paso 2, cada refresco (aunque nada cambie) lo mantiene abierto; sin refrescos, a los 15 minutos queda «sin terminar» con su marca', function () {
        prender2c();
        guardar5a($this, ['payment' => 'pago_movil']);
        foreach ([4, 4, 4, 4] as $min) { // la página manda el mismo borrador cada 4 minutos (y al salir al banco o al volver)
            $this->travel($min)->minutes();
            guardar5a($this, ['payment' => 'pago_movil']);
            $this->artisan('tienda:sin-terminar');
        }
        expect(StorefrontDraft::sole()->status)->toBe('abierto');

        // se quedó en el banco y el teléfono frenó la página: como cualquiera, a los 15 minutos queda «sin terminar» (qué mensaje le
        // toca lo decide n8n después: regla 93; aquí no cambia nada)
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar');
        $d = StorefrontDraft::sole();

        expect([$d->status, $d->payment])->toBe(['sin_terminar', 'pago_movil']);
    });

    it('la tarjeta los muestra aparte: llegaron al pago, se fueron en ese paso y de esos cuántos pidieron después', function () {
        prender2c();
        guardar5a($this, ['visitor' => 'v1', 'phone' => '0414-1111111', 'payment' => 'pago_movil']);
        guardar5a($this, ['visitor' => 'v2', 'phone' => '0414-2222222', 'payment' => 'pago_movil']);
        guardar5a($this, ['visitor' => 'v3', 'phone' => '0414-3333333']);
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar'); // los 3 se fueron; 2 de ellos en el paso 2
        pedidoShopify5a('04142222222', 905); // v2 vuelve y pide
        $this->artisan('tienda:sin-terminar');

        expect(StorefrontDrafts::card([7]))->toMatchArray(['drafts' => 3, 'abandoned' => 3, 'came_back' => 1,
            'pay_reached' => 2, 'pay_left' => 2, 'pay_left_ordered' => 1]);
        Sanctum::actingAs(User::find(1));
        expect($this->getJson('/api/store-form')->assertOk()->json('abandoned'))->toMatchArray(['pay_reached' => 2, 'pay_left' => 2, 'pay_left_ordered' => 1]);
    });

    it('(revisión) sin un pago que exista hoy en la tienda (pago anticipado y encomienda apagados) no marca «llegó al pago»', function () {
        prender5a(); // el borrador sí, el pago anticipado no (nace apagado) ni la encomienda
        guardar5a($this, ['payment' => 'pago_movil'])->assertNoContent();
        expect(StorefrontDraft::sole()->payment)->toBeNull();

        // con la encomienda prendida (se paga por adelantado) sí
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 1]);
        guardar5a($this, ['payment' => 'pago_movil']);
        expect(StorefrontDraft::sole()->payment)->toBe('pago_movil');
    });

    it('(revisión) la tarjeta cuenta aparte a los que llegaron al pago, tocaron «Confirmar» y no entraron (quedan «bloqueados»)', function () {
        prender2c();
        guardar5a($this, ['visitor' => 'v1', 'phone' => '0414-1111111', 'payment' => 'pago_movil', 'blocked' => 'send_failed']);
        guardar5a($this, ['visitor' => 'v2', 'phone' => '0414-2222222', 'payment' => 'pago_movil', 'blocked' => 'limite']);
        guardar5a($this, ['visitor' => 'v3', 'phone' => '0414-3333333', 'blocked' => 'stock']); // bloqueado sin llegar al pago
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar'); // los bloqueados nunca pasan a «sin terminar»
        pedidoShopify5a('04141111111', 906); // v1 pidió después (por WhatsApp, con una vendedora…)
        $this->artisan('tienda:sin-terminar');

        expect(StorefrontDrafts::card([7]))->toMatchArray(['blocked' => 3, 'abandoned' => 0, 'pay_reached' => 2, 'pay_left' => 0,
            'pay_blocked' => 2, 'pay_blocked_ordered' => 1]);
    });

    it('(revisión, riesgo documentado) un refresco de un borrador que ya quedó «sin terminar» no lo devuelve a «abierto»', function () {
        // Por eso «Escribirle por WhatsApp (n8n)» no se prende con el formulario en 2 pasos hasta la ficha de n8n del pago: a quien
        // vuelve del banco después de 15 minutos le podría llegar «Terminar mi pedido» mientras confirma (regla 93)
        prender2c();
        guardar5a($this, ['payment' => 'pago_movil']);
        $this->travel(16)->minutes();
        $this->artisan('tienda:sin-terminar');
        $at = StorefrontDraft::sole()->abandoned_at;
        $this->travel(1)->minutes();
        guardar5a($this, ['payment' => 'pago_movil']); // vuelve del banco: la página refresca su borrador
        $d = StorefrontDraft::sole();

        expect([$d->status, $d->payment])->toBe(['sin_terminar', 'pago_movil'])
            ->and($d->abandoned_at->equalTo($at))->toBeTrue()
            ->and($d->last_activity_at->gt($at))->toBeTrue();
    });

    it('la migración solo agrega la columna (nula) y se puede correr dos veces', function () {
        (require database_path('migrations/2026_12_21_120000_add_payment_to_storefront_drafts.php'))->up();

        expect(Schema::hasColumn('storefront_drafts', 'payment'))->toBeTrue()
            ->and(StorefrontDraft::create(['product_id' => 7, 'code' => 'ABCDEFGH23', 'status' => 'abierto'])->fresh()->payment)->toBeNull();
    });
});

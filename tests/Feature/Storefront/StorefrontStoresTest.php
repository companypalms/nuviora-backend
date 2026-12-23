<?php

use App\Models\Order;
use App\Models\StorefrontOrder;
use App\Models\User;
use App\Services\Orders\OrderIntake;
use App\Services\Orders\OrderSources;
use App\Services\Storefront\MetaCapi;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontDelivered;
use App\Services\Storefront\StorefrontRules;
use App\Services\StoreChat\StoreChatFacts;
use App\Services\StoreChat\StoreChatReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SinTerminarBase;

// El formulario por tienda (dueño, 22/12/2026; ficha guias/trabajo/PLAN-FORMULARIO-POR-TIENDA.md): Cervimax (producto 8) se vende
// en Meloon (tienda 5) con otro píxel; Solo Brillo (producto 7) sigue en «Tu tienda» (la 4). Cada pedido entra en su tienda, con su
// horario, y cada evento va al píxel de su tienda con su clave. Nunca se mezclan. Las claves de aquí son inventadas.

const PIXEL_A = '1111111111';
const PIXEL_B = '2222222222';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'America/Caracas')); // un martes de trabajo
    SinTerminarBase::armar(); // la tienda de prueba, con lo que lee la tarjeta «Formularios sin terminar» (Meta y n8n de mentira)
    Schema::table('shops', function ($t) {
        $t->boolean('auto_schedule_enabled')->default(false);
        $t->string('auto_open_at')->nullable();
        $t->string('auto_close_at')->nullable();
        $t->json('auto_open_days')->nullable();
    });
    DB::table('shops')->insert([
        ['id' => 5, 'name' => 'Meloon', 'auto_schedule_enabled' => true, 'auto_open_at' => '09:30', 'auto_close_at' => '16:00', 'auto_open_days' => '[1,2,3,4,5]'],
        ['id' => 6, 'name' => 'Tercera', 'auto_schedule_enabled' => false, 'auto_open_at' => null, 'auto_close_at' => null, 'auto_open_days' => null],
    ]);
    DB::table('products')->insert([
        ['id' => 8, 'title' => 'CERVIMAX', 'showable_name' => 'Cervimax', 'product_id' => 7764021, 'price' => 35, 'image' => 'https://cdn.shopify.com/c.jpg'],
        ['id' => 9, 'title' => 'SIN SHOPIFY', 'showable_name' => 'Sin Shopify', 'product_id' => null, 'price' => 10, 'image' => null],
    ]);
    DB::table('inventories')->insert([['warehouse_id' => 120, 'product_id' => 8, 'quantity' => 50], ['warehouse_id' => 121, 'product_id' => 8, 'quantity' => 50]]);
    StorefrontCatalog::saveSettings(['product_ids' => [7, 8], 'pixel_id' => PIXEL_A, 'capi_token' => 'EAAclave-falsa-A', 'capi_test_code' => 'TESTA']);

    $this->mock(OrderIntake::class)->shouldReceive('finish');
    $this->mock(OrderSources::class)->shouldReceive('record');
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
});

afterEach(fn () => Carbon::setTestNow());

/** Meloon con Cervimax, su píxel, su clave y su código. */
function meloon(array $x = []): void
{
    StorefrontCatalog::saveSettings(['stores' => [$x + ['shop_id' => 5, 'product_ids' => [8], 'pixel_id' => PIXEL_B, 'capi_token' => 'EAAclave-falsa-B', 'capi_test_code' => 'TESTB']]]);
}

function pedirT($test, string $p = '7764021', array $x = [])
{
    $ts = now()->subSeconds(10)->timestamp;

    return $test->call('POST', '/tienda/pedidos', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode($x + [
        'p' => $p, 'offer' => null, 'name' => 'María Pérez', 'phone' => '0414-1234567', 'city' => 1, 'address' => 'Calle 3, casa 12', 'express' => false,
        'rate' => '250', 'landing' => 'https://solobrillo.com/x', 'page' => 'https://solobrillo.com/x', 'hp' => '', 'ts' => $ts,
        'sig' => StorefrontRules::sign($ts, (string) config('app.key'))]));
}

/** Lo que salió hacia Meta: [evento, píxel, clave]. */
function haciaMeta(): array
{
    return Http::recorded(fn ($r) => str_contains($r->url(), '/events'))->map(function ($x) {
        preg_match('#/(\d+)/events\?access_token=([^&]+)#', $x[0]->url(), $m);

        return [$x[0]['data'][0]['event_name'], $m[1], urldecode($m[2])];
    })->values()->all();
}

/** «Purchase según cómo paga el cliente» en el producto, desde hoy. */
function alEntregar(int $product = 8): void
{
    \App\Services\Storefront\PurchaseModes::setProduct($product, true);
}

/** Lo que manda el panel: los ajustes que recibió, con estos cambios. */
function guardarT($test, array $x = [], array $sin = [])
{
    return $test->putJson('/api/store-form/settings', $x + array_diff_key($test->getJson('/api/store-form')->assertOk()->json('settings'), array_flip($sin)));
}

describe('Sin otras tiendas, todo como antes', function () {
    it('los dos productos van con «Tu tienda», su píxel y su clave', function () {
        $s = StorefrontCatalog::settings();
        expect(StorefrontCatalog::settingsFor(8))->toBe($s)
            ->and(StorefrontCatalog::settingsFor(null))->toBe($s)
            ->and(app(StorefrontCatalog::class)->config(\App\Models\Product::find(8), 250)['pixel']['id'])->toBe(PIXEL_A);

        pedirT($this)->assertOk()->assertJsonPath('after_hours', true)->assertJsonPath('hours', StorefrontCatalog::hours(4)['text']);
        expect(Order::first()->shop_id)->toBe(4)
            ->and(StorefrontCatalog::settingsForOrder(StorefrontOrder::first()))->toBe($s)
            ->and(haciaMeta())->toBe([['AddPaymentInfo', PIXEL_A, 'EAAclave-falsa-A'], ['Purchase', PIXEL_A, 'EAAclave-falsa-A']]);
    });

    it('un pedido de otra tienda cualquiera (o sin tienda) sigue yendo a «Tu tienda»', function () {
        pedirT($this)->assertOk();
        foreach ([6, null] as $shop) {
            Order::first()->forceFill(['shop_id' => $shop])->saveQuietly();
            expect(StorefrontCatalog::settingsForOrder(StorefrontOrder::first())['pixel_id'])->toBe(PIXEL_A);
        }
    });
});

describe('El pedido entra en la tienda de su producto', function () {
    it('Cervimax en Meloon y Solo Brillo en la de siempre, cada uno con su píxel en la página', function () {
        meloon();
        $this->get('/tienda/productos/7764021')->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('pixel.id', PIXEL_B);
        $this->get('/tienda/productos/7558816')->assertOk()->assertJsonPath('pixel.id', PIXEL_A);

        pedirT($this)->assertOk();
        pedirT($this, '7558816', ['offer' => 33])->assertOk();
        expect(Order::orderBy('id')->pluck('shop_id')->all())->toBe([5, 4]);
    });

    it('con el horario de su tienda: abierta o cerrada es la de Meloon, no la otra', function () {
        meloon();
        // abierta la 4, cerrada Meloon
        DB::table('business_days')->insert(['shop_id' => 4, 'date' => today()->toDateString(), 'open_at' => now()]);
        $r = pedirT($this)->assertOk()->assertJsonPath('after_hours', true);
        expect($r->json('hours'))->toBe(StorefrontCatalog::hours(5)['text'])->not->toBe(StorefrontCatalog::hours(4)['text']);
        pedirT($this, '7558816', ['offer' => 33])->assertOk()->assertJsonPath('after_hours', false)->assertJsonPath('hours', null);

        DB::table('business_days')->insert(['shop_id' => 5, 'date' => today()->toDateString(), 'open_at' => now()]);
        pedirT($this, '7764021', ['phone' => '04241234567'])->assertOk()->assertJsonPath('after_hours', false);
        // el reenvío de un pedido que entró cerrado lee el horario de la tienda de ese pedido, aunque el producto ya sea de otra
        StorefrontCatalog::saveSettings(['stores' => [['shop_id' => 5, 'product_ids' => [7]]]]);
        pedirT($this)->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('hours', StorefrontCatalog::hours(5)['text']);
    });

    it('desmarcar el producto y volverlo a marcar no lo devuelve a «Tu tienda»', function () {
        meloon();
        StorefrontCatalog::saveSettings(['product_ids' => [7]]);
        $this->get('/tienda/productos/7764021')->assertJsonPath('enabled', false);
        StorefrontCatalog::saveSettings(['product_ids' => [7, 8]]);
        $this->get('/tienda/productos/7764021')->assertJsonPath('pixel.id', PIXEL_B);
    });

    it('lo guardado 30 segundos no deja la tienda vieja: el cambio se ve en la siguiente visita', function () {
        $this->get('/tienda/productos/7764021')->assertJsonPath('pixel.id', PIXEL_A);
        meloon();
        $this->get('/tienda/productos/7764021')->assertJsonPath('pixel.id', PIXEL_B);
    });
});

describe('Cada evento al píxel de su tienda, con su clave', function () {
    it('al pedir: el «pedido hecho» y el Purchase', function () {
        meloon();
        pedirT($this)->assertOk();
        pedirT($this, '7558816', ['offer' => 33])->assertOk();

        expect(haciaMeta())->toBe([
            ['AddPaymentInfo', PIXEL_B, 'EAAclave-falsa-B'], ['Purchase', PIXEL_B, 'EAAclave-falsa-B'],
            ['AddPaymentInfo', PIXEL_A, 'EAAclave-falsa-A'], ['Purchase', PIXEL_A, 'EAAclave-falsa-A'],
        ]);
    });

    it('al entregar: a la tienda con la que entró, aunque el producto ya sea de otra', function () {
        meloon();
        alEntregar();
        pedirT($this)->assertOk();
        // Cervimax pasa a «Tu tienda» y Meloon se queda con Solo Brillo
        StorefrontCatalog::saveSettings(['stores' => [['shop_id' => 5, 'product_ids' => [7], 'pixel_id' => PIXEL_B]]]);
        StorefrontDelivered::handle(Order::first());

        expect(haciaMeta())->toBe([['AddPaymentInfo', PIXEL_B, 'EAAclave-falsa-B'], ['Purchase', PIXEL_B, 'EAAclave-falsa-B']]);
    });

    it('al revés: un pedido de «Tu tienda» no se va a Meloon cuando su producto pasa a Meloon', function () {
        alEntregar();
        pedirT($this)->assertOk();
        meloon();
        StorefrontDelivered::handle(Order::first());

        expect(haciaMeta())->toBe([['AddPaymentInfo', PIXEL_A, 'EAAclave-falsa-A'], ['Purchase', PIXEL_A, 'EAAclave-falsa-A']]);
    });

    it('sin clave o sin píxel en Meloon no se manda nada a ninguna parte (ni al pedir ni al entregar)', function (array $store) {
        meloon($store);
        alEntregar();
        pedirT($this)->assertOk();
        StorefrontDelivered::handle(Order::first());

        Http::assertNothingSent();
        expect((new MetaCapi())->send(StorefrontOrder::first()))->toBeNull()
            ->and(StorefrontOrder::first()->capi_status)->toBeNull();
    })->with(['sin clave' => [['capi_token' => null]], 'sin píxel' => [['pixel_id' => '']]]);

    it('Meloon con clave y «Tu tienda» sin ella: solo sale lo de Meloon', function () {
        StorefrontCatalog::saveSettings(['capi_token_clear' => true]);
        meloon();
        alEntregar();
        alEntregar(7);
        pedirT($this)->assertOk();
        pedirT($this, '7558816', ['offer' => 33])->assertOk();
        Order::orderBy('id')->get()->each(fn ($o) => StorefrontDelivered::handle($o));

        expect(haciaMeta())->toBe([['AddPaymentInfo', PIXEL_B, 'EAAclave-falsa-B'], ['Purchase', PIXEL_B, 'EAAclave-falsa-B']]);
    });

    it('una tienda que se quitó: sus pedidos no mandan nada; si vuelve, mandan otra vez a la suya', function () {
        meloon();
        alEntregar();
        pedirT($this)->assertOk();
        StorefrontCatalog::saveSettings(['stores' => []]);
        expect(StorefrontCatalog::settings()['past_shops'])->toBe([5]);
        StorefrontDelivered::handle(Order::first());
        Http::assertSentCount(1); // solo el «pedido hecho» de cuando entró

        // un pedido nuevo del mismo producto ya es de «Tu tienda»
        pedirT($this, '7764021', ['phone' => '04241234567'])->assertOk();
        expect(Order::latest('id')->first()->shop_id)->toBe(4)
            ->and(haciaMeta()[1])->toBe(['AddPaymentInfo', PIXEL_A, 'EAAclave-falsa-A']);

        meloon();
        expect(StorefrontCatalog::settings()['past_shops'])->toBe([]);
        StorefrontDelivered::handle(Order::first());
        expect(haciaMeta()[2])->toBe(['Purchase', PIXEL_B, 'EAAclave-falsa-B']);
    });

    it('un pedido sin tienda va por su producto', function () {
        meloon();
        pedirT($this)->assertOk();
        Order::first()->forceFill(['shop_id' => null])->saveQuietly();

        expect(StorefrontCatalog::settingsForOrder(StorefrontOrder::first())['pixel_id'])->toBe(PIXEL_B);
    });

    it('Meloon pasa a ser «Tu tienda»: trae su píxel, su clave y su código, y la anterior no cae en su píxel', function () {
        alEntregar();
        alEntregar(7);
        meloon();
        pedirT($this)->assertOk(); // de Meloon
        pedirT($this, '7558816', ['offer' => 33])->assertOk(); // de la 4
        StorefrontCatalog::saveSettings(['stores' => [], 'shop_id' => 5, 'pixel_id' => PIXEL_A, 'capi_test_code' => 'TESTA', 'capi_token' => '']);
        $s = StorefrontCatalog::settings();
        expect([$s['pixel_id'], StorefrontCatalog::capiToken(), $s['capi_test_code'], $s['past_shops']])->toBe([PIXEL_B, 'EAAclave-falsa-B', 'TESTB', [4]]);
        Order::orderBy('id')->get()->each(fn ($o) => StorefrontDelivered::handle($o));

        // los dos «pedido hecho» de cuando entraron y, al entregar, solo el de Meloon, a Meloon
        expect(array_slice(haciaMeta(), 2))->toBe([['Purchase', PIXEL_B, 'EAAclave-falsa-B']]);
    });

    it('las dos tiendas cambian de lugar: cada una sigue con lo suyo, y lo nuevo que se escriba manda', function () {
        meloon();
        StorefrontCatalog::saveSettings(['shop_id' => 5, 'stores' => [['shop_id' => 4, 'product_ids' => [7], 'pixel_id' => PIXEL_A]]]);
        $s = StorefrontCatalog::settings();
        expect([$s['pixel_id'], StorefrontCatalog::capiToken(), $s['past_shops']])->toBe([PIXEL_B, 'EAAclave-falsa-B', []])
            ->and([$s['stores'][0]['pixel_id'], StorefrontCatalog::capiToken($s['stores'][0])])->toBe([PIXEL_A, 'EAAclave-falsa-A']);

        StorefrontCatalog::saveSettings(['shop_id' => 4, 'stores' => [], 'pixel_id' => '3333333333', 'capi_token' => 'EAAclave-falsa-C']);
        $s = StorefrontCatalog::settings();
        expect([$s['pixel_id'], StorefrontCatalog::capiToken(), $s['past_shops']])->toBe(['3333333333', 'EAAclave-falsa-C', [5]]);
    });

    it('«Tu tienda» pasa a una que nunca fue otra tienda: el píxel y la clave quedan, como siempre', function () {
        meloon();
        StorefrontCatalog::saveSettings(['shop_id' => 6]);
        $s = StorefrontCatalog::settings();
        expect([$s['pixel_id'], StorefrontCatalog::capiToken(), $s['past_shops']])->toBe([PIXEL_A, 'EAAclave-falsa-A', []]);
    });
});

/** Guardar con la versión anterior (.269): lee y escribe solo «storefront_form», sin las otras tiendas. */
function guardarConLaAnterior(array $x = []): void
{
    $row = fn () => DB::table('settings')->where('key', 'storefront_form');
    $old = StorefrontRules::settings($x + json_decode($row()->value('value'), true));
    $row()->update(['value' => json_encode(array_diff_key($old, ['stores' => 1, 'past_shops' => 1]))]);
    StorefrontCatalog::refresh();
}

describe('Volver a la versión anterior y regresar', function () {
    it('las otras tiendas van en su propia fila, y solo si hay (o hubo) alguna', function () {
        $value = fn (string $key) => DB::table('settings')->where('key', $key)->value('value');
        expect($value('storefront_stores'))->toBeNull()->and($value('storefront_form'))->not->toContain('"stores"');
        meloon();
        expect($value('storefront_form'))->not->toContain('"stores"')->not->toContain('past_shops')
            ->and(json_decode($value('storefront_stores'), true)['stores'][0]['shop_id'])->toBe(5)
            ->and($value('storefront_stores'))->not->toContain('EAAclave');
        StorefrontCatalog::saveSettings(['stores' => []]);
        expect(json_decode($value('storefront_stores'), true))->toMatchArray(['stores' => [], 'past_shops' => [5]]);
    });

    it('guardar con la anterior no borra las otras tiendas ni las que se quitaron: al regresar, cada pedido va a lo suyo', function () {
        meloon();
        StorefrontCatalog::saveSettings(['stores' => [['shop_id' => 5, 'product_ids' => [8]], ['shop_id' => 6, 'product_ids' => [7]]]]);
        StorefrontCatalog::saveSettings(['stores' => [['shop_id' => 5, 'product_ids' => [8], 'pixel_id' => PIXEL_B, 'capi_test_code' => 'TESTB']]]);
        $before = StorefrontCatalog::settings();
        guardarConLaAnterior(['express_usd' => 7]);
        expect(StorefrontCatalog::settings())->toBe(array_replace($before, ['express_usd' => 7.0]))
            ->and($before['past_shops'])->toBe([6]);

        pedirT($this)->assertOk();
        expect(Order::first()->shop_id)->toBe(5)
            ->and(haciaMeta())->toBe([['AddPaymentInfo', PIXEL_B, 'EAAclave-falsa-B'], ['Purchase', PIXEL_B, 'EAAclave-falsa-B']]);
    });

    it('con la anterior, «Tu tienda» pasó a ser una de las otras: no queda dos veces, manda lo de «Meta» y la de antes se recuerda', function () {
        alEntregar();
        alEntregar(7);
        meloon();
        pedirT($this)->assertOk(); // de Meloon
        pedirT($this, '7558816', ['offer' => 33])->assertOk(); // de la 4
        guardarConLaAnterior(['shop_id' => 5, 'pixel_id' => '3333333333', 'capi_token' => Crypt::encryptString('EAAclave-falsa-C')]);
        $check = function () {
            $s = StorefrontCatalog::settings();
            expect([$s['shop_id'], $s['stores'], $s['past_shops'], $s['pixel_id'], StorefrontCatalog::capiToken()])->toBe([5, [], [4], '3333333333', 'EAAclave-falsa-C']);
        };
        $check();
        StorefrontCatalog::saveSettings(['express_usd' => 7]); // y guardando ya con esta versión, igual
        $check();
        Order::orderBy('id')->get()->each(fn ($o) => StorefrontDelivered::handle($o));
        expect(array_slice(haciaMeta(), 2))->toBe([['Purchase', '3333333333', 'EAAclave-falsa-C']]);
    });

    it('con la anterior solo cambió «Tu tienda», con el mismo píxel y clave: los pedidos de la de antes siguen a su píxel', function () {
        meloon();
        pedirT($this, '7558816', ['offer' => 33])->assertOk(); // de la 4
        guardarConLaAnterior(['shop_id' => 5]);
        $s = StorefrontCatalog::settings();
        expect([$s['stores'], $s['past_shops'], StorefrontCatalog::settingsForOrder(StorefrontOrder::first())['pixel_id']])->toBe([[], [], PIXEL_A]);
    });

    it('si una de las dos filas no se puede guardar, no se guarda ninguna', function () {
        meloon();
        $before = StorefrontCatalog::settings();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$fail) {
            if ($fail && str_starts_with($sql, 'update') && str_contains(json_encode($bindings), 'past_shops')) {
                throw new RuntimeException('falla');
            }
        });
        expect(fn () => StorefrontCatalog::saveSettings(['shop_id' => 5, 'stores' => []]))->toThrow(RuntimeException::class, 'falla');
        $fail = false;
        expect(StorefrontCatalog::settings())->toBe($before);
    });
});

describe('«Tu tienda» fue otra tienda y después pasa a una tercera', function () {
    beforeEach(function () {
        alEntregar();
        meloon();
        pedirT($this)->assertOk(); // de Meloon, con el píxel B
        StorefrontCatalog::saveSettings(['shop_id' => 5, 'stores' => []]);
    });

    it('con otro píxel u otra clave: sus pedidos pendientes no van al de la tercera', function (array $meta) {
        StorefrontCatalog::saveSettings(['shop_id' => 6] + $meta);
        expect(StorefrontCatalog::settings()['past_shops'])->toBe([4, 5]);
        StorefrontDelivered::handle(Order::first());
        expect(haciaMeta())->toBe([['AddPaymentInfo', PIXEL_B, 'EAAclave-falsa-B']]);
    })->with(['otro píxel' => [['pixel_id' => '3333333333']], 'otra clave' => [['capi_token' => 'EAAclave-falsa-C']], 'los dos' => [['pixel_id' => '3333333333', 'capi_token' => 'EAAclave-falsa-C']]]);

    it('con el mismo píxel y la misma clave (aunque se vuelva a escribir), como siempre', function () {
        StorefrontCatalog::saveSettings(['shop_id' => 6, 'pixel_id' => PIXEL_B, 'capi_token' => 'EAAclave-falsa-B']);
        expect(StorefrontCatalog::settings()['past_shops'])->toBe([4]);
        StorefrontDelivered::handle(Order::first());
        expect(haciaMeta()[1])->toBe(['Purchase', PIXEL_B, 'EAAclave-falsa-B']);
    });
});

it('si nunca hubo otras tiendas, cambiar «Tu tienda» con otro píxel sigue como siempre', function () {
    StorefrontCatalog::saveSettings(['shop_id' => 6, 'pixel_id' => PIXEL_B, 'capi_token' => 'EAAclave-falsa-B']);
    expect(StorefrontCatalog::settings()['past_shops'])->toBe([])
        ->and(DB::table('settings')->where('key', 'storefront_stores')->exists())->toBeFalse();
});

describe('Los ajustes del panel', function () {
    beforeEach(fn () => Sanctum::actingAs(User::find(1)));

    it('se guardan y vuelven sin ninguna clave (ni cifrada) y sin las tiendas quitadas; la auditoría tampoco las lleva', function () {
        $r = guardarT($this, ['stores' => [['shop_id' => 5, 'product_ids' => [8], 'pixel_id' => PIXEL_B, 'capi_token' => 'EAAclave-falsa-B', 'capi_test_code' => 'TESTB']]])->assertOk();
        $public = [['shop_id' => 5, 'product_ids' => [8], 'pixel_id' => PIXEL_B, 'capi_test_code' => 'TESTB', 'capi_set' => true,
            'capi_rev' => $r->json('settings.stores.0.capi_rev')]];
        $get = $this->getJson('/api/store-form')->assertOk();
        $raw = StorefrontCatalog::settings();
        $log = DB::table('inventory_audit_logs')->where('action', 'storefront_stores')->first();

        expect($r->json('settings.stores'))->toBe($public)->and($get->json('settings.stores'))->toBe($public)
            ->and($get->json('settings.pixel_id'))->toBe(PIXEL_A)
            ->and(StorefrontCatalog::capiToken(StorefrontCatalog::settingsFor(8)))->toBe('EAAclave-falsa-B')
            ->and(StorefrontCatalog::capiToken())->toBe('EAAclave-falsa-A')
            ->and(json_decode($log->after, true)['new_key_shops'])->toBe([5]);
        $texts = [$r->getContent(), $get->getContent(), $log->before . $log->after . $log->reason,
            $this->putJson('/api/store-form/sin-terminar', ['daily_max' => 50])->assertOk()->getContent(), $this->get('/tienda/productos/7764021')->getContent()];
        foreach ($texts as $text) {
            expect($text)->not->toContain('EAAclave')->not->toContain($raw['capi_token'])->not->toContain($raw['stores'][0]['capi_token'])
                ->not->toContain('"capi_token"')->not->toContain('past_shops');
        }
        // guardar lo mismo no deja otra línea
        guardarT($this)->assertOk();
        expect(DB::table('inventory_audit_logs')->where('action', 'storefront_stores')->count())->toBe(1);
    });

    it('un panel viejo que no manda «stores» (y los guardados de otra parte) dejan las que estaban', function () {
        meloon();
        $before = StorefrontCatalog::settings()['stores'];
        guardarT($this, ['express_usd' => 3], ['stores'])->assertOk();
        $this->putJson('/api/store-form/sin-terminar', ['daily_max' => 50])->assertOk();
        StorefrontCatalog::saveSettings(['abandoned_on' => true]);

        expect(StorefrontCatalog::settings()['stores'])->toBe($before)
            ->and(StorefrontCatalog::settings()['express_usd'])->toBe(3.0);
        // y tampoco deja poner como «Tu tienda» una que ya es otra
        guardarT($this, ['shop_id' => 5], ['stores'])->assertStatus(422)->assertJsonPath('message', '«Meloon» no puede ser «Tu tienda» y otra tienda a la vez: elige una distinta.');
    });

    it('una pantalla abierta desde antes no borra una tienda que no conocía: pide recargar', function () {
        meloon();
        $before = StorefrontCatalog::settings()['stores'];
        $message = 'Las otras tiendas cambiaron en otra pantalla. Recarga esta página y vuelve a hacer el cambio: así no se borra nada de lo guardado.';
        guardarT($this, ['stores' => [['shop_id' => 6, 'product_ids' => [7]]], 'stores_loaded' => []])->assertStatus(422)->assertJsonPath('message', $message);
        guardarT($this, ['stores' => [], 'stores_loaded' => [['shop_id' => 6] + StorefrontCatalog::publicSettings(StorefrontCatalog::settings())['stores'][0]]])->assertStatus(422)->assertJsonPath('message', $message);
        guardarT($this, ['stores' => [], 'stores_loaded' => [5]])->assertStatus(422); // sin decir lo que conocía de ella
        expect(StorefrontCatalog::settings()['stores'])->toBe($before);
        // con las que sí están guardadas, se guarda
        guardarT($this, ['stores' => [], 'stores_loaded' => $this->getJson('/api/store-form')->json('settings.stores')])->assertOk()
            ->assertJsonPath('settings.stores', [])->assertJsonMissingPath('settings.stores_loaded');
    });

    it('dos pantallas con la misma tienda: la vieja no devuelve los productos, el píxel, el código ni la clave de antes', function (array $change) {
        meloon();
        $old = $this->getJson('/api/store-form')->json('settings.stores');
        meloon($change); // la otra pantalla guarda
        $before = StorefrontCatalog::settings()['stores'];
        $mine = [['pixel_id' => '4444444444'] + array_diff_key($old[0], ['capi_set' => 1, 'capi_rev' => 1])];
        guardarT($this, ['stores' => $mine, 'stores_loaded' => $old])->assertStatus(422)->assertJsonPath('message',
            'Las otras tiendas cambiaron en otra pantalla. Recarga esta página y vuelve a hacer el cambio: así no se borra nada de lo guardado.');
        expect(StorefrontCatalog::settings()['stores'])->toBe($before);
        // al recargar, sí; y sin decir lo que conocía, como antes
        guardarT($this, ['stores' => $mine, 'stores_loaded' => $this->getJson('/api/store-form')->json('settings.stores')])->assertOk()->assertJsonPath('settings.stores.0.pixel_id', '4444444444');
        guardarT($this, ['stores' => $mine])->assertOk();
    })->with([
        'los productos' => [['product_ids' => [7, 8]]], 'el píxel' => [['pixel_id' => '3333333333']], 'el código' => [['capi_test_code' => 'OTRO']],
        'la clave borrada' => [['capi_token_clear' => true]], 'solo otra clave' => [['capi_token' => 'EAAclave-falsa-C']],
    ]);

    it('dos pantallas: el orden de las tiendas y de los productos no cuenta, y guardar otra cosa en medio tampoco', function () {
        StorefrontCatalog::saveSettings(['stores' => [['shop_id' => 5, 'product_ids' => [8], 'capi_token' => 'EAAclave-falsa-B'], ['shop_id' => 6, 'product_ids' => [7]]]]);
        StorefrontCatalog::saveSettings(['stores' => [['shop_id' => 5, 'product_ids' => [8, 7]]]]);
        StorefrontCatalog::saveSettings(['stores' => [['shop_id' => 5, 'product_ids' => [8, 7]], ['shop_id' => 6, 'product_ids' => []]]]);
        $loaded = $this->getJson('/api/store-form')->json('settings.stores');
        $loaded[0]['product_ids'] = [7, 8];
        StorefrontCatalog::saveSettings(['abandoned_daily_max' => 50]);
        guardarT($this, ['stores' => [], 'stores_loaded' => array_reverse($loaded)])->assertOk();
    });

    it('una tienda ya quitada no se pone como «Tu tienda» con el píxel o la clave de la anterior', function () {
        meloon();
        guardarT($this, ['stores' => []])->assertOk();
        $message = '«Meloon» fue otra tienda y su píxel y su clave ya no están guardados: escríbelos en «Meta» (o borra los que hay) antes de ponerla como «Tu tienda». Los de ahora son de otra tienda.';
        guardarT($this, ['shop_id' => 5])->assertStatus(422)->assertJsonPath('message', $message);
        guardarT($this, ['shop_id' => 5, 'pixel_id' => PIXEL_B])->assertStatus(422);
        guardarT($this, ['shop_id' => 5, 'capi_token' => 'EAAclave-falsa-B'])->assertStatus(422);
        guardarT($this, ['shop_id' => 5, 'pixel_id' => PIXEL_B, 'capi_token' => 'EAAclave-falsa-B'])->assertOk()->assertJsonPath('settings.pixel_id', PIXEL_B);
        expect(StorefrontCatalog::capiToken())->toBe('EAAclave-falsa-B')->and(StorefrontCatalog::settings()['past_shops'])->toBe([4]);
        // y borrando lo que hay, también
        guardarT($this, ['shop_id' => 4, 'pixel_id' => '', 'capi_token_clear' => true])->assertOk()->assertJsonPath('settings.capi_set', false);
    });

    it('la clave se queda con su tienda: sin escribirla sigue, se cambia, se borra, y nunca pasa a otra', function () {
        meloon();
        $key = fn (int $i = 0) => StorefrontCatalog::capiToken(StorefrontCatalog::settings()['stores'][$i]);
        guardarT($this)->assertOk();
        expect($key())->toBe('EAAclave-falsa-B');
        // otra tienda delante: cada clave con su tienda, no con su lugar en la lista
        guardarT($this, ['stores' => [['shop_id' => 6, 'product_ids' => [7]], ['shop_id' => 5, 'product_ids' => [8], 'capi_token' => null]]])->assertOk();
        expect($key(0))->toBeNull()->and($key(1))->toBe('EAAclave-falsa-B');
        guardarT($this, ['stores' => [['shop_id' => 5, 'product_ids' => [8], 'capi_token' => 'EAAclave-falsa-C']]])->assertOk();
        expect($key())->toBe('EAAclave-falsa-C');
        // la misma línea con otra tienda: entra sin clave
        guardarT($this, ['stores' => [['shop_id' => 6, 'product_ids' => [8]]]])->assertOk()->assertJsonPath('settings.stores.0.capi_set', false);
        expect($key())->toBeNull();
        guardarT($this, ['stores' => [['shop_id' => 5, 'product_ids' => [8], 'capi_token' => 'EAAclave-falsa-B']]])->assertOk();
        guardarT($this, ['stores' => [['shop_id' => 5, 'product_ids' => [8], 'capi_token_clear' => true]]])->assertOk()->assertJsonPath('settings.stores.0.capi_set', false);
        expect($key())->toBeNull();
    });

    it('no se guarda mal puesta, y dice por qué', function (array $stores, string $message) {
        guardarT($this, ['stores' => $stores])->assertStatus(422)->assertJsonPath('message', $message);
        expect(StorefrontCatalog::settings()['stores'])->toBe([]);
    })->with([
        'la misma que «Tu tienda»' => [[['shop_id' => 4, 'product_ids' => [8]]], '«Solo brillo» no puede ser «Tu tienda» y otra tienda a la vez: elige una distinta.'],
        'dos veces' => [[['shop_id' => 5, 'product_ids' => [8]], ['shop_id' => 5, 'product_ids' => [7]]], '«Meloon» está dos veces: déjala una sola vez.'],
        'un producto en dos' => [[['shop_id' => 5, 'product_ids' => [8]], ['shop_id' => 6, 'product_ids' => [8]]], '«Cervimax» está en dos tiendas («Meloon» y «Tercera»): déjalo en una sola.'],
        'sin productos' => [[['shop_id' => 5, 'product_ids' => []]], 'Elige qué productos se venden en «Meloon», o quita esa tienda.'],
        'sin unir a Shopify' => [[['shop_id' => 5, 'product_ids' => [9]]], 'Uno de los productos de la otra tienda no está unido a Shopify todavía: pásale su link a tu asistente.'],
        'una tienda que no existe' => [[['shop_id' => 99, 'product_ids' => [8]]], 'Elige cuál es la otra tienda.'],
        'un producto que no existe' => [[['shop_id' => 5, 'product_ids' => [99]]], 'Uno de los productos de la otra tienda ya no está en el sistema: quítalo.'],
        'un píxel con letras' => [[['shop_id' => 5, 'product_ids' => [8], 'pixel_id' => 'abc']], 'El número del píxel de la otra tienda lleva solo números (de 6 a 20).'],
        'más de 3' => [array_fill(0, 4, ['shop_id' => 5, 'product_ids' => [8]]), 'Puedes tener hasta 3 tiendas más.'],
    ]);

    it('cada pedido dice su tienda y si esa tienda manda a Meta', function () {
        meloon(['capi_token' => null, 'capi_test_code' => '']);
        pedirT($this)->assertOk();
        pedirT($this, '7558816', ['offer' => 33])->assertOk();
        $orders = fn () => array_map(fn ($o) => [$o['shop'], $o['capi_on'], $o['capi_test']], $this->getJson('/api/store-form')->assertOk()->json('orders'));
        expect($orders())->toBe([['Solo brillo', true, true], ['Meloon', false, false]]);
        meloon();
        expect($orders()[1])->toBe(['Meloon', true, true]);
        Order::where('shop_id', 5)->first()->forceFill(['shop_id' => null])->saveQuietly();
        expect($orders()[1])->toBe([null, true, true]);
    });

    it('«Probar el Purchase al entregar» usa el código, el píxel y la clave de la tienda del pedido', function () {
        meloon(['capi_test_code' => '']);
        alEntregar();
        pedirT($this)->assertOk();
        $id = StorefrontOrder::first()->id;
        // «Tu tienda» tiene su código, pero este pedido es de Meloon
        $this->postJson("/api/store-form/orders/{$id}/test-purchase")->assertStatus(422)
            ->assertJsonPath('message', 'Primero pon el «Código de prueba de eventos» de Meta y guarda.');
        meloon();
        $this->postJson("/api/store-form/orders/{$id}/test-purchase")->assertOk();

        expect(haciaMeta())->toBe([['AddPaymentInfo', PIXEL_B, 'EAAclave-falsa-B'], ['Purchase', PIXEL_B, 'EAAclave-falsa-B']])
            ->and(Http::recorded()->last()[0]['test_event_code'])->toBe('TESTB');
        meloon(['capi_token_clear' => true]);
        $this->postJson("/api/store-form/orders/{$id}/test-purchase")->assertStatus(422)
            ->assertJsonPath('message', 'Falta el número del píxel o la clave de la API de conversiones.');
    });
});

it('«La tasa de hoy»: cada tienda la suya, y el chat usa la de la tienda de su producto', function () {
    Sanctum::actingAs(User::find(1));
    expect($this->getJson('/api/store-form')->json('store_rate_checks'))->toBe([]);
    meloon();
    $this->get('/tienda/productos/7558816?tasa=240')->assertOk();
    expect($this->getJson('/api/store-form')->json('store_rate_checks.0.page'))->toBeNull();
    $this->get('/tienda/productos/7764021?tasa=300')->assertOk();
    $r = $this->getJson('/api/store-form')->assertOk();

    expect(Cache::get(StorefrontCatalog::PAGE_RATE_KEY)['rate'])->toBe(240.0)
        ->and($r->json('rate_check.page'))->toEqual(240.0)->and($r->json('rate_check.off'))->toBeFalse()
        ->and($r->json('store_rate_checks'))->toHaveCount(1)
        ->and($r->json('store_rate_checks.0.shop_id'))->toBe(5)->and($r->json('store_rate_checks.0.shop'))->toBe('Meloon')
        ->and($r->json('store_rate_checks.0.page'))->toEqual(300.0)->and($r->json('store_rate_checks.0.off'))->toBeTrue()
        ->and(array_keys($r->json('store_rate_checks.0')))->toBe(['shop_id', 'shop', ...array_keys($r->json('rate_check'))]);

    $rate = fn (?int $id) => StoreChatFacts::rate(null, CarbonImmutable::now(), $id ? \App\Models\Product::find($id) : null)['rate'];
    expect([$rate(8), $rate(7), $rate(null)])->toBe([300.0, 240.0, 240.0]);
});

it('la tasa de «Chat de la tienda»: una línea por cada otra tienda, con la de su landing', function () {
    $rates = fn () => (new ReflectionMethod(StoreChatReport::class, 'storeRates'))->invoke(app(StoreChatReport::class), CarbonImmutable::now());
    expect($rates())->toBe([]);
    meloon();
    $this->get('/tienda/productos/7558816?tasa=240')->assertOk();
    expect($rates()[0]['used'])->toBe('system'); // su landing todavía no mandó la suya: no se toma la de la otra
    $this->get('/tienda/productos/7764021?tasa=300')->assertOk();
    expect($rates())->toHaveCount(1)->and($rates()[0])->toMatchArray(['shop_id' => 5, 'shop' => 'Meloon', 'used' => 'saved', 'used_rate' => 300.0]);
});

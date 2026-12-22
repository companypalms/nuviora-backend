<?php

use App\Models\Order;
use App\Models\StorefrontOrder;
use App\Services\Assignment\AssignOrderService;
use App\Services\Orders\CourierZone;
use App\Services\Orders\OrderIntake;
use App\Services\Orders\OrderSources;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontOrders;
use App\Services\Storefront\StorefrontRules;
use App\Services\WebhookService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TiendaBase;

// Nunca «Agotado» (dueño, 22/12/2026; ficha guias/trabajo/PLAN-FORMULARIO-NUNCA-AGOTADO.md, paso B), el servidor. Solo Brillo
// (producto 7) con delivery en Distrito Capital (1, almacén 120), Carabobo (2, almacén 121) y Aragua (3, su centro: 130). Las
// encomiendas salen siempre primero de Distrito Capital y también puede mandarlas Carabobo; Aragua no.

const RECIBO_NA = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

const OFERTA_1 = 33;
const OFERTA_2 = 32;
const OFERTA_3 = 31;

beforeEach(function () {
    TiendaBase::armar();
    (require database_path('migrations/2026_12_16_120000_create_storefront_sold_out_table.php'))->up();
    Schema::table('orders', fn ($t) => $t->unsignedBigInteger('warehouse_id')->nullable());
    Schema::create('company_accounts', fn ($t) => [$t->id(), $t->string('name'), $t->string('icon')->nullable(), $t->string('method')->nullable(), $t->string('currency')->nullable(),
        $t->unsignedBigInteger('statement_source_id')->nullable(), $t->unsignedBigInteger('financial_account_id')->nullable(), $t->json('details')->nullable(),
        $t->boolean('is_active')->default(true), $t->boolean('takes_orders')->default(true), $t->timestamps()]);
    Schema::create('order_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('method'), $t->decimal('amount', 10, 2),
        $t->decimal('rate', 14, 4)->nullable(), $t->string('reference')->nullable(), $t->decimal('usd_rate', 14, 4)->nullable(), $t->decimal('eur_rate', 14, 4)->nullable(),
        $t->decimal('binance_usd_rate', 14, 4)->nullable(), $t->timestamps()]);
    Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path'), $t->string('original_name')->nullable(),
        $t->string('file_sha256')->nullable(), $t->string('image_dhash')->nullable(), $t->timestamps()]);
    Schema::create('receipt_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('payment_receipt_id')->nullable(), $t->unsignedBigInteger('order_id'), $t->string('status'),
        $t->text('error')->nullable(), $t->timestamp('reviewed_at')->nullable(), $t->timestamps()]);
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    DB::table('company_accounts')->insert(['id' => 6, 'name' => 'Pago móvil de prueba', 'method' => 'pago_movil', 'currency' => 'VES', 'details' => '[]']);
    DB::table('statuses')->insert(['id' => 6, 'description' => 'Sin Stock']);
    Storage::fake('public');
    Bus::fake(); // la revisión del comprobante llamaría a OpenAI

    StorefrontCatalog::saveSettings(['prepaid_enabled' => true, 'advisor_enabled' => true, 'courier_enabled' => true, 'courier_origin_city_id' => 1,
        'courier_city_ids' => [2], 'courier_dropoff' => ['MRW' => 'https://maps.app.goo.gl/mrw-caracas', 'Zoom' => '']]);
    $this->mock(OrderSources::class)->shouldReceive('record');
    $this->mock(OrderIntake::class)->shouldReceive('finish');
});

/** Lo que hay del producto en Distrito Capital, Carabobo y Aragua. */
function hayNA(int $capital, int $carabobo, int $aragua = 0): void
{
    foreach ([120 => $capital, 121 => $carabobo, 130 => $aragua] as $warehouse => $n) {
        DB::table('inventories')->updateOrInsert(['warehouse_id' => $warehouse, 'product_id' => 7], ['quantity' => $n]);
    }
    Cache::flush();
}

/** Con tallas: almacén => [L, XL] (el producto, de sobra). */
function tallasNA(array $byWarehouse): void
{
    DB::table('product_variants')->insertOrIgnore([['id' => 70, 'product_id' => 7, 'title' => 'L', 'is_active' => true], ['id' => 71, 'product_id' => 7, 'title' => 'XL', 'is_active' => true]]);
    hayNA(50, 50, 50);
    DB::table('inventory_variants')->delete();
    foreach ($byWarehouse as $w => [$l, $xl]) {
        DB::table('inventory_variants')->insert([['warehouse_id' => $w, 'product_id' => 7, 'variant_id' => 70, 'quantity' => $l], ['warehouse_id' => $w, 'product_id' => 7, 'variant_id' => 71, 'quantity' => $xl]]);
    }
    Cache::flush();
}

/** La Toalla (producto 8) como venta extra; almacén => cuántas. */
function toallaNA(array $byWarehouse): void
{
    DB::table('products')->insertOrIgnore(['id' => 8, 'title' => 'TOALLA', 'showable_name' => 'Toalla', 'product_id' => 7558900, 'price' => 10]);
    DB::table('inventory_lots')->insert(['product_id' => 8, 'received_at' => '2026-12-01 10:00:00', 'unit_cost_usd' => 5, 'cost_source' => 'purchase']);
    DB::table('storefront_extras')->updateOrInsert(['product_id' => 7], ['extra_product_id' => 8, 'units' => 1, 'discount_pct' => 0, 'is_active' => true]);
    DB::table('inventories')->where('product_id', 8)->delete();
    foreach ($byWarehouse as $w => $n) {
        DB::table('inventories')->insert(['warehouse_id' => $w, 'product_id' => 8, 'quantity' => $n]);
    }
    StorefrontCatalog::refresh();
    Cache::flush();
}

function configNA($test): array
{
    return $test->get('/tienda/productos/7558816?tasa=250')->assertOk()->json();
}

function mandarNA($test, array $x = [], string $url = '/tienda/pedidos')
{
    static $n = 1000000;
    $ts = now()->subSeconds(10)->timestamp;

    return $test->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode($x + [
        'p' => '7558816', 'offer' => OFERTA_1, 'name' => 'María Pérez', 'phone' => '0414' . $n++, 'city' => 1, 'address' => 'Calle 3, casa 12', 'express' => false,
        'rate' => '250', 'landing' => 'https://solobrillo.com/x', 'page' => 'https://solobrillo.com/x', 'hp' => '', 'ts' => $ts,
        'sig' => StorefrontRules::sign($ts, (string) config('app.key'))]));
}

/** Una encomienda (pagada antes); $from: la ciudad con delivery donde vive. */
function encomiendaNA(?int $from = null, array $x = []): array
{
    return $x + ['city' => null, 'address' => null, 'payment' => 'pago_movil', 'receipt' => RECIBO_NA, 'from_city' => $from,
        'courier' => ['company' => 'MRW', 'office_text' => 'MRW Centro, Maracay', 'state' => 'Aragua', 'id_number' => 'V-12345678']];
}

/** Lo que puede pedir hoy un cliente de Aragua (o del resto del país), probando todo contra el servidor. */
function valeNA($test, array $x = []): array
{
    Cache::flush(); // el tope de revisiones por minuto de una conexión
    $out = [];
    foreach (['cod', 'pago_movil', 'asesora'] as $pay) {
        $out["casa:{$pay}"] = mandarNA($test, $x + ['city' => 3, 'payment' => $pay], '/tienda/revisar')->status() === 200;
    }
    foreach (['pago_movil', 'asesora'] as $pay) {
        $out["encomienda:{$pay}"] = mandarNA($test, ['payment' => $pay] + encomiendaNA(3, $x), '/tienda/revisar')->status() === 200;
    }

    return array_keys(array_filter($out));
}

describe('nunca «Agotado»: la tabla del dueño, casilla por casilla', function () {
    it('un cliente de una ciudad con delivery (Aragua): lo que vale según dónde hay, con 1 y con 2 unidades', function (int $capital, int $carabobo, int $aragua, int $offer, array $vale) {
        hayNA($capital, $carabobo, $aragua);

        expect(valeNA($this, ['offer' => $offer]))->toBe($vale);
    })->with([
        'hay en su ciudad' => [0, 0, 1, OFERTA_1, ['casa:cod', 'casa:pago_movil', 'casa:asesora']],
        'hay en su ciudad y en otra: también vale la encomienda que ya aceptó' => [5, 0, 1, OFERTA_1, ['casa:cod', 'casa:pago_movil', 'casa:asesora', 'encomienda:pago_movil', 'encomienda:asesora']],
        'solo en la ciudad de siempre' => [1, 0, 0, OFERTA_1, ['encomienda:pago_movil', 'encomienda:asesora']],
        'solo en otra que manda encomiendas' => [0, 1, 0, OFERTA_1, ['encomienda:pago_movil', 'encomienda:asesora']],
        'en ninguna parte: a domicilio y solo al recibir' => [0, 0, 0, OFERTA_1, ['casa:cod']],
        'su ciudad alcanza para 1 y no para 2; otra sí' => [0, 2, 1, OFERTA_2, ['encomienda:pago_movil', 'encomienda:asesora']],
        'nadie alcanza para 2 (1 y 1 no suman)' => [1, 1, 1, OFERTA_2, ['casa:cod']],
    ]);

    it('lo mismo con tallas: manda la talla que eligió', function (array $stock, int $size, int $offer, array $vale) {
        tallasNA($stock);

        expect(valeNA($this, ['offer' => $offer, 'variant' => $size]))->toBe($vale);
    })->with([
        'su talla está en su ciudad' => [[130 => [1, 0]], 70, OFERTA_1, ['casa:cod', 'casa:pago_movil', 'casa:asesora']],
        'su ciudad tiene otra talla; la suya, Carabobo' => [[130 => [5, 0], 121 => [0, 2]], 71, OFERTA_2, ['encomienda:pago_movil', 'encomienda:asesora']],
        'su talla no está en ninguna' => [[130 => [5, 0], 120 => [5, 0], 121 => [5, 0]], 71, OFERTA_1, ['casa:cod']],
    ]);

    it('resto del país: encomienda si alguna alcanza; si ninguna, no se ofrece y no entra', function () {
        hayNA(0, 1, 9); // Aragua tiene, pero no manda encomiendas
        expect(configNA($this)['courier']['stock']['all'])->toBe(1)
            ->and(mandarNA($this, encomiendaNA(), '/tienda/revisar')->status())->toBe(200);

        hayNA(0, 0, 9);
        $r = mandarNA($this, ['payment' => 'asesora'] + encomiendaNA());
        expect(configNA($this)['courier'])->toBeNull()
            ->and($r->status())->toBe(422)->and($r->json('now.courier'))->toBeNull()->and($r->json('stock'))->toBeTrue()->and($r->json('courier'))->toBeTrue()
            ->and(Order::count())->toBe(0);
    });

    it('con las encomiendas apagadas, sin stock en su ciudad se pide igual, solo al recibir', function () {
        StorefrontCatalog::saveSettings(['courier_enabled' => false]);
        hayNA(50, 50, 0);

        expect(configNA($this)['courier'])->toBeNull()
            ->and(mandarNA($this, ['city' => 3])->status())->toBe(200)
            ->and(mandarNA($this, ['city' => 3, 'payment' => 'pago_movil'], '/tienda/revisar')->status())->toBe(422);
    });
});

describe('nunca «Agotado»: lo que recibe la página', function () {
    it('las encomiendas se apagan con la página abierta: sin pagar, la opción que sigue; ya pagada, entra con su nota y no se cuenta', function () {
        hayNA(5, 0, 0);
        StorefrontCatalog::saveSettings(['courier_enabled' => false]);
        Cache::flush();
        foreach (['/tienda/revisar', '/tienda/pedidos'] as $url) {
            mandarNA($this, encomiendaNA(3, ['payment' => 'asesora', 'receipt' => null]), $url)->assertStatus(422)
                ->assertJson(['fields' => ['where'], 'stock' => true, 'courier' => true, 'now' => ['courier' => null]]);
        }
        expect(Order::count())->toBe(0)->and(DB::table('storefront_sold_out')->count())->toBe(0);

        mandarNA($this, encomiendaNA(3))->assertOk();
        $o = Order::latest('id')->first();
        $log = DB::table('order_activity_logs')->where('order_id', $o->id)->pluck('description')->implode(' ');
        expect((int) $o->city_id)->toBe(1)->and(StorefrontOrder::latest('id')->first()->payment)->toBe('pago_movil')
            ->and($log)->toContain('Las encomiendas se apagaron mientras el cliente pagaba')->not->toContain('Se agotó');
    });

    it('la encomienda de un cliente con delivery en su ciudad la guarda en el pedido (cuenta ahí); la del resto del país, no', function () {
        (require database_path('migrations/2026_12_22_100000_add_courier_from_city_to_orders.php'))->up();
        (require database_path('migrations/2026_12_22_100000_add_courier_from_city_to_orders.php'))->up(); // dos veces: no la toca
        app()->forgetInstance('schema-check:orders.courier_from_city_id');
        hayNA(5, 0, 0);
        mandarNA($this, encomiendaNA(3))->assertOk();
        $o = Order::latest('id')->first();
        expect([(int) $o->city_id, (int) $o->courier_from_city_id])->toBe([1, 3]);

        mandarNA($this, encomiendaNA())->assertOk();
        $o = Order::latest('id')->first();
        expect((bool) $o->courier_shipment)->toBeTrue()->and($o->courier_from_city_id)->toBeNull();

        mandarNA($this)->assertOk(); // a domicilio
        expect(Order::latest('id')->first()->courier_from_city_id)->toBeNull();
    });

    it('sin la columna todavía (el código llegó antes que la migración), el pedido entra igual', function () {
        hayNA(5, 0, 0);
        mandarNA($this, encomiendaNA(3))->assertOk();
        expect(Order::count())->toBe(1)->and(Schema::hasColumn('orders', 'courier_from_city_id'))->toBeFalse();
    });

    it('la encomienda guarda, como dato, la ciudad con delivery del cliente', function () {
        hayNA(5, 0, 0);
        mandarNA($this, encomiendaNA(3))->assertOk();
        $p = json_decode(DB::table('order_activity_logs')->where('action', 'storefront_courier')->value('properties'), true);
        expect($p)->toBe(['from_city_id' => 3, 'ship_city_id' => 1]);
    });

    it('todas las ciudades con delivery, con su estado; las encomiendas, lo más que tiene alguna de las que las mandan; nada agotado', function () {
        hayNA(1, 40, 0);
        $c = configNA($this);

        expect($c['never_sold_out'])->toBeTrue()
            ->and($c['cities'])->toBe([
                ['id' => 3, 'name' => 'Aragua', 'stock' => ['all' => 0, 'sizes' => []], 'state' => 'Aragua'],
                ['id' => 2, 'name' => 'Carabobo', 'stock' => ['all' => 3, 'sizes' => []], 'state' => 'Carabobo'], // tope: la oferta más grande
                ['id' => 1, 'name' => 'Distrito Capital', 'stock' => ['all' => 1, 'sizes' => []], 'state' => 'Distrito Capital'],
            ])
            ->and($c['courier'])->toBe(['companies' => ['MRW', 'Zoom'], 'stock' => ['all' => 3, 'sizes' => []], 'city_id' => 1])
            ->and([$c['show_sold_out'], $c['cities_out'], $c['courier_out'], $c['available'], $c['no_stock_ok']])->toBe([false, [], null, true, false]);
        foreach (StorefrontRules::NEVER_SOLD_OUT_TEXTS as $k) {
            expect($c['texts'])->toHaveKey($k);
        }

        hayNA(0, 0, 0);
        $c = configNA($this);
        // available sigue diciendo que no hay: la página nueva lo muestra igual; una de antes, en caché, no sale con la lista vacía
        expect([count($c['cities']), $c['courier'], $c['available'], $c['never_sold_out']])->toBe([3, null, false, true]);
    });

    it('con tallas y venta extra: lo más de cada talla, y stock_x en 0 donde la venta extra no se vende', function () {
        tallasNA([120 => [1, 0], 121 => [0, 2], 130 => [0, 0]]);
        toallaNA([120 => 5, 121 => 5]);
        $c = configNA($this);
        expect($c['courier']['stock']['sizes'])->toBe(['70' => 1, '71' => 2])->and($c['courier']['stock_x']['sizes'])->toBe(['70' => 1, '71' => 2]);

        DB::table('product_city_availability')->insert(['product_id' => 8, 'city_id' => 2, 'is_available' => false]);
        StorefrontCatalog::refresh();
        expect(configNA($this)['courier']['stock_x']['sizes'])->toBe(['70' => 1, '71' => 0]);
    });

    it('recién publicado, con los textos que guardó el código de antes, la página recibe los nuevos', function () {
        configNA($this);
        $key = 'storefront:base:7:' . (Cache::get('storefront:version') ?? 0);
        $base = Cache::get($key);
        Cache::put($key, ['texts' => array_diff_key($base['texts'], array_flip(StorefrontRules::NEVER_SOLD_OUT_TEXTS))] + $base, 30);

        expect(configNA($this)['texts']['courier_city_notice'])->toBe(StorefrontRules::TEXTS['courier_city_notice']);
    });

    it('lo que ve la página y lo que decide el servidor es lo mismo', function (int $capital, int $carabobo, int $aragua) {
        hayNA($capital, $carabobo, $aragua);
        $c = configNA($this);
        $stock = array_column($c['cities'], 'stock', 'id');
        foreach ([OFERTA_1 => 1, OFERTA_2 => 2, OFERTA_3 => 3] as $offer => $units) {
            // la cuenta de la página: su ciudad, y las encomiendas como si fueran un solo lugar (0)
            $mode = StorefrontRules::deliveryMode(3, $units, null, [3 => $stock[3], 0 => $c['courier']['stock'] ?? null], [0])['mode'];
            $vale = valeNA($this, ['offer' => $offer]);
            expect(match (true) { in_array('casa:pago_movil', $vale, true) => 'home', in_array('casa:cod', $vale, true) => 'home_no_stock', default => 'courier' })->toBe($mode);
        }
    })->with([[0, 0, 0], [1, 2, 0], [2, 1, 1], [0, 3, 2], [9, 9, 3]]);
});

describe('nunca «Agotado»: el pedido', function () {
    it('sin stock en ninguna parte entra al recibir, en su ciudad, sin pagar y sin nota de agotado; la venta extra no', function () {
        hayNA(0, 0, 0);
        toallaNA([130 => 5]);
        $r = mandarNA($this, ['city' => 3, 'extra' => true, 'extra_id' => 8])->assertStatus(422);
        expect($r->json('extra_stock'))->toBeTrue()->and($r->json('now.cities.0'))->toBe(['id' => 3, 'stock' => ['all' => 0, 'sizes' => []], 'stock_x' => ['all' => 0, 'sizes' => []]]);

        mandarNA($this, ['city' => 3])->assertOk();
        $order = Order::first();
        expect((int) $order->city_id)->toBe(3)->and($order->prepaid_at)->toBeNull()->and((bool) $order->courier_shipment)->toBeFalse()
            ->and(StorefrontOrder::first()->payment)->toBe('cod')
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_sold_out')->exists())->toBeFalse();
    });

    it('la encomienda sale de la ciudad de siempre si alcanza, aunque otra tenga más; con su oficina de entrega', function () {
        hayNA(1, 40);
        mandarNA($this, encomiendaNA())->assertOk();

        expect((int) Order::first()->city_id)->toBe(1)->and(Order::first()->location)->toBe('https://maps.app.goo.gl/mrw-caracas')
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_courier')->value('description'))->toEndWith('Sale de Distrito Capital.');
    });

    it('si la de siempre no alcanza, sale de la otra: su ciudad, su agencia, sin la oficina de entrega, y el registro dice por qué', function () {
        hayNA(1, 2);
        mandarNA($this, encomiendaNA(3, ['offer' => OFERTA_2]))->assertOk();
        $order = Order::first();

        expect([(int) $order->city_id, (int) $order->agency_id])->toBe([2, 21])->and((int) StorefrontOrder::first()->city_id)->toBe(2)
            ->and($order->location)->toBeNull()->and($order->prepaid_at)->not->toBeNull()
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_courier')->value('description'))
            ->toEndWith('Sale de Carabobo. El cliente está en Aragua: ahí no había, va por encomienda.');
    });

    it('from_city que no es una ciudad con delivery no se usa; con stock en la suya no dice que no había', function () {
        hayNA(5, 5, 5);
        mandarNA($this, encomiendaNA(4))->assertOk();
        mandarNA($this, encomiendaNA(3))->assertOk();

        expect(DB::table('order_activity_logs')->where('action', 'storefront_courier')->orderBy('id')->pluck('description')->map(fn ($d) => explode('Sale de ', $d)[1])->all())
            ->toBe(['Distrito Capital.', 'Distrito Capital. El cliente está en Aragua.']);
    });

    it('con la venta extra, primero la ciudad que tiene las dos cosas en un mismo almacén', function () {
        hayNA(5, 5);
        toallaNA([121 => 3]);
        mandarNA($this, encomiendaNA(null, ['extra' => true, 'extra_id' => 8]))->assertOk();
        expect((int) Order::first()->city_id)->toBe(2)->and(DB::table('order_products')->count())->toBe(2);

        // sin marcarla, la de siempre
        mandarNA($this, encomiendaNA())->assertOk();
        expect((int) Order::latest('id')->first()->city_id)->toBe(1);
    });

    it('dos clientes por la última: el segundo no entra al recibir, ve la encomienda, la acepta y entra; el pago nunca se cambia solo', function () {
        hayNA(0, 5, 1);
        configNA($this); // la página la guardó un minuto: el pedido y «now» miran sin caché
        mandarNA($this, ['city' => 3])->assertOk();
        DB::table('inventories')->where('warehouse_id', 130)->update(['quantity' => 0]);

        $r = mandarNA($this, ['city' => 3])->assertStatus(422);
        expect($r->json())->toBe(['ok' => false, 'fields' => ['where'], 'stock' => true, 'city' => 'Aragua', 'courier' => false, 'now' => [
            'cities' => [['id' => 3, 'stock' => ['all' => 0, 'sizes' => []]], ['id' => 2, 'stock' => ['all' => 3, 'sizes' => []]], ['id' => 1, 'stock' => ['all' => 0, 'sizes' => []]]],
            'courier' => ['companies' => ['MRW', 'Zoom'], 'stock' => ['all' => 3, 'sizes' => []], 'city_id' => 1]]])
            ->and(Order::count())->toBe(1);

        mandarNA($this, encomiendaNA(3))->assertOk();
        expect(Order::count())->toBe(2)->and((int) Order::latest('id')->first()->city_id)->toBe(2);
    });

    it('se agotó mientras pagaba: el que ya pagó entra pagado con la nota de siempre (a domicilio, en su ciudad; la encomienda, en la de siempre)', function () {
        hayNA(0, 5, 0);
        mandarNA($this, ['city' => 3, 'payment' => 'pago_movil', 'receipt' => RECIBO_NA])->assertOk();
        hayNA(0, 0, 0);
        mandarNA($this, encomiendaNA(3))->assertOk();

        expect(Order::orderBy('id')->pluck('city_id')->map(fn ($c) => (int) $c)->all())->toBe([3, 1])
            ->and(Order::whereNull('prepaid_at')->count())->toBe(0)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_sold_out')->orderBy('id')->pluck('description')->all())
            ->toBe(['Se agotó en Aragua mientras el cliente pagaba: ofrécele esperar o devuélvele el pago.', 'Se agotó en Distrito Capital mientras el cliente pagaba: ofrécele esperar o devuélvele el pago.']);
    });
});

describe('nunca «Agotado»: el alta deja el pedido en la agencia y el estado correctos', function () {
    beforeEach(function () {
        Schema::table('city_agency', fn ($t) => $t->decimal('weight', 5, 2)->nullable());
        Schema::table('users', fn ($t) => $t->json('agency_schedule')->nullable());
        Schema::table('warehouses', fn ($t) => $t->boolean('is_main')->default(false));
        Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->string('reference_type')->nullable(), $t->unsignedBigInteger('reference_id')->nullable(), $t->string('movement_type')->nullable(), $t->integer('quantity')->default(0)]);
        // el almacén principal del sistema tiene de sobra: nada de aquí lo debe mirar
        DB::table('warehouses')->insert([['id' => 1, 'user_id' => null, 'is_main' => true]]);
        DB::table('inventories')->insert(['warehouse_id' => 1, 'product_id' => 7, 'quantity' => 500]);
        // otra agencia en Carabobo
        DB::table('users')->insert(['id' => 22, 'names' => 'Otra', 'role_id' => 3]);
        DB::table('warehouses')->insert([['id' => 122, 'user_id' => 22, 'is_main' => false]]);
        DB::table('city_agency')->insert(['city_id' => 2, 'agency_id' => 22]);
        $this->mock(WebhookService::class)->shouldReceive('triggerOrderStatus');
        $assigner = $this->mock(AssignOrderService::class);
        $assigner->shouldReceive('assignOne')->andReturn(null);
        $assigner->shouldReceive('isBusinessOpen')->andReturn(true);
        app()->instance(OrderIntake::class, new OrderIntake()); // el de verdad
    });

    /** [ciudad, agencia, almacén, estado] del último pedido. */
    function comoQuedoNA(): array
    {
        $o = DB::table('orders')->orderByDesc('id')->first();

        return [(int) $o->city_id, $o->agency_id !== null ? (int) $o->agency_id : null, $o->warehouse_id !== null ? (int) $o->warehouse_id : null,
            DB::table('statuses')->where('id', $o->status_id)->value('description')];
    }

    it('la encomienda desde Carabobo queda en la agencia que la tiene, «Nuevo», aunque no sea la principal ni esté en su horario', function () {
        hayNA(0, 0);
        DB::table('inventories')->insert(['warehouse_id' => 122, 'product_id' => 7, 'quantity' => 4]);
        DB::table('users')->where('id', 22)->update(['agency_schedule' => json_encode(['1' => null, '2' => null, '3' => null, '4' => null, '5' => null, '6' => null, '7' => null])]);

        mandarNA($this, encomiendaNA(3))->assertOk();
        expect(comoQuedoNA())->toBe([2, 22, null, 'Nuevo']);
    });

    it('sin stock en ninguna parte: «Sin Stock», en la agencia de su ciudad', function () {
        hayNA(0, 0);
        mandarNA($this, ['city' => 2])->assertOk();
        expect(comoQuedoNA())->toBe([2, 21, null, 'Sin Stock']);
    });

    it('la agencia de su ciudad no tiene bodega: «Sin Stock» igual, aunque el almacén principal del sistema tenga', function () {
        DB::table('warehouses')->where('user_id', 21)->delete();
        hayNA(0, 0);
        mandarNA($this, ['city' => 2])->assertOk();
        expect(comoQuedoNA())->toBe([2, 21, null, 'Sin Stock']);
    });

    it('en una ciudad con centro logístico y sin agencias se mira su centro, no el almacén principal', function () {
        hayNA(0, 0, 0);
        mandarNA($this, ['city' => 3])->assertOk();
        expect(comoQuedoNA())->toBe([3, null, 130, 'Sin Stock']);

        hayNA(0, 0, 5);
        DB::table('inventories')->where('warehouse_id', 1)->update(['quantity' => 0]);
        mandarNA($this, ['city' => 3])->assertOk();
        expect(comoQuedoNA())->toBe([3, null, 130, 'Nuevo']);
    });

    it('la agencia principal desactivada no se queda con el pedido', function () {
        DB::table('users')->where('id', 21)->update(['deactivated_at' => now()]);
        hayNA(0, 9); // lo suyo no cuenta
        mandarNA($this, ['city' => 2])->assertOk();
        expect(comoQuedoNA())->toBe([2, 22, null, 'Sin Stock']);
    });
});

describe('nunca «Agotado»: en testeo, el conteo, los ajustes y el interruptor', function () {
    it('un producto en testeo sigue como antes (todas sus ciudades, al recibir) y sus encomiendas salen de cualquiera de las marcadas', function () {
        DB::table('product_profiles')->insert(['product_id' => 7, 'phase' => 'testing']);
        hayNA(0, 2, 0);
        $c = configNA($this);
        expect([$c['never_sold_out'], $c['no_stock_ok'], count($c['cities']), $c['courier']['stock']['all']])->toBe([false, true, 3, 2])
            ->and($c['cities'][0])->not->toHaveKey('state');

        // hay en Carabobo, pero en Aragua se pide igual a domicilio, solo al recibir
        expect(mandarNA($this, ['city' => 3])->status())->toBe(200)
            ->and(mandarNA($this, ['city' => 3, 'payment' => 'pago_movil'], '/tienda/revisar')->assertStatus(422)->json())->not->toHaveKey('now');
        mandarNA($this, encomiendaNA())->assertOk();
        expect((int) Order::latest('id')->first()->city_id)->toBe(2);
    });

    it('se cuenta en silencio, también con «Mostrar lo agotado» apagado; el rechazo, en la ciudad del cliente y una sola vez', function () {
        StorefrontCatalog::saveSettings(['show_sold_out' => false]);
        hayNA(0, 5, 0);
        $contado = fn () => DB::table('storefront_sold_out')->orderBy('city_id')->get()->mapWithKeys(fn ($r) => ["{$r->variant_id}|{$r->city_id}" => (int) $r->count])->all();
        $toca = fn () => $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['p' => '7558816', 'kinds' => [], 'soldout' => [['v' => 0, 'c' => 3], ['v' => 0, 'c' => 2]]]));

        mandarNA($this, ['city' => 3])->assertStatus(422); // lo rechaza y lo cuenta
        $toca(); // la página lo manda al ver que ahí ya no hay: es la misma persona
        mandarNA($this, ['city' => 3])->assertStatus(422);
        expect($contado())->toBe(['0|3' => 1]);
        $toca(); // otra persona, de la misma conexión
        expect($contado())->toBe(['0|3' => 2]);

        // la encomienda de quien vive en Aragua que tampoco se puede: su ciudad ya se contó; sin ciudad, la de siempre
        hayNA(0, 0, 0);
        mandarNA($this, ['payment' => 'asesora'] + encomiendaNA(3))->assertStatus(422);
        mandarNA($this, ['payment' => 'asesora'] + encomiendaNA())->assertStatus(422);
        expect($contado())->toBe(['0|1' => 1, '0|3' => 3]); // Cache::flush de hayNA olvida la conexión: por eso suma
    });

    it('las ciudades que mandan encomiendas: la de siempre primero; al cambiarla, la de antes no se queda marcada sola', function () {
        $s = StorefrontCatalog::settings();
        expect($s['courier_city_ids'])->toBe([1, 2])->and(StorefrontCatalog::courierOrigins($s))->toBe([1, 2])->and(CourierZone::originIds())->toBe([1, 2]);

        StorefrontCatalog::saveSettings(['courier_city_ids' => []]);
        StorefrontCatalog::saveSettings(['courier_origin_city_id' => 2]); // un panel viejo no manda las casillas
        expect(StorefrontCatalog::settings()['courier_city_ids'])->toBe([2]);

        StorefrontCatalog::saveSettings(['courier_city_ids' => [3, 2]]);
        expect(CourierZone::originIds())->toBe([2, 3]);
        StorefrontCatalog::saveSettings(['never_sold_out' => false]);
        expect(CourierZone::originIds())->toBe([2])->and(StorefrontCatalog::courierOrigins(StorefrontCatalog::settings()))->toBe([2]);
        StorefrontCatalog::saveSettings(['never_sold_out' => true, 'courier_enabled' => false]);
        expect(StorefrontCatalog::courierOrigins(StorefrontCatalog::settings()))->toBe([]);
    });

    it('apagado, todo como en la .270: solo donde hay, lo agotado se ve, las encomiendas solo de la de siempre y sin stock no entra', function () {
        StorefrontCatalog::saveSettings(['never_sold_out' => false]);
        hayNA(0, 5, 0);
        $c = configNA($this);
        expect([$c['never_sold_out'], $c['show_sold_out'], $c['courier'], $c['courier_out']])->toBe([false, true, null, ['city_id' => 1]])
            ->and($c['cities'])->toBe([['id' => 2, 'name' => 'Carabobo', 'stock' => ['all' => 3, 'sizes' => []]]])
            ->and($c['cities_out'])->toBe([['id' => 3, 'name' => 'Aragua'], ['id' => 1, 'name' => 'Distrito Capital']]);

        expect(mandarNA($this, ['city' => 3])->assertStatus(422)->json())->toBe(['ok' => false, 'fields' => ['where'], 'stock' => true, 'city' => 'Aragua', 'courier' => false])
            ->and(mandarNA($this, ['payment' => 'asesora'] + encomiendaNA(3))->assertStatus(422)->json('city'))->toBe('Distrito Capital');
        // ya pagada, entra en la de siempre
        mandarNA($this, encomiendaNA(3))->assertOk();
        expect((int) Order::first()->city_id)->toBe(1)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_courier')->value('description'))->toEndWith('Sale de Distrito Capital.');

        hayNA(0, 0, 0);
        expect(configNA($this)['available'])->toBeFalse();
    });

    it('una página vieja (no manda from_city ni entiende now) no se rompe: el mismo 422 de siempre y su encomienda entra', function () {
        hayNA(0, 5, 0);
        $r = mandarNA($this, ['city' => 3])->assertStatus(422)->json();
        expect(array_intersect_key($r, array_flip(['ok', 'fields', 'stock', 'city', 'courier'])))->toBe(['ok' => false, 'fields' => ['where'], 'stock' => true, 'city' => 'Aragua', 'courier' => false]);

        $vieja = encomiendaNA();
        unset($vieja['from_city']);
        mandarNA($this, $vieja)->assertOk();
        expect((int) Order::first()->city_id)->toBe(2);
    });

    it('un producto de otra tienda (.270) sigue la misma regla y entra en su tienda', function () {
        DB::table('shops')->insert(['id' => 5, 'name' => 'Meloon']);
        StorefrontCatalog::saveSettings(['stores' => [['shop_id' => 5, 'product_ids' => [7]]]]);
        hayNA(0, 5, 0);

        expect(mandarNA($this, ['city' => 3])->assertStatus(422)->json('now.courier.stock.all'))->toBe(3);
        mandarNA($this, encomiendaNA(3))->assertOk();
        expect([(int) Order::first()->shop_id, (int) Order::first()->city_id])->toBe([5, 2]);
    });

    it('la revisión y el pedido dicen lo mismo: si la revisión lo acepta, el pedido entra', function () {
        hayNA(1, 1, 0);
        foreach ([encomiendaNA(3), ['city' => 1], ['city' => 1, 'payment' => 'pago_movil', 'receipt' => RECIBO_NA]] as $x) {
            mandarNA($this, $x, '/tienda/revisar')->assertOk();
            mandarNA($this, $x)->assertOk();
        }
        expect(Order::count())->toBe(3)->and(StorefrontOrders::$lockWait)->toBe(8);
    });
});

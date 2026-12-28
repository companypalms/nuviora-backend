<?php

use App\Events\OrderUpdated;
use App\Models\Order;
use App\Models\StorefrontOrder;
use App\Models\User;
use App\Services\Orders\OrderIntake;
use App\Services\Orders\OrderSources;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\MetaCapi;
use App\Services\Storefront\StorefrontKpis;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .164 (dueño, 2026-11-19): nuestro formulario de pedido en la landing de un producto de prueba (pago al recibir), con
// Releasit de respaldo. Con la base en memoria: Solo Brillo ($33, Shopify 7558816) en la tienda 4, agencias en Distrito
// Capital y Carabobo, un centro logístico en Aragua, y Lara sin nada (ahí no se paga al recibir).

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->string('email')->nullable();
        $t->string('password')->nullable();
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->longText('value')->nullable(), $t->timestamps()]);
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('products', function ($t) {
        $t->id();
        $t->string('title');
        $t->string('name')->nullable();
        $t->string('showable_name')->nullable();
        $t->unsignedBigInteger('product_id')->nullable();
        $t->unsignedBigInteger('variant_id')->nullable();
        $t->decimal('price', 10, 2)->default(0);
        $t->string('image')->nullable();
        $t->timestamps();
    });
    Schema::create('product_variants', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->string('title');
        $t->unsignedBigInteger('shopify_variant_id')->nullable();
        $t->boolean('is_active')->default(true);
        $t->timestamps();
    });
    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->unsignedBigInteger('agency_id')->nullable(), $t->timestamps()]);
    Schema::create('provinces', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('city_agency', fn ($t) => [$t->id(), $t->unsignedBigInteger('city_id'), $t->unsignedBigInteger('agency_id'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('logistics_centers', fn ($t) => [$t->id(), $t->unsignedBigInteger('city_id'), $t->unsignedBigInteger('warehouse_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    // .172: el stock de cada ciudad (los almacenes de sus agencias y de su logística propia)
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0),
        $t->integer('reserved_stock')->default(0), $t->integer('defective_stock')->default(0), $t->integer('blocked_stock')->default(0), $t->json('sizes_stock')->nullable(), $t->timestamps()]);
    // .286: «Ya pagó» mira si alcanza el stock antes de prometer el envío (Order::hasStock)
    Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->string('reference_type')->nullable(), $t->unsignedBigInteger('reference_id')->nullable(),
        $t->string('movement_type')->nullable(), $t->integer('quantity')->default(0), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id'),
        $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('product_city_availability', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('city_id'), $t->boolean('is_available')->default(true), $t->timestamps()]);
    Schema::create('shops', fn ($t) => [$t->id(), $t->string('name'), $t->string('shopify_domain')->nullable(), $t->timestamps()]);
    Schema::create('clients', function ($t) {
        $t->id();
        $t->unsignedBigInteger('customer_id')->nullable()->unique();
        $t->string('customer_number')->nullable();
        foreach (['first_name', 'last_name', 'phone', 'province', 'city', 'address1', 'address2', 'country_name'] as $c) {
            $t->string($c)->nullable();
        }
        $t->timestamps();
    });
    Schema::create('orders', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id')->unique();
        $t->string('name')->nullable();
        $t->string('order_number')->nullable();
        $t->decimal('current_total_price', 10, 2)->default(0);
        $t->string('currency')->nullable();
        $t->timestamp('processed_at')->nullable();
        foreach (['client_id', 'shop_id', 'city_id', 'province_id', 'agency_id', 'agent_id'] as $c) {
            $t->unsignedBigInteger($c)->nullable();
        }
        $t->unsignedBigInteger('status_id');
        $t->timestamps();
    });
    Schema::create('order_products', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->unsignedBigInteger('product_id')->nullable();
        $t->unsignedBigInteger('variant_id')->nullable();
        $t->unsignedBigInteger('product_number')->nullable();
        foreach (['title', 'name', 'showable_name', 'image', 'size'] as $c) {
            $t->string($c)->nullable();
        }
        $t->decimal('price', 10, 2)->default(0);
        $t->integer('quantity')->default(1);
        $t->timestamps();
    });
    Schema::create('order_activity_logs', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->unsignedBigInteger('user_id')->nullable();
        $t->string('actor_role')->nullable();
        $t->string('action');
        $t->text('description')->nullable();
        $t->json('properties')->nullable();
        $t->timestamps();
    });
    (require database_path('migrations/2026_11_19_100000_create_storefront_tables.php'))->up();
    // los KPIs: las visitas de Meta, de dónde vino cada pedido y sus cancelaciones
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->string('name')->nullable(), $t->string('effective_status')->nullable(),
        $t->unsignedBigInteger('product_id')->nullable(), $t->timestamps()]);
    Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->date('date'), $t->timestamp('synced_at')->nullable(), $t->unsignedBigInteger('meta_ad_account_id')->nullable(), $t->string('level'), $t->string('meta_id'), $t->decimal('landing_page_views', 12, 2)->nullable(),
        $t->decimal('purchases', 12, 2)->nullable(), $t->decimal('spend', 12, 2)->nullable()]);
    Schema::create('order_sources', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('ad_meta_id')->nullable(), $t->timestamps()]);
    Schema::create('order_cancellations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('category')->nullable(), $t->timestamps()]);
    // .168: el pago anticipado, las encomiendas y las campañas "al entregar"
    Schema::create('meta_ads', fn ($t) => [$t->id(), $t->string('meta_id'), $t->string('campaign_meta_id')->nullable(), $t->timestamps()]);
    Schema::create('meta_adsets', fn ($t) => [$t->id(), $t->string('meta_id'), $t->string('campaign_meta_id')->nullable(), $t->timestamps()]);
    Schema::create('business_days', fn ($t) => [$t->id(), $t->unsignedBigInteger('shop_id')->nullable(), $t->date('date'), $t->timestamp('open_at')->nullable(),
        $t->timestamp('close_at')->nullable(), $t->timestamps()]);
    Schema::table('orders', function ($t) {
        foreach (['courier_recipient_name', 'courier_recipient_id_number', 'courier_recipient_phone', 'location', 'payment_receipt'] as $c) {
            $t->string($c)->nullable();
        }
        $t->boolean('courier_shipment')->default(false);
        $t->boolean('is_return')->default(false);
        $t->boolean('is_exchange')->default(false);
        $t->decimal('cash_received', 10, 2)->nullable();
        $t->decimal('change_amount', 10, 2)->nullable();
        $t->unsignedBigInteger('payment_account_id')->nullable();
        $t->timestamp('payment_account_at')->nullable();
    });
    (require database_path('migrations/2026_11_21_100000_storefront_prepaid_and_courier.php'))->up();
    (require database_path('migrations/2026_11_22_100000_purchase_mode_by_product.php'))->up();
    // .223: la tasa del sistema en cada pedido (y por qué Meta no recibió el "pedido hecho")
    (require database_path('migrations/2026_12_14_100000_storefront_rate_check_and_placed_error.php'))->up();
    // .242 (negocio-1): la fase de cada producto (ficha): «En testeo» sin stock se pide igual con el ajuste prendido,
    // que viene así; la configuración, el pedido y el panel la leen
    Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('phase')->nullable()->default('iterate'), $t->timestamps()]);
    // La venta extra (2B): su tabla y sus columnas en cada pedido; las líneas de upsell con quién lo agregó y el costo de cada
    // producto (sus compras registradas), como en la base de verdad
    Schema::table('order_products', function ($t) {
        $t->boolean('is_upsell')->default(false);
        $t->unsignedBigInteger('upsell_user_id')->nullable();
    });
    Schema::create('inventory_lots', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->timestamp('received_at')->nullable(),
        $t->decimal('unit_cost_usd', 12, 4)->nullable(), $t->string('cost_source', 20)->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_15_234000_create_storefront_extras.php'))->up();
    // El formulario sin terminar (5A): el borrador y el borrador de cada pedido (draft_id)
    (require database_path('migrations/2026_12_15_235700_create_storefront_drafts.php'))->up();
    // 2C: el borrador marca «llegó al pago» (storefront_drafts.payment)
    (require database_path('migrations/2026_12_21_120000_add_payment_to_storefront_drafts.php'))->up();

    Event::fake(); // también los observers del pedido (agencia, almacén, logística): aquí solo importa lo que guarda el formulario
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 2, 'description' => 'Vendedor'], ['id' => 3, 'description' => 'Agencia']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Jose', 'role_id' => 1], ['id' => 2, 'names' => 'Ana', 'role_id' => 2],
        ['id' => 20, 'names' => 'Rapi', 'role_id' => 3], ['id' => 21, 'names' => 'Valen', 'role_id' => 3]]);
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Nuevo'], ['id' => 2, 'description' => 'Entregado'], ['id' => 3, 'description' => 'Cancelado']]);
    DB::table('shops')->insert(['id' => 4, 'name' => 'Solo brillo']);
    DB::table('products')->insert(['id' => 7, 'title' => 'SOLO BRILLO LIMPIADOR', 'showable_name' => 'Solo Brillo', 'product_id' => 7558816, 'variant_id' => 4521, 'price' => 33, 'image' => 'https://cdn.shopify.com/x.jpg']);
    DB::table('cities')->insert([['id' => 1, 'name' => 'Distrito Capital', 'agency_id' => 20], ['id' => 2, 'name' => 'Carabobo', 'agency_id' => 21],
        ['id' => 3, 'name' => 'Aragua', 'agency_id' => null], ['id' => 4, 'name' => 'Lara', 'agency_id' => null]]);
    DB::table('provinces')->insert(['id' => 9, 'name' => 'Distrito Capital']);
    DB::table('city_agency')->insert([['city_id' => 1, 'agency_id' => 20], ['city_id' => 2, 'agency_id' => 21]]);
    DB::table('logistics_centers')->insert(['city_id' => 3, 'warehouse_id' => 130]);
    // de sobra en las tres ciudades (las pruebas de la .172 lo bajan)
    DB::table('warehouses')->insert([['id' => 120, 'user_id' => 20], ['id' => 121, 'user_id' => 21], ['id' => 130, 'user_id' => null]]);
    DB::table('inventories')->insert([['warehouse_id' => 120, 'product_id' => 7, 'quantity' => 50], ['warehouse_id' => 121, 'product_id' => 7, 'quantity' => 50],
        ['warehouse_id' => 130, 'product_id' => 7, 'quantity' => 50]]);
    DB::table('product_offers')->insert([
        ['id' => 31, 'product_id' => 7, 'units' => 3, 'discount_pct' => 33, 'title' => 'LLEVA 3 GALONES CON 33% DE DESCUENTO', 'badge' => '🎁 EL DESCUENTO MÁXIMO', 'is_default' => false, 'position' => 0, 'is_active' => true],
        ['id' => 32, 'product_id' => 7, 'units' => 2, 'discount_pct' => 25, 'title' => 'LLEVA 2 GALONES CON 25% DE DESCUENTO', 'badge' => '🏆 LA OPCIÓN FAVORITA', 'is_default' => false, 'position' => 1, 'is_active' => true],
        ['id' => 33, 'product_id' => 7, 'units' => 1, 'discount_pct' => 0, 'title' => 'LLEVA 1 GALÓN', 'badge' => null, 'is_default' => true, 'position' => 2, 'is_active' => true],
    ]);
    DB::table('settings')->insert(['key' => 'rate_binance_usd', 'value' => '240']);
    StorefrontCatalog::saveSettings(['enabled' => true, 'shop_id' => 4, 'product_ids' => [7], 'allowed_origins' => ['https://solobrillo.com']]);

    $this->intake = $this->mock(OrderIntake::class);
    $this->sources = $this->mock(OrderSources::class);
});

/** Lo que manda el formulario de la landing (un cliente que tardó 10 segundos en llenarlo). */
function pedido164(array $x = []): array
{
    $ts = now()->subSeconds(10)->timestamp;

    return $x + ['p' => '7558816', 'offer' => 32, 'variant' => null, 'name' => 'María José Pérez', 'phone' => '0414-123.45.67', 'city' => 1,
        'address' => 'Urb. Las Acacias, calle 3, casa 12', 'reference' => 'Frente a la panadería', 'express' => true, 'rate' => '254.37',
        'visitor' => 'v123', 'landing' => 'https://solobrillo.com/products/solo-brillo?utm_content=120210000000001&fbclid=abc', 'referrer' => 'https://m.facebook.com/',
        'page' => 'https://solobrillo.com/products/solo-brillo', 'fbp' => 'fb.1.1.2', 'fbc' => 'fb.1.1.abc', 'hp' => '', 'ts' => $ts,
        'sig' => StorefrontRules::sign($ts, (string) config('app.key'))];
}

/** «Nunca decir «Agotado»» apagado: el formulario tiene que quedar igual que en la .270 (dueño, 22/12/2026). */
function comoAntes270(): void
{
    StorefrontCatalog::saveSettings(['never_sold_out' => false]);
}

function enviar164($test, array $x = [])
{
    return $test->call('POST', '/tienda/pedidos', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode(pedido164($x)));
}

describe('.164: la configuración que dibuja el formulario', function () {
    it('las ofertas en Bs con la tasa de la página, dónde se paga al recibir y el Content ID; solo la tienda la puede leer', function () {
        $r = $this->get('/tienda/productos/7558816?tasa=254.37&precio=33', ['Origin' => 'https://solobrillo.com'])->assertOk();

        expect($r->json('enabled'))->toBeTrue()
            ->and($r->json('rate'))->toBe(254.37)
            ->and(array_column($r->json('offers'), 'price_bs'))->toBe([16872, 12591, 8394])
            ->and($r->json('offers.2.is_default'))->toBeTrue()
            // Lara no tiene agencia ni centro logístico: ahí no se paga al recibir
            ->and(array_column($r->json('cities'), 'name'))->toBe(['Aragua', 'Carabobo', 'Distrito Capital'])
            ->and($r->json('express'))->toBe(['usd' => 2, 'bs' => 509])
            ->and($r->json('pixel.content_id'))->toBe('shopify_VE_7558816_4521')
            ->and($r->json('texts.title'))->toBe('PIDE EL TUYO Y PAGA AL RECIBIRLO 👇')
            ->and($r->headers->get('Access-Control-Allow-Origin'))->toBe('https://solobrillo.com');
        // otra página no puede leerla
        expect($this->get('/tienda/productos/7558816', ['Origin' => 'https://otra.com'])->headers->get('Access-Control-Allow-Origin'))->toBeNull();
    });

    it('apagado o en otro producto, dice que no (y la landing deja Releasit)', function () {
        expect($this->get('/tienda/productos/999')->json())->toBe(['enabled' => false]);
        StorefrontCatalog::saveSettings(['enabled' => false]);
        expect($this->get('/tienda/productos/7558816')->json())->toBe(['enabled' => false]);
    });

    it('el cargador es el mismo para todos y sabe de qué servidor viene', function () {
        $r = $this->get('/tienda/cargador.js?p=7558816')->assertOk();

        expect($r->headers->get('Content-Type'))->toContain('javascript')
            ->and($r->getContent())->toStartWith('window.__NUVIORA_BASE__=')
            ->and($r->getContent())->toContain('nvf-hide-releasit');
    });
});

describe('.164: el pedido', function () {
    it('entra como uno de Shopify: WEB-1 en su tienda y su ciudad, con su oferta, su express, de dónde vino y el WhatsApp con el mensaje', function () {
        $this->sources->shouldReceive('record')->once()->withArgs(fn ($order, $payload) => $payload['landing_site'] === pedido164()['landing'] && $payload['source_name'] === 'nuviora_form');
        $this->intake->shouldReceive('finish')->once();

        $r = enviar164($this)->assertOk();
        $order = Order::first();
        $line = DB::table('order_products')->first();
        $client = DB::table('clients')->first();
        $front = StorefrontOrder::first();

        expect($r->json('ok'))->toBeTrue()->and($r->json('duplicate'))->toBeFalse()->and($r->json('order'))->toBe('WEB-1')
            ->and($r->json('event'))->toBe(['id' => 'nuv-web-1', 'value' => 51.5, 'currency' => 'USD', 'num_items' => 2])
            ->and($r->json('whatsapp'))->toStartWith('https://wa.me/584221792891?text=')
            ->and(urldecode($r->json('whatsapp')))->toContain('Soy María y he realizado el pedido WEB-1')
            ->and($order->only(['name', 'order_number', 'order_id', 'currency', 'shop_id', 'city_id', 'agency_id', 'province_id', 'status_id']))
            ->toBe(['name' => 'WEB-1', 'order_number' => 'WEB-1', 'order_id' => 9_000_000_000_000_001, 'currency' => 'USD', 'shop_id' => 4, 'city_id' => 1,
                'agency_id' => 20, 'province_id' => 9, 'status_id' => 1])
            // 2 × $33 − 25 % = $49,50, más el express de $2
            ->and((float) $order->current_total_price)->toBe(51.5)->and($order->express_fee)->toBe(2.0)
            ->and((float) $line->price)->toBe(24.75)->and($line->quantity)->toBe(2)->and((int) $line->product_number)->toBe(7558816)
            ->and([$client->phone, $client->first_name, $client->last_name, $client->province, $client->address2])
            ->toBe(['+584141234567', 'María', 'José Pérez', 'Distrito Capital', 'Frente a la panadería'])
            ->and($front->only(['units', 'phone_last10', 'total_bs', 'event_id', 'fbc', 'visitor_id']))
            ->toBe(['units' => 2, 'phone_last10' => '4141234567', 'total_bs' => 12591 + 509, 'event_id' => 'nuv-web-1', 'fbc' => 'fb.1.1.abc', 'visitor_id' => 'v123'])
            ->and($front->rate)->toBe(254.37);
        Event::assertDispatched(OrderUpdated::class);
    });

    it('el mismo teléfono y producto en 30 minutos es el mismo pedido; después, uno nuevo', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->twice();

        enviar164($this)->assertOk();
        $again = enviar164($this, ['phone' => '+58 414 1234567'])->assertOk();
        expect($again->json('duplicate'))->toBeTrue()->and($again->json('order'))->toBe('WEB-1')->and(Order::count())->toBe(1)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_repeat')->count())->toBe(1);

        $this->travel(31)->minutes();
        expect(enviar164($this)->json('order'))->toBe('WEB-2')->and(DB::table('clients')->count())->toBe(1);
    });

    it('un cliente que ya existe se reconoce por los últimos 10 dígitos', function () {
        DB::table('clients')->insert(['id' => 50, 'phone' => '04141234567', 'first_name' => 'Maria']);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');

        enviar164($this)->assertOk();
        expect(Order::first()->client_id)->toBe(50)->and(DB::table('clients')->count())->toBe(1);
    });

    it('lo que no se ve bien vuelve con el campo (y no crea nada)', function () {
        expect(enviar164($this, ['phone' => '0212-5551234'])->assertStatus(422)->json('fields'))->toBe(['phone'])
            ->and(enviar164($this, ['city' => 4])->assertStatus(422)->json('fields'))->toBe(['city'])
            ->and(enviar164($this, ['name' => 'A', 'address' => ''])->assertStatus(422)->json('fields'))->toBe(['name', 'address'])
            ->and(enviar164($this, ['offer' => 999])->assertStatus(422)->json('fields'))->toBe(['offer'])
            ->and(Order::count())->toBe(0);
    });

    it('un robot no pasa: el campo escondido lleno o mandado al instante', function () {
        $now = now()->timestamp;
        enviar164($this, ['hp' => 'http://spam'])->assertStatus(422);
        enviar164($this, ['ts' => $now, 'sig' => StorefrontRules::sign($now, (string) config('app.key'))])->assertStatus(422);
        enviar164($this, ['sig' => 'falsa'])->assertStatus(422);
        expect(Order::count())->toBe(0);
    });

    it('con tallas, la talla es obligatoria', function () {
        DB::table('product_variants')->insert(['id' => 70, 'product_id' => 7, 'title' => 'XL', 'shopify_variant_id' => 999, 'is_active' => true]);
        DB::table('inventory_variants')->insert(['warehouse_id' => 120, 'product_id' => 7, 'variant_id' => 70, 'quantity' => 10]); // .172: la talla en stock
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');

        expect(enviar164($this)->assertStatus(422)->json('fields'))->toBe(['size']);
        enviar164($this, ['variant' => 70])->assertOk();
        expect(DB::table('order_products')->value('size'))->toBe('XL')->and(DB::table('order_products')->value('showable_name'))->toBe('Solo Brillo - XL');
    });

    it('un mismo teléfono no hace más de 3 pedidos en un día; ni pasan del máximo del día', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        foreach (range(1, 3) as $i) {
            enviar164($this)->assertOk();
            $this->travel(31)->minutes();
        }
        $r = enviar164($this)->assertStatus(429);
        expect($r->json('limit'))->toBeTrue()->and(Order::count())->toBe(3);
    });

    it('el embudo se cuenta por día, sin datos personales; el paso a WhatsApp se anota en el pedido', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        $id = enviar164($this)->json('id');
        $send = fn (array $b) => $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($b));

        $send(['p' => '7558816', 'kinds' => ['view', 'start', 'field:phone', 'inventado']]);
        $send(['p' => '7558816', 'kinds' => ['view', 'whatsapp'], 'order' => $id]);
        expect(DB::table('storefront_events')->pluck('count', 'kind')->all())->toBe(['view' => 2, 'start' => 1, 'field:phone' => 1, 'whatsapp' => 1])
            ->and(StorefrontOrder::find($id)->whatsapp_opened_at)->not->toBeNull();
    });
});

describe('.164: la página del dueño', function () {
    it('solo el Admin; la clave de Meta se escribe pero nunca vuelve', function () {
        Sanctum::actingAs(User::find(2));
        $this->getJson('/api/store-form')->assertForbidden();

        Sanctum::actingAs(User::find(1));
        $base = $this->getJson('/api/store-form')->assertOk()->json('settings');
        $this->putJson('/api/store-form/settings', $base + ['capi_token' => 'EAAclave-de-prueba', 'pixel_id' => '1234567890'])->assertOk();
        $r = $this->getJson('/api/store-form')->assertOk();

        expect($r->json('settings.capi_set'))->toBeTrue()->and($r->json('settings'))->not->toHaveKey('capi_token')
            ->and(json_encode($r->json()))->not->toContain('EAAclave')
            ->and(StorefrontCatalog::capiToken())->toBe('EAAclave-de-prueba')
            ->and(DB::table('settings')->where('key', 'storefront_form')->value('value'))->not->toContain('EAAclave');
        // guardar sin escribir otra clave la deja como estaba
        $this->putJson('/api/store-form/settings', array_diff_key($r->json('settings'), ['capi_set' => 1]))->assertOk();
        expect(StorefrontCatalog::capiToken())->toBe('EAAclave-de-prueba');
    });

    it('las ofertas y el diseño se guardan y el formulario los toma enseguida', function () {
        Sanctum::actingAs(User::find(1));
        $this->putJson('/api/store-form/products/7/offers', ['offers' => [
            ['units' => 1, 'discount_pct' => 0, 'title' => 'LLEVA 1', 'badge' => null, 'is_default' => true, 'is_active' => true],
            ['units' => 2, 'discount_pct' => 30, 'title' => 'LLEVA 2', 'badge' => 'TOP', 'is_default' => false, 'is_active' => true],
        ]])->assertOk();
        $this->putJson('/api/store-form/products/7/design', ['texts' => ['title' => 'PIDE TU SOLO BRILLO'], 'colors' => ['button' => '#ff0000'], 'font' => 'Poppins',
            'radius' => 14, 'custom_css' => '.nvf-title{letter-spacing:1px}'])->assertOk();
        $c = $this->get('/tienda/productos/7558816?tasa=100')->json();

        expect(array_column($c['offers'], 'price_bs'))->toBe([3300, 4620])->and($c['texts']['title'])->toBe('PIDE TU SOLO BRILLO')
            ->and($c['colors']['button'])->toBe('#FF0000')->and($c['font'])->toBe('Poppins')->and($c['radius'])->toBe(14);
        $this->putJson('/api/store-form/products/7/offers', ['offers' => [
            ['units' => 1, 'discount_pct' => 0, 'is_default' => true, 'is_active' => true], ['units' => 2, 'discount_pct' => 0, 'is_default' => true, 'is_active' => true],
        ]])->assertStatus(422);
    });
});

describe('.164: los KPIs del formulario', function () {
    it('sin anuncios, sus pedidos desde el primero y sin conversión (la cuenta por producto, en StorefrontCountTest)', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this)->assertOk();
        enviar164($this, ['phone' => '04241234567', 'express' => false])->assertOk();
        DB::table('order_sources')->insert(['order_id' => Order::first()->id, 'ad_meta_id' => '120210000000001']);
        Order::first()->update(['status_id' => 2]);

        $w = (new StorefrontKpis())->web(7);
        expect([$w['orders'], $w['visits'], $w['attributed'], $w['express'], $w['delivered'], $w['closed'], $w['days'], $w['count']['status']])
            ->toBe([2, 0.0, 1, 1, 1, 1, 1, 'no_ads']);
    });
});

describe('.164: la compra por la API de conversiones de Meta', function () {
    beforeEach(function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this)->assertOk();
        $this->front = StorefrontOrder::first();
    });

    it('sin la clave no se manda nada', function () {
        Http::fake();

        expect((new MetaCapi())->send($this->front))->toBeNull();
        Http::assertNothingSent();
    });

    it('con la clave: el mismo número del píxel, los datos cifrados y cómo salió; .223: nunca con el código de prueba', function () {
        StorefrontCatalog::saveSettings(['pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba', 'capi_test_code' => 'TEST123']);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        expect((new MetaCapi())->send($this->front))->toBe('sent');
        Http::assertSent(function ($r) {
            $e = $r['data'][0];

            return str_contains($r->url(), '/1802353243804/events') && $e['event_name'] === 'Purchase' && $e['event_id'] === 'nuv-web-1'
                && $e['user_data']['ph'] === [hash('sha256', '584141234567')] && $e['user_data']['fn'] === [hash('sha256', 'maría')]
                && $e['user_data']['ct'] === [hash('sha256', 'distritocapital')] && $e['user_data']['fbc'] === 'fb.1.1.abc'
                && $e['custom_data'] === ['value' => 51.5, 'currency' => 'USD', 'content_ids' => ['shopify_VE_7558816_4521'], 'content_type' => 'product', 'num_items' => 2, 'order_id' => 'WEB-1']
                && !array_key_exists('test_event_code', $r->data()) && !str_contains(json_encode($r->data()), 'María');
        });
        // una vez mandada no se repite
        expect((new MetaCapi())->send($this->front->fresh()))->toBeNull();
        // .223 (tienda-2): el "pedido hecho" de un pedido de verdad tampoco lleva el código de prueba guardado
        expect((new MetaCapi())->send($this->front->fresh(), MetaCapi::PLACED))->toBe('sent');
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['data'][0]['event_name'] === 'AddPaymentInfo' && $r['data'][0]['event_id'] === 'nuv-pedido-1'
            && !array_key_exists('test_event_code', $r->data()));
    });

    it('si Meta la rechaza, queda anotado el porqué (y cuenta en el KPI técnico)', function () {
        StorefrontCatalog::saveSettings(['pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba']);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 400)]);

        expect((new MetaCapi())->send($this->front))->toBe('failed')
            ->and($this->front->fresh()->capi_error)->toBe('Invalid OAuth access token.');
    });
});

// ───────────────────────────── .168 ─────────────────────────────
// Dueño (21/11): "que la persona pueda pagar anticipado desde el sitio web… si la persona monta el pagomovil en el formulario
// se envía el evento purchase, si por el contrario es pago contraentrega o quiere primero hablar con una vendedora, entonces
// el evento purchase se enviaría a facebook cuando el pedido esté entregado en el sistema". Más las encomiendas (MRW y Zoom,
// envío incluido, salen de la ciudad que elige el dueño) y el mensaje de fuera de horario.

/**
 * Las pruebas que abren la tienda «hoy» (business_days) y avanzan unos minutos van a una hora de trabajo fija: un martes a
 * las 10:00, hora de Venezuela. Con la hora real de la PC, desde las 23:30 más o menos el avance caía en el día siguiente,
 * que no tiene la tienda abierta, y fallaban de noche sin que nada estuviera mal.
 */
function horaDeTrabajo168(): void
{
    Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::parse('2026-12-15 10:00:00', 'America/Caracas'));
}

/** Una foto de comprobante de verdad (un PNG de 1×1), como la manda el formulario. */
const RECIBO168 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

function tablas168(): void
{
    Schema::create('company_accounts', function ($t) {
        $t->id();
        $t->string('name');
        $t->string('icon')->nullable();
        $t->string('method')->nullable();
        $t->string('currency')->nullable();
        $t->unsignedBigInteger('statement_source_id')->nullable();
        $t->unsignedBigInteger('financial_account_id')->nullable();
        $t->json('details')->nullable();
        $t->boolean('is_active')->default(true);
        $t->boolean('takes_orders')->default(true);
        $t->timestamps();
    });
    Schema::create('order_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('method'), $t->decimal('amount', 10, 2),
        $t->decimal('rate', 14, 4)->nullable(), $t->string('reference')->nullable(), $t->decimal('usd_rate', 14, 4)->nullable(), $t->decimal('eur_rate', 14, 4)->nullable(),
        $t->decimal('binance_usd_rate', 14, 4)->nullable(), $t->timestamps()]);
    Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path'), $t->string('original_name')->nullable(),
        $t->string('file_sha256')->nullable(), $t->string('image_dhash')->nullable(), $t->timestamps()]);
    Schema::create('receipt_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('payment_receipt_id')->nullable(), $t->unsignedBigInteger('order_id'), $t->string('status'),
        $t->text('error')->nullable(), $t->timestamp('reviewed_at')->nullable(), $t->timestamps()]);
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    Schema::create('whatsapp_messages', function ($t) {
        $t->id();
        foreach (['order_id', 'client_id'] as $c) {
            $t->unsignedBigInteger($c)->nullable();
        }
        foreach (['message_id', 'message_type', 'template_name', 'status', 'error_reason'] as $c) {
            $t->string($c)->nullable();
        }
        $t->text('body')->nullable();
        $t->boolean('is_from_client')->default(false);
        $t->integer('error_code')->nullable();
        $t->json('media')->nullable();
        $t->timestamp('sent_at')->nullable();
        $t->timestamps();
    });
    Schema::table('clients', fn ($t) => $t->timestamp('last_whatsapp_received_at')->nullable());
    DB::table('statuses')->insert([['id' => 4, 'description' => 'Activo'], ['id' => 5, 'description' => 'Rechazado']]);
    DB::table('currencies')->insert(['description' => 'binance_usd', 'value' => 250, 'status_id' => 4]);
    DB::table('company_accounts')->insert(['id' => 6, 'name' => 'Pago móvil Banesco', 'method' => 'pago_movil', 'currency' => 'VES',
        'details' => json_encode([['label' => 'Banco', 'value' => 'Banesco (0134)'], ['label' => 'Teléfono', 'value' => '0414-0000000'], ['label' => 'Cédula', 'value' => 'V-11111111']])]);
    DB::table('courier_offices')->insert([
        ['id' => 70, 'company' => 'MRW', 'state' => 'Barinas', 'city' => 'Barinas', 'name' => 'Alto Barinas', 'address' => 'URB ALTO BARINAS NORTE, LOCAL 135', 'code' => 'mrw-1', 'is_active' => true, 'source' => 'lista'],
        ['id' => 71, 'company' => 'Zoom', 'state' => 'Lara', 'city' => 'Barquisimeto', 'name' => 'Centro', 'address' => 'Av. 20', 'code' => 'zoom-1', 'is_active' => true, 'source' => 'lista'],
        ['id' => 72, 'company' => 'MRW', 'state' => 'Lara', 'city' => 'Carora', 'name' => 'Carora', 'address' => null, 'code' => 'mrw-2', 'is_active' => false, 'source' => 'lista'],
    ]);
}

describe('.168: pagar por adelantado con pago móvil', function () {
    beforeEach(function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
    });

    it('el formulario pide la cuenta del día: sus datos para el cliente y su número firmado', function () {
        $r = $this->get('/tienda/pago?p=7558816', ['Origin' => 'https://solobrillo.com'])->assertOk();

        expect($r->json('account.name'))->toBe('Pago móvil Banesco')
            ->and(array_column($r->json('account.details'), 'value'))->toBe(['Banesco (0134)', '0414-0000000', 'V-11111111'])
            ->and(StorefrontCatalog::accountId($r->json('account.id')))->toBe(6)
            // un número sin firma no vale
            ->and(StorefrontCatalog::accountId('6.otra'))->toBeNull();
    });

    it('entra pagado: su pago móvil por el total con la tasa de la landing, la cuenta que vio y la foto; sale el Purchase ya', function () {
        $account = $this->get('/tienda/pago?p=7558816')->json('account.id');
        $r = enviar164($this, ['payment' => 'pago_movil', 'account' => $account, 'receipt' => RECIBO168])->assertOk();
        $order = Order::first();
        $pay = DB::table('order_payments')->first();
        $receipt = DB::table('payment_receipts')->first();

        expect($r->json('payment'))->toBe('pago_movil')
            ->and(array_column($r->json('events'), 'name'))->toBe(['AddPaymentInfo', 'Purchase'])
            ->and($r->json('events.0.id'))->toBe('nuv-pedido-1')
            ->and($r->json('event.id'))->toBe('nuv-web-1')
            ->and($order->prepaid_at)->not->toBeNull()
            ->and((float) $order->cash_received)->toBe(51.5)
            ->and($pay->method)->toBe('PAGOMOVIL')->and((float) $pay->amount)->toBe(51.5)->and((float) $pay->rate)->toBe(254.37)
            ->and((int) $order->payment_account_id)->toBe(6)
            ->and($receipt->original_name)->toBe('comprobante-WEB-1.png')
            ->and(Illuminate\Support\Facades\Storage::disk('public')->exists($receipt->path))->toBeTrue()
            ->and(StorefrontOrder::first()->payment)->toBe('pago_movil')
            ->and(urldecode($r->json('whatsapp')))->toContain('Ya lo pagué por pago móvil')
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_prepaid')->exists())->toBeTrue();
    });

    it('sin la foto del comprobante no entra; con el pago anticipado apagado tampoco', function () {
        expect(enviar164($this, ['payment' => 'pago_movil'])->assertStatus(422)->json('fields'))->toBe(['receipt'])
            ->and(enviar164($this, ['payment' => 'pago_movil', 'receipt' => 'data:image/png;base64,' . base64_encode('<?php echo 1;')])->assertStatus(422)->json('fields'))->toBe(['receipt']);
        StorefrontCatalog::saveSettings(['prepaid_enabled' => false]);
        expect(enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertStatus(422)->json('fields'))->toContain('pay');
    });

    it('con la tienda cerrada le dice el horario y cuándo una asesora valida el pago', function () {
        $r = enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();

        // sin un día abierto la tienda está cerrada; sin horario automático, el del equipo
        expect($r->json('after_hours'))->toBeTrue()
            ->and($r->json('hours'))->toBe('de lunes a sábado, de 8:00 a. m. a 7:00 p. m.')
            ->and($r->json('when'))->toMatch('/^(Hoy|Mañana|El lunes) a partir de las 8:00 a\. m\.$/');
    });

    it('n8n no le manda "Confirma tu pedido… Pago al recibir": para él ya está confirmado', function () {
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();

        expect(Order::first()->prepaid_at)->not->toBeNull();
        // check-window toma prepaid_at como la confirmación (ver ExternalWhatsAppController; .173: también la encomienda por pagar)
        expect(file_get_contents(app_path('Http/Controllers/External/ExternalWhatsAppController.php')))->toContain('$noConfirmationSince = $prepaidAt ??');
    });
});

describe('.168: la encomienda a otra ciudad del país (MRW y Zoom)', function () {
    beforeEach(function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 2, 'courier_dropoff' => ['MRW' => 'https://maps.app.goo.gl/mrw-valencia', 'Zoom' => '']]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
    });

    it('la configuración la ofrece y la lista trae solo las oficinas activas de esa empresa', function () {
        // desde las ofertas por ciudad, también de qué ciudad salen (Carabobo)
        expect($this->get('/tienda/productos/7558816')->json('courier'))->toBe(['companies' => ['MRW', 'Zoom'], 'stock' => ['all' => 3, 'sizes' => []], 'city_id' => 2]);
        $r = $this->get('/tienda/oficinas?empresa=MRW')->assertOk();

        expect(array_column($r->json('offices'), 'name'))->toBe(['Alto Barinas'])
            ->and($this->get('/tienda/oficinas?empresa=Tealca')->status())->toBe(404);
    });

    it('sale de la ciudad del dueño, pagada, con la empresa, la oficina y quien retira; sin express', function () {
        $r = enviar164($this, ['city' => null, 'address' => null, 'express' => true, 'receipt' => RECIBO168,
            'courier' => ['company' => 'MRW', 'office_id' => 70, 'id_number' => 'v 12.345.678']])->assertOk();
        $order = Order::first();

        expect($r->json('payment'))->toBe('pago_movil')
            ->and((int) $order->city_id)->toBe(2)->and((int) $order->agency_id)->toBe(21)
            ->and((bool) $order->courier_shipment)->toBeTrue()
            ->and($order->courier_recipient_name)->toBe('María José Pérez')
            ->and($order->courier_recipient_id_number)->toBe('V-12345678')
            ->and($order->courier_recipient_phone)->toBe('+584141234567')
            ->and($order->courier_company)->toBe('MRW')
            ->and($order->courier_office)->toBe('MRW Alto Barinas — URB ALTO BARINAS NORTE, LOCAL 135, Barinas')
            ->and($order->location)->toBe('https://maps.app.goo.gl/mrw-valencia')
            ->and($order->prepaid_at)->not->toBeNull()
            ->and($order->express_fee)->toBeNull()
            ->and((float) $order->current_total_price)->toBe(49.5)
            ->and(urldecode($r->json('whatsapp')))->toContain('para retirar en MRW');
    });

    it('si no encuentra su oficina la escribe; una apagada, Tealca o una cédula rara no valen', function () {
        enviar164($this, ['city' => null, 'receipt' => RECIBO168, 'courier' => ['company' => 'Zoom', 'office_text' => 'Zoom de Cabudare, al lado del banco', 'state' => 'Lara', 'id_number' => '12345678']])->assertOk();
        expect(Order::first()->courier_office)->toBe('Zoom (la escribió el cliente): Zoom de Cabudare, al lado del banco, Lara')
            ->and(Order::first()->location)->toBeNull();

        expect(enviar164($this, ['phone' => '04241234567', 'city' => null, 'receipt' => RECIBO168, 'courier' => ['company' => 'MRW', 'office_id' => 72, 'id_number' => 'V-1234567']])
            ->assertStatus(422)->json('fields'))->toContain('office')
            ->and(enviar164($this, ['phone' => '04241234567', 'city' => null, 'receipt' => RECIBO168, 'courier' => ['company' => 'Tealca', 'office_text' => 'Tealca Centro', 'state' => 'Lara', 'id_number' => '12345678']])
                ->assertStatus(422)->json('fields'))->toContain('company')
            ->and(enviar164($this, ['phone' => '04241234567', 'city' => null, 'receipt' => RECIBO168, 'courier' => ['company' => 'MRW', 'office_id' => 70, 'id_number' => 'J-1']])
                ->assertStatus(422)->json('fields'))->toBe(['id_number']);
    });
});

describe('.169: la encomienda pagada con una asesora', function () {
    beforeEach(function () {
        tablas168();
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 2, 'advisor_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
    });

    it('llena sus datos y la agencia, sin foto: no queda pagada y la vendedora sabe que tiene que cobrarle', function () {
        $r = enviar164($this, ['city' => null, 'address' => null, 'payment' => 'asesora',
            'courier' => ['company' => 'MRW', 'office_id' => 70, 'state' => 'Barinas', 'id_number' => '12345678']])->assertOk();
        $order = Order::first();

        expect($r->json('payment'))->toBe('asesora')
            ->and((bool) $order->courier_shipment)->toBeTrue()->and($order->courier_company)->toBe('MRW')
            ->and((int) $order->city_id)->toBe(2)
            ->and($order->prepaid_at)->toBeNull()
            ->and(DB::table('order_payments')->count())->toBe(0)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_advisor')->value('description'))->toContain('pago móvil con una asesora')
            ->and(urldecode($r->json('whatsapp')))->toContain('quiero hablar con una asesora');
    });

    it('.181: un minuto después y con la tienda abierta, su plantilla para que nos responda y la asesora le cobre (una vez)', function () {
        $sent = [];
        $this->mock(App\Services\WhatsAppService::class, function ($m) use (&$sent) {
            $m->shouldReceive('sendTemplate')->andReturnUsing(function ($to, $name) use (&$sent) {
                $sent[] = $name;

                return ['messages' => [['id' => 'wamid.' . count($sent)]]];
            });
        });
        enviar164($this, ['city' => null, 'address' => null, 'payment' => 'asesora',
            'courier' => ['company' => 'MRW', 'office_id' => 70, 'state' => 'Barinas', 'id_number' => '12345678']])->assertOk();
        $correr = fn () => app(App\Services\Storefront\PrepaidMessages::class)->run();

        $correr();
        $this->travel(2)->minutes();
        $correr(); // la tienda está cerrada: espera a que abra
        expect($sent)->toBe([]);

        DB::table('business_days')->insert(['shop_id' => 4, 'date' => today()->toDateString(), 'open_at' => now()]);
        $correr();
        $correr();

        expect($sent)->toBe(['pedido_encomienda_asesora'])
            ->and(DB::table('whatsapp_messages')->value('body'))->toContain('Recibimos tu pedido WEB-1 para enviarlo por MRW')->toContain('una asesora te ayuda a hacer el pago móvil')
            ->and(StorefrontOrder::first()->confirm_status)->toBe('advisor');
    });

    // .286 (dueño, 23/12/2026): no se le pide pagar algo que no hay
    it('.286: sin stock no se le pide el pago; si llega al quinto día, sale una vez', function () {
        $sent = [];
        $this->mock(App\Services\WhatsAppService::class, function ($m) use (&$sent) {
            $m->shouldReceive('sendTemplate')->andReturnUsing(function ($to, $name) use (&$sent) {
                $sent[] = $name;

                return ['messages' => [['id' => 'wamid.' . count($sent)]]];
            });
        });
        DB::table('statuses')->insert(['id' => 6, 'description' => 'Sin Stock']);
        enviar164($this, ['city' => null, 'address' => null, 'payment' => 'asesora',
            'courier' => ['company' => 'MRW', 'office_id' => 70, 'state' => 'Barinas', 'id_number' => '12345678']])->assertOk();
        $dia = function () {
            DB::table('business_days')->updateOrInsert(['shop_id' => 4, 'date' => today()->toDateString()], ['open_at' => now()]);
            app(App\Services\Storefront\PrepaidMessages::class)->run();
        };
        DB::table('orders')->update(['status_id' => 6]);
        $this->travel(2)->minutes();
        $dia();
        $dia();
        expect($sent)->toBe([])->and(DB::table('order_activity_logs')->where('action', 'storefront_advisor_no_stock')->count())->toBe(1);
        $this->travel(5)->days();
        DB::table('orders')->update(['status_id' => 1]);
        $dia();
        $dia();
        expect($sent)->toBe(['pedido_encomienda_asesora']);
    });

    it('sin la asesora prendida, la encomienda solo se paga ahora; y "al recibir" no vale en una encomienda', function () {
        expect(enviar164($this, ['city' => null, 'payment' => 'cod', 'courier' => ['company' => 'MRW', 'office_id' => 70, 'id_number' => '12345678']])
            ->assertStatus(422)->json('fields'))->toContain('pay');
        StorefrontCatalog::saveSettings(['advisor_enabled' => false]);
        expect(enviar164($this, ['city' => null, 'payment' => 'asesora', 'courier' => ['company' => 'MRW', 'office_id' => 70, 'id_number' => '12345678']])
            ->assertStatus(422)->json('fields'))->toContain('pay');
    });
});

describe('.168: hablar con una asesora antes', function () {
    beforeEach(function () {
        tablas168();
        StorefrontCatalog::saveSettings(['advisor_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
    });

    it('entra sin dirección, sin pago, con su nota para la vendedora y su mensaje', function () {
        $r = enviar164($this, ['payment' => 'asesora', 'address' => '', 'reference' => ''])->assertOk();

        expect(Order::first()->prepaid_at)->toBeNull()
            ->and(DB::table('order_payments')->count())->toBe(0)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_advisor')->exists())->toBeTrue()
            ->and(urldecode($r->json('whatsapp')))->toContain('quiero hablar con una asesora sobre mi pedido WEB-1');
    });
});

describe('.168: el Purchase al entregar (solo en las campañas marcadas)', function () {
    beforeEach(function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true, 'advisor_enabled' => true]);
        DB::table('meta_purchase_modes')->insert(['product_id' => 7, 'campaign_meta_id' => '120210000000555', 'starts_on' => today()->toDateString()]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
    });

    $landing = fn (string $campaign) => "https://solobrillo.com/products/solo-brillo?utm_campaign={$campaign}&utm_content=120210000000001";

    it('al recibir, en una campaña marcada: al pedir solo el "pedido hecho"; el Purchase queda para la entrega', function () use ($landing) {
        $r = enviar164($this, ['landing' => $landing('120210000000555')])->assertOk();

        expect(StorefrontOrder::first()->purchase_mode)->toBe('delivery')
            ->and($r->json('event'))->toBeNull()
            ->and(array_column($r->json('events'), 'name'))->toBe(['AddPaymentInfo']);
    });

    it('si paga por adelantado, el Purchase sale ya aunque la campaña esté marcada', function () use ($landing) {
        $r = enviar164($this, ['landing' => $landing('120210000000555'), 'payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();

        expect(array_column($r->json('events'), 'name'))->toBe(['AddPaymentInfo', 'Purchase']);
    });

    it('en otra campaña (o sin campaña, o desmarcada) todo sigue como siempre: el Purchase al pedir', function () use ($landing) {
        enviar164($this, ['landing' => $landing('120210000000777')])->assertOk();
        DB::table('meta_purchase_modes')->update(['ends_on' => today()->toDateString()]);
        enviar164($this, ['phone' => '04241234567', 'landing' => $landing('120210000000555')])->assertOk();

        expect(StorefrontOrder::pluck('purchase_mode')->all())->toBe(['order', 'order']);
    });

    it('al pasar a Entregado sale el Purchase una sola vez, con la hora del pedido (o la de ahora si pasaron más de 6 días)', function () use ($landing) {
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba']);
        enviar164($this, ['landing' => $landing('120210000000555')])->assertOk();
        $order = Order::first();
        $front = StorefrontOrder::first();

        App\Services\Storefront\StorefrontDelivered::handle($order);
        Illuminate\Support\Facades\Bus::assertDispatched(App\Jobs\SendStorefrontEvent::class,
            fn ($j) => $j->event === 'Purchase' && $j->time === $front->created_at->timestamp);

        // ya salió: no se repite; un retorno tampoco
        $front->forceFill(['capi_status' => 'sent'])->save();
        App\Services\Storefront\StorefrontDelivered::handle($order);
        Illuminate\Support\Facades\Bus::assertDispatchedTimes(App\Jobs\SendStorefrontEvent::class, 2); // el "pedido hecho" al pedir y el Purchase al entregar, nada más
        expect(StorefrontRules::deliveredTime(1000, 1000 + 7 * 86400))->toBe(1000 + 7 * 86400)
            ->and(StorefrontRules::deliveredTime(1000, 1000 + 6 * 86400))->toBe(1000);
    });

    it('la API manda el "pedido hecho" con su número, y el Purchase al entregar con su hora y el total entregado', function () use ($landing) {
        StorefrontCatalog::saveSettings(['pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba']);
        Illuminate\Support\Facades\Bus::fake();
        enviar164($this, ['landing' => $landing('120210000000555')])->assertOk();
        $front = StorefrontOrder::first();
        Order::first()->forceFill(['current_total_price' => 47.5])->saveQuietly();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        expect((new MetaCapi())->send($front, MetaCapi::PLACED))->toBe('sent')
            ->and((new MetaCapi())->send($front->fresh(), MetaCapi::PURCHASE, 1_800_000_000))->toBe('sent');
        $sent = Http::recorded()->map(fn ($x) => $x[0]['data'][0])->all();
        expect([$sent[0]['event_name'], $sent[0]['event_id'], $sent[0]['custom_data']['value']])->toBe(['AddPaymentInfo', 'nuv-pedido-1', 51.5])
            ->and([$sent[1]['event_name'], $sent[1]['event_id'], $sent[1]['event_time'], $sent[1]['custom_data']['value']])->toBe(['Purchase', 'nuv-web-1', 1_800_000_000, 47.5])
            ->and($front->fresh()->placed_capi_status)->toBe('sent')
            ->and($front->fresh()->purchase_sent_at)->not->toBeNull();
    });
});

// ───────────────────────────── .170 ─────────────────────────────
// Dueño (21/11): "quiero probar que podamos enviar bien los eventos de meta de purchase… me gustaría probarlo antes de prender
// campañas": el Purchase al entregar de un pedido de prueba, sin entregarlo, y el link de prueba de cada campaña.

describe('.170: probar el Purchase al entregar sin entregar el pedido', function () {
    beforeEach(function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true, 'pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba']);
        DB::table('meta_purchase_modes')->insert(['product_id' => 7, 'campaign_meta_id' => '120210000000555', 'starts_on' => today()->toDateString()]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        Illuminate\Support\Facades\Bus::fake();
        Sanctum::actingAs(User::find(1));
    });

    it('solo con el código de prueba: sale por el mismo camino (la hora del pedido, su total y el código) y el pedido no cambia', function () {
        enviar164($this, ['landing' => 'https://solobrillo.com/products/solo-brillo?utm_campaign=120210000000555'])->assertOk();
        $front = StorefrontOrder::first();
        $status = Order::first()->status_id;
        Order::first()->forceFill(['current_total_price' => 47.5])->saveQuietly();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        $this->postJson("/api/store-form/orders/{$front->id}/test-purchase")->assertStatus(422)
            ->assertJsonPath('message', 'Primero pon el «Código de prueba de eventos» de Meta y guarda.');
        Http::assertNothingSent();

        StorefrontCatalog::saveSettings(['capi_test_code' => 'TEST123']);
        $r = $this->postJson("/api/store-form/orders/{$front->id}/test-purchase")->assertOk();
        // .223 (tienda-2): con su propio número de evento, así nunca choca con el Purchase de verdad al entregar
        Http::assertSent(fn ($x) => $x['data'][0]['event_name'] === 'Purchase' && $x['data'][0]['event_id'] === 'nuv-web-1-prueba'
            && $x['data'][0]['event_time'] === $front->created_at->timestamp && $x['data'][0]['custom_data']['value'] === 47.5
            && $x['test_event_code'] === 'TEST123');
        // .223: la prueba no escribe en el pedido
        expect($r->json('orders.0.capi'))->toBeNull()
            ->and($r->json('orders.0.purchase_sent_at'))->toBeNull()
            ->and(StorefrontOrder::first()->capi_status)->toBeNull()
            ->and(Order::first()->status_id)->toBe($status)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_test_purchase')->count())->toBe(1);

        // .223: se puede repetir, y al entregarlo de verdad sale su Purchase real (su número y sin el código de prueba)
        $this->postJson("/api/store-form/orders/{$front->id}/test-purchase")->assertOk();
        Http::assertSentCount(2);
        App\Services\Storefront\StorefrontDelivered::handle(Order::first());
        Illuminate\Support\Facades\Bus::assertDispatched(App\Jobs\SendStorefrontEvent::class, fn ($j) => $j->event === 'Purchase');
        Illuminate\Support\Facades\Bus::dispatched(App\Jobs\SendStorefrontEvent::class, fn ($j) => $j->event === 'Purchase')->first()->handle(app(MetaCapi::class));
        Http::assertSentCount(3);
        $real = Http::recorded()->last()[0];
        expect($real['data'][0]['event_name'])->toBe('Purchase')
            ->and($real['data'][0]['event_id'])->toBe('nuv-web-1')
            ->and(array_key_exists('test_event_code', $real->data()))->toBeFalse()
            ->and(StorefrontOrder::first()->capi_status)->toBe('sent');
    });

    it('no vale en un pedido que no espera la entrega ni para otro que no sea el Admin; si Meta lo rechaza, dice por qué', function () {
        StorefrontCatalog::saveSettings(['capi_test_code' => 'TEST123']);
        enviar164($this, ['landing' => 'https://solobrillo.com/products/solo-brillo?utm_campaign=120210000000777'])->assertOk();
        enviar164($this, ['phone' => '04241234567', 'landing' => 'https://solobrillo.com/products/solo-brillo?utm_campaign=120210000000555'])->assertOk();
        [$normal, $marked] = StorefrontOrder::orderBy('id')->get()->all();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 400)]);

        $this->postJson("/api/store-form/orders/{$normal->id}/test-purchase")->assertStatus(422)
            ->assertJsonPath('message', 'Este pedido no espera la entrega: su Purchase salió al pedir.');
        Sanctum::actingAs(User::find(2));
        $this->postJson("/api/store-form/orders/{$marked->id}/test-purchase")->assertForbidden();
        Http::assertNothingSent();

        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/store-form/orders/{$marked->id}/test-purchase")->assertStatus(422)
            ->assertJsonPath('message', 'Meta no recibió el Purchase: Invalid OAuth access token.');
        // .223: tampoco cuando falla la prueba se escribe en el pedido
        expect($marked->fresh()->capi_error)->toBeNull()
            ->and($marked->fresh()->capi_status)->toBeNull();
    });

});

// ───────────────────────────── .171 ─────────────────────────────
// Dueño (21/11): "me parece muy complicado esas pruebas… hay que buscar una manera más sencilla sin duplicar campañas":
// "Purchase según cómo paga el cliente" se prende por producto, para todas sus campañas.

// ───────────────────────────── .172 ─────────────────────────────
// Dueño (21/11): si no hay stock "no debería ofrecer"; la ciudad sin stock puede pedir por encomienda; agotado en todas partes,
// "no sale agotado ni nada".

/** El stock útil de un almacén de prueba (120 = Distrito Capital, 121 = Carabobo, 130 = la logística propia de Aragua). */
function stock172(int $warehouse, int $quantity, int $reserved = 0): void
{
    DB::table('inventories')->where('warehouse_id', $warehouse)->update(['quantity' => $quantity, 'reserved_stock' => $reserved]);
}

describe('.172: el formulario solo ofrece donde hay stock', function () {
    it('una ciudad sale solo si alguna agencia (o la logística propia) tiene; la página no ve más que la oferta más grande', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        stock172(120, 2, 1); // le queda 1
        stock172(121, 0);
        stock172(130, 40);
        $c = $this->get('/tienda/productos/7558816')->assertOk()->json();

        expect(array_column($c['cities'], 'name'))->toBe(['Aragua', 'Distrito Capital'])
            ->and(array_column(array_column($c['cities'], 'stock'), 'all'))->toBe([3, 1])
            ->and($c['available'])->toBeTrue();
    });

    it('las encomiendas salen solo si la ciudad de origen tiene; sin stock en ninguna parte no sale nada', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        tablas168();
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 2]);
        stock172(121, 0);
        expect($this->get('/tienda/productos/7558816')->json('courier'))->toBeNull();

        stock172(121, 5);
        stock172(120, 0);
        stock172(130, 0);
        Illuminate\Support\Facades\Cache::flush();
        $c = $this->get('/tienda/productos/7558816')->json();
        // Carabobo con delivery y también de donde salen las encomiendas (los clientes de las otras ciudades piden por encomienda)
        expect(array_column($c['cities'], 'name'))->toBe(['Carabobo'])->and($c['courier']['companies'])->toBe(['MRW', 'Zoom'])->and($c['available'])->toBeTrue();

        stock172(121, 0);
        Illuminate\Support\Facades\Cache::flush();
        $c = $this->get('/tienda/productos/7558816')->json();
        expect([$c['cities'], $c['courier'], $c['available']])->toBe([[], null, false]);
    });

    it('con tallas cuenta la talla en el mismo almacén (el menor entre el producto y la talla)', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        DB::table('product_variants')->insert([['id' => 70, 'product_id' => 7, 'title' => 'XL', 'is_active' => true], ['id' => 71, 'product_id' => 7, 'title' => 'L', 'is_active' => true]]);
        stock172(121, 1);
        stock172(130, 0);
        DB::table('inventory_variants')->insert([['warehouse_id' => 120, 'product_id' => 7, 'variant_id' => 70, 'quantity' => 2],
            ['warehouse_id' => 121, 'product_id' => 7, 'variant_id' => 71, 'quantity' => 4]]);
        $c = $this->get('/tienda/productos/7558816')->json();

        expect(array_column($c['cities'], 'stock', 'name'))->toBe(['Carabobo' => ['all' => 1, 'sizes' => ['70' => 0, '71' => 1]],
            'Distrito Capital' => ['all' => 3, 'sizes' => ['70' => 2, '71' => 0]]]);
    });

    it('al confirmar se revisa otra vez: sin pagar no entra (dice la ciudad); ya pagado entra con el aviso; el mismo pedido reenviado pasa', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        Illuminate\Support\Facades\Bus::fake();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        stock172(120, 1);

        enviar164($this)->assertStatus(422)->assertJson(['fields' => ['where'], 'stock' => true, 'city' => 'Distrito Capital']); // la oferta de 2
        enviar164($this, ['offer' => 33])->assertOk();
        enviar164($this, ['phone' => '04241234567', 'payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        stock172(120, 0);
        expect(enviar164($this, ['offer' => 33])->assertOk()->json('duplicate'))->toBeTrue()
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_sold_out')->pluck('description')->all())
            ->toBe(['Se agotó en Distrito Capital mientras el cliente pagaba: ofrécele esperar o devuélvele el pago.']);
    });

    it('en tu panel: qué sale hoy en cada ciudad y en las encomiendas', function () {
        Sanctum::actingAs(User::find(1));
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 2]);
        stock172(120, 12);
        stock172(121, 0);
        $p = $this->putJson('/api/store-form/products/7/purchase-mode', ['on' => false])->assertOk()->json('product.stock');

        expect($p['cities'])->toBe([['name' => 'Aragua', 'ok' => true, 'units' => 50], ['name' => 'Carabobo', 'ok' => false, 'units' => 0],
            ['name' => 'Distrito Capital', 'ok' => true, 'units' => 12]])
            ->and($p['courier'])->toBe(['name' => 'Carabobo', 'ok' => false, 'units' => 0]);
    });
});

describe('.171: Purchase según cómo paga, por producto', function () {
    beforeEach(function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        Illuminate\Support\Facades\Bus::fake();
        Sanctum::actingAs(User::find(1));
    });

    it('prendido: al recibir espera la entrega en cualquier campaña o sin campaña; pagado, sale ya; apagado, como siempre', function () {
        $r = $this->putJson('/api/store-form/products/7/purchase-mode', ['on' => true])->assertOk();
        expect($r->json('product.purchase_by_payment'))->toBe(today()->toDateString())
            ->and($r->json('message'))->toContain('según cómo paga el cliente');

        $cod = enviar164($this)->assertOk(); // sin campaña
        $paid = enviar164($this, ['phone' => '04241234567', 'payment' => 'pago_movil', 'receipt' => RECIBO168,
            'landing' => 'https://solobrillo.com/products/solo-brillo?utm_campaign=120210000000777'])->assertOk();
        expect(StorefrontOrder::orderBy('id')->pluck('purchase_mode')->all())->toBe(['delivery', 'delivery'])
            ->and(array_column($cod->json('events'), 'name'))->toBe(['AddPaymentInfo'])
            ->and(array_column($paid->json('events'), 'name'))->toBe(['AddPaymentInfo', 'Purchase']);

        $this->putJson('/api/store-form/products/7/purchase-mode', ['on' => false])->assertOk()->assertJsonPath('product.purchase_by_payment', null);
        enviar164($this, ['phone' => '04161234567'])->assertOk();
        expect(StorefrontOrder::latest('id')->value('purchase_mode'))->toBe('order');
    });

    it('prenderlo cierra las marcas por campaña de la .168; solo el Admin', function () {
        DB::table('meta_purchase_modes')->insert(['product_id' => 7, 'campaign_meta_id' => '120210000000555', 'starts_on' => today()->subDays(3)->toDateString()]);
        $this->putJson('/api/store-form/products/7/purchase-mode', ['on' => true])->assertOk();
        $this->putJson('/api/store-form/products/7/purchase-mode', ['on' => true])->assertOk(); // dos veces: una sola fila

        expect(DB::table('meta_purchase_modes')->whereNull('ends_on')->get(['campaign_meta_id'])->pluck('campaign_meta_id')->all())->toBe([null])
            ->and(DB::table('meta_purchase_modes')->where('campaign_meta_id', '120210000000555')->value('ends_on'))->toBe(today()->toDateString());
        Sanctum::actingAs(User::find(2));
        $this->putJson('/api/store-form/products/7/purchase-mode', ['on' => false])->assertForbidden();
    });

    it('el experimento: el producto ahora contra sus últimos 14 días con anuncios de antes, con los días ya cerrados', function () {
        Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), ...array_map(fn ($c) => $t->decimal($c, 10, 2)->default(0),
            ['revenue_main', 'revenue_upsell', 'revenue_refunded', 'cogs_main', 'cogs_upsell', 'delivery_cost', 'delivery_legacy_cost', 'commission_seller',
                'commission_upsell', 'commission_leader', 'commission_deliverer'])]);
        DB::table('statuses')->insert([['id' => 30, 'description' => 'Entregado'], ['id' => 31, 'description' => 'Cancelado']]);
        DB::table('meta_campaigns')->insert(['meta_id' => '555', 'product_id' => 7]);
        $start = today()->subDays(20);
        // prendido un día para probar los eventos y apagado: no cuenta; cuenta desde que lo volvió a prender
        DB::table('meta_purchase_modes')->insert([['product_id' => 7, 'campaign_meta_id' => null, 'starts_on' => today()->subDays(25)->toDateString(),
            'ends_on' => today()->subDays(25)->toDateString()], ['product_id' => 7, 'campaign_meta_id' => null, 'starts_on' => $start->toDateString(), 'ends_on' => null]]);
        // antes (mayo): 12 entregados de 15 cerrados, $360 vendidos, $90 de publicidad
        $order = function (Carbon\Carbon $at, int $status, float $total) {
            static $n = 0;
            $n++;
            $id = DB::table('orders')->insertGetId(['order_id' => 9000 + $n, 'name' => "#{$n}", 'status_id' => $status, 'current_total_price' => $total, 'created_at' => $at]);
            DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 7, 'price' => $total, 'quantity' => 1]);
        };
        $may = Carbon\Carbon::parse('2026-05-20');
        foreach (range(1, 12) as $i) {
            $order($may->copy()->addDays($i % 10), 30, 30.0);
        }
        foreach (range(1, 3) as $i) {
            $order($may->copy()->addDays($i), 31, 30.0);
        }
        DB::table('meta_insights_daily')->insert([['date' => '2026-05-25', 'level' => 'campaign', 'meta_id' => '555', 'spend' => 60, 'purchases' => 10],
            ['date' => '2026-05-30', 'level' => 'campaign', 'meta_id' => '555', 'spend' => 30, 'purchases' => 5]]);
        // ahora: 5 entregados de 5, $150 vendidos, $30 de publicidad (y un día todavía sin cerrar que no cuenta)
        foreach (range(1, 5) as $i) {
            $order($start->copy()->addDays($i), 30, 30.0);
        }
        DB::table('meta_insights_daily')->insert([['date' => $start->copy()->addDay()->toDateString(), 'level' => 'campaign', 'meta_id' => '555', 'spend' => 30, 'purchases' => 5],
            ['date' => today()->subDay()->toDateString(), 'level' => 'campaign', 'meta_id' => '555', 'spend' => 99, 'purchases' => 1]]);

        $e = (new StorefrontKpis())->experiment([7]);

        expect([$e['active'], $e['basis'], $e['days'], $e['from'], $e['to']])->toBe([true, 'own', 17, $start->toDateString(), today()->subDays(4)->toDateString()])
            ->and([$e['before']['from'], $e['before']['to']])->toBe(['2026-05-17', '2026-05-30'])
            ->and(array_intersect_key($e['before'], array_flip(['spend', 'delivered', 'closed', 'ad_share', 'effectiveness'])))
            ->toBe(['spend' => 90.0, 'delivered' => 12, 'closed' => 15, 'effectiveness' => 80.0, 'ad_share' => 25.0])
            ->and(array_intersect_key($e['after'], array_flip(['spend', 'delivered', 'ad_share'])))->toBe(['spend' => 30.0, 'delivered' => 5, 'ad_share' => 20.0])
            ->and($e['verdict']['key'])->toBe('measuring');
    });
});

describe('.168: lo que le escribe el sistema al que pagó por adelantado', function () {
    beforeEach(function () {
        horaDeTrabajo168();
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        config(['services.receipt_checks.mode' => 'observe', 'services.openai.key' => 'sk-prueba']);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        Illuminate\Support\Facades\Bus::fake();
        // .223: con la tasa de la landing cerca de la del sistema (250 contra 240, +4,2 %); con la de siempre (254,37, +6,0 %) el
        // pago queda en «Revisar» (ver «.223: la tasa que se aleja»)
        enviar164($this, ['payment' => 'pago_movil', 'rate' => '250', 'receipt' => RECIBO168])->assertOk();
        $this->front = StorefrontOrder::first();
        $this->sent = [];
        $this->falla = false;
        // .181: siempre con su plantilla de Meta, nunca texto libre
        $this->mock(App\Services\WhatsAppService::class, function ($m) {
            $m->shouldReceive('sendTemplate')->andReturnUsing(function ($to, $name, $lang, $components) {
                $this->sent[] = $name;
                $this->params = array_column($components[0]['parameters'], 'text');

                return $this->falla ? ['error' => ['code' => 132001, 'message' => 'Template name does not exist in the translation']]
                    : ['messages' => [['id' => 'wamid.' . count($this->sent)]]];
            });
            $m->shouldNotReceive('sendMessage');
        });
        $this->texto = fn () => DB::table('whatsapp_messages')->orderByDesc('id')->value('body');
        $this->abrir = fn () => DB::table('business_days')->insert(['shop_id' => 4, 'date' => today()->toDateString(), 'open_at' => now()]);
        $this->ventana = fn () => DB::table('clients')->update(['last_whatsapp_received_at' => now()]);
        $this->correr = fn () => app(App\Services\Storefront\PrepaidMessages::class)->run();
    });

    it('fuera de horario: un minuto después, el aviso de que una asesora validará su pago, aunque no nos haya escrito (una vez)', function () {
        ($this->correr)();
        expect($this->sent)->toBe([]);
        $this->travel(2)->minutes();
        ($this->correr)();
        ($this->correr)();

        expect($this->sent)->toBe(['pago_recibido_fuera_de_horario'])
            ->and($this->params[0])->toBe('María')->and($this->params[1])->toBe('WEB-1')
            ->and(DB::table('whatsapp_messages')->value('template_name'))->toBe('pago_recibido_fuera_de_horario')
            ->and(($this->texto)())->toContain('Recibimos tu pedido WEB-1 y tu comprobante de pago')
            ->and(($this->texto)())->toContain('Nuestro horario de atención es de lunes a sábado, de 8:00 a. m. a 7:00 p. m. Una asesora validará tu pago')
            ->and(($this->texto)())->not->toContain('IA');
    });

    it('comprobante bien y tienda abierta: "ya confirmamos tu pago" (y su ubicación) entre 5 y 15 minutos después, aunque no nos haya escrito', function () {
        ($this->abrir)();
        DB::table('receipt_checks')->update(['status' => 'ok']);
        ($this->correr)();
        $due = $this->front->fresh()->confirm_due_at;

        expect($due->between(now()->addMinutes(5)->subSecond(), now()->addMinutes(15)->addSecond()))->toBeTrue()
            ->and($this->sent)->toBe([]);
        $this->travel(16)->minutes();
        ($this->correr)();

        expect($this->sent)->toBe(['pago_confirmado_domicilio'])
            ->and(($this->texto)())->toContain('Ya confirmamos tu pago del pedido WEB-1')->toContain('Ya tenemos la dirección que nos dejaste')->toContain('respóndenos con tu ubicación')
            ->and($this->front->fresh()->confirm_status)->toBe('sent');
    });

    // Dueño, 23/12/2026: pasado a efectivo ya no está «Ya pagó»: no se le escribe del pago ni se le pide la ubicación por ese camino
    it('pasado a efectivo (sin «Ya pagó»): no le sale «ya confirmamos tu pago»; si la marca vuelve, sí', function () {
        ($this->abrir)();
        DB::table('receipt_checks')->update(['status' => 'ok']);
        $order = DB::table('orders')->where('id', $this->front->order_id);
        $at = (clone $order)->value('prepaid_at');
        (clone $order)->update(['prepaid_at' => null]);
        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();
        expect($this->sent)->toBe([])->and($this->front->fresh()->confirm_status)->toBeNull();

        (clone $order)->update(['prepaid_at' => $at]);
        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();
        expect($this->sent)->toBe(['pago_confirmado_domicilio']);
    });

    it('con un problema en el comprobante, nada; si la plantilla no sale, la vendedora lo confirma (sin reintentar)', function () {
        ($this->abrir)();
        DB::table('receipt_checks')->update(['status' => 'fail']);
        ($this->correr)();
        expect($this->front->fresh()->confirm_status)->toBeNull()->and($this->front->fresh()->confirm_due_at)->toBeNull();

        // administración lo aprueba a mano: ahora sí, pero Meta todavía no aprobó la plantilla
        DB::table('receipt_checks')->update(['reviewed_at' => now()]);
        $this->falla = true;
        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();
        ($this->correr)();

        expect($this->sent)->toBe(['pago_confirmado_domicilio'])
            ->and($this->front->fresh()->confirm_status)->toBe('seller')
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_confirm_seller')->value('description'))
            ->toContain('la plantilla no existe o no está aprobada')->toContain('escríbele que ya confirmamos su pago')
            ->and(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('seller');
    });

    it('.182: la ubicación que manda por WhatsApp queda sola en el pedido; si ya tenía otra, la vendedora la revisa', function () {
        $loc = app(App\Services\Orders\WhatsappLocation::class);

        expect($loc->apply(Order::first(), 10.4806, -66.9036))->toBe('set')
            ->and(Order::first()->location)->toBe('https://www.google.com/maps?q=10.4806,-66.9036')
            ->and(DB::table('order_activity_logs')->where('action', 'location_from_whatsapp')->value('description'))->toContain('quedó en el pedido')
            ->and($loc->apply(Order::first(), 10.4806, -66.9036))->toBe('same')
            ->and($loc->apply(Order::first(), 10.5, -66.8))->toBe('other')
            ->and(Order::first()->location)->toBe('https://www.google.com/maps?q=10.4806,-66.9036')
            ->and(DB::table('order_activity_logs')->where('action', 'location_from_whatsapp_other')->value('description'))->toContain('revísala');
    });

    it('.182: 2 horas después de confirmar, si no mandó la ubicación, un recordatorio (una vez); si tampoco, "falta la ubicación"', function () {
        $abierta = fn () => DB::table('business_days')->updateOrInsert(['shop_id' => 4, 'date' => today()->toDateString()], ['open_at' => now()]);
        $abierta();
        DB::table('receipt_checks')->update(['status' => 'ok']);
        ($this->correr)();
        $this->travel(16)->minutes();
        $abierta();
        ($this->correr)();
        $this->travel(1)->hours();
        $abierta();
        ($this->correr)();
        expect($this->sent)->toBe(['pago_confirmado_domicilio']); // todavía no pasan 2 horas

        $this->travel(61)->minutes();
        $abierta();
        ($this->correr)();
        ($this->correr)();
        expect($this->sent)->toBe(['pago_confirmado_domicilio', 'recordatorio_ubicacion'])
            ->and(($this->texto)())->toContain('¿nos ayudas con tu ubicación?')
            ->and(App\Services\Storefront\PrepaidState::of(Order::first())['location_missing'])->toBeFalse();

        $this->travel(121)->minutes();
        expect(App\Services\Storefront\PrepaidState::of(Order::first())['location_missing'])->toBeTrue();
        app(App\Services\Orders\WhatsappLocation::class)->apply(Order::first(), 10.48, -66.9);
        expect(App\Services\Storefront\PrepaidState::of(Order::first())['location_missing'])->toBeFalse();
    });

    it('.182: si ya mandó su ubicación, no hay recordatorio', function () {
        ($this->abrir)();
        DB::table('receipt_checks')->update(['status' => 'ok']);
        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();
        Order::query()->update(['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        $this->travel(3)->hours();
        DB::table('business_days')->updateOrInsert(['shop_id' => 4, 'date' => today()->toDateString()], ['open_at' => now()]);
        ($this->correr)();

        expect($this->sent)->toBe(['pago_confirmado_domicilio']);
    });

    // .286 (dueño, 23/12/2026, «Sí, apruebo la ficha»): sin mercancía no se le promete el envío
    describe('.286: sin stock', function () {
        beforeEach(function () {
            DB::table('statuses')->insert([['id' => 6, 'description' => 'Sin Stock'], ['id' => 7, 'description' => 'Llamado 1']]);
            DB::table('receipt_checks')->update(['status' => 'ok']);
            Schema::table('users', fn ($t) => Schema::hasColumn('users', 'deactivated_at') ?: $t->timestamp('deactivated_at')->nullable());
            Illuminate\Support\Facades\Notification::fake();
            $this->pedido = fn (array $x) => DB::table('orders')->where('id', $this->front->order_id)->update($x);
            $this->dia = function () {
                DB::table('business_days')->updateOrInsert(['shop_id' => 4, 'date' => today()->toDateString()], ['open_at' => now()]);
                ($this->correr)();
            };
            $this->avisos = fn (int $user) => Illuminate\Support\Facades\Notification::sent(User::find($user), App\Notifications\OrderNoStockNotification::class);
            $this->recuadro = fn () => App\Services\Storefront\PrepaidState::of(Order::first())['state'];
        });

        it('espera, avisa una sola vez a su vendedora y sale solo al volver el stock, también al quinto día', function () {
            ($this->pedido)(['status_id' => 6, 'agent_id' => 2]);
            foreach (range(1, 10) as $n) {
                ($this->dia)();
                $this->travel(5)->minutes();
            }
            expect($this->sent)->toBe([])->and($this->front->fresh()->confirm_status)->toBeNull()->and($this->front->fresh()->confirm_due_at)->toBeNull()
                ->and(($this->avisos)(2))->toHaveCount(1)->and(($this->avisos)(1))->toHaveCount(0)
                ->and(($this->avisos)(2)->first()->message)->toBe('WEB-1 ya pagó, pero no hay stock. Escríbele: su pago llegó bien; ofrécele esperar o devolverle el dinero.')
                ->and(DB::table('order_activity_logs')->where('action', 'storefront_confirm_no_stock')->count())->toBe(1)
                ->and(($this->recuadro)())->toBe('no_stock');

            $this->travel(5)->days();
            ($this->dia)();
            ($this->pedido)(['status_id' => 7]);
            expect(($this->recuadro)())->toBe('validated');
            ($this->dia)();
            expect($this->sent)->toBe([]);
            $this->travel(16)->minutes();
            ($this->dia)();
            ($this->dia)();
            expect($this->sent)->toBe(['pago_confirmado_domicilio'])->and(($this->recuadro)())->toBe('confirmed');
        });

        it('por encomienda igual, y si se cancela no sale nada', function () {
            ($this->pedido)(['status_id' => 6, 'agent_id' => 2, 'courier_shipment' => true]);
            ($this->dia)();
            ($this->pedido)(['status_id' => 3]);
            $this->travel(20)->minutes();
            ($this->dia)();
            expect($this->sent)->toBe([])->and($this->front->fresh()->confirm_status)->toBe('skip')->and(($this->avisos)(2))->toHaveCount(1);
        });

        it('si se agota en los 5 a 15 minutos y el tablero todavía no lo pasó a «Sin Stock», tampoco sale', function () {
            ($this->pedido)(['status_id' => 7, 'agent_id' => 2]);
            ($this->dia)();
            expect($this->front->fresh()->confirm_due_at)->not->toBeNull();
            DB::table('inventories')->update(['quantity' => 0]);
            $this->travel(16)->minutes();
            ($this->dia)();
            expect($this->sent)->toBe([])->and($this->front->fresh()->confirm_due_at)->toBeNull()->and(($this->avisos)(2))->toHaveCount(1);
        });

        it('programado y agotado, tampoco sale; si ya guarda su pieza, sí', function (string $estado) {
            DB::table('statuses')->insert(['id' => 9, 'description' => $estado]);
            DB::table('inventories')->update(['quantity' => 0]);
            ($this->pedido)(['status_id' => 9, 'agent_id' => 2]);
            ($this->dia)();
            $this->travel(16)->minutes();
            ($this->dia)();
            expect($this->sent)->toBe([])->and(($this->avisos)(2))->toHaveCount(1);
            DB::table('inventory_movements')->insert(['reference_type' => 'Order', 'reference_id' => $this->front->order_id, 'movement_type' => 'out', 'quantity' => 1]);
            ($this->dia)();
            $this->travel(16)->minutes();
            ($this->dia)();
            expect($this->sent)->toBe(['pago_confirmado_domicilio']);
        })->with(['Programado para otro dia', 'Programado para mas tarde', 'Reprogramado para hoy', 'Confirmado', 'Pendiente de asignación a agencia']);

        it('esperó, llegó el stock, se le prometió y volvió a agotarse: suena otra vez, con el otro texto', function () {
            ($this->pedido)(['status_id' => 6, 'agent_id' => 2]);
            ($this->dia)();
            ($this->pedido)(['status_id' => 7]);
            ($this->dia)();
            $this->travel(16)->minutes();
            ($this->dia)();
            ($this->pedido)(['status_id' => 6]);
            ($this->dia)();
            ($this->dia)();
            expect($this->sent)->toBe(['pago_confirmado_domicilio'])->and(($this->avisos)(2))->toHaveCount(2)
                ->and(($this->avisos)(2)->last()->message)->toContain('le dijimos que preparábamos su envío');
            // y si el stock tarda más de 3 días, la ubicación se le pide al llegar
            $this->travel(5)->days();
            ($this->pedido)(['status_id' => 7]);
            ($this->dia)();
            expect($this->sent)->toBe(['pago_confirmado_domicilio', 'recordatorio_ubicacion']);
        });

        it('la encomienda que cobró la vendedora también avisa una vez, y su recuadro lo dice', function () {
            StorefrontOrder::query()->update(['payment' => 'asesora', 'confirm_status' => 'seller']);
            DB::table('receipt_checks')->delete();
            ($this->pedido)(['status_id' => 6, 'agent_id' => 2, 'courier_shipment' => true]);
            ($this->dia)();
            ($this->dia)();
            expect(($this->avisos)(2))->toHaveCount(1)->and($this->sent)->toBe([])
                ->and(($this->avisos)(2)->first()->message)->toBe('WEB-1 ya pagó, pero no hay stock. Escríbele: ofrécele esperar o devolverle el dinero.')
                ->and(($this->recuadro)())->toBe('no_stock_seller');
            ($this->pedido)(['status_id' => 7]);
            expect(($this->recuadro)())->toBe('registered');
        });

        it('el que ya guarda su pieza en la agencia no se frena, aunque no quede más', function () {
            DB::table('statuses')->insert(['id' => 8, 'description' => 'Asignar a agencia']);
            DB::table('inventories')->update(['quantity' => 0]);
            ($this->pedido)(['status_id' => 8, 'agent_id' => 2]);
            ($this->dia)();
            $this->travel(16)->minutes();
            ($this->dia)();
            expect($this->sent)->toBe(['pago_confirmado_domicilio']);
        });

        it('ya le dijimos «preparamos tu envío» y después se agotó: avisa con ese texto, sin repetirle el mensaje ni pedirle la ubicación', function () {
            ($this->pedido)(['status_id' => 7, 'agent_id' => 2]);
            ($this->dia)();
            $this->travel(16)->minutes();
            ($this->dia)();
            ($this->pedido)(['status_id' => 6]);
            expect(($this->recuadro)())->toBe('no_stock_sent');
            $this->travel(3)->hours();
            ($this->dia)();
            ($this->dia)();
            expect($this->sent)->toBe(['pago_confirmado_domicilio'])->and(($this->avisos)(2))->toHaveCount(1)
                ->and(($this->avisos)(2)->first()->message)->toContain('le dijimos que preparábamos su envío, pero se quedó sin stock');
            ($this->pedido)(['status_id' => 7]);
            ($this->dia)();
            expect($this->sent)->toBe(['pago_confirmado_domicilio', 'recordatorio_ubicacion']);
        });

        it('sin vendedora, o con ella desactivada, le avisa al Admin; con la tienda cerrada espera a que abra', function () {
            ($this->pedido)(['status_id' => 6, 'agent_id' => 2]);
            DB::table('users')->where('id', 2)->update(['deactivated_at' => now()]);
            ($this->correr)();
            expect(($this->avisos)(1))->toHaveCount(0);
            ($this->dia)();
            expect(($this->avisos)(1))->toHaveCount(1)->and(($this->avisos)(2))->toHaveCount(0)
                ->and(DB::table('order_activity_logs')->where('action', 'storefront_confirm_no_stock')->value('description'))->toContain('al Admin');
        });

        it('el comprobante con problema o la tasa rara van primero; con la revisión apagada, le escribe la vendedora', function () {
            ($this->pedido)(['status_id' => 6, 'agent_id' => 2]);
            DB::table('receipt_checks')->update(['status' => 'fail']);
            ($this->dia)();
            expect(($this->avisos)(2))->toHaveCount(0)->and(($this->recuadro)())->toBe('review');

            config(['services.receipt_checks.mode' => 'off']);
            ($this->dia)();
            expect(($this->avisos)(2))->toHaveCount(1)->and($this->front->fresh()->confirm_status)->toBeNull()
                // nadie lo comprobó: no puede decir «su pago llegó bien»
                ->and(($this->avisos)(2)->first()->message)->toContain('Revisa su pago primero')->not->toContain('llegó bien;')
                ->and(($this->recuadro)())->toBe('no_stock_seller');
            ($this->pedido)(['status_id' => 7]);
            ($this->dia)();
            expect($this->front->fresh()->confirm_status)->toBe('seller')->and($this->sent)->toBe([]);
        });
    });

    it('validado con la tienda cerrada: espera a que abra (y ahí 5 a 15 minutos)', function () {
        ($this->ventana)();
        DB::table('receipt_checks')->update(['status' => 'ok']);
        ($this->correr)();
        expect($this->front->fresh()->confirm_due_at)->toBeNull();

        ($this->abrir)();
        ($this->correr)();
        expect($this->front->fresh()->confirm_due_at)->not->toBeNull();
    });
});

// ───────────────────────────── .223 ─────────────────────────────
// Dueño (14/12): "con 5 %: si la tasa de la tienda se aleja >5 % de Binance → «Revisar pago», sin confirmación automática;
// ver ambas tasas en Formulario de la tienda". El pedido sigue «Ya pagó» y la entrega no se frena (lo decide el arreglo (c)).

describe('.223: la tasa que se aleja', function () {
    beforeEach(function () {
        horaDeTrabajo168();
        tablas168();
        // lo que lee y guarda la revisión de comprobantes (ReceiptChecker), y el resumen y el vuelto de la orden
        Schema::table('receipt_checks', function ($t) {
            foreach (['kind', 'reference', 'currency', 'duplicate_reason', 'review_note'] as $c) {
                $t->string($c)->nullable();
            }
            $t->json('extracted')->nullable();
            $t->json('issues')->nullable();
            $t->decimal('amount', 14, 2)->nullable();
            foreach (['company_account_id', 'duplicate_of_check_id', 'reviewed_by'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
        });
        Schema::table('orders', function ($t) {
            $t->json('receipts_summary')->nullable();
            foreach (['change_covered_by', 'change_method_agency', 'change_method_company'] as $c) {
                $t->string($c)->nullable();
            }
            $t->decimal('change_amount_agency', 10, 2)->nullable();
            $t->decimal('change_amount_company', 10, 2)->nullable();
        });
        Schema::create('order_change_extras', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->json('change_payment_details')->nullable(),
            $t->string('change_receipt')->nullable(), $t->timestamps()]);
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake(); // con la cola 'sync' de las pruebas, AnalyzePaymentReceipt llamaría a OpenAI
        Http::preventStrayRequests();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        config(['services.receipt_checks.mode' => 'observe', 'services.openai.key' => 'sk-prueba']);
        App\Models\Setting::set('rate_binance_usd', 400);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        // la tienda abierta y el WhatsApp simulado (siempre con su plantilla de Meta)
        DB::table('business_days')->insert(['shop_id' => 4, 'date' => today()->toDateString(), 'open_at' => now()]);
        $this->sent = [];
        $this->mock(App\Services\WhatsAppService::class, function ($m) {
            $m->shouldReceive('sendTemplate')->andReturnUsing(function ($to, $name) {
                $this->sent[] = $name;

                return ['messages' => [['id' => 'wamid.' . count($this->sent)]]];
            });
            $m->shouldNotReceive('sendMessage');
        });
        $this->correr = fn () => app(App\Services\Storefront\PrepaidMessages::class)->run();
        // pagó por adelantado $51,50 con la tasa de su landing
        $this->pagar = fn (string $rate) => enviar164($this, ['payment' => 'pago_movil', 'rate' => $rate, 'receipt' => RECIBO168])->assertOk();
        // la IA leyó el comprobante: un pago móvil de esos Bs a la cuenta 6 (Banesco), de hoy y con confianza alta (o ilegible)
        $this->leido = function (float $bs, string $tipo = 'pago_movil') {
            $d = $tipo === 'ilegible' ? ['tipo' => 'ilegible', 'motivo_ilegible' => 'borrosa']
                : ['tipo' => 'pago_movil', 'monto' => $bs, 'moneda' => 'VES', 'referencia' => '00123456789', 'fecha' => today()->toDateString(),
                    'receptor_telefono' => '04140000000', 'receptor_identificacion' => 'V11111111', 'banco_destino' => 'Banesco', 'confianza' => 'alta'];
            DB::table('receipt_checks')->update(['kind' => $tipo, 'extracted' => json_encode($d), 'amount' => $d['monto'] ?? null, 'currency' => $d['moneda'] ?? null,
                'reference' => $d['referencia'] ?? null]);
            app(App\Services\Payments\ReceiptChecker::class)->evaluateOrder(Order::first());

            return App\Models\ReceiptCheck::first();
        };
        $this->codigos = fn ($check) => array_column($check->issues ?? [], 'code');
    });

    it('el pedido guarda la tasa del sistema al lado de la de la landing; el total no cambia', function () {
        App\Models\Setting::set('rate_binance_usd', 240);
        enviar164($this)->assertOk();
        $front = StorefrontOrder::first();

        expect($front->rate)->toBe(254.37)
            ->and($front->system_rate)->toBe(240.0)
            ->and($front->total_usd)->toBe(51.5)
            ->and((float) Order::first()->current_total_price)->toBe(51.5);
    });

    it('más de 5 %: «Revisar», en «Por aprobar» y sin «ya confirmamos» hasta aprobar', function () {
        ($this->pagar)('300');
        $order = Order::first();
        $check = ($this->leido)(15450);
        $issue = collect($check->issues)->firstWhere('code', 'store_rate');

        expect($check->status)->toBe('warning')
            ->and($issue['level'])->toBe('warning')
            ->and($issue['text'])->toContain('Bs 300,00')->toContain('Bs 400,00')->toContain('Con la del sistema serían Bs 20.600, no Bs 15.450')
            ->and(app(App\Services\Payments\ApprovalQueues::class)->receipts()->count())->toBe(1)
            ->and(App\Services\Storefront\PrepaidMessages::state($order->id))->toBe('review')
            ->and(App\Services\Storefront\PrepaidState::of($order)['state'])->toBe('rate');

        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();
        expect($this->sent)->toBe([])
            ->and(StorefrontOrder::first()->confirm_status)->toBeNull();

        // .234 (dueño, 14/12/2026: «Que no se entregue sin mi aprobación»): frena la entrega, en cualquier modo, hasta que
        // se apruebe el pago (antes decía «no frena la entrega»)
        foreach (['enforce', 'observe', 'off'] as $mode) {
            config(['services.receipt_checks.mode' => $mode]);
            expect(app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage(Order::first()))
                ->toStartWith('No se puede entregar todavía: el cliente pagó con la tasa de la tienda (Bs 300,00), un 25 % lejos de la Binance del sistema (Bs 400,00).');
        }
        config(['services.receipt_checks.mode' => 'observe']);

        // administración lo aprueba: ahora sí le llega solo el «ya confirmamos»
        DB::table('receipt_checks')->update(['reviewed_at' => now()]);
        expect(App\Services\Storefront\PrepaidMessages::state($order->id))->toBe('ok')
            ->and(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('validated');
        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();
        expect($this->sent)->toBe(['pago_confirmado_domicilio']);
    });

    it('aprobado después de los 3 días: ya no le llega solo, y la vendedora ve que se lo tiene que confirmar ella', function () {
        ($this->pagar)('300');
        ($this->leido)(15450);
        $this->travel(4)->days();
        DB::table('receipt_checks')->update(['reviewed_at' => now()]);
        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();

        expect(App\Services\Storefront\PrepaidMessages::state(Order::first()->id))->toBe('ok')
            ->and($this->sent)->toBe([])
            ->and(StorefrontOrder::first()->confirm_status)->toBeNull()
            // no «Pago validado. En unos minutos le llega…»: eso ya no pasa
            ->and(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('seller');
    });

    // dueño (14/12, al revisar la .223): si la agencia ya lo entregó, no le sale el «ya confirmamos… estamos preparando tu
    // envío… mándanos tu ubicación»: "ya tiene su producto"
    it('aprobado con el pedido ya entregado: no le sale el «ya confirmamos»; sin entregar, sí', function (bool $entregado) {
        ($this->pagar)('300');
        ($this->leido)(15450);
        // un pedido que la agencia entregó antes de que se aprobara el pago (con la .223 la tasa no frenaba; desde la .234 sí,
        // así que aquí se pasa a «Entregado» directo en la base)
        $entregado && Order::first()->update(['status_id' => 2]);
        ($this->correr)();
        DB::table('receipt_checks')->update(['reviewed_at' => now()]);
        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();
        ($this->correr)();

        expect(App\Services\Storefront\PrepaidMessages::state(Order::first()->id))->toBe('ok');
        if ($entregado) {
            expect($this->sent)->toBe([])
                ->and(DB::table('whatsapp_messages')->count())->toBe(0)
                ->and(StorefrontOrder::first()->confirm_status)->toBeNull()
                // no «Pago validado. En unos minutos le llega…»: no le va a llegar. .234 (el punto 1 de la .223): ya se
                // entregó, así que tampoco «Escríbele…»: «El pedido ya se entregó: no hace falta escribirle»
                ->and(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('delivered');
        } else {
            expect($this->sent)->toBe(['pago_confirmado_domicilio'])
                ->and(StorefrontOrder::first()->confirm_status)->toBe('sent')
                ->and(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('confirmed');
        }
    })->with(['ya entregado' => [true], 'sin entregar' => [false]]);

    it('sin la tasa del sistema y sin la de la landing, también «Revisar» (no se confirma solo un pago que no se pudo comparar)', function () {
        App\Models\Setting::set('rate_binance_usd', 0);
        ($this->pagar)('0');
        $order = Order::first();
        $check = ($this->leido)(15450);

        expect(StorefrontOrder::first()->rate)->toBeNull()
            ->and(StorefrontOrder::first()->system_rate)->toBe(0.0)
            ->and(collect($check->issues)->firstWhere('code', 'store_rate')['text'] ?? null)->toContain('la tienda no mandó la suya')
            ->and($check->status)->toBe('warning')
            ->and(App\Services\Storefront\PrepaidMessages::state($order->id))->toBe('review')
            ->and(App\Services\Storefront\PrepaidState::of($order)['state'])->toBe('rate');
        Sanctum::actingAs(User::find(1));
        $r = $this->getJson('/api/store-form')->assertOk();
        expect($r->json('rate_check.off'))->toBeTrue()
            ->and($r->json('orders.0.rate'))->toBeNull()
            ->and($r->json('orders.0.rate_review'))->toBe('pending');
    });

    it('el ilegible también lleva el aviso', function () {
        ($this->pagar)('300');
        $check = ($this->leido)(0, 'ilegible');

        expect($check->status)->toBe('unreadable')
            ->and(($this->codigos)($check))->toContain('store_rate');
    });

    it('aunque el trabajador viejo lo deje «Verificado», no se confirma solo', function () {
        ($this->pagar)('300');
        $order = Order::first();
        ($this->leido)(15450);
        // como lo dejaría el código de la .221: «Verificado» y sin avisos
        DB::table('receipt_checks')->update(['status' => 'ok', 'issues' => json_encode([])]);

        expect(App\Services\Storefront\PrepaidMessages::state($order->id))->toBe('review');
        ($this->correr)();
        $this->travel(16)->minutes();
        ($this->correr)();
        expect($this->sent)->toBe([]);

        // volver a comparar (con la misma tasa) le pone el aviso, y entra en «Por aprobar»
        app(App\Services\Payments\ReceiptChecker::class)->evaluateOrder($order);
        expect(($this->codigos)(App\Models\ReceiptCheck::first()))->toContain('store_rate')
            ->and(App\Models\ReceiptCheck::first()->status)->toBe('warning')
            ->and(app(App\Services\Payments\ApprovalQueues::class)->receipts()->count())->toBe(1);
        // Efectivo sin validar (paso 1, truco 19): volver a guardar los pagos ya no deja la tasa que se manda (300), sino la
        // Binance del sistema (400): el comprobante de Bs 15.450 no cubre los Bs 20.600 y queda «No cuadra», en «Por aprobar»
        Sanctum::actingAs(User::find(1));
        $this->putJson("/api/orders/{$order->id}/payment", ['payments' => [['method' => 'PAGOMOVIL', 'amount' => 51.5, 'rate' => 300]]])->assertOk();
        expect((float) DB::table('order_payments')->where('order_id', $order->id)->value('rate'))->toBe(400.0)
            ->and(App\Models\ReceiptCheck::first()->status)->toBe('fail')
            ->and(app(App\Services\Payments\ApprovalQueues::class)->receipts()->count())->toBe(1);

        // al aprobarlo, decide la regla de siempre
        DB::table('receipt_checks')->update(['reviewed_at' => now()]);
        expect(App\Services\Storefront\PrepaidMessages::state($order->id))->toBe('ok');
    });

    it('con 5 % o menos nada cambia', function () {
        ($this->pagar)('380');
        $check = ($this->leido)(19570);

        expect($check->status)->toBe('ok')
            ->and(($this->codigos)($check))->not->toContain('store_rate')
            ->and(App\Services\Storefront\PrepaidState::rateHold(Order::first()->id))->toBeNull()
            ->and(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('validated');
    });

    it('si la vendedora lo anota con la tasa del sistema, manda el monto', function () {
        ($this->pagar)('300');
        DB::table('order_payments')->update(['rate' => 400]);
        $check = ($this->leido)(15450);

        expect(($this->codigos)($check))->not->toContain('store_rate')
            ->and(collect($check->issues)->firstWhere('code', 'amount')['text'])->toContain('Monto insuficiente')
            ->and($check->status)->toBe('fail')
            ->and(App\Services\Storefront\PrepaidState::rateHold(Order::first()->id))->toBeNull();
    });

    it('un pedido de antes no se compara', function () {
        ($this->pagar)('300');
        StorefrontOrder::query()->update(['system_rate' => null]);
        $check = ($this->leido)(15450);

        expect(($this->codigos)($check))->not->toContain('store_rate')
            ->and($check->status)->toBe('ok')
            ->and(App\Services\Storefront\PrepaidState::rateHold(Order::first()->id))->toBeNull();
    });

    it('con la revisión apagada, la vendedora ve «Revisar pago»', function () {
        config(['services.receipt_checks.mode' => 'off']);
        ($this->pagar)('300');

        expect(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('rate_manual');
        ($this->correr)();
        expect(DB::table('order_activity_logs')->where('action', 'storefront_confirm_seller')->value('description'))
            ->toContain('La revisión automática de comprobantes está apagada')
            ->toContain('Revisar pago: el cliente pagó con la tasa de la tienda (Bs 300,00 por dólar), un 25 % debajo')
            ->and(StorefrontOrder::first()->confirm_status)->toBe('seller')
            // confirm_status 'seller' no lo tapa
            ->and(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('rate_manual')
            ->and($this->sent)->toBe([]);
    });

    it('el panel muestra la tasa de la landing al lado de la del sistema', function () {
        $tienda = ['Origin' => 'https://solobrillo.com'];
        $pagina = fn () => Illuminate\Support\Facades\Cache::get('storefront:page_rate');
        $this->get('/tienda/productos/7558816?tasa=380&precio=33', $tienda)->assertOk();
        $at = $pagina()['at'];
        expect($pagina()['rate'])->toBe(380.0);

        // la vista previa del panel manda la tasa del sistema: no cuenta
        $this->get('/tienda/productos/7558816?tasa=240&prueba=1', ['Origin' => 'http://localhost:5173'])->assertOk();
        expect($pagina()['rate'])->toBe(380.0);

        // se anota como mucho cada 10 minutos, o enseguida si cambia
        $this->travel(5)->minutes();
        $this->get('/tienda/productos/7558816?tasa=380', $tienda)->assertOk();
        expect($pagina()['at'])->toBe($at);
        $this->travel(6)->minutes();
        $this->get('/tienda/productos/7558816?tasa=380', $tienda)->assertOk();
        expect($pagina()['at'])->not->toBe($at);
        $this->get('/tienda/productos/7558816?tasa=381', $tienda)->assertOk();
        expect($pagina()['rate'])->toBe(381.0);

        Sanctum::actingAs(User::find(1));
        $this->get('/tienda/productos/7558816?tasa=380', $tienda)->assertOk();
        $check = $this->getJson('/api/store-form')->assertOk()->json('rate_check');
        expect($check['page'])->toEqual(380.0)
            ->and($check['page_at'])->toBe($pagina()['at'])
            ->and($check['system'])->toEqual(400.0)
            ->and($check['gap_pct'])->toEqual(-5.0)
            ->and($check['off'])->toBeFalse()
            ->and($check['max_pct'])->toBe(5);
        $this->get('/tienda/productos/7558816?tasa=300', $tienda)->assertOk();
        $check = $this->getJson('/api/store-form')->assertOk()->json('rate_check');
        expect($check['off'])->toBeTrue()
            ->and($check['gap_pct'])->toEqual(-25.0);

        // el pedido pagado a 300: sus dos tasas, y si falta revisarlo
        ($this->pagar)('300');
        ($this->leido)(15450);
        $o = $this->getJson('/api/store-form')->assertOk()->json('orders.0');
        expect($o['rate'])->toEqual(300.0)
            ->and($o['system_rate'])->toEqual(400.0)
            ->and($o['rate_gap_pct'])->toEqual(-25.0)
            ->and($o['rate_review'])->toBe('pending');
        DB::table('receipt_checks')->update(['reviewed_at' => now()]);
        expect($this->getJson('/api/store-form')->json('orders.0.rate_review'))->toBe('done');
    });

    it('«ya se revisó» solo cuando se aprueba, aunque la ventana de la orden vuelva a guardar el pago con la Binance de hoy', function () {
        ($this->pagar)('300');
        ($this->leido)(15450);
        // la pantalla vuelve a guardar los pagos siempre con la tasa de hoy (400): se va el aviso de la tasa y manda el monto
        Sanctum::actingAs(User::find(1));
        $this->putJson('/api/orders/' . Order::first()->id . '/payment', ['payments' => [['method' => 'PAGOMOVIL', 'amount' => 51.5, 'rate' => 400]]])->assertOk();
        expect(App\Models\ReceiptCheck::first()->status)->toBe('fail')
            ->and(App\Services\Storefront\PrepaidState::rateHold(Order::first()->id))->toBeNull()
            ->and($this->getJson('/api/store-form')->json('orders.0.rate_review'))->toBe('pending');

        DB::table('receipt_checks')->update(['reviewed_at' => now()]);
        expect($this->getJson('/api/store-form')->json('orders.0.rate_review'))->toBe('done');
    });

    // .234, la decisión del dueño (14/12/2026: «Que no se entregue sin mi aprobación»), con sus respuestas del 15/12/2026:
    // P1 (b) «Solo yo… soy el único que tiene ese poder» (solo el Admin aprueba ese pago) y P2 (a) «no se puede marcar
    // entregado si no está bien el comprobante» (se frena solo «Entregado», en los tres modos de la revisión)
    describe('.234: la tasa rara no se entrega sin que el Admin apruebe el pago', function () {
        beforeEach(function () {
            (require database_path('migrations/2026_12_15_131325_add_rate_approval_to_storefront_orders.php'))->up();
            Schema::create('order_updates', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
                $t->text('message')->nullable(), $t->string('image_path')->nullable(), $t->timestamps()]);
            DB::table('roles')->insert([['id' => 4, 'description' => 'Gerente'], ['id' => 5, 'description' => 'Master']]);
            DB::table('users')->insert([['id' => 30, 'names' => 'Geri', 'role_id' => 4], ['id' => 31, 'names' => 'Mati', 'role_id' => 5]]);
            $this->freno = fn () => app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage(Order::first()->fresh());
            $this->texto = 'No se puede entregar todavía: el cliente pagó con la tasa de la tienda (Bs 300,00), un 25 % lejos de la Binance del sistema (Bs 400,00).'
                . ' Solo el Admin aprueba ese pago («Aprobar el pago», en el recuadro «YA PAGÓ POR ADELANTADO» del pedido).';
            $this->aprobar = fn (int $user, array $body = []) => $this->actingAs(User::find($user), 'sanctum')
                ->postJson('/api/orders/' . Order::first()->id . '/prepaid-rate/approve', $body);
        });

        it('«Entregado» da 422 en «off», «observe» y «enforce», también para el Admin', function (string $mode) {
            config(['services.receipt_checks.mode' => $mode]);
            ($this->pagar)('300');
            $mode === 'off' || ($this->leido)(15450);
            Sanctum::actingAs(User::find(1));

            $r = $this->putJson('/api/orders/' . Order::first()->id . '/status', ['status' => 'Entregado'])->assertStatus(422);
            expect($r->json('message'))->toBe($this->texto)
                ->and($r->json('receipt_check_block'))->toBeTrue()
                ->and(Order::first()->status_id)->toBe(1);
        })->with(['off', 'observe', 'enforce']);

        it('volver a guardar los pagos con la Binance de hoy no lo suelta (el aviso de la tasa se va, el freno no)', function () {
            ($this->pagar)('300');
            ($this->leido)(15450);
            Sanctum::actingAs(User::find(1));
            $this->putJson('/api/orders/' . Order::first()->id . '/payment', ['payments' => [['method' => 'PAGOMOVIL', 'amount' => 51.5, 'rate' => 400]]])->assertOk();

            expect(App\Services\Storefront\PrepaidState::rateHold(Order::first()->id))->toBeNull()
                ->and(($this->freno)())->toBe($this->texto)
                ->and(App\Services\Storefront\PrepaidMessages::state(Order::first()->id))->toBe('review');
        });

        it('solo el Admin aprueba el pago (P1): la vendedora, el Gerente y el Master, 403', function () {
            ($this->pagar)('300');
            // (la agencia también, por la misma ruta role:Admin; aquí no se prueba porque su filtro del chat interno pide tablas
            // que esta base en memoria no tiene)
            foreach ([2, 30, 31] as $user) {
                ($this->aprobar)($user)->assertForbidden();
            }
            expect(StorefrontOrder::first()->rate_approved_at)->toBeNull()
                ->and(($this->freno)())->toBe($this->texto);
        });

        it('el Admin lo aprueba: queda en el historial, el aviso de la tasa se va, sale solo el «ya confirmamos» y ya se entrega', function () {
            ($this->pagar)('300');
            $check = ($this->leido)(15450);
            expect(($this->codigos)($check))->toContain('store_rate');

            $r = ($this->aprobar)(1, ['note' => 'Lo vi en Banesco'])->assertOk();
            expect($r->json('message'))->toBe('Pago aprobado: ya se puede entregar.')
                ->and($r->json('prepaid.state'))->toBe('validated')
                ->and(StorefrontOrder::first()->rate_approved_by)->toBe(1)
                ->and(DB::table('order_updates')->value('message'))->toContain('El Admin aprobó el pago con la tasa rara')->toContain('Bs 300,00')->toContain('Nota: Lo vi en Banesco')
                // se revisa otra vez sin la tasa: el comprobante (que cuadra con la tasa con que pagó) queda «Verificado»
                ->and(($this->codigos)(App\Models\ReceiptCheck::first()))->not->toContain('store_rate')
                ->and(App\Models\ReceiptCheck::first()->status)->toBe('ok')
                ->and(App\Services\Storefront\PrepaidMessages::state(Order::first()->id))->toBe('ok')
                ->and(($this->freno)())->toBeNull();
            foreach (['enforce', 'off'] as $mode) {
                config(['services.receipt_checks.mode' => $mode]);
                expect(($this->freno)())->toBeNull();
            }
            config(['services.receipt_checks.mode' => 'observe']);
            ($this->correr)();
            $this->travel(16)->minutes();
            ($this->correr)();
            expect($this->sent)->toBe(['pago_confirmado_domicilio']);

            // otra vez: ya no hay nada por aprobar
            ($this->aprobar)(1)->assertStatus(422);
        });

        it('el «Aprobar» de un comprobante de ese pedido también es solo del Admin (P1); el del Admin suelta el freno', function () {
            ($this->pagar)('300');
            $check = ($this->leido)(15450);
            $url = '/api/orders/' . Order::first()->id . "/receipt-checks/{$check->id}/approve";
            Sanctum::actingAs(User::find(30));
            expect($this->postJson($url)->assertForbidden()->json('message'))->toContain('solo el Admin lo aprueba');
            Sanctum::actingAs(User::find(31));
            $this->postJson($url)->assertForbidden();
            expect(($this->freno)())->toBe($this->texto);

            Sanctum::actingAs(User::find(1));
            $this->postJson($url, ['note' => 'Revisado'])->assertOk();
            expect(($this->freno)())->toBeNull()
                ->and(($this->codigos)(App\Models\ReceiptCheck::first()))->not->toContain('store_rate');
        });

        it('uno que la agencia ya entregó sin aprobar (con la .223 no frenaba): el recuadro no dice «todavía no se puede entregar», pero sigue por aprobar', function () {
            ($this->pagar)('300');
            ($this->leido)(15450);
            Order::first()->update(['status_id' => 2]);
            Sanctum::actingAs(User::find(1));

            expect(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('review')
                ->and($this->getJson('/api/store-form')->json('orders.0.rate_review'))->toBe('pending')
                // no cuenta en «Tu día» como un pago que frena (ya se entregó)
                ->and(app(App\Services\Payments\ApprovalQueues::class)->counts()['rate_holds'])->toBe(0);
            ($this->aprobar)(1)->assertOk();
            expect($this->getJson('/api/store-form')->json('orders.0.rate_review'))->toBe('done');
        });

        it('con 5,0 % no frena; en un cambio o una devolución, tampoco', function () {
            ($this->pagar)('380');
            expect(($this->freno)())->toBeNull();
            StorefrontOrder::query()->update(['rate' => 300]);
            expect(($this->freno)())->toBe($this->texto);
            Order::query()->update(['is_exchange' => true]);
            expect(($this->freno)())->toBeNull();
            Order::query()->update(['is_exchange' => false, 'is_return' => true]);
            expect(($this->freno)())->toBeNull();
        });

        it('con la revisión apagada: «Pedidos del formulario» lo marca hasta aprobar, y la vendedora recibe el aviso de que solo el Admin lo aprueba', function () {
            config(['services.receipt_checks.mode' => 'off']);
            ($this->pagar)('300');
            ($this->correr)();
            Sanctum::actingAs(User::find(1));
            expect($this->getJson('/api/store-form')->json('orders.0.rate_review'))->toBe('pending')
                ->and(DB::table('order_activity_logs')->where('action', 'storefront_confirm_seller')->value('description'))
                ->toContain('solo el Admin lo aprueba («Aprobar el pago»)');

            ($this->aprobar)(1)->assertOk();
            expect($this->getJson('/api/store-form')->json('orders.0.rate_review'))->toBe('done')
                ->and(App\Services\Storefront\PrepaidState::of(Order::first())['state'])->toBe('seller')
                ->and(($this->freno)())->toBeNull();
        });

        it('«Tu día» lo cuenta aparte («1 pago del formulario con la tasa rara espera tu aprobación») hasta que se aprueba', function () {
            ($this->pagar)('300');
            ($this->leido)(15450);
            $counts = app(App\Services\Payments\ApprovalQueues::class)->counts();
            expect($counts['rate_holds'])->toBe(1)
                // su comprobante no se cuenta otra vez como «frena» ni como «solo avisa»
                ->and($counts['receipts_blocking'] + $counts['receipts_notice'])->toBe(0)
                ->and(App\Services\Calendar\Rules\ReminderRules::approvalsText($counts))->toBe('1 pago del formulario con la tasa rara espera tu aprobación.');
            $task = App\Services\Calendar\Rules\ReminderRules::occurrence('approvals', today()->toDateString(), today()->toDateString(), ['approvals' => $counts]);
            expect(array_column($task['actions'], 'link'))->toContain('/formulario-tienda')
                ->and($task['auto_done'])->toBeFalse();

            ($this->aprobar)(1)->assertOk();
            expect(app(App\Services\Payments\ApprovalQueues::class)->counts()['rate_holds'])->toBe(0);
        });
    });
});

// ───────────────────────────── .223 (tienda-3) ─────────────────────────────
// Dueño (14/12): "los avisos a Meta por la cola normal que reintenta, siempre con el mismo event_id (Meta cuenta uno;
// comprobarlo en las pruebas); el que no llegó se ve en «Pedidos del formulario»".

describe('.223: los avisos a Meta del formulario van por la cola y se reintentan', function () {
    beforeEach(function () {
        StorefrontCatalog::saveSettings(['pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba']);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        Illuminate\Support\Facades\Bus::fake();
        Http::preventStrayRequests();
        // el intento N del trabajador de la cola (él cuenta los intentos)
        $this->intento = function (int $n, string $event, ?int $time = null) {
            $j = (new App\Jobs\SendStorefrontEvent(1, $event, $time))->withFakeQueueInteractions();
            $j->job->attempts = $n;
            $j->handle(app(MetaCapi::class));

            return $j;
        };
    });

    it('al pedir, el «pedido hecho» y el Purchase van a la cola (no después de responder, que era un solo intento)', function () {
        enviar164($this)->assertOk();

        Illuminate\Support\Facades\Bus::assertDispatched(App\Jobs\SendStorefrontEvent::class,
            fn ($j) => $j->event === 'AddPaymentInfo' && $j->storefrontOrderId === 1 && $j->time === null);
        Illuminate\Support\Facades\Bus::assertDispatched(App\Jobs\SendStorefrontEvent::class,
            fn ($j) => $j->event === 'Purchase' && $j->storefrontOrderId === 1 && $j->time === null);
        Illuminate\Support\Facades\Bus::assertNotDispatchedAfterResponse(App\Jobs\SendStorefrontEvent::class);
        // el mismo pedido reenviado en 30 minutos no manda nada más
        enviar164($this)->assertOk();
        Illuminate\Support\Facades\Bus::assertDispatchedTimes(App\Jobs\SendStorefrontEvent::class, 2);
    });

    it('cada reintento lleva el mismo event_id y la misma hora: Meta cuenta uno solo', function () {
        enviar164($this)->assertOk();
        $front = StorefrontOrder::first();
        $falla = ['error' => ['message' => 'Service temporarily unavailable']];
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push($falla, 503)->push($falla, 503)->push(['events_received' => 1])      // el "pedido hecho"
            ->push($falla, 503)->push($falla, 503)->push(['events_received' => 1])      // el Purchase al pedir
            ->push($falla, 503)->push($falla, 503)->push(['events_received' => 1])]);   // el Purchase al entregar
        $eventos = fn () => Http::recorded()->map(fn ($x) => $x[0]['data'][0])->values();

        // el "pedido hecho": falla, a los 30 segundos falla otra vez, a los 2 minutos llega
        ($this->intento)(1, MetaCapi::PLACED)->assertReleased(30);
        expect($front->fresh()->placed_capi_status)->toBe('failed')
            ->and($front->fresh()->placed_capi_error)->toBe('Service temporarily unavailable');
        $this->travel(30)->seconds();
        ($this->intento)(2, MetaCapi::PLACED)->assertReleased(120);
        $this->travel(2)->minutes();
        ($this->intento)(3, MetaCapi::PLACED)->assertNotReleased();
        expect($front->fresh()->placed_capi_status)->toBe('sent')
            ->and($front->fresh()->placed_capi_error)->toBeNull();
        // ya llegó: otra vuelta no manda nada
        ($this->intento)(3, MetaCapi::PLACED)->assertNotReleased();
        Http::assertSentCount(3);
        $placed = $eventos();
        expect($placed->pluck('event_name')->all())->toBe(array_fill(0, 3, 'AddPaymentInfo'))
            ->and($placed->pluck('event_id')->all())->toBe(array_fill(0, 3, 'nuv-pedido-1'))
            ->and($placed->pluck('event_time')->all())->toBe(array_fill(0, 3, $front->created_at->timestamp))
            ->and($placed->pluck('custom_data.order_id')->all())->toBe(array_fill(0, 3, 'WEB-1'));

        // el Purchase al pedir: lo mismo, siempre 'nuv-web-1'
        foreach ([1, 2, 3] as $n) {
            ($this->intento)($n, MetaCapi::PURCHASE);
        }
        $purchase = $eventos()->slice(3, 3)->values();
        expect($purchase->pluck('event_name')->all())->toBe(array_fill(0, 3, 'Purchase'))
            ->and($purchase->pluck('event_id')->all())->toBe(array_fill(0, 3, 'nuv-web-1'))
            ->and($purchase->pluck('event_time')->all())->toBe(array_fill(0, 3, $front->created_at->timestamp))
            ->and($purchase->pluck('custom_data.order_id')->all())->toBe(array_fill(0, 3, 'WEB-1'))
            ->and($front->fresh()->capi_status)->toBe('sent')
            ->and($front->fresh()->capi_error)->toBeNull();

        // el Purchase al entregar (como en una campaña «al entregar»): los 3 con la hora que le dio la entrega
        $front->fresh()->forceFill(['capi_status' => null])->save();
        foreach ([1, 2, 3] as $n) {
            ($this->intento)($n, MetaCapi::PURCHASE, 1_800_000_000);
        }
        $delivered = $eventos()->slice(6, 3)->values();
        expect($delivered->pluck('event_id')->all())->toBe(array_fill(0, 3, 'nuv-web-1'))
            ->and($delivered->pluck('event_time')->all())->toBe(array_fill(0, 3, 1_800_000_000))
            ->and($front->fresh()->capi_status)->toBe('sent');
        Http::assertSentCount(9);
    });

    it('si Meta no contesta (se corta), también se reintenta', function () {
        enviar164($this)->assertOk();
        Http::fake(['graph.facebook.com/*' => Http::failedConnection('timeout')]);

        ($this->intento)(1, MetaCapi::PLACED)->assertReleased(30);
        expect(StorefrontOrder::first()->placed_capi_status)->toBe('failed')
            ->and(StorefrontOrder::first()->placed_capi_error)->toContain('timeout');
    });

    it('el motivo de una conexión cortada no guarda ni muestra la clave de Meta (que va en la dirección)', function () {
        enviar164($this)->assertOk();
        // como el de verdad: "cURL error 6: Could not resolve host: … for https://graph.facebook.com/…/events?access_token=EAAprueba."
        Http::fake(['graph.facebook.com/*' => Http::failedConnection()]);

        ($this->intento)(1, MetaCapi::PLACED)->assertReleased(30);
        ($this->intento)(1, MetaCapi::PURCHASE)->assertReleased(30);
        $front = StorefrontOrder::first();
        $test = app(MetaCapi::class)->test($front, $front->created_at->timestamp, 'TEST123');
        expect($front->placed_capi_error)->toContain('Could not resolve host')->toContain('access_token=***')->not->toContain('EAAprueba')
            ->and($front->capi_error)->toContain('Could not resolve host')->not->toContain('EAAprueba')
            // tampoco el aviso de «Probar el Purchase al entregar»
            ->and($test['ok'])->toBeFalse()
            ->and($test['error'])->toContain('Could not resolve host')->not->toContain('EAAprueba');
    });

    it('el «pedido hecho» que no llegó se ve en «Pedidos del formulario» y en «Técnico»', function () {
        enviar164($this)->assertOk();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 400)]);
        foreach ([1, 2, 3] as $n) {
            ($this->intento)($n, MetaCapi::PLACED);
        }
        Http::assertSentCount(3);

        Sanctum::actingAs(User::find(1));
        $r = $this->getJson('/api/store-form')->assertOk();
        $technical = collect($r->json('kpis.kpis'))->firstWhere('key', 'technical');
        expect($r->json('orders.0.placed'))->toBe('failed')
            ->and($r->json('orders.0.placed_error'))->toBe('Invalid OAuth access token.')
            ->and((new StorefrontKpis())->web(7)['placed_failed'])->toBe(1)
            ->and($technical['value'])->toEqual(1.0)
            ->and($technical['state'])->toBe('bad')
            ->and($technical['note'])->toContain('«Pedido hecho» que no llegó a la API de Meta: 1');

        // recién hecho todavía se está mandando; a los 10 minutos, el panel lo dice en rojo
        expect($r->json('orders.0.recent'))->toBeTrue();
        $this->travel(11)->minutes();
        expect($this->getJson('/api/store-form')->json('orders.0.recent'))->toBeFalse();
    });
});

// .242 (dueño, 14/12/2026): el formulario no pierde pedidos.
// - tienda-4: si el cliente vuelve a enviar en 30 minutos con algo distinto (la foto de su pago, otra oferta, otro lugar u
//   otra forma de pago), es el mismo pedido, pero lo nuevo queda: la foto en los comprobantes y una nota que la vendedora ve.
// - tienda-5: la página de más de un día pide una firma nueva (no es un robot); el tope por conexión se lee, se cuenta y su
//   número por hora está en «Ajustes»; el número de contacto para quien pagó y no pudo enviar.
// - negocio-1: un producto «En testeo» sin stock se pide igual (al recibir) y el pedido entra a «Sin Stock».
function auditoria242(): void
{
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action', 40), $t->string('entity_type', 40),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(),
        $t->timestamp('created_at')->nullable()]);
}

describe('.242: el formulario no pierde pedidos', function () {
    beforeEach(function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake(); // con la cola 'sync' de las pruebas, AnalyzePaymentReceipt llamaría a OpenAI
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->notas = fn (string $action) => DB::table('order_activity_logs')->where('action', $action)->pluck('description')->all();
        $this->sinStock = function () {
            foreach ([120, 121, 130] as $w) {
                stock172($w, 0);
            }
            Illuminate\Support\Facades\Cache::flush();
        };
        $this->enTesteo = function (string $phase = 'testing') {
            DB::table('product_profiles')->updateOrInsert(['product_id' => 7], ['phase' => $phase]);
            Illuminate\Support\Facades\Cache::flush();
        };
    });

    it('tienda-4: pidió al recibir a domicilio y a los 12 minutos vuelve con pago móvil y su foto: el mismo pedido, con la foto y la nota', function () {
        $this->sources->shouldReceive('record')->once();
        $this->intake->shouldReceive('finish')->once();
        enviar164($this)->assertOk();
        $this->travel(12)->minutes();

        $r = enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        $order = Order::first();
        $receipt = DB::table('payment_receipts')->where('order_id', $order->id)->first();
        $nota = ($this->notas)('storefront_changed');

        expect($r->json())->toMatchArray(['duplicate' => true, 'changed' => true, 'order' => 'WEB-1', 'payment' => 'pago_movil'])
            ->and(urldecode($r->json('whatsapp')))->toContain('Ya lo pagué por pago móvil')
            ->and(Order::count())->toBe(1)
            ->and(DB::table('payment_receipts')->count())->toBe(1)
            ->and($receipt->original_name)->toBe('comprobante-WEB-1-2.png')
            ->and(Illuminate\Support\Facades\Storage::disk('public')->exists($receipt->path))->toBeTrue()
            // el pedido no se cambia solo: ni el candado de «Entregado», ni el pago, ni «Ya pagó», ni cómo pagó en el formulario
            ->and($order->payment_receipt)->toBeNull()
            ->and(DB::table('order_payments')->count())->toBe(0)
            ->and($order->prepaid_at)->toBeNull()
            ->and(StorefrontOrder::first()->payment)->toBe('cod')
            ->and($nota)->toHaveCount(1)
            ->and($nota[0])->toContain('El cliente volvió a enviar el formulario a los 12 minutos con cambios:')
            ->toContain('otra forma de pago: pago móvil (antes al recibir)')
            ->toContain('mandó la foto de un comprobante de pago (está en los comprobantes del pedido)')
            ->toContain('El pedido no se cambió solo: confírmalo con el cliente por WhatsApp y corrígelo si hace falta.')
            ->toContain('Ojo: es a domicilio y aquí no se puede marcar «Ya pagó»')
            ->toContain('avísale a la agencia por el chat del pedido que no le cobre')
            ->and(($this->notas)('storefront_repeat'))->toBe([]);

        $changes = App\Services\Storefront\StorefrontOrders::changesOf($order);
        expect($changes)->toHaveCount(1)
            ->and($changes[0]['minutes'])->toBe(12)
            ->and($changes[0]['changes'])->toHaveCount(2)
            ->and($changes[0]['warning'])->toBeTrue();
    });

    it('tienda-4: con la revisión de comprobantes en «enforce», la foto del reenvío se revisa y frena «Entregado» hasta que alguien la mire', function () {
        config(['services.receipt_checks.mode' => 'enforce', 'services.openai.key' => 'sk-prueba']);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this)->assertOk();
        $this->travel(12)->minutes();
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();

        expect(DB::table('receipt_checks')->where('status', 'pending')->count())->toBe(1)
            ->and(DB::table('receipt_checks')->value('payment_receipt_id'))->toBe(DB::table('payment_receipts')->value('id'))
            ->and(app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage(Order::first()->fresh()))
            ->toBe('Todavía se está revisando el comprobante. Intenta de nuevo en unos segundos.');
        Illuminate\Support\Facades\Bus::assertDispatched(App\Jobs\AnalyzePaymentReceipt::class);
    });

    it('tienda-4: otra oferta y otra ciudad van en una sola nota (sin el «Ojo»: no pagó); el pedido sigue igual', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        enviar164($this)->assertOk();
        $r = enviar164($this, ['offer' => 33, 'city' => 2, 'address' => 'Av. Bolívar 10, Valencia'])->assertOk();
        $nota = ($this->notas)('storefront_changed');
        $order = Order::first();

        expect($r->json('changed'))->toBeTrue()->and($r->json('payment'))->toBe('cod')
            ->and($nota)->toHaveCount(1)
            ->and($nota[0])->toContain('otra oferta: «LLEVA 1 GALÓN» (antes «LLEVA 2 GALONES CON 25% DE DESCUENTO»)')
            ->toContain('otro lugar: Carabobo, «Av. Bolívar 10, Valencia» (antes Distrito Capital)')
            ->not->toContain('Ojo')
            ->and($order->city_id)->toBe(1)
            ->and((float) $order->current_total_price)->toBe(51.5)
            ->and(DB::table('order_products')->value('quantity'))->toBe(2)
            ->and(DB::table('payment_receipts')->count())->toBe(0);
    });

    it('tienda-4: reenviado igual, con la misma foto: «no hace falta enviarlo otra vez», sin nota de cambios ni otra foto', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        $r = enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();

        expect($r->json('duplicate'))->toBeTrue()->and($r->json('changed'))->toBeFalse()
            ->and(($this->notas)('storefront_repeat'))->toHaveCount(1)
            ->and(($this->notas)('storefront_changed'))->toBe([])
            ->and(DB::table('payment_receipts')->count())->toBe(1);
    });

    it('tienda-4: repite el mismo reenvío (con mala señal no le llegó la respuesta): no se anota dos veces; si trae otro cambio, sí', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        enviar164($this)->assertOk();
        $this->travel(5)->minutes();
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        $r = enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();

        // lee el mismo texto («Guardamos lo que cambiaste…») y el WhatsApp con pago móvil, pero la vendedora no ve el cambio dos veces
        expect($r->json())->toMatchArray(['duplicate' => true, 'changed' => true, 'payment' => 'pago_movil'])
            ->and(($this->notas)('storefront_changed'))->toHaveCount(1)
            ->and(($this->notas)('storefront_repeat'))->toBe(['El cliente volvió a enviar el formulario de la tienda con los mismos cambios de antes: es el mismo pedido.'])
            ->and(DB::table('payment_receipts')->count())->toBe(1);

        // con otra oferta además, eso sí es nuevo (la foto ya está: no se guarda otra vez)
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'offer' => 33])->assertOk();
        $changes = App\Services\Storefront\StorefrontOrders::changesOf(Order::first());
        expect($changes)->toHaveCount(2)
            ->and($changes[1]['changes'])->toBe(['otra oferta: «LLEVA 1 GALÓN» (antes «LLEVA 2 GALONES CON 25% DE DESCUENTO»)',
                'otra forma de pago: pago móvil (antes al recibir)'])
            ->and(DB::table('payment_receipts')->count())->toBe(1);
    });

    it('tienda-4: si la vendedora ya canceló el primero, el reenvío con la foto sigue siendo el mismo pedido (como hoy)', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        enviar164($this)->assertOk();
        Order::query()->update(['status_id' => 3]);
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();

        expect(Order::count())->toBe(1)
            ->and(DB::table('payment_receipts')->where('order_id', Order::first()->id)->count())->toBe(1)
            ->and(($this->notas)('storefront_changed'))->toHaveCount(1);
    });

    it('tienda-5: una página abierta más de un día no es un robot: «expired» (pide una firma nueva); el campo escondido sigue frenando', function () {
        $old = now()->subSeconds(86401)->timestamp;
        $sig = StorefrontRules::sign($old, (string) config('app.key'));

        expect(enviar164($this, ['ts' => $old, 'sig' => $sig])->assertStatus(422)->json())->toBe(['ok' => false, 'expired' => true])
            ->and(enviar164($this, ['ts' => $old, 'sig' => $sig, 'hp' => 'http://spam'])->assertStatus(422)->json())
            ->toBe(['ok' => false, 'message' => App\Services\Storefront\StorefrontOrders::LIMIT_DAY])
            ->and(Order::count())->toBe(0);
    });

    it('tienda-5: el 6.º pedido del minuto desde la misma conexión: «busy» que la tienda puede leer, y se cuenta', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        foreach (range(1, 5) as $i) {
            enviar164($this, ['phone' => sprintf('0414%07d', $i)])->assertOk();
        }
        $r = enviar164($this, ['phone' => '04140000006'])->assertStatus(429);

        expect($r->json())->toBe(['ok' => false, 'busy' => true])
            ->and($r->headers->get('Access-Control-Allow-Origin'))->toBe('https://solobrillo.com')
            ->and(DB::table('storefront_events')->where('product_id', 7)->where('kind', 'ip_limit')->value('count'))->toBe(1)
            ->and(Order::count())->toBe(5);
    });

    it('tienda-5: el tope de la hora sale de «Ajustes»: con 10, el pedido 11 de la hora se frena; con 20, entra', function (int $max, int $status) {
        StorefrontCatalog::saveSettings(['ip_hour_max' => $max]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        foreach (range(1, 10) as $i) {
            enviar164($this, ['phone' => sprintf('0414%07d', $i)])->assertOk();
            if ($i % 5 === 0) {
                $this->travel(2)->minutes(); // otro minuto: no lo frena el tope de 5 por minuto
            }
        }

        enviar164($this, ['phone' => '04140000011'])->assertStatus($status);
        expect(Order::count())->toBe($status === 200 ? 11 : 10);
    })->with([[10, 429], [20, 200]]);

    it('tienda-5: la configuración trae el número de contacto (el de «Tu WhatsApp»)', function () {
        expect($this->get('/tienda/productos/7558816', ['Origin' => 'https://solobrillo.com'])->json('contact'))
            ->toBe(['number' => '+584221792891', 'text' => '0422-1792891']);
    });

    it('tienda-5: la página cuenta los envíos con pago móvil que fallaron y quién vio el número; los frenados los cuenta solo el servidor', function () {
        $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['p' => '7558816', 'kinds' => ['send_failed', 'contact', 'ip_limit']]));

        expect(DB::table('storefront_events')->pluck('count', 'kind')->all())->toBe(['send_failed' => 1, 'contact' => 1])
            ->and((new StorefrontKpis())->web(7))->toMatchArray(['send_failed' => 1, 'contact' => 1, 'ip_limit' => 0]);
    });

    it('negocio-1: un producto en testeo sin stock sale en todas sus ciudades con delivery, con todas sus ofertas', function () {
        ($this->enTesteo)();
        ($this->sinStock)();
        $c = $this->get('/tienda/productos/7558816')->assertOk()->json();

        expect($c['available'])->toBeTrue()
            ->and($c['no_stock_ok'])->toBeTrue()
            ->and(array_column($c['cities'], 'name'))->toBe(['Aragua', 'Carabobo', 'Distrito Capital'])
            ->and(array_column(array_column($c['cities'], 'stock'), 'all'))->toBe([0, 0, 0])
            ->and($c['offers'])->toHaveCount(3);
    });

    it('negocio-1: pedido al recibir de un producto en testeo sin stock: entra (y el alta lo pasa a «Sin Stock»), sin la nota de agotado', function () {
        ($this->enTesteo)();
        ($this->sinStock)();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();

        enviar164($this)->assertOk();
        expect(Order::count())->toBe(1)->and(($this->notas)('storefront_sold_out'))->toBe([]);
    });

    it('negocio-1: con el ajuste apagado, o si el producto no está en testeo, sin stock no sale nada (como antes)', function (string $phase, bool $on) {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        ($this->enTesteo)($phase);
        StorefrontCatalog::saveSettings(['testing_no_stock' => $on]);
        ($this->sinStock)();

        $c = $this->get('/tienda/productos/7558816')->json();
        expect($c['available'])->toBeFalse()->and($c['no_stock_ok'])->toBeFalse()->and($c['cities'])->toBe([]);
        enviar164($this)->assertStatus(422)->assertJson(['stock' => true, 'city' => 'Distrito Capital']);
        expect(Order::count())->toBe(0);
    })->with([['testing', false], ['iterate', true]]);

    it('negocio-1: en testeo, el que ya pagó con pago móvil sin stock entra con el aviso de agotado, como siempre', function () {
        ($this->enTesteo)();
        ($this->sinStock)();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();

        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        expect(($this->notas)('storefront_sold_out'))->toHaveCount(1);
    });

    it('negocio-1 y tienda-5: en el panel, «Hoy sale en» sabe que está en testeo; los dos ajustes se guardan y quedan en la auditoría', function () {
        auditoria242();
        ($this->enTesteo)();
        Sanctum::actingAs(User::find(1));
        $r = $this->getJson('/api/store-form')->assertOk();
        expect($r->json('selected.0.stock.testing'))->toBeTrue()
            ->and($r->json('settings.testing_no_stock'))->toBeTrue()
            ->and($r->json('settings.ip_hour_max'))->toBe(20);

        $saved = $this->putJson('/api/store-form/settings', ['testing_no_stock' => false, 'ip_hour_max' => 50] + $r->json('settings'))->assertOk()->json('settings');
        expect($saved['testing_no_stock'])->toBeFalse()->and($saved['ip_hour_max'])->toBe(50)
            ->and(DB::table('inventory_audit_logs')->orderBy('id')->pluck('action')->all())->toBe(['storefront_testing_no_stock', 'storefront_ip_hour_max'])
            ->and($this->getJson('/api/store-form')->json('selected.0.stock.testing'))->toBeFalse();
        $this->putJson('/api/store-form/settings', ['ip_hour_max' => 5] + $saved)->assertStatus(422);
        expect(DB::table('inventory_audit_logs')->count())->toBe(2);
    });

    it('negocio-1: la migración lo enciende al publicar, una sola vez y sin pisar lo que eligió el dueño', function () {
        auditoria242();
        $migration = fn () => require database_path('migrations/2026_12_15_170000_storefront_testing_no_stock_on_at_publish.php');
        // los ajustes como estaban antes de esta versión (sin la clave nueva)
        $read = fn () => json_decode((string) DB::table('settings')->where('key', 'storefront_form')->value('value'), true);
        DB::table('settings')->where('key', 'storefront_form')->update(['value' => json_encode(array_diff_key($read(), ['testing_no_stock' => 1]))]);

        $migration()->up();
        $migration()->up();
        expect($read()['testing_no_stock'])->toBeTrue()
            ->and($read()['enabled'])->toBeTrue()->and($read()['product_ids'])->toBe([7])
            ->and(DB::table('inventory_audit_logs')->where('action', 'storefront_testing_no_stock')->count())->toBe(1);

        // volver atrás lo quita solo si nadie lo cambió después; si el dueño lo apagó, correrla otra vez no lo prende
        $migration()->down();
        expect($read())->not->toHaveKey('testing_no_stock');
        StorefrontCatalog::saveSettings(['testing_no_stock' => false]);
        $migration()->up();
        expect(StorefrontCatalog::settings()['testing_no_stock'])->toBeFalse();
    });
});

// ───────────────────────────── Ofertas por ciudad ─────────────────────────────
// Dueño (15/12/2026, «apruebo todo»): manda la ciudad del cliente. Su ciudad sale si hay para la oferta más chica; al elegirla,
// la página deja solo las ofertas y tallas que esa agencia puede despachar hoy (las demás, en gris) y, si la marcada no alcanza,
// la cambia sola por la más grande que sí hay y lo dice en una línea (eso lo hace cargador.js). Aquí, lo que le manda el
// servidor: el interruptor, la oferta más chica y de qué ciudad salen las encomiendas. Al confirmar, el servidor revisa igual.
describe('Ofertas por ciudad: manda la ciudad del cliente', function () {
    beforeEach(function () {
        // «LLEVA 2» sale marcada, como en la ficha
        DB::table('product_offers')->update(['is_default' => false]);
        DB::table('product_offers')->where('id', 32)->update(['is_default' => true]);
    });

    it('con «LLEVA 2» marcada y Carabobo con 1, Carabobo sale (alcanza la más chica) y la página sabe que manda la ciudad', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        stock172(121, 1);
        stock172(130, 0); // Aragua sin nada: no sale
        $c = $this->get('/tienda/productos/7558816')->assertOk()->json();

        expect(array_column($c['cities'], 'name'))->toBe(['Carabobo', 'Distrito Capital'])
            ->and(array_column($c['cities'], 'stock', 'name'))->toBe(['Carabobo' => ['all' => 1, 'sizes' => []], 'Distrito Capital' => ['all' => 3, 'sizes' => []]])
            ->and($c['offers_by_city'])->toBeTrue()
            ->and($c['min_units'])->toBe(1)
            ->and(array_column($c['offers'], 'is_default', 'units'))->toBe([3 => false, 2 => true, 1 => false])
            ->and($c['courier'])->toBeNull();
    });

    it('la oferta más chica es la más chica de las activas: sin «LLEVA 1», Carabobo con 1 no sale', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        DB::table('product_offers')->where('id', 33)->update(['is_active' => false]);
        stock172(121, 1);
        $c = $this->get('/tienda/productos/7558816')->json();

        expect($c['min_units'])->toBe(2)->and(array_column($c['cities'], 'name'))->toBe(['Aragua', 'Distrito Capital']);
    });

    it('las encomiendas dicen de qué ciudad salen (si se agota ahí, la página baja las dos)', function () {
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 2]);
        stock172(121, 1);

        expect($this->get('/tienda/productos/7558816')->json('courier'))
            ->toBe(['companies' => ['MRW', 'Zoom'], 'stock' => ['all' => 1, 'sizes' => []], 'city_id' => 2]);
    });

    it('apagado, la página lo sabe y hace como antes (las ciudades del servidor no cambian)', function () {
        stock172(121, 1);
        StorefrontCatalog::saveSettings(['offers_by_city' => false]);
        $c = $this->get('/tienda/productos/7558816')->json();

        expect($c['offers_by_city'])->toBeFalse()
            ->and($c['min_units'])->toBe(1)
            ->and(array_column($c['cities'], 'name'))->toBe(['Aragua', 'Carabobo', 'Distrito Capital']);
    });

    it('un producto en testeo sin stock: el servidor manda las dos cosas y la página no pone nada en gris (no_stock_ok manda)', function () {
        foreach ([120, 121, 130] as $w) {
            stock172($w, 0);
        }
        DB::table('product_profiles')->insert(['product_id' => 7, 'phase' => 'testing']);
        $c = $this->get('/tienda/productos/7558816')->json();

        expect($c['no_stock_ok'])->toBeTrue()->and($c['offers_by_city'])->toBeTrue()
            ->and(array_column($c['cities'], 'name'))->toBe(['Aragua', 'Carabobo', 'Distrito Capital']);
    });

    it('al confirmar, el servidor revisa igual: «LLEVA 2» en Carabobo con 1 no entra (dice la ciudad); «LLEVA 1» sí', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        stock172(121, 1);

        enviar164($this, ['city' => 2])->assertStatus(422)->assertJson(['fields' => ['where'], 'stock' => true, 'city' => 'Carabobo']);
        enviar164($this, ['city' => 2, 'offer' => 33])->assertOk();
        expect(Order::count())->toBe(1)->and(StorefrontOrder::first()->units)->toBe(1);
    });

    it('en «Ajustes»: viene prendido, se apaga, queda en la auditoría y la página lo lee; sin la clave (un panel viejo) no cambia', function () {
        tablas168();
        auditoria242();
        Sanctum::actingAs(User::find(1));
        $r = $this->getJson('/api/store-form')->assertOk();
        expect($r->json('settings.offers_by_city'))->toBeTrue();

        $saved = $this->putJson('/api/store-form/settings', ['offers_by_city' => false] + $r->json('settings'))->assertOk()->json('settings');
        expect($saved['offers_by_city'])->toBeFalse()
            ->and(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['storefront_offers_by_city'])
            ->and(json_decode((string) DB::table('inventory_audit_logs')->value('after'), true))->toBe(['offers_by_city' => false])
            ->and($this->get('/tienda/productos/7558816')->json('offers_by_city'))->toBeFalse();

        $this->putJson('/api/store-form/settings', ['offers_by_city' => 'quizás'] + $saved)->assertStatus(422);
        $again = $this->putJson('/api/store-form/settings', array_diff_key($saved, ['offers_by_city' => 1]))->assertOk()->json('settings');
        expect($again['offers_by_city'])->toBeFalse()->and(DB::table('inventory_audit_logs')->count())->toBe(1);
    });
});

// ───────────────────────────── La venta extra (2B) ─────────────────────────────
// Dueño, 15/12/2026 («apruebo todo», con las recomendadas): para cada producto, un segundo producto con su descuento (uno, sin
// tallas, lo elige el dueño), en una casilla antes del resumen, solo si la misma agencia tiene los dos y nunca por debajo de lo
// que costó. La vendedora no cobra el $1 de upsell por ella ni le cuenta en sus números de upsell. Nace apagada.

/** Una compra registrada de un producto: su costo (PurchaseCost). */
function costo2b(int $product, float $cost, string $at = '2026-12-01 10:00:00'): void
{
    DB::table('inventory_lots')->insert(['product_id' => $product, 'received_at' => $at, 'unit_cost_usd' => $cost, 'cost_source' => 'purchase']);
}

/** La venta extra de Solo Brillo: 1 Toalla Microfibra con 20 % (prendida), o lo que cambie la prueba. */
function extra2b(array $x = []): void
{
    DB::table('storefront_extras')->updateOrInsert(['product_id' => 7], $x + ['extra_product_id' => 8, 'units' => 1, 'discount_pct' => 20, 'title' => null,
        'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    StorefrontCatalog::refresh();
}

/** Lo que leen Equipo (TeamReader) y «Mi grupo» (GroupMetrics) de cada pedido, y las comisiones. */
function kpis2b(): void
{
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id')->nullable(), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('previous_seller_id')->nullable(),
        $t->boolean('was_reassigned')->default(false), $t->timestamps()]);
    Schema::create('order_status_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id')->nullable(), $t->timestamps()]);
    Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('kind')->default('normal'), $t->timestamp('computed_at')->nullable(),
        $t->decimal('revenue_main', 10, 2)->default(0), $t->decimal('revenue_upsell', 10, 2)->default(0), $t->decimal('revenue_refunded', 10, 2)->default(0),
        $t->unsignedBigInteger('city_id')->nullable(), $t->unsignedBigInteger('product_id')->nullable()]);
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date')->nullable(), $t->timestamps()]);
    Schema::create('leader_commissions', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->decimal('amount_usd', 10, 2)->default(0), $t->timestamps()]);
    Schema::table('order_cancellations', fn ($t) => $t->string('status')->nullable());
    Schema::table('orders', fn ($t) => $t->unsignedBigInteger('parent_order_id')->nullable());
}

describe('La venta extra (2B)', function () {
    beforeEach(function () {
        // la Toalla Microfibra ($10, su compra costó $5): solo la tiene la agencia de Distrito Capital
        DB::table('products')->insert(['id' => 8, 'title' => 'TOALLA MICROFIBRA', 'showable_name' => 'Toalla Microfibra', 'product_id' => 7558900, 'price' => 10,
            'image' => 'https://cdn.shopify.com/toalla.jpg']);
        costo2b(8, 5.0);
        DB::table('inventories')->insert(['warehouse_id' => 120, 'product_id' => 8, 'quantity' => 10]);
        extra2b();
    });

    it('la configuración la trae prendida, en Bs con la tasa de la página; stock_x solo donde un mismo almacén tiene las dos', function () {
        $c = $this->get('/tienda/productos/7558816?tasa=254.37')->assertOk()->json();

        expect($c['extra'])->toBe(['id' => 8, 'name' => 'Toalla Microfibra', 'image' => 'https://cdn.shopify.com/toalla.jpg', 'units' => 1,
            'title' => 'AGREGA 1 TOALLA MICROFIBRA CON 20 % DE DESCUENTO', 'price_usd' => 8, 'price_bs' => 2035, 'saving_bs' => 509]) // el JSON escribe 8.0 como 8
            // Carabobo y Aragua tienen el principal, pero no la toalla
            ->and(array_column($c['cities'], 'stock_x', 'name'))->toBe(['Aragua' => ['all' => 0, 'sizes' => []], 'Carabobo' => ['all' => 0, 'sizes' => []],
                'Distrito Capital' => ['all' => 3, 'sizes' => []]])
            ->and(array_column($c['cities'], 'stock', 'name')['Carabobo'])->toBe(['all' => 3, 'sizes' => []]);

        // apagada («Activa» sin marcar): la configuración es la de antes
        extra2b(['is_active' => false]);
        $off = $this->get('/tienda/productos/7558816')->json();
        expect($off['extra'])->toBeNull()->and($off['cities'][0])->not->toHaveKey('stock_x');
    });

    it('con dos agencias en Distrito Capital, una con el principal y otra con la venta extra, no sale; con las dos en la misma, sí', function () {
        DB::table('users')->insert(['id' => 22, 'names' => 'Otra', 'role_id' => 3]);
        DB::table('city_agency')->insert(['city_id' => 1, 'agency_id' => 22]);
        DB::table('warehouses')->insert(['id' => 122, 'user_id' => 22]);
        DB::table('inventories')->where('warehouse_id', 120)->where('product_id', 8)->update(['quantity' => 0]);
        DB::table('inventories')->insert(['warehouse_id' => 122, 'product_id' => 8, 'quantity' => 10]);
        $dc = fn () => collect($this->get('/tienda/productos/7558816')->json('cities'))->firstWhere('name', 'Distrito Capital');

        expect($dc())->toMatchArray(['stock' => ['all' => 3, 'sizes' => []], 'stock_x' => ['all' => 0, 'sizes' => []]]);

        DB::table('inventories')->insert(['warehouse_id' => 122, 'product_id' => 7, 'quantity' => 2]); // la otra ya tiene 2 del principal
        Illuminate\Support\Facades\Cache::flush();
        expect($dc()['stock_x'])->toBe(['all' => 2, 'sizes' => []]);
    });

    it('con tallas en el principal, stock_x cuenta cada talla en el almacén que tiene la venta extra', function () {
        DB::table('product_variants')->insert([['id' => 70, 'product_id' => 7, 'title' => 'M', 'is_active' => true], ['id' => 71, 'product_id' => 7, 'title' => 'L', 'is_active' => true]]);
        DB::table('inventory_variants')->insert([['warehouse_id' => 120, 'product_id' => 7, 'variant_id' => 70, 'quantity' => 1],
            ['warehouse_id' => 121, 'product_id' => 7, 'variant_id' => 71, 'quantity' => 5]]);
        $c = $this->get('/tienda/productos/7558816')->json();

        expect(collect($c['cities'])->firstWhere('name', 'Distrito Capital')['stock_x'])->toBe(['all' => 3, 'sizes' => ['70' => 1, '71' => 0]])
            ->and(collect($c['cities'])->firstWhere('name', 'Carabobo')['stock_x'])->toBe(['all' => 0, 'sizes' => ['70' => 0, '71' => 0]]);
    });

    it('donde la venta extra no se vende («Se vende en») no sale; la encomienda mira la ciudad de donde sale', function () {
        DB::table('product_city_availability')->insert(['product_id' => 8, 'city_id' => 1, 'is_available' => false]);
        StorefrontCatalog::refresh();
        $c = $this->get('/tienda/productos/7558816')->json();
        expect(collect($c['cities'])->firstWhere('name', 'Distrito Capital')['stock_x'])->toBe(['all' => 0, 'sizes' => []])
            ->and($c['extra'])->not->toBeNull();

        DB::table('product_city_availability')->delete();
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 1]);
        expect($this->get('/tienda/productos/7558816')->json('courier'))
            ->toBe(['companies' => ['MRW', 'Zoom'], 'stock' => ['all' => 3, 'sizes' => []], 'city_id' => 1, 'stock_x' => ['all' => 3, 'sizes' => []]]);
    });

    it('no sale si tiene tallas, si no tiene precio o costo, si es el mismo producto o si una compra nueva la deja por debajo del costo', function () {
        $extra = function () {
            StorefrontCatalog::refresh();

            return $this->get('/tienda/productos/7558816')->json('extra');
        };
        expect($extra())->not->toBeNull();

        costo2b(8, 9.0, '2026-12-10 10:00:00'); // una compra más cara: con el descuento queda en $8, por debajo de $9
        expect($extra())->toBeNull();
        DB::table('inventory_lots')->delete(); // sin compra registrada no tiene costo
        expect($extra())->toBeNull();
        costo2b(8, 5.0);
        DB::table('product_variants')->insert(['product_id' => 8, 'title' => 'Azul', 'is_active' => true]);
        expect($extra())->toBeNull();
        DB::table('product_variants')->delete();
        DB::table('products')->where('id', 8)->update(['price' => 0]);
        expect($extra())->toBeNull();
        DB::table('products')->where('id', 8)->update(['price' => 10]);
        extra2b(['extra_product_id' => 7]);
        expect($extra())->toBeNull();
        extra2b(['extra_product_id' => 8]);
        expect($extra())->not->toBeNull();
    });

    it('el pedido con la venta extra: dos líneas (la segunda, upsell sin vendedora), el total, sus columnas, la nota y todas las unidades a Meta', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        $r = enviar164($this, ['extra' => true, 'extra_id' => 8])->assertOk();
        $order = Order::first();
        $lines = DB::table('order_products')->orderBy('id')->get();
        $front = StorefrontOrder::first();

        expect($lines)->toHaveCount(2)
            ->and([(int) $lines[0]->product_id, (bool) $lines[0]->is_upsell])->toBe([7, false])
            ->and([(int) $lines[1]->product_id, (bool) $lines[1]->is_upsell, $lines[1]->upsell_user_id, (float) $lines[1]->price, (int) $lines[1]->quantity,
                $lines[1]->showable_name, (int) $lines[1]->product_number])->toBe([8, true, null, 8.0, 1, 'Toalla Microfibra', 7558900])
            // 2 × $33 − 25 % = $49,50, el express de $2 y la toalla con 20 %: $8
            ->and((float) $order->current_total_price)->toBe(59.5)
            ->and([$front->total_usd, $front->total_bs, $front->extra_product_id, $front->extra_units, $front->extra_usd])->toBe([59.5, 12591 + 509 + 2035, 8, 1, 8.0])
            ->and($r->json('event'))->toBe(['id' => 'nuv-web-1', 'value' => 59.5, 'currency' => 'USD', 'num_items' => 3])
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_extra')->pluck('description')->all())
            ->toBe(['El cliente sumó en el formulario: Toalla Microfibra ×1 (venta extra, sin comisión).'])
            // el mensaje de WhatsApp ya lista los dos productos (los códigos de Releasit)
            ->and(StorefrontRules::whatsappMessage('{products_summary_with_quantity}', ['products_summary_with_quantity' => $order->products->map(fn ($l) => $l->showable_name . ' x' . $l->quantity)->implode(', ')]))
            ->toBe('Solo Brillo x2, Toalla Microfibra x1');
        $capi = MetaCapi::payload($front->fresh(), ['first_name' => 'María', 'last_name' => null, 'phone' => '+584141234567', 'city' => 'Distrito Capital'], 'x', time(), null);
        expect($capi['data'][0]['custom_data'])->toMatchArray(['value' => 59.5, 'num_items' => 3]);
    });

    it('la ventana del pedido sabe qué línea sumó el cliente: no la principal ni un upsell que agregó la vendedora', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this, ['extra' => true])->assertOk();
        enviar164($this, ['phone' => '0424-765.43.21'])->assertOk();
        DB::table('order_products')->insert(['order_id' => 1, 'product_id' => 8, 'price' => 10, 'quantity' => 1, 'is_upsell' => true, 'upsell_user_id' => 2]);
        $by = fn (int $order) => App\Models\OrderProduct::where('order_id', $order)->orderBy('id')->get()
            ->map(fn ($l) => App\Services\Storefront\StorefrontOrders::addedByClient($l, App\Services\Storefront\StorefrontOrders::extraOf($order)))->all();

        expect($by(1))->toBe([false, true, false])
            ->and($by(2))->toBe([false])
            ->and(App\Services\Storefront\StorefrontOrders::extraOf(2))->toBeNull();
    });

    it('sin marcar la casilla (o con un cargador viejo que no la manda), el pedido es el de siempre', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this)->assertOk();
        $front = StorefrontOrder::first();

        expect(DB::table('order_products')->count())->toBe(1)
            ->and([$front->total_usd, $front->extra_product_id, $front->extra_units, $front->extra_usd])->toBe([51.5, null, null, null])
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_extra')->count())->toBe(0);
    });

    it('si la venta extra se agota mientras llena: sin pagar no entra (422 con su nombre); pagado entra con el aviso para la vendedora', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        DB::table('inventories')->where('warehouse_id', 120)->where('product_id', 8)->update(['quantity' => 0]);

        expect(enviar164($this, ['extra' => true])->assertStatus(422)->json())
            ->toBe(['ok' => false, 'fields' => ['extra'], 'extra_stock' => true, 'extra' => 'Toalla Microfibra', 'city' => 'Distrito Capital'])
            ->and(Order::count())->toBe(0);

        enviar164($this, ['extra' => true, 'payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        expect(DB::table('order_products')->count())->toBe(2)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_sold_out')->pluck('description')->all())
            ->toBe(['Se agotó Toalla Microfibra en Distrito Capital mientras el cliente pagaba: ofrécele esperar o devuélvele esa parte.'])
            ->and((float) DB::table('order_payments')->value('amount'))->toBe(59.5);
    });

    it('si el principal también se agotó y ya pagó, entra con un solo aviso (el de siempre)', function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        stock172(120, 0);

        enviar164($this, ['extra' => true, 'payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        expect(DB::table('order_activity_logs')->where('action', 'storefront_sold_out')->pluck('description')->all())
            ->toBe(['Se agotó en Distrito Capital mientras el cliente pagaba: ofrécele esperar o devuélvele el pago.'])
            ->and(DB::table('order_products')->count())->toBe(2);
    });

    it('apagada o cambiada por otro producto con la página abierta: sin pagar, el mismo 422; pagado, entra sin ella y con el aviso', function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');

        extra2b(['is_active' => false]);
        enviar164($this, ['extra' => true])->assertStatus(422)->assertJson(['fields' => ['extra'], 'extra_stock' => true, 'extra' => 'Toalla Microfibra']);
        extra2b(['is_active' => true]);
        // el cliente vio otra (el dueño la cambió mientras llenaba)
        DB::table('products')->insert(['id' => 9, 'title' => 'ESPONJA', 'showable_name' => 'Esponja', 'price' => 4]);
        // la respuesta es pública: el nombre solo de la que hoy es su venta extra (la página usa el de la que vio)
        expect(enviar164($this, ['extra' => true, 'extra_id' => 9])->assertStatus(422)->json())->toMatchArray(['extra_stock' => true, 'extra' => '']);
        expect(Order::count())->toBe(0);

        enviar164($this, ['extra' => true, 'extra_id' => 9, 'payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        expect(DB::table('order_products')->count())->toBe(1)->and(StorefrontOrder::first()->extra_product_id)->toBeNull()
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_extra_changed')->pluck('description')->all())
            ->toBe(['El cliente marcó también la venta extra (Esponja), pero cambió mientras pagaba y no se agregó: revisa su comprobante y devuélvele esa parte si la pagó.']);
    });

    it('si el dueño le cambia las unidades o el % con la página abierta: sin pagar, el mismo 422; pagado, entra sin ella y con el aviso', function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        // lo que vio el cliente: 1 toalla por $8 (Bs 2.035)
        $seen = $this->get('/tienda/productos/7558816?tasa=254.37')->json('extra');
        $vio = ['extra' => true, 'extra_id' => 8, 'extra_units' => $seen['units'], 'extra_usd' => $seen['price_usd']];

        extra2b(['units' => 3]); // el dueño la pasa a 3 unidades
        expect(enviar164($this, $vio)->assertStatus(422)->json())->toMatchArray(['extra_stock' => true, 'extra' => 'Toalla Microfibra'])
            ->and(Order::count())->toBe(0);
        extra2b(['units' => 1, 'discount_pct' => 10]); // o le cambia el %: $9
        enviar164($this, $vio)->assertStatus(422)->assertJson(['extra_stock' => true]);
        expect(Order::count())->toBe(0);

        // ya pagó lo que vio: entra sin la venta extra (no se sabe a qué precio la pagó) y la vendedora lo lee
        enviar164($this, $vio + ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        expect(DB::table('order_products')->count())->toBe(1)
            ->and(StorefrontOrder::first()->extra_product_id)->toBeNull()
            ->and((float) DB::table('order_payments')->value('amount'))->toBe(51.5)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_extra_changed')->pluck('description')->all())
            ->toBe(['El cliente marcó también la venta extra (Toalla Microfibra), pero cambió mientras pagaba y no se agregó: revisa su comprobante y devuélvele esa parte si la pagó.']);

        // si lo que vio es lo de hoy, entra con ella
        enviar164($this, ['phone' => '0424-765.43.21', 'extra' => true, 'extra_id' => 8, 'extra_units' => 1, 'extra_usd' => 9])->assertOk();
        expect(DB::table('order_products')->where('order_id', 2)->count())->toBe(2)
            ->and((float) StorefrontOrder::where('order_id', 2)->value('extra_usd'))->toBe(9.0);
    });

    it('pagado, con la venta extra apagada o por debajo del costo pero con stock: entra con ella y el aviso no dice que se agotó', function () {
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        $pagado = ['extra' => true, 'extra_id' => 8, 'payment' => 'pago_movil', 'receipt' => RECIBO168];
        $off = 'El cliente pagó también Toalla Microfibra ×1, pero esa venta extra se dejó de ofrecer mientras pagaba (se apagó o quedó por debajo del costo). Entra igual porque ya la pagó.';

        extra2b(['is_active' => false]); // la apagaste con la página abierta (hay 10 toallas en la agencia)
        enviar164($this, $pagado)->assertOk();
        costo2b(8, 9.0, '2026-12-10 10:00:00'); // prendida, pero una compra nueva la dejó por debajo del costo
        extra2b(['is_active' => true]);
        enviar164($this, $pagado + ['phone' => '0424-765.43.21'])->assertOk();

        expect(DB::table('order_products')->where('product_id', 8)->pluck('order_id')->map(fn ($v) => (int) $v)->all())->toBe([1, 2])
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_sold_out')->count())->toBe(0)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_extra_off')->pluck('description')->all())->toBe([$off, $off]);

        // sin stock de la toalla, el aviso es el de que se agotó (aunque además esté apagada)
        DB::table('inventories')->where('warehouse_id', 120)->where('product_id', 8)->update(['quantity' => 0]);
        extra2b(['is_active' => false]);
        enviar164($this, $pagado + ['phone' => '0412-111.22.33'])->assertOk();
        expect(DB::table('order_activity_logs')->where('order_id', 3)->whereIn('action', ['storefront_sold_out', 'storefront_extra_off'])->pluck('description')->all())
            ->toBe(['Se agotó Toalla Microfibra en Distrito Capital mientras el cliente pagaba: ofrécele esperar o devuélvele esa parte.']);
    });

    it('apagarla siempre se puede: aunque al producto de la venta extra le pongan tallas o le quiten el precio; prenderla pide todo', function () {
        auditoria242();
        Sanctum::actingAs(User::find(1));
        $put = fn (array $x) => $this->putJson('/api/store-form/products/7/extra', $x + ['extra_product_id' => 8, 'units' => 1, 'discount_pct' => 20, 'title' => '', 'is_active' => false]);
        DB::table('product_variants')->insert(['product_id' => 8, 'title' => 'Azul', 'is_active' => true]);

        expect($put([])->assertOk()->json('product.extra.is_active'))->toBeFalse()
            ->and((bool) DB::table('storefront_extras')->value('is_active'))->toBeFalse()
            ->and(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['storefront_extra']);
        // al quitarle las tallas no vuelve a salir sola
        DB::table('product_variants')->delete();
        StorefrontCatalog::refresh();
        expect($this->get('/tienda/productos/7558816')->json('extra'))->toBeNull();

        // sin precio: apagada se guarda igual (también si cambia el %); prenderla no
        DB::table('products')->where('id', 8)->update(['price' => 0]);
        expect($put(['discount_pct' => 30])->assertOk()->json('product.extra.discount_pct'))->toEqual(30)
            ->and($put(['is_active' => true])->assertStatus(422)->json('message'))->toBe('Ese producto no tiene precio en el sistema: ponle el precio primero.')
            ->and((bool) DB::table('storefront_extras')->value('is_active'))->toBeFalse();
    });

    it('al entregar no nace ninguna comisión de upsell por la venta extra; por un upsell que agregó la vendedora, sí', function () {
        kpis2b();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this, ['extra' => true])->assertOk();
        $order = Order::first();
        $order->forceFill(['agent_id' => 2, 'status_id' => 2])->saveQuietly();

        app(App\Services\CommissionService::class)->generateForDeliveredOrder($order->fresh());
        expect(DB::table('earnings')->pluck('role_type')->all())->toBe(['vendedor']);

        DB::table('order_products')->insert(['order_id' => $order->id, 'product_id' => 8, 'price' => 10, 'quantity' => 2, 'is_upsell' => true, 'upsell_user_id' => 2]);
        app(App\Services\CommissionService::class)->generateForDeliveredOrder($order->fresh());
        expect(DB::table('earnings')->where('role_type', 'upsell')->get()->map(fn ($e) => [(int) $e->user_id, (float) $e->amount_usd])->all())->toBe([[2, 2.0]]);
    });

    it('Equipo («con upsell») y «Mi grupo» («Upsells por vendedora») no le cuentan la venta extra a la vendedora; el upsell que ella agregó, sí', function () {
        kpis2b();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this, ['extra' => true])->assertOk();                // WEB-1: con la venta extra del formulario
        enviar164($this, ['phone' => '0424-765.43.21'])->assertOk();     // WEB-2: sin nada
        enviar164($this, ['phone' => '0412-111.22.33'])->assertOk();     // WEB-3: la vendedora le agrega un upsell
        DB::table('order_products')->insert(['order_id' => 3, 'product_id' => 8, 'price' => 10, 'quantity' => 1, 'is_upsell' => true, 'upsell_user_id' => 2]);
        // un upsell de antes sin quién lo agregó (como los pedidos de prueba de la copia local) sigue contando como hoy: solo
        // se descuenta la línea exacta que sumó el cliente en el formulario
        enviar164($this, ['phone' => '0416-555.44.33'])->assertOk();     // WEB-4: un upsell viejo, sin quién
        DB::table('order_products')->insert(['order_id' => 4, 'product_id' => 8, 'price' => 10, 'quantity' => 1, 'is_upsell' => true, 'upsell_user_id' => null]);
        enviar164($this, ['phone' => '0426-555.44.33', 'extra' => true])->assertOk(); // WEB-5: la venta extra y otro upsell viejo, sin quién
        DB::table('order_products')->insert(['order_id' => 5, 'product_id' => 7, 'price' => 10, 'quantity' => 1, 'is_upsell' => true, 'upsell_user_id' => null]);
        DB::table('orders')->update(['agent_id' => 2, 'status_id' => 2]);
        foreach ([1, 2, 3, 4, 5] as $id) {
            DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'from_status_id' => 1, 'to_status_id' => 2, 'seller_id' => 2,
                'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute()]);
            DB::table('order_financials')->insert(['order_id' => $id, 'computed_at' => now()]);
        }

        $period = App\Services\Metrics\Period::fromPreset('today', null, null, Carbon\CarbonImmutable::now());
        $team = app(App\Services\Metrics\Readers\TeamReader::class)->sellerJourneys($period, new App\Services\Metrics\Filters(), ['Entregado'], [])
            ->mapWithKeys(fn ($j) => [$j['order_id'] => $j['has_upsell']])->all();
        expect($team)->toBe([1 => false, 2 => false, 3 => true, 4 => true, 5 => true]);

        $group = app(App\Services\SalesGroups\GroupMetrics::class)->period([2], today()->toDateString(), today()->toDateString());
        expect($group['rows'][2])->toMatchArray(['delivered' => 5, 'delivered_with_upsell' => 3]);
    });

    it('al entregar, también sale la guía en PDF de la venta extra (si tiene), como con cualquier upsell', function () {
        Schema::table('products', function ($t) {
            $t->string('delivery_pdf_path')->nullable();
            $t->timestamp('delivery_pdf_since')->nullable();
        });
        Schema::table('orders', fn ($t) => $t->timestamp('delivered_at')->nullable());
        Schema::create('delivery_pdf_sends', fn ($t) => [$t->id(), $t->unsignedBigInteger('client_id'), $t->unsignedBigInteger('product_id'),
            $t->unsignedBigInteger('order_id')->nullable(), $t->string('status', 10), $t->unsignedTinyInteger('attempts')->default(0), $t->string('error', 500)->nullable(),
            $t->timestamp('last_attempt_at')->nullable(), $t->timestamp('sent_at')->nullable(), $t->timestamps()]);
        DB::table('products')->where('id', 8)->update(['delivery_pdf_path' => 'products/pdfs/toalla.pdf', 'delivery_pdf_since' => now()->subDays(2)]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this, ['extra' => true])->assertOk();
        Order::first()->forceFill(['status_id' => 2, 'delivered_at' => now()->subMinutes(15)])->saveQuietly();

        expect(app(App\Services\WhatsApp\DeliveryPdfSender::class)->due()->map(fn ($r) => (int) $r->product_id)->all())->toBe([8]);
    });

    it('el reenvío en 30 minutos dice si sumó o quitó la venta extra (el pedido no cambia solo)', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this)->assertOk();
        $again = enviar164($this, ['extra' => true])->assertOk();

        expect($again->json('duplicate'))->toBeTrue()->and($again->json('changed'))->toBeTrue()
            ->and(DB::table('order_products')->count())->toBe(1)
            ->and(json_decode((string) DB::table('order_activity_logs')->where('action', 'storefront_changed')->value('properties'), true)['changes'])
            ->toBe(['sumó la venta extra: Toalla Microfibra']);
    });

    it('el embudo cuenta la casilla (field:extra)', function () {
        $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['p' => '7558816', 'kinds' => ['field:extra']]));

        expect(DB::table('storefront_events')->pluck('count', 'kind')->all())->toBe(['field:extra' => 1]);
    });

    it('en tu panel: se guarda con su producto, unidades, % y «Activa»; lo que no se puede elegir dice por qué; apagarla siempre se puede', function () {
        auditoria242();
        Sanctum::actingAs(User::find(1));
        DB::table('storefront_extras')->delete();
        DB::table('products')->insert([['id' => 9, 'title' => 'CAMISA', 'showable_name' => 'Camisa', 'product_id' => 7558901, 'price' => 12],
            ['id' => 10, 'title' => 'ESPONJA', 'showable_name' => 'Esponja', 'product_id' => 7558902, 'price' => 4]]);
        DB::table('product_variants')->insert(['product_id' => 9, 'title' => 'M', 'is_active' => true]);
        costo2b(9, 3.0);
        $put = fn (array $x) => $this->putJson('/api/store-form/products/7/extra', $x + ['extra_product_id' => 8, 'units' => 1, 'discount_pct' => 20, 'title' => '', 'is_active' => true]);

        expect($put(['extra_product_id' => 7])->assertStatus(422)->json('message'))->toBe('La venta extra tiene que ser otro producto.')
            ->and($put(['extra_product_id' => 9])->assertStatus(422)->json('message'))->toBe('Ese producto tiene tallas: por ahora la venta extra va sin tallas.')
            ->and($put(['extra_product_id' => 10])->assertStatus(422)->json('message'))->toBe('Ese producto todavía no tiene costo: registra una compra.')
            ->and($put(['discount_pct' => 60])->assertStatus(422)->json('message'))->toBe('Con ese descuento pierdes $1,00 por unidad: bájalo.')
            ->and($put(['units' => 4])->assertStatus(422)->json('errors'))->toHaveKey('units')
            ->and(DB::table('storefront_extras')->count())->toBe(0);

        $p = $put([])->assertOk()->json('product');
        expect($p['extra'])->toBe(['product_id' => 8, 'name' => 'Toalla Microfibra', 'image' => 'https://cdn.shopify.com/toalla.jpg', 'price' => 10, 'units' => 1,
            'discount_pct' => 20, 'title' => null, 'is_active' => true, 'unit_usd' => 8, 'cost_usd' => 5, 'margin_usd' => 3, 'problem' => null])
            ->and($p['extra_today'])->toBe(['cities' => [['name' => 'Aragua', 'ok' => false], ['name' => 'Carabobo', 'ok' => false], ['name' => 'Distrito Capital', 'ok' => true]],
                'courier' => null])
            ->and($p['extra_stats'])->toBe(['with' => 0, 'total' => 0])
            ->and(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['storefront_extra'])
            ->and($this->get('/tienda/productos/7558816')->json('extra.id'))->toBe(8);

        // la compra sube: «Hoy pierdes» y no sale; apagarla siempre se puede (aunque pierda)
        costo2b(8, 9.0, '2026-12-10 10:00:00');
        $lost = $this->getJson('/api/store-form')->json('selected.0.extra');
        expect([$lost['margin_usd'], $lost['problem']])->toBe([-1, 'Con ese descuento pierdes $1,00 por unidad: bájalo.'])
            ->and($put(['is_active' => false])->assertOk()->json('product.extra.is_active'))->toBeFalse()
            ->and(DB::table('inventory_audit_logs')->count())->toBe(2);
    });

    it('en tu panel: «En 30 días: N de M pedidos la sumaron», «+ venta extra» en cada pedido y la lista de productos dice tallas y costo', function () {
        Sanctum::actingAs(User::find(1));
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this, ['extra' => true])->assertOk();
        enviar164($this, ['phone' => '0424-765.43.21'])->assertOk();
        enviar164($this, ['phone' => '0412-111.22.33'])->assertOk();
        DB::table('storefront_orders')->where('id', 3)->update(['created_at' => now()->subDays(31)]); // fuera de los 30 días
        $r = $this->getJson('/api/store-form')->assertOk();

        expect($r->json('selected.0.extra_stats'))->toBe(['with' => 1, 'total' => 2])
            ->and(array_column($r->json('orders'), 'extra', 'name'))->toBe(['WEB-3' => false, 'WEB-2' => false, 'WEB-1' => true])
            ->and(collect($r->json('products'))->firstWhere('id', 8))->toMatchArray(['sizes' => false, 'cost' => 5])
            ->and(collect($r->json('products'))->firstWhere('id', 7))->toMatchArray(['sizes' => false, 'cost' => null]);
    });
});

// ───────────────────────────── Lo agotado se ve y se cuenta ─────────────────────────────
// Dueño, 14/12/2026 (inventario-18 y negocio-7: «contar intentos de talla/ciudad agotada»): con «Mostrar lo agotado y contar a
// quien lo quiso» (prendido de entrada), la página recibe lo que está agotado de verdad (ni la oferta más chica alcanza) y cuenta
// a quien lo toca; el pedido que no entra al confirmar porque se agotó también se cuenta. Por producto, talla, ciudad y día, sin
// datos personales. El plan de compras lo muestra (SoldOutDemand).

/** Lo que manda la página al tocar algo agotado (con el embudo de siempre), desde una conexión. */
function agotadoEventos($test, array $soldout, string $ip = '10.0.0.1', string $p = '7558816')
{
    return $test->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => $ip],
        json_encode(['p' => $p, 'kinds' => ['view'], 'soldout' => $soldout]));
}

/** Lo contado: "talla|ciudad" => veces (de hoy). */
function agotadoContado(int $product = 7): array
{
    return DB::table('storefront_sold_out')->where('product_id', $product)->where('date', today()->toDateString())->orderBy('variant_id')->orderBy('city_id')
        ->get()->mapWithKeys(fn ($r) => ["{$r->variant_id}|{$r->city_id}" => (int) $r->count])->all();
}

describe('Lo agotado se ve y se cuenta', function () {
    beforeEach(function () {
        (require database_path('migrations/2026_12_16_120000_create_storefront_sold_out_table.php'))->up();
        stock172(120, 2); // Distrito Capital: 2
        stock172(121, 0); // Carabobo: nada
        stock172(130, 40); // Aragua: de sobra
    });

    it('la página recibe las ciudades agotadas (ni la oferta más chica alcanza) y el interruptor; apagado, nada agotado', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        $c = $this->get('/tienda/productos/7558816')->assertOk()->json();

        expect(array_column($c['cities'], 'name'))->toBe(['Aragua', 'Distrito Capital'])
            ->and($c['cities_out'])->toBe([['id' => 2, 'name' => 'Carabobo']])
            ->and($c['show_sold_out'])->toBeTrue()
            ->and($c['min_units'])->toBe(1)
            ->and($c['courier_out'])->toBeNull();

        StorefrontCatalog::saveSettings(['show_sold_out' => false]);
        $c = $this->get('/tienda/productos/7558816')->json();
        expect($c['cities_out'])->toBe([])->and($c['show_sold_out'])->toBeFalse()
            ->and(array_column($c['cities'], 'name'))->toBe(['Aragua', 'Distrito Capital']);
    });

    it('recién publicado, con los textos que guardó el código de antes (30 segundos), la página no recibe lo agotado: se ve como antes', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        // Revisión (16/12/2026): sin los textos nuevos, la página diría «Carabobo · undefined» y un aviso vacío
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 2]);
        $this->get('/tienda/productos/7558816')->assertOk(); // lo del producto queda guardado 30 segundos
        $key = 'storefront:base:7:' . (Illuminate\Support\Facades\Cache::get('storefront:version') ?? 0);
        $base = Illuminate\Support\Facades\Cache::get($key);
        expect($base)->toBeArray();
        foreach (['size_sold_out_msg', 'where_sold_out', 'where_sold_out_msg', 'where_sold_out_courier', 'courier_sold_out', 'courier_sold_out_msg'] as $k) {
            unset($base['texts'][$k]);
        }
        Illuminate\Support\Facades\Cache::put($key, $base, 30);

        $c = $this->get('/tienda/productos/7558816')->assertOk()->json();
        expect([$c['show_sold_out'], $c['cities_out'], $c['courier_out']])->toBe([false, [], null])
            ->and(array_column($c['cities'], 'name'))->toBe(['Aragua', 'Distrito Capital']);

        // pasados los 30 segundos (lo guarda el código de ahora), sí
        Illuminate\Support\Facades\Cache::forget($key);
        $c = $this->get('/tienda/productos/7558816')->json();
        expect([$c['show_sold_out'], $c['cities_out'], $c['courier_out']])->toBe([true, [['id' => 2, 'name' => 'Carabobo']], ['city_id' => 2]]);
    });

    it('quien toca una ciudad agotada se cuenta (una fila por producto, talla, ciudad y día); lo que no está agotado o no es de aquí, no', function () {
        agotadoEventos($this, [['v' => 0, 'c' => 2]])->assertOk();
        agotadoEventos($this, [['v' => 0, 'c' => 2]], '10.0.0.2')->assertOk();
        expect(agotadoContado())->toBe(['0|2' => 2])
            // el embudo sigue igual: tocar lo agotado no es «empezaron»
            ->and(DB::table('storefront_events')->pluck('count', 'kind')->all())->toBe(['view' => 2]);

        // Distrito Capital tiene 2, Lara no tiene delivery, la 99 no existe, la talla 5 no es de este producto y sin nada no es nada
        agotadoEventos($this, [['v' => 0, 'c' => 1], ['v' => 0, 'c' => 4], ['v' => 0, 'c' => 99], ['v' => 5, 'c' => 2], ['v' => 0, 'c' => 0], ['v' => 'x', 'c' => null]], '10.0.0.3');
        expect(agotadoContado())->toBe(['0|2' => 2]);

        // repetido en el mismo envío: una vez
        agotadoEventos($this, [['v' => 0, 'c' => 2], ['v' => 0, 'c' => 2]], '10.0.0.4');
        expect(agotadoContado())->toBe(['0|2' => 3]);

        // solo las primeras 6 cosas distintas de un envío (la 7.ª, aunque esté agotada, no se lee)
        agotadoEventos($this, [['v' => 0, 'c' => 1], ['v' => 0, 'c' => 4], ['v' => 0, 'c' => 99], ['v' => 5, 'c' => 2], ['v' => 0, 'c' => 3], ['v' => 6, 'c' => 1],
            ['v' => 0, 'c' => 2]], '10.0.0.5');
        expect(agotadoContado())->toBe(['0|2' => 3]);

        // sin el embudo también cuenta (la página puede mandar solo lo agotado)
        $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '10.0.0.6'],
            json_encode(['p' => '7558816', 'soldout' => [['v' => 0, 'c' => 2]]]))->assertOk();
        expect(agotadoContado())->toBe(['0|2' => 4]);
    });

    it('con tallas: la talla agotada en todas partes (sin ciudad) y la que no está en esa ciudad; la que hay, no', function () {
        DB::table('product_variants')->insert([['id' => 70, 'product_id' => 7, 'title' => 'XL', 'is_active' => true], ['id' => 71, 'product_id' => 7, 'title' => 'L', 'is_active' => true]]);
        DB::table('inventory_variants')->insert(['warehouse_id' => 120, 'product_id' => 7, 'variant_id' => 70, 'quantity' => 2]); // XL: 2 en Distrito Capital; L: nada
        agotadoEventos($this, [['v' => 71, 'c' => 0], ['v' => 70, 'c' => 2], ['v' => 70, 'c' => 0], ['v' => 70, 'c' => 1], ['v' => 71, 'c' => 3]]);

        expect(agotadoContado())->toBe(['70|2' => 1, '71|0' => 1, '71|3' => 1]);
    });

    it('si las encomiendas no tienen en su ciudad de origen, la página lo sabe (y se cuenta en esa ciudad)', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 2]);
        $c = $this->get('/tienda/productos/7558816')->json();

        expect($c['courier'])->toBeNull()->and($c['courier_out'])->toBe(['city_id' => 2]);
        agotadoEventos($this, [['v' => 0, 'c' => 2]]);
        expect(agotadoContado())->toBe(['0|2' => 1]);

        // con stock en el origen, las encomiendas salen como siempre y no hay nada agotado
        stock172(121, 5);
        Illuminate\Support\Facades\Cache::flush();
        $c = $this->get('/tienda/productos/7558816')->json();
        expect($c['courier_out'])->toBeNull()->and($c['courier']['city_id'])->toBe(2)->and($c['cities_out'])->toBe([]);
    });

    it('el pedido que no entra porque se agotó al confirmar se cuenta (también apagado); el que ya pagó entra y no se cuenta', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        tablas168();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        stock172(120, 1);

        enviar164($this)->assertStatus(422)->assertJson(['stock' => true, 'city' => 'Distrito Capital']); // la oferta de 2
        expect(agotadoContado())->toBe(['0|1' => 1]);
        enviar164($this, ['phone' => '04241234567', 'payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        expect(agotadoContado())->toBe(['0|1' => 1]);

        // apagado: la página no muestra lo agotado y no cuenta los toques, pero el rechazo al confirmar sí
        StorefrontCatalog::saveSettings(['show_sold_out' => false]);
        enviar164($this, ['phone' => '04121234567'])->assertStatus(422);
        agotadoEventos($this, [['v' => 0, 'c' => 2]]);
        expect(agotadoContado())->toBe(['0|1' => 2]);
    });

    it('un pedido sin tallas que no trae «variant» y se agotó: 422 con stock (no un error) y se cuenta', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        stock172(120, 0);
        $body = pedido164();
        unset($body['variant']);
        $this->call('POST', '/tienda/pedidos', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode($body))
            ->assertStatus(422)->assertJson(['stock' => true]);

        expect(agotadoContado())->toBe(['0|1' => 1]);
    });

    it('un producto sin el formulario no cuenta nada', function () {
        StorefrontCatalog::saveSettings(['product_ids' => []]);
        agotadoEventos($this, [['v' => 0, 'c' => 2]]);

        expect(agotadoContado())->toBe([]);
    });

    it('un producto en testeo sin stock (se pide igual) no muestra nada agotado ni cuenta nada', function () {
        DB::table('product_profiles')->insert(['product_id' => 7, 'phase' => 'testing']);
        $c = $this->get('/tienda/productos/7558816')->json();

        expect($c['show_sold_out'])->toBeFalse()->and($c['cities_out'])->toBe([])->and($c['no_stock_ok'])->toBeTrue();
        agotadoEventos($this, [['v' => 0, 'c' => 2]]);
        expect(agotadoContado())->toBe([]);
    });

    it('desde una misma conexión, hasta 5 veces al día por talla y ciudad (muchos teléfonos comparten la IP); otra conexión suma', function () {
        foreach (range(1, 7) as $i) {
            agotadoEventos($this, [['v' => 0, 'c' => 2]], '10.9.9.9');
        }
        expect(agotadoContado())->toBe(['0|2' => 5]);

        agotadoEventos($this, [['v' => 0, 'c' => 2]], '10.9.9.10');
        expect(agotadoContado())->toBe(['0|2' => 6])
            // la IP no se guarda en ninguna parte de la base
            ->and(collect(DB::table('storefront_sold_out')->get())->flatMap(fn ($r) => (array) $r)->filter(fn ($v) => str_contains((string) $v, '10.9'))->all())->toBe([]);
    });

    it('en «Ajustes»: viene prendido, se apaga, queda en la auditoría y la página lo lee', function () {
        tablas168();
        Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action', 40), $t->string('entity_type', 40),
            $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(),
            $t->timestamp('created_at')->nullable()]);
        Sanctum::actingAs(User::find(1));
        $r = $this->getJson('/api/store-form')->assertOk();
        expect($r->json('settings.show_sold_out'))->toBeTrue()
            ->and($r->json('texts'))->toHaveKeys(['size_sold_out_msg', 'where_sold_out', 'where_sold_out_msg', 'where_sold_out_courier', 'courier_sold_out', 'courier_sold_out_msg']);

        $saved = $this->putJson('/api/store-form/settings', ['show_sold_out' => false] + $r->json('settings'))->assertOk()->json('settings');
        expect($saved['show_sold_out'])->toBeFalse()
            ->and(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['storefront_show_sold_out'])
            ->and($this->get('/tienda/productos/7558816')->json('show_sold_out'))->toBeFalse();
        $this->putJson('/api/store-form/settings', ['show_sold_out' => 'quizás'] + $saved)->assertStatus(422);
    });
});

// Píxel B (plan del pago anticipado, Paso P; D2): con mala señal, el primer envío pudo entrar y el reintento choca con su candado.
// El servidor contesta 409 «ya lo estamos guardando» (la tienda lo puede leer) y la página espera y vuelve a enviar: nunca lo
// lleva a Releasit, que haría un segundo pedido y un segundo Purchase.
describe('Píxel B: el mismo pedido mientras se está guardando', function () {
    beforeEach(fn () => \App\Services\Storefront\StorefrontOrders::$lockWait = 0);
    afterEach(fn () => \App\Services\Storefront\StorefrontOrders::$lockWait = 8);

    it('con el candado tomado contesta 409 «ya lo estamos guardando», con el permiso de la tienda, y no crea otro pedido', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();

        enviar164($this)->assertOk();
        // otro envío de ese mismo teléfono y producto se está guardando
        $lock = \Illuminate\Support\Facades\Cache::lock('tienda-pedido:4141234567:7', 20);
        expect($lock->get())->toBeTrue();

        $r = enviar164($this)->assertStatus(409);
        expect($r->json())->toBe(['ok' => false, 'saving' => true, 'message' => \App\Services\Storefront\StorefrontOrders::SAVING])
            ->and($r->headers->get('Access-Control-Allow-Origin'))->toBe('https://solobrillo.com')
            ->and(Order::count())->toBe(1)->and(StorefrontOrder::count())->toBe(1)
            ->and(DB::table('order_activity_logs')->where('action', 'storefront_repeat')->count())->toBe(0);

        // al soltar el candado, el mismo envío es «repetido» (la página no dispara nada con un repetido)
        $lock->release();
        $again = enviar164($this)->assertOk();
        expect($again->json('duplicate'))->toBeTrue()->and($again->json('changed'))->toBeFalse()->and($again->json('order'))->toBe('WEB-1')
            ->and(Order::count())->toBe(1);
    });

    it('el primer envío todavía guardándose: 409 y nada guardado; cuando entra, el reintento es el mismo pedido', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        $lock = \Illuminate\Support\Facades\Cache::lock('tienda-pedido:4141234567:7', 20);
        $lock->get();

        enviar164($this)->assertStatus(409);
        expect(Order::count())->toBe(0);

        $lock->release();
        expect(enviar164($this)->assertOk()->json('duplicate'))->toBeFalse()
            ->and(enviar164($this)->assertOk()->json('duplicate'))->toBeTrue()
            ->and(Order::count())->toBe(1);
    });

    it('otro teléfono no espera ese candado', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        \Illuminate\Support\Facades\Cache::lock('tienda-pedido:4141234567:7', 20)->get();

        expect(enviar164($this, ['phone' => '0424-765.43.21'])->assertOk()->json('order'))->toBe('WEB-1');
    });

    it('el mismo teléfono con otro producto guardándose no espera ese candado', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        // el candado del mismo teléfono en otro producto (el 8)
        \Illuminate\Support\Facades\Cache::lock('tienda-pedido:4141234567:8', 20)->get();

        expect(enviar164($this)->assertOk()->json('order'))->toBe('WEB-1');
    });

    it('el 409 no trae eventos ni cuenta nada: ni el embudo ni el borrador (los contadores del formulario en 2 pasos y el G4)', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        enviar164($this)->assertOk();
        $events = DB::table('storefront_events')->orderBy('id')->get()->toArray();
        $drafts = DB::table('storefront_drafts')->orderBy('id')->get()->toArray();
        \Illuminate\Support\Facades\Cache::lock('tienda-pedido:4141234567:7', 20)->get();

        $r = enviar164($this)->assertStatus(409);
        expect($r->json())->not->toHaveKey('events')->and($r->json())->not->toHaveKey('event')
            ->and(DB::table('storefront_events')->orderBy('id')->get()->toArray())->toEqual($events)
            ->and(DB::table('storefront_drafts')->orderBy('id')->get()->toArray())->toEqual($drafts);
    });

    it('un candado que se agota más adentro (no el del pedido) no contesta 409: el pedido no se pierde como «ya guardándose»', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once()->andThrow(new \Illuminate\Contracts\Cache\LockTimeoutException());

        enviar164($this)->assertStatus(500);
        // el pedido quedó guardado y el candado del pedido se soltó: el reenvío es «repetido»
        expect(Order::count())->toBe(1)->and(enviar164($this)->assertOk()->json('duplicate'))->toBeTrue();
    });

    it('6 envíos seguidos del mismo pedido en un minuto (los reintentos de la página) no gastan el tope de la conexión', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        foreach (range(1, 6) as $i) {
            enviar164($this)->assertOk();
        }
        // y el tope sigue para pedidos nuevos: con el primero, 5 en el minuto; el 6.º nuevo se frena
        foreach (range(1, 4) as $i) {
            enviar164($this, ['phone' => sprintf('0424%07d', $i)])->assertOk();
        }
        enviar164($this, ['phone' => '04240000005'])->assertStatus(429)->assertJson(['busy' => true]);
        expect(Order::count())->toBe(5);
    });

    it('el reenvío del mismo pedido tiene su propio tope (un robot con un mismo teléfono se frena igual)', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        foreach (range(1, 31) as $i) {
            enviar164($this)->assertOk();
        }
        enviar164($this)->assertStatus(429)->assertJson(['busy' => true]);
    });

    it('un «repetido» trae los mismos eventos (AddPaymentInfo y Purchase, con el mismo id): la página los dispara una sola vez', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        $first = enviar164($this)->assertOk()->json();
        $again = enviar164($this)->assertOk()->json();

        expect($first['events'])->toHaveCount(2)
            ->and(array_column($first['events'], 'name'))->toBe(['AddPaymentInfo', 'Purchase'])
            ->and($again['duplicate'])->toBeTrue()->and($again['changed'])->toBeFalse()
            ->and($again['events'])->toBe($first['events'])->and($again['event'])->toBe($first['event']);
    });

    it('la transacción del pedido se cierra antes de avisar a n8n (si el candado venciera, el reenvío ya lo encuentra)', function () {
        $this->sources->shouldReceive('record');
        $base = DB::transactionLevel();
        $seen = null;
        $this->intake->shouldReceive('finish')->once()->andReturnUsing(function () use (&$seen) {
            $seen = DB::transactionLevel();
        });

        enviar164($this)->assertOk();
        expect($seen)->toBe($base)->and(\App\Services\Storefront\StorefrontOrders::LOCK_SECONDS)->toBeGreaterThanOrEqual(60);
    });

    it('si encolar los eventos a Meta falla, el pedido contesta bien igual y el reenvío los encola (una sola vez)', function () {
        StorefrontCatalog::saveSettings(['pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba']);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        $broken = Mockery::mock(\Illuminate\Contracts\Bus\QueueingDispatcher::class);
        $broken->shouldReceive('dispatch')->andThrow(new RuntimeException('la cola no responde'));
        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $broken);

        expect(enviar164($this)->assertOk()->json('duplicate'))->toBeFalse();

        Illuminate\Support\Facades\Bus::fake();
        expect(enviar164($this)->assertOk()->json('duplicate'))->toBeTrue();
        Illuminate\Support\Facades\Bus::assertDispatchedTimes(App\Jobs\SendStorefrontEvent::class, 2);
        Illuminate\Support\Facades\Bus::assertDispatched(App\Jobs\SendStorefrontEvent::class, fn ($j) => $j->event === MetaCapi::PLACED);
        Illuminate\Support\Facades\Bus::assertDispatched(App\Jobs\SendStorefrontEvent::class, fn ($j) => $j->event === MetaCapi::PURCHASE);

        enviar164($this)->assertOk();
        Illuminate\Support\Facades\Bus::assertDispatchedTimes(App\Jobs\SendStorefrontEvent::class, 2);
    });

    it('un pedido normal encola sus eventos una vez y el reenvío no los repite', function () {
        StorefrontCatalog::saveSettings(['pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba']);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish')->once();
        Illuminate\Support\Facades\Bus::fake();

        enviar164($this)->assertOk();
        enviar164($this)->assertOk();
        Illuminate\Support\Facades\Bus::assertDispatchedTimes(App\Jobs\SendStorefrontEvent::class, 2);
    });
});

/** M1a: lo contado en storefront_events (tipo => cantidad), sin los del embudo de antes. */
function contadoM1a(): array
{
    return DB::table('storefront_events')->where('product_id', 7)->orderBy('kind')->pluck('count', 'kind')->map(fn ($n) => (int) $n)->all();
}

function eventosM1a($test, array $body)
{
    return $test->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['p' => '7558816'] + $body));
}

describe('M1a: los contadores de la medición (G1 a G5 y ?nvf_equipo=1)', function () {
    it('G1: cada envío que no entra suma su motivo, por producto y por día', function () {
        $old = now()->subSeconds(86401)->timestamp;
        enviar164($this, ['hp' => 'http://spam'])->assertStatus(422);
        enviar164($this, ['sig' => 'falsa'])->assertStatus(422);
        enviar164($this, ['ts' => $old, 'sig' => StorefrontRules::sign($old, (string) config('app.key'))])->assertStatus(422);
        enviar164($this, ['phone' => '0212-5551234'])->assertStatus(422);
        enviar164($this, ['name' => 'A', 'address' => ''])->assertStatus(422);
        enviar164($this, ['offer' => 999])->assertStatus(422);
        StorefrontCatalog::saveSettings(['enabled' => false]);
        enviar164($this)->assertStatus(404);

        // falla:robot: el campo escondido y la firma falsa desde la misma conexión, una vez
        expect(contadoM1a())->toBe(['falla:apagado' => 1, 'falla:dato:address' => 1, 'falla:dato:name' => 1, 'falla:dato:phone' => 1,
            'falla:firma_vieja' => 1, 'falla:oferta' => 1, 'falla:robot' => 1])
            ->and(Order::count())->toBe(0);
    });

    it('G1 (revisión): un reintento automático de la página (intento > 0) y una firma que sigue vieja después de renovarla no suman otra vez', function () {
        enviar164($this, ['phone' => '0212-5551234', 'intento' => 0])->assertStatus(422);
        Illuminate\Support\Facades\Cache::flush(); // sin lo de «una vez por página»: lo que frena es el intento
        enviar164($this, ['phone' => '0212-5551234', 'intento' => 1])->assertStatus(422);
        StorefrontCatalog::saveSettings(['enabled' => false]);
        enviar164($this, ['intento' => 0])->assertStatus(404);
        Illuminate\Support\Facades\Cache::flush();
        enviar164($this, ['intento' => 1])->assertStatus(404);
        StorefrontCatalog::saveSettings(['enabled' => true]);
        $old = now()->subSeconds(86401)->timestamp;
        enviar164($this, ['ts' => $old, 'sig' => StorefrontRules::sign($old, (string) config('app.key')), 'renovada' => 1])->assertStatus(422)->assertJson(['expired' => true]);

        expect(contadoM1a())->toBe(['falla:apagado' => 1, 'falla:dato:phone' => 1]);
    });

    it('G1 (revisión): contra los inflados, cada motivo una vez por página (firma y conexión); falla:robot y falla:apagado una vez por conexión en el día', function () {
        foreach (range(1, 3) as $i) {
            enviar164($this, ['phone' => '0212-5551234'])->assertStatus(422);
            enviar164($this, ['hp' => 'http://spam', 'sig' => 'falsa-' . $i])->assertStatus(422);
        }
        // otra página (otra firma) desde la misma conexión: su dato mal sí cuenta; el robot no
        $ts = now()->subSeconds(20)->timestamp;
        enviar164($this, ['phone' => '0212-5551234', 'ts' => $ts, 'sig' => StorefrontRules::sign($ts, (string) config('app.key'))])->assertStatus(422);
        enviar164($this, ['hp' => 'http://spam', 'ts' => $ts])->assertStatus(422);
        expect(contadoM1a())->toBe(['falla:dato:phone' => 2, 'falla:robot' => 1]);

        // otra conexión
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9']);
        enviar164($this, ['hp' => 'http://spam'])->assertStatus(422);
        enviar164($this, ['phone' => '0212-5551234'])->assertStatus(422);
        expect(contadoM1a())->toBe(['falla:dato:phone' => 3, 'falla:robot' => 2]);
        // otro día, otra vez
        $this->travel(1)->days();
        $ts = now()->subSeconds(20)->timestamp;
        enviar164($this, ['hp' => 'http://spam', 'ts' => $ts, 'sig' => StorefrontRules::sign($ts, (string) config('app.key'))])->assertStatus(422);
        expect(DB::table('storefront_events')->where('kind', 'falla:robot')->sum('count'))->toBe(3);
    });

    it('G1 (revisión): si contar falla, el pedido contesta exactamente igual', function () {
        $bad = enviar164($this, ['phone' => '0212-5551234']);
        StorefrontCatalog::saveSettings(['enabled' => false]);
        $off = enviar164($this);
        StorefrontCatalog::saveSettings(['enabled' => true]);
        Illuminate\Support\Facades\Cache::flush();
        Illuminate\Support\Facades\Schema::rename('storefront_events', 'storefront_events_rota');

        $bad2 = enviar164($this, ['phone' => '0212-5551234']);
        StorefrontCatalog::saveSettings(['enabled' => false]);
        $off2 = enviar164($this);

        expect($bad2->getStatusCode())->toBe(422)->and($bad2->json())->toBe($bad->json())
            ->and($off2->getStatusCode())->toBe(404)->and($off2->json())->toBe($off->json());
        Illuminate\Support\Facades\Schema::rename('storefront_events_rota', 'storefront_events');
    });

    it('G1: los topes del teléfono (3 en 24 horas) y del día, cada uno con su nombre', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        foreach (range(1, 3) as $i) {
            enviar164($this)->assertOk();
            $this->travel(31)->minutes();
        }
        enviar164($this)->assertStatus(429)->assertJson(['limit' => true]);
        // el tope del día (10 como mínimo): 7 pedidos más de otros teléfonos, sin chocar con el tope de la conexión
        StorefrontCatalog::saveSettings(['daily_max' => 10, 'ip_hour_max' => 50]);
        foreach (range(1, 7) as $i) {
            enviar164($this, ['phone' => sprintf('0424%07d', $i)])->assertOk();
            $this->travel(2)->minutes();
        }
        enviar164($this, ['phone' => '04249999999'])->assertStatus(429)->assertJson(['limit' => true]);

        expect(contadoM1a())->toBe(['falla:tope_dia' => 1, 'falla:tope_telefono' => 1]);
    });

    it('G1: se agotó al confirmar, la talla que falta y la venta extra agotada', function () {
        comoAntes270(); // lo de antes: con «Nunca decir «Agotado»» apagado
        tablas168();
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        stock172(120, 1);
        enviar164($this)->assertStatus(422)->assertJson(['stock' => true]); // la oferta de 2

        DB::table('products')->insert(['id' => 8, 'title' => 'TOALLA MICROFIBRA', 'showable_name' => 'Toalla Microfibra', 'product_id' => 7558900, 'price' => 10]);
        costo2b(8, 5.0);
        DB::table('inventories')->insert(['warehouse_id' => 120, 'product_id' => 8, 'quantity' => 0]);
        extra2b();
        enviar164($this, ['offer' => 33, 'extra' => true])->assertStatus(422)->assertJson(['extra_stock' => true]);

        DB::table('product_variants')->insert(['id' => 70, 'product_id' => 7, 'title' => 'XL', 'shopify_variant_id' => 999, 'is_active' => true]);
        enviar164($this, ['offer' => 33])->assertStatus(422)->assertJson(['fields' => ['size']]);

        expect(contadoM1a())->toMatchArray(['falla:agotado' => 1, 'falla:dato:size' => 1, 'falla:extra_agotada' => 1]);
    });

    it('G1: un pedido que entra y su «repetido» no cuentan ninguna falla', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this)->assertOk();
        enviar164($this)->assertOk()->assertJson(['duplicate' => true]);

        expect(contadoM1a())->toBe([]);
    });

    it('G2 a G5: /tienda/eventos acepta los tipos nuevos; los falla:* solo los cuenta el servidor, y lo inventado se tira', function () {
        $kinds = (new ReflectionClassConstant(App\Http\Controllers\StorefrontController::class, 'MEASURE'))->getValue();
        foreach (array_chunk([...$kinds, 'error:phone', 'error:office_text', 'error:receipt'], 12) as $chunk) {
            eventosM1a($this, ['kinds' => $chunk])->assertOk();
        }
        eventosM1a($this, ['kinds' => ['falla:robot', 'falla:tope_dia', 'pago:inventado', 'error:inventado', 'error:phone']])->assertOk();

        $got = contadoM1a();
        expect(array_keys($got))->toEqualCanonicalizing([...$kinds, 'error:phone', 'error:office_text', 'error:receipt'])
            ->and($got['error:phone'])->toBe(2)
            ->and(collect($got)->except('error:phone')->unique()->values()->all())->toBe([1]);
    });

    it('cada tipo que manda la página lo acepta el servidor, y cada tipo de la lista lo manda la página (uno que falta se pierde sin aviso)', function () {
        $measure = (new ReflectionClassConstant(App\Http\Controllers\StorefrontController::class, 'MEASURE'))->getValue();
        $fields = (new ReflectionClassConstant(App\Http\Controllers\StorefrontController::class, 'FIELDS'))->getValue();
        $js = file_get_contents(resource_path('storefront/cargador.js'));
        preg_match_all('/once\(([^;]*?)\);/', $js, $calls);
        $literals = [];
        foreach ($calls[1] as $call) {
            preg_match_all("/'([a-z_]+:[a-z_:]*)'/", $call, $m);
            array_push($literals, ...$m[1]);
        }
        // los que arma la página: 'lugar:' + place(...) (domicilio o encomienda), 'releasit:' + el motivo, 'error:' + el campo
        foreach ($literals as $kind) {
            if (str_ends_with($kind, ':')) {
                expect(collect($measure)->contains(fn ($k) => str_starts_with($k, $kind)) || $kind === 'error:')->toBeTrue("{$kind} no arma ningún tipo de la lista");
            } else {
                expect($measure)->toContain($kind);
            }
        }
        foreach ($measure as $kind) {
            $prefix = preg_replace('/(domicilio|encomienda|carga|dibujo|envio|(?<=^carga_falla:|^carga:)[a-z0-9_]+)$/', '', $kind);
            $built = $prefix !== $kind && in_array($prefix, $literals, true);
            expect(in_array($kind, $literals, true) || $built)->toBeTrue("la página no manda {$kind}");
        }
        // Revisión: los pedazos que arma la página también se revisan (un error de escritura en el mapa de Releasit o en place()
        // pasaría la revisión de arriba solo por el comienzo)
        expect(preg_match("/once\('releasit:' \+ \(\{([^}]*)\}\[reason\] \|\| '([a-z]+)'\)\)/", $js, $map))->toBe(1);
        preg_match_all("/(\w+): '([a-z_]+)'/", $map[1], $pairs, PREG_SET_ORDER);
        $reasons = collect($pairs)->mapWithKeys(fn ($x) => [$x[1] => $x[2]]);
        preg_match_all("/fallback\('([a-z]+)'\)/", $js, $called);
        expect($reasons->keys()->all())->toEqualCanonicalizing(array_unique($called[1]))
            ->and(array_map(fn ($v) => "releasit:{$v}", [...$reasons->values()->all(), $map[2]]))->each->toBeIn($measure);
        expect(preg_match("/function place\(k\) \{ return k === 'courier' \? '([a-z]+)' : '([a-z]+)'; \}/", $js, $pl))->toBe(1);
        foreach ([$pl[1], $pl[2]] as $where) {
            expect(["lugar:{$where}", "pago:vio_datos:{$where}", "envio:ahora:{$where}"])->each->toBeIn($measure);
        }
        // por qué no cargó (loadReason) y cuánto tardó: cada pedazo está en la lista, y ninguno de más
        $piece = fn (string $prefix) => collect($measure)->filter(fn ($k) => str_starts_with($k, $prefix))->map(fn ($k) => substr($k, strlen($prefix)))->values()->all();
        expect(preg_match('/function loadReason\(e, left\) \{(.*?)\n  \}/s', $js, $reason))->toBe(1);
        preg_match_all("/(?:return|\?|:) '([a-z]+)'/", $reason[1], $why);
        expect(array_values(array_unique($why[1])))->toEqualCanonicalizing($piece('carga_falla:'))
            ->and(preg_match("/once\('carga:' \+ \(([^)]*)\)\)/", $js, $took))->toBe(1);
        preg_match_all("/'([a-z0-9_]+)'/", $took[1], $spans);
        expect([...$spans[1], 'agotado', 'sin_lugar'])->toEqualCanonicalizing($piece('carga:'));
        // los campos que la página marca con error (bad) están todos en la lista
        preg_match_all("/errors\.push\(\['([a-z_]+)'/", $js, $bad);
        expect(array_diff(array_unique($bad[1]), [...$fields, 'office_text']))->toBe([])
            ->and($literals)->not->toContain('falla:robot');
    });

    it('?nvf_equipo=1: la visita del equipo no cuenta nada (ni fallas, ni embudo, ni lo agotado, ni el tope de la conexión); el pedido y su paso a WhatsApp siguen igual', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        enviar164($this, ['hp' => 'http://spam', 'equipo' => 1])->assertStatus(422);
        enviar164($this, ['phone' => '0212-5551234', 'equipo' => 1])->assertStatus(422);
        $id = enviar164($this, ['equipo' => 1])->assertOk()->json('id');
        eventosM1a($this, ['kinds' => ['view', 'envio:intento', 'pago:ahora', 'whatsapp'], 'order' => $id, 'equipo' => 1])->assertOk();
        eventosM1a($this, ['kinds' => ['view'], 'soldout' => [['v' => 0, 'c' => 1]], 'equipo' => 1])->assertOk();
        foreach (range(1, 5) as $i) {
            enviar164($this, ['phone' => sprintf('0424%07d', $i), 'equipo' => 1]);
        }
        enviar164($this, ['phone' => '04240000099', 'equipo' => 1])->assertStatus(429)->assertJson(['busy' => true]);

        expect(contadoM1a())->toBe([])
            ->and(StorefrontOrder::find($id)->whatsapp_opened_at)->not->toBeNull();

        // sin la marca, cuenta como siempre
        eventosM1a($this, ['kinds' => ['view', 'envio:intento']])->assertOk();
        expect(contadoM1a())->toBe(['envio:intento' => 1, 'view' => 1]);
    });
});

// El formulario en 2 pasos, paso 2A (dueño, 21/12/2026, «Sí, las 9»): el servidor acepta y guarda el teléfono desde donde el
// cliente hizo el pago móvil (payer_phone), y revisa antes de mostrarle la cuenta si su pedido entraría (tienda/revisar).

/** Lo que manda la revisión antes de pagar (los datos del paso 1 que importan, con la misma firma del formulario). */
function revisar2a($test, array $x = [])
{
    $body = array_intersect_key(pedido164($x), array_flip(['p', 'offer', 'variant', 'phone', 'city', 'hp', 'ts', 'sig'])) + ['payment' => 'pago_movil'];

    return $test->call('POST', '/tienda/revisar', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode(array_merge($body, $x)));
}

describe('2A: el teléfono desde donde pagó', function () {
    beforeEach(function () {
        tablas168();
        (require database_path('migrations/2026_12_21_100000_add_payer_phone_to_order_payments.php'))->up();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake(); // con la cola 'sync' de las pruebas, AnalyzePaymentReceipt llamaría a OpenAI
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
    });

    it('se guarda en su pago móvil, limpio (+58 y 10 dígitos); la respuesta pública no lo trae', function () {
        $r = enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '0424 765.43.21'])->assertOk();

        expect(DB::table('order_payments')->value('payer_phone'))->toBe('+584247654321')
            ->and($r->getContent())->not->toContain('4247654321')
            // nunca al borrador ni a las notas del pedido
            ->and(DB::table('order_activity_logs')->pluck('description')->implode(' '))->not->toContain('4247654321');
    });

    it('si viene mal escrito, el error dice payer_phone (y no entra); si no viene, entra igual (cargador viejo en caché)', function () {
        expect(enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '0212-555'])->assertStatus(422)->json('fields'))->toBe(['payer_phone'])
            ->and(Order::count())->toBe(0);

        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168])->assertOk();
        enviar164($this, ['phone' => '04121112233', 'payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => ''])->assertOk();
        expect(DB::table('order_payments')->count())->toBe(2)
            ->and(DB::table('order_payments')->whereNotNull('payer_phone')->count())->toBe(0);
    });

    it('al recibir no se usa: no se valida ni se guarda', function () {
        enviar164($this, ['payer_phone' => 'cualquier cosa'])->assertOk();

        expect(Order::count())->toBe(1)->and(DB::table('order_payments')->count())->toBe(0);
    });

    it('sin la columna (el código llegó antes que su migración) el pedido pagado entra igual', function () {
        Schema::table('order_payments', fn ($t) => $t->dropColumn('payer_phone'));

        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '04247654321'])->assertOk();
        expect(DB::table('order_payments')->count())->toBe(1);
    });

    it('(unión con el Píxel B) el envío del paso 2 con la foto y el teléfono del pago: con el candado tomado, 409; al soltarlo, el mismo pedido sin cambios', function () {
        \App\Services\Storefront\StorefrontOrders::$lockWait = 0;
        try {
            $pedido = ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '04247654321'];
            $lock = \Illuminate\Support\Facades\Cache::lock('tienda-pedido:4141234567:7', 20);
            $lock->get();
            // el primer envío todavía guardándose: 409 «ya lo estamos guardando» (la página espera y vuelve a enviar, nunca Releasit)
            expect(enviar164($this, $pedido)->assertStatus(409)->json('saving'))->toBeTrue()
                ->and(Order::count())->toBe(0)->and(DB::table('order_payments')->count())->toBe(0);
            // la revisión antes de pagar (tienda/revisar) no usa ese candado: no crea nada
            revisar2a($this)->assertOk();
            $lock->release();

            $first = enviar164($this, $pedido)->assertOk();
            $again = enviar164($this, $pedido)->assertOk();
            expect($first->json('duplicate'))->toBeFalse()
                ->and($again->json('duplicate'))->toBeTrue()->and($again->json('changed'))->toBeFalse()
                // el «repetido» trae los mismos eventos (la página los dispara una sola vez por navegador)
                ->and($again->json('events'))->toBe($first->json('events'))
                ->and(Order::count())->toBe(1)->and(DB::table('order_payments')->count())->toBe(1)
                ->and(DB::table('order_payments')->value('payer_phone'))->toBe('+584247654321');
        } finally {
            \App\Services\Storefront\StorefrontOrders::$lockWait = 8;
        }
    });

    it('en un reenvío, otro teléfono va en la nota del cambio y no pisa el del pago; el mismo no anota nada', function () {
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '04247654321'])->assertOk();
        $this->travel(5)->minutes();

        // el mismo teléfono escrito de otra forma: es el mismo pedido, sin cambios
        expect(enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '+58 424 7654321'])->assertOk()->json('changed'))->toBeFalse();

        $r = enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '04161234567'])->assertOk();
        $rol = function (string $role) {
            $u = new App\Models\User();
            $u->setRelation('role', new App\Models\Role(['description' => $role]));

            return $u;
        };
        $paraVendedora = App\Services\Storefront\StorefrontOrders::changesOf(Order::first(), $rol('Vendedor'));

        expect($r->json('changed'))->toBeTrue()
            ->and(Order::count())->toBe(1)
            ->and(DB::table('order_payments')->count())->toBe(1)
            ->and(DB::table('order_payments')->value('payer_phone'))->toBe('+584247654321')
            // la línea de la nota no lleva el número; los números, aparte, solo para quien ve el teléfono del pago
            ->and($paraVendedora[0]['changes'])->toBe([App\Services\Storefront\StorefrontOrders::PAYER_CHANGE])
            ->and($paraVendedora[0]['payer_phone'])->toBe('+584161234567')
            ->and($paraVendedora[0]['payer_was'])->toBe('+584247654321')
            // el repartidor, el operador logístico o sin usuario: la línea sola, sin números
            ->and(json_encode(App\Services\Storefront\StorefrontOrders::changesOf(Order::first(), $rol('Repartidor'))))->not->toContain('4161234567')
            ->and(json_encode(App\Services\Storefront\StorefrontOrders::changesOf(Order::first(), $rol('Operador logístico'))))->not->toContain('4161234567')
            ->and(json_encode(App\Services\Storefront\StorefrontOrders::changesOf(Order::first())))->not->toContain('4161234567')
            // la descripción del historial (la lee el asistente) tampoco lo lleva
            ->and(DB::table('order_activity_logs')->pluck('description')->implode(' '))->not->toContain('4161234567')
            ->and(DB::table('order_activity_logs')->pluck('description')->implode(' '))->not->toContain('4247654321');

        // lo mismo otra vez (la respuesta no llegó): no se repite la nota
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '04161234567'])->assertOk();
        expect(DB::table('order_activity_logs')->where('action', 'storefront_changed')->count())->toBe(1);

        // otro teléfono más (la misma nota, otro número): sí se anota
        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '04261112233'])->assertOk();
        expect(DB::table('order_activity_logs')->where('action', 'storefront_changed')->count())->toBe(2);
    });

    it('en un reenvío de un pedido que pagaba al recibir, el teléfono del pago va en la nota (no tenía ninguno)', function () {
        enviar164($this)->assertOk();
        $this->travel(5)->minutes();

        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '04161234567'])->assertOk();

        $admin = new App\Models\User();
        $admin->setRelation('role', new App\Models\Role(['description' => 'Admin']));
        $nota = App\Services\Storefront\StorefrontOrders::changesOf(Order::first(), $admin)[0];

        expect($nota['changes'])->toContain(App\Services\Storefront\StorefrontOrders::PAYER_CHANGE)
            ->and($nota['payer_phone'])->toBe('+584161234567')
            ->and($nota['payer_was'])->toBeNull()
            ->and(DB::table('order_payments')->count())->toBe(0);
    });
});

describe('2A: la revisión antes de pagar (tienda/revisar)', function () {
    beforeEach(function () {
        tablas168();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
    });

    it('si entraría: ok, sin crear nada (ni pedido, ni cliente, ni borrador, ni embudo, ni historial); solo la tienda lee la respuesta', function () {
        $r = revisar2a($this)->assertOk();

        expect($r->json())->toBe(['ok' => true])
            ->and($r->headers->get('Access-Control-Allow-Origin'))->toBe('https://solobrillo.com')
            ->and(Order::count())->toBe(0)
            ->and(StorefrontOrder::count())->toBe(0)
            ->and(DB::table('clients')->count())->toBe(0)
            ->and(DB::table('storefront_drafts')->count())->toBe(0)
            ->and(DB::table('storefront_events')->count())->toBe(0)
            ->and(DB::table('order_activity_logs')->count())->toBe(0);
    });

    it('con el formulario apagado (o en otro producto): no, como el pedido', function () {
        StorefrontCatalog::saveSettings(['enabled' => false]);

        expect(revisar2a($this)->assertStatus(404)->json())->toBe(['ok' => false, 'message' => App\Services\Storefront\StorefrontOrders::LIMIT_DAY]);
        StorefrontCatalog::saveSettings(['enabled' => true]);
        revisar2a($this, ['p' => '999'])->assertStatus(404);
    });

    it('la misma firma del formulario: sin ella, con el campo escondido o enseguida, no; vieja de más de un día, que pida otra', function () {
        revisar2a($this, ['sig' => 'otra'])->assertStatus(422);
        revisar2a($this, ['hp' => 'robot'])->assertStatus(422);
        $ya = now()->timestamp;
        revisar2a($this, ['ts' => $ya, 'sig' => StorefrontRules::sign($ya, (string) config('app.key'))])->assertStatus(422);
        $viejo = now()->subDays(2)->timestamp;
        expect(revisar2a($this, ['ts' => $viejo, 'sig' => StorefrontRules::sign($viejo, (string) config('app.key'))])->assertStatus(422)->json('expired'))->toBeTrue();
    });

    it('teléfono o ciudad que no sirven: los campos, como el pedido', function () {
        expect(revisar2a($this, ['phone' => '0212-555'])->assertStatus(422)->json('fields'))->toBe(['phone'])
            ->and(revisar2a($this, ['city' => 4])->assertStatus(422)->json('fields'))->toBe(['city']);
    });

    it('los topes: con 3 pedidos de ese teléfono en 24 horas, o el tope del día lleno, se lo dice antes de pagar', function () {
        horaDeTrabajo168(); // los 3 pedidos y los del tope, el mismo día
        foreach (range(1, 3) as $i) {
            enviar164($this)->assertOk();
            $this->travel(31)->minutes();
        }
        // con el mismo cuerpo que el tope del día: a un extraño no le cuenta que ese número ya hizo 3 pedidos
        $r = revisar2a($this)->assertStatus(429);
        expect($r->json())->toBe(['ok' => false, 'message' => App\Services\Storefront\StorefrontOrders::LIMIT_DAY, 'limit' => true]);

        // el tope del día (10 como mínimo): 7 pedidos más de otros teléfonos
        StorefrontCatalog::saveSettings(['daily_max' => 10]);
        foreach (range(1, 7) as $i) {
            enviar164($this, ['phone' => "0412000000{$i}"])->assertOk();
            $this->travel(1)->minutes(); // el tope de 5 pedidos por minuto desde una conexión
        }
        expect(revisar2a($this, ['phone' => '04121112233'])->assertStatus(429)->json('message'))->toBe(App\Services\Storefront\StorefrontOrders::LIMIT_DAY);
    });

    it('G1 (unión): un «no» de la revisión cuenta como el del pedido (el tope con su nombre de verdad), una vez por página; el equipo no', function () {
        horaDeTrabajo168();
        foreach (range(1, 3) as $i) {
            enviar164($this)->assertOk();
            $this->travel(31)->minutes();
        }
        $ts = now()->subSeconds(20)->timestamp;
        $sig = StorefrontRules::sign($ts, (string) config('app.key'));
        revisar2a($this, ['ts' => $ts, 'sig' => $sig, 'equipo' => 1])->assertStatus(429);
        expect(contadoM1a())->toBe([]);

        // al cliente, el mismo texto para los dos topes; en el G1, el tope del teléfono
        expect(revisar2a($this, ['ts' => $ts, 'sig' => $sig])->assertStatus(429)->json('message'))->toBe(App\Services\Storefront\StorefrontOrders::LIMIT_DAY);
        // el pedido de la misma página rechazado por lo mismo no suma otra vez
        enviar164($this, ['ts' => $ts, 'sig' => $sig])->assertStatus(429);
        revisar2a($this, ['phone' => '0212-555', 'ts' => $ts, 'sig' => $sig])->assertStatus(422);
        expect(contadoM1a())->toBe(['falla:dato:phone' => 1, 'falla:tope_telefono' => 1]);
    });

    it('no le cuenta a un extraño si ese teléfono pidió hace poco: responde lo mismo que con un teléfono nuevo', function () {
        enviar164($this)->assertOk();
        $this->travel(5)->minutes();
        $antes = DB::table('order_activity_logs')->count();

        expect(revisar2a($this)->assertOk()->json())->toBe(revisar2a($this, ['phone' => '04121112233'])->assertOk()->json())
            ->and(DB::table('order_activity_logs')->count())->toBe($antes)
            ->and(StorefrontOrder::count())->toBe(1);

        // con el producto agotado, los dos reciben lo mismo (antes, el que pidió hace poco pasaba)
        foreach ([120, 121, 130] as $w) {
            stock172($w, 0);
        }
        Illuminate\Support\Facades\Cache::flush();
        expect(revisar2a($this)->assertStatus(422)->json())->toBe(revisar2a($this, ['phone' => '04121112233'])->assertStatus(422)->json());
    });

    it('la forma de pago y la talla, como el pedido: si al confirmar no entraría, se dice antes de pagar', function () {
        StorefrontCatalog::saveSettings(['prepaid_enabled' => false]);
        expect(revisar2a($this)->assertStatus(422)->json('fields'))->toBe(['pay']);
        expect(revisar2a($this, ['payment' => 'cod'])->assertOk()->json('ok'))->toBeTrue();

        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        DB::table('product_variants')->insert(['id' => 70, 'product_id' => 7, 'title' => 'XL', 'is_active' => true]);
        DB::table('inventory_variants')->insert(['warehouse_id' => 120, 'product_id' => 7, 'variant_id' => 70, 'quantity' => 10]); // la talla en stock
        expect(revisar2a($this)->assertStatus(422)->json('fields'))->toBe(['size'])
            ->and(revisar2a($this, ['variant' => 70])->assertOk()->json('ok'))->toBeTrue();
    });

    it('se agotó en su ciudad: se lo dice antes de pagar (aunque al confirmar el pagado entraría igual), sin contarlo como agotado (solo en el G1)', function () {
        foreach ([120, 121, 130] as $w) {
            stock172($w, 0);
        }
        Illuminate\Support\Facades\Cache::flush();

        $r = revisar2a($this)->assertStatus(422);
        // (unión) el «no» de la revisión cuenta en el G1 del M1a (falla:agotado), como el del pedido; lo agotado (plan de compras), no
        expect($r->json())->toMatchArray(['ok' => false, 'fields' => ['where'], 'stock' => true, 'city' => 'Distrito Capital'])
            ->and(contadoM1a())->toBe(['falla:agotado' => 1]);
    });

    it('tiene su propio tope por conexión, que la tienda puede leer', function () {
        foreach (range(1, 10) as $i) {
            revisar2a($this)->assertOk();
        }
        $r = revisar2a($this)->assertStatus(429);

        expect($r->json())->toBe(['ok' => false, 'busy' => true])
            ->and($r->headers->get('Access-Control-Allow-Origin'))->toBe('https://solobrillo.com');
    });
});

// El formulario en 2 pasos, paso 2B (dueño, 21/12/2026, «Sí, las 9»): el cargador dibuja «Tus datos» y «Realiza tu pago» solo
// para quien paga por adelantado. Aquí, lo del servidor (los textos, el embudo, el pedido del paso 2) y lo que se puede mirar del
// cargador sin un navegador: los textos que usa, lo que manda y lo que guarda en el teléfono del cliente.

/** El cuerpo de una función del cargador (desde su nombre hasta la llave que la cierra). */
function funcion2b(string $js, string $name): string
{
    $at = strpos($js, "function {$name}(");
    expect($at)->not->toBeFalse();
    $open = strpos($js, '{', $at);
    for ($i = $open, $depth = 0; $i < strlen($js); $i++) {
        $depth += $js[$i] === '{' ? 1 : ($js[$i] === '}' ? -1 : 0);
        if ($depth === 0) {
            return substr($js, $at, $i - $at + 1);
        }
    }

    return substr($js, $at);
}

describe('2B: el formulario en 2 pasos', function () {
    beforeEach(function () {
        $this->js = file_get_contents(resource_path('storefront/cargador.js'));
    });

    it('la configuración trae los textos del paso 2, y cada producto puede cambiar los suyos', function () {
        $c = $this->get('/tienda/productos/7558816?tasa=100')->json();
        expect($c['texts'])->toHaveKeys(['step_pay', 'continue_button', 'continue_note', 'back_button', 'pay_summary', 'pay_summary_where', 'pay_step_1',
            'pay_step_2', 'pay_step_3', 'payer_phone_label', 'payer_phone_placeholder', 'payer_phone_same', 'error_payer_phone', 'error_receipt_file',
            'pay_amount_changed', 'button_sending', 'pay_amount_moved', 'pay_receipt_kept', 'pay_maybe_sent', 'continue_checking'])
            ->and($c['texts']['continue_button'])->toBe('CONTINUAR AL PAGO')
            // la frase de confianza es la de siempre (regla 62): no se hizo más fuerte
            ->and($c['texts']['receipt_note'])->toBe('Nuestro equipo valida cada pago antes de enviar tu pedido.');

        Sanctum::actingAs(User::find(1));
        $this->putJson('/api/store-form/products/7/design', ['texts' => ['continue_button' => 'SIGUE AL PAGO', 'payer_phone_same' => 'Pagué desde mi WhatsApp'],
            'colors' => [], 'font' => null, 'radius' => 10, 'custom_css' => ''])->assertOk();
        Illuminate\Support\Facades\Cache::flush();
        $c = $this->get('/tienda/productos/7558816?tasa=100')->json();

        expect($c['texts']['continue_button'])->toBe('SIGUE AL PAGO')->and($c['texts']['payer_phone_same'])->toBe('Pagué desde mi WhatsApp')
            ->and($c['texts']['step_pay'])->toBe('Realiza tu pago');
    });

    it('el embudo cuenta el teléfono del pago (field:payer_phone); un tipo desconocido se sigue tirando', function () {
        $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['p' => '7558816', 'kinds' => ['field:payer_phone', 'field:otro']]));

        expect(DB::table('storefront_events')->pluck('count', 'kind')->all())->toBe(['field:payer_phone' => 1]);
    });

    it('el cargador solo usa textos que existen en el servidor, y los del paso 2 son los que pide para dibujarlo', function () {
        preg_match_all('/\bt\.([a-z_0-9]+)/', $this->js, $m);
        // t.async y t.src son del código del píxel de Meta, no textos
        $used = array_diff(array_unique($m[1]), ['async', 'src']);
        expect(array_diff($used, array_keys(StorefrontRules::TEXTS)))->toBe([]);

        preg_match('/var TWO_TEXTS = \[([^\]]+)\]/', $this->js, $two);
        preg_match_all("/'([a-z_0-9]+)'/", $two[1], $keys);
        expect($keys[1])->not->toBeEmpty()->and(array_diff($keys[1], array_keys(StorefrontRules::TEXTS)))->toBe([]);
    });

    it('el cargador revisa antes de mostrar la cuenta (no en un reenvío) y nunca vuelve a pedir la configuración entre los pasos', function () {
        $go = funcion2b($this->js, 'goPay');
        $show = funcion2b($this->js, 'showPay');

        expect($go)->toContain("'/tienda/revisar'")->toContain('recentSend()')
            ->and($go)->not->toContain('/tienda/productos/')->and($show)->not->toContain('/tienda/productos/')
            // la cuenta se pide recién en el paso 2
            ->and(funcion2b($this->js, 'update'))->toContain("show && (!two || state.stage === 2)) loadAccount()")
            // ningún evento de Meta nuevo al pasar al pago
            ->and($go)->not->toContain('pixel(')->and($show)->not->toContain('pixel(');
    });

    it('el cargador guarda en el teléfono lo del paso 1 sin la foto ni el teléfono del pago; el borrador tampoco lo lleva', function () {
        $save = funcion2b($this->js, 'saveStep');

        expect($save)->toContain('KEEP_KEY')->not->toContain('receipt')->not->toContain('payer')
            ->and($this->js)->toContain("KEEP_MS = 2 * 3600 * 1000")
            // se borra al entrar el pedido
            ->and(funcion2b($this->js, 'done'))->toContain('unstore(KEEP_KEY)')->toContain('unstore(SENT_KEY)')
            // el envío sin respuesta: una huella de su WhatsApp, nunca el número
            ->and(funcion2b($this->js, 'sentMark'))->toContain('phoneMark(phone)')->not->toContain('phone: ')
            ->and(funcion2b($this->js, 'draftData'))->not->toContain('payer');
    });

    it('el pedido del paso 2 (la foto y el teléfono del pago) responde los mismos eventos de Meta que hoy', function () {
        tablas168();
        (require database_path('migrations/2026_12_21_100000_add_payer_phone_to_order_payments.php'))->up();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');

        $r = enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '0414 1234567'])->assertOk();

        expect(array_column($r->json('events'), 'name'))->toBe(['AddPaymentInfo', 'Purchase'])
            ->and(DB::table('order_payments')->value('payer_phone'))->toBe('+584141234567')
            ->and($r->getContent())->not->toContain('payer_phone');
    });
});

// 2B, las revisiones (atacante y cliente): volver del banco pasa por la revisión, lo guardado vence solo, el monto que vio antes de
// recargar va al pedido, un 5xx no borra la marca del envío y quien ya vio la cuenta nunca va a Releasit
describe('2B (revisión): volver del banco, lo guardado y el monto que vio', function () {
    beforeEach(function () {
        $this->js = file_get_contents(resource_path('storefront/cargador.js'));
    });

    it('al volver con el paso 2 guardado, pasa por la revisión (goPay) y no cuenta «start» otra vez', function () {
        $restore = funcion2b($this->js, 'restoreStep');

        expect($restore)->toContain('goPay(typeof r.shown')->not->toContain('showPay(')
            ->toContain('started = true;');
    });

    it('la revisión espera los 3 segundos de la firma, revisa otra vez si cambió algo y quien ya vio la cuenta nunca va a Releasit', function () {
        $go = funcion2b($this->js, 'goPay');

        expect($go)->toContain('cfgAt + 3500 - Date.now()')
            ->toContain('JSON.stringify(checkBody()) !== asked')
            ->toContain('state.reached ? blocked(')
            ->toContain('if (state.reached) showContact()')
            // un error del servidor no deja al cliente trabado con «revisa tu conexión»: sigue al pago, como sin respuesta
            ->not->toContain('msg.textContent = r.j.message || t.send_failed');
    });

    it('lo guardado del formulario vence solo (también el de otros productos) y la marca del envío no se borra con un 5xx', function () {
        expect($this->js)->toContain("/^nvf_(p1|envio)_/")
            ->and(funcion2b($this->js, 'send'))->toContain('r.status >= 400 && r.status < 500 && ((!hadSent && !landed) || (ownMark && decided))) unstore(SENT_KEY)')
            // sin «Tu WhatsApp» tampoco se reenvía después de 30 minutos
            ->and(funcion2b($this->js, 'maybeSent'))->not->toContain('cfg.contact')
            // «atrás» después de «gracias» no queda en la entrada del paso 2
            ->and(funcion2b($this->js, 'done'))->toContain('history.state.nvfPay) history.back()')
            // la foto que el teléfono nunca termina de abrir: a los 15 segundos, el error
            ->and(funcion2b($this->js, 'compress'))->toContain('15000');
    });

    it('el botón del paso 2 va sin el monto y el título «paga al recibirlo» no sale en el paso 2', function () {
        expect(funcion2b($this->js, 'setButton'))->toContain("waiting || second || pro ? '' : bs(x.total)")
            ->and($this->js)->toContain("el('div', { class: 'nvf-title', text: t.title })")
            ->and(StorefrontRules::TEXTS['pay_amount_moved'])->not->toContain('nuestro equipo lo revisa');
    });

    it('el pedido anota el monto que vio antes de recargar si es otro; si es el mismo (o no lo manda), nada', function () {
        tablas168();
        (require database_path('migrations/2026_12_21_100000_add_payer_phone_to_order_payments.php'))->up();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');

        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'payer_phone' => '0414 1234567', 'seen_total' => 7000])->assertOk();
        $total = (int) DB::table('storefront_orders')->value('total_bs');
        $log = DB::table('order_activity_logs')->where('action', 'storefront_amount_seen')->value('description');

        expect($total)->not->toBe(7000)
            ->and($log)->toContain('Bs 7.000')->toContain(StorefrontRules::bsText($total))->not->toContain('$');
    });

    it('sin el monto visto, o con el mismo total, no se anota nada', function () {
        tablas168();
        (require database_path('migrations/2026_12_21_100000_add_payer_phone_to_order_payments.php'))->up();
        Illuminate\Support\Facades\Storage::fake('public');
        Illuminate\Support\Facades\Bus::fake();
        StorefrontCatalog::saveSettings(['prepaid_enabled' => true]);
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');

        enviar164($this, ['payment' => 'pago_movil', 'receipt' => RECIBO168, 'seen_total' => null])->assertOk();

        expect(DB::table('order_activity_logs')->where('action', 'storefront_amount_seen')->exists())->toBeFalse();
    });
});

// El formulario en 2 pasos, paso 2C: los contadores del paso 2 (paso2:*), detalle extra junto al G4 del M1a (que sigue prendido
// también en 2 pasos: unión del 21/12/2026), y lo que el cargador manda al borrador mientras paga.
describe('2C: el embudo del paso 2 y el borrador que llegó al pago', function () {
    beforeEach(function () {
        $this->js = file_get_contents(resource_path('storefront/cargador.js'));
    });

    it('el servidor acepta los paso2:* y también los del G4 (cada tipo una vez por envío) y sigue tirando lo que no conoce', function () {
        $kinds = ['paso2:continuar', 'paso2:llego:domicilio', 'paso2:llego:encomienda', 'paso2:sin_cuenta', 'paso2:recargo', 'paso2:cambiar_datos', 'paso2:salio',
            'paso2:volvio', 'paso2:foto', 'paso2:confirmo:domicilio', 'paso2:confirmo:encomienda', 'paso2:confirmo_sin_pago'];
        $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'],
            json_encode(['p' => '7558816', 'kinds' => [...$kinds, 'paso2:foto', 'paso2:otro']]));
        // (unión con el M1a) los del G4, en otro envío (el servidor toma hasta 12 tipos por envío; la página manda de a 6)
        $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'],
            json_encode(['p' => '7558816', 'kinds' => ['pago:vio_datos:domicilio', 'paso2:inventado']]));

        $got = DB::table('storefront_events')->pluck('count', 'kind')->all();
        ksort($got);
        $want = array_fill_keys([...$kinds, 'pago:vio_datos:domicilio'], 1);
        ksort($want);
        // los del G4 (pago:*, envio:*) del M1a también: siguen prendidos en el formulario en 2 pasos (unión del 21/12/2026)
        expect($got)->toBe($want);
    });

    it('cada paso2 que usa el cargador está en la lista del servidor (si no, se tiraría sin aviso), y sale una vez por página', function () {
        $events = (new ReflectionClassConstant(App\Http\Controllers\StorefrontController::class, 'EVENTS'))->getValue();
        preg_match_all("/paso2\\('([a-z_:]+)'( \\+ paso2Place\\(\\))?\\)/", $this->js, $m, PREG_SET_ORDER);
        $used = [];
        foreach ($m as $x) {
            foreach (!empty($x[2]) ? [$x[1] . 'domicilio', $x[1] . 'encomienda'] : [$x[1]] as $k) {
                $used[] = "paso2:{$k}";
            }
        }
        $used = array_unique($used);
        $paso2 = array_values(array_filter($events, fn ($k) => str_starts_with($k, 'paso2:')));
        sort($used);
        sort($paso2);

        expect($used)->toBe($paso2)
            ->and(funcion2b($this->js, 'paso2'))->toContain('if (paso2Seen[what]) return;')
            ->and(funcion2b($this->js, 'paso2Place'))->toContain("'encomienda'")->toContain("'domicilio'");
    });

    it('al llegar al paso 2 cuenta «llegó» (y «recargó» si volvió con la página recargada) y refresca el borrador; sin eventos de Meta', function () {
        $show = funcion2b($this->js, 'showPay');

        expect($show)->toContain("paso2('llego:' + paso2Place())")->toContain("if (state.restored) paso2('recargo')")
            ->toContain('draftSend(false, null, true)')->not->toContain('pixel(')
            ->and(funcion2b($this->js, 'restoreStep'))->toContain('state.restored = true')
            // «Cambiar mis datos» lo cuenta el botón y «atrás», no los regresos por un error (leavePay)
            ->and(funcion2b($this->js, 'leavePay'))->not->toContain('paso2(')
            ->and($this->js)->toContain("if (state.stage === 2) paso2('cambiar_datos'); leavePay();");
    });

    it('el borrador lleva solo «llegó al pago» (nunca la foto ni el teléfono del pago) y se refresca sin reloj para el cliente', function () {
        $data = funcion2b($this->js, 'draftData');
        $send = funcion2b($this->js, 'draftSend');

        expect($data)->toContain("payment: state.reached ? 'pago_movil' : null")->not->toContain('payer')->not->toContain('receipt')
            ->and($send)->toContain('if (key === draft.last && !blocked && !fresh) return;')
            // mientras el pedido va en camino, ningún borrador (tampoco el refresco)
            ->and($send)->toContain('draft.sending && !blocked')
            ->and($this->js)->toContain('}, 4 * 60 * 1000);')
            ->and($this->js)->toContain("paso2('salio');");
    });

    it('(revisión) la cuenta que no carga, «Continuar al pago» y el pedido sin pagar ahora después de llegar al paso 2', function () {
        $load = funcion2b($this->js, 'loadAccount');

        // (unión con el M1a) la cuenta que no carga se anota en los dos caminos de error, y se cuenta recién si sigue sin cargar al
        // confirmar o al irse (noAccount): pago:sin_cuenta y, en el paso 2, paso2:sin_cuenta, juntos
        expect(substr_count($load, 'accountFailed()'))->toBe(2)
            ->and(funcion2b($this->js, 'accountFailed'))->toContain('pm.failed = true;')->not->toContain("paso2('sin_cuenta')")
            ->and($load)->not->toContain("paso2('sin_cuenta')")
            ->and(funcion2b($this->js, 'noAccount'))->toContain("once('pago:sin_cuenta');")->toContain("if (state.stage === 2) paso2('sin_cuenta');")
            ->and($this->js)->toContain("paso2('continuar'); // 2C")
            ->and(strpos($this->js, "paso2('continuar');"))->toBeLessThan(strpos($this->js, "        goPay();\n"))
            ->and($this->js)->toContain("else if (state.reached && !paso2Seen['confirmo:domicilio'] && !paso2Seen['confirmo:encomienda']) paso2('confirmo_sin_pago');")
            // en la vista previa no se cuenta nada
            ->and(funcion2b($this->js, 'track'))->toContain('if (PREVIEW) return;');
    });

    it('(revisión) al salir de la página en el paso 2 manda el borrador al momento (beacon, aunque nada cambie) y cuenta «salió» una vez; «atrás» cuenta solo en el paso 2', function () {
        $i = strpos($this->js, '// 2C: en el paso 2, salir de la página');
        expect($i)->not->toBeFalse();
        $vis = substr($this->js, $i, 900);

        expect($vis)->toContain("if (root === form && state.stage === 2) {")->toContain("paso2('salio');")
            ->toContain('draftSend(true, null, true);')->toContain("if (paso2Seen.salio) paso2('volvio');")
            ->and($this->js)->toContain("window.addEventListener('popstate', function () { if (root === form && state.stage === 2) { paso2('cambiar_datos'); showData(); } });");
    });

    it('(revisión) el borrador manda payment null mientras no llegó al paso 2 (el formulario de un paso o pagar al recibir)', function () {
        expect(funcion2b($this->js, 'draftData'))->toContain("payment: state.reached ? 'pago_movil' : null")
            // reached solo lo ponen el paso 2 y la vuelta del banco (que solo se guarda si había llegado)
            ->and(substr_count($this->js, 'state.reached = true'))->toBe(2)
            ->and(funcion2b($this->js, 'showPay'))->toContain('state.reached = true')
            ->and(funcion2b($this->js, 'saveStep'))->toContain('if (!storable || !state.reached) return;');
    });

    it('(unión con el M1a) el «antes y después»: el G4 sigue prendido en 2 pasos y se compara consigo mismo; los paso2:* son extra', function () {
        $events = (new ReflectionClassConstant(App\Http\Controllers\StorefrontController::class, 'EVENTS'))->getValue();
        $measure = (new ReflectionClassConstant(App\Http\Controllers\StorefrontController::class, 'MEASURE'))->getValue();
        // el G4 completo (PLAN-PAGO-ANTICIPADO-LISTO, fila G4) está en la lista del M1a, y los paso2:* en la del embudo
        foreach (['pago:ahora', 'pago:vio_datos:domicilio', 'pago:vio_datos:encomienda', 'pago:sin_cuenta', 'pago:foto_ok', 'envio:ahora:domicilio',
            'envio:ahora:encomienda', 'envio:al_recibir_tras_ahora'] as $g4) {
            expect($measure)->toContain($g4);
        }
        foreach (['paso2:continuar', 'paso2:llego:domicilio', 'paso2:sin_cuenta', 'paso2:foto', 'paso2:confirmo:domicilio', 'paso2:confirmo_sin_pago'] as $k) {
            expect($events)->toContain($k);
        }
        // en una página de 2 pasos salen en el mismo momento: envio:ahora:<lugar> y paso2:confirmo:<lugar>; pago:sin_cuenta y
        // paso2:sin_cuenta; pago:foto_ok y paso2:foto (la foto solo se sube en el paso 2)
        expect($this->js)->toMatch("/paidWith\\(how, k\\);[^\\n]*\\n\\s+if \\(two && state\\.stage === 2 && !help\\) paso2\\('confirmo:'/")
            ->and(funcion2b($this->js, 'noAccount'))->toMatch("/once\\('pago:sin_cuenta'\\);\\s+if \\(state\\.stage === 2\\) paso2\\('sin_cuenta'\\);/");
        // y los comentarios lo dicen: paso2:continuar NO es pago:ahora, ni paso2:confirmo_sin_pago es envio:al_recibir_tras_ahora
        $src = file_get_contents(app_path('Http/Controllers/StorefrontController.php'));
        expect($src)->toContain('NO es pago:ahora')->toContain('NO es')->toContain('envio:al_recibir_tras_ahora (ese es de quien tuvo')
            ->not->toContain('= el G4 pago:ahora')->not->toContain('= el G4 envio:al_recibir_tras_ahora')
            ->and($this->js)->not->toContain('paso2:continuar es su pago:ahora')
            ->and(file_get_contents(app_path('Services/Storefront/StorefrontKpis.php')))->not->toContain('pago:ahora = paso2:continuar');
    });

    it('la nota del embudo suma el paso 2 (y no dice nada mientras nadie llegó)', function () {
        expect(StorefrontKpis::payStepNote([]))->toBe('')
            ->and(StorefrontKpis::payStepNote(['paso2:salio' => 3]))->toBe('');

        $note = StorefrontKpis::payStepNote(['paso2:llego:domicilio' => 8, 'paso2:llego:encomienda' => 2, 'paso2:recargo' => 1, 'paso2:cambiar_datos' => 2,
            'paso2:salio' => 7, 'paso2:volvio' => 5, 'paso2:foto' => 6, 'paso2:confirmo:domicilio' => 5, 'paso2:confirmo:encomienda' => 1]);

        expect($note)->toContain('llegaron 10 (a domicilio 8, por encomienda 2)')->toContain('volvieron a cambiar sus datos 2')
            ->toContain('salieron de la página (banco, otra app, recargaron o cerraron) 7')->toContain('volvieron sin recargar 5')->toContain('recargaron la página 1')
            ->toContain('subieron la foto 6')->toContain('confirmaron 6')->toContain('se fueron sin confirmar 3')->toContain('dan una idea')
            ->not->toContain('no les cargó la cuenta');

        // (revisión) los que volvieron y pidieron sin pagar ahora no cuentan como «se fueron»; tocar «Continuar» y la cuenta que no cargó
        $note = StorefrontKpis::payStepNote(['paso2:continuar' => 12, 'paso2:llego:domicilio' => 10, 'paso2:sin_cuenta' => 1, 'paso2:recargo' => 1,
            'paso2:confirmo:domicilio' => 5, 'paso2:confirmo_sin_pago' => 2]);
        expect($note)->toContain('tocaron «Continuar al pago» 12')->toContain('no les cargó la cuenta 1')
            ->toContain('volvieron y pidieron sin pagar ahora 2')->toContain('se fueron sin confirmar 2');
    });

    it('«¿Funciona?» muestra el paso 2 en la nota del embudo', function () {
        $w = ['orders' => 0, 'visits' => 0.0, 'meta_purchases' => 0.0, 'capi_sent' => 0, 'capi_failed' => 0, 'attributed' => 0, 'delivered' => 0, 'closed' => 0,
            'duplicates' => 0, 'express' => 0, 'fallback' => 0, 'days' => 1, 'funnel' => ['view' => 20, 'submit' => 4], 'fields' => [],
            'pay_step' => ['paso2:llego:domicilio' => 4, 'paso2:confirmo:domicilio' => 3]];
        $b = ['orders' => 0, 'visits' => 0.0, 'attributed' => 0, 'delivered' => 0, 'closed' => 0, 'duplicates' => 0, 'express' => 0, 'products' => 0];
        $funnel = collect(StorefrontKpis::evaluate($w, $b)['kpis'])->firstWhere('key', 'funnel');

        expect($funnel['note'])->toContain('lo enviaron 4')->toContain('En el paso 2 (pagar por adelantado): tocaron «Continuar al pago» 0 · llegaron 4')->toContain('se fueron sin confirmar 1');
    });
});

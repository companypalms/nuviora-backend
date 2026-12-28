<?php

use App\Models\Order;
use App\Models\StoreChatConversation;
use App\Models\StorefrontOrder;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Orders\OrderIntake;
use App\Services\Orders\OrderSources;
use App\Services\StoreChat\StoreChat;
use App\Services\StoreChat\StoreChatRules;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// El chat flotante con IA en las landings, paso 2 (dueño, 15/12/2026, «apruebo todo»): el botón «¿Dudas?» dentro del mismo
// cargador del formulario. La configuración trae el bloque chat; la ventanita (GET /tienda/chat) solo entra en tus direcciones;
// la pregunta (POST /tienda/chat) pide el chat y el formulario prendidos y la firma, tiene su tope por conexión (tienda-21) y
// el del día (una sola campanita); el embudo cuenta de qué lado cayó cada visita y el pedido guarda su lado y si habló con el
// chat. Con la base en memoria de StorefrontTest (Solo Brillo, Shopify 7558816) y OpenAI y la landing de mentira (Http::fake).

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
    // la ficha del producto (lo único que sabe el chat) y su fase
    Schema::create('product_profiles', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        foreach (['what_it_is', 'benefits', 'mechanism', 'not_this', 'key_info'] as $k) {
            $t->text($k)->nullable();
        }
        $t->string('phase')->nullable()->default('iterate');
        $t->timestamps();
    });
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
    // el chat de la tienda (conversaciones, examen, «Más detalles», «Por contactar», tokens) y lo de este paso: el lado de cada pedido
    (require database_path('migrations/2026_11_18_150000_create_store_chat_tables.php'))->up();
    (require database_path('migrations/2026_11_18_160000_create_store_chat_exam.php'))->up();
    (require database_path('migrations/2026_11_18_170000_store_chat_details_and_support.php'))->up();
    (require database_path('migrations/2026_11_18_180000_create_store_chat_callbacks.php'))->up();
    (require database_path('migrations/2026_12_15_170000_store_chat_cached_tokens.php'))->up();
    (require database_path('migrations/2026_12_16_140500_storefront_orders_chat_group.php'))->up();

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
    // el chat: prendido en Solo Brillo (que tiene su ficha), con la IA (de mentira: Http::fake) y el panel de esta PC
    DB::table('product_profiles')->insert(['product_id' => 7, 'what_it_is' => 'Limpiador para cocinas y baños', 'benefits' => 'Quita el sarro y la grasa',
        'mechanism' => 'Despega la mancha sin rayar', 'phase' => 'iterate']);
    // (con su «A quién» guardado, como queda al tocar «Guardar» en «Ajustes»: lo marcado sin él no sale, ver abajo)
    StoreChat::saveSettings(['enabled' => true, 'product_ids' => [7], 'rollout' => [7 => ['mode' => 'half', 'since' => '2026-12-15 09:00:00']]]);
    config(['services.openai.key' => 'llave-de-prueba', 'cors.allowed_origins' => ['http://localhost:5173']]);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00')); // un martes a las 10:00 de Venezuela

    $this->intake = $this->mock(OrderIntake::class);
    $this->sources = $this->mock(OrderSources::class);
});

/** Lo que manda el formulario de la landing (como pedido164 de StorefrontTest; un cliente que tardó 10 segundos). */
function chatPedido(array $x = []): array
{
    $ts = now()->subSeconds(10)->timestamp;

    return $x + ['p' => '7558816', 'offer' => 32, 'variant' => null, 'name' => 'María José Pérez', 'phone' => '0414-123.45.67', 'city' => 1,
        'address' => 'Urb. Las Acacias, calle 3, casa 12', 'reference' => null, 'express' => false, 'rate' => '254.37', 'visitor' => 'vchat12345',
        'landing' => 'https://solobrillo.com/products/solo-brillo', 'referrer' => null, 'page' => 'https://solobrillo.com/products/solo-brillo',
        'fbp' => null, 'fbc' => null, 'hp' => '', 'ts' => $ts, 'sig' => StorefrontRules::sign($ts, (string) config('app.key'))];
}

function chatEnviarPedido($test, array $x = [])
{
    return $test->call('POST', '/tienda/pedidos', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode(chatPedido($x)));
}

/** n respuestas de hoy que ya llamaron a la IA (cuentan para «Respuestas por día»). */
function chatRespuestasDeHoy(int $n): void
{
    $c = StoreChatConversation::create(['visitor' => 'vrelleno01', 'product_id' => 7, 'source' => 'store', 'questions' => $n]);
    foreach (range(1, $n) as $i) {
        $c->messages()->create(['question' => "Pregunta {$i}", 'answer' => 'Respuesta', 'status' => 'answered']);
    }
}

/** La pregunta que manda la ventanita (abierta hace 10 segundos). */
function chatPregunta(array $x = []): array
{
    $ts = now()->subSeconds(10)->timestamp;

    return $x + ['p' => '7558816', 'v' => 'vchat12345', 'q' => '¿Cuánto cuesta?', 'ts' => $ts, 'sig' => StorefrontRules::sign($ts, (string) config('app.key')),
        'hp' => '', 'tasa' => '254.37', 'url' => 'https://solobrillo.com/products/solo-brillo?fbclid=abc'];
}

function chatPreguntar($test, array $x = [], string $ip = '10.0.0.1')
{
    return $test->call('POST', '/tienda/chat', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => $ip], json_encode(chatPregunta($x)));
}

/** Lo que responde OpenAI (de mentira). */
function chatIa(string $text, bool $ready = false): array
{
    return ['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['respuesta' => $text, 'sabe' => true, 'listo' => $ready])]]]],
        'usage' => ['input_tokens' => 900, 'output_tokens' => 40]];
}

describe('La configuración del formulario: el bloque chat', function () {
    it('con el chat apagado o sin el producto, no va nada (la página hace como antes)', function () {
        StoreChat::saveSettings(['enabled' => false, 'product_ids' => [7]]);
        expect($this->get('/tienda/productos/7558816')->json())->not->toHaveKey('chat');
        StoreChat::saveSettings(['enabled' => true, 'product_ids' => []]);
        expect($this->get('/tienda/productos/7558816')->json())->not->toHaveKey('chat');
    });

    it('lo que quedó marcado antes del botón (sin «A quién») no sale al publicar: ni el bloque, ni la ventanita, ni la pregunta', function () {
        // así pudo quedar en producción desde la .158 («Prendido en la tienda», que no mostraba nada a los clientes)
        StoreChat::saveSettings(['rollout' => []]);
        expect(StoreChat::settings())->toMatchArray(['enabled' => true, 'product_ids' => [7], 'rollout' => []])
            ->and($this->get('/tienda/productos/7558816?tasa=254.37')->json())->not->toHaveKey('chat');
        $this->get('/tienda/chat?p=7558816&v=vchat12345&o=' . urlencode('https://solobrillo.com'))->assertNotFound();
        chatPreguntar($this)->assertNotFound()->assertJson(['ok' => false, 'off' => true]);
        // tampoco con un «A quién» sin fecha de inicio (raro: hecho a mano)
        StoreChat::saveSettings(['rollout' => [7 => ['mode' => 'all']]]);
        expect($this->get('/tienda/productos/7558816')->json())->not->toHaveKey('chat')
            ->and(StoreChatConversation::count())->toBe(0);
        // con su «A quién» (lo que guarda «Guardar»), sale
        StoreChat::saveSettings(['rollout' => StoreChatRules::rollout([], [7], [7], [], now()->toDateTimeString())]);
        expect($this->get('/tienda/productos/7558816')->json('chat'))->toBe(['on' => true, 'mode' => 'half', 'title' => 'Chat de ayuda de la tienda']);
    });

    it('prendido en el producto, con el formulario y la IA: sale, en la mitad de las visitas; con «todos», a todas', function () {
        expect($this->get('/tienda/productos/7558816?tasa=254.37')->json('chat'))->toBe(['on' => true, 'mode' => 'half', 'title' => 'Chat de ayuda de la tienda']);
        StoreChat::saveSettings(['rollout' => [7 => ['mode' => 'all', 'since' => '2026-12-01 09:00:00']]]);
        expect($this->get('/tienda/productos/7558816')->json('chat.mode'))->toBe('all');
    });

    it('sin la IA no sale (en la vista previa de «Diseño de X», sí: al tocarlo manda a «Pruébalo»)', function () {
        config(['services.openai.key' => null]);
        expect($this->get('/tienda/productos/7558816')->json('chat.on'))->toBeFalse()
            ->and($this->get('/tienda/productos/7558816?prueba=1', ['Origin' => 'http://localhost:5173'])->json('chat.on'))->toBeTrue();
    });

    it('con el formulario apagado en ese producto no hay formulario ni chat', function () {
        StorefrontCatalog::saveSettings(['product_ids' => []]);
        expect($this->get('/tienda/productos/7558816')->json())->toBe(['enabled' => false]);
    });

    it('al llegar a «Respuestas por día» deja de salir hasta la medianoche', function () {
        StoreChat::saveSettings(['daily_answers' => 10]);
        chatRespuestasDeHoy(10);
        expect($this->get('/tienda/productos/7558816')->json('chat.on'))->toBeFalse();
        $this->travelTo(now()->addDay()->startOfDay()->addMinute());
        expect($this->get('/tienda/productos/7558816')->json('chat.on'))->toBeTrue();
    });
});

describe('La ventanita (GET /tienda/chat)', function () {
    it('solo dentro de tus direcciones (frame-ancestors), sin caché, con su firma, el producto y los textos', function () {
        $r = $this->get('/tienda/chat?p=7558816&v=vchat12345&o=' . urlencode('https://solobrillo.com') . '&tasa=254.37&url=' . urlencode('https://solobrillo.com/products/solo-brillo'))->assertOk();
        $csp = (string) $r->headers->get('Content-Security-Policy');
        $html = $r->getContent();
        preg_match("/'nonce-([a-f0-9]+)'/", $csp, $nonce);
        preg_match('/var C = (\{.*?\});\n/s', $html, $cfg);
        $c = json_decode($cfg[1], true);

        expect($r->headers->get('Content-Type'))->toContain('text/html')
            ->and($r->headers->get('Cache-Control'))->toContain('no-store')
            ->and($csp)->toContain('frame-ancestors https://solobrillo.com')->toContain('http://localhost:5173')->toContain("connect-src 'self'")
            ->and($html)->toContain('<script nonce="' . $nonce[1] . '">')
            ->and($html)->not->toContain('__NVC_')
            ->and($c['p'])->toBe('7558816')->and($c['v'])->toBe('vchat12345')->and($c['o'])->toBe('https://solobrillo.com')
            ->and($c['product'])->toBe('Solo Brillo')->and($c['tasa'])->toBe('254.37')
            ->and($c['sig'])->toBe(StorefrontRules::sign($c['ts'], (string) config('app.key')))
            ->and($c['texts']['title'])->toBe('¿Tienes dudas? Pregúntanos')->and($c['texts']['button'])->toBe('Hacer mi pedido')
            ->and($c['preview'])->toBeFalse();
    });

    it('con los colores y la letra del diseño del formulario de ese producto', function () {
        DB::table('storefront_designs')->insert(['product_id' => 7, 'colors' => json_encode(['button' => '#112233']), 'font' => 'Poppins', 'radius' => 14]);
        $html = $this->get('/tienda/chat?p=7558816&v=vchat12345&o=' . urlencode('https://solobrillo.com'))->assertOk()->getContent();

        expect($html)->toContain('--nvc-btn:#112233;')->toContain("--nvc-font:'Poppins';")->toContain('--nvc-radius:14px;')
            ->toContain('fonts.googleapis.com/css2?family=Poppins');
    });

    it('otra página, un visitante raro o el chat apagado: no hay ventanita', function () {
        $this->get('/tienda/chat?p=7558816&v=vchat12345&o=' . urlencode('https://otra.com'))->assertNotFound();
        $this->get('/tienda/chat?p=7558816&v=x&o=' . urlencode('https://solobrillo.com'))->assertNotFound();
        $this->get('/tienda/chat?p=999&v=vchat12345&o=' . urlencode('https://solobrillo.com'))->assertNotFound();
        StoreChat::saveSettings(['product_ids' => []]);
        $this->get('/tienda/chat?p=7558816&v=vchat12345&o=' . urlencode('https://solobrillo.com'))->assertNotFound();
    });

    it('la vista previa del panel sale aunque no haya IA (solo dice que lo pruebes en «Pruébalo»)', function () {
        config(['services.openai.key' => null]);
        $html = $this->get('/tienda/chat?p=7558816&v=vchat12345&prueba=1&o=' . urlencode('http://localhost:5173'))->assertOk()->getContent();

        expect($html)->toContain('"preview":true');
    });
});

describe('La pregunta (POST /tienda/chat)', function () {
    it('responde con la IA (tasa y página de la landing) y al cliente solo le llega la respuesta', function () {
        Http::fake(['api.openai.com/*' => Http::response(chatIa('Hoy cuesta 8.394 Bs 😊 ¿Te cuento cómo pedirlo?', true)),
            'solobrillo.com/*' => Http::response('<html><body><h1>Solo Brillo</h1><p>Deja tu cocina brillante.</p></body></html>')]);

        $r = chatPreguntar($this)->assertOk();

        expect($r->json())->toBe(['ok' => true, 'answer' => 'Hoy cuesta 8.394 Bs 😊 ¿Te cuento cómo pedirlo?', 'ready' => true, 'limit' => false,
            'note' => StoreChatRules::FORM_NOTE, 'button' => 'Hacer mi pedido']);
        $c = StoreChatConversation::first();
        expect($c->only(['visitor', 'product_id', 'source']))->toBe(['visitor' => 'vchat12345', 'product_id' => 7, 'source' => 'store'])
            ->and($c->ip_hash)->not->toBeNull()
            ->and(DB::table('storefront_events')->where('kind', 'chat_ask')->value('count'))->toBe(1);
        // el precio de la IA es el del formulario con la tasa de la página
        Http::assertSent(fn ($req) => str_contains($req->url(), 'openai') && str_contains((string) $req['instructions'], 'Precio de hoy: 8.394 Bs')
            && str_contains((string) $req['instructions'], 'Deja tu cocina brillante.'));
    });

    it('lo que la revisión frena no le llega al cliente (ni el texto de la IA ni el motivo)', function () {
        Http::fake(['api.openai.com/*' => Http::response(chatIa('Cuesta $33 o 8.394 Bs')), 'solobrillo.com/*' => Http::response('<html></html>')]);

        $r = chatPreguntar($this)->assertOk();

        expect($r->json('answer'))->toStartWith('¡Buena pregunta! 😊 Para darte la respuesta exacta, una asesora te escribe por WhatsApp')
            ->and($r->json())->not->toHaveKey('raw')->not->toHaveKey('reason')
            ->and(json_encode($r->json()))->not->toContain('33');
    });

    it('pide el chat y el formulario prendidos en ese producto', function () {
        StoreChat::saveSettings(['enabled' => false]);
        chatPreguntar($this)->assertNotFound()->assertJson(['ok' => false, 'off' => true]);
        StoreChat::saveSettings(['enabled' => true]);
        StorefrontCatalog::saveSettings(['product_ids' => []]);
        chatPreguntar($this)->assertNotFound();
        expect(StoreChatConversation::count())->toBe(0);
    });

    it('un robot no pasa: el campo escondido, la firma falsa o al instante; a la ventanita de hace más de un día le pide abrirse otra vez', function () {
        $now = now()->timestamp;
        chatPreguntar($this, ['hp' => 'http://spam'])->assertStatus(422);
        chatPreguntar($this, ['sig' => 'falsa'])->assertStatus(422);
        chatPreguntar($this, ['ts' => $now, 'sig' => StorefrontRules::sign($now, (string) config('app.key'))])->assertStatus(422);
        chatPreguntar($this, ['v' => 'x'])->assertStatus(422);
        chatPreguntar($this, ['q' => '   '])->assertStatus(422);
        $old = now()->subDays(2)->timestamp;
        chatPreguntar($this, ['ts' => $old, 'sig' => StorefrontRules::sign($old, (string) config('app.key'))])->assertStatus(422)->assertJson(['expired' => true]);
        expect(StoreChatConversation::count())->toBe(0);
    });

    it('tienda-21: 10 preguntas por minuto desde una misma conexión; la 11 dice «Espera un momento» y se cuenta', function () {
        foreach (range(1, 10) as $i) {
            chatPreguntar($this, ['sig' => 'falsa'])->assertStatus(422);
        }
        chatPreguntar($this, ['sig' => 'falsa'])->assertStatus(429)->assertJson(['ok' => false, 'wait' => true]);
        // otra conexión sigue
        chatPreguntar($this, ['sig' => 'falsa'], '10.0.0.2')->assertStatus(422);

        expect(DB::table('storefront_events')->where('kind', 'chat_espera')->value('count'))->toBe(1);
        $this->travel(61)->seconds();
        chatPreguntar($this, ['sig' => 'falsa'])->assertStatus(422);
    });

    it('M1a: la pregunta del equipo (?nvf_equipo=1) se contesta igual pero no se cuenta (ni chat_ask ni chat_espera); la ventanita lleva la marca', function () {
        Http::fake(['api.openai.com/*' => Http::response(chatIa('Hoy cuesta 8.394 Bs', true)), 'solobrillo.com/*' => Http::response('<html></html>')]);
        $html = $this->get('/tienda/chat?p=7558816&v=vchat12345&equipo=1&o=' . urlencode('https://solobrillo.com'))->assertOk()->getContent();
        expect($html)->toContain('"equipo":true');
        expect($this->get('/tienda/chat?p=7558816&v=vchat12345&o=' . urlencode('https://solobrillo.com'))->getContent())->toContain('"equipo":false');

        chatPreguntar($this, ['equipo' => 1])->assertOk();
        foreach (range(1, 10) as $i) {
            chatPreguntar($this, ['sig' => 'falsa', 'equipo' => 1], '10.0.0.3');
        }
        chatPreguntar($this, ['sig' => 'falsa', 'equipo' => 1], '10.0.0.3')->assertStatus(429);

        expect(DB::table('storefront_events')->whereIn('kind', ['chat_ask', 'chat_espera'])->count())->toBe(0)
            ->and(StoreChatConversation::count())->toBe(1);
    });

    it('tienda-21: y 100 por hora desde una misma conexión', function () {
        foreach (range(1, 10) as $minute) {
            foreach (range(1, 10) as $i) {
                chatPreguntar($this, ['sig' => 'falsa'])->assertStatus(422);
            }
            $this->travel(61)->seconds();
        }
        chatPreguntar($this, ['sig' => 'falsa'])->assertStatus(429);
    });

    it('al llegar al tope del día: el mensaje fijo con el botón del pedido, una sola campanita y el botón deja de salir', function () {
        Notification::fake();
        Http::fake(['api.openai.com/*' => Http::response(chatIa('Quita el sarro 😊')), 'solobrillo.com/*' => Http::response('<html></html>')]);
        StoreChat::saveSettings(['daily_answers' => 10]);
        chatRespuestasDeHoy(9);

        chatPreguntar($this)->assertOk()->assertJson(['limit' => false]);
        $limit = chatPreguntar($this, ['v' => 'votro12345'])->assertOk();
        chatPreguntar($this, ['v' => 'votro67890'])->assertOk();

        expect($limit->json('limit'))->toBeTrue()->and($limit->json('answer'))->toBe(StoreChatRules::LIMIT);
        Notification::assertSentToTimes(User::find(1), MetaWorkNotification::class, 1);
        expect($this->get('/tienda/productos/7558816')->json('chat.on'))->toBeFalse();
    });
});

describe('El embudo y el pedido', function () {
    it('cuenta de qué lado cayó cada visita y si abrió la ventanita (chat_espera solo lo cuenta el servidor)', function () {
        $send = fn (array $b) => $this->call('POST', '/tienda/eventos', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($b));
        $send(['p' => '7558816', 'kinds' => ['view', 'chat_on', 'chat_open', 'chat_espera']]);
        $send(['p' => '7558816', 'kinds' => ['view', 'chat_off']]);

        expect(DB::table('storefront_events')->pluck('count', 'kind')->all())->toBe(['view' => 2, 'chat_on' => 1, 'chat_open' => 1, 'chat_off' => 1]);
    });

    it('el pedido guarda de qué lado venía y si ese visitante habló con el chat en ese producto', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        $talked = StoreChatConversation::create(['visitor' => 'vchat12345', 'product_id' => 7, 'source' => 'store', 'questions' => 1]);
        $talked->messages()->create(['question' => '¿Cuánto cuesta?', 'answer' => 'Hoy cuesta 8.394 Bs', 'status' => 'answered']);
        $failed = StoreChatConversation::create(['visitor' => 'vfalla1234', 'product_id' => 7, 'source' => 'store', 'questions' => 1]);
        $failed->messages()->create(['question' => 'Hola', 'answer' => StoreChatRules::FAILED, 'status' => 'failed']);

        chatEnviarPedido($this, ['chat_g' => 'on', 'chat_v' => 'vchat12345'])->assertOk();
        chatEnviarPedido($this, ['phone' => '0414-2222222', 'chat_g' => 'off', 'chat_v' => 'vnada12345'])->assertOk();
        chatEnviarPedido($this, ['phone' => '0414-3333333', 'chat_g' => 'todos', 'chat_v' => 'vfalla1234'])->assertOk();
        // un cargador de antes (o sin chat en el producto): sin lado y sin chat
        chatEnviarPedido($this, ['phone' => '0414-4444444'])->assertOk();

        expect(StorefrontOrder::orderBy('id')->get(['chat_group', 'chat_used'])->map(fn ($o) => [$o->chat_group, $o->chat_used])->all())
            ->toBe([['on', true], ['off', false], [null, false], [null, false]]);
    });

    it('un reenvío del mismo pedido no cambia su lado', function () {
        $this->sources->shouldReceive('record');
        $this->intake->shouldReceive('finish');
        chatEnviarPedido($this, ['chat_g' => 'on', 'chat_v' => 'vchat12345'])->assertOk();
        chatEnviarPedido($this, ['chat_g' => 'off', 'chat_v' => 'votro12345'])->assertOk()->assertJson(['duplicate' => true]);

        expect(StorefrontOrder::count())->toBe(1)->and(StorefrontOrder::first()->chat_group)->toBe('on');
    });
});

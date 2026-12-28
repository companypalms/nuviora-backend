<?php

namespace Tests\Support;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Meta\Landings\LandingTracker;
use App\Services\Storefront\StorefrontCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * tienda-11 y tienda-12: la base de las pruebas del vigilante de la tienda (StoreWatchTest, StoreDomainsTest y
 * LandingRevertTest). En la base en memoria: las tablas de Meta que lee (cuentas, campañas, anuncios), las landings y sus
 * encargos, las del calendario y las dos nuevas (con su migración). «Tu día» lee de verdad lo de la tienda
 * (ReminderFacts::storeFacts); lo demás del calendario va apagado. Nada sale a internet: cada prueba usa Http::fake.
 *
 * Además, armar(): la tienda de prueba del formulario sin terminar (5A).
 */
final class TiendaBase
{
    /** Lo que el dueño tiene encendido en «Recordatorios fijos» en estas pruebas. */
    public const RULES_ON = ['store_down', 'store_domain', 'landing_revert'];

    public static function esquema(): void
    {
        Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('names');
            $t->string('surnames')->default('');
            $t->string('phone')->default('');
            $t->string('address')->default('');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->unsignedBigInteger('role_id')->nullable();
            $t->timestamp('deactivated_at')->nullable();
            $t->timestamps();
        });
        Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
        Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('showable_name')->nullable(), $t->timestamps()]);
        Schema::create('meta_ad_accounts', fn ($t) => [$t->id(), $t->boolean('is_active')->default(true), $t->timestamps()]);
        Schema::create('meta_campaigns', function ($t) {
            $t->id();
            $t->unsignedBigInteger('meta_ad_account_id');
            $t->string('meta_id')->unique();
            $t->string('name')->nullable();
            $t->string('effective_status')->nullable();
            $t->timestamp('missing_since')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->timestamps();
        });
        Schema::create('meta_ads', function ($t) {
            $t->id();
            $t->unsignedBigInteger('meta_ad_account_id');
            $t->string('campaign_meta_id');
            $t->string('meta_id')->unique();
            $t->string('name')->nullable();
            $t->string('effective_status')->nullable();
            $t->timestamp('missing_since')->nullable();
            $t->text('landing_url')->nullable();
            $t->timestamps();
        });
        Schema::create('recurring_expenses', fn ($t) => [$t->id(), $t->boolean('is_active')->default(true), $t->timestamps()]);
        Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'),
            $t->string('entity_type')->nullable(), $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(),
            $t->text('reason')->nullable(), $t->timestamps()]);
        (require database_path('migrations/2026_10_29_300000_create_calendar_tables.php'))->up();
        (require database_path('migrations/2026_11_10_100000_add_repeat_days_to_calendar_notes.php'))->up();
        (require database_path('migrations/2026_11_06_100000_create_calendar_item_plans_table.php'))->up();
        (require database_path('migrations/2026_12_24_150000_create_calendar_day_plans_table.php'))->up();
        (require database_path('migrations/2026_12_25_100000_create_calendar_hours_tables.php'))->up();
        (require database_path('migrations/2026_11_06_200000_create_calendar_timers_and_days_tables.php'))->up();
        (require database_path('migrations/2026_10_30_900000_create_landings_tables.php'))->up();
        (require database_path('migrations/2026_10_30_910000_create_landing_tasks_tables.php'))->up();
        (require database_path('migrations/2026_12_15_180000_create_landing_watch_and_store_domains.php'))->up();
        (require database_path('migrations/2026_12_22_220000_create_landing_outages_table.php'))->up();

        DB::table('meta_ad_accounts')->insert(['id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        self::calendario();
    }

    /** «Tu día» con solo los tres recordatorios de la tienda encendidos; lee de verdad lo de la tienda. */
    public static function calendario(array $on = self::RULES_ON): void
    {
        Setting::set('calendar', ['started_on' => '2026-12-01', 'rules' => array_combine(array_keys(ReminderRules::RULES),
            array_map(fn (string $key) => ['on' => in_array($key, $on, true)], array_keys(ReminderRules::RULES)))]);
        app()->instance(ReminderFacts::class, new class extends ReminderFacts {
            public function __construct()
            {
            }

            public function forRange(CarbonImmutable $from, CarbonImmutable $to): array
            {
                return [];
            }

            public function now(CarbonImmutable $now): array
            {
                return $this->storeFacts($now);
            }

            public function expenses(CarbonImmutable $until): array
            {
                return [];
            }
        });
    }

    /** Un usuario con su rol («Admin», «Gerente»…). */
    public static function usuario(string $name, string $role = 'Admin', bool $active = true): User
    {
        $roleId = Role::where('description', $role)->value('id') ?? Role::forceCreate(['description' => $role])->id;

        return User::forceCreate(['names' => $name, 'email' => strtolower($name) . '@prueba.test', 'password' => 'x', 'role_id' => $roleId,
            'deactivated_at' => $active ? null : now()]);
    }

    /** El producto con ese nombre (lo crea si no existe). */
    public static function producto(string $title): int
    {
        return DB::table('products')->where('title', $title)->value('id')
            ?? DB::table('products')->insertGetId(['title' => $title, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Una campaña ACTIVE del producto con un anuncio ACTIVE que lleva a $url; crea su landing (como la sincronización de Meta).
     *
     * @return array{product: int, campaign: string, ad: int}
     */
    public static function anuncio(string $product, string $url, array $ad = [], array $campaign = []): array
    {
        $productId = self::producto($product);
        $n = DB::table('meta_ads')->count() + 1;
        $campaignMeta = $campaign['meta_id'] ?? "c{$n}";
        if (!DB::table('meta_campaigns')->where('meta_id', $campaignMeta)->exists()) {
            DB::table('meta_campaigns')->insert($campaign + ['meta_ad_account_id' => 1, 'meta_id' => $campaignMeta, 'name' => "{$product} campaña",
                'effective_status' => 'ACTIVE', 'product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);
        }
        $adId = DB::table('meta_ads')->insertGetId($ad + ['meta_ad_account_id' => 1, 'campaign_meta_id' => $campaignMeta, 'meta_id' => "a{$n}",
            'name' => "{$product} anuncio {$n}", 'effective_status' => 'ACTIVE', 'landing_url' => $url, 'created_at' => now(), 'updated_at' => now()]);
        (new LandingTracker())->run(1, now());

        return ['product' => $productId, 'campaign' => $campaignMeta, 'ad' => $adId];
    }

    /**
     * El formulario sin terminar (5A, dueño 15/12/2026): la base de sus pruebas (tests/Feature/Storefront/StorefrontDraftsTest.php).
     * Es la misma tienda de prueba de StorefrontTest.php (copiada, para no tocar ese archivo ni alargarlo): en la base en memoria
     * (sqlite :memory: de phpunit.xml, nunca la local), Solo Brillo ($33, Shopify 7558816) en la tienda 4, agencias en Distrito
     * Capital y Carabobo, un centro logístico en Aragua y Lara sin nada; sus ofertas de 3, 2 y 1 galones; y la venta extra (2B).
     * Además, la tabla del borrador (la migración de la 5A) y la de la auditoría de los interruptores.
     */
    public static function armar(): void
    {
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
        Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->date('date'), $t->string('level'), $t->string('meta_id'), $t->decimal('landing_page_views', 12, 2)->nullable(),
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
        Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action', 40), $t->string('entity_type', 40),
            $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(),
            $t->timestamp('created_at')->nullable()]);
        (require database_path('migrations/2026_12_15_235700_create_storefront_drafts.php'))->up();
        // 2C: el borrador marca «llegó al pago» (storefront_drafts.payment)
        (require database_path('migrations/2026_12_21_120000_add_payment_to_storefront_drafts.php'))->up();
        // 28/12/2026: el Purchase espera a que se valide el pago (storefront_orders.purchase_receipt)
        (require database_path('migrations/2026_12_28_110000_add_purchase_receipt_to_storefront_orders.php'))->up();
    }
}

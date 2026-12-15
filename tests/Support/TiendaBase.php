<?php

namespace Tests\Support;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Meta\Landings\LandingTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * tienda-11 y tienda-12: la base de las pruebas del vigilante de la tienda (StoreWatchTest, StoreDomainsTest y
 * LandingRevertTest). En la base en memoria: las tablas de Meta que lee (cuentas, campañas, anuncios), las landings y sus
 * encargos, las del calendario y las dos nuevas (con su migración). «Tu día» lee de verdad lo de la tienda
 * (ReminderFacts::storeFacts); lo demás del calendario va apagado. Nada sale a internet: cada prueba usa Http::fake.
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
        (require database_path('migrations/2026_11_06_200000_create_calendar_timers_and_days_tables.php'))->up();
        (require database_path('migrations/2026_10_30_900000_create_landings_tables.php'))->up();
        (require database_path('migrations/2026_10_30_910000_create_landing_tasks_tables.php'))->up();
        (require database_path('migrations/2026_12_15_161400_create_landing_watch_and_store_domains.php'))->up();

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
}

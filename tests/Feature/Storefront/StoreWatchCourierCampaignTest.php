<?php

use App\Models\Setting;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use App\Services\Storefront\CourierCampaigns;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StoreWatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TiendaBase;

// Nunca «Agotado» (dueño, 22/12/2026): si ninguna ciudad que manda encomiendas tiene un producto y su campaña del Resto de Venezuela
// sigue prendida, suena la campanita (una vez) y sale en «Tu día»; se tilda sola al apagarla o al volver a haber. Solo Brillo
// (producto 7): las encomiendas salen de Distrito Capital (almacén 120) y de Carabobo (121); Aragua (130) no manda. Nada sale a
// internet: ni a Meta ni a Shopify.

beforeEach(function () {
    TiendaBase::armar();
    Schema::table('users', fn ($t) => $t->string('surnames')->default(''));
    Schema::table('roles', fn ($t) => $t->timestamps());
    Schema::create('meta_ad_accounts', fn ($t) => [$t->id(), $t->boolean('is_active')->default(true), $t->timestamp('last_synced_at')->nullable(), $t->timestamps()]);
    Schema::table('meta_campaigns', function ($t) {
        $t->unsignedBigInteger('meta_ad_account_id')->default(1);
        $t->unsignedBigInteger('city_id')->nullable();
        $t->timestamp('missing_since')->nullable();
    });
    Schema::table('meta_ads', function ($t) {
        $t->unsignedBigInteger('meta_ad_account_id')->default(1);
        $t->string('name')->nullable();
        $t->string('effective_status')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->text('landing_url')->nullable();
    });
    foreach (['2026_10_29_300000_create_calendar_tables', '2026_11_10_100000_add_repeat_days_to_calendar_notes', '2026_11_06_100000_create_calendar_item_plans_table',
        '2026_12_24_150000_create_calendar_day_plans_table', '2026_12_25_100000_create_calendar_hours_tables', '2026_11_06_200000_create_calendar_timers_and_days_tables', '2026_10_30_900000_create_landings_tables', '2026_10_30_910000_create_landing_tasks_tables',
        '2026_12_15_180000_create_landing_watch_and_store_domains'] as $m) {
        (require database_path("migrations/{$m}.php"))->up();
    }
    TiendaBase::calendario([CourierCampaigns::RULE]);
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-22 09:00:00'));

    DB::table('cities')->insert(['id' => 90, 'name' => 'Resto de Venezuela']);
    DB::table('users')->insert([['id' => 50, 'names' => 'Socio', 'role_id' => 1, 'deactivated_at' => null], ['id' => 51, 'names' => 'Exprogramador', 'role_id' => 1, 'deactivated_at' => now()]]);
    DB::table('meta_ad_accounts')->insert(['id' => 1, 'is_active' => true, 'last_synced_at' => '2026-12-22 08:30:00']);
    StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 1, 'courier_city_ids' => [2]]);
    campanaCC();
    hayCC(0, 0, 9);
});

/** Una campaña prendida del producto con su anuncio prendido; $city: 90 es el Resto de Venezuela. */
function campanaCC(int $product = 7, string $id = 'rdv', array $campaign = [], array $ad = []): void
{
    DB::table('meta_campaigns')->insert($campaign + ['meta_id' => $id, 'name' => strtoupper($id) . " | {$product}", 'effective_status' => 'ACTIVE', 'product_id' => $product, 'city_id' => 90]);
    DB::table('meta_ads')->insert($ad + ['meta_id' => "a-{$id}", 'campaign_meta_id' => $id, 'effective_status' => 'ACTIVE']);
}

/** Lo que hay en Distrito Capital, Carabobo y Aragua. */
function hayCC(int $capital, int $carabobo, int $aragua = 0, int $product = 7): void
{
    foreach ([120 => $capital, 121 => $carabobo, 130 => $aragua] as $warehouse => $n) {
        DB::table('inventories')->updateOrInsert(['warehouse_id' => $warehouse, 'product_id' => $product], ['quantity' => $n]);
    }
}

/** Una vuelta a esa hora. */
function vueltaCC($test, string $at): array
{
    $test->travelTo(CarbonImmutable::parse("2026-12-22 {$at}:00"));

    return app(CourierCampaigns::class)->run(CarbonImmutable::now());
}

function tareaCC(): ?array
{
    return collect(app(Calendar::class)->today(CarbonImmutable::now(), true)['items'])->firstWhere('item_key', 'rule:courier_campaign');
}

/** Los textos de la campanita de ese usuario. */
function avisosCC(int $user): array
{
    $u = User::find($user);

    return Notification::sent($u, MetaWorkNotification::class)->map(fn ($n) => $n->toDatabase($u))->where('type', 'courier_campaign')->pluck('message')->values()->all();
}

/** Ni tarea ni campanita. */
function nadaCC($test): void
{
    vueltaCC($test, '09:10');
    expect(tareaCC())->toBeNull()->and(avisosCC(1))->toBe([]);
}

it('se prende: una campanita a cada Admin activo y la tarea, y no se repite en las vueltas siguientes ni al otro día', function () {
    vueltaCC($this, '09:10');
    $texto = 'Apaga la campaña del Resto de Venezuela de Solo Brillo: no hay para mandar por encomienda y sus anuncios siguen gastando.';
    expect(avisosCC(1))->toBe([$texto])->and(avisosCC(50))->toBe([$texto])
        ->and(avisosCC(51))->toBe([])->and(avisosCC(2))->toBe([])->and(avisosCC(20))->toBe([]);
    $t = tareaCC();
    expect($t)->toMatchArray(['status' => 'pending', 'link' => '/meta-ads', 'streak' => false,
        'title' => 'Apaga la campaña del Resto de Venezuela de Solo Brillo: no hay para mandar por encomienda'])
        ->and($t['details'])->toContain('la última vez, el 22/12, 8:30')
        ->and($t['lines'][0]['note'])->toBe('RDV | 7 · desde el 22/12, 9:10');

    vueltaCC($this, '09:20');
    vueltaCC($this, '23:50');
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00:00'));
    app(CourierCampaigns::class)->run(CarbonImmutable::now());
    expect(avisosCC(1))->toHaveCount(1)->and(tareaCC()['status'])->toBe('pending');
    Http::assertNothingSent();
});

it('al apagar la campaña se tilda sola, sin esperar la vuelta; al otro día ya no sale', function (string $table, string $id) {
    vueltaCC($this, '09:10');
    DB::table($table)->where('meta_id', $id)->update(['effective_status' => 'PAUSED']);
    expect(tareaCC())->toMatchArray(['status' => 'done'])->and(tareaCC()['mark']['note'])->toBe('La campaña ya está apagada.');
    vueltaCC($this, '09:20');
    expect(tareaCC()['status'])->toBe('done')->and(avisosCC(1))->toHaveCount(1);
    $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00:00'));
    expect(tareaCC())->toBeNull();
})->with(['la campaña' => ['meta_campaigns', 'rdv'], 'su único anuncio' => ['meta_ads', 'a-rdv']]);

it('al volver a haber en cualquiera que manda encomiendas se tilda sola; si se acaba otra vez al día siguiente, vuelve a sonar', function () {
    vueltaCC($this, '09:10');
    hayCC(0, 1);
    expect(tareaCC()['mark']['note'])->toBe('Ya hay otra vez para mandar por encomienda.');
    vueltaCC($this, '09:20');
    hayCC(0, 0);
    $this->travelTo(CarbonImmutable::parse('2026-12-23 09:20:00'));
    app(CourierCampaigns::class)->run(CarbonImmutable::now());
    expect(tareaCC()['status'])->toBe('pending')->and(avisosCC(1))->toHaveCount(2);
});

it('alcanza con la oferta más chica: si no llega ni a esa, avisa', function () {
    DB::table('product_offers')->where('units', 1)->update(['is_active' => false]);
    StorefrontCatalog::refresh();
    hayCC(1, 1); // la más chica es de 2, y una sola ciudad no llega
    vueltaCC($this, '09:10');
    expect(tareaCC())->not->toBeNull();
    hayCC(0, 2);
    expect(tareaCC()['status'])->toBe('done');
});

it('la tildó a mano y cae otro producto: vuelve a quedar pendiente y suena solo por el nuevo', function () {
    DB::table('products')->insert(['id' => 8, 'title' => 'BUNICARE', 'showable_name' => 'BuniCare', 'product_id' => 7558900, 'price' => 20]);
    StorefrontCatalog::saveSettings(['product_ids' => [7, 8]]);
    hayCC(5, 0, 0, 8);
    campanaCC(8, 'rdv8');
    vueltaCC($this, '09:10');
    app(Calendar::class)->mark('rule:courier_campaign', '2026-12-22', 'done', null, User::find(1));
    vueltaCC($this, '09:20');
    expect(tareaCC()['status'])->toBe('done');
    hayCC(0, 0, 0, 8);
    vueltaCC($this, '09:30');
    expect(tareaCC())->toMatchArray(['status' => 'pending', 'title' => 'Apaga las campañas del Resto de Venezuela de BuniCare y Solo Brillo: no hay para mandar por encomienda'])
        ->and(avisosCC(1))->toHaveCount(2)->and(avisosCC(1)[1])->toContain('de BuniCare:')->not->toContain('Solo Brillo');
});

it('no avisa si la campaña no está prendida o no va al Resto de Venezuela', function (string $table, array $change) {
    DB::table($table)->update($change);
    nadaCC($this);
})->with([
    'campaña apagada' => ['meta_campaigns', ['effective_status' => 'PAUSED']],
    'Meta ya no la devuelve' => ['meta_campaigns', ['missing_since' => '2026-12-20 10:00:00']],
    'de otra ciudad' => ['meta_campaigns', ['city_id' => 3]],
    'sin clasificar' => ['meta_campaigns', ['city_id' => null]],
    'sin ningún anuncio prendido' => ['meta_ads', ['effective_status' => 'ADSET_PAUSED']],
    'cuenta desactivada' => ['meta_ad_accounts', ['is_active' => false]],
]);

it('no avisa si hay en la ciudad de siempre o en otra que manda', function (int $capital, int $carabobo) {
    hayCC($capital, $carabobo);
    nadaCC($this);
})->with([[1, 0], [0, 1]]);

it('no avisa de un producto que no va en el formulario', function () {
    StorefrontCatalog::saveSettings(['product_ids' => []]);
    nadaCC($this);
});

it('no avisa de un producto «En testeo» que se pide sin stock; con ese ajuste apagado, sí', function () {
    DB::table('product_profiles')->insert(['product_id' => 7, 'phase' => 'testing']);
    StorefrontCatalog::refresh();
    nadaCC($this);
    StorefrontCatalog::saveSettings(['testing_no_stock' => false]);
    vueltaCC($this, '09:20');
    expect(tareaCC())->not->toBeNull()->and(avisosCC(1))->toHaveCount(1);
});

it('con las encomiendas o «Nunca decir «Agotado»» apagados no avisa; y si se apagan con un caso abierto, la tarea se va', function (array $off, array $on) {
    StorefrontCatalog::saveSettings($off);
    nadaCC($this);
    StorefrontCatalog::saveSettings($on);
    vueltaCC($this, '09:20');
    expect(tareaCC()['status'])->toBe('pending');
    StorefrontCatalog::saveSettings($off);
    expect(tareaCC())->toBeNull();
    vueltaCC($this, '09:30');
    expect(Setting::get(CourierCampaigns::SETTING))->toBe([]);
})->with([
    'encomiendas' => [['courier_enabled' => false], ['courier_enabled' => true]],
    'nunca «Agotado»' => [['never_sold_out' => false], ['never_sold_out' => true]],
]);

it('con el recordatorio apagado, ni tarea ni campanita', function () {
    TiendaBase::calendario([]);
    nadaCC($this);
});

it('varias tiendas: también avisa del producto de otra tienda, cada uno por lo suyo', function () {
    DB::table('shops')->insert(['id' => 5, 'name' => 'Meloon']);
    DB::table('products')->insert(['id' => 8, 'title' => 'BUNICARE', 'showable_name' => 'BuniCare', 'product_id' => 7558900, 'price' => 20]);
    StorefrontCatalog::saveSettings(['product_ids' => [7, 8], 'stores' => [['shop_id' => 5, 'product_ids' => [8], 'pixel_id' => '', 'capi_test_code' => '']]]);
    expect(StorefrontCatalog::settingsFor(8)['shop_id'])->toBe(5);
    hayCC(5, 0); // el de «Tu tienda» sí se puede mandar
    hayCC(0, 0, 9, 8);
    campanaCC(8, 'rdv8');
    vueltaCC($this, '09:10');
    expect(avisosCC(1))->toBe(['Apaga la campaña del Resto de Venezuela de BuniCare: no hay para mandar por encomienda y sus anuncios siguen gastando.'])
        ->and(array_column(tareaCC()['lines'], 'label'))->toBe(['BuniCare']);
});

it('va dentro de tienda:vigilar: con --dry-run solo lo dice; corre aunque «La landing no abre» esté apagada, y si falla no frena al vigilante', function () {
    $this->artisan('tienda:vigilar', ['--dry-run' => true])->expectsOutputToContain('Solo Brillo · no hay para mandar por encomienda')->assertSuccessful();
    expect(avisosCC(1))->toBe([])->and(Setting::get(CourierCampaigns::SETTING))->toBeNull();
    $this->artisan('tienda:vigilar')->expectsOutputToContain('Apagado: «La landing no abre»')->assertSuccessful();
    expect(avisosCC(1))->toHaveCount(1);

    $this->mock(CourierCampaigns::class)->shouldReceive('run')->andThrow(new RuntimeException('x'));
    $this->mock(StoreWatch::class)->shouldReceive('run')->once()->andReturn(['enabled' => true, 'offline' => false, 'checked' => [], 'notified' => 0]);
    $this->artisan('tienda:vigilar')->assertSuccessful();
});

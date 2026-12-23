<?php

use App\Http\Controllers\MetaAlertController;
use App\Models\MetaAdAccount;
use App\Models\MetaAlert;
use App\Models\MetaConnection;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Alerts\AlertRules;
use App\Services\Meta\Alerts\MetaAlerts;
use App\Services\Meta\MetaClient;
use App\Services\Meta\MetaConnectionService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// .189 (dueño, 2026-11-29: "avisarme si alguna campaña o ads ha sido bloqueado o restringido, al igual que una CP o BM"):
// Comprimax en Carabobo, la cuenta «Meloon 2» del BM «BM Meloon».

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('meta_connections', function ($t) {
        $t->id();
        $t->string('name');
        $t->string('business_id')->nullable();
        $t->text('access_token')->nullable();
        $t->text('app_secret')->nullable();
        $t->json('scopes')->nullable();
        $t->string('status', 16)->default('pending');
        $t->json('available_accounts')->nullable();
        $t->timestamp('accounts_checked_at')->nullable();
        $t->timestamp('last_success_at')->nullable();
        $t->string('last_error_kind', 24)->nullable();
        $t->text('last_error')->nullable();
        $t->timestamp('last_error_at')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_ad_accounts', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_connection_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('currency')->nullable();
        $t->string('timezone_name')->nullable();
        $t->unsignedSmallInteger('account_status')->nullable();
        $t->boolean('is_active')->default(false);
        $t->timestamp('last_seen_at')->nullable();
        $t->string('last_error_kind', 24)->nullable();
        $t->text('last_error')->nullable();
        $t->timestamp('last_error_at')->nullable();
        $t->timestamps();
    });
    foreach (['meta_campaigns', 'meta_adsets', 'meta_ads'] as $table) {
        Schema::create($table, function ($t) use ($table) {
            $t->id();
            $t->unsignedBigInteger('meta_ad_account_id');
            $t->string('meta_id');
            $t->string('name')->nullable();
            $t->string('status')->nullable();
            $t->string('effective_status')->nullable();
            if ($table === 'meta_campaigns') {
                $t->unsignedBigInteger('product_id')->nullable();
                $t->unsignedBigInteger('city_id')->nullable();
            } else {
                $t->string('campaign_meta_id');
            }
            if ($table === 'meta_ads') {
                $t->string('adset_meta_id');
            }
            $t->timestamp('missing_since')->nullable();
            $t->timestamps();
        });
    }
    (require database_path('migrations/2026_11_29_100000_create_meta_alerts_table.php'))->up();

    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 2, 'description' => 'Vendedor']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Jose', 'role_id' => 1], ['id' => 2, 'names' => 'Ana', 'role_id' => 2]]);
    DB::table('products')->insert(['id' => 1153, 'title' => 'Comprimax - Chaleco termico', 'showable_name' => 'Comprimax']);
    DB::table('cities')->insert(['id' => 2, 'name' => 'Carabobo']);
    DB::table('meta_connections')->insert(['id' => 1, 'name' => 'BM Meloon', 'status' => 'ok']);
    DB::table('meta_ad_accounts')->insert(['id' => 5, 'meta_connection_id' => 1, 'meta_id' => '777', 'name' => 'Meloon 2', 'account_status' => 1,
        'is_active' => true, 'last_seen_at' => now()]);
    DB::table('meta_campaigns')->insert(['id' => 1, 'meta_ad_account_id' => 5, 'meta_id' => '120001', 'name' => 'COMPRIMAX | CBOBO | CBO',
        'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'product_id' => 1153, 'city_id' => 2]);
    DB::table('meta_adsets')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '120001', 'meta_id' => '230001', 'name' => 'B0148 GORD',
        'status' => 'ACTIVE', 'effective_status' => 'ACTIVE']);
    Notification::fake();
});

/** Un anuncio de la campaña de Carabobo con su estado en Meta. */
function anuncio189(string $id, string $name, string $effective, string $status = 'ACTIVE', string $adset = '230001'): void
{
    DB::table('meta_ads')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '120001', 'adset_meta_id' => $adset, 'meta_id' => $id,
        'name' => $name, 'status' => $status, 'effective_status' => $effective]);
}

/** Una vuelta de lectura: los anuncios de la cuenta y la campanita. */
function leer189(?MetaClient $client = null): void
{
    $alerts = new MetaAlerts();
    $alerts->entities(MetaAdAccount::find(5), $client);
    $alerts->notify();
}

/** Los mensajes que le llegaron al dueño en la campanita. */
function campanita189(): array
{
    $owner = User::find(1);

    return Notification::sent($owner, MetaWorkNotification::class)->map(fn ($n) => $n->toDatabase($owner)['message'])->values()->all();
}

describe('.189: los anuncios, conjuntos y campañas', function () {
    it('un anuncio rechazado abre un aviso con el motivo de Meta y suena una sola vez', function () {
        anuncio189('240001', 'C0100 COMPRIMAX', 'DISAPPROVED');
        $pedidos = [];
        Http::fake(function (Request $request) use (&$pedidos) {
            $pedidos[] = $request->url();

            return Http::response(['240001' => ['id' => '240001', 'ad_review_feedback' => ['global' => [
                'Afirmaciones de salud' => 'El anuncio promete resultados de salud que no se pueden comprobar.']]]]);
        });

        leer189(new MetaClient('token-de-prueba'));
        leer189(new MetaClient('token-de-prueba'));

        $alert = MetaAlert::sole();
        expect($alert->kind)->toBe('ad_rejected')->and($alert->level)->toBe('red')->and($alert->closed_at)->toBeNull()
            ->and($alert->reason)->toBe('Afirmaciones de salud: El anuncio promete resultados de salud que no se pueden comprobar.')
            ->and(campanita189())->toBe(['Meta: 1 anuncio rechazado (C0100 COMPRIMAX).'])
            // El motivo se pidió una sola vez, aparte, solo de ese anuncio
            ->and($pedidos)->toHaveCount(1)->and(urldecode($pedidos[0]))->toContain('ids=240001')->toContain('ad_review_feedback');
        Notification::assertNotSentTo(User::find(2), MetaWorkNotification::class);
    });

    // Fallas viejas 17/12, 3 (dueño: «el Master deja de recibir los avisos de Meta»): llevan a «Análisis de campañas», que es
    // solo del Admin; al Master le salía «403 — No autorizado» al tocarlos
    it('el aviso le llega al Admin, no al Master', function () {
        DB::table('roles')->insert(['id' => 3, 'description' => 'Master']);
        DB::table('users')->insert(['id' => 3, 'names' => 'Master', 'role_id' => 3]);
        anuncio189('240001', 'C0100 COMPRIMAX', 'DISAPPROVED');
        leer189();
        expect(campanita189())->toBe(['Meta: 1 anuncio rechazado (C0100 COMPRIMAX).']);
        Notification::assertNotSentTo(User::find(3), MetaWorkNotification::class);
    });

    it('cuando se arregla, se cierra y la campanita dice «Se arregló»', function () {
        anuncio189('240001', 'C0100 COMPRIMAX', 'DISAPPROVED');
        leer189();
        DB::table('meta_ads')->update(['effective_status' => 'ACTIVE']);
        leer189();

        expect(MetaAlert::sole()->closed_at)->not->toBeNull()
            ->and(campanita189())->toBe(['Meta: 1 anuncio rechazado (C0100 COMPRIMAX).', 'Meta: Se arregló: 1 anuncio rechazado.']);
    });

    it('lo apagado no avisa: el anuncio pausado, el de una campaña apagada o el de un conjunto apagado', function () {
        anuncio189('240001', 'C0100 apagado', 'DISAPPROVED', 'PAUSED');
        DB::table('meta_adsets')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '120001', 'meta_id' => '230002', 'name' => 'B0143',
            'status' => 'PAUSED', 'effective_status' => 'PAUSED']);
        anuncio189('240002', 'C0101 conjunto apagado', 'DISAPPROVED', 'ACTIVE', '230002');
        leer189();
        expect(MetaAlert::count())->toBe(0);

        anuncio189('240003', 'C0102', 'DISAPPROVED');
        DB::table('meta_campaigns')->update(['status' => 'PAUSED', 'effective_status' => 'PAUSED']);
        leer189();
        expect(MetaAlert::count())->toBe(0)->and(campanita189())->toBe([]);
    });

    it('si lo pausas en Meta, el aviso se cierra', function () {
        anuncio189('240001', 'C0100', 'DISAPPROVED');
        leer189();
        DB::table('meta_ads')->update(['status' => 'PAUSED']);
        leer189();

        expect(MetaAlert::sole()->closed_at)->not->toBeNull();
    });

    it('los conjuntos y campañas con problemas avisan en ámbar, cada uno con su enlace al Administrador de anuncios', function () {
        DB::table('meta_adsets')->update(['effective_status' => 'WITH_ISSUES']);
        DB::table('meta_campaigns')->update(['effective_status' => 'WITH_ISSUES']);
        anuncio189('240001', 'C0100', 'WITH_ISSUES');
        leer189();

        expect(MetaAlert::orderBy('id')->pluck('kind')->all())->toBe(['campaign_issues', 'adset_issues', 'ad_issues'])
            ->and(MetaAlert::pluck('level')->unique()->all())->toBe(['amber'])
            ->and(campanita189())->toBe(['Meta: 1 campaña con problemas (COMPRIMAX | CBOBO | CBO); 1 conjunto con problemas (B0148 GORD); 1 anuncio con problemas (C0100).'])
            ->and(AlertRules::link(['kind' => 'adset_issues', 'account_meta_id' => '777', 'target_meta_id' => '230001'])['url'])
            ->toBe('https://adsmanager.facebook.com/adsmanager/manage/adsets?act=777&selected_adset_ids=230001');
    });

    it('lo que espera el pago es un solo aviso de la cuenta', function () {
        anuncio189('240001', 'C0100', 'PENDING_BILLING_INFO');
        anuncio189('240002', 'C0101', 'PENDING_BILLING_INFO');
        leer189();

        $alert = MetaAlert::sole();
        expect($alert->kind)->toBe('billing')->and($alert->fingerprint)->toBe('billing:5')
            ->and(campanita189())->toBe(['Meta: anuncios esperando el pago en «Meloon 2».']);
    });

    it('si Meta no da el motivo, el aviso queda igual (sin motivo) y se vuelve a pedir en la próxima lectura', function () {
        anuncio189('240001', 'C0100', 'DISAPPROVED');
        $vuelta = 0;
        Http::fake(function () use (&$vuelta) {
            return ++$vuelta === 1
                ? Http::response(['error' => ['message' => 'An unknown error occurred', 'code' => 1]], 500)
                : Http::response(['240001' => ['id' => '240001', 'issues_info' => [['error_summary' => 'Falta la página', 'error_message' => 'La página ya no existe.']]]]);
        });
        leer189(new MetaClient('token-de-prueba'));
        expect(MetaAlert::sole()->reason)->toBeNull();

        leer189(new MetaClient('token-de-prueba'));
        expect(MetaAlert::sole()->reason)->toBe('Falta la página: La página ya no existe.');
    });

    it('un problema que vuelve en menos de 24 horas reabre el mismo aviso y no vuelve a sonar', function () {
        anuncio189('240001', 'C0100', 'DISAPPROVED');
        leer189();
        DB::table('meta_ads')->update(['effective_status' => 'ACTIVE']);
        leer189();
        DB::table('meta_ads')->update(['effective_status' => 'DISAPPROVED']);
        leer189();
        DB::table('meta_ads')->update(['effective_status' => 'ACTIVE']);
        leer189();

        expect(MetaAlert::count())->toBe(1)->and(campanita189())->toHaveCount(2);
    });
});

describe('.189: las cuentas publicitarias y el BM', function () {
    it('lee por qué Meta desactivó la cuenta y avisa; si es por el BM, también avisa del BM', function () {
        Http::fake(fn () => Http::response(['data' => [['account_id' => '777', 'name' => 'Meloon 2', 'currency' => 'USD',
            'timezone_name' => 'America/Caracas', 'account_status' => 2, 'disable_reason' => 11]]]));
        (new MetaConnectionService())->discoverAccounts(MetaConnection::find(1), new MetaClient('token-de-prueba'));
        (new MetaAlerts())->notify();

        expect(MetaAdAccount::find(5)->disable_reason)->toBe(11)
            ->and(MetaAlert::orderBy('id')->get(['kind', 'reason'])->toArray())->toBe([
                ['kind' => 'account', 'reason' => 'Está desactivada por las políticas del Business Manager (el BM).'],
                ['kind' => 'bm', 'reason' => 'La cuenta «Meloon 2» está desactivada por las políticas del Business Manager (el BM).'],
            ])
            ->and(campanita189())->toBe(['Meta: la cuenta «Meloon 2» con un problema; tu BM «BM Meloon» puede estar restringido.']);
    });

    it('si Meta no acepta disable_reason, pide los campos de siempre y la cuenta sin pagar avisa igual', function () {
        $pedidos = [];
        Http::fake(function (Request $request) use (&$pedidos) {
            $pedidos[] = $request['fields'];

            return str_contains($request['fields'], 'disable_reason')
                ? Http::response(['error' => ['message' => '(#100) Tried accessing nonexisting field (disable_reason)', 'code' => 100]], 400)
                : Http::response(['data' => [['account_id' => '777', 'name' => 'Meloon 2', 'account_status' => 3]]]);
        });
        (new MetaConnectionService())->discoverAccounts(MetaConnection::find(1), new MetaClient('token-de-prueba'));

        $alert = MetaAlert::sole();
        expect($pedidos)->toHaveCount(2)->and($alert->kind)->toBe('account_billing')->and($alert->reason)->toBe('Está sin pagar.')
            ->and(AlertRules::view(['kind' => 'account_billing', 'level' => 'red', 'name' => 'Meloon 2', 'reason' => $alert->reason,
                'target_meta_id' => '777', 'account_meta_id' => '777', 'account_name' => 'Meloon 2', 'connection_name' => 'BM Meloon'])['title'])
            ->toBe('La cuenta publicitaria «Meloon 2» tiene un problema de pago');
    });

    it('una cuenta que la conexión ya no ve avisa', function () {
        DB::table('meta_ad_accounts')->update(['last_seen_at' => now()->subDay()]);
        Http::fake(fn () => Http::response(['data' => []]));
        (new MetaConnectionService())->discoverAccounts(MetaConnection::find(1), new MetaClient('token-de-prueba'));

        expect(MetaAlert::sole()->kind)->toBe('account_lost');
    });

    it('con 2 cuentas desactivadas sin decir por qué, también avisa del BM; con una sola, no', function () {
        DB::table('meta_ad_accounts')->insert(['id' => 6, 'meta_connection_id' => 1, 'meta_id' => '888', 'name' => 'Meloon 3', 'account_status' => 1,
            'is_active' => true, 'last_seen_at' => now()]);
        DB::table('meta_ad_accounts')->where('id', 5)->update(['account_status' => 2]);
        (new MetaAlerts())->accounts(MetaConnection::find(1));
        expect(MetaAlert::pluck('kind')->all())->toBe(['account']);

        DB::table('meta_ad_accounts')->where('id', 6)->update(['account_status' => 2]);
        (new MetaAlerts())->accounts(MetaConnection::find(1));
        expect(MetaAlert::whereNull('closed_at')->orderBy('id')->pluck('kind')->all())->toBe(['account', 'account', 'bm']);
    });

    it('una cuenta que dejas de sincronizar ya no avisa, y sin campanita', function () {
        DB::table('meta_ad_accounts')->update(['account_status' => 2]);
        $alerts = new MetaAlerts();
        $alerts->accounts(MetaConnection::find(1));
        $alerts->notify();
        DB::table('meta_ad_accounts')->update(['is_active' => false]);
        $alerts->accounts(MetaConnection::find(1));
        $alerts->notify();

        expect(MetaAlert::sole()->closed_at)->not->toBeNull()->and(campanita189())->toHaveCount(1);
    });
});

describe('.189: la conexión con Meta', function () {
    it('con el token caído avisa, y cuando vuelve, se cierra', function () {
        DB::table('meta_connections')->update(['status' => 'error', 'last_error_kind' => 'token', 'last_error' => 'Error validating access token.']);
        $alerts = new MetaAlerts();
        $alerts->connection(MetaConnection::find(1));
        $alerts->notify();
        expect(MetaAlert::sole()->kind)->toBe('token')->and(campanita189())->toBe(['Meta: la conexión «BM Meloon» caída.']);

        DB::table('meta_connections')->update(['status' => 'ok', 'last_error_kind' => null, 'last_error' => null]);
        $alerts->connection(MetaConnection::find(1));
        expect(MetaAlert::sole()->closed_at)->not->toBeNull();
    });

    it('un error que no es del token (un límite de Meta) no avisa', function () {
        DB::table('meta_connections')->update(['status' => 'ok', 'last_error_kind' => 'rate_limit', 'last_error' => 'Se frenó al 80 %.']);
        (new MetaAlerts())->connection(MetaConnection::find(1));

        expect(MetaAlert::count())->toBe(0);
    });
});

describe('.189: lo que ve el dueño', function () {
    it('los abiertos primero (los rojos antes), con dónde, el motivo, qué hacer y el enlace; los arreglados hace más de 48 horas ya no', function () {
        anuncio189('240001', 'C0100', 'WITH_ISSUES');
        anuncio189('240002', 'C0230 GORD', 'DISAPPROVED');
        leer189();
        MetaAlert::create(['fingerprint' => 'ad:9:ad_rejected', 'kind' => 'ad_rejected', 'level' => 'red', 'name' => 'Viejo',
            'opened_at' => now()->subDays(5), 'closed_at' => now()->subDays(3)]);

        $alerts = (new MetaAlertController())->index()->getData(true)['alerts'];

        expect(array_column($alerts, 'kind'))->toBe(['ad_rejected', 'ad_issues'])
            ->and($alerts[0])->toMatchArray(['title' => 'Meta rechazó el anuncio «C0230 GORD»', 'where' => 'Comprimax · Carabobo', 'open' => true,
                'steps' => AlertRules::KINDS['ad_rejected']['steps']])
            ->and($alerts[0]['link'])->toEqual(['label' => 'Abrir en Meta', 'internal' => false,
                'url' => 'https://adsmanager.facebook.com/adsmanager/manage/ads?act=777&selected_ad_ids=240002']);
    });

    it('la migración se deshace y se vuelve a hacer (volver atrás no deja nada a medias)', function () {
        $migration = require database_path('migrations/2026_11_29_100000_create_meta_alerts_table.php');
        $migration->down();
        expect(Schema::hasTable('meta_alerts'))->toBeFalse()->and(Schema::hasColumn('meta_ad_accounts', 'disable_reason'))->toBeFalse();
        $migration->up();
        expect(Schema::hasTable('meta_alerts'))->toBeTrue()->and(Schema::hasColumn('meta_ad_accounts', 'disable_reason'))->toBeTrue();
    });

    it('el motivo de Meta en una línea, de la revisión del anuncio y de sus problemas', function () {
        expect(AlertRules::reason(['ad_review_feedback' => ['global' => ['Afirmaciones de salud' => 'Promete resultados.'],
            'placement_specific' => ['instagram' => ['Contenido para adultos' => 'Muestra el cuerpo.']]],
            'issues_info' => [['error_summary' => 'Falta la página', 'error_message' => 'Falta la página']]]))
            ->toBe('Afirmaciones de salud: Promete resultados. · Contenido para adultos: Muestra el cuerpo. · Falta la página')
            ->and(AlertRules::reason(['id' => '1']))->toBeNull()
            ->and(AlertRules::accountReason(2, 99))->toBe('Está desactivada (motivo 99 de Meta).')
            ->and(AlertRules::account(1))->toBeNull()->and(AlertRules::account(9))->toBe(['account_billing', 'amber']);
    });
});

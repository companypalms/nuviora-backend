<?php

use App\Models\MetaAction;
use App\Models\MetaAnalysis;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Analysis\UrgentList;
use App\Services\Meta\Apply\ChangeGateway;
use App\Services\Meta\Apply\FakeChangeGateway;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Apply\MetaTurnOff;
use App\Services\Meta\Changes\MetaChanges;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\Upload\MetaWriter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

// .191 (dueño, 2026-11-29: "si apruebo, entonces directamente modifica en meta"): Comprimax en Carabobo (campaña 1201) y
// Aragua (campaña 1202). C0230 GORD pierde: sus anuncios prendidos se apagan solos al aprobar.

/** Un Meta simulado con lo que hay ahora de cada cosa, que anota lo que se le pide. */
function metaApagar191(array $o = []): ChangeGateway
{
    return new class($o) implements ChangeGateway {
        public array $calls = [];
        public array $rows;

        public function __construct(public array $o)
        {
            $this->rows = $o['rows'] ?? [];
        }

        public function campaign(string $campaignId): array
        {
            return $this->read($campaignId, '');
        }

        public function campaignBudget(string $campaignId, int $fromCents, int $toCents, bool $floor = false): void
        {
        }

        public function scopes(): ?array
        {
            return $this->o['scopes'] ?? ['ads_read', 'ads_management'];
        }

        public function read(string $objectId, string $fields): array
        {
            $this->calls[] = ['read', $objectId];
            if (in_array($objectId, $this->o['read_fails'] ?? [], true)) {
                throw new MetaApiException(MetaApiException::TIMEOUT, 'Meta no respondió a tiempo.');
            }

            return $this->rows[$objectId] ?? [];
        }

        public function status(string $objectId, string $status): void
        {
            $this->calls[] = ['status', $objectId, $status];
            if (in_array($objectId, $this->o['write_fails'] ?? [], true)) {
                throw new MetaApiException(MetaApiException::META, 'Invalid parameter');
            }
            $this->rows[$objectId]['status'] = $status;
            $this->rows[$objectId]['effective_status'] = $status;
        }

        public function adsetMin(string $adsetId, int $cents): void
        {
            $this->calls[] = ['adsetMin', $adsetId, $cents];
            $this->rows[$adsetId]['daily_min_spend_target'] = (string) $cents;
        }
        public function copyAdset(string $adsetId, string $campaignId): string
        {
            return '';
        }

        public function updateAdset(string $adsetId, array $fields): void
        {
        }

        public function createAd(string $act, string $adsetId, string $name, string $creativeId): string
        {
            return '';
        }

        public function createCampaign(string $act, array $fields): string
        {
            return '';
        }
    };
}

/** Lo que hay en Meta de cada anuncio, ad set y campaña de la prueba. */
function filas191(array $extra = []): array
{
    $ad = fn ($id, $name, $status = 'ACTIVE') => [$id => ['id' => $id, 'name' => $name, 'status' => $status, 'effective_status' => $status]];

    return array_replace($ad('2401', 'C0230 GORD - Carabobo') + $ad('2402', 'C0230 GORD - copia') + $ad('2403', 'C0230 GORD viejo', 'PAUSED')
        + $ad('2404', 'C0230 GORD nuevo') + $ad('2405', 'C0230 GORD - Aragua') + $ad('2406', 'C0100 CERV'),
        ['1201' => ['id' => '1201', 'name' => 'COMPRIMAX | CBOBO | CBO', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'daily_budget' => '3600'],
            '2301' => ['id' => '2301', 'name' => 'B0148 GORD', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'daily_min_spend_target' => '450']], $extra);
}

function aprobarApagar191(ChangeGateway $meta, string $key): MetaAction
{
    return (new MetaTurnOff(fn () => $meta))->approve(MetaAnalysis::find(1), $key, User::find(1));
}

function planApagar191(ChangeGateway $meta, string $key): array
{
    return (new MetaTurnOff(fn () => $meta))->plan(MetaAnalysis::find(1), $key);
}

beforeEach(function () {
    Schema::create('settings', function ($t) {
        $t->id();
        $t->string('key')->unique();
        $t->text('value')->nullable();
        $t->timestamps();
    });
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_connections', function ($t) {
        $t->id();
        $t->string('name');
        $t->text('access_token')->nullable();
        $t->text('app_secret')->nullable();
        $t->json('scopes')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_ad_accounts', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_connection_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('currency')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_campaigns', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_ad_account_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('status')->nullable();
        $t->string('effective_status')->nullable();
        $t->json('meta')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_adsets', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_ad_account_id');
        $t->string('campaign_meta_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('status')->nullable();
        $t->string('effective_status')->nullable();
        $t->json('meta')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_creatives', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id')->nullable();
        $t->string('label')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_ads', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_ad_account_id');
        $t->unsignedBigInteger('meta_adset_id')->nullable();
        $t->string('campaign_meta_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('status')->nullable();
        $t->string('effective_status')->nullable();
        $t->unsignedBigInteger('meta_creative_ref_id')->nullable();
        $t->timestamp('created_time')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_entity_snapshots', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_ad_account_id');
        $t->string('level', 8);
        $t->string('meta_id', 32);
        $t->string('status', 24)->nullable();
        $t->string('effective_status', 32)->nullable();
        $t->decimal('daily_budget', 12, 2)->nullable();
        $t->decimal('lifetime_budget', 12, 2)->nullable();
        $t->decimal('min_spend', 12, 2)->nullable();
        $t->decimal('spend_cap', 12, 2)->nullable();
        $t->string('bid_strategy', 48)->nullable();
        $t->timestamp('recorded_at');
    });
    (require database_path('migrations/2026_10_30_500000_create_meta_analyses_table.php'))->up();
    (require database_path('migrations/2026_11_29_200000_create_meta_actions_table.php'))->up();

    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Jose', 'role_id' => 1]]);
    DB::table('meta_connections')->insert(['id' => 1, 'name' => 'BM Meloon', 'scopes' => json_encode(['ads_read', 'ads_management'])]);
    DB::table('meta_ad_accounts')->insert(['id' => 5, 'meta_connection_id' => 1, 'meta_id' => '777', 'name' => 'Meloon 2', 'currency' => 'USD']);
    DB::table('meta_campaigns')->insert([
        ['id' => 1, 'meta_ad_account_id' => 5, 'meta_id' => '1201', 'name' => 'COMPRIMAX | CBOBO | CBO', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'meta' => null],
        ['id' => 2, 'meta_ad_account_id' => 5, 'meta_id' => '1202', 'name' => 'COMPRIMAX | MCAY | CBO', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'meta' => null],
    ]);
    DB::table('meta_adsets')->insert(['id' => 1, 'meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'meta_id' => '2301', 'name' => 'B0148 GORD',
        'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'meta' => json_encode(['daily_min_spend_target' => '450'])]);
    DB::table('meta_creatives')->insert([['id' => 30, 'product_id' => 1153, 'label' => 'C0230 GORD'], ['id' => 31, 'product_id' => 1153, 'label' => 'C0100 CERV']]);
    $ad = fn ($id, $name, $campaign, $creative, $status = 'ACTIVE', $created = '-3 days') => ['meta_ad_account_id' => 5, 'meta_adset_id' => 1,
        'campaign_meta_id' => $campaign, 'meta_id' => $id, 'name' => $name, 'status' => $status, 'effective_status' => $status,
        'meta_creative_ref_id' => $creative, 'created_time' => now()->modify($created)];
    DB::table('meta_ads')->insert([
        $ad('2401', 'C0230 GORD - Carabobo', '1201', 30), $ad('2402', 'C0230 GORD - copia', '1201', 30),
        $ad('2403', 'C0230 GORD viejo', '1201', 30, 'PAUSED'),
        $ad('2404', 'C0230 GORD nuevo', '1201', 30, 'ACTIVE', '-10 minutes'), // entró después del análisis: no se toca
        $ad('2405', 'C0230 GORD - Aragua', '1202', 30), $ad('2406', 'C0100 CERV', '1201', 31),
    ]);
    $m = fn (string $key, string $kind, array $off) => ['key' => $key, 'kind' => $kind, 'where' => 'Comprimax · Carabobo', 'title' => $kind, 'turn_off' => $off];
    DB::table('meta_analyses')->insert(['id' => 1, 'date' => now(config('app.timezone'))->toDateString(), 'version' => 1, 'status' => 'ok', 'facts' => '[]',
        'urgent' => json_encode([
            $m('1153:stop:carabobo', 'stop_creatives', ['type' => 'creatives', 'product_id' => 1153, 'campaigns' => ['1201'], 'labels' => ['C0230 GORD']]),
            $m('1153:stop:todas', 'stop_creatives', ['type' => 'creatives', 'product_id' => 1153, 'campaigns' => ['1201', '1202'], 'labels' => ['C0230 GORD']]),
            $m('1153:1201:intervene', 'intervene', ['type' => 'ads', 'campaign' => '1201', 'ads' => ['2406']]),
            $m('1153:1201:pause_city', 'pause_city', ['type' => 'campaign', 'campaign' => '1201']),
            $m('1153:1201:min_spend', 'min_spend', ['type' => 'min_spend', 'campaign' => '1201', 'adsets' => ['2301']]),
        ]), 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
    MetaApply::setOn(true);
    Notification::fake();
});

describe('.191: Aprobar y apagar en Meta', function () {
    it('"Apaga C0230 en Carabobo": apaga sus anuncios prendidos de esa campaña (no el ya apagado ni el que entró después) y marca la misión', function () {
        // Si lo apagaste a mano después de la última lectura, se salta
        $filas = filas191();
        $filas['2402']['status'] = 'PAUSED';
        $antes = planApagar191(metaApagar191(['rows' => $filas]), '1153:stop:carabobo');
        expect(array_column($antes['targets'], 'todo'))->toBe([true, false])->and($antes['targets'][1]['note'])->toBe('Ya está apagado');

        $meta = metaApagar191(['rows' => filas191()]);
        $plan = planApagar191($meta, '1153:stop:carabobo');
        expect(array_column($plan['targets'], 'id'))->toBe(['2401', '2402'])
            ->and(array_column($plan['targets'], 'todo'))->toBe([true, true])->and($plan['ready'])->toBeTrue();

        $action = aprobarApagar191($meta, '1153:stop:carabobo');

        expect($action->status)->toBe('done')->and($action->kind)->toBe('ads_off')
            ->and(array_values(array_filter($meta->calls, fn ($c) => $c[0] === 'status')))->toBe([['status', '2401', 'PAUSED'], ['status', '2402', 'PAUSED']])
            ->and(MetaApply::present($action)['text'])->toBe('Hecho en Meta por el sistema: se apagaron 2 anuncios.')
            ->and(MetaAnalysis::find(1)->marks['1153:stop:carabobo'])->toMatchArray(['status' => 'done', 'by' => 'El sistema'])
            ->and(DB::table('meta_ads')->whereIn('meta_id', ['2401', '2402'])->pluck('status')->unique()->all())->toBe(['PAUSED'])
            ->and(DB::table('meta_ads')->where('meta_id', '2404')->value('status'))->toBe('ACTIVE')
            ->and(DB::table('meta_entity_snapshots')->where('level', 'ad')->pluck('meta_id')->all())->toBe(['2401', '2402']);
        Notification::assertSentTo(User::find(1), MetaWorkNotification::class,
            fn ($n) => $n->toDatabase(User::find(1))['message'] === 'Comprimax · Carabobo: Hecho en Meta por el sistema: se apagaron 2 anuncios.');
    });

    it('"en todas las campañas": también en las otras ciudades', function () {
        $meta = metaApagar191(['rows' => filas191()]);
        aprobarApagar191($meta, '1153:stop:todas');

        expect(array_column(array_values(array_filter($meta->calls, fn ($c) => $c[0] === 'status')), 1))->toBe(['2405', '2401', '2402']);
    });

    it('podar al intervenir apaga los anuncios de la lista, pero la misión no se marca sola (falta lanzar el batch)', function () {
        $action = aprobarApagar191(metaApagar191(['rows' => filas191()]), '1153:1201:intervene');

        expect($action->status)->toBe('done')->and(MetaAnalysis::find(1)->marks)->toBeNull();
    });

    it('"Pausa la campaña": la pausa y marca la misión', function () {
        $meta = metaApagar191(['rows' => filas191()]);
        $action = aprobarApagar191($meta, '1153:1201:pause_city');

        expect($action->kind)->toBe('campaign_off')->and(MetaApply::present($action)['text'])->toBe('Hecho en Meta por el sistema: la campaña quedó pausada.')
            ->and(DB::table('meta_campaigns')->where('meta_id', '1201')->value('status'))->toBe('PAUSED')
            ->and(MetaAnalysis::find(1)->marks['1153:1201:pause_city']['status'])->toBe('done');
    });

    it('"Quita el gasto mínimo": lo pone en 0, que es como Meta lo quita', function () {
        $meta = metaApagar191(['rows' => filas191()]);
        $plan = planApagar191($meta, '1153:1201:min_spend');
        $action = aprobarApagar191($meta, '1153:1201:min_spend');

        expect($plan['targets'][0]['min'])->toBe(4.5)
            ->and(array_values(array_filter($meta->calls, fn ($c) => $c[0] === 'adsetMin')))->toBe([['adsetMin', '2301', 0]])
            ->and(MetaApply::present($action)['text'])->toBe('Hecho en Meta por el sistema: se quitó el gasto mínimo de 1 conjunto.')
            ->and(json_decode(DB::table('meta_adsets')->value('meta'), true)['daily_min_spend_target'])->toBe('0');
    });

    it('si uno falla, queda "se hizo en 1 de 2" y al volver a intentar sigue con lo que falta', function () {
        $action = aprobarApagar191(metaApagar191(['rows' => filas191(), 'write_fails' => ['2402']]), '1153:stop:carabobo');
        expect($action->status)->toBe('partial')
            ->and(MetaApply::present($action))->toMatchArray(['can_retry' => true,
                'text' => 'Se hizo en 1 de 2: falta C0230 GORD - copia (Invalid parameter). Puedes volver a intentarlo con lo que falta.'])
            ->and(MetaAnalysis::find(1)->marks)->toBeNull();

        $meta = metaApagar191(['rows' => filas191(['2401' => ['id' => '2401', 'name' => 'C0230 GORD - Carabobo', 'status' => 'PAUSED']])]);
        $again = aprobarApagar191($meta, '1153:stop:carabobo');
        expect($again->status)->toBe('done')->and(MetaAction::count())->toBe(1)
            ->and(array_column(array_values(array_filter($meta->calls, fn ($c) => $c[0] === 'status')), 1))->toBe(['2402']);
    });
});

describe('.191: lo que se revisa antes', function () {
    it('si en Meta ya no queda nada prendido, no hay nada que aprobar', function () {
        $filas = filas191();
        $filas['2401']['status'] = 'PAUSED';
        $filas['2402']['status'] = 'PAUSED';

        expect(planApagar191(metaApagar191(['rows' => $filas]), '1153:stop:carabobo')['problems'])
            ->toBe(['En Meta no queda nada prendido de esto: ya está hecho. Márcala como hecha.']);
    });

    it('si no se puede leer algo en Meta, no se apaga nada', function () {
        expect(planApagar191(metaApagar191(['rows' => filas191(), 'read_fails' => ['2402']]), '1153:stop:carabobo')['problems'])
            ->toBe(['No se pudo leer en Meta «C0230 GORD - copia»: Meta no respondió a tiempo.. Vuelve a intentarlo en unos minutos.']);
    });

    it('con una conexión que solo lee o el interruptor apagado, no', function () {
        expect(planApagar191(metaApagar191(['rows' => filas191(), 'scopes' => ['ads_read']]), '1153:1201:pause_city')['problems'])
            ->toBe(['La conexión de esta cuenta solo lee: le falta el permiso ads_management (GUIA-PERMISO-META.md).']);
        MetaApply::setOn(false);
        expect(planApagar191(metaApagar191(['rows' => filas191()]), '1153:1201:pause_city')['problems'])
            ->toBe(['El interruptor «Cambiar en Meta» está apagado (Integraciones › Meta Ads › Conexiones).']);
    });

    it('una misión se aprueba una vez; una que no apaga nada, no', function () {
        $meta = metaApagar191(['rows' => filas191()]);
        aprobarApagar191($meta, '1153:1201:pause_city');

        expect(fn () => aprobarApagar191($meta, '1153:1201:pause_city'))->toThrow(ValidationException::class)
            ->and(MetaTurnOff::handles(MetaAnalysis::find(1), '1153:1201:pause_city'))->toBeTrue()
            ->and(MetaTurnOff::handles(MetaAnalysis::find(1), 'otra'))->toBeFalse();
    });
});

describe('.191: lo que escribe en Meta y el resto', function () {
    it('el escritor solo prende o apaga, con su número, y manda solo status', function () {
        config(['services.meta.graph_version' => 'v26.0']);
        $enviado = [];
        Http::fake(function (Request $r) use (&$enviado) {
            $enviado[] = [$r->url(), $r->data()];

            return Http::response(['success' => true]);
        });
        $w = new MetaWriter('EAAtokenFalso191');
        $w->status('2401', 'PAUSED');

        expect($enviado)->toBe([['https://graph.facebook.com/v26.0/2401', ['status' => 'PAUSED']]])
            ->and(fn () => $w->status('2401', 'DELETED'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $w->status('act_777', 'PAUSED'))->toThrow(InvalidArgumentException::class);
    });

    it('el Meta simulado de esta PC apaga y quita el mínimo en la memoria', function () {
        $fake = new FakeChangeGateway();
        $fake->status('2401', 'PAUSED');
        $fake->adsetMin('2301', 0);

        expect($fake->read('2401', '')['status'])->toBe('PAUSED')->and($fake->read('2301', '')['daily_min_spend_target'])->toBe('0')
            ->and(fn () => $fake->status('2401', 'ARCHIVED'))->toThrow(InvalidArgumentException::class);
    });

    it('cada misión dice qué se apaga solo: la campaña al pausar, los anuncios al podar; mantener, nada', function () {
        $turnOff = fn (string $kind, ?array $n, bool $skip = false) => (fn () => self::turnOff($kind, '1201', $n, $skip))->call(new UrgentList());
        $poda = ['prune_ads' => [['id' => '2406', 'name' => 'C0100 CERV'], ['id' => '2401', 'name' => 'C0230 GORD']]];

        expect($turnOff('pause_city', null))->toBe(['type' => 'campaign', 'campaign' => '1201'])
            ->and($turnOff('product_off', null))->toBe(['type' => 'campaign', 'campaign' => '1201'])
            ->and($turnOff('intervene', $poda))->toBe(['type' => 'ads', 'campaign' => '1201', 'ads' => ['2406', '2401']])
            ->and($turnOff('hold_prune', $poda, true))->toBeNull()
            ->and($turnOff('hold', $poda))->toBeNull()->and($turnOff('scale', null))->toBeNull();
    });

    it('el Historial de cambios sabe que lo apagó el sistema', function () {
        aprobarApagar191(metaApagar191(['rows' => filas191()]), '1153:stop:carabobo');
        $by = (fn () => self::bySystem(['1201']))->call(new MetaChanges());

        expect($by)->toBe(['1201|' . now(config('app.timezone'))->toDateString() => ['ads_off' => 'Jose']]);
    });
});

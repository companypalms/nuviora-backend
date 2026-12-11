<?php

use App\Models\MetaAction;
use App\Models\MetaAnalysis;
use App\Models\User;
use App\Services\Meta\Analysis\UrgentList;
use App\Services\Meta\Apply\ChangeGateway;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Apply\MetaCreate;
use App\Services\Meta\MetaApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

// .192 (dueño, 2026-11-29: "si apruebo, entonces directamente modifica en meta… revivir anuncio"): Comprimax. C0103 GORD fue
// ganador en Carabobo (campaña 1201) y descansa; B0148 GORD gana en Aragua (campaña 1202, misma cuenta) y se duplica en Carabobo.

/** Un Meta simulado que anota lo que se crea. */
function metaCrear192(array $o = []): ChangeGateway
{
    return new class($o) implements ChangeGateway {
        public array $calls = [];
        public array $rows;
        private int $n = 0;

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
            return ['ads_read', 'ads_management'];
        }

        public function read(string $objectId, string $fields): array
        {
            return $this->rows[$objectId] ?? [];
        }

        public function status(string $objectId, string $status): void
        {
        }

        public function adsetMin(string $adsetId, int $cents): void
        {
        }

        public function copyAdset(string $adsetId, string $campaignId): string
        {
            $id = '9' . ++$this->n;
            $this->calls[] = ['copyAdset', $adsetId, $campaignId];
            $this->rows[$id] = ['id' => $id, 'status' => 'PAUSED'];

            return $id;
        }

        public function updateAdset(string $adsetId, array $fields): void
        {
            $this->calls[] = ['updateAdset', $adsetId, $fields];
            $this->rows[$adsetId] = array_merge($this->rows[$adsetId] ?? [], $fields);
        }

        public function createAd(string $act, string $adsetId, string $name, string $creativeId): string
        {
            if (($this->o['ad_fails'] ?? false)) {
                throw new MetaApiException(MetaApiException::META, 'Invalid parameter');
            }
            $id = '8' . ++$this->n;
            $this->calls[] = ['createAd', $act, $adsetId, $name, $creativeId];
            $this->rows[$id] = ['id' => $id, 'name' => $name, 'status' => 'ACTIVE'];

            return $id;
        }

        public function createCampaign(string $act, array $fields): string
        {
            return '';
        }
    };
}

function filas192(array $extra = []): array
{
    return array_replace([
        '2410' => ['id' => '2410', 'name' => 'C0103 GORD', 'status' => 'PAUSED', 'adset_id' => '2310', 'creative' => ['id' => '5510']],
        '2310' => ['id' => '2310', 'name' => 'B0103 GORD', 'status' => 'PAUSED'],
        '2311' => ['id' => '2311', 'name' => 'B0150 POSP', 'status' => 'ACTIVE'],
    ], $extra);
}

function crear192(ChangeGateway $meta, string $key): MetaAction
{
    return (new MetaCreate(fn () => $meta))->approve(MetaAnalysis::find(1), $key, User::find(1));
}

function planCrear192(ChangeGateway $meta, string $key): array
{
    return (new MetaCreate(fn () => $meta))->plan(MetaAnalysis::find(1), $key);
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
        $t->timestamps();
    });
    Schema::create('meta_campaigns', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_ad_account_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('status')->nullable();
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
        $t->timestamp('created_time')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_ads', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_ad_account_id');
        $t->string('campaign_meta_id');
        $t->string('adset_meta_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('status')->nullable();
        $t->string('meta_creative_id')->nullable();
        $t->timestamp('created_time')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->timestamps();
    });
    (require database_path('migrations/2026_10_30_500000_create_meta_analyses_table.php'))->up();
    (require database_path('migrations/2026_11_29_200000_create_meta_actions_table.php'))->up();

    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Jose', 'role_id' => 1]]);
    DB::table('meta_connections')->insert(['id' => 1, 'name' => 'BM Meloon', 'scopes' => json_encode(['ads_read', 'ads_management'])]);
    DB::table('meta_ad_accounts')->insert([['id' => 5, 'meta_connection_id' => 1, 'meta_id' => '777', 'name' => 'Meloon 2'],
        ['id' => 6, 'meta_connection_id' => 1, 'meta_id' => '888', 'name' => 'Meloon 3']]);
    DB::table('meta_campaigns')->insert([['id' => 1, 'meta_ad_account_id' => 5, 'meta_id' => '1201', 'name' => 'COMPRIMAX | CBOBO | CBO', 'status' => 'ACTIVE'],
        ['id' => 2, 'meta_ad_account_id' => 5, 'meta_id' => '1202', 'name' => 'COMPRIMAX | MCAY | CBO', 'status' => 'ACTIVE']]);
    DB::table('meta_adsets')->insert([
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'meta_id' => '2310', 'name' => 'B0103 GORD', 'status' => 'PAUSED', 'created_time' => now()->subDays(40)],
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'meta_id' => '2311', 'name' => 'B0150 POSP', 'status' => 'ACTIVE', 'created_time' => now()->subDays(3)],
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1202', 'meta_id' => '2320', 'name' => 'B0148 GORD', 'status' => 'ACTIVE', 'created_time' => now()->subDays(6)],
    ]);
    DB::table('meta_ads')->insert([
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'adset_meta_id' => '2310', 'meta_id' => '2410', 'name' => 'C0103 GORD', 'status' => 'PAUSED', 'meta_creative_id' => '5510', 'created_time' => now()->subDays(40)],
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1202', 'adset_meta_id' => '2320', 'meta_id' => '2421', 'name' => 'C0461 GORD', 'status' => 'ACTIVE', 'meta_creative_id' => '5561', 'created_time' => now()->subDays(6)],
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1202', 'adset_meta_id' => '2320', 'meta_id' => '2422', 'name' => 'C0462 GORD', 'status' => 'ACTIVE', 'meta_creative_id' => '5562', 'created_time' => now()->subDays(6)],
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1202', 'adset_meta_id' => '2320', 'meta_id' => '2423', 'name' => 'C0463 GORD', 'status' => 'PAUSED', 'meta_creative_id' => '5563', 'created_time' => now()->subDays(6)],
    ]);
    DB::table('meta_analyses')->insert(['id' => 1, 'date' => now(config('app.timezone'))->toDateString(), 'version' => 1, 'status' => 'ok', 'facts' => '[]',
        'urgent' => json_encode([
            ['key' => '1153:1201:c103:revive', 'kind' => 'revive', 'where' => 'Comprimax · Carabobo', 'title' => 'Revive C0103 GORD',
                'revive_ad' => ['campaign' => '1201', 'ad' => '2410', 'adset' => '2310', 'where' => 'same', 'label' => 'C0103 GORD']],
            ['key' => '1153:1201:few_batches', 'kind' => 'few_batches', 'where' => 'Comprimax · Carabobo', 'title' => 'Lanza 1 batch más: B0148',
                'duplicate' => [['code' => 'B0148', 'adset' => '2320', 'name' => 'B0148 GORD', 'from' => '1202', 'campaign' => '1201', 'min' => 4.5]]],
        ]), 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
    MetaApply::setOn(true);
    Notification::fake();
});

describe('.192: revivir', function () {
    it('en su mismo conjunto (ahí no queda nada prendido): un anuncio nuevo con el mismo creativo, y prende el conjunto', function () {
        $meta = metaCrear192(['rows' => filas192()]);
        $plan = planCrear192($meta, '1153:1201:c103:revive#create');
        expect($plan['ready'])->toBeTrue()->and($plan['steps'][0])->toContain('en su mismo conjunto «B0103 GORD», con el mismo post');

        $action = crear192($meta, '1153:1201:c103:revive#create');

        expect($action->status)->toBe('done')->and($action->kind)->toBe('revive')->and($action->mission_key)->toBe('1153:1201:c103:revive#create')
            ->and($meta->calls)->toBe([['createAd', 'act_777', '2310', 'C0103 GORD - Copia', '5510'], ['updateAdset', '2310', ['status' => 'ACTIVE']]])
            ->and(MetaApply::present($action)['text'])->toBe('Hecho en Meta por el sistema: se revivió «C0103 GORD - Copia» con su mismo post, prendido.')
            ->and(MetaAnalysis::find(1)->marks['1153:1201:c103:revive'])->toMatchArray(['status' => 'done', 'by' => 'El sistema']);
    });

    it('si en su conjunto hay otro anuncio prendido, va en una copia del conjunto', function () {
        DB::table('meta_ads')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'adset_meta_id' => '2310', 'meta_id' => '2411',
            'name' => 'C0104 GORD', 'status' => 'ACTIVE', 'meta_creative_id' => '5511']);
        $meta = metaCrear192(['rows' => filas192()]);
        crear192($meta, '1153:1201:c103:revive#create');

        expect($meta->calls)->toBe([['copyAdset', '2310', '1201'], ['updateAdset', '91', ['name' => 'B0103 GORD - Copia']],
            ['createAd', 'act_777', '91', 'C0103 GORD - Copia', '5510'], ['updateAdset', '91', ['status' => 'ACTIVE']]]);
    });

    it('si ya está prendido o ya se revivió hoy, no', function () {
        expect(planCrear192(metaCrear192(['rows' => filas192(['2410' => ['id' => '2410', 'name' => 'C0103 GORD', 'status' => 'ACTIVE', 'creative' => ['id' => '5510']]])]),
            '1153:1201:c103:revive#create')['problems'])->toBe(['El anuncio ya está prendido: no hace falta revivirlo.']);

        DB::table('meta_ads')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'adset_meta_id' => '2310', 'meta_id' => '2499',
            'name' => 'C0103 GORD - Copia', 'status' => 'ACTIVE', 'created_time' => now()->subMinutes(5)]);
        expect(planCrear192(metaCrear192(['rows' => filas192()]), '1153:1201:c103:revive#create')['problems'])
            ->toContain('Ya se revivió hoy (está «C0103 GORD - Copia»).');
    });
});

describe('.192: duplicar de otra ciudad', function () {
    it('copia un conjunto de esta campaña (su ubicación), le pone el nombre y el mínimo, y crea los anuncios prendidos de allá con sus mismos posts', function () {
        $meta = metaCrear192(['rows' => filas192()]);
        $plan = planCrear192($meta, '1153:1201:few_batches#create');
        expect($plan['ready'])->toBeTrue()->and($plan['steps'][0])->toContain('«B0150 POSP»');

        $action = crear192($meta, '1153:1201:few_batches#create');

        expect($action->status)->toBe('done')->and($action->kind)->toBe('duplicate')
            ->and($meta->calls)->toBe([
                ['copyAdset', '2311', '1201'],
                ['updateAdset', '91', ['name' => 'B0148 GORD', 'daily_min_spend_target' => 450]],
                ['createAd', 'act_777', '91', 'C0461 GORD', '5561'],
                ['createAd', 'act_777', '91', 'C0462 GORD', '5562'],
                ['updateAdset', '91', ['status' => 'ACTIVE']],
            ])
            ->and(MetaApply::present($action)['text'])->toBe('Hecho en Meta por el sistema: se duplicó «B0148 GORD» con 2 anuncios, prendido.')
            // Una misión de lanzar puede tener más cosas: esa la marcas tú
            ->and(MetaAnalysis::find(1)->marks)->toBeNull();
    });

    it('de otra cuenta publicitaria, no (sus creativos no se pueden usar); y si ya está en la campaña, tampoco', function () {
        DB::table('meta_adsets')->where('meta_id', '2320')->update(['meta_ad_account_id' => 6]);
        expect(planCrear192(metaCrear192(['rows' => filas192()]), '1153:1201:few_batches#create')['problems'])
            ->toBe(['El batch de la otra ciudad está en otra cuenta publicitaria: sus creativos no se pueden usar aquí. Súbelo desde la banca o hazlo a mano.']);

        DB::table('meta_adsets')->where('meta_id', '2320')->update(['meta_ad_account_id' => 5]);
        DB::table('meta_adsets')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'meta_id' => '2330', 'name' => 'B0148 GORD - Copia', 'status' => 'PAUSED']);
        expect(planCrear192(metaCrear192(['rows' => filas192()]), '1153:1201:few_batches#create')['problems'])->toBe(['B0148 ya está en esta campaña.']);
    });

    it('si falla un anuncio, lo creado queda apagado, lo dice, y no se reintenta solo', function () {
        $action = crear192(metaCrear192(['rows' => filas192(), 'ad_fails' => true]), '1153:1201:few_batches#create');

        expect($action->status)->toBe('failed')
            ->and(MetaApply::present($action))->toMatchArray(['can_retry' => false,
                'text' => 'No se pudo: Invalid parameter Lo que alcanzó a crearse quedó apagado: revísalo en el Administrador de anuncios.'])
            ->and(fn () => crear192(metaCrear192(['rows' => filas192()]), '1153:1201:few_batches#create'))->toThrow(ValidationException::class);
    });
});

describe('.192: el resto', function () {
    it('qué misiones crean algo', function () {
        expect(MetaCreate::handles(MetaAnalysis::find(1), '1153:1201:few_batches#create'))->toBeTrue()
            ->and(MetaCreate::handles(MetaAnalysis::find(1), '1153:1201:c103:revive'))->toBeTrue()
            ->and(MetaCreate::base('1153:1201:few_batches#create'))->toBe('1153:1201:few_batches');
    });

    it('las misiones de lanzar dicen qué batches de otra ciudad se pueden duplicar solos (los de la banca van por «Aprobar y subir»)', function () {
        $launch = [['code' => 'B0148', 'how' => 'copy', 'adset' => 'B0148 GORD', 'adset_id' => '2320', 'from_campaign' => '1202'],
            ['code' => 'B0150', 'how' => 'bank'], ['code' => 'B0140', 'how' => 'copy', 'adset' => 'B0140 X']];

        expect(UrgentList::duplicates($launch, '1201', [4.5, 'CPA']))
            ->toBe([['code' => 'B0148', 'adset' => '2320', 'name' => 'B0148 GORD', 'from' => '1202', 'campaign' => '1201', 'min' => 4.5]])
            ->and(UrgentList::duplicates($launch, '', null))->toBe([]);
    });
});

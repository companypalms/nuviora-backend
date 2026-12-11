<?php

use App\Jobs\RunMetaUpload;
use App\Models\CreativeBatch;
use App\Models\MetaAction;
use App\Models\MetaAnalysis;
use App\Models\MetaCampaign;
use App\Models\MetaUpload;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Analysis\UrgentList;
use App\Services\Meta\Apply\AdTextWriter;
use App\Services\Meta\Apply\ChangeGateway;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Apply\MetaNewCampaigns;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\Naming;
use App\Services\Meta\Upload\MetaUploader;
use App\Services\Meta\Upload\MetaUploads;
use App\Services\Meta\Upload\UploadGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

// .193 (dueño, 2026-11-29: "si apruebo, entonces directamente modifica en meta… montar batch, montar campaña"): Termafit es
// nuevo; su testeo (B0123 FASP con 2 videos y B0124 POSP con 1) está en la banca. Se monta en Caracas y en Carabobo, donde
// Comprimax ya corre en la cuenta Meloon 2 (de ahí salen la ubicación, el píxel, la página y el Instagram).

/** Un Meta simulado que anota las campañas que se crean. */
function metaCampanas193(array $o = []): ChangeGateway
{
    return new class($o) implements ChangeGateway {
        public array $calls = [];
        private int $n = 0;

        public function __construct(public array $o)
        {
        }

        public function campaign(string $campaignId): array
        {
            return [];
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
            return [];
        }

        public function status(string $objectId, string $status): void
        {
        }

        public function adsetMin(string $adsetId, int $cents): void
        {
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
            if (($this->o['fail'] ?? null) === $fields['name']) {
                throw new MetaApiException(MetaApiException::META, 'Invalid parameter');
            }
            $this->calls[] = [$act, $fields];

            return (string) (5000 + ($this->o['offset'] ?? 0) + ++$this->n);
        }
    };
}

/** El Meta simulado de las subidas (.155), para ver dónde caen los batches. */
function metaSubir193(): UploadGateway
{
    return new class implements UploadGateway {
        public array $calls = [];
        private int $n = 0;

        public function creativeStory(string $creativeId): array
        {
            return ['object_story_spec' => ['page_id' => '111', 'instagram_user_id' => '222']];
        }

        public function videoFromUrl(string $act, string $url, string $name): string
        {
            return 'v' . ++$this->n;
        }

        public function videoFromFile(string $act, string $bytes, string $fileName, string $name): string
        {
            return 'v' . ++$this->n;
        }

        public function videoState(string $videoId): array
        {
            return ['state' => 'ready', 'note' => null];
        }

        public function videoThumbnail(string $videoId): ?string
        {
            return null;
        }

        public function image(string $act, string $bytes, string $name): string
        {
            return 'h' . ++$this->n;
        }

        public function adsetsNamed(string $campaignId, string $name): array
        {
            return [];
        }

        public function copyAdset(string $adsetId, string $campaignId): string
        {
            $this->calls[] = ['copyAdset', $adsetId, $campaignId];

            return 'as' . ++$this->n;
        }

        public function updateAdset(string $adsetId, array $fields): void
        {
            $this->calls[] = ['updateAdset', $adsetId, $fields];
        }

        public function creative(string $act, array $spec): string
        {
            $this->calls[] = ['creative', $spec['name'], $spec['object_story_spec']['video_data']['message'] ?? null, $spec['url_tags'] ?? null];

            return 'cr' . ++$this->n;
        }

        public function ad(string $act, array $fields): string
        {
            return 'ad' . ++$this->n;
        }
    };
}

function montar193(ChangeGateway $meta, array $input = []): MetaAction
{
    return (new MetaNewCampaigns(fn () => $meta))->approve(MetaAnalysis::find(1), '7:test:1#campaigns', User::find(1), $input + textos193());
}

function planMontar193(ChangeGateway $meta, array $input = []): array
{
    return (new MetaNewCampaigns(fn () => $meta))->plan(MetaAnalysis::find(1), '7:test:1#campaigns', $input);
}

function textos193(): array
{
    return ['title' => 'Rebaja la barriga ya', 'body' => '¿Cansada de la barriga? Termafit te hace sudar donde lo necesitas.', 'link' => 'https://meloon.com/products/termafit'];
}

function misiones193(array $extra = []): array
{
    return [['key' => '7:test:1', 'kind' => 'launch_test', 'where' => 'Termafit', 'title' => 'Lanza el testeo de Termafit: B0123 y B0124', 'upload' => [],
        'new_campaigns' => $extra + ['product_id' => 7, 'product' => 'Termafit', 'cities' => ['Distrito Capital', 'Carabobo'],
            'date' => now(config('app.timezone'))->toDateString(), 'min' => 4.5, 'mult' => 1.5, 'budget' => 13.5, 'batches' => ['B0123', 'B0124'],
            'linked' => true, 'landing_pending' => false]]];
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
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('creative_batches', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->unsignedInteger('number')->nullable();
        $t->string('status');
        $t->string('angle_code')->nullable();
        $t->string('format')->nullable();
        $t->unsignedBigInteger('reference_creative_id')->nullable();
        $t->unsignedBigInteger('learning_city_id')->nullable();
        $t->timestamp('testing_at')->nullable();
        $t->timestamp('status_at')->nullable();
        $t->unsignedBigInteger('status_by')->nullable();
        $t->timestamps();
    });
    Schema::create('creative_batch_pieces', function ($t) {
        $t->id();
        $t->unsignedBigInteger('creative_batch_id');
        $t->unsignedInteger('number')->nullable();
        $t->unsignedInteger('position')->default(0);
        $t->string('format')->nullable();
        $t->string('hook')->nullable();
        $t->string('link', 1000)->nullable();
        $t->unsignedBigInteger('file_id')->nullable();
        $t->timestamps();
    });
    Schema::create('stored_files', function ($t) {
        $t->id();
        $t->string('driver');
        $t->string('path');
        $t->string('name');
        $t->string('mime');
        $t->unsignedBigInteger('size')->default(0);
        $t->string('status')->default('ready');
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
        $t->unsignedBigInteger('meta_connection_id')->nullable();
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('currency')->nullable();
        $t->unsignedSmallInteger('account_status')->nullable();
        $t->boolean('is_active')->default(true);
        $t->timestamps();
    });
    Schema::create('meta_campaigns', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_ad_account_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('status')->nullable();
        $t->string('effective_status')->nullable();
        $t->string('objective')->nullable();
        $t->unsignedBigInteger('product_id')->nullable();
        $t->unsignedBigInteger('city_id')->nullable();
        $t->unsignedBigInteger('classified_by')->nullable();
        $t->timestamp('classified_at')->nullable();
        $t->timestamp('created_time')->nullable();
        $t->string('last_known_state')->nullable();
        $t->timestamp('last_seen_at')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->json('meta')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_adsets', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_ad_account_id');
        $t->string('campaign_meta_id');
        $t->string('meta_id');
        $t->string('name')->nullable();
        $t->string('effective_status')->nullable();
        $t->string('optimization_goal')->nullable();
        $t->timestamp('created_time')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_ads', function ($t) {
        $t->id();
        $t->string('adset_meta_id');
        $t->string('meta_id');
        $t->string('meta_creative_id')->nullable();
        $t->text('url_tags')->nullable();
        $t->timestamp('created_time')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_uploads', function ($t) {
        $t->id();
        $t->unsignedBigInteger('creative_batch_id');
        $t->string('campaign_meta_id', 32);
        $t->unsignedBigInteger('meta_ad_account_id')->nullable();
        $t->unsignedBigInteger('meta_analysis_id')->nullable();
        $t->string('mission_key', 120)->nullable();
        $t->string('status', 12)->default('queued');
        $t->string('step', 16)->nullable();
        $t->boolean('paused')->default(false);
        $t->json('plan');
        $t->json('created')->nullable();
        $t->text('error')->nullable();
        $t->unsignedSmallInteger('attempts')->default(0);
        $t->unsignedBigInteger('requested_by')->nullable();
        $t->timestamp('started_at')->nullable();
        $t->timestamp('waiting_since')->nullable();
        $t->timestamp('finished_at')->nullable();
        $t->timestamps();
        $t->unique(['creative_batch_id', 'campaign_meta_id']);
    });
    (require database_path('migrations/2026_10_30_500000_create_meta_analyses_table.php'))->up();
    (require database_path('migrations/2026_11_29_200000_create_meta_actions_table.php'))->up();
    (require database_path('migrations/2026_10_30_900000_create_landings_tables.php'))->up();
    (require database_path('migrations/2026_11_01_120000_create_product_profiles_tables.php'))->up();

    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Jose', 'role_id' => 1]]);
    DB::table('products')->insert([['id' => 7, 'title' => 'Termafit faja térmica', 'showable_name' => 'Termafit'], ['id' => 8, 'title' => 'Comprimax', 'showable_name' => 'Comprimax']]);
    DB::table('cities')->insert([['id' => 3, 'name' => 'Distrito Capital'], ['id' => 4, 'name' => 'Carabobo']]);
    DB::table('meta_connections')->insert(['id' => 1, 'name' => 'BM Meloon', 'scopes' => json_encode(['ads_read', 'ads_management'])]);
    DB::table('meta_ad_accounts')->insert([['id' => 5, 'meta_connection_id' => 1, 'meta_id' => '777', 'name' => 'Meloon 2', 'currency' => 'USD', 'account_status' => 1],
        ['id' => 6, 'meta_connection_id' => 1, 'meta_id' => '888', 'name' => 'Meloon 3', 'currency' => 'USD', 'account_status' => 1]]);
    $cbo = json_encode(['daily_budget' => '6000', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP']);
    DB::table('meta_campaigns')->insert([
        ['meta_ad_account_id' => 5, 'meta_id' => '1201', 'name' => 'COMPRIMAX | CCS | CBO', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'objective' => 'OUTCOME_SALES', 'product_id' => 8, 'city_id' => 3, 'meta' => $cbo],
        ['meta_ad_account_id' => 5, 'meta_id' => '1202', 'name' => 'COMPRIMAX | CBOBO | CBO', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'objective' => 'OUTCOME_SALES', 'product_id' => 8, 'city_id' => 4, 'meta' => $cbo],
    ]);
    DB::table('meta_adsets')->insert([
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'meta_id' => '2310', 'name' => 'B0110 POSP', 'effective_status' => 'ACTIVE', 'optimization_goal' => 'OFFSITE_CONVERSIONS', 'created_time' => now()->subDays(3)],
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1201', 'meta_id' => '2309', 'name' => 'B0100 GORD', 'effective_status' => 'ACTIVE', 'optimization_goal' => 'OFFSITE_CONVERSIONS', 'created_time' => now()->subDays(20)],
        ['meta_ad_account_id' => 5, 'campaign_meta_id' => '1202', 'meta_id' => '2320', 'name' => 'B0200 GORD', 'effective_status' => 'ACTIVE', 'optimization_goal' => 'OFFSITE_CONVERSIONS', 'created_time' => now()->subDays(5)],
    ]);
    DB::table('meta_ads')->insert([
        ['adset_meta_id' => '2310', 'meta_id' => '2410', 'meta_creative_id' => '5510', 'url_tags' => 'utm_source=facebook&utm_medium=paid', 'created_time' => now()->subDays(3)],
        ['adset_meta_id' => '2320', 'meta_id' => '2420', 'meta_creative_id' => '5520', 'url_tags' => 'utm_source=facebook', 'created_time' => now()->subDays(5)],
    ]);
    DB::table('creative_batches')->insert([['id' => 1, 'product_id' => 7, 'number' => 123, 'status' => 'bank', 'angle_code' => 'FASP', 'format' => 'video'],
        ['id' => 2, 'product_id' => 7, 'number' => 124, 'status' => 'bank', 'angle_code' => 'POSP', 'format' => 'video']]);
    Storage::fake('local');
    foreach ([[21, 1, 457], [22, 1, 458], [23, 2, 459]] as $i => [$piece, $batch, $num]) {
        DB::table('creative_batch_pieces')->insert(['id' => $piece, 'creative_batch_id' => $batch, 'number' => $num, 'position' => $i + 1, 'file_id' => 100 + $i]);
        DB::table('stored_files')->insert(['id' => 100 + $i, 'driver' => 'local', 'path' => "v{$num}.mp4", 'name' => "C0{$num}.mp4", 'mime' => 'video/mp4', 'size' => 10]);
        Storage::disk('local')->put("files/v{$num}.mp4", "video-{$num}");
    }
    DB::table('meta_analyses')->insert(['id' => 1, 'date' => now(config('app.timezone'))->toDateString(), 'version' => 1, 'status' => 'ok', 'facts' => '[]',
        'urgent' => json_encode(misiones193()), 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
    MetaApply::setOn(true);
    MetaUploads::setOn(true);
    Notification::fake();
    Queue::fake();
});

describe('.193: antes de aprobar', function () {
    it('una campaña por ciudad, en la cuenta donde ya corre esa ciudad, con su plantilla, el presupuesto de arranque y los batches', function () {
        $plan = planMontar193(metaCampanas193());

        expect($plan['ready'])->toBeTrue()
            ->and($plan['budget'])->toBe(13.5)
            ->and($plan['cities'])->toBe([
                ['city' => 'Distrito Capital', 'account_id' => 5, 'name' => Naming::campaign('Termafit', 'Distrito Capital', now(config('app.timezone'))->toDateString()),
                    'template' => ['adset' => 'B0110 POSP', 'campaign' => 'COMPRIMAX | CCS | CBO'], 'done' => false, 'problems' => []],
                ['city' => 'Carabobo', 'account_id' => 5, 'name' => Naming::campaign('Termafit', 'Carabobo', now(config('app.timezone'))->toDateString()),
                    'template' => ['adset' => 'B0200 GORD', 'campaign' => 'COMPRIMAX | CBOBO | CBO'], 'done' => false, 'problems' => []],
            ])
            ->and(array_column($plan['batches'], 'adset'))->toBe(['B0123 FASP', 'B0124 POSP'])
            ->and(array_column($plan['batches'][0]['ads'], 'name'))->toBe(['C0457 FASP', 'C0458 FASP'])
            ->and($plan['steps'][0])->toBe('Se crea una campaña CBO APAGADA en Distrito Capital y Carabobo, con $13,50 por día (tu C × 2 batches × 1,5).')
            ->and($plan['steps'][1])->toContain('con un gasto mínimo de $4,50 por día');
    });

    it('si la cuenta elegida no corre esa ciudad, o falta algo del producto, no deja', function () {
        expect(planMontar193(metaCampanas193(), ['accounts' => ['Carabobo' => 6]])['problems'])
            ->toBe(['Carabobo: en la cuenta «Meloon 3» no hay una campaña prendida de esta ciudad de donde copiar la ubicación y el píxel: elige otra cuenta o monta esta ciudad a mano.']);

        DB::table('meta_analyses')->update(['urgent' => json_encode(misiones193(['linked' => false, 'min' => null, 'budget' => null]))]);
        expect(planMontar193(metaCampanas193())['problems'])->toBe([
            'Antes: pásale a tu asistente el link de Termafit en Shopify (así sus pedidos se suman a Termafit).',
            'Antes: pon el CPA de referencia de Termafit en Meta Ads › Productos y objetivos (sin él no se puede juzgar el testeo).',
        ]);
    });

    it('sin «Subir a Meta», con un batch que ya salió o con una campaña que ya existe, tampoco', function () {
        MetaUploads::setOn(false);
        DB::table('creative_batches')->where('id', 2)->update(['status' => 'testing']);
        $name = Naming::campaign('Termafit', 'Carabobo', now(config('app.timezone'))->toDateString());
        DB::table('meta_campaigns')->insert(['meta_ad_account_id' => 5, 'meta_id' => '1299', 'name' => $name, 'effective_status' => 'PAUSED']);

        expect(planMontar193(metaCampanas193())['problems'])->toBe([
            'El interruptor «Subir a Meta» está apagado (Integraciones › Meta Ads › Conexiones): sin él no se suben los batches.',
            'B0124: ya no está en la banca.',
            "Carabobo: ya hay una campaña «{$name}».",
        ]);
    });
});

describe('.193: aprobar', function () {
    it('crea las campañas APAGADAS con su presupuesto y pone en cola un batch por campaña, con el texto aprobado', function () {
        $meta = metaCampanas193();
        $action = montar193($meta);

        $ccs = Naming::campaign('Termafit', 'Distrito Capital', now(config('app.timezone'))->toDateString());
        expect($action->status)->toBe('done')->and($action->kind)->toBe('campaigns')->and($action->mission_key)->toBe('7:test:1#campaigns')
            ->and($meta->calls[0])->toBe(['act_777', ['name' => $ccs, 'objective' => 'OUTCOME_SALES', 'daily_budget' => 1350, 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP']])
            ->and(count($meta->calls))->toBe(2)
            ->and(MetaCampaign::where('meta_id', '5001')->first()->only(['name', 'status', 'product_id', 'city_id']))
                ->toBe(['name' => $ccs, 'status' => 'PAUSED', 'product_id' => 7, 'city_id' => 3])
            ->and(MetaApply::present($action)['text'])->toContain('se crearon las campañas «' . $ccs . '» y «')
            ->and(MetaApply::present($action)['text'])->toContain('APAGADAS');

        $uploads = MetaUpload::orderBy('id')->get();
        expect($uploads)->toHaveCount(4)
            ->and($uploads->pluck('campaign_meta_id')->all())->toBe(['5001', '5001', '5002', '5002'])
            ->and($uploads->pluck('mission_key')->unique()->all())->toBe(['7:test:1#campaigns'])
            ->and($uploads->pluck('paused')->unique()->all())->toBe([false])
            ->and($uploads[0]->plan['template_adset']['meta_id'])->toBe('2310')
            ->and($uploads[2]->plan['template_adset']['meta_id'])->toBe('2320')
            ->and($uploads[0]->plan['min_spend'])->toBe(4.5)
            ->and($uploads[0]->plan['texts'])->toMatchArray(['title' => 'Rebaja la barriga ya', 'landing_url' => 'https://meloon.com/products/termafit', 'creative_id' => '5510'])
            ->and((array) Setting::get(MetaNewCampaigns::ACCOUNTS))->toBe(['Distrito Capital' => 5, 'Carabobo' => 5])
            // La misión la marcas tú, cuando las prendes
            ->and(MetaAnalysis::find(1)->marks)->toBeNull();
        Queue::assertPushed(RunMetaUpload::class, 4);
    });

    it('sin texto o con un link de WhatsApp no crea nada', function () {
        $meta = metaCampanas193();
        expect(fn () => montar193($meta, ['body' => '']))->toThrow(ValidationException::class)
            ->and(fn () => montar193($meta, ['link' => 'https://wa.me/584141234567']))->toThrow(ValidationException::class)
            ->and($meta->calls)->toBe([])
            ->and(MetaAction::count())->toBe(0);
    });

    it('si una ciudad falla, las otras quedan, y aprobar otra vez hace solo la que falta', function () {
        $cbobo = Naming::campaign('Termafit', 'Carabobo', now(config('app.timezone'))->toDateString());
        $action = montar193(metaCampanas193(['fail' => $cbobo]));

        expect($action->status)->toBe('partial')->and($action->error)->toBe('Carabobo: Invalid parameter.')
            ->and(MetaNewCampaigns::present($action)['can_retry'])->toBeTrue()
            ->and(MetaUpload::count())->toBe(2);

        $again = metaCampanas193(['offset' => 10]); // en Meta, la campaña nueva tiene otro número
        $plan = planMontar193($again);
        expect($plan['cities'][0]['done'])->toBeTrue()->and($plan['ready'])->toBeTrue();

        $action = montar193($again);
        expect($action->status)->toBe('done')
            ->and(array_column($again->calls, 1))->toHaveCount(1)
            ->and($again->calls[0][1]['name'])->toBe($cbobo)
            ->and(MetaUpload::count())->toBe(4)
            ->and(MetaAction::count())->toBe(1)
            ->and(fn () => montar193(metaCampanas193()))->toThrow(ValidationException::class);
    });

    it('la cola sube cada batch en su campaña nueva, con su ad set prendido dentro de la campaña apagada, y avisa una sola vez al final', function () {
        montar193(metaCampanas193());
        Notification::fake(); // el aviso de «Aprobar» ya salió
        $api = metaSubir193();
        foreach (MetaUpload::orderBy('id')->get() as $u) {
            expect((new MetaUploader(fn () => $api))->advance($u))->toBe('done');
        }

        expect($api->calls[0])->toBe(['copyAdset', '2310', '5001'])
            ->and($api->calls[1])->toBe(['updateAdset', 'as3', ['name' => 'B0123 FASP', 'daily_min_spend_target' => 450]])
            ->and($api->calls[2])->toBe(['creative', 'C0457 FASP', '¿Cansada de la barriga? Termafit te hace sudar donde lo necesitas.', 'utm_source=facebook&utm_medium=paid&utm_campaign={{campaign.id}}&utm_term={{adset.id}}&utm_content={{ad.id}}'])
            ->and(collect($api->calls)->filter(fn ($c) => $c[0] === 'updateAdset' && ($c[2]['status'] ?? null) === 'ACTIVE')->count())->toBe(4)
            ->and(MetaUploads::present(MetaUpload::first())['text'])->toBe('Listo: «B0123 FASP» con sus 2 anuncios, en la campaña nueva, que sigue APAGADA.')
            ->and(CreativeBatch::find(1)->status)->toBe('testing')
            ->and(MetaAnalysis::find(1)->marks)->toBeNull();
        Notification::assertSentTimes(MetaWorkNotification::class, 1);
        Notification::assertSentTo(User::find(1), MetaWorkNotification::class,
            fn ($n) => str_contains(json_encode($n->toDatabase(User::find(1)), JSON_UNESCAPED_UNICODE), 'quedaron subidos en sus campañas nuevas, que siguen APAGADAS'));
    });

    it('si las subidas terminan mientras todavía se crean las campañas (la cola de esta PC), el aviso sale una sola vez al final de «Aprobar»', function () {
        montar193(metaCampanas193());
        MetaAction::query()->update(['status' => 'running']); // como si «Aprobar» siguiera creando campañas
        Notification::fake();
        $api = metaSubir193();
        foreach (MetaUpload::orderBy('id')->get() as $u) {
            (new MetaUploader(fn () => $api))->advance($u);
        }

        Notification::assertNothingSent();
        expect(MetaUploads::newCampaignsDone(1, '7:test:1#campaigns'))->toStartWith('Los batches del testeo de Termafit quedaron subidos')
            ->and(MetaUploads::newCampaignsDone(1, '7:test:1'))->toBeNull();
    });
});

describe('.193: el texto y la misión', function () {
    it('la IA propone el texto con la ficha; sin la IA o sin ficha lo dice', function () {
        config(['services.openai.key' => null]);
        expect(fn () => (new AdTextWriter())->write(7))->toThrow(RuntimeException::class, 'Este servidor no tiene la IA conectada: escribe el texto tú.');

        config(['services.openai.key' => 'sk-prueba']);
        expect(fn () => (new AdTextWriter())->write(7))->toThrow(RuntimeException::class, 'El producto no tiene ficha');

        DB::table('product_profiles')->insert(['product_id' => 7, 'what_it_is' => 'Una faja térmica', 'benefits' => 'Hace rebajar la barriga']);
        Http::fake(['api.openai.com/*' => Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text',
            'text' => json_encode(['texto' => 'Rebaja la barriga sin dietas 🔥', 'titulo' => 'Adiós barriga'])]]]]])]);

        expect((new AdTextWriter())->write(7))->toMatchArray(['title' => 'Adiós barriga', 'body' => 'Rebaja la barriga sin dietas 🔥'])
            ->and(AdTextWriter::input(7))->toContain('Qué es: Una faja térmica');
        Http::assertSent(fn ($r) => str_contains($r['instructions'], 'No inventes por tu cuenta médicos'));
    });

    it('la misión de un producto nuevo trae lo que necesita «Aprobar»; la de uno que ya vende, no', function () {
        $t = ['product_id' => 7, 'product' => 'Termafit', 'round' => 1, 'batches' => [['code' => 'B0123', 'adset' => 'B0123 FASP'], ['code' => 'B0124', 'adset' => 'B0124 POSP']],
            'linked' => true, 'campaigns' => [], 'cities' => ['Distrito Capital', 'Carabobo'], 'date' => '2026-11-29', 'target' => 4.5, 'min' => 1.5, 'max' => 2.0];

        expect(UrgentList::testLaunch($t)['new_campaigns'])->toBe(['product_id' => 7, 'product' => 'Termafit', 'cities' => ['Distrito Capital', 'Carabobo'],
            'date' => '2026-11-29', 'min' => 4.5, 'mult' => 1.5, 'budget' => 13.5, 'batches' => ['B0123', 'B0124'], 'linked' => true, 'landing_pending' => false])
            ->and(UrgentList::testLaunch(['campaigns' => [['name' => 'TERMAFIT | CCS', 'city' => 'Distrito Capital', 'meta_id' => '1']]] + $t)['new_campaigns'])->toBeNull()
            ->and(MetaNewCampaigns::handles(MetaAnalysis::find(1), '7:test:1#campaigns'))->toBeTrue()
            ->and(MetaNewCampaigns::base('7:test:1#campaigns'))->toBe('7:test:1');
    });
});

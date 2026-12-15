<?php

use App\Models\MetaAction;
use App\Models\MetaAnalysis;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Apply\ApplyRules;
use App\Services\Meta\Apply\ChangeGateway;
use App\Services\Meta\Apply\FakeChangeGateway;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Apply\MetaChangeGateway;
use App\Services\Meta\Changes\MetaChanges;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use App\Services\Meta\Upload\MetaWriter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

// .190 (dueño, 2026-11-29: "que los análisis de meta me den un botón para aprobar, y si apruebo, entonces directamente
// modifica en meta"): Solo Brillo en Caracas, la misión "Sube el presupuesto a $48,00 por día" (de $40,00, +20 %).

/** Un Meta simulado: la campaña como está y lo que se le pidió. */
function metaPresupuesto190(array $o = []): ChangeGateway
{
    return new class($o) implements ChangeGateway {
        public array $calls = [];
        public int $budget;

        public function __construct(public array $o)
        {
            $this->budget = $o['budget'] ?? 4000;
        }

        public function campaign(string $campaignId): array
        {
            $this->calls[] = ['campaign', $campaignId];
            if (($this->o['read_fails_after_write'] ?? false) && in_array('campaignBudget', array_column($this->calls, 0), true)) {
                throw new MetaApiException(MetaApiException::TIMEOUT, 'Meta no respondió a tiempo.');
            }

            return ['id' => $campaignId, 'name' => 'SOLO BRILLO | CCS | CBO', 'status' => $this->o['status'] ?? 'ACTIVE', 'effective_status' => 'ACTIVE',
                'daily_budget' => (string) $this->budget, 'lifetime_budget' => $this->o['lifetime'] ?? null];
        }

        public function campaignBudget(string $campaignId, int $fromCents, int $toCents, bool $floor = false): void
        {
            $this->calls[] = ['campaignBudget', $campaignId, $fromCents, $toCents];
            if ($this->o['write_fails'] ?? false) {
                throw new MetaApiException(MetaApiException::PERMISSION, '(#200) Requires ads_management permission');
            }
            if (!($this->o['write_ignored'] ?? false)) {
                $this->budget = $toCents;
            }
        }

        public function scopes(): ?array
        {
            return $this->o['scopes'] ?? ['ads_read', 'ads_management'];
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
            return '';
        }
    };
}

/** El "Aprobar" con el Meta simulado. */
function aprobar190(ChangeGateway $meta, string $key = '9:120300000000001:scale'): MetaAction
{
    return (new MetaApply(fn () => $meta))->approve(MetaAnalysis::find(1), $key, User::find(1));
}

/** Los "no" que da el plan. */
function noes190(ChangeGateway $meta, string $key = '9:120300000000001:scale'): array
{
    return (new MetaApply(fn () => $meta))->plan(MetaAnalysis::find(1), $key)['problems'];
}

/** Algo que el sistema ya hizo en la campaña («Aprobar» de otra misión), terminado a esa hora (sin los segundos de más). */
function cambioDelSistema190(string $kind, \Carbon\CarbonInterface $at): \Carbon\CarbonInterface
{
    $at = $at->copy()->startOfSecond();
    MetaAction::create(['meta_analysis_id' => null, 'mission_key' => "otro:{$kind}", 'kind' => $kind, 'campaign_meta_id' => '120300000000001',
        'status' => 'done', 'finished_at' => $at]);

    return $at;
}

/** El "no" de la espera entre cambios grandes, con las horas de «Reglas» y en hora de Venezuela. */
function esperaGrande190(string $what, \Carbon\CarbonInterface $at, int $hours): string
{
    $at = $at->copy()->timezone(config('app.timezone'));
    $until = $at->copy()->addHours($hours);

    return 'El ' . $at->format('d/m') . ' a las ' . $at->format('H:i') . " {$what}, y tu regla es esperar {$hours} horas entre cambios grandes: se puede desde el "
        . $until->format('d/m') . ' a las ' . $until->format('H:i') . ' (hora de Venezuela).';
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
        $t->string('campaign_meta_id');
        $t->string('meta_id');
        $t->string('status')->nullable();
        $t->json('meta')->nullable();
        $t->timestamp('missing_since')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_ads', function ($t) {
        $t->id();
        $t->string('campaign_meta_id');
        $t->string('meta_id');
        $t->timestamp('created_time')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_uploads', function ($t) {
        $t->id();
        $t->string('campaign_meta_id');
        $t->string('status')->default('queued');
        $t->timestamp('finished_at')->nullable();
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
    DB::table('meta_campaigns')->insert(['id' => 1, 'meta_ad_account_id' => 5, 'meta_id' => '120300000000001', 'name' => 'SOLO BRILLO | CCS | CBO',
        'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'meta' => json_encode(['daily_budget' => '4000'])]);
    DB::table('meta_adsets')->insert(['campaign_meta_id' => '120300000000001', 'meta_id' => '230300000000001', 'status' => 'ACTIVE',
        'meta' => json_encode(['daily_min_spend_target' => '450'])]);
    $mision = fn (string $kind, float $from, float $to) => ['key' => "9:120300000000001:{$kind}", 'kind' => $kind, 'where' => 'Solo Brillo · Caracas',
        'title' => 'Sube el presupuesto a $48,00 por día', 'budget' => ['campaign' => '120300000000001', 'from' => $from, 'to' => $to]];
    DB::table('meta_analyses')->insert(['id' => 1, 'date' => now(config('app.timezone'))->toDateString(), 'version' => 1, 'status' => 'ok', 'facts' => '[]',
        'urgent' => json_encode([$mision('scale', 40, 48), $mision('decrease', 40, 32), $mision('undo_raise', 40, 30),
            ['key' => '9:120300000000001:pause_city', 'kind' => 'pause_city', 'budget' => null]]),
        'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
    MetaApply::setOn(true);
    Notification::fake();
});

describe('.190: Aprobar el presupuesto', function () {
    it('cambia el presupuesto en Meta, lo confirma leyendo otra vez, marca la misión y avisa', function () {
        $meta = metaPresupuesto190();
        $action = aprobar190($meta);

        expect($action->status)->toBe('done')->and($action->before)->toBe(['budget' => 40])->and($action->after)->toEqual(['budget' => 48])
            ->and(array_column($meta->calls, 0))->toBe(['campaign', 'campaignBudget', 'campaign'])
            ->and($meta->calls[1])->toBe(['campaignBudget', '120300000000001', 4000, 4800])
            ->and(MetaAnalysis::find(1)->marks['9:120300000000001:scale'])->toMatchArray(['status' => 'done', 'by' => 'El sistema'])
            ->and(json_decode(DB::table('meta_campaigns')->value('meta'), true)['daily_budget'])->toBe('4800')
            // La foto de la regla de las 24 horas, al momento
            ->and((float) DB::table('meta_entity_snapshots')->where('meta_id', '120300000000001')->value('daily_budget'))->toBe(48.0)
            ->and(MetaApply::present($action)['text'])->toBe('Hecho en Meta por el sistema: $40,00 → $48,00 por día.');
        Notification::assertSentTo(User::find(1), MetaWorkNotification::class,
            fn ($n) => $n->toDatabase(User::find(1))['message'] === 'Presupuesto de «SOLO BRILLO | CCS | CBO» cambiado en Meta: $40,00 → $48,00.');
    });

    it('una misión se aprueba una sola vez (un doble clic no lo hace dos veces)', function () {
        $meta = metaPresupuesto190();
        aprobar190($meta);

        expect(fn () => aprobar190($meta))->toThrow(ValidationException::class);
        expect(MetaAction::count())->toBe(1)->and(array_count_values(array_column($meta->calls, 0))['campaignBudget'])->toBe(1);
    });

    it('si Meta no lo cambió, queda «no se cambió» y se puede volver a intentar', function () {
        $action = aprobar190(metaPresupuesto190(['write_fails' => true]));
        expect($action->status)->toBe('failed')->and($action->error)->toBe('(#200) Requires ads_management permission')
            ->and(MetaAnalysis::find(1)->marks)->toBeNull()
            ->and(MetaApply::present($action)['can_retry'])->toBeTrue();

        expect(aprobar190(metaPresupuesto190())->status)->toBe('done')->and(MetaAction::count())->toBe(1);
    });

    it('si después de cambiarlo Meta no contesta, queda «no se sabe» y no se reintenta solo', function () {
        $action = aprobar190(metaPresupuesto190(['read_fails_after_write' => true]));

        expect($action->status)->toBe('unknown')->and(MetaApply::present($action)['can_retry'])->toBeFalse()
            ->and(fn () => aprobar190(metaPresupuesto190()))->toThrow(ValidationException::class);
    });

    it('si Meta dice que sí pero sigue igual al volver a leer, queda «no se cambió»', function () {
        expect(aprobar190(metaPresupuesto190(['write_ignored' => true]))->status)->toBe('failed');
    });

    it('bajar y devolver la subida también (y los "no" de la dirección)', function () {
        expect(aprobar190(metaPresupuesto190(), '9:120300000000001:decrease')->status)->toBe('done');
        expect(noes190(metaPresupuesto190(), '9:120300000000001:undo_raise'))->toBe(['El cambio es de más de 20 %: tu regla es nunca más de 20 % de una vez.']);
        expect(fn () => noes190(metaPresupuesto190(), '9:120300000000001:pause_city'))->toThrow(ValidationException::class);
    });
});

describe('.190: lo que se revisa justo antes', function () {
    it('el interruptor apagado o una conexión que solo lee', function () {
        MetaApply::setOn(false);
        expect(noes190(metaPresupuesto190()))->toBe(['El interruptor «Cambiar en Meta» está apagado (Integraciones › Meta Ads › Conexiones).']);

        MetaApply::setOn(true);
        expect(noes190(metaPresupuesto190(['scopes' => ['ads_read']])))->toBe(['La conexión de esta cuenta solo lee: le falta el permiso ads_management (GUIA-PERMISO-META.md).']);
    });

    it('solo el análisis de hoy y el más nuevo, y no una misión ya marcada', function () {
        DB::table('meta_analyses')->insert(['id' => 2, 'date' => now(config('app.timezone'))->toDateString(), 'version' => 2, 'status' => 'ok', 'facts' => '[]', 'urgent' => '[]']);
        expect(noes190(metaPresupuesto190()))->toBe(['Hay un análisis más nuevo: apruébalo desde ese.']);

        DB::table('meta_analyses')->where('id', 2)->delete();
        DB::table('meta_analyses')->where('id', 1)->update(['marks' => json_encode(['9:120300000000001:scale' => ['status' => 'disagree']])]);
        expect(noes190(metaPresupuesto190()))->toBe(['Esta misión ya está marcada con «No estoy de acuerdo».']);

        DB::table('meta_analyses')->where('id', 1)->update(['marks' => null, 'date' => now(config('app.timezone'))->subDay()->toDateString()]);
        expect(noes190(metaPresupuesto190()))->toBe(['Solo se aprueba con el análisis de hoy.']);
    });

    it('si el presupuesto cambió desde el análisis, o ya está en el nuevo, no se toca', function () {
        expect(noes190(metaPresupuesto190(['budget' => 4500])))
            ->toBe(['Desde el análisis el presupuesto cambió: en Meta está en $45,00 y la misión pide pasar de $40,00 a $48,00. Vuelve a analizar.'])
            ->and(noes190(metaPresupuesto190(['budget' => 4800])))->toBe(['En Meta ya está en $48,00: ya está hecho. Márcala como hecha.']);
    });

    it('la campaña apagada, sin presupuesto de campaña o en otra moneda', function () {
        expect(noes190(metaPresupuesto190(['status' => 'PAUSED'])))->toBe(['La campaña no está prendida en Meta.'])
            ->and(noes190(metaPresupuesto190(['lifetime' => '90000'])))->toBe(['La campaña no tiene presupuesto diario de campaña (CBO): este cambio se hace a mano.']);
        DB::table('meta_ad_accounts')->update(['currency' => 'COP']);
        expect(noes190(metaPresupuesto190()))->toBe(['La cuenta está en COP, no en dólares: este cambio se hace a mano.']);
    });

    it('un cambio grande a la vez: anuncios nuevos desde el análisis, o un cambio grande del sistema en las horas de «Reglas»', function () {
        DB::table('meta_ads')->insert(['campaign_meta_id' => '120300000000001', 'meta_id' => '9', 'created_time' => now()->subHour()]);
        expect(noes190(metaPresupuesto190()))->toBe(['Desde el análisis entraron anuncios nuevos en esta campaña: un cambio grande a la vez. Vuelve mañana.']);

        DB::table('meta_ads')->delete();
        $at = cambioDelSistema190('scale', now()->subHours(5));
        expect(noes190(metaPresupuesto190()))->toBe([esperaGrande190('el sistema subió el presupuesto', $at, 24)]);
    });

    // meta-ads-4 (la versión del botón Aprobar, .238): apagar anuncios o quitar el gasto mínimo no son cambios grandes (regla 26)
    it('apagar anuncios o quitar el gasto mínimo no frenan el presupuesto', function () {
        cambioDelSistema190('ads_off', now()->subHour());
        cambioDelSistema190('min_off', now()->subMinutes(30));
        $meta = metaPresupuesto190();

        expect(noes190($meta))->toBe([])
            ->and(aprobar190($meta)->status)->toBe('done')
            ->and($meta->calls[array_search('campaignBudget', array_column($meta->calls, 0), true)])->toBe(['campaignBudget', '120300000000001', 4000, 4800]);
    });

    it('revivir, duplicar o subir un batch sí frenan', function () {
        cambioDelSistema190('revive', now()->subHours(3));
        expect(noes190(metaPresupuesto190()))->toHaveCount(1)->and(noes190(metaPresupuesto190())[0])->toContain('el sistema revivió un anuncio');

        MetaAction::query()->delete();
        cambioDelSistema190('duplicate', now()->subHours(3));
        expect(noes190(metaPresupuesto190())[0])->toContain('el sistema duplicó un batch');

        // Un revivir que no terminó no cuenta (lo creado quedó apagado)
        MetaAction::query()->update(['status' => 'failed']);
        expect(noes190(metaPresupuesto190()))->toBe([]);

        // Una subida que terminó antes del análisis (creado hace 2 horas): no son «anuncios nuevos desde el análisis», pero sí un cambio grande
        $at = now()->subHours(3);
        DB::table('meta_uploads')->insert(['campaign_meta_id' => '120300000000001', 'status' => 'done', 'finished_at' => $at]);
        expect(noes190(metaPresupuesto190()))->toBe([esperaGrande190('el sistema subió un batch', $at, 24)]);
    });

    it('prenderla otra vez frena', function () {
        $foto = fn (string $status, $at) => DB::table('meta_entity_snapshots')->insert(['meta_ad_account_id' => 5, 'level' => 'campaign', 'meta_id' => '120300000000001',
            'status' => $status, 'effective_status' => $status, 'daily_budget' => 40, 'recorded_at' => $at]);
        $foto('PAUSED', now()->subHours(30));
        $foto('ACTIVE', $at = now()->subHour());
        expect(noes190(metaPresupuesto190()))->toBe([esperaGrande190('la campaña se volvió a prender', $at, 24)]);

        DB::table('meta_entity_snapshots')->delete();
        $foto('ACTIVE', now()->subHours(30));
        $foto('ACTIVE', now()->subHour());
        expect(noes190(metaPresupuesto190()))->toBe([]);
    });

    it('las horas salen de «Reglas»', function () {
        $at = cambioDelSistema190('scale', now()->subHours(5));
        (new DecisionSettings())->save(['change_wait_hours' => 4]);
        expect(noes190(metaPresupuesto190()))->toBe([]);

        (new DecisionSettings())->save(['change_wait_hours' => 6]);
        expect(noes190(metaPresupuesto190()))->toBe([esperaGrande190('el sistema subió el presupuesto', $at, 6)]);

        MetaAction::query()->delete();
        cambioDelSistema190('scale', now()->subHour());
        (new DecisionSettings())->save(['change_wait_hours' => 0]);
        expect(noes190(metaPresupuesto190()))->toBe([]);
    });

    it('bajar no deja menos que los gastos mínimos de sus conjuntos', function () {
        DB::table('meta_adsets')->update(['meta' => json_encode(['daily_min_spend_target' => '3500'])]);

        expect(noes190(metaPresupuesto190(), '9:120300000000001:decrease'))
            ->toBe(['Con $32,00 quedaría menos que los gastos mínimos de sus conjuntos ($35,00): quita algún gasto mínimo primero.']);
    });
});

describe('.190: lo que escribe en Meta', function () {
    it('con el Meta de verdad (simulado por HTTP): lee, manda solo daily_budget a la campaña, con el token en la cabecera, y vuelve a leer', function () {
        config(['services.meta.graph_version' => 'v26.0']);
        $budget = '4000';
        $enviado = [];
        Http::fake(function (Request $r) use (&$budget, &$enviado) {
            if ($r->method() === 'POST') {
                $enviado[] = ['url' => $r->url(), 'data' => $r->data(), 'auth' => $r->header('Authorization')[0] ?? null];
                $budget = (string) $r['daily_budget'];

                return Http::response(['success' => true]);
            }
            if (str_contains($r->url(), 'me/permissions')) {
                return Http::response(['data' => [['permission' => 'ads_read', 'status' => 'granted'], ['permission' => 'ads_management', 'status' => 'granted']]]);
            }

            return Http::response(['id' => '120300000000001', 'name' => 'SOLO BRILLO | CCS | CBO', 'status' => 'ACTIVE', 'daily_budget' => $budget]);
        });
        $real = new MetaChangeGateway(new MetaClient('EAAtokenFalso190'), new MetaWriter('EAAtokenFalso190'));

        expect(aprobar190($real)->status)->toBe('done')
            ->and($enviado)->toEqual([['url' => 'https://graph.facebook.com/v26.0/120300000000001', 'data' => ['daily_budget' => 4800], 'auth' => 'Bearer EAAtokenFalso190']]);
    });

    it('el escritor no cambia un presupuesto más de 20 % ni sin saber de cuánto parte, y ni llama a Meta', function () {
        Http::fake();
        $w = new MetaWriter('EAAtokenFalso190');

        expect(fn () => $w->campaignBudget('120300000000001', 4000, 4900))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $w->campaignBudget('120300000000001', 4000, 3100))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $w->campaignBudget('120300000000001', 0, 4800))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $w->campaignBudget('act_777', 4000, 4800))->toThrow(InvalidArgumentException::class);
        Http::assertNothingSent();
    });

    it('el Meta simulado de esta PC cuida lo mismo y recuerda el presupuesto nuevo', function () {
        $fake = new FakeChangeGateway();
        $fake->campaignBudget('120300000000001', 4000, 4800);

        expect($fake->campaign('120300000000001')['daily_budget'])->toBe(4800)
            ->and(fn () => $fake->campaignBudget('120300000000001', 4000, 5000))->toThrow(InvalidArgumentException::class);
    });
});

describe('.190: el resto', function () {
    it('bajar el presupuesto nunca pasa de 20 % (un 30 % guardado vuelve a 20)', function () {
        expect(DecisionSettings::normalize(['decrease_pct' => 30])['decrease_pct'])->toBe(20.0)
            ->and(DecisionSettings::normalize(['decrease_pct' => 15])['decrease_pct'])->toBe(15.0);
    });

    it('el Historial de cambios sabe que lo hizo el sistema y quién lo aprobó', function () {
        aprobar190(metaPresupuesto190());
        $by = (fn () => self::bySystem(['120300000000001']))->call(new MetaChanges());

        expect($by)->toBe(['120300000000001|' . now(config('app.timezone'))->toDateString() => ['raise' => 'Jose']]);
    });

    it('lo que muestra el plan: hoy en Meta, el cambio, el % y lo que se revisa', function () {
        $plan = (new MetaApply(fn () => metaPresupuesto190()))->plan(MetaAnalysis::find(1), '9:120300000000001:scale');

        expect($plan)->toMatchArray(['ready' => true, 'from' => 40.0, 'to' => 48.0, 'pct' => 20.0, 'live' => 40.0, 'problems' => [], 'checks' => ApplyRules::checks(24.0)])
            ->and($plan['campaign'])->toMatchArray(['name' => 'SOLO BRILLO | CCS | CBO', 'account' => 'Meloon 2'])
            // meta-ads-4: la espera es la de «Reglas» y solo cuentan los cambios grandes
            ->and($plan['checks'][2])->toBe('Que el sistema no le hizo otro cambio grande (presupuesto, revivir, duplicar, subir un batch o prenderla otra vez) en las '
                . 'últimas 24 horas (tu número en «Reglas»). Apagar anuncios o quitar un gasto mínimo no cuentan.')
            ->and(ApplyRules::checks(0.0)[2])->toBe('Tu espera entre cambios grandes está en 0 horas («Reglas»): no se espera.')
            ->and($plan['mins'])->toBe([]);
    });

    // diseno-5 (la versión del botón Aprobar, .238): «Hecho» pasa a texto solo si el sistema de verdad puede cambiar Meta
    it('el panel sabe si alguna conexión puede cambiar Meta', function () {
        expect(MetaApply::anyCanWrite())->toBeTrue();

        DB::table('meta_connections')->update(['scopes' => json_encode(['ads_read'])]);
        expect(MetaApply::anyCanWrite())->toBeFalse();

        // Si Meta no dijo qué permisos tiene, cuenta como que sí (como ApplyRules::basic, que solo frena con un «no» claro)
        DB::table('meta_connections')->update(['scopes' => null]);
        expect(MetaApply::anyCanWrite())->toBeTrue();

        DB::table('meta_connections')->insert(['id' => 2, 'name' => 'BM solo lee', 'scopes' => json_encode(['ads_read'])]);
        expect(MetaApply::anyCanWrite())->toBeTrue();

        DB::table('meta_connections')->delete();
        expect(MetaApply::anyCanWrite())->toBeFalse();
    });
});

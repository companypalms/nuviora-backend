<?php

use App\Models\MetaAnalysis;
use App\Models\User;
use App\Services\Meta\Analysis\AnalysisFacts;
use App\Services\Meta\Analysis\UrgentList;
use App\Services\Meta\Apply\FakeChangeGateway;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Decisions\Readers\AdFacts;
use App\Services\Meta\Decisions\Readers\OpsFacts;
use App\Services\Meta\MetaMetrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// Revisión de la .233: «Baja el presupuesto a $25» de punta a punta. La regla del dueño (.220, 11/12/2026: "si en los próximos
// 2 días no se recupera, pues deberíamos bajar el presupuesto a $25 por día y darle 48 horas cerradas"): bajar al mínimo antes
// de pausar es la única bajada de más de un 20 % de una vez. Aquí se sigue el camino de verdad, sin saltarse ningún paso: las
// decisiones (MetaDecisions::compute) → los hechos del análisis (AnalysisFacts::build) → la misión (UrgentList::build) → el
// análisis guardado → «Aprobar y cambiar en Meta» (MetaApply con el Meta simulado, FakeChangeGateway).

/** FlexiStep Caracas: una campaña CBO de $106,80 por día (C $4,87, BE $7,21). Número propio: el Meta simulado guarda su presupuesto en memoria. */
const PISO233_CCS = '120225000000101';

function piso233Ventanas(float $spend, float $purchases): array
{
    $t = MetaMetrics::sum([['spend' => $spend, 'purchases' => $purchases, 'impressions' => 14000, 'reach' => 10000]]);
    $x = ['totals' => $t, 'metrics' => MetaMetrics::compute($t)];

    return ['max' => $x, '7d' => $x, '3d' => $x, 'prev' => $x, 'yesterday' => $x];
}

/**
 * Las decisiones de hoy (14/12). Del 03 al 06/12 ganaba ($40 y 10 compras por día); desde el 07/12 gasta $106,80 y vende 13
 * ($8,22 por compra, encima del BE). El 10/12 entró B0187: ya tuvo sus 2 días cerrados y no se recuperó. Nada en la banca.
 * $mins: el gasto mínimo de cada batch ("B0187 FLEX" => 10.0); sin él, ninguno tiene.
 */
function piso233Decisiones(array $budgetEvents = [], array $mins = []): array
{
    $daily = [];
    for ($d = '2026-12-03'; $d <= '2026-12-13'; $d = date('Y-m-d', strtotime("{$d} +1 day"))) {
        $daily[$d] = $d < '2026-12-07' ? ['spend' => 40.0, 'purchases' => 10.0] : ['spend' => 106.8, 'purchases' => 13.0];
    }
    $meta = ['product' => ['id' => 1146, 'name' => 'FlexiStep® Tobillera', 'mode' => 'normal'], 'dates' => AdFacts::dates(),
        'campaigns' => [PISO233_CCS => ['meta_id' => PISO233_CCS, 'name' => 'FLEXISTEP | CCS | CBO | 21/09/2026', 'city_id' => 1, 'city' => 'Distrito Capital',
            'active' => true, 'daily_budget' => 106.8, 'target' => 4.87, 'break_even' => 7.21, 'target_source' => 'financial', 'target_no_cost' => false,
            'windows' => piso233Ventanas(320.4, 39)]],
        'adsets' => [], 'ads' => [], 'creatives' => []];
    // Tres batches corriendo, que ni ganan ni pierden (nada que apagar: no son «pocos anuncios corriendo»)
    $n = 0;
    foreach (['B0090 FLEX' => '2026-11-20 10:00:00', 'B0126 FLEX' => '2026-12-01 10:00:00', 'B0187 FLEX' => '2026-12-10 10:00:00'] as $name => $created) {
        $n++;
        $setId = "piso{$n}";
        $adId = '12022500000020' . $n;
        $meta['adsets'][$setId] = ['meta_id' => $setId, 'name' => $name, 'campaign_meta_id' => PISO233_CCS, 'active' => true, 'missing' => false, 'batch_code' => null,
            'angle_code' => null, 'concept' => null, 'stage' => null, 'min_spend' => (float) ($mins[$name] ?? 0.0), 'created_time' => $created, 'windows' => []];
        $meta['ads'][$adId] = ['id' => $n, 'meta_id' => $adId, 'name' => "C09{$n}0 FLEX", 'campaign_meta_id' => PISO233_CCS, 'adset_meta_id' => $setId, 'creative_id' => $n,
            'creative_type' => 'video', 'video_length' => null, 'angle_code' => null, 'batch_code' => null, 'active' => true, 'created_time' => $created,
            'windows' => piso233Ventanas(60.0, 10)];
        $meta['creatives'][$n] = ['id' => $n, 'label' => "C09{$n}0 FLEX", 'type' => 'video', 'status' => null, 'status_source' => null, 'angle_code' => null,
            'batch_code' => null, 'creative_code' => null, 'iteration_of' => null, 'ads' => [$adId]];
    }
    $facts = Mockery::mock(AdFacts::class);
    $facts->allows('load')->andReturn([1146 => $meta]);
    $facts->allows('dailyHistory')->andReturn([]);
    $settings = Mockery::mock(DecisionSettings::class);
    $settings->allows('get')->andReturn(DecisionSettings::defaults());
    $city = ['available' => true, 'stock' => 300, 'units_per_day' => 10.0, 'days_of_stock' => 30.0, 'sizes_out' => [], 'version' => null];
    $ops = Mockery::mock(OpsFacts::class);
    $ops->allows('worth')->andReturn([]);
    $ops->allows('campaigns')->andReturn(['history_since' => '2026-10-01', 'today' => '2026-12-14', 'yesterday' => '2026-12-13', 'campaigns' => [
        PISO233_CCS => ['daily' => $daily, 'budget_events' => $budgetEvents, 'status_events' => [], 'ad_pauses' => [],
            'new_ads' => ['2026-11-20', '2026-12-01', '2026-12-10'], 'mins' => 0.0]]]);
    $ops->allows('products')->andReturn([1146 => ['price' => 25.0, 'price_change' => null, 'version' => null, 'cities' => [1 => $city],
        'dismissed' => [], 'bank' => ['codes' => [], 'ready' => [], 'launched' => []]]]);

    return (new MetaDecisions($facts, $settings, $ops))->compute([1146]);
}

/** Lo que hace MetaAnalyzer::run con las decisiones: los hechos, la lista y el análisis guardado. */
function piso233Analisis(array $decisions): MetaAnalysis
{
    $facts = AnalysisFacts::build($decisions, ['campaigns' => [PISO233_CCS => 'FLEXISTEP | CCS | CBO | 21/09/2026']]);

    return MetaAnalysis::create(['date' => '2026-12-14', 'version' => 1, 'status' => 'ok', 'facts' => $facts, 'urgent' => UrgentList::build($facts)]);
}

beforeEach(function () {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-14 00:30:00'));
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
    // En Meta, como la leyó el análisis: $106,80 por día
    DB::table('meta_campaigns')->insert(['id' => 1, 'meta_ad_account_id' => 5, 'meta_id' => PISO233_CCS, 'name' => 'FLEXISTEP | CCS | CBO | 21/09/2026',
        'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'meta' => json_encode(['daily_budget' => '10680'])]);
    MetaApply::setOn(true);
    Notification::fake();
});

describe('revisión de la .233: «Baja el presupuesto a $25» se aprueba de punta a punta', function () {
    it('la decisión de la escalera, la misión guardada y «Aprobar y cambiar en Meta»: de $106,80 a $25,00 de una vez', function () {
        $decisions = piso233Decisiones();
        $a = $decisions[1146]['campaigns'][PISO233_CCS]['action'];

        // 1. La regla (CampaignRules::ladder, paso 2): el batch ya tuvo sus días y no se recuperó → bajar al mínimo, con la marca
        expect($a['key'])->toBe('decrease')->and($a['from'])->toBe(106.8)->and($a['to'])->toBe(25.0)->and($a['floor'] ?? null)->toBeTrue()
            ->and($a['reading'])->toContain('Pasaron 3 días cerrados desde que entró el batch «B0187 FLEX» (10/12) y no se recuperó.')
            ->and($a['proposal'])->toStartWith('Bajar el presupuesto a $25,00 por día ($106,80 → $25,00). Es la única bajada de más de un 20 % de una vez.');

        // 2. La marca pasa por los hechos del análisis (aquí se perdía: AnalysisFacts::build copiaba solo algunas claves) y la
        // misión del análisis guardado la lleva hasta «Aprobar»
        $analysis = piso233Analisis($decisions);
        $key = '1146:' . PISO233_CCS . ':decrease';
        $saved = MetaAnalysis::find($analysis->id);
        $m = collect($saved->urgent)->firstWhere('key', $key);
        expect($saved->facts[0]['cities'][0]['action']['floor'] ?? null)->toBeTrue()
            ->and($m['title'])->toBe('Baja el presupuesto a $25,00 por día')
            ->and($m['budget']['floor'] ?? null)->toBeTrue()
            ->and($m['budget'])->toEqual(['campaign' => PISO233_CCS, 'from' => 106.8, 'to' => 25.0, 'floor' => true]);

        // 3. «Aprobar y cambiar en Meta»: nada lo impide, y Meta queda en $25,00
        $apply = new MetaApply(fn () => new FakeChangeGateway());
        $plan = $apply->plan($analysis, $key);
        expect($plan['problems'])->toBe([])->and($plan['ready'])->toBeTrue()->and($plan['pct'])->toBe(76.6);

        $action = $apply->approve($analysis, $key, User::find(1));
        expect($action->status)->toBe('done')
            ->and((new FakeChangeGateway())->campaign(PISO233_CCS)['daily_budget'])->toBe(2500)
            ->and(MetaApply::present($action)['text'])->toBe('Hecho en Meta por el sistema: $106,80 → $25,00 por día.')
            ->and(MetaAnalysis::find($analysis->id)->marks[$key]['status'])->toBe('done');
    });

    // meta-ads-5 (la versión del botón Aprobar, .238): con $10,00 de mínimo en cada batch ($30,00), en $25,00 no caben. Aquí los tres
    // venden a $6,00 (los tres son «el mejor» de la regla 29): igual hay que quitar uno, y la misión guardada lo lleva a «Aprobar»
    it('con gastos mínimos que no caben en $25, la decisión los lleva hasta la misión guardada y su «Aprobar»', function () {
        $decisions = piso233Decisiones([], ['B0090 FLEX' => 10.0, 'B0126 FLEX' => 10.0, 'B0187 FLEX' => 10.0]);
        $fm = $decisions[1146]['campaigns'][PISO233_CCS]['numbers']['floor_mins'];
        expect($decisions[1146]['campaigns'][PISO233_CCS]['action']['floor'] ?? null)->toBeTrue()
            ->and($fm['total'])->toBe(30.0)->and($fm['left'])->toBe(20.0)->and($fm['off'])->toHaveCount(1)
            ->and($fm['off'][0]['why'])->toBe('es el mejor, pero con $25,00 no cabe')
            ->and($fm['stay'])->toHaveCount(2);

        $analysis = piso233Analisis($decisions);
        $key = '1146:' . PISO233_CCS . ':decrease';
        $urgent = collect(MetaAnalysis::find($analysis->id)->urgent);
        $m = $urgent->firstWhere('key', $key);
        expect($m['budget'])->toEqual(['campaign' => PISO233_CCS, 'from' => 106.8, 'to' => 25.0, 'floor' => true,
                'mins' => [['id' => $fm['off'][0]['id'], 'adset' => $fm['off'][0]['adset'], 'min' => 10.0]]])
            ->and($m['steps'][1])->toStartWith('Primero quita el gasto mínimo de «' . $fm['off'][0]['adset'] . '» ($10,00): en ese conjunto,')
            ->and($urgent->where('kind', 'min_spend')->all())->toBe([]);
    });

    it('la marca es lo único que la deja pasar: la misma bajada sin ella sigue saliendo «El cambio es de más de 20 %»', function () {
        $analysis = piso233Analisis(piso233Decisiones());
        $key = '1146:' . PISO233_CCS . ':decrease';
        $urgent = $analysis->urgent;
        foreach ($urgent as $i => $u) {
            if ($u['key'] === $key) {
                unset($urgent[$i]['budget']['floor']);
            }
        }
        $analysis->forceFill(['urgent' => $urgent])->save();

        expect((new MetaApply(fn () => new FakeChangeGateway()))->plan($analysis->fresh(), $key)['problems'])
            ->toBe(['El cambio es de más de 20 %: tu regla es nunca más de 20 % de una vez.']);
    });
});

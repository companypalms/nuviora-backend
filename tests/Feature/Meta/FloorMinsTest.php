<?php

use App\Models\MetaAction;
use App\Models\MetaAnalysis;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Analysis\AnalysisFacts;
use App\Services\Meta\Analysis\UrgentList;
use App\Services\Meta\Apply\ChangeGateway;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Apply\MetaChangeGateway;
use App\Services\Meta\Apply\MetaTurnOff;
use App\Services\Meta\Changes\MetaChanges;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Decisions\Readers\AdFacts;
use App\Services\Meta\Decisions\Readers\OpsFacts;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use App\Services\Meta\MetaMetrics;
use App\Services\Meta\Upload\MetaWriter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// meta-ads-5 (la versión del botón Aprobar, .238): «Baja el presupuesto a $25,00 por día» (la escalera, regla 24, paso 2) se trababa
// cuando los gastos mínimos de los conjuntos prendidos no cabían en $25: Meta no deja que sumen más que el presupuesto de la
// campaña, y «Aprobar» se negaba («quita algún gasto mínimo primero»). Ahora la misión dice cuáles se quitan y «Aprobar y
// cambiar en Meta» los quita y después baja, todo junto. El orden es el que eligió el dueño (la opción A, que cuida la regla 29
// «A quién no»): primero los conjuntos que ya no muestran anuncios y los que la regla 29 ya manda quitar; si no alcanza, los
// batches que todavía se prueban, del más viejo al más nuevo; y solo si aún no alcanza, los que venden en tu C, el mejor al final.
//
// Los mismos 7 conjuntos de FlexiStep Caracas que MinSpendTest ($106,80 por día, C $4,87), con nombres propios: Pest carga los
// dos archivos en la misma corrida y PHP no deja declarar dos veces la misma función ni la misma constante.

const PISO_CCS = '120000000000000228';

/** Los ad sets de la campaña: [nombre, gasto mínimo, creado, gasto y compras de su anuncio, anuncio prendido]. */
function pisoSets(): array
{
    return [
        'f1' => ['B0090 FLEX', 5.0, '2026-10-07 10:00:00', 300.0, 80, true],  // PROVEN, el mejor ($3,75)
        'f2' => ['B0095 FLEX', 5.0, '2026-10-12 10:00:00', 100.0, 16, true],  // intermedio
        'f3' => ['B0098 FLEX', 5.0, '2026-10-23 10:00:00', 60.0, 14, true],   // PROVEN, vende en la C ($4,29)
        'f4' => ['B0100 FLEX', 5.0, '2026-10-26 10:00:00', 3.0, 0, true],     // sin datos, pero lleva 14 días
        'f5' => ['B0121 FLEX', 5.0, '2026-11-08 10:00:00', 6.0, 1, true],     // 2 días: todavía se prueba
        'f6' => ['B0099 FLEX', 0.0, '2026-10-23 10:00:00', 40.0, 9, true],    // sin mínimo
        'f7' => ['B0091 FLEX', 5.0, '2026-10-07 10:00:00', 50.0, 12, false],  // con mínimo, pero sin anuncios prendidos
    ];
}

/** Los mínimos de cada conjunto, cambiados ("f1" => 10.0); los que no se nombran quedan en $0. */
function pisoSetsCon(array $mins): array
{
    $sets = pisoSets();
    foreach ($sets as $id => $s) {
        $sets[$id][1] = (float) ($mins[$id] ?? 0.0);
    }

    return $sets;
}

function pisoVentanas(float $spend, float $purchases): array
{
    $t = MetaMetrics::sum([['spend' => $spend, 'purchases' => $purchases, 'impressions' => 14000, 'reach' => 10000]]);
    $x = ['totals' => $t, 'metrics' => MetaMetrics::compute($t)];

    return ['max' => $x, '7d' => $x, '3d' => $x, 'prev' => $x, 'yesterday' => $x];
}

function pisoMeta(array $sets): array
{
    $out = ['product' => ['id' => 1146, 'name' => 'FlexiStep® Tobillera', 'mode' => 'normal'], 'dates' => AdFacts::dates(),
        'campaigns' => [PISO_CCS => ['meta_id' => PISO_CCS, 'name' => 'FLEXISTEP | CCS | CBO | 21/09/2026', 'city_id' => 1, 'city' => 'Distrito Capital',
            'active' => true, 'daily_budget' => 106.8, 'target' => 4.87, 'break_even' => 7.21, 'target_source' => 'financial', 'target_no_cost' => false,
            'windows' => pisoVentanas(256.0, 80)]],
        'adsets' => [], 'ads' => [], 'creatives' => []];
    $n = 0;
    foreach ($sets as $id => [$name, $min, $created, $spend, $purchases, $on]) {
        $n++;
        $adId = '1200000000002280' . $n;
        $out['adsets'][$id] = ['meta_id' => $id, 'name' => $name, 'campaign_meta_id' => PISO_CCS, 'active' => true, 'missing' => false, 'batch_code' => null,
            'angle_code' => null, 'concept' => null, 'stage' => null, 'min_spend' => $min, 'created_time' => $created, 'windows' => []];
        $out['ads'][$adId] = ['id' => $n, 'meta_id' => $adId, 'name' => 'C05' . $n . '0 FLEX', 'campaign_meta_id' => PISO_CCS, 'adset_meta_id' => $id, 'creative_id' => $n,
            'creative_type' => 'video', 'video_length' => null, 'angle_code' => null, 'batch_code' => null, 'active' => $on, 'created_time' => $created,
            'windows' => pisoVentanas($spend, $purchases)];
        $out['creatives'][$n] = ['id' => $n, 'label' => 'C05' . $n . '0 FLEX', 'type' => 'video', 'status' => null, 'status_source' => null, 'angle_code' => null,
            'batch_code' => null, 'creative_code' => null, 'iteration_of' => null, 'ads' => [$adId]];
    }

    return $out;
}

function pisoDecide(?array $sets = null): array
{
    $facts = Mockery::mock(AdFacts::class);
    $facts->allows('load')->andReturn([1146 => pisoMeta($sets ?? pisoSets())]);
    $facts->allows('dailyHistory')->andReturn([]);
    $settings = Mockery::mock(DecisionSettings::class);
    $settings->allows('get')->andReturn(DecisionSettings::defaults());
    $ops = Mockery::mock(OpsFacts::class);
    $ops->allows('worth')->andReturn([]);
    $ops->allows('campaigns')->andReturn(['history_since' => '2026-10-01', 'today' => now()->toDateString(), 'yesterday' => now()->subDay()->toDateString(),
        'campaigns' => [PISO_CCS => ['daily' => [], 'budget_events' => [], 'status_events' => [], 'ad_pauses' => [], 'new_ads' => ['2026-11-08'], 'mins' => 30.0]]]);
    $ops->allows('products')->andReturn([1146 => ['price' => 25.0, 'price_change' => null, 'version' => null, 'bank' => ['codes' => [], 'ready' => [], 'launched' => []],
        'cities' => [1 => ['available' => true, 'stock' => 300, 'units_per_day' => 10.0, 'days_of_stock' => 30.0, 'sizes_out' => [], 'version' => null]]]]);

    return (new MetaDecisions($facts, $settings, $ops))->compute([1146])[1146];
}

/** Lo que pide quitar al bajar a $25,00, con esos conjuntos. */
function pisoQuita(?array $sets = null, ?array $f = null): ?array
{
    $d = pisoDecide($sets);

    return MetaDecisions::floorMins($f ?? pisoMeta($sets ?? pisoSets()), $d, PISO_CCS, $d['campaigns'][PISO_CCS]['numbers']['mins'], 25.0);
}

/** Las misiones del día con la ciudad en «Baja el presupuesto a $25,00 por día» (de $106,80), con o sin los mínimos que no caben. */
function pisoMisiones(?array $floorMins): array
{
    $facts = AnalysisFacts::build([1146 => pisoDecide()], ['campaigns' => [PISO_CCS => 'FLEXISTEP | CCS | CBO | 21/09/2026']]);
    $city = &$facts[0]['cities'][0];
    $city['action'] = array_merge($city['action'], ['key' => 'decrease', 'label' => 'Bajar al mínimo', 'tone' => 'warning', 'from' => 106.8, 'to' => 25.0, 'floor' => true,
        'reading' => 'Pasaron 2 días cerrados desde que entró el batch y no se recuperó.', 'proposal' => 'Bajar el presupuesto a $25,00 por día ($106,80 → $25,00).']);
    $city['numbers']['budget'] = 106.8;
    $city['numbers']['floor_mins'] = $floorMins;
    unset($city);

    return UrgentList::build($facts);
}

describe('meta-ads-5: cuáles gastos mínimos se quitan al bajar a $25 (MetaDecisions::floorMins)', function () {
    beforeEach(function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-10 09:00:00'));
    });

    it('a. el caso de siempre: los que no muestran anuncios y los que ya se probaron; con eso cabe', function () {
        $d = pisoDecide();
        $q = pisoQuita();

        expect($q['total'])->toBe(30.0)->and($q['to'])->toBe(25.0)->and($q['left'])->toBe(15.0)
            ->and(array_column($q['off'], 'adset'))->toBe(['B0091 FLEX', 'B0095 FLEX', 'B0100 FLEX'])
            ->and($q['off'][0])->toBe(['id' => 'f7', 'adset' => 'B0091 FLEX', 'min' => 5.0, 'why' => 'no le quedan anuncios corriendo'])
            ->and($q['off'][1])->toBe(['id' => 'f2', 'adset' => 'B0095 FLEX', 'min' => 5.0, 'why' => 'ya se probó (' . $d['adsets']['f2']['label'] . ')'])
            ->and($q['off'][2]['why'])->toBe('ya se probó (lleva 14 días prendido)')
            ->and($q['stay'])->toBe([['adset' => 'B0090 FLEX', 'min' => 5.0], ['adset' => 'B0098 FLEX', 'min' => 5.0], ['adset' => 'B0121 FLEX', 'min' => 5.0]]);
    });

    it('b. el mejor se cuida: primero el que todavía se prueba', function () {
        $q = pisoQuita(pisoSetsCon(['f1' => 10, 'f3' => 10, 'f5' => 10]));

        expect($q['total'])->toBe(30.0)->and($q['left'])->toBe(20.0)
            ->and(array_column($q['off'], 'adset'))->toBe(['B0121 FLEX'])
            ->and($q['off'][0]['why'])->toBe('todavía se prueba, pero con $25,00 no cabe')
            ->and(array_column($q['off'], 'adset'))->not->toContain('B0090 FLEX');
    });

    it('c. solo quedan los que venden en la C: primero el más caro, el mejor al final', function () {
        $q = pisoQuita(pisoSetsCon(['f1' => 15, 'f3' => 15]));
        expect(array_column($q['off'], 'adset'))->toBe(['B0098 FLEX'])
            ->and($q['off'][0]['why'])->toBe('vende en tu C, pero con $25,00 no cabe')
            ->and($q['left'])->toBe(15.0)
            ->and(array_column($q['stay'], 'adset'))->toBe(['B0090 FLEX']);

        $solo = pisoQuita(pisoSetsCon(['f1' => 30]));
        expect(array_column($solo['off'], 'adset'))->toBe(['B0090 FLEX'])
            ->and($solo['off'][0]['why'])->toBe('es el mejor, pero con $25,00 no cabe')
            ->and($solo['left'])->toBe(0.0);
    });

    it('d. si caben, no se quita nada', function () {
        expect(pisoQuita(pisoSetsCon(['f1' => 5, 'f3' => 5, 'f5' => 5])))->toBeNull();
    });

    it('e. «prendido» es lo mismo que cuenta «Aprobar»: también el que Meta todavía no muestra (en revisión)', function () {
        $f = pisoMeta(pisoSets());
        $f['adsets']['f8'] = ['meta_id' => 'f8', 'name' => 'B0130 FLEX', 'campaign_meta_id' => PISO_CCS, 'active' => false, 'status_on' => true, 'missing' => false,
            'batch_code' => null, 'angle_code' => null, 'concept' => null, 'stage' => null, 'min_spend' => 5.0, 'created_time' => '2026-11-09 10:00:00', 'windows' => []];
        $q = pisoQuita(null, $f);

        expect($q['total'])->toBe(35.0)->and($q['left'])->toBe(15.0)
            ->and(array_slice(array_column($q['off'], 'adset'), 0, 2))->toBe(['B0091 FLEX', 'B0130 FLEX'])
            ->and($q['off'][1]['why'])->toBe('Meta no lo está mostrando');

        // Apagado en Meta (status PAUSED): su mínimo no cuenta
        $f['adsets']['f8']['status_on'] = false;
        expect(pisoQuita(null, $f)['total'])->toBe(30.0);
    });

    it('f. el conjunto cuyos anuncios pierden aquí no dice «no le quedan anuncios corriendo»: siguen corriendo hasta que se apaguen', function () {
        $f = pisoMeta(pisoSets());
        $d = pisoDecide();
        // El creativo de B0095 FLEX pierde: su anuncio sigue prendido (active), pero liveSets ya no cuenta su conjunto
        $d['creatives'][2]['verdict']['key'] = 'loser';
        expect($f['ads']['12000000000022802']['active'])->toBeTrue();
        $q = MetaDecisions::floorMins($f, $d, PISO_CCS, $d['campaigns'][PISO_CCS]['numbers']['mins'], 25.0);

        expect(array_column($q['off'], 'why', 'adset'))->toMatchArray([
            'B0091 FLEX' => 'no le quedan anuncios corriendo',             // de verdad sin anuncios prendidos
            'B0095 FLEX' => 'sus anuncios pierden aquí (se apagan hoy)',
        ])
            ->and(array_column($q['off'], 'why'))->not->toContain('ya se probó (' . $d['adsets']['f2']['label'] . ')');
    });

    it('la decisión de bajar al mínimo lleva los que no caben a los números de la ciudad (y solo esa)', function () {
        $d = pisoDecide();
        // Aquí la campaña gana: no baja, y no se calcula
        expect($d['campaigns'][PISO_CCS]['action']['key'])->not->toBe('decrease')
            ->and($d['campaigns'][PISO_CCS]['numbers'])->toHaveKey('floor_mins')
            ->and($d['campaigns'][PISO_CCS]['numbers']['floor_mins'])->toBeNull();
    });
});

describe('meta-ads-5: la misión «Baja el presupuesto a $25,00 por día» con los mínimos que no caben', function () {
    beforeEach(function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-10 09:00:00'));
    });

    it('dice cuáles se quitan primero, los lleva a «Aprobar» y no saca aparte «Quita el gasto mínimo»', function () {
        $list = pisoMisiones(pisoQuita());
        $m = collect($list)->firstWhere('kind', 'decrease');

        expect($m['budget'])->toBe(['campaign' => PISO_CCS, 'from' => 106.8, 'to' => 25.0, 'floor' => true, 'mins' => [
            ['id' => 'f7', 'adset' => 'B0091 FLEX', 'min' => 5.0], ['id' => 'f2', 'adset' => 'B0095 FLEX', 'min' => 5.0], ['id' => 'f4', 'adset' => 'B0100 FLEX', 'min' => 5.0]]])
            ->and($m['steps'])->toHaveCount(3)
            ->and($m['steps'][1])->toBe('Primero quita el gasto mínimo de «B0091 FLEX», «B0095 FLEX» y «B0100 FLEX» ($5,00 cada uno): en cada conjunto, «Presupuesto y '
                . 'calendario» › «Límites de gasto del conjunto de anuncios», borra el mínimo diario y publica. Sin eso, Meta no deja bajar a $25,00.')
            ->and($m['steps'][2])->toBe('Cambia el presupuesto diario de $106,80 a $25,00 (−77 %).')
            ->and($m['detail'])->toContain('Los gastos mínimos de sus conjuntos prendidos suman $30,00 por día: con $25,00 no caben. Se quitan $15,00 y quedan $15,00.')
            ->toContain('«B0091 FLEX»: mínimo $5,00 · no le quedan anuncios corriendo.')
            ->toContain('Se quedan con su mínimo: «B0090 FLEX», «B0098 FLEX» y «B0121 FLEX».')
            ->toContain('Quitar un gasto mínimo no es un cambio grande: no frena la bajada.')
            ->and(collect($list)->where('kind', 'min_spend')->all())->toBe([]);
    });

    it('con montos distintos, cada nombre con el suyo; con uno solo, en singular', function () {
        $q = ['total' => 34.0, 'to' => 25.0, 'left' => 22.0, 'stay' => [['adset' => 'B0090 FLEX', 'min' => 22.0]],
            'off' => [['id' => 'f2', 'adset' => 'B0095 FLEX', 'min' => 4.0, 'why' => 'ya se probó (Intermedio)'], ['id' => 'f4', 'adset' => 'B0100 FLEX', 'min' => 8.0, 'why' => 'ya se probó (lleva 14 días prendido)']]];
        $m = collect(pisoMisiones($q))->firstWhere('kind', 'decrease');
        expect($m['steps'][1])->toStartWith('Primero quita el gasto mínimo de «B0095 FLEX» ($4,00) y «B0100 FLEX» ($8,00): en cada conjunto,');

        $uno = ['total' => 30.0, 'to' => 25.0, 'left' => 22.0, 'stay' => [['adset' => 'B0090 FLEX', 'min' => 22.0]],
            'off' => [['id' => 'f2', 'adset' => 'B0095 FLEX', 'min' => 8.0, 'why' => 'ya se probó (Intermedio)']]];
        $m = collect(pisoMisiones($uno))->firstWhere('kind', 'decrease');
        expect($m['steps'][1])->toBe('Primero quita el gasto mínimo de «B0095 FLEX» ($8,00): en ese conjunto, «Presupuesto y calendario» › «Límites de gasto del conjunto '
                . 'de anuncios», borra el mínimo diario y publica. Sin eso, Meta no deja bajar a $25,00.')
            ->and($m['detail'])->toContain('Se queda con su mínimo: «B0090 FLEX».');
    });

    it('sin los mínimos que no caben, la de bajar es la de siempre (2 pasos) y «Quita el gasto mínimo» sale aparte como hoy', function () {
        $list = pisoMisiones(null);
        $m = collect($list)->firstWhere('kind', 'decrease');

        expect($m['steps'])->toHaveCount(2)
            ->and($m['budget'])->toBe(['campaign' => PISO_CCS, 'from' => 106.8, 'to' => 25.0, 'floor' => true])
            ->and(collect($list)->where('kind', 'min_spend')->count())->toBe(1);
    });

    it('UrgentList::budget: con los números agrega los mínimos; sin ellos (como FloorLadderTest), igual que antes', function () {
        $budget = (new ReflectionClass(UrgentList::class))->getMethod('budget');
        $a = ['from' => 106.8, 'to' => 25.0, 'floor' => true];
        $n = ['floor_mins' => ['off' => [['id' => 'f7', 'adset' => 'B0091 FLEX', 'min' => 5.0, 'why' => 'no le quedan anuncios corriendo']]]];

        expect($budget->invoke(null, 'decrease', $a, PISO_CCS, false, $n))
            ->toBe(['campaign' => PISO_CCS, 'from' => 106.8, 'to' => 25.0, 'floor' => true, 'mins' => [['id' => 'f7', 'adset' => 'B0091 FLEX', 'min' => 5.0]]])
            ->and($budget->invoke(null, 'decrease', $a, PISO_CCS, false))->toBe(['campaign' => PISO_CCS, 'from' => 106.8, 'to' => 25.0, 'floor' => true])
            // una bajada normal (sin la marca) nunca lleva mínimos
            ->and($budget->invoke(null, 'decrease', ['from' => 40.0, 'to' => 32.0], PISO_CCS, false, $n))->toBe(['campaign' => PISO_CCS, 'from' => 40.0, 'to' => 32.0]);
    });
});

// «Aprobar y cambiar en Meta» con la base de datos: Solo Brillo Caracas en $90,00 por día, cuatro conjuntos con $9,00 de mínimo
// ($36,00); la misión baja a $25,00 quitando antes el de B0160 y el de B0164 (quedan $18,00).

/** Un Meta simulado que anota cada llamada y recuerda el mínimo de cada conjunto (en centavos). */
function metaPiso(array $mins = []): ChangeGateway
{
    return new class($mins) implements ChangeGateway {
        public array $calls = [];
        public int $budget = 9000;
        /** @var list<string> los conjuntos a los que Meta no les deja quitar el mínimo */
        public array $fail = [];
        /** @var list<string> los conjuntos que Meta no deja leer */
        public array $unreadable = [];

        public function __construct(public array $mins)
        {
            $this->mins += ['160' => 900, '164' => 900, '170' => 900, '180' => 900, '190' => 900];
        }

        public function campaign(string $campaignId): array
        {
            $this->calls[] = ['campaign'];

            return ['id' => $campaignId, 'name' => 'SOLO BRILLO | CCS | CBO', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'daily_budget' => (string) $this->budget, 'lifetime_budget' => null];
        }

        public function campaignBudget(string $campaignId, int $fromCents, int $toCents, bool $floor = false): void
        {
            $this->calls[] = ['campaignBudget', $fromCents, $toCents, $floor];
            $this->budget = $toCents;
        }

        public function scopes(): ?array
        {
            return ['ads_read', 'ads_management'];
        }

        public function read(string $objectId, string $fields): array
        {
            $this->calls[] = ['read', $objectId];
            if (in_array($objectId, $this->unreadable, true)) {
                throw new MetaApiException(MetaApiException::TIMEOUT, 'Meta no respondió a tiempo.');
            }

            return ['id' => $objectId, 'name' => "B0{$objectId}", 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'daily_min_spend_target' => (string) $this->mins[$objectId]];
        }

        public function status(string $objectId, string $status): void
        {
        }

        public function adsetMin(string $adsetId, int $cents): void
        {
            $this->calls[] = ['adsetMin', $adsetId, $cents];
            if (in_array($adsetId, $this->fail, true)) {
                throw new MetaApiException(MetaApiException::PERMISSION, 'Meta no dejó cambiar el conjunto.');
            }
            $this->mins[$adsetId] = $cents;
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

const PISO_KEY = '9:120300000000001:decrease';

function aprobarPiso(ChangeGateway $meta): MetaAction
{
    return (new MetaApply(fn () => $meta))->approve(MetaAnalysis::find(1), PISO_KEY, User::find(1));
}

function planPiso(ChangeGateway $meta): array
{
    return (new MetaApply(fn () => $meta))->plan(MetaAnalysis::find(1), PISO_KEY);
}

/** Lo que mandó a la campanita, en orden. */
function campanitaPiso(): array
{
    return Notification::sent(User::find(1), MetaWorkNotification::class)->map(fn ($n) => $n->toDatabase(User::find(1))['message'])->values()->all();
}

describe('meta-ads-5: «Aprobar y cambiar en Meta» quita los mínimos y después baja', function () {
    beforeEach(function () {
        Http::preventStrayRequests();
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
        // MetaTurnOff necesita el nombre y la cuenta de cada conjunto (para su conexión)
        Schema::create('meta_adsets', function ($t) {
            $t->id();
            $t->unsignedBigInteger('meta_ad_account_id')->nullable();
            $t->string('campaign_meta_id');
            $t->string('meta_id');
            $t->string('name')->nullable();
            $t->string('status')->nullable();
            $t->string('effective_status')->nullable();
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
            'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'meta' => json_encode(['daily_budget' => '9000'])]);
        foreach (['160', '164', '170', '180'] as $id) {
            DB::table('meta_adsets')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '120300000000001', 'meta_id' => $id, 'name' => "B0{$id}",
                'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'meta' => json_encode(['daily_min_spend_target' => '900'])]);
        }
        DB::table('meta_analyses')->insert(['id' => 1, 'date' => now(config('app.timezone'))->toDateString(), 'version' => 1, 'status' => 'ok', 'facts' => '[]',
            'urgent' => json_encode([['key' => PISO_KEY, 'product_id' => 9, 'city' => 'Distrito Capital', 'kind' => 'decrease', 'where' => 'Solo Brillo · Distrito Capital',
                'title' => 'Baja el presupuesto a $25,00 por día', 'budget' => ['campaign' => '120300000000001', 'from' => 90.0, 'to' => 25.0, 'floor' => true,
                    'mins' => [['id' => '160', 'adset' => 'B0160', 'min' => 9.0], ['id' => '164', 'adset' => 'B0164', 'min' => 9.0]]]]]),
            'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        MetaApply::setOn(true);
        Notification::fake();
    });

    it('quita los dos mínimos, después baja a $25,00 (con la marca de bajar al mínimo), y la misión queda hecha', function () {
        $meta = metaPiso();
        $action = aprobarPiso($meta);
        $min = MetaAction::where('mission_key', PISO_KEY . MetaTurnOff::MIN_SUFFIX)->first();

        expect($meta->calls)->toBe([['campaign'], ['read', '160'], ['read', '164'], ['adsetMin', '160', 0], ['read', '160'], ['adsetMin', '164', 0], ['read', '164'],
            ['campaignBudget', 9000, 2500, true], ['campaign']])
            ->and($action->mission_key)->toBe(PISO_KEY)->and($action->kind)->toBe('decrease')->and($action->status)->toBe('done')
            ->and($action->before)->toEqual(['budget' => 90])->and($action->after)->toEqual(['budget' => 25])
            ->and($min->kind)->toBe('min_off')->and($min->status)->toBe('done')->and($min->campaign_meta_id)->toBe('120300000000001')
            ->and(MetaAnalysis::find(1)->marks[PISO_KEY])->toMatchArray(['status' => 'done', 'by' => 'El sistema'])
            ->and(json_decode(DB::table('meta_adsets')->where('meta_id', '160')->value('meta'), true)['daily_min_spend_target'])->toBe('0')
            ->and(json_decode(DB::table('meta_adsets')->where('meta_id', '164')->value('meta'), true)['daily_min_spend_target'])->toBe('0')
            ->and(json_decode(DB::table('meta_adsets')->where('meta_id', '170')->value('meta'), true)['daily_min_spend_target'])->toBe('900')
            ->and(MetaApply::present($min)['text'])->toBe('Hecho en Meta por el sistema: se quitó el gasto mínimo de 2 conjuntos.')
            ->and(MetaApply::present($action)['text'])->toBe('Hecho en Meta por el sistema: $90,00 → $25,00 por día.')
            ->and(campanitaPiso())->toBe(['Presupuesto de «SOLO BRILLO | CCS | CBO» cambiado en Meta: $90,00 → $25,00 (antes se quitó el gasto mínimo de 2 conjuntos).']);
    });

    it('si Meta no quita uno, el presupuesto no se toca; «Volver a intentar» termina lo que falta y baja', function () {
        $meta = metaPiso();
        $meta->fail = ['164'];
        $action = aprobarPiso($meta);
        $min = MetaAction::where('mission_key', PISO_KEY . MetaTurnOff::MIN_SUFFIX)->first();

        expect($min->status)->toBe('partial')
            ->and($action->status)->toBe('failed')->and($action->error)->toStartWith('antes hay que quitar el gasto mínimo de «B0164»')
            ->and($action->error)->toBe('antes hay que quitar el gasto mínimo de «B0164» y Meta no lo quitó (Meta no dejó cambiar el conjunto)')
            ->and(array_column($meta->calls, 0))->not->toContain('campaignBudget')
            ->and(MetaApply::present($action)['can_retry'])->toBeTrue()
            ->and(MetaAnalysis::find(1)->marks)->toBeNull()
            ->and(campanitaPiso()[0])->toStartWith('No se pudo cambiar el presupuesto de «SOLO BRILLO | CCS | CBO»: antes hay que quitar el gasto mínimo de «B0164»')
            ->and(campanitaPiso()[0])->toEndWith('Ya se quitó el gasto mínimo de 1 conjunto.');

        // Meta ya deja: solo falta el de B0164, y después el presupuesto
        $meta->fail = [];
        $meta->calls = [];
        $action = aprobarPiso($meta);
        $min->refresh();

        expect(array_values(array_filter($meta->calls, fn ($c) => in_array($c[0], ['adsetMin', 'campaignBudget'], true))))
            ->toBe([['adsetMin', '164', 0], ['campaignBudget', 9000, 2500, true]])
            ->and($action->status)->toBe('done')->and($min->status)->toBe('done')
            // junta lo de antes con lo nuevo: el texto dice el total
            ->and(MetaApply::present($min)['text'])->toBe('Hecho en Meta por el sistema: se quitó el gasto mínimo de 2 conjuntos.')
            ->and(array_column($min->before['targets'], 'id'))->toBe(['160', '164'])
            ->and(campanitaPiso()[1])->toBe('Presupuesto de «SOLO BRILLO | CCS | CBO» cambiado en Meta: $90,00 → $25,00 (antes se quitó el gasto mínimo de 2 conjuntos).')
            ->and(MetaAction::count())->toBe(2);
    });

    it('lo que muestra el plan: los mínimos que se quitan, lo que queda y lo que se revisa', function () {
        $plan = planPiso(metaPiso());

        expect($plan['problems'])->toBe([])->and($plan['ready'])->toBeTrue()
            ->and($plan['mins'])->toBe([['id' => '160', 'name' => 'B0160', 'min' => 9.0, 'todo' => true, 'note' => null],
                ['id' => '164', 'name' => 'B0164', 'min' => 9.0, 'todo' => true, 'note' => null]])
            ->and($plan['mins_left'])->toBe(18.0)->and($plan['mins_fit'])->toBeTrue()
            ->and($plan['checks'])->toContain('Que, quitando los gastos mínimos de la misión, los que quedan quepan en el presupuesto nuevo.');
        // El plan solo lee
        expect(MetaAction::count())->toBe(0);
    });

    it('los «no»: los de sus otros conjuntos no caben, o uno no se pudo leer', function () {
        DB::table('meta_adsets')->whereIn('meta_id', ['170', '180'])->update(['meta' => json_encode(['daily_min_spend_target' => '1500'])]);
        $meta = metaPiso();

        $plan = planPiso($meta);
        expect($plan['problems'])->toBe(['Aun quitando los gastos mínimos de la misión, los de sus otros conjuntos suman $30,00: con $25,00 no caben. Vuelve a analizar.'])
            // Revisión: la ventana no dice «caben» a la vez que el "no" (solo lo dice con mins_fit)
            ->and($plan['mins_left'])->toBe(30.0)->and($plan['to'])->toBe(25.0)->and($plan['mins_fit'])->toBeFalse()->and($plan['ready'])->toBeFalse()
            ->and(fn () => aprobarPiso($meta))->toThrow(\Illuminate\Validation\ValidationException::class);
        expect(array_column($meta->calls, 0))->not->toContain('adsetMin')->not->toContain('campaignBudget')
            ->and(MetaAction::count())->toBe(0);

        DB::table('meta_adsets')->whereIn('meta_id', ['170', '180'])->update(['meta' => json_encode(['daily_min_spend_target' => '900'])]);
        $meta = metaPiso();
        $meta->unreadable = ['164'];
        expect(planPiso($meta)['problems'])->toBe(['No se pudo leer en Meta «B0164»: Meta no respondió a tiempo. Vuelve a intentarlo en unos minutos.']);
    });

    it('si los que quedan suman justo $25,00, caben: los decimales no inventan un "no" (medio centavo, como floorMins)', function () {
        // $0,01 + $16,03 + $8,96 = $25,00, pero sumados con decimales dan 25,000000000000004
        DB::table('meta_adsets')->where('meta_id', '170')->update(['meta' => json_encode(['daily_min_spend_target' => '1'])]);
        DB::table('meta_adsets')->where('meta_id', '180')->update(['meta' => json_encode(['daily_min_spend_target' => '1603'])]);
        DB::table('meta_adsets')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '120300000000001', 'meta_id' => '190', 'name' => 'B0190',
            'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'meta' => json_encode(['daily_min_spend_target' => '896'])]);
        $plan = planPiso(metaPiso());

        expect($plan['problems'])->toBe([])->and($plan['mins_fit'])->toBeTrue()->and($plan['ready'])->toBeTrue()
            ->and(\App\Services\Meta\Apply\ApplyRules::minsFit(25.0, 25.01))->toBeFalse()
            ->and(\App\Services\Meta\Apply\ApplyRules::minsFit(25.0, 0.0))->toBeTrue();
    });

    it('un conjunto prendido que Meta todavía no muestra (en revisión) también cuenta, igual que en la misión', function () {
        DB::table('meta_adsets')->insert(['meta_ad_account_id' => 5, 'campaign_meta_id' => '120300000000001', 'meta_id' => '190', 'name' => 'B0190',
            'status' => 'ACTIVE', 'effective_status' => 'IN_PROCESS', 'meta' => json_encode(['daily_min_spend_target' => '900'])]);
        $plan = planPiso(metaPiso());

        expect($plan['mins_left'])->toBe(27.0)
            ->and($plan['problems'])->toBe(['Aun quitando los gastos mínimos de la misión, los de sus otros conjuntos suman $27,00: con $25,00 no caben. Vuelve a analizar.']);

        // Uno apagado (status PAUSED) o que ya no está en Meta no cuenta
        DB::table('meta_adsets')->where('meta_id', '190')->update(['status' => 'PAUSED']);
        expect(planPiso(metaPiso())['mins_left'])->toBe(18.0);
    });

    it('si uno ya no tiene mínimo en Meta, se salta: solo se quita el otro', function () {
        $meta = metaPiso(['160' => 0]);
        $plan = planPiso($meta);
        expect($plan['mins'][0])->toMatchArray(['id' => '160', 'todo' => false, 'note' => 'Ya no tiene gasto mínimo'])->and($plan['problems'])->toBe([]);

        $meta->calls = [];
        expect(aprobarPiso($meta)->status)->toBe('done')
            ->and(array_values(array_filter($meta->calls, fn ($c) => $c[0] === 'adsetMin')))->toBe([['adsetMin', '164', 0]])
            ->and(campanitaPiso()[0])->toEndWith('(antes se quitó el gasto mínimo de 1 conjunto).');
    });

    it('si ninguno tiene ya mínimo en Meta, no se anota la fila de los mínimos', function () {
        expect(aprobarPiso(metaPiso(['160' => 0, '164' => 0]))->status)->toBe('done')
            ->and(MetaAction::count())->toBe(1)
            ->and(campanitaPiso())->toBe(['Presupuesto de «SOLO BRILLO | CCS | CBO» cambiado en Meta: $90,00 → $25,00.']);
    });

    it('la clave de los mínimos, mandada a mano, no es una misión', function () {
        expect(fn () => (new MetaApply(fn () => metaPiso()))->plan(MetaAnalysis::find(1), PISO_KEY . MetaTurnOff::MIN_SUFFIX))
            ->toThrow(\Illuminate\Validation\ValidationException::class, 'Esta misión no cambia un presupuesto.');
    });

    it('el Historial de cambios: los dos cambios de «Aprobar» salen como hechos por el sistema (lo aprobó Jose)', function () {
        aprobarPiso(metaPiso());
        $by = (fn () => self::bySystem(['120300000000001']))->call(new MetaChanges());

        expect($by)->toEqual(['120300000000001|' . now(config('app.timezone'))->toDateString() => ['min_off' => 'Jose', 'lower' => 'Jose']]);
    });

    it('con el Meta de verdad (simulado por HTTP): pone en 0 el mínimo de cada conjunto y después manda solo daily_budget a la campaña', function () {
        config(['services.meta.graph_version' => 'v26.0']);
        $state = ['120300000000001' => ['daily_budget' => '9000'], '160' => ['daily_min_spend_target' => '900'], '164' => ['daily_min_spend_target' => '900']];
        $sent = [];
        Http::fake(function (Request $r) use (&$state, &$sent) {
            $id = basename((string) parse_url($r->url(), PHP_URL_PATH));
            if (str_contains($r->url(), 'me/permissions')) {
                return Http::response(['data' => [['permission' => 'ads_read', 'status' => 'granted'], ['permission' => 'ads_management', 'status' => 'granted']]]);
            }
            if ($r->method() === 'POST') {
                $sent[] = [$id, $r->data()];
                $state[$id] = array_map('strval', $r->data()) + ($state[$id] ?? []);

                return Http::response(['success' => true]);
            }

            return Http::response(['id' => $id, 'name' => $id === '120300000000001' ? 'SOLO BRILLO | CCS | CBO' : "B0{$id}", 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE']
                + ($state[$id] ?? []));
        });
        $real = new MetaChangeGateway(new MetaClient('EAAtokenFalso228'), new MetaWriter('EAAtokenFalso228'));

        expect(aprobarPiso($real)->status)->toBe('done')
            ->and($sent)->toEqual([['160', ['daily_min_spend_target' => 0]], ['164', ['daily_min_spend_target' => 0]], ['120300000000001', ['daily_budget' => 2500]]]);
    });
});

// El «Historial de cambios» (MetaChanges): lo que hizo «Aprobar» sale como hecho por el sistema, y el mínimo quitado se une a la
// misión que lo pidió. La lista se guarda por gravedad ('decrease' antes que 'min_spend'): sin cuidarlo, un mínimo quitado el día
// de una bajada normal se uniría a «Baja el presupuesto…».
describe('meta-ads-5: el Historial de cambios', function () {
    it('el mínimo quitado va con «Quita el gasto mínimo» si salió ese día; con la bajada al mínimo, solo si ella lo pidió', function () {
        $today = now(config('app.timezone'))->toDateString();
        $normal = ['key' => '9:120300000000001:decrease', 'product_id' => 9, 'city' => 'Distrito Capital', 'kind' => 'decrease', 'title' => 'Baja el presupuesto a $32,00 por día',
            'budget' => ['campaign' => '120300000000001', 'from' => 40.0, 'to' => 32.0]];
        $piso = ['title' => 'Baja el presupuesto a $25,00 por día', 'budget' => ['campaign' => '120300000000001', 'from' => 90.0, 'to' => 25.0, 'floor' => true,
            'mins' => [['id' => '160', 'adset' => 'B0160', 'min' => 9.0]]]] + $normal;
        $quita = ['key' => '9:120300000000001:min_spend', 'product_id' => 9, 'city' => 'Distrito Capital', 'kind' => 'min_spend', 'title' => 'Quita el gasto mínimo de B0160'];
        $mission = fn (array $urgent, string $kind = 'min_off') => (fn () => $this->mission([$today => ['urgent' => $urgent, 'marks' => [], 'targets' => []]],
            ['kind' => $kind, 'campaign' => '120300000000001', 'date' => $today], 9, 'Distrito Capital'))->call(new MetaChanges());

        expect($mission([$normal, $quita])['kind'])->toBe('min_spend')
            ->and($mission([$piso, $quita])['kind'])->toBe('min_spend')
            ->and($mission([$piso])['title'])->toBe('Baja el presupuesto a $25,00 por día')
            ->and($mission([$normal]))->toBeNull()
            // una bajada se sigue uniendo a su misión, tenga o no mínimos
            ->and($mission([$normal], 'lower')['kind'])->toBe('decrease')
            ->and($mission([$piso], 'lower')['kind'])->toBe('decrease');
    });
});

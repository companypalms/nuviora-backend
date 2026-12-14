<?php

use App\Services\Meta\Analysis\AnalysisFacts;
use App\Services\Meta\Analysis\UrgentList;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Decisions\Readers\AdFacts;
use App\Services\Meta\Decisions\Readers\OpsFacts;
use App\Services\Meta\MetaMetrics;
use App\Services\Meta\Queue\DemandRules;

// .125 (dueño, 2026-11-09): "sí debemos establecer un límite para soltar producto, dependiendo de su CPA y si hicimos cambios y
// no mejoró"; del paso C de antes: "puede ser que la campaña se esté comenzando a recuperar e igual me la mande a apagar"; y
// "nunca podemos permitirnos perder dinero sin una razón buena justificada". FlexiStep en Aragua (C $5,01, BE $7,49), con sus
// 35 días de producción (del 5/10 al 8/11): la cuenta para pausar se reiniciaba con un día bueno y del 24/10 al 8/11 gastó $343
// y dejó −$29.

const SINGANAR_ARAGUA = '120000000000000111';
// Estas pruebas miden la regla de la .125 con sus números de entonces (14 días, 10×C, 2 batches); la .186 los bajó (abajo)
const SINGANAR_ANTES = ['chronic_days' => 14.0, 'chronic_min_cpa' => 10.0, 'drop_days' => 14.0, 'drop_min_batches' => 2.0];
const SINGANAR_CCS = '120000000000000112';

/** FlexiStep Aragua: gasto y compras por día, del 5/10 al 8/11 (los de producción). */
function singanarDias(): array
{
    $serie = '25.8/7 24.7/2 27.5/3 26/8 23.9/6 20.7/4 26.8/5 26.1/5 16.8/3 23.4/3 25.4/1 27.3/2 29.1/3 30.4/4 25.9/7 24.7/2 24.2/3 23.3/2 21.7/1 24.8/5 28.4/3 23.3/2 27.2/6 '
        . '29.5/4 21.3/5 13.3/1 32/4 26.7/2 18.4/2 3.1/2 0/0 0/0 29.4/1 42.7/3 23.2/2';
    $out = [];
    foreach (explode(' ', $serie) as $i => $day) {
        [$spend, $purchases] = explode('/', $day);
        $out[date('Y-m-d', strtotime("2026-10-05 +{$i} days"))] = ['spend' => (float) $spend, 'purchases' => (float) $purchases];
    }

    return $out;
}

/** Su historial hasta ayer: las veces que entraron anuncios nuevos (los de producción). */
function singanarHistorial(string $today, array $budget = []): array
{
    $new = ['2026-10-07', '2026-10-12', '2026-10-14', '2026-10-21', '2026-10-23', '2026-10-26', '2026-11-03', '2026-11-04', '2026-11-06'];

    return ['daily' => array_filter(singanarDias(), fn ($d) => $d < $today, ARRAY_FILTER_USE_KEY), 'budget_events' => $budget, 'status_events' => [], 'ad_pauses' => [],
        'new_ads' => array_values(array_filter($new, fn ($d) => $d < $today)), 'mins' => 8.0];
}

function singanarVentanas(float $spend, float $purchases): array
{
    $t = MetaMetrics::sum([['spend' => $spend, 'purchases' => $purchases, 'impressions' => 14000, 'reach' => 10000]]);
    $x = ['totals' => $t, 'metrics' => MetaMetrics::compute($t)];

    return ['max' => $x, '7d' => $x, '3d' => $x, 'prev' => $x, 'yesterday' => $x];
}

/** FlexiStep con Aragua (y, si se pide, Caracas): [gasto, compras] de 3 días de cada una. */
function singanarMeta(array $aragua3d, ?array $ccs3d = null, string $mode = 'normal', bool $extra = false): array
{
    $campaign = fn (string $id, string $name, int $cityId, string $city, float $budget, float $c, float $be, array $w) => ['meta_id' => $id, 'name' => $name, 'city_id' => $cityId, 'city' => $city,
        'active' => true, 'daily_budget' => $budget, 'target' => $c, 'break_even' => $be, 'target_source' => 'financial', 'target_no_cost' => false, 'windows' => singanarVentanas(...$w)];
    $out = ['product' => ['id' => 1146, 'name' => 'FlexiStep® Tobillera', 'mode' => $mode], 'dates' => AdFacts::dates(),
        'campaigns' => [SINGANAR_ARAGUA => $campaign(SINGANAR_ARAGUA, 'FLEXISTEP | MCAY | CBO | HV | CPA $3.1 | BE $4.7 | 21/09/2026', 3, 'Aragua', 25.0, 5.01, 7.49, $aragua3d)],
        'adsets' => [], 'ads' => [], 'creatives' => []];
    if ($ccs3d) {
        $out['campaigns'][SINGANAR_CCS] = $campaign(SINGANAR_CCS, 'FLEXISTEP | CCS | CBO | HV | CPA $3.1 | BE $4.7 | 21/09/2026', 1, 'Distrito Capital', 106.8, 4.87, 7.21, $ccs3d);
    }
    // Dos batches vivos en cada campaña, que ni ganan ni pierden (para que no haya nada que apagar ni que lanzar por "menos de 2")
    $n = 0;
    foreach (array_keys($out['campaigns']) as $campaignId) {
        foreach (['B0090 FLEX' => '2026-10-07 10:00:00', 'B0126 FLEX' => '2026-11-06 10:00:00'] + ($extra ? ['B0124 FLEX' => '2026-11-03 10:00:00'] : []) as $name => $created) {
            $n++;
            $setId = "s{$n}";
            $adId = '1200000000000011' . (20 + $n);
            $out['adsets'][$setId] = ['meta_id' => $setId, 'name' => $name, 'campaign_meta_id' => (string) $campaignId, 'active' => true, 'missing' => false, 'batch_code' => null,
                'angle_code' => null, 'concept' => null, 'stage' => null, 'min_spend' => 0.0, 'created_time' => $created, 'windows' => []];
            $out['ads'][$adId] = ['id' => $n, 'meta_id' => $adId, 'name' => "C04{$n}0 FLEX", 'campaign_meta_id' => (string) $campaignId, 'adset_meta_id' => $setId, 'creative_id' => $n,
                'creative_type' => 'video', 'video_length' => null, 'angle_code' => null, 'batch_code' => null, 'active' => true, 'created_time' => $created,
                'windows' => singanarVentanas(60.0, 10)];
            $out['creatives'][$n] = ['id' => $n, 'label' => "C04{$n}0 FLEX", 'type' => 'video', 'status' => null, 'status_source' => null, 'angle_code' => null,
                'batch_code' => null, 'creative_code' => null, 'iteration_of' => null, 'ads' => [$adId]];
        }
    }

    return $out;
}

/** Las decisiones de FlexiStep hoy. $bank: lo que hay listo en la banca; $ops: lo demás de OpsFacts::products. */
function singanarDecide(array $aragua3d, array $o = []): array
{
    $today = now()->toDateString();
    $meta = singanarMeta($aragua3d, $o['ccs3d'] ?? null, $o['mode'] ?? 'normal', $o['extra'] ?? false);
    $facts = Mockery::mock(AdFacts::class);
    $facts->allows('load')->andReturn([1146 => $meta]);
    $facts->allows('dailyHistory')->andReturn([]);
    $settings = Mockery::mock(DecisionSettings::class);
    $settings->allows('get')->andReturn(($o['settings'] ?? SINGANAR_ANTES) + DecisionSettings::defaults());
    $city = ($o['city'] ?? []) + ['available' => true, 'stock' => 300, 'units_per_day' => 10.0, 'days_of_stock' => 30.0, 'sizes_out' => [], 'version' => null];
    // Caracas gana: $40 por día con 10 compras
    $good = [];
    foreach (array_keys(singanarDias()) as $d) {
        $good[$d] = ['spend' => 40.0, 'purchases' => 10.0];
    }
    $ops = Mockery::mock(OpsFacts::class);
    $ops->allows('worth')->andReturn([]);
    $ops->allows('campaigns')->andReturn(['history_since' => '2026-10-01', 'today' => $today, 'yesterday' => now()->subDay()->toDateString(), 'campaigns' => [
        SINGANAR_ARAGUA => $o['history'] ?? singanarHistorial($today, $o['budget'] ?? []),
        SINGANAR_CCS => ['daily' => array_filter($o['ccs_daily'] ?? $good, fn ($d) => $d < $today, ARRAY_FILTER_USE_KEY), 'budget_events' => [], 'status_events' => [], 'ad_pauses' => [], 'new_ads' => [], 'mins' => 0.0]]]);
    $bank = $o['bank'] ?? [];
    $ops->allows('products')->andReturn([1146 => ['price' => 25.0, 'price_change' => null, 'version' => null, 'cities' => [1 => $city, 3 => $city],
        'dismissed' => $o['dismissed'] ?? [], 'bank' => ['codes' => $bank, 'ready' => $bank, 'launched' => []]] + (isset($o['phase']) ? ['phase' => $o['phase']] : [])]);

    return (new MetaDecisions($facts, $settings, $ops))->compute([1146])[1146];
}

function singanarMisiones(array $d): array
{
    return UrgentList::build(AnalysisFacts::build([1146 => $d], ['campaigns' => [SINGANAR_ARAGUA => 'FLEXISTEP | MCAY | CBO | HV | CPA $3.1 | BE $4.7 | 21/09/2026',
        SINGANAR_CCS => 'FLEXISTEP | CCS | CBO | HV | CPA $3.1 | BE $4.7 | 21/09/2026']]));
}

describe('.125: los últimos 14 días de una campaña (PHP puro)', function () {
    it('FlexiStep Aragua el 9/11: $290,10 y 34 compras ($8,53), con anuncios nuevos 4 veces', function () {
        // .187: también el último batch de esos días (el 6/11, con 2 días cerrados)
        expect(MetaDecisions::chronic(singanarHistorial('2026-11-09'), '2026-11-08', 14))
            ->toBe(['days' => 14, 'spend' => 290.1, 'purchases' => 34.0, 'batches' => 4, 'lowered' => 0, 'last_batch' => ['date' => '2026-11-06', 'closed' => 2, 'name' => null]]);
    });

    it('cuenta las bajadas de presupuesto de esos días; una campaña con menos de 14 días gastando todavía no se mira', function () {
        $h = singanarHistorial('2026-11-09', [['at' => '2026-11-01 09:00:00', 'date' => '2026-11-01', 'from' => 25.0, 'to' => 20.0], ['at' => '2026-10-10 09:00:00', 'date' => '2026-10-10', 'from' => 30.0, 'to' => 25.0]]);
        expect(MetaDecisions::chronic($h, '2026-11-08', 14)['lowered'])->toBe(1);
        $young = ['daily' => array_slice(singanarDias(), -10, null, true), 'new_ads' => [], 'budget_events' => []];
        expect(MetaDecisions::chronic($young, '2026-11-08', 14))->toBeNull()
            ->and(MetaDecisions::chronic(['daily' => []], '2026-11-08', 14))->toBeNull();
    });
});

describe('.125: 14 días sin dejar dinero, y los últimos 3 tampoco', function () {
    it('.220: FlexiStep Aragua el 9/11: el batch del 6/11 ya tuvo sus 2 días y no se recuperó; ya está en $25: pausar la ciudad', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $d = singanarDecide([95.3, 6], ['bank' => ['B0130'], 'extra' => true]);
        $a = $d['campaigns'][SINGANAR_ARAGUA]['action'];

        expect($a['key'])->toBe('pause_city')
            ->and($a['reading'])->toBe('En 3 días gastó $95,30 y vendió a $15,88 por compra, en tu BE ($7,49) o encima. Pasaron 2 días cerrados desde que entró el batch '
                . '«B0126 FLEX» (06/11) y no se recuperó. Ya está en el mínimo ($25,00 por día).')
            ->and($a['proposal'])->toBe('Pausar la ciudad. Se vuelve a prender cuando haya 3 batches que nunca se publicaron ahí.');

        $m = collect(singanarMisiones($d))->firstWhere('kind', 'pause_city');
        expect($m)->toMatchArray(['group' => 'frenar', 'where' => 'FlexiStep · Aragua', 'title' => 'Pausa la campaña: 5 días sin dejar dinero',
            'why' => 'En 5 días gastó $95,30 a $15,88 por compra; tu límite es $7,49', 'money' => ['cut' => 25.0, 'add' => null]])
            ->and($m['detail'])->toContain($a['reading']);
    });

    it('.220: con un batch del 7/11 (1 día cerrado), primero se le da su segundo día: la misión es esperar', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $h = singanarHistorial('2026-11-09');
        $h['new_ads'][] = '2026-11-07';
        $d = singanarDecide([95.3, 6], ['bank' => ['B0130'], 'history' => $h, 'extra' => true]);
        $a = $d['campaigns'][SINGANAR_ARAGUA]['action'];

        expect($a['key'])->toBe('hold_prune')
            ->and($a['proposal'])->toBe('Esperar: se le dan 2 días cerrados al batch nuevo. Si el 10/11 sigue sin dejar dinero, toca pausar la ciudad. No tocar el presupuesto.');

        $m = collect(singanarMisiones($d))->firstWhere('kind', 'hold_prune');
        expect($m['title'])->toStartWith('Espera hasta el 10/11: el 07/11 entró un batch nuevo')->toEndWith('Si no, toca pausar la ciudad')
            ->and($m['why'])->toBe('En 5 días gastó $95,30 a $15,88 por compra; tu límite es $7,49')
            ->and(collect(singanarMisiones($d))->firstWhere('kind', 'pause_city'))->toBeNull();
    });

    it('.220: tu bajada a mano (el 7/11, $40 → $25) tiene sus 2 días antes de pausar', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $d = singanarDecide([95.3, 6], ['bank' => ['B0130'], 'extra' => true, 'budget' => [['at' => '2026-11-07 09:00:00', 'date' => '2026-11-07', 'from' => 40.0, 'to' => 25.0]]]);
        $a = $d['campaigns'][SINGANAR_ARAGUA]['action'];

        expect($a['key'])->toBe('hold_prune')->and($a['reading'])->toEndWith('El 07/11 bajaste el presupuesto de $40,00 a $25,00.')
            ->and($a['proposal'])->toBe('Esperar: se le dan 2 días cerrados con ese presupuesto. Si el 10/11 sigue sin dejar dinero, toca pausar la ciudad. No tocar el presupuesto.');
    });

    it('el 28/10 en los últimos 3 días vendía debajo del BE ($7,17): no se pausa, y dice que se está recuperando', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-28 00:30:00'));
        $d = singanarDecide([78.9, 11]);
        $c = $d['campaigns'][SINGANAR_ARAGUA];

        expect($c['action']['key'])->toBe('hold_prune')
            ->and(collect($c['notes'])->firstWhere('key', 'recovering')['text'])->toBe('En 14 días gastó $359,10 y vendió a $8,16 por compra (en tu BE o encima), pero en los últimos 3 días '
                . 'vende a $7,17, debajo del BE: no se pausa. Se vuelve a mirar cada día.');
    });

    it('una campaña que gana nunca cae en la regla: Caracas, con los mismos días', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $d = singanarDecide([95.3, 6], ['ccs3d' => [120.0, 30]]);

        expect($d['campaigns'][SINGANAR_CCS]['action']['key'])->toBe('scale')
            ->and(collect($d['campaigns'][SINGANAR_CCS]['notes'])->firstWhere('key', 'recovering'))->toBeNull();
    });
});

describe('.220: sin batch en la banca', function () {
    // Una campaña joven (10 días) que lleva 3 días en el BE o encima, a $25 por día
    $joven = function (int $bad) {
        $daily = [];
        for ($i = 10; $i >= 1; $i--) {
            $daily[date('Y-m-d', strtotime("2026-11-09 -{$i} days"))] = $i <= $bad ? ['spend' => 30.0, 'purchases' => 3.0] : ['spend' => 30.0, 'purchases' => 8.0];
        }

        return ['daily' => $daily, 'budget_events' => [], 'status_events' => [], 'ad_pauses' => [], 'new_ads' => [], 'mins' => 0.0];
    };

    it('a los 3 días sin dejar dinero, con un batch en la banca: primero el batch', function () use ($joven) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $a = singanarDecide([90.0, 9], ['history' => $joven(3), 'bank' => ['B0130'], 'extra' => true])['campaigns'][SINGANAR_ARAGUA]['action'];

        expect($a['key'])->toBe('intervene')
            ->and($a['proposal'])->toBe('Primero un batch nuevo: lanzar B0130 de la banca. Se le dan 2 días cerrados: si no se recupera, se pausa la ciudad. No tocar el presupuesto hoy.');
    });

    it('.221: sin nada para lanzar y ya en $25: no se pausa, se le pide un batch urgente al líder y se espera 3 días cerrados', function () use ($joven) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $d = singanarDecide([90.0, 9], ['history' => $joven(3), 'extra' => true]);
        $a = $d['campaigns'][SINGANAR_ARAGUA]['action'];

        // .225 (meta-ads-3): sin el pedido anotado, hoy se pide; los 3 días cuentan desde que esté en la cola del líder
        expect($a['key'])->toBe('hold_prune')
            ->and($a['ladder'])->toBe(['await' => true, 'days' => 3])
            ->and($a['reading'])->toEndWith('No hay batch en la banca para lanzar: hoy se le pide uno urgente al líder.');
        // el batch se pide de verdad, para hoy (antes decía "se le pide urgente" y no se pedía)
        expect(DemandRules::today($d))->toMatchArray(['today' => 1])
            ->and(array_values(DemandRules::today($d)['cities']))->toBe(['está en su límite o encima']);
        $m = collect(singanarMisiones($d))->firstWhere('kind', 'hold_prune');
        expect($m['title'])->toBe('Hoy se le pide un batch urgente al líder: los 3 días cerrados empiezan a contar desde que esté en su cola. No toques el presupuesto')
            ->and($m['ask'])->toBe(SINGANAR_ARAGUA)->and($m['ask_was'])->toBe('new')
            ->and(collect(singanarMisiones($d))->firstWhere('kind', 'pause_city'))->toBeNull();

        // con el pedido anotado el 09/11 (meta_batch_asks), como en la .221: espera sus 3 días cerrados desde ahí
        $h = $joven(3) + ['ask' => ['status' => 'asked', 'asked_on' => '2026-11-09', 'creative_batch_id' => 201]];
        $d = singanarDecide([90.0, 9], ['history' => $h, 'extra' => true]);
        expect($d['campaigns'][SINGANAR_ARAGUA]['action']['ladder'])->toMatchArray(['await' => true, 'since' => '2026-11-09', 'until' => '2026-11-13'])
            ->and(DemandRules::today($d))->toMatchArray(['today' => 1]);
        $m = collect(singanarMisiones($d))->firstWhere('kind', 'hold_prune');
        expect($m['title'])->toBe('Espera hasta el 13/11: el 09/11 se le pidió un batch urgente al líder y se le dan 3 días cerrados para ver si llega. Si no, toca pausar la ciudad')
            // revisión de la .225: también lleva la marca, con lo que leyó el análisis (si hoy lo descartas, «Tu día en Meta Ads» lo dice)
            ->and($m['ask'])->toBe(SINGANAR_ARAGUA)->and($m['ask_was'])->toBe('asked:2026-11-09');
    });

    it('.225, el tope: el pedido bloqueado desde el 01/11 (producto Malo) y 7 días cerrados sin dejar dinero: «Pausa la campaña»; con 0, nunca', function () use ($joven) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $malo = \App\Services\Meta\Queue\BatchAsks::MALO;
        // del 02 al 08/11: $30 por día y 3 compras ($10,00; BE $7,49): dejó −$52,71
        $h = $joven(10) + ['ask' => ['status' => 'blocked', 'blocked_reason' => $malo, 'blocked_on' => '2026-11-08', 'blocked_since' => '2026-11-01']];
        $d = singanarDecide([90.0, 9], ['history' => $h, 'extra' => true]);
        $a = $d['campaigns'][SINGANAR_ARAGUA]['action'];

        expect($a['key'])->toBe('pause_city')
            ->and($a['reading'])->toContain("Lleva 7 días cerrados con el batch urgente bloqueado: no se pudo pedir al líder porque {$malo}. En esos días gastó \$210,00")
            ->and($a['reading'])->toContain('no dejó dinero (perdió unos $52,71)');
        $m = collect(singanarMisiones($d))->firstWhere('kind', 'pause_city');
        expect($m)->toMatchArray(['group' => 'frenar', 'title' => 'Pausa la campaña: 7 días sin poder pedir su batch y sin dejar dinero', 'money' => ['cut' => 25.0, 'add' => null]])
            ->and($m)->not->toHaveKey('ask');
        // revisión de la .225: si no la aplicaste y lleva 9 días cerrados, el título dice 9 (no el tope)
        $d9 = $d;
        $d9['campaigns'][SINGANAR_ARAGUA]['action']['blocked_cap']['closed'] = 9;
        expect(collect(singanarMisiones($d9))->firstWhere('kind', 'pause_city')['title'])->toBe('Pausa la campaña: 9 días sin poder pedir su batch y sin dejar dinero');

        // con 0 en «Reglas», sigue esperando y lo dice
        $d = singanarDecide([90.0, 9], ['history' => $h, 'extra' => true, 'settings' => ['batch_blocked_max_days' => 0.0] + SINGANAR_ANTES]);
        expect($d['campaigns'][SINGANAR_ARAGUA]['action']['key'])->toBe('hold_prune')
            ->and(collect(singanarMisiones($d))->firstWhere('kind', 'hold_prune')['title'])->toBe("No se pudo pedir el batch urgente al líder: {$malo}. Mientras tanto, la ciudad no se pausa")
            ->and(collect(singanarMisiones($d))->firstWhere('kind', 'hold_prune')['ask_was'])->toBe("blocked:{$malo}");
        // con 7 y 6 días cerrados, dice cuándo toca
        $h['ask']['blocked_since'] = '2026-11-02';
        $d = singanarDecide([90.0, 9], ['history' => $h, 'extra' => true]);
        expect(collect(singanarMisiones($d))->firstWhere('kind', 'hold_prune')['title'])
            ->toBe("No se pudo pedir el batch urgente al líder: {$malo}. Si el 10/11 sigue así y sin dejar dinero, toca pausar la ciudad");
    });
});

describe('.125: el producto entero sin dejar dinero es una misión para decidir', function () {
    // Caracas también pierde: $40 por día con 5 compras ($8,00; BE $7,21)
    $bad = fn () => array_map(fn ($r) => ['spend' => 40.0, 'purchases' => 5.0], singanarDias());
    $pierde = fn (array $o = []) => singanarDecide([95.3, 6], ['ccs3d' => [120.0, 15], 'ccs_daily' => $bad(), 'extra' => true] + $o);

    it('sus dos ciudades 14 días sin dejar dinero y 2 batches nuevos en ese tiempo: "Decide si sueltas FlexiStep"', function () use ($pierde) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $d = $pierde();

        expect($d['plan']['drop'])->toMatchArray(['days' => 14, 'spend' => 850.1, 'purchases' => 104.0, 'profit' => -90.74, 'batches' => 2])
            ->and($d['plan']['drop']['cities'])->toBe([['city' => 'Aragua', 'spend' => 290.1, 'purchases' => 34.0, 'be' => 7.49],
                ['city' => 'Distrito Capital', 'spend' => 560.0, 'purchases' => 70.0, 'be' => 7.21]]);

        $m = collect(singanarMisiones($d))->firstWhere('kind', 'drop_product');
        expect($m)->toMatchArray(['key' => '1146:drop_product', 'group' => 'frenar', 'where' => 'FlexiStep',
            'title' => 'Decide si sueltas FlexiStep: 14 días sin dejar dinero', 'why' => 'En 14 días gastó $850,10 y dejó −$90,74, con 2 batches nuevos', 'money' => null])
            ->and($m['steps'])->toBe(['Si lo sueltas: dile a tu asistente «pausa FlexiStep». Después te sale la misión de apagar sus campañas.',
                'Si le das otra oportunidad: dile a tu asistente «pon FlexiStep en testeo»: se piden batches de ángulos nuevos.',
                'Si prefieres esperar: toca «No estoy de acuerdo» y no te lo vuelvo a preguntar en 14 días.'])
            ->and($m['detail'][0])->toBe('Aragua: gastó $290,10 · 34 compras · $8,53 por compra · BE $7,49.')
            ->and(UrgentList::tally([$m], []))->toBe(['tasks' => 1, 'resolved' => 0]);
    });

    it('con "No estoy de acuerdo" no se vuelve a preguntar en 14 días; después, sí', function () use ($pierde) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));

        expect($pierde(['dismissed' => ['1146:drop_product' => '2026-11-05']])['plan']['drop'])->toBeNull()
            ->and($pierde(['dismissed' => ['1146:drop_product' => '2026-10-20']])['plan']['drop'])->not->toBeNull();
    });

    it('no sale si el producto deja dinero, si solo entró 1 batch, o si es nuevo', function () use ($bad) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        // Caracas gana (los $40 por día con 10 compras de siempre): entre las dos ciudades el producto deja dinero
        expect(singanarDecide([95.3, 6], ['ccs3d' => [120.0, 30], 'extra' => true])['plan']['drop'])->toBeNull()
            // pierde, pero en 14 días solo entró 1 batch: todavía no se hicieron cambios
            ->and(singanarDecide([95.3, 6], ['ccs3d' => [120.0, 15], 'ccs_daily' => $bad()])['plan']['drop'])->toBeNull();
        // un producto con menos de 14 días gastando
        $f = singanarMeta([95.3, 6], [120.0, 15], 'normal', true);
        $young = [SINGANAR_ARAGUA => ['daily' => array_slice(singanarDias(), -8, null, true)], SINGANAR_CCS => ['daily' => array_slice($bad(), -8, null, true)]];
        expect(MetaDecisions::dropProduct($f, $young, '2026-11-08', 14, 10, 2))->toBeNull();
    });
});

describe('.186: 5 días sin dejar dinero (primero un batch nuevo) y el producto en 7 días', function () {
    // Dueño, 2026-11-28: "no puede ser 14 días, deben ser menos, máximo 5 días. Claro, primero tenemos que tratar de recuperarla
    // con un batch nuevo, pero si no funciona se apaga"; y el producto, "tal vez en 7 días como máximo".
    // FlexiStep Aragua del 4 al 8/11: $95,30 y 6 compras ($15,88; BE $7,49), con anuncios nuevos el 4 y el 6/11.
    $nuevas = fn (array $o = []) => singanarDecide([95.3, 6], ['settings' => []] + $o);

    it('los números de la .186 siguen para la liquidación y para soltar un producto', function () {
        expect(DecisionSettings::defaults())->toMatchArray(['chronic_days' => 5.0, 'chronic_min_cpa' => 5.0, 'drop_days' => 7.0, 'drop_min_batches' => 1.0]);
    });

    it('.220: sin ningún batch nuevo desde que empezó a perder: primero lanzar uno', function () use ($nuevas) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $sinNuevos = singanarHistorial('2026-11-09');
        $sinNuevos['new_ads'] = ['2026-10-26'];
        $a = $nuevas(['history' => $sinNuevos, 'bank' => ['B0130'], 'extra' => true])['campaigns'][SINGANAR_ARAGUA]['action'];
        expect($a['key'])->toBe('intervene')
            ->and($a['reading'])->toEndWith('En estos días no entró ningún batch nuevo.')
            ->and($a['proposal'])->toStartWith('Primero un batch nuevo: lanzar B0130 de la banca. Se le dan 2 días cerrados');
    });

    it('.220: con 2 anuncios o menos corriendo (aquí, 2), no se pausa: se lanzan los batches de la banca', function () use ($nuevas) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $d = $nuevas(['bank' => ['B0130', 'B0131']]);
        $a = $d['campaigns'][SINGANAR_ARAGUA]['action'];
        expect($a['key'])->toBe('intervene')->and($a['launch'])->toBe(2)
            ->and($a['proposal'])->toBe('Lanzar B0130 y B0131 de la banca. No tocar el presupuesto hoy.')
            ->and($d['campaigns'][SINGANAR_ARAGUA]['numbers']['launch_min'])->toBe(2)
            ->and(collect(singanarMisiones($d))->firstWhere('kind', 'intervene')['title'])->toBe('Lanza B0130 y B0131');
    });

    it('el producto entero: 7 días sin dejar dinero con 1 batch nuevo ya es "decide si lo sueltas"', function () use ($nuevas) {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $bad = array_map(fn ($r) => ['spend' => 40.0, 'purchases' => 5.0], singanarDias());
        $d = $nuevas(['ccs3d' => [120.0, 15], 'ccs_daily' => $bad, 'extra' => true]);

        expect($d['plan']['drop'])->toMatchArray(['days' => 7]);
        // .187: mientras el producto se testea, no (ahí decide la fase de testeo)
        expect($nuevas(['ccs3d' => [120.0, 15], 'ccs_daily' => $bad, 'extra' => true, 'phase' => 'testing'])['plan']['drop'])->toBeNull();
    });
});

describe('.188: en liquidación, cada ciudad según sus unidades', function () {
    // Dueño, 2026-11-28 (Comprimax): "que esté en liquidación solo significa que no conseguimos más de esos productos con los
    // proveedores. Pero si quedan bastantes unidades todavía en stock hay que tratar de ganarle las máximas unidades a esas, ahora,
    // cuando ya queden pocas, entonces sí se puede permitir que estén en BE". Eligió "pocas" = para menos de 7 días de ventas.

    it('con unidades de sobra (30 días de ventas): las reglas de siempre, también los encargos', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $h = singanarHistorial('2026-11-09');
        $h['new_ads'] = ['2026-10-26'];
        $d = singanarDecide([95.3, 6], ['mode' => 'liquidation', 'settings' => [], 'history' => $h, 'bank' => ['B0130'], 'extra' => true]);
        $c = $d['campaigns'][SINGANAR_ARAGUA];

        // 5 días sin dejar dinero y ningún batch nuevo: primero un batch, como en un producto activo
        expect($c['action']['key'])->toBe('intervene')->and($c['action']['proposal'])->toStartWith('Primero un batch nuevo: lanzar B0130 de la banca.')
            ->and($c['numbers']['mode'])->toBe('normal')
            ->and(collect($c['notes'])->firstWhere('key', 'liquidation_open')['text'])->toBe('Quedan 300 unidades (unos 30 días de ventas): reglas de siempre, para ganarle lo máximo a cada unidad.')
            ->and($d['product']['liquidation_open'])->toBeTrue()
            ->and($d['plan']['next_work'])->not->toContain('En liquidación: sin creativos nuevos.');
        expect(collect(singanarMisiones($d))->firstWhere('kind', 'intervene')['title'])->toBe('Lanza B0130');
    });

    it('con pocas unidades (3 días de ventas): se acepta el BE; más de un 10 % encima en 5 días, se pausa', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $pocas = ['city' => ['stock' => 30, 'days_of_stock' => 3.0]];
        // del 4 al 8/11: $95,30 con 6 compras ($15,88; BE $7,49): pausar, sin pedir batch
        $d = singanarDecide([95.3, 6], ['mode' => 'liquidation', 'settings' => [], 'bank' => ['B0130']] + $pocas);
        $a = $d['campaigns'][SINGANAR_ARAGUA]['action'];
        expect($a['key'])->toBe('pause_city')
            ->and($a['reading'])->toBe('En liquidación y con pocas unidades: en 5 días gastó $95,30 y vendió a $15,88 por compra, más de un 10 % encima de tu BE ($7,49).')
            ->and($a['proposal'])->toBe('Pausar la ciudad: con pocas unidades se acepta vender en el BE, pero no perder dinero.')
            ->and($d['campaigns'][SINGANAR_ARAGUA]['numbers']['mode'])->toBe('liquidation')
            ->and(collect($d['campaigns'][SINGANAR_ARAGUA]['notes'])->firstWhere('key', 'liquidation_low')['text'])
            ->toBe('Quedan 30 unidades (unos 3 días de ventas): se acepta vender en el BE, sin creativos nuevos ni subidas. Si en 5 días está más de un 10 % encima del BE, se pausa.')
            ->and($d['product']['liquidation_open'])->toBeFalse()
            ->and(collect(singanarMisiones($d))->firstWhere('kind', 'pause_city')['title'])->toBe('Pausa la campaña: 5 días sin dejar dinero');
        // apenas encima del BE (5 días a $7,94, 6 % encima): se aguanta, solo se apagan los que pierden
        $h = singanarHistorial('2026-11-09');
        $h['daily']['2026-11-04'] = ['spend' => 0.0, 'purchases' => 6.0];
        $b = singanarDecide([95.3, 12], ['mode' => 'liquidation', 'settings' => [], 'history' => $h] + $pocas)['campaigns'][SINGANAR_ARAGUA]['action'];
        expect($b['key'])->toBe('hold_prune')->and($b['reading'])->toBe('En liquidación y en el break-even o encima.');
    });

    it('sin unidades para medir los días (no vende): cuenta como con unidades de sobra', function () {
        expect(MetaDecisions::liquidationOpen(['stock' => 12, 'days_of_stock' => null], DecisionSettings::defaults()))->toBeTrue()
            ->and(MetaDecisions::liquidationOpen(['stock' => 0, 'days_of_stock' => null], DecisionSettings::defaults()))->toBeFalse()
            ->and(MetaDecisions::liquidationOpen(['stock' => 40, 'days_of_stock' => 6.9], DecisionSettings::defaults()))->toBeFalse()
            ->and(MetaDecisions::liquidationOpen(['stock' => 40, 'days_of_stock' => 7.0], DecisionSettings::defaults()))->toBeTrue()
            ->and(DecisionSettings::defaults())->toMatchArray(['liquidation_low_days' => 7.0, 'liquidation_be_margin_pct' => 10.0, 'min_live_creatives' => 4.0]);
    });
});

describe('.188: una ciudad con pocos creativos prendidos pide un batch', function () {
    // Dueño, 2026-11-28: "si dejamos toda la campaña en manos de solamente 2 o 3 creativos, pues realmente no le estamos dando
    // suficiente variedad a Meta para que tome decisiones"
    $n = fn (array $o = []) => $o + ['live' => 2, 'live_creatives' => 3, 'min_creatives' => 4, 'offers' => [['code' => 'B0148', 'how' => 'bank']]];

    it('se mantiene con 2 batches vivos pero 3 creativos: lanzar 1 batch', function () use ($n) {
        expect(UrgentList::need('hold', $n(), 'normal'))->toBe(1)
            ->and(UrgentList::need('hold', $n(['live_creatives' => 4]), 'normal'))->toBe(0)
            ->and(UrgentList::need('hold', $n(['min_creatives' => 0]), 'normal'))->toBe(0);
        $d = ['product' => ['mode' => 'normal'], 'campaigns' => ['c1' => ['active' => true, 'city' => 'Carabobo',
            'action' => ['key' => 'hold', 'label' => 'Mantener'], 'numbers' => $n(['offers' => []])]]];
        expect(DemandRules::today($d))->toMatchArray(['today' => 1, 'cities' => ['Carabobo' => 'le quedan solo 3 creativos prendidos']])
            ->and(DemandRules::today($d)['why'])->toBe('a Carabobo le quedan solo 3 creativos prendidos: hace falta un batch nuevo hoy para volver a bajar el costo por compra y seguir escalando.');
    });

    it('no, si hoy hay otro cambio grande o algo que esperar: subir, una subida que se mide, la espera de 24 horas, sin stock, revivir un ganador o en pausa', function () use ($n) {
        expect(UrgentList::need('scale', $n(), 'normal'))->toBe(0)
            ->and(UrgentList::need('hold', $n(['raise_waiting' => true]), 'normal'))->toBe(0)
            ->and(UrgentList::need('hold', $n(), 'normal', true))->toBe(0)
            ->and(UrgentList::need('hold', $n(['stock_issue' => true]), 'normal'))->toBe(0)
            ->and(UrgentList::need('hold', $n(['revive' => ['ad' => 'x']]), 'normal'))->toBe(0)
            ->and(UrgentList::need('none', $n(), 'paused'))->toBe(0)
            ->and(UrgentList::need('hold', $n(), 'liquidation'))->toBe(0);
    });

    it('cuenta los creativos prendidos de la ciudad, sin los que se apagan hoy', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $c = singanarDecide([95.3, 6])['campaigns'][SINGANAR_ARAGUA]['numbers'];
        expect($c['live'])->toBe(2)->and($c['live_creatives'])->toBe(2)->and($c['min_creatives'])->toBe(4);
    });
});

describe('.125: producto en pausa con una campaña prendida', function () {
    it('la misión es apagarla, y no pide batches ni quitar mínimos', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $d = singanarDecide([95.3, 6], ['mode' => 'paused']);
        $a = $d['campaigns'][SINGANAR_ARAGUA]['action'];

        expect($a['label'])->toBe('Producto en pausa')
            ->and($a['reading'])->toBe('El producto está en pausa y esta campaña sigue prendida: gastó $95,30 en 3 días.');

        $list = singanarMisiones($d);
        expect(array_column($list, 'kind'))->toBe(['product_off'])
            ->and($list[0])->toMatchArray(['group' => 'frenar', 'where' => 'FlexiStep · Aragua', 'title' => 'Pausa la campaña: el producto está en pausa',
                'why' => 'Gastó $95,30 en 3 días con el producto en pausa', 'money' => ['cut' => 25.0, 'add' => null]])
            ->and($list[0]['steps'])->toBe(['Abre la campaña «FLEXISTEP | MCAY | CBO | HV | CPA $3.1 | BE $4.7 | 21/09/2026».', 'Apágala con el interruptor de la izquierda.']);
    });

    it('si ya no gasta, no hay nada que hacer', function () {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 00:30:00'));
        $d = singanarDecide([0.0, 0], ['mode' => 'paused']);

        expect($d['campaigns'][SINGANAR_ARAGUA]['action']['label'])->toBe('Nada')->and(singanarMisiones($d))->toBe([]);
    });
});

describe('.125: los datos de Meta son viejos', function () {
    it('con más de 6 horas sin leer Meta: un aviso; con menos, nada', function () {
        $i = UrgentList::stale('2026-11-08 17:05:00', '2026-11-09 00:30:00', 6);
        expect($i)->toMatchArray(['kind' => 'stale', 'group' => 'aviso', 'where' => 'Meta', 'key' => 'stale:2026-11-09'])
            ->and($i['title'])->toBe('La última lectura de Meta fue hace 7 horas (el 08/11 a las 17:05, hora de Venezuela): estas misiones pueden estar hechas con números viejos. '
                . 'Revisa la conexión en Meta Ads › Configuración y vuelve a analizar')
            ->and(UrgentList::stale('2026-11-09 00:05:00', '2026-11-09 00:30:00', 6))->toBeNull()
            ->and(UrgentList::stale(null, '2026-11-09 00:30:00', 6)['text'])->toBe('Meta todavía no se ha leído nunca.')
            // un aviso no cuenta como misión
            ->and(UrgentList::tally([$i], []))->toBe(['tasks' => 0, 'resolved' => 0]);
    });
});

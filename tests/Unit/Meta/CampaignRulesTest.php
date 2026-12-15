<?php

use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\Rules\CampaignRules;

// Etapa 5, paso 2b: qué hacer con cada campaña. C = 4 y BE = 5,70 son los del manual del dueño; los montos, los de su
// manual ($40 → $48, $40 → $32) y los de sus análisis (Caracas $39,60 → $43,56; Carabobo $25 → $30).

function campana(array $cambios = []): CampaignRules
{
    return new CampaignRules(array_merge(DecisionSettings::defaults(), $cambios));
}

function accion(array $in): array
{
    return campana()->action(array_merge(['c' => 4.0, 'be' => 5.70, 'mode' => 'normal', 'budget' => 40.0, 'spend3' => 30.0, 'purchases3' => 12,
        'cpa7' => 3.0, 'freq3' => 1.3, 'stock_ok' => true], $in));
}

describe('Escalar', function () {
    it('+20 % si el CPA de 3 días está un 25 % o más debajo de C ($40 → $48, el ejemplo del manual)', function () {
        $a = accion(['spend3' => 30, 'purchases3' => 12]);
        expect($a['key'])->toBe('scale')->and($a['to'])->toBe(48.0)->and($a['label'])->toBe('Subir $40,00 → $48,00');
    });

    it('.79: +15 % si está entre un 10 % y un 25 % debajo (Caracas $39,60 → $45,54)', function () {
        expect(accion(['budget' => 39.60, 'spend3' => 42, 'purchases3' => 12])['to'])->toBe(45.54);
    });

    it('.79: cuánto subir según qué tan debajo de C está el CPA de 3 días, nunca más del 20 % (los de hoy, 2/11)', function () {
        // FlexiStep Caracas $3,54 con C $5,39 (34 % debajo); Cervimax Caracas $3,36 con C $6,29 (47 %); ZenPulse Caracas $3,72 con C $3,96 (6 %)
        $hoy = fn (float $cpa, float $c, float $budget, int $p) => campana()->action(['c' => $c, 'be' => $c * 1.5, 'mode' => 'normal', 'budget' => $budget,
            'spend3' => $cpa * $p, 'purchases3' => $p, 'cpa7' => $cpa, 'freq3' => 1.2]);
        expect($hoy(3.54, 5.39, 51.60, 46)['to'])->toBe(61.92)
            ->and($hoy(3.36, 6.29, 30.0, 30)['to'])->toBe(36.0)
            ->and($hoy(3.72, 3.96, 30.0, 21)['to'])->toBe(33.0)
            ->and($hoy(3.36, 6.29, 30.0, 30)['reading'])->toBe('CPA 47 % debajo de C con 30 compras en 3 días.');
        // "el tope que podemos subir por 24 horas es 20 %, no más": ni cambiándolo en Reglas
        expect(CampaignRules::scalePct(1.0, 4.0, ['scale_big_pct' => 50.0] + DecisionSettings::defaults()))->toBe(20.0)
            ->and(DecisionSettings::normalize(['scale_big_pct' => 30])['scale_big_pct'])->toBe(20.0);
    });

    it('.79: el stock no frena la subida ni pide pausar: es un aviso en lo que se propone', function () {
        $a = accion(['stock_alert' => 'quedan 14 unidades (≈1,6 días de ventas): pide mercancía']);
        expect($a['key'])->toBe('scale')->and($a['proposal'])->toEndWith('Ojo: quedan 14 unidades (≈1,6 días de ventas): pide mercancía.');
        $z = accion(['spend3' => 30, 'purchases3' => 6, 'stock_alert' => 'sin stock en esta ciudad: pide al proveedor (no hace falta pausar)']);
        expect($z['key'])->toBe('hold_prune')->and($z['proposal'])->toContain('pide al proveedor (no hace falta pausar)');
        expect(accion(['mode' => 'paused', 'stock_alert' => 'sin stock'])['proposal'])->not->toContain('Ojo');
    });

    it('.79: dice cuando la C es la referencia de un producto nuevo', function () {
        expect(accion(['c_source' => 'name'])['data'])->toContain('BE $5,70 (referencia del nombre de la campaña)')
            ->and(accion(['c_source' => 'manual'])['data'])->toContain('(tu referencia)')
            ->and(accion(['c_source' => 'financial'])['data'])->not->toContain('referencia');
    });

    it('Carabobo $25 → $30', function () {
        expect(accion(['budget' => 25.0, 'spend3' => 30.8, 'purchases3' => 11])['to'])->toBe(30.0);
    });

    it('no escala sin volumen, con 7 días malos, si ya subió hoy o si entraron creativos hoy', function (array $in, string $why) {
        $a = accion($in);
        expect($a['key'])->toBe('hold')->and($a['reading'])->toContain($why);
    })->with([
        'Maracay: poco volumen' => [['purchases3' => 6, 'spend3' => 15], 'poco volumen'],
        '7 días encima del BE' => [['cpa7' => 6.0], 'la semana no acompaña'],
        // .187 (la revisión del 2026-11-28): la semana también en C o debajo, no solo debajo del BE
        '.187: 7 días entre C y el BE' => [['cpa7' => 4.5], 'la semana no acompaña: CPA de 7 días $4,50, encima de tu C ($4,00)'],
        'ya subió' => [['increased_24h' => true], 'últimas 24 horas'],
        'creativos de hoy' => [['new_ads_today' => true], 'creativos nuevos'],
        'liquidación' => [['mode' => 'liquidation'], 'liquidación'],
        '.101: pedidos esperando stock' => [['stock_waiting' => 55], 'hay 55 pedidos esperando stock en esta ciudad: no se sube hasta que llegue'],
        '.137: la ciudad sin stock' => [['stock_out' => true], 'no hay stock en esta ciudad: no se sube hasta que llegue'],
    ]);
});

describe('.123: la subida primero', function () {
    // Dueño, 2026-11-09: "la subida de presupuesto siempre va primero antes de meterle batches"; la frecuencia, "solo aviso"
    it('la frecuencia alta ya no frena la subida: es un aviso en lo que se propone', function () {
        $a = accion(['freq3' => 1.7]);
        expect($a['key'])->toBe('scale')->and($a['to'])->toBe(48.0)
            ->and($a['proposal'])->toBe('Subir 20 %: $40,00 → $48,00. La frecuencia está alta (1,7): es solo un aviso. Vigilar el CPA.')
            ->and(accion(['freq3' => 1.3])['proposal'])->toBe('Subir 20 %: $40,00 → $48,00. Vigilar CPA y frecuencia.');
    });

    it('Solo Brillo Caracas el 9/11 (CPA $4,13 con C $8,31, frecuencia 6,3): decía "Mantener: saturada", ahora sube $106 → $127,20', function () {
        $a = campana()->action(['c' => 8.31, 'be' => 13.76, 'mode' => 'normal', 'budget' => 106.0, 'spend3' => 450.0, 'purchases3' => 109, 'cpa7' => 4.9, 'freq3' => 6.26]);
        expect($a['key'])->toBe('scale')->and($a['label'])->toBe('Subir $106,00 → $127,20')
            ->and($a['proposal'])->toContain('La frecuencia está alta (6,3): es solo un aviso.');
    });

    it('lo demás sigue frenando: los pedidos esperando stock van antes que la frecuencia', function () {
        expect(accion(['freq3' => 6.26, 'stock_waiting' => 8])['key'])->toBe('hold');
    });
});

describe('.123: entre C y BE, un cambio grande a la vez', function () {
    // Dueño, 2026-11-09: "prioriza siempre el batch nuevo, si con el batch nuevo no vuelve a la normalidad entonces sí se le baja
    // el presupuesto. Pero solo un cambio grande a la vez. Meter un batch y tocar el presupuesto son dos cambios grandes".
    // ZenPulse Caracas: C $4,44, BE $7,61, $39,60 por día; la subió el 6/11 ($33,00 → $39,60) y el 9/11 entró B0118.
    $zen = fn (array $band, array $in = []) => campana()->action(array_merge(['c' => 4.44, 'be' => 7.61, 'mode' => 'normal', 'budget' => 39.60,
        'spend3' => 117.9, 'purchases3' => 18, 'cpa7' => 4.85, 'freq3' => 1.49, 'band' => $band], $in));
    $undo = ['date' => '2026-11-06', 'from' => 33.0, 'to' => 39.6];
    $batch = fn (int $closed) => ['date' => '2026-11-09', 'name' => 'B0118', 'closed' => $closed];

    it('.187: al entrar a la franja, primero podar y lanzar el batch, aunque los 7 días también estén encima de C (la .185 devolvía primero la subida)', function () use ($zen, $undo) {
        // dueño, 2026-11-28, eligió "Podar y lanzar": "lo de podar y lanzar se debe hacer mucho antes de que el producto toque el BE"
        $a = $zen(['batch' => null, 'lowered' => null, 'undo' => $undo]);
        expect($a['key'])->toBe('hold_prune')->and($a['proposal'])->toBe('Mantener, podar los caros y meter creativos.');
        // con el batch adentro y sus 3 días cerrados, se devuelve la subida; una de más de 20 % se devuelve en partes
        $b = $zen(['batch' => ['date' => '2026-11-09', 'name' => 'B0118', 'closed' => 3], 'lowered' => null, 'undo' => ['date' => '2026-11-06', 'from' => 25.0, 'to' => 39.6]]);
        expect($b['key'])->toBe('step_down')->and($b['to'])->toBe(31.68);
    });

    it('si solo fueron 3 días malos (los 7 días debajo de C): también primero el batch nuevo', function () use ($zen, $undo) {
        $a = $zen(['batch' => null, 'lowered' => null, 'undo' => $undo], ['cpa7' => 4.2]);
        expect($a['key'])->toBe('hold_prune')->and($a['proposal'])->toBe('Mantener, podar los caros y meter creativos.')->and($a)->not->toHaveKey('ladder');
        // un análisis de antes de la .123 (sin "band") sigue igual
        expect(accion(['spend3' => 30, 'purchases3' => 6])['proposal'])->toBe('Mantener, podar los caros y meter creativos.');
    });

    it('con el batch adentro, 3 días cerrados sin otro cambio: solo se apagan los que pierden', function () use ($zen, $undo, $batch) {
        $a = $zen(['batch' => $batch(1), 'lowered' => null, 'undo' => $undo], ['prune' => ['C0457 ZEN']]);
        expect($a['key'])->toBe('hold_prune')
            ->and($a['reading'])->toBe('Rentable pero no escalable: CPA entre C y el break-even. El 09/11 entró el batch «B0118».')
            ->and($a['proposal'])->toBe('Esperar: se le dan 3 días cerrados para ver si vuelve a C. Si el 13/11 sigue encima, toca devolver la subida del 06/11: $39,60 → $33,00. Apagar: C0457 ZEN.')
            ->and($a['ladder'])->toMatchArray(['hold' => true, 'since' => '2026-11-09', 'until' => '2026-11-13', 'days' => 3]);
    });

    it('la espera de 24 horas no pisa la de los 3 días', function () use ($zen, $undo, $batch) {
        $cool = ['what' => 'entró el batch «B0118»', 'at' => '2026-11-09 07:30:00', 'until' => '2026-11-10 07:30:00', 'hours' => 24.0];
        $a = $zen(['batch' => $batch(0), 'lowered' => null, 'undo' => $undo], ['recent_change' => $cool]);
        expect($a['proposal'])->toStartWith('Esperar: se le dan 3 días cerrados')->and($a)->not->toHaveKey('cooldown');
    });

    it('a los 3 días cerrados sigue encima de C: devolver la última subida ($39,60 → $33,00)', function () use ($zen, $undo, $batch) {
        $a = $zen(['batch' => $batch(3), 'lowered' => null, 'undo' => $undo]);
        expect($a['key'])->toBe('step_down')->and($a['label'])->toBe('Devolver la subida $39,60 → $33,00')
            ->and($a['from'])->toBe(39.6)->and($a['to'])->toBe(33.0)
            ->and($a['reading'])->toBe('Pasaron 3 días cerrados desde que entró el batch «B0118» (09/11) y sigue entre C y el break-even.')
            ->and($a['proposal'])->toBe('Devolver la subida del 06/11: $39,60 → $33,00. Si vuelve a C, se sube otra vez.');
    });

    it('sin una subida reciente que devolver: otro batch (lo eligió el dueño)', function () use ($zen, $batch) {
        $a = $zen(['batch' => $batch(3), 'lowered' => null, 'undo' => null]);
        expect($a['key'])->toBe('hold_prune')->and($a)->not->toHaveKey('ladder')
            ->and($a['reading'])->toBe('Rentable pero no escalable: CPA entre C y el break-even. Pasaron 3 días cerrados desde que entró el batch «B0118» (09/11) y no hay una subida reciente que devolver.')
            ->and($a['proposal'])->toBe('Mantener, podar los caros y meter otro batch.');
        // mientras espera, lo que sigue es otro batch
        expect($zen(['batch' => $batch(2), 'lowered' => null, 'undo' => null])['proposal'])->toContain('Si el 13/11 sigue encima, toca otro batch.');
    });

    it('después de devolver la subida: otros 3 días cerrados y, si sigue igual, otro batch', function () use ($zen) {
        $low = fn (int $closed) => ['date' => '2026-11-13', 'from' => 39.6, 'to' => 33.0, 'closed' => $closed];
        $a = $zen(['batch' => null, 'lowered' => $low(1), 'undo' => null], ['budget' => 33.0]);
        expect($a['key'])->toBe('hold_prune')->and($a['ladder']['hold'])->toBeTrue()
            ->and($a['reading'])->toEndWith('El 13/11 bajaste el presupuesto de $39,60 a $33,00.')
            ->and($a['proposal'])->toBe('Esperar: se le dan 3 días cerrados para ver si vuelve a C. Si el 17/11 sigue encima, toca otro batch.');
        $b = $zen(['batch' => null, 'lowered' => $low(3), 'undo' => null], ['budget' => 33.0]);
        expect($b)->not->toHaveKey('ladder')->and($b['proposal'])->toBe('Mantener, podar los caros y meter creativos.')
            ->and($b['reading'])->toEndWith('El 13/11 bajaste el presupuesto y sigue encima de C.');
    });

    it('devolver la subida también espera las 24 horas de otro cambio, y no es "en el break-even"', function () use ($zen, $undo, $batch) {
        $cool = ['what' => 'volviste a prender la campaña', 'at' => '2026-11-12 20:00:00', 'until' => '2026-11-13 20:00:00', 'hours' => 24.0];
        $a = $zen(['batch' => $batch(3), 'lowered' => null, 'undo' => $undo], ['recent_change' => $cool]);
        expect($a['key'])->toBe('wait')->and($a['cooldown']['held'])->toBe('devolver la subida');
        $u = campana()->urgency(['mode' => 'normal', 'healthy' => 1, 'cities' => ['step_down', 'scale']]);
        expect($u['level'])->toBe(2)->and($u['reasons'])->toBe([]);
    });

    it('en liquidación y en el BE o encima no cambia nada', function () use ($zen, $undo, $batch) {
        expect($zen(['batch' => $batch(3), 'lowered' => null, 'undo' => $undo], ['mode' => 'liquidation'])['key'])->toBe('hold')
            ->and($zen(['batch' => $batch(3), 'lowered' => null, 'undo' => $undo], ['spend3' => 150, 'purchases3' => 18, 'bank_ready' => ['B0130']])['key'])->toBe('intervene');
    });

    it('en Reglas se cambian los 3 días y los 14 días', function () use ($zen, $undo, $batch) {
        expect(DecisionSettings::defaults()['band_wait_days'])->toBe(3.0)->and(DecisionSettings::defaults()['band_undo_days'])->toBe(14.0);
        $a = campana(['band_wait_days' => 2.0])->action(['c' => 4.44, 'be' => 7.61, 'mode' => 'normal', 'budget' => 39.60, 'spend3' => 117.9, 'purchases3' => 18,
            'band' => ['batch' => $batch(2), 'lowered' => null, 'undo' => $undo]]);
        expect($a['key'])->toBe('step_down');
    });
});

describe('.220: la escalera de una campaña que no deja dinero en 3 días', function () {
    // Dueño, 11/12/2026: "si no está dando dinero en 3 días, deberíamos lanzar un batch nuevo. Si en los próximos 2 días no se
    // recupera, pues deberíamos bajar el presupuesto a $25 por día y darle 48 horas cerradas. Si todavía sigue sin ser rentable,
    // pues entonces ahí sí pausamos la campaña". FlexiStep Caracas del 08 al 10/12: $299,11 y 39 compras ($7,67; BE $6,00).
    $flexi = fn (array $in = []) => campana()->action(array_merge(['c' => 3.10, 'be' => 6.00, 'mode' => 'normal', 'budget' => 106.80, 'spend3' => 299.11,
        'purchases3' => 39, 'cpa7' => 6.77, 'freq3' => 1.5, 'streak_days' => 3, 'running' => 8], $in));
    $span = ['days' => 5, 'spend' => 541.75, 'purchases' => 80.0];
    $sinRecuperar = ['spend' => 190.27, 'purchases' => 24.0];   // $7,93
    $recupera = ['spend' => 150.0, 'purchases' => 30.0];        // $5,00
    $batch = fn (int $closed) => ['date' => '2026-12-07', 'closed' => $closed, 'name' => 'B0187 FASP'];
    $low = fn (int $closed, float $to = 30.0) => ['date' => '2026-12-11', 'closed' => $closed, 'from' => 106.80, 'to' => $to];
    $l = fn (array $x, ?array $recent = null) => ['ladder' => $x + ['span' => $span, 'recent' => $recent ?? $sinRecuperar]];

    it('1. sin batch nuevo desde que empezó a perder: primero el batch de la banca, sin tocar el presupuesto', function () use ($flexi, $l) {
        $a = $flexi($l(['batch' => null, 'lowered' => null]) + ['bank_ready' => ['B0187', 'B0175']]);
        expect($a['key'])->toBe('intervene')
            ->and($a['reading'])->toBe('En 3 días gastó $299,11 y vendió a $7,67 por compra, en tu BE ($6,00) o encima. En estos días no entró ningún batch nuevo.')
            ->and($a['proposal'])->toBe('Primero un batch nuevo: lanzar B0187 de la banca. Se le dan 2 días cerrados: si no se recupera, se baja el presupuesto a $25,00 por día. No tocar el presupuesto hoy.');
    });

    it('al batch se le dan 2 días cerrados; si en esos días se recuperó, no se toca', function () use ($flexi, $l, $batch, $span, $recupera) {
        $a = $flexi($l(['batch' => $batch(1), 'lowered' => null]) + ['prune' => ['C0410 FASP']]);
        expect($a['key'])->toBe('hold_prune')->and($a['chronic'])->toBe($span)
            ->and($a['ladder'])->toMatchArray(['hold' => true, 'since' => '2026-12-07', 'until' => '2026-12-10', 'days' => 2, 'next' => 'bajar el presupuesto a $25,00 por día'])
            ->and($a['reading'])->toBe('En 3 días gastó $299,11 y vendió a $7,67 por compra, en tu BE ($6,00) o encima. El 07/12 entró el batch «B0187 FASP».')
            ->and($a['proposal'])->toBe('Esperar: se le dan 2 días cerrados al batch nuevo. Si el 10/12 sigue sin dejar dinero, toca bajar el presupuesto a $25,00 por día. No tocar el presupuesto. Apagar: C0410 FASP.');
        $b = $flexi($l(['batch' => $batch(2), 'lowered' => null], $recupera));
        expect($b['key'])->toBe('hold')
            ->and($b['reading'])->toEndWith('Pero el 07/12 entró el batch «B0187 FASP» y en los últimos días cerrados vende a $5,00 por compra, debajo de tu BE: se está recuperando.');
    });

    it('2. si no se recuperó: bajar a $25 por día de una vez (la única bajada de más de un 20 %)', function () use ($flexi, $l, $batch) {
        $a = $flexi($l(['batch' => $batch(2), 'lowered' => null]));
        expect($a['key'])->toBe('decrease')->and($a['from'])->toBe(106.8)->and($a['to'])->toBe(25.0)->and($a['floor'])->toBeTrue()
            ->and($a['label'])->toBe('Bajar $106,80 → $25,00')
            ->and($a['reading'])->toEndWith('Pasaron 2 días cerrados desde que entró el batch «B0187 FASP» (07/12) y no se recuperó.')
            ->and($a['proposal'])->toBe('Bajar el presupuesto a $25,00 por día ($106,80 → $25,00). Es la única bajada de más de un 20 % de una vez. Se le dan 2 días cerrados: si sigue sin dejar dinero, se pausa la ciudad.');
        // sin batch en la banca: directo al mínimo (DemandRules le pide el batch al líder)
        $b = $flexi($l(['batch' => null, 'lowered' => null]));
        expect($b['key'])->toBe('decrease')->and($b['reading'])->toEndWith('No hay batch en la banca para lanzar: hoy se le pide uno urgente al líder.')
            // .233 (meta-ads-3): la marca para pedirlo de verdad, con los días de espera de «Reglas»
            ->and($b['ladder'])->toBe(['await' => true, 'days' => 3]);
        // .233: con el pedido ya anotado (el 13/12), lo dice
        $c = $flexi($l(['batch' => null, 'lowered' => null, 'asked' => ['date' => '2026-12-13', 'closed' => 0]]));
        expect($c['key'])->toBe('decrease')->and($c['reading'])->toEndWith('No hay batch en la banca: el 13/12 se le pidió uno urgente al líder.')
            ->and($c['ladder'])->toBe(['await' => true, 'days' => 3, 'asked' => '2026-12-13']);
        // ya en el mínimo: se salta la bajada
        expect($flexi($l(['batch' => $batch(2), 'lowered' => null]) + ['budget' => 25.0])['key'])->toBe('pause_city');
    });

    it('3. la bajada (también a mano, a $30) tiene sus 2 días; si no se recuperó, se pausa', function () use ($flexi, $l, $batch, $low, $span, $recupera) {
        $a = $flexi($l(['batch' => $batch(4), 'lowered' => $low(1)]) + ['budget' => 30.0]);
        expect($a['key'])->toBe('hold_prune')->and($a['ladder']['next'])->toBe('pausar la ciudad')
            ->and($a['reading'])->toEndWith('El 11/12 bajaste el presupuesto de $106,80 a $30,00.')
            ->and($a['proposal'])->toStartWith('Esperar: se le dan 2 días cerrados con ese presupuesto. Si el 14/12 sigue sin dejar dinero, toca pausar la ciudad.');
        $b = $flexi($l(['batch' => $batch(6), 'lowered' => $low(2)]) + ['budget' => 30.0]);
        expect($b['key'])->toBe('pause_city')->and($b['chronic'])->toBe($span)
            ->and($b['proposal'])->toBe('Pausar la ciudad. Se vuelve a prender cuando haya 3 batches que nunca se publicaron ahí.')
            ->and($b['reading'])->toEndWith('El 11/12 bajaste el presupuesto de $106,80 a $30,00 y en 2 días cerrados no volvió a dejar dinero (antes entró el batch «B0187 FASP», el 07/12).');
        // si con el presupuesto más bajo se recuperó, no se toca
        expect($flexi($l(['batch' => $batch(6), 'lowered' => $low(2)], $recupera) + ['budget' => 30.0])['key'])->toBe('hold');
    });

    it('con 2 anuncios o menos corriendo no se pausa mientras haya batches: se lanzan 2 (Comprimax Caracas)', function () {
        // Comprimax Caracas el 10/12: 1 anuncio corriendo, 4 rechazados por Meta y 25 apagados; B0164, B0173 y B0177 en la banca
        $comprimax = fn (array $in) => campana()->action(array_merge(['c' => 4.72, 'be' => 6.40, 'mode' => 'normal', 'budget' => 43.20, 'spend3' => 108.88,
            'purchases3' => 13, 'running' => 1, 'bank_ready' => ['B0164', 'B0173', 'B0177']], $in));
        $nada = ['batch' => null, 'lowered' => null, 'span' => null, 'recent' => null];
        $a = $comprimax(['ladder' => $nada]);
        expect($a['key'])->toBe('intervene')->and($a['launch'])->toBe(2)
            ->and($a['reading'])->toEndWith('Solo queda 1 anuncio corriendo (los demás están apagados, Meta los rechazó o se apagan hoy): no se juzga la campaña por tan pocos.')
            ->and($a['proposal'])->toBe('Lanzar B0164 y B0173 de la banca. No tocar el presupuesto hoy.');
        // aunque ya se haya bajado y pasaron sus días, mientras haya batches no se pausa
        $bajada = ['date' => '2026-12-06', 'closed' => 3, 'from' => 54.0, 'to' => 43.2];
        expect($comprimax(['ladder' => ['lowered' => $bajada] + $nada])['key'])->toBe('intervene');
        // sin batches: el mínimo mientras llegan; .221: en el mínimo se espera el batch urgente sus 3 días cerrados, y si no llega, se pausa
        $minimo = fn (int $asked) => ['bank_ready' => [], 'budget' => 25.0,
            'ladder' => ['lowered' => ['to' => 25.0, 'closed' => $asked] + $bajada, 'asked' => ['date' => '2026-12-06', 'closed' => $asked]] + $nada];
        expect($comprimax(['bank_ready' => [], 'ladder' => $nada])['key'])->toBe('decrease')
            ->and($comprimax($minimo(2))['key'])->toBe('hold_prune')
            ->and($comprimax($minimo(3))['key'])->toBe('pause_city');
        // con 3 corriendo, la escalera de siempre: un batch
        expect($comprimax(['running' => 3, 'ladder' => $nada])['proposal'])->toStartWith('Primero un batch nuevo: lanzar B0164 de la banca.');
    });

    it('con poco gasto en los 3 días todavía no se juzga; y bajar también espera las 24 horas de otro cambio', function () use ($flexi, $l, $batch) {
        expect($flexi(['spend3' => 8.0, 'purchases3' => 1])['key'])->toBe('wait');   // $8 < 3×C ($9,30)
        $cool = ['what' => 'entró el batch «B0187 FASP»', 'at' => '2026-12-10 14:00:00', 'until' => '2026-12-11 14:00:00', 'hours' => 24.0];
        $a = $flexi($l(['batch' => $batch(2), 'lowered' => null]) + ['recent_change' => $cool]);
        expect($a['key'])->toBe('wait')->and($a['cooldown']['held'])->toBe('bajar el presupuesto');
    });

    it('.233: una bajada que no dejó el presupuesto en $30 o menos no es el paso del mínimo: después del batch, se baja a $25', function () use ($flexi, $l, $batch) {
        // FlexiStep, de $106,80 a $96,12 a mano: MetaDecisions::ladder ya no la trae como «lowered»
        $a = $flexi($l(['batch' => $batch(2), 'lowered' => null]) + ['budget' => 96.12]);
        expect($a['key'])->toBe('decrease')->and($a['to'])->toBe(25.0)->and($a['floor'])->toBeTrue();
        expect(DecisionSettings::defaults()['floor_tested_max'])->toBe(30.0)
            ->and(DecisionSettings::normalize(['floor_tested_max' => 3])['floor_tested_max'])->toBe(30.0)
            ->and(DecisionSettings::normalize(['floor_tested_max' => 28])['floor_tested_max'])->toBe(28.0);
    });

    it('en Reglas: los $25, los 2 días, el 3×C y los 2 anuncios', function () {
        $d = DecisionSettings::defaults();
        expect([$d['floor_budget'], $d['floor_days'], $d['chronic_batch_days'], $d['ladder_min_cpa'], $d['few_running_ads'], $d['few_launch']])
            ->toBe([25.0, 2.0, 2.0, 3.0, 2.0, 2.0])
            ->and($d)->not->toHaveKey('pause_after_days')->and($d)->not->toHaveKey('decrease_after_days');
    });

    // De la .125, lo que sigue valiendo
    $flexiA = fn (array $in) => campana()->action(array_merge(['c' => 5.01, 'be' => 7.49, 'mode' => 'normal', 'budget' => 25.0, 'spend3' => 95.3, 'purchases3' => 6,
        'cpa7' => 11.68, 'freq3' => 1.68, 'streak_days' => 3], $in));

    it('tu protección: si en los últimos 3 días vende debajo del BE, no se toca', function () use ($flexiA) {
        // 27/10: $78,90 y 11 compras en 3 días = $7,17 (BE $7,49): entre C y BE
        expect($flexiA(['spend3' => 78.9, 'purchases3' => 11])['key'])->toBe('hold_prune');
    });

    it('los dos textos que confundían', function () use ($flexiA) {
        // "Rentable" con 0 compras
        $a = $flexiA(['spend3' => 8.0, 'purchases3' => 0]);
        expect($a['key'])->toBe('hold_prune')->and($a['reading'])->toBe('Sin compras en 3 días: gastó $8,00, menos de 2×C. Todavía no se puede juzgar.');
        // "Por ahora, nada" mientras otra misión mandaba a apagar un creativo ahí
        $cool = ['what' => 'subiste el presupuesto de $20,00 a $25,00', 'at' => '2026-11-08 20:00:00', 'until' => '2026-11-09 20:00:00', 'hours' => 24.0];
        expect($flexiA(['spend3' => 78.9, 'purchases3' => 11, 'recent_change' => $cool])['proposal'])->toStartWith('Por ahora, ningún cambio grande aquí. Los creativos nuevos, desde el 09/11 a las 20:00');
    });
});

describe('.221: nunca se pausa sin haberle dado su batch', function () {
    // Dueño, 11/12/2026, «Pausa la campaña: 3 días sin dejar dinero» en DrainBlast Carabobo: "quiero que al editor se le pida urgente
    // batchs para el drainblast. para que se recupere. y luego después de que esos batchs se muestren por 2 días se analiza qué se
    // hace" (eligió 1 batch y 3 días cerrados de espera). Del 08 al 10/12: $66,13 y 6 compras ($11,02; C $5,65, BE $8,83), en $25
    // por día desde el principio y sin nada en la banca
    $drain = fn (array $in = []) => campana()->action(array_merge(['c' => 5.65, 'be' => 8.83, 'mode' => 'normal', 'budget' => 25.0, 'spend3' => 66.13,
        'purchases3' => 6, 'cpa7' => 11.02, 'freq3' => 1.4, 'streak_days' => 1, 'running' => 4, 'bank_ready' => []], $in));
    $span = ['days' => 3, 'spend' => 66.13, 'purchases' => 6.0];
    $sigue = ['spend' => 44.5, 'purchases' => 4.0];      // $11,13
    $recupera = ['spend' => 40.0, 'purchases' => 6.0];   // $6,67
    $l = fn (array $x, int $asked = 0, ?array $recent = null) => ['ladder' => $x + ['batch' => null, 'lowered' => null, 'span' => $span, 'recent' => $recent ?? $sigue,
        'asked' => ['date' => '2026-12-11', 'closed' => $asked]]];

    it('en el mínimo y sin nada en la banca: no se pausa, se espera el batch que se le pide urgente al líder', function () use ($drain, $l, $span) {
        $a = $drain($l([]));
        expect($a['key'])->toBe('hold_prune')->and($a['chronic'])->toBe($span)
            ->and($a['ladder'])->toBe(['hold' => true, 'await' => true, 'what' => 'se le pidió un batch urgente al líder', 'since' => '2026-12-11', 'until' => '2026-12-15',
                'days' => 3, 'next' => 'pausar la ciudad', 'check' => 'llega', 'asked' => '2026-12-11'])
            ->and($a['reading'])->toBe('En 3 días gastó $66,13 y vendió a $11,02 por compra, en tu BE ($8,83) o encima. No hay batch en la banca para lanzar: el 11/12 se le pidió uno urgente al líder.')
            ->and($a['proposal'])->toBe('Esperar el batch: cuando llegue a la banca, se lanza y se le dan 2 días cerrados. Si el 15/12 todavía no llegó, toca pausar la ciudad. No tocar el presupuesto.');
        // sus 3 días cerrados: el 12, el 13 y el 14
        expect($drain($l([], 2))['key'])->toBe('hold_prune');
    });

    it('cuando llega a la banca: se lanza; se le dan 2 días cerrados y, si no se recuperó, recién ahí se pausa', function () use ($drain, $l, $recupera) {
        $a = $drain($l([]) + ['bank_ready' => ['B0201']]);
        expect($a['key'])->toBe('intervene')
            ->and($a['proposal'])->toBe('Primero un batch nuevo: lanzar B0201 de la banca. Se le dan 2 días cerrados: si no se recupera, se pausa la ciudad. No tocar el presupuesto hoy.');

        $lanzado = fn (int $closed) => ['batch' => ['date' => '2026-12-13', 'closed' => $closed, 'name' => 'B0201 DOL']];
        $b = $drain($l($lanzado(1), 3));
        expect($b['key'])->toBe('hold_prune')->and($b['ladder']['next'])->toBe('pausar la ciudad')->and($b['ladder'])->not->toHaveKey('await')
            ->and($b['proposal'])->toStartWith('Esperar: se le dan 2 días cerrados al batch nuevo. Si el 16/12 sigue sin dejar dinero, toca pausar la ciudad.');
        $c = $drain($l($lanzado(2), 4));
        expect($c['key'])->toBe('pause_city')
            ->and($c['reading'])->toEndWith('Pasaron 2 días cerrados desde que entró el batch «B0201 DOL» (13/12) y no se recuperó. Ya está en el mínimo ($25,00 por día).');
        expect($drain($l($lanzado(2), 4, $recupera))['key'])->toBe('hold');
    });

    it('si el batch no llega en 3 días cerrados, se pausa (salvo que se esté recuperando)', function () use ($drain, $l, $recupera) {
        $a = $drain($l([], 3));
        expect($a['key'])->toBe('pause_city')
            ->and($a['reading'])->toEndWith('El 11/12 se le pidió un batch urgente al líder y en 3 días cerrados no llegó. Ya está en el mínimo ($25,00 por día).')
            ->and($a['proposal'])->toBe('Pausar la ciudad. Se vuelve a prender cuando haya 3 batches que nunca se publicaron ahí.');
        $b = $drain($l([], 3, $recupera));
        expect($b['key'])->toBe('hold')
            ->and($b['reading'])->toEndWith('Pero en los últimos días cerrados vende a $6,67 por compra, debajo de tu BE: se está recuperando.');
    });

    it('una bajada sin batch (también a mano, a $30) ya es el paso del mínimo: no se vuelve a bajar, se espera el batch', function () use ($drain, $l) {
        $low = fn (int $closed) => ['lowered' => ['date' => '2026-12-11', 'closed' => $closed, 'from' => 60.0, 'to' => 30.0]];
        expect($drain($l($low(0)) + ['budget' => 30.0])['ladder'])->toMatchArray(['await' => true, 'until' => '2026-12-15']);
        // una bajada de después tiene igual sus 2 días (y el batch se sigue pidiendo)
        $late = ['lowered' => ['date' => '2026-12-13', 'closed' => 1, 'from' => 30.0, 'to' => 25.0]];
        $a = $drain($l($late, 3));
        expect($a['key'])->toBe('hold_prune')->and($a['ladder'])->toMatchArray(['await' => true, 'since' => '2026-12-13', 'until' => '2026-12-16']);
        $b = $drain($l(['lowered' => ['closed' => 2] + $late['lowered']], 4));
        expect($b['key'])->toBe('pause_city')
            ->and($b['reading'])->toEndWith('El 11/12 se le pidió un batch urgente al líder y en 4 días cerrados no llegó. El 13/12 bajaste el presupuesto de $30,00 a $25,00 y no volvió a dejar dinero.');
    });

    it('sin el día en que se pidió (sin historial), espera igual el batch', function () use ($drain) {
        $a = $drain(['ladder' => ['batch' => null, 'lowered' => null, 'span' => null, 'recent' => null]]);
        // .233 (meta-ads-3): hoy se pide de verdad; los días empiezan a contar desde que esté en la cola del líder
        expect($a['key'])->toBe('hold_prune')->and($a['ladder'])->toBe(['await' => true, 'days' => 3])
            ->and($a['reading'])->toEndWith('No hay batch en la banca para lanzar: hoy se le pide uno urgente al líder.')
            ->and($a['proposal'])->toStartWith('Esperar el batch: los 3 días cerrados empiezan a contar desde que el pedido esté en la cola del líder.');
        // los días son los de «Reglas» (antes quedaban fijos en 3)
        $b = campana(['batch_wait_days' => 4.0])->action(['c' => 5.65, 'be' => 8.83, 'mode' => 'normal', 'budget' => 25.0, 'spend3' => 66.13, 'purchases3' => 6,
            'running' => 4, 'bank_ready' => [], 'ladder' => ['batch' => null, 'lowered' => null, 'span' => null, 'recent' => null]]);
        expect($b['ladder'])->toBe(['await' => true, 'days' => 4])->and($b['proposal'])->toStartWith('Esperar el batch: los 4 días cerrados empiezan a contar');
    });

    it('.233: si de verdad no se pudo pedir (producto Malo, sin ángulo, sin ficha), lo dice y la ciudad no se pausa por eso', function () use ($drain, $span, $sigue) {
        $malo = 'el producto está Malo por su efectividad y no recibe encargos nuevos mientras decides en su misión';
        $bajada = ['date' => '2026-12-01', 'closed' => 10, 'from' => 60.0, 'to' => 25.0];
        $a = $drain(['ladder' => ['batch' => null, 'lowered' => $bajada, 'span' => $span, 'recent' => $sigue, 'asked' => null, 'blocked' => $malo]]);
        expect($a['key'])->toBe('hold_prune')
            ->and($a['ladder'])->toBe(['await' => true, 'days' => 3, 'blocked' => $malo])
            ->and($a['reading'])->toEndWith("No hay batch en la banca y no se pudo pedir uno urgente al líder: {$malo}.")
            ->and($a['proposal'])->toBe('Mientras no se pueda pedir, los días de espera no cuentan y la ciudad no se pausa por eso. En cuanto se arregle, el pedido sale solo '
                . 'con el siguiente análisis. No tocar el presupuesto.');
        // sin la bajada, en $25 desde el principio: igual
        expect($drain(['ladder' => ['batch' => null, 'lowered' => null, 'span' => $span, 'recent' => $sigue, 'blocked' => $malo]])['key'])->toBe('hold_prune');
    });

    it('en Reglas: 3 días cerrados de espera', function () {
        expect(DecisionSettings::defaults()['batch_wait_days'])->toBe(3.0);
    });

    // .233, el tope de «Reglas» (batch_blocked_max_days): una ciudad con el pedido urgente bloqueado no pierde dinero sin fin
    it('.233, el tope: bloqueada 7 días cerrados y sin dejar dinero, se pausa; si dejó dinero o se está recuperando, no; con 0, nunca', function () use ($drain, $span, $sigue, $recupera) {
        $malo = 'el producto está Malo por su efectividad y no recibe encargos nuevos mientras decides en su misión';
        // del 15 al 21/12: $25 por día y 2 compras ($12,50; BE $8,83)
        $bloq = fn (int $closed, float $spend = 175.0, float $purchases = 14.0, ?array $recent = null) => ['ladder' => ['batch' => null, 'lowered' => null, 'span' => $span,
            'recent' => $recent ?? $sigue, 'blocked' => $malo, 'blocked_for' => ['since' => '2026-12-14', 'closed' => $closed, 'spend' => $spend, 'purchases' => $purchases]]];

        // 6 días cerrados: sigue esperando, y dice cuándo toca pausar
        $a = $drain($bloq(6));
        expect($a['key'])->toBe('hold_prune')
            ->and($a['ladder'])->toBe(['await' => true, 'days' => 3, 'blocked' => $malo, 'blocked_until' => '2026-12-22'])
            ->and($a['proposal'])->toBe('Mientras no se pueda pedir, los días de espera del batch no cuentan. En cuanto se arregle, el pedido sale solo con el siguiente '
                . 'análisis. Si el 22/12 sigue sin poder pedirse y sin dejar dinero, toca pausar la ciudad (tu tope: 7 días cerrados). No tocar el presupuesto.');
        // 7 días cerrados y en esos días no dejó dinero: «Pausa la campaña»
        $b = $drain($bloq(7));
        expect($b['key'])->toBe('pause_city')
            ->and($b['reading'])->toEndWith("Lleva 7 días cerrados con el batch urgente bloqueado: no se pudo pedir al líder porque {$malo}. En esos días gastó \$175,00 y "
                . 'vendió a $12,50 por compra: no dejó dinero (perdió unos $51,38). Tu tope: 7 días cerrados.')
            ->and($b['proposal'])->toBe('Pausar la ciudad. Se vuelve a prender cuando haya 3 batches que nunca se publicaron ahí.')
            ->and($b['blocked_cap'])->toBe(['days' => 7, 'closed' => 7])
            // el pedido se sigue mirando: si se destraba, sale y la ciudad vuelve a esperar su batch
            ->and($b['ladder'])->toBe(['await' => true, 'days' => 3, 'blocked' => $malo]);
        // si en esos días dejó dinero ($100 y 14 compras: +$23,62), no se pausa
        expect($drain($bloq(10, 100.0, 14.0))['key'])->toBe('hold_prune');
        // si en los últimos días cerrados vende debajo del BE, tampoco
        expect($drain($bloq(10, recent: $recupera))['key'])->not->toBe('pause_city');
        // con 0 en «Reglas», nunca se pausa por esto (lo de antes)
        $c = campana(['batch_blocked_max_days' => 0.0])->action(['c' => 5.65, 'be' => 8.83, 'mode' => 'normal', 'budget' => 25.0, 'spend3' => 66.13, 'purchases3' => 6,
            'running' => 4, 'bank_ready' => []] + $bloq(30));
        expect($c['key'])->toBe('hold_prune')->and($c['ladder'])->not->toHaveKey('blocked_until')
            ->and($c['proposal'])->toStartWith('Mientras no se pueda pedir, los días de espera no cuentan y la ciudad no se pausa por eso.');
        expect(DecisionSettings::defaults()['batch_blocked_max_days'])->toBe(7.0)
            ->and(DecisionSettings::normalize(['batch_blocked_max_days' => 0])['batch_blocked_max_days'])->toBe(0.0)
            ->and(DecisionSettings::normalize(['batch_blocked_max_days' => 61])['batch_blocked_max_days'])->toBe(7.0);
    });

    it('revisión de la .233, el tope: la pausa lleva los días cerrados de verdad (para el título de la misión), no solo el tope', function () use ($drain, $span, $sigue) {
        $malo = 'el producto está Malo por su efectividad y no recibe encargos nuevos mientras decides en su misión';
        // del 13 al 21/12, sin aplicar la pausa de los 7 días: 9 días cerrados
        $a = $drain(['ladder' => ['batch' => null, 'lowered' => null, 'span' => $span, 'recent' => $sigue, 'blocked' => $malo,
            'blocked_for' => ['since' => '2026-12-12', 'closed' => 9, 'spend' => 225.0, 'purchases' => 18.0]]]);
        expect($a['key'])->toBe('pause_city')->and($a['blocked_cap'])->toBe(['days' => 7, 'closed' => 9])
            ->and($a['reading'])->toContain('Lleva 9 días cerrados con el batch urgente bloqueado');
    });

    it('revisión de la .233, el tope: ya pasado el tope, si no se pausa dice por qué (no una fecha que ya pasó)', function () use ($drain, $span, $sigue, $recupera) {
        $malo = 'el producto está Malo por su efectividad y no recibe encargos nuevos mientras decides en su misión';
        $bloq = fn (float $spend, float $purchases, array $recent) => ['ladder' => ['batch' => null, 'lowered' => null, 'span' => $span, 'recent' => $recent, 'blocked' => $malo,
            'blocked_for' => ['since' => '2026-12-14', 'closed' => 10, 'spend' => $spend, 'purchases' => $purchases]]];

        // 10 días cerrados (el tope, el 22/12, ya pasó) y en esos días dejó dinero ($100 y 14 compras: +$23,62)
        $a = $drain($bloq(100.0, 14.0, $sigue));
        expect($a['key'])->toBe('hold_prune')
            ->and($a['ladder'])->toBe(['await' => true, 'days' => 3, 'blocked' => $malo, 'blocked_over' => 'en esos días dejó dinero'])
            ->and($a['proposal'])->toBe('Mientras no se pueda pedir, los días de espera del batch no cuentan. En cuanto se arregle, el pedido sale solo con el siguiente '
                . 'análisis. Ya pasó tu tope (7 días cerrados), pero en esos días dejó dinero: no se pausa por eso. Se vuelve a mirar cada día. No tocar el presupuesto.')
            ->and(\App\Services\Meta\Analysis\UrgentList::waiting('hold_prune', null, null, $a['ladder']))
            ->toBe("No se pudo pedir el batch urgente al líder: {$malo}. Ya pasó tu tope, pero en esos días dejó dinero: por ahora no se pausa");
        // sin dejar dinero, pero en los últimos días cerrados vende debajo del BE
        $b = $drain($bloq(250.0, 20.0, $recupera));
        expect($b['key'])->toBe('hold_prune')->and($b['ladder']['blocked_over'])->toBe('en los últimos días cerrados vende debajo de tu BE (se está recuperando)')
            ->and($b['proposal'])->not->toContain('22/12');
    });

    // La ficha obligatoria (.238; dueño, 15/12/2026: "eso de no tiene ficha no me parece que deba tomarse en cuenta porque la ficha debe
    // ser una tarea que coloque yo"): la ficha que falta no cuenta para el tope; los otros motivos, sí
    it('la ficha obligatoria: bloqueada solo porque falta la ficha, nunca se pausa por el tope (aunque lleve días y pierda); sin ángulo o Malo, sí', function () use ($drain, $span, $sigue) {
        $bloq = fn (string $why, ?array $for = ['since' => '2026-12-12', 'closed' => 10, 'spend' => 250.0, 'purchases' => 20.0]) => ['ladder' => ['batch' => null,
            'lowered' => null, 'span' => $span, 'recent' => $sigue, 'blocked' => $why, 'blocked_for' => $for]];

        // sin ficha: 10 días cerrados bloqueada y perdiendo, y no se pausa; la misión dice que falta la ficha y remite a la tarea
        $a = $drain($bloq(\App\Services\Meta\Queue\BatchAsks::PROFILE));
        expect($a['key'])->toBe('hold_prune')
            ->and($a)->not->toHaveKey('blocked_cap')
            ->and($a['ladder'])->toBe(['await' => true, 'days' => 3, 'blocked' => \App\Services\Meta\Queue\BatchAsks::PROFILE])
            ->and($a['reading'])->toEndWith('No hay batch en la banca y no se pudo pedir uno urgente al líder: ' . \App\Services\Meta\Queue\BatchAsks::PROFILE . '.')
            ->and($a['reading'])->toContain('complétala con la tarea «Completa la ficha de …» de «Tu día»')
            ->and($a['proposal'])->toBe('La ficha que falta no cuenta para tu tope: los días de espera no cuentan y la ciudad no se pausa por eso. En cuanto '
                . 'completes la ficha, el pedido sale solo con el siguiente análisis. No tocar el presupuesto.')
            ->and(\App\Services\Meta\Analysis\UrgentList::waiting('hold_prune', null, null, $a['ladder']))
            ->toBe('No se pudo pedir el batch urgente al líder: ' . \App\Services\Meta\Queue\BatchAsks::PROFILE . '. La ficha no cuenta para tu tope: la ciudad no se pausa por eso');
        // también sin la cuenta del tope (como la arma ahora MetaDecisions::ladder) y con un texto viejo de la .233
        expect($drain($bloq(\App\Services\Meta\Queue\BatchAsks::PROFILE, null))['proposal'])->toStartWith('La ficha que falta no cuenta para tu tope')
            ->and($drain($bloq('falta la ficha del producto y no hay un creativo libre para variar: complétala en «Ficha del producto»'))['key'])->toBe('hold_prune');
        // sin ángulo, Malo, sin ciudad o descartado: el tope sí cuenta
        foreach ([\App\Services\Meta\Queue\BatchAsks::ANGLE, \App\Services\Meta\Queue\BatchAsks::MALO, \App\Services\Meta\Queue\BatchAsks::CITY,
            \App\Services\Meta\Queue\BatchAsks::discarded('2026-12-11')] as $why) {
            $b = $drain($bloq($why));
            expect($b['key'])->toBe('pause_city')->and($b['blocked_cap'])->toBe(['days' => 7, 'closed' => 10]);
        }
    });
});

describe('Entre C y BE, y en el break-even o encima', function () {
    it('entre C y BE: mantener y podar los perdedores', function () {
        $a = accion(['spend3' => 30, 'purchases3' => 6, 'prune' => ['C003 FASP']]);
        expect($a['key'])->toBe('hold_prune')->and($a['proposal'])->toContain('Apagar: C003 FASP');
    });

    it('en el BE o encima, sin batch nuevo: lanzar uno, sin tocar el presupuesto (.220: la escalera, arriba)', function () {
        $a = accion(['spend3' => 36, 'purchases3' => 6, 'streak_days' => 2, 'history_since' => '2026-10-30', 'bank_ready' => ['B0130']]);
        expect($a['key'])->toBe('intervene')->and($a['proposal'])->toContain('No tocar el presupuesto hoy');
    });

    it('producto en pausa, sin objetivo o sin gasto suficiente', function () {
        expect(accion(['mode' => 'paused'])['key'])->toBe('none')
            ->and(accion(['c' => null])['key'])->toBe('no_target')
            ->and(accion(['spend3' => 3, 'purchases3' => 0])['key'])->toBe('wait');
    });

    it('cuenta los días seguidos con el CPA de 3 días en el break-even o encima', function () {
        $daily = ['2026-10-24' => ['spend' => 10, 'purchases' => 4], '2026-10-25' => ['spend' => 10, 'purchases' => 4],
            '2026-10-26' => ['spend' => 10, 'purchases' => 2], '2026-10-27' => ['spend' => 12, 'purchases' => 1],
            '2026-10-28' => ['spend' => 12, 'purchases' => 1], '2026-10-29' => ['spend' => 12, 'purchases' => 2]];
        expect(CampaignRules::streak($daily, 5.70, '2026-10-29'))->toBe(['days' => 2, 'start' => '2026-10-28']);
    });
});

describe('Precio', function () {
    // FlexiStep, semana del 17 al 23-10: por entrega $23,14 + $4,26 de upsell, costos $7,37; 92 entregas por 195 compras de Meta
    $flexi = ['revenue' => 27.40 * 92, 'variable_costs' => 7.37 * 92, 'cogs' => 2.72 * 92, 'orders_delivered' => 92, 'purchases' => 195,
        'fixed_pct' => 10, 'target_type' => 'sales', 'target_pct' => 20];

    it('el precio mínimo con el CPA de hoy deja tu utilidad después de gastos fijos', function () use ($flexi) {
        expect(CampaignRules::minPrice($flexi, 23.14, 3.96))->toBe(18.26)
            ->and(CampaignRules::minPrice(['orders_delivered' => 0] + $flexi, 23.14, 3.96))->toBeNull();
    });

    // .140: "probar bajar de a $2 junto al escalado" se reemplazó por la recomendación del producto entero (PriceRulesTest)

    it('después de bajar: vigilar, y volver si quedó debajo del mínimo', function () {
        expect(campana()->priceWatch(['from' => 23.14, 'to' => 21.14], 18.26))->toContain('vigilar')->not->toContain('volver')
            ->and(campana()->priceWatch(['from' => 23.14, 'to' => 17.99], 18.26))->toContain('volver al precio anterior')
            ->and(campana()->priceWatch(null, 18.26))->toBeNull();
    });
});

describe('Presupuesto, urgencia y trabajo siguiente', function () {
    it('los mínimos de los ad sets y el presupuesto para batches nuevos', function () {
        expect(campana()->budgetNotes(40, 24, 0, 4)[0])->toContain('demasiado')
            ->and(campana()->budgetNotes(40, 18, 0, 4)[0])->toContain('revisar')
            ->and(campana()->budgetNotes(15, 0, 2, 4.0)[0])->toContain('entre $20,00 y $24,00')
            ->and(campana()->budgetNotes(40, 12, 0, 4))->toBe([])
            // .124: con los batches probados sin mínimo, "mínimos bajos" ya no es un aviso; sí un batch que se prueba sin su mínimo
            ->and(campana()->budgetNotes(106.8, 5, 1, 4.87))->toBe([])
            ->and(campana()->budgetNotes(106.8, 5, 1, 4.87, ['B0121 FLEX']))->toBe(['B0121 FLEX todavía se prueba y no tiene gasto mínimo: puede que Meta no lo muestre. '
                . 'Tu regla: el CPA del nombre de la campaña (o tu C, $4,87) por día, mientras se prueba.'])
            ->and(DecisionSettings::defaults())->not->toHaveKey('mins_low_pct');
    });

    it('U1 a U5', function () {
        $u = fn (array $p) => campana()->urgency($p + ['mode' => 'normal', 'healthy' => 1]);
        expect($u(['cities' => ['intervene', 'scale']])['level'])->toBe(1)
            ->and($u(['cities' => ['hold_prune']])['level'])->toBe(2)
            ->and($u(['cities' => ['hold'], 'failing' => 1])['level'])->toBe(2)
            ->and($u(['cities' => ['scale', 'hold']])['level'])->toBe(3)
            ->and($u(['cities' => ['hold']])['level'])->toBe(4)
            ->and(campana()->urgency(['mode' => 'normal', 'healthy' => 0, 'cities' => ['hold']])['level'])->toBe(1)
            ->and(campana()->urgency(['mode' => 'paused', 'cities' => ['intervene']])['level'])->toBe(5)
            ->and($u(['cities' => ['hold'], 'stock_all_out' => true])['level'])->toBe(5);
        expect(campana()->urgency(['mode' => 'liquidation', 'healthy' => 0, 'cities' => ['hold_prune']])['batches'])->toBe('0')
            // .100: un batch a la vez, también en U1
            ->and($u(['cities' => ['intervene']])['batches'])->toBe('1');
    });

    it('.79: un producto sin C ni BE no es urgente ni pide batches (Termafit, nuevo, salía "U1 · sin ganadores sanos")', function () {
        $u = campana()->urgency(['mode' => 'normal', 'healthy' => 0, 'cities' => ['no_target', 'no_target', 'no_target']]);
        expect($u['level'])->toBe(5)->and($u['label'])->toBe('U5 · sin CPA de referencia')->and($u['batches'])->toBe('0')
            ->and($u['reasons'])->toBe(['Sin CPA objetivo ni break-even: no se puede juzgar']);
        expect(campana()->urgency(['mode' => 'normal', 'healthy' => 0, 'cities' => ['no_target', 'intervene']])['level'])->toBe(1);
    });

    it('iteraciones de un ganador, un concepto nuevo o un ángulo nuevo, y creativos de arriba si está saturada', function () {
        $r = campana();
        expect($r->nextWork(['winner' => ['label' => 'C004 GINE', 'iterate' => 'el hook (los primeros segundos)']], '1')[0])->toContain('Iteraciones de C004 GINE')
            ->and($r->nextWork(['main_angle' => 'FASP', 'rested' => ['FASP'], 'rest_batches' => 3], '2–3')[0])->toContain('Otro ángulo')
            ->and($r->nextWork(['main_angle' => 'FASP', 'rested' => []], '1–2')[0])->toContain('Un concepto nuevo dentro de FASP')
            ->and($r->nextWork(['saturated' => ['Caracas']], '1'))->toHaveCount(2)
            ->and($r->nextWork(['mode' => 'liquidation'], '0')[0])->toContain('liquidación');
    });
});

describe('Comprimax en Aragua (2026-11-02)', function () {
    it('$7,51 por compra con el límite de su producto (BE $7,31): intervenir, no "va bien"', function () {
        $a = accion(['c' => 4.66, 'be' => 7.31, 'budget' => 30.0, 'spend3' => 90.08, 'purchases3' => 12, 'cpa7' => 8.0, 'freq3' => 2.2, 'streak_days' => 1, 'bank_ready' => ['B0130']]);
        expect($a['key'])->toBe('intervene');
    });

    it('con el límite inflado de antes (C $16,22, BE $26,05) no intervenía (decía mantener; desde la .123, sin el freno de la frecuencia, subir)', function () {
        $a = accion(['c' => 16.22, 'be' => 26.05, 'budget' => 30.0, 'spend3' => 90.08, 'purchases3' => 12, 'cpa7' => 8.0, 'freq3' => 2.2]);
        expect($a['key'])->toBe('scale');
    });
});

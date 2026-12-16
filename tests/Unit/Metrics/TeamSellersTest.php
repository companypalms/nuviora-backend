<?php

use App\Services\Metrics\Period;
use App\Services\Metrics\Team\LeaderKpis;
use App\Services\Metrics\Team\SellerKpis;
use Carbon\CarbonImmutable;

// Panel del dueño › Equipo (guias/DICCIONARIO-METRICAS.md, §3 y §4): las reglas de vendedoras y líderes, con pedidos
// inventados. La semana del 19 al 25/10/2026; Ana (1), Bea (2) y Caro (3) son vendedoras; 9 no es vendedora.

$now = CarbonImmutable::parse('2026-10-29 10:15:00', 'America/Caracas');
$week = Period::fromPreset('custom', '2026-10-19', '2026-10-25', $now);
$people = [1 => ['name' => 'Ana', 'group' => 'Norte'], 2 => ['name' => 'Bea', 'group' => 'Norte'], 3 => ['name' => 'Caro', 'group' => null]];
$log = fn (string $at, string $status, ?int $seller, bool $changed = true, bool $reassigned = false) =>
    compact('at', 'status', 'seller', 'changed', 'reassigned');
$order = fn (string $status, ?int $agent, array $logs, array $extra = []) => $extra + [
    'order_id' => 1, 'agent_id' => $agent, 'status' => $status, 'revenue' => $status === 'Entregado' ? 50.0 : 0.0, 'has_upsell' => false,
    'returns' => 0, 'commission' => $status === 'Entregado' ? 3.0 : 0.0, 'leader_commission' => 0.0, 'reason_key' => null, 'logs' => $logs,
];
$sellers = fn (array $journeys, array $groups = []) => (new SellerKpis())->compute(['journeys' => $journeys, 'people' => $people, 'groups' => $groups], $week);

describe('Equipo › Vendedoras', function () use ($order, $log, $sellers) {
    it('le entra un pedido por "Asignado a vendedor" o "Reprogramado para hoy", y cuenta una vez', function () use ($order, $log, $sellers) {
        $r = $sellers([
            $order('Entregado', 1, [
                $log('2026-10-20 09:00:00', 'Asignado a vendedor', 1),
                $log('2026-10-20 09:30:00', 'Programado para otro dia', 1),
                $log('2026-10-21 08:00:00', 'Reprogramado para hoy', 1),
                $log('2026-10-21 08:10:00', 'Asignar a agencia', 1),
                $log('2026-10-22 12:00:00', 'Entregado', 1),
            ]),
            // Le entró antes de la semana: no es de esta semana
            $order('Entregado', 1, [$log('2026-10-15 09:00:00', 'Asignado a vendedor', 1), $log('2026-10-20 12:00:00', 'Entregado', 1)]),
        ]);
        $ana = $r['people'][1]['values'];
        expect($ana['attended'])->toBe(1);
        expect($ana['effectiveness'])->toBe(100.0);
        expect($ana['confirmation'])->toBe(100.0);
        expect($ana['rescheduled'])->toBe(1);
        expect($ana['rescheduled_delivered'])->toBe(100.0);
        // Velocidad: 30 minutos la primera vez y 10 la segunda → la mediana es 20 minutos
        expect($ana['response_time'])->toBe(round(20 / 60, 2));
        expect($ana['revenue'])->toBe(50.0);
        expect($ana['commission'])->toBe(3.0);
    });

    it('si pasó por dos vendedoras, las dos lo atendieron y la entrega es de la que lo tenía al entregarse', function () use ($order, $log, $sellers) {
        $r = $sellers([$order('Entregado', 2, [
            $log('2026-10-20 09:00:00', 'Asignado a vendedor', 1),
            $log('2026-10-20 09:20:00', 'Llamado 1', 1),
            $log('2026-10-20 11:00:00', 'Llamado 1', 2, false, true), // reasignada a Bea
            $log('2026-10-20 11:30:00', 'Asignar a agencia', 2),
            $log('2026-10-21 10:00:00', 'Entregado', 2),
        ])]);
        expect($r['people'][1]['values']['attended'])->toBe(1);
        expect($r['people'][1]['values']['effectiveness'])->toBe(0.0);
        expect($r['people'][1]['values']['confirmation'])->toBe(0.0);
        expect($r['people'][2]['values']['effectiveness'])->toBe(100.0);
        expect($r['people'][2]['values']['confirmation'])->toBe(100.0);
        // Bea lo movió 30 minutos después de recibirlo
        expect($r['people'][2]['values']['response_time'])->toBe(0.5);
        // En el total del equipo el pedido cuenta una vez
        expect($r['totals']['values']['attended'])->toBe(1);
        expect($r['totals']['values']['effectiveness'])->toBe(100.0);
    });

    it('si se lo pasan antes de que lo mueva, no cuenta como velocidad de quien lo tenía', function () use ($order, $log, $sellers) {
        $r = $sellers([$order('Llamado 1', 2, [
            $log('2026-10-20 09:00:00', 'Asignado a vendedor', 1),
            $log('2026-10-20 13:00:00', 'Asignado a vendedor', 2, false, true),
            $log('2026-10-20 13:05:00', 'Llamado 1', 2),
        ])]);
        expect($r['people'][1]['values']['response_time'])->toBeNull();
        expect($r['people'][2]['values']['response_time'])->toBe(round(5 / 60, 2));
    });

    it('cancelaciones con su motivo, rechazos de lo que confirmó, upsells y devoluciones', function () use ($order, $log, $sellers) {
        $entry = $log('2026-10-20 09:00:00', 'Asignado a vendedor', 3);
        $confirm = $log('2026-10-20 10:00:00', 'Asignar a agencia', 3);
        $r = $sellers([
            $order('Cancelado', 3, [$entry, $log('2026-10-20 09:10:00', 'Cancelado', 3)], ['reason_key' => 'no_contesta']),
            $order('Cancelado', 3, [$entry, $log('2026-10-20 09:10:00', 'Cancelado', 3)], ['reason_key' => 'no_contesta']),
            $order('Rechazado', 3, [$entry, $confirm, $log('2026-10-21 10:00:00', 'Rechazado', 3)]),
            $order('Entregado', 3, [$entry, $confirm, $log('2026-10-21 10:00:00', 'Entregado', 3)], ['has_upsell' => true, 'returns' => 1]),
        ]);
        $caro = $r['people'][3]['values'];
        expect($caro['attended'])->toBe(4);
        expect($caro['cancel_rate'])->toBe(50.0);
        expect($caro['confirmation'])->toBe(50.0);
        expect($caro['rejection_rate'])->toBe(50.0);
        expect($caro['upsell_rate'])->toBe(100.0);
        expect($caro['returns'])->toBe(1);
        expect($r['reasons'][3])->toBe(['no_contesta' => 2]);
        $blocks = (new SellerKpis())->blocks(3, $r);
        $funnel = array_column($blocks[0]['rows'], 'count', 'label');
        expect($funnel['Pasó a agencia (confirmado)'])->toBe(2);
        expect($funnel['Cancelado'])->toBe(2);
        expect($blocks[1]['rows'][0])->toBe(['label' => 'No contesta / no se pudo contactar', 'count' => 2, 'of' => 2]);
    });

    it('no cuenta pedidos de usuarios que no son vendedoras', function () use ($order, $log, $sellers) {
        $r = $sellers([$order('Entregado', 9, [$log('2026-10-20 09:00:00', 'Asignado a vendedor', 9), $log('2026-10-21 09:00:00', 'Entregado', 9)])]);
        expect($r['people'])->toBe([]);
        expect($r['totals']['values']['attended'])->toBe(0);
        expect($r['totals']['values']['effectiveness'])->toBeNull();
    });
});

describe('Equipo › Líderes', function () use ($order, $log, $people, $week) {
    it('suma las vendedoras de cada grupo (un pedido una vez) con la comisión de la líder', function () use ($order, $log, $people, $week) {
        $groups = [7 => ['name' => 'Norte', 'leader_id' => 1, 'leader' => 'Ana', 'members' => [1, 2]]];
        $journeys = [
            $order('Entregado', 2, [
                $log('2026-10-20 09:00:00', 'Asignado a vendedor', 1),
                $log('2026-10-20 11:00:00', 'Llamado 1', 2, false, true),
                $log('2026-10-21 10:00:00', 'Entregado', 2),
            ], ['leader_commission' => 0.5]),
            $order('Cancelado', 1, [$log('2026-10-20 09:00:00', 'Asignado a vendedor', 1), $log('2026-10-20 09:10:00', 'Cancelado', 1)]),
            $order('Entregado', 3, [$log('2026-10-20 09:00:00', 'Asignado a vendedor', 3), $log('2026-10-21 10:00:00', 'Entregado', 3)]),
        ];
        $r = (new LeaderKpis())->compute(['journeys' => $journeys, 'people' => $people, 'groups' => $groups], $week);
        $norte = $r['people'][7];
        expect($norte['name'])->toBe('Norte');
        expect($norte['group'])->toBe('Líder: Ana');
        expect($norte['values']['sellers'])->toBe(2);
        expect($norte['values']['attended'])->toBe(2);
        expect($norte['values']['effectiveness'])->toBe(50.0);
        expect($norte['values']['leader_commission'])->toBe(0.5);
        // El total de las líderes no incluye a Caro, que no está en ningún grupo
        expect($r['totals']['values']['attended'])->toBe(2);
        $table = (new LeaderKpis())->blocks(7, $r)[0];
        expect(array_keys($table['people']))->toBe([1, 2]);
    });
});

// Panel del dueño › Equipo: «Tiempo de respuesta en WhatsApp» (whatsapp-11). Las esperas llegan del lector (WhatsappReader)
// con la dueña del chat; aquí, con la jornada de 08:00 a 19:00 cada día de la semana.
$whatsapp = function (array $rows) {
    $days = [];
    foreach (['2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23', '2026-10-24', '2026-10-25'] as $d) {
        $days[] = ['date' => $d, 'open_at' => "{$d} 08:00:00", 'close_at' => "{$d} 19:00:00"];
    }

    return ['rows' => $rows, 'open' => \App\Services\Metrics\Rules\WhatsappRules::intervals($days, '2026-10-29 10:15:00')];
};
$wait = fn (int $client, string $at, ?string $reply, ?int $seller, ?int $prev = null) =>
    ['client_id' => $client, 'at' => $at, 'prev_client' => $prev, 'reply_at' => $reply, 'seller' => $seller];
$chats = [
    $wait(11, '2026-10-20 09:00:00', '2026-10-20 09:30:00', 1),       // 30 minutos
    $wait(12, '2026-10-20 10:00:00', '2026-10-20 10:06:00', 1),       // 6 minutos
    $wait(12, '2026-10-20 10:01:00', '2026-10-20 10:06:00', 1, 1),    // un segundo mensaje seguido: no es otra espera
    $wait(13, '2026-10-20 18:50:00', '2026-10-21 08:08:00', 1, 0),    // de noche: 10 + 8 = 18 minutos
    $wait(14, '2026-10-21 11:00:00', null, 2),                         // a Bea nadie le contestó
    $wait(15, '2026-10-21 11:00:00', '2026-10-21 15:00:00', 9),       // el 9 no es vendedora: no cuenta
];

describe('Equipo › Tiempo de respuesta en WhatsApp', function () use ($order, $log, $people, $week, $whatsapp, $chats) {
    it('es el tiempo normal de cada vendedora con lo que dejó sin contestar, y cuenta a quien solo tuvo chats', function () use ($order, $log, $people, $week, $whatsapp, $chats) {
        $journeys = [$order('Entregado', 3, [$log('2026-10-20 09:00:00', 'Asignado a vendedor', 3), $log('2026-10-21 10:00:00', 'Entregado', 3)])];
        $r = (new SellerKpis())->compute(['journeys' => $journeys, 'people' => $people, 'groups' => [], 'whatsapp' => $whatsapp($chats)], $week);

        $ana = $r['people'][1];
        expect($ana['values']['wa_reply'])->toBe(0.3);
        expect($ana['details']['wa_reply'])->toBe('De 3 chats contestados');
        // Ana no recibió pedidos: sale igual, con 0 atendidos (al final, «pocos datos»)
        expect($ana['values']['attended'])->toBe(0);

        $bea = $r['people'][2];
        expect($bea['values']['wa_reply'])->toBeNull();
        expect($bea['details']['wa_reply'])->toBe('De 0 chats contestados · 1 sin contestar');

        // Caro no tuvo chats
        expect($r['people'][3]['values']['wa_reply'])->toBeNull();
        expect($r['people'][3]['details']['wa_reply'])->toBe('De 0 chats contestados');
        expect(isset($r['people'][9]))->toBeFalse();

        expect($r['totals']['values']['wa_reply'])->toBe(0.3);
        expect($r['totals']['details']['wa_reply'])->toBe('De 3 chats contestados · 1 sin contestar');
    });

    it('sin los chats en los hechos (como antes) no tiene número y lo demás no cambia', function () use ($order, $log, $people, $week) {
        $journeys = [$order('Entregado', 1, [$log('2026-10-20 09:00:00', 'Asignado a vendedor', 1), $log('2026-10-20 09:20:00', 'Llamado 1', 1), $log('2026-10-21 10:00:00', 'Entregado', 1)])];
        $r = (new SellerKpis())->compute(['journeys' => $journeys, 'people' => $people, 'groups' => []], $week);
        expect($r['people'][1]['values']['wa_reply'])->toBeNull();
        expect($r['people'][1]['values']['attended'])->toBe(1);
        expect($r['people'][1]['values']['effectiveness'])->toBe(100.0);
        expect($r['people'][1]['values']['response_time'])->toBe(round(20 / 60, 2));
        expect(array_keys($r['people']))->toBe([1]);
    });

    it('va en la tabla con su detalle y como tarjeta de las vendedoras', function () {
        $metrics = (new SellerKpis())->metrics();
        expect($metrics['wa_reply']['label'])->toBe('Tiempo de respuesta en WhatsApp');
        expect($metrics['wa_reply']['format'])->toBe('hours');
        expect($metrics['wa_reply']['better'])->toBe('lower');
        expect($metrics['wa_reply']['card'])->toBeTrue();
        expect($metrics['wa_reply']['table_detail'])->toBeTrue();
        // Justo después de «Velocidad de atención»
        $keys = array_keys($metrics);
        expect($keys[array_search('response_time', $keys) + 1])->toBe('wa_reply');
    });

    it('en las líderes va por grupo, con lo que quedó sin contestar, y sin tarjeta', function () use ($order, $log, $people, $week, $whatsapp, $chats) {
        $groups = [7 => ['name' => 'Norte', 'leader_id' => 1, 'leader' => 'Ana', 'members' => [1, 2]]];
        $journeys = [$order('Entregado', 2, [$log('2026-10-20 09:00:00', 'Asignado a vendedor', 2), $log('2026-10-21 10:00:00', 'Entregado', 2)])];
        $r = (new LeaderKpis())->compute(['journeys' => $journeys, 'people' => $people, 'groups' => $groups, 'whatsapp' => $whatsapp($chats)], $week);
        expect($r['people'][7]['values']['wa_reply'])->toBe(0.3);
        expect($r['people'][7]['details']['wa_reply'])->toBe('De 3 chats contestados · 1 sin contestar');
        expect($r['totals']['values']['wa_reply'])->toBe(0.3);
        expect((new LeaderKpis())->metrics()['wa_reply']['card'])->toBeFalse();
    });

    it('un grupo que solo tuvo chats también sale', function () use ($people, $week, $whatsapp, $chats) {
        $groups = [7 => ['name' => 'Norte', 'leader_id' => 1, 'leader' => 'Ana', 'members' => [1, 2]]];
        $r = (new LeaderKpis())->compute(['journeys' => [], 'people' => $people, 'groups' => $groups, 'whatsapp' => $whatsapp($chats)], $week);
        expect($r['people'][7]['values']['attended'])->toBe(0);
        expect($r['people'][7]['values']['wa_reply'])->toBe(0.3);
    });

    it('lo que todavía puede contestarse sale aparte («esperando») y, en un período reciente, la comparación va en gris', function () use ($people) {
        // Hoy es el sábado 24/10 a las 10:00 y la tienda abrió a las 08:00 (sin cerrar todavía)
        $now = '2026-10-24 10:00:00';
        $days = [
            ['date' => '2026-10-23', 'open_at' => '2026-10-23 08:00:00', 'close_at' => '2026-10-23 19:00:00'],
            ['date' => '2026-10-24', 'open_at' => '2026-10-24 08:00:00', 'close_at' => null],
        ];
        $rows = [
            ['client_id' => 21, 'at' => '2026-10-23 15:00:00', 'prev_client' => null, 'reply_at' => null, 'seller' => 2], // cerró sin contestarle
            ['client_id' => 22, 'at' => '2026-10-23 21:00:00', 'prev_client' => null, 'reply_at' => null, 'seller' => 2], // de noche: espera
            ['client_id' => 23, 'at' => '2026-10-24 09:58:00', 'prev_client' => null, 'reply_at' => null, 'seller' => 2], // hace 2 minutos
            ['client_id' => 24, 'at' => '2026-10-24 09:00:00', 'prev_client' => null, 'reply_at' => '2026-10-24 09:12:00', 'seller' => 2],
        ];
        $days7 = Period::fromPreset('7d', null, null, CarbonImmutable::parse($now, 'America/Caracas'));
        $whatsapp = ['rows' => $rows, 'open' => \App\Services\Metrics\Rules\WhatsappRules::intervals($days, $now), 'now' => $now];
        $r = (new SellerKpis())->compute(['journeys' => [], 'people' => $people, 'groups' => [], 'whatsapp' => $whatsapp], $days7);

        expect($r['people'][2]['values']['wa_reply'])->toBe(0.2);
        expect($r['people'][2]['details']['wa_reply'])->toBe('De 1 chat contestado · 1 sin contestar · 2 esperando');
        expect($r['totals']['details']['wa_reply'])->toBe('De 1 chat contestado · 1 sin contestar · 2 esperando');

        // Puede cambiar (todavía le pueden contestar): con un período reciente no se pinta de verde ni de rojo
        expect(SellerKpis::METRICS['wa_reply']['matures'])->toBeTrue();
        $column = collect(\App\Services\Metrics\Rules\TeamRules::columns(new SellerKpis()))->firstWhere('key', 'wa_reply');
        expect($column['matures'])->toBeTrue();
        $cards = array_column(\App\Services\Metrics\Rules\TeamRules::personCards(new SellerKpis(), $r['people'][2], $r['people'][2], true), null, 'key');
        expect($cards['wa_reply']['neutral'])->toBeTrue();
        expect(SellerKpis::METRICS['wa_reply']['help'])->toContain('«esperando»');
    });

    it('las alertas, las referencias de «Metas y límites» y el reporte de la noche no leen los chats (lightFacts)', function () use ($week) {
        $reader = Mockery::mock(\App\Services\Metrics\Readers\TeamReader::class);
        $reader->shouldReceive('sellerJourneys')->andReturn(\Illuminate\Support\LazyCollection::empty());
        $reader->shouldReceive('people')->andReturn([]);
        $reader->shouldReceive('salesGroups')->andReturn([]);
        $reader->shouldNotReceive('sellerWhatsapp');
        $filters = new \App\Services\Metrics\Filters();

        expect((new SellerKpis())->lightFacts($reader, $week, $filters))->toHaveKeys(['journeys', 'people', 'groups'])->not->toHaveKey('whatsapp');
        expect((new LeaderKpis())->lightFacts($reader, $week, $filters))->not->toHaveKey('whatsapp');
        // Sin los chats, la efectividad sale igual
        expect((new SellerKpis())->compute((new SellerKpis())->lightFacts($reader, $week, $filters), $week)['totals']['values']['attended'])->toBe(0);
    });

    it('la tabla de Equipo sí los lee', function () use ($week) {
        $reader = Mockery::mock(\App\Services\Metrics\Readers\TeamReader::class);
        $reader->shouldReceive('sellerJourneys')->andReturn(\Illuminate\Support\LazyCollection::empty());
        $reader->shouldReceive('people')->andReturn([]);
        $reader->shouldReceive('salesGroups')->andReturn([]);
        $reader->shouldReceive('sellerWhatsapp')->once()->andReturn(['rows' => [], 'open' => [], 'now' => '2026-10-29 10:15:00']);

        expect((new SellerKpis())->facts($reader, $week, new \App\Services\Metrics\Filters()))->toHaveKey('whatsapp');
    });
});

describe('Equipo › Vendedoras con «Atención automática»', function () use ($order, $log, $week, $people) {
    // La IA como primera línea, etapa B: la cuenta «Atención automática» (8) se mide como una vendedora más
    $auto = 8;
    $compute = fn (array $journeys) => (new SellerKpis())->compute(['journeys' => $journeys, 'groups' => [], 'auto' => $auto,
        'people' => $people + [$auto => ['name' => 'Atención automática', 'group' => null]]], $week);

    it('el pedido que le quitó antes de que la vendedora lo moviera (el cliente tocó «Sí») no le cuenta a ella como atendido', function () use ($order, $log, $compute, $auto) {
        $r = $compute([$order('Entregado', $auto, [
            $log('2026-10-20 09:55:00', 'Asignado a vendedor', 1),
            $log('2026-10-20 10:00:00', 'Asignado a vendedor', $auto, false, true),
            $log('2026-10-20 10:05:00', 'Asignar a agencia', $auto),
            $log('2026-10-21 12:00:00', 'Entregado', $auto),
        ])]);
        expect($r['people'])->not->toHaveKey(1)
            ->and($r['people'][$auto]['values']['attended'])->toBe(1)
            ->and($r['people'][$auto]['values']['effectiveness'])->toBe(100.0)
            ->and($r['totals']['values']['attended'])->toBe(1);
    });

    it('si vuelve a ella (el cliente escribió), sí lo atendió desde que se lo devolvieron', function () use ($order, $log, $compute, $auto) {
        $r = $compute([$order('Entregado', 1, [
            $log('2026-10-20 09:55:00', 'Asignado a vendedor', 1),
            $log('2026-10-20 10:00:00', 'Asignado a vendedor', $auto, false, true),
            $log('2026-10-20 10:20:00', 'Asignado a vendedor', 1, false, true),
            $log('2026-10-20 10:30:00', 'Asignar a agencia', 1),
            $log('2026-10-21 12:00:00', 'Entregado', 1),
        ])]);
        expect($r['people'][1]['values']['attended'])->toBe(1)
            ->and($r['people'][1]['values']['effectiveness'])->toBe(100.0)
            ->and($r['people'][1]['values']['response_time'])->toBe(round(10 / 60, 2));
    });

    it('lo que la vendedora ya movió es suyo, aunque después lo tome otra', function () use ($order, $log, $compute, $auto) {
        $r = $compute([$order('Entregado', $auto, [
            $log('2026-10-20 09:00:00', 'Asignado a vendedor', 1),
            $log('2026-10-20 09:10:00', 'Llamado 1', 1),
            $log('2026-10-20 10:00:00', 'Llamado 1', $auto, false, true),
            $log('2026-10-21 12:00:00', 'Entregado', $auto),
        ])]);
        expect($r['people'][1]['values']['attended'])->toBe(1)
            ->and($r['people'][1]['values']['effectiveness'])->toBe(0.0);
    });
});

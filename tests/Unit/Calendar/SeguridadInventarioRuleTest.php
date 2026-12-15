<?php

use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\ReminderRules;

// CLIENTE · S5 (estudio de la seguridad del inventario: «Todo va en una sola tarea de "Tu día": "Seguridad del inventario: N
// por decidir"»): cada posible venta no reportada (el cliente tocó «Sí, me lo entregaron») le sale al dueño en «Tu día», arriba
// (prioridad alta), con lo que hace falta para decidir y el botón a «Piezas en la calle». Solo sale si hay alguna.
// Cierre de la .229: es la misma tarea que las alarmas de robo de la S8 (un solo dato: count e items de las alarmas, sales de
// las ventas no reportadas) y el número de arriba suma las dos.

function sirVentas(): array
{
    return [
        ['order' => '#701', 'products' => 'Solo Brillo', 'agency' => 'PYP', 'rider' => 'Pedro', 'answered_at' => '15/12 09:30', 'leader' => null, 'sale_price' => 20.0],
        ['order' => '#702', 'products' => 'Wake Easy', 'agency' => 'PYP', 'rider' => null, 'answered_at' => '15/12 11:00',
            'leader' => 'El cliente mandó el capture de un pago a otra cuenta', 'sale_price' => 35.0],
    ];
}

function sirAlarmas(): array
{
    return ['count' => 3, 'items' => [
        ['id' => 1, 'title' => 'PYP · Pedro: 60 % de sus salidas no se entregaron esta semana', 'kind' => 'rider_returns', 'kind_label' => 'Un motorizado con muchos pedidos sin entregar', 'score' => 95, 'order_id' => null],
        ['id' => 2, 'title' => 'PYP: el pedido #1601 estaba «Entregado» y pasó a «Cancelado»', 'kind' => 'delivered_changed', 'kind_label' => 'Una entrega que se cambió', 'score' => 60, 'order_id' => 1601],
        ['id' => 3, 'title' => 'PYP: 5 pedidos quietos en «Asignar a agencia»', 'kind' => 'stale_assign', 'kind_label' => 'Pedidos quietos en «Asignar a agencia»', 'score' => 50, 'order_id' => null],
    ]];
}

it('dice cuántas hay por decidir, con el pedido, la agencia, el motorizado y lo que encontró la líder', function () {
    $facts = ['inventory_security' => ['count' => 0, 'items' => [], 'sales' => sirVentas()]];

    $o = ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', $facts);

    expect($o['title'])->toBe('Seguridad del inventario: 2 por decidir')
        ->and($o['lines'][0]['label'])->toBe('#701 · Solo Brillo')
        ->and($o['lines'][0]['value'])->toBe('PYP')
        ->and($o['lines'][0]['note'])->toBe('El cliente tocó «Sí, me lo entregaron» el 15/12 09:30 · lo llevaba Pedro · la líder todavía no lo revisa')
        ->and($o['lines'][1]['note'])->toContain('la líder: el cliente mandó el capture de un pago a otra cuenta')
        ->and($o['actions'])->toBe([['label' => 'Ir a Piezas en la calle', 'link' => '/piezas-en-la-calle']])
        ->and($o['link'])->toBe('/piezas-en-la-calle')
        ->and($o['auto_done'])->toBeFalse()
        ->and(DayPlan::RULE_DEFAULTS['inventory_security']['priority'])->toBe('alta');
});

it('no sale si no hay nada por decidir, ni en otro día que no sea hoy', function () {
    expect(ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', ['inventory_security' => ['count' => 0, 'items' => [], 'sales' => []]])['hidden'] ?? false)->toBeTrue()
        ->and(ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', [])['hidden'] ?? false)->toBeTrue()
        ->and(ReminderRules::occurrence('inventory_security', '2026-12-16', '2026-12-15', ['inventory_security' => ['count' => 3, 'items' => [], 'sales' => [['order' => '#1']]]])['hidden'] ?? false)->toBeTrue();
});

// Cierre de la .229 (choque con la S8): una sola tarea que suma las alarmas de robo y los clientes que dijeron que sí lo recibieron
it('una sola tarea: suma las alarmas de robo y las ventas no reportadas, con los botones de las dos', function () {
    $o = ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', ['inventory_security' => sirAlarmas() + ['sales' => sirVentas()]]);

    expect($o['title'])->toBe('Seguridad del inventario: 5 por decidir')
        ->and($o['details'])->toBe('3 alarmas de robo: cada una trae su prueba; márcalas «Es real» o «Falsa alarma» aquí mismo. '
            . '2 clientes dicen que sí recibieron su pedido, pero se cancelaron: pueden ser ventas que no se reportaron. Decide en «Piezas en la calle».')
        ->and(collect($o['lines'])->pluck('label')->all())->toBe([
            'PYP · Pedro: 60 % de sus salidas no se entregaron esta semana', 'PYP: el pedido #1601 estaba «Entregado» y pasó a «Cancelado»',
            'PYP: 5 pedidos quietos en «Asignar a agencia»', '#701 · Solo Brillo', '#702 · Wake Easy'])
        ->and($o['lines'][0]['value'])->toBe('Grave')
        ->and($o['lines'][3]['note'])->toStartWith('El cliente tocó «Sí, me lo entregaron»')
        ->and($o['actions'])->toBe([
            ['label' => 'Decidir aquí', 'security' => true],
            ['label' => 'Ir a Piezas en la calle', 'link' => '/piezas-en-la-calle'],
            ['label' => 'Ir al vigilante', 'link' => '/conteos-agencias'],
        ])
        ->and($o['link'])->toBe('/conteos-agencias');
});

it('con el reporte completo del vigilante (que ya trae las alarmas) quedan solo las ventas no reportadas', function () {
    $facts = ['inventory_security' => sirAlarmas() + ['sales' => sirVentas()], 'inventory_watch' => ['verdict' => 'atencion', 'summary' => 'x', 'findings' => []]];
    $o = ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', $facts);

    expect($o['title'])->toBe('Seguridad del inventario: 2 por decidir')
        ->and($o['lines'])->toHaveCount(2)
        ->and($o['actions'])->toBe([['label' => 'Ir a Piezas en la calle', 'link' => '/piezas-en-la-calle']]);

    $facts['inventory_security']['sales'] = [];
    expect(ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', $facts)['hidden'] ?? false)->toBeTrue();
});

it('una sola alarma y una sola venta: «1 alarma» y «Un cliente»', function () {
    $alarma = sirAlarmas();
    $alarma['count'] = 1;
    $alarma['items'] = array_slice($alarma['items'], 0, 1);
    $o = ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', ['inventory_security' => $alarma + ['sales' => array_slice(sirVentas(), 0, 1)]]);

    expect($o['title'])->toBe('Seguridad del inventario: 2 por decidir')
        ->and($o['details'])->toStartWith('1 alarma de robo: trae su prueba;')
        ->and($o['details'])->toContain('Un cliente dice que sí recibió su pedido');
});

// Cierre de la .231 (S7 con la .229): los permisos que piden hoy las agencias por un motorizado frenado («Sin devolver, no
// sale») van en la misma tarea: el número suma las tres cosas, los permisos salen primero y cada parte trae su botón
function sirPermisos(): array
{
    return ['count' => 1, 'items' => [['rider' => 'Pedro', 'agency' => 'PYP', 'reason' => 'Es el único que conoce la zona', 'short' => '1 pieza sin devolver']]];
}

it('una sola tarea con las alarmas, las ventas no reportadas y los permisos de los motorizados frenados', function () {
    $o = ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', ['inventory_security' => sirAlarmas() + ['sales' => sirVentas()], 'rider_permits' => sirPermisos()]);

    expect($o['title'])->toBe('Seguridad del inventario: 6 por decidir')
        ->and($o['details'])->toBe('3 alarmas de robo: cada una trae su prueba; márcalas «Es real» o «Falsa alarma» aquí mismo. '
            . '2 clientes dicen que sí recibieron su pedido, pero se cancelaron: pueden ser ventas que no se reportaron. Decide en «Piezas en la calle». '
            . 'Una agencia pide permiso para que un motorizado frenado salga hoy: «Dejar salir hoy» en «Piezas en la calle».')
        ->and(collect($o['lines'])->pluck('label')->all())->toBe([
            'Pedro · PYP', 'PYP · Pedro: 60 % de sus salidas no se entregaron esta semana', 'PYP: el pedido #1601 estaba «Entregado» y pasó a «Cancelado»',
            'PYP: 5 pedidos quietos en «Asignar a agencia»', '#701 · Solo Brillo', '#702 · Wake Easy'])
        ->and($o['lines'][0])->toBe(['label' => 'Pedro · PYP', 'value' => 'Pide permiso', 'note' => '«Es el único que conoce la zona» · 1 pieza sin devolver'])
        ->and($o['actions'])->toBe([
            ['label' => 'Decidir aquí', 'security' => true],
            ['label' => 'Ver los permisos', 'link' => '/piezas-en-la-calle'],
            ['label' => 'Ir a Piezas en la calle', 'link' => '/piezas-en-la-calle'],
            ['label' => 'Ir al vigilante', 'link' => '/conteos-agencias'],
        ])
        ->and($o['link'])->toBe('/conteos-agencias');
});

it('con el reporte del vigilante quedan las ventas y los permisos; con solo alarmas y permisos, «N alarmas de robo»', function () {
    $facts = ['inventory_security' => sirAlarmas() + ['sales' => sirVentas()], 'rider_permits' => sirPermisos(),
        'inventory_watch' => ['verdict' => 'atencion', 'summary' => 'x', 'findings' => []]];
    $o = ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', $facts);
    expect($o['title'])->toBe('Seguridad del inventario: 3 por decidir')
        ->and($o['lines'])->toHaveCount(3)
        ->and(collect($o['actions'])->pluck('label')->all())->toBe(['Ver los permisos', 'Ir a Piezas en la calle'])
        ->and($o['link'])->toBe('/piezas-en-la-calle');

    $o = ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', ['inventory_security' => sirAlarmas() + ['sales' => []], 'rider_permits' => sirPermisos()]);
    expect($o['title'])->toBe('Seguridad del inventario: 4 por decidir')
        ->and($o['details'])->toStartWith('3 alarmas de robo: cada una trae su prueba;')
        ->and($o['details'])->toEndWith('«Dejar salir hoy» en «Piezas en la calle».');

    // Otro día no sale, aunque haya permisos
    expect(ReminderRules::occurrence('inventory_security', '2026-12-16', '2026-12-15', ['rider_permits' => sirPermisos()])['hidden'] ?? false)->toBeTrue();
});

// CLIENTE (revisión, S5 punto 4): «Si lo que se le debe descontar a una agencia es más que su próximo cierre, te avisa en «Tu día»»
it('el día de pagar a las agencias avisa cuando lo que hay que descontarle no cabe en su cierre', function () {
    $facts = ['custody_by_agency' => ['PYP' => ['open' => 0, 'open_value' => 0.0, 'charged' => 1, 'charged_value' => 120.0, 'overflow' => 120.0]]];

    $o = ReminderRules::occurrence('agencies_pay', '2026-12-16', '2026-12-16', $facts);

    $line = collect($o['lines'])->firstWhere('label', 'PYP: descuentos y retenido que no caben en su cierre');
    expect($line)->not->toBeNull()->and($line['note'])->toContain('próximo cierre');
});

// CLIENTE (revisión 2): las ventas no reportadas por descontar van en su propio renglón (no son «piezas que no volvieron»)
it('el día de pagar a las agencias separa las ventas no reportadas de las piezas que no volvieron', function () {
    $facts = ['custody_by_agency' => ['PYP' => ['open' => 1, 'open_value' => 20.0, 'charged' => 0, 'charged_value' => 0.0,
        'sales' => 2, 'sales_value' => 45.0, 'overflow' => 0.0]]];

    $o = ReminderRules::occurrence('agencies_pay', '2026-12-16', '2026-12-16', $facts);

    $sales = collect($o['lines'])->firstWhere('label', 'PYP: ventas no reportadas por descontar');
    $pieces = collect($o['lines'])->firstWhere('label', 'PYP: piezas que no volvieron');
    expect($sales['note'])->toBe('2 ventas')->and($sales['value'])->toContain('45')
        ->and($pieces['note'])->toBe('1 sin decidir')
        ->and(collect($o['lines'])->firstWhere('label', 'PYP: descuentos y retenido que no caben en su cierre'))->toBeNull();
});

<?php

use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\ReminderRules;

// CLIENTE · S5 (estudio de la seguridad del inventario: «Todo va en una sola tarea de "Tu día": "Seguridad del inventario: N
// por decidir"»): cada posible venta no reportada (el cliente tocó «Sí, me lo entregaron») le sale al dueño en «Tu día», arriba
// (prioridad alta), con lo que hace falta para decidir y el botón a «Piezas en la calle». Solo sale si hay alguna.

it('dice cuántas hay por decidir, con el pedido, la agencia, el motorizado y lo que encontró la líder', function () {
    $facts = ['inventory_security' => [
        ['order' => '#701', 'products' => 'Solo Brillo', 'agency' => 'PYP', 'rider' => 'Pedro', 'answered_at' => '15/12 09:30', 'leader' => null, 'sale_price' => 20.0],
        ['order' => '#702', 'products' => 'Wake Easy', 'agency' => 'PYP', 'rider' => null, 'answered_at' => '15/12 11:00',
            'leader' => 'El cliente mandó el capture de un pago a otra cuenta', 'sale_price' => 35.0],
    ]];

    $o = ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', $facts);

    expect($o['title'])->toBe('Seguridad del inventario: 2 por decidir')
        ->and($o['lines'][0]['label'])->toBe('#701 · Solo Brillo')
        ->and($o['lines'][0]['value'])->toBe('PYP')
        ->and($o['lines'][0]['note'])->toBe('El cliente tocó «Sí, me lo entregaron» el 15/12 09:30 · lo llevaba Pedro · la líder todavía no lo revisa')
        ->and($o['lines'][1]['note'])->toContain('la líder: el cliente mandó el capture de un pago a otra cuenta')
        ->and($o['actions'][0]['link'])->toBe('/piezas-en-la-calle')
        ->and($o['auto_done'])->toBeFalse()
        ->and(DayPlan::RULE_DEFAULTS['inventory_security']['priority'])->toBe('alta');
});

it('no sale si no hay nada por decidir, ni en otro día que no sea hoy', function () {
    expect(ReminderRules::occurrence('inventory_security', '2026-12-15', '2026-12-15', ['inventory_security' => []])['hidden'] ?? false)->toBeTrue()
        ->and(ReminderRules::occurrence('inventory_security', '2026-12-16', '2026-12-15', ['inventory_security' => [['order' => '#1']]])['hidden'] ?? false)->toBeTrue();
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

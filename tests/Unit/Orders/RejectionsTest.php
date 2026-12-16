<?php

use App\Services\Orders\Cancellations;
use App\Services\Orders\Rejections;

// panel-y-reportes-12 = negocio-5 (dueño, 14/12/2026, y la pregunta 59 de trabajo/PENDIENTES.md: «UNA lista que junte las
// dos»): por qué el cliente no recibió el pedido. La misma lista al marcar «Rechazado» y al cancelar un pedido que ya salió
// con el motorizado. PHP puro.

it('la lista: los 8 motivos, en este orden, y termina en «Otro»', function () {
    expect(Rejections::REASONS)->toBe([
        'sin_dinero' => 'No tenía el dinero',
        'no_esperaba' => 'No era lo que esperaba',
        'no_estaba' => 'No contesta o no estaba',
        'otro_dia' => 'Lo quiere otro día',
        'no_pidio' => 'Dice que no pidió',
        'dice_entregado' => 'Dice que sí se lo entregaron',
        'motorizado_no_llego' => 'Dice que el motorizado no llegó',
        'otro_puerta' => 'Otro',
    ]);
    foreach (array_keys(Rejections::REASONS) as $key) {
        expect(strlen($key))->toBeLessThanOrEqual(20) // orders.rejection_reason es de 20
            ->and(Cancellations::CATEGORIES)->not->toHaveKey($key); // ninguna clave es de la lista de siempre: «Pérdidas» las separa
    }
});

it('solo acepta un motivo de la lista; el nombre sale de la lista', function () {
    expect(Rejections::reason('sin_dinero'))->toBe('sin_dinero')
        ->and(Rejections::reason('xyz'))->toBeNull()
        ->and(Rejections::reason(null))->toBeNull()
        ->and(Rejections::label('no_pidio'))->toBe('Dice que no pidió')
        ->and(Rejections::label(null))->toBeNull()
        ->and(Rejections::label('xyz'))->toBeNull();
});

it('la nota es opcional, salvo con «Otro»; se recorta a 255', function () {
    expect(Rejections::note('   '))->toBeNull()
        ->and(Rejections::note(str_repeat('a', 300)))->toHaveLength(255)
        ->and(Rejections::note('  dice que fue el hermano '))->toBe('dice que fue el hermano')
        ->and(Rejections::problem('sin_dinero', null))->toBeNull()
        ->and(Rejections::problem(null, 'algo'))->toBe(Rejections::missingMessage())
        ->and(Rejections::problem('otro_puerta', null))->toBe(Rejections::NOTE_MISSING)
        ->and(Rejections::problem('otro_puerta', 'el cliente se mudó'))->toBeNull()
        ->and(Rejections::problem('otro', 'el «otro» de siempre no es de esta lista'))->toBe(Rejections::missingMessage());
});

it('al cancelar: un pedido que salió solo acepta la lista de la puerta; uno que no salió, la de siempre', function () {
    expect(Cancellations::category('dice_entregado', true))->toBe('dice_entregado')
        ->and(Cancellations::category('no_lo_quiere', true))->toBeNull()
        ->and(Cancellations::category('sin_dinero'))->toBeNull()
        ->and(Cancellations::category('no_lo_quiere'))->toBe('no_lo_quiere')
        ->and(Cancellations::label('motorizado_no_llego'))->toBe('Dice que el motorizado no llegó')
        ->and(Cancellations::label('dinero'))->toBe('No tiene el dinero / precio')
        ->and(Cancellations::label('xyz'))->toBeNull();
});

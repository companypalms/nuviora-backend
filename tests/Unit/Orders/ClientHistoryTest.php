<?php

use App\Services\Orders\ClientHistory;

// negocio-3 (dueño, 14/12/2026): la vendedora no veía si el cliente ya rechazó pedidos antes. Ahora la tarjeta y el chat dicen
// cuántos pedidos tuvo antes («3 pedidos antes: 1 entregado, 2 rechazados en la puerta») y, si rechazó, avisa en ámbar. Sin
// cambios ni devoluciones. PHP puro.

it('la línea y el aviso de quien rechazó', function () {
    expect(ClientHistory::summary(['delivered' => 1, 'rejected' => 2]))->toBe([
        'total' => 3, 'delivered' => 1, 'rejected' => 2, 'cancelled' => 0, 'open' => 0,
        'text' => '3 pedidos antes: 1 entregado, 2 rechazados en la puerta',
        'warning' => 'Rechazó en la puerta 2 veces. Confirma bien antes de enviarlo o pídele el pago por adelantado.',
    ]);
    expect(ClientHistory::summary(['delivered' => 2]))->toMatchArray(['text' => '2 pedidos antes: 2 entregados', 'warning' => null]);
    expect(ClientHistory::summary(['rejected' => 1, 'cancelled' => 1, 'open' => 1]))
        ->toMatchArray(['text' => '3 pedidos antes: 1 rechazado en la puerta, 1 cancelado, 1 en proceso',
            'warning' => 'Rechazó en la puerta 1 vez. Confirma bien antes de enviarlo o pídele el pago por adelantado.']);
    expect(ClientHistory::summary(['delivered' => 0]))->toBeNull()
        ->and(ClientHistory::summary([]))->toBeNull();
});

// Revisión: «antes» es antes. En una tarjeta vieja no cuentan los pedidos que el cliente hizo después; a la misma hora, el de número
// menor. La tarjeta nunca se cuenta a sí misma; la de un cambio (que no está en la lista) cuenta los normales de antes.
it('solo los pedidos de antes de la tarjeta, sin ella misma', function () {
    $rows = [
        ['id' => 10, 'at' => '2026-12-10 09:00:00', 'group' => 'delivered'],
        ['id' => 11, 'at' => '2026-12-11 09:00:00', 'group' => 'rejected'],
        ['id' => 12, 'at' => '2026-12-12 09:00:00', 'group' => 'open'],
        ['id' => 13, 'at' => '2026-12-12 09:00:00', 'group' => 'open'],
    ];

    expect(ClientHistory::summary(ClientHistory::before($rows, 10, '2026-12-10 09:00:00')))->toBeNull()
        ->and(ClientHistory::summary(ClientHistory::before($rows, 11, '2026-12-11 09:00:00'))['text'])->toBe('1 pedido antes: 1 entregado')
        ->and(ClientHistory::before($rows, 13, '2026-12-12 09:00:00'))->toBe(['delivered' => 1, 'rejected' => 1, 'cancelled' => 0, 'open' => 1])
        ->and(ClientHistory::before($rows, 12, '2026-12-12 09:00:00'))->toBe(['delivered' => 1, 'rejected' => 1, 'cancelled' => 0, 'open' => 0])
        // un cambio del 12/12 a las 10: todos los normales de antes
        ->and(ClientHistory::before($rows, 20, '2026-12-12 10:00:00'))->toBe(['delivered' => 1, 'rejected' => 1, 'cancelled' => 0, 'open' => 2])
        // sin la hora de la tarjeta, todos los demás
        ->and(ClientHistory::before($rows, 12, null))->toBe(['delivered' => 1, 'rejected' => 1, 'cancelled' => 0, 'open' => 1])
        ->and(ClientHistory::before([], 12, '2026-12-12 09:00:00'))->toBe(['delivered' => 0, 'rejected' => 0, 'cancelled' => 0, 'open' => 0]);
});

it('en qué grupo cuenta cada estado; la venta no reportada que el dueño cobró cuenta como entregada', function () {
    expect(ClientHistory::group('Por aprobar rechazo'))->toBe('rejected')
        ->and(ClientHistory::group('Rechazado'))->toBe('rejected')
        ->and(ClientHistory::group('Entregado'))->toBe('delivered')
        ->and(ClientHistory::group('Cancelado'))->toBe('cancelled')
        ->and(ClientHistory::group('Llamado 1'))->toBe('open')
        ->and(ClientHistory::group('Rechazado', true))->toBe('delivered')
        ->and(ClientHistory::group('Cancelado', true))->toBe('delivered')
        // revisión: la vendedora cierra un rechazo en la puerta cancelándolo con un motivo de la lista de la puerta
        ->and(ClientHistory::group('Cancelado', false, true))->toBe('rejected')
        ->and(ClientHistory::group('Cancelado', true, true))->toBe('delivered')
        ->and(ClientHistory::group('Llamado 1', false, true))->toBe('open');
});

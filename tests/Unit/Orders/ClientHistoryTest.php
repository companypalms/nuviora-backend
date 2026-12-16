<?php

use App\Services\Orders\ClientHistory;

// negocio-3 (dueño, 14/12/2026): la vendedora no veía si el cliente ya rechazó pedidos antes. Ahora la tarjeta y el chat dicen
// cuántos pedidos tuvo antes («3 pedidos antes: 1 entregado, 2 rechazados en la puerta») y, si rechazó, avisa en ámbar. Sin
// cambios ni devoluciones. PHP puro.

$normal = fn (string $status) => ['status' => $status, 'is_return' => false, 'is_exchange' => false];
$exchange = fn (string $status) => ['status' => $status, 'is_return' => false, 'is_exchange' => true];

it('la línea y el aviso de quien rechazó', function () {
    expect(ClientHistory::summary(['delivered' => 1, 'rejected' => 2]))->toBe([
        'total' => 3, 'delivered' => 1, 'rejected' => 2, 'cancelled' => 0, 'open' => 0,
        'text' => '3 pedidos antes: 1 entregado, 2 rechazados en la puerta',
        'warning' => 'Rechazó en la puerta 2 veces. Confirma bien antes de enviarlo o pídele el pago por adelantado.',
    ]);
    expect(ClientHistory::summary(['delivered' => 2]))->toMatchArray(['text' => '2 pedidos antes: 2 entregados', 'warning' => null]);
    expect(ClientHistory::summary(['rejected' => 1, 'cancelled' => 1, 'open' => 1]))
        ->toMatchArray(['text' => '3 pedidos antes: 1 rechazado en la puerta, 1 cancelado, 1 en camino',
            'warning' => 'Rechazó en la puerta 1 vez. Confirma bien antes de enviarlo o pídele el pago por adelantado.']);
    expect(ClientHistory::summary(['delivered' => 0]))->toBeNull()
        ->and(ClientHistory::summary([]))->toBeNull();
});

it('la tarjeta no se cuenta a sí misma; un cambio o una devolución no resta (nunca «-1 en camino»)', function () use ($normal, $exchange) {
    expect(ClientHistory::summary(ClientHistory::without(['open' => 1], $normal('Llamado 1'))))->toBeNull()
        ->and(ClientHistory::summary(ClientHistory::without(['rejected' => 2], $exchange('Llamado 1')))['text'])->toBe('2 pedidos antes: 2 rechazados en la puerta')
        ->and(ClientHistory::summary(ClientHistory::without(['delivered' => 1], $exchange('Entregado')))['text'])->toBe('1 pedido antes: 1 entregado')
        ->and(ClientHistory::without(['open' => 0], $normal('Llamado 1'))['open'])->toBe(0)
        ->and(ClientHistory::without(['rejected' => 3], $normal('Por aprobar rechazo'))['rejected'])->toBe(2)
        ->and(ClientHistory::without(['delivered' => 2], null))->toMatchArray(['delivered' => 2]);
});

it('en qué grupo cuenta cada estado; la venta no reportada que el dueño cobró cuenta como entregada', function () {
    expect(ClientHistory::group('Por aprobar rechazo'))->toBe('rejected')
        ->and(ClientHistory::group('Rechazado'))->toBe('rejected')
        ->and(ClientHistory::group('Entregado'))->toBe('delivered')
        ->and(ClientHistory::group('Cancelado'))->toBe('cancelled')
        ->and(ClientHistory::group('Llamado 1'))->toBe('open')
        ->and(ClientHistory::group('Rechazado', true))->toBe('delivered')
        ->and(ClientHistory::group('Cancelado', true))->toBe('delivered');
});

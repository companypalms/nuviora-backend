<?php

use App\Services\Finance\SupplierScore;

// La ficha de cada proveedor, «Cómo cumple» (dueño, 14/12/2026: inventario-19; y su respuesta a la pregunta 1 del plan, con la
// recomendada: las compras que reciben las agencias se miden con el día en que se toca «Recibir» y cuentan lo que la agencia
// contó y firmó). Se mide lo que se anotó «por recibir» antes de que llegara: si llega completo, a tiempo y al precio esperado.

/** Una compra como la lee SupplierScore::forSuppliers. */
function ssCompra(array $x): array
{
    return $x + ['status' => 'received', 'count_required' => false, 'count_status' => null, 'quantity' => 0, 'counted_quantity' => null,
        'expected_quantity' => null, 'expected_at' => null, 'arrived_date' => null, 'total_usd' => 0.0, 'expected_total_usd' => null, 'product' => 'Comprimax'];
}

/** Las compras de un proveedor (hoy: 14/12/2026). */
function ssCompras(): array
{
    return [
        // A: pidió 100, llegaron 100, a tiempo, al precio
        ssCompra(['quantity' => 100, 'expected_quantity' => 100, 'expected_at' => '2026-12-01', 'arrived_date' => '2026-12-01', 'total_usd' => 500, 'expected_total_usd' => 500]),
        // B: pidió 100, llegaron 80, 3 días tarde; cobró $444 por 80 (esperaba $5,00 cada una: $400)
        ssCompra(['quantity' => 80, 'expected_quantity' => 100, 'expected_at' => '2026-12-03', 'arrived_date' => '2026-12-06', 'total_usd' => 444, 'expected_total_usd' => 500]),
        // C: pidió 50, llegaron 50, 3 días tarde, al precio
        ssCompra(['quantity' => 50, 'expected_quantity' => 50, 'expected_at' => '2026-12-10', 'arrived_date' => '2026-12-13', 'total_usd' => 200, 'expected_total_usd' => 200]),
        // D: por recibir, debía llegar el 08/12: atrasada 6 días
        ssCompra(['status' => 'pending', 'quantity' => 30, 'expected_quantity' => 30, 'expected_at' => '2026-12-08', 'product' => 'Solo Brillo']),
        // E: registrada al llegar (sin nada esperado): no se mide
        ssCompra(['quantity' => 40, 'total_usd' => 200]),
        // F: cancelada: no cuenta para nada
        ssCompra(['status' => 'cancelled', 'quantity' => 10, 'expected_quantity' => 10, 'expected_at' => '2026-12-01']),
        // H: la recibió una agencia contando: tocaste «Recibir» el 06/12 (debía llegar el 05/12), la agencia contó 40 de 50 y entró
        //    lo de la factura ($250 por 50, lo esperado)
        ssCompra(['count_required' => true, 'count_status' => 'counted', 'quantity' => 50, 'counted_quantity' => 40, 'expected_quantity' => 50,
            'expected_at' => '2026-12-05', 'arrived_date' => '2026-12-06', 'total_usd' => 250, 'expected_total_usd' => 250]),
        // I: registrada al llegar a una agencia (la agencia la contó): no tenía nada esperado antes, no se mide
        ssCompra(['count_required' => true, 'count_status' => 'counted', 'quantity' => 20, 'counted_quantity' => 20, 'expected_quantity' => 20,
            'expected_at' => '2026-12-02', 'arrived_date' => null, 'total_usd' => 100, 'expected_total_usd' => null]),
        // J: por recibir, ya tocaste «Recibir» y espera el conteo de la agencia: no está atrasada
        ssCompra(['status' => 'pending', 'count_required' => true, 'count_status' => 'awaiting', 'quantity' => 10, 'expected_quantity' => 10,
            'expected_at' => '2026-12-09', 'arrived_date' => '2026-12-09']),
        // K: registrada al llegar a una agencia y esperando su conteo: no está atrasada
        ssCompra(['status' => 'pending', 'count_required' => true, 'count_status' => 'awaiting', 'quantity' => 10, 'expected_quantity' => 10,
            'expected_at' => '2026-12-10']),
    ];
}

it('cuánto llega de lo pedido, cuántas veces y cuánto se atrasa, y cuánto cobra de más (lo que la agencia contó cuenta)', function () {
    $s = SupplierScore::summarize(ssCompras(), '2026-12-14');

    expect($s['measured'])->toBe(4)
        // (100 + 80 + 50 + 40) de (100 + 100 + 50 + 50)
        ->and($s['complete_pct'])->toBe(90.0)
        ->and($s['short'])->toBe(2)
        // B 3 días, C 3 días y H 1 día (el día en que tocaste «Recibir»)
        ->and($s['late'])->toBe(3)
        ->and($s['late_avg_days'])->toBe(2.3)
        // B: $444 contra $400; las demás, lo esperado
        ->and($s['price_usd'])->toBe(44.0)
        ->and($s['price_pct'])->toBe(3.3)
        ->and($s['overdue'])->toBe([['product' => 'Solo Brillo', 'expected_at' => '2026-12-08', 'days' => 6]])
        // E e I no tienen con qué compararse; F (cancelada) no cuenta
        ->and($s['unmeasured'])->toBe(2)
        ->and($s['line'])->toBe('Llega completo 90 % · atraso 2,3 días · precio +3,3 %');
});

it('lo que llega de más no suma en «Llega completo»', function () {
    $g = ssCompra(['quantity' => 60, 'expected_quantity' => 50, 'expected_at' => '2026-12-13', 'arrived_date' => '2026-12-13', 'total_usd' => 300, 'expected_total_usd' => 250]);
    $s = SupplierScore::summarize([...ssCompras(), $g], '2026-12-14');

    // (270 + 50) de (300 + 50)
    expect($s['complete_pct'])->toBe(91.4)->and($s['short'])->toBe(2)->and($s['measured'])->toBe(5)
        // G cobró $300 por 60, lo esperado por pieza ($5,00): el precio no cambia
        ->and($s['price_usd'])->toBe(44.0);
});

it('a tiempo y al precio: la línea lo dice así; sin compras medidas, no hay línea', function () {
    $ok = [ssCompra(['quantity' => 10, 'expected_quantity' => 10, 'expected_at' => '2026-12-05', 'arrived_date' => '2026-12-04', 'total_usd' => 50.1, 'expected_total_usd' => 50])];
    $s = SupplierScore::summarize($ok, '2026-12-14');
    expect($s['late'])->toBe(0)->and($s['late_avg_days'])->toBeNull()->and($s['complete_pct'])->toBe(100.0)
        ->and($s['line'])->toBe('Llega completo 100 % · a tiempo · precio igual');

    // sin lo esperado en dólares (una de antes en bolívares): se mide igual, sin el precio
    $noPrice = [ssCompra(['quantity' => 10, 'expected_quantity' => 10, 'expected_at' => '2026-12-05', 'arrived_date' => '2026-12-07', 'total_usd' => 50])];
    expect(SupplierScore::summarize($noPrice, '2026-12-14')['line'])->toBe('Llega completo 100 % · atraso 2 días')
        ->and(SupplierScore::summarize($noPrice, '2026-12-14')['price_pct'])->toBeNull();

    $none = SupplierScore::summarize([ssCompra(['quantity' => 40, 'total_usd' => 200])], '2026-12-14');
    expect($none['measured'])->toBe(0)->and($none['line'])->toBeNull()->and($none['complete_pct'])->toBeNull()->and($none['unmeasured'])->toBe(1);
});

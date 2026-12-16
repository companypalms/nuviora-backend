<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// diseno-6: el buscador de la vista simple busca en todas las pestañas (secciones/pedidos-y-reparto › regla 71). Es una
// prueba de contrato: el servidor no cambia. GET /api/orders con «search» y sin «status» trae todas las órdenes que la
// vendedora puede ver (la líder, con scope=group, las de su grupo), sin la ventana de 35 días de las terminadas, y cada una
// con su comprobante del vuelto (change_extra), que el panel usa para decir «Con Comprobante». En una base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    Carbon::setTestNow('2026-12-15 15:00:00');

    $this->lider = PedidosBase::rol('Vendedor', 'Líder 30', 30);
    $this->vendedora = PedidosBase::rol('Vendedor', 'Vendedora 31', 31);
    PedidosBase::rol('Vendedor', 'Vendedora 32', 32);
    PedidosBase::grupo(30, [31, 32]);

    $cliente = fn (string $phone) => DB::table('clients')->insertGetId(['first_name' => 'Ana', 'last_name' => 'Prueba', 'phone' => $phone,
        'created_at' => now(), 'updated_at' => now()]);
    $buscado = $cliente('04121234567');
    $otro = $cliente('04140000000');
    $pedido = fn (string $estado, int $vendedora, int $cliente, Carbon $at) => PedidosBase::pedidoEn($estado,
        ['agent_id' => $vendedora, 'client_id' => $cliente, 'updated_at' => $at])->id;

    $this->a = $pedido('Llamado 2', 31, $buscado, now()->subMinutes(10));
    $this->b = $pedido('Reprogramado para hoy', 31, $buscado, now()->subMinutes(20));
    $this->f = $pedido('En ruta', 31, $buscado, now()->subMinutes(30));
    $this->c = $pedido('Entregado', 31, $buscado, now()->subDays(40));
    $this->d = $pedido('Llamado 1', 31, $otro, now()->subMinutes(40));
    $this->e = $pedido('Llamado 2', 32, $buscado, now()->subMinutes(50));
    DB::table('order_change_extras')->insert(['order_id' => $this->f, 'change_receipt' => 'vuelto.jpg', 'created_at' => now(), 'updated_at' => now()]);
});

/** Lo que pide la vista simple: 25 por página, con los parámetros que se le pasen. */
function buscarLite($test, array $params)
{
    return $test->getJson('/api/orders?' . http_build_query(['per_page' => 25] + $params))->assertOk();
}

it('buscando sin pestaña trae las de todas las pestañas, la más reciente primero, también una terminada hace 40 días', function () {
    Sanctum::actingAs($this->vendedora);

    $res = buscarLite($this, ['search' => '1234567']);

    expect($res->json('meta.total'))->toBe(4)
        ->and(array_column($res->json('data'), 'id'))->toBe([$this->a, $this->b, $this->f, $this->c]);
    $f = collect($res->json('data'))->firstWhere('id', $this->f);
    expect($f['change_extra']['change_receipt'])->toBe('vuelto.jpg')
        ->and($f['status']['description'])->toBe('En ruta');
});

it('con la pestaña, como hoy: solo lo de esa pestaña', function () {
    Sanctum::actingAs($this->vendedora);

    expect(array_column(buscarLite($this, ['search' => '1234567', 'status' => 'Llamado 2'])->json('data'), 'id'))->toBe([$this->a])
        ->and(array_column(buscarLite($this, ['search' => '1234567', 'status' => 'Con Comprobante'])->json('data'), 'id'))->toBe([$this->f]);
});

it('la líder, con «Mi grupo», encuentra también los pedidos de su grupo', function () {
    Sanctum::actingAs($this->lider);

    expect(buscarLite($this, ['search' => '1234567', 'scope' => 'group'])->json('meta.total'))->toBe(5);
});

it('sin búsqueda, una terminada hace más de 35 días no sale (la ventana del tablero no cambia)', function () {
    Sanctum::actingAs($this->vendedora);

    $ids = array_column(buscarLite($this, [])->json('data'), 'id');

    expect($ids)->not->toContain($this->c)->and($ids)->toContain($this->d);
});

it('revisión en pantalla: la terminada de hace más de 35 días sale marcada (ya no está en su pestaña); las demás no', function () {
    Sanctum::actingAs($this->vendedora);

    $data = collect(buscarLite($this, ['search' => '1234567'])->json('data'))->keyBy('id');

    expect($data[$this->c]['outside_board'])->toBeTrue()
        ->and($data[$this->a]['outside_board'])->toBeFalse()
        ->and($data[$this->f]['outside_board'])->toBeFalse();
    // sin buscar, la marca no viaja (las pestañas ya filtran)
    expect(buscarLite($this, ['status' => 'Llamado 2'])->json('data.0'))->not->toHaveKey('outside_board');
});

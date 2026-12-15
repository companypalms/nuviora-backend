<?php

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// diseno-4 (el mismo que pedidos-20): en la vista simple, «Devolución» abre «Registrar devolución» (el reembolso de
// secciones/dinero › regla 30) y «Cambio» crea la orden de cambio (secciones/pedidos-y-reparto › regla 66). Es una prueba
// de contrato: el servidor no cambia; asegura lo que el panel usa ahora y a quién se le muestra cada botón. En una base en
// memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(); // ningún observer: lo que se prueba es la respuesta del servidor
    (require database_path('migrations/2026_09_28_120000_create_order_refunds_table.php'))->up();
    (require database_path('migrations/2026_12_15_230000_add_return_reasons.php'))->up(); // plan «.238»: el motivo del reembolso

    $this->vendedora = PedidosBase::rol('Vendedor', 'Vendedora 31', 31);
    $this->agencia = PedidosBase::rol('Agencia', 'Agencia 20', 20);
    $this->master = PedidosBase::rol('Master', 'Master');
    $this->entregado = PedidosBase::pedidoEn('Entregado', ['id' => 501, 'name' => '#501', 'agent_id' => 31, 'agency_id' => 20,
        'current_total_price' => 40]);
});

it('la vendedora registra un reembolso de una orden entregada y queda marcado en la orden', function () {
    Sanctum::actingAs($this->vendedora);

    $this->post('/api/orders/501/refunds', ['amount_usd' => 15, 'method' => 'Pago móvil', 'reason' => 'defecto'], ['Accept' => 'application/json'])
        ->assertOk()->assertJson(['status' => true, 'message' => 'Reembolso registrado']);

    expect((float) DB::table('orders')->where('id', 501)->value('refunded_usd'))->toBe(15.0)
        ->and(DB::table('order_refunds')->where('order_id', 501)->count())->toBe(1);
});

it('no deja devolver más de lo que queda: con $15 ya devueltos de $40, $30 es demasiado', function () {
    Sanctum::actingAs($this->vendedora);
    $this->post('/api/orders/501/refunds', ['amount_usd' => 15, 'method' => 'Pago móvil', 'reason' => 'defecto'], ['Accept' => 'application/json'])->assertOk();

    $this->post('/api/orders/501/refunds', ['amount_usd' => 30, 'reason' => 'defecto'], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('message', 'El reembolso no puede superar lo que queda por devolver ($25.00).');
});

it('solo se reembolsa una orden entregada', function () {
    $pedido = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 31]);
    Sanctum::actingAs($this->vendedora);

    $this->post("/api/orders/{$pedido->id}/refunds", ['amount_usd' => 10, 'reason' => 'defecto'], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('message', 'Solo se pueden reembolsar órdenes entregadas.');
});

it('la agencia no registra reembolsos (por eso no le sale «Devolución»)', function () {
    Sanctum::actingAs($this->agencia);

    $this->post('/api/orders/501/refunds', ['amount_usd' => 10, 'reason' => 'defecto'], ['Accept' => 'application/json'])->assertForbidden();
    expect(DB::table('order_refunds')->count())->toBe(0);
});

it('el botón viejo («Devolución» que pedía una orden de devolución) el servidor lo rechaza: ya nadie lo llama', function () {
    Sanctum::actingAs($this->vendedora);

    $this->postJson('/api/orders/501/create-return', ['type' => 'devolucion'])->assertStatus(422);
});

it('el Master y la agencia no crean órdenes de cambio (por eso «Cambio» y «Generar Cambio» no les salen)', function () {
    Sanctum::actingAs($this->master);
    $this->postJson('/api/orders/501/create-return', ['type' => 'cambio'])->assertForbidden()->assertJsonPath('message', 'No autorizado');

    Sanctum::actingAs($this->agencia);
    $this->postJson('/api/orders/501/create-return', ['type' => 'cambio'])->assertForbidden()->assertJsonPath('message', 'No autorizado');
});

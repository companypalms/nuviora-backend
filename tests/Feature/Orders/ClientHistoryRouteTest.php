<?php

use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// negocio-3 (dueño, 14/12/2026): el historial del cliente en las tarjetas de «Órdenes» (GET /kanban-data y GET /orders) y, para
// una tarjeta que llega en vivo, GET /orders/{id}/client-history. Lo ven la vendedora (solo sus pedidos o los de su grupo), el
// Admin, el Gerente y el Master; la agencia no. Cuenta los pedidos del cliente con todas las vendedoras, solo como números. En
// una base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    Carbon::setTestNow('2026-12-16 11:00:00');
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->otra = PedidosBase::rol('Vendedor', 'Ana', 8);
    $this->agencia = PedidosBase::rol('Agencia', 'Agencia Centro');
});

/** Un cliente con 1 entregado y 2 rechazados (uno con otra vendedora) y su pedido nuevo con Gigi. */
function cliente240(): Order
{
    $nuevo = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'agency_id' => test()->agencia->id]);
    foreach ([['Entregado', 7], ['Rechazado', 7], ['Rechazado', 8]] as [$estado, $vendedora]) {
        PedidosBase::pedidoEn($estado, ['client_id' => $nuevo->client_id, 'agent_id' => $vendedora, 'created_at' => now()->subDays(10)]);
    }
    // un cambio de ese cliente: no cuenta
    PedidosBase::pedidoEn('Entregado', ['client_id' => $nuevo->client_id, 'agent_id' => 7, 'is_exchange' => true]);

    return $nuevo;
}

const AVISO_240 = 'Rechazó en la puerta 2 veces. Confirma bien antes de enviarlo o pídele el pago por adelantado.';

it('la vendedora del pedido lo ve en la ruta, en el tablero y en la lista', function () {
    $order = cliente240();
    Sanctum::actingAs($this->gigi);

    $this->getJson("/api/orders/{$order->id}/client-history")->assertOk()
        ->assertJsonPath('client_history.text', '3 pedidos antes: 1 entregado, 2 rechazados en la puerta')
        ->assertJsonPath('client_history.warning', AVISO_240);

    $card = collect($this->getJson('/api/kanban-data')->assertOk()->json('data.Llamado 1.items'))->firstWhere('id', $order->id);
    expect($card['client_history']['text'])->toBe('3 pedidos antes: 1 entregado, 2 rechazados en la puerta');

    $row = collect($this->getJson('/api/orders?status=Llamado%201')->assertOk()->json('data'))->firstWhere('id', $order->id);
    expect($row['client_history']['warning'])->toBe(AVISO_240);
});

it('otra vendedora no ve el pedido; la agencia tampoco ve el historial (ni en su tablero)', function () {
    $order = cliente240();

    Sanctum::actingAs($this->otra);
    $this->getJson("/api/orders/{$order->id}/client-history")->assertForbidden();

    Sanctum::actingAs($this->agencia);
    $this->getJson("/api/orders/{$order->id}/client-history")->assertForbidden();
    DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado('Asignar a agencia')]);
    $items = $this->getJson('/api/kanban-data')->assertOk()->json('data.Asignar a agencia.items') ?? [];
    foreach ($items as $card) {
        expect($card)->not->toHaveKey('client_history');
    }
});

it('el Admin lo ve; un cliente sin otros pedidos no trae nada', function () {
    $order = cliente240();
    $solo = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7]);
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    $this->getJson("/api/orders/{$order->id}/client-history")->assertOk()->assertJsonPath('client_history.total', 3);
    $this->getJson("/api/orders/{$solo->id}/client-history")->assertOk()->assertJsonPath('client_history', null);
});

it('la tarjeta de un cambio cuenta todos los pedidos normales del cliente', function () {
    $order = cliente240();
    $cambio = PedidosBase::pedidoEn('Llamado 1', ['client_id' => $order->client_id, 'agent_id' => 7, 'is_exchange' => true]);
    Sanctum::actingAs($this->gigi);

    // los 4 normales (el nuevo de Gigi también, que sigue en camino), sin los dos cambios
    $this->getJson("/api/orders/{$cambio->id}/client-history")->assertOk()
        ->assertJsonPath('client_history.text', '4 pedidos antes: 1 entregado, 2 rechazados en la puerta, 1 en camino');
});

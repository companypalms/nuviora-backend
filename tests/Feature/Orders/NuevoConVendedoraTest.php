<?php

use App\Models\Order;
use App\Notifications\OrderAssignedNotification;
use App\Services\Assignment\AssignOrderService;
use App\Services\Orders\OrderRelocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .222 (pedidos-6): un pedido en «Nuevo» con vendedora no lo ve nadie: ella no tiene esa columna y el reparto lo salta
// porque ya tiene vendedora (secciones/pedidos-y-reparto › reglas 25 y 59). Aquí, lo que ya funciona y no cambia; los
// casos del arreglo llegan con él. En una base en memoria; n8n es de mentira.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(true);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->ana = PedidosBase::rol('Vendedor', 'Ana', 11);
});

describe('asignar a mano', function () {
    it('cambiarle la vendedora a un pedido que no está en «Nuevo» no le cambia el estado', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 11]);

        $this->putJson("/api/orders/{$order->id}/assign-agent", ['agent_id' => 7])->assertOk();

        expect($order->fresh()->only(['status_id', 'agent_id']))->toBe(['status_id' => PedidosBase::estado('Llamado 2'), 'agent_id' => 7]);
        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class);
    });
});

describe('cualquier guardado', function () {
    it('un «Nuevo» que se queda sin vendedora sigue en «Nuevo»; un «Sin Stock» que recibe vendedora sigue en «Sin Stock»', function () {
        $nuevo = PedidosBase::pedidoEn('Nuevo', ['agent_id' => 7]);
        $nuevo->update(['agent_id' => null]);
        $sinStock = PedidosBase::pedidoEn('Sin Stock');
        $sinStock->update(['agent_id' => 7]);

        expect($nuevo->fresh()->only(['status_id', 'agent_id']))->toBe(['status_id' => PedidosBase::estado('Nuevo'), 'agent_id' => null])
            ->and($sinStock->fresh()->only(['status_id', 'agent_id']))->toBe(['status_id' => PedidosBase::estado('Sin Stock'), 'agent_id' => 7]);
    });
});

describe('«Cambiar ciudad o agencia» desde «Sin Stock»', function () {
    beforeEach(function () {
        // Aragua con Dalgo (sin stock) y Carabobo con Valen (con stock)
        PedidosBase::rol('Agencia', 'Dalgo', 20);
        PedidosBase::rol('Agencia', 'Valen', 22);
        DB::table('cities')->insert([['id' => 1, 'name' => 'Aragua', 'delivery_cost_usd' => 3], ['id' => 2, 'name' => 'Carabobo', 'delivery_cost_usd' => 4]]);
        DB::table('city_agency')->insert([['city_id' => 1, 'agency_id' => 20, 'is_active' => true], ['city_id' => 2, 'agency_id' => 22, 'is_active' => true]]);
        $this->dalgo = PedidosBase::stock(20, 50, 0);
        PedidosBase::stock(22, 50, 5);
        $this->assigner = $this->mock(AssignOrderService::class);
    });

    it('si antes estaba en un estado de la vendedora, vuelve a él con ella y no se reparte', function () {
        $this->assigner->shouldNotReceive('assignOne');
        $order = PedidosBase::pedidoEn('Sin Stock', ['agent_id' => 11, 'previous_status_id' => PedidosBase::estado('Llamado 1'), 'agency_id' => 20,
            'warehouse_id' => $this->dalgo, 'city_id' => 1]);
        PedidosBase::linea($order, 50);

        app(OrderRelocation::class)->move(Order::with('status', 'client')->find($order->id), $this->ana, 2, 22);

        expect($order->fresh()->only(['status_id', 'agent_id', 'agency_id']))
            ->toBe(['status_id' => PedidosBase::estado('Llamado 1'), 'agent_id' => 11, 'agency_id' => 22]);
    });
});

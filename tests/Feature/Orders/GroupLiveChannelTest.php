<?php

use App\Events\OrderUpdated;
use App\Services\SalesGroups\GroupChannel;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PedidosBase;

// cadenas-4: la líder ve en vivo los cambios de su grupo en «Órdenes» (secciones/pedidos-y-reparto › regla 77 y
// roles-y-permisos › regla 13). Cada aviso de un pedido (OrderUpdated) sale también por el canal del grupo de su vendedora,
// orders.group.{id}, y a ese canal solo entra la líder de ese grupo. Si buscar el grupo falla, el aviso sale igual, sin ese
// canal. En una base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();

    // Grupos 7 y 8 activos; el 9, apagado
    DB::table('sales_groups')->insert([['id' => 7, 'name' => 'Grupo 7', 'is_active' => true], ['id' => 8, 'name' => 'Grupo 8', 'is_active' => true],
        ['id' => 9, 'name' => 'Grupo 9', 'is_active' => false]]);

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->lider7 = PedidosBase::rol('Vendedor', 'Líder 7', 30);
    $this->vendedora7 = PedidosBase::rol('Vendedor', 'Vendedora 7', 31);
    PedidosBase::rol('Vendedor', 'Sin grupo', 32);
    $this->lider8 = PedidosBase::rol('Vendedor', 'Líder 8', 33);
    PedidosBase::rol('Vendedor', 'Vendedora 9', 34);
    PedidosBase::rol('Vendedor', 'Salió del 7', 35);

    DB::table('sales_group_members')->insert([
        ['sales_group_id' => 7, 'user_id' => 30, 'role' => 'leader', 'ended_at' => null],
        ['sales_group_id' => 7, 'user_id' => 31, 'role' => 'seller', 'ended_at' => null],
        ['sales_group_id' => 8, 'user_id' => 33, 'role' => 'leader', 'ended_at' => null],
        ['sales_group_id' => 9, 'user_id' => 34, 'role' => 'seller', 'ended_at' => null],
        ['sales_group_id' => 7, 'user_id' => 35, 'role' => 'seller', 'ended_at' => '2026-12-01 10:00:00'],
    ]);
});

/** Los canales por los que sale el aviso de un pedido de esa vendedora (o sin vendedora). */
function canalesGrupo(?int $vendedora): array
{
    $pedido = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => $vendedora, 'agency_id' => null]);

    return array_map(fn ($c) => $c->name, (new OrderUpdated($pedido))->broadcastOn());
}

it('el pedido de una vendedora de un grupo sale también por el canal de su grupo', function () {
    expect(canalesGrupo(31))->toBe(['private-orders', 'private-orders.agent.31', 'private-orders.group.7']);
});

it('el de una vendedora sin grupo no sale por ningún canal de grupo', function () {
    expect(canalesGrupo(32))->toBe(['private-orders', 'private-orders.agent.32']);
});

it('el de una vendedora que salió del grupo, tampoco', function () {
    expect(canalesGrupo(35))->toBe(['private-orders', 'private-orders.agent.35']);
});

it('el de una vendedora de un grupo apagado, tampoco', function () {
    expect(canalesGrupo(34))->toBe(['private-orders', 'private-orders.agent.34']);
});

it('un pedido sin vendedora no sale por el canal de ninguna vendedora ni de ningún grupo', function () {
    expect(canalesGrupo(null))->toBe(['private-orders']);
});

it('un pedido de la propia líder también sale por el canal de su grupo', function () {
    expect(canalesGrupo(30))->toBe(['private-orders', 'private-orders.agent.30', 'private-orders.group.7']);
});

it('al canal de un grupo entra solo su líder', function () {
    expect(GroupChannel::canJoin($this->lider7, 7))->toBeTrue()
        ->and(GroupChannel::canJoin($this->lider7, '7'))->toBeTrue()
        ->and(GroupChannel::canJoin($this->vendedora7, 7))->toBeFalse()
        ->and(GroupChannel::canJoin($this->lider8, 7))->toBeFalse()
        ->and(GroupChannel::canJoin($this->lider7, 8))->toBeFalse()
        ->and(GroupChannel::canJoin($this->admin, 7))->toBeFalse();

    // El canal está registrado con esa misma regla (routes/channels.php)
    $canal = Broadcast::driver()->getChannels()->get('orders.group.{groupId}');
    expect($canal)->not->toBeNull()
        ->and($canal($this->lider7, '7'))->toBeTrue()
        ->and($canal($this->vendedora7, '7'))->toBeFalse();
});

it('lo que dice el aviso no cambia: solo el pedido', function () {
    $pedido = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 31]);

    expect(array_keys((new OrderUpdated($pedido))->broadcastWith()))->toBe(['order']);
});

it('si no se puede buscar el grupo, el aviso sale igual, sin el canal del grupo', function () {
    $pedido = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 31]);
    $evento = new OrderUpdated($pedido);
    Schema::drop('sales_group_members');

    expect(array_map(fn ($c) => $c->name, $evento->broadcastOn()))->toBe(['private-orders', 'private-orders.agent.31']);
});

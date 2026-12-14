<?php

use App\Models\Order;
use App\Notifications\OrderAssignedNotification;
use App\Services\Assignment\AssignOrderService;
use App\Services\Assignment\BulkReassignService;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Orders\OrderRelocation;
use App\Services\Orders\OrderStateRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .222 (pedidos-6): un pedido en «Nuevo» con vendedora no lo ve nadie: ella no tiene esa columna y el reparto lo salta
// porque ya tiene vendedora (secciones/pedidos-y-reparto › reglas 25 y 59). Un «Nuevo» que recibe vendedora pasa a
// «Asignado a vendedor»; la salida de «Sin Stock» por «Cambiar ciudad o agencia» reparte como cuando llega la mercancía; y
// los que queden le salen al dueño en «Tu día». Pasar a «Nuevo» desde el menú no cambia (dueño, 14/12/2026). En una base
// en memoria; n8n es de mentira.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(true);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->ana = PedidosBase::rol('Vendedor', 'Ana', 11);
});

/** El estado y la vendedora de un pedido, como quedaron en la base. */
function quedo222(Order $order): array
{
    return $order->fresh()->only(['status_id', 'agent_id']);
}

/** Un «Sin Stock» en Aragua con Dalgo que pasa a Carabobo con Valen (como $actor, o el Admin); devuelve el pedido y el mensaje. */
function sacar222($test, array $extra, $actor = null): array
{
    $order = PedidosBase::pedidoEn('Sin Stock', $extra + ['agency_id' => 20, 'warehouse_id' => $test->dalgo, 'city_id' => 1]);
    PedidosBase::linea($order, 50);
    [, $message] = app(OrderRelocation::class)->move(Order::with('status', 'client')->find($order->id), $actor ?? $test->admin, 2, 22);

    return [$order, $message];
}

/** assignOne recibe el pedido en «Nuevo» y sin vendedora. */
function repartir222(Order $o): bool
{
    return (int) $o->status_id === PedidosBase::estado('Nuevo') && $o->agent_id === null;
}

describe('asignar a mano', function () {
    beforeEach(function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
    });

    it('un «Nuevo» que recibe vendedora pasa a «Asignado a vendedor», y n8n lo recibe', function () {
        $order = PedidosBase::pedidoEn('Nuevo');

        $this->putJson("/api/orders/{$order->id}/assign-agent", ['agent_id' => 7])
            ->assertOk()->assertJsonPath('message', 'Listo: Gigi la tiene en «Asignado a vendedor».');

        expect(quedo222($order))->toBe(['status_id' => PedidosBase::estado('Asignado a vendedor'), 'agent_id' => 7]);
        Http::assertSent(fn ($req) => $req->url() === PedidosBase::N8N && $req['data']['id'] === $order->id
            && $req['data']['status']['description'] === 'Asignado a vendedor');
        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class);
    });

    it('elegir otra vez la misma vendedora de un «Nuevo» también lo pasa', function () {
        $order = PedidosBase::pedidoEn('Nuevo', ['agent_id' => 7]);

        $this->putJson("/api/orders/{$order->id}/assign-agent", ['agent_id' => 7])
            ->assertOk()->assertJsonPath('message', 'Listo: Gigi la tiene en «Asignado a vendedor».');

        expect(quedo222($order))->toBe(['status_id' => PedidosBase::estado('Asignado a vendedor'), 'agent_id' => 7]);
    });

    it('cambiarle la vendedora a un pedido que no está en «Nuevo» no le cambia el estado', function () {
        $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 11]);

        $this->putJson("/api/orders/{$order->id}/assign-agent", ['agent_id' => 7])
            ->assertOk()->assertJsonPath('message', 'Listo: la orden es de Gigi.');

        expect(quedo222($order))->toBe(['status_id' => PedidosBase::estado('Llamado 2'), 'agent_id' => 7]);
        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class);
    });
});

describe('cualquier guardado', function () {
    it('un «Nuevo» que recibe vendedora pasa a «Asignado a vendedor»', function () {
        $order = PedidosBase::pedidoEn('Nuevo');
        $order->update(['agent_id' => 7]);

        expect(quedo222($order))->toBe(['status_id' => PedidosBase::estado('Asignado a vendedor'), 'agent_id' => 7]);
    });

    it('un «Nuevo» que se queda sin vendedora sigue en «Nuevo»; un «Sin Stock» que recibe vendedora sigue en «Sin Stock»', function () {
        $nuevo = PedidosBase::pedidoEn('Nuevo', ['agent_id' => 7]);
        $nuevo->update(['agent_id' => null]);
        $sinStock = PedidosBase::pedidoEn('Sin Stock');
        $sinStock->update(['agent_id' => 7]);

        expect(quedo222($nuevo))->toBe(['status_id' => PedidosBase::estado('Nuevo'), 'agent_id' => null])
            ->and(quedo222($sinStock))->toBe(['status_id' => PedidosBase::estado('Sin Stock'), 'agent_id' => 7]);
    });

    it('«Pasar a otra vendedora» de la líder lleva un «Nuevo» a «Asignado a vendedor» con la otra', function () {
        $order = PedidosBase::pedidoEn('Nuevo', ['agent_id' => 7]);

        expect(app(BulkReassignService::class)->moveOne($order->id, 7, 11, null))->not->toBeNull()
            ->and(quedo222($order))->toBe(['status_id' => PedidosBase::estado('Asignado a vendedor'), 'agent_id' => 11]);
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
        $this->admin = PedidosBase::rol('Admin');
    });

    it('si antes estaba en «Nuevo», suelta la vendedora y se reparte', function () {
        $this->assigner->shouldReceive('assignOne')->once()->withArgs(fn (Order $o) => repartir222($o))
            ->andReturnUsing(function (Order $o) {
                $o->update(['agent_id' => 7, 'status_id' => PedidosBase::estado('Asignado a vendedor')]);

                return $this->gigi;
            });

        [$order, $message] = sacar222($this, ['agent_id' => 11, 'previous_status_id' => PedidosBase::estado('Nuevo')], $this->ana);

        expect(quedo222($order))->toBe(['status_id' => PedidosBase::estado('Asignado a vendedor'), 'agent_id' => 7])
            ->and($message)->toContain('Orden reasignada a Valen. Volvió a «Nuevo» y se repartió a Gigi: está en «Asignado a vendedor».')
            ->and(DB::table('order_activity_logs')->where('order_id', $order->id)->where('action', 'status_changed')->value('description'))
            ->toContain('Se soltó la vendedora para repartirlo, como cuando llega la mercancía.');
    });

    it('si nació en «Sin Stock» (sin estado de antes), con vendedora o sin ella, también se reparte', function () {
        $this->assigner->shouldReceive('assignOne')->twice()->withArgs(fn (Order $o) => repartir222($o))->andReturnNull();

        [$conElla, $message] = sacar222($this, ['agent_id' => 11]);
        [$sinNadie, $message2] = sacar222($this, []);

        // Antes quedaba en «Asignado a vendedor» con ella, o sin nadie
        expect(quedo222($conElla))->toBe(['status_id' => PedidosBase::estado('Nuevo'), 'agent_id' => null])
            ->and(quedo222($sinNadie))->toBe(['status_id' => PedidosBase::estado('Nuevo'), 'agent_id' => null])
            ->and($message)->toContain('Volvió a «Nuevo»')
            ->and($message2)->toContain('Volvió a «Nuevo» sin vendedora: se reparte sola cuando haya una vendedora de turno');
    });

    it('si su estado de antes ya no se puede retomar («Asignar a agencia»), se reparte igual', function () {
        $this->assigner->shouldReceive('assignOne')->once()->withArgs(fn (Order $o) => repartir222($o))->andReturnNull();

        [$order, $message] = sacar222($this, ['agent_id' => 11, 'previous_status_id' => PedidosBase::estado('Asignar a agencia')]);

        expect(quedo222($order))->toBe(['status_id' => PedidosBase::estado('Nuevo'), 'agent_id' => null])
            ->and($message)->toContain('se reparte sola');
    });

    it('si el reparto falla, igual queda en «Nuevo» sin vendedora', function () {
        $this->assigner->shouldReceive('assignOne')->once()->andThrow(new RuntimeException('choque'));

        [$order, $message] = sacar222($this, ['agent_id' => 11, 'previous_status_id' => PedidosBase::estado('Nuevo')]);

        expect(quedo222($order))->toBe(['status_id' => PedidosBase::estado('Nuevo'), 'agent_id' => null])
            ->and($message)->toContain('se reparte sola');
    });

    it('le dice a la líder si todavía puede abrir el pedido: solo si quedó con ella o con una de su grupo', function () {
        // Gigi lidera a Ana; Lola es de otro grupo
        PedidosBase::grupo($this->gigi, [$this->ana]);
        $lola = PedidosBase::rol('Vendedor', 'Lola', 12);
        $repartos = [null, $lola, $this->ana];
        $this->assigner->shouldReceive('assignOne')->times(3)->andReturnUsing(function (Order $o) use (&$repartos) {
            $seller = array_shift($repartos);
            if ($seller) {
                $o->update(['agent_id' => $seller->id]);
            }

            return $seller;
        });
        Sanctum::actingAs($this->gigi);

        $puede = function () {
            $order = PedidosBase::pedidoEn('Sin Stock', ['agent_id' => 11, 'previous_status_id' => PedidosBase::estado('Nuevo'), 'agency_id' => 20,
                'warehouse_id' => $this->dalgo, 'city_id' => 1]);
            PedidosBase::linea($order, 50);

            return $this->putJson("/api/orders/{$order->id}/logistics", ['city_id' => 2, 'agency_id' => 22])->assertOk()->json('can_view');
        };

        // Sin vendedora o con una de fuera del grupo, el panel lo saca de su tablero (antes le salía «No tienes permiso»)
        expect($puede())->toBeFalse()
            ->and($puede())->toBeFalse()
            ->and($puede())->toBeTrue();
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

describe('el recordatorio de «Tu día»', function () {
    it('cuenta los «Nuevo» con vendedora, del más viejo al más nuevo; sin ninguno, no sale', function () {
        $hoy = '2026-12-14';
        expect(ReminderRules::occurrence('nuevo_con_vendedora', $hoy, $hoy, [])['hidden'] ?? false)->toBeTrue();

        $deGigi = PedidosBase::pedidoEn('Nuevo', ['agent_id' => 7, 'name' => '#1201', 'updated_at' => '2026-12-10 09:00:00']);
        PedidosBase::pedidoEn('Nuevo', ['agent_id' => 11, 'name' => '#1202', 'updated_at' => '2026-12-12 09:00:00']);
        PedidosBase::pedidoEn('Nuevo', ['name' => '#1203']);

        $facts = ['nuevo_con_vendedora' => OrderStateRules::hiddenNew()];
        $o = ReminderRules::occurrence('nuevo_con_vendedora', $hoy, $hoy, $facts);

        expect($facts['nuevo_con_vendedora'])->toHaveCount(2)
            ->and($o['title'])->toBe('2 pedidos en «Nuevo» con vendedora: nadie los ve')
            ->and($o['lines'][0])->toBe(['label' => '#1201', 'value' => 'Gigi', 'note' => 'en «Nuevo» desde el 10/12'])
            ->and($o['lines'][1]['value'])->toBe('Ana')
            ->and($o['actions'])->toBe([['label' => 'Ir a Órdenes', 'link' => '/ordenes']])
            ->and($o['hidden'] ?? false)->toBeFalse();

        // Con el círculo de la tarjeta (la misma vendedora) sale de la lista
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $this->putJson("/api/orders/{$deGigi->id}/assign-agent", ['agent_id' => 7])->assertOk();
        $uno = ReminderRules::occurrence('nuevo_con_vendedora', $hoy, $hoy, ['nuevo_con_vendedora' => OrderStateRules::hiddenNew()]);

        expect(OrderStateRules::hiddenNew())->toHaveCount(1)
            ->and($uno['title'])->toBe('1 pedido en «Nuevo» con vendedora: nadie lo ve');
    });

    it('el título dice todos los que hay, aunque la lista llegue hasta 50 y se muestren 20', function () {
        $hoy = '2026-12-14';
        foreach (range(1, 55) as $i) {
            PedidosBase::pedidoEn('Nuevo', ['agent_id' => 7]);
        }

        // Lo que lee ReminderFacts::now
        $facts = ['nuevo_con_vendedora' => OrderStateRules::hiddenNew(), 'nuevo_con_vendedora_total' => OrderStateRules::hiddenNewCount()];
        $o = ReminderRules::occurrence('nuevo_con_vendedora', $hoy, $hoy, $facts);

        // Antes decía 50: contaba la lista ya cortada
        expect($facts['nuevo_con_vendedora'])->toHaveCount(50)
            ->and($facts['nuevo_con_vendedora_total'])->toBe(55)
            ->and($o['title'])->toBe('55 pedidos en «Nuevo» con vendedora: nadie los ve')
            ->and($o['lines'])->toHaveCount(20);
    });
});

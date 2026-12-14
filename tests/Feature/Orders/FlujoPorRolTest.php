<?php

use App\Models\Order;
use App\Services\Orders\Cancellations;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .222 (pedidos-23, dueño 14/12/2026: "Por el momento solo arreglemos esas graves y medianas…"): quién mueve qué
// (secciones/pedidos-y-reparto › reglas 7, 8 y 67), por PUT /api/orders/{id}/status. Lo revisa el servidor: aquí se
// comprueba con los textos exactos que contesta. En una base en memoria (no toca la base local).

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
});

function mover222($test, Order $order, string $status, array $extra = [])
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status] + $extra);
}

function noPermitido222(string $rol, string $from, string $to): string
{
    return "⛔ ACCIÓN NO PERMITIDA: Como {$rol}, no puedes pasar de '{$from}' a '{$to}'. Sigue el flujo establecido.";
}

describe('la vendedora (regla 7)', function () {
    beforeEach(function () {
        $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
        Sanctum::actingAs($this->gigi);
    });

    it('sigue el flujo: de «Asignado a vendedor» a «Llamado 1» sí; de «Llamado 3» a «Llamado 1», no', function () {
        $ok = PedidosBase::pedidoEn('Asignado a vendedor', ['agent_id' => 7]);
        mover222($this, $ok, 'Llamado 1')->assertOk();

        $no = PedidosBase::pedidoEn('Llamado 3', ['agent_id' => 7]);
        mover222($this, $no, 'Llamado 1')->assertStatus(422)->assertJson(['message' => noPermitido222('Vendedor', 'Llamado 3', 'Llamado 1')]);

        expect($ok->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 1'))
            ->and($no->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 3'));
    });

    it('nunca saca un pedido de «Nuevo», «Sin Stock» ni «Asignar a agencia»', function () {
        foreach (['Nuevo', 'Sin Stock', 'Asignar a agencia'] as $from) {
            $order = PedidosBase::pedidoEn($from, ['agent_id' => 7]);

            mover222($this, $order, 'Llamado 1')->assertStatus(422)->assertJson(['message' => noPermitido222('Vendedor', $from, 'Llamado 1')]);
            expect($order->fresh()->status_id)->toBe(PedidosBase::estado($from));
        }
    });

    it('una entregada no la toca (regla 8) y el pedido de otra vendedora tampoco', function () {
        $entregada = PedidosBase::pedidoEn('Entregado', ['agent_id' => 7]);
        mover222($this, $entregada, 'Novedades')->assertForbidden()->assertJson(['message' => 'La orden ya fue entregada. Solo un Admin puede modificarla.']);

        PedidosBase::rol('Vendedor', 'Ana', 11);
        $deAna = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 11]);
        mover222($this, $deAna, 'Llamado 2')->assertForbidden()->assertJson(['message' => 'No tienes permiso para esta orden.']);

        expect($entregada->fresh()->status_id)->toBe(PedidosBase::estado('Entregado'))
            ->and($deAna->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 1'));
    });

    it('cancela solo con los dos motivos (el escrito y el de la lista), y el motivo queda guardado', function () {
        $order = PedidosBase::pedidoEn('Asignado a vendedor', ['agent_id' => 7]);

        mover222($this, $order, 'Cancelado')->assertStatus(422)
            ->assertJson(['message' => Cancellations::missingReasonMessage(), 'cancel_reason_required' => true]);
        mover222($this, $order, 'Cancelado', ['cancel_reason' => 'Ya no lo quiere'])->assertStatus(422)
            ->assertJson(['message' => Cancellations::missingCategoryMessage(), 'cancel_reason_required' => true]);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'))
            ->and(DB::table('order_cancellations')->count())->toBe(0);

        mover222($this, $order, 'Cancelado', ['cancel_reason' => 'Ya no lo quiere', 'cancel_category' => 'no_lo_quiere'])->assertOk();

        $row = DB::table('order_cancellations')->sole();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'))
            ->and([(int) $row->order_id, (int) $row->user_id, $row->reason, $row->category, $row->source])
            ->toBe([$order->id, 7, 'Ya no lo quiere', 'no_lo_quiere', 'user']);
    });
});

describe('la líder y el Master (reglas 7 y 67)', function () {
    it('la líder mueve los pedidos de su grupo con el flujo de la vendedora; los de fuera de su grupo, no', function () {
        $lara = PedidosBase::rol('Vendedor', 'Lara', 7);
        PedidosBase::rol('Vendedor', 'Ana', 11);
        PedidosBase::rol('Vendedor', 'Beto', 12);
        PedidosBase::grupo($lara, [11]);
        Sanctum::actingAs($lara);

        $deSuGrupo = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 11]);
        mover222($this, $deSuGrupo, 'Llamado 2')->assertOk();

        $deFuera = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 12]);
        mover222($this, $deFuera, 'Llamado 2')->assertForbidden()->assertJson(['message' => 'No tienes permiso para esta orden.']);

        $enAgencia = PedidosBase::pedidoEn('Asignar a agencia', ['agent_id' => 11]);
        mover222($this, $enAgencia, 'Llamado 1')->assertStatus(422)->assertJson(['message' => noPermitido222('Vendedor', 'Asignar a agencia', 'Llamado 1')]);

        expect($deSuGrupo->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 2'))
            ->and($deFuera->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 1'))
            ->and($enAgencia->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));
    });

    it('el Master pasa de un estado a cualquier otro, pero una entregada no la toca', function () {
        Sanctum::actingAs(PedidosBase::rol('Master'));

        $order = PedidosBase::pedidoEn('Llamado 1');
        mover222($this, $order, 'Asignado a repartidor')->assertOk();
        $entregada = PedidosBase::pedidoEn('Entregado');
        mover222($this, $entregada, 'Novedades')->assertForbidden()->assertJson(['message' => 'La orden ya fue entregada. Solo un Admin puede modificarla.']);

        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
            ->and($entregada->fresh()->status_id)->toBe(PedidosBase::estado('Entregado'));
    });
});

describe('los demás roles', function () {
    it('la agencia sigue su flujo: no cancela ni entrega desde «Novedades»', function () {
        Sanctum::actingAs(PedidosBase::rol('Agencia', 'Rapidito', 10));

        $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10]);
        mover222($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk(); // .224: con el motorizado que lo lleva
        mover222($this, $order, 'Cancelado')->assertStatus(422)
            ->assertJson(['message' => noPermitido222('Agencia', 'Asignado a repartidor', 'Cancelado')]);
        $novedad = PedidosBase::pedidoEn('Novedades', ['agency_id' => 10]);
        mover222($this, $novedad, 'Entregado')->assertStatus(422)->assertJson(['message' => noPermitido222('Agencia', 'Novedades', 'Entregado')]);

        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
            ->and($novedad->fresh()->status_id)->toBe(PedidosBase::estado('Novedades'));
    });

    it('la agencia vuelve a poner «En ruta» una «Novedad Solucionada» solo si la novedad fue de ubicación (regla 63)', function () {
        Sanctum::actingAs(PedidosBase::rol('Agencia', 'Rapidito', 10));
        PedidosBase::stock(10, 50, 5); // con stock: ese freno va antes

        $noAtendio = PedidosBase::pedidoEn('Novedad Solucionada', ['agency_id' => 10, 'novedad_type' => 'Cliente no atendio']);
        PedidosBase::linea($noAtendio, 50);
        mover222($this, $noAtendio, 'En ruta')->assertStatus(422)
            ->assertJson(['message' => '⛔ SOLO se puede volver a poner "En Ruta" si la novedad fue por "Cambio de ubicación".']);

        $ubicacion = PedidosBase::pedidoEn('Novedad Solucionada', ['agency_id' => 10, 'novedad_type' => 'Cambio de ubicacion']);
        PedidosBase::linea($ubicacion, 50);
        mover222($this, $ubicacion, 'En ruta', ['rider_name' => 'Pedro'])->assertOk(); // .224: con el motorizado que lo lleva

        expect($noAtendio->fresh()->status_id)->toBe(PedidosBase::estado('Novedad Solucionada'))
            ->and($ubicacion->fresh()->status_id)->toBe(PedidosBase::estado('En ruta'));
    });

    it('el repartidor solo entrega y el operador logístico no cambia estados desde el menú', function () {
        Sanctum::actingAs(PedidosBase::rol('Repartidor', 'Moto', 30));
        $order = PedidosBase::pedidoEn('En ruta', ['deliverer_id' => 30]);
        mover222($this, $order, 'Novedades')->assertForbidden()->assertJson(['message' => 'El rider solo puede marcar la orden como "Entregado".']);

        Sanctum::actingAs(PedidosBase::rol('Operador logístico'));
        mover222($this, $order, 'Novedades')->assertForbidden()->assertJson(['message' => 'Tu usuario solo tiene acceso a su pantalla de logística.']);

        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('En ruta'));
    });

    it('el Admin pasa de un estado a cualquier otro; el Gerente no toca una entregada', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $order = PedidosBase::pedidoEn('Llamado 1');
        mover222($this, $order, 'Asignado a repartidor')->assertOk();

        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $entregada = PedidosBase::pedidoEn('Entregado');
        mover222($this, $entregada, 'Novedades')->assertForbidden()->assertJson(['message' => 'La orden ya fue entregada. Solo un Admin puede modificarla.']);

        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
            ->and($entregada->fresh()->status_id)->toBe(PedidosBase::estado('Entregado'));
    });
});

describe('la marca «Día anterior» (pedidos-1, regla 24)', function () {
    it('se borra cuando la vendedora confirma el pedido: pasa a «Asignar a agencia» con la fecha de confirmación', function () {
        PedidosBase::fingir(true); // el observer que borra la marca y el historial
        Sanctum::actingAs(PedidosBase::rol('Vendedor', 'Gigi', 7));
        PedidosBase::rol('Agencia', 'Rapidito', 10);
        PedidosBase::stock(10, 50, 5);

        $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7, 'reset_count' => 1, 'agency_id' => 10,
            'location' => 'https://maps.app.goo.gl/prueba222']);
        PedidosBase::linea($order, 50);
        DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => 'PAGOMOVIL', 'amount' => 50]);

        mover222($this, $order, 'Asignar a agencia')->assertOk();

        $o = $order->fresh();
        expect($o->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))
            ->and($o->reset_count)->toBe(0)
            ->and($o->received_at)->not->toBeNull()
            ->and(DB::table('order_activity_logs')->where('order_id', $order->id)->pluck('description')->implode(' | '))
            ->toContain('Se borró la marca «Día anterior»');
    });
});

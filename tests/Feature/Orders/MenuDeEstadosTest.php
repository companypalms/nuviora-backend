<?php

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .222 (pedidos-23): el menú de estados de la tarjeta (secciones/pedidos-y-reparto › regla 76), por
// GET /api/orders/{id}/available-statuses. Dueño, 14/12/2026: «Entregado» y «En ruta» se siguen ofreciendo aunque falte
// stock (se corrige la guía, no el código); el que frena es el servidor al elegirlos. En una base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
});

const MAPS222 = 'https://maps.app.goo.gl/prueba222';

function menu222($test, Order $order): array
{
    $r = $test->getJson("/api/orders/{$order->id}/available-statuses")->assertOk()->json();

    return [array_column($r['statuses'], 'description'), $r['validations']];
}

function pago222(Order $order, float $amount): void
{
    DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => 'PAGOMOVIL', 'amount' => $amount]);
}

describe('la vendedora', function () {
    beforeEach(function () {
        Sanctum::actingAs(PedidosBase::rol('Vendedor', 'Gigi', 7));
    });

    it('en «Asignado a vendedor», sin pagos: su flujo sin «Asignar a agencia»', function () {
        $order = PedidosBase::pedidoEn('Asignado a vendedor', ['agent_id' => 7, 'location' => MAPS222]);
        [$statuses, $validations] = menu222($this, $order);

        expect($statuses)->toEqualCanonicalizing(['Asignado a vendedor', 'Llamado 1', 'Esperando Ubicacion', 'Programado para mas tarde',
            'Programado para otro dia', 'Cancelado'])
            ->and($validations['has_payments'])->toBeFalse();
    });

    it('«Asignar a agencia» sale con el pago completo y el link de Maps', function () {
        $order = PedidosBase::pedidoEn('Asignado a vendedor', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);

        expect(menu222($this, $order)[0])->toEqualCanonicalizing(['Asignado a vendedor', 'Llamado 1', 'Esperando Ubicacion', 'Programado para mas tarde',
            'Programado para otro dia', 'Asignar a agencia', 'Cancelado']);
    });

    it('no sale con el pago incompleto, ni con vuelto sin quién lo cubre', function () {
        $poco = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($poco, 30);
        $deMas = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($deMas, 60);
        $conVuelto = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'location' => MAPS222, 'change_covered_by' => 'company']);
        pago222($conVuelto, 60);

        expect(menu222($this, $poco)[0])->not->toContain('Asignar a agencia')
            ->and(menu222($this, $deMas)[0])->not->toContain('Asignar a agencia')
            ->and(menu222($this, $conVuelto)[0])->toContain('Asignar a agencia');
    });

    it('no sale sin la ubicación ni sin la talla; una orden de cambio no pide pagos', function () {
        $sinUbicacion = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7]);
        pago222($sinUbicacion, 50);
        [$statuses, $validations] = menu222($this, $sinUbicacion);
        expect($statuses)->not->toContain('Asignar a agencia')
            ->and($validations['location_problem'])->not->toBeNull();

        $sinTalla = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($sinTalla, 50);
        PedidosBase::linea($sinTalla, 60);
        DB::table('product_variants')->insert(['product_id' => 60, 'title' => 'M', 'is_active' => true]);
        expect(menu222($this, $sinTalla)[0])->not->toContain('Asignar a agencia');

        $cambio = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'is_exchange' => true]);
        expect(menu222($this, $cambio)[0])->toContain('Asignar a agencia');
    });
});

describe('la agencia y el Admin', function () {
    it('la agencia, en «Novedad Solucionada», solo ofrece «En ruta» si la novedad fue de ubicación', function () {
        Sanctum::actingAs(PedidosBase::rol('Agencia', 'Rapidito', 10));
        $noAtendio = PedidosBase::pedidoEn('Novedad Solucionada', ['agency_id' => 10, 'novedad_type' => 'Cliente no atendio']);
        $ubicacion = PedidosBase::pedidoEn('Novedad Solucionada', ['agency_id' => 10, 'novedad_type' => 'Cambio de ubicacion']);

        expect(menu222($this, $noAtendio)[0])->toEqualCanonicalizing(['Novedad Solucionada', 'Novedades', 'Entregado'])
            ->and(menu222($this, $ubicacion)[0])->toEqualCanonicalizing(['Novedad Solucionada', 'Novedades', 'Entregado', 'En ruta']);
    });

    it('el Admin, en «Llamado 1» con pago y link, tiene «Asignar a agencia», «Entregado» y «Cancelado»', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $order = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);

        expect(menu222($this, $order)[0])->toContain('Asignar a agencia', 'Entregado', 'Cancelado');
    });

    it('sin stock, el menú ofrece «En ruta» igual y el servidor lo frena; al Admin no', function () {
        PedidosBase::stock(10, 50, 0);
        $order = PedidosBase::pedidoEn('Asignado a repartidor', ['agency_id' => 10]);
        PedidosBase::linea($order, 50);

        Sanctum::actingAs(PedidosBase::rol('Agencia', 'Rapidito', 10));
        expect(menu222($this, $order)[0])->toContain('En ruta');
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'En ruta'])->assertStatus(422)
            ->assertJson(['message' => 'No hay suficiente stock en el almacén para procesar esta orden.']);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'));

        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'En ruta'])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('En ruta'));
    });
});

// .229 (pedidos-4 y pedidos-9). Primero, lo que NO cambia (pedidos-23): el menú de la vendedora y el de la agencia ya coinciden
// con su flujo (regla 7). Pasan con el código de la .232 y tienen que seguir pasando después del arreglo.
describe('lo que no cambia con la .229', function () {
    it('la vendedora, en «Llamado 1» con el pago y el link: sus 7 de siempre', function () {
        Sanctum::actingAs(PedidosBase::rol('Vendedor', 'Gigi', 7));
        $order = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);

        expect(menu222($this, $order)[0])->toEqualCanonicalizing(['Llamado 1', 'Llamado 2', 'Esperando Ubicacion', 'Programado para mas tarde',
            'Programado para otro dia', 'Asignar a agencia', 'Cancelado']);
    });

    it('la vendedora, en «Pendiente de asignación a agencia» con el pago: sus 4 de siempre (solo «otro dia»)', function () {
        Sanctum::actingAs(PedidosBase::rol('Vendedor', 'Gigi', 7));
        $order = PedidosBase::pedidoEn('Pendiente de asignación a agencia', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);

        expect(menu222($this, $order)[0])->toEqualCanonicalizing(['Pendiente de asignación a agencia', 'Asignar a agencia',
            'Programado para otro dia', 'Cancelado']);
    });

    it('la agencia, en «Asignar a agencia»: sus 3 de siempre', function () {
        Sanctum::actingAs(PedidosBase::rol('Agencia', 'Rapidito', 10));
        $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10]);

        expect(menu222($this, $order)[0])->toEqualCanonicalizing(['Asignar a agencia', 'Asignado a repartidor', 'Novedades']);
    });
});

// .229 (pedidos-9; dueño, 14/12/2026: el menú del Admin no ofrece estados sin columna, y «Rechazado» tiene la suya). Los 20
// estados con columna en el tablero del Admin, el Gerente y el Master (secciones/pedidos-y-reparto › regla 6), en su orden.
const COLUMNAS229 = ['Novedades', 'Novedad Solucionada', 'Nuevo', 'Sin Stock', 'Reprogramado para hoy', 'Asignado a vendedor', 'Llamado 1',
    'Llamado 2', 'Llamado 3', 'Esperando Ubicacion', 'Confirmado', 'Pendiente de asignación a agencia', 'Asignar a agencia',
    'Asignado a repartidor', 'En ruta', 'Programado para mas tarde', 'Programado para otro dia', 'Entregado', 'Cancelado', 'Rechazado'];

describe('el menú del Admin, el Gerente y el Master (.229, pedidos-9)', function () {
    beforeEach(function () {
        // los de la lista compartida con usuarios, tiendas y monedas (StatusSeeder): 28 en total
        foreach ([26 => 'Activo', 27 => 'Inactivo', 28 => 'Por aprobar entrega'] as $id => $description) {
            DB::table('statuses')->insert(['id' => $id, 'description' => $description]);
        }
    });

    it('el Admin, en «Llamado 1» con el pago y el link: exactamente los 20 con columna, con «Rechazado»', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $order = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);

        $statuses = menu222($this, $order)[0];
        expect($statuses)->toEqualCanonicalizing(COLUMNAS229)
            ->and($statuses)->not->toContain('Activo', 'Inactivo', 'Reprogramado', 'Por aprobar entrega', 'Por aprobar rechazo',
                'Por aprobar cambio de ubicacion', 'Cambio de ubicacion', 'Asignar repartidor');
    });

    it('el Gerente y el Master, el mismo pedido: los mismos 20', function () {
        $order = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);

        foreach (['Gerente', 'Master'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            expect(menu222($this, $order)[0])->toEqualCanonicalizing(COLUMNAS229);
        }
    });

    it('un pedido que ya está en un estado viejo lo muestra (marcado) y los 20 de siempre', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $order = PedidosBase::pedidoEn('Reprogramado', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);

        expect(menu222($this, $order)[0])->toEqualCanonicalizing([...COLUMNAS229, 'Reprogramado']);
    });
});

// .229 (pedidos-4): los dos «Programado…» del menú abren «Postponer Orden», así que salen solo si ese rol puede reprogramar el
// pedido (PostponeRules). Al Gerente y al Master no les salen en un cancelado ni en uno entregado; al Admin, sí.
describe('los «Programado…» del menú (.229, pedidos-4)', function () {
    it('un cancelado: el Gerente y el Master ven los 18 (sin los dos Programados); el Admin, los 20', function () {
        $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);
        $sinProgramados = array_values(array_diff(COLUMNAS229, ['Programado para mas tarde', 'Programado para otro dia']));

        foreach (['Gerente', 'Master'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            expect(menu222($this, $order)[0])->toEqualCanonicalizing($sinProgramados);
        }
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        expect(menu222($this, $order)[0])->toEqualCanonicalizing(COLUMNAS229);
    });

    it('una entregada: el Gerente ve los 18; el Admin, los 20', function () {
        $order = PedidosBase::pedidoEn('Entregado', ['agent_id' => 7, 'location' => MAPS222]);
        pago222($order, 50);

        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        expect(menu222($this, $order)[0])->toEqualCanonicalizing(array_values(array_diff(COLUMNAS229, ['Programado para mas tarde', 'Programado para otro dia'])));
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        expect(menu222($this, $order)[0])->toEqualCanonicalizing(COLUMNAS229);
    });

    it('la vendedora, en un cancelado suyo: solo el estado que tiene', function () {
        Sanctum::actingAs(PedidosBase::rol('Vendedor', 'Gigi', 7));
        $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7, 'location' => MAPS222]);

        expect(menu222($this, $order)[0])->toBe(['Cancelado']);
    });
});

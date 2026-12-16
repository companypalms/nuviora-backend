<?php

use App\Services\Metrics\Period;
use App\Services\Metrics\Rules\LossRules;
use Carbon\CarbonImmutable;

// Panel del dueño (guias/DICCIONARIO-METRICAS.md, §4 y §8): las reglas de "Pérdidas", con pedidos inventados.

$now = CarbonImmutable::parse('2026-10-29 10:15:00', 'America/Caracas');
$week = Period::fromPreset('custom', '2026-10-19', '2026-10-25', $now);
$order = fn (string $status, array $extra = []) => $extra + [
    'created_at' => '2026-10-20 09:00:00', 'order_number' => 'A1', 'kind' => 'normal',
    'outcome' => match ($status) { 'Entregado' => 'delivered', 'Cancelado', 'Rechazado' => 'not_delivered', default => 'open' },
    'status' => $status, 'novedad_type' => null, 'shipping' => 0, 'refunded' => 0,
    'category' => null, 'source' => null, 'reason' => null, 'cancelled_at' => null, 'previous_status' => null, 'user_name' => null, 'user_role' => null,
];
$cancel = fn (string $category, string $previous, string $role = 'Vendedor', string $source = 'user', array $extra = []) => $order('Cancelado', $extra + [
    'category' => $category, 'source' => $source, 'reason' => 'Motivo escrito de prueba', 'cancelled_at' => '2026-10-20 12:00:00',
    'previous_status' => $previous, 'user_name' => 'María José Pérez', 'user_role' => $role,
]);

describe('Pérdidas', function () use ($week, $order, $cancel) {
    it('cuenta cancelados por motivo, momento y quién, solo de los pedidos creados en el período', function () use ($week, $order, $cancel) {
        $r = LossRules::compute([
            $cancel('no_contesta', 'Llamado 2'),
            $cancel('no_contesta', 'Asignado a vendedor'),
            $cancel('dinero', 'En ruta', 'Admin'),
            $cancel('sin_stock', 'Llamado 1', 'Vendedor', 'user', ['created_at' => '2026-10-26 09:00:00']), // de otra semana
            $order('Entregado'),
        ], $week);
        expect($r['totals']['created'])->toBe(4);
        expect($r['totals']['cancelled'])->toBe(3);
        expect(array_column($r['reasons'], 'count', 'key'))->toBe(['no_contesta' => 2, 'dinero' => 1]);
        expect($r['reasons'][0]['label'])->toBe('No contesta / no se pudo contactar');
        expect(array_column($r['stages'], 'count', 'key'))->toBe(['before_contact' => 1, 'calls' => 1, 'street' => 1]);
        expect(array_column($r['who'], 'count', 'key'))->toBe(['seller' => 2, 'admin' => 1]);
    });

    it('las cancelaciones de antes de la lista, las del cierre y las sin registro salen aparte', function () use ($week, $order, $cancel) {
        $r = LossRules::compute([
            $order('Cancelado', ['source' => 'user', 'reason' => 'motivo viejo sin lista', 'user_role' => 'Vendedor', 'previous_status' => 'Llamado 1']),
            $order('Cancelado', ['source' => 'system', 'category' => 'sistema', 'reason' => 'Sistema: ...', 'previous_status' => 'Llamado 1']),
            $order('Cancelado'),
        ], $week);
        expect(array_column($r['reasons'], 'count', 'key'))->toBe(['sin_lista' => 1, 'sistema' => 1, 'sin_registro' => 1]);
        expect(array_column($r['who'], 'count', 'key'))->toBe(['seller' => 1, 'system' => 1, 'unknown' => 1]);
        expect(count($r['latest']))->toBe(1); // solo lo que escribió una persona
    });

    it('agrupa los rechazos por su última novedad, y suma lo perdido en envíos y lo devuelto', function () use ($week, $order) {
        $r = LossRules::compute([
            $order('Rechazado', ['novedad_type' => 'No atendió', 'shipping' => 4]),
            $order('Rechazado', ['novedad_type' => 'No atendió', 'shipping' => 3.5]),
            $order('Rechazado', ['shipping' => 4]),
            $order('Entregado', ['shipping' => 4, 'refunded' => 25]),
            $order('Asignar a agencia', ['shipping' => 4]),
        ], $week);
        expect($r['totals']['rejected'])->toBe(3);
        expect(array_column($r['novelties'], 'count', 'label'))->toBe(['No atendió' => 2, 'Sin novedad registrada' => 1]);
        expect($r['totals']['failed_shipping'])->toBe(11.5); // solo de los que no se entregaron
        expect($r['totals']['refunded'])->toBe(25.0);
    });

    it('cuenta cambios y devoluciones aparte, sin mezclarlos con los pedidos', function () use ($week, $order) {
        $r = LossRules::compute([$order('Entregado', ['kind' => 'exchange']), $order('Entregado', ['kind' => 'return']), $order('Cancelado', ['kind' => 'exchange'])], $week);
        expect($r['totals']['returns'])->toBe(3);
        expect($r['totals']['created'])->toBe(0);
        expect($r['totals']['cancelled'])->toBe(0);
    });

    it('la lista de motivos escritos va de la más nueva a la más vieja, con el primer nombre de la vendedora', function () use ($week, $cancel) {
        $r = LossRules::compute([
            $cancel('no_contesta', 'Llamado 1', 'Vendedor', 'user', ['cancelled_at' => '2026-10-20 10:00:00', 'order_number' => 'VIEJA']),
            $cancel('dinero', 'Llamado 1', 'Vendedor', 'user', ['cancelled_at' => '2026-10-21 10:00:00', 'order_number' => 'NUEVA']),
        ], $week);
        expect(array_column($r['latest'], 'order_number'))->toBe(['NUEVA', 'VIEJA']);
        expect($r['latest'][0]['who'])->toBe('María');
        expect($r['latest'][0]['category'])->toBe('No tiene el dinero / precio');
    });

    it('las tarjetas: bajar es lo bueno, y muestran la cuenta', function () use ($week, $cancel, $order) {
        $t = LossRules::compute([$cancel('no_contesta', 'Llamado 1'), $order('Entregado'), $order('Entregado'), $order('Entregado')], $week)['totals'];
        $cards = array_column(LossRules::cards($t, $t, false), null, 'key');
        expect($cards['cancelled']['better'])->toBe('lower');
        expect($cards['cancelled']['detail'])->toBe('1 cancelado de 4 creados (25,0 %)');
        expect($cards['returns']['detail'])->toBe('0 cambios y 0 devoluciones');
    });
});

// panel-y-reportes-12 = negocio-5 (dueño, 14/12/2026): por qué no lo recibieron. El motivo de la lista que se eligió al
// marcar «Rechazado» o al cancelar un pedido que salió (la misma lista), y aparte los rechazos por su última novedad, con los
// nombres de las tres ventanas de novedades juntos.
describe('¿Por qué no lo recibieron?', function () use ($week, $order, $cancel) {
    it('los rechazos por su última novedad juntan los nombres de las tres ventanas', function () use ($week, $order) {
        $types = ['Cliente no atendio', 'Cliente no responde', 'No atendió', 'Cambio de ubicacion', 'Cambio de ubicación o dirección', 'Rechazado', null,
            'Cambio de metodo de pago', 'Cliente tarda en bajar', 'algo que nadie escribe así'];
        $r = LossRules::compute(array_map(fn ($t) => $order('Rechazado', ['novedad_type' => $t]), $types), $week);

        expect(array_column($r['novelties'], 'count', 'label'))->toBe([
            'No atendió' => 3, 'Cambió ubicación' => 2, 'Rechazado' => 1, 'Sin novedad registrada' => 1, 'Cambió método de pago' => 1,
            'Cliente tarda en bajar' => 1, 'Otro' => 1,
        ]);
        expect($r['totals']['rejected'])->toBe(10);
    });

    it('el motivo de la lista: los rechazos y los cancelados después de salir; los rechazos de antes, «Sin motivo elegido»', function () use ($week, $order, $cancel) {
        $r = LossRules::compute([
            $order('Rechazado', ['rejection_reason' => 'sin_dinero']),
            $order('Rechazado', ['rejection_reason' => 'sin_dinero']),
            $order('Rechazado', ['rejection_reason' => 'no_estaba']),
            ...array_fill(0, 4, $order('Rechazado')),
            $cancel('dice_entregado', 'Novedades'),
            $cancel('no_contesta', 'Llamado 1'), // de la lista de siempre: no salió, no va aquí
        ], $week);

        expect(array_map(fn ($x) => [$x['label'], $x['rejected'], $x['cancelled']], $r['door']))->toBe([
            ['No tenía el dinero', 2, 0],
            ['No contesta o no estaba', 1, 0],
            ['Dice que sí se lo entregaron', 0, 1],
            ['Sin motivo elegido', 4, 0],
        ]);
        expect($r['totals']['rejected'])->toBe(7)
            ->and(array_column($r['reasons'], 'label', 'key')['dice_entregado'])->toBe('Dice que sí se lo entregaron')
            ->and(LossRules::reasonLabel('otro_puerta'))->toBe('Otro (ya había salido)')
            ->and(LossRules::reasonLabel('otro'))->toBe('Otro');
    });

    it('sin rechazos ni cancelados después de salir, la lista vacía', function () use ($week, $order) {
        expect(LossRules::compute([$order('Entregado')], $week)['door'])->toBe([]);
    });

    // Revisión: la venta no reportada que el dueño le cobró a la agencia (.229: orders.unreported_sale_at) queda «Rechazado» o
    // «Cancelado», pero el Panel la cuenta como entregada (outcome delivered: Ventas, Dinero y el historial del cliente). Pérdidas
    // la contaba además como que el cliente no lo recibió: justo el caso «Dice que sí se lo entregaron».
    it('la venta no reportada cobrada no es un rechazo ni una cancelación', function () use ($week, $order, $cancel) {
        $sold = ['outcome' => 'delivered', 'shipping' => 3];
        $r = LossRules::compute([
            $order('Rechazado', $sold + ['rejection_reason' => 'dice_entregado', 'novedad_type' => 'No atendió']),
            $cancel('dice_entregado', 'Novedades', 'Vendedor', 'user', $sold),
            $order('Rechazado', ['rejection_reason' => 'sin_dinero', 'shipping' => 3]),
            $cancel('no_estaba', 'Novedades', 'Vendedor', 'user', ['shipping' => 3]),
        ], $week);

        expect($r['totals'])->toMatchArray(['created' => 4, 'rejected' => 1, 'cancelled' => 1, 'failed_orders' => 2, 'failed_shipping' => 6.0])
            ->and(array_map(fn ($x) => [$x['key'], $x['rejected'], $x['cancelled']], $r['door']))->toBe([['sin_dinero', 1, 0], ['no_estaba', 0, 1]])
            ->and(array_column($r['reasons'], 'count', 'key'))->toBe(['no_estaba' => 1])
            ->and(array_column($r['novelties'], 'count', 'label'))->toBe(['Sin novedad registrada' => 1])
            ->and(array_column($r['who'], 'count', 'key'))->toBe(['seller' => 1])
            ->and(array_column($r['latest'], 'category'))->toBe(['No contesta o no estaba']);
    });
});

// .249 (negocio-6; secciones/panel-y-reportes › regla 80): ¿por qué cambian o devuelven? Por motivo, en el orden fijo de
// la lista, y por producto, del que más tiene al que menos. Cuenta pedidos, no dinero.
describe('¿Por qué cambian o devuelven?', function () {
    it('cuenta los cambios y los reembolsos por motivo y por producto; lo de antes sale «Sin motivo (de antes)»', function () {
        $r = LossRules::returnsWhy(
            [['product' => 'Comprimax', 'reason' => 'talla'], ['product' => 'Comprimax', 'reason' => 'talla'],
                ['product' => 'Comprimax', 'reason' => 'defecto'], ['product' => 'Releev', 'reason' => null]],
            [['product' => 'Comprimax', 'reason' => 'no_esperado'], ['product' => 'Releev', 'reason' => 'otro']],
        );

        expect(array_map(fn ($x) => [$x['label'], $x['exchanges'], $x['refunds']], $r['by_reason']))->toBe([
            ['Talla', 2, 0],
            ['Defecto', 1, 0],
            ['No era lo que esperaba', 0, 1],
            ['Otro', 0, 1],
            ['Sin motivo (de antes)', 1, 0],
        ]);
        expect(array_column($r['by_product'], 'product'))->toBe(['Comprimax', 'Releev'])
            ->and($r['by_product'][0]['counts'])->toBe(['talla' => 2, 'defecto' => 1, 'no_esperado' => 1, 'otro' => 0, 'none' => 0])
            ->and($r['by_product'][0]['total'])->toBe(4)
            ->and($r['by_product'][1]['counts'])->toBe(['talla' => 0, 'defecto' => 0, 'no_esperado' => 0, 'otro' => 1, 'none' => 1])
            ->and($r['by_product'][1]['total'])->toBe(2);
    });

    it('sin cambios ni reembolsos, las dos listas vacías', function () {
        expect(LossRules::returnsWhy([], []))->toBe(['by_reason' => [], 'by_product' => []]);
    });
});

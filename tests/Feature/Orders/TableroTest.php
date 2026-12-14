<?php

use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .222 (pedidos-23): el tablero de «Órdenes» (secciones/pedidos-y-reparto › regla 77). GET /api/kanban-data trae las 15
// más recientes de cada columna (por updated_at y después por id) y su total; GET /api/orders trae las que siguen. En una
// base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    Carbon::setTestNow('2026-12-14 15:00:00');
});

/**
 * 45 pedidos en «Llamado 1», sin productos: el n.º i (1 a 40) cambió a las 15:00 menos i minutos y del 41 al 45, los cinco
 * a las 14:00. Devuelve sus ids en el orden del tablero: del 1 al 40 y después del 45 al 41 (a la misma hora, el id mayor
 * primero).
 */
function columna222(): array
{
    $ids = [];
    foreach (range(1, 45) as $i) {
        $at = $i <= 40 ? Carbon::parse('2026-12-14 15:00:00')->subMinutes($i) : Carbon::parse('2026-12-14 14:00:00');
        $ids[$i] = PedidosBase::pedidoEn('Llamado 1', ['name' => "#{$i}", 'updated_at' => $at])->id;
    }

    return array_merge(array_map(fn ($i) => $ids[$i], range(1, 40)), array_map(fn ($i) => $ids[$i], range(45, 41)));
}

it('como Admin, «Llamado 1» trae primero las 15 más recientes y el total de la columna', function () {
    $orden = columna222();
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    $columna = $this->getJson('/api/kanban-data')->assertOk()->json('data')['Llamado 1'];

    expect($columna['total'])->toBe(45)
        ->and(array_column($columna['items'], 'id'))->toBe(array_slice($orden, 0, 15));
});

it('sin «after», la lista pagina como hoy (la vista sencilla): de a 25 y la página 2 empieza en el n.º 26', function () {
    $orden = columna222();
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    $pagina = fn (int $page) => $this->getJson('/api/orders?' . http_build_query(['status' => 'Llamado 1', 'per_page' => 25, 'page' => $page]))->assertOk();
    $p1 = $pagina(1);
    $p2 = $pagina(2);

    expect(array_column($p1->json('data'), 'id'))->toBe(array_slice($orden, 0, 25))
        ->and(array_column($p2->json('data'), 'id'))->toBe(array_slice($orden, 25))
        ->and($p2->json('meta'))->toMatchArray(['current_page' => 2, 'per_page' => 25, 'total' => 45, 'last_page' => 2]);
});

it('la agencia ve solo lo suyo y sin la vendedora: 20 en «Asignar a agencia», las 15 primeras al cargar', function () {
    $agencia = PedidosBase::rol('Agencia', 'Rapidito', 10);
    foreach (range(1, 20) as $i) {
        PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10, 'agent_id' => 7, 'updated_at' => Carbon::parse('2026-12-14 15:00:00')->subMinutes($i)]);
    }
    foreach (range(1, 5) as $i) {
        PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 11, 'agent_id' => 7]);
    }
    Sanctum::actingAs($agencia);

    $columna = $this->getJson('/api/kanban-data')->assertOk()->json('data')['Asignar a agencia'];

    expect($columna['total'])->toBe(20)
        ->and($columna['items'])->toHaveCount(15)
        ->and(array_unique(array_column($columna['items'], 'agency_id')))->toBe([10])
        ->and(array_unique(array_column($columna['items'], 'agent_id')))->toBe([null]);
});

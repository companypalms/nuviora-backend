<?php

use App\Services\Agencies\AgencyRouter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .222 (pedidos-23): el tablero de «Órdenes» (secciones/pedidos-y-reparto › regla 77). GET /api/kanban-data trae las 15
// más recientes de cada columna (por updated_at y después por id), su total y su next_cursor; GET /api/orders con after
// trae las que siguen a esa tarjeta (diseno-1: por cursor, no por páginas, así no se salta ninguna aunque se muevan otras).
// En una base en memoria.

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

/** Lo que sigue en la columna después de la tarjeta del cursor, como lo pide el panel al bajar (de a 25). */
function siguientes222($test, string $cursor, string $estado = 'Llamado 1')
{
    return $test->getJson('/api/orders?' . http_build_query(['status' => $estado, 'per_page' => 25, 'after' => $cursor]))->assertOk();
}

it('como Admin, «Llamado 1» trae primero las 15 más recientes y el total de la columna', function () {
    $orden = columna222();
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    $columna = $this->getJson('/api/kanban-data')->assertOk()->json('data')['Llamado 1'];

    expect($columna['total'])->toBe(45)
        ->and(array_column($columna['items'], 'id'))->toBe(array_slice($orden, 0, 15))
        ->and($columna['next_cursor'])->toBe("2026-12-14 14:45:00|{$orden[14]}");
});

it('al bajar sigue desde la última tarjeta: 15 + 25 + 5, los 45 sin repetir y en el orden del tablero', function () {
    $orden = columna222();
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    $columna = $this->getJson('/api/kanban-data')->assertOk()->json('data')['Llamado 1'];
    $segundo = siguientes222($this, $columna['next_cursor']);
    $tercero = siguientes222($this, $segundo->json('meta.next_cursor'));

    expect(array_column($segundo->json('data'), 'id'))->toBe(array_slice($orden, 15, 25))
        ->and($segundo->json('meta'))->toMatchArray(['total' => 45, 'per_page' => 25, 'has_more' => true])
        ->and(array_column($tercero->json('data'), 'id'))->toBe(array_slice($orden, 40)) // del 45 al 41: misma hora, id mayor primero
        ->and($tercero->json('meta'))->toMatchArray(['total' => 45, 'has_more' => false]);

    $todos = array_merge(array_column($columna['items'], 'id'), array_column($segundo->json('data'), 'id'), array_column($tercero->json('data'), 'id'));
    expect($todos)->toBe($orden)->and(array_unique($todos))->toHaveCount(45);
});

it('si 3 de las 15 cargadas pasan a «Llamado 2» sin avisar al panel, el lote siguiente igual empieza en el n.º 16', function () {
    $orden = columna222();
    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $cursor = $this->getJson('/api/kanban-data')->assertOk()->json('data')['Llamado 1']['next_cursor'];

    // Otra persona las mueve y al panel no le llega el aviso (la líder en su grupo, el cierre, otra agencia…)
    DB::table('orders')->whereIn('id', [$orden[1], $orden[6], $orden[11]])
        ->update(['status_id' => PedidosBase::estado('Llamado 2'), 'updated_at' => now()]);

    $lote = siguientes222($this, $cursor);

    // Por páginas (page=2) el lote empezaría en el n.º 26: se saltaba del 16 al 25
    expect(array_column($lote->json('data'), 'id'))->toBe(array_slice($orden, 15, 25))
        ->and($lote->json('meta.total'))->toBe(42);
});

it('el cursor se toma antes de pasar a «Sin Stock» la que no tiene stock: el lote siguiente empieza en el n.º 16', function () {
    $orden = columna222();
    // El n.º 15, la última que manda el tablero, sin stock en su agencia (y sin otra agencia de la ciudad que lo tenga)
    $this->mock(AgencyRouter::class)->shouldReceive('provisional')->andReturn(false);
    PedidosBase::stock(10, 50, 0);
    DB::table('orders')->where('id', $orden[14])->update(['agency_id' => 10]);
    PedidosBase::linea($orden[14], 50);
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    $cursor = $this->getJson('/api/kanban-data')->assertOk()->json('data')['Llamado 1']['next_cursor'];

    // Al cargar, el tablero la pasó a «Sin Stock» (y le cambió updated_at); el cursor es el de antes
    expect(DB::table('orders')->where('id', $orden[14])->value('status_id'))->toBe(PedidosBase::estado('Sin Stock'))
        ->and($cursor)->toBe("2026-12-14 14:45:00|{$orden[14]}")
        ->and(array_column(siguientes222($this, $cursor)->json('data'), 'id'))->toBe(array_slice($orden, 15, 25));
});

it('límite que queda: si el n.º 30 cambia mientras se baja, sube arriba de su columna y el lote sigue sin él', function () {
    $orden = columna222();
    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $cursor = $this->getJson('/api/kanban-data')->assertOk()->json('data')['Llamado 1']['next_cursor'];

    DB::table('orders')->where('id', $orden[29])->update(['updated_at' => now()]);
    $lote = siguientes222($this, $cursor);

    // Del 16 al 40 trae 24 (todos menos el 30) y después el 45; el 30 lo trae el aviso en vivo o «Actualizar la lista»
    $sinEl30 = array_values(array_diff(array_slice($orden, 15, 25), [$orden[29]]));
    expect(array_column($lote->json('data'), 'id'))->toBe([...$sinEl30, $orden[40]])
        ->and($lote->json('meta.has_more'))->toBeTrue()
        ->and(array_column(siguientes222($this, $lote->json('meta.next_cursor'))->json('data'), 'id'))->toBe(array_slice($orden, 41));
});

it('un «after» con otra forma da 422', function () {
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    $this->getJson('/api/orders?' . http_build_query(['status' => 'Llamado 1', 'after' => '2026-12-14|15']))->assertStatus(422);
    $this->getJson('/api/orders?' . http_build_query(['status' => 'Llamado 1', 'after' => '14/12/2026 14:45:00|15']))->assertStatus(422);
});

it('sin «after», la lista pagina como hoy (la vista sencilla): de a 25 y la página 2 empieza en el n.º 26', function () {
    $orden = columna222();
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    $pagina = fn (int $page) => $this->getJson('/api/orders?' . http_build_query(['status' => 'Llamado 1', 'per_page' => 25, 'page' => $page]))->assertOk();
    $p1 = $pagina(1);
    $p2 = $pagina(2);

    expect(array_column($p1->json('data'), 'id'))->toBe(array_slice($orden, 0, 25))
        ->and($p1->json('meta'))->toMatchArray(['current_page' => 1, 'has_more' => true, 'next_cursor' => "2026-12-14 14:35:00|{$orden[24]}"])
        ->and(array_column($p2->json('data'), 'id'))->toBe(array_slice($orden, 25))
        ->and($p2->json('meta'))->toMatchArray(['current_page' => 2, 'per_page' => 25, 'total' => 45, 'last_page' => 2,
            'has_more' => false, 'next_cursor' => "2026-12-14 14:00:00|{$orden[44]}"]);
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

    // Al bajar, las 5 suyas que faltan y ninguna de la otra agencia
    $resto = siguientes222($this, $columna['next_cursor'], 'Asignar a agencia');
    expect($resto->json('data'))->toHaveCount(5)
        ->and(array_unique(array_column($resto->json('data'), 'agency_id')))->toBe([10])
        ->and($resto->json('meta'))->toMatchArray(['total' => 20, 'has_more' => false])
        ->and(array_unique(array_merge(array_column($columna['items'], 'id'), array_column($resto->json('data'), 'id'))))->toHaveCount(20);
});

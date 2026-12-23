<?php

use App\Jobs\CalculateDeliveryRoute;
use App\Jobs\ResolveOrderLocation;
use App\Models\AgencyTrip;
use App\Models\Order;
use App\Models\OrderDeliveryRoute;
use App\Observers\OrderDeliveryObserver;
use App\Observers\OrderLogisticsObserver;
use App\Services\Agencies\AgencyTrips;
use App\Services\Delivery\DeliveryRoutes;
use App\Services\Delivery\MissingRoutes;
use App\Services\Delivery\OrderLocations;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CarrerasBase;
use Tests\Support\PedidosBase;

// Pregunta 124 (dueño, 23/12/2026; FICHA-CINCO-ARREGLOS-DE-DINERO, versión A): a ningún pedido le falta su ruta. El choque de verdad (varios
// procesos a la vez) solo pasa en MySQL y se probó aparte; aquí, lo que se hace con ese error y la búsqueda de cada hora.

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00');
    CarrerasBase::esquema();
    Queue::fake();
    Schema::drop('order_delivery_routes');
    Schema::create('order_delivery_routes', function ($t) {
        $t->id();
        foreach (['order_id', 'agency_id', 'warehouse_id', 'city_id', 'agency_tariff_id', 'agency_tariff_range_id', 'distance_approved_by', 'created_by'] as $c) {
            $t->unsignedBigInteger($c)->nullable();
        }
        foreach (['origin_lat', 'origin_lng', 'destination_lat', 'destination_lng'] as $c) {
            $t->decimal($c, 10, 7)->nullable();
        }
        $t->text('maps_url')->nullable();
        $t->unsignedInteger('distance_meters')->nullable();
        $t->decimal('distance_km', 10, 3)->nullable();
        $t->date('tariff_date');
        $t->decimal('expected_cost', 10, 2)->nullable();
        $t->string('calculation_status');
        $t->string('error')->nullable();
        $t->unsignedSmallInteger('attempts')->default(0);
        foreach (['last_attempt_at', 'calculated_at', 'superseded_at', 'distance_approved_at'] as $c) {
            $t->timestamp($c)->nullable();
        }
        $t->boolean('is_active')->default(true);
        $t->string('reason');
        $t->boolean('requires_review')->default(false);
        $t->string('review_note')->nullable();
        $t->timestamps();
    });
    app()->forgetInstance(DeliveryRoutes::class);
    Order::flushEventListeners(); // cada prueba decide qué observer corre
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de la agencia 5, guardado hace dos horas (o cuando se diga), sin ruta. */
function rutPedido(string $estado = 'Asignar a agencia', array $extra = [], string $guardado = '2026-12-22 08:00:00'): Order
{
    $o = PedidosBase::pedidoEn($estado, $extra + ['agency_id' => 5]);
    DB::table('orders')->where('id', $o->id)->update(['updated_at' => $guardado]);

    return Order::find($o->id);
}

function rutCarrera(Order $o, string $dia, array $extra = []): AgencyTrip
{
    return AgencyTrip::create($extra + ['order_id' => $o->id, 'agency_id' => 5, 'type' => 'normal', 'price_usd' => 3, 'trip_date' => $dia, 'started_at' => $dia]);
}

function rutActivas(Order $o)
{
    return OrderDeliveryRoute::where('order_id', $o->id)->where('is_active', true)->get();
}

/** El error 1213 o el que se diga, como lo da la base. */
function rutChoque(int $codigo = 1213): QueryException
{
    $estado = $codigo === 1213 ? '40001' : 'HY000';
    $pdo = new PDOException("SQLSTATE[{$estado}]: {$codigo} choque");
    $pdo->errorInfo = [$estado, $codigo, 'choque'];

    return new QueryException('mysql', 'insert', [], $pdo);
}

it('la ruta se crea una vez y, si cambia la agencia, la nueva reemplaza a la anterior', function () {
    $o = rutPedido();
    $s = app(DeliveryRoutes::class);
    $primera = $s->refresh($o, 'asignacion');
    $primera->update(['distance_meters' => 5000]); // ya calculada: no se completa, se reemplaza
    expect($s->refresh($o, 'asignacion')->id)->toBe($primera->id)->and(rutActivas($o))->toHaveCount(1);

    $o->agency_id = 6;
    $segunda = $s->refresh($o, 'cambio_agencia');
    expect(rutActivas($o)->pluck('id')->all())->toBe([$segunda->id])
        ->and($segunda->agency_id)->toBe(6)
        ->and($primera->fresh()->superseded_at)->not->toBeNull();
});

it('primero aparta el pedido y busca la ruta por su id: nunca la aparta cuando no hay ninguna', function () {
    // El candado no se ve en sqlite: se mira el orden y la forma de las consultas. Buscar con candado una ruta que no existe es lo que bloqueaba
    DB::connection()->setQueryGrammar(new class(DB::connection()) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
        protected function compileLock(Illuminate\Database\Query\Builder $query, $value)
        {
            return $value ? '/* candado */' : '';
        }
    });
    $o = rutPedido();
    $vistas = [];
    DB::listen(function ($q) use (&$vistas) {
        if (str_contains($q->sql, 'candado')) {
            $vistas[] = [str_contains($q->sql, 'order_delivery_routes') ? 'ruta' : 'pedido', (bool) preg_match('/where "\w+"\."id" = \?/', $q->sql)];
        }
    });
    app(DeliveryRoutes::class)->refresh($o, 'asignacion');
    expect($vistas)->toBe([['pedido', true]]);

    $vistas = [];
    app(DeliveryRoutes::class)->refresh($o, 'asignacion');
    expect($vistas)->toBe([['pedido', true], ['ruta', true]]);
});

it('un choque se repite; dentro de otra transacción, sale a la primera', function () {
    $o = rutPedido();
    $veces = 0;
    OrderDeliveryRoute::creating(function () use (&$veces) {
        if (++$veces === 1) {
            throw rutChoque();
        }
    });
    expect(app(DeliveryRoutes::class)->refresh($o, 'asignacion'))->not->toBeNull()->and($veces)->toBe(2)->and(rutActivas($o))->toHaveCount(1);

    $otro = rutPedido();
    $veces = 0;
    expect(fn () => DB::transaction(fn () => app(DeliveryRoutes::class)->refresh($otro, 'asignacion')))->toThrow(QueryException::class);
    expect($veces)->toBe(1)->and(rutActivas($otro))->toHaveCount(0)->and(DB::transactionLevel())->toBe(0);
});

it('los que atrapan errores dejan pasar solo el choque que deshizo la transacción', function (Throwable $error, bool $sale) {
    $o = rutPedido('En ruta');
    $o->syncChanges();
    $o->status_id = PedidosBase::estado('Entregado');
    $o->syncChanges();
    app()->instance(DeliveryRoutes::class, Mockery::mock(DeliveryRoutes::class)->shouldReceive('refresh')->andThrow($error)->getMock());
    app()->instance(AgencyTrips::class, Mockery::mock(AgencyTrips::class)->shouldReceive('onStatusChange')->andThrow($error)->getMock());
    $observers = [new OrderDeliveryObserver(app(OrderLocations::class), app(DeliveryRoutes::class)), new OrderLogisticsObserver()];
    foreach ($observers as $observer) {
        $dentro = fn () => DB::transaction(fn () => $observer->updated($o));
        $sale ? expect($dentro)->toThrow($error::class) : $dentro();
        $observer->updated($o); // sin transacción nunca sale: el pedido ya se guardó
    }
    expect(DB::transactionLevel())->toBe(0);
})->with([
    'choque 1213' => [fn () => rutChoque(), true],
    'choque 1020 de MariaDB' => [fn () => rutChoque(1020), true],
    'envuelto por Laravel' => [fn () => new DeadlockException('choque', 0, rutChoque()), true],
    'espera agotada 1205' => [fn () => rutChoque(1205), false],
    'cualquier otro' => [fn () => new RuntimeException('otro'), false],
]);

it('la carrera se abre aunque falle la ruta, pero no después de un choque que deshizo todo', function () {
    $abrir = function (Throwable $error) {
        app()->instance(DeliveryRoutes::class, Mockery::mock(DeliveryRoutes::class)->shouldReceive('refresh')->andThrow($error)->getMock());
        $o = rutPedido('En ruta');

        return DB::transaction(fn () => app(AgencyTrips::class)->onStatusChange($o, PedidosBase::estado('Asignado a repartidor'), (int) $o->status_id));
    };
    expect($abrir(new RuntimeException('Google'))->delivery_route_id)->toBeNull();
    expect(fn () => $abrir(rutChoque()))->toThrow(QueryException::class);
    expect(AgencyTrip::count())->toBe(1);
});

it('cada hora se crea la ruta que faltaba, con el tarifario del día de la carrera, y la carrera la toma', function () {
    $sinCarrera = rutPedido();
    $entregado = rutPedido('Entregado');
    $carrera = rutCarrera($entregado, '2026-12-18');
    $cancelado = rutPedido('Cancelado');
    $suya = rutCarrera($cancelado, '2026-12-19');

    $this->artisan('delivery:retry')->expectsOutputToContain('Rutas que faltaban: 3. Carreras enlazadas: 2.')->assertSuccessful();

    expect(rutActivas($sinCarrera)->first()->tariff_date->toDateString())->toBe('2026-12-22')
        ->and(rutActivas($entregado)->first()->tariff_date->toDateString())->toBe('2026-12-18')
        ->and($carrera->fresh()->delivery_route_id)->toBe(rutActivas($entregado)->first()->id)
        ->and($suya->fresh()->delivery_route_id)->toBe(rutActivas($cancelado)->first()->id);

    // La segunda vuelta no encuentra nada
    expect(app(MissingRoutes::class)->pending()->all())->toBe([])->and(OrderDeliveryRoute::count())->toBe(3);
});

it('no toca lo que está bien, lo reciente, lo viejo ni lo que no está con una agencia', function () {
    $bien = rutPedido();
    $ruta = app(DeliveryRoutes::class)->refresh($bien, 'asignacion');
    // Otra ubicación desde entonces: la búsqueda no la recalcula (eso lo hace su propio cambio)
    DB::table('orders')->where('id', $bien->id)->update(['location_lat' => 10.1, 'location_lng' => -66.1, 'location_status' => 'ok']);
    rutPedido('Asignar a agencia', [], '2026-12-22 09:55:00');
    rutPedido('Asignar a agencia', [], '2026-12-07 09:00:00');
    rutPedido('Llamado 1');
    rutPedido('Asignar a agencia', ['agency_id' => null]);
    rutPedido('Cancelado');
    rutCarrera(rutPedido('Cancelado'), '2026-12-20', ['voided_at' => now()]);
    rutCarrera(rutPedido('Cancelado'), '2026-12-20', ['agency_id' => 6]);

    expect(app(MissingRoutes::class)->repair())->toBe(['routes' => 0, 'trips' => 0])
        ->and(OrderDeliveryRoute::pluck('id')->all())->toBe([$ruta->id])
        ->and($ruta->fresh()->destination_lat)->toBeNull();
});

it('si la ruta activa es de la agencia anterior, crea la de ahora; si solo falta el enlace, enlaza sin crear', function () {
    $cambio = rutPedido();
    $vieja = app(DeliveryRoutes::class)->refresh($cambio, 'asignacion');
    $vieja->update(['distance_meters' => 5000]);
    DB::table('orders')->where('id', $cambio->id)->update(['agency_id' => 6]);

    $suelta = rutPedido('Entregado');
    $ruta = app(DeliveryRoutes::class)->refresh($suelta, 'asignacion');
    $carrera = rutCarrera($suelta, '2026-12-21');

    expect(app(MissingRoutes::class)->repair())->toBe(['routes' => 1, 'trips' => 1])
        ->and(rutActivas($cambio)->pluck('agency_id')->all())->toBe([6])
        ->and($vieja->fresh()->is_active)->toBeFalse()
        ->and($carrera->fresh()->delivery_route_id)->toBe($ruta->id);
});

it('si también se perdió la lectura de su ubicación, la pide; y uno que falla no frena a los demás', function () {
    $sin = rutPedido('Asignar a agencia', ['location' => 'https://maps.app.goo.gl/abc']);
    $otro = rutPedido();
    $falla = true;
    OrderDeliveryRoute::creating(function ($r) use ($sin, &$falla) {
        if ($falla && (int) $r->order_id === $sin->id) {
            throw new RuntimeException('falla');
        }
    });
    expect(app(MissingRoutes::class)->repair()['routes'])->toBe(1)->and(rutActivas($otro))->toHaveCount(1);
    $falla = false;
    expect(app(MissingRoutes::class)->repair()['routes'])->toBe(1);
    Queue::assertPushed(ResolveOrderLocation::class, fn ($j) => $j->orderId === $sin->id);
    Queue::assertNotPushed(CalculateDeliveryRoute::class); // sin coordenadas no se consulta a Google
});

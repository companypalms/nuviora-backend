<?php

use App\Models\Order;
use App\Observers\OrderObserver;
use App\Services\Business\BusinessService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PedidosBase;

// .222 (pedidos-23): el cierre de la jornada (secciones/pedidos-y-reparto › regla 24, BusinessService::closeShop). Lo que no
// se resolvió vuelve a «Nuevo» sin vendedora; lo que ya había llegado así a otro cierre se cancela; lo programado para otro
// día suelta la vendedora. Todo en bloque, sin avisar a n8n. En una base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(true);
    Carbon::setTestNow('2026-12-14 20:00:00');
    PedidosBase::rol('Vendedor', 'Gigi', 7);
    foreach ([1, 2] as $shop) {
        DB::table('business_days')->insert(['shop_id' => $shop, 'date' => '2026-12-14', 'open_at' => '2026-12-14 08:00:00']);
        DB::table('daily_agent_rosters')->insert(['date' => '2026-12-14', 'agent_id' => 7, 'shop_id' => $shop, 'is_active' => true]);
    }
});

function cerrar222(int $shop = 1): array
{
    return app(BusinessService::class)->closeShop($shop, 1);
}

/** [código, mensaje] de la excepción que lanza $fn. */
function excepcion222(callable $fn): array
{
    try {
        $fn();
    } catch (\Exception $e) {
        return [$e->getCode(), $e->getMessage()];
    }

    return [null, null];
}

function marca222(Order $order): array
{
    $o = $order->fresh();

    return ['status' => PedidosBase::ESTADOS[$o->status_id], 'agent_id' => $o->agent_id, 'reset_count' => $o->reset_count];
}

function historial222(Order $order, string $action): ?string
{
    return DB::table('order_activity_logs')->where('order_id', $order->id)->where('action', $action)->value('description');
}

it('cierra la jornada: cada pedido de la tienda donde le toca, el roster se apaga y n8n no se entera', function () {
    $p = [
        1 => PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7]),
        2 => PedidosBase::pedidoEn('Esperando Ubicacion', ['agent_id' => 7, 'reset_count' => 1]),
        5 => PedidosBase::pedidoEn('Reprogramado para hoy', ['agent_id' => 7]),
        6 => PedidosBase::pedidoEn('Programado para otro dia', ['agent_id' => 7, 'scheduled_for' => '2026-12-17 10:00:00']),
        7 => PedidosBase::pedidoEn('Asignar a agencia', ['agent_id' => 7, 'received_at' => '2026-12-14 11:00:00']),
        8 => PedidosBase::pedidoEn('Novedades', ['agent_id' => 7, 'received_at' => '2026-12-14 11:00:00']),
        9 => PedidosBase::pedidoEn('Nuevo'),
        10 => PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'shop_id' => 2]),
    ];
    $antes = collect([7, 8, 9, 10])->mapWithKeys(fn ($n) => [$n => marca222($p[$n])]);

    cerrar222();

    // #1: no se resolvió hoy: a «Nuevo», sin vendedora y con la marca «Día anterior»
    expect(marca222($p[1]))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 1])
        ->and(historial222($p[1], 'closing_reset'))->toStartWith("Volvió a 'Nuevo' sin vendedora al cierre de la jornada");

    // #2: ya había llegado así a otro cierre: se cancela con su vendedora y el motivo del sistema
    $cancelacion = DB::table('order_cancellations')->where('order_id', $p[2]->id)->get();
    expect(marca222($p[2]))->toBe(['status' => 'Cancelado', 'agent_id' => 7, 'reset_count' => 0])
        ->and($p[2]->fresh()->cancelled_at)->not->toBeNull()
        ->and($cancelacion)->toHaveCount(1)
        ->and($cancelacion[0]->category)->toBe('sistema')
        ->and($cancelacion[0]->reason)->toStartWith('Sistema: Cancelada automáticamente al cierre de la jornada')
        ->and(historial222($p[2], 'closing_cancelled'))->not->toBeNull();

    // #5: «Reprogramado para hoy» pasa a mañana a las 9:00, sin vendedora
    expect(marca222($p[5]))->toMatchArray(['status' => 'Programado para otro dia', 'agent_id' => null])
        ->and($p[5]->fresh()->scheduled_for->toDateTimeString())->toBe('2026-12-15 09:00:00')
        ->and(historial222($p[5], 'closing_rescheduled'))->not->toBeNull();

    // #6: lo programado para otro día conserva su estado y su fecha, pero suelta la vendedora
    expect(marca222($p[6]))->toMatchArray(['status' => 'Programado para otro dia', 'agent_id' => null])
        ->and($p[6]->fresh()->scheduled_for->toDateTimeString())->toBe('2026-12-17 10:00:00')
        ->and(historial222($p[6], 'closing_released'))->not->toBeNull();

    // #7 a #10: lo que ya es de la agencia, «Nuevo» y lo de la otra tienda no cambian
    expect(collect([7, 8, 9, 10])->mapWithKeys(fn ($n) => [$n => marca222($p[$n])])->all())->toBe($antes->all());

    expect(DB::table('daily_agent_rosters')->orderBy('shop_id')->pluck('is_active', 'shop_id')->map(fn ($v) => (bool) $v)->all())
        ->toBe([1 => false, 2 => true]);
    Http::assertNothingSent();
    expect(OrderObserver::$muteWebhooks)->toBeFalse();
});

it('no se cierra dos veces ni sin haber abierto', function () {
    cerrar222();
    DB::table('shops')->insert(['id' => 3, 'name' => 'Tienda 3']);

    expect(excepcion222(fn () => cerrar222()))->toBe([409, 'La jornada ya fue cerrada.'])
        ->and(excepcion222(fn () => cerrar222(3)))->toBe([422, 'No puedes cerrar sin haber abierto la jornada.']);
});

it('un pedido que nunca se confirma: el primer cierre lo devuelve a «Nuevo» con la marca y el segundo lo cancela', function () {
    $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7]);

    cerrar222();
    expect(marca222($order))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 1]);

    // al día siguiente se reparte otra vez y vuelve a llegar al cierre sin resolverse
    Carbon::setTestNow('2026-12-15 20:00:00');
    DB::table('business_days')->insert(['shop_id' => 1, 'date' => '2026-12-15', 'open_at' => '2026-12-15 08:00:00']);
    DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado('Llamado 1'), 'agent_id' => 7]);

    cerrar222();
    expect(marca222($order))->toBe(['status' => 'Cancelado', 'agent_id' => 7, 'reset_count' => 0])
        ->and(DB::table('order_cancellations')->where('order_id', $order->id)->value('category'))->toBe('sistema');
});

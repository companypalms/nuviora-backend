<?php

use App\Models\BusinessDay;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Observers\OrderObserver;
use App\Services\Assignment\AssignOrderService;
use App\Services\Business\BusinessService;
use App\Services\InventoryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .222 (pedidos-23): el cierre de la jornada (secciones/pedidos-y-reparto › regla 24, BusinessService::closeShop). Lo que no
// se resolvió vuelve a «Nuevo» sin vendedora; lo que ya había llegado así a otro cierre y nunca se confirmó se cancela
// (pedidos-1: lo que ya se confirmó, nunca); lo programado para otro día suelta la vendedora. Todo en bloque, sin avisar a
// n8n. En una base en memoria.
// pedidos-8 (dueño, 14/12/2026: «aviso antes de cerrar con cuántos vuelven a «Nuevo» y cuántos se cancelan + botón «Reabrir
// jornada» solo Admin»; qué pasa con los pedidos al reabrir, con la recomendada (c) mientras el dueño contesta): al final, el
// aviso (close-preview), el mensaje del cierre, la foto del roster y «Reabrir jornada» (BusinessService::reopenShop).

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
        // pedidos-1: ya se confirmaron una vez (fueron a la agencia) y volvieron sin resolverse
        3 => PedidosBase::pedidoEn('Programado para mas tarde', ['agent_id' => 7, 'reset_count' => 1, 'received_at' => '2026-12-13 11:00:00']),
        4 => PedidosBase::pedidoEn('Asignado a vendedor', ['agent_id' => 7, 'received_at' => '2026-12-13 11:00:00']),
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

    // #3 y #4 (pedidos-1): ya se habían confirmado: el cierre nunca los cancela, vuelven a «Nuevo» sin la marca
    expect(marca222($p[3]))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 0])
        ->and(historial222($p[3], 'closing_reset'))->toContain('Ya se había confirmado una vez')
        ->and(DB::table('order_cancellations')->where('order_id', $p[3]->id)->exists())->toBeFalse()
        ->and(marca222($p[4]))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 0]);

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

    // Totales de la tienda 1: #1, #3, #4 y #9 en «Nuevo»; solo #2 cancelado; #5 y #6 para otro día
    $totales = DB::table('orders')->where('shop_id', 1)->selectRaw('status_id, count(*) as n')->groupBy('status_id')->pluck('n', 'status_id');
    expect([(int) ($totales[PedidosBase::estado('Nuevo')] ?? 0), (int) ($totales[PedidosBase::estado('Cancelado')] ?? 0),
        (int) ($totales[PedidosBase::estado('Programado para otro dia')] ?? 0)])->toBe([4, 1, 2]);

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

it('la marca «Día anterior» se borra cuando el pedido se confirma, y no antes (OrderStateObserver)', function () {
    $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7, 'reset_count' => 1]);

    $order->update(['status_id' => PedidosBase::estado('Llamado 3')]);
    expect($order->fresh()->reset_count)->toBe(1);

    $order->received_at = now();
    $order->save();
    expect($order->fresh()->reset_count)->toBe(0)
        ->and(DB::table('order_activity_logs')->where('order_id', $order->id)->where('action', 'updated')->pluck('description')->implode(' | '))
        ->toContain('Se borró la marca «Día anterior»: el pedido ya se confirmó y el cierre de la jornada no lo cancela.');
});

// .286 (dueño, 23/12/2026, «Sí, apruebo la ficha»): el cierre nunca cancela a quien ya pagó por adelantado
it('.286: un «Ya pagó» sin confirmar vuelve a «Nuevo» en cada cierre y nunca se cancela; uno sin pagar, sí', function () {
    $pago = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7, 'prepaid_at' => '2026-12-14 10:00:00']);
    $conMarca = PedidosBase::pedidoEn('Esperando Ubicacion', ['agent_id' => 7, 'reset_count' => 1, 'prepaid_at' => '2026-12-14 10:00:00']);
    $sinPagar = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7]);

    // el aviso de antes de cerrar cuenta lo mismo que hace el cierre
    expect(app(BusinessService::class)->closePreview(1))->toMatchArray(['to_new' => 3, 'to_cancel' => 0]);
    cerrar222();
    foreach ([$pago, $conMarca] as $o) {
        expect(marca222($o))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 0])
            ->and(historial222($o, 'closing_reset'))->toContain('El cliente ya pagó por adelantado: el cierre no lo cancela.')->not->toContain('se cancela.');
    }

    Carbon::setTestNow('2026-12-15 20:00:00');
    DB::table('business_days')->insert(['shop_id' => 1, 'date' => '2026-12-15', 'open_at' => '2026-12-15 08:00:00']);
    DB::table('orders')->update(['status_id' => PedidosBase::estado('Llamado 1'), 'agent_id' => 7]);
    expect(app(BusinessService::class)->closePreview(1))->toMatchArray(['to_new' => 2, 'to_cancel' => 1]);
    cerrar222();

    expect(marca222($pago))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 0])
        ->and(marca222($conMarca))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 0])
        ->and(marca222($sinPagar)['status'])->toBe('Cancelado')
        ->and(DB::table('order_cancellations')->pluck('order_id')->all())->toBe([$sinPagar->id]);
    Http::assertNothingSent();
});

it('28/12/2026: el cierre no cancela una encomienda con los pagos anotados completos aunque le falte el comprobante', function () {
    $orders = [];
    foreach (['completa' => 20, 'a medias' => 5] as $name => $paid) {
        $orders[$name] = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7, 'reset_count' => 1, 'courier_shipment' => true, 'current_total_price' => 20]);
        DB::table('order_payments')->insert(['order_id' => $orders[$name]->id, 'method' => 'PAGOMOVIL', 'amount' => $paid, 'created_at' => now(), 'updated_at' => now()]);
    }
    expect(app(BusinessService::class)->closePreview(1))->toMatchArray(['to_new' => 1, 'to_cancel' => 1]);
    cerrar222();
    expect(marca222($orders['completa']))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 0])
        ->and(historial222($orders['completa'], 'closing_reset'))->toContain('pagos anotados')->not->toContain('se cancela.')
        ->and(marca222($orders['a medias'])['status'])->toBe('Cancelado');
});

it('.286: al pagar por adelantado se borra la marca «Día anterior»; si deja de estar pagado, vuelve la regla normal', function () {
    $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7, 'reset_count' => 1]);
    $order->forceFill(['prepaid_at' => now()])->save();
    expect($order->fresh()->reset_count)->toBe(0)
        ->and(DB::table('order_activity_logs')->where('order_id', $order->id)->where('action', 'updated')->pluck('description')->implode(' | '))
        ->toContain('Se borró la marca «Día anterior»: el cliente ya pagó por adelantado y el cierre de la jornada no lo cancela.');

    $order->forceFill(['prepaid_at' => null])->save();
    cerrar222();
    expect(marca222($order))->toBe(['status' => 'Nuevo', 'agent_id' => null, 'reset_count' => 1]);
});

it('la ruta vieja assign-agency pone la fecha de confirmación solo al pasar a «Asignar a agencia»', function () {
    Sanctum::actingAs(PedidosBase::rol('Admin'));
    PedidosBase::rol('Agencia', 'Rapidito', 10);
    PedidosBase::stock(10, 50, 5);

    // sale de «Sin Stock» a su Llamado: no se confirmó
    $sinStock = PedidosBase::pedidoEn('Sin Stock', ['agent_id' => 7, 'previous_status_id' => PedidosBase::estado('Llamado 1')]);
    PedidosBase::linea($sinStock, 50);
    $this->putJson("/api/orders/{$sinStock->id}/assign-agency", ['agency_id' => 10])->assertOk();
    expect(PedidosBase::ESTADOS[$sinStock->fresh()->status_id])->toBe('Llamado 1')
        ->and($sinStock->fresh()->received_at)->toBeNull();

    // a «Asignar a agencia»: se confirmó, y la marca se borra
    $llamado = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7, 'reset_count' => 1]);
    PedidosBase::linea($llamado, 50);
    $this->putJson("/api/orders/{$llamado->id}/assign-agency", ['agency_id' => 10])->assertOk();
    expect(marca222($llamado))->toBe(['status' => 'Asignar a agencia', 'agent_id' => 7, 'reset_count' => 0])
        ->and($llamado->fresh()->received_at)->not->toBeNull();
});

// 23/12/2026: sus euros en efectivo se seguirían sin validar y se le cargarían a una agencia que nunca los cobró (dinero › 109)
it('al pedido que ya mueve el centro logístico no se le pone agencia: ni con la ruta vieja ni con «autoasignar logística»', function () {
    Sanctum::actingAs(PedidosBase::rol('Admin'));
    PedidosBase::rol('Agencia', 'Rapidito', 10);
    PedidosBase::stock(10, 50, 5);
    DB::table('cities')->insert(['id' => 77, 'name' => 'Ciudad 77', 'agency_id' => 10]);
    $delCentro = PedidosBase::pedidoEn('Asignar a agencia', ['agent_id' => 7, 'city_id' => 77, 'agency_id' => null]);
    PedidosBase::linea($delCentro, 50);
    DB::table('logistics_orders')->insert(['order_id' => $delCentro->id, 'center_id' => 1, 'status' => 'en_ruta']);
    $libre = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'city_id' => 77, 'agency_id' => null]);

    $this->putJson("/api/orders/{$delCentro->id}/assign-agency", ['agency_id' => 10])->assertStatus(403)
        ->assertJsonPath('message', 'Lo está manejando el centro logístico: cámbialo desde la Torre de control.');
    $this->postJson('/api/orders/auto-assign-logistics')->assertOk()->assertJsonPath('message', 'Se han auto-asignado 1 órdenes exitosamente.');
    expect($delCentro->fresh()->agency_id)->toBeNull()->and((int) $libre->fresh()->agency_id)->toBe(10);
});

// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
// pedidos-8: el aviso antes de cerrar y «Reabrir jornada» (plan-229.md, «pedidos-8»; secciones/pedidos-y-reparto › reglas
// 17, 24 y 70). La tienda 1 abre a las 08:00 con Gigi (7) y Lola (8) en el roster y Ana (9) sacada de él. Se cierra a las
// 14:00 por error y se reabre a las 15:00.
// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

/**
 * Los pedidos del plan: A «Llamado 2» de Gigi; B «Esperando Ubicacion» de Lola; C «Asignado a vendedor» de Gigi que ya
 * llegó así a otro cierre (se cancela); D «Reprogramado para hoy» de Lola para las 09:00; E «Programado para otro dia» de
 * Gigi para dentro de 3 días; F ya en «Asignar a agencia»; G de la tienda 2.
 */
function jornadaP8(): array
{
    Carbon::setTestNow('2026-12-14 14:00:00');
    PedidosBase::rol('Vendedor', 'Lola', 8);
    PedidosBase::rol('Vendedor', 'Ana', 9);
    DB::table('daily_agent_rosters')->insert([
        ['date' => '2026-12-14', 'agent_id' => 8, 'shop_id' => 1, 'is_active' => true],
        ['date' => '2026-12-14', 'agent_id' => 9, 'shop_id' => 1, 'is_active' => false],
    ]);

    return [
        'A' => PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7]),
        'B' => PedidosBase::pedidoEn('Esperando Ubicacion', ['agent_id' => 8]),
        'C' => PedidosBase::pedidoEn('Asignado a vendedor', ['agent_id' => 7, 'reset_count' => 1]),
        'D' => PedidosBase::pedidoEn('Reprogramado para hoy', ['agent_id' => 8, 'scheduled_for' => '2026-12-14 09:00:00']),
        'E' => PedidosBase::pedidoEn('Programado para otro dia', ['agent_id' => 7, 'scheduled_for' => '2026-12-17 10:00:00']),
        'F' => PedidosBase::pedidoEn('Asignar a agencia', ['agent_id' => 7, 'received_at' => '2026-12-14 11:00:00']),
        'G' => PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'shop_id' => 2]),
    ];
}

/** Cierra la tienda 1 a las 14:00 (como lo hace «Cerrar Jornada») y pasa el reloj a las 15:00. */
function cerrarPorErrorP8(): void
{
    app(BusinessService::class)->closeShop(1, 1);
    Carbon::setTestNow('2026-12-14 15:00:00');
}

function reabrirP8(\Tests\TestCase $test, ?User $admin = null)
{
    Sanctum::actingAs($admin ?? PedidosBase::rol('Admin', 'Dueño'));

    return $test->postJson('/api/business/reopen?shop_id=1');
}

function rosterP8(int $shop = 1): array
{
    return DB::table('daily_agent_rosters')->where('shop_id', $shop)->orderBy('agent_id')->pluck('is_active', 'agent_id')
        ->map(fn ($v) => (bool) $v)->all();
}

it('pedidos-8: antes de cerrar, el aviso cuenta cuántos vuelven a «Nuevo» y cuántos se cancelan, sin tocar nada', function () {
    jornadaP8();
    $antes = DB::table('orders')->orderBy('id')->get()->toJson();

    Sanctum::actingAs(PedidosBase::rol('Gerente'));
    $this->getJson('/api/business/close-preview?shop_id=1')->assertOk()
        ->assertJsonPath('data.to_new', 2)->assertJsonPath('data.to_cancel', 1)->assertJsonPath('data.to_tomorrow', 1)
        ->assertJsonPath('data.released', 1);

    expect(DB::table('orders')->orderBy('id')->get()->toJson())->toBe($antes)
        ->and(DB::table('business_days')->where('shop_id', 1)->value('close_at'))->toBeNull()
        ->and(DB::table('order_activity_logs')->count())->toBe(0);

    Sanctum::actingAs(User::find(7));
    $this->getJson('/api/business/close-preview?shop_id=1')->assertForbidden();
});

it('pedidos-8: al cerrar, el mensaje dice lo que pasó, queda la foto del roster y la hora de «Reprogramado para hoy»', function () {
    $p = jornadaP8();

    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $this->postJson('/api/business/close?shop_id=1')->assertOk()
        ->assertJsonPath('message', 'Jornada cerrada: 2 pedidos volvieron a «Nuevo», 1 se canceló, 1 «Reprogramado para hoy» pasó a mañana y 1 programado para otro día quedó sin vendedora hasta su día.')
        ->assertJsonPath('data.to_new', 2)->assertJsonPath('data.to_cancel', 1)->assertJsonPath('data.released', 1);

    $props = json_decode(DB::table('order_activity_logs')->where('order_id', $p['D']->id)->where('action', 'closing_rescheduled')->value('properties'), true);
    expect(BusinessDay::where('shop_id', 1)->first()->roster_at_close)->toBe([7, 8])
        ->and($props)->toMatchArray(['old_scheduled_for' => '2026-12-14 09:00:00', 'new_scheduled_for' => '2026-12-15 09:00:00', 'agent_id' => 8]);

    // una tienda sin pedidos: lo dice
    DB::table('shops')->insert(['id' => 3, 'name' => 'Tienda 3']);
    DB::table('business_days')->insert(['shop_id' => 3, 'date' => '2026-12-14', 'open_at' => '2026-12-14 08:00:00']);
    $this->postJson('/api/business/close?shop_id=3')->assertOk()->assertJsonPath('message', 'Jornada cerrada: ningún pedido cambió de estado.');
});

it('pedidos-8: si solo hay programados para otro día con vendedora, el aviso y el mensaje dicen que se quedan sin ella', function () {
    // La revisión del 15/12: el aviso decía «Ningún pedido cambia de estado al cerrar.» y después «Tiendas» decía «Ese cierre
    // movió 1 pedido.». El panel lo muestra con data.released (CloseDayDialog).
    $e = PedidosBase::pedidoEn('Programado para otro dia', ['agent_id' => 7, 'scheduled_for' => '2026-12-17 10:00:00']);

    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $this->getJson('/api/business/close-preview?shop_id=1')->assertOk()
        ->assertJsonPath('data', ['to_new' => 0, 'to_cancel' => 0, 'to_tomorrow' => 0, 'released' => 1]);
    $this->postJson('/api/business/close?shop_id=1')->assertOk()
        ->assertJsonPath('message', 'Jornada cerrada: 1 pedido programado para otro día quedó sin vendedora hasta su día.');
    $this->getJson('/api/business/today?shop_id=1')->assertOk()->assertJsonPath('data.closed_summary', ['moved' => 1, 'cancelled' => 0]);
    expect(marca222($e))->toMatchArray(['status' => 'Programado para otro dia', 'agent_id' => null]);

    // dos en la tienda 2, después de un «Nuevo»: en plural y sin repetir «pedidos»
    PedidosBase::pedidoEn('Programado para otro dia', ['agent_id' => 7, 'shop_id' => 2, 'scheduled_for' => '2026-12-17 10:00:00']);
    PedidosBase::pedidoEn('Reprogramado', ['agent_id' => 7, 'shop_id' => 2, 'scheduled_for' => '2026-12-18 10:00:00']);
    PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7, 'shop_id' => 2]);
    $this->postJson('/api/business/close?shop_id=2')->assertOk()
        ->assertJsonPath('message', 'Jornada cerrada: 1 pedido volvió a «Nuevo» y 2 programados para otro día quedaron sin vendedora hasta su día.');
});

it('pedidos-8: «Reabrir jornada» es solo del Admin y devuelve cada pedido a su estado y a su vendedora, sin avisar a n8n', function () {
    $p = jornadaP8();
    $sinCambio = collect(['F', 'G'])->mapWithKeys(fn ($k) => [$k => marca222($p[$k])])->all();
    cerrarPorErrorP8();

    Sanctum::actingAs(PedidosBase::rol('Gerente'));
    $this->postJson('/api/business/reopen?shop_id=1')->assertForbidden()->assertJsonPath('message', 'Solo el Admin puede reabrir la jornada.');
    expect(app(AssignOrderService::class)->isBusinessOpen(1))->toBeFalse();

    $seguimiento = DB::table('order_tracking_comprehensive_logs')->count();
    $admin = PedidosBase::rol('Admin', 'Dueño');
    reabrirP8($this, $admin)->assertOk()
        ->assertJsonPath('message', 'Jornada reabierta: 5 pedidos volvieron como estaban.')
        ->assertJsonPath('data.restored', 5)->assertJsonPath('data.cancelled_restored', 1)->assertJsonPath('data.skipped', 0)
        ->assertJsonPath('data.unassigned', 0)->assertJsonPath('data.roster', 'restored');

    // Cada uno como estaba antes del cierre, con su vendedora
    expect(marca222($p['A']))->toBe(['status' => 'Llamado 2', 'agent_id' => 7, 'reset_count' => 0])
        ->and(marca222($p['B']))->toBe(['status' => 'Esperando Ubicacion', 'agent_id' => 8, 'reset_count' => 0])
        ->and(marca222($p['D']))->toMatchArray(['status' => 'Reprogramado para hoy', 'agent_id' => 8])
        ->and($p['D']->fresh()->scheduled_for->toDateTimeString())->toBe('2026-12-14 09:00:00')
        ->and(marca222($p['E']))->toMatchArray(['status' => 'Programado para otro dia', 'agent_id' => 7])
        ->and($p['E']->fresh()->scheduled_for->toDateTimeString())->toBe('2026-12-17 10:00:00');

    // C (la recomendada): deja de estar cancelado, con su marca: si al cierre de verdad sigue sin resolverse, se cancela
    $cancelacion = DB::table('order_cancellations')->where('order_id', $p['C']->id)->get();
    expect(marca222($p['C']))->toBe(['status' => 'Asignado a vendedor', 'agent_id' => 7, 'reset_count' => 1])
        ->and($p['C']->fresh()->cancelled_at)->toBeNull()
        ->and($cancelacion)->toHaveCount(1)
        ->and($cancelacion[0]->status)->toBe('rejected')
        ->and($cancelacion[0]->response_note)->toBe('Anulada: se reabrió la jornada.')
        ->and((int) $cancelacion[0]->reviewed_by)->toBe($admin->id);

    // Lo que el cierre no tocó, igual
    expect(collect(['F', 'G'])->mapWithKeys(fn ($k) => [$k => marca222($p[$k])])->all())->toBe($sinCambio);

    // El historial lo dice, con quién lo hizo
    $linea = DB::table('order_activity_logs')->where('order_id', $p['A']->id)->where('action', 'reopen_restored')->first();
    expect($linea->description)->toBe('Volvió a «Llamado 2» con Gigi al reabrir la jornada.')
        ->and((int) $linea->user_id)->toBe($admin->id)
        ->and(historial222($p['C'], 'reopen_restored'))->toBe('Volvió a «Asignado a vendedor» con Gigi al reabrir la jornada: ya no está cancelado.')
        ->and(historial222($p['E'], 'reopen_restored'))->toBe('Volvió a tener a Gigi al reabrir la jornada (sigue en «Programado para otro dia»).');

    // «Equipo» y las alarmas leen la lista de cambios de estado: el cierre no deja fila, así que la reapertura tampoco
    // (si no, a Gigi le entraría otra vez el pedido A y los relojes de las piezas empezarían de nuevo)
    expect(DB::table('order_tracking_comprehensive_logs')->count())->toBe($seguimiento);

    // La tienda abierta otra vez, con su roster de antes (Ana sigue fuera)
    $day = BusinessDay::where('shop_id', 1)->first();
    expect($day->close_at)->toBeNull()
        ->and((int) $day->reopened_by)->toBe($admin->id)
        ->and($day->reopened_at->toDateTimeString())->toBe('2026-12-14 15:00:00')
        ->and(app(AssignOrderService::class)->isBusinessOpen(1))->toBeTrue()
        ->and((bool) Setting::get('business_is_open'))->toBeTrue()
        ->and(rosterP8())->toBe([7 => true, 8 => true, 9 => false])
        ->and(rosterP8(2))->toBe([7 => true]);

    Http::assertNothingSent();
    expect(OrderObserver::$muteWebhooks)->toBeFalse();
});

it('.286: «Reabrir jornada» le devuelve a un «Ya pagó» su estado y su vendedora', function () {
    $pago = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7, 'prepaid_at' => '2026-12-14 10:00:00']);
    cerrarPorErrorP8();
    expect(marca222($pago)['status'])->toBe('Nuevo');
    reabrirP8($this)->assertOk();
    expect(marca222($pago))->toBe(['status' => 'Llamado 2', 'agent_id' => 7, 'reset_count' => 0]);
});

it('.286: si la versión de antes canceló a uno que ya pagó, al reabrir vuelve sin la marca', function () {
    $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7, 'reset_count' => 1]);
    cerrarPorErrorP8();
    expect(marca222($order)['status'])->toBe('Cancelado');
    DB::table('orders')->where('id', $order->id)->update(['prepaid_at' => '2026-12-14 10:00:00']);
    reabrirP8($this)->assertOk();
    expect(marca222($order))->toBe(['status' => 'Llamado 2', 'agent_id' => 7, 'reset_count' => 0]);
});

it('pedidos-8: un pedido que alguien movió después del cierre no se toca al reabrir', function () {
    $p = jornadaP8();
    cerrarPorErrorP8();
    // B lo tomó Gigi a mano con la tienda cerrada; C lo volvieron a cancelar a mano
    DB::table('orders')->where('id', $p['B']->id)->update(['status_id' => PedidosBase::estado('Llamado 1'), 'agent_id' => 7]);
    DB::table('order_cancellations')->insert(['order_id' => $p['C']->id, 'user_id' => 7, 'reason' => 'Ya no lo quiere', 'category' => 'no_lo_quiere',
        'source' => 'user', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

    reabrirP8($this)->assertOk()
        ->assertJsonPath('data.restored', 3)->assertJsonPath('data.skipped', 2)
        ->assertJsonPath('message', 'Jornada reabierta: 3 pedidos volvieron como estaban. 2 no se tocaron porque alguien los movió después del cierre.');

    expect(marca222($p['B']))->toBe(['status' => 'Llamado 1', 'agent_id' => 7, 'reset_count' => 1])
        ->and(marca222($p['C']))->toMatchArray(['status' => 'Cancelado'])
        ->and(DB::table('order_cancellations')->where('order_id', $p['C']->id)->pluck('status')->all())->toBe(['approved', 'approved'])
        ->and(marca222($p['A']))->toMatchArray(['status' => 'Llamado 2', 'agent_id' => 7]);
});

it('pedidos-8: no se reabre una jornada que no está cerrada, ni una tienda automática que ya pasó su hora de cierre', function () {
    jornadaP8();
    DB::table('shops')->insert(['id' => 3, 'name' => 'Tienda 3']);

    // abierta y sin cerrar, o nunca abierta
    expect(excepcion222(fn () => app(BusinessService::class)->reopenShop(1, 1)))->toBe([409, 'La jornada de hoy de esta tienda no está cerrada.'])
        ->and(excepcion222(fn () => app(BusinessService::class)->reopenShop(3, 1)))->toBe([409, 'La jornada de hoy de esta tienda no está cerrada.']);

    // se cierra sola a la 1:00 p. m.: a las 3:00 p. m. se volvería a cerrar en un minuto (shops:check-schedule)
    cerrarPorErrorP8();
    DB::table('shops')->where('id', 1)->update(['auto_schedule_enabled' => true, 'auto_open_at' => '08:00:00', 'auto_close_at' => '13:00:00']);
    $texto = 'Esta tienda se cierra sola a la 1:00 p. m. y esa hora ya pasó: si la reabres, se vuelve a cerrar en un minuto.';
    reabrirP8($this)->assertStatus(409)->assertJsonPath('message', $texto);
    $this->getJson('/api/business/today?shop_id=1')->assertOk()
        ->assertJsonPath('data.can_reopen', false)->assertJsonPath('data.reopen_blocked', $texto);
    expect(app(AssignOrderService::class)->isBusinessOpen(1))->toBeFalse();

    // antes de su hora, sí
    DB::table('shops')->where('id', 1)->update(['auto_close_at' => '19:00:00']);
    reabrirP8($this)->assertOk();
});

it('pedidos-8: cerrar, reabrir y cerrar otra vez cuenta lo mismo, y la segunda reapertura solo mira el último cierre', function () {
    $p = jornadaP8();
    cerrarPorErrorP8();
    reabrirP8($this)->assertOk();

    Carbon::setTestNow('2026-12-14 16:00:00');
    expect(app(BusinessService::class)->closePreview(1))->toMatchArray(['to_new' => 2, 'to_cancel' => 1, 'to_tomorrow' => 1]);
    app(BusinessService::class)->closeShop(1, 1);
    expect(marca222($p['C']))->toMatchArray(['status' => 'Cancelado', 'agent_id' => 7]);

    Carbon::setTestNow('2026-12-14 16:30:00');
    reabrirP8($this)->assertOk()->assertJsonPath('data.restored', 5)->assertJsonPath('data.skipped', 0);
    expect(marca222($p['C']))->toBe(['status' => 'Asignado a vendedor', 'agent_id' => 7, 'reset_count' => 1])
        ->and(DB::table('order_cancellations')->where('order_id', $p['C']->id)->pluck('status')->all())->toBe(['rejected', 'rejected'])
        ->and(DB::table('order_activity_logs')->where('order_id', $p['A']->id)->where('action', 'reopen_restored')->count())->toBe(2);
});

it('pedidos-8: «Tiendas» le ofrece «Reabrir jornada» solo al Admin, con lo que hizo el cierre', function () {
    jornadaP8();

    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $this->getJson('/api/business/today?shop_id=1')->assertOk()
        ->assertJsonPath('data.can_reopen', false)->assertJsonPath('data.closed_summary', null)->assertJsonPath('data.is_open', true);

    cerrarPorErrorP8();
    $this->getJson('/api/business/today?shop_id=1')->assertOk()
        ->assertJsonPath('data.can_reopen', true)->assertJsonPath('data.reopen_blocked', null)
        ->assertJsonPath('data.closed_summary', ['moved' => 4, 'cancelled' => 1]);

    Sanctum::actingAs(PedidosBase::rol('Gerente'));
    $this->getJson('/api/business/today?shop_id=1')->assertOk()
        ->assertJsonPath('data.can_reopen', false)->assertJsonPath('data.closed_summary', ['moved' => 4, 'cancelled' => 1]);
});

it('pedidos-8: al reabrir, sale de «Sin Stock» lo que recuperó stock con la tienda cerrada, como al abrir', function () {
    jornadaP8();
    $h = PedidosBase::pedidoEn('Sin Stock', ['agent_id' => 7, 'previous_status_id' => PedidosBase::estado('Llamado 1')]);
    cerrarPorErrorP8();
    // llegó stock con la tienda cerrada: queda anotado para salir al abrir (InventoryService::waitForOpening)
    Setting::set(InventoryService::SETTING_WAITING_OPEN, [$h->id]);

    // La revisión del 15/12: «Tiendas» decía «Al cliente no le llega ningún mensaje.», pero el que sale de «Sin Stock» sí
    // avisa a n8n, como cada mañana. Ahora lo cuenta antes (waiting_open) y ReopenDayBox lo dice.
    Sanctum::actingAs(PedidosBase::rol('Admin', 'Dueño'));
    $this->getJson('/api/business/today?shop_id=1')->assertOk()->assertJsonPath('data.waiting_open', 1);
    $this->getJson('/api/business/today?shop_id=2')->assertOk()->assertJsonPath('data.waiting_open', 0);

    reabrirP8($this)->assertOk()->assertJsonPath('data.released_sin_stock', 1)
        ->assertJsonPath('message', 'Jornada reabierta: 5 pedidos volvieron como estaban. 1 salió de «Sin Stock».');

    expect(marca222($h))->toMatchArray(['status' => 'Llamado 1', 'agent_id' => 7])
        ->and(Setting::get(InventoryService::SETTING_WAITING_OPEN))->toBe([]);
    $this->getJson('/api/business/today?shop_id=1')->assertOk()->assertJsonPath('data.waiting_open', 0);

    // n8n: el que salió de «Sin Stock», sí; los que deshizo la reapertura, no
    Http::assertSent(fn ($req) => $req->url() === PedidosBase::N8N && $req['data']['id'] === $h->id);
    Http::assertNotSent(fn ($req) => $req->url() === PedidosBase::N8N && $req['data']['id'] !== $h->id);
});

it('pedidos-8: si la vendedora se desactivó después del cierre, su pedido vuelve sin ella y se reparte en la misma reapertura', function () {
    $p = jornadaP8();
    // el reparto de verdad (AssignOrderService::assignBacklog), con su saldo por tienda
    (require database_path('migrations/2026_09_24_120002_create_assignment_pools_table.php'))->up();
    cerrarPorErrorP8();
    DB::table('users')->where('id', 8)->update(['deactivated_at' => now()]);

    reabrirP8($this)->assertOk()
        ->assertJsonPath('data.restored', 3)->assertJsonPath('data.unassigned', 2)->assertJsonPath('data.assigned', 2)
        ->assertJsonPath('message', 'Jornada reabierta: 3 pedidos volvieron como estaban. 2 volvieron sin vendedora porque su cuenta está desactivada. 2 se repartieron.');

    // B: «Nuevo» sin la marca, y el reparto se lo da a Gigi; D sigue «Reprogramado para hoy» y también le toca a Gigi
    expect(marca222($p['B']))->toBe(['status' => 'Asignado a vendedor', 'agent_id' => 7, 'reset_count' => 0])
        ->and(marca222($p['D']))->toMatchArray(['status' => 'Reprogramado para hoy', 'agent_id' => 7])
        ->and($p['D']->fresh()->scheduled_for->toDateTimeString())->toBe('2026-12-14 09:00:00')
        ->and(rosterP8())->toBe([7 => true, 8 => false, 9 => false]);
});

it('pedidos-8: el roster que se guardó después del cierre se respeta, y un cierre de antes de esta versión pide armarlo', function () {
    $p = jornadaP8();
    cerrarPorErrorP8();
    // «Guardar Roster» con la tienda cerrada: solo Gigi
    DB::table('daily_agent_rosters')->where('shop_id', 1)->delete();
    DB::table('daily_agent_rosters')->insert(['date' => '2026-12-14', 'agent_id' => 7, 'shop_id' => 1, 'is_active' => true]);

    reabrirP8($this)->assertOk()->assertJsonPath('data.roster', 'kept');
    expect(rosterP8())->toBe([7 => true]);

    // Un cierre de antes de esta versión: sin foto del roster ni la hora de antes de «Reprogramado para hoy»
    Carbon::setTestNow('2026-12-14 17:00:00');
    app(BusinessService::class)->closeShop(1, 1);
    DB::table('business_days')->where('shop_id', 1)->update(['roster_at_close' => null]);
    DB::table('order_activity_logs')->where('action', 'closing_rescheduled')->update(['properties' => json_encode([
        'old_status' => PedidosBase::estado('Reprogramado para hoy'), 'new_status' => PedidosBase::estado('Programado para otro dia'), 'agent_id' => 8])]);

    Carbon::setTestNow('2026-12-14 17:10:00');
    reabrirP8($this)->assertOk()->assertJsonPath('data.roster', 'missing')
        ->assertJsonPath('message', 'Jornada reabierta: 5 pedidos volvieron como estaban. Arma el roster de hoy con «Guardar Roster»: nadie recibe pedidos hasta que lo guardes.');
    expect(rosterP8())->toBe([7 => false])
        ->and(marca222($p['D']))->toMatchArray(['status' => 'Reprogramado para hoy', 'agent_id' => 8])
        ->and($p['D']->fresh()->scheduled_for->toDateTimeString())->toBe('2026-12-14 09:00:00');
});

it('pregunta 124: si un choque deshace la reapertura entera, se ve el error y no «N pedidos volvieron»', function () {
    $p = jornadaP8();
    cerrarPorErrorP8();
    $pdo = new PDOException('SQLSTATE[40001]: 1213 Deadlock found when trying to get lock');
    $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
    Order::updating(fn () => throw new Illuminate\Database\QueryException('mysql', 'update', [], $pdo));

    reabrirP8($this)->assertStatus(500);
    expect(BusinessDay::where('shop_id', 1)->first()->close_at)->not->toBeNull()
        ->and(marca222($p['A'])['status'])->toBe('Nuevo');
});

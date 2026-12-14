<?php

use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .222 (pedidos-23): «Postponer Orden» (secciones/pedidos-y-reparto › regla 75), por POST /api/orders/{id}/postpone. La
// fecha la decide el servidor con la hora de Venezuela (la del sistema). Desde qué estados se puede postponer no se prueba
// aquí: lo cambia la versión de pedidos-4. En una base en memoria; n8n es de mentira.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(true);
    Carbon::setTestNow('2026-12-14 15:00:00'); // hora de Venezuela
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
});

function postponer222($test, Order $order, array $data)
{
    return $test->postJson("/api/orders/{$order->id}/postpone", $data);
}

it('con una hora de hoy queda «Programado para mas tarde», con su motivo, y n8n se entera', function () {
    Sanctum::actingAs($this->gigi);
    $order = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7]);

    postponer222($this, $order, ['scheduled_for' => '2026-12-14T21:00', 'reason' => 'Pidió que la llamaran en la noche'])->assertOk();

    $o = $order->fresh();
    expect($o->status_id)->toBe(PedidosBase::estado('Programado para mas tarde'))
        ->and($o->scheduled_for->toDateTimeString())->toBe('2026-12-14 21:00:00')
        ->and(DB::table('order_postponements')->where('order_id', $o->id)->pluck('reason')->all())->toBe(['Pidió que la llamaran en la noche']);
    Http::assertSent(fn ($req) => $req->url() === PedidosBase::N8N && $req['data']['id'] === $o->id
        && $req['data']['status']['description'] === 'Programado para mas tarde');
});

it('con otro día queda «Programado para otro dia»; sin la fecha no se pospone', function () {
    Sanctum::actingAs($this->gigi);
    $order = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7]);

    postponer222($this, $order, ['reason' => 'Sin fecha'])->assertStatus(422)->assertJsonValidationErrors('scheduled_for');
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 1'))
        ->and(DB::table('order_postponements')->count())->toBe(0);

    postponer222($this, $order, ['scheduled_for' => '2026-12-16T10:00'])->assertOk();
    $o = $order->fresh();
    expect($o->status_id)->toBe(PedidosBase::estado('Programado para otro dia'))
        ->and($o->scheduled_for->toDateTimeString())->toBe('2026-12-16 10:00:00');
});

it('una entregada: el Gerente no la pospone, el Admin sí', function () {
    $order = PedidosBase::pedidoEn('Entregado', ['agent_id' => 7]);

    Sanctum::actingAs(PedidosBase::rol('Gerente'));
    postponer222($this, $order, ['scheduled_for' => '2026-12-14T21:00'])->assertForbidden()
        ->assertJson(['message' => 'No se puede modificar una orden entregada.']);
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Entregado'));

    Sanctum::actingAs(PedidosBase::rol('Admin'));
    postponer222($this, $order, ['scheduled_for' => '2026-12-14T21:00'])->assertOk();
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Programado para mas tarde'));
});

it('a las 20:30 de Venezuela, la fecha de Venezuela sigue siendo de hoy y la del día siguiente es otro día', function () {
    Carbon::setTestNow('2026-12-14 20:30:00');
    Sanctum::actingAs($this->gigi);
    $hoy = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7]);
    $manana = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 7]);

    postponer222($this, $hoy, ['scheduled_for' => '2026-12-14T21:00'])->assertOk(); // lo que manda la ventana desde diseno-7 (día de Venezuela)
    postponer222($this, $manana, ['scheduled_for' => '2026-12-15T21:00'])->assertOk(); // lo que mandaba antes, con la fecha UTC

    expect($hoy->fresh()->status_id)->toBe(PedidosBase::estado('Programado para mas tarde'))
        ->and($manana->fresh()->status_id)->toBe(PedidosBase::estado('Programado para otro dia'));
});

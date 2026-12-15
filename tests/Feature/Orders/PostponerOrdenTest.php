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

// .241 (pedidos-4, «Postponer Orden» respeta quién mueve qué; dueño, 14/12/2026: «"Postponer Orden" solo desde los estados en que
// cada rol ya reprograma; a la agencia no le sale; revivir un cancelado solo el Admin»). Primero, lo que NO cambia (pedidos-23):
// estas pasan con el código de la .232 y tienen que seguir pasando después del arreglo.
describe('lo que no cambia con la .241', function () {
    it('la vendedora, en un «Programado para mas tarde», le cambia solo la hora (mismo estado)', function () {
        Sanctum::actingAs($this->gigi);
        $order = PedidosBase::pedidoEn('Programado para mas tarde', ['agent_id' => 7, 'scheduled_for' => '2026-12-14 15:00:00']);

        postponer222($this, $order, ['scheduled_for' => '2026-12-14T17:00'])->assertOk();

        $o = $order->fresh();
        expect($o->status_id)->toBe(PedidosBase::estado('Programado para mas tarde'))
            ->and($o->scheduled_for->toDateTimeString())->toBe('2026-12-14 17:00:00')
            ->and(DB::table('order_postponements')->where('order_id', $o->id)->count())->toBe(1);
    });

    it('el Gerente reprograma desde «Asignar a agencia» (Admin, Gerente y Master, desde cualquier estado)', function () {
        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $order = PedidosBase::pedidoEn('Asignar a agencia', ['agent_id' => 7]);

        postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Programado para otro dia'));
    });

    it('una entregada: la vendedora tampoco la pospone', function () {
        Sanctum::actingAs($this->gigi);
        $order = PedidosBase::pedidoEn('Entregado', ['agent_id' => 7]);

        postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertForbidden()
            ->assertJson(['message' => 'No se puede modificar una orden entregada.']);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Entregado'))
            ->and(DB::table('order_postponements')->count())->toBe(0);
    });

    it('la agencia no pospone (la .226), tampoco desde «En ruta»: el pedido sigue igual y n8n no se entera', function () {
        Sanctum::actingAs(PedidosBase::rol('Agencia', 'Rapidito', 10));
        $order = PedidosBase::pedidoEn('En ruta', ['agency_id' => 10, 'agent_id' => 7]);

        postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertForbidden()
            ->assertJson(['message' => 'La agencia no pospone pedidos: si no se pudo entregar, márcalo en «Novedades».']);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('En ruta'))
            ->and(DB::table('order_postponements')->count())->toBe(0);
        Http::assertNothingSent();
    });
});

// .241 (pedidos-4): lo que cambia. Cada rol reprograma solo desde los estados en que la regla 7 lo deja pasar a ese Programado;
// cambiar solo la hora o el día del mismo Programado siempre se puede; la agencia nunca; un cancelado, solo el Admin; una
// entregada, también solo el Admin. Un intento negado no deja fila en el historial ni le avisa a n8n.
describe('quién reprograma desde dónde (.241)', function () {
    it('la vendedora, en «Asignar a agencia», no lo reprograma: no queda en el historial y n8n no se entera', function () {
        Sanctum::actingAs($this->gigi);
        $order = PedidosBase::pedidoEn('Asignar a agencia', ['agent_id' => 7]);

        postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertStatus(422)
            ->assertJson(['status' => false, 'message' => 'Desde «Asignar a agencia» no puedes reprogramar este pedido.']);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))
            ->and(DB::table('order_postponements')->count())->toBe(0)
            ->and(DB::table('order_activity_logs')->where('action', 'postponed')->count())->toBe(0);
        Http::assertNothingSent();
    });

    it('la vendedora no revive un cancelado suyo', function () {
        Sanctum::actingAs($this->gigi);
        $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);

        postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertForbidden()
            ->assertJson(['message' => 'Solo el dueño puede sacar un pedido de «Cancelado».']);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'))
            ->and(DB::table('order_postponements')->count())->toBe(0);
        Http::assertNothingSent();
    });

    it('la vendedora no lo reprograma desde «Sin Stock» ni desde «Nuevo»', function () {
        Sanctum::actingAs($this->gigi);
        foreach (['Sin Stock', 'Nuevo'] as $estado) {
            $order = PedidosBase::pedidoEn($estado, ['agent_id' => 7]);
            postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertStatus(422)
                ->assertJson(['message' => "Desde «{$estado}» no puedes reprogramar este pedido."]);
            expect($order->fresh()->status_id)->toBe(PedidosBase::estado($estado));
        }
        expect(DB::table('order_postponements')->count())->toBe(0);
    });

    it('desde «Pendiente de asignación a agencia», la vendedora solo lo programa para otro día', function () {
        Sanctum::actingAs($this->gigi);
        $order = PedidosBase::pedidoEn('Pendiente de asignación a agencia', ['agent_id' => 7]);

        postponer222($this, $order, ['scheduled_for' => '2026-12-14T18:00'])->assertStatus(422)
            ->assertJson(['message' => 'Desde «Pendiente de asignación a agencia» solo puedes programarlo para otro día.']);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Pendiente de asignación a agencia'));

        postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Programado para otro dia'))
            ->and(DB::table('order_postponements')->count())->toBe(1);
    });

    it('un cancelado: el Gerente y el Master no lo reprograman; el Admin sí', function () {
        $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);

        foreach (['Gerente', 'Master'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertForbidden()
                ->assertJson(['message' => 'Solo el dueño puede sacar un pedido de «Cancelado».']);
            expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));
        }

        Sanctum::actingAs(PedidosBase::rol('Admin'));
        postponer222($this, $order, ['scheduled_for' => '2026-12-15T10:00'])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Programado para otro dia'))
            ->and(DB::table('order_postponements')->count())->toBe(1);
    });

    it('PostponeRules::allowedTargets: a qué Programado puede llevarlo cada uno', function () {
        $mas = 'Programado para mas tarde';
        $otro = 'Programado para otro dia';
        $gigi = $this->gigi;
        $targets = fn ($user, string $estado, array $extra = []) => \App\Services\Orders\PostponeRules::allowedTargets($user,
            PedidosBase::pedidoEn($estado, $extra + ['agent_id' => 7]));

        expect($targets($gigi, 'Llamado 1'))->toEqualCanonicalizing([$mas, $otro])
            ->and($targets($gigi, 'Programado para mas tarde'))->toEqualCanonicalizing([$mas, $otro])
            ->and($targets($gigi, 'Novedades'))->toEqualCanonicalizing([$mas, $otro])
            ->and($targets($gigi, 'Asignar a agencia'))->toBe([])
            ->and($targets($gigi, 'Sin Stock'))->toBe([])
            ->and($targets($gigi, 'Cancelado'))->toBe([])
            ->and($targets($gigi, 'Entregado'))->toBe([])
            ->and($targets($gigi, 'Pendiente de asignación a agencia'))->toBe([$otro])
            ->and($targets(PedidosBase::rol('Agencia', 'Rapidito', 10), 'En ruta', ['agency_id' => 10]))->toBe([]);

        $gerente = PedidosBase::rol('Gerente');
        $admin = PedidosBase::rol('Admin');
        $sinLista = PedidosBase::rol('Shopify');
        expect($targets($gerente, 'Asignar a agencia'))->toEqualCanonicalizing([$mas, $otro])
            ->and($targets($gerente, 'Cancelado'))->toBe([])
            ->and($targets($gerente, 'Entregado'))->toBe([])
            ->and($targets(PedidosBase::rol('Master'), 'Cancelado'))->toBe([])
            ->and($targets($admin, 'Cancelado'))->toEqualCanonicalizing([$mas, $otro])
            ->and($targets($admin, 'Entregado'))->toEqualCanonicalizing([$mas, $otro])
            ->and($targets($sinLista, 'Llamado 1'))->toEqualCanonicalizing([$mas, $otro])
            ->and($targets($sinLista, 'Cancelado'))->toBe([]);
    });
});

// Revisión de la .241 (15/12/2026): «un cancelado, solo el Admin lo reprograma» vale también por el PUT /status directo con un
// «Programado…» (el panel nunca lo hace: los dos abren «Postponer Orden»). Antes el Gerente y el Master lo revivían así, sin
// fecha y sin fila en el historial. Desde la (b) del dueño (15/12/2026), sacarlo de «Cancelado» a cualquier estado también es
// solo del Admin (SoloElDuenoSacaDeCanceladoTest).
describe('el PUT directo a un «Programado…» (revisión de la .241)', function () {
    it('un cancelado: el Gerente y el Master no lo pasan a un Programado; el pedido sigue igual y n8n no se entera', function () {
        $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);

        foreach (['Gerente', 'Master'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            foreach (['Programado para otro dia', 'Programado para mas tarde'] as $estado) {
                $this->putJson("/api/orders/{$order->id}/status", ['status' => $estado])->assertForbidden()
                    ->assertJson(['status' => false, 'message' => 'Solo el dueño puede sacar un pedido de «Cancelado».']);
            }
        }
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));
        Http::assertNothingSent();
    });

    it('la (b) del dueño: el Gerente tampoco lo saca a «Llamado 1»; el Admin sí, también a un Programado', function () {
        $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertForbidden()
            ->assertJson(['message' => 'Solo el dueño puede sacar un pedido de «Cancelado».']);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));

        $otro = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $this->putJson("/api/orders/{$otro->id}/status", ['status' => 'Programado para otro dia'])->assertOk();
        expect($otro->fresh()->status_id)->toBe(PedidosBase::estado('Programado para otro dia'));
    });

    it('el Gerente, en un pedido que no está cancelado, sí lo pasa a un Programado por el PUT', function () {
        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7]);

        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Programado para mas tarde'])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Programado para mas tarde'));
    });
});

<?php

use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .241 (pedidos-4; el dueño, 15/12/2026, por el chat: «De la 4 estoy de acuerdo con la A», la opción (b) del documento del
// cruce): un pedido «Cancelado» lo saca SOLO el dueño (rol Admin), a cualquier estado. La única excepción: la vendedora del
// pedido, una vez, a «Llamado 1», si el cliente tocó «Todavía lo quiero» en las 72 horas (StillWantsReopen; su detalle está en
// ReabrirConTodaviaLoQuieroTest). Se prueba cada camino por el que una persona cambia el estado de un pedido. Un intento negado
// no guarda nada, no deja historial y n8n no se entera. En una base en memoria (no toca la base local); n8n es de mentira.

const SOLO_DUENO_241 = 'Solo el dueño puede sacar un pedido de «Cancelado».';
const MAPS_241 = 'https://maps.app.goo.gl/prueba241b';

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    (require database_path('migrations/2026_12_15_070853_create_delivery_checks_and_pay_notices.php'))->up();
    Carbon::setTestNow('2026-12-15 15:00:00'); // hora de Venezuela
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
});

/** Un pedido «Cancelado» de Gigi, con el pago completo y el link de Maps (para que nada más que la regla lo frene). */
function cancelado241b(array $extra = []): Order
{
    $order = PedidosBase::pedidoEn('Cancelado', $extra + ['agent_id' => 7, 'location' => MAPS_241]);
    DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => 'PAGOMOVIL', 'amount' => 50]);

    return $order;
}

/** El cliente tocó «Todavía lo quiero» hace 10 horas (dentro de las 72). */
function quiere241b(Order $order): void
{
    DB::table('delivery_checks')->insert(['order_id' => $order->id, 'agent_id' => $order->agent_id, 'agency_id' => 10, 'trigger' => 'Cancelado',
        'left_at' => now()->subHours(15), 'triggered_at' => now()->subHours(12), 'due_at' => now()->subHours(10), 'phone' => '+584121234567',
        'status' => 'sent', 'sent_at' => now()->subHours(10), 'answer' => 'wants', 'answered_at' => now()->subHours(9),
        'created_at' => now(), 'updated_at' => now()]);
}

/** Nada cambió: sigue «Cancelado», sin fila de historial de estados ni de actividad. */
function sigueCancelado241b(Order $order): void
{
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'))
        ->and(DB::table('order_tracking_comprehensive_logs')->where('order_id', $order->id)->count())->toBe(0)
        ->and(DB::table('order_activity_logs')->where('order_id', $order->id)->count())->toBe(0);
}

/** Una solicitud pendiente de ese tipo para el pedido; devuelve su id. */
function solicitud241b(string $table, Order $order): int
{
    // la solicitud de rechazo no lleva ubicación (su tabla la arma PedidosBase)
    return DB::table($table)->insertGetId(['order_id' => $order->id, 'user_id' => 7, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]
        + ($table === 'order_rejection_reviews' ? [] : ['new_location' => MAPS_241]));
}

/** Un pedido cancelado que tenía una novedad abierta del rider en la torre; devuelve el id de la novedad. */
function novedad241b(Order $order, int $centro): int
{
    $row = DB::table('logistics_orders')->insertGetId(['order_id' => $order->id, 'center_id' => $centro, 'status' => 'retorno_pendiente']);

    return DB::table('logistics_novelties')->insertGetId(['logistics_order_id' => $row, 'order_id' => $order->id, 'type' => 'otro',
        'opened_at' => now()->subHour(), 'owner' => 'operador', 'created_at' => now(), 'updated_at' => now()]);
}

function menu241b($test, Order $order): array
{
    return array_column($test->getJson("/api/orders/{$order->id}/available-statuses")->assertOk()->json('statuses'), 'description');
}

describe('el menú de estados: PUT /orders/{id}/status', function () {
    beforeEach(fn () => PedidosBase::fingir(true)); // con los observers: n8n (de mentira) se enteraría de cualquier cambio

    it('el Gerente y el Master no lo sacan a ningún estado: 403, nada se guarda y n8n no se entera', function () {
        $order = cancelado241b();

        foreach (['Gerente', 'Master'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            foreach (['Llamado 1', 'Asignado a vendedor', 'Nuevo', 'Confirmado', 'Asignar a agencia', 'Novedades', 'Rechazado',
                'Entregado', 'Programado para otro dia', 'Programado para mas tarde'] as $estado) {
                $this->putJson("/api/orders/{$order->id}/status", ['status' => $estado])->assertForbidden()
                    ->assertJson(['status' => false, 'message' => SOLO_DUENO_241]);
            }
            // también por el id del estado
            $this->putJson("/api/orders/{$order->id}/status", ['status_id' => PedidosBase::estado('Llamado 1')])->assertForbidden();
        }

        sigueCancelado241b($order);
        Http::assertNothingSent();
    });

    it('la vendedora del pedido, sin «Todavía lo quiero», tampoco: 403 a cualquier estado', function () {
        Sanctum::actingAs($this->gigi);
        $order = cancelado241b();

        foreach (['Llamado 1', 'Asignar a agencia', 'Programado para otro dia'] as $estado) {
            $this->putJson("/api/orders/{$order->id}/status", ['status' => $estado])->assertForbidden()
                ->assertJson(['status' => false, 'message' => SOLO_DUENO_241]);
        }
        sigueCancelado241b($order);
        Http::assertNothingSent();
    });

    it('la excepción: con «Todavía lo quiero», la vendedora lo reabre en «Llamado 1»; a otro estado no, y el mensaje le dice cómo', function () {
        Sanctum::actingAs($this->gigi);
        $order = cancelado241b();
        quiere241b($order);

        foreach (['Llamado 2', 'Asignar a agencia', 'Programado para otro dia'] as $estado) {
            $this->putJson("/api/orders/{$order->id}/status", ['status' => $estado])->assertForbidden()
                ->assertJson(['message' => SOLO_DUENO_241 . ' Como el cliente tocó «Todavía lo quiero», tú lo puedes reabrir: pásalo a «Llamado 1» en el menú de estados.']);
        }
        sigueCancelado241b($order);
        Http::assertNothingSent();

        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 1'));
    });

    it('«Todavía lo quiero» no le abre la puerta al Gerente: sigue siendo solo del dueño', function () {
        $order = cancelado241b();
        quiere241b($order);

        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertForbidden()
            ->assertJson(['message' => SOLO_DUENO_241]);
        sigueCancelado241b($order);
    });

    it('un rol sin lista de flujo (por ejemplo «Shopify») tampoco lo saca', function () {
        Sanctum::actingAs(PedidosBase::rol('Shopify'));
        $order = cancelado241b();

        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertForbidden()
            ->assertJson(['message' => SOLO_DUENO_241]);
        sigueCancelado241b($order);
        Http::assertNothingSent();
    });

    it('el dueño sí: lo saca a cualquier estado, y n8n se entera', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $llamado = cancelado241b();
        $asignado = cancelado241b();

        $this->putJson("/api/orders/{$llamado->id}/status", ['status' => 'Llamado 1'])->assertOk();
        $this->putJson("/api/orders/{$asignado->id}/status", ['status' => 'Asignado a vendedor'])->assertOk();

        expect($llamado->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 1'))
            ->and($asignado->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'));
        Http::assertSent(fn ($req) => $req->url() === PedidosBase::N8N && $req['data']['id'] === $llamado->id
            && $req['data']['status']['description'] === 'Llamado 1');
    });

    it('lo que no cambia: el Gerente cancela y mueve un pedido que no está cancelado', function () {
        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $order = PedidosBase::pedidoEn('Llamado 2', ['agent_id' => 7]);

        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 3'])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Llamado 3'));
    });
});

describe('la lista del menú: GET /orders/{id}/available-statuses', function () {
    it('al Gerente y al Master, en un cancelado, solo el estado que tiene', function () {
        $order = cancelado241b();
        quiere241b($order); // ni con «Todavía lo quiero»: eso es solo de la vendedora del pedido

        foreach (['Gerente', 'Master'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            expect(menu241b($this, $order))->toBe(['Cancelado']);
        }
    });

    it('a la vendedora, solo el que tiene; con «Todavía lo quiero», también «Llamado 1»', function () {
        Sanctum::actingAs($this->gigi);
        $order = cancelado241b();
        expect(menu241b($this, $order))->toBe(['Cancelado']);

        quiere241b($order);
        expect(menu241b($this, $order))->toEqualCanonicalizing(['Cancelado', 'Llamado 1']);
    });

    it('al dueño, los 20 estados con columna', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));

        expect(menu241b($this, cancelado241b()))->toHaveCount(20)->toContain('Llamado 1', 'Asignar a agencia', 'Programado para otro dia', 'Rechazado');
    });
});

describe('«Postponer Orden»: POST /orders/{id}/postpone', function () {
    it('el Gerente, el Master y la vendedora: 403 con el mismo mensaje; el dueño sí', function () {
        $order = cancelado241b();

        foreach ([PedidosBase::rol('Gerente'), PedidosBase::rol('Master'), $this->gigi] as $user) {
            Sanctum::actingAs($user);
            $this->postJson("/api/orders/{$order->id}/postpone", ['scheduled_for' => '2026-12-16T10:00'])->assertForbidden()
                ->assertJson(['message' => SOLO_DUENO_241]);
        }
        sigueCancelado241b($order);
        expect(DB::table('order_postponements')->count())->toBe(0);

        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $this->postJson("/api/orders/{$order->id}/postpone", ['scheduled_for' => '2026-12-16T10:00'])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Programado para otro dia'));
    });

    it('PostponeRules::allowedTargets (lo que manda GET /orders/{id}): «Postponer Orden» solo le sale al dueño', function () {
        $order = cancelado241b();

        foreach (['Gerente', 'Master'] as $rol) {
            expect(\App\Services\Orders\PostponeRules::allowedTargets(PedidosBase::rol($rol), $order))->toBe([]);
        }
        expect(\App\Services\Orders\PostponeRules::allowedTargets(PedidosBase::rol('Admin'), $order))->toHaveCount(2);
    });
});

describe('«Asignar Repartidor»: PUT /orders/{id}/assign-deliverer', function () {
    it('el Gerente y el Master no pasan un cancelado a «Asignado a repartidor»; el dueño sí', function () {
        $repartidor = PedidosBase::rol('Repartidor', 'Carlos Ruiz');
        $order = cancelado241b();

        foreach (['Gerente', 'Master'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            $this->putJson("/api/orders/{$order->id}/assign-deliverer", ['deliverer_id' => $repartidor->id])->assertForbidden()
                ->assertJson(['status' => false, 'message' => SOLO_DUENO_241]);
        }
        expect($order->fresh()->deliverer_id)->toBeNull()->and($order->fresh()->rider_name)->toBeNull();
        sigueCancelado241b($order);

        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $this->putJson("/api/orders/{$order->id}/assign-deliverer", ['deliverer_id' => $repartidor->id])->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
            ->and((int) $order->fresh()->deliverer_id)->toBe($repartidor->id);
    });
});

describe('las aprobaciones viejas (entrega, ubicación, rechazo)', function () {
    beforeEach(function () {
        // panel-y-reportes-12: la de los rechazos ya la arma PedidosBase (con el motivo); aquí, las otras dos
        foreach (['order_delivery_reviews', 'order_location_reviews'] as $table) {
            Schema::create($table, fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
                $t->string('new_location')->nullable(), $t->string('status')->default('pending'), $t->unsignedBigInteger('reviewed_by')->nullable(),
                $t->timestamp('reviewed_at')->nullable(), $t->text('request_note')->nullable(), $t->text('response_note')->nullable(), $t->timestamps()]);
        }
    });

    it('el Gerente no saca un cancelado aprobando ni negando una solicitud: 403 y la solicitud sigue pendiente', function () {
        $order = cancelado241b();
        $entrega = solicitud241b('order_delivery_reviews', $order);
        $ubicacion = solicitud241b('order_location_reviews', $order);
        $rechazo = solicitud241b('order_rejection_reviews', $order);
        Sanctum::actingAs(PedidosBase::rol('Gerente'));

        foreach (["delivery-review/{$entrega}/approve", "delivery-review/{$entrega}/reject", "location-review/{$ubicacion}/approve",
            "rejection-review/{$rechazo}/approve", "rejection-review/{$rechazo}/reject"] as $ruta) {
            $this->putJson("/api/orders/{$ruta}")->assertForbidden()->assertJson(['status' => false, 'message' => SOLO_DUENO_241]);
        }

        sigueCancelado241b($order);
        foreach (['order_delivery_reviews', 'order_location_reviews', 'order_rejection_reviews'] as $table) {
            expect(DB::table($table)->value('status'))->toBe('pending');
        }
    });

    it('el dueño sí (negar una entrega lo pasa a «Asignado a repartidor»; aprobar una ubicación, a «Cambio de ubicacion»)', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $entrega = cancelado241b();
        $ubicacion = cancelado241b();

        $this->putJson('/api/orders/delivery-review/' . solicitud241b('order_delivery_reviews', $entrega) . '/reject')->assertOk();
        $this->putJson('/api/orders/location-review/' . solicitud241b('order_location_reviews', $ubicacion) . '/approve')->assertOk();

        expect($entrega->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
            ->and($ubicacion->fresh()->status_id)->toBe(PedidosBase::estado('Cambio de ubicacion'));
    });

    it('lo que no cambia: en un pedido que no está cancelado, el Gerente aprueba la ubicación como siempre', function () {
        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $order = PedidosBase::pedidoEn('Por aprobar cambio de ubicacion', ['agent_id' => 7]);

        $this->putJson('/api/orders/location-review/' . solicitud241b('order_location_reviews', $order) . '/approve')->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cambio de ubicacion'));
    });
});

describe('«Escalar a la vendedora» en la torre (logística propia)', function () {
    beforeEach(function () {
        Schema::create('logistics_novelties', fn ($t) => [$t->id(), $t->unsignedBigInteger('logistics_order_id'), $t->unsignedBigInteger('order_id'),
            $t->string('type', 30), $t->text('description')->nullable(), $t->unsignedBigInteger('reported_by')->nullable(), $t->timestamp('opened_at')->nullable(),
            $t->string('owner', 20)->default('operador'), $t->json('comments')->nullable(), $t->timestamp('escalated_at')->nullable(),
            $t->unsignedBigInteger('escalated_by')->nullable(), $t->timestamp('resolved_at')->nullable(), $t->unsignedBigInteger('resolved_by')->nullable(),
            $t->string('result')->nullable(), $t->decimal('lat', 10, 7)->nullable(), $t->decimal('lng', 10, 7)->nullable(), $t->timestamps()]);
        Schema::create('logistics_alerts', fn ($t) => [$t->id(), $t->unsignedBigInteger('center_id')->nullable(), $t->string('dedupe_key')->nullable(),
            $t->timestamp('resolved_at')->nullable(), $t->unsignedBigInteger('resolved_by')->nullable(), $t->timestamps()]);
        Schema::table('logistics_center_operators', fn ($t) => $t->string('coverage')->nullable());
        $this->centro = DB::table('logistics_centers')->insertGetId(['city_id' => 1, 'is_active' => true]);
    });

    it('el operador del centro y el Master no lo pasan a «Novedades»: 403 y la novedad sigue sin escalar', function () {
        $operador = PedidosBase::rol('Operador logístico', 'Olga');
        DB::table('logistics_center_operators')->insert(['center_id' => $this->centro, 'user_id' => $operador->id]);
        $order = cancelado241b();
        $novedad = novedad241b($order, $this->centro);

        foreach ([$operador, PedidosBase::rol('Master')] as $user) {
            Sanctum::actingAs($user);
            $this->postJson("/api/logistics/novelties/{$novedad}/escalate", ['comment' => 'El cliente pide otro día'])->assertForbidden()
                ->assertJson(['status' => false, 'message' => SOLO_DUENO_241]);
        }

        sigueCancelado241b($order);
        expect(DB::table('logistics_novelties')->value('escalated_at'))->toBeNull()
            ->and(DB::table('logistics_novelties')->value('comments'))->toBeNull();
    });

    it('el dueño sí: queda en «Novedades» con la novedad escalada', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $order = cancelado241b();

        $this->postJson('/api/logistics/novelties/' . novedad241b($order, $this->centro) . '/escalate')->assertOk();
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Novedades'))
            ->and(DB::table('logistics_novelties')->value('escalated_at'))->not->toBeNull();
    });
});

describe('lo que no lo saca de «Cancelado» (no cambia)', function () {
    it('«Reasignar Vendedor» del Gerente le cambia la vendedora, pero sigue cancelado', function () {
        $otra = PedidosBase::rol('Vendedor', 'Ana', 9);
        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $order = cancelado241b();

        $this->putJson("/api/orders/{$order->id}/assign-agent", ['agent_id' => $otra->id])->assertOk();
        expect((int) $order->fresh()->agent_id)->toBe(9)
            ->and($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));
    });

    it('«Cambiar ciudad o agencia» no se puede en un cancelado (ni el dueño: ya era así)', function () {
        $order = cancelado241b();

        foreach (['Gerente', 'Admin'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            $this->putJson("/api/orders/{$order->id}/assign-agency", ['agency_id' => 10])->assertForbidden()
                ->assertJson(['message' => 'En "Cancelado" ya no se cambia la ciudad ni la agencia.']);
        }
        sigueCancelado241b($order);
    });
});

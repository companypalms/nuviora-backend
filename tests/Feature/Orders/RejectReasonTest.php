<?php

use App\Models\Order;
use App\Services\Inventory\OrderStock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// panel-y-reportes-12 = negocio-5 (dueño, 14/12/2026; y la pregunta 59 de trabajo/PENDIENTES.md, con la recomendada: «UNA lista
// que junte las dos»). Al marcar «Rechazado» se elige por qué no lo recibió; sin motivo no se guarda. El Master lo pide y su
// motivo pasa al pedido al aprobarse (aprobar y negar la solicitud fallaban: faltaba OrderRejectionReview::order()). Si el Admin
// o el Gerente lo rechazan directo, la solicitud pendiente se cierra aprobada. Cancelar un pedido que ya salió con el motorizado
// usa esa misma lista. En una base en memoria, con los observers; n8n es de mentira.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(true);
    // lo que miran los observers al rechazar o cancelar un pedido que salió (como ReabrirConTodaviaLoQuieroTest)
    foreach (['2026_12_05_210000_create_custody_cases_table', '2026_12_14_171035_add_owed_to_custody_cases',
        '2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases'] as $migration) {
        (require database_path("migrations/{$migration}.php"))->up();
    }
    Schema::table('whatsapp_conversations', fn ($t) => $t->string('conversation_bucket')->nullable());
    Carbon::setTestNow('2026-12-16 11:00:00');
});

/** Un pedido que salió con el motorizado: su pieza se apartó y pasó por «En ruta»; ahora está en $estado. */
function salio240(string $estado, array $extra = []): Order
{
    $order = PedidosBase::pedidoEn($estado, $extra + ['agency_id' => PedidosBase::rol('Agencia')->id]);
    DB::table('inventory_movements')->insert(['product_id' => 50, 'quantity' => 1, 'movement_type' => 'out', 'reference_type' => OrderStock::REFERENCE,
        'reference_id' => $order->id, 'created_at' => now()->subHours(5), 'updated_at' => now()->subHours(5)]);
    foreach (['Asignar a agencia' => 5, 'En ruta' => 4, 'Novedades' => 3] as $paso => $horas) {
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $order->id, 'to_status_id' => PedidosBase::estado($paso),
            'created_at' => now()->subHours($horas), 'updated_at' => now()->subHours($horas)]);
    }

    return $order;
}

function historial240(Order $order): array
{
    return DB::table('order_activity_logs')->where('order_id', $order->id)->orderBy('id')->pluck('description')->all();
}

it('el Admin: sin motivo no se guarda; con motivo queda «Rechazado», con su línea y sin la clave técnica', function () {
    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $order = salio240('Novedades');

    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Rechazado'])->assertStatus(422)
        ->assertJson(['reject_reason_required' => true, 'message' => 'Elige por qué el cliente no recibió el pedido.']);
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Novedades'));

    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Rechazado', 'reject_reason' => 'otro_puerta'])->assertStatus(422)
        ->assertJson(['message' => 'Con «Otro», escribe por qué no lo recibió.']);

    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Rechazado', 'reject_reason' => 'no_estaba'])->assertOk();
    $order->refresh();
    expect($order->status_id)->toBe(PedidosBase::estado('Rechazado'))
        ->and($order->rejection_reason)->toBe('no_estaba')
        ->and($order->rejection_note)->toBeNull()
        ->and(historial240($order))->toContain('Rechazado en la puerta: No contesta o no estaba');
    foreach (historial240($order) as $line) {
        expect($line)->not->toContain('rejection_');
    }
});

it('el Master lo pide con su motivo y su nota; el Admin aprueba y el pedido queda con ese motivo', function () {
    $order = salio240('Novedades');
    Sanctum::actingAs(PedidosBase::rol('Master'));
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Rechazado', 'reject_reason' => 'no_pidio', 'reject_note' => 'dice que fue el hermano'])
        ->assertOk();

    $review = DB::table('order_rejection_reviews')->where('order_id', $order->id)->first();
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Por aprobar rechazo'))
        ->and([$review->status, $review->reason, $review->request_note])->toBe(['pending', 'no_pidio', 'dice que fue el hermano'])
        ->and(historial240($order))->toContain('Solicitó rechazar la orden. Motivo: Dice que no pidió · Nota: dice que fue el hermano');

    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $this->putJson("/api/orders/rejection-review/{$review->id}/approve")->assertOk();
    $order->refresh();
    expect($order->status_id)->toBe(PedidosBase::estado('Rechazado'))
        ->and([$order->rejection_reason, $order->rejection_note])->toBe(['no_pidio', 'dice que fue el hermano'])
        ->and(DB::table('order_rejection_reviews')->where('id', $review->id)->value('status'))->toBe('approved')
        ->and(historial240($order))->toContain('Rechazado en la puerta: Dice que no pidió · dice que fue el hermano');
});

it('negar la solicitud del Master devuelve el pedido a «Confirmado», sin motivo', function () {
    $order = salio240('Novedades');
    Sanctum::actingAs(PedidosBase::rol('Master'));
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Rechazado', 'reject_reason' => 'sin_dinero'])->assertOk();
    $review = DB::table('order_rejection_reviews')->where('order_id', $order->id)->value('id');

    Sanctum::actingAs(PedidosBase::rol('Gerente'));
    $this->putJson("/api/orders/rejection-review/{$review}/reject")->assertOk();
    $order->refresh();
    expect($order->status_id)->toBe(PedidosBase::estado('Confirmado'))
        ->and($order->rejection_reason)->toBeNull()
        ->and(DB::table('order_rejection_reviews')->where('id', $review)->value('status'))->toBe('rejected');
});

it('el Gerente lo rechaza directo: vale el motivo del Master si no elige otro, y la solicitud se cierra aprobada', function () {
    $gerente = PedidosBase::rol('Gerente');
    $uno = salio240('Por aprobar rechazo');
    $dos = salio240('Por aprobar rechazo');
    foreach ([$uno, $dos] as $o) {
        DB::table('order_rejection_reviews')->insert(['order_id' => $o->id, 'status' => 'pending', 'reason' => 'sin_dinero', 'created_at' => now(), 'updated_at' => now()]);
    }
    Sanctum::actingAs($gerente);

    expect($this->getJson("/api/orders/{$uno->id}/door-reasons")->assertOk()->json())->toMatchArray(['went_out' => true, 'suggested' => 'sin_dinero']);
    $this->putJson("/api/orders/{$uno->id}/status", ['status' => 'Rechazado'])->assertOk();
    $this->putJson("/api/orders/{$dos->id}/status", ['status' => 'Rechazado', 'reject_reason' => 'otro_puerta', 'reject_note' => 'se mudó'])->assertOk();

    expect($uno->fresh()->rejection_reason)->toBe('sin_dinero')
        ->and([$dos->fresh()->rejection_reason, $dos->fresh()->rejection_note])->toBe(['otro_puerta', 'se mudó'])
        ->and(DB::table('order_rejection_reviews')->pluck('status')->unique()->values()->all())->toBe(['approved']);
});

it('la vendedora y la agencia siguen sin poder rechazar', function () {
    $order = salio240('Novedades', ['agent_id' => PedidosBase::rol('Vendedor', 'Gigi')->id]);
    foreach (['Vendedor', 'Agencia'] as $rol) {
        $user = $rol === 'Vendedor' ? \App\Models\User::find($order->agent_id) : \App\Models\User::find($order->agency_id);
        Sanctum::actingAs($user);
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Rechazado', 'reject_reason' => 'sin_dinero'])->assertStatus(422)
            ->assertJsonFragment(['status' => false]);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Novedades'));
    }
});

it('cancelar un pedido que salió pide la lista de la puerta; uno que no salió, la de siempre', function () {
    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $salio = salio240('Novedades');
    $nuevo = PedidosBase::pedidoEn('Llamado 1');
    $escrito = 'El cliente explicó lo que pasó';

    expect($this->getJson("/api/orders/{$salio->id}/door-reasons")->json('went_out'))->toBeTrue()
        ->and($this->getJson("/api/orders/{$nuevo->id}/door-reasons")->json('went_out'))->toBeFalse()
        ->and(array_column($this->getJson("/api/orders/{$nuevo->id}/door-reasons")->json('reasons'), 'key'))->toHaveCount(8);

    $this->putJson("/api/orders/{$salio->id}/status", ['status' => 'Cancelado', 'cancel_reason' => $escrito, 'cancel_category' => 'no_lo_quiere'])
        ->assertStatus(422)->assertJson(['door_reasons' => true, 'message' => 'Este pedido ya salió con el motorizado: elige por qué no lo recibió.']);
    $this->putJson("/api/orders/{$salio->id}/status", ['status' => 'Cancelado', 'cancel_reason' => $escrito, 'cancel_category' => 'dice_entregado'])->assertOk();
    expect(DB::table('order_cancellations')->where('order_id', $salio->id)->value('category'))->toBe('dice_entregado');

    $this->putJson("/api/orders/{$nuevo->id}/status", ['status' => 'Cancelado', 'cancel_reason' => $escrito, 'cancel_category' => 'sin_dinero'])
        ->assertStatus(422)->assertJson(['door_reasons' => false]);
    $this->putJson("/api/orders/{$nuevo->id}/status", ['status' => 'Cancelado', 'cancel_reason' => $escrito, 'cancel_category' => 'no_lo_quiere'])->assertOk();
});

it('«Cancelar orden» (POST /cancel) también usa la lista de la puerta en un pedido que salió', function () {
    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $salio = salio240('Novedades');

    $this->postJson("/api/orders/{$salio->id}/cancel", ['reason' => 'El cliente explicó lo que pasó', 'category' => 'dinero'])
        ->assertStatus(422)->assertJson(['door_reasons' => true]);
    $this->postJson("/api/orders/{$salio->id}/cancel", ['reason' => 'El cliente explicó lo que pasó', 'category' => 'motorizado_no_llego'])->assertOk();
    expect(DB::table('order_cancellations')->where('order_id', $salio->id)->value('category'))->toBe('motorizado_no_llego');
});

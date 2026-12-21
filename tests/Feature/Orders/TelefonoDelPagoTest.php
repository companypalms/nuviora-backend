<?php

use App\Models\OrderPayment;
use App\Services\Payments\PayerPhone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// El formulario en 2 pasos, paso 2A (dueño, 21/12/2026, «Sí, las 9»; pregunta 5): el teléfono desde donde el cliente hizo el
// pago móvil (order_payments.payer_phone) solo lo ven la vendedora, su líder, el Admin, el Gerente y el Master. La agencia, el
// repartidor y el operador logístico no lo reciben en ninguna respuesta del pedido (no solo en la pantalla). En una base en
// memoria (no toca la base local).

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    (require database_path('migrations/2026_12_21_100000_add_payer_phone_to_order_payments.php'))->up();
    Schema::table('order_products', fn ($t) => [$t->boolean('is_upsell')->default(false), $t->unsignedBigInteger('upsell_user_id')->nullable()]);
    (require database_path('migrations/2026_09_28_120000_create_order_refunds_table.php'))->up();
    (require database_path('migrations/2026_12_15_230000_add_return_reasons.php'))->up();
    // lo que también lee la ventana del pedido (show)
    Schema::create('storefront_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('extra_product_id')->nullable(),
        $t->string('payment')->nullable(), $t->string('confirm_status')->nullable(), $t->timestamp('confirm_sent_at')->nullable(), $t->timestamps()]);
    Schema::create('order_delivery_reviews', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->timestamps()]);
    Schema::create('order_location_reviews', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->timestamps()]);
    Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path'), $t->string('original_name')->nullable(),
        $t->string('file_sha256')->nullable(), $t->string('image_dhash')->nullable(), $t->timestamps()]);
    Schema::create('receipt_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('payment_receipt_id')->nullable(), $t->unsignedBigInteger('order_id'),
        $t->string('status')->default('pending'), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'),
        $t->timestamp('read_at')->nullable(), $t->timestamps()]);

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->agencia = PedidosBase::rol('Agencia', 'PYP', 4);
    $this->vendedora = PedidosBase::rol('Vendedor', 'Valentina', 31);
    $this->repartidor = PedidosBase::rol('Repartidor', 'Pedro', 40);

    PedidosBase::pedidoEn('Asignar a agencia', ['id' => 701, 'name' => '#701', 'agent_id' => 31, 'agency_id' => 4, 'deliverer_id' => 40]);
    DB::table('products')->insert(['id' => 50, 'title' => 'Cervimax', 'name' => 'Cervimax']);
    DB::table('order_products')->insert(['order_id' => 701, 'product_id' => 50, 'quantity' => 1, 'title' => 'Cervimax', 'price' => 50]);
    DB::table('order_payments')->insert(['order_id' => 701, 'method' => 'PAGOMOVIL', 'amount' => 50, 'rate' => 300, 'payer_phone' => '+584247654321',
        'created_at' => now(), 'updated_at' => now()]);
});

/** El teléfono desde donde pagó, escrito de cualquier forma: no puede estar en la respuesta. */
function sinTelefonoDelPago(string $respuesta): void
{
    foreach (['payer_phone', '4247654321'] as $dato) {
        expect($respuesta)->not->toContain($dato);
    }
}

it('lo ven la vendedora, la líder, el Admin, el Gerente y el Master; no la agencia, el repartidor ni el operador logístico', function () {
    $con = function (string $role) {
        $u = new App\Models\User();
        $u->setRelation('role', new App\Models\Role(['description' => $role]));

        return $u;
    };

    foreach (['Admin', 'Gerente', 'Master', 'Vendedor', 'Vendedora'] as $sí) {
        expect(PayerPhone::canSee($con($sí)))->toBeTrue();
    }
    foreach (['Agencia', 'Repartidor', 'Operador logístico', 'Editor', 'Shopify', ''] as $no) {
        expect(PayerPhone::canSee($con($no)))->toBeFalse();
    }
    expect(PayerPhone::canSee(null))->toBeFalse();
});

it('escondido de entrada: un pago convertido a datos no lo trae (registros, n8n, Meta, «Antes de recibir»)', function () {
    $pago = OrderPayment::first();

    expect($pago->payer_phone)->toBe('+584247654321')
        ->and($pago->toArray())->not->toHaveKey('payer_phone')
        ->and(json_encode($pago))->not->toContain('4247654321');
});

it('la ventana del pedido: el Admin, la vendedora, el Gerente y el Master lo reciben', function (string $quien) {
    $user = match ($quien) {
        'admin' => $this->admin,
        'vendedora' => $this->vendedora,
        default => PedidosBase::rol($quien),
    };
    Sanctum::actingAs($user);

    $this->getJson('/api/orders/701')->assertOk()
        ->assertJsonPath('order.payments.0.payer_phone', '+584247654321');
})->with(['admin', 'vendedora', 'Gerente', 'Master']);

it('la ventana del pedido: la líder lo recibe en el pedido de una de su grupo', function () {
    $lider = PedidosBase::rol('Vendedor', 'Laura');
    PedidosBase::grupo($lider, [$this->vendedora]);
    Sanctum::actingAs($lider);

    $this->getJson('/api/orders/701')->assertOk()->assertJsonPath('order.payments.0.payer_phone', '+584247654321');
});

it('la ventana del pedido: la agencia no lo recibe (el pago sí, con su monto)', function () {
    Sanctum::actingAs($this->agencia);

    $res = $this->getJson('/api/orders/701')->assertOk();

    sinTelefonoDelPago($res->getContent());
    expect($res->json('order.payments.0.method'))->toBe('PAGOMOVIL')
        ->and((float) $res->json('order.payments.0.amount'))->toBe(50.0);
});

it('el repartidor no lo recibe: ni en la ventana del pedido (no entra a la web) ni con la respuesta como esté', function () {
    Sanctum::actingAs($this->repartidor);

    sinTelefonoDelPago($this->getJson('/api/orders/701')->getContent());
    // y aunque PayerPhone::reveal se llamara con él, no lo muestra
    $order = App\Models\Order::with('payments')->find(701);
    PayerPhone::reveal($order, $this->repartidor->load('role'));
    sinTelefonoDelPago(json_encode($order->toArray()));
});

it('la lista de pedidos y el tablero: a la vendedora sí, a la agencia no', function () {
    Sanctum::actingAs($this->vendedora);
    $lista = $this->getJson('/api/orders')->assertOk();
    expect(collect($lista->json('data'))->firstWhere('id', 701)['payments'][0]['payer_phone'] ?? null)->toBe('+584247654321');
    expect($this->getJson('/api/kanban-data')->assertOk()->getContent())->toContain('+584247654321');

    Sanctum::actingAs($this->agencia);
    $lista = $this->getJson('/api/orders')->assertOk();
    expect(collect($lista->json('data'))->firstWhere('id', 701))->not->toBeNull();
    sinTelefonoDelPago($lista->getContent());
    $tablero = $this->getJson('/api/kanban-data')->assertOk()->getContent();
    expect($tablero)->toContain('"id":701'); // el pedido sí le llega, sin el teléfono del pago
    sinTelefonoDelPago($tablero);
});

it('volver a guardar los pagos no lo pierde: pasa al pago móvil nuevo (o al primero si ya no hay)', function () {
    // lo que también toca guardar los pagos (las tasas del día y la cuenta de pago móvil)
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    Sanctum::actingAs($this->vendedora);

    $res = $this->putJson('/api/orders/701/payment', ['payments' => [['method' => 'DOLARES_EFECTIVO', 'amount' => 10], ['method' => 'PAGOMOVIL', 'amount' => 40, 'rate' => 300]]])
        ->assertOk();

    expect(DB::table('order_payments')->where('method', 'PAGOMOVIL')->value('payer_phone'))->toBe('+584247654321')
        ->and(DB::table('order_payments')->where('method', 'DOLARES_EFECTIVO')->value('payer_phone'))->toBeNull()
        ->and(collect($res->json('order.payments'))->firstWhere('method', 'PAGOMOVIL')['payer_phone'])->toBe('+584247654321');

    $this->putJson('/api/orders/701/payment', ['payments' => [['method' => 'DOLARES_EFECTIVO', 'amount' => 50]]])->assertOk();
    expect(DB::table('order_payments')->value('payer_phone'))->toBe('+584247654321');
});

it('el teléfono para la nota de un reenvío se escribe como en Venezuela', function () {
    expect(PayerPhone::display('+584247654321'))->toBe('0424-765-4321')
        ->and(PayerPhone::display('raro'))->toBe('raro');
});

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

it('el repartidor no lo recibe: la ventana del pedido no la puede abrir (RestrictLimitedRoles) y aunque se llamara reveal con él, no lo muestra', function () {
    Sanctum::actingAs($this->repartidor);

    sinTelefonoDelPago($this->getJson('/api/orders/701')->assertForbidden()->getContent());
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

});

it('si al volver a guardar ya no queda ningún pago móvil, se descarta (no se pega a un pago en efectivo) y se anota sin el número', function () {
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    Sanctum::actingAs($this->vendedora);

    $this->putJson('/api/orders/701/payment', ['payments' => [['method' => 'DOLARES_EFECTIVO', 'amount' => 50]]])->assertOk();

    expect(DB::table('order_payments')->whereNotNull('payer_phone')->count())->toBe(0)
        ->and(DB::table('order_activity_logs')->where('action', 'payer_phone_dropped')->count())->toBe(1);
    expect(DB::table('order_activity_logs')->get()->toJson())->not->toContain('4247654321');
});

it('la agencia ya no guarda los pagos (efectivo sin validar, pregunta 2): 403 sin el teléfono, y el pago y el teléfono siguen en la base', function () {
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    Sanctum::actingAs($this->agencia);
    $before = DB::table('order_payments')->get()->toJson();

    $res = $this->putJson('/api/orders/701/payment', ['payments' => [['method' => 'PAGOMOVIL', 'amount' => 1, 'rate' => 300]]])->assertForbidden();

    sinTelefonoDelPago($res->getContent());
    expect(DB::table('order_payments')->value('payer_phone'))->toBe('+584247654321')
        ->and(DB::table('order_payments')->get()->toJson())->toBe($before);
});

it('el repartidor: la lista y el tablero del panel no los puede pedir; al subir el comprobante de la entrega, la respuesta no lo trae', function () {
    Illuminate\Support\Facades\Storage::fake('public');
    Illuminate\Support\Facades\Bus::fake(); // la lectura del comprobante (OpenAI) no corre
    Sanctum::actingAs($this->repartidor);

    sinTelefonoDelPago($this->getJson('/api/orders')->assertForbidden()->getContent());
    sinTelefonoDelPago($this->getJson('/api/kanban-data')->assertForbidden()->getContent());
    $res = $this->post('/api/orders/701/payment-receipt', ['payment_receipt' => Illuminate\Http\UploadedFile::fake()->image('r.jpg')], ['Accept' => 'application/json'])->assertOk();
    expect($res->json('order.payments.0.method'))->toBe('PAGOMOVIL');
    sinTelefonoDelPago($res->getContent());
});

it('el operador logístico (el pedido pasa por su centro): ni en la ventana, ni en la lista, ni en el tablero', function () {
    $operador = PedidosBase::rol('Operador logístico', 'Olga', 60);
    DB::table('logistics_centers')->insert(['id' => 3, 'city_id' => 1]);
    DB::table('logistics_orders')->insert(['order_id' => 701, 'center_id' => 3]);
    DB::table('logistics_center_operators')->insert(['center_id' => 3, 'user_id' => 60]);
    Sanctum::actingAs($operador);

    // RestrictLimitedRoles: el operador solo llega a su torre de control (que no trae los pagos)
    sinTelefonoDelPago($this->getJson('/api/orders/701')->assertForbidden()->getContent());
    sinTelefonoDelPago($this->getJson('/api/orders')->assertForbidden()->getContent());
    sinTelefonoDelPago($this->getJson('/api/kanban-data')->assertForbidden()->getContent());
});

it('la nota de un reenvío con otro teléfono: la vendedora ve el número; otro rol que abre el pedido, la línea sin él', function () {
    DB::table('order_activity_logs')->insert(['order_id' => 701, 'action' => 'storefront_changed', 'description' => 'El cliente volvió a enviar el formulario.',
        'properties' => json_encode(['minutes' => 5, 'changes' => [App\Services\Storefront\StorefrontOrders::PAYER_CHANGE], 'warning' => false,
            'payer_phone' => '+584161234567', 'payer_was' => '+584247654321']), 'created_at' => now(), 'updated_at' => now()]);
    // un rol interno que no es de los que ven el teléfono y que OrderAccess deja pasar («otros roles internos»)
    $otro = PedidosBase::rol('Soporte', 'Sofía', 61);

    Sanctum::actingAs($this->vendedora);
    $this->getJson('/api/orders/701')->assertOk()
        ->assertJsonPath('order.storefront_changes.0.payer_phone', '+584161234567')
        ->assertJsonPath('order.storefront_changes.0.payer_was', '+584247654321');

    Sanctum::actingAs($otro);
    $res = $this->getJson('/api/orders/701')->assertOk();
    expect($res->json('order.storefront_changes.0.changes'))->toBe([App\Services\Storefront\StorefrontOrders::PAYER_CHANGE]);
    foreach (['4161234567', '4247654321', 'payer_was', 'payer_phone'] as $dato) {
        expect($res->getContent())->not->toContain($dato);
    }
});

it('subir y borrar un comprobante: la respuesta lo trae al Admin, no a la agencia', function () {
    Illuminate\Support\Facades\Storage::fake('public');
    Illuminate\Support\Facades\Bus::fake(); // la lectura del comprobante (OpenAI) no corre

    Sanctum::actingAs($this->admin);
    $res = $this->post('/api/orders/701/payment-receipt', ['payment_receipt' => Illuminate\Http\UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertOk();
    expect($res->getContent())->toContain('+584247654321');
    $primero = DB::table('payment_receipts')->value('id');

    Sanctum::actingAs($this->agencia);
    $res = $this->post('/api/orders/701/payment-receipt', ['payment_receipt' => Illuminate\Http\UploadedFile::fake()->image('b.jpg', 20, 30)], ['Accept' => 'application/json'])->assertOk();
    sinTelefonoDelPago($res->getContent());

    Sanctum::actingAs($this->admin);
    expect($this->deleteJson("/api/orders/701/payment-receipt/{$primero}")->assertOk()->getContent())->toContain('+584247654321');
    $segundo = DB::table('payment_receipts')->value('id');
    Sanctum::actingAs($this->agencia);
    sinTelefonoDelPago($this->deleteJson("/api/orders/701/payment-receipt/{$segundo}")->getContent());
});

it('el historial no anota el número si un pago cambia su teléfono (update)', function () {
    PedidosBase::fingir(true);
    $pago = OrderPayment::first();
    $pago->update(['payer_phone' => '+584161234567']);

    $log = DB::table('order_activity_logs')->where('action', 'payment_updated')->first();
    expect($log)->not->toBeNull()
        ->and($log->description)->toContain('teléfono desde donde pagó');
    foreach (['4161234567', '4247654321'] as $dato) {
        expect($log->description . $log->properties)->not->toContain($dato);
    }
});


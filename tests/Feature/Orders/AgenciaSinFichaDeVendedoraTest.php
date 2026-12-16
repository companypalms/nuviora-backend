<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .265 (revisión en pantalla, agencia 2; secciones/roles-y-permisos › reglas 13 y 50, secciones/dinero › regla 30): a la
// agencia nunca le llega la ficha de la vendedora (nombre, apellido, teléfono, dirección, correo): ni en la ventana del pedido
// (las notas, quién vendió el upsell, las cancelaciones y las reprogramaciones), ni en «Devoluciones», ni en lo que responde el
// servidor al tocar el pedido. La vendedora y el Admin la siguen viendo. En una base en memoria (no toca la base local).

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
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
    DB::table('users')->where('id', 31)->update(['surnames' => 'Pereira', 'phone' => '+584141112233', 'address' => 'Calle Los Mangos 12']);

    PedidosBase::pedidoEn('Asignar a agencia', ['id' => 701, 'name' => '#701', 'agent_id' => 31, 'agency_id' => 4]);
    DB::table('products')->insert(['id' => 50, 'title' => 'Comprimax', 'name' => 'Comprimax']);
    DB::table('order_products')->insert([
        ['order_id' => 701, 'product_id' => 50, 'quantity' => 1, 'title' => 'Comprimax', 'price' => 40, 'is_upsell' => false, 'upsell_user_id' => null],
        ['order_id' => 701, 'product_id' => 50, 'quantity' => 1, 'title' => 'Comprimax', 'price' => 10, 'is_upsell' => true, 'upsell_user_id' => 31],
    ]);
    DB::table('order_updates')->insert([
        ['order_id' => 701, 'user_id' => 31, 'message' => 'Llamar antes de llegar', 'created_at' => now(), 'updated_at' => now()],
        ['order_id' => 701, 'user_id' => 4, 'message' => 'Sale en la tarde', 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::table('order_cancellations')->insert(['order_id' => 701, 'user_id' => 31, 'reason' => 'No contesta', 'status' => 'rejected',
        'created_at' => now(), 'updated_at' => now()]);
    DB::table('order_postponements')->insert(['order_id' => 701, 'user_id' => 31, 'reason' => 'Cobra el viernes', 'scheduled_for' => now()->addDay(),
        'created_at' => now(), 'updated_at' => now()]);
});

/** Lo de la vendedora que nunca le llega a la agencia: nombre, apellido, teléfono, dirección y correo. */
function sinFichaDeValentina(string $respuesta): void
{
    foreach (['Valentina', 'Pereira', '+584141112233', '584141112233', 'Los Mangos', 'valentina.'] as $dato) {
        expect($respuesta)->not->toContain($dato);
    }
}

it('la ventana del pedido, como agencia: sin la ficha de la vendedora en las notas, el upsell, las cancelaciones ni las reprogramaciones', function () {
    Sanctum::actingAs($this->agencia);

    $res = $this->getJson('/api/orders/701')->assertOk();

    sinFichaDeValentina($res->getContent());
    $vendedor = DB::table('users')->where('id', 31)->value('role_id');
    expect($res->json('order.agent'))->toBeNull()
        ->and($res->json('order.agent_id'))->toBe(31) // el botón del chat interno lo necesita
        ->and($res->json('order.products.1.is_upsell'))->toBeTrue()
        ->and($res->json('order.products.1.upsell_user_name'))->toBeNull()
        ->and($res->json('order.cancellations.0.user'))->toBe(['id' => 31, 'role_id' => $vendedor])
        ->and($res->json('order.cancellations.0.reason'))->toBe('No contesta')
        ->and($res->json('order.postponements.0.user'))->toBe(['id' => 31, 'role_id' => $vendedor])
        ->and($res->json('order.postponements'))->toHaveCount(1); // «Esta orden ha sido reprogramada 1 vez» sigue saliendo
    // La nota de la vendedora dice «Vendedor» (su rol), sin nombre; la de la agencia sale como antes
    $notas = collect($res->json('order.updates'))->keyBy('message');
    expect($notas['Llamar antes de llegar']['user']['role']['description'])->toBe('Vendedor')
        ->and($notas['Llamar antes de llegar']['user'])->not->toHaveKey('names')
        ->and($notas['Sale en la tarde']['user']['names'])->toBe('PYP');
});

it('la ventana del pedido, como vendedora o Admin: con la ficha de la vendedora', function (string $quien) {
    Sanctum::actingAs($this->{$quien});

    $res = $this->getJson('/api/orders/701')->assertOk();

    expect($res->json('order.agent.names'))->toBe('Valentina')
        ->and($res->json('order.agent.phone'))->toBe('+584141112233')
        ->and($res->json('order.products.1.upsell_user_name'))->toBe('Valentina')
        ->and($res->json('order.cancellations.0.user.names'))->toBe('Valentina')
        ->and($res->json('order.postponements.0.user.names'))->toBe('Valentina')
        ->and(collect($res->json('order.updates'))->firstWhere('message', 'Llamar antes de llegar')['user']['names'])->toBe('Valentina');
})->with(['vendedora', 'admin']);

it('«Devoluciones»: a la agencia no le llega quién registró el reembolso; a la vendedora sí', function () {
    DB::table('orders')->where('id', 701)->update(['status_id' => PedidosBase::estado('Entregado')]);
    DB::table('order_refunds')->insert(['order_id' => 701, 'amount_usd' => 5, 'refunded_at' => '2026-12-15', 'reason' => 'talla', 'user_id' => 31,
        'created_at' => now(), 'updated_at' => now()]);

    Sanctum::actingAs($this->agencia);
    $res = $this->getJson('/api/orders/701/refunds')->assertOk()
        ->assertJsonPath('data.refunds.0.user_name', null)
        ->assertJsonPath('data.refunds.0.reason_label', 'Talla');
    sinFichaDeValentina($res->getContent());

    Sanctum::actingAs($this->vendedora);
    $this->getJson('/api/orders/701/refunds')->assertOk()->assertJsonPath('data.refunds.0.user_name', 'Valentina');
});

it('subir el comprobante de pago (la agencia, al entregar): la respuesta no trae la ficha de la vendedora; a la vendedora sí', function () {
    Storage::fake('public');
    config(['services.openai.key' => null]); // la revisión con la IA, apagada: no se llama a nadie

    Sanctum::actingAs($this->agencia);
    $res = $this->postJson('/api/orders/701/payment-receipt', ['payment_receipt' => UploadedFile::fake()->image('pago.jpg', 20, 20)])->assertOk();
    expect($res->json('order.agent'))->toBeNull()->and($res->json('order.agent_id'))->toBe(31)
        ->and($res->json('order.receipts_gallery'))->toHaveCount(1);
    sinFichaDeValentina($res->getContent());

    Sanctum::actingAs($this->vendedora);
    $this->postJson('/api/orders/701/payment-receipt', ['payment_receipt' => UploadedFile::fake()->image('pago2.jpg', 30, 30)])->assertOk()
        ->assertJsonPath('order.agent.names', 'Valentina');
});

it('subir el comprobante del vuelto: la respuesta a la agencia no trae la ficha de la vendedora; a la vendedora sí', function () {
    Storage::fake('public');

    // Hoy el servidor deja subirlo a quien llega al pedido mientras no esté entregado (el hueco de secciones/dinero › regla 28
    // va aparte, en PENDIENTES): aquí solo se mira lo que responde
    Sanctum::actingAs($this->agencia);
    $res = $this->postJson('/api/orders/701/change-receipt', ['change_receipt' => UploadedFile::fake()->image('vuelto.jpg', 20, 20)])->assertOk();
    expect($res->json('order.agent'))->toBeNull()->and($res->json('order.agent_id'))->toBe(31);
    sinFichaDeValentina($res->getContent());

    Sanctum::actingAs($this->vendedora);
    $this->postJson('/api/orders/701/change-receipt', ['change_receipt' => UploadedFile::fake()->image('vuelto2.jpg', 20, 20)])->assertOk()
        ->assertJsonPath('order.agent.names', 'Valentina');
});

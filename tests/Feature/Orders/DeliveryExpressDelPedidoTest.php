<?php

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// El Delivery Express que va en el total del pedido (dueño, 22/12/2026: «el sistema está mostrando un monto distinto a el que
// aparece en el formulario»): lo ven el Admin y el Gerente en la ventana del pedido, y nadie más en ninguna respuesta (regla 16 de
// la tienda). Hasta hoy viajaba en la lista y en el tablero a todos los roles. En una base en memoria (no toca la base local).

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

    PedidosBase::pedidoEn('Asignar a agencia', ['id' => 701, 'name' => '#701', 'agent_id' => 31, 'agency_id' => 4, 'deliverer_id' => 40, 'express_fee' => 2]);
    DB::table('products')->insert(['id' => 50, 'title' => 'Cervimax', 'name' => 'Cervimax']);
    DB::table('order_products')->insert(['order_id' => 701, 'product_id' => 50, 'quantity' => 1, 'title' => 'Cervimax', 'price' => 50]);
    DB::table('order_payments')->insert(['order_id' => 701, 'method' => 'PAGOMOVIL', 'amount' => 50, 'rate' => 300, 'payer_phone' => '+584247654321',
        'created_at' => now(), 'updated_at' => now()]);
});

it('la ventana del pedido: el Admin y el Gerente reciben el Express; un pedido sin Express, vacío', function (string $rol) {
    Sanctum::actingAs($rol === 'Admin' ? $this->admin : PedidosBase::rol($rol));
    expect((float) $this->getJson('/api/orders/701')->assertOk()->json('order.express_fee'))->toBe(2.0);

    Order::whereKey(701)->update(['express_fee' => null]);
    expect($this->getJson('/api/orders/701')->assertOk()->json('order'))->toHaveKey('express_fee', null);
})->with(['Admin', 'Gerente']);

it('a los demás la clave ni les llega: ventana, lista, tablero, pagos y comprobante', function (string $rol) {
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    Illuminate\Support\Facades\Storage::fake('public');
    Illuminate\Support\Facades\Bus::fake(); // la lectura del comprobante (OpenAI) no corre
    Sanctum::actingAs(match ($rol) {
        'Vendedor' => $this->vendedora,
        'Agencia' => $this->agencia,
        'Repartidor' => $this->repartidor,
        default => PedidosBase::rol($rol),
    });
    $respuestas = [
        $this->getJson('/api/orders/701'), $this->getJson('/api/orders'), $this->getJson('/api/kanban-data'),
        $this->putJson('/api/orders/701/payment', ['payments' => [['method' => 'PAGOMOVIL', 'amount' => 50, 'rate' => 300]]]),
        $this->post('/api/orders/701/payment-receipt', ['payment_receipt' => Illuminate\Http\UploadedFile::fake()->image('r.jpg')], ['Accept' => 'application/json']),
    ];

    foreach ($respuestas as $r) {
        expect($r->status())->toBeLessThan(500)->and($r->getContent())->not->toContain('express_fee');
    }
    // los que sí abren el pedido, lo abren (no es que todo esté prohibido)
    if (in_array($rol, ['Vendedor', 'Agencia', 'Master', 'Soporte'], true)) {
        expect($respuestas[0]->status())->toBe(200);
    }
})->with(['Vendedor', 'Agencia', 'Repartidor', 'Master', 'Operador logístico', 'Soporte']);

it('escondido de entrada: listas, avisos en vivo y n8n no lo llevan; el sistema lo sigue leyendo', function () {
    $pedido = Order::find(701);

    expect($pedido->express_fee)->toBe(2.0)->and($pedido->toArray())->not->toHaveKey('express_fee')->and(json_encode($pedido))->not->toContain('express_fee');

    Sanctum::actingAs($this->admin);
    expect($this->getJson('/api/orders')->assertOk()->getContent())->not->toContain('express_fee')
        ->and($this->getJson('/api/kanban-data')->assertOk()->getContent())->not->toContain('express_fee');
});

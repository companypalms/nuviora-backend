<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .265 (revisión en pantalla, agencia 4): el pedido marca has_modified_original_products cuando se cambia la cantidad o el
// precio de un producto original, y con eso la vendedora ya no agrega upsells. El campo llega de la base como 0 o 1 (sin cast
// en el modelo: n8n, el aviso en vivo y el historial lo siguen recibiendo igual); la pantalla lo lee con «!!». Con los
// observers (el historial «Acciones», OrderObserver): la marca se guarda una sola vez. Antes («!== true» contra el 1 de la
// base) se volvía a guardar en cada edición y el historial anotaba «de '1' a '1'». En una base en memoria (no toca la base local).

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(true); // con los observers: el historial «Acciones» anota lo que cambia en el pedido
    Schema::table('orders', fn ($t) => $t->boolean('has_modified_original_products')->default(false));
    Schema::table('order_products', fn ($t) => [$t->string('name')->nullable(), $t->boolean('is_upsell')->default(false),
        $t->unsignedBigInteger('upsell_user_id')->nullable()]);

    $this->vendedora = PedidosBase::rol('Vendedor', 'Gigi', 31);
    PedidosBase::pedidoEn('Llamado 1', ['id' => 801, 'name' => '#801', 'agent_id' => 31]);
    DB::table('products')->insert(['id' => 50, 'title' => 'Comprimax', 'name' => 'Comprimax']);
    DB::table('order_products')->insert(['order_id' => 801, 'product_id' => 50, 'quantity' => 1, 'title' => 'Comprimax', 'price' => 50]);
    $this->item = (int) DB::table('order_products')->where('order_id', 801)->value('id');
});

/** Las filas del historial «Acciones» del pedido que anotan la marca. */
function marcaEnHistorial(): int
{
    return DB::table('order_activity_logs')->where('order_id', 801)->where('description', 'like', '%has_modified_original_products%')->count();
}

it('la vendedora cambia la cantidad dos veces: las dos se guardan, la marca se anota una vez y ya no agrega upsells', function () {
    Sanctum::actingAs($this->vendedora);

    $res = $this->putJson("/api/orders/801/upsell/{$this->item}", ['quantity' => 2])->assertOk();
    expect((bool) $res->json('order.has_modified_original_products'))->toBeTrue()
        ->and((int) DB::table('orders')->where('id', 801)->value('has_modified_original_products'))->toBe(1)
        ->and(marcaEnHistorial())->toBe(1); // «de '0' a '1'»

    $this->putJson("/api/orders/801/upsell/{$this->item}", ['quantity' => 3])->assertOk();
    expect((int) DB::table('order_products')->where('id', $this->item)->value('quantity'))->toBe(3)
        ->and((float) DB::table('orders')->where('id', 801)->value('current_total_price'))->toBe(150.0)
        ->and(DB::table('order_updates')->where('order_id', 801)->count())->toBe(2)
        ->and(marcaEnHistorial())->toBe(1) // .265: la segunda edición no la vuelve a guardar (antes, «de '1' a '1'»)
        ->and(DB::table('order_activity_logs')->where('order_id', 801)->where('description', 'like', "%'Total'%")->count())->toBe(2);

    $this->postJson('/api/orders/801/upsell', ['product_id' => 50, 'quantity' => 1, 'price' => 10])->assertForbidden()
        ->assertJsonPath('message', 'No puedes agregar upsells porque modificaste productos originales. Contacta al administrador.');
});

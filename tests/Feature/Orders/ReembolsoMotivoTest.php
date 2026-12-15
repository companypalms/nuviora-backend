<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// Plan «.238» (negocio-6; secciones/dinero › regla 30): «Registrar devolución» (el reembolso) pide por qué devuelve el
// cliente: Talla, Defecto, No era lo que esperaba u Otro (con Otro, la nota es obligatoria). La tarjeta «Devoluciones» lo
// muestra. En una base en memoria (no toca la base local).

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    (require database_path('migrations/2026_09_28_120000_create_order_refunds_table.php'))->up();
    (require database_path('migrations/2026_12_15_230000_add_return_reasons.php'))->up();

    $this->vendedora = PedidosBase::rol('Vendedor', 'Vendedora 31', 31);
    $this->master = PedidosBase::rol('Master', 'Master');
    PedidosBase::pedidoEn('Entregado', ['id' => 601, 'name' => '#601', 'agent_id' => 31, 'current_total_price' => 40]);
});

it('sin motivo no se registra, y con «Otro» pide escribirlo', function () {
    Sanctum::actingAs($this->vendedora);

    $this->postJson('/api/orders/601/refunds', ['amount_usd' => 20])->assertStatus(422)->assertJsonPath('message', 'Elige por qué devuelve el cliente.');
    $this->postJson('/api/orders/601/refunds', ['amount_usd' => 20, 'reason' => 'otro'])->assertStatus(422)->assertJsonPath('message', 'Escribe el motivo del reembolso.');
    $this->postJson('/api/orders/601/refunds', ['amount_usd' => 20, 'reason' => 'cualquiera'])->assertStatus(422)->assertJsonPath('message', 'Elige por qué devuelve el cliente.');

    expect(DB::table('order_refunds')->count())->toBe(0);
});

it('con el motivo queda registrado, en el historial y en la tarjeta «Devoluciones»', function () {
    Sanctum::actingAs($this->vendedora);

    $this->postJson('/api/orders/601/refunds', ['amount_usd' => 20, 'reason' => 'no_esperado'])->assertOk()
        ->assertJsonPath('data.refund.reason_label', 'No era lo que esperaba');

    expect(DB::table('order_refunds')->value('reason'))->toBe('no_esperado')
        ->and((float) DB::table('orders')->where('id', 601)->value('refunded_usd'))->toBe(20.0)
        ->and(DB::table('order_activity_logs')->where('order_id', 601)->value('description'))->toContain('Motivo: No era lo que esperaba');
    $this->getJson('/api/orders/601/refunds')->assertOk()
        ->assertJsonPath('data.refunds.0.reason', 'no_esperado')
        ->assertJsonPath('data.refunds.0.reason_label', 'No era lo que esperaba');
});

it('el Master también elige el motivo, y «Otro» guarda lo que escribió', function () {
    Sanctum::actingAs($this->master);

    $this->postJson('/api/orders/601/refunds', ['amount_usd' => 10, 'reason' => 'otro', 'notes' => 'Llegó tarde y ya no lo quería'])->assertOk();
    expect(DB::table('order_refunds')->value('reason'))->toBe('otro')
        ->and(DB::table('order_activity_logs')->where('order_id', 601)->value('description'))->toContain('Motivo: Otro («Llegó tarde y ya no lo quería»)');
});

it('«Pérdidas» lee los cambios creados y los reembolsos registrados en el período, con el filtro de producto', function () {
    Schema::table('order_financials', function ($t) {
        $t->date('created_date')->nullable();
        $t->unsignedBigInteger('city_id')->nullable();
        $t->unsignedBigInteger('product_id')->nullable();
    });
    DB::table('products')->insert([['id' => 60, 'title' => 'Comprimax', 'showable_name' => null], ['id' => 70, 'title' => 'Releev', 'showable_name' => 'Releev Gel']]);
    $pedido = fn (int $id, int $product, array $extra = []) => [DB::table('orders')->insert($extra + ['id' => $id, 'name' => "#{$id}", 'status_id' => PedidosBase::estado('Entregado'),
        'shop_id' => 1, 'created_at' => '2026-12-10 10:00:00', 'updated_at' => '2026-12-10 10:00:00']),
        DB::table('order_financials')->insert(['order_id' => $id, 'created_date' => substr($extra['created_at'] ?? '2026-12-10', 0, 10), 'product_id' => $product])];
    $pedido(701, 60, ['is_exchange' => true, 'exchange_reason' => 'talla']);
    $pedido(702, 70, ['is_exchange' => true]); // de antes: sin motivo
    $pedido(703, 60, ['is_exchange' => true, 'exchange_reason' => 'defecto', 'created_at' => '2026-11-01 10:00:00']); // de otro mes
    $pedido(704, 60, ['created_at' => '2026-11-20 10:00:00']); // vendido el mes pasado, reembolsado en el período
    DB::table('order_refunds')->insert(['order_id' => 704, 'amount_usd' => 10, 'refunded_at' => '2026-12-11', 'reason' => 'no_esperado', 'user_id' => 31]);

    $now = Carbon\CarbonImmutable::parse('2026-12-15 10:00:00');
    $period = App\Services\Metrics\Period::fromPreset('custom', '2026-12-01', '2026-12-14', $now);
    $reader = app(App\Services\Metrics\Readers\OrderFactsReader::class);

    expect($reader->returnsWhy($period, new App\Services\Metrics\Filters()))->toBe([
        'exchanges' => [['product' => 'Comprimax', 'reason' => 'talla'], ['product' => 'Releev Gel', 'reason' => null]],
        'refunds' => [['product' => 'Comprimax', 'reason' => 'no_esperado']],
    ]);
    expect($reader->returnsWhy($period, new App\Services\Metrics\Filters(productId: 70)))->toBe([
        'exchanges' => [['product' => 'Releev Gel', 'reason' => null]],
        'refunds' => [],
    ]);
});

<?php

use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Inventory\CustodyCases;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// Plan «.238» (inventario-3 y negocio-6; dueño, 14/12/2026): la orden de cambio pide el motivo, revisa el stock como cualquier
// pedido (lo que está en revisión no cuenta) y anota la talla que devuelve el cliente; la pieza que devuelve entra con esa
// talla y, si fue por talla, vuelve a la venta. Pregunta 1 (la recomendada): con «Por devolver», la agencia igual sube la foto
// de la pieza antes de confirmarla. En una base en memoria (no toca la base local); n8n es de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes
    PedidosBase::esquema();
    PedidosBase::fingir(true); // con los observers: el stock se aparta al crear las líneas y la pieza entra al entregarse
    Schema::table('order_products', function ($t) {
        $t->string('name')->nullable();
        $t->string('size')->nullable();
        $t->string('image')->nullable();
        $t->text('description')->nullable();
        $t->string('product_number')->nullable();
        $t->boolean('is_upsell')->default(false);
        $t->unsignedBigInteger('upsell_user_id')->nullable();
    });
    Schema::table('product_variants', fn ($t) => $t->string('key')->nullable());
    Schema::table('whatsapp_conversations', fn ($t) => $t->string('conversation_bucket')->nullable()); // al entregarse se cierra el chat
    (require database_path('migrations/2026_12_15_230000_add_return_reasons.php'))->up();
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up();
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->agencia = PedidosBase::rol('Agencia', 'PYP', 4);
    $this->vendedora = PedidosBase::rol('Vendedor', 'Gigi', 31);
    $this->gerente = PedidosBase::rol('Gerente', 'Gerente');
    $this->master = PedidosBase::rol('Master', 'Master');

    DB::table('warehouses')->insert([
        ['id' => 1, 'user_id' => null, 'name' => 'Almacén Principal', 'is_main' => true, 'is_active' => true],
        ['id' => 2, 'user_id' => 4, 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'is_active' => true],
    ]);
    DB::table('products')->insert([['id' => 60, 'title' => 'Comprimax', 'name' => 'Comprimax'], ['id' => 70, 'title' => 'Releev', 'name' => 'Releev']]);
    DB::table('product_variants')->insert([
        ['id' => 601, 'product_id' => 60, 'title' => 'M', 'key' => 'm', 'is_active' => true],
        ['id' => 602, 'product_id' => 60, 'title' => 'L', 'key' => 'l', 'is_active' => true],
        ['id' => 603, 'product_id' => 60, 'title' => '2XL', 'key' => '2xl', 'is_active' => true],
        ['id' => 604, 'product_id' => 60, 'title' => 'XL', 'key' => 'xl', 'is_active' => true],
    ]);
    // PYP: 14 Comprimax (6 en revisión, todas 2XL) y ningún Releev
    DB::table('inventories')->insert([
        ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 14, 'defective_stock' => 6],
        ['warehouse_id' => 2, 'product_id' => 70, 'quantity' => 0, 'defective_stock' => 0],
    ]);
    DB::table('inventory_variants')->insert([
        ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 3, 'defective_stock' => 0],
        ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5, 'defective_stock' => 0],
        ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 603, 'quantity' => 6, 'defective_stock' => 6],
        ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 604, 'quantity' => 0, 'defective_stock' => 0],
    ]);

    cbEntregada(55529, [[60, 603, 'Comprimax - 2XL']]);
    cbEntregada(55530, [[60, 601, 'Comprimax - M']]);
    cbEntregada(55531, [[60, 601, 'Comprimax - M'], [70, null, 'Releev']]);
    cbEntregada(55532, [[60, 604, 'Comprimax - XL']]);
});

afterEach(fn () => Carbon::setTestNow());

/** Una orden entregada de Gigi en PYP con sus líneas [[producto, talla, nombre]]. */
function cbEntregada(int $id, array $lineas): Order
{
    PedidosBase::pedidoEn('Entregado', ['id' => $id, 'name' => "#{$id}", 'agent_id' => 31, 'agency_id' => 4]);
    foreach ($lineas as [$producto, $talla, $nombre]) {
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $producto, 'variant_id' => $talla, 'quantity' => 1,
            'title' => $producto === 60 ? 'Comprimax' : 'Releev', 'name' => $nombre, 'showable_name' => $nombre,
            'size' => $talla ? DB::table('product_variants')->where('id', $talla)->value('title') : null]);
    }

    return Order::find($id);
}

/** [total, en revisión] de una talla (o del producto) en PYP. */
function cbStock(?int $talla = null, int $producto = 60): array
{
    $row = $talla
        ? DB::table('inventory_variants')->where('warehouse_id', 2)->where('variant_id', $talla)->first()
        : DB::table('inventories')->where('warehouse_id', 2)->where('product_id', $producto)->first();

    return [(int) $row->quantity, (int) $row->defective_stock];
}

function cbCambio($test, int $orden, array $body)
{
    return $test->postJson("/api/orders/{$orden}/create-return", ['type' => 'cambio'] + $body);
}

/** La orden de cambio de esa orden pasa a «Entregado» (como en el sistema: con sus observers). */
function cbEntregar(int $orden): Order
{
    $cambio = Order::where('parent_order_id', $orden)->where('is_exchange', true)->firstOrFail();
    $cambio->update(['status_id' => PedidosBase::estado('Entregado')]);

    return $cambio->fresh();
}

function cbLinea(int $opId, int $devuelve, int $llevaN): array
{
    return ['order_product_id' => $opId, 'returned_variant_id' => $devuelve, 'variant_id' => $llevaN];
}

it('(a) la vendedora no crea el cambio si en la agencia esa talla está toda en revisión, y lo dice', function () {
    Sanctum::actingAs($this->vendedora);

    cbCambio($this, 55529, ['reason' => 'defecto'])->assertStatus(422)
        ->assertJsonPath('stock_problem', true)->assertJsonPath('can_force', false)
        ->assertJsonPath('message', 'No alcanza el stock para el cambio en Bodega Agencia: PYP: Comprimax (2XL): hay 0 para vender (6 en revisión). Elige otra talla, revisa las piezas en revisión o mándale mercancía a esa agencia.');

    expect(Order::where('is_exchange', true)->count())->toBe(0)
        ->and(cbStock(603))->toBe([6, 6]);
});

it('(b) el Admin ve «Crear igual» y, si lo elige, el cambio nace y la talla queda en negativo, con el historial', function () {
    Sanctum::actingAs($this->admin);

    cbCambio($this, 55532, ['reason' => 'defecto'])->assertStatus(422)->assertJsonPath('can_force', true);
    expect(Order::where('is_exchange', true)->count())->toBe(0);

    cbCambio($this, 55532, ['reason' => 'defecto', 'force' => true])->assertOk();
    $cambio = Order::where('parent_order_id', 55532)->firstOrFail();
    expect(cbStock(604))->toBe([-1, 0])
        ->and(DB::table('order_activity_logs')->where('order_id', $cambio->id)->where('description', 'like', '%«Crear igual»%')->exists())->toBeTrue();
});

it('(c) por talla: devuelve 2XL y se lleva L; el nombre dice la nueva, y al entregarse la 2XL vuelve sola a la venta', function () {
    Sanctum::actingAs($this->vendedora);
    $op = (int) DB::table('order_products')->where('order_id', 55529)->value('id');

    cbCambio($this, 55529, ['reason' => 'talla', 'lines' => [cbLinea($op, 603, 602)]])->assertOk();

    $cambio = Order::where('parent_order_id', 55529)->firstOrFail();
    $linea = DB::table('order_products')->where('order_id', $cambio->id)->first();
    expect($cambio->exchange_reason)->toBe('talla')
        ->and($cambio->name)->toBe('#55529 (CAMBIO)')
        ->and((int) $linea->variant_id)->toBe(602)->and($linea->size)->toBe('L')->and((int) $linea->returned_variant_id)->toBe(603)
        ->and($linea->showable_name)->toBe('Comprimax - L')->and($linea->name)->toBe('Comprimax - L')
        ->and(cbStock(602))->toBe([4, 0])
        ->and(DB::table('order_activity_logs')->where('order_id', $cambio->id)
            ->where('description', 'Orden de cambio creada desde orden #55529. Motivo: Talla (devuelve 2XL, se lleva L).')->exists())->toBeTrue();
    // n8n se entera del cambio como siempre, una vez
    Http::assertSent(fn ($r) => str_contains($r->url(), 'n8n.prueba') && (int) ($r['data']['id'] ?? 0) === (int) $cambio->id);

    // La ficha de la orden de cambio lee la talla que devuelve
    expect(App\Models\OrderProduct::where('order_id', $cambio->id)->first()->returnedVariant?->title)->toBe('2XL');

    cbEntregar(55529);

    expect(cbStock(603))->toBe([7, 6]) // entró una 2XL y volvió a la venta: 1 para vender
        ->and(cbStock(602))->toBe([4, 0])
        ->and(cbStock())->toBe([14, 6]);
    $entrada = DB::table('inventory_movements')->where('reference_type', 'DefectivePickup')->get();
    expect($entrada)->toHaveCount(1)->and((int) $entrada[0]->variant_id)->toBe(603)->and($entrada[0]->size)->toBe('2XL');
    $ajuste = DB::table('inventory_movements')->where('reference_type', 'DefectiveReview')->get();
    expect($ajuste)->toHaveCount(1)
        ->and($ajuste[0]->notes)->toStartWith('Pieza que el cliente devolvió por talla')
        ->and($ajuste[0]->notes)->toContain('(Old: 14, New: 14)')
        ->and($ajuste[0]->notes)->not->toContain('defectuosa')
        ->and(DB::table('order_activity_logs')->where('action', 'system_error')->pluck('description')->all())->toBe([]);
});

it('(d) por talla con la misma talla, o un producto con tallas sin elegirlas, no se crea', function () {
    Sanctum::actingAs($this->vendedora);
    $op = (int) DB::table('order_products')->where('order_id', 55530)->value('id');

    cbCambio($this, 55530, ['reason' => 'talla'])->assertStatus(422)->assertJsonPath('message', 'Si el cambio es por talla, elige la talla nueva que se lleva.');
    cbCambio($this, 55530, ['reason' => 'talla', 'lines' => [cbLinea($op, 601, 601)]])->assertStatus(422)
        ->assertJsonPath('message', 'Si el cambio es por talla, elige la talla nueva que se lleva.');
    cbCambio($this, 55530, ['reason' => 'defecto', 'lines' => [['order_product_id' => $op]]])->assertStatus(422)
        ->assertJsonPath('message', 'Elige la talla que devuelve y la que se lleva.');
    cbCambio($this, 55530, ['reason' => 'talla', 'lines' => [cbLinea($op, 601, 70)]])->assertStatus(422)
        ->assertJsonPath('message', 'Esa talla no es de ese producto.');

    expect(Order::where('is_exchange', true)->count())->toBe(0);
});

it('(e) por defecto: aparta la misma talla y al entregarse la pieza queda en revisión, sin cambiar el nombre', function () {
    Sanctum::actingAs($this->vendedora);

    cbCambio($this, 55530, ['reason' => 'defecto'])->assertOk();
    expect(cbStock(601))->toBe([2, 0]);

    $cambio = cbEntregar(55530);
    expect(cbStock(601))->toBe([3, 1]) // 2 para vender
        ->and(DB::table('inventory_movements')->where('reference_type', 'DefectiveReview')->count())->toBe(0)
        ->and(DB::table('order_products')->where('order_id', $cambio->id)->value('showable_name'))->toBe('Comprimax - M');
});

it('(f) con dos productos y uno sin stock, se crea solo con el que se cambia', function () {
    Sanctum::actingAs($this->vendedora);

    cbCambio($this, 55531, ['reason' => 'defecto'])->assertStatus(422)
        ->assertJsonPath('message', 'No alcanza el stock para el cambio en Bodega Agencia: PYP: Releev: hay 0 para vender. Elige otra talla, revisa las piezas en revisión o mándale mercancía a esa agencia.');

    $m = (int) DB::table('order_products')->where('order_id', 55531)->where('product_id', 60)->value('id');
    cbCambio($this, 55531, ['reason' => 'defecto', 'lines' => [cbLinea($m, 601, 601)]])->assertOk();
    $cambio = Order::where('parent_order_id', 55531)->firstOrFail();
    expect(DB::table('order_products')->where('order_id', $cambio->id)->count())->toBe(1);
});

it('(g) sin motivo, o con «Otro» sin escribirlo, no se crea', function () {
    Sanctum::actingAs($this->vendedora);

    cbCambio($this, 55530, [])->assertStatus(422)->assertJsonPath('message', 'Elige por qué cambia el cliente.');
    cbCambio($this, 55530, ['reason' => 'otro'])->assertStatus(422)->assertJsonPath('message', 'Escribe el motivo del cambio.');
    cbCambio($this, 55530, ['reason' => 'otro', 'reason_note' => '   '])->assertStatus(422)->assertJsonPath('message', 'Escribe el motivo del cambio.');

    cbCambio($this, 55530, ['reason' => 'otro', 'reason_note' => 'Le quedó chico el modelo'])->assertOk();
    $cambio = Order::where('parent_order_id', 55530)->firstOrFail();
    expect($cambio->exchange_reason_note)->toBe('Le quedó chico el modelo');
});

it('(h) con «Por devolver»: la pieza por talla queda por devolver, «Revisar» no la toca, y al confirmarla (con su foto) vuelve a la venta', function () {
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDays(3)->format('Y-m-d H:i:s'));
    Sanctum::actingAs($this->vendedora);
    $op = (int) DB::table('order_products')->where('order_id', 55529)->value('id');
    cbCambio($this, 55529, ['reason' => 'talla', 'lines' => [cbLinea($op, 603, 602)]])->assertOk();
    cbEntregar(55529);

    expect(cbStock(603))->toBe([7, 7]);
    $case = CustodyCase::where('kind', 'exchange')->firstOrFail();
    expect((int) $case->variant_id)->toBe(603)->and($case->why)->toBe('Pieza que el cliente devolvió por talla')->and($case->status)->toBe('pending');

    Sanctum::actingAs($this->admin);
    $this->postJson('/api/inventory/defective/resolve', ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 603, 'quantity' => 7, 'action' => 'restock'])
        ->assertStatus(422)->assertJsonPath('message', '1 de esas piezas están «Por devolver» o esperan tu decisión: las confirma la agencia en su Kanban, o las decides tú en «Piezas en la calle». Para revisar hay 6.');

    // Pregunta 1 (la recomendada): sin foto, la agencia no la confirma, aunque sea por talla
    $custody = app(CustodyCases::class);
    expect($custody->arrive($case->fresh(), 1, false, 4))->toBe(['ok' => false, 'message' => 'Toma una foto de la pieza que se retiró en el cambio antes de confirmarla.']);
    DB::table('custody_cases')->where('id', $case->id)->update(['photo_path' => 'custody/foto.jpg', 'photo_at' => now()]);

    expect($custody->arrive($case->fresh(), 1, false, 4))->toBe(['ok' => true, 'message' => 'Listo: vuelve a la venta.'])
        ->and(cbStock(603))->toBe([7, 6])
        ->and(DB::table('inventory_movements')->where('reference_type', 'DefectiveReview')->value('notes'))->toStartWith('Pieza que el cliente devolvió por talla: 1 de Comprimax (2XL) llegó a la agencia');

    expect($custody->undo($case->fresh(), 4)['ok'])->toBeTrue()
        ->and(cbStock(603))->toBe([7, 7]);
});

it('(h2) con «Por devolver», la pieza de un cambio por defecto confirmada sigue en revisión', function () {
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDays(3)->format('Y-m-d H:i:s'));
    Sanctum::actingAs($this->vendedora);
    cbCambio($this, 55530, ['reason' => 'defecto'])->assertOk();
    cbEntregar(55530);
    $case = CustodyCase::where('kind', 'exchange')->firstOrFail();
    DB::table('custody_cases')->where('id', $case->id)->update(['photo_path' => 'custody/foto.jpg', 'photo_at' => now()]);

    expect(app(CustodyCases::class)->arrive($case->fresh(), 1, false, 4))->toBe(['ok' => true, 'message' => 'Listo: queda en revisión (la revisa el dueño).'])
        ->and(cbStock(601))->toBe([3, 1]);
});

it('(i) un cambio de antes (sin motivo) entra en revisión con la talla de su línea, como siempre', function () {
    $id = DB::table('orders')->insertGetId(['order_id' => 9000055530, 'name' => '#55530 (CAMBIO)', 'client_id' => null, 'shop_id' => 1,
        'status_id' => PedidosBase::estado('Asignar a agencia'), 'agency_id' => 4, 'agent_id' => 31, 'is_exchange' => true, 'parent_order_id' => 55530,
        'created_at' => now(), 'updated_at' => now()]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 1, 'title' => 'Comprimax', 'size' => 'M']);

    Order::find($id)->update(['status_id' => PedidosBase::estado('Entregado')]);

    expect(cbStock(601))->toBe([3, 1]) // no se apartó al crearla (se escribió directo) y entró una en revisión
        ->and(DB::table('inventory_movements')->where('reference_type', 'DefectiveReview')->count())->toBe(0);
});

it('(j) el Gerente crea cambios; la agencia y el Master no (como hoy)', function () {
    Sanctum::actingAs($this->gerente);
    cbCambio($this, 55530, ['reason' => 'no_esperado'])->assertOk();

    Sanctum::actingAs($this->agencia);
    cbCambio($this, 55532, ['reason' => 'defecto'])->assertForbidden()->assertJsonPath('message', 'No autorizado');
    Sanctum::actingAs($this->master);
    cbCambio($this, 55532, ['reason' => 'defecto'])->assertForbidden()->assertJsonPath('message', 'No autorizado');
});

// Revisión del plan «.238»

it('(k) por talla, cada producto elegido tiene que cambiar de talla: el Releev sin cambiar no pasa', function () {
    Sanctum::actingAs($this->vendedora);
    DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 70)->update(['quantity' => 3]); // hay Releev
    $m = (int) DB::table('order_products')->where('order_id', 55531)->where('product_id', 60)->value('id');
    $r = (int) DB::table('order_products')->where('order_id', 55531)->where('product_id', 70)->value('id');

    cbCambio($this, 55531, ['reason' => 'talla', 'lines' => [cbLinea($m, 601, 602), ['order_product_id' => $r, 'quantity' => 1]]])->assertStatus(422)
        ->assertJsonPath('message', 'En un cambio por talla, cada producto que se cambia tiene que cambiar de talla: desmarca los demás.');
    expect(Order::where('is_exchange', true)->count())->toBe(0);

    // Solo la Comprimax, sí
    cbCambio($this, 55531, ['reason' => 'talla', 'lines' => [cbLinea($m, 601, 602)]])->assertOk();
    $cambio = Order::where('parent_order_id', 55531)->firstOrFail();
    expect(DB::table('order_products')->where('order_id', $cambio->id)->pluck('product_id')->map(fn ($p) => (int) $p)->all())->toBe([60]);
});

it('(l) no se cambian más piezas de las que compró el cliente, ni una línea quitada de la orden', function () {
    Sanctum::actingAs($this->vendedora);
    $op = (int) DB::table('order_products')->where('order_id', 55530)->value('id');

    // La misma línea dos veces: el cliente compró 1
    cbCambio($this, 55530, ['reason' => 'talla', 'lines' => [cbLinea($op, 601, 602), cbLinea($op, 601, 602)]])->assertStatus(422)
        ->assertJsonPath('message', 'De ese producto la orden tiene 1 y elegiste 2: no se cambian más piezas de las que compró el cliente.');

    // Una línea en 0 (se quitó de la orden)
    DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 70)->update(['quantity' => 3]);
    $r = (int) DB::table('order_products')->where('order_id', 55531)->where('product_id', 70)->value('id');
    DB::table('order_products')->where('id', $r)->update(['quantity' => 0]);
    cbCambio($this, 55531, ['reason' => 'defecto', 'lines' => [['order_product_id' => $r, 'quantity' => 1]]])->assertStatus(422)
        ->assertJsonPath('message', 'Ese producto se quitó de la orden (quedó en 0): desmárcalo.');
    expect(Order::where('is_exchange', true)->count())->toBe(0);

    // De 2 M, una a L y otra igual: la misma línea dos veces, sin pasarse, sí
    DB::table('order_products')->where('id', $op)->update(['quantity' => 2]);
    cbCambio($this, 55530, ['reason' => 'no_esperado', 'lines' => [cbLinea($op, 601, 602) + ['quantity' => 1], cbLinea($op, 601, 601) + ['quantity' => 1]]])->assertOk();
    $cambio = Order::where('parent_order_id', 55530)->firstOrFail();
    expect(DB::table('order_products')->where('order_id', $cambio->id)->orderBy('id')->pluck('variant_id')->map(fn ($v) => (int) $v)->all())->toBe([602, 601]);
});

it('(m) un cambio de antes con la talla cambiada en la línea: la pieza vuelve con la talla que compró el cliente', function () {
    // «Por devolver» encendido, como en el real. Antes la vendedora creaba el cambio con la 2XL y después le ponía L a la línea
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDays(3)->format('Y-m-d H:i:s'));
    $id = DB::table('orders')->insertGetId(['order_id' => 9000055529, 'name' => '#55529 (CAMBIO)', 'client_id' => null, 'shop_id' => 1,
        'status_id' => PedidosBase::estado('Asignar a agencia'), 'agency_id' => 4, 'agent_id' => 31, 'is_exchange' => true, 'parent_order_id' => 55529,
        'created_at' => now(), 'updated_at' => now()]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 1, 'title' => 'Comprimax', 'size' => 'L']);

    Order::find($id)->update(['status_id' => PedidosBase::estado('Entregado')]);

    expect(cbStock(603))->toBe([7, 7]) // la 2XL que devolvió, «Por devolver» (en revisión): sin motivo no vuelve sola a la venta
        ->and(cbStock(602))->toBe([4, 0]) // la L que se llevó
        ->and((int) DB::table('inventory_movements')->where('reference_type', 'DefectivePickup')->value('variant_id'))->toBe(603);
    $case = CustodyCase::where('kind', 'exchange')->firstOrFail();
    expect((int) $case->variant_id)->toBe(603)->and(CustodyCases::restocksOnArrival($case))->toBeFalse();
});

it('(m2) un cambio de antes de una orden con dos tallas del mismo producto entra con la talla de su línea, como antes', function () {
    cbEntregada(55533, [[60, 601, 'Comprimax - M'], [60, 604, 'Comprimax - XL']]);
    $id = DB::table('orders')->insertGetId(['order_id' => 9000055533, 'name' => '#55533 (CAMBIO)', 'client_id' => null, 'shop_id' => 1,
        'status_id' => PedidosBase::estado('Asignar a agencia'), 'agency_id' => 4, 'agent_id' => 31, 'is_exchange' => true, 'parent_order_id' => 55533,
        'created_at' => now(), 'updated_at' => now()]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 1, 'title' => 'Comprimax', 'size' => 'L']);

    Order::find($id)->update(['status_id' => PedidosBase::estado('Entregado')]);

    expect(cbStock(602))->toBe([5, 1]) // no se sabe cuál devolvió: la de la línea (salió 1 L y entró 1 L en revisión)
        ->and(cbStock(601))->toBe([3, 0])->and(cbStock(604))->toBe([0, 0]);
});

it('(n) un producto agregado después a un cambio por talla no vuelve solo a la venta: queda en revisión', function () {
    Sanctum::actingAs($this->vendedora);
    $m = (int) DB::table('order_products')->where('order_id', 55531)->where('product_id', 60)->value('id');
    cbCambio($this, 55531, ['reason' => 'talla', 'lines' => [cbLinea($m, 601, 602)]])->assertOk();
    $cambio = Order::where('parent_order_id', 55531)->firstOrFail();
    // Como «Agregar producto» en la orden de cambio: sin la talla que devuelve
    DB::table('order_products')->insert(['order_id' => $cambio->id, 'product_id' => 70, 'variant_id' => null, 'quantity' => 1, 'title' => 'Releev', 'price' => 0]);

    cbEntregar(55531);

    expect(cbStock(601))->toBe([4, 0]) // la M que devolvió por talla vuelve a la venta
        ->and(cbStock(null, 70))->toBe([0, 1]) // el Releev: salió uno (el nuevo) y entró el devuelto, en revisión
        ->and(DB::table('inventory_movements')->where('reference_type', 'DefectiveReview')->count())->toBe(1)
        ->and(DB::table('order_activity_logs')->where('order_id', $cambio->id)->where('description', 'like', 'Stock: la agencia retiró 2 pieza(s): 1 que el cliente devolvió por talla%')->exists())->toBeTrue();
});

it('(n2) con «Por devolver», solo la pieza de la línea que cambió de talla vuelve a la venta al confirmarla', function () {
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDays(3)->format('Y-m-d H:i:s'));
    Sanctum::actingAs($this->vendedora);
    $m = (int) DB::table('order_products')->where('order_id', 55531)->where('product_id', 60)->value('id');
    cbCambio($this, 55531, ['reason' => 'talla', 'lines' => [cbLinea($m, 601, 602)]])->assertOk();
    $cambio = Order::where('parent_order_id', 55531)->firstOrFail();
    DB::table('order_products')->insert(['order_id' => $cambio->id, 'product_id' => 70, 'variant_id' => null, 'quantity' => 1, 'title' => 'Releev', 'price' => 0]);

    cbEntregar(55531);

    $cases = CustodyCase::where('kind', 'exchange')->get()->keyBy('product_id');
    expect(CustodyCases::restocksOnArrival($cases[60]))->toBeTrue()
        ->and(CustodyCases::restocksOnArrival($cases[70]))->toBeFalse()
        ->and($cases[70]->why)->toBe('Pieza defectuosa que se retiró en el cambio');

    // Si después le vuelven a poner su misma talla a la línea, ya no es un cambio de talla
    DB::table('order_products')->where('order_id', $cambio->id)->where('product_id', 60)->update(['variant_id' => 601]);
    expect(CustodyCases::restocksOnArrival($cases[60]))->toBeFalse();
});

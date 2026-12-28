<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\Warehouse;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\DeliveredQuestions;
use App\Services\Inventory\InventoryPause;
use App\Services\Inventory\InventoryReset;
use App\Services\Inventory\ReadyToStart;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase;
use Tests\Support\PedidosBase;

// «¿Se lo entregaron al cliente?» (dueño, 26/12/2026; Inventory\DeliveredQuestions): el cierre ya no manda a «Llamado 1» la novedad que salió
// con el motorizado. Con el flujo de verdad: el controlador, los observers, el cierre y el conteo.

beforeEach(function () {
    Carbon::setTestNow('2026-12-29 10:00:00');
    ComprobantesBase::esquema();
    PedidosBase::fingir(true);
    Schema::create('order_delivery_routes', function ($t) {
        $t->id();
        foreach (['order_id', 'agency_id', 'warehouse_id', 'city_id', 'agency_tariff_id', 'agency_tariff_range_id', 'distance_approved_by', 'created_by'] as $c) {
            $t->unsignedBigInteger($c)->nullable();
        }
        foreach (['origin_lat', 'origin_lng', 'destination_lat', 'destination_lng'] as $c) {
            $t->decimal($c, 10, 7)->nullable();
        }
        $t->text('maps_url')->nullable();
        $t->unsignedInteger('distance_meters')->nullable();
        $t->decimal('distance_km', 10, 3)->nullable();
        $t->date('tariff_date');
        $t->decimal('expected_cost', 10, 2)->nullable();
        $t->string('calculation_status');
        $t->string('error')->nullable();
        $t->unsignedSmallInteger('attempts')->default(0);
        foreach (['last_attempt_at', 'calculated_at', 'superseded_at', 'distance_approved_at'] as $c) {
            $t->timestamp($c)->nullable();
        }
        $t->boolean('is_active')->default(true);
        $t->string('reason');
        $t->boolean('requires_review')->default(false);
        $t->string('review_note')->nullable();
        $t->timestamps();
    });
    foreach (['2026_12_05_210000_create_custody_cases_table', '2026_12_14_171035_add_owed_to_custody_cases', '2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases',
        '2026_12_05_235000_create_stock_counts'] as $m) {
        (require database_path("migrations/{$m}.php"))->up();
    }
    if (!Schema::hasColumn('custody_cases', 'rider_name')) {
        Schema::table('custody_cases', fn ($t) => $t->string('rider_name')->nullable());
    }
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    $this->agencia = PedidosBase::rol('Agencia', 'PYP', 10);
    $this->otra = PedidosBase::rol('Agencia', 'Dalgo', 11);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    PedidosBase::stock(10, 50, 20);
    Schema::table('warehouses', fn ($t) => $t->string('code')->nullable());
    Schema::table('whatsapp_conversations', fn ($t) => $t->string('conversation_bucket')->nullable());
    DB::table('warehouses')->insert(['code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_active' => true]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
});

afterEach(fn () => Carbon::setTestNow());

function pcPasa($test, Order $order, string $status, array $extra = [])
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status] + $extra);
}

/** «Sí, se entregó». */
function pcEntrega($test, Order $order): void
{
    $res = pcPasa($test, $order->fresh(), 'Entregado');
    expect($res->status() . ' ' . ($res->status() === 200 ? '' : $res->json('message')))->toBe('200 ');
}

/** Un pedido de Gigi que salió con Pedro y volvió como novedad. */
function pcNovedad($test, string $type = 'No atendió', array $lineas = [[50, 1]]): Order
{
    Sanctum::actingAs($test->agencia);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10, 'agent_id' => 7, 'payment_receipt' => 'recibo.jpg']);
    foreach ($lineas as [$product, $n]) {
        PedidosBase::linea($order, $product, $n);
    }
    pcPasa($test, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
    pcPasa($test, $order->fresh(), 'En ruta', ['rider_name' => 'Pedro'])->assertOk();
    pcPasa($test, $order->fresh(), 'Novedades', ['novedad_type' => $type, 'novedad_description' => 'algo pasó'])->assertOk();

    return $order->fresh();
}

/** El cierre del 29 a las 11:30 p. m. y, si se pide, el inventario del 30 a las 7:00 a. m. */
function pcCierre(bool $abrir = true): array
{
    Setting::set(InventoryReset::SETTING, ['close_at' => '2026-12-29 23:30:00', 'count_at' => '2026-12-30 07:00:00', 'due_at' => '2026-12-30 20:00:00']);
    Carbon::setTestNow('2026-12-29 23:30:00');
    $done = app(InventoryReset::class)->release();
    Setting::set(InventoryReset::STATE, ['key' => '2026-12-29 23:30', 'closed_at' => '2026-12-29 23:30:00']);
    if ($abrir) {
        Carbon::setTestNow('2026-12-30 07:00:00');
        expect(app(InventoryReset::class)->openCounts(Carbon::parse('2026-12-30 20:00:00')))->toBe(1);
        Setting::set(InventoryReset::STATE, ['key' => '2026-12-29 23:30', 'closed_at' => '2026-12-29 23:30:00', 'opened_at' => '2026-12-30 07:00:00']);
        Carbon::setTestNow('2026-12-30 08:00:00');
    }

    return $done;
}

function pcEstado(Order $order): string
{
    return PedidosBase::ESTADOS[(int) $order->fresh()->status_id];
}

function pcStock(int $product = 50): array
{
    $row = DB::table('inventories')->where('product_id', $product)->first();

    return [(int) $row->quantity, (int) $row->defective_stock];
}

function pcNo($test, Order $order, string $condition = 'good')
{
    $lines = CustodyCase::where('order_id', $order->id)->whereIn('status', CustodyCases::OPEN)->pluck('id')->map(fn ($id) => ['case_id' => $id, 'condition' => $condition])->all();

    return $test->postJson("/api/stock-counts/ready/orders/{$order->id}", ['answer' => 'no', 'lines' => $lines]);
}

function pcPreguntas(): array
{
    return app(ReadyToStart::class)->steps(10)['questions'] ?? [];
}

it('el cierre deja en su estado la novedad que salió, y manda a «Llamado 1» la que nunca salió', function () {
    $salio = pcNovedad($this);
    $adentro = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10, 'agent_id' => 7]);
    PedidosBase::linea($adentro, 50);
    $adentro->refresh()->update(['received_at' => now()]);
    $done = pcCierre();
    expect($done)->toMatchArray(['asked' => 1, 'failed' => 0])->and(pcEstado($salio))->toBe('Novedades')->and(pcEstado($adentro))->toBe('Llamado 1')
        ->and((int) $adentro->fresh()->agent_id)->toBe(7)
        ->and(DB::table('order_activity_logs')->where('order_id', $salio->id)->where('action', 'inventory_reset')->value('description'))->toContain('Falta que la agencia diga si se entregó')
        ->and(pcPreguntas())->toHaveCount(1)->and(pcPreguntas()[0])->toMatchArray(['order_id' => $salio->id, 'rider' => 'Pedro', 'payment_first' => false, 'with_rider' => false]);
});

it('«Sí, se entregó»: pasa a «Entregado» sin mover stock, con una sola carrera y sin avisarle a n8n', function (string $desde) {
    $order = pcNovedad($this);
    if ($desde === 'Novedad Solucionada') {
        $order->update(['status_id' => PedidosBase::estado($desde)]);
    }
    pcCierre();
    $antes = pcStock();
    $trips = DB::table('agency_trips')->where('order_id', $order->id)->count();
    $sent = count(Http::recorded());
    Sanctum::actingAs($this->agencia);
    pcEntrega($this, $order);
    expect(pcEstado($order))->toBe('Entregado')->and(pcStock())->toBe($antes)->and($trips)->toBe(1)
        ->and(DB::table('agency_trips')->where('order_id', $order->id)->count())->toBe(1)
        ->and(count(Http::recorded()))->toBe($sent)->and(pcPreguntas())->toBe([])
        ->and(CustodyCase::where('order_id', $order->id)->sole()->status)->toBe('delivered');
    // Un segundo toque no cambia nada
    pcPasa($this, $order->fresh(), 'Entregado');
    expect(DB::table('agency_trips')->where('order_id', $order->id)->count())->toBe(1)->and(pcStock())->toBe($antes);
})->with(['Novedades', 'Novedad Solucionada']);

it('«No, la mercancía volvió»: entra a la bodega, el pedido vuelve a Gigi en «Llamado 1» y a n8n no le llega nada', function () {
    $order = pcNovedad($this, 'No atendió', [[50, 2]]);
    pcCierre();
    expect(pcStock())->toBe([18, 0]);
    $sent = count(Http::recorded());
    Sanctum::actingAs($this->agencia);
    pcNo($this, $order)->assertOk();
    expect(pcEstado($order))->toBe('Llamado 1')->and((int) $order->fresh()->agent_id)->toBe(7)->and(pcStock())->toBe([20, 0])
        ->and(count(Http::recorded()))->toBe($sent)->and(pcPreguntas())->toBe([])
        ->and(CustodyCase::where('order_id', $order->id)->whereIn('status', CustodyCases::OPEN)->count())->toBe(0);
    pcNo($this, $order)->assertStatus(422);
    expect(pcStock())->toBe([20, 0]);
});

it('con talla y dos productos: cada pieza vuelve a su lugar, y el «Sí» no mueve ninguna', function (string $answer) {
    DB::table('product_variants')->insert(['id' => 601, 'product_id' => 60, 'title' => 'S']);
    $w = PedidosBase::stock(10, 60, 5);
    DB::table('inventory_variants')->insert(['warehouse_id' => $w, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5]);
    $talla = fn () => (int) DB::table('inventory_variants')->where('variant_id', 601)->value('quantity');
    Sanctum::actingAs($this->agencia);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10, 'agent_id' => 7, 'payment_receipt' => 'recibo.jpg']);
    PedidosBase::linea($order, 50);
    PedidosBase::linea($order, 60, 2);
    DB::table('order_products')->where('product_id', 60)->update(['variant_id' => 601]);
    pcPasa($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
    pcPasa($this, $order->fresh(), 'En ruta', ['rider_name' => 'Pedro'])->assertOk();
    pcPasa($this, $order->fresh(), 'Novedades', ['novedad_type' => 'No atendió', 'novedad_description' => 'algo pasó'])->assertOk();
    pcCierre();
    expect(pcPreguntas())->toHaveCount(1)->and(pcPreguntas()[0]['pieces'])->toHaveCount(2)->and($talla())->toBe(3)
        ->and(app(StockCounts::class)->expected($w))->toMatchArray(['50|0' => 19, '60|601' => 3]);
    Sanctum::actingAs($this->agencia);
    $answer === 'no' ? pcNo($this, $order)->assertOk() : pcEntrega($this, $order);
    expect($talla())->toBe($answer === 'no' ? 5 : 3)->and(pcStock(60)[0])->toBe($answer === 'no' ? 5 : 3)->and(pcStock())->toBe([$answer === 'no' ? 20 : 19, 0])->and(pcPreguntas())->toBe([]);
})->with(['no', 'yes']);

it('la que volvió mala pide su foto; con ella queda apartada y el pedido no toma otra', function () {
    $order = pcNovedad($this);
    pcCierre();
    Sanctum::actingAs($this->agencia);
    pcNo($this, $order, 'bad')->assertStatus(422)->assertJson(['message' => 'Toma una foto de la pieza mala antes de confirmarla.']);
    expect(pcEstado($order))->toBe('Novedades');
    \Illuminate\Support\Facades\Storage::fake(CustodyCases::PHOTO_DISK);
    $case = CustodyCase::where('order_id', $order->id)->sole();
    $this->post("/api/custody/cases/{$case->id}/photo", ['photo' => \Illuminate\Http\UploadedFile::fake()->create('mala.jpg', 20, 'image/jpeg')], ['Accept' => 'application/json'])->assertOk();
    pcNo($this, $order, 'bad')->assertOk();
    expect(pcEstado($order))->toBe('Llamado 1')->and(pcStock())->toBe([20, 1])->and(pcPreguntas())->toBe([]);
});

it('«La tiene el motorizado»: sigue pendiente, la agencia no queda en orden y después puede contestar', function () {
    $order = pcNovedad($this);
    pcCierre();
    Sanctum::actingAs($this->agencia);
    foreach ([1, 2] as $toque) {
        $this->postJson("/api/stock-counts/ready/orders/{$order->id}", ['answer' => 'rider'])->assertOk();
    }
    expect(pcPreguntas()[0]['with_rider'])->toBeTrue()->and(app(InventoryPause::class)->agencies())->toContain(10)->and(pcEstado($order))->toBe('Novedades');
    pcNo($this, $order)->assertOk();
    expect(pcPreguntas())->toBe([])->and(pcStock())->toBe([20, 0]);
});

it('no se firma con una pregunta sin contestar, y contando lo que hay ni sobra ni falta', function () {
    [$si, $no, $moto] = [pcNovedad($this), pcNovedad($this), pcNovedad($this)];
    pcCierre();
    $count = StockCount::where('agency_id', 10)->sole();
    $key = '50|0';
    expect(app(StockCounts::class)->expected((int) $count->warehouse_id)[$key])->toBe(17)
        ->and(fn () => app(StockCounts::class)->submit($count, [['product_id' => 50, 'variant_id' => null, 'quantity' => 18]], 10, null))->toThrow(ValidationException::class, 'Primero dinos si se entregaron 3 pedidos');
    Sanctum::actingAs($this->agencia);
    pcEntrega($this, $si);
    pcNo($this, $no)->assertOk();
    $this->postJson("/api/stock-counts/ready/orders/{$moto->id}", ['answer' => 'rider'])->assertOk();
    expect(app(StockCounts::class)->expected((int) $count->warehouse_id)[$key])->toBe(18);
    app(StockCounts::class)->submit($count->fresh(), [['product_id' => 50, 'variant_id' => null, 'quantity' => 18]], 10, null);
    expect($count->fresh()->status)->toBe('accepted')->and(pcStock())->toBe([18, 0]);
    // Lo que traía el motorizado entra después de firmar
    pcNo($this, $moto)->assertOk();
    expect(pcStock())->toBe([19, 0]);
});

it('mientras espera, la vendedora no lo cancela, no lo reprograma ni lo envía; sí corrige la novedad', function (bool $abrir) {
    $order = pcNovedad($this);
    pcCierre($abrir);
    $grupo = PedidosBase::rol('Gerente');
    foreach ([$this->gigi, $grupo] as $user) {
        Sanctum::actingAs($user);
        foreach (['Cancelado', 'Programado para otro dia', 'Asignar a agencia', 'Llamado 1'] as $to) {
            pcPasa($this, $order->fresh(), $to, ['reason' => 'el cliente no quiere', 'cancellation_reason' => 'el cliente no quiere'])->assertStatus(422);
        }
        $this->postJson("/api/orders/{$order->id}/postpone", ['scheduled_for' => now()->addDay()->format('Y-m-d H:i:s'), 'reason' => 'mañana'])->assertStatus(422);
    }
    expect(pcEstado($order))->toBe('Novedades');
    Sanctum::actingAs($this->gigi);
    $menu = collect($this->getJson("/api/orders/{$order->id}/available-statuses")->json())->flatten()->all();
    expect($menu)->not->toContain('Cancelado');
})->with([false, true]);

it('si el cliente cambió la forma de pago, primero la corrige la vendedora; se le avisa una sola vez', function () {
    $order = pcNovedad($this, 'Cambió método de pago');
    pcCierre();
    Sanctum::actingAs($this->agencia);
    expect(pcPreguntas()[0]['payment_first'])->toBeTrue();
    pcPasa($this, $order, 'Entregado')->assertStatus(422)->assertJson(['payment_first' => true]);
    pcPasa($this, $order, 'Entregado')->assertStatus(422);
    \Illuminate\Support\Facades\Notification::assertSentToTimes($this->gigi, \App\Notifications\CustodyReminderNotification::class, 1);
    $order->fresh()->update(['status_id' => PedidosBase::estado('Novedad Solucionada')]);
    pcEntrega($this, $order);
    expect(pcEstado($order))->toBe('Entregado');
});

it('la pieza se contesta solo en la pregunta; otra agencia no puede, y la agencia sin inventario abierto sigue como siempre', function () {
    $order = pcNovedad($this);
    $case = CustodyCase::where('order_id', $order->id)->sole();
    Sanctum::actingAs($this->agencia);
    pcPasa($this, $order, 'Entregado')->assertStatus(422)->assertJsonMissing(['payment_first' => true]); // sin cierre, la regla de siempre
    $this->postJson("/api/stock-counts/ready/orders/{$order->id}", ['answer' => 'rider'])->assertStatus(422);
    pcCierre();
    expect(app(CustodyCases::class)->morning(10)['pieces'])->toBe([]);
    $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $case->id, 'qty' => 1, 'condition' => 'good']]])->assertStatus(422);
    Sanctum::actingAs($this->otra);
    $this->postJson("/api/stock-counts/ready/orders/{$order->id}", ['answer' => 'rider'])->assertStatus(422);
    expect(app(DeliveredQuestions::class)->waitingMany([$order->id]))->toBe([$order->id => 10]);
});

it('la novedad que salió después de abrir el inventario sigue como siempre', function () {
    pcCierre();
    $order = pcNovedadDespues($this);
    expect(app(DeliveredQuestions::class)->waitingMany([$order->id]))->toBe([]);
});

function pcNovedadDespues($test): Order
{
    app(ReadyToStart::class)->allow(10, 'prueba', 1); // recibe órdenes
    $order = pcNovedad($test);
    StockCount::query()->update(['status' => 'open']);

    return $order;
}

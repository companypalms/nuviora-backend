<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\CustodyStatement;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Watch\Watchman;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .207 (dueño, 05/12/2026: "necesito que el agente de ia vea cualquier cosa sospechosa y me haga un reporte en mi calendario.
// la idea es que el inventario funcione perfecto y él se asegure de eso"): el vigilante del inventario.

beforeEach(function () {
    Carbon::setTestNow('2026-12-12 19:30:00'); // sábado
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'),
        $t->boolean('is_active')->default(true), $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('warehouse_types', fn ($t) => [$t->id(), $t->string('code'), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_type_id')->default(1), $t->unsignedBigInteger('user_id')->nullable(),
        $t->unsignedBigInteger('city_id')->nullable(), $t->string('code')->unique(), $t->string('name'), $t->boolean('is_active')->default(true), $t->boolean('is_main')->default(false), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0),
        $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id'),
        $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->unsignedBigInteger('from_warehouse_id')->nullable(), $t->unsignedBigInteger('to_warehouse_id')->nullable(), $t->integer('quantity'), $t->string('size')->nullable(),
        $t->string('movement_type'), $t->string('status')->default('completed'), $t->string('reference_type')->nullable(), $t->unsignedBigInteger('reference_id')->nullable(),
        $t->unsignedBigInteger('user_id')->nullable(), $t->text('notes')->nullable(), $t->json('details')->nullable(), $t->string('reason')->nullable(),
        $t->unsignedBigInteger('trip_id')->nullable(), $t->timestamps()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamp('created_at')->nullable()]);
    Schema::create('inventory_transfers', fn ($t) => [$t->id(), $t->unsignedBigInteger('from_warehouse_id'), $t->unsignedBigInteger('to_warehouse_id'),
        $t->string('status')->default('pending'), $t->unsignedBigInteger('purchase_id')->nullable(), $t->string('notes', 500)->nullable(),
        $t->timestamp('dispatched_at')->nullable(), $t->unsignedBigInteger('dispatched_by')->nullable(), $t->timestamp('received_at')->nullable(),
        $t->unsignedBigInteger('received_by')->nullable(), $t->timestamp('cancelled_at')->nullable(), $t->unsignedBigInteger('cancelled_by')->nullable(),
        $t->string('cancel_reason', 500)->nullable(), $t->unsignedBigInteger('created_by')->nullable(), $t->timestamps()]);
    Schema::create('inventory_transfer_lines', fn ($t) => [$t->id(), $t->unsignedBigInteger('transfer_id'), $t->unsignedBigInteger('product_id'),
        $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('quantity'), $t->unsignedBigInteger('dispatch_movement_id')->nullable(),
        $t->unsignedBigInteger('receive_movement_id')->nullable(), $t->timestamps()]);
    Schema::create('suppliers', fn ($t) => [$t->id(), $t->string('name'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('inventory_purchases', fn ($t) => [$t->id(), $t->unsignedBigInteger('supplier_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('warehouse_id'),
        $t->integer('quantity'), $t->decimal('total_amount', 14, 2), $t->string('currency', 5), $t->decimal('rate', 14, 4)->default(1), $t->decimal('total_usd', 14, 2),
        $t->decimal('unit_cost_usd', 14, 4), $t->string('payment_type', 10)->nullable(), $t->timestamp('purchased_at')->nullable(), $t->date('due_date')->nullable(),
        $t->string('terms', 500)->nullable(), $t->string('receipt_path')->nullable(), $t->text('notes')->nullable(), $t->unsignedBigInteger('created_by')->nullable(),
        $t->string('status', 20)->default('received'), $t->date('expected_at')->nullable(), $t->timestamp('received_at')->nullable(), $t->integer('expected_quantity')->nullable(),
        $t->decimal('expected_total_amount', 14, 2)->nullable(), $t->json('expected_variants')->nullable(), $t->timestamp('cancelled_at')->nullable(),
        $t->unsignedBigInteger('cancelled_by')->nullable(), $t->string('cancel_reason', 500)->nullable(), $t->timestamps()]);
    Schema::create('accounts_payable', fn ($t) => [$t->id(), $t->string('payee_type', 20), $t->unsignedBigInteger('supplier_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->string('payee_name')->nullable(), $t->string('source_type', 30)->nullable(), $t->unsignedBigInteger('source_id')->nullable(), $t->string('description'),
        $t->string('currency', 5), $t->decimal('amount', 14, 2), $t->decimal('rate', 14, 4)->default(1), $t->decimal('amount_usd', 14, 2), $t->decimal('paid_amount', 14, 2)->default(0),
        $t->decimal('paid_usd', 14, 2)->default(0), $t->date('issued_at'), $t->date('due_date')->nullable(), $t->string('terms', 500)->nullable(),
        $t->unsignedBigInteger('created_by')->nullable(), $t->timestamps()]);
    Schema::create('financial_audit_logs', fn ($t) => [$t->id(), $t->string('action', 40), $t->string('subject_type', 40), $t->unsignedBigInteger('subject_id')->nullable(),
        $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamp('created_at')->nullable()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->unsignedBigInteger('warehouse_id')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->integer('quantity')->default(1), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    Schema::create('logistics_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('rider_id')->nullable(),
        $t->unsignedBigInteger('pickup_rider_id')->nullable(), $t->timestamp('departed_at')->nullable(), $t->string('status')->nullable(), $t->timestamps()]);
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id'), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
        $t->boolean('was_unassigned')->default(false), $t->boolean('was_reassigned')->default(false), $t->unsignedBigInteger('previous_seller_id')->nullable(),
        $t->text('description')->nullable(), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up(); // .202
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up(); // revisión de la .224: lo que el motorizado todavía debe
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    (require database_path('migrations/2026_12_05_230000_add_signed_receipts.php'))->up();         // .204
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up();         // .205
    Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->date('period_start'), $t->date('period_end'),
        $t->string('status', 24)->default('pendiente_archivo'), $t->unsignedInteger('trips_count')->default(0), $t->decimal('expected_total', 12, 2)->nullable(),
        $t->decimal('reported_total', 12, 2)->nullable(), $t->decimal('final_approved_total', 12, 2)->nullable(), $t->decimal('manual_total', 12, 2)->nullable(),
        $t->string('manual_reason')->nullable(), $t->json('summary')->nullable(), $t->string('processing_error', 500)->nullable(), $t->timestamp('uploaded_at')->nullable(),
        $t->timestamp('processed_at')->nullable(), $t->timestamp('approved_at')->nullable(), $t->unsignedBigInteger('approved_by')->nullable(), $t->timestamp('paid_at')->nullable(),
        $t->unsignedBigInteger('paid_by')->nullable(), $t->decimal('payment_amount', 12, 2)->nullable(), $t->date('payment_date')->nullable(),
        $t->string('payment_method', 60)->nullable(), $t->string('payment_reference', 120)->nullable(), $t->string('payment_receipt_path')->nullable(), $t->timestamps()]);
    Schema::table('accounts_payable', fn ($t) => [$t->timestamp('voided_at')->nullable(), $t->string('void_reason')->nullable()]);
    Schema::create('delivery_audit_logs', fn ($t) => [$t->id(), $t->string('action'), $t->string('subject_type'), $t->unsignedBigInteger('subject_id')->nullable(),
        $t->json('before')->nullable(), $t->json('after')->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();
    (require database_path('migrations/2026_12_05_235800_create_custody_watch.php'))->up();
    (require database_path('migrations/2026_12_05_235900_create_custody_learning.php'))->up(); // .208
    Schema::create('whatsapp_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('order_id')->nullable(),
        $t->text('body')->nullable(), $t->boolean('is_from_client')->default(true), $t->string('message_type')->nullable(), $t->timestamps()]);

    foreach (['Nuevo', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Cancelado', 'Rechazado'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 4, 'description' => 'Agencia']]);
    // PYP trabaja de lunes a sábado de 9 a 7; el domingo no
    $week = json_encode(array_fill_keys(range(1, 6), ['09:00', '19:00']) + [7 => null]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'email' => 'a@x', 'role_id' => 1, 'agency_schedule' => null], ['id' => 4, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 4, 'agency_schedule' => $week],
        ['id' => 5, 'names' => 'Dalgo', 'email' => 'd@x', 'role_id' => 4, 'agency_schedule' => null]]);
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 2, 'code' => 'AGENCY'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true, 'user_id' => null, 'city_id' => null],
        ['id' => 2, 'warehouse_type_id' => 2, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'user_id' => 4, 'city_id' => 1],
        ['id' => 3, 'warehouse_type_id' => 2, 'code' => 'AG-DALGO', 'name' => 'Bodega Agencia: Dalgo', 'is_main' => false, 'user_id' => 5, 'city_id' => 2],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'user_id' => null, 'city_id' => null],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo', 'price' => 25], ['id' => 60, 'title' => 'Comprimax', 'price' => 40], ['id' => 70, 'title' => 'Releev', 'price' => 30]]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    // PYP: 20 Solo Brillo, 10 Comprimax (5 S y 5 M) y Releev en 0; el principal, 30 Solo Brillo. Con sus entradas (el libro cuadra)
    DB::table('inventories')->insert([['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 10],
        ['warehouse_id' => 2, 'product_id' => 70, 'quantity' => 0], ['warehouse_id' => 1, 'product_id' => 50, 'quantity' => 30]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5]]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 2, 'quantity' => 10, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 50, 'to_warehouse_id' => 1, 'quantity' => 30, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
    ]);
    Setting::set(PuntoCero::SETTING, now()->subDays(3)->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de PYP que salió con el motorizado hace $dias días (y, si $volvio, volvió: un caso «Por devolver»). */
function vgSalio(int $id, int $dias, bool $volvio = false): void
{
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $volvio ? 7 : 4, 'agency_id' => 4]);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'from_status_id' => 2, 'to_status_id' => 3, 'created_at' => now()->subDays($dias), 'updated_at' => now()->subDays($dias)]);
    if ($volvio) {
        DB::table('custody_cases')->insert(['kind' => 'return', 'order_id' => $id, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1,
            'status' => 'returned', 'quantity_back' => 1, 'why' => 'Rechazado en la puerta', 'left_at' => now()->subDays($dias), 'created_at' => now()->subDays($dias), 'updated_at' => now()]);
    }
}

/** Lo que contesta la IA de mentira, según qué le preguntan. */
function vgIa(array $entrega = ['veredicto' => 'entregado_probable', 'frase' => 'gracias, ya me llegó', 'confianza' => 0.9]): void
{
    config(['services.openai.key' => 'clave-de-prueba']);
    Http::fake(['api.openai.com/*' => function (HttpRequest $r) use ($entrega) {
        $answer = match ($r['text']['format']['name']) {
            'revision_entrega' => $entrega,
            'reporte_inventario' => ['resumen' => 'Hay una posible entrega no reportada en PYP.', 'hallazgos' => [
                ['gravedad' => 'alta', 'titulo' => 'Posible entrega no reportada', 'prueba' => 'El cliente escribió «ya me llegó».', 'que_hacer' => 'Llama a PYP.']]],
            default => ['texto' => 'Faltan piezas.'],
        };

        return Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($answer)]]]]]);
    }]);
}

describe('las señales con números', function () {
    it('muchos rechazos después de salir, contra lo normal de la agencia', function () {
        foreach (range(1, 10) as $i) {
            vgSalio(100 + $i, 30, $i === 1);                // antes: 1 de 10 volvía
        }
        foreach (range(1, 6) as $i) {
            vgSalio(200 + $i, 2, $i <= 3);                  // esta semana: 3 de 6
        }
        app(Watchman::class)->signals();
        $a = DB::table('custody_alerts')->where('kind', 'post_street_returns')->first();
        expect($a)->not->toBeNull()
            ->and($a->title)->toBe('PYP: 50 % de lo que salió con el motorizado volvió esta semana (lo normal suyo es 10 %)')
            ->and(json_decode($a->evidence, true)['lines'][0])->toBe('Esta semana salieron 6 pedidos con el motorizado y 3 volvieron (rechazados o cancelados).');
        expect(app(Watchman::class)->signals())->toBe(0);   // la misma no se repite
    });

    it('una entrega que después se cambió y un conteo firmado demasiado rápido', function () {
        DB::table('orders')->insert(['id' => 300, 'name' => '#300', 'status_id' => 6, 'agency_id' => 4]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 300, 'from_status_id' => 5, 'to_status_id' => 6, 'user_id' => 4, 'created_at' => now()->subDay(), 'updated_at' => now()]);
        $c = StockCount::create(['warehouse_id' => 2, 'agency_id' => 4, 'kind' => 'weekly', 'status' => 'accepted', 'started_at' => now()->subMinutes(30),
            'submitted_at' => now()->subMinutes(30)->addSeconds(12)]);
        foreach (range(1, 12) as $i) {
            $c->lines()->create(['product_id' => 50, 'variant_id' => null]);
        }
        app(Watchman::class)->signals();
        expect(DB::table('custody_alerts')->pluck('kind')->sort()->values()->all())->toBe(['delivered_changed', 'fast_count'])
            ->and(DB::table('custody_alerts')->where('kind', 'fast_count')->value('title'))->toBe('PYP: firmó un conteo de 12 casillas en 12 segundos');
    });

    it('el mismo producto que falta en dos conteos', function () {
        foreach ([1, 2] as $count) {
            DB::table('custody_cases')->insert(['kind' => 'count_short', 'count_id' => $count, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 60, 'variant_id' => 601,
                'quantity' => 1, 'status' => 'missing', 'created_at' => now()->subDays(3 * $count), 'updated_at' => now()]);
        }
        app(Watchman::class)->signals();
        expect(DB::table('custody_alerts')->where('kind', 'repeat_shortage')->value('title'))->toBe('PYP: Comprimax (talla S) faltó en 2 conteos (2 piezas)');
    });
});

describe('la IA lee las conversaciones de lo que volvió', function () {
    beforeEach(function () {
        vgSalio(400, 1, true);
        DB::table('whatsapp_messages')->insert([
            ['order_id' => 400, 'body' => 'gracias, ya me llegó. Mi número es 0414-555-1234', 'is_from_client' => true, 'created_at' => now()->subHours(20), 'updated_at' => now()],
        ]);
    });

    it('si el cliente dice que lo recibió: «Posible entrega no reportada», con su frase y sin su teléfono', function () {
        vgIa();
        expect(app(Watchman::class)->conversations())->toBe(['checked' => 1, 'alerts' => 1]);
        $a = DB::table('custody_alerts')->where('kind', 'delivered_unreported')->first();
        expect($a->title)->toContain('el pedido #400 se marcó «Rechazado» pero el cliente escribió que lo recibió')
            ->and(json_decode($a->evidence, true)['quote'])->toBe('gracias, ya me llegó')
            ->and($a->score)->toBe(90);
        Http::assertSent(fn (HttpRequest $r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), '[teléfono]') && !str_contains(json_encode($r->data()), '555-1234'));
        expect(app(Watchman::class)->conversations())->toBe(['checked' => 0, 'alerts' => 0]);   // cada pedido una sola vez
    });

    it('respeta el tope del día y sin clave no hace nada', function () {
        vgSalio(401, 1, true);
        DB::table('whatsapp_messages')->insert(['order_id' => 401, 'body' => 'no lo quiero', 'is_from_client' => true, 'created_at' => now()->subHours(20), 'updated_at' => now()]);
        vgIa(['veredicto' => 'no_entregado', 'frase' => 'no lo quiero', 'confianza' => 0.9]);
        Setting::set(Watchman::SETTING_AI_DAILY, 1);
        expect(app(Watchman::class)->conversations()['checked'])->toBe(1)
            ->and(DB::table('custody_alerts')->count())->toBe(0);
        config(['services.openai.key' => '']);
        Setting::set(Watchman::SETTING_AI_DAILY, 40);
        expect(app(Watchman::class)->conversations())->toBe(['checked' => 0, 'alerts' => 0]);
    });
});

describe('el reporte de la mañana', function () {
    it('sin IA se arma con los números y sale en «Tu día»', function () {
        DB::table('custody_alerts')->insert(['kind' => 'fast_count', 'fingerprint' => 'x', 'agency_id' => 4, 'title' => 'PYP: firmó un conteo de 40 casillas en 30 segundos',
            'evidence' => json_encode(['lines' => []]), 'score' => 70, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        $r = app(Watchman::class)->report();
        expect([$r['verdict'], $r['source']])->toBe(['atencion', 'numbers'])
            ->and($r['findings'][0]['titulo'])->toBe('PYP: firmó un conteo de 40 casillas en 30 segundos');
        $o = ReminderRules::occurrence('inventory_watch', now()->toDateString(), now()->toDateString(), ['inventory_watch' => Watchman::today()]);
        expect($o['title'])->toBe('Vigilante del inventario: 1 cosa para revisar')
            ->and($o['lines'][0]['value'])->toBe('Revisar');
    });

    it('con IA lo escribe la IA; sin nada raro, «todo en orden»', function () {
        expect(app(Watchman::class)->report()['verdict'])->toBe('bien');
        $o = ReminderRules::occurrence('inventory_watch', now()->toDateString(), now()->toDateString(), ['inventory_watch' => Watchman::today()]);
        expect($o['title'])->toBe('Vigilante del inventario: todo en orden');
        vgIa();
        $r = app(Watchman::class)->report();
        expect([$r['verdict'], $r['source'], $r['summary']])->toBe(['grave', 'ai', 'Hay una posible entrega no reportada en PYP.']);
    });
});

it('el dueño marca «Es real» o «Falsa alarma»; el vigilante se apaga; y nunca mueve stock', function () {
    vgSalio(300, 1);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 300, 'from_status_id' => 5, 'to_status_id' => 6, 'created_at' => now()->subHour(), 'updated_at' => now()]);
    $movements = DB::table('inventory_movements')->count();
    app(Watchman::class)->run();
    expect(DB::table('inventory_movements')->count())->toBe($movements);
    $id = DB::table('custody_alerts')->value('id');
    $this->postJson("/api/inventory-watch/alerts/{$id}/decide", ['status' => 'false_alarm'])->assertOk();
    $this->postJson("/api/inventory-watch/alerts/{$id}/decide", ['status' => 'real'])->assertStatus(422);
    expect($this->getJson('/api/inventory-watch')->assertOk()->json('data.decided.0.status'))->toBe('false_alarm');

    $this->postJson('/api/inventory-watch/toggle', ['enabled' => false])->assertOk();
    expect(Watchman::enabled())->toBeFalse()->and(app(Watchman::class)->run()['verdict'])->toBeNull();
});

it('el justificante trae el faltante en palabras simples', function () {
    app(\App\Services\Inventory\StockCounts::class)->verify(2, [50], 'owner', 1);
    $c = app(\App\Services\Inventory\StockCounts::class)->requestSpot(2, [50]);
    $c = app(\App\Services\Inventory\StockCounts::class)->submit($c, [['product_id' => 50, 'variant_id' => null, 'quantity' => 18]], 4, null);
    $c = app(\App\Services\Inventory\StockCounts::class)->submit($c, [['product_id' => 50, 'variant_id' => null, 'quantity' => 18]], 4, null);
    app(\App\Services\Inventory\StockCounts::class)->accept($c, 1);
    $s = app(CustodyStatement::class)->forCase(CustodyCase::where('kind', 'count_short')->firstOrFail());
    expect($s['explanation'])->toBe('Faltan 2 de Solo Brillo en PYP. Desde el saldo firmado (20) entraron 0 y salieron 0: tenía que haber 20 y la agencia contó 18.');
});

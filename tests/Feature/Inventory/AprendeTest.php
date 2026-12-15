<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Watch\Learner;
use App\Services\Inventory\Watch\Watchman;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .208 (dueño, 05/12/2026, «apruebo»): el sistema aprende de las decisiones del dueño, calcula el riesgo de cada agencia y
// producto, propone el conteo sorpresa de los miércoles (que el dueño aprueba) y escribe la radiografía de los lunes.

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
    (require database_path('migrations/2026_12_05_235900_create_custody_learning.php'))->up();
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

function apAlerta(string $kind, string $status, int $score = 50, ?int $product = null): int
{
    static $n = 0;
    $n++;

    return DB::table('custody_alerts')->insertGetId(['kind' => $kind, 'fingerprint' => "ap{$n}", 'agency_id' => 4, 'product_id' => $product, 'title' => "{$kind} {$n}",
        'evidence' => json_encode(['lines' => []]), 'score' => $score, 'status' => $status, 'decided_at' => $status === 'open' ? null : now(),
        'created_at' => now()->subDays(2), 'updated_at' => now()]);
}

function apFalta(int $product, int $qty, int $count): void
{
    DB::table('custody_cases')->insert(['kind' => 'count_short', 'count_id' => $count, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => $product,
        'quantity' => $qty, 'status' => 'missing', 'why' => "Conteo #{$count}", 'created_at' => now()->subDays(5), 'updated_at' => now()]);
}

it('aprende de «Es real» y «Falsa alarma»: ordena las alertas y anota lo que pasó con las parecidas', function () {
    foreach (range(1, 4) as $i) {
        apAlerta('fast_count', 'false_alarm');
    }
    apAlerta('delivered_unreported', 'real');
    apAlerta('delivered_unreported', 'real');
    $fast = apAlerta('fast_count', 'open', 70);
    $deliv = apAlerta('delivered_unreported', 'open', 60);

    $w = Learner::weights();
    expect($w['4|fast_count']['weight'])->toBe(0.17)->and($w['4|delivered_unreported']['weight'])->toBe(0.75);
    $ranked = Learner::rank(DB::table('custody_alerts')->where('status', 'open')->get());
    expect($ranked->pluck('id')->all())->toBe([$deliv, $fast])
        ->and($ranked[1]->learned)->toBe('De 4 parecidas, 4 fueron falsa alarma.')
        ->and($this->getJson('/api/inventory-watch')->json('data.open.1.learned'))->toBe('De 4 parecidas, 4 fueron falsa alarma.');
});

it('el riesgo de la agencia y de cada producto, con el porqué', function () {
    apFalta(50, 2, 1);
    apAlerta('repeat_shortage', 'real', 80, 60);
    app(Learner::class)->risk();
    $agency = Learner::agencyLevel(4);
    expect($agency['score'])->toBe(15)
        ->and($agency['level'])->toBe('bajo')
        ->and($agency['parts'])->toBe(['Faltantes de 8 semanas: $50,00 (2 piezas)', 'Alertas que resultaron reales: 1']);
    $products = DB::table('custody_risk_scores')->where('agency_id', 4)->where('product_id', '>', 0)->pluck('score', 'product_id');
    expect((int) $products[50])->toBe(28)          // faltaron 2 (20) + nunca se contó (8)
        ->and((int) $products[60])->toBe(23);      // una alerta real (15) + nunca se contó (8)
});

it('el miércoles propone el conteo sorpresa; solo se cuenta si el dueño lo aprueba', function () {
    apFalta(50, 2, 1);
    Carbon::setTestNow('2026-12-16 05:30:00');                   // miércoles
    $out = app(Learner::class)->run();
    expect($out['proposals'])->toBe(1);
    $p = Learner::pendingProposals();
    expect($p)->toHaveCount(1)
        ->and(array_column($p[0]['products'], 'product'))->toBe(['Solo Brillo', 'Comprimax'])
        ->and(StockCount::count())->toBe(0);
    $o = ReminderRules::occurrence('surprise_count', now()->toDateString(), now()->toDateString(), ['surprise_count' => $p]);
    expect($o['title'])->toBe('Conteo sorpresa: 1 agencia por aprobar');

    $this->postJson("/api/inventory-watch/proposals/{$p[0]['id']}/approve")->assertOk();
    $c = StockCount::firstOrFail();
    expect([$c->kind, $c->note])->toBe(['spot', 'Conteo sorpresa'])
        ->and($c->lines()->distinct()->pluck('product_id')->sort()->values()->all())->toBe([50, 60]);
    $this->postJson("/api/inventory-watch/proposals/{$p[0]['id']}/approve")->assertStatus(422);
    expect(app(Learner::class)->proposeSurprise())->toBe(0);    // una por semana
});

it('el lunes, la radiografía de cada agencia (sin IA, con los números; con IA, la escribe la IA)', function () {
    apFalta(50, 2, 1);
    Carbon::setTestNow('2026-12-14 05:30:00');                   // lunes
    expect(app(Learner::class)->run()['radiographies'])->toBe(2);
    $r = Learner::latestRadiographies()[4];
    expect($r['source'])->toBe('numbers')
        ->and($r['content']['que_pasa'])->toBe('PYP: riesgo bajo (Faltantes de 8 semanas: $50,00 (2 piezas)).')
        ->and($r['content']['se_repite'])->toBe('Faltaron: Solo Brillo (2).');
    $o = ReminderRules::occurrence('inventory_radiography', now()->toDateString(), now()->toDateString(), ['inventory_radiography' => Learner::latestRadiographies()]);
    expect($o['title'])->toBe('Radiografía de las agencias de esta semana')->and($o['lines'])->toHaveCount(2);

    DB::table('custody_radiographies')->delete();
    config(['services.openai.key' => 'clave-de-prueba']);
    Http::fake(['api.openai.com/*' => fn (HttpRequest $req) => Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text',
        'text' => json_encode(['que_pasa' => 'PYP pierde Solo Brillo.', 'se_repite' => 'Solo Brillo.', 'que_hacer' => ['Cuenta Solo Brillo el miércoles.'],
            'propuestas' => ['Bajar el plazo de devolución de PYP a 2 horas.']])]]]]])]);
    app(Learner::class)->radiographies();
    $r = Learner::latestRadiographies()[4];
    expect([$r['source'], $r['content']['propuestas'][0]])->toBe(['ai', 'Bajar el plazo de devolución de PYP a 2 horas.']);
});

it('con el vigilante apagado no aprende ni propone, y nunca cambia una regla', function () {
    Setting::set(Watchman::SETTING_ENABLED, '0');
    Carbon::setTestNow('2026-12-16 05:30:00');
    expect(app(Learner::class)->run())->toBe(['risk' => 0, 'proposals' => 0, 'radiographies' => 0]);
    Setting::set(Watchman::SETTING_ENABLED, '1');
    $settings = DB::table('settings')->count();
    app(Learner::class)->run();
    expect(DB::table('settings')->count())->toBe($settings);
});

it('S8: la radiografía le pasa a la IA lo que el dueño decidió de cada alerta, sin el nombre del motorizado', function () {
    DB::table('custody_alerts')->insert(['kind' => 'rider_returns', 'fingerprint' => 'rider_returns|4|pedro', 'agency_id' => 4,
        'title' => 'PYP · Pedro: 60 % de sus salidas no se entregaron esta semana', 'evidence' => json_encode(['lines' => [], 'riders' => ['Pedro']]),
        'score' => 80, 'status' => 'real', 'note' => 'Lo hablé con PYP', 'created_at' => now()->subDays(2), 'updated_at' => now()]);
    expect(app(Learner::class)->agencyFacts(4, 2, 'PYP')['alertas_de_8_semanas'])->toBe([[
        'que' => 'PYP · [motorizado]: 60 % de sus salidas no se entregaron esta semana', 'decision_del_dueno' => 'es real', 'nota' => 'Lo hablé con PYP',
    ]]);
});

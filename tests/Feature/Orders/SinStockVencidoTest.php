<?php

use App\Models\Order;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\OrderStock;
use App\Services\Metrics\Rules\LossRules;
use App\Services\Metrics\Team\SellerKpis;
use App\Services\Orders\Cancellations;
use App\Services\Orders\StaleSinStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

// .198 (dueño, 04/12/2026): lo que lleva más de 30 días en "Sin Stock" se cancela solo (no se borra); lo que ya pagó, no.

beforeEach(function () {
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('users', fn ($t) => [$t->id(), $t->unsignedBigInteger('role_id')->nullable(), $t->string('names')->nullable(), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id'), $t->unsignedBigInteger('agent_id')->nullable(),
        $t->timestamp('prepaid_at')->nullable(), $t->timestamp('received_at')->nullable(), $t->timestamp('scheduled_for')->nullable(), $t->boolean('is_return')->default(false), $t->boolean('is_exchange')->default(false),
        $t->timestamp('cancelled_at')->nullable(), $t->boolean('courier_shipment')->nullable(), $t->decimal('current_total_price', 10, 2)->default(0), $t->string('payment_receipt')->nullable()->default('foto.jpg'), $t->timestamps()]);
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id'), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
        $t->boolean('was_unassigned')->default(false), $t->boolean('was_reassigned')->default(false), $t->unsignedBigInteger('previous_seller_id')->nullable(),
        $t->text('description')->nullable(), $t->timestamps()]);
    Schema::create('order_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('method')->default('PAGOMOVIL'), $t->decimal('amount', 10, 2), $t->timestamps()]);
    Schema::create('order_cancellations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(), $t->text('reason'),
        $t->string('category')->nullable(), $t->string('source')->nullable(), $t->string('status')->default('pending'), $t->unsignedBigInteger('reviewed_by')->nullable(),
        $t->timestamp('reviewed_at')->nullable(), $t->unsignedBigInteger('previous_status_id')->nullable(), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    Schema::create('order_postponements', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->timestamp('scheduled_for')->nullable()]);
    Schema::create('storefront_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('payment')]);
    Schema::create('receipt_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('status'), $t->timestamp('reviewed_at')->nullable()]);
    Schema::create('order_updates', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id'), $t->text('message'), $t->timestamps()]);
    Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->unique(), $t->timestamp('stale_at')->nullable()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->string('title')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(1), $t->timestamps()]);

    DB::table('statuses')->insert([['id' => 1, 'description' => 'Sin Stock'], ['id' => 2, 'description' => 'Cancelado'], ['id' => 3, 'description' => 'Nuevo']]);
    DB::table('roles')->insert(['id' => 1, 'description' => 'Admin']);
    DB::table('users')->insert([['id' => 1, 'role_id' => 1, 'names' => 'Dueño'], ['id' => 7, 'role_id' => null, 'names' => 'Gigi']]);
    DB::table('products')->insert(['id' => 50, 'showable_name' => 'Cervimax']);
    $this->mock(OrderStock::class)->shouldReceive('sync')->andReturn([]);
    Http::fake();
});

/** Un pedido en "Sin Stock" que entró hace $dias días (con su registro, o sin él y actualizado hace $dias días). */
function enSinStockHace(int $id, int $dias, array $extra = [], bool $conRegistro = true): void
{
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => 1, 'agent_id' => 7, 'created_at' => now()->subDays(90), 'updated_at' => now()->subDays($dias)] + $extra);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 50]);
    if ($conRegistro) {
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'from_status_id' => 3, 'to_status_id' => 1, 'created_at' => now()->subDays($dias)]);
    }
}

it('cancela lo que lleva más de 30 días en Sin Stock y deja lo demás', function () {
    enSinStockHace(1, 31);                                   // se cancela
    enSinStockHace(2, 29);                                   // todavía no
    enSinStockHace(3, 40, ['prepaid_at' => now()->subDays(41)]); // ya pagó por adelantado
    enSinStockHace(4, 40);                                   // tiene un pago anotado
    DB::table('order_payments')->insert(['order_id' => 4, 'amount' => 25]);
    enSinStockHace(5, 40, ['is_exchange' => true]);           // un cambio: el cliente ya pagó la original
    enSinStockHace(6, 45, [], false);                        // sin registro: cuenta su última actualización
    enSinStockHace(7, 60);                                   // entró hace 60 días, salió y volvió hace 5
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 7, 'from_status_id' => 3, 'to_status_id' => 1, 'created_at' => now()->subDays(5)]);
    DB::table('orders')->insert(['id' => 8, 'name' => '#8', 'status_id' => 3, 'updated_at' => now()->subDays(90)]); // no está en Sin Stock

    $result = app(StaleSinStock::class)->run();

    expect($result)->toBe(['cancelled' => 2, 'paid' => 3]);
    $status = DB::table('orders')->pluck('status_id', 'id')->all();
    expect([$status[1], $status[6]])->toBe([2, 2])
        ->and([$status[2], $status[3], $status[4], $status[5], $status[7], $status[8]])->toBe([1, 1, 1, 1, 1, 3]);

    // Queda todo el rastro, como en el cierre de la jornada
    $c = DB::table('order_cancellations')->where('order_id', 1)->first();
    expect($c->category)->toBe(Cancellations::STALE_STOCK_CATEGORY)->and($c->source)->toBe('system')
        ->and($c->previous_status_id)->toBe(1)->and($c->reason)->toContain('31 días');
    expect(DB::table('orders')->where('id', 1)->value('cancelled_at'))->not->toBeNull()
        ->and(DB::table('orders')->where('id', 1)->value('agent_id'))->toBe(7); // conserva su vendedora
    expect(DB::table('order_activity_logs')->where('action', 'stale_stock_cancelled')->pluck('order_id')->sort()->values()->all())->toBe([1, 6])
        ->and(DB::table('order_tracking_comprehensive_logs')->where('to_status_id', 2)->pluck('seller_id', 'order_id')->all())->toBe([1 => 7, 6 => 7])
        ->and(DB::table('order_updates')->where('order_id', 6)->value('message'))->toContain('AUTOMÁTICO')
        ->and(DB::table('order_financials')->pluck('order_id')->sort()->values()->all())->toBe([1, 6]);
    Http::assertNothingSent(); // n8n no se entera: al cliente no se le escribe

    // La segunda noche no hace nada más
    expect(app(StaleSinStock::class)->run())->toBe(['cancelled' => 0, 'paid' => 3]);
});

it('--dry-run solo cuenta', function () {
    enSinStockHace(1, 31);
    enSinStockHace(3, 40, ['prepaid_at' => now()]);

    $this->artisan('orders:cancel-old-sin-stock --dry-run')
        ->expectsOutputToContain('Se cancelarían: 1. Ya pagaron y siguen esperando (no se tocan): 1. No se cambió nada.')
        ->assertSuccessful();
    expect(DB::table('orders')->where('status_id', 2)->count())->toBe(0)
        ->and(DB::table('order_cancellations')->count())->toBe(0);
});

it('lo pagado que espera sale en el calendario del dueño; si no hay, no sale', function () {
    $hoy = now()->toDateString();
    expect(ReminderRules::occurrence('sin_stock_paid', $hoy, $hoy, ['sin_stock_paid' => []])['hidden'] ?? false)->toBeTrue();

    enSinStockHace(3, 40, ['prepaid_at' => now()]);
    enSinStockHace(4, 35);
    DB::table('order_payments')->insert(['order_id' => 4, 'amount' => 10]);
    $facts = ['sin_stock_paid' => app(StaleSinStock::class)->paidWaiting()];
    $o = ReminderRules::occurrence('sin_stock_paid', $hoy, $hoy, $facts);

    expect($o['title'])->toBe('2 pedidos pagados están detenidos')
        ->and($o['lines'][0])->toBe(['label' => '#3', 'value' => '40 días', 'note' => 'Sin stock · Cervimax'])
        ->and($o['hidden'] ?? false)->toBeFalse();
});

// .286 (dueño, 23/12/2026): el cierre ya no cancela lo pagado; «Tu día» le muestra lo que no avanza
it('.286: lo «Ya pagó» sale desde el primer día sin stock, o con más de 2 días sin pasar a la agencia', function () {
    DB::table('statuses')->insert([['id' => 4, 'description' => 'Llamado 1'], ['id' => 5, 'description' => 'Asignar a agencia'],
        ['id' => 6, 'description' => 'Programado para otro dia'], ['id' => 7, 'description' => 'Reprogramado para hoy']]);
    $pedido = fn (int $id, int $estado, ?int $horas) => DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $estado, 'agent_id' => 7,
        'prepaid_at' => $horas === null ? null : now()->subHours($horas), 'created_at' => now()->subDays(9), 'updated_at' => now()]);
    enSinStockHace(1, 0, ['prepaid_at' => now()]);   // sin stock desde hoy
    enSinStockHace(2, 5);                            // sin stock y sin pagar: no
    $pedido(3, 4, 73);                               // pagó hace 3 días y sigue en Llamado 1
    $pedido(4, 4, 47);                               // todavía no pasan 2 días
    $pedido(5, 5, 200);                              // ya está en la agencia
    $pedido(6, 6, 200);                              // el cliente lo pidió para otro día
    $pedido(7, 7, 200);                              // hoy es su día
    $pedido(8, 7, 200);                              // era para hoy y un cierre ya lo pasó a mañana
    $pedido(10, 7, 200);                             // un cierre lo pasó a mañana, pero después el cliente pidió otro día
    $moved = fn (int $id) => ['order_id' => $id, 'action' => 'closing_rescheduled', 'properties' => json_encode(['new_scheduled_for' => '2026-12-20 09:00:00'])];
    DB::table('order_activity_logs')->insert([$moved(8), $moved(10)]);
    DB::table('orders')->where('id', 8)->update(['scheduled_for' => '2026-12-20 09:00:00']);
    DB::table('orders')->where('id', 10)->update(['scheduled_for' => '2026-12-22 15:00:00']);
    $pedido(9, 3, null);                             // sin pagar
    $pedido(11, 4, 200);                             // pagó hace días, pero pidió que fuera hoy
    DB::table('order_postponements')->insert(['order_id' => 11, 'scheduled_for' => now()->subHours(2)]);

    $waiting = app(StaleSinStock::class)->paidWaiting();
    expect(array_column($waiting, 'why', 'id'))->toBe([8 => 'Sin pasar a la agencia (en «Reprogramado para hoy»)', 3 => 'Sin pasar a la agencia (en «Llamado 1»)', 1 => 'Sin stock']);
    $hoy = now()->toDateString();
    $o = ReminderRules::occurrence('sin_stock_paid', $hoy, $hoy, ['sin_stock_paid' => $waiting]);
    expect($o['title'])->toBe('3 pedidos pagados están detenidos')->and($o['lines'][2])->toBe(['label' => '#1', 'value' => 'hoy', 'note' => 'Sin stock · Cervimax']);

    // Fue a la agencia y volvió; el que dejó el rechazo en «Confirmado»; y el que nadie ha comprobado
    DB::table('statuses')->insert(['id' => 9, 'description' => 'Confirmado']);
    $pedido(12, 4, 100);
    DB::table('orders')->where('id', 12)->update(['received_at' => now()->subHours(90)]);
    $pedido(13, 9, 100);
    DB::table('storefront_orders')->insert(['order_id' => 13, 'payment' => 'pago_movil']);
    $why = array_column(app(StaleSinStock::class)->paidWaiting(), 'why', 'id');
    expect($why[12])->toBe('Volvió de la agencia sin entregarse (en «Llamado 1»)')
        ->and($why[13])->toBe('Sin pasar a la agencia (en «Confirmado») · Revisa su pago');

    // con más de 20, dice cuántos faltan en la lista
    $muchos = array_fill(0, 23, ['id' => 1, 'name' => '#1', 'days' => 1, 'product' => '', 'why' => 'Sin stock']);
    $lines = ReminderRules::occurrence('sin_stock_paid', $hoy, $hoy, ['sin_stock_paid' => $muchos])['lines'];
    expect($lines)->toHaveCount(21)->and($lines[0]['value'])->toBe('1 día')->and($lines[20]['label'])->toBe('Y 3 más');

    // y la limpieza de los 30 días sigue igual
    expect(app(StaleSinStock::class)->run())->toBe(['cancelled' => 0, 'paid' => 0]);
});

it('no le cuenta a la vendedora en sus cancelaciones y en Pérdidas tiene su nombre', function () {
    $add = new ReflectionMethod(SellerKpis::class, 'add');
    $pedido = fn (?string $motivo) => ['agent' => 7, 'status' => 'Cancelado', 'reason_key' => $motivo, 'response' => [], 'confirmers' => [],
        'reschedulers' => [], 'reached' => [], 'revenue' => 0.0, 'has_upsell' => false, 'returns' => 0, 'commission' => 0.0, 'leader_commission' => 0.0];
    $raw = ['attended' => 0, 'delivered' => 0, 'open' => 0, 'revenue' => 0.0, 'with_upsell' => 0, 'commission' => 0.0, 'leader_commission' => 0.0,
        'returns' => 0, 'confirmed' => 0, 'rejected_confirmed' => 0, 'cancelled' => 0, 'rescheduled' => 0, 'rescheduled_delivered' => 0,
        'response' => [], 'reached' => [], 'reasons' => [], 'members' => []];
    $args = [&$raw, $pedido(Cancellations::STALE_STOCK_CATEGORY), [7], true];
    $add->invokeArgs(null, $args);
    $args = [&$raw, $pedido('no_contesta'), [7], true];
    $add->invokeArgs(null, $args);

    expect($raw['cancelled'])->toBe(1)->and($raw['attended'])->toBe(2)
        ->and(LossRules::reasonLabel(Cancellations::STALE_STOCK_CATEGORY))->toBe('Más de 30 días en «Sin Stock» (lo canceló el sistema)');
});

it('.307: ni en un feriado ni en la madrugada que le sigue se cancela nada; la noche siguiente, sí', function () {
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    \App\Models\Setting::set(\App\Services\Business\Holidays::SETTING, ['2026-12-24', '2026-12-25']);
    $night = function (string $at) {
        \Illuminate\Support\Carbon::setTestNow($at);
        \App\Services\Business\Holidays::forget();
        $this->artisan('orders:cancel-old-sin-stock')->assertSuccessful();

        return DB::table('orders')->where('id', 1)->value('status_id');
    };
    \Illuminate\Support\Carbon::setTestNow('2026-12-24 03:10:00');
    enSinStockHace(1, 45);
    expect($night('2026-12-24 03:10:00'))->toBe(1)->and($night('2026-12-25 03:10:00'))->toBe(1)->and($night('2026-12-26 03:10:00'))->toBe(1)
        ->and($night('2026-12-27 03:10:00'))->toBe(2);
    \Illuminate\Support\Carbon::setTestNow();
});

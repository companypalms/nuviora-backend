<?php

use App\Models\FinancialAccount;
use App\Models\FinancialTransaction as Tx;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\ReceiptCheck;
use App\Models\ReconciliationDay;
use App\Models\ReconciliationItem;
use App\Notifications\UndeliveredRefundNotification;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\EarningsService;
use App\Services\Finance\CashLedger;
use App\Services\Payments\UndeliveredRefunds;
use App\Services\Reconciliation\DayBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase as CB;
use Tests\Support\PedidosBase;

// Devolver el dinero de un pedido pagado que no se entregó (dueño, 23/12/2026: «Sí, apruebo la ficha», versión 1). Con la conciliación y
// la caja de verdad, en la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    CB::esquema();
    PedidosBase::fingir(true); // los observers corren: el reembolso y la conciliación llegan a la caja solos
    CB::modo('enforce');
    Storage::fake('local');
    Schema::create('statement_sources', function ($t) {
        $t->id();
        $t->string('name', 60)->unique();
        $t->string('currency', 8);
        $t->json('format')->nullable();
        $t->boolean('is_active')->default(true);
        $t->timestamps();
    });
    Schema::table('company_accounts', fn ($t) => [$t->string('icon')->nullable(), $t->unsignedBigInteger('statement_source_id')->nullable()]);
    (require database_path('migrations/2026_10_07_120000_create_reconciliation_tables.php'))->up();
    (require database_path('migrations/2026_10_13_100000_create_expenses_tables.php'))->up();
    Schema::create('order_refunds', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->decimal('amount_usd', 10, 2), $t->string('method')->nullable(),
        $t->date('refunded_at')->nullable(), $t->text('notes')->nullable(), $t->string('receipt_path')->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_10_14_170000_create_cash_ledger_tables.php'))->up();
    Schema::hasColumn('orders', 'refunded_usd') || Schema::table('orders', fn ($t) => $t->decimal('refunded_usd', 10, 2)->default(0));
    foreach (['financial_account_id' => 'unsignedBigInteger', 'amount' => 'double', 'currency' => 'string', 'rate' => 'double'] as $col => $type) {
        if (!Schema::hasColumn('order_refunds', $col)) {
            Schema::table('order_refunds', fn ($t) => $t->{$type}($col)->nullable());
        }
    }
    foreach (['2026_12_15_230000_add_return_reasons.php', '2026_12_24_100000_add_void_to_order_refunds.php', '2026_12_24_100000_add_void_to_order_refunds.php',
        '2026_12_24_110000_add_refund_closed_to_orders.php', '2026_12_24_110000_add_refund_closed_to_orders.php'] as $m) {
        (require database_path("migrations/{$m}"))->up();
    }
    Schema::table('storefront_orders', fn ($t) => $t->unsignedBigInteger('total_bs')->nullable());
    Schema::hasTable('currencies') || Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    DB::table('currencies')->insert(['description' => 'binance_usd', 'value' => 500]);

    $cuenta = fn (string $n, string $c, string $k = 'bank') => FinancialAccount::forceCreate(['name' => $n, 'kind' => $k, 'currency' => $c, 'opening_balance' => 0,
        'opening_date' => '2026-10-14', 'is_active' => true])->id;
    $this->banesco = $cuenta('Banesco', 'VES');
    $this->binance = $cuenta('Binance', 'USDT', 'wallet');
    $this->cajaUsd = $cuenta('Caja USD', 'USD', 'cash');
    $source = DB::table('statement_sources')->insertGetId(['name' => 'Banesco', 'currency' => 'VES']);
    DB::table('company_accounts')->where('id', 6)->update(['statement_source_id' => $source, 'financial_account_id' => $this->banesco]);
    DB::table('company_accounts')->insert(['id' => 7, 'name' => 'Binance', 'method' => 'binance', 'currency' => 'USDT', 'is_active' => true, 'financial_account_id' => $this->binance]);
    ReconciliationDay::create(['date' => '2026-12-01', 'status' => ReconciliationDay::COMPLETED, 'completed_at' => '2026-12-02 06:00:00']);

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->gerente = PedidosBase::rol('Gerente', 'Gerente');
    $this->master = PedidosBase::rol('Master', 'Master');
    $this->vendedora = PedidosBase::rol('Vendedor', 'Vendedora 31', 31);
    $this->agencia = PedidosBase::rol('Agencia', 'Agencia 20', 20);

    /** Pagó $20 a 40 (Bs 800) en el formulario; su comprobante, en ese estado y de ese día. */
    $this->pagado = function (string $estado = 'Cancelado', string $check = 'ok', string $dia = '2026-12-13', array $leido = [], array $issues = [], array $pedido = []): Order {
        $o = CB::pedido($estado, $pedido + ['agent_id' => 31, 'agency_id' => 20, 'prepaid_at' => "{$dia} 09:00:00"]);
        DB::table('storefront_orders')->insert(['order_id' => $o->id, 'payment' => \App\Models\StorefrontOrder::PREPAID, 'rate' => 40, 'system_rate' => 40, 'total_usd' => 20, 'total_bs' => 800, 'created_at' => $dia]);
        CB::revision($o, $check, $issues, $leido + ['created_at' => "{$dia} 09:00:00", 'amount' => 800, 'currency' => 'VES', 'reference' => 'R' . $o->id, 'company_account_id' => 6]);
        if ($dia < now()->toDateString()) {
            app(DayBuilder::class)->build(Carbon::parse($dia));
        }

        return $o->fresh();
    };
    $this->anotar = function (Order $o, array $datos = [], bool $foto = true) {
        return $this->post("/api/orders/{$o->id}/refunds", array_filter($datos + ['amount_usd' => 20, 'method' => 'Pago móvil', 'amount_bs' => 800, 'refunded_at' => '2026-12-14',
            'receipt' => $foto ? UploadedFile::fake()->image('t.jpg') : null], fn ($v) => $v !== null), ['Accept' => 'application/json']);
    };
    $this->saldo = fn (int $cuenta) => round((float) Tx::where('financial_account_id', $cuenta)->whereNull('voided_at')->whereIn('status', [Tx::CONFIRMED, Tx::PENDING])->sum('amount'), 2);
    $this->de = fn (Order $o, $user) => UndeliveredRefunds::summary($o->fresh(), $user);
});

afterEach(fn () => Carbon::setTestNow());

describe('anotar', function () {
    it('un cancelado que pagó por el formulario: sale de la caja, queda con su motivo y no toca el historial de la agencia', function () {
        $o = ($this->pagado)();
        expect(($this->saldo)($this->banesco))->toBe(800.0);
        Sanctum::actingAs($this->gerente);

        ($this->anotar)($o)->assertOk()->assertJsonPath('message', 'Devolución anotada')->assertJsonPath('data.refund.reason_label', 'No se entregó');

        $r = OrderRefund::first();
        expect(($this->saldo)($this->banesco))->toBe(0.0)->and((float) $o->fresh()->refunded_usd)->toBe(20.0)
            ->and($r->reason)->toBe('sin_entregar')->and((float) $r->rate)->toBe(40.0)
            ->and(DB::table('order_updates')->where('order_id', $o->id)->count())->toBe(0)
            ->and(DB::table('order_activity_logs')->where('order_id', $o->id)->where('action', 'refund_undelivered')->count())->toBe(1);
    });

    it('un rechazado también; un entregado sigue con las reglas de siempre', function () {
        Sanctum::actingAs($this->admin);
        ($this->anotar)(($this->pagado)('Rechazado'))->assertOk();
        ($this->anotar)(($this->pagado)('Entregado'))->assertStatus(422)->assertJsonValidationErrors('reason');
    });

    it('una parte y después el resto; nunca más de lo que pagó', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['amount_usd' => 5, 'amount_bs' => 200])->assertOk();
        expect(($this->de)($o, $this->admin)['remaining_usd'])->toBe(15.0);
        ($this->anotar)($o, ['amount_usd' => 16, 'amount_bs' => 640])->assertStatus(422)->assertJsonPath('message', 'La devolución no puede pasar de lo que queda por devolver ($15.00).');
        ($this->anotar)($o, ['amount_usd' => 15, 'amount_bs' => 600])->assertOk();
        ($this->anotar)($o, ['amount_usd' => 1, 'amount_bs' => 40])->assertStatus(422)->assertJsonPath('message', 'A este cliente ya se le devolvió todo lo que pagó.');
        expect((float) $o->fresh()->refunded_usd)->toBe(20.0)->and(($this->saldo)($this->banesco))->toBe(0.0);
    });

    it('el tope es lo que pagó y no el total del pedido, aunque después le sumen algo', function () {
        $o = ($this->pagado)();
        DB::table('orders')->where('id', $o->id)->update(['current_total_price' => 50]);
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['amount_usd' => 50, 'amount_bs' => 2000])->assertStatus(422);
        expect(($this->de)($o, $this->admin)['remaining_usd'])->toBe(20.0);
    });

    it('la foto es obligatoria menos en efectivo, y los Bs con pago móvil o transferencia', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, [], false)->assertStatus(422)->assertJsonPath('message', 'Sube la foto de la transferencia.');
        ($this->anotar)($o, ['amount_bs' => null])->assertStatus(422)->assertJsonPath('message', 'Escribe cuántos bolívares se le mandaron.');
        $this->post("/api/orders/{$o->id}/refunds", ['amount_usd' => 20, 'method' => 'Efectivo', 'refunded_at' => '2026-12-14'], ['Accept' => 'application/json'])->assertOk();
    });

    it('un pedido que se pagaba al recibir no tiene nada que devolver, aunque tenga pagos anotados', function () {
        $o = CB::pedido('Cancelado', ['agent_id' => 31]);
        Sanctum::actingAs($this->admin);
        expect(($this->de)($o, $this->admin)['paid'])->toBeFalse();
        ($this->anotar)($o)->assertStatus(422)->assertJsonPath('message', 'No hay ningún pago del cliente en este pedido.');
    });

    it('una encomienda pagada a medias sin «Ya pagó»: cuenta lo que dice el comprobante', function () {
        $o = CB::pedido('Cancelado', ['courier_shipment' => true]);
        CB::revision($o, 'fail', [CB::aviso('amount', 'Monto insuficiente', 'fail')], ['amount' => 400, 'currency' => 'VES', 'company_account_id' => 6, 'created_at' => '2026-12-13 09:00:00']);
        $s = ($this->de)($o, $this->gerente);
        expect($s['state'])->toBe('unchecked')->and($s['remaining_usd'])->toBe(0.0)->and($s['can_open'])->toBeTrue();
        ReceiptCheck::where('order_id', $o->id)->update(['reviewed_at' => now(), 'reviewed_by' => 1]);
        app(DayBuilder::class)->build(Carbon::parse('2026-12-13'));
        expect(($this->de)($o, $this->gerente)['remaining_usd'])->toBe(10.0);
    });

    it('un cambio no lleva devolución', function () {
        $o = ($this->pagado)('Cancelado', 'ok', '2026-12-13', [], [], ['is_exchange' => true]);
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o)->assertStatus(422);
        expect(OrderRefund::count())->toBe(0);
    });

    it('la misma ventana mandada dos veces anota una', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['amount_usd' => 5, 'amount_bs' => 200, 'request_key' => 'k1'])->assertOk();
        ($this->anotar)($o, ['amount_usd' => 5, 'amount_bs' => 200, 'request_key' => 'k1'])->assertStatus(409);
        expect(OrderRefund::count())->toBe(1);
    });
});

describe('si el dinero llegó', function () {
    it('con problema y sin aprobar no deja; al aprobarlo entra a la caja y, devuelto, queda como antes del pago', function () {
        $o = ($this->pagado)('Cancelado', 'fail', '2026-12-13', [], [CB::aviso('amount', 'Monto insuficiente', 'fail')]);
        Sanctum::actingAs($this->gerente);
        ($this->anotar)($o)->assertStatus(422)->assertJsonPath('message', 'Nadie ha comprobado que el dinero llegó. Revísalo en el banco y aprueba el comprobante.');
        expect(($this->saldo)($this->banesco))->toBe(0.0);

        $this->postJson("/api/orders/{$o->id}/receipt-checks/" . ReceiptCheck::first()->id . '/approve')->assertOk();
        expect(($this->saldo)($this->banesco))->toBe(800.0);
        ($this->anotar)($o)->assertOk();
        expect(($this->saldo)($this->banesco))->toBe(0.0);
    });

    it('no apareció en el banco, por revisar o no se recibió: no deja', function (string $estado) {
        $o = ($this->pagado)();
        ReconciliationItem::where('order_id', $o->id)->first()->update(['status' => $estado]);
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o)->assertStatus(422);
        expect(OrderRefund::count())->toBe(0);
    })->with(['not_found', 'review', 'not_received']);

    it('encontrado en el banco lo dice', function () {
        $o = ($this->pagado)();
        ReconciliationItem::where('order_id', $o->id)->first()->update(['status' => 'matched']);
        expect(($this->de)($o, $this->gerente)['state'])->toBe('bank');
    });

    it('con la tasa rara, solo el Admin puede dar el pago por bueno', function () {
        $o = ($this->pagado)();
        DB::table('storefront_orders')->where('order_id', $o->id)->update(['system_rate' => 80]);
        $s = ($this->de)($o, $this->gerente);
        expect($s['state'])->toBe('unchecked')->and($s['can_register'])->toBeFalse()->and($s['lines'][0]['approve_problem'])->not->toBeNull();
        DB::table('storefront_orders')->where('order_id', $o->id)->update(['rate_approved_at' => now()]);
        expect(($this->de)($o, $this->gerente)['can_register'])->toBeTrue();
    });

    it('sin comprobante: solo el Admin, y confirmando que ese pago no está en la caja', function () {
        $o = CB::pedido('Cancelado', ['courier_shipment' => true, 'prepaid_at' => now()]);
        Sanctum::actingAs($this->gerente);
        expect(($this->de)($o, $this->gerente)['state'])->toBe('no_receipt');
        ($this->anotar)($o)->assertForbidden();
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o)->assertStatus(422);
        ($this->anotar)($o, ['accept_not_in_cash' => 1])->assertOk();
    });

    it('un posible duplicado, aun aprobado, no está en la caja: solo el Admin', function () {
        $o = ($this->pagado)('Cancelado', 'warning', '2026-12-13', ['duplicate_reason' => 'possible_same_reference'], [CB::aviso('duplicate', 'Posible duplicado — requiere revisión')]);
        expect(($this->de)($o, $this->admin)['state'])->toBe('unchecked');
        ReceiptCheck::where('order_id', $o->id)->update(['reviewed_at' => now(), 'reviewed_by' => 1]);
        expect(($this->de)($o, $this->admin)['state'])->toBe('no_cash')->and(($this->de)($o, $this->gerente)['can_register'])->toBeFalse();
    });

    it('el mismo comprobante dos veces cuenta una', function () {
        $o = ($this->pagado)();
        CB::revision($o, 'warning', [CB::aviso('duplicate', 'Este comprobante está repetido en la orden')], ['amount' => 800, 'currency' => 'VES', 'reference' => 'R' . $o->id]);
        expect(($this->de)($o, $this->admin)['paid_usd'])->toBe(20.0);
    });

    it('pagó hoy y se devuelve hoy: la entrada llega mañana y la caja queda en cero', function () {
        $o = ($this->pagado)('Cancelado', 'ok', '2026-12-14');
        Sanctum::actingAs($this->admin);
        expect(($this->de)($o, $this->admin)['later'])->toBeTrue();
        ($this->anotar)($o)->assertOk();
        expect(($this->saldo)($this->banesco))->toBe(-800.0);
        Carbon::setTestNow('2026-12-15 06:00:00');
        app(DayBuilder::class)->build(Carbon::parse('2026-12-14'));
        expect(($this->saldo)($this->banesco))->toBe(0.0);
    });
});

describe('la caja', function () {
    it('por pago móvil desde una cuenta en USDT resta los dólares, no los bolívares', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['financial_account_id' => $this->binance])->assertOk();
        expect(($this->saldo)($this->binance))->toBe(-20.0);
    });

    it('con dos cuentas de pago móvil no sale de ninguna; al elegirla, no se pierden los Bs', function () {
        $o = ($this->pagado)();
        $otra = FinancialAccount::forceCreate(['name' => 'Bancamiga', 'kind' => 'bank', 'currency' => 'VES', 'opening_balance' => 0, 'opening_date' => '2026-10-14', 'is_active' => true])->id;
        DB::table('company_accounts')->insert(['name' => 'PM 2', 'method' => 'pago_movil', 'currency' => 'VES', 'is_active' => true, 'financial_account_id' => $otra]);
        app()->forgetInstance(CashLedger::class);
        Sanctum::actingAs($this->gerente);
        ($this->anotar)($o, ['amount_bs' => 777])->assertOk();
        expect(Tx::where('source_type', 'refund')->whereNull('voided_at')->count())->toBe(0);
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/finance/refunds/' . OrderRefund::first()->id . '/account', ['financial_account_id' => $otra])->assertOk();
        expect(($this->saldo)($otra))->toBe(-777.0);
    });

    it('anular la devuelve a la caja, baja lo devuelto y no pide cuenta', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['method' => 'Efectivo', 'amount_bs' => null, 'financial_account_id' => $this->cajaUsd])->assertOk();
        $r = OrderRefund::first();
        $this->postJson("/api/orders/{$o->id}/refunds/{$r->id}/void", ['reason' => 'x'])->assertStatus(422);
        $this->postJson("/api/orders/{$o->id}/refunds/{$r->id}/void", ['reason' => 'Era de otro pedido'])->assertOk()->assertJsonPath('data.refund.void_reason', 'Era de otro pedido');
        $this->postJson("/api/orders/{$o->id}/refunds/{$r->id}/void", ['reason' => 'Era de otro pedido'])->assertStatus(422);
        app(CashLedger::class)->syncRefund($r->id); // la tarea de la noche no la revive
        expect(($this->saldo)($this->cajaUsd))->toBe(0.0)->and((float) $o->fresh()->refunded_usd)->toBe(0.0)
            ->and(OrderRefund::alive()->count())->toBe(0)
            ->and(app(EarningsService::class)->refunds(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))['count'])->toBe(0);
        $this->putJson("/api/finance/refunds/{$r->id}/account", ['financial_account_id' => $this->cajaUsd])->assertStatus(422);
    });

    it('el reembolso de un entregado no se anula por aquí', function () {
        $o = ($this->pagado)('Entregado');
        $r = OrderRefund::create(['order_id' => $o->id, 'amount_usd' => 5, 'refunded_at' => '2026-12-14', 'reason' => 'defecto', 'user_id' => 1]);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/orders/{$o->id}/refunds/{$r->id}/void", ['reason' => 'me equivoqué'])->assertStatus(422);
    });
});

describe('no se reabre', function () {
    it('con dinero devuelto, nadie lo saca de «Cancelado» o «Rechazado»; anulada, el Admin sí', function (string $estado) {
        $o = ($this->pagado)($estado);
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['amount_usd' => 5, 'amount_bs' => 200])->assertOk();
        foreach ([$this->admin, $this->gerente, $this->master] as $u) {
            Sanctum::actingAs($u);
            $this->putJson("/api/orders/{$o->id}/status", ['status' => 'Llamado 1'])->assertForbidden()->assertJsonPath('message', UndeliveredRefunds::REOPEN_MESSAGE);
            $menu = collect($this->getJson("/api/orders/{$o->id}/available-statuses")->assertOk()->json())->flatten()->filter(fn ($v) => is_string($v));
            expect($menu->intersect(['Llamado 1', 'Asignar a agencia', 'Entregado'])->all())->toBe([]);
        }
        expect(\App\Services\Orders\PostponeRules::allowedTargets($this->admin, $o->fresh()))->toBe([]);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/orders/{$o->id}/refunds/" . OrderRefund::first()->id . '/void', ['reason' => 'Me equivoqué'])->assertOk();
        $this->putJson("/api/orders/{$o->id}/status", ['status' => 'Llamado 1'])->assertOk();
    })->with(['Cancelado', 'Rechazado']);

    it('un entregado con un reembolso, cancelado por error, vuelve a «Entregado»', function () {
        $o = ($this->pagado)('Cancelado');
        OrderRefund::create(['order_id' => $o->id, 'amount_usd' => 5, 'refunded_at' => '2026-12-14', 'reason' => 'defecto', 'user_id' => 1]);
        expect(UndeliveredRefunds::blocksReopen($o->fresh()))->toBeFalse();
    });

    it('la vendedora no cambia los pagos ni borra el comprobante; el Gerente sí', function () {
        $o = ($this->pagado)();
        $pagos = ['payments' => [['method' => 'PAGOMOVIL', 'amount' => 20]]];
        Sanctum::actingAs($this->vendedora);
        $this->putJson("/api/orders/{$o->id}/payment", $pagos)->assertForbidden()->assertJsonPath('message', UndeliveredRefunds::PAYMENTS_MESSAGE);
        expect(UndeliveredRefunds::locksPayments($this->gerente, $o))->toBeFalse()
            ->and(UndeliveredRefunds::locksPayments($this->vendedora, CB::pedido('Cancelado')))->toBeFalse()
            ->and(UndeliveredRefunds::locksPayments($this->vendedora, ($this->pagado)('Sin Stock')))->toBeFalse();
    });

    it('volver a guardar los pagos otro día no cambia lo que se devuelve', function () {
        $o = ($this->pagado)();
        DB::table('order_payments')->where('order_id', $o->id)->update(['rate' => 80]);
        $s = ($this->de)($o, $this->admin);
        expect($s['remaining_usd'])->toBe(20.0)->and($s['bs_per_usd'])->toEqual(40);
    });
});

describe('quién ve y quién hace', function () {
    it('la vendedora, el Master y la agencia no la anotan', function () {
        $o = ($this->pagado)('Rechazado');
        foreach ([$this->vendedora, $this->master, $this->agencia] as $u) {
            Sanctum::actingAs($u);
            ($this->anotar)($o)->assertForbidden();
        }
        Sanctum::actingAs($this->gerente);
        ($this->anotar)($o)->assertOk();
        $this->postJson("/api/orders/{$o->id}/refunds/" . OrderRefund::first()->id . '/void', ['reason' => 'me equivoqué'])->assertForbidden();
    });

    it('la agencia no ve nada de lo devuelto en su «Rechazado»', function () {
        $o = ($this->pagado)('Rechazado');
        Sanctum::actingAs($this->gerente);
        ($this->anotar)($o)->assertOk();
        Sanctum::actingAs($this->agencia);
        $this->getJson("/api/orders/{$o->id}/refunds")->assertOk()->assertJsonPath('data.refunds', [])->assertJsonPath('data.undelivered', null)->assertJsonPath('data.refunded_usd', 0);
        $this->getJson("/api/orders/{$o->id}/refunds/" . OrderRefund::first()->id . '/receipt')->assertForbidden();
        expect(\App\Services\Storefront\PrepaidState::forViewer($o->fresh(), $this->agencia))->toMatchArray(['refunded_usd' => 0.0])
            ->and(\App\Services\Storefront\PrepaidState::forViewer($o->fresh(), $this->vendedora))->toMatchArray(['refunded_usd' => 20.0])
            ->and(\App\Events\OrderUpdated::payload($o->fresh(['status', 'client', 'products']), true)['refunded_usd'])->toBe(0)
            ->and(app(\App\Services\Orders\OrderHistory::class)->activityLogs($o)->where('action', 'refund_undelivered')->count())->toBe(0);
    });

    it('la vendedora la ve sin las cuentas ni el teléfono', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->vendedora);
        $this->getJson("/api/orders/{$o->id}/refunds")->assertOk()->assertJsonPath('data.accounts', null)->assertJsonPath('data.undelivered.can_register', false)
            ->assertJsonPath('data.undelivered.payer_phone', null);
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/orders/{$o->id}/refunds")->assertOk()->assertJsonPath('data.accounts.by_method.Pago móvil', $this->banesco)
            ->assertJsonPath('data.undelivered.can_register', true);
    });
});

it('si el cliente dijo que sí lo recibió, primero se decide la venta no reportada', function (?string $decision, bool $deja) {
    (require database_path('migrations/2026_12_15_070853_create_delivery_checks_and_pay_notices.php'))->up();
    $o = ($this->pagado)();
    DB::table('delivery_checks')->insert(array_intersect_key(['order_id' => $o->id, 'agency_id' => 20, 'client_id' => 1, 'triggered_at' => now(), 'alarm_at' => now(), 'decision' => $decision,
        'token' => 'abc', 'trigger' => 'cancelado', 'status' => 'sent', 'created_at' => now()], array_flip(Schema::getColumnListing('delivery_checks'))));
    Sanctum::actingAs($this->admin);
    ($this->anotar)($o)->assertStatus($deja ? 200 : 422);
})->with([[null, false], ['wait', false], ['delivered', false], ['charge', false], ['false_alarm', true]]);

// Revisión independiente (23/12/2026): lo que faltaba
describe('la revisión', function () {
    it('un comprobante con una duda que frena la entrega no vale hasta aprobarlo', function (array $leido, array $issues) {
        $o = ($this->pagado)('Cancelado', 'warning', '2026-12-13', $leido, $issues);
        expect(($this->de)($o, $this->admin)['state'])->toBe('unchecked')->and(($this->de)($o, $this->admin)['can_register'])->toBeFalse();
        ReceiptCheck::where('order_id', $o->id)->update(['reviewed_at' => now(), 'reviewed_by' => 1]);
        expect(($this->de)($o, $this->gerente)['can_register'])->toBeTrue();
    })->with([
        'el monto' => [[], [CB::aviso('amount', 'El monto no se lee bien', 'warn')]],
        'sin poder comparar el monto' => [[], [CB::aviso('amount_unknown', 'No se pudo comparar el monto', 'warn')]],
        'otra cuenta con dudas' => [[], [CB::aviso('destination', 'Revisa la foto: el teléfono no es el de la empresa', 'warn')]],
        'una foto que no se ve bien' => [['extracted' => json_encode(['confianza' => 'baja'])], []],
    ]);

    it('un aviso que no frena (pagó de más) sigue como aceptado', function () {
        expect(($this->de)(($this->pagado)('Cancelado', 'warning', '2026-12-13', [], [CB::aviso('overpaid', 'Pagó de más', 'warn')]), $this->gerente)['state'])->toBe('validated');
    });

    it('un pago móvil leído en «USD» son bolívares: 800 Bs no son $800', function () {
        $s = ($this->de)(($this->pagado)('Cancelado', 'warning', '2026-12-13', ['currency' => 'USD'], [CB::aviso('currency', 'La moneda', 'warn')]), $this->admin);
        expect($s['remaining_usd'])->toBe(20.0)->and($s['lines'][0]['bs'])->toBe(800.0);
    });

    it('pagó por dos vías y una foto no se leyó: cuentan las dos, y nunca más de lo anotado', function (string $otro, float $total) {
        $o = CB::pedido('Cancelado', ['courier_shipment' => true]);
        DB::table('order_payments')->where('order_id', $o->id)->delete();
        DB::table('order_payments')->insert(['order_id' => $o->id, 'method' => 'BINANCE', 'amount' => $otro === 'aparte' ? 10 : 20, 'created_at' => now()]);
        if ($otro === 'aparte') {
            DB::table('order_payments')->insert(['order_id' => $o->id, 'method' => 'PAGOMOVIL', 'amount' => 10, 'rate' => 40, 'created_at' => now()]);
        }
        CB::revision($o, 'ok', [], ['amount' => $otro === 'aparte' ? 400 : 10000, 'currency' => 'VES', 'company_account_id' => 6, 'created_at' => '2026-12-13 09:00:00']);
        CB::revision($o, 'fail', [], ['kind' => 'ilegible', 'amount' => null, 'reviewed_at' => now(), 'reviewed_by' => 1, 'created_at' => '2026-12-13 09:00:00']);
        app(DayBuilder::class)->build(Carbon::parse('2026-12-13'));
        $s = ($this->de)($o, $this->admin);
        expect($s['remaining_usd'])->toBe($total)->and(collect($s['lines'])->count())->toBe($otro === 'aparte' ? 2 : 1);
    })->with(['aparte' => ['aparte', 20.0], 'el mismo pago anotado con otro método' => ['mismo', 20.0]]);

    it('un «No se recibió» no se pierde al borrar su comprobante', function () {
        $o = ($this->pagado)();
        ReconciliationItem::query()->update(['status' => ReconciliationItem::NOT_RECEIVED, 'receipt_check_id' => null, 'payment_receipt_id' => null]);
        DB::table('receipt_checks')->delete();
        expect(($this->de)($o, $this->admin)['state'])->toBe('not_received')->and(($this->de)($o, $this->admin)['can_register'])->toBeFalse();
    });

    it('ni al leerlo después: vale lo que el Admin resolvió sin datos', function () {
        $o = ($this->pagado)();
        ReconciliationItem::query()->update(['status' => ReconciliationItem::NOT_RECEIVED, 'receipt_check_id' => null]);
        expect(($this->de)($o, $this->admin)['state'])->toBe('not_received');
    });

    it('una encomienda sin formulario: volver a guardar los pagos con otra tasa no cambia lo que pagó', function () {
        $o = CB::pedido('Cancelado', ['courier_shipment' => true, 'agent_id' => 31]);
        DB::table('order_payments')->where('order_id', $o->id)->delete();
        DB::table('order_payments')->insert(['order_id' => $o->id, 'method' => 'PAGOMOVIL', 'amount' => 20, 'rate' => 40, 'created_at' => now()]);
        CB::revision($o, 'ok', [], ['extracted' => json_encode(CB::leido(['fecha' => '2026-12-13'])), 'amount' => 800, 'currency' => 'VES', 'company_account_id' => 6, 'created_at' => '2026-12-13 09:00:00']);
        app(DayBuilder::class)->build(Carbon::parse('2026-12-13'));
        Sanctum::actingAs($this->gerente);
        $this->putJson("/api/orders/{$o->id}/payment", ['payments' => [['method' => 'PAGOMOVIL', 'amount' => 20]]])->assertOk();
        expect((float) DB::table('order_payments')->where('order_id', $o->id)->value('rate'))->toBe(40.0)->and(($this->de)($o, $this->gerente)['remaining_usd'])->toBe(20.0);
    });

    it('corregir el método en bolívares conserva la tasa con que pagó', function (string $antes) {
        $o = CB::pedido('Cancelado', ['courier_shipment' => true, 'agent_id' => 31]);
        DB::table('order_payments')->where('order_id', $o->id)->delete();
        DB::table('order_payments')->insert(['order_id' => $o->id, 'method' => $antes, 'amount' => 20, 'rate' => 40, 'created_at' => now()]);
        Sanctum::actingAs($this->gerente);
        $this->putJson("/api/orders/{$o->id}/payment", ['payments' => [['method' => 'PAGOMOVIL', 'amount' => 20]]])->assertOk();
        expect((float) DB::table('order_payments')->where('order_id', $o->id)->value('rate'))->toBe(40.0);
    })->with(['BOLIVARES_EFECTIVO', 'TRANSFERENCIA_BANCARIA_BOLIVARES']);

    it('dos pagos de la misma vía sin leer: lo que se resolvió en «Conciliación» vale para los dos', function (string $estado, ?bool $puede) {
        $o = CB::pedido('Cancelado', ['courier_shipment' => true]);
        DB::table('order_payments')->where('order_id', $o->id)->delete();
        foreach ([1, 2] as $i) {
            DB::table('order_payments')->insert(['order_id' => $o->id, 'method' => 'PAGOMOVIL', 'amount' => 10, 'rate' => 40, 'created_at' => now()]);
        }
        CB::revision($o, 'fail', [], ['kind' => 'ilegible', 'amount' => null, 'reviewed_at' => now(), 'reviewed_by' => 1, 'created_at' => '2026-12-13 09:00:00']);
        app(DayBuilder::class)->build(Carbon::parse('2026-12-13'));
        expect(ReconciliationItem::count())->toBe(1);
        ReconciliationItem::query()->update(['status' => $estado]);
        $s = ($this->de)($o, $this->admin);
        expect($s['lines'])->toHaveCount(2)->and($s['can_register'])->toBe($puede)->and(collect($s['lines'])->pluck('state')->unique())->toHaveCount(1);
    })->with([[ReconciliationItem::NOT_RECEIVED, false], [ReconciliationItem::UNMATCHED[0], false], [ReconciliationItem::RESOLVED[0], true]]);

    it('con dos fotos sin monto, vale la que ya se aprobó', function (string $otra) {
        $o = ($this->pagado)('Cancelado', 'warning', '2026-12-13', ['amount' => null]);
        CB::revision($o, 'fail', [], ['kind' => $otra, 'amount' => null, 'reviewed_at' => now(), 'reviewed_by' => 1, 'created_at' => '2026-12-14 09:00:00']);
        ReconciliationItem::query()->delete();
        $s = ($this->de)($o, $this->admin);
        expect($s['lines'])->toHaveCount(1)->and($s['state'])->not->toBe('unchecked')->and($s['remaining_usd'])->toBe(20.0);
    })->with(['ilegible', 'pago_movil']);

    it('una encomienda pagada a medias sin foto: la anota el Admin, confirmando', function () {
        $o = CB::pedido('Cancelado', ['courier_shipment' => true]);
        DB::table('order_payments')->where('order_id', $o->id)->delete();
        DB::table('order_payments')->insert(['order_id' => $o->id, 'method' => 'PAGOMOVIL', 'amount' => 10, 'rate' => 40, 'created_at' => now()]);
        $s = ($this->de)($o, $this->admin);
        expect($s['state'])->toBe('no_receipt')->and($s['remaining_usd'])->toBe(10.0)->and($s['admin_only'])->toBeTrue()->and($s['can_register'])->toBeTrue()
            ->and(($this->de)($o, $this->gerente)['can_register'])->toBeFalse();
    });

    it('parte en dólares y parte en Bs: dice cuánto fue en Bs', function () {
        $o = CB::pedido('Cancelado', ['courier_shipment' => true]);
        CB::revision($o, 'ok', [], ['amount' => 400, 'currency' => 'VES', 'company_account_id' => 6, 'created_at' => '2026-12-13 09:00:00', 'reference' => 'A1']);
        CB::revision($o, 'ok', [], ['kind' => 'binance', 'amount' => 30, 'currency' => 'USDT', 'company_account_id' => 7, 'created_at' => '2026-12-13 09:00:00', 'reference' => 'B2']);
        app(DayBuilder::class)->build(Carbon::parse('2026-12-13'));
        $s = ($this->de)($o, $this->admin);
        expect($s['paid_bs'])->toBe(400.0)->and($s['bs_left_usd'])->toBe($s['paid_bs_usd'])->and($s['remaining_usd'])->toBe(round(30 + $s['paid_bs_usd'], 2));
    });

    it('con los pagos anotados en efectivo, dice que se corrigen primero', function () {
        $o = ($this->pagado)('Cancelado', 'fail', '2026-12-13', [], [CB::aviso('amount', 'x', 'fail')]);
        DB::table('order_payments')->where('order_id', $o->id)->delete();
        DB::table('order_payments')->insert(['order_id' => $o->id, 'method' => 'DOLARES_EFECTIVO', 'amount' => 20, 'created_at' => now()]);
        expect(($this->de)($o, $this->admin)['lines'][0]['approve_problem'])->toBe(UndeliveredRefunds::CASH_MESSAGE);
    });

    it('el Master no lo saca de «Rechazado» pidiendo «Rechazado» otra vez', function () {
        $o = ($this->pagado)('Rechazado');
        Sanctum::actingAs($this->gerente);
        ($this->anotar)($o)->assertOk();
        Sanctum::actingAs($this->master);
        $this->putJson("/api/orders/{$o->id}/status", ['status' => 'Rechazado'])->assertOk();
        expect($o->fresh('status')->status->description)->toBe('Rechazado')->and(DB::table('order_rejection_reviews')->count())->toBe(0);
    });

    it('la agencia y el repartidor no ven lo devuelto en ninguna respuesta', function (string $rol) {
        $o = ($this->pagado)('Rechazado', 'ok', '2026-12-13', [], [], ['deliverer_id' => 55]);
        Sanctum::actingAs($this->gerente);
        ($this->anotar)($o)->assertOk();
        Sanctum::actingAs($rol === 'Agencia' ? $this->agencia : PedidosBase::rol('Repartidor', 'Repartidor 55', 55));
        \Illuminate\Support\Facades\Queue::fake(); // la lectura de la foto nueva no importa aquí
        $foto = $this->post("/api/orders/{$o->id}/payment-receipt", ['payment_receipt' => CB::foto('otra')], ['Accept' => 'application/json']);
        expect($foto->getStatusCode())->toBe(200)->and((float) $foto->json('order.refunded_usd'))->toBe(0.0);
        $aviso = $this->putJson("/api/orders/{$o->id}/reminder", ['reminder_at' => '2026-12-15 10:00:00']);
        $lista = $this->getJson("/api/orders/{$o->id}/refunds");
        if ($rol === 'Agencia') { // el repartidor ni siquiera entra a estas dos: solo tiene su pantalla
            $aviso->assertOk();
            $lista->assertOk();
        }
        expect((float) $aviso->json('order.refunded_usd'))->toBe(0.0)->and((float) $o->fresh()->refunded_usd)->toBe(20.0)
            ->and($lista->json('data.refunds') ?? [])->toBe([])->and($lista->json('data.undelivered'))->toBeNull()->and((float) $lista->json('data.refunded_usd'))->toBe(0.0);
        $this->getJson("/api/orders/{$o->id}/refunds/" . OrderRefund::first()->id . '/receipt')->assertStatus(403);
    })->with(['Agencia', 'Repartidor']);
});

// ── Versión 2: que no se olvide ─────────────────────────────────────────────────────────────────────────────────────
describe('que no se olvide', function () {
    beforeEach(function () {
        Notification::fake();
        $this->cerrar = fn (Order $o, string $why = 'El comprobante era falso') => $this->postJson("/api/orders/{$o->id}/refund-debt/close", ['reason' => $why]);
        $this->tarea = fn () => ReminderRules::occurrence('refund_due', '2026-12-14', '2026-12-14', ['refund_due' => UndeliveredRefunds::waiting()]);
    });

    it('«Tu día»: aparece con su monto, baja con una parte y se va al completar', function () {
        expect(($this->tarea)()['hidden'])->toBeTrue();
        $o = ($this->pagado)();
        $t = ($this->tarea)();
        expect($t['title'])->toBe('1 cliente espera que le devuelvas su dinero')->and($t['details'])->toContain('$20,00')
            ->and($t['lines'][0])->toMatchArray(['label' => '#' . ltrim($o->name, '#'), 'value' => '$20,00', 'order_id' => $o->id]);
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['amount_usd' => 5, 'amount_bs' => 200])->assertOk();
        expect(($this->tarea)()['lines'][0]['value'])->toBe('$15,00');
        ($this->anotar)($o, ['amount_usd' => 15, 'amount_bs' => 600])->assertOk();
        expect(($this->tarea)()['hidden'])->toBeTrue();
        // si se anula, vuelve
        $this->postJson("/api/orders/{$o->id}/refunds/" . OrderRefund::latest('id')->value('id') . '/void', ['reason' => 'Me equivoqué'])->assertOk();
        expect(($this->tarea)()['lines'][0]['value'])->toBe('$15,00');
    });

    it('lo que nadie comprobó sale como «Revisa si pagó», después de lo que ya se debe; lo «No se recibió», nada', function () {
        $duda = ($this->pagado)('Cancelado', 'review', now()->toDateString());
        $debe = ($this->pagado)('Rechazado');
        $t = ($this->tarea)();
        expect(array_column($t['lines'], 'order_id'))->toBe([$debe->id, $duda->id])->and($t['title'])->toBe('1 cliente espera que le devuelvas su dinero')
            ->and($t['lines'][1]['note'])->toStartWith('Revisa si pagó')->and($t['details'])->toContain('De 1 nadie ha comprobado');
        ReconciliationItem::where('order_id', $debe->id)->update(['status' => ReconciliationItem::NOT_RECEIVED]);
        expect(array_column(UndeliveredRefunds::waiting(), 'kind', 'id'))->toBe([$duda->id => 'check'])
            ->and(($this->tarea)()['title'])->toBe('Revisa si pagó el cliente de 1 pedido sin entregar');
    });

    it('no salen: el que se entregó, el que pagaba al recibir, un cambio, ni una venta por decidir o cobrada', function () {
        ($this->pagado)('Entregado');
        CB::pedido('Cancelado', ['agent_id' => 31]);
        DB::table('orders')->where('id', ($this->pagado)()->id)->update(['is_exchange' => true]);
        Schema::hasColumn('orders', 'unreported_sale_at') || Schema::table('orders', fn ($t) => $t->timestamp('unreported_sale_at')->nullable());
        DB::table('orders')->where('id', ($this->pagado)()->id)->update(['unreported_sale_at' => now()]);
        expect(UndeliveredRefunds::waiting())->toBe([]);
    });

    it('una encomienda anotada sin comprobante y cancelada por el cierre: «Revisa si pagó»', function () {
        $o = CB::pedido('Cancelado', ['agent_id' => 31, 'courier_shipment' => true]);
        DB::table('order_payments')->where('order_id', $o->id)->update(['amount' => 10]);
        expect(UndeliveredRefunds::waiting()[0] ?? null)->toMatchArray(['id' => $o->id, 'kind' => 'check', 'usd' => 10.0]);
    });

    it('ya devuelto todo, no vuelve a salir aunque después el pago no aparezca en el banco; sin devolver, manda a «Conciliación»', function () {
        $listo = ($this->pagado)();
        Sanctum::actingAs($this->admin);
        ($this->anotar)($listo)->assertOk();
        $falta = ($this->pagado)();
        ReconciliationItem::whereIn('order_id', [$listo->id, $falta->id])->update(['status' => ReconciliationItem::UNMATCHED[0]]);
        expect(UndeliveredRefunds::waiting())->toHaveCount(1)->and(UndeliveredRefunds::waiting()[0])->toMatchArray(['id' => $falta->id, 'kind' => 'check', 'usd' => 20.0, 'not_found' => true]);
        $t = ($this->tarea)();
        expect($t['details'])->toBe('De 1 el dinero no apareció en el banco: resuélvelo primero en «Conciliación».')->and($t['lines'][0]['note'])->toStartWith('No apareció en el banco');
    });

    it('una parte llegó y otra se anotó sin comprobante: lo que llegó se debe y lo otro queda por comprobar', function () {
        $o = ($this->pagado)(pedido: ['courier_shipment' => true]);
        DB::table('order_payments')->where('order_id', $o->id)->delete();
        DB::table('order_payments')->insert([['order_id' => $o->id, 'method' => 'PAGOMOVIL', 'amount' => 20, 'rate' => 40], ['order_id' => $o->id, 'method' => 'ZELLE', 'amount' => 10, 'rate' => 40]]);
        expect(UndeliveredRefunds::waiting()[0])->toMatchArray(['kind' => 'owed', 'usd' => 20.0, 'doubt_usd' => 10.0]);
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['amount_usd' => 5, 'amount_bs' => 200, 'accept_not_in_cash' => 1])->assertOk();
        expect(UndeliveredRefunds::waiting()[0])->toMatchArray(['kind' => 'owed', 'usd' => 15.0, 'doubt_usd' => 10.0]);
    });

    it('si el cliente dice que sí lo recibió, el recuadro lo sabe', function () {
        $o = ($this->pagado)();
        expect(($this->de)($o, $this->admin)['sale'])->toBeNull();
        Schema::hasColumn('orders', 'unreported_sale_at') || Schema::table('orders', fn ($t) => $t->timestamp('unreported_sale_at')->nullable());
        DB::table('orders')->where('id', $o->id)->update(['unreported_sale_at' => now()]);
        expect(($this->de)($o, $this->admin))->toMatchArray(['sale' => 'charged', 'debt' => null]);
    });

    it('los días cuentan desde que no se iba a entregar, también en uno viejo', function () {
        $o = ($this->pagado)();
        DB::table('orders')->where('id', $o->id)->update(['cancelled_at' => now()->subDays(40), 'updated_at' => now()->subDays(40)]);
        expect(UndeliveredRefunds::waiting()[0]['days'])->toBe(40)->and(($this->tarea)()['lines'][0]['note'])->toStartWith('hace 40 días');
    });

    it('con más de 20 dice cuántos faltan; otro día no sale', function () {
        $uno = ['id' => 1, 'name' => '#1', 'kind' => 'owed', 'usd' => 10.0, 'doubt_usd' => 0.0, 'days' => 1, 'product' => ''];
        $t = ReminderRules::occurrence('refund_due', '2026-12-14', '2026-12-14', ['refund_due' => array_fill(0, 23, $uno)]);
        expect($t['lines'])->toHaveCount(21)->and($t['lines'][20]['label'])->toBe('Y 3 más')->and($t['title'])->toBe('23 clientes esperan que les devuelvas su dinero')
            ->and($t['details'])->toContain('$230,00')
            ->and(ReminderRules::occurrence('refund_due', '2026-12-15', '2026-12-14', ['refund_due' => [$uno]])['hidden'])->toBeTrue();
    });

    it('«No hay más que devolver»: con motivo, Admin y Gerente; ya no sale ni se reabre, y no toca la caja', function () {
        $o = ($this->pagado)();
        foreach ([$this->vendedora, $this->master, $this->agencia] as $quien) {
            Sanctum::actingAs($quien);
            ($this->cerrar)($o)->assertForbidden();
        }
        Sanctum::actingAs($this->gerente);
        ($this->cerrar)($o, 'no')->assertStatus(422);
        ($this->cerrar)($o)->assertOk();
        ($this->cerrar)($o)->assertStatus(409);
        $s = ($this->de)($o, $this->gerente);
        expect(UndeliveredRefunds::waiting())->toBe([])->and($s['closed'])->toBe(['at' => '2026-12-14', 'by' => 'Gerente', 'reason' => 'El comprobante era falso'])
            ->and($s['can_register'])->toBeFalse()->and($s['can_open'])->toBeFalse()->and($s['can_close'])->toBeFalse()->and($s['can_undo_close'])->toBeFalse()
            ->and(($this->saldo)($this->banesco))->toBe(800.0)
            ->and(UndeliveredRefunds::reopenProblem($o->fresh(), 'Llamado 1'))->toBe(UndeliveredRefunds::CLOSED_MESSAGE)
            ->and(UndeliveredRefunds::blocksReopen($o->fresh(), true))->toBeTrue()
            ->and(array_key_exists('refund_closed_reason', $o->fresh()->toArray()))->toBeFalse();
        ($this->anotar)($o)->assertStatus(422);
        // lo deshace solo el Admin
        $this->deleteJson("/api/orders/{$o->id}/refund-debt/close")->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/orders/{$o->id}/refund-debt/close")->assertOk();
        $this->deleteJson("/api/orders/{$o->id}/refund-debt/close")->assertStatus(409);
        expect(UndeliveredRefunds::waiting())->toHaveCount(1)->and(UndeliveredRefunds::reopenProblem($o->fresh(), 'Llamado 1'))->toBeNull();
        ($this->anotar)($o)->assertOk();
        ($this->cerrar)($o)->assertStatus(422)->assertJsonPath('message', 'En este pedido no queda nada por devolver.');
    });

    it('con una parte devuelta y el resto cerrado, no se anula sin deshacerlo antes', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->admin);
        ($this->anotar)($o, ['amount_usd' => 5, 'amount_bs' => 200])->assertOk();
        ($this->cerrar)($o, 'El cliente dejó el resto')->assertOk();
        $url = "/api/orders/{$o->id}/refunds/" . OrderRefund::value('id') . '/void';
        $this->postJson($url, ['reason' => 'Me equivoqué'])->assertStatus(422);
        $this->deleteJson("/api/orders/{$o->id}/refund-debt/close")->assertOk();
        $this->postJson($url, ['reason' => 'Me equivoqué'])->assertOk();
    });

    it('un pedido que sigue en marcha no se cierra', function () {
        Sanctum::actingAs($this->admin);
        ($this->cerrar)(($this->pagado)('Llamado 1'))->assertStatus(409);
    });

    it('la campanita: a la vendedora con lo que falta; sin una activa, a los Admin', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->gerente);
        ($this->anotar)($o, ['amount_usd' => 5, 'amount_bs' => 200])->assertOk();
        Notification::assertSentTo($this->vendedora, UndeliveredRefundNotification::class, function ($n) use ($o) {
            $a = $n->toArray($this->vendedora);

            return $a['order_id'] === $o->id && str_contains($a['message'], '$5,00 (Bs 200,00) por Pago móvil') && str_contains($a['message'], 'Todavía faltan $15,00');
        });
        Notification::assertNotSentTo($this->admin, UndeliveredRefundNotification::class);
        DB::table('users')->where('id', 31)->update(['deactivated_at' => now()]);
        ($this->anotar)($o, ['amount_usd' => 15, 'amount_bs' => 600])->assertOk();
        Notification::assertSentTo($this->admin, UndeliveredRefundNotification::class);
        Notification::assertSentToTimes($this->vendedora, UndeliveredRefundNotification::class, 1);
    });

    it('antes de cancelar o rechazar, la ventana sabe cuánto pagó; a la agencia no le llega', function () {
        $o = ($this->pagado)('Llamado 1');
        Sanctum::actingAs($this->vendedora);
        $this->getJson("/api/orders/{$o->id}/door-reasons")->assertOk()->assertJsonPath('client_paid.kind', 'owed')->assertJsonPath('client_paid.usd', 20);
        Sanctum::actingAs($this->agencia);
        $this->getJson("/api/orders/{$o->id}/door-reasons")->assertOk()->assertJsonPath('client_paid', null);
        Sanctum::actingAs($this->vendedora);
        $sin = CB::pedido('Llamado 1', ['agent_id' => 31]);
        $this->getJson("/api/orders/{$sin->id}/door-reasons")->assertOk()->assertJsonPath('client_paid', null);
    });

    it('los reembolsos sin cuenta también salen en «Tu día», y la misma lista en «Caja»', function () {
        $o = ($this->pagado)();
        Sanctum::actingAs($this->admin);
        $this->post("/api/orders/{$o->id}/refunds", ['amount_usd' => 20, 'method' => 'Efectivo', 'refunded_at' => '2026-12-14'], ['Accept' => 'application/json'])->assertOk();
        $lista = app(\App\Services\Finance\MissingAccounts::class)->refunds();
        expect($lista)->toHaveCount(1);
        $t = ReminderRules::occurrence('cash_without_account', '2026-12-14', '2026-12-14', ['cash_without_account' => ['refunds' => $lista->all(), 'refunds_count' => 1]]);
        expect($t['title'])->toBe('Caja: 1 reembolso sin cuenta')->and($t['lines'][0]['note'])->toBe('Efectivo · el 14/12')
            ->and($t['details'])->toBe('No salen de la caja hasta que digas de qué cuenta salió el dinero.');
    });
});

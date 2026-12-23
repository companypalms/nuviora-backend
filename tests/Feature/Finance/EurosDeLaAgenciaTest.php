<?php

use App\Models\FinancialTransaction as Tx;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Services\EarningsService;
use App\Services\Finance\CashLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CajaBase;
use Tests\Support\CarrerasBase;
use Tests\Support\PedidosBase;

// Los euros en efectivo salen en lo que te debe la agencia (dueño, 17/12/2026: «En mi cierre deben salir los euros que me tengan
// la agencia»; 16/12/2026: «si en dólares son 25 dólares, en euros son 25 euros»; ficha aprobada el 23/12/2026:
// guias/trabajo/PLAN-EUROS-EN-EL-CIERRE.md). Aparte y en euros: nunca se suman con los dólares ni con los bolívares.

beforeEach(function () {
    Carbon::setTestNow('2026-12-23 10:00:00');
    CajaBase::esquema();
    PedidosBase::fingir(true);
    CajaBase::tasas(400, 410);
    // «Liquidar efectivo» con sus tablas de verdad (la base común solo tiene la tabla vacía)
    Schema::drop('cash_movements');
    Schema::create('cash_movements', function ($t) {
        $t->id();
        $t->string('kind', 30);
        $t->date('occurred_on');
        foreach (['from_account_id', 'to_account_id', 'agency_id', 'created_by', 'voided_by'] as $c) {
            $t->unsignedBigInteger($c)->nullable();
        }
        $t->decimal('from_amount', 16, 2)->nullable();
        $t->decimal('to_amount', 16, 2)->nullable();
        $t->decimal('rate', 14, 4)->nullable();
        $t->decimal('fee', 16, 2)->default(0);
        $t->decimal('amount_usd', 14, 2)->default(0);
        $t->string('reference', 120)->nullable();
        $t->string('notes', 500)->nullable();
        $t->string('receipt_path')->nullable();
        $t->dateTime('voided_at')->nullable();
        $t->string('void_reason', 500)->nullable();
        $t->timestamps();
    });
    if (!Schema::hasColumn('expenses', 'cash_movement_id')) {
        Schema::table('expenses', fn ($t) => $t->unsignedBigInteger('cash_movement_id')->nullable());
    }
    Schema::table('payable_payments', fn ($t) => $t->unsignedBigInteger('cash_movement_id')->nullable());
    Schema::table('payable_payments', fn ($t) => $t->dateTime('voided_at')->nullable());
    Schema::create('accounts_payable', function ($t) {
        $t->id();
        $t->string('payee_type', 20);
        $t->unsignedBigInteger('agency_id')->nullable();
        $t->decimal('amount_usd', 12, 2)->default(0);
        $t->decimal('paid_amount', 12, 2)->default(0);
        $t->date('issued_at')->nullable();
        $t->dateTime('voided_at')->nullable();
        $t->timestamps();
    });
    if (!Schema::hasTable('agency_trips')) {
        Schema::create('agency_trips', fn ($t) => [$t->id(), $t->unsignedBigInteger('earning_id')->nullable(), $t->timestamps()]);
    }

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->agencia = PedidosBase::rol('Agencia', 'Centro');
    $this->cajaEur = CajaBase::cuenta('Caja euros', 'EUR', 'cash');
    $this->cajaUsd = CajaBase::cuenta('Caja USD', 'USD', 'cash');

    // Un pedido entregado el 20/12 por la agencia, con sus pagos en efectivo
    $this->entregado = function (array $pagos, array $extra = []): Order {
        $order = PedidosBase::pedidoEn('Entregado', $extra + ['agency_id' => $this->agencia->id, 'current_total_price' => 40,
            'delivered_at' => '2026-12-20 15:00:00', 'processed_at' => '2026-12-20 15:00:00']);
        foreach ($pagos as $method => $amount) {
            DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => $method, 'amount' => $amount, 'binance_usd_rate' => 400, 'eur_rate' => 410]);
        }
        app(CashLedger::class)->syncOrders([$order->id]);

        return $order;
    };
    // Los movimientos vivos de la caja de ese pedido: [parte => [moneda, monto, dólares]]
    $this->partes = fn (Order $o) => Tx::where('source_type', 'order')->where('source_id', $o->id)->whereNull('voided_at')->get()
        ->mapWithKeys(fn ($t) => [$t->leg => [$t->currency, (float) $t->amount, (float) $t->amount_usd]])->all();
    $this->saldo = fn (int $account) => round((float) Tx::where('financial_account_id', $account)->whereNull('voided_at')->sum('amount'), 2);
    $this->eurosDeAgencia = fn () => app(CashLedger::class)->agencyCashAccount($this->agencia->id, 'EUR')->id;
    $this->liquidar = function (array $data) {
        Sanctum::actingAs($this->admin);

        return $this->postJson("/api/finance/agencies/{$this->agencia->id}/settle", $data + ['currency' => 'EUR', 'occurred_on' => '2026-12-22']);
    };
});

afterEach(fn () => Carbon::setTestNow());

describe('lo que cobró la agencia en un pedido (orderCash)', function () {
    it('los euros van en euros, €1 por $1, y el vuelto se resta en su moneda', function (array $pagos, array $extra, array $neto) {
        $cash = EarningsService::orderCash(($this->entregado)($pagos, $extra)->fresh(['payments']), 400, 410);

        expect([$cash['net_usd'], $cash['net_ves'], $cash['net_eur']])->toEqual($neto);
    })->with([
        'solo euros' => [['EUROS_EFECTIVO' => 40], [], [0, 0, 40]],
        'euros con vuelto en dólares' => [['EUROS_EFECTIVO' => 50], ['change_amount' => 10, 'change_amount_agency' => 10, 'change_covered_by' => 'agency', 'change_method_agency' => 'DOLARES_EFECTIVO'], [-10, 0, 50]],
        'euros con vuelto en bolívares' => [['EUROS_EFECTIVO' => 50], ['change_amount' => 10, 'change_amount_agency' => 10, 'change_covered_by' => 'agency', 'change_method_agency' => 'BOLIVARES_EFECTIVO'], [0, -4100, 50]],
        'euros y dólares' => [['EUROS_EFECTIVO' => 25, 'DOLARES_EFECTIVO' => 15], [], [15, 0, 25]],
        'euros y bolívares' => [['EUROS_EFECTIVO' => 25, 'BOLIVARES_EFECTIVO' => 15], [], [0, 6000, 25]],
        'euros y pago móvil' => [['EUROS_EFECTIVO' => 25, 'PAGOMOVIL' => 15], [], [0, 0, 25]],
        'sin euros, como siempre' => [['DOLARES_EFECTIVO' => 40], [], [40, 0, 0]],
    ]);
});

describe('la Liquidación de Agencias', function () {
    it('dice los euros por pedido y en total, aparte; uno sin entregar no cuenta', function () {
        ($this->entregado)(['EUROS_EFECTIVO' => 40]);
        ($this->entregado)(['EUROS_EFECTIVO' => 25.5, 'DOLARES_EFECTIVO' => 14.5]);
        $enRuta = ($this->entregado)(['EUROS_EFECTIVO' => 99]);
        DB::table('orders')->where('id', $enRuta->id)->update(['status_id' => PedidosBase::estado('En ruta')]);

        $a = app(EarningsService::class)->calculateAgencySettlement(Carbon::parse('2026-12-20'), Carbon::parse('2026-12-20'))->first();
        expect($a)->toMatchArray(['total_collected_eur' => 65.5, 'balance_eur' => 65.5, 'total_net_eur' => 65.5, 'balance_usd' => 14.5])
            ->and($a['balance_ves'])->toEqual(0)
            ->and(collect($a['order_details'])->pluck('net_eur')->all())->toEqual([40, 25.5])
            // la agencia también ve los suyos
            ->and(EarningsService::withoutTrips($a))->toHaveKeys(['total_net_eur', 'balance_eur']);
    });
});

describe('la caja: «Efectivo pendiente — Agencia (EUR)»', function () {
    it('entregar crea la parte en euros; sacarlo de «Entregado» la anula; el repaso dos veces no duplica', function () {
        $o = ($this->entregado)(['EUROS_EFECTIVO' => 40]);
        expect(($this->partes)($o))->toEqual(['cash_eur' => ['EUR', 40, 40]])
            ->and(($this->saldo)(($this->eurosDeAgencia)()))->toBe(40.0)
            ->and(app(CashLedger::class)->agencyCashAccount($this->agencia->id, 'EUR')->name)->toBe('Efectivo pendiente — Centro (EUR)');

        app(CashLedger::class)->syncOrders([$o->id]);
        app(CashLedger::class)->syncOrders([$o->id]);
        expect(($this->saldo)(($this->eurosDeAgencia)()))->toBe(40.0);

        DB::table('orders')->where('id', $o->id)->update(['status_id' => PedidosBase::estado('En ruta')]);
        app(CashLedger::class)->syncOrders([$o->id]);
        expect(($this->partes)($o))->toBe([])->and(($this->saldo)(($this->eurosDeAgencia)()))->toBe(0.0);
    });

    it('si el pago pasa de euros a dólares, se mueve a los dólares', function () {
        $o = ($this->entregado)(['EUROS_EFECTIVO' => 40]);
        DB::table('order_payments')->where('order_id', $o->id)->update(['method' => 'DOLARES_EFECTIVO']);
        app(CashLedger::class)->syncOrders([$o->id]);

        expect(($this->partes)($o))->toEqual(['cash_usd' => ['USD', 40, 40]]);
    });

    it('una encomienda vieja pagada en euros a la agencia cuenta igual que una en dólares', function () {
        expect(($this->partes)(($this->entregado)(['EUROS_EFECTIVO' => 40], ['courier_shipment' => true])))->toEqual(['cash_eur' => ['EUR', 40, 40]])
            ->and(($this->partes)(($this->entregado)(['DOLARES_EFECTIVO' => 40], ['courier_shipment' => true])))->toEqual(['cash_usd' => ['USD', 40, 40]]);
    });

    it('los euros de un repartidor propio todavía no se cuentan (pregunta 3); sus dólares, como siempre', function () {
        $o = ($this->entregado)(['EUROS_EFECTIVO' => 25, 'DOLARES_EFECTIVO' => 15], ['agency_id' => null]);

        expect(($this->partes)($o))->toEqual(['cash_usd' => ['USD', 15, 15]])
            ->and(DB::table('financial_accounts')->where('currency', 'EUR')->where('kind', 'agency_cash')->count())->toBe(0);
    });
});

describe('«Liquidar efectivo» en euros', function () {
    beforeEach(fn () => ($this->entregado)(['EUROS_EFECTIVO' => 40]));

    it('lo que entrega pasa a la cuenta en euros, sin tasa; anularlo lo devuelve', function () {
        ($this->liquidar)(['delivered' => 30, 'to_account_id' => $this->cajaEur])->assertOk();
        expect(($this->saldo)(($this->eurosDeAgencia)()))->toBe(10.0)->and(($this->saldo)($this->cajaEur))->toBe(30.0);
        $movement = App\Models\CashMovement::first();
        expect((float) $movement->amount_usd)->toBe(30.0)->and($movement->rate)->toBeNull();

        app(App\Services\Finance\CashMovements::class)->void($movement, 'Me equivoqué', 1);
        expect(($this->saldo)(($this->eurosDeAgencia)()))->toBe(40.0)->and(($this->saldo)($this->cajaEur))->toBe(0.0);
    });

    it('a una cuenta en dólares, no; y descontar de lo que se le debe tampoco: no se mueve nada', function () {
        ($this->liquidar)(['delivered' => 30, 'to_account_id' => $this->cajaUsd])->assertStatus(422)
            ->assertJsonPath('message', 'La cuenta Caja USD es en USD: el efectivo en euros va a una cuenta de esa moneda.');
        ($this->liquidar)(['delivered' => 30, 'to_account_id' => $this->cajaEur, 'compensation' => 5])->assertStatus(422)
            ->assertJsonPath('message', 'Los euros solo se entregan: lo que se le debe a la agencia se descuenta de sus dólares o de sus bolívares.');
        // y los dólares no van a una cuenta en euros
        ($this->liquidar)(['currency' => 'USD', 'delivered' => 30, 'to_account_id' => $this->cajaEur])->assertStatus(422);
        expect(DB::table('cash_movements')->count())->toBe(0)->and(($this->saldo)(($this->eurosDeAgencia)()))->toBe(40.0);
    });
});

describe('un reembolso o un vuelto nunca salen de una cuenta en euros (restaría dólares como si fueran euros)', function () {
    it('«Poner cuenta» de un reembolso: 422 con una en euros; con una en dólares, sale de ella', function () {
        $o = ($this->entregado)(['DOLARES_EFECTIVO' => 40]);
        $refund = OrderRefund::create(['order_id' => $o->id, 'amount_usd' => 10, 'method' => 'Efectivo', 'refunded_at' => '2026-12-21']);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/finance/refunds/{$refund->id}/account", ['financial_account_id' => $this->cajaEur])->assertStatus(422);
        expect($refund->fresh()->financial_account_id)->toBeNull()->and(($this->saldo)($this->cajaEur))->toBe(0.0);
        $this->putJson("/api/finance/refunds/{$refund->id}/account", ['financial_account_id' => $this->cajaUsd])->assertOk();
        expect(($this->saldo)($this->cajaUsd))->toBe(-10.0);
    });

    it('un reembolso de antes, con una cuenta en euros ya guardada: el repaso lo saca de ella y vuelve a «sin cuenta»', function () {
        $o = ($this->entregado)(['DOLARES_EFECTIVO' => 40]);
        $refund = OrderRefund::create(['order_id' => $o->id, 'amount_usd' => 10, 'method' => 'Efectivo', 'refunded_at' => '2026-12-21']);
        DB::table('order_refunds')->where('id', $refund->id)->update(['financial_account_id' => $this->cajaEur]);
        app(CashLedger::class)->syncRefund($refund->id);
        expect(($this->saldo)($this->cajaEur))->toBe(0.0);

        Sanctum::actingAs($this->admin);
        expect(collect($this->getJson('/api/finance/cash')->assertOk()->json('warnings.refunds_without_account'))->pluck('id')->all())->toBe([$refund->id]);
    });

    it('si el método apunta a una cuenta en euros, no sale de ella (queda en la lista de «sin cuenta»)', function () {
        CajaBase::cuentaEmpresa('Zelle', 'zelle', 'USD', $this->cajaEur);
        $o = ($this->entregado)(['DOLARES_EFECTIVO' => 45], ['change_covered_by' => 'company', 'change_amount' => 5, 'change_amount_company' => 5, 'change_method_company' => 'ZELLE_DOLARES']);
        $refund = OrderRefund::create(['order_id' => $o->id, 'amount_usd' => 10, 'method' => 'Zelle', 'refunded_at' => '2026-12-21']);
        app(CashLedger::class)->syncRefund($refund);

        expect(($this->saldo)($this->cajaEur))->toBe(0.0)->and(($this->partes)($o))->not->toHaveKey('change');
    });
});

describe('el asistente', function () {
    beforeEach(fn () => ($this->entregado)(['EUROS_EFECTIVO' => 40]));

    it('«efectivo de las agencias»: la que solo tiene euros no sale en cero, y la tabla trae su columna', function () {
        $r = app(App\Services\Assistant\Tools\AgencyCashTool::class)->run(['periodo' => null, 'desde' => '2026-12-20', 'hasta' => '2026-12-20', 'agencia' => null, 'grafico' => false]);
        expect($r->data['agencias'][0])->toMatchArray(['saldo_del_periodo' => '$0,00, Bs 0,00 y €40,00', 'tiene_hoy_sin_entregar' => '€40,00'])
            ->and(collect($r->display[0]['columns'])->firstWhere('key', 'eur'))->toBe(['key' => 'eur', 'label' => 'Saldo €', 'format' => 'eur'])
            ->and($r->display[0]['rows'][0]['values']['eur'])->toBe(40.0);
    });

    it('«caja»: los euros de la agencia, en euros, también si falta la tasa del BCV', function () {
        DB::table('settings')->where('key', 'rate_bcv_usd')->delete();
        $r = app(App\Services\Assistant\Tools\CashTool::class)->run([]);
        expect($r->data['efectivo_en_agencias'])->toBe([['agencia' => 'Efectivo pendiente — Centro (EUR)', 'monto' => '40,00 EUR']])
            ->and($r->data['total_en_agencias'])->toBe(['40,00 EUR']);
    });
});

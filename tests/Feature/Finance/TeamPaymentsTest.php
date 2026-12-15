<?php

use App\Models\Expense;
use App\Models\FinancialTransaction as Tx;
use App\Models\TeamPayment;
use App\Services\Editors\Commissions;
use App\Services\Finance\CashLedger;
use App\Services\Finance\ExpenseLedger;
use App\Services\Finance\TeamPayments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CajaBase;
use Tests\Support\PedidosBase;

// Plan «.237» (dinero-13 = calendario-6, dueño 14/12/2026): «Registrar pago» por persona y semana (vendedoras) o por persona
// y quincena (líder de editores), con monto, fecha y cuenta. Sale de la caja como «Pago al equipo (comisiones)» y la ganancia
// no cambia. No se paga dos veces; un pago se anula con su motivo. En la base en memoria; hoy es el lunes 14/12/2026.

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    CajaBase::esquema();
    Http::preventStrayRequests();
    Notification::fake();

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->lider = PedidosBase::rol('Editor líder', 'Leo', 5);
    $this->carla = PedidosBase::rol('Vendedor', 'Carla', 8);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 9);
    $this->cajaUsd = CajaBase::cuenta('Caja USD', 'USD', 'cash');
    $this->banesco = CajaBase::cuenta('Banesco', 'VES');
    $this->euros = CajaBase::cuenta('Euros', 'EUR', 'cash');
    $this->agenciaCash = CajaBase::cuenta('Efectivo pendiente — Centro (USD)', 'USD', 'agency_cash');

    // Carla ganó en la semana del 07/12 al 13/12: $15 de comisiones, $2 de upsells y $3,50 de líder ($20,50). Gigi, nada
    DB::table('earnings')->insert([
        ['user_id' => 8, 'role_type' => 'vendedor', 'amount_usd' => 15, 'earning_date' => '2026-12-09'],
        ['user_id' => 8, 'role_type' => 'upsell', 'amount_usd' => 2, 'earning_date' => '2026-12-13'],
        ['user_id' => 9, 'role_type' => 'vendedor', 'amount_usd' => 7, 'earning_date' => '2026-12-14'], // de la semana que corre
    ]);
    DB::table('leader_commissions')->insert(['leader_id' => 8, 'amount_usd' => 3.5, 'earning_date' => '2026-12-11']);

    $this->pagar = function (array $body = []) {
        Sanctum::actingAs($this->admin);

        return $this->postJson('/api/finance/team-payments', $body + ['kind' => 'seller_week', 'user_id' => 8, 'period_start' => '2026-12-07',
            'period_end' => '2026-12-13', 'amount' => 20.5, 'currency' => 'USD', 'paid_at' => '2026-12-14', 'financial_account_id' => $this->cajaUsd]);
    };
    $this->salida = fn (TeamPayment $p) => Tx::where('source_type', 'team_payment')->where('source_id', $p->id)->whereNull('voided_at')->get();
});

afterEach(fn () => Carbon::setTestNow());

describe('«Registrar pago» a una vendedora', function () {
    it('anota lo que ganó y lo que se pagó, y sale de la caja ese día como «Pago al equipo (comisiones)»', function () {
        ($this->pagar)()->assertCreated()->assertJson(['message' => 'Pago registrado: $20,50 a Carla (semana del 7/12 al 13/12), desde Caja USD.']);

        $p = TeamPayment::sole();
        expect($p->only(['kind', 'user_id', 'earned_usd', 'amount', 'currency', 'amount_usd', 'financial_account_id', 'recorded_by']))
            ->toBe(['kind' => 'seller_week', 'user_id' => 8, 'earned_usd' => 20.5, 'amount' => 20.5, 'currency' => 'USD', 'amount_usd' => 20.5,
                'financial_account_id' => $this->cajaUsd, 'recorded_by' => 1])
            ->and($p->period_end->toDateString())->toBe('2026-12-13');
        $tx = ($this->salida)($p)->sole();
        expect($tx->only(['financial_account_id', 'kind', 'amount', 'currency', 'amount_usd']))
            ->toBe(['financial_account_id' => $this->cajaUsd, 'kind' => Tx::TEAM_PAYMENT, 'amount' => -20.5, 'currency' => 'USD', 'amount_usd' => -20.5])
            ->and($tx->occurred_on->toDateString())->toBe('2026-12-14')
            ->and($tx->description)->toBe('Pago a Carla: semana del 7/12 al 13/12');
    });

    it('en bolívares, con su tasa', function () {
        ($this->pagar)(['amount' => 8200, 'currency' => 'VES', 'rate' => 400, 'financial_account_id' => $this->banesco])->assertCreated();
        expect(($this->salida)(TeamPayment::sole())->sole()->only(['amount', 'currency', 'amount_usd', 'rate']))
            ->toBe(['amount' => -8200.0, 'currency' => 'VES', 'amount_usd' => -20.5, 'rate' => 400.0]);
    });

    it('no se paga dos veces la misma semana', function () {
        ($this->pagar)()->assertCreated();
        ($this->pagar)()->assertStatus(422)
            ->assertJson(['message' => 'Ya registraste el pago de Carla de esa semana ($20,50, el 14/12). Si fue un error, anúlalo primero.']);
        expect(TeamPayment::count())->toBe(1);
    });

    it('solo una semana que ya terminó, que empieza un lunes, de alguien que ganó comisiones y con fecha que no sea futura', function () {
        ($this->pagar)(['period_start' => '2026-12-14', 'period_end' => '2026-12-20'])->assertStatus(422)->assertJson(['message' => 'Esa semana todavía no termina.']);
        ($this->pagar)(['period_start' => '2026-12-08'])->assertStatus(422)->assertJson(['message' => 'La semana tiene que empezar un lunes.']);
        ($this->pagar)(['user_id' => 9])->assertStatus(422)->assertJson(['message' => 'Gigi no ganó comisiones esa semana.']);
        ($this->pagar)(['paid_at' => '2026-12-15'])->assertStatus(422)->assertJson(['message' => 'La fecha no puede ser futura.']);
        expect(TeamPayment::count())->toBe(0);
    });

    it('la cuenta: obligatoria, de la caja (no el efectivo de una agencia) y en la moneda del pago', function () {
        ($this->pagar)(['financial_account_id' => null])->assertStatus(422)->assertJson(['message' => 'Elige la cuenta de la caja.']);
        ($this->pagar)(['financial_account_id' => $this->agenciaCash])->assertStatus(422);
        ($this->pagar)(['financial_account_id' => $this->euros])->assertStatus(422);
        expect(TeamPayment::count())->toBe(0);
    });

    it('anular: el movimiento de la caja se anula con el motivo y se puede registrar otra vez', function () {
        ($this->pagar)()->assertCreated();
        $p = TeamPayment::sole();
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/finance/team-payments/{$p->id}/void", ['reason' => ''])->assertStatus(422)->assertJson(['message' => 'Escribe por qué se anula.']);
        $this->postJson("/api/finance/team-payments/{$p->id}/void", ['reason' => 'error'])->assertOk()->assertJson(['message' => 'Pago anulado: vuelve a quedar por pagar.']);

        expect(Tx::where('source_type', 'team_payment')->where('source_id', $p->id)->value('void_reason'))->toBe('Se anuló el pago: error')
            ->and(($this->salida)($p))->toHaveCount(0)
            ->and(TeamPayment::find($p->id)->only(['void_reason', 'voided_by']))->toBe(['void_reason' => 'error', 'voided_by' => 1]);
        ($this->pagar)()->assertCreated();
        expect(TeamPayments::paidMap('seller_week', ['2026-12-07'])['2026-12-07'][8]['amount_usd'])->toBe(20.5);
    });

    it('la ganancia no cambia: no es un gasto', function () {
        $ledger = fn () => app(ExpenseLedger::class)->forRange(CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'))['total'];
        expect($ledger())->toBe(0.0);
        ($this->pagar)()->assertCreated();
        expect($ledger())->toBe(0.0)
            ->and(Expense::count())->toBe(0);
    });

    it('el Gerente y la vendedora no registran pagos', function () {
        Sanctum::actingAs(PedidosBase::rol('Gerente', 'Geri'));
        $this->postJson('/api/finance/team-payments', ['kind' => 'seller_week'])->assertForbidden();
        Sanctum::actingAs($this->carla);
        $this->postJson('/api/finance/team-payments', ['kind' => 'seller_week'])->assertForbidden();
    });

    it('«todo de nuevo» dos veces no anula ni repite el movimiento', function () {
        ($this->pagar)()->assertCreated();
        app(CashLedger::class)->resyncAll();
        app(CashLedger::class)->resyncAll();
        expect(Tx::where('source_type', 'team_payment')->count())->toBe(1)
            ->and(Tx::where('source_type', 'team_payment')->whereNull('voided_at')->count())->toBe(1);
    });

    it('lo pagado de cada semana, para el calendario; sin semanas no pregunta nada', function () {
        ($this->pagar)()->assertCreated();
        DB::enableQueryLog();
        expect(TeamPayments::paidMap('seller_week', []))->toBe([])
            ->and(DB::getQueryLog())->toBe([]);
        DB::disableQueryLog();
        $row = TeamPayments::paidMap('seller_week', ['2026-12-07', '2026-11-30']);
        expect(array_keys($row))->toBe(['2026-12-07'])
            ->and($row['2026-12-07'][8])->toMatchArray(['amount' => 20.5, 'currency' => 'USD', 'amount_usd' => 20.5, 'paid_at' => '2026-12-14', 'account' => 'Caja USD']);
    });
});

describe('«Registrar pago» al líder de editores', function () {
    it('desde que su quincena se congela, con lo congelado como lo que ganó', function () {
        DB::table('editor_commissions')->insert(['user_id' => 5, 'period_start' => '2026-12-01', 'period_end' => '2026-12-15', 'payday' => '2026-12-15',
            'amount_usd' => 22.5, 'frozen_at' => '2026-12-15 00:50:00']);
        Carbon::setTestNow('2026-12-15 10:00:00');
        ($this->pagar)(['kind' => 'editor_leader', 'user_id' => 5, 'period_start' => '2026-12-01', 'period_end' => '2026-12-15', 'amount' => 22.5, 'paid_at' => '2026-12-15'])
            ->assertCreated()->assertJson(['message' => 'Pago registrado: $22,50 a Leo (quincena del 1/12 al 15/12), desde Caja USD.']);

        expect(TeamPayment::sole()->earned_usd)->toBe(22.5)
            ->and(($this->salida)(TeamPayment::sole())->sole()->description)->toBe('Comisión del líder de editores de Leo: del 1/12 al 15/12')
            ->and(app(Commissions::class)->paid(5, '2026-12-01', '2026-12-15'))->toBeTrue()
            ->and(app(Commissions::class)->paid(5, '2026-11-14', '2026-11-30'))->toBeFalse();
    });

    it('antes de congelar no se puede, y a alguien que no es líder tampoco', function () {
        Carbon::setTestNow('2026-12-10 10:00:00');
        ($this->pagar)(['kind' => 'editor_leader', 'user_id' => 5, 'period_start' => '2026-12-01', 'period_end' => '2026-12-15', 'amount' => 22.5, 'paid_at' => '2026-12-10'])
            ->assertStatus(422)->assertJson(['message' => 'Esa quincena todavía no se congela: se paga desde el mar 15/12.']);
        ($this->pagar)(['kind' => 'editor_leader', 'user_id' => 8, 'period_start' => '2026-12-01', 'period_end' => '2026-12-15', 'amount' => 22.5, 'paid_at' => '2026-12-10'])
            ->assertStatus(422)->assertJson(['message' => 'Carla no es líder de editores.']);
    });
});

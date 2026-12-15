<?php

use App\Models\FinancialTransaction as Tx;
use App\Models\RiderPayout;
use App\Services\Finance\CashLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CajaBase;
use Tests\Support\PedidosBase;

// Plan «.237» (dinero-13, logística propia; dueño 14/12/2026): lo que la operadora le paga a un repartidor propio («Logística
// propia» › «Pagos») sale de la caja cuando el Admin dice de qué cuenta salió, en Finanzas › «Caja» › «Pagos a repartidores
// sin cuenta». La operadora paga igual que antes. En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    CajaBase::esquema();
    Http::preventStrayRequests();
    Notification::fake();
    CajaBase::tasas(400, 410);
    Schema::table('logistics_centers', fn ($t) => $t->string('name')->nullable());

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->rider = PedidosBase::rol('Repartidor', 'Pedro');
    $this->centro = DB::table('logistics_centers')->insertGetId(['city_id' => 1, 'name' => 'Centro']);
    $this->cajaUsd = CajaBase::cuenta('Caja USD', 'USD', 'cash');
    $this->banesco = CajaBase::cuenta('Banesco', 'VES');
    $this->euros = CajaBase::cuenta('Euros', 'EUR', 'cash');

    $this->pago = fn (string $day = '2026-12-10', array $extra = []) => RiderPayout::create($extra + ['rider_id' => $this->rider->id, 'center_id' => $this->centro,
        'pay_date' => $day, 'amount_usd' => 12, 'method' => 'efectivo_usd', 'paid_by' => $this->admin->id, 'paid_at' => "{$day} 18:00:00", 'created_at' => now()]);
    $this->salida = fn (RiderPayout $p) => Tx::where('source_type', 'rider_payout')->where('source_id', $p->id)->whereNull('voided_at')->get();
    $this->lista = function () {
        Sanctum::actingAs($this->admin);

        return $this->getJson('/api/finance/cash')->assertOk()->json('warnings.rider_payouts_without_account');
    };
    $this->poner = function (RiderPayout $p, int $account, ?float $bs = null) {
        Sanctum::actingAs($this->admin);

        return $this->putJson("/api/finance/rider-payouts/{$p->id}/account", array_filter(['financial_account_id' => $account, 'amount' => $bs], fn ($v) => $v !== null));
    };
});

afterEach(fn () => Carbon::setTestNow());

describe('«Pagos a repartidores sin cuenta» (dinero-13)', function () {
    it('el pago de la operadora no sale de la caja hasta que se dice la cuenta, y sale en la lista', function () {
        $p = ($this->pago)();
        expect(($this->salida)($p))->toHaveCount(0)
            ->and(($this->lista)())->toEqual([[
                'id' => $p->id, 'rider' => 'Pedro', 'center' => 'Centro', 'amount_usd' => 12.0, 'method_label' => 'Efectivo en dólares', 'pay_date' => '2026-12-10',
            ]]);
    });

    it('«Poner cuenta» › «Caja USD»: sale como «Pago a repartidores propios» el día que se pagó', function () {
        $p = ($this->pago)();
        ($this->poner)($p, $this->cajaUsd)->assertOk()->assertJson(['message' => 'El pago a Pedro sale de Caja USD.']);

        $tx = ($this->salida)($p)->sole();
        expect($tx->only(['financial_account_id', 'kind', 'amount', 'currency', 'amount_usd']))
            ->toBe(['financial_account_id' => $this->cajaUsd, 'kind' => Tx::RIDER_PAYMENT, 'amount' => -12.0, 'currency' => 'USD', 'amount_usd' => -12.0])
            ->and($tx->occurred_on->toDateString())->toBe('2026-12-10')
            ->and($tx->description)->toBe('Pago a Pedro (Centro) del 10/12')
            ->and(($this->lista)())->toBe([]);
    });

    it('en bolívares sin escribir los Bs: a la Binance de ese momento, y queda fijo aunque la tasa cambie', function () {
        $p = ($this->pago)();
        ($this->poner)($p, $this->banesco)->assertOk();
        expect(RiderPayout::find($p->id)->paid_ves)->toBe(4800.0)
            ->and(($this->salida)($p)->sole()->amount)->toBe(-4800.0);

        CajaBase::tasas(410, 410);
        app(CashLedger::class)->resyncAll();
        expect(Tx::where('source_type', 'rider_payout')->whereNotNull('voided_at')->count())->toBe(0)
            ->and(($this->salida)($p)->sole()->amount)->toBe(-4800.0);
    });

    it('con los Bs escritos, sale ese monto', function () {
        $p = ($this->pago)();
        ($this->poner)($p, $this->banesco, 5000)->assertOk();
        expect(($this->salida)($p)->sole()->only(['amount', 'amount_usd']))->toBe(['amount' => -5000.0, 'amount_usd' => -12.0]);
    });

    it('lo de antes del arranque de la caja no sale en la lista', function () {
        ($this->pago)('2026-10-10');
        expect(($this->lista)())->toBe([]);
    });

    it('una cuenta en euros no se puede', function () {
        $p = ($this->pago)();
        ($this->poner)($p, $this->euros)->assertStatus(422)->assertJson(['message' => 'Esa cuenta es en euros: elige una en dólares, USDT o bolívares.']);
        expect(RiderPayout::find($p->id)->financial_account_id)->toBeNull();
    });

    it('la operadora y el Gerente no ponen cuentas', function () {
        $p = ($this->pago)();
        foreach (['Operador logístico', 'Gerente'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            $this->putJson("/api/finance/rider-payouts/{$p->id}/account", ['financial_account_id' => $this->cajaUsd])->assertForbidden();
        }
        expect(($this->salida)($p))->toHaveCount(0);
    });
});

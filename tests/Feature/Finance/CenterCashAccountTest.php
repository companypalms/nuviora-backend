<?php

use App\Models\CashMovement;
use App\Models\FinancialAuditLog;
use App\Models\FinancialTransaction as Tx;
use App\Services\Finance\CashDashboard;
use App\Services\Finance\CashLedger;
use App\Services\Finance\CashMovements;
use App\Services\Finance\MissingAccounts;
use App\Services\Logistics\CenterCash;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CajaBase;
use Tests\Support\PedidosBase;

// .251 (dinero-13, la caja del centro; el dueño eligió «sí, en una versión chica aparte, justo después»): el
// efectivo que la caja del centro le entrega al Admin («Torre de control» › «Me lo entregaron») entra a la caja de Finanzas
// cuando el Admin dice a qué cuenta entró, en Finanzas › «Caja» › «Efectivo del centro sin cuenta». Es un movimiento interno,
// como «Liquidar efectivo»: sale de «Efectivo pendiente — repartidores propios» y entra a la cuenta elegida. «Me lo
// entregaron» no cambia. En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    CajaBase::esquema();
    Http::preventStrayRequests();
    Notification::fake();
    CajaBase::tasas(400, 410);
    Schema::table('logistics_centers', fn ($t) => $t->string('name')->nullable());

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->centro = DB::table('logistics_centers')->insertGetId(['city_id' => 1, 'name' => 'Centro Caracas']);
    $this->cajaUsd = CajaBase::cuenta('Caja USD', 'USD', 'cash');
    $this->binance = CajaBase::cuenta('Binance', 'USDT', 'wallet');
    $this->banesco = CajaBase::cuenta('Banesco', 'VES');
    $this->euros = CajaBase::cuenta('Euros', 'EUR', 'cash');
    $this->vieja = CajaBase::cuenta('Vieja', 'USD', 'cash', false);

    // «Me lo entregaron»: la operadora le entregó al Admin $50 y Bs 2.000 el 12/12 (lo mismo que escribe CenterCash::deliverToAdmin;
    // recorded_by es quien lo marcó, el que recibió el efectivo)
    $this->entrega = fn (float $usd = 50, float $ves = 2000, string $when = '2026-12-12 18:00:00', ?string $method = 'efectivo', ?int $by = null, ?string $note = null) => DB::table('center_cash_movements')
        ->insertGetId(['center_id' => $this->centro, 'type' => CenterCash::DELIVERED_TO_ADMIN, 'usd' => $usd, 'ves' => $ves, 'method' => $method,
            'note' => $note, 'recorded_by' => $by ?? $this->admin->id, 'created_at' => $when]);
    $this->movimientos = fn (int $id) => Tx::where('source_type', 'center_cash')->where('source_id', $id)->whereNull('voided_at')->orderBy('id')->get();
    $this->saldo = fn (string $name) => app(CashLedger::class)->balances()->firstWhere('name', $name)['balance'] ?? null;
    $this->lista = function () {
        Sanctum::actingAs($this->admin);

        return $this->getJson('/api/finance/cash')->assertOk()->json('warnings.center_cash_without_account');
    };
    $this->poner = function (int $id, ?int $usd, ?int $ves) {
        Sanctum::actingAs($this->admin);

        return $this->putJson("/api/finance/center-cash/{$id}/account", array_filter(['usd_account_id' => $usd, 'ves_account_id' => $ves], fn ($v) => $v !== null));
    };
});

afterEach(fn () => Carbon::setTestNow());

describe('«Efectivo del centro sin cuenta» (dinero-13, la caja del centro)', function () {
    it('la entrega no entra a la caja hasta que se dice a qué cuenta entró, y sale en la lista', function () {
        $id = ($this->entrega)();
        expect(($this->movimientos)($id))->toHaveCount(0)
            ->and(($this->lista)())->toEqual([[
                'id' => $id, 'center' => 'Centro Caracas', 'usd' => 50.0, 'ves' => 2000.0, 'usd_missing' => true, 'ves_missing' => true,
                'method' => 'efectivo', 'delivered_on' => '2026-12-12', 'received_by' => 'Dueño', 'note' => null,
            ]]);
    });

    it('dice quién marcó «Me lo entregaron» (quien tiene el efectivo; también lo marca el Master) y su nota', function () {
        $master = PedidosBase::rol('Master', 'Ana Pérez');
        $id = ($this->entrega)(30, 0, '2026-12-13 09:00:00', null, $master->id, 'Lo guardo en la oficina');
        expect(($this->lista)())->toEqual([[
            'id' => $id, 'center' => 'Centro Caracas', 'usd' => 30.0, 'ves' => 0.0, 'usd_missing' => true, 'ves_missing' => false,
            'method' => null, 'delivered_on' => '2026-12-13', 'received_by' => 'Ana Pérez', 'note' => 'Lo guardo en la oficina',
        ]]);

        // Si ese usuario ya no existe, no se inventa un nombre
        DB::table('users')->where('id', $master->id)->delete();
        expect(($this->lista)()[0]['received_by'])->toBeNull();
    });

    it('con las dos cuentas: sale de «Efectivo pendiente — repartidores propios» y entra a las elegidas, y no es entrada ni salida del negocio', function () {
        // Lo que mira el tablero de la caja (las deudas y los cobros), vacío
        Schema::create('accounts_payable', fn ($t) => [$t->id(), $t->string('source_type')->nullable(), $t->unsignedBigInteger('source_id')->nullable(), $t->timestamp('voided_at')->nullable(), $t->timestamps()]);
        (require database_path('migrations/2026_10_10_090000_create_agency_closures_tables.php'))->up(); // y las semanas de las agencias sin aprobar
        Schema::create('accounts_receivable', fn ($t) => [$t->id(), $t->timestamp('voided_at')->nullable(), $t->timestamps()]);
        $id = ($this->entrega)();

        ($this->poner)($id, $this->cajaUsd, $this->banesco)->assertOk()
            ->assertJson(['message' => 'El efectivo de Centro Caracas entró a Caja USD (los dólares) y a Banesco (los bolívares).']);

        expect(($this->saldo)('Efectivo pendiente — repartidores propios (USD)'))->toBe(-50.0)
            ->and(($this->saldo)('Efectivo pendiente — repartidores propios (Bs)'))->toBe(-2000.0)
            ->and(($this->saldo)('Caja USD'))->toBe(50.0)
            ->and(($this->saldo)('Banesco'))->toBe(2000.0);

        $legs = ($this->movimientos)($id)->keyBy('leg');
        expect($legs->keys()->sort()->values()->all())->toBe(['in_usd', 'in_ves', 'out_usd', 'out_ves'])
            ->and($legs->every(fn (Tx $t) => in_array($t->kind, Tx::INTERNAL, true)))->toBeTrue()
            ->and($legs['out_usd']->only(['kind', 'amount', 'currency', 'rate', 'amount_usd']))
            ->toBe(['kind' => Tx::AGENCY_SETTLEMENT_OUT, 'amount' => -50.0, 'currency' => 'USD', 'rate' => 1.0, 'amount_usd' => -50.0])
            ->and($legs['in_usd']->only(['financial_account_id', 'kind', 'amount', 'currency', 'amount_usd']))
            ->toBe(['financial_account_id' => $this->cajaUsd, 'kind' => Tx::AGENCY_SETTLEMENT_IN, 'amount' => 50.0, 'currency' => 'USD', 'amount_usd' => 50.0])
            // Los Bs a la Binance de ese momento (400): Bs 2.000 ≈ $5
            ->and($legs['out_ves']->only(['amount', 'currency', 'rate', 'amount_usd']))->toBe(['amount' => -2000.0, 'currency' => 'VES', 'rate' => 400.0, 'amount_usd' => -5.0])
            ->and($legs['in_ves']->only(['financial_account_id', 'amount', 'currency', 'rate', 'amount_usd']))
            ->toBe(['financial_account_id' => $this->banesco, 'amount' => 2000.0, 'currency' => 'VES', 'rate' => 400.0, 'amount_usd' => 5.0])
            ->and($legs->map(fn (Tx $t) => $t->occurred_on->toDateString())->unique()->values()->all())->toBe(['2026-12-12'])
            ->and($legs['in_usd']->description)->toBe('Entrega de la caja del centro (Centro Caracas) del 12/12')
            ->and((float) DB::table('center_cash_movements')->where('id', $id)->value('ves_rate'))->toBe(400.0)
            ->and(($this->lista)())->toBe([]);

        // «En qué salió» y «En qué entró» no cambian: es dinero del negocio que pasa de un lugar a otro. La caja disponible
        // sube $55 y el efectivo de las agencias y repartidores baja lo mismo
        $tablero = app(CashDashboard::class)->build('2026-12-01', '2026-12-31');
        expect($tablero['outflow_by_kind']->all())->toBe([])
            ->and($tablero['inflow_by_kind']->all())->toBe([])
            ->and($tablero['outflow_usd'])->toBe(0.0)
            ->and($tablero['inflow_usd'])->toBe(0.0)
            ->and($tablero['available_usd'])->toBe(55.0)
            ->and($tablero['agencies_usd'])->toBe(-55.0);

        $log = FinancialAuditLog::where('action', 'center_cash_account_set')->sole();
        expect($log->subject_type)->toBe('center_cash_movement')
            ->and($log->subject_id)->toBe($id)
            ->and($log->user_id)->toBe($this->admin->id);
    });

    it('lo que entró por los repartidores propios queda en 0 cuando el Admin dice a qué cuenta entró', function () {
        $order = PedidosBase::pedidoEn('Entregado', ['name' => '#P9100', 'agency_id' => null, 'delivered_at' => '2026-12-10 15:00:00', 'current_total_price' => 50]);
        DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => 'DOLARES_EFECTIVO', 'amount' => 50]);
        app(CashLedger::class)->syncOrders([$order->id]);
        expect(($this->saldo)('Efectivo pendiente — repartidores propios (USD)'))->toBe(50.0);

        $id = ($this->entrega)(50, 0);
        ($this->poner)($id, $this->cajaUsd, null)->assertOk()->assertJson(['message' => 'El efectivo de Centro Caracas entró a Caja USD (los dólares).']);

        expect(($this->saldo)('Efectivo pendiente — repartidores propios (USD)'))->toBe(0.0)
            ->and(($this->saldo)('Caja USD'))->toBe(50.0)
            ->and(($this->movimientos)($id)->pluck('leg')->sort()->values()->all())->toBe(['in_usd', 'out_usd'])
            ->and(($this->lista)())->toBe([]);
    });

    it('en dos veces: los dólares a una cuenta USDT y después los bolívares, con la Binance de ese momento, que queda fija', function () {
        $id = ($this->entrega)();
        ($this->poner)($id, $this->binance, null)->assertOk()->assertJson(['message' => 'El efectivo de Centro Caracas entró a Binance (los dólares).']);
        expect(($this->lista)())->toEqual([[
            'id' => $id, 'center' => 'Centro Caracas', 'usd' => 50.0, 'ves' => 2000.0, 'usd_missing' => false, 'ves_missing' => true,
            'method' => 'efectivo', 'delivered_on' => '2026-12-12', 'received_by' => 'Dueño', 'note' => null,
        ]])
            ->and(($this->movimientos)($id)->firstWhere('leg', 'in_usd')->only(['amount', 'currency', 'amount_usd']))->toBe(['amount' => 50.0, 'currency' => 'USDT', 'amount_usd' => 50.0])
            ->and(($this->movimientos)($id))->toHaveCount(2);

        CajaBase::tasas(420, 410);
        ($this->poner)($id, null, $this->banesco)->assertOk()->assertJson(['message' => 'El efectivo de Centro Caracas entró a Banesco (los bolívares).']);
        expect(($this->movimientos)($id)->firstWhere('leg', 'in_ves')->only(['amount', 'rate', 'amount_usd']))->toBe(['amount' => 2000.0, 'rate' => 420.0, 'amount_usd' => 4.76])
            ->and(($this->lista)())->toBe([]);

        // La tasa de mañana no la cambia: «todo de nuevo» (cada noche) no anula ni repite nada
        CajaBase::tasas(500, 410);
        app(CashLedger::class)->resyncAll();
        app(CashLedger::class)->resyncAll();
        expect(Tx::where('source_type', 'center_cash')->whereNotNull('voided_at')->count())->toBe(0)
            ->and(($this->movimientos)($id))->toHaveCount(4)
            ->and(($this->movimientos)($id)->firstWhere('leg', 'out_ves')->only(['amount', 'rate', 'amount_usd']))->toBe(['amount' => -2000.0, 'rate' => 420.0, 'amount_usd' => -4.76])
            ->and(($this->saldo)('Efectivo pendiente — repartidores propios (Bs)'))->toBe(-2000.0);
    });

    it('«todo de nuevo» también pone en la caja una entrega que tiene sus cuentas, y deja afuera la que no', function () {
        $con = ($this->entrega)(20, 0);
        $sin = ($this->entrega)(30, 0, '2026-12-13 09:00:00');
        DB::table('center_cash_movements')->where('id', $con)->update(['usd_account_id' => $this->cajaUsd]);

        app(CashLedger::class)->resyncAll();
        expect(($this->movimientos)($con)->pluck('amount', 'leg')->all())->toEqual(['out_usd' => -20.0, 'in_usd' => 20.0])
            ->and(($this->movimientos)($sin))->toHaveCount(0);
    });
});

describe('Lo que no se puede', function () {
    it('sin elegir ninguna cuenta', function () {
        $id = ($this->entrega)();
        ($this->poner)($id, null, null)->assertStatus(422)->assertJson(['message' => 'Elige a qué cuenta entró el efectivo.']);
    });

    it('cada parte va a una cuenta de su moneda (nunca euros), activa y que no sea el efectivo de una agencia', function () {
        $id = ($this->entrega)();
        $pendiente = app(CashLedger::class)->agencyCashAccount(null, 'USD')->id;
        ($this->poner)($id, $this->euros, null)->assertStatus(422)->assertJson(['message' => 'La cuenta Euros es en EUR: los dólares van a una cuenta en dólares o USDT.']);
        ($this->poner)($id, $this->banesco, null)->assertStatus(422)->assertJson(['message' => 'La cuenta Banesco es en VES: los dólares van a una cuenta en dólares o USDT.']);
        ($this->poner)($id, null, $this->cajaUsd)->assertStatus(422)->assertJson(['message' => 'La cuenta Caja USD es en USD: los bolívares van a una cuenta en bolívares.']);
        ($this->poner)($id, $this->vieja, null)->assertStatus(422)->assertJson(['message' => 'Esa cuenta no existe, está inactiva o es el efectivo de una agencia.']);
        ($this->poner)($id, $pendiente, null)->assertStatus(422)->assertJson(['message' => 'Esa cuenta no existe, está inactiva o es el efectivo de una agencia.']);

        expect(($this->movimientos)($id))->toHaveCount(0)
            ->and(DB::table('center_cash_movements')->where('id', $id)->first(['usd_account_id', 'ves_account_id', 'ves_rate']))
            ->toEqual((object) ['usd_account_id' => null, 'ves_account_id' => null, 'ves_rate' => null]);
    });

    it('todo o nada: si una de las dos cuentas no sirve, no se guarda ninguna', function () {
        $id = ($this->entrega)();
        ($this->poner)($id, $this->cajaUsd, $this->euros)->assertStatus(422);
        expect(DB::table('center_cash_movements')->where('id', $id)->value('usd_account_id'))->toBeNull()
            ->and(($this->movimientos)($id))->toHaveCount(0);
    });

    it('una parte que la entrega no trae, o que ya dice a qué cuenta entró', function () {
        $id = ($this->entrega)(50, 0);
        ($this->poner)($id, null, $this->banesco)->assertStatus(422)->assertJson(['message' => 'Esta entrega no trae bolívares.']);
        ($this->poner)($id, $this->cajaUsd, null)->assertOk();
        ($this->poner)($id, $this->binance, null)->assertStatus(422)
            ->assertJson(['message' => 'Los dólares de esta entrega ya entraron a Caja USD. Si fue un error, se corrige con una «Transferencia entre cuentas» de Caja USD a la cuenta correcta.']);
        expect(($this->movimientos)($id)->firstWhere('leg', 'in_usd')->financial_account_id)->toBe($this->cajaUsd);

        $soloBs = ($this->entrega)(0, 800);
        ($this->poner)($soloBs, $this->cajaUsd, null)->assertStatus(422)->assertJson(['message' => 'Esta entrega no trae dólares.']);
    });

    it('si se eligió mal la cuenta, la «Transferencia entre cuentas» que se aconseja la corrige sin que aparezca en «En qué entró» ni en «En qué salió»', function () {
        // Los movimientos a mano de verdad, y lo que mira el tablero de la caja (las deudas y los cobros), vacío
        Schema::drop('cash_movements');
        (require database_path('migrations/2026_10_14_180000_create_cash_movements.php'))->up();
        Schema::create('accounts_payable', fn ($t) => [$t->id(), $t->string('source_type')->nullable(), $t->unsignedBigInteger('source_id')->nullable(), $t->timestamp('voided_at')->nullable(), $t->timestamps()]);
        (require database_path('migrations/2026_10_10_090000_create_agency_closures_tables.php'))->up(); // y las semanas de las agencias sin aprobar
        Schema::create('accounts_receivable', fn ($t) => [$t->id(), $t->timestamp('voided_at')->nullable(), $t->timestamps()]);
        $id = ($this->entrega)(50, 0);
        ($this->poner)($id, $this->cajaUsd, null)->assertOk(); // de verdad entró a Binance

        app(CashMovements::class)->create(['kind' => CashMovement::INTERNAL_TRANSFER, 'occurred_on' => '2026-12-14', 'from_account_id' => $this->cajaUsd,
            'from_amount' => 50, 'to_account_id' => $this->binance, 'notes' => 'La entrega del centro del 12/12 entró a Binance'], null, $this->admin->id);

        expect(($this->saldo)('Caja USD'))->toBe(0.0)
            ->and(($this->saldo)('Binance'))->toBe(50.0)
            ->and(($this->saldo)('Efectivo pendiente — repartidores propios (USD)'))->toBe(-50.0);
        $tablero = app(CashDashboard::class)->build('2026-12-01', '2026-12-31');
        expect($tablero['inflow_by_kind']->all())->toBe([])
            ->and($tablero['outflow_by_kind']->all())->toBe([])
            ->and($tablero['available_usd'])->toBe(50.0);
    });

    it('sin tasa Binance guardada no se ponen los bolívares (así nunca cambian de noche)', function () {
        DB::table('currencies')->delete();
        DB::table('settings')->where('key', 'rate_binance_usd')->delete();
        $id = ($this->entrega)();
        ($this->poner)($id, null, $this->banesco)->assertStatus(422)
            ->assertJson(['message' => 'No hay tasa Binance guardada: guárdala en «Tasa del dólar» y vuelve a intentar.']);
        ($this->poner)($id, $this->cajaUsd, null)->assertOk();
    });

    it('lo de antes del arranque de la caja (o de ese mismo día) ya está en los saldos iniciales: no sale en la lista ni se le pone cuenta', function () {
        $antes = ($this->entrega)(50, 0, '2026-10-10 12:00:00');
        ($this->entrega)(10, 0, '2026-10-14 17:00:00');
        expect(($this->lista)())->toBe([]);
        ($this->poner)($antes, $this->cajaUsd, null)->assertStatus(422)
            ->assertJson(['message' => 'Esta entrega es de antes del arranque de la caja: ya está en los saldos iniciales.']);
    });

    it('una entrega que no existe', function () {
        ($this->poner)(999, $this->cajaUsd, null)->assertNotFound()->assertJson(['message' => 'Esa entrega de la caja del centro no existe.']);
    });

    it('solo el Admin: el Master (que marca «Me lo entregaron»), la operadora y el Gerente no ven ni ponen cuentas', function () {
        $id = ($this->entrega)();
        foreach (['Master', 'Operador logístico', 'Gerente'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            $this->putJson("/api/finance/center-cash/{$id}/account", ['usd_account_id' => $this->cajaUsd])->assertForbidden();
            $this->getJson('/api/finance/cash')->assertForbidden();
        }
        expect(($this->movimientos)($id))->toHaveCount(0);
    });
});

describe('«Tu día» (la tarea «Caja: … sin cuenta»)', function () {
    it('cuenta las entregas del centro sin cuenta con lo mismo que la lista de «Caja»', function () {
        $una = ($this->entrega)();
        ($this->entrega)(0, 800, '2026-12-13 09:00:00', null);
        ($this->poner)($una, $this->cajaUsd, null)->assertOk();

        $facts = app(MissingAccounts::class)->forCalendar();
        expect($facts['center_count'])->toBe(2)
            ->and(collect($facts['center'])->pluck('id')->all())->toBe(collect(($this->lista)())->pluck('id')->all())
            ->and($facts['center'][0]['ves_missing'])->toBeTrue()
            ->and($facts['center'][0]['usd_missing'])->toBeFalse();
    });

    it('al poner la cuenta, «Tu día» se vuelve a leer (no espera el minuto guardado)', function () {
        Cache::put('calendar.today.2026-12-14', ['viejo'], 60);
        ($this->poner)(($this->entrega)(), $this->cajaUsd, $this->banesco)->assertOk();
        expect(Cache::has('calendar.today.2026-12-14'))->toBeFalse();
    });
});

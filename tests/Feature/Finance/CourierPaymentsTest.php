<?php

use App\Models\CourierPayment;
use App\Models\CourierPaymentOrder;
use App\Models\Expense;
use App\Models\FinancialAuditLog;
use App\Models\FinancialTransaction as Tx;
use App\Models\Order;
use App\Models\OrderCourierCost;
use App\Services\Finance\CashLedger;
use App\Services\Finance\CourierCosts;
use App\Services\Finance\CourierGuideReader;
use App\Services\Finance\ExpenseLedger;
use App\Services\Finance\FinancialCpa;
use App\Services\Finance\ProfitAndLoss;
use App\Services\Metrics\NumbersCheck;
use App\Services\Metrics\Period;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CajaBase;
use Tests\Support\CostosBase;
use Tests\Support\PedidosBase;

// Dueño, 22/12/2026 (FICHA-COSTOS-ENCOMIENDAS, paso 3): «Pagado a MRW y Zoom». Lo que se pagó por las guías de un día sale de la caja,
// y la ganancia no cambia: cada pedido ya resta su envío. El 23/12, con la Binance en 200 y el promedio en $5. MRW: #101 Bs 1.300,
// #102 Bs 1.000, #103 $6,50 y #105 «Por revisar». Zoom: #104 $4,00. Banesco empieza con Bs 10.000.

beforeEach(function () {
    Carbon::setTestNow('2026-12-23 15:00:00');
    CostosBase::esquema();
    PedidosBase::fingir(true);
    Queue::fake(); // la IA «contesta» cuando la prueba lo dice (pagoLee)
    CostosBase::promedio(5);
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->agencia = PedidosBase::rol('Agencia', null, 5);
    $this->banesco = CajaBase::cuenta('Banesco', 'VES');
    DB::table('financial_accounts')->where('id', $this->banesco)->update(['opening_balance' => 10000]);
    $this->caja = CajaBase::cuenta('Caja USD', 'USD', 'cash');
    Sanctum::actingAs($this->admin);
});

afterEach(fn () => Carbon::setTestNow());

/** Se sube la foto de la guía (por la ruta de verdad) y, si se dice, la IA la lee. */
function pagoFoto(Order $o, ?array $lectura = null): Order
{
    Sanctum::actingAs(test()->agencia);
    CostosBase::subir(test(), $o->fresh())->assertOk();
    Sanctum::actingAs(test()->admin);
    if ($lectura !== null) {
        pagoLee($o, $lectura);
    }

    return $o->fresh();
}

function pagoLee(Order $o, array $lectura): void
{
    app(CourierCosts::class)->record($o->id, $o->fresh()->courier_guide_photo, CourierGuideReader::parse(CostosBase::lectura($lectura)));
}

function pagoBs(float $monto, string $guia, string $empresa = 'MRW'): array
{
    return ['monto' => $monto, 'monto_tal_cual' => 'Bs ' . number_format($monto, 2, ',', '.'), 'moneda' => 'VES', 'numero_guia' => $guia, 'empresa' => $empresa];
}

function pagoUsd(float $monto, string $guia, string $empresa = 'MRW'): array
{
    return ['monto' => $monto, 'monto_tal_cual' => '$ ' . number_format($monto, 2, ',', '.'), 'moneda' => 'USD', 'numero_guia' => $guia, 'empresa' => $empresa];
}

const PAGO_SIN_PRECIO = ['monto' => null, 'monto_tal_cual' => null, 'moneda' => null, 'numero_guia' => '5550105', 'confianza_campos' => ['monto' => 'baja']];

/** La encomienda #$id con su guía. */
function pagoPedido(int $id, ?array $lectura, string $company = 'MRW', array $extra = []): Order
{
    return pagoFoto(CostosBase::encomienda($company, $extra + ['id' => $id, 'name' => "#{$id}"]), $lectura);
}

/** Las tres de MRW que se pueden pagar. */
function pagoTres(): void
{
    pagoPedido(101, pagoBs(1300, '5550101'));
    pagoPedido(102, pagoBs(1000, '5550102'));
    pagoPedido(103, pagoUsd(6.5, '5550103'));
}

/** El día completo: además, Zoom y la que quedó «Por revisar». */
function pagoDia(): void
{
    pagoTres();
    pagoPedido(104, pagoUsd(4, '5550104', 'Zoom'), 'Zoom');
    pagoPedido(105, PAGO_SIN_PRECIO);
}

function pagoVer(): array
{
    return test()->getJson('/api/finance/courier-payments')->assertOk()->json();
}

function pagoGrupo(string $company = 'MRW', string $day = '2026-12-23'): ?array
{
    return collect(pagoVer()['groups'])->first(fn ($g) => $g['company'] === $company && $g['day'] === $day);
}

function pagoDetenida(int $id): ?array
{
    return collect(pagoVer()['held'])->firstWhere('order_id', $id);
}

function pagar(array $x = [])
{
    return test()->postJson('/api/finance/courier-payments', $x + ['company' => 'MRW', 'guide_day' => '2026-12-23', 'order_ids' => [101, 102, 103],
        'financial_account_id' => test()->banesco, 'paid_at' => '2026-12-23', 'expected_amount' => 3600]);
}

function pagoSaldo(?int $cuenta = null): float
{
    return app(CashLedger::class)->balances()->firstWhere('id', $cuenta ?? test()->banesco)['balance'];
}

function pagoVivos()
{
    return Tx::where('source_type', 'courier_payment')->whereNull('voided_at')->get();
}

function pagoCorregir(int $id, float $monto, string $moneda = 'USD'): void
{
    test()->putJson("/api/orders/{$id}/courier-cost", ['amount' => $monto, 'currency' => $moneda, 'reason' => 'La vi yo'])->assertOk();
}

function pagoSinPublicidad(): void
{
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->string('name')->nullable(), $t->unsignedBigInteger('product_id')->nullable(), $t->unsignedBigInteger('city_id')->nullable()]);
    Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->string('campaign_meta_id'), $t->unsignedBigInteger('meta_ad_account_id')->nullable(), $t->string('level'),
        $t->date('date'), $t->decimal('spend', 12, 2)->default(0), $t->decimal('purchases', 10, 2)->nullable()]);
    Schema::create('meta_ad_accounts', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->string('currency')->nullable()]);
    foreach (['LEAST' => 'min', 'GREATEST' => 'max'] as $mysql => $php) { // sqlite no las tiene
        DB::connection()->getPdo()->sqliteCreateFunction($mysql, $php);
    }
}

/** Todo lo de la ganancia: el P&L, los gastos, el CPA y la revisión de los números. */
function pagoGanancia(): array
{
    CostosBase::numeros();
    $day = fn () => Carbon::parse('2026-12-23');
    $cpa = app(FinancialCpa::class);

    return ['pyg' => app(ProfitAndLoss::class)->report($day(), $day()), 'gastos' => app(ExpenseLedger::class)->forRange($day(), $day()),
        'cpa' => (new ReflectionMethod($cpa, 'cells'))->invoke($cpa, Carbon::parse('2026-12-01'), $day(), ['cities' => [], 'all' => 3.0]),
        'revision' => app(NumbersCheck::class)->run(Period::fromPreset('today', null, null, CarbonImmutable::now()))];
}

describe('pagar', function () {
    it('junta las guías de cada empresa y cada día, y deja aparte la que falta revisar', function () {
        pagoDia();
        $r = pagoVer();

        expect($r)->toMatchArray(['ready' => true, 'start' => '2026-12-23', 'today' => '2026-12-23', 'changed' => [], 'last_accounts' => ['MRW' => null, 'Zoom' => null]])
            ->and(array_column($r['groups'], 'company'))->toBe(['MRW', 'Zoom']);
        [$mrw, $zoom] = $r['groups'];
        expect($mrw)->toMatchArray(['day' => '2026-12-23', 'usd' => 18, 'ves' => 3600, 'ves_approx' => ['#103'], 'not_delivered_usd' => 0])
            ->and($mrw['guides'][0])->toBe(['order_id' => 101, 'order' => '#101', 'guide_number' => '5550101', 'usd' => 6.5, 'ves' => 1300, 'source_label' => 'Leído de la guía',
                'counts' => 'yes', 'same_guide_as' => null, 'skip' => null, 'doubt' => null, 'alone' => false, 'why' => null])
            ->and(array_column($mrw['guides'], 'order_id'))->toBe([101, 102, 103])
            ->and([$zoom['usd'], $zoom['ves'], count($zoom['guides'])])->toBe([4, 800, 1])
            ->and($r['held'])->toBe([['order_id' => 105, 'order' => '#105', 'company' => 'MRW', 'day' => '2026-12-23', 'reading' => false,
                'text' => 'La guía no muestra un precio que se pueda leer.', 'profit_usd' => 5, 'guide_number' => '5550105', 'apart' => false, 'skip' => null, 'not_ours' => false]]);
    });

    it('desde bolívares: un solo movimiento, con su texto desde que nace, y ningún gasto', function () {
        pagoDia();
        pagar()->assertCreated()->assertExactJson(['message' => 'Pago registrado: Bs 3.600,00 a MRW, desde Banesco.']);

        $tx = pagoVivos()->sole();
        expect($tx->only(['financial_account_id', 'kind', 'amount', 'currency', 'amount_usd', 'rate', 'description']))->toBe(['financial_account_id' => $this->banesco,
            'kind' => Tx::COURIER_PAYMENT, 'amount' => -3600.0, 'currency' => 'VES', 'amount_usd' => -18.0, 'rate' => 200.0, 'description' => 'Pago a MRW: 3 guías del 23/12'])
            ->and($tx->occurred_on->toDateString())->toBe('2026-12-23')->and(pagoSaldo())->toBe(6400.0)->and(Expense::count())->toBe(0)
            ->and(Tx::KIND_LABEL[Tx::COURIER_PAYMENT])->toBe('Pago a MRW o Zoom')->and(Tx::INTERNAL)->not->toContain(Tx::COURIER_PAYMENT)
            ->and(CourierPaymentOrder::orderBy('order_id')->get()->map->only(['order_id', 'active_order_id', 'guide_number', 'usd'])->all())->toBe([
                ['order_id' => 101, 'active_order_id' => 101, 'guide_number' => '5550101', 'usd' => 6.5],
                ['order_id' => 102, 'active_order_id' => 102, 'guide_number' => '5550102', 'usd' => 5.0],
                ['order_id' => 103, 'active_order_id' => 103, 'guide_number' => '5550103', 'usd' => 6.5]])
            ->and(FinancialAuditLog::where('action', 'courier_payment_created')->sole()->user_id)->toBe(1);
        // la fila de MRW ya no sale; la de Zoom y la detenida, sí
        $r = pagoVer();
        expect(array_column($r['groups'], 'company'))->toBe(['Zoom'])->and(array_column($r['held'], 'order_id'))->toBe([105])
            ->and($r['last_accounts'])->toBe(['MRW' => $this->banesco, 'Zoom' => null])->and($r['changed'])->toBe([]);
    });

    it('Zoom, desde dólares y desde USDT', function (string $moneda, string $dicho) {
        pagoDia();
        $cuenta = CajaBase::cuenta('La otra', $moneda, 'wallet');
        pagar(['company' => 'Zoom', 'order_ids' => [104], 'financial_account_id' => $cuenta, 'expected_amount' => 4])->assertCreated()
            ->assertJson(['message' => "Pago registrado: {$dicho} a Zoom, desde La otra."]);

        expect(pagoVivos()->sole()->only(['amount', 'currency', 'amount_usd', 'description']))
            ->toBe(['amount' => -4.0, 'currency' => $moneda, 'amount_usd' => -4.0, 'description' => 'Pago a Zoom: 1 guía del 23/12'])
            ->and(CourierPayment::sole()->rate)->toBeNull()->and(pagoSaldo($cuenta))->toBe(-4.0);
    })->with([['USD', '$4,00'], ['USDT', '4,00 USDT']]);

    it('la cuenta y la fecha: nada se guarda si no sirven', function () {
        pagoDia();
        $nueva = CajaBase::cuenta('Nueva', 'USD');
        DB::table('financial_accounts')->where('id', $nueva)->update(['opening_date' => '2026-12-23']);
        $malas = [CajaBase::cuenta('Euros', 'EUR', 'cash'), CajaBase::cuenta('De la agencia', 'USD', 'agency_cash'), CajaBase::cuenta('Apagada', 'USD', 'bank', false), $nueva, 9999, null, 0];
        foreach ($malas as $id) {
            pagar(['financial_account_id' => $id, 'expected_amount' => 18])->assertStatus(422)->assertJsonValidationErrors('financial_account_id');
        }
        // sin cuenta no vale ni con una fecha de antes del arranque de la caja
        pagar(['financial_account_id' => null, 'paid_at' => '2026-10-01'])->assertStatus(422)->assertJsonValidationErrors('financial_account_id');
        pagar(['paid_at' => '2026-12-24'])->assertStatus(422)->assertJsonValidationErrors('paid_at');

        expect(CourierPayment::count())->toBe(0)->and(Tx::count())->toBe(0);
    });

    it('la ganancia, los gastos, el CPA y la revisión de los números no cambian; como gasto, contaría dos veces', function () {
        pagoSinPublicidad();
        pagoTres();
        $antes = pagoGanancia();
        pagar()->assertCreated();
        expect(pagoGanancia())->toEqual($antes);
        // la ganancia del Panel, y la del segundo camino de metrics:check
        $deja = fn (array $g) => array_values(array_intersect_key(collect($g['revision']['comparisons'])->firstWhere('key', 'profit'), array_flip(['panel', 'other'])));
        expect($antes['revision']['orders']['checked'])->toBe(3)->and($deja($antes))->toEqual([96, 96])->and($antes['pyg']['company']['contribution'])->toBe(96.0);

        Schema::create('suppliers', fn ($t) => [$t->id()]); // a la que apunta un gasto
        Expense::create(['concept' => 'MRW', 'expense_category_id' => DB::table('expense_categories')->value('id'), 'amount' => 18, 'currency' => 'USD', 'rate' => 1,
            'amount_usd' => 18, 'expense_date' => '2026-12-23']);
        expect($deja(pagoGanancia()))->toEqual([78, 78]); // y los dos caminos coinciden: esa revisión no lo vería
    });

    it('el mismo pago dos veces: solo vale uno, y la base tampoco deja repetir una guía', function () {
        pagoDia();
        pagar()->assertCreated();
        pagar()->assertStatus(422)->assertJsonValidationErrors(['order_ids' => 'Las guías cambiaron mientras mirabas. Revisa la suma y confirma otra vez.']);

        expect(CourierPayment::count())->toBe(1)->and(pagoVivos())->toHaveCount(1);
        expect(fn () => CourierPaymentOrder::create(['courier_payment_id' => CourierPayment::sole()->id, 'order_id' => 101, 'active_order_id' => 101, 'usd' => 1]))
            ->toThrow(UniqueConstraintViolationException::class);
    });

    it('si el índice de la base la frena, dice que ya está pagada y no queda nada a medias', function () {
        pagoDia();
        // otro pago se cuela justo antes de guardar la primera línea
        CourierPaymentOrder::creating(function (CourierPaymentOrder $l) {
            if ($l->order_id === 101 && DB::table('courier_payment_orders')->doesntExist()) {
                DB::table('courier_payment_orders')->insert(['courier_payment_id' => $l->courier_payment_id, 'order_id' => 101, 'active_order_id' => 101, 'usd' => 6.5]);
            }
        });
        pagar()->assertStatus(422)->assertJsonValidationErrors(['order_ids' => 'Una de esas guías ya está pagada.']);
        CourierPaymentOrder::flushEventListeners();

        expect(CourierPayment::count())->toBe(0)->and(CourierPaymentOrder::count())->toBe(0)->and(Tx::count())->toBe(0);
    });

    it('si otro pago a esa empresa está guardándose, no espera para siempre', function () {
        pagoDia();
        $lock = Cache::lock('courier-pay:MRW', 60);
        $lock->get();
        Illuminate\Support\Sleep::fake(syncWithCarbon: true);
        pagar()->assertStatus(422)->assertJsonValidationErrors(['company' => 'Se está registrando otro pago. Intenta de nuevo.']);
        Illuminate\Support\Sleep::fake(false);
        $lock->release();
        expect(CourierPayment::count())->toBe(0);
    });

    it('si una guía cambia o llega otra antes de confirmar, no guarda nada', function () {
        pagoDia();
        pagoCorregir(101, 1400, 'VES');
        pagar()->assertStatus(422)->assertJsonValidationErrors('expected_amount');
        pagoCorregir(101, 1300, 'VES');
        pagoPedido(108, pagoBs(800, '5550108'));
        pagar()->assertStatus(422)->assertJsonValidationErrors('order_ids');
        // dos cambios que se compensan darían la misma suma: igual se da cuenta
        pagar(['order_ids' => [101, 102, 104]])->assertStatus(422)->assertJsonValidationErrors('order_ids');
        // una detenida no se cuela
        pagar(['order_ids' => [101, 102, 103, 105, 108], 'expected_amount' => 5400])->assertStatus(422)->assertJsonValidationErrors('order_ids');
        expect(CourierPayment::count())->toBe(0)->and(Tx::count())->toBe(0);
        pagar(['order_ids' => [108, 103, 101, 102], 'expected_amount' => 4400])->assertCreated(); // el orden da igual
    });

    it('los centavos suman exacto', function () {
        pagoPedido(101, pagoBs(1234.56, '5550101'));
        pagoPedido(102, pagoBs(1234.56, '5550102'));
        expect([pagoGrupo()['ves'], pagoGrupo()['usd']])->toBe([2469.12, 12.34]);
        pagar(['order_ids' => [101, 102], 'expected_amount' => 2469.12])->assertCreated();

        $p = CourierPayment::sole();
        expect([$p->amount, $p->amount_usd, $p->rate])->toBe([2469.12, 12.34, 200.0908])->and(round(CourierPaymentOrder::sum('usd'), 2))->toBe(12.34)
            ->and(pagoVivos()->sole()->only(['amount', 'amount_usd']))->toBe(['amount' => -2469.12, 'amount_usd' => -12.34]);
    });

    it('sin la Binance de ese día: desde bolívares no, desde dólares sí', function () {
        DB::table('currencies')->delete();
        pagoPedido(103, pagoUsd(6.5, '5550103'));
        expect(pagoGrupo()['ves'])->toBeNull()->and(pagoGrupo()['guides'][0]['ves'])->toBeNull();
        pagar(['order_ids' => [103], 'expected_amount' => 1300])->assertStatus(422)
            ->assertJsonValidationErrors(['financial_account_id' => 'Falta la tasa Binance de ese día: elige una cuenta en dólares.']);
        pagar(['order_ids' => [103], 'expected_amount' => 6.5, 'financial_account_id' => $this->caja])->assertCreated();
    });
});

describe('las guías', function () {
    it('salió con una guía, volvió y salió con otra: queda detenida hasta que se corrija con las dos', function () {
        $o = pagoPedido(101, pagoUsd(6, '5550101'));
        pagoFoto($o, pagoUsd(7, '7770101'));

        expect(pagoGrupo())->toBeNull()->and(pagoDetenida(101))->toMatchArray(['reading' => false, 'profit_usd' => 7,
            'text' => 'Antes tuvo la guía 5550101 ($6,00). Corrige el pedido con lo que se pagó en total.'])
            ->and(OrderCourierCost::sole()->replaced)->toEqual([['number' => '5550101', 'company' => 'MRW', 'day' => '2026-12-23', 'amount' => 6, 'currency' => 'USD', 'rate' => null,
                'usd' => 6, 'at' => '2026-12-23 15:00:00']]);
        Carbon::setTestNow('2026-12-23 15:05:00');
        pagoCorregir(101, 13);
        expect(pagoDetenida(101))->toBeNull()->and(pagoGrupo()['usd'])->toBe(13);
    });

    it('si de la guía anterior no se supo el monto, la nombra sin inventarlo; y con dos, nombra las dos', function () {
        $o = pagoPedido(101, PAGO_SIN_PRECIO);
        pagoFoto($o, pagoUsd(7, '7770101'));
        expect(pagoDetenida(101)['text'])->toBe('Antes tuvo la guía 5550105. Corrige el pedido con lo que se pagó en total.');
        pagoFoto($o, pagoUsd(8, '8880101'));
        expect(pagoDetenida(101)['text'])->toBe('Antes tuvo las guías 5550105 y 7770101 ($7,00). Corrige el pedido con lo que se pagó en total.');
        // vuelve la foto de la segunda: esa es la de ahora, y la que queda pendiente es la tercera
        pagoFoto($o, pagoUsd(7, '7770101'));
        expect(pagoDetenida(101)['text'])->toBe('Antes tuvo las guías 5550105 y 8880101 ($8,00). Corrige el pedido con lo que se pagó en total.');
    });

    it('otra foto de la misma guía, otro día: sigue lista y en su día', function () {
        $o = pagoPedido(101, pagoBs(1300, '5550101'));
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoFoto($o);
        expect(pagoDetenida(101)['reading'])->toBeTrue();
        pagoLee($o, pagoBs(1300, '5550101'));

        expect(OrderCourierCost::sole()->replaced)->toBeNull()->and(pagoVer()['held'])->toBe([])->and(pagoGrupo('MRW', '2026-12-23')['ves'])->toBe(1300)
            ->and(pagoGrupo('MRW', '2026-12-24'))->toBeNull();
    });

    it('corregida y le cambian la foto: detenida hasta corregirla otra vez, con o sin clave de la IA', function (?string $clave) {
        $o = pagoPedido(101, pagoUsd(6, '5550101'));
        pagoCorregir(101, 6.2);
        config(['services.openai.key' => $clave]);
        Carbon::setTestNow('2026-12-23 16:00:00');
        pagoFoto($o, $clave ? pagoUsd(9, '7770101') : null);
        expect(pagoGrupo())->toBeNull()->and(pagoDetenida(101)['text'])->toBe('La foto es de después de la corrección: revisa el monto.');
        pagoCorregir(101, 9);
        expect(pagoVer()['held'])->toBe([])->and(pagoGrupo()['usd'])->toBe(9);
    })->with(['con clave' => ['de-prueba'], 'sin clave' => [null]]);

    it('la misma guía en dos pedidos: detenida; corregidas las dos, suman las dos y avisa; en $0, no sale', function () {
        pagoPedido(101, pagoUsd(6, '5550101'));
        pagoPedido(107, pagoUsd(6, '5550101'));
        expect(pagoGrupo()['usd'])->toBe(6)->and(pagoGrupo()['guides'][0]['same_guide_as'])->toBeNull()
            ->and(pagoDetenida(107)['text'])->toBe('Ese número de guía ya está en el pedido #101. Si fue un solo cobro, corrige este pedido a $0.');
        pagoCorregir(101, 3);
        pagoCorregir(107, 3);
        $g = pagoGrupo();
        CostosBase::numeros();
        expect($g['usd'])->toBe(6)->and((float) DB::table('order_financials')->sum('courier_cost'))->toBe(6.0)
            ->and(collect($g['guides'])->pluck('same_guide_as', 'order')->all())->toBe(['#101' => '#107', '#107' => '#101']);
        pagoCorregir(107, 0);
        expect(array_column(pagoGrupo()['guides'], 'order_id'))->toBe([101])->and(pagoVer()['held'])->toBe([]);
    });

    it('mientras la IA la lee lo dice; a los 10 minutos ya no se cree', function () {
        pagoPedido(101, null);
        Carbon::setTestNow('2026-12-23 15:05:00');
        expect(pagoDetenida(101))->toMatchArray(['reading' => true, 'text' => 'Se está leyendo la guía.']);
        Carbon::setTestNow('2026-12-23 15:11:00');
        expect(pagoDetenida(101))->toMatchArray(['reading' => false, 'text' => 'No se sabe cuánto cobró: corrígelo en el pedido.', 'profit_usd' => 5]);
    });

    it('sin saber si es de MRW o de Zoom, queda detenida', function () {
        pagoPedido(101, null, 'MRW', ['courier_company' => null]);
        pagoCorregir(101, 6);
        expect(pagoDetenida(101))->toMatchArray(['company' => null, 'text' => 'Falta decir si es de MRW o de Zoom: elígela en el pedido, en «Detalle» › «Empresa», y guarda los datos de la encomienda.']);
        DB::table('orders')->where('id', 101)->update(['courier_company' => 'Zoom']);
        expect(pagoGrupo('Zoom')['usd'])->toBe(6);
    });

    it('sin empresa y corregida a $0: no hay nada que pagar y no queda detenida', function () {
        pagoPedido(101, null, 'MRW', ['courier_company' => null]);
        pagoCorregir(101, 0);
        expect(pagoVer())->toMatchArray(['groups' => [], 'held' => []]);
    });

    it('la guía es de otra empresa y el pedido no dice cuál: al corregir su monto sale de la lista y no se le paga a MRW ni a Zoom', function () {
        pagoPedido(101, pagoUsd(6, '5550101', 'otra'), 'MRW', ['courier_company' => null]);
        expect(pagoDetenida(101))->toMatchArray(['company' => null, 'reading' => false, 'text' => 'La guía no es de MRW ni de Zoom. Al corregir el monto sale de esta lista; '
            . 'lo que pagaste se anota abajo, en «Nuevo movimiento» › «Ajuste de saldo».']);
        pagoCorregir(101, 6);
        expect(pagoVer())->toMatchArray(['groups' => [], 'held' => []]);
        // si sí era de MRW, se elige en el pedido y entra
        DB::table('orders')->where('id', 101)->update(['courier_company' => 'MRW']);
        expect(pagoGrupo()['usd'])->toBe(6)->and(pagoVer()['held'])->toBe([]);
    });

    it('el pedido se canceló: ya resta en la ganancia, y pagarlo no la cambia otra vez', function () {
        pagoSinPublicidad();
        pagoPedido(101, pagoUsd(6, '5550101'));
        DB::table('orders')->where('id', 101)->update(['status_id' => PedidosBase::estado('Cancelado'), 'delivered_at' => null]);
        $antes = pagoGanancia();
        expect($antes['pyg']['company']['courier'])->toBe(6.0)->and($antes['pyg']['company']['contribution'])->toBe(-6.0);
        expect(pagoGrupo()['not_delivered_usd'])->toBe(6)->and(pagoGrupo()['guides'][0]['counts'])->toBe('no');
        pagar(['order_ids' => [101], 'expected_amount' => 6, 'financial_account_id' => $this->caja])->assertCreated();
        expect(pagoGanancia())->toEqual($antes)->and(pagoSaldo($this->caja))->toBe(-6.0);
    });

    it('cancelar, o quitar la marca de encomienda, después de pagar: el pago queda (y sin la marca, avisa); sin pagar, sin la marca sale de la lista', function () {
        pagoDia();
        pagar()->assertCreated();
        DB::table('orders')->where('id', 101)->update(['status_id' => PedidosBase::estado('Cancelado')]);
        DB::table('orders')->whereIn('id', [102, 104])->update(['courier_shipment' => false]);
        $r = pagoVer();
        expect(array_column($r['changed'][0]['review'], 'order_id'))->toBe([102])->and($r['groups'])->toBe([])->and(pagoSaldo())->toBe(6400.0);
    });

    it('detenida y sin entregar: dice lo que cuenta en la ganancia solo si es lo que cobraron de verdad', function () {
        $o = pagoPedido(101, pagoUsd(6, '5550101'));
        pagoFoto($o, pagoUsd(7, '7770101'));
        pagoPedido(105, PAGO_SIN_PRECIO);
        DB::table('orders')->update(['status_id' => PedidosBase::estado('Rechazado'), 'delivered_at' => null]);
        expect(pagoDetenida(101)['profit_usd'])->toBe(7)->and(pagoDetenida(105)['profit_usd'])->toBeNull();
    });

    it('las de antes del inicio no salen, ni aunque después les cambien la foto', function () {
        Carbon::setTestNow('2026-12-22 18:00:00');
        $o = pagoPedido(101, pagoUsd(6, '5550101'));
        Carbon::setTestNow('2026-12-23 15:00:00');
        expect(pagoVer())->toMatchArray(['groups' => [], 'held' => []]);
        pagoFoto($o, pagoUsd(7, '7770101'));
        expect(pagoVer())->toMatchArray(['groups' => [], 'held' => []]);
    });

    it('llega otra guía de un día ya pagado: fila nueva solo con ella; y un día viejo se paga después', function () {
        pagoDia();
        pagar()->assertCreated();
        pagoPedido(108, pagoBs(800, '5550108'));
        expect(array_column(pagoGrupo()['guides'], 'order_id'))->toBe([108]);
        Carbon::setTestNow('2026-12-26 09:00:00');
        pagoPedido(109, pagoUsd(5, '5550109'));
        expect(array_map(fn ($g) => "{$g['company']} {$g['day']}", pagoVer()['groups']))->toBe(['MRW 2026-12-26', 'MRW 2026-12-23', 'Zoom 2026-12-23']);
        pagar(['order_ids' => [108], 'expected_amount' => 800, 'paid_at' => '2026-12-26'])->assertCreated();
        $tx = pagoVivos()->last();
        expect($tx->occurred_on->toDateString())->toBe('2026-12-26')->and($tx->description)->toBe('Pago a MRW: 1 guía del 23/12');
    });
});

describe('después de pagar', function () {
    it('se corrige una guía pagada: la ganancia cambia, la caja avisa y «Actualizar la caja» la pone igual, una sola vez', function () {
        pagoTres();
        pagar(['financial_account_id' => $this->caja, 'expected_amount' => 18])->assertCreated();
        $id = CourierPayment::sole()->id;
        Carbon::setTestNow('2026-12-24 09:00:00');
        pagoCorregir(101, 7.5);
        CostosBase::numeros();
        expect((float) DB::table('order_financials')->sum('courier_cost'))->toBe(19.0)->and(pagoSaldo($this->caja))->toBe(-18.0)
            ->and(pagoVer()['changed'])->toBe([['id' => $id, 'company' => 'MRW', 'day' => '2026-12-23', 'account' => 'Caja USD', 'currency' => 'USD', 'amount' => 18,
                'amount_usd' => 18, 'now_amount' => 19, 'now_usd' => 19, 'review' => [], 'alone' => false, 'note' => null]]);

        $url = "/api/finance/courier-payments/{$id}/refresh";
        $this->postJson($url, ['expected_amount' => 18.5])->assertStatus(422)->assertJsonValidationErrors('expected_amount');
        $this->postJson($url, ['expected_amount' => 19])->assertOk()->assertExactJson(['message' => 'Caja actualizada: salen $19,00 de Caja USD en vez de $18,00.']);
        $this->postJson($url, ['expected_amount' => 19])->assertStatus(422)->assertJsonValidationErrors(['expected_amount' => 'Ese pago ya estaba anulado.']);

        [$old, $new] = CourierPayment::orderBy('id')->get()->all();
        expect($old->void_reason)->toBe('Se corrigió una guía')->and($new->voided_at)->toBeNull()->and($new->paid_at->toDateString())->toBe('2026-12-23')
            ->and($new->guide_day->toDateString())->toBe('2026-12-23')->and(CourierPayment::count())->toBe(2)
            ->and(pagoVivos()->sole()->amount)->toBe(-19.0)->and(pagoSaldo($this->caja))->toBe(-19.0)->and(pagoVer()['changed'])->toBe([])
            ->and(pagoVer()['groups'])->toBe([])
            ->and(FinancialAuditLog::where('subject_type', 'courier_payment')->orderBy('id')->pluck('action')->all())
            ->toBe(['courier_payment_created', 'courier_payment_voided', 'courier_payment_created']);
        // sin nada que cambiar, no hace otro
        $this->postJson("/api/finance/courier-payments/{$new->id}/refresh", ['expected_amount' => 19])->assertStatus(422);
        expect(CourierPayment::count())->toBe(2);
    });

    it('en bolívares, con los montos exactos y la tasa del día de las guías', function () {
        pagoTres();
        pagar()->assertCreated();
        Carbon::setTestNow('2026-12-24 09:00:00');
        CajaBase::tasas(400, 460);
        pagoCorregir(101, 1500, 'VES');
        expect(pagoVer()['changed'][0])->toMatchArray(['amount' => 3600, 'now_amount' => 3800, 'now_usd' => 19]);
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/refresh', ['expected_amount' => 3800])->assertOk()
            ->assertExactJson(['message' => 'Caja actualizada: salen Bs 3.800,00 de Banesco en vez de Bs 3.600,00.']);
        expect(pagoSaldo())->toBe(6200.0);
    });

    it('la Binance cambia el mismo día: la guía en dólares que nadie tocó sigue en los bolívares que se pagaron', function () {
        pagoTres();
        pagar()->assertCreated();
        Carbon::setTestNow('2026-12-23 18:00:00');
        CajaBase::tasas(205, 235);
        pagoCorregir(102, 1200, 'VES');
        expect(pagoVer()['changed'][0])->toMatchArray(['amount' => 3600, 'now_amount' => 3800, 'now_usd' => 19]);
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/refresh', ['expected_amount' => 3800])->assertOk();
        expect(pagoSaldo())->toBe(6200.0)->and(pagoVer()['changed'])->toBe([]);
        // y una sin pagar también vale lo de cuando se leyó; la que se lee ahora, la tasa de ahora
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::whereNull('voided_at')->sole()->id . '/void', ['reason' => 'x'])->assertOk();
        pagoPedido(108, pagoUsd(2, '5550108'));
        expect(collect(pagoGrupo()['guides'])->pluck('ves', 'order_id')->all())->toEqual([101 => 1300, 102 => 1200, 103 => 1300, 108 => 410]);
    });

    it('si la foto nueva quedó por revisar, o es otra guía del mismo monto, dice qué pedido mirar y no deja actualizar', function (array $lectura, string $texto) {
        pagoTres();
        pagar()->assertCreated();
        Carbon::setTestNow('2026-12-24 09:00:00');
        pagoFoto(Order::find(103));
        expect(pagoVer()['changed'])->toBe([]); // mientras se lee no se dice nada
        $url = '/api/finance/courier-payments/' . CourierPayment::sole()->id . '/refresh';
        $this->postJson($url, ['expected_amount' => 3300])->assertStatus(422);
        pagoLee(Order::find(103), $lectura);

        $c = pagoVer()['changed'][0];
        expect([$c['now_amount'], $c['now_usd']])->toBe([null, null])->and($c['review'])->toBe([['order_id' => 103, 'order' => '#103', 'text' => $texto, 'paid_usd' => 6.5]]);
        $this->postJson($url, ['expected_amount' => 3600])->assertStatus(422);
        expect(pagoVivos()->sole()->amount)->toBe(-3600.0)->and(CourierPayment::count())->toBe(1);
    })->with([
        'por revisar' => [['numero_guia' => '5550103'] + PAGO_SIN_PRECIO, 'La guía no muestra un precio que se pueda leer.'],
        'otra guía del mismo monto' => [pagoUsd(6.5, '7770103'), 'Antes tuvo la guía 5550103 ($6,50). Corrige el pedido con lo que se pagó en total.'],
    ]);

    it('si a un pedido pagado le quitan la casilla de encomienda, avisa y no deja actualizar; al marcarlo otra vez, todo vuelve', function () {
        pagoTres();
        pagar()->assertCreated();
        Carbon::setTestNow('2026-12-24 09:00:00');
        $casilla = fn (bool $si) => $this->putJson('/api/orders/103/courier', ['courier_shipment' => $si, 'courier_recipient_name' => 'Ana', 'courier_recipient_id_number' => 'V-12345678',
            'courier_recipient_phone' => '04120000000'])->assertOk();
        $casilla(false);
        CostosBase::numeros();
        expect((float) DB::table('order_financials')->sum('courier_cost'))->toBe(11.5)->and(pagoSaldo())->toBe(6400.0);

        $c = pagoVer()['changed'][0];
        expect($c['review'])->toBe([['order_id' => 103, 'order' => '#103',
            'text' => 'Ya no está marcado como encomienda y su envío no resta en la ganancia. Márcalo otra vez o, si ese pago no iba, anúlalo.', 'paid_usd' => 6.5]]);
        $this->postJson("/api/finance/courier-payments/{$c['id']}/refresh", ['expected_amount' => 3600])->assertStatus(422);

        $casilla(true);
        CostosBase::numeros();
        expect(pagoVer()['changed'])->toBe([])->and((float) DB::table('order_financials')->sum('courier_cost'))->toBe(18.0);

        // o se anula: el dinero vuelve, y la que no es encomienda no sale en la lista
        $casilla(false);
        $this->postJson("/api/finance/courier-payments/{$c['id']}/void", ['reason' => 'No era encomienda'])->assertOk();
        expect(pagoVer()['changed'])->toBe([])->and(pagoSaldo())->toBe(10000.0)->and(array_column(pagoGrupo()['guides'], 'order_id'))->toBe([101, 102]);
    });

    it('uno viejo que no coincide se ve aunque haya muchos pagos después', function () {
        $o = pagoPedido(101, pagoUsd(6, '5550101'));
        pagar(['order_ids' => [101], 'expected_amount' => 6, 'financial_account_id' => $this->caja])->assertCreated();
        for ($i = 1; $i <= 22; $i++) {
            Carbon::setTestNow(Carbon::parse('2026-12-23 15:00:00')->addDays($i));
            pagoPedido(200 + $i, pagoUsd(5, (string) (6660000 + $i)));
            pagar(['order_ids' => [200 + $i], 'expected_amount' => 5, 'financial_account_id' => $this->caja, 'guide_day' => now()->toDateString(), 'paid_at' => now()->toDateString()])->assertCreated();
        }
        pagoCorregir(101, 7);
        expect(array_column(pagoVer()['changed'], 'day'))->toBe(['2026-12-23']);
    });

    it('si todas quedaron en $0, solo anula; si una quedó en $0, no lleva línea', function () {
        pagoTres();
        pagar()->assertCreated();
        Carbon::setTestNow('2026-12-24 09:00:00');
        pagoCorregir(103, 0);
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/refresh', ['expected_amount' => 2300])->assertOk();
        $p = CourierPayment::whereNull('voided_at')->sole();
        expect($p->lines()->pluck('order_id')->all())->toBe([101, 102])->and(pagoVivos()->sole()->description)->toBe('Pago a MRW: 2 guías del 23/12');
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoCorregir(101, 0);
        pagoCorregir(102, 0);
        expect(pagoVer()['changed'][0]['now_amount'])->toBe(0);
        $this->postJson("/api/finance/courier-payments/{$p->id}/refresh", ['expected_amount' => 0])->assertOk()->assertExactJson(['message' => 'Pago anulado: esas guías quedaron en $0.']);
        expect(CourierPayment::whereNull('voided_at')->count())->toBe(0)->and(pagoVivos())->toHaveCount(0)->and(pagoSaldo())->toBe(10000.0)
            ->and(pagoVer())->toMatchArray(['groups' => [], 'held' => [], 'changed' => []]);
    });

    it('si la cuenta ya no sirve, no actualiza y el pago viejo sigue; esa cuenta tampoco se propone', function () {
        pagoTres();
        pagar()->assertCreated();
        Carbon::setTestNow('2026-12-24 09:00:00');
        pagoCorregir(101, 1500, 'VES');
        DB::table('financial_accounts')->where('id', $this->banesco)->update(['is_active' => false]);
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/refresh', ['expected_amount' => 3800])->assertStatus(422)
            ->assertJsonValidationErrors('financial_account_id');
        expect(CourierPayment::sole()->voided_at)->toBeNull()->and(pagoVivos()->sole()->amount)->toBe(-3600.0)->and(pagoVer()['last_accounts']['MRW'])->toBeNull();
    });

    it('anular: con su motivo, el dinero y las guías vuelven, y se puede pagar otra vez', function () {
        pagoDia();
        pagar()->assertCreated();
        $id = CourierPayment::sole()->id;
        $url = "/api/finance/courier-payments/{$id}/void";
        $this->postJson($url, [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson($url, ['reason' => 'Era de otra cuenta'])->assertOk()
            ->assertExactJson(['message' => 'Pago anulado: el dinero vuelve a la caja y las guías quedan por registrar.']);
        $this->postJson($url, ['reason' => 'otra vez'])->assertStatus(422);

        expect(pagoSaldo())->toBe(10000.0)->and(count(pagoGrupo()['guides']))->toBe(3)->and(pagoVer()['last_accounts']['MRW'])->toBeNull()
            ->and(Tx::where('source_type', 'courier_payment')->sole()->void_reason)->toBe('Se anuló el pago: Era de otra cuenta')
            ->and(CourierPayment::find($id)->only(['void_reason', 'voided_by']))->toBe(['void_reason' => 'Era de otra cuenta', 'voided_by' => 1])
            ->and(FinancialAuditLog::where('action', 'courier_payment_voided')->sole()->reason)->toBe('Era de otra cuenta');
        pagar()->assertCreated();
        expect(pagoSaldo())->toBe(6400.0)->and(pagoVivos())->toHaveCount(1);
        $this->postJson('/api/finance/courier-payments/999/void', ['reason' => 'x'])->assertNotFound();
    });
});

describe('el sistema', function () {
    it('la revisión de cada noche, dos veces, no cambia nada; y si falta el movimiento, nace otra vez', function () {
        pagoDia();
        pagar()->assertCreated();
        $antes = Tx::orderBy('id')->get()->toArray();
        Artisan::call('finance:cash', ['--resync' => true]);
        Artisan::call('finance:cash', ['--resync' => true]);
        expect(Tx::orderBy('id')->get()->toArray())->toBe($antes);
        Tx::where('source_type', 'courier_payment')->delete();
        Artisan::call('finance:cash', ['--resync' => true]);
        expect(pagoVivos()->sole()->only(['amount', 'amount_usd', 'description']))->toBe(['amount' => -3600.0, 'amount_usd' => -18.0, 'description' => 'Pago a MRW: 3 guías del 23/12']);
    });

    it('sin la migración, subir la guía, corregirla y la revisión de la noche siguen igual, y la tarjeta no sale', function () {
        Schema::drop('courier_payment_orders');
        Schema::drop('courier_payments');
        Schema::table('order_courier_costs', fn ($t) => $t->dropColumn('replaced'));
        foreach (['courier_payments', 'courier_payment_orders', 'order_courier_costs.replaced'] as $k) {
            app()->forgetInstance("schema-check:{$k}");
        }
        $o = pagoPedido(101, pagoUsd(6, '5550101'));
        pagoFoto($o, pagoUsd(7, '7770101'));
        expect(OrderCourierCost::sole()->only(['guide_number', 'amount_usd', 'status']))->toBe(['guide_number' => '7770101', 'amount_usd' => 7.0, 'status' => 'read']);
        pagoCorregir(101, 13);
        app(CashLedger::class)->resyncAll();
        expect(pagoVer())->toBe(['ready' => false]);
        pagar()->assertStatus(422);
        $this->postJson('/api/finance/courier-payments/1/refresh', ['expected_amount' => 1])->assertStatus(422);
        $this->postJson('/api/finance/courier-payments/1/void', ['reason' => 'x'])->assertStatus(422);
    });

    it('la migración no mueve el día del inicio si ya estaba', function () {
        Carbon::setTestNow('2027-01-05 10:00:00');
        CostosBase::migrar();
        expect(DB::table('settings')->where('key', 'finance.courier_pay_start')->pluck('value')->all())->toBe(['2026-12-23']);
    });

    it('solo el Admin', function (string $rol) {
        Sanctum::actingAs(PedidosBase::rol($rol));
        $this->getJson('/api/finance/courier-payments')->assertForbidden();
        pagar()->assertForbidden();
        $this->postJson('/api/finance/courier-payments/1/refresh', ['expected_amount' => 1])->assertForbidden();
        $this->postJson('/api/finance/courier-payments/1/void', ['reason' => 'x'])->assertForbidden();
    })->with(['Gerente', 'Vendedor', 'Repartidor', 'Agencia', 'Master', 'Operador logístico']);

    it('en «Movimientos» se puede filtrar por su tipo', function () {
        pagoDia();
        pagar()->assertCreated();
        $r = $this->getJson('/api/finance/cash/transactions?kind=courier_payment');
        $r->assertOk();
        expect(json_encode($r->json(), JSON_UNESCAPED_UNICODE))->toContain('Pago a MRW o Zoom')->toContain('"source_type":"courier_payment"');
    });
});

// Versión D (dueño, 23/12/2026, pregunta 121): el pago se registra solo cada madrugada, de la cuenta que eligió una vez. Las guías son del
// 23/12 y la madrugada, la del 24/12 a las 3:05.

/** «Elegir cuenta»: con las guías que hay por registrar y las que se desmarcan. */
function soloElegir(?int $cuenta, array $aparte = [], string $company = 'MRW', ?array $vistas = null, array $otraVez = [])
{
    if ($vistas === null) { // lo que manda la ventana: las listas, las pagadas aparte y las que están por revisar
        $ve = pagoVer();
        $vistas = collect($ve['groups'])->where('company', $company)->flatMap(fn ($g) => array_column($g['guides'], 'order_id'))
            ->merge(collect($ve['apart'])->where('company', $company)->pluck('order_id'))
            ->merge(collect($ve['held'])->where('not_ours', false)->whereIn('company', [$company, null])->pluck('order_id'))->values()->all();
    }

    return test()->putJson('/api/finance/courier-payments/auto', ['company' => $company, 'financial_account_id' => $cuenta, 'order_ids' => $vistas, 'apart_ids' => $aparte, 'again_ids' => $otraVez]);
}

function soloMadrugada(string $cuando = '2026-12-24 03:05:00'): string
{
    Carbon::setTestNow($cuando);
    app('auth')->forgetGuards(); // de noche no hay nadie conectado
    Artisan::call('finance:courier-pay');
    $dijo = Artisan::output();
    Sanctum::actingAs(test()->admin);

    return $dijo;
}

function soloVivos(): array
{
    return CourierPayment::whereNull('voided_at')->orderBy('id')->get()->map(fn ($p) => [$p->company, $p->guide_day->toDateString(), $p->amount, $p->currency, $p->guides_count, $p->automatic])->all();
}

function soloGuia(int $id): ?array
{
    return collect(pagoVer()['groups'])->flatMap(fn ($g) => $g['guides'])->firstWhere('order_id', $id);
}

describe('se registra solo', function () {
    it('sin cuenta elegida, nada; con ella, un pago por empresa y por día; correrlo 5 veces no repite nada', function () {
        pagoDia();
        expect(pagoVer()['auto'])->toMatchArray(['accounts' => ['MRW' => null, 'Zoom' => null]])->and(soloMadrugada())->toContain('Nada por registrar')
            ->and(CourierPayment::count())->toBe(0);

        Carbon::setTestNow('2026-12-23 16:00:00');
        soloElegir($this->banesco)->assertOk()->assertJsonPath('message', 'Listo: cada madrugada, lo de MRW sale solo de Banesco.');
        soloElegir($this->caja, [], 'Zoom')->assertOk();
        expect(pagoVer()['auto']['accounts']['MRW'])->toBe(['id' => $this->banesco, 'name' => 'Banesco', 'currency' => 'VES', 'problem' => null])
            ->and(soloGuia(101))->toMatchArray(['alone' => true, 'why' => null])
            ->and(FinancialAuditLog::where('action', 'courier_auto_account')->count())->toBe(2);
        soloMadrugada('2026-12-23 23:59:00'); // el día todavía no terminó
        expect(CourierPayment::count())->toBe(0);

        foreach (range(1, 5) as $i) {
            soloMadrugada();
        }
        expect(soloVivos())->toBe([['MRW', '2026-12-23', 3600.0, 'VES', 3, true], ['Zoom', '2026-12-23', 4.0, 'USD', 1, true]])
            ->and(CourierPayment::count())->toBe(2)->and(pagoSaldo())->toBe(6400.0)->and(pagoSaldo($this->caja))->toBe(-4.0)
            ->and(CourierPayment::first())->toMatchArray(['recorded_by' => null])->and(CourierPayment::first()->paid_at->toDateString())->toBe('2026-12-23')
            ->and(pagoVivos()->first()->description)->toBe('Pago a MRW: 3 guías del 23/12 (lo registró el sistema)')
            ->and(FinancialAuditLog::where('action', 'courier_payment_created')->first()->reason)->toBe('Lo registró el sistema')
            ->and(pagoVer()['groups'])->toBe([])->and(array_column(pagoVer()['held'], 'order_id'))->toBe([105]);
        app(CashLedger::class)->resyncAll();
        expect(pagoSaldo())->toBe(6400.0)->and(pagoVivos())->toHaveCount(2);
    });

    it('la ganancia no cambia', function () {
        pagoSinPublicidad();
        pagoTres();
        soloElegir($this->banesco)->assertOk();
        $antes = pagoGanancia();
        Artisan::call('finance:courier-pay');
        Carbon::setTestNow('2026-12-24 03:05:00');
        app(\App\Services\Finance\CourierAutoPay::class)->run();
        Carbon::setTestNow('2026-12-23 15:00:00');
        expect(CourierPayment::count())->toBe(1)->and(pagoGanancia())->toEqual($antes);
    });

    it('si una noche no corrió, la siguiente registra cada día aparte', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        soloElegir($this->banesco)->assertOk();
        Carbon::setTestNow('2026-12-24 15:00:00');
        pagoPedido(102, pagoBs(1000, '5550102'));
        soloMadrugada('2026-12-26 03:05:00');
        expect(array_column(soloVivos(), 1))->toBe(['2026-12-23', '2026-12-24'])->and(array_column(soloVivos(), 2))->toBe([1300.0, 1000.0]);
    });

    it('una guía por revisar no frena las demás; al corregirla sale la noche siguiente', function () {
        pagoDia();
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoCorregir(105, 900, 'VES');
        soloMadrugada('2026-12-25 03:05:00');
        expect(soloVivos())->toBe([['MRW', '2026-12-23', 3600.0, 'VES', 3, true], ['MRW', '2026-12-23', 900.0, 'VES', 1, true]]);
    });

    it('la misma guía en dos pedidos sale una sola vez; corregida a mano, la otra no sale sola', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        pagoPedido(107, pagoBs(1300, '5550101')); // queda «Por revisar»
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        expect(array_column(soloVivos(), 2))->toBe([1300.0])->and(pagoDetenida(107)['text'])->toContain('#101');

        pagoCorregir(107, 1300, 'VES');
        soloMadrugada('2026-12-25 03:05:00');
        expect(soloVivos())->toHaveCount(1)
            ->and(soloGuia(107))->toMatchArray(['alone' => false, 'why' => 'Su guía 5550101 también está en el pedido #101: revisa que no sea el mismo cobro.']);
        pagar(['order_ids' => [107], 'expected_amount' => 1300])->assertCreated(); // a mano sí, si eran dos cobros
        expect(soloVivos()[1][5])->toBeFalse();
    });

    it('dos leídas a la vez con el mismo número: ninguna sale sola', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        pagoPedido(102, pagoBs(1300, '5550102'));
        DB::table('order_courier_costs')->where('order_id', 102)->update(['guide_number' => '5550101']);
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        expect(CourierPayment::count())->toBe(0);
    });

    it('si la otra quedó corregida a $0, ya está aclarado y sale sola', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        pagoPedido(107, pagoBs(1300, '5550101'));
        pagoCorregir(107, 0);
        pagoCorregir(101, 1250, 'VES');
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        expect(array_column(soloVivos(), 2))->toBe([1250.0]);
    });

    it('MRW y Zoom pueden tener el mismo número: son dos cobros', function () {
        pagoPedido(101, pagoUsd(6, '5550101'));
        pagoPedido(104, pagoUsd(4, '5550101', 'Zoom'), 'Zoom');
        soloElegir($this->caja)->assertOk();
        soloElegir($this->caja, [], 'Zoom')->assertOk();
        soloMadrugada();
        expect(array_column(soloVivos(), 2))->toBe([6.0, 4.0]);
    });

    it('la foto de otro pedido subida por error: ninguno de los dos sale solo hasta mirarlo', function () {
        $a = pagoPedido(101, pagoBs(1300, '5550102')); // era la del #102
        pagoFoto($a, pagoBs(1000, '5550101'));
        pagoPedido(102, pagoBs(1300, '5550102'));
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        expect(CourierPayment::count())->toBe(0)->and(pagoDetenida(101)['text'])->toContain('5550102')
            ->and(soloGuia(102)['why'])->toBe('Su guía 5550102 también está en el pedido #101: revisa que no sea el mismo cobro.');
    });

    it('anulado, no vuelve; si después cambia el monto, sí', function () {
        pagoTres();
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        $id = CourierPayment::sole()->id;
        $this->postJson("/api/finance/courier-payments/{$id}/void", ['reason' => 'Lo pagué de otra'])->assertOk()
            ->assertJsonPath('message', 'Pago anulado: el dinero vuelve a la caja y las guías quedan por registrar. El sistema no las registra solo: hazlo tú si hace falta.');
        soloMadrugada('2026-12-25 03:05:00');
        expect(soloVivos())->toBe([])->and(soloGuia(101)['why'])->toBe('Se anuló su pago.')->and(pagoSaldo())->toBe(10000.0);

        pagoCorregir(101, 1300, 'VES'); // el mismo monto: no cambió nada
        soloMadrugada('2026-12-26 03:05:00');
        expect(soloVivos())->toBe([]);
        pagoCorregir(101, 1350, 'VES');
        soloMadrugada('2026-12-27 03:05:00');
        expect(soloVivos())->toBe([['MRW', '2026-12-23', 1350.0, 'VES', 1, true]]);
    });

    it('lo anulado a mano antes de encenderlo tampoco vuelve solo, salvo que lo marques', function () {
        pagoTres();
        pagar()->assertCreated();
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/void', ['reason' => 'x'])->assertOk()
            ->assertJsonPath('message', 'Pago anulado: el dinero vuelve a la caja y las guías quedan por registrar.');
        soloElegir($this->banesco, [101, 102], 'MRW', null, [103])->assertOk(); // la #103 la volvió a marcar
        soloMadrugada();
        expect(array_column(soloVivos(), 2))->toBe([1300.0])->and(CourierPaymentOrder::whereNotNull('active_order_id')->sole()->order_id)->toBe(103);
    });

    it('las que desmarcas al encender no salen solas', function () {
        pagoTres();
        soloElegir($this->banesco, [102])->assertOk();
        soloMadrugada();
        expect(array_column(soloVivos(), 2))->toBe([2600.0])->and(pagoVer()['groups'])->toBe([]) // sale de la lista
            ->and(pagoVer()['apart'])->toBe([['company' => 'MRW', 'day' => '2026-12-23', 'order_id' => 102, 'order' => '#102', 'guide_number' => '5550102', 'usd' => 5, 'ves' => 1000, 'doubt' => null]]);
        pagoCorregir(102, 1100, 'VES'); // la que ya pagó aparte no sale porque le corrijan el monto
        soloMadrugada('2026-12-25 03:05:00');
        expect(CourierPayment::count())->toBe(1);
        soloElegir($this->banesco, [], 'MRW', [102])->assertOk(); // la vuelve a marcar
        soloMadrugada('2026-12-26 03:05:00');
        expect(array_column(soloVivos(), 2))->toBe([2600.0, 1100.0]);
    });

    it('si las guías cambiaron mientras elegías, no guarda nada', function () {
        pagoTres();
        foreach ([[101, 102], []] as $vistas) {
            soloElegir($this->banesco, [], 'MRW', $vistas)->assertStatus(422)->assertJsonValidationErrors('order_ids');
        }
        expect(pagoVer()['auto']['accounts']['MRW'])->toBeNull();
    });

    it('se corrige una guía ya pagada: la caja se ajusta sola esa noche, una vez, también por pocos bolívares', function (float $bs) {
        pagoTres();
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoCorregir(101, $bs, 'VES');
        expect(pagoVer()['changed'][0])->toMatchArray(['alone' => true, 'now_amount' => 2300 + $bs]);
        soloMadrugada('2026-12-25 03:05:00');
        soloMadrugada('2026-12-25 03:06:00');
        expect(soloVivos())->toBe([['MRW', '2026-12-23', 2300 + $bs, 'VES', 3, true]])->and(CourierPayment::count())->toBe(2)
            ->and(pagoSaldo())->toBe(10000 - 2300 - $bs)->and(pagoVer()['changed'])->toBe([]);
    })->with([1400.0, 1300.5]);

    it('la corregida a $0 en un pago solo anula, y no vuelve', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoCorregir(101, 0);
        soloMadrugada('2026-12-25 03:05:00');
        soloMadrugada('2026-12-26 03:05:00');
        expect(soloVivos())->toBe([])->and(pagoSaldo())->toBe(10000.0);
    });

    it('un pago hecho a mano no se ajusta solo', function () {
        pagoTres();
        pagar()->assertCreated();
        soloElegir($this->banesco)->assertOk();
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoCorregir(101, 1400, 'VES');
        soloMadrugada('2026-12-25 03:05:00');
        expect(array_column(soloVivos(), 2))->toBe([3600.0])->and(pagoVer()['changed'][0])->toMatchArray(['alone' => false, 'now_amount' => 3700]);
    });

    it('si cambia la empresa de un pedido ya pagado, no se ajusta sola: avisa', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        pagoCorregir(101, 1300, 'VES');
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        DB::table('orders')->where('id', 101)->update(['courier_company' => 'Zoom']);
        soloMadrugada('2026-12-25 03:05:00');
        $c = pagoVer()['changed'][0];
        expect($c['alone'])->toBeFalse()->and($c['review'][0]['text'])->toBe('Ahora dice Zoom y se le pagó a MRW. Corrige la empresa o, si ese pago no iba, anúlalo.')
            ->and(array_column(soloVivos(), 2))->toBe([1300.0]);
    });

    it('la cuenta inactiva no paga y lo dice; la abierta después no toca lo de antes de su saldo', function () {
        pagoTres();
        soloElegir($this->banesco)->assertOk();
        DB::table('financial_accounts')->where('id', $this->banesco)->update(['is_active' => false]);
        expect(soloMadrugada())->toContain('La cuenta Banesco está inactiva: elige otra.')->and(CourierPayment::count())->toBe(0)
            ->and(pagoVer()['auto']['accounts']['MRW']['problem'])->toBe('La cuenta Banesco está inactiva: elige otra.');

        DB::table('financial_accounts')->where('id', $this->banesco)->update(['is_active' => true, 'opening_date' => '2026-12-23']);
        Carbon::setTestNow('2026-12-24 15:00:00');
        pagoPedido(108, pagoBs(800, '5550108'));
        soloMadrugada('2026-12-25 03:05:00');
        expect(array_column(soloVivos(), 2))->toBe([800.0])->and(soloGuia(101)['why'])->toBe('Es de antes del saldo inicial de Banesco: ya está en ese saldo.');
    });

    it('sin la tasa de ese día, la guía en dólares espera y las demás salen', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        DB::table('currencies')->delete();
        pagoPedido(103, pagoUsd(6.5, '5550103'));
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        expect(array_column(soloVivos(), 2))->toBe([1300.0])->and(soloGuia(103)['why'])->toBe('Falta la tasa Binance de ese día.');
    });

    it('si el pago de un día falla, los demás salen', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        pagoPedido(104, pagoBs(700, '5550104', 'Zoom'), 'Zoom');
        soloElegir($this->banesco)->assertOk();
        soloElegir($this->banesco, [], 'Zoom')->assertOk();
        CourierPayment::creating(function ($p) {
            if ($p->company === 'MRW') {
                throw new RuntimeException('se cayó');
            }
        });
        expect(soloMadrugada())->toContain('No se pudo: MRW del 2026-12-23')->and(array_column(soloVivos(), 0))->toBe(['Zoom']);
        CourierPayment::flushEventListeners();
    });

    it('quitar la cuenta lo apaga, y lo ya registrado queda', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        Carbon::setTestNow('2026-12-24 15:00:00');
        pagoPedido(102, pagoBs(1000, '5550102'));
        pagoCorregir(101, 1400, 'VES');
        soloElegir(null)->assertOk()->assertJsonPath('message', 'Listo: lo de MRW vuelve a registrarse a mano.');
        soloMadrugada('2026-12-25 03:05:00');
        expect(array_column(soloVivos(), 2))->toBe([1300.0]);
    });

    it('avisa si a la cuenta le ajustaron el saldo desde que se registran estos pagos, y no deja una en euros', function () {
        $euros = CajaBase::cuenta('Caja EUR', 'EUR', 'cash');
        soloElegir($euros)->assertStatus(422)->assertJsonValidationErrors('financial_account_id');
        $base = ['source_type' => 'cash_movement', 'leg' => 'main', 'currency' => 'VES', 'rate' => 200, 'amount' => -500, 'amount_usd' => -2.5, 'kind' => Tx::ADJUSTMENT,
            'status' => Tx::CONFIRMED, 'financial_account_id' => $this->banesco];
        Tx::create($base + ['source_id' => 1, 'occurred_on' => '2026-12-22']);
        $info = fn () => collect(pagoVer()['auto']['info'])->firstWhere('id', $this->banesco)['adjusted'];
        expect($info())->toBeNull();
        Tx::create($base + ['source_id' => 2, 'occurred_on' => '2026-12-23']);
        expect($info())->toBe('2026-12-23');
    });

    it('solo el Admin elige la cuenta', function (string $rol) {
        Sanctum::actingAs(PedidosBase::rol($rol, null, 77));
        $this->putJson('/api/finance/courier-payments/auto', ['company' => 'MRW', 'financial_account_id' => $this->banesco, 'order_ids' => [], 'apart_ids' => [], 'again_ids' => []])->assertForbidden();
    })->with(['Gerente', 'Master', 'Vendedor', 'Agencia']);

    // Lo que encontró la revisión del 24/12/2026
    it('cambiar de cuenta no vuelve a sacar lo anulado', function () {
        pagoTres();
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/void', ['reason' => 'Lo pagué de otra'])->assertOk();
        pagoFoto(\App\Models\Order::find(102)); // su foto nueva se está leyendo: sigue anulada
        expect(pagoDetenida(102)['skip'])->toBe('Se anuló su pago.');
        soloElegir($this->caja)->assertOk();
        soloMadrugada('2026-12-25 03:05:00');
        expect(soloVivos())->toBe([])->and(soloGuia(101)['skip'])->toBe('Se anuló su pago.');
        soloElegir($this->caja, [], 'MRW', null, [101])->assertOk();
        soloMadrugada('2026-12-26 03:05:00');
        expect(array_column(soloVivos(), 2))->toBe([6.5]);
    });

    it('la foto nueva de la misma guía, sin número, no quita lo de aparte ni lo anulado', function (bool $anulada) {
        $o = pagoPedido(101, pagoBs(1300, '5550101'));
        soloElegir($this->banesco, $anulada ? [] : [101])->assertOk();
        soloMadrugada();
        if ($anulada) {
            $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/void', ['reason' => 'x'])->assertOk();
        }
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoFoto($o, ['numero_guia' => null] + pagoBs(1300, '5550101'));
        pagoCorregir(101, 1300, 'VES');
        soloMadrugada('2026-12-25 03:05:00');
        expect(soloVivos())->toBe([]);
    })->with([false, true]);

    it('desmarcada mientras le falta el número: al leerlo sigue aparte', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        DB::table('order_courier_costs')->update(['guide_number' => null]);
        soloElegir($this->banesco, [101])->assertOk();
        DB::table('order_courier_costs')->update(['guide_number' => '5550101']);
        soloMadrugada();
        expect(soloVivos())->toBe([])->and(pagoVer()['apart'])->toHaveCount(1);
    });

    it('la de antes la pagó aparte y ahora tiene otra: no sale sola', function () {
        $o = pagoPedido(101, pagoBs(1300, '5550101'));
        soloElegir($this->banesco, [101])->assertOk();
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoFoto($o, pagoBs(1000, '5550199'));
        pagoCorregir(101, 2300, 'VES');
        soloMadrugada('2026-12-26 03:05:00');
        expect(soloVivos())->toBe([])
            ->and(soloGuia(101)['why'])->toBe('Dijiste que su guía anterior (5550101) la pagaste aparte: revisa que este monto no la traiga también.');
    });

    it('la desmarcó antes de que se leyera y después llega otra guía: no se esconde', function () {
        $o = pagoPedido(101, null); // se está leyendo
        soloElegir($this->banesco, [101])->assertOk();
        pagoLee($o, pagoBs(1300, '5550101'));
        expect(pagoVer()['apart'])->toHaveCount(1);
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoFoto($o, pagoBs(1000, '5550199'));
        pagoCorregir(101, 2300, 'VES');
        expect(pagoVer()['apart'])->toBe([])->and(soloGuia(101)['why'])->toContain('(5550101) la pagaste aparte');
        Carbon::setTestNow('2026-12-24 11:00:00');
        pagoFoto($o, ['numero_guia' => null] + pagoBs(1000, '5550199')); // una foto peor de la segunda: el aviso sigue
        pagoCorregir(101, 2300, 'VES');
        expect(pagoVer()['apart'])->toBe([])->and(soloGuia(101)['why'])->toContain('(5550101) la pagaste aparte');
        soloMadrugada('2026-12-26 03:05:00');
        expect(soloVivos())->toBe([]);
    });

    it('anulada mientras otra foto estaba por revisar: corregida a lo mismo que se pagó, no vuelve', function (array $foto) {
        $o = pagoPedido(101, pagoBs(1300, '5550101'));
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoFoto($o, $foto);
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/void', ['reason' => 'x'])->assertOk();
        Carbon::setTestNow('2026-12-24 11:00:00');
        pagoFoto($o, pagoBs(1300, '5550101'));
        pagoCorregir(101, 1300, 'VES');
        soloMadrugada('2026-12-25 03:05:00');
        expect(soloVivos())->toBe([])->and(pagoSaldo())->toBe(10000.0);
    })->with(['monto dudoso' => [['confianza_campos' => ['monto' => 'baja']] + pagoBs(1800, '5550101')], 'otra guía' => [pagoBs(900, '5550199')]]);

    it('sin número de guía no sale sola', function () {
        pagoPedido(101, pagoBs(1300, '5550101'));
        pagoPedido(107, ['numero_guia' => null] + pagoBs(1300, '5550101'));
        pagoCorregir(107, 1300, 'VES');
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        expect(array_column(soloVivos(), 2))->toBe([1300.0])->and(soloGuia(107)['why'])->toStartWith('No se leyó el número de su guía');
    });

    it('la que está por revisar también se puede desmarcar al elegir la cuenta', function () {
        pagoPedido(105, PAGO_SIN_PRECIO);
        soloElegir($this->banesco, [105])->assertOk();
        expect(pagoDetenida(105)['apart'])->toBeTrue();
        pagoCorregir(105, 900, 'VES');
        soloMadrugada();
        expect(soloVivos())->toBe([])->and(pagoVer()['groups'])->toBe([]);
    });

    it('si la cuenta de ese pago ya no sirve, no promete ajustarlo y lo dice', function () {
        pagoTres();
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        soloElegir($this->caja)->assertOk();
        DB::table('financial_accounts')->where('id', $this->banesco)->update(['is_active' => false]);
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoCorregir(101, 1400, 'VES');
        expect(pagoVer()['changed'][0])->toMatchArray(['alone' => false, 'note' => 'La cuenta Banesco está inactiva: actívala o anula el pago.'])
            ->and(soloMadrugada('2026-12-25 03:05:00'))->toContain('Nada por registrar');
    });

    it('la guía era de otro pedido: la pagada queda en $0, y esa misma noche se ajusta y sale la buena', function () {
        pagoTres();
        soloElegir($this->banesco)->assertOk();
        soloMadrugada();
        Carbon::setTestNow('2026-12-24 10:00:00');
        pagoPedido(107, pagoBs(1300, '5550101'));
        pagoCorregir(107, 1300, 'VES');
        pagoCorregir(101, 0);
        soloMadrugada('2026-12-25 03:05:00');
        expect(array_column(soloVivos(), 2))->toBe([2300.0, 1300.0])->and(pagoSaldo())->toBe(6400.0);
    });

    it('sin cuenta elegida ya manda la duda, para verla al elegir', function () {
        pagoFoto(pagoPedido(101, pagoBs(1300, '5550102')), pagoBs(1000, '5550101'));
        pagoPedido(102, pagoBs(1300, '5550102'));
        expect(soloGuia(102))->toMatchArray(['why' => null, 'alone' => false])->and(soloGuia(102)['doubt'])->toContain('#101');
    });

    it('sin su migración todo sigue a mano', function () {
        foreach (['courier_payments' => 'automatic', 'courier_payment_orders' => 'amount', 'order_courier_costs' => 'pay_skip'] as $tabla => $columna) {
            Schema::table($tabla, fn ($t) => $t->dropColumn($columna));
            app()->forgetInstance("schema-check:{$tabla}.{$columna}");
        }
        pagoTres();
        expect(pagoVer()['auto'])->toBeNull();
        pagar()->assertCreated();
        $this->putJson('/api/finance/courier-payments/auto', ['company' => 'MRW', 'financial_account_id' => $this->banesco, 'order_ids' => [], 'apart_ids' => [], 'again_ids' => []])->assertStatus(422);
        expect(soloMadrugada())->toContain('Nada por registrar');
        $this->postJson('/api/finance/courier-payments/' . CourierPayment::sole()->id . '/void', ['reason' => 'x'])->assertOk();
    });
});

<?php

use App\Models\CourierPayment;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction as Tx;
use App\Models\Order;
use App\Models\ShippingFund;
use App\Models\ShippingFundGuide as Guide;
use App\Models\ShippingFundTopup as Topup;
use App\Models\User;
use App\Notifications\ShippingFundNotification;
use App\Services\Announcements\Announcements;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Finance\CashLedger;
use App\Services\Finance\CourierAutoPay;
use App\Services\Finance\CourierCosts;
use App\Services\Finance\CourierGuideReader;
use App\Services\Finance\ShippingFundExcel;
use App\Services\Finance\ShippingFunds;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\CajaBase;
use Tests\Support\CostosBase;
use Tests\Support\PedidosBase;

// Dueño, 30/12/2026 (FICHA-FONDO-DE-ENVIOS): él manda un pago móvil a la agencia y sube la captura; cada guía que sube la agencia
// descuenta sola lo que cobró MRW o Zoom. «Es importante que la guía no sea de cobro a destino… para que no descuente algo que después
// el cliente va a tener que pagar». Binance en 200; Banesco empieza con Bs 100.000.

beforeEach(function () {
    Carbon::setTestNow('2026-12-30 15:00:00');
    CostosBase::esquema();
    // los movimientos a mano, con su migración de verdad
    Schema::drop('cash_movements');
    (require database_path('migrations/2026_10_14_180000_create_cash_movements.php'))->up();
    PedidosBase::fingir(true);
    Queue::fake(); // la IA «contesta» cuando la prueba lo dice (fondoLee)
    Storage::fake('local');
    CostosBase::promedio(5);
    DB::table('currencies')->insert(['description' => 'binance_usd', 'value' => 200, 'created_at' => '2026-12-10 08:00:00', 'updated_at' => '2026-12-10 08:00:00']);
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->agencia = PedidosBase::rol('Agencia', null, 5);
    $this->banesco = CajaBase::cuenta('Banesco', 'VES');
    DB::table('financial_accounts')->where('id', $this->banesco)->update(['opening_balance' => 100000]);
    Sanctum::actingAs($this->admin);
});

afterEach(fn () => Carbon::setTestNow());

function fondoCargar(float $monto = 20000, array $x = [])
{
    Sanctum::actingAs(test()->admin);

    return test()->post('/api/finance/shipping-funds/topups', $x + ['agency_id' => 5, 'financial_account_id' => test()->banesco, 'amount' => $monto, 'paid_on' => now()->toDateString(),
        'reference' => '000' . random_int(100000, 999999), 'photo' => UploadedFile::fake()->image('pago.jpg', 300, 600)], ['Accept' => 'application/json']);
}

/** La agencia sube la foto de la guía y, si se dice, la IA la lee. */
function fondoSube(Order $o, ?array $lectura = null): Order
{
    Sanctum::actingAs(test()->agencia);
    CostosBase::subir(test(), $o->fresh())->assertOk();
    Sanctum::actingAs(test()->admin);
    if ($lectura !== null) {
        fondoLee($o, $lectura);
    }

    return $o->fresh();
}

function fondoLee(Order $o, array $lectura): void
{
    app(CourierCosts::class)->record($o->id, $o->fresh()->courier_guide_photo, CourierGuideReader::parse(CostosBase::lectura($lectura)));
    ShippingFunds::tellCollect($o->id); // lo que hace ReadCourierGuide al terminar
}

function fondoBs(float $monto, string $guia, array $x = []): array
{
    return $x + ['monto' => $monto, 'monto_tal_cual' => 'Bs ' . number_format($monto, 2, ',', '.'), 'moneda' => 'VES', 'numero_guia' => $guia];
}

function fondoPedido(int $id, ?array $lectura, array $extra = []): Order
{
    return fondoSube(CostosBase::encomienda('MRW', $extra + ['id' => $id, 'name' => "#{$id}"]), $lectura);
}

function fondoSaldo(): float
{
    $f = ShippingFund::where('agency_id', 5)->firstOrFail();
    $cuenta = app(CashLedger::class)->balances()->firstWhere('id', $f->financial_account_id)['balance'];
    expect(ShippingFunds::balance($f->id))->toBe($cuenta); // el fondo y la caja dicen siempre lo mismo

    return $cuenta;
}

function fondoBanco(): float
{
    return app(CashLedger::class)->balances()->firstWhere('id', test()->banesco)['balance'];
}

function fondoAvisos(User $a): array
{
    return Notification::sent($a, ShippingFundNotification::class)->map(fn ($n) => $n->toArray($a)['title'])->values()->all();
}

const FONDO_DESTINO = ['pago_envio' => 'destino'];

describe('cargar', function () {
    it('el pago móvil sale del banco, entra al fondo y no es un gasto; la agencia se entera', function () {
        $r = fondoCargar(20000, ['reference' => '000 123-456'])->assertOk()->assertJsonPath('funds.0.balance', 20000)->assertJsonPath('funds.0.entries.0.reference', '000123456');

        expect(fondoSaldo())->toBe(20000.0)->and(fondoBanco())->toBe(80000.0)
            ->and(Tx::whereNull('voided_at')->pluck('kind')->all())->toEqualCanonicalizing(['transfer_out', 'transfer_in'])
            ->and(fondoAvisos($this->agencia))->toBe(['Te cargaron el fondo de envíos'])
            ->and($r->json('last_account'))->toBe($this->banesco)->and($r->json('last_agency'))->toBe(5);
        // y le sale el aviso, solo a ella
        expect(Announcements::forUser($this->agencia->load('role')))->toContain(Announcements::FUND)
            ->and(Announcements::forUser(PedidosBase::rol('Agencia', 'Otra', 6)->load('role')))->not->toContain(Announcements::FUND);
        // en «Movimientos», la carga dice que es del fondo: se anula en su tarjeta
        expect($this->getJson('/api/finance/cash/transactions?from=2026-12-30&to=2026-12-30')->json('transactions.0.movement.fund'))->toBeTrue();
        // en la caja va aparte: ni disponible ni efectivo de agencias
        $t = $this->getJson('/api/finance/cash')->assertOk()->json('totals');
        expect($t['shipping_funds_usd'])->toEqual(100)->and($t['available_usd'])->toEqual(400)->and($t['agencies_usd'])->toEqual(0);
    });

    it('no se carga a medias ni dos veces', function (array $x, string $campo) {
        fondoCargar(20000, ['reference' => '000123456'])->assertOk();
        fondoCargar(20000, $x + ['reference' => '777'])->assertStatus(422)->assertJsonValidationErrors($campo);
        expect(fondoSaldo())->toBe(20000.0)->and(DB::table('cash_movements')->count())->toBe(1);
    })->with([
        'sin captura' => [['photo' => null], 'photo'],
        'una captura que no es una imagen' => [['photo' => UploadedFile::fake()->create('pago.pdf', 10, 'application/pdf')], 'photo'],
        'sin referencia' => [['reference' => ' - '], 'reference'],
        'la misma referencia, escrita distinto' => [['reference' => '000-123.456'], 'reference'],
        'sin monto' => [['amount' => 0], 'amount'],
        'con fecha de mañana' => [['paid_on' => '2026-12-31'], 'paid_on'],
        'de hace dos semanas' => [['paid_on' => '2026-12-15'], 'paid_on'],
        'antes de que empezara el fondo' => [['paid_on' => '2026-12-29'], 'paid_on'],
        'a quien no es una agencia' => [['agency_id' => 1], 'agency_id'],
        'desde el mismo fondo' => [['financial_account_id' => 9999], 'financial_account_id'],
    ]);

    it('sin la tasa del día no inventa una, y de una cuenta en dólares no sale un pago móvil', function () {
        fondoCargar(20000, ['financial_account_id' => CajaBase::cuenta('Caja USD', 'USD', 'cash')])->assertStatus(422)->assertJsonValidationErrors('financial_account_id');
        DB::table('currencies')->delete();
        fondoCargar()->assertStatus(422)->assertJsonValidationErrors('amount');
        expect(ShippingFund::count())->toBe(0)->and(FinancialAccount::where('kind', 'shipping_fund')->count())->toBe(0);
    });

    it('la primera vez ya viene elegida la agencia que lleva las encomiendas', function () {
        expect($this->getJson('/api/finance/shipping-funds')->json('last_agency'))->toBeNull();
        PedidosBase::rol('Agencia', 'Abre primero en la lista', 6);
        fondoPedido(101, null);
        expect($this->getJson('/api/finance/shipping-funds')->json('last_agency'))->toBe(5);
    });

    it('anular una carga devuelve el dinero al banco; sin nada más, el fondo se apaga y las guías vuelven a salir del banco', function () {
        fondoCargar(20000, ['reference' => '111222'])->assertOk();
        $o = fondoPedido(101, null); // sube su foto, todavía sin leer
        $t = Topup::first();
        // por la puerta de la caja no se puede
        $this->postJson("/api/finance/cash/movements/{$t->cash_movement_id}/void", ['reason' => 'x'])->assertStatus(422);
        $this->postJson("/api/finance/shipping-funds/topups/{$t->id}/void", ['reason' => ''])->assertStatus(422);
        $this->postJson("/api/finance/shipping-funds/topups/{$t->id}/void", ['reason' => 'Era otra agencia'])->assertOk()->assertJsonPath('funds.0.on', false);

        expect(fondoSaldo())->toBe(0.0)->and(fondoBanco())->toBe(100000.0)->and(ShippingFund::first()->started_on)->toBeNull();
        fondoLee($o, fondoBs(1300, '5550101'));
        $this->getJson('/api/finance/courier-payments')->assertJsonPath('groups.0.guides.0.order', '#101');
        $this->postJson("/api/finance/shipping-funds/topups/{$t->id}/void", ['reason' => 'otra vez'])->assertStatus(422);
        // y se puede cargar de nuevo con la misma referencia
        fondoCargar(20000, ['reference' => '111222'])->assertOk()->assertJsonPath('funds.0.on', true);
        $this->getJson('/api/finance/courier-payments')->assertJsonPath('groups', []);
        expect(fondoSaldo())->toBe(18700.0);
    });

    it('ese dinero no se mueve ni se corrige a mano, y la cuenta no se puede elegir en otro lado', function () {
        fondoCargar();
        $id = ShippingFund::first()->financial_account_id;
        $this->postJson('/api/finance/cash/movements', ['kind' => 'internal_transfer', 'occurred_on' => '2026-12-30', 'from_account_id' => $this->banesco, 'from_amount' => 10,
            'to_account_id' => $id, 'to_amount' => 10, 'rate' => 200])->assertStatus(422);
        $this->postJson('/api/finance/cash/movements', ['kind' => 'adjustment', 'occurred_on' => '2026-12-30', 'from_account_id' => $id, 'from_amount' => 10, 'rate' => 200,
            'notes' => 'x'])->assertStatus(422);
        $this->putJson("/api/finance/cash/accounts/{$id}", ['name' => 'Otra', 'is_active' => false, 'opening_balance' => 500, 'reason' => 'x'])->assertStatus(422);
        expect(fn () => CashLedger::assertAccount($id, 'VES', '2026-12-30'))->toThrow(Illuminate\Validation\ValidationException::class)
            ->and(array_column(CourierAutoPay::accountsInfo('2026-12-22'), 'id'))->not->toContain($id);
    });
});

describe('descontar', function () {
    it('cada guía descuenta sola su monto, una sola vez, y no se paga también desde el banco', function () {
        fondoCargar();
        $a = fondoPedido(101, fondoBs(1300, '5550101'), ['rider_name' => 'Pedro']);
        fondoPedido(102, ['monto' => 4, 'monto_tal_cual' => '$ 4,00', 'numero_guia' => '5550102']); // en dólares: a la Binance de ese día

        expect(fondoSaldo())->toBe(17900.0)->and(fondoBanco())->toBe(80000.0);
        $tx = Tx::whereNull('voided_at')->where('source_type', 'shipping_fund_guide')->orderBy('id')->get();
        expect($tx->pluck('amount')->all())->toBe([-1300.0, -800.0])->and($tx->pluck('amount_usd')->all())->toBe([-6.5, -4.0])
            ->and($tx[0]->order_id)->toBe(101)->and($tx[0]->kind)->toBe(Tx::COURIER_PAYMENT);
        // nada lo repite: ni otra lectura, ni el repaso, ni la caja de nuevo, ni el pago de la madrugada
        app(ShippingFunds::class)->syncOrder($a->id);
        app(ShippingFunds::class)->sweep();
        app(CashLedger::class)->resyncAll();
        DB::table('settings')->updateOrInsert(['key' => 'finance.courier_pay_auto.MRW'], ['value' => (string) $this->banesco]);
        Carbon::setTestNow('2026-12-31 03:05:00');
        Artisan::call('finance:courier-pay');
        expect(fondoSaldo())->toBe(17900.0)->and(CourierPayment::count())->toBe(0)->and(Guide::count())->toBe(2);
        $this->getJson('/api/finance/courier-payments')->assertJsonPath('groups', [])->assertJsonPath('held', []);
    });

    it('la ganancia es la misma con fondo o sin él', function () {
        $sin = fondoPedido(101, ['numero_guia' => '5550101']);
        fondoCargar(20000, ['paid_on' => '2026-12-30']);
        $con = fondoPedido(102, ['numero_guia' => '5550102']);
        [$x, $y] = [CostosBase::numeros($sin), CostosBase::numeros($con)];
        expect((float) $y->courier_cost)->toBe(6.5)->and($y->courier_cost)->toEqual($x->courier_cost)->and($y->delivery_cost)->toEqual($x->delivery_cost);
    });

    it('solo las de esa agencia, desde el día de la primera carga, y no las que ya se pagaron', function () {
        Carbon::setTestNow('2026-12-29 11:00:00');
        $ayer = fondoPedido(101, fondoBs(1000, '5550101'));
        Carbon::setTestNow('2026-12-30 11:30:00');
        $hoy = fondoPedido(102, fondoBs(1100, '5550102')); // antes de cargar, el mismo día: sale del fondo
        $pagada = fondoPedido(103, fondoBs(1200, '5550103'));
        $p = CourierPayment::create(['company' => 'MRW', 'guide_day' => '2026-12-30', 'guides_count' => 1, 'amount' => 1200, 'currency' => 'VES', 'rate' => 200, 'amount_usd' => 6,
            'paid_at' => '2026-12-30', 'financial_account_id' => $this->banesco]);
        $p->lines()->create(['order_id' => 103, 'active_order_id' => 103, 'usd' => 6, 'amount' => 1200]);
        $propia = CostosBase::encomienda('MRW', ['id' => 104, 'name' => '#104', 'agency_id' => null, 'courier_guide_photo' => 'courier_guides/x.jpg', 'courier_guide_at' => now()]);
        fondoCargar();

        expect(Guide::pluck('order_id')->all())->toBe([102])->and(fondoSaldo())->toBe(18900.0);
        // a la de ayer le cambian la foto hoy: no es una guía nueva
        fondoSube($ayer, fondoBs(1000, '5550101'));
        expect(Guide::pluck('order_id')->all())->toBe([102]);
    });

    it('corregir el monto devuelve lo de antes y descuenta lo nuevo, y la lista dice cuánto era', function () {
        fondoCargar();
        $o = fondoPedido(101, fondoBs(1300, '5550101'));
        $this->putJson("/api/orders/{$o->id}/courier-cost", ['amount' => 1500, 'currency' => 'VES', 'reason' => 'Se leyó mal'])->assertOk();

        expect(fondoSaldo())->toBe(18500.0)->and(Guide::whereNotNull('voided_at')->first()->void_reason)->toBe('Cambió de Bs 1.300,00 a Bs 1.500,00.');
        $e = $this->getJson('/api/finance/shipping-funds')->json('funds.0.entries');
        expect($e)->toHaveCount(2)->and($e[0])->toMatchArray(['order' => '#101', 'amount' => 1500, 'previous' => 1300, 'corrected' => true, 'after' => 18500, 'state' => 'charged']);
        // y en $0 no descuenta nada
        $this->putJson("/api/orders/{$o->id}/courier-cost", ['amount' => 0, 'currency' => 'USD', 'reason' => 'No la cobraron'])->assertOk();
        expect(fondoSaldo())->toBe(20000.0);
    });

    it('mientras se lee, o si no se lee bien, espera sin descontar; otra foto lo arregla', function () {
        fondoCargar();
        $o = fondoPedido(101, null);
        $ver = fn () => $this->getJson('/api/finance/shipping-funds')->json('funds.0.entries.0');
        expect($ver())->toMatchArray(['state' => 'reading', 'amount' => null, 'after' => 20000]);
        Carbon::setTestNow('2026-12-30 15:20:00');
        expect($ver()['state'])->toBe('review'); // la IA no contestó
        fondoLee($o, ['numero_guia' => '5550101', 'monto' => null, 'monto_tal_cual' => null, 'moneda' => null, 'confianza_campos' => ['monto' => 'baja']]);
        Sanctum::actingAs($this->agencia);
        expect($this->getJson('/api/shipping-fund')->json('fund.entries.0'))->toMatchArray(['state' => 'review', 'amount' => null])
            ->and($this->getJson('/api/shipping-fund')->json('fund.entries.0.note'))->toContain('Sube una foto más clara');
        fondoSube($o, fondoBs(1300, '5550101'));
        expect(fondoSaldo())->toBe(18700.0)->and(Guide::count())->toBe(1);
    });

    it('el pedido deja de ser encomienda: lo descontado vuelve al fondo', function () {
        fondoCargar();
        $o = fondoPedido(101, fondoBs(1300, '5550101'));
        DB::table('orders')->where('id', 101)->update(['courier_shipment' => false]);
        app(ShippingFunds::class)->sweep();
        expect(fondoSaldo())->toBe(20000.0)->and($this->getJson('/api/finance/shipping-funds')->json('funds.0.entries.0.voided'))->toBe('El pedido ya no es una encomienda.');
    });

    it('lo que se gastó por encima queda en contra', function () {
        fondoCargar(1000);
        fondoPedido(101, fondoBs(1300, '5550101'));
        expect(fondoSaldo())->toBe(-300.0)->and($this->getJson('/api/finance/shipping-funds')->json('funds.0'))->toMatchArray(['low' => true, 'guides_left' => 0]);
    });

    it('sin sus tablas, subir la guía funciona como siempre', function () {
        foreach (['shipping_fund_guides', 'shipping_fund_topups', 'shipping_funds'] as $t) {
            Schema::drop($t);
            app()->forgetInstance("schema-check:{$t}");
        }
        fondoPedido(101, fondoBs(1300, '5550101'));
        $this->getJson('/api/finance/shipping-funds')->assertOk()->assertJsonPath('ready', false);
        $this->getJson('/api/finance/courier-payments')->assertJsonPath('groups.0.guides.0.order', '#101');
        Sanctum::actingAs($this->agencia);
        $this->getJson('/api/shipping-fund')->assertOk()->assertJsonPath('fund', null);
    });
});

describe('cobro a destino', function () {
    it('no se descuenta ni se paga desde el banco, y la agencia se entera; con la guía pagada, sí', function (string $confianza) {
        fondoCargar();
        $o = fondoPedido(101, fondoBs(1300, '5550101', FONDO_DESTINO + ['confianza_campos' => ['pago_envio' => $confianza]]));

        expect(fondoSaldo())->toBe(20000.0)->and(Guide::first()->state)->toBe('collect')
            ->and(fondoAvisos($this->agencia))->toContain('La guía del pedido #101 salió con cobro a destino');
        Sanctum::actingAs($this->agencia);
        expect($this->getJson('/api/shipping-fund')->json('fund.waiting.collect'))->toBe(1)
            ->and($this->getJson('/api/shipping-fund')->json('fund.entries.0.note'))->toContain('Pide en la oficina una guía con el envío pagado');
        expect($this->getJson('/api/shipping-fund')->json('fund.entries.0.new_photo'))->toBeTrue();
        // la cambian por una con el envío pagado, con otro número: solo se descuenta esa
        fondoSube($o, fondoBs(1400, '5550999'));
        expect(fondoSaldo())->toBe(18600.0)->and(Guide::whereNull('voided_at')->sole()->guide_number)->toBe('5550999');
    })->with(['alta', 'baja']);

    it('si no se sabe si ya está pagada, espera', function (array $x) {
        fondoCargar();
        fondoPedido(101, fondoBs(1300, '5550101', $x));
        expect(fondoSaldo())->toBe(20000.0)->and(Guide::first()->state)->toBe('review')->and(Guide::first()->note)->toBe('No se lee con seguridad si el envío ya está pagado.');
    })->with(['no se ve' => [['pago_envio' => null]], 'con dudas' => [['confianza_campos' => ['pago_envio' => 'media']]]]);

    it('sin fondo tampoco se paga: queda «Por revisar» y cuenta el promedio', function () {
        $o = fondoPedido(101, fondoBs(1300, '5550101', FONDO_DESTINO));
        $this->getJson('/api/finance/courier-payments')->assertJsonPath('groups', [])->assertJsonPath('held.0.order', '#101');
        expect($this->getJson("/api/orders/{$o->id}/costs")->json('data.courier.reasons.0'))->toContain('cobro a destino')
            ->and((float) CostosBase::numeros($o)->courier_cost)->toBe(5.0)->and(fondoAvisos($this->agencia))->toHaveCount(1);
    });

    it('si la primera lectura estuvo segura de que era a destino y la segunda dice que no, lo mira una persona', function () {
        fondoCargar();
        $o = fondoPedido(101, fondoBs(1300, '5550101', FONDO_DESTINO + ['confianza_campos' => ['monto' => 'media']]));
        fondoLee($o, fondoBs(1300, '5550101'));
        expect(fondoSaldo())->toBe(20000.0)->and(Guide::first()->state)->toBe('review');
    });

    it('ya descontada, con una foto nueva de cobro a destino: lo descontado vuelve', function () {
        fondoCargar();
        $o = fondoPedido(101, fondoBs(1300, '5550101'));
        fondoSube($o, fondoBs(1300, '5550101', FONDO_DESTINO));
        expect(fondoSaldo())->toBe(20000.0)->and(Guide::whereNull('voided_at')->sole())->state->toBe('collect')->previous_amount->toBe(1300.0);
    });

    it('la IA lo pregunta siempre, y una lectura de antes sin ese dato no se vuelve dudosa', function () {
        expect(CourierGuideReader::schema()['required'])->toContain('pago_envio')->and(CourierGuideReader::parse(CostosBase::lectura(FONDO_DESTINO))['secure'])->toBeTrue();
        $vieja = array_diff_key(CourierGuideReader::parse(CostosBase::lectura()), ['pays' => 1]);
        expect(CourierCosts::reasons($vieja, 6.5, 'MRW', 5, null))->toBe([]);
    });
});

describe('lo que ve cada quien', function () {
    it('la agencia ve lo suyo, sin precios de venta ni promedios, y contesta si le llegó', function () {
        fondoCargar(20000, ['reference' => '123456']);
        fondoPedido(101, fondoBs(1300, '5550101'), ['rider_name' => 'Pedro']);
        fondoPedido(102, ['monto' => 30, 'monto_tal_cual' => '$ 30,00', 'numero_guia' => '5550102']); // más del doble del promedio
        $t = Topup::first();
        Sanctum::actingAs($this->agencia);
        $r = $this->getJson('/api/shipping-fund')->assertOk();
        $f = $r->json('fund');
        expect($f['balance'])->toEqual(18700)->and($f['guides_left'])->toBe(14)->and($f)->not->toHaveKeys(['suggested', 'min_ves', 'days_left'])
            ->and($f['entries'][0])->toMatchArray(['order' => '#102', 'state' => 'review', 'note' => 'El dueño la está revisando.', 'new_photo' => false])
            ->and($f['entries'][1])->toMatchArray(['order' => '#101', 'amount' => 1300, 'after' => 18700, 'rider' => 'Pedro', 'company' => 'MRW', 'guide_number' => '5550101'])
            ->and($r->getContent())->not->toContain('promedio')->not->toContain('usd')->not->toContain('María');
        expect($f['to_confirm'])->toEqual([['id' => $t->id, 'amount' => 20000, 'reference' => '123456', 'paid_on' => '2026-12-30', 'answer' => null]]);
        $this->postJson("/api/shipping-fund/topups/{$t->id}/answer", ['received' => false])->assertOk()->assertJsonPath('fund.entries.2.answer', 'missing')->assertJsonPath('fund.to_confirm.0.answer', 'missing');
        $this->postJson("/api/shipping-fund/topups/{$t->id}/answer", ['received' => false])->assertOk();
        expect(fondoAvisos($this->admin))->toHaveCount(1);
        $this->postJson("/api/shipping-fund/topups/{$t->id}/answer", ['received' => true])->assertOk()->assertJsonPath('fund.entries.2.answer', 'received')->assertJsonPath('fund.to_confirm', []);
        $this->get("/api/shipping-fund/topups/{$t->id}/receipt")->assertOk();
    });

    it('otra agencia no lo ve, y nadie más entra', function () {
        fondoCargar();
        $t = Topup::first();
        Sanctum::actingAs(PedidosBase::rol('Agencia', 'Otra', 6));
        $this->getJson('/api/shipping-fund')->assertOk()->assertJsonPath('fund', null);
        $this->postJson("/api/shipping-fund/topups/{$t->id}/answer", ['received' => true])->assertNotFound();
        $this->get("/api/shipping-fund/topups/{$t->id}/receipt")->assertNotFound();
        $this->get('/api/shipping-fund/excel')->assertNotFound();
        $this->getJson('/api/finance/shipping-funds')->assertForbidden();
        foreach (['Vendedor', 'Gerente', 'Master'] as $i => $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol, null, 40 + $i));
            $this->getJson('/api/finance/shipping-funds')->assertForbidden();
            $this->getJson('/api/shipping-fund')->assertForbidden();
        }
        expect($t->fresh()->answer)->toBeNull();
    });

    it('la lista va de lo más nuevo a lo más viejo con lo que quedó, y se puede pedir más', function () {
        fondoCargar();
        foreach (range(1, 7) as $i) {
            Carbon::setTestNow(now()->addMinute());
            fondoPedido(100 + $i, fondoBs(100 * $i, "555010{$i}"));
        }
        $r = $this->getJson('/api/finance/shipping-funds?limit=5');
        expect(array_column($r->json('funds.0.entries'), 'after'))->toEqual([17200, 17900, 18500, 19000, 19400])->and($r->json('funds.0.more'))->toBeTrue();
        $todo = $this->getJson('/api/finance/shipping-funds?limit=50')->json('funds.0');
        expect($todo['entries'])->toHaveCount(8)->and($todo['more'])->toBeFalse()->and(end($todo['entries'])['after'])->toEqual(20000)->and(end($todo['entries'])['kind'])->toBe('topup');
    });

    it('el Excel es el mismo para los dos y cuadra con el fondo', function () {
        fondoCargar(20000, ['reference' => '000123456']);
        fondoPedido(101, fondoBs(1300, '0055501'));
        fondoPedido(102, fondoBs(900, '5550102', FONDO_DESTINO));
        $this->get('/api/finance/shipping-funds/' . ShippingFund::first()->id . '/excel')->assertOk();
        Sanctum::actingAs($this->agencia);
        $this->get('/api/shipping-fund/excel')->assertOk();
        $path = app(ShippingFundExcel::class)->export(ShippingFund::with('agency')->first());
        $book = IOFactory::load($path);
        $filas = fn (string $hoja) => $book->getSheetByName($hoja)->toArray(null, false, false);
        @unlink($path);

        expect($book->getSheetNames())->toBe(['Resumen', 'Movimientos', 'Guías', 'Cargas'])
            ->and(array_column($filas('Resumen'), 1, 0))->toMatchArray(['Cargado (Bs)' => 20000, 'Descontado en guías (Bs)' => 1300, 'Queda (Bs)' => 18700, 'Guías sin descontar todavía' => 1])
            ->and($filas('Cargas')[1])->toBe(['30/12/2026', '000123456', 20000.0, 'Sin contestar', null])
            ->and($filas('Guías')[1][3])->toBe('0055501')->and($filas('Guías')[2][6])->toBe('Cobro a destino')
            ->and(array_column($filas('Movimientos'), 5))->toEqual(['Quedó (Bs)', 20000, 18700, 18700]);
    });
});

describe('la alerta', function () {
    it('avisa una sola vez cuando no alcanza para dos días, y se vuelve a armar al cargar', function () {
        fondoCargar(5000, ['reference' => '1']);
        foreach (range(1, 2) as $i) {
            fondoPedido(100 + $i, fondoBs(900, "555010{$i}"));
        }
        expect(fondoAvisos($this->admin))->toHaveCount(1) // quedan 3.200 y en un día se van 1.800
            ->and(Notification::sent($this->admin, ShippingFundNotification::class)->first()->toArray($this->admin)['message'])->toContain('Bs 3.200,00')->toContain('unos 3 env')->toContain('Bs 15.000,00');
        fondoPedido(103, fondoBs(900, '5550103'));
        app(ShippingFunds::class)->sweep();
        expect(fondoAvisos($this->admin))->toHaveCount(1);
        $dia = fn () => ReminderRules::occurrence('shipping_fund', '2026-12-30', '2026-12-30', ['shipping_fund' => app(ShippingFunds::class)->forCalendar()]);
        expect($dia()['title'])->toStartWith('Carga el fondo de envíos de')->and($dia()['lines'][0]['value'])->toBe('Queda poco');
        fondoCargar(20000, ['reference' => '2'])->assertJsonPath('funds.0.low', false);
        expect($dia()['hidden'] ?? false)->toBeTrue()->and(ShippingFund::first()->low_alerted_at)->toBeNull();
        fondoPedido(104, ['monto' => 9.5, 'monto_tal_cual' => '$ 9,50', 'numero_guia' => '5550104']);
        $this->putJson('/api/finance/shipping-funds/' . ShippingFund::first()->id, ['min_ves' => 21000])->assertOk()->assertJsonPath('funds.0.low', true);
        expect(fondoAvisos($this->admin))->toHaveCount(2);
    });

    it('«Tu día» dice lo que no llegó y las guías por mirar, y nada cuando todo está bien', function () {
        fondoCargar(20000, ['reference' => '123456']);
        expect(app(ShippingFunds::class)->forCalendar())->toBe([]);
        fondoPedido(101, fondoBs(900, '5550101', FONDO_DESTINO));
        fondoPedido(102, fondoBs(900, '5550102', ['pago_envio' => null]));
        Topup::first()->update(['answer' => 'missing']);
        $t = ReminderRules::occurrence('shipping_fund', '2026-12-30', '2026-12-30', ['shipping_fund' => app(ShippingFunds::class)->forCalendar()]);
        expect($t['title'])->toBe('Una carga del fondo de envíos no llegó')->and(array_column($t['lines'], 'value'))->toBe(['Bs 20.000,00', '1 guía', '1 guía']);
    });
});

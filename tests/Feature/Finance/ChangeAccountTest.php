<?php

use App\Models\FinancialAuditLog;
use App\Models\FinancialTransaction as Tx;
use App\Models\Order;
use App\Services\Finance\CashLedger;
use App\Services\Finance\MissingAccounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CajaBase;
use Tests\Support\PedidosBase;

// Plan «.237» (dinero-9, dueño 14/12/2026): todo vuelto de la empresa sale de una cuenta de la caja. Si el sistema no puede
// saber la cuenta por el método («Dólares efectivo», pago móvil con cuentas que van a cuentas de la caja distintas, o sin
// decir por dónde, como los de la app del repartidor), sale en Finanzas › «Caja» › «Vueltos sin cuenta» y el Admin la elige.
// La parte del efectivo de la agencia no cambia. En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    CajaBase::esquema();
    PedidosBase::fingir(true); // los observers corren: el vuelto corregido después se arregla con Order::saved
    CajaBase::tasas(400, 410);

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->agencia = PedidosBase::rol('Agencia', 'Centro');
    $this->cajaUsd = CajaBase::cuenta('Caja USD', 'USD', 'cash');
    $this->zelle = CajaBase::cuenta('Zelle', 'USD', 'wallet');
    $this->banesco = CajaBase::cuenta('Banesco', 'VES');
    $this->bancamiga = CajaBase::cuenta('Bancamiga', 'VES');
    $this->euros = CajaBase::cuenta('Euros', 'EUR', 'cash');
    $this->vieja = CajaBase::cuenta('Vieja', 'USD', 'cash', false);
    CajaBase::cuentaEmpresa('Zelle empresa', 'zelle', 'USD', $this->zelle);
    $this->pmBanesco = CajaBase::cuentaEmpresa('PM Banesco', 'pago_movil', 'VES', $this->banesco);
    $this->pmBancamiga = CajaBase::cuentaEmpresa('PM Bancamiga', 'pago_movil', 'VES', $this->bancamiga);

    // #P9001: entregada el 20/11 por la agencia, total $20, el cliente pagó $25 en efectivo y la empresa le dio $5 de vuelto
    $this->vuelto = function (array $extra = [], array $pagos = [['DOLARES_EFECTIVO', 25]]): Order {
        $order = PedidosBase::pedidoEn('Entregado', $extra + ['name' => '#P9001', 'agency_id' => $this->agencia->id, 'delivered_at' => '2026-11-20 15:00:00',
            'current_total_price' => 20, 'change_covered_by' => 'company', 'change_amount' => 5, 'change_amount_company' => 5,
            'change_method_company' => 'DOLARES_EFECTIVO']);
        foreach ($pagos as [$method, $amount]) {
            DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => $method, 'amount' => $amount]);
        }
        app(CashLedger::class)->syncOrders([$order->id]);

        return $order;
    };
    $this->salida = fn (Order $o) => Tx::where('source_type', 'order')->where('source_id', $o->id)->where('leg', 'change')->whereNull('voided_at')->get();
    $this->lista = function () {
        Sanctum::actingAs($this->admin);

        return $this->getJson('/api/finance/cash')->assertOk()->json('warnings.changes_without_account');
    };
    $this->poner = function (Order $o, int $account, ?float $bs = null) {
        Sanctum::actingAs($this->admin);

        return $this->putJson("/api/finance/changes/{$o->id}/account", array_filter(['financial_account_id' => $account, 'amount' => $bs], fn ($v) => $v !== null));
    };
});

afterEach(fn () => Carbon::setTestNow());

describe('«Vueltos sin cuenta» (dinero-9)', function () {
    it('un vuelto en «Dólares efectivo» no sale de ninguna cuenta y sale en la lista; con su comprobante dice «ya pagado»', function () {
        $o = ($this->vuelto)();
        expect(($this->salida)($o))->toHaveCount(0);

        // (en JSON, 5.0 llega como 5)
        expect(($this->lista)())->toEqual([[
            'order_id' => $o->id, 'order' => '#P9001', 'amount_usd' => 5.0, 'method' => 'Dólares efectivo', 'delivered_on' => '2026-11-20', 'paid' => false,
        ]]);

        DB::table('order_change_extras')->insert(['order_id' => $o->id, 'change_receipt' => 'vueltos/9001.jpg']);
        expect(($this->lista)()[0]['paid'])->toBeTrue();
    });

    it('«Poner cuenta» › «Caja USD»: sale el vuelto de esa cuenta el día de la entrega, sin tocar el efectivo de la agencia', function () {
        $o = ($this->vuelto)();
        $agencia = Tx::where('source_type', 'order')->where('source_id', $o->id)->whereIn('leg', ['cash_usd', 'cash_ves'])->get();
        expect($agencia)->toHaveCount(1);

        ($this->poner)($o, $this->cajaUsd)->assertOk()->assertJson(['message' => 'El vuelto de #P9001 sale de Caja USD.']);

        $tx = ($this->salida)($o)->sole();
        expect($tx->only(['financial_account_id', 'kind', 'amount', 'currency', 'amount_usd']))
            ->toBe(['financial_account_id' => $this->cajaUsd, 'kind' => Tx::COMPANY_CHANGE, 'amount' => -5.0, 'currency' => 'USD', 'amount_usd' => -5.0])
            ->and($tx->occurred_on->toDateString())->toBe('2026-11-20')
            ->and(($this->lista)())->toBe([]);
        // El efectivo de la agencia queda igual: el mismo movimiento, sin anular
        $despues = Tx::where('source_type', 'order')->where('source_id', $o->id)->whereIn('leg', ['cash_usd', 'cash_ves'])->get();
        expect($despues->pluck('id')->all())->toBe($agencia->pluck('id')->all())
            ->and($despues->whereNotNull('voided_at'))->toHaveCount(0);
        expect(FinancialAuditLog::where('action', 'change_account_set')->where('subject_id', $o->id)->count())->toBe(1);
    });

    it('en bolívares: con los Bs escritos sale ese monto; sin escribirlos, el vuelto a su tasa BCV euro, y queda fijo', function () {
        $o = ($this->vuelto)();
        ($this->poner)($o, $this->banesco, 2000)->assertOk();
        expect(($this->salida)($o)->sole()->only(['amount', 'currency', 'amount_usd', 'rate']))
            ->toBe(['amount' => -2000.0, 'currency' => 'VES', 'amount_usd' => -5.0, 'rate' => 400.0]);

        $otra = ($this->vuelto)(['name' => '#P9002']);
        ($this->poner)($otra, $this->banesco)->assertOk();
        expect((float) DB::table('order_change_extras')->where('order_id', $otra->id)->value('change_paid_ves'))->toBe(2050.0)
            ->and(($this->salida)($otra)->sole()->amount)->toBe(-2050.0);

        // Al día siguiente la BCV euro sube: la noche lo revisa todo y la salida no cambia
        CajaBase::tasas(400, 420);
        app(CashLedger::class)->resyncAll();
        app(CashLedger::class)->resyncAll();
        expect(Tx::where('source_id', $otra->id)->where('leg', 'change')->whereNotNull('voided_at')->count())->toBe(0)
            ->and(($this->salida)($otra)->sole()->amount)->toBe(-2050.0);
    });

    it('pago móvil: con cuentas que van a cuentas de la caja distintas sale en la lista; con una sola, sale solo de esa', function () {
        $pm = ($this->vuelto)(['change_method_company' => 'BOLIVARES_PAGOMOVIL']);
        expect(collect(($this->lista)())->pluck('method')->all())->toBe(['Pago Móvil (Bolívares)']);

        // Las dos cuentas de pago móvil van a Banesco: el vuelto sale solo de ahí y deja la lista
        DB::table('company_accounts')->where('id', $this->pmBancamiga)->update(['financial_account_id' => $this->banesco]);
        app(CashLedger::class)->syncOrders([$pm->id]);
        expect(($this->salida)($pm)->sole()->financial_account_id)->toBe($this->banesco)
            ->and(($this->lista)())->toBe([]);
    });

    it('un vuelto por Zelle con una sola cuenta sigue saliendo solo, y no está en la lista', function () {
        $z = ($this->vuelto)(['change_method_company' => 'ZELLE_DOLARES']);
        expect(($this->salida)($z)->sole()->financial_account_id)->toBe($this->zelle)
            ->and(($this->lista)())->toBe([]);
    });

    it('el vuelto de la app del repartidor (sin método) sale en la lista como «sin decir por dónde»', function () {
        $o = ($this->vuelto)(['change_amount' => 3, 'change_amount_company' => null, 'change_method_company' => null, 'current_total_price' => 22]);
        expect(($this->lista)())->toEqual([[
            'order_id' => $o->id, 'order' => '#P9001', 'amount_usd' => 3.0, 'method' => 'sin decir por dónde', 'delivered_on' => '2026-11-20', 'paid' => false,
        ]]);
    });

    it('lo que no se puede: una orden sin vuelto de la empresa, una cuenta inactiva o en euros', function () {
        $sin = ($this->vuelto)(['name' => '#P9003', 'change_covered_by' => null, 'change_amount' => null, 'change_amount_company' => null, 'change_method_company' => null]);
        ($this->poner)($sin, $this->cajaUsd)->assertStatus(422)->assertJson(['message' => 'Esta orden no tiene un vuelto de la empresa.']);

        $o = ($this->vuelto)();
        ($this->poner)($o, $this->vieja)->assertStatus(422)->assertJson(['message' => 'Esa cuenta no existe, está inactiva o es el efectivo de una agencia.']);
        ($this->poner)($o, $this->euros)->assertStatus(422)->assertJson(['message' => 'Esa cuenta es en euros: elige una en dólares, USDT o bolívares.']);
        expect(($this->salida)($o))->toHaveCount(0)
            ->and(DB::table('order_change_extras')->where('order_id', $o->id)->value('change_financial_account_id'))->toBeNull();
    });

    it('cambiarle la cuenta: el movimiento de antes se anula y nace otro', function () {
        $o = ($this->vuelto)();
        ($this->poner)($o, $this->cajaUsd)->assertOk();
        $antes = ($this->salida)($o)->sole();
        ($this->poner)($o, $this->zelle)->assertOk();

        expect(Tx::find($antes->id)->void_reason)->toBe('Cambió el origen: la cuenta')
            ->and(($this->salida)($o)->sole()->financial_account_id)->toBe($this->zelle);
    });

    it('corregir el vuelto después: el monto nuevo sale con la misma tasa; otro método le quita la cuenta elegida', function () {
        $o = ($this->vuelto)(['change_method_company' => 'BOLIVARES_PAGOMOVIL']);
        ($this->poner)($o, $this->banesco)->assertOk();
        expect((float) DB::table('order_change_extras')->where('order_id', $o->id)->value('change_paid_ves'))->toBe(2050.0);

        // En «Gestión de Vuelto»: de $5 a $4
        $o = Order::find($o->id);
        $o->change_amount_company = 4;
        $o->save();
        expect((float) DB::table('order_change_extras')->where('order_id', $o->id)->value('change_paid_ves'))->toBe(1640.0);
        app(CashLedger::class)->syncOrders([$o->id]);
        expect(($this->salida)($o)->sole()->only(['amount', 'rate', 'amount_usd']))->toBe(['amount' => -1640.0, 'rate' => 410.0, 'amount_usd' => -4.0]);

        // Ahora por Zelle (una sola cuenta): se borra la cuenta elegida y sale de la de Zelle
        $o->change_method_company = 'ZELLE_DOLARES';
        $o->save();
        $extra = DB::table('order_change_extras')->where('order_id', $o->id)->first();
        expect($extra->change_financial_account_id)->toBeNull()
            ->and($extra->change_paid_ves)->toBeNull()
            ->and(FinancialAuditLog::where('action', 'change_account_cleared')->where('subject_id', $o->id)->value('reason'))->toBe('Cambió cómo se dio el vuelto');
        app(CashLedger::class)->syncOrders([$o->id]);
        expect(($this->salida)($o)->sole()->financial_account_id)->toBe($this->zelle);
    });

    // Revisión: la tasa fija sale de lo guardado (los Bs ÷ el vuelto de antes), no del movimiento de la caja, que no existe
    // mientras la orden está fuera de «Entregado». Antes salía a la BCV euro de hoy (Bs 1.640 a 410) en vez de Bs 2.000 a 500
    it('corregir el vuelto con la orden fuera de «Entregado»: los Bs escritos siguen a su misma tasa al volver', function () {
        $o = ($this->vuelto)(['change_method_company' => 'BOLIVARES_PAGOMOVIL']);
        ($this->poner)($o, $this->bancamiga, 2500)->assertOk(); // Bs escritos a mano: tasa 500, no la BCV euro (410)
        $ledger = app(CashLedger::class);

        // La orden sale de «Entregado»: su vuelto deja de salir de la caja
        $o = Order::find($o->id);
        $o->status_id = PedidosBase::estado('En ruta');
        $o->save();
        $ledger->syncOrders([$o->id]);
        expect(($this->salida)($o))->toHaveCount(0);

        // Se corrige el vuelto (de $5 a $4) mientras está fuera, y vuelve a «Entregado»
        $o->change_amount = 4;
        $o->change_amount_company = 4;
        $o->save();
        expect((float) DB::table('order_change_extras')->where('order_id', $o->id)->value('change_paid_ves'))->toBe(2000.0);
        // (como lo deja FinanceTriggers al volver a «Entregado»; directo, sin los avisos de WhatsApp de la entrega)
        DB::table('orders')->where('id', $o->id)->update(['status_id' => PedidosBase::estado('Entregado'), 'delivered_at' => now()]);
        $ledger->syncOrders([$o->id]);
        expect(($this->salida)($o)->sole()->only(['financial_account_id', 'amount', 'rate', 'amount_usd']))
            ->toBe(['financial_account_id' => $this->bancamiga, 'amount' => -2000.0, 'rate' => 500.0, 'amount_usd' => -4.0]);
    });

    it('lo que dice «Tu día»: los mismos vueltos que la pantalla, hasta 20, y cuántos son', function () {
        $o = ($this->vuelto)();
        $f = app(MissingAccounts::class)->forCalendar();
        expect($f['changes_count'])->toBe(1)
            ->and($f['changes'][0]['order'])->toBe('#P9001')
            ->and($f['payouts_count'])->toBe(0);
        ($this->poner)($o, $this->cajaUsd)->assertOk();
        expect(app(MissingAccounts::class)->forCalendar()['changes_count'])->toBe(0);
    });

    it('el Gerente no pone cuentas (Finanzas es del Admin)', function () {
        $o = ($this->vuelto)();
        Sanctum::actingAs(PedidosBase::rol('Gerente', 'Geri'));
        $this->putJson("/api/finance/changes/{$o->id}/account", ['financial_account_id' => $this->cajaUsd])->assertForbidden();
        expect(($this->salida)($o))->toHaveCount(0);
    });
});

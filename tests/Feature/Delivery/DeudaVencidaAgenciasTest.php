<?php

use App\Models\AccountPayable;
use App\Models\AgencyWeeklyClosure;
use App\Models\FinancialTransaction as Tx;
use App\Models\PayablePayment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\Tools\ClosuresTool;
use App\Services\Business\Holidays;
use App\Services\Finance\AgencyCash;
use App\Services\Finance\CashDashboard;
use App\Services\Finance\EstimatedAgencyDebts;
use App\Services\Metrics\Period;
use App\Services\Metrics\Readers\TeamReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CajaBase;
use Tests\Support\CarrerasBase;
use Tests\Support\CostosBase;
use Tests\Support\PedidosBase;

// Dueño, 31/12/2026 (FICHA-CIERRE-OBLIGATORIO-AGENCIAS, parte B): «si yo no lo apruebo, no importa. Si pasó la fecha, se descuenta eso que es
// lo que dice el sistema… yo le pago por fuera». 02/01/2027: lo pagado por fuera no está descontado de la caja.

beforeEach(function () {
    Carbon::setTestNow('2027-01-07 09:00:00'); // jueves
    CarrerasBase::esquema();
    Storage::fake('local');
    Notification::fake();
    Holidays::forget();
    Schema::drop('payable_payments');
    Schema::create('payable_payments', function ($t) {
        $t->id();
        foreach (['account_payable_id', 'company_account_id', 'financial_account_id', 'cash_movement_id', 'voided_by', 'created_by'] as $c) {
            $t->unsignedBigInteger($c)->nullable();
        }
        foreach (['amount', 'rate', 'amount_usd', 'applied_amount'] as $c) {
            $t->decimal($c, 16, 4)->default(0);
        }
        $t->string('currency', 5)->nullable();
        $t->date('paid_at')->nullable();
        foreach (['receipt_path', 'notes', 'void_reason'] as $c) {
            $t->string($c)->nullable();
        }
        $t->timestamp('voided_at')->nullable();
        $t->timestamps();
    });
    foreach (['accounts_receivable' => ['debtor_name', 'currency'], 'recurring_expenses' => ['name']] as $tabla => $textos) {
        if (!Schema::hasTable($tabla)) {
            Schema::create($tabla, function ($t) use ($textos) {
                $t->id();
                foreach ($textos as $c) {
                    $t->string($c)->nullable();
                }
                $t->date('due_date')->nullable();
                $t->date('issued_at')->nullable();
                $t->boolean('is_active')->default(true);
                $t->timestamp('voided_at')->nullable();
                $t->timestamps();
            });
        }
    }
    $this->usd = CajaBase::cuenta('Zelle', 'USD');
    $this->bs = CajaBase::cuenta('Banesco', 'VES');
    Sanctum::actingAs(User::find(1));
    // Una semana de la agencia con carreras de $3 (su tarifa); con distancia, lo que diga la ruta
    $this->semana = function (string $lunes, array $carreras = [null], array $extra = [], int $agencia = 5): AgencyWeeklyClosure {
        foreach ($carreras as $i => $costo) {
            $o = PedidosBase::pedidoEn('Entregado', ['agency_id' => $agencia, 'city_id' => 103, 'current_total_price' => 50, 'delivered_at' => "{$lunes} 15:00:00", 'was_shipped' => true]);
            $ruta = $costo === null ? null : DB::table('order_delivery_routes')->insertGetId(['order_id' => $o->id, 'calculation_status' => 'calculated', 'expected_cost' => $costo]);
            $ganancia = DB::table('earnings')->insertGetId(['order_id' => $o->id, 'user_id' => $agencia, 'role_type' => 'agencia', 'amount_usd' => 3, 'earning_date' => $lunes]);
            DB::table('agency_trips')->insert(['order_id' => $o->id, 'agency_id' => $agencia, 'type' => 'normal', 'price_usd' => 3, 'trip_date' => $lunes,
                'started_at' => "{$lunes} 12:00:00", 'earning_id' => $ganancia, 'delivery_route_id' => $ruta]);
        }

        return AgencyWeeklyClosure::create($extra + ['agency_id' => $agencia, 'period_start' => $lunes, 'period_end' => Carbon::parse($lunes)->addDays(6)->toDateString(),
            'status' => AgencyWeeklyClosure::PENDING_FILE]);
    };
    $this->debe = fn () => app(EstimatedAgencyDebts::class)->due()->pluck('amount_usd', 'closure_id')->all();
    $this->caja = fn () => app(CashDashboard::class)->build('2027-01-01', '2027-01-31');
    $this->saldo = fn (int $cuenta) => round((float) Tx::where('financial_account_id', $cuenta)->whereNull('voided_at')->sum('amount'), 2);
    $this->porFuera = fn (array $semanas, array $extra = []) => $this->postJson('/api/delivery/closures/pay-outside', $extra + ['weeks' => $semanas, 'financial_account_id' => $this->usd]);
});

afterEach(function () {
    Carbon::setTestNow();
    Holidays::forget();
});

describe('la deuda vencida', function () {
    it('cuenta al terminar el miércoles, no antes', function () {
        $c = ($this->semana)('2026-12-28', [null, 4.5]);
        Carbon::setTestNow('2027-01-06 23:59:00');
        expect(($this->debe)())->toBe([]);
        Carbon::setTestNow('2027-01-07 00:00:00');
        expect(($this->debe)())->toEqual([$c->id => 7.5]); // $3 de tarifa y $4,50 por su distancia
    });

    it('si el miércoles es feriado, al terminar el siguiente día de trabajo', function () {
        Setting::set(Holidays::SETTING, ['2027-01-06']);
        Holidays::forget();
        ($this->semana)('2026-12-28');
        expect(($this->debe)())->toBe([]);
        Carbon::setTestNow('2027-01-08 00:01:00');
        expect(($this->debe)())->toHaveCount(1);
    });

    it('baja lo disponible para inventario y sale en «Por pagar» como estimado, una línea por agencia', function () {
        $antes = ($this->caja)();
        ($this->semana)('2026-12-21', [null, null]);
        ($this->semana)('2026-12-28', [4]);
        $r = ($this->caja)();
        expect($r['payable_usd'])->toEqual(10)->and($r['payable_estimated_usd'])->toEqual(10)->and($r['payable_estimated_weeks'])->toBe(2)
            ->and(round($antes['inventory_capital_usd'] - $r['inventory_capital_usd'], 2))->toEqual(10)
            ->and($r['payable_overdue_usd'])->toEqual(0);
        $linea = collect($r['upcoming'])->where('type', 'estimated')->values();
        expect($linea)->toHaveCount(1)->and($linea[0]['payee'])->toBe('PYP')->and($linea[0]['amount_usd'])->toEqual(10)->and($linea[0]['overdue'])->toBeFalse();
        $this->getJson('/api/finance/cash/payables')->assertOk()->assertJsonPath('estimated.0.weeks', 2);
    });

    it('con archivo sin revisar también cuenta, con las carreras y no con lo que cobra la agencia', function () {
        $c = ($this->semana)('2026-12-28', [null, 5], ['status' => AgencyWeeklyClosure::PENDING_REVIEW, 'expected_total' => 3, 'reported_total' => 90]);
        expect(($this->debe)())->toEqual([$c->id => 8.0]);
    });

    it('al aprobarlo, el monto final toma su lugar: nunca las dos', function () {
        $c = ($this->semana)('2026-12-28', [null, null]);
        $c->update(['status' => AgencyWeeklyClosure::READY, 'final_approved_total' => 20, 'approved_at' => now()]);
        expect(($this->debe)())->toBe([])->and(($this->caja)()['payable_usd'])->toEqual(20);
        // reabierto: la deuda aprobada se anula y vuelve la estimada
        $c->update(['status' => AgencyWeeklyClosure::PENDING_REVIEW, 'final_approved_total' => null]);
        expect(($this->caja)()['payable_usd'])->toEqual(6);
    });

    it('reabierto con una parte ya pagada, cuenta solo lo que falta de su deuda', function () {
        $c = ($this->semana)('2026-12-28', [null, null]);
        $c->update(['status' => AgencyWeeklyClosure::READY, 'final_approved_total' => 20, 'approved_at' => now()]);
        app(AgencyCash::class)->closurePayable($c)->update(['paid_amount' => 15]);
        $c->update(['status' => AgencyWeeklyClosure::PENDING_REVIEW, 'final_approved_total' => null]);
        expect(($this->debe)())->toBe([])->and(($this->caja)()['payable_usd'])->toEqual(5);
    });

    it('no cuenta las carreras anuladas ni lo que se pagaba antes de arrancar la caja', function () {
        ($this->semana)('2026-10-05'); // su miércoles fue el 14/10, el día del arranque
        $c = ($this->semana)('2026-12-28', [null, null]);
        DB::table('agency_trips')->where('trip_date', '2026-12-28')->limit(1)->update(['voided_at' => now()]);
        $anulada = DB::table('agency_trips')->whereNotNull('voided_at')->value('earning_id');
        DB::table('earnings')->where('id', $anulada)->delete(); // como AgencyTrips al anular
        expect(($this->debe)())->toEqual([$c->id => 3.0]);
    });

    it('lo de antes de anotar las carreras: lo que ganó la agencia por lo que salió', function () {
        $c = ($this->semana)('2026-12-28', []);
        foreach ([true, false] as $salio) {
            $o = PedidosBase::pedidoEn('Entregado', ['agency_id' => 5, 'was_shipped' => $salio]);
            DB::table('earnings')->insert(['order_id' => $o->id, 'user_id' => 5, 'role_type' => 'agencia', 'amount_usd' => 4, 'earning_date' => '2026-12-29']);
        }
        expect(($this->debe)())->toEqual([$c->id => 4.0]);
    });

    it('varias encomiendas de un viaje cuentan como una carrera', function () {
        CarrerasBase::ajuste(3);
        Carbon::setTestNow('2026-12-29 11:00:00');
        CarrerasBase::salen(3);
        $c = AgencyWeeklyClosure::firstOrCreate(['agency_id' => 5, 'period_start' => '2026-12-28'], ['period_end' => '2027-01-03', 'status' => AgencyWeeklyClosure::PENDING_FILE]);
        Carbon::setTestNow('2027-01-07 09:00:00');
        expect(($this->debe)())->toEqual([$c->id => 3.0]);
    });

    it('una carrera cobrada en el cierre aprobado de otra semana no se cuenta otra vez', function () {
        $c = ($this->semana)('2026-12-21', [null, null]);
        $otro = ($this->semana)('2026-12-28', [], ['status' => AgencyWeeklyClosure::READY, 'final_approved_total' => 3]);
        $archivo = DB::table('agency_closure_files')->insertGetId(['closure_id' => $otro->id, 'version' => 1, 'path' => 'x', 'original_name' => 'x.csv']);
        DB::table('agency_closure_rows')->insert(['closure_id' => $otro->id, 'file_id' => $archivo, 'position' => 1, 'raw_data' => '[]', 'is_current' => true, 'match_status' => 'matched',
            'matched_trip_id' => DB::table('agency_trips')->value('id'), 'approved_cost' => 3]);
        expect(($this->debe)())->toEqual([$c->id => 3.0]);
    });
});

describe('«Ya lo pagué por fuera»', function () {
    it('marca varias semanas, sale de la cuenta y deja de deberse', function () {
        $a = ($this->semana)('2026-12-14', [null, null]);
        $b = ($this->semana)('2026-12-21', [null]);
        $antes = CarrerasBase::delivery();
        ($this->porFuera)([['closure_id' => $a->id, 'amount' => 6, 'date' => '2026-12-23'], ['closure_id' => $b->id, 'amount' => 10, 'date' => '2026-12-30']], ['reference' => 'R1'])->assertOk();
        expect(($this->saldo)($this->usd))->toEqual(-16)->and(($this->debe)())->toBe([])->and(($this->caja)()['payable_usd'])->toEqual(0)
            ->and($a->fresh()->status)->toBe('pagado')->and($a->fresh()->paidOutside())->toBeTrue()->and($b->fresh()->payment_amount)->toEqual(10)
            ->and($b->fresh()->payment_date->toDateString())->toBe('2026-12-30')
            ->and(CarrerasBase::delivery())->toEqual($antes); // la ganancia no cambia
    });

    it('en bolívares salen los bolívares de cada semana', function () {
        $a = ($this->semana)('2026-12-14', [null, null]);
        ($this->porFuera)([['closure_id' => $a->id, 'amount' => 6, 'date' => '2026-12-23']], ['financial_account_id' => $this->bs])->assertStatus(422);
        expect($a->fresh()->status)->toBe('pendiente_archivo');
        ($this->porFuera)([['closure_id' => $a->id, 'amount' => 6, 'amount_ves' => 2471.33, 'date' => '2026-12-23']], ['financial_account_id' => $this->bs])->assertOk();
        expect(($this->saldo)($this->bs))->toEqual(-2471.33)->and(AccountPayable::first()->balance())->toEqual(0);
    });

    it('«ya está descontado de la caja»: queda pagado y no sale nada', function () {
        $a = ($this->semana)('2026-12-14');
        ($this->porFuera)([['closure_id' => $a->id, 'amount' => 3, 'date' => '2026-12-23']], ['already_out' => true])->assertOk();
        expect(Tx::count())->toBe(0)->and($a->fresh()->status)->toBe('pagado')->and(($this->caja)()['payable_usd'])->toEqual(0);
    });

    it('sin cuenta no deja, y si una semana falla no se marca ninguna', function () {
        $a = ($this->semana)('2026-12-14');
        $b = ($this->semana)('2026-12-21', [null], ['status' => AgencyWeeklyClosure::PENDING_REVIEW]);
        $semana = fn ($c) => ['closure_id' => $c->id, 'amount' => 3, 'date' => '2026-12-30'];
        ($this->porFuera)([$semana($a)], ['financial_account_id' => null])->assertStatus(422);
        ($this->porFuera)([$semana($a), $semana($b)])->assertStatus(422);
        expect($a->fresh()->status)->toBe('pendiente_archivo')->and(Tx::count())->toBe(0)->and(AccountPayable::whereNull('voided_at')->count())->toBe(0);
    });

    it('tocar dos veces no paga dos veces', function () {
        $s = [['closure_id' => ($this->semana)('2026-12-14')->id, 'amount' => 3, 'date' => '2026-12-23']];
        ($this->porFuera)($s)->assertOk();
        ($this->porFuera)($s)->assertStatus(422);
        expect(($this->saldo)($this->usd))->toEqual(-3);
    });

    it('no deja una semana aprobada, una que no termina, ni una fecha futura', function () {
        $lista = ($this->semana)('2026-12-14', [null], ['status' => AgencyWeeklyClosure::READY, 'final_approved_total' => 3]);
        $esta = ($this->semana)('2027-01-04');
        $vieja = ($this->semana)('2026-12-21');
        foreach ([[$lista, '2026-12-23'], [$esta, '2027-01-07'], [$vieja, '2027-01-08']] as [$c, $dia]) {
            ($this->porFuera)([['closure_id' => $c->id, 'amount' => 3, 'date' => $dia]])->assertStatus(422);
        }
        expect(Tx::count())->toBe(0);
    });

    it('un archivo que no se pudo leer sí deja, y al deshacer vuelve como estaba', function () {
        $c = ($this->semana)('2026-12-28', [null], ['status' => AgencyWeeklyClosure::FILE_RECEIVED, 'processing_error' => 'dañado', 'summary' => ['failure' => ['kind' => 'no_abre', 'file_id' => 1]]]);
        DB::table('agency_closure_files')->insert(['closure_id' => $c->id, 'version' => 1, 'path' => 'x', 'original_name' => 'x.pdf']);
        ($this->porFuera)([['closure_id' => $c->id, 'amount' => 3, 'date' => '2027-01-06']])->assertOk();
        $this->postJson("/api/delivery/closures/{$c->id}/undo-outside")->assertOk();
        $c = $c->fresh();
        expect($c->status)->toBe('archivo_recibido')->and($c->summary)->toBe(['failure' => ['kind' => 'no_abre', 'file_id' => 1]])->and($c->needsNewFile())->toBeTrue()
            ->and(($this->saldo)($this->usd))->toEqual(0)->and(($this->debe)())->toEqual([$c->id => 3.0])->and(PayablePayment::whereNull('voided_at')->count())->toBe(0);
        // y se puede volver a marcar, con otro monto
        ($this->porFuera)([['closure_id' => $c->id, 'amount' => 5, 'date' => '2027-01-06']])->assertOk();
        expect(($this->saldo)($this->usd))->toEqual(-5)->and(($this->caja)()['payable_usd'])->toEqual(0);
    });

    it('no se deshace un pago normal', function () {
        $c = ($this->semana)('2026-12-14', [null], ['status' => AgencyWeeklyClosure::PAID, 'final_approved_total' => 3, 'payment_method' => 'Pagado por fuera']);
        $this->postJson("/api/delivery/closures/{$c->id}/undo-outside")->assertStatus(422);
        expect($c->fresh()->status)->toBe('pagado');
    });

    it('no se come los descuentos por faltantes que esperan un cierre aprobado', function () {
        if (!Schema::hasTable('agency_charges')) {
            $this->markTestSkipped();
        }
        DB::table('agency_charges')->insert(['agency_id' => 5, 'description' => 'Faltante', 'quantity' => 1, 'amount_usd' => 2, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        ($this->porFuera)([['closure_id' => ($this->semana)('2026-12-14')->id, 'amount' => 3, 'date' => '2026-12-23']])->assertOk();
        expect(DB::table('agency_charges')->value('status'))->toBe('pending')->and(($this->saldo)($this->usd))->toEqual(-3);
    });

    it('pagada, la agencia ya no puede subir su archivo ni se le pide', function () {
        $c = ($this->semana)('2026-12-28');
        ($this->porFuera)([['closure_id' => $c->id, 'amount' => 3, 'date' => '2027-01-06']])->assertOk();
        Sanctum::actingAs(User::find(5));
        expect($this->getJson('/api/my-closures')->json('closures.0.reminder'))->toBeFalse();
        $this->post("/api/my-closures/{$c->id}/upload", ['file' => UploadedFile::fake()->createWithContent('a.csv', 'x')], ['Accept' => 'application/json'])->assertStatus(422);
    });

    it('la agencia ve el día que se le pagó, y el cierre dice de qué cuenta salió', function () {
        $a = ($this->semana)('2026-12-14');
        $b = ($this->semana)('2026-12-21');
        ($this->porFuera)([['closure_id' => $a->id, 'amount' => 3, 'date' => '2026-12-23']])->assertOk();
        ($this->porFuera)([['closure_id' => $b->id, 'amount' => 3, 'date' => '2026-12-30']], ['already_out' => true])->assertOk();
        $this->getJson("/api/delivery/closures/{$a->id}")->assertJsonPath('closure.payment.account', 'Zelle')->assertJsonPath('closure.paid_outside', true);
        $this->getJson("/api/delivery/closures/{$b->id}")->assertJsonPath('closure.payment.account', null);
        Sanctum::actingAs(User::find(5));
        expect(collect($this->getJson('/api/my-closures')->json('closures'))->firstWhere('id', $a->id)['paid_at'])->toBe('2026-12-23');
    });

    it('no le cambia a la agencia su «a tiempo»', function () {
        $puntual = fn () => collect(app(TeamReader::class)->agencyClosures(Period::fromPreset('custom', '2027-01-04', '2027-01-10', CarbonImmutable::now())))->pluck('on_time')->all();
        $mala = ($this->semana)('2026-12-28', [null], ['status' => AgencyWeeklyClosure::FILE_RECEIVED, 'processing_error' => 'dañado', 'uploaded_at' => '2027-01-06 12:00:00']);
        expect($puntual())->toBe([false]);
        ($this->porFuera)([['closure_id' => $mala->id, 'amount' => 3, 'date' => '2027-01-06']])->assertOk();
        expect($puntual())->toBe([false]);
        // marcada antes de que venciera: no pudo subirlo, no cuenta
        AgencyWeeklyClosure::whereKey($mala->id)->update(['paid_at' => '2027-01-05 10:00:00']);
        expect($puntual())->toBe([]);
    });

    it('solo el Admin', function () {
        $c = ($this->semana)('2026-12-14');
        Sanctum::actingAs(User::find(5));
        ($this->porFuera)([['closure_id' => $c->id, 'amount' => 3, 'date' => '2026-12-23']])->assertForbidden();
        $this->postJson("/api/delivery/closures/{$c->id}/undo-outside")->assertForbidden();
    });
});

it('la pantalla de Agencias trae lo aprobado y lo estimado por separado', function () {
    $c = ($this->semana)('2026-12-21', [4]);
    ($this->semana)('2026-12-14', [null], ['status' => AgencyWeeklyClosure::READY, 'final_approved_total' => 9]);
    $r = collect($this->getJson('/api/finance/agencies')->assertOk()->json('agencies'))->firstWhere('id', 5);
    expect($r['owed_usd'])->toEqual(9)->and($r['estimated_usd'])->toEqual(4)->and($r['estimated'][0]['closure_id'])->toBe($c->id)->and($r['estimated'][0]['can_pay_outside'])->toBeTrue();
    $lista = collect($this->getJson('/api/delivery/closures')->assertOk()->json('closures'));
    expect($lista->firstWhere('id', $c->id)['provisional'])->toEqual(4);
    $this->getJson("/api/delivery/closures/{$c->id}")->assertOk()->assertJsonPath('closure.can_pay_outside', true);
});

it('el asistente dice lo que se debe por todas las semanas, aunque la lista traiga solo las últimas 20', function () {
    foreach (range(0, 20) as $i) { // 21 semanas: 11 de una agencia y 10 de la otra
        ($this->semana)(Carbon::parse('2026-10-19')->addWeeks(intdiv($i, 2))->toDateString(), [null], [], 5 + $i % 2);
    }
    $r = app(ClosuresTool::class)->run(['agencia' => null, 'estado' => null, 'semana' => null])->data;
    expect($r['cierres'])->toHaveCount(20)->and(json_encode($r['deuda_estimada_total']))->toContain('63')
        ->and(array_column($r['deuda_estimada_por_agencia'], 'semanas'))->toBe([11, 10]);
});

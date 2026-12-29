<?php

use App\Jobs\AnalyzePaymentReceipt;
use App\Models\BankStatement;
use App\Models\BankStatementRow;
use App\Models\Order;
use App\Models\ReceiptCheck;
use App\Models\ReconciliationDay;
use App\Models\ReconciliationItem;
use App\Services\Payments\ReceiptChecker;
use App\Services\Payments\ReceiptReader;
use App\Services\Reconciliation\DayBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase as CB;
use Tests\Support\PedidosBase;

// .244 (dinero-8, dueño 14/12/2026): un comprobante de un día pasado que se aprueba a mano o se vuelve a leer entra solo a
// la conciliación de ese día (si no existía, se crea; si estaba «Completada» y el pago queda sin conciliar, vuelve a
// «Pendientes»). No para hoy (lo arma el comando de mañana a las 06:00) ni antes del primer día de conciliación. En la base en
// memoria, sin OpenAI (la lectura es de mentira).

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    CB::esquema();
    PedidosBase::fingir();
    CB::modo('enforce');
    Schema::create('statement_sources', function ($t) {
        $t->id();
        $t->string('name', 60)->unique();
        $t->string('currency', 8);
        $t->json('format')->nullable();
        $t->boolean('is_active')->default(true);
        $t->timestamps();
    });
    Schema::table('company_accounts', function ($t) {
        $t->string('icon')->nullable();
        $t->unsignedBigInteger('statement_source_id')->nullable();
        $t->unsignedBigInteger('financial_account_id')->nullable();
    });
    (require database_path('migrations/2026_10_07_120000_create_reconciliation_tables.php'))->up();
    $this->banesco = DB::table('statement_sources')->insertGetId(['name' => 'Banesco', 'currency' => 'VES']);
    DB::table('company_accounts')->where('id', 6)->update(['statement_source_id' => $this->banesco]);

    // El primer día de conciliación (sin pagos)
    ReconciliationDay::create(['date' => '2026-12-01', 'status' => ReconciliationDay::COMPLETED, 'completed_at' => '2026-12-02 06:00:00']);
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    Sanctum::actingAs($this->admin);
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de $10 por pago móvil a 360 y su comprobante del $dia: «No cuadra» (lo que leyó: Bs 3.600, ref. 00123456, a Banesco). */
function tarde244(string $dia, string $status = 'fail', array $pagos = [['PAGOMOVIL', 10]], array $extra = []): ReceiptCheck
{
    $order = PedidosBase::pedidoEn('En ruta', ['current_total_price' => 10]);
    foreach ($pagos as [$method, $amount]) {
        DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => $method, 'amount' => $amount, 'rate' => 360]);
    }

    return CB::revision($order, $status, $status === 'fail' ? [CB::aviso('amount', 'Monto insuficiente…', 'fail')] : [], $extra + [
        'created_at' => "{$dia} 15:00:00", 'kind' => 'pago_movil', 'amount' => 3600, 'currency' => 'VES', 'reference' => '00123456',
        'company_account_id' => 6, 'extracted' => json_encode(CB::leido(['monto' => 3600, 'referencia' => '00123456', 'fecha' => $dia])),
    ]);
}

/** El día $dia «Completada», con un pago ya conciliado y el extracto de Banesco con esas filas [referencia, monto]. */
function diaCompleto244(object $t, string $dia, array $filas = []): ReconciliationDay
{
    $day = ReconciliationDay::create(['date' => $dia, 'status' => ReconciliationDay::COMPLETED, 'completed_at' => "{$dia} 18:00:00"]);
    $statement = BankStatement::forceCreate(['reconciliation_day_id' => $day->id, 'statement_source_id' => $t->banesco, 'path' => 'x',
        'original_name' => 'banesco.xlsx', 'sha256' => str_repeat('0', 64), 'rows_read' => count($filas) + 1, 'rows_credit' => count($filas) + 1]);
    $old = BankStatementRow::create(['bank_statement_id' => $statement->id, 'line' => 2, 'date' => $dia, 'reference' => '99990000',
        'reference_norm' => '99990000', 'amount' => 1000]);
    $day->items()->create(['method' => 'pago_movil', 'currency' => 'VES', 'amount' => 1000, 'reference' => '99990000', 'reference_norm' => '99990000',
        'company_account_id' => 6, 'statement_source_id' => $t->banesco, 'status' => ReconciliationItem::MATCHED, 'bank_statement_row_id' => $old->id]);
    foreach ($filas as $i => [$reference, $amount]) {
        BankStatementRow::create(['bank_statement_id' => $statement->id, 'line' => $i + 3, 'date' => $dia, 'reference' => $reference,
            'reference_norm' => BankStatementRow::normalizeReference($reference), 'amount' => $amount]);
    }

    return $day;
}

$aprobar = fn (ReceiptCheck $c) => test()->postJson("/api/orders/{$c->order_id}/receipt-checks/{$c->id}/approve");

describe('aprobar a mano un comprobante de un día pasado (dinero-8)', function () use ($aprobar) {
    it('entra a la conciliación de ese día, que vuelve a «Pendientes» si el extracto no lo tiene', function () use ($aprobar) {
        $day = diaCompleto244($this, '2026-12-10');
        $check = tarde244('2026-12-10');

        $aprobar($check)->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'conciliación del 10/12'));
        $day->refresh();
        $nuevo = $day->items()->where('receipt_check_id', $check->id)->first();
        expect($day->items()->count())->toBe(2)
            ->and($nuevo->status)->toBe(ReconciliationItem::NOT_FOUND)
            ->and($day->status)->toBe(ReconciliationDay::REVIEW);
        expect(collect($this->getJson('/api/reconciliations')->assertOk()->json('pending'))->pluck('date')->all())->toContain('2026-12-10');
    });

    it('si el extracto ya subido lo tiene, queda conciliado y el día sigue «Completada»', function () use ($aprobar) {
        $day = diaCompleto244($this, '2026-12-10', [['00123456', 3600]]);
        $check = tarde244('2026-12-10');

        $aprobar($check)->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'conciliado'));
        expect($day->items()->where('receipt_check_id', $check->id)->value('status'))->toBe(ReconciliationItem::MATCHED)
            ->and($day->fresh()->status)->toBe(ReconciliationDay::COMPLETED);
    });

    it('si el día no existía, se crea con ese pago, pendiente', function () use ($aprobar) {
        $check = tarde244('2026-12-11');
        $aprobar($check)->assertOk();
        $day = ReconciliationDay::whereDate('date', '2026-12-11')->first();
        expect($day)->not->toBeNull()
            ->and($day->items()->count())->toBe(1)
            ->and($day->items()->value('status'))->toBe(ReconciliationItem::PENDING)
            ->and($day->status)->toBe(ReconciliationDay::PENDING);
    });

    it('uno subido hoy espera al comando de mañana: no crea el día de hoy', function () use ($aprobar) {
        $aprobar(tarde244('2026-12-14'))->assertOk()->assertJsonPath('message', 'Comprobante aprobado.');
        expect(ReconciliationDay::whereDate('date', '2026-12-14')->exists())->toBeFalse();
    });

    it('un pedido que solo paga en efectivo no cambia la conciliación', function () use ($aprobar) {
        $day = diaCompleto244($this, '2026-12-10');
        $check = tarde244('2026-12-10', 'fail', [['DOLARES_EFECTIVO', 10]], ['kind' => 'efectivo', 'currency' => 'USD']);
        // efectivo sin validar (regla 106): en un pedido solo en efectivo ya no se aprueba (no hace falta)
        $aprobar($check)->assertStatus(422)->assertJsonPath('message', 'Es un pedido solo en efectivo: su comprobante no necesita aprobación.');
        expect($check->fresh()->reviewed_at)->toBeNull()
            ->and($day->items()->count())->toBe(1)
            ->and($day->fresh()->status)->toBe(ReconciliationDay::COMPLETED);
    });

    it('efectivo aprobado en un pedido que también paga por pago móvil: entra el pago sin datos', function () use ($aprobar) {
        $day = diaCompleto244($this, '2026-12-10');
        $check = tarde244('2026-12-10', 'fail', [['DOLARES_EFECTIVO', 5], ['PAGOMOVIL', 5]], ['kind' => 'efectivo']);
        $aprobar($check)->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'conciliación del 10/12'));
        $sinDatos = $day->items()->where('payment_receipt_id', $check->payment_receipt_id)->first();
        expect($sinDatos)->not->toBeNull()
            ->and($sinDatos->receipt_check_id)->toBeNull()
            ->and($sinDatos->method)->toBe('pago_movil')
            ->and($sinDatos->amount)->toBeNull()
            ->and($sinDatos->match_note)->toBe('El comprobante no tiene datos leídos para buscarlo en el extracto.');
    });

    it('antes del primer día de conciliación no crea ningún día', function () use ($aprobar) {
        $aprobar(tarde244('2026-11-20'))->assertOk()->assertJsonPath('message', 'Comprobante aprobado.');
        expect(ReconciliationDay::whereDate('date', '2026-11-20')->exists())->toBeFalse();
    });
});

describe('releer un comprobante de un día pasado (dinero-8)', function () {
    it('al terminar la lectura, su pago entra a la conciliación de ese día', function () {
        $check = tarde244('2026-12-12', 'error', [['PAGOMOVIL', 10]], ['kind' => null, 'amount' => null, 'reference' => null, 'extracted' => null]);
        $reader = Mockery::mock(ReceiptReader::class);
        $reader->shouldReceive('read')->once()->andReturn(['data' => CB::leido(['monto' => 3600, 'referencia' => '00123456', 'fecha' => '2026-12-12']),
            'model' => 'gpt-6-luna', 'input_tokens' => 10, 'output_tokens' => 5]);

        (new AnalyzePaymentReceipt($check->payment_receipt_id))->handle($reader, app(ReceiptChecker::class));

        expect($check->fresh()->status)->toBe(ReceiptCheck::OK);
        $day = ReconciliationDay::whereDate('date', '2026-12-12')->first();
        expect($day)->not->toBeNull()
            ->and($day->items()->where('receipt_check_id', $check->id)->exists())->toBeTrue();
    });

    it('si la lectura falla del todo, el pago entra sin datos', function () {
        $check = tarde244('2026-12-12', 'pending', [['PAGOMOVIL', 10]], ['kind' => null, 'amount' => null, 'reference' => null, 'extracted' => null]);
        (new AnalyzePaymentReceipt($check->payment_receipt_id))->failed(new RuntimeException('OpenAI no contestó'));
        expect($check->fresh()->status)->toBe(ReceiptCheck::ERROR);
        $day = ReconciliationDay::whereDate('date', '2026-12-12')->first();
        expect($day?->items()->where('payment_receipt_id', $check->payment_receipt_id)->whereNull('receipt_check_id')->exists())->toBeTrue();
    });
});

/** La lectura de mentira de un comprobante que sale bien: Bs 3.600, ref. 00123456, del $dia. */
function lecturaBien244(string $dia): ReceiptReader
{
    $reader = Mockery::mock(ReceiptReader::class);
    $reader->shouldReceive('read')->once()->andReturn(['data' => CB::leido(['monto' => 3600, 'referencia' => '00123456', 'fecha' => $dia]),
        'model' => 'gpt-6-luna', 'input_tokens' => 10, 'output_tokens' => 5]);

    return $reader;
}

// Revisión de la .244: cada pago queda una sola vez en el día aunque su comprobante cambie de estado después de buscarlo. Si
// no, el mismo pago sale conciliado y además «Pago no encontrado», el día vuelve a «Requiere revisión» y la caja lo cuenta.
describe('el mismo pago no queda dos veces en el día (revisión)', function () {
    it('«Revisar otra vez» de uno ya conciliado: mientras se lee y si la lectura falla, el día sigue «Completada» con una sola fila', function () {
        $day = diaCompleto244($this, '2026-12-10', [['00123456', 3600]]);
        $check = tarde244('2026-12-10', 'ok');
        app(DayBuilder::class)->build(Carbon::parse('2026-12-10'));
        expect($day->items()->where('receipt_check_id', $check->id)->value('status'))->toBe(ReconciliationItem::MATCHED)
            ->and($day->fresh()->status)->toBe(ReconciliationDay::COMPLETED);

        // «Revisar otra vez» (el Admin o el Gerente, en cualquier estado): «Revisando»; alguien abre el día mientras tanto
        DB::table('receipt_checks')->where('id', $check->id)->update(['status' => ReceiptCheck::PENDING]);
        app(DayBuilder::class)->build(Carbon::parse('2026-12-10'));
        expect($day->items()->where('payment_receipt_id', $check->payment_receipt_id)->count())->toBe(1);

        // OpenAI no contesta en los 3 intentos: «Sin revisar»
        (new AnalyzePaymentReceipt($check->payment_receipt_id))->failed(new RuntimeException('OpenAI no contestó'));
        expect($check->fresh()->status)->toBe(ReceiptCheck::ERROR)
            ->and($day->items()->where('payment_receipt_id', $check->payment_receipt_id)->count())->toBe(1)
            ->and($day->items()->count())->toBe(2)
            ->and($day->fresh()->status)->toBe(ReconciliationDay::COMPLETED);

        // Después la lectura sale bien: igual, una sola fila
        (new AnalyzePaymentReceipt($check->payment_receipt_id))->handle(lecturaBien244('2026-12-10'), app(ReceiptChecker::class));
        expect($check->fresh()->status)->toBe(ReceiptCheck::OK)
            ->and($day->items()->where('payment_receipt_id', $check->payment_receipt_id)->pluck('status')->all())->toBe([ReconciliationItem::MATCHED])
            ->and($day->fresh()->status)->toBe(ReconciliationDay::COMPLETED);
    });

    it('uno que se buscó sin datos (no encontrado): al leerlo bien, su pago queda una vez, con los datos, y se concilia', function () {
        $day = diaCompleto244($this, '2026-12-10', [['00123456', 3600]]);
        $check = tarde244('2026-12-10', 'error', [['PAGOMOVIL', 10]], ['kind' => null, 'amount' => null, 'reference' => null, 'extracted' => null]);
        app(DayBuilder::class)->build(Carbon::parse('2026-12-10'));
        $sinDatos = $day->items()->where('payment_receipt_id', $check->payment_receipt_id)->first();
        expect($sinDatos->receipt_check_id)->toBeNull()
            ->and($sinDatos->status)->toBe(ReconciliationItem::NOT_FOUND)
            ->and($day->fresh()->status)->toBe(ReconciliationDay::REVIEW);

        (new AnalyzePaymentReceipt($check->payment_receipt_id))->handle(lecturaBien244('2026-12-10'), app(ReceiptChecker::class));

        $rows = $day->items()->where('payment_receipt_id', $check->payment_receipt_id)->get();
        expect($check->fresh()->status)->toBe(ReceiptCheck::OK)
            ->and($rows)->toHaveCount(1)
            ->and($rows[0]->receipt_check_id)->toBe($check->id)
            ->and($rows[0]->status)->toBe(ReconciliationItem::MATCHED)
            ->and($day->fresh()->status)->toBe(ReconciliationDay::COMPLETED);
    });

    it('si administración ya resolvió a mano el pago sin datos, leerlo bien después no lo suma otra vez', function () {
        $day = diaCompleto244($this, '2026-12-10', [['00123456', 3600]]);
        $check = tarde244('2026-12-10', 'error', [['PAGOMOVIL', 10]], ['kind' => null, 'amount' => null, 'reference' => null, 'extracted' => null]);
        app(DayBuilder::class)->build(Carbon::parse('2026-12-10'));
        $day->items()->where('payment_receipt_id', $check->payment_receipt_id)->first()
            ->forceFill(['status' => ReconciliationItem::CONFIRMED])->save();

        (new AnalyzePaymentReceipt($check->payment_receipt_id))->handle(lecturaBien244('2026-12-10'), app(ReceiptChecker::class));

        $rows = $day->items()->where('payment_receipt_id', $check->payment_receipt_id)->get();
        expect($check->fresh()->status)->toBe(ReceiptCheck::OK)
            ->and($rows)->toHaveCount(1)
            ->and($rows[0]->receipt_check_id)->toBeNull()
            ->and($rows[0]->status)->toBe(ReconciliationItem::CONFIRMED)
            ->and($day->fresh()->status)->toBe(ReconciliationDay::COMPLETED);
    });
});

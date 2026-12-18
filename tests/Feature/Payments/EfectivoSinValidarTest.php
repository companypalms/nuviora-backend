<?php

use App\Models\Order;
use App\Models\ReceiptCheck;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase as CB;
use Tests\Support\PedidosBase;

// Efectivo sin validar, paso 1 (dueño, 17/12/2026: «solo los pedidos que sean en dólares en efectivo o en bolívares en efectivo,
// no me pida la validación del comprobante… sí debe pedir comprobante… nada de truquitos»; la ficha
// guias/trabajo/PLAN-EFECTIVO-SIN-VALIDAR.md, con sus respuestas de las 19:45: 2, 3 y 4 las recomendadas, los euros fuera).
// Cada truco de la ficha tiene aquí su prueba. En la base en memoria; OpenAI no se llama (las lecturas se guardan a mano) y los
// candados que esperan no esperan de verdad (Sleep::fake, con el reloj).

beforeEach(function () {
    Carbon::setTestNow('2026-12-17 10:00:00');
    CB::esquema();
    PedidosBase::fingir();
    CB::modo('enforce');
    Queue::fake();
    Sleep::fake(true, true);
    // las tasas del sistema (las que guarda «Tasa del dólar»): la Binance a Bs 400
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    DB::table('statuses')->insert(['id' => 90, 'description' => 'Activo']);
    foreach (['bcv_usd' => 300, 'bcv_eur' => 320, 'binance_usd' => 400] as $key => $value) {
        DB::table('currencies')->insert(['description' => $key, 'value' => $value, 'status_id' => 90, 'created_at' => now(), 'updated_at' => now()]);
    }
    Setting::set('rate_binance_usd', 400);
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->gerente = PedidosBase::rol('Gerente', 'Geri', 2);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->agencia = PedidosBase::rol('Agencia', 'Agencia Centro', 20);
    // «Guardar Pagos» como lo manda el panel
    $this->pagar = fn (Order $order, array $payments) => $this->putJson("/api/orders/{$order->id}/payment", ['payments' => $payments]);
});

afterEach(function () {
    Sleep::fake(false);
    Carbon::setTestNow();
});

/** Los pagos del pedido como «MÉTODO:monto», ordenados. */
function pagosEsv(Order $order): array
{
    return DB::table('order_payments')->where('order_id', $order->id)->orderBy('method')->get()
        ->map(fn ($p) => $p->method . ':' . number_format((float) $p->amount, 2, '.', ''))->all();
}

describe('el candado del pedido (trucos 3, 4, 5 y 21)', function () {
    beforeEach(function () {
        $this->order = CB::pedido('En ruta', ['agent_id' => 7]);
        $this->check = CB::revision($this->order, 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')]);
        // otra persona está guardando el pedido («Cambiar estado», «Guardar Pagos»…)
        $this->lock = Cache::lock("order-status:{$this->order->id}", 60);
        expect($this->lock->get())->toBeTrue();
    });

    it('«Guardar Pagos» espera y responde 409 sin tocar los pagos; con el candado libre, guarda', function () {
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($this->order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertStatus(409)
            ->assertJson(['message' => 'La orden se está actualizando. Intenta de nuevo en unos segundos.']);
        expect(pagosEsv($this->order))->toBe(['PAGOMOVIL:20.00']);

        $this->lock->release();
        ($this->pagar)($this->order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        expect(pagosEsv($this->order))->toBe(['DOLARES_EFECTIVO:20.00']);
    });

    it('borrar un comprobante espera y responde 409 sin borrarlo; con el candado libre, lo borra', function () {
        Sanctum::actingAs($this->admin);
        $url = "/api/orders/{$this->order->id}/payment-receipt/{$this->check->payment_receipt_id}";
        $this->deleteJson($url)->assertStatus(409);
        expect(DB::table('payment_receipts')->where('id', $this->check->payment_receipt_id)->exists())->toBeTrue();

        $this->lock->release();
        $this->deleteJson($url)->assertOk();
        expect(DB::table('payment_receipts')->where('id', $this->check->payment_receipt_id)->exists())->toBeFalse();
    });

    it('«Aprobar» espera y responde 409 sin escribir la aprobación; con el candado libre, aprueba', function () {
        Sanctum::actingAs($this->admin);
        $url = "/api/orders/{$this->order->id}/receipt-checks/{$this->check->id}/approve";
        $this->postJson($url)->assertStatus(409);
        expect($this->check->fresh()->reviewed_at)->toBeNull()
            ->and(DB::table('order_updates')->where('order_id', $this->order->id)->count())->toBe(0);

        $this->lock->release();
        $this->postJson($url)->assertOk();
        expect($this->check->fresh()->reviewed_at)->not->toBeNull();
    });
});

describe('«Guardar Pagos»: todo o nada, solo los 9 métodos y la tasa del sistema (trucos 7, 19 y 20)', function () {
    beforeEach(function () {
        $this->order = CB::pedido('En ruta', ['agent_id' => 7]);
        // una foto que alguien ya aprobó: no se tiene que perder por un guardado que falla
        $this->check = CB::revision($this->order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')],
            ['kind' => 'otro', 'reviewed_by' => 1, 'reviewed_at' => now()->subHour()]);
        Sanctum::actingAs($this->gigi);
    });

    it('un monto imposible en la segunda fila: 422 y no cambia nada (truco 20)', function () {
        ($this->pagar)($this->order, [['method' => 'PAGOMOVIL', 'amount' => 40], ['method' => 'DOLARES_EFECTIVO', 'amount' => 1000000000]])
            ->assertStatus(422)->assertJsonValidationErrors('payments.1.amount');

        expect(pagosEsv($this->order))->toBe(['PAGOMOVIL:20.00'])
            ->and($this->check->fresh()->reviewed_at)->not->toBeNull();
    });

    it('si algo falla a mitad del guardado, no queda nada a medias (la transacción)', function () {
        $this->mock(App\Services\Payments\ReceiptChecker::class, fn ($m) => $m->shouldReceive('evaluateOrder')->andThrow(new RuntimeException('la base falló')));

        ($this->pagar)($this->order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertStatus(500);
        expect(pagosEsv($this->order))->toBe(['PAGOMOVIL:20.00'])
            ->and((float) Order::find($this->order->id)->cash_received)->toBe(0.0)
            ->and($this->check->fresh()->reviewed_at)->not->toBeNull();
    });

    it('un método fuera de la lista o mal escrito: 422 y no cambia nada (truco 7)', function (string $method) {
        ($this->pagar)($this->order, [['method' => $method, 'amount' => 20]])->assertStatus(422)->assertJsonValidationErrors('payments.0.method');
        expect(pagosEsv($this->order))->toBe(['PAGOMOVIL:20.00']);
    })->with(['EFECTIVO_USD', 'dolares_efectivo', 'BOLIVARES_PAGOMOVIL', '']);

    it('los 9 métodos del panel se guardan', function () {
        $all = ['DOLARES_EFECTIVO', 'BOLIVARES_EFECTIVO', 'EUROS_EFECTIVO', 'PAGOMOVIL', 'TRANSFERENCIA_BANCARIA_BOLIVARES', 'ZINLI', 'ZELLE', 'BINANCE', 'PAYPAL'];
        ($this->pagar)($this->order, array_map(fn ($m) => ['method' => $m, 'amount' => 1], $all))->assertOk();
        expect(DB::table('order_payments')->where('order_id', $this->order->id)->pluck('method')->sort()->values()->all())->toBe(collect($all)->sort()->values()->all());
    });

    it('la tasa de un pago en bolívares es siempre la Binance del sistema, mande la que mande (truco 19)', function () {
        ($this->pagar)($this->order, [['method' => 'PAGOMOVIL', 'amount' => 15, 'rate' => 1], ['method' => 'BOLIVARES_EFECTIVO', 'amount' => 3, 'rate' => 999],
            ['method' => 'TRANSFERENCIA_BANCARIA_BOLIVARES', 'amount' => 1], ['method' => 'ZELLE', 'amount' => 1, 'rate' => 5]])->assertOk();

        expect(DB::table('order_payments')->where('order_id', $this->order->id)->orderBy('method')->pluck('rate', 'method')->map(fn ($r) => $r === null ? null : (float) $r)->all())
            ->toBe(['BOLIVARES_EFECTIVO' => 400.0, 'PAGOMOVIL' => 400.0, 'TRANSFERENCIA_BANCARIA_BOLIVARES' => 400.0, 'ZELLE' => null]);
    });

    it('un pago móvil de $40 guardado con tasa 1 y un capture de Bs 40: «Entregado» no pasa (truco 19)', function () {
        $order = CB::pedido('En ruta', ['agent_id' => 7, 'current_total_price' => 40]);
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 40, 'rate' => 1]])->assertOk();
        $check = CB::revision($order, 'pending');
        app(App\Services\Payments\ReceiptChecker::class)->record($check, ['data' => CB::leido(['monto' => 40])]);

        expect($check->fresh()->status)->toBe(ReceiptCheck::FAIL);
        Sanctum::actingAs($this->admin);
        $r = $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado'])->assertStatus(422);
        expect($r->json('receipt_check_block'))->toBeTrue()
            ->and($r->json('message'))->toContain('Monto insuficiente');
    });
});

describe('un cambio de pagos quita las aprobaciones y lo deja escrito (pregunta 3; trucos 1 y 10)', function () {
    beforeEach(function () {
        // un pedido de $20 en dólares en efectivo con una foto que no es de billetes, aprobada a mano (como la dejaría la
        // versión de hoy, donde todavía se podía aprobar en un pedido solo en efectivo)
        $this->order = CB::pedido('En ruta', ['agent_id' => 7], 'DOLARES_EFECTIVO');
        $this->check = CB::revision($this->order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')],
            ['kind' => 'otro', 'reviewed_by' => 1, 'reviewed_at' => Carbon::parse('2026-12-17 09:00:00')]);
        Sanctum::actingAs($this->gigi);
    });

    it('el truco del dueño: la foto aprobada mientras decía efectivo ya no sirve al pasar a pago móvil (truco 1)', function () {
        ($this->pagar)($this->order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();

        expect($this->check->fresh()->reviewed_at)->toBeNull()
            ->and(app(App\Services\Payments\ApprovalQueues::class)->receipts()->pluck('id')->all())->toBe([$this->check->id]);
        Sanctum::actingAs($this->admin);
        $r = $this->putJson("/api/orders/{$this->order->id}/status", ['status' => 'Entregado'])->assertStatus(422);
        expect($r->json('receipt_check_block'))->toBeTrue()
            ->and($r->json('message'))->toContain('No se puede entregar');

        // queda escrito: qué cambió, quién, y a quién se le quitó la aprobación
        $log = DB::table('order_activity_logs')->where('order_id', $this->order->id)->where('action', 'receipt_approval_removed')->first();
        expect(json_decode($log->properties, true))->toMatchArray(['check_id' => $this->check->id, 'reviewed_by' => 1, 'reviewed_at' => '2026-12-17 09:00:00'])
            ->and((int) $log->user_id)->toBe(7);
        $notes = DB::table('order_updates')->where('order_id', $this->order->id)->orderBy('id')->get();
        expect($notes->pluck('message')->all())->toBe([
            'Cambió los pagos — antes: Dólares efectivo $20,00 · ahora: Pago móvil $20,00.',
            'Se quitó la aprobación de 1 comprobante porque cambiaron los pagos («captura.jpg», aprobado por Dueño el 17/12/2026 09:00). Si sigue bien, hay que aprobarlo otra vez.',
        ])->and($notes->pluck('user_id')->map(fn ($u) => (int) $u)->unique()->all())->toBe([7]);
    });

    it('cambiar solo el monto también la quita; volver a guardar los mismos pagos no quita nada ni escribe nada', function () {
        ($this->pagar)($this->order, [['method' => 'DOLARES_EFECTIVO', 'amount' => '20.00']])->assertOk();
        expect($this->check->fresh()->reviewed_at)->not->toBeNull()
            ->and(DB::table('order_updates')->where('order_id', $this->order->id)->count())->toBe(0)
            ->and(DB::table('order_activity_logs')->where('order_id', $this->order->id)->where('action', 'payments_changed')->count())->toBe(0);

        ($this->pagar)($this->order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 15]])->assertOk();
        expect($this->check->fresh()->reviewed_at)->toBeNull()
            ->and(DB::table('order_updates')->where('order_id', $this->order->id)->orderBy('id')->value('message'))
            ->toBe('Cambió los pagos — antes: Dólares efectivo $20,00 · ahora: Dólares efectivo $15,00.')
            ->and(DB::table('order_activity_logs')->where('order_id', $this->order->id)->where('action', 'payments_changed')->value('properties'))
            ->toBe(json_encode(['before' => ['DOLARES_EFECTIVO:20.00'], 'after' => ['DOLARES_EFECTIVO:15.00']]));
    });

    it('el Admin cambia los pagos de un pedido entregado: queda «antes/ahora» con su nombre (truco 10)', function () {
        $done = CB::pedido('Entregado', ['agent_id' => 7], 'DOLARES_EFECTIVO');
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($done, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertForbidden();
        Sanctum::actingAs($this->admin);
        ($this->pagar)($done, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20], ['method' => 'ZELLE', 'amount' => 5]])->assertOk();

        $note = DB::table('order_updates')->where('order_id', $done->id)->first();
        expect($note->message)->toBe('Cambió los pagos — antes: Dólares efectivo $20,00 · ahora: Dólares efectivo $20,00 + Zelle $5,00.')
            ->and((int) $note->user_id)->toBe(1);
    });
});

describe('«Entregado» vuelve a comparar antes de decidir (truco 22)', function () {
    it('una revisión «Verificado» que quedó calculada con los pagos de antes se recalcula y frena', function () {
        // pago móvil de $20 a Bs 40 (Bs 800) y un capture de Bs 800: «Verificado»
        $order = CB::pedido('En ruta', ['agent_id' => 7]);
        $check = CB::revision($order, 'pending');
        app(App\Services\Payments\ReceiptChecker::class)->record($check, ['data' => CB::leido(['monto' => 800])]);
        expect($check->fresh()->status)->toBe(ReceiptCheck::OK);
        // en el mismo segundo, el pago pasa a $40 (Bs 1.600) y la lectura de la IA deja guardado lo que calculó con los $20
        DB::table('order_payments')->where('order_id', $order->id)->update(['amount' => 40]);

        Sanctum::actingAs($this->admin);
        $r = $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado'])->assertStatus(422);
        expect($r->json('receipt_check_block'))->toBeTrue()
            ->and($r->json('message'))->toContain('Monto insuficiente')
            ->and($check->fresh()->status)->toBe(ReceiptCheck::FAIL);
    });

    it('un comprobante en «Revisar otra vez» sigue «Revisando» y frena: no le pone el resultado de su lectura vieja', function () {
        $order = CB::pedido('En ruta', ['agent_id' => 7]);
        $check = CB::revision($order, 'pending');
        app(App\Services\Payments\ReceiptChecker::class)->record($check, ['data' => CB::leido(['monto' => 800])]);
        Carbon::setTestNow(now()->addMinutes(10));
        expect(App\Jobs\AnalyzePaymentReceipt::requeue($check->fresh()))->toBeTrue();

        Sanctum::actingAs($this->admin);
        $r = $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado'])->assertStatus(422);
        expect($r->json('message'))->toContain('se está revisando')
            ->and($check->fresh()->status)->toBe(ReceiptCheck::PENDING);
    });
});

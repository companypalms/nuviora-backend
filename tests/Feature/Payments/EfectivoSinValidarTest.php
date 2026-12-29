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
// guias/trabajo/PLAN-EFECTIVO-SIN-VALIDAR.md, con sus respuestas de las 19:45: 2, 3 y 4 las recomendadas). 23/12/2026: los euros de un pedido con agencia, también.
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

    it('quien no puede guardar pagos ni borrar la foto recibe el «no» sin tomar el candado (no hace esperar a los demás)', function () {
        // la agencia del pedido repitiendo «Guardar Pagos»: 403 enseguida, no 409 tras esperar el candado de otro
        DB::table('orders')->where('id', $this->order->id)->update(['agency_id' => 20]);
        Sanctum::actingAs($this->agencia);
        ($this->pagar)($this->order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertForbidden()
            ->assertJsonPath('message', 'Los pagos los anota la vendedora o administración.');
        // la vendedora con un «No cuadra» que solo borra el Admin
        Sanctum::actingAs($this->gigi);
        $this->deleteJson("/api/orders/{$this->order->id}/payment-receipt/{$this->check->payment_receipt_id}")->assertForbidden();
        // y en un pedido entregado, «Guardar Pagos» de la vendedora
        DB::table('orders')->where('id', $this->order->id)->update(['status_id' => PedidosBase::estado('Entregado')]);
        ($this->pagar)($this->order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertForbidden()
            ->assertJsonPath('message', 'No se puede modificar una orden entregada.');
        expect(pagosEsv($this->order))->toBe(['PAGOMOVIL:20.00'])
            ->and(DB::table('payment_receipts')->where('id', $this->check->payment_receipt_id)->exists())->toBeTrue()
            // el candado sigue siendo de quien lo tenía
            ->and(Cache::lock("order-status:{$this->order->id}", 60)->get())->toBeFalse();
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

    it('si la base deshace la transacción por su cuenta (un deadlock al darle la cuenta), no queda nada suelto', function () {
        // como un deadlock de MySQL dentro de PaymentAccounts::ensure, que se reporta y no frena: la base ya deshizo todo
        $this->mock(App\Services\Payments\PaymentAccounts::class, fn ($m) => $m->shouldReceive('ensure')->andReturnUsing(function () {
            DB::getPdo()->rollBack();

            return null;
        }));

        ($this->pagar)($this->order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertStatus(500);
        expect(pagosEsv($this->order))->toBe(['PAGOMOVIL:20.00'])
            ->and($this->check->fresh()->reviewed_at)->not->toBeNull()
            ->and(DB::table('order_activity_logs')->where('order_id', $this->order->id)->where('action', 'payments_changed')->exists())->toBeFalse();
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
            ->toBe(json_encode(['before' => ['DOLARES_EFECTIVO:20.00'], 'after' => ['DOLARES_EFECTIVO:15.00'], 'last_receipt_id' => $this->check->payment_receipt_id]));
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

    it('si «Revisar otra vez» falló («Sin revisar»), sigue frenando: no le pone el resultado de su lectura vieja', function () {
        // tenía una lectura buena («Verificado»); la segunda lectura falló: queda «Sin revisar», pero conserva la vieja
        $order = CB::pedido('En ruta', ['agent_id' => 7, 'agency_id' => 20]);
        $check = CB::revision($order, 'pending');
        app(App\Services\Payments\ReceiptChecker::class)->record($check, ['data' => CB::leido(['monto' => 800])]);
        expect($check->fresh()->status)->toBe(ReceiptCheck::OK);
        $check->fresh()->forceFill(['status' => ReceiptCheck::ERROR, 'error' => 'OpenAI no respondió'])->save();

        Sanctum::actingAs($this->agencia);
        $r = $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado'])->assertStatus(422);
        expect($r->json('message'))->toContain('no se pudo revisar')
            ->and($check->fresh()->status)->toBe(ReceiptCheck::ERROR);
        // aprobado por administración, ya no frena
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/orders/{$order->id}/receipt-checks/{$check->id}/approve")->assertOk();
        Sanctum::actingAs($this->agencia);
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado'])->assertOk();
    });
});

/** Un pedido «En ruta» de $20 de Gigi, de la agencia 20, con esos pagos (método => monto) guardados hace una hora. */
function efectivoEsv(array $payments, array $extra = []): Order
{
    $order = PedidosBase::pedidoEn('En ruta', $extra + ['agent_id' => 7, 'agency_id' => 20, 'current_total_price' => 20]);
    foreach ($payments as $method => $amount) {
        DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => $method, 'amount' => $amount,
            'rate' => in_array($method, ['BOLIVARES_EFECTIVO', 'PAGOMOVIL'], true) ? 400 : null, 'binance_usd_rate' => 400,
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    }

    return $order;
}

/** «Marcar entregado» con lo recibido y el vuelto (el «Resumen de Entrega»). */
function entregarEsv($test, Order $order)
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado', 'cash_received' => 20, 'change_covered_by' => 'agency']);
}

/** La IA termina de leer las fotos pendientes del pedido: billetes de esa moneda (null: no se ve cuál). */
function leerEsv(Order $order, ?string $currency, string $confianza = 'alta'): void
{
    foreach (ReceiptCheck::where('order_id', $order->id)->where('status', ReceiptCheck::PENDING)->get() as $check) {
        app(App\Services\Payments\ReceiptChecker::class)->record($check, ['data' => CB::leido(['tipo' => 'efectivo', 'monto' => null, 'moneda' => null,
            'efectivo_moneda' => $currency, 'confianza' => $confianza])]);
    }
}

/** Un pedido solo en efectivo con una foto ya leída, de esa moneda. */
function fotoLeidaEsv(array $payments, ?string $currency, string $confianza = 'alta', array $extra = []): array
{
    $order = efectivoEsv($payments, $extra);
    $check = CB::revision($order, 'pending', [], ['kind' => null]);
    leerEsv($order, $currency, $confianza);

    return [$order, $check->fresh()];
}

/** Las fotos dudosas de un pedido solo en efectivo, como las deja la revisión. */
function fotosEsv(): array
{
    $hace = fn (int $minutes) => ['created_at' => now()->subMinutes($minutes), 'updated_at' => now()->subMinutes($minutes)];

    return [
        'no cuadra: no es foto de billetes' => ['fail', [['level' => 'fail', 'code' => 'kind', 'text' => 'La imagen no parece un comprobante de pago ni una foto de billetes.']], ['kind' => 'otro']],
        'no se lee' => ['unreadable', [['level' => 'warning', 'code' => 'unreadable', 'text' => 'No se lee bien el comprobante.']], ['kind' => 'ilegible']],
        'billetes borrosos' => ['warning', [['level' => 'warning', 'code' => 'blurry', 'text' => 'La imagen no se ve del todo bien.']],
            ['kind' => 'efectivo', 'extracted' => json_encode(['confianza' => 'media'])]],
        'billetes de otra moneda' => ['warning', [['level' => 'warning', 'code' => 'cash', 'text' => 'Los billetes parecen ser bolívares en efectivo…']],
            ['kind' => 'efectivo', 'extracted' => json_encode(['confianza' => 'alta', 'efectivo_moneda' => 'EUR'])]],
        'sin revisar (la IA falló)' => ['error', [], ['kind' => null]],
        'revisando, atascada' => ['pending', [], ['kind' => null] + $hace(10)],
    ];
}

describe('regla 106: un pedido solo en dólares y/o bolívares en efectivo no te pide validar la foto', function () {
    it('no frena «Entregado», no entra en «Por aprobar» ni en «Tu día», y el freno y la cola dicen lo mismo', function (array $payments, string $status, array $issues, array $extra) {
        $order = efectivoEsv($payments);
        // la hora de la atascada, con el reloj de la prueba
        $extra = isset($extra['created_at']) ? ['created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10)] + $extra : $extra;
        $check = CB::revision($order, $status, $issues, $extra);

        expect(app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage($order->fresh()))->toBeNull()
            ->and(App\Services\Payments\ReceiptChecker::blocksDelivery(ReceiptCheck::with('order.status')->find($check->id)))->toBeFalse()
            ->and(app(App\Services\Payments\ApprovalQueues::class)->receipts()->pluck('id')->all())->toBe([])
            ->and(app(App\Services\Payments\ApprovalQueues::class)->counts())->toMatchArray(['receipts' => 0, 'receipts_blocking' => 0, 'receipts_notice' => 0]);

        Sanctum::actingAs($this->admin);
        entregarEsv($this, $order)->assertOk();
        expect(Order::find($order->id)->status_id)->toBe(PedidosBase::estado('Entregado'))
            // la revisión no se tocó: sigue diciendo lo que vio la IA (en gris en el pedido) y nadie la aprobó
            ->and($check->fresh()->status)->toBe($status)
            ->and($check->fresh()->reviewed_at)->toBeNull();
    })->with([
        'solo dólares' => [['DOLARES_EFECTIVO' => 20]],
        'solo bolívares' => [['BOLIVARES_EFECTIVO' => 20]],
        'dólares y bolívares' => [['DOLARES_EFECTIVO' => 10, 'BOLIVARES_EFECTIVO' => 10]],
    ])->with(fotosEsv());

    it('sin ninguna foto, «Entregado» sigue sin pasar (la foto sigue siendo obligatoria)', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        Sanctum::actingAs($this->admin);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['message' => 'No se puede marcar como entregado sin un comprobante de pago']);
    });

    it('no son solo efectivo y siguen como hoy: euros sin agencia, mixto (pregunta 4), un método raro y sin pagos', function (array $payments, array $extra = []) {
        $order = efectivoEsv($payments, $extra);
        $check = CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);

        expect(App\Services\Payments\ReceiptChecker::cashOnly($order))->toBeFalse()
            ->and(App\Services\Payments\ReceiptChecker::blocksDelivery(ReceiptCheck::with('order.status')->find($check->id)))->toBeTrue()
            ->and(app(App\Services\Payments\ApprovalQueues::class)->receipts()->pluck('id')->all())->toBe([$check->id]);
        Sanctum::actingAs($this->admin);
        $r = entregarEsv($this, $order)->assertStatus(422);
        expect($r->json('receipt_check_block'))->toBeTrue();
    })->with([
        'solo euros, de un repartidor propio' => [['EUROS_EFECTIVO' => 20], ['agency_id' => null]],
        'dólares y euros, de un repartidor propio' => [['DOLARES_EFECTIVO' => 10, 'EUROS_EFECTIVO' => 10], ['agency_id' => null]],
        'euros y pago móvil, con agencia' => [['EUROS_EFECTIVO' => 10, 'PAGOMOVIL' => 10]],
        'mixto con pago móvil' => [['DOLARES_EFECTIVO' => 10, 'PAGOMOVIL' => 10]],
        'método raro' => [['EFECTIVO_USD' => 20]],
        'en minúsculas' => [['dolares_efectivo' => 20]],
        'sin pagos' => [[]],
    ]);

    it('la regla en PHP (cashOnly) y la de la consulta de la cola (whereNotCashOnly) dicen lo mismo', function (array $payments, bool $cashOnly, array $extra = []) {
        $order = efectivoEsv($payments, $extra);
        $notInQuery = App\Services\Payments\ReceiptChecker::whereNotCashOnly(Order::whereKey($order->id))->exists();

        expect(App\Services\Payments\ReceiptChecker::cashOnly($order))->toBe($cashOnly)
            ->and($notInQuery)->toBe(!$cashOnly);
    })->with([
        'solo dólares' => [['DOLARES_EFECTIVO' => 20], true],
        'solo bolívares' => [['BOLIVARES_EFECTIVO' => 20], true],
        'los dos' => [['DOLARES_EFECTIVO' => 10, 'BOLIVARES_EFECTIVO' => 10], true],
        'con euros, con agencia' => [['DOLARES_EFECTIVO' => 10, 'EUROS_EFECTIVO' => 10], true],
        'solo euros, con agencia' => [['EUROS_EFECTIVO' => 20], true],
        'con euros, sin agencia' => [['DOLARES_EFECTIVO' => 10, 'EUROS_EFECTIVO' => 10], false, ['agency_id' => null]],
        'solo euros, sin agencia' => [['EUROS_EFECTIVO' => 20], false, ['agency_id' => null]],
        'solo dólares, sin agencia' => [['DOLARES_EFECTIVO' => 20], true, ['agency_id' => null]],
        'euros con algo digital, con agencia' => [['EUROS_EFECTIVO' => 10, 'ZELLE' => 10], false],
        'euros en minúsculas, con agencia' => [['euros_efectivo' => 20], false],
        'con algo digital' => [['BOLIVARES_EFECTIVO' => 10, 'ZELLE' => 10], false],
        'solo digital' => [['PAGOMOVIL' => 20], false],
        'un método raro' => [['EFECTIVO_USD' => 20], false],
        'en minúsculas' => [['dolares_efectivo' => 20], false],
        'con un espacio' => [['DOLARES_EFECTIVO ' => 20], false],
        'sin pagos' => [[], false],
    ]);

    it('solo en euros, con agencia: no pasa por «Por aprobar», pide la foto nueva y se entrega; si se le quita la agencia, se valida', function () {
        $order = efectivoEsv(['EUROS_EFECTIVO' => 20]);
        Sanctum::actingAs($this->agencia);
        expect(entregarEsv($this, $order)->assertStatus(422)->json('receipt_check_block'))->toBeNull(); // sin foto

        $check = CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);
        $queue = fn () => app(App\Services\Payments\ApprovalQueues::class)->receipts()->pluck('id')->all();
        expect($queue())->toBe([]);
        DB::table('orders')->where('id', $order->id)->update(['agency_id' => null]);
        expect($queue())->toBe([$check->id]);
        DB::table('orders')->where('id', $order->id)->update(['agency_id' => 20]);

        entregarEsv($this, $order)->assertOk();
    });

    it('la nota «antes/ahora» dice los euros en euros', function () {
        expect(App\Services\Payments\ReceiptChecker::paymentsText([['method' => 'EUROS_EFECTIVO', 'amount' => 25], ['method' => 'DOLARES_EFECTIVO', 'amount' => 15]]))
            ->toBe('Euros efectivo €25,00 + Dólares efectivo $15,00');
    });

    it('el truco sin aprobación: efectivo con una foto cualquiera y después pago móvil: vuelve a frenar y a la cola (truco 2)', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        $check = CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);
        expect(app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage($order->fresh()))->toBeNull();

        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
        expect(app(App\Services\Payments\ApprovalQueues::class)->receipts()->pluck('id')->all())->toBe([$check->id]);
        Sanctum::actingAs($this->admin);
        $r = entregarEsv($this, $order)->assertStatus(422);
        expect($r->json('receipt_check_block'))->toBeTrue();

        // vuelve a efectivo: sale de la cola
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        expect(app(App\Services\Payments\ApprovalQueues::class)->receipts()->count())->toBe(0);
    });

    it('«Aprobar» en un pedido solo en efectivo: 422 sin escribir nada; pasado a pago móvil, sí se aprueba', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        $check = CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);
        Sanctum::actingAs($this->admin);
        $url = "/api/orders/{$order->id}/receipt-checks/{$check->id}/approve";

        $this->postJson($url)->assertStatus(422)->assertJson(['message' => 'Es un pedido solo en efectivo: su comprobante no necesita aprobación.']);
        expect($check->fresh()->reviewed_at)->toBeNull()
            ->and(DB::table('order_updates')->where('order_id', $order->id)->count())->toBe(0);
        expect($this->getJson("/api/orders/{$order->id}/receipt-checks")->assertOk()->json())
            ->toMatchArray(['cash_only' => true, 'delivery_block' => null]);

        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
        Sanctum::actingAs($this->admin);
        $this->postJson($url)->assertOk();
        expect($check->fresh()->reviewed_at)->not->toBeNull()
            ->and($this->getJson("/api/orders/{$order->id}/receipt-checks")->json('cash_only'))->toBeFalse();
    });

    it('en MySQL la cola compara exacto con CAST(… AS BINARY), no con «BINARY columna» (obsoleto); en SQLite, la columna', function () {
        // las pruebas corren en SQLite: esto revisa la consulta que se manda a MySQL, sin conectarse
        $sql = fn (string $connection) => App\Services\Payments\ReceiptChecker::whereNotCashOnly(Order::on($connection))->toSql();
        expect($sql('mysql'))->toContain('CAST(order_payments.method AS BINARY) NOT IN (?, ?)', 'CAST(order_payments.method AS BINARY) <> ?')->not->toContain('BINARY order_payments')
            ->and($sql(config('database.default')))->toContain('order_payments.method NOT IN (?, ?)')->not->toContain('BINARY');
    });

    it('«Entregado» no vuelve a comparar los comprobantes de un pedido solo en efectivo (ahí no decide nada)', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);
        $this->partialMock(App\Services\Payments\ReceiptChecker::class, fn ($m) => $m->shouldNotReceive('evaluateOrder'));
        Sanctum::actingAs($this->agencia);

        entregarEsv($this, $order)->assertOk();
    });

    it('borrar un «No cuadra» de un pedido solo en efectivo: solo el Admin, y no le dice a la agencia que pida aprobarlo', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        $check = CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);
        Sanctum::actingAs($this->agencia);
        $url = "/api/orders/{$order->id}/payment-receipt/{$check->payment_receipt_id}";
        $this->deleteJson($url)->assertForbidden()->assertJsonPath('message', 'Este comprobante no cuadra o es copia de otro pago: solo el Admin lo puede borrar. '
            . 'En un pedido solo en efectivo no hace falta aprobarlo: para entregar basta una foto nueva del cobro.');

        // pasado a pago móvil, sí: ahí la aprobación es el camino
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
        Sanctum::actingAs($this->agencia);
        $this->deleteJson($url)->assertForbidden()->assertJsonPath('message', 'Este comprobante no cuadra o es copia de otro pago: solo el Admin lo puede borrar. Si el pago está bien, pide que lo aprueben.');
        expect(DB::table('payment_receipts')->where('id', $check->payment_receipt_id)->exists())->toBeTrue();
    });

    it('la tasa rara del formulario sigue frenando aunque los pagos sean solo efectivo, hasta «Aprobar el pago» (truco 13)', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20], ['prepaid_at' => now()->subHours(2)]);
        DB::table('storefront_orders')->insert(['order_id' => $order->id, 'payment' => 'pago_movil', 'rate' => 300, 'system_rate' => 400, 'total_usd' => 20,
            'created_at' => now(), 'updated_at' => now()]);
        CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);

        expect(app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage($order->fresh()))->toStartWith('No se puede entregar todavía');
        Sanctum::actingAs($this->admin);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['receipt_check_block' => true]);
        $this->postJson("/api/orders/{$order->id}/prepaid-rate/approve")->assertOk();
        entregarEsv($this, $order)->assertOk();
    });

    it('lo que debe la agencia sale de los pagos anotados, no de la foto (truco 11)', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 15, 'BOLIVARES_EFECTIVO' => 5]);
        CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);
        Sanctum::actingAs($this->admin);
        entregarEsv($this, $order)->assertOk();

        $cash = App\Services\EarningsService::orderCash(Order::with('payments')->find($order->id), 400, 300);
        expect($cash['collected_usd'])->toBe(15.0)
            ->and($cash['collected_ves'])->toBe(2000.0);
    });

    it('«Revisar otra vez todos» y «La IA falló N veces hoy» no cuentan los de solo efectivo', function () {
        CB::revision(efectivoEsv(['DOLARES_EFECTIVO' => 20]), 'error', [], ['kind' => null]);
        $digital = CB::revision(efectivoEsv(['PAGOMOVIL' => 20]), 'error', [], ['kind' => null]);
        DB::table('ai_failures')->insert(['area' => 'comprobantes', 'place' => 'comprobante', 'message' => 'OpenAI no respondió', 'created_at' => now()]);

        expect(app(App\Services\Ai\AiHealth::class)->today()['receipts_unreviewed'])->toBe(1);
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/receipt-checks/retry-all')->assertOk()->assertJson(['count' => 1]);
        expect($digital->fresh()->status)->toBe(ReceiptCheck::PENDING);
    });
});

describe('regla 106: la foto del cobro en efectivo tiene que ser nueva (truco 23)', function () {
    it('pasado a efectivo con solo la foto de antes: 422; la del reenvío del formulario no cuenta; una nueva de la agencia, sí; guardar lo mismo no pide otra', function () {
        // un pedido que la vendedora pasó de pago móvil (con su capture) a dólares en efectivo
        $order = efectivoEsv(['PAGOMOVIL' => 20]);
        CB::revision($order, 'ok', [], ['created_at' => now()->subMinutes(50)]);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();

        Sanctum::actingAs($this->agencia);
        $msg = 'Sube una foto nueva del cobro en efectivo (la misma de antes no sirve): la que hay es de antes del último cambio de pagos.';
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['message' => $msg, 'cash_receipt_missing' => true]);

        // la foto que mandó el cliente al reenviar el formulario no es la del cobro
        Carbon::setTestNow(now()->addMinute());
        $resent = DB::table('payment_receipts')->insertGetId(['order_id' => $order->id, 'path' => 'payment_receipts/reenvio.jpg', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_activity_logs')->insert(['order_id' => $order->id, 'action' => 'storefront_changed', 'properties' => json_encode(['receipt_id' => $resent]),
            'created_at' => now(), 'updated_at' => now()]);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['message' => $msg]);

        // la agencia sube la suya
        $this->postJson("/api/orders/{$order->id}/payment-receipt", ['payment_receipt' => CB::foto('cobro')])->assertOk();
        // la vendedora vuelve a guardar los mismos pagos: no le pide otra foto a la agencia
        Carbon::setTestNow(now()->addMinute());
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        Sanctum::actingAs($this->agencia);
        leerEsv($order, 'USD');
        entregarEsv($this, $order)->assertOk();
        expect(Order::find($order->id)->status_id)->toBe(PedidosBase::estado('Entregado'))
            // su foto tiene su revisión (si el pedido deja de ser solo en efectivo, se revisa al instante)
            ->and(DB::table('receipt_checks')->where('order_id', $order->id)->count())->toBe(2);
    });

    it('si la vendedora corrige los pagos después de la foto de la agencia, la agencia sube otra', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        CB::revision($order, 'ok', [], ['kind' => 'efectivo']);
        Carbon::setTestNow(now()->addMinute());
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'BOLIVARES_EFECTIVO', 'amount' => 20]])->assertOk();

        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['cash_receipt_missing' => true]);
        Carbon::setTestNow(now()->addMinute());
        $this->postJson("/api/orders/{$order->id}/payment-receipt", ['payment_receipt' => CB::foto('nueva')])->assertOk();
        leerEsv($order, 'VES');
        entregarEsv($this, $order)->assertOk();
    });

    it('el comprobante y su revisión nacen juntos: si la revisión no se puede crear, tampoco queda el comprobante', function () {
        // un comprobante sin revisión no exige «falta el comprobante de…»: un «Entregado» justo en medio se lo saltaba
        Schema::drop('receipt_checks'); // la revisión no se puede guardar (la base falla)
        $order = CB::pedido('En ruta', ['agent_id' => 7, 'agency_id' => 20]);
        $moto = PedidosBase::rol('Repartidor', 'Moto', 43);
        $suyo = CB::pedido('En ruta', ['agent_id' => 7, 'deliverer_id' => 43]);

        foreach ([[$this->agencia, $order], [$moto, $suyo]] as [$user, $pedido]) {
            Sanctum::actingAs($user);
            $this->postJson("/api/orders/{$pedido->id}/payment-receipt", ['payment_receipt' => CB::foto('capture')])->assertStatus(500);
            expect(DB::table('payment_receipts')->where('order_id', $pedido->id)->count())->toBe(0);
        }
    });

    it('volver a subir la misma foto de antes del cambio de pagos: 422 que lo dice (no «ya estaba»); una foto distinta, sí', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        Sanctum::actingAs($this->agencia);
        $url = "/api/orders/{$order->id}/payment-receipt";
        $this->postJson($url, ['payment_receipt' => CB::foto('cobro')])->assertOk();
        // la vendedora corrige el monto después de la foto
        Carbon::setTestNow(now()->addMinute());
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 25]])->assertOk();

        // la agencia vuelve a subir la misma foto (desde la galería o la app que reintenta)
        Sanctum::actingAs($this->agencia);
        $this->postJson($url, ['payment_receipt' => CB::foto('cobro')])->assertStatus(422)->assertJson(['cash_receipt_missing' => true,
            'message' => 'Esa foto ya estaba en este pedido y es de antes del último cambio de pagos: toma una foto nueva del cobro.']);
        expect(DB::table('payment_receipts')->where('order_id', $order->id)->count())->toBe(1);

        $this->postJson($url, ['payment_receipt' => CB::foto('cobro de nuevo')])->assertOk();
        // ya hay una nueva: repetirla responde «ya estaba», como siempre
        $this->postJson($url, ['payment_receipt' => CB::foto('cobro de nuevo')])->assertOk()->assertJson(['repeated' => 1]);
        leerEsv($order, 'USD');
        entregarEsv($this, $order)->assertOk();
    });

    it('una foto subida en el mismo segundo, pero antes del cambio de pagos, no es nueva (con nota y sin ella)', function () {
        // con la nota «antes/ahora»: la foto es de las 10:00:00 y el cambio también, después
        $order = efectivoEsv(['PAGOMOVIL' => 20]);
        CB::revision($order, 'ok', [], ['created_at' => now()]);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['cash_receipt_missing' => true]);

        // sin la nota (pagos guardados antes de esta versión): la foto del mismo segundo en que se guardaron los pagos
        $viejo = PedidosBase::pedidoEn('En ruta', ['agent_id' => 7, 'agency_id' => 20, 'current_total_price' => 20]);
        DB::table('order_payments')->insert(['order_id' => $viejo->id, 'method' => 'DOLARES_EFECTIVO', 'amount' => 20, 'created_at' => now(), 'updated_at' => now()]);
        CB::revision($viejo, 'ok', [], ['kind' => 'efectivo', 'created_at' => now()]);
        entregarEsv($this, $viejo)->assertStatus(422)->assertJson(['cash_receipt_missing' => true]);
    });

    it('pagos guardados antes de esta versión: volver a guardar los mismos no deja «vieja» la foto que ya subió la agencia', function () {
        // pagos de hace una hora, sin ninguna nota «antes/ahora»; la agencia subió la foto del cobro hace media hora
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        CB::revision($order, 'ok', [], ['kind' => 'efectivo', 'created_at' => now()->subMinutes(30)]);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();

        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertOk();
        expect(DB::table('order_activity_logs')->where('order_id', $order->id)->where('action', 'payments_changed')->exists())->toBeFalse()
            ->and((string) DB::table('order_payments')->where('order_id', $order->id)->value('created_at'))->toBe('2026-12-17 09:00:00');
    });
});

describe('quién anota los pagos (pregunta 2)', function () {
    it('la Agencia y un rol que no está en la lista: 403 y los pagos no cambian', function () {
        $order = CB::pedido('En ruta', ['agent_id' => 7, 'agency_id' => 20], 'DOLARES_EFECTIVO');
        $otro = PedidosBase::rol('Shopify', 'Integración', 40);

        foreach ([$this->agencia, $otro] as $user) {
            Sanctum::actingAs($user);
            ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 5]])->assertForbidden()
                ->assertJsonPath('message', 'Los pagos los anota la vendedora o administración.');
        }
        expect(pagosEsv($order))->toBe(['DOLARES_EFECTIVO:20.00']);
    });

    it('la vendedora, el Gerente, el Master y el Admin sí', function () {
        $order = CB::pedido('En ruta', ['agent_id' => 7, 'agency_id' => 20], 'DOLARES_EFECTIVO');
        $master = PedidosBase::rol('Master', 'Master', 41);

        foreach ([[$this->gigi, 21], [$this->gerente, 22], [$master, 23], [$this->admin, 24]] as [$user, $amount]) {
            Sanctum::actingAs($user);
            ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => $amount]])->assertOk();
            expect(pagosEsv($order))->toBe(["DOLARES_EFECTIVO:{$amount}.00"]);
        }
    });
});

describe('lo de siempre sigue funcionando', function () {
    it('el repartidor sube la foto de los billetes y entrega un pedido solo en efectivo con vuelto («Resumen de Entrega»)', function () {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 30], ['current_total_price' => 20]);
        $moto = PedidosBase::rol('Repartidor', 'Moto', 42);
        Schema::create('deliverer_cost_settings', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id'), $t->string('mode', 10)->default('fixed'),
            $t->decimal('fixed_amount', 10, 2)->nullable(), $t->unsignedBigInteger('warehouse_id')->nullable(), $t->unsignedBigInteger('updated_by')->nullable(), $t->timestamps()]);
        Schema::create('financial_audit_logs', fn ($t) => [$t->id(), $t->string('action', 40), $t->string('subject_type', 40), $t->unsignedBigInteger('subject_id')->nullable(),
            $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamp('created_at')->nullable()]);
        DB::table('orders')->where('id', $order->id)->update(['deliverer_id' => 42]);
        Sanctum::actingAs($moto);

        $this->postJson("/api/orders/{$order->id}/payment-receipt", ['payment_receipt' => CB::foto('billetes')])->assertOk();
        // su foto tiene su revisión (si no, cuando el pedido pasara a digital no se exigiría «falta el comprobante de…»)
        expect(DB::table('receipt_checks')->where('order_id', $order->id)->count())->toBe(1);
        // la foto no es de billetes y nadie la aprueba: igual entrega
        DB::table('receipt_checks')->where('order_id', $order->id)->update(['status' => 'fail', 'kind' => 'otro']);
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado', 'cash_received' => 30, 'change_covered_by' => 'agency'])->assertOk();

        $fresh = Order::find($order->id);
        expect($fresh->status_id)->toBe(PedidosBase::estado('Entregado'))
            ->and((float) $fresh->cash_received)->toBe(30.0)
            ->and((float) $fresh->change_amount)->toBe(10.0)
            ->and((float) $fresh->change_amount_agency)->toBe(10.0);
    });
});

// Al día con la .278 (22/12/2026): la .269 le puso al pago por adelantado del formulario el teléfono desde donde pagó el cliente
// (order_payments.payer_phone). «Guardar Pagos» tiene que hacer las dos cosas a la vez, dentro de la misma transacción.
describe('el pago por adelantado del formulario (WEB-n) y «Guardar Pagos» (al día con la .278)', function () {
    beforeEach(function () {
        (require database_path('migrations/2026_12_21_100000_add_payer_phone_to_order_payments.php'))->up();
        $this->web = function (array $extra = []) {
            $order = efectivoEsv(['PAGOMOVIL' => 20], $extra + ['name' => 'WEB-1', 'prepaid_at' => now()->subHour()]);
            DB::table('order_payments')->where('order_id', $order->id)->update(['payer_phone' => '+584247654321']);
            DB::table('storefront_orders')->insert(['order_id' => $order->id, 'payment' => 'pago_movil', 'rate' => 400, 'system_rate' => 400, 'total_usd' => 20,
                'created_at' => now(), 'updated_at' => now()]);

            return $order;
        };
    });

    it('su comprobante se sigue validando: si no cuadra frena «Entregado» y está en «Por aprobar»; aprobado, se entrega', function (array $payments) {
        $order = ($this->web)();
        if ($payments) {
            Sanctum::actingAs($this->gigi);
            ($this->pagar)($order, $payments)->assertOk();
        }
        $check = CB::revision($order, 'fail', [CB::aviso('kind', 'La imagen no parece un comprobante de pago ni una foto de billetes.', 'fail')], ['kind' => 'otro']);

        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['receipt_check_block' => true]);
        expect(app(App\Services\Payments\ApprovalQueues::class)->receipts()->pluck('id')->all())->toBe([$check->id]);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/orders/{$order->id}/receipt-checks/{$check->id}/approve")->assertOk();
        expect(app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage($order->fresh()))->toBeNull();
    })->with([
        'como llegó del formulario' => [[]],
        'mixto' => [[['method' => 'PAGOMOVIL', 'amount' => 10], ['method' => 'DOLARES_EFECTIVO', 'amount' => 10]]],
        'en euros y pago móvil' => [[['method' => 'PAGOMOVIL', 'amount' => 10], ['method' => 'EUROS_EFECTIVO', 'amount' => 10]]],
    ]);

    it('pasado a dólares en efectivo: el teléfono se descarta, queda «antes/ahora» sin el número, y ni el capture del cliente ni su reenvío sirven para entregar', function () {
        $order = ($this->web)();
        $check = CB::revision($order, 'ok', [], ['reviewed_by' => 1, 'reviewed_at' => now()->subMinutes(30)]);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();

        expect(DB::table('order_payments')->where('order_id', $order->id)->whereNotNull('payer_phone')->count())->toBe(0)
            ->and($check->fresh()->reviewed_at)->toBeNull()
            ->and(DB::table('order_activity_logs')->where('order_id', $order->id)->pluck('action')->all())
            ->toContain('payer_phone_dropped', 'payments_changed', 'receipt_approval_removed')
            ->and(DB::table('order_activity_logs')->get()->toJson() . DB::table('order_updates')->get()->toJson())->not->toContain('4247654321');

        $resent = DB::table('payment_receipts')->insertGetId(['order_id' => $order->id, 'path' => 'payment_receipts/reenvio.jpg', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_activity_logs')->insert(['order_id' => $order->id, 'action' => 'storefront_changed', 'properties' => json_encode(['receipt_id' => $resent]),
            'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['cash_receipt_missing' => true]);
        $this->postJson("/api/orders/{$order->id}/payment-receipt", ['payment_receipt' => CB::foto('cobro')])->assertOk();
        leerEsv($order, 'USD');
        entregarEsv($this, $order)->assertOk();
    });

    it('cambiar el monto quita la aprobación y conserva el teléfono; guardar lo mismo no quita nada', function () {
        $order = ($this->web)();
        $check = CB::revision($order, 'ok', [], ['reviewed_by' => 1, 'reviewed_at' => now()->subMinutes(30)]);
        $phone = fn () => DB::table('order_payments')->where('order_id', $order->id)->where('method', 'PAGOMOVIL')->value('payer_phone');
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
        expect($phone())->toBe('+584247654321')->and($check->fresh()->reviewed_at)->not->toBeNull();

        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 5], ['method' => 'PAGOMOVIL', 'amount' => 15]])->assertOk();
        expect($phone())->toBe('+584247654321')->and($check->fresh()->reviewed_at)->toBeNull();
    });

    it('si el guardado falla a la mitad, el teléfono sigue en su pago y no queda escrito que se descartó', function () {
        $order = ($this->web)();
        $this->mock(App\Services\Payments\ReceiptChecker::class, fn ($m) => $m->shouldReceive('evaluateOrder')->andThrow(new RuntimeException('la base falló')));
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertStatus(500);

        expect(pagosEsv($order))->toBe(['PAGOMOVIL:20.00'])
            ->and(DB::table('order_payments')->where('order_id', $order->id)->value('payer_phone'))->toBe('+584247654321')
            ->and(DB::table('order_activity_logs')->where('order_id', $order->id)->where('action', 'payer_phone_dropped')->exists())->toBeFalse();
    });

    it('una encomienda «Ya pagó»: la del formulario no la pierde al guardar; la que cobró la vendedora, solo si ya no cubre el total', function () {
        $form = ($this->web)(['courier_shipment' => true]);
        $seller = efectivoEsv(['PAGOMOVIL' => 20], ['courier_shipment' => true, 'prepaid_at' => now()->subHour()]);
        $check = CB::revision($seller, 'ok', [], ['reviewed_by' => 1, 'reviewed_at' => now()->subMinutes(30)]);
        Sanctum::actingAs($this->gigi);

        foreach ([$form, $seller] as $order) {
            ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
            expect(Order::find($order->id)->prepaid_at)->not->toBeNull();
        }
        expect($check->fresh()->reviewed_at)->not->toBeNull();

        ($this->pagar)($form, [['method' => 'PAGOMOVIL', 'amount' => 12]])->assertOk();
        ($this->pagar)($seller, [['method' => 'PAGOMOVIL', 'amount' => 12]])->assertOk()->assertJsonPath('message', 'Pagos guardados. Ya no cubren el total: la encomienda dejó de estar «Ya pagó».');
        expect(Order::find($form->id)->prepaid_at)->not->toBeNull()
            ->and(Order::find($seller->id)->prepaid_at)->toBeNull()
            ->and($check->fresh()->reviewed_at)->toBeNull();
    });

    // Dueño, 23/12/2026: «Sí, quítala»
    $log = fn (Order $order) => DB::table('order_activity_logs')->where('order_id', $order->id)->where('action', 'like', 'form_prepaid%')->orderBy('id')->pluck('action')->all();

    it('a domicilio y pasado a efectivo: pierde «Ya pagó», se cobra al entregar y se lo dice a quien guardó', function (array $payments) use ($log) {
        $order = ($this->web)();
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, $payments)->assertOk()
            ->assertJsonPath('message', 'Pagos guardados. Se quitó «✅ Ya pagó»: ahora la agencia le cobra al cliente al entregar.');

        $fresh = Order::find($order->id);
        expect($fresh->prepaid_at)->toBeNull()
            ->and(App\Services\Storefront\PrepaidState::of($fresh))->toBeNull()
            ->and(App\Services\Orders\DeliveryCase::forOrder($fresh))->toMatchArray(['case' => 'domicilio_al_recibir', 'paid' => false, 'collect_on_delivery' => true])
            ->and($log($order))->toBe(['form_prepaid_removed']);
    })->with([
        'dólares' => [[['method' => 'DOLARES_EFECTIVO', 'amount' => 20]]],
        'bolívares' => [[['method' => 'BOLIVARES_EFECTIVO', 'amount' => 20]]],
        'euros' => [[['method' => 'EUROS_EFECTIVO', 'amount' => 20]]],
        'dólares y bolívares' => [[['method' => 'DOLARES_EFECTIVO', 'amount' => 15], ['method' => 'BOLIVARES_EFECTIVO', 'amount' => 5]]],
    ]);

    it('con una parte digital, otro método digital o el mismo pago, sigue «Ya pagó»; una encomienda también', function () use ($log) {
        Sanctum::actingAs($this->gigi);
        $order = ($this->web)();
        foreach ([[['method' => 'PAGOMOVIL', 'amount' => 20]], [['method' => 'ZELLE', 'amount' => 20]],
            [['method' => 'PAGOMOVIL', 'amount' => 15], ['method' => 'DOLARES_EFECTIVO', 'amount' => 5]],
            [['method' => 'PAGOMOVIL', 'amount' => 15], ['method' => 'EUROS_EFECTIVO', 'amount' => 5]]] as $payments) {
            ($this->pagar)($order, $payments)->assertOk();
            expect(Order::find($order->id)->prepaid_at)->not->toBeNull();
        }
        $courier = ($this->web)(['courier_shipment' => true]);
        ($this->pagar)($courier, [['method' => 'BINANCE', 'amount' => 20]])->assertOk();
        expect(Order::find($courier->id)->prepaid_at)->not->toBeNull()->and($log($order))->toBe([])->and($log($courier))->toBe([]);
    });

    it('un pedido que nunca fue pagado por adelantado no gana la marca al guardar pago móvil', function () use ($log) {
        $order = ($this->web)(['prepaid_at' => null]);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
        expect(Order::find($order->id)->prepaid_at)->toBeNull()->and($log($order))->toBe([]);
    });

    it('la marca falta solo mientras todo sea en billetes: con cualquier pago digital vuelve, con su hora de antes', function (array $back) use ($log) {
        $order = ($this->web)();
        $at = (string) Order::find($order->id)->prepaid_at;
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 10], ['method' => 'DOLARES_EFECTIVO', 'amount' => 10]])->assertOk();
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        ($this->pagar)($order, [['method' => 'BOLIVARES_EFECTIVO', 'amount' => 20]])->assertOk();
        expect(Order::find($order->id)->prepaid_at)->toBeNull();
        ($this->pagar)($order, $back)->assertOk()->assertJsonPath('message', 'Pagos guardados. El pedido quedó otra vez «✅ Ya pagó»: la agencia no cobra.');
        expect((string) Order::find($order->id)->prepaid_at)->toBe($at)->and($log($order))->toBe(['form_prepaid_removed', 'form_prepaid_restored']);
    })->with([
        'el pago original' => [[['method' => 'PAGOMOVIL', 'amount' => 20]]],
        'otro monto' => [[['method' => 'PAGOMOVIL', 'amount' => 12]]],
        'Zelle' => [[['method' => 'ZELLE', 'amount' => 20]]],
        'mixto' => [[['method' => 'PAGOMOVIL', 'amount' => 10], ['method' => 'DOLARES_EFECTIVO', 'amount' => 10]]],
    ]);

    it('la tasa rara no se salta pasando por efectivo: al volver a un pago digital, la sigue aprobando solo el Admin', function (string $mode, string $method) {
        CB::modo($mode);
        $order = ($this->web)();
        DB::table('storefront_orders')->where('order_id', $order->id)->update(['rate' => 300]);
        $check = CB::revision($order, 'ok', []);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        expect(App\Services\Storefront\PrepaidState::deliveryHold(Order::find($order->id)))->toBeNull(); // en efectivo no hay pago que aprobar
        ($this->pagar)($order, [['method' => $method, 'amount' => 20]])->assertOk()
            ->assertJsonPath('message', 'Pagos guardados. El pedido quedó otra vez «✅ Ya pagó»: la agencia no cobra. Ojo: su comprobante tenía algo por revisar. Si el cliente todavía no pagó, déjalo en efectivo.');

        entregarEsv($this, $order)->assertStatus(422);
        Sanctum::actingAs($this->gerente);
        $this->postJson("/api/orders/{$order->id}/receipt-checks/{$check->id}/approve")->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/orders/{$order->id}/prepaid-rate/approve")->assertOk();
    })->with(['observe', 'enforce'])->with(['PAGOMOVIL', 'ZELLE']);

    it('una encomienda web en efectivo que pasa a domicilio pierde «Ya pagó»; en pago móvil, no', function () {
        Sanctum::actingAs($this->gigi);
        foreach (['DOLARES_EFECTIVO' => true, 'PAGOMOVIL' => false] as $method => $loses) {
            $order = ($this->web)(['courier_shipment' => true]);
            // una de antes del 23/12/2026: hoy «Guardar Pagos» ya no deja efectivo en una encomienda
            DB::table('order_payments')->where('order_id', $order->id)->update(['method' => $method]);
            expect(Order::find($order->id)->prepaid_at)->not->toBeNull();
            $res = $this->putJson("/api/orders/{$order->id}/courier", ['courier_shipment' => false])->assertOk();
            expect(Order::find($order->id)->prepaid_at === null)->toBe($loses)
                ->and($res->json('message'))->toBe('Ya no es envío por encomienda.' . ($loses ? ' Se quitó «✅ Ya pagó»: ahora la agencia le cobra al cliente al entregar.' : ''));
        }
    });

    it('el tablero de la agencia se entera al momento solo cuando cambia la marca', function () {
        $order = ($this->web)();
        Sanctum::actingAs($this->gigi);
        Illuminate\Support\Facades\Event::fake([App\Events\OrderUpdated::class]);
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
        Illuminate\Support\Facades\Event::assertNotDispatched(App\Events\OrderUpdated::class);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        Illuminate\Support\Facades\Event::assertDispatched(App\Events\OrderUpdated::class, fn ($e) => $e->order->id === $order->id && $e->order->prepaid_at === null
            && $e->order->payments->pluck('method')->all() === ['DOLARES_EFECTIVO'] && !str_contains(json_encode($e->broadcastWith()), 'payer_phone'));
    });

    it('si el guardado falla a la mitad, sigue «Ya pagó»', function () use ($log) {
        $order = ($this->web)();
        $this->partialMock(App\Services\Payments\ReceiptChecker::class, fn ($m) => $m->shouldReceive('evaluateOrder')->andThrow(new RuntimeException('la base falló')));
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertStatus(500);
        expect(Order::find($order->id)->prepaid_at)->not->toBeNull()->and($log($order))->toBe([]);
    });
});

// Dueño, 23/12/2026: «Una encomienda no debería poder ser pagada en efectivo. Solamente se puede pagar con dinero digital, ya sea
// Binance, pago móvil, transferencia… Zelle no lo tenemos activo ahorita, así que no lo tomes en cuenta, Zinli, etc.»
describe('una encomienda se paga solo con dinero digital', function () {
    $datos = ['courier_shipment' => true, 'courier_recipient_name' => 'María Prueba', 'courier_recipient_id_number' => 'V-12345678', 'courier_recipient_phone' => '04241234567'];

    it('«Guardar Pagos» no acepta efectivo ni Zelle, solo ni mezclado, tampoco del Admin, y no toca los pagos que tenía', function (array $payments, string $bad) {
        $order = efectivoEsv(['PAGOMOVIL' => 20], ['courier_shipment' => true, 'prepaid_at' => now()->subHour()]);
        foreach ([$this->gigi, $this->admin] as $user) {
            Sanctum::actingAs($user);
            ($this->pagar)($order, $payments)->assertStatus(422)->assertJsonPath('message',
                "Una encomienda se paga antes de salir y solo con dinero digital: pago móvil, transferencia, Binance, Zinli o PayPal. No acepta: {$bad}.");
        }
        expect(pagosEsv($order))->toBe(['PAGOMOVIL:20.00'])->and(Order::find($order->id)->prepaid_at)->not->toBeNull()
            ->and(DB::table('order_updates')->where('order_id', $order->id)->count())->toBe(0);
    })->with([
        'dólares' => [[['method' => 'DOLARES_EFECTIVO', 'amount' => 20]], 'Dólares efectivo'],
        'bolívares' => [[['method' => 'BOLIVARES_EFECTIVO', 'amount' => 20]], 'Bolívares efectivo'],
        'euros' => [[['method' => 'EUROS_EFECTIVO', 'amount' => 20]], 'Euros efectivo'],
        'Zelle' => [[['method' => 'ZELLE', 'amount' => 20]], 'Zelle'],
        'mezclado' => [[['method' => 'PAGOMOVIL', 'amount' => 15], ['method' => 'DOLARES_EFECTIVO', 'amount' => 5]], 'Dólares efectivo'],
    ]);

    it('sí acepta los digitales activos', function (string $method) {
        $order = efectivoEsv(['PAGOMOVIL' => 20], ['courier_shipment' => true, 'payment_receipt' => 'payment_receipts/a.jpg']);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => $method, 'amount' => 20]])->assertOk();
        expect(Order::find($order->id)->prepaid_at)->not->toBeNull();
    })->with(['PAGOMOVIL', 'TRANSFERENCIA_BANCARIA_BOLIVARES', 'BINANCE', 'ZINLI', 'PAYPAL']);

    it('un pedido con efectivo no pasa a encomienda hasta corregir los pagos; sin pagos, sí', function () use ($datos) {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20]);
        Sanctum::actingAs($this->gigi);
        $this->putJson("/api/orders/{$order->id}/courier", $datos)->assertStatus(422)->assertJsonPath('message',
            'Este pedido tiene pagos que una encomienda no acepta (Dólares efectivo). Una encomienda se paga antes de salir y solo con dinero digital: primero corrige los pagos y después márcala.');
        expect((bool) Order::find($order->id)->courier_shipment)->toBeFalse();
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
        // el pago pudo ser «al recibir»: no queda «Ya pagó» sola, pero se le dice qué hacer; «Guardar Pagos» la pone
        $this->putJson("/api/orders/{$order->id}/courier", $datos)->assertOk()->assertJsonPath('message',
            'Datos de la encomienda guardados. Todavía no está «Ya pagó»: si el cliente ya te pagó, sube el comprobante del pago para que la agencia no le cobre.');
        expect((bool) Order::find($order->id)->courier_shipment)->toBeTrue()->and(Order::find($order->id)->prepaid_at)->toBeNull();
        $this->postJson("/api/orders/{$order->id}/payment-receipt", ['payment_receipt' => CB::foto('pago')])->assertOk();
        expect(Order::find($order->id)->prepaid_at)->not->toBeNull();
        $this->putJson("/api/orders/{$order->id}/courier", $datos)->assertOk()->assertJsonPath('message', 'Datos de la encomienda guardados.');

        $this->putJson('/api/orders/' . efectivoEsv([])->id . '/courier', $datos)->assertOk()->assertJsonPath('message', 'Datos de la encomienda guardados.');
    });

    it('una encomienda de antes, en efectivo, todavía corrige los datos de quien recibe', function () use ($datos) {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 20], ['courier_shipment' => true]);
        Sanctum::actingAs($this->gigi);
        $this->putJson("/api/orders/{$order->id}/courier", ['courier_recipient_name' => 'Ana Prueba'] + $datos)->assertOk();
        expect(Order::find($order->id)->courier_recipient_name)->toBe('Ana Prueba');
    });
});

// Dueño, 28/12/2026: «la etiqueta de las ordenes que dicen Ya pago, esta confundiendo a las vendedoras… si ya pago debe aparecer en
// comprobante de pago de una vez en la orden, sino no ha pagado nada»
describe('«Ya pagó» solo con el comprobante', function () {
    beforeEach(function () {
        Illuminate\Support\Facades\Event::fake([App\Events\OrderUpdated::class]);
        Sanctum::actingAs($this->gigi);
        $this->foto = fn (Order $o, string $name = 'pago') => $this->postJson("/api/orders/{$o->id}/payment-receipt", ['payment_receipt' => CB::foto($name)])->assertOk();
        $this->borrar = fn (Order $o, int $id) => $this->deleteJson("/api/orders/{$o->id}/payment-receipt/{$id}")->assertOk();
        // la marca, si dice «Falta el comprobante», y el recuadro de la ventana
        $this->ver = function (Order $o) {
            $o = Order::find($o->id);
            $box = App\Services\Storefront\PrepaidState::of($o);

            return [$o->prepaid_at !== null, $o->payment_receipt_missing, $box === null ? null : $box['receipt_missing']];
        };
        $this->avisos = fn () => Illuminate\Support\Facades\Event::dispatched(App\Events\OrderUpdated::class)->count();
    });
    $pm = [['method' => 'PAGOMOVIL', 'amount' => 20]];

    it('encomienda: pagos sin foto → «Falta el comprobante»; al subirla, «Ya pagó»; al borrar la única, vuelve a faltar', function () use ($pm) {
        $o = efectivoEsv([], ['courier_shipment' => true]);
        ($this->pagar)($o, $pm)->assertOk()->assertJsonPath('message', 'Pagos guardados. Falta el comprobante: súbelo para que la encomienda quede «✅ Ya pagó».')
            ->assertJsonPath('order.payment_receipt_missing', true);
        expect(($this->ver)($o))->toBe([false, true, true])->and(($this->avisos)())->toBe(1);
        // guardar lo mismo no vuelve a avisar en vivo
        ($this->pagar)($o, $pm)->assertOk();
        expect(($this->avisos)())->toBe(1);

        ($this->foto)($o)->assertJsonPath('message', 'Comprobante(s) subido(s) exitosamente. La encomienda quedó «✅ Ya pagó»: la agencia no cobra.')
            ->assertJsonPath('order.payment_receipt_missing', false);
        expect(($this->ver)($o))->toBe([true, false, false])->and(($this->avisos)())->toBe(2);
        ($this->foto)($o, 'otra');
        [$uno, $dos] = $o->paymentReceipts()->orderBy('id')->pluck('id')->all();
        ($this->borrar)($o, $uno)->assertJsonPath('message', 'Comprobante eliminado exitosamente');
        expect(($this->ver)($o))->toBe([true, false, false]);
        ($this->borrar)($o, $dos)->assertJsonPath('message', 'Comprobante eliminado exitosamente. Falta el comprobante: súbelo para que la encomienda quede «✅ Ya pagó».');
        expect(($this->ver)($o))->toBe([false, true, true])
            ->and(DB::table('order_activity_logs')->where('order_id', $o->id)->where('action', 'courier_prepaid')->pluck('description')->all())->toBe([
                'La encomienda quedó pagada completa y con su comprobante: «✅ Ya pagó» (la agencia no cobra).',
                'La encomienda no tiene comprobante del pago: se quitó «Ya pagó».']);
    });

    it('encomienda: la foto primero y los pagos después también; con pagos que no cubren, ni «Ya pagó» ni «Falta»', function () use ($pm) {
        $o = efectivoEsv([], ['courier_shipment' => true]);
        ($this->foto)($o);
        expect(($this->ver)($o))->toBe([false, false, null]);
        ($this->pagar)($o, [['method' => 'PAGOMOVIL', 'amount' => 12]])->assertOk();
        expect(($this->ver)($o))->toBe([false, false, null]);
        ($this->pagar)($o, $pm)->assertOk()->assertJsonPath('message', 'Pagos guardados. La encomienda quedó «✅ Ya pagó»: la agencia no cobra.');
        expect(($this->ver)($o))->toBe([true, false, false]);

        $sinFoto = efectivoEsv([], ['courier_shipment' => true]);
        ($this->pagar)($sinFoto, [['method' => 'PAGOMOVIL', 'amount' => 12]])->assertOk();
        expect(($this->ver)($sinFoto))->toBe([false, false, null]);
    });

    it('la que ya tenía la marca sin foto (#WEB-67) dice «Falta el comprobante» sin tocar sus datos, y queda bien al subirla', function () use ($pm) {
        $o = efectivoEsv(['PAGOMOVIL' => 20], ['courier_shipment' => true, 'prepaid_at' => now()->subHours(3)]);
        expect(($this->ver)($o))->toBe([true, true, true]);
        ($this->foto)($o)->assertJsonPath('message', 'Comprobante(s) subido(s) exitosamente. La encomienda quedó «✅ Ya pagó»: la agencia no cobra.');
        expect(($this->ver)($o))->toBe([true, false, false]);
    });

    it('la foto que el cliente mandó al reenviar el formulario cuenta para la encomienda', function () use ($pm) {
        $o = efectivoEsv([], ['courier_shipment' => true]);
        $o->paymentReceipts()->create(['path' => 'payment_receipts/reenvio.jpg', 'original_name' => 'reenvio.jpg']);
        ($this->pagar)($o, $pm)->assertOk();
        expect(($this->ver)($o))->toBe([true, false, false]);
    });

    it('a domicilio no cambia nada; terminado el pedido, ya no dice que falta', function () use ($pm) {
        $casa = efectivoEsv([]);
        ($this->pagar)($casa, $pm)->assertOk()->assertJsonMissingPath('message');
        ($this->foto)($casa)->assertJsonPath('message', 'Comprobante(s) subido(s) exitosamente');
        expect(($this->ver)($casa))->toBe([false, false, null])->and(($this->avisos)())->toBe(0);
        foreach (['Entregado', 'Cancelado', 'Rechazado'] as $status) {
            $o = efectivoEsv(['PAGOMOVIL' => 20], ['courier_shipment' => true, 'status_id' => PedidosBase::estado($status)]);
            expect(Order::find($o->id)->payment_receipt_missing)->toBeFalse();
        }
    });

    it('un pedido leído sin la columna del comprobante no dice que falta', function () {
        $o = efectivoEsv(['PAGOMOVIL' => 20], ['courier_shipment' => true, 'prepaid_at' => now()]);
        expect(Order::select(['id', 'name', 'prepaid_at'])->find($o->id)->payment_receipt_missing)->toBeFalse();
    });

    it('el del formulario al que le borran la foto conserva la marca y dice «Falta el comprobante»; la app del repartidor también', function () {
        $o = efectivoEsv(['PAGOMOVIL' => 20], ['prepaid_at' => now()->subHour()]);
        DB::table('storefront_orders')->insert(['order_id' => $o->id, 'total_usd' => 20, 'payment' => 'pago_movil', 'rate' => 400, 'system_rate' => 400, 'created_at' => now(), 'updated_at' => now()]);
        ($this->foto)($o);
        expect(($this->ver)($o))->toBe([true, false, false]);
        ($this->borrar)($o, $o->paymentReceipts()->value('id'))
            ->assertJsonPath('message', 'Comprobante eliminado exitosamente. Falta el comprobante de un pedido que dice «Ya pagó»: revísalo antes de cobrar.');
        expect(($this->ver)($o))->toBe([true, true, true]);

        $texto = new ReflectionMethod(App\Http\Controllers\RiderAppController::class, 'withPrepaid');
        expect($texto->invoke(null, Order::find($o->id), false, 'Sigue.'))->toBe('⚠️ Falta el comprobante del pago: pregúntale a la vendedora antes de cobrar. Sigue.');
        ($this->foto)($o, 'nueva');
        expect($texto->invoke(null, Order::find($o->id), false, 'Sigue.'))->toBe('✅ Ya pagó por adelantado: NO le cobres. Sigue.');
    });

    it('sin comprobante sigue en «Tu día» y no se pasa a otra cuenta; terminada, no pierde la marca por no tener foto', function () use ($pm) {
        $falta = efectivoEsv([], ['courier_shipment' => true, 'payment_account_id' => 5]);
        $medias = efectivoEsv(['PAGOMOVIL' => 5], ['courier_shipment' => true, 'payment_account_id' => 5]);
        $casa = efectivoEsv(['PAGOMOVIL' => 20], ['payment_account_id' => 5]);
        ($this->pagar)($falta, $pm)->assertOk();
        DB::table('orders')->whereIn('id', [$falta->id, $medias->id, $casa->id])->update(['status_id' => PedidosBase::estado('Sin Stock'), 'payment_account_id' => 5]);
        $lista = collect(app(App\Services\Orders\StaleSinStock::class)->paidWaiting());
        expect($lista->pluck('id')->all())->toBe([$falta->id])->and($lista[0]['why'])->toBe('Sin stock · Falta el comprobante');
        $abiertas = new ReflectionMethod(App\Services\Payments\PaymentAccounts::class, 'withPagoMovil');
        expect($abiertas->invoke(app(App\Services\Payments\PaymentAccounts::class), [5])->pluck('orders.id')->sort()->values()->all())->toBe([$medias->id, $casa->id]);

        $vieja = efectivoEsv(['PAGOMOVIL' => 20], ['courier_shipment' => true, 'prepaid_at' => now()->subDay(), 'status_id' => PedidosBase::estado('Entregado')]);
        Sanctum::actingAs($this->admin);
        ($this->pagar)($vieja, $pm)->assertOk();
        expect(Order::find($vieja->id)->prepaid_at)->not->toBeNull();
    });
});

describe('la foto del efectivo tiene que ser de la moneda anotada (dueño, 28/12/2026)', function () {
    beforeEach(function () {
        $this->freno = fn (Order $o, ?string $role = 'Agencia') => app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage(Order::find($o->id), true, $role);
        $this->aprobar = fn (Order $o, $check) => $this->postJson("/api/orders/{$o->id}/receipt-checks/{$check->id}/approve");
        $this->ver = fn (Order $o) => $this->getJson("/api/orders/{$o->id}/receipt-checks")->assertOk()->json();
    });

    it('de la moneda anotada, pasa; de otra, no, y se lo dice a la agencia', function (string $method, string $good, array $bad) {
        [$order] = fotoLeidaEsv([$method => 20], $good);
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertOk();

        foreach ($bad as $currency => $text) {
            [$order, $check] = fotoLeidaEsv([$method => 20], $currency);
            entregarEsv($this, $order)->assertStatus(422)->assertJson(['receipt_check_block' => true,
                'message' => "{$text} Sube la foto correcta o pídele a la vendedora que corrija el pago. Si la foto está bien, pide a administración que la apruebe."]);
            expect(Order::find($order->id)->status_id)->toBe(PedidosBase::estado('En ruta'));
            $data = ($this->ver)($order);
            expect($data['checks'][0]['wrong_currency'])->toBeTrue()->and($data['delivery_block'])->toStartWith($text)
                // no entra en «Por aprobar»: el efectivo sigue sin pedir aprobación
                ->and(app(App\Services\Payments\ApprovalQueues::class)->receipts()->count())->toBe(0);
        }
    })->with([
        'dólares' => ['DOLARES_EFECTIVO', 'USD', ['VES' => 'La foto es de bolívares y el pago dice dólares.', 'EUR' => 'La foto es de euros y el pago dice dólares.']],
        'bolívares' => ['BOLIVARES_EFECTIVO', 'VES', ['USD' => 'La foto es de dólares y el pago dice bolívares.', 'EUR' => 'La foto es de euros y el pago dice bolívares.']],
        'euros' => ['EUROS_EFECTIVO', 'EUR', ['USD' => 'La foto es de dólares y el pago dice euros.', 'VES' => 'La foto es de bolívares y el pago dice euros.']],
    ]);

    it('lo que no es claro pasa como hoy: moneda que no se ve o lectura sin seguridad', function (?string $currency, string $confianza) {
        [$order] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], $currency, $confianza);
        Sanctum::actingAs($this->agencia);
        expect(($this->ver)($order)['checks'][0]['wrong_currency'])->toBeFalse();
        entregarEsv($this, $order)->assertOk();
    })->with(['sin moneda' => [null, 'alta'], 'media' => ['USD', 'media'], 'baja' => ['USD', 'baja']]);

    it('en «Solo avisa» y con la revisión apagada no frena; en «Solo avisa» se marca', function (string $mode) {
        [$order] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'USD');
        CB::modo($mode);
        Sanctum::actingAs($this->agencia);
        expect(($this->ver)($order))->toMatchArray(['delivery_block' => null])
            ->and(($this->ver)($order)['checks'][0]['wrong_currency'])->toBeTrue();
        entregarEsv($this, $order)->assertOk();
    })->with(['observe', 'off']);

    it('mientras se lee espera, como mucho 3 minutos; si la IA se cayó, pasa', function () {
        $order = efectivoEsv(['BOLIVARES_EFECTIVO' => 20]);
        $check = CB::revision($order, 'pending', [], ['kind' => null]);
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['message' => 'Todavía se está revisando el comprobante. Intenta de nuevo en unos segundos.']);
        // falló: pasa enseguida
        $check->forceFill(['status' => ReceiptCheck::ERROR])->save();
        expect(($this->freno)($order))->toBeNull();
        // atrasada: a los 3 minutos, pasa
        $check->forceFill(['status' => ReceiptCheck::PENDING])->save();
        Carbon::setTestNow(now()->addMinutes(3)->addSecond());
        entregarEsv($this, $order)->assertOk();
    });

    it('con una segunda foto buena pasa, aunque se lea con dudas; y si la segunda no se pudo leer, también', function () {
        [$order] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'USD');
        $second = CB::revision($order, 'pending', [], ['kind' => null]);
        expect(($this->freno)($order))->toStartWith('Todavía se está revisando');
        $second->forceFill(['status' => ReceiptCheck::ERROR])->save();
        expect(($this->freno)($order))->toBeNull();
        $second->forceFill(['status' => ReceiptCheck::PENDING])->save();
        leerEsv($order, 'USD');
        expect(($this->freno)($order))->toStartWith('La foto es de dólares');
        CB::revision($order, 'pending', [], ['kind' => null]);
        leerEsv($order, 'VES', 'media');
        expect(($this->freno)($order))->toBeNull()
            ->and(App\Services\Payments\ReceiptChecker::wrongCurrency($order)->all())->toBe([]);
    });

    it('pago en dos monedas: vale la foto de cualquiera de las dos; la de una tercera, no', function () {
        [$order] = fotoLeidaEsv(['DOLARES_EFECTIVO' => 10, 'BOLIVARES_EFECTIVO' => 10], 'VES');
        expect(($this->freno)($order))->toBeNull();
        [$order] = fotoLeidaEsv(['DOLARES_EFECTIVO' => 10, 'BOLIVARES_EFECTIVO' => 10], 'EUR');
        expect(($this->freno)($order))->toStartWith('La foto es de euros y el pago dice dólares y bolívares.');
    });

    it('la vendedora corrige la moneda por el mismo monto: vale la misma foto (con nota de un cambio anterior y sin ella)', function (bool $noted) {
        $order = efectivoEsv(['DOLARES_EFECTIVO' => 15]);
        if ($noted) {
            Sanctum::actingAs($this->gigi);
            ($this->pagar)($order, [['method' => 'BOLIVARES_EFECTIVO', 'amount' => 20]])->assertOk();
        } else {
            DB::table('order_payments')->where('order_id', $order->id)->update(['method' => 'BOLIVARES_EFECTIVO', 'amount' => 20]);
        }
        CB::revision($order, 'pending', [], ['kind' => null]);
        leerEsv($order, 'USD');
        expect(($this->freno)($order, 'Vendedor'))->toBe('La foto es de dólares y el pago dice bolívares. Si el cliente pagó en dólares, corrige el pago: con el mismo monto, vale la misma foto. Si no, pide la foto correcta.');

        Carbon::setTestNow(now()->addMinute());
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 20]])->assertOk();
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertOk();
    })->with(['sin nota' => false, 'con nota' => true]);

    it('con otro monto, o si la foto no es de la moneda nueva, hace falta otra foto', function (string $seen, string $method, int $amount) {
        [$order] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], $seen);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => $method, 'amount' => $amount]])->assertOk();
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['cash_receipt_missing' => true]);
    })->with(['otro monto' => ['USD', 'DOLARES_EFECTIVO', 25], 'foto de otra' => ['EUR', 'DOLARES_EFECTIVO', 20]]);

    it('una foto vieja no revive al corregir la moneda', function () {
        [$order] = fotoLeidaEsv(['DOLARES_EFECTIVO' => 20], 'USD');
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 25]])->assertOk(); // la foto queda vieja
        ($this->pagar)($order, [['method' => 'BOLIVARES_EFECTIVO', 'amount' => 25]])->assertOk();
        ($this->pagar)($order, [['method' => 'DOLARES_EFECTIVO', 'amount' => 25]])->assertOk();
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['cash_receipt_missing' => true]);
    });

    it('si la IA se equivocó, administración aprueba esa foto y sale; al cambiar los pagos la aprobación se quita', function () {
        [$order, $check] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'USD');
        foreach ([$this->agencia, $this->gigi] as $user) {
            Sanctum::actingAs($user);
            ($this->aprobar)($order, $check)->assertForbidden();
        }
        Sanctum::actingAs($this->gerente);
        expect(($this->freno)($order, 'Gerente'))->toEndWith('Corrige el pago, pide la foto correcta o, si la foto está bien, apruébala.');
        ($this->aprobar)($order, $check)->assertOk();
        expect(($this->freno)($order))->toBeNull()->and(($this->ver)($order)['checks'][0])->toMatchArray(['wrong_currency' => false, 'approved' => true]);

        // cambia el pago: la aprobación ya no vale
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'PAGOMOVIL', 'amount' => 20]])->assertOk();
        expect($check->fresh()->reviewed_at)->toBeNull();

        // aprobada, se entrega; y la foto que sí es de la moneda no se aprueba (no hace falta)
        [$order, $check] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'USD');
        Sanctum::actingAs($this->admin);
        ($this->aprobar)($order, $check)->assertOk();
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertOk();
        [$order, $check] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'VES');
        Sanctum::actingAs($this->admin);
        ($this->aprobar)($order, $check)->assertStatus(422);
    });

    it('efectivo con pago móvil sigue como hoy: la moneda solo avisa', function () {
        [$order, $check] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 10, 'PAGOMOVIL' => 10], 'USD');
        expect($check->status)->toBe(ReceiptCheck::WARNING)
            ->and(($this->freno)($order))->toStartWith('No se puede entregar: falta el comprobante de')
            ->and(App\Services\Payments\ReceiptChecker::wrongCurrency($order)->all())->toBe([]);
    });

    it('los euros de un repartidor propio: también frena, y la cola dice lo mismo', function () {
        [$order, $check] = fotoLeidaEsv(['EUROS_EFECTIVO' => 20], 'USD', 'alta', ['agency_id' => null]);
        expect(($this->freno)($order, 'Repartidor'))->toStartWith('La foto es de dólares y el pago dice euros.')
            ->and(App\Services\Payments\ReceiptChecker::blocksDelivery(ReceiptCheck::with(['order.status', 'order.payments'])->find($check->id)))->toBeTrue();
        [$order, $check] = fotoLeidaEsv(['EUROS_EFECTIVO' => 20], 'EUR', 'alta', ['agency_id' => null]);
        expect(($this->freno)($order, 'Repartidor'))->toBeNull()
            ->and(App\Services\Payments\ReceiptChecker::blocksDelivery(ReceiptCheck::with(['order.status', 'order.payments'])->find($check->id)))->toBeFalse();
    });

    it('los euros de un repartidor propio: cambiar el monto no suelta el freno, y con otra foto buena la cola tampoco dice que frena', function () {
        [$order, $check] = fotoLeidaEsv(['EUROS_EFECTIVO' => 20], 'USD', 'alta', ['agency_id' => null]);
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, [['method' => 'EUROS_EFECTIVO', 'amount' => 21]])->assertOk();
        $frena = fn () => App\Services\Payments\ReceiptChecker::blocksDelivery(ReceiptCheck::with(['order.status', 'order.payments'])->find($check->id));
        expect(($this->freno)($order))->toStartWith('La foto es de dólares y el pago dice euros.')->and($frena())->toBeTrue();
        CB::revision($order, 'pending', [], ['kind' => null]);
        leerEsv($order, 'EUR');
        expect(($this->freno)($order))->toBeNull()->and($frena())->toBeFalse();
    });

    it('con pagos en dos monedas, cambiar los montos o una de ellas pide otra foto', function (array $after) {
        [$order] = fotoLeidaEsv(['DOLARES_EFECTIVO' => 15, 'BOLIVARES_EFECTIVO' => 5], 'USD');
        Sanctum::actingAs($this->gigi);
        ($this->pagar)($order, $after)->assertOk();
        Sanctum::actingAs($this->agencia);
        entregarEsv($this, $order)->assertStatus(422)->assertJson(['cash_receipt_missing' => true]);
    })->with([
        'al revés' => [[['method' => 'DOLARES_EFECTIVO', 'amount' => 5], ['method' => 'BOLIVARES_EFECTIVO', 'amount' => 15]]],
        'bolívares por euros' => [[['method' => 'DOLARES_EFECTIVO', 'amount' => 15], ['method' => 'EUROS_EFECTIVO', 'amount' => 5]]],
    ]);

    it('si después sube otra que no se ve bien, el mensaje lo dice; borrada la equivocada, sale', function () {
        [$order, $check] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'USD');
        CB::revision($order, 'pending', [], ['kind' => null]);
        leerEsv($order, null);
        expect(($this->freno)($order))->toBe('Hay una foto de dólares y en la otra no se ve bien de qué moneda es. Borra la de dólares, sube una más clara o pide a administración que la apruebe.')
            ->and(($this->freno)($order, 'Repartidor'))->toBe('Hay una foto de dólares y en la otra no se ve bien de qué moneda es. Sube una más clara o pide a administración que apruebe la primera.');
        Sanctum::actingAs($this->agencia);
        $this->deleteJson("/api/orders/{$order->id}/payment-receipt/{$check->payment_receipt_id}")->assertOk();
        entregarEsv($this, $order)->assertOk();
    });

    it('una encomienda vieja en efectivo no se frena por la moneda (sus pagos ya no se pueden corregir a efectivo)', function () {
        [$order] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'USD', 'alta', ['courier_shipment' => true]);
        expect(($this->freno)($order))->toBeNull()->and(App\Services\Payments\ReceiptChecker::wrongCurrency($order)->all())->toBe([]);
    });

    it('un cambio o una devolución no frenan, y un pedido ya entregado tampoco lo dice', function () {
        [$order] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'USD', 'alta', ['is_exchange' => true]);
        expect(($this->freno)($order))->toBeNull()->and(App\Services\Payments\ReceiptChecker::wrongCurrency($order)->all())->toBe([]);
        [$order] = fotoLeidaEsv(['BOLIVARES_EFECTIVO' => 20], 'USD');
        DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado('Entregado')]);
        expect(($this->freno)($order))->toBeNull();
    });
});

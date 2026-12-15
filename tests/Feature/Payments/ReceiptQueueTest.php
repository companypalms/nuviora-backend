<?php

use App\Jobs\AnalyzePaymentReceipt;
use App\Models\Order;
use App\Models\ReceiptCheck;
use App\Services\Payments\ApprovalQueues;
use App\Services\Payments\ReceiptChecker;
use App\Services\Payments\ReceiptReader;
use App\Services\Storefront\PrepaidMessages;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase as CB;
use Tests\Support\PedidosBase;

// Plan .226 (dueño, 14/12/2026): «Por aprobar» › «Comprobantes» pone primero lo que frena una entrega y entran los «Revisando»
// atascados (dinero-16 y dinero-2); «Revisar otra vez» va por su propia fila y no se manda dos veces; «Revisar otra vez todos»
// es solo del Admin (dinero-3); los mensajes de «No se puede entregar» (con el del repartidor, sin «Revisar otra vez»).

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    CB::esquema();
    PedidosBase::fingir();
    CB::modo('enforce');
    Queue::fake();
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->gerente = PedidosBase::rol('Gerente', 'Geri', 2);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->mixto = 'Revisa la foto: el teléfono de destino es 04249998877, aunque la cédula sí es la de la empresa (el banco no acepta un pago así).';
});

afterEach(fn () => Carbon::setTestNow());

/** Las 12 revisiones de la cola (una por pedido de Gigi): la clave dice qué es cada una. */
function cola226(): array
{
    $mk = fn (string $status, array $issues = [], array $extra = [], array $order = []) => CB::revision(CB::pedido('En ruta', $order + ['agent_id' => 7]), $status, $issues, $extra);
    $old = fn (int $minutes) => ['created_at' => now()->subMinutes($minutes), 'updated_at' => now()->subMinutes($minutes)];

    return [
        1 => $mk('fail', [CB::aviso('amount', 'Monto insuficiente: el comprobante dice Bs. 700,00 y el pago es de Bs. 800,00.', 'fail')]),
        2 => $mk('warning', [CB::aviso('date', 'El comprobante es del 01/12/2026, de 14 días antes de subirlo.')]),
        3 => $mk('warning', [CB::aviso('destination', 'Revisa la foto: el teléfono de destino es 04249998877, aunque la cédula sí es la de la empresa (el banco no acepta un pago así).')]),
        4 => $mk('warning', [CB::aviso('destination', 'Revisa la foto: el número de cuenta de destino es 01340000000000000000, aunque la cédula sí es la de la empresa (el banco no acepta un pago así).')], ['kind' => 'transferencia']),
        5 => $mk('pending', [], $old(6)),
        6 => $mk('pending', [], $old(4)),
        7 => $mk('error'),
        8 => $mk('pending', [], $old(20) + ['retry_queued_at' => now()->subMinutes(20)]),
        9 => $mk('pending', [], $old(31) + ['retry_queued_at' => now()->subMinutes(31)]),
        10 => $mk('fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')], [], ['is_exchange' => true]),
        11 => $mk('fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')], [], ['status_id' => PedidosBase::estado('Cancelado')]),
        12 => $mk('pending', [], $old(11)),
    ];
}

describe('la cola de «Por aprobar» › «Comprobantes» (dinero-16 y dinero-2)', function () {
    it('entran los atascados; se cuenta aparte lo que frena y lo que solo avisa; el lector parado, solo la fila de siempre', function () {
        $c = cola226();
        $ids = app(ApprovalQueues::class)->receipts()->pluck('id')->sort()->values()->all();
        $want = collect([1, 2, 3, 4, 5, 7, 9, 10, 12])->map(fn ($k) => $c[$k]->id)->sort()->values()->all();
        expect($ids)->toBe($want);

        $counts = app(ApprovalQueues::class)->counts();
        expect([$counts['receipts'], $counts['receipts_blocking'], $counts['receipts_notice'], $counts['receipts_retryable'], $counts['mode'], $counts['rate_holds']])
            ->toBe([9, 6, 3, 1, 'enforce', 0]);
        expect(app(ApprovalQueues::class)->stuckReceipts(ReceiptChecker::READER_ALERT_MINUTES))
            ->toBe([['order' => $c[12]->order->name, 'since' => '09:49']]);
    });

    it('GET /receipt-checks: primero lo que frena, con su etiqueta; el atascado lo dice; la vendedora no entra', function () {
        $c = cola226();
        Sanctum::actingAs($this->admin);
        $r = $this->getJson('/api/receipt-checks')->assertOk();
        $rows = collect($r->json('checks'));
        expect($r->json('total'))->toBe(9)
            ->and($r->json('blocking'))->toBe(6)
            ->and($rows->take(6)->every(fn ($x) => $x['blocks'] === true && $x['blocks_now'] === true))->toBeTrue()
            ->and($rows->skip(6)->every(fn ($x) => $x['blocks'] === false))->toBeTrue()
            ->and($rows->firstWhere('id', $c[5]->id)['stuck'])->toBeTrue()
            ->and($rows->firstWhere('id', $c[1]->id)['admin_only_delete'])->toBeTrue()
            ->and($rows->firstWhere('id', $c[2]->id)['admin_only_delete'])->toBeFalse()
            ->and($r->json('mode_state.mode'))->toBe('enforce');

        Sanctum::actingAs($this->gigi);
        $this->getJson('/api/receipt-checks')->assertForbidden();
    });

    it('en «observe», lo que frenaría no frena hoy; el pago con la tasa rara frena igual y solo lo aprueba el Admin', function () {
        CB::modo('observe');
        $fail = CB::revision(CB::pedido(), 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')]);
        $rate = CB::pedido('En ruta', ['prepaid_at' => now()]);
        DB::table('storefront_orders')->insert(['order_id' => $rate->id, 'payment' => 'pago_movil', 'rate' => 300, 'system_rate' => 400, 'total_usd' => 20,
            'created_at' => now(), 'updated_at' => now()]);
        $held = CB::revision($rate, 'warning', [CB::aviso('store_rate', 'Revisar pago: el cliente pagó con la tasa de la tienda (Bs 300,00 por dólar)…')]);

        Sanctum::actingAs($this->gerente);
        $rows = collect($this->getJson('/api/receipt-checks')->assertOk()->json('checks'));
        expect($rows->firstWhere('id', $fail->id))->toMatchArray(['blocks' => true, 'blocks_now' => false, 'admin_only_approve' => null])
            ->and($rows->firstWhere('id', $held->id))->toMatchArray(['blocks' => true, 'blocks_now' => true])
            ->and($rows->firstWhere('id', $held->id)['admin_only_approve'])->toContain('solo el Admin lo aprueba')
            ->and(ReceiptChecker::blocksDelivery(ReceiptCheck::with('order')->find($held->id)))->toBeTrue()
            ->and(app(ReceiptChecker::class)->deliveryBlockMessage($rate->fresh()))->toStartWith('No se puede entregar todavía');
    });
});

describe('«Revisar otra vez», por su propia fila (dinero-2)', function () {
    it('un atascado: lo manda cualquiera que ve la orden, una sola vez; el que no está atascado, no', function () {
        $c = cola226();
        Sanctum::actingAs($this->gigi);
        $url = fn (ReceiptCheck $x) => "/api/orders/{$x->order_id}/receipt-checks/{$x->id}/retry";

        $this->postJson($url($c[5]))->assertOk()->assertJson(['message' => 'Se mandó a revisar otra vez. Tarda uno o dos minutos.']);
        $fresh = $c[5]->fresh();
        expect($fresh->status)->toBe('pending')
            ->and($fresh->retry_queued_at->format('Y-m-d H:i:s'))->toBe('2026-12-15 10:00:00');
        Queue::assertPushedOn('receipts-retry', AnalyzePaymentReceipt::class, fn ($j) => $j->retryToken === '2026-12-15 10:00:00' && $j->receiptId === $c[5]->payment_receipt_id);

        $this->postJson($url($c[5]))->assertStatus(422)->assertJson(['message' => 'Este comprobante ya se está revisando. Espera unos minutos.']);
        $this->postJson($url($c[6]))->assertStatus(422)->assertJson(['message' => 'Este comprobante ya se está revisando. Espera unos minutos.']);
        Sanctum::actingAs($this->admin);
        $this->postJson($url($c[6]))->assertStatus(422);

        // el que lleva 31 minutos en la fila de «Revisar otra vez» se puede mandar otra vez, con otra marca
        Carbon::setTestNow('2026-12-15 10:00:07');
        Sanctum::actingAs($this->gigi);
        $this->postJson($url($c[9]))->assertOk();
        Queue::assertPushedOn('receipts-retry', AnalyzePaymentReceipt::class, fn ($j) => $j->retryToken === '2026-12-15 10:00:07');
        // la vendedora no reintenta un «Revisar» (el Admin y el Gerente sí)
        $this->postJson($url($c[2]))->assertStatus(422);
        Sanctum::actingAs($this->gerente);
        $this->postJson($url($c[2]))->assertOk();
    });

    it('la lectura vieja que esperaba en la cola parada ya no llama a OpenAI; la de la fila nueva sí', function () {
        $c = cola226();
        AnalyzePaymentReceipt::requeue($c[5]);
        Http::fake(['api.openai.com/*' => CB::respuesta(CB::leido())]);

        // la vieja (sin marca), como la que esperaba en la cola de siempre
        (new AnalyzePaymentReceipt($c[5]->payment_receipt_id))->handle(app(ReceiptReader::class), app(ReceiptChecker::class));
        Http::assertNothingSent();
        expect($c[5]->fresh()->status)->toBe('pending');
        (new AnalyzePaymentReceipt($c[5]->payment_receipt_id))->failed(new RuntimeException('se acabaron los intentos'));
        expect($c[5]->fresh()->status)->toBe('pending');

        // la de la fila de «Revisar otra vez», con su marca
        Illuminate\Support\Facades\Storage::disk('public')->put(DB::table('payment_receipts')->where('id', $c[5]->payment_receipt_id)->value('path'), CB::foto('z')->get());
        (new AnalyzePaymentReceipt($c[5]->payment_receipt_id, false, false, '2026-12-15 10:00:00'))->handle(app(ReceiptReader::class), app(ReceiptChecker::class));
        Http::assertSentCount(1);
        expect($c[5]->fresh()->status)->toBe('ok');
    });

    it('«Revisar otra vez todos»: solo los «Sin revisar», solo el Admin y con la revisión prendida', function () {
        $order = CB::pedido();
        $e1 = CB::revision($order, 'error');
        $e2 = CB::revision(CB::pedido(), 'error');
        $stuck = CB::revision(CB::pedido(), 'pending', [], ['updated_at' => now()->subMinutes(8), 'created_at' => now()->subMinutes(8)]);
        $fail = CB::revision(CB::pedido(), 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')]);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/receipt-checks/retry-all')->assertOk()
            ->assertJson(['message' => 'Se mandaron 2 comprobantes a revisar otra vez. Tardan unos minutos.', 'count' => 2]);
        Queue::assertPushedOn('receipts-retry', AnalyzePaymentReceipt::class);
        Queue::assertPushed(AnalyzePaymentReceipt::class, 2);
        expect($stuck->fresh()->retry_queued_at)->toBeNull()
            ->and($fail->fresh()->status)->toBe('fail')
            ->and($e1->fresh()->status)->toBe('pending');

        $this->postJson('/api/receipt-checks/retry-all')->assertOk()->assertJson(['message' => 'No hay comprobantes sin revisar.', 'count' => 0]);
        Queue::assertPushed(AnalyzePaymentReceipt::class, 2);

        Sanctum::actingAs($this->gerente);
        $this->postJson('/api/receipt-checks/retry-all')->assertForbidden();
        Sanctum::actingAs($this->gigi);
        $this->postJson('/api/receipt-checks/retry-all')->assertForbidden();

        CB::modo('off');
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/receipt-checks/retry-all')->assertStatus(422)->assertJson(['message' => 'La revisión de comprobantes está apagada.']);
    });
});

describe('lo que dice «No se puede entregar» en «enforce»', function () {
    it('pago móvil mezclado frena hasta aprobarlo; la transferencia mezclada y el destino que no se ve, no (dinero-7)', function () {
        $order = CB::pedido();
        $check = CB::revision($order, 'warning', [CB::aviso('destination', $this->mixto)]);
        $msg = app(ReceiptChecker::class)->deliveryBlockMessage($order->fresh());
        expect($msg)->toBe("No se puede entregar: {$this->mixto} Pide a administración que lo apruebe.");
        $check->forceFill(['reviewed_at' => now()])->save();
        expect(app(ReceiptChecker::class)->deliveryBlockMessage($order->fresh()))->toBeNull();

        $t = CB::pedido('En ruta', [], 'TRANSFERENCIA_BANCARIA_BOLIVARES');
        CB::revision($t, 'warning', [CB::aviso('destination', 'Revisa la foto: el número de cuenta de destino es 01340000000000000000, aunque la cédula sí es la de la empresa (el banco no acepta un pago así).')], ['kind' => 'transferencia']);
        expect(app(ReceiptChecker::class)->deliveryBlockMessage($t->fresh()))->toBeNull();

        $n = CB::pedido();
        CB::revision($n, 'warning', [CB::aviso('destination', 'No se ve a qué teléfono ni cédula se hizo el pago.')], ['extracted' => json_encode(['confianza' => 'alta'])]);
        expect(app(ReceiptChecker::class)->deliveryBlockMessage($n->fresh()))->toBeNull();
    });

    it('«No cuadra»: «que lo apruebe (borrarlo, solo el Admin)»; si fue a otra cuenta, «Solo el Admin» (P4)', function () {
        $order = CB::pedido();
        CB::revision($order, 'fail', [CB::aviso('amount', 'Monto insuficiente: el comprobante dice Bs. 700,00.', 'fail')]);
        // revisión del plan .226: el Gerente y el Master lo aprueban, pero no lo borran
        expect(app(ReceiptChecker::class)->deliveryBlockMessage($order->fresh()))
            ->toBe('No se puede entregar: Monto insuficiente: el comprobante dice Bs. 700,00. Pide a administración que lo apruebe (borrarlo, solo el Admin).');

        $other = CB::pedido();
        CB::revision($other, 'fail', [CB::aviso('destination', 'El pago móvil no fue a la cuenta de la empresa: el teléfono de destino es 04249998877.', 'fail')]);
        expect(app(ReceiptChecker::class)->deliveryBlockMessage($other->fresh()))->toEndWith('Solo el Admin lo puede aprobar o borrar.');

        $exchange = CB::pedido('En ruta', ['is_exchange' => true]);
        CB::revision($exchange, 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')]);
        expect(app(ReceiptChecker::class)->deliveryBlockMessage($exchange->fresh()))->toBeNull();
    });

    it('«Revisando» y «Sin revisar»: sus textos, y los del repartidor sin «Revisar otra vez»', function () {
        $m = fn (Order $o, bool $retry = true) => app(ReceiptChecker::class)->deliveryBlockMessage($o->fresh(), $retry);
        $four = CB::pedido();
        CB::revision($four, 'pending', [], ['created_at' => now()->subMinutes(4), 'updated_at' => now()->subMinutes(4)]);
        $six = CB::pedido();
        CB::revision($six, 'pending', [], ['created_at' => now()->subMinutes(6), 'updated_at' => now()->subMinutes(6)]);
        $error = CB::pedido();
        CB::revision($error, 'error');

        expect($m($four))->toBe('No se puede entregar: el comprobante todavía se está revisando. Espera unos minutos o pide a administración que lo apruebe.')
            ->and($m($six))->toBe('No se puede entregar: el comprobante lleva mucho rato revisándose. Toca «Revisar otra vez» o pide a administración que lo apruebe.')
            ->and($m($six, false))->toBe('No se puede entregar: el comprobante lleva mucho rato revisándose. Pide a administración que lo apruebe.')
            ->and($m($error))->toBe('No se puede entregar: el comprobante no se pudo revisar. Vuelve a revisarlo o pide a administración que lo apruebe.')
            ->and($m($error, false))->toBe('No se puede entregar: el comprobante no se pudo revisar. Pide a administración que lo apruebe.');
    });

    it('el repartidor: «Entregado» con un «Revisando» atascado le dice que pida la aprobación', function () {
        $rider = PedidosBase::rol('Repartidor', 'Moto', 30);
        $order = CB::pedido('En ruta', ['deliverer_id' => 30]);
        CB::revision($order, 'pending', [], ['created_at' => now()->subMinutes(6), 'updated_at' => now()->subMinutes(6)]);
        Sanctum::actingAs($rider);
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado'])->assertStatus(422)
            ->assertJson(['message' => 'No se puede entregar: el comprobante lleva mucho rato revisándose. Pide a administración que lo apruebe.', 'receipt_check_block' => true]);
    });

    it('lo que dice «Por aprobar» que frena es lo mismo que frena «Entregado» (una orden de un comprobante)', function (string $status, array $issues, array $extra, array $order, string $method) {
        $o = CB::pedido('En ruta', $order, $method);
        $check = CB::revision($o, $status, $issues, $extra);
        $check = ReceiptCheck::with('order')->find($check->id);
        expect(ReceiptChecker::blocksDelivery($check))->toBe(app(ReceiptChecker::class)->deliveryBlockMessage($o->fresh()) !== null);
    })->with([
        'no cuadra' => ['fail', [['level' => 'fail', 'code' => 'amount', 'text' => 'Monto insuficiente…']], [], [], 'PAGOMOVIL'],
        'fecha vieja' => ['warning', [['level' => 'warning', 'code' => 'date', 'text' => 'El comprobante es del…']], [], [], 'PAGOMOVIL'],
        'pago móvil mezclado' => ['warning', [['level' => 'warning', 'code' => 'destination', 'text' => 'Revisa la foto: el teléfono de destino es 04249998877, aunque…']], [], [], 'PAGOMOVIL'],
        'transferencia mezclada' => ['warning', [['level' => 'warning', 'code' => 'destination', 'text' => 'Revisa la foto: el número de cuenta…']], ['kind' => 'transferencia'], [], 'TRANSFERENCIA_BANCARIA_BOLIVARES'],
        'posible duplicado' => ['warning', [['level' => 'warning', 'code' => 'duplicate', 'text' => 'Posible duplicado — requiere revisión: …']], [], [], 'PAGOMOVIL'],
        'repetido en la orden' => ['warning', [['level' => 'warning', 'code' => 'duplicate', 'text' => 'Este comprobante está repetido en la orden (misma referencia); cuenta una sola vez.']], [], [], 'PAGOMOVIL'],
        'sin revisar' => ['error', [], [], [], 'PAGOMOVIL'],
        'pago de más' => ['warning', [['level' => 'warning', 'code' => 'overpaid', 'text' => 'Validado con advertencia: …']], [], [], 'PAGOMOVIL'],
        'no cuadra en un cambio' => ['fail', [['level' => 'fail', 'code' => 'amount', 'text' => 'Monto insuficiente…']], [], ['is_exchange' => true], 'PAGOMOVIL'],
    ]);
});

describe('un «Revisando» que administración aprueba (dinero-2, regla 23)', function () {
    it('cuenta como aprobado: «ya confirmamos» deja de esperar', function () {
        $order = CB::pedido();
        $check = CB::revision($order, 'pending');
        expect(PrepaidMessages::state($order->id))->toBe('wait');
        $check->forceFill(['reviewed_at' => now()])->save();
        expect(PrepaidMessages::state($order->id))->toBe('ok');

        $other = CB::pedido();
        CB::revision($other, 'ok');
        CB::revision($other, 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')]);
        expect(PrepaidMessages::state($other->id))->toBe('review');
    });

    it('el recuadro de la vendedora de un pedido pagado por adelantado pasa de «Revisando el comprobante.» a «Pago validado…»', function () {
        $order = CB::pedido('En ruta', ['prepaid_at' => now()]);
        DB::table('storefront_orders')->insert(['order_id' => $order->id, 'payment' => 'pago_movil', 'rate' => 40, 'system_rate' => 40, 'total_usd' => 20,
            'created_at' => now(), 'updated_at' => now()]);
        $check = CB::revision($order, 'pending');
        expect(App\Services\Storefront\PrepaidState::of($order->fresh())['state'])->toBe('validating');
        $check->forceFill(['reviewed_at' => now()])->save();
        expect(App\Services\Storefront\PrepaidState::of($order->fresh())['state'])->toBe('validated');
    });

    it('en el pedido: el atascado tiene «Aprobar» del Admin (el Gerente no aprueba el que fue a otra cuenta, P4)', function () {
        $order = CB::pedido();
        $stuck = CB::revision($order, 'pending', [], ['created_at' => now()->subMinutes(6), 'updated_at' => now()->subMinutes(6)]);
        Sanctum::actingAs($this->gerente);
        $this->postJson("/api/orders/{$order->id}/receipt-checks/{$stuck->id}/approve", ['note' => 'Visto en Banesco'])->assertOk()
            ->assertJson(['message' => 'Comprobante aprobado.']);
        expect(app(ReceiptChecker::class)->deliveryBlockMessage($order->fresh()))->toBeNull()
            ->and(DB::table('order_updates')->where('order_id', $order->id)->value('message'))->toContain('Administración aprobó a mano');

        $other = CB::pedido();
        $check = CB::revision($other, 'fail', [CB::aviso('destination', 'El pago móvil no fue a la cuenta de la empresa: el teléfono de destino es 04249998877.', 'fail')]);
        $r = $this->postJson("/api/orders/{$other->id}/receipt-checks/{$check->id}/approve")->assertForbidden();
        expect($r->json('message'))->toBe('El pago fue a otra cuenta (no a la de la empresa): solo el Admin lo aprueba.')
            ->and($check->fresh()->reviewed_at)->toBeNull();
        $forOrder = $this->getJson("/api/orders/{$other->id}/receipt-checks")->assertOk();
        expect($forOrder->json('checks.0.admin_only_approve'))->toContain('otra cuenta');
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/orders/{$other->id}/receipt-checks/{$check->id}/approve")->assertOk();
    });
});

it('la fila de «Revisar otra vez» tiene su lector de corta vida: cada minuto, en segundo plano y con candado de 15 minutos', function () {
    Illuminate\Support\Facades\Artisan::call('schedule:list');
    $worker = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(fn ($e) => str_contains((string) $e->command, 'queue:work --queue=receipts-retry --stop-when-empty'));

    expect($worker)->not->toBeNull()
        ->and($worker->expression)->toBe('* * * * *')
        ->and($worker->withoutOverlapping)->toBeTrue()
        ->and($worker->expiresAt)->toBe(15)
        ->and($worker->runInBackground)->toBeTrue()
        ->and((string) $worker->command)->toContain('--tries=3')->toContain('--timeout=80')->toContain('--max-time=540');
});

// Revisión del plan .226 (15/12/2026): lo que encontró la revisión antes de cerrar la versión.
describe('revisión del plan .226', function () {
    it('el comprobante de un pedido ya «Entregado» sigue en la cola, pero no frena ni cuenta en «frenan una entrega»', function () {
        $done = CB::revision(CB::pedido('Entregado'), 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')]);
        $open = CB::revision(CB::pedido('En ruta'), 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')]);

        $counts = app(ApprovalQueues::class)->counts();
        expect([$counts['receipts'], $counts['receipts_blocking'], $counts['receipts_notice']])->toBe([2, 1, 1])
            ->and(App\Services\Calendar\Rules\ReminderRules::approvalsText($counts))->toBe('1 comprobante frena una entrega y 1 comprobante solo avisa.')
            ->and(ReceiptChecker::blocksDelivery(ReceiptCheck::with('order.status')->find($done->id)))->toBeFalse();

        Sanctum::actingAs($this->admin);
        $r = $this->getJson('/api/receipt-checks')->assertOk();
        $rows = collect($r->json('checks'));
        expect($r->json('blocking'))->toBe(1)
            ->and($rows->first()['id'])->toBe($open->id)
            ->and($rows->firstWhere('id', $open->id))->toMatchArray(['blocks' => true, 'blocks_now' => true])
            ->and($rows->firstWhere('id', $done->id))->toMatchArray(['blocks' => false, 'blocks_now' => false])
            ->and($rows->firstWhere('id', $done->id)['order']['status'])->toBe('Entregado');
    });

    it('uno de hace más de 14 días sigue en la cola si su pedido todavía no se entregó (en «enforce» lo frena); el entregado, no', function () {
        $old = ['created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20)];
        $open = CB::revision(CB::pedido('En ruta'), 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')], $old);
        CB::revision(CB::pedido('Entregado'), 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')], $old);
        CB::revision(CB::pedido('Cancelado'), 'error', [], $old);

        expect(app(ApprovalQueues::class)->receipts()->pluck('id')->all())->toBe([$open->id])
            ->and(app(ApprovalQueues::class)->counts()['receipts_blocking'])->toBe(1)
            ->and(app(ReceiptChecker::class)->deliveryBlockMessage(Order::find($open->order_id)))->toStartWith('No se puede entregar');
    });

    it('el pago con la tasa rara de hace más de 14 días que sigue sin entregar cuenta en «Tu día», con el número del pedido', function () {
        $order = CB::pedido('En ruta', ['prepaid_at' => now()->subDays(20)]);
        DB::table('storefront_orders')->insert(['order_id' => $order->id, 'payment' => 'pago_movil', 'rate' => 300, 'system_rate' => 400, 'total_usd' => 20,
            'created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20)]);
        $delivered = CB::pedido('Entregado', ['prepaid_at' => now()->subDays(20)]);
        DB::table('storefront_orders')->insert(['order_id' => $delivered->id, 'payment' => 'pago_movil', 'rate' => 300, 'system_rate' => 400, 'total_usd' => 20,
            'created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20)]);

        $counts = app(ApprovalQueues::class)->counts();
        expect($counts['rate_holds'])->toBe(1)
            ->and($counts['rate_hold_orders'])->toBe([$order->name])
            ->and(App\Services\Calendar\Rules\ReminderRules::approvalsText($counts))->toBe('1 pago del formulario con la tasa rara espera tu aprobación.');
        $task = App\Services\Calendar\Rules\ReminderRules::occurrence('approvals', today()->toDateString(), today()->toDateString(), ['approvals' => $counts]);
        expect(array_column($task['lines'], 'label'))->toBe([$order->name]);
    });

    it('al repartidor no se le dice «Borra ese comprobante» (no puede borrar, y otra foto nítida no suelta la borrosa)', function () {
        $m = fn (Order $o, bool $retry) => app(ReceiptChecker::class)->deliveryBlockMessage($o->fresh(), $retry);
        $unreadable = CB::pedido();
        CB::revision($unreadable, 'unreadable', [CB::aviso('unreadable', 'No se lee bien el comprobante: la foto está borrosa.')], ['kind' => 'ilegible']);
        CB::revision($unreadable, 'ok');
        $doubt = CB::pedido();
        CB::revision($doubt, 'warning', [CB::aviso('amount', 'Lectura dudosa (la imagen no se ve del todo bien): el monto podría ser Bs. 700,00.')]);
        $unclear = CB::pedido();
        CB::revision($unclear, 'warning', [CB::aviso('date', 'El comprobante es del 01/12/2026, de 14 días antes de subirlo.')], ['extracted' => json_encode(['confianza' => 'media'])]);
        $other = CB::pedido();
        CB::revision($other, 'warning', [CB::aviso('destination', 'Lectura dudosa (la imagen no se ve del todo bien): el pago móvil no fue a la cuenta de la empresa.')]);

        foreach ([$unreadable, $doubt, $unclear] as $o) {
            expect($m($o, false))->toStartWith('No se puede entregar')->not->toContain('Borra ese comprobante')->toEndWith('Pide a administración que lo apruebe o lo borre.')
                ->and($m($o, true))->toContain('Borra ese comprobante');
        }
        expect($m($other, false))->toEndWith('Pide al Admin que lo apruebe o lo borre.')
            ->and($m($other, true))->toEndWith('o pide al Admin que lo apruebe.');
    });

    it('el freno de la tasa rara le dice a cada uno qué hacer: al repartidor y a la agencia, sin tasas ni recuadros', function () {
        $order = CB::pedido('En ruta', ['prepaid_at' => now(), 'deliverer_id' => 30]);
        DB::table('storefront_orders')->insert(['order_id' => $order->id, 'payment' => 'pago_movil', 'rate' => 300, 'system_rate' => 400, 'total_usd' => 20,
            'created_at' => now(), 'updated_at' => now()]);
        CB::revision($order, 'ok');
        $calle = 'No se puede entregar todavía: el cliente pagó por adelantado con otra tasa y ese pago lo tiene que aprobar el Admin. No entregues el producto:'
            . ' avísale a la vendedora o al Admin y, cuando lo aprueben, vuelve a marcar «Entregado».';
        $msg = fn (?string $role) => app(ReceiptChecker::class)->deliveryBlockMessage($order->fresh(), $role !== 'Repartidor', $role);

        expect($msg('Agencia'))->toBe($calle)
            ->and($msg('Vendedor'))->toEndWith('Ese pago lo tiene que aprobar el Admin: avísale y, cuando lo apruebe, vuelve a marcar «Entregado».')
            ->and($msg('Vendedor'))->toContain('Bs 300,00')->not->toContain('YA PAGÓ POR ADELANTADO')
            ->and($msg('Admin'))->toContain('«Aprobar el pago», en el recuadro «YA PAGÓ POR ADELANTADO» del pedido')
            ->and($msg(null))->toBe($msg('Admin'));

        $rider = PedidosBase::rol('Repartidor', 'Moto', 30);
        Sanctum::actingAs($rider);
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Entregado'])->assertStatus(422)
            ->assertJson(['message' => $calle, 'receipt_check_block' => true]);

        Sanctum::actingAs($this->gerente);
        expect($this->getJson("/api/orders/{$order->id}/receipt-checks")->assertOk()->json('delivery_block'))
            ->toEndWith('Ese pago lo tiene que aprobar el Admin: avísale y, cuando lo apruebe, vuelve a marcar «Entregado».');
    });

    it('sin la Binance del sistema, el «solo el Admin lo aprueba» no habla de «5 %»', function () {
        $order = CB::pedido('En ruta', ['prepaid_at' => now()]);
        DB::table('storefront_orders')->insert(['order_id' => $order->id, 'payment' => 'pago_movil', 'rate' => 300, 'system_rate' => 0, 'total_usd' => 20,
            'created_at' => now(), 'updated_at' => now()]);
        $check = ReceiptCheck::with('order')->find(CB::revision($order, 'ok')->id);
        expect(ReceiptChecker::adminOnlyApproval($check))->toContain('solo el Admin lo aprueba')->not->toContain('5 %');
    });
});

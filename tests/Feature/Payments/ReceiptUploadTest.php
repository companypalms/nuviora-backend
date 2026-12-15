<?php

use App\Jobs\AnalyzePaymentReceipt;
use App\Models\Order;
use App\Models\ReceiptCheck;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase;
use Tests\Support\PedidosBase;

// Plan .226 (dinero-1 = pedidos-15; dueño, 14/12/2026): en «enforce», el repartidor tiene que poder seguir marcando entregas
// normales desde su app (la misma, sin actualizarla). Su foto se lee en el momento, dentro de la subida, hasta 30 segundos;
// y la misma foto no se sube dos veces en la misma orden (en cualquier modo). Base en memoria; OpenAI es de mentira.

beforeEach(function () {
    ComprobantesBase::esquema();
    PedidosBase::fingir();
    Queue::fake();
    $this->rider = PedidosBase::rol('Repartidor', 'Moto', 30);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->subir = fn (Order $order, string $semilla = 'a') => $this->postJson("/api/orders/{$order->id}/payment-receipt",
        ['payment_receipt' => ComprobantesBase::foto($semilla)]);
});

afterEach(fn () => Carbon::setTestNow());

describe('la misma foto no se sube dos veces en la misma orden', function () {
    it('la segunda vez no se guarda ni se lee; otra foto sí, y la misma foto en otro pedido también', function () {
        Sanctum::actingAs($this->gigi);
        $one = ComprobantesBase::pedido('Llamado 1', ['agent_id' => 7]);
        $two = ComprobantesBase::pedido('Llamado 1', ['agent_id' => 7]);

        ($this->subir)($one, 'a')->assertOk()->assertJson(['repeated' => 0]);
        $r = ($this->subir)($one, 'a')->assertOk();
        expect($r->json('message'))->toBe('Ese comprobante ya estaba en esta orden: no se subió otra vez.')
            ->and($r->json('repeated'))->toBe(1)
            ->and(DB::table('payment_receipts')->where('order_id', $one->id)->count())->toBe(1);

        ($this->subir)($one, 'b')->assertOk();
        ($this->subir)($two, 'a')->assertOk();
        expect(DB::table('payment_receipts')->where('order_id', $one->id)->count())->toBe(2)
            ->and(DB::table('payment_receipts')->where('order_id', $two->id)->count())->toBe(1)
            // la huella queda guardada al subir (también con la revisión apagada)
            ->and(DB::table('payment_receipts')->whereNull('file_sha256')->count())->toBe(0);
    });

    it('dos fotos en el mismo envío: la repetida no se guarda y el mensaje lo dice', function () {
        Sanctum::actingAs($this->gigi);
        $order = ComprobantesBase::pedido('Llamado 1', ['agent_id' => 7]);
        ($this->subir)($order, 'a')->assertOk();
        $r = $this->postJson("/api/orders/{$order->id}/payment-receipt", ['payment_receipts' => [ComprobantesBase::foto('a'), ComprobantesBase::foto('c')]])->assertOk();

        expect($r->json('message'))->toBe('Se subió 1 comprobante; 1 ya estaba en esta orden y no se subió otra vez.')
            ->and(DB::table('payment_receipts')->where('order_id', $order->id)->count())->toBe(2);
    });
});

describe('el repartidor en «enforce»: su foto se lee en el momento (dinero-1)', function () {
    beforeEach(function () {
        ComprobantesBase::modo('enforce');
        Sanctum::actingAs($this->rider);
        $this->order = ComprobantesBase::pedido('En ruta', ['deliverer_id' => 30]);
    });

    it('al volver la subida la revisión ya está «Verificado», sin nada en la cola, y «Entregado» ya no lo frena el comprobante', function () {
        Http::fake(['api.openai.com/*' => ComprobantesBase::respuesta(ComprobantesBase::leido())]);
        ($this->subir)($this->order)->assertOk();

        expect(ReceiptCheck::first()->status)->toBe('ok')
            ->and(app(App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage($this->order->fresh(), false))->toBeNull();
        Queue::assertNotPushed(AnalyzePaymentReceipt::class);
        // la app pide «Entregado» enseguida: el comprobante ya no lo frena (lo que sigue, las comisiones del repartidor, pide
        // tablas que esta base en memoria no tiene; por eso aquí solo se mira que no lo frene el comprobante)
        $r = $this->putJson("/api/orders/{$this->order->id}/status", ['status' => 'Entregado']);
        expect($r->json('receipt_check_block'))->toBeNull()
            ->and((string) $r->json('message'))->not->toContain('No se puede entregar')->not->toContain('se está revisando');
    });

    it('si OpenAI responde 500: queda «Revisando», el paso sigue en la cola de siempre y la falla se cuenta; «Entregado» espera', function () {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'El servidor falló']], 500)]);
        ($this->subir)($this->order)->assertOk();

        expect(ReceiptCheck::first()->status)->toBe('pending')
            ->and(DB::table('ai_failures')->count())->toBe(1)
            ->and(DB::table('ai_failures')->value('area'))->toBe('comprobantes');
        Queue::assertPushed(AnalyzePaymentReceipt::class, 1);
        Queue::assertPushed(AnalyzePaymentReceipt::class, fn ($j) => !$j->reread && !$j->escalate && $j->retryToken === null && $j->queue === null);
        $this->putJson("/api/orders/{$this->order->id}/status", ['status' => 'Entregado'])->assertStatus(422)
            ->assertJson(['message' => 'Todavía se está revisando el comprobante. Intenta de nuevo en unos segundos.', 'receipt_check_block' => true]);

        // otro toque de «Marcar entregado»: la misma foto no se sube, ni se lee, ni se encola otra vez
        ($this->subir)($this->order)->assertOk();
        expect(DB::table('payment_receipts')->count())->toBe(1);
        Queue::assertPushed(AnalyzePaymentReceipt::class, 1);
    });

    it('si se acaba el tiempo después de la primera lectura, la relectura sigue en la cola (y no cuenta como falla de la IA)', function () {
        Carbon::setTestNow('2026-12-15 10:00:00');
        Http::fake(['api.openai.com/*' => function () {
            Carbon::setTestNow(now()->addSeconds(28)); // la llamada tardó 28 de los 30 segundos

            return ComprobantesBase::respuesta(ComprobantesBase::leido(['monto' => 700])); // no cuadra: pide relectura
        }]);
        ($this->subir)($this->order)->assertOk();

        Queue::assertPushed(AnalyzePaymentReceipt::class, 1);
        Queue::assertPushed(AnalyzePaymentReceipt::class, fn ($j) => $j->reread && !$j->escalate);
        expect(ReceiptCheck::first()->status)->toBe('pending')
            ->and(DB::table('ai_failures')->count())->toBe(0);
    });

    it('si la llamada se corta por tiempo, la lectura sigue en la cola y no cuenta como falla de la IA', function () {
        Http::fake(['api.openai.com/*' => Http::failedConnection('cURL error 28: Operation timed out')]);
        ($this->subir)($this->order)->assertOk();

        expect(ReceiptCheck::first()->status)->toBe('pending')
            ->and(DB::table('ai_failures')->count())->toBe(0);
        Queue::assertPushed(AnalyzePaymentReceipt::class, fn ($j) => !$j->reread && !$j->escalate);
    });

    it('cada llamada de la lectura al momento espera como mucho 25 segundos', function () {
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return ComprobantesBase::respuesta(ComprobantesBase::leido());
        });
        ($this->subir)($this->order)->assertOk();
        expect($timeouts)->toBe([25]);
    });

    it('con receipt_checks.rider_wait_seconds en 0, todo vuelve a la cola de siempre (sin esperar)', function () {
        Setting::set('receipt_checks.rider_wait_seconds', '0');
        Http::fake();
        ($this->subir)($this->order)->assertOk();

        expect(ReceiptCheck::first()->status)->toBe('pending');
        Queue::assertPushed(AnalyzePaymentReceipt::class, 1);
        Http::assertNothingSent();
    });
});

describe('sin espera fuera de «enforce» o si no es el repartidor', function () {
    it('el repartidor en «observe»: a la cola de siempre, al instante', function () {
        ComprobantesBase::modo('observe');
        Sanctum::actingAs($this->rider);
        $order = ComprobantesBase::pedido('En ruta', ['deliverer_id' => 30]);
        Http::fake();
        ($this->subir)($order)->assertOk();

        Queue::assertPushed(AnalyzePaymentReceipt::class, 1);
        Http::assertNothingSent();
    });

    it('la vendedora en «enforce»: a la cola de siempre', function () {
        ComprobantesBase::modo('enforce');
        Sanctum::actingAs($this->gigi);
        $order = ComprobantesBase::pedido('Llamado 1', ['agent_id' => 7]);
        Http::fake();
        ($this->subir)($order)->assertOk();

        Queue::assertPushed(AnalyzePaymentReceipt::class, 1);
        Http::assertNothingSent();
    });
});

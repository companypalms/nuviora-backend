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

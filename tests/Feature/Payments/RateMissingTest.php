<?php

use App\Models\Order;
use App\Models\ReceiptCheck;
use App\Services\Payments\ReceiptChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ComprobantesBase as CB;
use Tests\Support\PedidosBase;

// Plan .236 (dinero-5 = n8n-10, dueño 14/12/2026): un pago en bolívares sin tasa ya no deja el comprobante «Verificado» sin
// comparar el monto. Queda en «Revisar» con «No se pudo comparar el monto» (código propio, amount_unknown), en «enforce» frena
// «Entregado» hasta que administración lo apruebe, y no le pide otra lectura a la IA. Sin OpenAI: la lectura se guarda a mano.

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    CB::esquema();
    PedidosBase::fingir();
    CB::modo('enforce');
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido «En ruta» de $10 por pago móvil a esa tasa, con su comprobante leído: Bs 3.600 a la cuenta de la empresa. */
function sinTasa236(float $rate): ReceiptCheck
{
    $order = PedidosBase::pedidoEn('En ruta', ['current_total_price' => 10]);
    DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => 'PAGOMOVIL', 'amount' => 10, 'rate' => $rate]);
    $check = CB::revision($order, 'pending');
    app(ReceiptChecker::class)->record($check, ['data' => CB::leido(['monto' => 3600])]);

    return $check->fresh();
}

describe('un pago en bolívares sin tasa (dinero-5)', function () {
    it('queda en «Revisar» con «No se pudo comparar el monto», sin venta guardada', function () {
        $check = sinTasa236(0);
        $issue = collect($check->issues)->firstWhere('code', 'amount_unknown');
        expect($check->status)->toBe(ReceiptCheck::WARNING)
            ->and($issue['level'])->toBe('warning')
            ->and($issue['text'])->toStartWith('No se pudo comparar el monto')
            ->and($issue['text'])->toContain('el pago por pago móvil no tiene tasa guardada')
            ->and($issue['text'])->toContain('cubra los $10.00 del pago, en bolívares')
            ->and(Order::find($check->order_id)->receipts_summary['bs'] ?? null)->toBeNull();
    });

    it('con la tasa guardada, se compara como siempre', function () {
        $check = sinTasa236(360);
        expect($check->status)->toBe(ReceiptCheck::OK)
            ->and(collect($check->issues)->firstWhere('code', 'amount_unknown'))->toBeNull()
            ->and((float) Order::find($check->order_id)->receipts_summary['bs']['venta'])->toBe(3600.0);
    });

    it('en «enforce» frena «Entregado» hasta que administración lo apruebe; aprobado, ya no', function () {
        $check = sinTasa236(0);
        $order = Order::find($check->order_id);
        $msg = app(ReceiptChecker::class)->deliveryBlockMessage($order);
        expect($msg)->toStartWith('No se puede entregar: No se pudo comparar el monto')
            ->and($msg)->toEndWith('Pide a administración que revise el monto y lo apruebe.')
            // el repartidor lee lo mismo (no tiene que borrar ni subir otra foto)
            ->and(app(ReceiptChecker::class)->deliveryBlockMessage($order, false))->toEndWith('Pide a administración que revise el monto y lo apruebe.')
            ->and(ReceiptChecker::blocksDelivery(ReceiptCheck::with('order')->find($check->id)))->toBeTrue();

        $check->forceFill(['reviewed_at' => now()])->save();
        expect(app(ReceiptChecker::class)->deliveryBlockMessage($order->fresh()))->toBeNull();
    });

    it('no le pide otra lectura a la IA (no ayudaría y costaría)', function () {
        expect(app(ReceiptChecker::class)->needsReread(sinTasa236(0)))->toBeFalse();
    });

    it('en «observe» solo avisa', function () {
        $check = sinTasa236(0);
        CB::modo('observe');
        expect(app(ReceiptChecker::class)->deliveryBlockMessage(Order::find($check->order_id)))->toBeNull();
    });
});

<?php

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase as CB;
use Tests\Support\PedidosBase;

// .234 (datos-3; dueño, 14/12/2026): borrar un comprobante deja rastro en el historial del pedido (quién, cuándo y qué
// había dicho la IA), también si no era el último; y un «No cuadra» o una copia de otro pago solo los borra el Admin.

beforeEach(function () {
    CB::esquema();
    PedidosBase::fingir();
    CB::modo('enforce');
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->gerente = PedidosBase::rol('Gerente', 'Geri', 2);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->agencia = PedidosBase::rol('Agencia', 'Rapidito', 10);
    $this->order = CB::pedido('Llamado 1', ['agent_id' => 7, 'agency_id' => 10]);
    $this->borrar = fn ($check) => $this->deleteJson("/api/orders/{$this->order->id}/payment-receipt/{$check->payment_receipt_id}");
    $this->rastro = fn () => DB::table('order_activity_logs')->where('action', 'receipt_deleted')->get();
});

it('la vendedora borra uno que solo avisa: queda quién, cuándo y lo que había dicho la IA', function () {
    Sanctum::actingAs($this->gigi);
    $check = CB::revision($this->order, 'warning', [CB::aviso('date', 'El comprobante es del 01/12/2026, de 14 días antes de subirlo.')],
        ['amount' => 800, 'currency' => 'VES', 'extracted' => json_encode(['banco_origen' => 'Banesco', 'referencia' => '123456789', 'fecha' => '2026-12-01'])]);
    ($this->borrar)($check)->assertOk();

    $log = ($this->rastro)()->first();
    expect(($this->rastro)())->toHaveCount(1)
        ->and($log->user_id)->toBe(7)
        ->and($log->description)->toContain('Borró el comprobante «captura.jpg» (subido el ')
        ->toContain('La IA había dicho: Verificado con dudas (pago móvil). El comprobante es del 01/12/2026')
        ->toContain('Leído: Bs. 800,00 · Banesco · Ref. 123456789 · 01/12/2026.')
        ->and(json_decode($log->properties, true)['check']['status'])->toBe('warning')
        ->and(DB::table('payment_receipts')->count())->toBe(0);
});

it('«No cuadra» y la copia de otro pago: la vendedora, la agencia y el Gerente no (403, sin rastro); el Admin sí', function () {
    $fail = CB::revision($this->order, 'fail', [CB::aviso('amount', 'Monto insuficiente…', 'fail')], ['duplicate_reason' => 'exact_file_hash']);
    $copy = CB::revision($this->order, 'warning', [CB::aviso('duplicate', 'Posible duplicado — requiere revisión: la orden #1002…')], ['duplicate_reason' => 'possible_same_reference']);

    Sanctum::actingAs($this->gigi);
    expect(($this->borrar)($fail)->assertForbidden()->json('message'))->toContain('solo el Admin lo puede borrar');
    DB::table('internal_conversations')->delete(); // la agencia sin chats pendientes (agency.gate)
    Sanctum::actingAs($this->agencia);
    ($this->borrar)($copy)->assertForbidden();
    Sanctum::actingAs($this->gerente);
    ($this->borrar)($fail)->assertForbidden();
    expect(($this->rastro)())->toHaveCount(0)
        ->and(DB::table('payment_receipts')->count())->toBe(2);

    Sanctum::actingAs($this->admin);
    ($this->borrar)($fail)->assertOk();
    expect(json_decode(($this->rastro)()->first()->properties, true)['check']['duplicate_reason'])->toBe('exact_file_hash');
});

it('el repetido en la misma orden sí lo borra la vendedora; y borrar uno que no es el último también deja rastro', function () {
    Sanctum::actingAs($this->gigi);
    $first = CB::revision($this->order, 'ok');
    $repeated = CB::revision($this->order, 'warning', [CB::aviso('duplicate', 'Este comprobante está repetido en la orden (misma referencia); cuenta una sola vez.')]);
    ($this->borrar)($first)->assertOk(); // no era el último
    ($this->borrar)($repeated)->assertOk();
    expect(($this->rastro)())->toHaveCount(2);
});

it('sin revisión de la IA, o todavía revisándose, también lo dice', function () {
    Sanctum::actingAs($this->gigi);
    $receipt = DB::table('payment_receipts')->insertGetId(['order_id' => $this->order->id, 'path' => 'payment_receipts/viejo.jpg', 'original_name' => 'viejo.jpg',
        'created_at' => now(), 'updated_at' => now()]);
    $this->deleteJson("/api/orders/{$this->order->id}/payment-receipt/{$receipt}")->assertOk();
    $pending = CB::revision($this->order, 'pending');
    ($this->borrar)($pending)->assertOk();

    expect(($this->rastro)()->pluck('description')->all())->sequence(
        fn ($d) => $d->toEndWith('No tenía revisión de la IA.'),
        fn ($d) => $d->toEndWith('La IA todavía lo estaba revisando.'),
    );
});

// Plan «.234» (tienda-4): la foto que el cliente mandó al reenviar el formulario queda en los comprobantes, pero no abre el
// candado de «Entregado»: al borrar otro comprobante, orders.payment_receipt no pasa a ella
function reenvio234($order, string $path = 'payment_receipts/reenvio.jpg'): int
{
    $id = DB::table('payment_receipts')->insertGetId(['order_id' => $order->id, 'path' => $path, 'original_name' => 'comprobante-WEB-1-2.jpg',
        'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute()]);
    DB::table('order_activity_logs')->insert(['order_id' => $order->id, 'action' => 'storefront_changed', 'description' => 'El cliente volvió a enviar el formulario…',
        'properties' => json_encode(['minutes' => 3, 'changes' => [App\Services\Storefront\StorefrontOrders::RECEIPT_CHANGE], 'receipt_id' => $id, 'warning' => true]),
        'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

it('Plan «.234»: la agencia borra su foto del cobro y solo queda la del reenvío del formulario: el candado de «Entregado» queda cerrado', function () {
    $cobro = CB::revision($this->order, 'ok');
    $foto = reenvio234($this->order);
    Sanctum::actingAs($this->gigi);
    ($this->borrar)($cobro)->assertOk();

    expect(DB::table('orders')->where('id', $this->order->id)->value('payment_receipt'))->toBeNull()
        ->and(DB::table('payment_receipts')->pluck('id')->all())->toBe([$foto]);
});

it('Plan «.234»: si queda otro comprobante del pedido, el candado pasa a ese (como antes), no a la foto del reenvío', function () {
    $uno = CB::revision($this->order, 'ok');
    $otro = CB::revision($this->order, 'ok');
    reenvio234($this->order);
    Sanctum::actingAs($this->gigi);
    ($this->borrar)($otro)->assertOk();

    expect(DB::table('orders')->where('id', $this->order->id)->value('payment_receipt'))
        ->toBe(DB::table('payment_receipts')->where('id', $uno->payment_receipt_id)->value('path'));
});

it('en una orden entregada, la vendedora no borra (como antes)', function () {
    $delivered = CB::pedido('Entregado', ['agent_id' => 7]);
    $check = CB::revision($delivered, 'warning', [CB::aviso('date', 'El comprobante es del…')]);
    Sanctum::actingAs($this->gigi);
    $this->deleteJson("/api/orders/{$delivered->id}/payment-receipt/{$check->payment_receipt_id}")->assertForbidden()
        ->assertJson(['message' => 'No se puede modificar una orden entregada.']);
});

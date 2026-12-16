<?php

use App\Models\WhatsappMessage;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\PedidosBase;

// negocio-3 (dueño, 14/12/2026): arriba del chat de «WhatsApp CRM», debajo del nombre, la línea con los otros pedidos del cliente
// y, si rechazó en la puerta, el aviso. No cuenta su último pedido (el del chat), salvo que sea un cambio o una devolución. Un
// lead sin pedidos no trae nada. En una base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 12:00:00');
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
});

afterEach(fn () => Carbon::setTestNow());

function chatHistorial($test, int $clientId): ?array
{
    Sanctum::actingAs($test->gigi);

    return collect($test->getJson('/api/whatsapp-crm/conversations')->assertOk()->json('data'))->firstWhere('client_id', $clientId)['history'] ?? null;
}

it('sin contar el pedido del chat: 1 entregado y 2 rechazados, con el aviso', function () {
    ChatsBase::cliente(1, 7);
    ChatsBase::pedido(101, 1, 7, 'Entregado');
    ChatsBase::pedido(102, 1, 8, 'Rechazado');
    ChatsBase::pedido(103, 1, 7, 'Rechazado');
    ChatsBase::pedido(104, 1, 7, 'Llamado 1'); // el último: el del chat
    ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-16 11:00:00', ['order_id' => 104]);

    expect(chatHistorial($this, 1))->toMatchArray([
        'text' => '3 pedidos antes: 1 entregado, 2 rechazados en la puerta',
        'warning' => 'Rechazó en la puerta 2 veces. Confirma bien antes de enviarlo o pídele el pago por adelantado.',
    ]);
});

it('si el último pedido es un cambio, cuenta todos los normales', function () {
    ChatsBase::cliente(2, 7, '+584129999999');
    ChatsBase::pedido(201, 2, 7, 'Rechazado');
    ChatsBase::pedido(202, 2, 7, 'Entregado');
    ChatsBase::pedido(203, 2, 7, 'Llamado 1', ['is_exchange' => true]);
    ChatsBase::mensaje(2, true, WhatsappMessage::TYPE_INCOMING, '2026-12-16 11:00:00', ['order_id' => 203]);

    expect(chatHistorial($this, 2)['text'])->toBe('2 pedidos antes: 1 entregado, 1 rechazado en la puerta');
});

it('un lead sin pedidos, o con un solo pedido, no trae nada', function () {
    ChatsBase::cliente(3, 7, '+584128888888');
    ChatsBase::mensaje(3, true, WhatsappMessage::TYPE_INCOMING, '2026-12-16 11:00:00');
    ChatsBase::cliente(4, 7, '+584127777777');
    ChatsBase::pedido(401, 4, 7, 'Llamado 1');
    ChatsBase::mensaje(4, true, WhatsappMessage::TYPE_INCOMING, '2026-12-16 11:00:00', ['order_id' => 401]);

    expect(chatHistorial($this, 3))->toBeNull()
        ->and(chatHistorial($this, 4))->toBeNull();
});

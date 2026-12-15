<?php

use App\Models\WhatsappMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// Chats de WhatsApp (plan .232, whatsapp-10; dueño, 14/12/2026): «El aviso de la ventana de 24 h no se actualiza». El servidor
// dice que se cerró la ventana (window_closed) para que la pantalla pase a «24h vencida» y deje el texto en el cuadro. La
// pantalla (CrmChatArea) no tiene pruebas automáticas: la lista de pruebas a mano del plan la cubre. En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 12:00:00');
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    ClienteBase::meta();
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    ChatsBase::cliente(1, 7);
    ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-14 11:00:00');
    Sanctum::actingAs($this->gigi);
});

afterEach(fn () => Carbon::setTestNow());

it('con la ventana cerrada (hace 25 horas) el texto libre no sale y la respuesta lo dice', function () {
    DB::table('clients')->where('id', 1)->update(['last_whatsapp_received_at' => now()->subHours(25)]);

    $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => 'hola'])->assertForbidden()
        ->assertJsonPath('message', 'Ventana de 24 horas cerrada. Usa una plantilla oficial.')
        ->assertJsonPath('window_closed', true);

    expect(WhatsappMessage::where('body', 'hola')->exists())->toBeFalse();
});

it('con la ventana abierta (hace 23 horas) sale', function () {
    DB::table('clients')->where('id', 1)->update(['last_whatsapp_received_at' => now()->subHours(23)]);

    $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => 'hola'])->assertCreated()->assertJsonPath('status', 'sent');
});

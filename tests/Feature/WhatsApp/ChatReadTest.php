<?php

use App\Events\OrderUpdated;
use App\Events\WhatsappChatRead;
use App\Events\WhatsappMessageReceived;
use App\Models\WhatsappMessage;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// Chats de WhatsApp (plan .232, whatsapp-12; dueño, 14/12/2026): «Cuando el dueño mira un chat, la vendedora pierde el «sin
// leer»». Solo la dueña del chat lo marca leído al abrirlo; el Admin, el Gerente, el Master y la líder que solo miran no se lo
// quitan. Contestar (desde «WhatsApp CRM» o desde el chat del pedido) sí lo deja leído para todas, con el aviso en vivo a la
// lista y al botón verde de «Órdenes». Lo privado de la .229 (la agencia no se entera de cuándo se habla con el cliente
// después de «¿Te lo entregaron?») no manda OrderUpdated. En la base en memoria; Meta de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    Event::fake([OrderUpdated::class, WhatsappMessageReceived::class, WhatsappChatRead::class]);
    ClienteBase::meta();
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->gerente = PedidosBase::rol('Gerente', 'Gera', 2);
    $this->master = PedidosBase::rol('Master', 'Mia', 3);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->lider = PedidosBase::rol('Vendedor', 'Carla', 8);
    PedidosBase::grupo($this->lider, [$this->gigi]);
    // el cliente 1 de Gigi, con su pedido abierto y 2 mensajes sin leer (la ventana de 24 h abierta)
    ChatsBase::cliente(1, 7);
    DB::table('clients')->where('id', 1)->update(['last_whatsapp_received_at' => '2026-12-15 09:05:00']);
    ChatsBase::pedido(10, 1, 7, 'Llamado 1', ['agency_id' => 4]);
    ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-15 09:00:00', ['order_id' => 10]);
    ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-15 09:05:00', ['order_id' => 10]);
});

afterEach(fn () => Carbon::setTestNow());

function crSinLeer(): int
{
    return WhatsappMessage::where('client_id', 1)->where('is_from_client', true)->where('status', '!=', 'read')->count();
}

describe('abrir el chat en «WhatsApp CRM»', function () {
    it('la vendedora dueña lo abre: queda leído', function () {
        Sanctum::actingAs($this->gigi);

        $this->postJson('/api/whatsapp-crm/conversations/1/read')->assertOk()->assertJsonPath('marked', true);

        expect(crSinLeer())->toBe(0);
        Event::assertDispatched(WhatsappChatRead::class, fn ($e) => $e->agentId === 7);
    });

    it('el Admin, el Gerente y el Master solo miran: sigue sin leer para la vendedora, sin aviso', function () {
        foreach ([$this->admin, $this->gerente, $this->master] as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/whatsapp-crm/conversations/1/read')->assertOk()->assertJsonPath('marked', false)
                ->assertJsonPath('message', 'Solo miraste el chat: sigue sin leer para su vendedora.');
        }

        expect(crSinLeer())->toBe(2);
        Event::assertNotDispatched(WhatsappChatRead::class);
    });

    it('la líder que mira el chat de una vendedora de su grupo tampoco se lo quita', function () {
        Sanctum::actingAs($this->lider);

        $this->postJson('/api/whatsapp-crm/conversations/1/read')->assertOk()->assertJsonPath('marked', false);

        expect(crSinLeer())->toBe(2);
    });

    it('si el Admin es la dueña (un lead que le tocó en el roster), sí lo marca', function () {
        ChatsBase::cliente(2, 1, '+584149990000', 'Lead Dos');
        ChatsBase::mensaje(2, true, WhatsappMessage::TYPE_INCOMING, '2026-12-15 09:30:00');
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/whatsapp-crm/conversations/2/read')->assertOk()->assertJsonPath('marked', true);

        expect(WhatsappMessage::where('client_id', 2)->value('status'))->toBe('read');
    });
});

describe('contestar', function () {
    it('el Admin contesta desde «WhatsApp CRM»: queda leído para todas, con el aviso a la dueña y el del pedido', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => 'Hola, ya te atiendo'])->assertCreated();

        expect(crSinLeer())->toBe(0);
        Event::assertDispatched(WhatsappChatRead::class, fn ($e) => $e->agentId === 7 && $e->clientId === 1);
        Event::assertDispatched(OrderUpdated::class, fn ($e) => $e->order->id === 10);
    });

    it('si no había nada sin leer, no manda el aviso de leído', function () {
        WhatsappMessage::where('client_id', 1)->update(['status' => 'read']);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => 'Hola'])->assertCreated();

        Event::assertNotDispatched(WhatsappChatRead::class);
    });

    it('desde el chat del pedido: contestar también deja leído para todas', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/orders/10/whatsapp-messages', ['body' => 'Hola desde el pedido'])->assertCreated();

        expect(crSinLeer())->toBe(0);
        Event::assertDispatched(WhatsappChatRead::class, fn ($e) => $e->agentId === 7);
        Event::assertDispatched(OrderUpdated::class, fn ($e) => $e->order->id === 10);
    });

    it('lo privado de la .229: después de «¿Te lo entregaron?» no sale OrderUpdated (también llega a la agencia)', function () {
        Setting::set(ClientTemplates::SWITCH_QUESTION, '2026-12-15 08:00:00');
        DB::table('delivery_checks')->insert(['order_id' => 10, 'status' => 'sent', 'trigger' => 'Cancelado', 'phone' => '+584121234567',
            'sent_at' => '2026-12-15 08:30:00', 'due_at' => '2026-12-15 08:30:00', 'triggered_at' => '2026-12-15 07:00:00',
            'created_at' => now(), 'updated_at' => now()]);
        expect(DeliveryQuestion::isPrivate(new WhatsappMessage(['order_id' => 10, 'client_id' => 1, 'sent_at' => now()])))->toBeTrue();
        Sanctum::actingAs($this->gigi);

        $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => 'Hola, ¿nos ayudas con el capture?'])->assertCreated();

        expect(crSinLeer())->toBe(0);
        Event::assertDispatched(WhatsappChatRead::class);
        Event::assertNotDispatched(OrderUpdated::class);
    });
});

describe('abrir el chat del pedido', function () {
    it('el Admin solo mira: siguen sin leer y no hay OrderUpdated; la vendedora del pedido sí lo marca', function () {
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/orders/10/read-whatsapp')->assertOk()->assertJsonPath('marked', false);
        expect(crSinLeer())->toBe(2);
        Event::assertNotDispatched(OrderUpdated::class);

        Sanctum::actingAs($this->gigi);
        $this->putJson('/api/orders/10/read-whatsapp')->assertOk()->assertJsonPath('marked', true);
        expect(crSinLeer())->toBe(0);
        Event::assertDispatched(OrderUpdated::class);
    });
});

<?php

use App\Events\WhatsappChatRead;
use App\Events\WhatsappMessageReceived;
use App\Models\Client;
use App\Models\Order;
use App\Models\WhatsappChatHandoff;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\ChatOwner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// Chats de WhatsApp (plan .232, whatsapp-1; dueño, 14/12/2026): «Un cliente que ya compró no se puede pasar a otra vendedora».
// «Reasignar Agente» le da el CHAT a otra aunque el pedido esté cerrado (el pedido y su comisión siguen con la anterior), el
// cliente de una vendedora desactivada pasa a otra del turno cuando escribe, y la dueña del chat es la misma en la lista, en el
// aviso en vivo y en el leído (WhatsApp\ChatOwner). En la base en memoria; Meta de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    ClienteBase::meta();
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->ana = PedidosBase::rol('Vendedor', 'Ana', 2);   // la vendedora A
    $this->bea = PedidosBase::rol('Vendedor', 'Bea', 3);   // la vendedora B
    $this->cata = PedidosBase::rol('Vendedor', 'Cata', 4); // la vendedora C
    $this->dora = PedidosBase::rol('Vendedor', 'Dora', 5);
    $this->lider = PedidosBase::rol('Vendedor', 'Lidia', 6);
    PedidosBase::grupo($this->lider, [$this->ana]);
});

afterEach(fn () => Carbon::setTestNow());

/** El cliente 1 con un solo pedido, el 10, Entregado, de Ana, y un mensaje suyo. */
function coEntregado(): void
{
    ChatsBase::cliente(1, 2);
    ChatsBase::pedido(10, 1, 2, 'Entregado');
    ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-15 09:00:00', ['order_id' => 10]);
}

function coTotal($test, $user): int
{
    Sanctum::actingAs($user);

    return (int) $test->getJson('/api/whatsapp-crm/conversations')->assertOk()->json('total');
}

describe('«Reasignar Agente»', function () {
    it('con el pedido cerrado le da el chat a la nueva: ella lo ve, la anterior no, y el pedido sigue siendo de la anterior', function () {
        coEntregado();
        Sanctum::actingAs($this->admin);

        $r = $this->postJson('/api/whatsapp-crm/conversations/1/assign', ['agent_id' => 3])->assertOk();

        expect($r->json('message'))->toBe('Listo: el chat de Ana Pérez ahora es de Bea.')
            ->and((int) DB::table('clients')->where('id', 1)->value('chat_agent_id'))->toBe(3)
            ->and((int) Order::find(10)->agent_id)->toBe(2)
            ->and(coTotal($this, $this->bea))->toBe(1)
            ->and(coTotal($this, $this->ana))->toBe(0);
        $h = WhatsappChatHandoff::sole();
        expect($h->reason)->toBe('manual')->and($h->from_agent_id)->toBe(2)->and($h->to_agent_id)->toBe(3)->and($h->by_user_id)->toBe(1);
    });

    it('con el último pedido abierto, el pedido también pasa y el chat sigue al pedido (sin dueña puesta)', function () {
        ChatsBase::cliente(1, 2);
        ChatsBase::pedido(11, 1, 2, 'Llamado 1');
        ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-15 09:00:00', ['order_id' => 11]);
        Sanctum::actingAs($this->admin);

        $r = $this->postJson('/api/whatsapp-crm/conversations/1/assign', ['agent_id' => 3])->assertOk();

        expect((int) Order::find(11)->agent_id)->toBe(3)
            ->and(DB::table('clients')->where('id', 1)->value('chat_agent_id'))->toBeNull()
            ->and($r->json('message'))->toBe('Listo: el chat de Ana Pérez ahora es de Bea. También su pedido #11.')
            ->and(coTotal($this, $this->bea))->toBe(1);
    });

    it('si ese pedido abierto estaba en «Nuevo», pasa a «Asignado a vendedor» (la regla de la .222)', function () {
        ChatsBase::cliente(1, null);
        ChatsBase::pedido(12, 1, null, 'Nuevo');
        ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-15 09:00:00', ['order_id' => 12]);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/whatsapp-crm/conversations/1/assign', ['agent_id' => 3])->assertOk();

        expect(Order::find(12)->status->description)->toBe('Asignado a vendedor')->and((int) Order::find(12)->agent_id)->toBe(3);
    });

    it('un pedido más viejo que siga abierto se queda con su vendedora (el dueño decidió sobre el chat)', function () {
        ChatsBase::cliente(1, 2);
        ChatsBase::pedido(13, 1, 2, 'Llamado 1');
        ChatsBase::pedido(14, 1, 2, 'Entregado');
        ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-15 09:00:00', ['order_id' => 14]);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/whatsapp-crm/conversations/1/assign', ['agent_id' => 3])->assertOk();

        expect((int) Order::find(13)->agent_id)->toBe(2)
            ->and((int) DB::table('clients')->where('id', 1)->value('chat_agent_id'))->toBe(3)
            ->and(coTotal($this, $this->bea))->toBe(1);
    });

    it('nunca a una cuenta desactivada', function () {
        coEntregado();
        ChatsBase::desactivar($this->bea);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/whatsapp-crm/conversations/1/assign', ['agent_id' => 3])->assertStatus(422)
            ->assertJsonPath('message', 'Esa cuenta está desactivada: elige otra vendedora.');
        expect(WhatsappChatHandoff::count())->toBe(0);
    });

    it('después, un pedido nuevo con otra vendedora vuelve a mandar: el chat pasa a ella', function () {
        coEntregado();
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/whatsapp-crm/conversations/1/assign', ['agent_id' => 3])->assertOk();

        Order::create(['order_id' => 15, 'name' => '#15', 'client_id' => 1, 'agent_id' => 4, 'shop_id' => 1,
            'status_id' => PedidosBase::estado('Asignado a vendedor'), 'current_total_price' => 25]);

        expect(DB::table('clients')->where('id', 1)->value('chat_agent_id'))->toBeNull()
            ->and(coTotal($this, $this->cata))->toBe(1)
            ->and(coTotal($this, $this->bea))->toBe(0);
    });

    it('y si a un pedido del cliente le cambian la vendedora, también (regla 3)', function () {
        ChatsBase::cliente(1, 2);
        ChatsBase::pedido(16, 1, null, 'Nuevo');
        ChatsBase::pedido(17, 1, 2, 'Entregado');
        ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, '2026-12-15 09:00:00', ['order_id' => 17]);
        DB::table('clients')->where('id', 1)->update(['chat_agent_id' => 3]);

        Order::find(16)->update(['agent_id' => 5]);

        expect(DB::table('clients')->where('id', 1)->value('chat_agent_id'))->toBeNull();
    });

    it('«Ver Orden»: la nueva dueña no abre el pedido cerrado de otra; el Admin y la líder del grupo de la anterior sí', function () {
        coEntregado();
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/whatsapp-crm/conversations/1/assign', ['agent_id' => 3])->assertOk();

        $canOpen = function ($user, array $query = []) {
            Sanctum::actingAs($user);

            return $this->getJson('/api/whatsapp-crm/conversations?' . http_build_query($query))->assertOk()->json('data.0.order.can_open');
        };
        expect($canOpen($this->bea))->toBeFalse()
            ->and($canOpen($this->admin))->toBeTrue();
        // la líder de Ana ya no lo ve en su grupo (es de Bea)
        Sanctum::actingAs($this->lider);
        expect($this->getJson('/api/whatsapp-crm/conversations?scope=group')->json('total'))->toBe(0);

        // con la dueña del grupo (sin reasignar), la líder sí lo abre
        DB::table('clients')->where('id', 1)->update(['chat_agent_id' => null]);
        expect($canOpen($this->lider, ['scope' => 'group']))->toBeTrue();
    });

    it('la tarjeta dice la dueña del chat', function () {
        coEntregado();
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/whatsapp-crm/conversations/1/assign', ['agent_id' => 3])->assertOk();

        $row = $this->getJson('/api/whatsapp-crm/conversations')->json('data.0');
        expect($row['chat_agent_id'])->toBe(3)->and($row['chat_agent_name'])->toBe('Bea')->and($row['order']['agent_name'])->toBe('Ana');
    });
});

describe('la vendedora desactivada', function () {
    it('el cliente que ya compró con ella pasa a otra del turno cuando escribe', function () {
        coEntregado();
        ChatsBase::desactivar($this->ana);
        ChatsBase::jornada([$this->bea]);

        $this->postJson('/api/whatsapp/webhook', ChatsBase::texto())->assertOk();

        $client = DB::table('clients')->where('id', 1)->first();
        expect((int) $client->chat_agent_id)->toBe(3)->and((int) $client->agent_id)->toBe(3);
        $h = WhatsappChatHandoff::sole();
        expect($h->reason)->toBe('deactivated')->and($h->from_agent_id)->toBe(2)->and($h->to_agent_id)->toBe(3);
    });

    it('con todo cerrado espera (lo reparte el sistema al abrir)', function () {
        coEntregado();
        ChatsBase::desactivar($this->ana);

        $this->postJson('/api/whatsapp/webhook', ChatsBase::texto())->assertOk();

        expect(DB::table('clients')->where('id', 1)->value('chat_agent_id'))->toBeNull()->and(WhatsappChatHandoff::count())->toBe(0);
    });

    it('con su vendedora activa y clients.agent_id desincronizado, el mensaje no cambia nada', function () {
        coEntregado();
        DB::table('clients')->where('id', 1)->update(['agent_id' => null]);
        ChatsBase::jornada([$this->bea]);

        $this->postJson('/api/whatsapp/webhook', ChatsBase::texto())->assertOk();

        expect(WhatsappChatHandoff::count())->toBe(0)->and(DB::table('clients')->where('id', 1)->value('agent_id'))->toBeNull();
    });

    it('un lead sin pedidos recibe una por turnos (sin dueña puesta) y queda anotado como «lead»', function () {
        ChatsBase::jornada([$this->bea, $this->dora]);

        $this->postJson('/api/whatsapp/webhook', ChatsBase::texto('Hola', '584149998877'))->assertOk();

        $client = Client::where('phone', '+584149998877')->sole();
        expect($client->agent_id)->toBe(3)->and($client->chat_agent_id)->toBeNull()
            ->and(WhatsappChatHandoff::sole()->reason)->toBe('lead');
    });

    it('un lead sin pedidos cuya vendedora está desactivada también es «lead», no «deactivated»', function () {
        ChatsBase::cliente(1, 2);
        ChatsBase::desactivar($this->ana);
        ChatsBase::jornada([$this->bea]);

        $this->postJson('/api/whatsapp/webhook', ChatsBase::texto())->assertOk();

        expect((int) DB::table('clients')->where('id', 1)->value('agent_id'))->toBe(3)
            ->and(WhatsappChatHandoff::sole()->reason)->toBe('lead');
    });
});

describe('la misma dueña en todos lados', function () {
    it('el aviso en vivo va a la dueña del chat, aunque clients.agent_id esté desincronizado', function () {
        coEntregado();
        DB::table('clients')->where('id', 1)->update(['agent_id' => 5]);
        $msg = WhatsappMessage::where('client_id', 1)->first();

        expect((new WhatsappMessageReceived($msg->fresh()))->broadcastWith()['message']['agent_id'])->toBe(2);

        DB::table('clients')->where('id', 1)->update(['chat_agent_id' => 3]);
        expect((new WhatsappMessageReceived($msg->fresh()))->broadcastWith()['message']['agent_id'])->toBe(3);
    });

    it('cuando la dueña abre el chat, el aviso de leído va a ella', function () {
        coEntregado();
        DB::table('clients')->where('id', 1)->update(['chat_agent_id' => 3, 'agent_id' => 5]);
        Event::fake([WhatsappChatRead::class]);
        Sanctum::actingAs($this->bea);

        $this->postJson('/api/whatsapp-crm/conversations/1/read')->assertOk()->assertJsonPath('marked', true);

        Event::assertDispatched(WhatsappChatRead::class, fn ($e) => $e->agentId === 3 && $e->clientId === 1);
    });

    it('ChatOwner::of: la puesta, si no la del último pedido con vendedora (aunque uno más nuevo no tenga), si no la del lead', function () {
        ChatsBase::cliente(1, 5);
        expect(ChatOwner::of(Client::find(1)))->toBe(5);
        ChatsBase::pedido(20, 1, 2, 'Entregado');
        ChatsBase::pedido(21, 1, null, 'Nuevo');
        expect(ChatOwner::of(Client::find(1)))->toBe(2);
        DB::table('clients')->where('id', 1)->update(['chat_agent_id' => 3]);
        expect(ChatOwner::of(Client::find(1)))->toBe(3);
    });
});

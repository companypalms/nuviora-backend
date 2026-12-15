<?php

use App\Models\Client;
use App\Models\WhatsappMessage;
use App\Services\Orders\OrderIntake;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\PedidosBase;

// Chats de WhatsApp (plan .232, whatsapp-4; dueño, 14/12/2026): «Un pedido hecho a mano crea un cliente repetido». El pedido a
// mano busca al cliente por los últimos 10 dígitos del teléfono (como el mensaje que llega, Shopify y el formulario): si esa
// persona ya escribió por WhatsApp, el pedido queda con ese mismo cliente, y sus respuestas y su ubicación llegan al pedido. Si
// dos clientes comparten los 10 dígitos, el más viejo (también en el mensaje que llega). En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    $this->vendedora = PedidosBase::rol('Vendedor', 'Gigi', 7);
});

afterEach(fn () => Carbon::setTestNow());

describe('Client::byPhone', function () {
    it('«04121234567» encuentra al lead +584121234567', function () {
        ChatsBase::cliente(1, null, '+584121234567', '📱 Lead 4121234567');

        expect(Client::byPhone('04121234567')?->id)->toBe(1)
            ->and(Client::byPhone('0412-123.45.67')?->id)->toBe(1);
    });

    it('con dos clientes que terminan igual, el más viejo', function () {
        ChatsBase::cliente(1, null, '+584121234567');
        ChatsBase::cliente(2, null, '04121234567');

        expect(Client::byPhone('+58 412 1234567')?->id)->toBe(1);
    });

    it('con menos de 7 dígitos, ninguno', function () {
        ChatsBase::cliente(1, null, '+584120012345');

        expect(Client::byPhone('12345'))->toBeNull()->and(Client::byPhone(null))->toBeNull();
    });
});

it('el mensaje que llega con dos clientes repetidos cae en el más viejo', function () {
    ChatsBase::cliente(1, 7, '+584121234567');
    ChatsBase::cliente(2, 7, '04121234567');

    $this->postJson('/api/whatsapp/webhook', ChatsBase::texto('Hola', '584121234567', 'wamid.R1'))->assertOk();

    expect(WhatsappMessage::where('message_id', 'wamid.R1')->value('client_id'))->toBe(1);
});

it('el pedido a mano de la vendedora para alguien que ya escribió queda con ese cliente y su nombre real', function () {
    ChatsBase::cliente(1, null, '+584121234567', '📱 Lead 4121234567');
    Schema::table('products', fn ($t) => [$t->string('product_id')->nullable(), $t->string('sku')->nullable(), $t->string('image')->nullable()]);
    Schema::table('order_products', fn ($t) => [$t->string('product_number')->nullable(), $t->string('name')->nullable(),
        $t->string('sku')->nullable(), $t->string('image')->nullable()]);
    DB::table('products')->insert(['id' => 50, 'name' => 'Solo Brillo', 'title' => 'Solo Brillo', 'showable_name' => 'Solo Brillo', 'price' => 20]);
    $this->mock(OrderIntake::class)->shouldReceive('finish')->once();
    Sanctum::actingAs($this->vendedora);

    $this->postJson('/api/orders', ['client_name' => 'María Pérez', 'client_phone' => '04121234567', 'client_province' => 'Caracas',
        'client_address' => 'Av. Principal', 'products' => [['id' => 50, 'quantity' => 1, 'price' => 20]]])->assertOk()->assertJsonPath('status', true);

    expect(Client::count())->toBe(1)
        ->and((int) DB::table('orders')->value('client_id'))->toBe(1)
        ->and(Client::find(1)->first_name)->toBe('María Pérez')
        ->and(Client::find(1)->phone)->toBe('+584121234567');
});

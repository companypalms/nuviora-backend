<?php

use App\Models\Client;
use App\Models\InventoryAuditLog;
use App\Models\OrderActivityLog;
use App\Models\OrderUpdate;
use App\Models\Setting;
use App\Models\StoreChatCallback;
use App\Models\StoreChatConversation;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\MetaWorkNotification;
use App\Notifications\StoreChatQuestionNotification;
use App\Services\Business\Holidays;
use App\Services\Clients\ClientTemplates;
use App\Services\StoreChat\StoreChat;
use App\Services\StoreChat\StoreChatCallbacks;
use App\Services\StoreChat\StoreChatRules;
use App\Services\StoreChat\StoreChatWhatsapp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// El chat en las landings, paso 3 (dueño 15/12/2026, pregunta 2, la A): lo que el chat no sabe, por WhatsApp. El cliente de la
// tienda que deja su celular recibe la plantilla duda_del_chat (solo con el producto) con la tienda abierta, una sola vez; lo
// atiende la vendedora del turno cuando contesta. Con un pedido abierto, la nota va a su pedido; si ese día ya se le escribió,
// la duda va a su chat; lo que no sale vuelve al dueño. Nace apagado, con su interruptor y la auditoría.
// En una base en memoria; Meta (WhatsApp) es de mentira (Http::fake): nunca la base local ni Meta de verdad.

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->string('surnames')->default('');
        $t->string('phone')->default('');
        $t->string('address')->default('');
        $t->string('email')->unique();
        $t->string('password');
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('clients', function ($t) {
        $t->id();
        foreach (['first_name', 'last_name', 'phone', 'email'] as $c) {
            $t->string($c)->nullable();
        }
        $t->unsignedBigInteger('customer_id')->nullable();
        $t->unsignedBigInteger('customer_number')->nullable();
        $t->unsignedBigInteger('agent_id')->nullable();
        $t->unsignedBigInteger('chat_agent_id')->nullable();
        $t->timestamp('last_whatsapp_received_at')->nullable();
        $t->timestamp('last_interaction_at')->nullable();
        $t->timestamps();
    });
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('status_id'),
        $t->unsignedBigInteger('agent_id')->nullable(), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->json('properties')->nullable(), $t->timestamps()]);
    Schema::create('order_updates', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id'), $t->text('message'),
        $t->string('image_path')->nullable(), $t->timestamps()]);
    Schema::create('whatsapp_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('client_id')->nullable(),
        $t->string('message_id')->nullable(), $t->text('body'), $t->boolean('is_from_client'), $t->string('message_type')->default('outgoing_agent_message'),
        $t->string('template_name', 120)->nullable(), $t->string('status')->default('sent'), $t->integer('error_code')->nullable(),
        $t->string('error_reason', 500)->nullable(), $t->json('media')->nullable(), $t->boolean('auto_reply')->default(false), $t->timestamp('sent_at')->nullable(), $t->timestamps()]);
    Schema::create('whatsapp_conversations', fn ($t) => [$t->id(), $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('agent_id')->nullable(),
        $t->string('status')->default('open'), $t->timestamps()]);
    Schema::create('business_days', fn ($t) => [$t->id(), $t->unsignedBigInteger('shop_id'), $t->date('date'), $t->dateTime('open_at')->nullable(),
        $t->dateTime('close_at')->nullable(), $t->timestamps()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'),
        $t->string('entity_type')->nullable(), $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(),
        $t->text('reason')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_11_18_150000_create_store_chat_tables.php'))->up();
    (require database_path('migrations/2026_11_18_180000_create_store_chat_callbacks.php'))->up();
    (require database_path('migrations/2026_12_15_235800_create_whatsapp_opt_outs.php'))->up();
    (require database_path('migrations/2026_12_16_160000_store_chat_callbacks_whatsapp.php'))->up();

    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 2, 'description' => 'Gerente'], ['id' => 3, 'description' => 'Vendedor']]);
    $this->owner = User::forceCreate(['names' => 'Dueño', 'email' => 'd@test', 'password' => 'x', 'role_id' => 1]);
    $this->manager = User::forceCreate(['names' => 'Gerente', 'email' => 'g@test', 'password' => 'x', 'role_id' => 2]);
    $this->seller = User::forceCreate(['names' => 'Carla', 'email' => 'v@test', 'password' => 'x', 'role_id' => 3]);
    DB::table('products')->insert(['id' => 1, 'title' => 'Solo Brillo', 'showable_name' => 'Solo Brillo®']);
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Nuevo'], ['id' => 2, 'description' => 'Entregado'], ['id' => 3, 'description' => 'Cancelado']]);
    Holidays::forget();

    // miércoles 16/12/2026 a las 10:00 (hora de Venezuela), con la jornada abierta
    $this->travelTo(Carbon::parse('2026-12-16 10:00:00', 'America/Caracas'));
    $this->open = fn () => DB::table('business_days')->insert(['shop_id' => 1, 'date' => now()->toDateString(), 'open_at' => now()->startOfDay()->setTime(8, 0)]);
    ($this->open)();

    // Meta de mentira: la plantilla según $this->meta (APPROVED, PENDING… o null: no existe; 'caida': Meta no contesta) y cada
    // mensaje que sale con su número; $this->reject hace que Meta lo rechace
    $this->meta = 'APPROVED';
    $this->reject = null;
    $this->sent = 0;
    config(['services.whatsapp.access_token' => 'token-de-prueba', 'services.whatsapp.phone_number_id' => 'P1', 'services.whatsapp.waba_id' => 'W1']);
    Http::fake([
        'graph.facebook.com/v21.0/W1/message_templates*' => function () {
            if ($this->meta === 'caida') {
                return Http::response(['error' => ['message' => 'Meta no contesta']], 503);
            }

            return Http::response(['data' => $this->meta === null ? [] : [['name' => StoreChatWhatsapp::TEMPLATE, 'status' => $this->meta, 'language' => 'es',
                'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => StoreChatWhatsapp::TEXT]], 'id' => 'T1']]]);
        },
        'graph.facebook.com/v21.0/P1/messages' => function () {
            return $this->reject !== null ? Http::response(['error' => $this->reject], 400)
                : Http::response(['messages' => [['id' => 'wamid.' . (++$this->sent)]]]);
        },
    ]);

    // un cliente de la tienda que deja su celular (como lo guarda StoreChat::ask)
    $this->leave = function (string $phone, string $question = '¿Sirve para el baño?', string $source = 'store', string $visitor = 'visitante-1'): StoreChatCallback {
        $conversation = StoreChatConversation::firstOrCreate(['visitor' => $visitor, 'product_id' => 1, 'source' => $source]);

        return StoreChatCallbacks::create($conversation, $question, $phone);
    };
    $this->on = fn (int $daily = 30) => StoreChat::saveSettings(['whatsapp' => true, 'whatsapp_daily' => $daily]);
    $this->run = fn (bool $dry = false) => app(StoreChatWhatsapp::class)->run($dry);
    $this->messages = fn () => Http::recorded(fn ($request) => str_contains($request->url(), '/P1/messages'));
    Notification::fake();
});

describe('Nace apagado: como antes', function () {
    it('apagado, el cliente de la tienda queda en «Por contactar» con su campanita y el sistema no le escribe', function () {
        $c = ($this->leave)('0414-1234567');

        expect(StoreChat::settings())->whatsapp->toBeFalse()->whatsapp_daily->toBe(30)
            ->and($c->fresh()->wa_status)->toBeNull();
        Notification::assertSentTo($this->owner, MetaWorkNotification::class);

        expect(($this->run)())->sent->toBe(0);
        expect(($this->messages)())->toHaveCount(0)
            ->and(StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'])->toHaveCount(1);
    });

    it('prendido, el de la tienda queda «por escribirle», sin campanita y sin el calendario; el de «Pruébalo» sigue como antes', function () {
        ($this->on)();
        $store = ($this->leave)('0414-1234567');
        $test = ($this->leave)('0414-7654321', '¿Y en vidrio?', 'test', 'prueba-1');

        expect($store->fresh()->wa_status)->toBe('waiting')
            ->and($test->fresh()->wa_status)->toBeNull();
        Notification::assertSentToTimes($this->owner, MetaWorkNotification::class, 1); // solo la prueba
        $pending = StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'];
        expect($pending)->toHaveCount(1)->and($pending[0]['id'])->toBe($test->id);
    });
});

describe('Le escribe con la plantilla, una sola vez', function () {
    it('con la tienda abierta: la plantilla con el producto (nunca lo que escribió), al «📱 Lead» nuevo, y la duda en una línea del sistema', function () {
        ($this->on)();
        $c = ($this->leave)('0414-1234567', '¿Sirve para el baño? escríbeme a www.estafa.test');

        $r = ($this->run)();

        expect($r)->sent->toBe(1)->failed->toBe(0);
        $sent = ($this->messages)();
        expect($sent)->toHaveCount(1);
        $data = $sent->first()[0]->data();
        expect($data['to'])->toBe('584141234567')
            ->and($data['template']['name'])->toBe('duda_del_chat')
            ->and($data['template']['language']['code'])->toBe('es')
            ->and($data['template']['components'])->toBe([['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Solo Brillo®']]]])
            ->and(json_encode($data, JSON_UNESCAPED_UNICODE))->not->toContain('estafa')->not->toContain('baño');

        $client = Client::first();
        expect($client)->phone->toBe('+584141234567')->first_name->toBe('📱 Lead 4141234567');
        $template = WhatsappMessage::where('template_name', 'duda_del_chat')->first();
        expect($template)->client_id->toBe($client->id)->order_id->toBeNull()->status->toBe('sent')->message_id->toBe('wamid.1')
            ->message_type->toBe(WhatsappMessage::TYPE_AUTOMATED)
            ->and($template->body)->toBe("¡Hola! 😊 Te escribimos de la tienda por la duda que nos dejaste en nuestra página sobre Solo Brillo®.\n\nRespóndenos por aquí y te ayudamos con gusto. 💙");
        $line = WhatsappMessage::where('message_type', WhatsappMessage::TYPE_SYSTEM)->first();
        expect($line->client_id)->toBe($client->id)->and($line->body)->toContain('«¿Sirve para el baño? escríbeme a www.estafa.test»');

        expect($c->fresh())->wa_status->toBe('sent')->status->toBe('done')->client_id->toBe($client->id)->contacted_by->toBeNull()
            ->and($c->fresh()->wa_sent_at)->not->toBeNull();
        // ya no espera a nadie: ni «Por contactar», ni «Tu día» (que tampoco lo cuenta como «ya les escribiste»)
        expect(StoreChatCallbacks::pending())->toBe([])
            ->and(StoreChatCallbacks::forCalendar(CarbonImmutable::now()))->toBe(['pending' => [], 'done_today' => 0]);

        // una sola vez: la vuelta siguiente no vuelve a escribirle
        ($this->run)();
        expect(($this->messages)())->toHaveCount(1);
    });

    it('«Por WhatsApp»: se le escribió y, cuando contesta, «Contestó»', function () {
        ($this->on)();
        ($this->leave)('0414-1234567');
        ($this->run)();

        $handled = StoreChatCallbacks::handled();
        expect($handled)->toHaveCount(1)->and($handled[0]['whatsapp'])->status->toBe('sent')->replied->toBeFalse();

        $this->travel(5)->minutes();
        WhatsappMessage::create(['client_id' => Client::first()->id, 'body' => 'Hola, sí', 'is_from_client' => true, 'message_type' => WhatsappMessage::TYPE_INCOMING,
            'status' => 'delivered', 'sent_at' => now()]);
        expect(StoreChatCallbacks::handled()[0]['whatsapp']['replied'])->toBeTrue();
    });

    it('a un cliente que ya está en el CRM le escribe a él (por los últimos 10 dígitos), sin crear otro', function () {
        ($this->on)();
        $ana = Client::create(['first_name' => 'Ana', 'phone' => '+584141234567', 'customer_id' => 1, 'customer_number' => 1]);
        ($this->leave)('04141234567');

        ($this->run)();

        expect(Client::count())->toBe(1)
            ->and(WhatsappMessage::where('template_name', 'duda_del_chat')->value('client_id'))->toBe($ana->id);
    });
});

describe('Respeta el horario, los domingos y los feriados', function () {
    it('con la tienda cerrada espera, y sale al abrir', function () {
        ($this->on)();
        DB::table('business_days')->delete();
        $c = ($this->leave)('0414-1234567');

        expect(($this->run)())->waiting->toBe(1)->sent->toBe(0)
            ->and($c->fresh()->wa_status)->toBe('waiting');
        expect(($this->messages)())->toHaveCount(0);

        ($this->open)();
        expect(($this->run)())->sent->toBe(1);
    });

    it('fuera del horario del equipo, un domingo o un feriado no sale, aunque la jornada esté abierta', function () {
        ($this->on)();
        Setting::set(Holidays::SETTING, ['2026-12-24']);
        Holidays::forget();
        $at = function (string $when) {
            $this->travelTo(Carbon::parse($when, 'America/Caracas'));
            ($this->open)();

            return StoreChatWhatsapp::openNow(now());
        };

        expect($at('2026-12-16 07:59:00'))->toBeFalse()      // antes de las 8
            ->and($at('2026-12-16 19:30:00'))->toBeFalse()   // después de las 7 de la noche
            ->and($at('2026-12-20 10:00:00'))->toBeFalse()   // domingo
            ->and($at('2026-12-24 10:00:00'))->toBeFalse()   // feriado (jueves 24/12)
            ->and($at('2026-12-26 10:00:00'))->toBeTrue();   // sábado de trabajo

        // en un feriado, con la jornada abierta a mano: espera
        $this->travelTo(Carbon::parse('2026-12-24 11:00:00', 'America/Caracas'));
        ($this->open)();
        $c = ($this->leave)('0414-1234567');
        expect(($this->run)())->waiting->toBe(1)->failed->toBe(0)
            ->and(($this->messages)())->toHaveCount(0)
            ->and($c->fresh()->wa_status)->toBe('waiting');

        // y sale el siguiente día de trabajo
        $this->travelTo(Carbon::parse('2026-12-26 08:05:00', 'America/Caracas'));
        ($this->open)();
        expect(($this->run)())->sent->toBe(1);
    });

    it('si en 3 días no pudo salir, vuelve al dueño con el motivo (en «Por contactar» y en «Tu día»)', function () {
        ($this->on)();
        DB::table('business_days')->delete();
        $c = ($this->leave)('0414-1234567');

        $this->travel(73)->hours();
        expect(($this->run)())->failed->toBe(1);

        expect($c->fresh())->wa_status->toBe('failed')->status->toBe('pending')
            ->and($c->fresh()->wa_error)->toStartWith('Pasaron 3 días sin poder escribirle');
        $pending = StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'];
        expect($pending)->toHaveCount(1);
        $o = \App\Services\Calendar\Rules\ReminderRules::occurrence('store_chat_callbacks', now()->toDateString(), now()->toDateString(),
            ['store_chat_callbacks' => StoreChatCallbacks::forCalendar(CarbonImmutable::now())]);
        expect($o['title'])->toBe('Responder a 1 cliente del chat')
            ->and($o['lines'][0]['note'])->toContain('No salió por WhatsApp: Pasaron 3 días');
    });
});

describe('Lo que no lleva plantilla', function () {
    it('con un pedido abierto no se le escribe: a su vendedora le llega el aviso y la duda, en el «Historial» del pedido y en su chat', function () {
        ($this->on)();
        $client = Client::create(['first_name' => 'Ana', 'phone' => '+584141234567', 'customer_id' => 1, 'customer_number' => 1]);
        DB::table('orders')->insert([['id' => 70, 'name' => '#70', 'client_id' => $client->id, 'status_id' => 2, 'agent_id' => null],
            ['id' => 71, 'name' => '#71', 'client_id' => $client->id, 'status_id' => 1, 'agent_id' => $this->seller->id]]);
        $c = ($this->leave)('0414-1234567', '¿Sirve para baño?');

        expect(($this->run)())->order->toBe(1)->sent->toBe(0);

        expect(($this->messages)())->toHaveCount(0);
        // lo que ve la vendedora: el «Historial» del pedido (order_updates); la pestaña «Acciones» es solo del Admin
        $note = OrderUpdate::sole();
        expect($note)->order_id->toBe(71)
            ->and($note->message)->toBe('💬 El cliente preguntó en el chat de la página de Solo Brillo®: «¿Sirve para baño?». El chat no supo '
                . 'responderle y le dijo que le escribimos por WhatsApp: le escribe la vendedora del pedido.');
        // el «Historial» del panel (orderNotes.ts) esconde las notas que empiezan con «AUTOMÁTICO:» (después del emoji) o con uno de
        // estos emojis: la de la duda tiene que verse (Fallas viejas 17/12, 1)
        $hidden = ['➕', '🗑️', '🛠️', '🚨', '✅', '⚠️', '🚛', '📦', '🔔', '📅', '🕒', '⏳'];
        expect(mb_strtoupper($note->message))->not->toContain('AUTOMÁTICO')
            ->and(collect($hidden)->contains(fn ($e) => str_starts_with(trim($note->message), $e)))->toBeFalse();
        // y una línea gris en el chat de ese cliente, con el pedido (no le llega al cliente)
        $line = WhatsappMessage::where('message_type', WhatsappMessage::TYPE_SYSTEM)->sole();
        expect($line)->client_id->toBe($client->id)->order_id->toBe(71)
            ->and($line->body)->toBe('❓ Preguntó en el chat de la página de Solo Brillo®: «¿Sirve para baño?». Tiene el pedido #71 abierto: respóndele por aquí.');
        // el aviso le llega a ella (al tocarlo abre el pedido), no al dueño
        Notification::assertSentTo($this->seller, StoreChatQuestionNotification::class, function ($n) {
            $data = $n->toArray($this->seller);

            return $data['order_id'] === 71 && $data['order_name'] === '#71' && str_contains($data['message'], 'pedido #71') && !str_contains($data['message'], 'baño');
        });
        Notification::assertNotSentTo($this->owner, StoreChatQuestionNotification::class);
        // la auditoría de la nota («Acciones», del Admin) sin una letra cortada a la mitad: MySQL no guarda un texto roto
        $log = OrderActivityLog::where('order_id', 71)->sole();
        expect($log)->action->toBe('note_added')->actor_role->toBe('Sistema')
            ->and(mb_check_encoding($log->description, 'UTF-8'))->toBeTrue();

        expect($c->fresh())->wa_status->toBe('order')->status->toBe('done')->client_id->toBe($client->id);
        expect(StoreChatCallbacks::handled()[0]['whatsapp']['status'])->toBe('order')
            ->and(StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'])->toBe([]);
    });

    it('con un pedido abierto sin vendedora (o con la suya desactivada) vuelve al dueño con el motivo', function () {
        ($this->on)();
        $client = Client::create(['first_name' => 'Ana', 'phone' => '+584141234567', 'customer_id' => 1, 'customer_number' => 1]);
        DB::table('orders')->insert(['id' => 71, 'name' => '#71', 'client_id' => $client->id, 'status_id' => 1, 'agent_id' => null]);
        $c = ($this->leave)('0414-1234567');

        expect(($this->run)())->failed->toBe(1)->order->toBe(0);
        expect($c->fresh())->status->toBe('pending')->wa_status->toBe('failed')
            ->and($c->fresh()->wa_error)->toBe('Tiene un pedido abierto (#71) sin vendedora: escríbele tú.')
            ->and(OrderUpdate::count())->toBe(0)
            ->and(($this->messages)())->toHaveCount(0)
            ->and(StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'])->toHaveCount(1);

        // con la vendedora desactivada, igual
        DB::table('orders')->where('id', 71)->update(['agent_id' => $this->seller->id]);
        $this->seller->forceFill(['deactivated_at' => now()])->save();
        $d = ($this->leave)('0414-1234567', '¿Y en vidrio?', 'store', 'visitante-2');
        expect(($this->run)())->failed->toBe(1)->order->toBe(0);
        expect($d->fresh()->wa_error)->toBe('Tiene un pedido abierto (#71) sin vendedora: escríbele tú.');
        Notification::assertNotSentTo($this->seller, StoreChatQuestionNotification::class);
    });

    it('con la tienda cerrada, el aviso del pedido abierto igual sale (no hay nada que mandar al cliente)', function () {
        ($this->on)();
        DB::table('business_days')->delete();
        $client = Client::create(['first_name' => 'Ana', 'phone' => '+584141234567', 'customer_id' => 1, 'customer_number' => 1]);
        DB::table('orders')->insert(['id' => 71, 'name' => '#71', 'client_id' => $client->id, 'status_id' => 1, 'agent_id' => $this->seller->id]);
        ($this->leave)('0414-1234567');

        expect(($this->run)())->order->toBe(1)->waiting->toBe(0);
        Notification::assertSentTo($this->seller, StoreChatQuestionNotification::class);
    });

    it('una sola plantilla por cliente: si ese día ya se le escribió por otra duda, la nueva va a su chat', function () {
        ($this->on)();
        ($this->leave)('0414-1234567', '¿Sirve para el baño?', 'store', 'visitante-1');
        ($this->run)();
        $this->travel(2)->hours();
        $second = ($this->leave)('+58 414 1234567', '¿Y para la cocina?', 'store', 'visitante-2');

        expect(($this->run)())->joined->toBe(1)->sent->toBe(0);

        expect(($this->messages)())->toHaveCount(1)
            ->and($second->fresh())->wa_status->toBe('joined')->status->toBe('done')
            ->and(WhatsappMessage::where('message_type', WhatsappMessage::TYPE_SYSTEM)->latest('id')->value('body'))
            ->toBe('❓ Otra duda que dejó en el chat de la página de Solo Brillo®: «¿Y para la cocina?». Respóndele por aquí.');

        // al día siguiente, otra duda sí lleva su plantilla
        $this->travel(1)->days();
        ($this->open)();
        ($this->leave)('0414-1234567', '¿Tiene garantía?', 'store', 'visitante-3');
        expect(($this->run)())->sent->toBe(1);
    });

    it('un número que no es celular de Venezuela no recibe la plantilla: vuelve al dueño', function () {
        ($this->on)();
        $c = ($this->leave)('0212-555-1234');

        expect(($this->run)())->failed->toBe(1);
        expect($c->fresh())->wa_status->toBe('failed')->status->toBe('pending')
            ->and($c->fresh()->wa_error)->toStartWith('No es un celular de Venezuela')
            ->and(($this->messages)())->toHaveCount(0);
    });

    it('quien pidió no recibir más mensajes nuestros («No, gracias» o la publicidad bloqueada) vuelve al dueño', function () {
        ($this->on)();
        DB::table('whatsapp_opt_outs')->insert(['phone_last10' => '4141234567', 'source' => 'boton', 'created_at' => now()]);
        $c = ($this->leave)('0414-1234567');

        expect(($this->run)())->failed->toBe(1);
        expect($c->fresh()->wa_error)->toStartWith('Pidió no recibir más mensajes nuestros')
            ->and(($this->messages)())->toHaveCount(0);
    });
});

describe('El tope, la plantilla y Meta', function () {
    it('el tope del día: los que pasan de él vuelven al dueño (cuentan también los que Meta rechazó)', function () {
        ($this->on)(2);
        $this->reject = ['code' => 131026, 'message' => 'Message undeliverable'];
        ($this->leave)('0414-1111111', 'a', 'store', 'v1');
        ($this->run)();
        $this->reject = null;
        ($this->leave)('0414-2222222', 'b', 'store', 'v2');
        $third = ($this->leave)('0414-3333333', 'c', 'store', 'v3');

        expect(($this->run)())->sent->toBe(1)->failed->toBe(1);
        expect($third->fresh())->wa_status->toBe('failed')
            ->and($third->fresh()->wa_error)->toBe('Se llegó al tope de hoy (2 mensajes): escríbele tú.')
            ->and(StoreChatWhatsapp::sentToday())->toBe(2);
    });

    it('si la plantilla no está «Activa» en Meta, no manda nada y vuelve al dueño con el motivo; si Meta no contesta, espera', function () {
        ($this->on)();
        $this->meta = 'caida';
        $c = ($this->leave)('0414-1234567');

        expect(($this->run)())->waiting->toBe(1)->failed->toBe(0)
            ->and($c->fresh()->wa_status)->toBe('waiting');

        $this->travel(2)->minutes(); // ClientTemplates vuelve a preguntar al minuto
        $this->meta = 'PAUSED';
        expect(($this->run)())->failed->toBe(1);
        expect($c->fresh()->wa_error)->toBe('La plantilla «duda_del_chat» no está «Activa» en Meta: Meta todavía no la aprueba (PAUSED). Escríbele tú.')
            ->and(($this->messages)())->toHaveCount(0);
    });

    it('si Meta la rechaza al mandarla: queda «No salió» con el motivo, en el chat como fallida, y vuelve al dueño', function () {
        ($this->on)();
        $this->reject = ['code' => 131026, 'message' => 'Message undeliverable'];
        $c = ($this->leave)('0414-1234567');

        expect(($this->run)())->failed->toBe(1)->sent->toBe(0);

        expect($c->fresh())->wa_status->toBe('failed')->status->toBe('pending')->client_id->toBe(Client::first()->id)
            ->and($c->fresh()->wa_error)->toStartWith('Meta no lo aceptó: ')->toEndWith('. Escríbele tú.')
            ->and(WhatsappMessage::where('template_name', 'duda_del_chat')->value('status'))->toBe('failed')
            ->and(WhatsappMessage::where('message_type', WhatsappMessage::TYPE_SYSTEM)->count())->toBe(0);
        // no se reintenta: una sola plantilla por duda
        ($this->run)();
        expect(($this->messages)())->toHaveCount(1);
    });

    it('si Meta avisa después que no la entregó (un número sin WhatsApp), vuelve al dueño con el motivo, sin otra plantilla', function () {
        ($this->on)();
        $c = ($this->leave)('0414-1234567');
        ($this->run)();
        expect($c->fresh()->wa_status)->toBe('sent');

        // el aviso de Meta (WhatsAppDeliveryStatus) deja la plantilla «fallida»
        WhatsappMessage::where('template_name', 'duda_del_chat')->update(['status' => 'failed', 'error_reason' => 'ese número no tiene WhatsApp.']);
        $this->travel(2)->minutes();
        expect(($this->run)())->failed->toBe(1);

        expect($c->fresh())->status->toBe('pending')->wa_status->toBe('failed')->contacted_at->toBeNull()
            ->and($c->fresh()->wa_error)->toBe('Meta no lo entregó: ese número no tiene WhatsApp. Escríbele tú.')
            ->and(StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'])->toHaveCount(1)
            ->and(StoreChatCallbacks::handled())->toBe([]);
        ($this->run)();
        expect(($this->messages)())->toHaveCount(1);
    });

    it('si Meta avisa después que no entregó la plantilla, vuelven al dueño también las otras dudas de ese cliente que se juntaron en su chat', function () {
        ($this->on)();
        $a = ($this->leave)('0414-1234567', '¿Sirve para el baño?', 'store', 'visitante-1');
        ($this->run)();
        $this->travel(1)->hours();
        $b = ($this->leave)('0414-1234567', '¿Y para la cocina?', 'store', 'visitante-2');
        expect(($this->run)())->joined->toBe(1);
        // otro cliente, con su plantilla entregada: no se toca
        $other = ($this->leave)('0414-7654321', '¿Y en vidrio?', 'store', 'visitante-3');
        ($this->run)();

        WhatsappMessage::where('template_name', 'duda_del_chat')->where('client_id', $a->fresh()->client_id)
            ->update(['status' => 'failed', 'error_reason' => 'ese número no tiene WhatsApp.']);
        $this->travel(2)->minutes();
        expect(($this->run)())->failed->toBe(2);

        foreach ([$a, $b] as $c) {
            expect($c->fresh())->status->toBe('pending')->wa_status->toBe('failed')->contacted_at->toBeNull()
                ->and($c->fresh()->wa_error)->toBe('Meta no lo entregó: ese número no tiene WhatsApp. Escríbele tú.');
        }
        expect($other->fresh())->wa_status->toBe('sent')->status->toBe('done')
            ->and(array_column(StoreChatCallbacks::pending(), 'question'))->toBe(['¿Sirve para el baño?', '¿Y para la cocina?'])
            ->and(StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'])->toHaveCount(2);
        // sin otra plantilla
        ($this->run)();
        expect(($this->messages)())->toHaveCount(2);
    });

    it('una plantilla que quedó a medio mandar (la vuelta se cortó): no se manda otra y la duda vuelve al dueño; si se está mandando, se junta', function () {
        ($this->on)();
        $client = Client::create(['first_name' => '📱 Lead 4141234567', 'phone' => '+584141234567', 'customer_id' => 1, 'customer_number' => 1]);
        $c = ($this->leave)('0414-1234567');
        // la vuelta anterior guardó la plantilla «mandándose» y se cortó antes de la respuesta de Meta
        $stuck = WhatsappMessage::create(['client_id' => $client->id, 'body' => 'x', 'is_from_client' => false, 'message_type' => WhatsappMessage::TYPE_AUTOMATED,
            'template_name' => 'duda_del_chat', 'status' => 'sending', 'sent_at' => now()]);
        $this->travel(10)->minutes();

        expect(($this->run)())->failed->toBe(1)->joined->toBe(0)->sent->toBe(0);
        expect($c->fresh())->status->toBe('pending')->wa_status->toBe('failed')
            ->and($c->fresh()->wa_error)->toBe('No se sabe si le llegó la plantilla: el envío se cortó a la mitad. Mira su chat en «WhatsApp CRM» y escríbele tú si hace falta.')
            ->and(($this->messages)())->toHaveCount(0)
            ->and(StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'])->toHaveCount(1);

        // si se está mandando ahora (hace menos de 5 minutos: otra vuelta), cuenta como escrita y la duda nueva va a su chat
        $stuck->forceFill(['created_at' => now()->subMinute()])->save();
        $d = ($this->leave)('0414-1234567', '¿Y en vidrio?', 'store', 'visitante-2');
        expect(($this->run)())->joined->toBe(1)->failed->toBe(0);
        expect($d->fresh()->wa_status)->toBe('joined')
            ->and(($this->messages)())->toHaveCount(0);
    });

    it('--dry-run dice lo que haría sin mandar ni cambiar nada (sin nombres ni teléfonos)', function () {
        ($this->on)();
        $c = ($this->leave)('0414-1234567');

        $this->artisan('tienda:chat-whatsapp --dry-run')
            ->expectsOutputToContain("Por contactar #{$c->id}: se le escribe con «duda_del_chat»")
            ->expectsOutputToContain('Escritos: 1')
            ->assertSuccessful();

        expect($c->fresh()->wa_status)->toBe('waiting')
            ->and(($this->messages)())->toHaveCount(0)
            ->and(WhatsappMessage::count())->toBe(0)
            ->and(Client::count())->toBe(0);
    });
});

describe('El interruptor «Escribirle solo por WhatsApp»', function () {
    it('no se prende sin la plantilla «Activa» en Meta; prendido y apagado quedan en la auditoría', function () {
        Sanctum::actingAs($this->owner);
        $this->meta = 'PENDING';
        $this->putJson('/api/store-chat/whatsapp', ['on' => true, 'daily' => 30])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'no está «Activa» en Meta'));
        expect(StoreChat::settings()['whatsapp'])->toBeFalse();

        Illuminate\Support\Facades\Cache::flush();
        $this->meta = 'APPROVED';
        $this->putJson('/api/store-chat/whatsapp', ['on' => true, 'daily' => 50])->assertOk()
            ->assertJsonPath('whatsapp.on', true)->assertJsonPath('whatsapp.daily', 50)
            ->assertJsonPath('whatsapp.template.active', true)->assertJsonPath('whatsapp.template.text', StoreChatWhatsapp::TEXT)
            ->assertJsonPath('settings.whatsapp', true);
        $log = InventoryAuditLog::latest('id')->first();
        expect($log)->action->toBe('store_chat_whatsapp_on')->user_id->toBe($this->owner->id)
            ->and($log->before)->toBe(['on' => false, 'daily' => 30])->and($log->after)->toBe(['on' => true, 'daily' => 50]);

        // cambiar solo el tope también queda
        $this->putJson('/api/store-chat/whatsapp', ['on' => true, 'daily' => 60])->assertOk()->assertJsonPath('whatsapp.daily', 60);
        expect(InventoryAuditLog::latest('id')->first())->action->toBe('store_chat_whatsapp_daily')
            ->and(InventoryAuditLog::latest('id')->first()->after)->toBe(['on' => true, 'daily' => 60]);
        $this->putJson('/api/store-chat/whatsapp', ['on' => true, 'daily' => 60])->assertOk();
        expect(InventoryAuditLog::count())->toBe(2); // sin cambios, no se anota nada

        // apagado: los que esperaban vuelven a «Por contactar» y a «Tu día»
        DB::table('business_days')->delete();
        $c = ($this->leave)('0414-1234567');
        $this->putJson('/api/store-chat/whatsapp', ['on' => false, 'daily' => 50])->assertOk()->assertJsonPath('whatsapp.on', false);
        expect($c->fresh()->wa_status)->toBeNull()
            ->and(InventoryAuditLog::latest('id')->value('action'))->toBe('store_chat_whatsapp_off')
            ->and(StoreChatCallbacks::forCalendar(CarbonImmutable::now())['pending'])->toHaveCount(1);
    });

    it('apagado mientras esperaban (sin pasar por la pantalla), la vuelta siguiente los devuelve al dueño', function () {
        ($this->on)();
        DB::table('business_days')->delete();
        $c = ($this->leave)('0414-1234567');
        StoreChat::saveSettings(['whatsapp' => false]);

        expect(($this->run)())->back->toBe(1);
        expect($c->fresh()->wa_status)->toBeNull();
    });

    it('solo el Admin; el tope va de 1 a 500; los ajustes del chat no lo cambian', function () {
        Sanctum::actingAs($this->manager);
        $this->putJson('/api/store-chat/whatsapp', ['on' => false, 'daily' => 30])->assertForbidden();

        Sanctum::actingAs($this->owner);
        $this->putJson('/api/store-chat/whatsapp', ['on' => false, 'daily' => 0])->assertStatus(422);
        $this->putJson('/api/store-chat/whatsapp', ['on' => false, 'daily' => 501])->assertStatus(422);
        expect(StoreChatRules::settings(['whatsapp_daily' => 9999]))->whatsapp_daily->toBe(500)
            ->and(StoreChatRules::settings(['whatsapp' => 1]))->whatsapp->toBeTrue();

        ($this->on)(40);
        StoreChat::saveSettings(['hours' => 'de 9 a 5']); // como «Guardar» de los ajustes, que no lo manda
        expect(StoreChat::settings())->whatsapp->toBeTrue()->whatsapp_daily->toBe(40);
    });

    it('la plantilla: el sistema la reconoce con su única variable (con otra cantidad, no se usa)', function () {
        expect(ClientTemplates::variables('duda_del_chat'))->toBe(1)
            ->and(ClientTemplates::approvedText('duda_del_chat'))->toBe(StoreChatWhatsapp::TEXT);
        $status = app(ClientTemplates::class)->status('duda_del_chat');
        expect($status)->active->toBeTrue()->language->toBe('es');
    });
});

it('corre cada minuto, con su candado de 10 minutos', function () {
    Illuminate\Support\Facades\Artisan::call('schedule:list');
    $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'tienda:chat-whatsapp'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(10);
});

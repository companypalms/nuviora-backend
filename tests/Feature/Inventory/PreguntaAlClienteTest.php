<?php

use App\Events\WhatsappMessageReceived;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\DeliveryAlarmNotification;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// CLIENTE · S4 «¿Te lo entregaron?» (dueño, 15/12/2026). El flujo: la agencia pasa a «En ruta»; si el cliente no lo quiere,
// la agencia lo pasa a «Novedades» y la vendedora lo cancela («La agencia nunca cancela»). La pregunta sale 1 a 3 horas
// después, a una hora al azar. Solo el BOTÓN «Sí, me lo entregaron» de esa pregunta dispara «gracias_por_avisarnos» y la
// alarma (al dueño y a la líder de vendedoras, «algo bien visual» en su Kanban), una sola vez por pedido: «quiero que sea
// profesional y que tenga un control, no que si el cliente escribe cualquier vaina que medio se parezca, pues le envíe el
// mensaje ese automático». La agencia nunca se entera de lo que respondió el cliente. En la base en memoria; Meta de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes
    ClienteBase::esquema();
    PedidosBase::fingir(true);
    ClienteBase::meta();
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->agencia = PedidosBase::rol('Agencia', 'PYP', 4);
    $this->vendedora = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->lider = PedidosBase::rol('Vendedor', 'Carla', 8);
    PedidosBase::grupo($this->lider, [$this->vendedora]);
    Setting::set(ClientTemplates::SWITCH_QUESTION, '2026-12-15 08:00:00');
});

afterEach(fn () => Carbon::setTestNow());

/** El pedido que salió con Pedro, volvió con una novedad y la vendedora canceló. */
function pcCancelado(int $id = 501, array $extra = []): Order
{
    $order = ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades'], $extra);
    ClienteBase::pasa($id, 'Cancelado');
    app(DeliveryQuestion::class)->onStatusChange(Order::find($id), 'Cancelado');

    return Order::find($id);
}

/** La pregunta ya salió (le tocó y la tienda estaba abierta). */
function pcPreguntado(int $id = 501): DeliveryCheck
{
    pcCancelado($id);
    ClienteBase::abrirTienda();
    Carbon::setTestNow(now()->addHours(3)->addMinute());
    app(DeliveryQuestion::class)->run();

    return DeliveryCheck::where('order_id', $id)->sole();
}

function pcPlantillasEnviadas(string $name): int
{
    return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/P1/messages') && ($pair[0]->data()['template']['name'] ?? null) === $name)->count();
}

describe('cuándo sale la pregunta', function () {
    it('se programa entre 1 y 3 horas después de que la vendedora cancela un pedido que salió con el motorizado', function () {
        pcCancelado();

        $check = DeliveryCheck::sole();
        expect($check->status)->toBe('scheduled')
            ->and($check->trigger)->toBe('Cancelado')
            ->and($check->rider_name)->toBe('Pedro')
            ->and((int) $check->agency_id)->toBe(4)
            ->and($check->phone)->toBe('+584121234567')
            ->and($check->due_at->gte(now()->addMinutes(60)))->toBeTrue()
            ->and($check->due_at->lte(now()->addMinutes(180)))->toBeTrue();
    });

    it('también cuando el Admin rechaza, y cuando la novedad se marcó desde «Asignar a agencia» (la agencia se saltó la calle)', function () {
        ClienteBase::pedido(502, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Rechazado']);
        app(DeliveryQuestion::class)->onStatusChange(Order::find(502), 'Rechazado');
        ClienteBase::pedido(503, ['Asignar a agencia', 'Novedades', 'Cancelado']);
        app(DeliveryQuestion::class)->onStatusChange(Order::find(503), 'Cancelado');

        expect(DeliveryCheck::where('order_id', 502)->value('trigger'))->toBe('Rechazado')
            ->and(DeliveryCheck::where('order_id', 503)->exists())->toBeTrue();
    });

    it('no se programa si nunca salió de la bodega, si es encomienda o con «Preguntar al cliente» apagado', function () {
        ClienteBase::pedido(504, ['Asignar a agencia', 'Cancelado']);
        app(DeliveryQuestion::class)->onStatusChange(Order::find(504), 'Cancelado');
        ClienteBase::pedido(505, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado'], ['courier_shipment' => true]);
        app(DeliveryQuestion::class)->onStatusChange(Order::find(505), 'Cancelado');
        Setting::set(ClientTemplates::SWITCH_QUESTION, '');
        pcCancelado(506);

        expect(DeliveryCheck::count())->toBe(0);
    });

    it('una sola pregunta por salida, aunque se cancele dos veces', function () {
        pcCancelado();
        app(DeliveryQuestion::class)->onStatusChange(Order::find(501), 'Cancelado');

        expect(DeliveryCheck::count())->toBe(1);
    });

    it('al cancelar desde el Kanban (PUT /status) la pregunta queda programada', function () {
        ClienteBase::pedido(507, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades']);
        Sanctum::actingAs($this->vendedora);

        // panel-y-reportes-12 (la pregunta 59): un pedido que salió se cancela con la lista de la puerta, no con la de siempre
        $this->putJson('/api/orders/507/status', ['status' => 'Cancelado', 'cancel_reason' => 'Dice que no lo quiere', 'cancel_category' => 'no_lo_quiere'])
            ->assertStatus(422)->assertJson(['door_reasons' => true]);
        $this->putJson('/api/orders/507/status', ['status' => 'Cancelado', 'cancel_reason' => 'Dice que no lo quiere', 'cancel_category' => 'no_esperaba'])->assertOk();

        expect(DeliveryCheck::where('order_id', 507)->value('status'))->toBe('scheduled');
    });

    it('cuando le toca y la tienda está abierta, sale con el primer nombre, el producto y los 3 botones', function () {
        $check = pcPreguntado();

        expect($check->status)->toBe('sent')
            ->and($check->wa_id)->toBe('wamid.1')
            ->and(WhatsappMessage::where('order_id', 501)->where('template_name', ClientTemplates::QUESTION)->value('body'))
            ->toBe('Hola Ana, te escribimos por tu pedido de Solo Brillo. ¿Te lo entregaron?');
        Http::assertSent(function (HttpRequest $r) use ($check) {
            $t = $r->data()['template'] ?? null;
            if (($t['name'] ?? null) !== ClientTemplates::QUESTION) {
                return false;
            }
            $buttons = collect($t['components'])->where('type', 'button')->values();

            return $r->data()['to'] === '584121234567'
                && collect($t['components'])->firstWhere('type', 'body')['parameters'] === [['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => 'Solo Brillo']]
                && $buttons->pluck('parameters.0.payload')->all() === ["ENTREGA|{$check->id}|SI", "ENTREGA|{$check->id}|NO", "ENTREGA|{$check->id}|QUIERO"];
        });
    });

    it('con la tienda cerrada espera a que abra', function () {
        pcCancelado();
        Carbon::setTestNow(now()->addHours(3)->addMinute());
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('scheduled')->and(pcPlantillasEnviadas(ClientTemplates::QUESTION))->toBe(0);

        // Abre: sale a una hora al azar en la primera media hora (no todas las que esperaban juntas)
        ClienteBase::abrirTienda();
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('scheduled')
            ->and(DeliveryCheck::sole()->due_at->lte(now()->addMinutes(DeliveryQuestion::OPENING_MINUTES)))->toBeTrue();
        Carbon::setTestNow(now()->addMinutes(DeliveryQuestion::OPENING_MINUTES + 1));
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('sent');
    });

    it('si la plantilla no está «Activa» en Meta no manda nada y lo dice', function () {
        ClienteBase::meta([ClientTemplates::QUESTION => 'PENDING', ClientTemplates::THANKS => 'APPROVED']);
        pcCancelado();
        ClienteBase::abrirTienda();
        Carbon::setTestNow(now()->addHours(3)->addMinute());
        app(DeliveryQuestion::class)->run();

        $check = DeliveryCheck::sole();
        expect($check->status)->toBe('skipped')
            ->and($check->skip_reason)->toContain('«Activa»')
            ->and(pcPlantillasEnviadas(ClientTemplates::QUESTION))->toBe(0);
    });

    it('no sale si el pedido volvió a salir o se entregó', function () {
        pcCancelado();
        ClienteBase::pasa(501, 'En ruta');
        ClienteBase::abrirTienda();
        Carbon::setTestNow(now()->addHours(3)->addMinute());
        app(DeliveryQuestion::class)->run();

        expect(DeliveryCheck::sole()->status)->toBe('skipped')->and(pcPlantillasEnviadas(ClientTemplates::QUESTION))->toBe(0);
    });

    it('sin respuesta en 24 horas queda «Sin respuesta»', function () {
        pcPreguntado();
        Carbon::setTestNow(now()->addHours(25));
        app(DeliveryQuestion::class)->run();

        expect(DeliveryCheck::sole()->answer)->toBe('none');
    });

    it('a n8n le dice que este pedido lleva la pregunta (para que no le mande también «cancelado_basico»)', function () {
        pcCancelado();
        ClienteBase::pedido(510, ['Asignar a agencia', 'Cancelado']);

        expect(DeliveryQuestion::forN8n(Order::find(501)))->toBeTrue()
            ->and(DeliveryQuestion::forN8n(Order::find(510)))->toBeFalse();
    });
});

describe('lo que contesta el cliente', function () {
    it('«Sí, me lo entregaron» de esa pregunta: gracias una sola vez y la alarma al dueño y a la líder', function () {
        $check = pcPreguntado();
        $boton = ClienteBase::boton('wamid.1', 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI");

        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C1', $boton))->assertOk();
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C1', $boton))->assertOk(); // Meta lo reenvía
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C2', $boton))->assertOk(); // lo toca otra vez

        $check->refresh();
        expect($check->answer)->toBe('yes')
            ->and($check->alarm_at)->not->toBeNull()
            ->and($check->thanks_status)->toBe('sent')
            ->and(pcPlantillasEnviadas(ClientTemplates::THANKS))->toBe(1)
            ->and(WhatsappMessage::where('message_id', 'wamid.C1')->value('order_id'))->toBe(501); // queda en su pedido, aunque esté cancelado
        Notification::assertSentTo($this->admin, DeliveryAlarmNotification::class);
        Notification::assertSentTo($this->lider, DeliveryAlarmNotification::class);
        Notification::assertNotSentTo($this->agencia, DeliveryAlarmNotification::class);
        Notification::assertSentToTimes($this->lider, DeliveryAlarmNotification::class, 1);
    });

    it('después de «Sí, me lo entregaron», otro botón no lo borra (el motorizado le pudo pedir que cambiara la respuesta)', function () {
        $check = pcPreguntado();
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C11', ClienteBase::boton('wamid.1', 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C12', ClienteBase::boton('wamid.1', 'No me lo entregaron', "ENTREGA|{$check->id}|NO")))->assertOk();

        expect($check->fresh()->answer)->toBe('yes')->and($check->fresh()->alarm_at)->not->toBeNull();
    });

    it('un texto libre («ya me lo entregaron») no dispara nada automático: queda en su pedido para que lo lea una persona', function () {
        pcPreguntado();

        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C3', ClienteBase::texto('si ya me lo entregaron el motorizado')))->assertOk();

        $check = DeliveryCheck::sole();
        expect($check->alarm_at)->toBeNull()
            ->and($check->answer)->toBeNull()
            ->and($check->client_wrote_at)->not->toBeNull()
            ->and(pcPlantillasEnviadas(ClientTemplates::THANKS))->toBe(0)
            ->and(WhatsappMessage::where('message_id', 'wamid.C3')->value('order_id'))->toBe(501);
        Notification::assertNothingSentTo($this->lider);
    });

    it('un botón que no contesta a esa pregunta (otro mensaje) no dispara nada', function () {
        pcPreguntado();

        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C4', ClienteBase::boton('wamid.999', 'Sí, me lo entregaron')))->assertOk();

        expect(DeliveryCheck::sole()->alarm_at)->toBeNull()->and(pcPlantillasEnviadas(ClientTemplates::THANKS))->toBe(0);
    });

    it('«No me lo entregaron» solo se anota; «Todavía lo quiero» le avisa a la vendedora', function () {
        $check = pcPreguntado();
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C5', ClienteBase::boton('wamid.1', 'No me lo entregaron', "ENTREGA|{$check->id}|NO")))->assertOk();
        expect($check->fresh()->answer)->toBe('no')->and($check->fresh()->alarm_at)->toBeNull();

        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C6', ClienteBase::boton('wamid.1', 'Todavía lo quiero', "ENTREGA|{$check->id}|QUIERO")))->assertOk();
        expect($check->fresh()->answer)->toBe('wants');
        Notification::assertSentTo($this->vendedora, \App\Notifications\ClientStillWantsNotification::class);
        Notification::assertNotSentTo($this->admin, DeliveryAlarmNotification::class);
    });

    it('si la plantilla de las gracias no está «Activa», la alarma sale igual y queda dicho', function () {
        $check = pcPreguntado();
        ClienteBase::$plantillas[ClientTemplates::THANKS] = 'PENDING';
        \Illuminate\Support\Facades\Cache::flush();

        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C7', ClienteBase::boton('wamid.1', 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();

        $check->refresh();
        expect($check->alarm_at)->not->toBeNull()->and($check->thanks_status)->toBe('failed')->and($check->thanks_error)->toContain('«Activa»');
        Notification::assertSentTo($this->lider, DeliveryAlarmNotification::class);
    });

    it('la agencia nunca se entera: lo del cliente no va a su canal en vivo y no puede escuchar el canal del pedido', function () {
        $check = pcPreguntado();
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C8', ClienteBase::boton('wamid.1', 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();

        $channels = collect((new WhatsappMessageReceived(WhatsappMessage::where('message_id', 'wamid.C8')->first()))->broadcastOn())->map(fn ($c) => $c->name)->all();
        expect($channels)->not->toContain('private-orders.agency.4')
            ->and($channels)->toContain('private-orders.agent.7');

        // el canal del chat del pedido (routes/channels.php): la agencia no usa el chat de WhatsApp, no lo escucha
        expect(\App\Services\Orders\OrderAccess::canListenToOrder($this->agencia, 501))->toBeFalse()
            ->and(\App\Services\Orders\OrderAccess::canListenToOrder($this->vendedora, 501))->toBeTrue()
            ->and(\App\Services\Orders\OrderAccess::canListenToOrder($this->admin, 501))->toBeTrue();
    });
});

describe('la líder de vendedoras', function () {
    it('ve la alarma en su Kanban con el paso a paso y la marca resuelta con lo que encontró', function () {
        $check = pcPreguntado();
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C9', ClienteBase::boton('wamid.1', 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();
        \Illuminate\Support\Facades\Storage::fake('public');
        Http::fake(['graph.facebook.com/v21.0/IMG1' => Http::response(['url' => 'https://lookaside.prueba/img1']), 'lookaside.prueba/*' => Http::response('JPEG')]);
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C10', ['type' => 'image', 'image' => ['id' => 'IMG1', 'caption' => 'el capture']]))->assertOk();

        Sanctum::actingAs($this->lider);
        $res = $this->getJson('/api/delivery-checks/leader')->assertOk();
        expect($res->json('data'))->toHaveCount(1)
            ->and($res->json('data.0.order'))->toBe('#501')
            ->and($res->json('data.0.rider'))->toBe('Pedro')
            ->and($res->json('data.0.agency'))->toBe('PYP')
            ->and($res->json('data.0.seller'))->toBe('Gigi')
            ->and(count($res->json('steps')))->toBeGreaterThanOrEqual(4);

        $this->postJson("/api/delivery-checks/{$check->id}/leader-done", ['finding' => 'nada'])->assertStatus(422);
        $this->postJson("/api/delivery-checks/{$check->id}/leader-done", ['finding' => 'capture', 'note' => 'Le pagó a una cuenta de Banesco que no es nuestra'])->assertOk();
        expect($check->fresh()->leader_finding)->toBe('capture')
            ->and($this->getJson('/api/delivery-checks/leader')->json('data'))->toHaveCount(0);
    });

    it('una vendedora que no es líder y la agencia no lo ven', function () {
        pcPreguntado();
        Sanctum::actingAs($this->vendedora);
        $this->getJson('/api/delivery-checks/leader')->assertForbidden();
        Sanctum::actingAs($this->agencia);
        $this->getJson('/api/delivery-checks/leader')->assertForbidden();
    });
});

describe('el interruptor «Preguntar al cliente»', function () {
    it('nace apagado, solo el Admin lo enciende y la pantalla dice si las plantillas están «Activa»', function () {
        Setting::set(ClientTemplates::SWITCH_QUESTION, '');
        ClienteBase::meta([ClientTemplates::QUESTION => 'APPROVED']); // falta gracias_por_avisarnos
        Sanctum::actingAs($this->vendedora);
        $this->postJson('/api/clients/switches', ['key' => 'question', 'on' => true])->assertForbidden();

        Sanctum::actingAs($this->admin);
        $res = $this->getJson('/api/clients/switches')->assertOk();
        expect($res->json('data.question.on'))->toBeFalse()->and($res->json('data.pay.on'))->toBeFalse();

        $res = $this->postJson('/api/clients/switches', ['key' => 'question', 'on' => true])->assertOk();
        expect($res->json('data.on'))->toBeTrue()
            ->and($res->json('data.ready'))->toBeFalse()
            ->and(collect($res->json('data.templates'))->firstWhere('name', ClientTemplates::THANKS)['active'])->toBeFalse()
            ->and(ClientTemplates::on('question'))->toBeTrue();
    });
});

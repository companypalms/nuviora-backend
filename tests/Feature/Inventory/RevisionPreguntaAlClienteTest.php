<?php

use App\Events\WhatsappMessageReceived;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Notifications\DeliveryAlarmNotification;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Clients\UnreportedSales;
use App\Support\SchemaCheck;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// CLIENTE · S4, lo que encontraron las tres revisiones (15/12/2026): los botones de Meta en otro orden, Meta que no contesta un
// momento, n8n sin ningún mensaje, el horario del equipo, el cliente repetido, lo que escribe en otro pedido abierto, el
// repartidor que escuchaba el chat, la líder que veía lo ya decidido, el rechazo dicho como cancelación, el idioma de la
// plantilla y SchemaCheck. En la base en memoria; Meta de mentira.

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

function rpCancelado(int $id = 501, string $trigger = 'Cancelado', array $extra = []): Order
{
    ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades'], $extra);
    ClienteBase::pasa($id, $trigger);
    app(DeliveryQuestion::class)->onStatusChange(Order::find($id), $trigger);

    return Order::find($id);
}

function rpPreguntado(int $id = 501, string $trigger = 'Cancelado'): DeliveryCheck
{
    rpCancelado($id, $trigger);
    ClienteBase::abrirTienda();
    Carbon::setTestNow(now()->addHours(3)->addMinute());
    app(DeliveryQuestion::class)->run();

    return DeliveryCheck::where('order_id', $id)->sole();
}

function rpEnviadas(string $name): int
{
    return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/P1/messages') && ($pair[0]->data()['template']['name'] ?? null) === $name)->count();
}

function rpSi($test, DeliveryCheck $check, string $messageId = 'wamid.C1', string $from = '584121234567'): void
{
    $test->postJson('/api/whatsapp/webhook', ClienteBase::webhook($messageId, ClienteBase::boton((string) $check->wa_id, 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI"), $from))->assertOk();
}

describe('los botones de la plantilla en Meta', function () {
    it('si están en otro orden (o con otro texto), la plantilla no queda «Activa» y la pantalla dice por qué', function () {
        ClienteBase::$botones = ['No me lo entregaron', 'Sí, me lo entregaron', 'Todavía lo quiero'];

        $status = app(ClientTemplates::class)->status(ClientTemplates::QUESTION);

        expect($status['active'])->toBeFalse()->and($status['status'])->toContain('orden');
    });

    it('si el texto del botón no coincide con su código, no dispara nada: lo revisa una persona', function () {
        $check = rpPreguntado();

        // Meta devuelve el código del primer botón con el texto de «No»: no se adivina cuál quiso tocar
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C1', ClienteBase::boton('wamid.1', 'No me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();

        $check->refresh();
        expect($check->answer)->toBeNull()
            ->and($check->alarm_at)->toBeNull()
            ->and($check->client_wrote_at)->not->toBeNull()
            ->and(rpEnviadas(ClientTemplates::THANKS))->toBe(0);
        Notification::assertNothingSentTo($this->lider);
    });

    it('se manda con el idioma que tiene la plantilla en Meta', function () {
        ClienteBase::$idioma = 'es_ES';
        rpPreguntado();

        Http::assertSent(fn (HttpRequest $r) => ($r->data()['template']['name'] ?? null) === ClientTemplates::QUESTION
            && ($r->data()['template']['language']['code'] ?? null) === 'es_ES');
    });
});

describe('si Meta no contesta un momento', function () {
    it('la pregunta no se pierde: espera y sale cuando Meta vuelve', function () {
        rpCancelado();
        ClienteBase::abrirTienda();
        ClienteBase::$metaCaida = true;
        Carbon::setTestNow(now()->addHours(3)->addMinute());
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('scheduled');

        ClienteBase::$metaCaida = false;
        Carbon::setTestNow(now()->addMinutes(2));
        app(DeliveryQuestion::class)->run();

        expect(DeliveryCheck::sole()->status)->toBe('sent')->and(rpEnviadas(ClientTemplates::QUESTION))->toBe(1);
    });

    it('las gracias tampoco se pierden: quedan pendientes y salen en el minuto siguiente', function () {
        $check = rpPreguntado();
        Cache::flush();
        ClienteBase::$metaCaida = true;
        rpSi($this, $check);
        expect($check->fresh()->thanks_status)->toBe('pending')->and($check->fresh()->alarm_at)->not->toBeNull();

        ClienteBase::$metaCaida = false;
        Carbon::setTestNow(now()->addMinutes(2));
        app(DeliveryQuestion::class)->run();

        expect($check->fresh()->thanks_status)->toBe('sent')->and(rpEnviadas(ClientTemplates::THANKS))->toBe(1);
    });
});

describe('n8n', function () {
    it('solo le dice «lleva la pregunta» si la pregunta de verdad va a salir (interruptor encendido y plantilla «Activa»)', function () {
        ClienteBase::meta([ClientTemplates::QUESTION => 'PENDING', ClientTemplates::THANKS => 'APPROVED']);
        rpCancelado(501);
        expect(DeliveryQuestion::forN8n(Order::find(501)))->toBeFalse(); // le llega «cancelado_basico»

        ClienteBase::meta();
        Cache::flush();
        expect(DeliveryQuestion::forN8n(Order::find(501)))->toBeTrue();

        Setting::set(ClientTemplates::SWITCH_QUESTION, '');
        expect(DeliveryQuestion::forN8n(Order::find(501)))->toBeFalse();
    });
});

describe('el horario', function () {
    it('sale en la jornada de la tienda, de lunes a sábado de 8:00 a 19:00 (hora de Venezuela): nunca un domingo', function () {
        Carbon::setTestNow('2026-12-19 17:30:00'); // sábado
        rpCancelado();
        ClienteBase::abrirTienda();
        Carbon::setTestNow('2026-12-19 20:45:00'); // sábado en la noche, con la jornada abierta
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('scheduled');

        Carbon::setTestNow('2026-12-20 11:00:00'); // domingo
        ClienteBase::abrirTienda();
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('scheduled')->and(rpEnviadas(ClientTemplates::QUESTION))->toBe(0);

        Carbon::setTestNow('2026-12-21 08:05:00'); // lunes, en los primeros 10 minutos del horario: todavía no (revisión 2)
        ClienteBase::abrirTienda();
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->waited_at)->not->toBeNull();
        Carbon::setTestNow('2026-12-21 08:11:00'); // ya pasaron los 10 minutos: se programa a una hora al azar en la media hora
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('scheduled')->and(DeliveryCheck::sole()->waited_at)->toBeNull();
        Carbon::setTestNow(now()->addMinutes(DeliveryQuestion::OPENING_MINUTES + 1));
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('sent');
    });
});

describe('el cliente repetido y lo que escribe después', function () {
    it('el «Sí» llega aunque haya otro registro del cliente con el mismo teléfono (se valida por el teléfono de la pregunta)', function () {
        $check = rpPreguntado();
        DB::table('clients')->insert(['id' => 3, 'first_name' => '📱 Lead 4121234567', 'phone' => '+584121234567']);

        rpSi($this, $check);

        expect($check->fresh()->answer)->toBe('yes')->and($check->fresh()->alarm_at)->not->toBeNull();
        Notification::assertSentTo($this->lider, DeliveryAlarmNotification::class);

        // y el capture que manda después (guardado en el otro registro) se ve en la alarma y cuenta como señal
        WhatsappMessage::create(['client_id' => 3, 'order_id' => null, 'body' => 'el capture', 'is_from_client' => true, 'message_type' => 'incoming_message',
            'status' => 'delivered', 'sent_at' => now()->addMinute(), 'media' => ['link' => 'https://x/c.jpg', 'type' => 'image'], 'message_id' => 'wamid.CAP']);
        expect(collect(app(DeliveryQuestion::class)->presentAlarm($check->fresh())['messages'])->pluck('body')->all())->toContain('el capture')
            ->and(collect(app(UnreportedSales::class)->signals($check->fresh()))->pluck('key')->all())->toContain('media');
    });

    it('lo que escribe en las 72 horas después de la pregunta no va a la agencia aunque caiga en otro pedido abierto', function () {
        rpPreguntado();
        PedidosBase::rol('Agencia', 'Otra', 5);
        DB::table('orders')->insert(['id' => 520, 'name' => '#520', 'order_number' => '520', 'status_id' => PedidosBase::estado('Asignar a agencia'),
            'client_id' => 9, 'agent_id' => 7, 'agency_id' => 5, 'shop_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.T1', ClienteBase::texto('me lo trajo Pedro, el de la moto')))->assertOk();

        $msg = WhatsappMessage::where('message_id', 'wamid.T1')->first();
        $channels = collect((new WhatsappMessageReceived($msg))->broadcastOn())->map(fn ($c) => $c->name)->all();
        expect($msg->order_id)->toBe(520)
            ->and($channels)->not->toContain('private-orders.agency.5')
            ->and($channels)->toContain('private-orders.agent.7');
    });

    it('el repartidor de la logística propia ya no escucha el canal del chat del pedido', function () {
        $rider = PedidosBase::rol('Repartidor', 'Rider', 30);
        ClienteBase::pedido(530, ['Asignar a agencia'], ['deliverer_id' => 30]);

        expect(\App\Services\Orders\OrderAccess::canListenToOrder($rider, 530))->toBeFalse()
            ->and(\App\Services\Orders\OrderAccess::canListenToOrder($this->vendedora, 530))->toBeTrue();
    });
});

describe('la líder', function () {
    it('no ve lo que el dueño ya decidió (salvo «Esperar», que vuelve)', function () {
        $a = rpPreguntado(501);
        rpSi($this, $a, 'wamid.CA');
        Carbon::setTestNow('2026-12-15 10:00:00');
        $b = rpPreguntado(502);
        rpSi($this, $b, 'wamid.CB');

        app(UnreportedSales::class)->decide($a->fresh(), 'false_alarm', $this->admin);
        app(UnreportedSales::class)->decide($b->fresh(), 'wait', $this->admin);

        Sanctum::actingAs($this->lider);
        expect(collect($this->getJson('/api/delivery-checks/leader')->assertOk()->json('data'))->pluck('order')->all())->toBe(['#502']);
    });

    it('en un pedido rechazado la alarma dice «se rechazó», no «se canceló»', function () {
        $check = rpPreguntado(501, 'Rechazado');
        rpSi($this, $check);

        Notification::assertSentTo($this->lider, DeliveryAlarmNotification::class,
            fn ($n) => str_contains($n->toArray($this->lider)['message'], 'se rechazó') && !str_contains($n->toArray($this->lider)['message'], 'se canceló'));
    });
});

it('SchemaCheck vuelve a preguntar por una tabla que no existía (la migración pudo llegar después)', function () {
    expect(SchemaCheck::hasTable('zz_revision'))->toBeFalse();
    Schema::create('zz_revision', fn ($t) => $t->id());

    Carbon::setTestNow(now()->addMinutes(2));

    expect(SchemaCheck::hasTable('zz_revision'))->toBeTrue();
});

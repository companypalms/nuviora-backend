<?php

use App\Events\WhatsappMessageReceived;
use App\Models\AgencyCharge;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\PayNotice;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Clients\PayNotices;
use App\Services\Clients\UnreportedSales;
use App\Services\Inventory\AgencyCharges;
use App\Services\Inventory\AgencyHolds;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\PuntoCero;
use App\Services\Metrics\Period;
use App\Services\Metrics\Readers\CheckReader;
use App\Services\Payments\PaymentAccounts;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// CLIENTE · lo que encontraron las tres revisiones de la rama ya rebasada sobre la .227 (15/12/2026): los interruptores
// encendidos al publicar sin duplicar mensajes con el n8n viejo, el horario de n8n y las fiestas, la segunda cancelación, la
// salida que la S1 ya no contaba, lo privado, las señales viejas, la comprobación de los números, lo retenido que delataba al
// cliente, lo devuelto que se trababa, «Por descontar» y los pagos que cambia la agencia. En la base en memoria; Meta de mentira.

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
    Setting::set(ClientTemplates::SWITCH_PAY, '2026-12-15 08:00:00');
    Setting::set(PuntoCero::SETTING, '');
    Setting::set(CustodyCases::SETTING_SWITCH, '2026-12-01 08:00:00');
    Setting::set('rate_binance_usd', '500');
    DB::table('warehouses')->insert(['id' => 2, 'user_id' => 4, 'name' => 'Bodega PYP']);
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido que salió con el motorizado y la vendedora canceló ahora (con su pregunta programada). */
function srCancelado(int $id = 501, array $estados = ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades']): Order
{
    ClienteBase::pedido($id, $estados);
    ClienteBase::pasa($id, 'Cancelado');
    app(DeliveryQuestion::class)->onStatusChange(Order::find($id), 'Cancelado');

    return Order::find($id);
}

/** Lo que n8n manda por el sistema (POST /external/whatsapp/send guarda la plantilla en el chat del pedido). */
function srN8n(int $orderId, string $template = 'cancelado_basico', string $status = 'sent'): WhatsappMessage
{
    return WhatsappMessage::create(['order_id' => $orderId, 'client_id' => 9, 'body' => "Plantilla: {$template}", 'is_from_client' => false,
        'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'template_name' => $template, 'status' => $status, 'sent_at' => now()]);
}

function srPreguntas(): int
{
    return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/P1/messages')
        && ($pair[0]->data()['template']['name'] ?? null) === ClientTemplates::QUESTION)->count();
}

function srCanales(WhatsappMessage $m): array
{
    return collect((new WhatsappMessageReceived($m->fresh()->load('client', 'order')))->broadcastOn())->map(fn ($c) => $c->name)->all();
}

function srCierre(string $start, array $extra = []): AgencyWeeklyClosure
{
    return AgencyWeeklyClosure::forceCreate($extra + ['agency_id' => 4, 'period_start' => $start, 'period_end' => Carbon::parse($start)->addDays(6)->toDateString(),
        'status' => AgencyWeeklyClosure::READY, 'final_approved_total' => 100]);
}

/** Lo retenido de una pieza perdida en la calle sin decidir (su caso existe: si no, el cálculo de lo retenido lo soltaría). */
function srRetenido(float $amount, int $orderId = 901): AgencyCharge
{
    $case = CustodyCase::forceCreate(['kind' => 'return', 'order_id' => $orderId, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1,
        'status' => 'missing', 'why' => 'Cancelado', 'left_at' => now()->subDays(2), 'due_at' => now()->subDays(2)->setTime(19, 0)]);

    return AgencyCharge::create(['agency_id' => 4, 'kind' => AgencyHolds::KIND_HOLD, 'hold_key' => "case:{$case->id}", 'custody_case_id' => $case->id,
        'quantity' => 1, 'amount_usd' => $amount, 'description' => AgencyHolds::DESCRIPTION, 'status' => 'pending']);
}

/** El pedido con los pagos que guardó la vendedora (10 US$ por pago móvil a 400) y después los que dejó $quien. */
function srPagos(int $id, User $vendedora, ?User $quien, array $pagos): void
{
    ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor'], ['payment_account_id' => 1, 'payment_account_at' => now()]);
    DB::table('order_payments')->insert(['order_id' => $id, 'method' => 'PAGOMOVIL', 'amount' => 10, 'rate' => 400]);
    PayNotices::rememberBasis(Order::find($id), $vendedora);
    if ($quien) {
        DB::table('order_payments')->where('order_id', $id)->delete();
        foreach ($pagos as $p) {
            DB::table('order_payments')->insert(['order_id' => $id] + $p);
        }
        PayNotices::rememberBasis(Order::find($id), $quien);
    }
    ClienteBase::pasa($id, 'En ruta');
    app(PayNotices::class)->onStatusChange(Order::find($id), 'En ruta');
}

function srMontoEnviado(): ?string
{
    $r = collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->first(fn (HttpRequest $r) => str_contains($r->url(), '/P1/messages') && ($r->data()['template']['name'] ?? null) === ClientTemplates::PAY);

    return $r ? collect($r->data()['template']['components'])->firstWhere('type', 'body')['parameters'][3]['text'] : null;
}

function srMigracion(): object
{
    return require database_path('migrations/2026_12_15_093723_clients_switches_on_at_publish.php');
}

describe('n8n y la pregunta: un solo mensaje (los interruptores encendidos al publicar)', function () {
    it('con el flujo viejo de n8n, al cliente le llega «cancelado_basico» y la pregunta no sale; sin eso, sale', function () {
        srCancelado(501);
        srCancelado(502);
        Carbon::setTestNow(now()->addMinutes(2)); // n8n (flujo viejo) manda su «cancelado» a los 2 minutos
        srN8n(501);
        ClienteBase::abrirTienda();
        Carbon::setTestNow('2026-12-15 13:01:00');
        app(DeliveryQuestion::class)->run();

        $viejo = DeliveryCheck::where('order_id', 501)->sole();
        expect($viejo->status)->toBe('skipped')->and($viejo->skip_reason)->toContain('cancelado_basico')
            ->and(DeliveryCheck::where('order_id', 502)->sole()->status)->toBe('sent')
            ->and(srPreguntas())->toBe(1)
            ->and(ClientTemplates::oldN8nSkips())->toBe(1)
            ->and(app(ClientTemplates::class)->state('question')['n8n_old'])->toBe(1);
    });

    it('un «cancelado_basico» de una cancelación anterior, o uno que falló, no la frena', function () {
        ClienteBase::pedido(503, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades']);
        Carbon::setTestNow('2026-12-14 10:00:00');
        srN8n(503); // el de ayer
        Carbon::setTestNow('2026-12-15 10:00:00');
        ClienteBase::pasa(503, 'Cancelado');
        app(DeliveryQuestion::class)->onStatusChange(Order::find(503), 'Cancelado');
        srCancelado(504);
        srN8n(504, 'cancelado_basico', 'failed'); // no le llegó
        ClienteBase::abrirTienda();
        Carbon::setTestNow('2026-12-15 13:01:00');
        app(DeliveryQuestion::class)->run();

        expect(DeliveryCheck::where('order_id', 503)->sole()->status)->toBe('sent')
            ->and(DeliveryCheck::where('order_id', 504)->sole()->status)->toBe('sent');
    });

    it('a n8n solo le dice «lleva la pregunta» con la pregunta de esta cancelación: una que salió por la cancelación anterior no cuenta', function () {
        srCancelado(501);
        expect(DeliveryQuestion::forN8n(Order::find(501)))->toBeTrue();
        ClienteBase::abrirTienda();
        Carbon::setTestNow('2026-12-15 13:01:00');
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('sent')
            ->and(DeliveryQuestion::forN8n(Order::find(501)))->toBeTrue(); // un n8n que llega tarde: ya le salió la pregunta de ESTA cancelación

        // El Admin lo reabre y se cancela otra vez sin volver a salir: no hay pregunta nueva, n8n manda su «cancelado»
        ClienteBase::pasa(501, 'Llamado 1');
        ClienteBase::pasa(501, 'Cancelado');
        app(DeliveryQuestion::class)->onStatusChange(Order::find(501), 'Cancelado');

        expect(DeliveryCheck::count())->toBe(1)->and(DeliveryQuestion::forN8n(Order::find(501)))->toBeFalse();
    });

    it('si Meta no contesta justo cuando n8n pregunta, n8n manda su «cancelado» y la pregunta ya no sale (nunca los dos)', function () {
        srCancelado(501);
        \Illuminate\Support\Facades\Cache::flush(); // lo que se guardó de Meta al programarla
        ClienteBase::$metaCaida = true;
        expect(DeliveryQuestion::forN8n(Order::find(501)))->toBeFalse();

        Carbon::setTestNow(now()->addMinutes(2));
        srN8n(501);
        ClienteBase::$metaCaida = false;
        ClienteBase::abrirTienda();
        Carbon::setTestNow('2026-12-15 13:01:00');
        app(DeliveryQuestion::class)->run();

        expect(DeliveryCheck::sole()->status)->toBe('skipped')->and(srPreguntas())->toBe(0);
    });
});

describe('el horario de n8n (regla 18) y las fiestas', function () {
    it('con la agencia de 9 a 19, sale después de las 9:10 aunque el equipo trabaje desde las 8 (como n8n, que manda primero)', function () {
        DB::table('users')->where('id', 4)->update(['agency_schedule' => json_encode([1 => ['09:00', '19:00'], 2 => ['09:00', '19:00'], 3 => ['09:00', '19:00'],
            4 => ['09:00', '19:00'], 5 => ['09:00', '19:00'], 6 => ['09:00', '17:00'], 7 => null])]);
        Carbon::setTestNow('2026-12-21 06:00:00'); // lunes, antes de abrir
        srCancelado(501);
        DeliveryCheck::sole()->update(['due_at' => '2026-12-21 07:30:00']);
        Carbon::setTestNow('2026-12-21 08:30:00');
        ClienteBase::abrirTienda();
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->waited_at)->not->toBeNull()
            ->and(DeliveryQuestion::windowToday(User::find(4), now()))->toBe([9.0, 19.0]);

        Carbon::setTestNow('2026-12-21 09:05:00'); // en los primeros 10 minutos de la agencia: n8n manda lo suyo
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->waited_at)->not->toBeNull();

        Carbon::setTestNow('2026-12-21 09:11:00');
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->waited_at)->toBeNull()->and(DeliveryCheck::sole()->due_at->gte(now()))->toBeTrue();
        Carbon::setTestNow('2026-12-21 09:42:00');
        app(DeliveryQuestion::class)->run();
        expect(DeliveryCheck::sole()->status)->toBe('sent');
    });

    it('si el horario de la agencia nunca coincide con el del equipo, vale el del equipo (como n8n)', function () {
        DB::table('users')->where('id', 4)->update(['agency_works_from' => '20:00:00', 'agency_works_until' => '23:00:00']);

        expect(DeliveryQuestion::windowToday(User::find(4), Carbon::parse('2026-12-21 10:00:00')))->toBe([8.0, 19.0])
            ->and(DeliveryQuestion::windowToday(User::find(4), Carbon::parse('2026-12-20 10:00:00')))->toBeNull(); // domingo
    });

    it('lo que espera la apertura no vence: cancelado el 23/12 en la noche, con la tienda cerrada el 24 y el 25, sale el 26 al abrir', function () {
        Carbon::setTestNow('2026-12-23 18:00:00');
        srCancelado(501);
        expect(DeliveryQuestion::forN8n(Order::find(501)))->toBeTrue(); // n8n no le manda «cancelado_basico»
        DeliveryCheck::sole()->update(['due_at' => '2026-12-23 19:30:00']);
        foreach (['2026-12-23 19:31:00', '2026-12-24 10:00:00', '2026-12-25 10:00:00', '2026-12-26 08:05:00'] as $at) {
            Carbon::setTestNow($at); // la jornada no se abre el 24 ni el 25
            app(DeliveryQuestion::class)->run();
            expect(DeliveryCheck::sole()->status)->toBe('scheduled');
        }
        Carbon::setTestNow('2026-12-26 08:15:00'); // sábado: abre la tienda
        ClienteBase::abrirTienda();
        app(DeliveryQuestion::class)->run();
        Carbon::setTestNow('2026-12-26 08:46:00');
        app(DeliveryQuestion::class)->run();

        expect(DeliveryCheck::sole()->status)->toBe('sent')->and(srPreguntas())->toBe(1);
    });

    it('con más de 14 días esperando ya no se pregunta', function () {
        srCancelado(501);
        DeliveryCheck::sole()->update(['triggered_at' => now()->subDays(15), 'due_at' => now()->subDays(15), 'waited_at' => now()->subDays(15)]);
        ClienteBase::abrirTienda();
        app(DeliveryQuestion::class)->run();

        expect(DeliveryCheck::sole()->status)->toBe('skipped')->and(DeliveryCheck::sole()->skip_reason)->toContain('14 días');
    });

    it('el pedido dice la hora de verdad: lo cancelado en la noche sale al abrir, no «cerca de las 20:15»', function () {
        Carbon::setTestNow('2026-12-15 18:30:00');
        srCancelado(501);
        DeliveryCheck::sole()->update(['due_at' => '2026-12-15 20:15:00']);
        expect(app(DeliveryQuestion::class)->forOrder(Order::find(501))['due_label'])->toBe('al abrir el próximo día de trabajo');

        DeliveryCheck::sole()->update(['due_at' => '2026-12-15 18:50:00']);
        expect(app(DeliveryQuestion::class)->forOrder(Order::find(501))['due_label'])->toBe('cerca de las 18:50');

        Carbon::setTestNow('2026-12-16 06:00:00');
        DeliveryCheck::sole()->update(['due_at' => '2026-12-16 07:00:00']);
        expect(app(DeliveryQuestion::class)->forOrder(Order::find(501))['due_label'])->toBe('hoy, al abrir');
    });
});

describe('la salida que cuenta para la pregunta', function () {
    it('el pedido «En ruta» que se pospuso, la agencia confirmó «Llegó» (S1) y después se canceló, lleva su pregunta (la forma B)', function () {
        ClienteBase::pedido(520, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Programado para otro dia']);
        CustodyCase::forceCreate(['kind' => CustodyCases::HOLD, 'order_id' => 520, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1,
            'quantity_back' => 1, 'status' => 'returned', 'why' => 'Programado para otro dia', 'left_at' => now()->subHours(3),
            'confirmed_at' => now()->subMinutes(30), 'created_at' => now()->subHour()]);
        $order = Order::find(520);
        expect(app(CustodyCases::class)->leftWithRider($order))->toBeNull(); // para la pieza ya no está con el motorizado

        ClienteBase::pasa(520, 'Cancelado');
        app(DeliveryQuestion::class)->onStatusChange(Order::find(520), 'Cancelado');

        $check = DeliveryCheck::where('order_id', 520)->sole();
        expect($check->status)->toBe('scheduled')
            ->and($check->left_at->format('H:i'))->toBe(now()->subHours(3)->format('H:i')); // salió con «Asignado a repartidor»
    });

    it('un pedido que nunca salió de la bodega no lleva pregunta', function () {
        ClienteBase::pedido(521, ['Asignar a agencia']);
        ClienteBase::pasa(521, 'Cancelado');

        expect(app(DeliveryQuestion::class)->onStatusChange(Order::find(521), 'Cancelado'))->toBeNull();
    });
});

describe('lo privado', function () {
    it('lo que la vendedora le escribe en otro pedido abierto, en las 72 horas después de la pregunta, no va al canal de la agencia', function () {
        srCancelado(501);
        ClienteBase::abrirTienda();
        Carbon::setTestNow('2026-12-15 13:01:00');
        app(DeliveryQuestion::class)->run();
        ClienteBase::pedido(530, ['Asignar a agencia', 'Asignado a repartidor']);
        Carbon::setTestNow('2026-12-15 14:00:00');
        $dentro = WhatsappMessage::create(['order_id' => 530, 'client_id' => 9, 'body' => '¿Nos dices quién te lo entregó?', 'is_from_client' => false,
            'message_type' => WhatsappMessage::TYPE_AGENT, 'status' => 'sent', 'sent_at' => now()]);
        Carbon::setTestNow('2026-12-19 14:00:00');
        $despues = WhatsappMessage::create(['order_id' => 530, 'client_id' => 9, 'body' => 'Tu pedido va en camino', 'is_from_client' => false,
            'message_type' => WhatsappMessage::TYPE_AGENT, 'status' => 'sent', 'sent_at' => now()]);

        expect(srCanales($dentro))->not->toContain('private-orders.agency.4')->and(srCanales($dentro))->toContain('private-orders.agent.7')
            ->and(srCanales($despues))->toContain('private-orders.agency.4');
    });

    it('lo que contestó el cliente solo lo ven el dueño, el gerente, el master y la vendedora (una cuenta de otro rol, no)', function () {
        srCancelado(501);
        Sanctum::actingAs(PedidosBase::rol('Shopify', 'Integración', 40));
        $this->getJson('/api/orders/501/client-messages')->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/orders/501/client-messages')->assertOk();
    });

    it('a la agencia no le llega cuántos mensajes del cliente hay sin leer', function () {
        srCancelado(501);
        ClienteBase::pedido(531, ['Asignar a agencia', 'Asignado a repartidor']);
        WhatsappMessage::create(['order_id' => 531, 'client_id' => 9, 'body' => 'hola', 'is_from_client' => true, 'message_type' => WhatsappMessage::TYPE_INCOMING,
            'status' => 'delivered', 'sent_at' => now()]);

        Sanctum::actingAs($this->agencia);
        expect(Order::find(531)->whatsapp_unread_count)->toBe(0);
        Sanctum::actingAs($this->admin);
        expect(Order::find(531)->whatsapp_unread_count)->toBe(1);
    });
});

describe('las señales para cobrar', function () {
    it('una foto que el cliente manda después de las 72 horas de la pregunta no cuenta como segunda señal', function () {
        srCancelado(501);
        ClienteBase::abrirTienda();
        Carbon::setTestNow('2026-12-15 13:01:00');
        app(DeliveryQuestion::class)->run();
        $check = DeliveryCheck::sole();
        $check->update(['answer' => 'yes', 'answered_at' => now(), 'alarm_at' => now()]);
        $foto = fn () => WhatsappMessage::create(['order_id' => null, 'client_id' => 9, 'body' => '', 'media' => ['link' => 'x.jpg', 'type' => 'image'],
            'is_from_client' => true, 'message_type' => WhatsappMessage::TYPE_INCOMING, 'status' => 'delivered', 'sent_at' => now()]);

        Carbon::setTestNow('2026-12-20 10:00:00'); // 5 días después, otra compra
        $foto();
        $signals = fn () => collect(app(UnreportedSales::class)->signals($check->fresh()))->pluck('key')->all();
        expect($signals())->not->toContain('media');

        Carbon::setTestNow('2026-12-16 10:00:00'); // al día siguiente de la pregunta
        $foto();
        expect($signals())->toContain('media');
    });
});

describe('la comprobación de los números', function () {
    it('la venta no reportada que se cobró cuenta como entregada también en el segundo camino (no sale «no cuadra»)', function () {
        if (!Schema::hasColumn('orders', 'refunded_usd')) {
            Schema::table('orders', fn ($t) => $t->decimal('refunded_usd', 10, 2)->nullable());
        }
        // sqlite no tiene LEAST (MariaDB sí): la misma función, solo para la prueba
        DB::connection()->getPdo()->sqliteCreateFunction('LEAST', fn (...$v) => min($v), -1);
        ClienteBase::pedido(540, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado']);
        ClienteBase::pedido(541, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado'], ['unreported_sale_at' => now()]);
        ClienteBase::pedido(542, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);

        $sales = app(CheckReader::class)->sales(Period::fromPreset('7d', null, null, CarbonImmutable::now()));

        expect($sales['delivered'])->toBe(2)->and($sales['not_delivered'])->toBe(1)->and($sales['open'])->toBe(0)
            ->and($sales['revenue_all'])->toBe(50.0);
    });
});

describe('lo retenido y el cierre', function () {
    it('lo retenido que nace después de aprobar el cierre espera al siguiente: la agencia no lo ve cambiar a la mañana siguiente', function () {
        $semana = srCierre('2026-12-07', ['approved_at' => '2026-12-14 15:00:00']);
        $antes = srRetenido(20, 901);
        $antes->forceFill(['created_at' => '2026-12-14 05:00:00'])->save();
        $nuevo = srRetenido(30, 902); // hoy a las 10:00, después de aprobarse

        app(AgencyCharges::class)->assign($semana);
        expect($antes->fresh()->closure_id)->toBe($semana->id)->and($nuevo->fresh()->closure_id)->toBeNull()
            ->and(collect(app(AgencyCharges::class)->forAgencyView(4))->sum('amount'))->toBe(20.0)
            // no es «no cabe»: espera a propósito
            ->and(app(CustodyCases::class)->unreturnedByAgency()['PYP']['overflow'] ?? 0.0)->toBe(0.0);

        // Se paga esa semana y se aprueba la siguiente: ahí sí entra
        $semana->update(['status' => AgencyWeeklyClosure::PAID]);
        $siguiente = srCierre('2026-12-14', ['approved_at' => '2026-12-21 15:00:00']);
        app(AgencyCharges::class)->assign($siguiente);
        expect($nuevo->fresh()->closure_id)->toBe($siguiente->id);
    });

    it('lo que se le devuelve de lo retenido se reserva primero, aunque un descuento más viejo no quepa', function () {
        $semana = srCierre('2026-12-07', ['final_approved_total' => 10]);
        $grande = AgencyCharge::create(['agency_id' => 4, 'quantity' => 1, 'amount_usd' => 50, 'description' => 'faltante', 'status' => 'pending']);
        $devuelto = AgencyCharge::create(['agency_id' => 4, 'kind' => AgencyHolds::KIND_RELEASE, 'hold_key' => 'case:9', 'quantity' => 1, 'amount_usd' => -15,
            'description' => AgencyHolds::RELEASE_DESCRIPTION, 'status' => 'pending']);

        $total = app(AgencyCharges::class)->assign($semana);

        expect($devuelto->fresh()->closure_id)->toBe($semana->id)->and($grande->fresh()->closure_id)->toBeNull()->and($total)->toBe(-15.0);
    });

    it('«Por descontar» de «Conteos de agencias» cuenta solo los descuentos (no lo retenido ni lo devuelto)', function () {
        AgencyCharge::create(['agency_id' => 4, 'quantity' => 1, 'amount_usd' => 12, 'description' => 'faltante', 'status' => 'pending']);
        srRetenido(40);
        AgencyCharge::create(['agency_id' => 4, 'kind' => AgencyHolds::KIND_RELEASE, 'hold_key' => 'case:9', 'quantity' => 1, 'amount_usd' => -15,
            'description' => AgencyHolds::RELEASE_DESCRIPTION, 'status' => 'pending']);

        expect(AgencyCharges::pendingByAgency()[4])->toBe(['total' => 12.0, 'count' => 1]);
    });
});

describe('el aviso con los pagos de la vendedora', function () {
    beforeEach(function () {
        DB::table('company_accounts')->insert(['id' => 1, 'name' => 'Banesco Tienda', 'method' => PaymentAccounts::KIND, 'details' => json_encode([
            ['label' => 'Banco', 'value' => 'Banesco'], ['label' => 'Teléfono', 'value' => '04141234567'], ['label' => 'Cédula', 'value' => 'V-12345678']])]);
    });

    it('si la agencia cambia «Pago Móvil» por «Dólares» antes de salir, el cliente igual recibe la cuenta de la tienda con el monto de la vendedora', function () {
        srPagos(601, $this->vendedora, $this->agencia, [['method' => 'DOLARES_EFECTIVO', 'amount' => 25, 'rate' => null]]);
        app(PayNotices::class)->run();

        expect(PayNotice::sole()->status)->toBe('sent')->and(srMontoEnviado())->toBe('4.000,00');
    });

    it('si la agencia baja el pago móvil a 1 US$ (y el resto en efectivo), el monto sigue siendo el de la vendedora', function () {
        srPagos(602, $this->vendedora, $this->agencia, [['method' => 'PAGOMOVIL', 'amount' => 1, 'rate' => 400], ['method' => 'DOLARES_EFECTIVO', 'amount' => 24, 'rate' => null]]);
        app(PayNotices::class)->run();

        expect(srMontoEnviado())->toBe('4.000,00');
    });

    it('lo que cambia la vendedora (o el Admin) sí cuenta', function () {
        srPagos(603, $this->vendedora, $this->admin, [['method' => 'PAGOMOVIL', 'amount' => 5, 'rate' => 400]]);
        app(PayNotices::class)->run();

        expect(srMontoEnviado())->toBe('2.000,00');
    });

    it('el pedido que la vendedora dejó en efectivo y el cliente decide pagar por pago móvil también recibe la cuenta', function () {
        ClienteBase::pedido(604, ['Asignar a agencia', 'Asignado a repartidor'], ['payment_account_id' => 1, 'payment_account_at' => now()]);
        DB::table('order_payments')->insert(['order_id' => 604, 'method' => 'DOLARES_EFECTIVO', 'amount' => 25]);
        PayNotices::rememberBasis(Order::find(604), $this->vendedora);
        DB::table('order_payments')->where('order_id', 604)->delete();
        DB::table('order_payments')->insert(['order_id' => 604, 'method' => 'PAGOMOVIL', 'amount' => 10, 'rate' => 400]);
        PayNotices::rememberBasis(Order::find(604), $this->agencia);
        ClienteBase::pasa(604, 'En ruta');
        app(PayNotices::class)->onStatusChange(Order::find(604), 'En ruta');
        app(PayNotices::class)->run();

        expect(PayNotice::sole()->status)->toBe('sent')->and(srMontoEnviado())->toBe('4.000,00');
    });
});

describe('los interruptores al publicar', function () {
    it('enciende los dos, lo anota en el registro del inventario y correrla otra vez no cambia nada', function () {
        DB::table('settings')->whereIn('key', [ClientTemplates::SWITCH_QUESTION, ClientTemplates::SWITCH_PAY])->delete();

        srMigracion()->up();
        $desde = Setting::get(ClientTemplates::SWITCH_PAY);
        expect(ClientTemplates::on('question'))->toBeTrue()->and(ClientTemplates::on('pay'))->toBeTrue()
            ->and(DB::table('inventory_audit_logs')->whereIn('action', ['clients_question_on', 'clients_pay_on'])->count())->toBe(2);

        Carbon::setTestNow(now()->addHour());
        srMigracion()->up();
        expect(Setting::get(ClientTemplates::SWITCH_PAY))->toBe($desde)
            ->and(DB::table('inventory_audit_logs')->whereIn('action', ['clients_question_on', 'clients_pay_on'])->count())->toBe(2);
    });

    it('si el dueño ya lo había apagado, no lo enciende; y volver atrás apaga solo lo que encendió ella', function () {
        DB::table('settings')->where('key', ClientTemplates::SWITCH_PAY)->delete();
        Setting::set(ClientTemplates::SWITCH_QUESTION, ''); // el dueño lo apagó

        srMigracion()->up();
        expect(ClientTemplates::on('question'))->toBeFalse()->and(ClientTemplates::on('pay'))->toBeTrue();

        srMigracion()->down();
        expect(ClientTemplates::on('pay'))->toBeFalse()->and(ClientTemplates::on('question'))->toBeFalse();
    });
});

describe('la guía en PDF al tocar «Sí, me lo entregaron» (la tabla de la S4)', function () {
    beforeEach(function () {
        (require database_path('migrations/2026_11_08_120000_add_delivery_pdf_to_products.php'))->up();
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::disk('public')->put('products/pdfs/guia.pdf', '%PDF-1.4 guia');
        Http::fake(['graph.facebook.com/v21.0/P1/media' => Http::response(['id' => 'media-1'])]); // la subida del PDF a Meta
    });

    /** La pregunta que ya salió para el pedido 501 (Solo Brillo, con su guía en PDF si $guia). */
    function srPreguntadoConGuia(bool $guia = true): DeliveryCheck
    {
        srCancelado(501);
        if ($guia) {
            DB::table('products')->where('id', 50)->update(['delivery_pdf_path' => 'products/pdfs/guia.pdf', 'delivery_pdf_name' => 'Guia Solo Brillo.pdf',
                'delivery_pdf_since' => '2026-12-01 00:00:00']);
        }
        ClienteBase::abrirTienda();
        Carbon::setTestNow('2026-12-15 13:01:00');
        app(DeliveryQuestion::class)->run();

        return DeliveryCheck::sole();
    }

    function srGuiasEnviadas(): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/P1/messages') && ($pair[0]->data()['type'] ?? null) === 'document')->count();
    }

    it('le llega la guía de su producto (PDF suelto: el botón le abrió la ventana), una sola vez aunque toque «Sí» otra vez', function () {
        $check = srPreguntadoConGuia();
        $si = fn (string $id) => $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook($id, ClienteBase::boton((string) $check->wa_id, 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();
        $si('wamid.C1');
        $si('wamid.C2');

        $mensaje = WhatsappMessage::where('order_id', 501)->whereNotNull('media')->sole();
        expect(srGuiasEnviadas())->toBe(1)
            ->and(DB::table('delivery_pdf_sends')->where('client_id', 9)->where('product_id', 50)->value('status'))->toBe('sent')
            ->and($mensaje->media['type'])->toBe('document')
            ->and(DeliveryQuestion::isPrivate($mensaje))->toBeTrue(); // no va al canal en vivo de la agencia
    });

    it('si ya le llegó esa guía con una entrega anterior, no se repite; un producto sin guía no manda nada', function () {
        $check = srPreguntadoConGuia();
        DB::table('delivery_pdf_sends')->insert(['client_id' => 9, 'product_id' => 50, 'order_id' => null, 'status' => 'sent', 'attempts' => 1,
            'sent_at' => now()->subMonth(), 'created_at' => now()->subMonth(), 'updated_at' => now()->subMonth()]);
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C1', ClienteBase::boton((string) $check->wa_id, 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();
        expect(srGuiasEnviadas())->toBe(0)->and($check->fresh()->alarm_at)->not->toBeNull();

        DB::table('delivery_pdf_sends')->delete();
        DB::table('products')->where('id', 50)->update(['delivery_pdf_path' => null]);
        expect(app(\App\Services\WhatsApp\DeliveryPdfSender::class)->sendForConfirmedDelivery(Order::find(501)))->toBe(0)
            ->and(srGuiasEnviadas())->toBe(0);
    });
});

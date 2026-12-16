<?php

use App\Models\ButtonConfirmation;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\OrderAssignedNotification;
use App\Services\Attention\AutoAccount;
use App\Services\Attention\ConfirmByButton;
use App\Services\Attention\ConfirmTemplates;
use App\Services\Clients\PayNotices;
use App\Services\CommissionService;
use App\Services\CrmAssignmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BotonBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// La IA como primera línea, etapa B «Confirmar con el botón» (dueño, 15/12/2026: «apruebo todo»). El cliente toca «Sí,
// confirmar pedido» en la confirmación de n8n: si el pedido puede salir hoy, el sistema lo confirma solo (sin IA), le pregunta
// cómo va a pagar con la plantilla nueva, anota el pago por el total como la vendedora, le pide la ubicación si falta y lo pasa a
// «Asignar a agencia». El pedido queda de la cuenta «Atención automática» (sin comisión). Lo que no cumple, o lo que el cliente
// escribe, sigue o vuelve con la vendedora, con el motivo. Nace apagado. En la base en memoria; Meta y n8n de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes
    BotonBase::esquema();
    PedidosBase::fingir(true);
    BotonBase::meta();
    [$this->admin, $this->agencia, $this->gigi] = BotonBase::negocio();
});

afterEach(fn () => Carbon::setTestNow());

/** El cliente toca «Sí, confirmar pedido» en la confirmación del pedido (o lo que diga $texto, en el mensaje $contexto). */
function bbSi(int $id = 701, string $wamid = 'wamid.T1', string $texto = 'Sí, confirmar pedido', ?string $contexto = null, string $from = '584121234567'): void
{
    test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook($wamid, ClienteBase::boton($contexto ?? "wamid.CONF{$id}", $texto), $from))->assertOk();
}

/** El cliente contesta cómo va a pagar (el botón de la pregunta). */
function bbPago(string $code, string $wamid = 'wamid.T2', ?ButtonConfirmation $row = null): void
{
    $row ??= ButtonConfirmation::sole();
    test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook($wamid, ClienteBase::boton((string) $row->pay_wa_id, ConfirmTemplates::BUTTONS[$code], "COMOPAGA|{$row->id}|{$code}")))->assertOk();
}

function bbUbicacion(string $wamid = 'wamid.T3'): void
{
    test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook($wamid, BotonBase::ubicacion()))->assertOk();
}

function bbLog(int $id = 701): string
{
    return DB::table('order_activity_logs')->where('order_id', $id)->orderBy('id')->pluck('description')->implode(' | ');
}

describe('nace apagado', function () {
    it('con el interruptor apagado, tocar «Sí» no cambia nada: lo atiende la vendedora, como hoy', function () {
        BotonBase::pedido();
        bbSi();

        $order = Order::find(701);
        expect(ButtonConfirmation::count())->toBe(0)
            ->and((int) $order->agent_id)->toBe(7)
            ->and($order->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'))
            ->and(BotonBase::enviadas(ConfirmTemplates::PAY))->toBe([])
            ->and(ConfirmByButton::on())->toBeFalse()
            ->and(ConfirmByButton::products())->toBe([]);
    });

    it('encendido, pero sin el producto en la lista: tampoco (y no deja rastro)', function () {
        BotonBase::encender([99]);
        BotonBase::pedido();
        bbSi();

        expect(ButtonConfirmation::count())->toBe(0)->and((int) Order::find(701)->agent_id)->toBe(7);
    });
});

describe('el camino completo', function () {
    it('«Sí» → «Pago móvil» → la ubicación → «Asignar a agencia», de la cuenta «Atención automática»', function () {
        BotonBase::encender();
        BotonBase::pedido();

        // 1. Toca «Sí, confirmar pedido»: el pedido pasa a «Atención automática» y le llega la pregunta de cómo paga
        bbSi();
        $row = ButtonConfirmation::sole();
        $cuenta = BotonBase::cuenta();
        $order = Order::find(701);
        expect($row->status)->toBe(ButtonConfirmation::WAITING_PAY)
            ->and((int) $row->from_agent_id)->toBe(7)
            ->and((int) $order->agent_id)->toBe($cuenta->id)
            ->and($cuenta->names)->toBe('Atención automática')
            ->and($cuenta->role->description)->toBe('Vendedor')
            ->and($order->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'))
            ->and($row->due_at->format('Y-m-d H:i'))->toBe('2026-12-15 11:00');
        $pregunta = BotonBase::enviadas(ConfirmTemplates::PAY);
        expect($pregunta)->toHaveCount(1)
            ->and($pregunta[0]['to'])->toBe('584121234567')
            ->and($pregunta[0]['template']['components'][0]['parameters'])->toBe([['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => 'Solo Brillo']])
            ->and(collect($pregunta[0]['template']['components'])->where('type', 'button')->pluck('parameters.0.payload')->all())
            ->toBe(["COMOPAGA|{$row->id}|PAGOMOVIL", "COMOPAGA|{$row->id}|EFECTIVO", "COMOPAGA|{$row->id}|OTRA"])
            // en el chat queda lo que le llegó (sin dólares, sin la tasa, sin nombrar a una IA)
            ->and(WhatsappMessage::where('template_name', ConfirmTemplates::PAY)->value('body'))
            ->toBe("¡Listo, Ana! ✅ Tu pedido de Solo Brillo quedó confirmado.\n\nPara terminar, ¿cómo vas a pagar al recibir? Toca una opción 👇🏻");

        // 2. «Pago móvil»: el pago por el total, con la tasa Binance (como la vendedora), su cuenta, y le pide la ubicación
        bbPago('PAGOMOVIL');
        $pago = DB::table('order_payments')->where('order_id', 701)->sole();
        $order->refresh();
        expect([$pago->method, (float) $pago->amount, (float) $pago->rate])->toBe(['PAGOMOVIL', 25.0, 400.0])
            ->and((int) $order->payment_account_id)->toBe(1)
            ->and(PayNotices::basis($order)->all())->toEqual([['amount' => 25, 'rate' => 400, 'binance_usd_rate' => null]])
            ->and((int) DB::table('pay_notice_bases')->where('order_id', 701)->value('saved_by'))->toBe($cuenta->id)
            ->and($row->fresh()->status)->toBe(ButtonConfirmation::WAITING_LOCATION)
            ->and($row->fresh()->pay_method)->toBe('PAGOMOVIL');
        $ubicacion = BotonBase::enviadas(ConfirmTemplates::LOCATION);
        expect($ubicacion)->toHaveCount(1)
            ->and($ubicacion[0]['template']['components'][0]['parameters'])->toBe([['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => '#701']]);

        // 3. Manda su ubicación: entra sola al pedido y pasa a «Asignar a agencia», con la agencia de su ciudad
        Carbon::setTestNow('2026-12-15 10:04:00');
        bbUbicacion();
        $order->refresh();
        expect($order->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))
            ->and((int) $order->agency_id)->toBe(4)
            ->and((int) $order->agent_id)->toBe($cuenta->id)
            ->and($order->location)->toBe('https://www.google.com/maps?q=10.4806,-66.9036')
            ->and($row->fresh()->status)->toBe(ButtonConfirmation::DONE)
            ->and($row->fresh()->done_at->format('H:i'))->toBe('10:04')
            // la respuesta corta, libre (respondió hace un momento: su ventana de 24 horas está abierta)
            ->and(BotonBase::textos())->toBe(['¡Gracias, Ana! 🙌 Ya tenemos todo: tu pedido pasó a la ruta de entrega. Te avisamos por aquí cuando vaya en camino 🚚'])
            ->and(bbLog())->toContain('El cliente tocó «Sí, confirmar pedido»: el sistema lo confirmó y lo pasó a «Atención automática»')
            ->and(bbLog())->toContain('Si no contesta en 1 hora de trabajo, o escribe algo, vuelve a Gigi.')
            ->and(bbLog())->toContain('El cliente eligió «Pago móvil» en WhatsApp: quedó anotado el pago por el total.')
            ->and(bbLog())->toContain('La atención automática lo pasó a «Asignar a agencia»: el cliente confirmó con el botón, eligió «Pago móvil»');
        // n8n se enteró de los cambios de estado (como siempre) y nada más salió a otro lado
        expect(collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'n8n.prueba'))->count())->toBeGreaterThan(0);
    });

    it('«Efectivo» con la ubicación ya en el pedido: anota el efectivo por el total y pasa directo a la agencia', function () {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('EFECTIVO');

        $pago = DB::table('order_payments')->where('order_id', 701)->sole();
        expect([$pago->method, (float) $pago->amount, $pago->rate])->toBe(['DOLARES_EFECTIVO', 25.0, null])
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))
            ->and(Order::find(701)->payment_account_id)->toBeNull()
            ->and(BotonBase::enviadas(ConfirmTemplates::LOCATION))->toBe([])
            ->and(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::DONE);
    });

    it('el «Sí» de un recordatorio también cuenta («Si, Confirmar datos»)', function () {
        BotonBase::encender();
        BotonBase::pedido();
        WhatsappMessage::create(['order_id' => 701, 'client_id' => 9, 'message_id' => 'wamid.REC2', 'body' => 'Plantilla: no_respondio_confirmacion_en_2_horas',
            'is_from_client' => false, 'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'template_name' => 'no_respondio_confirmacion_en_2_horas', 'sent_at' => now()->subMinute()]);
        bbSi(701, 'wamid.T1', 'Si, Confirmar datos', 'wamid.REC2');

        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_PAY)
            ->and(ConfirmByButton::isYes('Sí, confirmar pedido'))->toBeTrue()
            ->and(ConfirmByButton::isYes('Si, confirmar pedido'))->toBeTrue()
            ->and(ConfirmByButton::isYes('Modificar datos'))->toBeFalse()
            ->and(ConfirmByButton::isYes('si'))->toBeFalse();
    });
});

describe('pasa a la vendedora', function () {
    it('si escribe, toca «Modificar datos» o «Otra forma de pago»: vuelve a Gigi con el motivo y su campanita', function (Closure $haceAlgo, string $motivo) {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        $haceAlgo();

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->reason)->toBe($motivo)
            ->and((int) $row->to_agent_id)->toBe(7)
            ->and((int) Order::find(701)->agent_id)->toBe(7)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'))
            ->and(bbLog())->toContain("La atención automática se lo pasó a Gigi: {$motivo}");
        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class, fn ($n) => str_contains($n->message, 'Te lo pasó la atención automática (#701)'));
    })->with([
        'un texto (también «¿eres un robot?»: no se le contesta eso)' => [fn () => test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.T2', ClienteBase::texto('¿Eres un robot?')))->assertOk(),
            'Escribió en el chat: léelo y contéstale.'],
        '«Modificar datos»' => [fn () => bbSi(701, 'wamid.T2', 'Modificar datos'), 'Tocó «Modificar datos»: quiere cambiar algo del pedido.'],
        '«Otra forma de pago»' => [fn () => bbPago('OTRA'), 'Eligió «Otra forma de pago».'],
    ]);

    it('no contesta en 1 hora de trabajo: a la hora pasa a Gigi (no antes)', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();

        Carbon::setTestNow('2026-12-15 10:59:00');
        Artisan::call('atencion:confirmar');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_PAY);

        Carbon::setTestNow('2026-12-15 11:00:00');
        Artisan::call('atencion:confirmar --dry-run');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_PAY);
        Artisan::call('atencion:confirmar');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::SELLER)
            ->and(ButtonConfirmation::sole()->reason)->toBe('No contestó cómo va a pagar en 1 hora de trabajo: llámalo.')
            ->and((int) Order::find(701)->agent_id)->toBe(7)
            ->and(bbLog())->toContain('Falta saber cómo va a pagar. Falta su ubicación.');
    });

    it('la hora es de trabajo: tocado a las 6:30 p. m., vence a las 8:30 a. m. del día siguiente (y el domingo y los feriados no cuentan)', function () {
        BotonBase::encender();
        Carbon::setTestNow('2026-12-15 18:30:00');
        BotonBase::pedido();
        bbSi();
        expect(ButtonConfirmation::sole()->due_at->format('Y-m-d H:i'))->toBe('2026-12-16 08:30');

        $confirm = app(ConfirmByButton::class);
        $order = Order::find(701);
        Setting::set('business.holidays', ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01']);
        \App\Services\Business\Holidays::forget();
        // sábado 19/12 a las 6:30 p. m. → lunes 21/12 a las 8:30 (el domingo no se trabaja)
        expect($confirm->dueAfter($order, Carbon::parse('2026-12-19 18:30:00'), 60)->format('Y-m-d H:i'))->toBe('2026-12-21 08:30')
            // miércoles 23/12 a las 6:30 p. m. → sábado 26/12 (el 24 y el 25 son feriados)
            ->and($confirm->dueAfter($order, Carbon::parse('2026-12-23 18:30:00'), 60)->format('Y-m-d H:i'))->toBe('2026-12-26 08:30');
    });

    it('si Gigi ya no trabaja, va a la siguiente del roster de hoy (nunca a la cuenta «Atención automática»)', function () {
        BotonBase::encender();
        $carla = PedidosBase::rol('Vendedor', 'Carla', 12);
        DB::table('daily_agent_rosters')->insert([
            ['date' => now()->toDateString(), 'agent_id' => AutoAccount::id(), 'shop_id' => 1, 'is_active' => true],
            ['date' => now()->toDateString(), 'agent_id' => 12, 'shop_id' => 1, 'is_active' => true],
        ]);
        BotonBase::pedido();
        bbSi();
        User::whereKey(7)->update(['deactivated_at' => now()]);
        test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.T2', ClienteBase::texto('hola')))->assertOk();

        expect((int) Order::find(701)->agent_id)->toBe(12)
            ->and((int) ButtonConfirmation::sole()->to_agent_id)->toBe(12);
        Notification::assertSentTo($carla, OrderAssignedNotification::class);
    });

    it('si Meta no deja salir la pregunta, vuelve a Gigi al momento', function () {
        BotonBase::encender();
        BotonBase::pedido();
        BotonBase::$rechaza = true;
        bbSi();

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->reason)->toStartWith('No salió la pregunta de cómo va a pagar (')
            ->and((int) Order::find(701)->agent_id)->toBe(7);
    });

    it('si al final el servidor no lo deja pasar a la agencia (las mismas reglas que a la vendedora), vuelve a Gigi con lo que dijo', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        bbPago('EFECTIVO');
        // mientras tanto, al producto le pusieron tallas: «Asignar a agencia» pide la talla (OrderController)
        DB::table('product_variants')->insert(['product_id' => 50, 'title' => 'M', 'is_active' => true]);
        bbUbicacion();

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->reason)->toBe('No pasó a «Asignar a agencia»: Falta elegir la talla de Solo Brillo. Elígela en la orden antes de mandarla a la agencia.')
            ->and((int) Order::find(701)->agent_id)->toBe(7)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'))
            ->and(bbLog())->toContain('Ya eligió «Efectivo» (anotado en el pedido). Su ubicación ya está en el pedido.');
    });

    it('si alguien le quitó la vendedora a mano (lo devolvió a «Nuevo»), la fila se cierra sin tocar el pedido', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        DB::table('orders')->where('id', 701)->update(['agent_id' => null, 'status_id' => PedidosBase::estado('Nuevo')]);
        Artisan::call('atencion:confirmar');

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->reason)->toBe('Quedó sin vendedora en «Nuevo»: vuelve a repartirse.')
            ->and(Order::find(701)->agent_id)->toBeNull();
    });
});

describe('no lo confirma solo (sigue con la vendedora, y el pedido dice por qué)', function () {
    it('cuando no cumple', function (Closure $prepara, string $motivo) {
        BotonBase::encender();
        $prepara();
        bbSi();

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::SKIPPED)
            ->and($row->reason)->toContain($motivo)
            ->and((int) Order::find(701)->agent_id)->toBe(7)
            ->and(BotonBase::enviadas(ConfirmTemplates::PAY))->toBe([])
            ->and(bbLog())->toContain('El cliente tocó «Sí, confirmar pedido», pero el sistema no lo confirmó solo: ');
    })->with([
        'una encomienda' => [fn () => BotonBase::pedido(701, ['courier_shipment' => true]), 'No es un pedido a domicilio que paga al recibir.'],
        'ya pagó' => [fn () => BotonBase::pedido(701, ['prepaid_at' => now()]), 'No es un pedido a domicilio que paga al recibir.'],
        'Gigi ya lo llamó' => [fn () => BotonBase::pedido(701, [], 'Llamado 1'), 'Ya está en «Llamado 1»: lo trabaja la vendedora.'],
        'Gigi ya le escribió' => [function () {
            BotonBase::pedido();
            WhatsappMessage::create(['order_id' => 701, 'client_id' => 9, 'body' => 'Hola Ana', 'is_from_client' => false,
                'message_type' => WhatsappMessage::TYPE_AGENT, 'sent_at' => now()->subMinutes(2)]);
        }, 'La vendedora ya le escribió.'],
        'el cliente escribió antes' => [function () {
            BotonBase::pedido();
            WhatsappMessage::create(['order_id' => 701, 'client_id' => 9, 'body' => '¿Cuánto tarda?', 'is_from_client' => true,
                'message_type' => WhatsappMessage::TYPE_INCOMING, 'sent_at' => now()->subMinutes(2)]);
        }, 'El cliente escribió antes de tocar el botón'],
        'ya tiene pagos anotados' => [function () {
            BotonBase::pedido();
            DB::table('order_payments')->insert(['order_id' => 701, 'method' => 'ZELLE', 'amount' => 10]);
        }, 'Ya tiene pagos anotados: los revisa la vendedora.'],
        'le falta la talla' => [function () {
            BotonBase::pedido();
            DB::table('product_variants')->insert(['product_id' => 50, 'title' => 'M', 'is_active' => true]);
        }, 'Le falta la talla de Solo Brillo'],
        'de noche' => [function () {
            Carbon::setTestNow('2026-12-15 19:30:00');
            BotonBase::pedido();
        }, 'Lo tocó fuera de horario'],
        'un domingo' => [function () {
            Carbon::setTestNow('2026-12-20 10:00:00');
            DB::table('business_days')->insert(['shop_id' => 1, 'date' => '2026-12-20', 'open_at' => '2026-12-20 08:00:00']);
            BotonBase::pedido();
        }, 'Lo tocó fuera de horario'],
        'un feriado (24/12)' => [function () {
            Setting::set('business.holidays', ['2026-12-24']);
            \App\Services\Business\Holidays::forget();
            Carbon::setTestNow('2026-12-24 10:00:00');
            DB::table('business_days')->insert(['shop_id' => 1, 'date' => '2026-12-24', 'open_at' => '2026-12-24 08:00:00']);
            BotonBase::pedido();
        }, 'Lo tocó fuera de horario'],
        'la jornada cerrada' => [function () {
            DB::table('business_days')->update(['close_at' => now()->subMinute()]);
            BotonBase::pedido();
        }, 'Lo tocó fuera de horario'],
        'sin stock en su ciudad' => [function () {
            DB::table('inventories')->update(['quantity' => 0]);
            BotonBase::pedido();
        }, 'Ninguna agencia de Distrito Capital que esté trabajando tiene stock para todo el pedido.'],
        'la agencia apagada' => [function () {
            User::whereKey(4)->update(['agency_is_working' => false]);
            BotonBase::pedido();
        }, 'Ninguna agencia de Distrito Capital está trabajando ahora.'],
        'la plantilla nueva todavía no está aprobada' => [function () {
            BotonBase::$plantillas[ConfirmTemplates::PAY] = 'PENDING';
            ConfirmTemplates::forget();
            BotonBase::pedido();
        }, 'La plantilla «pedido_confirmado_como_pagas» no está «Activa» en Meta: Meta todavía no la aprueba (PENDING).'],
        'los botones en Meta en otro orden' => [function () {
            BotonBase::$botones = ['Efectivo', 'Pago móvil', 'Otra forma de pago'];
            ConfirmTemplates::forget();
            BotonBase::pedido();
        }, 'Los botones en Meta no son los 3 de respuesta rápida «Pago móvil», «Efectivo», «Otra forma de pago», en ese orden.'],
        'sin la ubicación y sin la plantilla que la pide' => [function () {
            BotonBase::$plantillas[ConfirmTemplates::LOCATION] = null;
            ConfirmTemplates::forget();
            BotonBase::pedido();
        }, 'La plantilla «recordatorio_ubicacion» no está «Activa» en Meta: La plantilla todavía no existe en Meta.'],
    ]);

    it('una vez por pedido: otro toque (o Meta que lo reenvía) no manda otra pregunta', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        bbSi(701, 'wamid.T1'); // Meta lo reenvía
        bbSi(701, 'wamid.T9'); // lo toca otra vez

        expect(ButtonConfirmation::count())->toBe(1)
            ->and(BotonBase::enviadas(ConfirmTemplates::PAY))->toHaveCount(1)
            ->and(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_PAY);
    });

    it('el botón desde otro teléfono no confirma este pedido', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi(701, 'wamid.T1', 'Sí, confirmar pedido', null, '584149998877');

        expect(ButtonConfirmation::count())->toBe(0)->and((int) Order::find(701)->agent_id)->toBe(7);
    });
});

describe('el interruptor y los productos («Atención automática», solo el dueño)', function () {
    it('solo el Admin entra; la pantalla trae las plantillas (con el texto para crear la nueva), los productos y el marcador', function () {
        Sanctum::actingAs($this->gigi);
        $this->getJson('/api/attention/confirm')->assertForbidden();
        $this->postJson('/api/attention/confirm/switch', ['on' => true])->assertForbidden();

        Sanctum::actingAs($this->admin);
        BotonBase::pedido();
        $data = $this->getJson('/api/attention/confirm')->assertOk()->json('data');
        expect($data['on'])->toBeFalse()
            ->and($data['ready'])->toBeFalse()
            ->and($data['templates'][0])->toMatchArray(['name' => 'pedido_confirmado_como_pagas', 'active' => true, 'is_new' => true,
                'text' => ConfirmTemplates::PAY_TEXT, 'buttons' => ['Pago móvil', 'Efectivo', 'Otra forma de pago']])
            ->and($data['templates'][1]['name'])->toBe('recordatorio_ubicacion')
            ->and(collect($data['products'])->firstWhere('id', 50))->toMatchArray(['name' => 'Solo Brillo', 'on' => false])
            ->and($data['score'])->toBe(['closed_today' => 0, 'to_sellers_today' => 0, 'delivered' => ['closed' => 0, 'delivered' => 0]]);
    });

    it('encender y elegir productos queda en la auditoría; apagar devuelve lo que estaba en marcha a su vendedora', function () {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/attention/confirm/switch', ['on' => true])->assertOk();
        $this->postJson('/api/attention/confirm/products', ['product_ids' => [50]])->assertOk()->assertJsonPath('data.ready', true);
        BotonBase::pedido();
        bbSi();
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_PAY);

        Sanctum::actingAs($this->admin);
        $res = $this->postJson('/api/attention/confirm/switch', ['on' => false])->assertOk();
        expect($res->json('message'))->toBe('«Confirmar con el botón» apagado: todo lo atiende la vendedora, como antes.')
            ->and(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::SELLER)
            ->and(ButtonConfirmation::sole()->reason)->toBe('Se apagó «Confirmar con el botón».')
            ->and((int) Order::find(701)->agent_id)->toBe(7)
            ->and(DB::table('inventory_audit_logs')->orderBy('id')->pluck('action')->all())
            ->toBe(['auto_attention_account', 'auto_confirm_on', 'auto_confirm_products', 'auto_confirm_off'])
            ->and((int) DB::table('inventory_audit_logs')->where('action', 'auto_confirm_on')->value('user_id'))->toBe(1);
    });

    it('quitarle el producto también devuelve lo que estaba en marcha', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        app(ConfirmByButton::class)->setProducts([]);

        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::SELLER)
            ->and(ButtonConfirmation::sole()->reason)->toBe('Le quitaste «Confirmar con el botón» a su producto.')
            ->and((int) Order::find(701)->agent_id)->toBe(7);
    });

    it('el marcador cuenta lo que cerró solo hoy, lo que pasó a vendedoras y cuántos de los cerrados se entregaron', function () {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('EFECTIVO');
        DB::table('orders')->where('id', 701)->update(['status_id' => PedidosBase::estado('Entregado')]);

        Sanctum::actingAs($this->admin);
        $data = $this->getJson('/api/attention/confirm')->assertOk()->json('data');
        expect($data['score'])->toBe(['closed_today' => 1, 'to_sellers_today' => 0, 'delivered' => ['closed' => 1, 'delivered' => 1]])
            ->and($data['today'][0])->toMatchArray(['order' => '#701', 'status' => 'done', 'label' => 'Cerró solo', 'pay' => 'Efectivo', 'seller' => 'Gigi']);
    });
});

describe('la cuenta «Atención automática»', function () {
    it('no cobra comisión al entregar', function () {
        $cuenta = AutoAccount::get();
        $suyo = PedidosBase::pedidoEn('Entregado', ['agent_id' => $cuenta->id]);
        $deGigi = PedidosBase::pedidoEn('Entregado', ['agent_id' => 7]);
        $commissions = app(CommissionService::class);
        $commissions->generateForDeliveredOrder($suyo);
        $commissions->generateForDeliveredOrder($deGigi);

        expect(DB::table('earnings')->where('order_id', $suyo->id)->count())->toBe(0)
            ->and(DB::table('earnings')->where('order_id', $deGigi->id)->where('user_id', 7)->count())->toBe(1);
    });

    it('el reparto nunca le da pedidos ni chats, aunque la marquen en el roster', function () {
        $cuenta = AutoAccount::get();
        DB::table('daily_agent_rosters')->insert([
            ['date' => now()->toDateString(), 'agent_id' => $cuenta->id, 'shop_id' => 1, 'is_active' => true],
            ['date' => now()->toDateString(), 'agent_id' => 7, 'shop_id' => 1, 'is_active' => true],
        ]);
        $agents = (fn () => $this->activeAgentsForDate(now()->toDateString(), 1))->call(app(\App\Services\Assignment\AssignOrderService::class));

        expect($agents->pluck('id')->map(fn ($id) => (int) $id)->values()->all())->toBe([7])
            ->and(collect(range(1, 4))->map(fn () => CrmAssignmentService::nextAgent()?->id)->unique()->values()->all())->toBe([7]);
    });

    it('nadie entra con ella: su contraseña es al azar', function () {
        $cuenta = AutoAccount::get();
        $this->postJson('/api/login', ['email' => AutoAccount::EMAIL, 'password' => 'atencion'])->assertStatus(401);
        expect(\Illuminate\Support\Facades\Hash::check('', $cuenta->password))->toBeFalse()
            ->and(strlen($cuenta->password))->toBeGreaterThan(40)
            ->and(AutoAccount::get()->id)->toBe($cuenta->id); // la segunda vez no crea otra
    });
});

describe('fuera de horario', function () {
    it('si la ubicación llega con todo cerrado, queda «Listo» y pasa a la agencia al abrir', function () {
        BotonBase::encender();
        Carbon::setTestNow('2026-12-15 18:40:00');
        BotonBase::pedido();
        bbSi();
        bbPago('PAGOMOVIL');

        Carbon::setTestNow('2026-12-15 19:10:00');
        bbUbicacion();
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::READY)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'));

        Carbon::setTestNow('2026-12-15 21:00:00');
        Artisan::call('atencion:confirmar');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::READY);

        Carbon::setTestNow('2026-12-16 08:02:00');
        DB::table('business_days')->insert(['shop_id' => 1, 'date' => '2026-12-16', 'open_at' => '2026-12-16 08:00:00']);
        Artisan::call('atencion:confirmar');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::DONE)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));
    });
});

describe('nunca queda un pedido de «Atención automática» sin una persona', function () {
    it('si la agencia reporta una novedad de un pedido que cerró solo, pasa a la vendedora que lo tenía, con su campanita', function () {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('EFECTIVO');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::DONE);

        DB::table('orders')->where('id', 701)->update(['status_id' => PedidosBase::estado('Novedades')]);
        Artisan::call('atencion:confirmar');

        expect((int) Order::find(701)->agent_id)->toBe(7)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Novedades'))
            ->and(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::DONE)
            ->and(bbLog())->toContain('La atención automática se lo pasó a Gigi: La agencia reportó una novedad: resuélvela con el cliente.');
        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class, fn ($n) => str_contains($n->message, 'novedad'));
    });

    it('lo que sigue con la agencia o ya terminó se queda en «Atención automática»; lo que volvió atrás sin fila (reabrir la jornada) pasa a una vendedora', function () {
        $cuenta = AutoAccount::get();
        DB::table('daily_agent_rosters')->insert(['date' => now()->toDateString(), 'agent_id' => 7, 'shop_id' => 1, 'is_active' => true]);
        $enRuta = PedidosBase::pedidoEn('En ruta', ['agent_id' => $cuenta->id]);
        $entregado = PedidosBase::pedidoEn('Entregado', ['agent_id' => $cuenta->id]);
        $volvio = PedidosBase::pedidoEn('Asignado a vendedor', ['agent_id' => $cuenta->id]);

        Artisan::call('atencion:confirmar --dry-run');
        expect((int) $volvio->fresh()->agent_id)->toBe($cuenta->id);
        Artisan::call('atencion:confirmar');

        expect((int) $enRuta->fresh()->agent_id)->toBe($cuenta->id)
            ->and((int) $entregado->fresh()->agent_id)->toBe($cuenta->id)
            ->and((int) $volvio->fresh()->agent_id)->toBe(7);
    });
});

describe('después de confirmar solo', function () {
    it('si el cliente escribe («¿a qué hora llega?»), el chat vuelve a Gigi (el pedido sigue de «Atención automática», con la agencia)', function () {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('PAGOMOVIL');
        $cuenta = BotonBase::cuenta();
        expect(\App\Services\WhatsApp\ChatOwner::of(\App\Models\Client::find(9)))->toBe($cuenta->id);

        test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.T9', ClienteBase::texto('¿A qué hora llega?')))->assertOk();

        expect(\App\Services\WhatsApp\ChatOwner::of(\App\Models\Client::find(9)))->toBe(7)
            ->and((int) Order::find(701)->agent_id)->toBe($cuenta->id)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))
            ->and(DB::table('whatsapp_chat_handoffs')->sole())->toMatchObject(['client_id' => 9, 'from_agent_id' => $cuenta->id, 'to_agent_id' => 7, 'reason' => 'auto_attention'])
            ->and(bbLog())->toContain('El cliente escribió después de que el sistema confirmó su pedido: el chat pasó a Gigi.');
        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class, fn ($n) => str_contains($n->message, 'te escribió por WhatsApp'));
    });
});

describe('nunca le escribe fuera de horario', function () {
    it('si contesta cómo paga de noche, la ubicación se le pide al abrir (y la hora de espera empieza ahí)', function () {
        BotonBase::encender();
        Carbon::setTestNow('2026-12-15 18:50:00');
        BotonBase::pedido();
        bbSi();

        Carbon::setTestNow('2026-12-15 19:20:00');
        bbPago('PAGOMOVIL');
        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::WAITING_LOCATION)
            ->and($row->location_asked_at)->toBeNull()
            ->and(BotonBase::enviadas(ConfirmTemplates::LOCATION))->toBe([])
            ->and(DB::table('order_payments')->where('order_id', 701)->value('method'))->toBe('PAGOMOVIL');

        Carbon::setTestNow('2026-12-15 22:00:00');
        Artisan::call('atencion:confirmar');
        expect(BotonBase::enviadas(ConfirmTemplates::LOCATION))->toBe([]);

        Carbon::setTestNow('2026-12-16 08:01:00');
        DB::table('business_days')->insert(['shop_id' => 1, 'date' => '2026-12-16', 'open_at' => '2026-12-16 08:00:00']);
        Artisan::call('atencion:confirmar');
        $row->refresh();
        expect(BotonBase::enviadas(ConfirmTemplates::LOCATION))->toHaveCount(1)
            ->and($row->location_asked_at->format('Y-m-d H:i'))->toBe('2026-12-16 08:01')
            ->and($row->due_at->format('Y-m-d H:i'))->toBe('2026-12-16 09:01');
    });
});

// La revisión de la etapa B (15/12/2026): lo que encontró, cada cosa con su prueba.
describe('la revisión', function () {
    it('el cierre de la jornada no toca lo que se está confirmando: nunca cancela lo que el cliente ya confirmó, y al abrir sigue', function () {
        BotonBase::encender();
        Carbon::setTestNow('2026-12-15 18:40:00');
        // del día anterior (el «Sí» de un recordatorio del día 2): si fuera de la vendedora, el cierre lo cancelaría
        BotonBase::pedido(701, ['reset_count' => 1, 'location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        Carbon::setTestNow('2026-12-15 19:05:00');
        bbPago('EFECTIVO');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::READY);

        Carbon::setTestNow('2026-12-15 19:15:00');
        $business = app(\App\Services\Business\BusinessService::class);
        expect($business->closePreview(1))->toMatchArray(['to_new' => 0, 'to_cancel' => 0]);
        $business->closeShop(1);
        Carbon::setTestNow('2026-12-15 19:16:00');
        Artisan::call('atencion:confirmar');

        $order = Order::find(701);
        expect($order->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'))
            ->and((int) $order->agent_id)->toBe(BotonBase::cuenta()->id)
            ->and(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::READY)
            ->and(DB::table('order_payments')->where('order_id', 701)->count())->toBe(1)
            ->and(bbLog())->not->toContain('Cancelada automáticamente');

        Carbon::setTestNow('2026-12-16 08:02:00');
        DB::table('business_days')->insert(['shop_id' => 1, 'date' => '2026-12-16', 'open_at' => '2026-12-16 08:00:00']);
        Artisan::call('atencion:confirmar');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::DONE)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));
    });

    it('el stock se vuelve a revisar justo antes de pasar a la agencia: si se acabó, vuelve a Gigi y al cliente no se le dice que va en camino', function (bool $principal) {
        BotonBase::encender();
        if ($principal) {
            $main = DB::table('warehouses')->insertGetId(['name' => 'Principal', 'is_active' => true, 'is_main' => true]);
            DB::table('inventories')->insert(['warehouse_id' => $main, 'product_id' => 50, 'quantity' => 20]);
        }
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        // mientras esperaba cómo paga, la agencia de su ciudad se quedó sin Solo Brillo
        DB::table('inventories')->where('warehouse_id', DB::table('warehouses')->where('user_id', 4)->value('id'))->update(['quantity' => 0]);
        bbPago('EFECTIVO');

        $row = ButtonConfirmation::sole();
        $order = Order::find(701);
        expect($row->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->reason)->toBe('No pasó a «Asignar a agencia»: Ninguna agencia de Distrito Capital que esté trabajando tiene stock para todo el pedido.')
            ->and((int) $order->agent_id)->toBe(7)
            ->and($order->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'))
            ->and($order->agency_id)->toBeNull()
            ->and(BotonBase::textos())->toBe([]);
    })->with(['con almacén principal' => [true], 'sin almacén principal' => [false]]);

    it('si se cancela o se rechaza después de confirmar solo, queda a nombre de Gigi (sin campanita: todavía no hay nada que hacer)', function (string $estado) {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('EFECTIVO');
        DB::table('orders')->where('id', 701)->update(['status_id' => PedidosBase::estado($estado)]);
        Artisan::call('atencion:confirmar');

        expect((int) Order::find(701)->agent_id)->toBe(7)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado($estado))
            ->and(bbLog())->toContain('La atención automática se lo pasó a Gigi: ');
        Notification::assertNotSentTo($this->gigi, OrderAssignedNotification::class);
    })->with(['Cancelado', 'Rechazado']);

    it('«Todavía lo quiero» de un pedido que confirmó solo le llega a Gigi, y ella lo puede reabrir', function () {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('EFECTIVO');
        DB::table('orders')->where('id', 701)->update(['status_id' => PedidosBase::estado('Cancelado')]);
        Artisan::call('atencion:confirmar');

        // la pregunta se programó al cancelarse (con la cuenta automática como vendedora) y salió 2 horas después
        Carbon::setTestNow('2026-12-15 12:00:00');
        $check = DB::table('delivery_checks')->insertGetId(['order_id' => 701, 'agency_id' => 4, 'agent_id' => BotonBase::cuenta()->id, 'trigger' => 'Cancelado',
            'left_at' => '2026-12-15 09:00:00', 'triggered_at' => '2026-12-15 10:00:00', 'phone' => '+584121234567', 'status' => 'sent',
            'wa_id' => 'wamid.Q1', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.T5', ClienteBase::boton('wamid.Q1', 'Todavía lo quiero', "ENTREGA|{$check}|QUIERO")))->assertOk();
        Artisan::call('atencion:confirmar');

        expect(DB::table('delivery_checks')->where('id', $check)->value('answer'))->toBe('wants')
            ->and((int) Order::find(701)->agent_id)->toBe(7)
            ->and(\App\Services\Orders\StillWantsReopen::allows(User::find(7), Order::with('status')->find(701)))->toBeTrue();
        Notification::assertSentTo($this->gigi, \App\Notifications\ClientStillWantsNotification::class);
        Notification::assertNotSentTo(BotonBase::cuenta(), \App\Notifications\ClientStillWantsNotification::class);
    });

    it('si el cliente tiene otro pedido en marcha (un repetido), no lo confirma solo', function () {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('EFECTIVO');
        expect(Order::find(701)->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));

        Carbon::setTestNow('2026-12-15 10:30:00');
        BotonBase::pedido(702, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi(702, 'wamid.T7');

        $row = ButtonConfirmation::where('order_id', 702)->sole();
        expect($row->status)->toBe(ButtonConfirmation::SKIPPED)
            ->and($row->reason)->toBe('Tiene otro pedido en marcha (#701): revisa con el cliente si es repetido.')
            ->and((int) Order::find(702)->agent_id)->toBe(7)
            ->and(Order::find(702)->status_id)->toBe(PedidosBase::estado('Asignado a vendedor'));
    });

    it('si alguien lo movió a mano mientras esperaba, el botón de cómo paga no lo pisa: pasa a Gigi tal como quedó', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        DB::table('orders')->where('id', 701)->update(['status_id' => PedidosBase::estado('Programado para otro dia'), 'scheduled_for' => '2026-12-17 09:00:00']);
        bbPago('EFECTIVO');

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->reason)->toBe('Alguien lo pasó a «Programado para otro dia» a mano.')
            ->and(DB::table('order_payments')->where('order_id', 701)->count())->toBe(0)
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Programado para otro dia'))
            ->and((int) Order::find(701)->agent_id)->toBe(7);
    });

    it('ni la ubicación: si lo cancelaron mientras la esperaba, no pasa a la agencia', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        bbPago('PAGOMOVIL');
        DB::table('orders')->where('id', 701)->update(['status_id' => PedidosBase::estado('Cancelado')]);
        bbUbicacion();

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->reason)->toBe('Alguien lo pasó a «Cancelado» a mano.')
            ->and(Order::find(701)->status_id)->toBe(PedidosBase::estado('Cancelado'))
            ->and((int) Order::find(701)->agent_id)->toBe(7);
    });

    it('la hora de espera queda puesta desde el «Sí»: si el proceso se corta a mitad, a la hora pasa a Gigi', function () {
        BotonBase::encender();
        BotonBase::pedido();
        BotonBase::$corta = true;
        bbSi();
        BotonBase::$corta = false;

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::WAITING_PAY)
            ->and($row->due_at?->format('Y-m-d H:i'))->toBe('2026-12-15 11:00')
            ->and($row->pay_wa_id)->toBeNull();

        Carbon::setTestNow('2026-12-15 11:00:00');
        Artisan::call('atencion:confirmar');
        expect($row->fresh()->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->fresh()->reason)->toBe('No le llegó la pregunta de cómo va a pagar (algo falló al mandarla): llámalo.')
            ->and((int) Order::find(701)->agent_id)->toBe(7);
    });

    it('una fila que quedó sin hora de espera tampoco se queda para siempre', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        ButtonConfirmation::sole()->update(['due_at' => null]);

        Carbon::setTestNow('2026-12-15 10:05:00');
        Artisan::call('atencion:confirmar');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_PAY);

        Carbon::setTestNow('2026-12-15 10:20:00');
        Artisan::call('atencion:confirmar');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::SELLER)
            ->and(ButtonConfirmation::sole()->reason)->toBe('Algo falló mientras se confirmaba: atiéndelo tú.')
            ->and((int) Order::find(701)->agent_id)->toBe(7);
    });

    it('si vuelve a tocar otro botón de cómo paga mientras se confirma, pasa a Gigi con lo que cambió', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        bbPago('PAGOMOVIL');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_LOCATION);
        bbPago('OTRA', 'wamid.T4');

        $row = ButtonConfirmation::sole();
        expect($row->status)->toBe(ButtonConfirmation::SELLER)
            ->and($row->reason)->toBe('Tocó «Otra forma de pago» después de elegir «Pago móvil» (anotado en el pedido): confirma con él cómo va a pagar y corrige el pago.')
            ->and((int) Order::find(701)->agent_id)->toBe(7)
            ->and(bbLog())->toContain('corrige el pago. Falta su ubicación.')
            ->and(bbLog())->not->toContain('Ya eligió');
        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class, fn ($n) => str_contains($n->message, 'Otra forma de pago'));
    });

    it('el mismo botón otra vez no cambia nada', function () {
        BotonBase::encender();
        BotonBase::pedido();
        bbSi();
        bbPago('PAGOMOVIL');
        bbPago('PAGOMOVIL', 'wamid.T4');

        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_LOCATION)
            ->and((int) Order::find(701)->agent_id)->toBe(BotonBase::cuenta()->id)
            ->and(DB::table('order_payments')->where('order_id', 701)->count())->toBe(1);
        Notification::assertNotSentTo($this->gigi, OrderAssignedNotification::class);
    });

    it('si cambia cómo paga cuando ya está con la agencia, el pedido y su chat pasan a Gigi para que corrija el pago', function () {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('EFECTIVO');
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::DONE);
        bbPago('OTRA', 'wamid.T4');

        $order = Order::find(701);
        expect((int) $order->agent_id)->toBe(7)
            ->and($order->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))
            ->and(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::DONE)
            ->and(\App\Services\WhatsApp\ChatOwner::of(\App\Models\Client::find(9)))->toBe(7)
            ->and(bbLog())->toContain('La atención automática se lo pasó a Gigi: Tocó «Otra forma de pago» después de elegir «Efectivo» (anotado en el pedido)');
        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class, fn ($n) => str_contains($n->message, 'Otra forma de pago'));
    });

    it('si el cliente escribe después de entregado, el aviso a Gigi no dice que sigue con la agencia', function () {
        BotonBase::encender();
        BotonBase::pedido(701, ['location' => 'https://www.google.com/maps?q=10.48,-66.9']);
        bbSi();
        bbPago('EFECTIVO');
        DB::table('orders')->where('id', 701)->update(['status_id' => PedidosBase::estado('Entregado')]);
        test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.T9', ClienteBase::texto('¡Gracias, me encantó!')))->assertOk();

        Notification::assertSentTo($this->gigi, OrderAssignedNotification::class,
            fn ($n) => str_contains($n->message, 'lo confirmó la atención automática y ya se entregó') && !str_contains($n->message, 'agencia'));
    });

    it('contestar «¿Te lo entregaron?» de otro pedido no suelta el pedido que se está confirmando', function () {
        BotonBase::encender();
        BotonBase::pedido(650, [], 'Cancelado');
        $check = DB::table('delivery_checks')->insertGetId(['order_id' => 650, 'agency_id' => 4, 'agent_id' => 7, 'trigger' => 'Cancelado',
            'left_at' => now()->subHours(5), 'triggered_at' => now()->subHours(3), 'phone' => '+584121234567', 'status' => 'sent',
            'wa_id' => 'wamid.Q650', 'sent_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
        BotonBase::pedido(701);
        bbSi();
        expect(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_PAY);

        test()->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.T5', ClienteBase::boton('wamid.Q650', 'No me lo entregaron', "ENTREGA|{$check}|NO")))->assertOk();

        expect(DB::table('delivery_checks')->where('id', $check)->value('answer'))->toBe('no')
            ->and(ButtonConfirmation::sole()->status)->toBe(ButtonConfirmation::WAITING_PAY)
            ->and((int) Order::find(701)->agent_id)->toBe(BotonBase::cuenta()->id);
    });
});

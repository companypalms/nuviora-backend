<?php

use App\Models\Client;
use App\Models\StorefrontDraft;
use App\Models\WhatsappMessage;
use App\Models\WhatsappOptOut;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Orders\OrderIntake;
use App\Services\Orders\OrderSources;
use App\Services\Storefront\AbandonedMessages;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontDrafts;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SinTerminarBase as Base;

// El formulario sin terminar, la 5B (dueño, 15/12/2026; ficha guias/trabajo/proyectos-1512/5-formulario-abandonado.md, con sus
// respuestas: sin casilla de permiso, máximo 2 mensajes, el grupo sin mensajes de 1 de cada 5 hasta juntar 50). n8n decide
// cuándo; el sistema decide si (las 11 razones), lo vuelve a mirar al mandar (también el horario, los domingos y los feriados) y
// arma él la plantilla. «No, gracias» para todo y no reparte; el 131050 de Meta es un «No, gracias»; el tope del día, una tanda
// cada 7 días por teléfono, el freno y el veredicto. Nace apagado. En la base en memoria; Meta y n8n de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // un martes
    Base::armar();
    $this->intake = $this->mock(OrderIntake::class);
    $this->sources = $this->mock(OrderSources::class);
});

afterEach(fn () => Carbon::setTestNow());

function st5bAsk($test, StorefrontDraft $d, ?int $n = null, string $key = 'clave-de-prueba')
{
    return $test->withHeader('X-API-KEY', $key)->getJson('/api/external/whatsapp/sin-terminar?codigo=' . $d->code . ($n ? "&mensaje={$n}" : ''));
}

function st5bSend($test, StorefrontDraft $d, int $n = 1, array $x = [])
{
    return $test->withHeader('X-API-KEY', 'clave-de-prueba')->postJson('/api/external/whatsapp/send', $x + [
        'phone' => '584141234567', 'borrador' => $d->code,
        'template' => ['name' => "formulario_sin_terminar_{$n}", 'language' => ['code' => 'es'], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Otro']]]]],
    ]);
}

function st5bWhy(StorefrontDraft $d, int $n = 1, bool $atSend = false): ?string
{
    return app(AbandonedMessages::class)->can($d->fresh(), $n, $atSend)['reason'];
}

/** Un mensaje que ya salió (n), a esa hora. */
function st5bSent(StorefrontDraft $d, int $n, string $at): void
{
    $sent = (array) ($d->sent ?? []);
    $sent[] = ['n' => $n, 'template' => "formulario_sin_terminar_{$n}", 'message_id' => null, 'wa_id' => "wamid.x{$n}", 'at' => $at];
    $d->forceFill(['sent' => $sent])->save();
}

function st5bMetaSends(): array
{
    return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/P1/messages'))->map(fn ($x) => $x[0]->data())->values()->all();
}

describe('nace apagado', function () {
    it('los ajustes de entrada: apagado, 100 por día, sin precio y con el grupo sin mensajes', function () {
        $s = StorefrontCatalog::settings();

        expect([$s['abandoned_whatsapp_on'], $s['abandoned_daily_max'], $s['abandoned_price_usd'], $s['abandoned_control'], $s['abandoned_brake']])
            ->toBe([false, 100, null, true, null]);
    });

    it('apagado: al quedar sin terminar no avisa a n8n ni sortea grupo, y n8n oye «está apagado»', function () {
        StorefrontCatalog::saveSettings(['abandoned_on' => true]);
        $d = Base::borrador(['status' => StorefrontDraft::ABIERTO, 'abandoned_at' => null]);

        Artisan::call('tienda:sin-terminar');

        expect($d->fresh()->status)->toBe('sin_terminar')->and($d->fresh()->notified_at)->toBeNull();
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'n8n.prueba.test'));
        expect(st5bAsk($this, $d->fresh())->assertOk()->json())->toMatchArray(['puede' => false, 'motivo' => 'apagado']);
    });
});

describe('al quedar sin terminar', function () {
    it('avisa a n8n solo con el código, el producto y la hora (sin nombre ni teléfono)', function () {
        Base::prender();
        $d = Base::borrador(['status' => StorefrontDraft::ABIERTO, 'abandoned_at' => null]);

        Artisan::call('tienda:sin-terminar');

        $d->refresh();
        expect($d->status)->toBe('sin_terminar')->and($d->notified_at)->not->toBeNull();
        Http::assertSent(function (HttpRequest $r) use ($d) {
            $body = json_encode($r->data());

            return $r->url() === Base::N8N && $r['event'] === 'storefront.abandoned' && $r['data'] === ['codigo' => $d->code, 'producto' => 'Solo Brillo',
                'abandonado_at' => '2026-12-15 10:00:00'] && !str_contains($body, '4141234567') && !str_contains($body, 'María');
        });
    });

    // 2C (revisión): el que llegó al pago (storefront_drafts.payment) no cambia lo que sale hacia n8n: ni el aviso ni la respuesta de
    // «¿puedo?» llevan la forma de pago. Qué hacer con él lo decide la ficha de n8n del pago (regla 93): hasta entonces, hoy la regla
    // 93 lo trata como a cualquiera (por eso el interruptor no se prende con el formulario en 2 pasos)
    it('2C: el que llegó al pago: el aviso a n8n lleva solo el código, el producto y la hora, y «¿puedo?» no trae la forma de pago', function () {
        Base::prender();
        $d = Base::borrador(['status' => StorefrontDraft::ABIERTO, 'abandoned_at' => null, 'payment' => 'pago_movil']);

        Artisan::call('tienda:sin-terminar');

        $d->refresh();
        expect([$d->status, $d->payment])->toBe(['sin_terminar', 'pago_movil']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === Base::N8N && $r['event'] === 'storefront.abandoned'
            && array_keys($r['data']) === ['codigo', 'producto', 'abandonado_at'] && !str_contains(json_encode($r->data()), 'pago_movil'));
        $ask = st5bAsk($this, $d)->assertOk();
        expect($ask->json())->not->toHaveKey('payment')
            ->and($ask->getContent())->not->toContain('pago_movil');
    });

    it('1 de cada 5 le toca el grupo sin mensajes (por su código): no recibe nada y no se avisa a n8n', function () {
        Base::prender();
        $d = Base::borrador(['status' => StorefrontDraft::ABIERTO, 'abandoned_at' => null, 'code' => Base::codigo(true)]);

        Artisan::call('tienda:sin-terminar');

        expect($d->fresh()->status)->toBe('control')->and($d->fresh()->notified_at)->toBeNull()
            ->and(st5bWhy($d))->toBe('control');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'n8n.prueba.test'));
    });

    it('con 50 en el grupo sin mensajes (o el grupo apagado), le llega a todos', function () {
        Base::prender();
        foreach (range(1, 50) as $i) {
            Base::borrador(['status' => StorefrontDraft::CONTROL, 'phone_last10' => '41400000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'phone' => '+5841400000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
        }
        $d = Base::borrador(['status' => StorefrontDraft::SIN_TERMINAR, 'code' => Base::codigo(true)]);

        expect(app(AbandonedMessages::class)->onAbandoned($d))->toBe('avisado');

        DB::table('storefront_drafts')->where('status', 'control')->delete();
        StorefrontCatalog::saveSettings(['abandoned_control' => false]);
        $e = Base::borrador(['code' => Base::codigo(true, 500), 'phone_last10' => '4240000001', 'phone' => '+584240000001']);
        expect(app(AbandonedMessages::class)->onAbandoned($e))->toBe('avisado');
    });

    it('a quien no se le puede escribir no entra a ningún grupo (así los dos grupos son comparables)', function () {
        Base::prender();
        WhatsappOptOut::create(['phone_last10' => '4141234567', 'source' => 'boton', 'created_at' => now()]);
        $d = Base::borrador(['code' => Base::codigo(true)]);

        expect(app(AbandonedMessages::class)->onAbandoned($d))->toBeNull()->and($d->fresh()->status)->toBe('sin_terminar');
    });
});

describe('lo que n8n pregunta antes de cada mensaje', function () {
    it('sin la clave, 401; con un código que no existe, 404', function () {
        $d = Base::borrador();

        st5bAsk($this, $d, null, 'otra')->assertUnauthorized();
        $this->withHeader('X-API-KEY', 'clave-de-prueba')->getJson('/api/external/whatsapp/sin-terminar?codigo=ZZZZZZZZZZ')->assertNotFound()
            ->assertJson(['success' => false, 'puede' => false, 'motivo' => 'no_existe']);
    });

    it('dice si puede, cuál sigue y lo justo del cliente (su primer nombre y su WhatsApp, como check-window)', function () {
        Base::prender();
        $d = Base::borrador();

        $r = st5bAsk($this, $d)->assertOk()->json();

        expect($r)->toMatchArray(['success' => true, 'codigo' => $d->code, 'estado' => 'sin_terminar', 'puede' => true, 'motivo' => null, 'siguiente' => 1,
            'mensajes_max' => 2, 'plantilla' => 'formulario_sin_terminar_1', 'enviados' => [], 'abandonado_at' => '2026-12-15 09:59:00',
            'vence_at' => '2026-12-18 09:59:00', 'client' => ['name' => 'María', 'phone' => '+584141234567'], 'producto' => 'Solo Brillo'])
            ->and($r['agency'])->toMatchArray(['id' => 20])
            ->and(json_encode($r))->not->toContain('address')->not->toContain('José');
    });

    it('la agencia de su ciudad manda su horario (Caracas abre a las 9:00); el resto del país, solo el equipo', function () {
        DB::table('users')->where('id', 20)->update(['agency_schedule' => json_encode(array_fill_keys(range(1, 6), ['09:00', '19:00']) + [7 => null])]);
        $d = Base::borrador();
        $e = Base::borrador(['city_id' => null, 'state' => 'Zulia', 'phone_last10' => '4241112233', 'phone' => '+584241112233']);

        expect(st5bAsk($this, $d)->json('agency.schedule.1'))->toBe(['09:00', '19:00'])
            ->and(st5bAsk($this, $e)->json('agency'))->toBeNull();
    });
});

describe('las 11 razones (la primera que pega es el motivo)', function () {
    beforeEach(fn () => Base::prender());

    it('se puede: ninguna pega', function () {
        expect(st5bWhy(Base::borrador()))->toBeNull();
    });

    it('1. ya pidió, por cualquier lado, desde que empezó el formulario', function () {
        $d = Base::borrador();
        $client = DB::table('clients')->insertGetId(['phone' => '04141234567', 'first_name' => 'María']);
        DB::table('orders')->insert(['id' => 800, 'order_id' => 6_000_800, 'name' => '#800', 'client_id' => $client, 'status_id' => 2, 'shop_id' => 4,
            'created_at' => now()->subMinutes(5), 'updated_at' => now()]);

        expect(st5bWhy($d))->toBe('ya_pidio');
    });

    it('2. tiene un pedido abierto (de antes del formulario)', function () {
        $client = DB::table('clients')->insertGetId(['phone' => '+584141234567', 'first_name' => 'María']);
        DB::table('orders')->insert(['id' => 801, 'order_id' => 6_000_801, 'name' => '#801', 'client_id' => $client, 'status_id' => 1, 'shop_id' => 4,
            'created_at' => now()->subDays(3), 'updated_at' => now()]);

        expect(st5bWhy(Base::borrador()))->toBe('pedido_abierto');
    });

    it('3. escribió por WhatsApp desde que empezó el formulario, o una vendedora le escribió en las últimas 24 horas', function () {
        $d = Base::borrador();
        $client = Client::create(['phone' => '+584141234567', 'first_name' => 'María']);
        WhatsappMessage::create(['client_id' => $client->id, 'body' => 'Hola, tengo una duda', 'is_from_client' => true, 'message_type' => WhatsappMessage::TYPE_INCOMING,
            'sent_at' => now()->subMinutes(2)]);
        expect(st5bWhy($d))->toBe('escribio');

        WhatsappMessage::query()->delete();
        WhatsappMessage::create(['client_id' => $client->id, 'body' => 'Hola María', 'is_from_client' => false, 'message_type' => WhatsappMessage::TYPE_AGENT,
            'sent_at' => now()->subHours(20)]);
        expect(st5bWhy($d))->toBe('escribio');

        // lo de antes del formulario (y las vendedoras de hace más de 24 horas) no cuenta
        WhatsappMessage::query()->update(['sent_at' => now()->subDays(2)]);
        expect(st5bWhy($d))->toBeNull();
    });

    it('4. «No, gracias» (o el marketing bloqueado): nunca más, aunque deje otro formulario', function () {
        WhatsappOptOut::create(['phone_last10' => '4141234567', 'source' => 'meta_131050', 'created_at' => now()->subDays(30)]);

        expect(st5bWhy(Base::borrador()))->toBe('no_quiere');
    });

    it('5. ya se le mandó: el mismo mensaje, los 2, el 2 sin el 1, el 2 el mismo día del 1, otra tanda en 7 días u otra plantilla hoy', function () {
        $d = Base::borrador();
        expect(st5bWhy($d, 2))->toBe('sin_primero')->and(st5bWhy($d, 3))->toBe('ya_enviado');

        st5bSent($d, 1, now()->subMinutes(30)->toDateTimeString());
        expect(st5bWhy($d, 1))->toBe('ya_enviado')->and(st5bWhy($d, 2))->toBe('mismo_dia');

        $this->travel(1)->days();
        expect(st5bWhy($d, 2))->toBeNull();

        // otro formulario del mismo teléfono (otro producto) que ya tuvo su tanda hace menos de 7 días
        Carbon::setTestNow('2026-12-15 10:00:00'); // no travelBack: vuelve al reloj de verdad, y desde el 22/12/2026 ya pasaron los 7 días
        $e = Base::borrador(['code' => Base::codigo(false, 300)]);
        expect(st5bWhy($e, 1))->toBe('tanda_reciente');

        // proyecto 3: si hoy le llegó la plantilla del chat de la landing, no sale otra de marketing
        $f = Base::borrador(['phone_last10' => '4247654321', 'phone' => '+584247654321', 'code' => Base::codigo(false, 600)]);
        $client = Client::create(['phone' => '+584247654321', 'first_name' => 'Pedro']);
        WhatsappMessage::create(['client_id' => $client->id, 'body' => 'x', 'is_from_client' => false, 'message_type' => WhatsappMessage::TYPE_AUTOMATED,
            'template_name' => 'duda_del_chat', 'status' => 'sent', 'sent_at' => now()]);
        expect(st5bWhy($f, 1))->toBe('otra_plantilla_hoy');
    });

    it('6. no hay stock para su ciudad (ni la oferta más chica); un producto en testeo con «dejar pedir igual» sí', function () {
        StorefrontCatalog::saveSettings(['never_sold_out' => false]); // lo de antes (dueño, 22/12/2026: nunca «Agotado»)
        DB::table('inventories')->where('warehouse_id', 120)->update(['quantity' => 0]);
        $d = Base::borrador();
        expect(st5bWhy($d))->toBe('sin_stock');

        DB::table('product_profiles')->insert(['product_id' => 7, 'phase' => 'testing']);
        StorefrontCatalog::refresh(); // la fase se guarda 30 segundos
        expect(st5bWhy($d))->toBeNull();
    });

    it('6. el resto del país: el stock de la ciudad de las encomiendas (sin encomiendas prendidas, no)', function () {
        $d = Base::borrador(['city_id' => null, 'state' => 'Zulia']);
        expect(st5bWhy($d))->toBe('sin_stock');

        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 2]);
        expect(st5bWhy($d))->toBeNull();
    });

    it('6. nunca «Agotado» (dueño, 22/12/2026): en una ciudad con delivery siempre puede pedir, aunque no haya en ninguna parte', function () {
        DB::table('inventories')->update(['quantity' => 0]);
        expect(st5bWhy(Base::borrador()))->toBeNull()
            // sin elegir lugar todavía: elige una de sus ciudades
            ->and(st5bWhy(Base::borrador(['city_id' => null, 'phone_last10' => '4141111111', 'phone' => '+584141111111', 'code' => Base::codigo(false, 100)])))->toBeNull();

        // donde este producto no se vende (o sin agencia), no
        $lara = Base::borrador(['city_id' => 4, 'phone_last10' => '4142222222', 'phone' => '+584142222222', 'code' => Base::codigo(false, 200)]);
        expect(st5bWhy($lara))->toBe('sin_stock');
    });

    it('6. nunca «Agotado»: el resto del país, si alguna de las ciudades que mandan encomiendas alcanza para la oferta más chica', function () {
        StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 1, 'courier_city_ids' => [2]]);
        DB::table('inventories')->where('warehouse_id', 120)->update(['quantity' => 0]);
        $d = Base::borrador(['city_id' => null, 'state' => 'Zulia']);
        expect(st5bWhy($d))->toBeNull(); // sale de Carabobo

        StorefrontCatalog::saveSettings(['never_sold_out' => false]); // apagado: solo la de siempre
        expect(st5bWhy($d))->toBe('sin_stock');

        StorefrontCatalog::saveSettings(['never_sold_out' => true]);
        DB::table('inventories')->where('warehouse_id', 121)->update(['quantity' => 0]);
        expect(st5bWhy($d))->toBe('sin_stock'); // ninguna alcanza: no se le puede mandar
    });

    it('nunca «Agotado»: los mensajes no prometen pagar al recibir (a quien le toca encomienda paga antes) ni dicen agotado', function () {
        foreach ([...array_column(AbandonedMessages::TEMPLATES, 'text'), \App\Services\StoreChat\StoreChatWhatsapp::TEXT] as $text) {
            expect(mb_strtolower($text))->not->toContain('recib')->not->toContain('pag')->not->toContain('agot');
        }
    });

    it('7. el formulario (o «Guardar el formulario sin terminar») ya no está prendido para ese producto', function () {
        $d = Base::borrador();
        StorefrontCatalog::saveSettings(['abandoned_on' => false]);
        expect(st5bWhy($d))->toBe('formulario_apagado');

        StorefrontCatalog::saveSettings(['abandoned_on' => true, 'product_ids' => []]);
        expect(st5bWhy($d))->toBe('formulario_apagado');
    });

    it('8. tocó «Confirmar pedido» y no entró (y el número sin WhatsApp)', function () {
        expect(st5bWhy(Base::borrador(['status' => StorefrontDraft::BLOQUEADO, 'blocked_reason' => 'limite'])))->toBe('bloqueado')
            ->and(st5bWhy(Base::borrador(['status' => StorefrontDraft::BLOQUEADO, 'blocked_reason' => 'sin_whatsapp', 'code' => Base::codigo(false, 700)])))->toBe('sin_whatsapp');
    });

    it('9. pasaron más de 3 días (o se borraron sus datos)', function () {
        expect(st5bWhy(Base::borrador(['abandoned_at' => now()->subHours(73)])))->toBe('vencido')
            ->and(st5bWhy(Base::borrador(['erased_at' => now(), 'code' => Base::codigo(false, 800)])))->toBe('vencido');
    });

    it('10. apagado, el freno, el tope del día y la plantilla que no está «Activa»', function () {
        $d = Base::borrador();
        StorefrontCatalog::saveSettings(['abandoned_whatsapp_on' => false]);
        expect(st5bWhy($d))->toBe('apagado');
        StorefrontCatalog::saveSettings(['abandoned_brake' => ['at' => now()->toDateTimeString(), 'reason' => 'bloqueos', 'text' => 'x']]);
        expect(st5bWhy($d))->toBe('freno');

        Base::prender(['abandoned_brake' => null, 'abandoned_daily_max' => 10]);
        foreach (range(1, 10) as $i) {
            st5bSent(Base::borrador(['code' => Base::codigo(false, 1000 + $i * 7), 'phone_last10' => '42400000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'phone' => '+5842400000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)]), 1, now()->subMinutes(5)->toDateTimeString());
        }
        expect(st5bWhy($d))->toBe('tope_del_dia');

        StorefrontCatalog::saveSettings(['abandoned_daily_max' => 100]);
        Base::$plantillas['formulario_sin_terminar_1'] = 'PAUSED';
        expect(st5bWhy($d))->toBe('plantilla_inactiva')->and(st5bWhy($d, 2))->toBe('sin_primero');
    });

    it('11. el grupo sin mensajes no recibe nada', function () {
        expect(st5bWhy(Base::borrador(['status' => StorefrontDraft::CONTROL])))->toBe('control');
    });
});

describe('el envío: el sistema tiene la última palabra', function () {
    beforeEach(fn () => Base::prender());

    it('manda la plantilla que arma él (su nombre, el producto, el código en el botón y «No, gracias»), sin «Cliente Externo»', function () {
        $d = Base::borrador();

        $r = st5bSend($this, $d)->assertCreated()->json();

        $meta = st5bMetaSends();
        expect($r['success'])->toBeTrue()->and($meta)->toHaveCount(1)
            ->and($meta[0]['to'])->toBe('584141234567')
            ->and($meta[0]['template']['name'])->toBe('formulario_sin_terminar_1')
            ->and($meta[0]['template']['components'])->toBe([
                ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'María'], ['type' => 'text', 'text' => 'Solo Brillo']]],
                ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $d->code]]],
                ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '1', 'parameters' => [['type' => 'payload', 'payload' => 'NO_GRACIAS:' . $d->code]]],
            ]);
        $client = Client::sole();
        $msg = WhatsappMessage::sole();
        expect([$client->first_name, $client->last_name, $client->phone])->toBe(['María', 'José Pérez', '+584141234567'])
            ->and(Client::where('last_name', 'Externo')->exists())->toBeFalse()
            ->and($msg->body)->toBe("¡Hola María! 👋 Tu pedido de Solo Brillo quedó sin terminar.\n\nGuardamos tus datos: toca «Terminar mi pedido» y lo completas en un momento.\n\n¿Te quedó alguna duda? Respóndenos por aquí y te ayudamos con gusto. 😊")
            ->and([$msg->template_name, $msg->message_type, $msg->status, $msg->order_id])->toBe(['formulario_sin_terminar_1', 'outgoing_automated_message', 'sent', null])
            ->and($d->fresh()->sent)->toHaveCount(1)->and($d->fresh()->sent[0])->toMatchArray(['n' => 1, 'template' => 'formulario_sin_terminar_1', 'wa_id' => 'wamid.1'])
            // el texto no lleva montos, dólares, la tasa ni dice quién contesta
            ->and($msg->body)->not->toContain('$')->not->toContain('Bs')->not->toContain('IA')->not->toContain('asesora');
    });

    it('el mismo mensaje dos veces: el segundo no sale', function () {
        $d = Base::borrador();
        st5bSend($this, $d)->assertCreated();

        st5bSend($this, $d)->assertStatus(409)->assertJson(['success' => false, 'motivo' => 'ya_enviado']);
        expect(st5bMetaSends())->toHaveCount(1);
    });

    it('un domingo, un feriado (24/12) o un martes a las 20:00: 409 «fuera de horario» y no sale nada', function (string $at) {
        Carbon::setTestNow($at);
        $d = Base::borrador();

        st5bSend($this, $d)->assertStatus(409)->assertJson(['success' => false, 'motivo' => 'fuera_de_horario']);
        expect(st5bMetaSends())->toBe([])->and(Client::count())->toBe(0)->and(WhatsappMessage::count())->toBe(0);
    })->with(['domingo' => '2026-12-20 10:00:00', 'feriado' => '2026-12-24 10:00:00', 'de noche' => '2026-12-15 20:00:00']);

    it('si no puede (dijo «No, gracias»), 409 con el motivo, sin Meta y sin crear ningún cliente', function () {
        WhatsappOptOut::create(['phone_last10' => '4141234567', 'source' => 'boton', 'created_at' => now()]);
        $d = Base::borrador();

        st5bSend($this, $d)->assertStatus(409)->assertJson(['success' => false, 'motivo' => 'no_quiere']);
        expect(st5bMetaSends())->toBe([])->and(Client::count())->toBe(0);
    });

    it('otro teléfono, otra plantilla o un código que no existe: no sale', function () {
        $d = Base::borrador();

        st5bSend($this, $d, 1, ['phone' => '584249999999'])->assertStatus(409)->assertJson(['motivo' => 'otro_telefono']);
        st5bSend($this, $d, 1, ['template' => ['name' => 'confirmacion_pedido_nuevo_competencia']])->assertStatus(409)->assertJson(['motivo' => 'plantilla_desconocida']);
        st5bSend($this, $d, 1, ['borrador' => 'ZZZZZZZZZZ'])->assertNotFound();
        expect(st5bMetaSends())->toBe([]);
    });

    it('el cliente que ya existe recibe el mensaje en su chat (no se crea otro)', function () {
        $client = Client::create(['phone' => '04141234567', 'first_name' => 'Mary']);
        $d = Base::borrador();

        st5bSend($this, $d)->assertCreated();

        expect(Client::count())->toBe(1)->and(WhatsappMessage::sole()->client_id)->toBe($client->id);
    });

    it('si Meta dice 131050 (no quiere marketing) en la respuesta: como un «No, gracias»; 131026 (sin WhatsApp): termina la tanda', function () {
        Base::$rechazo = ['code' => 131050, 'message' => 'marketing'];
        $d = Base::borrador();
        st5bSend($this, $d)->assertStatus(500);
        expect($d->fresh()->status)->toBe('no_quiere')->and(WhatsappOptOut::where('phone_last10', '4141234567')->value('source'))->toBe('meta_131050');

        Base::$rechazo = ['code' => 131026, 'message' => 'no whatsapp'];
        $e = Base::borrador(['phone_last10' => '4242223344', 'phone' => '+584242223344', 'code' => Base::codigo(false, 900)]);
        st5bSend($this, $e, 1, ['phone' => '584242223344'])->assertStatus(500);
        expect($e->fresh()->only(['status', 'blocked_reason']))->toBe(['status' => 'bloqueado', 'blocked_reason' => 'sin_whatsapp']);
    });

    it('el segundo, el siguiente día de trabajo (aunque haya tocado «Terminar mi pedido» y no pidió)', function () {
        $d = Base::borrador();
        st5bSend($this, $d)->assertCreated();
        $this->get('/tienda/volver/' . $d->code)->assertRedirect();

        Carbon::setTestNow('2026-12-16 10:00:00');
        st5bSend($this, $d, 2)->assertCreated();

        expect(st5bMetaSends()[1]['template']['name'])->toBe('formulario_sin_terminar_2')
            ->and(WhatsappMessage::latest('id')->first()->body)->toStartWith('¡Hola de nuevo, María! ☀️ Te escribimos por tu pedido de Solo Brillo')
            ->and(st5bAsk($this, $d->fresh())->json())->toMatchArray(['siguiente' => null, 'puede' => false, 'motivo' => 'ya_enviado']);
    });
});

describe('lo que contesta el cliente', function () {
    beforeEach(function () {
        Base::prender();
        // la tienda abierta y una vendedora de turno: un mensaje cualquiera SÍ se repartiría
        DB::table('business_days')->insert(['shop_id' => 4, 'date' => now()->toDateString(), 'open_at' => now()->setTime(8, 0)]);
        DB::table('daily_agent_rosters')->insert(['date' => now()->toDateString(), 'agent_id' => 2, 'shop_id' => 4, 'is_active' => true]);
        $this->d = Base::borrador();
        st5bSend($this, $this->d)->assertCreated();
    });

    it('«No, gracias»: anota el teléfono, no reparte, no anota que escribió, no va a «Atención» y no avisa a n8n', function () {
        DB::table('webhooks')->insert(['name' => 'Mensajes', 'url' => 'https://n8n.prueba.test/webhook/mensajes', 'event_type' => 'whatsapp.message_received', 'is_active' => true]);

        $this->postJson('/api/whatsapp/webhook', Base::webhook('wamid.in1', ['type' => 'button', 'context' => ['from' => '15550000000', 'id' => 'wamid.1'],
            'button' => ['text' => 'No, gracias', 'payload' => 'NO_GRACIAS:' . $this->d->code]]))->assertOk();

        $client = Client::sole();
        expect($this->d->fresh()->status)->toBe('no_quiere')
            ->and(WhatsappOptOut::sole()->only(['phone_last10', 'source', 'draft_id']))->toBe(['phone_last10' => '4141234567', 'source' => 'boton', 'draft_id' => $this->d->id])
            ->and($client->agent_id)->toBeNull()->and($client->last_whatsapp_received_at)->toBeNull()
            ->and(WhatsappMessage::where('is_from_client', true)->sole()->body)->toBe('No, gracias')
            ->and(WhatsappMessage::latest('id')->first()->message_type)->toBe('system_event')
            ->and(DB::table('whatsapp_conversations')->where('client_id', $client->id)->value('conversation_bucket'))->not->toBe('requires_attention');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/webhook/mensajes'));

        // nunca más, aunque deje otro formulario
        $e = Base::borrador(['code' => Base::codigo(false, 400), 'product_id' => 7]);
        expect(st5bWhy($e))->toBe('no_quiere')->and(app(AbandonedMessages::class)->onAbandoned($e))->toBeNull();
    });

    it('Meta reenvía el mismo «No, gracias»: una sola línea del sistema y un solo teléfono anotado', function () {
        $hook = Base::webhook('wamid.in9', ['type' => 'button', 'context' => ['from' => '15550000000', 'id' => 'wamid.1'],
            'button' => ['text' => 'No, gracias', 'payload' => 'NO_GRACIAS:' . $this->d->code]]);

        $this->postJson('/api/whatsapp/webhook', $hook)->assertOk();
        $this->postJson('/api/whatsapp/webhook', $hook)->assertOk();

        expect(WhatsappMessage::where('message_type', 'system_event')->count())->toBe(1)->and(WhatsappOptOut::count())->toBe(1)
            ->and(WhatsappMessage::where('is_from_client', true)->count())->toBe(1);
    });

    it('«No, gracias» sin el código (Meta solo trae el texto): por el mensaje al que contesta', function () {
        $this->postJson('/api/whatsapp/webhook', Base::webhook('wamid.in2', ['type' => 'button', 'context' => ['from' => '15550000000', 'id' => 'wamid.1'],
            'button' => ['text' => 'No, gracias']]))->assertOk();

        expect($this->d->fresh()->status)->toBe('no_quiere')->and(Client::sole()->agent_id)->toBeNull();
    });

    it('escribe un texto: la tanda se para, la línea gris va antes de su mensaje (una vez) y entra al reparto como siempre', function () {
        $this->postJson('/api/whatsapp/webhook', Base::webhook('wamid.in3', ['type' => 'text', 'text' => ['body' => '¿Cuánto tarda el envío?']]))->assertOk();
        $this->postJson('/api/whatsapp/webhook', Base::webhook('wamid.in4', ['type' => 'text', 'text' => ['body' => 'Gracias']]))->assertOk();

        $msgs = WhatsappMessage::orderBy('id')->get();
        expect($this->d->fresh()->status)->toBe('contesto')
            ->and($msgs->pluck('message_type')->all())->toBe(['outgoing_automated_message', 'system_event', 'incoming_message', 'incoming_message'])
            ->and($msgs[1]->body)->toBe('📝 Dejó sin terminar el formulario: Solo Brillo · LLEVA 2 GALONES CON 25% DE DESCUENTO · Distrito Capital (15/12, 09:59).'
                . ' Sus datos ya están puestos: que toque «Terminar mi pedido» en el mensaje de arriba.')
            ->and(Client::sole()->agent_id)->toBe(2)
            ->and(st5bWhy($this->d))->toBe('escribio');
    });

    it('si pide después de contestar, cuenta como recuperado', function () {
        $this->postJson('/api/whatsapp/webhook', Base::webhook('wamid.in5', ['type' => 'text', 'text' => ['body' => 'Hola']]))->assertOk();
        $client = DB::table('clients')->value('id');
        DB::table('orders')->insert(['id' => 950, 'order_id' => 6_000_950, 'name' => '#950', 'client_id' => $client, 'status_id' => 1, 'shop_id' => 4,
            'created_at' => now()->addMinute(), 'updated_at' => now()]);
        Carbon::setTestNow(now()->addMinutes(2));

        app(StorefrontDrafts::class)->tick();

        expect($this->d->fresh()->only(['status', 'order_id']))->toBe(['status' => 'recuperado', 'order_id' => 950]);
    });
});

describe('lo que Meta avisa después', function () {
    beforeEach(function () {
        Base::prender();
        $this->d = Base::borrador();
        st5bSend($this, $this->d)->assertCreated();
    });

    it('131050 (no quiere marketing de empresas) en el aviso de entrega: como un «No, gracias»', function () {
        $this->postJson('/api/whatsapp/webhook', Base::estado('wamid.1', 'failed', 131050))->assertOk();

        expect(WhatsappMessage::sole()->only(['status', 'error_code']))->toBe(['status' => 'failed', 'error_code' => 131050])
            ->and($this->d->fresh()->status)->toBe('no_quiere')->and(WhatsappOptOut::sole()->source)->toBe('meta_131050');
    });

    it('131026 (no tiene WhatsApp): la tanda termina', function () {
        $this->postJson('/api/whatsapp/webhook', Base::estado('wamid.1', 'failed', 131026))->assertOk();

        expect($this->d->fresh()->only(['status', 'blocked_reason']))->toBe(['status' => 'bloqueado', 'blocked_reason' => 'sin_whatsapp'])
            ->and(WhatsappOptOut::count())->toBe(0);
    });
});

describe('el freno', function () {
    it('10 «No, gracias» en los últimos 50 con mensaje: se apaga solo, queda en la auditoría y sale en «Tu día»', function () {
        Base::prender();
        foreach (range(1, 12) as $i) {
            $d = Base::borrador(['code' => Base::codigo(false, $i * 11), 'phone_last10' => '41255500' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'phone' => '+5841255500' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'notified_at' => now()->subMinutes(60 - $i),
                'status' => $i <= 10 ? StorefrontDraft::NO_QUIERE : StorefrontDraft::SIN_TERMINAR]);
            st5bSent($d, 1, now()->subMinutes(50)->toDateTimeString());
        }

        Artisan::call('tienda:sin-terminar');

        $s = StorefrontCatalog::settings();
        expect($s['abandoned_whatsapp_on'])->toBeFalse()->and($s['abandoned_brake']['reason'])->toBe('bloqueos')
            ->and($s['abandoned_brake']['text'])->toContain('10 tocaron «No, gracias»')
            ->and(DB::table('inventory_audit_logs')->where('action', 'storefront_abandoned_whatsapp')->value('reason'))->toContain('Se apagó solo')
            ->and(st5bWhy(Base::borrador(['code' => Base::codigo(false, 2000)])))->toBe('freno');

        $o = ReminderRules::occurrence('abandoned_messages', '2026-12-15', '2026-12-15', ['abandoned_messages' => app(AbandonedMessages::class)->alerts()]);
        expect($o['hidden'] ?? false)->toBeFalse()->and($o['title'])->toBe('Los mensajes del formulario sin terminar se apagaron solos')
            ->and($o['actions'][0]['link'])->toBe('/formulario-tienda');
    });

    it('al volver a prenderlo, el freno cuenta desde ahí (no se vuelve a apagar por lo de antes)', function () {
        Base::prender();
        foreach (range(1, 10) as $i) {
            $d = Base::borrador(['code' => Base::codigo(false, $i * 13), 'phone_last10' => '41266600' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'phone' => '+5841266600' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'notified_at' => now()->subHours(2), 'status' => StorefrontDraft::NO_QUIERE]);
            st5bSent($d, 1, now()->subHours(2)->toDateTimeString());
        }
        Base::prender(['abandoned_whatsapp_since' => now()->subHour()->toDateTimeString()]);

        expect(app(AbandonedMessages::class)->brake())->toBeNull()->and(StorefrontCatalog::settings()['abandoned_whatsapp_on'])->toBeTrue();
    });

    it('la nota del número en Meta baja de verde: se apaga solo; si Meta no deja leerla, no', function () {
        Base::prender();
        Base::$nota = null;
        expect(app(AbandonedMessages::class)->brake())->toBeNull();

        Illuminate\Support\Facades\Cache::forget(AbandonedMessages::QUALITY_KEY . ':checked');
        Base::$nota = 'YELLOW';
        expect(app(AbandonedMessages::class)->brake())->toBe('calidad')
            ->and(StorefrontCatalog::settings()['abandoned_brake']['text'])->toContain('amarilla');
    });

    it('la nota se lee una vez por hora', function () {
        Base::prender();
        app(AbandonedMessages::class)->brake();
        app(AbandonedMessages::class)->brake();

        expect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'quality_rating'))->count())->toBe(1);
    });
});

describe('el dueño, en la tarjeta', function () {
    beforeEach(function () {
        Sanctum::actingAs(\App\Models\User::find(1));
    });

    it('no se prende sin «Guardar el formulario sin terminar» ni sin las 2 plantillas «Activa»', function () {
        $this->putJson('/api/store-form/sin-terminar', ['whatsapp_on' => true])->assertStatus(422);
        StorefrontCatalog::saveSettings(['abandoned_on' => true]);
        Base::$plantillas['formulario_sin_terminar_2'] = 'PENDING';

        $this->putJson('/api/store-form/sin-terminar', ['whatsapp_on' => true])->assertStatus(422)->assertJsonFragment(['message' => 'La plantilla «formulario_sin_terminar_2» no está «Activa» en Meta: Meta todavía no la aprueba (PENDING).']);
        expect(StorefrontCatalog::settings()['abandoned_whatsapp_on'])->toBeFalse();
    });

    it('los botones de Meta en otro orden: la plantilla no cuenta como «Activa»', function () {
        Base::$botones = [['type' => 'QUICK_REPLY', 'text' => 'No, gracias'], ['type' => 'URL', 'text' => 'Terminar mi pedido', 'url' => 'https://api.nuviora.cloud/tienda/volver/{{1}}']];

        expect(app(\App\Services\Clients\ClientTemplates::class)->status('formulario_sin_terminar_1')['active'])->toBeFalse();
    });

    it('se prende (olvida el freno y cuenta desde ahora), se pone el tope y el precio, y todo queda en la auditoría', function () {
        StorefrontCatalog::saveSettings(['abandoned_on' => true, 'abandoned_brake' => ['at' => '2026-12-14 10:00:00', 'reason' => 'bloqueos', 'text' => 'x']]);

        $r = $this->putJson('/api/store-form/sin-terminar', ['whatsapp_on' => true, 'daily_max' => 50, 'price_usd' => 0.0703])->assertOk()->json();

        $s = StorefrontCatalog::settings();
        expect([$s['abandoned_whatsapp_on'], $s['abandoned_whatsapp_since'], $s['abandoned_brake'], $s['abandoned_daily_max'], $s['abandoned_price_usd']])
            ->toBe([true, '2026-12-15 10:00:00', null, 50, 0.0703])
            ->and(DB::table('inventory_audit_logs')->pluck('action')->sort()->values()->all())
            ->toBe(['storefront_abandoned_daily_max', 'storefront_abandoned_price_usd', 'storefront_abandoned_whatsapp'])
            ->and($r['abandoned_whatsapp']['on'])->toBeTrue();
        $this->putJson('/api/store-form/sin-terminar', ['daily_max' => 5000])->assertStatus(422);
    });

    it('la tarjeta: cada mensaje, el costo y el veredicto (sin nombres ni teléfonos)', function () {
        Base::prender(['abandoned_price_usd' => 0.07]);
        $d = Base::borrador(['notified_at' => now()]);
        st5bSend($this, $d)->assertCreated();
        $this->postJson('/api/whatsapp/webhook', Base::estado('wamid.1', 'delivered'))->assertOk();
        $this->postJson('/api/whatsapp/webhook', Base::estado('wamid.1', 'read'))->assertOk();
        $this->get('/tienda/volver/' . $d->code);
        Base::borrador(['code' => Base::codigo(true), 'status' => StorefrontDraft::CONTROL, 'phone_last10' => '4243334455', 'phone' => '+584243334455']);
        // pidió después del mensaje («recuperado»)
        DB::table('storefront_drafts')->where('id', $d->id)->update(['status' => 'recuperado']);

        $card = $this->getJson('/api/store-form')->assertOk()->json('abandoned_whatsapp');

        expect($card)->toMatchArray(['on' => true, 'daily_max' => 100, 'today' => 1, 'price_usd' => 0.07, 'notified' => 1, 'control' => 1, 'messaged' => 1, 'recovered' => 1])
            ->and($card['by_message'][0])->toBe(['n' => 1, 'template' => 'formulario_sin_terminar_1', 'sent' => 1, 'delivered' => 1, 'read' => 1, 'clicked' => 1, 'no_thanks' => 0, 'ordered' => 0])
            ->and($card['cost'])->toBe(['sent' => 1, 'total_usd' => 0.07, 'per_recovered_usd' => 0.07])
            ->and($card['templates'][0])->toMatchArray(['name' => 'formulario_sin_terminar_1', 'active' => true])
            ->and($card['verdict'])->toMatchArray(['ready' => false, 'control_assigned' => 1])
            ->and(json_encode($card))->not->toContain('4141234567')->not->toContain('María');
    });
});

describe('el veredicto (pregunta 3)', function () {
    it('con 50 sin mensaje con sus 7 días: compara cuántos volvieron en 7 días y sale en «Tu día» ese día', function () {
        Base::prender();
        $old = now()->subDays(10);
        foreach (range(1, 50) as $i) {
            Base::borrador(['code' => Base::codigo(true, $i * 17), 'status' => StorefrontDraft::CONTROL, 'abandoned_at' => $old, 'phone_last10' => null, 'phone' => null,
                'order_id' => null, 'ordered_at' => $i <= 5 ? $old->copy()->addDays(2) : null]);
        }
        DB::table('orders')->insert(['id' => 990, 'order_id' => 6_000_990, 'name' => '#990', 'status_id' => 2, 'shop_id' => 4, 'created_at' => $old, 'updated_at' => $old]);
        DB::table('storefront_drafts')->whereNotNull('ordered_at')->update(['order_id' => 990]);
        foreach (range(1, 100) as $i) {
            Base::borrador(['code' => Base::codigo(false, $i * 19), 'status' => $i <= 20 ? StorefrontDraft::RECUPERADO : StorefrontDraft::SIN_TERMINAR,
                'abandoned_at' => $old, 'notified_at' => $old, 'phone_last10' => null, 'phone' => null, 'order_id' => $i <= 20 ? 990 : null,
                'ordered_at' => $i <= 20 ? $old->copy()->addDay() : null,
                'sent' => [['n' => 1, 'template' => 'formulario_sin_terminar_1', 'message_id' => null, 'wa_id' => "wamid.v{$i}", 'at' => $old->copy()->addMinutes(20)->toDateTimeString()]]]);
        }

        $v = app(AbandonedMessages::class)->verdict();
        expect($v)->toMatchArray(['ready' => true, 'control' => 50, 'control_back' => 5, 'messaged' => 100, 'messaged_sent' => 100, 'messaged_back' => 20, 'per_100' => 10, 'better' => true]);

        Artisan::call('tienda:sin-terminar');
        $alerts = app(AbandonedMessages::class)->alerts();
        expect(StorefrontCatalog::settings()['abandoned_verdict_at'])->toBe('2026-12-15 10:00:00')
            ->and($alerts)->toBe([['kind' => 'verdict', 'text' => 'Los mensajes recuperan 10 de cada 100 que se van (más que sin mensaje). Desde ahora le llegan a todos.']]);

        // un borrador nuevo ya no va al grupo sin mensajes
        $d = Base::borrador(['code' => Base::codigo(true, 9000)]);
        expect(app(AbandonedMessages::class)->onAbandoned($d))->toBe('avisado');
    });

    it('«Tu día» sin nada que decir: no sale', function () {
        $o = ReminderRules::occurrence('abandoned_messages', '2026-12-15', '2026-12-15', ['abandoned_messages' => app(AbandonedMessages::class)->alerts()]);

        expect($o['hidden'])->toBeTrue();
    });
});

describe('el pedido recuperado', function () {
    it('el que vuelve con su código después del mensaje: «recuperado», con su nota en el historial', function () {
        Base::prender();
        $d = Base::borrador();
        st5bSend($this, $d)->assertCreated();
        $this->get('/tienda/volver/' . $d->code)->assertRedirect();

        DB::table('orders')->insert(['id' => 960, 'order_id' => 6_000_960, 'name' => 'WEB-60', 'status_id' => 1, 'shop_id' => 4, 'created_at' => now(), 'updated_at' => now()]);
        $order = \App\Models\Order::find(960);
        $front = \App\Models\StorefrontOrder::forceCreate(['product_id' => 7, 'order_id' => 960, 'phone_last10' => '4141234567', 'units' => 2, 'total_usd' => 49.5,
            'event_id' => 'ev-5b-960']);
        app(StorefrontDrafts::class)->ordered($front, $order, $d->fresh(), null, '4141234567');

        expect($d->fresh()->status)->toBe('recuperado')
            ->and(DB::table('order_activity_logs')->where('order_id', 960)->value('description'))->toBe('Pedido recuperado: volvió con el mensaje de WhatsApp del formulario sin terminar.');
    });

    it('el grupo sin mensajes que pide sigue en su grupo (con su pedido)', function () {
        Base::prender();
        $d = Base::borrador(['status' => StorefrontDraft::CONTROL]);
        $client = DB::table('clients')->insertGetId(['phone' => '+584141234567', 'first_name' => 'María']);
        DB::table('orders')->insert(['id' => 970, 'order_id' => 6_000_970, 'name' => '#970', 'client_id' => $client, 'status_id' => 1, 'shop_id' => 4,
            'created_at' => now()->addMinute(), 'updated_at' => now()]);
        Carbon::setTestNow(now()->addMinutes(2));

        app(StorefrontDrafts::class)->tick();

        expect($d->fresh()->only(['status', 'order_id']))->toBe(['status' => 'control', 'order_id' => 970]);
    });

    it('el que se fue y vuelve a escribir sin el código sigue en su grupo (no cuenta dos veces)', function () {
        Base::prender();
        $d = Base::borrador(['status' => StorefrontDraft::CONTROL, 'visitor_id' => 'v-otro']);

        $saved = app(StorefrontDrafts::class)->save(\App\Models\Product::find(7), ['name' => 'María José Pérez', 'phone' => '04141234567', 'visitor' => 'v-nuevo', 'city' => 2]);

        expect($saved->id)->toBe($d->id)->and($saved->status)->toBe('control')->and(StorefrontDraft::count())->toBe(1);
    });
});

// La revisión de la 5B: lo que se podía escapar (sus plantillas sin «borrador», el grupo sin mensajes por otro formulario, el
// candado por teléfono, prenderlo sin el flujo conectado y n8n que no manda).
describe('la revisión: nada se escapa', function () {
    it('sin «borrador» (o con él vacío), sus 2 plantillas no salen por el camino de siempre: 409, nada a Meta y ningún «Cliente Externo»', function (array $x, bool $on) {
        if ($on) {
            Base::prender();
        }
        DB::table('whatsapp_templates')->insert(['name' => 'formulario_sin_terminar_2', 'label' => 'Formulario sin terminar (2)', 'body' => 'x',
            'created_at' => now(), 'updated_at' => now()]);

        $this->withHeader('X-API-KEY', 'clave-de-prueba')->postJson('/api/external/whatsapp/send', $x + ['phone' => '584141234567'])
            ->assertStatus(409)->assertJson(['success' => false, 'motivo' => 'falta_borrador']);

        expect(st5bMetaSends())->toBe([])->and(Client::count())->toBe(0)->and(WhatsappMessage::count())->toBe(0);
    })->with([
        'apagado, en «template»' => [['template' => ['name' => 'formulario_sin_terminar_1', 'language' => ['code' => 'es']]], false],
        'prendido, en «template_name»' => [['template_name' => 'formulario_sin_terminar_2'], true],
        'con «borrador» vacío' => [['borrador' => '', 'template' => ['name' => 'formulario_sin_terminar_1']], true],
        'con espacios y mayúsculas' => [['template_name' => 'Formulario Sin Terminar 1'], true],
        'por la etiqueta del panel' => [['template_name' => 'Formulario sin terminar (2)'], false],
        'con un archivo' => [['template_name' => 'formulario_sin_terminar_1', 'media' => ['https://archivos.prueba.test/a.jpg']], true],
    ]);

    it('las demás plantillas siguen saliendo por el camino de siempre (sin «borrador»)', function () {
        $this->withHeader('X-API-KEY', 'clave-de-prueba')->postJson('/api/external/whatsapp/send', [
            'phone' => '584141234567', 'template' => ['name' => 'confirmacion_pedido', 'language' => ['code' => 'es']],
        ])->assertCreated();

        expect(st5bMetaSends())->toHaveCount(1)->and(st5bMetaSends()[0]['template']['name'])->toBe('confirmacion_pedido');
    });

    it('una persona, un solo grupo: quien está en el grupo sin mensajes no recibe nada por otro formulario de su teléfono (7 días)', function () {
        Base::prender();
        $a = Base::borrador(['code' => Base::codigo(true)]);
        expect(app(AbandonedMessages::class)->onAbandoned($a))->toBe('control');

        Carbon::setTestNow(now()->addHour());
        $b = Base::borrador(['code' => Base::codigo(false, 300), 'abandoned_at' => now()->subMinute(), 'created_at' => now()->subMinutes(20)]);

        expect(app(AbandonedMessages::class)->onAbandoned($b))->toBeNull()
            ->and($b->fresh()->status)->toBe('sin_terminar')->and($b->fresh()->notified_at)->toBeNull()
            ->and(st5bWhy($b))->toBe('control');
        st5bSend($this, $b)->assertStatus(409)->assertJson(['success' => false, 'motivo' => 'control']);
        expect(st5bMetaSends())->toBe([])->and($a->fresh()->status)->toBe('control');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'n8n.prueba.test'));

        // pasados los 7 días, otro formulario de ese teléfono sí
        Carbon::setTestNow('2026-12-23 10:00:00');
        $c = Base::borrador(['code' => Base::codigo(false, 600)]);
        expect(app(AbandonedMessages::class)->onAbandoned($c))->toBe('avisado');
    });

    it('y al revés: si a su teléfono ya se le avisó a n8n por otro formulario, este no entra al grupo sin mensajes', function () {
        Base::prender();
        $b = Base::borrador(['code' => Base::codigo(false)]);
        expect(app(AbandonedMessages::class)->onAbandoned($b))->toBe('avisado');

        Carbon::setTestNow(now()->addHour());
        $a = Base::borrador(['code' => Base::codigo(true), 'abandoned_at' => now()->subMinute(), 'created_at' => now()->subMinutes(20)]);

        expect(app(AbandonedMessages::class)->onAbandoned($a))->toBe('avisado')->and($a->fresh()->status)->toBe('sin_terminar')
            ->and(StorefrontDraft::where('status', StorefrontDraft::CONTROL)->count())->toBe(0);
    });

    it('el candado del envío es por teléfono: 2 formularios del mismo teléfono no salen a la vez', function () {
        $a = Base::borrador();
        $b = Base::borrador(['code' => Base::codigo(false, 300)]);
        $c = Base::borrador(['code' => Base::codigo(false, 600), 'phone_last10' => '4242223344', 'phone' => '+584242223344']);

        expect(AbandonedMessages::lockKey($a))->toBe('abandoned-send:4141234567')->and(AbandonedMessages::lockKey($b))->toBe(AbandonedMessages::lockKey($a))
            ->and(AbandonedMessages::lockKey($c))->toBe('abandoned-send:4242223344');
    });

    it('no se prende sin la integración «Formulario sin terminar» activa en «Webhooks (n8n)»', function () {
        Sanctum::actingAs(\App\Models\User::find(1));
        StorefrontCatalog::saveSettings(['abandoned_on' => true]);
        DB::table('webhooks')->update(['is_active' => false]);

        $this->putJson('/api/store-form/sin-terminar', ['whatsapp_on' => true])->assertStatus(422)->assertJsonFragment(['message' => 'Primero conecta el flujo de n8n: en «Webhooks (n8n)» › «Añadir Integración», con el evento «Formulario sin terminar» y la dirección de su primer paso. Sin eso, n8n no se entera y no le sale nada a nadie.']);
        expect(StorefrontCatalog::settings()['abandoned_whatsapp_on'])->toBeFalse();

        DB::table('webhooks')->update(['is_active' => true]);
        $this->putJson('/api/store-form/sin-terminar', ['whatsapp_on' => true])->assertOk();
        expect(StorefrontCatalog::settings()['abandoned_whatsapp_on'])->toBeTrue();
    });

    it('si después quitan la integración: no se avisa ni se sortea (nadie entra a los grupos), y la tarjeta y «Tu día» lo dicen', function () {
        Base::prender();
        DB::table('webhooks')->delete();
        $d = Base::borrador(['code' => Base::codigo(true)]);
        $e = Base::borrador(['code' => Base::codigo(false, 300), 'phone_last10' => '4242223344', 'phone' => '+584242223344']);
        $m = app(AbandonedMessages::class);

        expect($m->onAbandoned($d))->toBeNull()->and($m->onAbandoned($e))->toBeNull()
            ->and(StorefrontDraft::whereNotNull('notified_at')->orWhere('status', StorefrontDraft::CONTROL)->count())->toBe(0)
            ->and($m->card([7])['n8n'])->toBe(['connected' => false, 'stuck' => 0])
            ->and($m->alerts())->toBe([['kind' => 'n8n', 'text' => 'Están prendidos, pero en «Webhooks (n8n)» no hay ninguna integración activa con el evento «Formulario sin terminar»: n8n no se entera y no le sale nada a nadie.']]);
        $o = ReminderRules::occurrence('abandoned_messages', '2026-12-15', '2026-12-15', ['abandoned_messages' => $m->alerts()]);
        expect($o['title'])->toBe('n8n no está mandando los mensajes del formulario sin terminar')->and($o['lines'][0]['label'])->toBe('n8n');
    });

    it('n8n no está mandando: un avisado en horario hace más de 1 hora sin su mensaje 1 sale en la tarjeta y en «Tu día»; de noche, no', function () {
        Base::prender();
        $d = Base::borrador(['notified_at' => now()]);
        $m = app(AbandonedMessages::class);

        Carbon::setTestNow('2026-12-15 10:45:00');
        expect($m->stuck())->toBe(0); // todavía no pasa 1 hora

        Carbon::setTestNow('2026-12-15 11:05:00');
        expect($m->stuck())->toBe(1)->and($m->card([7])['n8n'])->toBe(['connected' => true, 'stuck' => 1])
            ->and($m->alerts())->toBe([['kind' => 'n8n', 'text' => 'n8n no está mandando: 1 formulario avisado en horario hace más de 1 hora no recibió el mensaje 1. Mira en n8n que el flujo «formulario sin terminar» esté activo y con la clave («Executions» dice por qué).']]);

        // le salió: todo bien
        st5bSent($d, 1, '2026-12-15 10:10:00');
        expect($m->stuck())->toBe(0)->and($m->alerts())->toBe([]);

        // de noche el mensaje 1 sale al abrir: no es que n8n no mande
        Base::borrador(['code' => Base::codigo(false, 300), 'phone_last10' => '4242223344', 'phone' => '+584242223344',
            'notified_at' => '2026-12-15 20:30:00', 'abandoned_at' => '2026-12-15 20:29:00', 'created_at' => '2026-12-15 20:10:00']);
        Carbon::setTestNow('2026-12-15 22:00:00');
        expect($m->stuck())->toBe(0);
    });

    it('el veredicto no queda listo si al grupo con mensaje nunca le salió ninguno (n8n no mandaba)', function () {
        Base::prender();
        $old = now()->subDays(10);
        foreach (range(1, 50) as $i) {
            Base::borrador(['code' => Base::codigo(true, $i * 17), 'status' => StorefrontDraft::CONTROL, 'abandoned_at' => $old, 'phone_last10' => null, 'phone' => null]);
        }
        foreach (range(1, 10) as $i) {
            Base::borrador(['code' => Base::codigo(false, $i * 19), 'abandoned_at' => $old, 'notified_at' => $old, 'phone_last10' => null, 'phone' => null]);
        }

        expect(app(AbandonedMessages::class)->verdict())->toMatchArray(['ready' => false, 'control' => 50, 'messaged' => 10, 'messaged_sent' => 0, 'per_100' => null]);
        Artisan::call('tienda:sin-terminar');
        expect(StorefrontCatalog::settings()['abandoned_verdict_at'])->toBeNull();
    });
});

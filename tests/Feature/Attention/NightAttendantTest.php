<?php

use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\ButtonConfirmation;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\OrderAssignedNotification;
use App\Services\Ai\AiHealth;
use App\Services\Attention\NightAttendant;
use App\Services\Attention\ReplySuggester;
use App\Services\WhatsApp\WebhookSignature;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

require_once __DIR__ . '/AloneSetup.php';

// La IA en WhatsApp, etapa D («La IA atiende sola», de noche y en lo simple; ficha aprobada por el dueño el 15/12/2026 con
// «apruebo todo»): fuera del horario del equipo, la IA le contesta sola al cliente SOLO con los temas del manual que el dueño
// marcó «La IA puede contestar sola», y solo en lo simple. Todo lo demás, y todo lo que frena la revisión de la etapa C, queda
// para la vendedora al abrir, sin ninguna respuesta inventada. OpenAI y Meta son de mentira (Http::fake): ningún otro pedido
// sale (preventStrayRequests). Base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 22:00:00'); // martes, de noche
    Http::preventStrayRequests();
    Notification::fake();
    config(['services.openai.key' => '']);
    solaBase();
});

afterEach(function () {
    Carbon::setTestNow();
    app()['env'] = 'testing';
});

describe('nace apagada y solo de noche', function () {
    it('apagada: el mensaje no deja rastro, no se llama a nadie y no sale nada', function () {
        solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $m = solaChat(601, '¿Para cuándo me llega?');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [1]);

        expect(NightAttendant::settings())->toBe(['enabled' => false, 'daily' => NightAttendant::DEFAULTS['daily']])
            ->and(solaFila($m))->toBeNull()
            ->and(solaCorrer())->toMatchArray(['sent' => 0, 'person' => 0])
            ->and(AttentionAutoReply::count())->toBe(0);
        Http::assertNothingSent();
    });

    it('en el horario del equipo no hace nada: atiende la vendedora, como siempre', function () {
        solaEncender();
        $tema = solaTema('¿Cuándo llega?', 'Te llega hoy mismo, dentro de nuestro horario.');
        Carbon::setTestNow('2026-12-15 10:00:00');
        $m = solaChat(602, '¿Para cuándo me llega?');
        sugIa('Te llega hoy mismo, dentro de nuestro horario.', true, [$tema->id]);
        solaCorrer();

        expect(solaFila($m))->toBeNull()->and(AttentionAutoReply::count())->toBe(0);
        Http::assertNothingSent();
    });

    it('de noche, el domingo a mediodía y un feriado a mediodía está fuera de horario; un sábado a las 10, no', function () {
        \App\Models\Setting::set(\App\Services\Business\Holidays::SETTING, ['2026-12-25']);
        \App\Services\Business\Holidays::forget();
        expect(NightAttendant::offHours(Carbon::parse('2026-12-15 07:59')))->toBeTrue()
            ->and(NightAttendant::offHours(Carbon::parse('2026-12-15 08:00')))->toBeFalse()
            ->and(NightAttendant::offHours(Carbon::parse('2026-12-15 18:59')))->toBeFalse()
            ->and(NightAttendant::offHours(Carbon::parse('2026-12-15 19:00')))->toBeTrue()
            ->and(NightAttendant::offHours(Carbon::parse('2026-12-19 10:00')))->toBeFalse()   // sábado
            ->and(NightAttendant::offHours(Carbon::parse('2026-12-20 12:00')))->toBeTrue()    // domingo
            ->and(NightAttendant::offHours(Carbon::parse('2026-12-25 12:00')))->toBeTrue();   // 25/12: feriado
    });

    it('sin la clave secreta de Meta en el servidor no contesta nada (no se puede comprobar la firma)', function () {
        solaEncender();
        config(['services.whatsapp.app_secret' => '']);
        $tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $m = solaChat(603, '¿Para cuándo me llega?');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        solaCorrer();

        expect(solaFila($m))->toBeNull();
        Http::assertNothingSent();
    });
});

describe('contesta sola lo simple con el tema marcado', function () {
    it('contesta con el tema marcado: sale por Meta como texto libre, queda «Respondida sola» en el chat y en el historial del pedido', function () {
        solaEncender();
        $tema = solaTema('¿Cuándo llega?', '¡Hola [nombre]! Te llega mañana mismo, dentro de nuestro horario.', null, '«¿para cuándo me llega?»');
        $m = solaChat(610, '¿Para cuándo me llega?', 1, [['auto', null, 120, ['template_name' => 'confirmacion_pedido']]]);
        sugIa('¡Hola [nombre]! Te llega mañana mismo, dentro de nuestro horario 😊', true, [$tema->id]);

        expect(solaCorrer())->toMatchArray(['sent' => 1, 'person' => 0]);

        $row = solaFila($m);
        $reply = WhatsappMessage::find($row->reply_message_id);
        // lo que sale es la respuesta aprobada tal cual (con el nombre que pone el sistema), no lo que escribió la IA
        expect([$row->status, $row->order_id, $row->product_id, $row->item_ids, $row->example, $row->tokens_in, $row->tokens_out, $row->model, $row->candidate])
            ->toBe([AttentionAutoReply::SENT, 610, 1, [$tema->id], false, 200, 40, 'gpt-6-luna', true])
            ->and($row->text)->toBe('¡Hola Carla! Te llega mañana mismo, dentro de nuestro horario.')
            ->and($row->raw_text)->toBe('¡Hola [nombre]! Te llega mañana mismo, dentro de nuestro horario 😊')
            ->and(solaEnviados())->toBe(['¡Hola Carla! Te llega mañana mismo, dentro de nuestro horario.'])
            ->and([$reply->message_type, $reply->auto_reply, $reply->is_from_client, $reply->template_name, $reply->order_id, $reply->status])
            ->toBe([WhatsappMessage::TYPE_AUTOMATED, true, false, null, 610, 'sent'])
            // si no vuelve a escribir: a la hora de trabajo (mañana miércoles, 8:00 + 1 hora) pasa a su vendedora
            ->and($row->follow_due_at->format('Y-m-d H:i'))->toBe('2026-12-16 09:00')
            ->and(DB::table('order_activity_logs')->where('order_id', 610)->value('description'))->toContain('la IA le contestó sola')->toContain('¿Cuándo llega?');

        // lo que fue a OpenAI: su propio formato, sin guardar, con la regla de contestar solo con el manual, y tapado
        Http::assertSent(function (HttpRequest $r) {
            if (!str_contains($r->url(), 'api.openai.com')) {
                return false;
            }
            expect($r['store'])->toBeFalse()
                ->and($r['text']['format']['name'])->toBe('respuesta_sola')
                ->and($r['instructions'])->toContain('sin que nadie la revise')->toContain('contesta SOLO si una respuesta del MANUAL')
                ->toContain('Nunca digas que eres una IA')->toContain('Nunca escribas dólares');

            return true;
        });
        $sent = mb_strtolower(collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'api.openai.com'))
            ->map(fn ($p) => json_encode($p[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->implode("
"));
        foreach (['carla', 'pérez', 'libertador', 'lucía', 'mendoza', 'usd'] as $dato) {
            expect($sent)->not->toContain($dato);
        }
        expect(AiHealth::AREAS[ReplySuggester::ALONE_FORMAT])->toBe('la IA que atiende sola de noche');
    });

    it('solo con los temas marcados: uno aprobado sin marcar, uno de otro producto o uno por aprobar no sirven (y no se llama a la IA)', function () {
        solaEncender();
        sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');                                            // aprobado, sin marcar
        solaTema('¿Sirve para el piso?', 'Sí, deja el piso brillante.', 2);                              // marcado, de Solo Brillo
        $m = solaChat(611, '¿Para cuándo me llega?');
        sugIa('Te llega mañana mismo.', true, [1]);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'not_allowed'])
            ->and(solaFila($m)->reason)->toContain('Ningún tema de Comprimax® está marcado')
            ->and(solaLlamadasIa())->toBe(0)
            ->and(solaEnviados())->toBe([]);
    });

    it('la IA no sabe, no cita un tema marcado o se aparta de la respuesta aprobada: no sale nada', function () {
        solaEncender();
        $tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $casos = [
            ['', false, [], 'not_allowed'],
            ['Te llega mañana mismo, dentro de nuestro horario.', true, [], 'not_allowed'],                 // no citó ningún tema
            ['Te llega mañana mismo, dentro de nuestro horario.', true, [999], 'not_allowed'],              // un tema que no existe
            ['Si no te gusta te devolvemos todo sin problema, te llega rapidísimo', true, [$tema->id], 'review'], // una promesa que no está
        ];
        foreach ($casos as $i => [$texto, $sabe, $temas, $code]) {
            $m = solaChat(620 + $i, '¿Para cuándo me llega?', 1, [], [], ['phone' => '+58414000000' . $i]);
            sugIa($texto, $sabe, $temas);
            solaCorrer();
            expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => $code]);
        }
        expect(solaEnviados())->toBe([]);
    });

    it('lo que frena la revisión de la etapa C no sale: dólares, la tasa, números inventados, «soy una IA», médicos, un pago dado por recibido', function () {
        solaEncender();
        $tema = solaTema('¿Cuánto cuesta?', 'Hoy está en [precio de hoy en Bs] y lo pagas al recibir.');
        $casos = [
            'Hoy está en $30 y lo pagas al recibir' => 'Un monto en dólares',
            'Hoy está con la tasa del BCV y lo pagas al recibir' => 'tasa',
            'Hoy está en 9.000 Bs y lo pagas al recibir' => '9000',
            'Soy la asistente virtual: hoy está en 10.847 Bs y lo pagas al recibir' => 'IA',
            'Lo recomiendan los médicos, hoy está en 10.847 Bs y lo pagas al recibir' => 'médicos',
            'Ya recibimos tu pago, hoy está en 10.847 Bs' => 'pago',
        ];
        $i = 0;
        foreach ($casos as $texto => $porque) {
            $m = solaChat(630 + $i, '¿Cuánto vale?', 1, [], [], ['phone' => '+58414111000' . $i]);
            $i++;
            sugIa($texto, true, [$tema->id]);
            solaCorrer();
            $row = solaFila($m);
            expect([$row->status, $row->reason_code])->toBe(['person', 'review'])
                ->and($row->reason)->toContain('La revisión la frenó')->toContain($porque)
                ->and($row->raw_text)->toBe($texto);
        }
        expect(solaEnviados())->toBe([]);
    });

    it('una promesa corta de la IA nunca sale: un «Sí, hoy», «Envío gratis» o «te lo cambiamos» agregados pasan a una persona', function () {
        solaEncender();
        $tema = solaTema('¿Cuándo llega?', 'Lo revisas al recibirlo y lo pagas ahí mismo, sin adelantar nada.');
        $aprobada = 'Lo revisas al recibirlo y lo pagas ahí mismo, sin adelantar nada.';
        $casos = ['Sí, hoy.', '¡Sí, claro! 😊', 'Sí', "{$aprobada} Envío gratis.", "{$aprobada} Si no te queda te lo cambiamos.", 'Lo revisas al recibirlo.'];
        foreach ($casos as $i => $texto) {
            $m = solaChat(612 + $i * 100, '¿Y si no me gusta?', 1, [], [], ['phone' => '+58414333000' . $i]);
            sugIa($texto, true, [$tema->id]);
            solaCorrer();
            expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'review'])
                ->and(solaFila($m)->reason)->toContain('no es la respuesta aprobada');
        }
        expect(solaEnviados())->toBe([]);

        // lo mismo, preguntado directo (lo que se comprobó en tinker en la revisión)
        $facts = ['name' => 'Comprimax®', 'price_bs' => 15000];
        expect(NightAttendant::closeToApproved('Sí, hoy.', collect([$tema]), $facts))->toBeFalse()
            ->and(NightAttendant::closeToApproved("{$aprobada} Envío gratis.", collect([$tema]), $facts))->toBeFalse()
            ->and(NightAttendant::closeToApproved($aprobada, collect([$tema]), $facts))->toBeTrue();
    });

    it('si la IA cambia una palabra corta («hoy» en vez de «mañana»), al cliente igual le sale la respuesta aprobada tal cual', function () {
        solaEncender();
        $tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $m = solaChat(613, '¿Para cuándo me llega?');
        sugIa('Sí, te llega hoy mismo, dentro de nuestro horario.', true, [$tema->id]);
        solaCorrer();

        expect(solaFila($m)->status)->toBe('sent')
            ->and(solaEnviados())->toBe(['Te llega mañana mismo, dentro de nuestro horario.']);
    });

    it('si cita dos temas y escribe las dos respuestas juntas (pregunta varias cosas), pasa a una persona', function () {
        solaEncender();
        $llega = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $paga = solaTema('¿Cómo se paga?', 'Lo revisas al recibirlo y lo pagas ahí mismo, sin adelantar nada.');
        $m = solaChat(614, '¿Cuándo llega? ¿Lo puedo revisar al recibirlo?');
        sugIa('Te llega mañana mismo, dentro de nuestro horario. Lo revisas al recibirlo y lo pagas ahí mismo, sin adelantar nada.', true, [$llega->id, $paga->id]);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'review'])
            ->and(solaEnviados())->toBe([]);
    });

    it('el precio de hoy en bolívares sí sale (lo pone el sistema)', function () {
        solaEncender();
        $tema = solaTema('¿Cuánto cuesta?', 'Hoy está en [precio de hoy en Bs] y lo pagas al recibir.');
        $m = solaChat(640, '¿Cuánto vale?');
        sugIa('Hoy está en [precio de hoy en Bs] y lo pagas al recibir.', true, [$tema->id]);
        solaCorrer();

        expect(solaFila($m)->status)->toBe('sent')->and(solaEnviados())->toBe(['Hoy está en 10.847 Bs y lo pagas al recibir.']);
    });
});

describe('lo que siempre pasa a una persona (sin llamar a la IA)', function () {
    beforeEach(function () {
        solaEncender();
        $this->tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
    });

    it('si pregunta si es un robot, pasa a la vendedora sin contestar eso', function () {
        $m = solaChat(650, '¿Eres un robot o una persona? ¿Cuándo llega?');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$this->tema->id]);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'robot'])
            ->and(solaFila($m)->reason)->toContain('robot')
            ->and(solaLlamadasIa())->toBe(0)->and(solaEnviados())->toBe([]);
    });

    it('un robot preguntado antes, en el mismo rato, también cuenta', function () {
        sugChat(651, []);
        sugMensaje(651, 'c', '¿Hablo con una máquina?', 3);
        $m = sugMensaje(651, 'c', '¿Cuándo llega?', 1);
        solaLlega($m);
        solaCorrer();

        expect(solaFila($m)->reason_code)->toBe('robot');
    });

    it('una queja, un pago, un cambio o una llamada: siempre una persona', function () {
        foreach (['Ya hice el pago móvil, ¿cuándo llega?', 'Quiero cambiar la talla', 'Llámame por favor', 'Pésimo servicio, ¿cuándo llega?'] as $i => $texto) {
            $m = solaChat(652 + $i, $texto, 1, [], [], ['phone' => '+58414222000' . $i]);
            solaCorrer();
            expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'person']);
        }
        expect(solaLlamadasIa())->toBe(0)->and(solaEnviados())->toBe([]);
    });

    it('una foto o una nota de voz, un botón, un aviso sin firma buena o con varios mensajes juntos', function () {
        sugChat(660, []);
        $foto = sugMensaje(660, 'c', '📷 Imagen', 1, ['media' => ['link' => 'x.jpg', 'type' => 'image']]);
        solaLlega($foto);
        sugChat(661, [], [], ['phone' => '+584140000661']);
        $boton = sugMensaje(661, 'c', 'Sí, confirmar pedido', 1);
        solaLlega($boton, WebhookSignature::OK, true);
        sugChat(662, [], [], ['phone' => '+584140000662']);
        $sinFirma = sugMensaje(662, 'c', '¿Cuándo llega?', 1);
        solaLlega($sinFirma, WebhookSignature::MISSING);
        sugChat(663, [], [], ['phone' => '+584140000663']);
        $mala = sugMensaje(663, 'c', '¿Cuándo llega?', 1);
        solaLlega($mala, WebhookSignature::BAD);
        sugChat(664, [], [], ['phone' => '+584140000664']);
        $juntos = sugMensaje(664, 'c', '¿Cuándo llega?', 1);
        solaLlega($juntos, WebhookSignature::OK, false, 2);
        solaCorrer();

        expect([solaFila($foto)->reason_code, solaFila($boton)->reason_code, solaFila($sinFirma)->reason_code, solaFila($mala)->reason_code, solaFila($juntos)->reason_code])
            ->toBe(['not_text', 'button', 'unsigned', 'unsigned', 'batch'])
            ->and(AttentionAutoReply::where('status', 'person')->count())->toBe(5)
            ->and(solaLlamadasIa())->toBe(0)->and(solaEnviados())->toBe([]);
    });

    it('lo privado de «¿Te lo entregaron?» y de «Antes de recibir» nunca pasa por la IA', function () {
        sugChat(665, [['auto', null, 120, ['template_name' => \App\Services\Clients\ClientTemplates::QUESTION]]]);
        DB::table('delivery_checks')->insert(['order_id' => 665, 'trigger' => 'Cancelado', 'status' => 'sent', 'phone' => '+584141112233',
            'sent_at' => now()->subHours(2), 'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(2)]);
        $pregunta = sugMensaje(665, 'c', '¿Cuándo llega?', 1);
        solaLlega($pregunta);
        sugChat(668, [['auto', null, 60, ['template_name' => \App\Services\Clients\ClientTemplates::PAY]]], [], ['phone' => '+584140000668']);
        $pago = sugMensaje(668, 'c', '¿Cuándo llega?', 1);
        solaLlega($pago);
        solaCorrer();

        expect([solaFila($pregunta)->reason_code, solaFila($pago)->reason_code])->toBe(['private', 'private'])
            ->and(solaLlamadasIa())->toBe(0);
    });

    it('lo que está confirmando el botón (etapa B) no lo toca', function () {
        sugChat(666, []);
        ButtonConfirmation::create(['order_id' => 666, 'client_id' => 666, 'status' => ButtonConfirmation::WAITING_LOCATION, 'from_agent_id' => 10]);
        $m = sugMensaje(666, 'c', '¿Cuándo llega?', 1);
        solaLlega($m);
        solaCorrer();

        expect(solaFila($m)->reason_code)->toBe('auto')->and(solaLlamadasIa())->toBe(0);
    });

    it('si una vendedora está conversando con él (le escribió hace menos de media hora), no se mete', function () {
        $m = solaChat(667, '¿Cuándo llega?', 1, [['v', 'Hola Carla, ya te reviso', 10]]);
        solaCorrer();

        expect(solaFila($m)->reason_code)->toBe('seller_live')->and(solaLlamadasIa())->toBe(0);
    });

    it('solo lo simple: un pedido ya trabajado, una encomienda, uno ya pagado, dos productos u otro pedido abierto', function () {
        $casos = [
            [670, ['status_id' => 2], 'ya lo está trabajando'],                         // «Asignar a agencia»
            [671, ['status_id' => 9], 'ya lo está trabajando'],                         // «Novedades»
            [672, ['courier_shipment' => true], 'a domicilio que paga al recibir'],
            [673, ['prepaid_at' => now()->subHour()], 'a domicilio que paga al recibir'],
        ];
        foreach ($casos as [$id, $order, $porque]) {
            $m = solaChat($id, '¿Cuándo llega?', 1, [], $order, ['phone' => "+5841400{$id}"]);
            solaCorrer();
            expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'not_simple'])
                ->and(solaFila($m)->reason)->toContain($porque);
        }
        sugChat(674, [], [], ['phone' => '+584140000674']);
        DB::table('order_products')->insert(['order_id' => 674, 'product_id' => 2, 'quantity' => 1]);
        $dos = sugMensaje(674, 'c', '¿Cuándo llega?', 1);
        solaLlega($dos);
        sugChat(675, [], [], ['phone' => '+584140000675']);
        DB::table('orders')->insert(['id' => 676, 'name' => '#676', 'status_id' => 1, 'client_id' => 675, 'agent_id' => 10, 'current_total_price' => 30,
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        $otro = sugMensaje(675, 'c', '¿Cuándo llega?', 1);
        solaLlega($otro);
        solaCorrer();

        expect(solaFila($dos)->reason)->toContain('más de un producto')
            ->and(solaFila($otro)->reason)->toContain('otro pedido abierto')
            ->and(solaLlamadasIa())->toBe(0)->and(solaEnviados())->toBe([]);
    });

    it('lo que empezó el botón (etapa B) o un pedido con pagos anotados va a medias: lo sigue la vendedora', function () {
        \Illuminate\Support\Facades\Schema::create('order_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('method')->nullable(),
            $t->decimal('amount', 10, 2)->default(0), $t->timestamps()]);
        sugChat(679, [], [], ['phone' => '+584140000679']);
        ButtonConfirmation::create(['order_id' => 679, 'client_id' => 679, 'status' => ButtonConfirmation::SELLER, 'from_agent_id' => 10, 'reason' => 'Escribió en el chat.']);
        $boton = sugMensaje(679, 'c', '¿Cuándo llega?', 1);
        solaLlega($boton);
        sugChat(687, [], [], ['phone' => '+584140000687']);
        DB::table('order_payments')->insert(['order_id' => 687, 'method' => 'PAGOMOVIL', 'amount' => 30]);
        $pagos = sugMensaje(687, 'c', '¿Cuándo llega?', 1);
        solaLlega($pagos);
        solaCorrer();

        expect(solaFila($boton)->reason)->toContain('Lo empezó a confirmar el botón')
            ->and(solaFila($pagos)->reason)->toContain('Ya tiene pagos anotados')
            ->and(solaLlamadasIa())->toBe(0);
    });

    it('una conversación larga no es lo simple: como mucho 3 respuestas solas por cliente en una noche', function () {
        // tres preguntas distintas (la misma respuesta dos veces ya no sale: «repeat»)
        $temas = solaTresTemas($this->tema);
        sugChat(688, []);
        foreach (range(1, 4) as $i) {
            [$pregunta, $respuesta, $id] = $temas[min($i, 3) - 1];
            sugIa($respuesta, true, [$id]);
            $m = sugMensaje(688, 'c', $pregunta, 1);
            solaLlega($m);
            solaCorrer();
            $this->travel(5)->minutes();
        }

        expect(AttentionAutoReply::where('client_id', 688)->orderBy('id')->pluck('status')->all())->toBe(['sent', 'sent', 'sent', 'person'])
            ->and(solaFila($m)->reason)->toContain('3 veces esta noche')
            ->and(solaEnviados())->toHaveCount(3);
    });

    it('las 3 por noche cuentan desde que cerró el horario: 3 al anochecer y otra a las 7:30 de la mañana ya no sale', function () {
        $temas = solaTresTemas($this->tema);
        Carbon::setTestNow('2026-12-15 19:05:00'); // martes, recién cerrado
        sugChat(689, []);
        foreach ($temas as [$pregunta, $respuesta, $id]) {
            sugIa($respuesta, true, [$id]);
            solaLlega(sugMensaje(689, 'c', $pregunta, 1));
            solaCorrer();
            $this->travel(5)->minutes();
        }
        Carbon::setTestNow('2026-12-16 07:30:00'); // miércoles, todavía la misma noche (12 h 25 min después)
        $m = sugMensaje(689, 'c', '¿Cuándo llega?', 1);
        solaLlega($m);
        solaCorrer();

        expect(AttentionAutoReply::where('client_id', 689)->orderBy('id')->pluck('status')->all())->toBe(['sent', 'sent', 'sent', 'person'])
            ->and(solaFila($m)->only(['reason_code', 'candidate']))->toBe(['reason_code' => 'long', 'candidate' => true])
            ->and(solaFila($m)->reason)->toContain('3 veces esta noche')
            ->and(solaEnviados())->toHaveCount(3);
    });

    it('«esta noche» empieza al cerrar el horario: el fin de semana y un feriado son una sola noche', function () {
        \App\Models\Setting::set(\App\Services\Business\Holidays::SETTING, ['2026-12-25']);
        \App\Services\Business\Holidays::forget();
        $start = fn (string $at) => NightAttendant::nightStart(Carbon::parse($at))->format('Y-m-d H:i');

        expect($start('2026-12-15 22:00'))->toBe('2026-12-15 19:00')   // martes de noche
            ->and($start('2026-12-16 07:30'))->toBe('2026-12-15 19:00')  // miércoles temprano: la misma noche
            ->and($start('2026-12-20 12:00'))->toBe('2026-12-19 19:00')  // domingo: desde el sábado
            ->and($start('2026-12-21 07:30'))->toBe('2026-12-19 19:00')  // lunes temprano: todo el fin de semana
            ->and($start('2026-12-25 12:00'))->toBe('2026-12-24 19:00'); // feriado: desde la víspera
    });

    it('sin pedido (un lead), o con un producto sin ficha', function () {
        sugChat(677, [], [], ['phone' => '+584140000677'], 10, null);
        $lead = sugMensaje(677, 'c', '¿Cuándo llega?', 1);
        solaLlega($lead);
        sugChat(678, [], [], ['phone' => '+584140000678'], 10, 3);  // DrainBlast: sin ficha
        $sinFicha = sugMensaje(678, 'c', '¿Cuándo llega?', 1);
        solaLlega($sinFicha);
        solaCorrer();

        expect([solaFila($lead)->reason_code, solaFila($sinFicha)->reason_code])->toBe(['no_order', 'no_order']);
    });
});

describe('espera, junta y no pisa a nadie', function () {
    beforeEach(function () {
        solaEncender();
        $this->tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$this->tema->id]);
    });

    it('espera a que el cliente termine de escribir y contesta solo su último mensaje', function () {
        sugChat(680, []);
        $primero = sugMensaje(680, 'c', 'Hola', 2);
        solaLlega($primero);
        $segundo = sugMensaje(680, 'c', '¿Cuándo llega?', 0.2); // hace 12 segundos: todavía puede estar escribiendo
        solaLlega($segundo);

        expect(solaCorrer())->toMatchArray(['sent' => 0, 'waiting' => 1])
            ->and(solaFila($primero)->only(['status', 'reason_code']))->toBe(['status' => 'skipped', 'reason_code' => 'merged'])
            ->and(solaFila($segundo)->status)->toBe('queued');

        $this->travel(1)->minutes();
        expect(solaCorrer())->toMatchArray(['sent' => 1])
            ->and(solaFila($segundo)->status)->toBe('sent')
            ->and(solaEnviados())->toHaveCount(1);
    });

    it('una reacción que llega después de la pregunta no la tapa: se contesta la pregunta', function () {
        sugChat(729, []);
        $pregunta = sugMensaje(729, 'c', '¿Cuándo llega?', 1);
        solaLlega($pregunta);
        $reaccion = sugMensaje(729, 'c', '', 0.5); // un 👍 sobre un mensaje: llega vacío
        solaLlega($reaccion);
        solaCorrer();

        expect(solaFila($reaccion))->toBeNull()
            ->and(solaFila($pregunta)->status)->toBe('sent')
            ->and(solaEnviados())->toHaveCount(1);
    });

    it('si ya le contestó una persona, no hace nada (y no cuenta)', function () {
        $m = solaChat(681, '¿Cuándo llega?', 2);
        sugMensaje(681, 'v', 'Hola Carla, mañana te llega', 1);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'skipped', 'reason_code' => 'answered'])
            ->and(solaLlamadasIa())->toBe(0)->and(solaEnviados())->toBe([]);
    });

    it('el tope del día: al llegar, lo demás pasa a una persona sin llamar a la IA', function () {
        solaEncender(true, 5);
        foreach (range(1, 5) as $i) {
            AttentionAutoReply::create(['client_id' => 900 + $i, 'message_id' => 9000 + $i, 'status' => 'person', 'reason_code' => 'review', 'asked_at' => now()->subHour()]);
        }
        $m = solaChat(682, '¿Cuándo llega?');
        solaCorrer();

        expect(solaFila($m)->reason_code)->toBe('limit')->and(solaLlamadasIa())->toBe(0);
    });

    it('si Meta no lo deja salir, pasa a una persona (y el chat lo muestra fallido)', function () {
        solaMetaRechaza();
        $m = solaChat(683, '¿Cuándo llega?');
        solaCorrer();

        $row = solaFila($m);
        expect([$row->status, $row->reason_code])->toBe(['person', 'failed'])
            ->and($row->reason)->toContain('No salió el mensaje')
            ->and(WhatsappMessage::find($row->reply_message_id)->status)->toBe('failed');
    });

    it('al apagarla, lo que esperaba no sale; prenderla, apagarla y el tope quedan en la auditoría', function () {
        solaEncender(false);
        NightAttendant::save(['enabled' => true]);
        $m = solaChat(684, '¿Cuándo llega?');
        NightAttendant::save(['daily' => 40]);
        NightAttendant::save(['enabled' => false]);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'skipped', 'reason_code' => 'off'])
            ->and(solaEnviados())->toBe([])
            ->and(DB::table('inventory_audit_logs')->whereIn('action', ['ia_atiende_sola_on', 'ia_atiende_sola_off', 'ia_atiende_sola_tope'])->orderBy('id')->pluck('action')->all())
            ->toBe(['ia_atiende_sola_on', 'ia_atiende_sola_tope', 'ia_atiende_sola_off']);
    });

    it('la sugerencia de la etapa C no aparece para un mensaje que ya contestó sola', function () {
        sugEncender();
        $m = solaChat(685, '¿Cuándo llega?');
        solaCorrer();
        Carbon::setTestNow('2026-12-16 08:30:00');

        expect(solaFila($m)->status)->toBe('sent')
            ->and(sugPedir(685))->toMatchArray(['state' => 'nothing', 'suggestion' => null]);
    });

    it('si llega la hora de abrir antes de decidir, queda para la vendedora', function () {
        $m = solaChat(686, '¿Cuándo llega?');
        Carbon::setTestNow('2026-12-16 08:00:30');
        solaCorrer();

        expect(solaFila($m)->reason_code)->toBe('opening')->and(solaEnviados())->toBe([]);
    });
});

describe('lo que cambia mientras la IA piensa', function () {
    beforeEach(function () {
        solaEncender();
        $this->tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
    });

    it('si el dueño la apaga mientras la IA piensa, no sale nada y la fila queda «Se apagó» (con lo que gastó)', function () {
        solaIaMientras(fn () => NightAttendant::save(['enabled' => false]), 'Te llega mañana mismo, dentro de nuestro horario.', [$this->tema->id]);
        $m = solaChat(720, '¿Cuándo llega?');

        expect(solaCorrer())->toMatchArray(['sent' => 0, 'person' => 0, 'skipped' => 1]);
        expect(solaFila($m)->only(['status', 'reason_code', 'tokens_in']))->toBe(['status' => 'skipped', 'reason_code' => 'off', 'tokens_in' => 200])
            ->and(solaEnviados())->toBe([])
            ->and(NightAttendant::score()['person'])->toBe(0);
    });

    it('si la apaga y además la revisión la frena, igual queda «Se apagó» (no cuenta como que pasó a una persona)', function () {
        solaIaMientras(fn () => NightAttendant::save(['enabled' => false]), 'Sí, hoy.', [$this->tema->id]);
        $m = solaChat(721, '¿Cuándo llega?');
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'skipped', 'reason_code' => 'off'])
            ->and(solaEnviados())->toBe([]);
    });

    it('si el dueño desmarca el tema (o le cambia la respuesta) mientras la IA piensa, no sale nada', function () {
        $tema = $this->tema;
        solaIaMientras(fn () => NightAttendant::setTopic($tema->fresh(), false, 1), 'Te llega mañana mismo, dentro de nuestro horario.', [$tema->id]);
        $a = solaChat(722, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000722']);
        solaCorrer();
        expect(solaFila($a)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'not_allowed'])
            ->and(solaFila($a)->reason)->toContain('dejó de estar marcado');

        $otro = solaTema('¿Para cuándo?', 'Te llega mañana mismo, dentro de nuestro horario.');
        solaIaMientras(fn () => AttentionManualItem::whereKey($otro->id)->update(['status' => 'corrected', 'owner_text' => 'Te llega en 3 días.']),
            'Te llega mañana mismo, dentro de nuestro horario.', [$otro->id]);
        $b = solaChat(723, '¿Para cuándo?', 1, [], [], ['phone' => '+584140000723']);
        solaCorrer();
        expect(solaFila($b)->reason_code)->toBe('not_allowed')->and(solaEnviados())->toBe([]);
    });
});

describe('si no vuelve a escribir', function () {
    beforeEach(function () {
        solaEncender();
        $this->tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$this->tema->id]);
    });

    it('si antes de la campanita la vendedora ya lo llamó y movió el pedido (o se canceló), sin escribir en el chat, no suena', function () {
        $a = solaChat(724, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000724']);
        $b = solaChat(725, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000725']);
        $c = solaChat(726, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000726']);
        solaCorrer();
        Carbon::setTestNow('2026-12-16 08:20:00');
        DB::table('orders')->where('id', 724)->update(['status_id' => 5]);   // cancelado
        DB::table('orders')->where('id', 725)->update(['status_id' => 8]);   // «Llamado 1»: lo llamó la vendedora
        \App\Models\OrderActivityLog::create(['actor_role' => 'Vendedor', 'order_id' => 725, 'user_id' => 10, 'action' => 'status_changed', 'description' => "Cambió el estado de 'Nuevo' a 'Llamado 1'"]);
        DB::table('orders')->where('id', 726)->update(['status_id' => 7]);   // el reparto se lo asignó (sin persona): sigue sonando
        \App\Models\OrderActivityLog::create(['order_id' => 726, 'user_id' => null, 'action' => 'status_changed', 'description' => "Cambió el estado de 'Nuevo' a 'Asignado a vendedor'"]);
        Carbon::setTestNow('2026-12-16 09:05:00');
        solaCorrer();

        expect([solaFila($a)->follow, solaFila($b)->follow, solaFila($c)->follow])->toBe(['attended', 'attended', 'seller']);
        Notification::assertSentToTimes(User::find(10), OrderAssignedNotification::class, 1);
    });

    it('una reacción (un 👍 sobre la respuesta) no es que volvió a escribir: la campanita igual suena', function () {
        $m = solaChat(727, '¿Cuándo llega?');
        solaCorrer();
        Carbon::setTestNow('2026-12-16 08:10:00');
        sugMensaje(727, 'c', '', 0.1);
        Carbon::setTestNow('2026-12-16 09:05:00');
        solaCorrer();

        expect(solaFila($m)->follow)->toBe('seller');
        Notification::assertSentToTimes(User::find(10), OrderAssignedNotification::class, 1);
    });

    it('si Meta la aceptó y después avisó que no le llegó: pasa a una persona, no cuenta y no suena la campanita', function () {
        $m = solaChat(728, '¿Cuándo llega?');
        solaCorrer();
        $row = solaFila($m);
        $wamid = WhatsappMessage::find($row->reply_message_id)->message_id;
        \App\Services\WhatsAppDeliveryStatus::apply(['id' => $wamid, 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'failed'])
            ->and(solaFila($m)->reason)->toContain('no le llegó')
            ->and(NightAttendant::score()['sent'])->toBe(0)
            ->and(DB::table('order_activity_logs')->where('order_id', 728)->where('action', 'ia_respondio_sola_no_llego')->exists())->toBeTrue();

        Carbon::setTestNow('2026-12-16 09:05:00');
        solaCorrer();
        expect(solaFila($m)->followed_at)->toBeNull();
        Notification::assertNothingSent();
    });

    it('a la hora de trabajo pasa a su vendedora con su campanita, para que lo llame (una sola vez)', function () {
        $m = solaChat(690, '¿Cuándo llega?');
        solaCorrer();
        Carbon::setTestNow('2026-12-16 08:59:00');
        solaCorrer();
        expect(solaFila($m)->followed_at)->toBeNull();

        Carbon::setTestNow('2026-12-16 09:00:30');
        solaCorrer();
        solaCorrer();

        expect(solaFila($m)->only(['follow', 'follow_to']))->toBe(['follow' => 'seller', 'follow_to' => 10])
            ->and(DB::table('order_activity_logs')->where('order_id', 690)->where('action', 'ia_respondio_sola_sin_respuesta')->value('description'))
            ->toContain('no volvió a escribir')->toContain('Lucía Mendoza');
        Notification::assertSentToTimes(User::find(10), OrderAssignedNotification::class, 1);
    });

    it('si volvió a escribir o ya le escribió una persona, no hace falta', function () {
        $a = solaChat(691, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000691']);
        $b = solaChat(692, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000692']);
        solaCorrer();
        Carbon::setTestNow('2026-12-16 08:10:00');
        sugMensaje(691, 'c', 'Ok gracias', 1);
        sugMensaje(692, 'v', 'Buen día Carla, te llamo ya', 1);
        Carbon::setTestNow('2026-12-16 09:05:00');
        solaCorrer();

        expect([solaFila($a)->follow, solaFila($b)->follow])->toBe(['replied', 'attended']);
        Notification::assertNothingSent();
    });
});

describe('los temas del dueño', function () {
    it('solo un tema aprobado (o corregido) con respuesta para el cliente se puede marcar; al quitarlo deja de contestarlo', function () {
        $pendiente = sugTema('Pendiente', 'Algo', 'pending');
        $cierre = sugTema('Cómo cierran', 'Confirman la dirección', 'approved', null, null, null, 'closing');
        $bueno = sugTema('¿Cuándo llega?', 'Te llega mañana.');
        $corregido = sugTema('¿Qué talla?', 'La IA proponía', 'corrected', 1, null, 'Dime tu talla de siempre.');

        expect(NightAttendant::setTopic($pendiente, true))->toContain('Primero aprueba')
            ->and(NightAttendant::setTopic($cierre, true))->toContain('Lo que más preguntan')
            ->and(NightAttendant::setTopic($bueno, true, 1))->toBeNull()
            ->and(NightAttendant::setTopic($corregido, true, 1))->toBeNull()
            ->and(NightAttendant::allowedTopics(1)->pluck('id')->all())->toBe([$bueno->id, $corregido->id])
            ->and(NightAttendant::allowedTopics(2)->pluck('id')->all())->toBe([$bueno->id]);

        NightAttendant::unapproved($bueno->fresh());
        expect($bueno->fresh()->auto_reply)->toBeFalse()
            ->and(DB::table('inventory_audit_logs')->where('action', 'ia_atiende_sola_tema')->count())->toBe(3);
    });
});

describe('sin clave', function () {
    it('en la PC de pruebas contesta con el ejemplo (el tema que se parece); sin parecido, nada', function () {
        app()['env'] = 'local';
        solaEncender();
        solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.', null, '¿para cuándo me llega?');
        $si = solaChat(695, '¿Para cuándo llega mi pedido?', 1, [], [], ['phone' => '+584140000695']);
        $no = solaChat(696, '¿De qué color es?', 1, [], [], ['phone' => '+584140000696']);
        solaCorrer();

        expect([solaFila($si)->status, solaFila($si)->example, solaFila($no)->reason_code])->toBe(['sent', true, 'not_allowed'])
            ->and(solaEnviados())->toBe(['Te llega mañana mismo, dentro de nuestro horario.'])
            ->and(solaLlamadasIa())->toBe(0);
    });

    it('en el servidor, sin la IA configurada, no contesta nada', function () {
        app()['env'] = 'production';
        solaEncender();
        solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $m = solaChat(697, '¿Cuándo llega?');
        solaCorrer();

        expect(solaFila($m)->reason_code)->toBe('unavailable')->and(solaEnviados())->toBe([]);
    });
});

describe('el marcador', function () {
    it('cuenta las respondidas solas, las que pasaron a una persona (con su porqué) y qué pasó después con esos pedidos', function () {
        solaEncender();
        $tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        solaChat(700, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000700']);
        solaChat(701, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000701']);
        solaChat(702, '¿Eres un robot?', 1, [], [], ['phone' => '+584140000702']);
        solaChat(703, 'Ya pagué', 1, [], [], ['phone' => '+584140000703']);
        solaCorrer();
        DB::table('orders')->where('id', 700)->update(['status_id' => 4]);  // entregado
        DB::table('orders')->where('id', 702)->update(['status_id' => 5]);  // cancelado

        $score = NightAttendant::score();
        expect([$score['sent'], $score['person'], $score['not_theirs']])->toBe([2, 2, 0])
            ->and($score['after']['sent'])->toBe(['orders' => 2, 'delivered' => 1, 'lost' => 0, 'open' => 1])
            ->and($score['after']['person'])->toBe(['orders' => 2, 'delivered' => 0, 'lost' => 1, 'open' => 1])
            ->and(collect($score['reasons'])->pluck('n', 'code')->all())->toBe(['robot' => 1, 'person' => 1]);
    });

    it('compara parejo: lo que no le tocaba (un pedido en ruta, un lead, lo privado) no entra en «pasaron a una persona»', function () {
        solaEncender();
        $tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        solaChat(730, '¿A qué hora llega?', 1, [], ['status_id' => 3], ['phone' => '+584140000730']);   // en ruta
        solaChat(731, '¿Cuándo llega?', 1, [], [], ['phone' => '+584140000731']);                       // nuevo: la IA contesta
        sugChat(732, [], [], ['phone' => '+584140000732'], 10, null);                                    // un lead
        solaLlega(sugMensaje(732, 'c', '¿Cuándo llega?', 1));
        solaChat(733, '¿Eres un robot?', 1, [], ['status_id' => 3], ['phone' => '+584140000733']);      // en ruta, y pregunta si es un robot
        solaCorrer();
        DB::table('orders')->whereIn('id', [730, 733])->update(['status_id' => 4]);  // los que iban en ruta se entregaron

        $score = NightAttendant::score();
        expect([$score['sent'], $score['person'], $score['not_theirs']])->toBe([1, 0, 3])
            ->and($score['after']['sent'])->toBe(['orders' => 1, 'delivered' => 0, 'lost' => 0, 'open' => 1])
            ->and($score['after']['person'])->toBe(['orders' => 0, 'delivered' => 0, 'lost' => 0, 'open' => 0])
            ->and(collect($score['not_theirs_reasons'])->pluck('n', 'code')->all())->toBe(['not_simple' => 1, 'no_order' => 1, 'robot' => 1]);
    });
});

it('la IA nunca mueve el pedido: después de contestar sola, el pedido sigue igual', function () {
    solaEncender();
    $tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
    sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
    solaChat(710, '¿Cuándo llega?');
    $before = (array) DB::table('orders')->where('id', 710)->first();
    solaCorrer();

    expect((array) DB::table('orders')->where('id', 710)->first())->toBe($before)
        ->and(AttentionManualItem::find($tema->id)->status)->toBe('approved');
});

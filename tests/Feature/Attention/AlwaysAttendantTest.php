<?php

use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\AttentionSuggestion;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\OrderAssignedNotification;
use App\Services\Ai\AiHealth;
use App\Services\Attention\AlwaysAttendant;
use App\Services\Attention\NightAttendant;
use App\Services\Calendar\Rules\ReminderRules;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

require_once __DIR__ . '/AlwaysSetup.php';

// La IA en WhatsApp, etapa E («La IA atiende a todos»; ficha aprobada por el dueño el 15/12/2026 con «apruebo todo»): lo de la
// etapa D también en horario, pero SOLO con los temas que el dueño soltó («La IA lo atiende siempre»), con su propio interruptor
// (nace apagado), su tope y su FRENO por tema: si un tema empeora contra lo medido antes (más pedidos que se caen, quejas o pases
// a una persona), se apaga solo ese tema y sale en «Tu día». OpenAI y Meta son de mentira (Http::fake): ningún otro pedido sale
// (preventStrayRequests). Base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes, en horario del equipo
    Http::preventStrayRequests();
    Notification::fake();
    Cache::flush();
    config(['services.openai.key' => '']);
    todosBase();
});

afterEach(function () {
    Carbon::setTestNow();
    app()['env'] = 'testing';
});

describe('nace apagada y atiende solo los temas soltados', function () {
    it('apagada: en horario un mensaje no deja rastro, no se llama a nadie y no sale nada', function () {
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $m = solaChat(901, '¿Para cuándo me llega?');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);

        expect(AlwaysAttendant::settings())->toBe(['enabled' => false, 'daily' => AlwaysAttendant::DEFAULTS['daily']])
            ->and(solaFila($m))->toBeNull()
            ->and(solaCorrer())->toMatchArray(['sent' => 0, 'person' => 0]);
        Http::assertNothingSent();
    });

    it('encendida, en horario contesta con el tema soltado: texto libre, «Respondida sola», el chat a «Seguimiento» y su propio nombre en la IA', function () {
        todosEncender();
        $tema = todosTema('¿Cuándo llega?', '¡Hola [nombre]! Te llega mañana mismo, dentro de nuestro horario.', null, '¿para cuándo me llega?');
        $m = solaChat(902, '¿Para cuándo me llega?', 1, [['auto', null, 120, ['template_name' => 'confirmacion_pedido']]]);
        sugIa('¡Hola [nombre]! Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);

        expect(solaFila($m)->scope)->toBe(NightAttendant::ALWAYS)
            ->and(solaCorrer())->toMatchArray(['sent' => 1, 'person' => 0]);

        $row = solaFila($m);
        $reply = WhatsappMessage::find($row->reply_message_id);
        expect([$row->status, $row->scope, $row->item_ids, $row->candidate])->toBe([AttentionAutoReply::SENT, NightAttendant::ALWAYS, [$tema->id], true])
            ->and(solaEnviados())->toBe(['¡Hola Carla! Te llega mañana mismo, dentro de nuestro horario.'])
            ->and([$reply->message_type, $reply->auto_reply, $reply->template_name])->toBe([WhatsappMessage::TYPE_AUTOMATED, true, null])
            // la vendedora solo recibe lo difícil: lo que contestó la IA pasa a «Seguimiento»
            ->and(todosPestana(902))->toBe('follow_up')
            // si no vuelve a escribir: a la hora de trabajo (hoy a las 11:00) pasa a su vendedora
            ->and($row->follow_due_at->format('Y-m-d H:i'))->toBe('2026-12-15 11:00')
            ->and(DB::table('order_activity_logs')->where('order_id', 902)->value('description'))->toContain('«La IA atiende a todos»')->toContain('¿Cuándo llega?');
        Http::assertSent(function (HttpRequest $r) {
            if (!str_contains($r->url(), 'api.openai.com')) {
                return false;
            }
            expect($r['store'])->toBeFalse()->and($r['text']['format']['name'])->toBe(AlwaysAttendant::FORMAT)
                ->and($r['instructions'])->toContain('contesta SOLO si una respuesta del MANUAL')->toContain('Nunca digas que eres una IA');

            return true;
        });
        expect(AiHealth::AREAS[AlwaysAttendant::FORMAT])->toBe('la IA que atiende a todos');
    });

    it('solo los temas soltados: uno que contesta sola de noche (etapa D) no sirve en horario, y no se llama a la IA', function () {
        todosEncender();
        NightAttendant::save(['enabled' => true]);
        solaTema('¿Cuándo llega?', 'Te llega mañana mismo.');                 // marcado de noche, no «siempre»
        $m = solaChat(903, '¿Para cuándo me llega?');
        sugIa('Te llega mañana mismo.', true, [1]);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code', 'scope']))->toBe(['status' => 'person', 'reason_code' => 'not_allowed', 'scope' => 'always'])
            ->and(solaFila($m)->reason)->toContain('«La IA lo atiende siempre»')
            ->and(solaLlamadasIa())->toBe(0)
            ->and(solaEnviados())->toBe([]);
    });

    it('de noche, con «Atiende sola» apagada, también atiende los temas soltados (son «siempre»)', function () {
        todosEncender();
        Carbon::setTestNow('2026-12-15 22:00:00');
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $m = solaChat(904, '¿Para cuándo me llega?');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'scope']))->toBe(['status' => 'sent', 'scope' => 'always'])
            // 1 hora de trabajo: mañana miércoles a las 9:00
            ->and(solaFila($m)->follow_due_at->format('Y-m-d H:i'))->toBe('2026-12-16 09:00');
    });

    it('de noche con las dos encendidas: la fila es de la D, contesta con sus temas y con los soltados; la respuesta cuenta en la etapa de su tema', function () {
        todosEncender();
        NightAttendant::save(['enabled' => true]);
        Carbon::setTestNow('2026-12-15 22:00:00');
        $noche = solaTema('¿Se puede lavar?', 'Se lava a mano, con agua fría y jabón suave.');
        $siempre = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        $a = solaChat(905, '¿Para cuándo me llega?', 1, [], [], ['phone' => '+584140000905']);
        expect(solaFila($a)->scope)->toBe('night');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$siempre->id]);
        solaCorrer();

        $b = solaChat(906, '¿Se puede lavar en lavadora?', 1, [], [], ['phone' => '+584140000906']);
        expect(solaFila($b)->scope)->toBe('night');
        sugIa('Se lava a mano, con agua fría y jabón suave.', true, [$noche->id]);
        solaCorrer();

        expect(solaFila($a)->only(['status', 'scope']))->toBe(['status' => 'sent', 'scope' => 'always'])
            ->and(solaFila($b)->only(['status', 'scope']))->toBe(['status' => 'sent', 'scope' => 'night'])
            ->and(NightAttendant::score(NightAttendant::ALWAYS)['sent'])->toBe(1)
            ->and(NightAttendant::score()['sent'])->toBe(1);
    });
});

describe('lo que siempre pasa a una persona, también en horario', function () {
    beforeEach(function () {
        todosEncender();
        $this->tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$this->tema->id]);
    });

    it('si pregunta si es un robot, pasa a la vendedora sin contestar eso (y sin llamar a la IA)', function () {
        $m = solaChat(910, '¿Eres un robot o una persona?');
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'robot'])
            ->and(solaLlamadasIa())->toBe(0)->and(solaEnviados())->toBe([])
            ->and(todosPestana(910))->toBeNull(); // sigue en «Atención» de su vendedora
    });

    it('una queja, un pago o una llamada: siempre una persona', function () {
        foreach (['Esto es una estafa', '¿Puedo pagar con pago móvil?', 'Llámame por favor'] as $i => $texto) {
            $m = solaChat(911 + $i, $texto, 1, [], [], ['phone' => '+58414000091' . $i]);
            solaCorrer();
            expect(solaFila($m)->reason_code)->toBe('person');
        }
        expect(solaEnviados())->toBe([]);
    });

    it('si una vendedora le cambió el estado al pedido hace poco (lo está llamando), la IA no se mete', function () {
        $m = solaChat(915, '¿Para cuándo me llega?');
        DB::table('order_activity_logs')->insert(['order_id' => 915, 'user_id' => 10, 'action' => 'status_changed', 'description' => 'Llamado 1',
            'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10)]);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code', 'candidate']))->toBe(['status' => 'person', 'reason_code' => 'seller_busy', 'candidate' => true])
            ->and(solaEnviados())->toBe([]);
    });

    it('si una vendedora le escribió en la última media hora, la IA no se mete', function () {
        $m = solaChat(916, '¿Para cuándo me llega?', 1, [['v', 'Hola, ya te ayudo', 10]]);
        solaCorrer();

        expect(solaFila($m)->reason_code)->toBe('seller_live')->and(solaEnviados())->toBe([]);
    });

    it('una conversación larga: como mucho 3 respuestas solas al mismo cliente en 24 horas', function () {
        foreach ([1, 2, 3] as $n) {
            Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00')->addMinutes($n * 10));
            $m = $n === 1 ? solaChat(917, '¿Para cuándo me llega?') : sugMensaje(917, 'c', "¿Y para cuándo me llega? {$n}", 1);
            if ($n > 1) {
                solaLlega($m);
            }
            solaCorrer();
            expect(solaFila($m)->status)->toBe('sent');
        }
        Carbon::setTestNow('2026-12-15 11:00:00');
        $m = sugMensaje(917, 'c', '¿Me lo confirmas, para cuándo llega?', 1);
        solaLlega($m);
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'long'])
            ->and(solaFila($m)->reason)->toContain('3 veces en 24 horas');
    });

    it('la IA nunca mueve el pedido ni anota pagos: después de contestar, el pedido sigue igual', function () {
        $m = solaChat(918, '¿Para cuándo me llega?');
        $antes = (array) DB::table('orders')->where('id', 918)->first();
        solaCorrer();

        expect(solaFila($m)->status)->toBe('sent')
            ->and((array) DB::table('orders')->where('id', 918)->first())->toBe($antes);
    });
});

describe('su tope, su interruptor y la hora sin respuesta', function () {
    it('el tope de la E es suyo: el de la D no lo frena, y al llegar al suyo pasa a una persona sin llamar a la IA', function () {
        todosEncender(true, 10);
        NightAttendant::save(['daily' => 5]);
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        for ($i = 0; $i < 10; $i++) {
            AttentionAutoReply::forceCreate(['client_id' => 5000 + $i, 'message_id' => 50000 + $i, 'status' => 'person', 'scope' => 'night', 'asked_at' => now()]);
        }
        $a = solaChat(920, '¿Para cuándo me llega?', 1, [], [], ['phone' => '+584140000920']);
        solaCorrer();
        expect(solaFila($a)->status)->toBe('sent')->and(NightAttendant::todayAsked(NightAttendant::ALWAYS))->toBe(1);

        for ($i = 0; $i < 9; $i++) {
            AttentionAutoReply::forceCreate(['client_id' => 6000 + $i, 'message_id' => 60000 + $i, 'status' => 'person', 'scope' => 'always', 'asked_at' => now()]);
        }
        $b = solaChat(921, '¿Para cuándo me llega?', 1, [], [], ['phone' => '+584140000921']);
        solaCorrer();
        expect(solaFila($b)->reason_code)->toBe('limit')->and(solaLlamadasIa())->toBe(1);
    });

    it('al apagarla, lo que esperaba de la E no sale (lo de la D sigue); prenderla, apagarla y el tope quedan en la auditoría', function () {
        todosEncender(false);
        AlwaysAttendant::save(['enabled' => true]);
        AlwaysAttendant::save(['daily' => 500]);
        $e = AttentionAutoReply::forceCreate(['client_id' => 930, 'message_id' => 9300, 'status' => 'queued', 'scope' => 'always']);
        $d = AttentionAutoReply::forceCreate(['client_id' => 931, 'message_id' => 9310, 'status' => 'queued', 'scope' => 'night']);
        AlwaysAttendant::save(['enabled' => false]);

        expect($e->fresh()->only(['status', 'reason_code']))->toBe(['status' => 'skipped', 'reason_code' => 'off'])
            ->and($e->fresh()->reason)->toContain('«La IA atiende a todos»')
            ->and($d->fresh()->status)->toBe('queued')
            ->and(DB::table('inventory_audit_logs')->orderBy('id')->pluck('action')->all())
            ->toBe(['ia_atiende_todos_on', 'ia_atiende_todos_tope', 'ia_atiende_todos_off']);
    });

    it('si Meta no lo deja salir, pasa a una persona y el chat vuelve a calcularse (a «Atención»)', function () {
        todosEncender();
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        solaMetaRechaza();
        $m = solaChat(932, '¿Para cuándo me llega?');
        solaCorrer();

        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'failed'])
            ->and(todosPestana(932))->toBeNull()
            ->and(DB::table('whatsapp_conversations')->where('client_id', 932)->value('conversation_bucket'))->toBe('requires_attention');
    });

    it('si no vuelve a escribir en 1 hora de trabajo, vuelve a «Atención» de su vendedora con la campanita (una sola vez)', function () {
        todosEncender();
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        $m = solaChat(933, '¿Para cuándo me llega?');
        solaCorrer();
        expect(todosPestana(933))->toBe('follow_up');

        Carbon::setTestNow('2026-12-15 10:59:00');
        solaCorrer();
        Notification::assertNothingSent();

        Carbon::setTestNow('2026-12-15 11:01:00');
        solaCorrer();
        solaCorrer();
        $row = solaFila($m);
        expect([$row->follow, $row->follow_to])->toBe([AttentionAutoReply::FOLLOW_SELLER, 10])
            ->and(todosPestana(933))->toBe('requires_attention');
        Notification::assertSentToTimes(User::find(10), OrderAssignedNotification::class, 1);
        expect(DB::table('order_activity_logs')->where('order_id', 933)->where('action', 'ia_respondio_sola_sin_respuesta')->value('description'))
            ->toStartWith('La IA le contestó sola y el cliente no volvió a escribir')->toContain('Lucía Mendoza');
    });

    it('si el cliente vuelve a escribir, el chat vuelve solo a «Atención» (lo recalcula la entrada de Meta) y no suena la campanita', function () {
        todosEncender();
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        $m = solaChat(934, '¿Para cuándo me llega?');
        solaCorrer();
        Carbon::setTestNow('2026-12-15 10:20:00');
        sugMensaje(934, 'c', 'Perfecto, gracias', 1);
        \App\Services\ConversationBucketService::recalculate(934);

        Carbon::setTestNow('2026-12-15 11:05:00');
        solaCorrer();
        expect(solaFila($m)->follow)->toBe(AttentionAutoReply::FOLLOW_REPLIED)->and(todosPestana(934))->toBeNull();
        Notification::assertNothingSent();
    });
});

describe('los temas del dueño', function () {
    it('solo un tema aprobado (o corregido) con respuesta para el cliente; al prenderlo guarda lo medido antes y queda en la auditoría', function () {
        $pendiente = sugTema('Pendiente', 'Algo', 'pending');
        $llamada = sugTema('Cuándo llamar', 'Si duda del precio', 'approved', null, null, null, 'call');
        $bueno = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');

        expect(AlwaysAttendant::setTopic($pendiente, true, 1))->toContain('Primero aprueba')
            ->and(AlwaysAttendant::setTopic($llamada, true, 1))->toContain('Solo los temas de')
            ->and(AlwaysAttendant::setTopic($bueno, true, 1))->toBeNull();
        $bueno = $bueno->fresh();
        expect([$bueno->always, $bueno->always_by])->toBe([true, 1])
            ->and($bueno->always_baseline)->toHaveKeys(['at', 'lost', 'complaints', 'handoffs'])
            ->and($bueno->always_baseline['complaints'])->toMatchArray(['rate' => 5.0, 'source' => 'default'])
            ->and($bueno->always_baseline['handoffs'])->toMatchArray(['rate' => 40.0, 'source' => 'default']);
        $log = DB::table('inventory_audit_logs')->where('action', 'ia_atiende_todos_tema')->first();
        expect([$log->user_id ?? null, $log->entity_id, json_decode($log->after, true)])->toBe([null, $bueno->id, ['on' => true, 'ready' => false]])
            ->and($log->reason)->toBe('¿Cuándo llega?');
    });

    it('un tema que se quita del manual deja de atenderse siempre (y de noche)', function () {
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo.');
        NightAttendant::setTopic($tema->fresh(), true, 1);
        AttentionManualItem::whereKey($tema->id)->update(['status' => 'removed']);
        NightAttendant::unapproved($tema->fresh());

        expect($tema->fresh()->only(['always', 'auto_reply']))->toBe(['always' => false, 'auto_reply' => false])
            ->and(AlwaysAttendant::topics(1))->toHaveCount(0);
    });
});

describe('«Listo para soltar»', function () {
    it('midiendo hasta la meta de la etapa C; listo cuando las vendedoras la usan tal cual 50 con el 80 %; prendido', function () {
        $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
        expect(AlwaysAttendant::readiness($tema)['state'])->toBe('measuring');

        $c = ['used' => 41, 'edited' => 5, 'ignored' => 4];
        expect(AlwaysAttendant::readiness($tema, $c)['state'])->toBe('ready')
            ->and(AlwaysAttendant::readiness($tema, ['used' => 39, 'edited' => 6, 'ignored' => 5])['state'])->toBe('measuring')
            ->and(AlwaysAttendant::readiness(todosPrendidoHace($tema, 1), $c)['state'])->toBe('on');
    });

    it('de noche se cayó más que lo de las vendedoras: no se recomienda soltarlo, aunque pase la meta de la etapa C', function () {
        $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
        // de noche (etapa D), hace 4 días: 10 pedidos cerrados, 6 cancelados (60 %)
        todosRespuestas(1000, $tema->id, 10, 6, null, 96, 'ia', 'Entregado', 'Cancelado', NightAttendant::NIGHT);
        // las vendedoras: 20 pedidos de hace 5 días, 4 cancelados (20 %)
        for ($i = 0; $i < 20; $i++) {
            sugChat(1100 + $i, [], ['status_id' => $i < 4 ? 5 : 4, 'created_at' => now()->subDays(5)], ['phone' => '+5841411' . $i]);
        }
        $r = AlwaysAttendant::readiness($tema, ['used' => 45, 'edited' => 5, 'ignored' => 0]);

        expect($r['state'])->toBe('worse')
            ->and($r['night'])->toMatchArray(['sent' => 10, 'closed' => 10, 'lost' => 6, 'worse' => true]);
    });
});

describe('el freno por tema', function () {
    beforeEach(function () {
        todosEncender();
    });

    it('lo medido antes sale del tema (vendedoras con la sugerencia y la IA de noche): quejas, pases a una persona y pedidos que se cayeron', function () {
        $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
        // 10 respuestas de vendedoras (etapa C) hace 5 días: 1 queja; 2 pidieron pagar (una persona); 3 cancelados
        todosRespuestas(1200, $tema->id, 1, 1, 'Qué mal servicio', 120, 'vendedora', 'Entregado', 'Cancelado');
        todosRespuestas(1201, $tema->id, 2, 2, '¿Puedo pagar con pago móvil?', 120, 'vendedora', 'Entregado', 'Cancelado');
        todosRespuestas(1203, $tema->id, 7, 0, null, 120, 'vendedora', 'Entregado');
        $base = AlwaysAttendant::baseline($tema);

        expect($base['complaints'])->toMatchArray(['answers' => 10, 'n' => 1, 'rate' => 10.0, 'source' => 'topic'])
            ->and($base['handoffs'])->toMatchArray(['answers' => 10, 'n' => 3, 'rate' => 30.0, 'source' => 'topic'])
            ->and($base['lost'])->toMatchArray(['closed' => 10, 'lost' => 3, 'rate' => 30.0, 'source' => 'topic']);
    });

    it('con poco del tema, lo de todos los temas; sin nada, los números de entrada', function () {
        $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
        $otro = sugTema('¿Cómo se paga?', 'Al recibir.');
        todosRespuestas(1300, $otro->id, 10, 2, 'Esto es una estafa', 120, 'vendedora', 'Entregado');
        $base = AlwaysAttendant::baseline($tema);

        expect($base['complaints'])->toMatchArray(['rate' => 20.0, 'source' => 'general'])
            ->and($base['lost'])->toMatchArray(['closed' => 10, 'lost' => 0, 'rate' => 0.0, 'source' => 'answers']);

        // sin respuestas medidas: los pedidos de las vendedoras (los que tuvieron vendedora); sin nada, «sin medida»
        $solo = sugTema('¿Qué talla?', 'Dime tu talla.');
        DB::table('attention_suggestions')->delete();
        expect(AlwaysAttendant::baseline($solo)['lost'])->toMatchArray(['closed' => 10, 'source' => 'sellers']);
        DB::table('orders')->update(['agent_id' => null]);
        expect(AlwaysAttendant::baseline($solo)['lost'])->toMatchArray(['rate' => null, 'source' => 'none'])
            ->and(AlwaysAttendant::baseline($solo)['complaints'])->toMatchArray(['rate' => 5.0, 'source' => 'default']);
    });

    it('MÁS QUEJAS: con 20 respuestas, 3 quejas y 5 puntos más que antes, se apaga solo ese tema y sale en «Tu día»', function () {
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo.');              // antes: 5 % de entrada
        $otro = todosTema('¿Cómo se paga?', 'Lo pagas al recibirlo.');
        $tema = todosPrendidoHace($tema, 2);
        todosRespuestas(1400, $tema->id, 20, 3, 'No te pregunté eso, qué fastidio', 2);   // 15 %

        expect(AlwaysAttendant::brakes(true))->toBe([$tema->id]);
        $tema = $tema->fresh();
        expect($tema->always)->toBeFalse()->and($tema->always_brake['kind'])->toBe('complaints')
            ->and($tema->always_brake['text'])->toContain('Más quejas')->toContain('después de 20 respuestas')->toContain('3 clientes se quejaron (15 %)')
            ->toContain('antes, 5 %')
            ->and($otro->fresh()->always)->toBeTrue()
            ->and(AlwaysAttendant::settings()['enabled'])->toBeTrue()
            ->and(AlwaysAttendant::readiness($tema)['state'])->toBe('braked');
        $log = DB::table('inventory_audit_logs')->where('action', 'ia_atiende_todos_freno')->first();
        expect($log->entity_id)->toBe($tema->id)->and(json_decode($log->after, true))->toBe(['on' => false, 'kind' => 'complaints'])
            ->and($log->reason)->toContain('«¿Cuándo llega?»');

        // «Tu día»: «La IA dejó de atender «¿Cuándo llega?»», con su porqué y el camino a la pestaña
        $o = ReminderRules::occurrence('ai_topic_brake', '2026-12-15', '2026-12-15', ['ai_topic_brake' => AlwaysAttendant::brakesToday()]);
        expect($o['hidden'] ?? false)->toBeFalse()->and($o['title'])->toBe('La IA dejó de atender «¿Cuándo llega?»')
            ->and($o['lines'][0]['note'])->toContain('Más quejas')
            ->and($o['actions'][0]['link'])->toBe('/ia-whatsapp?tab=todos');
        // nunca lo vuelve a prender solo
        expect(AlwaysAttendant::brakes(true))->toBe([])->and($tema->fresh()->always)->toBeFalse();
    });

    it('MÁS PASES A UNA PERSONA: 15 puntos más que antes', function () {
        $tema = todosPrendidoHace(todosTema('¿Cuándo llega?', 'Te llega mañana mismo.'), 2);   // antes: 40 % de entrada
        todosRespuestas(1500, $tema->id, 20, 11, '¿Me puedes llamar? Quiero hablar con alguien', 2);  // 55 %

        expect(AlwaysAttendant::brakes(true))->toBe([$tema->id])
            ->and($tema->fresh()->always_brake['kind'])->toBe('handoffs')
            ->and($tema->fresh()->always_brake['text'])->toContain('11 clientes pidieron algo que atiende una persona')->toContain(': 55 %)')->toContain('antes, 40 %');
    });

    it('SE CAYERON MÁS PEDIDOS: con 15 pedidos cerrados (de respuestas de al menos 3 días), 10 puntos más que antes', function () {
        // antes: las vendedoras, 20 pedidos de hace 10 días con 4 cancelados (20 %)
        for ($i = 0; $i < 20; $i++) {
            sugChat(1600 + $i, [], ['status_id' => $i < 4 ? 5 : 4, 'created_at' => now()->subDays(10)], ['phone' => '+5841416' . $i]);
        }
        $tema = todosPrendidoHace(todosTema('¿Cuándo llega?', 'Te llega mañana mismo.'), 6);
        expect($tema->always_baseline['lost'])->toMatchArray(['rate' => 20.0, 'source' => 'sellers']);
        // las de hoy no cuentan para los pedidos (todavía van en camino): 20 respuestas de hace 1 hora, todas canceladas
        todosRespuestas(1700, $tema->id, 20, 20, null, 1, 'ia', 'Cancelado');
        expect(AlwaysAttendant::brakes(true))->toBe([]);

        // 15 de hace 4 días: 5 cancelados o rechazados (33 %)
        todosRespuestas(1800, $tema->id, 15, 5, null, 96, 'ia', 'Entregado', 'Rechazado');
        expect(AlwaysAttendant::brakes(true))->toBe([$tema->id])
            ->and($tema->fresh()->always_brake['kind'])->toBe('lost')
            ->and($tema->fresh()->always_brake['text'])->toContain('de los 15 pedidos ya cerrados')->toContain('se cancelaron o rechazaron 5 (33 %)')
            ->toContain('antes, 20 % (de todos los pedidos de las vendedoras)');
    });

    it('no frena sin lo mínimo (19 respuestas) ni si no empeoró; mira solo lo de después de prenderlo', function () {
        $tema = todosPrendidoHace(todosTema('¿Cuándo llega?', 'Te llega mañana mismo.'), 2);
        todosRespuestas(1900, $tema->id, 19, 19, 'Qué estafa, llámame', 2);
        expect(AlwaysAttendant::brakes(true))->toBe([]);

        // 30 respuestas, 1 queja (3 %): no empeoró
        $otro = todosPrendidoHace(todosTema('¿Cómo se paga?', 'Lo pagas al recibirlo.'), 2);
        todosRespuestas(2000, $otro->id, 30, 1, 'Qué fastidio', 2);
        expect(AlwaysAttendant::brakes(true))->toBe([]);

        // lo de antes de prenderlo no cuenta: el dueño lo vuelve a prender y empieza de cero
        $tercero = todosTema('¿Qué talla?', 'Dime tu talla y te digo.');
        todosRespuestas(2100, $tercero->id, 20, 20, 'Qué mal servicio, llámame', 5);
        $tercero->forceFill(['always_at' => now()->subHours(1)])->save();
        expect(AlwaysAttendant::brakes(true))->toBe([]);
    });

    it('apagada no frena nada (la IA no atiende ningún tema)', function () {
        $tema = todosPrendidoHace(todosTema('¿Cuándo llega?', 'Te llega mañana mismo.'), 2);
        todosRespuestas(2300, $tema->id, 20, 10, 'Qué estafa, llámame', 2);
        AlwaysAttendant::save(['enabled' => false]);

        expect(AlwaysAttendant::brakes(true))->toBe([])->and($tema->fresh()->always)->toBeTrue();
    });

    it('mira cada 10 minutos (no en cada vuelta)', function () {
        $tema = todosPrendidoHace(todosTema('¿Cuándo llega?', 'Te llega mañana mismo.'), 2);
        expect(AlwaysAttendant::brakes())->toBe([]);                       // primera vuelta: miró, nada que frenar
        todosRespuestas(2200, $tema->id, 20, 5, 'Qué estafa', 2);
        expect(AlwaysAttendant::brakes())->toBe([]);                       // a los segundos: no vuelve a mirar
        Carbon::setTestNow('2026-12-15 10:11:00');
        Cache::flush();
        solaCorrer();                                                       // la vuelta de cada minuto lo mira
        expect($tema->fresh()->always)->toBeFalse();
    });

    it('«Tu día» no lo muestra si hoy no se frenó nada, y con dos dice cuántos', function () {
        $o = ReminderRules::occurrence('ai_topic_brake', '2026-12-15', '2026-12-15', ['ai_topic_brake' => AlwaysAttendant::brakesToday()]);
        expect($o['hidden'])->toBeTrue()
            ->and(ReminderRules::RULES['ai_topic_brake'])->toMatchArray(['repeat' => 'all_days', 'auto' => false, 'streak' => false]);

        foreach (['¿Cuándo llega?', '¿Cómo se paga?'] as $i => $t) {
            sugTema($t, 'Algo')->forceFill(['always_brake_at' => now(), 'always_brake' => ['kind' => 'complaints', 'text' => "Más quejas {$i}"]])->save();
        }
        sugTema('Ayer', 'Algo')->forceFill(['always_brake_at' => now()->subDay(), 'always_brake' => ['kind' => 'lost', 'text' => 'ayer']])->save();
        $o = ReminderRules::occurrence('ai_topic_brake', '2026-12-15', '2026-12-15', ['ai_topic_brake' => AlwaysAttendant::brakesToday()]);
        expect($o['title'])->toBe('La IA dejó de atender 2 temas')->and($o['lines'])->toHaveCount(2);
    });
});

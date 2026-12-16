<?php

use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\AttentionSuggestion;
use App\Models\CalendarMark;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\OrderAssignedNotification;
use App\Services\Ai\AiHealth;
use App\Services\Attention\AlwaysAttendant;
use App\Services\Attention\NightAttendant;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\ConversationBucketService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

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

    it('solo los temas soltados: uno que contesta sola de noche (etapa D) no sirve en horario; sin ningún tema soltado no anota nada', function () {
        todosEncender();
        NightAttendant::save(['enabled' => true]);
        solaTema('¿Cuándo llega?', 'Te llega mañana mismo.');                 // marcado de noche, no «siempre»
        $m = solaChat(903, '¿Para cuándo me llega?');
        sugIa('Te llega mañana mismo.', true, [1]);
        solaCorrer();

        expect(solaFila($m))->toBeNull()
            ->and(solaLlamadasIa())->toBe(0)
            ->and(solaEnviados())->toBe([]);
    });

    it('lo de un producto sin ningún tema soltado no le toca: no llama a la IA, no cuenta en el marcador ni en «Lo último» y no atrasa la vuelta', function () {
        todosEncender();
        todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.', 2);   // soltado solo para Solo Brillo
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [1]);
        // 20 clientes de Comprimax a la vez (más que los 15 que esperan a la IA en una vuelta): ninguno espera a la IA
        foreach (range(0, 19) as $i) {
            solaChat(980 + $i, '¿Para cuándo me llega?', 1, [], [], ['phone' => '+5841400009' . (80 + $i)]);
        }
        $out = solaCorrer();

        expect($out)->toMatchArray(['sent' => 0, 'person' => 0, 'skipped' => 20, 'waiting' => 0])
            ->and(AttentionAutoReply::where('reason_code', 'no_topics')->where('status', 'skipped')->count())->toBe(20)
            ->and(solaLlamadasIa())->toBe(0)
            ->and(NightAttendant::score(NightAttendant::ALWAYS))->toMatchArray(['sent' => 0, 'person' => 0, 'not_theirs' => 0])
            ->and(\App\Http\Controllers\AttentionAloneController::recent(NightAttendant::ALWAYS))->toBe([])
            ->and(todosPestana(980))->toBeNull();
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

    it('de noche con las dos encendidas: la fila es de la D, contesta con sus temas y con los soltados, y cuenta en la D (el freno del tema la mira igual)', function () {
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

        // el alcance no cambia: lo de noche es de la D (su tope, su gasto, su marcador) y el chat no se mueve (sigue en «Atención»)
        expect(solaFila($a)->only(['status', 'scope', 'item_ids']))->toBe(['status' => 'sent', 'scope' => 'night', 'item_ids' => [$siempre->id]])
            ->and(solaFila($b)->only(['status', 'scope']))->toBe(['status' => 'sent', 'scope' => 'night'])
            ->and([NightAttendant::todayAsked(NightAttendant::NIGHT), NightAttendant::todayAsked(NightAttendant::ALWAYS)])->toBe([2, 0])
            ->and(NightAttendant::score(NightAttendant::ALWAYS)['sent'])->toBe(0)
            ->and(NightAttendant::score()['sent'])->toBe(2)
            ->and(todosPestana(905))->toBeNull()
            // el freno del tema soltado mira todas sus respuestas, también las de noche de la D
            ->and(AlwaysAttendant::current($siempre->fresh())['answers'])->toBe(1);
    });

    it('de noche con las dos encendidas, el tope es el de la D aunque conteste con un tema de la E: nunca sin tope', function () {
        todosEncender(true, 10);
        NightAttendant::save(['enabled' => true, 'daily' => 5]);
        Carbon::setTestNow('2026-12-15 22:00:00');
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        foreach (range(0, 12) as $i) {
            solaChat(940 + $i, '¿Para cuándo me llega?', 1, [], [], ['phone' => '+5841400009' . (40 + $i)]);
        }
        solaCorrer();

        expect(solaLlamadasIa())->toBe(5)
            ->and(AttentionAutoReply::where('status', 'sent')->count())->toBe(5)
            ->and(AttentionAutoReply::where('reason_code', 'limit')->count())->toBe(8)
            ->and([NightAttendant::todayAsked(NightAttendant::NIGHT), NightAttendant::todayAsked(NightAttendant::ALWAYS)])->toBe([5, 0]);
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

        // es la atención de siempre: no le tocaba a la IA (no cuenta en «Pasaron a una vendedora»)
        expect(solaFila($m)->only(['status', 'reason_code', 'candidate']))->toBe(['status' => 'person', 'reason_code' => 'seller_busy', 'candidate' => false])
            ->and(solaEnviados())->toBe([])
            ->and(NightAttendant::score(NightAttendant::ALWAYS))->toMatchArray(['person' => 0, 'not_theirs' => 1]);
    });

    it('si una vendedora le escribió en la última media hora, la IA no se mete (y no cuenta como que pasó a una vendedora)', function () {
        $m = solaChat(916, '¿Para cuándo me llega?', 1, [['v', 'Hola, ya te ayudo', 10]]);
        solaCorrer();

        expect(solaFila($m)->only(['reason_code', 'candidate']))->toBe(['reason_code' => 'seller_live', 'candidate' => false])->and(solaEnviados())->toBe([])
            ->and(NightAttendant::score(NightAttendant::ALWAYS))->toMatchArray(['person' => 0, 'not_theirs' => 1]);
    });

    it('la misma respuesta no le sale dos veces: si vuelve a preguntar lo mismo, lo sigue la vendedora', function () {
        $m = solaChat(919, '¿Para cuándo me llega?');
        solaCorrer();
        Carbon::setTestNow('2026-12-15 10:05:00');
        $otra = sugMensaje(919, 'c', '¿Pero seguro que mañana me llega?', 1);
        solaLlega($otra);
        solaCorrer();

        expect(solaFila($m)->status)->toBe('sent')
            ->and(solaFila($otra)->only(['status', 'reason_code', 'candidate']))->toBe(['status' => 'person', 'reason_code' => 'repeat', 'candidate' => true])
            ->and(solaFila($otra)->reason)->toContain('esa misma respuesta')
            ->and(solaEnviados())->toBe(['Te llega mañana mismo, dentro de nuestro horario.']);
    });

    it('una conversación larga: como mucho 3 respuestas solas al mismo cliente en 24 horas', function () {
        // tres preguntas distintas (la misma respuesta dos veces no sale)
        $temas = [['¿Para cuándo me llega?', $this->tema], ['¿Se puede lavar en lavadora?', todosTema('¿Se puede lavar?', 'Se lava a mano, con agua fría y jabón suave.')],
            ['¿Qué talla me queda?', todosTema('¿Qué talla pido?', 'Escríbeme tu medida de cintura y te digo la talla exacta.')]];
        foreach ($temas as $n => [$pregunta, $tema]) {
            Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00')->addMinutes(($n + 1) * 10));
            sugIa(\App\Services\Attention\ReplySuggester::answerOf($tema), true, [$tema->id]);
            $m = $n === 0 ? solaChat(917, $pregunta) : sugMensaje(917, 'c', $pregunta, 1);
            if ($n > 0) {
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
        $o = ReminderRules::occurrence('ai_topic_brake', '2026-12-15', '2026-12-15', ['ai_topic_brake' => AlwaysAttendant::brakesForDay()]);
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
        $o = ReminderRules::occurrence('ai_topic_brake', '2026-12-15', '2026-12-15', ['ai_topic_brake' => AlwaysAttendant::brakesForDay()]);
        expect($o['hidden'])->toBeTrue()
            ->and(ReminderRules::RULES['ai_topic_brake'])->toMatchArray(['repeat' => 'all_days', 'auto' => false, 'streak' => false]);

        foreach (['¿Cuándo llega?', '¿Cómo se paga?'] as $i => $t) {
            sugTema($t, 'Algo')->forceFill(['always_brake_at' => now(), 'always_brake' => ['kind' => 'complaints', 'text' => "Más quejas {$i}"]])->save();
        }
        sugTema('Hace 8 días', 'Algo')->forceFill(['always_brake_at' => now()->subDays(8), 'always_brake' => ['kind' => 'lost', 'text' => 'viejo']])->save();
        $o = ReminderRules::occurrence('ai_topic_brake', '2026-12-15', '2026-12-15', ['ai_topic_brake' => AlwaysAttendant::brakesForDay()]);
        expect($o['title'])->toBe('La IA dejó de atender 2 temas')->and($o['lines'])->toHaveCount(2)
            ->and($o['lines'][0]['value'])->toBe('hoy, 10:00');
    });

    it('«Tu día»: uno que se frenó de noche sale también al día siguiente, hasta que el dueño marca el recordatorio', function () {
        Schema::create('calendar_marks', fn ($t) => [$t->id(), $t->string('item_key'), $t->date('occurs_on'), $t->string('status'), $t->text('note')->nullable(),
            $t->string('source')->nullable(), $t->unsignedBigInteger('marked_by')->nullable(), $t->timestamps()]);
        Carbon::setTestNow('2026-12-15 22:00:00');
        $tema = sugTema('¿Cuándo llega?', 'Algo');
        $tema->forceFill(['always_brake_at' => now(), 'always_brake' => ['kind' => 'complaints', 'text' => 'Más quejas']])->save();

        // al día siguiente, a las 8:00: sigue ahí, con la hora del freno
        Carbon::setTestNow('2026-12-16 08:00:00');
        $o = ReminderRules::occurrence('ai_topic_brake', '2026-12-16', '2026-12-16', ['ai_topic_brake' => AlwaysAttendant::brakesForDay(now())]);
        expect($o['hidden'] ?? false)->toBeFalse()->and($o['title'])->toBe('La IA dejó de atender «¿Cuándo llega?»')
            ->and($o['lines'][0]['value'])->toBe('15/12, 22:00');

        // una marca de antes del freno no cuenta; la de después, sí
        CalendarMark::create(['item_key' => AlwaysAttendant::BRAKE_REMINDER, 'occurs_on' => '2026-12-15', 'status' => 'done'])
            ->forceFill(['updated_at' => Carbon::parse('2026-12-15 09:00:00')])->saveQuietly();
        expect(AlwaysAttendant::brakesForDay(now()))->toHaveCount(1);
        CalendarMark::create(['item_key' => AlwaysAttendant::BRAKE_REMINDER, 'occurs_on' => '2026-12-16', 'status' => 'done']);
        Carbon::setTestNow('2026-12-17 08:00:00');
        $o = ReminderRules::occurrence('ai_topic_brake', '2026-12-17', '2026-12-17', ['ai_topic_brake' => AlwaysAttendant::brakesForDay(now())]);
        expect($o['hidden'])->toBeTrue();

        // si el dueño lo volvió a soltar, tampoco sale
        $otro = sugTema('¿Cómo se paga?', 'Algo');
        $otro->forceFill(['always_brake_at' => now()->subHours(9), 'always_brake' => ['kind' => 'lost', 'text' => 'x']])->save();
        expect(AlwaysAttendant::brakesForDay(now()))->toHaveCount(1);
        $otro->forceFill(['always' => true, 'always_at' => now()->subHour()])->save();
        expect(AlwaysAttendant::brakesForDay(now()))->toBe([]);
    });

    it('el freno también desmarca «La IA puede contestar sola» del tema: esos mensajes vuelven a las vendedoras también de noche', function () {
        NightAttendant::save(['enabled' => true]);
        $tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        expect(NightAttendant::setTopic($tema->fresh(), true, 1))->toBeNull();
        $tema = todosPrendidoHace($tema->fresh(), 2);
        todosRespuestas(2400, $tema->id, 20, 11, '¿Me puedes llamar? Quiero hablar con alguien', 2);   // 55 % (antes, 40 %)
        DB::table('inventory_audit_logs')->delete();

        expect(AlwaysAttendant::brakes(true))->toBe([$tema->id]);
        $tema = $tema->fresh();
        expect($tema->only(['always', 'auto_reply']))->toBe(['always' => false, 'auto_reply' => false])
            ->and($tema->always_brake['night'])->toBeTrue()
            ->and($tema->always_brake['text'])->toContain('También dejó de contestarlo sola de noche')
            ->and(DB::table('inventory_audit_logs')->orderBy('id')->pluck('action')->all())->toBe(['ia_atiende_todos_freno', 'ia_atiende_sola_tema']);

        // esa noche, con «Atiende sola» encendida, la IA ya no lo contesta
        Carbon::setTestNow('2026-12-15 22:00:00');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$tema->id]);
        $m = solaChat(2500, '¿Para cuándo me llega?', 1, [], [], ['phone' => '+584140002500']);
        solaCorrer();
        expect(solaFila($m)->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'not_allowed'])
            ->and(solaEnviados())->toBe([]);
    });

    it('cada mensaje del cliente cuenta una vez: un cliente al que la IA le contestó 3 veces y se quejó una sola vez no apaga el tema', function () {
        $tema = todosPrendidoHace(todosTema('¿Cuándo llega?', 'Te llega mañana mismo.'), 2);
        todosRespuestas(2600, $tema->id, 17, 0, null, 3);
        // el cliente 2700: 3 respuestas de la IA con el tema (hace 3 h, 2 h y 1 h) y una sola queja al final
        sugChat(2700, [], [], ['phone' => '+584140002700']);
        foreach ([180, 120, 60] as $min) {
            $at = now()->subMinutes($min);
            $q = WhatsappMessage::forceCreate(['client_id' => 2700, 'order_id' => 2700, 'body' => '¿Para cuándo me llega?', 'is_from_client' => true,
                'message_type' => WhatsappMessage::TYPE_INCOMING, 'status' => 'delivered', 'sent_at' => $at->copy()->subMinute(), 'created_at' => $at->copy()->subMinute()]);
            $r = WhatsappMessage::forceCreate(['client_id' => 2700, 'order_id' => 2700, 'body' => 'Te llega mañana mismo.', 'is_from_client' => false,
                'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'auto_reply' => true, 'status' => 'sent', 'sent_at' => $at, 'created_at' => $at]);
            AttentionAutoReply::forceCreate(['client_id' => 2700, 'order_id' => 2700, 'message_id' => $q->id, 'status' => 'sent', 'signed' => true,
                'item_ids' => [$tema->id], 'reply_message_id' => $r->id, 'sent_at' => $at, 'candidate' => true, 'scope' => 'always']);
        }
        sugMensaje(2700, 'c', 'Qué mal servicio, nadie me responde lo que pregunto', 30);

        expect(AlwaysAttendant::current($tema))->toMatchArray(['answers' => 20, 'complaints' => 1, 'complaint_clients' => 1])
            ->and(AlwaysAttendant::brakes(true))->toBe([])
            ->and($tema->fresh()->always)->toBeTrue();
        // el porqué dice «N clientes» solo si son N clientes distintos
        expect(AlwaysAttendant::brakeText(['kind' => 'complaints', 'n' => 4, 'clients' => 3, 'of' => 20, 'after' => 20.0, 'before' => 5.0, 'source' => 'default']))
            ->toContain('hubo una queja en 4 de ellas, de 3 clientes (20 %)');
    });

    it('«lo de las vendedoras» se mide solo con pedidos que eran simples cuando se pidió la sugerencia', function () {
        $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
        // 10 respuestas de vendedoras en pedidos que ya iban en ruta (no simples): casi siempre se entregan; no cuentan
        todosRespuestas(2800, $tema->id, 10, 0, null, 120, 'vendedora', 'Entregado', null, NightAttendant::ALWAYS, false);
        DB::table('orders')->update(['agent_id' => null]);
        expect(AlwaysAttendant::referenceLost())->toMatchArray(['rate' => null, 'source' => 'none'])
            ->and(AlwaysAttendant::baseline($tema)['lost']['source'])->toBe('none');

        // 10 en pedidos simples: esos sí (3 cancelados: 30 %)
        todosRespuestas(2900, $tema->id, 10, 3, null, 120, 'vendedora', 'Entregado', 'Cancelado');
        expect(AlwaysAttendant::referenceLost())->toMatchArray(['closed' => 10, 'lost' => 3, 'rate' => 30.0, 'source' => 'answers'])
            ->and(AlwaysAttendant::baseline($tema)['lost'])->toMatchArray(['closed' => 10, 'rate' => 30.0, 'source' => 'topic']);
    });

    it('la sugerencia anota si el pedido era simple', function () {
        sugEncender();
        sugIa('Te llega mañana mismo.', true, []);
        sugChat(3000, [['c', '¿Para cuándo me llega?', 1]], [], ['phone' => '+584140003000']);
        sugChat(3001, [['c', '¿Para cuándo me llega?', 1]], ['status_id' => 3], ['phone' => '+584140003001']);   // en ruta
        sugPedir(3000);
        sugPedir(3001);

        expect(AttentionSuggestion::where('client_id', 3000)->value('simple'))->toBeTrue()
            ->and(AttentionSuggestion::where('client_id', 3001)->value('simple'))->toBeFalse();
    });
});

describe('el chat después de que contesta la IA', function () {
    beforeEach(function () {
        todosEncender();
        $this->tema = todosTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.');
        sugIa('Te llega mañana mismo, dentro de nuestro horario.', true, [$this->tema->id]);
    });

    it('se queda en «Seguimiento» aunque la vendedora lo abra (vuelve a calcularse) hasta que el cliente escriba', function () {
        solaChat(950, '¿Para cuándo me llega?');
        solaCorrer();
        expect(todosPestana(950))->toBe('follow_up');

        // abrirlo (markAsRead), un automático o el chat del pedido vuelven a calcular la pestaña: sigue en «Seguimiento»
        Carbon::setTestNow('2026-12-15 10:10:00');
        expect(ConversationBucketService::recalculate(950))->toBe('follow_up')->and(todosPestana(950))->toBe('follow_up');
        sugMensaje(950, 'sys', 'Orden #950 actualizada', 0);
        expect(ConversationBucketService::recalculate(950))->toBe('follow_up');

        // el cliente vuelve a escribir: a «Atención»
        sugMensaje(950, 'c', 'Ok, ¿y a qué hora?', 0);
        expect(ConversationBucketService::recalculate(950))->toBe('requires_attention')->and(todosPestana(950))->toBeNull();
    });

    it('si Meta avisa después que no le llegó: vuelve a «Atención» de su vendedora con la campanita, y el historial no dice «fuera de horario»', function () {
        $m = solaChat(960, '¿Para cuándo me llega?');
        solaCorrer();
        expect(todosPestana(960))->toBe('follow_up');

        Carbon::setTestNow('2026-12-15 10:03:00');
        WhatsappMessage::whereKey(solaFila($m)->reply_message_id)->update(['status' => 'failed']);
        expect(ConversationBucketService::recalculate(960))->toBe('requires_attention'); // ya no se sostiene
        DB::table('whatsapp_conversations')->where('client_id', 960)->update(['conversation_bucket' => 'follow_up', 'is_manual_bucket' => true]);
        solaCorrer();

        $row = solaFila($m);
        expect($row->only(['status', 'reason_code']))->toBe(['status' => 'person', 'reason_code' => 'failed'])
            ->and(todosPestana(960))->toBeNull()
            ->and(DB::table('whatsapp_conversations')->where('client_id', 960)->value('conversation_bucket'))->toBe('requires_attention');
        Notification::assertSentToTimes(User::find(10), OrderAssignedNotification::class, 1);
        $log = DB::table('order_activity_logs')->where('order_id', 960)->where('action', 'ia_respondio_sola_no_llego')->value('description');
        expect($log)->toContain('«La IA atiende a todos»')->not->toContain('fuera de horario');

        // a la hora de trabajo no vuelve a sonar
        Carbon::setTestNow('2026-12-15 11:30:00');
        solaCorrer();
        Notification::assertSentToTimes(User::find(10), OrderAssignedNotification::class, 1);
    });

    it('la sugerencia que quedó abierta para ese mensaje se vence: si la vendedora escribe después, no cuenta como «ignorada»', function () {
        sugEncender();
        solaChat(970, '¿Para cuándo me llega?');
        expect(sugPedir(970)['state'])->toBe('ready');   // la vendedora abrió el chat antes de que contestara la IA
        solaCorrer();

        Carbon::setTestNow('2026-12-15 11:05:00');
        $v = sugMensaje(970, 'v', 'Hola Carla, ¿te lo confirmo para mañana?', 0);
        \App\Services\Attention\ReplySuggester::resolve($v);

        expect(AttentionSuggestion::where('client_id', 970)->value('outcome'))->toBe(AttentionSuggestion::EXPIRED)
            ->and(\App\Http\Controllers\AttentionSuggestionController::measure()['by_topic'])->toBe([]);
    });
});

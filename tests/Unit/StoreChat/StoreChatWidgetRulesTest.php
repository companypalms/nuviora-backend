<?php

use App\Services\StoreChat\StoreChatKpis;
use App\Services\StoreChat\StoreChatRules;

// El chat en las landings, paso 2 (dueño, 15/12/2026, «apruebo todo»): el botón «¿Dudas?» en las landings. «A quién» de cada
// producto (pregunta 4, la A: a la mitad de las visitas hasta 100 pedidos de cada lado; igual o más → todos; 15 % menos → se
// apaga solo), los textos de la ventanita (nunca una IA) y lo que dice «¿Vende más con el chat?». PHP puro.

describe('«A quién» al guardar los ajustes', function () {
    $now = '2026-12-16 10:00:00';

    it('nace apagado: sin productos ni «A quién»', function () {
        $s = StoreChatRules::settings(null);

        expect($s['enabled'])->toBeFalse()->and($s['product_ids'])->toBe([])->and($s['rollout'])->toBe([]);
    });

    it('un producto que entra por primera vez se mide desde ahora en la mitad (o, si el dueño lo pone así, todos)', function () use ($now) {
        $r = StoreChatRules::rollout([], [], [7, 8], [8 => 'all'], $now);

        expect($r[7])->toBe(['mode' => 'half', 'since' => $now, 'decided_at' => null, 'verdict' => null, 'warned_at' => null])
            ->and($r[8])->toBe(['mode' => 'all', 'since' => $now, 'decided_at' => $now, 'verdict' => 'owner', 'warned_at' => null]);
    });

    it('desmarcar y volver a marcar no borra lo medido; pasar a todos a mano cierra la medición («lo decidió el dueño»)', function () use ($now) {
        $half = ['mode' => 'half', 'since' => '2026-12-01 09:00:00', 'decided_at' => null, 'verdict' => null, 'warned_at' => null];

        expect(StoreChatRules::rollout([7 => $half], [], [7], [], $now)[7])->toBe($half)
            ->and(StoreChatRules::rollout([7 => $half], [7], [7], ['7' => 'half'], $now)[7])->toBe($half)
            ->and(StoreChatRules::rollout([7 => $half], [7], [7], [7 => 'all'], $now)[7])
            ->toBe(['mode' => 'all', 'since' => '2026-12-01 09:00:00', 'decided_at' => $now, 'verdict' => 'owner', 'warned_at' => null]);
    });

    it('volver a la mitad (desde todos) o volver a prender uno que se apagó solo empieza una medición nueva', function () use ($now) {
        $all = ['mode' => 'all', 'since' => '2026-12-01 09:00:00', 'decided_at' => '2026-12-15 06:00:00', 'verdict' => 'better', 'warned_at' => null];
        $worse = ['mode' => 'half', 'since' => '2026-12-01 09:00:00', 'decided_at' => '2026-12-15 06:00:00', 'verdict' => 'worse', 'warned_at' => null];
        $fresh = ['mode' => 'half', 'since' => $now, 'decided_at' => null, 'verdict' => null, 'warned_at' => null];

        expect(StoreChatRules::rollout([7 => $all], [7], [7], [7 => 'half'], $now)[7])->toBe($fresh)
            ->and(StoreChatRules::rollout([7 => $worse], [], [7], [], $now)[7])->toBe($fresh)
            // todavía no lo vuelve a prender: queda como se apagó
            ->and(StoreChatRules::rollout([7 => $worse], [], [], [], $now)[7])->toBe($worse);
    });

    it('lo marcado antes del botón (sin «A quién» o sin su fecha de inicio) no sale hasta «Guardar», y al guardar empieza desde ahora', function () use ($now) {
        $old = StoreChatRules::settings(['enabled' => true, 'product_ids' => [7, 8], 'rollout' => [8 => ['mode' => 'all']]]);
        $started = StoreChatRules::settings(['enabled' => true, 'product_ids' => [7, 8], 'rollout' => StoreChatRules::rollout($old['rollout'], [7, 8], [7, 8], [], $now)]);
        $off = StoreChatRules::settings(['enabled' => false] + $started);

        expect(StoreChatRules::live($old, 7))->toBeFalse()->and(StoreChatRules::live($old, 8))->toBeFalse()
            ->and(StoreChatRules::waiting($old))->toBe([7, 8])
            ->and($started['rollout'][7])->toBe(['mode' => 'half', 'since' => $now, 'decided_at' => null, 'verdict' => null, 'warned_at' => null])
            ->and($started['rollout'][8])->toBe(['mode' => 'all', 'since' => $now, 'decided_at' => $now, 'verdict' => 'owner', 'warned_at' => null])
            ->and(StoreChatRules::live($started, 7))->toBeTrue()->and(StoreChatRules::live($started, 8))->toBeTrue()
            ->and(StoreChatRules::waiting($started))->toBe([])
            // apagado o sin marcar, nunca
            ->and(StoreChatRules::live($off, 7))->toBeFalse()
            ->and(StoreChatRules::live($started, 9))->toBeFalse();
    });

    it('lo guardado se limpia: un modo raro es la mitad, una fecha rara no cuenta y un id raro se va', function () {
        $s = StoreChatRules::settings(['rollout' => ['7' => ['mode' => 'todos', 'since' => 'ayer', 'verdict' => 'quizás'], '-1' => ['mode' => 'all'], 'x' => []]]);

        expect($s['rollout'])->toBe([7 => ['mode' => 'half', 'since' => null, 'decided_at' => null, 'verdict' => null, 'warned_at' => null]]);
    });
});

describe('La ventanita', function () {
    it('ningún texto nombra a una IA, dice que es una persona ni da montos (también en la página de la ventanita)', function () {
        $texts = [...array_filter(StoreChatRules::WIDGET, 'is_string'), ...StoreChatRules::WIDGET['quick']];
        $html = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/storefront/chat.html');
        // lo que se ve de la página sin los textos del servidor: el título y los atributos
        preg_match_all('/<title>([^<]*)<\/title>|aria-label="([^"]*)"/u', $html, $m);
        foreach ([...$texts, ...array_filter([...$m[1], ...$m[2]])] as $text) {
            expect(StoreChatRules::identity($text))->toBeNull($text)
                ->and(preg_match(StoreChatRules::AUTOMATIC, $text))->toBe(0, $text)
                ->and(preg_match(StoreChatRules::MONEY_WORDS, $text))->toBe(0, $text)
                ->and(preg_match('/\d/', $text))->toBe(0, $text);
        }
        expect(StoreChatRules::WIDGET['bubble'])->toBe('¿Dudas?')
            ->and(StoreChatRules::WIDGET['title'])->toBe('¿Tienes dudas? Pregúntanos')
            ->and(StoreChatRules::WIDGET['quick'])->toBe(['¿Para qué sirve?', '¿Cuánto cuesta?', '¿Cómo lo pido?'])
            ->and(StoreChatRules::WIDGET['preview'])->toContain('«Chat de la tienda» › «Pruébalo»');
    });

    it('la página de la ventanita pone el texto de las respuestas como texto (nunca HTML) y solo le habla a la página que la puso', function () {
        $html = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/storefront/chat.html');

        expect($html)->not->toContain('innerHTML')
            ->and($html)->toContain('postMessage(msg, C.o)')
            ->and($html)->toContain('<script nonce="__NVC_NONCE__">')
            ->and($html)->toContain('/*__NVC_CONFIG__*/null')
            ->and($html)->not->toMatch('/fbq|facebook/i');
    });

    it('el tope por conexión es holgado (muchos teléfonos comparten la conexión en Venezuela)', function () {
        expect(StoreChatRules::IP_PER_MINUTE)->toBe(10)->and(StoreChatRules::IP_PER_HOUR)->toBe(100);
    });
});

describe('«¿Vende más con el chat?»', function () {
    it('con menos de 100 pedidos de un lado o menos de 14 días, no decide', function () {
        expect(StoreChatKpis::evaluate(['visits' => 4000, 'orders' => 99], ['visits' => 4000, 'orders' => 140], 20)['key'])->toBe('measuring')
            ->and(StoreChatKpis::evaluate(['visits' => 4000, 'orders' => 150], ['visits' => 4000, 'orders' => 140], 13)['key'])->toBe('measuring')
            ->and(StoreChatKpis::evaluate(['visits' => 4000, 'orders' => 99], ['visits' => 4000, 'orders' => 140], 20)['text'])
            ->toBe('Midiendo: decide con 100 pedidos de cada lado y al menos 14 días (van 99 con chat y 140 sin chat; día 20).');
    });

    it('con la muestra: 15 % menos de pedidos por cada 100 visitas (o todavía menos) es «Va peor»; si no, «Vende igual o más»', function () {
        // sin chat 3 por cada 100; con chat 2,55 (15 % menos justo): va peor
        $worse = StoreChatKpis::evaluate(['visits' => 4000, 'orders' => 102], ['visits' => 4000, 'orders' => 120], 14);
        // con chat 2,6 (13,3 % menos): todavía «igual o más» (la diferencia puede ser suerte)
        $close = StoreChatKpis::evaluate(['visits' => 4000, 'orders' => 104], ['visits' => 4000, 'orders' => 120], 14);
        $better = StoreChatKpis::evaluate(['visits' => 3000, 'orders' => 120], ['visits' => 4000, 'orders' => 120], 21);

        expect($worse['key'])->toBe('worse')
            ->and($worse['text'])->toBe('Con el chat vende menos (un 15 % menos): con chat, 2,6 pedidos por cada 100 visitas; sin chat, 3.')
            ->and($close['key'])->toBe('better')
            ->and($better['key'])->toBe('better')
            ->and($better['text'])->toBe('Vende igual o más con el chat: con chat, 4 pedidos por cada 100 visitas; sin chat, 3.');
    });

    it('a los 30 días sin muestra: «Sin muestra» (sigue en la mitad y decide el dueño)', function () {
        $r = StoreChatKpis::evaluate(['visits' => 900, 'orders' => 38], ['visits' => 900, 'orders' => 41], 30);

        expect($r['key'])->toBe('no_sample')->and($r['text'])->toContain('(van 38 con chat y 41 sin chat): sigue en la mitad de las visitas');
    });

    it('sin visitas contadas no decide aunque haya pedidos (no se adivina)', function () {
        expect(StoreChatKpis::evaluate(['visits' => 0, 'orders' => 120], ['visits' => 4000, 'orders' => 120], 20)['key'])->toBe('measuring')
            ->and(StoreChatKpis::per100(3, 0))->toBeNull()
            ->and(StoreChatKpis::num(null))->toBe('—')
            ->and(StoreChatKpis::num(2.0))->toBe('2')
            ->and(StoreChatKpis::num(12.5))->toBe('12,5');
    });
});

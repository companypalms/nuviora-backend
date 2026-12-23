<?php

use App\Services\Meta\Queue\PieceCatalog;
use App\Services\Meta\Queue\PieceChecks;
use App\Services\Meta\Queue\PieceOrder;
use App\Services\Meta\Queue\PieceRules;

// La checklist de cada pieza (paso 4 de PLAN-CALIDAD-DE-CREATIVOS): sus textos los aprobó el dueño el 22/12/2026.

$points = fn (string $kind, array $c) => collect(PieceCatalog::groups($kind, $c))->flatMap(fn ($g) => $g['points'])->keyBy('key');

it('un video con hook nuevo lleva 14 puntos en 5 grupos; una imagen, 7', function () use ($points) {
    $c = ['order' => 'hook', 'angle' => 'Posparto', 'varies' => true];
    expect($points('video', $c)->keys()->all())->toBe(['orden', 'hook', 'angulo', 'producto', 'informacion', 'convence', 'aida', 'ajeno', 'tomas', 'ritmo', 'subtitulos', 'voz', 'musica', 'visto'])
        ->and(array_column(PieceCatalog::groups('video', $c), 'title'))->toBe(['Lo que se pidió', 'Lo que dice y muestra', 'Cómo se ve', 'Cómo se oye', 'Para terminar'])
        ->and($points('image', $c)->keys()->all())->toBe(['orden', 'angulo', 'producto', 'informacion', 'ajeno', 'legible', 'limpia'])
        ->and($points('video', $c)->where('grave', true)->keys()->all())->toBe(['producto', 'aida', 'ajeno'])
        ->and($points('video', $c)['orden']['label'])->toBe('Cambié solo el hook; lo demás quedó igual')
        ->and($points('image', $c)['orden']['label'])->toBe('Cambié solo lo primero que se ve y se lee; lo demás quedó igual')
        ->and($points('video', $c)['angulo']['label'])->toBe('Todo el video habla de Posparto');
});

it('el punto del hook sale solo si lleva un hook nuevo', function () use ($points) {
    foreach (['hook', 'fatigue', 'winner_hook', 'new_concept', 'new_angle', 'top_funnel'] as $order) {
        expect($points('video', ['order' => $order]))->toHaveKey('hook');
    }
    foreach (['after_hook', 'middle', 'close', 'click', 'format', 'iteration', null] as $order) {
        expect($points('video', ['order' => $order]))->not->toHaveKey('hook')->toHaveCount(13);
    }
});

it('todo lo que se puede pedir tiene su frase', function () use ($points) {
    foreach (array_keys(PieceRules::TESTS) as $test) {
        foreach (['C0146', null] as $of) {
            $order = PieceOrder::of(['kind' => $of ? 'iteration' : 'new_concept', 'test' => $test, 'iterates' => $of, 'angle' => 'Posparto']);
            expect($points('video', ['order' => $order['key'], 'angle' => 'Posparto'])['orden']['label'])->not->toBe('')->not->toContain('  ');
        }
    }
    expect($points('video', ['order' => 'format', 'style' => 'testimonio'])['orden']['label'])->toBe('Es el mismo mensaje, en testimonio')
        ->and($points('video', ['order' => 'new_concept', 'angle' => 'Posparto'])['orden']['label'])->toBe('Es una idea nueva de Posparto, distinta a las otras piezas')
        ->and($points('video', ['order' => 'new_concept', 'angle' => 'Posparto', 'alone' => true])['orden']['label'])->toBe('Es una idea nueva de Posparto')
        ->and($points('video', ['order' => null])['orden']['label'])->toBe('Corregí lo que me pidieron');
});

it('el tono: ayuda, no regaña; y cada punto tiene nombre corto', function () use ($points) {
    foreach (['video', 'image'] as $kind) {
        foreach ($points($kind, ['order' => 'hook', 'angle' => 'Posparto', 'varies' => true]) as $key => $p) {
            expect(PieceCatalog::NAMES)->toHaveKey($key)->and(mb_strtolower($p['label'] . ' ' . $p['help']))->not->toMatch('/obligatorio|incumpl|error tuyo/')
                ->and($p['help'])->not->toBe('');
        }
    }
});

it('al líder no se le dice que le avise a su líder', function () use ($points) {
    expect($points('video', ['order' => 'hook', 'varies' => true, 'own' => true])['orden']['help'])->not->toContain('tu líder');
});

it('qué falta: los puntos sin contestar y las notas sin su porqué', function () {
    $groups = PieceCatalog::groups('image', ['order' => 'hook']);
    $all = array_fill_keys(['orden', 'angulo', 'producto', 'informacion', 'ajeno', 'legible', 'limpia'], ['state' => 'ok']);
    expect(PieceChecks::answered($groups, 'own', $all)['problem'])->toBeNull()
        ->and(PieceChecks::answered($groups, 'own', array_diff_key($all, ['ajeno' => 1]))['problem'])->toBe('falta 1 punto de su lista.')
        ->and(PieceChecks::answered($groups, 'own', ['ajeno' => ['state' => 'note', 'reason' => '   corto   ']] + $all)['problem'])->toContain('cuenta por qué')
        ->and(PieceChecks::answered($groups, 'own', $all + ['visto' => ['state' => 'ok']])['points'])->not->toHaveKey('visto'); // no es de una imagen
});

// Devolver con los mismos puntos (paso 5): los textos los aprobó el dueño el 22/12/2026 (guias/trabajo/FICHA-DEVOLVER.md).
$asks = fn (string $kind, array $c, ?string $source = null) => collect(PieceCatalog::asks($kind, $c, $source));

it('lo que se pidió, dicho al revés, según la orden de la pieza', function () use ($asks) {
    $first = fn (?string $order, array $c = [], string $kind = 'video', ?string $source = null) => array_column($asks($kind, ['order' => $order, 'angle' => 'Posparto'] + $c, $source)[0]['asks'], 'label');
    foreach (['hook', 'fatigue', 'winner_hook'] as $o) {
        expect($first($o))->toBe(['Lo demás no quedó igual', 'El hook no es el de la referencia', 'El hook no conecta con lo que sigue']);
    }
    expect($first('after_hook'))->toBe(['El hook cambió', 'No va más rápido ni más directo', 'Ya no se entiende lo mismo'])
        ->and($first('middle'))->toBe(['El inicio cambió', 'El medio sigue lento', 'Ya no se entiende lo mismo'])
        ->and($first('close'))->toBe(['Lo de antes cambió', 'El cierre sigue largo o llama tarde a comprar'])
        ->and($first('click'))->toBe(['Lo de antes cambió', 'El llamado es casi el mismo', 'No dice qué hacer'])
        ->and($first('format', ['style' => 'testimonio']))->toBe(['No dice lo mismo', 'No se nota que es un testimonio'])
        ->and($first('format', ['style' => 'otro']))->toBe(['No dice lo mismo', 'No se nota el formato que se pidió'])
        ->and($first('new_concept'))->toBe(['No habla de Posparto', 'Se parece a otra pieza', 'No sigue la referencia'])
        ->and($first('new_concept', ['alone' => true], 'video', 'own'))->toBe(['No habla de Posparto'])
        ->and($first('new_angle'))->toBe(['Posparto no se entiende al principio', 'No sigue la referencia'])
        ->and($first('top_funnel'))->toBe(['No empieza por el problema', 'No se entiende en los primeros segundos'])
        ->and($first('iteration', ['varies' => true]))->toBe(['No se nota qué cambió', 'El mensaje cambió'])
        ->and($first('iteration'))->toBe(['No hace lo que dice el encargo'])
        ->and($first(null))->toBe(['No corrigió lo que se le pidió'])
        ->and($first('hook', [], 'image'))->toBe(['Lo demás no quedó igual', 'Lo primero que se ve no es lo de la referencia', 'Lo primero que se ve no conecta con lo que sigue']);
});

it('cada frase tiene su clave, un punto que existe y su «¿Cómo se hace bien?»', function () use ($asks, $points) {
    $orders = ['hook', 'fatigue', 'winner_hook', 'after_hook', 'middle', 'close', 'click', 'format', 'new_concept', 'new_angle', 'top_funnel', 'iteration', null];
    foreach (['video', 'image'] as $kind) {
        foreach ($orders as $order) {
            $c = ['order' => $order, 'angle' => 'Posparto', 'varies' => true];
            $all = $asks($kind, $c)->flatMap(fn ($g) => $g['asks']);
            $keys = $all->flatMap(fn ($a) => [$a['key'], ...array_column($a['options'], 'key')]);
            expect($keys->duplicates()->all())->toBe([])->and($keys->max(fn ($k) => strlen($k)))->toBeLessThanOrEqual(30)
                ->and($all->last())->key->toBe('otra')->text->toBeNull();
            foreach ($all->slice(0, -1) as $a) {
                expect(PieceCatalog::NAMES)->toHaveKey($a['point'])->and($a['help'])->toBeString()->not->toBe('')->and($a['text'])->not->toBe('')->and($a['short'])->not->toContain('  ');
            }
            // Todo lo que revisa el editor se puede devolver (menos «Lo vi completo»)
            expect($points($kind, $c)->keys()->diff($all->pluck('point'))->values()->all())->toBe($kind === 'video' ? ['visto'] : []);
        }
    }
});

it('«Hook flojo» no sale si se pidió dejar el hook igual, y lo de AIDA pide decir cuál', function () use ($asks) {
    $keys = fn (?string $order) => $asks('video', ['order' => $order])->flatMap(fn ($g) => $g['asks'])->pluck('key')->all();
    foreach (['after_hook', 'middle', 'close', 'click'] as $o) {
        expect($keys($o))->not->toContain('hook');
    }
    expect($keys('hook'))->toContain('hook')->and($keys('format'))->toContain('hook');
    $aida = $asks('video', ['order' => 'hook'])->flatMap(fn ($g) => $g['asks'])->firstWhere('key', 'aida');
    expect($aida['grave'])->toBeTrue()->and(array_column($aida['options'], 'label'))->toBe(['Atención', 'Interés', 'Deseo', 'Llamado']);
});

<?php

use App\Services\Meta\Queue\PieceOrder;
use App\Services\Meta\Queue\PieceRules;

// La orden de una pieza en una frase: qué se pidió, por qué y qué parte del video cambia (plan de calidad de creativos, paso 1).

$order = fn (array $p) => PieceOrder::of($p + ['kind' => 'iteration', 'test' => null, 'rules' => true, 'iterates' => 'C0146 POSP', 'angle' => 'Posparto']);
$new = fn (array $p) => PieceOrder::of($p + ['kind' => 'new_concept', 'test' => null, 'rules' => true, 'iterates' => null, 'angle' => 'Posparto']);

describe('La orden de una variación', function () use ($order) {
    it('dice qué cambiar, por qué y qué parte del video', function (string $test, string $title, string $why, string $part) use ($order) {
        expect($order(['test' => $test]))->toMatchArray(['title' => $title, 'why' => $why, 'part' => $part, 'note' => null]);
    })->with([
        ['hook', 'Cambiar solo el hook de C0146 POSP', 'Poca gente se quedaba a verlo.', 'hook'],
        ['fatigue', 'Cambiar solo el hook de C0146 POSP', 'La gente ya lo vio mucho.', 'hook'],
        ['winner_hook', 'Cambiar solo el hook de C0146 POSP', 'Es ganador y queremos que dure más.', 'hook'],
        ['after_hook', 'Mejorar el hold rate de C0146 POSP (cuánta gente se queda después del hook)', 'El hook funcionó, pero la gente se iba después.', 'after_hook'],
        ['middle', 'Mejorar el medio de C0146 POSP', 'La gente se iba a la mitad.', 'middle'],
        ['close', 'Mejorar el cierre de C0146 POSP', 'La gente se iba antes del final.', 'close'],
        ['click', 'Cambiar solo el llamado a comprar de C0146 POSP', 'Lo veían, pero pocos lo tocaban.', 'close'],
    ]);

    it('de formato: dice el que se pidió y, si no se guardó, «otro formato»', function () use ($order) {
        $title = fn (?string $style) => $order(['test' => 'format', 'asked_style' => $style])['title'];
        expect($title('ugc'))->toBe('El mismo mensaje de C0146 POSP, en UGC')
            ->and($title('testimonio'))->toBe('El mismo mensaje de C0146 POSP, en testimonio')
            ->and($title('animado'))->toBe('El mismo mensaje de C0146 POSP, en animación con IA')
            ->and($title('otro'))->toBe('El mismo mensaje de C0146 POSP, en otro formato')
            ->and($title(null))->toBe('El mismo mensaje de C0146 POSP, en otro formato');
    });

    it('en una imagen no hay segundos ni barra', function () use ($order) {
        expect($order(['test' => 'hook', 'image' => true]))->toMatchArray(['title' => 'Cambiar lo primero que se ve y se lee de C0146 POSP', 'part' => null, 'part_label' => null])
            ->and($order(['test' => 'format', 'asked_style' => 'imagen', 'image' => true]))->toMatchArray(['title' => 'El mismo mensaje de C0146 POSP, en imagen', 'part' => null]);
    });

    it('de las reglas sin decir qué variar: de hook, sin inventar el porqué', function (?string $test) use ($order) {
        expect($order(['test' => $test]))->toMatchArray(['key' => 'hook', 'title' => 'Cambiar solo el hook de C0146 POSP', 'why' => 'Queremos probar otro hook.', 'part' => 'hook']);
    })->with([null, 'iteration', 'angle']);

    it('escrita por el dueño: lo que cambia, tal cual y sin precios', function () use ($order) {
        expect($order(['rules' => false, 'change' => 'Con la toma del parque. Cuesta $25.']))
            ->toMatchArray(['title' => 'Una variación de C0146 POSP', 'why' => null, 'note' => 'Con la toma del parque.', 'part' => null]);
    });

    it('lo que redactó la IA en una pieza de las reglas no sale', function () use ($order) {
        expect(json_encode($order(['test' => 'hook', 'change' => 'Empieza dudando frente al espejo'])))->not->toContain('dudando');
    });

    it('cargada: sin porqué (nadie comprobó que fuera ganador)', function () use ($order) {
        expect($order(['test' => 'winner_hook', 'rules' => false, 'imported' => true]))->toMatchArray(['title' => 'Cambiar solo el hook de C0146 POSP', 'why' => null]);
    });

    it('de un creativo sin nombre: «del ganador»', function () use ($order) {
        expect($order(['test' => 'hook', 'iterates' => 'el ganador'])['title'])->toBe('Cambiar solo el hook del ganador');
    });
});

describe('La orden de algo nuevo', function () use ($new) {
    it('un concepto, un ángulo o para quien no conoce el problema', function () use ($new) {
        expect($new(['test_idea' => 'Si el dolor de espalda vende más. Vale 40 dólares.']))
            ->toMatchArray(['title' => 'Una idea nueva del ángulo Posparto', 'why' => 'Si el dolor de espalda vende más.', 'part' => 'new'])
            ->and($new([])['why'])->toBeNull()
            ->and($new(['kind' => 'new_angle']))->toMatchArray(['title' => 'Probar el ángulo Posparto', 'why' => 'Todavía no lo probamos en este producto.'])
            ->and($new(['kind' => 'top_funnel'])['title'])->toBe('Para gente que todavía no conoce el problema (ángulo Posparto)');
    });

    it('sin ángulo, dice que lo elige el editor', function () use ($new) {
        expect($new(['angle' => null]))->toMatchArray(['title' => 'Una idea nueva', 'why' => 'El ángulo lo eliges tú con la ficha del producto.']);
    });

    it('con una referencia no es una variación, aunque la pieza diga «hook» (regla 27)', function () use ($new) {
        expect($new(['test' => 'hook'])['title'])->toBe('Una idea nueva del ángulo Posparto');
    });

    it('un batch ya hecho que se cargó no tiene orden', function () use ($new) {
        expect($new(['imported' => true, 'rules' => false]))->toBeNull();
    });

    it('una variación que no dice de qué creativo', function () use ($new) {
        expect($new(['kind' => 'iteration', 'rules' => false])['title'])->toBe('Una variación del ángulo Posparto')
            ->and($new(['kind' => 'iteration', 'rules' => false, 'angle' => null])['title'])->toBe('Una variación');
    });
});

it('todo lo que puede probar una pieza tiene su orden, con su parte y sin huecos', function () use ($order, $new) {
    foreach (array_keys(PieceRules::TESTS) as $test) {
        $o = in_array($test, ['new_concept', 'new_angle', 'top_funnel'], true)
            ? $new(['kind' => $test, 'test' => $test, 'test_idea' => 'Si vende más.']) : $order(['test' => $test, 'asked_style' => $test === 'format' ? 'ugc' : null]);
        expect($o['title'])->not->toContain('  ')->not->toEndWith(' ')
            ->and($o['why'])->not->toBeNull("{$test} no tiene su porqué")
            ->and($o['part'])->toBeIn(array_keys(PieceOrder::PARTS))
            ->and($o['part_label'])->toBe(PieceOrder::PARTS[$o['part']]);
    }
});

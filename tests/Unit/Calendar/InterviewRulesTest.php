<?php

use App\Services\Calendar\Interview\InterviewRules;

// 24/12/2026: las reglas de «Tu entrevista de la mañana» que no dependen de la IA.

function entrevistaRegla(array $over = []): array
{
    return $over + ['id' => 'n1', 'title' => 'Cambiar el logo', 'minutes' => 30, 'fixed' => false, 'once' => true, 'late' => false, 'pay' => false, 'waiting' => false,
        'stage' => 'normal', 'start' => null, 'earliest' => null, 'group' => 'debe', 'top' => false, 'venezuela' => false];
}

it('separa lo escrito sin partir nombres ni números', function () {
    $titles = fn (string $s) => array_column(InterviewRules::split($s), 'title');
    expect($titles("- montar el producto\n2) hablar con Juan y María\n\n• revisar 3,5 kilos"))->toBe(['Montar el producto', 'Hablar con Juan y María', 'Revisar 3,5 kilos'])
        ->and($titles('cambiar el logo, Cambiar el LOGO., ok'))->toBe(['Cambiar el logo'])
        ->and($titles('   '))->toBe([])
        ->and(InterviewRules::split(implode("\n", array_map(fn ($n) => "Tarea número {$n}", range(1, 40)))))->toHaveCount(40); // el tope de 15 lo pone la entrevista, y avisa
});

it('sabe qué suele esperar a alguien de Venezuela', function (string $title, bool $waits) {
    expect(InterviewRules::needsVenezuela($title))->toBe($waits);
})->with([['Hablar con el editor', true], ['Revisar la agencia de Valencia', true], ['Llamar a María', true], ['Mejorar el formulario', false], ['Ordenar las fotos', false]]);

it('pregunta como mucho dos cosas, primero cuánto toma lo más importante', function () {
    $new = [['id' => 'n1', 'minutes' => 20, 'doubt' => 'persona'], ['id' => 'n2', 'minutes' => 90, 'doubt' => 'tiempo'], ['id' => 'n3', 'minutes' => 60, 'doubt' => 'tiempo']];
    expect(InterviewRules::questions($new, 'n2'))->toBe([['id' => 'n2', 'kind' => 'tiempo'], ['id' => 'n3', 'kind' => 'tiempo']])
        ->and(InterviewRules::questions($new, 'note:5|2026-11-09'))->toBe([['id' => 'n2', 'kind' => 'tiempo'], ['id' => 'n3', 'kind' => 'tiempo']])
        ->and(InterviewRules::questions([['id' => 'n1', 'minutes' => 20, 'doubt' => null]], 'otra'))->toBe([]);
});

it('solo propone para otro día lo suyo que no suma, sin hora, sin dinero y sin atraso', function (array $over, string $when) {
    expect(InterviewRules::when(entrevistaRegla(['group' => 'no'] + $over)))->toBe($when);
})->with([[[], 'other'], [['title' => 'Cobrarle a Pedro'], 'today'], [['start' => 600], 'today'], [['late' => true], 'today'], [['top' => true], 'today'], [['once' => false], 'today'], [['fixed' => true], 'today']]);

it('ordena: pago atrasado, urgente, lo elegido, lo que espera, lo que suma y lo demás', function () {
    $list = [entrevistaRegla(['id' => 'baja', 'stage' => 'baja']), entrevistaRegla(['id' => 'normal']), entrevistaRegla(['id' => 'alta', 'stage' => 'alta']), entrevistaRegla(['id' => 'suma', 'group' => 'suma']),
        entrevistaRegla(['id' => 'espera', 'waiting' => true]), entrevistaRegla(['id' => 'top', 'top' => true]), entrevistaRegla(['id' => 'urgente', 'stage' => 'urgent']), entrevistaRegla(['id' => 'pago', 'pay' => true, 'late' => true, 'stage' => 'urgent'])];
    expect(array_column(InterviewRules::ordered($list), 'id'))->toBe(['pago', 'urgente', 'top', 'espera', 'suma', 'alta', 'normal', 'baja']);
});

it('llena la mañana con lo que puede hacer solo mientras abren en Venezuela', function () {
    $hours = InterviewRules::hours([entrevistaRegla(['id' => 'editor', 'top' => true, 'venezuela' => true]), entrevistaRegla(['id' => 'formulario', 'minutes' => 90])], 540, 720);
    expect($hours)->toBe(['editor' => 720, 'formulario' => 540]);
});

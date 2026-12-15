<?php

use App\Services\Attention\ConversationText;
use App\Services\Clients\ClientTemplates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ManualSetup.php';

// El «Manual de atención» (proyecto 4, etapa A): el texto de una conversación que lee la IA. Quién habla en cada línea, lo
// automático como «[plantilla: nombre]», las notas de voz y las fotos por su nombre, nada personal a la vista, y nunca lo
// privado de «¿Te lo entregaron?» (.229) ni «Antes de recibir». Base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    mdaBase();
});

afterEach(fn () => Carbon::setTestNow());

$build = fn (int $order, array $sellers = [10 => 'A']) => app(ConversationText::class)->build($order, $sellers);

it('cada línea dice quién habla; lo automático, la nota de voz y la foto van por su nombre; al final, cómo terminó', function () use ($build) {
    mdaConversacion(801, 10, 1, 'Entregado', 1, [
        ['c', '¿Cuánto cuesta? ¿Llega hoy?', 0],
        ['auto', 'Hola {{1}}, tu pedido…', 2, ['template_name' => 'confirmacion_pedido_comprimax']],
        ['auto', 'Plantilla: no_respondio_confirmacion_1', 3],
        ['auto', 'Tu pedido está en camino', 4],
        ['v', 'Hola, te llega hoy y lo pagas al recibir', 10],
        ['c', '', 12, ['media' => json_encode(['type' => 'audio', 'link' => 'https://x/a.ogg'])]],
        ['c', 'esta es mi casa', 13, ['media' => json_encode(['type' => 'image', 'link' => 'https://x/f.jpg'])]],
        ['c', 'Sí, confirmar pedido', 20],
        ['sys', 'Orden Entregado', 180],
    ]);
    $text = $build(801)['text'];

    expect($text)->toBe(implode("\n", [
        'Cliente: ¿Cuánto cuesta? ¿Llega hoy?',
        '[plantilla: confirmacion_pedido_comprimax]',
        '[plantilla: no_respondio_confirmacion_1]',
        '[mensaje automático]',
        'Vendedora A: Hola, te llega hoy y lo pagas al recibir',
        'Cliente: [nota de voz]',
        'Cliente: [foto] esta es mi casa',
        'Cliente: Sí, confirmar pedido',
        'Sistema: Orden Entregado',
        'Cómo recibe: a domicilio, paga al recibir (lo dice el sistema)',
        'Terminó: Entregado (lo dice el sistema)',
    ]));
});

it('ningún teléfono, correo, nombre ni dirección del cliente queda a la vista, ni el de la vendedora ni el del motorizado', function () use ($build) {
    mdaConversacion(802, 11, 1, 'Entregado', 1, [
        ['c', 'Hola, soy Carla Pérez, mi otro número es 0412-555.66.77 y mi correo carla.p@gmail.com', 0],
        ['v', 'Hola Carla, soy Andrea Salas. Te lo lleva Pedro Gómez a Av. Libertador 45, edificio Lido', 10],
        ['c', '📍 Ubicación: https://www.google.com/maps?q=10.4806,-66.9036', 15],
        ['v', 'Mira la página: https://nuviora.shop/products/comprimax', 16],
    ], [], ['rider_name' => 'Pedro Gómez']);
    $text = mb_strtolower($build(802, [11 => 'B'])['text']);

    // «Lido» (4 letras) queda: de la dirección se tapan las palabras de 5 letras o más (la regla de la .228)
    foreach (['carla', 'pérez', '0412', 'gmail', 'andrea', 'salas', 'pedro', 'gómez', 'libertador', '10.4806', 'nuviora.shop'] as $dato) {
        expect($text)->not->toContain($dato);
    }
    expect($text)->toContain('vendedora b: hola [nombre], soy [vendedora b]')->toContain('[motorizado]')->toContain('[dirección]')
        ->toContain('[teléfono]')->toContain('[correo]')->toContain('[ubicación]')->toContain('[enlace]');
});

it('la encomienda: quien la recibe (su nombre completo) y su cédula se tapan, y dice cómo recibe', function () use ($build) {
    mdaConversacion(808, 10, 1, 'Entregado', 1, [
        ['c', 'Mándalo por MRW Chacao. Lo retira mi hermano Luis Alberto Mora, C.I. 6543210, 0412-9876543', 0],
        ['v', 'Listo, a nombre de Luis Alberto Mora, cédula 6.543.210. ¿Y la tuya? Necesito la de Carla Andreina Pérez Rodríguez', 10],
        ['c', 'V-9876543', 12],
    ], [], ['courier_shipment' => true, 'courier_recipient_name' => 'Luis Alberto Mora', 'courier_recipient_id_number' => 'V-6543210',
        'courier_recipient_phone' => '04129876543', 'prepaid_at' => now()->subDay()]);
    $text = $build(808)['text'];

    foreach (['Luis', 'Alberto', 'Mora', '6543210', '6.543.210', '9876543', 'Andreina', 'Rodríguez', 'Carla', 'Pérez'] as $dato) {
        expect($text)->not->toContain($dato);
    }
    expect($text)->toContain('Lo retira mi hermano [nombre], C.I. [cédula], [teléfono]')
        ->toContain('Cliente: [cédula]')
        ->toContain('Cómo recibe: por encomienda, ya pagó (lo dice el sistema)');
});

it('lo privado de «¿Te lo entregaron?» (.229) no aparece', function () use ($build) {
    (require database_path('migrations/2026_12_15_070853_create_delivery_checks_and_pay_notices.php'))->up();
    $at = now()->subDay();
    mdaConversacion(803, 10, 1, 'Cancelado', 1, [
        ['c', '¿Cuánto cuesta?', 0],
        ['v', 'Hoy lo tienes, ¿te lo confirmo?', 5],
        ['auto', 'Hola, ¿te lo entregaron?', 100, ['template_name' => ClientTemplates::QUESTION]],
        ['c', 'No me lo entregaron, el motorizado me pidió que dijera eso', 110],
        ['auto', 'Gracias por avisarnos', 115, ['template_name' => ClientTemplates::THANKS]],
    ]);
    DB::table('delivery_checks')->insert(['order_id' => 803, 'trigger' => 'Cancelado', 'status' => 'sent', 'phone' => '+584141112233',
        'sent_at' => $at->copy()->addMinutes(100), 'created_at' => $at, 'updated_at' => $at]);
    $text = $build(803)['text'];

    expect($text)->toContain('Cliente: ¿Cuánto cuesta?')->toContain('Vendedora A: Hoy lo tienes')
        ->not->toContain('entregaron')->not->toContain('motorizado me pidió')->not->toContain('Gracias por avisarnos')
        ->not->toContain(ClientTemplates::QUESTION);
});

it('«Antes de recibir»: desde la plantilla, nada más entra', function () use ($build) {
    mdaConversacion(804, 10, 1, 'Entregado', 1, [
        ['c', '¿Cuánto cuesta?', 0],
        ['v', 'Te llega hoy', 5],
        ['auto', 'Antes de recibir…', 60, ['template_name' => ClientTemplates::PAY]],
        ['c', 'El motorizado me pide que le pague a otra cuenta', 70],
        ['v', 'No le pagues a otra cuenta', 75],
    ]);
    $text = $build(804)['text'];

    expect($text)->toContain('Te llega hoy')->not->toContain('otra cuenta')->not->toContain(ClientTemplates::PAY);
});

it('se corta en 6.000 letras: lo último (donde se cierra la venta) se queda', function () use ($build) {
    $messages = [['c', 'Primera pregunta del cliente, la más vieja', 0]];
    foreach (range(1, 80) as $i) {
        $messages[] = [$i % 2 ? 'v' : 'c', "Mensaje número {$i}: " . str_repeat('bla ', 25), $i];
    }
    $messages[] = ['v', 'Listo, tu pedido va hoy (lo último)', 150];
    mdaConversacion(805, 10, 1, 'Entregado', 1, $messages);
    $text = $build(805)['text'];

    expect(mb_strlen($text))->toBeLessThanOrEqual(ConversationText::MAX + 100)
        ->and($text)->toStartWith('[…]')->toContain('tu pedido va hoy (lo último)')->toEndWith('Terminó: Entregado (lo dice el sistema)')
        ->not->toContain('la más vieja');
});

it('sin una línea del cliente y una de la vendedora no hay nada que leer', function () use ($build) {
    mdaConversacion(806, 10, 1, 'Entregado', 1, [['c', 'hola', 0], ['auto', null, 2, ['template_name' => 'confirmacion_pedido']]]);
    mdaConversacion(807, 10, 1, 'Entregado', 1, [['v', 'hola', 0]]);

    expect($build(806))->toBeNull()->and($build(807))->toBeNull()->and($build(999))->toBeNull();
});

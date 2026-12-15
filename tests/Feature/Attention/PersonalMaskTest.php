<?php

use App\Services\Ai\PersonalMask;

// El tapado común (App\Services\Ai\PersonalMask): nació en el vigilante de la `.228` y se mudó sin cambiar nada para que lo
// use también el «Manual de atención». Los casos del vigilante dan lo mismo (AlarmasDeRoboTest lo cuida con la IA de
// mentira); aquí, la pieza sola, más lo nuevo del manual: el nombre de cada vendedora con su letra y los enlaces.

it('los casos de la .228: las palabras que prueban la entrega nunca se tapan, y las partículas tampoco', function () {
    $mask = PersonalMask::for('Ana', 'Del Valle', ['Calle 5, recibe el vigilante después de las 5', null], [['Llegó Gracias Recibí', '[motorizado]']]);

    expect($mask('Ya me llegó el paquete del motorizado, gracias. Lo recibí'))->toBe('Ya me llegó el paquete del motorizado, gracias. Lo recibí')
        ->and($mask('Ya lo recibió el vigilante del edificio, después le pago. Saludos, Ana del Valle'))
        ->toBe('Ya lo recibió el vigilante del edificio, después le pago. Saludos, [nombre]');
});

it('los casos de la .228: sin importar los acentos, y la ubicación de WhatsApp entera', function () {
    $mask = PersonalMask::for('Carla', 'Pérez', ['Av. Libertador 45', null], [['José Ruiz', '[motorizado]']]);

    expect($mask('soy carla perez, jose ruiz me lo dejó'))->toBe('soy [nombre], [motorizado] me lo dejó')
        ->and($mask("📍 Ubicación: https://www.google.com/maps?q=10.4806,-66.9036\nDir: Calle Real de Sabana Grande"))->toBe('[ubicación]')
        ->and($mask('Vivo en av. libertador 45, por PEREZ'))->toBe('Vivo en [dirección], por [nombre]');
});

it('el manual: cada vendedora sale con su letra, junto al motorizado y al cliente', function () {
    $mask = PersonalMask::for('Carla', 'Pérez', ['Av. Libertador 45'], [['Pedro Gómez', '[motorizado]'], ['Lucía Mendoza', '[vendedora A]'], ['Andrea Salas', '[vendedora B]']]);
    $text = $mask('Hola Carla, soy Lucía Mendoza. Mi compañera andrea te escribe mañana y Pedro te lo lleva a Av. Libertador 45');

    expect($text)->toBe('Hola [nombre], soy [vendedora A]. Mi compañera [vendedora B] te escribe mañana y [motorizado] te lo lleva a [dirección]');
});

it('todo junto (apply): teléfonos, correos, la cédula, los enlaces y la ubicación', function () {
    $mask = PersonalMask::for('Carla', 'Pérez', [], []);
    $text = PersonalMask::apply('Soy Carla, mi número es 0414-123.45.67, cédula V-12.345.678, carla.perez@gmail.com. '
        . 'Vi esto: https://nuviora.shop/products/comprimax?ref=7789 y www.otra-tienda.com/oferta, y estoy aquí https://maps.app.goo.gl/AbC123', $mask);

    expect($text)->toContain('Soy [nombre]')->toContain('[teléfono]')->toContain('[correo]')->toContain('[enlace]')->toContain('[ubicación]');
    foreach (['carla', '0414', '12.345.678', 'gmail', 'nuviora.shop', '7789', 'otra-tienda', 'AbC123'] as $dato) {
        expect(mb_strtolower($text))->not->toContain(mb_strtolower($dato));
    }
});

it('sin datos que tapar, el texto queda igual (y una palabra de todos los días nunca se tapa)', function () {
    $mask = PersonalMask::for(null, null, [null, null], [[null, '[motorizado]'], ['', '[vendedora A]']]);

    expect(PersonalMask::apply('¿Cuánto cuesta? ¿Llega hoy a la casa?', $mask))->toBe('¿Cuánto cuesta? ¿Llega hoy a la casa?');
    expect(PersonalMask::for('Bien', 'Gracias', [], [])('Bien, gracias'))->toBe('Bien, gracias');
});

it('la cédula de 6 a 8 cifras, con o sin V y con o sin puntos, sale como [cédula]', function () {
    $mask = PersonalMask::for('Carla', 'Pérez', [], []);
    $cases = [
        'Cédula: 7654321' => 'Cédula: [cédula]',
        'Mi cédula es V-7654321' => 'Mi cédula es [cédula]',
        'C.I. 6543210 para la encomienda' => 'C.I. [cédula] para la encomienda',
        'v12345678' => '[cédula]',
        'E-81.234.567' => '[cédula]',
        'RIF J-12345678-9' => 'RIF [cédula]',
        'cedula 765432' => 'cedula [cédula]',
        'Mi número 0414-1234567 y cédula 9876543' => 'Mi número [teléfono] y cédula [cédula]',
        'pago móvil 0102 V7654321 04141234567' => 'pago móvil 0102 [cédula] [teléfono]',
    ];
    foreach ($cases as $text => $masked) {
        expect(PersonalMask::apply($text, $mask))->toBe($masked);
    }
});

it('no es cédula: un teléfono, un monto en Bs, un porcentaje, el número del pedido ni una ubicación', function () {
    $mask = PersonalMask::for('Carla', 'Pérez', [], []);
    $cases = [
        '+58 414 1234567' => '[teléfono]',                          // lo tapa el teléfono, entero
        'Bs. 450.000 o Bs 450000' => 'Bs. 450.000 o Bs 450000',
        '450.000 Bs' => '450.000 Bs',
        'el 1234567 %' => 'el 1234567 %',
        'Pedido #100234' => 'Pedido #100234',
        'estoy en 10.4806, -66.9036' => 'estoy en [ubicación]',
        'Total: 12500 Bs, a las 10:30 del 18/12/2026' => 'Total: 12500 Bs, a las 10:30 del 18/12/2026',
    ];
    foreach ($cases as $text => $masked) {
        expect(PersonalMask::apply($text, $mask))->toBe($masked);
    }
});

it('el segundo nombre y el segundo apellido que el sistema no tiene, si van con mayúscula pegados al nombre, también se tapan', function () {
    $mask = PersonalMask::for('Carla', 'Pérez', [], [['Lucía Mendoza', '[vendedora A]']]);

    expect(PersonalMask::apply('Para la encomienda: Carla Andreina Pérez Rodríguez, V-9876543', $mask))
        ->toBe('Para la encomienda: [nombre] [nombre] [nombre] [nombre], [cédula]')
        ->and(PersonalMask::apply('Carla Andreina Josefina Pérez', $mask))->toBe('[nombre] [nombre] [nombre] [nombre]')
        ->and(PersonalMask::apply('Hola Carla Del Valle Pérez', $mask))->toBe('Hola [nombre] Del [nombre] [nombre]')
        // las de todos los días, pegadas al nombre, quedan
        ->and(PersonalMask::apply('Hola Carla Buenas tardes', $mask))->toBe('Hola [nombre] Buenas tardes')
        ->and(PersonalMask::apply('Querida Carla Pérez Soy Lucía', $mask))->toBe('Querida [nombre] Soy [vendedora A]')
        ->and(PersonalMask::apply('Gracias Carla Listo, confirmado', $mask))->toBe('Gracias [nombre] Listo, confirmado');
});

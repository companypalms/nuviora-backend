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

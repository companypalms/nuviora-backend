<?php

use App\Services\Storefront\StoreWatchRules;

// tienda-11 (dueño, 14/12/2026): el vigilante de las landings y el aviso antes de que venza el dominio, en PHP puro.
// Diciembre de 2026: lunes 14, sábado 19, domingo 20. Enero de 2027: miércoles 13.

describe('Qué dirección se abre', function () {
    it('la de Meta, con «www.» y el puerto, sin los parámetros salvo «view»', function () {
        expect(StoreWatchRules::fetchUrl('https://www.nuviora.shop/products/comprimax?utm_source=fb&fbclid=x&view=b'))
            ->toBe('https://www.nuviora.shop/products/comprimax?view=b')
            ->and(StoreWatchRules::fetchUrl('http://127.0.0.1:8090/landing.html?utm_campaign=1'))->toBe('http://127.0.0.1:8090/landing.html')
            ->and(StoreWatchRules::fetchUrl('nuviora.shop/products/x'))->toBe('https://nuviora.shop/products/x')
            ->and(StoreWatchRules::fetchUrl(''))->toBeNull()
            ->and(StoreWatchRules::fetchUrl('ftp://nuviora.shop/x'))->toBeNull();
    });
});

describe('Cuándo se da por caída', function () {
    it('en la segunda vuelta seguida sin abrir: el primer fallo todavía no avisa', function () {
        $now = new DateTimeImmutable('2026-12-14 09:50:00');
        expect(StoreWatchRules::confirmsDown('up', null, $now))->toBeFalse()
            ->and(StoreWatchRules::confirmsDown('off', new DateTimeImmutable('2026-12-14 09:40:00'), $now))->toBeFalse()
            ->and(StoreWatchRules::confirmsDown('failing', new DateTimeImmutable('2026-12-14 09:40:00'), $now))->toBeTrue()
            // con un 429 en el medio (tres vueltas) todavía confirma
            ->and(StoreWatchRules::confirmsDown('failing', new DateTimeImmutable('2026-12-14 09:20:00'), $now))->toBeTrue();
    });

    it('un primer fallo de hace más de 30 minutos (el vigilante no corrió) no confirma: se cuenta otra vez', function () {
        $now = new DateTimeImmutable('2026-12-14 09:50:00');
        expect(StoreWatchRules::confirmsDown('failing', new DateTimeImmutable('2026-12-14 09:19:00'), $now))->toBeFalse()
            ->and(StoreWatchRules::confirmsDown('failing', null, $now))->toBeFalse()
            ->and(StoreWatchRules::confirmsDown('failing', $now, $now))->toBeFalse();
    });
});

describe('Cuándo una landing abre', function () {
    it('abre: 200 con Shopify en la página', function () {
        expect(StoreWatchRules::verdict(200, '<script src="https://cdn.shopify.com/s/x.js">', '/products/comprimax', null))
            ->toBe(['ok' => true, 'kind' => 'ok', 'reason' => null]);
    });

    it('no abre: dice por qué en palabras simples', function () {
        $reason = fn (...$a) => StoreWatchRules::verdict(...$a)['reason'];
        expect($reason(200, '<html>Este dominio está a la venta</html>', '/', null))->toBe('Abre una página que no es tu tienda (puede ser la del dominio vencido).')
            ->and($reason(404, 'cdn.shopify.com', '/products/x', null))->toBe('La página no existe (error 404): ¿se borró el producto o cambió su dirección?')
            ->and($reason(503, '', null, null))->toBe('Respondió con error 503.')
            ->and($reason(200, 'Shopify', '/password', null))->toBe('La tienda está cerrada con contraseña.')
            ->and($reason(null, '', null, 'timeout'))->toBe('Tardó más de 15 segundos en responder.')
            ->and($reason(null, '', null, 'connect'))->toBe('No se pudo conectar con la página (el dominio o el servidor no responden).');
        expect(StoreWatchRules::verdict(null, '', null, 'connect')['kind'])->toBe('connect')
            ->and(StoreWatchRules::verdict(null, '', null, 'timeout')['kind'])->toBe('timeout');
    });

    it('un 429 (Shopify frena las visitas seguidas) no dice que no abra: no se pudo revisar', function () {
        expect(StoreWatchRules::verdict(429, '', null, null)['ok'])->toBeNull();
    });
});

describe('El filtro contra robots de Shopify (dueño, 23/12/2026)', function () {
    it('no es que abra ni que no abra: no se pudo revisar; sin su cabecera, un 403 sigue siendo un error', function () {
        $filtro = ['ok' => null, 'kind' => 'blocked', 'reason' => 'No se pudo revisar: Shopify frenó la revisión automática.'];
        expect(StoreWatchRules::verdict(403, '<title>Verifying your connection...</title>', '/products/x', null, 'challenge'))->toBe($filtro)
            ->and(StoreWatchRules::verdict(429, '', '/products/x', null, 'Challenge'))->toBe($filtro)
            ->and(StoreWatchRules::verdict(403, '', '/products/x', null, '')['reason'])->toBe('Respondió con error 403.')
            ->and(StoreWatchRules::verdict(200, 'shopify', '/products/x', null, '')['ok'])->toBeTrue();
    });

    it('el aviso tranquilo: una, algunas o todas', function () {
        expect(StoreWatchRules::blindBell(['Comprimax'], 3, 'las 9:20', 'Portugal'))
            ->toStartWith('El sistema no puede revisar la landing de Comprimax desde las 9:20 (hora de Portugal):')
            ->toContain('No quiere decir que esté caída')
            ->and(StoreWatchRules::blindBell(['Comprimax', 'Comprimax', 'BuniCare'], 5, 'las 9:20', 'Portugal'))
            ->toContain('3 de tus 5 landings (Comprimax (2 landings) y BuniCare)')
            ->and(StoreWatchRules::blindBell(['Comprimax', 'BuniCare'], 2, 'las 9:20', 'Portugal'))->toContain('ninguna de tus 2 landings');
    });
});

describe('El dominio que se compra', function () {
    it('sin «www.» ni subdominios; con las terminaciones de tres pedazos', function () {
        expect(StoreWatchRules::domainOf('www.nuviora.shop'))->toBe('nuviora.shop')
            ->and(StoreWatchRules::domainOf('tienda.nuviora.shop'))->toBe('nuviora.shop')
            ->and(StoreWatchRules::domainOf('shop.ejemplo.com.ve'))->toBe('ejemplo.com.ve')
            ->and(StoreWatchRules::domainOf('ejemplo.com.ve'))->toBe('ejemplo.com.ve');
    });

    it('los de Shopify, una IP o localhost no se miran', function () {
        expect(StoreWatchRules::domainOf('mi-tienda.myshopify.com'))->toBeNull()
            ->and(StoreWatchRules::domainOf('127.0.0.1'))->toBeNull()
            ->and(StoreWatchRules::domainOf('localhost'))->toBeNull();
    });

    it('el servidor RDAP sale de la lista de IANA; .com.ve no tiene', function () {
        $iana = ['services' => [[['shop', 'store'], ['https://rdap.registro.test/rdap/']], [['com'], ['http://rdap.com.test', 'https://rdap.com.test/v1']]]];
        expect(StoreWatchRules::rdapBase($iana, 'nuviora.shop'))->toBe('https://rdap.registro.test/rdap/')
            ->and(StoreWatchRules::rdapBase($iana, 'ejemplo.com'))->toBe('https://rdap.com.test/v1/')
            ->and(StoreWatchRules::rdapBase($iana, 'tienda.com.ve'))->toBeNull();
        expect(StoreWatchRules::expirationOf(['events' => [['eventAction' => 'registration', 'eventDate' => '2025-12-05T00:00:00Z'],
            ['eventAction' => 'expiration', 'eventDate' => '2027-01-13T23:59:59Z']]]))->toBe('2027-01-13T23:59:59Z')
            ->and(StoreWatchRules::expirationOf(['events' => []]))->toBeNull();
    });
});

describe('Cuándo avisa del vencimiento', function () {
    it('30, 7 y 1 día antes; el aviso que cae domingo sale el sábado; uno perdido sale después', function () {
        expect(StoreWatchRules::stage(30, false))->toBe(30)
            ->and(StoreWatchRules::stage(31, true))->toBe(30)
            ->and(StoreWatchRules::stage(31, false))->toBeNull()
            ->and(StoreWatchRules::stage(20, false))->toBe(30)
            ->and(StoreWatchRules::stage(7, false))->toBe(7)
            ->and(StoreWatchRules::stage(8, true))->toBe(7)
            ->and(StoreWatchRules::stage(1, false))->toBe(1)
            ->and(StoreWatchRules::stage(2, true))->toBe(1)
            ->and(StoreWatchRules::stage(0, false))->toBe(1)
            ->and(StoreWatchRules::stage(0, true))->toBe(1)
            ->and(StoreWatchRules::stage(-1, false))->toBeNull()
            ->and(StoreWatchRules::stage(45, false))->toBeNull();
    });
});

describe('Los textos', function () {
    it('la campanita de una o varias landings que no abren, en «Tu hora»', function () {
        expect(StoreWatchRules::downBell([['product' => 'Comprimax', 'reason' => 'Respondió con error 503.']], '9:40', 'Venezuela'))
            ->toBe('La landing de Comprimax no abre desde las 9:40 (hora de Venezuela): Respondió con error 503. Sus anuncios siguen gastando: revisa la tienda.');
        expect(StoreWatchRules::downBell([['product' => 'Comprimax', 'reason' => 'x'], ['product' => 'BuniCare', 'reason' => 'y'], ['product' => 'DrainBlast', 'reason' => 'z']], '9:40', 'Venezuela'))
            ->toBe('No abren 3 landings desde las 9:40 (hora de Venezuela). Comprimax: x BuniCare: y DrainBlast: z Sus anuncios siguen gastando: revisa la tienda.');
        expect(StoreWatchRules::downBell([['product' => 'Comprimax', 'reason' => 'x.'], ['product' => 'BuniCare', 'reason' => 'x.'], ['product' => 'DrainBlast', 'reason' => '']], '9:40', 'Venezuela'))
            ->toContain('Comprimax y BuniCare: x. DrainBlast: no se supo por qué. Sus');
        expect(StoreWatchRules::downBell([['product' => 'Comprimax', 'reason' => 'x']], '13:40', 'Portugal'))->toContain('desde las 13:40 (hora de Portugal)');
    });

    it('un producto con dos landings sale una sola vez, con cuántas son', function () {
        expect(StoreWatchRules::downBell([['product' => 'Comprimax', 'reason' => 'x.'], ['product' => 'BuniCare', 'reason' => 'x.'], ['product' => 'Comprimax', 'reason' => 'x.']], '9:40', 'Venezuela', 3))
            ->toContain('Comprimax (2 landings) y BuniCare: x. Cuando');
    });

    it('todas a la vez, solo si son más de una; y lo técnico de la página', function () {
        expect(StoreWatchRules::together(1, 1))->toBeFalse()->and(StoreWatchRules::together(2, 3))->toBeFalse()->and(StoreWatchRules::together(3, 3))->toBeTrue();
        expect(StoreWatchRules::detail(403, "<title>Access\n denied</title>", 'https://a.shop/p', 'https://a.shop/p'))->toBe('HTTP 403 · «Access denied»')
            ->and(StoreWatchRules::detail(200, '', 'https://a.shop/p', 'https://b.com/venta?x=1'))->toBe('HTTP 200 · llegó a https://b.com/venta');
    });

    it('la campanita del dominio', function () {
        expect(StoreWatchRules::domainBell('nuviora.shop', 7, '2027-01-13'))
            ->toBe('Tu dominio nuviora.shop vence en 7 días (el miércoles 13/1). Renuévalo donde lo compraste para que la tienda no se caiga.')
            ->and(StoreWatchRules::domainBell('nuviora.shop', 1, '2027-01-13'))->toStartWith('Tu dominio nuviora.shop vence mañana (el miércoles 13/1).')
            ->and(StoreWatchRules::domainBell('nuviora.shop', 0, '2027-01-13'))->toStartWith('Tu dominio nuviora.shop vence hoy');
    });

    it('cuánto estuvo sin abrir', function () {
        expect(StoreWatchRules::duration(40))->toBe('40 min')
            ->and(StoreWatchRules::duration(80))->toBe('1 h 20 min')
            ->and(StoreWatchRules::duration(60))->toBe('1 h');
    });
});

<?php

use App\Services\StoreChat\LandingText;
use App\Services\StoreChat\StoreChatCost;

// El chat en las landings, paso 1 (dueño, 15/12/2026, pregunta 3, la A: «el sistema la lee una vez al día, sin sus
// precios»): lo que el chat lee de la landing, y lo que cuesta cada respuesta (ia-3, la parte del chat). PHP puro.

describe('Lo que lee de la landing', function () {
    it('quita todo monto (en dólares y en bolívares) y los % de descuento; deja tallas, gramos y días', function () {
        foreach (['$29,99', '29.99$', 'USD 30', '30 USD', '30 dólares', 'Bs 8.394', 'Bs. 8.394,00', '8.394 Bs', '8.394,00 Bs.', 'Bs.S 8.394', '50% OFF',
            '-50 %', '20 % de descuento', 'US$ 15', '15 €', 'REF 12', '8.394 bolívares'] as $amount) {
            expect(LandingText::withoutAmounts("Precio {$amount} hoy"))->toBe('Precio hoy', $amount);
        }
        expect(LandingText::withoutAmounts('Talla 42, frasco de 500 g, resultados en 7 días, 2 unidades'))
            ->toBe('Talla 42, frasco de 500 g, resultados en 7 días, 2 unidades');
    });

    it('saca scripts, estilos, menú, pie, formularios y botones; una línea por bloque, sin repetidas ni montos', function () {
        $html = '<!doctype html><html><head><title>Solo Brillo</title><style>.x{color:red}</style><script>var precio = 29.99;</script></head><body>'
            . '<div id="shopify-section-sections--1__header" class="shopify-section shopify-section-group-header-group"><a href="/">Inicio</a> <a href="/c">Catálogo</a></div>'
            . '<nav>Menú principal</nav><header>Envío gratis hoy</header>'
            . '<main><h1>Solo Brillo®</h1><p>Quita el sarro en <b>minutos</b>.</p><p>Antes <span>$39,99</span> ahora <span>Bs 8.394</span></p>'
            . '<div class="price"><span>8.394</span></div><div>Bs</div>'
            . '<ul><li>Frasco de 500 g</li><li>Frasco de 500 g</li></ul><p>¿Cómo se usa? Aplica y frota.</p>'
            . '<form action="/cart/add"><select><option>Talla S - $29,99</option></select><button>Agregar al carrito</button></form>'
            . '<p>Escríbenos al 0414-123-4567 o a hola@tienda.com</p><div id="nuviora-pedido"></div></main>'
            . '<footer>© 2026 Tienda · Política de privacidad</footer><svg><text>icono</text></svg></body></html>';

        expect(LandingText::clean($html))->toBe("Solo Brillo®\nQuita el sarro en minutos.\nAntes ahora\nFrasco de 500 g\n¿Cómo se usa? Aplica y frota.\nEscríbenos al [teléfono] o a [correo]");
    });

    it('corta en 6.000 letras (en un espacio) y una página sin texto da vacío', function () {
        $text = LandingText::clean('<p>' . str_repeat('palabra ', 1500) . '</p>');

        expect(mb_strlen($text))->toBeLessThanOrEqual(LandingText::MAX)->toBeGreaterThan(5900)
            ->and($text)->toEndWith('palabra')
            ->and(LandingText::clean('<html><body><script>x()</script></body></html>'))->toBe('')
            ->and(LandingText::clean(''))->toBe('');
    });

    it('solo lee direcciones de «Direcciones de tu tienda» (con o sin www), sin UTM y con el view de Shopify', function () {
        $origins = ['https://www.nuviora.shop', 'http://127.0.0.1:8090'];

        expect(LandingText::target('https://nuviora.shop/products/solo-brillo?utm_source=fb&fbclid=1&view=b', $origins))
            ->toBe(['key' => 'https://nuviora.shop/products/solo-brillo?view=b', 'fetch' => 'https://www.nuviora.shop/products/solo-brillo?view=b'])
            ->and(LandingText::target('http://127.0.0.1:8090/landing-de-prueba.html', $origins)['fetch'])->toBe('http://127.0.0.1:8090/landing-de-prueba.html')
            ->and(LandingText::target('https://otra-tienda.com/products/x', $origins))->toBeNull()
            ->and(LandingText::target('https://nuviora.shop.evil.com/products/x', $origins))->toBeNull()
            ->and(LandingText::target('http://nuviora.shop/products/x', $origins))->toBeNull()
            ->and(LandingText::target('http://127.0.0.1:9999/x', $origins))->toBeNull()
            ->and(LandingText::target('no es una dirección', $origins))->toBeNull();
    });
});

describe('Lo que cuesta (ia-3)', function () {
    it('tokens → dólares con el precio del modelo; los reutilizados se cobran aparte', function () {
        $prices = ['modelo-x' => ['input' => 0.25, 'cached' => 0.025, 'output' => 2.0, 'date' => '2026-12-15', 'source' => 'prueba']];

        // (3.000 − 2.000) × 0,25 + 2.000 × 0,025 + 400 × 2 = 250 + 50 + 800 = 1.100 / 1.000.000
        expect(StoreChatCost::usd('modelo-x', 3000, 2000, 400, $prices))->toEqualWithDelta(0.0011, 1e-12)
            ->and(StoreChatCost::usd('modelo-x', 3000, null, 400, $prices))->toEqualWithDelta(0.00155, 1e-12)
            // sin precio del reutilizado, el de entrada
            ->and(StoreChatCost::usd('modelo-y', 1000, 500, 0, ['modelo-y' => ['input' => 1.0, 'output' => 4.0]]))->toEqualWithDelta(0.001, 1e-12);
    });

    it('nunca inventa: un modelo sin precio, o sin tokens (las de ejemplo), da vacío', function () {
        expect(StoreChatCost::usd('gpt-6-luna', 3000, 0, 400, []))->toBeNull()
            ->and(StoreChatCost::usd('ejemplo', null, null, null, ['ejemplo' => ['input' => 1, 'output' => 1]]))->toBeNull()
            ->and(StoreChatCost::price('gpt-6-luna', []))->toBeNull()
            ->and(StoreChatCost::price('m', ['m' => ['input' => 'x', 'output' => 1]]))->toBeNull();
    });
});

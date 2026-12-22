<?php

use App\Models\Setting;
use App\Models\User;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\TiendaBase;

// El formulario con estilo «Profesional» (dueño, 22/12/2026: «debe parecer algo de una marca profesional»; FICHA-FORMULARIO-MARCA-
// PROFESIONAL), el servidor: el estilo por producto (y su vuelta atrás) y los textos. La página la prueba marca.test.js. En una base en memoria.

beforeEach(function () {
    TiendaBase::armar();
    Sanctum::actingAs(User::find(1));
});

/** Guarda el diseño de Solo Brillo (producto 7), como el panel. */
function guardarMarca(array $más = [], int $producto = 7)
{
    return test()->putJson("/api/store-form/products/{$producto}/design", $más + ['texts' => [], 'colors' => [], 'font' => null, 'radius' => 10, 'custom_css' => '']);
}

function configMarca(): array
{
    return test()->get('/tienda/productos/7558816?tasa=100')->assertOk()->json();
}

it('de entrada, el de siempre; «Profesional» se guarda en su propia fila y se vuelve atrás', function () {
    expect(configMarca()['style'])->toBe('classic')->and(Setting::get('storefront_styles'))->toBeNull();

    guardarMarca(['style' => 'pro'])->assertOk()->assertJsonPath('product.design.style', 'pro');
    // el formulario lo toma enseguida (sin esperar los 30 segundos)
    expect(configMarca()['style'])->toBe('pro')->and(Setting::where('key', 'storefront_styles')->value('value'))->toBe('{"7":"pro"}');

    guardarMarca(['style' => 'classic'])->assertOk()->assertJsonPath('product.design.style', 'classic');
    expect(configMarca()['style'])->toBe('classic')->and(Setting::where('key', 'storefront_styles')->value('value'))->toBe('{}');
});

it('un panel de antes (sin style) no lo toca; el de un producto no cambia el de otro; uno desconocido no pasa', function () {
    Setting::set('storefront_styles', ['8' => 'pro']);
    guardarMarca(['style' => 'pro'])->assertOk();
    guardarMarca()->assertOk()->assertJsonPath('product.design.style', 'pro');
    guardarMarca(['style' => 'classic'])->assertOk();

    expect(Setting::get('storefront_styles'))->toBe([8 => 'pro']);
    guardarMarca(['style' => 'raro'])->assertStatus(422);
    expect(StorefrontRules::styles(['7' => 'pro', '8' => 'raro', 'x' => 'pro', '0' => 'pro']))->toBe([7 => 'pro'])->and(StorefrontRules::styles('roto'))->toBe([]);
});

it('lo guardado por el código de antes (30 segundos), sin estilo ni textos nuevos: el de siempre, con los textos de entrada', function () {
    configMarca();
    $clave = 'storefront:base:7:' . (Cache::get('storefront:version') ?? 0);
    $vieja = Cache::get($clave);
    expect($vieja)->toBeArray();
    unset($vieja['style'], $vieja['texts']['copy_all'], $vieja['texts']['next_title']);
    Cache::put($clave, $vieja, 30);

    $c = configMarca();
    expect($c['style'])->toBe('classic')->and($c['texts']['copy_all'])->toBe('Copiar todos los datos');
});

it('en «Profesional», los títulos que arma el sistema van sin mayúsculas; los que escribió el dueño, igual', function () {
    expect(StorefrontRules::offerTitle(null, 2, 'Solo Brillo', true))->toBe('Lleva 2 Solo Brillo')
        ->and(StorefrontRules::offerTitle(null, 1, 'SOLO BRILLO'))->toBe('LLEVA 1 SOLO BRILLO')
        ->and(StorefrontRules::offerTitle('MI OFERTA', 1, 'Solo Brillo', true))->toBe('MI OFERTA');

    $antes = collect(configMarca()['offers']);
    guardarMarca(['style' => 'pro']);
    $después = collect(configMarca()['offers']);
    expect($después->map(fn ($o) => [$o['id'], $o['units'], $o['price_bs']])->all())->toBe($antes->map(fn ($o) => [$o['id'], $o['units'], $o['price_bs']])->all());
});

it('los textos de «Profesional» toman el que el dueño ya cambió; el suyo manda; el título no se hereda', function () {
    $t = StorefrontRules::texts(['button' => 'Pedir ya', 'title' => 'PIDE 👇', 'receipt_button' => 'Sube tu foto']);
    expect($t['pro_button'])->toBe('Pedir ya')->and($t['pro_photo'])->toBe('Sube tu foto')->and($t['pro_title'])->toBe('Completa tu pedido')
        ->and($t['pro_continue'])->toBe('Continuar al pago')
        ->and(StorefrontRules::texts(['button' => 'Pedir ya', 'pro_button' => 'Confirmar'])['pro_button'])->toBe('Confirmar')
        ->and(array_diff(StorefrontRules::PRO_FROM, array_keys(StorefrontRules::TEXTS)))->toBe([])
        ->and(array_diff(array_keys(StorefrontRules::PRO_FROM), array_keys(StorefrontRules::TEXTS)))->toBe([]);

    // si quiere el de entrada de «Profesional» aunque cambió el de siempre, también se guarda
    guardarMarca(['texts' => ['button' => 'Pedir ya', 'pro_button' => 'Confirmar mi pedido', 'pro_continue' => 'Continuar al pago']])->assertOk();
    expect(json_decode(DB::table('storefront_designs')->where('product_id', 7)->value('texts'), true))->toBe(['button' => 'Pedir ya', 'pro_button' => 'Confirmar mi pedido'])
        ->and(configMarca()['texts']['pro_button'])->toBe('Confirmar mi pedido');
});

it('los opcionales se pueden dejar vacíos; los demás, vacíos, vuelven al de siempre', function () {
    guardarMarca(['texts' => ['pro_sub' => '', 'pro_support' => null, 'pro_guarantee' => '', 'pro_title' => '', 'copy_all' => '']])->assertOk();
    $t = configMarca()['texts'];

    expect($t['pro_sub'])->toBe('')->and($t['pro_support'])->toBe('')->and($t['pro_guarantee'])->toBe('')
        ->and($t['pro_title'])->toBe('Completa tu pedido')->and($t['copy_all'])->toBe('Copiar todos los datos');

    guardarMarca(['texts' => ['pro_guarantee' => 'Garantía total por 30 días']])->assertOk();
    $t = configMarca()['texts'];
    expect($t['pro_guarantee'])->toBe('Garantía total por 30 días')->and($t['pro_sub'])->toBe(StorefrontRules::TEXTS['pro_sub']);
});

it('los textos nuevos: sin emoji, sin mayúsculas forzadas, sin prometer una garantía y sin nombrar IA', function () {
    $nuevos = array_filter(StorefrontRules::TEXTS, fn ($k) => preg_match('/^(pro_|next_|done_|copy_|pay_total)/', $k), ARRAY_FILTER_USE_KEY);
    expect($nuevos)->not->toBeEmpty()->and(StorefrontRules::TEXTS['pro_guarantee'])->toBe('');
    foreach ($nuevos as $texto) {
        expect(preg_match('/\p{So}|\p{Lu}{4,}|garant|inteligencia|\bIA\b|agotad/u', $texto))->toBe(0, $texto);
    }
});

it('el panel recibe de qué texto sale cada uno y cuáles se pueden vaciar', function () {
    $this->getJson('/api/store-form')->assertOk()->assertJsonPath('text_from.pro_button', 'button')->assertJsonPath('text_optional', StorefrontRules::OPTIONAL_TEXTS);
});

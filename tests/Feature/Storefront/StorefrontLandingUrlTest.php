<?php

use App\Models\StorefrontOrder;
use App\Models\User;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SinTerminarBase;

// La estética (dueño, 22/12/2026): la página que «Copiar los colores de mi landing» trae ya escrita en el panel

beforeEach(function () {
    SinTerminarBase::armar();
    StorefrontCatalog::saveSettings(['product_ids' => [7], 'allowed_origins' => ['https://solobrillo.com']]);
    Http::preventStrayRequests();
    Sanctum::actingAs(User::find(1));
});

function paginaDe($test): ?string
{
    return $test->getJson('/api/store-form')->assertOk()->json('selected.0.landing_url');
}

function pedidoDesde(int $n, ?string $page, ?string $landing = null): void
{
    StorefrontOrder::unguarded(fn () => StorefrontOrder::create(['product_id' => 7, 'units' => 1, 'phone_last10' => '4141234567', 'total_usd' => 33,
        'event_id' => "nuv-web-{$n}", 'page_url' => $page, 'landing_url' => $landing]));
}

it('sin pedidos ni landings, null: el dueño la pega', function () {
    expect(paginaDe($this))->toBeNull();
});

it('la de su último pedido, sin UTM y con su ?view=; nunca una que no es de su tienda', function () {
    pedidoDesde(1, 'https://solobrillo.com/products/vieja');
    pedidoDesde(2, 'https://solobrillo.com/products/brillo?utm_source=fb&view=nueva&fbclid=abc#nvf=ABC123');
    pedidoDesde(3, 'https://otra.com/products/brillo', 'https://otra.com/');

    expect(paginaDe($this))->toBe('https://solobrillo.com/products/brillo?view=nueva');
});

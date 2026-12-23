<?php

use App\Models\User;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\TiendaBase;

// Nunca «Agotado» (dueño, 22/12/2026), el panel: «Formulario de la tienda» guarda el interruptor y «Puede mandar encomiendas», y
// cada producto dice con qué ciudades cuenta «Hoy sale en». Solo Brillo (producto 7) con delivery en Distrito Capital (1, almacén
// 120), Carabobo (2, almacén 121) y Aragua (3, su centro: 130). La ciudad 9 existe y no tiene agencia ni centro.

beforeEach(function () {
    TiendaBase::armar();
    DB::table('cities')->insert(['id' => 9, 'name' => 'Mérida']);
    StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 1]);
    Sanctum::actingAs(User::find(1));
});

function stockPanelNA(int $capital, int $carabobo, int $aragua): void
{
    foreach ([120 => $capital, 121 => $carabobo, 130 => $aragua] as $warehouse => $n) {
        DB::table('inventories')->updateOrInsert(['warehouse_id' => $warehouse, 'product_id' => 7], ['quantity' => $n]);
    }
    Cache::flush();
}

/** Los ajustes, como los tiene la pantalla abierta. */
function ajustesNA($test): array
{
    return $test->getJson('/api/store-form')->assertOk()->json('settings');
}

function hoyNA($test): array
{
    return $test->getJson('/api/store-form')->assertOk()->json('selected.0.stock');
}

describe('nunca «Agotado»: los ajustes', function () {
    it('nace prendido y solo con la ciudad de siempre; se guardan los dos y quedan en la auditoría', function () {
        $s = ajustesNA($this);
        expect($s['never_sold_out'])->toBeTrue()->and($s['courier_city_ids'])->toBe([1]);

        $saved = $this->putJson('/api/store-form/settings', ['never_sold_out' => false, 'courier_city_ids' => [3, 2]] + $s)->assertOk()->json('settings');
        expect($saved['never_sold_out'])->toBeFalse()
            ->and($saved['courier_city_ids'])->toBe([1, 3, 2]) // la de siempre cuenta aunque no venga, y va primero
            ->and(DB::table('inventory_audit_logs')->orderBy('id')->pluck('action')->all())->toBe(['storefront_never_sold_out', 'storefront_courier_cities'])
            ->and(json_decode(DB::table('inventory_audit_logs')->orderByDesc('id')->value('after'), true))->toBe(['courier_city_ids' => [1, 3, 2]]);

        // guardar lo mismo no anota nada
        $this->putJson('/api/store-form/settings', $saved)->assertOk();
        expect(DB::table('inventory_audit_logs')->count())->toBe(2);
    });

    it('un panel viejo, que no manda las dos claves, no las borra', function () {
        StorefrontCatalog::saveSettings(['never_sold_out' => false, 'courier_city_ids' => [2]]);
        $old = array_diff_key(ajustesNA($this), ['never_sold_out' => 1, 'courier_city_ids' => 1]);

        $saved = $this->putJson('/api/store-form/settings', ['express_usd' => 3] + $old)->assertOk()->json('settings');
        expect($saved['express_usd'])->toEqual(3)->and($saved['never_sold_out'])->toBeFalse()->and($saved['courier_city_ids'])->toBe([1, 2])
            ->and(DB::table('inventory_audit_logs')->count())->toBe(0);
    });

    it('desmarcar todas deja la de siempre', function () {
        StorefrontCatalog::saveSettings(['courier_city_ids' => [2, 3]]);
        $saved = $this->putJson('/api/store-form/settings', ['courier_city_ids' => []] + ajustesNA($this))->assertOk()->json('settings');
        expect($saved['courier_city_ids'])->toBe([1]);
    });

    it('una ciudad sin agencia ni centro, que no existe o mal escrita no se guarda; y no se guarda nada más', function () {
        $s = ajustesNA($this);
        $this->putJson('/api/store-form/settings', ['courier_city_ids' => [1, 2, 9], 'never_sold_out' => false] + $s)->assertStatus(422)
            ->assertJsonPath('message', '«Mérida» no puede mandar encomiendas: tiene que ser una ciudad con agencia o centro logístico.');
        $this->putJson('/api/store-form/settings', ['courier_city_ids' => [1, 77]] + $s)->assertStatus(422)
            ->assertJsonPath('message', 'Una de las ciudades de «Puede mandar encomiendas» ya no está en el sistema. Recarga la página y vuelve a marcarlas.');
        $this->putJson('/api/store-form/settings', ['never_sold_out' => 'quizás'] + $s)->assertStatus(422);
        expect(ajustesNA($this))->toBe($s);
    });

    it('una marcada que se quedó sin agencia no frena el guardado, se ve aparte y se puede desmarcar', function () {
        StorefrontCatalog::saveSettings(['courier_city_ids' => [2]]);
        DB::table('city_agency')->where('city_id', 2)->update(['is_active' => false]);
        Cache::flush();
        $r = $this->getJson('/api/store-form')->assertOk();
        expect($r->json('courier_cities_off'))->toBe([['id' => 2, 'name' => 'Carabobo']])
            ->and(array_column($r->json('cod_cities'), 'id'))->toBe([3, 1]);

        $this->putJson('/api/store-form/settings', ['express_usd' => 4] + $r->json('settings'))->assertOk()->assertJsonPath('settings.courier_city_ids', [1, 2]);
        $this->putJson('/api/store-form/settings', ['courier_city_ids' => [1]] + $r->json('settings'))->assertOk();
        expect($this->getJson('/api/store-form')->json('courier_cities_off'))->toBe([]);
        // y ya no se puede volver a marcar
        $this->putJson('/api/store-form/settings', ['courier_city_ids' => [1, 2]] + $r->json('settings'))->assertStatus(422);
    });

    it('solo el Admin', function () {
        $s = ajustesNA($this);
        Sanctum::actingAs(User::find(2));
        $this->putJson('/api/store-form/settings', ['never_sold_out' => false] + $s)->assertForbidden();
        expect(StorefrontCatalog::settings()['never_sold_out'])->toBeTrue();
    });
});

describe('nunca «Agotado»: «Hoy sale en»', function () {
    it('dice cada ciudad y todas las que mandan encomiendas, la de siempre primero', function () {
        StorefrontCatalog::saveSettings(['courier_city_ids' => [2]]);
        stockPanelNA(0, 7, 12);
        $p = hoyNA($this);

        expect($p['never_sold_out'])->toBeTrue()->and($p['testing'])->toBeFalse()->and($p['sizes'])->toBeFalse()
            ->and($p['cities'])->toBe([['name' => 'Aragua', 'ok' => true, 'units' => 12], ['name' => 'Carabobo', 'ok' => true, 'units' => 7], ['name' => 'Distrito Capital', 'ok' => false, 'units' => 0]])
            ->and($p['couriers'])->toBe([['name' => 'Distrito Capital', 'ok' => false, 'units' => 0], ['name' => 'Carabobo', 'ok' => true, 'units' => 7]])
            ->and($p['courier'])->toBe(['name' => 'Distrito Capital', 'ok' => false, 'units' => 0]); // un panel abierto desde antes
    });

    it('con el interruptor apagado, solo la de siempre; con las encomiendas apagadas, ninguna', function () {
        StorefrontCatalog::saveSettings(['courier_city_ids' => [2], 'never_sold_out' => false]);
        stockPanelNA(0, 7, 12);
        $p = hoyNA($this);
        expect($p['never_sold_out'])->toBeFalse()->and(array_column($p['couriers'], 'name'))->toBe(['Distrito Capital']);

        StorefrontCatalog::saveSettings(['never_sold_out' => true, 'courier_enabled' => false]);
        $p = hoyNA($this);
        expect($p['couriers'])->toBe([])->and($p['courier'])->toBeNull();
    });

    it('con tallas lo dice, y cuenta la talla que más hay', function () {
        DB::table('product_variants')->insert([['id' => 70, 'product_id' => 7, 'title' => 'L', 'is_active' => true], ['id' => 71, 'product_id' => 7, 'title' => 'XL', 'is_active' => true]]);
        stockPanelNA(50, 50, 50);
        DB::table('inventory_variants')->insert([['warehouse_id' => 121, 'product_id' => 7, 'variant_id' => 70, 'quantity' => 2], ['warehouse_id' => 121, 'product_id' => 7, 'variant_id' => 71, 'quantity' => 5]]);
        Cache::flush();
        $p = hoyNA($this);
        expect($p['sizes'])->toBeTrue()->and($p['cities'][1])->toBe(['name' => 'Carabobo', 'ok' => true, 'units' => 5]);
    });

    it('un producto «En testeo» sigue como antes, y sus encomiendas salen de cualquiera de las marcadas', function () {
        DB::table('product_profiles')->insert(['product_id' => 7, 'phase' => 'testing']);
        StorefrontCatalog::saveSettings(['courier_city_ids' => [2]]);
        stockPanelNA(0, 7, 0);
        $p = hoyNA($this);
        expect($p['testing'])->toBeTrue()->and($p['never_sold_out'])->toBeFalse()->and(array_column($p['couriers'], 'ok', 'name'))->toBe(['Distrito Capital' => false, 'Carabobo' => true]);
    });

    it('la venta extra sale por encomienda si alguna de las marcadas tiene las dos cosas', function () {
        StorefrontCatalog::saveSettings(['courier_city_ids' => [2]]);
        DB::table('products')->insert(['id' => 8, 'title' => 'TOALLA', 'showable_name' => 'Toalla', 'product_id' => 7558900, 'price' => 10]);
        DB::table('inventory_lots')->insert(['product_id' => 8, 'received_at' => '2026-12-01 10:00:00', 'unit_cost_usd' => 5, 'cost_source' => 'purchase']);
        DB::table('storefront_extras')->insert(['product_id' => 7, 'extra_product_id' => 8, 'units' => 1, 'discount_pct' => 0, 'is_active' => true]);
        DB::table('inventories')->insert(['warehouse_id' => 121, 'product_id' => 8, 'quantity' => 4]);
        stockPanelNA(9, 9, 0);

        $today = $this->getJson('/api/store-form')->assertOk()->json('selected.0.extra_today');
        expect($today['courier'])->toBe(['name' => 'Carabobo', 'ok' => true]);
        StorefrontCatalog::saveSettings(['never_sold_out' => false]);
        expect($this->getJson('/api/store-form')->json('selected.0.extra_today.courier'))->toBe(['name' => 'Distrito Capital', 'ok' => false]);
    });
});

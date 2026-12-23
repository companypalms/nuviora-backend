<?php

use App\Models\User;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\TiendaBase;

// «Precio de la carrera de encomiendas (USD)» (dueño, 22/12/2026), junto a «Costo de cada envío»: vacío = la tarifa normal de la agencia.

beforeEach(function () {
    TiendaBase::armar();
    Sanctum::actingAs(User::find(1));
    $this->guardar = fn (array $x) => $this->putJson('/api/store-form/settings', $x + $this->getJson('/api/store-form')->assertOk()->json('settings'));
});

it('nace vacío, se guarda, se vacía y queda en la auditoría', function () {
    expect(StorefrontCatalog::settings()['courier_trip_usd'])->toBeNull();
    ($this->guardar)(['courier_trip_usd' => 6])->assertOk()->assertJsonPath('settings.courier_trip_usd', 6);
    ($this->guardar)(['courier_trip_usd' => 6])->assertOk(); // lo mismo no anota nada
    ($this->guardar)(['courier_trip_usd' => null])->assertOk()->assertJsonPath('settings.courier_trip_usd', null);

    expect(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['storefront_courier_trip_usd', 'storefront_courier_trip_usd'])
        ->and(json_decode(DB::table('inventory_audit_logs')->orderBy('id')->value('after'), true))->toEqual(['courier_trip_usd' => 6]);
});

it('un panel viejo que no lo manda no lo borra, y no acepta 0, negativos, más de 100 ni letras', function () {
    StorefrontCatalog::saveSettings(['courier_trip_usd' => 5.5]);
    $old = array_diff_key($this->getJson('/api/store-form')->json('settings'), ['courier_trip_usd' => 1]);
    $this->putJson('/api/store-form/settings', ['express_usd' => 3] + $old)->assertOk()->assertJsonPath('settings.courier_trip_usd', 5.5);
    foreach ([0, -1, 101, 'seis'] as $mal) {
        ($this->guardar)(['courier_trip_usd' => $mal])->assertStatus(422)
            ->assertJsonPath('message', 'El precio de la carrera de encomiendas va de $0,01 a $100. Déjalo vacío para usar la tarifa normal de la agencia.');
    }

    expect(StorefrontCatalog::settings()['courier_trip_usd'])->toBe(5.5);
});

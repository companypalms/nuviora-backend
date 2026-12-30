<?php

use App\Models\User;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\TiendaBase;

// Los viajes de encomiendas (dueño, 30/12/2026): el interruptor, la hora de cierre, la de salida y los días, en «Formulario de la tienda».

beforeEach(function () {
    TiendaBase::armar();
    Sanctum::actingAs(User::find(1));
});

it('nacen prendidos, a las 11 y de lunes a viernes; se guardan y quedan en la auditoría', function () {
    $s = $this->getJson('/api/store-form')->assertOk()->json('settings');
    expect(array_intersect_key($s, array_flip(['courier_trips_on', 'courier_cutoff', 'courier_trip_time', 'courier_trip_days'])))
        ->toEqual(['courier_trips_on' => true, 'courier_cutoff' => '10:00', 'courier_trip_time' => '11:00', 'courier_trip_days' => [1, 2, 3, 4, 5]]);

    $saved = $this->putJson('/api/store-form/settings', ['courier_trips_on' => false, 'courier_cutoff' => '11:00', 'courier_trip_time' => '12:00', 'courier_trip_days' => [6, 1, 1]] + $s)
        ->assertOk()->json('settings');
    expect($saved['courier_trips_on'])->toBeFalse()->and($saved['courier_cutoff'])->toBe('11:00')->and($saved['courier_trip_time'])->toBe('12:00')
        ->and($saved['courier_trip_days'])->toBe([1, 6])
        ->and(DB::table('inventory_audit_logs')->orderBy('id')->pluck('action')->all())
        ->toBe(['storefront_courier_trips', 'storefront_courier_cutoff', 'storefront_courier_trip_time', 'storefront_courier_trip_days']);
    $this->putJson('/api/store-form/settings', $saved)->assertOk(); // guardar lo mismo no anota nada
    expect(DB::table('inventory_audit_logs')->count())->toBe(4);
});

it('un panel viejo, que no los manda, no los borra', function () {
    StorefrontCatalog::saveSettings(['courier_trips_on' => false, 'courier_trip_time' => '12:00']);
    $s = array_diff_key($this->getJson('/api/store-form')->json('settings'), array_flip(['courier_trips_on', 'courier_cutoff', 'courier_trip_time', 'courier_trip_days']));
    $saved = $this->putJson('/api/store-form/settings', $s)->assertOk()->json('settings');
    expect($saved['courier_trips_on'])->toBeFalse()->and($saved['courier_trip_time'])->toBe('12:00');
});

it('lo que no tiene sentido no se guarda, y dice qué revisar', function (array $malo, string $dice) {
    $s = $this->getJson('/api/store-form')->json('settings');
    $r = $this->putJson('/api/store-form/settings', $malo + $s)->assertStatus(422);
    expect($r->json('message'))->toContain($dice);
})->with([
    [['courier_cutoff' => '12:00'], 'se cierra antes de que salga'],
    [['courier_trip_time' => ''], 'a qué hora salen'],
    [['courier_cutoff' => '25:00'], 'a qué hora se cierra'],
    [['courier_trip_days' => []], 'Elige al menos un día'],
    [['courier_trip_days' => [8]], 'Elige al menos un día'],
]);

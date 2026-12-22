<?php

use App\Services\Meta\Decisions\Readers\OpsFacts;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TiendaBase;

// Nunca «Agotado» (dueño, 22/12/2026): el análisis de Meta dice lo mismo que el formulario. Una ciudad sin stock que hoy vende por
// encomienda desde otra va marcada (no se pide pausarla), y el Resto de Venezuela solo tiene stock si un mismo almacén alcanza para la
// oferta más chica. Solo Brillo (producto 7): Distrito Capital (1, almacén 120) y Carabobo (2, 121) mandan encomiendas; Aragua (3) no.

beforeEach(function () {
    TiendaBase::armar();
    foreach (['creative_batches' => ['product_id', 'number', 'status', 'testing_round', 'angle_code', 'position', 'kind', 'reference_creative_id', 'result', 'tested_at'],
        'creative_batch_pieces' => ['creative_batch_id', 'number', 'position'],
        'order_financials' => ['order_id', 'kind', 'product_id', 'city_id', 'status_id', 'created_date', 'units_main'],
        'target_cpa_versions' => ['product_id', 'city_id'], 'meta_changes' => ['kind', 'product_id', 'result', 'date'], 'ad_angles' => ['product_id', 'position', 'alias_of', 'code', 'name'], 'product_personas' => ['name'], 'meta_angle_proposals' => ['product_id', 'decided_angle', 'decided_at'],
        'inventory_transfers' => ['status', 'to_warehouse_id'], 'inventory_transfer_lines' => ['transfer_id', 'product_id', 'quantity'],
        'inventory_purchases' => ['product_id', 'warehouse_id', 'quantity', 'status', 'expected_at'],
        'product_price_history' => ['product_id', 'price', 'recorded_at']] as $table => $columns) {
        if (!Schema::hasTable($table)) {
            Schema::create($table, function ($t) use ($columns) {
                $t->id();
                foreach ($columns as $c) {
                    $t->string($c)->nullable();
                }
                $t->timestamps();
            });
        }
    }
    Schema::table('city_agency', fn ($t) => $t->integer('weight')->nullable());
    DB::table('cities')->insert(['id' => 90, 'name' => 'Resto de Venezuela']);
    StorefrontCatalog::saveSettings(['courier_enabled' => true, 'courier_origin_city_id' => 1, 'courier_city_ids' => [2]]);
});

/** Lo que ve el análisis de Meta en cada ciudad: [su stock, si vende por encomienda desde otra]. */
function ciudadesNSC(int $capital, int $carabobo): array
{
    foreach ([120 => $capital, 121 => $carabobo, 130 => 0] as $w => $n) {
        DB::table('inventories')->updateOrInsert(['warehouse_id' => $w, 'product_id' => 7], ['quantity' => $n]);
    }
    Cache::flush();

    return array_map(fn ($c) => [$c['stock'], $c['ships_from_other'] ?? false], (new OpsFacts())->products([7], [1, 2, 3, 90])[7]['cities']);
}

it('la ciudad sin stock va marcada si otra puede mandar; si no hay en ninguna, no', function () {
    expect(ciudadesNSC(0, 50))->toBe([1 => [0, true], 2 => [50, false], 3 => [0, true], 90 => [50, false]])
        ->and(ciudadesNSC(0, 0))->toBe([1 => [0, false], 2 => [0, false], 3 => [0, false], 90 => [0, false]]);
});

it('con el interruptor apagado o fuera del formulario, como antes', function () {
    StorefrontCatalog::saveSettings(['never_sold_out' => false]);
    expect(ciudadesNSC(0, 50))->toBe([1 => [0, false], 2 => [50, false], 3 => [0, false], 90 => [0, false]]); // solo la de siempre
    StorefrontCatalog::saveSettings(['never_sold_out' => true, 'product_ids' => []]);
    expect(ciudadesNSC(0, 50)[3])->toBe([0, false]);
});

it('Resto de Venezuela: 1 en cada ciudad no alcanza si la oferta más chica es de 2, igual que el formulario', function () {
    DB::table('product_offers')->where('product_id', 7)->where('units', 1)->update(['is_active' => false]);
    StorefrontCatalog::refresh();

    expect(ciudadesNSC(1, 1)[90])->toBe([0, false])
        ->and(ciudadesNSC(2, 1)[90])->toBe([3, false]);
});

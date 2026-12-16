<?php

use App\Services\Finance\ExpenseLedger;
use App\Services\Finance\FinancialCpa;
use App\Services\Finance\Shrinkage;
use App\Services\Meta\MetaAdsData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// panel-y-reportes-3 (dueño, 14/12/2026: repartir): un gasto cargado solo a una ciudad entra en el C y el BE de los productos de
// esa ciudad, según sus pedidos. Comprimax (1) con 30 pedidos en Carabobo (4) y 10 en Aragua (3) el 08/12/2026, y un gasto de
// $40 solo con la ciudad Carabobo. Con el interruptor encendido, la fila Comprimax|Carabobo lleva $40 más de costos variables;
// Aragua, igual; el producto, los mismos $40 (no el doble). Apagado, el cálculo de antes. En una base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 06:30:00');
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->timestamps()]);
    Schema::create('product_financial_settings', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('target_type', 10)->default('sales'),
        $t->decimal('target_pct', 5, 2)->default(20), $t->unsignedBigInteger('updated_by')->nullable(), $t->timestamps()]);
    Schema::create('inventory_lots', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->decimal('unit_cost_usd', 12, 4)->nullable(),
        $t->string('cost_source', 20)->nullable(), $t->dateTime('received_at'), $t->timestamps()]);
    Schema::create('order_financials', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id')->nullable();
        $t->unsignedBigInteger('product_id')->nullable();
        $t->unsignedBigInteger('city_id')->nullable();
        $t->date('created_date');
        $t->date('delivered_date')->nullable();
        $t->string('kind')->default('normal');
        $t->string('outcome')->nullable();
        $t->unsignedBigInteger('status_id')->nullable();
        foreach (['revenue_main', 'revenue_upsell', 'revenue_refunded', 'cogs_main', 'cogs_upsell', 'logistics_cost', 'delivery_cost',
            'commission_deliverer', 'commission_seller', 'commission_upsell', 'commission_leader', 'commission_other'] as $c) {
            $t->decimal($c, 12, 2)->default(0);
        }
        $t->unsignedInteger('delivery_trips')->default(0);
        $t->unsignedInteger('delivery_missing_trips')->default(0);
    });
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id')->nullable(), $t->timestamps()]);
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->unsignedBigInteger('city_id')->nullable()]);
    Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->string('campaign_meta_id'), $t->string('level'), $t->date('date'),
        $t->decimal('spend', 12, 2)->default(0), $t->decimal('purchases', 10, 2)->nullable()]);
    Schema::create('target_cpa_versions', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->unsignedBigInteger('city_id')->nullable();
        $t->unsignedInteger('version');
        $t->date('period_from');
        $t->date('period_to');
        $t->unsignedInteger('window_days')->nullable();
        $t->unsignedInteger('orders_created')->default(0);
        $t->unsignedInteger('orders_delivered')->default(0);
        $t->decimal('effectiveness', 5, 2)->nullable();
        foreach (['revenue', 'variable_costs', 'cogs', 'purchases', 'spend'] as $c) {
            $t->decimal($c, 12, 2)->default(0);
        }
        $t->decimal('meta_cpa', 10, 2)->nullable();
        $t->string('target_type', 10);
        $t->decimal('target_pct', 5, 2);
        $t->decimal('fixed_pct', 5, 2)->nullable();
        $t->string('fixed_source', 10)->nullable();
        foreach (['break_even', 'target', 'fully_loaded'] as $c) {
            $t->decimal($c, 10, 2)->nullable();
        }
        $t->boolean('viable')->nullable();
        $t->json('detail')->nullable();
        $t->string('trigger', 10)->default('auto');
        $t->unsignedBigInteger('computed_by')->nullable();
        $t->timestamp('computed_at');
    });
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Entregado'], ['id' => 2, 'description' => 'Cancelado'], ['id' => 3, 'description' => 'Sin Stock']]);
    DB::table('products')->insert(['id' => 1, 'title' => 'Comprimax']);
    DB::table('inventory_lots')->insert(['product_id' => 1, 'unit_cost_usd' => 8, 'cost_source' => 'purchase', 'received_at' => '2026-11-01 10:00:00']);

    // Carabobo: 30 pedidos (20 entregados); Aragua: 10 (6 entregados). Todos del martes 08/12/2026, dentro de la ventana corta
    foreach ([4 => [30, 20, 'cc'], 3 => [10, 6, 'ca']] as $city => [$created, $delivered, $meta]) {
        for ($i = 0; $i < $created; $i++) {
            $ok = $i < $delivered;
            DB::table('order_financials')->insert(['product_id' => 1, 'city_id' => $city, 'created_date' => '2026-12-08', 'outcome' => $ok ? 'delivered' : 'not_delivered',
                'status_id' => $ok ? 1 : 2, 'revenue_main' => $ok ? 30 : 0, 'cogs_main' => $ok ? 8 : 0, 'delivery_cost' => 3, 'delivery_trips' => 1]);
        }
        DB::table('meta_campaigns')->insert(['meta_id' => $meta, 'product_id' => 1, 'city_id' => $city]);
        DB::table('meta_insights_daily')->insert(['campaign_meta_id' => $meta, 'level' => 'campaign', 'date' => '2026-12-08', 'spend' => $created * 4, 'purchases' => $created]);
    }
});

afterEach(fn () => Carbon::setTestNow());

/** Calcula el CPA con un gasto de $40 cargado solo a Carabobo y devuelve la última versión de cada fila ("p|c" y "p|"). */
function cpaConGastoDeCarabobo(bool $repartir): array
{
    DB::table('settings')->updateOrInsert(['key' => FinancialCpa::SETTING_SPREAD], ['value' => $repartir ? '1' : '0']);
    $expenses = Mockery::mock(ExpenseLedger::class);
    $expenses->allows('forRange')->andReturn(['items' => [['type' => 'manual', 'id' => 1, 'name' => 'Alquiler Carabobo', 'category' => null,
        'product_id' => null, 'city_id' => 4, 'scope' => 'assigned', 'amount_usd' => 40.0]], 'general' => 0.0]);
    $shrinkage = Mockery::mock(Shrinkage::class);
    $shrinkage->allows('forRange')->andReturn(['items' => []]);
    DB::table('target_cpa_versions')->delete();
    (new FinancialCpa(new MetaAdsData(), $expenses, $shrinkage))->compute(null, 'manual');

    return DB::table('target_cpa_versions')->get()->keyBy(fn ($r) => "{$r->product_id}|{$r->city_id}")->all();
}

it('encendido, el gasto de Carabobo entra en Comprimax|Carabobo y en el producto, una sola vez', function () {
    $off = cpaConGastoDeCarabobo(false);
    $on = cpaConGastoDeCarabobo(true);

    expect(round((float) $on['1|4']->variable_costs - (float) $off['1|4']->variable_costs, 2))->toBe(40.0)
        ->and(round((float) $on['1|3']->variable_costs - (float) $off['1|3']->variable_costs, 2))->toBe(0.0)
        ->and(round((float) $on['1|']->variable_costs - (float) $off['1|']->variable_costs, 2))->toBe(40.0)
        ->and((float) $on['1|4']->break_even)->toBeLessThan((float) $off['1|4']->break_even)
        ->and(json_decode($on['1|4']->detail, true)['spread_on'])->toBeTrue()
        ->and(json_decode($off['1|4']->detail, true)['spread_on'])->toBeFalse();
});

it('sin el ajuste está apagado (el cálculo de antes): lo enciende la migración al publicar', function () {
    expect(FinancialCpa::spreadOn())->toBeFalse();
    DB::table('settings')->insert(['key' => FinancialCpa::SETTING_SPREAD, 'value' => '1']);
    expect(FinancialCpa::spreadOn())->toBeTrue();
});

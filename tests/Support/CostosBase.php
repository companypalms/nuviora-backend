<?php

namespace Tests\Support;

use App\Models\Order;
use App\Services\Finance\OrderEconomics;
use App\Services\Orders\CourierZone;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Lo que cobró MRW o Zoom (22/12/2026): la base de CourierCostsTest, CourierCostReportsTest y CourierPaymentsTest. La de la caja, con los números de cada
 * pedido (order_financials) con sus migraciones de verdad y lo que leen el P&L y el CPA. OpenAI es de mentira (Http::fake) y las
 * fotos van a un disco de mentira. En la base en memoria: no toca la base local.
 */
final class CostosBase
{
    private static ?bool $limpia = null;

    public static function esquema(bool $conMigracion = true): void
    {
        CajaBase::esquema();
        Schema::drop('order_financials');
        foreach (['2026_10_13_090100_create_order_financials_table', '2026_10_13_110000_add_cost_date_to_order_financials', '2026_10_14_150000_add_lot_costs_to_order_financials'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }
        (require database_path('migrations/2026_12_22_100000_add_courier_from_city_to_orders.php'))->up();
        Schema::table('orders', fn ($t) => $t->decimal('refunded_usd', 10, 2)->default(0));
        Schema::table('order_products', fn ($t) => [$t->boolean('is_upsell')->default(false), $t->decimal('refunded_usd', 10, 2)->default(0)]);
        // La ruta, con lo que leen los cierres; los cierres, con sus migraciones de verdad
        Schema::create('order_delivery_routes', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
            $t->string('calculation_status')->nullable(), $t->decimal('expected_cost', 10, 2)->nullable(), $t->decimal('distance_km', 10, 3)->nullable(),
            $t->unsignedBigInteger('agency_tariff_id')->nullable(), $t->unsignedBigInteger('agency_tariff_range_id')->nullable(), $t->string('error')->nullable(),
            $t->date('tariff_date')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
        foreach (['2026_10_10_090000_create_agency_closures_tables', '2026_10_12_160000_add_distance_review_to_delivery_routes',
            '2026_10_15_190000_add_manual_total_to_agency_weekly_closures', '2026_12_05_235500_create_agency_charges'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }
        Schema::create('order_status_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('to_status_id')->nullable(), $t->timestamps()]);
        Schema::table('inventory_movements', fn ($t) => $t->dropColumn('details')); // la agrega la migración de los lotes
        foreach (['2026_10_13_120000_create_cpa_and_margin_tables', '2026_10_13_150000_create_inventory_lots_tables',
            '2026_10_30_100000_add_fixed_costs_to_target_cpa_versions'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }
        // El producto costó $12: la última compra
        DB::table('products')->insert(['id' => 50, 'name' => 'Producto 50', 'title' => 'Producto 50']);
        DB::table('inventory_lots')->insert(['product_id' => 50, 'kind' => 'purchase', 'cost_source' => 'purchase', 'unit_cost_usd' => 12, 'received_at' => '2026-12-01 08:00:00',
            'initial_quantity' => 100]);
        if ($conMigracion) {
            self::migrar();
        }
        // Un disco propio de este proceso: aquí la foto se vuelve a leer, y Storage::fake comparte su carpeta con las pruebas que corren a la vez
        $dir = storage_path('framework/testing/disks/costos-' . getmypid());
        File::deleteDirectory($dir);
        Storage::set('public', Storage::build(['driver' => 'local', 'root' => $dir]));
        self::$limpia ??= register_shutdown_function(fn () => (new Filesystem())->deleteDirectory($dir)) ?? true;
        DB::table('cities')->insert(['id' => 9, 'name' => CourierZone::NAME]);
        foreach ([3 => 'Caracas', 4 => 'Valencia'] as $id => $city) {
            DB::table('cities')->insert(['id' => $id + 100, 'name' => $city]);
        }
        config(['services.openai.key' => 'de-prueba', 'services.openai.receipt_fallback_model' => null]);
        CajaBase::tasas(200, 230);
    }

    public static function migrar(): void
    {
        foreach (['2026_12_22_210000_create_order_courier_costs', '2026_12_23_200000_create_courier_payments',
            '2026_12_24_140000_add_automatic_to_courier_payments', '2026_12_30_200000_create_shipping_funds'] as $file) {
            $m = require database_path("migrations/{$file}.php");
            $m->up();
            $m->up(); // tiene que poder correr otra vez sin romperse
        }
        foreach (['order_courier_costs', 'order_financials.courier_cost', 'order_courier_costs.replaced', 'courier_payments', 'courier_payment_orders',
            'courier_payments.automatic', 'courier_payment_orders.amount', 'order_courier_costs.pay_skip', 'shipping_funds', 'shipping_fund_topups', 'shipping_fund_guides'] as $k) {
            app()->forgetInstance("schema-check:{$k}");
        }
    }

    public static function promedio(?float $todas, ?float $mrw = null, ?float $zoom = null): void
    {
        StorefrontCatalog::saveSettings(['courier_fee_usd' => $todas, 'courier_fee_by_company' => ['MRW' => $mrw, 'Zoom' => $zoom]]);
    }

    /** Una encomienda de $50 del producto 50, entregada. */
    public static function encomienda(string $company = 'MRW', array $extra = []): Order
    {
        $o = PedidosBase::pedidoEn('Entregado', $extra + ['courier_shipment' => true, 'courier_company' => $company, 'delivered_at' => now(), 'was_shipped' => true,
            'city_id' => 103, 'agency_id' => 5]);
        PedidosBase::linea($o, 50);

        return $o;
    }

    /** Lo que «lee» la IA: una guía de MRW de $6,50 leída con toda seguridad, con lo que se le cambie. */
    public static function lectura(array $x = []): array
    {
        return array_replace_recursive(['es_guia' => true, 'empresa' => 'MRW', 'numero_guia' => 'MRW-0012345', 'monto_tal_cual' => '$ 6,50', 'monto' => 6.5,
            'moneda' => 'USD', 'pago_envio' => 'pagado', 'motivo_ilegible' => null,
            'es_etiqueta_mrw' => false, 'mrw_precio_cup' => null, 'mrw_emb' => null, 'mrw_tp' => null, 'mrw_md' => null, 'mrw_r' => null, 'mrw_cobro_en_destino' => null,
            'confianza_campos' => ['monto' => 'alta', 'empresa' => 'alta', 'numero_guia' => 'alta', 'pago_envio' => 'alta']], $x);
    }

    /** La etiqueta de MRW como las reales del 29 y 30/12/2026: cobro en destino, Bs. 3512.68, sin decir «MRW» (la IA creía que era de Zoom). */
    public static function etiqueta(array $x = []): array
    {
        return self::lectura($x + ['empresa' => 'Zoom', 'numero_guia' => '010200000001234', 'monto_tal_cual' => 'BS. 3512.68', 'monto' => 3512.68, 'moneda' => 'VES',
            'es_etiqueta_mrw' => true, 'mrw_precio_cup' => 1907.04, 'mrw_emb' => 822, 'mrw_tp' => 98.64, 'mrw_md' => 685, 'mrw_r' => 0,
            'mrw_cobro_en_destino' => 3512.68, 'pago_envio' => 'destino']);
    }

    /** OpenAI contesta estas lecturas, en orden (un número = ese error). */
    public static function openAi(array|int ...$lecturas): void
    {
        $seq = Http::sequence();
        foreach ($lecturas as $l) {
            is_int($l) ? $seq->push(['error' => ['message' => 'caída']], $l)
                : $seq->push(['id' => 'r', 'model' => 'gpt-6-luna', 'status' => 'completed', 'usage' => ['input_tokens' => 900, 'output_tokens' => 80],
                    'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($l)]]]]]);
        }
        Http::fake(['api.openai.com/*' => $seq]);
    }

    /** Sube la foto de la guía por la ruta de verdad. */
    public static function subir($test, Order $o)
    {
        return $test->post("/api/orders/{$o->id}/courier-guide", ['photo' => UploadedFile::fake()->image('guia' . random_int(1, 9999) . '.jpg', 400, 600)], ['Accept' => 'application/json']);
    }

    /** Recalcula los números que esperan (como finance:rebuild cada minuto) y devuelve la fila del pedido. */
    public static function numeros(?Order $o = null): ?object
    {
        app(OrderEconomics::class)->rebuild(DB::table('orders')->pluck('id')->all());

        return $o ? DB::table('order_financials')->where('order_id', $o->id)->first() : null;
    }
}

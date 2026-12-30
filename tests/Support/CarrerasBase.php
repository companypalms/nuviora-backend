<?php

namespace Tests\Support;

use App\Models\AgencyClosureRow;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\Order;
use App\Services\Delivery\Closures\ClosureMatcher;
use App\Services\Delivery\Closures\ClosureReview;
use App\Services\Delivery\DeliveryRoutes;
use App\Services\Finance\ProfitAndLoss;
use App\Services\Metrics\Period;
use App\Services\Metrics\Readers\CheckReader;
use App\Services\Storefront\StorefrontCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La carrera conjunta de las encomiendas (22/12/2026): la base de CarreraDeEncomiendasTest y CierreDeEncomiendasTest. La de los costos,
 * con dos agencias a $3 (5 y 6), los observers de verdad y la deuda del cierre. En la base en memoria: no toca la base local.
 */
final class CarrerasBase
{
    public static function esquema(bool $conMigracion = true): void
    {
        CostosBase::esquema();
        PedidosBase::fingir(true); // con los observers: la carrera se abre al pasar a «En ruta»
        config(['services.openai.key' => '']);
        Schema::table('users', fn ($t) => [$t->decimal('delivery_cost', 8, 2)->nullable(), $t->string('color')->nullable()]);
        Schema::table('whatsapp_conversations', fn ($t) => $t->string('conversation_bucket')->nullable()); // al entregar se cierra su chat
        Schema::table('order_products', fn ($t) => $t->string('size')->nullable());
        // el pedido por dentro (Finanzas) dice de qué compra salió cada pieza
        Schema::create('suppliers', fn ($t) => [$t->id(), $t->string('name')]);
        Schema::create('inventory_purchases', fn ($t) => [$t->id(), $t->unsignedBigInteger('supplier_id')->nullable()]);
        Schema::table('inventory_lots', fn ($t) => $t->unsignedBigInteger('purchase_id')->nullable());
        Schema::create('delivery_audit_logs', fn ($t) => [$t->id(), $t->string('action'), $t->string('subject_type'), $t->unsignedBigInteger('subject_id')->nullable(),
            $t->json('before')->nullable(), $t->json('after')->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamp('created_at')->nullable()]);
        Schema::create('accounts_payable', function ($t) {
            $t->id();
            foreach (['payee_type', 'payee_name', 'source_type', 'description', 'currency', 'terms', 'void_reason'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['supplier_id', 'agency_id', 'source_id', 'created_by'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            foreach (['amount', 'rate', 'amount_usd', 'paid_amount', 'paid_usd'] as $c) {
                $t->decimal($c, 14, 4)->default(0);
            }
            $t->date('issued_at')->nullable();
            $t->date('due_date')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->timestamps();
        });
        // sin publicidad
        Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->unsignedBigInteger('city_id')->nullable()]);
        Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->string('campaign_meta_id'), $t->unsignedBigInteger('meta_ad_account_id')->nullable(), $t->string('level'),
            $t->date('date'), $t->decimal('spend', 12, 2)->default(0), $t->decimal('purchases', 10, 2)->nullable()]);
        Schema::create('meta_ad_accounts', fn ($t) => [$t->id(), $t->string('currency')->nullable()]);
        // La ruta (Google) no entra aquí: la carrera se abre sin ella
        app()->instance(DeliveryRoutes::class, \Mockery::mock(DeliveryRoutes::class)->shouldIgnoreMissing());

        PedidosBase::rol('Admin', 'Dueño', 1);
        foreach ([5 => 'PYP', 6 => 'Veloz'] as $id => $name) {
            PedidosBase::rol('Agencia', $name, $id);
            DB::table('users')->where('id', $id)->update(['delivery_cost' => 3]);
        }
        self::ajuste(null);
        if ($conMigracion) {
            self::migrar();
        }
    }

    public static function migrar(): void
    {
        $m = require database_path('migrations/2026_12_23_100000_add_courier_run_to_agency_trips.php');
        $m->up();
        $m->up(); // tiene que poder correr otra vez sin romperse
        app()->forgetInstance('schema-check:agency_trips.courier_run');
        $m = require database_path('migrations/2026_12_24_130000_add_profit_cost_to_agency_closure_rows.php');
        $m->up();
        $m->up();
        app()->forgetInstance('schema-check:agency_closure_rows.profit_cost');
    }

    /** Los dos viajes al día, uno a MRW y otro a Zoom (30/12/2026). */
    public static function viajes(): void
    {
        $m = require database_path('migrations/2026_12_30_100000_create_courier_trips.php');
        $m->up();
        $m->up();
        // salir y entregar por el camino de siempre: los comprobantes y las piezas «Por devolver»
        if (!Schema::hasTable('payment_receipts')) {
            Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path'), $t->string('original_name')->nullable(),
                $t->string('file_sha256')->nullable(), $t->string('image_dhash')->nullable(), $t->timestamps()]);
        }
        foreach (['2026_10_04_100000_create_receipt_checks_table', '2026_12_05_210000_create_custody_cases_table', '2026_12_14_154704_add_rider_name_to_orders_trips_and_custody',
            '2026_12_14_171035_add_owed_to_custody_cases',
            '2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }
        Schema::create('storefront_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->string('payment')->nullable(), $t->timestamps()]);
        foreach (['courier_trips', 'agency_trips.courier_extra'] as $key) {
            app()->forgetInstance("schema-check:{$key}");
        }
    }

    /** «Precio de la carrera de encomiendas (USD)». */
    public static function ajuste(?float $usd): void
    {
        StorefrontCatalog::saveSettings(['courier_trip_usd' => $usd]);
    }

    /** Un pedido asignado, listo para salir (una encomienda, si no se dice otra cosa). */
    public static function pedido(array $extra = []): Order
    {
        $o = PedidosBase::pedidoEn('Asignado a repartidor', $extra + ['courier_shipment' => true, 'courier_company' => 'MRW', 'city_id' => 103, 'agency_id' => 5]);
        PedidosBase::linea($o, 50);

        return $o;
    }

    public static function pasar(Order $o, string $estado): Order
    {
        $o = Order::find($o->id);
        $o->update(['status_id' => PedidosBase::estado($estado)]);

        return $o;
    }

    /** $n encomiendas que salen ahora. @return Order[] */
    public static function salen(int $n = 1, array $extra = []): array
    {
        return array_map(fn () => self::pasar(self::pedido($extra), 'En ruta'), range(1, $n));
    }

    /** La última carrera del pedido. */
    public static function carrera(Order $o): AgencyTrip
    {
        return AgencyTrip::where('order_id', $o->id)->latest('id')->first();
    }

    /** Lo que lleva cada carrera viva, en orden. */
    public static function partes(?string $dia = null, int $agencia = 5): array
    {
        return DB::table('agency_trips')->where('agency_id', $agencia)->whereNull('voided_at')->orderBy('id')->get()
            ->filter(fn ($t) => $dia === null || str_starts_with((string) $t->trip_date, $dia))->map(fn ($t) => (float) $t->price_usd)->values()->all();
    }

    /** Las ganancias de la agencia dicen lo mismo que sus carreras, una por una. */
    public static function ganancias(int $agencia = 5): array
    {
        return DB::table('agency_trips as t')->join('earnings as e', 'e.id', '=', 't.earning_id')->where('t.agency_id', $agencia)->whereNull('t.voided_at')->orderBy('t.id')
            ->pluck('e.amount_usd')->map(fn ($v) => (float) $v)->all();
    }

    /** Lo de cada pedido en order_financials, en orden, recalculado. */
    public static function costos(array $orders): array
    {
        CostosBase::numeros();
        $rows = DB::table('order_financials')->pluck('delivery_cost', 'order_id');

        return array_map(fn (Order $o) => (float) $rows[$o->id], $orders);
    }

    /** El delivery del P&L de ese mes y el del segundo camino de la revisión (metrics:check). */
    public static function delivery(): array
    {
        CostosBase::numeros();
        $pyg = app(ProfitAndLoss::class)->report(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))['company']['delivery'];

        return [$pyg, app(CheckReader::class)->shipping(Period::fromPreset('today', null, null, CarbonImmutable::now()))];
    }

    /**
     * El cierre de la semana del 21 al 27/12 con estas filas, emparejado y comparado como lo hace la cola.
     * @param list<array{0: Order|string|null, 1: ?float, 2?: string}> $filas el pedido (o lo que escribió la agencia), lo que cobra y su fecha
     */
    public static function cierre(array $filas, float $tolerancia = 0, int $agencia = 5): AgencyWeeklyClosure
    {
        if ($tolerancia > 0) {
            DB::table('agency_closure_settings')->updateOrInsert(['agency_id' => $agencia], ['tolerance_amount' => $tolerancia]);
        }
        $c = AgencyWeeklyClosure::create(['agency_id' => $agencia, 'period_start' => '2026-12-21', 'period_end' => '2026-12-27', 'status' => AgencyWeeklyClosure::PROCESSING]);
        $file = DB::table('agency_closure_files')->insertGetId(['closure_id' => $c->id, 'version' => 1, 'path' => 'x', 'original_name' => 'x.csv']);
        $rows = collect($filas)->map(fn ($f, $i) => AgencyClosureRow::create(['closure_id' => $c->id, 'file_id' => $file, 'position' => $i + 2, 'raw_data' => [],
            'external_order_id' => $f[0] instanceof Order ? $f[0]->name : $f[0], 'order_key' => $f[0] instanceof Order ? ltrim($f[0]->name, '#') : null,
            'client_name' => is_string($f[0]) ? $f[0] : null, 'reported_cost' => $f[1], 'row_date' => $f[2] ?? null, 'match_status' => AgencyClosureRow::UNMATCHED, 'is_current' => true]));
        app(ClosureMatcher::class)->match($c, $rows);
        app(ClosureReview::class)->evaluate($c->fresh());

        return $c->fresh();
    }

    /** Los casos vigentes: [fila, tipo, diferencia]. */
    public static function casos(AgencyWeeklyClosure $c): array
    {
        return $c->discrepancies()->with('row')->get()->sortBy('row.position')->map(fn ($d) => [$d->row->position, $d->kind, $d->difference])->values()->all();
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que cobró MRW o Zoom por cada encomienda (dueño, 22/12/2026; FICHA-COSTOS-ENCOMIENDAS, paso 1). SOLO AGREGA:
 * - order_courier_costs: una fila por encomienda con lo leído de la guía (o lo corregido por el Admin o el Gerente), su tasa y el
 *   promedio con el que se entregó. Va en su propia tabla, y no en orders, para que ninguna respuesta que mande el pedido entero
 *   (a la agencia, a la vendedora, a n8n) lleve un costo.
 * - order_financials.courier_cost y courier_cost_source: la parte de delivery_cost que es de MRW o Zoom, y de dónde salió. El
 *   total (delivery_cost) no cambia.
 * Las encomiendas ya entregadas guardan el promedio de hoy: desde ahora, cambiarlo no las toca.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('order_courier_costs')) {
            Schema::create('order_courier_costs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('order_id')->unique();
                $t->string('photo')->nullable();                 // la foto que se leyó (o que había al corregir)
                $t->string('status', 12)->nullable();            // pending, read, review, error, off (sin clave); null = sin foto leída
                $t->decimal('amount', 14, 2)->nullable();        // lo que vale: lo leído o lo corregido, en su moneda
                $t->string('currency', 5)->nullable();           // USD o VES
                $t->decimal('rate', 14, 4)->nullable();          // la Binance del día de la guía
                $t->decimal('amount_usd', 10, 2)->nullable();
                $t->string('guide_company', 20)->nullable();
                $t->string('guide_number', 40)->nullable()->index();
                $t->json('reasons')->nullable();                 // por qué quedó «Por revisar»
                $t->json('read')->nullable();                    // lo que devolvió la IA (sin nombre, cédula ni teléfono) y lo que gastó
                $t->timestamp('read_at')->nullable();
                $t->unsignedBigInteger('corrected_by')->nullable();
                $t->string('corrected_role', 20)->nullable();
                $t->timestamp('corrected_at')->nullable();
                $t->string('correction_reason')->nullable();
                $t->json('dated')->nullable();                   // el número, el día y la tasa de la guía: otra foto de la misma no los cambia
                $t->json('estimates')->nullable();               // los promedios del día en que se entregó: all (sin empresa), MRW y Zoom
                $t->timestamps();
            });
        }
        if (Schema::hasTable('order_financials') && !Schema::hasColumn('order_financials', 'courier_cost')) {
            Schema::table('order_financials', function (Blueprint $t) {
                $t->decimal('courier_cost', 10, 2)->default(0);
                $t->string('courier_cost_source', 12)->nullable(); // guide, corrected, estimated o review (cuenta el promedio)
            });
        }
        $this->keepToday();
    }

    /** Las encomiendas ya entregadas se quedan con el promedio de hoy, el que ya tienen sumado. */
    private function keepToday(): void
    {
        foreach (['orders', 'statuses', 'settings', 'cities'] as $table) {
            if (!Schema::hasTable($table)) {
                return;
            }
        }
        $form = json_decode((string) DB::table('settings')->where('key', 'storefront_form')->value('value'), true);
        $fee = is_array($form) ? ($form['courier_fee_usd'] ?? null) : null;
        $delivered = DB::table('statuses')->where('description', 'Entregado')->value('id');
        if (!is_numeric($fee) || (float) $fee < 0 || !$delivered || !DB::table('cities')->where('name', 'Resto de Venezuela')->exists()) {
            return;
        }
        $unreported = Schema::hasColumn('orders', 'unreported_sale_at');
        $orders = fn () => DB::table('orders')->where('courier_shipment', true)
            ->where(fn ($q) => $q->where('status_id', $delivered)->when($unreported, fn ($w) => $w->orWhereNotNull('unreported_sale_at')));
        $now = now()->toDateTimeString();
        $fee = round(min(100, (float) $fee), 2);
        DB::table('order_courier_costs')->insertUsing(['order_id', 'estimates', 'created_at', 'updated_at'],
            $orders()->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_courier_costs as c')->whereColumn('c.order_id', 'orders.id'))
                ->selectRaw('id, ?, ?, ?', [json_encode(['all' => $fee, 'MRW' => $fee, 'Zoom' => $fee]), $now, $now]));
        // finance:rebuild les pone su parte de MRW o Zoom en el minuto siguiente, con el mismo total
        if (Schema::hasTable('order_financials')) {
            DB::table('order_financials')->whereIn('order_id', $orders()->select('id'))->update(['stale_at' => $now]);
        }
    }

    public function down(): void
    {
        // Solo agrega: volver atrás el código es seguro con todo puesto (CLAUDE.md, ciclo seguro › 7: nunca borrar columnas ni tablas)
    }
};

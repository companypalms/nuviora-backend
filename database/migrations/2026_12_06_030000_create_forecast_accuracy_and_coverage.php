<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .214 (dueño, 05/12/2026, «apruebo»): certeza que se puede medir. forecast_accuracy: cada noche, lo que el plan habría
 * pronosticado hace 7 y 14 días contra lo que de verdad se entregó, por almacén, producto y talla. stock_coverage: lo que
 * vende por día cada línea del plan (el último calculado), para que el Dashboard, el calendario, el asistente y el plan
 * cuenten los días de stock igual. Solo se agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_accuracy', function (Blueprint $table) {
            $table->id();
            $table->date('measured_on');                                    // la noche en que se midió
            $table->unsignedTinyInteger('horizon');                         // 7 o 14 días
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->unsignedBigInteger('city_id')->nullable();
            $table->decimal('forecast_units', 10, 2);                       // lo que habría dicho el plan para esos días
            $table->decimal('actual_units', 10, 2);                         // lo que de verdad se entregó
            $table->timestamps();
            $table->unique(['measured_on', 'horizon', 'warehouse_id', 'product_id', 'variant_id'], 'forecast_accuracy_unique');
            $table->index(['horizon', 'measured_on']);
        });
        Schema::create('stock_coverage', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->unsignedBigInteger('city_id')->nullable();
            $table->decimal('forecast_daily', 10, 4);                       // lo que vende por día, según el plan
            $table->decimal('lead_days', 5, 1)->nullable();                 // lo que tarda en llegar una compra (null: sin proveedor)
            $table->decimal('target_days', 5, 1);                           // la cobertura + la seguridad
            $table->timestamp('computed_at');
            $table->unique(['warehouse_id', 'product_id', 'variant_id'], 'stock_coverage_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_coverage');
        Schema::dropIfExists('forecast_accuracy');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .205 (dueño, 05/12/2026: "que cuenten todos los sábados al finalizar la jornada"; "tomar el inventario actual como casi
 * cierto, hasta que yo lo valide 100% y coloque que es cierto el stock de cada producto"): el conteo firmado de cada agencia
 * y si el stock de cada producto ya es cierto. Las reglas, en Inventory\StockCounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_id')->index();
            $table->unsignedBigInteger('agency_id')->nullable()->index();
            $table->string('kind', 10)->default('weekly');           // weekly (el del sábado), spot (lo pidió el dueño), owner (lo anotó el dueño)
            $table->string('status', 10)->default('open')->index();  // open, recount, review, accepted, cancelled
            $table->timestamp('opens_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('signed_by')->nullable();
            $table->string('sign_ip', 45)->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->unsignedBigInteger('accepted_by')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            $table->timestamp('last_reminder_at')->nullable();
            $table->unsignedSmallInteger('reminders')->default(0);
            $table->string('note', 500)->nullable();
            $table->decimal('accuracy', 5, 2)->nullable();           // % de las líneas que cuadraron
            $table->timestamps();
        });
        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('count_id')->index();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->integer('expected')->nullable();                 // lo que debería haber en el estante al firmar (la agencia no lo ve)
            $table->integer('counted')->nullable();
            $table->integer('recount')->nullable();                  // el segundo número, si el primero no cuadró
            $table->integer('final')->nullable();
            $table->integer('diff')->nullable();                     // final - expected
            $table->boolean('was_verified')->default(false);         // el stock ya era cierto al firmar
            $table->string('outcome', 12)->nullable();               // ok, short (faltante), over, corrected (provisional)
            $table->unsignedBigInteger('case_id')->nullable();
            $table->timestamps();
        });
        Schema::table('inventories', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable();             // desde cuándo el stock de este producto es cierto
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->string('verified_source', 10)->nullable();        // count (un conteo aceptado), zero (quedó en 0) u owner (el dueño)
        });
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->unsignedBigInteger('count_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->dropIndex(['count_id']);
            $table->dropColumn('count_id');
        });
        Schema::table('inventories', function (Blueprint $table) {
            $table->dropColumn(['verified_at', 'verified_by', 'verified_source']);
        });
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
    }
};

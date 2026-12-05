<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .206 (dueño, 05/12/2026: "precio de venta. apruebo"): lo que el dueño decide «Descontar a la agencia» se le descuenta del
 * cierre semanal, al precio de venta. Las reglas, en Inventory\AgencyCharges.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_charges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agency_id')->index();
            $table->unsignedBigInteger('custody_case_id')->nullable()->index();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('amount_usd', 12, 2);
            $table->string('description', 300);
            $table->string('status', 12)->default('pending')->index(); // pending (por descontar), applied (descontado en un cierre pagado), cancelled
            $table->unsignedBigInteger('closure_id')->nullable()->index(); // el cierre del que se descuenta (al pagarlo queda applied)
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamps();
        });
        Schema::table('agency_weekly_closures', function (Blueprint $table) {
            $table->decimal('charges_total', 12, 2)->nullable(); // lo que se descontó por faltantes al pagarlo
        });
    }

    public function down(): void
    {
        Schema::table('agency_weekly_closures', function (Blueprint $table) {
            $table->dropColumn('charges_total');
        });
        Schema::dropIfExists('agency_charges');
    }
};

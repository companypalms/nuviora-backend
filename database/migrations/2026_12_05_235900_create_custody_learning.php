<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .208 (dueño, 05/12/2026, «apruebo»): el sistema aprende. El riesgo de cada agencia y producto (cada semana), el conteo
 * sorpresa de los miércoles (lo propone el sistema, lo aprueba el dueño) y la radiografía de cada agencia de los lunes. Las
 * reglas, en Inventory\Watch\Learner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custody_risk_scores', function (Blueprint $table) {
            $table->id();
            $table->date('week_start');
            $table->unsignedBigInteger('agency_id');
            $table->unsignedBigInteger('product_id')->default(0);       // 0 = la agencia entera
            $table->unsignedTinyInteger('score');
            $table->string('level', 6);                                 // bajo, medio, alto
            $table->json('parts')->nullable();                          // el porqué, en palabras
            $table->timestamps();
            $table->unique(['week_start', 'agency_id', 'product_id'], 'custody_risk_week_unique');
        });
        Schema::create('count_proposals', function (Blueprint $table) {
            $table->id();
            $table->date('week_start');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('agency_id');
            $table->json('products');                                   // [{product_id, product, why}]
            $table->string('status', 10)->default('proposed');          // proposed, approved, dismissed
            $table->unsignedBigInteger('count_id')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['week_start', 'warehouse_id'], 'count_proposals_week_unique');
        });
        Schema::create('custody_radiographies', function (Blueprint $table) {
            $table->id();
            $table->date('week_start');
            $table->unsignedBigInteger('agency_id');
            $table->text('summary');
            $table->json('content');                                    // {que_pasa, se_repite, que_hacer: [], propuestas: []}
            $table->string('source', 10)->default('numbers');
            $table->timestamps();
            $table->unique(['week_start', 'agency_id'], 'custody_radiographies_week_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custody_radiographies');
        Schema::dropIfExists('count_proposals');
        Schema::dropIfExists('custody_risk_scores');
    }
};

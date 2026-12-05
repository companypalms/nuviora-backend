<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .207 (dueño, 05/12/2026: "necesito que el agente de ia vea cualquier cosa sospechosa y me haga un reporte en mi
 * calendario. la idea es que el inventario funcione perfecto y él se asegure de eso"): el vigilante del inventario. Las
 * alertas (cada una con su prueba y la decisión del dueño), las conversaciones ya revisadas por la IA, el reporte de cada
 * mañana y la explicación de cada faltante. Las reglas, en Inventory\Watch\Watchman.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custody_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30)->index();                       // post_street_returns, late_returns, repeat_shortage, short_receipts, delivered_changed, fast_count, delivered_unreported
            $table->string('fingerprint', 120)->unique();              // la misma alerta no se repite
            $table->unsignedBigInteger('agency_id')->nullable()->index();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('title', 250);
            $table->json('evidence')->nullable();                      // {lines: [...], quote: "...", numbers: {...}}
            $table->unsignedTinyInteger('score')->default(50);         // 1-100: qué tan grave
            $table->string('status', 12)->default('open')->index();    // open, real, false_alarm
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();
        });
        Schema::create('custody_ai_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();          // cada pedido se revisa una sola vez
            $table->string('verdict', 24);                             // entregado_probable, no_entregado, sin_evidencia, sin_mensajes, error
            $table->string('phrase', 500)->nullable();
            $table->decimal('confidence', 4, 2)->nullable();
            $table->timestamps();
        });
        Schema::create('custody_reports', function (Blueprint $table) {
            $table->id();
            $table->date('report_date')->unique();
            $table->string('verdict', 10);                             // bien, atencion, grave
            $table->text('summary');
            $table->json('findings')->nullable();                      // [{gravedad, titulo, prueba, que_hacer}]
            $table->string('source', 10)->default('numbers');          // ai o numbers (sin IA, armado con los números)
            $table->timestamps();
        });
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->text('explanation')->nullable();                   // el faltante en palabras simples
        });
        Schema::table('stock_counts', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable();               // cuándo la agencia abrió la lista para contar
        });
    }

    public function down(): void
    {
        Schema::table('stock_counts', fn (Blueprint $table) => $table->dropColumn('started_at'));
        Schema::table('custody_cases', fn (Blueprint $table) => $table->dropColumn('explanation'));
        Schema::dropIfExists('custody_reports');
        Schema::dropIfExists('custody_ai_checks');
        Schema::dropIfExists('custody_alerts');
    }
};

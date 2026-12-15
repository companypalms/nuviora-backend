<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El vigilante de la tienda (tienda-11; dueño, 14/12/2026). Solo agrega dos tablas:
 * - landing_watch: cómo está cada landing con campañas prendidas (la abre tienda:vigilar cada 10 minutos): «up» (abre),
 *   «failing» (no abrió en una vuelta: todavía no se avisa), «down» (no abre en dos vueltas seguidas: desde cuándo y por qué)
 *   u «off» (sus anuncios se apagaron: ya no se revisa). Se borra con su landing.
 * - store_domains: cada dominio de la tienda y cuándo vence (lo lee tienda:dominios cada mañana en el registro público,
 *   RDAP), con los avisos ya dados: {"2027-01-13": {"30": "2026-12-14"}} o {"unknown": "2026-12-21"}. created_at cuenta los
 *   7 días sin fecha.
 * Si las tablas ya existen, no hace nada (se puede correr otra vez). down() las borra solo si alguien lo corre a mano.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('landing_watch')) {
            Schema::create('landing_watch', function (Blueprint $table) {
                $table->id();
                $table->foreignId('landing_id')->unique()->constrained('landings')->cascadeOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->string('url', 1000);                          // la que se abre (la de Meta, sin los parámetros)
                $table->string('domain', 190)->nullable();             // el que se compra («nuviora.shop»)
                $table->string('state', 8)->default('off');            // up, failing, down u off
                $table->timestamp('failing_since')->nullable();        // el primer fallo, todavía sin avisar
                $table->timestamp('down_since')->nullable();
                $table->timestamp('recovered_at')->nullable();
                $table->timestamp('last_checked_at')->nullable();
                $table->timestamp('last_ok_at')->nullable();
                $table->timestamp('notified_down_at')->nullable();     // la última campanita (no se repite antes de 60 minutos)
                $table->string('last_error', 255)->nullable();         // por qué no abre, en palabras simples
                $table->timestamps();
                $table->index('state');
            });
        }

        if (!Schema::hasTable('store_domains')) {
            Schema::create('store_domains', function (Blueprint $table) {
                $table->id();
                $table->string('domain', 190)->unique();
                $table->date('expires_on')->nullable();                // la del registro, en hora de Venezuela
                $table->timestamp('checked_at')->nullable();
                $table->string('last_error', 255)->nullable();         // por qué no se pudo leer la fecha
                $table->timestamp('last_seen_at')->nullable();         // la última vez que una landing con campañas prendidas era de este dominio
                $table->json('reminded')->nullable();                  // los avisos ya dados, por fecha de vencimiento
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('landing_watch');
        Schema::dropIfExists('store_domains');
    }
};

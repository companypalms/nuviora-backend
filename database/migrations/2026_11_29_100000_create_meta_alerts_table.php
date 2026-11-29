<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `.189` (dueño, 2026-11-29: "avisarme si alguna campaña o ads ha sido bloqueado o restringido, al igual que una CP o BM"):
 * cada problema de Meta que el sistema vio al leer (un anuncio rechazado, una campaña con problemas, una cuenta
 * desactivada o sin pagar, la conexión caída), desde cuándo y cuándo se arregló. Se abre y se cierra solo con cada lectura
 * de cada 30 minutos; queda como historia. Y el motivo por el que Meta desactivó cada cuenta publicitaria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 120);                            // qué y dónde: "ad:240…:ad_rejected"
            $table->string('kind', 24);                                    // ad_rejected, ad_issues, …, token, bm (AlertRules::KINDS)
            $table->string('level', 8)->default('red');                    // red o amber
            $table->foreignId('meta_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('meta_ad_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('target_meta_id', 40)->nullable();              // el anuncio, conjunto, campaña o cuenta en Meta
            $table->string('campaign_meta_id', 32)->nullable();
            $table->string('name')->nullable();
            $table->text('reason')->nullable();                            // lo que dice Meta, cuando lo dice
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('notified_open_at')->nullable();            // la campanita, una sola vez
            $table->timestamp('notified_close_at')->nullable();
            $table->timestamps();
            $table->index(['fingerprint', 'closed_at']);
        });

        Schema::table('meta_ad_accounts', function (Blueprint $table) {
            $table->unsignedSmallInteger('disable_reason')->nullable()->after('account_status'); // por qué Meta la desactivó
        });
    }

    public function down(): void
    {
        Schema::table('meta_ad_accounts', function (Blueprint $table) {
            $table->dropColumn('disable_reason');
        });
        Schema::dropIfExists('meta_alerts');
    }
};

<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La checklist (dueño, 22/12/2026, paso 4 de PLAN-CALIDAD-DE-CREATIVOS): lo que se pidió y lo que contestó el editor de cada
 * archivo, y lo que le avisó a su líder. Solo agrega. La tabla va al final: si existe, las columnas también
 * (PieceChecks::ready).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('creative_piece_checks', function (Blueprint $table) {
            if (!Schema::hasColumn('creative_piece_checks', 'asked')) {
                $table->json('asked')->nullable()->after('kind'); // la orden de ese momento
            }
            if (!Schema::hasColumn('creative_piece_checks', 'points')) {
                $table->json('points')->nullable()->after('asked'); // {clave: {state: ok/note, reason}}
            }
        });
        // Lo que ya estaba subido antes de esta versión se entrega como siempre
        if (Schema::hasTable('settings') && Setting::get('meta.piece_checklist_since') === null) {
            Setting::set('meta.piece_checklist_since', now()->toIso8601String());
        }
        if (Schema::hasTable('creative_piece_alerts')) {
            return;
        }
        Schema::create('creative_piece_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('check_id')->constrained('creative_piece_checks')->cascadeOnDelete();
            $table->string('point', 20);
            $table->string('origin', 10)->default('self'); // self: lo avisó el propio editor
            $table->string('level', 10); // grave, amber
            $table->string('editor_reason', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_piece_alerts');
        Schema::table('creative_piece_checks', fn (Blueprint $table) => $table->dropColumn(['asked', 'points']));
    }
};

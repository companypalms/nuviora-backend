<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .213 (dueño, 05/12/2026, «apruebo»): tú corriges y el plan se adapta. Cada plan guarda los datos con los que se calculó
 * (comprimidos), así recalcular con los cambios del dueño es instantáneo y da siempre lo mismo. La versión que el dueño
 * aprueba es un plan hijo: con el plan del que nace y sus cambios. Solo se agrega: nada se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_forecasts', function (Blueprint $table) {
            $table->longText('input')->nullable()->after('settings');               // los datos del cálculo (gzip + base64)
            $table->unsignedBigInteger('parent_id')->nullable()->after('id');        // la versión del dueño nace de este plan
            $table->json('constraints')->nullable()->after('input');               // lo que cambió el dueño
            $table->index('parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_forecasts', function (Blueprint $table) {
            $table->dropIndex(['parent_id']);
            $table->dropColumn(['input', 'parent_id', 'constraints']);
        });
    }
};

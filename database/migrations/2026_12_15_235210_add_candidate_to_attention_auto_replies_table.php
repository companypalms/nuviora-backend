<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA en WhatsApp, etapa D (revisión del marcador): en attention_auto_replies, «le tocaba» (candidate). Se anota al decidir
 * cada mensaje: si su pedido era de los que la IA puede contestar sola (un pedido simple, a domicilio y pagando al recibir, de un
 * producto con ficha). El marcador del dueño compara lo que contestó sola solo con lo que le tocaba y pasó a una persona: un
 * pedido que ya iba en ruta, un lead o lo privado no se comparan (casi siempre se entregan y harían ver peor a la IA).
 * Solo agrega una columna al final, vacía (en MariaDB tarda un instante). No prende nada. El down() quita solo esa columna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attention_auto_replies') && !Schema::hasColumn('attention_auto_replies', 'candidate')) {
            Schema::table('attention_auto_replies', function (Blueprint $t) {
                $t->boolean('candidate')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attention_auto_replies') && Schema::hasColumn('attention_auto_replies', 'candidate')) {
            Schema::table('attention_auto_replies', fn (Blueprint $t) => $t->dropColumn('candidate'));
        }
    }
};

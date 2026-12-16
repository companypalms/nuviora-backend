<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA en WhatsApp, etapa E («La IA atiende a todos», también en horario, pero solo por tema; proyecto 4, ficha aprobada por el
 * dueño el 15/12/2026 con «apruebo todo»). Solo agrega columnas vacías:
 * - en attention_manual_items, «La IA lo atiende siempre» (always), tema por tema, con quién lo prendió y cuándo; lo medido antes
 *   de prenderlo (always_baseline: los pedidos que se cayeron, las quejas y los pases a una persona, para el freno); y la última
 *   vez que el freno lo apagó solo, con su porqué (always_brake_at, always_brake);
 * - en attention_auto_replies, de qué etapa es cada fila (scope): «night» (la etapa D, de noche) o «always» (la etapa E). Las
 *   filas de antes quedan vacías y cuentan como de noche.
 * El interruptor nace apagado en el código (ajuste «attention.always»): esta migración no prende nada. El código de antes no mira
 * nada de esto. El down() quita solo lo que agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attention_manual_items') && !Schema::hasColumn('attention_manual_items', 'always')) {
            Schema::table('attention_manual_items', function (Blueprint $t) {
                $t->boolean('always')->default(false);
                $t->unsignedBigInteger('always_by')->nullable();
                $t->timestamp('always_at')->nullable();
                $t->json('always_baseline')->nullable();
                $t->timestamp('always_brake_at')->nullable();
                $t->json('always_brake')->nullable();
            });
        }
        if (Schema::hasTable('attention_auto_replies') && !Schema::hasColumn('attention_auto_replies', 'scope')) {
            Schema::table('attention_auto_replies', function (Blueprint $t) {
                $t->string('scope', 8)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attention_auto_replies') && Schema::hasColumn('attention_auto_replies', 'scope')) {
            Schema::table('attention_auto_replies', fn (Blueprint $t) => $t->dropColumn('scope'));
        }
        if (Schema::hasTable('attention_manual_items') && Schema::hasColumn('attention_manual_items', 'always')) {
            Schema::table('attention_manual_items', fn (Blueprint $t) => $t->dropColumn(['always', 'always_by', 'always_at', 'always_baseline', 'always_brake_at', 'always_brake']));
        }
    }
};

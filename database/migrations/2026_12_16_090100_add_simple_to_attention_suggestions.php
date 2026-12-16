<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA en WhatsApp, etapa E (revisión): en attention_suggestions, si el pedido era simple cuando se pidió la sugerencia de la
 * etapa C (simple: a domicilio, paga al recibir, todavía sin trabajar, un solo producto, sin otro pedido abierto, sin el botón
 * ni pagos; lo mismo que la IA contestaría sola). La etapa E compara lo que contesta la IA con «lo de las vendedoras» solo en
 * pedidos parecidos: una pregunta de un pedido que ya iba en ruta casi siempre se entrega y haría ver peor a la IA. Las filas de
 * antes quedan vacías y no cuentan. Solo agrega una columna vacía: no prende nada y el código de antes no la mira. El down() la
 * quita.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attention_suggestions') && !Schema::hasColumn('attention_suggestions', 'simple')) {
            Schema::table('attention_suggestions', function (Blueprint $t) {
                $t->boolean('simple')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attention_suggestions') && Schema::hasColumn('attention_suggestions', 'simple')) {
            Schema::table('attention_suggestions', fn (Blueprint $t) => $t->dropColumn('simple'));
        }
    }
};

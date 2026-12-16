<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El chat en las landings, paso 2 (dueño, 15/12/2026, pregunta 4, la A): cada pedido del formulario guarda de qué lado de la
 * comparación venía la visita (chat_group: on = le salió el botón «¿Dudas?», off = no le salió; vacío = no se estaba midiendo:
 * con el chat apagado, con «todos» o en una prueba con ?nvf_chat=) y si ese visitante habló con el chat en ese producto
 * (chat_used). Con eso sale «¿Vende más con el chat?». Solo agrega dos columnas: el código de antes no las mira.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('storefront_orders', 'chat_group')) {
            Schema::table('storefront_orders', function (Blueprint $table) {
                $table->string('chat_group', 8)->nullable();          // on, off o vacío
                $table->boolean('chat_used')->default(false);         // tuvo al menos una respuesta del chat en ese producto
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('storefront_orders', 'chat_group')) {
            Schema::table('storefront_orders', function (Blueprint $table) {
                $table->dropColumn(['chat_group', 'chat_used']);
            });
        }
    }
};

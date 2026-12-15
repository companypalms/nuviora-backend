<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El chat en las landings, paso 1 (dueño, 15/12/2026; hallazgo `ia-3`, la parte del chat): cada respuesta guarda también
 * cuántos de sus tokens de entrada OpenAI reutilizó (los cobra más barato), para saber lo que cuesta cada conversación y el
 * día. Solo agrega una columna que puede quedar vacía: el código de antes no la mira.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('store_chat_messages', 'cached_tokens')) {
            return;
        }
        Schema::table('store_chat_messages', function (Blueprint $table) {
            $table->unsignedInteger('cached_tokens')->nullable()->after('input_tokens'); // de los de entrada, los reutilizados
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('store_chat_messages', 'cached_tokens')) {
            Schema::table('store_chat_messages', function (Blueprint $table) {
                $table->dropColumn('cached_tokens');
            });
        }
    }
};

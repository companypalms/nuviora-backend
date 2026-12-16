<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El chat en las landings, paso 3 (dueño, 15/12/2026, pregunta 2, la A: «Guarda el WhatsApp del cliente… y el sistema le
 * escribe solo con una plantilla de Meta; lo atiende la vendedora del turno»): en cada cliente «Por contactar», cómo va el
 * mensaje del sistema (StoreChat\StoreChatWhatsapp): por escribirle, se le escribió, tenía un pedido abierto, ya se le había
 * escrito ese día o no salió (con el motivo); cuándo; y su cliente del CRM (para saber si contestó). Solo agrega columnas que
 * pueden quedar vacías: el código de antes no las mira.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_chat_callbacks', function (Blueprint $table) {
            $table->string('wa_status', 12)->nullable();    // waiting, sent, order, joined o failed (vacío: lo atiende el dueño, como antes)
            $table->timestamp('wa_sent_at')->nullable();    // cuándo se le escribió (o se dejó la nota)
            $table->string('wa_error', 300)->nullable();    // por qué no salió
            $table->unsignedBigInteger('client_id')->nullable(); // el cliente del CRM al que se le escribió
            $table->index(['wa_status', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('store_chat_callbacks', function (Blueprint $table) {
            $table->dropIndex(['wa_status', 'status']);
            $table->dropColumn(['wa_status', 'wa_sent_at', 'wa_error', 'client_id']);
        });
    }
};

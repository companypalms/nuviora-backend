<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `.197` (dueño, 2026-12-03: "el sistema está lento"): el WhatsApp CRM busca el último mensaje de cada cliente
 * (¿escribió él o nosotros?) con `ORDER BY sent_at DESC, id DESC LIMIT 1` por cliente. Con solo el índice de `client_id`
 * leía y ordenaba todos sus mensajes, cliente por cliente (408.725 mensajes en producción): consultas de más de 10 s.
 * Con este índice va directo al último. Solo agrega; la tabla sigue funcionando mientras se crea.
 * Ojo al deshacerlo: la base de datos usa este índice para la llave de `client_id` (quita el suyo propio), así que antes
 * de borrarlo se vuelve a poner uno solo de `client_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('whatsapp_messages', 'wa_messages_client_sent_idx')) {
            return;
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->index(['client_id', 'sent_at', 'id'], 'wa_messages_client_sent_idx');
        });
    }

    public function down(): void
    {
        if (!Schema::hasIndex('whatsapp_messages', 'wa_messages_client_sent_idx')) {
            return;
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            if (!Schema::hasIndex('whatsapp_messages', ['client_id'])) {
                $table->index('client_id', 'whatsapp_messages_client_id_foreign');
            }
            $table->dropIndex('wa_messages_client_sent_idx');
        });
    }
};

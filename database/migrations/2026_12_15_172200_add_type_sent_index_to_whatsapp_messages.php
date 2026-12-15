<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Métricas de WhatsApp en el panel (whatsapp-11 y n8n-11; dueño, 14/12/2026). El Panel del dueño › «WhatsApp» y el «Tiempo de
 * respuesta en WhatsApp» de Equipo leen, por período, los mensajes de los clientes (incoming_message) y los automáticos
 * (outgoing_automated_message). Con este índice la base va directo a los de esas fechas sin recorrer toda la tabla (unos
 * 450 mil mensajes en producción). Los de la .197 y la .240 (por cliente) no se tocan.
 *
 * Solo agrega un índice: no crea ni cambia columnas ni toca datos. En MariaDB 11.8 la tabla sigue funcionando mientras se crea
 * (tarda segundos). Si se corre otra vez no hace nada. El down() solo quita este índice.
 */
return new class extends Migration
{
    private const INDEX = 'wa_messages_type_sent_idx';

    public function up(): void
    {
        if (!Schema::hasTable('whatsapp_messages') || Schema::hasIndex('whatsapp_messages', self::INDEX)) {
            return;
        }
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->index(['message_type', 'sent_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('whatsapp_messages') || !Schema::hasIndex('whatsapp_messages', self::INDEX)) {
            return;
        }
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};

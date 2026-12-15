<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chats de WhatsApp (plan `.232`, whatsapp-16; dueño, 14/12/2026: «persona contra automático»). Las pestañas de «WhatsApp CRM»
 * buscan el último mensaje QUE CUENTA de cada cliente (del cliente, o de una persona nuestra: WhatsappMessage::countsForBucket)
 * con `ORDER BY sent_at DESC, id DESC LIMIT 1`. Con este índice la base lo encuentra sin leer la tabla (unos 400 mil mensajes
 * en producción): trae también is_from_client y message_type. El índice de la .197 (wa_messages_client_sent_idx) no se toca.
 * Solo agrega; la tabla sigue funcionando mientras se crea (tarda un rato: se publica fuera del horario).
 */
return new class extends Migration
{
    private const INDEX = 'wa_messages_client_sent_kind_idx';

    public function up(): void
    {
        if (Schema::hasIndex('whatsapp_messages', self::INDEX)) {
            return;
        }
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->index(['client_id', 'sent_at', 'id', 'is_from_client', 'message_type'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (!Schema::hasIndex('whatsapp_messages', self::INDEX)) {
            return;
        }
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            // como en la .197: la llave de client_id necesita un índice que empiece por client_id
            if (!Schema::hasIndex('whatsapp_messages', 'wa_messages_client_sent_idx') && !Schema::hasIndex('whatsapp_messages', ['client_id'])) {
                $table->index('client_id', 'whatsapp_messages_client_id_foreign');
            }
            $table->dropIndex(self::INDEX);
        });
    }
};

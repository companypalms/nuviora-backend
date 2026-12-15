<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chats de WhatsApp (plan `.232`, whatsapp-1 y whatsapp-2; dueño, 14/12/2026). `clients.chat_agent_id` = la dueña del chat
 * puesta a mano («Reasignar Agente» con el pedido cerrado) o por reemplazo (el cliente de una vendedora desactivada que
 * escribe). Vacía = el chat sigue al último pedido con vendedora, como siempre (WhatsApp\ChatOwner). Un pedido nuevo con
 * vendedora, o un cambio de vendedora de un pedido, la vuelve a vaciar (OrderObserver): el chat vuelve a seguir al pedido.
 * Además, un índice en `clients.last_whatsapp_received_at` para el reparto al abrir (los que escribieron en las últimas 72 h).
 *
 * Solo agrega. Ojo al publicar: la llave foránea hace que MariaDB 11.8 copie la tabla clients, y mientras tanto esperan las
 * escrituras en clients (la hora del último mensaje que entra; Meta reintenta). Es poco tiempo: se publica fuera del horario
 * y nunca a las 8:00. Si se corre otra vez no hace nada. El down() borra lo que creó (solo para uso local).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('clients', 'chat_agent_id')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->unsignedBigInteger('chat_agent_id')->nullable()->after('agent_id');
                // primero el índice: así la llave lo usa y la base no crea otro igual
                $table->index('chat_agent_id', 'clients_chat_agent_id_idx');
                $table->foreign('chat_agent_id', 'clients_chat_agent_id_foreign')->references('id')->on('users')->nullOnDelete();
            });
        }
        if (!Schema::hasIndex('clients', 'clients_last_wa_received_idx')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->index('last_whatsapp_received_at', 'clients_last_wa_received_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('clients', 'clients_last_wa_received_idx')) {
            Schema::table('clients', fn (Blueprint $table) => $table->dropIndex('clients_last_wa_received_idx'));
        }
        if (Schema::hasColumn('clients', 'chat_agent_id')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->dropForeign('clients_chat_agent_id_foreign');
                $table->dropIndex('clients_chat_agent_id_idx');
                $table->dropColumn('chat_agent_id');
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chats de WhatsApp (plan `.232`, whatsapp-1 y whatsapp-2; dueño, 14/12/2026). Cada vez que un chat cambia de dueña sin que
 * cambie un pedido, queda una fila: de quién, a quién, quién lo hizo y el motivo (WhatsApp\ChatOwner::reasonFor, una sola
 * definición):
 * - `lead`: un lead sin pedidos con vendedora que escribió con la tienda abierta y recibió una por turnos;
 * - `opening`: lo mismo, pero repartido al abrir (escribió con todo cerrado: whatsapp:repartir-leads);
 * - `deactivated`: tenía una dueña de verdad (un pedido con vendedora o el chat dado a mano) y esa cuenta está desactivada;
 * - `manual`: «Reasignar Agente» (Admin o Gerente).
 * La línea de la líder en «Mi grupo» cuenta los `opening` de hoy. Solo agrega; si se corre otra vez no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_chat_handoffs')) {
            return;
        }
        Schema::create('whatsapp_chat_handoffs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id')->index();
            $table->unsignedBigInteger('from_agent_id')->nullable();
            $table->unsignedBigInteger('to_agent_id')->index();
            $table->string('reason', 20);
            $table->unsignedBigInteger('by_user_id')->nullable();
            $table->timestamps();
            $table->index(['reason', 'created_at'], 'wa_handoffs_reason_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_chat_handoffs');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El formulario sin terminar, la 5B (dueño 15/12/2026): los teléfonos que no quieren más estos mensajes. Entra quien toca «No,
 * gracias» en uno de los mensajes del formulario sin terminar (boton) o quien tiene el marketing de las empresas bloqueado en
 * WhatsApp (Meta lo avisa con el error 131050: meta_131050). A esos teléfonos nunca más les sale un mensaje del formulario sin
 * terminar, aunque vuelvan a dejar otro formulario. Solo los últimos 10 dígitos (como se reconoce a un cliente en todo el
 * sistema), sin nombre. El borrador del que vino queda anotado para los números del freno.
 * Solo agrega: al volver atrás el código, la tabla se queda sin uso.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('whatsapp_opt_outs')) {
            Schema::create('whatsapp_opt_outs', function (Blueprint $table) {
                $table->id();
                $table->string('phone_last10', 10)->unique();
                $table->string('source', 16);                               // boton, meta_131050
                $table->unsignedBigInteger('draft_id')->nullable()->index(); // storefront_drafts.id (sin llave: los borradores se quedan)
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_opt_outs');
    }
};

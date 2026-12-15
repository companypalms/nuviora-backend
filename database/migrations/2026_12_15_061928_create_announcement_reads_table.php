<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `.225` «Novedades» (dueño, 15/12/2026: «quiero que en su perfil, apenas ellas entran el día de hoy, les aparezca un pop-up
 * bien estético, bien bonito… que sea un lenguaje de decidimos hacer estos cambios para ayudarte como agencia a hacer tu
 * trabajo un poco más fácil»): quién leyó cada aviso de novedades y cuándo. Cada aviso tiene su clave («novedades-224»); su
 * contenido vive en el panel (src/components/announcements). Una fila por persona y aviso: el aviso sale una sola vez, y el
 * dueño ve en Configuración › «Usuarios» cuándo lo leyó cada agencia.
 *
 * Solo agrega una tabla nueva: al volver atrás el código, se queda sin molestar. Se revisa antes, para que se pueda correr dos
 * veces. Sirve igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('announcement_reads')) {
            return;
        }
        Schema::create('announcement_reads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('key', 64);              // la clave del aviso: «novedades-224»
            $table->timestamp('read_at')->nullable(); // cuándo tocó «Entendido» (hora de Venezuela, como todo el sistema)
            $table->unique(['user_id', 'key']);     // una sola vez por persona y aviso
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_reads');
    }
};

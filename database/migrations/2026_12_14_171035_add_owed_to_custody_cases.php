<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión de la `.224` «Lo que el motorizado no ha devuelto» (dueño, 14/12/2026: «no le deja de aparecer el aviso a la
 * agencia hasta que el motorizado regrese el producto»; «que nunca pase por alto eso»). Cuando un pedido con su pieza «Por
 * devolver» se vuelve a mandar, el sistema usa esa misma pieza (reclaim) y el caso se cierra, aunque la agencia nunca
 * confirmó que el motorizado la trajo. El stock sigue igual; lo nuevo es la marca de lo que el motorizado todavía debe:
 *
 * - owed_qty / owed_at: cuántas piezas el pedido volvió a usar sin que la agencia las confirmara, y cuándo.
 * - owed_state: open (la barra le pregunta a la agencia «¿ya te la trajo?»), missing (además falta una pieza: el pedido
 *   salió con otro motorizado o la soltó sin volver a salir; la decide el dueño) o closed.
 * - owed_note: por qué falta, en palabras («Volvió a salir con María»); owed_rider: con qué otro motorizado salió (María);
 *   owed_missing_at: desde cuándo falta.
 * - owed_closed_at / owed_closed_by / owed_closed_how: quién la cerró y cómo (brought: la agencia, «Sí, ya la trajo»;
 *   same_rider: volvió a salir o se entregó con el mismo motorizado; owner: el dueño).
 *
 * Solo agrega columnas (vacías o en 0): al volver atrás el código, se quedan. Cada columna se revisa antes, para que se pueda
 * correr dos veces y en las pruebas (sqlite) que arman solo algunas tablas. Sin «after»: en MariaDB 11.8 y en sqlite van al
 * final de la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custody_cases') || Schema::hasColumn('custody_cases', 'owed_state')) {
            return;
        }
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->unsignedInteger('owed_qty')->default(0);            // piezas que el pedido volvió a usar sin que la agencia las confirmara
            $table->timestamp('owed_at')->nullable();                   // cuándo (el reclaim)
            $table->string('owed_state', 12)->nullable()->index();      // open, missing o closed
            $table->string('owed_note', 160)->nullable();               // por qué falta: «Volvió a salir con María»
            $table->string('owed_rider', 80)->nullable();               // el otro motorizado con el que salió (María)
            $table->timestamp('owed_missing_at')->nullable();           // desde cuándo falta
            $table->timestamp('owed_closed_at')->nullable();
            $table->unsignedBigInteger('owed_closed_by')->nullable();
            $table->string('owed_closed_how', 16)->nullable();          // brought, same_rider u owner
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('custody_cases') || !Schema::hasColumn('custody_cases', 'owed_state')) {
            return;
        }
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->dropIndex(['owed_state']);
            $table->dropColumn(['owed_qty', 'owed_at', 'owed_state', 'owed_note', 'owed_rider', 'owed_missing_at', 'owed_closed_at', 'owed_closed_by', 'owed_closed_how']);
        });
    }
};

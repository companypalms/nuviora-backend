<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1S2 (dueño, 15/12/2026: aprobó hacer todo lo que falta del estudio de seguridad con las opciones recomendadas). Dos cosas
 * del estudio `ESTUDIO-SEGURIDAD-INVENTARIO-MOTORIZADOS-14-12-2026.md`:
 *
 * P1 (pregunta 35 de `trabajo/PENDIENTES.md`): la pieza en «Falta» (el pedido salió con otro motorizado y el primero todavía
 * tiene la suya, o «No ha vuelto» de la S1) ya no se sigue contando en el estante: se aparta (pasa a revisión en la agencia,
 * no se vende) hasta que decida el dueño («Apareció», «Pérdida», «Descontar a la agencia» o «Esperar»).
 * - owed_held: cuántas piezas apartó la «Falta» (en revisión). owed_held_at: cuándo se apartó (o se intentó, si el estante
 *   no tenía: así la tarea de cada 15 minutos no lo intenta otra vez).
 * - owed_wait_until: «Esperar» del dueño en una «Falta» (le vuelve a salir en 2 días).
 *
 * S2 («Lo perdido y lo dañado no se cierran solos»): «Llegó dañada» pide una foto y lo decide el dueño.
 * - damaged_at: cuándo la agencia la confirmó dañada (el caso sigue abierto, «lo decide el dueño»).
 * - photo_path / photo_at: la foto que subió la agencia (de la pieza dañada, o de la pieza que se retiró en un cambio), en la
 *   carpeta privada del servidor (disco «local»); solo la ve el dueño.
 *
 * Solo agrega columnas (vacías o en 0): al volver atrás el código, se quedan. Cada columna se revisa antes, para que se pueda
 * correr dos veces y en las pruebas (sqlite) que arman solo algunas tablas. Sin «after»: en MariaDB 11.8 y en sqlite van al
 * final de la tabla. No mueve stock: lo que ya estaba en «Falta» al publicar lo aparta la tarea de cada 15 minutos
 * (custody:tick).
 */
return new class extends Migration
{
    /** columna => cómo se crea */
    private function columns(): array
    {
        return [
            'owed_held' => fn (Blueprint $t) => $t->unsignedInteger('owed_held')->default(0),
            'owed_held_at' => fn (Blueprint $t) => $t->timestamp('owed_held_at')->nullable(),
            'owed_wait_until' => fn (Blueprint $t) => $t->timestamp('owed_wait_until')->nullable(),
            'damaged_at' => fn (Blueprint $t) => $t->timestamp('damaged_at')->nullable(),
            'photo_path' => fn (Blueprint $t) => $t->string('photo_path', 255)->nullable(),
            'photo_at' => fn (Blueprint $t) => $t->timestamp('photo_at')->nullable(),
        ];
    }

    public function up(): void
    {
        if (!Schema::hasTable('custody_cases')) {
            return;
        }
        foreach ($this->columns() as $name => $make) {
            if (!Schema::hasColumn('custody_cases', $name)) {
                Schema::table('custody_cases', fn (Blueprint $table) => $make($table));
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('custody_cases')) {
            return;
        }
        foreach (array_keys($this->columns()) as $name) {
            if (Schema::hasColumn('custody_cases', $name)) {
                Schema::table('custody_cases', fn (Blueprint $table) => $table->dropColumn($name));
            }
        }
    }
};

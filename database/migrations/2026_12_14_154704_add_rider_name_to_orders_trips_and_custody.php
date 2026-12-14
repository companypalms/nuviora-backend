<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `.224` «Lo que el motorizado no ha devuelto» (dueño, 14/12/2026, aprobado con el motorizado OBLIGATORIO para la agencia:
 * «debe ser algo muy utilizable, muy fácil de entender, muy visible, que el motorizado no ha devuelto»). Los motorizados de
 * las agencias no son usuarios del sistema (deliverer_id queda vacío, hallazgo inventario-17): la agencia escribe o elige su
 * nombre en cada salida. Se guarda en el pedido (el motorizado actual y cuándo se anotó), en la carrera y, al abrirse, una
 * copia en el caso «Por devolver» (así el que debe la pieza no cambia si después lo despacha otro).
 *
 * Solo agrega columnas (vacías): al volver atrás el código, se quedan. Cada tabla y columna se revisa antes, para que se pueda
 * correr dos veces y en las pruebas (sqlite) que arman solo algunas tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'rider_name')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('rider_name', 80)->nullable()->after('deliverer_id');   // el motorizado de la agencia que lo lleva (o lo llevó)
                $table->timestamp('rider_at')->nullable()->after('rider_name');       // cuándo se anotó (la lista de la agencia: 90 días)
            });
        }
        if (Schema::hasTable('agency_trips') && !Schema::hasColumn('agency_trips', 'rider_name')) {
            Schema::table('agency_trips', function (Blueprint $table) {
                $table->string('rider_name', 80)->nullable()->after('deliverer_id');   // el motorizado de esa carrera
            });
        }
        if (Schema::hasTable('custody_cases') && !Schema::hasColumn('custody_cases', 'rider_name')) {
            Schema::table('custody_cases', function (Blueprint $table) {
                $table->string('rider_name', 80)->nullable()->after('agency_id');      // quién tenía la pieza al abrirse el caso
            });
        }
    }

    public function down(): void
    {
        foreach (['orders' => ['rider_name', 'rider_at'], 'agency_trips' => ['rider_name'], 'custody_cases' => ['rider_name']] as $table => $columns) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $columns[0])) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($columns));
            }
        }
    }
};

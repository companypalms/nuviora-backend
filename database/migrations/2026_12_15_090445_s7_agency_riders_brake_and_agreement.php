<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 «Sin devolver, no sale», lo que faltaba de la S6 «El motorizado de cada salida» y el acuerdo de la S3 (estudio de la
 * seguridad del inventario, aprobado por el dueño el 15/12/2026 con las opciones recomendadas: «dame la versión ya con los
 * interruptores encendidos para yo no tener que hacer mucho»).
 *
 * - agency_riders: «Mis motorizados» de cada agencia, con nombre y teléfono (no tienen cuenta ni contraseña). phone_key son
 *   los últimos 10 dígitos: el mismo teléfono en otra agencia (o con otro nombre) se marca como dudoso, y el freno de la S7
 *   sigue al teléfono, no al nombre. Quitar uno de la lista no lo borra (removed_at): su historia sigue contando.
 * - agency_rider_events: lo que pasa con cada motorizado: «Pedir permiso» de la agencia (ask), «Dejar salir hoy» del dueño
 *   (pass), el aviso de que una pieza dejó de frenar porque espera al dueño más de 48 horas (lapsed) y los cambios de nombre o
 *   teléfono (edit).
 * - agency_agreements: el acuerdo de la agencia (S3), con quién, cuándo y qué eligió («Acepto», «Lo hablo con el dueño» o
 *   «Aceptado por teléfono» del dueño), y una copia del texto que aceptó.
 * - agency_rider_id (vacío) en orders, agency_trips y custody_cases: qué motorizado de la lista llevaba cada salida (junto al
 *   nombre de la .224, que se queda). Columnas que aceptan vacío y sin índice: instantáneas en el MariaDB 11.8 de producción.
 * - Los ajustes, como pidió el dueño: la lista con teléfono encendida al publicar (riders.list_on_at = ahora) y el freno de la
 *   S7 con su fecha guardada, dos semanas después de publicar (riders.brake_from), para que las agencias carguen sus
 *   motorizados antes. El dueño lo puede encender antes o apagar en «Piezas en la calle».
 *
 * Solo agrega tablas, columnas y ajustes. Se revisa antes de crear: se puede correr dos veces, y en las pruebas (sqlite) que
 * arman solo algunas tablas. Volver atrás quita lo que esta migración creó.
 */
return new class extends Migration
{
    private const LIST_ON = 'riders.list_on_at';

    private const BRAKE_FROM = 'riders.brake_from';

    /** S7: el freno se enciende solo a los 14 días de publicar. */
    private const BRAKE_DAYS = 14;

    public function up(): void
    {
        if (!Schema::hasTable('agency_riders')) {
            Schema::create('agency_riders', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agency_id')->index();        // la agencia (un usuario con el rol Agencia)
                $table->string('name', 80);                              // como lo escribió la agencia (limpio: AgencyRiders::clean)
                $table->string('phone', 30);                             // «0414-1234567»
                $table->string('phone_key', 15)->index();                // los últimos 10 dígitos: el mismo teléfono es el mismo motorizado
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('removed_at')->nullable();             // la agencia lo quitó de su lista (su historia sigue contando)
                $table->unsignedBigInteger('removed_by')->nullable();
                $table->string('flag', 300)->nullable();                 // por qué es dudoso (el dueño lo ve en «Piezas en la calle»)
                $table->timestamp('flagged_at')->nullable();
                $table->timestamp('reviewed_at')->nullable();            // el dueño tocó «Ya lo revisé»
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('agency_rider_events')) {
            Schema::create('agency_rider_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agency_rider_id')->nullable()->index();
                $table->unsignedBigInteger('agency_id')->nullable()->index();
                $table->string('kind', 10);                              // ask, pass, lapsed, edit
                $table->string('reason', 300)->nullable();               // el motivo (pedir permiso, dejar salir) o el aviso
                $table->unsignedBigInteger('user_id')->nullable();       // quién lo hizo
                $table->date('pass_date')->nullable();                   // «Dejar salir hoy»: el día que vale (hora de Venezuela)
                $table->unsignedBigInteger('case_id')->nullable()->index(); // lapsed: la pieza que dejó de frenar
                $table->timestamp('answered_at')->nullable();            // ask: el dueño lo dejó salir
                $table->unsignedBigInteger('answered_by')->nullable();
                $table->text('data')->nullable();                        // edit: el nombre y el teléfono de antes
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('agency_agreements')) {
            Schema::create('agency_agreements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agency_id')->index();
                $table->string('version', 32);                           // qué texto («acuerdo-agencia-1»)
                $table->string('answer', 8);                             // accept, talk (lo hablo con el dueño), phone (aceptado por teléfono)
                $table->string('name', 80)->nullable();                  // quién acepta, como lo escribió
                $table->string('note', 500)->nullable();                 // la nota del dueño («Aceptado por teléfono»)
                $table->unsignedBigInteger('user_id')->nullable();       // la cuenta que tocó el botón
                $table->text('text')->nullable();                        // una copia del texto que aceptó
                $table->timestamp('answered_at')->nullable();
                $table->timestamps();
            });
        }

        foreach (['orders', 'agency_trips', 'custody_cases'] as $name) {
            if (Schema::hasTable($name) && !Schema::hasColumn($name, 'agency_rider_id')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->unsignedBigInteger('agency_rider_id')->nullable(); // S6: el motorizado de la lista «Mis motorizados»
                });
            }
        }

        if (Schema::hasTable('settings')) {
            $now = now();
            if (!DB::table('settings')->where('key', self::LIST_ON)->exists()) {
                DB::table('settings')->insert(['key' => self::LIST_ON, 'value' => $now->format('Y-m-d H:i:s'), 'created_at' => $now, 'updated_at' => $now]);
            }
            if (!DB::table('settings')->where('key', self::BRAKE_FROM)->exists()) {
                DB::table('settings')->insert(['key' => self::BRAKE_FROM, 'value' => $now->copy()->addDays(self::BRAKE_DAYS)->format('Y-m-d H:i:s'),
                    'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('settings')) {
            DB::table('settings')->whereIn('key', [self::LIST_ON, self::BRAKE_FROM])->delete();
        }
        foreach (['orders', 'agency_trips', 'custody_cases'] as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'agency_rider_id')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('agency_rider_id'));
            }
        }
        Schema::dropIfExists('agency_agreements');
        Schema::dropIfExists('agency_rider_events');
        Schema::dropIfExists('agency_riders');
    }
};

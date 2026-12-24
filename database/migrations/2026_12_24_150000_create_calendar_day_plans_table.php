<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Tu día», la prioridad libre (dueño, 24/12/2026: «una tarea urgente yo la debería poder pasar a alta o normal»):
 * - calendar_day_plans: la prioridad y el lugar que una cosa tiene «solo hoy». Una fila por cosa y por día: "date" es el día en
 *   que vale y "occurs_on" el que le tocaba (una atrasada es de antes). Pasado ese día no cuenta.
 * - calendar_item_plans.keep_late: «siempre»: también atrasada, o cuando ya es su hora, se queda en la prioridad que puso el
 *   dueño (sin esto pasa sola a Urgente, como hasta ahora).
 * Solo agrega: volver atrás el código no rompe nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_day_plans', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('item_key', 60);
            $table->date('occurs_on');
            $table->string('priority', 8);                    // urgente | alta | normal | baja
            $table->unsignedInteger('rank')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['date', 'item_key', 'occurs_on'], 'calendar_day_plans_unique');
        });
        Schema::table('calendar_item_plans', function (Blueprint $table) {
            $table->boolean('keep_late')->default(false)->after('rank');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_day_plans');
        Schema::table('calendar_item_plans', fn (Blueprint $table) => $table->dropColumn('keep_late'));
    }
};

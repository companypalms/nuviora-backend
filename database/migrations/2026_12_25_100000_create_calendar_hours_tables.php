<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Tu día» por horas (dueño, 24/12/2026: «necesito poder colocar que quiero que cierta tarea se haga a cierta hora todos los
 * días, o de lunes a viernes, o los lunes, miércoles y viernes… varias tareas en un mismo bloque de horas… con alarmas»):
 * - calendar_hours: la hora, los minutos, la prioridad y la alarma de una cosa «siempre» (weekday 0) o «todos los lunes»
 *   (weekday 1 a 7). La hora de siempre de una nota sigue en calendar_notes.time, y su prioridad y sus minutos de siempre,
 *   en calendar_item_plans.
 * - calendar_day_hours: lo mismo para un solo día. "occurs_on" es el día que le tocaba, "date" el día en que vale (una
 *   atrasada que se hace hoy, o una nota que se pasó a otro día: "moved").
 * - calendar_blocks: las que van juntas y se hace una o la otra (item_keys en orden, unidas). Sin fila, se hacen a la vez.
 * "start" son los minutos desde la medianoche en la hora del dueño; -1 es «sin hora» y null, «como diga lo de arriba».
 * Solo agrega: volver atrás el código no rompe nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_hours', function (Blueprint $table) {
            $table->id();
            $table->string('item_key', 60);
            $table->unsignedTinyInteger('weekday')->default(0);
            $table->smallInteger('start')->nullable();
            $table->unsignedSmallInteger('minutes')->nullable();
            $table->string('priority', 8)->nullable();
            $table->string('alarm', 8)->nullable();           // both | end | none
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['item_key', 'weekday']);
        });
        Schema::create('calendar_day_hours', function (Blueprint $table) {
            $table->id();
            $table->string('item_key', 60);
            $table->date('occurs_on');
            $table->date('date')->index();
            $table->boolean('moved')->default(false);
            $table->smallInteger('start')->nullable();
            $table->unsignedSmallInteger('minutes')->nullable();
            $table->string('alarm', 8)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['item_key', 'occurs_on']);
        });
        Schema::create('calendar_blocks', function (Blueprint $table) {
            $table->id();
            $table->char('hash', 40)->unique();
            $table->text('item_keys');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_blocks');
        Schema::dropIfExists('calendar_day_hours');
        Schema::dropIfExists('calendar_hours');
    }
};

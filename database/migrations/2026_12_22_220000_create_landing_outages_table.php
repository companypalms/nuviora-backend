<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Por qué no abrió cada landing (dueño, 22/12/2026: el aviso decía «no abren 5» y, al mirar, todas abrían; el motivo ya no
 * estaba en ningún lado, porque landing_watch lo borra cuando la landing vuelve a abrir). Solo agrega una tabla: una fila por
 * cada vez que una landing deja de abrir, desde el primer fallo hasta que vuelve. La escribe Storefront\StoreWatch y guarda 90 días.
 * Si ya existe, no hace nada. down() la borra solo si alguien lo corre a mano.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('landing_outages')) {
            return;
        }
        Schema::create('landing_outages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landing_id')->constrained('landings')->cascadeOnDelete();
            $table->string('url', 1000);
            $table->timestamp('failed_at')->nullable();       // el primer fallo
            $table->timestamp('confirmed_at')->nullable();    // la vuelta siguiente tampoco abrió: se avisó (vacío = un tropiezo)
            $table->timestamp('ended_at')->nullable();        // volvió a abrir, o se apagaron sus anuncios
            $table->string('reason', 255);                    // el último motivo, en palabras simples
            $table->json('reasons');                          // cada motivo distinto: [{at, reason, detail}]
            $table->timestamps();
            $table->index(['landing_id', 'ended_at']);
            $table->index('failed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landing_outages');
    }
};

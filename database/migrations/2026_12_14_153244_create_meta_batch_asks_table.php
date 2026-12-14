<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `.224` (meta-ads-3; dueño, 14/12/2026: "pedir el batch urgente también en testeo, sin stock o sin ficha; si no se puede, la
 * misión dice por qué y no cuenta los 3 días; los días desde que el pedido existe en la cola del líder"): el pedido urgente de
 * la escalera de cada campaña. 'asked': está en la cola del líder (con su batch y desde cuándo); 'blocked': no se pudo pedir
 * (por qué, el último día que se vio así y desde cuándo sigue así, para el tope de «Reglas»). Una fila se cierra (closed_on)
 * cuando su batch entra a la campaña, la campaña se pausa o vuelve a vender debajo del BE. Solo crea esta tabla: al volver
 * atrás el código, queda sin uso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_batch_asks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->index();
            $table->string('campaign_meta_id', 64);
            $table->string('city', 120)->nullable();
            $table->string('status', 16);                                   // asked | blocked
            $table->unsignedBigInteger('creative_batch_id')->nullable();    // el batch que cubre el pedido
            $table->date('asked_on')->nullable();                           // el día en que el pedido está en la cola del líder
            $table->string('blocked_reason', 255)->nullable();
            $table->date('blocked_on')->nullable();                         // el último día en que se vio bloqueado
            $table->date('blocked_since')->nullable();                      // desde cuándo sigue bloqueado sin interrupción (el tope)
            $table->date('closed_on')->nullable();
            $table->timestamps();
            $table->index(['campaign_meta_id', 'closed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_batch_asks');
    }
};

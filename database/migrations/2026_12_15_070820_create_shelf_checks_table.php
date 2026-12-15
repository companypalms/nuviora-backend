<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S10 «La agencia firma lo que recibe y cuenta a ciegas» (dueño, 15/12/2026: «Primero quiero que hagamos todo lo que acabas
 * de decir porque me parece excelente todo lo que falta por hacer. Entonces vamos a hacerlo ya»): la pregunta de un número.
 * Algunos «Llegó» de una devolución (1 de cada 5, y siempre en los productos nuevos) le preguntan a la agencia «¿Cuántas
 * Wake Easy tienes ahora en el estante?», sin mostrarle el número del sistema. Una fila por pregunta: a quién, de qué
 * producto, qué respondió, qué debería haber (la agencia no lo ve) y el conteo corto que se abrió si no cuadró. Las reglas,
 * en Inventory\ShelfChecks.
 *
 * Solo agrega una tabla nueva: al volver atrás el código, se queda sin molestar. Se revisa antes, para que se pueda correr dos
 * veces. Sirve igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shelf_checks')) {
            return;
        }
        Schema::create('shelf_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agency_id')->index();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();      // la talla de la pieza que llegó (sin talla: el producto entero)
            $table->unsignedBigInteger('case_id')->nullable();         // el «Llegó» que la hizo salir
            $table->string('reason', 10)->default('random');           // new (producto nuevo: siempre) o random (1 de cada 5)
            // pending, ok (cuadró), off (no cuadró), skipped («No puedo contar ahora»), unsure (cuadra si lo que puede andar en la calle
            // o una recepción sin firmar no estaba: no se sabe) o cancelled (se deshizo el «Llegó» o se apagó la agencia)
            $table->string('status', 10)->default('pending')->index();
            $table->integer('answer')->nullable();                     // lo que dijo la agencia
            $table->integer('expected')->nullable();                   // lo que debería haber en el estante al responder (la agencia no lo ve)
            $table->timestamp('answered_at')->nullable();
            $table->unsignedBigInteger('answered_by')->nullable();
            $table->string('answer_ip', 45)->nullable();
            $table->unsignedBigInteger('count_id')->nullable();        // el conteo corto que se abrió si no cuadró
            $table->string('note', 500)->nullable();                   // lo que lee el dueño: las piezas dudosas («#55600 en Novedades»)
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shelf_checks');
    }
};

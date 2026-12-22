<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La ciudad del cliente en una encomienda que salió de otra ciudad porque en la suya no había (dueño, 22/12/2026: «Sí, cuéntalas
 * en la ciudad del cliente»): orders.courier_from_city_id. Con ella, el pedido cuenta en los números en la ciudad cuya campaña lo
 * trajo (CourierZone::financeCity); vacía, en «Resto de Venezuela», como siempre. SOLO AGREGA una columna nula, sin índice: el
 * código de antes no la mira, así que volver atrás el código es seguro. Si ya está, no la toca.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'courier_from_city_id')) {
            Schema::table('orders', fn (Blueprint $t) => $t->unsignedBigInteger('courier_from_city_id')->nullable());
        }
    }

    public function down(): void
    {
        // Solo agrega: volver atrás el código es seguro con la columna puesta (CLAUDE.md, ciclo seguro › 7: nunca borrar columnas)
    }
};

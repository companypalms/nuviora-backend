<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El formulario en 2 pasos, paso 2C (dueño, 21/12/2026): el borrador del formulario sin terminar marca «llegó al pago»
 * (storefront_drafts.payment). Guarda SOLO la forma de pago con la que llegó a ver la cuenta (hoy, «pago_movil»): nunca la foto
 * ni el teléfono del pago. Es la misma columna que el G4 del M1a/M1b (PLAN-PAGO-ANTICIPADO-LISTO) pedía «si se hace».
 * SOLO AGREGA una columna nula al final, sin índice: el código de antes no la mira, así que volver atrás el código es seguro
 * (la columna queda vacía). Si ya está, no la toca. Sirve igual en sqlite (las pruebas).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('storefront_drafts') && !Schema::hasColumn('storefront_drafts', 'payment')) {
            Schema::table('storefront_drafts', fn (Blueprint $t) => $t->string('payment', 16)->nullable());
        }
    }

    public function down(): void
    {
        // Solo agrega: volver atrás el código es seguro con la columna puesta (CLAUDE.md, ciclo seguro › 7: nunca borrar columnas)
    }
};

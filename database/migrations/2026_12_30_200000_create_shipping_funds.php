<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El «Fondo de envíos» (dueño, 30/12/2026; FICHA-FONDO-DE-ENVIOS): el dinero que se le adelanta a una agencia para pagar en MRW y Zoom.
 * SOLO AGREGA, y se puede correr otra vez:
 * - shipping_funds: uno por agencia, con su cuenta de la caja. started_on vacío = apagado (sus guías salen del banco, como siempre);
 * - shipping_fund_topups: cada carga, con el movimiento de caja que la hizo (ahí está la captura). No se borra: se anula con su motivo;
 * - shipping_fund_guides: cada guía que sale del fondo. active_order_id no se repite: un pedido nunca se descuenta dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('shipping_funds')) {
            Schema::create('shipping_funds', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->unique();
                $t->foreignId('financial_account_id')->constrained('financial_accounts');
                $t->date('started_on')->nullable();
                $t->decimal('min_ves', 14, 2)->nullable();   // el mínimo que pone el dueño (vacío = lo calcula el sistema)
                $t->timestamp('low_alerted_at')->nullable(); // ya se le avisó que queda poco: no se repite hasta que se cargue
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('shipping_fund_topups')) {
            Schema::create('shipping_fund_topups', function (Blueprint $t) {
                $t->id();
                $t->foreignId('shipping_fund_id')->constrained('shipping_funds');
                $t->foreignId('cash_movement_id')->constrained('cash_movements');
                $t->decimal('amount', 14, 2);
                $t->date('paid_on');
                $t->string('reference', 60);
                $t->string('active_reference', 80)->nullable()->unique(); // la misma referencia no se carga dos veces; vacío al anular
                $t->string('answer', 10)->nullable();                     // lo que dijo la agencia: received o missing
                $t->timestamp('answered_at')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamp('voided_at')->nullable();
                $t->unsignedBigInteger('voided_by')->nullable();
                $t->string('void_reason', 500)->nullable();
                $t->timestamps();
                $t->index(['shipping_fund_id', 'created_at']);
            });
        }
        if (!Schema::hasTable('shipping_fund_guides')) {
            Schema::create('shipping_fund_guides', function (Blueprint $t) {
                $t->id();
                $t->foreignId('shipping_fund_id')->constrained('shipping_funds');
                $t->unsignedBigInteger('order_id')->index();
                $t->unsignedBigInteger('active_order_id')->nullable()->unique(); // el mismo pedido; vacío al anular
                $t->string('order_name', 60);
                $t->string('company', 20)->nullable();
                $t->string('guide_number', 40)->nullable();
                $t->string('rider', 120)->nullable();
                $t->date('guide_day');
                $t->dateTime('moment');                             // cuándo se descontó (o se subió, si espera): el orden de la lista
                $t->string('state', 10);                            // charged, reading, review o collect
                $t->string('note', 500)->nullable();                // por qué espera, como se le dice al dueño
                $t->string('hint', 10)->nullable();                 // qué puede hacer la agencia: photo
                $t->decimal('amount', 14, 2)->nullable();           // lo descontado, en Bs. Vacío = no se ha descontado
                $t->decimal('rate', 14, 4)->nullable();
                $t->decimal('amount_usd', 12, 2)->nullable();
                $t->boolean('corrected')->default(false);
                $t->decimal('previous_amount', 14, 2)->nullable();  // lo que se había descontado antes de cambiarlo
                $t->unsignedBigInteger('replaced_by')->nullable();
                $t->timestamp('voided_at')->nullable();
                $t->string('void_reason', 500)->nullable();
                $t->timestamps();
                $t->index(['shipping_fund_id', 'moment']);
            });
        }
    }

    public function down(): void
    {
        // Solo agrega: volver atrás el código es seguro con todo puesto (CLAUDE.md, ciclo seguro › 7: nunca borrar columnas ni tablas)
    }
};

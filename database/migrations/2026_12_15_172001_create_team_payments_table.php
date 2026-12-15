<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan «.237» (dinero-13 = calendario-6; dueño 14/12/2026): lo que el dueño les paga a las vendedoras (por semana) y al
 * líder de editores (por quincena), con «Registrar pago» en «Tu día»: cuánto, cuándo y de qué cuenta. Sale de la caja sin
 * tocar la ganancia. Se guarda también lo que el sistema decía que ganó, para comparar. Un pago no se borra: se anula con su
 * motivo y vuelve a quedar por pagar.
 *
 * Solo agrega, y se puede correr otra vez sin romper nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('team_payments')) {
            return;
        }
        Schema::create('team_payments', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);                                   // seller_week, editor_leader
            $table->foreignId('user_id')->constrained('users');
            $table->date('period_start');                                 // el lunes de la semana o el primer día de la quincena
            $table->date('period_end');
            $table->decimal('earned_usd', 12, 2);                         // lo que el sistema decía que ganó
            $table->decimal('amount', 16, 2);                             // lo que se pagó, en su moneda
            $table->string('currency', 5);                                // USD, USDT o VES
            $table->decimal('rate', 14, 4)->nullable();                   // Bs por USD (en VES)
            $table->decimal('amount_usd', 12, 2);
            $table->date('paid_at');
            $table->foreignId('financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['kind', 'user_id', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_payments');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Pagado a MRW y Zoom» (dueño, 22/12/2026; FICHA-COSTOS-ENCOMIENDAS, paso 3). SOLO AGREGA, y se puede correr otra vez:
 * - courier_payments: lo que se le pagó a MRW o a Zoom por las guías de un día, y de qué cuenta salió. No es un gasto: la ganancia ya
 *   resta el envío en cada pedido. No se borra: se anula con su motivo;
 * - courier_payment_orders: las guías de cada pago. active_order_id no se repite: ningún pedido se paga dos veces;
 * - order_courier_costs.replaced: las guías que tuvo antes un pedido, para que ninguna quede sin pagar;
 * - finance.courier_pay_start: desde qué día cuenta (el de hoy). Lo de antes ya se pagó por fuera.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('courier_payments')) {
            Schema::create('courier_payments', function (Blueprint $t) {
                $t->id();
                $t->string('company', 20);                // MRW o Zoom
                $t->date('guide_day');
                $t->unsignedSmallInteger('guides_count'); // el texto de la caja sale de aquí
                $t->decimal('amount', 16, 2);             // lo que salió, en la moneda de la cuenta
                $t->string('currency', 5);                // USD, USDT o VES
                $t->decimal('rate', 14, 4)->nullable();   // Bs por dólar (solo en VES)
                $t->decimal('amount_usd', 12, 2);         // siempre la suma de sus líneas
                $t->date('paid_at');
                $t->foreignId('financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
                $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('voided_at')->nullable();
                $t->string('void_reason', 500)->nullable();
                $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->index(['guide_day', 'company']);
            });
        }
        if (!Schema::hasTable('courier_payment_orders')) {
            Schema::create('courier_payment_orders', function (Blueprint $t) {
                $t->id();
                $t->foreignId('courier_payment_id')->constrained('courier_payments');
                $t->unsignedBigInteger('order_id')->index();
                $t->unsignedBigInteger('active_order_id')->nullable()->unique(); // el mismo pedido; vacío al anular
                $t->string('guide_number', 40)->nullable();
                $t->decimal('usd', 10, 2);
                $t->timestamps();
            });
        }
        if (Schema::hasTable('order_courier_costs') && !Schema::hasColumn('order_courier_costs', 'replaced')) {
            Schema::table('order_courier_costs', fn (Blueprint $t) => $t->json('replaced')->nullable());
        }
        if (Schema::hasTable('settings') && !DB::table('settings')->where('key', 'finance.courier_pay_start')->exists()) {
            DB::table('settings')->insert(['key' => 'finance.courier_pay_start', 'value' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Solo agrega: volver atrás el código es seguro con todo puesto (CLAUDE.md, ciclo seguro › 7: nunca borrar columnas ni tablas)
    }
};

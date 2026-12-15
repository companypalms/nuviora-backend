<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan «.237» (dinero-9; dueño 14/12/2026): el vuelto de la empresa que no sale de ninguna cuenta («Dólares efectivo», pago
 * móvil con cuentas que van a cuentas de la caja distintas, o sin decir por dónde, como los de la app del repartidor) sale
 * de la cuenta que elige el Admin en Finanzas › «Caja» › «Vueltos sin cuenta». En bolívares se guardan los Bs que salieron
 * (los escritos o los del vuelto a su tasa), para que la salida quede fija aunque la tasa cambie.
 *
 * Solo agrega, y se puede correr otra vez sin romper nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_change_extras', function (Blueprint $table) {
            if (!Schema::hasColumn('order_change_extras', 'change_financial_account_id')) {
                $table->foreignId('change_financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            }
            if (!Schema::hasColumn('order_change_extras', 'change_paid_ves')) {
                $table->decimal('change_paid_ves', 16, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('order_change_extras', function (Blueprint $table) {
            if (Schema::hasColumn('order_change_extras', 'change_financial_account_id')) {
                $table->dropConstrainedForeignId('change_financial_account_id');
            }
            if (Schema::hasColumn('order_change_extras', 'change_paid_ves')) {
                $table->dropColumn('change_paid_ves');
            }
        });
    }
};

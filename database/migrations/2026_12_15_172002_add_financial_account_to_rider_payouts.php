<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan «.237» (dinero-13, logística propia; dueño 14/12/2026): lo que la operadora le paga a un repartidor propio sale de la
 * caja cuando el Admin dice de qué cuenta salió (Finanzas › «Caja» › «Pagos a repartidores sin cuenta»). En bolívares se
 * guardan los Bs que salieron (los escritos o a la Binance de ese momento), para que la salida quede fija.
 *
 * Solo agrega, y se puede correr otra vez sin romper nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rider_payouts', function (Blueprint $table) {
            if (!Schema::hasColumn('rider_payouts', 'financial_account_id')) {
                $table->foreignId('financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            }
            if (!Schema::hasColumn('rider_payouts', 'paid_ves')) {
                $table->decimal('paid_ves', 16, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('rider_payouts', function (Blueprint $table) {
            if (Schema::hasColumn('rider_payouts', 'financial_account_id')) {
                $table->dropConstrainedForeignId('financial_account_id');
            }
            if (Schema::hasColumn('rider_payouts', 'paid_ves')) {
                $table->dropColumn('paid_ves');
            }
        });
    }
};

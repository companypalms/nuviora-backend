<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan «.237», bloque 5 (dinero-13, la caja del centro; el dueño eligió «sí, en una versión chica aparte»): el efectivo que la
 * caja del centro le entrega al Admin («Me lo entregaron») entra a la caja de Finanzas cuando el Admin dice a qué cuenta entró
 * (Finanzas › «Caja» › «Efectivo del centro sin cuenta»): una cuenta para los dólares y otra para los bolívares. Los Bs se
 * pasan a dólares con la Binance de ese momento, que se guarda para que no cambie de noche.
 *
 * Solo agrega, y se puede correr otra vez sin romper nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('center_cash_movements', function (Blueprint $table) {
            if (!Schema::hasColumn('center_cash_movements', 'usd_account_id')) {
                $table->foreignId('usd_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            }
            if (!Schema::hasColumn('center_cash_movements', 'ves_account_id')) {
                $table->foreignId('ves_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            }
            if (!Schema::hasColumn('center_cash_movements', 'ves_rate')) {
                $table->decimal('ves_rate', 14, 4)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('center_cash_movements', function (Blueprint $table) {
            foreach (['usd_account_id', 'ves_account_id'] as $column) {
                if (Schema::hasColumn('center_cash_movements', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
            if (Schema::hasColumn('center_cash_movements', 'ves_rate')) {
                $table->dropColumn('ves_rate');
            }
        });
    }
};

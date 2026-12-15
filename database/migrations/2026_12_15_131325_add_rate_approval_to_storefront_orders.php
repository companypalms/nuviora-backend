<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan `.226`, la decisión del dueño (14/12/2026: «Que no se entregue sin mi aprobación»; 15/12/2026: «Solo yo… soy el único
 * que tiene ese poder»): cuándo y quién aprobó el pago por adelantado del formulario con la tasa que se alejó más de 5 % de la
 * Binance del sistema («Aprobar el pago»). Solo agrega estas dos columnas: al volver atrás el código, se quedan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('storefront_orders', 'rate_approved_at')) {
            return;
        }
        Schema::table('storefront_orders', function (Blueprint $table) {
            $table->timestamp('rate_approved_at')->nullable()->after('system_rate');
            $table->unsignedBigInteger('rate_approved_by')->nullable()->after('rate_approved_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('storefront_orders', 'rate_approved_at')) {
            Schema::table('storefront_orders', fn (Blueprint $table) => $table->dropColumn(['rate_approved_at', 'rate_approved_by']));
        }
    }
};

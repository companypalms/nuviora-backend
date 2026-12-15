<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan `.226` (dinero-2): desde cuándo un comprobante está en la fila de «Revisar otra vez» (receipts-retry). Mientras es null,
 * «Revisando desde» es updated_at (la fila de siempre). Solo agrega esta columna: al volver atrás el código, se queda.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('receipt_checks', 'retry_queued_at')) {
            return;
        }
        Schema::table('receipt_checks', function (Blueprint $table) {
            $table->timestamp('retry_queued_at')->nullable()->after('reviewed_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('receipt_checks', 'retry_queued_at')) {
            Schema::table('receipt_checks', fn (Blueprint $table) => $table->dropColumn('retry_queued_at'));
        }
    }
};

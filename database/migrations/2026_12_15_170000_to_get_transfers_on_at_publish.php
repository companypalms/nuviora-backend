<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ajuste del dueño 1 (15/12/2026, por el chat, sobre «Llega a» sin proveedor: «a o b, porque depende si el viaje a Valencia se
 * va a hacer ese mismo día o al día siguiente»; se programa la (B)): los traslados de una compra «Por conseguir» se crean
 * solos cuando el dueño registra la compra (App\Services\Replenishment\ToGetTransfers).
 *
 * - Agrega a forecast_transfer_recommendations (vacías): to_build_qty (lo aprobado que espera la compra, «por armar»),
 *   built_at y built_purchase_id (cuándo y con qué compra se crearon: una sola vez).
 * - Al publicar enciende el interruptor «to_get_transfers» de la configuración de Reabastecimiento (replenishment.settings),
 *   con su anotación en la auditoría del inventario (replenishment_settings_updated, con este motivo), como cuando el dueño lo
 *   cambia en Reabastecimiento › Configuración. Se apaga ahí mismo («Traslados»).
 *
 * Solo agrega: si las columnas ya están, no las toca; si el interruptor ya tiene un valor (lo puso alguien), no se cambia y no
 * se anota nada; correrla otra vez no cambia nada. Volver atrás apaga el interruptor solo si sigue encendido por esta
 * migración; las columnas se quedan (vacías no molestan al código de antes). Sirve igual en MariaDB 11.8 y en sqlite.
 */
return new class extends Migration
{
    private const KEY = 'replenishment.settings';

    private const FIELD = 'to_get_transfers';

    // down() busca este texto exacto: no cambiarlo después de que corra en algún lado
    private const REASON = 'Encendido al publicar: los traslados de «Por conseguir» se crean solos al registrar la compra (decisión del dueño, 15/12/2026).';

    public function up(): void
    {
        if (Schema::hasTable('forecast_transfer_recommendations')) {
            foreach (['to_build_qty' => 'int', 'built_at' => 'time', 'built_purchase_id' => 'id'] as $column => $kind) {
                if (!Schema::hasColumn('forecast_transfer_recommendations', $column)) {
                    Schema::table('forecast_transfer_recommendations', function (Blueprint $table) use ($column, $kind) {
                        match ($kind) {
                            'int' => $table->unsignedInteger($column)->nullable(),
                            'time' => $table->timestamp($column)->nullable(),
                            'id' => $table->unsignedBigInteger($column)->nullable(),
                        };
                    });
                }
            }
        }
        if (!Schema::hasTable('settings') || !Schema::hasTable('inventory_audit_logs')) {
            return;
        }
        DB::transaction(function () {
            $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
            $stored = $row ? (json_decode((string) $row->value, true) ?: []) : [];
            if (!is_array($stored) || array_key_exists(self::FIELD, $stored)) {
                return; // ya tiene un valor: no se toca
            }
            $now = now();
            $after = $stored + [self::FIELD => 1];
            if ($row) {
                DB::table('settings')->where('key', self::KEY)->update(['value' => json_encode($after), 'updated_at' => $now]);
            } else {
                DB::table('settings')->insert(['key' => self::KEY, 'value' => json_encode($after), 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('inventory_audit_logs')->insert([
                'user_id' => null,
                'action' => 'replenishment_settings_updated',
                'entity_type' => 'replenishment_settings',
                'entity_id' => null,
                'before' => json_encode([self::FIELD => 0]),
                'after' => json_encode([self::FIELD => 1]),
                'reason' => self::REASON,
                'created_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('settings') || !Schema::hasTable('inventory_audit_logs')) {
            return;
        }
        DB::transaction(function () {
            $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
            $ours = DB::table('inventory_audit_logs')->where('action', 'replenishment_settings_updated')->where('reason', self::REASON)->exists();
            $stored = $row ? (json_decode((string) $row->value, true) ?: []) : [];
            if ($row && $ours && is_array($stored) && (int) ($stored[self::FIELD] ?? 0) === 1) {
                $stored[self::FIELD] = 0;
                DB::table('settings')->where('key', self::KEY)->update(['value' => json_encode($stored), 'updated_at' => now()]);
            }
        });
    }
};

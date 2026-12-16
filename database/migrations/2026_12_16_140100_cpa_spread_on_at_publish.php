<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * panel-y-reportes-3 (dueño, 14/12/2026: repartir): al publicar, enciende «Repartir los gastos de una ciudad o de un producto en
 * el C y el BE» (Finance\FinancialCpa::SETTING_SPREAD, «finance.cpa_spread_expenses»), con su anotación en la auditoría
 * financiera (finance_settings_updated, con este motivo), como cuando el dueño lo cambia en Finanzas › «Configuración». Se apaga
 * ahí mismo; con «Recalcular ahora» (o a las 00:15) vuelve el C y el BE de antes.
 *
 * Cambia el C y el BE de las ciudades y los productos con gastos cargados solo a ellos: esa noche los usan Meta Ads, los estados
 * de los creativos y los indicadores de los editores (Meta no cambia solo). Antes de publicar, el dueño puede ver cuánto se
 * mueve con el comando de solo lectura guias/comandos/comando-gastos-de-ciudad-o-producto.txt.
 *
 * Solo pone el ajuste (no crea ni borra tablas ni columnas). Si ya tiene un valor (lo puso alguien), no se cambia y no se anota
 * nada; correrla otra vez no cambia nada. Volver atrás lo apaga solo si sigue encendido por esta migración. Sirve igual en
 * MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    private const KEY = 'finance.cpa_spread_expenses';

    // down() busca este texto exacto: no cambiarlo después de que corra en algún lado
    private const REASON = 'Encendido al publicar: los gastos de una sola ciudad o de un solo producto se reparten en el C y el BE (decisión del dueño, 14/12/2026).';

    public function up(): void
    {
        if (!$this->ready()) {
            return;
        }
        DB::transaction(function () {
            if (DB::table('settings')->where('key', self::KEY)->lockForUpdate()->exists()) {
                return; // ya tiene un valor: no se toca
            }
            $now = now();
            DB::table('settings')->insert(['key' => self::KEY, 'value' => '1', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('financial_audit_logs')->insert([
                'action' => 'finance_settings_updated',
                'subject_type' => 'finance_settings',
                'subject_id' => null,
                'before' => json_encode(['cpa_spread_expenses' => false]),
                'after' => json_encode(['cpa_spread_expenses' => true]),
                'reason' => self::REASON,
                'user_id' => null,
                'created_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        if (!$this->ready()) {
            return;
        }
        DB::transaction(function () {
            $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
            $ours = DB::table('financial_audit_logs')->where('action', 'finance_settings_updated')->where('reason', self::REASON)->exists();
            if ($row && $ours && trim((string) $row->value) === '1') {
                DB::table('settings')->where('key', self::KEY)->update(['value' => '0', 'updated_at' => now()]);
            }
        });
    }

    /** Las tablas que usa: sin ellas no hace nada. */
    private function ready(): bool
    {
        return Schema::hasTable('settings') && Schema::hasTable('financial_audit_logs');
    }
};

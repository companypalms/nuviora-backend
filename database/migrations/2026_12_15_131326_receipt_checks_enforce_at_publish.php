<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plan `.226`, pregunta P3 (dueño, 15/12/2026: «Desde el mismo día que se publica»; y para todas las versiones: «dame la
 * versión ya con los interruptores encendidos para yo no tener que hacer mucho»): al publicar, la revisión de comprobantes
 * queda en «enforce» (frena «Entregado» si el comprobante no está bien) sin tocar el .env del servidor. Es el ajuste
 * Payments\ReceiptMode::SETTING («receipt_checks.mode»), que manda sobre RECEIPT_CHECKS_MODE del .env; el dueño lo cambia o lo
 * apaga en «Por aprobar» › «Comprobantes». Queda en la auditoría del inventario (receipt_checks_mode, «Encendida al publicar…»),
 * como cuando el dueño lo cambia en la pantalla. Sin la clave de OpenAI sigue apagada (ReceiptChecker::mode()).
 *
 * Solo pone el ajuste (no crea ni borra tablas ni columnas). Si el dueño ya eligió un modo, no se toca; si se corre otra vez,
 * no cambia nada. Volver atrás lo deja otra vez en manos del .env solo si nadie lo cambió después de esta migración. Sirve
 * igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    private const KEY = 'receipt_checks.mode';

    private const ACTION = 'receipt_checks_mode';

    // Sin el número de versión (se pone al cerrarla). down() busca este texto exacto: no cambiarlo después de que corra
    private const REASON = 'Encendida al publicar: la revisión de comprobantes frena la entrega («enforce»; decisión del dueño, 15/12/2026: «Desde el mismo día que se publica»).';

    private const MODES = ['off', 'observe', 'enforce'];

    public function up(): void
    {
        if (!$this->ready()) {
            return;
        }
        DB::transaction(function () {
            $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
            if (in_array(trim((string) $row?->value), self::MODES, true)) {
                return; // el dueño ya eligió un modo en la pantalla: no se toca
            }
            $now = now();
            if ($row) {
                DB::table('settings')->where('key', self::KEY)->update(['value' => 'enforce', 'updated_at' => $now]);
            } else {
                DB::table('settings')->insert(['key' => self::KEY, 'value' => 'enforce', 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('inventory_audit_logs')->insert([
                'user_id' => null,
                'action' => self::ACTION,
                'entity_type' => 'setting',
                'entity_id' => null,
                'before' => json_encode(['mode' => null, 'env' => (string) config('services.receipt_checks.mode', 'off')]),
                'after' => json_encode(['mode' => 'enforce']),
                'reason' => self::REASON,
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
            $last = DB::table('inventory_audit_logs')->where('action', self::ACTION)->orderByDesc('id')->first(['reason']);
            // solo si lo último que lo cambió fue esta migración y sigue en «enforce» (no si el dueño lo cambió después)
            if ($row && $last && $last->reason === self::REASON && trim((string) $row->value) === 'enforce') {
                DB::table('settings')->where('key', self::KEY)->update(['value' => '', 'updated_at' => now()]);
            }
        });
    }

    /** Las tablas que usa: sin ellas no hace nada. */
    private function ready(): bool
    {
        return Schema::hasTable('settings') && Schema::hasTable('inventory_audit_logs');
    }
};

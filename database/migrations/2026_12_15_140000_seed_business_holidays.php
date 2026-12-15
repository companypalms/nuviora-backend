<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * n8n-6 · Los feriados de fin de año. Dueño, 15/12/2026, por el chat: «No voy a trabajar ninguno de los 4 días de los feriados
 * que tocan, es decir, ni 24, ni 25, ni 31, ni primero». Al publicar siembra la lista de feriados del sistema
 * (App\Services\Business\Holidays, el ajuste «business.holidays») con el 24/12/2026, el 25/12/2026, el 31/12/2026 y el
 * 01/01/2027. Queda en la auditoría del inventario (holidays_set, «Feriados de fin de año…»), como los interruptores que se
 * encienden al publicar. El flujo de n8n tiene la misma lista escrita a mano (flujos-n8n/generador/libreria.js, FERIADOS).
 *
 * Solo pone el ajuste si todavía no existe: si ya hay una lista (puesta a mano), no se toca, y correrla otra vez no cambia
 * nada. No crea ni borra tablas ni columnas. Volver atrás quita la lista solo si sigue siendo la que puso esta migración.
 * Sirve igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    private const KEY = 'business.holidays';

    private const DATES = ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01'];

    // down() busca este texto exacto: no cambiarlo después de que corra en algún lado
    private const REASON = 'Feriados de fin de año (n8n-6; decisión del dueño, 15/12/2026: «No voy a trabajar ninguno de los 4 días de los feriados que tocan, es decir, ni 24, ni 25, ni 31, ni primero»).';

    public function up(): void
    {
        if (!$this->ready()) {
            return;
        }
        DB::transaction(function () {
            if (DB::table('settings')->where('key', self::KEY)->lockForUpdate()->exists()) {
                return; // ya hay una lista: no se toca
            }
            $now = now();
            DB::table('settings')->insert(['key' => self::KEY, 'value' => json_encode(self::DATES), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('inventory_audit_logs')->insert([
                'user_id' => null,
                'action' => 'holidays_set',
                'entity_type' => 'setting',
                'entity_id' => null,
                'before' => json_encode(['dates' => []]),
                'after' => json_encode(['dates' => self::DATES]),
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
            $ours = DB::table('inventory_audit_logs')->where('action', 'holidays_set')->where('reason', self::REASON)->exists();
            // solo si sigue siendo la lista que puso esta migración (no si alguien la cambió a mano)
            if ($row && $ours && json_decode((string) $row->value, true) === self::DATES) {
                DB::table('settings')->where('key', self::KEY)->delete();
            }
        });
    }

    /** Las tablas que usa: sin ellas no hace nada. */
    private function ready(): bool
    {
        return Schema::hasTable('settings') && Schema::hasTable('inventory_audit_logs');
    }
};

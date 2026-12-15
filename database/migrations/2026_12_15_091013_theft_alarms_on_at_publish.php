<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S8 «Las alarmas de robo». Dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos para yo no tener que hacer
 * mucho». Al publicar, enciende las alarmas de robo (Inventory\Watch\TheftAlarms::SETTING, «inventory.theft_alarms»: desde
 * cuándo; vacío o cualquier cosa que no sea una fecha = apagadas) con «desde» = el momento de esta migración. Queda en la
 * auditoría del inventario (theft_alarms_on, «Encendida al publicar las alarmas de robo (S8)…»), como cuando el dueño toca el
 * interruptor en «Piezas en la calle». La primera revisión corre esa noche a las 4:30 a. m. (hora de Venezuela). A la agencia
 * no le cambia nada: no se le avisa.
 *
 * Solo pone el ajuste (no crea ni borra tablas ni columnas). Si ya estaban encendidas (una fecha), conservan su «desde» y no
 * se anota nada; si se corre otra vez, no cambia nada. Volver atrás las apaga solo si siguen encendidas desde esta migración
 * (no si el dueño las apagó y las volvió a encender). Sirve igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    private const KEY = 'inventory.theft_alarms';

    // Revisión del cierre: sin el número de versión (se pone al cerrarla y otra rama sobre la .227 puede salir antes). down()
    // busca este texto exacto: no cambiarlo después de que corra en algún lado
    private const REASON = 'Encendida al publicar las alarmas de robo (S8; decisión del dueño, 15/12/2026).';

    public function up(): void
    {
        if (!$this->ready()) {
            return;
        }
        DB::transaction(function () {
            $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
            if ($this->since($row?->value) !== null) {
                return; // ya estaban encendidas: conservan su «desde»
            }
            $now = now();
            $since = $now->format('Y-m-d H:i:s');
            if ($row) {
                DB::table('settings')->where('key', self::KEY)->update(['value' => $since, 'updated_at' => $now]);
            } else {
                DB::table('settings')->insert(['key' => self::KEY, 'value' => $since, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('inventory_audit_logs')->insert([
                'user_id' => null,
                'action' => 'theft_alarms_on',
                'entity_type' => 'setting',
                'entity_id' => null,
                'before' => json_encode(['on' => false, 'since' => null]),
                'after' => json_encode(['on' => true, 'since' => $since]),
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
            $log = DB::table('inventory_audit_logs')->where('action', 'theft_alarms_on')->where('reason', self::REASON)->orderByDesc('id')->first(['after']);
            $since = $log ? (json_decode((string) $log->after, true)['since'] ?? null) : null;
            if ($row && $since !== null && trim((string) $row->value) === (string) $since) {
                DB::table('settings')->where('key', self::KEY)->update(['value' => '', 'updated_at' => now()]);
            }
        });
    }

    /** Las tablas que usa: sin ellas no hace nada. */
    private function ready(): bool
    {
        return Schema::hasTable('settings') && Schema::hasTable('inventory_audit_logs');
    }

    /** Como TheftAlarms::since(): solo una fecha las enciende. */
    private function since(?string $value): ?string
    {
        $v = trim((string) $value);
        if ($v === '' || !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $v)) {
            return null;
        }
        try {
            Carbon::parse($v);
        } catch (\Throwable) {
            return null; // una fecha imposible: apagadas
        }

        return $v;
    }
};

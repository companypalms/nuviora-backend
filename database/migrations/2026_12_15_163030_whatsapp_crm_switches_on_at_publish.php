<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chats de WhatsApp (plan `.232`; dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos para yo no tener que
 * hacer mucho»). Al publicar deja encendidos los dos ajustes nuevos de «WhatsApp CRM»:
 * - `whatsapp.repartir_al_abrir` = '1' (whatsapp-2, regla 57): con alguna tienda abierta, cada minuto, a quien escribió en las
 *   últimas 72 horas sin pedido y sin vendedora (o con su vendedora desactivada) se le da una del turno. Lo apaga el Admin en
 *   «WhatsApp CRM» › «Repartir al abrir».
 * - `whatsapp.solo_personas_desde` = el momento de esta migración (whatsapp-16, regla 6): desde ahí, para las pestañas solo
 *   cuenta lo que escribe una persona (el cliente o alguien nuestro); los automáticos ya no sacan un chat de «Atención». Lo de
 *   antes cuenta como antes. Vacío = las pestañas cuentan todo, como antes de esta versión.
 *
 * Cada uno solo si todavía no existe (si el dueño ya lo tocó, no se toca), así que correrla otra vez no cambia nada. Cada uno que
 * pone queda en la auditoría (inventory_audit_logs, como los interruptores de la .229: whatsapp_repartir_on y
 * whatsapp_solo_personas_on, «Encendido al publicar…»). Volver atrás apaga solo lo que encendió esta migración y que nadie
 * volvió a tocar. Sirve igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    // down() busca este texto exacto: no cambiarlo después de que corra en algún lado
    private const REASON = 'Encendido al publicar los chats de WhatsApp (plan .232; decisión del dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos»).';

    public function up(): void
    {
        if (!$this->ready()) {
            return;
        }
        $now = now();
        $since = $now->format('Y-m-d H:i:s');
        $switches = [
            'repartir' => ['whatsapp.repartir_al_abrir', '1'],
            'solo_personas' => ['whatsapp.solo_personas_desde', $since],
        ];
        DB::transaction(function () use ($switches, $now) {
            foreach ($switches as $name => [$key, $value]) {
                if (DB::table('settings')->where('key', $key)->lockForUpdate()->exists()) {
                    continue; // ya existe (encendido o apagado por el dueño): no se toca
                }
                DB::table('settings')->insert(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
                DB::table('inventory_audit_logs')->insert([
                    'user_id' => null,
                    'action' => "whatsapp_{$name}_on",
                    'entity_type' => 'setting',
                    'entity_id' => null,
                    'before' => json_encode(['on' => false]),
                    'after' => json_encode(['on' => true, 'value' => $value]),
                    'reason' => self::REASON,
                    'created_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        if (!$this->ready()) {
            return;
        }
        $off = ['repartir' => ['whatsapp.repartir_al_abrir', '0'], 'solo_personas' => ['whatsapp.solo_personas_desde', '']];
        DB::transaction(function () use ($off) {
            foreach ($off as $name => [$key, $value]) {
                $log = DB::table('inventory_audit_logs')->where('action', "whatsapp_{$name}_on")->where('reason', self::REASON)->orderByDesc('id')->first(['after']);
                $set = $log ? (json_decode((string) $log->after, true)['value'] ?? null) : null;
                // solo si sigue como lo dejó esta migración (no si el dueño lo apagó o lo volvió a encender)
                if ($set !== null && (string) DB::table('settings')->where('key', $key)->value('value') === (string) $set) {
                    DB::table('settings')->where('key', $key)->update(['value' => $value, 'updated_at' => now()]);
                }
            }
        });
    }

    /** Las tablas que usa: sin ellas no hace nada. */
    private function ready(): bool
    {
        return Schema::hasTable('settings') && Schema::hasTable('inventory_audit_logs');
    }
};

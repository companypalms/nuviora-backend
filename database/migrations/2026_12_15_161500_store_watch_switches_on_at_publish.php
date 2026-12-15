<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El vigilante de la tienda (tienda-11 y tienda-12). Dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos
 * para yo no tener que hacer mucho». Sus tres interruptores son recordatorios fijos de «Tu día» (settings › calendar › rules):
 * «La landing no abre» (store_down: también el vigilante y su campanita), «Renovar el dominio» (store_domain: también la
 * lectura del dominio) y «Volver a la landing anterior» (landing_revert). Un recordatorio que falta en los ajustes ya cuenta
 * como encendido (ReminderRules::normalizeSettings); esta migración lo deja escrito y anotado en la auditoría del inventario
 * (calendar_rule_on, «Encendido al publicar…»), como los demás interruptores de esta tanda.
 *
 * Solo escribe los que faltan: si el dueño ya encendió o apagó uno, no se toca, y correrla otra vez no cambia nada. Volver
 * atrás no hace nada: con el código de antes, esas claves no se leen. Sirve igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    private const SETTING = 'calendar';

    private const RULES = ['store_down', 'store_domain', 'landing_revert'];

    // Sin el número de versión (se pone al cerrarla)
    private const REASON = 'Encendido al publicar el vigilante de la tienda (decisión del dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos»).';

    public function up(): void
    {
        if (!Schema::hasTable('settings') || !Schema::hasTable('inventory_audit_logs')) {
            return;
        }
        DB::transaction(function () {
            $row = DB::table('settings')->where('key', self::SETTING)->lockForUpdate()->first();
            $config = $row ? json_decode((string) $row->value, true) : [];
            $config = is_array($config) ? $config : [];
            $rules = is_array($config['rules'] ?? null) ? $config['rules'] : [];
            $now = now();
            $turned = [];
            foreach (self::RULES as $key) {
                if (is_array($rules[$key] ?? null) && array_key_exists('on', $rules[$key])) {
                    continue; // el dueño ya lo decidió: no se toca
                }
                $rules[$key] = ['on' => true];
                $turned[] = $key;
            }
            if ($turned === []) {
                return;
            }
            $config['rules'] = $rules;
            if ($row) {
                DB::table('settings')->where('key', self::SETTING)->update(['value' => json_encode($config), 'updated_at' => $now]);
            } else {
                DB::table('settings')->insert(['key' => self::SETTING, 'value' => json_encode($config), 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach ($turned as $key) {
                DB::table('inventory_audit_logs')->insert([
                    'user_id' => null,
                    'action' => 'calendar_rule_on',
                    'entity_type' => 'setting',
                    'entity_id' => null,
                    'before' => json_encode(['rule' => $key, 'on' => null]),
                    'after' => json_encode(['rule' => $key, 'on' => true]),
                    'reason' => self::REASON,
                    'created_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Nada: sin la versión, esas claves no se leen (y un recordatorio que falta cuenta como encendido)
    }
};

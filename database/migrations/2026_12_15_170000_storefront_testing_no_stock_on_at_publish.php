<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plan «.234» (negocio-1; dueño, 14/12/2026: un producto en testeo sin stock se pide igual con el formulario propio, como con
 * Releasit; y para todas las versiones, 15/12/2026: «dame la versión ya con los interruptores encendidos para yo no tener que
 * hacer mucho»): al publicar, «Productos en testeo sin stock: dejar pedir igual» queda encendido en los ajustes del formulario
 * (settings.storefront_form.testing_no_stock = true). El dueño lo apaga en «Formulario de la tienda» › «Ajustes». Queda en la
 * auditoría del inventario (storefront_testing_no_stock, «Encendido al publicar»), como cuando el dueño lo cambia.
 *
 * Solo pone esa clave dentro del ajuste (no crea ni borra tablas ni columnas, y no toca las demás claves). Si la clave ya
 * existe (el dueño ya lo encendió o lo apagó), no se toca; si se corre otra vez, no cambia nada. Volver atrás quita la clave
 * solo si lo último que la cambió fue esta migración y sigue encendida (el código de antes no la lee). Sirve igual en MariaDB
 * 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    private const KEY = 'storefront_form';

    private const FIELD = 'testing_no_stock';

    private const ACTION = 'storefront_testing_no_stock';

    // Sin el número de versión (se pone al cerrarla). down() busca este texto exacto: no cambiarlo después de que corra
    private const REASON = 'Encendido al publicar: en testeo sin stock se pide igual (decisión del dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos»).';

    public function up(): void
    {
        if (!$this->ready()) {
            return;
        }
        DB::transaction(function () {
            $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
            $value = $row ? json_decode((string) $row->value, true) : [];
            $value = is_array($value) ? $value : [];
            if (array_key_exists(self::FIELD, $value)) {
                return; // ya existe (encendido o apagado por el dueño): no se toca
            }
            $now = now();
            $value[self::FIELD] = true;
            if ($row) {
                DB::table('settings')->where('key', self::KEY)->update(['value' => json_encode($value), 'updated_at' => $now]);
            } else {
                DB::table('settings')->insert(['key' => self::KEY, 'value' => json_encode($value), 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('inventory_audit_logs')->insert([
                'user_id' => null,
                'action' => self::ACTION,
                'entity_type' => 'setting',
                'entity_id' => null,
                'before' => json_encode([self::FIELD => null]),
                'after' => json_encode([self::FIELD => true]),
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
            $value = $row ? json_decode((string) $row->value, true) : null;
            $last = DB::table('inventory_audit_logs')->where('action', self::ACTION)->orderByDesc('id')->first(['reason']);
            // solo si lo último que lo cambió fue esta migración y sigue encendido (no si el dueño lo cambió después)
            if (is_array($value) && ($value[self::FIELD] ?? null) === true && $last && $last->reason === self::REASON) {
                unset($value[self::FIELD]);
                DB::table('settings')->where('key', self::KEY)->update(['value' => json_encode($value), 'updated_at' => now()]);
            }
        });
    }

    /** Las tablas que usa: sin ellas no hace nada. */
    private function ready(): bool
    {
        return Schema::hasTable('settings') && Schema::hasTable('inventory_audit_logs');
    }
};

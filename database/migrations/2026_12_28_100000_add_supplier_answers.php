<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pedir la mercancía el día antes de cada viaje (dueño, 24/12/2026: «prográmala, me parece excelente»; ficha
 * trabajo/FICHA-PEDIR-EL-DIA-ANTES.md).
 * - inventory_purchases: qué contestó el proveedor («Tiene todo», «Tiene menos»), cuándo y a qué hora la lleva.
 * - purchase_batches: para qué viaje es el pedido y cuándo se le confirmó.
 * - purchase_shortages: lo que un proveedor no tuvo y hay que buscar con otro, con los traslados que esperaban esas piezas.
 * - Al publicar enciende «order_day_plan» (el plan sale solo a las 7:00 a. m. del día del pedido) y pone martes, jueves y
 *   sábado en las rutas activas que no tengan días (dueño, el mismo día). Las que ya tienen días no se tocan.
 * Solo agrega; correrla otra vez no cambia nada. Volver atrás apaga el interruptor si sigue como lo dejó.
 */
return new class extends Migration
{
    private const KEY = 'replenishment.settings';

    private const FIELD = 'order_day_plan';

    private const DAYS = [2, 4, 6];

    // down() busca este texto exacto: no cambiarlo después de que corra en algún lado
    private const REASON = 'Encendido al publicar: el plan sale solo a las 7:00 a. m. del día del pedido (decisión del dueño, 24/12/2026).';

    public function up(): void
    {
        $this->add('inventory_purchases', [
            'supplier_answer' => fn (Blueprint $t) => $t->string('supplier_answer', 10)->nullable(),
            'supplier_answered_at' => fn (Blueprint $t) => $t->timestamp('supplier_answered_at')->nullable(),
            'supplier_hour' => fn (Blueprint $t) => $t->string('supplier_hour', 5)->nullable(),
        ]);
        $this->add('purchase_batches', [
            'trip_date' => fn (Blueprint $t) => $t->date('trip_date')->nullable(),
            'confirmed_at' => fn (Blueprint $t) => $t->timestamp('confirmed_at')->nullable(),
        ]);
        if (!Schema::hasTable('purchase_shortages')) {
            Schema::create('purchase_shortages', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('forecast_id')->nullable()->index();
                $t->unsignedBigInteger('purchase_id')->index();
                $t->unsignedBigInteger('supplier_id');
                $t->unsignedBigInteger('product_id');
                $t->unsignedBigInteger('warehouse_id');
                $t->string('reason', 10);
                $t->unsignedInteger('asked_quantity');
                $t->unsignedInteger('quantity');
                $t->json('sizes');
                $t->json('moves')->nullable();
                $t->decimal('unit_cost_usd', 12, 4);
                $t->date('trip_date')->nullable();
                $t->string('status', 10)->default('open')->index();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('closed_by')->nullable();
                $t->timestamp('closed_at')->nullable();
                $t->timestamps();
            });
        }
        if (Schema::hasTable('settings') && Schema::hasTable('inventory_audit_logs')) {
            DB::transaction(function () {
                $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
                $stored = $row ? json_decode((string) $row->value, true) : [];
                $stored = is_array($stored) ? $stored : [];
                if (array_key_exists(self::FIELD, $stored)) {
                    return;
                }
                $value = json_encode($stored + [self::FIELD => 1]);
                $row ? DB::table('settings')->where('key', self::KEY)->update(['value' => $value, 'updated_at' => now()])
                    : DB::table('settings')->insert(['key' => self::KEY, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
                $this->log('replenishment_settings_updated', 'replenishment_settings', null, [self::FIELD => 0], [self::FIELD => 1], self::REASON);
            });
        }
        if (Schema::hasTable('replenishment_routes') && Schema::hasTable('inventory_audit_logs')) {
            foreach (DB::table('replenishment_routes')->where('is_active', true)->get(['id', 'usual_days']) as $r) {
                if ((array) json_decode((string) $r->usual_days, true) !== []) {
                    continue;
                }
                DB::table('replenishment_routes')->where('id', $r->id)->update(['usual_days' => json_encode(self::DAYS), 'updated_at' => now()]);
                $this->log('route_updated', 'replenishment_route', (int) $r->id, ['usual_days' => []], ['usual_days' => self::DAYS],
                    'Los viajes salen martes, jueves y sábado (dueño, 24/12/2026).');
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('settings') || !Schema::hasTable('inventory_audit_logs')) {
            return;
        }
        $row = DB::table('settings')->where('key', self::KEY)->first();
        $stored = $row ? json_decode((string) $row->value, true) : null;
        if (is_array($stored) && (int) ($stored[self::FIELD] ?? 0) === 1 && DB::table('inventory_audit_logs')->where('reason', self::REASON)->exists()) {
            $stored[self::FIELD] = 0;
            DB::table('settings')->where('key', self::KEY)->update(['value' => json_encode($stored), 'updated_at' => now()]);
        }
    }

    private function add(string $table, array $columns): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }
        foreach ($columns as $name => $make) {
            if (!Schema::hasColumn($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $make($t));
            }
        }
    }

    private function log(string $action, string $type, ?int $id, array $before, array $after, string $reason): void
    {
        DB::table('inventory_audit_logs')->insert(['user_id' => null, 'action' => $action, 'entity_type' => $type, 'entity_id' => $id,
            'before' => json_encode($before), 'after' => json_encode($after), 'reason' => $reason, 'created_at' => now()]);
    }
};

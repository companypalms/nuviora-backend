<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Del proveedor, lo que importa (dueño, 14/12/2026: inventario-19). Solo agrega, y se puede correr otra vez sin romper nada.
 *
 * - inventory_purchases, «Costos de traerla» (el flete, la aduana o el agente de la compra): el monto en su moneda, su tasa si
 *   es en bolívares, su equivalente en USD, lo que toca a cada unidad, qué incluye y la cuenta de la caja de donde se pagó. Las
 *   compras de antes quedan en 0: nada cambia hasta que el dueño escriba uno.
 * - inventory_purchases, para la ficha de cada proveedor («Cómo cumple»): lo que debería costar en USD el día en que se anotó
 *   «por recibir» (expected_total_usd) y el día en que se tocó «Recibir» (arrived_at; en una compra que recibe una agencia
 *   contando, ese día y no el del conteo: respuesta del dueño a la pregunta 1, la recomendada).
 * - expenses.inventory_purchase_id: el gasto de los costos de traer esa compra (no suma en los gastos del período).
 *
 * El relleno de las compras de antes, en PHP (sin funciones JSON de la base): solo las que se anotaron «por recibir» antes de
 * llegar (no las que se registraron al llegar a una agencia). Lo esperado en USD sale de su historial (inventory_purchase_ordered,
 * after.total_usd) o, si no está y la compra es en dólares, de lo esperado; el día en que llegó, del momento en que se recibió o,
 * si la contó una agencia, del momento en que se tocó «Recibir» (purchase_awaiting_count con un «antes»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_purchases', function (Blueprint $table) {
            if (!Schema::hasColumn('inventory_purchases', 'landed_amount')) {
                $table->decimal('landed_amount', 14, 2)->default(0);
            }
            if (!Schema::hasColumn('inventory_purchases', 'landed_currency')) {
                $table->string('landed_currency', 4)->nullable();
            }
            if (!Schema::hasColumn('inventory_purchases', 'landed_rate')) {
                $table->decimal('landed_rate', 14, 4)->nullable();
            }
            if (!Schema::hasColumn('inventory_purchases', 'landed_usd')) {
                $table->decimal('landed_usd', 14, 2)->default(0);
            }
            if (!Schema::hasColumn('inventory_purchases', 'landed_unit_usd')) {
                $table->decimal('landed_unit_usd', 12, 4)->default(0);
            }
            if (!Schema::hasColumn('inventory_purchases', 'landed_note')) {
                $table->string('landed_note', 255)->nullable();
            }
            if (!Schema::hasColumn('inventory_purchases', 'landed_account_id')) {
                // con su llave a la caja (sin la tabla de la caja, una base de pruebas, solo la columna)
                Schema::hasTable('financial_accounts')
                    ? $table->foreignId('landed_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete()
                    : $table->unsignedBigInteger('landed_account_id')->nullable();
            }
            if (!Schema::hasColumn('inventory_purchases', 'expected_total_usd')) {
                $table->decimal('expected_total_usd', 14, 2)->nullable();
            }
            if (!Schema::hasColumn('inventory_purchases', 'arrived_at')) {
                $table->dateTime('arrived_at')->nullable();
            }
        });
        if (Schema::hasTable('expenses') && !Schema::hasColumn('expenses', 'inventory_purchase_id')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->foreignId('inventory_purchase_id')->nullable()->after('inventory_trip_id')->constrained('inventory_purchases')->nullOnDelete();
            });
        }
        $this->fill();
    }

    /** Lo esperado en USD y el día en que llegó, de las compras de antes que se anotaron «por recibir». */
    private function fill(): void
    {
        $hasCount = Schema::hasColumn('inventory_purchases', 'count_required');
        $rows = DB::table('inventory_purchases')->whereNotNull('expected_at')->whereNotNull('expected_quantity')
            ->get(['id', 'status', 'currency', 'expected_total_amount', 'received_at', 'expected_total_usd', 'arrived_at', ...($hasCount ? ['count_required'] : [])]);
        if ($rows->isEmpty()) {
            return;
        }
        $ids = $rows->pluck('id')->all();
        // El momento en que se tocó «Recibir» en una compra que después contó una agencia (las que nacieron esperando el conteo no
        // tienen un «antes»: se registraron al llegar)
        $tapped = [];
        $bornAtAgency = [];
        if (Schema::hasTable('inventory_audit_logs')) {
            foreach (DB::table('inventory_audit_logs')->where('entity_type', 'inventory_purchase')->where('action', 'purchase_awaiting_count')
                ->whereIn('entity_id', $ids)->orderBy('id')->get(['entity_id', 'before', 'created_at']) as $log) {
                if ($log->before === null || $log->before === 'null') {
                    $bornAtAgency[(int) $log->entity_id] = true;
                } else {
                    $tapped[(int) $log->entity_id] ??= $log->created_at;
                }
            }
        }
        $ordered = [];
        if (Schema::hasTable('financial_audit_logs')) {
            foreach (DB::table('financial_audit_logs')->where('subject_type', 'inventory_purchase')->where('action', 'inventory_purchase_ordered')
                ->whereIn('subject_id', $ids)->orderBy('id')->get(['subject_id', 'after']) as $log) {
                $after = is_string($log->after) ? json_decode($log->after, true) : (array) $log->after;
                if (is_array($after) && is_numeric($after['total_usd'] ?? null)) {
                    $ordered[(int) $log->subject_id] ??= round((float) $after['total_usd'], 2);
                }
            }
        }
        foreach ($rows as $r) {
            $id = (int) $r->id;
            $atAgency = $hasCount && (bool) $r->count_required;
            if ($atAgency && (isset($bornAtAgency[$id]) || !isset($tapped[$id]))) {
                continue; // se registró al llegar a una agencia: no tiene con qué compararse
            }
            $set = [];
            if ($r->expected_total_usd === null) {
                $usd = $ordered[$id] ?? (in_array($r->currency, ['USD', 'USDT'], true) && $r->expected_total_amount !== null ? round((float) $r->expected_total_amount, 2) : null);
                if ($usd !== null) {
                    $set['expected_total_usd'] = $usd;
                }
            }
            if ($r->arrived_at === null) {
                $arrived = $atAgency ? $tapped[$id] : ($r->status === 'received' ? $r->received_at : null);
                if ($arrived !== null) {
                    $set['arrived_at'] = $arrived;
                }
            }
            if ($set !== []) {
                DB::table('inventory_purchases')->where('id', $id)->update($set);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'inventory_purchase_id')) {
            Schema::table('expenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('inventory_purchase_id'));
        }
        Schema::table('inventory_purchases', function (Blueprint $table) {
            if (Schema::hasColumn('inventory_purchases', 'landed_account_id')) {
                Schema::hasTable('financial_accounts') ? $table->dropConstrainedForeignId('landed_account_id') : $table->dropColumn('landed_account_id');
            }
        });
        Schema::table('inventory_purchases', function (Blueprint $table) {
            foreach (['landed_amount', 'landed_currency', 'landed_rate', 'landed_usd', 'landed_unit_usd', 'landed_note', 'expected_total_usd', 'arrived_at'] as $c) {
                if (Schema::hasColumn('inventory_purchases', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};

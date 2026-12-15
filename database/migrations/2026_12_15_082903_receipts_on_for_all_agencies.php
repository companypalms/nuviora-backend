<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * .227 (S10 «La agencia firma lo que recibe y cuenta a ciegas»). Dueño, 15/12/2026: «dame la versión ya con los interruptores
 * encendidos para yo no tener que hacer mucho». Al publicar, enciende la recepción contada y firmada
 * (Inventory\Receipts::SETTING_SWITCH, «custody.receipts_on»: {id de la agencia: desde cuándo}) en TODAS las agencias activas
 * en ese momento (rol «Agencia», sin desactivar), con «desde» = el momento de esta migración. Cada agencia que enciende queda
 * en la auditoría del inventario (receipts_on, «Encendida al publicar la .227»), como cuando el dueño toca el interruptor.
 *
 * Lo que ya estaba en camino: un traslado que salió antes de encender (en tránsito, sin contar) hacia la bodega de una de esas
 * agencias también lo cuenta y lo firma ella al recibirlo (count_required = true, también en la auditoría:
 * transfer_count_required). Lo que todavía no sale (pendiente o preparando) y las compras por recibir ya lo cuentan solos: se
 * decide al salir el traslado o al recibir la compra, y la agencia ya está encendida.
 *
 * Solo agrega o pone el ajuste y marca esos traslados (no crea ni borra tablas ni columnas). Si se corre otra vez no cambia
 * nada: la agencia que ya estaba encendida conserva su «desde» y no se anota dos veces. Sin avisos por la campanita: lo explica
 * el aviso «Novedades» de la .227 (novedades-227). Volver atrás apaga solo lo que encendió esta migración y desmarca los
 * traslados que marcó y que todavía no se contaron.
 */
return new class extends Migration
{
    private const KEY = 'custody.receipts_on';

    private const REASON = 'Encendida al publicar la v2026.10.30.227 (decisión del dueño, 15/12/2026): la recepción contada y firmada, en todas las agencias activas.';

    private const TRANSFER_REASON = 'Ya venía en camino al publicar la v2026.10.30.227: lo cuenta y lo firma la agencia al recibirlo.';

    public function up(): void
    {
        if (!$this->ready()) {
            return;
        }
        $now = now();
        $since = $now->format('Y-m-d H:i:s');
        $agencies = DB::table('users as u')->join('roles as r', 'r.id', '=', 'u.role_id')->where('r.description', 'Agencia')
            ->when(Schema::hasColumn('users', 'deactivated_at'), fn ($q) => $q->whereNull('u.deactivated_at'))
            ->orderBy('u.id')->pluck('u.id')->map(fn ($id) => (int) $id)->all();
        if ($agencies === []) {
            return;
        }

        DB::transaction(function () use ($agencies, $since, $now) {
            $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
            $all = $this->decode($row?->value);
            $turnedOn = [];
            foreach ($agencies as $id) {
                if (isset($all[$id]) && (string) $all[$id] !== '') {
                    continue; // ya estaba encendida: conserva su «desde»
                }
                $all[$id] = $since;
                $turnedOn[] = $id;
            }
            if ($turnedOn !== []) {
                $value = json_encode((object) $all);
                if ($row) {
                    DB::table('settings')->where('key', self::KEY)->update(['value' => $value, 'updated_at' => $now]);
                } else {
                    DB::table('settings')->insert(['key' => self::KEY, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
                }
                foreach ($turnedOn as $id) {
                    DB::table('inventory_audit_logs')->insert([
                        'user_id' => null,
                        'action' => 'receipts_on',
                        'entity_type' => 'user',
                        'entity_id' => $id,
                        'before' => json_encode(['agency_id' => $id, 'switch' => false, 'since' => null]),
                        'after' => json_encode(['agency_id' => $id, 'switch' => true, 'since' => $since]),
                        'reason' => self::REASON,
                        'created_at' => $now,
                    ]);
                }
            }

            // Lo que ya venía en camino hacia esas agencias: también lo cuentan y lo firman ellas
            $warehouses = DB::table('warehouses')->whereIn('user_id', $agencies)->pluck('id')->all();
            if ($warehouses === []) {
                return;
            }
            $transfers = DB::table('inventory_transfers')->where('status', 'in_transit')->whereIn('to_warehouse_id', $warehouses)
                ->where('count_required', false)->whereNull('counted_at')->orderBy('id')->lockForUpdate()->pluck('id')->all();
            foreach ($transfers as $transferId) {
                DB::table('inventory_transfers')->where('id', $transferId)->update(['count_required' => true, 'updated_at' => $now]);
                DB::table('inventory_audit_logs')->insert([
                    'user_id' => null,
                    'action' => 'transfer_count_required',
                    'entity_type' => 'inventory_transfer',
                    'entity_id' => (int) $transferId,
                    'before' => json_encode(['count_required' => false]),
                    'after' => json_encode(['count_required' => true]),
                    'reason' => self::TRANSFER_REASON,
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
        DB::transaction(function () {
            $now = now();
            $row = DB::table('settings')->where('key', self::KEY)->lockForUpdate()->first();
            $all = $this->decode($row?->value);
            foreach (DB::table('inventory_audit_logs')->where('action', 'receipts_on')->where('reason', self::REASON)->get(['entity_id', 'after']) as $log) {
                $id = (int) $log->entity_id;
                $since = json_decode((string) $log->after, true)['since'] ?? null;
                if (isset($all[$id]) && $since !== null && (string) $all[$id] === (string) $since) {
                    unset($all[$id]); // solo si sigue encendida desde esta migración (no si el dueño la volvió a encender)
                }
            }
            if ($row) {
                DB::table('settings')->where('key', self::KEY)->update(['value' => json_encode((object) $all), 'updated_at' => $now]);
            }
            $ids = DB::table('inventory_audit_logs')->where('action', 'transfer_count_required')->where('reason', self::TRANSFER_REASON)->pluck('entity_id')->all();
            if ($ids !== []) {
                DB::table('inventory_transfers')->whereIn('id', $ids)->where('status', 'in_transit')->whereNull('counted_at')
                    ->update(['count_required' => false, 'updated_at' => $now]);
            }
        });
    }

    /** Las tablas que usa (y la columna de la .204): sin ellas no hace nada. */
    private function ready(): bool
    {
        return Schema::hasTable('settings') && Schema::hasTable('users') && Schema::hasTable('roles') && Schema::hasTable('inventory_audit_logs')
            && Schema::hasTable('warehouses') && Schema::hasTable('inventory_transfers') && Schema::hasColumn('inventory_transfers', 'count_required');
    }

    /** El ajuste guardado ({id: desde}), como lo lee Receipts::switches(). */
    private function decode(?string $value): array
    {
        $decoded = json_decode((string) $value, true);
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $id => $since) {
            if ((int) $id > 0 && (string) $since !== '') {
                $out[(int) $id] = (string) $since;
            }
        }

        return $out;
    }
};

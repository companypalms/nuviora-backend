<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CLIENTE (S4 + S9 del estudio de la seguridad del inventario). Dueño, 15/12/2026: «dame la versión ya con los interruptores
 * encendidos para yo no tener que hacer mucho». Al publicar enciende los dos interruptores de los mensajes al cliente, con
 * «desde» = el momento de esta migración:
 * - «Preguntar al cliente» (clients.ask_delivery_on_at): «¿Te lo entregaron?» después de cancelar lo que salió. Con el flujo
 *   viejo de n8n, al cliente le llega `cancelado_basico` y la pregunta no sale (un solo mensaje,
 *   DeliveryQuestion::n8nSentCancelled); sale cuando el dueño importa el flujo nuevo.
 * - «Avisar al cliente antes de recibir» (clients.pay_notice_on_at): la cuenta de la tienda y el monto en bolívares al pasar a
 *   «En ruta», a quien paga por pago móvil. No depende de n8n.
 * Encendidos, sin la plantilla «Activa» (aprobada) en Meta no mandan nada y la pantalla lo dice.
 *
 * Solo pone el ajuste si todavía no existe (como la recepción firmada de la .227): si el dueño ya lo encendió o lo apagó, no se
 * toca, y correrla otra vez no cambia nada. Cada uno que enciende queda en el registro del inventario (clients_question_on y
 * clients_pay_on, «Encendido al publicar»), como cuando el dueño toca el interruptor. Volver atrás apaga solo lo que encendió
 * esta migración y que nadie volvió a tocar.
 */
return new class extends Migration
{
    private const SWITCHES = [
        'question' => 'clients.ask_delivery_on_at',
        'pay' => 'clients.pay_notice_on_at',
    ];

    private const REASON = 'Encendido al publicar (decisión del dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos»).';

    public function up(): void
    {
        if (!$this->ready()) {
            return;
        }
        $now = now();
        $since = $now->format('Y-m-d H:i:s');
        DB::transaction(function () use ($now, $since) {
            foreach (self::SWITCHES as $switch => $key) {
                if (DB::table('settings')->where('key', $key)->lockForUpdate()->exists()) {
                    continue; // ya existe (encendido o apagado por el dueño): no se toca
                }
                DB::table('settings')->insert(['key' => $key, 'value' => $since, 'created_at' => $now, 'updated_at' => $now]);
                DB::table('inventory_audit_logs')->insert([
                    'user_id' => null,
                    'action' => "clients_{$switch}_on",
                    'entity_type' => 'setting',
                    'entity_id' => null,
                    'before' => json_encode(['on' => false]),
                    'after' => json_encode(['on' => true, 'since' => $since]),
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
        DB::transaction(function () {
            foreach (self::SWITCHES as $switch => $key) {
                $log = DB::table('inventory_audit_logs')->where('action', "clients_{$switch}_on")->where('reason', self::REASON)->latest('id')->first(['after']);
                $since = $log ? (json_decode((string) $log->after, true)['since'] ?? null) : null;
                // solo si sigue encendido desde esta migración (no si el dueño lo apagó o lo volvió a encender)
                if ($since !== null && (string) DB::table('settings')->where('key', $key)->value('value') === (string) $since) {
                    DB::table('settings')->where('key', $key)->update(['value' => '', 'updated_at' => now()]);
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

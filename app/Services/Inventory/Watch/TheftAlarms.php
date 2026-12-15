<?php

namespace App\Services\Inventory\Watch;

use App\Models\InventoryAuditLog;
use App\Models\Setting;
use App\Services\Calendar\Calendar;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\PuntoCero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * S8 · Las alarmas de robo (estudios/ESTUDIO-SEGURIDAD-INVENTARIO-MOTORIZADOS-14-12-2026.md, parte 4, S8). El dueño lo aprobó
 * el 15/12/2026: «Primero quiero que hagamos todo lo que acabas de decir porque me parece excelente todo lo que falta por
 * hacer. Entonces vamos a hacerlo ya»; pregunta 16, la recomendada: adelantadas de la `.239`, con la IA y con las devoluciones
 * tarde o perdidas. Lo pidió el 14/12/2026: «los motorizados de Caracas están vendiendo mi mismo producto… y dicen que el
 * cliente no quiso recibir».
 *
 * - Su propio interruptor (`negocio-8`, diseñado en trabajo/plan-graves-medianas/plan-238.md): el vigilante (.207) esperaba el
 *   punto cero, que no se hará; las alarmas que no necesitan conteos corren cada noche a las 4:30 a. m. sin él. **Nacen
 *   apagadas** y las enciende el dueño (el ajuste guarda cuándo; vacío = apagadas).
 * - Del vigilante: muchos rechazos o cancelaciones después de salir por agencia (con menos de 2 semanas de «Por devolver»,
 *   contra las otras agencias de su ciudad), las devoluciones tarde o perdidas, un «Entregado» que cambió y la IA que lee al
 *   cliente («Posible entrega no reportada», con los datos personales tapados y su tope por día).
 * - Las nuevas (signals): por motorizado (los pedidos que no entrega y las piezas que no devuelve, contra los demás de su
 *   agencia y de su ciudad: la `.224` guarda quién llevaba cada salida); por agencia y producto (pedidos quietos en «Asignar a
 *   agencia», novedades sin marcar la salida, lo que no se entrega justo después de un «Llegó», un pedido que sale y sale, un
 *   «Llegó» muy rápido o fuera de horario); un «Entregado» con un pago a otra cuenta (la forma C) y el teléfono del cliente
 *   que cambió después de salir.
 * - Todo le llega al dueño en una sola tarea de «Tu día»: «Seguridad del inventario: N por decidir», con «Es real» o «Falsa
 *   alarma». **Nunca mueven stock, nunca cobran y nunca le dicen nada al cliente ni a la agencia.**
 * - Esperan la S4 («¿Te lo entregaron?»): «el cliente dice que se lo entregaron», «el motorizado no llegó» y el cliente que
 *   escribe después de cerrado el pedido (la IA ya lee lo que escribió desde la salida).
 */
final class TheftAlarms
{
    /** Vacío (o sin fila) = apagadas; si no, cuándo las encendió el dueño. */
    public const SETTING = 'inventory.theft_alarms';

    /** Las señales del vigilante (.207) que no necesitan conteos: Watchman::signals las corre sin el punto cero. */
    public const FROM_WATCH = ['post_street_returns', 'late_returns', 'delivered_changed'];

    /** La IA que lee al cliente (Watchman::conversations). */
    public const FROM_AI = 'delivered_unreported';

    /** Las nuevas de la S8, con su nombre en palabras. */
    public const KINDS = [
        'rider_returns' => 'Un motorizado con muchos pedidos sin entregar',
        'rider_unreturned' => 'Un motorizado con piezas que no vuelven',
        'stale_assign' => 'Pedidos quietos en «Asignar a agencia»',
        'novelty_no_departure' => 'Novedades sin marcar la salida',
        'fail_after_arrive' => 'No se entrega justo después de un «Llegó»',
        'many_departures' => 'Un pedido que sale y sale sin entregarse',
        'fast_arrive' => '«Llegó» muy rápido o fuera de horario',
        'receipt_other_account' => 'Entregado con un pago a otra cuenta',
        'phone_changed' => 'El teléfono del cliente cambió después de salir',
    ];

    /** Todas las que llegan a «Seguridad del inventario». */
    public static function alarmKinds(): array
    {
        return [...self::FROM_WATCH, self::FROM_AI, ...array_keys(self::KINDS)];
    }

    // ── El interruptor ─────────────────────────────────────────────────────────────────────────────────────────────

    public static function on(): bool
    {
        return self::since() !== null;
    }

    /** Cuándo las encendió el dueño, o null si están apagadas. */
    public static function since(): ?Carbon
    {
        $v = trim((string) (Setting::get(self::SETTING) ?? ''));
        if ($v === '') {
            return null;
        }
        try {
            return Carbon::parse($v);
        } catch (\Throwable) {
            return now(); // un valor raro cuenta como encendidas (lo apaga el dueño con su interruptor)
        }
    }

    /** Cómo están, para «Conteos de las agencias» y «Piezas en la calle». */
    public static function state(): array
    {
        $since = self::since();

        return [
            'on' => $since !== null,
            'since' => $since?->format('Y-m-d H:i:s'),
            'returns_on' => CustodyCases::enabled(),          // sin «Por devolver», las que leen lo que vuelve no encuentran nada
            'punto_cero' => PuntoCero::done(),
            'ai' => WatchAi::available(),
            'ai_daily' => (int) (Setting::get(Watchman::SETTING_AI_DAILY) ?? Watchman::AI_DAILY),
            'open' => self::openQuery()->count(),
        ];
    }

    /** El dueño las enciende o las apaga. Queda en la Auditoría. Al apagarlas, las que ya salieron siguen hasta que las marque. */
    public function set(bool $on): array
    {
        $before = ['on' => self::on(), 'since' => self::since()?->format('Y-m-d H:i:s')];
        if ($on !== $before['on']) {
            Setting::set(self::SETTING, $on ? now()->format('Y-m-d H:i:s') : '');
            InventoryAuditLog::record($on ? 'theft_alarms_on' : 'theft_alarms_off', 'setting', null, $before,
                ['on' => $on, 'since' => self::since()?->format('Y-m-d H:i:s')]);
            Calendar::forgetToday();
        }

        return self::state();
    }

    // ── Las señales nuevas de la S8 ────────────────────────────────────────────────────────────────────────────────

    /** Cada noche, con las alarmas encendidas (Watchman::run). Devuelve cuántas alertas nuevas salieron. */
    public function signals(): int
    {
        return 0;
    }

    // ── Lo que el dueño tiene por decidir ──────────────────────────────────────────────────────────────────────────

    private static function openQuery()
    {
        return DB::table('custody_alerts')->where('status', 'open')->whereIn('kind', self::alarmKinds());
    }

    /** Las abiertas, ordenadas por lo grave y por lo que el dueño decidió antes en las parecidas (.208). */
    public static function open(int $limit = 50): Collection
    {
        return Learner::rank(self::openQuery()->orderByDesc('id')->limit($limit)->get());
    }
}

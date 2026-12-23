<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\User;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Payments\UndeliveredRefunds;
use App\Support\SchemaCheck;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * .241 (pedidos-4, la única excepción a «un cancelado lo saca solo el dueño»; pregunta 10 del estudio de la seguridad del
 * inventario y pregunta 58 de trabajo/PENDIENTES.md; decisión del dueño del 15/12/2026, por el chat: «De la 4 estoy de acuerdo
 * con la A», es decir la (b) del cruce con esta única excepción, ver CancelledLock): la vendedora del pedido puede reabrir un pedido cancelado cuando el cliente tocó «Todavía lo quiero» en la pregunta «¿Te lo
 * entregaron?» (Clients\DeliveryQuestion) y no pasaron las 72 horas desde que se le mandó la pregunta. Lo pasa a «Llamado 1»
 * desde el menú de estados, y desde ahí sigue su flujo (regla 7). Reprogramarlo directo («Postponer Orden» o un «Programado…»)
 * sigue siendo solo del Admin.
 *
 * Cuenta la última pregunta del pedido: si volvió a salir y se canceló otra vez, la «Todavía lo quiero» de la salida anterior ya
 * no vale. Y la respuesta sirve para reabrirlo UNA vez (revisión de la .241, 15/12/2026): si después de la pregunta alguien ya
 * lo sacó de «Cancelado» o «Rechazado» (la vendedora, el Admin) y se volvió a cancelar sin salir otra vez, no hay pregunta
 * nueva y la vieja ya se usó. Antes la vendedora podía reabrirlo y cancelarlo cuantas veces quisiera en las 72 horas, y cada
 * vuelta le llegaba a n8n. Sin la tabla de la pregunta (el código antes que su migración) no hay excepción.
 */
final class StillWantsReopen
{
    public const TARGET = OrderStatus::LLAMADO_1;

    /** Los estados de los que «reabrir» es sacarlo: la pregunta nace al pasar a uno de ellos (DeliveryQuestion::onStatusChange). */
    private const CLOSED = [OrderStatus::CANCELADO, OrderStatus::RECHAZADO];

    /**
     * La última pregunta del pedido cancelado, si el cliente tocó «Todavía lo quiero» y nadie lo reabrió todavía con esa
     * respuesta. Sin mirar las 72 horas: es lo que le dice al dueño que el cliente lo quiere (él no tiene plazo).
     */
    public static function wants(Order $order): ?DeliveryCheck
    {
        if ($order->status?->description !== OrderStatus::CANCELADO || !SchemaCheck::hasTable('delivery_checks')) {
            return null;
        }
        $check = DeliveryCheck::where('order_id', $order->id)->latest('id')->first();
        if (!$check || $check->answer !== 'wants') {
            return null;
        }

        return self::usedAfter($order, $check->triggered_at ?? $check->sent_at) ? null : $check;
    }

    /** La de wants(), si además la pregunta salió hace 72 horas o menos: la que deja reabrirlo a la vendedora. */
    public static function check(Order $order): ?DeliveryCheck
    {
        $check = self::wants($order);

        return $check && $check->sent_at && $check->sent_at->gte(now()->subHours(DeliveryQuestion::LINK_HOURS)) ? $check : null;
    }

    /** Hasta cuándo se puede reabrir (las 72 horas de la pregunta), o null si hoy no se puede. */
    public static function until(Order $order): ?Carbon
    {
        return self::check($order)?->sent_at?->copy()->addHours(DeliveryQuestion::LINK_HOURS);
    }

    /** Si este usuario (la vendedora del pedido) lo puede pasar de «Cancelado» a «Llamado 1». */
    public static function allows(?User $user, Order $order): bool
    {
        return $user !== null && $user->role?->description === 'Vendedor' && (int) $order->agent_id === (int) $user->id
            && self::check($order) !== null && !UndeliveredRefunds::blocksReopen($order); // 23/12/2026: ya se le devolvió el dinero
    }

    /**
     * Si desde $since el pedido ya salió de «Cancelado» o «Rechazado» a otro estado (el historial de estados,
     * OrderTrackingObserver). Un cambio de vendedora sin cambio de estado, o pasar de «Rechazado» a «Cancelado», no cuenta.
     */
    private static function usedAfter(Order $order, $since): bool
    {
        if (!$since || !SchemaCheck::hasTable('order_tracking_comprehensive_logs')) {
            return false;
        }
        $closed = DB::table('statuses')->whereIn('description', self::CLOSED)->pluck('id')->all();

        return DB::table('order_tracking_comprehensive_logs')->where('order_id', $order->id)
            ->where('created_at', '>=', Carbon::parse($since)->toDateTimeString())
            ->whereIn('from_status_id', $closed)->whereNotIn('to_status_id', $closed)
            ->exists();
    }
}

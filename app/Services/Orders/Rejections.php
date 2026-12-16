<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Services\Clients\DeliveryQuestion;
use App\Support\SchemaCheck;

/**
 * Por qué el cliente no recibió el pedido en la puerta (panel-y-reportes-12 = negocio-5; dueño, 14/12/2026). La pregunta 59 de
 * trabajo/PENDIENTES.md, con la recomendada: UNA lista que junta las dos. Se elige al marcar «Rechazado» (orders.rejection_reason,
 * con la nota opcional en rejection_note; si lo pide el Master, en su solicitud: order_rejection_reviews.reason) y, como el
 * motivo de la lista, al cancelar un pedido que ya salió con el motorizado (order_cancellations.category: Cancellations::category
 * con $door). «Pérdidas» la cuenta en «¿Por qué no lo recibieron?». La misma lista está en el panel (src/common/doorReasons.ts):
 * si se cambia aquí, se cambia allá. Las claves caben en 20 letras y ninguna es de la lista de siempre al cancelar.
 */
final class Rejections
{
    /** En este orden se muestran (botones y «Pérdidas»). */
    public const REASONS = [
        'sin_dinero' => 'No tenía el dinero',
        'no_esperaba' => 'No era lo que esperaba',
        'no_estaba' => 'No contesta o no estaba',
        'otro_dia' => 'Lo quiere otro día',
        'no_pidio' => 'Dice que no pidió',
        'dice_entregado' => 'Dice que sí se lo entregaron',
        'motorizado_no_llego' => 'Dice que el motorizado no llegó',
        'otro_puerta' => 'Otro',
    ];

    /**
     * «Otro» pide escribir por qué (como los motivos de cambio y de devolución, ReturnReasons). Su clave no es «otro», que ya es
     * de la lista de siempre al cancelar (Cancellations::CATEGORIES): así «Pérdidas» sabe de qué lista vino cada cancelación.
     */
    public const OTHER = 'otro_puerta';

    /** Lo de antes (sin motivo de la lista). */
    public const NONE = 'none';

    public const NONE_LABEL = 'Sin motivo elegido';

    public const NOTE_MAX = 255;

    public const NOTE_MISSING = 'Con «Otro», escribe por qué no lo recibió.';

    /** La clave, si es de la lista; si no, null. */
    public static function reason(?string $key): ?string
    {
        return $key !== null && array_key_exists($key, self::REASONS) ? $key : null;
    }

    /** El motivo en palabras; null si no tiene o no es de la lista. */
    public static function label(?string $key): ?string
    {
        return $key !== null ? (self::REASONS[$key] ?? null) : null;
    }

    /** La nota: sin espacios de más, vacía = null, hasta 255 letras. */
    public static function note(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, self::NOTE_MAX);
    }

    public static function missingMessage(): string
    {
        return 'Elige por qué el cliente no recibió el pedido.';
    }

    /** Lo que falta para guardar el rechazo (el motivo, o la nota con «Otro»), o null si está completo. */
    public static function problem(?string $reason, ?string $note): ?string
    {
        if (self::reason($reason) === null) {
            return self::missingMessage();
        }

        return $reason === self::OTHER && self::note($note) === null ? self::NOTE_MISSING : null;
    }

    /** La línea del historial del pedido: «Rechazado en la puerta: No tenía el dinero · dice que vuelve el viernes». */
    public static function logLine(?string $reason, ?string $note): string
    {
        return 'Rechazado en la puerta: ' . (self::label($reason) ?? self::NONE_LABEL) . ($note ? " · {$note}" : '');
    }

    /**
     * Si el pedido ya salió con el motorizado: está «Rechazado» o «Por aprobar rechazo», o salió a la calle desde que se apartó
     * su pieza (la misma cuenta de «¿Te lo entregaron?», DeliveryQuestion::leftAt). Una encomienda no sale con un motorizado:
     * sigue con la lista de siempre. Al cancelar un pedido que salió, el motivo de la lista es de esta lista.
     */
    public static function wentOut(Order $order): bool
    {
        if ($order->courier_shipment) {
            return false;
        }
        if (in_array($order->status?->description, [OrderStatus::RECHAZADO, OrderStatus::POR_APROBAR_RECHAZO], true)) {
            return true;
        }
        if (!SchemaCheck::hasTable('inventory_movements') || !SchemaCheck::hasTable('order_tracking_comprehensive_logs')) {
            return false;
        }
        try {
            return app(DeliveryQuestion::class)->leftAt($order) !== null;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** La lista para el panel: [{key, label}], en orden. */
    public static function forScreen(): array
    {
        return array_map(fn ($k, $l) => ['key' => $k, 'label' => $l], array_keys(self::REASONS), self::REASONS);
    }
}

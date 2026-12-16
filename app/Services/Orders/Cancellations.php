<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderCancellation;
use Illuminate\Support\Collection;

/**
 * Motivos de cancelación (dueño, 2026-10-29): quien cancela una orden escribe por qué, y el motivo queda en
 * order_cancellations para analizarlo después y mejorar la operación. Lo que cancela el sistema queda con su motivo.
 */
class Cancellations
{
    public const MIN_REASON = 5;

    /**
     * El motivo de la lista (dueño, 2026-10-29), además del escrito. La misma lista está en el panel
     * (nuviora-frontend/src/components/orders/cancelReason.ts): si se cambia aquí, se cambia allá.
     */
    public const CATEGORIES = [
        'no_contesta' => 'No contesta / no se pudo contactar',
        'no_lo_quiere' => 'Ya no lo quiere / se arrepintió',
        'dinero' => 'No tiene el dinero / precio',
        'duplicado' => 'Pedido duplicado o de prueba',
        'zona' => 'Fuera de zona / dirección no clara',
        'sin_stock' => 'Sin stock',
        'demora' => 'Tardó mucho la entrega',
        'otro' => 'Otro',
    ];

    /** Lo que cancela el cierre de la jornada (no se elige: lo pone el sistema). */
    public const SYSTEM_CATEGORY = 'sistema';

    /** .198: lo que el sistema cancela por llevar más de 30 días en "Sin Stock" (StaleSinStock). No le cuenta a la vendedora. */
    public const STALE_STOCK_CATEGORY = 'sin_stock_vencido';

    /** .201: lo que el sistema cancela en el punto cero porque nadie lo tocó en 7 días (PuntoCero). No le cuenta a la vendedora. */
    public const FORGOTTEN_CATEGORY = 'olvidado';

    /** Lo que cancela el sistema por su cuenta y no le cuenta a la vendedora en sus cancelaciones. */
    public const NOT_THE_SELLERS = [self::STALE_STOCK_CATEGORY, self::FORGOTTEN_CATEGORY];

    /**
     * El motivo de la lista, o null si no es uno de la lista. panel-y-reportes-12 (la pregunta 59, «UNA lista que junte las
     * dos»): si el pedido ya salió con el motorizado ($door, Rejections::wentOut), la lista es la de la puerta (Rejections::REASONS),
     * la misma de «Rechazado»; si no, la de siempre.
     */
    public static function category(?string $key, bool $door = false): ?string
    {
        return $door ? Rejections::reason($key) : ($key !== null && array_key_exists($key, self::CATEGORIES) ? $key : null);
    }

    public static function missingCategoryMessage(bool $door = false): string
    {
        return $door ? 'Este pedido ya salió con el motorizado: elige por qué no lo recibió.' : 'Elige el motivo de la cancelación de la lista.';
    }

    /** El motivo de una cancelación en palabras, de cualquiera de las dos listas; null si no es de ninguna. */
    public static function label(?string $key): ?string
    {
        return $key !== null ? (self::CATEGORIES[$key] ?? Rejections::label($key)) : null;
    }

    /** El motivo escrito, o null si no llega al mínimo. */
    public static function reason(?string $text): ?string
    {
        $text = trim((string) $text);

        return mb_strlen($text) >= self::MIN_REASON ? $text : null;
    }

    public static function missingReasonMessage(): string
    {
        return 'Escribe el motivo de la cancelación (mínimo ' . self::MIN_REASON . ' caracteres).';
    }

    /** Una persona canceló la orden (ya está en "Cancelado"). */
    public static function recordByUser(Order $order, int $previousStatusId, string $reason, int $userId, ?string $category = null): OrderCancellation
    {
        Order::whereKey($order->id)->update(['cancelled_at' => now()]);

        return OrderCancellation::create([
            'order_id' => $order->id,
            'user_id' => $userId,
            'reason' => $reason,
            'category' => $category,
            'source' => 'user',
            'status' => 'approved',
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
            'previous_status_id' => $previousStatusId,
        ]);
    }

    /**
     * El sistema canceló estas órdenes en bloque (ya están en "Cancelado"). Sin observer: quien cancela ya deja su
     * propia nota en el historial.
     *
     * @param Collection<int, Order> $orders  con el estado que tenían antes de cancelarse
     * @param callable(Order): string $reason
     */
    public static function recordBySystem(Collection $orders, callable $reason, string $category = self::SYSTEM_CATEGORY): void
    {
        $now = now();
        OrderCancellation::insert($orders->map(fn (Order $o) => [
            'order_id' => $o->id,
            'user_id' => null,
            'reason' => $reason($o),
            'category' => $category,
            'source' => 'system',
            'status' => 'approved',
            'reviewed_at' => $now,
            'previous_status_id' => $o->status_id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->values()->all());
    }
}

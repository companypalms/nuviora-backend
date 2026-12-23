<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\User;
use App\Support\SchemaCheck;

/**
 * El formulario en 2 pasos, paso 2A (dueño, 21/12/2026, pregunta 5): el teléfono desde donde el cliente hizo el pago móvil
 * (order_payments.payer_phone). Sirve para que la vendedora o el Admin encuentren el pago en el banco cuando la foto no se lee
 * bien; nada lo compara solo (ni la IA ni la conciliación).
 *
 * Quién lo ve: la vendedora (también la líder), el Admin, el Gerente y el Master (el Master, con la misma regla que el resto de
 * los datos del pago: aprueba comprobantes y ve todos los pedidos, secciones/roles-y-permisos › regla 50). Nunca la agencia,
 * el repartidor ni el operador logístico. El modelo lo esconde de entrada (OrderPayment::$hidden): aquí se muestra solo a
 * esos roles, en las respuestas del pedido que traen los pagos. Nunca va a Meta, a n8n, al borrador ni a la exportación.
 */
final class PayerPhone
{
    /**
     * Los roles que lo ven (en minúsculas). Los mismos «super roles» que usa OrderAccess::SUPER_ROLES y el resto del sistema
     * ('manager' es el nombre viejo del Gerente que esas listas todavía aceptan; hoy ningún rol se llama así). La vendedora y
     * la líder: cualquier rol que diga «vende».
     */
    private const ROLES = ['admin', 'gerente', 'manager', 'master'];

    public static function canSee(?User $user): bool
    {
        $role = strtolower(trim((string) $user?->role?->description));

        return $role !== '' && (in_array($role, self::ROLES, true) || str_contains($role, 'vende'));
    }

    /**
     * Le muestra el teléfono del pago a quien lo puede ver, en los pagos ya cargados de cada pedido (antes de toArray()).
     *
     * @param Order|iterable<Order>|null $orders
     */
    public static function reveal(Order|iterable|null $orders, ?User $user): void
    {
        if ($orders === null || !self::canSee($user)) {
            return;
        }
        foreach ($orders instanceof Order ? [$orders] : $orders as $order) {
            if ($order instanceof Order && $order->relationLoaded('payments')) {
                $order->payments->each->makeVisible('payer_phone');
            }
        }
    }

    /** Si la columna ya está (el código nuevo puede llegar al servidor antes que su migración: entonces no se guarda). */
    public static function stored(): bool
    {
        return SchemaCheck::hasColumn('order_payments', 'payer_phone');
    }
}

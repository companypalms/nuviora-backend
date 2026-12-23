<?php

namespace App\Constants;

/**
 * .249 (negocio-6 e inventario-3; dueño, 14/12/2026): por qué cambia o devuelve el cliente. Se elige al «Generar
 * Cambio» (orders.exchange_reason, con la nota de «Otro» en exchange_reason_note) y al «Registrar devolución»
 * (order_refunds.reason, con la nota en notes). Lo de antes no tiene motivo: se trata como defecto y en «Pérdidas» sale
 * «Sin motivo (de antes)». La misma lista está en el panel (src/common/returnReasons.ts).
 */
final class ReturnReasons
{
    /** Por talla: la pieza que devuelve el cliente está buena y vuelve a la venta en su talla. */
    public const SIZE = 'talla';

    public const DEFECT = 'defecto';

    /** «Otro» pide escribir el motivo. */
    public const OTHER = 'otro';

    /** En este orden se muestran (botones y «Pérdidas»). */
    public const LABELS = [
        'talla' => 'Talla',
        'defecto' => 'Defecto',
        'no_esperado' => 'No era lo que esperaba',
        'otro' => 'Otro',
    ];

    /**
     * La devolución del dinero de un pedido pagado que no se entregó (dueño, 23/12/2026; Payments\UndeliveredRefunds). No está en la
     * lista: no se elige, y «¿Por qué cambian o devuelven?» no la cuenta, porque el cliente no recibió nada.
     */
    public const UNDELIVERED = 'sin_entregar';

    public const UNDELIVERED_LABEL = 'No se entregó';

    public const NONE_LABEL = 'Sin motivo (de antes)';

    /** El motivo en palabras; null si no tiene (lo de antes) o si no es de la lista. */
    public static function label(?string $reason): ?string
    {
        return $reason === self::UNDELIVERED ? self::UNDELIVERED_LABEL : ($reason !== null ? (self::LABELS[$reason] ?? null) : null);
    }
}

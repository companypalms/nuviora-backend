<?php

namespace App\Services\Orders;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * El candado de un pedido (`order-status:{id}`), el mismo de «Cambiar estado», «Guardar Pagos» y «Aprobar». 23/12/2026 (devolver lo
 * pagado): también lo toman la devolución, «Asignar Repartidor» y «Postponer Orden», para que un pedido no se reabra en el mismo
 * segundo en que se le devuelve el dinero al cliente. No es reentrante: no se pide dentro de otra función que ya lo tiene.
 */
final class OrderLock
{
    /** @param callable(): JsonResponse $do */
    public static function hold(int $orderId, callable $do): JsonResponse
    {
        $lock = Cache::lock("order-status:{$orderId}", 60);
        try {
            $lock->block(20);
        } catch (LockTimeoutException $e) {
            return response()->json(['status' => false, 'message' => 'La orden se está actualizando. Intenta de nuevo en unos segundos.'], 409);
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }
}

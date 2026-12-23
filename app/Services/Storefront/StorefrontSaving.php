<?php

namespace App\Services\Storefront;

use RuntimeException;

/**
 * Píxel B (D2; plan del pago anticipado, Paso P): el candado de ese teléfono y producto (`tienda-pedido:*`) siguió tomado
 * durante toda la espera: otro envío del mismo pedido se está guardando. Solo lo lanza `StorefrontOrders::place` al tomar ese
 * candado (nunca otro candado que se agote más adentro), y el controlador contesta 409 «ya lo estamos guardando».
 */
class StorefrontSaving extends RuntimeException
{
}

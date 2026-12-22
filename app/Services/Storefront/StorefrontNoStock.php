<?php

namespace App\Services\Storefront;

use RuntimeException;

/**
 * `.172`: se acabó el stock de esa ciudad mientras el cliente llenaba el formulario (el mensaje lleva el nombre de la ciudad).
 * La venta extra (dueño, 15/12/2026): si lo que ya no hay es la venta extra que sumó, $extra lleva su nombre (se la quitamos y
 * vuelve a tocar el botón).
 * Nunca «Agotado» (dueño, 22/12/2026): también cuando lo que pidió dejó de ser una opción para él (por ejemplo, al recibir donde
 * hoy va por encomienda). La página recibe lo que hay ahora (StorefrontCatalog::stockNow) y le muestra la que sigue.
 */
class StorefrontNoStock extends RuntimeException
{
    public function __construct(public readonly string $city, public readonly ?string $extra = null)
    {
        parent::__construct($city);
    }
}

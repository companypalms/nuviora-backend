<?php

namespace App\Services\Metrics;

/**
 * Los filtros del panel del dueño: tienda, ciudad y producto (el principal del pedido, como en Finanzas › Cohortes) y, desde
 * panel-y-reportes-11 (dueño, 14/12/2026), el origen del pedido y cómo paga. Los dos nuevos van al final: los `new Filters(...)`
 * de antes siguen valiendo. Un origen o un pago que no es de la lista no filtra.
 */
final class Filters
{
    /** «Formulario propio»: entró por el formulario de la tienda (su fila en storefront_orders, WEB-…). «Shopify»: todos los demás. */
    public const ORIGINS = ['form' => 'Formulario propio', 'shopify' => 'Shopify'];

    /** «Pago adelantado»: tiene «Ya pagó» (orders.prepaid_at). «Pago al recibir»: los demás. */
    public const PAYMENTS = ['prepaid' => 'Pago adelantado', 'cod' => 'Pago al recibir'];

    public readonly ?string $origin;

    public readonly ?string $payment;

    public function __construct(
        public readonly ?int $shopId = null,
        public readonly ?int $cityId = null,
        public readonly ?int $productId = null,
        ?string $origin = null,
        ?string $payment = null,
    ) {
        $this->origin = $origin !== null && array_key_exists($origin, self::ORIGINS) ? $origin : null;
        $this->payment = $payment !== null && array_key_exists($payment, self::PAYMENTS) ? $payment : null;
    }

    /** Si hay algún filtro puesto (las metas del negocio solo se muestran sin filtros). */
    public function any(): bool
    {
        return $this->shopId !== null || $this->cityId !== null || $this->productId !== null || $this->origin !== null || $this->payment !== null;
    }

    /**
     * Si filtra por algo que solo saben los pedidos (tienda, origen o pago), no Meta: la publicidad de cada anuncio se reparte
     * según cuántos de sus pedidos son de ese grupo, y no se resta ningún gasto (panel-y-reportes, regla 21).
     */
    public function byOrders(): bool
    {
        return $this->shopId !== null || $this->origin !== null || $this->payment !== null;
    }

    public function toArray(): array
    {
        return ['shop_id' => $this->shopId, 'city_id' => $this->cityId, 'product_id' => $this->productId, 'origin' => $this->origin, 'payment' => $this->payment];
    }
}

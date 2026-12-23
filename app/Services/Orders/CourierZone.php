<?php

namespace App\Services\Orders;

use App\Models\City;
use App\Services\Storefront\StorefrontCatalog;

/**
 * `.174` (dueño, 2026-11-21): la zona "Resto de Venezuela". Es una ciudad solo para los números y Meta Ads:
 * - la 4.ª campaña (la del resto del país) se clasifica en ella ("RDV" en el nombre);
 * - todas las encomiendas cuentan en ella (dueño: "todas las encomiendas"): CPA objetivo, break-even, ganancia, efectividad,
 *   reportes y "Tu día en Meta Ads". Menos la de un cliente de una ciudad con delivery que salió de otra porque en la suya no
 *   había: cuenta en la suya, cuya campaña la trajo (dueño, 22/12/2026: «cuéntalas en la ciudad del cliente»). Se siguen despachando desde su ciudad de origen (agencia, stock y motorizado: igual);
 * - su stock es el de la ciudad de donde salen las encomiendas (o, con «Nunca decir «Agotado»», el de todas las que tienen «Puede
 *   mandar encomiendas»: dueño, 22/12/2026);
 * - lo que cobra MRW o Zoom por envío (un promedio que pone el dueño) es un costo de cada encomienda entregada mientras no se sepa cuánto
 *   cobraron de verdad; en la que no se entregó nunca cuenta (CourierCosts::adds).
 * No tiene agencias y no sale en las listas para operar (City::operational()).
 */
final class CourierZone
{
    public const NAME = 'Resto de Venezuela';

    public const FEE_MISSING = 'Falta el costo de la encomienda: ponlo en Formulario de la tienda › Pago anticipado, asesora y encomiendas.';

    /** La ciudad con la que cuenta un pedido en los números: la encomienda, en la zona (o en la del cliente, si salió de
     *  otra porque en la suya no había: orders.courier_from_city_id); los demás, en la suya. */
    public static function financeCity(bool $courier, ?int $cityId, ?int $zoneId, ?int $fromCityId = null): ?int
    {
        return $courier && $zoneId !== null ? ($fromCityId ?? $zoneId) : $cityId;
    }

    /** Lo que resta por MRW o Zoom una encomienda, si ya cuenta (CourierCosts::adds; sin el promedio puesto, 0: la zona avisa que falta). */
    public static function fee(bool $courier, bool $adds, ?float $feeUsd): float
    {
        return $courier && $adds ? round((float) ($feeUsd ?? 0), 2) : 0.0;
    }

    /**
     * Los almacenes de cada ciudad, con los de la zona: los de las ciudades de donde salen las encomiendas, sin repetir uno que
     * esté en dos ciudades.
     *
     * @param array<int, int[]> $byCity
     * @param list<int>|int|null $origins
     * @return array<int, int[]>
     */
    public static function withWarehouses(array $byCity, ?int $zoneId, array|int|null $origins): array
    {
        if ($zoneId !== null) {
            $byCity[$zoneId] = array_values(array_unique(array_merge([], ...array_map(fn ($id) => $byCity[$id] ?? [], array_values((array) $origins)))));
        }

        return $byCity;
    }

    public static function id(): ?int
    {
        $id = City::where('name', self::NAME)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Las ciudades de donde salen las encomiendas (Formulario de la tienda), la de siempre primero. Con «Nunca decir «Agotado»»
     * apagado, solo la de siempre, como antes (también con las encomiendas apagadas).
     *
     * @return list<int>
     */
    public static function originIds(): array
    {
        $s = StorefrontCatalog::settings();

        return $s['never_sold_out'] ? StorefrontCatalog::courierOrigins($s) : array_values(array_filter([$s['courier_origin_city_id']]));
    }

    /** La ciudad de siempre de las encomiendas (Formulario de la tienda). */
    public static function originId(): ?int
    {
        return StorefrontCatalog::settings()['courier_origin_city_id'];
    }

    /**
     * El promedio que cobra por envío esa empresa (MRW o Zoom), en USD: el suyo o, si está vacío, el de las dos («Costo de cada
     * envío»). Sin empresa, el de las dos. Null = el dueño todavía no lo puso.
     */
    public static function feeUsd(?string $company = null): ?float
    {
        $s = StorefrontCatalog::settings();

        return $s['courier_fee_by_company'][$company] ?? $s['courier_fee_usd'];
    }

    /** Los promedios de una vez, para calcular muchos pedidos: el de las dos y el propio de cada empresa que lo tenga. */
    public static function fees(): array
    {
        $s = StorefrontCatalog::settings();

        return ['all' => $s['courier_fee_usd'], 'by_company' => array_filter($s['courier_fee_by_company'], fn ($v) => $v !== null)];
    }

    /**
     * Si alguna encomienda puede contar $0: falta el promedio de las dos. Los propios no alcanzan, porque la vendedora puede dejar la
     * empresa sin elegir. El panel (StoreFormPage) avisa con la misma condición.
     */
    public static function feeMissing(): bool
    {
        return self::fees()['all'] === null;
    }
}

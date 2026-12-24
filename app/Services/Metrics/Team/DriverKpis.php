<?php

namespace App\Services\Metrics\Team;

use App\Services\Inventory\DriverTripFacts;
use App\Services\Inventory\DriverTrips;
use App\Services\Metrics\Filters;
use App\Services\Metrics\Period;
use App\Services\Metrics\Readers\TeamReader;

/**
 * .298: el chofer entre ciudades (los indicadores de la ficha que aprobó el dueño el 23/12/2026). PHP puro. Sale de los viajes
 * que terminó en el período (Inventory\DriverTripFacts).
 *
 * Las reglas:
 * - Entregado completo: de las piezas que firmó y alguien ya recibió, cuántas llegaron.
 * - Piezas a su nombre: las que faltan y el dueño no ha decidido, y las que decidió que son de él. Nunca se descuentan solas.
 * - Firmado en el momento: los pasos que tocó él, de todos los del viaje (los demás los hizo el dueño por él).
 * - Piezas malas revisadas (24/12/2026): las que miró en las agencias y dijo si estaban malas o buenas. Solo informa.
 * - Piezas por viaje: solo informa (el mínimo es 30, y cuántas van lo decide el dueño).
 */
final class DriverKpis extends TeamRole
{
    public const METRICS = [
        'trips' => [
            'label' => 'Viajes terminados', 'format' => 'count', 'better' => 'higher', 'card' => true,
            'help' => 'Cuántos viajes terminó en este período.',
        ],
        'complete' => [
            'label' => 'Entregado completo', 'format' => 'percent', 'better' => 'higher', 'card' => true,
            'help' => 'De las piezas que firmó al recoger y ya le recibieron, cuántas llegaron.',
        ],
        'missing' => [
            'label' => 'Piezas a su nombre', 'format' => 'count', 'better' => 'lower', 'card' => true,
            'help' => 'Las que faltaron en este período mientras las llevaba y todavía no has decidido, o decidiste que son de él. El sistema no le descuenta nada.',
        ],
        'signed' => [
            'label' => 'Firmado en el momento', 'format' => 'percent', 'better' => 'higher', 'card' => true,
            'help' => 'De los pasos de sus viajes, cuántos tocó él en su teléfono. Los demás los hiciste tú por él.',
        ],
        'checked' => [
            'label' => 'Piezas malas revisadas', 'format' => 'count', 'better' => 'none',
            'help' => 'Cuántas piezas malas miró en las agencias y dijo si de verdad estaban malas. Solo informa: depende de cuántas haya.',
        ],
        'pieces' => [
            'label' => 'Piezas por viaje', 'format' => 'count', 'better' => 'none',
            'help' => 'Cuántas piezas llevó en cada viaje, en promedio. Solo informa: cuántas van lo decides tú (el mínimo es 30).',
        ],
    ];

    public function key(): string
    {
        return 'drivers';
    }

    public function label(): string
    {
        return 'Choferes';
    }

    public function systemRoles(): array
    {
        return [DriverTrips::ROLE];
    }

    public function help(): string
    {
        return 'Quien lleva la mercancía de una ciudad a otra: cuántos viajes terminó, si entregó completo, cuántas piezas quedaron a su nombre y si firmó cada paso en su teléfono.';
    }

    public function filtersNote(): ?string
    {
        return 'Los filtros de tienda, ciudad, vendedora, origen y pago no se aplican aquí: el chofer se mide con todos sus viajes.';
    }

    public function metrics(): array
    {
        return self::METRICS;
    }

    public function rankBy(): string
    {
        return 'complete';
    }

    public function base(): array
    {
        return ['key' => 'trips', 'min' => 2, 'label' => 'viajes terminados'];
    }

    public function facts(TeamReader $reader, Period $period, Filters $filters): mixed
    {
        return (new DriverTripFacts())->read($period) + ['people' => $reader->people($this->systemRoles())];
    }

    public function compute(mixed $facts, Period $period): array
    {
        $empty = ['trips' => 0, 'pieces' => 0, 'delivered' => 0, 'counted' => 0, 'steps' => 0, 'own' => 0, 'open' => 0, 'his' => 0, 'checked' => 0, 'bad' => 0];
        $raw = [];
        $total = $empty;
        foreach ([...array_map(fn ($t) => $t + ['trips' => 1], $facts['trips']), ...$facts['cases'], ...($facts['bad'] ?? [])] as $row) {
            $id = $row['driver_id'];
            if (!isset($facts['people'][$id])) {
                continue;
            }
            $raw[$id] ??= $empty;
            foreach (array_diff_key($row, ['driver_id' => 1]) as $key => $n) {
                $raw[$id][$key] += $n;
                $total[$key] += $n;
            }
        }
        $people = [];
        foreach ($raw as $id => $r) {
            $people[$id] = ['name' => $facts['people'][$id]['name'], 'group' => $facts['people'][$id]['group'] ?? null] + self::values($r);
        }

        return ['people' => $people, 'totals' => self::values($total)];
    }

    private static function values(array $r): array
    {
        return [
            'values' => [
                'trips' => $r['trips'],
                'complete' => self::pct($r['counted'], $r['delivered']),
                'missing' => $r['open'] + $r['his'],
                'signed' => self::pct($r['own'], $r['steps']),
                'checked' => $r['checked'],
                'pieces' => $r['trips'] > 0 ? (int) round($r['pieces'] / $r['trips']) : null,
            ],
            'details' => [
                'complete' => "{$r['counted']} de " . self::plural($r['delivered'], 'pieza', 'piezas'),
                'missing' => "{$r['open']} por decidir · {$r['his']} de él",
                'signed' => "{$r['own']} de " . self::plural($r['steps'], 'paso', 'pasos'),
                'checked' => "{$r['bad']} malas · " . ($r['checked'] - $r['bad']) . ' buenas',
                'pieces' => self::plural($r['pieces'], 'pieza', 'piezas') . ' en ' . self::plural($r['trips'], 'viaje', 'viajes'),
            ],
        ];
    }
}

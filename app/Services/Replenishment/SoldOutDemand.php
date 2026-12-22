<?php

namespace App\Services\Replenishment;

use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Lo que la gente quiso y no pudo pedir (dueño, 14/12/2026: inventario-18 y negocio-7). Lo cuenta el formulario de la tienda
 * (Storefront\StorefrontSoldOut, la tabla storefront_sold_out): quien tocó una talla o una ciudad agotada, o no pudo confirmar
 * porque se acababa de agotar. El plan de compras lo dice al lado de cada compra («N personas la quisieron y no pudieron (en 30
 * días): Carabobo 3, …») y lo que no tiene compra en el plan sale aparte («Lo quisieron y no pudieron»).
 *
 * Nunca «Agotado» (dueño, 22/12/2026): con ese interruptor prendido, esa gente sí pudo pedir (por encomienda, o a domicilio y
 * entró a «Sin Stock»): dice «la quisieron y no había en su ciudad». Se cuenta igual y las cantidades tampoco cambian.
 *
 * Solo informa: no cambia ninguna cantidad (PlanEngine y PlanData no lo ven) y la revisión con IA tampoco lo recibe.
 */
class SoldOutDemand
{
    /** Los días que se miran hacia atrás (con hoy). */
    public const DAYS = 30;

    /** Lo que no tiene compra en el plan: hasta tantas filas. */
    public const MAX_WANTED = 20;

    /**
     * Lo contado en los últimos 30 días (con hoy), sumado por producto, talla y ciudad. Sin la tabla (un servidor que todavía no
     * corrió la migración), nada.
     *
     * @return list<array{product_id: int, variant_id: int, city_id: int, n: int}>
     */
    public function read(string $today): array
    {
        $from = date('Y-m-d', strtotime("{$today} -" . (self::DAYS - 1) . ' days'));
        try {
            return DB::table('storefront_sold_out')->whereBetween('date', [$from, $today])->groupBy('product_id', 'variant_id', 'city_id')
                ->selectRaw('product_id, variant_id, city_id, SUM(count) AS n')->get()
                ->map(fn ($r) => ['product_id' => (int) $r->product_id, 'variant_id' => (int) $r->variant_id, 'city_id' => (int) $r->city_id, 'n' => (int) $r->n])
                ->filter(fn ($r) => $r['n'] > 0)->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Lo lee de la base y se lo pone al plan (los nombres de los productos, las tallas y las ciudades salen de la base). */
    public function decorate(array $plan, string $today): array
    {
        $counts = $this->read($today);
        if ($counts === []) {
            return self::attach($plan, [], [], [], [], []);
        }
        $never = (bool) rescue(fn () => StorefrontCatalog::settings()['never_sold_out'], true, false);
        $productIds = array_values(array_unique(array_column($counts, 'product_id')));
        $variantsByProduct = [];
        $variantNames = [];
        foreach (DB::table('product_variants')->whereIn('product_id', $productIds)->get(['id', 'product_id', 'title']) as $v) {
            $variantsByProduct[(int) $v->product_id][] = (int) $v->id;
            $variantNames[(int) $v->id] = (string) $v->title;
        }
        $productNames = [];
        foreach (DB::table('products')->whereIn('id', $productIds)->get(['id', 'title', 'showable_name']) as $p) {
            $productNames[(int) $p->id] = (string) ($p->showable_name ?: $p->title);
        }
        $cityNames = DB::table('cities')->whereIn('id', array_values(array_unique(array_column($counts, 'city_id'))))->pluck('name', 'id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();

        return self::attach($plan, $counts, $cityNames, $variantsByProduct, $productNames, $variantNames, $never);
    }

    /**
     * Pone a cada compra cuánta gente la quiso (wanted, wanted_text y una línea más en su explicación); a las compras de un
     * producto con tallas, lo que se quiso sin llegar a elegir talla (wanted_product_text); y en $plan['wanted'], lo que no tiene
     * compra en el plan (de más a menos, hasta 20). Las cantidades no cambian.
     *
     * @param list<array{product_id: int, variant_id: int, city_id: int, n: int}> $counts
     * @param array<int, string> $cityNames
     * @param array<int, list<int>> $variantsByProduct los productos con tallas
     * @param array<int, string> $productNames
     * @param array<int, string> $variantNames
     * @param bool $never «Nunca decir «Agotado»» prendido: el texto dice que no había en su ciudad, no que no pudieron pedir
     */
    public static function attach(array $plan, array $counts, array $cityNames, array $variantsByProduct, array $productNames, array $variantNames, bool $never = false): array
    {
        // producto|talla => [ciudad => n]
        $by = [];
        foreach ($counts as $r) {
            $k = "{$r['product_id']}|{$r['variant_id']}";
            $by[$k][(int) $r['city_id']] = ($by[$k][(int) $r['city_id']] ?? 0) + (int) $r['n'];
        }
        $named = fn (array $cities) => array_reduce(array_keys($cities), function ($out, $id) use ($cities, $cityNames) {
            $name = $id === 0 ? '' : ($cityNames[$id] ?? "Ciudad {$id}");
            $out[$name] = ($out[$name] ?? 0) + $cities[$id];

            return $out;
        }, []);
        $sized = fn (int $productId) => !empty($variantsByProduct[$productId]);
        $used = [];
        foreach ($plan['purchases'] ?? [] as $i => $p) {
            $productId = (int) $p['product_id'];
            $k = $productId . '|' . (int) ($p['variant_id'] ?? 0);
            $cities = $by[$k] ?? [];
            $n = array_sum($cities);
            $used[$k] = true;
            $plan['purchases'][$i]['wanted'] = $n;
            $plan['purchases'][$i]['wanted_text'] = $n > 0 ? self::text($n, $named($cities), $never) : null;
            if ($n > 0) {
                $plan['purchases'][$i]['explanation'] = [...($p['explanation'] ?? []), self::people($n, $never) . ' en ' . self::DAYS . ' días (formulario de la tienda).'];
            }
            // un producto con tallas: lo que se quiso sin llegar a elegir talla, en sus compras
            $loose = $sized($productId) && (int) ($p['variant_id'] ?? 0) !== 0 ? ($by["{$productId}|0"] ?? []) : [];
            $plan['purchases'][$i]['wanted_product_text'] = null;
            if ($loose !== []) {
                $used["{$productId}|0"] = true;
                $m = array_sum($loose);
                $plan['purchases'][$i]['wanted_product_text'] = 'Además, ' . $m . ($m === 1 ? ' persona quiso ' : ' personas quisieron ')
                    . ($productNames[$productId] ?? (string) ($p['product'] ?? '')) . ' en ' . self::cityList($named($loose)) . ' sin llegar a elegir talla.';
            }
        }
        $wanted = [];
        foreach ($by as $k => $cities) {
            if (isset($used[$k])) {
                continue;
            }
            [$productId, $variantId] = array_map('intval', explode('|', $k));
            $n = array_sum($cities);
            $wanted[] = ['product_id' => $productId, 'variant_id' => $variantId ?: null, 'product' => $productNames[$productId] ?? "Producto {$productId}",
                'variant' => $variantId ? ($variantNames[$variantId] ?? null) : null, 'total' => $n, 'text' => self::text($n, $named($cities), $never)];
        }
        usort($wanted, fn ($a, $b) => [$b['total'], $a['product'], (string) $a['variant']] <=> [$a['total'], $b['product'], (string) $b['variant']]);
        $plan['wanted'] = array_slice($wanted, 0, self::MAX_WANTED);
        // el título de esa lista en la pantalla (sin él, el de antes: «Lo quisieron y no pudieron»)
        if ($never) {
            $plan['wanted_title'] = 'Lo quisieron y no había en su ciudad';
        }

        return $plan;
    }

    /**
     * «6 personas la quisieron y no pudieron (en 30 días): Carabobo 3, Distrito Capital 2, sin elegir ciudad 1». Las ciudades de
     * más a menos (en un empate, por nombre); sin elegir ciudad (la clave ''), al final.
     *
     * @param array<string, int> $byCity nombre de la ciudad ('' = sin elegir) => personas
     */
    public static function text(int $n, array $byCity, bool $never = false): string
    {
        return self::people($n, $never) . ' (en ' . self::DAYS . ' días): ' . self::cityList($byCity, true);
    }

    private static function people(int $n, bool $never = false): string
    {
        if ($never) {
            return $n === 1 ? '1 persona la quiso y no había en su ciudad' : "{$n} personas la quisieron y no había en su ciudad";
        }

        return $n === 1 ? '1 persona la quiso y no pudo' : "{$n} personas la quisieron y no pudieron";
    }

    /** @param array<string, int> $byCity */
    private static function cityList(array $byCity, bool $counts = false): string
    {
        $named = array_filter($byCity, fn ($n, $name) => $name !== '' && $n > 0, ARRAY_FILTER_USE_BOTH);
        uksort($named, fn ($a, $b) => [$named[$b], $a] <=> [$named[$a], $b]);
        $parts = array_map(fn ($name) => $counts ? "{$name} {$named[$name]}" : $name, array_keys($named));
        if (($byCity[''] ?? 0) > 0) {
            $parts[] = $counts ? 'sin elegir ciudad ' . $byCity[''] : 'sin elegir ciudad';
        }
        if ($counts) {
            return implode(', ', $parts);
        }

        return count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)) . ' y ' . end($parts) : implode('', $parts);
    }
}

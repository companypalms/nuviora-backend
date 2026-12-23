<?php

namespace App\Services\Storefront;

use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Lo agotado se ve y se cuenta (dueño, 14/12/2026: inventario-18 y negocio-7, «contar intentos de talla/ciudad agotada»).
 * Cuenta, por producto, talla, ciudad y día (storefront_sold_out), a quien quiso algo agotado en el formulario de la tienda:
 *
 * - record: lo que la página manda al tocar una talla o una ciudad «Agotada» (o las encomiendas agotadas, que se cuentan en
 *   su ciudad de origen). Solo con «Mostrar lo agotado y contar a quien lo quiso» prendido, en un producto con el formulario y
 *   que no esté «En testeo» sin stock (ahí se pide igual), y solo si de verdad no alcanza ni para la oferta más chica (lo mismo
 *   que mira la página). La misma persona la deja de contar su navegador; aquí, además, hasta MAX_PER_IP veces al día por
 *   conexión, talla y ciudad (muchos teléfonos salen a internet con la misma IP de su operadora: con 1 se perderían personas
 *   distintas). La IP no se guarda: solo su huella, en la caché y por un día.
 * - rejected: el pedido que el servidor acaba de rechazar porque se agotó al confirmar (StorefrontNoStock). Siempre, aunque el
 *   interruptor esté apagado (ya pasó por la firma y el tope de pedidos).
 *
 * Nunca «Agotado» (dueño, 22/12/2026): con ese interruptor el cliente no ve nada agotado, pero se cuenta igual, aunque «Mostrar lo
 * agotado…» esté apagado: la página manda, en silencio, la talla y la ciudad del cliente cuando ahí no alcanza ni la oferta más
 * chica. El pedido rechazado se cuenta en la ciudad del cliente, y a la misma conexión no se le cuenta dos veces lo mismo (la
 * página lo mandaría otra vez al ver que ahí ya no hay).
 *
 * Nada de datos personales. Lo lee el plan de compras (Replenishment\SoldOutDemand): solo informa.
 */
class StorefrontSoldOut
{
    /** Cuántas cosas distintas se leen de un envío de la página. */
    public const MAX_PER_REQUEST = 6;

    /** Cuántas veces al día se cuenta lo mismo (producto, talla y ciudad) desde una misma conexión. */
    public const MAX_PER_IP = 5;

    public function __construct(private StorefrontCatalog $catalog)
    {
    }

    /**
     * Lo que tocó el cliente: [{v: talla (0 = ninguna), c: ciudad (0 = ninguna)}, …]. Devuelve cuántas cosas sumó.
     *
     * @param array<int, mixed> $items
     */
    public function record(Product $product, array $items, string $ip): int
    {
        $s = StorefrontCatalog::settings();
        if ((!$s['show_sold_out'] && !$s['never_sold_out']) || !$this->catalog->enabledFor($product, $s) || StorefrontCatalog::sellsWithoutStock((int) $product->id, $s)) {
            return 0;
        }
        $pairs = [];
        foreach ($items as $item) {
            if (count($pairs) >= self::MAX_PER_REQUEST) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }
            $v = is_numeric($item['v'] ?? null) ? (int) $item['v'] : 0;
            $c = is_numeric($item['c'] ?? null) ? (int) $item['c'] : 0;
            $pairs["{$v}|{$c}"] = [$v, $c];
        }
        if ($pairs === []) {
            return 0;
        }
        $variants = $this->variants((int) $product->id);
        $places = $this->places((int) $product->id, $s);
        $min = $this->minUnits((int) $product->id);
        $stock = app(StorefrontStock::class)->byCity((int) $product->id, $places);
        $today = now()->toDateString();
        $added = 0;
        foreach ($pairs as [$v, $c]) {
            if (($v === 0 && $c === 0) || ($v !== 0 && !in_array($v, $variants, true)) || ($c !== 0 && !in_array($c, $places, true))) {
                continue;
            }
            $soldOut = $c !== 0
                ? !StorefrontRules::canDeliver($stock[$c] ?? null, $min, $v ?: null)
                : !array_filter($places, fn ($id) => StorefrontRules::canDeliver($stock[$id] ?? null, $min, $v));
            if (!$soldOut) {
                continue;
            }
            $key = self::key($ip, (int) $product->id, $v, $c, $today);
            // Nunca «Agotado»: el pedido que se le acaba de rechazar ya lo contó
            if ($s['never_sold_out'] && Cache::pull("{$key}:rechazado") !== null) {
                continue;
            }
            if (RateLimiter::tooManyAttempts($key, self::MAX_PER_IP)) {
                continue;
            }
            RateLimiter::hit($key, 86400);
            $this->add((int) $product->id, $v, $c, $today);
            $added++;
        }

        return $added;
    }

    /**
     * El pedido que no entró porque se agotó al confirmar: su talla (si es de este producto) y la ciudad de la que salía (la del
     * cliente, o la de origen de las encomiendas). Sin revisar el stock ni el tope: el servidor lo acaba de rechazar.
     *
     * @param ?string $ip nunca «Agotado»: si esa conexión ya contó hoy esa talla y esa ciudad (lo mandó la página), no se cuenta otra vez
     */
    public function rejected(Product $product, ?int $variant, int $cityId, ?string $ip = null): void
    {
        $s = StorefrontCatalog::settings();
        if (StorefrontCatalog::sellsWithoutStock((int) $product->id, $s)) {
            return;
        }
        $v = $variant !== null && in_array($variant, $this->variants((int) $product->id), true) ? $variant : 0;
        $c = in_array($cityId, $this->places((int) $product->id, $s), true) ? $cityId : 0;
        $today = now()->toDateString();
        if ($s['never_sold_out'] && $ip !== null) {
            $key = self::key($ip, (int) $product->id, $v, $c, $today);
            if (RateLimiter::attempts($key) > 0) {
                return;
            }
            RateLimiter::hit($key, 86400);
            Cache::put("{$key}:rechazado", 1, 86400);
        }
        $this->add((int) $product->id, $v, $c, $today);
    }

    private static function key(string $ip, int $productId, int $variant, int $city, string $date): string
    {
        return 'tienda-agotado:' . sha1($ip) . ":{$productId}:{$variant}:{$city}:{$date}";
    }

    private function add(int $productId, int $variant, int $city, string $date): void
    {
        DB::table('storefront_sold_out')->upsert([['product_id' => $productId, 'variant_id' => $variant, 'city_id' => $city, 'date' => $date, 'count' => 1]],
            ['product_id', 'variant_id', 'city_id', 'date'], ['count' => DB::raw('count + 1')]);
    }

    /** @return list<int> las tallas activas del producto */
    private function variants(int $productId): array
    {
        return ProductVariant::where('product_id', $productId)->where('is_active', true)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return list<int> las ciudades con delivery del producto y, con las encomiendas prendidas, las de donde salen */
    private function places(int $productId, array $s): array
    {
        $ids = array_column(StorefrontCatalog::codCities($productId), 'id');

        return array_values(array_unique(array_map('intval', [...$ids, ...StorefrontCatalog::courierOrigins($s)])));
    }

    /** La oferta activa más chica (como StorefrontCatalog::config): con menos que eso, no hay nada que ofrecer. */
    private function minUnits(int $productId): int
    {
        $units = ProductOffer::where('product_id', $productId)->where('is_active', true)->pluck('units')->map(fn ($u) => (int) $u)->all();

        return $units ? max(1, min($units)) : 1;
    }
}

<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\StockCount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Las pistas del inventario completo (dueño, 23/12/2026: «que la misma agencia vea qué está pasando con el inventario… no me importa
 * si le dices cuál es el monto correcto»): de cada producto que no cuadró, qué pudo pasar, con hechos del sistema de los últimos días.
 * Solo lee. Nada de otras agencias, de precios ni de teléfonos.
 */
class CountHints
{
    public const DAYS = 10;
    public const MAX = 4;

    /**
     * @param iterable $lines las líneas que no cuadraron
     * @return array<int, list<string>> por producto
     */
    public function for(StockCount $count, iterable $lines): array
    {
        $byProduct = collect($lines)->groupBy('product_id');
        if ($byProduct->isEmpty()) {
            return [];
        }
        $w = (int) $count->warehouse_id;
        $since = now()->subDays(self::DAYS);
        $receiving = $count->agency_id ? Blind::receiving((int) $count->agency_id) : [];
        $out = [];
        foreach ($byProduct as $productId => $ls) {
            $productId = (int) $productId;
            $diff = fn ($l) => (int) $l->counted - (int) $l->expected;
            $short = $ls->contains(fn ($l) => $diff($l) < 0);
            $over = $ls->contains(fn ($l) => $diff($l) > 0);
            $hints = [];

            if ($short && $over) {
                $size = fn ($l) => $l->variant_id ? (string) ProductVariant::whereKey($l->variant_id)->value('title') : 'sin talla';
                $hints[] = 'Falta en ' . $ls->filter(fn ($l) => $diff($l) < 0)->map($size)->implode(', ') . ' y sobra en '
                    . $ls->filter(fn ($l) => $diff($l) > 0)->map($size)->implode(', ') . '. ¿Estarán cruzadas las tallas, o salió una por otra?';
            }
            foreach ($receiving[$productId] ?? [] as $label) {
                $hints[] = $short ? "{$label}: viene hacia ti y falta tu firma. Esas piezas no se cuentan aquí hasta que firmes la caja."
                    : "{$label}: falta tu firma. Si ya contaste esas piezas aquí, réstalas: se suman cuando firmes la caja.";
            }

            $cases = DB::table('custody_cases as c')->join('orders as o', 'o.id', '=', 'c.order_id')->where('c.warehouse_id', $w)->where('c.product_id', $productId)
                ->whereIn('c.kind', CustodyCases::RIDER_KINDS)->where(fn ($q) => $q->whereIn('c.status', CustodyCases::OPEN)
                    ->orWhere(fn ($x) => $x->where('c.status', 'returned')->where('c.confirmed_at', '>=', $since)))
                ->orderByDesc('c.id')->limit(6)->get(['c.status', 'c.rider_name', 'c.confirmed_at', 'o.name', 'o.id']);
            foreach ($cases as $c) {
                $who = $c->rider_name ? " (la llevaba {$c->rider_name})" : '';
                if (in_array($c->status, CustodyCases::OPEN, true)) {
                    if ($over) {
                        $hints[] = "La pieza del pedido {$this->name($c)} está como no devuelta{$who}. Si ya la tienes, toca «Llegó» en «Por recibir» y no la sumes aquí.";
                    }
                } elseif ($short) {
                    $hints[] = "Del pedido {$this->name($c)} marcaste que la pieza llegó el " . $this->day($c->confirmed_at) . "{$who}. ¿De verdad está en el estante?";
                }
            }

            $ids = DB::table('statuses')->whereIn('description', [...HoldRelease::STREET, OrderStatus::ENTREGADO])->pluck('description', 'id');
            $orders = Order::whereIn('status_id', $ids->keys()->all() ?: [0])->where('agency_id', $count->agency_id)->where('updated_at', '>=', $since)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('order_products')->whereColumn('order_products.order_id', 'orders.id')->where('product_id', $productId))
                ->orderByDesc('updated_at')->limit(12)->get(['id', 'name', 'status_id']);
            $street = $orders->filter(fn ($o) => $ids[$o->status_id] !== OrderStatus::ENTREGADO)->take(4);
            if ($street->isNotEmpty()) {
                $list = $street->map(fn ($o) => $this->name($o))->implode(', ');
                $hints[] = $over ? "Sigue en la calle: {$list}. Si esa pieza está contigo, no la cuentes y pasa el pedido a «Novedades»."
                    : "Sigue en la calle: {$list}. Esas ya están descontadas.";
            }
            $delivered = $orders->filter(fn ($o) => $ids[$o->status_id] === OrderStatus::ENTREGADO)->take(4);
            if ($over && $delivered->isNotEmpty()) {
                $hints[] = 'Marcaste entregados: ' . $delivered->map(fn ($o) => $this->name($o))->implode(', ') . '. ¿Alguno volvió, o el cliente se quedó con menos piezas?';
            }
            if ($short) {
                $hints[] = 'Busca en lo que está separado para pedidos, en lo dañado y en las cajas sin abrir: todo eso también se cuenta.';
            } elseif ($over && !$hints) {
                $hints[] = 'Mira si contaste dos veces la misma caja, o piezas de otro producto parecido.';
            }
            $out[$productId] = array_slice(array_values(array_unique($hints)), 0, self::MAX);
        }

        return $out;
    }

    private function name(object $o): string
    {
        $n = (string) ($o->name ?? '');

        return $n !== '' ? (str_starts_with($n, '#') ? $n : "#{$n}") : "#{$o->id}";
    }

    private function day($at): string
    {
        return Carbon::parse($at)->format('d/m');
    }
}

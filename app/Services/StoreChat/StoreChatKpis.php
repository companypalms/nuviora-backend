<?php

namespace App\Services\StoreChat;

use App\Constants\OrderStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «¿Vende más con el chat?» (proyecto «El chat flotante con IA en las landings», paso 2; pregunta 4, la A: «a la mitad de las
 * visitas, hasta juntar 100 pedidos de cada lado: si vende igual o más, pasa solo a todos; si vende 15 % menos, se apaga solo y
 * te avisa»). Por producto, desde que se prendió en la mitad: de cada lado (con chat y sin chat) las visitas (los eventos
 * chat_on y chat_off que manda el cargador), los pedidos del formulario de esas visitas (storefront_orders.chat_group) y los
 * pedidos por cada 100 visitas, que es lo que decide; la efectividad (entregados ÷ cerrados), solo para mirar.
 *
 * Solo cuenta lo marcado: las visitas y los pedidos con «todos», con ?nvf_chat=si|no (las pruebas) o con el chat apagado no
 * tienen lado, así que no se mezclan aunque cambie a mitad del día.
 */
class StoreChatKpis
{
    /** Los mismos 100 pedidos de «¿Funciona?» (`secciones/tienda` › regla 57), de cada lado. */
    public const ORDERS = 100;

    /** Y al menos 14 días (una semana sola puede engañar). */
    public const MIN_DAYS = 14;

    /** «Va peor» si con chat hace un 15 % menos de pedidos por cada 100 visitas, o todavía menos (el mismo 15 % de la regla 67). */
    public const WORSE = 0.85;

    /** A los 30 días sin llegar a la muestra, avisa una vez y sigue en la mitad: decide el dueño. */
    public const NO_SAMPLE_DAYS = 30;

    /**
     * Lo que dice la tarjeta (PHP puro): «Midiendo», «Vende igual o más», «Va peor» o «Sin muestra».
     *
     * @param array{visits: int, orders: int} $on con chat
     * @param array{visits: int, orders: int} $off sin chat
     * @return array{key: string, text: string, drop: ?float}
     */
    public static function evaluate(array $on, array $off, int $days): array
    {
        $rateOn = self::per100($on['orders'], $on['visits']);
        $rateOff = self::per100($off['orders'], $off['visits']);
        $sample = $on['orders'] >= self::ORDERS && $off['orders'] >= self::ORDERS && $days >= self::MIN_DAYS;
        $both = 'con chat, ' . self::num($rateOn) . ' pedidos por cada 100 visitas; sin chat, ' . self::num($rateOff);
        if ($sample && $on['visits'] > 0 && $off['visits'] > 0 && $off['orders'] > 0) {
            // con números enteros (sin redondear): con chat ÷ sin chat ≤ 0,85
            $drop = round(100 * (1 - ($on['orders'] * $off['visits']) / ($off['orders'] * $on['visits'])), 1);
            if ($on['orders'] * $off['visits'] * 100 <= $off['orders'] * $on['visits'] * (int) round(self::WORSE * 100)) {
                return ['key' => 'worse', 'text' => 'Con el chat vende menos (un ' . self::num($drop) . ' % menos): ' . $both . '.', 'drop' => $drop];
            }

            return ['key' => 'better', 'text' => 'Vende igual o más con el chat: ' . $both . '.', 'drop' => $drop];
        }
        if ($days >= self::NO_SAMPLE_DAYS) {
            return ['key' => 'no_sample', 'text' => 'Pasaron ' . self::NO_SAMPLE_DAYS . ' días sin juntar ' . self::ORDERS . ' pedidos de cada lado (van '
                . $on['orders'] . ' con chat y ' . $off['orders'] . ' sin chat): sigue en la mitad de las visitas. Decide tú en «Ajustes».', 'drop' => null];
        }

        return ['key' => 'measuring', 'text' => 'Midiendo: decide con ' . self::ORDERS . ' pedidos de cada lado y al menos ' . self::MIN_DAYS . ' días (van '
            . $on['orders'] . ' con chat y ' . $off['orders'] . ' sin chat; día ' . max(1, $days) . ').', 'drop' => null];
    }

    /** Pedidos por cada 100 visitas, con un decimal (null sin visitas). */
    public static function per100(int $orders, int $visits): ?float
    {
        return $visits > 0 ? round(100 * $orders / $visits, 1) : null;
    }

    /** "2,9" (o "—" sin dato). */
    public static function num(?float $n): string
    {
        return $n === null ? '—' : str_replace(',0', '', number_format($n, 1, ',', '.'));
    }

    /**
     * Los dos lados de un producto, desde que se empezó a medir hasta que se decidió (o hasta ahora), con lo que dice la tarjeta.
     *
     * @param array{mode: string, since: ?string, decided_at: ?string, verdict: ?string, warned_at: ?string} $rollout
     * @return array{product_id: int, mode: string, since: ?string, until: string, days: int, on: array, off: array, verdict: array, decided: ?string}
     */
    public function product(int $productId, array $rollout, CarbonImmutable $now): array
    {
        $since = $rollout['since'] !== null ? CarbonImmutable::parse($rollout['since']) : $now;
        $until = $rollout['decided_at'] !== null ? CarbonImmutable::parse($rollout['decided_at']) : $now;
        if ($until->lessThan($since)) {
            $until = $since;
        }
        $days = (int) $since->startOfDay()->diffInDays($until->startOfDay()) + 1;
        $visits = DB::table('storefront_events')->where('product_id', $productId)->whereIn('kind', ['chat_on', 'chat_off'])
            ->whereBetween('date', [$since->toDateString(), $until->toDateString()])->groupBy('kind')->selectRaw('kind, SUM(count) n')
            ->pluck('n', 'kind')->map(fn ($v) => (int) $v)->all();
        $orders = DB::table('storefront_orders')->where('product_id', $productId)->whereNotNull('order_id')->whereIn('chat_group', ['on', 'off'])
            ->whereBetween('created_at', [$since->toDateTimeString(), $until->toDateTimeString()])->get(['order_id', 'chat_group']);
        $side = function (string $group, string $kind) use ($visits, $orders) {
            $ids = $orders->where('chat_group', $group)->pluck('order_id')->map(fn ($v) => (int) $v)->all();
            $closed = self::closed($ids);
            $n = count($ids);
            $v = $visits[$kind] ?? 0;

            return ['visits' => $v, 'orders' => $n, 'per100' => self::per100($n, $v), 'delivered' => $closed['delivered'], 'closed' => $closed['closed'],
                'effectiveness' => $closed['closed'] > 0 ? round(100 * $closed['delivered'] / $closed['closed'], 1) : null];
        };
        $on = $side('on', 'chat_on');
        $off = $side('off', 'chat_off');

        return ['product_id' => $productId, 'mode' => $rollout['mode'], 'since' => $since->toDateTimeString(), 'until' => $until->toDateTimeString(),
            'days' => $days, 'on' => $on, 'off' => $off, 'verdict' => self::evaluate($on, $off, $days), 'decided' => $rollout['verdict']];
    }

    /** Pedidos del formulario de hoy de visitantes que hablaron con el chat (el marcador de «Chat de la tienda»). */
    public static function ordersToday(CarbonImmutable $now): int
    {
        return DB::table('storefront_orders')->whereNotNull('order_id')->where('chat_used', true)->where('created_at', '>=', $now->startOfDay())->count();
    }

    /**
     * Entregados y cerrados (entregados, cancelados y rechazados) de esos pedidos, como «Efectividad» de «¿Funciona?».
     *
     * @param list<int> $ids
     * @return array{delivered: int, closed: int}
     */
    private static function closed(array $ids): array
    {
        if ($ids === []) {
            return ['delivered' => 0, 'closed' => 0];
        }
        $statuses = DB::table('orders as o')->join('statuses as s', 's.id', '=', 'o.status_id')->whereIn('o.id', $ids)
            ->groupBy('s.description')->selectRaw('s.description d, COUNT(*) n')->pluck('n', 'd');
        $delivered = (int) ($statuses[OrderStatus::ENTREGADO] ?? 0);

        return ['delivered' => $delivered, 'closed' => $delivered + (int) ($statuses[OrderStatus::CANCELADO] ?? 0) + (int) ($statuses[OrderStatus::RECHAZADO] ?? 0)];
    }
}

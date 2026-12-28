<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Agencies\WorkingHours;
use App\Services\Business\Holidays;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * .201 (dueño, 05/12/2026: "un pedido que pasa a agencia, máximo, exagerando, debería tardar tal vez entre 48 y 72 horas
 * en entregarse"; eligió 48. "Los motorizados no deberían tener piezas acaparadas… las piezas deberían ser liberadas lo
 * más rápido posible para así poderse utilizar para otros clientes"): ninguna pieza se queda parada esperando un pedido.
 *
 * - "Programado para otro día" no guarda la pieza: la suelta al entrar (OrderStock::sync) y el pedido toma otra el día que
 *   sale. Lo que entra a ese estado en bloque, sin pasar por sync, lo suelta esta revisión.
 * - En la bodega, ninguna pieza queda apartada más de HOURS horas (desde la última salida del pedido): vuelve a la venta y
 *   el pedido sigue en su estado, sin pieza. Cuando vuelva a salir, toma otra.
 * - Con el motorizado (STREET) no se suelta sola: puede no haber vuelto todavía, o haberse entregado sin marcar. Lo que
 *   sigue en la calle después del cierre de su agencia sale en "Tu día" (streetOverdue).
 * - Nada se suelta antes de la limpieza del punto cero (PuntoCero::done): así no vuelve a la venta una pieza separada
 *   que la agencia no tiene.
 */
class HoldRelease
{
    public const HOURS = 48;

    /** Los estados que no guardan pieza (desde el punto cero). */
    public const NO_HOLD = [OrderStatus::PROGRAMADO_OTRO_DIA];

    /** Con el motorizado: la pieza no se suelta sola. */
    public const STREET = [OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::EN_RUTA];

    public function __construct(private OrderStock $stock)
    {
    }

    /**
     * Las órdenes que apartan una pieza que ya debería estar libre, con el porqué. No mira si el punto cero ya se hizo
     * (la limpieza lo usa para mostrar lo que se va a soltar).
     *
     * @return list<array{order: Order, why: string}>
     */
    public function due(): array
    {
        $st = DB::table('statuses')->pluck('id', 'description');
        $ids = fn (array $names) => collect($names)->map(fn ($n) => $st[$n] ?? null)->filter()->map(fn ($id) => (int) $id)->values()->all();
        $skip = $ids([OrderStatus::ENTREGADO, ...OrderStatus::RETURN_STATUSES, ...self::STREET]);
        $noHold = $ids(self::NO_HOLD);

        $lastOut = DB::table('inventory_movements')
            ->where('reference_type', OrderStock::REFERENCE)->whereIn('movement_type', ['out', 'in'])
            ->groupBy('reference_id')
            ->havingRaw("SUM(CASE WHEN movement_type = 'out' THEN quantity ELSE -quantity END) > 0")
            ->selectRaw("reference_id, MAX(CASE WHEN movement_type = 'out' THEN created_at END) AS last_out")
            ->pluck('last_out', 'reference_id');
        if ($lastOut->isEmpty()) {
            return [];
        }

        $limit = now()->subHours(self::HOURS);
        $due = [];
        foreach ($lastOut->keys()->chunk(500) as $chunk) {
            $orders = Order::whereIn('id', $chunk->all())->whereNotIn('status_id', $skip)->where('is_return', false)->get();
            $waiting = app(DeliveredQuestions::class)->waitingMany($orders->pluck('id')->all()); // falta que la agencia diga si se entregó
            foreach ($orders as $order) {
                if (isset($waiting[(int) $order->id])) {
                    continue;
                }
                if (in_array((int) $order->status_id, $noHold, true)) {
                    $due[] = ['order' => $order, 'why' => 'un pedido programado para otro día no guarda la pieza'];
                } elseif ($lastOut[$order->id] && Carbon::parse($lastOut[$order->id])->lte($limit)) {
                    $hours = (int) floor(Carbon::parse($lastOut[$order->id])->diffInHours(now()));
                    $due[] = ['order' => $order, 'why' => "llevaba {$hours} horas apartada sin salir (el máximo es " . self::HOURS . ')'];
                }
            }
        }

        return $due;
    }

    /** La revisión de cada hora: suelta lo que ya debería estar libre. Devuelve cuántas piezas volvieron a la venta. */
    public function run(): int
    {
        if (!PuntoCero::done()) {
            return 0;
        }
        $pieces = 0;
        $orders = 0;
        foreach ($this->due() as ['order' => $order, 'why' => $why]) {
            try {
                $released = $this->stock->release($order, $why);
                $pieces += array_sum(array_column($released, 'quantity'));
                $orders += $released ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($pieces > 0) {
            Log::info("orders:soltar-apartados: {$pieces} pieza(s) de {$orders} pedido(s) volvieron a la venta.");
        }

        return $pieces;
    }

    /**
     * .215 (dueño, 06/12/2026: la agencia cerró el sábado y el domingo no trabaja): lo que avisa "Tu día", sin los pedidos de
     * una agencia que hoy descansa. Vuelven solos su siguiente día de trabajo.
     */
    public function streetToRemind(): array
    {
        return array_values(array_filter($this->streetOverdue(), fn (array $o) => !$o['rest_today']));
    }

    /**
     * Los pedidos que siguen con el motorizado después del cierre de su agencia: los que salieron un día anterior, y los de
     * hoy si su agencia ya cerró. Para "Tu día" (el más viejo primero). rest_today: hoy es día libre de su agencia según su
     * horario por día (.215: ese día "Tu día" no lo avisa; una agencia apagada sí, porque puede quedar así muchos días).
     *
     * @return list<array{id: int, name: string, status: string, agency: string, since: string, product: string, since_at: int, rest_today: bool}>
     */
    public function streetOverdue(): array
    {
        $st = DB::table('statuses')->whereIn('description', self::STREET)->pluck('description', 'id');
        if ($st->isEmpty()) {
            return [];
        }
        $orders = Order::whereIn('status_id', $st->keys()->all())->get(['id', 'name', 'status_id', 'agency_id', 'updated_at']);
        if ($orders->isEmpty()) {
            return [];
        }
        $entered = DB::table('order_tracking_comprehensive_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->whereIn('l.order_id', $orders->pluck('id')->all())->whereColumn('l.to_status_id', 'o.status_id')
            ->groupBy('l.order_id')->selectRaw('l.order_id, MAX(l.created_at) AS entered_at')->pluck('entered_at', 'l.order_id');
        $agencies = User::whereIn('id', $orders->pluck('agency_id')->filter()->unique()->all())->get()->keyBy('id');
        $products = DB::table('order_products as op')->join('products as p', 'p.id', '=', 'op.product_id')
            ->whereIn('op.order_id', $orders->pluck('id')->all())->orderBy('op.id')
            ->get(['op.order_id', DB::raw('COALESCE(p.showable_name, p.title, p.name) AS product')])
            ->unique('order_id')->pluck('product', 'order_id');

        $out = [];
        foreach ($orders as $order) {
            if ($this->stock->withRider($order)) {
                continue; // la logística propia tiene sus propios plazos de retorno (Logistics\Returns)
            }
            $since = Carbon::parse($entered[$order->id] ?? $order->updated_at ?? now());
            $agency = $agencies[$order->agency_id] ?? null;
            if (!self::afterClose($since, $agency)) {
                continue;
            }
            $out[] = [
                'id' => (int) $order->id,
                'name' => (string) $order->name,
                'status' => (string) $st[$order->status_id],
                'agency' => $agency ? (string) $agency->names : 'sin agencia',
                'since' => $since->format('d/m H:i'),
                'product' => (string) ($products[$order->id] ?? ''),
                'since_at' => $since->timestamp,
                'rest_today' => self::restToday($agency),
            ];
        }
        usort($out, fn ($a, $b) => $a['since_at'] <=> $b['since_at']);

        return $out;
    }

    /**
     * La regla 60, «después del cierre»: lo que salió un día anterior, siempre; lo de hoy, si su agencia ya cerró hoy según
     * su horario (sin horario, solo lo de días anteriores). La usan «Tu día» (arriba) y la barra de la agencia (.224,
     * Inventory\RiderDebts).
     */
    public static function afterClose(Carbon $since, ?User $agency): bool
    {
        $week = $agency ? WorkingHours::weekSchedule($agency) : null;
        $close = $week[now()->dayOfWeekIso][1] ?? null;
        $closed = $close !== null && now()->format('H:i') >= $close;

        return $since->lt(now()->startOfDay()) || $closed;
    }

    /**
     * .215: hoy es el día libre de la agencia según su horario por día (una agencia sin horario por día no descansa). n8n-6
     * (dueño, 15/12/2026: «No voy a trabajar ninguno de los 4 días de los feriados que tocan»): un feriado descansan todas.
     */
    public static function restToday(?User $agency): bool
    {
        if (Holidays::isHoliday(now())) {
            return true;
        }
        $week = $agency ? WorkingHours::weekSchedule($agency) : null;

        return is_array($week) && $week[now()->dayOfWeekIso] === null;
    }
}

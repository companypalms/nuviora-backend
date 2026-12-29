<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderTrackingComprehensiveLog;
use App\Models\OrderUpdate;
use App\Models\Status;
use App\Models\User;
use App\Services\Business\BusinessService;
use App\Services\Finance\OrderEconomics;
use App\Services\Inventory\OrderStock;
use App\Services\Storefront\PrepaidMessages;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * .198 (dueño, 04/12/2026: "las ordenes que llevan mas de 30 dias en sinstock deberian borrarse"; eligió cancelarlas, no
 * borrarlas): un pedido que lleva más de 30 días seguidos en "Sin Stock" se cancela solo, cada noche
 * (orders:cancel-old-sin-stock), con el motivo "Más de 30 días en «Sin Stock»". Antes se quedaba para siempre en los
 * tableros y, si llegaba stock de su producto, volvía a la vida (se repartía y n8n le escribía a un cliente de hace meses).
 *
 * - Cuenta desde la última vez que entró a "Sin Stock" (order_tracking_comprehensive_logs); sin ese registro, desde su
 *   última actualización (nunca antes de tiempo).
 * - No se cancelan solos los que ya tienen el dinero del cliente: pago por adelantado, pagos anotados o un cambio. Se
 *   quedan, y el calendario del dueño los muestra ("Pedidos pagados detenidos") para que decida. `.286`: ahí también sale el
 *   que tiene «✅ Ya pagó» desde el primer día en "Sin Stock", o con más de STUCK_DAYS sin pasar a la agencia (paidWaiting).
 * - Como el cierre de la jornada: en bloque, sin pasar por los observers (n8n no se entera: al cliente no se le escribe),
 *   con su línea en el historial, el motivo, el cambio de estado y el stock al día. Conserva su vendedora, pero no le
 *   cuenta en sus cancelaciones (SellerKpis).
 */
class StaleSinStock
{
    public const DAYS = 30;

    /** `.286`: cuántos días puede llevar pagado sin pasar a la agencia antes de salir en «Tu día». */
    public const STUCK_DAYS = 2;

    /**
     * Los pedidos que llevan más de DAYS días en "Sin Stock": los que se cancelan y los que ya pagaron (no se tocan).
     *
     * @return array{cancel: Collection<int, Order>, paid: Collection<int, Order>, days: array<int, int>}
     */
    public function stale(): array
    {
        $sinStock = (int) Status::where('description', OrderStatus::SIN_STOCK)->value('id');
        if (!$sinStock) {
            return ['cancel' => collect(), 'paid' => collect(), 'days' => []];
        }

        $orders = Order::where('status_id', $sinStock)
            ->get(['id', 'name', 'status_id', 'agent_id', 'created_at', 'updated_at', 'prepaid_at', 'is_return', 'is_exchange']);
        $entered = [];
        $paid = [];
        foreach (array_chunk($orders->pluck('id')->all(), 1000) as $chunk) {
            $entered += DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $chunk)->where('to_status_id', $sinStock)
                ->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS entered_at')->pluck('entered_at', 'order_id')->all();
            $paid += DB::table('order_payments')->whereIn('order_id', $chunk)->groupBy('order_id')
                ->havingRaw('SUM(amount) > 0')->pluck('order_id', 'order_id')->all();
        }

        $limit = now()->subDays(self::DAYS);
        $days = [];
        $stale = $orders->filter(function (Order $o) use ($entered, $limit, &$days) {
            $since = isset($entered[$o->id]) ? Carbon::parse($entered[$o->id]) : Carbon::instance($o->updated_at ?? $o->created_at ?? now());
            $days[$o->id] = (int) floor($since->diffInDays(now()));

            return $since->lt($limit);
        });
        [$paidOrders, $cancel] = $stale->partition(
            fn (Order $o) => $o->prepaid_at !== null || $o->is_return || $o->is_exchange || isset($paid[$o->id])
        );

        return ['cancel' => $cancel->values(), 'paid' => $paidOrders->values(), 'days' => $days];
    }

    /**
     * Cancela los vencidos. Con $dryRun solo los cuenta.
     *
     * @return array{cancelled: int, paid: int}
     */
    public function run(bool $dryRun = false): array
    {
        ['cancel' => $cancel, 'paid' => $paid, 'days' => $days] = $this->stale();
        if ($dryRun || $cancel->isEmpty()) {
            return ['cancelled' => $dryRun ? $cancel->count() : 0, 'paid' => $paid->count()];
        }

        $sinStock = (int) Status::where('description', OrderStatus::SIN_STOCK)->value('id');
        $cancelado = (int) Status::where('description', OrderStatus::CANCELADO)->value('id');
        if (!$cancelado) {
            Log::error('orders:cancel-old-sin-stock: no existe el estado "Cancelado".');

            return ['cancelled' => 0, 'paid' => $paid->count()];
        }

        $now = now()->startOfSecond();
        $doneIds = [];
        foreach ($cancel->pluck('id')->chunk(500) as $chunk) {
            // Solo si sigue en "Sin Stock" (pudo llegarle stock mientras tanto)
            Order::whereIn('id', $chunk->all())->where('status_id', $sinStock)->update(['status_id' => $cancelado, 'cancelled_at' => $now]);
            array_push($doneIds, ...Order::whereIn('id', $chunk->all())->where('status_id', $cancelado)->where('cancelled_at', $now)->pluck('id')->all());
        }
        $done = $cancel->whereIn('id', $doneIds)->values();
        if ($done->isEmpty()) {
            return ['cancelled' => 0, 'paid' => $paid->count()];
        }

        $why = fn (Order $o) => "Cancelada automáticamente: llevaba {$days[$o->id]} días en «Sin Stock» (más de " . self::DAYS . '). Al cliente no se le escribió.';
        $this->record($done, $why, $sinStock, $cancelado, $now);

        try {
            Cancellations::recordBySystem($done, fn (Order $o) => 'Sistema: ' . $why($o), Cancellations::STALE_STOCK_CATEGORY);
        } catch (\Throwable $e) {
            Log::error('orders:cancel-old-sin-stock: no se guardaron los motivos: ' . $e->getMessage());
        }

        foreach (Order::whereIn('id', $done->pluck('id'))->get() as $order) {
            try {
                app(OrderStock::class)->sync($order);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        OrderEconomics::markStale($done->pluck('id')->all());
        Log::info("orders:cancel-old-sin-stock: {$done->count()} pedidos cancelados por llevar más de " . self::DAYS . " días en \"Sin Stock\"; {$paid->count()} ya pagaron y siguen esperando.");

        return ['cancelled' => $done->count(), 'paid' => $paid->count()];
    }

    /**
     * Los que ya pagaron y están detenidos, para el calendario del dueño: el pedido, los días, el producto y por qué.
     * - Los que se salvaron de la cancelación: más de DAYS días en "Sin Stock" (también con pagos anotados, o un cambio).
     * - `.286` (dueño, 23/12/2026, «Sí, apruebo la ficha»), los que tienen «✅ Ya pagó» (prepaid_at): en "Sin Stock" desde el
     *   primer día, o pagados hace más de STUCK_DAYS y todavía sin pasar a la agencia. El cierre ya no los cancela: sin esto
     *   darían vueltas sin que nadie lo sepa. Los que el cliente programó para otro día no salen, y los días cuentan desde la
     *   última fecha que pidió (order_postponements); «Reprogramado para hoy», solo si el último cierre lo pasó a mañana.
     *   28/12/2026: también la encomienda con los pagos anotados completos a la que le falta el comprobante (el cierre tampoco la cancela).
     * - Si nadie comprobó su pago (PrepaidMessages::unchecked), lo dice: devolver un dinero que no entró sería peor.
     *
     * @return list<array{id: int, name: string, days: int, product: string, why: string}>
     */
    public function paidWaiting(): array
    {
        ['paid' => $paid, 'days' => $days] = $this->stale();
        $why = $paid->mapWithKeys(fn (Order $o) => [$o->id => 'Sin stock'])->all();

        $ids = Status::whereIn('description', [OrderStatus::SIN_STOCK, OrderStatus::NUEVO, OrderStatus::REPROGRAMADO_HOY,
            OrderStatus::PENDIENTE_AGENCIA, 'Confirmado', ...BusinessService::RESET_AT_CLOSE])
            ->pluck('description', 'id');
        $prepaid = DeliveryCase::wherePaidOrNoted(Order::query())->whereIn('status_id', $ids->keys())->whereNotIn('id', $paid->pluck('id'))
            ->withMax('payments', 'created_at')->get(['id', 'name', 'status_id', 'prepaid_at', 'received_at', 'scheduled_for', 'courier_shipment', 'current_total_price', 'payment_receipt', 'is_return', 'is_exchange']);
        // El cierre lo pasó a mañana y nadie lo cambió después: la fecha es la que puso ese cierre
        $moved = OrderActivityLog::whereIn('order_id', $prepaid->filter(fn (Order $o) => $ids[$o->status_id] === OrderStatus::REPROGRAMADO_HOY)->pluck('id'))
            ->where('action', 'closing_rescheduled')->orderBy('id')->get(['order_id', 'properties'])->keyBy('order_id')
            ->map(fn (OrderActivityLog $l) => data_get($l->properties, 'new_scheduled_for'));
        $asked = DB::table('order_postponements')->whereIn('order_id', $prepaid->pluck('id'))->orderBy('id')->pluck('scheduled_for', 'order_id');
        foreach ($prepaid as $o) {
            $status = $ids[$o->status_id];
            if ($status !== OrderStatus::SIN_STOCK) {
                $paidAt = Carbon::parse($o->prepaid_at ?? $o->payments_max_created_at ?? now());
                $since = $paidAt->copy()->max(Carbon::parse($asked[$o->id] ?? $paidAt));
                if ($since->gt(now()->subDays(self::STUCK_DAYS)) || ($status === OrderStatus::REPROGRAMADO_HOY
                    && (empty($moved[$o->id]) || $o->scheduled_for?->format('Y-m-d H:i:s') !== $moved[$o->id]))) {
                    continue;
                }
                $days[$o->id] = (int) floor($since->diffInDays(now()));
            }
            $why[$o->id] = match (true) {
                $status === OrderStatus::SIN_STOCK => 'Sin stock',
                $o->received_at !== null => "Volvió de la agencia sin entregarse (en «{$status}»)",
                default => "Sin pasar a la agencia (en «{$status}»)",
            };
            $paid->push($o);
        }
        if ($paid->isEmpty()) {
            return [];
        }
        $products = DB::table('order_products as op')->join('products as p', 'p.id', '=', 'op.product_id')
            ->whereIn('op.order_id', $paid->pluck('id')->all())->orderBy('op.id')
            ->get(['op.order_id', DB::raw('COALESCE(p.showable_name, p.title, p.name) AS product')])
            ->unique('order_id')->pluck('product', 'order_id');

        return $paid->sortByDesc(fn (Order $o) => $days[$o->id])->map(fn (Order $o) => [
            'id' => (int) $o->id,
            'name' => (string) $o->name,
            'days' => $days[$o->id],
            'product' => (string) ($products[$o->id] ?? ''),
            'why' => $why[$o->id] . ($o->payment_receipt_missing ? ' · Falta el comprobante' : '') . ($o->prepaid_at && PrepaidMessages::unchecked((int) $o->id) ? ' · Revisa su pago' : ''),
        ])->values()->all();
    }

    /** El historial: la línea de la pestaña "Acciones", la nota de "Historial" y el cambio de estado (como el cierre). */
    private function record(Collection $orders, callable $why, int $from, int $to, Carbon $now): void
    {
        try {
            foreach ($orders->chunk(500) as $chunk) {
                OrderActivityLog::insert($chunk->map(fn (Order $o) => [
                    'order_id' => $o->id,
                    'user_id' => null,
                    'actor_role' => 'Sistema',
                    'action' => 'stale_stock_cancelled',
                    'description' => $why($o),
                    'properties' => json_encode(array_filter(['old_status' => $from, 'new_status' => $to, 'agent_id' => $o->agent_id], fn ($v) => $v !== null)),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all());
                OrderTrackingComprehensiveLog::insert($chunk->map(fn (Order $o) => [
                    'order_id' => $o->id,
                    'from_status_id' => $from,
                    'to_status_id' => $to,
                    'seller_id' => $o->agent_id,
                    'user_id' => null,
                    'was_unassigned' => false,
                    'was_reassigned' => false,
                    'previous_seller_id' => null,
                    'description' => 'Cancelada por el sistema: más de ' . self::DAYS . ' días en «Sin Stock»',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all());
            }
            // La nota que ven la vendedora y la agencia en "Historial" (como "Sin Stock" automático, a nombre del Admin)
            $adminId = User::whereHas('role', fn ($q) => $q->where('description', 'Admin'))->orderBy('id')->value('id');
            if ($adminId) {
                foreach ($orders->chunk(500) as $chunk) {
                    OrderUpdate::insert($chunk->map(fn (Order $o) => [
                        'order_id' => $o->id,
                        'user_id' => $adminId,
                        'message' => '🚫 AUTOMÁTICO: ' . $why($o),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->values()->all());
                }
            }
        } catch (\Throwable $e) {
            Log::error('orders:cancel-old-sin-stock: no se pudo escribir el historial: ' . $e->getMessage());
        }
    }
}

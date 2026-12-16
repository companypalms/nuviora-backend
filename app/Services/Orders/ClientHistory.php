<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Support\SchemaCheck;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * negocio-3 (dueño, 14/12/2026): el historial del cliente. En cada tarjeta de «Órdenes» y de la vista simple, y arriba del chat
 * de «WhatsApp CRM», una línea con los pedidos que ese cliente hizo ANTES del de la tarjeta («3 pedidos antes: 1 entregado, 2
 * rechazados en la puerta») y, si rechazó alguno, el aviso en ámbar. Sin cambios ni devoluciones (no son pedidos nuevos). Cuenta
 * los de todas las vendedoras, solo como números. Lo ven la vendedora, el Admin, el Gerente y el Master; la agencia y el
 * repartidor no.
 * - Una sola consulta por página (orders.client_id tiene índice), más una para el motivo de los cancelados, si hay.
 * - «Antes» = creado antes que el pedido de la tarjeta (a la misma hora, con un número de pedido menor). En una tarjeta vieja no
 *   cuentan los pedidos que vinieron después. La tarjeta nunca se cuenta a sí misma; la de un cambio o una devolución cuenta los
 *   pedidos normales de antes. En el chat, «la tarjeta» es su último pedido.
 * - La venta no reportada que el dueño le cobró a la agencia (orders.unreported_sale_at, la S5) cuenta como entregada: el cliente
 *   sí lo recibió.
 * - Un rechazo en la puerta que cierra la vendedora queda «Cancelado» (desde «Novedades» ella solo puede cancelar), con un motivo
 *   de la lista de la puerta (Rejections, la misma de «Rechazado»): cuenta como rechazado en la puerta, con su aviso.
 */
final class ClientHistory
{
    /** Los roles que ven el historial. */
    public const ROLES = ['Admin', 'Gerente', 'Master', 'Vendedor'];

    private const GROUPS = ['delivered', 'rejected', 'cancelled', 'open'];

    /**
     * El grupo de un estado. $door: la última cancelación del pedido tiene un motivo de la lista de la puerta (canceló después de
     * salir con el motorizado).
     */
    public static function group(string $status, bool $unreportedSale = false, bool $door = false): string
    {
        if ($unreportedSale) {
            return 'delivered';
        }

        return match ($status) {
            OrderStatus::ENTREGADO => 'delivered',
            OrderStatus::RECHAZADO, OrderStatus::POR_APROBAR_RECHAZO => 'rejected',
            OrderStatus::CANCELADO => $door ? 'rejected' : 'cancelled',
            default => 'open',
        };
    }

    /**
     * Los pedidos normales de cada cliente, con su momento de creación y su grupo.
     *
     * @param array<int> $clientIds
     * @return array<int, list<array{id: int, at: string, group: string}>>
     */
    public function ordersOf(array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if ($clientIds === []) {
            return [];
        }
        $withSale = SchemaCheck::hasColumn('orders', 'unreported_sale_at');
        $rows = [];
        foreach (array_chunk($clientIds, 500) as $chunk) {
            DB::table('orders as o')->join('statuses as s', 's.id', '=', 'o.status_id')
                ->whereIn('o.client_id', $chunk)
                ->where(fn ($q) => $q->whereNull('o.is_return')->orWhere('o.is_return', false))
                ->where(fn ($q) => $q->whereNull('o.is_exchange')->orWhere('o.is_exchange', false))
                ->select('o.id', 'o.client_id', 'o.created_at', 's.description as status')
                ->selectRaw($withSale ? 'o.unreported_sale_at AS sale_at' : 'NULL AS sale_at')
                ->get()
                ->each(function ($r) use (&$rows) {
                    $rows[] = $r;
                });
        }
        $door = $this->doorCancelled(array_map(fn ($r) => (int) $r->id, array_filter($rows, fn ($r) => $r->status === OrderStatus::CANCELADO)));
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->client_id][] = [
                'id' => (int) $r->id,
                'at' => self::at($r->created_at),
                'group' => self::group((string) $r->status, $r->sale_at !== null, isset($door[(int) $r->id])),
            ];
        }

        return $out;
    }

    /**
     * Cuántos de los pedidos del cliente ($rows, de ordersOf) son de antes del de la tarjeta: creados antes o, a la misma hora,
     * con un id menor. Nunca cuenta la tarjeta misma. Sin la hora de la tarjeta, todos los demás.
     *
     * @param list<array{id: int, at: string, group: string}> $rows
     * @return array{delivered: int, rejected: int, cancelled: int, open: int}
     */
    public static function before(array $rows, int $ownId, ?string $ownAt): array
    {
        $c = array_fill_keys(self::GROUPS, 0);
        foreach ($rows as $r) {
            if ((int) $r['id'] === $ownId) {
                continue;
            }
            if ($ownAt !== null && ([(string) $r['at'], (int) $r['id']] <=> [$ownAt, $ownId]) > 0) {
                continue;
            }
            $c[$r['group']]++;
        }

        return $c;
    }

    /**
     * La línea de cada orden (summary) o null. Las órdenes son modelos Order (o arreglos) con id, client_id y created_at.
     *
     * @return array<int, ?array> por id de la orden
     */
    public function forOrders(iterable $orders): array
    {
        $list = [];
        foreach ($orders as $o) {
            $list[] = $o;
        }
        $rows = $this->ordersOf(array_map(fn ($o) => (int) data_get($o, 'client_id'), $list));
        $out = [];
        foreach ($list as $o) {
            $at = data_get($o, 'created_at');
            $out[(int) data_get($o, 'id')] = self::summary(self::before(
                $rows[(int) data_get($o, 'client_id')] ?? [],
                (int) data_get($o, 'id'),
                $at !== null ? self::at($at) : null,
            ));
        }

        return $out;
    }

    /**
     * La línea de la tarjeta, o null si no hay pedidos antes. text: «3 pedidos antes: 1 entregado, 2 rechazados en la puerta»
     * (solo lo que no es cero, en ese orden; lo que todavía no termina sale «en proceso»); warning: si rechazó en la puerta, el
     * aviso en ámbar.
     *
     * @param array<string, int> $c
     */
    public static function summary(array $c): ?array
    {
        $c = array_merge(array_fill_keys(self::GROUPS, 0), array_map('intval', $c));
        $total = array_sum($c);
        if ($total <= 0) {
            return null;
        }
        $n = fn (int $k, string $one, string $many) => "{$k} " . ($k === 1 ? $one : $many);
        $parts = array_filter([
            $c['delivered'] ? $n($c['delivered'], 'entregado', 'entregados') : null,
            $c['rejected'] ? $n($c['rejected'], 'rechazado', 'rechazados') . ' en la puerta' : null,
            $c['cancelled'] ? $n($c['cancelled'], 'cancelado', 'cancelados') : null,
            $c['open'] ? "{$c['open']} en proceso" : null,
        ]);

        return [
            'total' => $total,
            'delivered' => $c['delivered'],
            'rejected' => $c['rejected'],
            'cancelled' => $c['cancelled'],
            'open' => $c['open'],
            'text' => $n($total, 'pedido', 'pedidos') . ' antes: ' . implode(', ', $parts),
            'warning' => $c['rejected'] > 0
                ? 'Rechazó en la puerta ' . $n($c['rejected'], 'vez', 'veces') . '. Confirma bien antes de enviarlo o pídele el pago por adelantado.'
                : null,
        ];
    }

    /** Si quien mira ve el historial. */
    public static function visibleTo(?string $role): bool
    {
        return in_array($role, self::ROLES, true);
    }

    /**
     * De los pedidos cancelados, los que su última cancelación aplicada tiene un motivo de la lista de la puerta.
     *
     * @param array<int> $ids
     * @return array<int, true>
     */
    private function doorCancelled(array $ids): array
    {
        if ($ids === [] || !SchemaCheck::hasTable('order_cancellations')) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $last = DB::table('order_cancellations')->whereIn('order_id', $chunk)->where('status', 'approved')
                ->groupBy('order_id')->selectRaw('MAX(id) AS id');
            DB::table('order_cancellations')->whereIn('id', $last)->whereIn('category', array_keys(Rejections::REASONS))
                ->pluck('order_id')
                ->each(function ($id) use (&$out) {
                    $out[(int) $id] = true;
                });
        }

        return $out;
    }

    /** El momento de creación como texto comparable («Y-m-d H:i:s», en la hora del sistema). */
    private static function at(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        }
        $text = (string) $value;

        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $text) === 1
            ? $text
            : Carbon::parse($text)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }
}

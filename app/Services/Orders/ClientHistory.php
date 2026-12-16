<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Support\SchemaCheck;
use Illuminate\Support\Facades\DB;

/**
 * negocio-3 (dueño, 14/12/2026): el historial del cliente. En cada tarjeta de «Órdenes» y de la vista simple, y arriba del chat
 * de «WhatsApp CRM», una línea con los OTROS pedidos de ese cliente («3 pedidos antes: 1 entregado, 2 rechazados en la puerta») y,
 * si rechazó alguno, el aviso en ámbar. Sin cambios ni devoluciones (no son pedidos nuevos). Cuenta los de todas las vendedoras,
 * solo como números. Lo ven la vendedora, el Admin, el Gerente y el Master; la agencia y el repartidor no.
 * - Una sola consulta agrupada por página (orders.client_id tiene índice).
 * - La venta no reportada que el dueño le cobró a la agencia (orders.unreported_sale_at, la S5) cuenta como entregada: el cliente
 *   sí lo recibió.
 * - La tarjeta no se cuenta a sí misma: si es un pedido normal, se le resta su grupo; si es un cambio o una devolución, no se
 *   resta nada (ya no estaba en la cuenta). Nunca baja de 0.
 */
final class ClientHistory
{
    /** Los roles que ven el historial. */
    public const ROLES = ['Admin', 'Gerente', 'Master', 'Vendedor'];

    private const GROUPS = ['delivered', 'rejected', 'cancelled', 'open'];

    /** El grupo de un estado. */
    public static function group(string $status, bool $unreportedSale = false): string
    {
        if ($unreportedSale) {
            return 'delivered';
        }

        return match ($status) {
            OrderStatus::ENTREGADO => 'delivered',
            OrderStatus::RECHAZADO, OrderStatus::POR_APROBAR_RECHAZO => 'rejected',
            OrderStatus::CANCELADO => 'cancelled',
            default => 'open',
        };
    }

    /**
     * Cuántos pedidos normales tiene cada cliente en cada grupo.
     *
     * @param array<int> $clientIds
     * @return array<int, array{delivered: int, rejected: int, cancelled: int, open: int}>
     */
    public function forClients(array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if ($clientIds === []) {
            return [];
        }
        $withSale = SchemaCheck::hasColumn('orders', 'unreported_sale_at');
        $out = [];
        foreach (array_chunk($clientIds, 500) as $chunk) {
            $rows = DB::table('orders as o')->join('statuses as s', 's.id', '=', 'o.status_id')
                ->whereIn('o.client_id', $chunk)
                ->where(fn ($q) => $q->whereNull('o.is_return')->orWhere('o.is_return', false))
                ->where(fn ($q) => $q->whereNull('o.is_exchange')->orWhere('o.is_exchange', false))
                ->when($withSale,
                    fn ($q) => $q->groupBy('o.client_id', 's.description', 'sale')
                        ->selectRaw('o.client_id, s.description AS status, CASE WHEN o.unreported_sale_at IS NULL THEN 0 ELSE 1 END AS sale, COUNT(*) AS n'),
                    fn ($q) => $q->groupBy('o.client_id', 's.description')->selectRaw('o.client_id, s.description AS status, 0 AS sale, COUNT(*) AS n'))
                ->get();
            foreach ($rows as $r) {
                $c = (int) $r->client_id;
                $out[$c] ??= array_fill_keys(self::GROUPS, 0);
                $out[$c][self::group((string) $r->status, (int) $r->sale === 1)] += (int) $r->n;
            }
        }

        return $out;
    }

    /**
     * Los otros pedidos del cliente de cada orden, ya como la línea (summary) o null. Las órdenes son modelos Order o arreglos
     * con client_id, status (la descripción), is_return, is_exchange y unreported_sale_at.
     *
     * @return array<int, ?array> por id de la orden
     */
    public function forOrders(iterable $orders): array
    {
        $list = [];
        foreach ($orders as $o) {
            $list[] = $o;
        }
        $counts = $this->forClients(array_map(fn ($o) => (int) data_get($o, 'client_id'), $list));
        $statuses = DB::table('statuses')->pluck('description', 'id');
        $out = [];
        foreach ($list as $o) {
            $own = [
                'status' => (string) ($statuses[(int) data_get($o, 'status_id')] ?? data_get($o, 'status.description', '')),
                'is_return' => (bool) data_get($o, 'is_return'),
                'is_exchange' => (bool) data_get($o, 'is_exchange'),
                'unreported_sale' => data_get($o, 'unreported_sale_at') !== null,
            ];
            $out[(int) data_get($o, 'id')] = self::summary(self::without($counts[(int) data_get($o, 'client_id')] ?? [], $own));
        }

        return $out;
    }

    /**
     * Los pedidos del cliente sin el de la tarjeta (o el del chat): se resta solo si es un pedido normal, y nunca baja de 0.
     *
     * @param array<string, int> $counts
     * @param ?array{status: string, is_return?: bool, is_exchange?: bool, unreported_sale?: bool} $own
     */
    public static function without(array $counts, ?array $own): array
    {
        $counts = array_merge(array_fill_keys(self::GROUPS, 0), array_map('intval', $counts));
        if ($own === null || !empty($own['is_return']) || !empty($own['is_exchange'])) {
            return $counts;
        }
        $g = self::group((string) $own['status'], !empty($own['unreported_sale']));
        $counts[$g] = max(0, $counts[$g] - 1);

        return $counts;
    }

    /**
     * La línea de la tarjeta, o null si no hay otros pedidos. text: «3 pedidos antes: 1 entregado, 2 rechazados en la puerta»
     * (solo lo que no es cero, en ese orden); warning: si rechazó en la puerta, el aviso en ámbar.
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
            $c['open'] ? "{$c['open']} en camino" : null,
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
}

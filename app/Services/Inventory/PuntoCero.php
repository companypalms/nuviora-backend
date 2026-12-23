<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderTrackingComprehensiveLog;
use App\Models\OrderUpdate;
use App\Models\Setting;
use App\Models\Status;
use App\Models\User;
use App\Services\Finance\OrderEconomics;
use App\Services\Orders\Cancellations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * .201 (dueño, 05/12/2026: "quiero que hoy comencemos desde cero… que no se le añadan más productos automáticamente a las
 * agencias, sino que empecemos desde cero con el stock que ya dicen las agencias que tienen"): la limpieza del punto cero,
 * una sola vez, después del conteo de las agencias. Nada se le suma a ninguna agencia:
 *
 * 1. Lo que la agencia dijo en el conteo (--sin-sumar): las piezas separadas que no tiene y las de "En ruta" viejos que ya
 *    contó en su bodega. Se cierran sin tocar el stock (OrderStock::closeWithoutAdding).
 * 2. Los pedidos cerrados que el sistema todavía cree que apartan (o que devolvieron de más): igual, sin tocar el stock.
 * 3. Los pedidos olvidados: apartan una pieza en la bodega y nadie los tocó en FORGOTTEN_DAYS días (ni alguien del equipo
 *    ni el cliente por WhatsApp). Se cancelan como en la .198: con su motivo, sin escribirle al cliente y sin contarle a la
 *    vendedora. No se tocan los que ya pagaron ni los que tienen una fecha de entrega futura puesta por alguien. Su pieza
 *    vuelve a la venta (la agencia la tenía separada y no la contó; si no la tenía, va en el punto 1).
 * 4. Se encienden las reglas de HoldRelease (Programado no guarda; 48 horas) y se aplican de una vez.
 *
 * Antes de tocar nada guarda un respaldo (storage/app/respaldos). Si se corre otra vez, solo hace lo que quede.
 */
class PuntoCero
{
    public const SETTING = 'inventory.punto_cero_at';

    /** Los ajustes que dejan el stock como estaba al cerrar un apartado. */
    public const REFERENCE = 'PuntoCero';

    public const FORGOTTEN_DAYS = 7;

    public function __construct(private OrderStock $stock, private HoldRelease $release)
    {
    }

    /** Si ya se hizo la limpieza (desde entonces valen las reglas nuevas del apartado). */
    public static function done(): bool
    {
        return (string) (Setting::get(self::SETTING) ?? '') !== '';
    }

    /**
     * Lo que haría, sin cambiar nada.
     *
     * @param list<string> $sinSumar números de pedido que dijo la agencia
     * @return array{sin_sumar: Collection, missing: list<string>, ghosts: Collection, forgotten: Collection, kept: Collection, release: list<array{order: Order, why: string, held: Collection}>, street: list<array>, done_at: ?string}
     */
    public function plan(array $sinSumar = []): array
    {
        $st = DB::table('statuses')->pluck('id', 'description');
        $ids = fn (array $names) => collect($names)->map(fn ($n) => $st[$n] ?? null)->filter()->map(fn ($id) => (int) $id)->values()->all();
        $returns = $ids(OrderStatus::RETURN_STATUSES);
        $delivered = $ids([OrderStatus::ENTREGADO]);
        $street = $ids(HoldRelease::STREET);

        // Lo que tiene cada orden fuera, por almacén y producto (las entregadas, solo si devolvieron de más)
        $net = "SUM(CASE WHEN m.movement_type = 'out' THEN m.quantity ELSE -m.quantity END)";
        $holders = Order::whereIn('id', DB::table('inventory_movements as m')->join('orders as o', 'o.id', '=', 'm.reference_id')
            ->where('m.reference_type', OrderStock::REFERENCE)->whereIn('m.movement_type', ['out', 'in'])
            ->groupByRaw('m.reference_id, COALESCE(m.from_warehouse_id, m.to_warehouse_id), m.product_id, o.status_id')
            ->havingRaw("({$net} <> 0 AND o.status_id <> ?) OR {$net} < 0", [$delivered[0] ?? 0])
            ->pluck('m.reference_id')->unique()->values()->all())
            ->get()
            ->map(fn (Order $o) => ['order' => $o, 'held' => $this->stock->held($o)->values()])
            ->filter(fn ($h) => $h['held']->isNotEmpty() && !$this->stock->withRider($h['order']))
            ->filter(fn ($h) => !in_array((int) $h['order']->status_id, $delivered, true) || $h['held']->contains(fn ($r) => $r['quantity'] < 0))
            ->keyBy(fn ($h) => $h['order']->id);

        // 1. Lo que dijo la agencia
        $wanted = collect($sinSumar)->map(fn ($n) => ltrim(trim((string) $n), '#'))->filter()->unique()->values();
        $byName = $wanted->isEmpty() ? collect() : Order::whereIn('name', $wanted->flatMap(fn ($n) => [$n, "#{$n}"])->all())->get(['id', 'name'])
            ->groupBy(fn ($o) => ltrim((string) $o->name, '#'));
        $missing = $wanted->filter(fn ($n) => ($byName[$n] ?? collect())->count() !== 1)->values()->all();
        $sinSumarIds = $wanted->map(fn ($n) => ($byName[$n] ?? collect())->count() === 1 ? (int) $byName[$n]->first()->id : null)->filter()->all();
        $agencyClosed = $holders->only($sinSumarIds)->values();

        // 2. Pedidos cerrados (o que devolvieron de más)
        $ghosts = $holders->except($sinSumarIds)->filter(fn ($h) => $h['order']->is_return
            || in_array((int) $h['order']->status_id, $returns, true) || $h['held']->contains(fn ($r) => $r['quantity'] < 0))->values();

        // 3. Olvidados: apartan en la bodega y nadie los tocó
        $candidates = $holders->filter(fn ($h) => !$h['order']->is_return && !in_array((int) $h['order']->status_id, [...$returns, ...$delivered, ...$street], true)
            && $h['held']->contains(fn ($r) => $r['quantity'] > 0));
        $forgotten = collect();
        $kept = collect();
        if ($candidates->isNotEmpty()) {
            $cids = $candidates->keys()->all();
            $since = now()->subDays(self::FORGOTTEN_DAYS);
            $touched = collect([
                DB::table('order_activity_logs')->whereIn('order_id', $cids)->whereNotNull('user_id')->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS at')->pluck('at', 'order_id'),
                DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $cids)->whereNotNull('user_id')->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS at')->pluck('at', 'order_id'),
                // la marca del sistema va al principio, después del emoji: la duda de un cliente que dice «automático» sí cuenta (Fallas viejas 17/12, 1)
                DB::table('order_updates')->whereIn('order_id', $cids)->where('message', 'not like', '_ AUTOMÁTICO:%')->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS at')->pluck('at', 'order_id'),
                DB::table('whatsapp_messages')->whereIn('order_id', $cids)->where('is_from_client', true)->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS at')->pluck('at', 'order_id'),
            ]);
            $paid = DB::table('order_payments')->whereIn('order_id', $cids)->groupBy('order_id')->havingRaw('SUM(amount) > 0')->pluck('order_id', 'order_id');
            $future = DB::table('order_postponements as p')->whereIn('p.order_id', $cids)
                ->whereRaw('p.id = (SELECT MAX(p2.id) FROM order_postponements p2 WHERE p2.order_id = p.order_id)')
                ->where('p.scheduled_for', '>', now())->pluck('p.scheduled_for', 'p.order_id');
            foreach ($candidates as $id => $h) {
                $o = $h['order'];
                $last = collect([$o->created_at, ...$touched->map(fn ($t) => $t[$id] ?? null)->all()])->filter()
                    ->map(fn ($t) => Carbon::parse($t))->max();
                if ($last && $last->gte($since)) {
                    continue;
                }
                $days = $last ? (int) floor($last->diffInDays(now())) : null;
                $row = $h + ['days' => $days];
                if ($o->prepaid_at !== null || $o->is_exchange || isset($paid[$id])) {
                    $kept->push($row + ['why' => 'ya pagó']);
                } elseif (isset($future[$id])) {
                    $kept->push($row + ['why' => 'tiene fecha de entrega el ' . Carbon::parse($future[$id])->format('d/m')]);
                } else {
                    $forgotten->push($row);
                }
            }
        }

        // 4. Lo que se suelta al encender las reglas (sin lo que ya se cerró o se cancela arriba)
        $handled = array_merge($sinSumarIds, $ghosts->map(fn ($h) => $h['order']->id)->all(), $forgotten->map(fn ($h) => $h['order']->id)->all());
        $release = array_values(array_map(fn ($d) => $d + ['held' => $this->stock->held($d['order'])->where('quantity', '>', 0)->values()],
            array_filter($this->release->due(), fn ($d) => !in_array($d['order']->id, $handled, true))));

        return [
            'sin_sumar' => $agencyClosed,
            'missing' => $missing,
            'ghosts' => $ghosts,
            'forgotten' => $forgotten->values(),
            'kept' => $kept->values(),
            'release' => $release,
            'street' => $this->release->streetOverdue(),
            'done_at' => self::done() ? (string) Setting::get(self::SETTING) : null,
        ];
    }

    /**
     * La limpieza: guarda el respaldo, cierra sin sumar, cancela los olvidados y enciende las reglas del apartado.
     *
     * @param list<string> $sinSumar
     * @return array{plan: array, backup: string, closed: int, cancelled: int, released: int}
     */
    public function run(array $sinSumar = []): array
    {
        $plan = $this->plan($sinSumar);
        $backup = $this->backup($plan);

        $closed = 0;
        foreach ($plan['sin_sumar'] as $h) {
            $closed += $this->close($h['order'], 'la agencia dijo en el conteo que no la tiene separada, o que ya la contó en su bodega');
        }
        foreach ($plan['ghosts'] as $h) {
            $closed += $this->close($h['order'], 'pedido ' . mb_strtolower((string) Status::whereKey($h['order']->status_id)->value('description')) . ' que seguía apartando');
        }
        $cancelled = $this->cancelForgotten($plan['forgotten']);

        if (!self::done()) {
            Setting::set(self::SETTING, now()->format('Y-m-d H:i:s'));
        }
        $released = $this->release->run();
        Log::info("inventory:punto-cero: {$closed} pedido(s) cerrados sin sumar, {$cancelled} olvidados cancelados, {$released} pieza(s) soltadas. Respaldo: {$backup}");

        return ['plan' => $plan, 'backup' => $backup, 'closed' => $closed, 'cancelled' => $cancelled, 'released' => $released];
    }

    private function close(Order $order, string $why): int
    {
        try {
            return $this->stock->closeWithoutAdding($order, $why) ? 1 : 0;
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Como StaleSinStock (.198): en bloque, sin observers (n8n no se entera), con todo su rastro y el stock al día. */
    private function cancelForgotten(Collection $forgotten): int
    {
        $cancelado = (int) Status::where('description', OrderStatus::CANCELADO)->value('id');
        if ($forgotten->isEmpty() || !$cancelado) {
            return 0;
        }
        $now = now()->startOfSecond();
        $orders = $forgotten->map(fn ($h) => $h['order']);
        $days = $forgotten->mapWithKeys(fn ($h) => [$h['order']->id => $h['days']]);
        $done = collect();
        foreach ($orders as $o) {
            // Solo si sigue en el mismo estado (alguien pudo tocarlo mientras tanto)
            if (Order::whereKey($o->id)->where('status_id', $o->status_id)->update(['status_id' => $cancelado, 'cancelled_at' => $now])) {
                $done->push($o);
            }
        }
        if ($done->isEmpty()) {
            return 0;
        }

        $why = fn (Order $o) => 'Cancelada automáticamente: nadie la tocó en ' . ($days[$o->id] ?? self::FORGOTTEN_DAYS)
            . ' días (ni el equipo ni el cliente) y guardaba una pieza en la agencia. Al cliente no se le escribió.';
        try {
            $statuses = Status::pluck('description', 'id');
            $adminId = User::whereHas('role', fn ($q) => $q->where('description', 'Admin'))->orderBy('id')->value('id');
            foreach ($done as $o) {
                OrderActivityLog::insert([
                    'order_id' => $o->id, 'user_id' => null, 'actor_role' => 'Sistema', 'action' => 'forgotten_cancelled', 'description' => $why($o),
                    'properties' => json_encode(array_filter(['old_status' => $o->status_id, 'new_status' => $cancelado, 'agent_id' => $o->agent_id], fn ($v) => $v !== null)),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                OrderTrackingComprehensiveLog::insert([
                    'order_id' => $o->id, 'from_status_id' => $o->status_id, 'to_status_id' => $cancelado, 'seller_id' => $o->agent_id, 'user_id' => null,
                    'was_unassigned' => false, 'was_reassigned' => false, 'previous_seller_id' => null,
                    'description' => 'Cancelada por el sistema (punto cero): nadie la tocó en ' . self::FORGOTTEN_DAYS . ' días y estaba en «' . ($statuses[$o->status_id] ?? '') . '»',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($adminId) {
                    OrderUpdate::insert(['order_id' => $o->id, 'user_id' => $adminId, 'message' => '🚫 AUTOMÁTICO: ' . $why($o), 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('inventory:punto-cero: no se pudo escribir el historial: ' . $e->getMessage());
        }
        try {
            Cancellations::recordBySystem($done, fn (Order $o) => 'Sistema: ' . $why($o), Cancellations::FORGOTTEN_CATEGORY);
        } catch (\Throwable $e) {
            Log::error('inventory:punto-cero: no se guardaron los motivos: ' . $e->getMessage());
        }
        foreach (Order::whereIn('id', $done->pluck('id'))->get() as $order) {
            try {
                $this->stock->sync($order);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        OrderEconomics::markStale($done->pluck('id')->all());

        return $done->count();
    }

    /** El respaldo: cómo estaba cada pedido que se toca, lo que apartaba y el stock de esos productos. */
    private function backup(array $plan): string
    {
        $rows = collect([$plan['sin_sumar'], $plan['ghosts'], $plan['forgotten']])->flatten(1)
            ->merge(array_map(fn ($d) => ['order' => $d['order'], 'held' => $d['held']], $plan['release']));
        $pairs = $rows->flatMap(fn ($h) => collect($h['held'])->map(fn ($r) => [$r['warehouse_id'], $r['product_id']]))->unique(fn ($p) => implode('|', $p))->values();
        $data = [
            'at' => now()->format('Y-m-d H:i:s'),
            'orders' => $rows->map(fn ($h) => ['id' => $h['order']->id, 'name' => $h['order']->name, 'status_id' => $h['order']->status_id,
                'cancelled_at' => $h['order']->cancelled_at, 'held' => collect($h['held'])->values()->all()])->values()->all(),
            'inventories' => $pairs->map(fn ($p) => [
                'warehouse_id' => $p[0], 'product_id' => $p[1],
                'inventory' => DB::table('inventories')->where('warehouse_id', $p[0])->where('product_id', $p[1])->first(['quantity', 'defective_stock']),
                'variants' => DB::table('inventory_variants')->where('warehouse_id', $p[0])->where('product_id', $p[1])->get(['variant_id', 'quantity', 'defective_stock'])->all(),
            ])->all(),
            'last_movement_id' => DB::table('inventory_movements')->max('id'),
        ];
        $dir = storage_path('app/respaldos');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . '/punto-cero-' . now()->format('Ymd-His') . '.json';
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $path;
    }
}

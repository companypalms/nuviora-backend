<?php

namespace App\Services\Business;

use App\Models\BusinessDay;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\Status;
use App\Models\User;
use App\Observers\OrderObserver;
use App\Observers\OrderTrackingObserver;
use App\Services\Assignment\AssignOrderService;
use App\Models\DailyAgentRoster;
use App\Services\Orders\OrderStateRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BusinessService
{
    /**
     * Al cierre vuelven a "Nuevo" sin vendedora (o se cancelan si ya habían llegado así a otro cierre, nunca se
     * confirmaron y no han pagado: OrderStateRules::closingCancels, .222 y .286).
     */
    public const RESET_AT_CLOSE = [
        'Asignado a vendedor',
        'Llamado 1',
        'Llamado 2',
        'Llamado 3',
        'Esperando Ubicacion',
        'Programado para mas tarde',
    ];

    /** Al cierre conservan su estado, pero pierden la vendedora hasta el día programado. */
    public const RELEASED_AT_CLOSE = ['Programado para otro dia', 'Reprogramado'];

    /** pedidos-8: las líneas que el cierre deja en el historial de cada pedido (logClose). «Reabrir jornada» las lee. */
    public const CLOSING_ACTIONS = ['closing_reset', 'closing_rescheduled', 'closing_released', 'closing_cancelled'];

    /** pedidos-8: la nota con que se anula, al reabrir, la cancelación que hizo el cierre (order_cancellations). */
    public const REOPEN_NOTE = 'Anulada: se reabrió la jornada.';

    public function openShop(int $shopId, bool $assignBacklog = false, ?int $openedByUserId = null): array
    {
        $today = now()->toDateString();
        $now = now();

        // 1. Update/Create BusinessDay
        try {
            $day = BusinessDay::firstOrCreate(['date' => $today, 'shop_id' => $shopId]);
        } catch (\Illuminate\Database\QueryException $e) {
            $day = BusinessDay::where('date', $today)->where('shop_id', $shopId)->first();
            if (!$day) throw $e;
        }

        if ($day->open_at) {
            throw new \Exception("La jornada de esta tienda ya fue abierta.", 409);
        }

        $day->update([
            'open_at'   => $now,
            'opened_by' => $openedByUserId,
        ]);

        // 2. Legacy Settings (Global) - Update to keep legacy systems working
        Setting::set('business_is_open', true);
        Setting::set('business_open_dt', $now->toDateTimeString());
        Setting::set('business_last_open_dt', $now->toDateTimeString());
        // El reparto de la tienda arranca el día desde cero (sin arrastrar saldos de ayer).
        app(\App\Services\Assignment\WeightedAssigner::class)->reset(\App\Services\Assignment\WeightedAssigner::poolFor($shopId));

        // 3. 🔥 CLIENT REQUEST: Detectar órdenes programadas para hoy
        $this->processScheduledOrders($shopId);

        // Las que recuperaron stock con la tienda cerrada salen ahora de "Sin Stock" (Fran, 15/10/2026)
        try {
            $released = app(\App\Services\InventoryService::class)->releaseWaitingForOpening($shopId);
            if ($released) {
                Log::info("Shop $shopId: {$released} órdenes salieron de 'Sin Stock' al abrir (recuperaron stock de noche).");
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $assigned = 0;
        if ($assignBacklog) {
            // 🔥 FIX: Usar el inicio del día actual como límite inferior.
            // El 'business_last_close_dt' puede ser de ayer, pero las órdenes que llegaron
            // de madrugada tienen updated_at/created_at de HOY, por lo que no caían en el rango.
            // Tomamos el mínimo entre el último cierre y el inicio del día para no perder ninguna.
            $lastClose = Setting::get('business_last_close_dt');
            $startOfDay = now()->startOfDay();
            
            if ($lastClose) {
                $lastCloseDate = now()->parse($lastClose);
                // Usar el más antiguo de los dos para capturar todo
                $from = $lastCloseDate->lessThan($startOfDay) ? $lastCloseDate : $startOfDay;
            } else {
                $from = $startOfDay;
            }
            
            $to = now();
            $assigned = app(AssignOrderService::class)->assignBacklog($from, $to, $shopId);
        }

        return [
            'open_dt'  => $now->toDateTimeString(),
            'open_at'  => $day->open_at->toDateTimeString(),
            'assigned' => $assigned,
            'is_open'  => true
        ];
    }

    public function closeShop(int $shopId, ?int $closedByUserId = null): array
    {
        $today = now()->toDateString();
        $now = now();

        $day = BusinessDay::where('date', $today)->where('shop_id', $shopId)->first();

        if (!$day || !$day->open_at) {
            throw new \Exception("No puedes cerrar sin haber abierto la jornada.", 422);
        }

        if ($day->close_at) {
            throw new \Exception("La jornada ya fue cerrada.", 409);
        }

        // pedidos-8: quiénes estaban activas en el roster, para volver a prenderlas si el Admin reabre la jornada
        $roster = DailyAgentRoster::where('date', $today)->where('shop_id', $shopId)->where('is_active', true)
            ->orderBy('agent_id')->pluck('agent_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $day->update([
            'close_at'        => $now,
            'closed_by'       => $closedByUserId,
            'roster_at_close' => $roster,
        ]);

        // Legacy Settings
        Setting::set('business_is_open', false);
        Setting::set('business_close_dt', $now->toDateTimeString());
        Setting::set('business_last_close_dt', $now->toDateTimeString());

        // 🛑 Desactivar roster: Ningún agente debe quedar activo al cerrar la tienda.
        // Esto bloquea asignaciones de WhatsApp CRM y backlog fuera de horario.
        DailyAgentRoster::where('date', $today)
            ->where('shop_id', $shopId)
            ->update(['is_active' => false]);
        Log::info("Shop $shopId: Roster desactivado al cerrar la jornada.");

        // Reset Orders Logic (pedidos-8: devuelve cuántos movió, para el mensaje del cierre)
        $moved = $this->resetOrdersForShop($shopId);

        return [
            'close_dt' => $now->toDateTimeString(),
            'close_at' => $day->close_at->toDateTimeString(),
            'is_open'  => false
        ] + $moved;
    }

    /**
     * pedidos-8 (dueño, 14/12/2026: «aviso antes de cerrar con cuántos vuelven a «Nuevo» y cuántos se cancelan»): lo que el
     * cierre le haría ahora a los pedidos de la tienda, sin escribir nada. Usa los mismos grupos que el cierre
     * (closingGroups), así el aviso dice lo mismo que después hace «Cerrar la jornada».
     *
     * @return array{to_new: int, to_cancel: int, to_tomorrow: int, released: int}
     */
    public function closePreview(int $shopId): array
    {
        return $this->countGroups($this->closingGroups($shopId));
    }

    /**
     * pedidos-8: los pedidos de la tienda que movería el cierre, ahora, en sus cuatro grupos (regla 24):
     * - cancel: en RESET_AT_CLOSE, ya llegaron así a otro cierre, nunca se confirmaron y no han pagado
     *   (OrderStateRules::closingCancels);
     * - reset y reset_confirmed: los demás de RESET_AT_CLOSE, que vuelven a «Nuevo» (con la marca, o sin ella si ya se
     *   confirmaron una vez, pedidos-1, o si ya pagaron por adelantado, .286);
     * - tomorrow: «Reprogramado para hoy», que pasa a mañana a las 9:00;
     * - release: RELEASED_AT_CLOSE con vendedora, que la sueltan hasta su día.
     * Los estados no se cruzan entre grupos: leerlos todos antes de cambiar nada da lo mismo que leerlos de a uno. Ninguno
     * lleva lo que «Atención automática» está confirmando (ConfirmByButton::activeOrderIds): sigue al abrir.
     *
     * @return array{cancel: Collection<int, Order>, reset: Collection<int, Order>, reset_confirmed: Collection<int, Order>, tomorrow: Collection<int, Order>, release: Collection<int, Order>}
     */
    public function closingGroups(int $shopId): array
    {
        $ids = fn (array $names) => Status::whereIn('description', $names)->pluck('id');
        // La IA como primera línea, etapa B: lo que «Atención automática» está confirmando (el cliente ya tocó «Sí») no se cancela
        // ni vuelve a «Nuevo»: sigue al abrir, con su hora de espera (Attention\ConfirmByButton)
        $toProcess = Order::where('shop_id', $shopId)->whereIn('status_id', $ids(self::RESET_AT_CLOSE))
            ->whereNotIn('id', \App\Services\Attention\ConfirmByButton::activeOrderIds())
            ->get(['id', 'reset_count', 'received_at', 'prepaid_at', 'status_id', 'agent_id', 'courier_shipment', 'current_total_price', 'is_return', 'is_exchange']);
        $cancels = fn ($o) => OrderStateRules::closingCancels($o);
        $stays = $toProcess->reject($cancels);

        return [
            'cancel'          => $toProcess->filter($cancels)->values(),
            'reset'           => $stays->reject(fn ($o) => OrderStateRules::closingKeeps($o))->values(),
            'reset_confirmed' => $stays->filter(fn ($o) => OrderStateRules::closingKeeps($o))->values(),
            'tomorrow'        => Order::where('shop_id', $shopId)->whereIn('status_id', $ids(['Reprogramado para hoy']))
                ->get(['id', 'status_id', 'agent_id', 'scheduled_for']),
            'release'         => Order::where('shop_id', $shopId)->whereIn('status_id', $ids(self::RELEASED_AT_CLOSE))->whereNotNull('agent_id')
                ->get(['id', 'status_id', 'agent_id', 'scheduled_for']),
        ];
    }

    /** @return array{to_new: int, to_cancel: int, to_tomorrow: int, released: int} */
    private function countGroups(array $groups): array
    {
        return [
            'to_new'      => $groups['reset']->count() + $groups['reset_confirmed']->count(),
            'to_cancel'   => $groups['cancel']->count(),
            'to_tomorrow' => $groups['tomorrow']->count(),
            'released'    => $groups['release']->count(),
        ];
    }

    /**
     * pedidos-8 «Reabrir jornada» (dueño, 14/12/2026: «… + botón «Reabrir jornada» solo Admin»). Deshace un cierre por error:
     * la tienda se abre otra vez, las vendedoras que estaban en el roster vuelven a recibir y cada pedido que movió ese cierre
     * vuelve como estaba. Qué pasa con los pedidos se le preguntó al dueño el 15/12/2026; mientras contesta va la recomendada,
     * la (c): cada uno vuelve a su estado y a su vendedora sin escribirle al cliente, y también los que ese cierre canceló,
     * con su marca «Día anterior» (si al cierre de verdad siguen sin resolverse, se cancelan como estaba previsto).
     * - Solo la jornada de hoy, abierta y cerrada, y no en una tienda automática que ya pasó su hora de cierre (reopenBlocked).
     * - Un pedido solo vuelve si sigue como lo dejó el cierre; si alguien lo movió después, se salta y se cuenta.
     * - Si su vendedora ya está desactivada, vuelve sin ella y se reparte.
     * - n8n no se entera (como en el cierre) y la lista de cambios de estado tampoco (OrderTrackingObserver::$muted).
     * - La pieza que el cierre devolvió al almacén no se vuelve a apartar sola (OrderStock solo aparta al salir a la agencia).
     * Después, como al abrir: sale de «Sin Stock» lo que recuperó stock con la tienda cerrada y se reparte lo pendiente. No
     * se repiten processScheduledOrders (ya corrió al abrir) ni WeightedAssigner::reset (el reparto del día sigue).
     *
     * @return array{roster: string, restored: int, unassigned: int, skipped: int, cancelled_restored: int, released_sin_stock: int, assigned: int, is_open: bool, reopened_at: string}
     */
    public function reopenShop(int $shopId, ?int $userId = null): array
    {
        $now = now();
        $touched = [];
        $result = DB::transaction(function () use ($shopId, $userId, $now, &$touched) {
            $day = BusinessDay::where('date', $now->toDateString())->where('shop_id', $shopId)->lockForUpdate()->first();
            if (!$day || !$day->open_at || !$day->close_at) {
                throw new \Exception('La jornada de hoy de esta tienda no está cerrada.', 409);
            }
            if ($blocked = $this->reopenBlocked($shopId)) {
                throw new \Exception($blocked, 409);
            }
            $closedAt = $day->close_at->copy();

            $day->update(['close_at' => null, 'reopened_at' => $now, 'reopened_by' => $userId]);
            Setting::set('business_is_open', true);

            $roster = $this->restoreRoster($day, $shopId);
            $orders = $this->restoreOrders($shopId, $closedAt, $userId, $touched);
            Log::info("Shop $shopId: jornada reabierta (roster {$roster}, {$orders['restored']} pedidos devueltos, {$orders['skipped']} saltados).");

            return ['roster' => $roster] + $orders;
        });

        // Las pantallas de las vendedoras se ponen al día al instante (también la vista sencilla)
        foreach ($touched as $id) {
            try {
                if ($order = Order::find($id)) {
                    event(new \App\Events\OrderUpdated($order));
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Como al abrir (openShop): lo que recuperó stock con la tienda cerrada sale de "Sin Stock" (eso sí le escribe al
        // cliente, igual que cada mañana) y se reparte lo que quedó sin vendedora
        $released = 0;
        try {
            $released = app(\App\Services\InventoryService::class)->releaseWaitingForOpening($shopId);
        } catch (\Throwable $e) {
            report($e);
        }
        $assigned = 0;
        try {
            $assigned = app(AssignOrderService::class)->assignBacklog(now()->startOfDay(), now(), $shopId);
        } catch (\Throwable $e) {
            report($e);
        }

        return $result + ['released_sin_stock' => $released, 'assigned' => $assigned, 'is_open' => true, 'reopened_at' => $now->toDateTimeString()];
    }

    /**
     * pedidos-8: si «Reabrir jornada» no se puede usar en esta tienda, por qué. Una tienda con «Programación Automática» que
     * ya pasó su hora de cierre se volvería a cerrar sola en el próximo minuto (la misma cuenta que
     * CheckShopSchedule::checkClose). Null si se puede.
     */
    public function reopenBlocked(int $shopId): ?string
    {
        $shop = Shop::find($shopId);
        if (!$shop || !$shop->auto_schedule_enabled || !$shop->auto_close_at) {
            return null;
        }
        $close = substr((string) $shop->auto_close_at, 0, 5);
        if (now()->format('H:i') < $close) {
            return null;
        }

        return 'Esta tienda se cierra sola ' . self::atClock($close) . ' y esa hora ya pasó: si la reabres, se vuelve a cerrar en un minuto.';
    }

    /**
     * pedidos-8: cuántos pedidos de la tienda recuperaron stock con la tienda cerrada y siguen en «Sin Stock» esperando la
     * apertura (InventoryService::waitForOpening). Al reabrir salen, como cada mañana, y ese cambio de estado sí avisa a n8n:
     * «Tiendas» se lo dice al Admin antes de «Reabrir jornada» (la revisión del 15/12/2026: decía que al cliente no le llegaba
     * ningún mensaje).
     */
    public function waitingForOpening(int $shopId): int
    {
        $ids = Setting::get(\App\Services\InventoryService::SETTING_WAITING_OPEN, []);
        $sinStock = Status::where('description', 'Sin Stock')->value('id');
        if (!is_array($ids) || !$ids || !$sinStock) {
            return 0;
        }

        return Order::whereIn('id', $ids)->where('shop_id', $shopId)->where('status_id', $sinStock)->count();
    }

    /** pedidos-8: lo que hizo el último cierre de la tienda (para «Tiendas»): cuántos pedidos movió y cuántos canceló. */
    public function closedSummary(int $shopId, Carbon $closedAt): array
    {
        $logs = $this->closingLogs($shopId, $closedAt);

        return [
            'moved'     => $logs->where('action', '!=', 'closing_cancelled')->count(),
            'cancelled' => $logs->where('action', 'closing_cancelled')->count(),
        ];
    }

    /** «a las 2:00 p. m.», «a la 1:00 p. m.» (hora de Venezuela, como la cuenta el sistema). */
    public static function atClock(string $hhmm): string
    {
        $hour = (int) substr($hhmm, 0, 2);
        $h12 = $hour % 12 ?: 12;

        return ($h12 === 1 ? 'a la ' : 'a las ') . $h12 . ':' . substr($hhmm, 3, 2) . ($hour < 12 ? ' a. m.' : ' p. m.');
    }

    /**
     * pedidos-8: prende otra vez a las vendedoras que estaban en el roster al cerrar (sin las desactivadas). Si alguien guardó
     * el roster después del cierre («Guardar Roster» con la tienda cerrada), manda ese: no se toca. Devuelve 'restored',
     * 'kept' o 'missing' (no hay a quién prender: un cierre de antes de esta versión o un roster vacío).
     */
    private function restoreRoster(BusinessDay $day, int $shopId): string
    {
        $today = now()->toDateString();
        if (DailyAgentRoster::where('date', $today)->where('shop_id', $shopId)->where('is_active', true)->exists()) {
            return 'kept';
        }
        $ids = collect($day->roster_at_close ?? [])->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $active = $ids->isEmpty() ? collect() : User::whereIn('id', $ids->all())->whereNull('deactivated_at')->pluck('id');
        foreach ($active as $agentId) {
            DailyAgentRoster::updateOrCreate(['date' => $today, 'shop_id' => $shopId, 'agent_id' => $agentId], ['is_active' => true]);
        }

        return $active->isEmpty() ? 'missing' : 'restored';
    }

    /**
     * pedidos-8: la última línea closing_* de cada pedido de la tienda escrita desde $closedAt (lo que hizo ese cierre). El
     * historial es grande y created_at no tiene índice: se empieza por la llave, desde la última línea de antes del cierre.
     *
     * @return Collection<int, OrderActivityLog>
     */
    private function closingLogs(int $shopId, Carbon $closedAt): Collection
    {
        $before = (int) OrderActivityLog::where('created_at', '<', $closedAt)->orderByDesc('id')->value('id');
        $logs = OrderActivityLog::where('id', '>', $before)->where('created_at', '>=', $closedAt)
            ->whereIn('action', self::CLOSING_ACTIONS)->orderBy('id')->get(['id', 'order_id', 'action', 'properties']);
        if ($logs->isEmpty()) {
            return collect();
        }
        $mine = collect();
        foreach ($logs->pluck('order_id')->unique()->chunk(1000) as $chunk) {
            $mine = $mine->merge(Order::whereIn('id', $chunk->all())->where('shop_id', $shopId)->pluck('id'));
        }
        $mine = $mine->flip();

        return $logs->filter(fn ($l) => isset($mine[$l->order_id]))->keyBy('order_id')->values();
    }

    /**
     * pedidos-8: devuelve cada pedido que movió el cierre (dentro de la transacción de reopenShop). $touched recibe los ids
     * que cambiaron.
     *
     * @return array{restored: int, unassigned: int, skipped: int, cancelled_restored: int}
     */
    private function restoreOrders(int $shopId, Carbon $closedAt, ?int $userId, array &$touched): array
    {
        $out = ['restored' => 0, 'unassigned' => 0, 'skipped' => 0, 'cancelled_restored' => 0];
        $logs = $this->closingLogs($shopId, $closedAt);
        if ($logs->isEmpty()) {
            return $out;
        }
        $st = Status::whereIn('description', ['Nuevo', 'Cancelado', 'Reprogramado para hoy', 'Programado para otro dia'])->pluck('id', 'description');

        // Como en el cierre: n8n no se entera y no queda fila en la lista de cambios de estado
        OrderObserver::$muteWebhooks = true;
        OrderTrackingObserver::$muted = true;
        try {
            foreach ($logs as $log) {
                try {
                    // Cada pedido en su propio punto de guardado: si uno falla a mitad, no queda a medias y los demás siguen
                    [$outcome, $wasCancelled] = DB::transaction(fn () => $this->restoreOne($log, $st, $closedAt, $userId));
                } catch (\Throwable $e) {
                    if (\App\Support\DbRetry::undidTransaction($e)) {
                        throw $e; // el choque deshizo la reapertura entera: que se vea el error y se repita, no «N pedidos devueltos»
                    }
                    report($e);
                    [$outcome, $wasCancelled] = ['skipped', false];
                }
                $out[$outcome]++;
                if ($outcome !== 'skipped') {
                    $touched[] = (int) $log->order_id;
                    $out['cancelled_restored'] += $wasCancelled ? 1 : 0;
                }
            }
        } finally {
            OrderObserver::$muteWebhooks = false;
            OrderTrackingObserver::$muted = false;
        }

        return $out;
    }

    /**
     * pedidos-8: un pedido, según lo que le hizo el cierre (la línea $log). Se guarda con Eloquent (el cliente y su chat
     * siguen a la vendedora, el stock, la ruta y las finanzas se ponen al día); la marca «Día anterior» va aparte, en bloque,
     * para que el historial no diga «se confirmó». Devuelve [restored|unassigned|skipped, si estaba cancelado].
     *
     * @param \Illuminate\Support\Collection<string, int> $st
     * @return array{0: string, 1: bool}
     */
    private function restoreOne(OrderActivityLog $log, Collection $st, Carbon $closedAt, ?int $userId): array
    {
        $order = Order::whereKey($log->order_id)->lockForUpdate()->first();
        if (!$order) {
            return ['skipped', false];
        }
        $p = (array) ($log->properties ?? []);
        $old = isset($p['old_status']) ? (int) $p['old_status'] : null;
        $seller = isset($p['agent_id']) ? (int) $p['agent_id'] : null;
        $status = (int) $order->status_id;
        $mark = fn (int $n) => Order::whereKey($order->id)->update(['reset_count' => $n]);

        switch ($log->action) {
            case 'closing_reset':
                // Sigue en «Nuevo» sin vendedora: vuelve a su estado con ella, sin la marca que le puso el cierre
                if ($status !== (int) $st['Nuevo'] || $order->agent_id !== null || !$old) {
                    return [$this->skipped($order, $log, $userId), false];
                }
                if ($this->sellerActive($seller)) {
                    $order->update(['status_id' => $old, 'agent_id' => $seller]);
                    $mark(0);
                    $this->logReopen($order, $log, $userId, "Volvió a «{$this->statusName($old)}» con {$this->sellerName($seller)} al reabrir la jornada.");

                    return ['restored', false];
                }
                $mark(0);
                $this->logReopen($order, $log, $userId, 'Se quedó en «Nuevo» sin vendedora al reabrir la jornada: ' . $this->whyNoSeller($seller) . ' Se reparte de nuevo.');

                return ['unassigned', false];

            case 'closing_rescheduled':
                // Sigue en «Programado para otro dia» sin vendedora y para la hora que le puso el cierre: vuelve a hoy
                $newAt = $p['new_scheduled_for'] ?? null;
                if ($status !== (int) $st['Programado para otro dia'] || $order->agent_id !== null
                    || ($newAt && $order->scheduled_for?->format('Y-m-d H:i:s') !== $newAt)) {
                    return [$this->skipped($order, $log, $userId), false];
                }
                // Un cierre de antes de esta versión no guardó la hora: hoy a las 9:00
                $at = $p['old_scheduled_for'] ?? $closedAt->copy()->startOfDay()->addHours(9)->format('Y-m-d H:i:s');
                $active = $this->sellerActive($seller);
                $order->update(['status_id' => $st['Reprogramado para hoy'], 'scheduled_for' => $at, 'agent_id' => $active ? $seller : null]);
                $this->logReopen($order, $log, $userId, $active
                    ? "Volvió a «Reprogramado para hoy» con {$this->sellerName($seller)} al reabrir la jornada."
                    : 'Volvió a «Reprogramado para hoy» sin vendedora al reabrir la jornada: ' . $this->whyNoSeller($seller) . ' Se reparte de nuevo.');

                return [$active ? 'restored' : 'unassigned', false];

            case 'closing_released':
                // Sigue en su estado sin vendedora: la recupera
                if (!$old || $status !== $old || $order->agent_id !== null) {
                    return [$this->skipped($order, $log, $userId), false];
                }
                if (!$this->sellerActive($seller)) {
                    $this->logReopen($order, $log, $userId, 'Sigue sin vendedora al reabrir la jornada: ' . $this->whyNoSeller($seller) . ' Se reparte el día programado.');

                    return ['unassigned', false];
                }
                $order->update(['agent_id' => $seller]);
                $this->logReopen($order, $log, $userId, "Volvió a tener a {$this->sellerName($seller)} al reabrir la jornada (sigue en «{$this->statusName($old)}»).");

                return ['restored', false];

            case 'closing_cancelled':
                // La recomendada (c): sigue «Cancelado» y la última cancelación es la de este cierre: deja de estar cancelado,
                // vuelve a su estado con su vendedora (el cierre se la dejó) y con la marca, y su motivo «sistema» se anula
                $cancel = DB::table('order_cancellations')->where('order_id', $order->id)->orderByDesc('id')->first(['id', 'source', 'status', 'created_at']);
                if ($status !== (int) $st['Cancelado'] || !$old || !$cancel || $cancel->source !== 'system' || $cancel->status !== 'approved'
                    || Carbon::parse($cancel->created_at)->lt($closedAt)
                    || \App\Services\Payments\UndeliveredRefunds::blocksReopen($order->loadMissing('status'), true)) { // ya se le devolvió el dinero
                    return [$this->skipped($order, $log, $userId), true];
                }
                $current = $order->agent_id ? (int) $order->agent_id : null;
                $active = $this->sellerActive($current);
                $order->update($active
                    ? ['status_id' => $old, 'cancelled_at' => null]
                    : ['status_id' => $st['Nuevo'], 'agent_id' => null, 'cancelled_at' => null]);
                $mark(OrderStateRules::closingKeeps($order) ? 0 : 1); // .286: el que ya pagó no vuelve con la marca
                DB::table('order_cancellations')->where('id', $cancel->id)->update([
                    'status' => 'rejected', 'reviewed_by' => $userId, 'reviewed_at' => now(), 'response_note' => self::REOPEN_NOTE, 'updated_at' => now(),
                ]);
                $this->logReopen($order, $log, $userId, $active
                    ? "Volvió a «{$this->statusName($old)}» con {$this->sellerName($current)} al reabrir la jornada: ya no está cancelado."
                    : 'Volvió a «Nuevo» sin vendedora al reabrir la jornada (ya no está cancelado): ' . $this->whyNoSeller($current) . ' Se reparte de nuevo.');

                return [$active ? 'restored' : 'unassigned', true];
        }

        return ['skipped', false];
    }

    /** @var array<int, bool> */
    private array $activeSellers = [];

    private function sellerActive(?int $agentId): bool
    {
        if (!$agentId) {
            return false;
        }

        return $this->activeSellers[$agentId] ??= User::whereKey($agentId)->whereNull('deactivated_at')->exists();
    }

    private function sellerName(int $agentId): string
    {
        return $this->sellerNames[$agentId] ??= User::whereKey($agentId)->value('names') ?? "la vendedora #{$agentId}";
    }

    private function whyNoSeller(?int $agentId): string
    {
        return $agentId ? "la cuenta de {$this->sellerName($agentId)} está desactivada." : 'no tenía vendedora.';
    }

    private function logReopen(Order $order, OrderActivityLog $log, ?int $userId, string $text, string $action = 'reopen_restored'): void
    {
        OrderActivityLog::create([
            'order_id'    => $order->id,
            'user_id'     => $userId,
            'action'      => $action,
            'description' => $text,
            'properties'  => ['closing_action' => $log->action, 'closing_log_id' => $log->id],
        ]);
    }

    private function skipped(Order $order, OrderActivityLog $log, ?int $userId): string
    {
        $this->logReopen($order, $log, $userId, "No volvió al reabrir la jornada: alguien lo cambió después del cierre (está en «{$this->statusName((int) $order->status_id)}»).", 'reopen_skipped');

        return 'skipped';
    }

    public function activateDefaultRoster(int $shopId): void
    {
        $shop = Shop::with(['sellers' => function($q) {
            $q->wherePivot('is_default_roster', true);
        }])->find($shopId);

        if (!$shop) return;

        // Las desactivadas no entran (siguen marcadas en la tienda: al reactivarlas vuelven a su roster, paso 6)
        $agents = $shop->sellers->reject(fn ($agent) => $agent->isDeactivated());
        $today = now()->toDateString();

        foreach ($agents as $agent) {
            DailyAgentRoster::updateOrCreate(
                [
                    'date'     => $today,
                    'shop_id'  => $shopId,
                    'agent_id' => $agent->id,
                ],
                [
                    'is_active' => true
                ]
            );
        }
        
        Log::info("Activated default roster for Shop {$shopId}: {$agents->count()} agents.");
    }

    /**
     * pedidos-8: los pedidos salen de closingGroups (los mismos que cuenta el aviso de antes de cerrar) y devuelve cuántos
     * movió de cada grupo, para el mensaje del cierre. Si algo falla, el cierre sigue y cuenta lo que alcanzó a mover.
     *
     * @return array{to_new: int, to_cancel: int, to_tomorrow: int, released: int}
     */
    protected function resetOrdersForShop(int $shopId): array
    {
        $done = ['to_new' => 0, 'to_cancel' => 0, 'to_tomorrow' => 0, 'released' => 0];

        // 🔇 Silenciar webhooks de n8n durante este proceso de reseteo nocturno
        \App\Observers\OrderObserver::$muteWebhooks = true;

        try {
            // ─────────────────────────────────────────────────────────
            // 1. STATUS IDs que necesitamos
            // ─────────────────────────────────────────────────────────
            $nuevoId               = Status::where('description', 'Nuevo')->value('id');
            $canceladoId           = Status::where('description', 'Cancelado')->value('id');
            $asignadoId            = Status::where('description', 'Asignado a vendedor')->value('id');
            $reprogramadoHoyId     = Status::where('description', 'Reprogramado para hoy')->value('id');
            $programmadoOtroDiaId  = Status::where('description', 'Programado para otro dia')->value('id');

            if (!$nuevoId || !$canceladoId) {
                Log::error("Shop $shopId: No se encontraron los statuses 'Nuevo' o 'Cancelado'. Abortando resetOrdersForShop.");
                return $done;
            }

            // pedidos-8: los cuatro grupos, leídos antes de mover nada (closingGroups)
            $groups = $this->closingGroups($shopId);

            // ─────────────────────────────────────────────────────────
            // 2. "Asignado a vendedor" y "Llamados" (Lógica de Reset/Cancelación)
            // ─────────────────────────────────────────────────────────
            $resetStatusIds = Status::whereIn('description', self::RESET_AT_CLOSE)->pluck('id');

            if ($resetStatusIds->isNotEmpty()) {
                // .222 (pedidos-1): solo se cancela lo que nunca se confirmó. Lo que ya fue a la agencia y volvió sin
                // resolverse vuelve a "Nuevo" sin la marca, cada vez que pase. .286: y lo que ya pagó por adelantado.
                $toCancel         = $groups['cancel'];
                $toReset          = $groups['reset'];
                $toResetConfirmed = $groups['reset_confirmed'];

                // La cancelada conserva su vendedora: es suya y así cuenta en sus estadísticas
                // (antes quedaba "Sin Asignar" y sin rastro en el historial).
                if ($toCancel->isNotEmpty()) {
                    Order::whereIn('id', $toCancel->pluck('id'))->update([
                        'status_id'    => $canceladoId,
                        'cancelled_at' => now(),
                        'reset_count'  => 0,
                    ]);
                    $why = fn ($o) => "Cancelada automáticamente al cierre de la jornada: era la segunda vez que llegaba al cierre sin resolverse y nunca se confirmó (estaba en '{$this->statusName($o->status_id)}'" . $this->withSeller($o) . ').';
                    $this->logClose($toCancel, $why, 'closing_cancelled', $canceladoId);
                    // El motivo también queda con los de las demás cancelaciones (dueño, 2026-10-29). Si falla, el cierre sigue.
                    try {
                        \App\Services\Orders\Cancellations::recordBySystem($toCancel, fn ($o) => 'Sistema: ' . $why($o));
                    } catch (\Throwable $e) {
                        Log::error("Shop $shopId: no se guardaron los motivos de las cancelaciones del cierre: " . $e->getMessage());
                    }
                    $this->syncStock($toCancel);
                    $done['to_cancel'] = $toCancel->count();
                    Log::info("Shop $shopId: Canceladas {$toCancel->count()} órdenes por reincidencia.");
                }

                if ($toReset->isNotEmpty()) {
                    Order::whereIn('id', $toReset->pluck('id'))->update([
                        'agent_id'    => null,
                        'status_id'   => $nuevoId,
                        'reset_count' => 1,
                    ]);
                    $this->logClose($toReset, fn ($o) => "Volvió a 'Nuevo' sin vendedora al cierre de la jornada: no se resolvió hoy (estaba en '{$this->statusName($o->status_id)}'" . $this->withSeller($o) . '). Mañana se reparte de nuevo; si vuelve a llegar al cierre sin resolverse, se cancela.', 'closing_reset', $nuevoId);
                    $this->syncStock($toReset);
                    $done['to_new'] += $toReset->count();
                    Log::info("Shop $shopId: Reseteadas {$toReset->count()} órdenes a 'Nuevo' (primera vez).");
                }

                if ($toResetConfirmed->isNotEmpty()) {
                    Order::whereIn('id', $toResetConfirmed->pluck('id'))->update([
                        'agent_id'    => null,
                        'status_id'   => $nuevoId,
                        'reset_count' => 0,
                    ]);
                    $this->logClose($toResetConfirmed, fn ($o) => "Volvió a 'Nuevo' sin vendedora al cierre de la jornada: no se resolvió hoy (estaba en '{$this->statusName($o->status_id)}'" . $this->withSeller($o) . '). Mañana se reparte de nuevo. ' . ($o->received_at ? 'Ya se había confirmado una vez' : ($o->prepaid_at ? 'El cliente ya pagó por adelantado' : 'La encomienda tiene los pagos anotados completos')) . ': el cierre no lo cancela.', 'closing_reset', $nuevoId);
                    $this->syncStock($toResetConfirmed);
                    $done['to_new'] += $toResetConfirmed->count();
                    Log::info("Shop $shopId: Reseteadas {$toResetConfirmed->count()} órdenes a 'Nuevo' (ya confirmadas o ya pagadas: no se cancelan).");
                }
            }

            // ─────────────────────────────────────────────────────────
            // 3. "Reprogramado para hoy" → mover a "Programado para otro dia" para mañana
            // ─────────────────────────────────────────────────────────
            if ($reprogramadoHoyId && $programmadoOtroDiaId) {
                $moved = $groups['tomorrow'];
                if ($moved->isNotEmpty()) {
                    $tomorrow = now()->addDay()->startOfDay()->addHours(9); // Fallback a las 9 AM
                    Order::whereIn('id', $moved->pluck('id'))->update([
                        'agent_id'      => null,
                        'status_id'     => $programmadoOtroDiaId,
                        'scheduled_for' => $tomorrow,
                    ]);
                    // pedidos-8: la hora de antes y la de mañana quedan en el historial, para que «Reabrir jornada» la devuelva
                    $this->logClose($moved, fn ($o) => "Pasó a mañana al cierre de la jornada: estaba en 'Reprogramado para hoy'" . $this->withSeller($o) . '. Mañana se reparte de nuevo.', 'closing_rescheduled', $programmadoOtroDiaId,
                        fn ($o) => ['old_scheduled_for' => $o->scheduled_for?->format('Y-m-d H:i:s'), 'new_scheduled_for' => $tomorrow->format('Y-m-d H:i:s')]);
                    // .201: desde el punto cero, "Programado para otro día" no guarda la pieza (OrderStock::sync la suelta)
                    $this->syncStock($moved);
                    $done['to_tomorrow'] = $moved->count();
                }
                Log::info("Shop $shopId: Movidas órdenes 'Reprogramado para hoy' a mañana.");
            }

            // ─────────────────────────────────────────────────────────
            // 4. Estatus que mantienen su estado pero pierden el vendedor
            // ─────────────────────────────────────────────────────────
            $keepIds = Status::whereIn('description', self::RELEASED_AT_CLOSE)->pluck('id');

            if ($keepIds->isNotEmpty()) {
                // Solo las que todavía tenían vendedora: así el historial lo dice una vez, no cada noche
                $released = $groups['release'];
                if ($released->isNotEmpty()) {
                    Order::whereIn('id', $released->pluck('id'))->update(['agent_id' => null]);
                    $this->logClose($released, fn ($o) => 'Quedó sin vendedora al cierre de la jornada' . $this->withSeller($o, 'antes la tenía') . ' hasta el día programado' . ($o->scheduled_for ? ' (' . $o->scheduled_for->format('d/m') . ')' : '') . ': ese día se reparte de nuevo.', 'closing_released', null);
                    $done['released'] = $released->count();
                }
                Log::info("Shop $shopId closed. Cleared agent from 'Programado para otro dia' / 'Reprogramado' orders.");
            }

            Log::info("Shop $shopId: resetOrdersForShop completed successfully.");

        } catch (\Exception $e) {
            Log::error("Error resetting orders on shop close (shop $shopId): " . $e->getMessage() . "\n" . $e->getTraceAsString());
        } finally {
            // 🔊 Reactivar webhooks para el funcionamiento normal
            \App\Observers\OrderObserver::$muteWebhooks = false;
        }

        return $done;
    }

    /**
     * El cierre cambia estados en bloque, sin observers. Una "Programado para más tarde" que todavía guardaba su pieza en
     * la agencia y pasa a "Nuevo" o "Cancelado" la devuelve aquí (OrderStock).
     */
    private function syncStock(\Illuminate\Support\Collection $orders): void
    {
        foreach (Order::whereIn('id', $orders->pluck('id'))->get() as $order) {
            try {
                app(\App\Services\Inventory\OrderStock::class)->sync($order);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    protected function processScheduledOrders(int $shopId): void
    {
        try {
            $scheduledStatus = Status::where('description', 'Programado para otro dia')->first();
            $reprogrammedTodayStatus = Status::firstOrCreate(['description' => 'Reprogramado para hoy']);
            
            if ($scheduledStatus && $reprogrammedTodayStatus) {
                $today = now()->toDateString();
                
                $ordersToUpdate = Order::where('shop_id', $shopId)
                    ->where('status_id', $scheduledStatus->id)
                    ->whereDate('scheduled_for', '<=', $today)
                    ->get();
                    
                $updatedCount = 0;
                foreach ($ordersToUpdate as $order) {
                    // 23/12/2026 (dueño): su agencia no ha firmado el inventario: sigue programado, sin vendedora y sin mensaje, y
                    // queda anotado; pasa cuando firme (WorkingHours::release)
                    if (app(\App\Services\Inventory\InventoryPause::class)->orderStop($order) !== null) {
                        app(\App\Services\Agencies\WorkingHours::class)->holdIfStopped($order);
                        continue;
                    }
                    // Un choque con otra escritura se reintenta; si igual falla, se sigue con las demás
                    try {
                        \App\Support\DbRetry::onConflict(fn () => $order->update([
                            'status_id' => $reprogrammedTodayStatus->id,
                            'agent_id'  => null // Asegurar que no tienen agente para que el backlog los tome
                        ]));
                        $updatedCount++;
                    } catch (\Throwable $e) {
                        Log::error("BusinessService: la orden #{$order->id} no pasó a 'Reprogramado para hoy': " . $e->getMessage());
                    }
                }
                    
                if ($updatedCount > 0) {
                    Log::info("BusinessService: Updated {$updatedCount} orders from 'Programado para otro dia' to 'Reprogramado para hoy' for shop {$shopId}.");
                }
            }
        } catch (\Exception $e) {
            Log::error("BusinessService: Error processing scheduled orders: " . $e->getMessage());
        }
    }

    /** @var array<int, string>|null */
    private ?array $statusNames = null;

    /** @var array<int, string> */
    private array $sellerNames = [];

    private function statusName(?int $statusId): string
    {
        $this->statusNames ??= Status::pluck('description', 'id')->all();

        return $this->statusNames[$statusId] ?? 'sin estado';
    }

    /** " con Gigi", o " (antes la tenía Gigi)", si la orden tenía vendedora. */
    private function withSeller(Order $order, string $prefix = 'con'): string
    {
        if (!$order->agent_id) {
            return '';
        }
        $name = $this->sellerNames[$order->agent_id] ??= \App\Models\User::whereKey($order->agent_id)->value('names') ?? "la vendedora #{$order->agent_id}";

        return $prefix === 'con' ? " con {$name}" : " ({$prefix} {$name})";
    }

    /**
     * Deja en el historial de cada orden lo que le hizo el cierre. Las actualizaciones del cierre son
     * masivas (no pasan por los observers), por eso antes no quedaba ningún rastro.
     */
    private function logClose(\Illuminate\Support\Collection $orders, callable $describe, string $action, ?int $newStatusId, ?callable $extra = null): void
    {
        try {
            $now = now();
            $rows = $orders->map(fn (Order $o) => [
                'order_id'    => $o->id,
                'user_id'     => null,
                'actor_role'  => 'Sistema',
                'action'      => $action,
                'description' => $describe($o),
                // pedidos-8: con lo que necesita «Reabrir jornada» para devolverlo como estaba (old_status, agent_id y, en
                // closing_rescheduled, la hora de antes)
                'properties'  => json_encode(array_filter([
                    'old_status' => $o->status_id,
                    'new_status' => $newStatusId,
                    'agent_id'   => $o->agent_id,
                ] + ($extra ? $extra($o) : []), fn ($v) => $v !== null)),
                'created_at'  => $now,
                'updated_at'  => $now,
            ])->values()->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                \App\Models\OrderActivityLog::insert($chunk);
            }
        } catch (\Throwable $e) {
            Log::error("Cierre: no se pudo escribir el historial ({$action}): " . $e->getMessage());
        }
    }
}

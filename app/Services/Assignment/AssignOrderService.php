<?php
// app/Services/Assignment/AssignOrderService.php
namespace App\Services\Assignment;

use App\Models\DailyAgentRoster;
use App\Models\Order;
use App\Models\OrderAssignmentLog;
use App\Models\Setting;
use App\Models\Status;
use App\Models\BusinessDay;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Constants\OrderStatus;

class AssignOrderService
{
    protected bool $loadBalanced;
    protected WeightedAssigner $weighted;

    public function __construct()
    {
        $this->loadBalanced = Setting::get('assignment_strategy', 'round_robin') === 'load_balanced';
        $this->weighted = app(WeightedAssigner::class);
    }

    /**
     * Elige vendedora con el reparto ponderado por grupos (fase 4), o con el viejo "load balanced"
     * si alguien lo dejó activado en los settings.
     *
     * @return array{0: ?int, 1: string, 2: array}  la elegida (null si todas están llenas), estrategia y detalle.
     */
    protected function pickAgent(Collection $agents, Order $order): array
    {
        if ($this->loadBalanced) {
            return [(new LoadBalancedStrategy())->pickAgentId($agents, $order), 'LoadBalancedStrategy', []];
        }

        [$agentId, $meta] = $this->weighted->pick(WeightedAssigner::poolFor($order->shop_id), $agents);

        return [$agentId, WeightedAssigner::STRATEGY, $meta];
    }

    /**
     * Asigna una orden (si hay roster y dentro de horario).
     * @throws \Throwable
     */
    public function assignOne(Order $order): ?User
    {
        if ($order->agent_id) return $order->agent;

        // si quieres bloquear fuera de jornada:
        if (!$this->isBusinessOpen($order->shop_id)) {
            return null; // fuera de jornada, no auto-asigna
        }

        // Fran (2026-10-17): si su ciudad está apagada o fuera de horario, no pasa a vendedora (WorkingHours)
        if (app(\App\Services\Agencies\WorkingHours::class)->holdIfStopped($order)) {
            return null;
        }

        // 🛑 VALIDACIÓN DE STOCK: No asignar si no hay existencias.
        // Segunda línea de defensa (la primera es el webhook).
        // Cargamos los productos si no están cargados aún.
        if (!$order->relationLoaded('products')) {
            $order->load('products');
        }
        $stockCheck = $order->getStockDetails();
        if ($stockCheck['has_warning']) {
            $sinStockStatus = Status::where('description', OrderStatus::SIN_STOCK)->first();
            $statusId = $sinStockStatus ? $sinStockStatus->id : $order->status_id;

            // 🔥 FIX Fran: Mostrar a la especialista si AL MENOS UN producto tiene stock en algún almacén.
            // Regla: 2 productos, 1 sin stock global y otro con stock → la vendedora debe verla.
            $hasStockAnywhere = false;
            foreach ($order->products as $op) {
                $totalStock = \App\Models\Inventory::where('product_id', $op->product_id)->whereNotIn('warehouse_id', \App\Models\Warehouse::badPlace())->sum('quantity');
                if ($totalStock > 0) {
                    // Al menos un producto tiene algo de stock en cualquier almacén del país
                    $hasStockAnywhere = true;
                    break;
                }
            }

            // 🔧 Sin Stock ahora usa el MISMO roster que las órdenes normales
            // (round robin completo). Ya NO se filtra por especialistas
            // (can_handle_no_stock): cualquier vendedora activa puede recibirla.
            $noStockAgents = collect();
            if ($hasStockAnywhere) {
                $noStockAgents = $this->activeAgentsForDate(now()->toDateString(), $order->shop_id);
            }

            if ($noStockAgents->isNotEmpty()) {
                return DB::transaction(function () use ($order, $noStockAgents, $statusId) {
                    $ord = Order::where('id', '=', $order->id)->lockForUpdate()->first(['*']);
                    if ($ord->agent_id) return $ord->agent;

                    [$agentId, $strategy, $meta] = $this->pickAgent($noStockAgents, $ord);

                    if (!$agentId) {
                        // Nadie con peso en el roster: queda en Sin Stock sin vendedora.
                        if ($ord->status_id !== $statusId) {
                            $ord->update(['status_id' => $statusId]);
                            event(new \App\Events\OrderUpdated($ord));
                        }
                        return null;
                    }

                    $ord->update(['agent_id' => $agentId, 'status_id' => $statusId]);
                    event(new \App\Events\OrderUpdated($ord));

                    \App\Models\OrderAssignmentLog::create([
                        'order_id'    => $ord->id,
                        'agent_id'    => $agentId,
                        'strategy'    => $strategy . '_NoStock',
                        'assigned_by' => null,
                        'meta'        => ['reason' => 'auto_no_stock'] + $meta,
                    ]);

                    return $ord->agent;
                });
            } else {
                if ($sinStockStatus && $order->status_id !== $sinStockStatus->id) {
                    $order->status_id = $sinStockStatus->id;
                    $order->save();
                    event(new \App\Events\OrderUpdated($order));
                    \Illuminate\Support\Facades\Log::warning("AssignOrderService: Orden {$order->number_label} sin stock. No se asigna a ninguna vendedora.");
                }
                return null; // ⛔ No asignar
            }
        }

        $agents = $this->activeAgentsForDate(now()->toDateString(), $order->shop_id);
        if ($agents->isEmpty()) return null;

        return DB::transaction(function () use ($order, $agents) {
            $ord = Order::where('id', '=', $order->id)->lockForUpdate()->first(['*']);
            if ($ord->agent_id) return $ord->agent;

            [$agentId, $strategy, $meta] = $this->pickAgent($agents, $ord);
            if (!$agentId) return null; // nadie con peso en el roster (si todas están llenas, igual se reparte)

            // Buscar status "Asignado a Vendedor"
            $statusAsignado = Status::where('description', OrderStatus::ASIGNADO_VENDEDOR)->first();
            $statusId = $statusAsignado ? $statusAsignado->id : $ord->status_id;

            $ord->update(['agent_id' => $agentId, 'status_id' => $statusId]);

            // 📡 Broadcast for real-time updates
            event(new \App\Events\OrderUpdated($ord));

            \App\Models\OrderAssignmentLog::create([
                'order_id'    => $ord->id,
                'agent_id'    => $agentId,
                'strategy'    => $strategy,
                'assigned_by' => null, // sistema
                'meta'        => ['reason' => 'auto'] + $meta,
            ]);

            // 🔔 Notificar al agente asignado
            try {
                // Importar o usar namespace completo
                $ord->agent->notify(new \App\Notifications\OrderAssignedNotification($ord, "Nueva orden asignada: {$ord->number_label}"));
            } catch (\Exception $e) {
                // Ignorar error de notificación
            }

            return $ord->agent;
        });
    }


    /**
     * Asigna todas las órdenes sin agente en estados asignables.
     * El parámetro $from/$to se mantiene por compatibilidad pero ya NO filtra por fecha:
     * el bug original era que órdenes en "Nuevo" de días anteriores nunca eran encontradas
     * porque su updated_at/created_at estaba fuera del rango.
     */
    public function assignBacklog(\DateTimeInterface $from, \DateTimeInterface $to, ?int $shopId = null): int
    {
        $date = $to->format('Y-m-d');
        
        // Statuses que NUNCA deben ser asignados automáticamente.
        // NOTA: "Sin Stock" ya NO se excluye: queremos que el backlog recoja las
        // órdenes Sin Stock SIN vendedora y, si hay stock en alguna agencia, les
        // asigne una por round robin (quedan en Sin Stock pero asignadas). La lógica
        // interna las deja sin asignar si no hay stock en ningún almacén, y solo
        // procesa las que tienen agent_id nulo (no toca las ya asignadas).
        $excludedStatuses = [
            OrderStatus::ENTREGADO,
            OrderStatus::CANCELADO,
            OrderStatus::RECHAZADO,
            OrderStatus::EN_RUTA,
            OrderStatus::ASIGNAR_A_AGENCIA,
            OrderStatus::POR_APROBAR_UBICACION,
            OrderStatus::POR_APROBAR_RECHAZO,
        ];
        $excludedIds = Status::whereIn('description', $excludedStatuses)->pluck('id');

        // 🔥 FIX: Sin filtro de fecha. Buscamos TODAS las órdenes sin agente
        // en estados asignables, independientemente de cuándo fueron creadas.
        // Esto captura órdenes que llevan días en "Nuevo" sin asignar.
        $query = Order::query()
            ->whereNull('agent_id')
            ->whereNotIn('status_id', $excludedIds);

        // 🛡️ Filtro por Tienda (Aislamiento)
        if ($shopId) {
            $query->where('shop_id', $shopId);
        }

        \Illuminate\Support\Facades\Log::info("AssignBacklog: Buscando órdenes sin agente para shop_id={$shopId}. Rango referencial: {$from->format('Y-m-d H:i')} → {$to->format('Y-m-d H:i')}");

        $ids = $query->get(['*']);

        $assignmentStatus = Status::firstOrCreate(['description' => OrderStatus::ASIGNADO_VENDEDOR]);
        $assignmentStatusId = (int)$assignmentStatus->id;
        
        $novedadStatus = Status::where('description', OrderStatus::NOVEDADES)->first();
        $novedadStatusId = $novedadStatus ? (int)$novedadStatus->id : null;

        $count = 0;
        foreach ($ids as $ordModel) {
            /** @var Order $ordModel */
            // Un choque con otra escritura (un mensaje de WhatsApp o un pedido de Shopify en el mismo
            // segundo) se reintenta; si igual falla, esa orden queda para la próxima pasada y el reparto
            // sigue con las demás, en vez de detenerse a mitad y dejarlas sin vendedora.
            try {
                if (\App\Support\DbRetry::onConflict(fn () => $this->backlogOne($ordModel, $shopId, $date, $assignmentStatusId, $novedadStatusId))) {
                    $count++;
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("AssignBacklog: la orden #{$ordModel->id} no se pudo repartir y sigue sin vendedora: " . $e->getMessage());
            }
        }

        return $count;
    }

    /**
     * Reparte una sola orden como en el reparto de la mañana (la que esperaba que su ciudad volviera a trabajar,
     * WorkingHours::release). Devuelve true si quedó con vendedora.
     */
    public function assignWaiting(Order $order): bool
    {
        $assignmentStatusId = (int) Status::firstOrCreate(['description' => OrderStatus::ASIGNADO_VENDEDOR])->id;
        $novedadStatusId = Status::where('description', OrderStatus::NOVEDADES)->value('id');

        return \App\Support\DbRetry::onConflict(fn () => $this->backlogOne($order, null, now()->toDateString(), $assignmentStatusId, $novedadStatusId ? (int) $novedadStatusId : null));
    }

    /**
     * Reparte una orden del backlog. Devuelve true si quedó con vendedora. Se puede repetir: lee la orden
     * de nuevo con bloqueo antes de escribir.
     */
    protected function backlogOne(Order $ordModel, ?int $shopId, string $date, int $assignmentStatusId, ?int $novedadStatusId): bool
    {
        $assigned = false;
        // 🛑 CHECK STOCK: Only assign if order HAS stock, OR if it has NO stock but there are authorized agents
        $hasStock = $ordModel->hasStock();

        // 🛡️ Ensure we look for agents in the SPECIFIC shop of the order, or forced shopId
        $targetShopId = $shopId ?: $ordModel->shop_id;

        if (!$targetShopId) {
            // If order has no shop and no shopId passed, we can't safely assign from a specific roster.
            // Depending on business logic, skipping is safer than assigning random agents.
            return false;
        }

        // 🛑 CHECK BUSINESS HOURS: Solo asignar si la tienda está abierta en este momento.
        if (!$this->isBusinessOpen($targetShopId)) {
            return false;
        }

        // Fran (2026-10-17): si su ciudad está apagada o fuera de horario, espera sin vendedora (WorkingHours). Las
        // programadas para otro día todavía no se reparten: no se anotan.
        $scheduledLater = in_array($ordModel->status?->description, [OrderStatus::PROGRAMADO_OTRO_DIA, OrderStatus::REPROGRAMADO_HOY], true)
            && $ordModel->scheduled_for && $ordModel->scheduled_for->toDateString() > now()->toDateString();
        if (!$scheduledLater && app(\App\Services\Agencies\WorkingHours::class)->holdIfStopped($ordModel)) {
            return false;
        }

        $agentsForShop = $this->activeAgentsForDate($date, $targetShopId);

        if (!$hasStock) {
            // 🔥 FIX Fran: Al menos UN producto con stock global → asignar a especialista.
            $hasStockAnywhere = false;
            if (!$ordModel->relationLoaded('products')) {
                $ordModel->load('products');
            }
            foreach ($ordModel->products as $op) {
                $totalStock = \App\Models\Inventory::where('product_id', $op->product_id)->whereNotIn('warehouse_id', \App\Models\Warehouse::badPlace())->sum('quantity');
                if ($totalStock > 0) {
                    $hasStockAnywhere = true;
                    break;
                }
            }

            // 🔧 Sin Stock ahora usa el roster completo (round robin normal),
            // no solo las especialistas (can_handle_no_stock).
            if (!$hasStockAnywhere) {
                // Si no hay stock en ningún almacén en el país, NO ASIGNAR A NADIE.
                $agentsForShop = collect(); // Vaciamos para que salte
            }

            // 🔥 FIX: Asegurar que si la orden no se pudo asignar (por falta de stock
            // global o por falta de especialistas activas), se envíe a estado Sin Stock 
            // para que no se quede atrapada en Nuevo y aparezca en el panel correcto.
            if ($agentsForShop->isEmpty()) {
                $sinStockStatus = Status::where('description', OrderStatus::SIN_STOCK)->first();
                if ($sinStockStatus && $ordModel->status_id !== $sinStockStatus->id) {
                    $ordModel->previous_status_id = $ordModel->status_id;
                    $ordModel->status_id = $sinStockStatus->id;
                    $ordModel->save();
                }
            }
        }

        if ($agentsForShop->isEmpty()) return false;

        DB::transaction(function () use ($ordModel, $agentsForShop, &$assigned, $assignmentStatusId, $novedadStatusId, $hasStock) {
            $ord = Order::where('id', '=', $ordModel->id)->lockForUpdate()->first(['*']);
        
            // Safety check: skip if already assigned by someone else
            if ($ord->agent_id && $ord->status_id !== $ordModel->status_id) return;
            // If it was "Sin Stock" but now has an agent, skip
            if ($ord->agent_id && $ordModel->status_id === $assignmentStatusId) return;

            [$agentId, $strategy, $meta] = $this->pickAgent($agentsForShop, $ord);

            // 🛡️ Si no hay a quién darle (todas en su máximo), no cambiamos el status a "Asignado..."
            if (!$agentId) {
                \Illuminate\Support\Facades\Log::info("AssignBacklog: sin vendedora con cupo para la orden #{$ord->id}.");
                return;
            }

            // Lógica de Status Inteligente:
            // Si ya era Novedad, mantenemos Novedad.
            // Si venía de "Programado para otro dia", ahora es "Reprogramado para hoy".
            // De lo contrario, "Asignado a Vendedor".
        
            // 🔥 CLIENT FIX: Preservar status "Programado para otro dia"
            // Para que aparezcan en la columna "Reprogramado para hoy" (que filtra por ese status + fecha hoy),
            // NO debemos cambiarles el status a "Asignado a Vendedor" ni a "Reprogramado para hoy".

            $currentStatusDesc = $ordModel->status ? $ordModel->status->description : '';

            if ($currentStatusDesc === OrderStatus::PROGRAMADO_OTRO_DIA || $currentStatusDesc === OrderStatus::REPROGRAMADO_HOY) {
                // 🛡️ Filtro estricto: Solo asignar si es para hoy o pasado. 
                $scheduledDate = $ordModel->scheduled_for ? $ordModel->scheduled_for->toDateString() : null;
                $today = now()->toDateString();
            
                if ($scheduledDate && $scheduledDate > $today) {
                    return; // Futuro: Permitir que permanezca en el backlog sin agente
                }

                if ($currentStatusDesc === OrderStatus::PROGRAMADO_OTRO_DIA) {
                    $reproToday = Status::where('description', OrderStatus::REPROGRAMADO_HOY)->first();
                    $newStatusId = $reproToday ? $reproToday->id : $ordModel->status_id;
                } else {
                    $newStatusId = $ordModel->status_id;
                }
            } elseif ($novedadStatusId && $ordModel->status_id === $novedadStatusId) {
                $newStatusId = $novedadStatusId;
            } elseif (!$hasStock) {
                $sinStockStatus = Status::where('description', OrderStatus::SIN_STOCK)->first();
                $newStatusId = $sinStockStatus ? $sinStockStatus->id : $ordModel->status_id;
            } else {
                $newStatusId = $assignmentStatusId;
            }
        
            $ord->update(['agent_id' => $agentId, 'status_id' => $newStatusId]);

            // 📡 Broadcast for real-time updates
            event(new \App\Events\OrderUpdated($ord));

            OrderAssignmentLog::create([
                'order_id'    => $ord->id,
                'agent_id'    => $agentId,
                'strategy'    => $strategy,
                'assigned_by' => Auth::id(), // lo dispara la gerente desde la UI
                'meta'        => ['reason' => 'backlog'] + $meta,
            ]);

            // 🤫 SILENCED: No individual notification during mass backlog processing to avoid spam.
            // $agent = \App\Models\User::find($agentId);
            // if ($agent) {
            //     $agent->notify(new \App\Notifications\OrderAssignedNotification($ord, "Se te ha asignado la orden {$ord->number_label}"));
            // }

            $assigned = true;
        });

        return $assigned;
    }

    /** Helpers */

    protected function activeAgentsForDate(string $date, ?int $shopId = null): Collection
    {
        $query = DailyAgentRoster::with('agent')
            ->where('date', $date)
            ->where('is_active', true);

        if ($shopId) {
            $query->where('shop_id', $shopId);
        } else {
            $openShopIds = BusinessDay::where('date', $date)
                ->whereNotNull('open_at')
                ->whereNull('close_at')
                ->pluck('shop_id');
            $query->whereIn('shop_id', $openShopIds);
        }

        $rows = $query->get();

        // Una cuenta desactivada no recibe órdenes aunque quedara en el roster (paso 6). La cuenta «Atención automática» tampoco:
        // solo recibe los pedidos que el cliente confirmó con el botón (Attention\ConfirmByButton)
        return $rows->pluck('agent')->filter(fn ($agent) => $agent && !$agent->isDeactivated() && !\App\Services\Attention\AutoAccount::is($agent->id));
    }

    protected function isWithinWindow($now, string $open, string $close): bool
    {
        // Soporta casos "normales" (09:00–18:00) y "nocturnos" (20:00–06:00)
        $start = $now->copy()->setTimeFromTimeString($open);
        $end   = $now->copy()->setTimeFromTimeString($close);

        // Si cierra al día siguiente (overnight)
        if ($end->lessThanOrEqualTo($start)) {
            // Ventana: [start, 23:59:59] ∪ [00:00, end]
            return $now->greaterThanOrEqualTo($start) || $now->lessThanOrEqualTo($end);
        }

        return $now->betweenIncluded($start, $end);
    }


    public function isBusinessOpen(?int $shopId = null): bool
    {
        $query = BusinessDay::where('date', '=', now()->toDateString())
                            ->whereNotNull('open_at')
                            ->whereNull('close_at');
        if ($shopId) {
            $query->where('shop_id', '=', $shopId);
        }
        
        return $query->exists();
    }
}

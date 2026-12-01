<?php

namespace App\Console\Commands;

use App\Constants\OrderStatus;
use App\Models\BusinessDay;
use App\Models\Order;
use App\Models\Status;
use App\Services\Agencies\WorkingHours;
use App\Services\Assignment\AssignOrderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Cada minuto reparte las órdenes en "Nuevo" sin vendedora de las tiendas abiertas: las que esperaban cupo (todas las
 * vendedoras en su máximo, Fran §22) y, desde la .196 (dueño, 01/12/2026), cualquiera que se quedó sin vendedora (por
 * ejemplo, la que volvió de "Sin Stock" o la que entró sin roster). Las que esperan que su ciudad vuelva a trabajar las
 * reparte WorkingHours::release.
 */
class AssignWaitingOrders extends Command
{
    protected $signature = 'orders:assign-waiting';
    protected $description = 'Reparte las órdenes en "Nuevo" sin vendedora de las tiendas abiertas';

    public function handle(): int
    {
        $openShopIds = BusinessDay::where('date', now()->toDateString())
            ->whereNotNull('open_at')
            ->whereNull('close_at')
            ->pluck('shop_id');
        $nuevoId = Status::where('description', OrderStatus::NUEVO)->value('id');
        if ($openShopIds->isEmpty() || !$nuevoId) {
            return self::SUCCESS;
        }

        $orders = Order::whereNull('agent_id')
            ->where('status_id', $nuevoId)
            ->whereIn('shop_id', $openShopIds)
            ->whereNotIn('id', app(WorkingHours::class)->waitingIds())
            ->where('created_at', '<', now()->subMinute()) // no pisar un alta en curso (tarea 2)
            ->orderBy('id')
            ->limit(200)
            ->get();

        $service = app(AssignOrderService::class);
        $assigned = 0;
        foreach ($orders as $order) {
            try {
                if ($service->assignOne($order)) {
                    $assigned++;
                }
            } catch (\Throwable $e) {
                Log::error('orders:assign-waiting: ' . $e->getMessage(), ['order_id' => $order->id]);
            }
        }

        if ($assigned > 0) {
            Log::info("orders:assign-waiting: {$assigned} órdenes en \"Nuevo\" repartidas.");
        }

        return self::SUCCESS;
    }
}

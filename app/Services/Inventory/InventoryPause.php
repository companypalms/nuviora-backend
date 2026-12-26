<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\City;
use App\Models\Order;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Services\Agencies\AgencyRouter;
use App\Services\Agencies\WorkingHours;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * La ciudad espera a que su agencia firme el inventario completo (dueño, 23/12/2026: «no se les quita hasta que ellos cuenten y firmen. Y no
 * se asigna ningún pedido de esa ciudad a las vendedoras hasta que la agencia valide el inventario. De esta manera no pasa ninguna orden a
 * asignada vendedora ni en ningún estatus que mande ningún mensaje por N8N»; secciones/inventario › regla 119).
 *  - Una agencia espera desde el cierre (23:30) hasta que firma: al principio no tiene conteo todavía (se abre a las 7:00).
 *  - Mientras tanto, los pedidos de su ciudad no reciben vendedora (WorkingHours::orderStop) ni salen a la agencia (blocks), y a n8n no se le
 *    avisa de los estados que le escriben al cliente (HELD): se anotan y se avisan al firmar, si el pedido sigue en ese estado.
 *  - Lo que ya está en la calle se sigue cerrando («Entregado», «Novedades», «Cancelado»): es lo que pasó de verdad.
 *  - Desde el 25/12/2026 firmar no basta: tampoco puede quedar nada de antes del inventario con los motorizados (ReadyToStart, regla 124).
 */
class InventoryPause
{
    /** Los pedidos cuyo aviso a n8n espera la firma. */
    public const SETTING_HELD = 'inventory.pause_webhooks';

    /** Los estados que entran solos o que le prometen algo al cliente. Su aviso a n8n espera. */
    public const HELD = [OrderStatus::NUEVO, OrderStatus::SIN_STOCK, OrderStatus::PROGRAMADO_OTRO_DIA, OrderStatus::REPROGRAMADO_HOY];

    /** Los estados que mandan el pedido a la agencia o a la calle: no se puede pasar mientras cuenta. */
    public const BLOCKED = [OrderStatus::ASIGNAR_A_AGENCIA, OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::EN_RUTA];

    private const WHY = ['sign' => 'todavía no ha firmado su inventario', 'street' => 'todavía tiene pedidos o piezas con los motorizados',
        'ask' => 'todavía no ha dicho si cambió la cantidad de algún producto'];

    /** @return list<int> las agencias que todavía no reciben órdenes. */
    public function agencies(): array
    {
        return array_keys($this->reasons());
    }

    /** @return array<int, 'sign'|'street'|'ask'> cada agencia que espera, y por qué. */
    private function reasons(): array
    {
        if (!once(fn () => Schema::hasTable('stock_counts') && Schema::hasTable('settings'))) {
            return [];
        }
        try {
            $out = app(ReadyToStart::class)->waiting();
        } catch (\Throwable $e) {
            // Un error al mirar los motorizados no puede tumbar la entrada de pedidos: queda la regla de la firma
            report($e);
            $out = array_fill_keys(StockCount::where('kind', InventoryReset::KIND)->whereIn('status', ['open', 'recount'])->whereNotNull('agency_id')->pluck('agency_id')
                ->map(fn ($id) => (int) $id)->all(), 'sign');
        }
        // Entre el cierre de la noche y las 7:00 a. m. el conteo todavía no existe, y la ciudad ya espera
        $plan = InventoryReset::plan();
        if ($plan && now()->gte($plan['close']) && now()->lt($plan['due'])) {
            $state = Setting::get(InventoryReset::STATE);
            if (is_array($state) && ($state['key'] ?? null) === $plan['close']->format('Y-m-d H:i') && !empty($state['closed_at']) && empty($state['opened_at'])) {
                $reset = app(InventoryReset::class);
                foreach (StockCounts::agencyWarehouses() as $w => $agencyId) {
                    if (User::active()->whereKey($agencyId)->exists() && $reset->products((int) $w) !== []) {
                        $out[(int) $agencyId] = 'sign';
                    }
                }
            }
        }

        return $out;
    }

    /** Por qué espera la agencia («todavía no ha firmado su inventario»), o null. */
    public function agencyStop(int $agencyId): ?string
    {
        $why = $this->reasons()[$agencyId] ?? null;

        return $why ? self::WHY[$why] : null;
    }

    public function agencyWaits(int $agencyId): bool
    {
        return $this->agencyStop($agencyId) !== null;
    }

    /** Por qué espera la ciudad, o null. Con varias agencias, espera por cualquiera que no esté en orden. */
    public function cityStop(City $city): ?string
    {
        $waiting = $this->reasons();
        $agency = $waiting === [] ? null : $city->agencies()->wherePivot('is_active', true)->whereIn('users.id', array_keys($waiting))->first();

        return $agency ? "la agencia de {$city->name} " . self::WHY[$waiting[(int) $agency->id]] : null;
    }

    /** Por qué espera el pedido: su agencia, o la de su ciudad, no está en orden. null si puede seguir. */
    public function orderStop(Order $order): ?string
    {
        $waiting = $this->reasons();
        if ($waiting === []) {
            return null;
        }
        if ($order->agency_id && isset($waiting[(int) $order->agency_id])) {
            return 'su agencia ' . self::WHY[$waiting[(int) $order->agency_id]];
        }
        $city = app(AgencyRouter::class)->cityFor($order);

        return $city ? $this->cityStop($city) : null;
    }

    /** El mensaje si el pedido no puede pasar a ese estado mientras su agencia cuenta; null si puede. */
    public function blocks(Order $order, ?string $to): ?string
    {
        $from = $order->status?->description;
        if (!in_array($to, self::BLOCKED, true) || $from === $to) {
            return null;
        }
        // Ya lo tenía el motorizado antes del conteo: que salga es lo que pasó, no un envío nuevo, y sin eso no se puede marcar «Entregado».
        // Una «Novedad Solucionada» sí espera (25/12/2026): su pieza tiene que volver, y si se entregó pasa directo a «Entregado»
        if ($to === OrderStatus::EN_RUTA && $from === OrderStatus::ASIGNADO_A_REPARTIDOR) {
            return null;
        }
        $why = $this->orderStop($order);

        return $why ? 'Todavía no se puede enviar: ' . $why . '. Cuando esté todo en orden, sigue como siempre.' : null;
    }

    /**
     * El horario de la agencia para n8n (check-window). Mientras espera la firma, hoy sale cerrado: los recordatorios que ya venían corriendo
     * esperan al próximo día de trabajo y vuelven a preguntar, así que tampoco le llegan al cliente.
     */
    public function schedule(?Order $order, User $agency): ?array
    {
        $week = WorkingHours::weekSchedule($agency);
        if ($order && $this->orderStop($order) !== null) {
            $week ??= array_fill_keys(range(1, 7), [null, null]);
            $week[now()->dayOfWeekIso] = null;
        }

        return $week;
    }

    /** true si el aviso de este estado a n8n espera la firma (y queda anotado). */
    public function holdWebhook(Order $order): bool
    {
        if (!in_array($order->status?->description, self::HELD, true) || $this->orderStop($order) === null) {
            return false;
        }
        Setting::firstOrCreate(['key' => self::SETTING_HELD], ['value' => '[]']); // la fila existe: dos pedidos a la vez no se pisan
        DB::transaction(function () use ($order) {
            $ids = $this->heldIds(true);
            if (!in_array((int) $order->id, $ids, true)) {
                Setting::set(self::SETTING_HELD, [...$ids, (int) $order->id]);
            }
        });

        return true;
    }

    /** @return list<int> */
    public function heldIds(bool $lock = false): array
    {
        $query = Setting::where('key', self::SETTING_HELD);
        $row = $lock ? $query->lockForUpdate()->first() : $query->first();
        $ids = $row ? json_decode($row->value, true) : [];

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    /**
     * Cada minuto, antes de repartir (agencies:release-waiting): los pedidos anotados cuya agencia ya firmó. Se saca de la lista antes de
     * avisar: nunca se avisa dos veces.
     */
    public function release(): int
    {
        $n = 0;
        foreach ($this->heldIds() as $id) {
            $order = Order::with('status')->find($id);
            if ($order && $this->orderStop($order) !== null) {
                continue;
            }
            DB::transaction(fn () => Setting::set(self::SETTING_HELD, array_values(array_diff($this->heldIds(true), [$id]))));
            if (!$order || !in_array($order->status?->description, self::HELD, true)) {
                continue;
            }
            try {
                app(\App\Services\WebhookService::class)->triggerOrderStatus($order);
                $n++;
            } catch (\Throwable $e) {
                Log::error("InventoryPause: no se avisó a n8n del pedido #{$id} al firmar: " . $e->getMessage());
            }
        }

        return $n;
    }
}

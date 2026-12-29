<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Setting;
use App\Models\Status;
use App\Models\OrderActivityLog;
use App\Models\OrderUpdate;

class Order extends Model
{
    //
    use HasFactory;
 
    protected $casts = [
        'change_payment_details' => 'array',
        'scheduled_for'          => 'datetime',
        'agency_locked'          => 'boolean',
        'receipts_summary'       => 'array', // venta, recibido y excedente por método (documento de Fran, §9)
        'location_lat'           => 'float', // coordenadas de la ubicación del cliente (Módulo 3, §7)
        'location_lng'           => 'float',
        'courier_shipment'       => 'boolean', // envío por agencia de encomiendas (MRW, Tealca, Zoom…), Fran 2026-10-12
        'express_fee'            => 'float', // .164: Delivery Express (lo que pagó por él; null = no)
        'prepaid_at'             => 'datetime', // .168: pagó por adelantado (pago móvil del formulario): no se le cobra
        'courier_guide_at'       => 'datetime', // .173: cuándo se subió la foto de la guía de la encomienda
        'rider_at'               => 'datetime', // .224: cuándo se anotó el motorizado de la agencia (rider_name)
    ];

    /**
     * El Delivery Express no viaja en ningún pedido convertido a datos (listas, tablero, avisos en vivo, n8n, app del repartidor):
     * solo el Admin y el Gerente lo ven, en la ventana del pedido (OrderController::show; regla 16 de la tienda).
     */
    protected $hidden = ['express_fee', 'refund_closed_at', 'refund_closed_by', 'refund_closed_reason']; // «No hay más que devolver»: solo UndeliveredRefunds::summary

    /**
     * .197: lo que una lista de órdenes ya leyó de una vez para esta orden (App\Services\Orders\OrderListData): su stock,
     * si ya se descontó, los WhatsApp sin leer, las tasas. Sin esto, cada dato se lee como siempre.
     */
    public ?array $listData = null;

    /**
     * .224: el motorizado anotado (rider_name, Agencies\AgencyRiders) es de su agencia: si el pedido pasa a otra, se borra
     * (cada agencia ve solo sus nombres). El caso «Por devolver» que se abre por ese mismo cambio guarda el de antes
     * (Inventory\CustodyCases::open lee el valor original).
     */
    protected static function booted(): void
    {
        static::saving(function (Order $order) {
            if ($order->exists && $order->isDirty('agency_id') && $order->getOriginal('agency_id') !== null
                && !$order->isDirty('rider_name') && $order->getAttribute('rider_name') !== null) {
                $order->rider_name = null;
                $order->rider_at = null;
                // S6: también el motorizado de la lista «Mis motorizados» (es de la otra agencia)
                if ($order->getAttribute('agency_rider_id') !== null) {
                    $order->agency_rider_id = null;
                }
            }
        });
    }

    // Relationship methods follow...

    /** Rutas almacén → cliente y su costo esperado (Módulo 3). Solo para administración (§14). */
    public function deliveryRoutes()
    {
        return $this->hasMany(OrderDeliveryRoute::class);
    }

    /** Los cambios de la ubicación del cliente (Módulo 3, §19). */
    public function locationHistory()
    {
        return $this->hasMany(OrderLocationHistory::class);
    }

    public function postponements()
    {
        return $this->hasMany(\App\Models\OrderPostponement::class);
    }
    public function products()
    {
        return $this->hasMany(OrderProduct::class);
    }
    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }
    public function status()
    {
        return $this->belongsTo(Status::class, 'status_id');
    }
    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
    public function updates()
    {
        return $this->hasMany(OrderUpdate::class);
    }
    public function deliveryReviews()
    {
        return $this->hasMany(OrderDeliveryReview::class);
    }
    public function locationReviews()
    {
        return $this->hasMany(OrderLocationReview::class);
    }
    public function rejectionReviews()
    {
        return $this->hasMany(OrderRejectionReview::class);
    }

    public function cancellations()
    {
        return $this->hasMany(OrderCancellation::class);
    }

    public function whatsappMessages()
    {
        return $this->hasMany(WhatsappMessage::class);
    }
    public function deliverer()
    {
        return $this->belongsTo(\App\Models\User::class, 'deliverer_id');
    }

    public function payments()
    {
        return $this->hasMany(OrderPayment::class);
    }

    /** .60: la cuenta de pago móvil a la que le paga el cliente (Services\Payments\PaymentAccounts). */
    public function paymentAccount()
    {
        return $this->belongsTo(CompanyAccount::class, 'payment_account_id');
    }

    public function paymentReceipts()
    {
        return $this->hasMany(PaymentReceipt::class);
    }

    public function city()
    {
        return $this->belongsTo(City::class);
    }

    public function province()
    {
        return $this->belongsTo(Province::class);
    }

    public function agency()
    {
        return $this->belongsTo(User::class, 'agency_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }



    /** El número para textos, con un solo "#": Shopify ya manda el nombre con "#" (#7849) y los manuales no (MAN-26729). */
    public function getNumberLabelAttribute(): string
    {
        return '#' . ltrim((string) $this->name, '#');
    }

    public function getVesPriceAttribute()
    {
        $rate = (float) ($this->listData['rates']['binance'] ?? Setting::get('rate_binance_usd', 0));
        return $this->current_total_price * $rate;
    }

    public function getBcvEquivalenceAttribute()
    {
        $rateBcv = (float) ($this->listData['rates']['bcv'] ?? Setting::get('rate_bcv_usd', 0));
        return $this->current_total_price * $rateBcv;
    }

    protected $fillable = [
        'order_id',
        'order_number',
        'name',
        'current_total_price',
        'currency',
        'processed_at',
        'client_id',
        'status_id',
        'previous_status_id', // 👈 Guarda el status anterior a "Sin Stock" para poder restaurarlo
        'reset_count',         // 👈 La marca «Día anterior»: llegó al cierre sin resolverse y sin haberse confirmado. Si > 0 y sigue sin received_at, el próximo cierre la cancela; se borra al confirmarse (OrderStateRules, .222)
        'cancelled_at',
        'scheduled_for',
        'agent_id',
        'deliverer_id',
        'payment_method',
        'exchange_rate',
        'payment_receipt',
        'reminder_at',
        'shop_id',
        'was_shipped',
        'shipped_at',
        'city_id',
        'province_id',
        'agency_id',
        'agency_locked', // la agencia se eligió a mano: el reparto automático no la cambia
        'delivery_cost',
        'cash_received',
        'change_amount',
        'change_covered_by',
        'change_amount_company',
        'change_amount_agency',
        'change_method_company',
        'change_method_agency',
        'novedad_type',
        'novedad_description',
        'novedad_resolution',
        'change_rate',
        'is_return',
        'is_exchange',
        'parent_order_id',
        'courier_shipment',
        'courier_recipient_name',
        'courier_recipient_id_number',
        'courier_recipient_phone',
        'express_fee',
        'prepaid_at',
        'courier_company',
        'courier_office',
        'courier_from_city_id',  // la ciudad con delivery del cliente de una encomienda que salió de otra (cuenta ahí en los números)
        'courier_guide_photo',
        'courier_guide_at',
        'exchange_reason',      // .249: por qué cambia el cliente (App\Constants\ReturnReasons); solo en una orden de cambio
        'exchange_reason_note', // .249: lo que se escribió con «Otro»
        'rejection_reason',     // panel-y-reportes-12: por qué no lo recibió en la puerta (App\Services\Orders\Rejections)
        'rejection_note',       // panel-y-reportes-12: su nota (obligatoria con «Otro»)
    ];

    /**
     * Relationship to extra details (workaround for ALTER privileges)
     */
    public function changeExtra()
    {
        return $this->hasOne(OrderChangeExtra::class);
    }

    /**
     * Get the parent order (if this is a return)
     */
    public function parentOrder()
    {
        return $this->belongsTo(Order::class, 'parent_order_id');
    }

    /**
     * Get return orders created from this order
     */
    public function returnOrders()
    {
        return $this->hasMany(Order::class, 'parent_order_id');
    }
    
    // Virtual attributes
    protected $appends = ['ves_price', 'bcv_equivalence', 'change_payment_details', 'change_receipt', 'whatsapp_unread_count', 'is_store_open', 'payment_receipt_url', 'change_receipt_url', 'payment_receipt_missing'];

    // 🔒 Enlaces firmados a los comprobantes (las rutas no piden sesión, pero sí esta firma; vencen en 12 h)
    public function getPaymentReceiptUrlAttribute()
    {
        return $this->payment_receipt
            ? \Illuminate\Support\Facades\URL::temporarySignedRoute('receipts.order', now()->addHours(12), ['order' => $this->id])
            : null;
    }

    // Dueño, 28/12/2026: «Falta el comprobante» (dice que está pagado y no hay ninguna foto del pago)
    public function getPaymentReceiptMissingAttribute(): bool
    {
        return \App\Services\Orders\DeliveryCase::receiptMissing($this);
    }

    public function getChangeReceiptUrlAttribute()
    {
        return $this->change_receipt
            ? \Illuminate\Support\Facades\URL::temporarySignedRoute('receipts.change', now()->addHours(12), ['order' => $this->id])
            : null;
    }

    public function getIsStoreOpenAttribute()
    {
        // 1. Intentar con la tienda de la orden
        if ($this->shop) {
            return $this->shop->is_open;
        }

        // 2. Fallback: Buscar la primera tienda con horario configurado
        if (isset($this->listData['default_shop_open'])) {
            return $this->listData['default_shop_open'];
        }
        $defaultShop = \App\Models\Shop::where('auto_schedule_enabled', true)->first();
        return $defaultShop ? $defaultShop->is_open : true;
    }


    public function getChangePaymentDetailsAttribute()
    {
        return $this->changeExtra ? $this->changeExtra->change_payment_details : null;
    }

    public function getChangeReceiptAttribute()
    {
        return $this->changeExtra ? $this->changeExtra->change_receipt : null;
    }

    public function getWhatsappUnreadCountAttribute()
    {
        // CLIENTE (revisión 2 de la S4): la agencia y el repartidor no usan el chat (su pantalla no lo muestra): no les llega
        // cuántos mensajes del cliente hay sin leer. En un pedido rechazado o cancelado delataba que el cliente contestó la
        // pregunta «¿Te lo entregaron?». Solo en lo que piden ellos; el aviso en vivo a todos (OrderUpdated) sigue igual
        if (in_array(auth()->user()?->role?->description, ['Agencia', 'Repartidor'], true)) {
            return 0;
        }
        if (isset($this->listData['unread'])) {
            return $this->listData['unread'];
        }

        return $this->whatsappMessages()
            ->where('is_from_client', true)
            ->where('status', '!=', 'read')
            ->count();
    }

    /**
     * Resuelve el almacén relevante para el chequeo de stock de la orden.
     *
     * Prioridad:
     *   1. Almacén de la agencia asignada (Warehouse.user_id = agency_id)
     *   2. warehouse_id explícito de la orden (asignación directa de almacén)
     *   3. Almacén principal (is_main)
     */
    public function resolveStockWarehouseId(): ?int
    {
        $warehouseId = null;

        if ($this->agency_id) {
            $warehouseId = \App\Models\Warehouse::where('user_id', $this->agency_id)->value('id');
        }

        if (!$warehouseId && $this->warehouse_id) {
            $warehouseId = $this->warehouse_id;
        }

        if (!$warehouseId) {
            $warehouseId = \App\Models\Warehouse::where('is_main', true)->value('id');
        }

        return $warehouseId;
    }

    /** .197: el stock que la lista ya leyó, si la orden sigue con la misma agencia y el mismo almacén (el reparto puede cambiarla). */
    private function listedStock(): ?array
    {
        $listed = $this->listData['stock'] ?? null;

        return ($listed && $listed['for'] === [$this->agency_id, $this->warehouse_id]) ? $listed : null;
    }

    /**
     * Helper to check stock availability for an order
     */
    public function getStockDetails()
    {
        $listed = $this->listedStock();

        // 1. Determine relevant warehouse (agency → warehouse_id → main)
        $warehouseId = $listed ? $listed['warehouse'] : $this->resolveStockWarehouseId();

        if (!$warehouseId) {
            return ['has_warning' => false, 'items' => [], 'lines' => []];
        }

        // 2. Stock útil (sin reservado, defectuoso ni bloqueado) por producto y por variante (tarea 4)
        $check = $listed ? $listed['check'] : app(\App\Services\Inventory\StockCheck::class)->at($this, $warehouseId);

        return [
            'has_warning' => !$check['ok'],
            'items' => array_map(fn ($p) => ['available' => $p['available'], 'has_stock' => $p['has_stock']], $check['products']),
            'lines' => $check['lines'], // por línea de la orden (id de order_products)
        ];
    }

    /**
     * Determina en qué OTROS almacenes activos hay stock ÚTIL suficiente
     * para cumplir TODA la orden (todos sus productos y cantidades).
     *
     * Stock útil = quantity - reserved - defective - blocked  (Inventory::useful_stock)
     *
     * Se usa para mostrarle a la vendedora, cuando una orden está en "Sin Stock",
     * en qué bodegas/agencias sí podría cumplirse, de modo que pueda reasignar la
     * agencia y mover la orden a otro status.
     *
     * @return array<int, array{warehouse_id:int, warehouse_name:string, agency_user_id:?int, agency_name:?string, city_name:?string, items:array}>
     */
    public function getStockAvailabilityElsewhere(): array
    {
        // .197: lo que la lista ya leyó (el almacén de la orden, sus líneas y los almacenes activos)
        $listed = $this->listedStock();

        // Almacén actualmente usado para el chequeo (para excluirlo del resultado).
        // Usamos la MISMA resolución que getStockDetails para mantener coherencia.
        $currentWarehouseId = $listed ? $listed['warehouse'] : $this->resolveStockWarehouseId();

        if ($listed ? !$listed['has_products'] : $this->products->isEmpty()) {
            return [];
        }

        // Almacenes activos candidatos (distintos del actual)
        $warehouses = isset($this->listData['active_warehouses'])
            ? $this->listData['active_warehouses']->when($currentWarehouseId, fn ($c) => $c->where('id', '!=', $currentWarehouseId))->values()
            : \App\Models\Warehouse::where('is_active', true)
                ->when($currentWarehouseId, function ($q) use ($currentWarehouseId) {
                    $q->where('id', '!=', $currentWarehouseId);
                })
                ->get();

        if ($warehouses->isEmpty()) {
            return [];
        }

        // La misma revisión que getStockDetails (por producto y por variante), en todos a la vez
        $checks = app(\App\Services\Inventory\StockCheck::class)->inWarehouses($this, $warehouses->pluck('id')->all(), $listed['lines'] ?? null);

        $result = [];

        foreach ($warehouses as $warehouse) {
            $check = $checks[$warehouse->id];

            // Solo reportamos almacenes que pueden cumplir TODA la orden
            if (!$check['ok']) {
                continue;
            }
            $items = $check['products'];

            // Agencia (usuario) ligada a este almacén y su ciudad principal
            $agencyUser = $warehouse->user_id ? \App\Models\User::find($warehouse->user_id) : null;
            $cityName = $agencyUser
                ? \App\Models\City::where('agency_id', $agencyUser->id)->orderBy('id')->value('name')
                : null;

            $result[] = [
                'warehouse_id'    => $warehouse->id,
                'warehouse_name'  => $warehouse->name,
                'agency_user_id'  => $agencyUser?->id,
                'agency_name'     => $agencyUser?->names,
                'city_name'       => $cityName,
                'items'           => $items,
            ];
        }

        return $result;
    }

    public function hasStock()
    {
        // Si ya se descontó el stock de esta orden, ya no necesitamos validar contra el inventario actual
        if ($this->isStockDeducted()) {
            return true;
        }

        return !$this->getStockDetails()['has_warning'];
    }

    /**
     * Verifica si ya se ha registrado un movimiento de salida de inventario para esta orden.
     * Calcula la diferencia entre salidas e ingresos vinculados a la orden.
     */
    public function isStockDeducted()
    {
        if (isset($this->listData['deducted'])) {
            return $this->listData['deducted'];
        }

        $out =\App\Models\InventoryMovement::where('reference_type', 'Order')
            ->where('reference_id', $this->id)
            ->where('movement_type', 'out')
            ->sum('quantity');

        $in = \App\Models\InventoryMovement::where('reference_type', 'Order')
            ->where('reference_id', $this->id)
            ->where('movement_type', 'in')
            ->sum('quantity');

        return ($out - $in) > 0;
    }

    /**
     * Automatically syncs the order status based on current stock levels.
     * Moves to 'Sin Stock' and deassigns agent if stock is missing.
     * Saves the previous status so it can be restored when stock is recovered.
     */
    public function syncStockStatus()
    {
        $excludedStatuses = [
            'Entregado', 
            'En ruta', 
            'Cancelado', 
            'Rechazado', 
            'Sin Stock', 
            'Novedades', 
            'Novedad Solucionada',
            'Asignar a agencia'
        ];
        
        // Use relation if loaded, otherwise fresh query
        $statusDesc = $this->status ? $this->status->description : Status::find($this->status_id)?->description;
        
        if (in_array($statusDesc, $excludedStatuses)) {
            return false;
        }

        // Ya NO usamos getStockDetails() directamente.
        // hasStock() incluye la validación de isStockDeducted() para no quitarle
        // el estatus a las órdenes que ya hicieron su reserva de bodega.
        if (!$this->hasStock()) {
            // Varias agencias por ciudad (tarea 3c): si otra de la ciudad tiene stock, la orden pasa a esa
            try {
                if (app(\App\Services\Agencies\AgencyRouter::class)->provisional($this)) {
                    return false;
                }
            } catch (\Throwable $e) {
                report($e);
            }
            $sinStockStatus = Status::where('description', '=', 'Sin Stock')->first();
            if ($sinStockStatus && $this->status_id !== $sinStockStatus->id) {
                $oldStatusId = $this->status_id; // 💾 Guardar status anterior

                $this->previous_status_id = $oldStatusId; // 💾 Persistir para restaurar después
                $this->status_id = $sinStockStatus->id;
                // ✅ NO se desasigna agent_id: la vendedora permanece asignada
                $this->save();

                // Log activity
                OrderActivityLog::create([
                    'order_id' => $this->id,
                    'user_id'  => auth()->id() ?? 1,
                    'action'   => 'status_changed',
                    'description' => "Orden movida automáticamente a 'Sin Stock' por falta de existencias (Detectado en sincronización). Vendedora mantiene la asignación.",
                    'properties' => [
                        'old_status_id' => $oldStatusId,
                        'agent_id'      => $this->agent_id,
                        'reason'        => 'stock_shortage_sync'
                    ]
                ]);

                // Order Update note
                OrderUpdate::create([
                    'order_id' => $this->id,
                    'user_id'  => auth()->id() ?? User::whereHas('role', function($q){ $q->where('description', 'Admin'); })->first()?->id ?? 1,
                    'message'  => "🚨 AUTOMÁTICO: La orden pasó a 'Sin Stock' por falta de producto en almacén. La vendedora asignada se mantiene."
                ]);

                // 📡 Broadcast via WebSocket for real-time Kanban update
                $this->load(['status', 'client', 'agent', 'agency', 'deliverer']);
                event(new \App\Events\OrderUpdated($this));

                return true;
            }
        }

        return false;
    }

    public function activityLogs()
    {
        return $this->hasMany(OrderActivityLog::class);
    }

    public function refunds()
    {
        return $this->hasMany(OrderRefund::class);
    }

    public function agencyTrips()
    {
        return $this->hasMany(AgencyTrip::class);
    }
}

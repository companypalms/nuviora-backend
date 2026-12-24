<?php

namespace App\Services\Inventory;

use App\Models\InventoryAuditLog;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\Replenishment\PlanData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Traslados con tránsito (Módulo 5 de Fran, §15, §92, §124, §126, R2).
 * - Al salir, cada línea pasa del origen al almacén virtual "En tránsito": ya no está disponible en el origen y todavía
 *   no está en el destino. El forecast la ve una sola vez, como "en tránsito hacia el destino" (§15, §124).
 * - Al recibir (lo marca el Admin, R2), cada línea entra al destino con las capas exactas que creó su salida, así
 *   conserva su lote, su costo y su fecha de compra (§126).
 * - Al cancelar uno que ya salió, vuelve al origen de la misma forma. Uno que no salió se cancela sin mover nada.
 * - Pendiente y Preparando (§92) son para los traslados que vengan del plan aprobado (entrega 4); el de la pantalla de
 *   traslados sale en el momento (R2: "al registrarlo, la mercancía queda En tránsito").
 * - Si depende de una compra (§58, §92), no puede salir hasta que esa compra se reciba. Revisión del ajuste del dueño 1
 *   (15/12/2026): ni si la compra llegó a otro almacén que el de donde sale (salía con lo de esa compra: se llevaría stock
 *   de antes). Se cancela y, si hace falta, se manda uno desde donde llegó.
 * - .204 (dueño, 05/12/2026): hacia una agencia, lo recibe la agencia contando y firmando (receiveCounted, desde
 *   Inventory\Receipts); el Admin solo lo recibe por ella con un motivo. Al almacén principal y al centro, como siempre.
 */
class InventoryTransfers
{
    /** .235 (inventario-10): un traslado que no salió y no espera nada (o su compra ya llegó o ya no existe) */
    public const WAITS_NOTHING = 'normal';
    /** …que espera una compra por recibir (que todavía cuenta como que va a llegar) */
    public const WAITS_PURCHASE = 'waiting';
    /** …atado a una compra cancelada o con más de 7 días de atraso (PlanData::OVERDUE_DAYS) */
    public const PURCHASE_GONE = 'gone';

    public function __construct(private InventoryService $inventory)
    {
    }

    /**
     * .235 (inventario-10; dueño, 14/12/2026: «los traslados que esperan una compra se cuentan recién cuando la compra
     * llega»): de un traslado que todavía no salió, si espera una compra. Solo lee. Es lo mismo que mira dispatch() para
     * dejarlo salir (la compra existe y no está recibida), más el atraso de PlanData (una compra con más de 7 días de atraso
     * ya no cuenta como que va a llegar). WAITS_NOTHING: sin compra, con la compra recibida o borrada. WAITS_PURCHASE: la
     * compra está por recibir y cuenta. PURCHASE_GONE: cancelada o con más de 7 días de atraso. Lo usan el plan
     * (PlanData::build y PlanApproval::free) y, después, el aviso de los traslados olvidados (.249).
     */
    public static function purchaseWait(?int $purchaseId, ?string $purchaseStatus, ?string $expectedAt, ?string $today = null): string
    {
        if (!$purchaseId || $purchaseStatus === null || $purchaseStatus === InventoryPurchase::RECEIVED) {
            return self::WAITS_NOTHING;
        }
        $today ??= today()->toDateString();
        $lateLimit = date('Y-m-d', strtotime("{$today} -" . \App\Services\Replenishment\PlanData::OVERDUE_DAYS . ' days'));
        if ($purchaseStatus === InventoryPurchase::CANCELLED || ($expectedAt !== null && substr($expectedAt, 0, 10) < $lateLimit)) {
            return self::PURCHASE_GONE;
        }

        return self::WAITS_PURCHASE;
    }

    /** .235: purchaseWait de un traslado, con su compra leída de la base en este momento. */
    public static function waitOf(InventoryTransfer $transfer, ?string $today = null): string
    {
        $purchase = $transfer->purchase_id ? DB::table('inventory_purchases')->where('id', $transfer->purchase_id)->first(['status', 'expected_at']) : null;

        return self::purchaseWait($transfer->purchase_id ? (int) $transfer->purchase_id : null, $purchase?->status, $purchase?->expected_at !== null ? (string) $purchase->expected_at : null, $today);
    }

    /**
     * @param array<int, array{product_id:int, variant_id?:?int, quantity:int}> $lines
     */
    public function create(int $fromWarehouseId, int $toWarehouseId, array $lines, ?string $notes = null, string $status = InventoryTransfer::IN_TRANSIT, ?int $purchaseId = null): InventoryTransfer
    {
        if (!in_array($status, [InventoryTransfer::PENDING, InventoryTransfer::IN_TRANSIT], true)) {
            throw ValidationException::withMessages(['status' => 'Un traslado nace pendiente o en tránsito.']);
        }
        $transit = Warehouse::transitId();
        if ($fromWarehouseId === $toWarehouseId) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'El origen y el destino tienen que ser distintos.']);
        }
        if (in_array($transit, [$fromWarehouseId, $toWarehouseId], true)) {
            throw ValidationException::withMessages(['to_warehouse_id' => '"En tránsito" no es un origen ni un destino: es donde queda lo que va en camino.']);
        }
        if (BadPieces::isPlace($toWarehouseId)) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'A «Piezas malas» solo llega lo que revisa el chofer.']);
        }
        foreach (BadPieces::isPlace($fromWarehouseId) ? [$toWarehouseId] : [$fromWarehouseId, $toWarehouseId] as $id) {
            Warehouse::active()->findOrFail($id);
        }
        $merged = $this->mergeLines($lines);
        if (!$merged) {
            throw ValidationException::withMessages(['lines' => 'El traslado no tiene productos.']);
        }

        return DB::transaction(function () use ($fromWarehouseId, $toWarehouseId, $merged, $notes, $status, $purchaseId) {
            $transfer = InventoryTransfer::create([
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'status' => InventoryTransfer::PENDING,
                'purchase_id' => $purchaseId,
                'notes' => $notes !== null ? mb_substr($notes, 0, 500) : null,
                'created_by' => auth()->id(),
            ]);
            foreach ($merged as $line) {
                $transfer->lines()->create($line);
            }
            InventoryAuditLog::record('transfer_created', 'inventory_transfer', $transfer->id, null, $this->fresh($transfer)->snapshot());

            return $status === InventoryTransfer::IN_TRANSIT ? $this->dispatch($transfer) : $this->fresh($transfer);
        });
    }

    /** Pendiente → Preparando (§92). No mueve stock. */
    public function prepare(InventoryTransfer $transfer): InventoryTransfer
    {
        return DB::transaction(function () use ($transfer) {
            $transfer = $this->locked($transfer, [InventoryTransfer::PENDING], 'Solo se prepara un traslado pendiente.');
            $before = $transfer->snapshot();
            $transfer->update(['status' => InventoryTransfer::PREPARING]);
            InventoryAuditLog::record('transfer_preparing', 'inventory_transfer', $transfer->id, $before, $this->fresh($transfer)->snapshot());

            return $this->fresh($transfer);
        });
    }

    /**
     * Sale del origen: cada línea pasa a "En tránsito" (§15). .298: $signed = lo lleva el chofer: si va a una agencia, ella lo
     * cuenta y lo firma siempre (también con su interruptor apagado): son las tres firmas del viaje.
     */
    public function dispatch(InventoryTransfer $transfer, bool $signed = false): InventoryTransfer
    {
        return DB::transaction(function () use ($transfer, $signed) {
            $transfer = $this->locked($transfer, InventoryTransfer::NOT_DISPATCHED, 'Este traslado ya salió o se canceló.');
            if ($transfer->purchase_id) {
                $purchase = InventoryPurchase::find($transfer->purchase_id);
                if ($purchase && $purchase->status !== InventoryPurchase::RECEIVED) {
                    throw ValidationException::withMessages(['purchase' => 'Requiere recepción de proveedor antes de ejecutar: la compra todavía no llega (§58).']);
                }
                // Revisión del ajuste del dueño 1 (15/12/2026): la compra llegó a otro almacén (§21): este traslado no tiene con qué salir
                if ($purchase && (int) $purchase->warehouse_id !== (int) $transfer->from_warehouse_id) {
                    throw ValidationException::withMessages(['purchase' => "La compra #{$purchase->id} llegó a " . (Warehouse::whereKey($purchase->warehouse_id)->value('name') ?? 'otro almacén')
                        . ', no a ' . ($transfer->fromWarehouse?->name ?? 'este almacén') . ': este traslado salía con ella. Cancélalo y, si hace falta, manda uno desde donde llegó.']);
                }
            }
            $before = $transfer->snapshot();
            $transit = Warehouse::transitId();
            $notes = $this->movementNotes($transfer, 'Sale hacia');
            foreach ($transfer->lines as $line) {
                $movement = $this->inventory->transitMove((int) $line->product_id, (int) $transfer->from_warehouse_id, $transit, (int) $line->quantity,
                    $line->variant_id ? (int) $line->variant_id : null, auth()->id(), $notes,
                    ['reference_type' => InventoryTransfer::REFERENCE, 'reference_id' => $transfer->id]);
                $line->update(['dispatch_movement_id' => $movement->id]);
            }
            $count = Receipts::needsCount((int) $transfer->to_warehouse_id) || ($signed && CustodyCases::agencyOf((int) $transfer->to_warehouse_id) !== null);
            $transfer->update(['status' => InventoryTransfer::IN_TRANSIT, 'dispatched_at' => now(), 'dispatched_by' => auth()->id(),
                'count_required' => $count]);
            InventoryAuditLog::record('transfer_dispatched', 'inventory_transfer', $transfer->id, $before, $this->fresh($transfer)->snapshot());
            if ($count) {
                Receipts::announce((int) $transfer->to_warehouse_id, "Traslado #{$transfer->id}");
            }

            return $this->fresh($transfer);
        });
    }

    /**
     * Llegó: cada línea entra al destino con las capas de su salida (§126). Lo marca el Admin (R2). .204: si va a una
     * agencia, solo con un motivo («Recibir por la agencia»); si no, lo recibe la agencia contando.
     */
    public function receive(InventoryTransfer $transfer, ?string $onBehalfReason = null): InventoryTransfer
    {
        return DB::transaction(function () use ($transfer, $onBehalfReason) {
            $transfer = $this->locked($transfer, [InventoryTransfer::IN_TRANSIT], 'Solo se recibe un traslado que está en tránsito.');
            $reason = trim((string) $onBehalfReason);
            if ($transfer->count_required && $reason === '') {
                throw ValidationException::withMessages(['reason' => 'Este traslado lo recibe la agencia contando. Para recibirlo por ella, escribe el motivo.']);
            }
            $before = $transfer->snapshot();
            $this->fromTransit($transfer, (int) $transfer->to_warehouse_id, 'Recibido en', 'receive_movement_id');
            $transfer->update(['status' => InventoryTransfer::RECEIVED, 'received_at' => now(), 'received_by' => auth()->id(),
                'received_on_behalf_reason' => $transfer->count_required ? mb_substr($reason, 0, 500) : null]);
            InventoryAuditLog::record('transfer_received', 'inventory_transfer', $transfer->id, $before, $this->fresh($transfer)->snapshot(),
                $transfer->count_required ? "Recibido por la agencia: {$reason}" : null);

            return $this->fresh($transfer);
        });
    }

    /**
     * .204: la agencia contó y firmó. Entra todo lo que salió (con sus capas) y se anota lo contado de cada línea; lo que
     * faltó o sobró lo resuelve Inventory\Receipts. $counted: "producto|talla" (0 sin talla) => piezas.
     *
     * @return array{transfer: InventoryTransfer, extra: array<string, int>}
     */
    public function receiveCounted(InventoryTransfer $transfer, array $counted, int $by, ?string $ip): array
    {
        return DB::transaction(function () use ($transfer, $counted, $by, $ip) {
            $transfer = $this->locked($transfer, [InventoryTransfer::IN_TRANSIT], 'Este traslado ya se recibió o se canceló.');
            if (!$transfer->count_required || $transfer->counted_at !== null) {
                throw ValidationException::withMessages(['transfer' => 'Este traslado no espera el conteo de la agencia.']);
            }
            $before = $transfer->snapshot();
            foreach ($transfer->lines as $line) {
                $key = "{$line->product_id}|" . ((int) $line->variant_id);
                $line->update(['counted_quantity' => (int) ($counted[$key] ?? 0)]);
                unset($counted[$key]);
            }
            $extra = array_filter($counted, fn ($n) => (int) $n > 0);
            $this->fromTransit($transfer, (int) $transfer->to_warehouse_id, 'Recibido (contado por la agencia) en', 'receive_movement_id');
            $transfer->update(['status' => InventoryTransfer::RECEIVED, 'received_at' => now(), 'received_by' => $by,
                'counted_at' => now(), 'counted_by' => $by, 'count_ip' => $ip, 'count_extra' => $extra ?: null]);
            InventoryAuditLog::record('transfer_counted', 'inventory_transfer', $transfer->id, $before, $this->fresh($transfer)->snapshot(),
                'Contado y firmado por la agencia');

            return ['transfer' => $this->fresh($transfer), 'extra' => $extra];
        });
    }

    /**
     * .298: el chofer tocó «Me equivoqué» después de «Sí, me las llevo»: la mercancía vuelve al origen y el traslado queda
     * pendiente, con las cantidades del plan. Solo si nadie lo ha contado.
     *
     * @param array<int, array{product_id: int, variant_id: ?int, quantity: int}> $lines lo que decía el plan
     */
    public function bringBack(InventoryTransfer $transfer, array $lines, string $reason): InventoryTransfer
    {
        return DB::transaction(function () use ($transfer, $lines, $reason) {
            $transfer = $this->locked($transfer, [InventoryTransfer::IN_TRANSIT], 'Este traslado ya se recibió o se canceló.');
            if ($transfer->counted_at !== null || $transfer->first_count_at !== null) {
                throw ValidationException::withMessages(['status' => 'La agencia ya lo contó.']);
            }
            $before = $transfer->snapshot();
            $this->fromTransit($transfer, (int) $transfer->from_warehouse_id, 'No salió, vuelve a', 'receive_movement_id');
            foreach ($this->mergeLines($lines) as $line) {
                $transfer->lines()->updateOrCreate(['product_id' => $line['product_id'], 'variant_id' => $line['variant_id']],
                    ['quantity' => $line['quantity'], 'dispatch_movement_id' => null, 'receive_movement_id' => null]);
            }
            $transfer->update(['status' => InventoryTransfer::PENDING, 'dispatched_at' => null, 'dispatched_by' => null, 'count_required' => false]);
            InventoryAuditLog::record('transfer_brought_back', 'inventory_transfer', $transfer->id, $before, $this->fresh($transfer)->snapshot(), $reason);

            return $this->fresh($transfer);
        });
    }

    /** Cancelar: si ya salió, la mercancía vuelve al origen; si no, no se mueve nada. Un traslado recibido no se cancela. */
    public function cancel(InventoryTransfer $transfer, string $reason): InventoryTransfer
    {
        return DB::transaction(function () use ($transfer, $reason) {
            $transfer = $this->locked($transfer, [...InventoryTransfer::NOT_DISPATCHED, InventoryTransfer::IN_TRANSIT],
                'Este traslado ya se recibió o ya estaba cancelado.');
            $before = $transfer->snapshot();
            if ($transfer->status === InventoryTransfer::IN_TRANSIT) {
                $this->fromTransit($transfer, (int) $transfer->from_warehouse_id, 'Cancelado, vuelve a', 'receive_movement_id');
                if (BadPieces::isPlace((int) $transfer->from_warehouse_id)) {
                    app(BadPieces::class)->transferCancelled($transfer);
                }
            }
            $transfer->update(['status' => InventoryTransfer::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => auth()->id(),
                'cancel_reason' => mb_substr($reason, 0, 500)]);
            InventoryAuditLog::record('transfer_cancelled', 'inventory_transfer', $transfer->id, $before, $this->fresh($transfer)->snapshot(), $reason);

            return $this->fresh($transfer);
        });
    }

    /** .249 (inventario-12): un traslado «En tránsito» de más de estos días, sin que nadie lo marque «Recibido», avisa. */
    public const FORGOTTEN_TRANSIT_DAYS = 2;

    /** .249: uno «Pendiente» o «Preparando» de más de estos días (desde que se creó o desde que llegó su compra), avisa. */
    public const FORGOTTEN_PENDING_DAYS = 3;

    /**
     * .249 (inventario-12; dueño, 14/12/2026; secciones/inventario › regla 99): los traslados olvidados, para «Tu día»
     * («N traslados olvidados», con «Resolver aquí»). Solo lee.
     * - «En tránsito» desde hace más de 2 días (48 horas desde que salió), que no cuenta la agencia (esos salen en «Recepciones»).
     * - «Pendiente» o «Preparando» desde hace más de 3 días (72 horas desde que se creó). Si reparte una compra, desde que esa
     *   compra llegó; mientras la compra está por recibir no avisa (purchaseWait, la misma condición que el plan de compras). Si
     *   la compra se canceló o lleva más de 7 días de atraso, avisa como cualquier pendiente, y no puede salir: solo «Cancelar».
     * Lo que se puede hacer con cada uno: en tránsito, «Recibido» (entra al destino). Pendiente hacia una agencia, «Salió»
     * (pregunta 2 del dueño, la recomendada: la agencia lo cuenta al llegar, si tiene encendida la recepción firmada); hacia
     * otro almacén, «Recibido» de una vez (salió y llegó: InventoryTransferController::receive con dispatch_too). Y siempre
     * «Cancelar» con un motivo (si ya salió, vuelve al origen, que tiene que estar encendido). Del más viejo al más nuevo.
     *
     * @return list<array<string, mixed>>
     */
    public function forgotten(): array
    {
        $now = now();
        $rows = InventoryTransfer::with(['lines.product:id,title,showable_name', 'lines.variant:id,title', 'fromWarehouse:id,name,is_active', 'toWarehouse:id,name,is_active'])
            ->where(fn ($q) => $q
                ->where(fn ($t) => $t->where('status', InventoryTransfer::IN_TRANSIT)->where(fn ($c) => $c->whereNull('count_required')->orWhere('count_required', false))
                    ->where('dispatched_at', '<', $now->copy()->subDays(self::FORGOTTEN_TRANSIT_DAYS)))
                ->orWhere(fn ($t) => $t->whereIn('status', InventoryTransfer::NOT_DISPATCHED)
                    ->where('created_at', '<', $now->copy()->subDays(self::FORGOTTEN_PENDING_DAYS))))
            ->orderBy('id')->limit(200)->get();
        $purchases = DB::table('inventory_purchases')->whereIn('id', $rows->pluck('purchase_id')->filter()->unique()->all())
            ->get(['id', 'status', 'expected_at', 'received_at'])->keyBy('id');

        $out = [];
        foreach ($rows as $t) {
            $from = (string) ($t->fromWarehouse?->name ?? "almacén {$t->from_warehouse_id}");
            $to = (string) ($t->toWarehouse?->name ?? "almacén {$t->to_warehouse_id}");
            $fromOn = (bool) ($t->fromWarehouse?->is_active ?? false) || BadPieces::isPlace((int) $t->from_warehouse_id);
            $toOn = (bool) ($t->toWarehouse?->is_active ?? false);
            $transit = $t->status === InventoryTransfer::IN_TRANSIT;
            $purchase = $t->purchase_id ? ($purchases[$t->purchase_id] ?? null) : null;
            $wait = $transit ? self::WAITS_NOTHING : self::purchaseWait($t->purchase_id ? (int) $t->purchase_id : null, $purchase?->status,
                $purchase?->expected_at !== null ? (string) $purchase->expected_at : null, $now->toDateString());
            if ($wait === self::WAITS_PURCHASE) {
                continue; // espera de verdad su compra
            }
            // Desde cuándo: la salida; la llegada de su compra; o la creación
            $since = match (true) {
                $transit => $t->dispatched_at,
                $purchase !== null && $purchase->status === InventoryPurchase::RECEIVED && $purchase->received_at !== null => Carbon::parse($purchase->received_at),
                default => $t->created_at,
            };
            if (!$since || $since->gte($now->copy()->subDays($transit ? self::FORGOTTEN_TRANSIT_DAYS : self::FORGOTTEN_PENDING_DAYS))) {
                continue;
            }
            $toAgency = !$transit && CustodyCases::agencyOf((int) $t->to_warehouse_id) !== null;
            $off = fn (string $name) => "{$name} está apagado: enciéndelo o cancela el traslado.";
            $why = match (true) {
                !$toOn => $off($to),
                $transit => null,
                !$fromOn => $off($from),
                $wait === self::PURCHASE_GONE && $purchase?->status === InventoryPurchase::CANCELLED
                    => "La compra #{$t->purchase_id} se canceló: este traslado ya no puede salir. Cancélalo.",
                $wait === self::PURCHASE_GONE => "La compra #{$t->purchase_id} lleva más de " . PlanData::OVERDUE_DAYS
                    . ' días de atraso: este traslado no puede salir hasta que llegue. Cancélalo si ya no viene.',
                default => null,
            };
            $out[] = [
                'id' => (int) $t->id,
                'status' => $t->status,
                'status_label' => InventoryTransfer::STATUSES[$t->status] ?? $t->status,
                'from' => $from,
                'to' => $to,
                'units' => (int) $t->lines->sum('quantity'),
                'lines' => $t->lines->map(fn ($l) => ($l->product?->showable_name ?: $l->product?->title ?: "Producto {$l->product_id}")
                    . ($l->variant ? " ({$l->variant->title})" : '') . " ×{$l->quantity}")->implode(' · '),
                'since' => $since->format('d/m'),
                'days' => (int) floor($since->diffInHours($now) / 24),
                // «Recibido» (en tránsito, o pendiente hacia un almacén que no es de una agencia: sale y llega de una vez) o
                // «Salió» (pendiente hacia una agencia: ella lo cuenta al llegar)
                'action' => $toAgency ? 'dispatch' : 'receive',
                'can_act' => $why === null,
                'act_why' => $why,
                'counts_on_arrival' => $toAgency && Receipts::needsCount((int) $t->to_warehouse_id),
                'can_cancel' => !$transit || $fromOn,
                'cancel_why' => !$transit || $fromOn ? null : "{$from} está apagado: la mercancía no puede volver ahí. Enciéndelo para cancelar.",
                'purchase_id' => $t->purchase_id ? (int) $t->purchase_id : null,
                '_since' => $since->timestamp,
            ];
        }
        usort($out, fn ($a, $b) => [$a['_since'], $a['id']] <=> [$b['_since'], $b['id']]);

        return array_map(function (array $r) {
            unset($r['_since']);

            return $r;
        }, $out);
    }

    /**
     * Revisión del ajuste del dueño 1 (15/12/2026): bajar las líneas de un traslado que todavía no salió (nunca subirlas), por
     * ejemplo porque su compra llegó con menos piezas (Replenishment\ToGetTransfers::afterReceive). $quantities: id de la
     * línea => piezas nuevas. Una línea en 0 se quita; si no queda ninguna, el traslado se cancela con ese motivo. No mueve
     * stock (todavía no salió). Queda en la auditoría (transfer_lowered).
     *
     * @param array<int, int> $quantities
     */
    public function lower(InventoryTransfer $transfer, array $quantities, string $reason): InventoryTransfer
    {
        return DB::transaction(function () use ($transfer, $quantities, $reason) {
            $transfer = $this->locked($transfer, InventoryTransfer::NOT_DISPATCHED, 'Este traslado ya salió o se canceló.');
            $before = $transfer->snapshot();
            $new = [];
            foreach ($transfer->lines as $line) {
                $new[(int) $line->id] = array_key_exists((int) $line->id, $quantities)
                    ? max(0, min((int) $line->quantity, (int) $quantities[(int) $line->id])) : (int) $line->quantity;
            }
            if (array_sum($new) <= 0) { // no queda nada: se cancela (las líneas quedan como eran, para ver qué iba)
                $transfer->update(['status' => InventoryTransfer::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => auth()->id(),
                    'cancel_reason' => mb_substr($reason, 0, 500)]);
                InventoryAuditLog::record('transfer_cancelled', 'inventory_transfer', $transfer->id, $before, $this->fresh($transfer)->snapshot(), $reason);

                return $this->fresh($transfer);
            }
            foreach ($transfer->lines as $line) {
                if ($new[(int) $line->id] === 0) {
                    $line->delete();
                } elseif ($new[(int) $line->id] < (int) $line->quantity) {
                    $line->update(['quantity' => $new[(int) $line->id]]);
                }
            }
            InventoryAuditLog::record('transfer_lowered', 'inventory_transfer', $transfer->id, $before, $this->fresh($transfer)->snapshot(), $reason);

            return $this->fresh($transfer);
        });
    }

    /**
     * Las líneas de un traslado desde un desglose por variante del diálogo de hoy ({variant_id: cantidad} o por nombre de
     * talla): lo que no se reparte va "sin variante".
     *
     * @return array<int, array{product_id:int, variant_id:?int, quantity:int}>
     */
    public function linesFor(int $productId, int $quantity, $variants): array
    {
        $split = $this->inventory->variantSplit($productId, $variants, $quantity);
        $lines = [];
        foreach ($split as $variantId => $qty) {
            $lines[] = ['product_id' => $productId, 'variant_id' => (int) $variantId, 'quantity' => (int) $qty];
        }
        $rest = $quantity - array_sum($split);
        if ($rest > 0) {
            $lines[] = ['product_id' => $productId, 'variant_id' => null, 'quantity' => $rest];
        }

        return $lines;
    }

    // ---------------------------------------------------------------------------------------------------------------

    /** Saca de "En tránsito" cada línea hacia $warehouseId, con las capas que creó su salida. */
    private function fromTransit(InventoryTransfer $transfer, int $warehouseId, string $verb, string $column): void
    {
        $transit = Warehouse::transitId();
        $notes = $this->movementNotes($transfer, $verb, $warehouseId);
        foreach ($transfer->lines as $line) {
            $movement = $this->inventory->transitMove((int) $line->product_id, $transit, $warehouseId, (int) $line->quantity,
                $line->variant_id ? (int) $line->variant_id : null, auth()->id(), $notes,
                ['reference_type' => InventoryTransfer::REFERENCE, 'reference_id' => $transfer->id,
                    'details' => ['dispatch_movement_id' => $line->dispatch_movement_id, 'transfer_line_id' => $line->id]]);
            $line->update([$column => $movement->id]);
        }
    }

    private function locked(InventoryTransfer $transfer, array $allowed, string $message): InventoryTransfer
    {
        $transfer = InventoryTransfer::lockForUpdate()->findOrFail($transfer->id);
        if (!in_array($transfer->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $transfer->load(['lines.product', 'lines.variant', 'fromWarehouse', 'toWarehouse']);
    }

    private function fresh(InventoryTransfer $transfer): InventoryTransfer
    {
        return $transfer->fresh(['lines.product', 'lines.variant', 'fromWarehouse', 'toWarehouse', 'creator']);
    }

    private function movementNotes(InventoryTransfer $transfer, string $verb, ?int $warehouseId = null): string
    {
        $name = Warehouse::whereKey($warehouseId ?? $transfer->to_warehouse_id)->value('name');
        $text = "Traslado #{$transfer->id}: {$verb} {$name}";

        return $transfer->notes ? "{$text} · {$transfer->notes}" : $text;
    }

    /**
     * Junta las líneas repetidas (mismo producto y variante) y descarta las vacías.
     *
     * @return array<int, array{product_id:int, variant_id:?int, quantity:int}>
     */
    private function mergeLines(array $lines): array
    {
        $merged = [];
        foreach ($lines as $line) {
            $qty = (int) ($line['quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $variantId = !empty($line['variant_id']) ? (int) $line['variant_id'] : null;
            $key = (int) $line['product_id'] . '|' . ($variantId ?? 0);
            $merged[$key] ??= ['product_id' => (int) $line['product_id'], 'variant_id' => $variantId, 'quantity' => 0];
            $merged[$key]['quantity'] += $qty;
        }

        return array_values($merged);
    }
}

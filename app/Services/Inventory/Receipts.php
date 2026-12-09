<?php

namespace App\Services\Inventory;

use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\CustodyReminderNotification;
use App\Services\Finance\InventoryPurchases;
use App\Services\InventoryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * .204 (dueño, 05/12/2026): lo que llega a una agencia se cuenta y se firma. Un traslado o una compra hacia el almacén de
 * una agencia no entra a su stock hasta que la agencia lo cuenta en «Por recibir» (la primera columna de su Kanban), con
 * los campos vacíos, y lo firma ("Conté yo estas piezas": queda quién, cuándo y desde dónde). El dueño puede recibir por
 * ella, solo con un motivo.
 *
 * - Traslado: entra todo lo que salió; lo que faltó queda en revisión en la agencia (no se vende) como faltante, y lo que
 *   sobró no se suma. El dueño decide: faltante → «Apareció», «Se quedó en el origen», «Pérdida», «Descontar a la agencia»
 *   o «Esperar»; sobrante → «Sumar» (salió de más del origen) o «No sumar»; tallas cambiadas → «Corregir tallas».
 * - Compra: si cuadra con la factura, entra sola con su costo y su deuda. Si no, no entra nada hasta que el dueño elige
 *   «Entra lo que contó la agencia» (al mismo precio por pieza) o «Entra lo de la factura» (lo que falta queda como
 *   faltante de la agencia).
 * - Los casos van en custody_cases (con el traslado o la compra en vez del pedido) y se deciden en «Piezas en la calle».
 * - Empieza después del punto cero, como lo por devolver.
 */
class Receipts
{
    /** Lo que no cuadró al recibir. */
    public const KINDS = ['transfer_short', 'transfer_over', 'purchase_short', 'purchase_diff'];

    /** Las decisiones del dueño, por tipo (las de siempre las resuelve CustodyCases::decide). */
    public const DECISIONS = [
        'return' => ['found', 'lost', 'charge', 'wait'],
        'exchange' => ['found', 'lost', 'charge', 'wait'],
        'transfer_short' => ['found', 'origin', 'lost', 'charge', 'wait'],
        'purchase_short' => ['found', 'lost', 'charge', 'wait'],
        'transfer_over' => ['add', 'ignore'],
        'purchase_diff' => ['counted', 'invoice'],
        'count_short' => ['found', 'lost', 'charge', 'wait'], // .205: lo que faltó en un conteo
    ];

    public const LABELS = [
        'origin' => 'Se quedó en el origen',
        'add' => 'Sumar',
        'ignore' => 'No sumar',
        'counted' => 'Entra lo que contó la agencia',
        'invoice' => 'Entra lo de la factura',
    ];

    /** Sin contar después de estas horas, le sale al dueño en «Tu día». */
    public const WAIT_HOURS = 24;

    public function __construct(
        private InventoryTransfers $transfers,
        private InventoryPurchases $purchases,
        private InventoryService $inventory,
        private OrderStock $stock,
        private DefectiveReview $review,
        private CustodyCases $custody,
    ) {
    }

    /** ¿Lo que llega a este almacén lo cuenta una agencia? (.218: solo con el punto cero; el interruptor de «Por devolver» no lo enciende) */
    public static function needsCount(int $warehouseId): bool
    {
        return PuntoCero::done() && CustodyCases::agencyOf($warehouseId) !== null;
    }

    /** El aviso a la agencia: viene mercancía hacia su bodega. */
    public static function announce(int $warehouseId, string $what): void
    {
        $agencyId = CustodyCases::agencyOf($warehouseId);
        if (!$agencyId) {
            return;
        }
        try {
            User::find($agencyId)?->notify(new CustodyReminderNotification('Mercancía en camino',
                "{$what} viene hacia tu bodega. Cuando llegue, cuéntala en «Por recibir» (la primera columna de Órdenes): entra a la venta cuando la firmes."));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ── La agencia ────────────────────────────────────────────────────────────────────────────────────────────────

    /** Lo que viene hacia la agencia y espera su conteo: sin cantidades (los campos van vacíos). */
    public function forAgency(int $agencyId): array
    {
        $warehouses = DB::table('warehouses')->where('user_id', $agencyId)->pluck('id')->all();
        if (!$warehouses) {
            return [];
        }
        $out = [];
        $transfers = InventoryTransfer::with(['lines', 'fromWarehouse'])->where('status', InventoryTransfer::IN_TRANSIT)
            ->where('count_required', true)->whereNull('counted_at')->whereIn('to_warehouse_id', $warehouses)->orderBy('dispatched_at')->get();
        foreach ($transfers as $t) {
            $since = $t->dispatched_at ?? $t->created_at;
            $out[] = ['type' => 'transfer', 'id' => (int) $t->id, 'label' => "Traslado #{$t->id}", 'from' => (string) ($t->fromWarehouse?->name ?? ''),
                'since' => self::near($since), 'since_at' => $since?->format('Y-m-d H:i:s'),
                'products' => $this->toCount($t->lines->map(fn ($l) => [(int) $l->product_id, $l->variant_id ? (int) $l->variant_id : null])->all())];
        }
        $purchases = InventoryPurchase::where('status', InventoryPurchase::PENDING)->where('count_status', 'awaiting')
            ->whereIn('warehouse_id', $warehouses)->orderBy('id')->get();
        foreach ($purchases as $p) {
            $pairs = array_map(fn ($v) => [(int) $p->product_id, $v ?: null], array_keys($this->expected($p)));
            $out[] = ['type' => 'purchase', 'id' => (int) $p->id, 'label' => "Compra #{$p->id}", 'from' => 'Proveedor',
                'since' => self::near($p->updated_at), 'since_at' => $p->updated_at?->format('Y-m-d H:i:s'), 'products' => $this->toCount($pairs)];
        }

        return $out;
    }

    /**
     * La agencia contó y firmó un traslado. $counts: [{product_id, variant_id|null, quantity}].
     *
     * @return array{ok: bool, message: string}
     */
    public function countTransfer(InventoryTransfer $transfer, array $counts, int $by, ?string $ip): array
    {
        $counted = $this->countedMap($counts);
        // .205: lo que estaba en 0 en la agencia ya es cierto (desde ahí todo lo que entra se cuenta y se firma)
        foreach ($transfer->lines()->pluck('product_id')->unique() as $productId) {
            app(StockCounts::class)->verifyEmpty((int) $transfer->to_warehouse_id, (int) $productId);
        }

        return DB::transaction(function () use ($transfer, $counted, $by, $ip) {
            ['transfer' => $t, 'extra' => $extra] = $this->transfers->receiveCounted($transfer, $counted, $by, $ip);
            $to = (int) $t->to_warehouse_id;
            $agencyId = CustodyCases::agencyOf($to);
            $from = (string) ($t->fromWarehouse?->name ?? 'el origen');
            $left = $t->dispatched_at ?? $t->created_at;
            $issues = 0;
            foreach ($t->lines as $line) {
                $sent = (int) $line->quantity;
                $got = (int) $line->counted_quantity;
                $variantId = $line->variant_id ? (int) $line->variant_id : null;
                if ($got < $sent) {
                    $n = $sent - $got;
                    $this->stock->intoReview($to, (int) $line->product_id, $variantId, $n, "Traslado #{$t->id}: la agencia contó {$got} de {$sent}");
                    $this->custody->openReceipt('transfer_short', $to, $agencyId, (int) $line->product_id, $variantId, $n,
                        "Traslado #{$t->id} desde {$from}: la agencia contó {$got} de {$sent}", $left, transferId: (int) $t->id);
                    $issues++;
                } elseif ($got > $sent) {
                    $this->custody->openReceipt('transfer_over', $to, $agencyId, (int) $line->product_id, $variantId, $got - $sent,
                        "Traslado #{$t->id} desde {$from}: la agencia contó {$got} y salieron {$sent}", $left, transferId: (int) $t->id);
                    $issues++;
                }
            }
            foreach ($extra as $key => $n) {
                [$productId, $variantId] = array_map('intval', explode('|', $key));
                $this->custody->openReceipt('transfer_over', $to, $agencyId, $productId, $variantId ?: null, (int) $n,
                    "Traslado #{$t->id} desde {$from}: la agencia contó {$n} que no venían en el traslado", $left, transferId: (int) $t->id);
                $issues++;
            }
            $this->recheck($to, $t->lines->pluck('product_id')->unique()->all());

            return ['ok' => true, 'message' => $issues
                ? 'Recibido y firmado. Lo que no cuadró queda para que el dueño lo revise; lo demás ya está a la venta.'
                : 'Recibido y firmado: ' . $t->units() . ' pieza(s) ya están a la venta.'];
        });
    }

    /**
     * La agencia contó y firmó una compra. Si cuadra con la factura, entra sola; si no, espera la decisión del dueño.
     *
     * @return array{ok: bool, message: string}
     */
    public function countPurchase(InventoryPurchase $purchase, array $counts, int $by, ?string $ip): array
    {
        app(StockCounts::class)->verifyEmpty((int) $purchase->warehouse_id, (int) $purchase->product_id); // .205

        return DB::transaction(function () use ($purchase, $counts, $by, $ip) {
            $p = InventoryPurchase::lockForUpdate()->findOrFail($purchase->id);
            if ($p->status !== InventoryPurchase::PENDING || $p->count_status !== 'awaiting') {
                throw ValidationException::withMessages(['purchase' => 'Esta compra no espera el conteo de la agencia.']);
            }
            $counted = [];
            foreach ($this->countedMap($counts) as $key => $n) {
                [$productId, $variantId] = array_map('intval', explode('|', $key));
                if ($productId === (int) $p->product_id) {
                    $counted[$variantId] = ($counted[$variantId] ?? 0) + $n;
                }
            }
            $expected = $this->expected($p);
            $p->update(['counted_variants' => $counted, 'counted_quantity' => array_sum($counted), 'counted_at' => now(), 'counted_by' => $by, 'count_ip' => $ip]);
            InventoryAuditLog::record('purchase_counted', 'inventory_purchase', $p->id, null, $p->fresh(['supplier', 'product', 'warehouse'])->snapshot(),
                'Contada y firmada por la agencia');

            if ($this->same($expected, $counted)) {
                $this->purchases->receiveCounted($p, (array) $p->receive_payload);
                $p->update(['count_status' => 'counted']);
                $this->recheck((int) $p->warehouse_id, [(int) $p->product_id]);

                return ['ok' => true, 'message' => 'Recibida y firmada: ' . array_sum($counted) . ' pieza(s) ya están a la venta.'];
            }

            $p->update(['count_status' => 'differs']);
            $short = 0;
            $over = 0;
            foreach (array_unique([...array_keys($expected), ...array_keys($counted)]) as $v) {
                $short += max(0, ($expected[$v] ?? 0) - ($counted[$v] ?? 0));
                $over += max(0, ($counted[$v] ?? 0) - ($expected[$v] ?? 0));
            }
            $this->custody->openReceipt('purchase_diff', (int) $p->warehouse_id, CustodyCases::agencyOf((int) $p->warehouse_id), (int) $p->product_id, null,
                $short ?: $over, "Compra #{$p->id}: la factura dice " . array_sum($expected) . ' y la agencia contó ' . array_sum($counted)
                . ' (' . $this->detail($expected, $counted) . ')', $p->created_at, purchaseId: (int) $p->id);

            return ['ok' => true, 'message' => 'Contada y firmada. No cuadra con la factura: queda para que el dueño la revise y, mientras tanto, no entra a la venta.'];
        });
    }

    // ── El dueño ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Las decisiones propias de lo que no cuadró al recibir: «Se quedó en el origen», «Sumar», «No sumar», «Entra lo que
     * contó la agencia» y «Entra lo de la factura». Lo llama CustodyCases::decide, que ya revisó que el caso está abierto.
     *
     * @return array{ok: bool, message: string}
     */
    public function decide(CustodyCase $case, string $decision, int $by, ?string $note = null): array
    {
        try {
            return DB::transaction(function () use ($case, $decision, $by, $note) {
                $n = $case->remaining();
                $text = match ($decision) {
                    'origin' => $this->backToOrigin($case, $n),
                    'add' => $this->addFromOrigin($case, $n),
                    'ignore' => 'El dueño: no se suman (se quedan fuera del sistema).',
                    'counted', 'invoice' => $this->settlePurchase($case, $decision),
                };
                $case->quantity_back += in_array($decision, ['origin', 'add'], true) ? $n : 0;
                $case->status = match ($decision) {
                    'origin' => 'origin',
                    'add' => 'added',
                    'ignore' => 'ignored',
                    default => 'settled',
                };
                $case->decision = $decision;
                $case->decided_at = now();
                $case->decided_by = $by;
                $case->decision_note = $note;
                $this->custody->addEvent($case, 'decided', $text . ($note ? " {$note}" : ''), $by, ['decision' => $decision, 'qty' => $n]);
                $case->save();

                return ['ok' => true, 'message' => self::LABELS[$decision] . ': listo.'];
            });
        } catch (ValidationException $e) {
            return ['ok' => false, 'message' => collect($e->errors())->flatten()->first() ?? 'No se pudo.'];
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * «Corregir tallas»: en un traslado faltó una talla y sobró otra del mismo producto. La que faltó vuelve al origen y la
     * que sobró sale del origen hacia la agencia: los dos almacenes quedan con las tallas de verdad.
     *
     * @return array{ok: bool, message: string}
     */
    public function swap(CustodyCase $short, CustodyCase $over, int $by): array
    {
        if ($short->kind !== 'transfer_short' || $over->kind !== 'transfer_over' || !$short->transfer_id || $short->transfer_id !== $over->transfer_id
            || $short->product_id !== $over->product_id || !in_array($short->status, CustodyCases::OPEN, true) || !in_array($over->status, CustodyCases::OPEN, true)) {
            return ['ok' => false, 'message' => 'Esas dos piezas no son una talla cambiada del mismo traslado.'];
        }
        $n = min($short->remaining(), $over->remaining());
        try {
            DB::transaction(function () use ($short, $over, $n, $by) {
                $this->backToOrigin($short, $n);
                $this->addFromOrigin($over, $n);
                $label = fn (CustodyCase $c) => $c->variant_id ? (string) ProductVariant::whereKey($c->variant_id)->value('title') : 'sin talla';
                foreach ([$short, $over] as $case) {
                    $case->quantity_back += $n;
                    if ($case->remaining() === 0) {
                        $case->status = $case->kind === 'transfer_short' ? 'origin' : 'added';
                        $case->decision = 'swap';
                        $case->decided_at = now();
                        $case->decided_by = $by;
                    }
                    $this->custody->addEvent($case, 'decided', "El dueño: tallas cambiadas ({$n}). Llegó {$label($over)} en vez de {$label($short)}: se corrigieron el origen y la agencia.", $by,
                        ['decision' => $case->kind === 'transfer_short' ? 'origin' : 'add', 'qty' => $n]);
                    $case->save();
                }
            });
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        return ['ok' => true, 'message' => 'Tallas corregidas.'];
    }

    /** El sobrante del mismo traslado y producto, en otra talla, con el que se puede «Corregir tallas». */
    public static function swapPartner(CustodyCase $case): ?CustodyCase
    {
        if ($case->kind !== 'transfer_short' || !$case->transfer_id) {
            return null;
        }

        return CustodyCase::where('transfer_id', $case->transfer_id)->where('kind', 'transfer_over')->where('product_id', $case->product_id)
            ->whereIn('status', CustodyCases::OPEN)->where('id', '<>', $case->id)->orderBy('id')->first();
    }

    /** Para «Tu día»: lo que no cuadró al recibir y lo que lleva más de 24 horas sin contar. */
    public function facts(): array
    {
        $differences = $this->custody->needsOwner()->whereIn('kind', self::KINDS)->map(fn (CustodyCase $c) => $this->custody->present($c))->values()->all();
        $limit = now()->subHours(self::WAIT_HOURS);
        $names = DB::table('warehouses')->pluck('name', 'id');
        $waiting = [];
        foreach (InventoryTransfer::where('status', InventoryTransfer::IN_TRANSIT)->where('count_required', true)->whereNull('counted_at')
            ->where('dispatched_at', '<', $limit)->orderBy('dispatched_at')->get() as $t) {
            $waiting[] = ['label' => "Traslado #{$t->id}", 'warehouse' => (string) ($names[$t->to_warehouse_id] ?? ''), 'since' => self::near($t->dispatched_at)];
        }
        foreach (InventoryPurchase::where('status', InventoryPurchase::PENDING)->where('count_status', 'awaiting')->where('updated_at', '<', $limit)->orderBy('updated_at')->get() as $p) {
            $waiting[] = ['label' => "Compra #{$p->id}", 'warehouse' => (string) ($names[$p->warehouse_id] ?? ''), 'since' => self::near($p->updated_at)];
        }

        return ['differences' => $differences, 'waiting' => $waiting];
    }

    // ── Piezas sueltas ────────────────────────────────────────────────────────────────────────────────────────────

    /** «Se quedó en el origen»: la pieza en revisión de la agencia vuelve a la venta en el almacén de donde salió. */
    private function backToOrigin(CustodyCase $case, int $n): string
    {
        $t = InventoryTransfer::findOrFail($case->transfer_id);
        $variant = $case->variant_id ? ProductVariant::find($case->variant_id) : null;
        $result = $this->review->resolve((int) $case->warehouse_id, (int) $case->product_id, $variant, $n, 'restock',
            "Traslado #{$t->id}: la pieza que faltó se quedó en el origen.");
        if (!$result['ok']) {
            throw ValidationException::withMessages(['case' => $result['message']]);
        }
        $origin = (string) Warehouse::whereKey($t->from_warehouse_id)->value('name');
        $this->between((int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null, (int) $case->warehouse_id, (int) $t->from_warehouse_id, $n, $t,
            "Traslado #{$t->id}: lo que faltó se quedó en el origen, vuelve a {$origin}");
        $this->recheck((int) $t->from_warehouse_id, [(int) $case->product_id]);

        return "El dueño: se quedó en el origen ({$n}), vuelve a la venta en {$origin}.";
    }

    /** «Sumar»: salió de más del origen; pasa del origen a la agencia. */
    private function addFromOrigin(CustodyCase $case, int $n): string
    {
        $t = InventoryTransfer::findOrFail($case->transfer_id);
        $origin = (string) Warehouse::whereKey($t->from_warehouse_id)->value('name');
        try {
            $this->between((int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null, (int) $t->from_warehouse_id, (int) $case->warehouse_id, $n, $t,
                "Traslado #{$t->id}: salió de más del origen y la agencia lo contó");
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['case' => "En el sistema, {$origin} no tiene esas piezas para restarle ({$e->getMessage()}). Elige «No sumar» o corrige primero el origen."]);
        }
        $this->recheck((int) $case->warehouse_id, [(int) $case->product_id]);

        return "El dueño: se suman ({$n}); salieron de más de {$origin} y se le restan.";
    }

    /** «Entra lo que contó la agencia» o «Entra lo de la factura» en una compra que no cuadró. */
    private function settlePurchase(CustodyCase $case, string $decision): string
    {
        $p = InventoryPurchase::lockForUpdate()->findOrFail($case->purchase_id);
        if ($p->status !== InventoryPurchase::PENDING || $p->count_status !== 'differs') {
            throw ValidationException::withMessages(['case' => 'Esa compra ya se resolvió.']);
        }
        $payload = (array) $p->receive_payload;
        $expected = $this->expected($p);
        $counted = array_map('intval', (array) $p->counted_variants);
        $agencyId = CustodyCases::agencyOf((int) $p->warehouse_id);

        if ($decision === 'counted') {
            $total = array_sum($counted);
            if ($total <= 0) {
                $this->purchases->cancel($p, 'La agencia contó 0: no llegó nada.');
                $p->update(['count_status' => 'counted']);

                return 'El dueño: entra lo que contó la agencia (nada): la compra se canceló.';
            }
            $invoice = max(1, array_sum($expected));
            $data = ['quantity' => $total, 'variants' => array_filter($counted, fn ($n, $v) => (int) $v > 0 && $n > 0, ARRAY_FILTER_USE_BOTH),
                'total_amount' => round((float) $payload['total_amount'] * $total / $invoice, 2)] + $payload;
            $this->purchases->receiveCounted($p, $data);
            $p->update(['count_status' => 'counted']);
            $this->recheck((int) $p->warehouse_id, [(int) $p->product_id]);

            return "El dueño: entra lo que contó la agencia ({$total}), al mismo precio por pieza; la deuda queda por lo que llegó.";
        }

        $this->purchases->receiveCounted($p, $payload);
        $p->update(['count_status' => 'counted']);
        $missing = 0;
        foreach ($expected as $v => $qty) {
            $short = $qty - ($counted[$v] ?? 0);
            if ($short > 0) {
                $variantId = (int) $v ?: null;
                $this->stock->intoReview((int) $p->warehouse_id, (int) $p->product_id, $variantId, $short, "Compra #{$p->id}: faltan en la agencia");
                $this->custody->openReceipt('purchase_short', (int) $p->warehouse_id, $agencyId, (int) $p->product_id, $variantId, $short,
                    "Compra #{$p->id}: la factura dice {$qty} y la agencia contó " . ($counted[$v] ?? 0), $p->created_at, purchaseId: (int) $p->id);
                $missing += $short;
            }
        }
        $this->recheck((int) $p->warehouse_id, [(int) $p->product_id]);

        return 'El dueño: entra lo de la factura (' . array_sum($expected) . ')' . ($missing ? "; las {$missing} que faltan quedan como faltante de la agencia." : '.');
    }

    /** De un almacén a otro pasando por "En tránsito", con la referencia del traslado (conserva lotes y costo). */
    private function between(int $productId, ?int $variantId, int $from, int $to, int $n, InventoryTransfer $t, string $notes): void
    {
        $transit = Warehouse::transitId();
        $ref = ['reference_type' => InventoryTransfer::REFERENCE, 'reference_id' => $t->id];
        $out = $this->inventory->transitMove($productId, $from, $transit, $n, $variantId, Auth::id(), $notes, $ref);
        $this->inventory->transitMove($productId, $transit, $to, $n, $variantId, Auth::id(), $notes, $ref + ['details' => ['dispatch_movement_id' => $out->id]]);
    }

    /** Lo que dice la factura por talla (0 = sin talla). */
    private function expected(InventoryPurchase $p): array
    {
        $payload = (array) ($p->receive_payload ?? []);
        $qty = (int) ($payload['quantity'] ?? $p->quantity);
        $split = array_map('intval', $this->inventory->variantSplit((int) $p->product_id, $payload['variants'] ?? null, $qty));
        $rest = $qty - array_sum($split);
        if ($rest > 0) {
            $split[0] = $rest;
        }

        return $split;
    }

    private function same(array $a, array $b): bool
    {
        foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $k) {
            if ((int) ($a[$k] ?? 0) !== (int) ($b[$k] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    /** "S: 9 de 10; M: 11 de 10". */
    private function detail(array $expected, array $counted): string
    {
        $parts = [];
        foreach (array_unique([...array_keys($expected), ...array_keys($counted)]) as $v) {
            if ((int) ($expected[$v] ?? 0) === (int) ($counted[$v] ?? 0)) {
                continue;
            }
            $size = $v ? (string) ProductVariant::whereKey($v)->value('title') : 'sin talla';
            $parts[] = "{$size}: " . ($counted[$v] ?? 0) . ' de ' . ($expected[$v] ?? 0);
        }

        return implode('; ', $parts);
    }

    /** [{product_id, variant_id, quantity}] → "producto|talla" (0 sin talla) => piezas. */
    private function countedMap(array $counts): array
    {
        $map = [];
        foreach ($counts as $c) {
            $qty = (int) ($c['quantity'] ?? 0);
            if ($qty < 0) {
                throw ValidationException::withMessages(['counts' => 'Una cantidad no puede ser negativa.']);
            }
            $key = (int) $c['product_id'] . '|' . (int) ($c['variant_id'] ?? 0);
            $map[$key] = ($map[$key] ?? 0) + $qty;
        }

        return $map;
    }

    /** Los productos a contar, con todas sus tallas (y «Sin talla» si el producto no tiene o si algo viene sin talla). */
    private function toCount(array $pairs): array
    {
        $byProduct = [];
        foreach ($pairs as [$productId, $variantId]) {
            $byProduct[$productId][] = $variantId;
        }
        $out = [];
        foreach ($byProduct as $productId => $variants) {
            $sizes = ProductVariant::where('product_id', $productId)->orderBy('id')->get(['id', 'title']);
            $rows = $sizes->map(fn ($s) => ['variant_id' => (int) $s->id, 'size' => (string) $s->title])->all();
            if ($sizes->isEmpty() || in_array(null, $variants, true)) {
                $rows[] = ['variant_id' => null, 'size' => $sizes->isEmpty() ? null : 'Sin talla'];
            }
            $p = DB::table('products')->where('id', $productId)->first(['title', 'showable_name']);
            $out[] = ['product_id' => (int) $productId, 'product' => trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$productId}"))),
                'sizes' => $rows];
        }

        return $out;
    }

    /** Lo vendible subió: los pedidos de esa agencia que esperaban este producto en "Sin Stock" pueden seguir. */
    private function recheck(int $warehouseId, array $productIds): void
    {
        foreach ($productIds as $productId) {
            try {
                $this->inventory->recheckStock((int) $productId, $warehouseId, false);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private static function near(?Carbon $at): string
    {
        if (!$at) {
            return '';
        }
        $at = $at->copy()->setTimezone(config('app.timezone'));
        $time = $at->format('g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');

        return match (true) {
            $at->isToday() => "hoy {$time}",
            $at->isYesterday() => "ayer {$time}",
            default => $at->format('d/m') . " {$time}",
        };
    }
}

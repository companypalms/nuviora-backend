<?php

namespace App\Services\Finance;

use App\Models\AccountPayable;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FinancialAuditLog;
use App\Models\InventoryAuditLog;
use App\Models\InventoryLot;
use App\Models\InventoryPurchase;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Inventory\Receipts;
use App\Services\InventoryService;
use App\Services\Replenishment\ToGetTransfers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ingreso de inventario con su compra (Módulo 4 de Fran, §9, §16, §17, R6): en el mismo paso entran las unidades al
 * almacén, queda la compra con su costo y nace la deuda con el proveedor. A crédito, la deuda queda abierta con su
 * vencimiento y condiciones (caso 5 del §108). Al contado, la deuda se crea y se paga entera en ese momento, así la caja
 * (entrega 3) tiene una sola fuente para todos los pagos a proveedores.
 * Costo unitario = costo total en USD / cantidad (§9). El libro de lotes crea los lotes con ese costo.
 *
 * Módulo 5 (§16, §90, §91, R3): la compra también puede registrarse al hacerla, "por recibir", con la fecha en que debería
 * llegar. No suma stock ni crea lote, deuda o pago. Al recibirla se ponen la cantidad y el costo reales, y ahí pasa lo de
 * siempre. Lo esperado se guarda aparte para compararlo después (§97).
 *
 * Del proveedor, lo que importa (dueño, 14/12/2026: inventario-19):
 * - «Costos de traerla» (el flete, la aduana o el agente): opcionales al registrar, recibir o corregir una compra, con su moneda,
 *   su tasa en bolívares y la cuenta de la caja de donde se pagaron (obligatoria si hay monto). Se reparten parejo entre las
 *   unidades de la compra (landed_unit_usd) y el libro de lotes los suma a la logística de cada unidad, como un viaje de
 *   traslado: entran en el costo de lo vendido, el C y el BE, y en la merma. No cambian el costo de la compra, la deuda con el
 *   proveedor ni el costo que usa el plan. Dejan un gasto «Costos de traer compras» (marcado con la compra) que sale de la caja y
 *   no suma en los gastos del período (ExpenseLedger); se corrige o se anula solo con «Corregir costo». En una compra que cuenta
 *   una agencia esperan en su factura (receive_payload) y entran cuando la agencia la cuenta o el dueño la recibe por ella,
 *   aunque no los vuelva a mandar (en 0, se quitan).
 * - Para la ficha de cada proveedor (SupplierScore): lo que debería costar en USD el día en que se anota «por recibir»
 *   (expected_total_usd) y el día en que se toca «Recibir» (arrived_at; si después la cuenta una agencia, sigue siendo ese día).
 */
class InventoryPurchases
{
    /**
     * Cuánto costó y cómo se paga: las mismas reglas en Inventario › Ingreso con compra, Compras › Recibir y el asistente
     * (paso 7).
     */
    public const PAYMENT_RULES = [
        'total_amount' => 'required|numeric|min:0.01|max:9999999999',
        'currency' => 'required|in:USD,USDT,VES',
        'rate' => 'nullable|required_if:currency,VES|numeric|min:0.0001',
        'payment_type' => 'required|in:cash,credit',
        'due_date' => 'nullable|required_if:payment_type,credit|date|after_or_equal:today',
        'terms' => 'nullable|string|max:500',
        // .204: a una agencia, el dueño la recibe por ella solo con un motivo (si no, la recibe la agencia contando)
        'on_behalf_reason' => 'nullable|string|min:3|max:500',
        'financial_account_id' => 'nullable|integer|exists:financial_accounts,id',
    ];

    /**
     * Los costos de traer la compra: las mismas reglas al registrarla, al recibirla y al corregir su costo (el asistente no los
     * manda: se agregan después con «Corregir costo»). Las que dependen del monto (moneda, tasa y cuenta) las revisa landed().
     */
    public const LANDED_RULES = [
        'landed_amount' => 'nullable|numeric|min:0|max:9999999999',
        'landed_currency' => 'nullable|in:USD,USDT,VES',
        'landed_rate' => 'nullable|numeric|min:0.0001',
        'landed_account_id' => 'nullable|integer|exists:financial_accounts,id',
        'landed_note' => 'nullable|string|max:255',
    ];

    /** La categoría del gasto de los costos de traer una compra (se crea sola con la primera). */
    public const LANDED_CATEGORY = 'Costos de traer compras';

    public const MESSAGES = [
        'supplier_id.required' => 'Elige el proveedor de la compra.',
        'total_amount.min' => 'El costo total tiene que ser mayor que 0.',
        'rate.required_if' => 'En bolívares, escribe la tasa (bolívares por dólar) de esta compra.',
        'payment_type.required' => 'Elige si la compra es al contado o a crédito.',
        'due_date.required_if' => 'A crédito, elige la fecha de vencimiento.',
        'due_date.after_or_equal' => 'El vencimiento no puede ser anterior a hoy.',
        'landed_amount.min' => 'Los costos de traerla no pueden ser negativos.',
        'landed_amount.numeric' => 'Escribe los costos de traerla con números.',
        'landed_rate.min' => 'En bolívares, escribe la tasa de los costos de traerla.',
        'landed_account_id.exists' => 'Esa cuenta no existe: elige de qué cuenta pagaste los costos de traerla.',
    ];

    /**
     * Ajuste del dueño 1 (15/12/2026): la marca que pone el plan al crear sus compras (PlanApproval). Esas compras no arman los
     * traslados de «Por conseguir» (ToGetTransfers): el plan que se está aprobando ya calcula los suyos.
     */
    public const FROM_PLAN = 'from_plan';

    public function __construct(private InventoryService $inventory, private Payables $payables, private ToGetTransfers $toGet)
    {
    }

    /**
     * Ajuste del dueño 1 (15/12/2026): lo que pasó con los traslados de «Por conseguir» al registrar o recibir la última
     * compra («Se crearon solos 2 traslados…», «bajaron en la misma proporción», o el aviso si llega a otro almacén). Null:
     * no había nada que hacer.
     */
    public function toGetNote(): ?string
    {
        return $this->toGet->lastNote();
    }

    /**
     * Ajuste del dueño 1: después de registrar una compra (en su misma transacción), si su producto estaba «Por conseguir»
     * con traslados «por armar», se crean (ToGetTransfers). $split: lo de cada talla (variant_id => piezas); lo que no tiene
     * talla va con la clave 0.
     */
    private function afterRegister(InventoryPurchase $purchase, array $data, array $split, int $quantity): void
    {
        $this->toGet->forget();
        if ($data[self::FROM_PLAN] ?? false) {
            return;
        }
        $this->toGet->afterPurchase($purchase, self::bySize($split, $quantity));
    }

    /** Lo de cada talla (variant_id => piezas) y lo que no dice su talla con la clave 0. */
    private static function bySize(array $split, int $quantity): array
    {
        $out = [];
        foreach ($split as $variantId => $n) {
            $out[(int) $variantId] = (int) $n;
        }
        $rest = $quantity - array_sum($out);
        if ($rest > 0) {
            $out[0] = ($out[0] ?? 0) + $rest;
        }

        return $out;
    }

    /**
     * Compra que ya llegó: entra al stock, con su lote y su deuda o su pago, en el mismo paso (Módulo 4).
     *
     * @param array{product_id:int, warehouse_id:int, quantity:int, variants?:mixed, notes?:?string, supplier_id:int,
     *              total_amount:float|string, currency:string, rate?:float|string|null, payment_type:string, due_date?:?string,
     *              terms?:?string, financial_account_id?:?int} $data
     */
    public function create(array $data): InventoryPurchase
    {
        // .204: a una agencia entra cuando la agencia la cuenta (o el dueño la recibe por ella, con un motivo)
        if ($this->waitsForCount((int) $data['warehouse_id'], $data)) {
            return $this->awaitCount($data);
        }
        $supplier = $this->activeSupplier((int) $data['supplier_id']);
        $quantity = (int) $data['quantity'];
        $total = round((float) $data['total_amount'], 2);
        $usd = Expense::toUsd($total, $data['currency'], isset($data['rate']) ? (float) $data['rate'] : null);
        $credit = $data['payment_type'] === 'credit';
        $landed = self::landed($data, today()->toDateString(), $quantity);

        return DB::transaction(function () use ($data, $supplier, $quantity, $total, $usd, $credit, $landed) {
            $product = Product::findOrFail($data['product_id']);
            $purchase = InventoryPurchase::create(self::landedColumns($landed) + [
                'supplier_id' => $supplier->id,
                'product_id' => $product->id,
                'warehouse_id' => $data['warehouse_id'],
                'quantity' => $quantity,
                'total_amount' => $total,
                'currency' => $data['currency'],
                'rate' => $usd['rate'],
                'total_usd' => $usd['amount_usd'],
                'unit_cost_usd' => round($usd['amount_usd'] / $quantity, 4),
                'payment_type' => $data['payment_type'],
                'purchased_at' => now(),
                'due_date' => $credit ? ($data['due_date'] ?? null) : null,
                'terms' => $credit ? ($data['terms'] ?? null) : null,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
                'status' => InventoryPurchase::RECEIVED,
                'received_at' => now(),
                'received_on_behalf_reason' => trim((string) ($data['on_behalf_reason'] ?? '')) !== '' ? mb_substr((string) $data['on_behalf_reason'], 0, 500) : null,
            ]);

            $this->stockAndDebt($purchase, $supplier, $product, $data, $total, $usd, $credit);
            if ($landed['usd'] > 0) {
                $this->syncLandedExpense($purchase->fresh(['product']));
            }
            FinancialAuditLog::record('inventory_purchase_created', 'inventory_purchase', $purchase->id, null, $purchase->fresh()->snapshot());
            $this->afterRegister($purchase, $data, $this->inventory->variantSplit((int) $product->id, $data['variants'] ?? null, $quantity), $quantity);

            return $purchase->fresh(['supplier', 'product', 'warehouse']);
        });
    }

    /**
     * Compra por recibir (§16, R3): lo que se pidió, lo que debería costar y cuándo llega. No mueve nada.
     *
     * @param array{product_id:int, warehouse_id:int, quantity:int, variants?:mixed, notes?:?string, supplier_id:int,
     *              total_amount:float|string, currency:string, rate?:float|string|null, expected_at:string} $data
     */
    public function createPending(array $data): InventoryPurchase
    {
        $supplier = $this->activeSupplier((int) $data['supplier_id']);
        $quantity = (int) $data['quantity'];
        $total = round((float) $data['total_amount'], 2);
        $usd = Expense::toUsd($total, $data['currency'], isset($data['rate']) ? (float) $data['rate'] : null);
        $variants = $this->inventory->variantSplit((int) $data['product_id'], $data['variants'] ?? null, $quantity);

        return DB::transaction(function () use ($data, $supplier, $quantity, $total, $usd, $variants) {
            $product = Product::findOrFail($data['product_id']);
            $purchase = InventoryPurchase::create([
                'supplier_id' => $supplier->id,
                'product_id' => $product->id,
                'warehouse_id' => $data['warehouse_id'],
                'quantity' => $quantity,
                'total_amount' => $total,
                'currency' => $data['currency'],
                'rate' => $usd['rate'],
                'total_usd' => $usd['amount_usd'],
                'unit_cost_usd' => round($usd['amount_usd'] / $quantity, 4),
                'payment_type' => null,
                'purchased_at' => now(),
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
                'status' => InventoryPurchase::PENDING,
                'expected_at' => $data['expected_at'],
                'expected_quantity' => $quantity,
                'expected_total_amount' => $total,
                // la ficha del proveedor: lo que debería costar, en dólares del día en que se anota
                'expected_total_usd' => $usd['amount_usd'],
                'expected_variants' => $variants ?: null,
            ]);
            $after = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            FinancialAuditLog::record('inventory_purchase_ordered', 'inventory_purchase', $purchase->id, null, $after);
            InventoryAuditLog::record('purchase_ordered', 'inventory_purchase', $purchase->id, null, $after);
            $this->afterRegister($purchase, $data, $variants, $quantity);

            return $purchase->fresh(['supplier', 'product', 'warehouse']);
        });
    }

    /**
     * Recibir una compra que estaba por recibir (§91, R3): con la cantidad y el costo reales entra al stock, nace el lote
     * FIFO del Módulo 4 y la deuda o el pago, como en una compra normal. Puede llegar a otro almacén (§21).
     *
     * @param array{quantity:int, variants?:mixed, total_amount:float|string, currency:string, rate?:float|string|null,
     *              payment_type:string, due_date?:?string, terms?:?string, financial_account_id?:?int, warehouse_id?:?int,
     *              notes?:?string} $data
     */
    public function receive(InventoryPurchase $purchase, array $data): InventoryPurchase
    {
        $this->toGet->forget(); // ajuste del dueño 1: el texto de los traslados es solo de esta recepción
        // Los costos de traerla que se escribieron al tocar «Recibir» de una compra que cuenta una agencia esperan en su factura.
        // Si quien la recibe ahora no los manda (el dueño por la agencia desde un panel de antes, la API o el asistente), siguen;
        // si los manda (también en 0, para quitarlos), mandan los que llegan
        if (!array_key_exists('landed_amount', $data)) {
            $data += $purchase->waitingLandedData();
        }
        // .204: a una agencia, se guarda la factura y entra cuando la agencia la cuenta
        $warehouseId = (int) ($data['warehouse_id'] ?? 0) ?: (int) $purchase->warehouse_id;
        if ($this->waitsForCount($warehouseId, $data)) {
            self::landed($data, today()->toDateString(), (int) $data['quantity']); // que los costos de traerla estén bien antes de esperar el conteo
            return DB::transaction(function () use ($purchase, $data, $warehouseId) {
                $purchase = InventoryPurchase::lockForUpdate()->findOrFail($purchase->id);
                if (!$purchase->isPending()) {
                    throw ValidationException::withMessages(['purchase' => 'Esta compra ya no está por recibir.']);
                }
                $this->inventory->variantSplit((int) $purchase->product_id, $data['variants'] ?? null, (int) $data['quantity']); // que las tallas sean válidas
                $before = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
                // la ficha del proveedor: llegó hoy (cuando se tocó «Recibir»), aunque la agencia la cuente después. Una que ya va a
                // una agencia que cuenta (se tocó «Recibir» antes, esté esperando el conteo o no haya cuadrado, o se registró al llegar
                // a la agencia) se queda con su día: tocar «Recibir» otra vez no lo mueve ni le da uno a la que no se mide
                $purchase->update(['warehouse_id' => $warehouseId, 'count_required' => true, 'count_status' => 'awaiting',
                    'arrived_at' => $purchase->count_required ? $purchase->arrived_at : now(),
                    'receive_payload' => $this->payload($data + ['warehouse_id' => $warehouseId])]);
                InventoryAuditLog::record('purchase_awaiting_count', 'inventory_purchase', $purchase->id, $before, $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot());
                Receipts::announce($warehouseId, "Compra #{$purchase->id}");

                return $purchase->fresh(['supplier', 'product', 'warehouse']);
            });
        }

        return $this->receiveCounted($purchase, $data);
    }

    /**
     * Recibir de verdad (lo de siempre): con la cantidad y el costo, entra al stock con su lote y nace la deuda o el pago.
     * .204: lo llama receive() fuera de las agencias, y Inventory\Receipts cuando la agencia contó (o el dueño decidió).
     */
    public function receiveCounted(InventoryPurchase $purchase, array $data): InventoryPurchase
    {
        return DB::transaction(function () use ($purchase, $data) {
            $purchase = InventoryPurchase::lockForUpdate()->findOrFail($purchase->id);
            if (!$purchase->isPending()) {
                throw ValidationException::withMessages(['purchase' => 'Esta compra ya no está por recibir.']);
            }
            $before = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            $supplier = $this->activeSupplier((int) $purchase->supplier_id);
            $product = Product::findOrFail($purchase->product_id);
            $quantity = (int) $data['quantity'];
            $total = round((float) $data['total_amount'], 2);
            $usd = Expense::toUsd($total, $data['currency'], isset($data['rate']) ? (float) $data['rate'] : null);
            $credit = $data['payment_type'] === 'credit';
            $warehouseId = (int) ($data['warehouse_id'] ?? 0) ?: (int) $purchase->warehouse_id;
            $landed = self::landed($data, today()->toDateString(), $quantity);

            $purchase->update(self::landedColumns($landed) + [
                // la ficha del proveedor: el día en que se tocó «Recibir» (si la cuenta una agencia, ya quedó al tocarlo; una que se
                // registró al llegar a una agencia no tiene ese día: no se mide)
                'arrived_at' => $purchase->arrived_at ?? ($purchase->count_required ? null : now()),
                'warehouse_id' => $warehouseId,
                'quantity' => $quantity,
                'total_amount' => $total,
                'currency' => $data['currency'],
                'rate' => $usd['rate'],
                'total_usd' => $usd['amount_usd'],
                'unit_cost_usd' => round($usd['amount_usd'] / $quantity, 4),
                'payment_type' => $data['payment_type'],
                'due_date' => $credit ? ($data['due_date'] ?? null) : null,
                'terms' => $credit ? ($data['terms'] ?? null) : null,
                'notes' => $data['notes'] ?? $purchase->notes,
                'status' => InventoryPurchase::RECEIVED,
                'received_at' => now(),
                'received_on_behalf_reason' => isset($data['on_behalf_reason']) ? mb_substr((string) $data['on_behalf_reason'], 0, 500) : $purchase->received_on_behalf_reason,
            ]);

            $this->stockAndDebt($purchase, $supplier, $product, $data + ['warehouse_id' => $warehouseId], $total, $usd, $credit);
            if ($landed['usd'] > 0) {
                $this->syncLandedExpense($purchase->fresh(['product']));
            }
            $after = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            FinancialAuditLog::record('inventory_purchase_received', 'inventory_purchase', $purchase->id, $before, $after);
            InventoryAuditLog::record('purchase_received', 'inventory_purchase', $purchase->id, $before, $after);
            // Revisión del ajuste del dueño 1 (15/12/2026): los traslados de «Por conseguir» que creó esta compra se corrigen con lo
            // que llegó de verdad (menos piezas: bajan en la misma proporción; otro almacén: se cancelan). No cambia ningún monto
            $this->toGet->afterReceive($purchase->fresh(), self::bySize($this->inventory->variantSplit((int) $product->id, $data['variants'] ?? null, $quantity), $quantity));

            return $purchase->fresh(['supplier', 'product', 'warehouse']);
        });
    }

    /** .204: el texto de lo que pasó al registrar o recibir una compra (la que espera a la agencia lo dice). */
    public static function receivedMessage(InventoryPurchase $purchase, string $verb = 'recibida'): string
    {
        if ($purchase->count_status === 'awaiting') {
            return "Compra de {$purchase->product?->title} hacia {$purchase->warehouse?->name}: entra cuando la agencia la cuente y la firme"
                . ' (si cuadra con la factura, entra sola con su costo y su deuda). Hasta entonces queda por recibir.';
        }

        return "Compra {$verb}: {$purchase->quantity} unidades a $" . number_format((float) $purchase->unit_cost_usd, 2, ',', '.') . ' cada una'
            . ((float) $purchase->landed_unit_usd > 0 ? ', más ' . TransferTrips::usd((float) $purchase->landed_unit_usd) . ' de traerla' : '')
            . ($purchase->payment_type === 'credit' ? '. La deuda queda en Finanzas › Proveedores.' : ', pagada al contado.');
    }

    /** .204: ¿va a una agencia y nadie la recibe por ella? */
    private function waitsForCount(int $warehouseId, array $data): bool
    {
        return trim((string) ($data['on_behalf_reason'] ?? '')) === '' && Receipts::needsCount($warehouseId);
    }

    /** .204: una compra que llega a una agencia: queda por recibir con su factura, hasta que la agencia la cuente. */
    private function awaitCount(array $data): InventoryPurchase
    {
        $supplier = $this->activeSupplier((int) $data['supplier_id']);
        $quantity = (int) $data['quantity'];
        $total = round((float) $data['total_amount'], 2);
        $usd = Expense::toUsd($total, $data['currency'], isset($data['rate']) ? (float) $data['rate'] : null);
        $variants = $this->inventory->variantSplit((int) $data['product_id'], $data['variants'] ?? null, $quantity);
        self::landed($data, today()->toDateString(), $quantity); // los costos de traerla entran con ella, cuando la agencia la cuenta

        return DB::transaction(function () use ($data, $supplier, $quantity, $total, $usd, $variants) {
            $product = Product::findOrFail($data['product_id']);
            $purchase = InventoryPurchase::create([
                'supplier_id' => $supplier->id,
                'product_id' => $product->id,
                'warehouse_id' => $data['warehouse_id'],
                'quantity' => $quantity,
                'total_amount' => $total,
                'currency' => $data['currency'],
                'rate' => $usd['rate'],
                'total_usd' => $usd['amount_usd'],
                'unit_cost_usd' => round($usd['amount_usd'] / $quantity, 4),
                'payment_type' => $data['payment_type'] ?? null,
                'purchased_at' => now(),
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
                'status' => InventoryPurchase::PENDING,
                'expected_at' => now()->toDateString(),
                'expected_quantity' => $quantity,
                'expected_total_amount' => $total,
                'expected_variants' => $variants ?: null,
                'count_required' => true,
                'count_status' => 'awaiting',
                'receive_payload' => $this->payload($data),
            ]);
            $after = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            FinancialAuditLog::record('inventory_purchase_ordered', 'inventory_purchase', $purchase->id, null, $after);
            InventoryAuditLog::record('purchase_awaiting_count', 'inventory_purchase', $purchase->id, null, $after);
            Receipts::announce((int) $data['warehouse_id'], "Compra #{$purchase->id}");
            $this->afterRegister($purchase, $data, $variants, $quantity);

            return $purchase->fresh(['supplier', 'product', 'warehouse']);
        });
    }

    /** .204: lo que se guarda de la factura para recibirla cuando la agencia cuente. */
    private function payload(array $data): array
    {
        return array_intersect_key($data, array_flip(['quantity', 'variants', 'total_amount', 'currency', 'rate', 'payment_type', 'due_date',
            'terms', 'financial_account_id', 'warehouse_id', 'notes', 'landed_amount', 'landed_currency', 'landed_rate', 'landed_account_id', 'landed_note']));
    }

    /**
     * 24/12/2026: el proveedor avisó, antes de entregar, que tiene menos (Replenishment\SupplierAnswers): la compra por recibir
     * baja a eso, al mismo costo por unidad. No mueve stock ni dinero. Lo esperado también baja: si entrega lo que dijo,
     * «Cómo cumple» no se lo cuenta como incompleto.
     *
     * @param array<int, int> $variants talla => piezas
     */
    public function lowerPending(InventoryPurchase $purchase, int $quantity, array $variants, string $reason): InventoryPurchase
    {
        return DB::transaction(function () use ($purchase, $quantity, $variants, $reason) {
            $purchase = InventoryPurchase::lockForUpdate()->findOrFail($purchase->id);
            if (!$purchase->isPending() || $quantity < 1 || $quantity >= (int) $purchase->quantity) {
                throw ValidationException::withMessages(['purchase' => 'Solo se baja una compra que todavía está por recibir.']);
            }
            $before = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            $part = $quantity / (int) $purchase->quantity;
            $total = round($purchase->total_amount * $part, 2);
            $usd = round($purchase->total_usd * $part, 2);
            $purchase->update(['quantity' => $quantity, 'total_amount' => $total, 'total_usd' => $usd, 'expected_quantity' => $quantity,
                'expected_total_amount' => $total, 'expected_total_usd' => $usd, 'expected_variants' => $variants ?: null]);
            $after = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            FinancialAuditLog::record('inventory_purchase_lowered', 'inventory_purchase', $purchase->id, $before, $after, $reason);
            InventoryAuditLog::record('purchase_lowered', 'inventory_purchase', $purchase->id, $before, $after, $reason);

            return $purchase->fresh(['supplier', 'product', 'warehouse']);
        });
    }

    /** Cancelar una compra que todavía no llegó (no hay nada que deshacer: no movió stock ni dinero). */
    public function cancel(InventoryPurchase $purchase, string $reason): InventoryPurchase
    {
        return DB::transaction(function () use ($purchase, $reason) {
            $purchase = InventoryPurchase::lockForUpdate()->findOrFail($purchase->id);
            if (!$purchase->isPending()) {
                throw ValidationException::withMessages(['purchase' => 'Solo se cancela una compra que todavía está por recibir.']);
            }
            $before = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            $purchase->update(['status' => InventoryPurchase::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason]);
            $after = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            FinancialAuditLog::record('inventory_purchase_cancelled', 'inventory_purchase', $purchase->id, $before, $after, $reason);
            InventoryAuditLog::record('purchase_cancelled', 'inventory_purchase', $purchase->id, $before, $after, $reason);

            return $purchase->fresh(['supplier', 'product', 'warehouse']);
        });
    }

    private function activeSupplier(int $supplierId): Supplier
    {
        $supplier = Supplier::findOrFail($supplierId);
        if (!$supplier->is_active) {
            throw ValidationException::withMessages(['supplier_id' => "El proveedor {$supplier->name} está inactivo. Actívalo en Finanzas › Proveedores o elige otro."]);
        }

        return $supplier;
    }

    /** Lo de una compra que llega: las unidades al almacén (con su lote) y la deuda, pagada si es al contado. */
    private function stockAndDebt(InventoryPurchase $purchase, Supplier $supplier, Product $product, array $data, float $total, array $usd, bool $credit): void
    {
        $quantity = (int) $purchase->quantity;
        $this->inventory->addStock(
            $product->id,
            (int) $data['warehouse_id'],
            $quantity,
            auth()->id(),
            trim(($data['notes'] ?? '') ?: "Compra a {$supplier->name}"),
            InventoryPurchase::REFERENCE,
            $purchase->id,
            $data['variants'] ?? null
        );

        $payable = AccountPayable::create([
            'payee_type' => AccountPayable::PAYEE_SUPPLIER,
            'supplier_id' => $supplier->id,
            'source_type' => AccountPayable::SOURCE_PURCHASE,
            'source_id' => $purchase->id,
            'description' => "Compra: {$quantity} × " . ($product->showable_name ?: $product->title),
            'currency' => $data['currency'],
            'amount' => $total,
            'rate' => $usd['rate'],
            'amount_usd' => $usd['amount_usd'],
            'issued_at' => today()->toDateString(),
            'due_date' => $credit ? ($data['due_date'] ?? null) : today()->toDateString(),
            'terms' => $credit ? ($data['terms'] ?? null) : null,
            'created_by' => auth()->id(),
        ]);
        if (!$credit) {
            $this->payables->pay($payable, [
                'amount' => $total,
                'currency' => $data['currency'],
                'rate' => $usd['rate'],
                'financial_account_id' => $data['financial_account_id'] ?? null,
                'notes' => 'Pago al contado de la compra',
            ]);
        }
    }

    /**
     * Los costos de traer la compra, revisados: con monto, la moneda, la tasa en bolívares y la cuenta de la caja de donde se
     * pagaron (de esa moneda y abierta ese día) son obligatorias. Se reparten parejo entre las $qty unidades. Sin monto, todo en 0.
     *
     * @return array{amount: float, currency: ?string, rate: ?float, usd: float, unit: float, account_id: ?int, note: ?string}
     */
    public static function landed(array $data, string $date, int $qty): array
    {
        $amount = round((float) ($data['landed_amount'] ?? 0), 2);
        if ($amount <= 0) {
            return ['amount' => 0.0, 'currency' => null, 'rate' => null, 'usd' => 0.0, 'unit' => 0.0, 'account_id' => null, 'note' => null];
        }
        $currency = (string) ($data['landed_currency'] ?? '');
        if (!in_array($currency, ['USD', 'USDT', 'VES'], true)) {
            throw ValidationException::withMessages(['landed_currency' => 'Elige la moneda de los costos de traerla.']);
        }
        $rate = isset($data['landed_rate']) && is_numeric($data['landed_rate']) ? (float) $data['landed_rate'] : null;
        if ($currency === 'VES' && !($rate > 0)) {
            throw ValidationException::withMessages(['landed_rate' => 'En bolívares, escribe la tasa de los costos de traerla.']);
        }
        $account = !empty($data['landed_account_id']) ? (int) $data['landed_account_id'] : null;
        if ($account === null) {
            throw ValidationException::withMessages(['landed_account_id' => 'Elige de qué cuenta pagaste los costos de traerla.']);
        }
        CashLedger::assertAccount($account, $currency, $date, 'landed_account_id');
        $usd = Expense::toUsd($amount, $currency, $rate);
        $note = trim((string) ($data['landed_note'] ?? ''));

        return ['amount' => $amount, 'currency' => $currency, 'rate' => $usd['rate'], 'usd' => $usd['amount_usd'], 'unit' => round($usd['amount_usd'] / max(1, $qty), 4),
            'account_id' => $account, 'note' => $note !== '' ? mb_substr($note, 0, 255) : null];
    }

    /** Las columnas de la compra con los costos de traerla. */
    private static function landedColumns(array $landed): array
    {
        return ['landed_amount' => $landed['amount'], 'landed_currency' => $landed['currency'], 'landed_rate' => $landed['rate'], 'landed_usd' => $landed['usd'],
            'landed_unit_usd' => $landed['unit'], 'landed_account_id' => $landed['account_id'], 'landed_note' => $landed['note']];
    }

    /**
     * El gasto «Costos de traer compras» de la compra: con costos de traerla, creado o puesto al día (el día en que se recibió, de
     * la cuenta que se eligió; marcado con la compra: no suma en los gastos del período y sale de la caja). Sin ellos, se anulan
     * uno por uno con el modelo, para que la caja los devuelva.
     */
    private function syncLandedExpense(InventoryPurchase $purchase, ?string $reason = null): void
    {
        if ((float) $purchase->landed_usd > 0) {
            $category = ExpenseCategory::firstOrCreate(['name' => self::LANDED_CATEGORY]);
            $name = $purchase->product ? ($purchase->product->showable_name ?: $purchase->product->title) : 'producto';
            $expense = Expense::firstOrNew(['inventory_purchase_id' => $purchase->id]);
            $expense->fill([
                'concept' => "Costos de traer la compra #{$purchase->id}: {$purchase->quantity} × {$name}",
                'expense_category_id' => $category->id,
                'amount' => (float) $purchase->landed_amount,
                'currency' => $purchase->landed_currency,
                'rate' => (float) ($purchase->landed_rate ?: 1),
                'amount_usd' => (float) $purchase->landed_usd,
                'expense_date' => ($purchase->received_at ?? now())->toDateString(),
                'financial_account_id' => $purchase->landed_account_id,
                'description' => ($purchase->landed_note ? rtrim($purchase->landed_note, '.') . '. ' : '') . "Se reparte en las {$purchase->quantity} unidades ("
                    . TransferTrips::usd((float) $purchase->landed_unit_usd) . ' cada una): va al costo de lo vendido, no como gasto del período.',
                'voided_at' => null,
                'voided_by' => null,
                'void_reason' => null,
            ]);
            if (!$expense->exists) {
                $expense->created_by = auth()->id();
            }
            $expense->save();

            return;
        }
        foreach (Expense::where('inventory_purchase_id', $purchase->id)->whereNull('voided_at')->get() as $expense) {
            $expense->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => 'Se quitaron los costos de traerla' . ($reason ? ": {$reason}" : '.')]);
        }
    }

    /**
     * Corregir el costo de una compra ya registrada (§83: con motivo y en la auditoría). Las unidades no cambian. Cambian
     * el costo unitario de sus lotes (y con eso el de las órdenes que ya los vendieron) y la deuda: al contado, también
     * el pago con que nació pagada. No se acepta si ya se pagó más que el costo nuevo, ni cambiar la moneda con pagos.
     * También corrige los costos de traerla si llegan (landed_amount; sin la clave, un panel de antes, quedan como estaban):
     * cambian la logística de sus unidades (y de los pedidos que ya las vendieron) y su gasto; en 0, el gasto se anula.
     *
     * @param array{total_amount: float|string, currency: string, rate?: float|string|null, landed_amount?: float|string|null} $data
     */
    public function correct(InventoryPurchase $purchase, array $data, string $reason): InventoryPurchase
    {
        if ($purchase->isPending()) {
            throw ValidationException::withMessages(['purchase' => 'Esta compra todavía está por recibir: el costo real se pone al recibirla.']);
        }
        $landed = array_key_exists('landed_amount', $data)
            ? self::landed($data, ($purchase->received_at ?? now())->toDateString(), max(1, (int) $purchase->quantity)) : null;

        return DB::transaction(function () use ($purchase, $data, $reason, $landed) {
            $before = $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot();
            $total = round((float) $data['total_amount'], 2);
            $usd = Expense::toUsd($total, $data['currency'], isset($data['rate']) ? (float) $data['rate'] : null);
            $payable = AccountPayable::where('source_type', AccountPayable::SOURCE_PURCHASE)->where('source_id', $purchase->id)->lockForUpdate()->first();

            if ($payable) {
                $payments = $payable->payments()->whereNull('voided_at')->get();
                $cashPayment = $purchase->payment_type === 'cash' && $payments->count() === 1 ? $payments->first() : null;
                if ($cashPayment) {
                    // Al contado: el pago con que nació pagada pasa a ser por el costo nuevo
                    $cashPayment->update(['amount' => $total, 'currency' => $data['currency'], 'rate' => $usd['rate'], 'amount_usd' => $usd['amount_usd'],
                        'applied_amount' => $data['currency'] === 'VES' ? $total : $usd['amount_usd']]);
                } else {
                    if ($payments->isNotEmpty() && $data['currency'] !== $payable->currency) {
                        throw ValidationException::withMessages(['currency' => 'Esta compra ya tiene pagos: la moneda no se puede cambiar. Corrige solo el monto.']);
                    }
                    if (round($payable->paid_amount, 2) > $total + 0.005) {
                        throw ValidationException::withMessages(['total_amount' => 'Ya se pagó más que ese costo. Anula primero el pago que sobra en Finanzas › Proveedores.']);
                    }
                }
                $payable->update(['currency' => $data['currency'], 'amount' => $total, 'rate' => $usd['rate'], 'amount_usd' => $usd['amount_usd']]);
                $this->payables->recalculate($payable);
            }

            $unit = round($usd['amount_usd'] / max(1, $purchase->quantity), 4);
            $hadLanded = (float) $purchase->landed_usd > 0;
            $landedBefore = round((float) $purchase->landed_unit_usd, 4);
            $purchase->update(['total_amount' => $total, 'currency' => $data['currency'], 'rate' => $usd['rate'], 'total_usd' => $usd['amount_usd'],
                'unit_cost_usd' => $unit] + ($landed !== null ? self::landedColumns($landed) : []));
            // Cada lote se guarda por su cuenta: así FinanceTriggers marca las órdenes que vendieron unidades de él
            foreach (InventoryLot::where('purchase_id', $purchase->id)->get() as $lot) {
                $lot->update(['unit_cost_usd' => $unit, 'cost_source' => 'purchase']);
            }
            // Los costos de traerla: su gasto (o lo anula) y, si cambió lo de cada unidad, la logística de sus capas y de los pedidos
            if ($landed !== null && ($hadLanded || $landed['usd'] > 0)) {
                $this->syncLandedExpense($purchase->fresh(['product']), $reason);
                if (abs($landed['unit'] - $landedBefore) > 0.00005) {
                    app(LotLedger::class)->recomputeLanded();
                }
            }
            FinancialAuditLog::record('inventory_purchase_corrected', 'inventory_purchase', $purchase->id, $before,
                $purchase->fresh(['supplier', 'product', 'warehouse'])->snapshot(), $reason);

            return $purchase->fresh(['supplier', 'product', 'warehouse']);
        });
    }
}

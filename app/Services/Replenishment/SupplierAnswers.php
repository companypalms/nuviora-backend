<?php

namespace App\Services\Replenishment;

use App\Models\InventoryAuditLog;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Finance\InventoryPurchases;
use App\Services\Inventory\InventoryTransfers;
use App\Support\SchemaCheck;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El día del pedido (dueño, 24/12/2026; ficha trabajo/FICHA-PEDIR-EL-DIA-ANTES.md): la mercancía de cada viaje se pide el día
 * de trabajo anterior (TripDays), «y si no la tienen, tenemos que buscar otros proveedores con urgencia».
 *
 * - answer(): qué contestó el proveedor de cada producto. «Tiene todo» solo se anota. «Tiene menos» baja la compra (y el
 *   dinero que se le debería) a lo que tiene. «No tiene» y «No contesta» la cancelan. Lo que falta queda en
 *   purchase_shortages, con los traslados que esperaban esas piezas: bajan en la misma proporción y se guarda lo que perdieron.
 * - cover(): otro proveedor sí tiene. Nace su compra por recibir en el mismo almacén, y los traslados que esperaban esas
 *   piezas nacen otra vez, atados a esa compra. Nunca se compra más de lo que falta: así no se compra dos veces.
 * - drop(): se deja para otro viaje. El próximo plan lo vuelve a calcular.
 * - problems(): lo que va mal a esta hora, para la campanita y «Tu día».
 *
 * El sistema nunca le escribe solo a un proveedor (regla 44). La deuda sigue naciendo al recibir, no al pedir.
 */
class SupplierAnswers
{
    public const ALL = 'all';
    public const LESS = 'less';
    public const NONE = 'none';
    public const SILENT = 'silent';
    public const ANSWERS = [self::ALL => 'Tiene todo', self::LESS => 'Tiene menos', self::NONE => 'No tiene', self::SILENT => 'No contesta'];

    /** Desde qué hora (Venezuela) se avisa de lo que no contestaron y de lo que no llegó. */
    public const ANSWER_HOUR = 10;
    public const ARRIVE_HOUR = 17;

    public function __construct(private InventoryPurchases $purchases, private InventoryTransfers $transfers, private ReplenishmentConfig $config, private TripDays $trips)
    {
    }

    /** La migración ya corrió. */
    public static function ready(): bool
    {
        return SchemaCheck::hasTable('purchase_shortages') && SchemaCheck::hasColumn('purchase_batches', 'trip_date');
    }

    /** Para qué viaje es un pedido que llega ese día: el primero después, porque la mercancía espera al chofer y no al revés. */
    public static function tripColumn(string $arrives): array
    {
        return self::ready() ? ['trip_date' => app(TripDays::class)->nextAfter($arrives)?->toDateString()] : [];
    }

    /**
     * @param array{answer:string, sizes?:?array, quantity?:?int, expected_at?:?string, hour?:?string} $d sizes: talla => piezas que tiene
     */
    public function answer(int $purchaseId, array $d): string
    {
        return DB::transaction(function () use ($purchaseId, $d) {
            $p = InventoryPurchase::with(['product', 'supplier'])->lockForUpdate()->findOrFail($purchaseId);
            if (!$p->purchase_batch_id) {
                self::fail('Esta compra no nació de un pedido del plan.');
            }
            if (!$p->isPending() || $p->count_status) {
                self::fail('Esta compra ya llegó o se canceló: su respuesta no se cambia.');
            }
            $name = $p->product?->showable_name ?: $p->product?->title;
            if ($d['answer'] === self::ALL) {
                $this->say($p, self::ALL, $d);

                return "Anotado: {$p->supplier?->name} tiene todo lo de {$name}.";
            }
            $want = $this->wanted($p);
            $got = array_fill_keys(array_keys($want), 0);
            if ($d['answer'] === self::LESS) {
                $got = $this->sizes($want, $d, 'Escribe cuántas tiene.');
                if (array_sum($got) <= 0) {
                    self::fail('Si no tiene ninguna, toca «No tiene».');
                }
                if ($got === $want) {
                    self::fail('Eso es todo lo que pediste: toca «Tiene todo».');
                }
            }
            $why = match ($d['answer']) {
                self::LESS => "{$p->supplier?->name} tiene menos: " . array_sum($got) . " de {$p->quantity}.",
                self::NONE => "{$p->supplier?->name} no tiene.",
                default => "{$p->supplier?->name} no contesta.",
            };
            $moves = $this->takeMoves($p, $want, $got, $why);
            $missing = array_filter(array_combine(array_keys($want), array_map(fn ($k) => $want[$k] - $got[$k], array_keys($want))));
            DB::table('purchase_shortages')->insert([
                'forecast_id' => DB::table('purchase_batches')->where('id', $p->purchase_batch_id)->value('forecast_id'),
                'purchase_id' => $p->id, 'supplier_id' => $p->supplier_id, 'product_id' => $p->product_id, 'warehouse_id' => $p->warehouse_id,
                'reason' => $d['answer'], 'asked_quantity' => array_sum($missing), 'quantity' => array_sum($missing), 'sizes' => json_encode((object) $missing),
                'moves' => json_encode($moves), 'unit_cost_usd' => $p->unit_cost_usd,
                'trip_date' => DB::table('purchase_batches')->where('id', $p->purchase_batch_id)->value('trip_date'),
                'status' => 'open', 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($d['answer'] === self::LESS) {
                $this->purchases->lowerPending($p, array_sum($got), array_diff_key(array_filter($got), [0 => 1]), $why);
                $this->say($p->refresh(), self::LESS, $d);
            } else {
                $p->update(['supplier_answer' => $d['answer'], 'supplier_answered_at' => now()]);
                $this->purchases->cancel($p, $why);
            }
            $this->total((int) $p->purchase_batch_id);
            $n = array_sum($missing);

            return ($n === 1 ? 'Falta 1 pieza' : "Faltan {$n} piezas") . " de {$name}. Búscalo con otro proveedor en esta pantalla.";
        });
    }

    /**
     * Otro proveedor sí tiene (todo lo que falta o una parte).
     *
     * @param array{supplier_id:int, unit_cost_usd:float, sizes?:?array, quantity?:?int, expected_at?:?string, hour?:?string, over_max?:bool} $d
     */
    public function cover(int $shortageId, array $d): string
    {
        return DB::transaction(function () use ($shortageId, $d) {
            $s = $this->openShortage($shortageId);
            $missing = self::map($s->sizes);
            $got = $this->sizes($missing, $d, 'Escribe cuántas le compras.');
            $units = array_sum($got);
            if ($units <= 0) {
                self::fail('Escribe cuántas le compras.');
            }
            $cost = round((float) $d['unit_cost_usd'], 4);
            $max = $this->maxCost((float) $s->unit_cost_usd);
            if ($cost > $max && !($d['over_max'] ?? false)) {
                throw ValidationException::withMessages(['over_max' => 'Cuesta ' . self::usd($cost) . ' por pieza y lo aprobado era hasta ' . self::usd($max) . '.']);
            }
            $arrives = $d['expected_at'] ?? now()->toDateString();
            $purchase = $this->purchases->createPending([
                'supplier_id' => (int) $d['supplier_id'], 'product_id' => (int) $s->product_id, 'warehouse_id' => (int) $s->warehouse_id, 'quantity' => $units,
                'variants' => array_diff_key(array_filter($got), [0 => 1]) ?: null, 'total_amount' => round($units * $cost, 2), 'currency' => 'USD', 'expected_at' => $arrives,
                'notes' => ($s->forecast_id ? "Plan de inventario #{$s->forecast_id} · " : '') . "lo que faltó de la compra #{$s->purchase_id}",
                InventoryPurchases::FROM_PLAN => true,
            ]);
            $batchId = $this->batchFor((int) $d['supplier_id'], $s, $arrives);
            // la clave de la compra no es asignable en masa: se escribe directo, como al aprobar el plan
            DB::table('inventory_purchases')->where('id', $purchase->id)->update(['purchase_batch_id' => $batchId]);
            $this->say($purchase->refresh(), self::ALL, ['expected_at' => $arrives, 'hour' => $d['hour'] ?? null]);
            $this->total($batchId);

            [$made, $left] = $this->shareMoves((array) json_decode((string) $s->moves, true), $missing, $got);
            $note = $this->makeTransfers($made, $s, (int) $purchase->id);

            $rest = array_filter(array_combine(array_keys($missing), array_map(fn ($k) => $missing[$k] - $got[$k], array_keys($missing))));
            DB::table('purchase_shortages')->where('id', $s->id)->update(['quantity' => array_sum($rest), 'sizes' => json_encode((object) $rest), 'moves' => json_encode($left),
                'updated_at' => now()] + ($rest === [] ? ['status' => 'covered', 'closed_at' => now(), 'closed_by' => auth()->id()] : []));
            InventoryAuditLog::record('shortage_covered', 'purchase_shortage', (int) $s->id, ['quantity' => (int) $s->quantity],
                ['purchase_id' => (int) $purchase->id, 'supplier_id' => (int) $d['supplier_id'], 'quantity' => $units, 'unit_cost_usd' => $cost, 'max_unit_usd' => $max, 'left' => array_sum($rest)],
                $cost > $max ? 'Más caro que el máximo aprobado: el dueño dijo que sí' : null);
            $n = array_sum($rest);

            return 'Listo: ' . ($units === 1 ? '1 pieza' : "{$units} piezas") . " con {$purchase->supplier?->name}."
                . ($n ? ($n === 1 ? ' Todavía falta 1.' : " Todavía faltan {$n}.") : ' Ya no falta nada de este producto.') . $note;
        });
    }

    /** Se deja para otro viaje. */
    public function drop(int $shortageId): string
    {
        return DB::transaction(function () use ($shortageId) {
            $s = $this->openShortage($shortageId);
            DB::table('purchase_shortages')->where('id', $s->id)->update(['status' => 'dropped', 'closed_at' => now(), 'closed_by' => auth()->id(), 'updated_at' => now()]);
            InventoryAuditLog::record('shortage_dropped', 'purchase_shortage', (int) $s->id, ['quantity' => (int) $s->quantity], null);

            return 'Queda para otro viaje. El próximo plan lo vuelve a calcular.';
        });
    }

    /** Lo que falta buscar, con quién más lo vende. Solo lo del último plan aprobado: uno más nuevo ya lo volvió a calcular. */
    public function shortages(): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = $this->openRows()->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('product_id')->unique()->all();
        $products = DB::table('products')->whereIn('id', $ids)->get(['id', 'title', 'showable_name'])->keyBy('id');
        $titles = DB::table('product_variants')->whereIn('product_id', $ids)->pluck('title', 'id');
        $warehouses = DB::table('warehouses')->pluck('name', 'id');
        $sellers = $this->sellers($ids);
        $refused = $this->refused($rows);

        return $rows->map(function ($s) use ($products, $titles, $warehouses, $sellers, $refused) {
            $p = $products->get($s->product_id);
            $name = $p?->showable_name ?: ($p?->title ?? '?');
            $sizes = self::map($s->sizes);
            $max = $this->maxCost((float) $s->unit_cost_usd);
            $what = [['product' => $name, 'quantity' => (int) $s->quantity, 'sizes' => self::sizesText($sizes, $titles)]];

            return [
                'id' => (int) $s->id, 'product_id' => (int) $s->product_id, 'product' => $name, 'quantity' => (int) $s->quantity,
                'sizes' => array_map(fn ($k, $q) => ['variant_id' => (int) $k, 'title' => $k ? (string) ($titles[$k] ?? '?') : null, 'quantity' => $q], array_keys($sizes), $sizes),
                'sizes_text' => $what[0]['sizes'], 'reason' => $s->reason, 'supplier' => (string) $s->supplier, 'warehouse' => $warehouses[$s->warehouse_id] ?? null,
                'unit_cost_usd' => (float) $s->unit_cost_usd, 'max_unit_usd' => $max, 'trip_date' => $s->trip_date,
                'others' => array_values(array_map(fn ($o) => $o + ['said_no' => isset($refused["{$s->product_id}|{$o['supplier_id']}"]), 'over_max' => $o['last_cost'] !== null && $o['last_cost'] > $max,
                    'whatsapp_url' => ($phone = PurchaseBatches::waPhone($o['phone'])) ? 'https://wa.me/' . $phone . '?text=' . rawurlencode(self::askText($o['contact'] ?: $o['supplier'], $what, $s->trip_date)) : null],
                    $this->rank($sellers[(int) $s->product_id] ?? [], $s, $refused))),
            ];
        })->all();
    }

    /** Los proveedores activos, para elegir uno que nunca vendió ese producto. */
    public function suppliers(): array
    {
        return Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->name])->all();
    }

    /** El viaje que viene y si hoy toca pedir lo suyo. Null si las rutas no tienen días. */
    public function trip(): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $today = now()->toDateString();
        $toOrder = $this->trips->tripToOrderOn($today);
        $trip = $toOrder ?? $this->trips->nextAfter($today);

        return $trip ? ['date' => $trip->toDateString(), 'label' => TripDays::label($trip), 'order_day' => $this->trips->orderDay($trip)->toDateString(),
            'order_day_label' => TripDays::label($this->trips->orderDay($trip)), 'order_today' => $toOrder !== null] : null;
    }

    /**
     * Lo que va mal a esta hora con el pedido del viaje, solo el día en que se pide. Vacío: no hay nada que hacer.
     *
     * @return array{trip:string, lines:list<array{label:string, value:string}>}|null
     */
    public function problems(): ?array
    {
        if (!self::ready() || !($trip = $this->trips->tripToOrderOn(now()->toDateString()))) {
            return null;
        }
        $hour = (int) now()->format('G');
        $lines = [];
        $plan = DB::table('inventory_forecasts')->orderByDesc('id')->first(['id', 'approved_at', 'status', 'created_at']);
        if ($plan && PlanService::state($plan) === 'live') {
            $pieces = (int) DB::table('forecast_purchase_recommendations')->where('forecast_id', $plan->id)->sum('recommended_qty');
            if ($pieces > 0) {
                $lines[] = ['label' => 'El plan espera tu «sí»', 'value' => $pieces === 1 ? '1 pieza por comprar' : "{$pieces} piezas por comprar"];
            }
        }
        $rows = DB::table('inventory_purchases as p')->join('purchase_batches as b', 'b.id', '=', 'p.purchase_batch_id')->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->join('products as pr', 'pr.id', '=', 'p.product_id')->where('b.trip_date', $trip->toDateString())->where('p.status', InventoryPurchase::PENDING)->orderBy('p.id')
            ->get(['p.id', 'p.quantity', 'p.supplier_answer', 'p.expected_at', 'p.count_status', 'b.id as batch', 'b.sent_at', 's.name as supplier', 'pr.title', 'pr.showable_name']);
        foreach ($rows->whereNull('sent_at')->groupBy('batch') as $g) {
            $lines[] = ['label' => $g->first()->supplier, 'value' => 'Falta escribirle'];
        }
        if ($hour >= self::ANSWER_HOUR) {
            foreach ($rows->whereNotNull('sent_at')->whereNull('supplier_answer')->groupBy('supplier') as $supplier => $g) {
                $lines[] = ['label' => $supplier, 'value' => 'No ha contestado'];
            }
        }
        foreach ($this->openRows()->get() as $s) {
            $lines[] = ['label' => $s->showable_name ?: $s->title, 'value' => ((int) $s->quantity === 1 ? 'Falta 1 pieza: búscala con otro' : "Faltan {$s->quantity} piezas: búscalas con otro")];
        }
        foreach ($rows->whereNotNull('supplier_answer') as $r) {
            $name = $r->showable_name ?: $r->title;
            if (substr((string) $r->expected_at, 0, 10) >= $trip->toDateString()) {
                $lines[] = ['label' => $name, 'value' => 'No llega a tiempo para el viaje'];
            } elseif ($hour >= self::ARRIVE_HOUR) {
                $lines[] = ['label' => $name, 'value' => $r->count_status ? 'Llegó, falta que la agencia la cuente' : 'Todavía no ha llegado'];
            }
        }

        return $lines === [] ? null : ['trip' => TripDays::label($trip), 'lines' => $lines];
    }

    /**
     * El mensaje para preguntar. Primero se pregunta y después se confirma: si no tiene, no hay nada que cancelarle.
     *
     * @param list<array{product:string, quantity:int, sizes:string}> $items
     */
    public static function askText(string $name, array $items, ?string $tripDate, ?string $arrives = null): string
    {
        $today = ($arrives ?? now()->toDateString()) <= now()->toDateString();
        $when = $today ? 'hoy' : 'el ' . TripDays::label((string) $arrives);

        return 'Hola ' . trim($name) . ", buenos días. Necesito para {$when}:\n" . self::linesText($items)
            . "\n\n¿Tienes todo? ¿A qué hora lo puedes llevar" . ($today ? ' hoy' : '') . '? Si te falta algo, dime cuántas tienes, por favor.';
    }

    public static function linesText(array $items): string
    {
        return implode("\n", array_map(fn ($it) => '• ' . $it['product'] . ': ' . ($it['sizes'] !== '' ? "{$it['sizes']} ({$it['quantity']})" : $it['quantity']), $items));
    }

    // ------------------------------------------------------------------

    private function say(InventoryPurchase $p, string $answer, array $d): void
    {
        $p->update(['supplier_answer' => $answer, 'supplier_answered_at' => now(), 'supplier_hour' => $d['hour'] ?? null]
            + (!empty($d['expected_at']) ? ['expected_at' => $d['expected_at']] : []));
        InventoryAuditLog::record('supplier_answered', 'inventory_purchase', $p->id, null,
            ['answer' => $answer, 'quantity' => (int) $p->quantity, 'expected_at' => $p->expected_at?->toDateString(), 'hour' => $p->supplier_hour]);
    }

    /** Lo pedido por talla; lo que no dice su talla, con la clave 0. @return array<int, int> */
    private function wanted(InventoryPurchase $p): array
    {
        $out = array_filter(self::map($p->expected_variants));
        $loose = (int) $p->quantity - array_sum($out);

        return $loose > 0 ? $out + [0 => $loose] : $out;
    }

    /** Cuántas hay de cada talla, nunca más de las que hacen falta. @return array<int, int> */
    private function sizes(array $want, array $d, string $empty): array
    {
        $said = isset($d['sizes']) ? self::map($d['sizes']) : null;
        if ($said === null) {
            if (!isset($d['quantity']) || count($want) > 1) {
                self::fail(count($want) > 1 ? 'Escribe cuántas de cada talla.' : $empty);
            }
            $said = [array_key_first($want) => (int) $d['quantity']];
        }
        if (array_diff_key($said, $want) !== []) {
            self::fail('Esa talla no se pidió.');
        }
        $out = [];
        foreach ($want as $size => $n) {
            $out[$size] = max(0, (int) ($said[$size] ?? 0));
            if ($out[$size] > $n) {
                self::fail($n === 1 ? 'Solo hace falta 1.' : "Solo hacen falta {$n}.");
            }
        }

        return $out;
    }

    /**
     * Baja los traslados que esperan esa compra a lo que sí tiene, en la misma proporción, y devuelve lo que perdieron.
     *
     * @return list<array{to:int, variant_id:int, quantity:int}>
     */
    private function takeMoves(InventoryPurchase $p, array $want, array $got, string $why): array
    {
        $transfers = InventoryTransfer::with('lines')->where('purchase_id', $p->id)->whereIn('status', InventoryTransfer::NOT_DISPATCHED)->orderBy('id')->lockForUpdate()->get();
        $bySize = [];
        foreach ($transfers as $t) {
            foreach ($t->lines as $l) {
                if ((int) $l->product_id === (int) $p->product_id) {
                    $bySize[(int) $l->variant_id][(int) $l->id] = ['transfer' => (int) $t->id, 'to' => (int) $t->to_warehouse_id, 'quantity' => (int) $l->quantity];
                }
            }
        }
        $moves = [];
        $lower = [];
        foreach ($bySize as $size => $lines) {
            $keep = self::share(array_map(fn ($l) => $l['quantity'], $lines), $got[$size] ?? 0, $want[$size] ?? 0);
            foreach ($lines as $id => $l) {
                if ($keep[$id] < $l['quantity']) {
                    $lower[$l['transfer']][$id] = $keep[$id];
                    $moves[] = ['to' => $l['to'], 'variant_id' => (int) $size, 'quantity' => $l['quantity'] - $keep[$id]];
                }
            }
        }
        foreach ($transfers as $t) {
            if (isset($lower[(int) $t->id])) {
                $this->transfers->lower($t, $lower[(int) $t->id], $why);
            }
        }

        return $moves;
    }

    /** De lo que esperaban los traslados, lo que ya se puede mandar con esta compra y lo que sigue esperando. */
    private function shareMoves(array $moves, array $missing, array $got): array
    {
        $made = $left = $bySize = [];
        foreach ($moves as $i => $m) {
            $bySize[(int) $m['variant_id']][$i] = (int) $m['quantity'];
        }
        foreach ($bySize as $size => $weights) {
            foreach (self::share($weights, $got[$size] ?? 0, $missing[$size] ?? 0) as $i => $n) {
                $n > 0 && $made[] = ['quantity' => $n] + $moves[$i];
                $moves[$i]['quantity'] - $n > 0 && $left[] = ['quantity' => $moves[$i]['quantity'] - $n] + $moves[$i];
            }
        }

        return [$made, $left];
    }

    /** Un traslado que no se puede crear (un almacén apagado) nunca frena la compra: se avisa. */
    private function makeTransfers(array $moves, object $s, int $purchaseId): string
    {
        $lost = 0;
        foreach (collect($moves)->groupBy('to') as $to => $lines) {
            try {
                $this->transfers->create((int) $s->warehouse_id, (int) $to, $lines->map(fn ($m) => ['product_id' => (int) $s->product_id, 'variant_id' => ((int) $m['variant_id']) ?: null,
                    'quantity' => (int) $m['quantity']])->all(), ($s->forecast_id ? "Plan de inventario #{$s->forecast_id} · " : '') . "compra #{$purchaseId}", InventoryTransfer::PENDING, $purchaseId);
            } catch (ValidationException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                $lost += (int) $lines->sum('quantity');
            }
        }

        return $lost ? " Ojo: {$lost} " . ($lost === 1 ? 'pieza se queda' : 'piezas se quedan') . ' donde llega, porque su destino ya no está activo.' : '';
    }

    /**
     * Reparte en proporción (total × tiene ÷ hacía falta, hacia abajo) sin perder piezas por redondear cada línea: las que
     * sobran van a las líneas con la fracción más grande.
     *
     * @param array<int, int> $weights @return array<int, int>
     */
    private static function share(array $weights, int $got, int $want): array
    {
        $sum = array_sum($weights);
        if ($want <= 0 || $got >= $want || $sum === 0) {
            return $want <= 0 ? array_map(fn () => 0, $weights) : $weights;
        }
        $total = intdiv($sum * $got, $want);
        $out = array_map(fn ($w) => intdiv($w * $total, $sum), $weights);
        $rest = array_map(fn ($w) => ($w * $total) % $sum, $weights);
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, $total - array_sum($out)) as $k) {
            $out[$k]++;
        }

        return $out;
    }

    /** El pedido abierto de ese proveedor en este plan (todavía sin confirmar) o uno nuevo. Ya se le preguntó: nace mandado. */
    private function batchFor(int $supplierId, object $s, string $arrives): int
    {
        $open = DB::table('purchase_batches as b')->where('b.supplier_id', $supplierId)->where('b.forecast_id', $s->forecast_id)->whereNull('b.confirmed_at')
            ->whereExists(fn ($q) => $q->from('inventory_purchases as p')->whereColumn('p.purchase_batch_id', 'b.id')->where('p.status', InventoryPurchase::PENDING))
            ->orderByDesc('b.id')->value('b.id');
        if ($open) {
            return (int) $open;
        }

        return DB::table('purchase_batches')->insertGetId(['supplier_id' => $supplierId, 'forecast_id' => $s->forecast_id, 'expected_at' => $arrives, 'trip_date' => $s->trip_date,
            'sent_at' => now(), 'sent_by' => auth()->id(), 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** El total del pedido, sin lo que no tenía. */
    private function total(int $batchId): void
    {
        $sum = DB::table('inventory_purchases')->where('purchase_batch_id', $batchId)->where('status', '<>', InventoryPurchase::CANCELLED)
            ->selectRaw('COALESCE(SUM(quantity), 0) AS units, COALESCE(SUM(total_usd), 0) AS usd')->first();
        DB::table('purchase_batches')->where('id', $batchId)->update(['total_units' => (int) $sum->units, 'total_usd' => round((float) $sum->usd, 2), 'updated_at' => now()]);
    }

    private function openRows()
    {
        $plan = DB::table('inventory_forecasts')->whereNotNull('approved_at')->orderByDesc('approved_at')->orderByDesc('id')->value('id');

        return DB::table('purchase_shortages as h')->join('suppliers as s', 's.id', '=', 'h.supplier_id')->join('products as pr', 'pr.id', '=', 'h.product_id')
            ->where('h.status', 'open')->where('h.forecast_id', $plan)->orderBy('h.id')->select(['h.*', 's.name as supplier', 'pr.title', 'pr.showable_name']);
    }

    private function openShortage(int $id): object
    {
        $s = DB::table('purchase_shortages')->where('id', $id)->lockForUpdate()->first();
        abort_if(!$s, 404);
        if ($s->status !== 'open') {
            self::fail('Esto ya se resolvió.');
        }
        if (!$this->openRows()->where('h.id', $id)->exists()) {
            self::fail('Ya aprobaste un plan más nuevo: lo que falta está en ese plan.');
        }

        return $s;
    }

    /** Quién vende cada producto: los configurados y a los que ya se les compró, con el último precio. */
    private function sellers(array $productIds): array
    {
        $out = [];
        $add = function ($r, ?float $cost, ?string $date) use (&$out) {
            $row = &$out[(int) $r->product_id][(int) $r->supplier_id];
            $row ??= ['supplier_id' => (int) $r->supplier_id, 'supplier' => $r->name, 'contact' => $r->contact_name, 'phone' => $r->phone, 'last_cost' => null, 'last_date' => null];
            if ($cost !== null) {
                $row['last_cost'] = round($cost, 2);
                $row['last_date'] = $date;
            }
        };
        foreach (DB::table('supplier_products as sp')->join('suppliers as s', 's.id', '=', 'sp.supplier_id')->where('sp.is_active', true)->where('s.is_active', true)
            ->whereIn('sp.product_id', $productIds)->get(['sp.product_id', 'sp.supplier_id', 'sp.expected_unit_cost_usd', 's.name', 's.contact_name', 's.phone']) as $r) {
            $add($r, $r->expected_unit_cost_usd !== null ? (float) $r->expected_unit_cost_usd : null, null);
        }
        foreach (DB::table('inventory_purchases as ip')->join('suppliers as s', 's.id', '=', 'ip.supplier_id')->where('ip.status', InventoryPurchase::RECEIVED)->where('s.is_active', true)
            ->whereIn('ip.product_id', $productIds)->orderBy('ip.purchased_at')->orderBy('ip.id')
            ->get(['ip.product_id', 'ip.supplier_id', 'ip.unit_cost_usd', 'ip.purchased_at', 's.name', 's.contact_name', 's.phone']) as $r) {
            $add($r, (float) $r->unit_cost_usd > 0 ? (float) $r->unit_cost_usd : null, substr((string) $r->purchased_at, 0, 10));
        }

        return $out;
    }

    /** Los que ya dijeron en este plan que no tienen, que tienen menos o no contestaron. */
    private function refused(Collection $rows): array
    {
        return DB::table('purchase_shortages')->whereIn('forecast_id', $rows->pluck('forecast_id')->unique()->filter()->all())->get(['product_id', 'supplier_id'])
            ->mapWithKeys(fn ($r) => ["{$r->product_id}|{$r->supplier_id}" => true])->all();
    }

    /** Primero los que no han dicho que no; entre ellos, el más barato. */
    private function rank(array $sellers, object $s, array $refused): array
    {
        $key = fn ($o) => [isset($refused["{$s->product_id}|{$o['supplier_id']}"]) ? 1 : 0, $o['last_cost'] ?? PHP_INT_MAX, $o['supplier']];
        usort($sellers, fn ($a, $b) => $key($a) <=> $key($b));

        return $sellers;
    }

    private function maxCost(float $approved): float
    {
        return round($approved * (1 + (float) $this->config->settings()['other_supplier_extra_pct'] / 100), 2);
    }

    /** @return array<int, int> */
    private static function map(mixed $json): array
    {
        $out = [];
        foreach ((array) (is_string($json) ? json_decode($json, true) : $json) as $k => $n) {
            $out[(int) $k] = (int) $n;
        }

        return $out;
    }

    public static function sizesText(array $sizes, $titles): string
    {
        $named = array_diff_key($sizes, [0 => 1]);

        return implode(', ', array_map(fn ($v, $q) => ($titles[$v] ?? '?') . " {$q}", array_keys($named), $named));
    }

    private static function usd(float $n): string
    {
        return '$' . number_format($n, 2, ',', '.');
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['answer' => $message]);
    }
}

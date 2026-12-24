<?php

namespace App\Services\Inventory;

use App\Models\CustodyCase;
use App\Models\Inventory;
use App\Models\InventoryAuditLog;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\CustodyReminderNotification;
use App\Services\Agencies\AgencyPrivacy;
use App\Services\Finance\InventoryPurchases;
use App\Services\InventoryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
 *
 * S10 «La agencia firma lo que recibe y cuenta a ciegas» (dueño, 14/12/2026: «no hay compromiso de parte de la agencia de que
 * ellos digan que sí recibieron X mercancía»; 15/12/2026: «Primero quiero que hagamos todo lo que acabas de decir porque me
 * parece excelente todo lo que falta por hacer. Entonces vamos a hacerlo ya»; pregunta 17 del estudio de seguridad, la
 * recomendada: por agencia, empezando por PYP):
 * - Sin punto cero (dueño, 09/12/2026: «No vamos a tener limpieza ni punto cero»), cada agencia tiene su propio interruptor
 *   (SETTING_SWITCH). Nace apagado en todas; el dueño lo enciende en «Conteos de las agencias». Vale para lo NUEVO que llega:
 *   lo que ya salió hacia ella al encenderlo se recibe como siempre; un traslado que sale después y una compra por recibir que
 *   se recibe después, los cuenta ella (revisión de la S10, regresiones 3: se decide al salir el traslado o al recibir la
 *   compra). Al apagarlo, lo que ya esperaba el conteo de la agencia sigue esperándolo (o el dueño lo recibe por ella con un
 *   motivo), como «Por devolver» (.218), y la pregunta de un número sin responder se quita.
 * - Al firmar, la agencia acepta el compromiso (PLEDGE): queda quién, cuándo, desde dónde y el texto que aceptó.
 * - Lo que llega por primera vez a una agencia (Wake Easy, la tabla Push Up) queda «cierto» al firmar: no tenía fila, así que
 *   StockCounts::verifyEmpty no lo veía.
 * - A ciegas: mientras la recepción está pendiente, la agencia no ve cuántas piezas vienen (Inventory\Blind).
 */
class Receipts
{
    /**
     * S10: el interruptor de cada agencia: {id de la agencia: desde cuándo (Y-m-d H:i:s)}. La que no está, apagada. Nace vacío
     * (apagado en todas).
     */
    public const SETTING_SWITCH = 'custody.receipts_on';

    /** S10: lo que la agencia lee y acepta al firmar (sin montos: el descuento es «al precio de venta», regla 79). */
    public const PLEDGE = 'Recibí y conté estas piezas. Desde ahora respondo por ellas: lo que falte o no vuelva se descuenta al precio de venta.';

    /** Lo que no cuadró al recibir. */
    public const KINDS = ['transfer_short', 'transfer_over', 'purchase_short', 'purchase_diff', 'pickup_short'];

    /** Las decisiones del dueño, por tipo (las de siempre las resuelve CustodyCases::decide). */
    public const DECISIONS = [
        'return' => ['found', 'lost', 'charge', 'wait'],
        'exchange' => ['found', 'lost', 'charge', 'wait'],
        'transfer_short' => ['found', 'origin', 'lost', 'charge', 'wait'],
        'purchase_short' => ['found', 'lost', 'charge', 'wait'],
        'transfer_over' => ['add', 'ignore'],
        'purchase_diff' => ['counted', 'invoice'],
        'count_short' => ['found', 'lost', 'charge', 'wait'], // .205: lo que faltó en un conteo
        'pickup_short' => ['found', 'lost', 'charge', 'wait'], // .298: la agencia dice que le dio más piezas al chofer
        BadPieces::KIND => ['found', 'lost', 'charge', 'wait'], // la pieza mala que el chofer no recibió, o que dice que está buena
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

    /**
     * ¿Lo que llega a este almacén lo cuenta una agencia? (.218: el interruptor de «Por devolver» no lo enciende). S10: con el
     * punto cero o con el interruptor de esa agencia encendido.
     */
    public static function needsCount(int $warehouseId): bool
    {
        $agencyId = CustodyCases::agencyOf($warehouseId);

        return $agencyId !== null && (PuntoCero::done() || self::switchOn($agencyId));
    }

    /** S10: las agencias con el interruptor encendido: id => desde cuándo. */
    public static function switches(): array
    {
        $all = Setting::get(self::SETTING_SWITCH);
        $out = [];
        foreach (is_array($all) ? $all : [] as $agencyId => $since) {
            if ((int) $agencyId > 0 && (string) $since !== '') {
                $out[(int) $agencyId] = (string) $since;
            }
        }

        return $out;
    }

    /** S10: ¿esta agencia cuenta y firma lo que le llega? */
    public static function switchOn(?int $agencyId): bool
    {
        return $agencyId !== null && isset(self::switches()[$agencyId]);
    }

    /** S10: cómo está el interruptor de una agencia (on: también con el punto cero). */
    public static function switchState(int $agencyId): array
    {
        $since = self::switches()[$agencyId] ?? null;

        return ['agency_id' => $agencyId, 'on' => $since !== null || PuntoCero::done(), 'switch' => $since !== null, 'since' => $since,
            'by_punto_cero' => PuntoCero::done()];
    }

    /**
     * S10: el dueño enciende o apaga la recepción firmada de una agencia. Queda en la auditoría. Al encenderla, a la agencia le
     * llega el aviso de lo que cambia. Al apagarla, lo que ya espera su conteo sigue esperándolo.
     */
    public function setSwitch(int $agencyId, bool $on): array
    {
        // Revisión de la S10 (trampa 8): dos interruptores tocados casi a la vez no se pisan (se lee y se escribe con candado)
        $changed = DB::transaction(function () use ($agencyId, $on) {
            if (!Setting::where('key', self::SETTING_SWITCH)->lockForUpdate()->first()) {
                Setting::set(self::SETTING_SWITCH, (object) []);
                Setting::where('key', self::SETTING_SWITCH)->lockForUpdate()->first();
            }
            $before = self::switchState($agencyId);
            if ($on === $before['switch']) {
                return false;
            }
            $all = self::switches();
            if ($on) {
                $all[$agencyId] = now()->format('Y-m-d H:i:s');
            } else {
                unset($all[$agencyId]);
            }
            Setting::set(self::SETTING_SWITCH, (object) $all);
            InventoryAuditLog::record($on ? 'receipts_on' : 'receipts_off', 'user', $agencyId, $before, self::switchState($agencyId));

            return true;
        });
        $notified = false;
        if ($changed && $on) {
            try {
                User::find($agencyId)?->notify(new CustodyReminderNotification('Desde hoy cuentas lo que te llega',
                    'Desde hoy, cada traslado o compra que te llegue entra a la venta cuando lo cuentes y lo firmes en «Por recibir». '
                    . 'Se cuenta a ciegas: no vas a ver cuántas piezas vienen, cuéntalas una por una. Y a veces, al confirmar una '
                    . 'devolución, te vamos a preguntar cuántas hay en el estante de ese producto.'));
                $notified = true;
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($changed && !$on) {
            ShelfChecks::cancelForAgency($agencyId); // revisión de la S10 (regresiones 8): apagada, la pregunta sin responder se quita
        }

        // Revisión de la S10 (fidelidad 7): changed/notified, para que el aviso al dueño diga la verdad
        return self::switchState($agencyId) + ['changed' => $changed, 'notified' => $notified];
    }

    /**
     * S10: la firma con el compromiso, en la auditoría: quién (la sesión), cuándo, desde dónde (la dirección y el navegador) y
     * el texto que aceptó. Revisión de la S10 (fidelidad 8): se escribe dentro de la transacción del conteo (countTransfer,
     * countPurchase): si no queda, no se recibe nada y la agencia puede volver a firmar.
     */
    public static function signed(string $type, int $id, ?string $ip, ?string $agent): void
    {
        $where = trim(($ip ?: 'sin dirección') . ($agent ? ' · ' . mb_substr($agent, 0, 160) : ''));
        InventoryAuditLog::record('receipt_signed', $type === 'transfer' ? 'inventory_transfer' : 'inventory_purchase', $id, null, null,
            'Contado y firmado por la agencia. Aceptó: «' . self::PLEDGE . "». Desde: {$where}");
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
                // S10: con la vista Lite no hay columnas: «Por recibir» se abre desde la barra de arriba
                "{$what} viene hacia tu bodega. Cuando llegue, cuéntala pieza por pieza en «Por recibir» (la primera columna de Órdenes, o desde la barra de arriba): entra a la venta cuando la firmes."));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ── La agencia ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Lo que viene hacia la agencia y espera su conteo: sin cantidades (los campos van vacíos).
     * .266 (dueño, 17/12/2026: «las agencias no deben poder ver ningún dato de otra agencia… ni de mis proveedores»): de dónde
     * viene no lleva nombre. Traslados y compras dicen lo mismo, «Nuviora» (la pantalla: «Te lo mandamos nosotros»); antes, el
     * nombre del almacén de origen («Bodega Agencia: <otra agencia>») o «Proveedor». El número sigue: «Traslado #141», «Compra #26».
     */
    public function forAgency(int $agencyId, bool $withProducts = true): array
    {
        $warehouses = DB::table('warehouses')->where('user_id', $agencyId)->pluck('id')->all();
        if (!$warehouses) {
            return [];
        }
        $out = [];
        $transfers = InventoryTransfer::with(['lines'])->where('status', InventoryTransfer::IN_TRANSIT)
            ->where('count_required', true)->whereNull('counted_at')->whereIn('to_warehouse_id', $warehouses)->orderBy('dispatched_at')->get();
        foreach ($transfers as $t) {
            $since = $t->dispatched_at ?? $t->created_at;
            $out[] = ['type' => 'transfer', 'id' => (int) $t->id, 'label' => "Traslado #{$t->id}", 'from' => AgencyPrivacy::NUVIORA,
                'since' => self::near($since), 'since_at' => $since?->format('Y-m-d H:i:s'), 'pledge' => self::PLEDGE,
                'products' => $withProducts ? $this->toCount($t->lines->map(fn ($l) => [(int) $l->product_id, $l->variant_id ? (int) $l->variant_id : null])->all()) : []];
        }
        $purchases = InventoryPurchase::where('status', InventoryPurchase::PENDING)->where('count_status', 'awaiting')
            ->whereIn('warehouse_id', $warehouses)->orderBy('id')->get();
        foreach ($purchases as $p) {
            $pairs = $withProducts ? array_map(fn ($v) => [(int) $p->product_id, $v ?: null], array_keys($this->expected($p))) : [];
            $out[] = ['type' => 'purchase', 'id' => (int) $p->id, 'label' => "Compra #{$p->id}", 'from' => AgencyPrivacy::NUVIORA,
                'since' => self::near($p->updated_at), 'since_at' => $p->updated_at?->format('Y-m-d H:i:s'), 'pledge' => self::PLEDGE,
                'products' => $withProducts ? $this->toCount($pairs) : []];
        }

        return $out;
    }

    /**
     * S10: lo que espera su conteo, para la barra fija de la agencia («Mercancía por contar»): qué es y de dónde viene, sin
     * cantidades. .266: «de dónde viene» es siempre «Nuviora» (forAgency).
     */
    public function barFor(int $agencyId): array
    {
        // Revisión de la S10 (regresiones 9): la barra se pide cada minuto: sin armar la lista de productos a contar (no la usa)
        if (!Schema::hasTable('inventory_transfers') || !Schema::hasTable('inventory_purchases')) {
            return ['count' => 0, 'items' => []];
        }
        $items = array_map(fn (array $r) => array_intersect_key($r, array_flip(['type', 'id', 'label', 'from', 'since', 'since_at'])), $this->forAgency($agencyId, false));

        return ['count' => count($items), 'items' => $items];
    }

    /** S10: cuántos traslados y compras esperan el conteo de cada agencia (agencia => cuántos), para «Conteos de las agencias». */
    public static function waitingByAgency(): array
    {
        $agencyOf = StockCounts::agencyWarehouses();
        $out = [];
        $warehouses = [
            ...InventoryTransfer::where('status', InventoryTransfer::IN_TRANSIT)->where('count_required', true)->whereNull('counted_at')->pluck('to_warehouse_id')->all(),
            ...InventoryPurchase::where('status', InventoryPurchase::PENDING)->where('count_status', 'awaiting')->pluck('warehouse_id')->all(),
        ];
        foreach ($warehouses as $w) {
            if ($agencyId = $agencyOf[(int) $w] ?? null) {
                $out[$agencyId] = ($out[$agencyId] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * La agencia contó y firmó un traslado. $counts: [{product_id, variant_id|null, quantity}].
     *
     * @return array{ok: bool, message: string}
     */
    public function countTransfer(InventoryTransfer $transfer, array $counts, int $by, ?string $ip, ?string $agent = null): array
    {
        $counted = $this->countedMap($counts);
        // .298: lo trae el chofer y no da igual: cuentan juntos otra vez, y vale la segunda (sin decir cuántas vienen)
        if (DriverTrips::askRecount($transfer, $counted)) {
            return ['ok' => false, 'recount' => true, 'message' => 'No da igual con lo que trae el chofer. Cuéntenlas juntos otra vez y firma de nuevo.'];
        }
        // .205: lo que estaba en 0 en la agencia ya es cierto (desde ahí todo lo que entra se cuenta y se firma)
        foreach ($transfer->lines()->pluck('product_id')->unique() as $productId) {
            app(StockCounts::class)->verifyEmpty((int) $transfer->to_warehouse_id, (int) $productId);
        }
        // S10: lo que llega por primera vez a la agencia (no tenía fila) queda cierto con esta firma
        $first = $this->firstArrivals((int) $transfer->to_warehouse_id, $transfer->lines()->pluck('product_id')->unique()->all());

        return DB::transaction(function () use ($transfer, $counted, $by, $ip, $agent, $first) {
            ['transfer' => $t, 'extra' => $extra] = $this->transfers->receiveCounted($transfer, $counted, $by, $ip);
            // S10: la firma con el compromiso, en el mismo paso (revisión de la S10, fidelidad 8: si no queda, no se recibe)
            self::signed('transfer', (int) $t->id, $ip, $agent);
            $to = (int) $t->to_warehouse_id;
            $this->verifyFirst($to, $first, $by);
            $agencyId = CustodyCases::agencyOf($to);
            $from = (string) ($t->fromWarehouse?->name ?? 'el origen');
            $left = $t->dispatched_at ?? $t->created_at;
            $issues = 0;
            $driverId = DriverTrips::driverOf($t); // .298: lo que falta es de quien lo llevaba, no de la agencia que lo recibe
            foreach ($t->lines as $line) {
                $sent = (int) $line->quantity;
                $got = (int) $line->counted_quantity;
                $variantId = $line->variant_id ? (int) $line->variant_id : null;
                if ($got < $sent) {
                    $n = $sent - $got;
                    $this->stock->intoReview($to, (int) $line->product_id, $variantId, $n, "Traslado #{$t->id}: la agencia contó {$got} de {$sent}");
                    $this->custody->openReceipt('transfer_short', $to, $driverId ? null : $agencyId, (int) $line->product_id, $variantId, $n,
                        "Traslado #{$t->id} desde {$from}: " . ($driverId ? "el chofer firmó {$sent} y la agencia contó {$got}" : "la agencia contó {$got} de {$sent}"),
                        $left, transferId: (int) $t->id, driverId: $driverId);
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
    public function countPurchase(InventoryPurchase $purchase, array $counts, int $by, ?string $ip, ?string $agent = null): array
    {
        app(StockCounts::class)->verifyEmpty((int) $purchase->warehouse_id, (int) $purchase->product_id); // .205
        $first = $this->firstArrivals((int) $purchase->warehouse_id, [(int) $purchase->product_id]); // S10

        return DB::transaction(function () use ($purchase, $counts, $by, $ip, $agent, $first) {
            $p = InventoryPurchase::lockForUpdate()->findOrFail($purchase->id);
            if ($p->status !== InventoryPurchase::PENDING || $p->count_status !== 'awaiting') {
                throw ValidationException::withMessages(['purchase' => 'Esta compra no espera el conteo de la agencia.']);
            }
            self::signed('purchase', (int) $p->id, $ip, $agent); // S10: la firma, en el mismo paso (revisión de la S10, fidelidad 8)
            // S10: la firma fija el punto de partida, aunque no cuadre con la factura (lo que falte queda como faltante suyo)
            $this->verifyFirst((int) $p->warehouse_id, $first, $by);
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

    /** S10: los productos que esa bodega nunca tuvo (sin fila en inventories). */
    private function firstArrivals(int $warehouseId, array $productIds): array
    {
        $have = Inventory::where('warehouse_id', $warehouseId)->whereIn('product_id', $productIds ?: [0])->pluck('product_id')
            ->map(fn ($id) => (int) $id)->all();

        return array_values(array_diff(array_map('intval', $productIds), $have));
    }

    /**
     * S10: lo que llega por primera vez queda cierto con la firma de la agencia («llegó por primera vez y la agencia lo
     * firmó»). Desde ahí, lo que falte en un conteo es un faltante (regla 76).
     */
    private function verifyFirst(int $warehouseId, array $productIds, int $by): void
    {
        if (!$productIds) {
            return;
        }
        foreach ($productIds as $productId) {
            Inventory::firstOrCreate(['warehouse_id' => $warehouseId, 'product_id' => $productId], ['quantity' => 0]);
        }
        app(StockCounts::class)->verify($warehouseId, $productIds, 'receipt', $by);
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

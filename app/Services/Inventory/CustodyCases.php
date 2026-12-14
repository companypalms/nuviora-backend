<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\CustodyReminderNotification;
use App\Services\Agencies\WorkingHours;
use App\Services\Finance\PurchaseCost;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * .202 Por devolver (dueño, 05/12/2026: "todo motorizado que salga con una orden tiene que regresar a la agencia con los
 * productos que están en esa orden si no entregó… tienen que devolverse esos productos sí o sí"; "debe haber una forma de
 * asegurarnos de que siempre se marque"):
 *
 * - La pieza que salió con el motorizado («Asignado a repartidor» o «En ruta») y vuelve por cualquier camino (rechazo,
 *   cancelación, reprogramado, 48 horas, cambio de agencia, talla o producto) entra a su agencia "en revisión" y abre un
 *   caso «Por devolver»: no se vende hasta que la agencia toque «Llegó» en su Kanban. La que nunca salió vuelve directo.
 *   Si el pedido vuelve a salir, usa su misma pieza (reclaim). La pieza que la agencia retira en un cambio, igual.
 * - El plazo es el cierre de la agencia ese día. Al día siguiente, al abrir el sistema, la agencia responde por cada pieza
 *   (la ventana): «Sí, está aquí» o «No ha llegado» con el porqué. No ha llegado da un solo plazo extra, hasta el cierre de
 *   ese día; «Se perdió o se dañó en la calle» va directo al dueño, y «La tiene el cliente» le avisa en el momento.
 * - Vencido el plazo extra, la agencia recibe un recordatorio cada hora mientras trabaja, y al día siguiente le sale al
 *   dueño en «Tu día» para que decida: «Apareció», «Pérdida», «Descontar a la agencia» o «Esperar». La agencia no puede
 *   decir que una pieza no llegó: solo el dueño cierra lo que no vuelve. En los días de pago a las agencias, «Pagar a las
 *   agencias» le recuerda lo que no volvió.
 * - En el stock, lo por devolver está "en revisión" en su agencia (no se vende, no sale, conserva su lote); «Llegó» la
 *   devuelve a la venta (DefectiveReview restock), «Llegó dañada» la deja en revisión y la pérdida es una baja (merma).
 * - Todo empieza después del punto cero (PuntoCero::done).
 */
class CustodyCases
{
    /** Lo que todavía no se resolvió. */
    public const OPEN = ['pending', 'extended', 'late', 'missing'];

    /** .204: los casos cuyas piezas esperan en revisión en la agencia (un sobrante o una compra sin decidir no están en el stock). */
    public const IN_REVIEW_KINDS = ['return', 'exchange', 'transfer_short', 'purchase_short', 'count_short'];

    /** Lo por devolver de verdad (lo que salió con el motorizado); lo demás es de una recepción (.204). */
    public const RETURN_KINDS = ['return', 'exchange'];

    /** Lo que la agencia ve en su columna (lo perdido en la calle ya lo decide el dueño). */
    public const IN_COLUMN = ['pending', 'extended', 'late'];

    public const REASONS = [
        'rider_has' => 'El motorizado todavía la tiene',
        'client_has' => 'La tiene el cliente',
        'lost_street' => 'Se perdió o se dañó en la calle',
        'other' => 'Otro',
    ];

    public const DECISIONS = ['found' => 'Apareció', 'lost' => 'Pérdida', 'charge' => 'Descontar a la agencia', 'wait' => 'Esperar'];

    public const UNDO_SECONDS = 60;

    /** «Esperar» vuelve a preguntarle al dueño después de estos días. */
    public const WAIT_DAYS = 2;

    /** Sin horario, los recordatorios de cada hora salen entre estas horas. */
    public const REMIND_HOURS = ['08:00', '20:00'];

    public function __construct(private DefectiveReview $review)
    {
    }

    /**
     * .218 (dueño, 09/12/2026: «No vamos a tener limpieza ni punto cero»; «con interruptor… solo por devolver»): el
     * interruptor de «Por devolver». Guarda cuándo lo encendió el dueño; vacío = apagado. Lo demás de la custodia (lo que
     * llega, el conteo del sábado, los apartados cortos, el vigilante) sigue esperando el punto cero.
     */
    public const SETTING_SWITCH = 'custody.returns_on_at';

    /** «Por devolver» funciona con el punto cero hecho o con su interruptor encendido (.218). */
    public static function enabled(): bool
    {
        return PuntoCero::done() || self::switchOn();
    }

    public static function switchOn(): bool
    {
        return (string) (Setting::get(self::SETTING_SWITCH) ?? '') !== '';
    }

    /** .218: cómo está el interruptor, para «Piezas en la calle». */
    public static function switchState(): array
    {
        $since = (string) (Setting::get(self::SETTING_SWITCH) ?? '');

        return ['on' => self::enabled(), 'switch' => $since !== '', 'since' => $since !== '' ? $since : null, 'by_punto_cero' => PuntoCero::done()];
    }

    /** .218: el dueño enciende o apaga «Por devolver». Al apagarlo, lo que ya está por devolver sigue hasta que lo decida. */
    public function setSwitch(bool $on): array
    {
        $before = self::switchState();
        if ($on !== $before['switch']) {
            Setting::set(self::SETTING_SWITCH, $on ? now()->format('Y-m-d H:i:s') : '');
            InventoryAuditLog::record($on ? 'custody_returns_on' : 'custody_returns_off', 'setting', null, $before, self::switchState());
        }

        return self::switchState();
    }

    /** La agencia dueña del almacén, o null si no es el almacén de una agencia. */
    public static function agencyOf(int $warehouseId): ?int
    {
        $id = DB::table('warehouses as w')->join('users as u', 'u.id', '=', 'w.user_id')->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('w.id', $warehouseId)->where('r.description', 'Agencia')->value('u.id');

        return $id ? (int) $id : null;
    }

    /** Cuándo salió la pieza con el motorizado desde que se apartó por última vez, o null si nunca salió de la bodega. */
    public function leftWithRider(Order $order): ?Carbon
    {
        return $this->leftWithRiderMany([(int) $order->id])[(int) $order->id];
    }

    /**
     * Lo mismo para varios pedidos de una vez (.224: la barra de la agencia mira todas sus «Novedades»): la última vez que su
     * pieza salió de la bodega (el último movimiento de salida del pedido) y, desde un minuto antes, la primera vez que pasó a
     * «Asignado a repartidor» o «En ruta». Sin eso, null: nunca salió con el motorizado.
     *
     * @param  list<int>  $orderIds
     * @return array<int, ?Carbon>
     */
    public function leftWithRiderMany(array $orderIds): array
    {
        $out = array_fill_keys(array_map('intval', $orderIds), null);
        if (!$out) {
            return [];
        }
        $lastOut = DB::table('inventory_movements')->where('reference_type', OrderStock::REFERENCE)->whereIn('reference_id', array_keys($out))
            ->where('movement_type', 'out')->groupBy('reference_id')->selectRaw('reference_id, MAX(created_at) AS at')->pluck('at', 'reference_id')
            ->filter()->mapWithKeys(fn ($at, $id) => [(int) $id => Carbon::parse($at)->subMinute()]);
        if ($lastOut->isEmpty()) {
            return $out;
        }
        $street = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('id')->all();
        $logs = DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $lastOut->keys()->all())->whereIn('to_status_id', $street)
            ->where('created_at', '>=', $lastOut->min())->orderBy('created_at')->get(['order_id', 'created_at']);
        foreach ($logs as $log) {
            $id = (int) $log->order_id;
            $at = Carbon::parse($log->created_at);
            if ($out[$id] === null && $at->gte($lastOut[$id])) {
                $out[$id] = $at; // el primero desde la última salida (van en orden)
            }
        }

        return $out;
    }

    /** El plazo: el cierre de la agencia ese día; si ya cerró (o no trabaja), el cierre del siguiente día que trabaja. */
    public static function dueAt(?User $agency, Carbon $from): Carbon
    {
        $schedule = $agency ? WorkingHours::weekSchedule($agency) : null;
        for ($i = 0; $i < 8; $i++) {
            $day = $from->copy()->startOfDay()->addDays($i);
            if ($schedule === null) {
                $end = $day->copy()->endOfDay();
            } else {
                $hours = $schedule[$day->dayOfWeekIso] ?? null;
                if ($hours === null) {
                    continue;
                }
                $end = $hours[1] ? $day->copy()->setTimeFromTimeString($hours[1]) : $day->copy()->endOfDay();
            }
            if ($end->gt($from)) {
                return $end;
            }
        }

        return $from->copy()->endOfDay();
    }

    /** Abre (o suma a) el caso de una pieza que vuelve a la agencia. Lo llama OrderStock con el movimiento ya hecho. */
    public function open(Order $order, int $warehouseId, int $productId, ?int $variantId, int $qty, string $why, string $kind = 'return'): ?CustodyCase
    {
        $agencyId = self::agencyOf($warehouseId);
        if (!$agencyId || $qty <= 0) {
            return null;
        }
        $what = $this->pieceLabel($productId, $variantId);
        $existing = CustodyCase::where('order_id', $order->id)->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->where('kind', $kind)->whereIn('status', self::IN_COLUMN)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->first();
        if ($existing) {
            $existing->quantity += $qty;
            $this->event($existing, 'opened', "{$why}: vuelve {$qty} pieza(s) más de {$what}.");
            $existing->save();

            return $existing;
        }

        $agency = User::find($agencyId);
        $due = self::dueAt($agency, now());
        // .224: quién tenía la pieza al abrirse (una copia: si después lo despacha otro, la pieza sigue siendo del primero). Si
        // el caso se abre porque el pedido pasó a otra agencia, el nombre ya se borró del pedido: vale el de antes.
        $rider = $order->getAttribute('rider_name') ?? $order->getOriginal('rider_name');
        $case = new CustodyCase([
            'kind' => $kind,
            'order_id' => $order->id,
            'warehouse_id' => $warehouseId,
            'agency_id' => $agencyId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'quantity' => $qty,
            'status' => 'pending',
            'why' => mb_substr($why, 0, 160),
            'left_at' => $this->leftWithRider($order) ?? now(),
            'due_at' => $due,
            'unit_cost_usd' => $this->unitCost($productId),
        ]);
        if ($rider !== null) {
            $case->rider_name = $rider;
        }
        $this->event($case, 'opened', "{$why}. {$qty} pieza(s) de {$what} quedan «Por devolver» en " . ($agency?->names ?? 'la agencia')
            . ': hay que traerlas antes del ' . $this->when($due) . '.' . ($rider !== null ? " Lo tiene: {$rider}." : ''));
        $case->save();

        return $case;
    }

    /**
     * .204: lo que no cuadró al recibir un traslado o una compra. Lo decide el dueño desde el primer momento (missing). Lo
     * llama Inventory\Receipts, con las piezas ya en revisión si faltaron.
     */
    public function openReceipt(string $kind, int $warehouseId, ?int $agencyId, int $productId, ?int $variantId, int $qty, string $why, ?Carbon $leftAt,
        ?int $transferId = null, ?int $purchaseId = null): CustodyCase
    {
        $case = new CustodyCase([
            'kind' => $kind,
            'order_id' => null,
            'transfer_id' => $transferId,
            'purchase_id' => $purchaseId,
            'warehouse_id' => $warehouseId,
            'agency_id' => $agencyId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'quantity' => $qty,
            'status' => 'missing',
            'why' => mb_substr($why, 0, 160),
            'left_at' => $leftAt ?? now(),
            'unit_cost_usd' => $this->unitCost($productId),
        ]);
        $this->event($case, 'opened', "{$why}. " . $this->pieceLabel($productId, $variantId) . ': lo decide el dueño.');
        $case->save();

        return $case;
    }

    /** .204: anotar en el historial de una pieza (desde Inventory\Receipts). */
    public function addEvent(CustodyCase $case, string $kind, string $text, ?int $by = null, array $extra = []): void
    {
        $this->event($case, $kind, $text, $by, $extra);
    }

    /** El pedido vuelve a salir: usa su misma pieza por devolver (vuelve a la venta y enseguida sale). Devuelve cuántas. */
    public function reclaim(Order $order, int $warehouseId, int $productId, ?int $variantId, int $qty): int
    {
        $cases = CustodyCase::where('order_id', $order->id)->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->where('kind', 'return')->whereIn('status', self::OPEN)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->orderBy('id')->get();
        $done = 0;
        foreach ($cases as $case) {
            $n = min($case->remaining(), $qty - $done);
            if ($n <= 0) {
                break;
            }
            $result = $this->review->resolve($warehouseId, $productId, $variantId ? ProductVariant::find($variantId) : null, $n, 'restock',
                "Vuelve a salir con el pedido {$order->number_label}: usa su misma pieza.");
            if (!$result['ok']) {
                Log::warning("custody: no se pudo usar la pieza por devolver del pedido {$order->id}: {$result['message']}");
                break;
            }
            $case->quantity_back += $n;
            $this->event($case, 'reclaimed', "El pedido volvió a salir con su misma pieza ({$n}).", null, ['qty' => $n]);
            if ($case->remaining() === 0) {
                $case->status = 'reclaimed';
                $case->confirmed_at = now();
            }
            $case->save();
            $done += $n;
        }

        return $done;
    }

    /**
     * «Llegó» (o «Llegó dañada»): la buena vuelve a la venta en ese instante; la dañada (y la pieza de un cambio) se queda en
     * revisión. Con $note, la confirma el dueño por la agencia.
     *
     * @return array{ok: bool, message: string}
     */
    public function arrive(CustodyCase $case, int $qty, bool $damaged, ?int $by, ?string $note = null, string $doneStatus = 'returned'): array
    {
        if (!in_array($case->status, self::OPEN, true)) {
            return ['ok' => false, 'message' => 'Esa pieza ya estaba resuelta.'];
        }
        $qty = min($qty, $case->remaining());
        if ($qty <= 0) {
            return ['ok' => false, 'message' => 'Esa pieza ya llegó.'];
        }
        if (in_array($case->kind, ['return', 'transfer_short', 'purchase_short', 'count_short'], true) && !$damaged) {
            $result = $this->review->resolve($case->warehouse_id, $case->product_id, $case->variant_id ? ProductVariant::find($case->variant_id) : null,
                $qty, 'restock', 'Llegó a la agencia (' . $this->sourceLabel($case) . ').');
            if (!$result['ok']) {
                return ['ok' => false, 'message' => $result['message']];
            }
            // Lo vendible subió: los pedidos de esa agencia que esperaban este producto en "Sin Stock" pueden seguir
            try {
                app(\App\Services\InventoryService::class)->recheckStock($case->product_id, $case->warehouse_id, false);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $prev = $case->status;
        $case->quantity_back += $qty;
        $case->quantity_damaged += $damaged ? $qty : 0;
        $case->confirmed_at = now();
        $case->confirmed_by = $by;
        if ($case->remaining() === 0) {
            $case->status = $doneStatus;
        }
        $who = $note !== null ? 'El dueño la confirmó por la agencia' : 'La agencia confirmó';
        $this->event($case, 'arrived', "{$who}: llegaron {$qty} pieza(s)" . ($damaged ? ', dañadas (quedan en revisión)' : '')
            . ($note ? ". Motivo: {$note}" : '') . '.', $by, ['qty' => $qty, 'damaged' => $damaged, 'prev_status' => $prev]);
        $case->save();

        return ['ok' => true, 'message' => $damaged ? 'Anotado: llegó dañada y queda en revisión.' : 'Listo: vuelve a la venta.'];
    }

    /** Deshacer el último «Llegó» de esa persona, dentro del minuto. */
    public function undo(CustodyCase $case, int $by): array
    {
        $last = collect($case->events ?? [])->last();
        if (!$last || ($last['kind'] ?? '') !== 'arrived' || (int) ($last['by'] ?? 0) !== $by
            || Carbon::parse($last['at'])->lt(now()->subSeconds(self::UNDO_SECONDS))) {
            return ['ok' => false, 'message' => 'Ya no se puede deshacer: pasó más de un minuto. Si fue un error, avísale al dueño.'];
        }
        $qty = (int) $last['qty'];
        $order = Order::find($case->order_id);
        if ($case->kind === 'return' && empty($last['damaged'])) {
            try {
                app(OrderStock::class)->intoReview($case->warehouse_id, $case->product_id, $case->variant_id, $qty,
                    'Se deshizo «Llegó» del pedido ' . ($order?->number_label ?? "#{$case->order_id}") . ': vuelve a «Por devolver».');
            } catch (\Throwable $e) {
                report($e);

                return ['ok' => false, 'message' => 'No se pudo deshacer. Avísale al dueño.'];
            }
        }
        $case->quantity_back = max(0, $case->quantity_back - $qty);
        $case->quantity_damaged = max(0, $case->quantity_damaged - (!empty($last['damaged']) ? $qty : 0));
        $case->status = $last['prev_status'] ?? 'pending';
        $case->confirmed_at = null;
        $case->confirmed_by = null;
        $this->event($case, 'undone', "Se deshizo: {$qty} pieza(s) vuelven a «Por devolver».", $by, ['qty' => $qty]);
        $case->save();

        return ['ok' => true, 'message' => 'Deshecho: vuelve a «Por devolver».'];
    }

    /** La respuesta de la ventana del día siguiente. */
    public function answer(CustodyCase $case, bool $arrived, bool $damaged, ?string $reason, ?string $note, int $by): array
    {
        if (!($case->status === 'pending' || ($case->status === 'late' && $case->no_reason === null))) {
            return ['ok' => false, 'message' => 'Esa pieza ya tiene respuesta.'];
        }
        if ($arrived) {
            return $this->arrive($case, $case->remaining(), $damaged, $by);
        }
        if (!isset(self::REASONS[$reason])) {
            return ['ok' => false, 'message' => 'Elige por qué no ha llegado.'];
        }
        $note = trim((string) $note);
        if ($reason === 'other' && $note === '') {
            return ['ok' => false, 'message' => 'Escribe qué pasó.'];
        }
        $case->no_reason = $reason;
        $case->no_note = $note !== '' ? mb_substr($note, 0, 500) : null;
        $case->answered_at = now();
        $case->answered_by = $by;
        $said = 'La agencia respondió que no ha llegado: ' . mb_strtolower(self::REASONS[$reason]) . ($note !== '' ? " ({$note})" : '');
        if ($reason === 'lost_street') {
            $case->status = 'missing';
            $this->event($case, 'answered', "{$said}. Lo decide el dueño.", $by);
        } else {
            $case->status = 'extended';
            $case->extended_until = self::dueAt(User::find($case->agency_id), now());
            $this->event($case, 'answered', "{$said}. Plazo extra hasta el " . $this->when($case->extended_until) . '.', $by);
        }
        $case->save();

        return ['ok' => true, 'message' => $reason === 'lost_street' ? 'Anotado: lo decide el dueño.' : 'Anotado: tiene plazo hasta el cierre de hoy.'];
    }

    /** La decisión del dueño sobre una pieza que no vuelve. */
    public function decide(CustodyCase $case, string $decision, int $by, ?string $note = null, ?float $amount = null): array
    {
        if (!in_array($case->status, self::OPEN, true)) {
            return ['ok' => false, 'message' => 'Esa pieza ya estaba resuelta.'];
        }
        if (!in_array($decision, Receipts::DECISIONS[$case->kind] ?? array_keys(self::DECISIONS), true)) {
            return ['ok' => false, 'message' => 'Elige qué hacer con esa pieza.'];
        }
        $note = trim((string) $note) ?: null;
        if (isset(Receipts::LABELS[$decision])) {
            return app(Receipts::class)->decide($case, $decision, $by, $note);
        }
        if ($decision === 'found') {
            $result = $this->arrive($case, $case->remaining(), false, $by, $note ?? 'apareció', 'found');
            if (!$result['ok']) {
                return $result;
            }
            $case->refresh();
        } elseif ($decision === 'wait') {
            $case->wait_until = now()->addDays(self::WAIT_DAYS);
        } else {
            $n = $case->remaining();
            $result = $this->review->resolve($case->warehouse_id, $case->product_id, $case->variant_id ? ProductVariant::find($case->variant_id) : null,
                $n, 'discard', ($decision === 'charge' ? 'Se descuenta a la agencia' : 'Pérdida') . ': '
                . ($case->order_id ? 'no volvió' : ($case->count_id ? 'faltó en el conteo' : 'faltó al recibir')) . ' (' . $this->sourceLabel($case) . ').');
            if (!$result['ok']) {
                return ['ok' => false, 'message' => $result['message']];
            }
            $case->status = $decision === 'charge' ? 'charged' : 'lost';
            if ($decision === 'charge') {
                // .206: se le descuenta del cierre semanal, al precio de venta (o el monto que puso el dueño)
                $charge = app(AgencyCharges::class)->create($case, $n, $amount, $by, $this->sourceLabel($case));
                $this->event($case, 'charged', 'Por descontar a la agencia: ' . $this->money((float) $charge->amount_usd) . ' (precio de venta).', $by, ['charge_id' => $charge->id]);
            }
        }
        $case->decision = $decision;
        $case->decided_at = now();
        $case->decided_by = $by;
        $case->decision_note = $note;
        $text = match ($decision) {
            'found' => 'El dueño: apareció, vuelve a la venta.',
            'lost' => 'El dueño: pérdida (sale del stock como merma).',
            'charge' => 'El dueño: se le descuenta a la agencia en su cierre.',
            'wait' => 'El dueño: esperar. Vuelve a preguntarle el ' . $this->when($case->wait_until) . '.',
        };
        $this->event($case, 'decided', $text . ($note && $decision !== 'found' ? " {$note}" : ''), $by);
        $case->save();

        return ['ok' => true, 'message' => self::DECISIONS[$decision] . ': listo.'];
    }

    /**
     * Cada 15 minutos: al cierre, el aviso de lo que falta; un día sin responder o el plazo extra vencido, "vencida"; y lo
     * vencido, un recordatorio cada hora mientras la agencia trabaja.
     *
     * @return array{due: int, late: int, reminded: int}
     */
    public function tick(): array
    {
        $out = ['due' => 0, 'late' => 0, 'reminded' => 0];
        if (!self::enabled()) {
            return $out;
        }
        $now = now();

        $due = CustodyCase::where('status', 'pending')->whereNull('overdue_notified_at')->where('due_at', '<=', $now)->get();
        foreach ($due->groupBy('agency_id') as $agencyId => $cases) {
            $this->notify((int) $agencyId, 'Piezas por devolver de hoy', 'Quedan ' . $cases->sum(fn ($c) => $c->remaining()) . ' pieza(s) por devolver: '
                . $this->list($cases) . '. Mañana, al abrir el sistema, te preguntamos por cada una.');
            foreach ($cases as $case) {
                $case->overdue_notified_at = $now;
                $this->event($case, 'due', 'Llegó el cierre de la agencia y la pieza no había vuelto: se le avisó.');
                $case->save();
            }
            $out['due'] += $cases->count();
        }

        $late = CustodyCase::where(fn ($q) => $q->where('status', 'pending')->where('due_at', '<', $now->copy()->subDay()))
            ->orWhere(fn ($q) => $q->where('status', 'extended')->where('extended_until', '<=', $now))->get();
        foreach ($late as $case) {
            $text = $case->status === 'pending' ? 'Pasó un día sin que la agencia respondiera por la pieza.' : 'Venció el plazo extra y la pieza no llegó.';
            $case->status = 'late';
            $case->late_at = $now;
            $this->event($case, 'late', $text);
            $case->save();
            $out['late']++;
        }

        $remind = CustodyCase::where('status', 'late')
            ->where(fn ($q) => $q->whereNull('last_reminder_at')->orWhere('last_reminder_at', '<=', $now->copy()->subMinutes(59)))->get();
        foreach ($remind->groupBy('agency_id') as $agencyId => $cases) {
            $agency = User::find($agencyId);
            if (!$agency || !$this->worksNow($agency, $now)) {
                continue;
            }
            $this->notify((int) $agencyId, 'Siguen sin llegar', $cases->sum(fn ($c) => $c->remaining()) . ' pieza(s) siguen sin volver: '
                . $this->list($cases) . '. Márcalas en «Por devolver» cuando lleguen.');
            foreach ($cases as $case) {
                $case->last_reminder_at = $now;
                $case->reminders++;
                $case->save();
            }
            $out['reminded'] += $cases->count();
        }

        return $out;
    }

    // ── Lo que se lee ──────────────────────────────────────────────────────────────────────────────────────────────

    /** La columna «Por devolver» del Kanban de una agencia: un pedido por tarjeta, con sus piezas. */
    public function forAgency(int $agencyId): array
    {
        return CustodyCase::where('agency_id', $agencyId)->whereIn('status', self::IN_COLUMN)->orderBy('due_at')->get()
            ->map(fn (CustodyCase $c) => $this->present($c))->values()->all();
    }

    /** La ventana del día siguiente: lo que venció ayer (o antes) y todavía no tiene respuesta. */
    public function morning(int $agencyId): array
    {
        $cases = CustodyCase::where('agency_id', $agencyId)->where('due_at', '<', now()->startOfDay())
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($w) => $w->where('status', 'late')->whereNull('no_reason')))
            ->orderBy('due_at')->get();
        $street = collect(app(HoldRelease::class)->streetOverdue())
            ->filter(fn ($o) => (int) Order::whereKey($o['id'])->value('agency_id') === $agencyId && $o['since_at'] < now()->startOfDay()->timestamp)
            ->values();
        // .224: con el motorizado anotado de cada pedido
        $riders = $street->isEmpty() ? collect() : Order::whereIn('id', $street->pluck('id')->all())->get()->pluck('rider_name', 'id');
        $street = $street->map(fn ($o) => $o + ['rider' => $riders[$o['id']] ?? null])->all();

        return ['pieces' => $cases->map(fn (CustodyCase $c) => $this->present($c))->values()->all(), 'street' => $street];
    }

    /** Lo que le toca al dueño: lo perdido en la calle, lo que tiene el cliente y lo vencido desde ayer. */
    public function needsOwner(): Collection
    {
        $today = now()->startOfDay();

        return CustodyCase::whereIn('status', self::OPEN)
            ->where(fn ($q) => $q->where('status', 'missing')->orWhere('no_reason', 'client_has')
                ->orWhere(fn ($w) => $w->where('status', 'late')->where('late_at', '<', $today)))
            ->where(fn ($q) => $q->whereNull('wait_until')->orWhere('wait_until', '<=', now()))
            ->orderBy('left_at')->get();
    }

    /** Para «Tu día»: cada pieza que le toca al dueño. */
    public function ownerFacts(): array
    {
        return $this->needsOwner()->whereIn('kind', self::RETURN_KINDS)->map(fn (CustodyCase $c) => $this->present($c))->values()->all();
    }

    /** Para «Pagar a las agencias»: por agencia, lo que no volvió (sin decidir, o descontado en los últimos 7 días). */
    public function unreturnedByAgency(): array
    {
        $cases = CustodyCase::where(fn ($q) => $q->whereIn('status', ['late', 'missing'])
            ->orWhere(fn ($w) => $w->where('status', 'charged')->where('decided_at', '>=', now()->subDays(7))))
            ->whereIn('kind', self::IN_REVIEW_KINDS)->get();
        $names = User::whereIn('id', $cases->pluck('agency_id')->unique()->all())->pluck('names', 'id');
        $out = [];
        foreach ($cases->groupBy('agency_id') as $agencyId => $group) {
            $charged = $group->where('status', 'charged');
            $open = $group->whereIn('status', ['late', 'missing']);
            $out[(string) ($names[$agencyId] ?? $agencyId)] = [
                'open' => $open->sum(fn ($c) => $c->remaining()),
                'open_value' => round($open->sum(fn ($c) => $c->remaining() * (float) $c->unit_cost_usd), 2),
                'charged' => $charged->sum(fn ($c) => $c->quantity - $c->quantity_back),
                'charged_value' => round($charged->sum(fn ($c) => ($c->quantity - $c->quantity_back) * (float) $c->unit_cost_usd), 2),
            ];
        }

        return $out;
    }

    /** Lo por devolver de cada almacén y producto ("almacén|producto" => piezas), para la tarjeta del producto. */
    public static function openByStock(): array
    {
        return CustodyCase::whereIn('status', self::OPEN)->whereIn('kind', self::IN_REVIEW_KINDS)->groupBy('warehouse_id', 'product_id')
            ->selectRaw('warehouse_id, product_id, SUM(quantity - quantity_back) AS n')->get()
            ->mapWithKeys(fn ($r) => ["{$r->warehouse_id}|{$r->product_id}" => (int) $r->n])->all();
    }

    /** Lo por devolver de un almacén, producto y talla (lo que «Revisar» no puede tocar). */
    public static function openFor(int $warehouseId, int $productId, ?int $variantId): int
    {
        return (int) CustodyCase::whereIn('status', self::OPEN)->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->whereIn('kind', ['return', 'transfer_short', 'purchase_short', 'count_short'])
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))
            ->sum(DB::raw('quantity - quantity_back'));
    }

    /** La pantalla del dueño «Piezas en la calle». */
    public function overview(?int $agencyId = null, ?string $search = null): array
    {
        $street = $this->streetPieces($agencyId);
        $open = CustodyCase::whereIn('status', self::OPEN)->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))->orderBy('due_at')->get();
        $owner = $this->needsOwner()->when($agencyId, fn ($c) => $c->where('agency_id', $agencyId));
        $history = CustodyCase::whereNotIn('status', self::OPEN)->where('updated_at', '>=', now()->subDays(30))
            ->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))
            ->when($search, fn ($q) => $q->whereIn('order_id', Order::where('name', 'like', '%' . ltrim($search, '#') . '%')->pluck('id')))
            ->orderByDesc('updated_at')->limit(200)->get();
        $overdue = $open->filter(fn ($c) => $c->status === 'late' || ($c->status === 'pending' && $c->due_at && $c->due_at->lt(now())));

        return [
            'scoreboard' => [
                'street' => array_sum(array_column($street, 'pieces')),
                'to_return' => $open->whereIn('kind', self::RETURN_KINDS)->sum(fn ($c) => $c->remaining()),
                'overdue' => $overdue->count(),
                'to_decide_value' => round($owner->sum(fn ($c) => $c->remaining() * (float) $c->unit_cost_usd), 2),
                'to_decide' => $owner->count(),
            ],
            'street' => $street,
            // Lo que ya le toca al dueño sale arriba, no también aquí
            'open' => $open->whereNotIn('id', $owner->pluck('id')->all())->map(fn ($c) => $this->present($c))->values()->all(),
            'to_decide' => $owner->map(fn ($c) => $this->present($c))->values()->all(),
            'history' => $history->map(fn ($c) => $this->present($c))->values()->all(),
            'agencies' => User::whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->orderBy('names')->get(['id', 'names'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->names])->all(),
        ];
    }

    /** El historial de una pieza: lo que pasó con el pedido y con la pieza, en orden. */
    public function history(CustodyCase $case): array
    {
        $statuses = DB::table('statuses')->pluck('description', 'id');
        $users = DB::table('users')->pluck('names', 'id');
        $from = ($case->left_at ?? $case->created_at)->copy()->subDays(2);
        $items = !$case->order_id ? [] : DB::table('order_tracking_comprehensive_logs')->where('order_id', $case->order_id)->where('created_at', '>=', $from)
            ->orderBy('created_at')->get(['to_status_id', 'user_id', 'created_at'])
            ->map(fn ($l) => ['at' => Carbon::parse($l->created_at)->format('Y-m-d H:i:s'),
                'text' => 'El pedido pasó a «' . ($statuses[$l->to_status_id] ?? '') . '»' . ($l->user_id ? ' (' . ($users[$l->user_id] ?? 'alguien') . ')' : ' (el sistema)') . '.'])
            ->all();
        foreach ($case->events ?? [] as $e) {
            $items[] = ['at' => $e['at'], 'text' => $e['text'] . (!empty($e['by']) && !str_contains($e['text'], 'dueño') ? ' (' . ($users[$e['by']] ?? 'alguien') . ')' : '')];
        }
        usort($items, fn ($a, $b) => $a['at'] <=> $b['at']);

        return array_map(fn ($i) => ['when' => $this->when(Carbon::parse($i['at'])), 'text' => $i['text']], $items);
    }

    /** Una pieza, como la leen las pantallas. */
    public function present(CustodyCase $c): array
    {
        $order = $c->order_id ? Order::with('client:id,first_name')->find($c->order_id, ['id', 'name', 'client_id']) : null;
        $deadline = $c->status === 'extended' ? $c->extended_until : $c->due_at;
        $partner = Receipts::swapPartner($c);

        return [
            'id' => (int) $c->id,
            'kind' => $c->kind,
            'order_id' => (int) $c->order_id,
            'order' => $order ? $order->number_label : $this->sourceLabel($c),
            // .204: lo que el dueño puede decidir de esta pieza, y la talla cambiada con la que se puede corregir
            'decisions' => array_map(fn ($d) => ['key' => $d, 'label' => self::DECISIONS[$d] ?? Receipts::LABELS[$d]],
                Receipts::DECISIONS[$c->kind] ?? array_keys(self::DECISIONS)),
            'transfer_id' => $c->transfer_id ? (int) $c->transfer_id : null,
            'purchase_id' => $c->purchase_id ? (int) $c->purchase_id : null,
            'swap_with' => $partner ? ['id' => (int) $partner->id, 'size' => $partner->variant_id ? (string) ProductVariant::whereKey($partner->variant_id)->value('title') : 'sin talla',
                'quantity' => $partner->remaining()] : null,
            'client' => (string) ($order?->client?->first_name ?? ''),
            'agency_id' => (int) $c->agency_id,
            'agency' => (string) (User::whereKey($c->agency_id)->value('names') ?? ''),
            'rider' => $c->rider_name, // .224: quién tenía la pieza al abrirse (null: «Sin motorizado anotado»)
            'product' => $this->pieceLabel($c->product_id, null),
            'size' => $c->variant_id ? (string) ProductVariant::whereKey($c->variant_id)->value('title') : null,
            'remaining' => $c->remaining(),
            'quantity' => (int) $c->quantity,
            'status' => $c->status,
            'why' => (string) $c->why,
            'left_at' => $c->left_at?->format('Y-m-d H:i:s'),
            'left' => $c->left_at ? $this->near($c->left_at) : null,
            'deadline' => $deadline ? $this->near($deadline) : null,
            'deadline_at' => $deadline?->format('Y-m-d H:i:s'),
            'overdue' => $c->status === 'late' || ($deadline !== null && $deadline->lt(now())),
            'no_reason' => $c->no_reason,
            'no_reason_label' => $c->no_reason ? self::REASONS[$c->no_reason] : null,
            'no_note' => $c->no_note,
            'reminders' => (int) $c->reminders,
            'decision' => $c->decision,
            'value' => round($c->remaining() * (float) $c->unit_cost_usd, 2),
            // .206: lo que se le descuenta a la agencia (al precio de venta), por defecto
            'sale_value' => round(max(1, $c->remaining()) * AgencyCharges::salePrice($c), 2),
            'unit_cost' => $c->unit_cost_usd,
            'confirmed' => $c->confirmed_at ? $this->when($c->confirmed_at) : null,
            'can_undo' => $c->confirmed_at !== null && $c->confirmed_at->gte(now()->subSeconds(self::UNDO_SECONDS)),
        ];
    }

    // ── Piezas sueltas ────────────────────────────────────────────────────────────────────────────────────────────

    /** Lo que está con los motorizados ahora: los pedidos de agencia en la calle con su pieza apartada. */
    private function streetPieces(?int $agencyId): array
    {
        $st = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('description', 'id');
        $orders = Order::whereIn('status_id', $st->keys()->all())->whereNotNull('agency_id')
            ->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))->get(); // .224: también el motorizado anotado
        if ($orders->isEmpty()) {
            return [];
        }
        $after = collect(app(HoldRelease::class)->streetOverdue())->pluck('id')->flip();
        $entered = DB::table('order_tracking_comprehensive_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->whereIn('l.order_id', $orders->pluck('id')->all())->whereColumn('l.to_status_id', 'o.status_id')
            ->groupBy('l.order_id')->selectRaw('l.order_id, MAX(l.created_at) AS at')->pluck('at', 'l.order_id');
        $names = User::whereIn('id', $orders->pluck('agency_id')->unique()->all())->pluck('names', 'id');
        $out = [];
        foreach ($orders as $order) {
            $held = app(OrderStock::class)->held($order)->filter(fn ($h) => $h['quantity'] > 0);
            $since = Carbon::parse($entered[$order->id] ?? $order->updated_at ?? now());
            $out[] = [
                'order_id' => (int) $order->id,
                'order' => $order->number_label,
                'agency' => (string) ($names[$order->agency_id] ?? ''),
                'rider' => $order->getAttribute('rider_name'), // .224
                'status' => (string) $st[$order->status_id],
                'pieces' => (int) $held->sum('quantity'),
                'products' => $held->map(fn ($h) => $this->pieceLabel($h['product_id'], $h['variant_id']) . ($h['quantity'] > 1 ? " ×{$h['quantity']}" : ''))->implode(', '),
                'since' => $this->when($since),
                'since_at' => $since->format('Y-m-d H:i:s'),
                'after_close' => isset($after[$order->id]),
            ];
        }
        usort($out, fn ($a, $b) => $a['since_at'] <=> $b['since_at']);

        return $out;
    }

    private function worksNow(User $agency, Carbon $now): bool
    {
        $schedule = WorkingHours::weekSchedule($agency);
        if ($schedule === null) {
            return WorkingHours::inHours($now, self::REMIND_HOURS[0], self::REMIND_HOURS[1]);
        }
        $hours = $schedule[$now->dayOfWeekIso] ?? null;

        return $hours !== null && WorkingHours::inHours($now, $hours[0], $hours[1]);
    }

    private function notify(int $agencyId, string $title, string $message): void
    {
        try {
            User::find($agencyId)?->notify(new CustodyReminderNotification($title, $message));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function list(Collection $cases): string
    {
        $names = Order::whereIn('id', $cases->pluck('order_id')->all())->pluck('name', 'id');
        $parts = $cases->take(5)->map(fn (CustodyCase $c) => '#' . ltrim((string) ($names[$c->order_id] ?? $c->order_id), '#')
            . ' ' . $this->pieceLabel($c->product_id, $c->variant_id));

        return $parts->implode(', ') . ($cases->count() > 5 ? ' y ' . ($cases->count() - 5) . ' más' : '');
    }

    private function event(CustodyCase $case, string $kind, string $text, ?int $by = null, array $extra = []): void
    {
        $events = $case->events ?? [];
        $events[] = ['at' => now()->format('Y-m-d H:i:s'), 'by' => $by, 'kind' => $kind, 'text' => $text] + $extra;
        $case->events = $events;
    }

    /** De dónde viene la pieza: "pedido #1234", "Traslado #45" o "Compra #12". */
    private function sourceLabel(CustodyCase $case): string
    {
        return match (true) {
            (bool) $case->transfer_id => "Traslado #{$case->transfer_id}",
            (bool) $case->purchase_id => "Compra #{$case->purchase_id}",
            (bool) $case->count_id => "Conteo #{$case->count_id}",
            default => 'pedido ' . (Order::find($case->order_id)?->number_label ?? "#{$case->order_id}"),
        };
    }

    /** "Comprimax (talla M)". Pública desde la .224 (la barra de la agencia, Inventory\RiderDebts). */
    public function pieceLabel(int $productId, ?int $variantId): string
    {
        $p = DB::table('products')->where('id', $productId)->first(['title', 'showable_name']);
        $name = trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$productId}")));
        $size = $variantId ? ProductVariant::whereKey($variantId)->value('title') : null;

        return $name . ($size ? " (talla {$size})" : '');
    }

    private function unitCost(int $productId): ?float
    {
        try {
            return PurchaseCost::for([$productId])->at($productId, now()->toDateString());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** "hoy 3:20 p. m.", "ayer…", "mañana…" o "05/12 3:20 p. m." (hora de Venezuela): lo que se lee de un vistazo. Pública desde la .224. */
    public function near(Carbon $at): string
    {
        $at = $at->copy()->setTimezone(config('app.timezone'));
        $time = $at->format('g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');

        return match (true) {
            $at->isToday() => "hoy {$time}",
            $at->isYesterday() => "ayer {$time}",
            $at->isTomorrow() => "mañana {$time}",
            default => $at->format('d/m') . " {$time}",
        };
    }

    /** "05/12 3:20 p. m." (hora de Venezuela). */
    private function when(?Carbon $at): string
    {
        if (!$at) {
            return '';
        }
        $at = $at->copy()->setTimezone(config('app.timezone'));

        return $at->format('d/m g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');
    }

    private function money(float $usd): string
    {
        return '$' . number_format($usd, 2, ',', '.');
    }
}

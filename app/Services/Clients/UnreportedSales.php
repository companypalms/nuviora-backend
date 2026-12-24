<?php

namespace App\Services\Clients;

use App\Constants\OrderStatus;
use App\Models\AgencyCharge;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Agencies\AgencyTrips;
use App\Services\Calendar\Calendar;
use App\Services\Finance\OrderEconomics;
use App\Services\Inventory\AgencyCharges;
use App\Services\Inventory\AgencyHolds;
use App\Services\Inventory\CustodyCases;
use App\Services\Payments\UndeliveredRefunds;
use App\Support\DbRetry;
use App\Support\SchemaCheck;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * CLIENTE · S5 «La venta no reportada se cobra» (estudio de la seguridad del inventario, pregunta 12 con las recomendadas;
 * dueño, 15/12/2026). Cuando el cliente tocó «Sí, me lo entregaron» (S4), al dueño le sale «Posible venta no reportada» en
 * «Piezas en la calle» y en «Tu día» (Seguridad del inventario), con sus pruebas y cuatro botones:
 * - «Cobrar la venta a la agencia»: con DOS señales (la respuesta del cliente más una: lo que encontró la líder —el capture, el
 *   nombre de quien lo entregó o la llamada—, la pieza que no volvió y ya venció su plazo, o el capture que mandó el cliente)
 *   o con una nota del dueño. Se descuenta de su cierre al precio de venta del pedido (el dueño puede cambiar el monto), una
 *   sola vez: si la pieza tampoco volvió y ya venció su plazo, su caso «Por devolver» se cierra con el mismo cobro (la que
 *   todavía está en su plazo sigue su camino, y si después se decide descontarla, va con este mismo cobro). Las carreras de
 *   esa salida se anulan solas; si la semana de una ya se aprobó, su precio se suma al cobro (sin borrar nada). La ventana
 *   muestra el monto con su desglose (venta + carreras ya aprobadas − lo ya cobrado por la pieza). La venta cobrada cuenta como
 *   venta (entregada) en las métricas y en las reglas de Meta, sin mover el stock (orders.unreported_sale_at).
 * - «Marcar entregado»: hay un pago a la empresa que la revisión de comprobantes frenó (la agencia no mintió). No se cobra.
 * - «Falsa alarma»: el cliente se confundió.
 * - «Esperar»: vuelve a preguntar en 2 días.
 * Nada se cobra solo (`NEGOCIO.md`, principio 16): siempre decide el dueño. Mientras el cierre no esté pagado, el cobro se puede
 * deshacer (en «Piezas en la calle» o en «Cierres de agencias»): vuelve a «por decidir» y sus carreras vuelven a pagarse. El
 * que también cerró la pieza que no volvió no se deshace (la pieza ya salió del stock con ese cobro).
 */
class UnreportedSales
{
    public const DECISIONS = ['charge' => 'Cobrar la venta a la agencia', 'delivered' => 'Marcar entregado', 'false_alarm' => 'Falsa alarma', 'wait' => 'Esperar'];
    public const WAIT_DAYS = 2;
    /** La nota del dueño que sirve de segunda señal. */
    public const NOTE_MIN = 10;

    public function __construct(private DeliveryQuestion $question, private AgencyTrips $trips)
    {
    }

    /** El precio de venta del pedido: sus productos (sin el envío). Si no tiene líneas con precio, su total. */
    public static function salePrice(int $orderId): float
    {
        $lines = (float) DB::table('order_products')->where('order_id', $orderId)->selectRaw('SUM(price * quantity) AS t')->value('t');

        return round($lines > 0 ? $lines : (float) DB::table('orders')->where('id', $orderId)->value('current_total_price'), 2);
    }

    /** Lo que ya se le cobró a la agencia por la pieza de ese pedido (sus casos «Por devolver»): no se cobra ni se retiene otra vez. */
    public static function alreadyCharged(int $orderId): float
    {
        if (!SchemaCheck::hasTable('custody_cases')) {
            return 0.0;
        }
        $cases = CustodyCase::where('order_id', $orderId)->whereIn('kind', CustodyCases::RETURN_KINDS)->pluck('id');

        return $cases->isEmpty() ? 0.0 : round((float) AgencyCharge::whereIn('custody_case_id', $cases)->where('kind', 'charge')
            ->whereIn('status', ['pending', 'applied'])->sum('amount_usd'), 2);
    }

    /** Los casos «Por devolver» que se cerraron con el cobro de una venta no reportada (ese cobro no se deshace). */
    public static function closedPieces(int $chargeId): Collection
    {
        $orderId = DB::table('agency_charges')->join('delivery_checks', 'delivery_checks.id', '=', 'agency_charges.delivery_check_id')
            ->where('agency_charges.id', $chargeId)->value('delivery_checks.order_id');
        if (!$orderId || !SchemaCheck::hasTable('custody_cases')) {
            return collect();
        }

        return CustodyCase::where('order_id', $orderId)->where('status', 'charged')->get()
            ->filter(fn (CustodyCase $c) => collect($c->events ?? [])->contains(fn ($e) => ($e['kind'] ?? null) === 'charged' && (int) ($e['charge_id'] ?? 0) === $chargeId))->values();
    }

    /**
     * El cobro vivo de la venta no reportada del pedido de esa pieza, si se cobró: cuando después se decide descontar la pieza,
     * va con ese mismo cobro (no se cobra dos veces). Lo usa CustodyCases::decide.
     */
    public static function saleChargeFor(CustodyCase $case): ?int
    {
        if (!$case->order_id || !SchemaCheck::hasTable('delivery_checks')) {
            return null;
        }
        $chargeId = DeliveryCheck::where('order_id', $case->order_id)->where('decision', 'charge')->whereNotNull('charge_id')->latest('id')->value('charge_id');

        return $chargeId && AgencyCharge::whereKey($chargeId)->whereIn('status', ['pending', 'applied'])->exists() ? (int) $chargeId : null;
    }

    /**
     * Lo que se le cobraría: el precio de venta del pedido + las carreras de esa salida de una semana ya aprobada − lo que ya se
     * le cobró por su pieza. La ventana del dueño lo muestra con su desglose (es lo mismo que se cobra si no lo cambia).
     * @return array{sale: float, trips: float, already: float, total: float}
     */
    public function suggestion(DeliveryCheck $c): array
    {
        $sale = self::salePrice((int) $c->order_id);
        $trips = round($this->tripsOf($c)[1]->sum(fn (AgencyTrip $t) => (float) $t->price_usd), 2);
        $already = self::alreadyCharged((int) $c->order_id);

        return ['sale' => $sale, 'trips' => $trips, 'already' => $already, 'total' => round(max(0, $sale + $trips - $already), 2)];
    }

    /** Lo que le toca decidir al dueño: las alarmas sin decidir y las de «Esperar» que ya vencieron. */
    public function pending(): Collection
    {
        if (!SchemaCheck::hasTable('delivery_checks')) {
            return collect();
        }

        return DeliveryCheck::whereNotNull('alarm_at')
            ->where(fn ($q) => $q->whereNull('decision')->orWhere(fn ($w) => $w->where('decision', 'wait')->where('wait_until', '<=', now())))
            ->orderBy('alarm_at')->get();
    }

    /** La pantalla del dueño («Piezas en la calle»): lo que decide, lo que espera y lo recuperado este mes. */
    public function forOwner(): array
    {
        if (!SchemaCheck::hasTable('delivery_checks')) {
            return ['items' => [], 'waiting' => [], 'charged' => [], 'recovered_month' => 0.0, 'charged_month' => 0];
        }
        $waiting = DeliveryCheck::whereNotNull('alarm_at')->where('decision', 'wait')->where('wait_until', '>', now())->orderBy('wait_until')->get();
        $charges = AgencyCharge::whereNotNull('delivery_check_id')->where('kind', 'charge')->whereIn('status', ['pending', 'applied'])
            ->where('created_at', '>=', now()->startOfMonth());

        return [
            'items' => $this->pending()->map(fn (DeliveryCheck $c) => $this->present($c))->values()->all(),
            'waiting' => $waiting->map(fn (DeliveryCheck $c) => $this->present($c))->values()->all(),
            // los cobros que todavía no se pagaron (se pueden deshacer), salvo el que también cerró la pieza
            'charged' => $this->undoable(),
            'recovered_month' => round((float) (clone $charges)->sum('amount_usd'), 2),
            'charged_month' => (clone $charges)->count(),
        ];
    }

    /** Para «Tu día» del dueño (Seguridad del inventario). */
    public function forCalendar(): array
    {
        return $this->pending()->map(function (DeliveryCheck $c) {
            $p = $this->question->presentAlarm($c);

            return ['order' => $p['order'], 'products' => $p['products'], 'agency' => $p['agency'], 'rider' => $p['rider'],
                'answered_at' => $p['answered_at'], 'leader' => $p['leader_finding_label'], 'sale_price' => self::salePrice((int) $c->order_id)];
        })->values()->all();
    }

    /** Los cobros de ventas no reportadas que todavía no se pagaron: el dueño los puede deshacer. */
    private function undoable(): array
    {
        $checks = DeliveryCheck::where('decision', 'charge')->whereNotNull('charge_id')->latest('decided_at')->limit(50)->get()->keyBy('charge_id');
        if ($checks->isEmpty()) {
            return [];
        }
        $names = User::whereIn('id', $checks->pluck('agency_id')->filter())->pluck('names', 'id');

        return AgencyCharge::whereIn('id', $checks->keys())->where('status', 'pending')->orderByDesc('id')->get()
            ->map(fn (AgencyCharge $ch) => [
                'charge_id' => (int) $ch->id,
                'order' => (string) (Order::whereKey($checks[$ch->id]->order_id)->value('name') ?? "#{$checks[$ch->id]->order_id}"),
                'agency' => $names[$checks[$ch->id]->agency_id] ?? null,
                'amount' => (float) $ch->amount_usd,
                'can_undo' => self::closedPieces((int) $ch->id)->isEmpty(),
            ])->values()->all();
    }

    /** Una posible venta no reportada con sus pruebas. */
    public function present(DeliveryCheck $c): array
    {
        $signals = $this->signals($c);

        return $this->question->presentAlarm($c) + [
            'signals' => $signals,
            'can_charge' => count($signals) >= 2,
            'sale_price' => self::salePrice((int) $c->order_id),
            'suggested' => $this->suggestion($c),
            'payments' => $this->companyPayments((int) $c->order_id),
            'can_deliver' => $this->hasCompanyPayment((int) $c->order_id),
            'decision' => $c->decision,
            'wait_until' => $c->wait_until ? Carbon::parse($c->wait_until)->setTimezone(config('app.timezone'))->format('d/m') : null,
        ];
    }

    /**
     * Las señales de que el cliente sí lo recibió: siempre su respuesta (el botón); además, lo que encontró la líder, la pieza
     * que no volvió y el capture o el documento que mandó después de la pregunta.
     * @return list<array{key: string, label: string}>
     */
    public function signals(DeliveryCheck $c): array
    {
        $out = [['key' => 'button', 'label' => 'El cliente tocó «Sí, me lo entregaron»' . ($c->answered_at ? ' el ' . Carbon::parse($c->answered_at)->setTimezone(config('app.timezone'))->format('d/m H:i') : '')]];
        if (in_array($c->leader_finding, DeliveryQuestion::STRONG_FINDINGS, true)) {
            $out[] = ['key' => 'leader', 'label' => 'La líder: ' . mb_strtolower(DeliveryQuestion::FINDINGS[$c->leader_finding])];
        }
        // Revisión: solo la pieza que ya venció su plazo (la que está en plazo puede venir en camino)
        if ($this->question->pieceOverdue($c)) {
            $out[] = ['key' => 'piece', 'label' => 'La pieza no volvió y ya se le venció el plazo a la agencia'];
        }
        // lo que mandó desde ese teléfono (aunque esté guardado en otro registro del mismo cliente). Revisión 2: solo en las 72
        // horas después de la pregunta (una foto de otra compra, semanas después, no es una señal de esta)
        if ($c->sent_at && DeliveryQuestion::clientMessages($c, true)->whereNotNull('media')->get()
            ->contains(fn (WhatsappMessage $m) => in_array($m->media['type'] ?? null, ['image', 'document'], true))) {
            $out[] = ['key' => 'media', 'label' => 'El cliente mandó una foto o un documento en los 3 días después de la pregunta'];
        }

        return $out;
    }

    /** Los pagos del pedido y cómo quedó la revisión de su comprobante (para «Marcar entregado»). */
    private function companyPayments(int $orderId): array
    {
        $payments = SchemaCheck::hasTable('order_payments') ? DB::table('order_payments')->where('order_id', $orderId)->get(['method', 'amount']) : collect();
        $checks = SchemaCheck::hasTable('receipt_checks') ? DB::table('receipt_checks')->where('order_id', $orderId)->pluck('status') : collect();

        return [
            'methods' => $payments->map(fn ($p) => $p->method . ' ' . number_format((float) $p->amount, 2))->values()->all(),
            'receipts' => $checks->count(),
            'receipt_status' => $checks->unique()->values()->all(),
        ];
    }

    private function hasCompanyPayment(int $orderId): bool
    {
        return (SchemaCheck::hasTable('receipt_checks') && DB::table('receipt_checks')->where('order_id', $orderId)->exists())
            || trim((string) DB::table('orders')->where('id', $orderId)->value('payment_receipt')) !== '';
    }

    /** El dueño decide. */
    public function decide(DeliveryCheck $c, string $decision, User $by, ?string $note = null, ?float $amount = null): array
    {
        if (!isset(self::DECISIONS[$decision])) {
            return ['ok' => false, 'message' => 'Elige qué hacer.'];
        }
        if (!$c->alarm_at) {
            return ['ok' => false, 'message' => 'Ese pedido no tiene una posible venta no reportada.'];
        }
        // Revisión: de a una decisión por pedido (doble clic, dos pestañas, el celular y la PC): se relee adentro del candado
        $result = Cache::lock("unreported-decide:{$c->id}", 30)->block(10, function () use ($c, $decision, $by, $note, $amount) {
            $c->refresh();
            if ($c->decision && $c->decision !== 'wait') {
                return ['ok' => false, 'message' => 'Eso ya está decidido.'];
            }
            $note = trim((string) $note) ?: null;
            // 23/12/2026: ya se le devolvió el dinero al cliente: si se cobra la venta, esa devolución le restaría a una venta que sí hubo
            if (in_array($decision, ['charge', 'delivered'], true) && UndeliveredRefunds::live((int) $c->order_id)->isNotEmpty()) {
                return ['ok' => false, 'message' => 'A este cliente ya se le devolvió dinero. Si de verdad recibió el producto, anula primero la devolución en el pedido.'];
            }

            return match ($decision) {
                'charge' => $this->charge($c, $by, $note, $amount),
                'delivered' => $this->hasCompanyPayment((int) $c->order_id)
                    ? $this->close($c, 'delivered', $by, $note, 'Listo: no se le cobra a la agencia. Falta un paso: abre el pedido y pásalo a «Entregado» (como Admin), con su comprobante.')
                    : ['ok' => false, 'message' => 'Este pedido no tiene ningún comprobante de un pago a la empresa: usa «Cobrar la venta a la agencia» o «Falsa alarma».'],
                'false_alarm' => $this->close($c, 'false_alarm', $by, $note, 'Listo: falsa alarma. No se le cobra a la agencia.'),
                'wait' => $this->close($c, 'wait', $by, $note, 'Listo: te lo vuelvo a preguntar el ' . now()->addDays(self::WAIT_DAYS)->format('d/m') . '.'),
            };
        });
        if ($result['ok']) {
            app(AgencyHolds::class)->syncAgency((int) $c->agency_id);
            Calendar::forgetToday(); // cierre de la .229: «Seguridad del inventario: N por decidir» baja al momento, como con las alarmas
        }

        return $result;
    }

    private function close(DeliveryCheck $c, string $decision, User $by, ?string $note, string $message): array
    {
        $c->update(['decision' => $decision, 'decided_at' => now(), 'decided_by' => $by->id, 'decision_note' => $note ? mb_substr($note, 0, 500) : null,
            'wait_until' => $decision === 'wait' ? now()->addDays(self::WAIT_DAYS) : null]);

        return ['ok' => true, 'message' => $message];
    }

    /** «Cobrar la venta a la agencia». */
    private function charge(DeliveryCheck $c, User $by, ?string $note, ?float $amount): array
    {
        if (!$c->agency_id) {
            return ['ok' => false, 'message' => 'Ese pedido no tiene agencia: no hay a quién cobrarle.'];
        }
        if (count($this->signals($c)) < 2 && mb_strlen((string) $note) < self::NOTE_MIN) {
            return ['ok' => false, 'message' => 'Hace falta una segunda señal además de la respuesta del cliente (lo que encontró la líder, la pieza que no volvió o el capture del cliente), o escribe tu nota con el porqué.'];
        }
        if ($amount !== null && $amount < 0) {
            return ['ok' => false, 'message' => 'El monto no puede ser negativo.'];
        }
        $order = Order::find($c->order_id);

        try {
            return $this->chargeNow($c, $by, $note, $amount, $order);
        } catch (DomainException $e) { // el cierre de esa semana se aprobó en ese instante
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function chargeNow(DeliveryCheck $c, User $by, ?string $note, ?float $amount, Order $order): array
    {
        $closureIds = $this->trips->closuresOfAll($this->liveTrips($c));

        return DB::transaction(function () use ($c, $by, $note, $amount, $order, $closureIds) {
            // Primero los cierres (AgencyTrips): lo que se lee después ya trae lo último
            AgencyWeeklyClosure::whereIn('id', $closureIds)->orderBy('id')->lockForUpdate()->get(['id']);
            // El monto (si el dueño no lo cambió): venta + carreras de una semana ya aprobada − lo ya descontado por la pieza
            $suggested = $this->suggestion($c);
            $tripsPrice = $suggested['trips'];
            $total = round($amount ?? $suggested['total'], 2);
            // Las carreras de esa salida: se anulan; las de una semana ya aprobada se suman al cobro
            [$voided] = $this->tripsOf($c);
            $c->update(['voided_trips' => $voided->pluck('id')->all()]); // antes: así, su fila del cierre queda en $0 sin volver a preguntar
            foreach ($voided as $trip) {
                $this->trips->void($trip, $by->id, "Venta no reportada de {$order->name}: el cliente dijo que se lo entregaron");
            }
            $cases = SchemaCheck::hasTable('custody_cases') ? CustodyCase::where('order_id', $c->order_id)->whereIn('kind', CustodyCases::RETURN_KINDS)->get() : collect();
            $date = Carbon::parse($c->left_at ?? $c->triggered_at)->setTimezone(config('app.timezone'))->format('d/m');
            $main = DB::table('order_products')->where('order_id', $c->order_id)->orderByDesc('price')->first(['product_id', 'variant_id']);
            $charge = AgencyCharge::create([
                'agency_id' => $c->agency_id, 'delivery_check_id' => $c->id, 'kind' => 'charge',
                'product_id' => $main?->product_id, 'variant_id' => $main?->variant_id,
                'quantity' => max(1, (int) DB::table('order_products')->where('order_id', $c->order_id)->sum('quantity')),
                'amount_usd' => $total,
                // Lo que ve la agencia en su cierre: el pedido, la fecha y «Se comprobó la entrega» (no de dónde salió la prueba)
                'description' => mb_substr("Venta no reportada: pedido {$order->name} del {$date} · Se comprobó la entrega", 0, 300),
                'status' => 'pending', 'created_by' => $by->id,
            ]);
            // Si la pieza tampoco volvió y ya venció su plazo, su caso se cierra con este mismo cobro. La que todavía está en su
            // plazo sigue su camino (si llega, se recibe; si después se decide descontarla, va con este cobro: saleChargeFor)
            foreach ($cases->filter(fn (CustodyCase $k) => AgencyHolds::isOverdue($k)) as $case) {
                app(CustodyCases::class)->decide($case, 'charge', $by->id, 'Venta no reportada: se cobra con la venta.', null, $charge->id);
            }
            $c->update(['decision' => 'charge', 'decided_at' => now(), 'decided_by' => $by->id, 'decision_note' => $note ? mb_substr($note, 0, 500) : null,
                'wait_until' => null, 'charge_id' => $charge->id, 'voided_trips' => $voided->pluck('id')->all()]);
            // La venta cobrada cuenta como venta (entregada) en las métricas y en las reglas de Meta, sin mover el stock
            if (SchemaCheck::hasColumn('orders', 'unreported_sale_at')) {
                DB::table('orders')->where('id', $c->order_id)->update(['unreported_sale_at' => now()]);
                OrderEconomics::markStale((int) $c->order_id);
            }
            // sin el monto (el historial se ve en más lugares que el cierre)
            $this->log($c, $order, 'Venta no reportada: se le cobra a la agencia en su cierre.', $by->id);
            app(AgencyCharges::class)->resync((int) $c->agency_id);

            return ['ok' => true, 'message' => 'Listo: se le descuenta a la agencia $' . number_format($total, 2) . ' en su cierre'
                . ($voided->isNotEmpty() ? ', y se anularon ' . $voided->count() . ' carrera(s) de esa salida' : '')
                . ($tripsPrice > 0 ? '. Incluye $' . number_format($tripsPrice, 2) . ' de carreras de una semana ya aprobada' : '') . '.'];
        });
    }

    /**
     * Las carreras del pedido desde esa salida: [las que se anulan, las de una semana que ya se aprobó (se suman al cobro)].
     * @return array{0: Collection<int, AgencyTrip>, 1: Collection<int, AgencyTrip>}
     */
    private function tripsOf(DeliveryCheck $c): array
    {
        $trips = $this->liveTrips($c);
        $blocked = $this->trips->blocked($trips); // también la que se cobró en el cierre de otra semana

        return [$trips->reject(fn (AgencyTrip $t) => isset($blocked[$t->id]))->values(), $trips->filter(fn (AgencyTrip $t) => isset($blocked[$t->id]))->values()];
    }

    /** Las carreras vivas del pedido desde esa salida. @return Collection<int, AgencyTrip> */
    private function liveTrips(DeliveryCheck $c): Collection
    {
        return !SchemaCheck::hasTable('agency_trips') ? collect() : AgencyTrip::where('order_id', $c->order_id)->whereNull('voided_at')
            ->when($c->left_at, fn ($q) => $q->where(fn ($w) => $w->whereNull('started_at')->orWhere('started_at', '>=', Carbon::parse($c->left_at)->subMinute())))->get();
    }

    /** Deshacer el cobro (se deshizo su descuento antes de pagar el cierre): vuelve a «por decidir» y sus carreras se pagan otra vez. */
    /** Los cierres que toca deshacer ese cobro: el de cada carrera que se anuló. @return int[] */
    public function closuresToUndo(int $checkId): array
    {
        return $this->trips->closuresOfAll(AgencyTrip::whereIn('id', (array) DeliveryCheck::find($checkId)?->voided_trips)->get());
    }

    public function undo(int $checkId, int $by): void
    {
        $c = DeliveryCheck::find($checkId);
        if (!$c || $c->decision !== 'charge') {
            return;
        }
        $back = collect();
        foreach (AgencyTrip::whereIn('id', (array) $c->voided_trips)->whereNotNull('voided_at')->get() as $trip) {
            // Si iba en una carrera de encomiendas y ese cierre ya se aprobó, no vuelve: su parte ya la llevan las demás
            if ($this->trips->revive($trip)) {
                $back->push($trip);
            }
        }
        // Ese cierre ya decidió no pagarla: vuelve al pedido, pero ahí no se le paga
        $late = $this->trips->blocked($back) !== [];
        $c->update(['decision' => null, 'decided_at' => null, 'decided_by' => null, 'charge_id' => null, 'voided_trips' => null]);
        if (SchemaCheck::hasColumn('orders', 'unreported_sale_at')) {
            DB::table('orders')->where('id', $c->order_id)->update(['unreported_sale_at' => null]);
            OrderEconomics::markStale((int) $c->order_id);
        }
        $order = Order::find($c->order_id);
        if ($order) {
            $this->log($c, $order, 'Se deshizo el cobro de la venta no reportada: vuelve a estar por decidir.'
                . ($late ? ' El cierre de esa semana ya está aprobado: ahí esa carrera no se le paga a la agencia.' : ''), $by);
        }
        DB::afterCommit(fn () => Calendar::forgetToday()); // vuelve a «Seguridad del inventario» al momento
    }

    /** Queda en el historial del pedido (la agencia no ve los pedidos cancelados; los rechazados sí: el texto no dice de dónde salió). */
    private function log(DeliveryCheck $c, Order $order, string $text, int $by): void
    {
        try {
            OrderActivityLog::create(['order_id' => $order->id, 'user_id' => $by, 'action' => 'unreported_sale', 'description' => $text,
                'properties' => ['delivery_check_id' => $c->id]]);
        } catch (\Throwable $e) {
            if (DbRetry::undidTransaction($e)) {
                throw $e;
            }
            report($e);
        }
    }

    /** Si la venta no reportada de un pedido se cobró (cuenta como entregada). */
    public static function charged(Order $order): bool
    {
        return SchemaCheck::hasColumn('orders', 'unreported_sale_at') && $order->getAttribute('unreported_sale_at') !== null;
    }
}

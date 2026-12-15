<?php

namespace App\Services\Clients;

use App\Constants\OrderStatus;
use App\Models\AgencyCharge;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Models\Earning;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Agencies\AgencyTrips;
use App\Services\Finance\OrderEconomics;
use App\Services\Inventory\AgencyCharges;
use App\Services\Inventory\AgencyHolds;
use App\Services\Inventory\CustodyCases;
use App\Support\SchemaCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CLIENTE · S5 «La venta no reportada se cobra» (estudio de la seguridad del inventario, pregunta 12 con las recomendadas;
 * dueño, 15/12/2026). Cuando el cliente tocó «Sí, me lo entregaron» (S4), al dueño le sale «Posible venta no reportada» en
 * «Piezas en la calle» y en «Tu día» (Seguridad del inventario), con sus pruebas y cuatro botones:
 * - «Cobrar la venta a la agencia»: con DOS señales (la respuesta del cliente más una: lo que encontró la líder —el capture, el
 *   nombre de quien lo entregó o la llamada—, la pieza que no volvió o el capture que mandó el cliente) o con una nota del
 *   dueño. Se descuenta de su cierre al precio de venta del pedido (el dueño puede cambiar el monto), una sola vez: si la pieza
 *   tampoco volvió, su caso «Por devolver» se cierra con el mismo cobro. Las carreras de esa salida se anulan solas; si la
 *   semana de una ya se aprobó, su precio se suma al cobro (sin borrar nada). La venta cobrada cuenta como venta (entregada)
 *   en las métricas y en las reglas de Meta, sin mover el stock (orders.unreported_sale_at).
 * - «Marcar entregado»: hay un pago a la empresa que la revisión de comprobantes frenó (la agencia no mintió). No se cobra.
 * - «Falsa alarma»: el cliente se confundió.
 * - «Esperar»: vuelve a preguntar en 2 días.
 * Nada se cobra solo (`NEGOCIO.md`, principio 16): siempre decide el dueño. Mientras el cierre no esté pagado, el cobro se puede
 * deshacer (en «Cierres de agencias»): vuelve a «por decidir» y sus carreras vuelven a pagarse.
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
            return ['items' => [], 'waiting' => [], 'recovered_month' => 0.0, 'charged_month' => 0];
        }
        $waiting = DeliveryCheck::whereNotNull('alarm_at')->where('decision', 'wait')->where('wait_until', '>', now())->orderBy('wait_until')->get();
        $charges = AgencyCharge::whereNotNull('delivery_check_id')->where('kind', 'charge')->whereIn('status', ['pending', 'applied'])
            ->where('created_at', '>=', now()->startOfMonth());

        return [
            'items' => $this->pending()->map(fn (DeliveryCheck $c) => $this->present($c))->values()->all(),
            'waiting' => $waiting->map(fn (DeliveryCheck $c) => $this->present($c))->values()->all(),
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

    /** Una posible venta no reportada con sus pruebas. */
    public function present(DeliveryCheck $c): array
    {
        $signals = $this->signals($c);

        return $this->question->presentAlarm($c) + [
            'signals' => $signals,
            'can_charge' => count($signals) >= 2,
            'sale_price' => self::salePrice((int) $c->order_id),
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
        if ($this->question->pieceBack($c) === false) {
            $out[] = ['key' => 'piece', 'label' => 'La pieza no ha vuelto a la agencia'];
        }
        $order = Order::find($c->order_id);
        if ($order && $c->sent_at && WhatsappMessage::where('client_id', $order->client_id)->where('is_from_client', true)->where('sent_at', '>=', $c->sent_at)
            ->whereNotNull('media')->get()->contains(fn (WhatsappMessage $m) => in_array($m->media['type'] ?? null, ['image', 'document'], true))) {
            $out[] = ['key' => 'media', 'label' => 'El cliente mandó una foto o un documento después de la pregunta'];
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
        if ($c->decision && $c->decision !== 'wait') {
            return ['ok' => false, 'message' => 'Eso ya está decidido.'];
        }
        $note = trim((string) $note) ?: null;
        $result = match ($decision) {
            'charge' => $this->charge($c, $by, $note, $amount),
            'delivered' => $this->hasCompanyPayment((int) $c->order_id)
                ? $this->close($c, 'delivered', $by, $note, 'Listo: no se le cobra a la agencia. Ahora pásalo a «Entregado» desde el pedido (como Admin), con su comprobante.')
                : ['ok' => false, 'message' => 'Este pedido no tiene ningún comprobante de un pago a la empresa: usa «Cobrar la venta a la agencia» o «Falsa alarma».'],
            'false_alarm' => $this->close($c, 'false_alarm', $by, $note, 'Listo: falsa alarma. No se le cobra a la agencia.'),
            'wait' => $this->close($c, 'wait', $by, $note, 'Listo: te lo vuelvo a preguntar el ' . now()->addDays(self::WAIT_DAYS)->format('d/m') . '.'),
        };
        if ($result['ok']) {
            app(AgencyHolds::class)->syncAgency((int) $c->agency_id);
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

        return DB::transaction(function () use ($c, $by, $note, $amount, $order) {
            // Las carreras de esa salida: se anulan; las de una semana ya aprobada se suman al cobro
            [$voided, $approved] = $this->tripsOf($c);
            foreach ($voided as $trip) {
                $this->trips->void($trip, $by->id, "Venta no reportada de {$order->name}: el cliente dijo que se lo entregaron");
            }
            $tripsPrice = round($approved->sum(fn (AgencyTrip $t) => (float) $t->price_usd), 2);
            // Lo que ya se le descontó por la pieza de este pedido no se cobra otra vez
            $cases = SchemaCheck::hasTable('custody_cases') ? CustodyCase::where('order_id', $c->order_id)->whereIn('kind', CustodyCases::RETURN_KINDS)->get() : collect();
            $already = $cases->isEmpty() ? 0.0 : round((float) AgencyCharge::whereIn('custody_case_id', $cases->pluck('id'))->where('kind', 'charge')
                ->whereIn('status', ['pending', 'applied'])->sum('amount_usd'), 2);
            $total = round($amount ?? max(0, self::salePrice((int) $c->order_id) + $tripsPrice - $already), 2);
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
            // Si la pieza tampoco volvió, su caso se cierra con este mismo cobro
            foreach ($cases->whereIn('status', CustodyCases::OPEN) as $case) {
                app(CustodyCases::class)->decide($case, 'charge', $by->id, 'Venta no reportada: se cobra con la venta.', null, $charge->id);
            }
            $c->update(['decision' => 'charge', 'decided_at' => now(), 'decided_by' => $by->id, 'decision_note' => $note ? mb_substr($note, 0, 500) : null,
                'wait_until' => null, 'charge_id' => $charge->id, 'voided_trips' => $voided->pluck('id')->all()]);
            // La venta cobrada cuenta como venta (entregada) en las métricas y en las reglas de Meta, sin mover el stock
            if (SchemaCheck::hasColumn('orders', 'unreported_sale_at')) {
                DB::table('orders')->where('id', $c->order_id)->update(['unreported_sale_at' => now()]);
                OrderEconomics::markStale((int) $c->order_id);
            }
            $this->log($c, $order, "Venta no reportada: se le cobra a la agencia ($" . number_format($total, 2) . ').', $by->id);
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
        if (!SchemaCheck::hasTable('agency_trips')) {
            return [collect(), collect()];
        }
        $trips = AgencyTrip::where('order_id', $c->order_id)->whereNull('voided_at')
            ->when($c->left_at, fn ($q) => $q->where(fn ($w) => $w->whereNull('started_at')->orWhere('started_at', '>=', Carbon::parse($c->left_at)->subMinute())))->get();
        $approved = $trips->filter(fn (AgencyTrip $t) => SchemaCheck::hasTable('agency_weekly_closures') && AgencyWeeklyClosure::where('agency_id', $t->agency_id)
            ->whereIn('status', [AgencyWeeklyClosure::READY, AgencyWeeklyClosure::PAID])
            ->whereDate('period_start', '<=', $t->trip_date)->whereDate('period_end', '>=', $t->trip_date)->exists())->values();

        return [$trips->reject(fn (AgencyTrip $t) => $approved->contains('id', $t->id))->values(), $approved];
    }

    /** Deshacer el cobro (se deshizo su descuento antes de pagar el cierre): vuelve a «por decidir» y sus carreras se pagan otra vez. */
    public function undo(int $checkId, int $by): void
    {
        $c = DeliveryCheck::find($checkId);
        if (!$c || $c->decision !== 'charge') {
            return;
        }
        foreach (AgencyTrip::whereIn('id', (array) $c->voided_trips)->whereNotNull('voided_at')->get() as $trip) {
            $earning = Earning::create(['order_id' => $trip->order_id, 'user_id' => $trip->agency_id, 'role_type' => 'agencia',
                'amount_usd' => (float) $trip->price_usd, 'currency' => 'USD', 'rate' => 1, 'earning_date' => $trip->trip_date]);
            $trip->update(['voided_at' => null, 'voided_by' => null, 'void_reason' => null, 'earning_id' => $earning->id]);
        }
        $c->update(['decision' => null, 'decided_at' => null, 'decided_by' => null, 'charge_id' => null, 'voided_trips' => null]);
        if (SchemaCheck::hasColumn('orders', 'unreported_sale_at')) {
            DB::table('orders')->where('id', $c->order_id)->update(['unreported_sale_at' => null]);
            OrderEconomics::markStale((int) $c->order_id);
        }
        $order = Order::find($c->order_id);
        if ($order) {
            $this->log($c, $order, 'Se deshizo el cobro de la venta no reportada: vuelve a estar por decidir.', $by);
        }
    }

    /** Queda en el historial del pedido (la agencia no ve los pedidos cancelados; los rechazados sí: el texto no dice de dónde salió). */
    private function log(DeliveryCheck $c, Order $order, string $text, int $by): void
    {
        try {
            OrderActivityLog::create(['order_id' => $order->id, 'user_id' => $by, 'action' => 'unreported_sale', 'description' => $text,
                'properties' => ['delivery_check_id' => $c->id]]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Si la venta no reportada de un pedido se cobró (cuenta como entregada). */
    public static function charged(Order $order): bool
    {
        return SchemaCheck::hasColumn('orders', 'unreported_sale_at') && $order->getAttribute('unreported_sale_at') !== null;
    }
}

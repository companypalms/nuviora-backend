<?php

namespace App\Services\Reconciliation;

use App\Models\BankStatementRow;
use App\Models\CompanyAccount;
use App\Models\Order;
use App\Models\PaymentReceipt;
use App\Models\ReceiptCheck;
use App\Models\ReconciliationDay;
use App\Models\ReconciliationItem;
use App\Services\Calendar\Calendar;
use App\Services\Payments\ReceiptChecker;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Arma la conciliación de un día (documento de Fran del 2026-10-06, Módulo 1):
 * - §12: los pagos digitales registrados ese día, que son los comprobantes digitales subidos ese día que el sistema
 *   aceptó (cuadran, cuadran con advertencia o los aprobó el administrador). El efectivo no entra (§22) y un
 *   comprobante repetido en la misma orden cuenta una vez.
 * - §12 y §13: de ellos sale qué extractos hacen falta: los de las cuentas que recibieron pagos, y ninguno más.
 * - §14: cada fecha es una conciliación aparte, que queda hasta completarse.
 * - §3 y §11: cada pago guarda una copia de sus datos, que queda aunque después se borre el comprobante.
 * - .244 (dinero-8): un comprobante de un día pasado que se aprueba a mano o se lee otra vez pone al día su día
 *   (refreshForReceipt), además del comando de las 06:00 y de abrir el día. Cada pago de la orden queda una sola vez en el día,
 *   aunque su comprobante cambie de estado después de buscarlo (oncePerPayment).
 */
class DayBuilder
{
    public const DIGITAL = ['pago_movil', 'transferencia', 'binance', 'zinli', 'zelle', 'paypal'];

    public function __construct(private StatementMatcher $matcher)
    {
    }

    /** Arma o pone al día la conciliación de esa fecha. Null si ese día no hubo pagos digitales. */
    public function build(CarbonInterface $date): ?ReconciliationDay
    {
        $date = Carbon::parse($date->toDateString());
        $receipts = PaymentReceipt::whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->whereHas('order')->with(['check', 'order.client', 'order.payments'])->orderBy('id')->get();
        $wanted = $this->paymentsOf($receipts);

        $day = ReconciliationDay::whereDate('date', $date)->first();
        if (!$day && !$wanted) {
            return null;
        }
        $day ??= ReconciliationDay::create(['date' => $date->toDateString(), 'status' => ReconciliationDay::PENDING]);

        $existing = $day->items()->get()->keyBy(fn (ReconciliationItem $i) => $this->key($i));
        $wanted = $this->oncePerPayment($wanted, $existing);
        foreach ($wanted as $key => $attributes) {
            $item = $existing->get($key);
            if (!$item) {
                $day->items()->create($attributes);
            } elseif ($item->status === ReconciliationItem::PENDING) {
                $item->update($attributes); // todavía no se buscó: vale la última lectura del comprobante
            }
        }
        // Lo que dejó de ser un pago aceptado (p. ej. ahora no cuadra) y todavía no se buscó, sale; también el pago sin datos
        // que ya se buscó (sin encontrarlo, porque no tenía con qué) si ahora llegan sus datos, y nadie lo resolvió a mano. Si se
        // borró el comprobante, el pago queda con sus datos (§11).
        foreach ($existing as $key => $item) {
            if (!isset($wanted[$key]) && ($item->status === ReconciliationItem::PENDING || $this->nowWithData($item, $wanted))
                && $item->payment_receipt_id && PaymentReceipt::whereKey($item->payment_receipt_id)->exists()) {
                $item->delete();
            }
        }

        if ($day->statements()->current()->exists()) {
            $this->matcher->matchDay($day);
        }
        $this->refreshStatus($day);

        return $day->fresh();
    }

    /**
     * .244 (dinero-8, dueño 14/12/2026): pone al día la conciliación del día de un comprobante que se acaba de aprobar a
     * mano o de leer otra vez, para que un pago aceptado tarde no quede nunca fuera de la conciliación ni de la caja. Solo si
     * el comprobante es de un día ya pasado (el de hoy lo arma el comando de mañana a las 06:00) y no es de antes del primer
     * día de conciliación que existe (no crea días viejos que pidan extractos de hace meses). build() hace lo demás: crea el
     * día si no existía, suma el pago y, si estaba «Completada» y el pago queda sin conciliar, la deja otra vez pendiente; lo
     * que el Admin ya resolvió no se toca. Null si no hizo nada.
     */
    public function refreshForReceipt(?PaymentReceipt $receipt): ?ReconciliationDay
    {
        if (!$receipt?->created_at) {
            return null;
        }
        $date = Carbon::parse($receipt->created_at)->timezone(config('app.timezone'))->startOfDay();
        if ($date->gte(Carbon::today())) {
            return null;
        }
        $first = ReconciliationDay::min('date');
        if ($first === null || $date->lt(Carbon::parse($first)->startOfDay())) {
            return null;
        }
        // reconciliation_days.date es único: dos aprobaciones a la vez no crean el mismo día
        $day = Cache::lock('reconciliation-day:' . $date->toDateString(), 30)->block(10, fn () => $this->build($date));
        Calendar::forgetToday();

        return $day;
    }

    /**
     * Los extractos que hacen falta (§12 y §13): los de las cuentas que recibieron pagos ese día. Si de un pago no se
     * sabe la cuenta, los de todas las cuentas activas de su método. Con $open, solo los de pagos sin resolver: lo que el
     * administrador ya resolvió a mano no necesita extracto. `.115`: si un pago en bolívares no apareció en su banco,
     * también los de los otros bancos en bolívares, para buscarlo ahí.
     * @return Collection<int, int> ids de statement_sources
     */
    public function neededSources(ReconciliationDay $day, bool $open = false): Collection
    {
        $query = $day->items();
        if ($open) {
            $query->whereNotIn('status', ReconciliationItem::RESOLVED);
        }
        $items = $query->get(['statement_source_id', 'method', 'status']);
        $unknownMethods = $items->whereNull('statement_source_id')->pluck('method')->unique();
        $missingBs = $items->contains(fn ($i) => in_array($i->method, StatementMatcher::BS, true) && in_array($i->status, ReconciliationItem::UNMATCHED, true));

        return $items->pluck('statement_source_id')->filter()
            ->merge($unknownMethods->isEmpty() ? [] : CompanyAccount::whereIn('method', $unknownMethods)->where('is_active', true)
                ->whereNotNull('statement_source_id')->pluck('statement_source_id'))
            ->merge($missingBs ? $this->matcher->bsSources() : [])
            ->map(fn ($id) => (int) $id)->unique()->values();
    }

    /**
     * Completada si todos los pagos están conciliados o resueltos a mano (§25); si no, pendiente mientras falte el
     * extracto de algún pago sin resolver, y en revisión cuando solo quedan incidencias (§24).
     */
    public function refreshStatus(ReconciliationDay $day): void
    {
        $uploaded = $day->statements()->current()->pluck('statement_source_id')->map(fn ($id) => (int) $id);
        $open = $day->items()->whereNotIn('status', ReconciliationItem::RESOLVED)->exists();
        $status = !$open ? ReconciliationDay::COMPLETED
            : ($this->neededSources($day, true)->diff($uploaded)->isNotEmpty() ? ReconciliationDay::PENDING : ReconciliationDay::REVIEW);
        $day->forceFill([
            'status' => $status,
            'completed_at' => $status === ReconciliationDay::COMPLETED ? ($day->completed_at ?? now()) : null,
        ])->save();
    }

    /** Los pagos digitales de los comprobantes subidos ese día, por clave (ver key()). */
    private function paymentsOf(Collection $receipts): array
    {
        $accounts = CompanyAccount::whereNotNull('method')->get();
        $out = [];
        foreach ($receipts->groupBy('order_id') as $orderReceipts) {
            $order = $orderReceipts->first()->order;
            foreach ($orderReceipts as $receipt) {
                if ($receipt->check && $this->accepted($receipt->check) && !$this->repeated($receipt->check)) {
                    $out["check:{$receipt->check->id}"] = $this->fromCheck($receipt, $receipt->check, $order, $accounts);
                }
            }

            // Un método digital de la orden que no tiene un comprobante digital aceptado, pero sí uno de ese día que no se
            // pudo leer o que el administrador aprobó a mano: el pago está registrado, aunque no haya datos para buscarlo
            $unread = $orderReceipts->first(fn (PaymentReceipt $r) => !$r->check
                || in_array($r->check->status, [ReceiptCheck::PENDING, ReceiptCheck::ERROR], true)
                || ($r->check->isApproved() && !in_array($r->check->kind, self::DIGITAL, true)));
            if (!$unread) {
                continue;
            }
            $covered = ReceiptCheck::where('order_id', $order->id)->get()->filter(fn ($c) => $this->accepted($c))
                ->map(fn ($c) => $this->family($c->kind))->unique();
            foreach ($order->payments->pluck('method')->unique() as $method) {
                $kind = ReceiptChecker::METHOD_KIND[$method] ?? null;
                if (!in_array($kind, self::DIGITAL, true) || $covered->contains($this->family($kind))) {
                    continue;
                }
                $covered->push($this->family($kind));
                $out["receipt:{$unread->id}:{$this->family($kind)}"] = $this->withoutData($unread, $kind, $order, $accounts);
            }
        }

        return $out;
    }

    /**
     * .244 (revisión): cada pago de la orden queda una sola vez en el día, aunque su comprobante cambie de estado después
     * de buscarlo. Pasa con «Revisar otra vez» de uno ya conciliado: mientras se lee, o si la lectura falla, ya no está aceptado
     * y paymentsOf() pide su pago «sin datos»; sin esto, el mismo pago saldría conciliado y además «Pago no encontrado», el día
     * volvería a «Requiere revisión» y la caja lo contaría dos veces. Lo que ya está en el día no se toca. No se suma:
     * - un pago sin datos si el día ya tiene ese pago de la orden (misma familia) buscado o resuelto;
     * - un pago con datos si el administrador ya resolvió a mano el pago sin datos de esa orden (lo que decidió se queda, §20).
     */
    private function oncePerPayment(array $wanted, Collection $existing): array
    {
        $searched = $existing->reject(fn (ReconciliationItem $i) => $i->status === ReconciliationItem::PENDING);
        $manualWithoutData = $searched->whereNull('receipt_check_id')->whereIn('status', ReconciliationItem::MANUAL);

        return array_filter($wanted, fn (array $a, string $key) => $existing->has($key)
            || !$this->samePayment($a['receipt_check_id'] === null ? $searched : $manualWithoutData, $a), ARRAY_FILTER_USE_BOTH);
    }

    /** .244 (revisión): un pago sin datos que el sistema buscó y ahora llega con sus datos (un pago con datos de su orden). */
    private function nowWithData(ReconciliationItem $item, array $wanted): bool
    {
        return $item->receipt_check_id === null && !in_array($item->status, ReconciliationItem::MANUAL, true)
            && collect($wanted)->contains(fn (array $a) => $a['receipt_check_id'] !== null && $this->samePayment(collect([$item]), $a));
    }

    /** Si entre esas filas está el pago de esa orden y esa familia. */
    private function samePayment(Collection $items, array $attributes): bool
    {
        return $items->contains(fn (ReconciliationItem $i) => (int) $i->order_id === (int) $attributes['order_id']
            && $this->family($i->method) === $this->family($attributes['method']));
    }

    /** Un comprobante digital que el sistema da por recibido: cuadra, cuadra con advertencia o lo aprobó el administrador. */
    private function accepted(ReceiptCheck $check): bool
    {
        return in_array($check->kind, self::DIGITAL, true)
            && (in_array($check->status, [ReceiptCheck::OK, ReceiptCheck::WARNING], true) || $check->isApproved());
    }

    /** El mismo comprobante otra vez en la orden (misma referencia): cuenta una sola vez. */
    private function repeated(ReceiptCheck $check): bool
    {
        return self::isDuplicate($check);
    }

    /** Si el comprobante lleva el aviso de repetido o de «posible duplicado»: su pago no entra a la conciliación ni a la caja. */
    public static function isDuplicate(ReceiptCheck $check): bool
    {
        return collect($check->issues ?? [])->contains(fn ($i) => ($i['code'] ?? null) === 'duplicate' && $i['level'] === 'warning');
    }

    private function fromCheck(PaymentReceipt $receipt, ReceiptCheck $check, Order $order, Collection $accounts): array
    {
        $account = $check->company_account_id ? $accounts->firstWhere('id', $check->company_account_id) : $this->onlyAccount($accounts, $check->kind, $order);

        return [
            'receipt_check_id' => $check->id,
            'payment_receipt_id' => $receipt->id,
            'order_id' => $order->id,
            'order_name' => $order->name,
            'client_name' => $this->clientName($order),
            'method' => $check->kind,
            'currency' => $check->currency ?: $account?->currency,
            'amount' => $check->amount,
            'reference' => $check->reference,
            'reference_norm' => BankStatementRow::normalizeReference($check->reference),
            'paid_on' => $this->paidOn($check, $receipt),
            'company_account_id' => $account?->id,
            'statement_source_id' => $account?->statement_source_id,
        ];
    }

    private function withoutData(PaymentReceipt $receipt, string $kind, Order $order, Collection $accounts): array
    {
        $account = $this->onlyAccount($accounts, $kind, $order);

        return [
            'receipt_check_id' => null,
            'payment_receipt_id' => $receipt->id,
            'order_id' => $order->id,
            'order_name' => $order->name,
            'client_name' => $this->clientName($order),
            'method' => $kind,
            'currency' => $account?->currency,
            'amount' => null,
            'reference' => null,
            'reference_norm' => null,
            'paid_on' => null,
            'company_account_id' => $account?->id,
            'statement_source_id' => $account?->statement_source_id,
            'match_note' => 'El comprobante no tiene datos leídos para buscarlo en el extracto.',
        ];
    }

    /** La cuenta de la empresa a la que fue ese pago, como la va a poner la conciliación de su día, o null si no se sabe. */
    public function accountOf(ReceiptCheck $check, Order $order, string $kind): ?CompanyAccount
    {
        $accounts = CompanyAccount::whereNotNull('method')->get();

        return $check->company_account_id ? $accounts->firstWhere('id', $check->company_account_id) : $this->onlyAccount($accounts, $kind, $order);
    }

    /** Si el método tiene una sola cuenta activa, el pago fue a esa (§13). */
    /** La cuenta cuando el comprobante no la dice: la única activa del método o, con varias (`.60`), la de la orden. */
    private function onlyAccount(Collection $accounts, string $kind, ?Order $order = null): ?CompanyAccount
    {
        $active = $accounts->where('method', $kind)->where('is_active', true);
        if ($active->count() === 1) {
            return $active->first();
        }
        $own = $order?->payment_account_id ? $accounts->firstWhere('id', (int) $order->payment_account_id) : null;

        return $own && $own->method === $kind ? $own : null;
    }

    /** La fecha que dice el comprobante, si es razonable: hasta una semana antes de subirlo. */
    private function paidOn(ReceiptCheck $check, PaymentReceipt $receipt): ?string
    {
        $date = $check->extracted['fecha'] ?? null;
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $uploaded = Carbon::parse($receipt->created_at)->startOfDay();
        $paid = Carbon::parse($date);

        return $paid->between($uploaded->copy()->subDays(7), $uploaded->copy()->addDay()) ? $date : null;
    }

    private function clientName(Order $order): ?string
    {
        $name = trim(($order->client->first_name ?? '') . ' ' . ($order->client->last_name ?? ''));

        return $name !== '' ? mb_substr($name, 0, 160) : null;
    }

    private function family(?string $kind): ?string
    {
        return in_array($kind, ['pago_movil', 'transferencia'], true) ? 'bs' : $kind;
    }

    private function key(ReconciliationItem $item): string
    {
        return $item->receipt_check_id ? "check:{$item->receipt_check_id}" : "receipt:{$item->payment_receipt_id}:{$this->family($item->method)}";
    }
}

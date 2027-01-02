<?php

namespace App\Http\Controllers;

use App\Models\AccountPayable;
use App\Models\AgencyWeeklyClosure;
use App\Models\CashMovement;
use App\Models\CompanyAccount;
use App\Models\User;
use App\Services\Finance\AgencyCash;
use App\Services\Finance\OtherPayments;
use App\Models\AccountReceivable;
use App\Models\ReceivableCollection;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\FinancialTransaction as Tx;
use App\Models\Order;
use App\Constants\ReturnReasons;
use App\Models\OrderRefund;
use App\Models\ReconciliationItem;
use App\Models\RiderPayout;
use App\Models\ShippingFundTopup;
use App\Services\Finance\CashAccounts;
use App\Services\Finance\CashDashboard;
use App\Services\Finance\EstimatedAgencyDebts;
use App\Services\Finance\CashLedger;
use App\Services\Finance\CashMovements;
use App\Services\Finance\MissingAccounts;
use App\Services\Finance\ShippingFunds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Finanzas › Caja (Módulo 4 de Fran, entrega 3; §34 a §36, §42, §75, §76, R14). Solo el Admin (§81).
 * - Las cuentas con su saldo: el inicial (§36) más sus movimientos (§34: cuánto dinero existe y dónde está).
 * - Los movimientos, con su origen (§49: cada cifra se puede explicar).
 * - Las cuentas del Módulo 1 (una por método) y la cuenta de la caja a la que entra lo que llega por ellas (R14).
 */
class FinanceCashController extends Controller
{
    public function index(CashLedger $ledger, MissingAccounts $missing): JsonResponse
    {
        $start = CashLedger::startDate();
        $accounts = $ledger->balances();
        $active = $accounts->where('is_active', true);
        $own = $active->whereNotIn('kind', FinancialAccount::MANAGED);
        $usd = fn ($rows, string $field) => round($rows->sum(fn ($a) => CashLedger::toUsdNow((float) $a[$field], $a['currency']) ?? 0), 2);

        $unlinked = CompanyAccount::where('is_active', true)->whereNotNull('method')->whereNull('financial_account_id')->get(['id', 'name']);
        $withoutAccount = ReconciliationItem::whereNull('company_account_id')->where('status', '!=', ReconciliationItem::NOT_RECEIVED)
            ->whereHas('day', fn ($q) => $q->where('date', '>', $start))->count();

        return response()->json([
            'start_date' => $start,
            'binance_rate' => CashLedger::binanceRate(),
            'accounts' => $accounts->values(),
            'totals' => [
                'available_usd' => $usd($own, 'balance'),
                'agencies_usd' => $usd($active->where('kind', FinancialAccount::AGENCY_CASH), 'balance'),
                'shipping_funds_usd' => $usd($active->where('kind', FinancialAccount::SHIPPING_FUND), 'balance'),
                'pending_usd' => $usd($own, 'pending'),
                'not_found_usd' => $usd($accounts, 'not_found'),
                'not_found_count' => $accounts->sum('not_found_count'),
                'without_opening' => $active->whereNull('opening_balance')->count(),
            ],
            'company_accounts' => CompanyAccount::with('statementSource:id,name')->orderBy('name')->get()->map(fn (CompanyAccount $c) => [
                'id' => $c->id, 'name' => $c->name, 'method' => $c->method, 'method_label' => CompanyAccount::methods()[$c->method] ?? $c->method,
                'currency' => $c->currency, 'is_active' => $c->is_active, 'statement_source' => $c->statement_source_name,
                'financial_account_id' => $c->financial_account_id,
            ])->values(),
            'warnings' => [
                'unlinked' => $unlinked->pluck('name')->values(),
                'items_without_account' => $withoutAccount,
                'refunds_without_account' => $missing->refunds(),
                // .250 (dinero-9 y dinero-13): los vueltos de la empresa y los pagos a los repartidores propios que no salen
                // de ninguna cuenta: el Admin dice de cuál salieron
                'changes_without_account' => $missing->changes(),
                'rider_payouts_without_account' => $missing->riderPayouts(),
                // .251: el efectivo que entregó la caja del centro («Me lo entregaron») y no dice a qué cuenta entró
                'center_cash_without_account' => $missing->centerCash(),
            ],
            'kinds' => array_diff_key(FinancialAccount::KINDS, array_flip(FinancialAccount::MANAGED)),
            'currencies' => FinancialAccount::CURRENCIES,
            'transaction_kinds' => Tx::KIND_LABEL,
            'statuses' => Tx::STATUS_LABEL,
            'movement_kinds' => array_intersect_key(CashMovement::KIND_LABEL, array_flip(CashMovement::MANUAL)),
        ]);
    }

    /** §46: el tablero de la caja (y la tarjeta de Liquidez del Resumen, §48), con las entradas y salidas del período. */
    public function dashboard(Request $request, CashDashboard $dashboard): JsonResponse
    {
        $data = $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);

        return response()->json($dashboard->build($data['from'], $data['to']));
    }

    /** Los movimientos, del más nuevo al más viejo, con lo que entró y salió en el filtro. */
    public function transactions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_id' => 'nullable|integer|exists:financial_accounts,id',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'kind' => ['nullable', Rule::in(array_keys(Tx::KIND_LABEL))],
            'voided' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
        ]);
        $query = Tx::query()
            ->when($data['account_id'] ?? null, fn ($q, $id) => $q->where('financial_account_id', $id))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('occurred_on', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('occurred_on', '<=', $d))
            ->when($data['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when(!($data['voided'] ?? false), fn ($q) => $q->whereNull('voided_at'));

        $sum = (clone $query)->whereNull('voided_at')->whereIn('status', Tx::COUNTED)
            ->selectRaw('SUM(CASE WHEN amount_usd > 0 THEN amount_usd ELSE 0 END) AS inflow, SUM(CASE WHEN amount_usd < 0 THEN amount_usd ELSE 0 END) AS outflow')
            ->first();
        $page = $query->with(['account:id,name,currency', 'order:id,name'])->orderByDesc('occurred_on')->orderByDesc('id')->paginate(100);
        $movements = CashMovement::whereIn('id', collect($page->items())->where('source_type', 'cash_movement')->pluck('source_id'))->get()->keyBy('id');
        $funds = ShippingFunds::ready() ? ShippingFundTopup::whereIn('cash_movement_id', $movements->keys())->pluck('cash_movement_id')->all() : []; // se anulan en «Fondo de envíos»

        return response()->json([
            'inflow_usd' => round((float) ($sum->inflow ?? 0), 2),
            'outflow_usd' => round((float) ($sum->outflow ?? 0), 2),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'transactions' => collect($page->items())->map(fn (Tx $t) => [
                'id' => $t->id,
                'date' => $t->occurred_on->toDateString(),
                'account_id' => $t->financial_account_id,
                'account' => $t->account?->name,
                'kind' => $t->kind,
                'kind_label' => Tx::KIND_LABEL[$t->kind] ?? $t->kind,
                'description' => $t->description,
                'amount' => $t->amount,
                'currency' => $t->currency,
                'rate' => $t->rate,
                'amount_usd' => $t->amount_usd,
                'status' => $t->status,
                'status_label' => Tx::STATUS_LABEL[$t->status] ?? $t->status,
                'order_id' => $t->order_id,
                'order_name' => $t->order?->name,
                'source_type' => $t->source_type,
                'source_id' => $t->source_id,
                'voided_at' => $t->voided_at?->format('Y-m-d H:i'),
                'void_reason' => $t->void_reason,
                'created_at' => $t->created_at?->format('Y-m-d H:i'),
                'movement' => ($m = $t->source_type === 'cash_movement' ? $movements->get($t->source_id) : null) ? [
                    'id' => $m->id, 'kind' => $m->kind, 'kind_label' => CashMovement::KIND_LABEL[$m->kind] ?? $m->kind, 'reference' => $m->reference,
                    'has_receipt' => (bool) $m->receipt_path, 'voided' => $m->voided_at !== null, 'fund' => in_array($m->id, $funds, true),
                ] : null,
            ])->values(),
        ]);
    }

    /** §35: una cuenta nueva (Mercantil, efectivo…), con su saldo empresarial (§36). */
    public function storeAccount(Request $request, CashAccounts $accounts): JsonResponse
    {
        // Las reglas y el alta están en Services\Finance\CashAccounts, que comparte con el asistente del dueño
        $data = $request->validate($accounts->accountRules(), $accounts->accountMessages());
        $account = $accounts->createAccount($data, Auth::id());

        return response()->json(['status' => true, 'message' => 'Cuenta creada.', 'account_id' => $account->id]);
    }

    /** Nombre, notas, activa y saldo inicial. Cambiar un saldo inicial ya puesto pide el motivo (§82). */
    public function updateAccount(Request $request, FinancialAccount $account): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('financial_accounts', 'name')->ignore($account->id)],
            'is_active' => 'required|boolean',
            'opening_balance' => 'nullable|numeric|min:-9999999999|max:9999999999',
            'notes' => 'nullable|string|max:500',
            'reason' => 'nullable|string|max:500',
        ], ['name.unique' => 'Ya hay una cuenta con ese nombre.']);
        $newOpening = $data['opening_balance'] ?? null;
        if ($account->kind === FinancialAccount::SHIPPING_FUND) {
            return response()->json(['status' => false, 'message' => 'La cuenta de un fondo de envíos la lleva el sistema: se carga en «Fondo de envíos».'], 422);
        }
        if ($account->opening_balance !== null && !$this->sameAmount($account->opening_balance, $newOpening) && trim((string) ($data['reason'] ?? '')) === '') {
            return response()->json(['status' => false, 'message' => 'Escribe el motivo: el saldo inicial ya estaba puesto.'], 422);
        }
        $before = $account->snapshot();
        $account->update(['name' => $data['name'], 'is_active' => $data['is_active'], 'opening_balance' => $newOpening, 'notes' => $data['notes'] ?? null]);
        FinancialAuditLog::record('cash_account_updated', 'financial_account', $account->id, $before, $account->snapshot(), $data['reason'] ?? null);

        return response()->json(['status' => true, 'message' => 'Cuenta guardada.']);
    }

    /** §36 y R14: los saldos del cierre del 14/10, todos de una vez. */
    public function openingBalances(Request $request): JsonResponse
    {
        $data = $request->validate([
            'balances' => 'required|array|min:1',
            'balances.*.id' => 'required|integer|distinct|exists:financial_accounts,id',
            'balances.*.opening_balance' => 'nullable|numeric|min:-9999999999|max:9999999999',
            'reason' => 'nullable|string|max:500',
        ]);
        $accounts = FinancialAccount::whereIn('id', array_column($data['balances'], 'id'))->get()->keyBy('id');
        $changes = collect($data['balances'])->filter(fn ($b) => $accounts[$b['id']]->kind !== FinancialAccount::SHIPPING_FUND && !$this->sameAmount($accounts[$b['id']]->opening_balance, $b['opening_balance'] ?? null));
        if ($changes->contains(fn ($b) => $accounts[$b['id']]->opening_balance !== null) && trim((string) ($data['reason'] ?? '')) === '') {
            return response()->json(['status' => false, 'message' => 'Escribe el motivo: hay saldos iniciales que ya estaban puestos.'], 422);
        }
        DB::transaction(function () use ($changes, $accounts, $data) {
            foreach ($changes as $b) {
                $account = $accounts[$b['id']];
                $before = $account->snapshot();
                $account->update(['opening_balance' => $b['opening_balance'] ?? null]);
                FinancialAuditLog::record('cash_opening_balance', 'financial_account', $account->id, $before, $account->snapshot(), $data['reason'] ?? null);
            }
        });

        return response()->json(['status' => true, 'message' => $changes->isEmpty() ? 'No había cambios.' : 'Saldos iniciales guardados.']);
    }

    /** R14 y §75: a qué cuenta de la caja entra lo que llega por un método del Módulo 1. Sus pagos se mueven con ella. */
    public function linkCompanyAccount(Request $request, CompanyAccount $companyAccount, CashAccounts $accounts): JsonResponse
    {
        $data = $request->validate(['financial_account_id' => 'nullable|integer|exists:financial_accounts,id']);
        $target = isset($data['financial_account_id']) ? FinancialAccount::find($data['financial_account_id']) : null;
        if ($target && $target->isManaged()) {
            return response()->json(['status' => false, 'message' => 'Los pagos digitales no van al efectivo ni al fondo de envíos de una agencia.'], 422);
        }
        $accounts->link($companyAccount, $target, Auth::id());

        return response()->json(['status' => true, 'message' => $target ? "Lo que llega por {$companyAccount->name} entra a {$target->name}." : 'Quedó sin cuenta de la caja.']);
    }

    /** §37 a §41 y §83: aporte, retiro, transferencia (con comisión), cambio de moneda o ajuste. Comprobante opcional (§79). */
    public function storeMovement(Request $request, CashMovements $movements): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(CashMovement::MANUAL)],
            'occurred_on' => 'required|date|before_or_equal:today',
            'from_account_id' => 'nullable|integer|exists:financial_accounts,id',
            'from_amount' => 'nullable|numeric|min:0.01|max:9999999999',
            'to_account_id' => 'nullable|integer|exists:financial_accounts,id',
            'to_amount' => 'nullable|numeric|min:0.01|max:9999999999',
            'rate' => 'nullable|numeric|min:0.0001|max:99999999',
            'fee' => 'nullable|numeric|min:0|max:9999999999',
            'reference' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:500',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ], ['occurred_on.before_or_equal' => 'La fecha no puede ser futura.']);
        try {
            $movement = $movements->create($data, $request->file('receipt'), Auth::id());
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }
        $done = [
            CashMovement::OWNER_CONTRIBUTION => 'Aporte registrado.', CashMovement::OWNER_WITHDRAWAL => 'Retiro registrado.',
            CashMovement::INTERNAL_TRANSFER => 'Transferencia registrada.', CashMovement::EXCHANGE => 'Cambio de moneda registrado.',
            CashMovement::ADJUSTMENT => 'Ajuste registrado.',
        ][$movement->kind];

        return response()->json(['status' => true, 'message' => $movement->fee > 0
            ? "{$done} La comisión quedó como gasto en \"" . CashMovements::FEE_CATEGORY . '".' : $done, 'movement_id' => $movement->id]);
    }

    /** §83: anular con el motivo. Sus movimientos de cuenta y su comisión dejan de contar, y quedan a la vista. */
    public function voidMovement(Request $request, CashMovement $movement, CashMovements $movements): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Escribe por qué se anula.']);
        try {
            $movements->void($movement, trim($data['reason']), Auth::id());
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => 'Movimiento anulado: ya no cuenta, pero queda en el historial.']);
    }

    /**
     * §104: las agencias dentro de Finanzas. Por agencia: sus cierres (pendiente con el monto provisional; aprobado por
     * pagar), el efectivo que tiene y lo que se le debe, aparte (§103: no se compensa solo).
     */
    public function agencies(CashLedger $ledger, AgencyCash $agencyCash, EstimatedAgencyDebts $estimatedDebts): JsonResponse
    {
        $due = $estimatedDebts->due()->groupBy('agency_id');
        $balances = $ledger->balances()->where('kind', FinancialAccount::AGENCY_CASH)->groupBy('agency_id');
        $agencies = User::whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->orderBy('names')->get(['id', 'names', 'color']);

        return response()->json([
            'agencies' => $agencies->map(function (User $agency) use ($balances, $agencyCash, $due, $estimatedDebts) {
                $estimated = $due->get($agency->id) ?? collect();
                $cash = collect($balances->get($agency->id) ?? [])->values();
                $payables = AccountPayable::where('payee_type', 'agency')->where('agency_id', $agency->id)->whereNull('voided_at')
                    ->orderByDesc('issued_at')->limit(20)->get();
                $closures = AgencyWeeklyClosure::where('agency_id', $agency->id)->orderByDesc('period_start')->limit(6)->get();
                $calculated = $estimatedDebts->amounts($closures->filter(fn (AgencyWeeklyClosure $c) => $c->final_approved_total === null));

                return [
                    'id' => $agency->id,
                    'name' => $agency->names,
                    'color' => $agency->color,
                    'cash' => $cash->map(fn ($a) => ['account_id' => $a['id'], 'currency' => $a['currency'], 'balance' => $a['balance'],
                        'balance_usd' => $a['balance_usd'], 'opening_balance' => $a['opening_balance']])->values(),
                    'cash_usd' => round($cash->sum(fn ($a) => $a['balance_usd'] ?? 0), 2),
                    'owed_usd' => round($agencyCash->openPayables($agency->id)->sum(fn (AccountPayable $p) => $p->balance()), 2),
                    // lo vencido que todavía no se aprobó: aparte, porque no se puede descontar contra un estimado
                    'estimated_usd' => round($estimated->sum('amount_usd'), 2),
                    'estimated' => $estimated->values(),
                    'payables' => $payables->map(fn (AccountPayable $p) => [
                        'id' => $p->id, 'description' => $p->description, 'amount' => $p->amount, 'paid' => $p->paid_amount, 'balance' => $p->balance(),
                        'issued_at' => $p->issued_at->toDateString(), 'status' => $p->status(), 'closure_id' => $p->source_type === AgencyCash::SOURCE_CLOSURE ? $p->source_id : null,
                    ])->values(),
                    'closures' => $closures->map(fn (AgencyWeeklyClosure $c) => [
                        'id' => $c->id,
                        'period_start' => $c->period_start->toDateString(),
                        'period_end' => $c->period_end->toDateString(),
                        'status' => $c->status,
                        'status_label' => AgencyWeeklyClosure::STATUS_LABEL[$c->status] ?? $c->status,
                        // §104: mientras no se apruebe, el monto provisional es lo que el sistema calcula de sus carreras
                        'provisional' => $calculated[$c->id]['amount'] ?? $c->provisionalTotal(),
                        'overdue' => $estimated->contains('closure_id', $c->id),
                        'approved' => $c->final_approved_total,
                        'paid_at' => ($c->payment_date ?? $c->paid_at)?->toDateString(),
                        'payment_amount' => $c->payment_amount,
                        'payment_method' => $c->payment_method,
                    ])->values(),
                ];
            })->values(),
        ]);
    }

    /** §43, §103 y R16: la agencia entrega el efectivo; si el Admin lo marca, una parte se descuenta de lo que se le debe. */
    public function settle(Request $request, User $agency, AgencyCash $agencyCash): JsonResponse
    {
        abort_unless($agency->role?->description === 'Agencia', 404);
        $data = $request->validate([
            'currency' => ['required', Rule::in(['USD', 'VES', 'EUR'])],
            'occurred_on' => 'required|date|before_or_equal:today',
            'delivered' => 'nullable|numeric|min:0|max:9999999999',
            'to_account_id' => 'nullable|integer|exists:financial_accounts,id',
            'compensation' => 'nullable|numeric|min:0|max:9999999999',
            'rate' => 'nullable|numeric|min:0.0001|max:99999999',
            'reference' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:500',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ], ['occurred_on.before_or_equal' => 'La fecha no puede ser futura.']);
        try {
            $agencyCash->settle($agency->id, $data['currency'], $data, $request->file('receipt'), Auth::id());
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['status' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        }

        return response()->json(['status' => true, 'message' => 'Liquidación registrada.']);
    }

    /**
     * §44: lo que se debe, a quien sea: proveedores, agencias, empleados, herramientas y otras obligaciones, con lo pagado, lo
     * pendiente y lo vencido.
     */
    public function payables(EstimatedAgencyDebts $estimatedDebts): JsonResponse
    {
        $rows = AccountPayable::with(['supplier:id,name', 'agency:id,names'])->whereNull('voided_at')
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('issued_at')->get()
            ->filter(fn (AccountPayable $p) => $p->balance() > 0.005)->values();

        return response()->json([
            'payables' => $rows->map(fn (AccountPayable $p) => $p->toPayload() + ['closure_id' => $p->source_type === AgencyCash::SOURCE_CLOSURE ? $p->source_id : null])->values(),
            'estimated' => EstimatedAgencyDebts::byAgency($estimatedDebts->due()),
            'payee_types' => ['supplier' => 'Proveedor', 'agency' => 'Agencia'] + OtherPayments::PAYEE_TYPES,
        ]);
    }

    /** §45: las otras cuentas por cobrar. */
    public function receivables(Request $request): JsonResponse
    {
        $all = (bool) $request->boolean('all');
        $rows = AccountReceivable::with(['collections.account:id,name'])->whereNull('voided_at')->orderBy('issued_at')->get()
            ->filter(fn (AccountReceivable $r) => $all || $r->balance() > 0.005)->values();

        return response()->json(['receivables' => $rows->map(fn ($r) => $r->toPayload(true))->values()]);
    }

    public function storeReceivable(Request $request, OtherPayments $other): JsonResponse
    {
        $data = $request->validate([
            'debtor_name' => 'required|string|max:150',
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01|max:9999999999',
            'currency' => ['required', Rule::in(['USD', 'USDT', 'VES'])],
            'rate' => 'nullable|required_if:currency,VES|numeric|min:0.0001',
            'issued_at' => 'nullable|date|before_or_equal:today',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);
        $other->createReceivable($data, Auth::id());

        return response()->json(['message' => 'Cuenta por cobrar registrada.'], 201);
    }

    public function collect(Request $request, AccountReceivable $receivable, OtherPayments $other): JsonResponse
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:9999999999',
            'currency' => ['required', Rule::in(['USD', 'USDT', 'VES'])],
            'rate' => 'nullable|required_if:currency,VES|numeric|min:0.0001',
            'collected_at' => 'required|date|before_or_equal:today',
            'financial_account_id' => 'nullable|integer|exists:financial_accounts,id',
            'notes' => 'nullable|string|max:500',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);
        $other->collect($receivable, $data, $request->file('receipt'), Auth::id());
        $left = $receivable->fresh()->balance();

        return response()->json(['message' => $left > 0 ? 'Cobro registrado. Falta cobrar ' . number_format($left, 2, ',', '.') . '.' : 'Cobro registrado: quedó cobrada.'], 201);
    }

    public function voidCollection(Request $request, ReceivableCollection $collection, OtherPayments $other): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Escribe por qué se anula.']);
        $other->voidCollection($collection, $data['reason'], Auth::id());

        return response()->json(['message' => 'Cobro anulado.']);
    }

    public function voidReceivable(Request $request, AccountReceivable $receivable, OtherPayments $other): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Escribe por qué se anula.']);
        $other->voidReceivable($receivable, $data['reason'], Auth::id());

        return response()->json(['message' => 'Cuenta por cobrar anulada.']);
    }

    /**
     * §77: de qué cuenta salió un reembolso. La orden lo registra con su método (lo hacen también vendedoras y gerentes, que
     * no ven las cuentas); si el método no dice la cuenta (efectivo, "Otro"), o salió de otra, aquí la pone el Admin. En
     * bolívares se puede escribir el monto que salió; si no, se usa la tasa del pago de la orden.
     */
    public function refundAccount(Request $request, OrderRefund $refund): JsonResponse
    {
        $data = $request->validate([
            'financial_account_id' => 'required|integer|exists:financial_accounts,id',
            'amount' => 'nullable|numeric|min:0.01|max:9999999999',
        ], ['financial_account_id.required' => 'Elige la cuenta de donde salió.']);
        if ($refund->voided_at) {
            return response()->json(['message' => 'Esa devolución está anulada: no sale de ninguna cuenta.'], 422);
        }
        $account = FinancialAccount::findOrFail($data['financial_account_id']);
        if (!in_array($account->currency, CashLedger::OUT_CURRENCIES, true)) {
            return response()->json(['message' => 'Un reembolso sale de una cuenta en dólares, USDT o bolívares, no en euros.'], 422);
        }
        CashLedger::assertAccount($account->id, $account->currency, $refund->refunded_at->toDateString());

        $before = ['account' => $refund->financial_account_id, 'amount' => $refund->amount, 'currency' => $refund->currency];
        $bolivares = $account->currency === 'VES' && !empty($data['amount']);
        // Los Bs que ya decía la devolución (los escribe quien la anota) no se pierden al elegir la cuenta sin escribirlos otra vez
        $keep = !$bolivares && $refund->currency === 'VES' && (float) $refund->amount > 0 && $refund->reason === ReturnReasons::UNDELIVERED;
        $refund->update(['financial_account_id' => $account->id] + ($keep ? [] : [
            'amount' => $bolivares ? round((float) $data['amount'], 2) : null,
            'currency' => $bolivares ? 'VES' : null,
            'rate' => $bolivares && $refund->amount_usd > 0 ? round((float) $data['amount'] / $refund->amount_usd, 4) : null,
        ]));
        FinancialAuditLog::record('refund_account_set', 'order_refund', $refund->id, $before,
            ['account' => $account->id, 'amount' => $refund->amount, 'currency' => $refund->currency], null, Auth::id());

        return response()->json(['message' => "El reembolso sale de {$account->name}."]);
    }

    /**
     * .250 (dinero-9): de qué cuenta salió el vuelto de la empresa de una orden («Vueltos sin cuenta»). Nunca una en
     * euros. En bolívares se puede escribir lo que salió; si no, el vuelto a su tasa BCV euro. Queda fijo.
     */
    public function changeAccount(Request $request, Order $order, MissingAccounts $missing): JsonResponse
    {
        $data = $request->validate([
            'financial_account_id' => 'required|integer|exists:financial_accounts,id',
            'amount' => 'nullable|numeric|min:0.01|max:9999999999',
        ], ['financial_account_id.required' => 'Elige la cuenta de donde salió.']);
        $message = $missing->setChange($order, FinancialAccount::findOrFail($data['financial_account_id']),
            isset($data['amount']) ? (float) $data['amount'] : null, $request->user());

        return response()->json(['message' => $message]);
    }

    /**
     * .250 (dinero-13): de qué cuenta salió lo que la operadora le pagó a un repartidor propio («Pagos a repartidores
     * sin cuenta»). Nunca una en euros. En bolívares, lo escrito o a la Binance de ahora; queda fijo.
     */
    public function riderPayoutAccount(Request $request, RiderPayout $payout, MissingAccounts $missing): JsonResponse
    {
        $data = $request->validate([
            'financial_account_id' => 'required|integer|exists:financial_accounts,id',
            'amount' => 'nullable|numeric|min:0.01|max:9999999999',
        ], ['financial_account_id.required' => 'Elige la cuenta de donde salió.']);
        $message = $missing->setRiderPayout($payout, FinancialAccount::findOrFail($data['financial_account_id']),
            isset($data['amount']) ? (float) $data['amount'] : null, $request->user());

        return response()->json(['message' => $message]);
    }

    /**
     * .251 (la caja del centro): a qué cuenta entró el efectivo que la caja del centro le entregó al Admin
     * («Efectivo del centro sin cuenta»): los dólares a una en dólares o USDT, los bolívares a una en bolívares (a la Binance
     * de ahora; queda fija). Solo el Admin: el Master marca «Me lo entregaron», pero no ve las cuentas.
     */
    public function centerCashAccount(Request $request, int $movement, MissingAccounts $missing): JsonResponse
    {
        $data = $request->validate([
            'usd_account_id' => 'nullable|integer|exists:financial_accounts,id',
            'ves_account_id' => 'nullable|integer|exists:financial_accounts,id',
        ]);
        $account = fn (string $field) => empty($data[$field]) ? null : FinancialAccount::findOrFail($data[$field]);
        $message = $missing->setCenterCash($movement, $account('usd_account_id'), $account('ves_account_id'), $request->user());

        return response()->json(['message' => $message]);
    }

    public function movementReceipt(CashMovement $movement)
    {
        abort_unless($movement->receipt_path && Storage::disk('local')->exists($movement->receipt_path), 404, 'El comprobante ya no está.');

        return Storage::disk('local')->download($movement->receipt_path, "movimiento-{$movement->id}." . pathinfo($movement->receipt_path, PATHINFO_EXTENSION));
    }

    private function sameAmount(?float $a, $b): bool
    {
        if ($a === null || $b === null || $b === '') {
            return $a === null && ($b === null || $b === '');
        }

        return abs($a - (float) $b) < 0.005;
    }
}

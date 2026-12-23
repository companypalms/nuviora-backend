<?php

namespace App\Http\Controllers;

use App\Constants\OrderStatus;
use App\Constants\ReturnReasons;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderRefund;
use App\Models\OrderUpdate;
use App\Models\User;
use App\Notifications\UndeliveredRefundNotification;
use App\Services\Calendar\Calendar;
use App\Services\Finance\CashLedger;
use App\Services\Orders\OrderLock;
use App\Services\Payments\UndeliveredRefunds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Devolución = reembolso (tarea 3b, Fran §7). Se le transfiere el dinero al cliente y el producto se
 * queda con él: no hay orden hija, carrera ni movimiento de stock, y la vendedora conserva su comisión.
 * La orden queda marcada con orders.refunded_usd. El acceso a la orden lo cuida el middleware order.access.
 * .249 (negocio-6; dueño, 14/12/2026): cada reembolso dice por qué devuelve el cliente (reason: Talla, Defecto, No era lo
 * que esperaba u Otro, App\Constants\ReturnReasons); con «Otro», la nota es obligatoria. Se ve en la tarjeta «Devoluciones» y en
 * «Pérdidas» (secciones/panel-y-reportes › regla 80). Los de antes no tienen motivo.
 * Dueño, 23/12/2026 («Sí, apruebo la ficha», FICHA-DEVOLVER-LO-PAGADO): también el dinero de un pedido pagado que terminó «Cancelado»
 * o «Rechazado» (versión 2: el aviso a la vendedora y «No hay más que devolver», closeDebt) (storeUndelivered; la regla, en Payments\UndeliveredRefunds). La anotan el Admin y el Gerente, y la anula el Admin.
 */
class OrderRefundController extends Controller
{
    private const ROLES = ['Admin', 'Gerente', 'Master', 'Vendedor'];

    public function index(Order $order): JsonResponse
    {
        $user = Auth::user();
        $agency = $user?->role?->description === 'Agencia';
        $sees = UndeliveredRefunds::visibleTo($user);
        // A la agencia, al repartidor y al operador no les llega nada de lo devuelto de un pedido que no se entregó
        $refunds = $order->refunds()->with(['user:id,names', 'voider:id,names', 'order:id,name'])->orderBy('refunded_at')->orderBy('id')->get()
            ->reject(fn (OrderRefund $r) => !$sees && $r->reason === ReturnReasons::UNDELIVERED);
        $undelivered = !$sees ? null : UndeliveredRefunds::summary($order, $user);

        return response()->json([
            'status' => true,
            'data' => [
                // Revisión en pantalla (16/12/2026): a la agencia no le llega quién lo registró (es el nombre de la vendedora)
                'refunds' => $refunds->map(fn ($r) => $agency
                    ? ['user_name' => null] + $r->toPayload() : $r->toPayload())->values(),
                'refunded_usd' => !$sees ? round((float) $refunds->whereNull('voided_at')->sum('amount_usd'), 2) : (float) $order->refunded_usd,
                'refundable_usd' => $undelivered ? $undelivered['remaining_usd'] : $this->refundable($order),
                'undelivered' => $undelivered,
                'accounts' => $undelivered ? UndeliveredRefunds::accounts($user) : null, // solo el Admin
                'ves_methods' => UndeliveredRefunds::VES_METHODS,
                'methods' => OrderRefund::METHODS,
            ],
        ]);
    }

    public function store(Request $request, Order $order): JsonResponse
    {
        abort_unless(in_array(Auth::user()->role?->description, self::ROLES, true), 403, 'No tienes permiso para registrar reembolsos.');
        if ($order->is_return || $order->is_exchange) {
            return response()->json(['status' => false, 'message' => 'Los reembolsos se registran en la orden original, no en un cambio.'], 422);
        }
        if (UndeliveredRefunds::applies($order)) {
            return $this->storeUndelivered($request, $order);
        }
        if ($order->status?->description !== OrderStatus::ENTREGADO) {
            return response()->json(['status' => false, 'message' => 'Solo se pueden reembolsar órdenes entregadas.'], 422);
        }

        $refundable = $this->refundable($order);
        $data = $request->validate([
            'amount_usd' => ['required', 'numeric', 'min:0.01', 'max:' . max(0.01, $refundable)],
            'method' => ['nullable', 'string', Rule::in(OrderRefund::METHODS)],
            'refunded_at' => ['nullable', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000', 'required_if:reason,' . ReturnReasons::OTHER],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'reason' => ['required', Rule::in(array_keys(ReturnReasons::LABELS))], // .249
        ], [
            'amount_usd.max' => 'El reembolso no puede superar lo que queda por devolver ($' . number_format($refundable, 2) . ').',
            'refunded_at.before_or_equal' => 'La fecha del reembolso no puede ser futura.',
            'reason.required' => 'Elige por qué devuelve el cliente.',
            'reason.in' => 'Elige por qué devuelve el cliente.',
            'notes.required_if' => 'Escribe el motivo del reembolso.',
        ]);
        if ($refundable <= 0) {
            return response()->json(['status' => false, 'message' => 'Esta orden ya se reembolsó completa.'], 422);
        }

        $path = $request->hasFile('receipt') ? $request->file('receipt')->store('refunds', 'local') : null;
        try {
            $refund = DB::transaction(function () use ($order, $data, $path) {
                $refund = OrderRefund::create([
                    'order_id' => $order->id,
                    'amount_usd' => round((float) $data['amount_usd'], 2),
                    'method' => $data['method'] ?? null,
                    'refunded_at' => $data['refunded_at'] ?? now()->toDateString(),
                    'notes' => $data['notes'] ?? null,
                    'reason' => $data['reason'],
                    'receipt_path' => $path,
                    'user_id' => Auth::id(),
                ]);
                $order->forceFill(['refunded_usd' => round((float) $order->refunded_usd + $refund->amount_usd, 2)])->saveQuietly();

                return $refund;
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        $text = 'Reembolso de $' . number_format($refund->amount_usd, 2) . ($refund->method ? " por {$refund->method}" : '')
            . '. Motivo: ' . ReturnReasons::label($refund->reason) . ($refund->reason === ReturnReasons::OTHER && $refund->notes ? " («{$refund->notes}»)" : '')
            . '. El producto se queda con el cliente; no se mueve stock ni se quita la comisión.';
        OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => 'refund', 'description' => $text, 'properties' => ['refund_id' => $refund->id]]);
        OrderUpdate::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'message' => "💸 {$text}"]);

        return response()->json([
            'status' => true,
            'message' => 'Reembolso registrado',
            'data' => ['refund' => $refund->load('user:id,names', 'order:id,name')->toPayload(), 'refunded_usd' => (float) $order->fresh()->refunded_usd],
        ]);
    }

    /** La devolución del dinero de un pedido pagado que no se entregó. */
    private function storeUndelivered(Request $request, Order $order): JsonResponse
    {
        $user = Auth::user();
        if (!in_array($user->role?->description, UndeliveredRefunds::ROLES, true)) {
            return $this->no('La devolución de un pedido que no se entregó la anotan el Admin o el Gerente.', 403);
        }
        $data = $request->validate([
            'amount_usd' => ['required', 'numeric', 'min:0.01', 'max:9999999'],
            'method' => ['required', 'string', Rule::in(OrderRefund::METHODS)],
            'amount_bs' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999', Rule::requiredIf(in_array($request->input('method'), UndeliveredRefunds::VES_METHODS, true))],
            'refunded_at' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240', Rule::requiredIf($request->input('method') !== 'Efectivo')],
            'financial_account_id' => ['nullable', 'integer'],
            'accept_not_in_cash' => ['nullable', 'boolean'],
            'request_key' => ['nullable', 'string', 'max:60'],
        ], [
            'amount_usd.*' => 'Escribe cuánto se le devolvió.',
            'method.*' => 'Elige por dónde se le devolvió.',
            'amount_bs.*' => 'Escribe cuántos bolívares se le mandaron.',
            'refunded_at.before_or_equal' => 'La fecha de la devolución no puede ser futura.',
            'refunded_at.*' => 'Elige la fecha de la devolución.',
            'receipt.required' => 'Sube la foto de la transferencia.',
            'receipt.*' => 'La foto tiene que ser una imagen o un PDF de hasta 10 MB.',
        ]);
        // Si el teléfono la mandó dos veces (la misma ventana), cuenta una
        $key = !empty($data['request_key']) ? "undelivered-refund:{$order->id}:{$data['request_key']}" : null;

        return $this->locked($order, function () use ($request, $order, $data, $user, $key) {
            $order = $order->fresh(['status', 'payments']); // lo que quedó si esperó al candado
            if ($key && Cache::has($key)) {
                return $this->no('Esa devolución ya quedó anotada.', 409);
            }
            $sum = UndeliveredRefunds::summary($order, $user);
            if (!$sum) {
                return $this->no('El pedido ya no está «Cancelado» ni «Rechazado».');
            }
            if (!$sum['paid']) {
                return $this->no('No hay ningún pago del cliente en este pedido.');
            }
            if ($sum['blocked']) {
                return $this->no($sum['blocked']);
            }
            if ($sum['admin_only'] && $user->role?->description !== 'Admin') {
                return $this->no('Ese pago no está en la caja: esta devolución solo la puede anotar el Admin.', 403);
            }
            if ($sum['admin_only'] && empty($data['accept_not_in_cash'])) {
                return $this->no('Este pago no está en la caja: confirma que quieres anotar la devolución igual.');
            }
            $usd = round((float) $data['amount_usd'], 2);
            if ($usd > $sum['remaining_usd'] + 0.001) {
                return $this->no($sum['remaining_usd'] > 0 ? 'La devolución no puede pasar de lo que queda por devolver ($' . number_format($sum['remaining_usd'], 2) . ').'
                    : 'A este cliente ya se le devolvió todo lo que pagó.');
            }
            $account = null;
            if ($user->role?->description === 'Admin' && !empty($data['financial_account_id'])) {
                $account = FinancialAccount::find($data['financial_account_id']);
                if (!$account || !$account->is_active || $account->isAgencyCash() || !in_array($account->currency, CashLedger::OUT_CURRENCIES, true)) {
                    return $this->no('Esa cuenta no existe, está inactiva o no sirve para una devolución.');
                }
            }
            $bs = !empty($data['amount_bs']) && in_array($data['method'], [...UndeliveredRefunds::VES_METHODS, 'Efectivo', 'Otro'], true) ? round((float) $data['amount_bs'], 2) : null;

            $path = $request->hasFile('receipt') ? $request->file('receipt')->store('refunds', 'local') : null;
            try {
                $refund = DB::transaction(function () use ($order, $data, $path, $usd, $bs, $account) {
                    // «Reabrir jornada» no usa el candado sino la fila del pedido: se toma y se mira otra vez
                    if (!UndeliveredRefunds::applies(Order::with('status')->lockForUpdate()->findOrFail($order->id))) {
                        return null;
                    }
                    $refund = OrderRefund::create([
                        'order_id' => $order->id, 'amount_usd' => $usd, 'method' => $data['method'], 'refunded_at' => $data['refunded_at'],
                        'notes' => $data['notes'] ?? null, 'reason' => ReturnReasons::UNDELIVERED, 'receipt_path' => $path, 'user_id' => Auth::id(),
                        'financial_account_id' => $account?->id,
                        // los Bs, siempre con su tasa: sin ella, una cuenta en dólares restaría los bolívares como si fueran dólares
                        'amount' => $bs, 'currency' => $bs !== null ? 'VES' : null, 'rate' => $bs !== null ? round($bs / $usd, 4) : null,
                    ]);
                    $this->resum($order);
                    OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => 'refund_undelivered',
                        'description' => 'Se le devolvieron $' . number_format($usd, 2) . ($bs !== null ? ' (Bs ' . number_format($bs, 2, ',', '.') . ')' : '')
                            . " al cliente por {$data['method']}: había pagado y el pedido no se entregó.",
                        'properties' => ['refund_id' => $refund->id, 'accepted_not_in_cash' => !empty($data['accept_not_in_cash'])]]);

                    return $refund;
                });
            } catch (\Throwable $e) {
                if ($path) {
                    Storage::disk('local')->delete($path);
                }
                throw $e;
            }
            if (!$refund) {
                $path && Storage::disk('local')->delete($path);

                return $this->no('El pedido ya no está «Cancelado» ni «Rechazado».', 409);
            }
            if ($key) {
                Cache::put($key, 1, now()->addDay());
            }

            $this->tellSeller($order, $refund);

            return $this->done($order, $refund, 'Devolución anotada');
        });
    }

    /** Decisión 5 de la ficha: el que le avisa al cliente es la vendedora del pedido. Si no tiene una activa, les llega a los Admin. */
    private function tellSeller(Order $order, OrderRefund $refund): void
    {
        rescue(function () use ($order, $refund) {
            $left = UndeliveredRefunds::debt($order->fresh(['status', 'payments']));
            $money = '$' . number_format($refund->amount_usd, 2, ',', '.') . ($refund->currency === 'VES' ? ' (Bs ' . number_format((float) $refund->amount, 2, ',', '.') . ')' : '');
            $text = "Al cliente de {$order->name} se le devolvieron {$money} por {$refund->method}. Escríbele por WhatsApp para avisarle."
                . (($left['kind'] ?? null) === 'owed' ? ' Todavía faltan $' . number_format($left['usd'], 2, ',', '.') . '.' : '');
            $seller = $order->agent_id ? User::find($order->agent_id) : null;
            $to = $seller && !$seller->isDeactivated() ? collect([$seller]) : User::whereHas('role', fn ($q) => $q->where('description', 'Admin'))->whereNull('deactivated_at')->get();
            foreach ($to as $user) {
                rescue(fn () => $user->notify(new UndeliveredRefundNotification((int) $order->id, (string) $order->name, $text)));
            }
        });
    }

    /** «No hay más que devolver»: el comprobante era falso, ya se le había devuelto… Admin y Gerente, con el motivo. No toca la caja. */
    public function closeDebt(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], ['reason.*' => 'Escribe por qué no hay más que devolver (mínimo 5 letras).']);

        return $this->locked($order, fn () => DB::transaction(function () use ($order, $data) {
            // la fila del pedido, como al anotar: «Reabrir jornada» no usa el candado
            $order = Order::with(['status', 'payments'])->lockForUpdate()->findOrFail($order->id);
            if (!UndeliveredRefunds::applies($order)) {
                return $this->no('El pedido ya no está «Cancelado» ni «Rechazado».', 409);
            }
            if (UndeliveredRefunds::closed($order)) {
                return $this->no('Ya estaba como «No hay más que devolver».', 409);
            }
            if (!$debt = UndeliveredRefunds::debt($order)) {
                return $this->no('En este pedido no queda nada por devolver.');
            }
            $reason = trim($data['reason']);
            $order->forceFill(['refund_closed_at' => now(), 'refund_closed_by' => Auth::id(), 'refund_closed_reason' => $reason])->saveQuietly();
            $this->logClose($order, 'refund_undelivered_closed', '«No hay más que devolver» ($' . number_format($debt['usd'], 2) . " sin devolver). Motivo: {$reason}", $debt + ['reason' => $reason]);

            return $this->closeDone('Listo: ya no sale por devolver.');
        }));
    }

    /** El Admin deshace «No hay más que devolver»: vuelve a salir por devolver, y el pedido se puede reabrir si no tiene devoluciones. */
    public function undoClose(Order $order): JsonResponse
    {
        return $this->locked($order, fn () => DB::transaction(function () use ($order) {
            $order = Order::with('status')->lockForUpdate()->findOrFail($order->id);
            if (!$closed = UndeliveredRefunds::closed($order)) {
                return $this->no('Ya estaba deshecho.', 409);
            }
            $order->forceFill(['refund_closed_at' => null, 'refund_closed_by' => null, 'refund_closed_reason' => null])->saveQuietly();
            $this->logClose($order, 'refund_undelivered_close_undone', 'Se deshizo «No hay más que devolver». El motivo era: ' . $closed['reason'], $closed);

            return $this->closeDone('Deshecho: vuelve a salir por devolver.');
        }));
    }

    private function logClose(Order $order, string $action, string $text, array $data): void
    {
        OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => $action, 'description' => $text, 'properties' => $data]);
        FinancialAuditLog::record($action, 'order', $order->id, null, $data, null, Auth::id());
    }

    private function closeDone(string $message): JsonResponse
    {
        rescue(fn () => Calendar::forgetToday(), null, false);

        return response()->json(['status' => true, 'message' => $message]);
    }

    /** El Admin anula una devolución mal anotada de un pedido que no se entregó: la caja se corrige y el pedido se puede reabrir. */
    public function void(Request $request, Order $order, OrderRefund $refund): JsonResponse
    {
        abort_unless($refund->order_id === $order->id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], ['reason.*' => 'Escribe por qué la anulas (mínimo 5 letras).']);

        return $this->locked($order, function () use ($order, $refund, $data) {
            $refund->refresh();
            if ($refund->reason !== ReturnReasons::UNDELIVERED) {
                return $this->no('Solo se anula la devolución de un pedido que no se entregó.');
            }
            if ($refund->voided_at) {
                return $this->no('Esa devolución ya está anulada.');
            }
            if (UndeliveredRefunds::closed($order)) {
                return $this->no('Este pedido quedó como «No hay más que devolver»: deshazlo primero, para que no se olvide ese dinero.');
            }
            DB::transaction(function () use ($order, $refund, $data) {
                $refund->update(['voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => trim($data['reason'])]);
                $this->resum($order);
                OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => 'refund_undelivered_voided',
                    'description' => 'Se anuló la devolución de $' . number_format($refund->amount_usd, 2) . '. Motivo: ' . trim($data['reason']),
                    'properties' => ['refund_id' => $refund->id]]);
                FinancialAuditLog::record('refund_voided', 'order_refund', $refund->id, ['amount_usd' => $refund->amount_usd, 'method' => $refund->method], null, trim($data['reason']), Auth::id());
            });

            return $this->done($order, $refund, 'Devolución anulada');
        });
    }

    /** El mismo candado que «Cambiar estado» y «Guardar Pagos»: dos toques, o reabrir en el mismo segundo, no se cruzan. */
    private function locked(Order $order, callable $do): JsonResponse
    {
        return OrderLock::hold((int) $order->id, $do);
    }

    /** Lo devuelto del pedido: la suma de las que no están anuladas. */
    private function resum(Order $order): void
    {
        $order->forceFill(['refunded_usd' => UndeliveredRefunds::refunded($order)])->saveQuietly();
    }

    private function done(Order $order, OrderRefund $refund, string $message): JsonResponse
    {
        rescue(fn () => Calendar::forgetToday(), null, false); // «Tu día»: el dinero por devolver y los reembolsos sin cuenta

        return response()->json(['status' => true, 'message' => $message, 'data' => [
            'refund' => $refund->fresh(['user:id,names', 'voider:id,names', 'order:id,name'])->toPayload(), 'refunded_usd' => (float) $order->fresh()->refunded_usd]]);
    }

    private function no(string $message, int $code = 422): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $code);
    }

    public function receipt(Order $order, OrderRefund $refund)
    {
        abort_if($refund->reason === ReturnReasons::UNDELIVERED && !UndeliveredRefunds::visibleTo(Auth::user()), 403, 'No tienes permiso para ver ese comprobante.');
        abort_unless($refund->order_id === $order->id && $refund->receipt_path, 404);
        abort_unless(Storage::disk('local')->exists($refund->receipt_path), 404, 'El comprobante ya no está.');

        return Storage::disk('local')->download($refund->receipt_path, "reembolso-{$order->name}-{$refund->id}." . pathinfo($refund->receipt_path, PATHINFO_EXTENSION));
    }

    /** Lo que se puede devolver: lo cobrado menos lo ya reembolsado. */
    private function refundable(Order $order): float
    {
        return round(max(0, (float) $order->current_total_price - (float) $order->refunded_usd), 2);
    }
}

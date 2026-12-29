<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzePaymentReceipt;
use App\Models\Order;
use App\Models\OrderUpdate;
use App\Models\ReceiptCheck;
use App\Models\ReconciliationItem;
use App\Models\StorefrontOrder;
use App\Services\Calendar\Calendar;
use App\Services\Payments\ApprovalQueues;
use App\Services\Payments\ReceiptChecker;
use App\Services\Payments\ReceiptMode;
use App\Services\Reconciliation\DayBuilder;
use App\Services\Storefront\PrepaidState;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Revisión de comprobantes con IA (Fran, 2026-10-03): lo que ve cada orden, la lista de Fran con lo que no
 * cuadra, y la aprobación a mano cuando la IA se equivoca.
 *
 * `.234` (dueño, 14/12/2026 y 15/12/2026):
 * - «Por aprobar» › «Comprobantes»: primero lo que frena una entrega, con su etiqueta; cada tarjeta se aprueba ahí mismo; entran
 *   los «Revisando» atascados (dinero-16 y dinero-2). Arriba, el modo de la revisión, que solo el Admin cambia (P3).
 * - «Revisar otra vez» va por su propia fila y no se manda dos veces (dinero-2); «Revisar otra vez todos», solo el Admin, desde
 *   «Tu día» (dinero-3).
 * - Solo el Admin aprueba el pago con la tasa rara y el que fue a otra cuenta (P1 y P4).
 */
class ReceiptCheckController extends Controller
{
    /** Las revisiones de los comprobantes de una orden (la pantalla las pide mientras están pendientes). */
    public function forOrder(Order $order)
    {
        // Dueño, 28/12/2026: en un pedido solo en efectivo, la foto de otra moneda se ve en rojo y se puede aprobar
        $wrong = ReceiptChecker::wrongCurrency($order)->pluck('id')->all();
        $checks = ReceiptCheck::where('order_id', $order->id)->with('reviewer:id,names,surnames')->get()
            ->each(fn (ReceiptCheck $c) => $c->setRelation('order', $order))
            ->map(fn (ReceiptCheck $c) => $this->present($c) + ['wrong_currency' => in_array($c->id, $wrong, true)]);

        return response()->json([
            'status' => true,
            'mode' => ReceiptChecker::mode(),
            'checks' => $checks,
            // revisión de la .234: el freno de la tasa rara dice a cada rol qué hacer (solo el Admin tiene «Aprobar el pago»)
            'delivery_block' => app(ReceiptChecker::class)->deliveryBlockMessage($order, true, Auth::user()?->role?->description),
            // Efectivo sin validar, regla 106 (dueño, 17/12/2026): pagado solo en efectivo (cashOnly). La revisión solo
            // informa (en gris) y no se aprueba; se calcula con los pagos de ahora
            'cash_only' => ReceiptChecker::cashOnly($order),
        ]);
    }

    /**
     * Lo que Fran tiene que revisar: no cuadra, no se lee, dudoso, no se pudo revisar o atascado «Revisando», de las últimas 2
     * semanas. .234 (dinero-16): ordenado aquí (no con FIELD(), que solo existe en MySQL): primero lo que frena una
     * entrega; después «No cuadra», «No se lee», «Sin revisar» o atascado, y al final «Revisar»; dentro de cada grupo, el más
     * nuevo primero. Como mucho 200.
     */
    public function index(Request $request)
    {
        // La misma cola que cuenta el calendario del dueño (ApprovalQueues)
        $checks = app(ApprovalQueues::class)->receipts()
            ->with(['order:id,name,status_id,agent_id,agency_id,current_total_price,is_return,is_exchange,courier_shipment,prepaid_at', 'order.status:id,description',
                'order.payments:id,order_id,method', 'order.agent:id,names', 'order.agency:id,names', 'receipt', 'reviewer:id,names,surnames'])
            ->get();
        $enforce = ReceiptChecker::mode() === 'enforce';
        $rows = $checks->map(function (ReceiptCheck $c) use ($enforce) {
            // blocks: frena (o frenaría, en «observe») la entrega; blocks_now: la frena hoy (en «enforce», o la tasa rara, que
            // frena en cualquier modo)
            $rate = ApprovalQueues::rateHeld($c);
            $blocks = $rate || ReceiptChecker::blocksDelivery($c, false);
            $group = $blocks ? 0 : ($c->status === ReceiptCheck::WARNING ? 2 : 1);

            return ['check' => $c, 'blocks' => $blocks, 'blocks_now' => $rate || ($blocks && $enforce), 'group' => $group];
        })->sort(fn ($a, $b) => [$a['group'], $b['check']->id] <=> [$b['group'], $a['check']->id])
            ->take(ApprovalQueues::MAX_RECEIPTS)->values();

        return response()->json([
            'status' => true,
            'mode' => ReceiptChecker::mode(),
            'mode_state' => ReceiptMode::state(),
            'total' => $checks->count(),
            'blocking' => $rows->where('blocks', true)->count(),
            'checks' => $rows->map(fn (array $r) => $this->present($r['check']) + [
                'blocks' => $r['blocks'],
                'blocks_now' => $r['blocks_now'],
                'order' => [
                    'id' => $r['check']->order->id,
                    'name' => $r['check']->order->name,
                    'status' => $r['check']->order->status?->description,
                    'agent' => $r['check']->order->agent?->names,
                    'agency' => $r['check']->order->agency?->names,
                    'total' => (float) $r['check']->order->current_total_price,
                ],
                'receipt_url' => $r['check']->receipt?->url,
            ]),
        ]);
    }

    /**
     * Fran lo da por bueno: ya no bloquea la entrega. Queda una nota en la orden. .234: el pago con la tasa rara y el que
     * fue a otra cuenta solo los aprueba el Admin (P1 y P4, dueño 15/12/2026). Si el pedido tenía el freno de la tasa, se
     * revisa otra vez (el aviso de la tasa se va y sale solo el «ya confirmamos»). .244 (dinero-8): si el comprobante es
     * de un día pasado, su pago entra a la conciliación de ese día, y el mensaje lo dice.
     */
    public function approve(Request $request, Order $order, ReceiptCheck $check)
    {
        abort_unless($check->order_id === $order->id, 404);
        $data = $request->validate(['note' => 'nullable|string|max:300']);
        // Efectivo sin validar (paso 1, dueño 17/12/2026): «Aprobar» toma el mismo candado que «Guardar Pagos» y «Cambiar estado»
        // (`order-status:{id}`). Así no queda escrita una aprobación en el mismo segundo en que un cambio de pagos quitó las demás
        $lock = Cache::lock("order-status:{$order->id}", 60);
        try {
            $lock->block(20);
        } catch (LockTimeoutException $e) {
            return response()->json(['status' => false, 'message' => 'La orden se está actualizando. Intenta de nuevo en unos segundos.'], 409);
        }
        try {
            return $this->approveLocked($order->refresh(), $check->refresh(), $data); // lo que quedó si esperó al candado
        } finally {
            $lock->release();
        }
    }

    private function approveLocked(Order $order, ReceiptCheck $check, array $data)
    {
        // Regla 106 (efectivo sin validar, dueño 17/12/2026): en un pedido pagado solo en efectivo (cashOnly) no se
        // aprueba nada (no hace falta). Así nunca queda escrita una aprobación que después le sirva a un pago digital. Menos la
        // foto que se ve de otra moneda (dueño, 28/12/2026), que frena: si la IA se equivocó, se aprueba (y se quita si cambian los pagos)
        if (ReceiptChecker::cashOnly($order) && !ReceiptChecker::wrongCurrency($order)->contains('id', $check->id)) {
            return response()->json(['status' => false, 'message' => 'Es un pedido solo en efectivo: su comprobante no necesita aprobación.'], 422);
        }
        $check->setRelation('order', $order);
        if (($why = ReceiptChecker::adminOnlyApproval($check)) && Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => $why], 403);
        }
        $rateHold = $order->prepaid_at && PrepaidState::needsRateApproval((int) $order->id) !== null;
        $check->forceFill(['reviewed_by' => Auth::id(), 'reviewed_at' => now(), 'review_note' => $data['note'] ?? null])->save();
        OrderUpdate::create([
            'order_id' => $order->id,
            'user_id' => Auth::id(),
            'message' => 'Administración aprobó a mano un comprobante que la revisión marcó.' . (!empty($data['note']) ? " Nota: {$data['note']}" : ''),
        ]);
        if ($rateHold) {
            app(ReceiptChecker::class)->evaluateOrder($order);
        }
        rescue(fn () => Calendar::forgetToday(), null, false);
        $message = 'Comprobante aprobado.';
        // .244 (dinero-8): si es de un día pasado, su pago entra a la conciliación de ese día (si falla, el comprobante
        // igual queda aprobado: el día se pone al día al abrirlo)
        try {
            $day = app(DayBuilder::class)->refreshForReceipt($check->receipt);
            $item = $day ? ReconciliationItem::where('reconciliation_day_id', $day->id)->where('payment_receipt_id', $check->payment_receipt_id)->first() : null;
            if ($item) {
                $date = $day->date->format('d/m');
                $message .= in_array($item->status, ReconciliationItem::RESOLVED, true)
                    ? " Su pago ya está conciliado (día {$date})."
                    : " Su pago está en la conciliación del {$date}, en «Pendientes».";
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['status' => true, 'message' => $message, 'check' => $this->present($check->fresh('reviewer')->setRelation('order', $order))]);
    }

    /**
     * Vuelve a leer el comprobante (por ejemplo, si la IA estaba caída). .234 (dinero-2): todos los que ven la orden, en
     * «Sin revisar», «No se lee» o un «Revisando» atascado; el Admin y el Gerente, además, en cualquier estado que no sea
     * «Revisando». Va por la fila de «Revisar otra vez» y no se manda dos veces mientras se lee.
     */
    public function retry(Order $order, ReceiptCheck $check)
    {
        abort_unless($check->order_id === $order->id, 404);
        if (ReceiptChecker::mode() === 'off') {
            return response()->json(['status' => false, 'message' => 'La revisión de comprobantes está apagada.'], 422);
        }
        $reading = 'Este comprobante ya se está revisando. Espera unos minutos.';
        $stuck = ReceiptChecker::stuck($check);
        if ($check->status === ReceiptCheck::PENDING && !$stuck) {
            return response()->json(['status' => false, 'message' => $reading], 422);
        }
        $boss = in_array(Auth::user()->role?->description, ['Admin', 'Gerente'], true);
        if (!$stuck && !$boss && !in_array($check->status, [ReceiptCheck::ERROR, ReceiptCheck::UNREADABLE], true)) {
            return response()->json(['status' => false, 'message' => 'Solo se puede volver a revisar si no se pudo revisar, no se leía o lleva más de 5 minutos «Revisando».'], 422);
        }
        if (!AnalyzePaymentReceipt::requeue($check)) {
            return response()->json(['status' => false, 'message' => $reading], 422);
        }

        return response()->json(['status' => true, 'message' => 'Se mandó a revisar otra vez. Tarda uno o dos minutos.']);
    }

    /**
     * .234 (dinero-3; dueño, 14/12/2026): «Revisar otra vez todos», el botón de «La IA falló N veces hoy» en «Tu día» (solo
     * el Admin). Manda los «Sin revisar» de «Por aprobar», del más viejo al más nuevo y hasta 200, por la fila de «Revisar otra
     * vez». Los «Revisando» atascados no: se aprueban o se revisan uno por uno.
     */
    public function retryAll()
    {
        if (ReceiptChecker::mode() === 'off') {
            return response()->json(['status' => false, 'message' => 'La revisión de comprobantes está apagada.'], 422);
        }
        $count = 0;
        foreach (app(ApprovalQueues::class)->receipts()->where('status', ReceiptCheck::ERROR)->orderBy('id')->limit(ApprovalQueues::MAX_RECEIPTS)->get() as $check) {
            $count += AnalyzePaymentReceipt::requeue($check) ? 1 : 0;
        }
        rescue(fn () => Calendar::forgetToday(), null, false);
        $message = match (true) {
            $count === 0 => 'No hay comprobantes sin revisar.',
            $count === 1 => 'Se mandó 1 comprobante a revisar otra vez. Tarda unos minutos.',
            default => "Se mandaron {$count} comprobantes a revisar otra vez. Tardan unos minutos.",
        };

        return response()->json(['status' => true, 'message' => $message, 'count' => $count]);
    }

    /**
     * .234, la decisión del dueño (14/12/2026: «Que no se entregue sin mi aprobación»; P1, 15/12/2026: «Solo yo… soy el
     * único que tiene ese poder»): el Admin aprueba el pago por adelantado del formulario con la tasa que se alejó. Queda en el
     * historial del pedido; se revisan otra vez sus comprobantes (el aviso de la tasa se va) y ya se puede marcar «Entregado».
     */
    public function approveRate(Request $request, Order $order)
    {
        $data = $request->validate(['note' => 'nullable|string|max:300']);
        $front = $order->prepaid_at ? PrepaidState::needsRateApproval((int) $order->id) : null;
        if (!$front) {
            return response()->json(['status' => false, 'message' => 'Este pedido no tiene un pago con la tasa rara por aprobar.'], 422);
        }
        StorefrontOrder::whereKey($front->id)->update(['rate_approved_at' => now(), 'rate_approved_by' => Auth::id()]);
        OrderUpdate::create([
            'order_id' => $order->id,
            'user_id' => Auth::id(),
            'message' => 'El Admin aprobó el pago con la tasa rara: ' . PrepaidState::rateText($front) . (!empty($data['note']) ? " Nota: {$data['note']}" : ''),
        ]);
        app(ReceiptChecker::class)->evaluateOrder($order);
        rescue(fn () => Calendar::forgetToday(), null, false);

        return response()->json(['status' => true, 'message' => 'Pago aprobado: ya se puede entregar.', 'prepaid' => PrepaidState::forViewer($order->fresh('status'), Auth::user())]);
    }

    /** .234 (P3): el modo de la revisión, para la pantalla. */
    public function mode()
    {
        return response()->json(['status' => true, 'mode_state' => ReceiptMode::state()]);
    }

    /**
     * .234 (P3; dueño, 15/12/2026: «Desde el mismo día que se publica»): el Admin cambia o apaga el modo de la revisión
     * (manda sobre el .env). Queda en la auditoría.
     */
    public function setMode(Request $request)
    {
        $data = $request->validate(['mode' => 'required|in:' . implode(',', ReceiptMode::MODES)]);

        return response()->json(['status' => true, 'message' => 'Listo: la revisión de comprobantes quedó en «' . ReceiptMode::LABELS[$data['mode']] . '».',
            'mode_state' => ReceiptMode::set($data['mode'], 'Lo cambió en «Por aprobar» › «Comprobantes».')]);
    }

    /** La orden de la revisión tiene que venir cargada (para quién borra y quién aprueba). */
    private function present(ReceiptCheck $c): array
    {
        $d = $c->extracted ?? [];

        return [
            'id' => $c->id,
            'payment_receipt_id' => $c->payment_receipt_id,
            'status' => $c->status,
            'kind' => $c->kind,
            'kind_label' => $c->kind ? (ReceiptChecker::KIND_LABEL[$c->kind] ?? $c->kind) : null,
            'issues' => $c->issues ?? [],
            'error' => $c->status === ReceiptCheck::ERROR ? 'No se pudo revisar el comprobante. Se puede intentar otra vez.' : null,
            'summary' => array_filter([
                'banco' => $d['banco_origen'] ?? null,
                'banco_destino' => $d['banco_destino'] ?? null,
                // De una foto de billetes no se muestra cuánto contó la IA (2026-10-06): los cuenta mal
                'monto' => $c->kind === 'efectivo' ? null : $c->amount,
                'moneda' => $c->currency,
                'referencia' => $d['referencia'] ?? null,
                'fecha' => $d['fecha'] ?? null,
                'hora' => $d['hora'] ?? null,
                'telefono_destino' => $d['receptor_telefono'] ?? null,
                'cedula_destino' => $d['receptor_identificacion'] ?? null,
                'correo_destino' => $d['receptor_correo'] ?? null,
                'confianza' => $d['confianza'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''),
            'approved' => $c->isApproved(),
            'approved_by' => $c->reviewer ? trim($c->reviewer->names . ' ' . ($c->reviewer->surnames === '-' ? '' : $c->reviewer->surnames)) : null,
            'approved_at' => $c->reviewed_at?->toDateTimeString(),
            'review_note' => $c->review_note,
            'created_at' => $c->created_at?->toDateTimeString(),
            // .234
            'stuck' => ReceiptChecker::stuck($c),
            'admin_only_delete' => ReceiptChecker::adminOnlyDelete($c),
            'admin_only_approve' => $c->isApproved() ? null : ReceiptChecker::adminOnlyApproval($c),
        ];
    }
}

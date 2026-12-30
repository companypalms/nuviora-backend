<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Client;
use App\Models\OrderProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\InventoryVariant;
use App\Models\Status;
use App\Models\User;
use App\Models\City;
use App\Models\PaymentReceipt;
use App\Services\CommissionService;
use App\Services\ShopifyService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use App\Models\InventoryMovement;
use App\Models\Warehouse;
use App\Notifications\OrderAssignedNotification;
use App\Notifications\OrderNoveltyNotification;
use App\Notifications\OrderNoveltyResolvedNotification;
use App\Notifications\OrderScheduledNotification;
use App\Constants\OrderStatus;
use App\Services\Orders\ChangeRules;
use App\Services\Inventory\OrderAvailability;
use App\Services\Orders\OrderRelocation;
use App\Services\Orders\Cancellations;
use App\Services\Orders\CancelledLock;
use App\Services\Orders\PostponeRules;
use App\Services\Orders\Rejections;
use App\Services\Orders\ClientHistory;
use App\Services\Orders\StillWantsReopen;

class OrderController extends Controller
{
    /**
     * `.266` («Confirmar con el botón», el cruce del minuto 10): quien llama a «Guardar Pagos» o «Cambiar estado» desde el
     * servidor y ya tiene el candado del pedido (`order-status:{id}`) lo dice con este atributo de la petición, para que no se
     * pida dos veces. Es un atributo, no un dato: desde el navegador nunca viene.
     */
    public const LOCK_HELD = 'order_lock_held';

    public function products(Order $order) {}
    public function updatePayment(Request $request, Order $order)
    {
        // Efectivo sin validar (paso 1; pregunta 2 del dueño, 17/12/2026, la recomendada): los pagos los anotan el Admin, el
        // Gerente, el Master y la vendedora (también la cuenta «Atención automática», que es Vendedor: el botón de WhatsApp).
        // La Agencia no (lo que cobró sale de los pagos anotados: si los cambiara, cambiaría lo que debe), y un rol que no
        // está en la lista tampoco (antes pasaba cualquiera que viera el pedido). Se mira antes del candado: quien no puede
        // guardar pagos no lo toma (repitiendo la llamada hacía esperar el «Guardar Pagos» o el «Entregado» de los demás)
        if ($denied = $this->paymentsDenied($order)) {
            return $denied;
        }
        // .266: «Guardar Pagos» toma el mismo candado que «Cambiar estado». Así el sistema («Confirmar con el botón») revisa,
        // anota el pago móvil y pasa el pedido a la agencia sin que una persona se meta en medio y sin borrar nunca un pago que
        // ella guardó en el mismo segundo. Si el pedido se está guardando, espera (hasta 20 segundos), como «Cambiar estado»
        if (!$request->attributes->get(self::LOCK_HELD)) {
            $lock = Cache::lock("order-status:{$order->id}", 60);
            try {
                $lock->block(20);
            } catch (LockTimeoutException $e) {
                return response()->json(['status' => false, 'message' => 'La orden se está actualizando. Intenta de nuevo en unos segundos.'], 409);
            }
            try {
                $request->attributes->set(self::LOCK_HELD, true);

                return $this->updatePayment($request, $order->refresh()); // lo que quedó si esperó al candado
            } finally {
                $request->attributes->remove(self::LOCK_HELD);
                $lock->release();
            }
        }

        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        $order->load(['status']); 
        $wasMissing = $order->payment_receipt_missing;
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        $request->validate([
            'payments' => 'required|array|min:1',
            // Efectivo sin validar (paso 1, revisión; trucos 7 y 20): solo los 9 métodos del panel (PaymentMethod.tsx), escritos
            // igual (un `EFECTIVO_USD` o un `dolares_efectivo` no suma a lo que debe la agencia), y un monto que la base guarde
            // (decimal(10,2): con uno imposible el guardado quedaba a medias)
            'payments.*.method' => ['required', 'string', Rule::in(array_keys(\App\Services\Payments\ReceiptChecker::METHOD_KIND))],
            'payments.*.amount' => 'required|numeric|min:0.01|max:99999',
            'payments.*.rate' => 'nullable|numeric|min:0', // se acepta, pero no se usa: la tasa la pone el sistema (abajo)
        ]);

        // Dueño, 23/12/2026: una encomienda nunca se paga en efectivo (nadie, tampoco el Admin)
        if ($order->courier_shipment && ($why = \App\Services\Orders\DeliveryCase::courierPaymentBlock($request->payments))) {
            return response()->json(['status' => false, 'message' => $why], 422);
        }

        // 2. Obtener las tasas de cambio activas
        $activeCurrencies = \App\Models\Currency::whereHas('status', function($q) {
            $q->where('description', '=', 'Activo');
        })->get(['*'])->keyBy('description');

        $usdRate = $activeCurrencies->get('bcv_usd')?->value;
        $eurRate = $activeCurrencies->get('bcv_eur')?->value;
        $binanceUsdRate = $activeCurrencies->get('binance_usd')?->value;
        // Efectivo sin validar (paso 1, revisión; truco 19): la tasa de un pago en bolívares es siempre la Binance del sistema, la
        // misma que ya manda el panel (`rate_binance_usd`; las dos las guarda «Tasa del dólar», ExchangeRates::set). La que llega
        // se ignora: llamando al servidor directo se podía guardar tasa 1, y un pago móvil de unos céntimos salía «Verificado»
        $systemRate = (float) \App\Models\Setting::get('rate_binance_usd', 0) ?: (float) $binanceUsdRate;

        // Efectivo sin validar (paso 1, revisión; truco 20): todo o nada. Antes borraba los pagos y los creaba uno por uno: si uno
        // fallaba, el pedido quedaba a medias y lo que viene después (volver a comparar los comprobantes) no corría
        $changed = false;
        $formPrepaid = null;
        $prepaid = DB::transaction(function () use ($request, $order, $usdRate, $eurRate, $binanceUsdRate, $systemRate, &$changed, &$formPrepaid) {
            // Efectivo sin validar (paso 1): los pagos de antes, para saber si cambió el método o el monto (la nota «antes/ahora»)
            $before = $order->payments()->get(['method', 'amount', 'created_at']);
            // 23/12/2026 (devolver lo pagado): en un pedido que no se entregó, cada pago en Bs conserva la tasa con que se pagó. Con la de
            // hoy, los mismos bolívares valdrían otros dólares y cambiaría cuánto se le debe al cliente
            $paidRates = \App\Services\Payments\UndeliveredRefunds::applies($order) ? $order->payments()->where('rate', '>', 0)->pluck('rate', 'method') : collect();
            // y si le corrigen el método (de bolívares en efectivo a pago móvil), también: son los mismos bolívares
            $paidRate = \App\Services\Payments\UndeliveredRefunds::applies($order) ? \App\Services\Payments\UndeliveredRefunds::paidRate($order) : null;

            // El formulario en 2 pasos (2A): el teléfono desde donde el cliente hizo el pago móvil no se pierde al volver a guardar los
            // pagos (no se pide en esta pantalla): pasa al primer pago móvil nuevo. Si ya no queda ningún pago móvil (la vendedora lo
            // quitó, por ejemplo porque era falso), se descarta: no se pega a un pago en efectivo. Se anota sin el número
            $payerPhone = \App\Services\Payments\PayerPhone::stored()
                ? $order->payments()->whereNotNull('payer_phone')->orderByRaw("method = 'PAGOMOVIL' desc")->orderBy('id')->value('payer_phone')
                : null;
            $payerTo = $payerPhone === null ? null
                : collect(array_values($request->payments))->search(fn ($p) => ($p['method'] ?? null) === \App\Services\Payments\PaymentAccounts::METHOD);
            if ($payerPhone !== null && $payerTo === false) {
                \App\Models\OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => 'payer_phone_dropped',
                    'description' => 'Los pagos guardados ya no tienen pago móvil: se descartó el teléfono desde donde pagó el cliente.']);
                $payerTo = null;
            }

            // 1. Eliminar pagos anteriores (estrategia simple: borrar y crear nuevos)
            $order->payments()->delete();

            // 3. Crear nuevos pagos con las tasas actuales e ir sumando el total
            $totalPaid = 0;
            foreach (array_values($request->payments) as $i => $paymentData) {
                $order->payments()->create(($payerTo === $i ? ['payer_phone' => $payerPhone] : []) + [
                    'method' => $paymentData['method'],
                    'amount' => $paymentData['amount'],
                    // Si es Bs, la tasa del sistema (arriba). Si no, null.
                    'rate'   => in_array($paymentData['method'], ['BOLIVARES_EFECTIVO', 'PAGOMOVIL', 'TRANSFERENCIA_BANCARIA_BOLIVARES'], true)
                                ? ($paidRates->get($paymentData['method']) ?? $paidRate ?? ($systemRate > 0 ? $systemRate : null))
                                : null,
                    // Tasas de cambio del día
                    'usd_rate' => $usdRate,
                    'eur_rate' => $eurRate,
                    'binance_usd_rate' => $binanceUsdRate,
                ]);
                $totalPaid += (float) $paymentData['amount'];
            }
            // Efectivo sin validar (paso 1, revisión): los mismos pagos, guardados antes de esta versión (sin ninguna nota «antes/
            // ahora»), conservan su hora. Sin nota, «el último cambio de pagos» de la foto nueva es la hora de los pagos: si se
            // volvía a guardar lo mismo, la foto que la agencia ya había subido quedaba «vieja» y «Entregado» daba 422
            $checker = \App\Services\Payments\ReceiptChecker::class;
            if ($checker::paymentLines($before) === $checker::paymentLines($request->payments) && ($oldAt = $before->max('created_at'))
                && !\App\Models\OrderActivityLog::where('order_id', $order->id)->where('action', $checker::PAYMENTS_CHANGED)->exists()) {
                $order->payments()->update(['created_at' => $oldAt]);
            }

            // 4. Sincronizar automáticamente el resumen de vuelto en la tabla órdenes
            $order->cash_received = $totalPaid;
            $order->change_amount = max(0, $totalPaid - $order->current_total_price);
            // Con los pagos nuevos, quién da el vuelto y cuánto (si ya no hay vuelto, la agencia no pone nada)
            ChangeRules::normalize($order);
            $order->save();
            // .173: una encomienda que la vendedora cobró completa queda "✅ Ya pagó" sola (dueño, 21/11): la agencia no cobra y n8n
            // sabe que ya pagó. Si los pagos dejan de cubrir el total, se le quita
            $prepaid = \App\Services\Orders\DeliveryCase::syncPrepaid($order, $totalPaid);
            // Dueño, 23/12/2026: el del formulario a domicilio que pasa a efectivo deja de estar «Ya pagó» (la agencia cobra)
            $formPrepaid = \App\Services\Orders\DeliveryCase::syncFormPrepaid($order, $request->payments);
            // .60: con un pago por pago móvil, la orden recibe su cuenta (la que menos Bs lleva hoy). Si falla, los pagos
            // igual quedan guardados: la cuenta se pide otra vez al volver a guardarlos
            try {
                app(\App\Services\Payments\PaymentAccounts::class)->ensure($order);
            } catch (\Throwable $e) {
                report($e);
            }
            // CLIENTE (revisión 2 de la S9): lo que guarda la vendedora (no la agencia ni el repartidor) es la base del aviso «Antes de
            // recibir» (si paga por pago móvil y cuánto). Si falla, los pagos igual quedan guardados
            try {
                \App\Services\Clients\PayNotices::rememberBasis($order, \Illuminate\Support\Facades\Auth::user());
            } catch (\Throwable $e) {
                report($e);
            }
            // Efectivo sin validar (paso 1, revisión): esas dos se reportan y no frenan, pero si dentro la base deshizo la
            // transacción por su cuenta (un deadlock en MySQL, también en el candado de la cuenta, que Laravel se traga), lo que
            // sigue (la nota «antes/ahora», quitar las aprobaciones) se guardaría suelto. Se corta aquí: no se guarda nada
            if (!DB::connection()->getPdo()->inTransaction()) {
                throw new \RuntimeException('La base deshizo el guardado de los pagos a mitad de camino: no se guardó nada. Intenta de nuevo.');
            }
            // Efectivo sin validar (paso 1, pregunta 3 del dueño, 17/12/2026): si cambió el método o el monto, queda escrito «antes/
            // ahora» con quién, y las aprobaciones de los comprobantes del pedido se quitan ANTES de volver a compararlos (una
            // aprobación no sirve para pagos que nadie vio). Guardar los mismos pagos no quita nada
            $changed = $this->notePaymentsChange($order, $before, collect($request->payments));
            // Los comprobantes ya leídos se comparan otra vez con los pagos nuevos (sin volver a llamar a la IA)
            app(\App\Services\Payments\ReceiptChecker::class)->evaluateOrder($order);

            return $prepaid;
        });
        if ($changed) {
            rescue(fn () => \App\Services\Calendar\Calendar::forgetToday(), null, false); // «Tu día» cuenta la cola de comprobantes
        }
        $fresh = $order->fresh('payments');
        $missing = $fresh->payment_receipt_missing;
        if ($formPrepaid !== null || $prepaid !== null || $missing !== $wasMissing) {
            $this->tellPrepaidChanged($order);
        }
        \App\Services\Payments\PayerPhone::reveal($fresh, \Illuminate\Support\Facades\Auth::user());

        return response()->json(['status' => true, 'order' => $fresh] + match ($prepaid) {
            true => ['message' => 'Pagos guardados. La encomienda quedó «✅ Ya pagó»: la agencia no cobra.'],
            false => ['message' => $missing ? 'Pagos guardados. ' . self::RECEIPT_ASK : 'Pagos guardados. Ya no cubren el total: la encomienda dejó de estar «Ya pagó».'],
            null => $missing && $fresh->courier_shipment ? ['message' => 'Pagos guardados. ' . self::RECEIPT_ASK] : ($formPrepaid !== null ? ['message' => "Pagos guardados. {$formPrepaid}"] : []),
        });
    }

    /**
     * Efectivo sin validar (paso 1, revisión): quién no puede guardar los pagos de este pedido: un rol fuera de la lista (la
     * pregunta 2) o, en un pedido entregado, quien no es el Admin. Se mira antes de tomar el candado del pedido y otra vez dentro.
     */
    private function paymentsDenied(Order $order): ?\Illuminate\Http\JsonResponse
    {
        $role = Auth::user()?->role?->description;
        if (!in_array($role, ['Admin', 'Gerente', 'Master', 'Vendedor'], true)) {
            return response()->json(['status' => false, 'message' => 'Los pagos los anota la vendedora o administración.'], 403);
        }
        if ($order->loadMissing('status')->status?->description === 'Entregado' && $role !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }
        // 23/12/2026: volver a guardar los pagos les pone la tasa de hoy y se pierden los Bs que hay que devolver
        if (\App\Services\Payments\UndeliveredRefunds::locksPayments(Auth::user(), $order)) {
            return response()->json(['status' => false, 'message' => \App\Services\Payments\UndeliveredRefunds::PAYMENTS_MESSAGE], 403);
        }

        return null;
    }

    /**
     * Efectivo sin validar (paso 1, dueño 17/12/2026; la pregunta 3: «cualquier cambio de método o monto quita las aprobaciones y lo
     * deja escrito; guardar lo mismo no quita nada»). Si los pagos cambiaron:
     * - la nota «Cambió los pagos — antes: … · ahora: …» (quien guardó queda como su autor; antes no quedaba qué se quitó) y su
     *   línea en el historial (ReceiptChecker::PAYMENTS_CHANGED: su hora es la del último cambio de pagos, la de la foto nueva);
     * - cada comprobante aprobado del pedido pierde la aprobación, con quién y cuándo lo había aprobado en el historial, y una
     *   nota que lo dice. Así la aprobación de una foto de cuando el pedido decía «efectivo» no le sirve a un pago móvil (truco 1).
     * Devuelve si cambiaron.
     */
    private function notePaymentsChange(Order $order, \Illuminate\Support\Collection $before, \Illuminate\Support\Collection $after): bool
    {
        $checker = \App\Services\Payments\ReceiptChecker::class;
        if ($checker::paymentLines($before) === $checker::paymentLines($after)) {
            return false;
        }
        $text = 'Cambió los pagos — antes: ' . $checker::paymentsText($before) . ' · ahora: ' . $checker::paymentsText($after) . '.';
        \App\Models\OrderUpdate::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'message' => $text]);
        \App\Models\OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => $checker::PAYMENTS_CHANGED, 'description' => $text,
            // (revisión) el último comprobante que tenía el pedido en este momento: la foto nueva tiene que ser posterior a él
            // (hasFreshReceipt). Por número y no por hora: una foto subida en el mismo segundo, antes del cambio, no es nueva.
            // Dueño, 28/12/2026: si solo se corrigió la moneda y la foto ya es de esa, vale la misma foto (lastReceiptAtChange)
            'properties' => ['before' => $checker::paymentLines($before), 'after' => $checker::paymentLines($after),
                'last_receipt_id' => $checker::lastReceiptAtChange($order, $before, $after)]]);

        $approved = \App\Models\ReceiptCheck::where('order_id', $order->id)->whereNotNull('reviewed_at')->with(['reviewer:id,names,surnames', 'receipt:id,original_name'])
            ->orderBy('id')->get();
        if ($approved->isEmpty()) {
            return true;
        }
        $who = [];
        foreach ($approved as $check) {
            $by = $check->reviewer ? trim($check->reviewer->names . ' ' . ($check->reviewer->surnames === '-' ? '' : (string) $check->reviewer->surnames)) : 'administración';
            $when = $check->reviewed_at->copy()->setTimezone(config('app.timezone'))->format('d/m/Y H:i');
            $name = $check->receipt?->original_name ?: 'sin nombre';
            $who[] = "«{$name}», aprobado por {$by} el {$when}";
            \App\Models\OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => 'receipt_approval_removed',
                'description' => "Se quitó la aprobación del comprobante «{$name}» (la había dado {$by} el {$when}) porque cambiaron los pagos.",
                'properties' => ['check_id' => $check->id, 'payment_receipt_id' => $check->payment_receipt_id, 'reviewed_by' => $check->reviewed_by,
                    'reviewed_at' => $check->reviewed_at->toDateTimeString(), 'review_note' => $check->review_note,
                    'before' => $checker::paymentLines($before), 'after' => $checker::paymentLines($after)]]);
            $check->forceFill(['reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null])->save();
        }
        $many = $approved->count() > 1;
        \App\Models\OrderUpdate::create(['order_id' => $order->id, 'user_id' => Auth::id(),
            'message' => 'Se quitó la aprobación de ' . ($many ? "{$approved->count()} comprobantes" : '1 comprobante') . ' porque cambiaron los pagos ('
                . implode('; ', $who) . '). Si ' . ($many ? 'siguen bien, hay que aprobarlos' : 'sigue bien, hay que aprobarlo') . ' otra vez.']);

        return true;
    }

    /** 23/12/2026: cambió «Ya pagó» (si se cobra o no al entregar): el tablero y la ventana abiertos de la agencia lo ven al momento. */
    /** Dueño, 28/12/2026: sin el comprobante, la encomienda no queda «Ya pagó». */
    private const RECEIPT_ASK = 'Falta el comprobante: súbelo para que la encomienda quede «✅ Ya pagó».';

    /**
     * Dueño, 28/12/2026: al subir o borrar un comprobante, la encomienda queda «Ya pagó» o deja de estarlo, y se les avisa en vivo a las
     * pantallas abiertas. $wasMissing: si antes le faltaba el comprobante. Devuelve la frase para el mensaje (vacía si no cambió nada).
     */
    private function syncPrepaidWithReceipts(Order $order, bool $wasMissing): string
    {
        $order = $order->fresh();
        $change = $order->courier_shipment
            ? DB::transaction(fn () => \App\Services\Orders\DeliveryCase::syncPrepaid($order, (float) $order->payments()->sum('amount'))) : null;
        $now = $order->fresh();
        $missing = $now->payment_receipt_missing;
        if ($change !== null || $missing !== $wasMissing) {
            $this->tellPrepaidChanged($order);
        }

        return match (true) {
            // también la que ya tenía la marca de antes y solo le faltaba la foto
            $change === true || ($wasMissing && !$missing && $now->prepaid_at && $now->courier_shipment) => ' La encomienda quedó «✅ Ya pagó»: la agencia no cobra.',
            $missing && !$wasMissing => $order->courier_shipment ? ' ' . self::RECEIPT_ASK : ' Falta el comprobante de un pedido que dice «Ya pagó»: revísalo antes de cobrar.',
            default => '',
        };
    }

    private function tellPrepaidChanged(Order $order): void
    {
        rescue(fn () => event(new \App\Events\OrderUpdated($order->fresh('payments')))); // con los pagos: la plantilla de la agencia sale de ellos
    }

    /** .60: el Admin cambia a mano la cuenta de pago móvil de una orden (por ejemplo, si el banco le bloqueó una). */
    public function updatePaymentAccount(Request $request, Order $order, \App\Services\Payments\PaymentAccounts $accounts)
    {
        $data = $request->validate(['company_account_id' => 'required|integer|exists:company_accounts,id']);
        $account = \App\Models\CompanyAccount::findOrFail($data['company_account_id']);
        if ($account->method !== \App\Services\Payments\PaymentAccounts::KIND || !$account->is_active) {
            return response()->json(['status' => false, 'message' => 'Elige una cuenta de pago móvil activa.'], 422);
        }
        if ((int) $order->payment_account_id !== $account->id) {
            $accounts->change($order, $account, Auth::id());
        }

        return response()->json(['status' => true, 'payment_account' => \App\Services\Payments\PaymentAccounts::present($account)]);
    }

    public function autoAssignCities()
    {
        $orders = Order::whereNull('city_id')->with('client')->get();
        $count = 0;

        foreach ($orders as $order) {
            /** @var \App\Models\Order $order */
            $cityName = $order->client->city ?? $order->client->province;
            if ($cityName) {
                // Busqueda flexible
                $cityMatch = City::where('name', 'LIKE', trim($cityName))->first();
                if ($cityMatch) {
                    $order->city_id = $cityMatch->id;
                    $order->save();
                    $count++;
                }
            }
        }

        return response()->json([
            'status' => true,
            'message' => "Se han asignado ciudades a $count órdenes.",
            'updated_count' => $count
        ]);
    }



    /**
     * Si el usuario puede ver o tocar una orden. La regla vive en OrderAccess y la usa también el
     * middleware order.access, que protege las acciones sobre una orden.
     */
    private function userCanAccessOrder(\App\Models\Order $order, $user): bool
    {
        return \App\Services\Orders\OrderAccess::can($user, $order);
    }

    /**
     * De qué vendedoras ve órdenes una vendedora en las listas. Por defecto, solo las suyas. La Líder,
     * con ?scope=group, las de todo su grupo (y con ?seller_id=, las de una de ellas). El grupo lo
     * decide el servidor a partir de su membresía; nunca se toman IDs enviados por el cliente.
     *
     * @return int[]
     */
    private function visibleAgentIds($user, Request $request): array
    {
        if ($request->get('scope') === 'group' && ($group = $user->ledGroup())) {
            return $group->openMembers()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        }

        return [(int) $user->id];
    }

    public function show($id)
    {
        $order = \App\Models\Order::with([
            'client',
            'agent',
            'status',
            'products.product',   // 👈 importante
            'products.upsellUser', // 👈 importante para mostrar quien hizo el upsell
            'updates.user.role',
            'cancellations.user',
            'deliveryReviews', // 👈 enviamos al front
            'locationReviews', // 👈 enviamos al front
            'rejectionReviews', // 👈 enviamos al front
            'payments', // 👈 incluimos pagos
            'paymentAccount', // .60: la cuenta de pago móvil de la orden
            'paymentReceipts.check', // 👈 Payment Receipts Gallery, con la revisión de la IA
            'agency', // 👈 incluimos agencia (viejo)
            'city', // .149: la ciudad del pedido (antes la pantalla mostraba la que escribió el cliente)
            'warehouse', // 👈 incluimos agencia regional (nuevo SCM)
            'postponements.user', // 👈 incluimos historial de reprogramación
            'shop', // 👈 incluimos tienda
            'returnOrders', // 👈 devoluciones creadas desde esta orden
            'parentOrder', // 👈 orden padre si es devolución
        ])->findOrFail($id);

    // 🔒 AISLAMIENTO DE DATOS POR ROL
    $user = \Illuminate\Support\Facades\Auth::user();
    if (!$this->userCanAccessOrder($order, $user)) {
        return response()->json(['status' => false, 'message' => 'No tienes permiso para ver esta orden.'], 403);
    }
    // Revisión en pantalla (16/12/2026): de quien escribió cada nota, a la agencia solo le llega su rol y su color (la nota dice
    // «Vendedor»), nunca el nombre, el teléfono, la dirección ni el correo de la vendedora
    if ($user->role?->description === 'Agencia') {
        $order->updates->each(fn ($u) => $u->user && (int) $u->user->id !== (int) $user->id ? $u->user->setVisible(['id', 'color', 'role_id', 'role']) : null);
        // .265: lo mismo con quien pidió una cancelación o reprogramó el pedido: solo su número y su rol
        $order->cancellations->each(fn ($c) => $c->user && (int) $c->user->id !== (int) $user->id ? $c->user->setVisible(['id', 'role_id']) : null);
        $order->postponements->each(fn ($p) => $p->user && (int) $p->user->id !== (int) $user->id ? $p->user->setVisible(['id', 'role_id']) : null);
    }

        // 📦 CHECK STOCK AVAILABILITY (por producto y por variante, tarea 4)
        $stockCheck = $order->getStockDetails();
        // 25/12/2026: con la pieza ya descontada (va con el motorizado) el pedido no necesita otra: el aviso era falso y decía que no se podía entregar
        $hasStockWarning = $stockCheck['has_warning'] && !$order->isStockDeducted();
        $variantOptions = $this->variantOptions($order);

        // Si quieres devolver items “planchados” (recomendado para front):
        // La venta extra: la línea que sumó el cliente en el formulario dice «La sumó el cliente en el formulario»
        $clientExtra = \App\Services\Storefront\StorefrontOrders::extraOf($order->id);
        // Revisión en pantalla (16/12/2026): la agencia no ve quién vendió el upsell (es el nombre de la vendedora)
        $agencyViews = $user->role?->description === 'Agencia';
        $items = $order->products->map(function ($op) use ($stockCheck, $variantOptions, $clientExtra, $agencyViews) {
            $productStock = $stockCheck['lines'][$op->id] ?? $stockCheck['items'][$op->product_id] ?? ['available' => 0, 'has_stock' => false];
            return [
                'id'        => $op->id,
                'product_id' => $op->product_id,
                'variant_id' => $op->variant_id,
                'variant_title' => $op->variant_id ? $op->size : null,
                // .249: en una orden de cambio, la talla que devuelve el cliente (variant_id es la que se lleva)
                'returned_variant_id' => $op->returned_variant_id,
                'returned_size' => $op->returned_variant_id ? $op->returnedVariant?->title : null,
                'variants'  => $variantOptions[$op->product_id] ?? [], // para cambiar la talla, con lo que hay de cada una
                'showable_name' => $op->showable_name ?? ($op->product->showable_name ?? null),
                'title'     => $op->title ?? ($op->product->title ?? $op->product->name ?? 'Producto'),
                'sku'       => $op->product->sku ?? null,
                'image'     => $op->image ?? $op->product->image ?? null,
                'price'     => (float) $op->price,
                'quantity'  => (int) $op->quantity,
                'subtotal'  => (float) $op->price * (int) $op->quantity,
                'is_upsell' => (bool) $op->is_upsell,
                'upsell_user_name' => $agencyViews ? null : ($op->upsellUser?->names ?? null),
                'added_by_client' => \App\Services\Storefront\StorefrontOrders::addedByClient($op, $clientExtra),
                'stock_available' => $productStock['available'],
                'has_stock' => $productStock['has_stock'],
                'description'   => $op->description ?? ($op->product->description ?? null),
            ];
        });
        // Revisión de la S10 (trampa 1, regresiones 1): la agencia no ve el número de lo que tiene por contar («Por contar»)
        $blind = \App\Services\Inventory\Blind::forViewer($user);
        $items = $items->map(fn (array $item) => \App\Services\Inventory\Blind::orderItem($item, $blind));

        // Total calculado desde los items (si quieres validar el current_total_price)
        $computedTotal = $items->sum('subtotal');

        return response()->json([
            'status' => true,
            'order'  => [
                'id'                   => $order->id,
                'name'                 => $order->name,
                'currency'             => $order->currency,
                'current_total_price'  => $order->current_total_price ?? $computedTotal,
                // devoluciones = reembolsos (tarea 3b). A la agencia no le llega lo devuelto de un pedido que no se entregó (23/12/2026)
                'refunded_usd'         => !\App\Services\Payments\UndeliveredRefunds::visibleTo($user) && \App\Services\Payments\UndeliveredRefunds::applies($order) ? 0.0 : (float) $order->refunded_usd,
                'undelivered_refund'   => !\App\Services\Payments\UndeliveredRefunds::visibleTo($user) ? null : \App\Services\Payments\UndeliveredRefunds::summary($order, $user),
                'client'               => $order->client,
                // La ficha los necesita para mostrar el chat interno (Fran, 2026-10-02: no se veía en la orden)
                'agent_id'             => $order->agent_id,
                'agency_id'            => $order->agency_id,
                // .224: el motorizado de la agencia que lo lleva (o lo llevó): el panel lo trae puesto al pasar a «En ruta»
                'rider_name'           => $order->getAttribute('rider_name'),
                'rider_at'             => $order->getAttribute('rider_at'),
                'agent'                =>(\Illuminate\Support\Facades\Auth::user()->role?->description === 'Agencia') ? null : $order->agent,
                'status'               => $order->status,
                'products'             => $items,
                'updates'              => $order->updates,
                'cancellations'        => $order->cancellations,
                'delivery_reviews'     => $order->deliveryReviews, 
                'location_reviews'     => $order->locationReviews,
                'rejection_reviews'    => $order->rejectionReviews,
                // El formulario en 2 pasos (2A): el teléfono desde donde pagó, solo para la vendedora, su líder, el Admin, el Gerente y el Master
                'payments'             => tap($order->payments, fn () => \App\Services\Payments\PayerPhone::reveal($order, $user)),
                // .60: la cuenta de pago móvil a la que le paga el cliente (la plantilla de la agencia la trae al final)
                'payment_account'      => \App\Services\Payments\PaymentAccounts::present($order->paymentAccount),
                'payment_receipt'      => $order->payment_receipt,
                'payment_receipt_url'  => $order->payment_receipt_url,
                'reminder_at'          => $order->reminder_at,
                'binance_rate'         => \App\Models\Setting::where('key', '=', 'rate_binance_usd')->first()?->value ?? 0,
                'bcv_rate'             => \App\Models\Setting::where('key', '=', 'rate_bcv_usd')->first()?->value ?? 0,
                'eur_rate'             => \App\Models\Setting::where('key', '=', 'rate_bcv_eur')->first()?->value ?? 0,
                'agency'               => $order->agency,
                // .149: la ciudad del pedido (la pantalla mostraba siempre la que escribió el cliente)
                'city_id'              => $order->city_id,
                // .266 (revisión): qué agencia atiende la ciudad, solo para quien administra (como /cities: CityController::seesAgency).
                // En una ciudad compartida, a la agencia le llegaba el número de cuenta de la otra
                'city'                 => $order->city && !CityController::seesAgency() ? $order->city->makeHidden('agency_id') : $order->city,
                'shop'                 => $order->shop,
                'has_stock_warning'    => $hasStockWarning, // 👈 New flag
                // .266 (dueño, 17/12/2026: «las agencias no deben poder ver ningún dato de otra agencia»): dónde más hay stock es
                // solo para quien puede reasignar; a la agencia y al repartidor no les llega
                'stock_elsewhere'      => ($order->status?->description === \App\Constants\OrderStatus::SIN_STOCK
                    && !\App\Services\Agencies\AgencyPrivacy::isField(\Illuminate\Support\Facades\Auth::user()))
                    ? $order->getStockAvailabilityElsewhere()
                    : [], // 👈 Almacenes con stock útil cuando está en "Sin Stock"
                'novedad_type'         => $order->novedad_type,
                'novedad_description'  => $order->novedad_description,
                'novedad_resolution'   => $order->novedad_resolution,
                // 26/12/2026: «Falta que la agencia diga si se entregó»
                'waits_delivery_answer' => app(\App\Services\Inventory\DeliveredQuestions::class)->agencyFor($order) !== null,
                'location'             => $order->location,
                // Envío por encomienda (Fran, 2026-10-12): la agencia ve a quién se manda y la vendedora ve lo que guardó
                // (sin esto, al abrir la orden el check salía vacío y la agencia no veía los datos: 21/10, #9079)
                'courier_shipment'            => $order->courier_shipment,
                'courier_recipient_name'      => $order->courier_recipient_name,
                'courier_recipient_id_number' => $order->courier_recipient_id_number,
                'courier_recipient_phone'     => $order->courier_recipient_phone,
                // .168: la empresa y la oficina donde retira (formulario de la tienda o la vendedora), y si ya pagó
                'courier_company'             => $order->courier_company,
                'courier_office'              => $order->courier_office,
                // .173: la foto de la guía de MRW o Zoom (la sube la agencia o la operadora; sin ella no se entrega)
                'courier_guide_photo_url'     => \App\Services\Orders\DeliveryCase::guidePhotoUrl($order),
                'courier_guide_at'            => $order->courier_guide_at?->toDateTimeString(),
                // 30/12/2026: cuándo sale, en su viaje a MRW o a Zoom (Agencies\CourierTrips)
                'courier_trip'                => rescue(fn () => app(\App\Services\Agencies\CourierTrips::class)->forOrder($order)),
                'prepaid'                     => \App\Services\Storefront\PrepaidState::forViewer($order, $user),
                // .242 (tienda-4): «El cliente volvió a enviar el formulario» con lo que cambió (la agencia no lo ve)
                'storefront_changes'          => $user?->role?->description === 'Agencia' ? [] : \App\Services\Storefront\StorefrontOrders::changesOf($order, $user),
                'cash_received'        => $order->cash_received,
                'change_amount'        => $order->change_amount,
                'change_covered_by'    => $order->change_covered_by,
                'change_amount_company' => $order->change_amount_company,
                'change_amount_agency'  => $order->change_amount_agency,
                'change_method_company' => $order->change_method_company,
                'change_method_agency'  => $order->change_method_agency,
                'change_rate'           => $order->change_rate,
                'change_payment_details' => $order->change_payment_details,
                'change_receipt'        => $order->change_receipt,
                'change_receipt_url'    => $order->change_receipt_url,
                'change_approval'       => ChangeRules::approvalState($order),
                'receipt_checks_mode'   => \App\Services\Payments\ReceiptChecker::mode(),
                'postponements'         => $order->postponements,
                // .241 (pedidos-4): a qué Programado puede llevarlo quien lo mira; vacío, «Postponer Orden» no le sale
                'postpone_targets'      => PostponeRules::allowedTargets($user, $order),
                'is_return'             => $order->is_return,
                'is_exchange'           => $order->is_exchange,
                // .249: por qué cambia el cliente (null en los cambios de antes)
                'exchange_reason'       => $order->exchange_reason,
                'exchange_reason_label' => \App\Constants\ReturnReasons::label($order->exchange_reason),
                'exchange_reason_note'  => $order->exchange_reason_note,
                'parent_order_id'       => $order->parent_order_id,
                'parent_order'          => $order->parentOrder,
                'return_orders'         => $order->returnOrders,
                'receipts_gallery'      => $order->paymentReceipts->toArray(),
            // El Delivery Express que va en el total (dueño, 22/12/2026: «el sistema está mostrando un monto distinto»): solo al Admin y
            // al Gerente; a los demás la clave ni les llega (regla 16 de la tienda)
            ] + (in_array($user->role?->description, ['Admin', 'Gerente'], true) ? ['express_fee' => $order->express_fee] : []),
        ]);
    }
    /**
     * Un doble toque en "Confirmar entrega" o "En ruta" manda dos solicitudes iguales en el mismo segundo: las dos leían
     * el estado viejo y cada una abría su carrera de agencia (14/10/2026: 9 carreras de más). Los cambios de estado de
     * una orden se atienden de a uno; si mientras esperaba otra solicitud ya dejó la orden en ese estado, esta no repite
     * nada y responde lo mismo.
     */
    /**
     * panel-y-reportes-12 (la pregunta 59, «UNA lista que junte las dos»): qué lista de motivos pide el panel. went_out: el pedido
     * ya salió con el motorizado (al cancelarlo, la lista de la puerta; Orders\Rejections::wentOut). suggested: el motivo que
     * eligió el Master en su solicitud pendiente, para ofrecerlo ya marcado al pasarlo a «Rechazado». Solo lee.
     */
    public function doorReasons(Order $order)
    {
        $order->loadMissing('status');
        $pending = \App\Support\SchemaCheck::hasColumn('order_rejection_reviews', 'reason')
            ? $order->rejectionReviews()->where('status', 'pending')->latest('id')->first(['id', 'reason', 'request_note']) : null;

        return response()->json([
            'went_out' => Rejections::wentOut($order),
            'suggested' => Rejections::reason($pending?->reason),
            'suggested_note' => $pending && Rejections::reason($pending->reason) ? Rejections::note($pending->request_note) : null,
            'reasons' => Rejections::forScreen(),
            // dueño, 23/12/2026: si el cliente ya pagó, la ventana avisa que queda por devolver (a la agencia y al repartidor no les llega)
            'client_paid' => \App\Services\Payments\UndeliveredRefunds::visibleTo(Auth::user())
                ? rescue(fn () => \App\Services\Payments\UndeliveredRefunds::debt($order)) : null,
        ]);
    }

    /**
     * negocio-3: el historial del cliente de un pedido, para una tarjeta que llega en vivo (el evento no lo trae: también va al
     * canal de la agencia). Solo la vendedora del pedido (o su líder), el Admin, el Gerente y el Master (order.access y el rol).
     * Solo lee: un pedido por llamada.
     */
    public function clientHistory(Order $order)
    {
        if (!ClientHistory::visibleTo(Auth::user()?->role?->description)) {
            return response()->json(['status' => false, 'message' => 'No tienes acceso a esto.'], 403);
        }

        return response()->json(['client_history' => app(ClientHistory::class)->forOrders([$order])[$order->id] ?? null]);
    }

    public function updateStatus(Request $request, Order $order, CommissionService $commissionService)
    {
        $statusBefore = (int) $order->status_id;
        // .266: si quien llama ya tiene el candado («Confirmar con el botón», LOCK_HELD), no se pide otra vez
        $lock = $request->attributes->get(self::LOCK_HELD) ? null : Cache::lock("order-status:{$order->id}", 60);
        try {
            $lock?->block(20);
        } catch (LockTimeoutException $e) {
            return response()->json(['status' => false, 'message' => 'La orden se está actualizando. Intenta de nuevo en unos segundos.'], 409);
        }

        try {
            $order->refresh();
            $targetId = $request->has('status')
                ? (int) Status::where('description', (string) $request->input('status'))->value('id')
                : (int) $request->input('status_id');
            if ($targetId && (int) $order->status_id === $targetId && $statusBefore !== $targetId) {
                return response()->json([
                    'status' => true,
                    'message' => 'Estado actualizado',
                    'order' => $this->hideAgentFromAgency($order->fresh(['status', 'client', 'agent', 'agency', 'deliverer'])),
                ]);
            }

            return $this->applyStatus($request, $order, $commissionService);
        } finally {
            $lock?->release();
        }
    }

    private function applyStatus(Request $request, Order $order, CommissionService $commissionService)
    {
        try {
            // Permitir busqueda por nombre ('status') o ID ('status_id')
            $request->validate([
                'status'    => 'required_without:status_id|string|exists:statuses,description',
                'status_id' => 'required_without:status|integer|exists:statuses,id',
            ]);

            // 🔒 LOCK: Si ya está Entregado, nadie (salvo Admin) puede cambiar el status
            if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
                 return response()->json(['status' => false, 'message' => 'La orden ya fue entregada. Solo un Admin puede modificarla.'], 403);
            }

            // 2. Resolver el objeto Status
            if ($request->has('status')) {
                $targetStatus = Status::where('description', $request->status)->firstOrFail();
            } else {
                $targetStatus = Status::findOrFail($request->status_id);
            }

            $newStatusId = $targetStatus->id;
            $newStatusRaw = $targetStatus->description;

            // .241 (pedidos-4; el dueño, 15/12/2026: «De la 4 estoy de acuerdo con la A», la (b) del cruce): un pedido «Cancelado»
            // lo saca solo el dueño (Admin), a cualquier estado. Antes del flujo, porque el Gerente y el Master no tienen lista y
            // lo sacaban desde el menú. La excepción (la vendedora del pedido a «Llamado 1» con «Todavía lo quiero») la deja
            // pasar CancelledLock y sigue abajo con su flujo. Se corta antes de guardar nada: sin historial y sin aviso a n8n.
            if ($cancelledProblem = CancelledLock::problem(Auth::user(), $order, $newStatusRaw)) {
                return response()->json(['status' => false, 'message' => $cancelledProblem], 403);
            }

            // 23/12/2026 (dueño): nada sale a la agencia ni a la calle mientras ella no firme su inventario (Inventory\InventoryPause)
            if ($waits = app(\App\Services\Inventory\InventoryPause::class)->blocks($order, $newStatusRaw)) {
                return response()->json(['status' => false, 'message' => $waits], 422);
            }
            // 26/12/2026 (dueño): en el inventario completo, la novedad que salió espera a que la agencia diga si se entregó. Marcarla «Entregado»
            // es esa respuesta, la dé quien la dé (Inventory\DeliveredQuestions)
            $questions = app(\App\Services\Inventory\DeliveredQuestions::class);
            if ($waits = $questions->blocks($order, $newStatusRaw, Auth::user())) {
                return response()->json(['status' => false, 'message' => $waits, 'waits_delivery_answer' => true], 422);
            }
            $answersFor = $newStatusRaw === OrderStatus::ENTREGADO ? $questions->agencyFor($order) : null;

            // 30/12/2026 (dueño): las encomiendas salen juntas en su viaje a MRW o a Zoom; la agencia no saca una suelta. $trip: es ese viaje
            // (o la foto de la guía, que lo pasa a «Entregado») quien hace este cambio (Agencies\CourierTrips)
            $trip = (bool) $request->attributes->get(\App\Services\Agencies\CourierTrips::FLOW);
            if (!$trip && ($together = \App\Services\Agencies\CourierTrips::blocks(Auth::user(), $order, $newStatusRaw))) {
                return response()->json(['status' => false, 'message' => $together, 'courier_trip' => true], 422);
            }

            // 🛡️ RESTRICCIÓN DE FLUJO POR ROL (Rule Enforcement)
            $userRole = Auth::user()->role?->description;
            if ($answersFor !== null && !in_array($userRole, ['Admin', 'Gerente', 'Master'], true) && ($payment = $questions->paymentFirst($order))) {
                return response()->json(['status' => false, 'message' => $payment, 'payment_first' => true], 422);
            }
            // Roles exentos de validación de flujo
            $superRoles = ['Admin', 'Gerente', 'Master'];

            if (!$trip && !in_array($userRole, $superRoles)) {
                $transitions = config("order_flow.{$userRole}.transitions");

                if ($transitions) {
                    $currentStatusRaw = $order->status?->description ?? OrderStatus::NUEVO;
                    
                    if ($currentStatusRaw && $newStatusRaw) {
                        $allowedNext = $transitions[$currentStatusRaw] ?? [];
                        // .241 (pedidos-4, la única excepción a «un cancelado lo saca solo el dueño»; decisión del dueño
                        // del 15/12/2026, la (b) del cruce, ver CancelledLock): si el cliente tocó «Todavía lo quiero» en
                        // las 72 horas de la pregunta «¿Te lo entregaron?», la vendedora del pedido lo reabre en «Llamado 1»
                        if ($currentStatusRaw === OrderStatus::CANCELADO && StillWantsReopen::allows(Auth::user(), $order)) {
                            $allowedNext = [StillWantsReopen::TARGET];
                        }
                        if ($userRole === 'Agencia' && $answersFor === (int) Auth::id()) {
                            $allowedNext[] = OrderStatus::ENTREGADO; // «Sí, se entregó»
                        }

                        if (!in_array($newStatusRaw, $allowedNext)) {
                            return response()->json([
                                'status' => false,
                                'message' => "⛔ ACCIÓN NO PERMITIDA: Como {$userRole}, no puedes pasar de '{$currentStatusRaw}' a '{$newStatusRaw}'. Sigue el flujo establecido."
                            ], 422);
                        }
                    }
                }
            }

            // .241 (pedidos-4; revisión, 15/12/2026): un «Programado…» por este PUT directo (el panel nunca lo hace: los dos abren
            // «Postponer Orden») sigue las mismas reglas que POST /postpone (una entregada, solo el Admin; la agencia, nunca). Un
            // cancelado ya lo frenó CancelledLock arriba. A los roles con lista de flujo no les cambia nada (la regla 7 ya los
            // frenó arriba con lo mismo).
            $currentForPostpone = $order->status?->description ?? OrderStatus::NUEVO;
            if (in_array($newStatusRaw, PostponeRules::TARGETS, true) && $newStatusRaw !== $currentForPostpone
                && ($problem = PostponeRules::problem(Auth::user(), $order, $newStatusRaw))) {
                return response()->json(['status' => false, 'message' => $problem[0]], $problem[1]);
            }

            // Dueño (2026-10-29): quien cancela escribe el motivo; se guarda para analizarlo (Orders\Cancellations)
            $isCancelling = $newStatusRaw === OrderStatus::CANCELADO && $order->status?->description !== OrderStatus::CANCELADO;
            // panel-y-reportes-12 (la pregunta 59, «UNA lista que junte las dos»): un pedido que ya salió con el motorizado se
            // cancela con la lista de la puerta, la misma de «Rechazado» (Orders\Rejections)
            $door = $isCancelling && Rejections::wentOut($order);
            $cancelReason = $isCancelling ? Cancellations::reason($request->input('cancel_reason')) : null;
            $cancelCategory = $isCancelling ? Cancellations::category($request->input('cancel_category'), $door) : null;
            if ($isCancelling && !$cancelReason) {
                return response()->json(['status' => false, 'message' => Cancellations::missingReasonMessage(), 'cancel_reason_required' => true,
                    'door_reasons' => $door], 422);
            }
            // Y el motivo de la lista (dueño, 2026-10-29), para agruparlos en el panel del dueño
            if ($isCancelling && !$cancelCategory) {
                return response()->json(['status' => false, 'message' => Cancellations::missingCategoryMessage($door), 'cancel_reason_required' => true,
                    'door_reasons' => $door], 422);
            }

            // panel-y-reportes-12 = negocio-5 (dueño, 14/12/2026): «Rechazado» pide por qué no lo recibió, de la lista (con «Otro»,
            // la nota). El Admin y el Gerente lo ponen directo: si el pedido tenía la solicitud del Master pendiente y no eligieron
            // otro, vale el motivo del Master, y la solicitud se cierra sola como aprobada. El Master lo pide (abajo, su solicitud).
            $isRejecting = $newStatusRaw === OrderStatus::RECHAZADO && $order->status?->description !== OrderStatus::RECHAZADO;
            $pendingReview = $isRejecting ? $order->rejectionReviews()->where('status', 'pending')->latest('id')->first() : null;
            $rejectReason = $isRejecting ? Rejections::reason($request->input('reject_reason')) : null;
            $rejectNote = $isRejecting ? Rejections::note($request->input('reject_note')) : null;
            if ($isRejecting && $rejectReason === null && $pendingReview && Rejections::reason($pendingReview->reason ?? null) !== null
                && in_array($userRole, ['Gerente', 'Admin', 'Agencia'], true)) {
                $rejectReason = $pendingReview->reason;
                $rejectNote = Rejections::note($pendingReview->request_note);
            }
            if ($isRejecting && ($rejectProblem = Rejections::problem($rejectReason, $rejectNote))) {
                return response()->json(['status' => false, 'message' => $rejectProblem, 'reject_reason_required' => true,
                    'suggested' => Rejections::reason($pendingReview?->reason ?? null)], 422);
            }

            // Actualizar request con el ID resuelto para compatibilidad con código legacy abajo
            $request->merge(['status_id' => $newStatusId]);

            // Cargar statuses críticos desde constantes
            $statusEntregado = Status::where('description', '=', OrderStatus::ENTREGADO)->first();
            $statusEnRuta = Status::where('description', '=', OrderStatus::EN_RUTA)->first();
            $statusCambioUbicacion = Status::where('description', '=', OrderStatus::CAMBIO_UBICACION)->first();
            $statusAsignarAgencia = Status::where('description', '=', OrderStatus::ASIGNAR_A_AGENCIA)->first();
            $statusCancelado = Status::where('description', '=', OrderStatus::CANCELADO)->first();
            $statusRechazado = Status::where('description', '=', OrderStatus::RECHAZADO)->first();
            $statusNuevo = Status::where('description', '=', OrderStatus::NUEVO)->first();

            // Fran (2026-10-03): no pasa a "Asignar a agencia" si a un producto con tallas le falta la talla
            if ($statusAsignarAgencia && (int) $statusAsignarAgencia->id === (int) $request->status_id
                && ($missing = $this->missingSizeMessage($order))) {
                return response()->json(['status' => false, 'message' => $missing], 422);
            }

            // Fran (2026-10-12): tampoco sin un link de Maps válido ni, en una encomienda, sin los datos de quien la recibe
            if ($statusAsignarAgencia && (int) $statusAsignarAgencia->id === (int) $request->status_id
                && (int) $order->status_id !== (int) $statusAsignarAgencia->id && ($problem = self::locationProblem($order))) {
                return response()->json(['status' => false, 'message' => $problem], 422);
            }

            // 🏬 Logística propia (Fran, 21/10, R3): en una ciudad con centro activo, "Asignar a agencia" manda la orden al
            // centro, que la da a un rider o, si no hay, a la agencia de respaldo (§19). Sale del almacén del centro y sin
            // agencia; la fila logística la crea LogisticsOrderObserver. Una agencia elegida a mano se respeta.
            $center = null;
            if ($statusAsignarAgencia && (int) $statusAsignarAgencia->id === (int) $request->status_id
                && (int) $order->status_id !== (int) $statusAsignarAgencia->id && !$order->agency_locked
                && ($center = app(\App\Services\Logistics\Centers::class)->forOrder($order))) {
                $order->agency_id = null;
                $order->warehouse_id = $center->warehouse_id;
                $order->city_id = $center->city_id;
                $order->delivery_cost = $center->city?->delivery_cost_usd ?? $order->delivery_cost;
            }

            // 🚚 Reparto entre las agencias de la ciudad (tareas 3c y 6): al pasar a "Asignar a agencia",
            // si nadie eligió la agencia a mano, se elige por % y cupo entre las que tienen stock.
            // Si todas las que tienen stock están llenas, no espera: se elige en partes iguales (Fran, 2026-09-30 y 2026-10-02).
            // Sin ciudad, sin agencias configuradas o sin stock en ninguna, sigue como antes.
            if ($statusAsignarAgencia && (int) $statusAsignarAgencia->id === (int) $request->status_id
                && (int) $order->status_id !== (int) $statusAsignarAgencia->id && !$order->agency_locked && !$center) {
                $router = app(\App\Services\Agencies\AgencyRouter::class);
                [$agency, $reason, $info] = $router->pick($order);
                if ($agency) {
                    $router->place($order, $agency);
                    if (!empty($info['todas_llenas'])) {
                        $router->noteOverflow($order, $agency, $info['city']);
                    }
                }
            }

            // 🛑 VALIDACIÓN DE STOCK ANTES DE PASAR A "Asignar a agencia", "Entregado" o "En ruta"
            if (($statusAsignarAgencia && (int) $statusAsignarAgencia->id === (int) $request->status_id) ||
                Status::whereKey($request->status_id)->value('description') === \App\Constants\OrderStatus::ASIGNADO_A_REPARTIDOR ||
                ($statusEntregado && (int) $statusEntregado->id === (int) $request->status_id) || 
                ($statusEnRuta && (int) $statusEnRuta->id === (int) $request->status_id)) {
                
                $isAdmin = Auth::user()->role?->description === 'Admin';
                
                // hasStock() ahora devuelve true si el stock ya fue descontado previamente (isStockDeducted)
                // (29/12/2026: ni si le alcanza con su propia pieza «Por devolver» en esa agencia, que es la que usa al apartar)
                if (!$isAdmin && !$order->hasStock()
                    && !($order->agency_id && app(OrderAvailability::class)->servesReturning($order, (int) $order->agency_id))) {
                    return response()->json([
                        'status' => false,
                        'message' => 'No hay suficiente stock en el almacén para procesar esta orden.',
                    ], 422);
                }
            }

        // Logística propia, §12 y §30: en una ruta de varias paradas el rider entrega en el orden oficial
        if ($statusEntregado && (int) $statusEntregado->id === (int) $request->status_id && Auth::user()?->role?->description === 'Repartidor'
            && ($logisticsRow = app(\App\Services\Logistics\LogisticsOrders::class)->active($order))
            && ($blocking = app(\App\Services\Logistics\Routes::class)->blockingStop($logisticsRow))) {
            return response()->json([
                'status' => false,
                'message' => "Primero entrega la parada {$blocking->route_stop} (orden {$blocking->order?->name}): la ruta va en ese orden.",
            ], 422);
        }

        // 1. Validar que existe comprobante de pago si se intenta cambiar a Entregado
        // SKIP for return/exchange orders - they don't require payments
        if ($statusEntregado && (int) $statusEntregado->id === (int) $request->status_id && !($order->is_return || $order->is_exchange)) {
            // .173 (dueño, 21/11): una encomienda no se entrega sin la foto de su guía (nadie, como el comprobante)
            if ($guideMissing = \App\Services\Orders\DeliveryCase::deliveryBlock((bool) $order->courier_shipment, $order->courier_guide_photo)) {
                return response()->json(['status' => false, 'message' => $guideMissing, 'courier_guide_missing' => true], 422);
            }
            if (empty($order->payment_receipt)) {
                return response()->json([
                    'status' => false,
                    'message' => 'No se puede marcar como entregado sin un comprobante de pago',
                ], 422);
            }
            // Efectivo sin validar, regla 106 (revisión; dueño 17/12/2026: «sí debe pedir comprobante… la agencia debe montar el
            // comprobante»): en un pedido pagado solo en efectivo (cashOnly) la revisión solo frena la foto de otra moneda, así que la foto
            // tiene que ser nueva: subida después del último cambio de pagos (no vale la de la vendedora ni la del formulario)
            $cashOnly = \App\Services\Payments\ReceiptChecker::cashOnly($order);
            if ($cashOnly && !\App\Services\Payments\ReceiptChecker::hasFreshReceipt($order)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Sube una foto nueva del cobro en efectivo (la misma de antes no sirve): la que hay es de antes del último cambio de pagos.',
                    'cash_receipt_missing' => true,
                ], 422);
            }

            // Fran (2026-10-03): el comprobante tiene que cuadrar con el pago (revisión con IA, modo "enforce"). .234: y el
            // pago del formulario con la tasa rara, aprobado por el Admin (en cualquier modo); el repartidor no tiene «Revisar
            // otra vez», así que su mensaje solo le pide la aprobación (y el de la tasa rara le dice a cada rol qué hacer)
            $role = Auth::user()?->role?->description;
            // Efectivo sin validar (paso 1, revisión; truco 22): antes de decidir se vuelven a comparar los comprobantes con los pagos
            // de ahora (sin llamar a la IA). La lectura de la IA guarda su resultado sin el candado del pedido y podía dejarlo
            // calculado con los pagos de un segundo antes (un «Verificado» de $10 cuando el pedido ya dice $40). Con un comprobante
            // «Revisando» sin aprobar no: ese ya frena por sí solo, y comparar ahora le pondría el resultado de su lectura vieja
            // (la de antes de «Revisar otra vez») en lugar de esperar la nueva. Con uno «Sin revisar» (la IA falló) tampoco, por lo mismo. (revisión) Ni en un pedido solo en efectivo: ahí la
            // revisión no usa ese resultado (la moneda se compara en deliveryBlockMessage, con los pagos de ahora) y comparar con otros pedidos es un costo en cada entrega
            if (!$cashOnly && !\App\Models\ReceiptCheck::where('order_id', $order->id)->whereIn('status', [\App\Models\ReceiptCheck::PENDING, \App\Models\ReceiptCheck::ERROR])->whereNull('reviewed_at')->exists()) {
                app(\App\Services\Payments\ReceiptChecker::class)->evaluateOrder($order);
            }
            if ($blocked = app(\App\Services\Payments\ReceiptChecker::class)->deliveryBlockMessage($order, $role !== 'Repartidor', $role)) {
                return response()->json(['status' => false, 'message' => $blocked, 'receipt_check_block' => true], 422);
            }

            $cashMethods = ['DOLARES_EFECTIVO', 'BOLIVARES_EFECTIVO', 'EUROS_EFECTIVO'];
            if (in_array($order->payment_method, ['EFECTIVO', 'Dolares']) || $order->payments()->whereIn('method', $cashMethods)->exists()) {
                $request->validate([
                    'cash_received' => 'required|numeric|min:0',
                    'change_covered_by' => 'required|in:agency,company,partial',
                ]);
                
                $order->cash_received = $request->cash_received;
                // El vuelto sale del efectivo recibido más lo pagado en digital, como en la gestión de vuelto. Con solo el
                // efectivo, un pago mixto daba menos vuelto y la validación de administración dejaba de valer (#5641,
                // 2026-10-27). El efectivo es el que se manda: el rider anota el que le dio el cliente.
                $digital = (float) $order->payments()->whereNotIn('method', $cashMethods)->sum('amount');
                $order->change_amount = max(0, (float) $request->cash_received + $digital - $order->current_total_price);
                $order->change_covered_by = $request->change_covered_by;

                if ($request->change_covered_by === 'company') {
                    $order->change_amount_company = $order->change_amount;
                    $order->change_amount_agency = 0;
                } elseif ($request->change_covered_by === 'agency') {
                    $order->change_amount_agency = $order->change_amount;
                    $order->change_amount_company = 0;
                } else {
                    $request->validate([
                        'change_amount_company' => 'required|numeric|min:0',
                        'change_amount_agency' => 'required|numeric|min:0',
                    ]);
                    $order->change_amount_company = $request->change_amount_company;
                    $order->change_amount_agency = $request->change_amount_agency;
                }
            }
            ChangeRules::normalize($order);
        }

        // Fran (2026-10-03): con pago mixto, el vuelto de la agencia se valida antes de que la orden siga
        if (in_array($newStatusRaw, ChangeRules::BLOCKED_STATUSES, true) && ($pending = ChangeRules::pendingMessage($order))) {
            return response()->json(['status' => false, 'message' => $pending, 'change_approval_pending' => true], 422);
        }

        // 1.5. 🛑 VALIDACIÓN PARA NOVEDAD SOLUCIONADA 🛑
        // Debe tener ubicación y pagos completos antes de marcarse como solucionada
        $statusNovedadSolucionada = Status::where('description', '=', OrderStatus::NOVEDAD_SOLUCIONADA)->first();
        if ($statusNovedadSolucionada && (int) $statusNovedadSolucionada->id === (int) $request->status_id) {
            
            // a) Validar Ubicación
            if (empty($order->location)) {
                 return response()->json([
                    'status' => false,
                    'message' => 'Se requiere una ubicación (coordenadas) para marcar como solucionada 📍',
                ], 422);
            }

            // b) Validar Pagos (Si no es retorno/cambio y tiene un monto que cobrar)
            if (!$order->is_return && !$order->is_exchange && $order->current_total_price > 0) {
                // Verificar existencia de pagos
                if ($order->payments()->count() === 0) {
                     return response()->json([
                        'status' => false,
                        'message' => 'Se requieren métodos de pago registrados para solucionar la novedad 💳',
                    ], 422);
                }

                // Verificar monto total cubierto
                $totalPaid = $order->payments()->sum('amount');
                // Use a small epsilon for float comparison
                if ($totalPaid < ($order->current_total_price - 0.01)) {
                     return response()->json([
                        'status' => false,
                        'message' => "El monto pagado ($" . number_format($totalPaid, 2) . ") es menor al total ($" . number_format($order->current_total_price, 2) . "). Debe cubrirse el total.",
                    ], 422);
                }

                // Verificar vuelto/excedente
                if ($totalPaid > ($order->current_total_price + 0.01)) {
                    if (empty($order->change_covered_by)) {
                        return response()->json([
                            'status' => false,
                            'message' => "El monto pagado excede el total. Debe registrar quién cubre el vuelto (Agencia/Empresa) 💸",
                        ], 422);
                    }
                }
            }
        }

        // 2. 🛑 INTERCEPCIÓN PARA APROBACIÓN DE CAMBIO DE UBICACION 🛑
        if ($statusCambioUbicacion && (int) $statusCambioUbicacion->id === (int) $request->status_id) {
            $userRole = Auth::user()->role?->description;
            if (!in_array($userRole, ['Gerente', 'Admin', 'Agencia'])) {
                
                // Verificar si ya existe una pendiente
                $existingPending = $order->locationReviews()->where('status', '=', 'pending')->first();
                if ($existingPending) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Ya existe una solicitud de aprobación de ubicación pendiente.',
                    ], 422);
                }

                $statusPorAprobar = Status::where('description', '=', OrderStatus::POR_APROBAR_UBICACION)->first();
                if (!$statusPorAprobar) {
                    // Fallback si por alguna razón no existe el status
                    return response()->json(['status' => false, 'message' => 'Error: Status de aprobación no encontrado'], 500);
                }
                
                // Cambiar estado a "Por aprobar cambio de ubicacion"
                $order->status_id = $statusPorAprobar->id;
                $order->save();

                // Crear Review (Observer will handle the activity log)
                \App\Models\OrderLocationReview::create([
                    'order_id' => $order->id,
                    'user_id' => Auth::id(),
                    'status' => 'pending',
                ]);

                return response()->json([
                    'status' => true,
                    'message' => 'Solicitud enviada. Un gerente debe aprobar el cambio de ubicación.',
                    'order' => $order->load(['status', 'locationReviews']),
                ]);
            }
        }

        // 3. 🛑 INTERCEPCIÓN PARA APROBACIÓN DE RECHAZO 🛑
        $statusRechazado = Status::where('description', '=', 'Rechazado')->first();
        if ($statusRechazado && (int) $statusRechazado->id === (int) $request->status_id) {
            $userRole = Auth::user()->role?->description;
            if (!in_array($userRole, ['Gerente', 'Admin', 'Agencia'])) {
                // 23/12/2026 (devolver lo pagado): ya está «Rechazado» (una pantalla vieja que lo pide otra vez): no vuelve a «Por
                // aprobar rechazo», que lo sacaría de ahí aunque ya se le haya devuelto el dinero al cliente
                if ((int) $order->status_id === (int) $statusRechazado->id) {
                    return response()->json(['status' => true, 'message' => 'El pedido ya estaba en «Rechazado».',
                        'order' => $this->hideAgentFromAgency($order->fresh(['status', 'client', 'agent', 'agency', 'deliverer']))]);
                }

                // Verificar si ya existe una pendiente
                $existingPending = $order->rejectionReviews()->where('status', '=', 'pending')->first();
                if ($existingPending) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Ya existe una solicitud de rechazo pendiente.',
                    ], 422);
                }

                $statusPorAprobar = Status::where('description', '=', OrderStatus::POR_APROBAR_RECHAZO)->first();
                if (!$statusPorAprobar) {
                    return response()->json(['status' => false, 'message' => 'Error: Status de aprobación no encontrado'], 500);
                }
                
                // Cambiar estado a "Por aprobar rechazo"
                $order->status_id = $statusPorAprobar->id;
                $order->save();

                // Crear Review (panel-y-reportes-12: con el motivo que eligió y su nota; pasan al pedido al aprobarse)
                \App\Models\OrderRejectionReview::create([
                    'order_id' => $order->id,
                    'user_id' => Auth::id(),
                    'status' => 'pending',
                ] + (\App\Support\SchemaCheck::hasColumn('order_rejection_reviews', 'reason') ? ['reason' => $rejectReason, 'request_note' => $rejectNote] : []));

                return response()->json([
                    'status' => true,
                    'message' => 'Solicitud enviada. Un gerente debe aprobar el rechazo.',
                    'order' => $order->load(['status', 'rejectionReviews']),
                ]);
            }
        }

        // 4. 🛑 INTERCEPCIÓN PARA ASIGNAR A AGENCIA (AUTO) 🛑 (no con centro logístico: la orden va al centro)
        if ($statusAsignarAgencia && (int) $statusAsignarAgencia->id === (int) $request->status_id && !$center) {
            // Si ya tiene agencia, no hacemos nada extra, solo seguimos
            if (!$order->agency_id) {
                $clientCityName = $order->client?->city;
                $cityMatch = null;

                if ($clientCityName) {
                    // Buscar ciudad por nombre (insensible a mayúsculas/minúsculas)
                    $cityMatch = \App\Models\City::whereRaw('UPPER(name) = ?', [strtoupper(trim($clientCityName))])->first();
                }

                if ($cityMatch && $cityMatch->agency_id) {
                    $order->city_id = $cityMatch->id;
                    $order->agency_id = $cityMatch->agency_id;
                    $order->delivery_cost = $cityMatch->delivery_cost_usd;
                } else {
                    // 🛑 RECHAZAR CAMBIO DE ESTADO
                    // Si no tiene ubicación válida, NO DEBE pasar a "Asignar a Agencia"
                    if (!$order->city_id && !$request->city_id && !$request->agency_id) {
                         return response()->json([
                            'status' => false,
                            'message' => 'No se puede enviar a Agencia sin una ubicación. La ciudad "' . ($clientCityName ?? 'Sin Ciudad') . '" no tiene agencia automática. Selecciona una manualmente.',
                            'require_manual_agency' => true
                        ], 422);
                    }
                }
            }
        }

        $oldStatusId = $order->status_id;

        $order->status_id = $request->status_id;

        // NOTA: Ya NO desasignamos cuando se programa para otro día
        // La vendedora mantiene la orden hasta que se cierre la tienda
        // La desasignación ocurre en el comando de cierre de tienda

        // 🔔 NOTIFICACIONES Y TIMER
        $statusNovedad = Status::where('description', '=', OrderStatus::NOVEDADES)->first();
        $statusNovedadSoluciodada = Status::where('description', '=', OrderStatus::NOVEDAD_SOLUCIONADA)->first();
        $statusProgramadoMasTarde = Status::where('description', '=', OrderStatus::PROGRAMADO_MAS_TARDE)->first();

        // Si cambia a Novedades
        if ($statusNovedad && (int)$statusNovedad->id === (int)$request->status_id && (int)$oldStatusId !== (int)$statusNovedad->id) {
            // // Notificar a Admins/Gerentes
            // $admins = User::whereHas('role', function($q){ $q->whereIn('description', ['Admin', 'Gerente']); })->get();
            // foreach ($admins as $admin) {
            //     /** @var \App\Models\User $admin */
            //     $admin->notify(new OrderNoveltyNotification($order, "Nueva novedad reportada en orden {$order->number_label}"));
            // }
            
            // 🔔 NEW: Notificar también a la vendedora asignada
            if ($order->agent) {
                $order->agent->notify(new OrderNoveltyNotification($order, "Atención: Se ha reportado una novedad en tu orden {$order->number_label}"));
            }
        }

        // Si cambia a Novedad Solucionada
        if ($statusNovedadSoluciodada && (int)$statusNovedadSoluciodada->id === (int)$request->status_id && (int)$oldStatusId !== (int)$statusNovedadSoluciodada->id) {
            if ($order->agent) {
                $order->agent->notify(new OrderNoveltyResolvedNotification($order, "Novedad solucionada en orden {$order->number_label}"));
            }
            // Notify Agency as well (Prevent double notification if logged user is the agency)
            if ($order->agency && $order->agency_id !== Auth::id()) {
                $order->agency->notify(new OrderNoveltyResolvedNotification($order, "Novedad solucionada en orden {$order->number_label}"));
            } elseif ($order->agency_id) {
                $agencyUser = User::find($order->agency_id);
                if ($agencyUser) {
                    $agencyUser->notify(new OrderNoveltyResolvedNotification($order, "Novedad solucionada en orden {$order->number_label}"));
                }
            }
        }

        // Si cambia a Programado para más tarde
        if ($statusProgramadoMasTarde && (int)$statusProgramadoMasTarde->id === (int)$request->status_id && (int)$oldStatusId !== (int)$statusProgramadoMasTarde->id) {
            // // Notificar a Admins/Gerentes
            // $admins = User::whereHas('role', function($q){ $q->whereIn('description', ['Admin', 'Gerente']); })->get();
            // foreach ($admins as $admin) {
            //     /** @var \App\Models\User $admin */
            //     $admin->notify(new OrderScheduledNotification($order, "Orden {$order->number_label} programada para más tarde"));
            // }
        }

        // ⏱️ TIMER: Si entra en "Asignar a agencia" o "En ruta", marcamos el inicio del cronómetro de 45 min
        if (($statusAsignarAgencia && (int)$statusAsignarAgencia->id === (int)$request->status_id) || 
            ($statusEnRuta && (int)$statusEnRuta->id === (int)$request->status_id)) {
            if (!$order->received_at) {
                $order->received_at = now();
            }
        }

        // Novedades
        if ($request->filled('novedad_type')) {
            $order->novedad_type = $request->novedad_type;
            $order->novedad_description = $request->novedad_description;
        }

        if ($request->filled('novedad_resolution')) {
            $order->novedad_resolution = $request->novedad_resolution;
        }

        $statusEnRuta = Status::where('description', '=', 'En ruta')->first();
        if ($statusEnRuta && (int)$statusEnRuta->id === (int)$order->status_id && (int)$oldStatusId !== (int)$statusEnRuta->id) {
            
            // 🛑 VALIDACIÓN AGENCIA: Solo pasar a En Ruta desde Solucionada si hubo cambio de ubicación
            $statusNovedadSolucionada = Status::where('description', '=', 'Novedad Solucionada')->first();
            // (una encomienda vuelve a salir en su viaje, sea cual sea la novedad: Agencies\CourierTrips)
            if (!$trip && $statusNovedadSolucionada && (int)$oldStatusId === (int)$statusNovedadSolucionada->id) {
                // Verificar tipo de novedad
                // Normalizamos el string por si acaso vienen con mayúsculas/tildes distintas
                if (stripos($order->novedad_type, 'bicaci') === false) { // Busca 'ubicaci' de Ubicación
                     return response()->json([
                        'status' => false,
                        'message' => '⛔ SOLO se puede volver a poner "En Ruta" si la novedad fue por "Cambio de ubicación".',
                    ], 422);
                }
            }

            $order->was_shipped = true;
            $order->shipped_at = now();

            // Agencia por ciudad solo si la orden no tiene una: la asignada a mano se respeta (tarea 3, punto 3).
            // Una orden del centro logístico que sale con un rider propio no lleva agencia (§11).
            if (!$order->agency_id && $order->city_id && !app(\App\Services\Logistics\LogisticsOrders::class)->active($order)) {
                $city = \App\Models\City::find($order->city_id);
                if ($city && $city->agency_id) {
                    $order->agency_id = $city->agency_id;
                    $order->delivery_cost = $city->delivery_cost_usd;
                }
            }

            // La carrera de la agencia (y su pago) se registra en OrderLogisticsObserver → AgencyTrips
        }

        // .224 (dueño, 14/12/2026: «que nunca pase por alto eso»): la agencia dice qué motorizado lleva el pedido al pasarlo a
        // «Asignado a repartidor» o a «En ruta»; sin nombre no sale (Admin y Gerente pueden dejarlo vacío). Va después de los
        // demás frenos: el nombre se anota solo si el pedido de verdad sale. La carrera y el caso «Por devolver» lo copian.
        // S6: el motorizado se elige de «Mis motorizados» (rider_id) o se escribe su nombre (rider_name); motorizado sin teléfono
        // (dueño, 15/12/2026: «simplemente el nombre del motorizado»): el nombre nuevo de la agencia queda solo en su lista, sin
        // pedir nada más (si llega un teléfono o la marca del panel de antes, se ignoran). S7: el que tiene piezas sin devolver no
        // sale con un pedido nuevo (rider_blocked, con lo que tiene y cómo se destraba)
        $departure = app(\App\Services\Agencies\AgencyRiders::class)->departure($order, Auth::user(), $request->input('rider_name'),
            Status::whereKey($oldStatusId)->value('description'), $newStatusRaw, $request->input('rider_id'));
        if (!$departure['ok']) {
            return response()->json(['status' => false, 'message' => $departure['message'], 'rider_name_required' => true]
                + array_intersect_key($departure, ['rider_blocked' => true]), 422);
        }
        // S1 (dueño, 15/12/2026: «Volver a salir otro día pide confirmar primero»): si el pedido volvió de la calle y nadie tocó
        // «Llegó», antes de salir otra vez la agencia responde «¿Está aquí la Wake Easy del #55600?» (street_hold_answer: here
        // o not_back). El mismo día con el mismo motorizado es la misma pieza: sale sin preguntas. Admin, Gerente y Master no
        // tienen que responder (como el motorizado). Va antes de la carrera y del stock (los observers, al guardar).
        // Revisión de la S1 (15/12/2026): también antes de «Entregado» si el pedido no viene de la calle (G2: la re-entrega desde
        // «Novedad Solucionada»); responde todo rol que no sea Admin, Gerente ni Master (B1; el repartidor de la logística
        // propia no tiene «Por confirmar»); «No ha vuelto» solo si hay otra pieza en el estante (m2); y la respuesta se anota
        // solo si el pedido de verdad se guarda (B3: CustodyCases::queueAnswer, la aplica settleHolds al moverse el pedido).
        $custody = app(\App\Services\Inventory\CustodyCases::class);
        $holdRider = $departure['set'] ? $departure['name'] : $order->getAttribute('rider_name');
        // Arreglo de la .232 (.237): «el mismo motorizado» es la misma fila de «Mis motorizados», no el mismo nombre
        $holdRiderId = $departure['set'] ? ($departure['rider_id'] ?? null) : $order->getAttribute('agency_rider_id');
        $holdAsk = $answersFor !== null ? null : $custody->holdQuestion($order, Status::whereKey($oldStatusId)->value('description'), $newStatusRaw, $holdRider, $holdRiderId);
        if ($answersFor !== null) {
            \App\Services\Inventory\CustodyCases::queueAnswer($order, $questions->cases([(int) $order->id]), 'delivered', Auth::id(), $holdRider);
        }
        if ($holdAsk) {
            $answer = $request->input('street_hold_answer');
            if ($answer === 'not_back' && ($problem = $custody->notBackProblem($holdAsk))) {
                return response()->json(['status' => false, 'message' => $problem], 422);
            }
            if (in_array($answer, ['here', 'not_back'], true)) {
                \App\Services\Inventory\CustodyCases::queueAnswer($order, $holdAsk['cases'], $answer, Auth::id(), $holdRider);
            } elseif (!in_array(Auth::user()?->role?->description, ['Admin', 'Gerente', 'Master', 'Repartidor'], true) || $answer !== null) {
                return response()->json(['status' => false, 'message' => $holdAsk['message'], 'street_hold_required' => true,
                    'delivering' => $holdAsk['delivering'], 'not_back' => $holdAsk['not_back'], 'pieces' => $holdAsk['pieces']], 422);
            }
        }
        \App\Services\Agencies\AgencyRiders::apply($order, $departure);
        // panel-y-reportes-12: el motivo del rechazo va en el mismo guardado (OrderObserver no lo anota: tiene su propia línea)
        if ($isRejecting && \App\Support\SchemaCheck::hasColumn('orders', 'rejection_reason')) {
            $order->forceFill(['rejection_reason' => $rejectReason, 'rejection_note' => $rejectNote]);
        }

        try {
            $answersFor !== null ? $questions->quietly(fn () => $order->save()) : $order->save();
        } catch (\Throwable $e) {
            \App\Services\Inventory\CustodyCases::dropAnswer($order); // B3: el pedido no salió: la respuesta no se anota
            throw $e;
        }
        // B3: si el stock no llegó a aplicarla (por ejemplo, falló y quedó en el historial del pedido), se anota ahora
        $custody->applyQueuedAnswer($order);
        if ($answersFor !== null) {
            $questions->noteDelivered($order);
        }

        if ($isCancelling) {
            // La orden ya quedó cancelada: si guardar el motivo falla, no se devuelve error (queda en el log)
            try {
                Cancellations::recordByUser($order, (int) $oldStatusId, $cancelReason, (int) Auth::id(), $cancelCategory);
            } catch (\Throwable $e) {
                \Log::error("No se guardó el motivo de cancelación de la orden {$order->id} ({$cancelReason}): " . $e->getMessage());
            }
        }

        // panel-y-reportes-12: «Rechazado en la puerta: …» en el historial y, si había una solicitud del Master pendiente, se cierra
        // aprobada (ya no cuenta en «Validaciones»). El pedido ya quedó rechazado: si esto falla, no se devuelve error
        if ($isRejecting) {
            try {
                \App\Models\OrderActivityLog::create([
                    'order_id' => $order->id,
                    'user_id' => Auth::id(),
                    'action' => 'rejected_at_door',
                    'description' => Rejections::logLine($rejectReason, $rejectNote),
                    'properties' => ['reason' => $rejectReason, 'note' => $rejectNote],
                ]);
                $pendingReview?->update(['status' => 'approved', 'response_note' => 'Se marcó «Rechazado» directamente.']);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // 🔔 NOTIFICAR AGENCIA SI HUBO CAMBIOS RELEVANTES
        // Notificamos si:
        // 1. El estado ahora es "Asignar a agencia" o "En ruta"
        // 2. Y (Cambió el status O Cambió la agencia asignada)
        if ($order->agency_id && $order->wasChanged(['status_id', 'agency_id'])) {
            $isAgencyStatus = ($statusAsignarAgencia && (int)$order->status_id === (int)$statusAsignarAgencia->id) ||
                              ($statusEnRuta && (int)$order->status_id === (int)$statusEnRuta->id);
            
            if ($isAgencyStatus) {
                 $agency = User::find($order->agency_id);
                 if ($agency) {
                     try {
                         // Evitar auto-notificación si la misma agencia está haciendo la acción (ej. mover a En ruta)
                         if (\Illuminate\Support\Facades\Auth::id() !== $agency->id) {
                             $agency->notify(new OrderAssignedNotification($order, "Nueva orden asignada a tu agencia: {$order->number_label}"));
                         }
                     } catch (\Exception $e) {
                         \Log::error('Error sending agency notification: ' . $e->getMessage());
                     }
                 }
            }
       }

        // 📦 El stock (descontar al pasar a "Asignar a agencia", devolver al volver atrás) lo lleva
        // OrderLogisticsObserver → App\Services\Inventory\OrderStock, igual desde cualquier pantalla.

        // 🚛 LÓGICA FINAL DE ENTREGA (Solo para estado Entregado)
        if ($statusEntregado && (int) $statusEntregado->id === (int) $order->status_id) {
            // Solo generamos ganancias y procesamos tiempos cuando CAMBIA a Entregado (y no estaba entregado antes)
            if ($oldStatusId !== $order->status_id) {
                $order->processed_at = now();
                $order->save();
                
                // Comisiones
                if (!$order->is_return && !$order->is_exchange) {
                    $commissionService->generateForDeliveredOrder($order);
                }

                // Tracking del repartidor (Esto es independiente de la deducción de bodega)
                foreach ($order->products as $op) {
                    if ($order->deliverer_id) {
                        $todayStock = \App\Models\DelivererStock::where('deliverer_id', $order->deliverer_id)
                            ->where('date', now()->toDateString())
                            ->first();
                        
                        if ($todayStock) {
                            $item = $todayStock->items()->where('product_id', $op->product_id)->first();
                            if ($item) {
                                $item->increment('qty_delivered', $op->quantity);
                            }
                        }
                    }
                }

                // 🔔 NOTIFICAR A ADMINS/GERENTES DE ORDEN ENTREGADA
                $admins = User::whereHas('role', function($q){ $q->whereIn('description', ['Admin', 'Gerente']); })->get();
                foreach ($admins as $admin) {
                    $admin->notify(new \App\Notifications\OrderDeliveredNotification($order, "Orden entregada: {$order->number_label}"));
                }
            }
        }

        // 📡 BROADCAST EVENT: OrderUpdated
        event(new \App\Events\OrderUpdated($order));

        return response()->json([
            'status' => true,
            'message' => 'Estado actualizado',
            'order' => $this->hideAgentFromAgency($order->fresh(['status', 'client', 'agent', 'agency', 'deliverer']))
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'status' => false,
            'message' => 'Error al actualizar estado: ' . $e->getMessage()
        ], 500);
    }
}
    /**
     * Tarea 4: las variantes de cada producto de la orden (las activas y las que ya usa), con el stock útil de
     * cada una en el almacén de la orden. La pantalla las ofrece para elegir o cambiar la talla.
     */
    private function variantOptions(Order $order): array
    {
        $productIds = $order->products->pluck('product_id')->unique()->values();
        $variants = ProductVariant::whereIn('product_id', $productIds)->orderBy('id')->get();
        if ($variants->isEmpty()) {
            return [];
        }
        $inUse = $order->products->pluck('variant_id')->filter()->all();
        $available = $this->variantAvailability($order, $variants->pluck('id')->all());

        return $variants->filter(fn ($v) => $v->is_active || in_array($v->id, $inUse))
            ->groupBy('product_id')
            ->map(fn ($list) => $list->map(fn ($v) => [
                'id' => $v->id,
                'title' => $v->title,
                'is_active' => $v->is_active,
                'available' => $available[$v->id] ?? 0,
            ])->values()->all())
            ->all();
    }

    /**
     * Lo que hay de cada variante para esta orden: lo del almacén de su agencia y, si la orden todavía puede
     * cambiar de agencia (nadie la eligió a mano y no sacó stock), lo de la agencia de su ciudad que más tiene,
     * porque la orden se pasa sola a esa (AgencyRouter::provisional). Una orden la entrega una sola agencia.
     *
     * @return array<int, int>  variant_id => piezas útiles
     */
    private function variantAvailability(Order $order, array $variantIds): array
    {
        $warehouseIds = app(OrderAvailability::class)->warehouses($order);
        if ($warehouseIds === [] || $variantIds === []) {
            return [];
        }

        return \App\Services\Inventory\CityStock::bestByVariant($warehouseIds, $variantIds);
    }

    /**
     * Upsell (Fran, 2026-10-02): no se puede agregar un producto, ni una talla, que no hay para esta orden.
     * Lo que la orden ya lleva de eso y todavía no salió del almacén también tiene que alcanzar. $raising: se le sube la
     * cantidad a uno que ya está (29/12/2026: eso no se revisaba y dejaba el almacén en negativo).
     */
    private function upsellStockProblem(Order $order, Product $product, ?ProductVariant $variant, int $quantity, bool $raising = false): ?string
    {
        $warehouseIds = app(OrderAvailability::class)->warehouses($order);
        if ($warehouseIds === []) {
            return null; // orden sin agencia ni ciudad con agencias: no hay dónde mirar (queda en "Sin Stock" si falta)
        }
        $already = app(OrderAvailability::class)->already($order, (int) $product->id, $variant ? (int) $variant->id : null);
        $name = $product->showable_name ?: $product->title;

        if ($variant) {
            $have = $this->variantAvailability($order, [$variant->id])[$variant->id] ?? 0;
            $what = "la talla {$variant->title} de {$name}";
        } else {
            $have = (int) \App\Models\Inventory::whereIn('warehouse_id', $warehouseIds)->where('product_id', $product->id)->get()->max('useful_stock');
            $what = $name;
        }
        if ($have >= $quantity + $already) {
            return null;
        }
        $free = max(0, $have - $already);
        if ($raising) {
            return $free > 0
                ? "De {$what} solo queda" . ($free === 1 ? '' : 'n') . " {$free} más para este pedido: no alcanza para subirle {$quantity}."
                : "No hay más de {$what} para este pedido: no se le puede subir la cantidad.";
        }

        return $free > 0
            ? "De {$what} solo queda" . ($free === 1 ? '' : 'n') . " {$free} para este pedido: no alcanza para {$quantity}."
            : "No hay {$what} disponible para este pedido: no se puede agregar.";
    }

    /**
     * Alta manual (Fran, 2026-09-30): no se puede pedir una talla que no hay en la ciudad del cliente. Una sola
     * agencia entrega la orden, así que alguna de la ciudad tiene que tener, ella sola, esas piezas. Una ciudad
     * sin agencias configuradas no se revisa aquí (la orden queda en "Sin Stock" si hace falta).
     */
    private function unavailableVariantMessage(?string $province, array $products): ?string
    {
        $city = $province ? City::whereRaw('UPPER(name) = ?', [mb_strtoupper(trim($province))])->first() : null;
        if (!$city) {
            return null;
        }
        $cityStock = app(\App\Services\Inventory\CityStock::class);
        $warehouseIds = $cityStock->warehousesByCity($city->id)[$city->id] ?? [];
        if ($warehouseIds === []) {
            return null;
        }

        $needed = [];
        foreach ($products as $p) {
            if (!empty($p['variant_id'])) {
                $needed[(int) $p['variant_id']] = ($needed[(int) $p['variant_id']] ?? 0) + (int) $p['quantity'];
            }
        }
        foreach ($needed as $variantId => $quantity) {
            $have = $cityStock->bestVariantStock($warehouseIds, $variantId);
            if ($have >= $quantity) {
                continue;
            }
            $variant = ProductVariant::with('product:id,title')->find($variantId);
            $what = "la talla {$variant->title} de {$variant->product?->title}";

            return $have > 0
                ? "De {$what} solo hay {$have} en {$city->name}."
                : "No hay {$what} en {$city->name}: elige otra talla.";
        }

        return null;
    }

    /** "Camisa - M" → "Camisa - L". Si el nombre no traía la talla, se la agrega. */
    private function nameWithVariant(?string $name, ?string $oldTitle, ?string $newTitle): ?string
    {
        $name = (string) $name;
        if ($oldTitle && str_ends_with($name, " - {$oldTitle}")) {
            $name = substr($name, 0, -strlen(" - {$oldTitle}"));
        }

        return $newTitle ? trim($name) . " - {$newTitle}" : $name;
    }

    public function getOrderProducts($orderId)
    {
        $order = Order::with('products.product', 'status')->findOrFail($orderId);

        // 🔒 AISLAMIENTO: no exponer productos de órdenes que no le pertenecen al usuario.
        if (!$this->userCanAccessOrder($order, \Illuminate\Support\Facades\Auth::user())) {
            return response()->json(['status' => false, 'message' => 'No tienes permiso para ver esta orden.'], 403);
        }

        return response()->json([
            'order_id'   => $order->id,
            'order_name' => $order->name,
            'products'   => $order->products->map(function ($op) {
                return [
                    'product_id'   => $op->product_id,
                    'variant_id'   => $op->variant_id,
                    'variant_title' => $op->variant_id ? $op->size : null,
                    'shopify_id'   => $op->product_number,
                    'showable_name' => $op->showable_name ?? ($op->product->showable_name ?? null),
                    'title'        => $op->title,
                    'name'         => $op->name,
                    'sku'          => $op->product->sku ?? null,
                    'price'        => $op->price,
                    'quantity'     => $op->quantity,
                    'image'        => $op->image,
                    'description'  => $op->description ?? ($op->product->description ?? null),
                ];
            }),
        ]);
    }
    public function handleOrderCreate(Request $request, ShopifyService $shopifyService)
    {
        $orderData = $request->all();

        // 🔒 0. Verificar firma HMAC de Shopify
        $hmacHeader = $request->header('X-Shopify-Hmac-Sha256');
        $calculatedHmac = base64_encode(
            hash_hmac('sha256', $request->getContent(), env('SHOPIFY_WEBHOOK_SECRET'), true)
        );

        if (!hash_equals($hmacHeader, $calculatedHmac)) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        // 1️⃣ Guardar/actualizar cliente
        $client = Client::updateOrCreate(
            ['customer_id' => $orderData['customer']['id']],
            [
                'customer_number' => $orderData['customer']['id'],
                'first_name'      => $orderData['customer']['first_name'] ?? null,
                'last_name'       => $orderData['customer']['last_name'] ?? null,
                'phone'           => $orderData['customer']['phone'] ?? null,
                'email'           => $orderData['customer']['email'] ?? null,
                'country_name'    => $orderData['customer']['default_address']['country'] ?? null,
                'country_code'    => $orderData['customer']['default_address']['country_code'] ?? null,
                'province'        => $orderData['customer']['default_address']['province'] ?? null,
                // Guardamos province en el campo city para reutilizar la infraestructura existente
                'city'            => $orderData['customer']['default_address']['province'] ?? null,
                'address1'        => $orderData['customer']['default_address']['address1'] ?? null,
                'address2'        => $orderData['customer']['default_address']['address2'] ?? null,
            ]
        );

        // 2️⃣ Guardar/actualizar orden
        // Buscar "ciudad" (que ahora es provincia) en la tabla cities
        $provinceName = $orderData['customer']['default_address']['province'] ?? null;
        $cityId = null;
        if ($provinceName) {
            $cityMatch = \App\Models\City::whereRaw('UPPER(name) = ?', [strtoupper(trim($provinceName))])->first();
            if ($cityMatch) {
                $cityId = $cityMatch->id;
            }
        }

        $order = Order::updateOrCreate(
            ['order_id' => $orderData['id']],
            [
                'name'                => $orderData['name'],
                'current_total_price' => round($orderData['current_total_price']),
                'order_number'        => $orderData['order_number'],
                'processed_at'        => $orderData['processed_at'] ?? null,
                'currency'            => $orderData['currency'],
                'client_id'           => $client->id,
                'city_id'             => $cityId,
            ]
        );


        // 3️⃣ Procesar productos de la orden
        foreach ($orderData['line_items'] as $item) {
            // Obtener datos del producto desde Shopify para imagen y descripción
            $shopifyProduct = $shopifyService->getProductById($item['product_id']);
            $imageUrl = null;
            $description = null;

            if ($shopifyProduct) {
                // Limpiar HTML de la descripción para visualización limpia
                $description = $shopifyProduct['body_html'] ? trim(strip_tags($shopifyProduct['body_html'])) : null;
                
                // Obtener imagen (preferencia por variante)
                if (!empty($item['variant_id'])) {
                    $variant = collect($shopifyProduct['variants'])->firstWhere('id', $item['variant_id']);
                    if ($variant && !empty($variant['image_id'])) {
                        $image = collect($shopifyProduct['images'])->firstWhere('id', $variant['image_id']);
                        $imageUrl = $image['src'] ?? null;
                    }
                }
                if (!$imageUrl) {
                    $imageUrl = $shopifyProduct['images'][0]['src'] ?? ($shopifyProduct['image']['src'] ?? null);
                }
            }

            // Buscar producto por nombre (case-insensitive)
            $productTitle = trim($item['title']);
            // .89: por su título y, si no coincide, por su número de Shopify (como en ShopifyWebhookController)
            $existingProduct = \App\Models\Product::forShopifyLine($productTitle, $item['product_id']);

            if ($existingProduct) {
                // Actualizar producto existente
                $existingProduct->update([
                    'product_id'  => $item['product_id'],
                    'variant_id'  => $item['variant_id'] ?? null,
                    'name'        => $item['name'] ?? null,
                    'price'       => round($item['price']),
                    'sku'         => $item['sku'] ?? null,
                    'image'       => $imageUrl,
                    'description' => $description,
                ]);
                $product = $existingProduct;
            } else {
                // Crear nuevo producto
                $product = \App\Models\Product::create([
                    'product_id'  => $item['product_id'],
                    'variant_id'  => $item['variant_id'] ?? null,
                    'title'       => $productTitle,
                    'name'        => $item['name'] ?? null,
                    'price'       => round($item['price']),
                    'sku'         => $item['sku'] ?? null,
                    'image'       => $imageUrl,
                    'description' => $description,
                ]);
            }

            // Relación en OrderProducts (evita duplicados)
            OrderProduct::updateOrCreate(
                [
                    'order_id'   => $order->id,
                    'product_id' => $product->id,
                    'is_upsell'  => false,
                ],
                [
                    'product_number' => $product->product_id,
                    'title'          => $item['title'],
                    'name'           => $item['name'] ?? null,
                    'price'          => round($item['price']),
                    'description'    => $description,
                    'quantity'       => $item['quantity'],
                    'image'          => $imageUrl,
                ]
            );
        }

        // 4️⃣ Restaurar el total incluyendo upsells
        $upsellTotal = $order->products()->where('is_upsell', '=', true)->get(['*'])->sum(fn($p) => $p->price * $p->quantity);
        if ($upsellTotal > 0) {
            $order->current_total_price += $upsellTotal;
            $order->save();
        }

        return response()->json(['success' => true], 200);
    }
    public function addLocation(Request $request, Order $order)
    {
        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        $user = Auth::user();
        $new_order = Order::with([
            'client',
            'agent',
            'status',
            'products.product',   // 👈 importante
            'updates.user.role',
            'cancellations.user',
        ])->findOrFail($order->id);
        $location_url = $request->location;
        try {
            if ($user->role?->description == 'Vendedor' || $user->role?->description == 'Gerente' || $user->role?->description == 'Admin') {
                $oldLocation = $new_order->location;

                // Fran (audio del 2026-10-12, 10:33): en el campo de Maps tiene que ir un link, no los datos del cliente
                // ni una dirección escrita. Se acepta un link de Google Maps, unas coordenadas o un código plus (sin abrir
                // el enlace: eso lo hace después la cola). En una encomienda va el link de la oficina de donde sale.
                if (!empty($request->location) && trim((string) $request->location) !== trim((string) $oldLocation)) {
                    $check = app(\App\Services\Delivery\MapsLinkResolver::class)->resolve((string) $request->location, false);
                    if ($check['status'] === \App\Services\Delivery\MapsLinkResolver::INVALID) {
                        $message = $check['note'] === 'No es un link de Google Maps.'
                            ? 'Eso no es un link de Google Maps. Pega el link de la ubicación que te mandó el cliente'
                                . ($new_order->courier_shipment ? ' (en una encomienda, el de la oficina de donde sale).' : '.')
                            : $check['note'] . ' Revisa el link.';
                        return response()->json(['status' => false, 'message' => $message], 422);
                    }
                }

                // Solo actualizar si viene un valor real, para evitar borrados accidentales
                if (!empty($request->location)) {
                    $new_order->location = $request->location;
                    $new_order->save();
                }

                // Manual log if observer missed it or for double safety
                if ($oldLocation !== $location_url) {
                    \App\Models\OrderActivityLog::create([
                        'order_id' => $new_order->id,
                        'user_id' => auth()->id(),
                        'action' => 'updated',
                        'description' => "Actualizó 'Ubicación' de '{$oldLocation}' a '{$location_url}'",
                        'properties' => ['location' => ['old' => $oldLocation, 'new' => $location_url]]
                    ]);
                }
                return response()->json(['status' => true, 'data' => $new_order, 'message' => 'Ubicacion añadida exitosamente'], 200);
            } else {
                return response()->json(['status' => false], 403);
            }
        } catch (\Throwable $th) {
            //throw $th;
            return response()->json(['status' => false, 'msg' => $th->getMessage()], 400);
        }
    }
    /**
     * Envío por agencia de encomiendas (Fran, audios del 2026-10-12, 10:14 y 10:18): el check "Envío por agencia de
     * encomiendas (MRW, Tealca, Zoom…)" y los datos que pide la empresa de encomiendas, "cédula, nombre, número de
     * teléfono". El link de Maps de la orden pasa a ser el de la oficina de donde sale la encomienda.
     */
    public function updateCourier(Request $request, Order $order)
    {
        if ($order->status && $order->status->description === 'Entregado' && Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }
        if (!in_array(Auth::user()->role?->description, ['Vendedor', 'Gerente', 'Admin'], true)) {
            return response()->json(['status' => false], 403);
        }
        $data = $request->validate([
            'courier_shipment' => 'required|boolean',
            'courier_recipient_name' => 'nullable|required_if:courier_shipment,true,1|string|max:150',
            'courier_recipient_id_number' => ['nullable', 'required_if:courier_shipment,true,1', 'string', 'max:30', 'regex:/^[VvEeJjGgPp]?[\s.\-]*\d[\d.\s]{4,14}$/'],
            'courier_recipient_phone' => 'nullable|required_if:courier_shipment,true,1|string|max:40',
            // .168: la empresa y la oficina donde retira (opcionales para la vendedora)
            'courier_company' => 'nullable|string|in:' . implode(',', \App\Services\Storefront\StorefrontRules::COURIERS),
            'courier_office' => 'nullable|string|max:300',
        ], [
            'courier_recipient_name.required_if' => 'Falta el nombre de quien recibe la encomienda.',
            'courier_recipient_id_number.required_if' => 'Falta la cédula de quien recibe la encomienda.',
            'courier_recipient_id_number.regex' => 'La cédula tiene que ser un número (por ejemplo, V-12345678).',
            'courier_recipient_phone.required_if' => 'Falta el teléfono de quien recibe la encomienda.',
        ]);
        // 23/12/2026: pasar de encomienda a domicilio puede quitar «Ya pagó» (abajo): con el mismo candado que «Guardar Pagos»
        if (!$request->attributes->get(self::LOCK_HELD)) {
            $lock = Cache::lock("order-status:{$order->id}", 60);
            try {
                $lock->block(20);
            } catch (LockTimeoutException $e) {
                return response()->json(['status' => false, 'message' => 'La orden se está actualizando. Intenta de nuevo en unos segundos.'], 409);
            }
            try {
                $request->attributes->set(self::LOCK_HELD, true);

                return $this->updateCourier($request, $order->refresh());
            } finally {
                $request->attributes->remove(self::LOCK_HELD);
                $lock->release();
            }
        }
        // Dueño, 23/12/2026: con pagos en efectivo no puede pasar a encomienda (una que ya lo era sí corrige sus datos)
        if ($data['courier_shipment'] && !$order->courier_shipment
            && ($bad = \App\Services\Orders\DeliveryCase::notForCourier($order->payments()->get(['method'])))) {
            return response()->json(['status' => false, 'message' => 'Este pedido tiene pagos que una encomienda no acepta (' . implode(', ', $bad)
                . '). Una encomienda se paga antes de salir y solo con dinero digital: primero corrige los pagos y después márcala.'], 422);
        }
        $wasMissing = $order->payment_receipt_missing;
        $before = $order->only(['courier_shipment', 'courier_recipient_name', 'courier_recipient_id_number', 'courier_recipient_phone', 'courier_company', 'courier_office']);
        $order->fill([
            'courier_shipment' => (bool) $data['courier_shipment'],
            'courier_recipient_name' => $data['courier_shipment'] ? trim((string) $data['courier_recipient_name']) : $order->courier_recipient_name,
            'courier_recipient_id_number' => $data['courier_shipment'] ? trim((string) $data['courier_recipient_id_number']) : $order->courier_recipient_id_number,
            'courier_recipient_phone' => $data['courier_shipment'] ? trim((string) $data['courier_recipient_phone']) : $order->courier_recipient_phone,
        ] + ($data['courier_shipment'] && $request->has('courier_company') ? ['courier_company' => $data['courier_company'] ?? null] : [])
          + ($data['courier_shipment'] && $request->has('courier_office') ? ['courier_office' => trim((string) ($data['courier_office'] ?? '')) ?: null] : []))->save();
        \App\Models\OrderActivityLog::create([
            'order_id' => $order->id,
            'user_id' => Auth::id(),
            'action' => 'updated',
            'description' => $order->courier_shipment ? 'Marcó la orden como envío por agencia de encomiendas' : 'Quitó el envío por agencia de encomiendas',
            'properties' => ['courier' => ['old' => $before, 'new' => $order->only(array_keys($before))]],
        ]);
        if ($before['courier_company'] !== $order->courier_company) {
            app(\App\Services\Finance\CourierCosts::class)->companyChanged($order);
        }
        if ((bool) $before['courier_shipment'] !== (bool) $order->courier_shipment) {
            \App\Services\Finance\ShippingFunds::touched($order->id);
        }
        // 23/12/2026: una encomienda web «Ya pagó» con los pagos en efectivo, que ahora va a domicilio: la agencia cobra
        $formPrepaid = !$order->courier_shipment && $before['courier_shipment']
            ? DB::transaction(fn () => \App\Services\Orders\DeliveryCase::syncFormPrepaid($order, $order->payments()->get(['method']))) : null;
        if ($formPrepaid !== null || $order->fresh()->payment_receipt_missing !== $wasMissing) {
            $this->tellPrepaidChanged($order);
        }
        // Recién marcada y con pagos que cubren el total: no queda «Ya pagó» sola, porque a domicilio esos pagos pueden ser lo que el
        // cliente iba a pagar al recibir (dinero › regla 22: la marca la pone «Guardar Pagos»). Se le dice qué hacer si ya cobró
        $total = (float) $order->current_total_price;
        $askPaid = $order->courier_shipment && !$before['courier_shipment'] && !$order->prepaid_at && $total > 0
            && (float) $order->payments()->sum('amount') + 0.005 >= $total;

        return response()->json([
            'status' => true,
            'message' => $order->courier_shipment ? 'Datos de la encomienda guardados.'
                . ($askPaid ? ' Todavía no está «Ya pagó»: si el cliente ya te pagó, ' . (\App\Services\Orders\DeliveryCase::hasReceipt($order)
                    ? 'toca «Guardar Pagos» para que la agencia no le cobre.' : 'sube el comprobante del pago para que la agencia no le cobre.') : '') : trim("Ya no es envío por encomienda. {$formPrepaid}"),
            'order' => $this->hideAgentFromAgency($order->fresh(['client', 'agent', 'status'])),
        ]);
    }

    /**
     * `.173` (dueño, 2026-11-21: "la guía no debe ser por número, sino una foto a la guía, que debe tomar la agencia
     * encargada… no lo tiene que hacer la vendedora (aunque puede)"; en la logística propia, "la operadora logística"): la
     * foto de la guía de MRW o Zoom. Se toma al dejar el paquete en la oficina, así que también se puede cambiar con el pedido
     * Entregado. Cada foto nueva le avisa a n8n (evento `order.courier_guide`), que se la manda al cliente.
     */
    public function uploadCourierGuide(Request $request, Order $order, \App\Services\WebhookService $webhooks)
    {
        if (!in_array(Auth::user()->role?->description, \App\Services\Orders\DeliveryCase::GUIDE_UPLOADERS, true)) {
            return response()->json(['status' => false, 'message' => 'La foto de la guía la sube la agencia, la operadora logística o la vendedora.'], 403);
        }
        if (!$order->courier_shipment) {
            return response()->json(['status' => false, 'message' => 'Esta orden no es una encomienda.'], 422);
        }
        $request->validate(['photo' => 'required|image|max:10240'], [
            'photo.required' => 'Falta la foto de la guía.',
            'photo.image' => 'La guía tiene que ser una foto.',
            'photo.max' => 'La foto pesa demasiado (hasta 10 MB).',
        ]);
        $before = $order->courier_guide_photo;
        $order->forceFill(['courier_guide_photo' => $request->file('photo')->store('courier_guides', 'public'), 'courier_guide_at' => now()])->save();
        \App\Models\OrderActivityLog::create([
            'order_id' => $order->id,
            'user_id' => Auth::id(),
            'action' => 'courier_guide',
            'description' => $before ? 'Cambió la foto de la guía de la encomienda.' : 'Subió la foto de la guía de la encomienda.',
            'properties' => ['photo' => ['old' => $before, 'new' => $order->courier_guide_photo]],
        ]);
        $webhooks->trigger('order.courier_guide', $order->fresh(['status']));
        // La IA lee cuánto cobró MRW o Zoom, en segundo plano: nunca frena la subida ni la entrega
        app(\App\Services\Finance\CourierCosts::class)->photoUploaded($order);
        // 30/12/2026 (dueño): con la foto, el pedido pasa solo a «Entregado» si su pago está en orden; si no, se dice qué falta
        $delivered = app(\App\Services\Agencies\CourierTrips::class)->delivered($order);
        $order->refresh();

        return response()->json([
            'status' => true,
            'message' => trim('Foto de la guía guardada. ' . ($delivered['message'] ?? '')),
            'delivered' => $delivered['ok'] ?? null,
            'order' => ($delivered['ok'] ?? false ? ['status' => $order->status, 'status_id' => $order->status_id] : []) + [
                'id' => $order->id,
                'courier_guide_at' => $order->courier_guide_at->toDateTimeString(),
                'courier_guide_photo_url' => \App\Services\Orders\DeliveryCase::guidePhotoUrl($order),
            ],
        ]);
    }

    /** `.173`: la foto de la guía (link firmado, como los comprobantes; n8n la manda al cliente). */
    public function getCourierGuide(Request $request, Order $order)
    {
        $this->abortUnlessValidReceiptSignature($request);
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (!$order->courier_guide_photo || !$disk->exists($order->courier_guide_photo)) {
            abort(404, 'No hay foto de la guía');
        }

        return response()->file($disk->path($order->courier_guide_photo));
    }

    /** Lo que le falta a una orden para pasar a "Asignar a agencia" en cuanto a la ubicación, o null si está completa. */
    public static function locationProblem(Order $order): ?string
    {
        if (empty($order->location) || trim((string) $order->location) === '' || $order->location_status === \App\Services\Delivery\MapsLinkResolver::INVALID) {
            return $order->courier_shipment
                ? 'Falta el link de Google Maps de la oficina de encomiendas de donde sale la orden.'
                : 'Falta el link de Google Maps de la ubicación del cliente.';
        }
        if ($order->courier_shipment && (!$order->courier_recipient_name || !$order->courier_recipient_id_number || !$order->courier_recipient_phone)) {
            return 'Faltan los datos de la encomienda: nombre, cédula y teléfono de quien la recibe.';
        }
        return null;
    }

    // Resto de métodos resource (vacíos por ahora)
    /**
     * 🔥 Tarea 10: el Kanban operativo oculta las órdenes en estados finales (Entregado, Cancelado,
     * Rechazado, Novedad Solucionada) que llevan más de N días sin cambios (setting
     * "kanban_visible_days", 35 por defecto). No se cierran ni cambian de estado: solo no se muestran.
     * Admin/Master ven el histórico completo; una búsqueda o un rango de fechas también lo muestra todo.
     */
    /**
     * Los estados finales y desde cuándo se ven en las columnas (kanban_visible_days), o null si quien mira ve todo (Admin y
     * Master). Lo usan applyKanbanWindow y, en la búsqueda, la marca outside_board.
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Carbon}|null
     */
    private function kanbanWindow($user): ?array
    {
        if (in_array($user?->role?->description, ['Admin', 'Master'], true)) return null;

        $days = (int) (\App\Models\Setting::get('kanban_visible_days', 35) ?: 35);
        $finalStatusIds = Status::whereIn('description', [
            \App\Constants\OrderStatus::ENTREGADO,
            \App\Constants\OrderStatus::CANCELADO,
            \App\Constants\OrderStatus::RECHAZADO,
            \App\Constants\OrderStatus::NOVEDAD_SOLUCIONADA,
        ])->pluck('id');

        return [$finalStatusIds, now()->subDays($days)];
    }

    private function applyKanbanWindow($query, Request $request, $user): void
    {
        if ($request->filled('search') || $request->filled('date_from') || $request->filled('date_to')) return;
        if (!($window = $this->kanbanWindow($user))) return;

        [$finalStatusIds, $cutoff] = $window;
        $table = $query->getModel()->getTable();

        $query->where(function ($q) use ($finalStatusIds, $cutoff, $table) {
            $q->whereNotIn("{$table}.status_id", $finalStatusIds)
              ->orWhere("{$table}.updated_at", '>=', $cutoff);
        });
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $perPage = (int) $request->get('per_page', 50);

        $query = Order::with(['client', 'agent', 'deliverer', 'status', 'payments', 'shop', 'agency', 'warehouse', 'changeExtra'])
            ->withCount('updates')
            ->orderBy('updated_at', 'desc')
            ->orderBy('id', 'desc');

        // 🔒 Reglas por rol (Dinámico: Vendedor/Vendedora detectado por texto)
        $roleName = $user->role ? strtolower(trim($user->role->description)) : '';
        $superRoles = ['admin', 'manager', 'gerente', 'master'];
        
        // Detectar si es vendedor/vendedora de forma dinámica (case-insensitive ya por strtolower)
        $isAgent = str_contains($roleName, 'vende');

        if ($isAgent) {
            // Un Agente/Vendedor SOLO ve lo que tiene asignado (la Líder, con scope=group, lo de su grupo)
            $query->whereIn('agent_id', $this->visibleAgentIds($user, $request));
            
            // Restricción: Si es Entregado, mostrar de hoy (opcional, manteniendo lógica previa si existía)
            $query->where(function($q) {
                $q->whereDoesntHave('status', function($sq) {
                    $sq->where('description', 'Entregado');
                })
                ->orWhere(function($q2) {
                    $q2->whereHas('status', function($sq) {
                        $sq->where('description', 'Entregado');
                    });
                });
            });
        } elseif ($roleName === 'repartidor') {
            $query->where('deliverer_id', $user->id)
                  ->whereDate('updated_at', now());
        } elseif ($roleName === 'agencia') {
            $query->where('agency_id', $user->id)
                  ->whereDoesntHave('status', function($sq) {
                      $sq->where('description', 'Cancelado');
                  });
        }
        
        // Filtros Generales (Aplican a todos si los parámetros están presentes)
        // Nota: Admin/Gerente puede filtrar por agent_id, agency_id, etc.
        // Los roles restringidos ya tienen sus restricciones aplicadas arriba.
        // Si un Vendedor intenta ?agent_id=OTRO, la restricción de arriba (agent_id=YO) + la de abajo (agent_id=OTRO) devolverá vacio. Correcto.
        
        if ($request->filled('agent_id')) {
            $query->where('agent_id', $request->agent_id);
        }
        // seller_id es un alias de agent_id para compatibilidad frontend
        if ($request->filled('seller_id')) {
            $query->where('agent_id', $request->seller_id);
        }
        if ($request->filled('agency_id')) {
            $query->where('agency_id', '=', $request->agency_id);
        }
        if ($request->filled('city_id')) {
            $cityId = $request->city_id;
            $cityName = \App\Models\City::find($cityId)?->name;
            
            $query->where(function($q) use ($cityId, $cityName) {
                $q->where('city_id', $cityId);
                if ($cityName) {
                    $q->orWhereHas('client', function($cq) use ($cityName) {
                        $cq->where('city', 'like', "%{$cityName}%");
                    });
                }
            });
        }
        
        // 🔥 FIX: Use created_at or processed_at for date range instead of updated_at
        // updated_at changes on status change, breaking filters based on "acquisition date"
        if ($request->filled('date_from')) {
            $query->whereDate('processed_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('processed_at', '<=', $request->date_to);
        }
        if ($request->filled('status')) {
             $statusDesc = $request->status;
             
             if ($statusDesc === 'Reprogramado para hoy') {
                 $query->whereHas('status', function ($q) {
                     $q->where('description', 'Reprogramado para hoy');
                 });
             } elseif ($statusDesc === 'Programado para otro dia') {
                 // 🔥 CLIENT FIX: Mostrar SOLO futuro, procesado HOY.
                 // "status programado para otro dia" + "fecha > hoy" + "updated_at = hoy" + "vendedor logueado"
                 $query->whereHas('status', function ($q) {
                     $q->where('description', 'Programado para otro dia');
                 })
                 ->whereDate('scheduled_for', '>', now()->toDateString())
                 ->whereDate('updated_at', now()->toDateString());
                 
                 // Nota: La restricción de vendedor ya se aplica al inicio del método para el rol Vendedor.
             } elseif ($statusDesc === 'Con Comprobante') {
                 // 📸 CLIENT REQUEST: Ver todas las órdenes (del usuario) que tienen comprobante de VUELTO subido
                 $query->whereHas('changeExtra', function($q) {
                     $q->whereNotNull('change_receipt')->where('change_receipt', '!=', '');
                 });
             } else {
                 $query->whereHas('status', function($q) use ($statusDesc) {
                     $q->where('description', $statusDesc);
                 });
             }
        }
        if ($request->filled('search')) {
            $term = $request->search;
            $query->where(function($q) use ($term) {
                $q->where('id', 'like', "%{$term}%")
                  ->orWhere('name', 'like', "%{$term}%") // Shopify order name (e.g. #1001)
                  ->orWhere('order_number', 'like', "%{$term}%") // Numeric only
                  ->orWhereHas('client', function($cq) use ($term) {
                      $cq->where('first_name', 'like', "%{$term}%")
                         ->orWhere('last_name', 'like', "%{$term}%")
                         ->orWhere('phone', 'like', "%{$term}%")
                         ->orWhere('city', 'like', "%{$term}%")
                         // Full name search
                         ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$term}%"]);
                  });
            });
        }

        $this->applyKanbanWindow($query, $request, $user);

        // .222 (diseno-1): al bajar por una columna, el tablero sigue desde la última tarjeta que mandó el servidor
        // («after» = su updated_at|id, con el mismo orden de arriba) y no por páginas: así no se salta pedidos aunque
        // mientras tanto se muevan otros de la columna. Sin «after», por páginas como siempre (la vista sencilla).
        $orders = null;
        if ($request->filled('after')) {
            $after = $request->input('after');
            if (!is_string($after) || !preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d+)$/', $after, $cursor)) {
                return response()->json(['status' => false, 'message' => 'El cursor «after» no es válido: va como «AAAA-MM-DD HH:MM:SS|id».'], 422);
            }
            // El total es el de toda la columna, no el de lo que queda
            $total = $query->clone()->toBase()->getCountForPagination();
            $query->where(function ($q) use ($cursor) {
                $q->where('orders.updated_at', '<', $cursor[1])
                  ->orWhere(function ($q2) use ($cursor) {
                      $q2->where('orders.updated_at', '=', $cursor[1])->where('orders.id', '<', (int) $cursor[2]);
                  });
            });
            $rows = $query->take($perPage + 1)->get();
            $hasMore = $rows->count() > $perPage;
            $items = $rows->take($perPage)->all();
        } else {
            $orders = $query->paginate($perPage);
            $items = $orders->items();
            $hasMore = $orders->currentPage() < $orders->lastPage();
        }

        // El cursor de la última que se manda, ANTES de syncStockStatus (que puede guardarla y cambiarle updated_at)
        $last = $items ? $items[array_key_last($items)] : null;
        $nextCursor = $last ? $last->getRawOriginal('updated_at') . '|' . $last->id : null;

        $binanceRate = \App\Models\Setting::where('key', '=', 'rate_binance_usd')->first()?->value ?? 0;
        $bcvRate = \App\Models\Setting::where('key', '=', 'rate_bcv_usd')->first()?->value ?? 0;

        // .197: el stock, los WhatsApp sin leer y las tasas de toda la página, de una vez
        app(\App\Services\Orders\OrderListData::class)->load($items);
        // Revisión del arreglo de la .232 (.237; hallazgo 5): «Lo lleva» de la tarjeta con el nombre de hoy de su motorizado
        $riderOwners = $this->riderOwnersFor($items);
        // negocio-3: los otros pedidos del cliente de cada tarjeta, en una sola consulta (no para la agencia ni el repartidor)
        $histories = ClientHistory::visibleTo($user->role?->description) ? app(ClientHistory::class)->forOrders($items) : null;

        // Revisión en pantalla (16/12/2026): en una búsqueda, la entregada o cancelada de hace más de kanban_visible_days días ya no
        // sale en su pestaña: la vista Lite no la manda a buscarla ahí («No sale en ninguna pestaña»)
        $boardWindow = $request->filled('search') ? $this->kanbanWindow($user) : null;
        $fieldUser = \App\Services\Agencies\AgencyPrivacy::isField($user); // .266: sin «dónde más hay stock»
        $waiting = app(\App\Services\Inventory\DeliveredQuestions::class)->waitingMany(collect($items)->pluck('id')->all()); // «Falta que la agencia diga si se entregó»
        $mappedData = collect($items)->map(function ($order) use ($waiting, $binanceRate, $bcvRate, $riderOwners, $histories, $boardWindow, $fieldUser, $user) {
            $outsideBoard = $boardWindow !== null && $boardWindow[0]->contains($order->status_id)
                && $order->updated_at !== null && $order->updated_at->lt($boardWindow[1]);
            // Check and sync status ONLY if it's not already in terminal status
            $order->syncStockStatus();
            
            $check = $order->getStockDetails();
            \App\Services\Payments\PayerPhone::reveal($order, \Illuminate\Support\Facades\Auth::user()); // 2A: el teléfono del pago, solo a quien lo ve
            $orderArray = $order->toArray();
            $orderArray = $riderOwners->addLabel($order, $orderArray);
            $orderArray['waits_delivery_answer'] = isset($waiting[(int) $order->id]);

            // 🔒 HIDE AGENT FOR AGENCIES
            if (\Illuminate\Support\Facades\Auth::user()->role?->description === 'Agencia') {
                $orderArray['agent'] = null;
                $orderArray['agent_id'] = null;
            }

            $orderArray['has_stock_warning'] = $check['has_warning'] && !$order->isStockDeducted();
            $orderArray['binance_rate'] = $binanceRate;
            $orderArray['bcv_rate'] = $bcvRate;

            // 📦 Si la orden está en "Sin Stock", calcular en qué OTROS almacenes
            // sí hay stock útil suficiente, para que la vendedora pueda reasignar agencia.
            // .266: a la agencia y al repartidor no les llega (no reasignan, y nombraba a otra agencia y su ciudad)
            $orderArray = !\App\Services\Payments\UndeliveredRefunds::visibleTo($user) ? \App\Services\Payments\UndeliveredRefunds::hideFromField($order, $orderArray) : $orderArray;
            $orderArray['stock_elsewhere'] = ($order->status?->description === \App\Constants\OrderStatus::SIN_STOCK && !$fieldUser)
                ? $order->getStockAvailabilityElsewhere()
                : [];

            // Reload status in case it changed
            if ($orderArray['status_id'] !== $order->getOriginal('status_id')) {
                $orderArray['status'] = $order->status ? $order->status->toArray() : null;
            }
            if ($histories !== null) {
                $orderArray['client_history'] = $histories[$order->id] ?? null;
            }
            if ($boardWindow !== null) {
                $orderArray['outside_board'] = $outsideBoard;
            }

            return $orderArray;
        });

        if ($orders === null) {
            return response()->json([
                'status' => true,
                'data'   => $mappedData,
                'meta'   => [
                    'per_page'    => $perPage,
                    'total'       => $total,
                    'next_cursor' => $nextCursor,
                    'has_more'    => $hasMore,
                ],
            ]);
        }

        return response()->json([
            'status' => true,
            'data'   => $mappedData,
            'meta'   => [
                'current_page' => $orders->currentPage(),
                'per_page'     => $orders->perPage(),
                'total'        => $orders->total(),
                'last_page'    => $orders->lastPage(),
                'next_cursor'  => $nextCursor,
                'has_more'     => $hasMore,
            ],
        ]);
    }

    /**
     * Revisión del arreglo de la .232 (.237; hallazgo 5, motorizado renombrado): de quién es cada pedido de la página que tiene
     * motorizado (Agencies\RiderOwners), leído de una vez por agencia. La tarjeta de la agencia dice «Lo lleva:» con el nombre de
     * HOY de su fila (rider_label): si la agencia corrigió «Pedro» a «Pedro G.», ya no dice «Pedro» (que hoy es otro).
     */
    private function riderOwnersFor(iterable $orders, ?\App\Services\Agencies\RiderOwners $owners = null): \App\Services\Agencies\RiderOwners
    {
        return ($owners ?? new \App\Services\Agencies\RiderOwners())->load(collect($orders)->filter(fn ($o) => $o->getAttribute('rider_name') !== null)
            ->pluck('agency_id')->filter()->all());
    }

    /**
     * Grouped Index for Kanban view (API STORM REDUCTION)
     */
    public function kanban(Request $request)
    {
        $user = Auth::user();
        $fieldUser = \App\Services\Agencies\AgencyPrivacy::isField($user); // .266: sin «dónde más hay stock»
        
        // Base query with same filters as index
        $baseQuery = Order::with(['client', 'agent', 'deliverer', 'status', 'payments', 'shop', 'agency', 'changeExtra'])
            ->withCount('updates');

        // 🔒 Reglas por rol (Dinámico: Vendedor/Vendedora detectado por texto)
        $roleName = $user->role ? strtolower(trim($user->role->description)) : '';
        $superRoles = ['admin', 'manager', 'gerente', 'master'];
        
        // Detectar si es vendedor/vendedora de forma dinámica
        $isAgent = str_contains($roleName, 'vende');

        if ($isAgent) {
            $baseQuery->whereIn('agent_id', $this->visibleAgentIds($user, $request));
        } elseif ($roleName === 'repartidor') {
            $baseQuery->where('deliverer_id', $user->id)
                      ->whereDate('updated_at', now());
        } elseif ($roleName === 'agencia') {
            $baseQuery->where('agency_id', $user->id)
                      ->whereDoesntHave('status', function($sq) {
                          $sq->where('description', 'Cancelado');
                      });
        }

        // Apply filters
        if ($request->filled('agent_id')) {
            $baseQuery->where('agent_id', $request->agent_id);
        }
        if ($request->filled('seller_id')) {
            $baseQuery->where('agent_id', $request->seller_id);
        }
        if ($request->filled('agency_id')) {
            $baseQuery->where('agency_id', $request->agency_id);
        }
        
        if ($request->filled('city_id')) {
            $cityId = $request->city_id;
            $cityName = \App\Models\City::find($cityId)?->name;
            $baseQuery->where(function($q) use ($cityId, $cityName) {
                $q->where('city_id', $cityId);
                if ($cityName) {
                    $q->orWhereHas('client', function($cq) use ($cityName) {
                        $cq->where('city', 'like', "%{$cityName}%");
                    });
                }
            });
        }

        if ($request->filled('date_from')) {
            $baseQuery->whereDate('processed_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $baseQuery->whereDate('processed_at', '<=', $request->date_to);
        }
        
        if ($request->filled('search')) {
            $term = $request->search;
            $baseQuery->where(function($q) use ($term) {
                $q->where('id', 'like', "%{$term}%")
                  ->orWhere('name', 'like', "%{$term}%")
                  ->orWhere('order_number', 'like', "%{$term}%")
                  ->orWhereHas('client', function($cq) use ($term) { 
                      $cq->where('first_name', 'like', "%{$term}%")
                         ->orWhere('last_name', 'like', "%{$term}%")
                         ->orWhere('phone', 'like', "%{$term}%")
                         ->orWhere('city', 'like', "%{$term}%")
                         ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$term}%"]);
                  });
            });
        }

        $binanceRate = \App\Models\Setting::where('key', '=', 'rate_binance_usd')->first()?->value ?? 0;
        $bcvRate = \App\Models\Setting::where('key', '=', 'rate_bcv_usd')->first()?->value ?? 0;

        $this->applyKanbanWindow($baseQuery, $request, $user);

        // Group counts efficiently (no N+1 issues)
        // Clean query for grouping to avoid SQL errors with orderBy
        $totalsQuery = $baseQuery->clone();
        
        $statusCounts = $totalsQuery->select('status_id', \DB::raw('count(*) as total_count'))
            ->groupBy('status_id')
            ->pluck('total_count', 'status_id');

        $grouped = [];
        $statusMap = \App\Models\Status::all()->keyBy('id');
        // .197: lo de cada columna se lee de una vez (los almacenes y las tasas, una vez para todo el tablero)
        $listData = app(\App\Services\Orders\OrderListData::class);
        $riderOwners = new \App\Services\Agencies\RiderOwners(); // revisión del arreglo de la .232 (.237; hallazgo 5): una vez por agencia
        // negocio-3: el historial del cliente de todas las tarjetas del tablero, en una sola consulta al final
        $withHistory = ClientHistory::visibleTo($user->role?->description);
        $boardOrders = [];

        foreach ($statusMap as $statusId => $status) {
            $statusName = $status->description;
            $total = $statusCounts->get($statusId, 0);

            // Special logic for specific tabs if needed (mirroring index method)
            $statusQuery = $baseQuery->clone();
            
            if ($statusName === 'Programado para otro dia') {
                $statusQuery->whereDate('scheduled_for', '>', now()->toDateString())
                            ->whereDate('updated_at', now()->toDateString());
                // Recalculate count for this special case
                $total = $statusQuery->count();
            } else {
                $statusQuery->where('status_id', $statusId);
            }

            $grouped[$statusName] = [
                'items' => [],
                'total' => $total,
                'next_cursor' => null,
            ];

            if ($total > 0) {
                // Fetch first 15 items with actual orderings
                $orders = $statusQuery->orderBy('updated_at', 'desc')
                    ->orderBy('id', 'desc')
                    ->take(15)
                    ->get();
                $listData->load($orders);
                $this->riderOwnersFor($orders, $riderOwners);
                $waiting = in_array($statusName, \App\Services\Inventory\DeliveredQuestions::STATUSES, true)
                    ? app(\App\Services\Inventory\DeliveredQuestions::class)->waitingMany($orders->pluck('id')->all()) : [];

                // .222 (diseno-1): desde dónde sigue la columna al bajar (GET /orders con after), tomado ANTES de
                // syncStockStatus, que puede guardar la orden y cambiarle updated_at
                $last = $orders->last();
                $grouped[$statusName]['next_cursor'] = $last ? $last->getRawOriginal('updated_at') . '|' . $last->id : null;

                foreach ($orders as $order) {
                    $order->syncStockStatus();
                    $check = $order->getStockDetails();
                    \App\Services\Payments\PayerPhone::reveal($order, $user); // 2A: el teléfono del pago, solo a quien lo ve
                    $orderArray = $order->toArray();
                    $orderArray = $riderOwners->addLabel($order, $orderArray);
                    $orderArray['waits_delivery_answer'] = isset($waiting[(int) $order->id]);
                    
                    if ($user->role?->description === 'Agencia') {
                        $orderArray['agent'] = null;
                        $orderArray['agent_id'] = null;
                    }
                    
                    $orderArray['has_stock_warning'] = $check['has_warning'] && !$order->isStockDeducted();
                    $orderArray['binance_rate'] = $binanceRate;
                    $orderArray['bcv_rate'] = $bcvRate;

                    // 📦 Solo para la columna "Sin Stock": dónde sí hay stock útil. .266: nunca para la agencia ni el repartidor
                    $orderArray = !\App\Services\Payments\UndeliveredRefunds::visibleTo($user) ? \App\Services\Payments\UndeliveredRefunds::hideFromField($order, $orderArray) : $orderArray;
                    $orderArray['stock_elsewhere'] = ($statusName === \App\Constants\OrderStatus::SIN_STOCK && !$fieldUser)
                        ? $order->getStockAvailabilityElsewhere()
                        : [];

                    $grouped[$statusName]['items'][] = $orderArray;
                    if ($withHistory) {
                        $boardOrders[] = [$statusName, array_key_last($grouped[$statusName]['items']), $order];
                    }
                }
            }
        }
        if ($withHistory && $boardOrders !== []) {
            $histories = app(ClientHistory::class)->forOrders(array_column($boardOrders, 2));
            foreach ($boardOrders as [$column, $i, $order]) {
                $grouped[$column]['items'][$i]['client_history'] = $histories[$order->id] ?? null;
            }
        }

        return response()->json(['status' => true, 'data' => $grouped]);
    }
    public function assignAgent(Request $request, Order $order)
    {
        $request->validate([
            'agent_id' => 'required|exists:users,id',
        ]);

        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        $agent = User::findOrFail($request->agent_id);

        if ($agent->role->description !== 'Vendedor') {
            return response()->json([
                'status' => false,
                'message' => 'El usuario seleccionado no es un vendedor válido'
            ], 422);
        }
        if ($agent->isDeactivated()) {
            return response()->json(['status' => false, 'message' => "La cuenta de {$agent->names} está desactivada: elige otra vendedora."], 422);
        }

        // [CAMBIO POR SOLICITUD DEL CLIENTE - 2026-03-11]
        // Al reasignar manualmente un vendedor, el status de la orden debe
        // permanecer igual al que tenía antes de la reasignación, salvo en Nuevo (.222, dueño 14/12/2026).
        // Anteriormente, siempre se forzaba el status a "Asignado a vendedor",
        // lo que hacía perder el rastro del estado real (ej: "Reprogramada").
        // pedidos-6: en "Nuevo" ella no lo ve; pasa a "Asignado a vendedor" también si se elige la misma vendedora
        // (con otra, también lo hace OrderStateObserver)
        $wasNew = $order->status?->description === OrderStatus::NUEVO;
        // 23/12/2026 (dueño): ningún pedido pasa a una vendedora mientras la agencia de su ciudad no firme su inventario
        if ($wasNew && !$order->agent_id && ($waits = app(\App\Services\Inventory\InventoryPause::class)->orderStop($order))) {
            return response()->json(['status' => false, 'message' => "Todavía no se puede asignar: {$waits}. Cuando lo firme, se reparte solo."], 422);
        }
        $order->agent_id = $agent->id;
        if ($wasNew && ($assigned = Status::where('description', OrderStatus::ASIGNADO_VENDEDOR)->value('id'))) {
            $order->status_id = $assigned;
        }
        $order->save();

        // Regenerar la comisión si la orden ya estaba entregada. Solo al entregar: Fran, Módulo 4, R9 (2026-10-12):
        // "solamente y exclusivamente… cuando la orden esté entregada, no cuando esté confirmada"
        if ($order->status && $order->status->description === 'Entregado') {
            \App\Models\Earning::where('order_id', $order->id)
                ->where('role_type', 'vendedor')
                ->delete();

            app(\App\Services\CommissionService::class)->generateForDeliveredOrder($order);
        }

        // 🔗 Sync with client to ensure consistency in CRM
        if ($order->client_id) {
            \App\Models\Client::where('id', $order->client_id)->update(['agent_id' => $agent->id]);
        }

        // 📡 Broadcast for real-time updates
        event(new \App\Events\OrderUpdated($order));

        // 🔔 Notify Agent
        try {
            $agent->notify(new OrderAssignedNotification($order, "Nueva orden asignada: {$order->number_label}"));
        } catch (\Exception $e) {
            // Log error but don't fail the request
            \Log::error('Error sending notification: ' . $e->getMessage());
        }

        return response()->json([
            'status' => true,
            'message' => $wasNew ? "Listo: {$agent->names} la tiene en «Asignado a vendedor»." : "Listo: la orden es de {$agent->names}.",
            'order' => $order->load('agent', 'status', 'client'),
        ]);
    }
    public function assignAgency(Request $request, Order $order)
    {
        $request->validate([
            'agency_id' => 'required|integer',
            'force_stock' => 'nullable|boolean',
        ]);

        // .149: la misma regla que "Cambiar ciudad o agencia" (antes cualquier vendedora con acceso al pedido)
        if ($stop = OrderRelocation::stop(OrderRelocation::who(Auth::user(), $order), $order->status?->description, !$order->agency_id)
            ?? app(OrderRelocation::class)->centerStop($order)) {
            return response()->json(['status' => false, 'message' => $stop], 403);
        }

        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        // Fran (2026-10-03): sin talla no se manda a la agencia
        if ($missing = $this->missingSizeMessage($order)) {
            return response()->json(['status' => false, 'message' => $missing], 422);
        }
        if ($pending = ChangeRules::pendingMessage($order)) {
            return response()->json(['status' => false, 'message' => $pending, 'change_approval_pending' => true], 422);
        }

        // 🧩 Resolver agencia. Aceptamos un USUARIO con rol Agencia (caso normal del
        // diálogo y de stock_elsewhere.agency_user_id). Por compatibilidad, si el id
        // corresponde a un warehouse, lo resolvemos hacia su usuario asociado.
        $agencyUser = User::find($request->agency_id);
        $warehouse  = $agencyUser ? Warehouse::where('user_id', $agencyUser->id)->first() : null;

        if (!$agencyUser) {
            $warehouse  = Warehouse::find($request->agency_id);
            $agencyUser = $warehouse?->user_id ? User::find($warehouse->user_id) : null;
        }

        // Debe existir al menos un destino válido (agencia o almacén).
        if (!$agencyUser && !$warehouse) {
            return response()->json(['status' => false, 'message' => 'Agencia no válida.'], 422);
        }
        if ($agencyUser?->isDeactivated()) {
            return response()->json(['status' => false, 'message' => "La cuenta de {$agencyUser->names} está desactivada: elige otra agencia."], 422);
        }

        // ✅ Mantener consistencia: agency_id (usuario) <-> warehouse_id.
        // getStockDetails() resuelve el almacén vía agency_id, así que ambos
        // deben quedar sincronizados para que el chequeo de stock apunte al
        // almacén correcto. (Si el almacén no tiene usuario-agencia asociado,
        // se mantiene el comportamiento legacy: solo warehouse_id.)
        // Cupo de la agencia (tarea 6): el Admin puede forzar una asignación sobre el máximo; los demás no.
        $router = app(\App\Services\Agencies\AgencyRouter::class);
        $canForce = in_array(Auth::user()->role?->description, ['Admin', 'Master'], true);
        $forced = false;
        if ($agencyUser && !$router->hasRoom($agencyUser, $order)) {
            if (!$canForce) {
                return response()->json(['status' => false, 'message' => "{$agencyUser->names} está en su máximo de órdenes activas ({$agencyUser->max_active_orders}). Elige otra agencia o pídele al administrador que la fuerce."], 422);
            }
            $forced = true;
        }

        $order->agency_id    = $agencyUser?->id;
        $order->warehouse_id = $warehouse?->id;
        $order->agency_locked = true; // elegida a mano: el reparto automático no la cambia
        // 29/12/2026: el mismo freno de "Cambiar ciudad o agencia" (OrderRelocation::move): no queda apartando donde no hay
        $inSinStock = $order->status?->description === OrderStatus::SIN_STOCK;
        $missing = $order->isDirty(['agency_id', 'warehouse_id']) || !$inSinStock
            ? app(OrderAvailability::class)->missingAfterMove($order, $inSinStock ? OrderStatus::SIN_STOCK : OrderStatus::ASIGNAR_A_AGENCIA) : [];
        if ($missing !== []) {
            $short = OrderRelocation::shortMessage($agencyUser?->names ?? $warehouse->name, $missing);
            $isOwner = Auth::user()->role?->description === 'Admin';
            if (!$isOwner || !$request->boolean('force_stock')) {
                return response()->json(['status' => false, 'no_stock' => $isOwner,
                    'message' => $short . ($isOwner ? ' Si lo pasas igual, su inventario queda en negativo.' : ' Elige otra agencia.')], 422);
            }
            \App\Models\OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => 'agency_routing',
                'description' => "{$short} El dueño lo pasó igual: su inventario queda en negativo."]);
        }
        if ($forced) {
            \App\Models\OrderActivityLog::create([
                'order_id' => $order->id,
                'user_id' => Auth::id(),
                'action' => 'agency_routing',
                'description' => "Asignación forzada a {$agencyUser->names}, que estaba en su máximo ({$agencyUser->max_active_orders} activas).",
            ]);
        }

        $sinStockStatus = Status::where('description', OrderStatus::SIN_STOCK)->first();
        $wasSinStock    = $sinStockStatus && $order->status_id === $sinStockStatus->id;
        $message        = 'Orden asignada a la agencia correctamente';

        if ($wasSinStock) {
            // 📦 Caso "Sin Stock": guardamos primero la nueva agencia para que el
            // chequeo de stock evalúe el nuevo almacén.
            $order->save();
            $order->refresh();

            // ⚠️ Solo avanza si hasStock() (el mismo chequeo del Kanban); si no, rebotaría a "Sin Stock" (OrderRelocation)
            $message = app(OrderRelocation::class)->releaseSinStock($order, $agencyUser?->names ?? $warehouse?->name ?? 'nueva agencia')
                ?? 'Se reasignó la agencia, pero ese almacén tampoco tiene stock suficiente. La orden permanece en "Sin Stock".';
        } else {
            // Flujo normal: mover a "Asignar a agencia".
            $statusId = Status::where('description', '=', 'Asignar a agencia')->first()?->id;
            if ($statusId) {
                $order->status_id = $statusId;
            }
            // ⏱️ TIMER: Iniciar cronómetro si no existe. Solo aquí (.222): saliendo de "Sin Stock" el pedido vuelve a
            // su Llamado sin confirmarse, y received_at es también "se confirmó" para el cierre (OrderStateRules)
            if (!$order->received_at) {
                $order->received_at = now();
            }
            $order->save();

            // 📦 Immediately sync stock status after agency assignment
            if (method_exists($order, 'syncStockStatus')) {
                $order->syncStockStatus();
            }
        }

        // 📡 BROADCAST EVENT: Ensure frontend updates for agency
        if (class_exists('\App\Events\OrderUpdated')) {
            event(new \App\Events\OrderUpdated($order));
        }

        $order->load(['agency', 'warehouse', 'status']);
        $orderArray = $order->toArray();
        // Recalcular stock_elsewhere: si quedó en "Sin Stock" puede que aún haya
        // otras opciones; si salió de "Sin Stock", se devuelve vacío.
        $orderArray['stock_elsewhere'] = ($order->status?->description === OrderStatus::SIN_STOCK)
            ? $order->getStockAvailabilityElsewhere()
            : [];

        return response()->json([
            'status' => true,
            'message' => $message,
            'order' => $orderArray,
        ]);
    }
    /**
     * GET ?product_id=: lo que hay de ese producto, y de cada talla, para agregarlo a esta orden como upsell
     * (Fran, 2026-10-02). La pantalla marca "no hay" y no deja elegir esas tallas. null = no se puede saber
     * (orden sin agencia, o devolución/cambio): no se limita.
     */
    public function upsellOptions(Request $request, Order $order)
    {
        $request->validate(['product_id' => 'required|exists:products,id']);
        $product = Product::findOrFail($request->product_id);
        $variants = $product->variants()->where('is_active', true)->orderBy('id')->get();
        $warehouseIds = app(OrderAvailability::class)->warehouses($order);
        $checked = $warehouseIds !== [] && !($order->is_return || $order->is_exchange);

        $already = fn (?int $variantId) => app(OrderAvailability::class)->already($order, (int) $product->id, $variantId);
        $byVariant = $checked ? $this->variantAvailability($order, $variants->pluck('id')->all()) : [];
        $productStock = $checked && $variants->isEmpty()
            ? (int) \App\Models\Inventory::whereIn('warehouse_id', $warehouseIds)->where('product_id', $product->id)->get()->max('useful_stock')
            : 0;

        $options = $variants->map(fn ($v) => [
            'id'        => $v->id,
            'title'     => $v->title,
            'available' => $checked ? max(0, ($byVariant[$v->id] ?? 0) - $already($v->id)) : null,
        ])->values()->all();
        // Revisión de la S10 (trampa 1): la agencia no ve el número de lo que tiene por contar (null: no se limita en pantalla;
        // al guardar, upsellStockProblem lo revisa igual)
        $blind = in_array((int) $product->id, \App\Services\Inventory\Blind::forViewer(\Illuminate\Support\Facades\Auth::user()), true);

        return response()->json([
            'status'    => true,
            'checked'   => $checked,
            'available' => !$blind && $checked && $variants->isEmpty() ? max(0, $productStock - $already(null)) : null,
            'variants'  => $blind ? \App\Services\Inventory\Blind::hideVariants($options) : $options,
        ]);
    }

    public function addUpsell(Request $request, Order $order)
    {
        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }
        // Revisión en pantalla (16/12/2026): lo mismo que al quitar (removeUpsell): la agencia no arma un cambio ni una devolución
        if (($order->is_return || $order->is_exchange) && $this->cannotEditReturnProducts()) {
            return response()->json(['status' => false, 'message' => 'Los productos de un cambio o una devolución los corrige la vendedora o el dueño.'], 403);
        }
        // Efectivo sin validar (paso 1, revisión; la pregunta 15 de la .265, ya decidida: en un pedido normal la agencia no agrega
        // ni quita productos ni cambia la cantidad o el precio, solo la vendedora y el dueño). La pantalla no le ofrece «+ Upsell»,
        // pero el servidor la dejaba: un upsell a $0 sacaba mercancía sin cobrarla, y uno barato que el cliente pagó completo
        // en la puerta le dejaba la diferencia. El repartidor ya no llega aquí (RestrictLimitedRoles): va de defensa
        if ($this->cannotEditReturnProducts()) {
            return response()->json(['status' => false, 'message' => 'Los productos de un pedido los agrega la vendedora o el dueño.'], 403);
        }

        // 🔥 CLIENT REQUEST: Si se modificaron productos originales y usuario NO es Admin,
        // NO permitir agregar upsells. Mensaje: contactar al admin
        $userRole = auth()->user()->role?->description;
        $isAdminOrManager = in_array($userRole, ['Admin', 'Gerente', 'Master']);
        $isRequestingUpsell = !$request->has('is_upsell') || $request->boolean('is_upsell');
        
        if ($order->has_modified_original_products && !$isAdminOrManager && $isRequestingUpsell) {
            return response()->json([
                'status' => false, 
                'message' => 'No puedes agregar upsells porque modificaste productos originales. Contacta al administrador.'
            ], 403);
        }
        $rules = [
            'product_id' => 'required|exists:products,id',
            'variant_id' => 'nullable|integer|exists:product_variants,id',
            'quantity' => 'required|integer|min:1',
        ];
        
        // Only require price for regular orders (not returns/exchanges)
        if (!($order->is_return || $order->is_exchange)) {
            $rules['price'] = 'required|numeric|min:0';
        }
        
        $request->validate($rules);

        $product = Product::findOrFail($request->product_id);

        // Tarea 4: un producto con tallas o variantes se agrega con la suya
        $variant = null;
        if ($request->filled('variant_id')) {
            $variant = ProductVariant::where('product_id', $product->id)->find($request->variant_id);
            if (!$variant) {
                return response()->json(['status' => false, 'message' => 'Esa variante no es de este producto.'], 422);
            }
        } elseif ($product->variants()->where('is_active', true)->exists()) {
            return response()->json(['status' => false, 'message' => 'Elige la talla o variante del producto.'], 422);
        }

        // For return/exchange orders, price is always 0 and is_upsell is false
        $isReturnOrExchange = ($order->is_return || $order->is_exchange);
        
        // Determine if it is an upsell
        // Default: YES (unless it's a return/exchange)
        // If 'is_upsell' is explicitly FALSE in request AND user is Admin/Gerente -> NO
        $userRole = auth()->user()->role?->description;
        $isAdminOrManager = in_array($userRole, ['Admin', 'Gerente', 'Master']);
        $requestedRegular = $request->has('is_upsell') && !$request->boolean('is_upsell');
        
        $isUpsell = !$isReturnOrExchange; // Default true for normal orders
        if ($isReturnOrExchange) {
            $isUpsell = false;
        } elseif ($isAdminOrManager && $requestedRegular) {
            $isUpsell = false;
        }

        $productPrice = $isReturnOrExchange ? 0 : $request->price;

        // Fran (2026-10-02): no se agrega un upsell, ni una talla, que no hay. En una devolución o un cambio
        // la pieza vuelve (o la revisa el cambio al salir), así que ahí no se mira.
        if (!$isReturnOrExchange && ($problem = $this->upsellStockProblem($order, $product, $variant, (int) $request->quantity))) {
            return response()->json(['status' => false, 'message' => $problem], 422);
        }

        OrderProduct::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'product_number' => $product->product_id,
            'title' => $product->title,
            'name' => $product->name,
            'description' => $product->description,
            'showable_name' => $variant ? $this->nameWithVariant($product->showable_name ?: $product->title, null, $variant->title) : $product->showable_name,
            'price' => round($productPrice),
            'quantity' => $request->quantity,
            'image' => $product->image,
            'is_upsell' => $isUpsell,
            'upsell_user_id' => $isUpsell ? auth()->id() : null,
        ]);

        // Only update total for non-return/exchange orders
        if (!$isReturnOrExchange) {
            // 🔥 FIX: Recalcular TOTAL desde cero
            $newTotal = \App\Models\OrderProduct::where('order_id', $order->id)
                ->sum(\Illuminate\Support\Facades\DB::raw('price * quantity'));
                
            $order->current_total_price = $newTotal + (float) ($order->express_fee ?? 0); // .164: el Delivery Express no se pierde
            $order->save();

            // 🆕 Si la orden ya está ENTREGADA, sincronizamos las comisiones de inmediato
            if ($order->status && $order->status->description === 'Entregado') {
                app(CommissionService::class)->generateForDeliveredOrder($order);
            }
        }

        // 📝 LOG: Registrar adición
        $productName = ($product->title ?? $product->name) . ($variant ? " ({$variant->title})" : '');
        \App\Models\OrderUpdate::create([
            'order_id' => $order->id,
            'user_id' => auth()->id() ?? 1,
            'message' => "➕ Producto agregado: {$productName} (x{$request->quantity}).",
        ]);

        return response()->json([
            'status' => true,
            'message' => $isReturnOrExchange ? 'Producto agregado a la devolución/cambio' : 'Upsell agregado correctamente',
            'order' => $this->hideAgentFromAgency($order->load('products.product', 'client', 'status', 'agent'))
        ]);
    }

    public function removeUpsell(Order $order, $itemId)
    {
        try {
            // 🔒 LOCK: No editar si está Entregado (excepto Admin)
            $order->load('status');
            if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
                return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
            }

            $item = OrderProduct::where('order_id', '=', $order->id)->where('id', '=', $itemId)->first();
            
            if (!$item) {
                return response()->json(['status' => false, 'message' => "Producto #{$itemId} no encontrado en la orden #{$order->id}."], 404);
            }

            // Revisión en pantalla (16/12/2026): la agencia (y el repartidor) no le quitan productos a un cambio ni a una
            // devolución: con eso se perdía la pieza que el cliente devuelve (no se abría nada en «Por recibir») y lo que se lleva
            // volvía a la venta. Los arma la vendedora (o el dueño), como «+ Agregar», que la agencia tampoco ve.
            if (($order->is_return || $order->is_exchange) && $this->cannotEditReturnProducts()) {
                return response()->json(['status' => false, 'message' => 'Los productos de un cambio o una devolución los corrige la vendedora o el dueño.'], 403);
            }
            // Efectivo sin validar (paso 1, revisión; la pregunta 15 de la .265, ya decidida): en un pedido normal la agencia (y el
            // repartidor) tampoco quitan el upsell de la vendedora. Quitarlo baja el total y agranda el vuelto que la agencia se
            // descuenta de lo que debe (el truco 9 por otra puerta: cobra $50, da $10 y el sistema dice que debe $20)
            if ($this->cannotEditReturnProducts()) {
                return response()->json(['status' => false, 'message' => 'Los productos de un pedido los quita la vendedora o el dueño.'], 403);
            }

            // For return/exchange orders, allow deleting any product (not just upsells)
            // For regular orders, ONLY ADMIN can delete original products, UNLESS order is Sin Stock and user is Vendedor
            $isAdmin = \Illuminate\Support\Facades\Auth::user()->role?->description === 'Admin';
            $isVendedor = \Illuminate\Support\Facades\Auth::user()->role?->description === 'Vendedor';
            $isSinStock = $order->status && $order->status->description === 'Sin Stock';
            
            if (!$isAdmin && !($order->is_return || $order->is_exchange) && !$item->is_upsell) {
                if (!($isVendedor && $isSinStock)) {
                    return response()->json(['status' => false, 'message' => 'No es un upsell. Solo admins pueden eliminar productos base.'], 403);
                }
            }

            $item->delete();

            // Only update total for non-return/exchange orders (they always have $0 total)
            if (!($order->is_return || $order->is_exchange)) {
                // 🔥 FIX: Recalcular TOTAL desde cero
                $newTotal = \App\Models\OrderProduct::where('order_id', $order->id)
                    ->sum(\Illuminate\Support\Facades\DB::raw('price * quantity'));
                
                $order->current_total_price = $newTotal + (float) ($order->express_fee ?? 0); // .164: el Delivery Express no se pierde
                $order->save();

                // 🆕 Si la orden ya está ENTREGADA, sincronizamos las comisiones (quitará el upsell/producto del reporte)
                if ($order->status && $order->status->description === 'Entregado') {
                    app(CommissionService::class)->generateForDeliveredOrder($order);
                }
            }

            // 📝 LOG: Registrar eliminación
            $productName = $item->name ?? ($item->product ? $item->product->title : 'Producto #' . $item->id);
            \App\Models\OrderUpdate::create([
                'order_id' => $order->id,
                'user_id' => auth()->id() ?? 1,
                'message' => "🗑️ Producto eliminado: {$productName} (x{$item->quantity}).",
            ]);

            return response()->json([
                'status' => true,
                'message' => ($order->is_return || $order->is_exchange) ? 'Producto eliminado de la devolución/cambio' : 'Producto eliminado correctamente',
                'order' => $this->hideAgentFromAgency($order->load('products.product', 'client', 'status', 'agent'))
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Error al eliminar producto: ' . $e->getMessage(),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null,
            ], 500);
        }
    }

    /** Revisión en pantalla (16/12/2026): quien no arma los productos de un cambio o una devolución (la agencia y el repartidor). */
    private function cannotEditReturnProducts(): bool
    {
        return in_array(Auth::user()?->role?->description, ['Agencia', 'Repartidor'], true);
    }

    /**
     * Revisión en pantalla (16/12/2026): la agencia nunca recibe la ficha de la vendedora (nombre, teléfono, dirección, correo),
     * como en show() e index(). Antes llegaba entera en la respuesta de «cambiar estado» y la tarjeta mostraba su inicial.
     */
    private function hideAgentFromAgency(?Order $order): ?Order
    {
        if ($order && Auth::user()?->role?->description === 'Agencia') {
            $order->setRelation('agent', null);
        }

        // 23/12/2026: ni lo que se le devolvió al cliente de un pedido que no se entregó (tampoco el repartidor ni el operador)
        return $order ? \App\Services\Payments\UndeliveredRefunds::hideFrom(Auth::user(), $order) : null;
    }

    /**
     * Mensaje si a algún producto con tallas le falta elegir la talla (Fran, 2026-10-03: a las vendedoras se
     * les olvida y la agencia no sabe cuál llevar). Null si está todo.
     */
    private function missingSizeMessage(Order $order): ?string
    {
        $lines = OrderProduct::where('order_id', $order->id)->whereNull('variant_id')->get(['product_id', 'title', 'showable_name']);
        if ($lines->isEmpty()) {
            return null;
        }
        $withSizes = ProductVariant::whereIn('product_id', $lines->pluck('product_id')->unique())->where('is_active', true)
            ->distinct()->pluck('product_id')->all();
        $names = $lines->filter(fn ($l) => in_array($l->product_id, $withSizes))
            ->map(fn ($l) => $l->showable_name ?: $l->title)->unique()->values();
        if ($names->isEmpty()) {
            return null;
        }

        return 'Falta elegir la talla de ' . $names->implode(', ') . '. Elígela en la orden antes de mandarla a la agencia.';
    }

    public function updateProductQuantity(Request $request, Order $order, $itemId)
    {
        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }
        // .265: lo mismo que al agregar o quitar (addUpsell, removeUpsell): la agencia no cambia cantidad, talla ni precio
        // de un producto de un cambio o una devolución
        if (($order->is_return || $order->is_exchange) && $this->cannotEditReturnProducts()) {
            return response()->json(['status' => false, 'message' => 'Los productos de un cambio o una devolución los corrige la vendedora o el dueño.'], 403);
        }

        $request->validate([
            'quantity' => 'nullable|integer|min:1',
            'price' => 'nullable|numeric|min:0', // 🆕 Permitir editar precio
            'variant_id' => 'nullable|integer|exists:product_variants,id', // tarea 4: cambiar la talla
        ]);

        $item = OrderProduct::where('order_id', $order->id)->where('id', $itemId)->firstOrFail();

        $newVariant = null;
        if ($request->filled('variant_id') && (int) $request->variant_id !== (int) $item->variant_id) {
            $newVariant = ProductVariant::where('product_id', $item->product_id)->find($request->variant_id);
            if (!$newVariant) {
                return response()->json(['status' => false, 'message' => 'Esa variante no es de este producto.'], 422);
            }
        }

        // For return/exchange orders, price is 0 so impact is just quantity
        // For regular orders,we recalculate total
        
        // Calculate difference for total price update
        $oldQuantity = $item->quantity;
        $oldPrice = $item->price;
        
        $newQuantity = $request->filled('quantity') ? $request->input('quantity') : $oldQuantity;
        $newPrice = $request->filled('price') ? $request->input('price') : $oldPrice;

        // Efectivo sin validar (paso 1, revisión; punto 10 y truco 9): lo que la pantalla no le deja a la agencia ni al repartidor,
        // tampoco el servidor. Bajar el precio o la cantidad baja el total y agranda el vuelto que la agencia se descuenta de lo
        // que debe. Cambiar solo la talla sí (la pantalla se lo deja)
        // (revisión) Con una lista de los que sí pueden, como «Guardar Pagos» (un rol raro, como «Shopify», tampoco). A los demás,
        // mandar el mismo precio y la misma cantidad (por ejemplo con la talla) no les cambia nada: lo que mandan se toma como lo
        // que ya había (un «20.004» pasaba el freno y marcaba el pedido como «productos modificados», sin upsells para la vendedora)
        if (!in_array(Auth::user()?->role?->description, ['Admin', 'Gerente', 'Master', 'Vendedor'], true)) {
            if ((int) $newQuantity !== (int) $oldQuantity || round((float) $newPrice, 2) !== round((float) $oldPrice, 2)) {
                return response()->json(['status' => false, 'message' => 'El precio y la cantidad los corrige la vendedora.'], 403);
            }
            [$newQuantity, $newPrice] = [$oldQuantity, $oldPrice];
        }

        // Fran (2026-09-30 y 2026-10-03): no se puede marcar una talla que no hay, tampoco el Admin.
        if ($newVariant) {
            // Menos lo que otras líneas del pedido ya llevan de esa talla
            $have = max(0, ($this->variantAvailability($order, [$newVariant->id])[$newVariant->id] ?? 0)
                - app(OrderAvailability::class)->already($order, (int) $item->product_id, (int) $newVariant->id));
            if ($have < (int) $newQuantity) {
                return response()->json([
                    'status' => false,
                    'message' => $have > 0
                        ? "De la talla {$newVariant->title} solo hay {$have}: no alcanza para este pedido."
                        : "No hay talla {$newVariant->title} disponible: elige otra.",
                ], 422);
            }
        }
        
        // 29/12/2026 (dueño): subir la cantidad se revisa igual que agregar un producto, también al Admin (con talla nueva, arriba).
        // En un cambio o una devolución no, como al agregar
        if (!$newVariant && (int) $newQuantity > (int) $oldQuantity && !($order->is_return || $order->is_exchange) && ($product = Product::find($item->product_id))
            && ($problem = $this->upsellStockProblem($order, $product, $item->variant_id ? ProductVariant::find($item->variant_id) : null,
                (int) $newQuantity - (int) $oldQuantity, true))) {
            return response()->json(['status' => false, 'message' => $problem], 422);
        }

        if ($oldQuantity == $newQuantity && $oldPrice == $newPrice && !$newVariant) {
             return response()->json([
                'status' => true,
                'message' => 'Producto actualizado correctamente',
                'order' => $this->hideAgentFromAgency($order->fresh(['products.product', 'client', 'status', 'agent']))
            ]);
        }

        // 🔥 CLIENT REQUEST: Si se modifica un producto original (no upsell), marcar la orden
        // Esto bloqueará la posibilidad de agregar upsells. Cambiar solo la talla no cuenta (tarea 4).
        // .265: la base lo devuelve como 0 o 1 (sin cast): con «!== true» se volvía a guardar en cada edición
        if (!$item->is_upsell && ! $order->has_modified_original_products
            && ($oldQuantity != $newQuantity || $oldPrice != $newPrice)) {
            $order->has_modified_original_products = true;
            $order->save();
        }

        $oldSubtotal = $oldQuantity * $oldPrice;
        $newSubtotal = $newQuantity * $newPrice;
        $diff = $newSubtotal - $oldSubtotal;

        // Cambiar solo la talla no toca cantidad, precio ni total: el total de Shopify puede traer
        // cargos que no están en las líneas, y recalcularlo los borraba (hallazgo H1 de la guía)
        $onlyVariant = $oldQuantity == $newQuantity && $oldPrice == $newPrice;

        // Update item
        $oldVariantTitle = $item->variant_id ? $item->size : null;
        if (!$onlyVariant) {
            $item->quantity = $newQuantity;
            $item->price = round($newPrice);
        }
        if ($newVariant) {
            // La variante cambia el nombre de la talla; si la orden ya tenía el stock fuera, OrderStock
            // devuelve la talla vieja y saca la nueva (OrderProductObserver)
            $item->variant_id = $newVariant->id;
            $item->showable_name = $this->nameWithVariant($item->showable_name ?: $item->title, $oldVariantTitle, $newVariant->title);
        }
        $item->save();

        // Update order total
        if (!$onlyVariant && !($order->is_return || $order->is_exchange)) {
            // 🔥 FIX: Recalcular TOTAL desde cero sumando todos los items
            // Esto corrige errores de cálculo incremental si el precio base cambia
            $newTotal = \App\Models\OrderProduct::where('order_id', $order->id)
                ->sum(\Illuminate\Support\Facades\DB::raw('price * quantity'));
                
            $order->current_total_price = $newTotal + (float) ($order->express_fee ?? 0); // .164: el Delivery Express no se pierde
            $order->save();
            
            // 🆕 Si la orden ya está ENTREGADA, sincronizamos las comisiones
            if ($order->status && $order->status->description === 'Entregado') {
                app(CommissionService::class)->generateForDeliveredOrder($order);
            }
        }

        // 📝 LOG: Registrar el cambio en el historial
        $changeDetails = [];
        if ($oldQuantity != $newQuantity) {
            $changeDetails[] = "cantidad de {$oldQuantity} a {$newQuantity}";
        }
        if ($oldPrice != $newPrice) {
            $changeDetails[] = "precio de $" . number_format($oldPrice, 2) . " a $" . number_format($newPrice, 2);
        }
        if ($newVariant) {
            $changeDetails[] = "talla o variante de " . ($oldVariantTitle ?: 'sin variante') . " a {$newVariant->title}";
        }
        
        $productName = $item->name ?? ($item->product ? $item->product->title : 'Producto #' . $item->id);
        $message = "🛠️ Producto '{$productName}' actualizado: " . implode(', ', $changeDetails) . ".";

        \App\Models\OrderUpdate::create([
            'order_id' => $order->id,
            'user_id' => auth()->id() ?? 1,
            'message' => $message,
        ]);

        // Tarea 4: si estaba "Sin Stock" y con la talla nueva ya alcanza, sale sola (como cuando entra stock).
        // Si la talla la tiene otra agencia de su ciudad, la orden pasa antes a esa.
        if ($newVariant) {
            try {
                app(\App\Services\Agencies\AgencyRouter::class)->provisional($order->fresh('products'));
                app(\App\Services\InventoryService::class)->recoverFromSinStock($order->fresh());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'status' => true,
            'message' => 'Producto actualizado correctamente',
            'order' => $this->hideAgentFromAgency($order->fresh(['products.product', 'client', 'status', 'agent']))
        ]);
    }

    // 🔥 CLIENT REQUEST: Allow Admin to manually edit order total
    public function updateTotal(Request $request, Order $order)
    {
        // 🔒 Only Admin can do this
        if (auth()->user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'Solo el administrador puede editar el total manualmente.'], 403);
        }

        $request->validate([
            'total' => 'required|numeric|min:0',
        ]);

        $order->current_total_price = round($request->total);
        $order->save();

        // If order is delivered, regenerate commissions
        if ($order->status && $order->status->description === 'Entregado') {
            app(CommissionService::class)->generateForDeliveredOrder($order);
        }

        return response()->json([
            'status' => true,
            'message' => 'Total actualizado correctamente',
            'order' => $this->hideAgentFromAgency($order->fresh(['products.product', 'client', 'status', 'agent']))
        ]);
    }

    public function create() {}
    public function store(Request $request)
    {
        // 1. Validation
        $request->validate([
            'client_name' => 'required|string',
            'client_phone' => 'required|string',
            'client_province' => 'required|string',
            'client_address' => 'nullable|string',
            'products' => 'required|array|min:1',
            'products.*.id' => 'required|exists:products,id',
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.price' => 'nullable|numeric|min:0',
            'products.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'agent_id' => 'nullable|exists:users,id'
        ]);

        // Tarea 4: un producto con tallas o variantes se pide con la suya
        foreach ($request->products as $p) {
            $variantId = $p['variant_id'] ?? null;
            if ($variantId && !ProductVariant::where('product_id', $p['id'])->whereKey($variantId)->exists()) {
                return response()->json(['status' => false, 'message' => 'Una de las variantes no es de su producto.'], 422);
            }
            if (!$variantId && ProductVariant::where('product_id', $p['id'])->where('is_active', true)->exists()) {
                $title = Product::whereKey($p['id'])->value('title');
                return response()->json(['status' => false, 'message' => "Elige la talla o variante de {$title}."], 422);
            }
        }
        if ($message = $this->unavailableVariantMessage($request->client_province, $request->products)) {
            return response()->json(['status' => false, 'message' => $message], 422);
        }

        \DB::beginTransaction();
        try {
            // 2. Client Logic
            // Clean phone number / logic could be added here, but for now direct usage
            // 2. Client Logic
            // Clean phone number / logic check
            // .240 (whatsapp-4; dueño, 14/12/2026): por los últimos 10 dígitos, como el mensaje que llega, Shopify y el formulario.
            // Antes buscaba el teléfono exacto («04121234567» no encontraba al «📱 Lead» +584121234567) y creaba un cliente
            // repetido: las respuestas y la ubicación del cliente no llegaban al pedido
            $client = Client::byPhone($request->client_phone);

            if (!$client) {
                // Use a large random number ID for manual clients to mock Shopify ID
                $tempId = (int) (microtime(true) * 1000); 
                
                $client = Client::create([
                    'phone'           => $request->client_phone,
                    'customer_id'     => $tempId,
                    'customer_number' => $tempId,
                    'first_name'      => $request->client_name,
                    'province'        => $request->client_province,
                    'city'            => $request->client_province, 
                    'address1'        => $request->client_address,
                    'country_name'    => 'Venezuela'
                ]);
            } else {
                // Update basic info to match latest manual entry
                $client->update([
                    'first_name' => $request->client_name,
                    'province'   => $request->client_province,
                    'city'       => $request->client_province, 
                    'address1'   => $request->client_address,
                ]);
            }

            // 3. Determine Agent
            $currentUser = Auth::user();
            $agentId = null;

            if ($currentUser->role->description === 'Vendedor') {
                $agentId = $currentUser->id;
            } else {
                // Admin/Gerente logic
                if ($request->has('agent_id')) {
                    $agentId = $request->agent_id;
                } else {
                    $agentId = null; 
                }
            }

            // 4. City/Agency Logic
            $cityMatch = null;
            if ($request->client_province) {
                 $cityMatch = \App\Models\City::whereRaw('UPPER(name) = ?', [strtoupper(trim($request->client_province))])->first();
            }
            
            $cityId = $cityMatch ? $cityMatch->id : null;
            $agencyId = $cityMatch ? $cityMatch->agency_id : null;
            $deliveryCost = $cityMatch ? $cityMatch->delivery_cost_usd : 0;

            // 5. Create Order Header
            $lastOrder = Order::orderBy('id', 'desc')->first();
            $nextId = $lastOrder ? $lastOrder->id + 1 : 1;
            $orderName = "MAN-" . $nextId;

            $statusDescription = $agentId ? 'Asignado a vendedor' : 'Nuevo';
            $status = Status::where('description', '=', $statusDescription)->first();

            // Generate a manual order_id (mocking Shopify ID)
            $manualOrderId = (int) (microtime(true) * 1000);

            // 🔥 Tarea 2: el observer no asigna al crear; se hace al final (OrderIntake::finish)
            $order = \App\Services\Orders\OrderIntake::deferring(fn () => Order::create([
                'order_id' => $manualOrderId, // Add generated ID
                'name' => $orderName,
                'order_number' => $nextId, 
                'currency' => 'USD', 
                'current_total_price' => 0, 
                'client_id' => $client->id,
                'agent_id' => $agentId,
                'agency_id' => $agencyId,
                'city_id' => $cityId,
                'delivery_cost' => $deliveryCost,
                'status_id' => $status ? $status->id : 1,
            ]));

            // 6. Products
            $total = 0;
            foreach ($request->products as $p) {
                $product = Product::find($p['id']);
                $quantity = $p['quantity'];
                
                $price = isset($p['price']) ? $p['price'] : $product->price;

                $variant = !empty($p['variant_id']) ? ProductVariant::find($p['variant_id']) : null;
                OrderProduct::create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'product_number' => $product->product_id, // Shopify ID mapping
                    'name' => $product->name,
                'title' => $product->title,
                'showable_name' => $variant ? $this->nameWithVariant($product->showable_name ?: $product->title, null, $variant->title) : $product->showable_name,
                'sku' => $product->sku,
                    'price' => round($price), 
                    'quantity' => $quantity,
                    'image' => $product->image
                ]);

                $total += ($price * $quantity);
            }

            $order->current_total_price = $total;
            $order->save();

            // Log activity
            \App\Models\OrderActivityLog::create([
                'order_id' => $order->id,
                'user_id' => $currentUser->id,
                'action' => 'created',
                'description' => "Orden creada manualmente por " . ($currentUser->name ?? 'Usuario')
            ]);
            
            // Notify Agent if assigned and user is not the agent
            if ($agentId && $agentId !== $currentUser->id) {
                 $agent = User::find($agentId);
                 if ($agent) {
                     try {
                         $agent->notify(new OrderAssignedNotification($order, "Nueva orden manual asignada: {$order->number_label}"));
                     } catch (\Exception $e) {}
                 }
            }

            // 🔔 NOTIFY ADMINS 🔔
            try {
                // $admins = User::whereHas('role', function($q) {
                //     $q->where('description', 'Admin');
                // })->get();
                
                // foreach ($admins as $admin) {
                //     /** @var \App\Models\User $admin */
                //      // Don't notify if the admin created it themselves (optional preference, but usually good to notify other admins)
                //      if ($admin->id !== $currentUser->id) { 
                //         $admin->notify(new OrderAssignedNotification($order, "Nueva orden manual creada: {$order->number_label} por {$currentUser->names}"));
                //      }
                // }
            } catch (\Exception $e) {}

            \DB::commit();

            app(\App\Services\Orders\OrderIntake::class)->finish($order); // .164: el mismo cierre que el formulario de la tienda

            // 📡 BROADCAST EVENT: New Order created
            event(new \App\Events\OrderUpdated($order));

            $created = $order->fresh(['client', 'status', 'products', 'agent', 'agency', 'deliverer', 'shop']);
            // .266 (dueño, 17/12/2026): la agencia que crea un pedido que va a otra agencia (la de esa ciudad) no recibe su ficha.
            // Revisión: ni su número de cuenta, ni el de su bodega o su motorizado. Solo en lo que se le responde: el pedido
            // guardado no cambia (por eso se arma aparte, sin tocar el modelo)
            if (\App\Services\Agencies\AgencyPrivacy::isAgency($currentUser) && (int) $created->agency_id !== (int) $currentUser->id) {
                $created = array_merge($created->toArray(), ['agency' => null, 'agency_id' => null, 'warehouse_id' => null,
                    'deliverer' => null, 'deliverer_id' => null]);
            }

            return response()->json([
                'status' => true,
                'order' => $created,
                'message' => 'Orden creada exitosamente'
            ]);

        } catch (\Exception $e) {
            \DB::rollBack();
            return response()->json(['status' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }
    public function edit(Order $order) {}
    
    /**
     * Get available status transitions for a specific order
     * Validates: payments, location, change, stock, and role-based flow rules
     */
    public function getAvailableStatuses(Request $request, Order $order)
    {
        $user = Auth::user();
        $userRole = $user->role?->description;
        
        // Get all statuses
        $allStatuses = Status::all();
        
        // Get flow rules for this role
        $superRoles = ['Admin', 'Gerente', 'Master'];
        
        $roleFlow = config("order_flow.{$userRole}") 
            ?? config("order_flow." . ucfirst($userRole)) 
            ?? config("order_flow." . strtolower($userRole));
            
        $transitions = in_array($userRole, $superRoles) 
            ? null 
            : ($roleFlow['transitions'] ?? []);
        
        $currentStatus = $order->status?->description ?? 'Nuevo';
        
        $transitionsNormalized = [];
        if ($transitions) {
            foreach ($transitions as $key => $value) {
                $transitionsNormalized[strtolower(trim($key))] = $value;
            }
        }
        
        $allowedByFlow = $transitions ? ($transitionsNormalized[strtolower(trim($currentStatus))] ?? []) : $allStatuses->pluck('description')->toArray();
        // .241 (pedidos-9; dueño, 14/12/2026): el Admin, el Gerente y el Master ven solo los estados que tienen columna en su
        // tablero (con «Rechazado»): ya no Activo, Inactivo, Reprogramado, los «Por aprobar…» ni Cambio de ubicacion. El que
        // tiene el pedido sale igual, marcado (abajo). Lo filtra el menú: el servidor no lo vuelve a revisar al guardar.
        if (in_array($userRole, $superRoles, true)) {
            $allowedByFlow = OrderStatus::SUPERVISOR_COLUMNS;
        }
        // .241 (pedidos-4; el dueño, 15/12/2026, la (b) del cruce): un cancelado lo saca solo el dueño. A los demás (también al
        // Gerente y al Master) el menú les trae solo el estado que tiene (abajo). La excepción: si el cliente tocó «Todavía lo
        // quiero» en las 72 horas de la pregunta, la vendedora del pedido ve también «Llamado 1» (StillWantsReopen).
        if (CancelledLock::locked($user, $order)) {
            $allowedByFlow = StillWantsReopen::allows($user, $order) ? [StillWantsReopen::TARGET] : [];
        }
        // Dueño, 23/12/2026: con el dinero devuelto no se reabre (tampoco el Admin): solo se puede pasar de «Cancelado» a «Rechazado»
        if (\App\Services\Payments\UndeliveredRefunds::blocksReopen($order)) {
            $allowedByFlow = array_values(array_intersect($allowedByFlow, \App\Services\Payments\UndeliveredRefunds::STATUSES));
        }

        // Business validations
        $totalPaid = $order->payments->sum('amount');
        $currentTotal = $order->current_total_price ?? 0;
        $changeAmount = $totalPaid - $currentTotal;
        
        $hasPayments = $totalPaid > 0;
        $hasChangeInfo = (abs($changeAmount) < 0.01) || ($changeAmount > 0 && !empty($order->change_covered_by));
        // Fran (2026-10-12): un link de Maps válido y, en una encomienda, los datos de quien la recibe
        $hasLocation = self::locationProblem($order) === null;
        $missingSize = $this->missingSizeMessage($order) !== null;
        $changePending = ChangeRules::needsApproval($order);
        
        // Public statuses for sellers (don't require payment validation)
        $sellerPublicStatuses = array_map('strtolower', array_map('trim', [
            'Llamado 1', 'Llamado 2', 'Llamado 3',
            'Programado para otro dia', 'Programado para mas tarde',
            'Cancelado', 'Novedad Solucionada', 'Esperando Ubicacion', 'Confirmado'
        ]));
        
        // Las encomiendas salen juntas en su viaje: a la agencia el menú no le ofrece sacar una suelta
        $allowedByFlow = array_values(array_filter($allowedByFlow, fn ($s) => \App\Services\Agencies\CourierTrips::blocks($user, $order, $s) === null));

        // Filter statuses based on all validations
        $availableStatuses = $allStatuses->filter(function($status) use (
            $order, $userRole, $currentStatus, $allowedByFlow, $hasPayments, $hasChangeInfo, $hasLocation, $sellerPublicStatuses, $missingSize, $changePending
        ) {
            $statusName = $status->description;
            
            // Always include current status (for UI check mark)
            if ($statusName === $currentStatus) {
                return true;
            }

            // Sin talla no se ofrece "Asignar a agencia" (Fran, 2026-10-03)
            if ($statusName === 'Asignar a agencia' && $missingSize) {
                return false;
            }

            // Pago mixto con vuelto de la agencia sin validar (Fran, 2026-10-03)
            if ($changePending && in_array($statusName, ChangeRules::BLOCKED_STATUSES, true)) {
                return false;
            }
            
            // Check flow rules first
            $allowedByFlowNormalized = array_map('strtolower', array_map('trim', $allowedByFlow));
            if (!in_array(strtolower(trim($statusName)), $allowedByFlowNormalized)) {
                return false;
            }
            
            // Skip all business validations for return/exchange orders
            if ($order->is_return || $order->is_exchange) {
                return true;
            }
            
            // 🔒 Validation for "Asignar a agencia"
            if ($statusName === 'Asignar a agencia') {
                return $hasPayments && $hasChangeInfo && $hasLocation;
            }
            
            // 🔒 Stock validation for "Entregado" and "En ruta"
            if (in_array($statusName, ['Entregado', 'En ruta'])) {
                if ($order->has_stock_warning && $userRole !== 'Admin') {
                    return false;
                }
            }
            
            // 🔒 Payment receipt validation for "Entregado" - REMOVED to allow option to show
            // Validation remains in updateStatus() to ensure integrity
            /*id ($statusName === 'Entregado' && empty($order->payment_receipt)) {
                return false;
            }*/
            
            // 🔒 General seller validation for non-public statuses
            $isPublic = in_array(strtolower(trim($statusName)), $sellerPublicStatuses);
            if (strtolower(trim($userRole)) === 'vendedor' && !$isPublic) {
                return $hasPayments && $hasChangeInfo;
            }
            
            // 🔒 Special rule for "Novedad Solucionada" -> "En ruta"
            // Solo permitir volver a ruta si la novedad fue por cambio de ubicación
            if ($currentStatus === 'Novedad Solucionada' && $statusName === 'En ruta') {
                 if (stripos($order->novedad_type, 'bicaci') === false) { 
                      return false;
                 }
            }
            
            return true;
        });

        // .241 (pedidos-4): los dos «Programado…» abren «Postponer Orden», así que salen solo si ese rol puede reprogramar el
        // pedido (PostponeRules): al Gerente y al Master, por ejemplo, no en un cancelado ni en uno entregado. El que ya tiene
        // el pedido sale igual, marcado.
        $postponeTargets = PostponeRules::allowedTargets($user, $order);
        $availableStatuses = $availableStatuses->reject(fn ($status) => $status->description !== $currentStatus
            && in_array($status->description, PostponeRules::TARGETS, true) && !in_array($status->description, $postponeTargets, true));
        // Mientras la agencia no diga si se entregó, el menú solo trae lo que se puede (Inventory\DeliveredQuestions)
        $questions = app(\App\Services\Inventory\DeliveredQuestions::class);
        if ($questions->blocks($order, OrderStatus::CANCELADO, $user)) {
            $availableStatuses = $availableStatuses->reject(fn ($status) => $questions->blocks($order, $status->description, $user) !== null);
        }

        return response()->json([
            'statuses' => $availableStatuses->values(),
            'current_status' => $currentStatus,
            'validations' => [
                'has_payments' => $hasPayments,
                'has_change_info' => $hasChangeInfo,
                'has_location' => $hasLocation,
                'location_problem' => self::locationProblem($order),
                'change_approval_pending' => $changePending,
            ]
        ]);
    }
    
    public function destroy(Order $order) {}
    public function uploadPaymentReceipt(Request $request, Order $order)
    {
        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        $order->load(['status']);
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        $request->validate([
            'payment_receipt' => 'nullable|image|max:10240', // 10MB
            'payment_receipts' => 'nullable|array',
            'payment_receipts.*' => 'image|max:10240',
        ]);

        $files = [];
        if ($request->hasFile('payment_receipt')) {
            $files[] = $request->file('payment_receipt');
        }
        if ($request->hasFile('payment_receipts')) {
            foreach($request->file('payment_receipts') as $file) {
                $files[] = $file;
            }
        }

        if (empty($files)) {
             return response()->json(['status' => false, 'message' => 'No se recibió ninguna imagen'], 400);
        }

        // .234 (dinero-1): la foto del repartidor se lee en el momento, solo si la revisión frena («enforce»): así el
        // «Entregado» que su app pide enseguida ya la encuentra leída. El interruptor es receipt_checks.rider_wait_seconds (0 la
        // apaga y todo vuelve a la cola de siempre, al instante)
        $started = microtime(true);
        $riderWait = Auth::user()?->role?->description === 'Repartidor' && \App\Services\Payments\ReceiptChecker::mode() === 'enforce'
            ? max(0, (int) rescue(fn () => \App\Models\Setting::get('receipt_checks.rider_wait_seconds', 30), 30, false)) : 0;

        // .234 (dinero-1): la misma foto no se guarda dos veces en la misma orden (también con la revisión apagada): un
        // segundo toque de «Marcar entregado» no crea otra foto, ni otra lectura, ni otra copia en «Por aprobar». Se compara la
        // huella SHA-256 del archivo; los comprobantes viejos sin huella la calculan aquí. En otra orden sí se sube (regla 11)
        $fingerprints = app(\App\Services\Payments\ReceiptFingerprint::class);
        $seen = $order->paymentReceipts()->get()->map(fn ($r) => $fingerprints->ensure($r)->file_sha256)->filter()->flip()->all();
        $created = [];
        $repeated = 0;
        $wasMissing = $order->payment_receipt_missing;
        foreach ($files as $file) {
            $sha = hash_file('sha256', $file->getRealPath());
            if (isset($seen[$sha])) {
                $repeated++;
                continue;
            }
            $seen[$sha] = true;
            $path = $file->store('payment_receipts', 'public');
            $originalName = $file->getClientOriginalName();

            // Efectivo sin validar (paso 1, revisión): el comprobante y su revisión («Revisando») nacen juntos, en una transacción.
            // Un comprobante sin revisión no exige «falta el comprobante de…» (ReceiptChecker::deliveryBlockMessage): un
            // «Entregado» que cayera justo en medio se lo saltaba
            $receipt = DB::transaction(function () use ($order, $path, $originalName, $sha, $riderWait) {
                $receipt = $order->paymentReceipts()->create([
                    'path' => $path,
                    'original_name' => $originalName
                ]);
                $receipt->forceFill(['file_sha256' => $sha])->saveQuietly();
                // Fran (2026-10-03): la IA lee el comprobante y lo compara con el pago, en segundo plano
                if ($riderWait === 0) {
                    \App\Jobs\AnalyzePaymentReceipt::forReceipt($receipt);
                } else {
                    // el repartidor: la lectura en el momento va abajo (readNow vuelve a usar esta misma revisión)
                    \App\Models\ReceiptCheck::updateOrCreate(['payment_receipt_id' => $receipt->id],
                        ['order_id' => $receipt->order_id, 'status' => \App\Models\ReceiptCheck::PENDING, 'error' => null]);
                }

                return $receipt;
            });
            $created[] = $receipt;

            // Backward compatibility (store the latest one)
            $order->payment_receipt = $path;
            $order->save();
        }
        // Efectivo sin validar (paso 1, revisión): en un pedido solo en efectivo, volver a subir la misma foto (desde la galería, o
        // la app del repartidor que reintenta) no cuenta como la foto nueva si es de antes del último cambio de pagos. Antes
        // respondía «ya estaba» (200) y «Entregado» seguía en 422 sin que la agencia entendiera por qué
        if ($created === [] && $repeated > 0 && \App\Services\Payments\ReceiptChecker::cashOnly($order)
            && !\App\Services\Payments\ReceiptChecker::hasFreshReceipt($order)) {
            return response()->json(['status' => false, 'cash_receipt_missing' => true,
                'message' => 'Esa foto ya estaba en este pedido y es de antes del último cambio de pagos: toma una foto nueva del cobro.'], 422);
        }
        // Dueño, 28/12/2026: con el comprobante, la encomienda pagada completa queda «Ya pagó». Con el candado de «Guardar Pagos», para no
        // cruzarse con unos pagos que se guardan en el mismo segundo; si no se libera, se revisa igual
        $paidText = '';
        if ($created !== [] || $order->courier_shipment) { // también si la foto ya estaba y la marca no
            $lock = $order->courier_shipment ? Cache::lock("order-status:{$order->id}", 60) : null;
            try {
                $lock?->block(20);
            } catch (LockTimeoutException $e) {
                $lock = null;
            }
            try {
                $paidText = $this->syncPrepaidWithReceipts($order, $wasMissing);
            } catch (\Throwable $e) {
                report($e); // la foto ya está guardada
            } finally {
                $lock?->release();
            }
        }
        // El repartidor: la lectura en el momento, después de guardar la orden (lo que no alcanza sigue en la cola de siempre)
        foreach ($created as $receipt) {
            $left = $riderWait - (int) ceil(microtime(true) - $started);
            $left > 0 ? \App\Jobs\AnalyzePaymentReceipt::readNow($receipt, $left) : ($riderWait > 0 ? \App\Jobs\AnalyzePaymentReceipt::forReceipt($receipt) : null);
        }

        // URL para el preview inmediato en frontend (de la última)
    $url = url("api/orders/{$order->id}/payment-receipt");

    $freshOrder = $this->hideAgentFromAgency($order->fresh(['paymentReceipts.check', 'status', 'client', 'agent', 'agency', 'payments', 'shop']));
        \App\Services\Payments\PayerPhone::reveal($freshOrder, Auth::user());
    $orderArray = $freshOrder->toArray();
    $orderArray['receipts_gallery'] = $freshOrder->paymentReceipts->toArray();

    $message = match (true) {
        $repeated === 0 => 'Comprobante(s) subido(s) exitosamente',
        $created === [] => 'Ese comprobante ya estaba en esta orden: no se subió otra vez.',
        default => 'Se ' . (count($created) === 1 ? 'subió 1 comprobante' : 'subieron ' . count($created) . ' comprobantes') . '; '
            . ($repeated === 1 ? '1 ya estaba en esta orden y no se subió otra vez.' : "{$repeated} ya estaban en esta orden y no se subieron otra vez."),
    };

    return response()->json([
        'status' => true,
        'message' => $paidText === '' ? $message : rtrim($message, '.') . '.' . $paidText,
        'repeated' => $repeated,
        'payment_receipt_url' => $url,
        'order' => $orderArray
    ]);
    }

    /**
     * Efectivo sin validar (paso 1, dueño 17/12/2026): borrar un comprobante toma el mismo candado que «Cambiar estado» y
     * «Guardar Pagos» (`order-status:{id}`). Así no se borra la foto en el mismo segundo en que se marca «Entregado» (quedaba
     * entregado sin foto); si el pedido se está guardando, espera hasta 20 segundos. (revisión) Quien no lo puede borrar (pedido
     * entregado, o un «No cuadra» que solo borra el Admin) recibe el «no» antes de tomar el candado; dentro se vuelve a mirar.
     */
    public function deletePaymentReceipt(Order $order, $receiptId)
    {
        if ($denied = $this->receiptDeleteDenied($order, $receiptId)) {
            return $denied;
        }
        $lock = Cache::lock("order-status:{$order->id}", 60);
        try {
            $lock->block(20);
        } catch (LockTimeoutException $e) {
            return response()->json(['status' => false, 'message' => 'La orden se está actualizando. Intenta de nuevo en unos segundos.'], 409);
        }
        try {
            return $this->removePaymentReceipt($order->refresh(), $receiptId); // lo que quedó si esperó al candado
        } finally {
            $lock->release();
        }
    }

    /** Efectivo sin validar (paso 1, revisión): por qué no se puede borrar este comprobante (null si se puede). */
    private function receiptDeleteDenied(Order $order, $receiptId): ?\Illuminate\Http\JsonResponse
    {
        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        $order->load(['status']);
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        $receipt = $order->paymentReceipts()->where('id', $receiptId)->first();
        if (!$receipt) {
            return response()->json(['status' => false, 'message' => 'Recibo no encontrado'], 404);
        }
        if (\App\Services\Payments\UndeliveredRefunds::locksPayments(Auth::user(), $order)) {
            return response()->json(['status' => false, 'message' => \App\Services\Payments\UndeliveredRefunds::PAYMENTS_MESSAGE], 403);
        }

        // .234 (datos-3, dueño 14/12/2026): un «No cuadra» o una copia de otro pago solo lo borra el Admin (los demás ven un
        // candado en la pantalla). El repetido dentro de la misma orden sí lo borra quien ve la orden
        $check = $receipt->check;
        if ($check && \App\Services\Payments\ReceiptChecker::adminOnlyDelete($check) && Auth::user()?->role?->description !== 'Admin') {
            // Efectivo sin validar (paso 1, revisión): en un pedido solo en efectivo no se aprueba nada (regla 106), así que no
            // se le dice que pida aprobarlo: lo que le hace falta para entregar es una foto nueva del cobro
            return response()->json(['status' => false, 'message' => \App\Services\Payments\ReceiptChecker::cashOnly($order)
                ? 'Este comprobante no cuadra o es copia de otro pago: solo el Admin lo puede borrar. En un pedido solo en efectivo no hace falta aprobarlo: para entregar basta una foto nueva del cobro.'
                : 'Este comprobante no cuadra o es copia de otro pago: solo el Admin lo puede borrar. Si el pago está bien, pide que lo aprueben.'], 403);
        }

        return null;
    }

    private function removePaymentReceipt(Order $order, $receiptId)
    {
        if ($denied = $this->receiptDeleteDenied($order, $receiptId)) {
            return $denied; // otra vez, dentro del candado: con lo que quedó si esperó
        }
        $receipt = $order->paymentReceipts()->where('id', $receiptId)->first();
        $check = $receipt->check;
        // …y cada borrado deja rastro en el historial del pedido: quién, cuándo y qué había dicho la IA (antes se perdía con él)
        $d = $check?->extracted ?? [];
        \App\Models\OrderActivityLog::create([
            'order_id' => $order->id,
            'user_id' => Auth::id(),
            'action' => 'receipt_deleted',
            'description' => 'Borró el comprobante «' . ($receipt->original_name ?: 'sin nombre') . '» (subido el '
                . $receipt->created_at?->setTimezone(config('app.timezone'))->format('d/m/Y H:i') . '). ' . \App\Services\Payments\ReceiptChecker::verdictText($check),
            'properties' => [
                'receipt' => ['id' => $receipt->id, 'original_name' => $receipt->original_name, 'path' => $receipt->path,
                    'file_sha256' => $receipt->file_sha256, 'uploaded_at' => $receipt->created_at?->toDateTimeString()],
                'check' => $check ? [
                    'status' => $check->status, 'kind' => $check->kind, 'issues' => $check->issues, 'amount' => $check->amount, 'currency' => $check->currency,
                    'date' => $d['fecha'] ?? null, 'bank_from' => $d['banco_origen'] ?? null, 'bank_to' => $d['banco_destino'] ?? null,
                    'reference' => $check->reference, 'duplicate_reason' => $check->duplicate_reason, 'duplicate_of_check_id' => $check->duplicate_of_check_id,
                    'reviewed_by' => $check->reviewed_by, 'reviewed_at' => $check->reviewed_at?->toDateTimeString(), 'review_note' => $check->review_note,
                    'model' => $check->model,
                ] : null,
            ],
        ]);

        // Las otras órdenes que este comprobante dejó marcadas como duplicado se vuelven a revisar al borrarlo; si no, la
        // marca queda pegada (2026-10-16: #8333 y otras 5 entregadas seguían en "No cuadra" por una copia ya borrada)
        $markedOrders = $receipt->check
            ? \App\Models\ReceiptCheck::where('duplicate_of_check_id', $receipt->check->id)->where('order_id', '!=', $order->id)->pluck('order_id')->unique()
            : collect();

        // Eliminar del storage
        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($receipt->path)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($receipt->path);
        }

        // Eliminar de BD
        $wasMissing = $order->payment_receipt_missing;
        $receipt->delete();
        $order->unsetRelation('paymentReceipts');

        // Actualizar el campo payment_receipt si era el que se borró y quedan más. .242 (tienda-4): nunca con una foto que
        // el cliente mandó al reenviar el formulario (no abre el candado de «Entregado»: la agencia sube la suya del cobro)
        $remaining = $order->paymentReceipts()->whereNotIn('id', \App\Services\Storefront\StorefrontOrders::resentReceiptIds($order))->latest()->first();
        if ($remaining) {
            $order->payment_receipt = $remaining->path;
        } else {
            $order->payment_receipt = null;
        }
        $order->save();
        // Sin ese comprobante cambia lo que suman los demás y lo recibido (documento de Fran, §9 y §10)
        app(\App\Services\Payments\ReceiptChecker::class)->evaluateOrder($order);
        foreach (Order::whereIn('id', $markedOrders)->get() as $other) {
            app(\App\Services\Payments\ReceiptChecker::class)->evaluateOrder($other);
        }

        $paidText = $this->syncPrepaidWithReceipts($order, $wasMissing);

        $freshOrder = $this->hideAgentFromAgency($order->fresh(['paymentReceipts.check', 'status', 'client', 'agent', 'agency', 'payments', 'shop']));
        \App\Services\Payments\PayerPhone::reveal($freshOrder, Auth::user());
        $orderArray = $freshOrder->toArray();
        $orderArray['receipts_gallery'] = $freshOrder->paymentReceipts->toArray();

        return response()->json([
            'status' => true,
            'message' => 'Comprobante eliminado exitosamente' . ($paidText === '' ? '' : '.' . $paidText),
            'order' => $orderArray
        ]);
    }

    // 🔒 Los tres endpoints de comprobantes solo responden con un enlace firmado vigente
    // (Order::payment_receipt_url / change_receipt_url, PaymentReceipt::url). "download" puede añadirse aparte.
    private function abortUnlessValidReceiptSignature(Request $request): void
    {
        if (!$request->hasValidSignatureWhileIgnoring(['download'])) {
            abort(403, 'Enlace no válido o vencido. Vuelve a abrir la orden.');
        }
    }

    public function getPaymentReceipt(Request $request, Order $order)
    {
        $this->abortUnlessValidReceiptSignature($request);

        if (!$order->payment_receipt) {
            abort(404, 'No hay comprobante');
        }

        // Asegurarse de la ruta correcta en storage/app/public
        $path = storage_path('app/public/' . $order->payment_receipt);

        if (!file_exists($path)) {
            abort(404, 'Archivo no encontrado');
        }

        if ($request->has('download')) {
            $filename = "Pago_Orden_{$order->name}." . pathinfo($path, PATHINFO_EXTENSION);
            return response()->download($path, $filename);
        }

        return response()->file($path);
    }

    public function getReceipt(Request $request, PaymentReceipt $receipt)
    {
        $this->abortUnlessValidReceiptSignature($request);

        $path = storage_path('app/public/' . $receipt->path);

        if (!file_exists($path)) {
            abort(404, 'Archivo no encontrado');
        }
        
        if ($request->has('download')) {
             $filename = "Recibo_" . $receipt->id . "." . pathinfo($path, PATHINFO_EXTENSION);
             return response()->download($path, $filename);
        }

        return response()->file($path);
    }

    public function uploadChangeReceipt(Request $request, Order $order)
    {
        // 🔒 LOCK: No editar si está Entregado (excepto supervisión).
        // 🔥 Tarea 9: los vueltos se pagan DESPUÉS de entregar, así que el Gerente también debe poder
        // subir el comprobante (antes solo el Admin podía cerrar un vuelto). Fran (2026-09-30): y la líder,
        // que paga los vueltos de su grupo.
        $order->load(['status']);
        $me = \Illuminate\Support\Facades\Auth::user();
        $ledGroup = $order->agent_id ? $me->ledGroup() : null;
        $leadsSeller = $ledGroup && $ledGroup->openMembers()->where('user_id', $order->agent_id)->exists();
        if ($order->status && $order->status->description === 'Entregado' && !$leadsSeller && !in_array($me->role?->description, ['Admin', 'Gerente', 'Master'], true)) {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        $request->validate([
            'change_receipt' => 'required|image|max:10240', // 10MB
        ]);

        if ($request->hasFile('change_receipt')) {
            // Eliminar anterior si existe
            $extra = $order->changeExtra()->firstOrCreate(['order_id' => $order->id]);
            
            // Eliminar anterior si existe
            if ($extra->change_receipt) {
                if (Storage::disk('public')->exists($extra->change_receipt)) {
                    Storage::disk('public')->delete($extra->change_receipt);
                }
            }

            $path = $request->file('change_receipt')->store('change_receipts', 'public');
            
            $extra->change_receipt = $path;
            $extra->save();

            // Log activity
            \App\Models\OrderActivityLog::create([
                'order_id' => $order->id,
                'user_id' => auth()->id(),
                'action' => 'updated',
                'description' => "Subió el comprobante del vuelto (pago móvil).",
            ]);

            // Add update note
            \App\Models\OrderUpdate::create([
                'order_id' => $order->id,
                'user_id' => auth()->id(),
                'message' => "✅ Comprobante de vuelto subido por administración."
            ]);

            // Notify Agent (Seller)
            if ($order->agent) {
                $order->agent->notify(new \App\Notifications\ChangeReceiptUploaded($order));
            }

            // URL para el preview inmediato
            $url = url("api/orders/{$order->id}/change-receipt");

            return response()->json([
                'status' => true,
                'message' => 'Comprobante de vuelto subido exitosamente',
                'change_receipt_url' => $url,
                // .265: la agencia no recibe la ficha de la vendedora (se cargó arriba para avisarle)
                'order' => $this->hideAgentFromAgency($order)
            ]);
        }

        return response()->json(['status' => false, 'message' => 'No se recibió ninguna imagen'], 400);
    }

    public function getChangeReceipt(Request $request, Order $order)
    {
        $this->abortUnlessValidReceiptSignature($request);

        if (!$order->change_receipt) {
            abort(404, 'No hay comprobante de vuelto');
        }

        $path = storage_path('app/public/' . $order->change_receipt);

        if (!file_exists($path)) {
            abort(404, 'Archivo no encontrado');
        }

        if ($request->has('download')) {
            $filename = "Vuelto_Orden_{$order->name}." . pathinfo($path, PATHINFO_EXTENSION);
            return response()->download($path, $filename);
        }

        return response()->file($path);
    }

    public function setReminder(Request $request, Order $order)
    {
        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        $request->validate([
            'reminder_at' => 'required|date',
        ]);

        $order->reminder_at = $request->reminder_at;
        $order->save();

        return response()->json([
            'status' => true,
            'message' => 'Recordatorio guardado',
            'order' => \App\Services\Payments\UndeliveredRefunds::hideFrom(Auth::user(), $order),
        ]);
    }

    public function updateChange(Request $request, Order $order)
    {
        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        $order->load(['status']);
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }

        try {
            $userRole = Auth::user()->role?->description;
            if (!in_array($userRole, ['Gerente', 'Admin', 'Vendedor'])) {
                return response()->json(['status' => false, 'message' => 'No tiene permisos para editar el vuelto'], 403);
            }

            \DB::enableQueryLog();

            $input = $request->all();
            
            // Si el campo viene como string (desde FormData), intentamos decodificarlo
            if (isset($input['change_payment_details']) && is_string($input['change_payment_details'])) {
                $decoded = json_decode($input['change_payment_details'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $input['change_payment_details'] = $decoded;
                }
            }

            $numericFields = ['cash_received', 'change_amount', 'change_amount_company', 'change_amount_agency', 'change_rate'];
            foreach ($numericFields as $field) {
                if (isset($input[$field]) && $input[$field] === "") {
                    $input[$field] = 0;
                }
            }

            $validated = \Validator::make($input, [
                'cash_received' => 'nullable|numeric',
                'change_amount' => 'nullable|numeric',
                'change_covered_by' => 'nullable|in:agency,company,partial',
                'change_amount_company' => 'nullable|numeric',
                'change_amount_agency' => 'nullable|numeric',
                'change_method_company' => 'nullable|string',
                'change_method_agency' => 'nullable|string',
                'change_rate' => 'nullable|numeric',
                'change_payment_details' => 'nullable',
            ])->validate();

            // Validación extra si es parcial
            if ($request->change_covered_by === 'partial') {
                $total = (float) ($request->change_amount_company ?? 0) + (float) ($request->change_amount_agency ?? 0);
                if (abs($total - (float) $request->change_amount) > 0.01) {
                    return response()->json([
                        'status' => false, 
                        'message' => 'La suma de los montos (Empresa + Agencia) debe ser igual al total del vuelto'
                    ], 422);
                }
            }

            // Fran (2026-10-03): con pago solo digital la agencia no da vuelto; si el cliente pagó de más, lo devuelve la empresa
            if (in_array($request->change_covered_by, ['agency', 'partial'], true)
                && ChangeRules::paymentKind($order->payments()->get(['method', 'amount'])) === 'digital') {
                return response()->json([
                    'status' => false,
                    'message' => 'El cliente pagó todo digital (pago móvil, transferencia…): la agencia no da vuelto. Si pagó de más, lo devuelve la empresa.',
                ], 422);
            }

            $order->fill($validated);

            // Montos de la agencia y la empresa de acuerdo con el vuelto y los pagos
            ChangeRules::normalize($order);

            $order->save();

            // Save extra details (workaround for ALTER privileges)
            $extra = $order->changeExtra()->firstOrCreate(['order_id' => $order->id]);
            $details = $input['change_payment_details'] ?? null;
            if (is_string($details)) {
                $details = json_decode($details, true);
            }
            
            \Log::info("Saving extra details for Order {$order->id}", ['details_input' => $details]);

            $extra->change_payment_details = $details;
            $extra->save();

            $refreshedOrder = $this->hideAgentFromAgency($order->fresh(['status', 'agency', 'deliverer', 'agent', 'client', 'changeExtra']));
            
            \Log::info("Queries executed:", \DB::getQueryLog());
            
            \Log::info("Refreshed Order Data:", [
                'change_payment_details_attr' => $refreshedOrder->change_payment_details,
                'changeExtra_relation' => $refreshedOrder->changeExtra
            ]);

            $approval = ChangeRules::approvalState($refreshedOrder);

            return response()->json([
                'status' => true,
                'message' => $approval['pending']
                    ? 'Vuelto guardado. Como el cliente pagó en efectivo y digital, administración tiene que validar el vuelto de la agencia antes de que la orden siga.'
                    : 'Vuelto actualizado correctamente',
                'order' => $refreshedOrder,
                'change_approval' => $approval,
            ]);
        } catch (\Exception $e) {
            \Log::error("UpdateChange Error: " . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Vueltos por pagar. Fran (2026-09-30): cada líder paga los vueltos de los clientes de su grupo y
     * administración le transfiere el total. La Líder ve solo los de su grupo; Admin y Gerente ven todos,
     * con el grupo y la líder de cada uno para saber cuánto transferirle a cada una.
     */
    public function getPendingVueltos(Request $request)
    {
        $user = Auth::user();
        $isSupervisor = in_array($user->role?->description, ['Admin', 'Gerente', 'Master'], true);
        $group = $isSupervisor ? null : $user->ledGroup();
        if (!$isSupervisor && !$group) {
            return response()->json(['status' => false, 'message' => 'Solo administración o la líder de un grupo ven los vueltos.'], 403);
        }

        // La misma cola que cuenta el calendario del dueño (ApprovalQueues)
        $orders = app(\App\Services\Payments\ApprovalQueues::class)->vueltosToPay($group)
            ->with(['client', 'agent', 'agency', 'changeExtra'])
            ->orderBy('updated_at', 'desc')
            ->get();

        // Grupo y líder de la vendedora de cada orden (su grupo de hoy)
        $memberships = \App\Models\SalesGroupMember::open()
            ->whereIn('user_id', $orders->pluck('agent_id')->filter()->unique())
            ->whereHas('group', fn ($q) => $q->where('is_active', true))
            ->with('group:id,name')
            ->get()
            ->keyBy('user_id');
        $leaders = \App\Models\SalesGroupMember::open()
            ->where('role', \App\Models\SalesGroupMember::ROLE_LEADER)
            ->whereIn('sales_group_id', $memberships->pluck('sales_group_id')->unique())
            ->with('user:id,names,surnames')
            ->get()
            ->keyBy('sales_group_id');
        foreach ($orders as $order) {
            $m = $memberships->get($order->agent_id);
            $leader = $m ? $leaders->get($m->sales_group_id)?->user : null;
            $order->setAttribute('vuelto_group', $m ? [
                'id' => $m->group->id,
                'name' => $m->group->name,
                'leader_id' => $leader?->id,
                'leader' => $leader ? trim($leader->names . ' ' . $leader->surnames) : null,
            ] : null);
        }

        return response()->json([
            'status' => true,
            'scope' => $group ? 'group' : 'all',
            'group' => $group ? ['id' => $group->id, 'name' => $group->name] : null,
            'orders' => $orders,
        ]);
    }
    /** .149: lo que muestra "Cambiar ciudad o agencia" (las ciudades que reparten y sus agencias con stock y cupo). */
    public function logisticsOptions(Order $order)
    {
        return response()->json(['status' => true] + app(OrderRelocation::class)->options($order->loadMissing('status', 'client'), Auth::user()));
    }

    /**
     * .149 "Cambiar ciudad o agencia" (dueño, 2026-11-16): la agencia siempre de la ciudad elegida, o la elige el sistema;
     * la líder de vendedoras igual que el dueño. Antes aceptaba cualquier agencia y dejaba la vieja al cambiar solo la ciudad.
     */
    public function updateLogistics(Request $request, Order $order)
    {
        $data = $request->validate([
            'city_id' => 'required|integer',
            'agency_id' => 'nullable|integer',
            'force' => 'nullable|boolean',
            'force_stock' => 'nullable|boolean', // el Admin lo pasa aunque la agencia no lo tenga
            'send' => 'nullable|boolean', // enseguida pasa a "Asignar a agencia" (el tablero)
        ]);
        $order->loadMissing('status', 'client');
        $status = $order->status?->description;
        if ($stop = OrderRelocation::stop(OrderRelocation::who(Auth::user(), $order), $status, !$order->agency_id)) {
            return response()->json(['status' => false, 'message' => $stop], 403);
        }
        // Si la agencia lo recibe (o sale de Sin Stock hacia ella), lo mismo que pide "Asignar a agencia"
        if (in_array($status, [...OrderRelocation::AT_AGENCY, OrderStatus::SIN_STOCK], true)) {
            if ($missing = $this->missingSizeMessage($order)) {
                return response()->json(['status' => false, 'message' => $missing], 422);
            }
            if ($pending = ChangeRules::pendingMessage($order)) {
                return response()->json(['status' => false, 'message' => $pending, 'change_approval_pending' => true], 422);
            }
        }

        try {
            [$order, $message] = app(OrderRelocation::class)->move($order, Auth::user(), (int) $data['city_id'],
                isset($data['agency_id']) ? (int) $data['agency_id'] : null, (bool) ($data['force'] ?? false),
                (bool) ($data['force_stock'] ?? false), (bool) ($data['send'] ?? false));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $errors = $e->errors();

            return response()->json(['status' => false, 'message' => collect($errors)->flatten()->first(), 'full' => isset($errors['full']),
                'no_stock' => isset($errors['stock'])], 422);
        }

        $fresh = $this->hideAgentFromAgency($order->fresh(['status', 'agency', 'warehouse', 'deliverer', 'city', 'agent', 'client']));
        $orderArray = $fresh->toArray();
        $orderArray['stock_elsewhere'] = ($orderArray['status']['description'] ?? null) === OrderStatus::SIN_STOCK
            ? $order->getStockAvailabilityElsewhere() : [];

        // .222 (pedidos-6): saliendo de "Sin Stock" se puede repartir a otra vendedora (o quedar sin ninguna); can_view dice
        // si quien lo movió todavía lo puede abrir (la líder, si quedó en su grupo), para que el panel lo saque de su tablero
        return response()->json(['status' => true, 'message' => $message, 'order' => $orderArray,
            'can_view' => $this->userCanAccessOrder($fresh, Auth::user())]);
    }
    public function autoAssignAllLogistics(Request $request)
    {
        $userRole = Auth::user()->role?->description;
        if (!in_array($userRole, ['Gerente', 'Admin'])) {
            return response()->json(['status' => false, 'message' => 'No autorizado'], 403);
        }

        // 1. Buscar las órdenes sin agencia que siguen en curso: las entregadas, canceladas o
        //    rechazadas no se tocan (antes se les ponía agencia a todas, incluso a las viejas)
        $closedIds = Status::whereIn('description', [OrderStatus::ENTREGADO, OrderStatus::CANCELADO, OrderStatus::RECHAZADO])->pluck('id');
        $orders = Order::whereNull('agency_id')->whereNotIn('status_id', $closedIds)->with('client')->get();
        $assignedCount = 0;

        // 2. Mapeo de ciudades/provincias y sus agencias asignadas
        // Usando tabla cities que ahora contiene provincias
        $cities = \App\Models\City::whereNotNull('agency_id')->get()->keyBy('id');

        foreach ($orders as $order) {
            /** @var \App\Models\Order $order */
            // Intentar obtener city_id de la orden, o desde el cliente
            $cityId = $order->city_id;
            
            // Si no tiene city_id, intentar asignar desde el cliente usando province/city
            if (!$cityId && $order->client) {
                // Ahora client->city contiene la provincia
                $locationName = $order->client->city ?? $order->client->province;
                if ($locationName) {
                    $cityMatch = \App\Models\City::where('name', 'LIKE', trim($locationName))->first();
                    if ($cityMatch) {
                        $order->city_id = $cityMatch->id;
                        $cityId = $cityMatch->id;
                    }
                }
            }
            
            // El que ya mueve el centro logístico lo lleva un repartidor propio: no se le pone agencia (como al pasar a «En ruta»)
            if ($cityId && isset($cities[$cityId]) && !app(\App\Services\Logistics\LogisticsOrders::class)->active($order)) {
                // Asignar el agency_id configurado en la ciudad/provincia
                $order->agency_id = $cities[$cityId]->agency_id;
                $order->save();
                $assignedCount++;
            }
        }

        return response()->json([
            'status' => true,
            'message' => "Se han auto-asignado {$assignedCount} órdenes exitosamente.",
            'total_pending' => Order::whereNull('agency_id')->whereNotIn('status_id', $closedIds)->count()
        ]);
    }
    public function getActivityLogs(Order $order)
    {
        // Solo Admin o Gerente pueden ver el historial completo de auditoría
        $userRole = auth()->user()->role?->description;
        if (!in_array($userRole, ['Admin', 'Gerente'])) {
            return response()->json([
                'status' => false,
                'message' => 'No tienes permiso para ver esta sección.'
            ], 403);
        }

        return response()->json([
            'status' => true,
            'data' => app(\App\Services\Orders\OrderHistory::class)->activityLogs($order)
        ]);
    }
    public function toggleChangeNotification(Order $order)
    {
        $user = Auth::user();
        // Allow Agent (Seller) or Admin/Gerente
        if ($user->id !== $order->agent_id && !in_array($user->role?->description, ['Admin', 'Gerente'])) {
            return response()->json(['status' => false, 'message' => 'No autorizado'], 403);
        }

        $extra = $order->changeExtra()->firstOrCreate(['order_id' => $order->id]);
        $details = $extra->change_payment_details ?? [];
        
        $currentState = $details['client_notified'] ?? false;
        $details['client_notified'] = !$currentState;
        
        $extra->change_payment_details = $details;
        $extra->save();

        return response()->json([
            'status' => true, 
            'message' => 'Estado de notificación actualizado',
            'client_notified' => $details['client_notified']
        ]);
    }

    /**
     * Retorna conteo de órdenes del día para el dashboard Lite (Vendedores)
     */
    public function liteCounts(Request $request)
    {
        try {
            $user = Auth::user();
            $query = Order::query();

            // 1. Filtro Usuario
            if ($user && $user->role && $user->role->description === 'Vendedor') {
                $query->whereIn('orders.agent_id', $this->visibleAgentIds($user, $request));
                if ($request->filled('seller_id')) {
                    $query->where('orders.agent_id', $request->seller_id);
                }
            } else {
                $query->whereDate('orders.updated_at', now());
            }
            $this->applyKanbanWindow($query, $request, $user);

            // 3. Contar por cada status aplicando la lógica específica de cada uno (idéntica a index())
            $statuses = Status::all();
            $countsArray = [];
            // .197: todos los estados en una sola consulta (antes una por estado: 26 por cada vez que se refrescaba)
            $byStatus = (clone $query)->selectRaw('orders.status_id, COUNT(*) AS total')
                ->groupBy('orders.status_id')->pluck('total', 'status_id');

            foreach ($statuses as $status) {
                if ($status->description === 'Programado para otro dia') {
                    $countsArray[$status->description] = (clone $query)->where('orders.status_id', $status->id)
                        ->whereDate('scheduled_for', '>', now()->toDateString())
                        ->whereDate('updated_at', now()->toDateString())
                        ->count();
                    continue;
                }

                $countsArray[$status->description] = (int) ($byStatus[$status->id] ?? 0);
            }

            // 🔥 COUNT EXTRA: Con Comprobante
            // Debemos contar cuántas órdenes (del usuario o del día) tienen comprobante, sin importar el status.
            $receiptQuery = Order::query();
            if ($user && $user->role && $user->role->description === 'Vendedor') {
                $receiptQuery->whereIn('orders.agent_id', $this->visibleAgentIds($user, $request));
                if ($request->filled('seller_id')) {
                    $receiptQuery->where('orders.agent_id', $request->seller_id);
                }
            } else {
                 $receiptQuery->whereDate('orders.updated_at', now());
            }
            $this->applyKanbanWindow($receiptQuery, $request, $user);

            // 🔥 COUNT EXTRA: Con Comprobante DE VUELTO
            $receiptCount = $receiptQuery->whereHas('changeExtra', function($q) {
                 $q->whereNotNull('change_receipt')->where('change_receipt', '!=', '');
            })->count();
            
            $countsArray['Con Comprobante'] = $receiptCount;

            return response()->json([
                'status' => true,
                'counts' => $countsArray
            ]);
        } catch (\Exception $e) {
            \Log::error("Error in liteCounts: " . $e->getMessage());
            return response()->json(['status' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Crea la orden de CAMBIO de una orden entregada (Fran §8; secciones/pedidos-y-reparto › regla 66).
     * - is_exchange = true, el nombre termina en "(CAMBIO)" y el total es 0 (el cliente no paga).
     * - Misma vendedora; la agencia es la de la orden original o, si no tenía, la de su ciudad.
     * - Es una sola carrera, de tipo cambio (AgencyTrips). Una por orden.
     * .249 (inventario-3 y negocio-6; dueño, 14/12/2026):
     * - Pide el motivo (reason: App\Constants\ReturnReasons; con «Otro», reason_note) y qué productos se cambian (lines: de
     *   cada línea de la orden, la talla que devuelve el cliente y la que se lleva, y cuántas). Sin lines, todas con su talla.
     *   Por talla, cada producto elegido tiene que cambiar de talla (los demás se desmarcan). Ni líneas en 0 ni más piezas de
     *   las que compró el cliente, aunque la misma línea venga dos veces.
     * - Revisa el stock como cualquier pedido (secciones/inventario › regla 92): el almacén de su agencia tiene que tener, por
     *   sí solo, lo que se lleva el cliente (lo que está en revisión no cuenta). Si no alcanza, no nace y lo dice con lo que
     *   hay en revisión (422, stock_problem). El Admin la puede crear igual (force): aparta igual y queda en negativo.
     * - Cada línea guarda variant_id = la talla que se lleva y returned_variant_id = la que devuelve. Si la talla cambia, el
     *   nombre dice la nueva (nameWithVariant, como al cambiar la talla en la orden). Al entregarse, la pieza retirada entra
     *   con la talla que devolvió (OrderStock::intakeDefective): por talla vuelve a la venta; si no, queda en revisión.
     * Las devoluciones ya no crean orden: son un reembolso (OrderRefundController).
     */
    public function createReturn(Request $request, Order $order)
    {
        $user = Auth::user();
        $type = $request->get('type', 'cambio');

        if ($type !== 'cambio') {
            return response()->json([
                'status' => false,
                'message' => 'Las devoluciones ahora se registran como reembolso desde la orden: el producto se queda con el cliente y no sale ninguna agencia.',
            ], 422);
        }

        // Only Admin, Gerente, or Vendedor can create returns/exchanges
        if (!in_array($user->role?->description, ['Admin', 'Gerente', 'Vendedor'])) {
            return response()->json(['status' => false, 'message' => 'No autorizado'], 403);
        }

        // Don't allow creating from a return/exchange
        if ($order->is_return || $order->is_exchange) {
            return response()->json(['status' => false, 'message' => 'No se puede crear una devolución/cambio de otra devolución/cambio'], 422);
        }

        // Only allow returns for delivered orders
        if ($order->status?->description !== 'Entregado') {
            return response()->json(['status' => false, 'message' => 'Solo se pueden crear devoluciones de órdenes entregadas'], 422);
        }

        // Find status "Asignar a agencia"
        $assignedStatus = Status::where('description', 'Asignar a agencia')->first();
        if (!$assignedStatus) {
            return response()->json(['status' => false, 'message' => 'Status "Asignar a agencia" no encontrado'], 500);
        }

        // La agencia que entregó la orden; si no tenía, la de su ciudad
        $agencyId = $order->agency_id;
        if (!$agencyId && $order->city_id) {
            $agencyId = City::find($order->city_id)?->agency_id;
        }

        // IDs numéricos propios (desde 9.000.000.000, para no chocar con Shopify): uno por orden original
        $returnOrderId = 9000000000 + $order->id;
        $returnOrderNumber = 9000000000 + $order->id;
        if (Order::where('order_id', $returnOrderId)->exists()) {
            return response()->json(['status' => false, 'message' => 'Esta orden ya tiene un cambio creado.'], 422);
        }

        // .249: el motivo y qué se cambia
        $data = $request->validate([
            'reason' => 'required|in:' . implode(',', array_keys(\App\Constants\ReturnReasons::LABELS)),
            'reason_note' => 'nullable|required_if:reason,' . \App\Constants\ReturnReasons::OTHER . '|string|max:300',
            'lines' => 'nullable|array',
            'lines.*.order_product_id' => 'required|integer',
            'lines.*.returned_variant_id' => 'nullable|integer',
            'lines.*.variant_id' => 'nullable|integer',
            'lines.*.quantity' => 'nullable|integer|min:1',
            'force' => 'nullable|boolean',
        ], [
            'reason.required' => 'Elige por qué cambia el cliente.',
            'reason.in' => 'Elige por qué cambia el cliente.',
            'reason_note.required_if' => 'Escribe el motivo del cambio.',
            'reason_note.max' => 'El motivo es muy largo: usa hasta 300 letras.',
        ]);
        $reason = $data['reason'];
        $note = $reason === \App\Constants\ReturnReasons::OTHER ? trim((string) ($data['reason_note'] ?? '')) : null;
        if ($reason === \App\Constants\ReturnReasons::OTHER && $note === '') {
            return response()->json(['status' => false, 'message' => 'Escribe el motivo del cambio.', 'errors' => ['reason_note' => ['Escribe el motivo del cambio.']]], 422);
        }

        $planned = $this->exchangeLines($order, $data['lines'] ?? null, $reason);
        if (is_string($planned)) {
            return response()->json(['status' => false, 'message' => $planned, 'errors' => ['lines' => [$planned]]], 422);
        }

        // Revisa el stock como cualquier pedido (regla 92): el almacén de su agencia, por sí solo
        $warehouseId = $agencyId ? Warehouse::where('user_id', $agencyId)->value('id') : null;
        $warehouseId ??= $order->warehouse_id ?: Warehouse::where('is_main', true)->value('id');
        $forced = false;
        if ($warehouseId) {
            $check = app(\App\Services\Inventory\StockCheck::class)->inWarehouses($order, [(int) $warehouseId],
                collect($planned)->map(fn (array $l, int $i) => ['id' => $i + 1, 'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'],
                    'quantity' => $l['quantity']]))[(int) $warehouseId];
            if (!$check['ok']) {
                $isAdmin = $user->role?->description === 'Admin';
                if (!($isAdmin && $request->boolean('force'))) {
                    return response()->json([
                        'status' => false,
                        'message' => $this->exchangeStockProblem((int) $warehouseId, $planned, $check),
                        'stock_problem' => true,
                        'can_force' => $isAdmin,
                    ], 422);
                }
                $forced = true;
            }
        }

        $suffix = ' (CAMBIO)';
        // Todo junto (la orden y sus líneas). Lo que hacía el observer al crearla (asignar y avisar a n8n) va después, ya con
        // sus productos: si algo falla, no queda una orden de cambio a medias
        $returnOrder = \App\Services\Orders\OrderIntake::deferring(fn () => \Illuminate\Support\Facades\DB::transaction(function () use (
            $order, $returnOrderId, $returnOrderNumber, $suffix, $assignedStatus, $agencyId, $reason, $note, $planned
        ) {
            $returnOrder = Order::create([
                'order_id' => $returnOrderId,
                'order_number' => $returnOrderNumber,
                'name' => $order->name . $suffix,
                'current_total_price' => 0, // Client doesn't pay
                'currency' => $order->currency,
                'processed_at' => now(),
                'client_id' => $order->client_id,
                'status_id' => $assignedStatus->id,
                'agent_id' => $order->agent_id,
                'city_id' => $order->city_id,
                'province_id' => $order->province_id,
                'agency_id' => $agencyId,
                'warehouse_id' => $agencyId ? Warehouse::where('user_id', $agencyId)->value('id') : null,
                'agency_locked' => (bool) $agencyId, // la del cambio no la cambia el reparto
                'shop_id' => $order->shop_id,
                'location' => $order->location, // Copy delivery address/location link
                'is_return' => false,
                'is_exchange' => true,
                'parent_order_id' => $order->id,
                'exchange_reason' => $reason,
                'exchange_reason_note' => $note,
            ]);

            // Los productos que se cambian, con la talla que se lleva (variant_id) y la que devuelve (returned_variant_id). Al
            // crearse cada línea, OrderStock aparta la pieza que se lleva del almacén de la agencia
            foreach ($planned as $l) {
                $op = $l['line'];
                $changed = $l['returned_variant_id'] !== $l['variant_id'];
                $oldTitle = $l['returned_title'];
                $newTitle = $l['new_title'];
                $name = $op->name;
                if ($changed && $oldTitle !== null && $newTitle !== null && str_ends_with((string) $name, " - {$oldTitle}")) {
                    $name = substr((string) $name, 0, -strlen(" - {$oldTitle}")) . " - {$newTitle}";
                }
                OrderProduct::create([
                    'order_id' => $returnOrder->id,
                    'product_id' => $op->product_id,
                    'title' => $op->title,
                    'name' => $name,
                    'showable_name' => $changed && $newTitle !== null
                        ? $this->nameWithVariant($op->showable_name ?: $op->title, $oldTitle, $newTitle)
                        : $op->showable_name,
                    'price' => 0, // No cost for return
                    'quantity' => $l['quantity'],
                    'variant_id' => $l['variant_id'],
                    'returned_variant_id' => $l['returned_variant_id'],
                    'size' => $l['variant_id'] ? $newTitle : $op->size,
                    'image' => $op->image,
                    'is_upsell' => false,
                ]);
            }

            return $returnOrder;
        }));

        // Lo que hacía el observer al crearla, ya con sus productos: asignar (trae la vendedora de la original) y avisar a n8n
        // su estado, igual que antes
        try {
            $before = (int) $returnOrder->status_id;
            app(\App\Services\Assignment\AssignOrderService::class)->assignOne($returnOrder);
            $returnOrder->refresh();
            if ((int) $returnOrder->status_id === $before) {
                app(\App\Services\WebhookService::class)->triggerOrderStatus($returnOrder);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // Log activity
        \App\Models\OrderActivityLog::create([
            'order_id' => $returnOrder->id,
            'user_id' => $user->id,
            'action' => 'order_created',
            'description' => "Orden de cambio creada desde orden {$order->number_label}. " . $this->exchangeReasonText($reason, $note, $planned),
            'properties' => [
                'parent_order_id' => $order->id,
                'created_by' => $user->names ?? $user->email,
                'reason' => $reason,
                'forced' => $forced,
            ]
        ]);
        if ($forced) {
            \App\Models\OrderActivityLog::create([
                'order_id' => $returnOrder->id,
                'user_id' => $user->id,
                'action' => 'stock_forced',
                'description' => 'Se creó sin stock suficiente: el Admin eligió «Crear igual» (queda en negativo para que se vea).',
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Orden de cambio creada exitosamente',
            'order' => $returnOrder->fresh(['client', 'status', 'products', 'agency']),
        ]);
    }

    /**
     * .249: las líneas del cambio. Sin $lines, todas las de la orden con su misma talla. Cada una: la línea original,
     * el producto, la talla que se lleva y la que devuelve (con sus nombres) y cuántas. Devuelve el texto del problema si algo
     * no cuadra.
     *
     * @return list<array{line: OrderProduct, product_id: int, variant_id: ?int, returned_variant_id: ?int, quantity: int, new_title: ?string, returned_title: ?string, product: string}>|string
     */
    private function exchangeLines(Order $order, ?array $lines, string $reason): array|string
    {
        $original = $order->products()->get()->keyBy('id');
        $requested = $lines === null
            ? $original->filter(fn (OrderProduct $op) => (int) $op->quantity > 0)->map(fn (OrderProduct $op) => ['order_product_id' => $op->id,
                'returned_variant_id' => $op->variant_id, 'variant_id' => $op->variant_id, 'quantity' => (int) $op->quantity])->values()->all()
            : $lines;
        $productIds = $original->pluck('product_id')->unique()->all();
        $variants = ProductVariant::whereIn('product_id', $productIds)->get()->keyBy('id');
        $withSizes = $variants->where('is_active', true)->pluck('product_id')->unique()->flip();
        $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

        $planned = [];
        $chosen = []; // por línea de la orden, cuántas piezas ya se eligieron (la misma línea puede venir dos veces: de 2 M, una a L y otra a XL)
        foreach ($requested as $r) {
            $op = $original->get((int) ($r['order_product_id'] ?? 0));
            if (!$op) {
                return 'Ese producto no es de esta orden.';
            }
            // Una línea en 0 se quitó de la orden: el cliente no se la llevó, no hay nada que cambiar
            $max = (int) $op->quantity;
            if ($max < 1) {
                return 'Ese producto se quitó de la orden (quedó en 0): desmárcalo.';
            }
            $qty = (int) ($r['quantity'] ?? $op->quantity);
            if ($qty < 1 || $qty > $max) {
                return "De ese producto la orden tiene {$max}: elige de 1 a {$max}.";
            }
            // Entre todas las veces que viene la misma línea, no más piezas de las que compró el cliente
            $chosen[$op->id] = ($chosen[$op->id] ?? 0) + $qty;
            if ($chosen[$op->id] > $max) {
                return "De ese producto la orden tiene {$max} y elegiste {$chosen[$op->id]}: no se cambian más piezas de las que compró el cliente.";
            }
            $returned = !empty($r['returned_variant_id']) ? (int) $r['returned_variant_id'] : null;
            $new = !empty($r['variant_id']) ? (int) $r['variant_id'] : null;
            if ($withSizes->has($op->product_id) && ($returned === null || $new === null)) {
                return 'Elige la talla que devuelve y la que se lleva.';
            }
            foreach ([$returned, $new] as $v) {
                if ($v !== null && (int) ($variants->get($v)?->product_id ?? 0) !== (int) $op->product_id) {
                    return 'Esa talla no es de ese producto.';
                }
            }
            $product = $products->get($op->product_id);
            $planned[] = [
                'line' => $op,
                'product_id' => (int) $op->product_id,
                'variant_id' => $new,
                'returned_variant_id' => $returned,
                'quantity' => $qty,
                'new_title' => $new ? $variants->get($new)?->title : null,
                'returned_title' => $returned ? $variants->get($returned)?->title : null,
                'product' => (string) ($product?->showable_name ?: $product?->title ?: $op->title ?: 'Producto'),
            ];
        }
        if ($planned === []) {
            return 'Elige al menos un producto que se cambia.';
        }
        if ($reason === \App\Constants\ReturnReasons::SIZE) {
            // Por talla, la pieza que devuelve vuelve a la venta sin que el dueño la revise: solo vale si CADA producto que se
            // cambia cambia de talla. Uno con su misma talla (o sin tallas) se cambia por otro motivo y tiene que revisarse
            $changesSize = fn (array $l) => $l['returned_variant_id'] !== null && $l['variant_id'] !== null && $l['returned_variant_id'] !== $l['variant_id'];
            if (!collect($planned)->contains($changesSize)) {
                return 'Si el cambio es por talla, elige la talla nueva que se lleva.';
            }
            if (!collect($planned)->every($changesSize)) {
                return 'En un cambio por talla, cada producto que se cambia tiene que cambiar de talla: desmarca los demás.';
            }
        }

        return $planned;
    }

    /**
     * .249 (regla 92): el cambio no nace sin stock. Dice qué falta, cuánto hay para vender y cuántas están en revisión
     * en ese almacén, para que se elija otra talla, se revisen las piezas o se mande mercancía.
     */
    private function exchangeStockProblem(int $warehouseId, array $planned, array $check): string
    {
        $parts = [];
        foreach ($planned as $i => $l) {
            $line = $check['lines'][$i + 1] ?? null;
            if (!$line || $line['has_stock']) {
                continue;
            }
            $review = $l['variant_id']
                ? (int) InventoryVariant::where('warehouse_id', $warehouseId)->where('variant_id', $l['variant_id'])->value('defective_stock')
                : (int) \App\Models\Inventory::where('warehouse_id', $warehouseId)->where('product_id', $l['product_id'])->value('defective_stock');
            $parts[] = $l['product'] . ($l['new_title'] ? " ({$l['new_title']})" : '') . ': hay ' . max(0, (int) $line['available']) . ' para vender'
                . ($review > 0 ? " ({$review} en revisión)" : '');
        }
        $where = Warehouse::whereKey($warehouseId)->value('name') ?? 'el almacén de la agencia';

        return "No alcanza el stock para el cambio en {$where}: " . implode('; ', $parts)
            . '. Elige otra talla, revisa las piezas en revisión o mándale mercancía a esa agencia.';
    }

    /** .249: el motivo para el historial: «Motivo: Talla (devuelve 2XL, se lleva L).» */
    private function exchangeReasonText(string $reason, ?string $note, array $planned): string
    {
        $label = \App\Constants\ReturnReasons::label($reason) ?? $reason;
        $sizes = collect($planned)->filter(fn ($l) => $l['returned_title'] !== null || $l['new_title'] !== null)
            ->map(fn ($l) => (count($planned) > 1 ? "{$l['product']}: " : '') . 'devuelve ' . ($l['returned_title'] ?? 'sin talla') . ', se lleva ' . ($l['new_title'] ?? 'sin talla'))
            ->implode('; ');

        return "Motivo: {$label}" . ($note ? " («{$note}»)" : '') . ($sizes !== '' ? " ({$sizes})" : '') . '.';
    }
}

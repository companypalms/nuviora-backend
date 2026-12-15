<?php

namespace App\Http\Controllers;

use App\Models\AgencyCharge;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Clients\PayNotices;
use App\Services\Clients\UnreportedSales;
use App\Services\Inventory\AgencyHolds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CLIENTE (S4 + S5 + S9 del estudio de la seguridad del inventario): los dos interruptores (Admin), las alarmas de la líder de
 * vendedoras en su Kanban, las posibles ventas no reportadas del dueño en «Piezas en la calle», «Soltar» lo retenido y lo que
 * el pedido le muestra al dueño y a la vendedora (nunca a la agencia).
 */
class ClientMessagesController extends Controller
{
    /** Quién ve lo que contestó el cliente en el pedido (la vendedora, solo en los suyos: lo cuida order.access). */
    public const CAN_SEE_ANSWER = ['Admin', 'Gerente', 'Master', 'Vendedor'];

    /** GET /clients/switches (Admin): «Preguntar al cliente» y «Avisar al cliente antes de recibir», con sus plantillas. */
    public function switches(ClientTemplates $templates): JsonResponse
    {
        return response()->json(['status' => true, 'data' => ['question' => $templates->state('question'), 'pay' => $templates->state('pay')]]);
    }

    /** POST /clients/switches (Admin) {key: question|pay, on: bool} */
    public function toggle(Request $request, ClientTemplates $templates): JsonResponse
    {
        $data = $request->validate(['key' => 'required|in:question,pay', 'on' => 'required|boolean']);
        $state = $templates->set($data['key'], (bool) $data['on']);
        $label = ClientTemplates::SWITCHES[$data['key']]['label'];

        return response()->json(['status' => true, 'data' => $state, 'message' => $state['on']
            ? ($state['ready'] ? "«{$label}» encendido." : "«{$label}» encendido, pero no manda nada hasta que Meta apruebe la plantilla.")
            : "«{$label}» apagado: no se le manda nada más al cliente."]);
    }

    /** GET /delivery-checks/leader: las alarmas de la líder (su grupo), con el paso a paso. El Admin también las ve. */
    public function leader(Request $request, DeliveryQuestion $question): JsonResponse
    {
        $user = $request->user();
        if (!$this->isLeaderOrOwner($user)) {
            return response()->json(['status' => false, 'message' => 'Solo la líder de vendedoras ve estas alarmas.'], 403);
        }

        return response()->json(['status' => true, 'data' => $question->forLeader($user), 'steps' => DeliveryQuestion::LEADER_STEPS,
            'findings' => collect(DeliveryQuestion::FINDINGS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()]);
    }

    /** POST /delivery-checks/{check}/leader-done {finding, note?}: la líder lo revisó. */
    public function leaderDone(Request $request, DeliveryCheck $check, DeliveryQuestion $question): JsonResponse
    {
        $user = $request->user();
        if (!$this->isLeaderOrOwner($user) || (!$this->isOwner($user) && !$question->leadersFor($check)->contains("id", $user->id))) {
            return response()->json(['status' => false, 'message' => 'Esa alarma no es de tu grupo.'], 403);
        }
        $data = $request->validate(['finding' => 'required|string|in:' . implode(',', array_keys(DeliveryQuestion::FINDINGS)), 'note' => 'nullable|string|max:500']);
        $result = $question->leaderDone($check, $data['finding'], $data['note'] ?? null, $user);

        return response()->json(['status' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }

    /** GET /delivery-checks/owner (Admin): las posibles ventas no reportadas por decidir. */
    public function owner(UnreportedSales $sales): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $sales->forOwner() + ['decisions' => UnreportedSales::DECISIONS]]);
    }

    /** POST /delivery-checks/{check}/decide (Admin) {decision, note?, amount?} */
    public function decide(Request $request, DeliveryCheck $check, UnreportedSales $sales): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:' . implode(',', array_keys(UnreportedSales::DECISIONS)),
            'note' => 'nullable|string|max:500', 'amount' => 'nullable|numeric|min:0']);
        $result = $sales->decide($check, $data['decision'], $request->user(), $data['note'] ?? null,
            isset($data['amount']) && $data['amount'] !== '' ? (float) $data['amount'] : null);

        return response()->json(['status' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }

    /** POST /agency-holds/{charge}/release (Admin): «Soltar» lo retenido. */
    public function release(Request $request, AgencyCharge $charge, AgencyHolds $holds): JsonResponse
    {
        $result = $holds->release($charge, (int) $request->user()->id);

        return response()->json(['status' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }

    /** GET /orders/{order}/client-messages: lo que contestó el cliente y si recibió la cuenta de la tienda (nunca la agencia). */
    public function forOrder(Request $request, Order $order, DeliveryQuestion $question, PayNotices $notices): JsonResponse
    {
        // CLIENTE (revisión 2): solo quien lo puede ver (no una lista de quién no): el dueño, el Gerente, el Master y la vendedora.
        // La agencia, el repartidor, el operador logístico y los editores, no
        if (!in_array($request->user()->role?->description, self::CAN_SEE_ANSWER, true)) {
            return response()->json(['status' => false, 'message' => 'No disponible.'], 403);
        }

        // .241: con quien lo mira, para decirle hasta cuándo puede reabrirlo si el cliente tocó «Todavía lo quiero»
        return response()->json(['status' => true, 'data' => ['question' => $question->forOrder($order, $request->user()), 'pay_notice' => $notices->forOrder($order)]]);
    }

    private function isOwner($user): bool
    {
        return in_array($user?->role?->description, ['Admin', 'Gerente', 'Master'], true);
    }

    private function isLeaderOrOwner($user): bool
    {
        return $this->isOwner($user) || ($user?->role?->description === 'Vendedor' && $user->ledGroup() !== null);
    }
}

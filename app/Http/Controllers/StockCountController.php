<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\StockCount;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\DeliveredQuestions;
use App\Services\Inventory\ReadyToStart;
use App\Services\Inventory\StockCounts;
use App\Services\Orders\OrderLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * .205 El conteo firmado: la agencia cuenta y firma en su Kanban; el dueño revisa, acepta, pide contar, anota lo que le pasó
 * la agencia y marca qué stock ya es cierto («Conteos de las agencias»). Las reglas, en Inventory\StockCounts.
 */
class StockCountController extends Controller
{
    public function __construct(private StockCounts $counts)
    {
    }

    /** GET /stock-counts/agency: el conteo abierto de la agencia (sin lo que debería haber). */
    public function agency(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->isAdmin() ? [] : $this->counts->forAgency((int) Auth::id())]);
    }

    /** POST /stock-counts/{count}/submit { counts: [{ product_id, variant_id, quantity }], signed }: la agencia firma. */
    public function submit(Request $request, StockCount $count): JsonResponse
    {
        $data = $request->validate(self::COUNT_RULES + ['signed' => 'accepted'], ['signed.accepted' => 'Marca «Conté yo estas piezas» para firmar.']);
        if ($this->isAdmin() || (int) $count->agency_id !== (int) Auth::id()) {
            return response()->json(['status' => false, 'message' => 'Ese conteo no es de tu bodega.'], 403);
        }
        $count = $this->counts->submit($count, $data['counts'], (int) Auth::id(), $request->ip());
        $message = match ($count->status) {
            'recount' => 'Firmado. Algunas líneas no cuadran: cuéntalas una vez más.',
            'accepted' => $count->kind === \App\Services\Inventory\InventoryReset::KIND ? 'Listo: tu inventario quedó firmado.' : 'Firmado: todo cuadró.',
            default => 'Firmado. El dueño lo revisa.',
        };

        return response()->json(['status' => true, 'message' => $message, 'data' => ['status' => $count->status]]);
    }

    /** .207 POST /stock-counts/{count}/start: la agencia abrió la lista para contar (el vigilante mira cuánto tardó). */
    public function start(StockCount $count): JsonResponse
    {
        if (!$this->isAdmin() && (int) $count->agency_id === (int) Auth::id() && in_array($count->status, ['open', 'recount'], true)) {
            $count->update(['started_at' => now()]);
        }

        return response()->json(['status' => true]);
    }

    /** GET /stock-counts/ready: lo que le falta a la agencia para recibir órdenes, paso a paso (null: nada). Dueño, 25/12/2026. */
    public function ready(ReadyToStart $ready): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->isAdmin() ? null : $ready->steps((int) Auth::id())]);
    }

    /** GET /stock-counts/ready/amounts: lo que tiene anotado, para la pregunta final. Solo cuando ya le toca. */
    public function readyAmounts(ReadyToStart $ready): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->isAdmin() ? null : $ready->amounts((int) Auth::id())]);
    }

    /** POST /stock-counts/ready/answer { changed, counts }: «¿cambió la cantidad de algún producto?» (dueño, 26/12/2026). */
    public function readyAnswer(Request $request, ReadyToStart $ready): JsonResponse
    {
        $data = $request->validate(['changed' => 'required|boolean', 'counts' => 'nullable|required_if_accepted:changed|array|max:2000'] + array_slice(self::COUNT_RULES, 1),
            ['counts.required_if_accepted' => 'Escribe al menos una cantidad.']);
        $n = $this->isAdmin() ? null : $ready->answer((int) Auth::id(), $request->boolean('changed') ? $data['counts'] : [], (int) Auth::id(), $request->ip());
        if ($n === null) {
            return response()->json(['status' => false, 'message' => 'Esta pregunta ya está contestada, o todavía te falta un paso.'], 422);
        }

        return response()->json(['status' => true, 'message' => $n === 0 ? 'Listo: todo sigue igual.' : ($n === 1 ? 'Listo: 1 cantidad corregida.' : "Listo: {$n} cantidades corregidas.")]);
    }

    /**
     * POST /stock-counts/ready/orders/{order} { answer: no|rider, lines: [{ case_id, condition: good|bad }] }: «¿Se lo entregaron al cliente?». El
     * «Sí» va por PUT /orders/{order}/status con «Entregado», como cualquier entrega (Inventory\DeliveredQuestions).
     */
    public function readyOrder(Request $request, Order $order, DeliveredQuestions $questions): JsonResponse
    {
        $data = $request->validate(['answer' => 'required|in:no,rider', 'lines' => 'required_if:answer,no|array|max:100', 'lines.*.case_id' => 'required|integer', 'lines.*.condition' => 'required|in:good,bad'],
            ['lines.*' => 'Di si cada pieza está buena o está mala.', 'lines.*.condition.*' => 'Di si cada pieza está buena o está mala.']);

        return OrderLock::hold((int) $order->id, function () use ($data, $order, $questions) {
            $order->refresh();
            $me = (int) Auth::id();
            try {
                if ($data['answer'] === 'rider') {
                    $questions->withRider($order, $me, $me);

                    return response()->json(['status' => true, 'message' => 'Anotado. Cuando vuelva, contesta otra vez.']);
                }
                $questions->returned($order, $me, collect($data['lines'])->mapWithKeys(fn ($l) => [(int) $l['case_id'] => $l['condition'] === 'bad'])->all(), $me);
            } catch (\DomainException $e) {
                return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
            }

            return response()->json(['status' => true, 'message' => 'Listo: la mercancía está en tu bodega y el pedido volvió a la vendedora.']);
        });
    }

    /** POST /stock-counts/ready/{agency}/allow { why }: «Dejar que reciba órdenes» aunque le falte algo (el dueño). */
    public function allow(Request $request, int $agency, ReadyToStart $ready): JsonResponse
    {
        $data = $request->validate(['why' => 'required|string|min:3|max:500'], ['why.*' => 'Escribe por qué la dejas recibir órdenes.']);
        if (!$ready->allow($agency, trim($data['why']), (int) Auth::id())) {
            return response()->json(['status' => false, 'message' => 'Esa agencia ya recibe órdenes.'], 422);
        }

        return response()->json(['status' => true, 'message' => 'Listo: empieza a recibir órdenes en menos de un minuto.']);
    }

    /** GET /stock-counts/overview: la pantalla del dueño. */
    public function overview(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->counts->overview()]);
    }

    /** GET /stock-counts/products?warehouse_id=: los productos de una agencia, con sus tallas y si ya son ciertos. */
    public function products(Request $request): JsonResponse
    {
        $data = $request->validate(['warehouse_id' => 'required|integer']);

        return response()->json(['status' => true, 'data' => $this->counts->products((int) $data['warehouse_id'])]);
    }

    public function accept(StockCount $count): JsonResponse
    {
        $this->counts->accept($count, (int) Auth::id());

        return response()->json(['status' => true, 'message' => 'Conteo aceptado: su stock ya es cierto.']);
    }

    public function reopen(StockCount $count): JsonResponse
    {
        $this->counts->reopen($count);

        return response()->json(['status' => true, 'message' => 'Se le pidió a la agencia contar otra vez.']);
    }

    /** POST /stock-counts/spot { warehouse_id, product_ids, note }: «Pedir un conteo». */
    public function spot(Request $request): JsonResponse
    {
        $data = $request->validate(['warehouse_id' => 'required|integer', 'product_ids' => 'required|array|min:1', 'product_ids.*' => 'integer',
            'note' => 'nullable|string|max:500'], ['product_ids.required' => 'Elige al menos un producto.']);
        $this->agencyWarehouse((int) $data['warehouse_id']);
        $this->counts->requestSpot((int) $data['warehouse_id'], array_map('intval', $data['product_ids']), $data['note'] ?? null);

        return response()->json(['status' => true, 'message' => 'Conteo pedido: a la agencia le llegó el aviso.']);
    }

    /** POST /stock-counts/owner-entry { warehouse_id, counts, note }: «Anotar el conteo por la agencia». */
    public function ownerEntry(Request $request): JsonResponse
    {
        $data = $request->validate(self::COUNT_RULES + ['warehouse_id' => 'required|integer', 'note' => 'required|string|min:3|max:500'],
            ['note.required' => 'Escribe de dónde sale este conteo (por ejemplo: «me lo pasó PYP por WhatsApp»).']);
        $this->agencyWarehouse((int) $data['warehouse_id']);
        $count = $this->counts->ownerEntry((int) $data['warehouse_id'], $data['counts'], $data['note'], (int) Auth::id());

        return response()->json(['status' => true, 'message' => $count->status === 'accepted' ? 'Anotado: todo cuadró y ya es cierto.' : 'Anotado: revisa las diferencias y acéptalo.']);
    }

    /** POST /stock-counts/verify { warehouse_id, product_ids }: «Es cierto». */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['warehouse_id' => 'required|integer', 'product_ids' => 'required|array|min:1', 'product_ids.*' => 'integer']);
        $this->agencyWarehouse((int) $data['warehouse_id']);
        $n = $this->counts->verify((int) $data['warehouse_id'], array_map('intval', $data['product_ids']), 'owner', (int) Auth::id());

        return response()->json(['status' => true, 'message' => $n === 1 ? 'Listo: 1 producto ya es cierto.' : "Listo: {$n} productos ya son ciertos."]);
    }

    private const COUNT_RULES = [
        'counts' => 'present|array',
        'counts.*.product_id' => 'required|integer',
        'counts.*.variant_id' => 'nullable|integer',
        'counts.*.quantity' => 'required|integer|min:0|max:100000',
    ];

    private function agencyWarehouse(int $warehouseId): void
    {
        if (!CustodyCases::agencyOf($warehouseId)) {
            throw ValidationException::withMessages(['warehouse_id' => 'Ese almacén no es de una agencia.']);
        }
    }

    private function isAdmin(): bool
    {
        return Auth::user()?->role?->description === 'Admin';
    }
}

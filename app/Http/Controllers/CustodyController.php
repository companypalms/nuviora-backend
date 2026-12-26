<?php

namespace App\Http\Controllers;

use App\Models\CustodyCase;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\ShelfCheck;
use App\Models\User;
use App\Services\Inventory\BadPieces;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\DeliveredQuestions;
use App\Services\Inventory\Receipts;
use App\Services\Inventory\RiderDebts;
use App\Services\Inventory\ShelfChecks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * .202 Por devolver: la columna del Kanban y la ventana del día siguiente de la agencia, y la pantalla «Piezas en la calle»
 * del dueño. La agencia solo ve y confirma lo suyo; el dueño lo ve todo, confirma por la agencia (con motivo) y decide lo
 * que no vuelve. Las reglas, en Inventory\CustodyCases.
 */
class CustodyController extends Controller
{
    /** Un panel abierto desde antes no tiene los dos botones: que recargue */
    private const ANSWER_FIRST = 'Di si cada pieza está buena o está mala. Si no ves los botones, recarga la página.';

    public function __construct(private CustodyCases $custody)
    {
    }

    /** GET /custody/agency: la columna «Por devolver» (la agencia: lo suyo; el dueño: ?agency_id=). */
    public function agency(Request $request): JsonResponse
    {
        $agencyId = $this->isAdmin() ? (int) $request->query('agency_id') : (int) Auth::id();

        return response()->json(['status' => true, 'data' => $agencyId ? $this->byOrder($this->noMoney($this->custody->forAgency($agencyId))) : []]);
    }

    /**
     * .224 GET /custody/rider-bar: la barra fija de la agencia, arriba de todas sus pantallas: lo que debe cada motorizado y
     * lo que sigue con el motorizado después del cierre (la agencia: lo suyo; el dueño: ?agency_id=). Sin montos.
     */
    public function riderBar(Request $request, RiderDebts $debts): JsonResponse
    {
        $agencyId = $this->isAdmin() ? (int) $request->query('agency_id') : (int) Auth::id();

        return response()->json(['status' => true, 'data' => $agencyId ? $debts->forAgency($agencyId) : $debts->empty()]);
    }

    // S6: GET /custody/riders (el cuadro «¿Qué motorizado lo lleva?» de la .224) pasó a AgencyRiderController::index, con la
    // lista «Mis motorizados» y el freno de la S7.

    /** GET /custody/morning: la ventana del día siguiente (solo la agencia). */
    public function morning(): JsonResponse
    {
        if ($this->isAdmin()) {
            return response()->json(['status' => true, 'data' => ['pieces' => [], 'street' => []]]);
        }
        $data = $this->custody->morning((int) Auth::id());
        $data['pieces'] = $this->noMoney($data['pieces']);

        return response()->json(['status' => true, 'data' => $data]);
    }

    /** POST /custody/arrive { lines: [{ case_id, qty, condition: good|bad }], note }: «Llegó». El dueño, por la agencia, con motivo. */
    public function arrive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lines' => 'required|array|min:1',
            'lines.*.case_id' => 'required|integer',
            'lines.*.qty' => 'required|integer|min:1',
            // Dueño, 24/12/2026: «no puede no responderse eso. A juro debe responderse». Sin respuesta puesta: ni la pantalla ni el servidor la suponen
            'lines.*.condition' => 'required|in:good,bad',
            'note' => 'nullable|string|max:300',
        ], ['lines.*.condition.*' => self::ANSWER_FIRST]);
        $note = trim((string) ($data['note'] ?? ''));
        if ($this->isAdmin() && $note === '') {
            return response()->json(['status' => false, 'message' => 'Escribe por qué lo confirmas tú por la agencia.'], 422);
        }
        $done = 0;
        $messages = [];
        $onlyHolds = true; // S1: las piezas «Por confirmar» no vuelven a la venta: siguen apartadas para su pedido
        $toOwner = 0;      // P1S2 (S2): lo que llegó dañado y la pieza de un cambio quedan en revisión para el dueño
        $damagedN = 0;     // .265: de esas, las dañadas (las demás son de un cambio que no vuelve a la venta)
        $sizeBack = 0;     // .265: las de un cambio por talla, que vuelven a la venta
        $arrived = [];
        $swaps = [];       // 24/12/2026: la mala que estaba apartada: qué pasó con su pedido
        foreach ($data['lines'] as $line) {
            $case = $this->mine((int) $line['case_id']);
            if (!$case) {
                return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
            }
            if ($stop = $this->askFirst($case)) {
                return $stop;
            }
            $damaged = $line['condition'] === 'bad';
            $result = DB::transaction(fn () => $this->custody->arrive($case, (int) $line['qty'], $damaged, (int) Auth::id(),
                $this->isAdmin() ? $note : null));
            $done += $result['ok'] ? 1 : 0;
            if (!$result['ok']) {
                $messages[] = $result['message'];
            } else {
                $arrived[] = $case;
                $swaps[] = $result['swap'] ?? null;
                $onlyHolds = $onlyHolds && $case->kind === CustodyCases::HOLD;
                // Revisión en pantalla (16/12/2026): la de un cambio por talla está buena y vuelve a la venta (restocksOnArrival):
                // no queda en revisión, y el mensaje no lo dice
                $sizeExchange = !$damaged && $case->kind === 'exchange' && CustodyCases::restocksOnArrival($case);
                $toOwner += $damaged || ($case->kind === 'exchange' && !$sizeExchange) ? 1 : 0;
                $damagedN += $damaged ? 1 : 0;
                $sizeBack += $sizeExchange ? 1 : 0;
            }
        }
        // P1S2 (inventario-21): la pieza de un cambio y la dañada no vuelven a la venta: el mensaje lo dice
        $ok = match (true) {
            $onlyHolds => 'Listo: la pieza está en la bodega, apartada para su pedido.',
            // Con la dirección de «Piezas malas» puesta, las malas las revisa y se las lleva el chofer
            $toOwner === $done && BadPieces::on() => $done === 1 ? 'Listo. Guárdala aparte: el chofer la revisa.' : 'Listo. Guárdalas aparte: el chofer las revisa.',
            $toOwner === $done && $done === 1 && $arrived[0]->fresh()?->damaged_at === null => 'Llegó: queda en revisión para el dueño.',
            $toOwner === $done => 'Anotado: queda en revisión. Lo decide el dueño.',
            $toOwner > 0 => $this->mixedArrival($done, $toOwner, $damagedN, $sizeBack),
            default => 'Listo: lo que llegó vuelve a la venta.',
        };
        $ok .= in_array('other', $swaps, true) ? ' El pedido tomó otra pieza.' : '';
        $ok .= in_array('none', $swaps, true) ? ' No hay otra para su pedido: pasó a «Sin Stock».' : '';
        // P1S2: si una pieza no se pudo confirmar (por ejemplo, le falta la foto), se dice aunque las demás sí
        $ok .= $messages ? ' ' . implode(' ', array_unique($messages)) : '';

        return response()->json(['status' => $done > 0, 'message' => $done > 0 ? $ok : implode(' ', array_unique($messages)),
            'data' => ['shelf_check' => $this->shelfCheck($arrived)]], $done > 0 ? 200 : 422);
    }

    /**
     * Revisión de la .224 POST /custody/owed { case_ids, note }: «Sí, ya la trajo». La pieza que el pedido volvió a usar sin que
     * la agencia confirmara que llegó (la barra: «La pieza de #1240 la tiene Pedro: ¿ya te la trajo?»). La agencia, las suyas;
     * el dueño, cualquiera: por la agencia escribe por qué (la que ya falta la decide él, sin motivo obligatorio). Queda quién
     * y cuándo. No mueve el stock. Se deshace dentro del minuto con /custody/undo.
     */
    public function owed(Request $request): JsonResponse
    {
        $data = $request->validate(['case_ids' => 'required|array|min:1', 'case_ids.*' => 'integer', 'note' => 'nullable|string|max:300']);
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $cases = [];
        foreach ($data['case_ids'] as $id) {
            $case = $this->mine((int) $id);
            if (!$case) {
                return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
            }
            if ($this->isAdmin() && $note === null && $case->owed_state === 'open') {
                return response()->json(['status' => false, 'message' => 'Escribe por qué lo confirmas tú por la agencia.'], 422);
            }
            $cases[] = $case;
        }
        $done = 0;
        $messages = [];
        foreach ($cases as $case) {
            $result = DB::transaction(fn () => $this->custody->owedBrought($case, (int) Auth::id(), $this->isAdmin() ? $note : null, $this->isAdmin()));
            $done += $result['ok'] ? 1 : 0;
            if (!$result['ok']) {
                $messages[] = $result['message'];
            }
        }

        return response()->json(['status' => $done > 0, 'message' => $done > 0 ? 'Listo: ya no sale en la barra.' : implode(' ', array_unique($messages))],
            $done > 0 ? 200 : 422);
    }

    /**
     * S1 POST /custody/never-left { case_ids, note }: «Nunca salió: está en el estante». Solo la novedad marcada sin salir a la
     * calle («Asignar a agencia» → «Novedades»), que el sistema cuenta como salida. La agencia, las suyas; el dueño por ella,
     * con un motivo. No mueve el stock. Se deshace dentro del minuto con /custody/undo.
     */
    public function neverLeft(Request $request): JsonResponse
    {
        $data = $request->validate(['case_ids' => 'required|array|min:1', 'case_ids.*' => 'integer', 'note' => 'nullable|string|max:300']);
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        if ($this->isAdmin() && $note === null) {
            return response()->json(['status' => false, 'message' => 'Escribe por qué lo confirmas tú por la agencia.'], 422);
        }
        $cases = [];
        foreach ($data['case_ids'] as $id) {
            $case = $this->mine((int) $id);
            if (!$case) {
                return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
            }
            if ($stop = $this->askFirst($case)) {
                return $stop;
            }
            $cases[] = $case;
        }
        $done = 0;
        $messages = [];
        foreach ($cases as $case) {
            $result = DB::transaction(fn () => $this->custody->neverLeft($case, (int) Auth::id(), $this->isAdmin() ? $note : null));
            $done += $result['ok'] ? 1 : 0;
            if (!$result['ok']) {
                $messages[] = $result['message'];
            }
        }

        return response()->json(['status' => $done > 0, 'message' => $done > 0 ? 'Listo: nunca salió.' : implode(' ', array_unique($messages))],
            $done > 0 ? 200 : 422);
    }

    /** POST /custody/undo { case_ids }: deshacer el último «Llegó» propio, dentro del minuto. */
    public function undo(Request $request): JsonResponse
    {
        $data = $request->validate(['case_ids' => 'required|array|min:1', 'case_ids.*' => 'integer']);
        $last = null;
        foreach ($data['case_ids'] as $id) {
            $case = $this->mine((int) $id);
            if (!$case) {
                return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
            }
            $last = DB::transaction(fn () => $this->custody->undo($case, (int) Auth::id()));
            if (!$last['ok']) {
                return response()->json(['status' => false, 'message' => $last['message']], 422);
            }
        }
        // Revisión de la S10 (fidelidad 5): se deshizo el «Llegó»: su pregunta de un número sin responder se quita
        try {
            ShelfChecks::cancelForCases($data['case_ids']);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['status' => true, 'message' => $last['message'] ?? 'Deshecho.']);
    }

    /** POST /custody/answer { answers: [{ case_id, arrived, condition: good|bad, reason, note }] }: la ventana del día siguiente. */
    public function answer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'answers' => 'required|array|min:1',
            'answers.*.case_id' => 'required|integer',
            'answers.*.arrived' => 'required|boolean',
            'answers.*.condition' => 'exclude_unless:answers.*.arrived,true|required|in:good,bad',
            'answers.*.reason' => 'nullable|string',
            'answers.*.note' => 'nullable|string|max:500',
        ], ['answers.*.condition.*' => self::ANSWER_FIRST]);
        $errors = [];
        $arrived = [];
        foreach ($data['answers'] as $a) {
            $case = $this->mine((int) $a['case_id']);
            if (!$case || $this->isAdmin()) {
                return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
            }
            if ($stop = $this->askFirst($case)) {
                return $stop;
            }
            $result = DB::transaction(fn () => $this->custody->answer($case, (bool) $a['arrived'], ($a['condition'] ?? null) === 'bad',
                $a['reason'] ?? null, $a['note'] ?? null, (int) Auth::id()));
            if (!$result['ok']) {
                $errors[(string) $case->id] = $result['message'];
            } elseif ((bool) $a['arrived']) {
                $arrived[] = $case;
            }
        }

        return response()->json(['status' => $errors === [], 'message' => $errors === [] ? 'Gracias: quedó anotado.' : 'Revisa las piezas marcadas.', 'errors' => $errors,
            'data' => ['shelf_check' => $this->shelfCheck($arrived)]], $errors === [] ? 200 : 422);
    }

    /**
     * P1S2 (S2) POST /custody/cases/{case}/photo { photo }: la agencia sube la foto de una pieza que llegó dañada o de la pieza
     * que se retiró en un cambio, antes de confirmarla (sin foto no se confirma). Solo la agencia de la pieza. Una imagen de
     * hasta 10 MB; se guarda en la carpeta privada del servidor.
     */
    public function photo(Request $request, CustodyCase $case): JsonResponse
    {
        if ($this->isAdmin() || (int) $case->agency_id !== (int) Auth::id()) {
            return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
        }
        $request->validate(['photo' => 'required|image|max:10240'], ['photo.image' => 'Tiene que ser una foto.', 'photo.max' => 'La foto pesa demasiado (hasta 10 MB).',
            'photo.required' => 'Toma una foto de la pieza.']);
        $result = DB::transaction(fn () => $this->custody->setPhoto($case, $request->file('photo'), (int) Auth::id()));

        return response()->json(['status' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }

    /** P1S2 (S2) GET /custody/cases/{case}/photo (el dueño): la foto que subió la agencia. */
    public function showPhoto(CustodyCase $case)
    {
        $disk = \Illuminate\Support\Facades\Storage::disk(CustodyCases::PHOTO_DISK);
        abort_unless($case->photo_path && $disk->exists($case->photo_path), 404, 'Esta pieza no tiene foto.');

        return $disk->response($case->photo_path, "pieza-{$case->id}." . pathinfo($case->photo_path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** GET /custody/overview (el dueño): «Piezas en la calle». */
    public function overview(Request $request): JsonResponse
    {
        $agencyId = (int) $request->query('agency_id') ?: null;

        return response()->json(['status' => true, 'data' => $this->custody->overview($agencyId, trim((string) $request->query('q')) ?: null)
            + ['switch' => CustodyCases::switchState(), // .218: el interruptor de «Por devolver»
                // S8: cómo están las alarmas de robo (si no se puede leer, «Piezas en la calle» abre igual, sin esa tarjeta)
                'alarms' => rescue(fn () => \App\Services\Inventory\Watch\TheftAlarms::state(), null)]]);
    }

    /** POST /custody/switch (el dueño, .218): enciende o apaga «Por devolver» sin el punto cero. */
    public function toggle(Request $request): JsonResponse
    {
        $on = (bool) $request->validate(['on' => 'required|boolean'])['on'];
        $state = $this->custody->setSwitch($on);

        return response()->json(['status' => true, 'data' => $state,
            'message' => $state['on'] ? '«Por devolver» encendido: lo que no se entregue espera a que la agencia confirme que llegó.'
                : '«Por devolver» apagado: lo que no se entregue vuelve solo a la bodega, como antes. Lo que ya estaba por devolver sigue.']);
    }

    /** GET /custody/cases/{case} (el dueño): el historial de una pieza. */
    public function show(CustodyCase $case): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->custody->present($case) + ['history' => $this->custody->history($case)]]);
    }

    /**
     * POST /custody/cases/{case}/decide { decision: found|lost|charge|wait, note, amount, owed } (el dueño). P1S2 (P1): con
     * owed, la decisión es sobre la pieza en «Falta» de ese caso (lo que el motorizado todavía debe), no sobre el caso.
     */
    public function decide(Request $request, CustodyCase $case): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|string', 'note' => 'nullable|string|max:300', 'amount' => 'nullable|numeric|min:0|max:100000',
            'owed' => 'boolean']);
        $amount = isset($data['amount']) ? (float) $data['amount'] : null;
        $result = DB::transaction(fn () => !empty($data['owed'])
            ? $this->custody->decideOwed($case, $data['decision'], (int) Auth::id(), $data['note'] ?? null, $amount)
            : $this->custody->decide($case, $data['decision'], (int) Auth::id(), $data['note'] ?? null, $amount));

        return response()->json(['status' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }

    /** .206 GET /custody/cases/{case}/statement: el justificante (el dueño, o la agencia si es suyo). ?pdf=1, en PDF. */
    public function statement(Request $request, CustodyCase $case, \App\Services\Inventory\CustodyStatement $statement)
    {
        if (!$this->isAdmin() && (int) $case->agency_id !== (int) Auth::id()) {
            return response()->json(['status' => false, 'message' => 'Ese justificante no es tuyo.'], 403);
        }
        if ($request->boolean('pdf')) {
            return response($statement->pdf($case, !$this->isAdmin()), 200, ['Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="justificante-' . $case->id . '.pdf"']);
        }

        // Revisión de la P1S2 (fidelidad 5, trampa 6b): la agencia no ve lo que solo es del dueño en el historial
        return response()->json(['status' => true, 'data' => $statement->forCase($case, !$this->isAdmin())]);
    }

    /** .206 GET /custody/charges: los descuentos de la agencia (la agencia: los suyos; el dueño: ?agency_id=). */
    public function charges(Request $request, \App\Services\Inventory\AgencyCharges $charges): JsonResponse
    {
        if ($this->isAdmin()) {
            $agencyId = (int) $request->query('agency_id');

            return response()->json(['status' => true, 'data' => $agencyId ? $charges->forAgency($agencyId) : []]);
        }

        // CLIENTE (revisión): la agencia ve lo retenido en una sola línea por cierre (sin fecha ni pedido), nunca una por una
        return response()->json(['status' => true, 'data' => $charges->forAgencyView((int) Auth::id())]);
    }

    /** .206 POST /custody/charges/{charge}/cancel { reason }: deshacer un descuento que todavía no se pagó. */
    public function cancelCharge(Request $request, \App\Models\AgencyCharge $charge, \App\Services\Inventory\AgencyCharges $charges): JsonResponse
    {
        $data = $request->validate(['reason' => 'nullable|string|max:300']);
        $charges->cancel($charge, (int) Auth::id(), $data['reason'] ?? null);

        return response()->json(['status' => true, 'message' => 'Descuento deshecho.']);
    }

    /** .204 GET /custody/receipts: lo que viene hacia la agencia y espera su conteo (sin cantidades). */
    public function receipts(Receipts $receipts): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->isAdmin() ? [] : $receipts->forAgency((int) Auth::id())]);
    }

    /**
     * .204 POST /custody/receipts/count { type: transfer|purchase, id, counts: [{ product_id, variant_id, quantity }], signed }:
     * la agencia cuenta y firma lo que le llegó. Solo la agencia dueña del almacén (el dueño recibe por ella con un motivo).
     */
    public function count(Request $request, Receipts $receipts): JsonResponse
    {
        $data = $request->validate([
            'type' => 'required|in:transfer,purchase',
            'id' => 'required|integer',
            'counts' => 'present|array',
            'counts.*.product_id' => 'required|integer',
            'counts.*.variant_id' => 'nullable|integer',
            'counts.*.quantity' => 'required|integer|min:0|max:100000',
            'signed' => 'accepted',
            // S10: además de «Conté yo estas piezas», la agencia acepta el compromiso (Receipts::PLEDGE)
            'pledge' => 'accepted',
            // revisión de la S10 (regresiones 11): un panel abierto desde antes no muestra el compromiso: que recargue
        ], ['signed.accepted' => 'Marca «Conté yo estas piezas» para firmar.',
            'pledge.accepted' => 'Lee el compromiso y acéptalo para firmar. Si no lo ves, recarga la página.']);
        $item = $data['type'] === 'transfer' ? InventoryTransfer::find($data['id']) : InventoryPurchase::find($data['id']);
        $warehouseId = (int) ($item?->to_warehouse_id ?? $item?->warehouse_id ?? 0);
        if (!$item || $this->isAdmin() || CustodyCases::agencyOf($warehouseId) !== (int) Auth::id()) {
            return response()->json(['status' => false, 'message' => 'Eso no es de tu bodega.'], 403);
        }
        // S10: quién, cuándo, desde dónde y qué aceptó, en el mismo paso que el conteo (Receipts::signed)
        $result = $data['type'] === 'transfer'
            ? $receipts->countTransfer($item, $data['counts'], (int) Auth::id(), $request->ip(), $request->userAgent())
            : $receipts->countPurchase($item, $data['counts'], (int) Auth::id(), $request->ip(), $request->userAgent());

        // .298: recount = lo trae el chofer y no dio igual: la ventana se queda abierta para contar otra vez
        return response()->json(['status' => $result['ok'], 'message' => $result['message'], 'data' => ['recount' => $result['recount'] ?? false]], $result['ok'] ? 200 : 422);
    }

    /**
     * S10 POST /custody/receipts/switch { agency_id, on } (el dueño): enciende o apaga la recepción firmada y a ciegas de una
     * agencia. Al encenderla vale para lo nuevo que le llegue; al apagarla, lo que ya espera su conteo sigue esperándolo.
     */
    public function receiptsSwitch(Request $request, Receipts $receipts): JsonResponse
    {
        $data = $request->validate(['agency_id' => 'required|integer', 'on' => 'required|boolean']);
        $agency = User::with('role')->find((int) $data['agency_id']);
        if ($agency?->role?->description !== 'Agencia') {
            return response()->json(['status' => false, 'message' => 'Esa cuenta no es una agencia.'], 422);
        }
        $state = $receipts->setSwitch((int) $agency->id, (bool) $data['on']);
        $name = $agency->names;
        // Revisión de la S10 (fidelidad 7): «ya le llegó el aviso» solo si de verdad se mandó; (regresiones 3) qué cuenta ella
        $message = match (true) {
            $state['switch'] && !$state['changed'] => "La recepción a ciegas ya estaba encendida en {$name}: no cambió nada.",
            $state['switch'] => "Recepción a ciegas encendida en {$name}: cuenta y firma los traslados que salgan hacia ella desde ahora y las compras por recibir. "
                . 'Lo que ya salió hacia ella se recibe como siempre. '
                . ($state['notified'] ? 'Ya le llegó el aviso.' : 'No le pude mandar el aviso: avísale tú.'),
            !$state['changed'] => "La recepción a ciegas ya estaba apagada en {$name}: no cambió nada.",
            default => "Recepción a ciegas apagada en {$name}: lo nuevo que le llegue lo recibes tú con «Recibido». Lo que ya esperaba su conteo sigue esperándolo; "
                . 'la pregunta de un número que no había respondido se quitó.',
        };

        return response()->json(['status' => true, 'data' => $state, 'message' => $message]);
    }

    /**
     * S10 POST /custody/shelf-checks/{check}/answer { quantity } o { skip: true }: la agencia responde la pregunta de un número
     * («¿Cuántas Wake Easy tienes ahora en el estante?») o toca «No puedo contar ahora». Solo la agencia de la pregunta.
     */
    public function shelfCheckAnswer(Request $request, ShelfCheck $check, ShelfChecks $checks): JsonResponse
    {
        if ($this->isAdmin() || (int) $check->agency_id !== (int) Auth::id()) {
            return response()->json(['status' => false, 'message' => 'Esa pregunta no es de tu agencia.'], 403);
        }
        $data = $request->validate(['quantity' => 'nullable|integer|min:0|max:100000', 'skip' => 'boolean']);
        $skip = (bool) ($data['skip'] ?? false);
        if (!$skip && !isset($data['quantity'])) {
            return response()->json(['status' => false, 'message' => 'Escribe cuántas hay (0 si no hay ninguna) o toca «No puedo contar ahora».'], 422);
        }
        $result = $checks->answer($check, $skip ? null : (int) $data['quantity'], (int) Auth::id(), $request->ip());

        // Revisión de la S10 (trampa 9, regresiones 5): done = ya no hay nada que responder (el panel cierra la ventana)
        return response()->json(['status' => $result['ok'], 'message' => $result['message'], 'data' => ['done' => $result['ok'] || ($result['done'] ?? false)]],
            $result['ok'] ? 200 : 422);
    }

    /** .204 POST /custody/cases/{case}/swap { with }: «Corregir tallas» (lo que faltó y lo que sobró del mismo traslado). */
    public function swap(Request $request, CustodyCase $case, Receipts $receipts): JsonResponse
    {
        $data = $request->validate(['with' => 'required|integer']);
        $other = CustodyCase::find($data['with']);
        $result = $other ? $receipts->swap($case, $other, (int) Auth::id()) : ['ok' => false, 'message' => 'No se encontró la otra talla.'];

        return response()->json(['status' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }

    /**
     * S10: después de un «Llegó» de la agencia (no del dueño por ella), la pregunta de un número, si toca. Revisión de la S10
     * (regresiones 4): el «Llegó» ya quedó guardado; si la pregunta falla, no se pregunta y se avisa en el registro de errores.
     */
    private function shelfCheck(array $arrived): ?array
    {
        if ($this->isAdmin() || $arrived === []) {
            return null;
        }
        try {
            $checks = app(ShelfChecks::class);
            $check = $checks->afterArrival((int) Auth::id(), $arrived);

            return $check ? $checks->present($check) : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * .265 (revisión en pantalla, agencia 3): el «Llegó» con piezas que vuelven a la venta y otras que quedan en revisión dice
     * cada cosa con su nombre. Antes decía «lo dañado y lo del cambio quedan en revisión» aunque la del cambio por talla
     * volviera a la venta (o no hubiera ningún cambio). Como en «Por recibir»: «La del cambio por talla» y «La del cambio».
     */
    private function mixedArrival(int $done, int $toOwner, int $damagedN, int $sizeBack): string
    {
        $good = $done - $toOwner - $sizeBack; // lo demás que llegó bien
        $back = match (true) {
            $sizeBack === 0 => 'lo que llegó bien vuelve',
            $good === 0 => 'lo del cambio por talla vuelve',
            default => 'lo que llegó bien y lo del cambio por talla vuelven',
        };
        $exchange = $sizeBack > 0 ? 'lo demás del cambio' : 'lo del cambio';
        $review = match (true) {
            $toOwner === $damagedN => 'lo dañado queda',
            $damagedN === 0 => "{$exchange} queda",
            default => "lo dañado y {$exchange} quedan",
        };

        return BadPieces::on() ? "Listo: {$back} a la venta. Lo demás guárdalo aparte: el chofer lo revisa."
            : "Listo: {$back} a la venta; {$review} en revisión para el dueño.";
    }

    private function isAdmin(): bool
    {
        return Auth::user()?->role?->description === 'Admin';
    }

    /**
     * Revisión de la .224 («Ningún monto para la agencia»): la columna «Por recibir» y la ventana del día siguiente no le
     * mandan a la agencia lo que vale cada pieza (no lo mostraban, pero viajaba). El dueño sigue recibiéndolo.
     */
    private function noMoney(array $pieces): array
    {
        // Revisión de la P1S2 (trampa 6c): tampoco lo que decide el dueño (sus decisiones, la que tomó, lo que debe el motorizado
        // con lo apartado) ni la foto repetida: la agencia no lo usa y es información de más
        return $this->isAdmin() ? $pieces : array_map(fn (array $p) => array_diff_key($p, array_flip(['value', 'sale_value', 'unit_cost',
            'decisions', 'decision', 'owed', 'photo_repeated', 'driver_check'])), $pieces);
    }

    /** La pieza, si es de la agencia que pregunta (el dueño, cualquiera). */
    private function mine(int $id): ?CustodyCase
    {
        $case = CustodyCase::find($id);

        return $case && ($this->isAdmin() || (int) $case->agency_id === (int) Auth::id()) ? $case : null;
    }

    /** 26/12/2026 (dueño): en el inventario completo, la pieza de una novedad que salió se contesta en «¿Se lo entregaron al cliente?». */
    private function askFirst(CustodyCase $case): ?JsonResponse
    {
        return !$this->isAdmin() && $case->kind === CustodyCases::HOLD && app(DeliveredQuestions::class)->waitingMany([(int) $case->order_id]) !== []
            ? response()->json(['status' => false, 'message' => 'Primero dinos si se lo entregaron al cliente. Contéstalo en «Para recibir órdenes, deja todo en orden».'], 422) : null;
    }

    /**
     * Las piezas de la columna, una tarjeta por pedido. S1: las «Por confirmar» (la pieza sigue apartada para su pedido) van en
     * su propia tarjeta (kind street_hold), con «Llegó» y, si se marcó la novedad sin salir, «Nunca salió».
     * P1S2 (S2): lo que decide el dueño (perdido en la calle o llegó dañado) va en su propia tarjeta gris (kind owner), sin
     * plazo ni botones, al final.
     */
    private function byOrder(array $cases): array
    {
        $kind = fn ($c) => !empty($c['owner_decides']) ? 'owner' : ($c['kind'] === CustodyCases::HOLD ? CustodyCases::HOLD : 'return');

        return collect($cases)->groupBy(fn ($c) => $c['order_id'] . '|' . $kind($c))->map(function ($group) use ($kind) {
            $first = $group->first();
            $deadline = $group->sortBy('deadline_at')->first();
            $owner = $kind($first) === 'owner';

            return [
                'kind' => $kind($first),
                'order_id' => $first['order_id'],
                'order' => $first['order'],
                'client' => $first['client'],
                'why' => $first['why'],
                'left' => $first['left'],
                'deadline' => $owner ? null : $deadline['deadline'],
                'deadline_at' => $owner ? null : $deadline['deadline_at'],
                'overdue' => !$owner && $group->contains('overdue', true),
                'status' => $owner ? 'missing' : ($group->contains('status', 'late') ? 'late' : ($group->contains('status', 'extended') ? 'extended' : 'pending')),
                'pieces' => $group->values()->all(),
            ];
        })->sortBy([fn ($a, $b) => ($a['kind'] === 'owner') <=> ($b['kind'] === 'owner'), ['overdue', 'desc'], ['deadline_at', 'asc']])->values()->all();
    }
}

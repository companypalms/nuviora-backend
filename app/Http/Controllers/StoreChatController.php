<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StoreChatCallback;
use App\Models\StoreChatConversation;
use App\Models\StoreChatExamQuestion;
use App\Services\StoreChat\StoreChat;
use App\Services\StoreChat\LandingText;
use App\Services\StoreChat\StoreChatCallbacks;
use App\Services\StoreChat\StoreChatExam;
use App\Services\StoreChat\StoreChatReport;
use App\Services\StoreChat\StoreChatRules;
use App\Services\StoreChat\StoreChatWhatsapp;
use App\Services\Storefront\StorefrontCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * `.158` "Chat de la tienda" (solo el Admin): los ajustes, la página, el chat de prueba del dueño y el "Examen del chat"
 * (sus preguntas las cambia el dueño). El botón en las landings es otro paso: hoy el chat lo usa solo el dueño.
 * Chat en las landings (15/12/2026): «Pruébalo» con la landing elegida y «Volver a leer» lo que dice una landing.
 * Paso 2 (el botón en tus landings): «Prendido en tus landings» y, en cada producto, «A quién» (la mitad de las visitas o
 * todas); guardar lo pasa enseguida a las landings (la configuración del formulario).
 * Paso 3 (lo que no sabe, por WhatsApp): «Escribirle solo por WhatsApp» y su tope, con su propio guardar (saveWhatsapp).
 */
class StoreChatController extends Controller
{
    public function index(StoreChatReport $report)
    {
        return response()->json($report->overview(CarbonImmutable::now()));
    }

    /** Prender o apagar, en qué productos (solo los que tienen ficha) y los topes. */
    public function saveSettings(Request $request, StoreChatReport $report)
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'product_ids' => 'present|array|max:200',
            'product_ids.*' => 'integer',
            'daily_answers' => 'required|integer|min:10|max:5000',
            'per_visitor' => 'required|integer|min:3|max:100',
            // .159: el teléfono de atención al cliente (vacío: el chat no da ninguno)
            'support_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s().]*$/'],
            // .161: el horario de atención que dice al pedir el WhatsApp
            'hours' => 'sometimes|nullable|string|max:' . StoreChatRules::HOURS_MAX,
            // .162: las políticas de la tienda (pago y envíos, el pedido, las ofertas)
            'policies' => 'sometimes|nullable|string|max:' . StoreChatRules::POLICIES_MAX,
            // chat en las landings: «Leer lo que dice tu landing» y «Guardar el WhatsApp que el cliente escribe sin que se lo pidan»
            'read_landing' => 'sometimes|boolean',
            'unasked_phone' => 'sometimes|boolean',
            // el botón en las landings: «A quién» en cada producto (half: la mitad de las visitas; all: todas)
            'modes' => 'sometimes|array|max:200',
            'modes.*' => 'in:' . StoreChatRules::HALF . ',' . StoreChatRules::ALL,
        ]);
        if (array_key_exists('support_phone', $data)) {
            $phone = trim((string) $data['support_phone']);
            abort_if($phone !== '' && StoreChatRules::phone($phone) === '', 422, 'Ese teléfono no se ve bien: escríbelo como 0414-3581111.');
        }
        $withFicha = array_column($report->products(CarbonImmutable::now(), []), 'id');
        $missing = array_diff(array_map('intval', $data['product_ids']), $withFicha);
        abort_if($missing !== [], 422, 'Solo los productos con ficha pueden tener chat.');
        $current = StoreChat::settings();
        $data['rollout'] = StoreChatRules::rollout($current['rollout'], $current['product_ids'], array_map('intval', $data['product_ids']),
            (array) ($data['modes'] ?? []), CarbonImmutable::now()->toDateTimeString());
        unset($data['modes']);
        $saved = StoreChat::saveSettings($data);
        // el botón en las landings sigue enseguida a lo guardado (la configuración del formulario se guarda 30 segundos)
        StorefrontCatalog::refresh();

        return response()->json(['message' => $saved['enabled'] ? 'Guardado. El chat está prendido en tus landings.' : 'Guardado. El chat está apagado: ningún cliente lo ve.',
            'settings' => $saved]);
    }

    /** El dueño prueba el chat como si fuera un cliente (queda marcado "prueba"). */
    public function test(Request $request, StoreChat $chat)
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'question' => 'required|string|max:2000',
            'visitor' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,40}$/'],
            // la landing donde pregunta, como si el cliente estuviera ahí (solo se lee si está en «Direcciones de tu tienda»)
            'url' => 'sometimes|nullable|string|max:1000',
        ]);

        return response()->json($chat->ask(Product::findOrFail($data['product_id']), $data['visitor'], $data['question'],
            StoreChatConversation::TEST, null, CarbonImmutable::now(), null, $data['url'] ?? null));
    }

    /** `.159` "Lo que sabe el chat" de un producto: su ficha y sus "Más detalles"; también cómo se pide hoy y lo que dice su landing. */
    public function knowledge(Request $request, Product $product, StoreChatReport $report)
    {
        $data = $request->validate(['url' => 'sometimes|nullable|string|max:1000']);

        return response()->json($report->knowledge($product, CarbonImmutable::now(), $data['url'] ?? null));
    }

    /** «Volver a leer»: lee otra vez lo que dice esa landing (por si el editor la cambió). */
    public function rereadLanding(Request $request, Product $product, LandingText $landing, StoreChatReport $report)
    {
        $data = $request->validate(['url' => 'required|string|max:1000']);
        abort_unless(StoreChat::settings()['read_landing'], 422, 'El chat no lee tu landing: está apagado en «Ajustes» (Leer lo que dice tu landing).');
        $landing->forget($data['url']);
        $knowledge = $report->knowledge($product, CarbonImmutable::now(), $data['url']);

        return response()->json(['message' => ($knowledge['landing']['ok'] ?? false) ? 'Listo: el chat ya usa lo que dice tu landing hoy.'
            : 'No se pudo leer la landing: el chat sigue con la ficha.', 'knowledge' => $knowledge]);
    }

    /** `.159`: guarda los "Más detalles" de un producto (desde esta página o desde su ficha). */
    public function saveDetails(Request $request, Product $product)
    {
        $data = $request->validate(['details' => 'present|nullable|string']);
        StoreChat::saveDetails($product, $data['details']);

        return response()->json(['message' => 'Detalles guardados: el chat ya los usa.']);
    }

    /** `.161` "Ya lo contacté": el cliente sale de "Por contactar" y del calendario. */
    public function callbackDone(Request $request, StoreChatCallback $callback)
    {
        StoreChatCallbacks::done($callback, $request->user());

        return response()->json(['message' => 'Listo: ya no sale en Por contactar.', 'callbacks' => StoreChatCallbacks::pending()]);
    }

    /**
     * El chat en las landings, paso 3: «Escribirle solo por WhatsApp» y su tope de mensajes por día. No se prende sin la
     * plantilla duda_del_chat «Activa» en Meta; queda en la auditoría; apagado, los que esperaban vuelven a «Por contactar».
     */
    public function saveWhatsapp(Request $request, StoreChatWhatsapp $whatsapp)
    {
        $data = $request->validate([
            'on' => 'required|boolean',
            'daily' => 'required|integer|min:1|max:' . StoreChatRules::WHATSAPP_DAILY_MAX,
        ]);
        $state = $whatsapp->set((bool) $data['on'], (int) $data['daily']);

        return response()->json([
            'message' => $state['on'] ? 'Guardado. Lo que el chat no sabe, se lo escribe el sistema por WhatsApp y lo atiende la vendedora del turno.'
                : 'Guardado. Apagado: los clientes del chat te salen a ti en «Por contactar», como antes.',
            'whatsapp' => $state, 'settings' => StoreChat::settings(), 'callbacks' => StoreChatCallbacks::pending(),
        ]);
    }

    /** Empieza un examen: el número de esta vuelta y las preguntas. */
    public function examStart(Request $request, StoreChatExam $exam)
    {
        $data = $request->validate(['product_id' => 'required|integer|exists:products,id']);

        return response()->json($exam->start(Product::findOrFail($data['product_id']), CarbonImmutable::now()));
    }

    /** Una pregunta del examen, respondida y calificada. */
    public function examAsk(Request $request, StoreChatExam $exam)
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'run' => ['required', 'string', 'regex:/^examen-[a-z0-9]{8,20}$/'],
            'question_id' => 'required|integer|exists:store_chat_exam_questions,id',
        ]);

        return response()->json($exam->ask(Product::findOrFail($data['product_id']), $data['run'],
            StoreChatExamQuestion::findOrFail($data['question_id']), CarbonImmutable::now()));
    }

    public function examCreate(Request $request, StoreChatExam $exam)
    {
        $exam->create($request->only(['group', 'question', 'expect']));

        return response()->json(['message' => 'Pregunta agregada al examen.', 'questions' => $exam->questions()]);
    }

    public function examUpdate(Request $request, StoreChatExamQuestion $question, StoreChatExam $exam)
    {
        $exam->update($question, $request->only(['group', 'question', 'expect']));

        return response()->json(['message' => 'Pregunta guardada.', 'questions' => $exam->questions()]);
    }

    public function examDelete(StoreChatExamQuestion $question, StoreChatExam $exam)
    {
        $exam->delete($question);

        return response()->json(['message' => 'Pregunta quitada del examen.', 'questions' => $exam->questions()]);
    }
}

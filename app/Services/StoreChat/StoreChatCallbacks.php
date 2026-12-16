<?php

namespace App\Services\StoreChat;

use App\Models\StoreChatCallback;
use App\Models\StoreChatConversation;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * `.161` "Por contactar": los clientes que dejaron su WhatsApp porque el chat no supo responderles. Cada uno avisa al dueño
 * en la campanita y sale en su calendario ("Responder a los clientes del chat") hasta que alguien toca "Ya lo contacté".
 * Más adelante se le asignan a una vendedora o a la líder de ventas (assigned_to).
 * El chat en las landings, paso 3 (dueño, 15/12/2026, pregunta 2, la A): con «Escribirle solo por WhatsApp» prendido, el de la
 * tienda no avisa en la campanita: nace «por escribirle» y el sistema le escribe (StoreChatWhatsapp). Al dueño («Tu día») le
 * llegan solo los que no salieron; los que se resolvieron solos se ven aparte, «Por WhatsApp», con si contestó.
 */
class StoreChatCallbacks
{
    public const LINK = '/chat-tienda';

    /**
     * Guarda al cliente por contactar y le avisa al dueño (si el aviso falla, el cliente igual queda guardado). Paso 3: con
     * «Escribirle solo por WhatsApp» prendido, el de la tienda queda «por escribirle», sin campanita.
     */
    public static function create(StoreChatConversation $conversation, string $question, string $phone): StoreChatCallback
    {
        $byWhatsapp = StoreChatWhatsapp::takes($conversation);
        $callback = StoreChatCallback::create([
            'conversation_id' => $conversation->id, 'product_id' => $conversation->product_id, 'question' => $question,
            'phone' => $phone, 'source' => $conversation->source, 'status' => StoreChatCallback::PENDING,
        ] + ($byWhatsapp ? ['wa_status' => StoreChatCallback::WA_WAITING] : []));
        // el "Hoy" del calendario se entera enseguida
        Calendar::forgetToday();
        if ($byWhatsapp) {
            return $callback;
        }
        try {
            $product = $conversation->product ? StoreChatFacts::name($conversation->product) : 'un producto';
            $message = ($conversation->source === StoreChatConversation::TEST ? '(Prueba) ' : '')
                . "Un cliente del chat de la tienda pregunta por {$product}: «" . mb_strimwidth($question, 0, 120, '…') . "». Escríbele al {$phone}.";
            foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->get() as $owner) {
                $owner->notify(new MetaWorkNotification('store_chat_callback', $message, self::LINK));
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $callback;
    }

    /** @return list<array> los que esperan respuesta, los más viejos primero (paso 3: también los que el sistema va a escribir) */
    public static function pending(): array
    {
        return StoreChatCallback::with('product')->where('status', StoreChatCallback::PENDING)->orderBy('id')->get()
            ->map(fn (StoreChatCallback $c) => self::present($c))->values()->all();
    }

    /**
     * Paso 3, «Por WhatsApp»: los que el sistema resolvió solo en los últimos 7 días (se le escribió, tenía un pedido abierto o
     * ya se le había escrito ese día), los más nuevos primero, con si contestó.
     *
     * @return list<array>
     */
    public static function handled(): array
    {
        $list = StoreChatCallback::with('product')->where('status', StoreChatCallback::DONE)
            ->whereIn('wa_status', [StoreChatCallback::WA_SENT, StoreChatCallback::WA_ORDER, StoreChatCallback::WA_JOINED])
            ->where('wa_sent_at', '>=', now()->subDays(StoreChatWhatsapp::RECENT_DAYS))->orderByDesc('wa_sent_at')->orderByDesc('id')->limit(30)->get();
        // contestó: escribió por WhatsApp después de que se le escribió (lo atiende la vendedora del turno)
        $ids = $list->pluck('client_id')->filter()->unique()->values()->all();
        $replied = $ids === [] ? collect() : WhatsappMessage::whereIn('client_id', $ids)->where('is_from_client', true)
            ->where('sent_at', '>=', $list->min('wa_sent_at'))->get(['client_id', 'sent_at'])->groupBy('client_id');

        return $list->map(fn (StoreChatCallback $c) => self::present($c, $c->wa_sent_at !== null && ($replied[$c->client_id] ?? collect())
            ->contains(fn ($m) => $m->sent_at !== null && $m->sent_at->gte($c->wa_sent_at))))->values()->all();
    }

    public static function present(StoreChatCallback $c, bool $replied = false): array
    {
        $product = $c->product ? StoreChatFacts::name($c->product) : 'Producto borrado';

        return [
            'id' => $c->id,
            'product' => $product,
            'question' => $c->question,
            'phone' => $c->phone,
            'wa' => 'https://wa.me/' . StoreChatRules::waNumber($c->phone) . '?text='
                . rawurlencode("¡Hola! 😊 Te escribimos de la tienda por tu pregunta sobre {$product}: «{$c->question}»."),
            'test' => $c->source === StoreChatConversation::TEST,
            'at' => $c->created_at?->toIso8601String(),
            // paso 3: cómo va el mensaje del sistema (vacío: lo atiende el dueño, como antes)
            'whatsapp' => ['status' => $c->wa_status, 'error' => $c->wa_error, 'at' => $c->wa_sent_at?->toIso8601String(), 'replied' => $replied],
        ];
    }

    /** "Ya lo contacté". */
    public static function done(StoreChatCallback $c, User $by): void
    {
        abort_if($c->status === StoreChatCallback::DONE, 422, 'Ese cliente ya está marcado como contactado.');
        $c->forceFill(['status' => StoreChatCallback::DONE, 'contacted_by' => $by->id, 'contacted_at' => now()])->save();
        Calendar::forgetToday();
    }

    /**
     * Para el calendario de hoy: los que esperan al dueño y cuántos contactó una persona hoy. Paso 3: los que el sistema va a
     * escribir no (salen solo si el mensaje no sale), ni los que resolvió solo.
     */
    public static function forCalendar(CarbonImmutable $now): array
    {
        return [
            'pending' => array_values(array_filter(self::pending(), fn (array $c) => $c['whatsapp']['status'] !== StoreChatCallback::WA_WAITING)),
            'done_today' => StoreChatCallback::where('status', StoreChatCallback::DONE)->whereNotNull('contacted_by')
                ->where('contacted_at', '>=', $now->startOfDay())->count(),
        ];
    }
}

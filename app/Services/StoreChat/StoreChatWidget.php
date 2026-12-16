<?php

namespace App\Services\StoreChat;

use App\Models\Product;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Storefront\StorefrontCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * El botón «¿Dudas?» en las landings (proyecto «El chat flotante con IA en las landings», paso 2): sale dentro del mismo
 * cargador del formulario, sin pegar nada nuevo en Shopify, y solo donde el formulario está prendido.
 *
 * Sale (chat.on de la configuración del formulario) si: «Prendido en tus landings» y el producto marcado en «Chat de la tienda»
 * › «Ajustes», el formulario prendido en ese producto, la IA disponible (con su clave; en la PC de pruebas, también las
 * respuestas de ejemplo) y sin llegar todavía a «Respuestas por día» (hasta la medianoche de Venezuela). Al llegar al tope, a
 * los Admin activos les llega una sola campanita por día.
 */
class StoreChatWidget
{
    /** Lo que se guarda la cuenta de respuestas de hoy (la configuración la mira en cada visita de la landing). */
    private const CAP_SECONDS = 30;

    public function __construct(private StoreChat $chat, private StorefrontCatalog $catalog)
    {
    }

    /**
     * Si el chat va en este producto (sin mirar el tope del día): prendido, marcado y ya empezado (StoreChatRules::live: lo
     * marcado antes del botón espera a que el dueño toque «Guardar»), con el formulario y la IA.
     */
    public function enabledFor(?Product $product, ?array $settings = null): bool
    {
        $s = $settings ?? StoreChat::settings();

        return $product !== null && StoreChatRules::live($s, (int) $product->id) && $this->catalog->enabledFor($product)
            && in_array($this->chat->mode(), ['openai', 'example'], true);
    }

    /** Si hoy ya se llegó a «Respuestas por día» (30 segundos en caché: la landing lo pregunta en cada visita). */
    public function capped(?array $settings = null): bool
    {
        $s = $settings ?? StoreChat::settings();
        $answered = Cache::remember('store-chat:answered:' . now()->toDateString(), self::CAP_SECONDS, fn () => $this->chat->answeredToday());

        return $answered >= $s['daily_answers'];
    }

    /**
     * El bloque chat de la configuración del formulario: on (si sale el botón), mode (half: a la mitad de las visitas; all: a
     * todas) y el nombre de la ventanita para quien no ve. null: el chat no está prendido en este producto, o quedó marcado
     * desde antes del botón y el dueño todavía no tocó «Guardar» (la página hace como antes). En la vista previa de «Diseño de
     * X» sale si el chat está prendido en ese producto, aunque la IA no esté o se haya llegado al tope (al tocarlo, la
     * ventanita manda a «Pruébalo»).
     *
     * @return ?array{on: bool, mode: string, title: string}
     */
    public function block(Product $product, bool $preview = false): ?array
    {
        $s = StoreChat::settings();
        if (!StoreChatRules::live($s, (int) $product->id)) {
            return null;
        }
        $on = $preview || ($this->enabledFor($product, $s) && !$this->capped($s));

        return ['on' => $on, 'mode' => self::mode($s, (int) $product->id), 'title' => StoreChatRules::WIDGET['frame']];
    }

    /** half o all, como lo dejó el dueño o el veredicto (sin decidir: la mitad). */
    public static function mode(array $settings, int $productId): string
    {
        return ($settings['rollout'][$productId]['mode'] ?? StoreChatRules::HALF) === StoreChatRules::ALL ? StoreChatRules::ALL : StoreChatRules::HALF;
    }

    /**
     * Después de cada respuesta en la landing: si con ella se llegó al tope del día, el botón deja de salir (la caché se borra) y
     * a los Admin activos les llega una sola campanita ese día.
     */
    public function afterAnswer(CarbonImmutable $now): void
    {
        $s = StoreChat::settings();
        $day = $now->toDateString();
        Cache::forget('store-chat:answered:' . $day);
        if ($this->chat->answeredToday() < $s['daily_answers'] || !Cache::add('store-chat:cap-told:' . $day, true, $now->endOfDay())) {
            return;
        }
        self::tell('store_chat_cap', 'El chat de tus landings llegó a su tope de hoy (' . number_format($s['daily_answers'], 0, ',', '.')
            . ' respuestas): el botón «¿Dudas?» vuelve mañana. El tope lo cambias en «Chat de la tienda» › «Ajustes».');
    }

    /** Una campanita a los Admin activos (si falla, nada se frena). */
    public static function tell(string $type, string $message): void
    {
        try {
            foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->get() as $owner) {
                $owner->notify(new MetaWorkNotification($type, $message, StoreChatCallbacks::LINK));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}

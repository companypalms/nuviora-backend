<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StoreChatConversation;
use App\Models\StoreChatMessage;
use App\Models\StorefrontDesign;
use App\Services\StoreChat\StoreChat;
use App\Services\StoreChat\StoreChatFacts;
use App\Services\StoreChat\StoreChatRules;
use App\Services\StoreChat\StoreChatWidget;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * El botón «¿Dudas?» en las landings (proyecto «El chat flotante con IA en las landings», paso 2; `routes/tienda.php`, público
 * y sin sesión). El cargador del formulario dibuja un iframe con la ventanita (GET /tienda/chat): así el píxel de Meta no ve
 * ningún toque del chat (dueño, `.160`) y el tema de Shopify no la rompe. Solo la pueden meter las páginas de «Direcciones de
 * tu tienda» (frame-ancestors; en esta PC también la landing de prueba, y el panel para la vista previa de «Diseño de X»).
 *
 * La pregunta (POST /tienda/chat, texto con JSON, como el formulario) pide el chat y el formulario prendidos en ese producto y
 * la firma de la ventanita (de hace 3 segundos a un día, como el formulario contra los robots), y responde con StoreChat::ask
 * (la tasa y la página de la landing). Tiene su tope por conexión (`tienda-chat`: 10 por minuto y 100 por hora; `tienda-21`):
 * al pasarlo, la ventanita dice «Espera un momento» y se cuenta (chat_espera). Al cliente solo le llega la respuesta: nunca lo
 * que la revisión frenó ni por qué.
 */
class StorefrontChatController extends Controller
{
    public function __construct(private StorefrontCatalog $catalog, private StoreChatWidget $widget)
    {
    }

    /** La ventanita (chat.html con su configuración adentro). */
    public function window(Request $request): Response
    {
        $product = $this->catalog->product((string) $request->query('p', ''));
        $preview = $request->query('prueba') === '1';
        $origin = StorefrontRules::origin((string) $request->query('o', ''));
        $visitor = (string) $request->query('v', '');
        $allowed = $origin !== null && (in_array($origin, StorefrontController::origins(), true) || StorefrontController::panel($origin));
        $ok = $product !== null && $allowed && preg_match('/^[A-Za-z0-9-]{8,40}$/', $visitor)
            && ($preview || $this->widget->enabledFor($product));
        if (!$ok) {
            return response('', 404, ['Cache-Control' => 'no-store']);
        }
        $design = StorefrontDesign::where('product_id', $product->id)->first();
        $colors = StorefrontRules::colors($design?->colors);
        $font = StorefrontRules::font($design?->font);
        $url = mb_substr((string) $request->query('url', ''), 0, 1000);
        $rate = $request->query('tasa');
        $ts = now()->timestamp;
        $config = [
            'p' => (string) $product->product_id, 'v' => $visitor, 'o' => $origin, 'preview' => $preview,
            // M1a: la landing abierta con ?nvf_equipo=1 (el equipo probando): sus preguntas no se cuentan (chat_ask ni chat_espera)
            'equipo' => $request->query('equipo') === '1',
            'tasa' => is_numeric($rate) ? (string) $rate : '', 'url' => $url,
            'ts' => $ts, 'sig' => StorefrontRules::sign($ts, (string) config('app.key')), 'wait' => StorefrontRules::MIN_SECONDS,
            'product' => StoreChatFacts::name($product),
            'texts' => StoreChatRules::WIDGET + ['failed' => StoreChatRules::FAILED, 'note' => StoreChatRules::FORM_NOTE, 'button' => StoreChatRules::BUTTON],
        ];
        $nonce = bin2hex(random_bytes(16));
        $html = strtr((string) file_get_contents(resource_path('storefront/chat.html')), [
            '__NVC_NONCE__' => $nonce,
            '/*__NVC_CONFIG__*/null' => json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE),
            '/*__NVC_VARS__*/' => self::vars($colors, $font, (int) ($design?->radius ?? 10)),
            '<!--__NVC_FONT__-->' => $font !== null ? '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=' . rawurlencode($font) . ':wght@400;600;700;800&display=swap">' : '',
        ]);
        $ancestors = implode(' ', array_unique([...StorefrontController::origins(), ...array_map(fn ($o) => rtrim((string) $o, '/'), (array) config('cors.allowed_origins', []))]));

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'unsafe-inline' https://fonts.googleapis.com; "
                . "font-src https://fonts.gstatic.com; connect-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors {$ancestors}",
        ]);
    }

    /** Una pregunta del cliente. */
    public function ask(Request $request, StoreChat $chat): Response
    {
        $in = StorefrontController::body($request);
        $product = $this->catalog->product((string) ($in['p'] ?? ''));
        if (!$this->widget->enabledFor($product)) {
            return response()->json(['ok' => false, 'off' => true], 404, ['Cache-Control' => 'no-store']);
        }
        $ts = (int) ($in['ts'] ?? 0);
        $age = now()->timestamp - $ts;
        if (!empty($in['hp']) || !hash_equals(StorefrontRules::sign($ts, (string) config('app.key')), (string) ($in['sig'] ?? '')) || $age < StorefrontRules::MIN_SECONDS) {
            return response()->json(['ok' => false], 422, ['Cache-Control' => 'no-store']);
        }
        // la ventanita lleva más de un día abierta: se vuelve a abrir con una firma nueva (sin perder la conversación)
        if ($age > StorefrontRules::SIGN_MAX_SECONDS) {
            return response()->json(['ok' => false, 'expired' => true], 422, ['Cache-Control' => 'no-store']);
        }
        $visitor = (string) ($in['v'] ?? '');
        $question = trim(is_string($in['q'] ?? null) ? $in['q'] : '');
        if (!preg_match('/^[A-Za-z0-9-]{8,40}$/', $visitor) || $question === '' || mb_strlen($question) > 2000) {
            return response()->json(['ok' => false], 422, ['Cache-Control' => 'no-store']);
        }
        $now = CarbonImmutable::now();
        try {
            $m = $chat->ask($product, $visitor, $question, StoreChatConversation::STORE, $request->ip(), $now,
                $in['tasa'] ?? null, is_string($in['url'] ?? null) ? mb_substr($in['url'], 0, 1000) : null);
        } catch (HttpExceptionInterface $e) {
            // sin ficha, sin IA, o se apagó mientras preguntaba: al cliente, nunca el motivo (es para el dueño)
            return response()->json(['ok' => false, 'off' => true], $e->getStatusCode() === 422 ? 422 : 404, ['Cache-Control' => 'no-store']);
        }
        if (empty($in['equipo'])) {
            rescue(fn () => self::count((int) $product->id, 'chat_ask'), null, true);
        }
        rescue(fn () => $this->widget->afterAnswer($now), null, true);

        // solo lo que lee el cliente: nunca lo que la revisión frenó ni por qué
        return response()->json(['ok' => true, 'answer' => $m['answer'], 'ready' => (bool) $m['ready'], 'limit' => $m['status'] === StoreChatMessage::LIMIT,
            'note' => $m['note'], 'button' => $m['button']], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * El tope por conexión (`tienda-chat`): la ventanita lee «demasiadas preguntas» (es del mismo servidor) y dice «Espera un
     * momento». Cada frenado se cuenta (chat_espera) para «Chat de la tienda».
     *
     * @param array<string, mixed> $headers los del tope (Retry-After…)
     */
    public static function wait(Request $request, array $headers): Response
    {
        $in = StorefrontController::body($request);
        $p = (string) ($in['p'] ?? '');
        // M1a: una pregunta del equipo (?nvf_equipo=1) no se cuenta
        $productId = ctype_digit($p) && empty($in['equipo']) ? Product::where('product_id', $p)->value('id') : null;
        if ($productId) {
            rescue(fn () => self::count((int) $productId, 'chat_espera'), null, true);
        }

        return response()->json(['ok' => false, 'wait' => true], 429, $headers + ['Cache-Control' => 'no-store']);
    }

    /** Suma uno en el embudo de hoy (sin datos personales). */
    private static function count(int $productId, string $kind): void
    {
        DB::table('storefront_events')->upsert([['product_id' => $productId, 'date' => now()->toDateString(), 'kind' => $kind, 'count' => 1]],
            ['product_id', 'date', 'kind'], ['count' => DB::raw('count + 1')]);
    }

    /** Los colores y la letra del diseño del formulario de ese producto («Diseño de X»), para la ventanita. */
    private static function vars(array $c, ?string $font, int $radius): string
    {
        $radius = max(0, min(30, $radius));

        return ':root{--nvc-btn:' . $c['button'] . ';--nvc-btn-text:' . $c['button_text'] . ';--nvc-bg:' . $c['background'] . ';--nvc-text:' . $c['text']
            . ';--nvc-title:' . $c['title'] . ';--nvc-label:' . $c['label'] . ';--nvc-border:' . $c['border'] . ';--nvc-soft:' . $c['summary_bg']
            . ';--nvc-on:' . $c['offer_selected'] . ';--nvc-on-bg:' . $c['offer_selected_bg'] . ';--nvc-err:' . $c['error'] . ';--nvc-radius:' . $radius . 'px;'
            . ($font !== null ? "--nvc-font:'{$font}';" : '') . '}';
    }
}

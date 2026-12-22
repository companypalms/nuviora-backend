<?php

namespace App\Services\StoreChat;

use App\Models\Product;
use App\Models\ProductProfile;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\StoreChatConversation;
use App\Models\StoreChatMessage;
use App\Services\Storefront\StorefrontCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `.158`: la página "Chat de la tienda" del dueño: los ajustes, la tasa, los productos que tienen ficha (con su último
 * examen), las preguntas del examen, las que no supo responder y las últimas conversaciones. Solo lee.
 * Chat en las landings (15/12/2026): la tasa con que da los precios (la de la landing o la del sistema), lo que cuesta
 * (hoy, cada conversación y el máximo de un día: `ia-3`), las landings de cada producto y, en «Lo que sabe el chat», «Cómo
 * se pide hoy», las ofertas y lo que leyó de la landing.
 * Paso 2 (el botón en tus landings): «¿Vende más con el chat?» de cada producto con su «A quién» (StoreChatKpis), los pedidos
 * de hoy de quienes hablaron con el chat (el marcador) y, en cada conversación, si ese cliente hizo su pedido.
 * Paso 3 (lo que no sabe, por WhatsApp): «Escribirle solo por WhatsApp» con su plantilla (StoreChatWhatsapp) y, en «Por
 * contactar», los que el sistema resolvió solo en los últimos 7 días.
 */
class StoreChatReport
{
    private const UNANSWERED_DAYS = 30;

    private const LIST_MAX = 50;

    private const CONVERSATIONS = 30;

    /** Los días con que se calcula lo que cuesta, en promedio, una respuesta. */
    private const COST_DAYS = 7;

    public function __construct(private StoreChat $chat, private StoreChatFacts $facts, private StoreChatExam $exam, private LandingText $landing,
        private StoreChatKpis $kpis, private StoreChatWhatsapp $whatsapp)
    {
    }

    public function overview(CarbonImmutable $now): array
    {
        $settings = StoreChat::settings();
        $products = $this->products($now, $settings['product_ids']);

        return [
            'settings' => $settings,
            'mode' => $this->chat->mode(),
            'rate' => $this->rate($now),
            // El formulario por tienda: la misma línea para cada otra tienda (el chat de sus productos usa la tasa de su landing)
            'store_rates' => $this->storeRates($now),
            'today' => ['answers' => $this->chat->answeredToday(), 'cap' => $settings['daily_answers']],
            'cost' => $this->cost($now, $settings['daily_answers']),
            // .161: los clientes que dejaron su WhatsApp
            'callbacks' => StoreChatCallbacks::pending(),
            // paso 3: los que el sistema resolvió solo por WhatsApp (7 días) y «Escribirle solo por WhatsApp» con su plantilla (si
            // algo de esto falla, la página abre igual, sin esa parte)
            'handled' => rescue(fn () => StoreChatCallbacks::handled(), []),
            'whatsapp' => rescue(fn () => $this->whatsapp->state(), null),
            'products' => $products,
            'unanswered' => $this->unanswered($now),
            'conversations' => $this->conversations(),
            // el botón en las landings: «¿Vende más con el chat?» de cada producto y los pedidos de hoy tras el chat
            'landings' => $this->landings($now, $settings, $products),
            'note' => StoreChatRules::FORM_NOTE,
            'button' => StoreChatRules::BUTTON,
            'exam' => ['questions' => $this->exam->questions(), 'groups' => StoreChatExamRules::GROUPS, 'expects' => StoreChatExamRules::EXPECTS],
        ];
    }

    /**
     * @return list<array{id: int, name: string, price_bs: ?int, enabled: bool, last_exam: ?array}> los productos con ficha (los demás no
     *         pueden tener chat), con su último examen
     */
    public function products(CarbonImmutable $now, array $enabled): array
    {
        $exams = $this->exam->lastByProduct();
        $out = [];
        foreach (ProductProfile::with('product')->get() as $profile) {
            if ($profile->product === null || !StoreChatRules::hasFicha($profile->only(['what_it_is', 'benefits', 'mechanism']))) {
                continue;
            }
            $facts = $this->facts->for($profile->product, $now);
            $out[] = ['id' => $profile->product->id, 'name' => $facts['name'], 'price_bs' => $facts['price_bs'], 'price_issue' => $facts['price_issue'],
                'enabled' => in_array($profile->product->id, $enabled, true), 'last_exam' => $exams[$profile->product->id] ?? null,
                // las landings del producto, la de más visitas primero (para «Pruébalo» y «Lo que sabe el chat»)
                'landings' => $this->landing->options($profile->product)];
        }
        usort($out, fn ($a, $b) => [!$a['enabled'], $a['name']] <=> [!$b['enabled'], $b['name']]);

        return $out;
    }

    /**
     * `.159` "Lo que sabe el chat" de un producto: los campos de su ficha (se cambian en la ficha) y sus "Más detalles"
     * (se cambian aquí o en la ficha). Sin ficha guardada, no hay detalles que guardar.
     * Chat en las landings: también lo que el chat sabe de cómo se pide hoy (las mismas líneas que lee la IA), las ofertas,
     * las tallas y lo que leyó de la landing elegida (de entrada, la de más visitas).
     */
    public function knowledge(Product $product, CarbonImmutable $now, ?string $url = null): array
    {
        $url = $url !== null && trim($url) !== '' ? trim($url) : $this->landing->defaultUrl($product);
        $facts = $this->facts->for($product, $now, null, $url);
        $saved = ProductProfile::where('product_id', $product->id)->exists();

        return [
            'product_id' => $product->id,
            'name' => $facts['name'],
            'has_profile' => $saved,
            'has_ficha' => StoreChatRules::hasFicha($facts['ficha']),
            'ficha' => $facts['ficha'],
            'labels' => ['what_it_is' => 'Qué es', 'benefits' => 'Para qué sirve', 'mechanism' => 'Cómo funciona', 'key_info' => 'Información clave',
                'not_this' => 'Lo que NO es'],
            'details' => (string) ($facts['details'] ?? ''),
            'max' => StoreChatRules::DETAILS_MAX,
            'price_bs' => $facts['price_bs'],
            'form_on' => $facts['form_on'],
            'how' => StoreChatRules::howLines($facts),
            'offers' => StoreChatRules::offerLines($facts),
            'sizes' => $facts['sizes'],
            'landings' => $this->landing->options($product),
            'landing' => $facts['landing'],
            // «Leer lo que dice tu landing» (Ajustes): apagado, el chat responde solo con la ficha
            'landing_on' => StoreChat::settings()['read_landing'],
            'landing_max' => LandingText::MAX,
            'landing_hours' => LandingText::HOURS,
        ];
    }

    /**
     * Lo que cuesta el chat (`ia-3`, la parte del chat), con el precio de `config/services.php` (`openai.prices`): el gasto de
     * hoy (todas las respuestas que llamaron a la IA, también las pruebas y los exámenes), lo que cuesta en promedio una
     * respuesta en los últimos 7 días y, con eso, lo máximo que gastaría un día con el tope de respuestas. Sin el precio del
     * modelo, solo los tokens.
     */
    private function cost(CarbonImmutable $now, int $cap): array
    {
        $model = (string) config('services.openai.store_chat_model', 'gpt-6-luna');
        $rows = StoreChatMessage::whereNotNull('input_tokens')->whereNotNull('output_tokens')
            ->where('created_at', '>=', $now->subDays(self::COST_DAYS)->startOfDay())->get(['model', 'input_tokens', 'cached_tokens', 'output_tokens', 'created_at']);
        $today = $now->startOfDay();
        $spent = null;
        $unpriced = 0;
        $answers = 0;
        $weekUsd = 0.0;
        $weekPriced = 0;
        foreach ($rows as $m) {
            $usd = StoreChatCost::usd($m->model, $m->input_tokens, $m->cached_tokens, $m->output_tokens);
            if ($m->created_at !== null && $m->created_at->greaterThanOrEqualTo($today)) {
                $answers++;
                if ($usd === null) {
                    $unpriced++;
                } else {
                    $spent = ($spent ?? 0.0) + $usd;
                }
            }
            if ($usd !== null) {
                $weekUsd += $usd;
                $weekPriced++;
            }
        }
        $avg = $weekPriced > 0 ? $weekUsd / $weekPriced : null;
        $n = $rows->count();

        return [
            'model' => $model,
            'price' => StoreChatCost::price($model),
            'today_usd' => $spent,
            'today_answers' => $answers,
            'today_unpriced' => $unpriced,
            'avg_answer_usd' => $avg,
            'cap_usd' => $avg !== null ? $avg * $cap : null,
            'tokens' => $n > 0 ? ['answers' => $n, 'in' => (int) round((float) $rows->avg('input_tokens')), 'cached' => (int) round((float) $rows->avg('cached_tokens')),
                'out' => (int) round((float) $rows->avg('output_tokens'))] : null,
            'days' => self::COST_DAYS,
        ];
    }

    /**
     * La Binance del sistema y la tasa con que el chat da los precios (`used`: page, saved, system o null): como el
     * formulario, la de la landing; en «Pruébalo», la última que mandó la landing; si no, la del sistema.
     *
     * @return array{binance: ?float, at: ?string, fresh: bool, used: ?string, used_rate: ?float, used_at: ?string, used_fresh: bool}
     */
    private function rate(CarbonImmutable $now, ?int $productId = null): array
    {
        $rate = Setting::get('rate_binance_usd');
        $at = Setting::get('rate_updated_at');
        $at = is_string($at) && $at !== '' ? $at : null;
        $used = StoreChatFacts::rate(null, $now, $productId);

        return ['binance' => is_numeric($rate) && (float) $rate > 0 ? (float) $rate : null, 'at' => $at, 'fresh' => StoreChatRules::rateFresh($at, $now),
            'used' => $used['source'], 'used_rate' => $used['rate'], 'used_at' => $used['at'], 'used_fresh' => $used['fresh']];
    }

    /** El formulario por tienda: la tasa con que el chat da los precios en cada otra tienda (vacío si no hay ninguna). */
    private function storeRates(CarbonImmutable $now): array
    {
        $stores = array_filter(StorefrontCatalog::settings()['stores'], fn ($store) => $store['product_ids'] !== []);
        $names = $stores === [] ? [] : Shop::whereIn('id', array_column($stores, 'shop_id'))->pluck('name', 'id');

        return array_values(array_map(fn ($store) => ['shop_id' => $store['shop_id'], 'shop' => $names[$store['shop_id']] ?? null]
            + $this->rate($now, $store['product_ids'][0]), $stores));
    }

    /** Las preguntas que no supo responder (o que la revisión paró) de los últimos 30 días, las más nuevas primero (sin los exámenes). */
    private function unanswered(CarbonImmutable $now): array
    {
        return StoreChatMessage::with('conversation.product')
            ->whereIn('status', [StoreChatMessage::UNKNOWN, StoreChatMessage::BLOCKED])
            ->whereHas('conversation', fn ($q) => $q->where('source', '<>', StoreChatConversation::EXAM))
            ->where('created_at', '>=', $now->subDays(self::UNANSWERED_DAYS)->startOfDay())
            ->orderByDesc('id')->take(self::LIST_MAX)->get()
            ->map(fn (StoreChatMessage $m) => [
                'id' => $m->id,
                'product_id' => $m->conversation?->product_id,
                'product' => $m->conversation?->product ? StoreChatFacts::name($m->conversation->product) : 'Producto borrado',
                'question' => $m->question,
                'status' => $m->status,
                'reason' => $m->blocked_reason,
                'test' => $m->conversation?->source === StoreChatConversation::TEST,
                'at' => $m->created_at?->toIso8601String(),
            ])->values()->all();
    }

    /** Las últimas conversaciones con sus mensajes (sin los exámenes). */
    private function conversations(): array
    {
        $list = StoreChatConversation::with(['product', 'messages' => fn ($q) => $q->orderBy('id')])
            ->where('questions', '>', 0)->where('source', '<>', StoreChatConversation::EXAM)->orderByDesc('updated_at')->take(self::CONVERSATIONS)->get();
        // el botón en las landings: si ese cliente hizo su pedido del formulario en ese producto después de hablar con el chat
        $store = $list->where('source', StoreChatConversation::STORE);
        $ordered = $store->isEmpty() ? collect() : DB::table('storefront_orders')->whereNotNull('order_id')->where('chat_used', true)
            ->whereIn('visitor_id', $store->pluck('visitor')->unique()->values()->all())->get(['visitor_id', 'product_id'])
            ->map(fn ($r) => $r->visitor_id . '|' . $r->product_id)->flip();

        return $list->map(fn (StoreChatConversation $c) => [
                'id' => $c->id,
                'product' => $c->product ? StoreChatFacts::name($c->product) : 'Producto borrado',
                'test' => $c->source === StoreChatConversation::TEST,
                'questions' => $c->questions,
                'unanswered' => $c->unanswered,
                'at' => $c->updated_at?->toIso8601String(),
                // lo que costó (solo lo ve el dueño; null si el modelo no tiene precio o no llamó a la IA)
                'cost' => self::sumCost($c->messages),
                'ordered' => $ordered->has($c->visitor . '|' . $c->product_id),
                'messages' => $c->messages->map(fn (StoreChatMessage $m) => StoreChat::toChat($m) + ['at' => $m->created_at?->toIso8601String()])->values()->all(),
            ])->values()->all();
    }

    /**
     * El botón en las landings: cuántos productos lo tienen y en qué modo, los pedidos de hoy de quienes hablaron con el chat y
     * «¿Vende más con el chat?» de cada producto que tiene «A quién» (los prendidos primero; también los que se apagaron solos,
     * con su veredicto).
     *
     * on, half y all cuentan solo donde el botón ya puede salir (StoreChatRules::live); waiting: los marcados que todavía no
     * empiezan (quedaron marcados desde antes del botón: salen cuando el dueño toca «Guardar»).
     *
     * @param list<array{id: int, name: string}> $products
     * @return array{on: int, half: int, all: int, waiting: list<int>, orders_today: int, compare: list<array>}
     */
    private function landings(CarbonImmutable $now, array $settings, array $products): array
    {
        $names = array_column($products, 'name', 'id');
        $compare = [];
        foreach ($settings['rollout'] as $id => $r) {
            $enabled = in_array($id, $settings['product_ids'], true);
            if (!$enabled && $r['verdict'] === null) {
                continue; // lo sacó el dueño antes de decidir: no hay nada que mirar
            }
            $name = $names[$id] ?? (($p = Product::find($id)) ? StoreChatFacts::name($p) : null);
            if ($name === null) {
                continue;
            }
            $compare[] = ['name' => $name, 'enabled' => $enabled] + $this->kpis->product($id, $r, $now);
        }
        usort($compare, fn ($a, $b) => [!$a['enabled'], $a['name']] <=> [!$b['enabled'], $b['name']]);
        $on = array_values(array_filter($settings['product_ids'], fn ($id) => isset($names[$id]) && StoreChatRules::live($settings, $id)));
        $modes = array_map(fn ($id) => StoreChatWidget::mode($settings, $id), $on);
        $waiting = array_values(array_filter(StoreChatRules::waiting($settings), fn ($id) => isset($names[$id])));

        return ['on' => count($on), 'half' => count(array_keys($modes, StoreChatRules::HALF, true)), 'all' => count(array_keys($modes, StoreChatRules::ALL, true)),
            'waiting' => $waiting, 'orders_today' => StoreChatKpis::ordersToday($now), 'compare' => $compare];
    }

    /** Lo que costaron esos mensajes, en dólares (null si ninguno tiene precio). */
    private static function sumCost(iterable $messages): ?float
    {
        $sum = null;
        foreach ($messages as $m) {
            $usd = StoreChatCost::usd($m->model, $m->input_tokens, $m->cached_tokens, $m->output_tokens);
            if ($usd !== null) {
                $sum = ($sum ?? 0.0) + $usd;
            }
        }

        return $sum;
    }
}

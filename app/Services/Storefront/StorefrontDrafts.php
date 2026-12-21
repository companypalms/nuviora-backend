<?php

namespace App\Services\Storefront;

use App\Models\City;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\ProductVariant;
use App\Models\StorefrontDraft;
use App\Models\StorefrontOrder;
use App\Services\Orders\OrderSourceRules;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El formulario sin terminar, la 5A (dueño, 15/12/2026: «si un cliente lo llena pero no le da a enviar… quiero que le enviemos
 * automatizaciones para tratar de recuperarlo»; y, a la pregunta 1 de la ficha, «No coloquemos ninguna casilla de permiso»).
 *
 * - Guardar: de quien escribió su nombre (3 letras o más) y un WhatsApp válido, su nombre, su WhatsApp, su oferta, su talla y su
 *   lugar; **nunca la dirección, la cédula ni un pago**. Uno por visitante (o teléfono) y producto, mientras escribe; el que se
 *   fue y vuelve a escribir sin el código sigue en el suyo (una persona cuenta una vez). Un borrador que llega cuando ese
 *   teléfono ya pidió ese producto (lo que el pedido trata como el mismo pedido: 30 minutos) no abre otro.
 * - 2C (formulario en 2 pasos): el que llegó al paso 2 («Realiza tu pago») queda marcado «llegó al pago» (payment: solo la
 *   forma de pago, nunca la foto ni el teléfono del pago; una vez puesta no se borra). Mientras está en el paso 2 la página lo
 *   refresca (al entrar, al salir hacia el banco, al volver y cada 4 minutos), sin ningún reloj para el cliente. Si igual pasan
 *   15 minutos, queda «sin terminar» como cualquiera: qué mensaje le toca a quien llegó al pago lo decide n8n después (regla 93).
 *   (revisión) Hoy la regla 93 no mira «llegó al pago» (AbandonedMessages::why ni drawControl) y un refresco de un borrador que
 *   ya quedó «sin terminar» no lo devuelve a «abierto»: con «Escribirle por WhatsApp (n8n)» prendido, a quien tardó en el banco
 *   le podría llegar «Terminar mi pedido» (que abre el paso 1 sin la dirección) y pagar dos veces. Por eso ese interruptor no se
 *   prende con el formulario en 2 pasos hasta la ficha de n8n del pago (PLAN-FORMULARIO-DOS-PASOS, pregunta 4).
 *   Solo se marca si el pago existe hoy (el pago anticipado o la encomienda prendidos).
 * - Tocó «CONFIRMAR PEDIDO» y no entró: queda «bloqueado» (necesita ayuda, no un recordatorio) y nunca pasa a «sin terminar».
 * - Cada minuto (tienda:sin-terminar): 15 minutos sin tocarlo y sin pedido = «sin terminar»; un pedido de ese teléfono, por
 *   cualquier lado, lo cierra («pidió»: antes de irse o, si ya se había ido, volvió solo); a los 7 días se borran sus datos
 *   (también la visita y el clic del anuncio que va en sus direcciones).
 * - El enlace para volver (/tienda/volver/{código}): a su página, con las marcas de su anuncio y el código después de #. Sus
 *   datos solo se abren en los 30 minutos después de tocarlo, hasta 5 veces (si el código se filtra, a la media hora ya no
 *   abre nada), y nunca traen la dirección: si el número que escribió era de otra persona, esa persona no ve dónde vive.
 * - El pedido que vuelve con su código se une al borrador y, si llega sin las marcas del anuncio, toma las del borrador.
 *
 * Todavía no se le escribe a nadie: los mensajes son la 5B. Por eso «recuperado» (pidió después de un mensaje) solo sale cuando
 * el borrador ya tiene mensajes (sent).
 */
final class StorefrontDrafts
{
    /** El último pedido (orders.id) que ya se miró para cerrar borradores. */
    public const CURSOR_KEY = 'storefront:drafts:orders_cursor';

    /**
     * Los que todavía esperan su pedido. 5B: también el grupo sin mensajes, el que contestó y el que dijo «No, gracias» (si
     * piden, su pedido queda unido para los números).
     */
    private const WAITING = [StorefrontDraft::ABIERTO, StorefrontDraft::SIN_TERMINAR, StorefrontDraft::BLOQUEADO,
        StorefrontDraft::CONTROL, StorefrontDraft::CONTESTO, StorefrontDraft::NO_QUIERE];

    /** 5B: los que ya se fueron (el que vuelve a escribir sin el código sigue en el suyo: no cuenta dos veces ni cambia de grupo). */
    private const LEFT = [StorefrontDraft::SIN_TERMINAR, StorefrontDraft::CONTROL, StorefrontDraft::CONTESTO, StorefrontDraft::NO_QUIERE];

    /**
     * Lo que el cliente va escribiendo (la página ya pasó la firma y el campo escondido). Devuelve el borrador, o null si no
     * hay nombre y WhatsApp válidos (no se guarda nada).
     *
     * @param array<string, mixed> $in
     */
    public function save(Product $product, array $in): ?StorefrontDraft
    {
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($in['name'] ?? null) ? (string) $in['name'] : '')), 0, 80);
        $phone = StorefrontRules::phone(is_scalar($in['phone'] ?? null) ? (string) $in['phone'] : null);
        if (mb_strlen($name) < 3 || $phone === null) {
            return null;
        }
        $last10 = StorefrontRules::last10($phone);
        $visitor = self::cut($in['visitor'] ?? null, 40);
        $blocked = in_array($in['blocked'] ?? null, StorefrontDraft::BLOCKED_REASONS, true) ? (string) $in['blocked'] : null;
        $fields = ['name' => $name, 'phone' => $phone, 'phone_last10' => $last10, 'page_url' => self::cut($in['page'] ?? null, 500), 'last_activity_at' => now()]
            + $this->choice($product, $in);
        // 2C: llegó al pago (solo la forma de pago; lo demás que mande la página no se mira). Sin ella no se borra la que ya estaba.
        // (revisión) Solo si ese pago existe hoy en la tienda (el pago anticipado o la encomienda prendidos: lo mismo que deja ver la
        // cuenta, StorefrontController::account): si no, un POST suelto con la firma pública marcaría «llegó al pago» donde no se cobra
        $s = StorefrontCatalog::settings();
        if (in_array($in['payment'] ?? null, StorefrontDraft::PAY_REACHED, true) && ($s['prepaid_enabled'] || StorefrontCatalog::courierOn($s))) {
            $fields['payment'] = (string) $in['payment'];
        }
        // de dónde vino: lo de la primera vez se queda (el que vuelve con su código trae una visita nueva, sin su anuncio)
        $origin = ['landing_url' => self::cut($in['landing'] ?? null, 500), 'referrer' => self::cut($in['referrer'] ?? null, 500),
            'fbp' => self::cut($in['fbp'] ?? null, 120), 'fbc' => self::cut($in['fbc'] ?? null, 255)];

        try {
            // El mismo candado que el pedido de ese teléfono y producto (StorefrontOrders::place): mientras el pedido entra, el
            // borrador espera; y si no alcanza a esperar, no se guarda (el pedido ya va en camino)
            return Cache::lock("tienda-pedido:{$last10}:{$product->id}", 5)->block(3, function () use ($product, $in, $last10, $visitor, $blocked, $fields, $origin) {
                // Ya pidió: un borrador que salió con el pedido en camino, o el «no se pudo enviar» de un pedido que sí entró (con
                // pago móvil, la respuesta se perdió), no abre otro: si no, a los 15 minutos quedaría «sin terminar» o «bloqueado»
                // sin serlo
                if ($this->justOrdered($product, $last10)) {
                    return null;
                }
                // el suyo: el de su código; si no, el que sigue escribiendo (de su visita o su teléfono) o, si ya se había ido,
                // el de su teléfono (vuelve sin el código: sigue en el mismo, no cuenta dos veces)
                $draft = $this->recovering($product, $in['recover'] ?? null, $last10)
                    ?? StorefrontDraft::where('product_id', $product->id)->whereNull('order_id')->whereNull('erased_at')
                        ->where('created_at', '>=', now()->subDays(StorefrontRules::DRAFT_DAYS))
                        ->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('status', [StorefrontDraft::ABIERTO, StorefrontDraft::BLOQUEADO])
                            ->where(fn ($q) => $q->where('phone_last10', $last10)->when($visitor !== null, fn ($q) => $q->orWhere('visitor_id', $visitor))))
                            ->orWhere(fn ($q) => $q->whereIn('status', self::LEFT)->where('phone_last10', $last10)))
                        ->latest('id')->first();
                if ($draft === null) {
                    return StorefrontDraft::create($fields + $origin + ['product_id' => $product->id, 'code' => $this->newCode(), 'visitor_id' => $visitor,
                        'status' => $blocked ? StorefrontDraft::BLOQUEADO : StorefrontDraft::ABIERTO, 'blocked_reason' => $blocked]);
                }
                $draft->fill($fields);
                foreach ($origin as $k => $v) {
                    $draft->{$k} = $draft->{$k} ?? $v;
                }
                $draft->visitor_id ??= $visitor;
                // el primer motivo se queda
                if ($blocked && in_array($draft->status, [StorefrontDraft::ABIERTO, StorefrontDraft::SIN_TERMINAR], true)) {
                    $draft->status = StorefrontDraft::BLOQUEADO;
                    $draft->blocked_reason = $blocked;
                }
                $draft->save();

                return $draft;
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /** Si ese teléfono ya pidió ese producto por el formulario en los últimos 30 minutos (para el pedido, es el mismo pedido). */
    private function justOrdered(Product $product, string $last10): bool
    {
        return StorefrontOrder::where('phone_last10', $last10)->where('product_id', $product->id)->whereNotNull('order_id')
            ->where('created_at', '>=', now()->subMinutes(StorefrontRules::SAME_ORDER_MINUTES))->exists();
    }

    /** Lo que eligió: la oferta (con sus unidades), la talla y su lugar (a domicilio, su ciudad; por encomienda, su estado). */
    private function choice(Product $product, array $in): array
    {
        $offer = is_numeric($in['offer'] ?? null) ? ProductOffer::where('product_id', $product->id)->find((int) $in['offer']) : null;
        $variant = is_numeric($in['variant'] ?? null) ? ProductVariant::where('product_id', $product->id)->find((int) $in['variant']) : null;
        $city = is_numeric($in['city'] ?? null) ? City::whereKey((int) $in['city'])->value('id') : null;

        return ['offer_id' => $offer?->id, 'units' => $offer?->units, 'variant_id' => $variant?->id, 'city_id' => $city !== null ? (int) $city : null,
            'state' => $city === null ? self::cut(is_string($in['state'] ?? null) ? $in['state'] : null, 60) : null];
    }

    /** El borrador del código con el que volvió: del mismo producto y teléfono, todavía sin pedido y de menos de 7 días. */
    public function recovering(Product $product, mixed $code, string $last10): ?StorefrontDraft
    {
        $code = self::code($code);

        return $code === null ? null : StorefrontDraft::where('code', $code)->where('product_id', $product->id)->where('phone_last10', $last10)
            ->whereNull('order_id')->whereNull('erased_at')->where('created_at', '>=', now()->subDays(StorefrontRules::DRAFT_DAYS))->first();
    }

    /**
     * Los datos para llenar el formulario con el código: solo en los 30 minutos después de tocar «Terminar mi pedido», hasta 5
     * veces, del mismo producto y de menos de 7 días. Nunca la dirección (no se guarda). Si ya pidió (este producto), su pedido.
     *
     * @return ?array{name?: ?string, phone?: ?string, offer?: ?int, units?: ?int, variant?: ?int, city?: ?int, state?: ?string, ordered?: string}
     */
    public function prefill(Product $product, string $code): ?array
    {
        $d = ($c = self::code($code)) !== null ? StorefrontDraft::where('code', $c)->where('product_id', $product->id)->first() : null;
        if ($d === null || $d->erased_at !== null || $d->created_at->lt(now()->subDays(StorefrontRules::DRAFT_DAYS))) {
            return null;
        }
        if ($d->order_id !== null) {
            $same = DB::table('order_products')->where('order_id', $d->order_id)->where('product_id', $d->product_id)->exists();

            return $same ? ['ordered' => (string) Order::whereKey($d->order_id)->value('name')] : null;
        }
        if ($d->opened_at === null || $d->opened_at->lt(now()->subMinutes(StorefrontRules::DRAFT_OPEN_MINUTES))) {
            return null;
        }
        // una sola vez por toque, aunque lleguen dos a la vez
        if (StorefrontDraft::whereKey($d->id)->where('prefill_count', '<', StorefrontRules::DRAFT_OPEN_MAX)->increment('prefill_count') === 0) {
            return null;
        }

        return ['name' => $d->name, 'phone' => StorefrontRules::localPhone($d->phone) ?? $d->phone, 'offer' => $d->offer_id, 'units' => $d->units,
            'variant' => $d->variant_id, 'city' => $d->city_id, 'state' => $d->state];
    }

    /**
     * Adónde lleva «Terminar mi pedido»: con el código válido (el interruptor prendido, el formulario en ese producto, de menos
     * de 7 días y sin borrar), a su página con el código (y cuenta el toque); si no, a su página sin código; y si no se sabe
     * cuál o no es de la tienda, a la primera de «Direcciones de tu tienda» (null si no hay ninguna).
     *
     * @param list<string> $origins
     */
    public function back(string $code, array $origins): ?string
    {
        $d = ($c = self::code($code)) !== null ? StorefrontDraft::where('code', $c)->first() : null;
        if ($d === null) {
            return $origins[0] ?? null;
        }
        $s = StorefrontCatalog::settings();
        $valid = $s['abandoned_on'] && $d->erased_at === null && $d->created_at->gte(now()->subDays(StorefrontRules::DRAFT_DAYS))
            && app(StorefrontCatalog::class)->enabledFor(Product::find($d->product_id), $s);
        $url = $valid ? StorefrontRules::backUrl($d->page_url, $d->landing_url, $d->code, $origins) : null;
        if ($url !== null) {
            $d->forceFill(['opened_at' => now(), 'opened_count' => $d->opened_count + 1])->save();

            return $url;
        }

        return StorefrontRules::backUrl($d->page_url, $d->landing_url, null, $origins) ?? ($origins[0] ?? null);
    }

    /**
     * El pedido que vuelve con su código y llega sin las marcas de un anuncio (otro navegador, o abrió la tienda sin ellas)
     * toma las del borrador: así sigue con su campaña (para su Purchase y para «de qué anuncio vino»). Y las cookies de Meta del
     * borrador, si el navegador nuevo no las tiene.
     */
    public static function withCampaign(array $in, StorefrontDraft $d): array
    {
        if (!self::fromAd($in['landing'] ?? null) && !self::fromAd($in['page'] ?? null)) {
            foreach ([$d->landing_url, $d->page_url] as $url) {
                if (self::fromAd($url)) {
                    $in['landing'] = $url;
                    $in['referrer'] = $d->referrer ?? ($in['referrer'] ?? null);
                    break;
                }
            }
        }
        $in['fbp'] = ($in['fbp'] ?? null) ?: $d->fbp;
        $in['fbc'] = ($in['fbc'] ?? null) ?: $d->fbc;

        return $in;
    }

    /** Si la dirección trae las marcas de un anuncio de Meta (su campaña, su ad set, su anuncio o el fbclid). */
    private static function fromAd(?string $url): bool
    {
        if (!$url) {
            return false;
        }
        $p = OrderSourceRules::parse(['landing_site' => $url]);

        return $p['campaign_meta_id'] !== null || $p['ad_meta_id'] !== null || $p['adset_meta_id'] !== null || $p['has_fbclid'];
    }

    /**
     * Un pedido del formulario recién creado: el borrador de su código queda unido («recuperado» si ya se le había escrito, con
     * su nota en el historial; si no, «pidió»), y los demás borradores de ese pedido (la misma visita mientras escribía, o el
     * mismo teléfono) se cierran.
     */
    public function ordered(StorefrontOrder $front, Order $order, ?StorefrontDraft $draft, ?string $visitor, string $last10): void
    {
        $now = now();
        if ($draft !== null) {
            $sent = $draft->messaged();
            $draft->forceFill(['order_id' => $order->id, 'ordered_at' => $now, 'status' => $sent ? StorefrontDraft::RECUPERADO : StorefrontDraft::PIDIO])->save();
            if ($sent) {
                OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_recovered',
                    'description' => 'Pedido recuperado: volvió con el mensaje de WhatsApp del formulario sin terminar.']);
            }
        }
        $visitor = self::cut($visitor, 40);
        StorefrontDraft::where('product_id', $front->product_id)->whereNull('order_id')->whereIn('status', self::WAITING)
            ->where('created_at', '>=', $now->copy()->subDays(StorefrontRules::DRAFT_DAYS))
            ->where(fn ($q) => $q->where('phone_last10', $last10)->when($visitor !== null, fn ($q) => $q->orWhere(fn ($q) => $q->where('visitor_id', $visitor)
                ->whereIn('status', [StorefrontDraft::ABIERTO, StorefrontDraft::BLOQUEADO]))))
            ->when($draft !== null, fn ($q) => $q->whereKeyNot($draft->id))
            ->get()->each(fn (StorefrontDraft $d) => $this->close($d, (int) $order->id, $now));
    }

    /**
     * Cada minuto (tienda:sin-terminar): los pedidos nuevos de cualquier lado cierran los borradores de su teléfono; 15 minutos
     * sin tocarlo y sin pedido = «sin terminar»; a los 7 días se borran sus datos. No muestra nombres ni teléfonos.
     *
     * @return array{linked: int, abandoned: int, ordered: int, expired: int, erased: int}
     */
    public function tick(): array
    {
        $now = now();
        $out = ['linked' => $this->linkNewOrders(), 'abandoned' => 0, 'ordered' => 0, 'expired' => 0, 'erased' => 0];
        $old = $now->copy()->subDays(StorefrontRules::DRAFT_DAYS);
        StorefrontDraft::where('status', StorefrontDraft::ABIERTO)->where('last_activity_at', '<=', $now->copy()->subMinutes(StorefrontRules::ABANDONED_MINUTES))
            ->orderBy('id')->limit(500)->get()->each(function (StorefrontDraft $d) use ($now, $old, &$out) {
                if ($d->created_at->lte($old)) {
                    $d->forceFill(['status' => StorefrontDraft::VENCIDO])->save();
                    $out['expired']++;

                    return;
                }
                // por si pidió por otro lado justo ahora (solo estos pocos: datos-6)
                $order = $d->phone_last10 !== null ? $this->orderSince($d->phone_last10, $d->created_at) : null;
                if ($order !== null) {
                    $this->close($d, $order[0], $order[1]);
                    $out['ordered']++;

                    return;
                }
                $d->forceFill(['status' => StorefrontDraft::SIN_TERMINAR, 'abandoned_at' => $now])->save();
                $out['abandoned']++;
                // 5B: el grupo sin mensajes o el aviso a n8n (si falla, el borrador igual quedó «sin terminar»)
                try {
                    app(AbandonedMessages::class)->onAbandoned($d);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        // a los 7 días: su nombre, su WhatsApp, las cookies de Meta y la visita; de sus direcciones, el clic del anuncio (fbclid, el
        // mismo de fbc) y lo demás que no es la campaña; del sitio de donde vino, solo el sitio. Quedan la página y la campaña
        StorefrontDraft::whereNull('erased_at')->where('created_at', '<=', $old)->orderBy('id')->limit(500)->get()
            ->each(function (StorefrontDraft $d) use ($now, &$out) {
                $d->forceFill(['name' => null, 'phone' => null, 'phone_last10' => null, 'fbp' => null, 'fbc' => null, 'visitor_id' => null,
                    'landing_url' => StorefrontRules::campaignOnly($d->landing_url), 'page_url' => StorefrontRules::campaignOnly($d->page_url),
                    'referrer' => $d->referrer !== null ? StorefrontRules::origin($d->referrer) : null, 'erased_at' => $now])->save();
                $out['erased']++;
            });

        return $out;
    }

    /**
     * Los pedidos que entraron desde la última vuelta (del formulario, de Shopify, de Releasit o a mano), por el teléfono de su
     * cliente: cierran los borradores de ese teléfono de los 7 días anteriores. Sin borradores esperando, solo anota hasta dónde
     * hay; si se perdió la marca (se limpió la caché), mira los pedidos de los últimos 7 días, de a 1.000 por vuelta.
     */
    private function linkNewOrders(): int
    {
        $cursor = Cache::get(self::CURSOR_KEY);
        if (!StorefrontDraft::whereIn('status', self::WAITING)->whereNull('order_id')->exists()) {
            Cache::forever(self::CURSOR_KEY, (int) (DB::table('orders')->max('id') ?? 0));

            return 0;
        }
        $query = DB::table('orders as o')->leftJoin('clients as c', 'c.id', '=', 'o.client_id');
        $query = $cursor === null ? $query->where('o.created_at', '>=', now()->subDays(StorefrontRules::DRAFT_DAYS)) : $query->where('o.id', '>', (int) $cursor);
        $rows = $query->orderBy('o.id')->limit(1000)->get(['o.id', 'o.created_at', 'c.phone']);
        $linked = 0;
        foreach ($rows as $r) {
            $last10 = StorefrontRules::last10((string) $r->phone);
            if (strlen($last10) !== 10) {
                continue;
            }
            $at = Carbon::parse($r->created_at);
            StorefrontDraft::where('phone_last10', $last10)->whereNull('order_id')->whereIn('status', self::WAITING)
                ->where('created_at', '<=', $at)->where('created_at', '>=', $at->copy()->subDays(StorefrontRules::DRAFT_DAYS))->get()
                ->each(function (StorefrontDraft $d) use ($r, $at, &$linked) {
                    $this->close($d, (int) $r->id, $at);
                    $linked++;
                });
        }
        Cache::forever(self::CURSOR_KEY, $rows->isNotEmpty() ? (int) $rows->last()->id : (int) ($cursor ?? DB::table('orders')->max('id') ?? 0));

        return $linked;
    }

    /** El primer pedido de ese teléfono desde ese momento: [orders.id, cuándo], o null. */
    private function orderSince(string $last10, Carbon $since): ?array
    {
        $front = StorefrontOrder::where('phone_last10', $last10)->whereNotNull('order_id')->where('created_at', '>=', $since)->orderBy('id')->first(['order_id', 'created_at']);
        if ($front !== null) {
            return [(int) $front->order_id, $front->created_at];
        }
        $o = DB::table('orders as o')->join('clients as c', 'c.id', '=', 'o.client_id')->where('c.phone', 'like', "%{$last10}")
            ->where('o.created_at', '>=', $since)->orderBy('o.id')->first(['o.id', 'o.created_at']);

        return $o !== null ? [(int) $o->id, Carbon::parse($o->created_at)] : null;
    }

    /**
     * Lo cierra con su pedido: se había ido → volvió (solo, o por el mensaje); bloqueado sigue bloqueado (sabemos que entró
     * después). 5B: el que contestó un mensaje y pidió, «recuperado»; el grupo sin mensajes y el que dijo «No, gracias» siguen
     * en el suyo, con su pedido (para los números).
     */
    private function close(StorefrontDraft $d, int $orderId, \DateTimeInterface $at): void
    {
        $status = match ($d->status) {
            StorefrontDraft::SIN_TERMINAR => $d->messaged() ? StorefrontDraft::RECUPERADO : StorefrontDraft::PIDIO,
            StorefrontDraft::CONTESTO => StorefrontDraft::RECUPERADO,
            StorefrontDraft::BLOQUEADO, StorefrontDraft::CONTROL, StorefrontDraft::NO_QUIERE => $d->status,
            default => StorefrontDraft::PIDIO,
        };
        $d->forceFill(['order_id' => $orderId, 'ordered_at' => $at, 'status' => $status])->save();
    }

    /**
     * La tarjeta «Formularios sin terminar» de los últimos 7 días (números de verdad, sin datos personales): cuántos escribieron
     * su WhatsApp, cuántos se fueron (abandonaron), cuántos volvieron por un mensaje (recuperados: 0 hasta la 5B), cuántos se
     * fueron sin recibir ningún mensaje (el grupo sin mensajes; con la 5A, todos) y de esos cuántos volvieron solos, cuántos
     * pidieron sin irse y cuántos tocaron «Confirmar» y no entraron (no cuentan como abandono).
     *
     * 2C, aparte: cuántos llegaron al pago (al paso 2, «Realiza tu pago»), cuántos de ellos se fueron sin terminar (pueden haber
     * pagado: están también en «abandoned»; los que pidieron después, también en «came_back») y de esos cuántos pidieron después;
     * y cuántos tocaron «Confirmar pedido» y no entraron (pay_blocked: «bloqueados», también en «blocked») y de esos cuántos pidieron.
     * Son números: la tarjeta no da nombres ni teléfonos (una lista para llamarlos sería otro paso, con su ficha de privacidad).
     *
     * @param list<int> $productIds
     * @return array{on: bool, days: int, drafts: int, abandoned: int, recovered: int, no_message: int, came_back: int, ordered_first: int, blocked: int, blocked_ordered: int,
     *     pay_reached: int, pay_left: int, pay_left_ordered: int, pay_blocked: int, pay_blocked_ordered: int}
     */
    public static function card(array $productIds): array
    {
        $since = now()->subDays(StorefrontRules::DRAFT_DAYS);
        $all = fn () => StorefrontDraft::whereIn('product_id', $productIds ?: [0]);
        $made = fn () => $all()->where('created_at', '>=', $since);
        $left = fn () => $all()->where('abandoned_at', '>=', $since);

        return ['on' => StorefrontCatalog::settings()['abandoned_on'], 'days' => StorefrontRules::DRAFT_DAYS,
            'drafts' => $made()->count(),
            'abandoned' => $left()->count(),
            'recovered' => $left()->where('status', StorefrontDraft::RECUPERADO)->count(),
            'no_message' => $left()->whereNull('sent')->count(),
            'came_back' => $left()->whereNull('sent')->whereNotNull('order_id')->count(),
            'ordered_first' => $made()->where('status', StorefrontDraft::PIDIO)->whereNull('abandoned_at')->count(),
            'blocked' => $made()->where('status', StorefrontDraft::BLOQUEADO)->count(),
            'blocked_ordered' => $made()->where('status', StorefrontDraft::BLOQUEADO)->whereNotNull('order_id')->count(),
            'pay_reached' => $made()->whereIn('payment', StorefrontDraft::PAY_REACHED)->count(),
            'pay_left' => $left()->whereIn('payment', StorefrontDraft::PAY_REACHED)->count(),
            'pay_left_ordered' => $left()->whereIn('payment', StorefrontDraft::PAY_REACHED)->whereNotNull('order_id')->count(),
            // (revisión) los que llegaron al pago, tocaron «Confirmar pedido» y no entraron: quedan «bloqueados» (nunca «sin terminar»)
            // y son los que más probablemente pagaron
            'pay_blocked' => $made()->where('status', StorefrontDraft::BLOQUEADO)->whereIn('payment', StorefrontDraft::PAY_REACHED)->count(),
            'pay_blocked_ordered' => $made()->where('status', StorefrontDraft::BLOQUEADO)->whereIn('payment', StorefrontDraft::PAY_REACHED)->whereNotNull('order_id')->count()];
    }

    /** Un código nuevo que no exista. */
    private function newCode(): string
    {
        do {
            $code = StorefrontRules::draftCode();
        } while (StorefrontDraft::where('code', $code)->exists());

        return $code;
    }

    /** "k7p2qx9mha" → "K7P2QX9MHA"; lo que no parece un código → null. */
    private static function code(mixed $code): ?string
    {
        $c = strtoupper(trim(is_string($code) ? $code : ''));

        return preg_match('/^[A-Z0-9]{6,12}$/', $c) ? $c : null;
    }

    private static function cut(mixed $v, int $max): ?string
    {
        $v = trim(is_scalar($v) ? (string) $v : '');

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}

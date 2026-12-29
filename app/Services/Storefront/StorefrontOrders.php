<?php

namespace App\Services\Storefront;

use App\Constants\OrderStatus;
use App\Events\OrderUpdated;
use App\Jobs\AnalyzePaymentReceipt;
use App\Jobs\SendStorefrontEvent;
use App\Models\City;
use App\Models\Client;
use App\Models\CompanyAccount;
use App\Models\CourierOffice;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderProduct;
use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\ProductVariant;
use App\Models\Province;
use App\Models\Setting;
use App\Models\Status;
use App\Models\StorefrontExtra;
use App\Models\StorefrontOrder;
use App\Services\Assignment\AssignOrderService;
use App\Services\Inventory\StockCheck;
use App\Services\Logistics\Centers;
use App\Services\Orders\OrderIntake;
use App\Services\Orders\OrderSources;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\PayerPhone;
use App\Services\Payments\ReceiptFingerprint;
use App\Support\SchemaCheck;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * `.164`: un pedido de nuestro formulario de la tienda entra al sistema por el mismo camino que uno de Shopify: el cliente
 * por su teléfono, el pedido "Nuevo" (WEB-12) con su tienda, su ciudad y su agencia, el producto con su oferta, de dónde vino
 * (OrderSources), y después la agencia con stock, el webhook de n8n y la vendedora (OrderIntake). El mismo teléfono y
 * producto en 30 minutos es el mismo pedido (no se crea otro); y la compra se le manda a Meta por la API de conversiones.
 *
 * `.168`: si pagó por adelantado, el pedido entra con su pago móvil, la cuenta que vio y la foto del comprobante (que se
 * revisa como siempre); una encomienda sale de la ciudad que eligió el dueño, con la empresa y la oficina donde retira; y
 * a Meta le llega el "pedido hecho" siempre y el Purchase al pedir, salvo en las campañas marcadas "al entregar".
 *
 * `.223`: guarda también la Binance del sistema, para compararla con la tasa de la landing con que pagó por adelantado; y
 * los avisos a Meta del pedido van por la cola (hasta 3 intentos, siempre con el mismo event_id: Meta cuenta uno solo).
 *
 * La venta extra (dueño, 15/12/2026, «apruebo todo»): si el cliente la sumó, se revisa sin caché que siga prendida, que sea la
 * que vio (el producto, las unidades y el precio) y que el mismo almacén tenga las dos cosas. Sin pagar, si no, no entra (se la
 * quitamos y vuelve a tocar el botón); ya pagado entra igual, con un aviso para la vendedora que dice por qué (se agotó, o se
 * dejó de ofrecer), o sin ella si ya no es la que vio. Va como una segunda línea de upsell sin vendedora (upsell_user_id null):
 * no da el $1 de upsell (CommissionService solo paga uno con quien lo agregó) ni le cuenta a la vendedora en «con upsell».
 *
 * El formulario sin terminar (5A, dueño 15/12/2026): el pedido que vuelve con su código (recover, del mismo producto y teléfono)
 * se une a su borrador (draft_id) y, si llega sin las marcas de un anuncio, toma las del borrador para su campaña, su Purchase y
 * «de qué anuncio vino» (no se pierde en «sin campaña»), y sus cookies de Meta si el navegador nuevo no las tiene. Los borradores
 * de esa visita o de ese teléfono se cierran (StorefrontDrafts::ordered), también en un reenvío (el mismo pedido), que no une
 * nada.
 *
 * El chat en las landings (paso 2, dueño 15/12/2026): el pedido guarda de qué lado de «¿Vende más con el chat?» venía la visita
 * (chat_group: on u off; cualquier otra cosa, vacío) y si ese visitante tuvo al menos una respuesta del chat en ese producto
 * (chat_used). Si eso falla, el pedido entra igual (sin lado). Un reenvío no lo cambia.
 *
 * El formulario en 2 pasos (2A, dueño 21/12/2026): el pago por adelantado guarda el teléfono desde donde pagó (payer_phone; si un
 * cargador viejo no lo manda, entra igual). En un reenvío, uno distinto va en la nota del cambio y no pisa el del pago. Nunca va
 * a Meta, a n8n ni al borrador.
 *
 * Nunca «Agotado» (dueño, 22/12/2026): cómo le llega al cliente y de qué ciudad sale lo decide route(), una sola vez por pedido y
 * con el stock sin caché, con la regla de la página (StorefrontRules::deliveryMode). Sin stock donde le sirva, el pedido al
 * recibir entra igual y OrderIntake lo pasa a «Sin Stock»; si en otra ciudad que manda encomiendas sí hay, uno a domicilio no
 * entra: la página le ofrece la encomienda y él la acepta. Nunca se le cambia la forma de pago.
 */
class StorefrontOrders
{
    /** Lo que el cliente no puede corregir (el formulario lo dice tal cual). */
    public const LIMIT_PHONE = 'Con este WhatsApp ya tenemos varios pedidos de hoy. Si quieres agregar otro, escríbenos en el chat de tu pedido y te ayudamos.';

    public const LIMIT_DAY = 'En este momento no podemos recibir tu pedido. Inténtalo de nuevo más tarde, por favor.';

    /**
     * Píxel B (D2; plan del pago anticipado, Paso P): otro envío del mismo teléfono y producto se está guardando (el candado está
     * tomado). El servidor contesta 409 con este texto y la página espera y vuelve a enviar: nunca pasa a Releasit, porque el
     * pedido ya entró o está entrando. LOCK_WAIT: cuántos segundos espera el candado antes de contestar eso (una prueba lo acorta).
     */
    public const SAVING = 'Ya estamos guardando tu pedido. Espera unos segundos, no cierres la página.';

    public static int $lockWait = 8;

    /** Píxel B: cuánto dura el candado de un pedido (antes 20 s; con n8n lento, guardar y avisar puede pasar de eso). */
    public const LOCK_SECONDS = 60;

    /** Píxel B: la marca de que los eventos a Meta (CAPI) de ese pedido ya se encolaron (+ el id de storefront_orders). */
    public const CAPI_QUEUED = 'tienda-capi-encolado:';

    /** .242 (tienda-4): la línea de la nota de un reenvío que trajo la foto de un pago (el recuadro de la vendedora la busca). */
    public const RECEIPT_CHANGE = 'mandó la foto de un comprobante de pago (está en los comprobantes del pedido)';
    /** El formulario en 2 pasos (2A): la línea de la nota de un reenvío con otro teléfono desde donde pagó (sin el número). */
    public const PAYER_CHANGE = 'cambió el teléfono desde donde pagó';

    public function __construct(private OrderSources $sources, private OrderIntake $intake, private StorefrontDrafts $drafts)
    {
    }

    /**
     * ¿Ya entró el pedido de este teléfono y producto (el mismo pedido, 30 minutos) con esta misma foto? Lo pregunta la puerta del
     * comprobante (ReceiptGate) antes de decir que no.
     */
    public function alreadyIn(Product $product, string $phone, string $photo): bool
    {
        $orders = StorefrontOrder::with('order')->where('phone_last10', StorefrontRules::last10((string) StorefrontRules::phone($phone)))->where('product_id', $product->id)
            ->where('created_at', '>=', now()->subMinutes(StorefrontRules::SAME_ORDER_MINUTES))->get()->pluck('order')->filter();
        $fingerprints = app(ReceiptFingerprint::class);
        $sha = hash('sha256', $photo);

        return $orders->contains(fn ($o) => $o->paymentReceipts()->get()->contains(fn ($r) => $fingerprints->ensure($r)->file_sha256 === $sha));
    }

    /**
     * @param array{offer: ?int, variant: ?int, name: string, phone: string, city: ?int, address: ?string, reference: ?string, express: bool,
     *     rate: mixed, visitor: ?string, landing: ?string, referrer: ?string, page: ?string, fbp: ?string, fbc: ?string,
     *     payment?: string, account?: ?int, receipt?: ?array{bytes: string, ext: string},
     *     courier?: ?array{company: string, office_id: ?int, office_text: ?string, state: string, recipient_name: string, recipient_id: string, recipient_phone: string},
     *     help?: bool, from_city?: ?int, extra?: bool, extra_id?: ?int, extra_units?: ?int, extra_usd?: ?float, recover?: ?string, payer_phone?: ?string, seen_total?: ?float} $in
     * @param array{ip: ?string, ua: ?string} $meta
     * @return array{order: Order, storefront: StorefrontOrder, duplicate: bool, changed?: bool, payment?: string}
     */
    public function place(Product $product, array $in, array $meta): array
    {
        // El formulario por tienda: el pedido entra en la tienda de su producto, con su horario
        $s = StorefrontCatalog::settingsFor($product);
        $phone = StorefrontRules::phone($in['phone']) ?? throw new RuntimeException('phone');
        $last10 = StorefrontRules::last10($phone);

        return $this->locked("tienda-pedido:{$last10}:{$product->id}", function () use ($product, $in, $meta, $s, $phone, $last10) {
            // El mismo pedido: un doble toque o el cliente que lo vuelve a mandar (también si el primero ya se canceló)
            $before = StorefrontOrder::with('order')->where('phone_last10', $last10)->where('product_id', $product->id)->whereNotNull('order_id')
                ->where('created_at', '>=', now()->subMinutes(StorefrontRules::SAME_ORDER_MINUTES))->latest('id')->first();
            if ($before && $before->order) {
                // Píxel B: si el primero se guardó pero sus eventos a Meta no llegaron a la cola (un error después de guardar),
                // el reenvío los encola (el mismo event_id: Meta cuenta uno)
                $this->capiEvents($before);
                // El formulario sin terminar (5A): un borrador de ese teléfono que haya quedado abierto mientras el primero entraba
                // se cierra con ese pedido (un reenvío no une nada: el borrador de su código ya quedó unido en el primero)
                try {
                    $this->drafts->ordered($before, $before->order, null, is_scalar($in['visitor'] ?? null) ? (string) $in['visitor'] : null, $last10);
                } catch (\Throwable $e) {
                    report($e);
                }
                // .242 (tienda-4; dueño, 14/12/2026): si trae algo distinto (la foto de su pago, otra oferta, otro lugar u
                // otra forma de pago), lo nuevo no se pierde: la foto queda en el pedido y la vendedora ve qué cambió
                $payment = (string) ($in['payment'] ?? (!empty($in['courier']) ? StorefrontOrder::PREPAID : StorefrontOrder::COD));
                $changes = StorefrontRules::changes($this->asItWas($product, $before), $this->asItIs($product, $in, $payment));
                // El formulario en 2 pasos (2A): otro teléfono desde donde pagó va en la nota del cambio; el del pago no se pisa. La
                // línea no lleva el número (la nota la reciben también el repartidor y el operador, y la descripción va al asistente):
                // el número queda aparte en el registro y solo se le muestra a quien puede verlo (changesOf)
                if (($payer = $this->payerChange($before->order, $in['payer_phone'] ?? null)) !== null) {
                    $changes[] = self::PAYER_CHANGE;
                }
                $receipt = $this->newReceipt($before->order, $in['receipt'] ?? null);
                if ($changes === [] && $receipt === null) {
                    OrderActivityLog::create(['order_id' => $before->order_id, 'action' => 'storefront_repeat',
                        'description' => 'El cliente volvió a enviar el formulario de la tienda: es el mismo pedido.']);

                    return ['order' => $before->order, 'storefront' => $before, 'duplicate' => true, 'changed' => false];
                }
                // Lo mismo que su último reenvío, sin foto nueva: con mala señal el reenvío entró pero la respuesta no llegó y el
                // cliente toca otra vez (o la página reintenta sola). Ya está anotado: no se repite la nota (y lee el mismo texto)
                if ($receipt === null && $changes === $this->lastChanges($before->order) && ($payer['phone'] ?? null) === $this->lastPayer($before->order)) {
                    OrderActivityLog::create(['order_id' => $before->order_id, 'action' => 'storefront_repeat',
                        'description' => 'El cliente volvió a enviar el formulario de la tienda con los mismos cambios de antes: es el mismo pedido.']);

                    return ['order' => $before->order, 'storefront' => $before, 'duplicate' => true, 'changed' => true, 'payment' => $payment];
                }
                $this->keepChanges($before, $changes, $receipt, $payment, $payer);

                return ['order' => $before->order, 'storefront' => $before, 'duplicate' => true, 'changed' => true, 'payment' => $payment];
            }
            $this->limits($last10, $s);
            // .172: ¿todavía hay? Otro cliente pudo llevarse lo último mientras este llenaba el formulario. Si no ha pagado, no
            // entra; si ya pagó, entra igual con el aviso para la vendedora. .242 (negocio-1): un producto «En testeo» que
            // se paga al recibir (a domicilio) entra igual, sin aviso: OrderIntake::finish lo pasa a «Sin Stock», como uno de Releasit
            // Nunca «Agotado»: la ciudad de donde sale se decide aquí y la usa todo el pedido
            $route = $this->route($product, $in, $s);
            if ($route['short'] !== null) {
                if (($in['payment'] ?? null) !== StorefrontOrder::PREPAID || $route['city'] === 0) {
                    throw new StorefrontNoStock($route['short']);
                }
                // las encomiendas se apagaron mientras pagaba: no es que se agotó
                $in[!empty($in['courier']) && !StorefrontCatalog::courierOn($s) ? 'courier_off' : 'sold_out'] = $route['short'];
            }
            $in = ['no_stock' => $route['no_stock'], 'ship_city' => $route['city'], 'lives_in' => $route['lives_in'], 'pick_sender' => $route['pick_sender']] + $in;
            // La venta extra: ¿todavía se puede y la tiene el mismo almacén que lleva el pedido?
            if (!empty($in['extra'])) {
                $in = $this->checkExtra($product, $in);
            }

            // El formulario sin terminar (5A): si volvió con su código, el pedido se une a su borrador y, si llega sin las marcas
            // del anuncio, toma las del borrador (antes de calcular su campaña: así también su Purchase sigue a su campaña)
            $draft = $this->drafts->recovering($product, $in['recover'] ?? null, $last10);
            if ($draft !== null) {
                $in = ['draft' => $draft] + StorefrontDrafts::withCampaign($in, $draft);
            }

            // .168/.171: su producto (o su campaña) dice cuándo sale su Purchase; y si la tienda está cerrada, el cliente lo sabe
            $campaign = PurchaseModes::campaignOf($in['landing'] ?? null, $in['page'] ?? null);
            $mode = StorefrontRules::purchaseMode($campaign, PurchaseModes::ranges(), today()->toDateString(), (int) $product->id);
            $closed = $s['shop_id'] !== null && !app(AssignOrderService::class)->isBusinessOpen($s['shop_id']);

            [$order, $front] = DB::transaction(fn () => $this->create($product, $in, $meta, $s, $phone, $last10, $mode, $closed));
            $this->afterwards($order, $front, $in);

            return ['order' => $order, 'storefront' => $front, 'duplicate' => false];
        });
    }

    /**
     * Píxel B (D2): el candado del pedido (ese teléfono y ese producto), tomado aparte. Si sigue tomado toda la espera
     * ($lockWait), StorefrontSaving (el controlador contesta 409 «ya lo estamos guardando»); un candado que se agote más adentro
     * sigue siendo un error, nunca un 409 sin pedido. Dura LOCK_SECONDS, más que un pedido con n8n lento; y la transacción de
     * create() se cierra antes de afterwards() (una prueba lo fija): aunque venciera, el reenvío encuentra el pedido guardado y
     * contesta «repetido».
     */
    private function locked(string $name, \Closure $work): array
    {
        $lock = Cache::lock($name, self::LOCK_SECONDS);
        try {
            $lock->block(self::$lockWait);
        } catch (LockTimeoutException) {
            throw new StorefrontSaving(self::SAVING);
        }
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * El formulario en 2 pasos (2A, pregunta 9 del dueño): ¿este pedido entraría ahora? Lo mismo que mira place() antes de crear
     * el pedido, sin crear ni guardar nada: los topes (3 pedidos por teléfono en 24 horas y el del día: StorefrontLimit) y si
     * todavía hay (StorefrontNoStock, salvo el producto «En testeo» pagado al recibir, que entra igual). Así el cliente que va a
     * pagar por adelantado se entera antes de pagar, no después. La venta extra no se revisa aquí (al confirmar, place() la
     * revisa como siempre).
     *
     * Para no contarle a un extraño nada de un número (la ruta es pública): no mira si ese teléfono ya pidió en los últimos 30
     * minutos (un reenvío lo resuelve la página sin volver a revisar: paso 2B), y los dos topes responden lo mismo (LIMIT_DAY),
     * así no se distingue «este número ya hizo 3 pedidos» de «hoy no se reciben más».
     *
     * @param array{phone: string, city: ?int, offer: ?int, variant: ?int, courier: mixed, payment: string} $in
     */
    public function check(Product $product, array $in): void
    {
        $s = StorefrontCatalog::settings();
        $last10 = StorefrontRules::last10(StorefrontRules::phone($in['phone']) ?? throw new RuntimeException('phone'));
        try {
            $this->limits($last10, $s);
        } catch (StorefrontLimit $e) {
            // al cliente, el mismo texto para los dos topes; el de verdad queda adentro (previous) para el G1 del M1a
            throw new StorefrontLimit(self::LIMIT_DAY, 0, $e);
        }
        if (($short = $this->route($product, $in, $s)['short']) !== null) {
            throw new StorefrontNoStock($short);
        }
    }

    /** Los topes: 3 pedidos por teléfono en 24 horas y el tope del día (los usan place() y check()). */
    private function limits(string $last10, array $s): void
    {
        if (StorefrontOrder::where('phone_last10', $last10)->where('created_at', '>=', now()->subDay())->count() >= StorefrontRules::PHONE_DAY_MAX) {
            throw new StorefrontLimit(self::LIMIT_PHONE);
        }
        if (StorefrontOrder::where('created_at', '>=', today())->count() >= $s['daily_max']) {
            throw new StorefrontLimit(self::LIMIT_DAY);
        }
    }

    /**
     * De qué ciudad sale este pedido y si hoy es una opción válida, con el stock sin caché. La usan el pedido (place), que se queda
     * con esa ciudad, y la revisión antes de pagar (check).
     *  - city: la del cliente; en una encomienda, la que elige bestOrigin (con la venta extra, primero la que tiene las dos cosas en
     *    un mismo almacén) o, si ninguna alcanza, la de siempre.
     *  - short: null si vale; si no, la ciudad que no alcanza (la del cliente, o la de siempre de las encomiendas). A domicilio vale
     *    si su ciudad alcanza. Si no alcanza, solo al recibir, y solo si tampoco hay cómo mandárselo por encomienda (nunca
     *    «Agotado», dueño, 22/12/2026) o si el producto está «En testeo» (.242, negocio-1). Con «Nunca decir «Agotado»» apagado,
     *    lo de antes: sin stock en su ciudad no vale (salvo «En testeo» al recibir).
     *  - lives_in: la ciudad con delivery del cliente de una encomienda (from_city) y si ahí no había, para el registro.
     *  - no_stock: entra al recibir sin que haya donde le sirva: queda en «Sin Stock» (OrderIntake).
     *  - pick_sender: si el pedido nace con la agencia de esa ciudad que tiene el stock (sender) o como antes.
     *
     * @return array{city: int, short: ?string, lives_in: ?array{id: int, empty: bool}, no_stock: bool, pick_sender: bool}
     */
    private function route(Product $product, array $in, array $s): array
    {
        $courier = !empty($in['courier']);
        $testing = StorefrontCatalog::sellsWithoutStock((int) $product->id, $s);
        $never = $s['never_sold_out'] && !$testing;
        $origins = $courier || $never ? StorefrontCatalog::courierOrigins($s) : [];
        $home = $courier ? null : (int) $in['city'];
        $from = $courier && $s['never_sold_out'] && !empty($in['from_city']) ? (int) $in['from_city'] : null;
        $offer = $in['offer'] ? ProductOffer::where('product_id', $product->id)->where('is_active', true)->find($in['offer']) : null;
        $units = $offer?->units ?? 1;
        $variant = $in['variant'] ?? null;
        $reader = app(StorefrontStock::class);
        $stock = $reader->byCity((int) $product->id, [...array_filter([$home, $from]), ...$origins], true);
        $withExtra = null;
        if ($courier && !empty($in['extra']) && ($row = StorefrontExtra::where('product_id', $product->id)->first())) {
            $sold = array_values(array_diff($origins, StorefrontCatalog::notSoldIn((int) $row->extra_product_id)));
            $withExtra = $reader->byCityWith((int) $product->id, (int) $row->extra_product_id, (int) $row->units, $sold, true);
        }
        ['mode' => $mode, 'city' => $city] = StorefrontRules::deliveryMode($home, $units, $variant, $stock, $origins, $withExtra);
        $cod = ($in['payment'] ?? StorefrontOrder::COD) === StorefrontOrder::COD;
        $valid = $courier ? $mode === StorefrontRules::MODE_COURIER
            : $mode === StorefrontRules::MODE_HOME || ($mode === StorefrontRules::MODE_HOME_NO_STOCK && $cod && ($never || $testing));
        $always = (int) $s['courier_origin_city_id'];

        return ['city' => $courier ? ($city ?? ($always ?: (int) $from)) : $home, 'short' => $valid ? null : (string) City::whereKey($home ?? $always)->value('name'),
            'lives_in' => $from !== null ? ['id' => $from, 'empty' => !StorefrontRules::canDeliver($stock[$from] ?? null, $units, $variant)] : null,
            'no_stock' => $never && !$courier && $mode === StorefrontRules::MODE_HOME_NO_STOCK,
            'pick_sender' => $s['never_sold_out'] && ($courier || !$testing)];
    }

    /**
     * Nunca «Agotado»: con qué agencia (o con qué centro logístico) nace el pedido en la ciudad de donde sale, para que OrderIntake
     * lo ponga en el estado correcto. StorefrontStock cuenta todas las agencias activas y el centro de la ciudad, pero el alta mira
     * solo la agencia principal (o el almacén principal del sistema, si la ciudad no tiene): sin esto, un pedido con stock en otra
     * agencia fuera de su horario quedaría en «Sin Stock», y uno sin stock podría quedar «Nuevo».
     *
     * El centro, si tiene todo el pedido o si nadie lo tiene (sin agencia y con su almacén, como al reubicar un pedido:
     * OrderRelocation); si no, la agencia que lo tiene (la principal primero y después la de más %, como AgencyRouter::provisional);
     * sin stock, la principal si sigue activa. Al despachar, el reparto de siempre vuelve a elegir (AgencyRouter::pick).
     *
     * @param list<array{0: int, 1: ?int, 2: int}> $lines producto, talla y cuántos
     * @return array{agency_id: ?int, warehouse_id?: int}
     */
    private function sender(City $city, array $lines): array
    {
        $center = app(Centers::class)->forCity((int) $city->id);
        $centerWarehouse = $center?->warehouse_id ? (int) $center->warehouse_id : null;
        $agencies = DB::table('city_agency')->join('users', 'users.id', '=', 'city_agency.agency_id')->where('city_agency.city_id', $city->id)
            ->where('city_agency.is_active', true)->whereNull('users.deactivated_at')->orderBy('city_agency.agency_id')->get(['city_agency.*'])
            ->sortByDesc(fn ($r) => (int) $r->agency_id === (int) $city->agency_id ? INF : (float) ($r->weight ?? 0))->pluck('agency_id')->map(fn ($v) => (int) $v)->values();
        $warehouses = DB::table('warehouses')->whereIn('user_id', $agencies->all() ?: [0])->where('is_active', true)->orderByDesc('id')->pluck('id', 'user_id')
            ->map(fn ($v) => (int) $v)->all();
        $checks = app(StockCheck::class)->inWarehouses(new Order(), array_values(array_unique([...array_filter([$centerWarehouse]), ...array_values($warehouses)])),
            collect($lines)->map(fn ($l, $i) => ['id' => $i + 1, 'product_id' => $l[0], 'variant_id' => $l[1], 'quantity' => $l[2]]));
        $has = fn (?int $warehouse) => $warehouse !== null && ($checks[$warehouse]['ok'] ?? false);
        $agency = $agencies->first(fn (int $id) => $has($warehouses[$id] ?? null));
        if ($centerWarehouse !== null && ($has($centerWarehouse) || $agency === null)) {
            return ['agency_id' => null, 'warehouse_id' => $centerWarehouse];
        }

        return ['agency_id' => $agency ?? $agencies->first() ?? $city->agency_id];
    }

    /**
     * La venta extra que sumó el cliente, revisada sin caché: la misma que vio (el producto, extra_id, y sus unidades y su precio,
     * extra_units y extra_usd: el dueño pudo cambiar cualquiera mientras llenaba), prendida y todavía sin quedar por debajo del
     * costo (se ofrece), y vendida en esa ciudad y en un mismo almacén con la oferta y la talla elegidas (hay). Si va, $in lleva
     * la fila y el producto. Si no: sin pagar, no entra (StorefrontNoStock con su nombre). Ya pagado: sin ella si ya no es la que
     * vio (no se sabe a qué precio la pagó); si no, entra igual con el aviso de por qué: que se agotó (salvo si ya se agotó el
     * principal: ese aviso basta) o, si había, que se dejó de ofrecer.
     */
    private function checkExtra(Product $product, array $in): array
    {
        $cityId = (int) $in['ship_city']; // la ciudad de donde sale, la misma del pedido (route)
        $row = StorefrontExtra::where('product_id', $product->id)->first();
        $extra = $row ? Product::find($row->extra_product_id) : null;
        $same = $extra !== null && (empty($in['extra_id']) || (int) $in['extra_id'] === (int) $extra->id);
        $seen = $same && StorefrontRules::sameExtra($in['extra_units'] ?? null, $in['extra_usd'] ?? null, $row->units,
            StorefrontRules::offerUsd((float) $extra->price, $row->units, $row->discount_pct));
        $offer = $in['offer'] ? ProductOffer::where('product_id', $product->id)->where('is_active', true)->find($in['offer']) : null;
        $offered = $seen && $row->is_active && StorefrontCatalog::extraProblem($product, $extra, $row->discount_pct) === null;
        $stocked = $seen && !in_array($cityId, StorefrontCatalog::notSoldIn((int) $extra->id), true)
            && StorefrontRules::canDeliver(app(StorefrontStock::class)->byCityWith((int) $product->id, (int) $extra->id, $row->units, [$cityId], true)[$cityId] ?? null,
                $offer?->units ?? 1, $in['variant'] ?? null);
        if ($offered && $stocked) {
            return ['extra_row' => $row, 'extra_product' => $extra] + $in;
        }
        $city = (string) City::whereKey($cityId)->value('name');
        // el nombre solo si es el producto que vio (la página tiene el suyo): esta respuesta es pública
        if (($in['payment'] ?? null) !== StorefrontOrder::PREPAID) {
            throw new StorefrontNoStock($city, $same ? StorefrontCatalog::nameOf($extra) : '');
        }
        if (!$seen) {
            $was = !empty($in['extra_id']) ? Product::find((int) $in['extra_id']) : null;

            return ['extra_changed' => $was ? StorefrontCatalog::nameOf($was) : 'la que vio'] + $in;
        }
        $why = !$stocked ? (empty($in['sold_out']) ? ['extra_sold_out' => $city] : []) : ['extra_off' => true];

        return ['extra_row' => $row, 'extra_product' => $extra] + $why + $in;
    }

    /**
     * .242 (tienda-4): los cuatro datos del primer envío, para StorefrontRules::changes. Si el dueño volvió a guardar las
     * ofertas, la de antes ya no tiene su número: se busca la de las mismas unidades.
     */
    private function asItWas(Product $product, StorefrontOrder $before): array
    {
        $order = $before->order;
        $offer = $before->offer_id ? ProductOffer::where('product_id', $product->id)->find($before->offer_id) : null;
        $offer ??= ProductOffer::where('product_id', $product->id)->where('units', (int) $before->units)->orderByDesc('is_active')->orderBy('position')->first();
        $size = $before->variant_id ? (ProductVariant::whereKey($before->variant_id)->value('title') ?? OrderProduct::where('order_id', $order->id)->value('size'))
            : OrderProduct::where('order_id', $order->id)->value('size');
        $place = $order->courier_shipment ? "encomienda {$order->courier_company}: retira en {$order->courier_office}" : City::whereKey($before->city_id)->value('name');

        $extra = $before->extra_product_id ? Product::find($before->extra_product_id) : null;

        return ['units' => (int) $before->units, 'offer' => StorefrontRules::offerTitle($offer?->title, (int) $before->units, $this->upperName($product)),
            'size' => $size ?: null, 'place' => $place, 'address' => null, 'payment' => (string) $before->payment,
            'extra' => $extra ? StorefrontCatalog::nameOf($extra) : null];
    }

    /** .242 (tienda-4): los mismos cuatro datos del envío de ahora (una oferta que ya no existe no se compara). */
    private function asItIs(Product $product, array $in, string $payment): array
    {
        $offer = !empty($in['offer']) ? ProductOffer::where('product_id', $product->id)->find($in['offer']) : null;
        $units = $offer ? (int) $offer->units : (empty($in['offer']) ? 1 : null);
        $courier = $in['courier'] ?? null;
        $place = $courier ? "encomienda {$courier['company']}: retira en {$this->office($courier)}" : City::whereKey($in['city'])->value('name');

        // la venta extra que marcó esta vez: la que vio (o, si no la mandó, la de hoy)
        $extraId = !empty($in['extra']) ? ((int) ($in['extra_id'] ?? 0) ?: StorefrontExtra::where('product_id', $product->id)->value('extra_product_id')) : null;
        $extra = $extraId ? Product::find($extraId) : null;

        return ['units' => $units, 'offer' => $units !== null ? StorefrontRules::offerTitle($offer?->title, $units, $this->upperName($product)) : null,
            'size' => !empty($in['variant']) ? ProductVariant::whereKey($in['variant'])->value('title') : null, 'place' => $place,
            'address' => $courier ? null : ($in['address'] ?? null), 'payment' => $payment, 'extra' => $extra ? StorefrontCatalog::nameOf($extra) : null];
    }

    private function upperName(Product $product): string
    {
        return mb_strtoupper((string) ($product->showable_name ?: $product->title));
    }

    /**
     * .242 (tienda-4): la foto del comprobante del reenvío, si es otra (la misma foto no se guarda dos veces en el pedido;
     * los comprobantes viejos sin huella la calculan aquí, como al subir uno en el pedido).
     *
     * @param ?array{bytes: string, ext: string} $receipt
     * @return ?array{bytes: string, ext: string, sha: string}
     */
    private function newReceipt(Order $order, ?array $receipt): ?array
    {
        if (!$receipt) {
            return null;
        }
        $sha = hash('sha256', $receipt['bytes']);
        $fingerprints = app(ReceiptFingerprint::class);
        $seen = $order->paymentReceipts()->get()->contains(fn ($r) => $fingerprints->ensure($r)->file_sha256 === $sha);

        return $seen ? null : $receipt + ['sha' => $sha];
    }

    /**
     * El formulario en 2 pasos (2A; tienda › regla 23): en un reenvío, el teléfono desde donde dice que pagó, si es otro que el
     * que ya tiene su pago móvil (o si el pedido no tiene ninguno): {phone: el nuevo, was: el del pago o null}; si no, null.
     * Nunca pisa el del pago: la vendedora lo confirma con el cliente. Va en la nota como PAYER_CHANGE (sin el número) y los
     * números quedan aparte en el registro (keepChanges), que solo se muestran a quien puede ver el teléfono del pago (changesOf).
     *
     * @return ?array{phone: string, was: ?string}
     */
    private function payerChange(Order $order, ?string $phone): ?array
    {
        if ($phone === null || $phone === '') {
            return null;
        }
        $was = PayerPhone::stored()
            ? $order->payments()->where('method', PaymentAccounts::METHOD)->whereNotNull('payer_phone')->orderBy('id')->value('payer_phone')
            : null;
        if ($was !== null && StorefrontRules::last10((string) $was) === StorefrontRules::last10($phone)) {
            return null;
        }

        return ['phone' => $phone, 'was' => $was !== null ? (string) $was : null];
    }

    /**
     * .242 (tienda-4; dueño, 14/12/2026): lo nuevo de un reenvío se guarda sin cambiar el pedido. La foto va solo a los
     * comprobantes del pedido (y se revisa como cualquiera): no llena orders.payment_receipt, el candado de «Entregado» (la agencia
     * sigue subiendo su foto del cobro), ni registra el pago, ni pone «Ya pagó» (salvo en una encomienda con los pagos ya anotados
     * completos por la vendedora: era lo único que le faltaba, 28/12/2026). La nota dice qué cambió y la vendedora la ve
     * arriba del pedido (changesOf). Nada a Meta ni a n8n, y no se revisa el stock. En un pedido a domicilio que en el reenvío
     * pagó por pago móvil, la nota le pide a la vendedora avisarle a la agencia que no cobre: a domicilio no hay «Ya pagó»
     * (dinero › regla 22) y, si registra el pago móvil, la agencia y el repartidor ven los datos para cobrarle.
     *
     * @param list<string> $changes
     * @param ?array{bytes: string, ext: string, sha: string} $receipt
     * @param ?array{phone: string, was: ?string} $payer el formulario en 2 pasos (2A): otro teléfono desde donde pagó (payerChange)
     */
    private function keepChanges(StorefrontOrder $before, array $changes, ?array $receipt, string $payment, ?array $payer = null): void
    {
        $order = $before->order;
        $send = OrderActivityLog::where('order_id', $order->id)->where('action', 'storefront_changed')->count() + 2;
        $row = null;
        if ($receipt) {
            $path = 'payment_receipts/' . Str::random(40) . '.' . $receipt['ext'];
            Storage::disk('public')->put($path, $receipt['bytes']);
            $row = $order->paymentReceipts()->create(['path' => $path, 'original_name' => "comprobante-{$order->name}-{$send}.{$receipt['ext']}"]);
            $row->forceFill(['file_sha256' => $receipt['sha']])->saveQuietly();
            AnalyzePaymentReceipt::forReceipt($row);
            $changes[] = self::RECEIPT_CHANGE;
            if ($order->courier_shipment) {
                rescue(function () use ($order) {
                    $fresh = $order->fresh();
                    if (\App\Services\Orders\DeliveryCase::syncPrepaid($fresh, (float) $fresh->payments()->sum('amount')) !== null) {
                        event(new \App\Events\OrderUpdated($fresh->fresh('payments')));
                    }
                });
            }
        }
        $minutes = (int) floor(abs($before->created_at->diffInMinutes(now())));
        $when = match (true) { $minutes < 1 => 'enseguida', $minutes === 1 => 'al minuto', default => "a los {$minutes} minutos" };
        $warning = !$order->courier_shipment && !$order->prepaid_at && $payment === StorefrontOrder::PREPAID;
        OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_changed',
            'description' => "El cliente volvió a enviar el formulario {$when} con cambios: " . implode('; ', $changes) . '. '
                . 'El pedido no se cambió solo: confírmalo con el cliente por WhatsApp y corrígelo si hace falta.'
                . ($warning ? ' Ojo: es a domicilio y aquí no se puede marcar «Ya pagó» (si registras el pago móvil, la agencia y el repartidor ven los datos'
                    . ' para cobrarle): avísale a la agencia por el chat del pedido que no le cobre.' : ''),
            'properties' => ['minutes' => $minutes, 'changes' => $changes, 'receipt_id' => $row?->id, 'warning' => $warning]
                + ($payer !== null ? ['payer_phone' => $payer['phone'], 'payer_was' => $payer['was']] : [])]);
    }

    /**
     * .242 (tienda-4): lo que cambió en el último reenvío anotado del pedido, sin la línea de la foto (null si no hay
     * ninguno), para no anotar dos veces el mismo reenvío.
     *
     * @return ?list<string>
     */
    private function lastChanges(Order $order): ?array
    {
        $last = OrderActivityLog::where('order_id', $order->id)->where('action', 'storefront_changed')->latest('id')->first(['properties']);

        return $last ? array_values(array_diff(array_map('strval', (array) ($last->properties['changes'] ?? [])), [self::RECEIPT_CHANGE])) : null;
    }

    /** El formulario en 2 pasos (2A): el teléfono desde donde pagó del último reenvío anotado (null si no trajo otro). */
    private function lastPayer(Order $order): ?string
    {
        $last = OrderActivityLog::where('order_id', $order->id)->where('action', 'storefront_changed')->latest('id')->first(['properties']);
        $phone = $last?->properties['payer_phone'] ?? null;

        return is_string($phone) && $phone !== '' ? $phone : null;
    }

    /**
     * .242 (tienda-4): las fotos que el cliente mandó al reenviar el formulario. No abren el candado de «Entregado»: al
     * borrar otro comprobante del pedido, orders.payment_receipt no pasa a una de ellas (OrderController::deletePaymentReceipt).
     *
     * @return list<int>
     */
    public static function resentReceiptIds(Order $order): array
    {
        return OrderActivityLog::where('order_id', $order->id)->where('action', 'storefront_changed')->get(['properties'])
            ->map(fn ($l) => (int) ($l->properties['receipt_id'] ?? 0))->filter()->values()->all();
    }

    /** La venta extra: el producto que el cliente sumó en el formulario a este pedido, o null. */
    public static function extraOf(int $orderId): ?int
    {
        $id = StorefrontOrder::where('order_id', $orderId)->value('extra_product_id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * La venta extra: si esta línea es la que sumó el cliente en el formulario (un upsell sin vendedora de ese producto), para
     * que la ventana del pedido diga «La sumó el cliente en el formulario». Si la vendedora la quita y la vuelve a agregar, ya
     * es suya (tiene quién la agregó).
     */
    public static function addedByClient(OrderProduct $line, ?int $extraProductId): bool
    {
        return (bool) $line->is_upsell && $line->upsell_user_id === null && $extraProductId !== null && (int) $line->product_id === $extraProductId;
    }

    /**
     * .242 (tienda-4): los reenvíos con cambios de un pedido, para el recuadro «El cliente volvió a enviar el formulario»
     * (vendedora, gerente, admin y master; la agencia no). El formulario en 2 pasos (2A): el teléfono nuevo desde donde pagó (y el
     * que tenía el pago) solo va si $viewer puede ver el teléfono del pago (Payments\PayerPhone); a los demás les llega solo la
     * línea «cambió el teléfono desde donde pagó», sin el número.
     *
     * @return list<array{at: ?string, minutes: int, changes: list<string>, warning: bool, payer_phone?: ?string, payer_was?: ?string}>
     */
    public static function changesOf(Order $order, ?\App\Models\User $viewer = null): array
    {
        $reveal = PayerPhone::canSee($viewer);

        return OrderActivityLog::where('order_id', $order->id)->where('action', 'storefront_changed')->orderBy('id')->get(['created_at', 'properties'])
            ->map(fn ($l) => ['at' => $l->created_at?->toDateTimeString(), 'minutes' => (int) ($l->properties['minutes'] ?? 0),
                'changes' => array_values(array_map('strval', (array) ($l->properties['changes'] ?? []))), 'warning' => (bool) ($l->properties['warning'] ?? false)]
                + ($reveal && !empty($l->properties['payer_phone'])
                    ? ['payer_phone' => (string) $l->properties['payer_phone'], 'payer_was' => $l->properties['payer_was'] ?? null] : []))
            ->all();
    }

    private function create(Product $product, array $in, array $meta, array $s, string $phone, string $last10, string $mode, bool $closed): array
    {
        $courier = $in['courier'] ?? null;
        // .169: una encomienda se paga ahora (pago móvil) o con una asesora
        $payment = $in['payment'] ?? ($courier ? StorefrontOrder::PREPAID : StorefrontOrder::COD);
        $prepaid = $payment === StorefrontOrder::PREPAID;
        // Una encomienda sale de una ciudad que manda encomiendas (su agencia y su stock: route); el cliente retira en su oficina
        $city = City::findOrFail($in['ship_city']);
        $offer = $in['offer'] ? ProductOffer::where('product_id', $product->id)->where('is_active', true)->findOrFail($in['offer']) : null;
        $variant = $in['variant'] ? ProductVariant::where('product_id', $product->id)->where('is_active', true)->findOrFail($in['variant']) : null;
        // .223: la Binance del sistema de este momento queda en el pedido, para compararla con la de la landing (PrepaidState::rateHold)
        $system = (float) Setting::get('rate_binance_usd', 0);
        $rate = StorefrontRules::rate($in['rate'], $system);
        $units = $offer?->units ?? 1;
        $productUsd = StorefrontRules::offerUsd((float) $product->price, $units, (float) ($offer?->discount_pct ?? 0));
        $express = !$courier && $in['express'] && $s['express_usd'] > 0 ? (float) $s['express_usd'] : null;
        // La venta extra: su precio con su descuento, como el de una oferta
        $extraRow = $in['extra_row'] ?? null;
        $extraProduct = $in['extra_product'] ?? null;
        $extraUsd = $extraRow ? StorefrontRules::offerUsd((float) $extraProduct->price, $extraRow->units, $extraRow->discount_pct) : null;
        $totalUsd = round($productUsd + ($express ?? 0) + ($extraUsd ?? 0), 2);
        $office = $courier ? $this->office($courier) : null;

        $front = StorefrontOrder::create([
            'product_id' => $product->id, 'offer_id' => $offer?->id, 'variant_id' => $variant?->id, 'units' => $units, 'phone_last10' => $last10,
            'city_id' => $city->id, 'total_usd' => $totalUsd,
            'total_bs' => $rate !== null ? StorefrontRules::bs($productUsd, $rate) + ($express !== null ? StorefrontRules::bs($express, $rate) : 0)
                + ($extraUsd !== null ? StorefrontRules::bs($extraUsd, $rate) : 0) : null,
            'rate' => $rate, 'system_rate' => $system, 'express_fee' => $express, 'event_id' => 'tmp-' . bin2hex(random_bytes(8)),
            'visitor_id' => self::cut($in['visitor'] ?? null, 40), 'landing_url' => self::cut($in['landing'] ?? null, 500),
            'referrer' => self::cut($in['referrer'] ?? null, 500), 'page_url' => self::cut($in['page'] ?? null, 500),
            'fbp' => self::cut($in['fbp'] ?? null, 120), 'fbc' => self::cut($in['fbc'] ?? null, 255),
            'ip' => self::cut($meta['ip'] ?? null, 45), 'user_agent' => self::cut($meta['ua'] ?? null, 255),
            'payment' => $payment, 'after_hours' => $closed,
            // pidió ayuda porque su foto no era un comprobante: todavía no ha pagado, su compra le llega a Meta al entregar
            'purchase_mode' => !empty($in['help']) ? 'delivery' : $mode,
            'extra_product_id' => $extraProduct?->id, 'extra_units' => $extraRow?->units, 'extra_usd' => $extraUsd,
        ] + (!empty($in['draft']) ? ['draft_id' => $in['draft']->id] : []) // el formulario sin terminar: el borrador con el que volvió
            + self::chat($product, $in));
        $n = (int) $front->id;
        $front->forceFill(['event_id' => StorefrontRules::eventId($n)])->save();

        // El cliente, por los últimos 10 dígitos de su teléfono (como un pedido de Shopify). En una encomienda, su "dirección"
        // es la oficina donde retira
        [$first, $last] = StorefrontRules::splitName($in['name']);
        $address = $courier
            ? ['first_name' => $first, 'last_name' => $last, 'province' => $courier['state'], 'city' => $courier['state'], 'address1' => mb_substr("Retira en {$office}", 0, 250),
                'address2' => null, 'country_name' => 'Venezuela']
            : ['first_name' => $first, 'last_name' => $last, 'province' => $city->name, 'city' => $city->name, 'address1' => $in['address'] ?: null,
                'address2' => $in['reference'] ?: null, 'country_name' => 'Venezuela'];
        $client = Client::where('phone', 'like', "%{$last10}")->orderBy('id')->first();
        if ($client) {
            // Con asesora y sin dirección, la que ya tenía se queda
            $client->update($address['address1'] === null ? array_diff_key($address, ['address1' => 1, 'address2' => 1]) : $address);
        } else {
            $client = Client::create($address + ['phone' => $phone, 'customer_id' => StorefrontRules::orderId($n), 'customer_number' => StorefrontRules::orderName($n)]);
        }

        // Nunca «Agotado»: la agencia de esa ciudad que tiene el pedido (apagado o en testeo a domicilio, la principal, como antes)
        $sender = !empty($in['pick_sender']) ? $this->sender($city, [[(int) $product->id, $variant ? (int) $variant->id : null, (int) $units],
            ...($extraRow ? [[(int) $extraProduct->id, null, (int) $extraRow->units]] : [])]) : ['agency_id' => $city->agency_id];
        $name = StorefrontRules::orderName($n);
        $order = OrderIntake::deferring(fn () => Order::create([
            'order_id' => StorefrontRules::orderId($n), 'name' => $name, 'order_number' => $name, 'currency' => 'USD',
            'current_total_price' => $totalUsd, 'processed_at' => now(), 'client_id' => $client->id, 'shop_id' => $s['shop_id'],
            'city_id' => $city->id, 'province_id' => Province::where('name', $city->name)->value('id'),
            'status_id' => Status::where('description', OrderStatus::NUEVO)->value('id') ?? 1, 'express_fee' => $express,
        ] + ['agency_id' => $sender['agency_id']] + ($prepaid ? ['prepaid_at' => now(), 'cash_received' => $totalUsd, 'change_amount' => 0] : [])
          + ($courier ? ['courier_shipment' => true, 'courier_recipient_name' => $courier['recipient_name'], 'courier_recipient_id_number' => $courier['recipient_id'],
              'courier_recipient_phone' => $courier['recipient_phone'], 'courier_company' => $courier['company'], 'courier_office' => $office]
              + (isset($in['lives_in']['id']) && SchemaCheck::hasColumn('orders', 'courier_from_city_id') ? ['courier_from_city_id' => (int) $in['lives_in']['id']] : []) : [])));
        // El almacén del centro logístico (sin él, el alta miraría el almacén principal del sistema)
        if (isset($sender['warehouse_id'])) {
            $order->forceFill(['warehouse_id' => $sender['warehouse_id']])->saveQuietly();
        }
        // La oficina donde el motorizado deja el paquete (la del dueño por empresa); si no está, la pone la vendedora (.112). Es de la
        // ciudad de siempre: si la encomienda sale de otra, también la pone la vendedora
        if ($courier && (int) $city->id === (int) $s['courier_origin_city_id'] && ($dropoff = $s['courier_dropoff'][$courier['company']] ?? '') !== '') {
            $order->forceFill(['location' => $dropoff])->saveQuietly();
        }

        $title = (string) ($product->showable_name ?: $product->title);
        OrderProduct::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'variant_id' => $variant?->id, 'product_number' => $product->product_id,
            'name' => $product->name, 'title' => $product->title, 'showable_name' => $variant ? "{$title} - {$variant->title}" : $product->showable_name,
            'price' => round($productUsd / $units, 2), 'quantity' => $units, 'image' => $product->image,
            'size' => $variant?->title,
        ]);
        // El Delivery Express va en el total, como el de Releasit, sin avisarle a la vendedora ni a la agencia (dueño, 19/11)
        OrderActivityLog::create(['order_id' => $order->id, 'action' => 'created', 'description' => 'Pedido del formulario de la tienda.']);
        // La venta extra: una segunda línea, upsell sin vendedora (no da el $1 de upsell ni le cuenta en «con upsell»)
        if ($extraRow) {
            OrderProduct::create([
                'order_id' => $order->id, 'product_id' => $extraProduct->id, 'product_number' => $extraProduct->product_id, 'name' => $extraProduct->name,
                'title' => $extraProduct->title, 'showable_name' => $extraProduct->showable_name, 'price' => round($extraUsd / $extraRow->units, 2),
                'quantity' => $extraRow->units, 'image' => $extraProduct->image, 'is_upsell' => true, 'upsell_user_id' => null,
            ]);
            OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_extra',
                'description' => 'El cliente sumó en el formulario: ' . StorefrontCatalog::nameOf($extraProduct) . " ×{$extraRow->units} (venta extra, sin comisión)."]);
        }
        if ($prepaid) {
            $this->prepay($order, $totalUsd, $rate, $in['account'] ?? null, $in['receipt'] ?? null, $name, $in['payer_phone'] ?? null);
            // El formulario en 2 pasos (2B, revisión): volvió del banco con la página recargada y el monto ya era otro (la tasa o la
            // oferta cambiaron). Su comprobante puede ser del monto que vio: que el equipo lo sepa antes de validar el pago
            $seen = isset($in['seen_total']) && is_numeric($in['seen_total']) ? (int) round((float) $in['seen_total']) : null;
            if ($seen !== null && $seen > 0 && $front->total_bs !== null && $seen !== (int) $front->total_bs) {
                OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_amount_seen',
                    'description' => 'Antes de pagar, el cliente vio ' . StorefrontRules::bsText($seen) . ' y el pedido es de '
                        . StorefrontRules::bsText((int) $front->total_bs) . ': revisa que su comprobante cubra el total.']);
            }
        }
        if ($courier) {
            OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_courier',
                'description' => "Encomienda por {$courier['company']}: retira en {$office}. Sale de {$city->name}." . self::livesIn($in['lives_in'] ?? null),
                // su ciudad: ahí cuenta en los números (courier_from_city_id), porque la trajo la campaña de esa ciudad
                'properties' => ['from_city_id' => $in['lives_in']['id'] ?? null, 'ship_city_id' => (int) $city->id]]);
        }
        if (!empty($in['courier_off'])) {
            OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_sold_out',
                'description' => 'Las encomiendas se apagaron mientras el cliente pagaba: mándale igual la suya o devuélvele el pago.']);
        }
        if (!empty($in['sold_out'])) {
            OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_sold_out',
                'description' => "Se agotó en {$in['sold_out']} mientras el cliente pagaba: ofrécele esperar o devuélvele el pago."]);
        }
        if (!empty($in['extra_sold_out']) && $extraRow) {
            OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_sold_out',
                'description' => 'Se agotó ' . StorefrontCatalog::nameOf($extraProduct) . " en {$in['extra_sold_out']} mientras el cliente pagaba: ofrécele esperar o devuélvele esa parte."]);
        }
        if (!empty($in['extra_off']) && $extraRow) {
            OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_extra_off',
                'description' => 'El cliente pagó también ' . StorefrontCatalog::nameOf($extraProduct) . " ×{$extraRow->units}, pero esa venta extra se dejó de ofrecer"
                    . ' mientras pagaba (se apagó o quedó por debajo del costo). Entra igual porque ya la pagó.']);
        }
        if (!empty($in['extra_changed'])) {
            OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_extra_changed',
                'description' => "El cliente marcó también la venta extra ({$in['extra_changed']}), pero cambió mientras pagaba y no se agregó: revisa su comprobante y devuélvele esa parte si la pagó."]);
        }
        if ($payment === StorefrontOrder::ADVISOR) {
            OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_advisor', 'description' => !empty($in['help'])
                ? 'El cliente no pudo subir su comprobante (mandó fotos que no lo eran) y pidió ayuda de una asesora. Pregúntale primero si ya pagó: si pagó, pídele la captura; si no, ayúdalo a hacer el pago móvil.'
                : ($courier
                ? 'Encomienda: el cliente quiere hacer el pago móvil con una asesora. Escríbele para cobrarle y confirmar el envío.'
                : 'El cliente quiere hablar con una asesora antes de confirmar su pedido.')]);
        }
        $front->forceFill(['order_id' => $order->id])->save();

        return [$order, $front];
    }

    /**
     * `.168`: el pago por adelantado: su pago móvil por el total (con la tasa de la landing: los Bs que vio), la cuenta que vio
     * y la foto del comprobante, que se revisa como cualquier otra (y pasa a la conciliación). El formulario en 2 pasos (2A): y el
     * teléfono desde donde pagó, si lo mandó (escondido de entrada: Payments\PayerPhone).
     *
     * @param ?array{bytes: string, ext: string} $receipt
     */
    private function prepay(Order $order, float $totalUsd, ?float $rate, ?int $accountId, ?array $receipt, string $name, ?string $payerPhone = null): void
    {
        $rates = \App\Models\Currency::whereHas('status', fn ($q) => $q->where('description', 'Activo'))->get()->keyBy('description');
        $order->payments()->create(['method' => PaymentAccounts::METHOD, 'amount' => $totalUsd, 'rate' => $rate,
            'usd_rate' => $rates->get('bcv_usd')?->value, 'eur_rate' => $rates->get('bcv_eur')?->value, 'binance_usd_rate' => $rates->get('binance_usd')?->value]
            + ($payerPhone !== null && PayerPhone::stored() ? ['payer_phone' => $payerPhone] : []));
        $accounts = app(PaymentAccounts::class);
        $account = $accountId ? CompanyAccount::where('method', PaymentAccounts::KIND)->where('is_active', true)->find($accountId) : null;
        $account ? $accounts->change($order, $account, null) : $accounts->ensure($order);
        if ($receipt) {
            $path = 'payment_receipts/' . Str::random(40) . '.' . $receipt['ext'];
            Storage::disk('public')->put($path, $receipt['bytes']);
            $row = $order->paymentReceipts()->create(['path' => $path, 'original_name' => "comprobante-{$name}.{$receipt['ext']}"]);
            $order->forceFill(['payment_receipt' => $path])->saveQuietly();
            AnalyzePaymentReceipt::forReceipt($row);
        }
        OrderActivityLog::create(['order_id' => $order->id, 'action' => 'storefront_prepaid',
            'description' => 'Pagó por adelantado por pago móvil desde el formulario de la tienda (el comprobante está en el pedido). No se le cobra al entregar.']);
    }

    /** Nunca «Agotado»: para el registro del pedido, que el cliente de esta encomienda vive en una ciudad con delivery (y por qué no va a domicilio). */
    private static function livesIn(?array $from): string
    {
        $name = $from !== null ? (string) City::whereKey($from['id'])->value('name') : '';
        if ($name === '') {
            return '';
        }

        return $from['empty'] ? " El cliente está en {$name}: ahí no había, va por encomienda." : " El cliente está en {$name}.";
    }

    /** La oficina donde retira, como queda escrita en la orden (la de la lista o la que escribió el cliente). */
    private function office(array $courier): string
    {
        $office = !empty($courier['office_id']) ? CourierOffice::where('company', $courier['company'])->where('is_active', true)->find($courier['office_id']) : null;

        return $office ? $office->label() : mb_substr("{$courier['company']} (la escribió el cliente): " . trim((string) $courier['office_text']) . ", {$courier['state']}", 0, 300);
    }

    /** Lo que sigue a un pedido de Shopify; si algo falla, el pedido queda guardado igual. */
    private function afterwards(Order $order, StorefrontOrder $front, array $in): void
    {
        // El formulario sin terminar (5A): su borrador queda unido y los de esa visita o ese teléfono se cierran
        try {
            $this->drafts->ordered($front, $order, $in['draft'] ?? null, is_scalar($in['visitor'] ?? null) ? (string) $in['visitor'] : null, (string) $front->phone_last10);
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $this->sources->record($order, StorefrontRules::sourcePayload($in['landing'] ?? null, $in['referrer'] ?? null, $in['page'] ?? null));
        } catch (\Throwable $e) {
            report($e);
        }
        $this->intake->finish($order, !empty($in['no_stock']));
        try {
            event(new OrderUpdated($order->fresh()));
        } catch (\Throwable $e) {
            report($e);
        }
        $this->capiEvents($front);
    }

    /**
     * .168: el "pedido hecho" siempre; el Purchase ahora, salvo en una campaña "al entregar" sin pago adelantado. .223: por la
     * cola, como el Purchase al entregar: hasta 3 intentos, siempre con el mismo event_id. Píxel B: un error al encolar no
     * tumba la respuesta (el pedido ya está guardado); queda la marca de que se encolaron (CAPI_QUEUED) y, sin ella, el reenvío
     * del mismo pedido lo vuelve a intentar mientras Meta no tenga el "pedido hecho".
     */
    private function capiEvents(StorefrontOrder $front): void
    {
        $key = self::CAPI_QUEUED . $front->id;
        if ($front->placed_capi_status !== null || Cache::has($key) || StorefrontCatalog::capiToken(StorefrontCatalog::settingsForOrder($front)) === null) {
            return;
        }
        rescue(function () use ($front, $key) {
            SendStorefrontEvent::dispatch($front->id, MetaCapi::PLACED);
            if (StorefrontRules::purchaseNow($front->purchase_mode, $front->payment)) {
                SendStorefrontEvent::dispatch($front->id);
            }
            Cache::put($key, true, now()->addDay());
        }, null, true);
    }

    /**
     * El mensaje de WhatsApp de este pedido con los códigos de Releasit, y su enlace. `.168`: según cómo pagó.
     *
     * @return array{message: string, link: ?string}
     */
    public static function whatsapp(Order $order, array $settings, string $payment = StorefrontOrder::COD): array
    {
        $order->loadMissing(['client', 'products']);
        $c = $order->client;
        $lines = $order->products;
        $template = match (true) {
            (bool) $order->courier_shipment && $payment === StorefrontOrder::PREPAID => $settings['whatsapp_message_courier'],
            $payment === StorefrontOrder::PREPAID => $settings['whatsapp_message_prepaid'],
            $payment === StorefrontOrder::ADVISOR => $settings['whatsapp_message_advisor'],
            default => $settings['whatsapp_message'],
        };
        $message = StorefrontRules::whatsappMessage($template, self::vars($order) + [
            'order_number' => (string) $order->name, 'order_total' => number_format((float) $order->current_total_price, 2, ',', '.'),
            'product_title' => (string) ($lines->first()->showable_name ?? $lines->first()->title ?? ''), 'product_quantity' => (string) $lines->sum('quantity'),
            'products_summary_with_quantity' => $lines->map(fn ($l) => ($l->showable_name ?: $l->title) . ' x' . $l->quantity)->implode(', '),
            'phone' => (string) ($c->phone ?? ''), 'address' => (string) ($c->address1 ?? ''), 'address2' => (string) ($c->address2 ?? ''),
            'province' => (string) ($c->province ?? ''),
        ]);

        return ['message' => $message, 'link' => StorefrontRules::waLink($settings['whatsapp_number'], $message)];
    }

    /** Los códigos que usan también los mensajes que le escribe el sistema al cliente. @return array<string, string> */
    public static function vars(Order $order): array
    {
        $order->loadMissing('client');

        return ['first_name' => trim((string) ($order->client->first_name ?? '')), 'last_name' => (string) ($order->client->last_name ?? ''),
            'order_id' => (string) $order->name, 'courier' => (string) ($order->courier_company ?? '')];
    }

    /**
     * El chat en las landings: de qué lado venía la visita (on u off; otra cosa, vacío) y si ese visitante tuvo al menos una
     * respuesta del chat en ese producto (cualquiera menos «la IA falló»). Sin las columnas o si algo falla, nada (el pedido
     * entra igual). Un cargador de antes no manda nada: sin lado y sin chat.
     *
     * @return array{chat_group?: ?string, chat_used?: bool}
     */
    private static function chat(Product $product, array $in): array
    {
        $group = in_array($in['chat_group'] ?? null, ['on', 'off'], true) ? $in['chat_group'] : null;
        $visitor = is_string($in['chat_visitor'] ?? null) && preg_match('/^[A-Za-z0-9-]{8,40}$/', $in['chat_visitor']) ? $in['chat_visitor'] : null;
        if ($group === null && $visitor === null) {
            return [];
        }
        $used = $visitor !== null && (bool) rescue(fn () => \App\Models\StoreChatConversation::where('visitor', $visitor)->where('product_id', $product->id)
            ->where('source', \App\Models\StoreChatConversation::STORE)
            ->whereHas('messages', fn ($q) => $q->where('status', '<>', \App\Models\StoreChatMessage::FAILED))->exists(), false, false);

        return ['chat_group' => $group, 'chat_used' => $used];
    }

    private static function cut(?string $v, int $max): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}

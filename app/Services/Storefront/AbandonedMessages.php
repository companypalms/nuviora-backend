<?php

namespace App\Services\Storefront;

use App\Models\City;
use App\Models\Client;
use App\Models\InventoryAuditLog;
use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\StorefrontDraft;
use App\Models\StorefrontOrder;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WhatsappMessage;
use App\Models\WhatsappOptOut;
use App\Models\WhatsappTemplate;
use App\Services\Agencies\WorkingHours;
use App\Services\Business\Holidays;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\ConversationBucketService;
use App\Services\WebhookService;
use App\Services\WhatsAppService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El formulario sin terminar, la 5B: n8n le escribe (dueño, 15/12/2026: «si abandona el formulario, quiero que le enviemos
 * automatizaciones para tratar de recuperarlo»; ficha guias/trabajo/proyectos-1512/5-formulario-abandonado.md, con sus
 * respuestas: sin casilla de permiso, máximo 2 mensajes, un grupo sin mensajes de 1 de cada 5 hasta juntar 50, y después de la
 * 2A y la 2B). n8n decide CUÁNDO (el horario, los feriados, las esperas: el flujo «formulario sin terminar»); el sistema decide
 * SI, y lo vuelve a mirar al mandar: aunque n8n se equivoque, no sale.
 *
 * - Al quedar «sin terminar» (tienda:sin-terminar): si «Escribirle por WhatsApp (n8n)» está prendido y a ese cliente se le puede
 *   escribir, le toca el grupo sin mensajes (1 de cada 5, hasta juntar 50) o el aviso a n8n (`storefront.abandoned`, solo con el
 *   código: sin nombre ni teléfono).
 * - «¿Puedo?» (can): no sale, y la tanda termina, si ya pidió, tiene un pedido abierto, escribió por WhatsApp (o habló con una
 *   vendedora en las últimas 24 horas), dijo «No, gracias» (o tiene el marketing bloqueado), ya se le mandó ese mensaje (o los
 *   2, o el 1 no salió, o el 1 salió hoy, o su teléfono ya tuvo su tanda en 7 días, o hoy le llegó otra plantilla de marketing),
 *   no hay stock para su ciudad (con «Nunca decir «Agotado»»: no se le puede llevar ni mandar), el formulario ya no está prendido, tocó «Confirmar pedido» y no entró, pasaron más de 3 días,
 *   está apagado (o lo frenó el freno), se llegó al tope del día, la plantilla no está «Activa» en Meta, o (al mandar) es
 *   domingo, feriado o fuera de horario; y el grupo sin mensajes no recibe nada.
 * - Los mensajes: las plantillas de Meta formulario_sin_terminar_1 y _2 (Marketing, Español), con «Terminar mi pedido» (el
 *   enlace con su código) y «No, gracias». Sin montos, sin dólares ni la tasa, sin decir quién contesta (ni IA ni «una
 *   asesora») y sin urgencia inventada. Tampoco dicen cómo se paga: a quien hoy le toca una encomienda pagada antes no se le
 *   promete pagar al recibir (se lo dice el formulario al volver).
 * - «No, gracias» para todo: ese teléfono no recibe nunca más estos mensajes, el chat no va a «Atención» y no se le busca
 *   vendedora (ni ahora ni al abrir). Lo mismo con el marketing bloqueado (131050).
 * - El freno: si en los últimos 50 con mensaje hay 10 o más «No, gracias», o la nota del número en Meta baja de verde, se apaga
 *   solo y sale en «Tu día».
 * - La tarjeta: los números del grupo sin mensajes y del que recibe, cada mensaje, el costo y el veredicto.
 */
final class AbandonedMessages
{
    /** Pregunta 2 del dueño, (A): máximo 2 mensajes (a los 20–30 minutos y el siguiente día de trabajo). */
    public const MAX_MESSAGES = 2;

    /** Ninguno sale después de 3 días de que se fue. */
    public const EXPIRE_HOURS = 72;

    /** Una tanda cada 7 días por teléfono. */
    public const PHONE_DAYS = 7;

    /** «Habló con una vendedora en las últimas 24 horas». */
    public const AGENT_HOURS = 24;

    /** Pregunta 3 del dueño, (A): 1 de cada 5 no recibe nada, hasta juntar 50; después, a todos. */
    public const CONTROL_EVERY = 5;

    public const CONTROL_TARGET = 50;

    /** El freno: 10 «No, gracias» (o marketing bloqueado) en los últimos 50 con mensaje. */
    public const BRAKE_WINDOW = 50;

    public const BRAKE_OPT_OUTS = 10;

    /** La nota del número en Meta se lee una vez por hora. */
    public const QUALITY_MINUTES = 60;

    public const QUALITY_KEY = 'storefront:abandoned:quality';

    /** Proyecto 3 (el chat de las landings): si ese día le salió esta plantilla de marketing, este mensaje no sale. */
    public const OTHER_MARKETING = ['duda_del_chat'];

    public const BUTTON_URL = 'Terminar mi pedido';

    public const BUTTON_NO = 'No, gracias';

    /** Lo que trae el botón «No, gracias» de vuelta: NO_GRACIAS:{código}. */
    public const NO_PREFIX = 'NO_GRACIAS:';

    /**
     * Las 2 plantillas, con el texto exacto que el dueño crea en Meta (WhatsApp Manager › Plantillas de mensajes › Crear
     * plantilla; categoría «Marketing», idioma «Español (es)»). {{1}} = su primer nombre y {{2}} = el producto. Botones, en este
     * orden: «Visitar sitio web» dinámico «Terminar mi pedido» con https://api.nuviora.cloud/tienda/volver/{{1}} (el código), y
     * «Respuesta rápida» «No, gracias». En el chat queda el texto que tiene Meta; si no se pudo leer, este.
     */
    public const TEMPLATES = [
        1 => ['name' => 'formulario_sin_terminar_1', 'when' => 'Entre 20 y 30 minutos después de que se fue (de noche, el domingo o un feriado: al abrir).',
            'text' => "¡Hola {{1}}! 👋 Tu pedido de {{2}} quedó sin terminar.\n\nGuardamos tus datos: toca «Terminar mi pedido» y lo completas en un momento.\n\n¿Te quedó alguna duda? Respóndenos por aquí y te ayudamos con gusto. 😊"],
        2 => ['name' => 'formulario_sin_terminar_2', 'when' => 'El siguiente día de trabajo, 2 horas después de abrir (con 8:00 a 19:00, a las 10:00).',
            'text' => "¡Hola de nuevo, {{1}}! ☀️ Te escribimos por tu pedido de {{2}}, que quedó sin terminar.\n\nSi todavía lo quieres, tus datos siguen guardados: toca «Terminar mi pedido».\n\nY si prefieres que te ayudemos, respóndenos por aquí. 💙"],
    ];

    /** El enlace del botón «Terminar mi pedido» (el ejemplo que pide Meta lleva un código de 10). */
    public const BACK_URL = 'https://api.nuviora.cloud/tienda/volver/{{1}}';

    /** Por qué no sale (lo que ve n8n en «Executions» y la tarjeta). */
    public const REASONS = [
        'no_existe' => 'el sistema no tiene ese formulario',
        'abierto' => 'todavía está escribiendo',
        'ya_pidio' => 'ya pidió',
        'pedido_abierto' => 'tiene un pedido abierto (lo atiende su vendedora)',
        'escribio' => 'escribió por WhatsApp o habló con una vendedora',
        'no_quiere' => 'tocó «No, gracias» o tiene el marketing bloqueado',
        'ya_enviado' => 'ese mensaje ya salió',
        'sin_primero' => 'el primer mensaje no salió: el segundo dice «de nuevo»',
        'mismo_dia' => 'el primer mensaje salió hoy: nunca 2 el mismo día',
        'tanda_reciente' => 'a ese teléfono ya le escribimos por otro formulario en los últimos 7 días',
        'otra_plantilla_hoy' => 'hoy ya le llegó otra plantilla de marketing',
        'sin_stock' => 'no hay stock para su ciudad',
        'formulario_apagado' => 'el formulario (o «Guardar el formulario sin terminar») ya no está prendido para ese producto',
        'bloqueado' => 'tocó «Confirmar pedido» y no entró: necesita ayuda, no un recordatorio',
        'sin_whatsapp' => 'ese número no tiene WhatsApp',
        'vencido' => 'pasaron más de 3 días',
        'apagado' => '«Escribirle por WhatsApp (n8n)» está apagado',
        'freno' => 'el freno lo apagó solo',
        'tope_del_dia' => 'se llegó al tope de mensajes del día',
        'plantilla_inactiva' => 'la plantilla no está «Activa» en Meta',
        'meta_sin_respuesta' => 'Meta no contestó si la plantilla está activa (se puede volver a intentar)',
        'fuera_de_horario' => 'es domingo, feriado o fuera de horario',
        'control' => 'le tocó el grupo sin mensajes (para comparar)',
        'otro_telefono' => 'el teléfono no es el del formulario',
        'plantilla_desconocida' => 'esa no es una plantilla del formulario sin terminar',
        'falta_borrador' => 'falta el código del formulario («borrador»): estas plantillas solo salen si el sistema dice que sí',
    ];

    /** Después de cuánto, un avisado en horario sin su mensaje 1 quiere decir que n8n no está mandando (y hasta cuándo se mira). */
    public const STUCK_MINUTES = 60;

    public const STUCK_HOURS = 6;

    public function __construct(private ClientTemplates $templates)
    {
    }

    public static function settings(): array
    {
        return StorefrontCatalog::settings();
    }

    /** formulario_sin_terminar_2 → 2; otra → null. */
    public static function numberOf(?string $template): ?int
    {
        foreach (self::TEMPLATES as $n => $t) {
            if ($template === $t['name']) {
                return $n;
            }
        }

        return null;
    }

    public static function isTemplate(?string $name): bool
    {
        return self::numberOf($name) !== null;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_column(self::TEMPLATES, 'name');
    }

    /**
     * Si lo que pide n8n en /send es una de estas 2 plantillas, como sea que venga escrita: su nombre, con espacios o mayúsculas,
     * o la etiqueta del panel (las mismas 3 formas con las que /send busca la plantilla). Sin «borrador», no sale.
     */
    public static function isOwnTemplate(?string $name): bool
    {
        $name = trim((string) $name);
        if ($name === '') {
            return false;
        }
        $normalized = strtolower(str_replace(' ', '_', $name));
        if (self::isTemplate($name) || self::isTemplate($normalized)) {
            return true;
        }
        $found = WhatsappTemplate::where('name', $normalized)->orWhere('name', $name)->orWhere('label', $name)->pluck('name')->all();

        return array_intersect($found, self::names()) !== [];
    }

    /** Si hay una integración activa con el evento «Formulario sin terminar» en «Webhooks (n8n)» (sin ella, n8n no se entera). */
    public static function connected(): bool
    {
        return Webhook::where('event_type', 'storefront.abandoned')->where('is_active', true)->exists();
    }

    // ── Al quedar «sin terminar» ───────────────────────────────────────────────────────────────────────────────────────

    /**
     * Recién marcado «sin terminar» (tienda:sin-terminar): si «Escribirle por WhatsApp (n8n)» está prendido y se le puede
     * escribir, le toca el grupo sin mensajes o el aviso a n8n. Apagado, sin la integración en «Webhooks (n8n)», o si no se le
     * puede escribir: nada (no entra a ningún grupo: así los dos grupos son de clientes a los que se les podía escribir y el
     * grupo con mensaje no se llena de avisos que nadie recibió). Devuelve «control», «avisado» o null.
     */
    public function onAbandoned(StorefrontDraft $d): ?string
    {
        if (!self::settings()['abandoned_whatsapp_on'] || !self::connected() || $this->why($d, 1, 'notice') !== null) {
            return null;
        }
        if ($this->drawControl($d)) {
            $d->forceFill(['status' => StorefrontDraft::CONTROL])->save();

            return 'control';
        }
        app(WebhookService::class)->trigger('storefront.abandoned', [
            'codigo' => $d->code,
            'producto' => self::productName($d),
            'abandonado_at' => $d->abandoned_at?->toDateTimeString(),
        ]);
        $d->forceFill(['notified_at' => now()])->save();

        return 'avisado';
    }

    /**
     * 1 de cada 5 por su código, mientras el grupo sin mensajes tenga menos de 50 y esté prendido. Una persona está en un solo
     * grupo: si a su teléfono ya se le avisó a n8n por otro formulario en los últimos 7 días (ya está en el grupo con mensaje),
     * este no entra al grupo sin mensajes.
     */
    public function drawControl(StorefrontDraft $d): bool
    {
        return self::settings()['abandoned_control'] && crc32((string) $d->code) % self::CONTROL_EVERY === 0
            && StorefrontDraft::where('status', StorefrontDraft::CONTROL)->count() < self::CONTROL_TARGET
            && !($d->phone_last10 !== null && StorefrontDraft::where('phone_last10', $d->phone_last10)->whereKeyNot($d->id)
                ->where('notified_at', '>=', now()->subDays(self::PHONE_DAYS))->exists());
    }

    /** Si su teléfono está en el grupo sin mensajes por otro formulario de los últimos 7 días (entonces este tampoco recibe nada). */
    private function phoneInControl(StorefrontDraft $d): bool
    {
        return $d->phone_last10 !== null && StorefrontDraft::where('phone_last10', $d->phone_last10)->whereKeyNot($d->id)
            ->where('status', StorefrontDraft::CONTROL)->where('abandoned_at', '>=', now()->subDays(self::PHONE_DAYS))->exists();
    }

    // ── ¿Puedo? ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Si se le puede mandar el mensaje n. $atSend: desde send() (el último momento: también el horario, los domingos y los
     * feriados).
     *
     * @return array{ok: bool, reason: ?string, text: ?string}
     */
    public function can(StorefrontDraft $d, int $n, bool $atSend = false): array
    {
        $why = $this->why($d, $n, $atSend ? 'send' : 'ask');

        return ['ok' => $why === null, 'reason' => $why, 'text' => $why !== null ? (self::REASONS[$why] ?? $why) : null];
    }

    /**
     * El primer motivo por el que no sale (en el orden de la ficha), o null. $mode: «notice» (al quedar sin terminar: solo lo
     * del cliente y el interruptor), «ask» (lo que pregunta n8n: todo menos el horario) o «send» (todo).
     */
    private function why(StorefrontDraft $d, int $n, string $mode): ?string
    {
        $s = self::settings();
        $last10 = (string) $d->phone_last10;
        if ($d->status === StorefrontDraft::ABIERTO) {
            return 'abierto';
        }
        // 1. ya pidió (por cualquier lado, desde que empezó el formulario)
        if ($d->order_id !== null || in_array($d->status, [StorefrontDraft::PIDIO, StorefrontDraft::RECUPERADO], true)
            || ($last10 !== '' && $this->orderedSince($last10, $d->created_at))) {
            return 'ya_pidio';
        }
        // 2. tiene un pedido abierto
        $clients = $last10 !== '' ? Client::where('phone', 'like', "%{$last10}")->pluck('id')->all() : [];
        if ($clients !== [] && DB::table('orders')->join('statuses', 'statuses.id', '=', 'orders.status_id')->whereIn('orders.client_id', $clients)
            ->whereNotIn('statuses.description', ['Entregado', 'Cancelado', 'Rechazado'])->exists()) {
            return 'pedido_abierto';
        }
        // 4 antes que 3: el que tocó «No, gracias» también «escribió», y lo que pesa es que no quiere (nunca más, aunque deje
        // otro formulario)
        if ($d->status === StorefrontDraft::NO_QUIERE || ($last10 !== '' && WhatsappOptOut::where('phone_last10', $last10)->exists())) {
            return 'no_quiere';
        }
        // 3. escribió por WhatsApp desde que empezó el formulario, o habló con una vendedora en las últimas 24 horas
        if ($d->status === StorefrontDraft::CONTESTO || ($clients !== [] && WhatsappMessage::whereIn('client_id', $clients)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('is_from_client', true)->where('sent_at', '>=', $d->created_at))
                ->orWhere(fn ($q) => $q->where('is_from_client', false)->where('message_type', WhatsappMessage::TYPE_AGENT)
                    ->where('sent_at', '>=', now()->subHours(self::AGENT_HOURS))))->exists())) {
            return 'escribio';
        }
        // 5. ya se le mandó (y el tope por cliente)
        if ($why = $this->perClient($d, $n, $clients)) {
            return $why;
        }
        // 6. no hay stock para su ciudad (un producto en testeo con «dejar pedir igual» sí puede)
        if (!$this->hasStock($d, $s)) {
            return 'sin_stock';
        }
        // 7. el formulario ya no está prendido para ese producto
        if (!$s['abandoned_on'] || !app(StorefrontCatalog::class)->enabledFor(Product::find($d->product_id), $s)) {
            return 'formulario_apagado';
        }
        // 8. tocó «Confirmar pedido» y no entró
        if ($d->status === StorefrontDraft::BLOQUEADO) {
            return $d->blocked_reason === StorefrontDraft::NO_WHATSAPP ? 'sin_whatsapp' : 'bloqueado';
        }
        // 9. más de 3 días (o ya se borraron sus datos)
        if ($d->erased_at !== null || $d->phone === null || $d->abandoned_at === null || $d->status === StorefrontDraft::VENCIDO
            || $d->abandoned_at->lt(now()->subHours(self::EXPIRE_HOURS))) {
            return 'vencido';
        }
        // 10. lo del dueño y de Meta
        if (!$s['abandoned_whatsapp_on']) {
            return $s['abandoned_brake'] !== null ? 'freno' : 'apagado';
        }
        if ($mode !== 'notice') {
            if ($this->sentToday() >= $s['abandoned_daily_max']) {
                return 'tope_del_dia';
            }
            $status = $this->templates->status(self::TEMPLATES[$n]['name']);
            if (!$status['active']) {
                return !empty($status['unreachable']) ? 'meta_sin_respuesta' : 'plantilla_inactiva';
            }
            if ($mode === 'send' && !self::workingNow($d, now())) {
                return 'fuera_de_horario';
            }
        }
        // 11. el grupo sin mensajes (él, o su teléfono por otro formulario de los últimos 7 días: una persona, un solo grupo)
        if ($d->status === StorefrontDraft::CONTROL || $this->phoneInControl($d)) {
            return 'control';
        }

        return null;
    }

    /** El tope por cliente: ese mensaje ya salió, ya salieron los 2, el 1 no salió o salió hoy, la tanda de 7 días, otra plantilla hoy. */
    private function perClient(StorefrontDraft $d, int $n, array $clients): ?string
    {
        if ($n < 1 || $n > self::MAX_MESSAGES || $d->sentMessage($n) !== null) {
            return 'ya_enviado';
        }
        if ($n > 1) {
            $prev = $d->sentMessage($n - 1);
            if ($prev === null) {
                return 'sin_primero';
            }
            if (Carbon::parse($prev['at'])->toDateString() === now()->toDateString()) {
                return 'mismo_dia';
            }
        }
        // una tanda cada 7 días por teléfono: otro formulario de ese teléfono que ya recibió mensajes
        $since = now()->subDays(self::PHONE_DAYS);
        $others = StorefrontDraft::where('phone_last10', $d->phone_last10)->whereKeyNot($d->id)->whereNotNull('sent')->where('created_at', '>=', $since)->get(['sent']);
        foreach ($others as $o) {
            foreach ((array) $o->sent as $m) {
                if (isset($m['at']) && Carbon::parse($m['at'])->gte($since)) {
                    return 'tanda_reciente';
                }
            }
        }
        if ($clients !== [] && WhatsappMessage::whereIn('client_id', $clients)->where('is_from_client', false)->whereIn('template_name', self::OTHER_MARKETING)
            ->where('created_at', '>=', now()->startOfDay())->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))->exists()) {
            return 'otra_plantilla_hoy';
        }

        return null;
    }

    /** Si pidió (por el formulario, Shopify, Releasit o a mano) desde ese momento, con ese teléfono. */
    private function orderedSince(string $last10, Carbon $since): bool
    {
        return StorefrontOrder::where('phone_last10', $last10)->whereNotNull('order_id')->where('created_at', '>=', $since)->exists()
            || DB::table('orders as o')->join('clients as c', 'c.id', '=', 'o.client_id')->where('c.phone', 'like', "%{$last10}")
                ->where('o.created_at', '>=', $since)->exists();
    }

    /**
     * Si hay stock para lo que eligió: la oferta más chica (y su talla) en su ciudad o, si eligió el resto del país, en la ciudad
     * de las encomiendas. Sin lugar todavía: en alguna de las ciudades del formulario. Sin caché. Un producto «En testeo» con
     * «Productos en testeo sin stock: dejar pedir igual» sí puede (se testea sin mercancía).
     *
     * Nunca «Agotado» (dueño, 22/12/2026): en una ciudad con delivery siempre puede pedir (a domicilio, por encomienda o, si no
     * hay en ninguna parte, al recibir); el resto del país, si alguna de las ciudades que mandan encomiendas alcanza.
     */
    private function hasStock(StorefrontDraft $d, array $s): bool
    {
        if (StorefrontCatalog::sellsWithoutStock((int) $d->product_id, $s)) {
            return true;
        }
        $units = ProductOffer::where('product_id', $d->product_id)->where('is_active', true)->pluck('units')->map(fn ($u) => (int) $u)->all();
        $min = $units !== [] ? min($units) : 1;
        $cod = array_column(StorefrontCatalog::codCities((int) $d->product_id), 'id');
        if ($s['never_sold_out'] && $d->city_id !== null) {
            return in_array((int) $d->city_id, $cod, true);
        }
        if ($d->city_id !== null) {
            $cities = [(int) $d->city_id];
        } elseif ($d->state !== null) {
            $cities = StorefrontCatalog::courierOrigins($s); // vacío si las encomiendas están apagadas
        } elseif ($s['never_sold_out'] && $cod !== []) {
            return true;
        } else {
            $cities = $s['never_sold_out'] ? StorefrontCatalog::courierOrigins($s) : $cod;
        }
        $stock = app(StorefrontStock::class)->byCity((int) $d->product_id, $cities, true);
        foreach ($cities as $id) {
            if (StorefrontRules::canDeliver($stock[$id] ?? null, $min, $d->variant_id !== null ? (int) $d->variant_id : null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Si ahora se trabaja para ese cliente (secciones/whatsapp-y-n8n › regla 18): el horario del equipo cruzado con el de la
     * agencia de su ciudad (el resto del país: solo el del equipo), nunca un domingo ni un feriado. Como n8n.
     */
    public static function workingNow(StorefrontDraft $d, Carbon $now): bool
    {
        if (self::holiday($now)) {
            return false;
        }
        $window = DeliveryQuestion::windowToday(self::agency($d), $now);
        $hour = $now->hour + $now->minute / 60;

        return $window !== null && $hour >= $window[0] && $hour < $window[1];
    }

    /**
     * Un feriado: la lista común del sistema (App\Services\Business\Holidays, el ajuste «business.holidays» de la `.236`), la
     * misma que n8n tiene escrita a mano (FERIADOS de flujos-n8n/generador/libreria.js).
     */
    public static function holiday(Carbon $now): bool
    {
        return Holidays::isHoliday($now);
    }

    /** La agencia principal de su ciudad (el resto del país: ninguna, vale el horario del equipo). */
    public static function agency(StorefrontDraft $d): ?User
    {
        $agencyId = $d->city_id !== null ? City::whereKey($d->city_id)->value('agency_id') : null;

        return $agencyId ? User::find($agencyId) : null;
    }

    /** Cuántos mensajes salieron hoy (para el tope del día). */
    public function sentToday(): int
    {
        $today = now()->toDateString();
        $n = 0;
        foreach (StorefrontDraft::whereNotNull('sent')->where('abandoned_at', '>=', now()->subHours(self::EXPIRE_HOURS + 24))->get(['sent']) as $d) {
            foreach ((array) $d->sent as $m) {
                $n += isset($m['at']) && Carbon::parse($m['at'])->toDateString() === $today ? 1 : 0;
            }
        }

        return $n;
    }

    // ── Lo que lee n8n y el envío ──────────────────────────────────────────────────────────────────────────────────────

    /** El borrador de un código ("k7p2qx9mha" → "K7P2QX9MHA"), o null. */
    public static function find(mixed $code): ?StorefrontDraft
    {
        $c = strtoupper(trim(is_string($code) ? $code : ''));

        return preg_match('/^[A-Z0-9]{6,12}$/', $c) ? StorefrontDraft::where('code', $c)->first() : null;
    }

    /**
     * Lo que n8n pregunta antes de cada mensaje (GET /api/external/whatsapp/sin-terminar). Las llaves client y agency se llaman
     * como en check-window (así n8n reusa primerNombre, agendaDe y el teléfono). Del cliente, solo su primer nombre y su
     * WhatsApp; nunca la dirección (no se guarda).
     */
    public function forN8n(StorefrontDraft $d, ?int $n = null): array
    {
        $next = null;
        for ($i = 1; $i <= self::MAX_MESSAGES; $i++) {
            if ($d->sentMessage($i) === null) {
                $next = $i;
                break;
            }
        }
        $ask = $n ?? $next ?? self::MAX_MESSAGES;
        $can = $this->can($d, $ask);
        $agency = self::agency($d);

        return [
            'success' => true,
            'codigo' => $d->code,
            'estado' => $d->status,
            'mensaje' => $ask,
            'puede' => $can['ok'],
            'motivo' => $can['reason'],
            'motivo_texto' => $can['text'],
            'siguiente' => $next,
            'mensajes_max' => self::MAX_MESSAGES,
            'plantilla' => self::TEMPLATES[$ask]['name'] ?? null,
            'enviados' => array_values(array_map(fn ($m) => ['plantilla' => $m['template'] ?? null, 'at' => $m['at'] ?? null], (array) ($d->sent ?? []))),
            'abandonado_at' => $d->abandoned_at?->toDateTimeString(),
            'vence_at' => $d->abandoned_at?->copy()->addHours(self::EXPIRE_HOURS)->toDateTimeString(),
            'client' => ['name' => self::firstName($d), 'phone' => $d->phone],
            'producto' => self::productName($d),
            'agency' => $agency ? ['id' => $agency->id, 'schedule' => WorkingHours::weekSchedule($agency)] : null,
        ];
    }

    /**
     * El envío (POST /api/external/whatsapp/send con «borrador»): el sistema tiene la última palabra (también el horario) y arma
     * él mismo la plantilla con los datos del borrador (el nombre, el producto, el código del botón y el «No, gracias»): lo que
     * mande n8n en «template» no cuenta. Nunca crea «Cliente Externo»: el cliente nuevo lleva el nombre que escribió.
     *
     * @return array{0: int, 1: array} [código HTTP, respuesta]
     */
    public function send(string $code, ?string $template, ?string $phone): array
    {
        $d = self::find($code);
        if ($d === null) {
            return [404, ['success' => false, 'motivo' => 'no_existe', 'motivo_texto' => self::REASONS['no_existe']]];
        }
        $n = self::numberOf($template);
        if ($n === null) {
            return [409, ['success' => false, 'motivo' => 'plantilla_desconocida', 'motivo_texto' => self::REASONS['plantilla_desconocida']]];
        }
        if ($phone !== null && trim($phone) !== '' && StorefrontRules::last10($phone) !== (string) $d->phone_last10) {
            return [409, ['success' => false, 'motivo' => 'otro_telefono', 'motivo_texto' => self::REASONS['otro_telefono']]];
        }
        try {
            return Cache::lock(self::lockKey($d), 30)->block(10, fn () => $this->sendNow($d->fresh(), $n));
        } catch (LockTimeoutException) {
            return [409, ['success' => false, 'motivo' => 'ya_enviado', 'motivo_texto' => 'otro envío a este teléfono está en camino']];
        }
    }

    /**
     * El candado del envío es por teléfono, no por formulario: si salen a la vez los de 2 formularios del mismo teléfono, el
     * segundo espera al primero y ve su tanda («tanda_reciente»): nunca 2 mensajes el mismo día.
     */
    public static function lockKey(StorefrontDraft $d): string
    {
        return 'abandoned-send:' . ($d->phone_last10 ?: "borrador-{$d->id}");
    }

    private function sendNow(StorefrontDraft $d, int $n): array
    {
        $can = $this->can($d, $n, true);
        if (!$can['ok']) {
            return [409, ['success' => false, 'motivo' => $can['reason'], 'motivo_texto' => $can['text']]];
        }
        $client = Client::where('phone', 'like', '%' . $d->phone_last10)->first() ?? $this->newClient($d);
        $name = self::TEMPLATES[$n]['name'];
        $params = [self::firstName($d), self::productName($d)];
        $status = $this->templates->status($name);
        $message = WhatsappMessage::create([
            'order_id' => null, 'client_id' => $client->id, 'body' => $this->templates->render($name, $params), 'is_from_client' => false,
            'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'template_name' => $name, 'status' => 'sending', 'sent_at' => now(),
        ]);
        $result = app(WhatsAppService::class)->sendTemplate($d->phone, $name, (string) ($status['language'] ?? 'es'), self::components($d, $params));
        $waId = $result['messages'][0]['id'] ?? null;
        if (!$waId) {
            $fields = WhatsAppService::failureFields($result);
            $message->update(['status' => 'failed'] + $fields);
            $this->onFailure($d, $fields['error_code']);

            return [500, ['success' => false, 'motivo' => 'meta', 'motivo_texto' => $fields['error_reason'], 'error' => $result]];
        }
        $message->update(['message_id' => $waId, 'status' => 'sent']);
        $client->update(['last_interaction_at' => now()]);
        $sent = (array) ($d->sent ?? []);
        $sent[] = ['n' => $n, 'template' => $name, 'message_id' => $message->id, 'wa_id' => $waId, 'at' => now()->toDateTimeString()];
        $d->forceFill(['sent' => $sent])->save();
        try {
            event(new \App\Events\WhatsappMessageReceived($message->fresh()->load('client', 'order')));
        } catch (\Throwable $e) {
            report($e);
        }

        return [201, ['success' => true, 'message' => $message->fresh(), 'enviados' => count($sent)]];
    }

    /** Los componentes de la plantilla: el texto, el código en el enlace y el código en «No, gracias». */
    public static function components(StorefrontDraft $d, array $params): array
    {
        return [
            ['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], $params)],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $d->code]]],
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '1', 'parameters' => [['type' => 'payload', 'payload' => self::NO_PREFIX . $d->code]]],
        ];
    }

    /** El cliente nuevo, con el nombre que escribió en el formulario (como un contacto nuevo de WhatsApp, nunca «Cliente Externo»). */
    private function newClient(StorefrontDraft $d): Client
    {
        [$first, $last] = StorefrontRules::splitName((string) $d->name);
        $tempId = (int) (microtime(true) * 1000);

        return Client::create(['phone' => $d->phone, 'first_name' => $first !== '' ? $first : 'Cliente', 'last_name' => $last,
            'customer_id' => $tempId, 'customer_number' => $tempId]);
    }

    /** Su primer nombre (si no parece un nombre, «Cliente»: Meta no manda una variable vacía). */
    public static function firstName(StorefrontDraft $d): string
    {
        $name = trim(explode(' ', trim((string) $d->name))[0] ?? '');

        return $name !== '' && preg_match('/\p{L}/u', $name) ? mb_substr($name, 0, 40) : 'Cliente';
    }

    /** El nombre del producto que ve el cliente. */
    public static function productName(StorefrontDraft $d): string
    {
        $p = Product::find($d->product_id, ['id', 'title', 'showable_name']);
        $name = trim(preg_replace('/\p{Cf}/u', '', (string) ($p?->showable_name ?: $p?->title)));

        return $name !== '' ? mb_substr($name, 0, 60) : 'tu pedido';
    }

    // ── Lo que contesta el cliente y lo que avisa Meta ─────────────────────────────────────────────────────────────────

    /** Si lo que llegó es el botón «No, gracias» de uno de estos mensajes (por su código o, si Meta no lo trae, por su texto y el mensaje al que contesta). */
    public static function isNoThanks(?string $buttonId, ?string $buttonText, ?string $contextId): bool
    {
        if (str_starts_with(trim((string) $buttonId), self::NO_PREFIX)) {
            return true;
        }

        return trim((string) $buttonText) === self::BUTTON_NO && $contextId
            && WhatsappMessage::where('message_id', $contextId)->whereIn('template_name', self::names())->exists();
    }

    /**
     * «No, gracias»: ese teléfono no recibe nunca más estos mensajes y el borrador queda «no quiere». El mensaje queda en su chat,
     * con una línea del sistema debajo (así el chat no va a «Atención»), sin vendedora y sin anotar que escribió (tampoco lo toma
     * «Repartir al abrir»).
     */
    public function noThanks(Client $client, string $from, ?string $buttonId, string $messageId, string $body): WhatsappMessage
    {
        $last10 = StorefrontRules::last10($from);
        $code = str_starts_with(trim((string) $buttonId), self::NO_PREFIX) ? substr(trim((string) $buttonId), strlen(self::NO_PREFIX)) : null;
        $d = $code !== null ? self::find($code) : null;
        if ($d === null || $d->phone_last10 !== $last10) {
            $d = StorefrontDraft::where('phone_last10', $last10)->whereNotNull('sent')->latest('id')->first();
        }
        $this->optOut($last10, WhatsappOptOut::BUTTON, $d);
        $at = now();
        $msg = WhatsappMessage::updateOrCreate(['message_id' => $messageId], [
            'order_id' => null, 'client_id' => $client->id, 'body' => $body ?: self::BUTTON_NO, 'is_from_client' => true,
            'message_type' => WhatsappMessage::TYPE_INCOMING, 'status' => 'delivered', 'sent_at' => $at,
        ]);
        if (!$msg->wasRecentlyCreated) {
            return $msg; // Meta reenvió el mismo aviso: la línea del sistema ya está
        }
        $line = WhatsappMessage::create([
            'order_id' => null, 'client_id' => $client->id, 'is_from_client' => false, 'message_type' => WhatsappMessage::TYPE_SYSTEM,
            'body' => '🔕 Tocó «No, gracias» en el mensaje del formulario sin terminar: no recibe más estos mensajes. No hay nada que hacer.',
            'status' => 'delivered', 'sent_at' => $at,
        ]);
        try {
            ConversationBucketService::recalculate($client->id);
            event(new \App\Events\WhatsappMessageReceived($msg->fresh()->load('client', 'order')));
            event(new \App\Events\WhatsappMessageReceived($line->fresh()->load('client', 'order')));
        } catch (\Throwable $e) {
            report($e);
        }

        return $msg;
    }

    /** Anota que ese teléfono no quiere más estos mensajes (una vez) y el borrador pasa a «no quiere». */
    public function optOut(string $last10, string $source, ?StorefrontDraft $d): void
    {
        if (strlen($last10) !== 10) {
            return;
        }
        WhatsappOptOut::firstOrCreate(['phone_last10' => $last10], ['source' => $source, 'draft_id' => $d?->id, 'created_at' => now()]);
        if ($d !== null && in_array($d->status, [StorefrontDraft::SIN_TERMINAR, StorefrontDraft::CONTESTO], true)) {
            $d->forceFill(['status' => StorefrontDraft::NO_QUIERE])->save();
        }
    }

    /**
     * Escribió otra cosa: si a ese teléfono le escribimos en los últimos 7 días, la tanda se para y, una vez, una línea gris del
     * sistema antes de su mensaje para que quien lo atienda sepa qué dejó sin terminar. Lo demás sigue como cualquier contacto.
     */
    public function onReply(Client $client, string $from): ?WhatsappMessage
    {
        $d = StorefrontDraft::where('phone_last10', StorefrontRules::last10($from))->where('status', StorefrontDraft::SIN_TERMINAR)->whereNotNull('sent')
            ->whereNull('order_id')->where('created_at', '>=', now()->subDays(StorefrontRules::DRAFT_DAYS))->latest('id')->first();
        if ($d === null) {
            return null;
        }
        $d->forceFill(['status' => StorefrontDraft::CONTESTO])->save();

        return WhatsappMessage::create([
            'order_id' => null, 'client_id' => $client->id, 'is_from_client' => false, 'message_type' => WhatsappMessage::TYPE_SYSTEM,
            'body' => '📝 Dejó sin terminar el formulario: ' . self::summary($d)
                . '. Sus datos ya están puestos: que toque «Terminar mi pedido» en el mensaje de arriba.',
            'status' => 'delivered', 'sent_at' => now(),
        ]);
    }

    /** «Comprimax · LLEVA 2 · Carabobo (15/12, 10:05)». Sin la dirección (no se guarda). */
    public static function summary(StorefrontDraft $d): string
    {
        $offer = $d->offer_id ? ProductOffer::whereKey($d->offer_id)->value('title') : null;
        $place = $d->city_id ? City::whereKey($d->city_id)->value('name') : $d->state;

        return implode(' · ', array_filter([self::productName($d), $offer ? mb_substr((string) $offer, 0, 60) : ($d->units ? "{$d->units} unidades" : null), $place]))
            . ' (' . ($d->abandoned_at ?? $d->created_at)->format('d/m, H:i') . ')';
    }

    /**
     * Lo que Meta avisa después (el mensaje falló): 131050 (no quiere marketing de empresas) cuenta como «No, gracias»; 131026
     * (no tiene WhatsApp) cierra la tanda.
     */
    public function onFailedStatus(WhatsappMessage $message): void
    {
        if (!self::isTemplate($message->template_name) || !in_array((int) $message->error_code, [131050, 131026], true)) {
            return;
        }
        $phone = Client::whereKey($message->client_id)->value('phone');
        $last10 = StorefrontRules::last10((string) $phone);
        $d = $last10 !== '' ? StorefrontDraft::where('phone_last10', $last10)->whereNotNull('sent')->latest('id')->first() : null;
        $this->onFailure($d, (int) $message->error_code, $last10);
    }

    private function onFailure(?StorefrontDraft $d, ?int $code, ?string $last10 = null): void
    {
        if ($code === 131050) {
            $this->optOut($last10 ?? (string) $d?->phone_last10, WhatsappOptOut::META_131050, $d);
        } elseif ($code === 131026 && $d !== null && in_array($d->status, [StorefrontDraft::SIN_TERMINAR, StorefrontDraft::CONTESTO], true)) {
            $d->forceFill(['status' => StorefrontDraft::BLOQUEADO, 'blocked_reason' => StorefrontDraft::NO_WHATSAPP])->save();
        }
    }

    // ── El freno ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Cada minuto (tienda:sin-terminar), con «Escribirle por WhatsApp» prendido: si en los últimos 50 con mensaje desde que se
     * prendió hay 10 o más «No, gracias» (o marketing bloqueado), se apaga solo; y una vez por hora, la nota del número en Meta
     * (si baja de verde, lo mismo; si Meta no deja leerla, solo cuenta lo primero). Devuelve el motivo si lo apagó.
     */
    public function brake(): ?string
    {
        $s = self::settings();
        if (!$s['abandoned_whatsapp_on']) {
            return null;
        }
        $last = StorefrontDraft::whereNotNull('sent')->when($s['abandoned_whatsapp_since'], fn ($q, $since) => $q->where('notified_at', '>=', $since))
            ->orderByDesc('notified_at')->orderByDesc('id')->limit(self::BRAKE_WINDOW)->pluck('id')->all();
        $no = $last !== [] ? StorefrontDraft::whereIn('id', $last)->where('status', StorefrontDraft::NO_QUIERE)->count() : 0;
        if ($no >= self::BRAKE_OPT_OUTS) {
            $this->stop('bloqueos', "De los últimos " . count($last) . " a los que se les escribió, {$no} tocaron «No, gracias» o tienen el marketing bloqueado.");

            return 'bloqueos';
        }
        if (!Cache::has(self::QUALITY_KEY . ':checked')) {
            Cache::put(self::QUALITY_KEY . ':checked', true, now()->addMinutes(self::QUALITY_MINUTES));
            $rating = app(WhatsAppService::class)->phoneQuality();
            if ($rating !== null) {
                Cache::put(self::QUALITY_KEY, ['rating' => $rating, 'at' => now()->toDateTimeString()], now()->addHours(3));
            }
            if (in_array($rating, ['YELLOW', 'RED'], true)) {
                $this->stop('calidad', 'La nota de tu número de WhatsApp en Meta bajó a ' . ($rating === 'RED' ? 'roja' : 'amarilla')
                    . ': es el mismo número de todas tus confirmaciones.');

                return 'calidad';
            }
        }

        return null;
    }

    /** Lo apaga solo, con su motivo (sale en la tarjeta y en «Tu día»), y queda en la auditoría. */
    private function stop(string $reason, string $text): void
    {
        StorefrontCatalog::saveSettings(['abandoned_whatsapp_on' => false,
            'abandoned_brake' => ['at' => now()->toDateTimeString(), 'reason' => $reason, 'text' => $text]]);
        try {
            InventoryAuditLog::record('storefront_abandoned_whatsapp', 'setting', null, ['abandoned_whatsapp_on' => true], ['abandoned_whatsapp_on' => false],
                "Se apagó solo (el freno): {$text}");
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * El dueño lo prende o lo apaga (la tarjeta). No se prende sin «Guardar el formulario sin terminar», sin la integración
     * «Formulario sin terminar» activa en «Webhooks (n8n)» ni sin las 2 plantillas «Activa» en Meta. Al prender, se olvida el
     * freno y el freno cuenta desde ahí. Devuelve el error, o null.
     */
    public function setOn(bool $on): ?string
    {
        $s = self::settings();
        if ($on === $s['abandoned_whatsapp_on']) {
            return null;
        }
        if ($on) {
            if (!$s['abandoned_on']) {
                return 'Primero prende «Guardar el formulario sin terminar» en «Ajustes»: sin borradores no hay a quién escribirle.';
            }
            if (!self::connected()) {
                return 'Primero conecta el flujo de n8n: en «Webhooks (n8n)» › «Añadir Integración», con el evento «Formulario sin terminar» '
                    . 'y la dirección de su primer paso. Sin eso, n8n no se entera y no le sale nada a nadie.';
            }
            foreach (self::TEMPLATES as $t) {
                $st = $this->templates->status($t['name']);
                if (!$st['active']) {
                    return "La plantilla «{$t['name']}» no está «Activa» en Meta: {$st['status']}";
                }
            }
        }
        StorefrontCatalog::saveSettings($on ? ['abandoned_whatsapp_on' => true, 'abandoned_whatsapp_since' => now()->toDateTimeString(), 'abandoned_brake' => null]
            : ['abandoned_whatsapp_on' => false]);
        InventoryAuditLog::record('storefront_abandoned_whatsapp', 'setting', null, ['abandoned_whatsapp_on' => !$on], ['abandoned_whatsapp_on' => $on],
            'Cambiado en «Formulario de la tienda» › «Formularios sin terminar».');

        return null;
    }

    /**
     * Si n8n no está mandando (prendido, pero n8n no se entera o no manda): los avisados hace más de 1 hora (y menos de 6) cuyo
     * mensaje 1 caía en horario, que no lo recibieron y a los que el sistema hoy todavía diría que sí. n8n los manda entre 5 y 15
     * minutos después del aviso (o al abrir, en la primera media hora): una hora sin nada es que el flujo está apagado, sin la
     * clave o con otra dirección. De noche no cuenta (el mensaje 1 sale al abrir).
     */
    public function stuck(): int
    {
        $s = self::settings();
        $from = now()->subHours(self::STUCK_HOURS);
        if ($s['abandoned_whatsapp_since'] && Carbon::parse($s['abandoned_whatsapp_since'])->gt($from)) {
            $from = Carbon::parse($s['abandoned_whatsapp_since']);
        }
        $n = 0;
        $drafts = StorefrontDraft::where('status', StorefrontDraft::SIN_TERMINAR)->whereNull('sent')
            ->whereBetween('notified_at', [$from, now()->subMinutes(self::STUCK_MINUTES)])->limit(200)->get();
        foreach ($drafts as $d) {
            $n += self::workingNow($d, $d->notified_at->copy()->addMinutes(15)) && $this->why($d, 1, 'ask') === null ? 1 : 0;
        }

        return $n;
    }

    /** Lo que se le dice al dueño si, prendido, n8n no se entera o no manda (null: todo bien). */
    public function n8nProblem(): ?string
    {
        if (!self::connected()) {
            return 'Están prendidos, pero en «Webhooks (n8n)» no hay ninguna integración activa con el evento «Formulario sin terminar»: n8n no se entera y no le sale nada a nadie.';
        }
        $stuck = $this->stuck();

        return $stuck > 0 ? "n8n no está mandando: {$stuck} " . ($stuck === 1 ? 'formulario avisado en horario hace más de 1 hora no recibió'
            : 'formularios avisados en horario hace más de 1 hora no recibieron') . ' el mensaje 1. Mira en n8n que el flujo «formulario sin terminar» esté activo y con la clave («Executions» dice por qué).' : null;
    }

    // ── Los números ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * El veredicto (pregunta 3): el grupo sin mensajes contra el que recibe, de los que ya pasaron sus 7 días (lo que pasó ya
     * se sabe). Listo cuando el grupo sin mensajes junta 50 con sus 7 días y al grupo con mensaje de verdad le salió alguno.
     *
     * @return array{ready: bool, control: int, control_target: int, control_back: int, messaged: int, messaged_sent: int, messaged_back: int, control_rate: ?float, messaged_rate: ?float, per_100: ?int, better: ?bool}
     */
    public function verdict(): array
    {
        $done = now()->subDays(StorefrontRules::DRAFT_DAYS);
        $back = fn ($q) => $q->whereNotNull('order_id')->whereNotNull('ordered_at');
        $control = StorefrontDraft::where('status', StorefrontDraft::CONTROL)->where('abandoned_at', '<=', $done);
        $first = StorefrontDraft::where('status', StorefrontDraft::CONTROL)->min('abandoned_at');
        $messaged = StorefrontDraft::whereNotNull('notified_at')->where('status', '!=', StorefrontDraft::CONTROL)->where('abandoned_at', '<=', $done)
            ->when($first, fn ($q) => $q->where('abandoned_at', '>=', $first));
        $c = (clone $control)->count();
        $m = (clone $messaged)->count();
        $cb = $c > 0 ? $this->cameBackIn7Days(clone $control) : 0;
        $mb = $m > 0 ? $this->cameBackIn7Days(clone $messaged) : 0;
        $cr = $c > 0 ? $cb / $c : null;
        $mr = $m > 0 ? $mb / $m : null;
        // a los que de verdad les salió un mensaje: sin ninguno (n8n nunca mandó), no hay nada que comparar
        $ms = $m > 0 ? (clone $messaged)->whereNotNull('sent')->get(['sent'])->filter(fn ($d) => is_array($d->sent) && $d->sent !== [])->count() : 0;
        $ready = $c >= self::CONTROL_TARGET && $m > 0 && $ms > 0;
        $per = $ready ? (int) round(($mr - $cr) * 100) : null;

        return ['ready' => $ready, 'control' => $c, 'control_target' => self::CONTROL_TARGET, 'control_assigned' => StorefrontDraft::where('status', StorefrontDraft::CONTROL)->count(),
            'control_back' => $cb, 'messaged' => $m, 'messaged_sent' => $ms, 'messaged_back' => $mb,
            'control_rate' => $cr !== null ? round($cr, 4) : null, 'messaged_rate' => $mr !== null ? round($mr, 4) : null,
            'per_100' => $per, 'better' => $ready ? $per >= 1 : null];
    }

    /** Cuántos pidieron en los 7 días después de irse. */
    private function cameBackIn7Days($query): int
    {
        return $query->whereNotNull('order_id')->get(['abandoned_at', 'ordered_at'])
            ->filter(fn ($d) => $d->ordered_at !== null && $d->abandoned_at !== null && $d->ordered_at->lte($d->abandoned_at->copy()->addDays(StorefrontRules::DRAFT_DAYS)))->count();
    }

    /** Cada minuto: si el veredicto quedó listo, anota el día (para «Tu día», una sola vez). */
    public function noteVerdict(): void
    {
        if (self::settings()['abandoned_verdict_at'] === null && StorefrontDraft::where('status', StorefrontDraft::CONTROL)->count() >= self::CONTROL_TARGET
            && $this->verdict()['ready']) {
            StorefrontCatalog::saveSettings(['abandoned_verdict_at' => now()->toDateTimeString()]);
        }
    }

    /**
     * La tarjeta «Formularios sin terminar» con los mensajes (5B), de los últimos 7 días y sin datos personales: el interruptor,
     * el freno, las plantillas en Meta, el tope y lo de hoy, la nota del número, el precio, cada mensaje (enviados, entregados,
     * leídos, tocaron «Terminar mi pedido», «No, gracias», pidieron), el costo y el veredicto.
     *
     * @param list<int> $productIds
     */
    public function card(array $productIds): array
    {
        $s = self::settings();
        $since = now()->subDays(StorefrontRules::DRAFT_DAYS);
        $drafts = StorefrontDraft::whereIn('product_id', $productIds ?: [0])->where('abandoned_at', '>=', $since)
            ->get(['id', 'status', 'sent', 'notified_at', 'opened_at', 'opened_count', 'order_id', 'ordered_at', 'abandoned_at']);
        $messageIds = $drafts->flatMap(fn ($d) => array_column((array) ($d->sent ?? []), 'message_id'))->filter()->values()->all();
        $states = $messageIds !== [] ? WhatsappMessage::whereIn('id', $messageIds)->pluck('status', 'id')->all() : [];
        $byMessage = [];
        foreach (self::TEMPLATES as $n => $t) {
            $byMessage[$n] = ['n' => $n, 'template' => $t['name'], 'sent' => 0, 'delivered' => 0, 'read' => 0, 'clicked' => 0, 'no_thanks' => 0, 'ordered' => 0];
        }
        $sent = 0;
        foreach ($drafts as $d) {
            $list = (array) ($d->sent ?? []);
            foreach ($list as $m) {
                $n = (int) ($m['n'] ?? 0);
                if (!isset($byMessage[$n])) {
                    continue;
                }
                $sent++;
                $byMessage[$n]['sent']++;
                $st = $states[$m['message_id'] ?? 0] ?? null;
                $byMessage[$n]['delivered'] += in_array($st, ['delivered', 'read'], true) ? 1 : 0;
                $byMessage[$n]['read'] += $st === 'read' ? 1 : 0;
            }
            if ($list === []) {
                continue;
            }
            // cada cosa cuenta para el último mensaje que había recibido en ese momento
            $lastBefore = function (?Carbon $at) use ($list): ?int {
                $best = null;
                foreach ($list as $m) {
                    if ($at === null || Carbon::parse($m['at'])->lte($at)) {
                        $best = max($best ?? 0, (int) $m['n']);
                    }
                }

                return $best;
            };
            if ($d->opened_count > 0 && ($n = $lastBefore($d->opened_at)) !== null) {
                $byMessage[$n]['clicked']++;
            }
            if ($d->status === StorefrontDraft::NO_QUIERE && ($n = $lastBefore(null)) !== null) {
                $byMessage[$n]['no_thanks']++;
            }
            if ($d->order_id !== null && ($n = $lastBefore($d->ordered_at)) !== null) {
                $byMessage[$n]['ordered']++;
            }
        }
        $recovered = $drafts->where('status', StorefrontDraft::RECUPERADO)->count();
        $templates = [];
        foreach (self::TEMPLATES as $n => $t) {
            $st = $this->templates->status($t['name']);
            $templates[] = ['n' => $n, 'name' => $t['name'], 'when' => $t['when'], 'text' => $t['text'], 'active' => (bool) $st['active'], 'status' => (string) $st['status']];
        }
        $price = $s['abandoned_price_usd'];
        $quality = Cache::get(self::QUALITY_KEY);

        return [
            'on' => $s['abandoned_whatsapp_on'],
            'since' => $s['abandoned_whatsapp_since'],
            'brake' => $s['abandoned_brake'],
            'control_on' => $s['abandoned_control'],
            'daily_max' => $s['abandoned_daily_max'],
            'today' => $this->sentToday(),
            'price_usd' => $price,
            'quality' => is_array($quality) ? $quality['rating'] : null,
            'templates' => $templates,
            'buttons' => [self::BUTTON_URL, self::BUTTON_NO],
            'back_url' => self::BACK_URL,
            'notified' => $drafts->whereNotNull('notified_at')->count(),
            'control' => $drafts->where('status', StorefrontDraft::CONTROL)->count(),
            'messaged' => $drafts->filter(fn ($d) => is_array($d->sent) && $d->sent !== [])->count(),
            'recovered' => $recovered,
            'by_message' => array_values($byMessage),
            'cost' => ['sent' => $sent, 'total_usd' => $price !== null ? round($sent * $price, 2) : null,
                'per_recovered_usd' => $price !== null && $recovered > 0 ? round($sent * $price / $recovered, 2) : null],
            'verdict' => $this->verdict(),
            'n8n' => ['connected' => self::connected(), 'stuck' => $s['abandoned_whatsapp_on'] ? $this->stuck() : 0],
        ];
    }

    /**
     * Para «Tu día» (solo lo que pide la mano del dueño): el freno que lo apagó (hoy o ayer), una plantilla que Meta pausó o
     * desactivó con los mensajes prendidos, y el veredicto (el día que quedó listo y el siguiente).
     *
     * @return list<array{kind: string, text: string}>
     */
    public function alerts(): array
    {
        $s = self::settings();
        $out = [];
        $recent = fn (?string $at) => $at !== null && Carbon::parse($at)->gte(now()->subDay()->startOfDay());
        if (!$s['abandoned_whatsapp_on'] && is_array($s['abandoned_brake']) && $recent($s['abandoned_brake']['at'])) {
            $out[] = ['kind' => 'brake', 'text' => 'Se apagaron solos: ' . $s['abandoned_brake']['text']];
        }
        if ($s['abandoned_whatsapp_on'] && ($n8n = $this->n8nProblem()) !== null) {
            $out[] = ['kind' => 'n8n', 'text' => $n8n];
        }
        if ($s['abandoned_whatsapp_on']) {
            foreach (self::TEMPLATES as $t) {
                $st = $this->templates->status($t['name']);
                if (!$st['active'] && empty($st['unreachable'])) {
                    $out[] = ['kind' => 'template', 'text' => "La plantilla «{$t['name']}» ya no está «Activa» en Meta ({$st['status']}): ese mensaje no sale."];
                }
            }
        }
        if ($recent($s['abandoned_verdict_at'])) {
            $v = $this->verdict();
            if ($v['ready']) {
                $out[] = ['kind' => 'verdict', 'text' => $v['better']
                    ? "Los mensajes recuperan {$v['per_100']} de cada 100 que se van (más que sin mensaje). Desde ahora le llegan a todos."
                    : 'Los mensajes del formulario sin terminar no recuperan más que sin ellos. Puedes apagarlos o seguir midiendo.'];
            }
        }

        return $out;
    }
}

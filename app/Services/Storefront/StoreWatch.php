<?php

namespace App\Services\Storefront;

use App\Models\CalendarMark;
use App\Models\Landing;
use App\Models\LandingOutage;
use App\Models\LandingWatch;
use App\Models\Setting;
use App\Models\StoreDomain;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\CalendarSettings;
use App\Services\Meta\Landings\LandingUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * El vigilante de las landings (tienda-11; dueño, 14/12/2026). Cada 10 minutos (tienda:vigilar) abre, como un visitante, la
 * landing de cada producto con campañas prendidas: la dirección de sus anuncios encendidos, sin los utm. No llena el formulario
 * ni corre JavaScript (no suma vistas ni manda eventos al píxel) y nunca cambia nada en Shopify ni en Meta: solo mira y avisa.
 *
 * - Si no abre (StoreWatchRules::verdict), la pide otra vez a los 10 segundos; si tampoco, queda «failing» y todavía no avisa:
 *   un tropiezo de un minuto no hace sonar nada. Si en la vuelta siguiente (10 minutos después) sigue sin abrir, la da por
 *   caída desde el primer fallo: suena la campanita de los Admin activos (una por vuelta, con todas las nuevas; la misma no
 *   repite antes de 60 minutos) y sale en «Tu día» («La landing no abre»). Si el dueño ya había tildado o descartado esa
 *   tarea hoy, la marca se borra: vuelve a pendiente.
 * - Si Shopify frena la revisión (su filtro contra robots o un 429: StoreWatchRules::verdict, «blocked»), no es una caída: no suena en rojo ni
 *   sale como caída en «Tu día». Si alguna lleva BLIND_HOURS así, un solo aviso tranquilo a los Admin (tellBlind; dueño,
 *   23/12/2026), también en «Tu día»: la campanita solo muestra lo que llega con el panel abierto.
 * - Si fallan todas por conexión y la página de control tampoco responde, el problema es del servidor: no cambia nada.
 * - Una landing sin anuncios prendidos pasa a «off» y deja de revisarse.
 * - El motivo de cada falla queda guardado aunque vuelva a abrir (landing_outages, 90 días; dueño, 22/12/2026).
 * - El interruptor es el recordatorio fijo «La landing no abre»: apagado, no se pide ninguna página.
 * Anota además el dominio de cada landing revisada (store_domains), para el aviso de su vencimiento (StoreDomains).
 */
class StoreWatch
{
    public const RULE = 'store_down';

    public const ITEM = 'rule:' . self::RULE;

    /** Si ya se avisó que Shopify frena la revisión: {"told_at": "…", "over": true si después abrieron todas}. */
    public const BLIND_SETTING = 'store_watch_blind';

    /** Hasta 5 saltos, y se anota por dónde pasó. */
    public const REDIRECTS = ['allow_redirects' => ['max' => 5, 'track_redirects' => true]];

    public function __construct(private ShopifyPermit $permit)
    {
    }

    /** La dirección a la que terminó llegando una visita. */
    public static function arrived(Response $r, string $url): string
    {
        $history = $r->header('X-Guzzle-Redirect-History');

        return $history !== '' ? (string) last(array_map('trim', explode(',', $history))) : (string) ($r->effectiveUri() ?? $url);
    }

    public function enabled(): bool
    {
        return (bool) (app(CalendarSettings::class)->rules()[self::RULE]['on'] ?? true);
    }

    /** Los Admin activos: a ellos les suena la campanita de la tienda. */
    public static function owners()
    {
        return User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->get();
    }

    /**
     * Las landings con campañas prendidas: los anuncios ACTIVE de campañas ACTIVE en cuentas activas (como NameCheck), agrupados
     * por su landing. Una dirección que todavía no tiene landing (la crea la sincronización de Meta) espera a la próxima vuelta.
     *
     * @return array<int, array{landing_id: int, product_id: ?int, product: string, landing: string, url: string, domain: ?string}>
     */
    public function targets(): array
    {
        $ads = DB::table('meta_ads as a')
            ->join('meta_campaigns as c', 'c.meta_id', '=', 'a.campaign_meta_id')
            ->join('meta_ad_accounts as acc', 'acc.id', '=', 'c.meta_ad_account_id')
            ->leftJoin('products as p', 'p.id', '=', 'c.product_id')
            ->where('acc.is_active', true)
            ->where('c.effective_status', 'ACTIVE')->whereNull('c.missing_since')
            ->where('a.effective_status', 'ACTIVE')->whereNull('a.missing_since')
            ->whereNotNull('a.landing_url')->where('a.landing_url', '!=', '')
            ->orderBy('a.id')
            ->get(['a.landing_url', 'c.product_id', 'p.title', 'p.showable_name']);
        $byHash = [];
        foreach ($ads as $ad) {
            $normalized = LandingUrl::normalize($ad->landing_url);
            $url = StoreWatchRules::fetchUrl($ad->landing_url);
            if ($normalized !== null && $url !== null) {
                $byHash[LandingUrl::hash($normalized)] ??= ['ad' => $ad, 'url' => $url];
            }
        }
        if ($byHash === []) {
            return [];
        }
        $landings = Landing::with('product:id,title,showable_name')->whereIn('url_hash', array_keys($byHash))->get()->keyBy('url_hash');
        $out = [];
        foreach ($byHash as $hash => $first) {
            $landing = $landings->get($hash);
            if ($landing === null) {
                continue;
            }
            $product = $landing->product ? ($landing->product->showable_name ?: $landing->product->title)
                : ($first['ad']->showable_name ?: $first['ad']->title);
            $out[$landing->id] = [
                'landing_id' => $landing->id,
                'product_id' => $landing->product_id ?? ($first['ad']->product_id !== null ? (int) $first['ad']->product_id : null),
                'product' => (string) ($product ?: $landing->label()),
                'landing' => $landing->label(),
                'url' => $first['url'],
                'domain' => StoreWatchRules::domainOf(parse_url($first['url'], PHP_URL_HOST)),
            ];
        }

        return $out;
    }

    /**
     * Una vuelta. Con $dry solo dice qué abre y qué no: no guarda, no borra marcas ni avisa.
     *
     * @return array{enabled: bool, offline: bool, checked: list<array{product: string, landing: string, url: string, ok: ?bool, reason: ?string, detail: ?string}>, notified: int}
     */
    public function run(CarbonImmutable $now, bool $dry = false): array
    {
        $result = ['enabled' => $this->enabled(), 'offline' => false, 'checked' => [], 'notified' => 0];
        if (!$result['enabled']) {
            return $result;
        }
        $targets = $this->targets();
        $verdicts = $this->open($targets);
        $failed = array_keys(array_filter($verdicts, fn ($v) => $v['ok'] === false));
        if ($failed !== []) {
            Sleep::for(StoreWatchRules::RETRY_SECONDS)->seconds();
            $verdicts = array_replace($verdicts, $this->open(array_intersect_key($targets, array_flip($failed))));
        }
        foreach ($targets as $id => $t) {
            $v = $verdicts[$id] ?? null;
            $result['checked'][] = ['product' => $t['product'], 'landing' => $t['landing'], 'url' => $t['url'], 'ok' => $v['ok'] ?? null, 'reason' => $v['reason'] ?? null, 'detail' => $v['detail'] ?? null];
        }
        // Si no abrió ninguna por falta de conexión y la página de control tampoco responde, el que no tiene internet es el servidor
        if ($targets !== []
            && array_filter($verdicts, fn ($v) => $v['ok'] || !in_array($v['kind'], ['timeout', 'connect'], true)) === [] && !$this->online()) {
            Log::warning('tienda:vigilar sin internet: ninguna landing abrió y la página de control tampoco respondió; no se cambió nada.');
            $result['offline'] = true;

            return $result;
        }
        if (!$dry) {
            $this->notePermits($targets, $verdicts, $now);
            $result['notified'] = $this->save($targets, $verdicts, $now);
        }

        return $result;
    }

    /**
     * «Tu día»: las que no abren y las que volvieron a abrir hoy, con las horas en la del negocio ("Y-m-d H:i:s").
     *
     * «together»: no abre ninguna de las que se revisan (y son más de una). «blind»: el aviso tranquilo de que Shopify frena la
     * revisión, el día que sale y, si nadie lo marcó, el siguiente (así no se pierde el de la noche).
     *
     * @return array{down: list<array>, recovered: list<array>, together: bool, blind: ?array{text: string, rows: list<array{product: string, url: string}>, permit: bool}}
     */
    public function forCalendar(CarbonImmutable $now): array
    {
        $tz = config('app.timezone');
        $today = $now->setTimezone($tz)->toDateString();
        $at = fn ($d) => $d->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
        $out = ['down' => [], 'recovered' => [], 'together' => false, 'blind' => null];
        $blocked = [];
        $rows = LandingWatch::with(['landing.product:id,title,showable_name', 'product:id,title,showable_name'])->whereIn('state', ['down', 'up', 'failing', 'blocked'])->get();
        $why = $this->endedReasons($rows->pluck('landing_id')->all(), $now);
        foreach ($rows as $w) {
            $product = $w->product ?? $w->landing?->product;
            $base = ['product' => (string) (($product ? ($product->showable_name ?: $product->title) : null) ?: $w->landing?->label() ?: $w->url),
                'landing' => (string) ($w->landing?->label() ?? ''), 'url' => $w->url];
            // «failing» (un primer fallo) todavía no se avisa: si hoy había vuelto a abrir, «Tu día» lo sigue diciendo
            if ($w->state === 'blocked') {
                $blocked[] = ['product' => $base['product'], 'url' => $w->url, 'since' => $w->failing_since ?? $now];
            }
            if ($w->state === 'down' && $w->down_since !== null) {
                $out['down'][] = $base + ['reason' => $w->last_error, 'since' => $at($w->down_since)];
            } elseif ($w->state !== 'down' && $w->recovered_at !== null && $w->down_since !== null && $w->recovered_at->copy()->setTimezone($tz)->toDateString() === $today) {
                $out['recovered'][] = $base + ['from' => $at($w->down_since), 'to' => $at($w->recovered_at),
                    'minutes' => (int) round($w->down_since->diffInMinutes($w->recovered_at, true)), 'reason' => $why[$w->landing_id] ?? null];
            }
        }
        $out['together'] = StoreWatchRules::together(count($out['down']), $rows->count());
        if ($blocked !== [] && $this->showsBlind($today, $tz)) {
            $out['blind'] = ['text' => $this->blindText($blocked, $rows->count(), $now), 'rows' => $blocked, 'permit' => $this->permitHint($blocked) !== ''];
        }
        usort($out['down'], fn ($a, $b) => [$a['since'], $a['product']] <=> [$b['since'], $b['product']]);
        usort($out['recovered'], fn ($a, $b) => [$a['to'], $a['product']] <=> [$b['to'], $b['product']]);

        return $out;
    }

    /** Lo guardado del aviso tranquilo, o null si nunca salió. @return ?array{told_at: string, over: bool} */
    private function told(): ?array
    {
        $told = Setting::get(self::BLIND_SETTING);

        return is_array($told) && isset($told['told_at']) ? $told + ['over' => false] : null;
    }

    /** Si el aviso tranquilo va hoy en «Tu día»: salió hoy, o ayer y ayer nadie lo marcó. */
    private function showsBlind(string $today, string $tz): bool
    {
        $told = $this->told();
        if ($told === null || $told['over']) {
            return false;
        }
        $day = CarbonImmutable::parse($told['told_at'], $tz)->toDateString();

        return $day === $today || (CarbonImmutable::parse($day, $tz)->addDay()->toDateString() === $today
            && !CalendarMark::where('item_key', self::ITEM)->whereDate('occurs_on', $day)->exists());
    }

    /** El aviso tranquilo, con la hora en «Tu hora». @param list<array{product: string, url: string, since: \DateTimeInterface}> $blocked */
    private function blindText(array $blocked, int $watched, CarbonImmutable $now): string
    {
        $zone = app(CalendarSettings::class)->timezone();
        $at = CarbonImmutable::instance(min(array_column($blocked, 'since')))->setTimezone($zone);

        return rtrim(StoreWatchRules::blindBell(array_column($blocked, 'product'), $watched,
            StoreWatchRules::sinceText($at, $at->isSameDay($now->setTimezone($zone))), CalendarSettings::ZONES[$zone]) . ' ' . $this->permitHint($blocked));
    }

    /** Si es por el permiso de Shopify (venció, no lo acepta o falta en ese dominio), qué hacer. '' si no se sabe. */
    private function permitHint(array $blocked): string
    {
        return (string) rescue(fn () => $this->permit->hint(array_column($blocked, 'url')), '');
    }

    /** Por landing, por qué no abría la última vez que se cayó de verdad (con aviso) y volvió a abrir. */
    private function endedReasons(array $landingIds, CarbonImmutable $now): array
    {
        if ($landingIds === [] || !LandingOutage::ready()) {
            return [];
        }

        return LandingOutage::whereIn('landing_id', $landingIds)->whereNotNull('confirmed_at')->where('ended_at', '>=', $now->subDay())
            ->orderBy('id')->pluck('reason', 'landing_id')->all();
    }

    /**
     * Abre todas a la vez, con el permiso de Shopify de cada dominio (si tiene). Si Shopify no acepta el permiso, la pide otra vez sin
     * él: un permiso malo nunca deja peor que no tenerlo ni hace pasar por caída a una que abre.
     *
     * @return array<int, array{ok: ?bool, kind: string, reason: ?string, detail?: string, host?: ?string, permit?: ?bool}>
     */
    private function open(array $targets): array
    {
        $out = $this->visit($targets, true);
        $again = array_filter($out, fn (array $v) => $v['refused']);
        foreach ($again !== [] ? $this->visit(array_intersect_key($targets, $again), false) : [] as $id => $plain) {
            // Un 429 es «demasiadas visitas», no un permiso malo; y si sin él tampoco abre por otra cosa, la culpa no es del permiso
            $out[$id] = ['permit' => $again[$id]['status'] === 429 || $plain['ok'] === false ? null : false] + $plain;
        }

        return $out;
    }

    /** Cómo le fue a cada permiso en esta vuelta (basta con que una landing de ese dominio abra con él) y a qué dominio llegó cada una. */
    private function notePermits(array $targets, array $verdicts, CarbonImmutable $now): void
    {
        $seen = $arrived = [];
        foreach ($verdicts as $id => $v) {
            $from = ShopifyPermitRules::host($targets[$id]['url']);
            if (($v['host'] ?? null) === null || $from === null) {
                continue;
            }
            if ($v['permit'] !== null) {
                $seen[$v['host']] = ($seen[$v['host']] ?? false) || $v['permit'];
            }
            // Una frenada antes de saltar no dice a dónde llega
            if ($v['ok'] !== null || $v['host'] !== $from) {
                $arrived[$from] = $v['host'];
            }
        }
        rescue(function () use ($seen, $arrived, $now) {
            $this->permit->note($seen, $now);
            $this->permit->moved($arrived);
        });
    }

    /**
     * Una visita a cada una, a la vez. Por landing: el veredicto (StoreWatchRules::verdict; «ok» null si Shopify frenó la revisión).
     *
     * «detail» es lo técnico (el código, a dónde llegó, el error de conexión), para poder averiguar después. «permit»: true si
     * abrió con el permiso de «host» (el dominio al que llegó); «refused»: puede que no lo haya aceptado.
     *
     * @return array<int, array{ok: ?bool, kind: string, reason: ?string, detail?: string, host: ?string, permit: ?bool, refused: bool, status: ?int}>
     */
    private function visit(array $targets, bool $signed): array
    {
        if ($targets === []) {
            return [];
        }
        $permits = $this->permit->middleware($signed ? null : []);
        $responses = Http::pool(fn (Pool $pool) => array_map(fn (array $t) => $pool->as((string) $t['landing_id'])
            ->withMiddleware($permits)
            ->withUserAgent(StoreWatchRules::USER_AGENT)
            ->withHeaders(['Accept' => 'text/html,application/xhtml+xml'])
            ->timeout(StoreWatchRules::TIMEOUT)
            ->connectTimeout(StoreWatchRules::CONNECT_TIMEOUT)
            ->withOptions(self::REDIRECTS)
            ->get($t['url']), array_values($targets)));
        $out = [];
        foreach ($targets as $id => $t) {
            $r = $responses[(string) $id] ?? null;
            if ($r instanceof Response) {
                $final = self::arrived($r, $t['url']);
                $out[$id] = StoreWatchRules::verdict($r->status(), (string) $r->body(), parse_url($final, PHP_URL_PATH) ?: null, null,
                    $r->header(StoreWatchRules::CHALLENGE_HEADER));
                $detail = StoreWatchRules::detail($r->status(), (string) $r->body(), $t['url'], $final);
            } else {
                // cURL 28 es «tardó demasiado»; pero si ni siquiera conectó (o no encontró el dominio), es «no se pudo conectar»
                $message = strtolower($r instanceof Throwable ? $r->getMessage() : '');
                $timeout = (str_contains($message, 'curl error 28') || str_contains($message, 'timed out'))
                    && !str_contains($message, 'connection timed out') && !str_contains($message, 'resolving timed out');
                $out[$id] = StoreWatchRules::verdict(null, '', null, $timeout ? 'timeout' : 'connect');
                $detail = $r instanceof Throwable ? trim(preg_replace('/\s*\(see https?:\S+\)/i', '', $r->getMessage())) : 'Sin respuesta';
            }
            $got = $r instanceof Response;
            $out[$id] += ['host' => $got ? ShopifyPermitRules::host($final) : null, 'status' => $got ? $r->status() : null,
                'permit' => $signed && $got && $out[$id]['ok'] === true && $this->permit->signs($final) ? true : null,
                'refused' => $signed && $got && $this->permit->refused($r->status(), $final)];
            if ($out[$id]['ok'] !== true) {
                $out[$id]['detail'] = mb_substr($detail, 0, 255);
            }
        }

        return $out;
    }

    /** Si el servidor llega a internet: la página de control responde algo. */
    private function online(): bool
    {
        try {
            Http::timeout(StoreWatchRules::TIMEOUT)->connectTimeout(StoreWatchRules::CONNECT_TIMEOUT)->get(StoreWatchRules::CONTROL_URL);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Guarda cómo quedó cada landing, vuelve a dejar pendiente la tarea de hoy si cae una y avisa. Devuelve a cuántos avisó. */
    private function save(array $targets, array $verdicts, CarbonImmutable $now): int
    {
        // toBase: en una colección de Eloquent, only() busca por el id de la fila y aquí se busca por el de la landing
        $rows = LandingWatch::all()->keyBy('landing_id')->toBase();
        $changed = false;
        $fell = false;
        $bell = [];
        foreach ($targets as $id => $t) {
            /** @var LandingWatch $row */
            $row = $rows->get($id) ?? new LandingWatch(['landing_id' => $id, 'state' => 'off']);
            $rows->put($id, $row);
            $before = $row->state;
            $lastChecked = $row->last_checked_at;
            $row->fill(['product_id' => $t['product_id'], 'url' => mb_substr($t['url'], 0, 1000), 'domain' => $t['domain'], 'last_checked_at' => $now]);
            $v = $verdicts[$id];
            if ($v['kind'] === 'blocked') {
                $changed = $this->blocked($row, $v['reason'], $lastChecked, $now) || $changed;

                continue;
            }
            $reason = mb_substr((string) ($v['reason'] ?? ''), 0, 255);
            if ($v['ok']) {
                $row->fill(['state' => 'up', 'failing_since' => null, 'last_ok_at' => $now, 'last_error' => null] + ($before === 'down' ? ['recovered_at' => $now] : []));
                $changed = $changed || $before !== 'up';
            } elseif ($before === 'down') {
                $row->last_error = $reason;
            } elseif (!StoreWatchRules::confirmsDown($before, $row->failing_since, $now)) {
                // El primer fallo: todavía no avisa (un tropiezo de un minuto no hace sonar nada); en la vuelta siguiente se confirma
                $row->fill(['state' => 'failing', 'failing_since' => $now, 'last_error' => $reason]);
            } else {
                $quiet = $row->notified_down_at !== null && $row->notified_down_at->gt($now->subMinutes(StoreWatchRules::QUIET_MINUTES));
                // Caída desde el primer fallo (así «Tu día» y la campanita dicen desde cuándo no abre)
                $row->fill(['state' => 'down', 'down_since' => $row->failing_since, 'failing_since' => null, 'recovered_at' => null, 'last_error' => $reason]);
                [$changed, $fell] = [true, true];
                if (!$quiet) {
                    $bell[] = ['row' => $row, 'product' => $t['product'], 'reason' => $v['reason']];
                }
            }
            $row->save();
            $this->remember($row, $v, $before, $now);
        }
        foreach ($rows as $id => $row) {
            if (!isset($targets[$id]) && $row->state !== 'off') {
                $row->update(['state' => 'off']);
                $this->closeOutage($id, $now);
                $changed = true;
            }
        }
        // La marca del dueño gana sobre lo que se tilda solo (Calendar::withStatus): si hoy la tildó o la descartó y se cae otra
        // (o la misma otra vez), se borra para que «Tu día» la vuelva a mostrar pendiente
        $today = $now->setTimezone(config('app.timezone'))->toDateString();
        if ($fell && CalendarMark::where('item_key', self::ITEM)->whereDate('occurs_on', $today)->exists()) {
            app(Calendar::class)->unmark(self::ITEM, $today);
        }
        $down = $rows->only(array_keys($targets))->where('state', 'down')->count();
        $sent = $bell !== [] ? $this->ring($bell, $now, StoreWatchRules::together($down, count($targets)) ? $down : 0) : 0;
        if ($changed) {
            Calendar::forgetToday();
        }
        $sent += $this->tellBlind($targets, $rows->only(array_keys($targets)), $now);
        foreach (array_unique(array_filter(array_column($targets, 'domain'))) as $domain) {
            StoreDomain::updateOrCreate(['domain' => $domain], ['last_seen_at' => $now]);
        }

        if (LandingOutage::ready()) {
            LandingOutage::where('failed_at', '<', $now->subDays(LandingOutage::KEEP_DAYS))->whereNotNull('ended_at')->delete();
        }

        return $sent;
    }

    /**
     * Shopify frenó la revisión de esta landing. Lo que ya se sabía se sostiene un rato (StoreWatchRules::holds); si no, queda
     * «blocked» desde la primera vez («failing_since»). Devuelve si «Tu día» cambia.
     */
    private function blocked(LandingWatch $row, string $reason, ?\DateTimeInterface $lastChecked, CarbonImmutable $now): bool
    {
        $before = $row->state;
        if (StoreWatchRules::holds($before, $row->last_error, $row->failing_since, $lastChecked, $now)) {
            // Una caída cuenta BLIND_HOURS desde la última vez que se pudo revisar: esta vuelta no la revisó
            $row->fill($before === 'down' ? ['last_checked_at' => $lastChecked] : [])->save();

            return false;
        }
        if ($before !== 'blocked') {
            // La que cayó por el propio freno lleva así desde entonces; no volvió a abrir: no se sabe
            $row->fill(['state' => 'blocked', 'failing_since' => $before === 'down' ? ($row->down_since ?? $now) : $now]
                + ($before === 'down' ? ['down_since' => null, 'recovered_at' => null] : []));
            $this->closeOutage($row->landing_id, $now);
        }
        $row->fill(['last_error' => $reason])->save();

        return $before === 'down';
    }

    /**
     * El aviso tranquilo de que Shopify frena la revisión: cuando alguna lleva BLIND_HOURS así, uno solo a cada
     * Admin activo. Otro, solo si en el medio abrieron todas y pasaron BLIND_QUIET_DAYS. Devuelve a cuántos avisó.
     */
    private function tellBlind(array $targets, Collection $rows, CarbonImmutable $now): int
    {
        $blocked = $rows->where('state', 'blocked');
        $told = $this->told();
        if ($blocked->isEmpty()) {
            if ($told !== null && !$told['over'] && $rows->isNotEmpty() && $rows->every(fn (LandingWatch $w) => $w->state === 'up')) {
                Setting::set(self::BLIND_SETTING, ['over' => true] + $told);
            }

            return 0;
        }
        $since = CarbonImmutable::instance($blocked->min('failing_since') ?? $now);
        if ($since->gt($now->subHours(StoreWatchRules::BLIND_HOURS))
            || ($told !== null && (!$told['over'] || CarbonImmutable::parse($told['told_at'])->gt($now->subDays(StoreWatchRules::BLIND_QUIET_DAYS))))) {
            return 0;
        }
        $text = $this->blindText($blocked->map(fn (LandingWatch $w) => ['product' => $targets[$w->landing_id]['product'], 'url' => $w->url, 'since' => $w->failing_since ?? $now])
            ->values()->all(), count($targets), $now);
        Setting::set(self::BLIND_SETTING, ['told_at' => $now->setTimezone(config('app.timezone'))->toDateTimeString(), 'over' => false]);
        Calendar::forgetToday();

        return $this->notify('store_blind', $text);
    }

    /** Anota la falla: la abre en el primer fallo, suma el motivo si cambia, dice cuándo se confirmó y la cierra al volver a abrir. */
    private function remember(LandingWatch $row, array $v, string $before, CarbonImmutable $now): void
    {
        if ($v['ok']) {
            if ($before !== 'up') {
                $this->closeOutage($row->landing_id, $now);
            }

            return;
        }
        if (!LandingOutage::ready()) {
            return;
        }
        // Un primer fallo nuevo (el anterior quedó viejo sin confirmarse) empieza otra
        if ($row->state === 'failing') {
            $this->closeOutage($row->landing_id, $now);
        }
        $outage = LandingOutage::where('landing_id', $row->landing_id)->whereNull('ended_at')->latest('id')->first()
            ?? new LandingOutage(['landing_id' => $row->landing_id, 'failed_at' => $row->failing_since ?? $row->down_since ?? $now, 'reasons' => []]);
        $reasons = $outage->reasons;
        if (($last = end($reasons)) === false || $last['reason'] !== $row->last_error) {
            $reasons[] = ['at' => $now->toDateTimeString(), 'reason' => $row->last_error, 'detail' => $v['detail'] ?? null];
        }
        $outage->fill(['url' => $row->url, 'reason' => $row->last_error, 'reasons' => array_slice($reasons, -20)]);
        if ($row->state === 'down' && $outage->confirmed_at === null) {
            $outage->confirmed_at = $now;
        }
        $outage->save();
    }

    private function closeOutage(int $landingId, CarbonImmutable $now): void
    {
        if (LandingOutage::ready()) {
            LandingOutage::where('landing_id', $landingId)->whereNull('ended_at')->update(['ended_at' => $now]);
        }
    }

    /**
     * La campanita: un solo aviso por vuelta a cada Admin activo, con la hora del primer fallo en «Tu hora».
     *
     * @param int $all cuántas se revisan, si no abre ninguna (0 = alguna abre)
     */
    private function ring(array $bell, CarbonImmutable $now, int $all): int
    {
        $zone = app(CalendarSettings::class)->timezone();
        $since = collect($bell)->map(fn (array $b) => $b['row']->down_since ?? $now)->min();
        $text = StoreWatchRules::downBell($bell, CarbonImmutable::instance($since)->setTimezone($zone)->format('G:i'), CalendarSettings::ZONES[$zone], $all);
        $sent = $this->notify('store_down', $text);
        foreach ($bell as $b) {
            $b['row']->update(['notified_down_at' => $now]);
        }

        return $sent;
    }

    /** El aviso a cada Admin activo. Devuelve a cuántos. */
    private function notify(string $type, string $text): int
    {
        $sent = 0;
        try {
            foreach (self::owners() as $owner) {
                $owner->notify(new MetaWorkNotification($type, $text, '/calendario'));
                $sent++;
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $sent;
    }
}

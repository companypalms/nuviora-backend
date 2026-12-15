<?php

namespace App\Services\Storefront;

use App\Models\CalendarMark;
use App\Models\Landing;
use App\Models\LandingWatch;
use App\Models\StoreDomain;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\CalendarSettings;
use App\Services\Meta\Landings\LandingUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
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
 * - Si fallan todas por conexión y la página de control tampoco responde, el problema es del servidor: no cambia nada.
 * - Una landing sin anuncios prendidos pasa a «off» y deja de revisarse.
 * - El interruptor es el recordatorio fijo «La landing no abre»: apagado, no se pide ninguna página.
 * Anota además el dominio de cada landing revisada (store_domains), para el aviso de su vencimiento (StoreDomains).
 */
class StoreWatch
{
    public const RULE = 'store_down';

    public const ITEM = 'rule:' . self::RULE;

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
     * @return array{enabled: bool, offline: bool, checked: list<array{product: string, landing: string, url: string, ok: ?bool, reason: ?string}>, notified: int}
     */
    public function run(CarbonImmutable $now, bool $dry = false): array
    {
        $result = ['enabled' => $this->enabled(), 'offline' => false, 'checked' => [], 'notified' => 0];
        if (!$result['enabled']) {
            return $result;
        }
        $targets = $this->targets();
        $verdicts = $this->open($targets);
        $failed = array_keys(array_filter($verdicts, fn ($v) => $v !== null && !$v['ok']));
        if ($failed !== []) {
            Sleep::for(StoreWatchRules::RETRY_SECONDS)->seconds();
            $verdicts = array_replace($verdicts, $this->open(array_intersect_key($targets, array_flip($failed))));
        }
        foreach ($targets as $id => $t) {
            $v = $verdicts[$id] ?? null;
            $result['checked'][] = ['product' => $t['product'], 'landing' => $t['landing'], 'url' => $t['url'], 'ok' => $v['ok'] ?? null, 'reason' => $v['reason'] ?? null];
        }
        // Si no abrió ninguna por falta de conexión y la página de control tampoco responde, el que no tiene internet es el servidor
        $all = array_filter($verdicts, fn ($v) => $v !== null);
        if ($targets !== [] && count($all) === count($targets)
            && array_filter($all, fn ($v) => $v['ok'] || !in_array($v['kind'], ['timeout', 'connect'], true)) === [] && !$this->online()) {
            Log::warning('tienda:vigilar sin internet: ninguna landing abrió y la página de control tampoco respondió; no se cambió nada.');
            $result['offline'] = true;

            return $result;
        }
        if (!$dry) {
            $result['notified'] = $this->save($targets, $verdicts, $now);
        }

        return $result;
    }

    /**
     * «Tu día»: las que no abren y las que volvieron a abrir hoy, con las horas en la del negocio ("Y-m-d H:i:s").
     *
     * @return array{down: list<array>, recovered: list<array>}
     */
    public function forCalendar(CarbonImmutable $now): array
    {
        $tz = config('app.timezone');
        $today = $now->setTimezone($tz)->toDateString();
        $at = fn ($d) => $d->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
        $out = ['down' => [], 'recovered' => []];
        $rows = LandingWatch::with(['landing.product:id,title,showable_name', 'product:id,title,showable_name'])->whereIn('state', ['down', 'up', 'failing'])->get();
        foreach ($rows as $w) {
            $product = $w->product ?? $w->landing?->product;
            $base = ['product' => (string) (($product ? ($product->showable_name ?: $product->title) : null) ?: $w->landing?->label() ?: $w->url),
                'landing' => (string) ($w->landing?->label() ?? ''), 'url' => $w->url];
            // «failing» (un primer fallo) todavía no se avisa: si hoy había vuelto a abrir, «Tu día» lo sigue diciendo
            if ($w->state === 'down' && $w->down_since !== null) {
                $out['down'][] = $base + ['reason' => $w->last_error, 'since' => $at($w->down_since)];
            } elseif ($w->state !== 'down' && $w->recovered_at !== null && $w->down_since !== null && $w->recovered_at->copy()->setTimezone($tz)->toDateString() === $today) {
                $out['recovered'][] = $base + ['from' => $at($w->down_since), 'to' => $at($w->recovered_at),
                    'minutes' => (int) round($w->down_since->diffInMinutes($w->recovered_at, true))];
            }
        }
        usort($out['down'], fn ($a, $b) => [$a['since'], $a['product']] <=> [$b['since'], $b['product']]);
        usort($out['recovered'], fn ($a, $b) => [$a['to'], $a['product']] <=> [$b['to'], $b['product']]);

        return $out;
    }

    /**
     * Abre todas a la vez. Por landing: el veredicto (StoreWatchRules::verdict) o null si no concluye (429).
     *
     * @return array<int, ?array{ok: bool, kind: string, reason: ?string}>
     */
    private function open(array $targets): array
    {
        if ($targets === []) {
            return [];
        }
        $responses = Http::pool(fn (Pool $pool) => array_map(fn (array $t) => $pool->as((string) $t['landing_id'])
            ->withUserAgent(StoreWatchRules::USER_AGENT)
            ->withHeaders(['Accept' => 'text/html,application/xhtml+xml'])
            ->timeout(StoreWatchRules::TIMEOUT)
            ->connectTimeout(StoreWatchRules::CONNECT_TIMEOUT)
            ->withOptions(['allow_redirects' => ['max' => 5, 'track_redirects' => true]])
            ->get($t['url']), array_values($targets)));
        $out = [];
        foreach ($targets as $id => $t) {
            $r = $responses[(string) $id] ?? null;
            if ($r instanceof Response) {
                $history = $r->header('X-Guzzle-Redirect-History');
                $final = $history !== '' ? (string) last(array_map('trim', explode(',', $history))) : (string) ($r->effectiveUri() ?? $t['url']);
                $out[$id] = StoreWatchRules::verdict($r->status(), (string) $r->body(), parse_url($final, PHP_URL_PATH) ?: null, null);
            } else {
                // cURL 28 es «tardó demasiado»; pero si ni siquiera conectó (o no encontró el dominio), es «no se pudo conectar»
                $message = strtolower($r instanceof Throwable ? $r->getMessage() : '');
                $timeout = (str_contains($message, 'curl error 28') || str_contains($message, 'timed out'))
                    && !str_contains($message, 'connection timed out') && !str_contains($message, 'resolving timed out');
                $out[$id] = StoreWatchRules::verdict(null, '', null, $timeout ? 'timeout' : 'connect');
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
        $rows = LandingWatch::all()->keyBy('landing_id');
        $changed = false;
        $fell = false;
        $bell = [];
        foreach ($targets as $id => $t) {
            /** @var LandingWatch $row */
            $row = $rows->get($id) ?? new LandingWatch(['landing_id' => $id, 'state' => 'off']);
            $before = $row->state;
            $row->fill(['product_id' => $t['product_id'], 'url' => mb_substr($t['url'], 0, 1000), 'domain' => $t['domain'], 'last_checked_at' => $now]);
            $v = $verdicts[$id] ?? null;
            $reason = mb_substr((string) ($v['reason'] ?? ''), 0, 255);
            if ($v === null) {
                // 429: no concluye nada
            } elseif ($v['ok']) {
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
        }
        foreach ($rows as $id => $row) {
            if (!isset($targets[$id]) && $row->state !== 'off') {
                $row->update(['state' => 'off']);
                $changed = true;
            }
        }
        // La marca del dueño gana sobre lo que se tilda solo (Calendar::withStatus): si hoy la tildó o la descartó y se cae otra
        // (o la misma otra vez), se borra para que «Tu día» la vuelva a mostrar pendiente
        $today = $now->setTimezone(config('app.timezone'))->toDateString();
        if ($fell && CalendarMark::where('item_key', self::ITEM)->whereDate('occurs_on', $today)->exists()) {
            app(Calendar::class)->unmark(self::ITEM, $today);
        }
        $sent = $bell !== [] ? $this->ring($bell, $now) : 0;
        if ($changed) {
            Calendar::forgetToday();
        }
        foreach (array_unique(array_filter(array_column($targets, 'domain'))) as $domain) {
            StoreDomain::updateOrCreate(['domain' => $domain], ['last_seen_at' => $now]);
        }

        return $sent;
    }

    /** La campanita: un solo aviso por vuelta a cada Admin activo, con la hora del primer fallo en «Tu hora». */
    private function ring(array $bell, CarbonImmutable $now): int
    {
        $zone = app(CalendarSettings::class)->timezone();
        $since = collect($bell)->map(fn (array $b) => $b['row']->down_since ?? $now)->min();
        $text = StoreWatchRules::downBell($bell, CarbonImmutable::instance($since)->setTimezone($zone)->format('G:i'), CalendarSettings::ZONES[$zone]);
        $sent = 0;
        try {
            foreach (self::owners() as $owner) {
                $owner->notify(new MetaWorkNotification('store_down', $text, '/calendario'));
                $sent++;
            }
        } catch (Throwable $e) {
            report($e);
        }
        foreach ($bell as $b) {
            $b['row']->update(['notified_down_at' => $now]);
        }

        return $sent;
    }
}

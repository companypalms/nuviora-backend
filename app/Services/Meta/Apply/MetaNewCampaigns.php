<?php

namespace App\Services\Meta\Apply;

use App\Models\City;
use App\Models\CreativeBatch;
use App\Models\Landing;
use App\Models\MetaAction;
use App\Models\MetaAd;
use App\Models\MetaAdAccount;
use App\Models\MetaAdset;
use App\Models\MetaAnalysis;
use App\Models\MetaCampaign;
use App\Models\Setting;
use App\Models\User;
use App\Services\Meta\Analysis\CreativeCalls;
use App\Services\Meta\Decisions\Rules\AdRules;
use App\Services\Meta\Landings\LandingUrl;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\Naming;
use App\Services\Meta\Upload\MetaUploadGateway;
use App\Services\Meta\Upload\MetaUploads;
use App\Services\Meta\Upload\UploadPlanner;
use App\Services\Meta\Upload\UploadRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * `.193` "Aprobar" para montar el testeo de un producto nuevo (dueño, 2026-11-29: "montar batch, montar campaña"):
 * - en cada ciudad, una campaña CBO nueva, APAGADA, con el nombre de siempre y el presupuesto de arranque (C × batches × el
 *   mínimo de tu regla), en la cuenta publicitaria que elijas para esa ciudad;
 * - en cada una, los batches del testeo, cada uno en un ad set copiado de la plantilla de esa ciudad (el ad set prendido más
 *   nuevo de una campaña prendida de esa ciudad en esa cuenta: su ubicación, su píxel y su optimización), con el gasto
 *   mínimo de tu C. Los sube la cola de "Aprobar y subir" (.155), con los ad sets prendidos dentro de la campaña apagada;
 * - el texto y el título los escribes tú o los propone la IA con la ficha (AdTextWriter), y los apruebas tú; la página y el
 *   Instagram son los del anuncio más nuevo de la plantilla.
 * Las campañas quedan apagadas: las prendes tú en el Administrador de anuncios cuando estén todos sus batches. Si una ciudad
 * falla, las otras siguen, y «Aprobar» otra vez hace solo las que faltan (nunca repite una campaña). Nunca borra nada.
 * La fila en meta_actions va con la misión + "#campaigns".
 */
class MetaNewCampaigns
{
    /** El de meta_actions. */
    public const KINDS = ['campaigns'];

    /** Lo que se agrega a la clave de la misión en meta_actions y en las subidas. */
    public const SUFFIX = '#campaigns';

    /** La última cuenta que elegiste en cada ciudad: la que se propone la próxima vez. */
    public const ACCOUNTS = 'meta.new_campaign_accounts';

    /** El texto del anuncio, como mucho. */
    public const BODY_MAX = 3000;

    /** @param ?\Closure $gateways fn (MetaConnection) => ChangeGateway (las pruebas ponen el suyo) */
    public function __construct(private ?\Closure $gateways = null)
    {
    }

    /** ¿La misión trae campañas nuevas que el sistema puede montar solo? */
    public static function handles(MetaAnalysis $analysis, string $key): bool
    {
        return !empty(self::item($analysis, self::base($key))['new_campaigns']);
    }

    /** La clave de la misión, sin "#campaigns". */
    public static function base(string $key): string
    {
        return str_ends_with($key, self::SUFFIX) ? substr($key, 0, -strlen(self::SUFFIX)) : $key;
    }

    /**
     * Lo que se va a crear con las cuentas que elegiste, y lo que lo impide.
     *
     * @param array{accounts?: array<string, int>, link?: ?string} $input
     */
    public function plan(MetaAnalysis $analysis, string $key, array $input = []): array
    {
        $key = self::base($key);
        $w = $this->work($analysis, $key, $input);
        $nc = $w['nc'];

        return [
            'on' => MetaApply::on(), 'upload_on' => MetaUploads::on(), 'simulated' => MetaUploadGateway::simulated(),
            'where' => $w['item']['where'] ?? null, 'title' => $w['item']['title'] ?? null, 'product' => $nc['product'],
            'budget' => $nc['budget'], 'min' => $nc['min'],
            'accounts' => array_map(fn (MetaAdAccount $a) => ['id' => $a->id, 'name' => $a->name ?: $a->actId(), 'connection' => $a->connection?->name],
                array_values($w['accounts'])),
            'cities' => array_map(fn (array $c) => ['city' => $c['city'], 'account_id' => $c['account']?->id, 'name' => $c['name'],
                'template' => $c['template'] ? ['adset' => $c['template']->name, 'campaign' => $c['template_campaign']?->name] : null,
                'done' => $c['done'], 'problems' => $c['problems']], $w['cities']),
            'batches' => array_map(fn (array $b) => ['code' => $b['code'], 'adset' => $b['adset_name'],
                'ads' => array_map(fn ($a) => ['code' => $a['code'], 'name' => $a['name'], 'file_ok' => $a['file_ok'], 'file_note' => $a['file_note']], $b['ads'])],
                $w['batches']),
            'link' => $w['link'], 'steps' => $w['steps'], 'problems' => $w['problems'], 'ready' => $w['problems'] === [],
            'action' => $w['action'] ? self::present($w['action']) : null,
        ];
    }

    /**
     * El dueño aprobó (con su texto, su título y el link): en cada ciudad que falta, la campaña apagada y sus subidas en cola.
     *
     * @param array{accounts?: array<string, int>, title?: ?string, body?: ?string, link?: ?string} $input
     */
    public function approve(MetaAnalysis $analysis, string $key, ?User $by, array $input = []): MetaAction
    {
        $key = self::base($key);
        $lock = Cache::lock('meta-campaigns:' . md5("{$analysis->id}|{$key}"), 600);
        if (!$lock->get()) {
            throw ValidationException::withMessages(['budget' => 'Ya se está haciendo: espera un momento.']);
        }
        try {
            $w = $this->work($analysis, $key, $input);
            if ($w['problems']) {
                throw ValidationException::withMessages(['budget' => $w['problems']]);
            }
            $texts = self::texts($input);
            $nc = $w['nc'];
            $action = $w['action'] ?? MetaAction::create([
                'meta_analysis_id' => $analysis->id, 'mission_key' => $key . self::SUFFIX, 'kind' => 'campaigns', 'campaign_meta_id' => '',
                'meta_ad_account_id' => $w['cities'][0]['account']?->id, 'status' => 'running', 'simulated' => MetaUploadGateway::simulated(),
                'requested_by' => $by?->id,
            ]);
            $action->forceFill(['before' => ['steps' => $w['steps'], 'budget' => $nc['budget'], 'texts' => $texts], 'status' => 'running', 'error' => null])->save();
            $cities = (array) ($action->after['cities'] ?? []);
            $errors = [];
            foreach ($w['cities'] as $c) {
                if ($c['done']) {
                    continue; // ya se creó: no se repite
                }
                try {
                    $id = $c['gateway']->createCampaign($c['act'], array_filter([
                        'name' => $c['name'], 'objective' => $c['template_campaign']->objective ?: 'OUTCOME_SALES',
                        'daily_budget' => ApplyRules::cents((float) $nc['budget']), 'bid_strategy' => $c['template_campaign']->meta['bid_strategy'] ?? null,
                    ]));
                } catch (MetaApiException|\InvalidArgumentException $e) {
                    $errors[] = "{$c['city']}: " . rtrim($e->getMessage(), '.') . '.';
                    continue;
                }
                $campaign = $this->saveCampaign($id, $c, $nc, $by);
                $uploads = [];
                foreach ($w['batches'] as $b) {
                    $uploads[] = MetaUploads::queue($this->uploadPlan($b, $campaign, $c, $nc, $texts), $id, $analysis, $key . self::SUFFIX, $by, false)->id;
                }
                $cities[$c['city']] = ['campaign_id' => $id, 'name' => $c['name'], 'account_id' => $c['account']->id, 'uploads' => $uploads];
                $action->forceFill(['after' => ['cities' => $cities], 'campaign_meta_id' => $action->campaign_meta_id ?: $id])->save();
            }
            $this->rememberAccounts($w['cities']);
            $status = match (true) {
                $errors === [] => 'done',
                $cities === [] => 'failed',
                default => 'partial',
            };
            $action->fill(['status' => $status, 'error' => $errors ? implode(' ', $errors) : null, 'finished_at' => now()])->save();
            MetaApply::bell(($w['item']['where'] ? "{$w['item']['where']}: " : '') . self::text($action));
            // Si las subidas ya terminaron mientras se creaban las campañas, su aviso sale ahora (una sola vez)
            if ($uploaded = MetaUploads::newCampaignsDone($analysis->id, $key . self::SUFFIX)) {
                MetaApply::bell($uploaded);
            }

            return $action;
        } finally {
            $lock->release();
        }
    }

    public static function present(MetaAction $a): array
    {
        return ['id' => $a->id, 'key' => $a->mission_key, 'status' => $a->status, 'text' => self::text($a), 'simulated' => $a->simulated,
            'can_retry' => in_array($a->status, ['failed', 'partial'], true), 'finished_at' => $a->finished_at?->toIso8601String()];
    }

    public static function text(MetaAction $a): string
    {
        $made = array_column((array) ($a->after['cities'] ?? []), 'name');
        $sim = $a->simulated ? ' (simulado: Meta no se tocó)' : '';
        $list = CreativeCalls::join(array_map(fn ($n) => "«{$n}»", $made));

        return match ($a->status) {
            'done' => 'Hecho en Meta por el sistema: ' . (count($made) === 1 ? "se creó la campaña {$list}" : 'se crearon las campañas ' . $list)
                . ", APAGADAS{$sim}. Sus batches se están subiendo: cuando estén todos, préndelas tú en el Administrador de anuncios.",
            'partial' => 'Se creó ' . $list . ", apagada{$sim}, pero no las demás: " . ($a->error ?: 'Meta no las creó.') . ' «Aprobar» otra vez hace solo las que faltan.',
            'failed' => 'No se pudo: ' . ($a->error ?: 'Meta no creó las campañas.') . ' Puedes volver a intentarlo.',
            default => 'Creando las campañas en Meta…',
        };
    }

    /**
     * El texto, el título y el link que aprobaste, revisados.
     *
     * @return array{title: ?string, body: string, landing_url: string}
     */
    public static function texts(array $input): array
    {
        $body = trim((string) ($input['body'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $link = trim((string) ($input['link'] ?? ''));
        $problems = [];
        if ($body === '') {
            $problems[] = 'Falta el texto del anuncio: escríbelo o pídele uno a la IA.';
        } elseif (mb_strlen($body) > self::BODY_MAX) {
            $problems[] = 'El texto del anuncio es muy largo (más de ' . self::BODY_MAX . ' letras).';
        }
        if (mb_strlen($title) > 255) {
            $problems[] = 'El título es muy largo.';
        }
        if (LandingUrl::normalize($link) === null) {
            $problems[] = 'El link no sirve: pega el link de la página del producto en tu tienda (no uno de WhatsApp, Facebook ni Instagram).';
        }
        if ($problems) {
            throw ValidationException::withMessages(['budget' => $problems]);
        }

        return ['title' => $title !== '' ? $title : null, 'body' => $body,
            'landing_url' => preg_match('#^https?://#i', $link) ? $link : 'https://' . ltrim($link, '/')];
    }

    /** Qué hay que crear, con lo que hay en el sistema y en Meta ahora, y lo que lo impide. */
    private function work(MetaAnalysis $analysis, string $key, array $input): array
    {
        $item = self::item($analysis, $key);
        $nc = $item['new_campaigns'] ?? null;
        if (!$item || !$nc) {
            throw ValidationException::withMessages(['budget' => 'Esta misión no monta campañas nuevas.']);
        }
        $action = MetaAction::where('meta_analysis_id', $analysis->id)->where('mission_key', $key . self::SUFFIX)->first();
        $made = (array) ($action?->after['cities'] ?? []);
        $problems = ApplyRules::basic(MetaApply::basicContext($analysis, $key, null));
        if (!MetaUploads::on()) {
            $problems[] = 'El interruptor «Subir a Meta» está apagado (Integraciones › Meta Ads › Conexiones): sin él no se suben los batches.';
        }
        if ($action && $action->status === 'done') {
            $problems = ['Las campañas de esta misión ya se crearon.'];
        } elseif ($action && $action->status === 'running') {
            $problems = ['Ya se está haciendo: espera un momento.'];
        }
        $short = (string) ($item['where'] ?? $nc['product']);
        $problems = [...$problems, ...array_values(array_filter([
            $nc['linked'] ? null : "Antes: pásale a tu asistente el link de {$short} en Shopify (así sus pedidos se suman a {$short}).",
            $nc['min'] !== null ? null : "Antes: pon el CPA de referencia de {$short} en Meta Ads › Productos y objetivos (sin él no se puede juzgar el testeo).",
            $nc['landing_pending'] ? "Antes: termina la landing de {$short} y márcala en la misión de producto nuevo." : null,
            $nc['min'] !== null && $nc['mult'] < 1 ? 'El presupuesto de arranque no alcanza para el gasto mínimo de los batches: revisa tu regla de arranque.' : null,
        ]))];

        $batches = $this->batches($nc['batches'], $problems);
        $accounts = MetaAdAccount::with('connection:id,name,scopes')->where('is_active', true)->whereNotNull('meta_connection_id')->orderBy('name')->get()
            ->keyBy('id')->all();
        $saved = (array) Setting::get(self::ACCOUNTS, []);
        $cities = [];
        foreach ($nc['cities'] as $cityName) {
            $cities[] = $this->city((string) $cityName, $nc, $accounts, (int) (($input['accounts'] ?? [])[$cityName] ?? $saved[$cityName] ?? 0), $made[$cityName] ?? null);
        }
        foreach ($cities as $c) {
            array_push($problems, ...array_map(fn ($p) => "{$c['city']}: {$p}", $c['problems']));
        }
        $n = count($batches);
        $todo = array_values(array_filter($cities, fn ($c) => !$c['done']));
        $steps = [
            'Se crea una campaña CBO APAGADA en ' . ($todo === [] ? 'cada ciudad' : CreativeCalls::join(array_map(fn ($c) => $c['city'], $todo)))
                . ($nc['budget'] !== null ? ', con ' . AdRules::money((float) $nc['budget']) . ' por día (tu C × ' . $n . ' batches × ' . AdRules::num((float) $nc['mult']) . ')' : '') . '.',
            "En cada una, los {$n} batches (" . CreativeCalls::join(array_map(fn ($b) => $b['code'], $batches)) . '), cada uno en su ad set copiado de la plantilla de esa ciudad'
                . ' (su ubicación, su píxel y su optimización)' . ($nc['min'] !== null ? ', con un gasto mínimo de ' . AdRules::money((float) $nc['min']) . ' por día' : '')
                . ', y sus anuncios con el texto, el título y el link que apruebas aquí.',
            'Las campañas quedan APAGADAS: cuando estén subidos todos sus batches, las prendes tú en el Administrador de anuncios.',
        ];

        return ['item' => $item, 'nc' => $nc, 'action' => $action, 'accounts' => $accounts, 'cities' => $cities, 'batches' => $batches,
            'link' => self::suggestedLink((int) $nc['product_id']), 'steps' => $steps, 'problems' => array_values(array_unique($problems))];
    }

    /** Una ciudad: su cuenta, su plantilla y lo que falta. */
    private function city(string $cityName, array $nc, array $accounts, int $chosen, ?array $made): array
    {
        $c = ['city' => $cityName, 'account' => null, 'name' => Naming::campaign($nc['product'], $cityName, $nc['date'] ?? 'today'),
            'template' => null, 'template_campaign' => null, 'source' => null, 'gateway' => null, 'act' => null, 'done' => $made !== null, 'problems' => []];
        if ($made !== null) {
            return ['name' => $made['name'] ?? $c['name'], 'account' => $accounts[$made['account_id'] ?? 0] ?? null] + $c;
        }
        $city = City::where('name', $cityName)->first();
        if (!$city) {
            return ['problems' => ['no encuentro la ciudad en el sistema.']] + $c;
        }
        $account = $accounts[$chosen] ?? $accounts[$this->usualAccount($city->id)] ?? null;
        if (!$account) {
            return ['problems' => ['elige la cuenta publicitaria.']] + $c;
        }
        $c['account'] = $account;
        $c['act'] = $account->actId();
        $template = MetaAdset::query()->join('meta_campaigns as c', 'c.meta_id', '=', 'meta_adsets.campaign_meta_id')
            ->where('meta_adsets.meta_ad_account_id', $account->id)->where('c.city_id', $city->id)->whereNotNull('c.product_id')
            ->where('c.effective_status', 'ACTIVE')->whereNull('c.missing_since')
            ->where('meta_adsets.effective_status', 'ACTIVE')->whereNull('meta_adsets.missing_since')
            ->orderByDesc('meta_adsets.created_time')->orderByDesc('meta_adsets.id')->select('meta_adsets.*')->first();
        $c['template'] = $template;
        $c['template_campaign'] = $template ? MetaCampaign::where('meta_id', $template->campaign_meta_id)->first() : null;
        $c['source'] = $template ? MetaAd::where('adset_meta_id', $template->meta_id)->whereNull('missing_since')->whereNotNull('meta_creative_id')
            ->orderByDesc('created_time')->orderByDesc('id')->first() : null;
        $p = [];
        if (!$account->connection) {
            $p[] = "la cuenta «{$account->name}» no tiene conexión.";
        } elseif (UploadRules::canUpload($account->connection->scopes) === false) {
            $p[] = "la conexión «{$account->connection->name}» solo lee: le falta el permiso ads_management (GUIA-PERMISO-META.md).";
        } else {
            $c['gateway'] = $this->gateway($account->connection);
        }
        if ($account->currency && strtoupper($account->currency) !== 'USD') {
            $p[] = "la cuenta «{$account->name}» está en {$account->currency}, no en dólares: esta ciudad se monta a mano.";
        }
        if ($account->account_status !== null && (int) $account->account_status !== 1) {
            $p[] = "la cuenta «{$account->name}» no está activa en Meta (desactivada, en revisión o con deuda): revísala o elige otra.";
        }
        if (!$template) {
            $p[] = "en la cuenta «{$account->name}» no hay una campaña prendida de esta ciudad de donde copiar la ubicación y el píxel: elige otra cuenta o monta esta ciudad a mano.";
        } elseif (UploadRules::campaignBudget($c['template_campaign']?->meta) === null || ApplyRules::dollars($c['template_campaign']?->meta['lifetime_budget'] ?? null) !== null) {
            $p[] = "la campaña plantilla «{$c['template_campaign']?->name}» no reparte el presupuesto por día desde la campaña (CBO).";
        } elseif (!$c['source']) {
            $p[] = "el ad set plantilla «{$template->name}» no tiene un anuncio de donde sacar la página y el Instagram.";
        }
        if (MetaCampaign::where('name', $c['name'])->whereNull('missing_since')->exists()) {
            $p[] = "ya hay una campaña «{$c['name']}».";
        }

        return ['problems' => $p] + $c;
    }

    /** Los batches del testeo, con sus anuncios y sus archivos (lo que falta va a $problems). */
    private function batches(array $codes, array &$problems): array
    {
        $out = [];
        $planner = new UploadPlanner();
        foreach ($codes as $code) {
            $batch = preg_match('/^B(\d+)$/', (string) $code, $m) ? CreativeBatch::with('pieces')->where('number', (int) $m[1])->first() : null;
            if (!$batch) {
                $problems[] = "No encuentro el batch {$code}.";
                continue;
            }
            if ($batch->status !== 'bank') {
                $problems[] = "{$code}: ya no está en la banca.";
            }
            if (!$batch->angle_code) {
                $problems[] = "{$code}: no tiene ángulo.";
            }
            ['ads' => $ads, 'problems' => $files] = $planner->files($batch);
            array_push($problems, ...array_map(fn ($p) => "{$code}: {$p}", $files));
            $out[] = ['batch' => $batch, 'code' => (string) $code, 'adset_name' => UploadRules::adsetName((string) $code, $batch->angle_code), 'ads' => $ads];
        }

        return $out;
    }

    /** Lo que sube la cola (.155) para un batch en la campaña nueva de una ciudad. */
    private function uploadPlan(array $b, MetaCampaign $campaign, array $c, array $nc, array $texts): array
    {
        $account = $c['account'];
        $source = $c['source'];

        return [
            'batch' => ['id' => $b['batch']->id, 'code' => $b['code'], 'product' => $nc['product'], 'angle' => $b['batch']->angle_code, 'city' => $c['city'], 'reference' => null],
            'campaign' => ['meta_id' => $campaign->meta_id, 'name' => $campaign->name, 'budget' => (float) $nc['budget']],
            'account' => ['id' => $account->id, 'meta_id' => $account->meta_id, 'name' => $account->name, 'connection' => $account->connection?->name, 'can_upload' => true],
            'min_spend' => (float) $nc['min'], 'paused' => false, 'new_campaign' => true,
            'template_adset' => ['meta_id' => $c['template']->meta_id, 'name' => $c['template']->name, 'optimization_goal' => $c['template']->optimization_goal],
            'adset_name' => $b['adset_name'], 'status' => UploadRules::STATUS,
            'texts' => ['from' => 'el texto que aprobaste', 'title' => $texts['title'], 'body' => $texts['body'], 'landing_url' => $texts['landing_url'],
                'url_tags' => UploadRules::urlTags($source->url_tags), 'creative_id' => $source->meta_creative_id],
            'ads' => $b['ads'], 'problems' => [], 'warnings' => [], 'ready' => true,
        ];
    }

    /** La campaña nueva en el sistema, ya con su producto y su ciudad (la lectura de cada 30 minutos la completa). */
    private function saveCampaign(string $id, array $c, array $nc, ?User $by): MetaCampaign
    {
        $campaign = MetaCampaign::firstOrNew(['meta_id' => $id]);
        $campaign->forceFill([
            'meta_ad_account_id' => $c['account']->id, 'name' => $c['name'], 'status' => 'PAUSED', 'effective_status' => 'PAUSED',
            'objective' => $c['template_campaign']->objective ?: 'OUTCOME_SALES', 'product_id' => (int) $nc['product_id'],
            'city_id' => City::where('name', $c['city'])->value('id'), 'classified_by' => $by?->id, 'classified_at' => now(),
            'created_time' => now(), 'last_known_state' => 'PAUSED', 'last_seen_at' => now(), 'missing_since' => null,
            'meta' => array_filter(['daily_budget' => (string) ApplyRules::cents((float) $nc['budget']), 'bid_strategy' => $c['template_campaign']->meta['bid_strategy'] ?? null]),
        ])->save();

        return $campaign;
    }

    /** La cuenta que elegiste en cada ciudad queda para la próxima vez. */
    private function rememberAccounts(array $cities): void
    {
        $saved = (array) Setting::get(self::ACCOUNTS, []);
        foreach ($cities as $c) {
            if ($c['account']) {
                $saved[$c['city']] = $c['account']->id;
            }
        }
        Setting::set(self::ACCOUNTS, $saved);
    }

    /** Sin elegir: la cuenta del ad set prendido más nuevo de esa ciudad. */
    private function usualAccount(int $cityId): int
    {
        return (int) MetaAdset::query()->join('meta_campaigns as c', 'c.meta_id', '=', 'meta_adsets.campaign_meta_id')
            ->where('c.city_id', $cityId)->whereNotNull('c.product_id')->where('c.effective_status', 'ACTIVE')->whereNull('c.missing_since')
            ->where('meta_adsets.effective_status', 'ACTIVE')->whereNull('meta_adsets.missing_since')
            ->orderByDesc('meta_adsets.created_time')->orderByDesc('meta_adsets.id')->value('meta_adsets.meta_ad_account_id');
    }

    /** El link que se propone: la página del producto que ya conoce el sistema (la base, sin ángulo, si la hay). */
    private static function suggestedLink(int $productId): ?string
    {
        return Landing::where('product_id', $productId)->orderByRaw('angle_code IS NULL DESC')->orderByDesc('id')->value('url');
    }

    private static function item(MetaAnalysis $analysis, string $key): ?array
    {
        return collect($analysis->urgent ?? [])->firstWhere('key', $key);
    }

    private function gateway($connection): ChangeGateway
    {
        return $this->gateways ? ($this->gateways)($connection) : MetaChangeGateway::for($connection);
    }
}

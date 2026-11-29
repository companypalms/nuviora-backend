<?php

namespace App\Services\Meta\Apply;

use App\Models\MetaAction;
use App\Models\MetaAd;
use App\Models\MetaAdset;
use App\Models\MetaAnalysis;
use App\Models\MetaCampaign;
use App\Models\User;
use App\Services\Meta\Decisions\Rules\AdRules;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\Upload\MetaUploadGateway;
use App\Services\Meta\Upload\UploadRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * `.192` "Aprobar" para revivir y duplicar (dueño, 2026-11-29: "si apruebo, entonces directamente modifica en meta…
 * revivir anuncio"):
 * - Revivir un ganador que descansa: un anuncio nuevo con su mismo creativo, o sea su mismo post (conserva sus comentarios y
 *   sus «me gusta»), en su mismo conjunto si ahí no queda nada prendido, o en una copia del conjunto si lo hay.
 * - Duplicar un batch de otra ciudad: un conjunto nuevo en esta campaña, copiado de uno de aquí (así conserva la ubicación
 *   de esta ciudad), con el nombre y los anuncios prendidos del de allá (sus mismos posts) y el gasto mínimo. Solo dentro de
 *   la misma cuenta publicitaria: los creativos de otra cuenta no se pueden usar.
 * Antes se ve qué se va a crear; si algo falla a mitad, lo creado queda apagado y se dice qué revisar (no se reintenta
 * solo, para no duplicar). Nunca borra nada.
 * La fila en meta_actions va con la misión + "#create" (una misión que poda y duplica tiene las dos cosas).
 */
class MetaCreate
{
    /** Los de meta_actions. */
    public const KINDS = ['revive', 'duplicate'];

    /** Lo que se agrega a la clave de la misión en meta_actions. */
    public const SUFFIX = '#create';

    private const AD_FIELDS = 'id,name,status,effective_status,adset_id,campaign_id,creative{id}';
    private const ADSET_FIELDS = 'id,name,status,effective_status,campaign_id';

    /** @param ?\Closure $gateways fn (MetaConnection) => ChangeGateway (las pruebas ponen el suyo) */
    public function __construct(private ?\Closure $gateways = null)
    {
    }

    /** ¿La misión trae algo que el sistema puede crear solo? */
    public static function handles(MetaAnalysis $analysis, string $key): bool
    {
        $item = collect($analysis->urgent ?? [])->firstWhere('key', self::base($key));

        return !empty($item['revive_ad']) || !empty($item['duplicate']);
    }

    /** La clave de la misión, sin "#create". */
    public static function base(string $key): string
    {
        return str_ends_with($key, self::SUFFIX) ? substr($key, 0, -strlen(self::SUFFIX)) : $key;
    }

    /** Lo que se va a crear y lo que lo impide. */
    public function plan(MetaAnalysis $analysis, string $key): array
    {
        $key = self::base($key);
        [$item, $work] = $this->work($analysis, $key);

        return ['on' => MetaApply::on(), 'simulated' => MetaUploadGateway::simulated(), 'type' => $work['type'], 'where' => $item['where'] ?? null,
            'title' => $item['title'] ?? null, 'steps' => $work['steps'], 'problems' => $work['problems'], 'ready' => $work['problems'] === []];
    }

    /** El dueño aprobó: se crea en Meta y se confirma leyendo otra vez. */
    public function approve(MetaAnalysis $analysis, string $key, ?User $by): MetaAction
    {
        $key = self::base($key);
        $lock = Cache::lock('meta-create:' . md5("{$analysis->id}|{$key}"), 300);
        if (!$lock->get()) {
            throw ValidationException::withMessages(['budget' => 'Ya se está haciendo: espera un momento.']);
        }
        try {
            if (MetaAction::where('meta_analysis_id', $analysis->id)->where('mission_key', $key . self::SUFFIX)->exists()) {
                throw ValidationException::withMessages(['budget' => 'Esta misión ya se aprobó.']);
            }
            [$item, $work] = $this->work($analysis, $key);
            if ($work['problems']) {
                throw ValidationException::withMessages(['budget' => $work['problems']]);
            }
            $action = MetaAction::create([
                'meta_analysis_id' => $analysis->id, 'mission_key' => $key . self::SUFFIX, 'kind' => $work['type'],
                'campaign_meta_id' => $work['campaign']->meta_id, 'meta_ad_account_id' => $work['campaign']->meta_ad_account_id,
                'before' => ['steps' => $work['steps']], 'status' => 'running', 'simulated' => MetaUploadGateway::simulated(), 'requested_by' => $by?->id,
            ]);
            [$status, $created, $error] = $work['type'] === 'revive' ? $this->revive($work) : $this->duplicate($work);
            $action->fill(['status' => $status, 'after' => ['created' => $created], 'error' => $error, 'finished_at' => now()])->save();
            if ($status === 'done' && ($item['kind'] ?? null) === 'revive') {
                MetaApply::markDone($analysis, $key, $action->simulated);
            }
            MetaApply::bell(($item['where'] ? "{$item['where']}: " : '') . self::text($action));

            return $action;
        } finally {
            $lock->release();
        }
    }

    public static function present(MetaAction $a): array
    {
        return ['id' => $a->id, 'key' => $a->mission_key, 'status' => $a->status, 'text' => self::text($a), 'simulated' => $a->simulated,
            'can_retry' => false, 'finished_at' => $a->finished_at?->toIso8601String()];
    }

    public static function text(MetaAction $a): string
    {
        $c = (array) ($a->after['created'] ?? []);
        $sim = $a->simulated ? ' (simulado: Meta no se tocó)' : '';
        $what = $a->kind === 'revive' ? 'se revivió «' . ($c['ad_name'] ?? 'el anuncio') . '» con su mismo post'
            : 'se duplicó «' . ($c['adset_name'] ?? 'el batch') . '» con ' . (($c['ads'] ?? 0) === 1 ? '1 anuncio' : (($c['ads'] ?? 0) . ' anuncios'));

        return match ($a->status) {
            'done' => "Hecho en Meta por el sistema: {$what}, prendido{$sim}.",
            'failed' => 'No se pudo: ' . ($a->error ?: 'Meta no lo creó.') . (!empty($c['adset']) ? ' Lo que alcanzó a crearse quedó apagado: revísalo en el Administrador de anuncios.' : ''),
            'unknown' => 'Se creó, pero no se pudo confirmar que quedó prendido: míralo en el Administrador de anuncios.',
            default => 'Creando en Meta…',
        };
    }

    /** Qué hay que hacer, leído en Meta ahora, y lo que lo impide. @return array{0: array, 1: array} */
    private function work(MetaAnalysis $analysis, string $key): array
    {
        $item = collect($analysis->urgent ?? [])->firstWhere('key', $key);
        if (!$item || (empty($item['revive_ad']) && empty($item['duplicate']))) {
            throw ValidationException::withMessages(['budget' => 'Esta misión no tiene nada que el sistema pueda crear solo.']);
        }
        $revive = !empty($item['revive_ad']);
        $target = $revive ? $item['revive_ad'] : $item['duplicate'][0];
        $campaign = MetaCampaign::with('account.connection')->where('meta_id', (string) $target['campaign'])->first();
        $gateway = $campaign?->account?->connection ? $this->gateway($campaign->account->connection) : null;
        $work = ['type' => $revive ? 'revive' : 'duplicate', 'campaign' => $campaign, 'gateway' => $gateway, 'steps' => [], 'problems' => [],
            'act' => $campaign?->account ? $campaign->account->actId() : null];

        $scopes = null;
        try {
            $scopes = $gateway?->scopes();
        } catch (MetaApiException $e) {
            $scopes = null;
        }
        $basic = ApplyRules::basic(MetaApply::basicContext($analysis, $key, $scopes ?? $campaign?->account?->connection?->scopes));
        if ($basic) {
            return [$item, ['problems' => $basic] + $work];
        }
        if (!$campaign || !$gateway) {
            return [$item, ['problems' => ['La campaña de esta misión no está en el sistema o su cuenta no tiene conexión.']] + $work];
        }
        try {
            return [$item, $revive ? $this->reviveWork($analysis, $target, $work) : $this->duplicateWork($analysis, $target, $work)];
        } catch (MetaApiException $e) {
            return [$item, ['problems' => ['No se pudo leer en Meta: ' . $e->getMessage() . ' Vuelve a intentarlo en unos minutos.']] + $work];
        }
    }

    private function reviveWork(MetaAnalysis $analysis, array $t, array $work): array
    {
        $g = $work['gateway'];
        $ad = $g->read((string) $t['ad'], self::AD_FIELDS);
        if ($ad === []) {
            return ['problems' => ['El anuncio ya no está en Meta: no se puede revivir.']] + $work;
        }
        $creative = (string) ($ad['creative']['id'] ?? MetaAd::where('meta_id', (string) $t['ad'])->value('meta_creative_id') ?? '');
        $setId = (string) ($ad['adset_id'] ?? $t['adset']);
        $set = $g->read($setId, self::ADSET_FIELDS);
        $copyName = (string) $ad['name'] . ' - Copia';
        $problems = [];
        if (($ad['status'] ?? null) === 'ACTIVE') {
            $problems[] = 'El anuncio ya está prendido: no hace falta revivirlo.';
        }
        if ($creative === '') {
            $problems[] = 'Meta no dice cuál es el creativo del anuncio: revívelo a mano.';
        }
        if (MetaAd::where('campaign_meta_id', (string) $t['campaign'])->where('name', $copyName)->where('created_time', '>=', $analysis->created_at ?? now())->exists()) {
            $problems[] = 'Ya se revivió hoy (está «' . $copyName . '»).';
        }
        // Si en su conjunto quedó algo prendido, va en una copia del conjunto, para no moverle el aprendizaje a los otros
        $busy = MetaAd::where('adset_meta_id', $setId)->where('meta_id', '!=', (string) $t['ad'])->whereNull('missing_since')->where('status', 'ACTIVE')->exists();
        $same = ($t['where'] ?? 'new') === 'same' && !$busy && $set !== [];
        $setName = (string) ($set['name'] ?? MetaAdset::where('meta_id', $setId)->value('name') ?? 'su conjunto');
        $steps = $same
            ? ['Se crea «' . $copyName . "» en su mismo conjunto «{$setName}», con el mismo post (conserva sus comentarios y sus «me gusta»).",
                ($set['status'] ?? null) === 'ACTIVE' ? 'El conjunto ya está prendido.' : "Se prende el conjunto «{$setName}», que está apagado."]
            : ["Se copia el conjunto «{$setName}» en la misma campaña (apagado, sin anuncios): «{$setName} - Copia».",
                'Se crea «' . $copyName . '» ahí, con el mismo post (conserva sus comentarios y sus «me gusta»).', 'Se prende el conjunto nuevo.'];
        $steps[] = 'No se toca el presupuesto: se juzga como un creativo nuevo, con las reglas de siempre.';

        return ['steps' => $steps, 'problems' => $problems, 'same' => $same, 'set_id' => $setId, 'set_name' => $setName, 'set_active' => ($set['status'] ?? null) === 'ACTIVE',
            'creative' => $creative, 'copy_name' => $copyName] + $work;
    }

    private function duplicateWork(MetaAnalysis $analysis, array $t, array $work): array
    {
        $g = $work['gateway'];
        $campaign = $work['campaign'];
        $source = MetaAdset::where('meta_id', (string) $t['adset'])->first();
        $problems = [];
        if (!$source) {
            return ['problems' => ['El conjunto de la otra ciudad ya no está en el sistema.']] + $work;
        }
        if ((int) $source->meta_ad_account_id !== (int) $campaign->meta_ad_account_id) {
            $problems[] = 'El batch de la otra ciudad está en otra cuenta publicitaria: sus creativos no se pueden usar aquí. Súbelo desde la banca o hazlo a mano.';
        }
        $code = strtoupper((string) strtok(trim((string) $source->name), ' '));
        if (MetaAdset::where('campaign_meta_id', (string) $campaign->meta_id)->whereNull('missing_since')->get(['name'])
            ->contains(fn ($s) => UploadRules::sameAdset((string) $s->name, (string) $source->name))) {
            $problems[] = "{$code} ya está en esta campaña.";
        }
        $ads = MetaAd::where('adset_meta_id', (string) $source->meta_id)->whereNull('missing_since')->where('status', 'ACTIVE')
            ->whereNotNull('meta_creative_id')->orderBy('name')->get(['name', 'meta_creative_id']);
        if ($ads->isEmpty()) {
            $problems[] = 'El conjunto de la otra ciudad no tiene anuncios prendidos para duplicar.';
        }
        // El conjunto de aquí que se copia (para que conserve la ubicación y la configuración de esta ciudad): el más nuevo prendido
        $template = MetaAdset::where('campaign_meta_id', (string) $campaign->meta_id)->whereNull('missing_since')->where('status', 'ACTIVE')
            ->orderByDesc('created_time')->orderByDesc('id')->first();
        if (!$template) {
            $problems[] = 'Esta campaña no tiene un conjunto prendido del que copiar la configuración.';
        } elseif (($g->read((string) $template->meta_id, self::ADSET_FIELDS)['status'] ?? null) !== 'ACTIVE') {
            $problems[] = "El conjunto «{$template->name}» ya no está prendido en Meta: vuelve a analizar.";
        }
        $min = isset($t['min']) ? (float) $t['min'] : null;
        $steps = [
            'Se copia el conjunto «' . ($template->name ?? '—') . '» de esta campaña (apagado, sin anuncios), para que conserve la ubicación de esta ciudad.',
            "Se le pone el nombre «{$source->name}»" . ($min ? ' y el gasto mínimo de ' . AdRules::money($min) . ' por día' : '') . '.',
            'Se crean ' . ($ads->count() === 1 ? 'su anuncio' : "sus {$ads->count()} anuncios") . ' con los mismos posts de allá: ' . $ads->pluck('name')->implode(', ') . '.',
            'Se prende el conjunto nuevo.',
        ];

        return ['steps' => $steps, 'problems' => $problems, 'template' => $template?->meta_id, 'name' => (string) $source->name, 'min' => $min,
            'ads' => $ads->map(fn ($a) => ['name' => (string) $a->name, 'creative' => (string) $a->meta_creative_id])->all()] + $work;
    }

    /** @return array{0: string, 1: array, 2: ?string} el estado, lo creado y el error */
    private function revive(array $w): array
    {
        $g = $w['gateway'];
        $created = ['ad_name' => $w['copy_name']];
        try {
            $set = $w['set_id'];
            if (!$w['same']) {
                $set = $g->copyAdset($w['set_id'], (string) $w['campaign']->meta_id);
                $created['adset'] = $set;
                $g->updateAdset($set, ['name' => $w['set_name'] . ' - Copia']);
            }
            $created['ad'] = $g->createAd((string) $w['act'], $set, $w['copy_name'], $w['creative']);
            if (!$w['same'] || !$w['set_active']) {
                $g->updateAdset($set, ['status' => 'ACTIVE']);
            }
            $after = $g->read($created['ad'], self::AD_FIELDS);

            return [($after['status'] ?? null) === 'ACTIVE' ? 'done' : 'unknown', $created, null];
        } catch (MetaApiException|\InvalidArgumentException $e) {
            return ['failed', $created, $e->getMessage()];
        }
    }

    /** @return array{0: string, 1: array, 2: ?string} */
    private function duplicate(array $w): array
    {
        $g = $w['gateway'];
        $created = ['adset_name' => $w['name'], 'ads' => 0];
        try {
            $set = $g->copyAdset((string) $w['template'], (string) $w['campaign']->meta_id);
            $created['adset'] = $set;
            $g->updateAdset($set, ['name' => $w['name']] + ($w['min'] ? ['daily_min_spend_target' => ApplyRules::cents($w['min'])] : []));
            foreach ($w['ads'] as $ad) {
                $created['ad_ids'][] = $g->createAd((string) $w['act'], $set, $ad['name'], $ad['creative']);
                $created['ads']++;
            }
            $g->updateAdset($set, ['status' => 'ACTIVE']);
            $after = $g->read($set, self::ADSET_FIELDS);

            return [($after['status'] ?? null) === 'ACTIVE' ? 'done' : 'unknown', $created, null];
        } catch (MetaApiException|\InvalidArgumentException $e) {
            return ['failed', $created, $e->getMessage()];
        }
    }

    private function gateway($connection): ChangeGateway
    {
        return $this->gateways ? ($this->gateways)($connection) : MetaChangeGateway::for($connection);
    }
}

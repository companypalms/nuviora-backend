<?php

namespace App\Services\Meta\Apply;

use App\Models\MetaAction;
use App\Models\MetaAd;
use App\Models\MetaAdset;
use App\Models\MetaAnalysis;
use App\Models\MetaCampaign;
use App\Models\MetaConnection;
use App\Models\MetaUpload;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\Rules\AdRules;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaSnapshots;
use App\Services\Meta\Upload\MetaUploadGateway;
use App\Services\Meta\Upload\UploadRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `.190` "Aprobar" en las misiones de presupuesto (dueño, 2026-11-29: "que los análisis de meta me den un botón para
 * aprobar, y si apruebo, entonces directamente modifica en meta"):
 * - La misión trae lo que pide (UrgentList: budget = campaña, de cuánto, a cuánto).
 * - plan(): lo que hay en Meta ahora, lo que se va a cambiar y lo que lo impide (ApplyRules).
 * - approve(): vuelve a revisar todo con lo que hay en Meta en ese momento, cambia el presupuesto (MetaWriter: como mucho
 *   20 %), vuelve a leer para saber cómo quedó (hecho, no se hizo o no se sabe: nunca lo reintenta solo), guarda la foto
 *   para que la espera entre cambios grandes corra desde ya, marca la misión "Lo hizo el sistema" y avisa en la campanita.
 * - El interruptor «Cambiar presupuestos» viene apagado; solo el Administrador aprueba.
 * - meta-ads-4 (la versión del botón Aprobar, .238): la espera entre cambios grandes es la de «Reglas» (change_wait_hours) y solo
 *   cuentan los cambios grandes del sistema (recentBig); apagar anuncios o quitar un gasto mínimo no la frenan.
 * - meta-ads-5: «Baja el presupuesto a $25,00 por día» con gastos mínimos que no caben en $25 (MetaDecisions::floorMins):
 *   primero los quita (MetaTurnOff::removeMins, su fila es la clave de la misión + '#min') y, solo si los quitó todos, baja.
 */
class MetaApply
{
    /** @param ?\Closure $gateways fn (MetaConnection) => ChangeGateway (las pruebas ponen el suyo) */
    public function __construct(private ?\Closure $gateways = null)
    {
    }

    public static function on(): bool
    {
        return (bool) Setting::get(ApplyRules::ENABLED, false);
    }

    public static function setOn(bool $on): void
    {
        Setting::set(ApplyRules::ENABLED, $on);
    }

    /** Lo que se va a cambiar, con lo que hay en Meta ahora y lo que lo impide. */
    public function plan(MetaAnalysis $analysis, string $key): array
    {
        [$item, $campaignId, $from, $to] = $this->mission($analysis, $key);
        $campaign = MetaCampaign::with('account.connection')->where('meta_id', $campaignId)->first();
        $ctx = $this->context($analysis, $key, $item, $campaign, $from, $to);
        $problems = ApplyRules::refusals($ctx);

        return [
            'on' => self::on(), 'simulated' => MetaUploadGateway::simulated(),
            'campaign' => ['meta_id' => $campaignId, 'name' => $ctx['live']['name'] ?? $campaign?->name, 'account' => $campaign?->account?->name],
            'where' => $item['where'] ?? null, 'kind' => $item['kind'], 'title' => $item['title'] ?? null,
            'from' => $from, 'to' => $to, 'pct' => round(ApplyRules::pct($from, $to), 1),
            'live' => ApplyRules::dollars($ctx['live']['daily_budget'] ?? null),
            'checks' => ApplyRules::checks($ctx['wait_hours'], $ctx['mins'] !== []), 'problems' => $problems, 'ready' => $problems === [],
            // meta-ads-5: los gastos mínimos que se quitan antes de bajar (leídos en Meta ahora) y lo que suman los que quedan
            'mins' => array_map(fn ($m) => ['id' => $m['id'], 'name' => $m['name'], 'min' => $m['min'], 'todo' => $m['todo'], 'note' => $m['note']], $ctx['mins']),
            'mins_left' => $ctx['min_spend'],
            // Revisión del botón Aprobar (.238): si los que quedan caben (la ventana solo dice «caben» cuando es así; si no, sale el "no")
            'mins_fit' => ApplyRules::minsFit($to, $ctx['min_spend']),
        ];
    }

    /** El dueño aprobó: se cambia en Meta, si todo sigue igual que en el análisis. */
    public function approve(MetaAnalysis $analysis, string $key, ?User $by): MetaAction
    {
        [$item, $campaignId, $from, $to] = $this->mission($analysis, $key);
        // meta-ads-5: 120 segundos, porque antes de bajar puede quitar varios gastos mínimos (cada uno se escribe y se vuelve a leer)
        $lock = Cache::lock("meta-apply:{$campaignId}", 120);
        if (!$lock->get()) {
            throw ValidationException::withMessages(['budget' => 'Ya se está cambiando esta campaña: espera un momento.']);
        }
        try {
            $existing = MetaAction::where('meta_analysis_id', $analysis->id)->where('mission_key', $key)->first();
            if ($existing && $existing->status !== 'failed') {
                throw ValidationException::withMessages(['budget' => 'Esta misión ya se aprobó.']);
            }
            $campaign = MetaCampaign::with('account.connection')->where('meta_id', $campaignId)->first();
            $connection = $campaign?->account?->connection;
            $gateway = $connection ? $this->gateway($connection) : null;
            $ctx = $this->context($analysis, $key, $item, $campaign, $from, $to, $gateway);
            if ($problems = ApplyRules::refusals($ctx)) {
                throw ValidationException::withMessages(['budget' => $problems]);
            }
            $fromCents = (int) $ctx['live']['daily_budget'];
            $toCents = ApplyRules::cents($to);

            $action = $existing ?? new MetaAction(['meta_analysis_id' => $analysis->id, 'mission_key' => $key]);
            $action->fill([
                'kind' => $item['kind'], 'campaign_meta_id' => $campaignId, 'meta_ad_account_id' => $campaign->meta_ad_account_id,
                'before' => ['budget' => $fromCents / 100], 'after' => ['budget' => $to], 'status' => 'running', 'error' => null,
                'simulated' => MetaUploadGateway::simulated(), 'requested_by' => $by?->id, 'finished_at' => null,
            ])->save();

            // meta-ads-5: los gastos mínimos que no caben, primero. Si Meta no quita alguno, el presupuesto no se toca
            $mins = null;
            if ($todo = array_values(array_filter($ctx['mins'], fn ($m) => $m['todo']))) {
                $mins = (new MetaTurnOff($this->gateways))->removeMins($analysis, $key, $todo, $by);
                if ($mins->status !== 'done') {
                    $failed = collect($mins->after['targets'] ?? [])->first(fn ($r) => !($r['ok'] ?? false));
                    $action->fill(['status' => 'failed', 'finished_at' => now(), 'error' => 'antes hay que quitar el gasto mínimo de «' . ($failed['name'] ?? $failed['id'] ?? '')
                        . '» y Meta no lo quitó (' . rtrim((string) ($failed['error'] ?? $mins->error ?? 'Meta no lo cambió'), '.') . ')'])->save();
                    $this->notify($action, $ctx['live']['name'] ?? $campaign->name, $mins);

                    return $action;
                }
            }
            $mins ??= MetaAction::where('meta_analysis_id', $analysis->id)->where('mission_key', $key . MetaTurnOff::MIN_SUFFIX)->first();

            $error = null;
            try {
                $gateway->campaignBudget($campaignId, $fromCents, $toCents, !empty($item['budget']['floor']));
            } catch (MetaApiException|\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
            // Lo que diga Meta al volver a leer es la verdad: hecho, no se hizo, o no se sabe (eso nunca se reintenta solo)
            try {
                $after = $gateway->campaign($campaignId);
            } catch (MetaApiException $e) {
                $after = null;
            }
            $now = $after !== null && is_numeric($after['daily_budget'] ?? null) ? (int) $after['daily_budget'] : null;
            $status = match (true) {
                $now === $toCents => 'done',
                $now === $fromCents => 'failed',
                default => 'unknown',
            };
            $action->fill(['status' => $status, 'error' => $status === 'done' ? null : ($error ?? ($status === 'failed' ? 'Meta no lo cambió.' : null)),
                'finished_at' => now()])->save();
            if ($status === 'done') {
                $this->done($action, $campaign, $after, $analysis, $key);
            }
            $this->notify($action, $ctx['live']['name'] ?? $campaign->name, $mins);

            return $action;
        } finally {
            $lock->release();
        }
    }

    /** Los cambios de un análisis, para mostrar en cada misión cómo terminó. */
    public function view(MetaAnalysis $analysis): array
    {
        return MetaAction::where('meta_analysis_id', $analysis->id)->orderBy('id')->get()->map(fn (MetaAction $a) => self::present($a))->all();
    }

    public static function present(MetaAction $a): array
    {
        if (in_array($a->kind, MetaTurnOff::KINDS, true)) {
            return MetaTurnOff::present($a); // .191: apagar y quitar el gasto mínimo
        }
        if (in_array($a->kind, MetaCreate::KINDS, true)) {
            return MetaCreate::present($a); // .192: revivir y duplicar
        }
        if (in_array($a->kind, MetaNewCampaigns::KINDS, true)) {
            return MetaNewCampaigns::present($a); // .193: las campañas nuevas del testeo
        }
        $from = (float) ($a->before['budget'] ?? 0);
        $to = (float) ($a->after['budget'] ?? 0);
        $change = AdRules::money($from) . ' → ' . AdRules::money($to);
        $text = match ($a->status) {
            'done' => "Hecho en Meta por el sistema: {$change} por día" . ($a->simulated ? ' (simulado: Meta no se tocó)' : '') . '.',
            'failed' => 'No se cambió: ' . ($a->error ?: 'Meta no lo cambió.') . ' Puedes volver a intentarlo.',
            'unknown' => 'No se pudo confirmar si cambió' . ($a->error ? " ({$a->error})" : '') . ': míralo en el Administrador de anuncios antes de hacer nada más.',
            default => 'Cambiando el presupuesto…',
        };

        return ['id' => $a->id, 'key' => $a->mission_key, 'status' => $a->status, 'text' => $text, 'simulated' => $a->simulated,
            'can_retry' => $a->status === 'failed', 'finished_at' => $a->finished_at?->toIso8601String()];
    }

    /** La misión y lo que pide, o "esta misión no cambia un presupuesto". @return array{0: array, 1: string, 2: float, 3: float} */
    private function mission(MetaAnalysis $analysis, string $key): array
    {
        $item = collect($analysis->urgent ?? [])->firstWhere('key', $key);
        $budget = is_array($item['budget'] ?? null) ? $item['budget'] : [];
        if (!$item || !in_array($item['kind'] ?? null, ApplyRules::KINDS, true) || empty($budget['campaign'])
            || (float) ($budget['from'] ?? 0) <= 0 || (float) ($budget['to'] ?? 0) <= 0) {
            throw ValidationException::withMessages(['budget' => 'Esta misión no cambia un presupuesto.']);
        }

        return [$item, (string) $budget['campaign'], (float) $budget['from'], (float) $budget['to']];
    }

    /** Todo lo que ApplyRules necesita, con la campaña leída en Meta en este momento. */
    private function context(MetaAnalysis $analysis, string $key, array $item, ?MetaCampaign $campaign, float $from, float $to, ?ChangeGateway $gateway = null): array
    {
        $connection = $campaign?->account?->connection;
        $gateway ??= $connection ? $this->gateway($connection) : null;
        $live = null;
        $liveError = $campaign ? null : 'la campaña no está en el sistema';
        $scopes = $connection?->scopes;
        if ($gateway) {
            try {
                $live = $gateway->campaign((string) $campaign->meta_id);
                $scopes = $gateway->scopes() ?? $scopes;
            } catch (MetaApiException $e) {
                $liveError = $e->getMessage();
            }
        }
        $since = $analysis->created_at ?? now();
        $campaignId = (string) ($campaign?->meta_id ?? '');
        // meta-ads-4: la espera entre cambios grandes es la de «Reglas», como en el análisis (regla 26)
        $hours = (float) (new DecisionSettings())->get()['change_wait_hours'];
        // meta-ads-5: los gastos mínimos que la bajada al mínimo quita antes, leídos en Meta ahora (sus conjuntos no cuentan abajo)
        $floorMins = !empty($item['budget']['floor']) && is_array($item['budget']['mins'] ?? null) ? array_values(array_filter(array_map(
            fn ($m) => (string) ($m['id'] ?? ''), $item['budget']['mins']))) : [];
        $mins = $campaignId !== '' && $floorMins ? (new MetaTurnOff($this->gateways))->liveMins($analysis, $campaignId, $floorMins) : [];

        return self::basicContext($analysis, $key, is_array($scopes) ? $scopes : null) + [
            'kind' => (string) $item['kind'], 'from' => $from, 'to' => $to,
            // .220: bajar al mínimo antes de pausar (puede ser más de un 20 %)
            'floor' => !empty($item['budget']['floor']),
            'currency' => $campaign?->account?->currency,
            'live' => $live, 'live_error' => $liveError,
            // Un cambio grande a la vez: los anuncios que entraron desde el análisis (los vistos por la lectura y los que subió el sistema)
            'new_ads' => $campaignId === '' ? 0 : MetaAd::where('campaign_meta_id', $campaignId)->where('created_time', '>=', $since)->count()
                + MetaUpload::where('campaign_meta_id', $campaignId)->where('status', 'done')->where('finished_at', '>=', $since)->count(),
            'wait_hours' => $hours,
            'recent' => $campaignId === '' ? null : self::recentBig($campaignId, $hours),
            // Los gastos mínimos de sus conjuntos prendidos (status ACTIVE: también los que Meta todavía no muestra, como cuenta
            // AdFacts 'status_on'), sin los que la misión quita antes
            'min_spend' => $campaignId === '' ? 0.0 : (float) MetaAdset::where('campaign_meta_id', $campaignId)->whereNull('missing_since')
                ->where('status', 'ACTIVE')->when($floorMins, fn ($q) => $q->whereNotIn('meta_id', $floorMins))->get(['meta'])
                ->sum(fn ($s) => ApplyRules::dollars(($s->meta ?? [])['daily_min_spend_target'] ?? null) ?? 0),
            'mins' => $mins,
        ];
    }

    /**
     * meta-ads-4: el último cambio grande que el sistema le hizo a la campaña en las últimas $hours horas (las de «Reglas»), o
     * null: un presupuesto, revivir o duplicar que terminó bien (meta_actions, ApplyRules::BIG_KINDS; a medias, lo creado
     * quedó apagado), un batch que subió («Aprobar y subir») o la campaña que se volvió a prender (de pausada a prendida en
     * sus fotos, como OpsFacts y MetaDecisions::recentChange). Lo hecho a mano ya lo frenan la espera del análisis y "el
     * presupuesto cambió" o "entraron anuncios nuevos" desde el análisis.
     *
     * @return array{what: string, at: Carbon, until: Carbon}|null
     */
    private static function recentBig(string $campaignId, float $hours): ?array
    {
        if ($hours <= 0) {
            return null;
        }
        $tz = config('app.timezone');
        $since = now()->subSeconds((int) round($hours * 3600));
        $found = [];
        $action = MetaAction::where('campaign_meta_id', $campaignId)->where('status', 'done')->whereIn('kind', array_keys(ApplyRules::BIG_KINDS))
            ->where('finished_at', '>=', $since)->orderByDesc('finished_at')->first();
        if ($action) {
            $found[] = [ApplyRules::BIG_KINDS[$action->kind], Carbon::parse($action->finished_at)];
        }
        $upload = MetaUpload::where('campaign_meta_id', $campaignId)->where('status', 'done')->where('finished_at', '>=', $since)->orderByDesc('finished_at')->first();
        if ($upload) {
            $found[] = ['el sistema subió un batch', Carbon::parse($upload->finished_at)];
        }
        // Las fotos de la campaña desde la última de antes de la ventana: la que pasó de pausada a prendida dentro de ella
        $snaps = DB::table('meta_entity_snapshots')->where('level', 'campaign')->where('meta_id', $campaignId);
        $prev = (clone $snaps)->where('recorded_at', '<', $since)->orderByDesc('recorded_at')->orderByDesc('id')->first(['effective_status']);
        foreach ((clone $snaps)->where('recorded_at', '>=', $since)->orderBy('recorded_at')->orderBy('id')->get(['effective_status', 'recorded_at']) as $r) {
            if ($prev && $prev->effective_status === 'PAUSED' && $r->effective_status === 'ACTIVE') {
                $found[] = ['la campaña se volvió a prender', Carbon::parse($r->recorded_at)];
            }
            $prev = $r;
        }
        if (!$found) {
            return null;
        }
        usort($found, fn ($a, $b) => $b[1] <=> $a[1]);
        $at = $found[0][1]->copy()->timezone($tz);

        return ['what' => $found[0][0], 'at' => $at, 'until' => $at->copy()->addSeconds((int) round($hours * 3600))];
    }

    /**
     * diseno-5 (la versión del botón Aprobar, .238): ¿alguna conexión tiene el permiso para cambiar Meta? Con eso, y el interruptor,
     * «Tu día en Meta Ads» deja los «Aprobar…» como únicos botones de tinta. Sin permisos conocidos cuenta como que sí (como
     * ApplyRules::basic, que solo frena con un «no» claro); sin conexiones, no.
     */
    public static function anyCanWrite(): bool
    {
        return MetaConnection::get(['scopes'])->contains(fn ($c) => UploadRules::canUpload(is_array($c->scopes) ? $c->scopes : null) !== false);
    }

    /**
     * Lo que vale para cualquier «Aprobar» (ApplyRules::basic): el interruptor, el permiso del token, si es el análisis de
     * hoy y el más nuevo, y si la misión ya está marcada.
     */
    public static function basicContext(MetaAnalysis $analysis, string $key, ?array $scopes): array
    {
        $date = $analysis->date?->toDateString();

        return [
            'on' => self::on(),
            'can_write' => UploadRules::canUpload($scopes),
            'today' => $date === now(config('app.timezone'))->toDateString(),
            'latest' => !MetaAnalysis::whereDate('date', $date)->where('version', '>', $analysis->version)->exists()
                && !MetaAnalysis::whereDate('date', '>', $date)->exists(),
            'marked' => ($analysis->marks ?? [])[$key]['status'] ?? null,
        ];
    }

    /** La misión queda hecha: "Lo hizo el sistema" (sin pisar otras marcas que se guarden al mismo tiempo). */
    public static function markDone(MetaAnalysis $analysis, string $key, bool $simulated): void
    {
        DB::transaction(function () use ($analysis, $key, $simulated) {
            $fresh = MetaAnalysis::whereKey($analysis->id)->lockForUpdate()->first();
            $marks = $fresh->marks ?? [];
            if (!isset($marks[$key])) {
                $marks[$key] = ['status' => 'done', 'note' => 'Hecho en Meta por el sistema' . ($simulated ? ' (simulado)' : ''),
                    'by' => 'El sistema', 'at' => now()->toIso8601String()];
                $fresh->forceFill(['marks' => $marks])->save();
            }
        });
    }

    /** La campanita, al Admin. Fallas viejas 17/12, 3: el Master ya no (no abre «Análisis de campañas», adonde lleva). */
    public static function bell(string $message): void
    {
        try {
            foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->whereIn('description', ['Admin']))->get() as $owner) {
                $owner->notify(new MetaWorkNotification('meta_ready', $message, '/meta-ads/analisis'));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Hecho: la foto para la espera entre cambios grandes, el presupuesto nuevo en el sistema y la misión marcada. */
    private function done(MetaAction $action, MetaCampaign $campaign, array $after, MetaAnalysis $analysis, string $key): void
    {
        $now = now();
        (new MetaSnapshots())->record($campaign->account, 'campaign', [(string) $campaign->meta_id => MetaSnapshots::state('campaign', $after)], $now);
        $meta = (array) ($campaign->meta ?? []);
        $meta['daily_budget'] = (string) $after['daily_budget'];
        $campaign->forceFill(['meta' => $meta])->save();
        self::markDone($analysis, $key, $action->simulated);
    }

    /** La campanita, con cómo terminó. meta-ads-5: con los gastos mínimos que se quitaron antes ($mins, la fila '#min'). */
    private function notify(MetaAction $action, ?string $name, ?MetaAction $mins = null): void
    {
        $change = AdRules::money((float) ($action->before['budget'] ?? 0)) . ' → ' . AdRules::money((float) ($action->after['budget'] ?? 0));
        $ok = $mins ? count(array_filter((array) ($mins->after['targets'] ?? []), fn ($r) => $r['ok'] ?? false)) : 0;
        $sets = $ok === 1 ? '1 conjunto' : "{$ok} conjuntos";
        self::bell(match ($action->status) {
            'done' => "Presupuesto de «{$name}» cambiado en Meta: {$change}" . ($ok > 0 ? " (antes se quitó el gasto mínimo de {$sets})" : '')
                . ($action->simulated ? ' (simulado)' : '') . '.',
            'failed' => "No se pudo cambiar el presupuesto de «{$name}»: " . ($ok > 0 ? rtrim((string) $action->error, '.') . ". Ya se quitó el gasto mínimo de {$sets}." : $action->error),
            default => "No se pudo confirmar el presupuesto de «{$name}»: míralo en el Administrador de anuncios.",
        });
    }

    private function gateway(MetaConnection $connection): ChangeGateway
    {
        return $this->gateways ? ($this->gateways)($connection) : MetaChangeGateway::for($connection);
    }
}

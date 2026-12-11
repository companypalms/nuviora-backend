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
use App\Services\Meta\Decisions\Rules\AdRules;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaSnapshots;
use App\Services\Meta\Upload\MetaUploadGateway;
use App\Services\Meta\Upload\UploadRules;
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
 *   para que la regla de las 24 horas corra desde ya, marca la misión "Lo hizo el sistema" y avisa en la campanita.
 * - El interruptor «Cambiar presupuestos» viene apagado; solo el Administrador aprueba.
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
            'checks' => ApplyRules::CHECKS, 'problems' => $problems, 'ready' => $problems === [],
        ];
    }

    /** El dueño aprobó: se cambia en Meta, si todo sigue igual que en el análisis. */
    public function approve(MetaAnalysis $analysis, string $key, ?User $by): MetaAction
    {
        [$item, $campaignId, $from, $to] = $this->mission($analysis, $key);
        $lock = Cache::lock("meta-apply:{$campaignId}", 60);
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
            $this->notify($action, $ctx['live']['name'] ?? $campaign->name);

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

        return self::basicContext($analysis, $key, is_array($scopes) ? $scopes : null) + [
            'kind' => (string) $item['kind'], 'from' => $from, 'to' => $to,
            // .220: bajar al mínimo antes de pausar (puede ser más de un 20 %)
            'floor' => !empty($item['budget']['floor']),
            'currency' => $campaign?->account?->currency,
            'live' => $live, 'live_error' => $liveError,
            // Un cambio grande a la vez: los anuncios que entraron desde el análisis (los vistos por la lectura y los que subió el sistema)
            'new_ads' => $campaignId === '' ? 0 : MetaAd::where('campaign_meta_id', $campaignId)->where('created_time', '>=', $since)->count()
                + MetaUpload::where('campaign_meta_id', $campaignId)->where('status', 'done')->where('finished_at', '>=', $since)->count(),
            'recent' => $campaignId !== '' && MetaAction::where('campaign_meta_id', $campaignId)->where('status', 'done')
                ->where('finished_at', '>=', now()->subHours(ApplyRules::WAIT_HOURS))->exists(),
            'min_spend' => $campaignId === '' ? 0.0 : (float) MetaAdset::where('campaign_meta_id', $campaignId)->whereNull('missing_since')
                ->where('status', 'ACTIVE')->get(['meta'])->sum(fn ($s) => ApplyRules::dollars(($s->meta ?? [])['daily_min_spend_target'] ?? null) ?? 0),
        ];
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

    /** La campanita, a Admin y Master. */
    public static function bell(string $message): void
    {
        try {
            foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->whereIn('description', ['Admin', 'Master']))->get() as $owner) {
                $owner->notify(new MetaWorkNotification('meta_ready', $message, '/meta-ads/analisis'));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Hecho: la foto para la regla de las 24 horas, el presupuesto nuevo en el sistema y la misión marcada. */
    private function done(MetaAction $action, MetaCampaign $campaign, array $after, MetaAnalysis $analysis, string $key): void
    {
        $now = now();
        (new MetaSnapshots())->record($campaign->account, 'campaign', [(string) $campaign->meta_id => MetaSnapshots::state('campaign', $after)], $now);
        $meta = (array) ($campaign->meta ?? []);
        $meta['daily_budget'] = (string) $after['daily_budget'];
        $campaign->forceFill(['meta' => $meta])->save();
        self::markDone($analysis, $key, $action->simulated);
    }

    /** La campanita, con cómo terminó. */
    private function notify(MetaAction $action, ?string $name): void
    {
        $change = AdRules::money((float) ($action->before['budget'] ?? 0)) . ' → ' . AdRules::money((float) ($action->after['budget'] ?? 0));
        self::bell(match ($action->status) {
            'done' => "Presupuesto de «{$name}» cambiado en Meta: {$change}" . ($action->simulated ? ' (simulado)' : '') . '.',
            'failed' => "No se pudo cambiar el presupuesto de «{$name}»: {$action->error}",
            default => "No se pudo confirmar el presupuesto de «{$name}»: míralo en el Administrador de anuncios.",
        });
    }

    private function gateway(MetaConnection $connection): ChangeGateway
    {
        return $this->gateways ? ($this->gateways)($connection) : MetaChangeGateway::for($connection);
    }
}

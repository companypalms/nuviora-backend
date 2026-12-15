<?php

namespace App\Services\Meta\Apply;

use App\Models\MetaAction;
use App\Models\MetaAd;
use App\Models\MetaAdAccount;
use App\Models\MetaAdset;
use App\Models\MetaAnalysis;
use App\Models\MetaCampaign;
use App\Models\MetaCreative;
use App\Models\User;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaSnapshots;
use App\Services\Meta\Upload\MetaUploadGateway;
use App\Services\Meta\Upload\UploadRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * `.191` "Aprobar y apagar en Meta" (dueño, 2026-11-29: "si apruebo, entonces directamente modifica en meta"): en las
 * misiones que apagan algo, el sistema lo apaga solo:
 * - "Apaga N creativos que aquí pierden" (o en todas las campañas): los anuncios prendidos de esos creativos en esas
 *   campañas (los que entraron después del análisis no se tocan);
 * - los anuncios que se podan al intervenir o mantener y podar;
 * - "Pausa la campaña" (pausar la ciudad, no se vende ahí, el producto en pausa);
 * - "Quita el gasto mínimo": lo pone en 0, que es como Meta lo quita.
 * Antes de aprobar se ve la lista exacta, leída en Meta en ese momento; lo que ya está apagado se salta. Solo apaga: nunca
 * borra. Después lo vuelve a leer para confirmarlo, guarda la foto y, si la misión solo apagaba, la marca hecha.
 *
 * meta-ads-5 (la versión del botón Aprobar, .238): «Baja el presupuesto a $25,00 por día» quita antes los gastos mínimos que no
 * caben (liveMins y removeMins, que usa MetaApply); su fila va con la clave de la misión + MIN_SUFFIX.
 */
class MetaTurnOff
{
    /** El tipo de lo que se apaga y el de la fila en meta_actions. */
    public const TYPES = ['ads' => 'ads_off', 'creatives' => 'ads_off', 'campaign' => 'campaign_off', 'min_spend' => 'min_off'];

    /** Los de meta_actions. */
    public const KINDS = ['ads_off', 'campaign_off', 'min_off'];

    /** Las misiones que solo apagan: hecho todo, se marcan solas (las de podar también lanzan un batch: esas las marcas tú). */
    public const SELF_MARK = ['stop_creatives', 'pause_city', 'not_sold', 'product_off', 'min_spend'];

    /** meta-ads-5: la fila de los gastos mínimos que quita la bajada al mínimo, con la clave de su misión + esto. */
    public const MIN_SUFFIX = '#min';

    /** Lo que se lee de cada cosa antes y después. */
    private const FIELDS = [
        'ad' => 'id,name,status,effective_status,campaign_id',
        'adset' => 'id,name,status,effective_status,daily_budget,lifetime_budget,daily_min_spend_target,daily_spend_cap',
        'campaign' => MetaChangeGateway::CAMPAIGN_FIELDS,
    ];

    /** @var array<int, ?ChangeGateway> por conexión */
    private array $gatewayCache = [];

    /** @param ?\Closure $gateways fn (MetaConnection) => ChangeGateway (las pruebas ponen el suyo) */
    public function __construct(private ?\Closure $gateways = null)
    {
    }

    /** ¿Esta misión apaga algo que el sistema puede apagar solo? */
    public static function handles(MetaAnalysis $analysis, string $key): bool
    {
        $item = collect($analysis->urgent ?? [])->firstWhere('key', $key);

        return is_array($item['turn_off'] ?? null) && isset(self::TYPES[$item['turn_off']['type'] ?? '']);
    }

    /** La lista exacta de lo que se va a apagar, leída en Meta ahora, y lo que lo impide. */
    public function plan(MetaAnalysis $analysis, string $key): array
    {
        [$item, $off] = $this->mission($analysis, $key);
        $targets = $this->live($this->targets($analysis, $off), $off['type']);
        $problems = $this->refusals($analysis, $key, $targets, $off['type']);

        return [
            'on' => MetaApply::on(), 'simulated' => MetaUploadGateway::simulated(), 'type' => $off['type'], 'kind' => $item['kind'],
            'where' => $item['where'] ?? null, 'title' => $item['title'] ?? null,
            'targets' => array_map(fn ($t) => ['id' => $t['id'], 'name' => $t['name'], 'adset' => $t['adset'], 'level' => $t['level'],
                'todo' => $t['todo'], 'note' => $t['note'], 'min' => $t['min'] ?? null], $targets),
            'problems' => $problems, 'ready' => $problems === [],
        ];
    }

    /** El dueño aprobó: se apaga lo que sigue prendido, uno por uno, y se confirma leyendo otra vez. */
    public function approve(MetaAnalysis $analysis, string $key, ?User $by): MetaAction
    {
        [$item, $off] = $this->mission($analysis, $key);
        $lock = Cache::lock('meta-off:' . md5("{$analysis->id}|{$key}"), 120);
        if (!$lock->get()) {
            throw ValidationException::withMessages(['budget' => 'Ya se está haciendo: espera un momento.']);
        }
        try {
            $existing = MetaAction::where('meta_analysis_id', $analysis->id)->where('mission_key', $key)->first();
            if ($existing && !in_array($existing->status, ['failed', 'partial'], true)) {
                throw ValidationException::withMessages(['budget' => 'Esta misión ya se aprobó.']);
            }
            $targets = $this->live($this->targets($analysis, $off), $off['type']);
            if ($problems = $this->refusals($analysis, $key, $targets, $off['type'])) {
                throw ValidationException::withMessages(['budget' => $problems]);
            }
            $todo = array_values(array_filter($targets, fn ($t) => $t['todo']));
            $action = $existing ?? new MetaAction(['meta_analysis_id' => $analysis->id, 'mission_key' => $key]);
            $action->fill([
                'kind' => self::TYPES[$off['type']], 'campaign_meta_id' => (string) ($todo[0]['campaign'] ?? ''), 'meta_ad_account_id' => $todo[0]['account'] ?? null,
                'before' => ['targets' => array_map(fn ($t) => ['id' => $t['id'], 'name' => $t['name'], 'level' => $t['level'],
                    'status' => $t['now']['status'] ?? null, 'min' => $t['min'] ?? null], $todo)],
                'after' => null, 'status' => 'running', 'error' => null, 'simulated' => MetaUploadGateway::simulated(),
                'requested_by' => $by?->id, 'finished_at' => null,
            ])->save();

            $results = [];
            foreach ($todo as $t) {
                $results[] = $this->turnOff($t, $off['type']);
            }
            $ok = count(array_filter($results, fn ($r) => $r['ok']));
            $status = match (true) {
                $ok === count($results) => 'done',
                $ok === 0 => 'failed',
                default => 'partial',
            };
            $firstError = collect($results)->first(fn ($r) => !$r['ok'])['error'] ?? null;
            $action->fill(['status' => $status, 'error' => $status === 'done' ? null : $firstError,
                'after' => ['targets' => $results], 'finished_at' => now()])->save();
            if ($status === 'done' && in_array($item['kind'], self::SELF_MARK, true)) {
                MetaApply::markDone($analysis, $key, $action->simulated);
            }
            MetaApply::bell(($item['where'] ? "{$item['where']}: " : '') . self::text($action));

            return $action;
        } finally {
            $lock->release();
        }
    }

    /**
     * meta-ads-5: los gastos mínimos que la bajada al mínimo quita antes, leídos en Meta ahora, en el orden de la misión: si
     * todavía hay que quitarlos (todo), su mínimo y lo que lo impide (error, note).
     *
     * @return list<array{id: string, name: ?string, level: string, campaign: string, account: ?int, min: ?float, todo: bool, note: ?string, error: ?string}>
     */
    public function liveMins(MetaAnalysis $analysis, string $campaignId, array $adsetIds): array
    {
        $order = array_flip(array_map('strval', $adsetIds));
        $targets = $this->targets($analysis, ['type' => 'min_spend', 'campaign' => $campaignId, 'adsets' => array_keys($order)]);
        usort($targets, fn ($a, $b) => ($order[$a['id']] ?? 0) <=> ($order[$b['id']] ?? 0));

        return $this->live($targets, 'min_spend');
    }

    /**
     * meta-ads-5: quita esos gastos mínimos (liveMins, los que todavía hay que quitar), uno por uno, y los vuelve a leer. Anota
     * todo en la fila de la clave + MIN_SUFFIX. Al volver a intentar, junta lo de antes con lo nuevo (lo que ya quedó quitado
     * cuenta), para que el texto diga el total. No marca la misión ni avisa: eso lo hace MetaApply después de bajar.
     */
    public function removeMins(MetaAnalysis $analysis, string $key, array $todo, ?User $by): MetaAction
    {
        $action = MetaAction::firstOrNew(['meta_analysis_id' => $analysis->id, 'mission_key' => $key . self::MIN_SUFFIX]);
        $ids = array_column($todo, 'id');
        $before = array_values(array_filter((array) ($action->before['targets'] ?? []), fn ($t) => !in_array($t['id'] ?? null, $ids, true)));
        $kept = array_values(array_filter((array) ($action->after['targets'] ?? []), fn ($r) => ($r['ok'] ?? false) && !in_array($r['id'] ?? null, $ids, true)));
        $action->fill([
            'kind' => self::TYPES['min_spend'], 'campaign_meta_id' => (string) ($todo[0]['campaign'] ?? ''), 'meta_ad_account_id' => $todo[0]['account'] ?? null,
            'before' => ['targets' => [...$before, ...array_map(fn ($t) => ['id' => $t['id'], 'name' => $t['name'], 'level' => $t['level'],
                'status' => $t['now']['status'] ?? null, 'min' => $t['min'] ?? null], $todo)]],
            'status' => 'running', 'error' => null, 'simulated' => MetaUploadGateway::simulated(), 'requested_by' => $by?->id, 'finished_at' => null,
        ])->save();

        $results = $kept;
        foreach ($todo as $t) {
            $results[] = $this->turnOff($t, 'min_spend');
        }
        $ok = count(array_filter($results, fn ($r) => $r['ok']));
        $firstError = collect($results)->first(fn ($r) => !$r['ok'])['error'] ?? null;
        $status = match (true) {
            $ok === count($results) => 'done',
            $ok === 0 => 'failed',
            default => 'partial',
        };
        $action->fill(['status' => $status, 'error' => $status === 'done' ? null : $firstError, 'after' => ['targets' => $results], 'finished_at' => now()])->save();

        return $action;
    }

    public static function present(MetaAction $a): array
    {
        return ['id' => $a->id, 'key' => $a->mission_key, 'status' => $a->status, 'text' => self::text($a), 'simulated' => $a->simulated,
            'can_retry' => in_array($a->status, ['failed', 'partial'], true), 'finished_at' => $a->finished_at?->toIso8601String()];
    }

    /** Cómo terminó, en palabras. */
    public static function text(MetaAction $a): string
    {
        $results = (array) ($a->after['targets'] ?? []);
        $n = count($results);
        $ok = count(array_filter($results, fn ($r) => $r['ok'] ?? false));
        $what = match ($a->kind) {
            'campaign_off' => 'la campaña quedó pausada',
            'min_off' => $ok === 1 ? 'se quitó el gasto mínimo de 1 conjunto' : "se quitó el gasto mínimo de {$ok} conjuntos",
            default => $ok === 1 ? 'se apagó 1 anuncio' : "se apagaron {$ok} anuncios",
        };
        $sim = $a->simulated ? ' (simulado: Meta no se tocó)' : '';
        $failed = collect($results)->reject(fn ($r) => $r['ok'] ?? false)->pluck('name')->filter()->take(3)->implode(', ');

        return match ($a->status) {
            'done' => "Hecho en Meta por el sistema: {$what}{$sim}.",
            'partial' => "Se hizo en {$ok} de {$n}{$sim}: falta " . ($failed ?: 'el resto') . ' (' . ($a->error ?: 'Meta no lo cambió') . '). Puedes volver a intentarlo con lo que falta.',
            'failed' => 'No se pudo: ' . ($a->error ?: 'Meta no lo cambió.') . ' Puedes volver a intentarlo.',
            default => 'Apagando en Meta…',
        };
    }

    /** @return array{0: array, 1: array} la misión y lo que apaga */
    private function mission(MetaAnalysis $analysis, string $key): array
    {
        $item = collect($analysis->urgent ?? [])->firstWhere('key', $key);
        $off = is_array($item['turn_off'] ?? null) ? $item['turn_off'] : [];
        if (!$item || !isset(self::TYPES[$off['type'] ?? ''])) {
            throw ValidationException::withMessages(['budget' => 'Esta misión no apaga nada que el sistema pueda apagar solo.']);
        }

        return [$item, $off];
    }

    /**
     * Lo que pide la misión, con lo que el sistema sabe de cada cosa (lo que leyó hace como mucho 30 minutos).
     *
     * @return list<array{level: string, id: string, name: ?string, adset: ?string, campaign: string, account: ?int}>
     */
    private function targets(MetaAnalysis $analysis, array $off): array
    {
        $since = $analysis->created_at ?? now();
        $ad = fn (MetaAd $a) => ['level' => 'ad', 'id' => (string) $a->meta_id, 'name' => $a->name, 'adset' => $a->adset?->name,
            'campaign' => (string) $a->campaign_meta_id, 'account' => $a->meta_ad_account_id];

        return match ($off['type']) {
            'campaign' => MetaCampaign::where('meta_id', (string) ($off['campaign'] ?? ''))->get()
                ->map(fn ($c) => ['level' => 'campaign', 'id' => (string) $c->meta_id, 'name' => $c->name, 'adset' => null, 'campaign' => (string) $c->meta_id,
                    'account' => $c->meta_ad_account_id])->all(),
            'min_spend' => MetaAdset::whereIn('meta_id', (array) ($off['adsets'] ?? []))->where('campaign_meta_id', (string) ($off['campaign'] ?? ''))->get()
                ->map(fn ($s) => ['level' => 'adset', 'id' => (string) $s->meta_id, 'name' => $s->name, 'adset' => $s->name, 'campaign' => (string) $s->campaign_meta_id,
                    'account' => $s->meta_ad_account_id])->all(),
            'ads' => MetaAd::with('adset:id,name')->whereIn('meta_id', (array) ($off['ads'] ?? []))->where('campaign_meta_id', (string) ($off['campaign'] ?? ''))
                ->get()->map($ad)->all(),
            // Los anuncios prendidos de esos creativos en esas campañas; los que entraron después del análisis no se tocan
            'creatives' => MetaAd::with('adset:id,name')->whereIn('campaign_meta_id', (array) ($off['campaigns'] ?? []))
                ->whereIn('meta_creative_ref_id', MetaCreative::where('product_id', (int) ($off['product_id'] ?? 0))->whereIn('label', (array) ($off['labels'] ?? []))->pluck('id'))
                ->whereNull('missing_since')->where('status', 'ACTIVE')
                ->where(fn ($q) => $q->whereNull('created_time')->orWhere('created_time', '<', $since))
                ->orderBy('name')->get()->map($ad)->all(),
        };
    }

    /** Cada cosa leída en Meta ahora: si todavía hay que apagarla (lo que ya está apagado se salta). */
    private function live(array $targets, string $type): array
    {
        foreach ($targets as &$t) {
            $gateway = $this->gatewayFor($t['account']);
            $now = null;
            $error = $gateway ? null : 'su cuenta no tiene conexión';
            if ($gateway) {
                try {
                    $now = $gateway->read($t['id'], self::FIELDS[$t['level']]);
                } catch (MetaApiException $e) {
                    $error = $e->getMessage();
                }
            }
            $t['now'] = $now;
            $t['min'] = $type === 'min_spend' ? ApplyRules::dollars($now['daily_min_spend_target'] ?? null) : null;
            $t['todo'] = $now !== null && $now !== [] && self::needs($type, $now);
            $t['error'] = $error;
            $t['note'] = match (true) {
                $error !== null => "No se pudo leer en Meta: {$error}",
                $now === null || $now === [] => 'Ya no está en Meta',
                $t['todo'] => null,
                $type === 'min_spend' => 'Ya no tiene gasto mínimo',
                default => 'Ya está apagado',
            };
        }

        return $targets;
    }

    /** ¿Todavía hay que hacerlo? (PHP puro) */
    public static function needs(string $type, array $now): bool
    {
        return $type === 'min_spend' ? ApplyRules::dollars($now['daily_min_spend_target'] ?? null) !== null : ($now['status'] ?? null) === 'ACTIVE';
    }

    /** Los "no": lo de siempre (ApplyRules::basic), que se pueda leer todo y que quede algo por hacer. */
    private function refusals(MetaAnalysis $analysis, string $key, array $targets, string $type): array
    {
        $scopes = null;
        $cant = false;
        foreach (array_unique(array_filter(array_column($targets, 'account'))) as $accountId) {
            $gateway = $this->gatewayFor($accountId);
            try {
                $s = $gateway?->scopes();
            } catch (MetaApiException $e) {
                $s = null;
            }
            if ($s !== null && UploadRules::canUpload($s) === false) {
                $cant = true;
            }
            $scopes ??= $s;
        }
        $basic = ApplyRules::basic(['can_write' => $cant ? false : null] + MetaApply::basicContext($analysis, $key, $scopes));
        if ($basic) {
            return $basic;
        }
        if ($unread = array_values(array_filter($targets, fn ($t) => $t['error'] !== null))) {
            return ['No se pudo leer en Meta «' . ($unread[0]['name'] ?? $unread[0]['id']) . "»: {$unread[0]['error']}. Vuelve a intentarlo en unos minutos."];
        }
        if (!array_filter($targets, fn ($t) => $t['todo'])) {
            return [match ($type) {
                'campaign' => 'En Meta la campaña ya está apagada: ya está hecho. Márcala como hecha.',
                'min_spend' => 'En Meta ya no tienen gasto mínimo: ya está hecho. Márcala como hecha.',
                default => 'En Meta no queda nada prendido de esto: ya está hecho. Márcala como hecha.',
            }];
        }

        return [];
    }

    /** Apaga una cosa (o le quita el gasto mínimo) y la vuelve a leer: lo que diga Meta es la verdad. */
    private function turnOff(array $t, string $type): array
    {
        $gateway = $this->gatewayFor($t['account']);
        $error = null;
        try {
            if ($type === 'min_spend') {
                $gateway->adsetMin($t['id'], 0);
            } else {
                $gateway->status($t['id'], 'PAUSED');
            }
        } catch (MetaApiException|\InvalidArgumentException $e) {
            $error = $e->getMessage();
        }
        try {
            $after = $gateway->read($t['id'], self::FIELDS[$t['level']]);
        } catch (MetaApiException $e) {
            $after = null;
            $error ??= 'No se pudo confirmar: ' . $e->getMessage();
        }
        $ok = $after !== null && $after !== [] && !self::needs($type, $after);
        if ($ok) {
            $this->saved($t, $after, $type);
        }

        return ['id' => $t['id'], 'name' => $t['name'], 'ok' => $ok, 'error' => $ok ? null : ($error ?? 'Meta no lo cambió.')];
    }

    /** Hecho: la foto (para el historial y la regla de las 24 horas) y lo que ya sabe el sistema, sin esperar la lectura. */
    private function saved(array $t, array $after, string $type): void
    {
        try {
            $account = MetaAdAccount::find($t['account']);
            if ($account) {
                (new MetaSnapshots())->record($account, $t['level'], [$t['id'] => MetaSnapshots::state($t['level'], $after)], now());
            }
            match ($t['level']) {
                'ad' => MetaAd::where('meta_id', $t['id'])->update(['status' => $after['status'] ?? 'PAUSED', 'effective_status' => $after['effective_status'] ?? 'PAUSED']),
                'campaign' => MetaCampaign::where('meta_id', $t['id'])->update(['status' => $after['status'] ?? 'PAUSED', 'effective_status' => $after['effective_status'] ?? 'PAUSED']),
                'adset' => ($s = MetaAdset::where('meta_id', $t['id'])->first())
                    ? $s->forceFill(['meta' => array_merge((array) ($s->meta ?? []), ['daily_min_spend_target' => (string) ($after['daily_min_spend_target'] ?? '0')])])->save() : null,
            };
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function gatewayFor(?int $accountId): ?ChangeGateway
    {
        $connection = $accountId ? MetaAdAccount::with('connection')->find($accountId)?->connection : null;
        if (!$connection) {
            return null;
        }

        return $this->gatewayCache[$connection->id] ??= $this->gateways ? ($this->gateways)($connection) : MetaChangeGateway::for($connection);
    }
}

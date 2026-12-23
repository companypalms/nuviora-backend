<?php

namespace App\Services\Meta\Alerts;

use App\Models\MetaAd;
use App\Models\MetaAdAccount;
use App\Models\MetaAdset;
use App\Models\MetaAlert;
use App\Models\MetaCampaign;
use App\Models\MetaConnection;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use Illuminate\Database\Eloquent\Builder;

/**
 * `.189` (dueño, 2026-11-29: "avisarme si alguna campaña o ads ha sido bloqueado o restringido, al igual que una CP o BM"):
 * en cada lectura de Meta (cada 30 minutos) se compara lo que está mal ahora con los avisos abiertos: se abre lo nuevo y
 * se cierra lo que se arregló. Así sirve aunque una lectura falle, y los avisos quedan como historia. Solo lee: nunca toca
 * nada en Meta. Al final de cada lectura, un solo mensaje en la campanita con lo nuevo.
 * - entities(): los anuncios, conjuntos y campañas de una cuenta (después de MetaHierarchySync), con el motivo de Meta;
 * - accounts(): las cuentas publicitarias de una conexión y el BM (después de discoverAccounts);
 * - connection(): la conexión caída (el token) y notify(), la campanita (al terminar, en MetaSyncRunner).
 */
class MetaAlerts
{
    /** Cuántos motivos se le piden a Meta por lectura (de a 50 en una llamada, como la duración de los videos). */
    public const REASONS_PER_SYNC = 50;

    /** Un problema que vuelve antes de estas horas de arreglado es el mismo aviso: no vuelve a sonar. */
    public const QUIET_HOURS = 24;

    /** Los anuncios, conjuntos y campañas con problemas de una cuenta, con lo que acaba de leer MetaHierarchySync. */
    public function entities(MetaAdAccount $account, ?MetaClient $client = null): void
    {
        $base = ['meta_connection_id' => $account->meta_connection_id, 'meta_ad_account_id' => $account->id];
        $campaigns = MetaCampaign::where('meta_ad_account_id', $account->id)->whereNull('missing_since')->get(['meta_id', 'name', 'status', 'effective_status']);
        $on = $campaigns->where('status', 'ACTIVE')->pluck('meta_id')->flip();
        $adsetOn = MetaAdset::where('meta_ad_account_id', $account->id)->whereNull('missing_since')->where('status', 'ACTIVE')->pluck('meta_id')->flip();
        $found = [];
        $billing = false;
        $add = function (string $level, $row, ?string $campaign) use (&$found, &$billing, $base): void {
            $kind = AlertRules::entity($level, $row->status, $row->effective_status);
            if ($kind === 'billing') {
                $billing = true;
            } elseif ($kind) {
                $found["{$level}:{$row->meta_id}:{$kind}"] = $base + ['kind' => $kind, 'level' => AlertRules::KINDS[$kind]['level'],
                    'target_meta_id' => (string) $row->meta_id, 'campaign_meta_id' => $campaign, 'name' => $row->name];
            }
        };

        foreach ($campaigns->whereIn('effective_status', AlertRules::BAD_STATUSES) as $c) {
            $add('campaign', $c, (string) $c->meta_id);
        }
        // Un conjunto o anuncio solo avisa dentro de una campaña prendida (y el anuncio, de un conjunto prendido)
        foreach (MetaAdset::where('meta_ad_account_id', $account->id)->whereNull('missing_since')->whereIn('effective_status', AlertRules::BAD_STATUSES)
            ->get(['meta_id', 'name', 'status', 'effective_status', 'campaign_meta_id']) as $s) {
            if ($on->has($s->campaign_meta_id)) {
                $add('adset', $s, (string) $s->campaign_meta_id);
            }
        }
        foreach (MetaAd::where('meta_ad_account_id', $account->id)->whereNull('missing_since')->whereIn('effective_status', AlertRules::BAD_STATUSES)
            ->get(['meta_id', 'name', 'status', 'effective_status', 'campaign_meta_id', 'adset_meta_id']) as $ad) {
            if ($on->has($ad->campaign_meta_id) && $adsetOn->has($ad->adset_meta_id)) {
                $add('ad', $ad, (string) $ad->campaign_meta_id);
            }
        }
        // Lo que espera el pago es de toda la cuenta: un solo aviso
        if ($billing) {
            $found["billing:{$account->id}"] = $base + ['kind' => 'billing', 'level' => 'red', 'target_meta_id' => (string) $account->meta_id, 'name' => $account->name];
        }

        $this->reconcile(MetaAlert::where('meta_ad_account_id', $account->id)->whereIn('kind', AlertRules::ENTITY_KINDS), $found);
        if ($client) {
            $this->reasons($account, $client);
        }
    }

    /**
     * Las cuentas publicitarias de una conexión (con lo que acaba de leer discoverAccounts): desactivadas, sin pagar, en
     * revisión o que la conexión ya no ve. El BM no tiene un dato simple de "restringido" con estos permisos: se deduce de
     * una cuenta desactivada por el BM, o de que todas sus cuentas (2 o más) estén desactivadas o ya no se vean.
     */
    public function accounts(MetaConnection $connection): void
    {
        $accounts = MetaAdAccount::where('meta_connection_id', $connection->id)->get();
        // Una cuenta que el dueño dejó de sincronizar ya no avisa (sin campanita: no es que se haya arreglado)
        $inactive = $accounts->where('is_active', false)->pluck('id');
        if ($inactive->isNotEmpty()) {
            MetaAlert::whereNull('closed_at')->whereIn('meta_ad_account_id', $inactive)
                ->update(['closed_at' => now(), 'notified_open_at' => now(), 'notified_close_at' => now()]);
        }
        $active = $accounts->where('is_active', true);
        $found = [];
        $down = 0;
        $bmReason = null;
        $checked = $connection->accounts_checked_at;
        foreach ($active as $a) {
            $base = ['meta_connection_id' => $connection->id, 'meta_ad_account_id' => $a->id, 'target_meta_id' => (string) $a->meta_id, 'name' => $a->name];
            if ($checked && (!$a->last_seen_at || $a->last_seen_at->lt($checked->copy()->subMinute()))) {
                $found["account_lost:{$a->id}"] = $base + ['kind' => 'account_lost', 'level' => 'red',
                    'reason' => 'La última vez que el sistema la vio fue ' . ($a->last_seen_at ? 'el ' . $a->last_seen_at->format('d/m H:i') : 'nunca') . '.'];
                $down++;
                continue;
            }
            if ($problem = AlertRules::account($a->account_status)) {
                [$kind, $level] = $problem;
                $reason = AlertRules::accountReason($a->account_status, $a->disable_reason);
                $found["account:{$a->id}"] = $base + ['kind' => $kind, 'level' => $level, 'reason' => $reason];
                $down += $kind === 'account' && $level === 'red' ? 1 : 0;
                if (in_array($a->disable_reason, AlertRules::BM_REASONS, true)) {
                    $bmReason = 'La cuenta «' . ($a->name ?: $a->meta_id) . '» ' . mb_strtolower(mb_substr($reason, 0, 1)) . mb_substr($reason, 1);
                }
            }
        }
        if ($bmReason || ($active->count() >= 2 && $down === $active->count())) {
            $found["bm:{$connection->id}"] = ['meta_connection_id' => $connection->id, 'kind' => 'bm', 'level' => 'red', 'name' => $connection->name,
                'target_meta_id' => $connection->business_id, 'reason' => $bmReason ?? 'Todas sus cuentas publicitarias están desactivadas o ya no se ven.'];
        }

        $this->reconcile(MetaAlert::where('meta_connection_id', $connection->id)->whereIn('kind', AlertRules::ACCOUNT_KINDS), $found);
    }

    /** La conexión caída: el token venció, lo revocaron o el BM quedó restringido (MetaSyncRunner la marca con error). */
    public function connection(MetaConnection $connection): void
    {
        $found = [];
        if ($connection->status === 'error' && $connection->last_error_kind === MetaApiException::TOKEN) {
            $found["token:{$connection->id}"] = ['meta_connection_id' => $connection->id, 'kind' => 'token', 'level' => 'red', 'name' => $connection->name,
                'reason' => 'Meta dice: ' . mb_substr((string) $connection->last_error, 0, 300) . ' Puede ser que el token venció, que lo borraron o que el BM quedó restringido.'];
        }

        $this->reconcile(MetaAlert::where('meta_connection_id', $connection->id)->where('kind', 'token'), $found);
    }

    /**
     * La campanita: un solo mensaje con lo que se abrió y lo que se arregló desde la última vez, al dueño (el Admin).
     * Lo que se abrió y se cerró sin que sonara no suena. @return bool si sonó
     */
    public function notify(): bool
    {
        $now = now();
        MetaAlert::whereNotNull('closed_at')->whereNull('notified_open_at')->update(['notified_open_at' => $now, 'notified_close_at' => $now]);
        $opened = MetaAlert::with(['account:id,name', 'connection:id,name'])->whereNull('closed_at')->whereNull('notified_open_at')->orderBy('id')->get();
        $closed = MetaAlert::with(['account:id,name', 'connection:id,name'])->whereNotNull('closed_at')->whereNull('notified_close_at')->orderBy('id')->get();
        if ($opened->isEmpty() && $closed->isEmpty()) {
            return false;
        }
        $rows = fn ($list) => $list->map(fn (MetaAlert $a) => ['kind' => $a->kind, 'name' => $a->name,
            'account_name' => $a->account?->name, 'connection_name' => $a->connection?->name])->all();
        $message = AlertRules::bell($rows($opened), $rows($closed));
        // Fallas viejas 17/12, 3: solo el Admin (el Master no abre «Análisis de campañas», adonde lleva el aviso)
        foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->whereIn('description', ['Admin']))->get() as $owner) {
            $owner->notify(new MetaWorkNotification('meta_alert', $message, '/meta-ads/analisis'));
        }
        MetaAlert::whereKey($opened->modelKeys())->update(['notified_open_at' => $now]);
        MetaAlert::whereKey($closed->modelKeys())->update(['notified_close_at' => $now]);

        return true;
    }

    /**
     * Abre lo que está mal y no tenía aviso, actualiza lo que sigue mal y cierra lo que ya no está. Un problema que vuelve
     * a las pocas horas de arreglado reabre el mismo aviso, sin campanita.
     *
     * @param Builder $scope los avisos que esta lectura puede abrir y cerrar
     * @param array<string, array> $found lo que está mal ahora, por su fingerprint
     */
    private function reconcile(Builder $scope, array $found): void
    {
        $now = now();
        $open = (clone $scope)->whereNull('closed_at')->get()->keyBy('fingerprint');
        foreach ($found as $fingerprint => $attrs) {
            if ($alert = $open->get($fingerprint)) {
                $alert->fill($attrs)->save();
                continue;
            }
            $recent = MetaAlert::where('fingerprint', $fingerprint)->whereNotNull('closed_at')
                ->where('closed_at', '>=', $now->copy()->subHours(self::QUIET_HOURS))->latest('closed_at')->first();
            if ($recent) {
                $recent->fill($attrs + ['closed_at' => null])->save();
                continue;
            }
            MetaAlert::create($attrs + ['fingerprint' => $fingerprint, 'opened_at' => $now]);
        }
        foreach ($open as $fingerprint => $alert) {
            if (!isset($found[$fingerprint])) {
                $alert->forceFill(['closed_at' => $now])->save();
            }
        }
    }

    /**
     * El motivo de Meta de los avisos abiertos que todavía no lo tienen, aparte de la lectura grande (si Meta no aceptara
     * estos campos, la lectura grande caería a los campos básicos). Como mucho REASONS_PER_SYNC por lectura; si falla, el
     * aviso queda sin motivo y se vuelve a pedir en la próxima.
     */
    private function reasons(MetaAdAccount $account, MetaClient $client): void
    {
        $missing = MetaAlert::where('meta_ad_account_id', $account->id)->whereNull('closed_at')->whereNull('reason')
            ->whereIn('kind', ['ad_rejected', 'ad_issues', 'adset_issues', 'campaign_issues'])->orderBy('id')->limit(self::REASONS_PER_SYNC)->get();
        foreach ($missing->groupBy(fn (MetaAlert $a) => $a->kind === 'ad_rejected' || $a->kind === 'ad_issues' ? 'ad' : 'other') as $group => $alerts) {
            $fields = $group === 'ad' ? 'id,ad_review_feedback,issues_info' : 'id,issues_info';
            try {
                $rows = $client->get('', ['ids' => $alerts->pluck('target_meta_id')->implode(','), 'fields' => $fields]);
            } catch (MetaApiException $e) {
                continue;
            }
            foreach ($alerts as $alert) {
                $row = $rows[$alert->target_meta_id] ?? null;
                $reason = is_array($row) ? AlertRules::reason($row) : null;
                if ($reason) {
                    $alert->forceFill(['reason' => $reason])->save();
                }
            }
        }
    }
}

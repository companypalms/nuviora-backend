<?php

namespace App\Http\Controllers;

use App\Models\MetaAlert;
use App\Models\MetaCampaign;
use App\Services\Meta\Alerts\AlertRules;

/**
 * `.189` Los avisos de Meta (Alerts\MetaAlerts): los abiertos y los arreglados en las últimas 48 horas, para el aviso de
 * arriba de "Tu día en Meta Ads" y de Conexiones. Solo el Administrador, como todo Meta Ads. Solo lee.
 */
class MetaAlertController extends Controller
{
    /** Hasta cuántas horas se sigue mostrando un aviso arreglado ("Solucionado"). */
    public const SOLVED_HOURS = 48;

    public function index()
    {
        $alerts = MetaAlert::with(['account:id,meta_id,name', 'connection:id,name'])
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', now()->subHours(self::SOLVED_HOURS)))
            ->orderByRaw('closed_at is not null')->orderByRaw("case when level = 'red' then 0 else 1 end")->orderByDesc('opened_at')
            ->limit(200)->get();
        $campaigns = MetaCampaign::with(['product:id,title,showable_name', 'city:id,name'])
            ->whereIn('meta_id', $alerts->pluck('campaign_meta_id')->filter()->unique()->values())->get()->keyBy('meta_id');

        return response()->json([
            'alerts' => $alerts->map(function (MetaAlert $a) use ($campaigns) {
                $c = $a->campaign_meta_id ? $campaigns->get($a->campaign_meta_id) : null;
                $where = $c ? collect([$c->product ? ($c->product->showable_name ?: $c->product->title) : null, $c->city?->name])->filter()->implode(' · ') : null;

                return ['id' => $a->id, 'kind' => $a->kind, 'level' => $a->level, 'open' => $a->closed_at === null, 'where' => $where ?: null,
                    'opened_at' => $a->opened_at?->toIso8601String(), 'closed_at' => $a->closed_at?->toIso8601String()]
                    + AlertRules::view(['kind' => $a->kind, 'level' => $a->level, 'name' => $a->name, 'reason' => $a->reason,
                        'target_meta_id' => $a->target_meta_id, 'account_meta_id' => $a->account?->meta_id,
                        'account_name' => $a->account?->name, 'connection_name' => $a->connection?->name]);
            })->values(),
        ]);
    }
}

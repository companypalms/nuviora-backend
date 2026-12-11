<?php

namespace App\Services\Meta\Apply;

use App\Models\MetaAd;
use App\Models\MetaAdset;
use App\Models\MetaCampaign;
use App\Services\Meta\Upload\MetaWriter;

/**
 * `.190`: el Meta simulado de esta PC, para probar "Aprobar" sin tocar Meta: lo que se lee sale de lo último que leyó la
 * sincronización y lo que se cambia queda en la memoria (como lo vería el de verdad al volver a leer).
 */
final class FakeChangeGateway implements ChangeGateway
{
    /** @var array<string, int> el presupuesto "cambiado" de cada campaña, en centavos */
    private static array $budgets = [];

    /** @var array<string, array> `.191`: lo "cambiado" de cada anuncio, ad set o campaña (status, daily_min_spend_target) */
    private static array $changed = [];

    public function campaign(string $campaignId): array
    {
        $c = MetaCampaign::where('meta_id', $campaignId)->first();
        if (!$c) {
            return [];
        }
        $meta = (array) ($c->meta ?? []);

        return array_merge(['id' => $c->meta_id, 'name' => $c->name, 'status' => $c->status, 'effective_status' => $c->effective_status,
            'daily_budget' => self::$budgets[$campaignId] ?? ($meta['daily_budget'] ?? null), 'lifetime_budget' => $meta['lifetime_budget'] ?? null,
            'bid_strategy' => $meta['bid_strategy'] ?? null], self::$changed[$campaignId] ?? []);
    }

    public function campaignBudget(string $campaignId, int $fromCents, int $toCents, bool $floor = false): void
    {
        // Las mismas reglas que el de verdad (MetaWriter), sin llamar a Meta
        if ($fromCents <= 0 || $toCents <= 0 || !($floor && $toCents < $fromCents) && abs($toCents - $fromCents) > (int) ceil($fromCents * MetaWriter::BUDGET_MAX_PCT / 100)) {
            throw new \InvalidArgumentException('Un presupuesto no cambia más de ' . MetaWriter::BUDGET_MAX_PCT . ' % de una vez.');
        }
        self::$budgets[$campaignId] = $toCents;
    }

    public function scopes(): ?array
    {
        return ['ads_read', 'read_insights', 'ads_management'];
    }

    public function read(string $objectId, string $fields): array
    {
        if (MetaCampaign::where('meta_id', $objectId)->exists()) {
            return $this->campaign($objectId);
        }
        if ($s = MetaAdset::where('meta_id', $objectId)->first()) {
            $meta = (array) ($s->meta ?? []);

            return array_merge(['id' => $s->meta_id, 'name' => $s->name, 'status' => $s->status, 'effective_status' => $s->effective_status,
                'daily_min_spend_target' => $meta['daily_min_spend_target'] ?? null, 'daily_spend_cap' => $meta['daily_spend_cap'] ?? null],
                self::$changed[$objectId] ?? []);
        }
        if ($a = MetaAd::where('meta_id', $objectId)->first()) {
            return array_merge(['id' => $a->meta_id, 'name' => $a->name, 'status' => $a->status, 'effective_status' => $a->effective_status,
                'campaign_id' => $a->campaign_meta_id, 'adset_id' => $a->adset_meta_id, 'creative' => ['id' => $a->meta_creative_id]], self::$changed[$objectId] ?? []);
        }

        return self::$changed[$objectId] ?? []; // .192: lo "creado" por el simulado
    }

    public function status(string $objectId, string $status): void
    {
        if (!in_array($status, MetaWriter::STATUSES, true)) {
            throw new \InvalidArgumentException('Solo se prende o se apaga.');
        }
        self::$changed[$objectId] = array_merge(self::$changed[$objectId] ?? [], ['status' => $status, 'effective_status' => $status]);
    }

    public function adsetMin(string $adsetId, int $cents): void
    {
        self::$changed[$adsetId] = array_merge(self::$changed[$adsetId] ?? [], ['daily_min_spend_target' => (string) max(0, $cents)]);
    }

    /** `.192`: lo "creado" (ad sets copiados y anuncios nuevos), con un número de mentira. */
    private static int $next = 0;

    public function copyAdset(string $adsetId, string $campaignId): string
    {
        $id = 'sim' . ++self::$next;
        self::$changed[$id] = ['id' => $id, 'name' => ($this->read($adsetId, '')['name'] ?? 'Ad set') . ' - Copia', 'status' => 'PAUSED',
            'effective_status' => 'PAUSED', 'campaign_id' => $campaignId];

        return $id;
    }

    public function updateAdset(string $adsetId, array $fields): void
    {
        if (array_diff(array_keys($fields), MetaWriter::ADSET_FIELDS) !== [] || (isset($fields['status']) && !in_array($fields['status'], MetaWriter::STATUSES, true))) {
            throw new \InvalidArgumentException('Al ad set solo se le cambia el nombre, el gasto mínimo o el estado.');
        }
        self::$changed[$adsetId] = array_merge(self::$changed[$adsetId] ?? [], $fields, isset($fields['status']) ? ['effective_status' => $fields['status']] : []);
    }

    public function createCampaign(string $act, array $fields): string
    {
        if (array_diff(array_keys($fields), MetaWriter::CAMPAIGN_FIELDS) !== []) {
            throw new \InvalidArgumentException('Una campaña nueva lleva solo su nombre, objetivo, presupuesto y estrategia.');
        }
        $id = 'sim' . ++self::$next;
        self::$changed[$id] = ['id' => $id, 'status' => 'PAUSED', 'effective_status' => 'PAUSED'] + $fields;

        return $id;
    }

    public function createAd(string $act, string $adsetId, string $name, string $creativeId): string
    {
        $id = 'sim' . ++self::$next;
        self::$changed[$id] = ['id' => $id, 'name' => $name, 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'adset_id' => $adsetId,
            'creative' => ['id' => $creativeId]];

        return $id;
    }
}

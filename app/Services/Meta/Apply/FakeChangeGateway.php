<?php

namespace App\Services\Meta\Apply;

use App\Models\MetaCampaign;
use App\Services\Meta\Upload\MetaWriter;

/**
 * `.190`: el Meta simulado de esta PC, para probar "Aprobar" sin tocar Meta: la campaña sale de lo último que leyó la
 * sincronización y el presupuesto nuevo queda en la memoria (como lo vería el de verdad al volver a leer).
 */
final class FakeChangeGateway implements ChangeGateway
{
    /** @var array<string, int> el presupuesto "cambiado" de cada campaña, en centavos */
    private static array $budgets = [];

    public function campaign(string $campaignId): array
    {
        $c = MetaCampaign::where('meta_id', $campaignId)->first();
        if (!$c) {
            return [];
        }
        $meta = (array) ($c->meta ?? []);

        return ['id' => $c->meta_id, 'name' => $c->name, 'status' => $c->status, 'effective_status' => $c->effective_status,
            'daily_budget' => self::$budgets[$campaignId] ?? ($meta['daily_budget'] ?? null), 'lifetime_budget' => $meta['lifetime_budget'] ?? null,
            'bid_strategy' => $meta['bid_strategy'] ?? null];
    }

    public function campaignBudget(string $campaignId, int $fromCents, int $toCents): void
    {
        // Las mismas reglas que el de verdad (MetaWriter), sin llamar a Meta
        if ($fromCents <= 0 || $toCents <= 0 || abs($toCents - $fromCents) > (int) ceil($fromCents * MetaWriter::BUDGET_MAX_PCT / 100)) {
            throw new \InvalidArgumentException('Un presupuesto no cambia más de ' . MetaWriter::BUDGET_MAX_PCT . ' % de una vez.');
        }
        self::$budgets[$campaignId] = $toCents;
    }

    public function scopes(): ?array
    {
        return ['ads_read', 'read_insights', 'ads_management'];
    }
}

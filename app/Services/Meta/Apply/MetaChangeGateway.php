<?php

namespace App\Services\Meta\Apply;

use App\Models\MetaConnection;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use App\Services\Meta\Upload\MetaUploadGateway;
use App\Services\Meta\Upload\MetaWriter;

/** `.190`: el de verdad: lee con MetaClient (solo lectura) y escribe con MetaWriter (lo único que escribe en Meta). */
final class MetaChangeGateway implements ChangeGateway
{
    /** Lo que se lee de la campaña antes y después de cambiarla. */
    public const CAMPAIGN_FIELDS = 'id,name,status,effective_status,daily_budget,lifetime_budget,bid_strategy';

    public function __construct(private readonly MetaClient $reader, private readonly MetaWriter $writer)
    {
    }

    /** El de verdad o, con el Meta simulado de esta PC (APP_ENV=local y META_FAKE_UPLOADS), el simulado. */
    public static function for(MetaConnection $connection): ChangeGateway
    {
        if (MetaUploadGateway::simulated()) {
            return new FakeChangeGateway();
        }

        return new self(MetaClient::for($connection), MetaWriter::for($connection));
    }

    public function campaign(string $campaignId): array
    {
        return $this->reader->get($campaignId, ['fields' => self::CAMPAIGN_FIELDS]);
    }

    public function campaignBudget(string $campaignId, int $fromCents, int $toCents, bool $floor = false): void
    {
        $this->writer->campaignBudget($campaignId, $fromCents, $toCents, $floor);
    }

    public function read(string $objectId, string $fields): array
    {
        return $this->reader->get($objectId, ['fields' => $fields]);
    }

    public function status(string $objectId, string $status): void
    {
        $this->writer->status($objectId, $status);
    }

    public function adsetMin(string $adsetId, int $cents): void
    {
        $this->writer->updateAdset($adsetId, ['daily_min_spend_target' => max(0, $cents)]);
    }

    public function copyAdset(string $adsetId, string $campaignId): string
    {
        return $this->writer->copyAdset($adsetId, $campaignId);
    }

    public function updateAdset(string $adsetId, array $fields): void
    {
        $this->writer->updateAdset($adsetId, $fields);
    }

    public function createAd(string $act, string $adsetId, string $name, string $creativeId): string
    {
        return $this->writer->ad($act, ['name' => $name, 'adset_id' => $adsetId, 'creative' => ['creative_id' => $creativeId], 'status' => 'ACTIVE']);
    }

    public function createCampaign(string $act, array $fields): string
    {
        return $this->writer->createCampaign($act, $fields);
    }

    public function scopes(): ?array
    {
        try {
            $rows = $this->reader->get('me/permissions')['data'] ?? [];
        } catch (MetaApiException $e) {
            if ($e->affectsConnection()) {
                throw $e;
            }

            return null;
        }

        return array_values(array_map(fn ($p) => (string) $p['permission'],
            array_filter($rows, fn ($p) => ($p['status'] ?? '') === 'granted' && isset($p['permission']))));
    }
}

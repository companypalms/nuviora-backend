<?php

namespace App\Services\Meta\Apply;

/**
 * `.190`: lo que necesita "Aprobar" para cambiar algo en Meta: leer cómo está ahora y cambiarlo. El de verdad
 * (MetaChangeGateway) y el simulado de esta PC (FakeChangeGateway); va aparte del de "Aprobar y subir" (.155).
 */
interface ChangeGateway
{
    /**
     * La campaña como está ahora en Meta.
     *
     * @return array{id?: string, name?: string, status?: string, effective_status?: string, daily_budget?: string|int,
     *               lifetime_budget?: string|int, bid_strategy?: string} los montos en centavos, como los da Meta
     */
    public function campaign(string $campaignId): array;

    /**
     * El presupuesto diario de la campaña, en centavos (MetaWriter: como mucho un 20 % de una vez; `.220` "floor": bajar al
     * mínimo antes de pausar, la única bajada de más).
     */
    public function campaignBudget(string $campaignId, int $fromCents, int $toCents, bool $floor = false): void;

    /** Los permisos del token ahora mismo, o null si Meta no los quiso decir. */
    public function scopes(): ?array;

    /** `.191`: un anuncio, ad set o campaña como está ahora en Meta, con esos campos. */
    public function read(string $objectId, string $fields): array;

    /** `.191`: prenderlo o apagarlo (ACTIVE o PAUSED). */
    public function status(string $objectId, string $status): void;

    /** `.191`: el gasto mínimo diario de un ad set, en centavos (0 lo quita). */
    public function adsetMin(string $adsetId, int $cents): void;

    /** `.192`: copia un ad set (sin sus anuncios) en esa campaña, apagado. @return string el ad set nuevo */
    public function copyAdset(string $adsetId, string $campaignId): string;

    /** `.192`: el nombre, el gasto mínimo o el estado de un ad set (MetaWriter::ADSET_FIELDS). */
    public function updateAdset(string $adsetId, array $fields): void;

    /** `.192`: un anuncio nuevo con un creativo que ya existe (el mismo post). @return string el anuncio nuevo */
    public function createAd(string $act, string $adsetId, string $name, string $creativeId): string;

    /** `.193`: una campaña nueva, apagada (MetaWriter::CAMPAIGN_FIELDS). @return string la campaña nueva */
    public function createCampaign(string $act, array $fields): string;
}

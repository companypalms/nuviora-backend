<?php

namespace App\Services\Meta\Queue;

/**
 * «Una idea distinta» (dueño, 24/12/2026): no hay ideas propias sin referencia, pero sí ideas distintas, con un porqué validado en datos y
 * de 1 a 3 videos de referencia (por ejemplo, un formato que funciona en otro nicho). La primera referencia queda como la de la pieza
 * (source_reference_id): con ella se compara. Las otras, aparte. Quien revisa lee el porqué antes de ver el video.
 */
final class PieceIdea
{
    public const SOURCE = 'idea';

    public const WHY_MIN = 30;

    public const WHY_MAX = 500;

    /** Las que se suman a la primera. */
    public const MORE_MAX = 2;

    public static function ready(): bool
    {
        return SchemaMemo::has('creative_batch_pieces', 'idea_why');
    }

    public static function why(mixed $text): ?string
    {
        return is_string($text) && trim($text) !== '' ? mb_substr(trim($text), 0, self::WHY_MAX) : null;
    }

    /** Las otras referencias, sin repetir la primera. */
    public static function more(mixed $ids, ?int $first): array
    {
        $ids = array_filter(array_map('intval', is_array($ids) ? $ids : []), fn (int $id) => $id > 0 && $id !== $first);

        return array_slice(array_values(array_unique($ids)), 0, self::MORE_MAX);
    }

    public static function problem(?string $why): ?string
    {
        return mb_strlen((string) $why) < self::WHY_MIN ? 'cuenta por qué puede funcionar tu idea y con qué datos (' . self::WHY_MIN . ' letras o más).' : null;
    }
}

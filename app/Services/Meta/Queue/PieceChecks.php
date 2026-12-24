<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Models\Setting;
use App\Services\Meta\Decisions\DecisionSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * La checklist de cada pieza (dueño, 22/12/2026, paso 4 de PLAN-CALIDAD-DE-CREATIVOS): antes de entregar, quien la hizo contesta
 * cada punto, «Cumple» o «Avisarle a mi líder» con su porqué. Sin eso no se entrega. Lo que avisa no frena nada: le sale a quien
 * revisa. Se apaga en Meta Ads › Configuración › «Cola y banca» (DecisionSettings, piece_checklist).
 *
 * Solo la pide un archivo nuevo: el que ya se había entregado, o el que se subió antes de esta versión, pasa como siempre.
 */
final class PieceChecks
{
    public const REASON_MIN = 10;

    public const REASON_MAX = 300;

    /** Desde cuándo se pide (la pone la migración al publicar). */
    public const SINCE = 'meta.piece_checklist_since';

    /** Están la tabla y las columnas (si el código llega antes que su migración, se entrega como siempre). */
    public static function ready(): bool
    {
        return SchemaMemo::has('creative_piece_alerts');
    }

    public static function on(): bool
    {
        return self::ready() && (bool) ((new DecisionSettings())->get()['piece_checklist'] ?? true);
    }

    /** ¿Ese archivo (o ese borrador) es de antes de la checklist? */
    public static function before(mixed $date): bool
    {
        $since = Setting::get(self::SINCE);

        return $since !== null && $date !== null && Carbon::parse($date)->lt(Carbon::parse($since));
    }

    /**
     * La lista de cada pieza del encargo, de video y de imagen: vale la del archivo que suba.
     *
     * @param bool $own la entrega el líder
     * @param bool $short la lista corta (PieceLessons)
     * @return array<int, array{video: list<array>, image: list<array>, look: bool, short: bool}> look: el video lleva la última mirada (PieceLook)
     */
    public static function lists(CreativeBatch $b, ?string $angleName, bool $own, bool $short = false): array
    {
        return array_map(fn (array $c) => ['video' => PieceCatalog::groups('video', $c + ['short' => $short]), 'image' => PieceCatalog::groups('image', $c + ['short' => $short]), 'look' => $c['look'], 'short' => $short],
            self::contexts($b, $angleName, $own));
    }

    /**
     * Lo que hay que saber de cada pieza para armar sus frases (PieceCatalog).
     *
     * @return array<int, array{order: ?string, angle: ?string, style: ?string, varies: bool, alone: bool, own: bool, look: bool}>
     */
    public static function contexts(CreativeBatch $b, ?string $angleName, bool $own = false): array
    {
        $orders = array_column(EditorWork::withOrders($b->pieces->map(fn (CreativeBatchPiece $p) => ['id' => $p->id])->all(), $b, $angleName), 'order', 'id');

        return $b->pieces->mapWithKeys(fn (CreativeBatchPiece $p) => [$p->id => ['order' => $orders[$p->id]['key'] ?? null, 'angle' => $angleName ?: $b->angle_code,
            'style' => $p->asked_style, 'varies' => (bool) $b->iteratesId(), 'alone' => $b->pieces->count() === 1, 'own' => $own, 'look' => PieceLook::on()]])->all();
    }

    /** Lo contestado, limpio: solo puntos que existen y las dos respuestas que hay. */
    public static function clean(mixed $points): array
    {
        $out = [];
        foreach (is_array($points) ? $points : [] as $key => $p) {
            $state = is_array($p) ? ($p['state'] ?? null) : null;
            if (isset(PieceCatalog::NAMES[$key]) && !in_array($key, [PieceCatalog::ORIGIN, PieceCatalog::STAGE], true) && in_array($state, ['ok', 'note'], true)) {
                $out[$key] = $state === 'ok' ? ['state' => 'ok'] : ['state' => 'note', 'reason' => mb_substr(trim((string) ($p['reason'] ?? '')), 0, self::REASON_MAX)];
            }
        }

        return $out;
    }

    /** Lo que se conserva al cambiar el archivo antes de entregar: todo, menos haberlo visto completo. */
    public static function kept(mixed $points): array
    {
        return array_diff_key(self::clean($points), [PieceCatalog::SEEN => 1]);
    }

    /**
     * Los puntos que le tocan a esa pieza con lo que contestó.
     *
     * @param list<array> $groups PieceCatalog::groups
     * @return array{points: array<string, array>, problem: ?string}
     */
    public static function answered(array $groups, ?string $source, mixed $points): array
    {
        $asked = array_filter(array_merge(...array_column($groups, 'points')), fn (array $p) => !$p['reference'] || !in_array($source, ['own', PieceIdea::SOURCE], true));
        $given = array_intersect_key(self::clean($points), array_flip(array_column($asked, 'key')));
        $missing = count($asked) - count($given);
        if ($missing > 0) {
            return ['points' => $given, 'problem' => ($missing === 1 ? 'falta 1 punto' : "faltan {$missing} puntos") . ' de su lista.'
                // Quien no recargó la página después de publicar todavía no ve la lista
                . ($given === [] ? ' Si no la ves, recarga la página: lo que subiste sigue ahí.' : '')];
        }
        foreach ($asked as $p) {
            $a = $given[$p['key']];
            if ($a['state'] === 'note' && mb_strlen($a['reason']) < self::REASON_MIN) {
                return ['points' => $given, 'problem' => 'cuenta por qué en «' . $p['label'] . '» (' . self::REASON_MIN . ' letras o más).'];
            }
        }

        return ['points' => $given, 'problem' => null];
    }

    /** Se entregó: cada punto con nota queda como un aviso para quien revisa. */
    public static function alert(CreativePieceCheck $check): void
    {
        PieceWatch::delivered($check);
        if (PieceLook::on() && $why = PieceLook::missing($check->aida)) {
            CreativePieceAlert::create(['check_id' => $check->id, 'point' => 'aida', 'origin' => 'self', 'level' => 'grave', 'editor_reason' => $why]);
        }
        foreach (self::clean($check->points) as $key => $p) {
            if ($p['state'] === 'note') {
                CreativePieceAlert::create(['check_id' => $check->id, 'point' => $key, 'origin' => 'self',
                    'level' => in_array($key, PieceCatalog::GRAVE, true) ? 'grave' : 'amber', 'editor_reason' => $p['reason']]);
            }
        }
    }

    /**
     * Lo que avisó el editor en cada archivo entregado del encargo, lo más grave primero. La pieza que no cambió en una corrección
     * sigue con su archivo y con lo que se avisó de él.
     *
     * @param CreativeBatch|Collection<int, CreativeBatch> $b
     * Los que salen solos (PieceWatch) traen además qué se vio y en qué segundos; los que están en prueba no salen aquí.
     *
     * @return callable(array): list<array{id: int, point: string, label: string, grave: bool, reason: ?string, origin: string, verdict: ?string, decided_by: ?int}> de una pieza de una entrega
     */
    public static function alertsOf(CreativeBatch|Collection $b): callable
    {
        $key = fn (?int $fileId, mixed $pieceId, ?string $link) => $fileId ? "f{$fileId}" : "p{$pieceId}:{$link}";
        $by = [];
        if (self::ready()) {
            $checks = CreativePieceCheck::whereIn('creative_batch_piece_id', ($b instanceof CreativeBatch ? $b->pieces : $b->flatMap->pieces)->pluck('id'))->whereNotNull('delivered_at')->get()->keyBy('id');
            foreach (CreativePieceAlert::whereIn('check_id', $checks->keys())->orderBy('id')->get()->whereNotIn('shown_to', ['leader', PieceWinner::SHOWN])->sortBy(fn ($a) => ['grave' => 0, 'red' => 1][$a->level] ?? 2) as $a) {
                $c = $checks[$a->check_id];
                $by[$key($c->stored_file_id, $c->creative_batch_piece_id, $c->link)][$a->code ? "a{$a->id}" : $a->point] = ['id' => $a->id, 'point' => $a->point,
                    'label' => PieceCatalog::NAMES[$a->point] ?? $a->point, 'grave' => $a->level === 'grave', 'reason' => $a->editor_reason,
                    'origin' => $a->origin, 'verdict' => $a->verdict, 'decided_by' => $a->verdict_by] + PieceWatch::extra($a);
            }
        }

        return fn (array $p) => array_values($by[$key((int) ($p['file_id'] ?? 0) ?: null, $p['piece_id'] ?? 0, $p['link'] ?? null)] ?? []);
    }
}

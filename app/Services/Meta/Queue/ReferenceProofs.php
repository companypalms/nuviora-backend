<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeReference;
use App\Models\User;
use App\Services\Meta\Decisions\DecisionSettings;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * La prueba de cada referencia (paso 11 de PLAN-CALIDAD-DE-CREATIVOS): se contesta una vez por referencia, y el líder la comprueba una
 * vez, abriendo el original. «No es verdad» devuelve la pieza y la referencia no se usa hasta que alguien corrija su prueba.
 */
final class ReferenceProofs
{
    public static function ready(): bool
    {
        return SchemaMemo::has('creative_references', 'proof_at');
    }

    /** @return array{days: int, copies: int, views: int} */
    public static function limits(): array
    {
        $s = (new DecisionSettings())->get();

        return ['days' => (int) $s['ref_days'], 'copies' => (int) $s['ref_copies'], 'views' => (int) $s['ref_views']];
    }

    /** Las que ya ganaron en Nuviora: no hace falta probarlas. */
    public static function won(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $won = fn (string $column) => DB::table('creative_batch_pieces')->whereIn($column, $ids)->where('result', 'Ganó')->distinct()->pluck($column);

        return $won('source_reference_id')->merge(HookSource::ready() ? $won('hook_reference_id') : [])->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** ¿Se sabe que es un ganador? Ya ganó en Nuviora, o lo dicen sus días, sus copias o sus vistas, y nadie dijo que no es verdad. */
    public static function wins(CreativeReference $r): bool
    {
        if (!self::ready() || $r->verified === 'no') {
            return false;
        }

        return self::won([$r->id]) !== [] || ($r->proof_at !== null && ReferenceProof::assess(self::data($r), self::limits(), $r->proof_at->toDateString())['level'] !== 'red');
    }

    /**
     * Lo que se ve de la prueba de cada una. Antes de comprobarla, el líder no ve ningún color: solo lo que dice el editor.
     * state: missing (nadie la ha probado), ready, blocked («No es verdad»); check: le toca comprobarla a quien mira.
     *
     * @param Collection<int, CreativeReference> $refs
     * @param array{id: int, role: ?string} $who
     * @return array<int, ?array>
     */
    public static function present(Collection $refs, array $who): array
    {
        if (!self::ready() || $refs->isEmpty()) {
            return [];
        }
        $limits = self::limits();
        $won = array_flip(self::won($refs->pluck('id')->all()));
        $names = User::whereIn('id', $refs->pluck('proof_by')->merge($refs->pluck('verified_by'))->filter()->unique())->get(['id', 'names', 'surnames'])
            ->mapWithKeys(fn (User $u) => [$u->id => EditorWork::name($u)]);
        $judges = ReferenceLibrary::seesResults($who);

        return $refs->mapWithKeys(function (CreativeReference $r) use ($limits, $won, $names, $who, $judges) {
            $wins = isset($won[$r->id]);
            $a = $r->proof_at !== null || $wins ? ReferenceProof::assess(self::data($r), $limits, ($r->proof_at ?? now())->toDateString(), $wins) : null;
            $check = $judges && !$wins && $r->proof_at !== null && $r->verified === null && (int) $r->proof_by !== $who['id'];
            $by = $names[$r->proof_by] ?? null;

            return [$r->id => [
                'origin' => $r->origin, 'started_on' => $r->started_on?->toDateString(), 'copies' => $r->copies, 'views' => $r->views, 'reason' => $r->proof_reason,
                'by' => $by, 'at' => $r->proof_at?->toIso8601String(), 'verified' => $r->verified, 'verified_by' => $names[$r->verified_by] ?? null,
                'state' => $r->verified === 'no' ? 'blocked' : ($a === null ? 'missing' : 'ready'), 'check' => $check, 'editable' => $editable = self::editable($r, $who, $limits),
                'level' => $check || $r->verified === 'no' ? null : ($a['level'] ?? null),
                'title' => match (true) {
                    $r->verified === 'no' => 'No coincide con el original',
                    $check => 'Lo dice ' . ($by ?? 'el editor') . ($a['facts'] !== '' ? ": {$a['facts']}" : ''),
                    $wins && $judges => 'Probado: ya ganó en Nuviora',
                    default => $a['title'] ?? null,
                },
                // Lo que pregunta, solo a quien lo puede contestar
                'hint' => $check || $r->verified === 'no' || !$editable ? null : ($a['hint'] ?? null), 'facts' => $a['facts'] ?? '',
            ]];
        })->all();
    }

    private static function data(CreativeReference $r): array
    {
        return ['started_on' => $r->started_on?->toDateString(), 'copies' => $r->copies, 'views' => $r->views];
    }

    /**
     * Se contesta una vez. Después la cambia quien la puso (mientras no esté comprobada), el líder o el dueño; o cualquiera, si no era verdad o el link no abre. A una ya comprobada
     * que con los números del 24/12/2026 quedó en «Falta prueba» por no tener la fecha, también se la completa cualquiera (y se comprueba otra vez).
     */
    private static function editable(CreativeReference $r, array $who, array $limits): bool
    {
        return $r->proof_at === null || ($r->verified === 'yes' && $r->started_on === null && (int) $r->views < $limits['views']) || in_array($r->verified, ['no', 'dead'], true) || ReferenceLibrary::seesResults($who) || ($r->verified === null && (int) $r->proof_by === $who['id']);
    }

    /**
     * Guarda la prueba (y el link, si no lo tenía o no abre). "preview": solo dice el color, mientras escribe.
     *
     * @param array{origin?: ?string, started_on?: ?string, copies?: ?int, views?: ?int, reason?: ?string, link?: ?string} $data
     * @return array{level: string, title: string, hint: ?string, facts: string}|null null: todavía no puso ningún número
     */
    public static function save(CreativeReference $r, User $actor, array $data, bool $preview = false): ?array
    {
        abort_unless(self::ready(), 404);
        $today = now(config('app.timezone'))->toDateString();
        $limits = self::limits();
        $given = array_intersect_key($data, ['started_on' => 1, 'copies' => 1, 'views' => 1]);
        if ($preview) {
            return array_filter($given) === [] || ($given['started_on'] ?? null) > $today ? null : ReferenceProof::assess($given, $limits, $today);
        }

        return DB::transaction(function () use ($r, $actor, $data, $given, $today, $limits) {
            $r = CreativeReference::lockForUpdate()->findOrFail($r->id);
            if (!self::editable($r, EditorWork::who($actor), $limits)) {
                throw ValidationException::withMessages(['proof' => "{$r->code()} ya tiene su prueba. Si algo no está bien, dile a tu líder."]);
            }
            $link = trim((string) ($data['link'] ?? '')) ?: (string) $r->link;
            // Un link que sirve lo cambia solo quien la subió o el líder: los demás ponen la prueba de ese
            if (ReferenceLibrary::validLink((string) $r->link) && !in_array($r->verified, ['no', 'dead'], true) && (int) $r->uploaded_by !== (int) $actor->id && EditorWork::who($actor)['role'] === EditorRules::EDITOR) {
                $link = (string) $r->link;
            }
            $errors = ReferenceProof::errors($data, $limits, $today, ReferenceLibrary::validLink($link));
            $key = isset($errors['link']) ? null : ReferenceLibrary::linkKey($link);
            if ($key !== null && $same = CreativeReference::whereNull('archived_at')->where('id', '!=', $r->id)->where('link_key', $key)->first()) {
                $errors['link'] = "Ese link ya es el de {$same->code()}. Usa esa.";
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $r->forceFill(['origin' => $data['origin'], 'started_on' => $data['started_on'] ?? null, 'copies' => ($data['copies'] ?? 0) ?: null, 'views' => ($data['views'] ?? 0) ?: null,
                'proof_reason' => trim((string) ($data['reason'] ?? '')) ?: null, 'link' => $link, 'link_key' => $key,
                'proof_by' => $actor->id, 'proof_at' => now(),
                // Cambió lo que se había comprobado: se comprueba otra vez
                'verified' => null, 'verified_by' => null, 'verified_at' => null])->save();

            return ReferenceProof::assess($given, $limits, $today);
        });
    }

    /** Quien revisa abrió el original y dice si es verdad. */
    public static function verify(CreativeReference $r, User $actor, string $verdict): void
    {
        abort_unless(self::ready(), 404);
        if (!ReferenceLibrary::seesResults(EditorWork::who($actor))) {
            throw new HttpResponseException(response()->json(['status' => false, 'message' => 'Comprobar una referencia lo hace el editor líder.'], 403));
        }
        if ($r->proof_at === null) {
            throw ValidationException::withMessages(['verdict' => "{$r->code()} todavía no tiene su prueba."]);
        }
        $r->forceFill(['verified' => $verdict, 'verified_by' => $actor->id, 'verified_at' => now()])->save();
    }

    /**
     * Por qué no se puede entregar con esas referencias (null: se puede).
     *
     * @param Collection<int, CreativeReference> $refs
     * @return array<int, ?string>
     */
    public static function problems(Collection $refs): array
    {
        if (!self::ready() || $refs->isEmpty()) {
            return [];
        }
        $won = array_flip(self::won($refs->pluck('id')->all()));

        return $refs->mapWithKeys(fn (CreativeReference $r) => [$r->id => match (true) {
            $r->verified === 'no' => "lo que dice {$r->code()} no coincide con el original. Corrige su prueba o elige otra.",
            $r->proof_at === null && !isset($won[$r->id]) => "falta decir por qué {$r->code()} es un ganador. Si no ves dónde, recarga la página.",
            default => null,
        }])->all();
    }

    /** Todas las referencias de una pieza entregada: de la que salió, la del hook y las otras de su idea. @return list<int> */
    public static function idsOf(array $piece): array
    {
        return array_values(array_unique(array_filter(array_map('intval', [$piece['reference_id'] ?? 0, $piece['hook_reference_id'] ?? 0, ...(array) ($piece['idea_reference_ids'] ?? [])]))));
    }

    /**
     * Al revisar: el líder comprueba cada referencia una vez antes de aprobar, y lo que no es verdad se devuelve, a nombre de quien
     * puso la prueba (si fue otra persona, a quien la usó no le corta nada).
     *
     * @param list<array> $pieces las de la entrega
     * @param list<array> $rows PieceFailures::parse
     * @return list<array>
     */
    public static function judge(array $pieces, array $who, bool $approve, array $rows): array
    {
        if (!self::ready()) {
            return $rows;
        }
        $refs = CreativeReference::whereIn('id', array_merge([], ...array_map(self::idsOf(...), $pieces)))->get()->keyBy('id');
        $shown = self::present($refs, $who);
        foreach ($pieces as $p) {
            foreach (self::idsOf($p) as $id) {
                $r = $refs->get($id);
                $code = (string) ($p['code'] ?? 'Pieza');
                if ($r === null) {
                    continue;
                }
                if ($approve && $who['role'] === EditorRules::LEADER && ($r->verified === 'no' || $shown[$id]['check'])) {
                    throw ValidationException::withMessages(['references' => $r->verified === 'no'
                        ? "{$code}: dijiste que {$r->code()} no es verdad. Devuélvela, o cambia esa respuesta."
                        : "{$code}: abre el original de {$r->code()} y di si es verdad. Si no te aparece, recarga la página."]);
                }
                if (!$approve && $r->verified === 'no') {
                    $rows[] = ['piece_id' => (int) $p['piece_id'], 'code' => $code, 'kind' => 'video', 'point' => PieceCatalog::ORIGIN, 'ask' => PieceCatalog::ORIGIN,
                        'label' => 'De dónde salió', 'text' => "Lo que dice {$r->code()} no coincide con el original", 'short' => "la prueba de {$r->code()}",
                        'help' => PieceCatalog::ORIGIN_HELP, 'note' => null, 'marks' => [], 'maker' => $r->proof_by, 'said' => 'ok'];
                    break;
                }
            }
        }

        return $rows;
    }
}

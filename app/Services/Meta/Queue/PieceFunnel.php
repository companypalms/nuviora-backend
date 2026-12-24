<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Products\ProductModes;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ¿Para quién es cada pieza? TOFU, MOFU o BOFU (dueño, 24/12/2026). Se elige en cada una. Una BOFU le sale al líder como una alarma en cuanto
 * el editor la marca, aunque no haya subido el video: él dice si la acepta (el dueño no tiene que aprobarla). Si la hace el líder, la
 * decide él mismo. Un «no» no cuenta en contra de nadie.
 */
final class PieceFunnel
{
    /** Cada una con para quién es y un ejemplo: los textos los aprobó el dueño. */
    public const STAGES = [
        'tofu' => ['TOFU', 'Todavía no conoce el problema ni el producto', '¿Te duele el talón al dar el primer paso en la mañana?'],
        'mofu' => ['MOFU', 'Conoce el problema y busca cómo resolverlo', 'Mira cómo se usa esta tobillera en el día'],
        'bofu' => ['BOFU', 'Ya conoce el producto y le falta decidirse', 'Pide la tuya hoy y paga al recibir'],
    ];

    public const REASON_MIN = 10;

    public const REASON_MAX = 300;

    /** Mientras el encargo está así, el líder puede contestar. */
    private const OPEN = ['approved', 'production', 'review'];

    public static function ready(): bool
    {
        return SchemaMemo::has('creative_batch_pieces', 'funnel');
    }

    /** El encargo es para gente que no conoce el problema: es TOFU y no se elige. */
    public static function fixed(CreativeBatch $b, CreativeBatchPiece $p): bool
    {
        return ($p->test ?: $b->kind) === 'top_funnel';
    }

    /** Lo que va a quedar en la pieza: lo que mandó la pantalla, o lo que ya tenía. */
    public static function choice(CreativeBatch $b, CreativeBatchPiece $p, mixed $given): ?string
    {
        return self::fixed($b, $p) ? 'tofu' : (isset(self::STAGES[(string) $given]) ? (string) $given : $p->funnel);
    }

    /** Lo que se lee de una pieza: qué es y, si es BOFU, qué dijo el líder. @param array<int, string> $names */
    public static function show(CreativeBatchPiece $p, array $names): array
    {
        return self::ready() ? ['funnel' => $p->funnel, 'bofu' => $p->bofu_state === null ? null
            : ['state' => $p->bofu_state, 'by' => $names[$p->bofu_by] ?? null, 'reason' => $p->bofu_reason]] : [];
    }

    /** Quién contestó cada una. @param Collection<int, CreativeBatchPiece> $pieces */
    public static function names(Collection $pieces): array
    {
        $ids = self::ready() ? $pieces->pluck('bofu_by')->filter()->unique() : collect();

        return $ids->isEmpty() ? [] : User::whereIn('id', $ids)->get(['id', 'names', 'surnames'])->mapWithKeys(fn (User $u) => [$u->id => EditorWork::name($u)])->all();
    }

    /**
     * Lo eligió quien la hace: queda en la pieza. Una BOFU nueva le llega al líder; la del líder queda aceptada por él. Quien llama ya
     * tiene el encargo tomado.
     */
    public static function mark(CreativeBatch $b, CreativeBatchPiece $p, User $actor, mixed $stage): void
    {
        if (!self::ready() || !isset(self::STAGES[(string) $stage])) {
            return;
        }
        $stage = (string) self::choice($b, $p, $stage);
        $leader = EditorWork::who($actor)['role'] === EditorRules::LEADER;
        if ($p->funnel === $stage && !($leader && $p->bofu_state === 'pending')) {
            return;
        }
        $bofu = $stage === 'bofu';
        $p->forceFill(['funnel' => $stage, 'bofu_state' => $bofu ? ($leader ? 'accepted' : 'pending') : null,
            'bofu_by' => $bofu && $leader ? $actor->id : null, 'bofu_at' => $bofu && $leader ? now() : null, 'bofu_reason' => null])->save();
        if ($bofu && !$leader) {
            $message = self::code($p) . ' es BOFU: ' . EditorWork::name($actor) . ' pregunta si la aceptas. Toca para contestar.';
            DB::afterCommit(fn () => self::tell(User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', EditorRules::LEADER))->get(), 'bofu_ask', $message, '/editor/equipo'));
        }
    }

    /** El líder contesta: la acepta, o que la cambie, con su porqué. Puede cambiar su respuesta mientras no esté aprobada. */
    public static function answer(CreativeBatchPiece $piece, User $actor, bool $accept, ?string $reason): CreativeBatchPiece
    {
        abort_unless(self::ready(), 404);
        if (EditorWork::who($actor)['role'] !== EditorRules::LEADER) {
            throw new HttpResponseException(response()->json(['status' => false, 'message' => 'Aceptar una BOFU lo hace el editor líder.'], 403));
        }
        $reason = trim((string) $reason);
        if (!$accept && mb_strlen($reason) < self::REASON_MIN) {
            throw ValidationException::withMessages(['reason' => 'Cuenta por qué no (' . self::REASON_MIN . ' letras o más): lo lee quien la hace.']);
        }

        return DB::transaction(function () use ($piece, $actor, $accept, $reason) {
            $b = CreativeBatch::lockForUpdate()->findOrFail($piece->creative_batch_id);
            $p = $b->pieces()->findOrFail($piece->id);
            if ($p->bofu_state === null || !in_array($b->status, self::OPEN, true)) {
                throw ValidationException::withMessages(['piece' => self::code($p) . ' ya no espera tu respuesta: cambió mientras la mirabas.']);
            }
            $was = $p->bofu_state;
            // Con un «no», la pieza se queda sin nada elegido: quien la hace elige otra vez
            $p->forceFill(['funnel' => $accept ? 'bofu' : null, 'bofu_state' => $accept ? 'accepted' : 'rejected', 'bofu_by' => $actor->id, 'bofu_at' => now(),
                'bofu_reason' => $accept ? null : mb_substr($reason, 0, self::REASON_MAX)])->save();
            // Lo que está en revisión se le dice al devolverlo; aquí, solo mientras lo está haciendo
            $editor = $was !== $p->bofu_state && $b->status !== 'review' ? User::whereNull('deactivated_at')->find($b->editor_id) : null;
            if ($editor !== null && (int) $editor->id !== (int) $actor->id) {
                $message = self::code($p) . ($accept ? ': tu líder aceptó que sea BOFU. Sigue así.' : ": tu líder prefiere que no sea BOFU. {$p->bofu_reason} Toca para elegir otra.");
                DB::afterCommit(fn () => self::tell([$editor], $accept ? 'bofu_yes' : 'bofu_no', $message, '/editor'));
            }

            return $p;
        });
    }

    /** Las BOFU que esperan al líder, la más vieja primero. @return list<array{piece_id: int, batch_id: int, code: string, batch: ?string, product: ?string, angle: ?string, editor: ?string}> */
    public static function waiting(): array
    {
        if (!self::ready()) {
            return [];
        }
        $batches = ProductModes::withoutHeld(CreativeBatch::query())->whereIn('status', self::OPEN)->whereHas('pieces', fn ($q) => $q->where('bofu_state', 'pending'))
            ->with(['product:id,title,showable_name', 'editor:id,names,surnames', 'pieces' => fn ($q) => $q->where('bofu_state', 'pending')])->get();

        return $batches->flatMap(fn (CreativeBatch $b) => $b->pieces->map(fn (CreativeBatchPiece $p) => ['piece_id' => $p->id, 'batch_id' => $b->id, 'code' => self::code($p), 'batch' => $b->code(),
            'product' => $b->product?->showable_name ?: $b->product?->title, 'angle' => $b->angle_code, 'editor' => $b->editor ? EditorWork::name($b->editor) : null]))
            ->sortBy('piece_id')->values()->all();
    }

    /**
     * Al revisar: el líder contesta cada BOFU antes de aprobar, y la que no aceptó se devuelve. Si aprueba el dueño, queda aceptada.
     *
     * @param list<array> $rows PieceFailures::parse
     * @return list<array>
     */
    public static function judge(CreativeBatch $b, array $sent, User $actor, bool $approve, array $rows): array
    {
        if (!self::ready()) {
            return $rows;
        }
        $kinds = array_column($sent, 'style', 'piece_id');
        $leader = EditorWork::who($actor)['role'] === EditorRules::LEADER;
        foreach ($b->pieces()->whereIn('bofu_state', ['pending', 'rejected'])->get() as $p) {
            $code = self::code($p);
            if ($approve && $leader) {
                throw ValidationException::withMessages(['bofu' => $p->bofu_state === 'pending' ? "{$code} es BOFU: di si la aceptas. Si no te aparece, recarga la página."
                    : "{$code}: dijiste que no la aceptas como BOFU. Devuélvela, o cambia esa respuesta."]);
            }
            if ($approve) {
                $p->forceFill(['funnel' => 'bofu', 'bofu_state' => 'accepted', 'bofu_by' => $actor->id, 'bofu_at' => now(), 'bofu_reason' => null])->save();
            } elseif ($p->bofu_state === 'rejected') {
                // Lo había dicho él mismo: no cuenta en contra
                $rows[] = ['piece_id' => (int) $p->id, 'code' => $code, 'kind' => ($kinds[$p->id] ?? null) === 'imagen' ? 'image' : 'video', 'point' => PieceCatalog::STAGE, 'ask' => PieceCatalog::STAGE,
                    'label' => 'No como BOFU', 'text' => 'Tu líder prefiere que no sea BOFU', 'short' => 'que no sea BOFU', 'help' => PieceCatalog::STAGE_HELP,
                    'note' => $p->bofu_reason, 'marks' => [], 'said' => 'note'];
            }
        }

        return $rows;
    }

    private static function code(CreativeBatchPiece $p): string
    {
        return $p->code() ?? "Pieza {$p->position}";
    }

    /** Un error del aviso no frena nada. */
    private static function tell(iterable $users, string $type, string $message, string $url): void
    {
        foreach ($users as $u) {
            try {
                $u->notify(new MetaWorkNotification($type, $message, $url));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}

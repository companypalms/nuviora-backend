<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceCheck;
use App\Models\StoredFile;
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
 *
 * La IA lo comprueba en cada archivo (PieceStage): si dijeron TOFU o MOFU y ella ve BOFU, la alarma sale igual, con lo que vio (`bofu_check_id`
 * dice de qué archivo). El líder puede contestar además que la IA se equivocó. Al editor no le sale lo de la IA, solo lo que dijo su líder.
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

    /** ¿La alarma salió de lo que vio la IA, y no de lo que marcó quien la hace? */
    private static function fromAi(CreativeBatchPiece $p): bool
    {
        return $p->bofu_check_id !== null;
    }

    /**
     * Lo que se lee de una pieza: qué es y, si es BOFU, qué dijo el líder. Al editor no le sale lo que vio la IA mientras su líder no conteste.
     *
     * @param array<int, string> $names
     */
    public static function show(CreativeBatchPiece $p, array $names, ?string $role): array
    {
        if (!self::ready()) {
            return [];
        }
        $hidden = $p->bofu_state === null || ($role === EditorRules::EDITOR && self::fromAi($p) && in_array($p->bofu_state, ['pending', 'wrong'], true));

        return ['funnel' => $p->funnel, 'bofu' => $hidden ? null : ['state' => $p->bofu_state, 'by' => $names[$p->bofu_by] ?? null, 'reason' => $p->bofu_reason, 'ai' => self::fromAi($p),
            // El archivo del que se habla: con otro, ya no vale
            'file_id' => self::fromAi($p) ? (int) CreativePieceCheck::whereKey($p->bofu_check_id)->value('stored_file_id') : null]];
    }

    /** ¿La hace un líder? Lo suyo lo decide él mismo. */
    public static function byLeader(?int $userId): bool
    {
        return $userId !== null && User::whereKey($userId)->whereHas('role', fn ($q) => $q->where('description', EditorRules::LEADER))->exists();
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
     *
     * @param ?int $fileId el archivo que se está entregando (sin decirlo, el último que subió)
     */
    public static function mark(CreativeBatch $b, CreativeBatchPiece $p, User $actor, mixed $stage, ?int $fileId = null): void
    {
        if (!self::ready() || !isset(self::STAGES[(string) $stage])) {
            return;
        }
        $stage = (string) self::choice($b, $p, $stage);
        $leader = EditorWork::who($actor)['role'] === EditorRules::LEADER;
        $ai = PieceStage::of($b, $p, $fileId);
        if ($ai?->ai_stage === 'bofu' && $ai->ai_stage_answer === 'yes' && $stage !== 'bofu') {
            if (!$leader || self::fixed($b, $p)) {
                $stage = 'bofu'; // el líder ya aceptó este archivo como BOFU: eso es
            } elseif ($p->funnel !== $stage) {
                $ai->forceFill(['ai_stage_answer' => null, 'ai_stage_by' => null, 'ai_stage_at' => null])->save(); // cambió de idea: se le pregunta otra vez
            }
        }
        if ($p->funnel === $stage && !($leader && $p->bofu_state === 'pending' && !self::fromAi($p))) {
            self::raise($b, $p, $ai, $leader);

            return;
        }
        $bofu = $stage === 'bofu';
        $asked = $p->bofu_state === 'pending'; // el líder ya tiene el aviso de esta pieza
        $p->forceFill(['funnel' => $stage, 'bofu_state' => $bofu ? ($leader ? 'accepted' : 'pending') : null,
            'bofu_by' => $bofu && $leader ? $actor->id : null, 'bofu_at' => $bofu && $leader ? now() : null, 'bofu_reason' => null] + self::check(null))->save();
        if ($bofu && $leader && $ai?->ai_stage === 'bofu') {
            PieceStage::answer($ai, 'yes', $actor);
        }
        if ($bofu && !$leader && !$asked) {
            self::askLeaders(self::code($p) . ' es BOFU: ' . EditorWork::name($actor) . ' pregunta si la aceptas. Toca para contestar.');
        }
        self::raise($b, $p, $ai, $leader, $asked);
    }

    /** La IA terminó de mirar un archivo: si es el que tiene hoy la pieza, se comprueba lo que dijo quien la hace. */
    public static function seen(CreativePieceCheck $check): void
    {
        if (!PieceStage::ready()) {
            return;
        }
        try {
            DB::transaction(function () use ($check) {
                $b = CreativeBatch::lockForUpdate()->find(CreativeBatchPiece::whereKey($check->creative_batch_piece_id)->value('creative_batch_id'));
                $p = $b?->pieces()->find($check->creative_batch_piece_id);
                $now = $p !== null && in_array($b->status, self::OPEN, true) ? PieceStage::of($b, $p) : null;
                if ($now !== null && (int) $now->id === (int) $check->id) {
                    self::raise($b, $p, $now, self::byLeader($b->editor_id));
                }
            });
        } catch (\Throwable $e) {
            report($e); // los avisos del archivo ya quedaron guardados
        }
    }

    /** Subió otro archivo: lo que la IA vio en el de antes, y lo que se contestó, ya no vale. Una BOFU aceptada sigue aceptada. */
    public static function replaced(CreativeBatchPiece $piece): void
    {
        if (PieceStage::ready() && self::fromAi($piece)) {
            $piece->forceFill(($piece->bofu_state === 'accepted' ? [] : self::NOTHING) + self::check(null))->save();
        }
    }

    private const NOTHING = ['bofu_state' => null, 'bofu_by' => null, 'bofu_at' => null, 'bofu_reason' => null];

    /** El archivo del que salió la alarma (si la columna ya existe). */
    private static function check(?int $id): array
    {
        return PieceStage::ready() ? ['bofu_check_id' => $id] : [];
    }

    /**
     * Compara lo que dijo quien la hace con lo que vio la IA. Si ella ve una BOFU y no lo dijo, sale la alarma; si el líder ya contestó por ese
     * archivo, vale lo que dijo. A lo que hace el líder no se le avisa a nadie: se le pregunta a él mismo al entregar.
     */
    private static function raise(CreativeBatch $b, CreativeBatchPiece $p, ?CreativePieceCheck $ai, bool $own, bool $asked = false): void
    {
        if (!PieceStage::ready()) {
            return;
        }
        $said = self::fixed($b, $p) ? 'tofu' : $p->funnel;
        if ($ai?->ai_stage !== 'bofu') {
            if (self::fromAi($p) && $p->bofu_state !== 'accepted') {
                $p->forceFill(self::NOTHING + self::check(null))->save();
            }

            return;
        }
        if ($said === null || $said === 'bofu' || ((int) $p->bofu_check_id === (int) $ai->id && $p->bofu_state !== null)) {
            return; // todavía no lo dijo, ya lo dijo, o ya salió
        }
        PieceStage::inherit($ai);
        $state = ['yes' => 'accepted', 'no' => 'rejected', 'wrong' => 'wrong'][$ai->ai_stage_answer] ?? 'pending';
        $p->forceFill(($state === 'accepted' ? ['funnel' => 'bofu'] : []) + ['bofu_state' => $state, 'bofu_by' => $state === 'pending' ? null : $ai->ai_stage_by, 'bofu_at' => $state === 'pending' ? null : $ai->ai_stage_at,
            'bofu_reason' => null] + self::check($ai->id))->save();
        self::remember($ai, $said);
        if ($state === 'pending' && !$own && !$asked) {
            $who = $b->editor_id ? User::find($b->editor_id) : null;
            self::askLeaders(self::code($p) . ' parece BOFU: ' . ($who ? EditorWork::name($who) : 'el editor') . ' dijo ' . self::STAGES[$said][0] . ', pero la IA vio otra cosa. Toca para contestar.');
        }
    }

    /** Lo que había dicho quien la hace, para volver a eso si el líder cambia su respuesta. */
    private static function remember(CreativePieceCheck $ai, string $said): void
    {
        $ai->forceFill(['ai_stage_data' => ['said' => $said] + (array) $ai->ai_stage_data])->save();
    }

    private static function askLeaders(string $message): void
    {
        DB::afterCommit(fn () => self::tell(User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', EditorRules::LEADER))->get(), 'bofu_ask', $message, '/editor/equipo'));
    }

    /** Lo que falta para entregar un archivo que la IA ve BOFU; null si nada. */
    public static function problem(CreativeBatch $b, CreativeBatchPiece $p, User $actor, mixed $given, ?int $fileId): ?string
    {
        $ai = $fileId ? PieceStage::of($b, $p, $fileId) : null;
        $said = self::choice($b, $p, $given);
        if ($ai?->ai_stage !== 'bofu' || $said === null || $said === 'bofu') {
            return null;
        }
        $leader = EditorWork::who($actor)['role'] === EditorRules::LEADER;
        if ($ai->ai_stage_answer === 'no') {
            return $leader ? 'dijiste que la ibas a cambiar. Sube el archivo cambiado, o cambia tu respuesta.' : 'tu líder prefiere que no sea BOFU. Cambia el video y súbelo otra vez.';
        }

        // Lo que ya se había entregado no se pregunta otra vez
        return $leader && $ai->ai_stage_answer === null && $fileId !== (int) $p->file_id ? 'parece un contenido BOFU. Di si estás seguro. Si no ves dónde, recarga la página.' : null;
    }

    /**
     * El líder contesta: la acepta, o que la cambie, con su porqué. Si la vio la IA, también puede decir que se equivocó. Puede cambiar su
     * respuesta mientras no esté aprobada.
     */
    public static function answer(CreativeBatchPiece $piece, User $actor, bool $accept, ?string $reason, bool $wrong = false): CreativeBatchPiece
    {
        abort_unless(self::ready(), 404);
        if (EditorWork::who($actor)['role'] !== EditorRules::LEADER) {
            throw new HttpResponseException(response()->json(['status' => false, 'message' => 'Aceptar una BOFU lo hace el editor líder.'], 403));
        }
        $reason = trim((string) $reason);
        // En lo suyo no hace falta que se cuente por qué
        $own = (int) CreativeBatch::whereKey($piece->creative_batch_id)->value('editor_id') === (int) $actor->id;
        if (!$accept && !$wrong && !$own && mb_strlen($reason) < self::REASON_MIN) {
            throw ValidationException::withMessages(['reason' => 'Cuenta por qué no (' . self::REASON_MIN . ' letras o más): lo lee quien la hace.']);
        }

        return DB::transaction(function () use ($piece, $actor, $accept, $reason, $wrong, $own) {
            $b = CreativeBatch::lockForUpdate()->findOrFail($piece->creative_batch_id);
            $p = $b->pieces()->findOrFail($piece->id);
            $ai = PieceStage::of($b, $p);
            $ai = $ai?->ai_stage === 'bofu' ? $ai : null;
            // La alarma de la IA vale para su archivo. En lo suyo, el líder puede contestar antes de que se guarde lo que marcó
            $byAi = $ai !== null && ($p->bofu_state === null ? $own : (int) $p->bofu_check_id === (int) $ai->id);
            if (($p->bofu_state === null && !$byAi) || (self::fromAi($p) && !$byAi) || ($wrong && !$byAi) || !in_array($b->status, self::OPEN, true)) {
                throw ValidationException::withMessages(['piece' => self::code($p) . ' ya no espera tu respuesta: cambió mientras la mirabas.']);
            }
            $was = $p->bofu_state;
            $state = $wrong ? 'wrong' : ($accept ? 'accepted' : 'rejected');
            if ($ai !== null && ($byAi || $accept)) {
                PieceStage::answer($ai, $wrong ? 'wrong' : ($accept ? 'yes' : 'no'), $actor);
            }
            // Con un «no» a la que marcó el editor, la pieza se queda sin nada elegido: elige otra vez. Si la vio la IA, lo que cambia es el video
            $p->forceFill(['funnel' => $accept ? 'bofu' : ($byAi ? ($ai->ai_stage_data['said'] ?? $p->funnel) : null), 'bofu_state' => $state, 'bofu_by' => $actor->id, 'bofu_at' => now(),
                'bofu_reason' => $state === 'rejected' ? (mb_substr($reason, 0, self::REASON_MAX) ?: null) : null] + ($byAi ? self::check($ai->id) : []))->save();
            // Lo que está en revisión se le dice al devolverlo; aquí, solo mientras lo está haciendo
            $editor = $was !== $state && !$wrong && $b->status !== 'review' ? User::whereNull('deactivated_at')->find($b->editor_id) : null;
            if ($editor !== null && (int) $editor->id !== (int) $actor->id) {
                $why = $p->bofu_reason ? rtrim($p->bofu_reason, ' .') . '.' : '';
                $message = self::code($p) . ($byAi ? ($accept ? ' se ve como BOFU, y tu líder la acepta así. Sigue.' : " se ve como BOFU, y tu líder prefiere que no. {$why} Toca para cambiar el video.") : ($accept ? ': tu líder aceptó que sea BOFU. Sigue así.' : ": tu líder prefiere que no sea BOFU. {$why} Toca para elegir otra."));
                DB::afterCommit(fn () => self::tell([$editor], $accept ? 'bofu_yes' : 'bofu_no', $message, '/editor'));
            }

            return $p;
        });
    }

    /**
     * Las BOFU que esperan al líder, la más vieja primero. Las suyas no: esas se le preguntan al entregar.
     *
     * @return list<array{piece_id: int, batch_id: int, code: string, batch: ?string, product: ?string, angle: ?string, editor: ?string, said: ?string, ai: ?array, file: ?array}> said: lo que dijo
     *     quien la hace, si la que vio la BOFU fue la IA; ai: lo que vio ella; file: el video, para mirarlo
     */
    public static function waiting(): array
    {
        if (!self::ready()) {
            return [];
        }
        $batches = ProductModes::withoutHeld(CreativeBatch::query())->whereIn('status', self::OPEN)->whereHas('pieces', fn ($q) => $q->where('bofu_state', 'pending'))
            ->with(['product:id,title,showable_name', 'editor:id,names,surnames', 'pieces' => fn ($q) => $q->where('bofu_state', 'pending')])->get();

        $leaders = User::whereIn('id', $batches->pluck('editor_id')->filter())->whereHas('role', fn ($q) => $q->where('description', EditorRules::LEADER))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $rows = $batches->flatMap(fn (CreativeBatch $b) => $b->pieces->reject(fn (CreativeBatchPiece $p) => self::fromAi($p) && in_array((int) $b->editor_id, $leaders, true))
            ->map(fn (CreativeBatchPiece $p) => ['p' => $p, 'b' => $b, 'ai' => PieceStage::of($b, $p)]))->sortBy(fn (array $r) => $r['p']->id)->values();
        $files = StoredFile::payloads($rows->map(fn (array $r) => $r['ai']?->stored_file_id)->filter()->all());

        return $rows->map(fn (array $r) => ['piece_id' => $r['p']->id, 'batch_id' => $r['b']->id, 'code' => self::code($r['p']), 'batch' => $r['b']->code(),
            'product' => $r['b']->product?->showable_name ?: $r['b']->product?->title, 'angle' => $r['b']->angle_code, 'editor' => $r['b']->editor ? EditorWork::name($r['b']->editor) : null,
            'said' => self::fromAi($r['p']) ? ($r['ai']?->ai_stage_data['said'] ?? $r['p']->funnel) : null, 'ai' => PieceStage::show($r['ai']), 'file' => $files[$r['ai']?->stored_file_id] ?? null])->all();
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
                throw ValidationException::withMessages(['bofu' => $p->bofu_state === 'pending' ? $code . (self::fromAi($p) ? ' parece' : ' es') . " BOFU: di si la aceptas. Si no te aparece, recarga la página."
                    : "{$code}: dijiste que no la aceptas como BOFU. Devuélvela, o cambia esa respuesta."]);
            }
            if ($approve && self::fromAi($p)) {
                $p->forceFill(self::NOTHING + self::check(null))->save(); // la aprobó el dueño: vale lo que dijo quien la hizo
            } elseif ($approve) {
                $p->forceFill(['funnel' => 'bofu', 'bofu_state' => 'accepted', 'bofu_by' => $actor->id, 'bofu_at' => now(), 'bofu_reason' => null])->save();
            } elseif ($p->bofu_state === 'rejected') {
                // Lo había dicho él mismo: no cuenta en contra
                $rows[] = ['piece_id' => (int) $p->id, 'code' => $code, 'kind' => ($kinds[$p->id] ?? null) === 'imagen' ? 'image' : 'video', 'point' => PieceCatalog::STAGE, 'ask' => self::fromAi($p) ? PieceCatalog::STAGE_FILE : PieceCatalog::STAGE,
                    'label' => 'No como BOFU', 'text' => self::fromAi($p) ? 'Se ve como BOFU, y tu líder prefiere que no' : 'Tu líder prefiere que no sea BOFU', 'short' => 'que no sea BOFU',
                    'help' => self::fromAi($p) ? PieceCatalog::STAGE_FILE_HELP : PieceCatalog::STAGE_HELP,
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

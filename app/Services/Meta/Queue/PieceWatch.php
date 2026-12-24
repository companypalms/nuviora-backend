<?php

namespace App\Services\Meta\Queue;

use App\Jobs\MeasurePieceFile;
use App\Jobs\ReviewPieceFile;
use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Models\Setting;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Meta\Decisions\DecisionSettings;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Los avisos que salen solos de cada archivo (dueño, 22/12/2026, pasos 17 a 20 de PLAN-CALIDAD-DE-CREATIVOS): cuándo se mide o se mira, a
 * quién le sale cada aviso, qué contesta el editor y cuánto acierta cada uno.
 *
 * Cada aviso empieza EN PRUEBA: solo lo ven el líder y el dueño, aparte, y no frena nada. Con los primeros 30 videos juzgados («Acertó» o «Se
 * equivocó»), el dueño decide cuáles le salen al editor. Nada se enciende ni se apaga solo.
 */
final class PieceWatch
{
    public const CONNECTION = 'creatives';

    public const AI_QUEUE = 'creatives-ai';

    /** Dónde guarda el dueño qué hace cada aviso: {codigo: {show: off|leader|all, red: bool}}. */
    public const KEY = 'meta.piece_alerts';

    /** Los videos que se juzgan antes de mostrarle un aviso al editor. */
    public const TRIAL = 30;

    /** Desde cuándo le sale al líder la tarjeta «Enséñale a la IA» (dueño, 24/12/2026: «que él también pueda entrenar a la IA, ¿ok? para el lunes»). */
    public const TEACH_FROM = '2026-12-28 00:00:00';

    /** Con estos casos se puede decir cuánto acierta. */
    public const CASES = 20;

    private const GOOD = 90;

    private const BAD = 70;

    private const AMBER_MAX = 2;

    public const CAUSES = ['ai_wrong' => 'El aviso se equivocó', 'on_purpose' => 'Es a propósito'];

    public static function ready(): bool
    {
        return PieceChecks::ready() && SchemaMemo::has('creative_piece_alerts', 'code');
    }

    public static function measures(): bool
    {
        return self::ready() && (new DecisionSettings())->get()['piece_measure'] && PieceMeasurer::installed();
    }

    /** Por qué no se puede encender algo todavía (null: se puede). */
    public static function switchProblem(array $input): ?string
    {
        if (($input['piece_measure'] ?? false) && !PieceMeasurer::installed()) {
            return 'Todavía no se puede encender: faltan los programas que miden los videos en el servidor.';
        }
        if ((($input['piece_ai'] ?? false) || ($input['piece_ai_editor'] ?? false) || ($input['piece_ai_stage'] ?? false) || ($input['piece_ai_purpose'] ?? false)) && $problem = PieceReviewer::problem()) {
            return $problem;
        }

        return null;
    }

    /** Terminó de subir un archivo: se mide y se mira aparte. Nadie espera por esto. */
    public static function start(CreativePieceCheck $check): void
    {
        $measure = $check->kind === 'video' && self::measures();
        $ai = self::ready() && in_array($check->kind, ['video', 'image'], true) && PieceReviewer::on();
        if (!$measure && !$ai) {
            return;
        }
        $check->forceFill(($measure ? ['measure_status' => 'pending'] : []) + ($ai ? ['ai_status' => 'pending'] : []))->save();
        // Primero se mide: la IA usa la misma copia de lo que ya se sabe del video
        $measure ? MeasurePieceFile::dispatch($check->id)->onConnection(self::CONNECTION) : self::review($check);
    }

    public static function review(CreativePieceCheck $check): void
    {
        if ($check->ai_status === 'pending') {
            ReviewPieceFile::dispatch($check->id)->onConnection(self::CONNECTION)->onQueue(self::AI_QUEUE);
        }
    }

    /** @return array<string, array{show: string, red: bool}> qué hace cada aviso */
    public static function settings(): array
    {
        $saved = (array) Setting::get(self::KEY, []);

        return array_map(function (string $code) use ($saved) {
            $s = (array) ($saved[$code] ?? []);

            return ['show' => in_array($s['show'] ?? null, ['off', 'leader', 'all'], true) ? $s['show'] : 'leader', 'red' => (bool) ($s['red'] ?? false)];
        }, array_combine(array_keys(PieceAlertCatalog::ALL), array_keys(PieceAlertCatalog::ALL)));
    }

    /** A quién le sale de verdad: lo de la IA le llega al editor solo con «La IA le avisa al editor» encendido. */
    private static function show(string $code, array $settings, array $switches): string
    {
        $show = $settings[$code]['show'];

        return $show === 'all' && PieceAlertCatalog::ALL[$code]['by'] !== 'measured' && !$switches['piece_ai_editor'] ? 'leader' : $show;
    }

    /**
     * Guarda lo que se encontró en un archivo, y da por corregido lo que ya no sale.
     *
     * @param list<array{code: string, spans?: list<array{from: float, to: float}>, data?: array, evidence?: ?string}> $found
     * @param string $origin measured, ai, purpose o compare: lo que ya no sale se da por corregido solo dentro de lo suyo
     */
    public static function record(CreativePieceCheck $check, array $found, string $origin): void
    {
        $switches = (new DecisionSettings())->get();
        $settings = self::settings();
        $check = $check->fresh();
        $late = $check->delivered_at !== null;
        $now = CreativePieceAlert::where('check_id', $check->id)->where('shown_to', 'all')->get();
        [$count, $amber] = [$now->count(), $now->where('level', 'amber')->count()];
        $order = array_flip(array_keys(PieceAlertCatalog::ALL));
        $level = fn (string $code) => PieceAlertCatalog::ALL[$code]['level'] === 'grave' ? 'grave' : ($settings[$code]['red'] ? 'red' : 'amber');
        $rank = ['grave' => 0, 'red' => 1, 'amber' => 2];
        $found = array_values(array_filter($found, fn (array $f) => isset(PieceAlertCatalog::ALL[$f['code']])));
        usort($found, fn (array $a, array $b) => [$rank[$level($a['code'])], $order[$a['code']]] <=> [$rank[$level($b['code'])], $order[$b['code']]]);
        $graves = false;
        $winner = array_intersect(array_column($found, 'code'), PieceWinner::RULES) !== [] ? PieceWinner::of($check) : null;
        foreach ($found as $f) {
            $show = self::show($f['code'], $settings, $switches);
            if ($show === 'off') {
                continue;
            }
            // Lo que el ganador también tiene no sale, ni le quita el lugar a otro aviso
            $f += ['spans' => [], 'data' => []];
            $left = $winner && in_array($f['code'], PieceWinner::RULES, true) ? PieceWinner::judge($f, $winner) : $f;
            $f = $left ?? ['data' => $f['data'] + ['was' => $show, 'of' => $winner['of']]] + $f;
            $l = $level($f['code']);
            $to = $left === null ? PieceWinner::SHOWN : $show;
            if ($to === 'all') {
                $fits = $l === 'grave' || ($count < (int) $switches['piece_alerts_max'] && ($l === 'red' || $amber < self::AMBER_MAX));
                $to = $fits ? 'all' : 'extra';
                $count += $fits ? 1 : 0;
                $amber += $fits && $l === 'amber' ? 1 : 0;
            }
            CreativePieceAlert::create(['check_id' => $check->id, 'code' => $f['code'], 'point' => PieceAlertCatalog::point($f['code'], (string) $check->kind), 'origin' => $origin, 'level' => $l,
                'spans' => $f['spans'] ?? [], 'data' => $f['data'] ?? [], 'evidence' => isset($f['evidence']) ? mb_substr((string) $f['evidence'], 0, 500) : null, 'shown_to' => $to, 'late' => $late]);
            $graves = $graves || ($l === 'grave' && in_array($to, ['all', 'extra'], true));
        }
        self::fixed($check, array_column($found, 'code'), $origin);
        PieceWinner::start($check); // si todavía no se midió el ganador, se mide ahora
        if ($late && $graves) {
            self::backToOwner($check);
        }
    }

    /** Lo que el editor había visto en el archivo de antes y en este ya no sale: lo corrigió a tiempo. No le cuenta en contra a nadie. */
    private static function fixed(CreativePieceCheck $check, array $codes, string $origin): void
    {
        $before = CreativePieceCheck::where('creative_batch_piece_id', $check->creative_batch_piece_id)->where('id', '!=', $check->id)->where('stored_file_id', '<', (int) $check->stored_file_id)->pluck('id');
        CreativePieceAlert::whereIn('check_id', $before)->where('origin', $origin)->where('shown_to', 'all')->whereNotNull('seen_at')->whereNull('editor_answer')
            ->whereNotIn('code', $codes)->update(['editor_answer' => 'fixed', 'answered_at' => now()]);
    }

    /** Llegó algo grave cuando el batch ya estaba en la banca: el dueño lo vuelve a tener en su lista, aunque ya lo hubiera aprobado. */
    private static function backToOwner(CreativePieceCheck $check): void
    {
        $b = CreativeBatch::whereHas('pieces', fn ($q) => $q->whereKey($check->creative_batch_piece_id))->first();
        if ($b !== null && $b->status === 'bank' && OwnerReview::enabled() && in_array($b->owner_review, ['approved', null], true)) {
            $b->forceFill(['owner_review' => 'pending', 'owner_review_at' => now()])->save();
        }
    }

    /**
     * Lo que ve el editor de su archivo mientras lo prepara. Mirarlo deja anotado que vio esos avisos.
     *
     * @return array{status: string, waiting: bool, shots: list<array>, seconds: ?float, ok: list<string>, alerts: list<array>, stage: ?array, groups: list<array>, same: ?array}
     */
    public static function forEditor(?CreativePieceCheck $check): array
    {
        $off = ['status' => 'off', 'waiting' => false, 'shots' => [], 'seconds' => null, 'ok' => [], 'alerts' => [], 'stage' => null, 'groups' => [], 'same' => null];
        if ($check === null || !self::ready()) {
            return $off;
        }
        // Al líder, en lo suyo, se le dice si la IA lo ve BOFU: con eso se le pregunta si está seguro (PieceFunnel)
        $looking = self::forStage($check);
        $stage = PieceStage::ready() && $check->ai_stage !== null && PieceFunnel::byLeader($check->editor_id) ? PieceStage::show($check) : null;
        $visible = self::visible();
        if ($visible === []) {
            return ['status' => $looking ? 'pending' : 'off', 'waiting' => $looking && self::soon($check), 'stage' => $stage] + $off;
        }
        $rows = self::toEditor($check);
        CreativePieceAlert::whereIn('id', $rows->pluck('id'))->whereNull('seen_at')->update(['seen_at' => now()]);
        $m = $check->measure_status === 'done' ? (array) $check->measures : [];
        $clean = fn (string $point, array $codes) => $m !== [] && !isset($m['skip']) && array_diff($codes, $visible) === [] && $rows->where('point', $point)->isEmpty();

        $quiet = CreativePieceAlert::where('check_id', $check->id)->where('shown_to', PieceWinner::SHOWN)->orderBy('id')->get()->filter(fn (CreativePieceAlert $a) => ($a->data['was'] ?? null) === 'all');
        // Mientras se mide el ganador, un aviso se puede ir solo
        $measuring = $rows->whereNull('editor_answer')->whereIn('code', PieceWinner::RULES)->isNotEmpty() && PieceWinner::measuring($check);

        return ['stage' => $stage, 'groups' => self::groups($check, $rows, $visible), 'same' => PieceWinner::same($quiet), 'status' => $looking || $measuring || self::pending($check, $visible) ? 'pending' : ($check->measure_status === 'failed' || $check->measure_status === 'skipped' ? $check->measure_status : 'done'),
            'waiting' => ($looking && self::soon($check)) || self::waiting($check, $visible), 'shots' => in_array('toma_larga', $visible, true) && isset($m['cuts']) ? PieceMeasures::shots($m) : [], 'seconds' => $m['seconds'] ?? null,
            // Lo que se midió y está bien se marca solo
            'ok' => array_values(array_filter([$clean('ritmo', ['toma_larga']) ? 'ritmo' : null, $clean('voz', ['hueco_voz', 'sin_voz']) && ($m['audio']['vad'] ?? false) ? 'voz' : null])),
            'alerts' => $rows->map(fn (CreativePieceAlert $a) => self::line($a))->values()->all()];
    }

    /**
     * Los dos grupos, y si están bien: se miraron y no salió nada. Lo que no se pudo mirar no se da por bueno.
     *
     * @param Collection<int, CreativePieceAlert> $rows todo lo que salió de ese archivo
     * @param ?list<string> $visible solo estos avisos; null: todos
     * @return list<array{key: string, name: string, ok: bool}>
     */
    private static function groups(CreativePieceCheck $check, Collection $rows, ?array $visible = null): array
    {
        $done = ['measured' => $check->measure_status === 'done', 'ai' => $check->ai_status === 'done', PiecePurpose::ORIGIN => $check->ai_purpose_status === 'done' && $check->ai_purpose !== 'unknown', PiecePurpose::COMPARE => $check->ai_purpose_status === 'done'];
        // Una imagen no se mide, y lo que nunca se pidió no se espera
        $asked = ['measured' => $check->measure_status !== null, 'ai' => $check->ai_status !== null, PiecePurpose::ORIGIN => $check->ai_purpose_status !== null, PiecePurpose::COMPARE => $check->ai_purpose_status !== null];
        $out = [];
        foreach (PieceAlertCatalog::GROUPS as $key => $name) {
            $codes = array_filter($visible ?? array_keys(PieceAlertCatalog::ALL), fn (string $c) => PieceAlertCatalog::group($c) === $key);
            $by = array_filter(array_unique(array_map(fn (string $c) => PieceAlertCatalog::ALL[$c]['by'], $codes)), fn (string $b) => $asked[$b]);
            // Sin la IA que compara, no se puede decir que la referencia y el objetivo están bien
            $enough = $visible !== null ? $by !== [] : ($key === 'edicion' ? $by !== [] : in_array(PiecePurpose::ORIGIN, $by, true));
            $out[] = ['key' => $key, 'name' => $name, 'ok' => $enough && array_filter($by, fn (string $b) => !$done[$b]) === []
                && $rows->filter(fn (CreativePieceAlert $a) => $a->code !== null && $a->shown_to !== PieceWinner::SHOWN && PieceAlertCatalog::group($a->code) === $key)->isEmpty()];
        }

        return $out;
    }

    /** @return Collection<int, CreativePieceAlert> */
    private static function toEditor(CreativePieceCheck $check): Collection
    {
        return CreativePieceAlert::where('check_id', $check->id)->where('shown_to', 'all')->orderByRaw("case level when 'grave' then 0 when 'red' then 1 else 2 end")->orderBy('id')->get();
    }

    /** @return list<string> los avisos que hoy le salen al editor */
    private static function visible(): array
    {
        [$settings, $switches] = [self::settings(), (new DecisionSettings())->get()];

        $on = ['measured' => $switches['piece_measure'], 'ai' => $switches['piece_ai'], PiecePurpose::ORIGIN => $purpose = $switches['piece_ai'] && $switches['piece_ai_purpose'], PiecePurpose::COMPARE => $purpose];

        return array_values(array_filter(array_keys($settings), fn (string $code) => self::show($code, $settings, $switches) === 'all' && $on[PieceAlertCatalog::ALL[$code]['by']]));
    }

    /** ¿Falta algo que el editor va a ver? Lo que está en prueba no lo hace esperar. */
    private static function pending(CreativePieceCheck $check, array $visible): bool
    {
        $by = array_unique(array_map(fn (string $c) => PieceAlertCatalog::ALL[$c]['by'], $visible));

        return ($check->measure_status === 'pending' && in_array('measured', $by, true)) || ($check->ai_status === 'pending' && in_array('ai', $by, true))
            || ($check->ai_purpose_status === 'pending' && array_intersect([PiecePurpose::ORIGIN, PiecePurpose::COMPARE], $by) !== []);
    }

    private static function waiting(CreativePieceCheck $check, array $visible): bool
    {
        return self::pending($check, $visible) && self::soon($check);
    }

    /** ¿Es de un líder y todavía se mira si es BOFU? Lo suyo va directo a la banca: se le pregunta antes de entregar. */
    private static function forStage(CreativePieceCheck $check): bool
    {
        return $check->ai_status === 'pending' && PieceStage::on() && PieceFunnel::byLeader($check->editor_id);
    }

    /** Se espera solo un rato: después se entrega igual. */
    private static function soon(CreativePieceCheck $check): bool
    {
        $at = StoredFile::whereKey($check->stored_file_id)->value('updated_at') ?? $check->created_at;

        return now()->diffInMinutes($at, true) < (float) (new DecisionSettings())->get()['piece_wait_min'];
    }

    /** Lo que falta para poder entregar ese archivo; null si nada. */
    public static function problem(?CreativePieceCheck $check): ?string
    {
        if ($check === null || !self::ready() || $check->measure_status === null && $check->ai_status === null && $check->ai_purpose_status === null) {
            return null;
        }
        if (self::forStage($check) && self::soon($check)) {
            return 'todavía se está revisando. Dale un momento: lo que llevas sigue ahí.';
        }
        $visible = self::visible();
        // Con todo apagado el editor no ve ningún aviso: tampoco se le pide contestar los de antes
        if ($visible === []) {
            return null;
        }
        if (self::waiting($check, $visible)) {
            return 'todavía se está revisando. Dale un momento: lo que llevas sigue ahí.';
        }
        $n = self::toEditor($check)->whereNull('editor_answer')->count();

        return $n > 0 ? ($n === 1 ? 'contesta el aviso' : "contesta los {$n} avisos") . ': sube el archivo corregido, o di por qué lo dejas así. Si no lo ves, recarga la página.' : null;
    }

    /**
     * Los borradores de quien mira, cada uno con lo suyo.
     *
     * @param Collection<int, CreativePieceCheck> $checks
     * @return array<int, array> por id del borrador
     */
    public static function of(Collection $checks): array
    {
        $checks = $checks->filter(fn (CreativePieceCheck $c) => $c->measure_status !== null || $c->ai_status !== null || $c->ai_purpose_status !== null);

        return $checks->isEmpty() ? [] : $checks->mapWithKeys(fn (CreativePieceCheck $c) => [$c->id => self::forEditor($c)])->all();
    }

    /** Lo que trae un aviso que salió solo, para quien revisa. */
    public static function extra(CreativePieceAlert $a): array
    {
        return $a->code === null ? [] : ['code' => $a->code, 'group' => PieceAlertCatalog::group((string) $a->code), 'text' => PieceAlertCatalog::text((string) $a->code, (array) $a->data), 'spans' => $a->spans ?? [], 'level' => $a->level,
            'evidence' => $a->evidence, 'answer' => $a->editor_answer, 'cause' => self::CAUSES[$a->editor_cause ?? ''] ?? null, 'late' => (bool) $a->late, 'extra' => $a->shown_to === 'extra',
            'unchecked' => (bool) ($a->data['unchecked'] ?? false)];
    }

    /** Se entregó: lo grave que se vio en un archivo de antes y en este no se pudo comprobar, lo ve quien revisa. */
    public static function delivered(CreativePieceCheck $check): void
    {
        if (!self::ready()) {
            return;
        }
        $before = CreativePieceCheck::where('creative_batch_piece_id', $check->creative_batch_piece_id)->where('version', $check->version)->where('id', '!=', $check->id)->pluck('id');
        foreach (['measured' => 'measure_status', 'ai' => 'ai_status', PiecePurpose::ORIGIN => 'ai_purpose_status', PiecePurpose::COMPARE => 'ai_purpose_status'] as $origin => $status) {
            if ($before->isEmpty() || $check->{$status} === 'done') {
                continue;
            }
            $open = CreativePieceAlert::whereIn('check_id', $before)->where(['origin' => $origin, 'shown_to' => 'all', 'level' => 'grave'])->whereNotNull('seen_at')->whereNull('editor_answer')->latest('id')->get()->unique('code');
            foreach ($open as $a) {
                $a->replicate(['seen_at'])->fill(['check_id' => $check->id, 'shown_to' => 'extra', 'data' => ['unchecked' => true] + (array) $a->data])->save();
            }
        }
    }

    /** Los avisos que le llegaron tarde al líder, de lo suyo que está en la banca. @return list<array> */
    public static function lateOf(User $leader): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = CreativePieceAlert::where(['late' => true, 'shown_to' => 'all'])->whereNull('editor_answer')->whereNull('verdict')->orderBy('id')->get();
        $checks = $rows->isEmpty() ? collect() : CreativePieceCheck::whereIn('id', $rows->pluck('check_id'))->where('editor_id', $leader->id)->get()->keyBy('id');
        $pieces = $checks->isEmpty() ? collect() : CreativeBatchPiece::whereIn('id', $checks->pluck('creative_batch_piece_id'))->whereHas('batch', fn ($q) => $q->where('status', 'bank'))->get()->keyBy('id');

        // Solo del archivo que está hoy en la pieza
        return $rows->filter(fn (CreativePieceAlert $a) => isset($checks[$a->check_id]) && (int) $pieces->get($checks[$a->check_id]->creative_batch_piece_id)?->file_id === (int) $checks[$a->check_id]->stored_file_id)
            ->map(fn (CreativePieceAlert $a) => ['piece' => $pieces[$checks[$a->check_id]->creative_batch_piece_id]->code(), 'file' => StoredFile::find($checks[$a->check_id]->stored_file_id)?->payload()] + self::line($a))->values()->all();
    }

    /** Un aviso, como lo lee quien hizo el archivo. */
    private static function line(CreativePieceAlert $a): array
    {
        return ['id' => $a->id, 'code' => $a->code, 'group' => PieceAlertCatalog::group((string) $a->code), 'point' => $a->point, 'level' => $a->level, 'text' => PieceAlertCatalog::text((string) $a->code, (array) $a->data),
            'do' => PieceAlertCatalog::ALL[$a->code]['do'], 'spans' => $a->spans ?? [], 'origin' => $a->origin, 'answer' => $a->editor_answer, 'cause' => $a->editor_cause, 'reason' => $a->editor_reason];
    }

    /** Lo que corrigió a tiempo en esas piezas: cuenta en «Cuida esto», nunca como una falla. @return Collection<int, object> */
    public static function fixedBy(int $editorId, array $pieceIds): Collection
    {
        if (!self::ready()) {
            return collect();
        }
        $checks = CreativePieceCheck::where('editor_id', $editorId)->whereIn('creative_batch_piece_id', $pieceIds)->pluck('creative_batch_piece_id', 'id');

        return CreativePieceAlert::whereIn('check_id', $checks->keys())->where('editor_answer', 'fixed')->get(['id', 'point', 'check_id'])->toBase()
            ->map(fn (CreativePieceAlert $a) => (object) ['id' => 0, 'point' => $a->point, 'creative_batch_piece_id' => $checks[$a->check_id], 'delivery_id' => null]);
    }

    /** ¿Es el mismo archivo que le devolvieron, subido otra vez? */
    public static function sameAsReturned(?CreativePieceCheck $check, ?int $returnedFileId): bool
    {
        return $check?->file_hash !== null && $returnedFileId !== null && self::ready()
            && CreativePieceCheck::where('stored_file_id', $returnedFileId)->value('file_hash') === $check->file_hash;
    }

    /**
     * El editor contesta un aviso: «Dejarlo así», con su porqué. También después de entregar, si llegó tarde; y el líder, en lo suyo que ya
     * está en la banca, puede decir «Hay que corregirlo» (se lo pide al dueño).
     *
     * @param array{answer: string, cause?: ?string, reason?: ?string} $data answer: kept, asked, o vacío para volver a pensarlo
     */
    public static function answer(CreativePieceAlert $a, User $actor, array $data): CreativePieceCheck
    {
        $check = CreativePieceCheck::findOrFail($a->check_id);
        abort_unless($a->shown_to === 'all' && (int) $check->editor_id === (int) $actor->id, 403, 'Este aviso es de otra persona.');
        if ($a->verdict !== null) {
            throw ValidationException::withMessages(['answer' => 'Quien revisa ya lo decidió.']);
        }
        $answer = $data['answer'] ?: null;
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($answer === 'asked' && !($check->delivered_at !== null && EditorWork::who($actor)['role'] === EditorRules::LEADER)) {
            throw ValidationException::withMessages(['answer' => 'Sube el archivo corregido.']);
        }
        if ($answer === 'kept') {
            if (!isset(self::CAUSES[$data['cause'] ?? ''])) {
                throw ValidationException::withMessages(['cause' => 'Elige por qué lo dejas así.']);
            }
            if (mb_strlen($reason) < PieceChecks::REASON_MIN) {
                throw ValidationException::withMessages(['reason' => 'Cuéntalo en una línea (' . PieceChecks::REASON_MIN . ' letras o más).']);
            }
        }
        $a->forceFill(['editor_answer' => $answer, 'editor_cause' => $answer === 'kept' ? $data['cause'] : null, 'editor_reason' => $answer === 'kept' ? mb_substr($reason, 0, PieceChecks::REASON_MAX) : null,
            'answered_at' => $answer ? now() : null, 'seen_at' => $a->seen_at ?? now()])->save();

        return $check;
    }

    /** ¿Dejó así un aviso de ese punto, a propósito y contando por qué? */
    public static function explained(CreativePieceCheck $check, string $point): bool
    {
        return self::ready() && CreativePieceAlert::where('check_id', $check->id)->where('point', $point)->where('editor_answer', 'kept')->where('editor_cause', 'on_purpose')->exists();
    }

    /** En prueba: «Acertó» o «Se equivocó». */
    public static function judge(CreativePieceAlert $a, User $actor, bool $hit): void
    {
        abort_unless($a->shown_to === 'leader', 404);
        $a->forceFill(['verdict' => $hit ? 'hit' : 'ai_wrong', 'verdict_by' => $actor->id, 'verdict_at' => now()])->save();
    }

    /** Los videos ya juzgados de cada clase. @return array{measured: int, ai: int, purpose: int, compare: int} */
    public static function judged(): array
    {
        $rows = CreativePieceAlert::where('shown_to', 'leader')->whereNotNull('verdict')->get(['check_id', 'origin']);

        $of = fn (string $origin) => $rows->where('origin', $origin)->unique('check_id')->count();

        return ['measured' => $of('measured'), 'ai' => $of('ai'), PiecePurpose::ORIGIN => PiecePurpose::judged(), PiecePurpose::COMPARE => $of(PiecePurpose::COMPARE)];
    }

    /**
     * La tarjeta «Enséñale a la IA» del líder: cuántos creativos tienen al menos una respuesta de quien revisa. Lo que falta por contestar ya va en cada entrega por revisar.
     *
     * @param array{id: int, role: ?string} $who (EditorWork::who)
     * @return array{done: int, of: int}|null null: no es el líder, todavía no empieza, la IA no está mirando si cumplen o ya se contestaron los 30
     */
    public static function teaching(array $who): ?array
    {
        if ($who['role'] !== EditorRules::LEADER || now()->lt(self::TEACH_FROM) || !PiecePurpose::ready() || !PiecePurpose::on()) {
            return null;
        }
        $done = CreativePieceCheck::whereNotNull('ai_purpose_answer')->orWhereIn('id', CreativePieceAlert::where('shown_to', 'leader')->whereNotNull('verdict')->select('check_id'))->count();

        return $done < self::TRIAL ? ['done' => $done, 'of' => self::TRIAL] : null;
    }

    /**
     * Lo que está en prueba de cada archivo entregado, para que quien revisa diga si acertó. Con los primeros 30 videos ya no se pregunta.
     *
     * Con sus dos grupos y lo que está igual que en el ganador, para que no se mande a corregir.
     *
     * @return callable(array): ?array{alerts: list<array>, groups: list<array>, same: ?array} de una pieza de una entrega; null: no se miró nada
     */
    public static function trialOf(CreativeBatch $b): callable
    {
        if (!self::ready()) {
            return fn () => null;
        }
        $checks = CreativePieceCheck::whereIn('creative_batch_piece_id', $b->pieces->pluck('id'))->whereNotNull('stored_file_id')->where(fn ($q) => $q->whereNotNull('measure_status')->orWhereNotNull('ai_status')->orWhereNotNull('ai_purpose_status'))
            ->get(['id', 'stored_file_id', 'kind', 'measure_status', 'ai_status', 'ai_purpose_status', 'ai_purpose'])->keyBy('stored_file_id');
        if ($checks->isEmpty()) {
            return fn () => null;
        }
        $all = CreativePieceAlert::whereIn('check_id', $checks->pluck('id'))->whereNotNull('code')->orderBy('id')->get()->groupBy('check_id');
        $done = self::judged();
        // «No cumple» se juzga arriba, con lo que se pidió
        $asks = fn (CreativePieceAlert $a) => $a->shown_to === 'leader' && $a->origin !== PiecePurpose::ORIGIN && ($a->verdict !== null || $done[$a->origin] < self::TRIAL);

        return function (array $p) use ($checks, $all, $asks) {
            $check = $checks[(int) ($p['file_id'] ?? 0)] ?? null;
            if ($check === null) {
                return null;
            }
            $rows = $all[$check->id] ?? collect();

            return ['alerts' => $rows->filter($asks)->map(fn (CreativePieceAlert $a) => ['id' => $a->id, 'group' => PieceAlertCatalog::group((string) $a->code), 'text' => PieceAlertCatalog::text((string) $a->code, (array) $a->data),
                'spans' => $a->spans ?? [], 'origin' => $a->origin, 'evidence' => $a->evidence, 'verdict' => $a->verdict])->values()->all(), 'groups' => self::groups($check, $rows), 'same' => PieceWinner::same($rows)];
        };
    }

    /**
     * Cada aviso con cuánto acierta, para el dueño.
     *
     * @return list<array{code: string, name: string, text: string, by: string, level: string, show: string, red: bool, hits: int, wrong: int, pct: ?float, advice: ?string}>
     */
    public static function stats(): array
    {
        $settings = self::settings();
        $rows = self::ready() ? CreativePieceAlert::whereNotNull('code')->where(fn ($q) => $q->whereNotNull('verdict')->orWhere('editor_answer', 'fixed'))->get(['code', 'verdict', 'editor_answer'])->groupBy('code') : collect();

        return array_map(function (string $code) use ($settings, $rows) {
            $r = $rows[$code] ?? collect();
            $wrong = $r->where('verdict', 'ai_wrong')->count();
            $hits = $r->filter(fn ($a) => in_array($a->verdict, ['hit', 'fix'], true) || ($a->verdict === null && $a->editor_answer === 'fixed'))->count();
            $pct = $hits + $wrong > 0 ? round($hits / ($hits + $wrong) * 100) : null;
            $enough = $hits + $wrong >= self::CASES;
            $def = PieceAlertCatalog::ALL[$code];

            return ['code' => $code, 'name' => PieceAlertCatalog::SHORT[$code], 'by' => $def['by'], 'level' => $def['level'], ...$settings[$code], 'hits' => $hits, 'wrong' => $wrong, 'pct' => $pct,
                'heard' => in_array($code, PieceAlertCatalog::HEARD, true),
                'advice' => match (true) {
                    $enough && $pct < self::BAD && $settings[$code]['show'] !== 'off' => 'off', // conviene apagarlo
                    $enough && $pct >= self::GOOD && $def['level'] !== 'grave' && !$settings[$code]['red'] => 'red', // ya se puede poner en rojo
                    default => null,
                }];
        }, array_keys(PieceAlertCatalog::ALL));
    }

    /** El dueño decide qué hace un aviso. */
    public static function set(string $code, array $data): void
    {
        abort_unless(isset(PieceAlertCatalog::ALL[$code]), 404);
        $all = self::settings();
        $by = PieceAlertCatalog::ALL[$code]['by'];
        if (($data['show'] ?? null) === 'all' && $all[$code]['show'] !== 'all') {
            $left = self::TRIAL - self::judged()[$by];
            if ($left > 0) {
                throw ValidationException::withMessages(['show' => 'Primero hay que saber si acierta: ' . ($left === 1 ? 'falta 1 video' : "faltan {$left} videos") . ' por juzgar al revisar.']);
            }
        }
        if (($data['red'] ?? false) && !$all[$code]['red']) {
            $s = collect(self::stats())->firstWhere('code', $code);
            if ($s['level'] === 'grave' || $s['hits'] + $s['wrong'] < self::CASES || $s['pct'] < self::GOOD) {
                throw ValidationException::withMessages(['red' => 'Para ponerlo en rojo tiene que acertar 9 de cada 10, en ' . self::CASES . ' casos o más.']);
            }
        }
        $all[$code] = array_replace($all[$code], array_intersect_key($data, ['show' => 1, 'red' => 1]));
        Setting::set(self::KEY, $all);
    }
}

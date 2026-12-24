<?php

namespace App\Services\Meta\Queue;

use App\Models\AdAngle;
use App\Models\CreativeBatch;
use App\Models\CreativeBatchDelivery;
use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceCheck;
use App\Models\MetaCreative;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Files\FileStore;
use App\Services\Files\Uploads;
use App\Services\Meta\Decisions\Rules\ProductWorth;
use App\Services\Meta\Products\ProductModes;
use App\Services\Meta\Products\ProductWorthBoard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lo que hacen los editores con la cola (Etapa 5, paso 5a): asignar, empezar, entregar y revisar, con los permisos de
 * EditorRules; y el encargo como lo ven ellos (todo el encargo, sin dinero). Lo usan sus pantallas (EditorQueueController)
 * y la Cola y banca del dueño (MetaQueueController).
 */
class EditorWork
{
    public const REVIEWS = ['pending' => 'Por revisar', 'approved' => 'Aprobada', 'returned' => 'Devuelta'];

    /** Lo que manda la ventana de revisar (la del líder y la del dueño). 'failures' vacío: no tocó nada. */
    public const REVIEW_RULES = ['approve' => 'required|boolean', 'comment' => 'nullable|string|max:2000', 'failures' => 'sometimes|nullable|array|max:200',
        'failures.*.piece_id' => 'required|integer', 'failures.*.ask' => 'required|string|max:30', 'failures.*.note' => 'nullable|string|max:' . PieceFailures::NOTE_MAX,
        'failures.*.marks' => 'nullable|array|max:' . PieceFailures::MARKS_MAX, 'failures.*.marks.*.from' => 'required|numeric|min:0|max:36000', 'failures.*.marks.*.to' => 'nullable|numeric|min:0|max:36000',
        // Lo que se decidió de cada aviso (PieceAlerts)
        'verdicts' => 'sometimes|nullable|array|max:200', 'verdicts.*.alert_id' => 'required|integer', 'verdicts.*.verdict' => 'required|in:keep,fix,ai_wrong'];

    /** Lo que se carga para mostrar un encargo. */
    public const WITH = ['pieces', 'product:id,title,showable_name', 'persona', 'reference:id,label,tracking_id,creative_code', 'learningCity:id,name', 'editor:id,names,surnames',
        'deliveries.editor:id,names,surnames', 'deliveries.reviewer:id,names,surnames', 'sentBackUser:id,names,surnames', 'sentBackEditor:id,names,surnames'];

    /**
     * `.148`: el plazo para corregir lo que devolvió el dueño desde la banca, en días: la fecha "lista" (la entrega más los
     * días de correcciones del líder, `corrections_days`), la misma que ven el líder y el editor y con la que se atrasa.
     */
    public const SEND_BACK_DAYS = 2;

    /** @return array{id: int, role: ?string} */
    public static function who(User $user): array
    {
        return ['id' => (int) $user->id, 'role' => $user->role?->description];
    }

    /** Los editores activos, para asignar: el líder primero. */
    public static function editors(): array
    {
        return User::with('role:id,description')->whereNull('deactivated_at')
            ->whereHas('role', fn ($q) => $q->whereIn('description', EditorRules::ROLES))->orderBy('names')->get(['id', 'names', 'surnames', 'role_id'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => self::name($u), 'leader' => $u->role?->description === EditorRules::LEADER])
            ->sortByDesc('leader')->values()->all();
    }

    /**
     * `.94`: los editores con lo que tiene cada uno (encargos abiertos y atrasados) y el sugerido para el próximo
     * (EditorRules::suggest), para asignar sabiendo quién está más libre.
     *
     * @return list<array{id: int, name: string, leader: bool, open: int, late: int, suggested: bool}>
     */
    public static function editorsWithLoad(): array
    {
        $today = now(config('app.timezone'))->toDateString();
        // .99: lo de un producto en pausa, en liquidación o abandonado está en espera: no es carga de nadie
        $open = ProductModes::withoutHeld(CreativeBatch::whereIn('status', ['approved', 'production', 'review'])->whereNotNull('editor_id'))
            ->get(['editor_id', 'status', 'due_date', 'delivered_at'])->groupBy('editor_id');
        $editors = array_map(fn ($e) => $e + [
            'open' => count($open[$e['id']] ?? []),
            'late' => collect($open[$e['id']] ?? [])->filter(fn ($b) => $b->status !== 'review' && $b->delivered_at === null && $b->due_date
                && $b->due_date->toDateString() < $today)->count(),
        ], self::editors());
        $best = EditorRules::suggest($editors);

        return array_map(fn ($e) => $e + ['suggested' => $e['id'] === $best], $editors);
    }

    /**
     * Asignar (o cambiar de editor). Sin editor solo puede quedar lo que todavía no se empezó. `.94`: con "reference_id"
     * en $options, la referencia sugerida para partir (null la quita; sin la llave, queda como estaba).
     *
     * @param array{reference_id?: ?int} $options
     */
    public function assign(CreativeBatch $batch, ?int $editorId, User $actor, array $options = []): CreativeBatch
    {
        return DB::transaction(function () use ($batch, $editorId, $actor, $options) {
            $batch = CreativeBatch::lockForUpdate()->findOrFail($batch->id);
            $this->authorize('assign', $actor, $batch);
            if ($editorId !== null && !in_array($editorId, array_column(self::editors(), 'id'), true)) {
                throw ValidationException::withMessages(['editor_id' => 'Elige un editor activo (los usuarios con el rol "Editor líder" o "Editor de video").']);
            }
            if ($editorId === null && $batch->status !== 'approved') {
                throw ValidationException::withMessages(['editor_id' => 'Un encargo que ya se empezó tiene que quedar con un editor: elige a quién pasárselo.']);
            }
            $batch->forceFill(['editor_id' => $editorId, 'assigned_at' => $editorId ? now() : null, 'assigned_by' => $editorId ? $actor->id : null])->save();
            if (array_key_exists('reference_id', $options)) {
                $ref = $options['reference_id'];
                if ($ref !== null && !\App\Models\CreativeReference::whereKey($ref)->whereNull('archived_at')->exists()) {
                    throw ValidationException::withMessages(['reference_id' => 'Esa referencia ya no está en la biblioteca: elige otra.']);
                }
                $batch->forceFill(['suggested_reference_id' => $ref])->save();
            }

            return $batch;
        });
    }

    public function start(CreativeBatch $batch, User $actor): CreativeBatch
    {
        return DB::transaction(function () use ($batch, $actor) {
            $batch = CreativeBatch::lockForUpdate()->findOrFail($batch->id);
            $this->authorize('start', $actor, $batch);
            $now = now();
            $batch->forceFill(['status' => 'production', 'started_at' => $batch->started_at ?? $now, 'status_at' => $now, 'status_by' => $actor->id])->save();

            return $batch;
        });
    }

    /**
     * `.90` (dueño: "que se suban todos los archivos en el sistema en vez de utilizar Google Drive"): subir el archivo de
     * una pieza al almacén (el editor del encargo, mientras lo puede entregar). Queda con el nombre de su anuncio
     * ("C0457 POSP.mp4") y es de la próxima versión. Se confirma con Uploads::confirm y se entrega con deliver.
     */
    public function uploadPiece(CreativeBatch $batch, CreativeBatchPiece $piece, User $actor, string $name, string $mime, int $size): array
    {
        $this->authorize('deliver', $actor, $batch);
        abort_unless((int) $piece->creative_batch_id === (int) $batch->id, 404, 'Esa pieza no es de este encargo: vuelve a abrirlo.');
        PieceLessons::gate($batch, $actor);
        // .91: sin botón "Empezar" (regla 11: lo que el sistema puede saber solo, no lleva botón): el primer archivo lo empieza
        if ($batch->status === 'approved') {
            $now = now();
            $batch->forceFill(['status' => 'production', 'started_at' => $batch->started_at ?? $now, 'status_at' => $now, 'status_by' => $actor->id])->save();
        }
        $names = QueueRules::metaNames($batch->number, $batch->angle_code, [$piece->number]);

        return app(Uploads::class)->start([
            'kind' => 'piece', 'name' => $name, 'display' => $names['ads'][0] ?? $piece->code(), 'product_id' => $batch->product_id,
            'batch' => $names['adset'] ?? $batch->code(), 'piece_id' => $piece->id, 'version' => (int) $batch->deliveries()->max('version') + 1,
        ], $mime, $size, $actor);
    }

    /** Lo que va eligiendo el editor antes de entregar (PieceDrafts). False: todavía no hay dónde guardarlo. */
    public function saveDraft(CreativeBatch $batch, User $actor, array $data): bool
    {
        if (!PieceDrafts::ready()) {
            return false;
        }
        DB::transaction(function () use ($batch, $actor, $data) {
            $batch = CreativeBatch::lockForUpdate()->findOrFail($batch->id);
            $this->authorize('deliver', $actor, $batch);
            PieceDrafts::save($batch, $actor, $data);
        });

        return true;
    }

    /** No encontró el video original que se varía: queda el porqué, para quien revisa (HookSource). */
    public function originalMissing(CreativeBatch $batch, User $actor, string $reason): void
    {
        abort_unless(HookSource::ready() && $batch->iteratesId() !== null, 404);
        $this->authorize('deliver', $actor, $batch);
        HookSource::missing($batch, $actor, $reason);
    }

    /** `.95`: el video de una pieza de un batch ya hecho que se está cargando (solo el líder). */
    public function uploadImport(CreativeBatch $batch, CreativeBatchPiece $piece, User $actor, string $name, string $mime, int $size): array
    {
        self::importing($batch, $actor);
        abort_unless((int) $piece->creative_batch_id === (int) $batch->id, 404, 'Ese video no es de este batch: vuelve a empezar la carga.');
        $names = QueueRules::metaNames($batch->number, $batch->angle_code, [$piece->number]);

        return app(Uploads::class)->start([
            'kind' => 'piece', 'name' => $name, 'display' => $names['ads'][0] ?? $piece->code(), 'product_id' => $batch->product_id,
            'batch' => $names['adset'] ?? $batch->code(), 'piece_id' => $piece->id, 'version' => 1,
        ], $mime, $size, $actor);
    }

    /**
     * `.95`: terminar la carga de un batch ya hecho: cada pieza con su video (y su hook, si se sabe) y el batch a la banca,
     * como lo que entrega el líder. Si una ciudad lo necesita ya, sale la misión "Lanza B…" (BankArrival).
     *
     * @param list<array{id: int, file_id: ?int, hook?: ?string}> $pieces
     */
    public function finishImport(CreativeBatch $batch, User $actor, array $pieces): CreativeBatch
    {
        $batch = DB::transaction(function () use ($batch, $actor, $pieces) {
            $batch = CreativeBatch::lockForUpdate()->findOrFail($batch->id);
            self::importing($batch, $actor);
            $given = collect($pieces)->keyBy('id');
            $files = StoredFile::whereIn('id', $given->pluck('file_id')->filter()->all() ?: [0])->get()->keyBy('id');
            $all = $batch->pieces()->get();
            foreach ($all as $p) {
                $f = $files[$given[$p->id]['file_id'] ?? 0] ?? null;
                if (!$f || $f->status !== 'ready' || (int) $f->creative_batch_piece_id !== (int) $p->id) {
                    throw ValidationException::withMessages(['pieces' => "{$p->code()}: falta su video (vuelve a subirlo)."]);
                }
            }
            foreach ($all as $p) {
                $f = $files[$given[$p->id]['file_id']];
                $p->forceFill(['file_id' => $f->id, 'hook' => trim((string) ($given[$p->id]['hook'] ?? '')) ?: null,
                    'format' => str_starts_with((string) $f->mime, 'image/') ? 'image' : 'video',
                    // .99: variaciones de un creativo: cada pieza salió de la iteración de ese creativo
                    'source' => $batch->iteratesId() ? 'iteration' : $p->source])->save();
            }
            $batch->forceFill(['status' => 'bank', 'status_at' => now(), 'status_by' => $actor->id])->save();

            return $batch;
        });
        BankArrival::safely($batch);

        return $batch->fresh('pieces');
    }

    /** `.95`: la carga se dejó a medias (se cerró la ventana): el batch se descarta; sus números no se vuelven a usar. */
    public function cancelImport(CreativeBatch $batch, User $actor): void
    {
        self::importing($batch, $actor);
        $batch->forceFill(['status' => 'discarded', 'discard_reason' => 'Carga sin terminar', 'status_at' => now(), 'status_by' => $actor->id])->save();
    }

    /** Solo el líder, y solo un batch ya hecho que se está cargando. */
    private static function importing(CreativeBatch $batch, User $actor): void
    {
        if (self::who($actor)['role'] !== EditorRules::LEADER) {
            throw new HttpResponseException(response()->json(['status' => false, 'message' => 'Cargar batches ya hechos lo hace el editor líder.'], 403));
        }
        if (!$batch->isLoading()) {
            throw ValidationException::withMessages(['batch' => 'Este batch ya no se está cargando: vuelve a abrir la pantalla.']);
        }
    }

    /**
     * Entregar: el archivo (`.90`, con el almacén encendido; si no, un enlace de Drive) y su hook por cada pieza, y la
     * ficha (concepto y ángulo). Pasa a "En revisión" como la versión siguiente (V01, V02…). En una corrección, la pieza
     * que no se volvió a subir sigue con su archivo. `.92`: cada pieza dice de dónde salió (una referencia de la biblioteca,
     * una idea distinta (PieceIdea) o, en una iteración, el ganador) y para quién es (PieceFunnel); si no lo dice, sigue con lo de su entrega anterior. `.98`: en el encargo de
     * iterar un ganador, todas sus piezas quedan como "iteración" de ese ganador, sin importar lo que mande la pantalla.
     *
     * @param array{concept: string, angle: string, notes?: ?string, pieces: list<array{id: int, link?: ?string, file_id?: ?int, hook: ?string, source?: ?string, reference_id?: ?int, idea_why?: ?string, idea_reference_ids?: ?array, funnel?: ?string}>} $data
     */
    public function deliver(CreativeBatch $batch, User $actor, array $data): CreativeBatchDelivery
    {
        $delivery = DB::transaction(function () use ($batch, $actor, $data) {
            $batch = CreativeBatch::lockForUpdate()->findOrFail($batch->id);
            $this->authorize('deliver', $actor, $batch);
            $pieces = $batch->pieces()->get();
            $given = collect($data['pieces'])->keyBy(fn ($p) => (int) $p['id']);
            $files = FileStore::on();
            // .90: el archivo nuevo de cada pieza, o el que ya tenía (si no lo volvió a subir)
            $fileOf = fn (CreativeBatchPiece $p) => (int) ($given->get($p->id)['file_id'] ?? 0) ?: (int) $p->file_id;
            $ready = $files ? StoredFile::whereIn('id', $pieces->map($fileOf)->filter()->values())->where('kind', 'piece')->where('status', 'ready')->get()->keyBy('id') : collect();
            // .92: de dónde salió cada pieza (lo nuevo, o lo de su entrega anterior)
            // .98 (dueño: "que el sistema lo haga automáticamente"): en el encargo de iterar un ganador, cada pieza sale de ese
            // ganador; queda fija, no la elige el editor
            // .141: solo en una iteración (en un concepto nuevo, su creativo es la referencia y el editor dice de dónde salió)
            $sourceOf = fn (CreativeBatchPiece $p) => $batch->iteratesId() ? 'iteration' : (($given->get($p->id)['source'] ?? null) ?: $p->source);
            $isIdea = fn (CreativeBatchPiece $p) => PieceIdea::ready() && $sourceOf($p) === PieceIdea::SOURCE;
            $refOf = fn (CreativeBatchPiece $p) => $sourceOf($p) === 'reference' || $isIdea($p)
                ? ((int) ($given->get($p->id)['reference_id'] ?? 0) ?: (!$isIdea($p) || $p->source === PieceIdea::SOURCE ? (int) $p->source_reference_id : 0)) : null;
            // Una idea distinta: su porqué y sus otras referencias; en una corrección que no lo dice, siguen los de antes
            $ideaOf = function (CreativeBatchPiece $p) use ($given, $isIdea, $refOf) {
                $g = $given->get($p->id) ?? [];

                return $isIdea($p) ? ['idea_why' => PieceIdea::why(array_key_exists('idea_why', $g) ? $g['idea_why'] : $p->idea_why),
                    'idea_reference_ids' => PieceIdea::more(array_key_exists('idea_reference_ids', $g) ? $g['idea_reference_ids'] : $p->idea_reference_ids, $refOf($p))] : ['idea_why' => null, 'idea_reference_ids' => []];
            };
            // De dónde salió el hook, si no es del mismo video (HookSource); en una corrección que no lo dice, sigue el de antes
            $hookOf = fn (CreativeBatchPiece $p) => HookSource::ready() ? ((int) (array_key_exists('hook_reference_id', $given->get($p->id) ?? []) ? $given->get($p->id)['hook_reference_id'] : $p->hook_reference_id) ?: null) : null;
            $refs = \App\Models\CreativeReference::whereIn('id', $pieces->map($refOf)->merge($pieces->map($hookOf))->merge($pieces->flatMap(fn ($p) => $ideaOf($p)['idea_reference_ids']))->filter()->values())->get()->keyBy('id');
            $unproven = ReferenceProofs::problems($refs);
            // La checklist (PieceChecks): solo la llevan los archivos nuevos
            $short = PieceLessons::short((int) $actor->id);
            $lists = PieceChecks::on() ? PieceChecks::lists($batch->load('pieces'), self::angleName($batch), self::who($actor)['role'] === EditorRules::LEADER, $short) : [];
            $checks = [];
            // Lo que se devolvió pide su archivo corregido
            $redo = PieceFailures::needFile($batch, $batch->deliveries()->first());
            $errors = [];
            if ($given->keys()->diff($pieces->pluck('id'))->isNotEmpty()) {
                $errors['pieces'] = 'Hay piezas que no son de este encargo: vuelve a abrirlo.';
            }
            if (HookSource::needsOriginal($batch, HookSource::ready() ? self::iteration($batch) : null)) {
                $errors['original'] = 'Sube el video original, una sola vez. Si no lo encuentras, dinos por qué. Si no ves dónde, recarga la página.';
            }
            foreach ($pieces->values() as $i => $p) {
                $g = $given->get($p->id);
                $name = $p->code() ?? 'Pieza ' . ($i + 1);
                $image = $files ? \App\Services\Files\StoredFileRules::type((string) $ready->get($fileOf($p))?->mime) === 'image' : ($g['style'] ?? null) === 'imagen';
                $delivered = $p->file_id !== null || $p->link !== null; // lo que ya se entregó antes no se pregunta otra vez
                if ($files && (int) ($ready->get($fileOf($p))?->creative_batch_piece_id) !== (int) $p->id) {
                    $errors["pieces.{$i}.file"] = "{$name}: sube el video o la imagen de esta pieza.";
                } elseif (!$files && EditorRules::driveFileId($g['link'] ?? null) === null) {
                    $errors["pieces.{$i}.link"] = "{$name}: " . EditorRules::linkProblem($g['link'] ?? null);
                } elseif (in_array((int) $p->id, $redo, true) && ($files ? $fileOf($p) === (int) $p->file_id : trim((string) ($g['link'] ?? '')) === trim((string) $p->link))) {
                    $errors["pieces.{$i}." . ($files ? 'file' : 'link')] = "{$name}: te la devolvieron. " . ($files ? 'Sube el archivo corregido.' : 'Pega el enlace del archivo corregido.');
                }
                // .133 (dueño, 2026-11-10: "no quiero que le pida a nadie escribir el hook del video, toma mucho tiempo"; "debe
                // elegir el concepto o formato… si es un testimonio, venta directa, UGC, animación con IA"): el formato, de la lista
                if (!isset(EditorRules::deliveryStyles()[(string) ($g['style'] ?? '')])) {
                    $errors["pieces.{$i}.style"] = "{$name}: elige su formato (testimonio, UGC, venta directa…).";
                }
                $source = $sourceOf($p);
                $idea = $ideaOf($p);
                if (!isset(ReferenceLibrary::SOURCES[(string) $source]) || ($source === PieceIdea::SOURCE && !PieceIdea::ready())) {
                    $errors["pieces.{$i}.source"] = "{$name}: di de dónde salió (una referencia de la biblioteca o «Una idea distinta»).";
                } elseif ($source === 'reference' && !$refs->has($refOf($p))) {
                    $errors["pieces.{$i}.source"] = "{$name}: elige la referencia de la que salió (o «Una idea distinta»).";
                } elseif ($source === 'iteration' && !$batch->iteratesId()) {
                    $errors["pieces.{$i}.source"] = "{$name}: este encargo no es la iteración de un ganador: elige una referencia o «Una idea distinta».";
                } elseif ($isIdea($p) && (!$refs->has($refOf($p)) || collect($idea['idea_reference_ids'])->contains(fn (int $id) => !$refs->has($id)))) {
                    $errors["pieces.{$i}.source"] = "{$name}: elige al menos un video de referencia para tu idea.";
                }
                if ($isIdea($p) && $problem = PieceIdea::problem($idea['idea_why'])) {
                    $errors["pieces.{$i}.idea_why"] = "{$name}: {$problem}";
                }
                if (PieceFunnel::ready() && PieceFunnel::choice($batch, $p, $g['funnel'] ?? null) === null && (!$delivered || $p->bofu_state === 'rejected')) {
                    $errors["pieces.{$i}.funnel"] = "{$name}: di si es TOFU, MOFU o BOFU. Si no ves dónde, recarga la página.";
                }
                if ($files && $problem = PieceFunnel::problem($batch, $p, $actor, $g['funnel'] ?? null, $fileOf($p))) {
                    $errors["pieces.{$i}.funnel"] = "{$name}: {$problem}";
                }
                // Lo entregado antes sin decirlo (los batches cargados) tampoco se pregunta: se puede dejar como «Idea propia». En una imagen
                // tampoco se puede desde el 24/12/2026 (dueño: no hay ideas propias sin referencia; hay ideas distintas)
                if ($source === 'own' && (!$image || PieceIdea::ready()) && HookSource::ready() && $p->source !== 'own' && !($delivered && $p->source === null)) {
                    $errors["pieces.{$i}.source"] = "{$name}: una pieza siempre sale de una referencia. Elige cuál, súbela a la biblioteca o cuenta tu idea en «Una idea distinta».";
                }
                if (!$image && !$delivered && HookSource::asks($batch, $p) && !$refs->has($hookOf($p))) {
                    $errors["pieces.{$i}.hook_reference"] = "{$name}: di de dónde sacaste el hook nuevo. Si no ves dónde, recarga la página.";
                }
                foreach (array_unique(array_filter([$refOf($p), $hookOf($p), ...$idea['idea_reference_ids']])) as $id) {
                    $problem = $unproven[$id] ?? null;
                    // La que ya se había entregado antes de que esto existiera no se pide; la que no era verdad, siempre
                    if ($problem !== null && ($refs[$id]->verified === 'no' || !in_array($id, [(int) $p->source_reference_id, (int) $p->hook_reference_id, ...(array) $p->idea_reference_ids], true))) {
                        $errors["pieces.{$i}.reference"] = "{$name}: {$problem}";
                    }
                }
                $file = $ready->get($fileOf($p));
                $link = trim((string) ($g['link'] ?? ''));
                if ($lists === [] || ($files ? !$file || (int) $file->id === (int) $p->file_id : $link === trim((string) $p->link))) {
                    continue; // no cambió: sigue con lo que ya se había contestado
                }
                $draft = PieceDrafts::rowOf($batch, (int) $p->id, $file?->id);
                if (in_array((int) $p->id, $redo, true) && PieceWatch::sameAsReturned($draft, (int) $p->file_id)) {
                    $errors["pieces.{$i}.file"] = "{$name}: es el mismo video que te devolvieron. Sube el corregido.";
                }
                if ($problem = PieceWatch::problem($draft)) {
                    $errors["pieces.{$i}.alerts"] = "{$name}: {$problem}";
                }
                if (PieceChecks::before($files ? $file->created_at : $draft?->created_at)) {
                    continue; // se subió antes de que existiera la checklist
                }
                $kind = ($files ? \App\Services\Files\StoredFileRules::type($file->mime) === 'image' : ($g['style'] ?? null) === 'imagen') ? 'image' : 'video';
                $check = PieceChecks::answered($lists[$p->id][$kind], $source, $g['points'] ?? ((int) $draft?->editor_id === (int) $actor->id ? $draft->points : null));
                if ($check['problem'] !== null) {
                    $errors["pieces.{$i}.points"] = "{$name}: {$check['problem']}";
                }
                $look = $kind === 'video' && $lists[$p->id]['look']
                    ? PieceLook::clean($g['look'] ?? ((int) $draft?->editor_id === (int) $actor->id ? $draft->only(['aida', 'seen_pct', 'seen_by_hand']) : null)) : [];
                if ($look !== [] && $problem = PieceLook::problem($look)) {
                    $errors["pieces.{$i}.look"] = "{$name}: {$problem}";
                }
                $checks[$p->id] = $look + ['kind' => $kind, 'points' => $check['points'],
                    'asked' => ['test' => $p->test ?: $batch->kind, 'iterates' => $batch->iteratesId(), 'style' => $p->asked_style, 'angle' => $batch->angle_code]] + ($short ? ['short' => true] : []);
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            $rows = $pieces->map(fn (CreativeBatchPiece $p) => ['piece_id' => $p->id, 'code' => $p->code(),
                'link' => $files ? null : trim($given[$p->id]['link']), 'file_id' => $files ? $fileOf($p) : null,
                'style' => (string) $given[$p->id]['style'], 'source' => $sourceOf($p), 'reference_id' => $refOf($p)]
                + (HookSource::ready() ? ['hook_reference_id' => $hookOf($p)] : []) + ($isIdea($p) ? $ideaOf($p) : [])
                + (PieceFunnel::ready() ? ['funnel' => PieceFunnel::choice($batch, $p, $given[$p->id]['funnel'] ?? null)] : []))->values()->all();
            $delivery = CreativeBatchDelivery::create([
                'creative_batch_id' => $batch->id, 'version' => (int) $batch->deliveries()->max('version') + 1, 'editor_id' => $actor->id,
                'concept' => trim($data['concept']), 'angle' => trim($data['angle']), 'notes' => trim((string) ($data['notes'] ?? '')) ?: null, 'pieces' => $rows,
            ]);
            foreach ($pieces as $i => $p) {
                // .133: el formato que eligió el editor (el de verdad: así "Lo que sabemos" aprende qué formato funciona)
                $p->forceFill(['link' => $rows[$i]['link'], 'file_id' => $rows[$i]['file_id'], 'style' => $rows[$i]['style'],
                    'source' => $rows[$i]['source'], 'source_reference_id' => $rows[$i]['reference_id']]
                    + (HookSource::ready() ? ['hook_reference_id' => $rows[$i]['hook_reference_id']] : [])
                    + (PieceIdea::ready() ? ['idea_why' => $rows[$i]['idea_why'] ?? null, 'idea_reference_ids' => ($rows[$i]['idea_reference_ids'] ?? []) ?: null] : []))->save();
                PieceFunnel::mark($batch, $p, $actor, $rows[$i]['funnel'] ?? null, $rows[$i]['file_id']);
            }
            $now = now();
            // .89 (dueño, 2026-11-03: "él mismo lo aprueba, pero debe quedar en el sistema que esos creativos los hizo él"):
            // lo que entrega el editor líder pasa directo a la banca; la entrega queda a su nombre (sus números lo cuentan)
            $own = self::who($actor)['role'] === EditorRules::LEADER;
            if ($own) {
                $delivery->forceFill(['review' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => $now])->save();
            }
            $batch->forceFill(['status' => $own ? 'bank' : 'review', 'status_at' => $now, 'status_by' => $actor->id,
                'started_at' => $batch->started_at ?? $now, 'delivered_at' => $batch->delivered_at ?? $now])->save();

            PieceDrafts::delivered($batch, $delivery->version, $rows, $checks, $actor);

            return $delivery;
        });
        if ($delivery->review === 'approved') {
            BankArrival::safely($batch->fresh());
        }

        return $delivery;
    }

    /**
     * Revisar la entrega pendiente: aprobada pasa a la banca; devuelta vuelve a producción, con lo que no cumplió cada pieza
     * (PieceFailures: el comentario se arma solo y '$comment' es lo de todo el encargo). Sin '$failures' (una página sin recargar),
     * se devuelve con el comentario, como antes. Si se aprueba con algo tocado, queda en el comentario y no cuenta como falla.
     *
     * @param ?list<array{piece_id: int, ask: string, note?: ?string, marks?: list<array>}> $failures
     * @param ?list<array{alert_id: int, verdict: string}> $verdicts lo que decidió de cada aviso (PieceAlerts)
     */
    public function review(CreativeBatch $batch, User $actor, bool $approve, ?string $comment, ?array $failures = null, ?array $verdicts = null): CreativeBatch
    {
        $rows = [];
        $delivery = null;
        $batch = DB::transaction(function () use ($batch, $actor, $approve, $comment, $failures, $verdicts, &$rows, &$delivery) {
            $batch = CreativeBatch::lockForUpdate()->findOrFail($batch->id);
            $pending = $batch->deliveries()->where('review', 'pending')->first();
            $this->authorize('review', $actor, $batch, $pending?->editor_id);
            $comment = trim((string) $comment);
            [$files, $angleName] = [StoredFile::payloads(array_column((array) $pending->pieces, 'file_id')), self::angleName($batch)];
            if ($failures !== null) {
                $rows = PieceFailures::parse($batch, (array) $pending->pieces, $files, $angleName, $failures);
            }
            $rows = PieceAlerts::decide($batch, (array) $pending->pieces, $actor, $approve, $verdicts, $rows, $files, $angleName);
            $rows = ReferenceProofs::judge((array) $pending->pieces, self::who($actor), $approve, $rows);
            $rows = PieceFunnel::judge($batch, (array) $pending->pieces, $actor, $approve, $rows);
            PieceViews::require($batch, (array) $pending->pieces, $actor, $approve, $rows);
            if ($failures !== null) {
                if (!$approve && $rows === []) {
                    throw ValidationException::withMessages(['failures' => 'Toca lo que no cumple en la pieza que hay que corregir.']);
                }
                $comment = trim(PieceFailures::text($rows) . "\n" . $comment);
            } elseif (!$approve && mb_strlen($comment) < 10) {
                throw ValidationException::withMessages(['comment' => 'Escribe qué hay que cambiar con algo que se vea: el segundo, el texto o la imagen (por ejemplo, "C0457, seg. 0–3: el texto tapa la cara").']);
            }
            $now = now();
            $pending->forceFill(['review' => $approve ? 'approved' : 'returned', 'reviewed_by' => $actor->id, 'reviewed_at' => $now, 'comment' => $comment ?: null])->save();
            $batch->forceFill(['status' => $approve ? 'bank' : 'production', 'status_at' => $now, 'status_by' => $actor->id])->save();
            if (!$approve) {
                PieceFailures::save($batch, $pending, $actor, $rows);
            }
            $delivery = $pending;

            return $batch;
        });
        // .89: si una ciudad lo necesita ya, misión en el análisis de hoy y aviso al dueño
        if ($approve) {
            BankArrival::safely($batch);
            PieceFailures::tellClean($batch, $delivery);
        } else {
            PieceFailures::tellReturned($batch, $delivery, $rows);
        }

        return $batch;
    }

    /**
     * `.148` (dueño, 2026-11-16: "los videos estaban malos… no era el producto indicado… necesito que yo reenvíe eso al editor
     * líder con el inconveniente… con una nota… y que él a su vez pueda reasignárselo al mismo o a otro editor"): el dueño
     * devuelve un batch de la banca con su nota y las piezas que están mal. Queda sin asignar y primero en la cola, con
     * SEND_BACK_DAYS días de plazo; el líder elige quién lo corrige (se le sugiere el que lo hizo) y le llega el aviso. La misión
     * de lanzarlo sale del análisis de hoy y vuelve sola cuando está otra vez en la banca (BankArrival).
     *
     * @param list<int> $pieceIds
     */
    public function sendBack(CreativeBatch $batch, User $actor, string $note, array $pieceIds): CreativeBatch
    {
        $batch = DB::transaction(function () use ($batch, $actor, $note, $pieceIds) {
            $batch = CreativeBatch::with('deliveries')->lockForUpdate()->findOrFail($batch->id);
            if ($batch->status !== 'bank') {
                throw ValidationException::withMessages(['status' => 'Solo se devuelve un batch que está en la banca: ' . $batch->code() . ' está en "'
                    . (QueueRules::STATUSES[$batch->status] ?? $batch->status) . '".']);
            }
            $note = trim($note);
            if (mb_strlen($note) < 10) {
                throw ValidationException::withMessages(['note' => 'Escribe qué está mal, con algo que se vea (por ejemplo, "C0199 y C0201: el video es de otro producto").']);
            }
            $pieces = $batch->pieces()->whereIn('id', $pieceIds)->get();
            if ($pieces->isEmpty()) {
                throw ValidationException::withMessages(['pieces' => 'Marca las piezas que hay que corregir.']);
            }
            $now = now();
            $batch->forceFill([
                'status' => 'approved', 'status_at' => $now, 'status_by' => $actor->id,
                'sent_back_at' => $now, 'sent_back_by' => $actor->id, 'sent_back_note' => $note,
                'sent_back_pieces' => $pieces->map(fn (CreativeBatchPiece $p) => $p->code())->filter()->values()->all(),
                'sent_back_editor_id' => $batch->deliveries->first()?->editor_id ?? $batch->editor_id,
                'editor_id' => null, 'assigned_at' => null, 'assigned_by' => null,
                'due_date' => now(config('app.timezone'))->addDays(max(0, self::SEND_BACK_DAYS - (int) (new \App\Services\Meta\Decisions\DecisionSettings())->get()['corrections_days']))->toDateString(),
                'position' => (int) CreativeBatch::whereIn('status', QueueRules::QUEUE)->min('position') - 1,
            ])->save();

            return $batch;
        });
        self::dropLaunch($batch);
        $short = \App\Services\Meta\Analysis\UrgentList::short((string) ($batch->product?->showable_name ?: $batch->product?->title));
        $message = "El dueño te devolvió {$batch->code()} de {$short} (" . implode(', ', (array) $batch->sent_back_pieces) . "): {$batch->sent_back_note} Asígnalo para corregirlo.";
        foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', EditorRules::LEADER))->get() as $u) {
            $u->notify(new \App\Notifications\MetaWorkNotification('owner_returned', $message, '/editor/equipo'));
        }

        return $batch;
    }

    /** `.148`: la misión de lanzarlo (el testeo, o "ya llegó a la banca") sale del análisis de hoy. */
    private static function dropLaunch(CreativeBatch $batch): void
    {
        $analysis = \App\Models\MetaAnalysis::where('date', now(config('app.timezone'))->toDateString())->orderByDesc('version')->first();
        $code = (string) $batch->code();
        $urgent = $analysis?->urgent ?? [];
        $keep = array_values(array_filter($urgent, fn ($u) => !(in_array($u['kind'] ?? null, ['launch_test', 'launch_ready'], true)
            && (in_array($code, $u['batches'] ?? [], true) || ($u['key'] ?? null) === "{$batch->product_id}:ready:{$code}"))));
        if ($analysis && count($keep) !== count($urgent)) {
            $analysis->forceFill(['urgent' => $keep])->save();
        }
    }

    /**
     * Los encargos como los ven los editores: todo lo del encargo, sin dinero (ni el gasto, ni el resultado, ni el
     * aprendizaje, que puede traer montos), con la miniatura y los textos de la referencia y lo que puede hacer quien mira.
     *
     * @param Collection<int, CreativeBatch> $batches con self::WITH
     * @param array{id: int, role: ?string} $who
     */
    public static function present(Collection $batches, array $who): array
    {
        $angles = AdAngle::whereIn('product_id', $batches->pluck('product_id')->unique())->whereNotNull('name')->get(['product_id', 'code', 'name'])
            ->mapWithKeys(fn ($a) => ["{$a->product_id}:{$a->code}" => $a->name]);
        $refIds = $batches->pluck('reference_creative_id')->filter()->unique()->values()->all();
        $refs = self::references($refIds);
        // .56: lo que dice el video de cada referencia (si es un ganador transcrito)
        $scripts = \App\Services\Meta\Videos\Scripts::forCreatives($refIds);
        $productIds = $batches->pluck('product_id')->unique()->all();
        $profiles = \App\Services\Meta\Products\ProductProfiles::many($productIds);
        // .90: la ficha completa (todos los buyer personas y ángulos), las fotos del producto y el archivo de cada pieza
        $allAngles = \App\Services\Meta\Products\TestingPhase::anglesMany($productIds);
        $photos = StoredFile::photosOf($productIds);
        // .180: y los documentos de estrategia del dueño (eligió que el líder y los editores los vean)
        $strategy = StoredFile::filesOf($productIds, 'strategy');
        $pieceFiles = StoredFile::payloads($batches->flatMap(fn (CreativeBatch $b) => $b->pieces->pluck('file_id'))->all());
        $uploads = FileStore::on();
        // Lo que quien mira ya subió y eligió en lo suyo, sin entregar todavía
        $drafts = PieceDrafts::of($batches, $who);
        $checklist = PieceChecks::on();
        // Lo que aprendió de sus propias piezas: qué cuidar, qué mirar antes de empezar y si su lista es la corta
        $mine = PieceLessons::ready() ? PieceFailures::outcomes((int) $who['id']) : [];
        $care = PieceLessons::ready() ? PieceLessons::care((int) $who['id'], $mine) : null;
        $waiting = PieceLessons::waiting((int) $who['id']);
        $short = PieceLessons::short((int) $who['id'], $mine);
        $bofu = PieceFunnel::names($batches->flatMap->pieces);

        // .69: el editor no ve precios ni montos en ningún texto (la ficha, la oferta, lo que escribió la IA, la referencia)
        $clean = fn (?string $v) => QueueRules::withoutPrices($v);
        // .139: lo de los productos Regulares va después de lo de los Buenos (a igual fecha); el líder ve por qué, sin números
        $ranks = ProductWorthBoard::ranks();

        return self::sorted($batches, $ranks)->map(function (CreativeBatch $b) use ($angles, $refs, $scripts, $profiles, $who, $clean, $allAngles, $photos, $strategy, $pieceFiles, $uploads, $ranks, $drafts, $checklist, $care, $waiting, $short, $bofu) {
            $task = self::task($b, $angles["{$b->product_id}:{$b->angle_code}"] ?? null);
            // .128: en una variación de las reglas, el editor y el líder leen la hipótesis fija (BatchTask), no la de la IA
            $plain = $b->source === 'rules' && $b->kind === 'iteration';
            $out = [
                'id' => $b->id, 'code' => $b->code(), 'product_id' => $b->product_id, 'product' => $b->product?->showable_name ?: $b->product?->title,
                'status' => $b->status, 'status_label' => QueueRules::STATUSES[$b->status] ?? $b->status, 'status_at' => $b->status_at?->toIso8601String(),
                'position' => $b->position, 'kind' => $b->kind, 'kind_label' => QueueRules::KINDS[$b->kind] ?? $b->kind,
                'angle_code' => $b->angle_code, 'angle_name' => $angles["{$b->product_id}:{$b->angle_code}"] ?? null,
                'product_rank' => $ranks[$b->product_id] ?? ProductWorth::rank(null),
                'product_note' => $who['role'] === EditorRules::LEADER && ($ranks[$b->product_id] ?? null) === ProductWorth::rank('regular')
                    ? 'Va después: producto regular' : null,
                // .63: lo que buscamos, lo que funcionó y lo que hay que mejorar; nada del proceso del dueño (ni la hipótesis, ni
                // la prioridad, ni la ciudad de prueba): el editor ve solo lo que necesita para hacer su trabajo
                'test_idea' => $clean($b->test_idea), 'goal' => $clean($b->goal), 'keep' => $clean($b->keep), 'improve' => $clean($b->improve),
                'concept' => $clean($b->concept), 'audience' => $clean($b->audience),
                // .93: de qué trata el ángulo, para tenerlo a la vista al revisar
                'angle_about' => $clean(collect($allAngles[$b->product_id] ?? [])->firstWhere('code', $b->angle_code)['hypothesis'] ?? null),
            ] + ($plain ? ['hypothesis' => $task['hypothesis'] ?? null] : self::hypothesisFor($who, $b->hypothesis)) + self::product($b, $profiles, $allAngles, $photos, $strategy) + [
                'reference' => self::referenceName($b->reference), 'reference_thumbnail' => $refs[$b->reference_creative_id]['thumbnail'] ?? null,
                'reference_texts' => QueueRules::withoutPricesIn($refs[$b->reference_creative_id]['texts'] ?? []),
                'reference_script' => QueueRules::withoutPricesIn($scripts[$b->reference_creative_id] ?? null),
                'format' => $b->format, 'style' => $b->style, 'style_label' => $b->style ? (QueueRules::STYLES[$b->style] ?? $b->style) : null,
                'offer' => $clean($b->offer), 'deliverables' => $clean($b->deliverables), 'due_date' => $b->due_date?->toDateString(),
                // .81: qué prueba cada pieza y su hipótesis (por qué ese formato y el resultado son del dueño)
                'pieces' => $b->pieces->map(fn (CreativeBatchPiece $p) => ['id' => $p->id, 'code' => $p->code(), 'change' => $clean($p->change), 'format' => $p->format,
                    'link' => $p->link, 'file' => $pieceFiles[$p->file_id] ?? null, 'hook' => $p->hook, 'style' => $p->style, 'test_label' => PieceRules::TESTS[$p->test] ?? null,
                    'style_label' => PieceRules::formatLabel($p->style), 'hypothesis' => $clean($p->hypothesis),
                    // .92: de dónde salió (para partir de lo mismo en una corrección)
                    'source' => $p->source, 'reference_id' => $p->source_reference_id]
                    // Una variación de hook dice además de dónde sacó el hook nuevo
                    + (HookSource::ready() ? ['hook_reference_id' => $p->hook_reference_id, 'asks_hook' => HookSource::asks($b, $p)] : [])
                    // Su idea, si salió de una; y para quién es (en un encargo de arriba del embudo ya viene TOFU)
                    + (PieceIdea::ready() ? ['idea_why' => $p->idea_why, 'idea_reference_ids' => $p->idea_reference_ids ?? []] : [])
                    + PieceFunnel::show($p, $bofu, $who['role']) + (PieceFunnel::ready() ? ['funnel_fixed' => PieceFunnel::fixed($b, $p)] : []))->values()->all(),
                // .92: si es la iteración de un ganador, "Iteración de …" ya viene elegida en cada pieza
                'iteration_of' => $b->iteratesId() ? (self::referenceName($b->reference) ?? 'el ganador') : null,
                // .95: un batch ya hecho que cargó el líder (de antes del sistema, sin hipótesis)
                'imported' => $b->source === 'imported',
                // .99: qué hay que hacer, en una frase ("3 variaciones de hook de C0146", "3 piezas nuevas del ángulo POSP")
                'task' => $task,
                'meta_names' => QueueRules::metaNames($b->number, $b->angle_code, $b->pieces->pluck('number')->all()),
                'uploads' => $uploads, // .90: se entrega subiendo el archivo (no con Drive)
            ] + self::fields($b, $who);
            $out = self::withoutAiTexts($out, $b);
            // La orden de cada pieza: la misma para el editor, el líder y el dueño
            $out['pieces'] = self::withOrders($out['pieces'], $b, $out['angle_name']);
            $out['pieces'] = array_map(fn (array $p) => $p + ['draft' => $drafts[$b->id]['pieces'][$p['id']] ?? null], $out['pieces']);
            $out['draft'] = $drafts[$b->id]['general'] ?? null;
            // Lo que se revisa antes de entregar, solo para quien la va a entregar
            if ($checklist && $out['can']['deliver']) {
                $lists = PieceChecks::lists($b, $out['angle_name'], $who['role'] === EditorRules::LEADER, $short);
                $out['pieces'] = array_map(fn (array $p) => $p + ['checklist' => $lists[$p['id']] ?? null], $out['pieces']);
            }
            if ($care !== null && $out['can']['deliver']) {
                $out['care'] = $care[$b->pieces->isNotEmpty() && $b->pieces->every(fn (CreativeBatchPiece $p) => ($p->asked_style ?: $p->style) === 'imagen') ? 'image' : 'video'];
                $out['lesson'] = PieceLessons::before($b, $waiting, (bool) array_filter($out['pieces'], fn (array $p) => ($p['draft']['file'] ?? null) || ($p['draft']['link'] ?? null)));
            }

            return $out + ['brief' => QueueRules::brief($out)];
        })->values()->all();
    }

    /**
     * `.128` (dueño, 2026-11-09: "el sistema no tiene que recomendarle absolutamente nada en cuanto a qué debe hacer él en cada
     * variación"; "el editor líder tampoco debe ver las recomendaciones"): de un encargo de las reglas no le llega a nadie lo
     * que redactó la IA, tampoco en los que ya estaban abiertos. En una variación quedan los textos fijos de BatchTask; en las
     * piezas nuevas, una línea general. Lo que escribe el dueño se ve tal cual.
     */
    public static function withoutAiTexts(array $out, CreativeBatch $b): array
    {
        if ($b->source !== 'rules') {
            return $out;
        }
        $out = array_replace($out, ['goal' => null, 'keep' => null, 'improve' => null, 'concept' => null, 'audience' => null,
            'test_idea' => $b->kind === 'iteration' ? null : $out['test_idea']]);
        $out['pieces'] = array_map(fn (array $p) => array_replace($p, ['change' => null, 'hypothesis' => null]), $out['pieces']);

        return $out;
    }

    /**
     * `.103`: cómo se llama el creativo de un encargo: su nombre en Meta y, si no lo tiene (un creativo viejo que se quedó
     * sin anuncios), su código.
     */
    public static function referenceName(?MetaCreative $c): ?string
    {
        if ($c === null) {
            return null;
        }
        $code = str_contains((string) $c->tracking_id, ':') ? substr((string) $c->tracking_id, strpos((string) $c->tracking_id, ':') + 1) : $c->tracking_id;

        return ($c->label ?: $code ?: $c->creative_code) ?: null;
    }

    /** ¿Alguien lo tiene que revisar? El líder, o el dueño cuando ya llegó a la banca. */
    /**
     * Para quien revisa: si ya vio completa cada pieza y, en una segunda vuelta, lo de la vez pasada (el video de antes y lo que se
     * pidió corregir). "skip": no cambió, ya la vio completa y no tiene nada grave sin decidir: no se revisa otra vez.
     *
     * @return callable(array): array{seen: array, before: ?array, skip: bool}
     */
    private static function round(CreativeBatch $b, CreativeBatchDelivery $pending, array $files): callable
    {
        $seen = PieceViews::of($b);
        $alerts = PieceChecks::alertsOf($b);
        $last = $b->deliveries->first(fn (CreativeBatchDelivery $d) => $d->version < $pending->version);
        $was = collect((array) $last?->pieces)->keyBy('piece_id');
        $fixes = $last ? collect(PieceFailures::present($b, $last, $files, self::angleName($b))['pieces'] ?? [])->keyBy('piece_id') : collect();

        return function (array $p) use ($seen, $alerts, $last, $was, $fixes, $files) {
            $now = $seen($p);
            $old = $was[$p['piece_id'] ?? 0] ?? null;
            $same = $old !== null && PieceFailures::sameFile($old, $p) && (int) ($old['reference_id'] ?? 0) === (int) ($p['reference_id'] ?? 0)
                && (int) ($old['hook_reference_id'] ?? 0) === (int) ($p['hook_reference_id'] ?? 0);
            $fix = $fixes[$p['piece_id'] ?? 0] ?? null;

            return ['seen' => $now, 'before' => $old === null ? null : ['version' => $last->label(), 'same' => $same, 'fix' => $fix,
                'file' => $files[$old['file_id'] ?? 0] ?? null, 'link' => $old['link'] ?? null],
                'skip' => $same && $fix === null && (!$now['needed'] || $now['done']) && !array_filter($alerts($p), fn (array $a) => $a['grave'] && $a['verdict'] === null)];
        };
    }

    /** El líder vio completa una pieza de la entrega que está revisando. */
    public function seen(CreativeBatch $batch, User $actor, int $pieceId, int $pct, bool $byHand): void
    {
        $pending = $batch->deliveries()->where('review', 'pending')->first();
        $this->authorize('review', $actor, $batch, $pending?->editor_id);
        $piece = collect((array) $pending->pieces)->firstWhere('piece_id', $pieceId);
        abort_if($piece === null, 404);
        PieceViews::save($piece, $pct, $byHand);
    }

    private static function reviewing(CreativeBatch $b): bool
    {
        return $b->status === 'review' || ($b->status === 'bank' && $b->owner_review === 'pending');
    }

    public static function angleName(CreativeBatch $b): ?string
    {
        return $b->angle_code ? AdAngle::where('product_id', $b->product_id)->where('code', $b->angle_code)->value('name') : null;
    }

    /** `.99`: qué hay que hacer en el encargo (BatchTask), con lo que ya trae. */
    public static function task(CreativeBatch $b, ?string $angleName): ?array
    {
        return BatchTask::of(['kind' => $b->kind, 'angle_code' => $b->angle_code, 'angle_name' => $angleName,
            // .141: un concepto nuevo con su referencia son "3 piezas nuevas del ángulo …", no "3 variaciones de hook de …"
            'iterates' => $b->iteratesId() ? (self::referenceName($b->reference) ?? 'el ganador') : null,
            'imported' => $b->source === 'imported', 'testing' => $b->testing_round !== null, 'rules' => $b->source === 'rules',
            // el formato que se pidió, no el que se entregó ('style' lo cambia la entrega)
            'pieces' => $b->pieces->map(fn (CreativeBatchPiece $p) => ['test' => $p->test, 'style' => $p->asked_style, 'format' => $p->format])->all()]);
    }

    /**
     * Le agrega a cada pieza ya armada su orden ('order', PieceOrder): qué se pidió, por qué y qué parte del video cambia.
     *
     * @param list<array> $pieces las piezas como las ve la pantalla, en el orden de $b->pieces
     */
    public static function withOrders(array $pieces, CreativeBatch $b, ?string $angleName): array
    {
        $iterates = $b->iteratesId() ? (self::referenceName($b->reference) ?? 'el ganador') : null;
        $orders = $b->pieces->mapWithKeys(fn (CreativeBatchPiece $p) => [$p->id => PieceOrder::of([
            'kind' => $b->kind, 'test' => $p->test, 'rules' => $b->source === 'rules', 'imported' => $b->source === 'imported',
            'iterates' => $iterates, 'angle' => $angleName ?: $b->angle_code, 'asked_style' => $p->asked_style,
            'image' => $p->asked_style === 'imagen' || ($p->format ?: $b->format) === 'image',
            'change' => $p->change, 'test_idea' => $b->test_idea,
        ])])->all();

        return array_map(fn (array $p) => $p + ['order' => $orders[$p['id']] ?? null], $pieces);
    }

    /**
     * `.64`: lo del producto que ve el editor (qué es, para qué sirve, cómo funciona, lo que NO es, la información clave y
     * las fotos) y el buyer persona de su encargo. `.90` (dueño, 2026-11-03: "cada editor debe poder saber de qué trata
     * cada buyer persona, de qué trata cada ángulo, cuál es el mecanismo de acción del producto, cuál es el producto"):
     * también todos los buyer personas y todos los ángulos (con de qué trata cada uno), sin el orden de fuerza, y las
     * fotos del producto. Nunca los aprendizajes ni los precios.
     *
     * @param array<int, array{profile: ?array, personas: list<array>}> $profiles ProductProfiles::many
     * @param array<int, list<array>> $angles TestingPhase::anglesMany
     * @param array<int, list<array>> $photos StoredFile::photosOf
     * @param array<int, list<array>> $strategy `.180`: StoredFile::filesOf(…, 'strategy')
     */
    public static function product(CreativeBatch $b, array $profiles, array $angles = [], array $photos = [], array $strategy = []): array
    {
        $rules = \App\Services\Meta\Products\ProductProfileRules::class;

        return [
            'product_info' => $rules::forEditor($profiles[$b->product_id]['profile'] ?? null),
            'persona' => $rules::personaForEditor($b->persona?->only(array_keys($rules::PERSONA_FIELDS))),
            'personas' => $rules::personasForEditor($profiles[$b->product_id]['personas'] ?? []),
            'angles' => $rules::anglesForEditor($angles[$b->product_id] ?? []),
            'photos' => $photos[$b->product_id] ?? [],
            'strategy' => $strategy[$b->product_id] ?? [],
        ];
    }

    /**
     * Lo de los editores en un encargo, para sus pantallas y para la del dueño: quién lo hace, sus entregas, si se lo
     * devolvieron y lo que puede hacer quien mira.
     *
     * @param array{id: int, role: ?string} $who
     */
    public static function fields(CreativeBatch $b, array $who): array
    {
        $pending = $b->deliveries->firstWhere('review', 'pending');
        $state = ['status' => $b->status, 'editor_id' => $b->editor_id, 'pending_by' => $pending?->editor_id];
        $last = $b->deliveries->first();
        // .90: el archivo de cada pieza de cada entrega (para verlo ahí mismo)
        $files = StoredFile::payloads($b->deliveries->flatMap(fn (CreativeBatchDelivery $d) => array_column((array) $d->pieces, 'file_id'))->all());
        // .92: de qué referencia salió cada pieza (para verla al revisar)
        $refs = ReferenceLibrary::brief($b->deliveries->flatMap(fn (CreativeBatchDelivery $d) => array_merge([], ...array_map(ReferenceProofs::idsOf(...), (array) $d->pieces)))->all(), $who);
        // .148: lo que devolvió el dueño desde la banca, hasta que vuelva a la banca; mientras nadie lo entregue de nuevo, es lo
        // que hay que corregir (si después el líder devuelve la corrección, manda lo que pidió el líder)
        $sent = $b->sent_back_at !== null && in_array($b->status, ['approved', 'production', 'review'], true) ? [
            'note' => $b->sent_back_note, 'pieces' => (array) $b->sent_back_pieces, 'at' => $b->sent_back_at->toIso8601String(),
            'by' => $b->sentBackUser ? self::name($b->sentBackUser) : null,
            'editor_id' => $b->sent_back_editor_id, 'editor' => $b->sentBackEditor ? self::name($b->sentBackEditor) : null,
        ] : null;
        // Lo que avisó el editor de cada pieza, para quien la revisa
        $alerts = self::reviewing($b) && in_array($who['role'], [EditorRules::LEADER, 'Admin'], true) ? PieceChecks::alertsOf($b) : null;
        // Las frases que puede tocar quien la revisa, y lo que hay que corregir de lo devuelto
        $can = array_combine(EditorRules::ACTIONS, array_map(fn ($a) => EditorRules::can($a, $who, $state), EditorRules::ACTIONS));
        $asks = $can['review'] && $pending ? PieceFailures::asks($b, (array) $pending->pieces, $files, self::angleName($b)) : [];
        $round = $can['review'] && $pending ? self::round($b, $pending, $files) : fn () => [];
        // Dónde empieza cada parte del video: quien lo revisa salta a cada una
        $parts = in_array($who['role'], [EditorRules::LEADER, 'Admin'], true) && self::reviewing($b) ? PieceLook::of($b) : null;
        // Los avisos en prueba, aparte: quien revisa dice si acertaron
        $trial = $alerts !== null || ($who['role'] === EditorRules::ADMIN && $b->status === 'bank') ? PieceWatch::trialOf($b) : null;
        // Lo que dijo el líder de cada BOFU: es de la pieza, no de la entrega
        $names = PieceFunnel::names($b->pieces);
        $bofu = $b->pieces->mapWithKeys(fn (CreativeBatchPiece $p) => [$p->id => PieceFunnel::show($p, $names, $who['role'])['bofu'] ?? null]);
        // Y lo que vio la IA en cada archivo entregado, para quien revisa
        $stages = PieceStage::ready() && in_array($who['role'], [EditorRules::LEADER, EditorRules::ADMIN], true)
            ? CreativePieceCheck::whereIn('creative_batch_piece_id', $b->pieces->pluck('id'))->whereNotNull('ai_stage')->get()->keyBy('stored_file_id') : collect();
        // Y si cumple lo que pedía el batch: lo primero que lee quien revisa
        $purposes = in_array($who['role'], [EditorRules::LEADER, EditorRules::ADMIN], true) ? PiecePurpose::of($b) : [];
        // La alarma de la IA es de un archivo: en una entrega de antes, con otro, no sale
        [$alarm, $funnels] = [$b->pieces->pluck('bofu_check_id', 'id'), $b->pieces->pluck('funnel', 'id')];
        $bofuOf = fn (array $p) => ($bofu[$p['piece_id'] ?? 0] ?? null) !== null && ($alarm[$p['piece_id']] ?? null) !== null && $who['role'] !== EditorRules::EDITOR
            && (int) ($stages[(int) ($p['file_id'] ?? 0)] ?? null)?->id !== (int) $alarm[$p['piece_id']] ? null : ($bofu[$p['piece_id'] ?? 0] ?? null);
        $redone = $sent !== null && $b->deliveries->contains(fn (CreativeBatchDelivery $d) => $d->created_at > $b->sent_back_at);

        return [
            'editor_id' => $b->editor_id, 'editor' => $b->editor ? self::name($b->editor) : null,
            'assigned_at' => $b->assigned_at?->toIso8601String(), 'started_at' => $b->started_at?->toIso8601String(),
            'delivered_at' => $b->delivered_at?->toIso8601String(),
            'overdue' => $b->due_date !== null && $b->delivered_at === null && in_array($b->status, ['approved', 'production'], true)
                && $b->due_date->toDateString() < now(config('app.timezone'))->toDateString(),
            'returned' => match (true) {
                $b->status === 'production' && $last?->review === 'returned' => ['version' => $last->label(), 'comment' => $last->comment,
                    'by' => $last->reviewer ? self::name($last->reviewer) : null, 'failures' => PieceFailures::present($b, $last, $files, self::angleName($b))],
                $sent !== null && !$redone && in_array($b->status, ['approved', 'production'], true) => ['version' => $last?->label() ?? 'V01',
                    'comment' => $sent['note'] . ($sent['pieces'] ? "\nPiezas a corregir: " . implode(', ', $sent['pieces']) . '.' : ''), 'by' => $sent['by'] ?? 'el dueño',
                    'failures' => $last ? PieceFailures::present($b, $last, $files, self::angleName($b)) : null],
                default => null,
            },
            'sent_back' => $sent,
            'deliveries' => $b->deliveries->map(fn (CreativeBatchDelivery $d) => [
                'id' => $d->id, 'version' => $d->label(), 'editor' => $d->editor ? self::name($d->editor) : null, 'delivered_at' => $d->created_at?->toIso8601String(),
                'concept' => $d->concept, 'angle' => $d->angle, 'notes' => $d->notes,
                // Si la IA vio una BOFU, vale lo que quedó después de que el líder contestó
                'pieces' => array_map(fn ($p) => (($bofuOf($p)['ai'] ?? false) ? ['funnel' => $funnels[$p['piece_id']] ?? null] : []) + $p + ['file' => $files[$p['file_id'] ?? 0] ?? null, 'reference' => $refs[$p['reference_id'] ?? 0] ?? null,
                    'hook_reference' => $refs[$p['hook_reference_id'] ?? 0] ?? null,
                    'idea_references' => array_values(array_filter(array_map(fn ($id) => $refs[$id] ?? null, (array) ($p['idea_reference_ids'] ?? [])))),
                    'bofu' => $bofuOf($p), 'ai_stage' => PieceStage::show($stages[(int) ($p['file_id'] ?? 0)] ?? null),
                    'purpose' => $purposes[(int) ($p['file_id'] ?? 0)] ?? null,
                    'source_label' => ReferenceLibrary::SOURCES[$p['source'] ?? ''] ?? null,
                    'style_label' => PieceRules::formatLabel($p['style'] ?? null)] + ($alerts ? ['alerts' => $alerts($p)] : []) + ($trial ? ['trial' => $trial($p)] : []) + ($parts ? ['parts' => $parts($p)] : [])
                    + ($d->id === $pending?->id && isset($asks[$p['piece_id'] ?? 0]) ? ['asks' => $asks[$p['piece_id']]] : [])
                    + ($d->id === $pending?->id ? $round($p) : []), (array) $d->pieces), // .133: el formato que eligió
                'review' => $d->review, 'review_label' => self::REVIEWS[$d->review] ?? $d->review, 'reviewed_by' => $d->reviewer ? self::name($d->reviewer) : null,
                'reviewed_at' => $d->reviewed_at?->toIso8601String(), 'comment' => $d->comment,
            ])->values()->all(),
            // .93: el ganador que se itera, para compararlo al revisar y al entregar
            'iteration' => self::iteration($b),
            // .94: la referencia que sugirió el líder al asignar (de la que conviene partir)
            'suggested_reference' => $b->suggested_reference_id ? (ReferenceLibrary::brief([$b->suggested_reference_id])[$b->suggested_reference_id] ?? null) : null,
            'can' => $can,
            // La entrega del líder espera al dueño: se lo dice en vez de esconder el botón sin explicar
            'review_by_owner' => $b->status === 'review' && $pending !== null && $who['role'] === EditorRules::LEADER && (int) $pending->editor_id === $who['id'],
            // .219: lo que dijo el dueño al devolverlo (sus segundos, sus notas y sus notas de voz), lo que le toca a quien mira
            'owner_notes' => OwnerReview::notesFor($b, $who),
        ];
    }

    /**
     * `.93` (dueño: "que se vea la hipótesis que se quiere probar y lo que se le pidió al editor"): la hipótesis del
     * encargo la ve solo el líder, que revisa (sin precios). Los editores de video siguen sin verla (`.63`).
     *
     * @param array{id: int, role: ?string} $who
     * @return array{hypothesis?: ?string}
     */
    public static function hypothesisFor(array $who, ?string $hypothesis): array
    {
        // .219: y el dueño, que revisa lo que llega a la banca
        return in_array($who['role'], [EditorRules::LEADER, 'Admin'], true) ? ['hypothesis' => QueueRules::withoutPrices($hypothesis)] : [];
    }

    /**
     * `.93`: el ganador del que sale una iteración, para ponerlo al lado de lo entregado: su video si está en el sistema
     * (el creativo C0457 es la pieza 457), y si no, su miniatura, sus textos y lo que dice su video. Solo mientras el
     * encargo se hace o se revisa (después no hace falta y no se gasta en buscarlo). `.104` (dueño, 2026-11-05: "con el
     * nombre del anuncio y el ángulo es suficiente… lo busque en nuestro drive antiguo"): si su video no está en el
     * sistema, video_note dice su nombre completo y su ángulo para buscarlo ahí. Nada se pide a Meta. `.141`: en un concepto
     * nuevo es el video de su referencia (lo que ya funciona en ese ángulo), para verlo; no se varía.
     *
     * @return array{code: ?string, angle: ?string, file: ?array, video_note: ?string, creative_id: ?int, missing: ?string, thumbnail: ?string, texts: list<string>, script: ?array}|null
     */
    public static function iteration(CreativeBatch $b): ?array
    {
        // .219: y mientras espera la revisión del dueño en la banca
        if (!$b->reference_creative_id || !(in_array($b->status, ['approved', 'production'], true) || self::reviewing($b))) {
            return null;
        }
        $creative = MetaCreative::find($b->reference_creative_id, ['id', 'label', 'creative_code', 'tracking_id', 'angle_code']);
        if (!$creative) {
            return null;
        }
        $fileId = self::originalFile($creative);
        $file = $fileId ? (StoredFile::payloads([$fileId])[$fileId] ?? null) : null;
        $name = self::referenceName($creative);
        $angle = $creative->angle_code ?: $b->angle_code;
        $ref = self::references([$creative->id])[$creative->id] ?? [];
        $script = \App\Services\Meta\Videos\Scripts::forCreatives([$creative->id])[$creative->id] ?? null;

        return [
            // .103: C0457 si es del sistema; si no, el nombre del anuncio (el código solo, "CRE002", no dice cuál es)
            'code' => preg_match('/^C\d+$/i', (string) $creative->creative_code) ? $creative->creative_code : $name,
            'angle' => $angle,
            'file' => $file,
            // Dónde empieza cada parte del original, si el que lo hizo las marcó
            'parts' => PieceLook::ofFile($fileId),
            'video_note' => $file ? null : self::driveNote($name, $angle, self::whereInMeta($creative->id)),
            // Para subirlo una sola vez, o lo que contó quien no lo encontró
            'creative_id' => HookSource::ready() ? $creative->id : null,
            'missing' => HookSource::ready() && $file === null && $b->original_missing_at !== null ? (string) $b->original_missing_reason : null,
            'thumbnail' => $ref['thumbnail'] ?? null,
            'texts' => QueueRules::withoutPricesIn($ref['texts'] ?? []),
            'script' => QueueRules::withoutPricesIn($script),
        ];
    }

    /** El archivo de un creativo ganador, si está en el sistema: el de su pieza (C0457 es la 457) o el que subió quien lo está editando. */
    public static function originalFile(MetaCreative $creative): ?int
    {
        $fileId = preg_match('/^C(\d+)$/i', (string) $creative->creative_code, $m) ? CreativeBatchPiece::where('number', (int) $m[1])->value('file_id') : null;

        return $fileId ?: HookSource::original($creative->id);
    }

    /**
     * `.150` (el editor, 2026-11-16: "de comprimax, no me sale qué creativo es"): «CRE001» solo no dice cuál es en el Drive
     * antiguo (hay uno en cada batch). Dónde está en Meta: el anuncio, su conjunto de anuncios (que dice el batch y el
     * ángulo) y la ciudad; hasta 3, los más nuevos primero. Sin el nombre de la campaña (lleva el CPA: el editor no ve montos).
     *
     * @return list<array{ad: ?string, adset: ?string, city: ?string}>
     */
    private static function whereInMeta(int $creativeId): array
    {
        return DB::table('meta_ads as a')
            ->leftJoin('meta_adsets as s', 's.meta_id', '=', 'a.adset_meta_id')
            ->leftJoin('meta_campaigns as k', 'k.meta_id', '=', 'a.campaign_meta_id')
            ->leftJoin('cities as ci', 'ci.id', '=', 'k.city_id')
            ->where('a.meta_creative_ref_id', $creativeId)->orderByDesc('a.created_time')->orderByDesc('a.id')
            ->get(['a.name as ad', 's.name as adset', 'ci.name as city'])
            ->map(fn ($r) => ['ad' => QueueRules::withoutPrices($r->ad), 'adset' => QueueRules::withoutPrices($r->adset), 'city' => $r->city])
            ->unique(fn ($w) => implode('|', $w))->take(3)->values()->all();
    }

    /** `.104`: dónde buscar el video del ganador que no está en el sistema. `.150`: con dónde está en Meta, si se sabe. */
    private static function driveNote(?string $name, ?string $angle, array $where): string
    {
        if ($where === []) {
            return 'Su video no está en el sistema: búscalo en el Drive antiguo como «' . ($name ?? 'el ganador') . '»' . ($angle ? " (ángulo {$angle})" : '') . '.';
        }
        $lines = array_map(fn ($w) => implode(' · ', array_filter(['Anuncio: «' . ($w['ad'] ?? $name ?? 'sin nombre') . '»',
            $w['adset'] ? "Conjunto de anuncios: «{$w['adset']}»" : null, $w['city'] ? "Ciudad: {$w['city']}" : null])), $where);

        return "Su video no está en el sistema: búscalo en el Drive antiguo. En Meta está así:\n" . implode("\n", $lines) . ($angle ? "\nÁngulo: {$angle}" : '');
    }

    /** El estado de cada encargo para contar lo pendiente (EditorRules::pending). */
    public static function states(Collection $batches): array
    {
        return $batches->map(fn (CreativeBatch $b) => ['status' => $b->status, 'editor_id' => $b->editor_id,
            'pending_by' => $b->deliveries->firstWhere('review', 'pending')?->editor_id])->all();
    }

    /**
     * En el orden de la cola: por estado, después la posición. `.139`: con las etiquetas de los productos ($ranks), lo de los
     * Buenos antes que lo de los Regulares en el mismo estado.
     *
     * @param array<int, int> $ranks producto => ProductWorth::rank
     */
    public static function sorted(Collection $batches, array $ranks = []): Collection
    {
        return $batches->sortBy(fn ($b) => [array_search($b->status, array_keys(QueueRules::STATUSES), true), $ranks[$b->product_id] ?? ProductWorth::rank(null),
            $b->position ?? PHP_INT_MAX, $b->id])->values();
    }

    /** La miniatura y hasta dos textos del creativo de referencia, del anuncio más nuevo que lo usa. */
    private static function references(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        $ads = DB::table('meta_ads')->whereIn('meta_creative_ref_id', $ids)->orderByDesc('created_time')
            ->get(['meta_creative_ref_id', 'thumbnail_url', 'image_url', 'ad_title', 'ad_body']);
        foreach ($ads->groupBy('meta_creative_ref_id') as $id => $rows) {
            $pic = $rows->first(fn ($a) => $a->image_url || $a->thumbnail_url);
            $out[$id] = [
                'thumbnail' => $pic ? ($pic->image_url ?: $pic->thumbnail_url) : null,
                'texts' => $rows->map(fn ($a) => implode(' — ', array_filter([trim((string) $a->ad_title), mb_strimwidth(trim((string) $a->ad_body), 0, 400, '…')])))
                    ->filter()->unique()->take(2)->values()->all(),
            ];
        }

        return $out;
    }

    /** Si no puede, por qué: no es suyo (403) o el encargo está en otro estado (422). */
    private function authorize(string $action, User $actor, CreativeBatch $batch, ?int $pendingBy = null): void
    {
        $who = self::who($actor);
        $state = ['status' => $batch->status, 'editor_id' => $batch->editor_id, 'pending_by' => $pendingBy];
        if (EditorRules::can($action, $who, $state)) {
            return;
        }
        $deny = fn (string $message) => new HttpResponseException(response()->json(['status' => false, 'message' => $message], 403));
        if (in_array($action, ['assign', 'review'], true) && !in_array($who['role'], [EditorRules::ADMIN, EditorRules::LEADER], true)) {
            throw $deny('Eso lo hace el editor líder.');
        }
        if (!EditorRules::canSee($who, $state) || in_array($action, ['start', 'deliver'], true) && (int) $batch->editor_id !== $who['id']) {
            throw $deny('Este encargo no está asignado a ti.');
        }
        if ($action === 'review' && $pendingBy !== null && $pendingBy === $who['id']) {
            throw $deny(EditorRules::ownReviewMessage());
        }
        $verbs = ['assign' => 'asignar', 'start' => 'empezar', 'deliver' => 'entregar', 'review' => 'revisar'];
        throw ValidationException::withMessages(['status' => 'Este encargo está "' . (QueueRules::STATUSES[$batch->status] ?? $batch->status)
            . '": ahora no se puede ' . $verbs[$action] . '.']);
    }

    public static function name(User $u): string
    {
        return trim($u->names . ' ' . ($u->surnames ?? ''));
    }
}

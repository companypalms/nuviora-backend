<?php

namespace App\Services\Meta\Queue;

use App\Jobs\JudgePiecePurpose;
use App\Models\CreativeBatch;
use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Models\CreativeReference;
use App\Models\MetaCreative;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Meta\Decisions\DecisionSettings;

/**
 * ¿El creativo cumple lo que pedía su batch? (dueño, 24/12/2026: "lo más importante es que la IA se asegure también de que se esté cumpliendo
 * con el propósito del batch"). Es lo primero que lee quien revisa: «Cumple», «No cumple» o «No se pudo saber».
 *
 * Aquí están las reglas: qué se comprueba según lo que se pidió (PieceOrder) y cómo se decide. La IA (PurposeReviewer) solo contesta cada
 * punto; el texto que se lee es fijo. Empieza EN PRUEBA, como todos los avisos: «No cumple» no frena nada hasta que el dueño lo decida.
 */
final class PiecePurpose
{
    /** El aviso que sale de un «No cumple» (PieceAlertCatalog), y quién lo encuentra. */
    public const CODE = 'no_cumple';

    public const ORIGIN = 'purpose';

    /** Lo que se mira de paso en la misma llamada (details): no decide si cumple. */
    public const COMPARE = 'compare';

    /** Cuánto puede cambiar lo que dura frente a su referencia: menos que esto no se avisa. */
    private const LENGTH = ['part' => 0.3, 'seconds' => 5.0];

    /** Con menos seguridad que esto, no se sabe. */
    public const SURE = 0.7;

    /** Lo que se espera antes de mirar un borrador: mientras elige, cambia de idea. */
    private const DELAY = 30;

    /** En un regalo no siempre hay un problema (dueño, 29/12/2026: "varia mucho"). */
    private const GIFT = 'Si el anuncio es para regalar, vale igual lo que quiere sentir quien lo da o quien lo recibe.';

    private const HOOKS = ['hook', 'fatigue', 'winner_hook'];

    /** Lo que falta para poder comparar, como lo lee quien revisa. */
    private const MISSING = ['original' => 'El original no está en el sistema.', 'reference' => 'El video de la referencia no está en el sistema.', 'hook' => 'El video validado del hook no está en el sistema.'];

    public static function ready(): bool
    {
        return PieceWatch::ready() && SchemaMemo::has('creative_piece_checks', 'ai_purpose_answer_at') && PieceReading::ready();
    }

    /** Además tiene que estar encendida la IA que mira los creativos. */
    public static function on(): bool
    {
        return self::ready() && (new DecisionSettings())->get()['piece_ai_purpose'] && PieceReviewer::on();
    }

    /**
     * Qué se comprueba según lo que se pidió. PHP puro. "ask": lo que se le pregunta a la IA; "ok" y "miss": lo que lee quien revisa;
     * "needs": sin eso no se puede saber.
     *
     * @param array{iterates: bool, image: bool, idea?: ?string, angle?: ?string, format?: ?string, note?: ?string, reference?: bool, hook?: bool} $f
     * @return array<string, array{ask: string, ok: string, miss: string, needs: ?string}>
     */
    public static function points(string $key, array $f): array
    {
        $image = $f['image'];
        $p = fn (string $ask, string $ok, string $miss, ?string $needs = null) => ['ask' => $ask, 'ok' => $ok, 'miss' => $miss, 'needs' => $needs];
        $angle = $f['angle'] ?? null;
        $out = [];
        if ($f['iterates']) {
            $out = match (true) {
                in_array($key, self::HOOKS, true) => ['hook_otro' => $image
                        ? $p('Lo primero que se ve y se lee es otro que en el original, no el mismo con un detalle cambiado.', 'Lo primero que se ve es otro', 'Lo primero que se ve es lo mismo del original', 'original')
                        : $p('El hook (los primeros 3 segundos) es otro que el del original: se ve o se dice otra cosa. El mismo hook con un detalle cambiado no cumple.', 'El hook es otro', 'El hook es el mismo del original', 'original')]
                    + (($f['hook'] ?? false) ? ['hook_validado' => $p('El hook usa la misma idea que el hook del VIDEO VALIDADO. Se vale que cambien el producto, la persona y las palabras.', 'El hook sale del video validado', 'El hook no sale del video validado que eligió', 'hook')] : [])
                    + ['resto_igual' => $image
                        ? $p('Lo demás de la imagen sigue igual que en el original.', 'Lo demás sigue igual', 'Cambió algo que tenía que quedar igual', 'original')
                        : $p('Del segundo 3 en adelante sigue igual que el original: las mismas escenas y el mismo mensaje. Un cambio chico para empalmar el hook sí cumple.', 'Lo demás sigue igual', 'Después del hook cambió algo que tenía que quedar igual', 'original')],
                in_array($key, ['after_hook', 'middle'], true) => [
                    'medio_otro' => $p('Lo que va después del hook y antes del llamado a comprar cambió de verdad frente al original.', 'El medio cambió', 'El medio sigue igual que el del original', 'original'),
                    'medio_dinamico' => $p('Esa parte es más dinámica que la del original: pasan cosas nuevas más seguido. Si es igual de lenta o más lenta, no cumple.', 'El medio es más dinámico', 'El medio no quedó más dinámico que el del original', 'original'),
                    'medio_explica' => $p('Esa parte explica mejor que el original por qué el producto soluciona ese dolor: hace sentir el dolor o el alivio, y dice por qué funciona con lo que está en la ficha.', 'Explica mejor por qué el producto lo soluciona', 'No explica mejor por qué el producto lo soluciona', 'original'),
                    // En «Mejorar el hold rate» se pidió cambiar todo después del hook: el cierre también puede ser otro
                    'resto_igual' => $key === 'middle' ? $p('El hook (los primeros 3 segundos) y el llamado a comprar siguen iguales que en el original.', 'El inicio y el cierre siguen iguales', 'Cambió el inicio o el cierre, y tenían que quedar iguales', 'original')
                        : $p('El hook (los primeros 3 segundos) sigue igual que en el original.', 'El hook sigue igual', 'Cambió el hook, y tenía que quedar igual', 'original')],
                in_array($key, ['close', 'click'], true) => [
                    'cierre_otro' => $p('El llamado a comprar es otro que el del original.', 'El llamado a comprar es otro', 'El llamado a comprar es el mismo del original', 'original'),
                    'cierre_claro' => $p('Quien lo ve por primera vez entiende qué tiene que hacer para comprar.', 'Se entiende qué hay que hacer', 'No se entiende qué hay que hacer para comprar'),
                    'resto_igual' => $p('Todo lo que va antes del llamado a comprar sigue igual que en el original.', 'Lo de antes sigue igual', 'Antes del cierre cambió algo que tenía que quedar igual', 'original')],
                $key === 'format' => (($f['format'] ?? null) ? ['formato' => $p("Es {$f['format']}.", "Es {$f['format']}", "No es {$f['format']}")] : [])
                    + ['esencia' => $p('Mantiene la esencia del original: el mismo problema y el mismo mensaje. NO compares las escenas, los segundos, la duración ni las personas: tienen que cambiar.', 'Mantiene la esencia del original', 'Perdió la esencia del original', 'original')],
                default => ['cambio' => $p('Cambia algo de verdad frente al original.', 'Cambia algo frente al original', 'Es igual al original', 'original'),
                    'esencia' => $p('Sigue siendo una variación del original: el mismo problema y el mismo mensaje.', 'Mantiene la esencia del original', 'Ya no es una variación del original', 'original')],
            };
        } else {
            if ($f['idea'] ?? null) {
                $out['idea'] = $p("Se nota la idea que quería traer: «{$f['idea']}».", 'Se nota la idea que quería traer', 'No se nota la idea que quería traer');
            } elseif (($f['reference'] ?? false) && $key !== 'top_funnel') {
                $out['parecido'] = $p('Sigue a su REFERENCIA ganadora: la misma idea, contada de la misma forma y en el mismo orden. Se vale que cambien el producto, la persona, las palabras y lo que haga falta para hablar de nuestro ángulo: si la referencia habla de otro problema, llevarla a nuestro ángulo es lo correcto.', 'Sigue a su referencia', 'No se parece a su referencia', 'reference');
            }
            if ($key === 'top_funnel') {
                // Tardar en mostrarlo no es no cumplir (dueño, 29/12/2026: "me parecio bastante bueno, aunque si tarda un poco"): eso va en details()
                $out['muestra_problema'] = $p('Muestra el problema' . ($image ? '. ' : ', aunque no sea al principio: si sale tarde, también cumple. ') . self::GIFT, 'Muestra el problema', 'No muestra el problema');
                $out['sin_conocer'] = $p('Lo entiende alguien que nunca oyó hablar del producto ni sabía que tenía ese problema.', 'Se entiende sin conocer el producto', 'No se entiende si no conoces el producto');
            } elseif ($angle) {
                $out['angulo'] = $p("Ataca nuestro ángulo ({$angle}) de manera directa: es la idea principal, y se ve o se dice desde el principio. Si solo lo menciona de pasada, o la mayor parte habla de otro problema, no cumple.", 'Ataca el ángulo de manera directa', 'No ataca el ángulo de manera directa');
            }
            if ($key !== 'top_funnel' && !($f['idea'] ?? null)) {
                $out['se_entiende'] = $p('Se entiende: quien lo ve por primera vez puede decir qué problema es, qué producto es y para qué sirve.', 'Se entiende', $image ? 'No se entiende qué problema es, qué producto es o para qué sirve' : 'Quien lo ve por primera vez no entiende el problema, el producto o para qué sirve');
            }
        }
        if ($f['note'] ?? null) {
            $out['nota'] = $p("Hace lo que se escribió en el encargo: «{$f['note']}».", 'Hace lo que se escribió en el encargo', 'No hace lo que se escribió en el encargo');
        }

        return $out;
    }

    /**
     * Lo que además se mira al comparar, según lo que se pidió. Un «no» es un aviso en ámbar (la clave es su código en PieceAlertCatalog): no
     * cambia si cumple o no. PHP puro.
     *
     * @param array $f points()
     * @return array<string, array{ask: string, needs: ?string}>
     */
    public static function details(string $key, array $f): array
    {
        if ($f['image']) {
            return [];
        }
        $p = fn (string $ask, ?string $needs = null) => ['ask' => $ask, 'needs' => $needs];

        return match (true) {
            $f['iterates'] && in_array($key, self::HOOKS, true) => ['hook_no_conecta' => $p('El hook conecta con lo que viene después: quien lo ve no siente que empezó otro video.')],
            $f['iterates'] && in_array($key, ['after_hook', 'middle'], true) => [
                'sin_emocion' => $p('Hace sentir el dolor o el alivio: se ve o se dice cómo le afecta el día, o cómo cambia después.'),
                'sin_logica' => $p('Dice por qué funciona: qué hace el producto y cómo eso resuelve ese dolor, con lo que está en la ficha.')],
            $f['iterates'] && $key === 'format' => ['sin_elementos' => $p('Se reconoce algo del ORIGINAL: un objeto, una escena, una frase o una situación parecida.', 'original')],
            !$f['iterates'] && $key === 'top_funnel' => ['tarda_problema' => $p('Empieza por el problema, no por el producto: sale en los primeros segundos. ' . self::GIFT . ' En "from" y "to", dónde sale por primera vez. Si no sale nunca, contesta null.')],
            !$f['iterates'] && ($f['reference'] ?? false) && !($f['idea'] ?? null) => [
                'otro_orden' => $p('Las escenas van en el mismo orden que en la REFERENCIA. Una escena de más o de menos no importa.', 'reference'),
                'dice_otra_cosa' => $p('Lo que se dice sigue lo que se dice en la REFERENCIA, idea por idea. Se vale que cambien las palabras, el producto y lo que haga falta para hablar de nuestro ángulo. Si en la referencia nadie habla, contesta null.', 'reference')],
            default => [],
        };
    }

    /** ¿Dura muy distinto que su referencia? @return ?array{n: float, ref: float} */
    public static function length(float $new, float $reference): ?array
    {
        $diff = abs($new - $reference);

        return $new > 0 && $reference > 0 && $diff >= self::LENGTH['seconds'] && $diff > $reference * self::LENGTH['part'] ? ['n' => round($new), 'ref' => round($reference)] : null;
    }

    /**
     * Lo que se va a comprobar de un archivo, y con qué. "ready": ya eligió todo lo que hace falta. "token": si cambia, hay que mirarlo otra vez.
     *
     * @return array{key: string, title: string, points: array<string, array>, details: array<string, array>, sources: array<string, ?int>, ready: bool, token: string}|null null: no se le pidió nada (un batch cargado)
     */
    public static function plan(CreativeBatch $b, CreativePieceCheck $check): ?array
    {
        $order = array_column(EditorWork::withOrders([['id' => (int) $check->creative_batch_piece_id]], $b, $angle = EditorWork::angleName($b)), 'order', 'id')[$check->creative_batch_piece_id] ?? null;
        if ($order === null) {
            return null;
        }
        $a = (array) $check->answers;
        $iterates = $b->iteratesId() !== null;
        $idea = !$iterates && ($a['source'] ?? null) === PieceIdea::SOURCE;
        $reference = $iterates || $idea ? 0 : (int) ($a['reference_id'] ?? 0);
        $hook = $iterates && in_array($order['key'], self::HOOKS, true) ? (int) ($a['hook_reference_id'] ?? 0) : 0;
        $facts = ['iterates' => $iterates, 'image' => $check->kind === 'image', 'idea' => $idea ? QueueRules::withoutPrices($a['idea_why'] ?? null) : null, 'angle' => $angle ?: $b->angle_code,
            'format' => PieceOrder::styleName($b->pieces->firstWhere('id', $check->creative_batch_piece_id)?->asked_style), 'note' => $order['note'], 'reference' => $reference > 0, 'hook' => $hook > 0];
        [$points, $details] = [self::points($order['key'], $facts), self::details($order['key'], $facts)];
        $sources = [];
        foreach (array_unique(array_filter(array_column($points, 'needs'))) as $name) {
            $sources[$name] = self::file($name === 'original' ? self::original($b) : CreativeReference::find($name === 'hook' ? $hook : $reference)?->file_id);
        }
        $ready = match (true) {
            $iterates => $hook > 0 || !in_array($order['key'], self::HOOKS, true),
            $idea => trim((string) ($a['idea_why'] ?? '')) !== '',
            default => $reference > 0 || ($a['source'] ?? null) === 'own',
        };

        return ['key' => $order['key'], 'title' => $order['title'], 'points' => $points, 'details' => $details, 'sources' => $sources, 'ready' => $ready,
            'token' => substr(sha1((string) json_encode([array_column($points, 'ask'), array_column($details, 'ask'), $sources])), 0, 16)];
    }

    private static function original(CreativeBatch $b): ?int
    {
        $creative = MetaCreative::find($b->iteratesId(), ['id', 'creative_code']);

        return $creative ? EditorWork::originalFile($creative) : null;
    }

    /** Un archivo que se pueda mirar. */
    private static function file(?int $id): ?int
    {
        $f = $id ? StoredFile::where('status', 'ready')->find($id) : null;

        return $f !== null && $f->size <= PieceMeasurer::MAX_BYTES && preg_match('#^(video|image)/#', (string) $f->mime) ? $f->id : null;
    }

    /** Que la IA lo mire, si ya se sabe con qué compararlo. Se puede llamar las veces que sea: lo que ya se miró no se paga otra vez. */
    public static function start(CreativePieceCheck $check): void
    {
        if (!$check->stored_file_id || !in_array($check->kind, ['video', 'image'], true) || !self::on()) {
            return;
        }
        $b = self::batch($check);
        $plan = $b ? self::plan($b, $check) : null;
        $delivered = $check->delivered_at !== null;
        if ($plan === null || $plan['points'] === [] || (!$plan['ready'] && !$delivered)) {
            return;
        }
        if (($check->ai_purpose_data['with'] ?? null) === $plan['token'] && in_array($check->ai_purpose_status, ['pending', 'done'], true)) {
            return;
        }
        $check->forceFill(['ai_purpose_status' => 'pending', 'ai_purpose' => null, 'ai_purpose_data' => ['with' => $plan['token']], 'ai_purpose_answer' => null, 'ai_purpose_answer_by' => null, 'ai_purpose_answer_at' => null])->save();
        JudgePiecePurpose::dispatch($check->id, $plan['token'])->onConnection(PieceWatch::CONNECTION)->onQueue(PieceWatch::AI_QUEUE)->delay($delivered ? 0 : self::DELAY);
    }

    public static function batch(CreativePieceCheck $check): ?CreativeBatch
    {
        return CreativeBatch::with(['pieces', 'reference', 'persona', 'product'])->whereHas('pieces', fn ($q) => $q->whereKey($check->creative_batch_piece_id))->first();
    }

    /** Por qué no se mira (null: se mira). Lo que ya se entregó se mira aunque haya cambiado muchas veces. */
    public static function limit(CreativePieceCheck $check): ?string
    {
        $month = PieceReviewer::month();
        if ($month['usd'] >= $month['max']) {
            return 'month';
        }
        $runs = $check->delivered_at !== null ? 0 : CreativePieceCheck::where('creative_batch_piece_id', $check->creative_batch_piece_id)->whereNotNull('ai_purpose_usage')->pluck('ai_purpose_usage')->sum(fn ($u) => (int) ($u['runs'] ?? 0));

        return $runs >= PieceReviewer::PER_PIECE ? 'piece' : null;
    }

    /**
     * Lo que contestó la IA en cada punto, comprobado: un punto o un segundo inventado no pasa, y sin seguridad no se sabe.
     *
     * @return array<string, array{ok: ?bool, from: ?float, to: ?float, evidence: string}> solo los puntos que contestó
     */
    public static function clean(array $rows, array $points, float $seconds): array
    {
        $out = [];
        foreach ($rows as $r) {
            $key = $r['key'] ?? null;
            if (!isset($points[$key]) || isset($out[$key])) {
                continue;
            }
            $ok = (float) ($r['sure'] ?? 0) < self::SURE ? null : (['yes' => true, 'no' => false][$r['value'] ?? ''] ?? null);
            $from = (float) ($r['from'] ?? 0);
            $where = $seconds > 0 && $from >= 0 && $from < $seconds;
            $seen = trim((string) ($r['evidence'] ?? ''));
            $out[$key] = ['ok' => $ok, 'from' => $where ? round($from, 1) : null, 'to' => $where ? round(max($from, min((float) ($r['to'] ?? $from), $seconds)), 1) : null,
                // Lo lee el líder, que no ve precios
                'evidence' => $seen === '' ? '' : mb_substr(QueueRules::withoutPrices($seen) ?? 'Ahí se habla del precio', 0, 300)];
        }

        return $out;
    }

    /**
     * «Cumple» solo si cumple todo; «No cumple» si falla algo; si algo no se pudo comprobar, no se sabe.
     *
     * @param array<string, array> $answers clean()
     * @param list<string> $gone las fuentes que no están en el sistema
     * @return array{value: string, points: list<array>, why: list<string>}
     */
    public static function decide(array $points, array $answers, array $gone = []): array
    {
        $rows = [];
        foreach ($points as $key => $p) {
            $a = in_array($p['needs'], $gone, true) ? null : ($answers[$key] ?? null);
            $rows[] = ['key' => $key, 'ok' => $a['ok'] ?? null, 'text' => ($a['ok'] ?? null) === false ? $p['miss'] : $p['ok'], 'from' => $a['from'] ?? null, 'to' => $a['to'] ?? null, 'evidence' => $a['evidence'] ?? '', 'gone' => in_array($p['needs'], $gone, true)];
        }
        $value = match (true) {
            in_array(false, array_column($rows, 'ok'), true) => 'no',
            in_array(null, array_column($rows, 'ok'), true) => 'unknown',
            default => 'yes',
        };
        $why = array_values(array_intersect_key(self::MISSING, array_flip($gone)));
        if ($value === 'unknown' && $why === []) {
            $why = ['La IA no está segura.'];
        }

        return ['value' => $value, 'points' => $rows, 'why' => $why];
    }

    /** El aviso de un «No cumple», listo para PieceWatch::record. */
    public static function alert(array $seen): array
    {
        $bad = array_values(array_filter($seen['points'], fn (array $p) => $p['ok'] === false));
        if ($bad === []) {
            return [];
        }

        return [['code' => self::CODE, 'data' => ['miss' => array_column($bad, 'text')], 'evidence' => implode(' ', array_filter(array_map(fn (array $p) => rtrim($p['evidence'], ' .') === '' ? '' : rtrim($p['evidence'], ' .') . '.', $bad))),
            'spans' => array_values(array_map(fn (array $p) => ['from' => $p['from'], 'to' => $p['to']], array_filter($bad, fn (array $p) => $p['from'] !== null)))]];
    }

    /** Lo que se ve de cada archivo, por archivo. Solo para quien revisa. @return array<int, array> */
    public static function of(CreativeBatch $b): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = CreativePieceCheck::whereIn('creative_batch_piece_id', $b->pieces->pluck('id'))->whereNotNull('ai_purpose_status')->whereNotNull('stored_file_id')->get()->keyBy('stored_file_id');
        if ($rows->isEmpty()) {
            return [];
        }
        $alerts = CreativePieceAlert::whereIn('check_id', $rows->pluck('id'))->where('code', self::CODE)->where('shown_to', '!=', 'leader')->pluck('check_id')->flip();
        $asking = self::judged() < PieceWatch::TRIAL;

        return $rows->map(fn (CreativePieceCheck $c) => self::show($c, isset($alerts[$c->id]), $asking))->filter()->all();
    }

    /**
     * @param bool $decided ya sale como un aviso grave: ahí se decide
     * @return array{id: int, value: string, points: list<array>, why: list<string>, answer: ?string, ask: bool}|null value: pending, yes, no o unknown
     */
    private static function show(CreativePieceCheck $c, bool $decided, bool $asking): ?array
    {
        $d = (array) $c->ai_purpose_data;
        $base = ['id' => $c->id, 'points' => [], 'why' => [], 'answer' => null, 'ask' => false];
        // Se cortó sin avisar: a la hora ya no se espera
        $stuck = $c->ai_purpose_status === 'pending' && $c->updated_at?->lt(now()->subHour());

        return match (true) {
            $c->ai_purpose_status === 'pending' && !$stuck => ['value' => 'pending'] + $base,
            $c->ai_purpose_status === 'skipped' && ($d['why'] ?? null) === 'off' => null,
            $c->ai_purpose_status !== 'done' => ['value' => 'unknown', 'why' => [match ($d['why'] ?? null) {
                'month' => 'Ya se llegó al tope de la IA de este mes.', 'long' => 'El archivo es muy grande para mirarlo.', default => 'La IA no pudo mirarlo.',
            }]] + $base,
            default => ['value' => $c->ai_purpose, 'points' => array_map(fn (array $p) => array_diff_key($p, ['key' => 1]), $d['points'] ?? []), 'why' => $d['whys'] ?? [], 'answer' => $c->ai_purpose_answer,
                'ask' => $c->ai_purpose !== 'unknown' && !$decided && ($asking || $c->ai_purpose_answer !== null)] + $base,
        };
    }

    /** En prueba: «Acertó» o «Se equivocó», en lo que cumple y en lo que no. */
    public static function judge(CreativePieceCheck $c, User $by, bool $hit): void
    {
        abort_unless($c->ai_purpose_status === 'done' && in_array($c->ai_purpose, ['yes', 'no'], true), 404);
        $c->forceFill(['ai_purpose_answer' => $hit ? 'hit' : 'wrong', 'ai_purpose_answer_by' => $by->id, 'ai_purpose_answer_at' => now()])->save();
        CreativePieceAlert::where(['check_id' => $c->id, 'code' => self::CODE, 'shown_to' => 'leader'])->update(['verdict' => $hit ? 'hit' : 'ai_wrong', 'verdict_by' => $by->id, 'verdict_at' => now()]);
    }

    /** Los creativos ya juzgados. */
    public static function judged(): int
    {
        return self::ready() ? CreativePieceCheck::whereNotNull('ai_purpose_answer')->count() : 0;
    }

    /** @return array{hits: int, wrong: int, trial: int} */
    public static function stats(): array
    {
        $by = self::ready() ? CreativePieceCheck::whereNotNull('ai_purpose_answer')->selectRaw('ai_purpose_answer as a, count(*) as n')->groupBy('ai_purpose_answer')->pluck('n', 'a') : [];

        return ['hits' => (int) ($by['hit'] ?? 0), 'wrong' => (int) ($by['wrong'] ?? 0), 'trial' => PieceWatch::TRIAL];
    }

    /** El mismo archivo, con lo mismo para comparar: vale lo que ya se vio. */
    public static function same(CreativePieceCheck $check, string $token): ?CreativePieceCheck
    {
        return CreativePieceCheck::where('creative_batch_piece_id', $check->creative_batch_piece_id)->where('id', '!=', $check->id)->where('file_hash', $check->file_hash)->where('ai_purpose_status', 'done')
            ->latest('id')->get()->first(fn (CreativePieceCheck $c) => ($c->ai_purpose_data['with'] ?? null) === $token);
    }
}

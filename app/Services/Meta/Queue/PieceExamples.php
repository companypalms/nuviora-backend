<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\CreativePointExample;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Files\StoredFileRules;
use App\Services\Files\Uploads;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Los ejemplos de cada punto (dueño, 22/12/2026, paso 13 de PLAN-CALIDAD-DE-CREATIVOS): uno «Así sí» y uno «Así no», con su línea. Empiezan
 * como dibujos (los hace la pantalla); un pedazo de una pieza de verdad los reemplaza. Lo que propone el líder espera el sí del dueño.
 * Al editor le llegan sin el nombre del archivo y sin decir de quién son.
 */
final class PieceExamples
{
    /** Lo más largo que dura un pedazo de video. */
    public const MAX_SECONDS = 15;

    public const CAPTION_MAX = 160;

    /** Lo que solo existe en un video o solo en una imagen; lo demás, en los dos. */
    private const ONLY = ['hook' => 'video', 'convence' => 'video', 'aida' => 'video', 'tomas' => 'video', 'ritmo' => 'video', 'subtitulos' => 'video', 'voz' => 'video', 'musica' => 'video',
        'legible' => 'image', 'limpia' => 'image'];

    /** @var array<string, array{0: string, 1: string}> punto => la línea de «Así sí» y la de «Así no» */
    public const LINES = [
        'orden' => ['Cambia solo lo que se pidió. Lo demás queda igual.', 'Cambia también otras partes: ya no se sabe qué funcionó.'],
        'hook' => ['En los primeros 3 segundos pasa algo que te detiene.', 'Empieza con un saludo o un logo, y la gente sigue de largo.'],
        'angulo' => ['Todo habla de una sola idea.', 'Salta de un tema a otro: no se sabe de qué habla.'],
        'producto' => ['Es nuestro producto, igual al de las fotos.', 'Es uno parecido, con otro color o con otra forma.'],
        'informacion' => ['Dice solo lo que está en la ficha.', 'Promete algo que el producto no hace.'],
        'convence' => ['Habla con ganas y dice qué gana el cliente.', 'La voz suena leída y solo describe.'],
        'aida' => ['Tiene las 4 partes: atención, interés, deseo y llamado.', 'Se acaba sin decirle a la gente qué hacer.'],
        'ajeno' => ['La toma está limpia: sin logos y sin precios.', 'Quedó el logo de otra cuenta en la esquina.'],
        'tomas' => ['La toma muestra el problema, el uso o el resultado.', 'Una toma bonita que serviría para cualquier producto.'],
        'ritmo' => ['Algo cambia antes de los 3 segundos.', 'La misma toma se queda 6 segundos.'],
        'subtitulos' => ['Se lee todo lo que se dice, con sus acentos.', 'Faltan palabras o se salen del borde.'],
        'voz' => ['Una frase sigue a la otra, sin silencios.', 'Queda un hueco callado entre dos frases.'],
        'musica' => ['La música va por debajo: la voz se entiende.', 'La música tapa la voz.'],
        'legible' => ['La letra es grande: se lee sin acercarse.', 'La letra es chiquita: en el celular no se lee.'],
        'limpia' => ['Manos, caras y letras se ven normales.', 'Hay una mano rara o letras que no dicen nada.'],
        'origen' => ['El original sigue activo y muchos anuncios lo usan.', 'Decía que era un ganador, y al abrirlo no lo era.'],
    ];

    public static function ready(): bool
    {
        return Schema::hasTable('creative_point_examples');
    }

    /** ¿Ese punto existe en un video, o en una imagen? */
    public static function applies(string $point, string $kind): bool
    {
        return isset(self::LINES[$point]) && (self::ONLY[$point] ?? $kind) === $kind;
    }

    /**
     * Un punto con sus dos ejemplos. "clip" vacío: la pantalla hace el dibujo.
     *
     * @return array{point: string, name: string, kind: string, good: array{caption: string, clip: ?array}, bad: array{caption: string, clip: ?array}}
     */
    public static function of(string $point, string $kind): array
    {
        $rows = self::ready() ? CreativePointExample::where(['point' => $point, 'kind' => $kind])->whereNotNull('approved_at')->whereNull('archived_at')->orderBy('approved_at')->orderBy('id')->get()->keyBy('side') : collect();
        $files = StoredFile::payloads($rows->pluck('stored_file_id')->all());
        $side = function (string $side, string $line) use ($rows, $files) {
            $e = $rows->get($side);
            $clip = $e ? self::clip($e, $files[$e->stored_file_id] ?? null) : null;

            return ['caption' => $clip !== null && $e->caption ? $e->caption : $line, 'clip' => $clip];
        };

        return ['point' => $point, 'name' => PieceCatalog::NAMES[$point] ?? $point, 'kind' => $kind, 'good' => $side('good', self::LINES[$point][0]), 'bad' => $side('bad', self::LINES[$point][1])];
    }

    /** El pedazo, sin nombre de archivo ni enlace para bajarlo. */
    private static function clip(CreativePointExample $e, ?array $file): ?array
    {
        return ($file['url'] ?? null) ? ['type' => $file['type'], 'url' => $file['url'], 'from' => $e->from_s, 'to' => $e->to_s] : null;
    }

    /**
     * «Usar como ejemplo»: el líder lo propone de lo que está revisando; el dueño, de una pieza o de un archivo que subió, y queda puesto.
     *
     * @param array{point: string, side: string, file_id: int, from?: ?float, to?: ?float, caption?: ?string} $data
     * @param ?CreativeBatch $batch de qué encargo es el archivo (vacío: uno que subió el dueño)
     */
    public static function add(User $actor, array $data, ?CreativeBatch $batch = null): CreativePointExample
    {
        abort_unless(self::ready(), 503, 'Los ejemplos todavía no están listos. Intenta de nuevo en un momento.');
        $file = StoredFile::where('status', 'ready')->find((int) $data['file_id']);
        $mine = $file !== null && ($batch !== null ? $file->kind === 'piece' && $batch->pieces()->whereKey((int) $file->creative_batch_piece_id)->exists() : $file->kind === 'example');
        $kind = $mine ? StoredFileRules::type($file->mime) : '';
        if (!$mine || !in_array($kind, ['video', 'image'], true)) {
            throw ValidationException::withMessages(['file_id' => 'Ese archivo ya no está: vuelve a abrirlo.']);
        }
        if (!self::applies((string) $data['point'], $kind)) {
            throw ValidationException::withMessages(['point' => 'Elige qué enseña.']);
        }
        $from = $to = null;
        if ($kind === 'video') {
            $from = round(max(0, (float) ($data['from'] ?? 0)), 1);
            $to = round((float) ($data['to'] ?? 0), 1);
            if ($to - $from < 1 || $to - $from > self::MAX_SECONDS) {
                throw ValidationException::withMessages(['to' => 'Un ejemplo dura entre 1 y ' . self::MAX_SECONDS . ' segundos: marca dónde empieza y dónde termina.']);
            }
        }
        $owner = EditorWork::who($actor)['role'] !== EditorRules::LEADER;
        $row = CreativePointExample::create(['point' => $data['point'], 'kind' => $kind, 'side' => $data['side'] === 'bad' ? 'bad' : 'good', 'stored_file_id' => $file->id, 'from_s' => $from, 'to_s' => $to,
            'caption' => mb_substr(trim((string) ($data['caption'] ?? '')), 0, self::CAPTION_MAX) ?: null, 'created_by' => $actor->id, 'approved_at' => $owner ? now() : null]);
        if ($owner) {
            self::replace($row);
        }

        return $row;
    }

    /** El dueño dice que sí a uno que propuso el líder. */
    public static function approve(CreativePointExample $e): void
    {
        if ($e->archived_at === null && $e->approved_at === null) {
            $e->forceFill(['approved_at' => now()])->save();
            self::replace($e);
        }
    }

    /** Lo quita: vuelve el dibujo. */
    public static function archive(CreativePointExample $e): void
    {
        $e->forceFill(['archived_at' => $e->archived_at ?? now()])->save();
    }

    /** Hay uno solo puesto por cada lado de cada punto: el nuevo reemplaza al de antes. */
    private static function replace(CreativePointExample $e): void
    {
        CreativePointExample::where(['point' => $e->point, 'kind' => $e->kind, 'side' => $e->side])->whereNotNull('approved_at')->whereNull('archived_at')->where('id', '!=', $e->id)->update(['archived_at' => now()]);
    }

    public static function upload(User $owner, string $name, string $mime, int $size): array
    {
        return app(Uploads::class)->start(['kind' => 'example', 'name' => $name, 'display' => 'Ejemplo'], $mime, $size, $owner);
    }

    /**
     * Todos, para el dueño: los que esperan su sí, y cada punto con lo que tiene puesto.
     *
     * @return array{waiting: list<array>, points: list<array>}
     */
    public static function all(): array
    {
        $rows = self::ready() ? CreativePointExample::whereNull('archived_at')->orderByDesc('id')->get() : collect();
        $files = StoredFile::payloads($rows->pluck('stored_file_id')->all());
        $names = User::whereIn('id', $rows->pluck('created_by')->filter()->unique())->get()->keyBy('id');
        $show = fn (CreativePointExample $e) => ['id' => $e->id, 'point' => $e->point, 'name' => PieceCatalog::NAMES[$e->point] ?? $e->point, 'kind' => $e->kind, 'side' => $e->side,
            'caption' => $e->caption ?: self::LINES[$e->point][$e->side === 'bad' ? 1 : 0], 'clip' => self::clip($e, $files[$e->stored_file_id] ?? null),
            'by' => $names->has($e->created_by) ? EditorWork::name($names[$e->created_by]) : null];
        $points = [];
        foreach (['video', 'image'] as $kind) {
            foreach (array_keys(self::LINES) as $point) {
                if (self::applies($point, $kind)) {
                    $own = $rows->where('kind', $kind)->where('point', $point)->whereNotNull('approved_at')->keyBy('side');
                    $points[] = self::of($point, $kind) + ['ids' => ['good' => $own->get('good')?->id, 'bad' => $own->get('bad')?->id]];
                }
            }
        }

        return ['waiting' => $rows->whereNull('approved_at')->map($show)->values()->all(), 'points' => $points];
    }
}

<?php

namespace App\Services\Meta\Queue;

use App\Jobs\MeasureWinner;
use App\Models\CreativeBatch;
use App\Models\CreativeFileReading;
use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Models\CreativeReference;
use App\Models\MetaCreative;
use App\Models\StoredFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Manda el ganador (dueño, 24/12/2026: "si el ganador rompe una regla de edición, manda el ganador"). Si la referencia tiene una toma de 5
 * segundos, no lleva música o no lleva subtítulos, y el video la sigue, ese aviso no sale: queda guardado como 'winner' y quien revisa lee
 * que está igual que en el ganador. En una variación vale lo mismo con el original, pero solo en la parte que tenía que quedar igual.
 *
 * Lo de otro (su producto, su logo, sus textos, su voz), los montos, «lo que NO es» y un archivo dañado se avisan siempre: no están en RULES.
 *
 * La referencia se suele elegir después de subir, y se puede cambiar: por eso se vuelve a mirar cada vez, y un aviso que se quitó puede volver.
 */
final class PieceWinner
{
    /** shown_to de un aviso que no sale porque el ganador lo tiene igual; en data.was, a quién le salía. */
    public const SHOWN = 'winner';

    /** Las reglas de edición que un ganador puede romper. */
    public const RULES = ['toma_larga', 'pantalla_parada', 'hueco_voz', 'sin_voz', 'sin_musica', 'sin_subtitulos'];

    /** Lo que se le perdona a cada rato frente al del ganador, en segundos. */
    private const ROOM = 0.5;

    /** Lo que se espera antes de volver a medir un ganador que no se pudo medir. */
    private const RETRY = 600;

    public static function ready(): bool
    {
        return PieceWatch::ready() && SchemaMemo::has('creative_file_readings', 'measures');
    }

    /** Con lo que se compara un archivo: el video, y qué partes tenían que quedar igual (null: todo). @return ?array{file: int, keep: ?list<string>, original: bool} */
    public static function source(CreativePieceCheck $check): ?array
    {
        if ($check->kind !== 'video' || !self::ready()) {
            return null;
        }
        $b = CreativeBatch::with('pieces')->whereHas('pieces', fn ($q) => $q->whereKey($check->creative_batch_piece_id))->first();
        if ($b === null) {
            return null;
        }
        if ($b->iteratesId() !== null) {
            $order = array_column(EditorWork::withOrders([['id' => (int) $check->creative_batch_piece_id]], $b, EditorWork::angleName($b)), 'order', 'id')[$check->creative_batch_piece_id] ?? null;
            $keep = self::KEEP[$order['part'] ?? ''] ?? null;
            $creative = $keep ? MetaCreative::find($b->iteratesId(), ['id', 'creative_code']) : null;
            $id = self::video($creative ? EditorWork::originalFile($creative) : null);

            return $id ? ['file' => $id, 'keep' => $keep, 'original' => true] : null;
        }
        // Una idea distinta no copia a su referencia, y la que no se sabe si vende no manda sobre nada
        $r = ($check->answers['source'] ?? null) === 'reference' ? CreativeReference::find((int) ($check->answers['reference_id'] ?? 0)) : null;
        $id = $r !== null && ReferenceProofs::wins($r) ? self::video($r->file_id) : null;

        return $id ? ['file' => $id, 'keep' => null, 'original' => false] : null;
    }

    /** Lo que tenía que quedar igual, según la parte que se cambia (PieceOrder). Un cambio de formato no compara nada. */
    private const KEEP = ['hook' => ['rest'], 'after_hook' => ['hook'], 'middle' => ['hook', 'close'], 'close' => ['hook', 'rest_before']];

    private static function video(?int $id): ?int
    {
        $f = $id ? StoredFile::where('status', 'ready')->find($id) : null;

        return $f !== null && $f->size <= PieceMeasurer::MAX_BYTES && str_starts_with((string) $f->mime, 'video/') ? $f->id : null;
    }

    /** Ya se sabe con qué se compara: se mide el ganador, si hace falta, y se quita lo que él también tiene. Se puede llamar las veces que sea. */
    public static function start(CreativePieceCheck $check): void
    {
        $source = self::source($check);
        if ($source !== null && self::measured($source['file']) === null && PieceWatch::measures() && self::rows($check)->isNotEmpty() && Cache::add("piece_winner:{$check->id}:{$source['file']}", 1, self::RETRY)) {
            MeasureWinner::dispatch($check->id, $source['file'])->onConnection(PieceWatch::CONNECTION);
        }
        self::apply($check);
    }

    /** ¿Se está midiendo el ganador de este archivo? Mientras tanto un aviso se puede ir solo. */
    public static function measuring(CreativePieceCheck $check): bool
    {
        $source = self::source($check);

        return $source !== null && self::measured($source['file']) === null && Cache::has("piece_winner:{$check->id}:{$source['file']}");
    }

    /** Lo que se midió de ese video: lo suyo si es una pieza nuestra ya medida, o lo guardado. */
    public static function measured(int $fileId): ?array
    {
        return CreativePieceCheck::where('stored_file_id', $fileId)->where('measure_status', 'done')->first()?->measures
            ?? (self::ready() ? CreativeFileReading::where('stored_file_id', $fileId)->first()?->measures : null);
    }

    public static function keep(int $fileId, array $m): void
    {
        CreativeFileReading::updateOrCreate(['stored_file_id' => $fileId], ['measures' => array_diff_key($m, ['prints' => 1])]);
    }

    /** Los avisos de un archivo que un ganador puede quitar, y que nadie contestó todavía. @return Collection<int, CreativePieceAlert> */
    private static function rows(CreativePieceCheck $check): Collection
    {
        return CreativePieceAlert::where('check_id', $check->id)->whereIn('code', self::RULES)->whereNull('verdict')->whereNull('editor_answer')->get();
    }

    /** Deja cada aviso como le toca con el ganador de ahora. */
    public static function apply(CreativePieceCheck $check): void
    {
        if (!self::ready() || ($rows = self::rows($check))->isEmpty()) {
            return;
        }
        $winner = self::of($check);
        foreach ($rows as $a) {
            // Primero, como estaba antes de mirar al ganador
            $data = (array) $a->data;
            $found = ['code' => $a->code, 'spans' => $data['all']['spans'] ?? $a->spans ?? [], 'data' => array_diff_key($data, ['all' => 1, 'was' => 1, 'of' => 1])];
            if (isset($data['all']['n'])) {
                $found['data']['n'] = $data['all']['n'];
            }
            $was = $data['was'] ?? $a->shown_to;
            $now = $winner ? self::judge($found, $winner) : $found;
            $a->forceFill($now === null ? ['shown_to' => self::SHOWN, 'spans' => $found['spans'], 'data' => $found['data'] + ['was' => $was, 'of' => $winner['of']]] : ['shown_to' => $was, 'spans' => $now['spans'], 'data' => $now['data']]);
            if ($a->isDirty()) {
                $a->save();
            }
        }
    }

    /** El ganador de un archivo, listo para comparar; null: no hay, o todavía no se midió. */
    public static function of(CreativePieceCheck $check): ?array
    {
        $source = self::source($check);
        if ($source === null) {
            return null;
        }
        $m = self::measured($source['file']);
        $subs = PieceReading::of($source['file'])['subtitles'] ?? null;

        return $m === null && $subs === null ? null : ['of' => $source['original'] ? 'original' : 'reference']
            + self::winner(isset($m['skip']) ? null : $m, $subs, $source['keep'], (array) $check->measures, $source['keep'] ? PieceLook::ofFile($source['file'])['close'] ?? null : null);
    }

    /**
     * Lo que tiene el ganador. PHP puro.
     *
     * @param ?array $m lo medido del ganador (PieceMeasurer::measure)
     * @param ?bool $subs si lleva subtítulos (lo vio la IA)
     * @param ?list<string> $keep las partes que tenían que quedar igual; null: todo
     * @param array $new lo medido del video nuevo: sus ratos en negro se avisan siempre
     * @param ?float $close dónde empieza el llamado a comprar del ganador
     */
    public static function winner(?array $m, ?bool $subs, ?array $keep, array $new = [], ?float $close = null): array
    {
        $end = (float) ($m['seconds'] ?? 0);
        // [desde, hasta] de lo que se compara, en el ganador; lo del cierre se cuenta desde el final, porque el video nuevo puede durar otra cosa
        $areas = $keep === null ? null : array_values(array_filter(array_map(fn (string $k) => match ($k) {
            'hook' => [0.0, 3.0], 'rest' => [3.0, INF], 'rest_before' => $close !== null ? [3.0, $close] : null, 'close' => $close !== null && $end > 0 ? ['tail' => $end - $close] : null,
        }, $keep)));

        return ['known' => $m !== null, 'seconds' => $end, 'areas' => $areas, 'new_seconds' => (float) ($new['seconds'] ?? 0), 'black' => $new['black'] ?? [],
            // Lo que es del video entero (la música, los subtítulos) solo se perdona si casi todo tenía que quedar igual
            'whole' => $keep === null || array_intersect($keep, ['rest', 'rest_before']) !== [],
            'shots' => $m ? PieceMeasures::shots($m) : [], 'stills' => $m['still'] ?? [], 'gaps' => $m['audio']['gaps'] ?? [],
            'voice' => $m === null ? null : ($m['sound'] ? $m['audio']['voice'] ?? null : false), 'music' => $m === null ? null : ($m['sound'] ? $m['audio']['music'] ?? null : false), 'subs' => $subs];
    }

    /**
     * Un aviso frente al ganador. PHP puro.
     *
     * @param array{code: string, spans: list<array{from: float, to: float}>, data: array} $f
     * @return ?array null: el ganador lo tiene igual y no sale. Si solo tiene una parte, el aviso con lo que sobra
     */
    public static function judge(array $f, array $winner): ?array
    {
        $gone = match ($f['code']) {
            'sin_voz' => $winner['whole'] && $winner['voice'] === false,
            'sin_musica' => $winner['whole'] && $winner['music'] === false,
            'sin_subtitulos' => $winner['whole'] && $winner['subs'] === false,
            default => null,
        };
        if ($gone !== null || !$winner['known']) {
            return $gone ? null : $f;
        }
        $theirs = ['toma_larga' => 'shots', 'pantalla_parada' => 'stills', 'hueco_voz' => 'gaps'][$f['code']] ?? null;
        if ($theirs === null) {
            return $f;
        }
        $long = fn (array $s) => $s[1] - $s[0];
        $free = array_values(array_filter($winner[$theirs], fn (array $s) => self::inside($s, $winner['areas'], $winner['seconds'])));
        usort($free, fn (array $a, array $b) => $long($b) <=> $long($a));
        $mine = array_map(fn (array $s) => [(float) $s['from'], (float) $s['to']], $f['spans']);
        usort($mine, fn (array $a, array $b) => $long($b) <=> $long($a));
        $left = [];
        foreach ($mine as $s) {
            $damaged = $f['code'] === 'pantalla_parada' && array_filter($winner['black'], fn (array $b) => $b[0] < $s[1] && $b[1] > $s[0]) !== [];
            // Cada rato del ganador perdona uno solo: si él tiene una toma larga, no caben cinco
            if ($damaged || $free === [] || !self::inside($s, $winner['areas'], $winner['new_seconds']) || $long($s) > $long($free[0]) + self::ROOM) {
                $left[] = $s;

                continue;
            }
            array_shift($free);
        }
        if ($left === []) {
            return null;
        }
        if (count($left) === count($mine)) {
            return $f;
        }
        $n = round($long($left[0]), 1);
        usort($left, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return ['code' => $f['code'], 'spans' => array_map(fn (array $s) => ['from' => $s[0], 'to' => $s[1]], $left),
            'data' => array_replace($f['data'], ['n' => $n, 'all' => ['spans' => $f['spans'], 'n' => $f['data']['n'] ?? null]])];
    }

    /** ¿Ese rato está en una parte que tenía que quedar igual? */
    private static function inside(array $s, ?array $areas, float $seconds): bool
    {
        if ($areas === null) {
            return true;
        }
        foreach ($areas as $a) {
            [$from, $to] = isset($a['tail']) ? [$seconds > 0 ? $seconds - $a['tail'] : INF, INF] : $a;
            if ($s[0] >= $from - self::ROOM && $s[1] <= $to + self::ROOM) {
                return true;
            }
        }

        return false;
    }

    /**
     * «Igual que en el ganador»: lo que no se avisó, para que nadie lo mande a corregir.
     *
     * @param Collection<int, CreativePieceAlert> $rows avisos de un mismo archivo
     * @return ?array{of: string, items: list<string>} of: reference u original
     */
    public static function same(Collection $rows): ?array
    {
        $rows = $rows->where('shown_to', self::SHOWN)->values();
        $long = fn (CreativePieceAlert $a, string $one) => $one . ' de ' . PieceAlertCatalog::seconds((float) ($a->data['n'] ?? 0));

        $items = $rows->map(fn (CreativePieceAlert $a) => match ($a->code) {
            'toma_larga' => $long($a, 'una toma'), 'pantalla_parada' => $long($a, 'una pantalla quieta'), 'hueco_voz' => $long($a, 'un espacio sin voz'),
            'sin_voz' => 'sin voz', 'sin_musica' => 'sin música', 'sin_subtitulos' => 'sin subtítulos', default => null,
        })->filter()->unique()->values()->all();

        return $items === [] ? null : ['of' => $rows[0]->data['of'] ?? 'reference', 'items' => $items];
    }
}

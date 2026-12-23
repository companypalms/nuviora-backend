<?php

namespace App\Services\Meta\Queue;

use App\Models\StoredFile;
use App\Services\Files\FileStore;
use App\Services\Files\LocalStore;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Corre los programas que miden un video (ffprobe, ffmpeg y, si está, el que reconoce la voz) y le pasa a PieceMeasures lo que sacaron.
 * Cada uno con su tiempo máximo, de a uno y con baja prioridad, para no frenar al sistema. Los programas los instala el dueño en el servidor;
 * dónde están, en config/services.php › video.
 */
class PieceMeasurer
{
    /** Más largo o más pesado no se mide. */
    public const MAX_SECONDS = 180;

    public const MAX_BYTES = 500 * 1024 * 1024;

    private const TIMEOUT = 100;

    /** Están los dos programas que hacen falta. */
    public static function installed(): bool
    {
        return self::program('ffmpeg') !== null && self::program('ffprobe') !== null;
    }

    public static function hearsVoice(): bool
    {
        return self::program('vad') !== null && is_file((string) config('services.video.vad_model'));
    }

    private static function program(string $name): ?string
    {
        $path = (string) config("services.video.{$name}");

        return $path !== '' && is_file($path) ? $path : null;
    }

    /** Si un trabajo se corta por tiempo no alcanza a borrar lo suyo: el que sigue borra lo que tenga más de una hora. */
    public static function sweep(): void
    {
        foreach (glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nuv_*') ?: [] as $old) {
            if ((int) @filemtime($old) > time() - 3600) {
                continue;
            }
            if (is_dir($old)) {
                array_map('unlink', glob($old . DIRECTORY_SEPARATOR . '*') ?: []);
                @rmdir($old);
            } else {
                @unlink($old);
            }
        }
    }

    /**
     * El archivo en este servidor, mientras se usa: el de esta PC, o una copia que se borra al terminar.
     *
     * @template T
     * @param callable(string): T $use
     * @return T
     */
    public function with(StoredFile $file, callable $use): mixed
    {
        if ($file->driver === 'local') {
            return $use(Storage::disk(LocalStore::DISK)->path(LocalStore::where($file)));
        }
        $url = FileStore::for($file->driver)?->viewUrl($file, false) ?? throw new RuntimeException('El almacén está apagado.');
        $copy = tempnam(sys_get_temp_dir(), 'nuv_pieza_');
        try {
            if (Http::timeout(120)->withOptions(['sink' => $copy])->get($url)->failed()) {
                throw new RuntimeException('No se pudo traer el archivo del almacén.');
            }

            return $use($copy);
        } finally {
            @unlink($copy);
        }
    }

    /**
     * @return array{width: int, height: int, sound: bool, seconds: float}
     */
    public function about(string $path): array
    {
        $data = json_decode($this->run('ffprobe', ['-v', 'error', '-print_format', 'json', '-show_streams', '-show_format', $path], 30), true) ?: [];
        $streams = collect($data['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video') ?? throw new RuntimeException('El archivo no tiene imagen.');
        $turn = abs((int) (collect($video['side_data_list'] ?? [])->firstWhere(fn ($s) => isset($s['rotation']))['rotation'] ?? $video['tags']['rotate'] ?? 0)) % 180 === 90;
        [$w, $h] = [(int) $video['width'], (int) $video['height']];

        return ['width' => $turn ? $h : $w, 'height' => $turn ? $w : $h, 'sound' => $streams->contains('codec_type', 'audio'),
            'seconds' => round((float) ($data['format']['duration'] ?? $video['duration'] ?? 0), 1)];
    }

    /** Todo lo que se mide de un video. "skip": por qué no se midió. */
    public function measure(string $path): array
    {
        $about = $this->about($path);
        if ($about['seconds'] > self::MAX_SECONDS || filesize($path) > self::MAX_BYTES) {
            return $about + ['skip' => 'long'];
        }
        $out = array_replace($about, $this->picture($path));

        return $out + ['audio' => $about['sound'] ? PieceMeasures::sound(PieceMeasures::levels($this->audio($path)), $this->speech($path)) : null];
    }

    /** Lo que se ve, con su huella. Sirve también para el original que se varía. */
    public function picture(string $path): array
    {
        // Sin la parte de abajo, donde van los subtítulos: cambian todo el tiempo y no son una toma nueva
        $filter = 'fps=' . PieceMeasures::FPS . ',crop=iw:ih*0.62:0:0,scale=' . PieceMeasures::WIDTH . ':' . PieceMeasures::HEIGHT . ':flags=area,format=gray';

        return PieceMeasures::picture($this->run('ffmpeg', ['-v', 'error', '-threads', '2', '-i', $path, '-an', '-vf', $filter, '-f', 'rawvideo', '-']));
    }

    private function audio(string $path): string
    {
        return $this->run('ffmpeg', ['-v', 'error', '-i', $path, '-vn', '-ac', '1', '-ar', (string) PieceMeasures::RATE, '-af', 'highpass=f=300,lowpass=f=3400', '-f', 's16le', '-']);
    }

    /** @return ?list<array{0: float, 1: float}> */
    private function speech(string $path): ?array
    {
        if (!self::hearsVoice()) {
            return null;
        }
        $wav = tempnam(sys_get_temp_dir(), 'nuv_voz_') . '.wav';
        try {
            $this->run('ffmpeg', ['-v', 'error', '-y', '-i', $path, '-vn', '-ac', '1', '-ar', '16000', '-c:a', 'pcm_s16le', $wav]);

            return PieceMeasures::speech($this->run('vad', ['-f', $wav, '-vm', (string) config('services.video.vad_model'), '-vsd', '300', '--no-prints']));
        } finally {
            @unlink($wav);
            @unlink(substr($wav, 0, -4));
        }
    }

    /**
     * Imágenes del video, por su segundo.
     *
     * @param float $rate cuántas por segundo
     * @return array<string, string> segundo => jpg
     */
    public function frames(string $path, float $rate, int $max, float $from = 0, ?float $to = null, int $width = 360): array
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nuv_img_' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            $this->run('ffmpeg', ['-v', 'error', '-ss', (string) $from, ...($to !== null ? ['-t', (string) max(0.1, $to - $from)] : []), '-i', $path, '-an', '-vf', "fps={$rate},scale={$width}:-2", '-frames:v', (string) $max, '-q:v', '4', $dir . DIRECTORY_SEPARATOR . '%03d.jpg']);
            $out = [];
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.jpg') ?: [] as $i => $f) {
                $out[(string) round($from + $i / $rate, 1)] = (string) file_get_contents($f);
            }

            return $out;
        } finally {
            array_map('unlink', glob($dir . DIRECTORY_SEPARATOR . '*') ?: []);
            @rmdir($dir);
        }
    }

    /** Una foto, más chica, para la IA. Se lee directo: una foto no dura, y con `frames` (cada tantos segundos, desde el 0) no sale ninguna. */
    public function small(string $path): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'nuv_foto_');
        try {
            $this->run('ffmpeg', ['-v', 'error', '-y', '-i', $path, '-an', '-vf', 'scale=640:-2', '-frames:v', '1', '-c:v', 'mjpeg', '-q:v', '4', '-f', 'image2pipe', $tmp]);

            return (string) file_get_contents($tmp) ?: null;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Solo la voz, en un archivo chico que se borra al terminar.
     *
     * @template T
     * @param callable(string): T $use
     * @return T
     */
    public function voice(string $path, callable $use): mixed
    {
        $tmp = tempnam(sys_get_temp_dir(), 'nuv_voz_');
        try {
            $this->run('ffmpeg', ['-v', 'error', '-y', '-i', $path, '-vn', '-ac', '1', '-ar', '16000', '-c:a', 'aac', '-b:a', '48k', '-f', 'ipod', $tmp]);

            return $use($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    protected function run(string $program, array $args, int $timeout = self::TIMEOUT): string
    {
        $path = self::program($program) ?? throw new RuntimeException("Falta el programa {$program}.");
        $command = [...(PHP_OS_FAMILY === 'Windows' ? [] : ['nice', '-n', '15']), $path, ...$args];
        $r = Process::timeout($timeout)->run($command);
        if (!$r->successful()) {
            throw new RuntimeException("{$program}: " . mb_substr(trim($r->errorOutput()), -200));
        }

        return $r->output();
    }
}

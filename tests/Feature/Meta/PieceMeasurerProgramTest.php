<?php

use App\Services\Meta\Queue\PieceMeasurer;
use Illuminate\Support\Facades\Process;

// Con el programa de verdad (el 23/12/2026, en el servidor, ninguna foto del producto se podía leer: con uno de mentira no se notaba)
it('una foto jpg, png o webp sale más chica, con o sin su extensión', function () {
    $ffmpeg = (string) config('services.video.ffmpeg');
    if (!is_file($ffmpeg)) {
        $this->markTestSkipped('Esta PC no tiene ffmpeg.');
    }
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nuv_prueba_' . bin2hex(random_bytes(4));
    mkdir($dir);
    try {
        $png = "{$dir}/foto.png";
        Process::run([$ffmpeg, '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=s=800x600:d=1', '-frames:v', '1', $png])->throw();
        Process::run([$ffmpeg, '-v', 'error', '-i', $png, "{$dir}/foto.jpg"])->throw();
        copy($png, "{$dir}/sin_nombre_png");
        copy("{$dir}/foto.jpg", "{$dir}/sin_nombre_jpg");
        $made = Process::run([$ffmpeg, '-v', 'error', '-i', $png, "{$dir}/foto.webp"])->successful() ? ['foto.webp'] : [];
        foreach (['foto.png', 'foto.jpg', 'sin_nombre_png', 'sin_nombre_jpg', ...$made] as $f) {
            $jpg = (new PieceMeasurer())->small("{$dir}/{$f}");
            expect($jpg)->not->toBeNull($f)->and(array_slice(getimagesizefromstring($jpg), 0, 3))->toBe([640, 480, IMAGETYPE_JPEG]);
        }
    } finally {
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }
});

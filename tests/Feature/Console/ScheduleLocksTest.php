<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

// .224 (automatico-2; dueño, 14/12/2026: "candados de 5–10 min en tareas de cada minuto y 30–60 en las de cada hora/noche"):
// si el servidor se reinicia justo cuando corre una tarea, su candado ya no la deja parada 24 horas.

/** Las tareas de routes/console.php, por su comando ("meta:sync --recheck=7"). */
$events = function (): array {
    Artisan::call('schedule:list');
    $out = [];
    foreach (app(Schedule::class)->events() as $e) {
        if (preg_match('/artisan["\']?\s+(.+)$/', (string) $e->command, $m)) {
            $out[$m[1]] = $e;
        }
    }

    return $out;
};

it('las de cada minuto, con candado de 10 minutos', function () use ($events) {
    $ev = $events();
    foreach (['orders:assign-waiting', 'groups:check-saturation', 'orders:assign-agencies', 'agencies:release-waiting', 'logistics:tick'] as $command) {
        expect($ev)->toHaveKey($command);
        expect($ev[$command]->withoutOverlapping)->toBeTrue()
            ->and($ev[$command]->expiresAt)->toBe(10, $command);
    }
});

it('meta:sync (cada 30 minutos), con candado de 15: menos que su vuelta', function () use ($events) {
    $ev = $events();
    expect($ev['meta:sync']->withoutOverlapping)->toBeTrue()
        ->and($ev['meta:sync']->expiresAt)->toBe(15);
});

it('las de cada hora, con 30 minutos; las de la noche, con 60', function () use ($events) {
    $ev = $events();
    foreach (['delivery:retry' => 30, 'delivery:closures' => 30, 'finance:cpa' => 60, 'meta:creative-statuses' => 60] as $command => $minutes) {
        expect($ev[$command]->withoutOverlapping)->toBeTrue()
            ->and($ev[$command]->expiresAt)->toBe($minutes, $command);
    }
});

it('ya no queda ninguna tarea con candado de 24 horas', function () use ($events) {
    $locked = array_filter($events(), fn (Event $e) => $e->withoutOverlapping && $e->expiresAt >= 1440);
    expect(array_keys($locked))->toBe([]);
});

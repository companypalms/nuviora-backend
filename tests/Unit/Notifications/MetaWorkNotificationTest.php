<?php

use App\Models\User;
use App\Notifications\MetaWorkNotification;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;

// tienda-11 (revisión del plan, 14/12/2026): el aviso en vivo llega a la campanita con su tipo («store_down», «meta_alert»…)
// y no con el nombre de la clase, así sale con su color (BroadcastMonitor.tsx). Lo guardado en la base no cambia.

$live = function (string $type): array {
    $user = new User();
    $n = new MetaWorkNotification($type, 'x', '/calendario');

    return (new BroadcastNotificationCreated($user, $n, $n->toBroadcast($user)->data))->broadcastWith();
};

it('el aviso en vivo lleva su tipo, no el nombre de la clase', function () use ($live) {
    expect($live('store_down')['type'])->toBe('store_down')
        ->and($live('store_domain')['type'])->toBe('store_domain')
        ->and($live('meta_alert')['type'])->toBe('meta_alert')
        ->and($live('meta_ready')['message'])->toBe('x')
        ->and($live('meta_ready')['url'])->toBe('/calendario');
});

it('lo guardado en la base sigue igual', function () {
    expect((new MetaWorkNotification('store_down', 'x', '/calendario'))->toDatabase(new User()))
        ->toBe(['type' => 'store_down', 'message' => 'x', 'url' => '/calendario']);
});

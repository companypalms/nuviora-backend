<?php

use App\Models\AttentionManualItem;
use App\Services\Attention\ConversationSample;
use App\Services\Attention\ConversationText;
use Database\Seeders\AttentionDemoSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/ManualSetup.php';

// El sembrador de la copia local para probar el «Manual de atención» a mano: solo corre en `local`, arma conversaciones que la
// muestra elige (20 entregadas y 10 canceladas de 8 vendedoras desactivadas), con lo privado que el manual no debe leer.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    Http::preventStrayRequests();
    config(['services.openai.key' => '']);
    mdaBase();
    (require database_path('migrations/2026_12_15_070853_create_delivery_checks_and_pay_notices.php'))->up();
});

afterEach(function () {
    Carbon::setTestNow();
    app()['env'] = 'testing';
});

it('fuera de la copia local no hace nada', function () {
    app()['env'] = 'production';
    (new AttentionDemoSeeder())->run();
    expect(DB::table('orders')->count())->toBe(0)->and(DB::table('whatsapp_messages')->count())->toBe(0);
});

it('en la copia local: 40 conversaciones que la muestra lee (20 y 10), sin lo privado, y una lectura de ejemplo arma los temas', function () {
    app()['env'] = 'local';
    (new AttentionDemoSeeder())->run();
    (new AttentionDemoSeeder())->run(); // otra vez: no repite

    expect(DB::table('orders')->where('name', 'like', 'MA-%')->count())->toBe(40)
        ->and(DB::table('users')->where('email', 'like', 'demo-atencion-%')->whereNull('deactivated_at')->count())->toBe(0);
    $sample = collect(app(ConversationSample::class)->pick());
    expect($sample->where('outcome', 'delivered'))->toHaveCount(20)->and($sample->where('outcome', 'cancelled'))->toHaveCount(10);

    $texts = $sample->map(fn ($c) => app(ConversationText::class)->build($c['order_id'], [$c['seller_id'] => 'A'])['text'] ?? '')->implode("\n");
    expect($texts)->not->toContain('otra cuenta')->not->toContain('me dijo que dijera eso')->not->toContain('Carla')->not->toContain('0414');

    $run = mdaLeer(true)->fresh();
    expect($run->status)->toBe('example')->and($run->read_count)->toBe(30)
        ->and(AttentionManualItem::count())->toBeGreaterThan(3);
    Http::assertNothingSent();
});

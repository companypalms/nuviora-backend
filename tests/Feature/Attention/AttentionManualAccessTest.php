<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\AttentionManualItem;
use App\Models\AttentionManualRun;
use App\Models\User;
use App\Services\Attention\ManualWriter;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

require_once __DIR__ . '/ManualSetup.php';

// «IA en WhatsApp» › «Manual de atención» (proyecto 4, etapa A): las 3 rutas, solo del Admin; «Leer 30 conversaciones» como
// mucho 3 veces por día y una a la vez; aprobar, corregir, quitar y deshacer cada tema. Base en memoria; sin clave, en la PC de
// pruebas sale el ejemplo (no se llama a nadie).

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    Http::preventStrayRequests();
    config(['services.openai.key' => '']);
    app()['env'] = 'local';
    mdaBase();
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(function () {
    Carbon::setTestNow();
    app()['env'] = 'testing';
});

it('solo el Admin: el Gerente, la vendedora, el Master y la agencia no entran', function () {
    mdaConversacion(1001, 10, 1, 'Entregado', 1);
    $item = AttentionManualItem::create(['run_id' => 1, 'kind' => 'question', 'topic' => '¿Cuándo llega?']);
    foreach ([2, 10, 4, 5] as $id) {
        Sanctum::actingAs(User::find($id));
        $this->getJson('/api/attention/manual')->assertForbidden();
        $this->postJson('/api/attention/manual/read')->assertForbidden();
        $this->putJson("/api/attention/manual/items/{$item->id}", ['action' => 'approve'])->assertForbidden();
    }
    expect(AttentionManualRun::count())->toBe(0)->and($item->fresh()->status)->toBe('pending');

    Sanctum::actingAs(User::find(1));
    $this->getJson('/api/attention/manual')->assertOk()->assertJsonPath('mode', 'example')->assertJsonPath('daily', 3);
});

it('«Leer 30 conversaciones»: lee, deja los temas «por aprobar» y dice cuántas leyó', function () {
    foreach (range(1, 4) as $i) {
        mdaConversacion(1100 + $i, 10 + $i, 1, $i === 4 ? 'Cancelado' : 'Entregado', $i);
    }
    $res = $this->postJson('/api/attention/manual/read')->assertOk();

    $res->assertJsonPath('message', 'Leyendo 4: no hay más con respuestas de vendedoras.')
        ->assertJsonPath('current', null)                                    // en las pruebas la fila corre al momento
        ->assertJsonPath('runs.0.status', 'example')
        ->assertJsonPath('runs.0.read', 4)
        ->assertJsonPath('score.read', 4)->assertJsonPath('score.delivered', 3)->assertJsonPath('score.cancelled', 1)
        ->assertJsonPath('today', 1);
    expect($res->json('score.pending'))->toBeGreaterThan(0)
        ->and($res->json('items.0.example'))->toBeTrue()
        ->and($res->json('items.0.status'))->toBe('pending')
        ->and(collect($res->json('items'))->pluck('kind')->unique()->diff(AttentionManualItem::KINDS)->all())->toBe([]);
});

it('como mucho 3 por día (hora de Venezuela); la cuarta dice que ya van 3', function () {
    mdaConversacion(1201, 10, 1, 'Entregado', 1);
    foreach (range(1, 3) as $n) {
        $this->postJson('/api/attention/manual/read')->assertOk()->assertJsonPath('today', $n);
    }
    $this->postJson('/api/attention/manual/read')->assertStatus(422)->assertJsonPath('message', 'Ya van 3 lecturas hoy. Vuelve a leer mañana.');
    expect(AttentionManualRun::count())->toBe(3);

    Carbon::setTestNow('2026-12-16 00:05:00'); // ya es otro día en Venezuela
    $this->postJson('/api/attention/manual/read')->assertOk()->assertJsonPath('today', 1);
});

it('una a la vez: mientras lee dice «Ya estoy leyendo»; una lectura trabada 20 minutos se cierra sola', function () {
    mdaConversacion(1301, 10, 1, 'Entregado', 1);
    $open = AttentionManualRun::create(['status' => 'reading', 'example' => true, 'wanted' => 1, 'sample' => []]);
    $this->postJson('/api/attention/manual/read')->assertStatus(422)->assertJsonPath('message', 'Ya estoy leyendo: espera a que termine.');
    $this->getJson('/api/attention/manual')->assertJsonPath('current.id', $open->id);

    Carbon::setTestNow(now()->addMinutes(21));
    $this->getJson('/api/attention/manual')->assertJsonPath('current', null)->assertJsonPath('runs.0.status', 'failed');
    expect($open->fresh()->error)->toContain('Se trabó');
    $this->postJson('/api/attention/manual/read')->assertOk();
});

it('sin conversaciones que sirvan, lo dice y no gasta una lectura', function () {
    $this->postJson('/api/attention/manual/read')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_starts_with($m, 'No encontré conversaciones nuevas para leer'));
    expect(AttentionManualRun::count())->toBe(0);
});

it('sin clave en el servidor no lee y lo dice', function () {
    app()['env'] = 'production';
    mdaConversacion(1401, 10, 1, 'Entregado', 1);
    $this->getJson('/api/attention/manual')->assertJsonPath('mode', 'off');
    $this->postJson('/api/attention/manual/read')->assertStatus(422)->assertJsonPath('message', 'La IA no está configurada en este servidor: no puedo leer las conversaciones.');
    expect(AttentionManualRun::count())->toBe(0);
});

it('aprobar, corregir (el texto del dueño), quitar (con su motivo) y deshacer; el marcador cambia', function () {
    $run = AttentionManualRun::create(['status' => 'done', 'example' => false, 'wanted' => 2, 'read_count' => 2, 'delivered' => 1, 'cancelled' => 1]);
    [$a, $b, $c] = collect(['¿Cuándo llega?', '¿Cuánto cuesta?', 'Lo voy a pensar'])
        ->map(fn ($t) => AttentionManualItem::create(['run_id' => $run->id, 'kind' => 'question', 'topic' => $t, 'answer' => 'Hoy mismo.', 'product_id' => 1]))->all();
    $put = fn ($item, array $body) => $this->putJson("/api/attention/manual/items/{$item->id}", $body);

    $put($a, ['action' => 'approve'])->assertOk()->assertJsonPath('item.status', 'approved')->assertJsonPath('item.product', 'Comprimax®')
        ->assertJsonPath('score.approved', 1)->assertJsonPath('score.pending', 2);
    $put($b, ['action' => 'correct', 'text' => ' '])->assertStatus(422);
    $put($b, ['action' => 'correct', 'text' => 'Cuesta $30 o 10.800 Bs a la tasa de hoy'])->assertStatus(422)
        ->assertJsonPath('message', 'Al cliente nunca se le dicen dólares ni la tasa: escribe «[precio de hoy en Bs]» donde va el precio.');
    $put($b, ['action' => 'correct', 'text' => 'Soy un bot de la tienda'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'una IA, un robot o una persona'));
    expect($b->fresh()->status)->toBe('pending');
    $put($b, ['action' => 'correct', 'text' => 'Hoy está en [precio de hoy en Bs] y lo pagas al recibir.'])->assertOk()
        ->assertJsonPath('item.status', 'corrected')->assertJsonPath('item.owner_text', 'Hoy está en [precio de hoy en Bs] y lo pagas al recibir.')
        ->assertJsonPath('item.answer', 'Hoy mismo.')                                       // lo que propuso la IA no se pierde
        ->assertJsonPath('score.approved', 2);
    $put($c, ['action' => 'remove'])->assertStatus(422);
    $put($c, ['action' => 'remove', 'reason' => 'No es así'])->assertOk()->assertJsonPath('item.removed_reason', 'No es así')
        ->assertJsonPath('score.pending', 0)->assertJsonPath('score.removed', 1)->assertJsonPath('score.total', 3);
    expect($c->fresh()->decided_by)->toBe(1)->and($c->fresh()->decided_at)->not->toBeNull();

    $put($c, ['action' => 'undo'])->assertOk()->assertJsonPath('item.status', 'pending')->assertJsonPath('item.removed_reason', null)->assertJsonPath('score.pending', 1);
    expect($c->fresh()->decided_at)->toBeNull()->and(AttentionManualItem::count())->toBe(3);   // nada se borra
    $put($a, ['action' => 'otra'])->assertStatus(422);
});

it('el lector de la fila «attention» corre cada minuto con candado de 15, como el de los cierres', function () {
    Artisan::call('schedule:list');
    $worker = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, 'queue:work --queue=attention --stop-when-empty'));
    expect($worker)->not->toBeNull()
        ->and($worker->expression)->toBe('* * * * *')
        ->and($worker->withoutOverlapping)->toBeTrue()
        ->and($worker->expiresAt)->toBe(15);
});

it('la corrección del dueño: «asesora virtual» o «una persona real» no se guardan; «automático» sí; y los avisos son los de su texto', function () {
    $run = AttentionManualRun::create(['status' => 'done', 'example' => false, 'wanted' => 1, 'read_count' => 1, 'delivered' => 1]);
    $item = AttentionManualItem::create(['run_id' => $run->id, 'kind' => 'question', 'topic' => '¿Cuánto cuesta?', 'answer' => 'Cuesta 9.040 Bs, son $25.',
        'warning' => ManualWriter::WARN_DOLLARS . "\n" . ManualWriter::WARN_PRICE, 'unknown_numbers' => ['$25']]);
    $put = fn (array $body) => $this->putJson("/api/attention/manual/items/{$item->id}", $body);

    $this->getJson('/api/attention/manual')->assertJsonPath('items.0.warnings', [ManualWriter::WARN_DOLLARS, ManualWriter::WARN_PRICE])
        ->assertJsonPath('items.0.unknown_numbers', ['$25']);
    foreach (['Soy la asesora virtual de la tienda', 'Te atiende una persona real de nuestro equipo'] as $text) {
        $put(['action' => 'correct', 'text' => $text])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'una IA, un robot o una persona'));
    }
    expect($item->fresh()->status)->toBe('pending');

    // ya no dice dólares: los avisos de la IA no se quedan debajo del texto del dueño (lo que proponía sigue en «answer»)
    $put(['action' => 'correct', 'text' => 'Hoy está en [precio de hoy en Bs]. Te llega un mensaje automático con la hora de entrega.'])->assertOk()
        ->assertJsonPath('item.status', 'corrected')->assertJsonPath('item.warnings', [])->assertJsonPath('item.unknown_numbers', [])
        ->assertJsonPath('item.answer', 'Cuesta 9.040 Bs, son $25.');
    // si el dueño escribe un precio, se le recuerda (no se frena)
    $put(['action' => 'correct', 'text' => 'Hoy está en 9.040 Bs y lo pagas al recibir.'])->assertOk()->assertJsonPath('item.warnings', [ManualWriter::WARN_PRICE]);
    // al deshacer, vuelven los avisos de lo que escribió la IA
    $put(['action' => 'undo'])->assertOk()->assertJsonPath('item.warnings', [ManualWriter::WARN_DOLLARS, ManualWriter::WARN_PRICE])
        ->assertJsonPath('item.unknown_numbers', ['$25']);
});

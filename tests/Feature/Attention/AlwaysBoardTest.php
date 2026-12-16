<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\AttentionSuggestion;
use App\Models\User;
use App\Services\Attention\AlwaysAttendant;
use App\Services\Attention\NightAttendant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

require_once __DIR__ . '/AlwaysSetup.php';

// «IA en WhatsApp» › «Atiende a todos» (etapa E): solo el Admin la ve, la prende o la apaga (nace apagada; cada cambio queda en
// la auditoría), pone el tope y suelta tema por tema «La IA lo atiende siempre». La pantalla, como un juego: qué temas atiende la
// IA, cuáles están «Listos para soltar» (la meta de la etapa C y lo de noche de la etapa D), el marcador y los frenos. Base en
// memoria; Meta y OpenAI de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    Http::preventStrayRequests();
    Notification::fake();
    Cache::flush();
    config(['services.openai.key' => '']);
    app()['env'] = 'local';
    todosBase();
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(function () {
    Carbon::setTestNow();
    app()['env'] = 'testing';
});

it('solo el Admin: el Gerente, la vendedora, el Master y la agencia no la ven, no la prenden ni sueltan temas', function () {
    $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
    foreach ([2, 10, 4, 5] as $id) {
        Sanctum::actingAs(User::find($id));
        $this->getJson('/api/attention/always')->assertForbidden();
        $this->putJson('/api/attention/always/settings', ['enabled' => true])->assertForbidden();
        $this->putJson("/api/attention/always/topics/{$tema->id}", ['on' => true])->assertForbidden();
    }
    expect(AlwaysAttendant::settings()['enabled'])->toBeFalse()->and($tema->fresh()->always)->toBeFalse();

    Sanctum::actingAs(User::find(1));
    $this->getJson('/api/attention/always')->assertOk()
        ->assertJsonPath('settings.enabled', false)                                    // nace apagada
        ->assertJsonPath('settings.daily', 300)
        ->assertJsonPath('mode', 'example')
        ->assertJsonPath('secret', true)
        ->assertJsonPath('migrated', true)
        ->assertJsonPath('hours.off_now', false)
        ->assertJsonPath('night_on', false)
        ->assertJsonPath('marked', 0)
        ->assertJsonPath('switched', null)
        ->assertJsonPath('topics.0.state', 'measuring');
});

it('prenderla, apagarla, el tope y cada tema quedan en la auditoría; un tope fuera de rango no se guarda', function () {
    $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
    $this->putJson('/api/attention/always/settings', ['enabled' => true])->assertOk()
        ->assertJsonPath('settings.enabled', true)->assertJsonPath('switched.on', true)->assertJsonPath('switched.by', 'Dueño');
    $this->putJson('/api/attention/always/settings', ['daily' => 800])->assertOk()->assertJsonPath('settings.daily', 800);
    $this->putJson('/api/attention/always/settings', ['daily' => 3])->assertStatus(422);
    $this->putJson("/api/attention/always/topics/{$tema->id}", ['on' => true])->assertOk()->assertJsonPath('marked', 1)
        ->assertJsonPath('topics.0.on', true)->assertJsonPath('topics.0.state', 'on')
        ->assertJsonPath('topics.0.baseline.complaints_source', 'default')
        ->assertJsonPath('topics.0.now.answers', 0);
    $this->putJson("/api/attention/always/topics/{$tema->id}", ['on' => false])->assertOk()->assertJsonPath('marked', 0);
    $this->putJson('/api/attention/always/settings', ['enabled' => false])->assertOk()->assertJsonPath('switched.on', false);

    expect(DB::table('inventory_audit_logs')->orderBy('id')->get()->map(fn ($r) => [$r->action, $r->user_id, json_decode($r->after, true)])->all())
        ->toBe([
            ['ia_atiende_todos_on', 1, ['on' => true]],
            ['ia_atiende_todos_tope', 1, ['daily' => 800]],
            ['ia_atiende_todos_tema', 1, ['on' => true, 'ready' => false]],
            ['ia_atiende_todos_tema', 1, ['on' => false]],
            ['ia_atiende_todos_off', 1, ['on' => false]],
        ]);
});

it('no deja soltar un tema por aprobar ni un consejo para la vendedora; quitarlo del manual le saca «siempre»', function () {
    $pendiente = sugTema('Pendiente', 'Algo', 'pending');
    $llamada = sugTema('Cuándo llamar', 'Si duda del precio', 'approved', null, null, null, 'call');
    $bueno = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
    $this->putJson("/api/attention/always/topics/{$pendiente->id}", ['on' => true])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Primero aprueba'));
    $this->putJson("/api/attention/always/topics/{$llamada->id}", ['on' => true])->assertStatus(422);
    $this->putJson("/api/attention/always/topics/{$bueno->id}", ['on' => true])->assertOk();
    $this->getJson('/api/attention/manual')->assertOk();

    $this->putJson("/api/attention/manual/items/{$bueno->id}", ['action' => 'remove', 'reason' => 'No es así'])->assertOk()->assertJsonPath('item.always', false);
    expect(AlwaysAttendant::topics(1))->toHaveCount(0);
});

it('la pantalla: cada tema con su estado y su guía (etapas C y D), lo de hoy, el marcador, los frenos y lo último (sin datos del cliente)', function () {
    AlwaysAttendant::save(['enabled' => true]);
    $listo = sugTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.', 'approved', null, '¿para cuándo me llega?');
    $midiendo = sugTema('¿Qué talla?', 'Dime tu talla y te digo cuál te queda.');
    // la meta de la etapa C: 50 decididas con el 80 % tal cual (41 de 50)
    foreach (array_merge(array_fill(0, 41, 'used'), array_fill(0, 9, 'edited')) as $i => $outcome) {
        AttentionSuggestion::create(['client_id' => 3000 + $i, 'message_id' => 30000 + $i, 'status' => 'ready', 'outcome' => $outcome, 'item_ids' => [$listo->id]]);
    }
    $board = $this->getJson('/api/attention/always')->assertOk()->json();
    expect($board['ready'])->toBe(1)
        ->and(collect($board['topics'])->firstWhere('id', $listo->id))->toMatchArray(['state' => 'ready', 'on' => false])
        ->and(collect($board['topics'])->firstWhere('id', $listo->id)['suggestions'])->toMatchArray(['used' => 41, 'edited' => 9, 'ready' => true])
        ->and(collect($board['topics'])->firstWhere('id', $midiendo->id)['state'])->toBe('measuring');

    // lo suelta, la IA contesta a uno y otro pregunta si es un robot
    $this->putJson("/api/attention/always/topics/{$listo->id}", ['on' => true])->assertOk();
    solaChat(3100, '¿Para cuándo llega mi pedido?', 1, [], [], ['phone' => '+584140003100']);
    solaChat(3101, '¿Eres un robot?', 1, [], [], ['phone' => '+584140003101']);
    solaCorrer();
    // un freno de antes (otro tema), para la lista
    $midiendo->forceFill(['always_brake_at' => now()->subHour(), 'always_brake' => ['kind' => 'complaints', 'text' => 'Más quejas: …']])->save();
    DB::table('inventory_audit_logs')->insert(['action' => 'ia_atiende_todos_freno', 'entity_type' => 'attention_manual_item', 'entity_id' => $midiendo->id,
        'reason' => '«¿Qué talla?»: Más quejas: …', 'after' => json_encode(['on' => false, 'kind' => 'complaints']), 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);

    $board = $this->getJson('/api/attention/always')->assertOk()->json();
    expect($board['score']['sent'])->toBe(1)->and($board['score']['person'])->toBe(1)
        ->and($board['score']['reasons'][0]['code'])->toBe('robot')
        ->and($board['today'])->toMatchArray(['asked' => 1, 'sent' => 1, 'daily' => 300])
        ->and(collect($board['topics'])->firstWhere('id', $listo->id))->toMatchArray(['on' => true, 'state' => 'on', 'sent' => 1])
        ->and(collect($board['topics'])->firstWhere('id', $midiendo->id)['state'])->toBe('braked')
        ->and(collect($board['topics'])->firstWhere('id', $midiendo->id)['brake'])->toMatchArray(['kind' => 'complaints', 'label' => 'Más quejas'])
        ->and($board['brakes'][0])->toMatchArray(['item_id' => $midiendo->id, 'text' => '«¿Qué talla?»: Más quejas: …'])
        ->and($board['brake_rules'])->toMatchArray(['days' => 7, 'min_answers' => 20, 'min_closed' => 15, 'lost_points' => 10])
        ->and(collect($board['recent'])->pluck('status')->all())->toBe(['person', 'sent'])
        ->and(json_encode($board, JSON_UNESCAPED_UNICODE))->not->toContain('Carla')->not->toContain('Pérez')->not->toContain('+58414');

    // «Atiende sola» (la D) no cuenta lo de la E
    $this->getJson('/api/attention/alone')->assertOk()->assertJsonPath('score.sent', 0)->assertJsonPath('today.asked', 0)->assertJsonPath('recent', []);
});

it('al soltar un tema guarda lo medido antes con lo de las vendedoras y la IA de noche', function () {
    $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
    todosRespuestas(3200, $tema->id, 6, 1, 'Qué fastidio', 120, 'vendedora', 'Entregado');
    todosRespuestas(3210, $tema->id, 4, 0, null, 120, 'ia', 'Entregado', null, NightAttendant::NIGHT);
    $this->putJson("/api/attention/always/topics/{$tema->id}", ['on' => true])->assertOk()
        ->assertJsonPath('topics.0.baseline.complaints', 10)->assertJsonPath('topics.0.baseline.complaints_source', 'topic')
        ->assertJsonPath('topics.0.baseline.lost', 0)->assertJsonPath('topics.0.baseline.lost_source', 'topic');
});

<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\AttentionAutoReply;
use App\Models\AttentionSuggestion;
use App\Models\User;
use App\Services\Attention\NightAttendant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

require_once __DIR__ . '/AloneSetup.php';

// «IA en WhatsApp» › «Atiende sola» (etapa D): solo el Admin la ve, la prende o la apaga (nace apagada; cada cambio queda en la
// auditoría), pone el tope y marca tema por tema «La IA puede contestar sola», con la guía de la etapa C (cuánto usaron las
// vendedoras su sugerencia tal cual). El marcador: cuántas respondió sola, cuántas pasaron a una persona y qué pasó después con
// esos pedidos. Base en memoria; Meta y OpenAI de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 22:00:00');
    Http::preventStrayRequests();
    Notification::fake();
    config(['services.openai.key' => '']);
    app()['env'] = 'local';
    solaBase();
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(function () {
    Carbon::setTestNow();
    app()['env'] = 'testing';
});

it('solo el Admin: el Gerente, la vendedora, el Master y la agencia no la ven, no la prenden ni marcan temas', function () {
    $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
    foreach ([2, 10, 4, 5] as $id) {
        Sanctum::actingAs(User::find($id));
        $this->getJson('/api/attention/alone')->assertForbidden();
        $this->putJson('/api/attention/alone/settings', ['enabled' => true])->assertForbidden();
        $this->putJson("/api/attention/alone/topics/{$tema->id}", ['on' => true])->assertForbidden();
    }
    expect(NightAttendant::settings()['enabled'])->toBeFalse()->and($tema->fresh()->auto_reply)->toBeFalse();

    Sanctum::actingAs(User::find(1));
    $this->getJson('/api/attention/alone')->assertOk()
        ->assertJsonPath('settings.enabled', false)                                   // nace apagada
        ->assertJsonPath('mode', 'example')
        ->assertJsonPath('secret', true)
        ->assertJsonPath('hours.off_now', true)
        ->assertJsonPath('hours.from', 8)->assertJsonPath('hours.to', 19)
        ->assertJsonPath('marked', 0)
        ->assertJsonPath('switched', null);
});

it('prenderla, apagarla, el tope y cada tema quedan en la auditoría', function () {
    $tema = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
    $this->putJson('/api/attention/alone/settings', ['enabled' => true])->assertOk()
        ->assertJsonPath('settings.enabled', true)->assertJsonPath('switched.on', true)->assertJsonPath('switched.by', 'Dueño');
    $this->putJson('/api/attention/alone/settings', ['daily' => 50])->assertOk()->assertJsonPath('settings.daily', 50);
    $this->putJson('/api/attention/alone/settings', ['daily' => 2])->assertStatus(422);
    $this->putJson("/api/attention/alone/topics/{$tema->id}", ['on' => true])->assertOk()->assertJsonPath('marked', 1)
        ->assertJsonPath('topics.0.on', true)->assertJsonPath('topics.0.answer', 'Te llega mañana mismo.');
    $this->putJson("/api/attention/alone/topics/{$tema->id}", ['on' => false])->assertOk()->assertJsonPath('marked', 0);
    $this->putJson('/api/attention/alone/settings', ['enabled' => false])->assertOk()->assertJsonPath('switched.on', false);

    expect(DB::table('inventory_audit_logs')->orderBy('id')->get()->map(fn ($r) => [$r->action, $r->user_id, json_decode($r->after, true)])->all())
        ->toBe([
            ['ia_atiende_sola_on', 1, ['on' => true]],
            ['ia_atiende_sola_tope', 1, ['daily' => 50]],
            ['ia_atiende_sola_tema', 1, ['on' => true]],
            ['ia_atiende_sola_tema', 1, ['on' => false]],
            ['ia_atiende_sola_off', 1, ['on' => false]],
        ]);
});

it('no deja marcar un tema por aprobar ni un consejo para la vendedora; al quitarlo del manual deja de contestarlo solo', function () {
    $pendiente = sugTema('Pendiente', 'Algo', 'pending');
    $llamada = sugTema('Cuándo llamar', 'Si duda del precio', 'approved', null, null, null, 'call');
    $bueno = sugTema('¿Cuándo llega?', 'Te llega mañana mismo.');
    $this->putJson("/api/attention/alone/topics/{$pendiente->id}", ['on' => true])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Primero aprueba'));
    $this->putJson("/api/attention/alone/topics/{$llamada->id}", ['on' => true])->assertStatus(422);
    $this->putJson("/api/attention/alone/topics/{$bueno->id}", ['on' => true])->assertOk();

    // en «Manual de atención», quitar el tema le saca la marca (si se vuelve a aprobar, se vuelve a marcar)
    $this->putJson("/api/attention/manual/items/{$bueno->id}", ['action' => 'remove', 'reason' => 'No es así'])->assertOk()
        ->assertJsonPath('item.auto_reply', false);
    $this->putJson("/api/attention/manual/items/{$bueno->id}", ['action' => 'approve'])->assertOk()->assertJsonPath('item.auto_reply', false);
    expect(NightAttendant::allowedTopics(1))->toHaveCount(0);
});

it('al marcar o desmarcar un tema no salta de lugar (en el teléfono, otro quedaría debajo del dedo)', function () {
    $temas = [sugTema('¿Cuándo llega?', 'Te llega mañana mismo.'), sugTema('¿Cómo se paga?', 'Lo pagas al recibir.'), sugTema('¿Qué talla?', 'Dime tu talla.')];
    $orden = fn ($board) => collect($board['topics'])->pluck('id')->all();
    $antes = $orden($this->getJson('/api/attention/alone')->assertOk()->json());

    $marcado = $this->putJson("/api/attention/alone/topics/{$temas[2]->id}", ['on' => true])->assertOk()->json();
    $desmarcado = $this->putJson("/api/attention/alone/topics/{$temas[2]->id}", ['on' => false])->assertOk()->json();

    expect($antes)->toBe([$temas[0]->id, $temas[1]->id, $temas[2]->id])
        ->and($orden($marcado))->toBe($antes)->and($marcado['topics'][2]['on'])->toBeTrue()
        ->and($orden($desmarcado))->toBe($antes);
});

it('la pantalla: los temas con la guía de la etapa C, lo de hoy, el marcador y lo último que pasó (sin datos del cliente)', function () {
    NightAttendant::save(['enabled' => true]);
    $tema = solaTema('¿Cuándo llega?', 'Te llega mañana mismo, dentro de nuestro horario.', null, '¿para cuándo me llega?');
    // la guía: las vendedoras usaron la sugerencia de ese tema tal cual 3 veces y la cambiaron 1
    foreach (['used', 'used', 'used', 'edited'] as $i => $outcome) {
        AttentionSuggestion::create(['client_id' => 800 + $i, 'message_id' => 8000 + $i, 'status' => 'ready', 'outcome' => $outcome, 'item_ids' => [$tema->id]]);
    }
    solaChat(810, '¿Para cuándo llega mi pedido?', 1, [], [], ['phone' => '+584140000810']);
    solaChat(811, '¿Eres un robot?', 1, [], [], ['phone' => '+584140000811']);
    solaCorrer();

    $board = $this->getJson('/api/attention/alone')->assertOk()->json();
    expect($board['score']['sent'])->toBe(1)->and($board['score']['person'])->toBe(1)
        ->and($board['score']['after']['sent'])->toBe(['orders' => 1, 'delivered' => 0, 'lost' => 0, 'open' => 1])
        ->and($board['score']['reasons'][0]['code'])->toBe('robot')
        ->and($board['today'])->toMatchArray(['asked' => 1, 'sent' => 1, 'daily' => 100])
        ->and($board['topics'][0])->toMatchArray(['id' => $tema->id, 'on' => true, 'sent' => 1])
        ->and($board['topics'][0]['suggestions'])->toMatchArray(['used' => 3, 'edited' => 1, 'ignored' => 0, 'ready' => false])
        ->and($board['goal'])->toBe(['uses' => 50, 'rate' => 80])
        ->and(collect($board['recent'])->pluck('status')->all())->toBe(['person', 'sent'])
        ->and($board['recent'][1])->toMatchArray(['order' => '#810', 'order_status' => 'Nuevo', 'text' => 'Te llega mañana mismo, dentro de nuestro horario.', 'example' => true])
        ->and(json_encode($board, JSON_UNESCAPED_UNICODE))->not->toContain('Carla')->not->toContain('Pérez')->not->toContain('+58414');
    expect(AttentionAutoReply::count())->toBe(2);
});

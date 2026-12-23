<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\AttentionSuggestion;
use App\Models\User;
use App\Services\Attention\ReplySuggester;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

require_once __DIR__ . '/SuggestionSetup.php';

// «IA en WhatsApp» › «Sugerencias» (etapa C): solo el Admin la ve, la prende o la apaga (nace apagada; cada cambio queda en la
// auditoría) y pone el tope del día. El marcador dice cuántas sugerencias usaron las vendedoras tal cual, cuántas cambiaron y
// cuántas ignoraron (para saber si la etapa D vale la pena), en total y por tema del manual. Base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    Http::preventStrayRequests();
    config(['services.openai.key' => '']);
    app()['env'] = 'local';
    sugBase();
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(function () {
    Carbon::setTestNow();
    app()['env'] = 'testing';
});

it('solo el Admin: el Gerente, la vendedora, el Master y la agencia no la ven ni la prenden', function () {
    foreach ([2, 10, 4, 5] as $id) {
        Sanctum::actingAs(User::find($id));
        $this->getJson('/api/attention/suggestions')->assertForbidden();
        $this->putJson('/api/attention/suggestions/settings', ['enabled' => true])->assertForbidden();
    }
    expect(ReplySuggester::settings()['enabled'])->toBeFalse();

    Sanctum::actingAs(User::find(1));
    $this->getJson('/api/attention/suggestions')->assertOk()
        ->assertJsonPath('settings.enabled', false)                                   // nace apagada
        ->assertJsonPath('mode', 'example')
        ->assertJsonPath('switched', null);
});

it('prenderla, apagarla y cambiar el tope queda en la auditoría', function () {
    $this->putJson('/api/attention/suggestions/settings', ['enabled' => true])->assertOk()
        ->assertJsonPath('settings.enabled', true)->assertJsonPath('switched.on', true)->assertJsonPath('switched.by', 'Dueño');
    $this->putJson('/api/attention/suggestions/settings', ['enabled' => true])->assertOk();          // igual que antes: no se anota
    $this->putJson('/api/attention/suggestions/settings', ['daily' => 50])->assertOk()->assertJsonPath('settings.daily', 50);
    $this->putJson('/api/attention/suggestions/settings', ['daily' => 5])->assertStatus(422);
    $this->putJson('/api/attention/suggestions/settings', ['enabled' => false])->assertOk()->assertJsonPath('switched.on', false);

    expect(DB::table('inventory_audit_logs')->orderBy('id')->get()->map(fn ($r) => [$r->action, $r->user_id, json_decode($r->before, true), json_decode($r->after, true)])->all())
        ->toBe([
            ['ia_sugerencias_on', 1, ['on' => false], ['on' => true]],
            ['ia_sugerencias_tope', 1, ['daily' => 300], ['daily' => 50]],
            ['ia_sugerencias_off', 1, ['on' => true], ['on' => false]],
        ])
        ->and(ReplySuggester::settings())->toBe(['enabled' => false, 'daily' => 50]);
});

it('el marcador: tal cual, cambiadas e ignoradas de los últimos 30 días, por tema; lo de hoy y lo que frenó la revisión', function () {
    config(['services.openai.prices' => []]);
    $cuando = sugTema('¿Cuándo llega?', 'Te llega hoy mismo.');
    $caro = sugTema('Está caro', 'Lo pagas al recibirlo.', 'corrected', 1, null, 'Lo revisas y lo pagas al recibirlo.', 'objection');
    sugTema('Por aprobar', 'x', 'pending');
    $n = 0;
    $make = function (string $status, ?string $outcome, array $items = [], int $daysAgo = 0, array $extra = []) use (&$n) {
        $n++;
        $at = now()->subDays($daysAgo)->subMinutes($n);

        return AttentionSuggestion::forceCreate($extra + ['client_id' => $n, 'message_id' => $n, 'status' => $status, 'text' => 'x', 'item_ids' => $items,
            'outcome' => $outcome, 'tokens_in' => 100, 'tokens_out' => 20, 'model' => 'gpt-6-luna', 'created_at' => $at, 'updated_at' => $at]);
    };
    foreach (['used', 'used', 'used', 'edited', 'ignored'] as $o) {
        $make('ready', $o, [$cuando->id], 2);
    }
    $make('ready', 'ignored', [$caro->id], 3);
    $make('ready', 'used', [], 1);
    $make('ready', 'used', [$cuando->id], 40);                                        // de hace 40 días: no cuenta
    $make('ready', 'expired', [$cuando->id], 1);                                      // quedó vieja: no cuenta
    $make('ready', null, [$cuando->id]);                                              // todavía nadie contestó (hoy)
    $make('blocked', null, [], 0, ['text' => null, 'raw_text' => 'Cuesta $30', 'reason' => 'Un monto en dólares']);
    $make('none', null);

    $res = $this->getJson('/api/attention/suggestions')->assertOk();

    $res->assertJsonPath('score', ['used' => 4, 'edited' => 1, 'ignored' => 2, 'pending' => 1, 'blocked' => 1, 'none' => 1, 'failed' => 0])
        ->assertJsonPath('days', 30)
        ->assertJsonPath('goal', ['uses' => 50, 'rate' => 80])
        ->assertJsonPath('approved_topics', 2)
        ->assertJsonPath('today.count', 3)                                             // las de hoy: la pendiente, la frenada y la «none»
        ->assertJsonPath('today.tokens_in', 300)->assertJsonPath('today.tokens_out', 60)
        ->assertJsonPath('today.usd', null)                                            // sin precio del modelo: nunca se inventa
        ->assertJsonPath('no_topic', ['used' => 1, 'edited' => 0, 'ignored' => 0])
        ->assertJsonPath('blocked.0.reason', 'Un monto en dólares')->assertJsonPath('blocked.0.text', 'Cuesta $30');
    expect($res->json('topics'))->toBe([
        ['id' => $cuando->id, 'topic' => '¿Cuándo llega?', 'kind' => 'question', 'product' => null, 'used' => 3, 'edited' => 1, 'ignored' => 1, 'ready' => false],
        ['id' => $caro->id, 'topic' => 'Está caro', 'kind' => 'objection', 'product' => 'Comprimax®', 'used' => 0, 'edited' => 0, 'ignored' => 1, 'ready' => false],
    ]);
});

it('«Listo para soltar»: el tema que llegó a 50 usadas, cambiadas o ignoradas, con el 80 % o más tal cual', function () {
    $listo = sugTema('¿Cuándo llega?', 'Te llega hoy mismo.');
    $pocas = sugTema('¿Qué talla?', 'Dime tu talla de siempre.');
    $cambia = sugTema('Está caro', 'Lo pagas al recibirlo.', 'approved', null, null, null, 'objection');
    $n = 0;
    $make = function (int $item, string $outcome, int $times) use (&$n) {
        foreach (range(1, $times) as $_) {
            $n++;
            AttentionSuggestion::forceCreate(['client_id' => $n, 'message_id' => $n, 'status' => 'ready', 'text' => 'x', 'item_ids' => [$item], 'outcome' => $outcome,
                'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        }
    };
    $make($listo->id, 'used', 40);                   // 40 de 50 = 80 %: listo
    $make($listo->id, 'edited', 10);
    $make($pocas->id, 'used', 49);                   // todas tal cual, pero 49: todavía no
    $make($cambia->id, 'used', 39);                  // 39 de 50 = 78 %: todavía no
    $make($cambia->id, 'ignored', 11);

    $ready = collect($this->getJson('/api/attention/suggestions')->assertOk()->json('topics'))->pluck('ready', 'id')->all();

    expect([$ready[$listo->id], $ready[$pocas->id], $ready[$cambia->id]])->toBe([true, false, false]);
});

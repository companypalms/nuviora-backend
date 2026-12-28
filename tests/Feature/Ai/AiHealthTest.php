<?php

use App\Services\Ai\AiHealth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

// .234 (dinero-3 = ia-2; dueño, 14/12/2026): cada llamada a OpenAI que vuelve con error o sin conexión se anota, de
// cualquier parte del sistema, sin tocar los lugares que la llaman; «Tu día» dice «La IA falló N veces hoy». Nunca rompe la
// llamada. OpenAI es de mentira (Http::fake); base en memoria.

beforeEach(function () {
    (require database_path('migrations/2026_12_15_131323_create_ai_failures_table.php'))->up();
    $this->openai = fn (array $body, string $url = 'https://api.openai.com/v1/responses') => rescue(fn () => Http::withToken('sk-prueba')->post($url, $body), null, false);
    $this->formato = fn (string $name) => ['model' => 'gpt-6-luna', 'text' => ['format' => ['type' => 'json_schema', 'name' => $name, 'strict' => true, 'schema' => []]]];
});

afterEach(fn () => Carbon::setTestNow());

it('un 429 de OpenAI se anota con su parte, su estado y su mensaje (nunca lo que se mandó)', function () {
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Rate limit reached for gpt-6-luna']], 429)]);
    ($this->openai)(($this->formato)('comprobante_de_pago') + ['input' => 'datos bancarios del cliente']);

    $row = DB::table('ai_failures')->first();
    expect(DB::table('ai_failures')->count())->toBe(1)
        ->and([$row->area, $row->place, $row->status])->toBe(['comprobantes', 'comprobante_de_pago', 429])
        ->and($row->message)->toContain('Rate limit')->not->toContain('datos bancarios');
});

it('sin conexión: status vacío y «Sin conexión»', function () {
    Http::fake(['api.openai.com/*' => Http::failedConnection('cURL error 7: Failed to connect')]);
    ($this->openai)(($this->formato)('analisis_campanas'));

    $row = DB::table('ai_failures')->first();
    expect([$row->area, $row->status])->toBe(['análisis de campañas', null])
        ->and($row->message)->toStartWith('Sin conexión: ');
});

it('lo que salió bien y lo que no es de OpenAI no se anota', function () {
    Http::fake(['api.openai.com/*' => Http::response(['ok' => true], 200), 'n8n.prueba/*' => Http::response('caído', 500)]);
    ($this->openai)(($this->formato)('reporte_negocio'));
    rescue(fn () => Http::post('https://n8n.prueba/estados', ['x' => 1]), null, false);
    expect(DB::table('ai_failures')->count())->toBe(0);
});

it('la parte de cada llamada: el asistente, la voz, la ayuda de los editores y el plan de compras', function () {
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'falló']], 500)]);
    ($this->openai)(['model' => 'x', 'tools' => [['type' => 'function', 'name' => 'ventas']]]);
    rescue(fn () => Http::withToken('k')->attach('file', 'audio', 'nota.ogg')->post('https://api.openai.com/v1/audio/transcriptions', ['model' => 'whisper']), null, false);
    ($this->openai)(['model' => 'x', 'input' => 'hola']);
    ($this->openai)(($this->formato)('revision_plan'));
    ($this->openai)(($this->formato)('formato_nuevo'));

    expect(DB::table('ai_failures')->orderBy('id')->pluck('area')->all())
        ->toBe(['asistente', 'voz y videos', 'ayuda de los editores', 'plan de compras', 'otras']);
});

it('today(): solo lo de hoy, por parte, y lo último con su hora', function () {
    Carbon::setTestNow('2026-12-15 10:42:00');
    DB::table('ai_failures')->insert([
        ['area' => 'reportes', 'place' => 'reporte_negocio', 'status' => 500, 'message' => 'viejo', 'created_at' => '2026-12-14 23:00:00'],
        ['area' => 'comprobantes', 'place' => 'comprobante_de_pago', 'status' => 429, 'message' => 'Rate limit', 'created_at' => '2026-12-15 09:10:00'],
        ['area' => 'reportes', 'place' => 'reporte_negocio', 'status' => 401, 'message' => 'Incorrect API key', 'created_at' => '2026-12-15 10:40:00'],
    ]);
    // (sin la cola de comprobantes en esta base, «Sin revisar» da 0: lo demás se cuenta igual)
    $today = app(AiHealth::class)->today();
    expect($today['total'])->toBe(2)
        ->and($today['by_area'])->toBe(['comprobantes' => 1, 'reportes' => 1])
        ->and($today['last_at'])->toBe('10:40')
        ->and($today['last_message'])->toBe('OpenAI respondió 401: Incorrect API key')
        ->and($today['receipts_unreviewed'])->toBe(0);
});

it('dentro de quietConnections no se anota el corte (sí el 429), y la bandera se apaga sola aunque salte una excepción', function () {
    Http::fake(['api.openai.com/v1/responses' => Http::sequence()
        ->pushFailedConnection('cURL error 28: Operation timed out')
        ->push(['error' => ['message' => 'Rate limit']], 429)
        ->pushFailedConnection('cURL error 28')
        ->pushFailedConnection('cURL error 7')]);

    AiHealth::quietConnections(fn () => ($this->openai)(($this->formato)('comprobante_de_pago')));
    AiHealth::quietConnections(fn () => ($this->openai)(($this->formato)('comprobante_de_pago')));
    expect(DB::table('ai_failures')->count())->toBe(1);

    rescue(fn () => AiHealth::quietConnections(fn () => Http::post('https://api.openai.com/v1/responses', ($this->formato)('relectura'))), null, false);
    ($this->openai)(($this->formato)('relectura'));
    expect(DB::table('ai_failures')->count())->toBe(2);
});

it('sin la tabla ai_failures, el error no le llega a quien llamó', function () {
    Schema::drop('ai_failures');
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Rate limit']], 429)]);
    $response = Http::withToken('sk')->post('https://api.openai.com/v1/responses', ($this->formato)('comprobante_de_pago'));
    expect($response->status())->toBe(429);
});

it('una foto dañada en la puerta del comprobante (400) no es una falla de la IA; lo demás de esa lectura, sí', function (int $status, string $format, int $n) {
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'x']], $status)]);
    ($this->openai)(($this->formato)($format));
    expect(DB::table('ai_failures')->count())->toBe($n);
})->with([[400, 'foto_comprobante', 0], [429, 'foto_comprobante', 1], [500, 'foto_comprobante', 1], [400, 'comprobante_de_pago', 1]]);

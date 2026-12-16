<?php

// La IA en WhatsApp, etapa D («La IA atiende sola», de noche y en lo simple): la base en memoria y lo que usan sus pruebas. Se
// arma sobre la de la etapa C (SuggestionSetup.php: el manual, la ficha de Comprimax, las vendedoras, la tasa y los chats de
// prueba). Meta y OpenAI son de mentira (Http::fake): nada sale de esta PC.
// No es una prueba (Pest solo corre los archivos que terminan en «Test.php»): cada prueba lo carga con require_once.

use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Services\Attention\NightAttendant;
use App\Services\Attention\ReplySuggester;
use App\Services\WhatsApp\WebhookSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/SuggestionSetup.php';

/** Lo de la etapa C, más los estados que faltan, el historial del pedido, la etapa B y la tabla nueva (con sus columnas, también las de la E). */
function solaBase(): void
{
    sugBase();
    foreach ([7 => 'Asignado a vendedor', 8 => 'Llamado 1', 9 => 'Novedades'] as $id => $name) {
        DB::table('statuses')->insert(['id' => $id, 'description' => $name]);
    }
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action')->nullable(), $t->text('description')->nullable(), $t->json('properties')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_15_235000_create_button_confirmations_table.php'))->up();
    (require database_path('migrations/2026_12_15_235200_create_attention_auto_replies_table.php'))->up();
    (require database_path('migrations/2026_12_15_235210_add_candidate_to_attention_auto_replies_table.php'))->up();
    // etapa E («La IA atiende a todos»): «La IA lo atiende siempre» y de qué etapa es cada fila (vacías: la D sigue igual)
    (require database_path('migrations/2026_12_16_090000_add_always_to_attention.php'))->up();
    config(['services.whatsapp.app_secret' => 'secreto-de-prueba', 'services.whatsapp.access_token' => 'token-de-prueba',
        'services.whatsapp.phone_number_id' => 'P1', 'services.whatsapp.waba_id' => 'W1']);
    app()->instance('sola.meta', ['rechaza' => false, 'n' => 0]);
    Http::fake(['graph.facebook.com/v21.0/P1/messages' => function () {
        $meta = app('sola.meta');
        if ($meta['rechaza']) {
            return Http::response(['error' => ['code' => 131047, 'message' => 'Re-engagement message']], 400);
        }
        app()->instance('sola.meta', ['rechaza' => false, 'n' => $meta['n'] + 1]);

        return Http::response(['messages' => [['id' => 'wamid.SOLA' . ($meta['n'] + 1)]]]);
    }]);
}

/** El interruptor «La IA atiende sola» (nace apagado), con su tope por día. */
function solaEncender(bool $on = true, int $daily = 100): void
{
    Setting::set(NightAttendant::SETTING, ['enabled' => $on, 'daily' => $daily]);
}

/** Meta rechaza (o no) los mensajes que salen. */
function solaMetaRechaza(bool $rechaza = true): void
{
    app()->instance('sola.meta', ['rechaza' => $rechaza, 'n' => app('sola.meta')['n']]);
}

/** Un tema aprobado del manual, marcado «La IA puede contestar sola». */
function solaTema(string $topic, string $answer, ?int $product = null, ?string $says = null, string $status = 'approved', ?string $owner = null, string $kind = 'question'): AttentionManualItem
{
    $item = sugTema($topic, $answer, $status, $product, $says, $owner, $kind);
    expect(NightAttendant::setTopic($item, true, 1))->toBeNull();

    return $item->fresh();
}

/** El mensaje del cliente llega por la entrada de Meta (con la firma buena, salvo que se diga otra cosa). */
function solaLlega(WhatsappMessage $m, string $firma = WebhookSignature::OK, bool $boton = false, int $juntos = 1): void
{
    app(NightAttendant::class)->onIncoming($m, $firma, $boton, $juntos);
}

/** Un chat de prueba (sugChat) cuyo último mensaje del cliente llegó por la entrada de Meta hace $minutes minutos. */
function solaChat(int $id, string $texto, float $minutes = 1, array $antes = [], array $order = [], array $client = []): WhatsappMessage
{
    sugChat($id, $antes, $order, $client);
    $m = sugMensaje($id, 'c', $texto, $minutes);
    solaLlega($m);

    return $m;
}

/**
 * La IA de mentira que, mientras «piensa», hace $durante (el dueño la apaga, desmarca el tema…) y después contesta. Va antes que
 * cualquier sugIa de la prueba (el primer Http::fake que coincide es el que contesta).
 */
function solaIaMientras(callable $durante, string $respuesta, array $temas): void
{
    config(['services.openai.key' => 'sk-prueba']);
    app()->instance('sola.ia.mientras', [$durante, $respuesta, $temas]);
    if (app()->bound('sug.ia.fake')) {
        return; // ya está registrada: solo cambia lo que hace y lo que contesta
    }
    app()->instance('sug.ia.fake', true);
    Http::fake(['api.openai.com/*' => function () {
        [$durante, $respuesta, $temas] = app('sola.ia.mientras');
        $durante();

        return Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text',
            'text' => json_encode(['respuesta' => $respuesta, 'sabe' => true, 'temas' => $temas])]]]],
            'usage' => ['input_tokens' => 200, 'output_tokens' => 40]]);
    }]);
}

/** Corre la vuelta de cada minuto (atencion:responder-sola). */
function solaCorrer(): array
{
    return app(NightAttendant::class)->run();
}

/** La fila del mensaje (lo que pasó con él). */
function solaFila(WhatsappMessage $m): ?AttentionAutoReply
{
    return AttentionAutoReply::where('message_id', $m->id)->first();
}

/** Los textos que salieron por Meta. */
function solaEnviados(): array
{
    return collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/P1/messages'))->map(fn ($p) => $p[0]->data()['text']['body'] ?? null)->values()->all();
}

/** Cuántas veces se llamó a OpenAI. */
function solaLlamadasIa(): int
{
    return collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'api.openai.com'))->count();
}

/**
 * Tres temas marcados con su pregunta y su respuesta ([pregunta, respuesta, id]): el primero es $tema («¿Cuándo llega?»). Para una
 * conversación larga sin repetir la misma respuesta (la misma respuesta aprobada no le sale dos veces al mismo cliente en 24 horas).
 */
function solaTresTemas(AttentionManualItem $tema): array
{
    $lavar = solaTema('¿Se puede lavar?', 'Se lava a mano, con agua fría y jabón suave.');
    $talla = solaTema('¿Qué talla pido?', 'Escríbeme tu medida de cintura y te digo la talla exacta.');

    return [['¿Cuándo llega?', ReplySuggester::answerOf($tema), (int) $tema->id], ['¿Se puede lavar en lavadora?', ReplySuggester::answerOf($lavar), (int) $lavar->id],
        ['¿Qué talla me queda?', ReplySuggester::answerOf($talla), (int) $talla->id]];
}

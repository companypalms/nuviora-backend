<?php

// La IA en WhatsApp, etapa C («La IA sugiere, la vendedora decide»): la base en memoria y los chats de prueba que usan sus
// pruebas. Se arma sobre la del «Manual de atención» (ManualSetup.php: la ficha de Comprimax, las vendedoras, la tasa).
// No es una prueba (Pest solo corre los archivos que terminan en «Test.php»): cada prueba lo carga con require_once.

use App\Models\AttentionManualItem;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Services\Attention\ReplySuggester;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/ManualSetup.php';

/** Lo del manual, más lo que lee la sugerencia del chat y del pedido, la pregunta «¿Te lo entregaron?» y la tabla nueva. */
function sugBase(): void
{
    mdaBase();
    Schema::table('clients', fn ($t) => [$t->unsignedBigInteger('agent_id')->nullable(), $t->timestamp('last_whatsapp_received_at')->nullable()]);
    Schema::table('orders', fn ($t) => [$t->text('location')->nullable(), $t->unsignedBigInteger('city_id')->nullable()]);
    Schema::table('order_products', fn ($t) => [$t->string('showable_name')->nullable(), $t->string('title')->nullable(), $t->string('size')->nullable()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'),
        $t->string('entity_type')->nullable(), $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(),
        $t->text('reason')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_15_070853_create_delivery_checks_and_pay_notices.php'))->up();
    (require database_path('migrations/2026_12_15_235100_create_attention_suggestions_table.php'))->up();
    // etapa E (revisión): si el pedido era simple al pedir la sugerencia (lo de las vendedoras se compara solo con esos)
    (require database_path('migrations/2026_12_16_090100_add_simple_to_attention_suggestions.php'))->up();
}

/** El interruptor «Sugerencias de la IA» (nace apagado), con su tope por día. */
function sugEncender(bool $on = true, int $daily = 300): void
{
    Setting::set(ReplySuggester::SETTING, ['enabled' => $on, 'daily' => $daily]);
}

/**
 * Un chat de prueba: Carla Pérez (cliente $id) con su pedido abierto $id de Comprimax (de la vendedora $seller, en «Nuevo», a
 * domicilio en Caracas, 30 US$) y sus mensajes: [quién, texto, hace cuántos minutos, lo demás]; quién = c (cliente), v
 * (vendedora), auto (plantilla) o sys (sistema).
 */
function sugChat(int $id, array $messages, array $order = [], array $client = [], int $seller = 10, ?int $product = 1): void
{
    DB::table('clients')->insert(array_merge(['id' => $id, 'first_name' => 'Carla', 'last_name' => 'Pérez', 'phone' => '+584141112233',
        'address1' => 'Av. Libertador 45', 'address2' => 'Edificio Lido, piso 7', 'agent_id' => $seller, 'last_whatsapp_received_at' => now()->subMinutes(5),
        'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)], $client));
    DB::table('orders')->insert(array_merge(['id' => $id, 'name' => "#{$id}", 'status_id' => 1, 'client_id' => $id, 'agent_id' => $seller, 'city_id' => 1,
        'current_total_price' => 30, 'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)], $order));
    if ($product) {
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'quantity' => 1, 'showable_name' => 'Comprimax®', 'size' => 'M']);
    }
    foreach ($messages as $m) {
        sugMensaje($id, ...$m);
    }
}

/** Un mensaje del chat del cliente $client (de su pedido $client), hace $minutes minutos. */
function sugMensaje(int $client, string $who, ?string $body, float $minutes = 1, array $extra = []): WhatsappMessage
{
    $at = now()->subSeconds((int) round($minutes * 60));

    return WhatsappMessage::forceCreate($extra + [
        'client_id' => $client, 'order_id' => $client, 'body' => $body, 'is_from_client' => $who === 'c',
        'message_type' => ['c' => WhatsappMessage::TYPE_INCOMING, 'v' => WhatsappMessage::TYPE_AGENT, 'auto' => WhatsappMessage::TYPE_AUTOMATED, 'sys' => WhatsappMessage::TYPE_SYSTEM][$who],
        'status' => $who === 'c' ? 'delivered' : 'sent', 'sent_at' => $at, 'created_at' => $at, 'updated_at' => $at,
    ]);
}

/** Un tema del manual (por aprobar, aprobado, corregido o quitado), de un producto o para todos. */
function sugTema(string $topic, string $answer, string $status = 'approved', ?int $product = null, ?string $says = null, ?string $owner = null, string $kind = 'question'): AttentionManualItem
{
    return AttentionManualItem::create(['run_id' => 1, 'kind' => $kind, 'product_id' => $product, 'topic' => $topic, 'client_says' => $says,
        'answer' => $answer, 'owner_text' => $owner, 'seen' => 3, 'seen_delivered' => 2, 'seen_cancelled' => 1, 'status' => $status]);
}

/**
 * La IA de mentira: contesta lo último que se le dijo aquí (respuesta, sabe, temas), con sus tokens. Http::fake se registra una
 * sola vez por prueba (el primero que coincide es el que contesta): las llamadas siguientes solo cambian lo que contesta.
 */
function sugIa(string $respuesta, bool $sabe = true, array $temas = [], int $tokensIn = 200, int $tokensOut = 40): void
{
    config(['services.openai.key' => 'sk-prueba']);
    app()->instance('sug.ia', ['respuesta' => $respuesta, 'sabe' => $sabe, 'temas' => $temas, 'in' => $tokensIn, 'out' => $tokensOut]);
    if (app()->bound('sug.ia.fake')) {
        return;
    }
    app()->instance('sug.ia.fake', true);
    Http::fake(['api.openai.com/*' => function () {
        $r = app('sug.ia');

        return Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text',
            'text' => json_encode(['respuesta' => $r['respuesta'], 'sabe' => $r['sabe'], 'temas' => $r['temas']])]]]],
            'usage' => ['input_tokens' => $r['in'], 'output_tokens' => $r['out']]]);
    }]);
}

/** Pide la sugerencia del chat de ese cliente como lo hace la pantalla (quien mira: la vendedora 10). */
function sugPedir(int $client, int $viewer = 10): array
{
    return app(ReplySuggester::class)->forClient(\App\Models\Client::find($client), null, \App\Models\User::find($viewer));
}

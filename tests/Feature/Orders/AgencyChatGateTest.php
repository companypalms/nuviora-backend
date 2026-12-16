<?php

use App\Events\InternalMessageSent;
use App\Services\AgencyChatGate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// pedidos-13 (el mismo que diseno-9): el candado del chat interno de la agencia (secciones/pedidos-y-reparto › regla 69).
// Con 5 conversaciones o más esperando su respuesta (el último mensaje no es suyo), la agencia no usa nada del sistema
// hasta que conteste. Cuentan solo las de sus pedidos abiertos: las de un pedido «Entregado», «Cancelado» o «Rechazado» no.
// La cuenta se guarda 10 segundos y se borra cuando alguien escribe en una conversación de la agencia, así contestar la
// desbloquea en ese momento. En una base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    Schema::table('internal_conversations', fn ($t) => $t->timestamp('last_message_at')->nullable());
    Schema::table('internal_messages', function ($t) {
        $t->text('body')->nullable();
        foreach (['attachment_path', 'attachment_name', 'attachment_mime', 'attachment_kind'] as $c) {
            $t->string($c)->nullable();
        }
        $t->unsignedBigInteger('attachment_size')->nullable();
        $t->timestamp('read_at')->nullable();
    });
    Event::fake([InternalMessageSent::class]);
    Carbon::setTestNow('2026-12-15 10:00:00');

    // Una ruta cualquiera del sistema, detrás del candado (la de verdad es todo el grupo de routes/api.php)
    Route::middleware(['auth:sanctum', 'agency.gate'])->get('/api/prueba-candado', fn () => response()->json(['ok' => true]));

    $this->agencia = PedidosBase::rol('Agencia', 'Agencia 20', 20);
    $this->vendedora = PedidosBase::rol('Vendedor', 'Vendedora 30', 30);
});

/**
 * Una conversación de un pedido de la agencia 20 y la vendedora 30 en ese estado. $ultimo: quién escribió el último mensaje
 * («vendedora» o «agencia»), o null si la conversación no tiene mensajes. Devuelve el id de la conversación.
 */
function chatCandado(string $estado, ?string $ultimo = 'vendedora'): int
{
    $pedido = PedidosBase::pedidoEn($estado, ['agency_id' => 20, 'agent_id' => 30]);
    $id = DB::table('internal_conversations')->insertGetId(['order_id' => $pedido->id, 'last_message_at' => now(),
        'created_at' => now(), 'updated_at' => now()]);
    if ($ultimo !== null) {
        DB::table('internal_messages')->insert(['conversation_id' => $id, 'sender_id' => 30, 'body' => '¿Cuándo sale?',
            'created_at' => now(), 'updated_at' => now()]);
    }
    if ($ultimo === 'agencia') {
        DB::table('internal_messages')->insert(['conversation_id' => $id, 'sender_id' => 20, 'body' => 'Hoy en la tarde',
            'created_at' => now(), 'updated_at' => now()]);
    }

    return $id;
}

/** Cinco pedidos abiertos con la vendedora esperando respuesta: 2 «Asignar a agencia», 2 «En ruta» y 1 «Novedades». */
function cincoAbiertasCandado(): array
{
    return array_map(fn ($estado) => chatCandado($estado),
        ['Asignar a agencia', 'Asignar a agencia', 'En ruta', 'En ruta', 'Novedades']);
}

it('no cuenta las conversaciones de pedidos entregados, cancelados ni rechazados', function () {
    chatCandado('Entregado');
    chatCandado('Cancelado');
    chatCandado('Rechazado');
    chatCandado('Asignar a agencia');
    chatCandado('En ruta');

    expect(AgencyChatGate::pendingCount($this->agencia))->toBe(2)
        ->and(AgencyChatGate::isBlocked($this->agencia))->toBeFalse();

    Sanctum::actingAs($this->agencia);
    $this->getJson('/api/prueba-candado')->assertOk();
});

it('con 5 de pedidos abiertos la bloquea: el sistema contesta 423 con cuántas faltan para seguir', function () {
    cincoAbiertasCandado();

    expect(AgencyChatGate::pendingCount($this->agencia))->toBe(5)
        ->and(AgencyChatGate::isBlocked($this->agencia))->toBeTrue();

    Sanctum::actingAs($this->agencia);
    $this->getJson('/api/prueba-candado')->assertStatus(423)->assertJson([
        'message' => 'Tienes mensajes del chat interno sin responder. Respóndelos para seguir usando el sistema.',
        'agency_chat_gate' => true,
        'pending_count' => 5,
        'threshold' => 5,
        'to_unlock' => 1,
    ]);
});

it('no cuenta las conversaciones cuyo último mensaje es de la agencia', function () {
    chatCandado('Asignar a agencia');
    chatCandado('En ruta');
    chatCandado('Novedades');
    chatCandado('Asignar a agencia', 'agencia');
    chatCandado('En ruta', 'agencia');

    expect(AgencyChatGate::pendingCount($this->agencia))->toBe(3);
});

it('una conversación sin mensajes no cuenta', function () {
    chatCandado('Asignar a agencia', null);

    expect(AgencyChatGate::pendingCount($this->agencia))->toBe(0);
});

it('guarda la cuenta 10 segundos: una respuesta escrita por fuera se nota a los 11', function () {
    $ids = cincoAbiertasCandado();
    expect(AgencyChatGate::pendingCount($this->agencia))->toBe(5);

    // La respuesta entra directo en la base (sin pasar por el chat, que borraría la cuenta guardada)
    DB::table('internal_messages')->insert(['conversation_id' => $ids[0], 'sender_id' => 20, 'body' => 'Listo',
        'created_at' => now(), 'updated_at' => now()]);
    expect(AgencyChatGate::pendingCount($this->agencia))->toBe(5);

    $this->travel(11)->seconds();
    expect(AgencyChatGate::pendingCount($this->agencia))->toBe(4);
});

it('contestar en el chat la desbloquea en ese momento, sin esperar los 10 segundos', function () {
    $ids = cincoAbiertasCandado();
    Sanctum::actingAs($this->agencia);
    $this->getJson('/api/prueba-candado')->assertStatus(423);

    $this->postJson("/api/internal-chat/conversations/{$ids[2]}/messages", ['body' => 'Listo'])->assertCreated();

    $this->getJson('/api/prueba-candado')->assertOk();
});

it('«gate-status» trae la lista solo mientras está bloqueada, con cuántas tiene que contestar', function () {
    $ids = cincoAbiertasCandado();
    Sanctum::actingAs($this->agencia);

    $bloqueada = $this->getJson('/api/internal-chat/gate-status')->assertOk();
    expect($bloqueada->json())->toMatchArray(['blocked' => true, 'pending_count' => 5, 'threshold' => 5, 'to_unlock' => 1])
        ->and($bloqueada->json('conversations'))->toHaveCount(5)
        ->and(array_column($bloqueada->json('conversations'), 'conversation_id'))->toEqualCanonicalizing($ids);

    $this->postJson("/api/internal-chat/conversations/{$ids[0]}/messages", ['body' => 'Sale hoy'])->assertCreated();

    expect($this->getJson('/api/internal-chat/gate-status')->assertOk()->json())
        ->toMatchArray(['blocked' => false, 'pending_count' => 4, 'to_unlock' => 0, 'conversations' => []]);
});

it('con 7 pendientes tiene que contestar 3 para seguir', function () {
    cincoAbiertasCandado();
    chatCandado('Asignado a repartidor');
    chatCandado('Novedad Solucionada');
    Sanctum::actingAs($this->agencia);

    expect($this->getJson('/api/internal-chat/gate-status')->json())->toMatchArray(['blocked' => true, 'pending_count' => 7, 'to_unlock' => 3]);
    $this->getJson('/api/prueba-candado')->assertStatus(423)->assertJson(['pending_count' => 7, 'to_unlock' => 3]);
});

it('cuando la vendedora escribe la 5.ª sin respuesta, el siguiente pedido de la agencia ya la bloquea', function () {
    chatCandado('Asignar a agencia');
    chatCandado('Asignar a agencia');
    chatCandado('En ruta');
    chatCandado('Novedades');
    $quinta = chatCandado('En ruta', 'agencia');

    Sanctum::actingAs($this->agencia);
    $this->getJson('/api/prueba-candado')->assertOk(); // 4: pasa, y la cuenta queda guardada

    Sanctum::actingAs($this->vendedora);
    $this->postJson("/api/internal-chat/conversations/{$quinta}/messages", ['body' => '¿Y este?'])->assertCreated();

    Sanctum::actingAs($this->agencia);
    $this->getJson('/api/prueba-candado')->assertStatus(423)->assertJson(['pending_count' => 5]);
});

it('a la vendedora nunca la frena', function () {
    cincoAbiertasCandado();

    expect(AgencyChatGate::isBlocked($this->vendedora))->toBeFalse();

    Sanctum::actingAs($this->vendedora);
    $this->getJson('/api/prueba-candado')->assertOk();
    expect($this->getJson('/api/internal-chat/gate-status')->assertOk()->json())
        ->toMatchArray(['blocked' => false, 'pending_count' => 0, 'conversations' => []]);
});

it('revisión en pantalla: contestar deja leído lo que le escribieron (la campanita del chat ya no lo cuenta)', function () {
    $id = chatCandado('Asignar a agencia');
    Sanctum::actingAs($this->agencia);

    $this->postJson("/api/internal-chat/conversations/{$id}/messages", ['body' => 'Recibido, gracias'])->assertCreated();

    expect(DB::table('internal_messages')->where('conversation_id', $id)->where('sender_id', 30)->value('read_at'))->not->toBeNull()
        // lo que escribió la agencia sigue sin leer para la vendedora
        ->and(DB::table('internal_messages')->where('conversation_id', $id)->where('sender_id', 20)->value('read_at'))->toBeNull();
});

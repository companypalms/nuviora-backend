<?php

use App\Models\Order;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\ConversationBucketService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// Chats de WhatsApp (.240, whatsapp-16; dueño, 14/12/2026: «persona contra automático»): «Los mensajes automáticos sacan
// un chat de «Atención»». Las pestañas cuentan solo lo que escribe una persona (el cliente o alguien nuestro); los automáticos y
// el aviso «Orden …» no son respuesta. Vale desde el corte (whatsapp.solo_personas_desde, la hora de publicar); lo de antes
// cuenta como antes. La lista (SQL), los contadores y el cálculo en PHP coinciden. Pregunta del 15/12 (recomendada, mientras
// el dueño contesta): el botón que toca el cliente en «¿Te lo entregaron?» cuenta como mensaje del cliente.

const BK_AGENTE = WhatsappMessage::TYPE_AGENT;
const BK_AUTO = WhatsappMessage::TYPE_AUTOMATED;
const BK_CLIENTE = WhatsappMessage::TYPE_INCOMING;
const BK_SISTEMA = WhatsappMessage::TYPE_SYSTEM;

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 12:00:00');
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    Setting::set(WhatsappMessage::HUMAN_SINCE_SETTING, '2026-12-15 00:00:00');
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
});

afterEach(fn () => Carbon::setTestNow());

/** Un cliente de Gigi con un pedido (abierto o Entregado) y esos mensajes [del cliente, tipo, hora]. */
function bkChat(int $id, bool $entregado, array $mensajes): void
{
    ChatsBase::cliente($id, 7, '+58412' . str_pad((string) $id, 7, '0', STR_PAD_LEFT), "Cliente {$id}");
    ChatsBase::pedido(100 + $id, $id, 7, $entregado ? 'Entregado' : 'Llamado 1');
    foreach ($mensajes as [$delCliente, $tipo, $hora, $extra]) {
        ChatsBase::mensaje($id, $delCliente, $tipo, $hora, ($extra ?? []) + ['order_id' => 100 + $id]);
    }
}

/** La pestaña de ese chat según el listado (SQL), según el cálculo en PHP y según la fila del listado. */
function bkPestanas($test, int $clientId): array
{
    Sanctum::actingAs($test->admin);
    $sql = null;
    foreach (['requires_attention', 'follow_up', 'closed'] as $b) {
        $ids = collect($test->getJson("/api/whatsapp-crm/conversations?bucket={$b}")->assertOk()->json('data'))->pluck('client_id')->all();
        if (in_array($clientId, $ids, true)) {
            expect($sql)->toBeNull(); // en una sola pestaña
            $sql = $b;
        }
    }
    $row = collect($test->getJson('/api/whatsapp-crm/conversations')->json('data'))->firstWhere('client_id', $clientId);

    return [$sql, ConversationBucketService::bucketFor($clientId), $row['conversation_bucket'] ?? null];
}

dataset('casos', [
    'cliente y después un automático: sigue en «Atención»' => [false, [[true, BK_CLIENTE, '2026-12-15 10:00:00'], [false, BK_AUTO, '2026-12-15 10:05:00']], 'requires_attention'],
    'cliente, automático y la vendedora: «Seguimiento»' => [false, [[true, BK_CLIENTE, '2026-12-15 10:00:00'], [false, BK_AUTO, '2026-12-15 10:05:00'], [false, BK_AGENTE, '2026-12-15 10:10:00']], 'follow_up'],
    'cliente y el pedido se entrega sin que nadie conteste: sigue en «Atención»' => [true, [[true, BK_CLIENTE, '2026-12-15 10:00:00'], [false, BK_SISTEMA, '2026-12-15 10:20:00']], 'requires_attention'],
    'cliente, vendedora y «Orden Entregado»: «Cerrados»' => [true, [[true, BK_CLIENTE, '2026-12-15 10:00:00'], [false, BK_AGENTE, '2026-12-15 10:10:00'], [false, BK_SISTEMA, '2026-12-15 10:20:00']], 'closed'],
    'nunca escribió, solo un automático, pedido abierto: «Seguimiento»' => [false, [[false, BK_AUTO, '2026-12-15 10:05:00']], 'follow_up'],
    'nunca escribió, la confirmación y «Orden Entregado»: «Cerrados»' => [true, [[false, BK_AUTO, '2026-12-15 10:05:00'], [false, BK_SISTEMA, '2026-12-15 10:20:00']], 'closed'],
    'lo de antes del corte cuenta como antes' => [false, [[true, BK_CLIENTE, '2026-12-14 10:00:00'], [false, BK_AUTO, '2026-12-14 10:05:00']], 'follow_up'],
    'un mensaje de la vendedora que Meta rechazó igual cuenta' => [false, [[true, BK_CLIENTE, '2026-12-15 10:00:00'], [false, BK_AGENTE, '2026-12-15 10:10:00', ['status' => 'failed']]], 'follow_up'],
]);

it('la pestaña sale de lo que escribe una persona, igual en la lista, en el PHP y en la fila', function (bool $entregado, array $mensajes, string $esperada) {
    bkChat(1, $entregado, array_map(fn ($m) => $m + [3 => null], $mensajes));

    expect(bkPestanas($this, 1))->toBe([$esperada, $esperada, $esperada]);
})->with('casos');

it('con el ajuste vacío, las pestañas cuentan todo, como antes de la .240', function () {
    Setting::set(WhatsappMessage::HUMAN_SINCE_SETTING, '');
    bkChat(1, false, [[true, BK_CLIENTE, '2026-12-15 10:00:00', null], [false, BK_AUTO, '2026-12-15 10:05:00', null]]);

    expect(bkPestanas($this, 1))->toBe(['follow_up', 'follow_up', 'follow_up']);
});

it('los contadores de arriba suman lo mismo que «Todos», y «No leídos» pone primero los de «Atención»', function () {
    bkChat(1, false, [[false, BK_AGENTE, '2026-12-15 09:00:00', null]]);                                                   // Seguimiento
    bkChat(2, false, [[true, BK_CLIENTE, '2026-12-15 08:00:00', null], [false, BK_AUTO, '2026-12-15 11:00:00', null]]);    // Atención
    bkChat(3, true, [[false, BK_AUTO, '2026-12-15 10:05:00', null], [false, BK_SISTEMA, '2026-12-15 10:20:00', null]]);    // Cerrados
    DB::table('clients')->update(['last_interaction_at' => null]);
    DB::table('clients')->where('id', 1)->update(['last_interaction_at' => '2026-12-15 11:30:00']);
    Sanctum::actingAs($this->admin);

    $all = $this->getJson('/api/whatsapp-crm/conversations')->assertOk();
    expect(array_sum($all->json('bucket_counts')))->toBe($all->json('total'))
        ->and($all->json('bucket_counts'))->toBe(['requires_attention' => 1, 'follow_up' => 1, 'closed' => 1]);

    $unread = $this->getJson('/api/whatsapp-crm/conversations?sort_by=unread')->assertOk();
    expect($unread->json('data.0.client_id'))->toBe(2);
});

it('el aviso en vivo trae la pestaña con la misma regla (con «Orden Entregado», ya no «Seguimiento» por defecto)', function () {
    bkChat(1, true, [[true, BK_CLIENTE, '2026-12-15 10:00:00', null], [false, BK_SISTEMA, '2026-12-15 10:20:00', null]]);
    $aviso = WhatsappMessage::where('message_type', BK_SISTEMA)->first();

    expect((new \App\Events\WhatsappMessageReceived($aviso))->broadcastWith()['message']['conversation_bucket'])->toBe('requires_attention');
});

// .265 (whatsapp-y-n8n › regla 48): la línea de cada chat dice «Automático:», «Tú:» o «Equipo:» según el tipo de verdad del
// último mensaje. Antes, todo lo que no era del cliente llegaba como de una persona y la tarjeta decía «Tú:» (parecía contestado).
dataset('ultimo_mensaje', [
    'un automático después del cliente' => [false, [[true, BK_CLIENTE, '2026-12-15 10:00:00', null], [false, BK_AUTO, '2026-12-15 10:05:00', ['body' => 'Recordatorio automatico']]], BK_AUTO, 'Recordatorio automatico'],
    'el aviso «Orden …» al final' => [true, [[true, BK_CLIENTE, '2026-12-15 10:00:00', null], [false, BK_AGENTE, '2026-12-15 10:10:00', null], [false, BK_SISTEMA, '2026-12-15 10:20:00', ['body' => 'Orden Entregado']]], BK_SISTEMA, 'Orden Entregado'],
    'una persona después de un automático' => [false, [[false, BK_AUTO, '2026-12-15 10:00:00', null], [false, BK_AGENTE, '2026-12-15 10:10:00', ['body' => 'Ya te lo mando']]], BK_AGENTE, 'Ya te lo mando'],
    'una persona, aunque Meta lo rechazó' => [false, [[true, BK_CLIENTE, '2026-12-15 10:00:00', null], [false, BK_AGENTE, '2026-12-15 10:10:00', ['status' => 'failed', 'body' => 'No salió']]], BK_AGENTE, 'No salió'],
    'el cliente después de un automático' => [false, [[false, BK_AUTO, '2026-12-15 10:00:00', null], [true, BK_CLIENTE, '2026-12-15 10:10:00', ['body' => '¿Cuándo llega?']]], BK_CLIENTE, '¿Cuándo llega?'],
]);

it('.265: la fila trae el tipo de verdad del último mensaje (automático, aviso «Orden …», de una persona o del cliente)', function (bool $entregado, array $mensajes, string $tipo, string $texto) {
    bkChat(1, $entregado, $mensajes);

    foreach ([$this->admin, $this->gigi] as $quien) { // lo mismo para el Admin y para la vendedora: el «Tú:» o «Equipo:» lo pone el panel
        Sanctum::actingAs($quien);
        $row = collect($this->getJson('/api/whatsapp-crm/conversations')->assertOk()->json('data'))->firstWhere('client_id', 1);
        expect($row['last_message_type'])->toBe($tipo)->and($row['last_message'])->toBe($texto);
    }
})->with('ultimo_mensaje');

describe('«¿Te lo entregaron?» (la .229) y las pestañas', function () {
    beforeEach(function () {
        ClienteBase::meta();
        Setting::set(ClientTemplates::SWITCH_QUESTION, '2026-12-15 08:00:00');
        Carbon::setTestNow('2026-12-15 10:00:00');
        PedidosBase::rol('Agencia', 'PYP', 4);
    });

    it('la pregunta (un automático) no saca el chat de su pestaña; el botón que toca el cliente cuenta como mensaje suyo: «Atención»', function () {
        // el pedido salió con el motorizado, la vendedora habló con el cliente y lo canceló
        $order = ClienteBase::pedido(501, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades']);
        ChatsBase::mensaje(9, false, BK_AGENTE, '2026-12-15 09:00:00', ['order_id' => 501]);
        ClienteBase::pasa(501, 'Cancelado');
        app(DeliveryQuestion::class)->onStatusChange(Order::find(501), 'Cancelado');
        ClienteBase::abrirTienda();
        Carbon::setTestNow(now()->addHours(3)->addMinute());
        app(DeliveryQuestion::class)->run();
        $check = \App\Models\DeliveryCheck::sole();
        expect($check->status)->toBe('sent')->and(ConversationBucketService::bucketFor(9))->toBe('closed');

        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.B1', ClienteBase::boton('wamid.1', 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();

        expect($check->fresh()->answer)->toBe('yes') // la .229 lo procesa igual
            ->and(ConversationBucketService::bucketFor(9))->toBe('requires_attention') // las gracias (automático) no lo sacan
            ->and(WhatsappMessage::where('template_name', ClientTemplates::THANKS)->exists())->toBeTrue();
        Sanctum::actingAs($this->admin);
        expect(collect($this->getJson('/api/whatsapp-crm/conversations?bucket=requires_attention')->json('data'))->pluck('client_id')->all())->toBe([9]);
    });
});

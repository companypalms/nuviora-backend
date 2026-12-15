<?php

use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\WhatsappMessage;
use App\Notifications\ClientStillWantsNotification;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Orders\StillWantsReopen;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .229 (pedidos-4): la única excepción a «revivir un cancelado, solo el Admin» (pregunta 10 del estudio de la seguridad del
// inventario y 58 de trabajo/PENDIENTES.md, con la opción recomendada mientras el dueño contesta, 15/12/2026). Si el cliente
// tocó «Todavía lo quiero» en «¿Te lo entregaron?» y no pasaron las 72 horas de la pregunta, la vendedora del pedido lo reabre
// en «Llamado 1» desde el menú de estados. Reprogramarlo directo sigue siendo solo del Admin. En una base en memoria; n8n es de
// mentira.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(true);
    (require database_path('migrations/2026_12_15_070853_create_delivery_checks_and_pay_notices.php'))->up();
    Carbon::setTestNow('2026-12-15 15:00:00'); // hora de Venezuela
    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
});

/** La pregunta «¿Te lo entregaron?» del pedido, que salió hace $horas, con lo que contestó el cliente. */
function pregunta229(Order $order, ?string $answer, float $horas = 10, array $extra = []): int
{
    return DB::table('delivery_checks')->insertGetId($extra + ['order_id' => $order->id, 'agent_id' => $order->agent_id, 'agency_id' => 10,
        'trigger' => 'Cancelado', 'left_at' => now()->subHours($horas + 5), 'triggered_at' => now()->subHours($horas + 2),
        'due_at' => now()->subHours($horas), 'phone' => '+584121234567', 'status' => 'sent', 'sent_at' => now()->subMinutes((int) ($horas * 60)),
        'answer' => $answer, 'answered_at' => $answer ? now()->subMinutes((int) ($horas * 60) - 30) : null, 'created_at' => now(), 'updated_at' => now()]);
}

function menu229($test, Order $order): array
{
    return array_column($test->getJson("/api/orders/{$order->id}/available-statuses")->assertOk()->json('statuses'), 'description');
}

it('con «Todavía lo quiero» de hace 10 horas, la vendedora lo reabre en «Llamado 1» y n8n se entera', function () {
    Sanctum::actingAs($this->gigi);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants');

    expect(menu229($this, $order))->toEqualCanonicalizing(['Cancelado', 'Llamado 1']);
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertOk();

    $o = $order->fresh();
    expect($o->status_id)->toBe(PedidosBase::estado('Llamado 1'))
        ->and((int) $o->agent_id)->toBe(7);
    Http::assertSent(fn ($req) => $req->url() === PedidosBase::N8N && $req['data']['id'] === $o->id
        && $req['data']['status']['description'] === 'Llamado 1');
});

it('hasta las 72 horas de la pregunta, no después', function () {
    Sanctum::actingAs($this->gigi);
    $justo = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($justo, 'wants', 71.9);
    $tarde = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($tarde, 'wants', 72.1);

    expect(menu229($this, $justo))->toEqualCanonicalizing(['Cancelado', 'Llamado 1'])
        ->and(StillWantsReopen::until($justo)?->format('Y-m-d H:i'))->toBe('2026-12-15 15:06')
        ->and(menu229($this, $tarde))->toBe(['Cancelado'])
        ->and(StillWantsReopen::until($tarde))->toBeNull();
    $this->putJson("/api/orders/{$tarde->id}/status", ['status' => 'Llamado 1'])->assertStatus(422);
    expect($tarde->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));
});

it('sin la pregunta, o con otra respuesta, sigue siendo solo del Admin', function () {
    Sanctum::actingAs($this->gigi);
    $casos = ['sin pregunta' => null, 'no' => 'no', 'yes' => 'yes', 'none' => 'none', 'sin contestar' => ''];
    foreach ($casos as $caso => $answer) {
        $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
        if ($answer !== null) {
            pregunta229($order, $answer === '' ? null : $answer);
        }
        expect(menu229($this, $order))->toBe(['Cancelado']);
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertStatus(422)
            ->assertJson(['status' => false]);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));
    }
});

it('solo a «Llamado 1»: ni un Programado ni «Asignar a agencia»; «Postponer Orden» le dice cómo reabrirlo', function () {
    Sanctum::actingAs($this->gigi);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7, 'location' => 'https://maps.app.goo.gl/prueba229']);
    DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => 'PAGOMOVIL', 'amount' => 50]);
    pregunta229($order, 'wants');

    foreach (['Programado para otro dia', 'Programado para mas tarde', 'Asignar a agencia', 'Llamado 2'] as $estado) {
        $this->putJson("/api/orders/{$order->id}/status", ['status' => $estado])->assertStatus(422);
    }
    $this->postJson("/api/orders/{$order->id}/postpone", ['scheduled_for' => '2026-12-16T10:00'])->assertForbidden()
        ->assertJson(['message' => 'Solo el Admin puede revivir un pedido cancelado. Como el cliente tocó «Todavía lo quiero», tú lo puedes reabrir: pásalo a «Llamado 1» en el menú de estados.']);
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'))
        ->and(DB::table('order_postponements')->count())->toBe(0);
});

it('solo la vendedora del pedido: la líder de su grupo no', function () {
    $lider = PedidosBase::rol('Vendedor', 'Lili', 8);
    PedidosBase::grupo($lider, [$this->gigi]);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants');

    Sanctum::actingAs($lider);
    expect(menu229($this, $order))->toBe(['Cancelado']);
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertStatus(422);
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));
});

it('cuenta la última pregunta: si volvió a salir y se canceló otra vez, la «Todavía lo quiero» vieja ya no vale', function () {
    Sanctum::actingAs($this->gigi);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants', 30);
    pregunta229($order, null, 0, ['status' => 'scheduled', 'sent_at' => null, 'due_at' => now()->addHour()]);

    expect(menu229($this, $order))->toBe(['Cancelado']);
});

it('el aviso a la vendedora le dice que lo puede reabrir y hasta cuándo', function () {
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    $id = pregunta229($order, null, 2);
    $message = WhatsappMessage::find(DB::table('whatsapp_messages')->insertGetId(['order_id' => $order->id, 'client_id' => $order->client_id,
        'body' => 'Todavía lo quiero', 'is_from_client' => true, 'message_type' => 'incoming', 'created_at' => now(), 'updated_at' => now()]));

    app(DeliveryQuestion::class)->onIncoming($message, DeliveryCheck::find($id), "ENTREGA|{$id}|QUIERO", 'Todavía lo quiero');

    Notification::assertSentTo($this->gigi, ClientStillWantsNotification::class, fn ($n) => $n->toArray($this->gigi)['message']
        === "El cliente de {$order->name} tocó «Todavía lo quiero» después de que se canceló. Escríbele por WhatsApp para ver cómo lo quiere. "
        . 'Si lo quiere, pásalo a «Llamado 1» en el menú de estados: tienes hasta el 18/12 a las 13:00.');
});

it('el pedido le dice hasta cuándo lo puede reabrir a quien puede (la vendedora del pedido y el dueño), no a la líder', function () {
    $lider = PedidosBase::rol('Vendedor', 'Lili', 8);
    PedidosBase::grupo($lider, [$this->gigi]);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants');
    $question = app(DeliveryQuestion::class);

    expect($question->forOrder($order, $this->gigi)['reopen_until'])->toBe('18/12 05:00')
        ->and($question->forOrder($order, PedidosBase::rol('Admin'))['reopen_until'])->toBe('18/12 05:00')
        ->and($question->forOrder($order, $lider)['reopen_until'])->toBeNull()
        ->and($question->forOrder($order)['reopen_until'])->toBeNull();

    DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado('Llamado 1')]);
    expect($question->forOrder($order->fresh(), $this->gigi)['reopen_until'])->toBeNull();
});

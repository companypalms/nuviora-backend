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

// .229 (pedidos-4): la única excepción a «un cancelado lo saca solo el dueño» (pregunta 10 del estudio de la seguridad del
// inventario y 58 de trabajo/PENDIENTES.md; la (b) del dueño, 15/12/2026). Si el cliente tocó «Todavía lo quiero» en «¿Te lo
// entregaron?» y no pasaron las 72 horas de la pregunta, la vendedora del pedido lo reabre en «Llamado 1» desde el menú de
// estados. A otro estado, o reprogramarlo directo, sigue siendo solo del Admin (403). En una base en memoria; n8n es de mentira.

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

/** Lo que mira cancelar un pedido con los observers: las tablas de la custodia (como AntesDeSalirTest) y la bandeja del chat. */
function paraCancelar229(): void
{
    foreach (['2026_12_05_210000_create_custody_cases_table', '2026_12_14_154704_add_rider_name_to_orders_trips_and_custody',
        '2026_12_14_171035_add_owed_to_custody_cases', '2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases'] as $migration) {
        (require database_path("migrations/{$migration}.php"))->up();
    }
    Schema::table('whatsapp_conversations', fn ($t) => $t->string('conversation_bucket')->nullable());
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
    $this->putJson("/api/orders/{$tarde->id}/status", ['status' => 'Llamado 1'])->assertForbidden();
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
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertForbidden()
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
        $this->putJson("/api/orders/{$order->id}/status", ['status' => $estado])->assertForbidden();
    }
    $this->postJson("/api/orders/{$order->id}/postpone", ['scheduled_for' => '2026-12-16T10:00'])->assertForbidden()
        ->assertJson(['message' => 'Solo el dueño puede sacar un pedido de «Cancelado». Como el cliente tocó «Todavía lo quiero», tú lo puedes reabrir: pásalo a «Llamado 1» en el menú de estados.']);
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
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertForbidden();
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));
});

it('cuenta la última pregunta: si volvió a salir y se canceló otra vez, la «Todavía lo quiero» vieja ya no vale', function () {
    Sanctum::actingAs($this->gigi);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants', 30);
    pregunta229($order, null, 0, ['status' => 'scheduled', 'sent_at' => null, 'due_at' => now()->addHour()]);

    expect(menu229($this, $order))->toBe(['Cancelado']);
});

it('la «Todavía lo quiero» sirve para reabrirlo una vez: si se cancela otra vez sin volver a salir, ya no', function () {
    // Revisión de la .229 (15/12/2026): antes la misma respuesta servía para reabrirlo y cancelarlo cuantas veces quisiera en
    // las 72 horas, y cada vuelta le mandaba a n8n el cambio de estado
    paraCancelar229();
    Sanctum::actingAs($this->gigi);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants');

    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertOk();
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Cancelado', 'cancel_reason' => 'Al final no lo quiere',
        'cancel_category' => 'no_lo_quiere'])->assertOk();

    $o = $order->fresh();
    expect($o->status_id)->toBe(PedidosBase::estado('Cancelado'))
        ->and(menu229($this, $o))->toBe(['Cancelado'])
        ->and(StillWantsReopen::until($o))->toBeNull();
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertForbidden();
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Cancelado'));
});

it('si el Admin ya lo reabrió y se canceló otra vez, la vendedora tampoco lo reabre con esa respuesta', function () {
    paraCancelar229();
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants');

    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Llamado 1'])->assertOk();
    $this->putJson("/api/orders/{$order->id}/status", ['status' => 'Cancelado', 'cancel_reason' => 'Al final no lo quiere',
        'cancel_category' => 'no_lo_quiere'])->assertOk();

    Sanctum::actingAs($this->gigi);
    expect(menu229($this, $order->fresh()))->toBe(['Cancelado']);
});

it('un cambio de vendedora en el cancelado, o pasarlo de «Rechazado» a «Cancelado», no gasta la respuesta', function () {
    Sanctum::actingAs($this->gigi);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants');
    [$cancelado, $rechazado] = [PedidosBase::estado('Cancelado'), PedidosBase::estado('Rechazado')];
    foreach ([[$rechazado, $cancelado], [$cancelado, $cancelado]] as [$from, $to]) {
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $order->id, 'from_status_id' => $from, 'to_status_id' => $to,
            'seller_id' => 7, 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    }

    expect(menu229($this, $order))->toEqualCanonicalizing(['Cancelado', 'Llamado 1']);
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

it('el pedido le dice que lo puede reabrir a quien puede, y el plazo solo a la vendedora (el dueño no tiene plazo); a la líder, al Gerente y al Master, nada', function () {
    // Revisión de la .229 (15/12/2026): al Admin le salía «hasta el …», un límite que para él no existe (lo saca de «Cancelado»
    // desde el menú cuando quiera). Desde la (b) del dueño (15/12/2026), el Gerente y el Master ya no lo sacan de «Cancelado»
    $lider = PedidosBase::rol('Vendedor', 'Lili', 8);
    PedidosBase::grupo($lider, [$this->gigi]);
    $order = PedidosBase::pedidoEn('Cancelado', ['agent_id' => 7]);
    pregunta229($order, 'wants');
    $question = app(DeliveryQuestion::class);
    $ve = fn ($user, ?Order $o = null) => array_intersect_key($question->forOrder($o ?? $order, $user), ['can_reopen' => 0, 'reopen_until' => 0]);

    expect($ve($this->gigi))->toBe(['reopen_until' => '18/12 05:00', 'can_reopen' => true])
        ->and($ve(PedidosBase::rol('Admin')))->toBe(['reopen_until' => null, 'can_reopen' => true])
        ->and($ve(PedidosBase::rol('Gerente')))->toBe(['reopen_until' => null, 'can_reopen' => false])
        ->and($ve(PedidosBase::rol('Master')))->toBe(['reopen_until' => null, 'can_reopen' => false])
        ->and($ve($lider))->toBe(['reopen_until' => null, 'can_reopen' => false])
        ->and($ve(null))->toBe(['reopen_until' => null, 'can_reopen' => false]);

    // pasadas las 72 horas de la pregunta: la vendedora ya no; el dueño sí, y sin plazo
    Carbon::setTestNow(now()->addHours(63));
    expect($ve($this->gigi))->toBe(['reopen_until' => null, 'can_reopen' => false])
        ->and($ve(PedidosBase::rol('Admin', 'Otro Admin')))->toBe(['reopen_until' => null, 'can_reopen' => true]);

    DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado('Llamado 1')]);
    expect($ve($this->gigi, $order->fresh()))->toBe(['reopen_until' => null, 'can_reopen' => false])
        ->and($ve(PedidosBase::rol('Admin', 'Tercer Admin'), $order->fresh()))->toBe(['reopen_until' => null, 'can_reopen' => false]);
});

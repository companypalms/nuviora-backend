<?php

use App\Models\AttentionAutoReply;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Services\Attention\NightAttendant;
use App\Services\WhatsApp\WebhookSignature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BotonBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// La IA en WhatsApp, etapa D («La IA atiende sola», de noche y en lo simple): lo que hace la entrada de Meta. Solo anota el
// mensaje del cliente para decidir un minuto después (atencion:responder-sola), con lo que dijo la firma de Meta del aviso
// (WhatsApp\WebhookSignature, hallazgo whatsapp-5), si tocó un botón y cuántos mensajes traía el aviso. La entrada sigue
// aceptando todo como hoy (rechazar lo que no trae firma es el plan «.231»). Ninguna IA ni ningún envío sale de aquí. Con la
// clave de prueba «secreto-de-prueba» (un valor falso). En la base en memoria; Meta y n8n de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 22:00:00'); // martes, de noche
    BotonBase::esquema();
    (require database_path('migrations/2026_12_15_235200_create_attention_auto_replies_table.php'))->up();
    (require database_path('migrations/2026_12_15_235210_add_candidate_to_attention_auto_replies_table.php'))->up();
    PedidosBase::fingir(true);
    BotonBase::meta();
    BotonBase::negocio();
    BotonBase::pedido();
    config(['services.whatsapp.app_secret' => 'secreto-de-prueba']);
    Setting::set(NightAttendant::SETTING, ['enabled' => true, 'daily' => 100]);
});

afterEach(fn () => Carbon::setTestNow());

/** Manda el aviso a la entrada, con la firma que se diga (null: sin cabecera; 'buena': la de la clave de prueba). */
function asEntrada(array $payload, ?string $firma = 'buena'): void
{
    $body = json_encode($payload);
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($firma !== null) {
        $server['HTTP_X_HUB_SIGNATURE_256'] = $firma === 'buena' ? 'sha256=' . hash_hmac('sha256', $body, 'secreto-de-prueba') : $firma;
    }
    test()->call('POST', '/api/whatsapp/webhook', [], [], [], $server, $body)->assertOk();
}

function asFila(string $wamid): ?AttentionAutoReply
{
    $id = WhatsappMessage::where('message_id', $wamid)->value('id');

    return $id ? AttentionAutoReply::where('message_id', $id)->first() : null;
}

it('de noche y encendida: anota el mensaje con la firma buena, sin llamar a ninguna IA ni mandar nada', function () {
    asEntrada(ClienteBase::webhook('wamid.N1', ClienteBase::texto('¿Para cuándo me llega?')));

    $row = asFila('wamid.N1');
    expect($row->only(['status', 'signed', 'button', 'batch', 'client_id', 'order_id']))
        ->toBe(['status' => 'queued', 'signed' => true, 'button' => false, 'batch' => 1, 'client_id' => 9, 'order_id' => 701])
        ->and(WhatsappMessage::where('message_id', 'wamid.N1')->value('body'))->toBe('¿Para cuándo me llega?')
        ->and(BotonBase::textos())->toBe([]);
});

it('sin firma o con una firma que no cuadra: el mensaje entra igual (como hoy), pero queda sin firma y la IA no lo contestará', function () {
    asEntrada(ClienteBase::webhook('wamid.N2', ClienteBase::texto('¿Cuándo llega?')), null);
    asEntrada(ClienteBase::webhook('wamid.N3', ClienteBase::texto('¿Cuándo llega?')), 'sha256=' . str_repeat('0', 64));

    expect(asFila('wamid.N2')->signed)->toBeFalse()
        ->and(asFila('wamid.N3')->signed)->toBeFalse()
        ->and(WhatsappMessage::whereIn('message_id', ['wamid.N2', 'wamid.N3'])->count())->toBe(2);
});

it('la firma se comprueba sobre el aviso tal cual llegó', function () {
    $request = Illuminate\Http\Request::create('/api/whatsapp/webhook', 'POST', [], [], [], [], '{"a":1}');
    $request->headers->set(WebhookSignature::HEADER, 'sha256=' . hash_hmac('sha256', '{"a":1}', 'secreto-de-prueba'));
    expect(WebhookSignature::check($request))->toBe(WebhookSignature::OK);
    $request->headers->set(WebhookSignature::HEADER, 'sha256=' . hash_hmac('sha256', '{"a":2}', 'secreto-de-prueba'));
    expect(WebhookSignature::check($request))->toBe(WebhookSignature::BAD);
    $request->headers->remove(WebhookSignature::HEADER);
    expect(WebhookSignature::check($request))->toBe(WebhookSignature::MISSING);
    config(['services.whatsapp.app_secret' => null]);
    expect(WebhookSignature::check($request))->toBe(WebhookSignature::NO_SECRET);
});

it('un botón y un aviso con dos mensajes quedan marcados (de cada aviso se guarda solo el primero: no se contesta a medias)', function () {
    asEntrada(ClienteBase::webhook('wamid.N4', ClienteBase::boton('wamid.OTRO', 'Modificar datos')));
    $dos = ClienteBase::webhook('wamid.N5', ClienteBase::texto('Hola'));
    $dos['entry'][0]['changes'][0]['value']['messages'][] = ['from' => '584121234567', 'id' => 'wamid.N6', 'type' => 'text', 'text' => ['body' => '¿Cuándo llega?']];
    asEntrada($dos);

    expect(asFila('wamid.N4')->button)->toBeTrue()
        ->and(asFila('wamid.N5')->batch)->toBe(2)
        ->and(WhatsappMessage::where('message_id', 'wamid.N6')->exists())->toBeFalse();
});

it('en horario, apagada o sin la clave en el servidor: no deja rastro', function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    asEntrada(ClienteBase::webhook('wamid.N7', ClienteBase::texto('¿Cuándo llega?')));
    Carbon::setTestNow('2026-12-15 22:00:00');
    Setting::set(NightAttendant::SETTING, ['enabled' => false, 'daily' => 100]);
    asEntrada(ClienteBase::webhook('wamid.N8', ClienteBase::texto('¿Cuándo llega?')));
    Setting::set(NightAttendant::SETTING, ['enabled' => true, 'daily' => 100]);
    config(['services.whatsapp.app_secret' => '']);
    asEntrada(ClienteBase::webhook('wamid.N9', ClienteBase::texto('¿Cuándo llega?')));

    expect(AttentionAutoReply::count())->toBe(0)
        ->and(WhatsappMessage::whereIn('message_id', ['wamid.N7', 'wamid.N8', 'wamid.N9'])->count())->toBe(3);
});

it('una reacción (un 👍 sobre un mensaje) se guarda como hoy, pero no se anota: no es algo que contestar', function () {
    $reaccion = ClienteBase::webhook('wamid.N11', ['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.OTRO', 'emoji' => '👍']]);
    asEntrada($reaccion);

    expect(WhatsappMessage::where('message_id', 'wamid.N11')->value('body'))->toBe('')
        ->and(asFila('wamid.N11'))->toBeNull()
        ->and(AttentionAutoReply::count())->toBe(0);
});

it('si Meta reenvía el mismo aviso, queda una sola fila', function () {
    $payload = ClienteBase::webhook('wamid.N10', ClienteBase::texto('¿Cuándo llega?'));
    asEntrada($payload);
    asEntrada($payload);

    expect(AttentionAutoReply::count())->toBe(1)->and(DB::table('whatsapp_messages')->where('message_id', 'wamid.N10')->count())->toBe(1);
});

// La IA en WhatsApp, etapa E («La IA atiende a todos»): con su interruptor encendido, la entrada anota también en horario (y de
// noche, si «Atiende sola» está apagada), con el alcance «siempre». Sin la clave de la firma, igual no deja rastro.
describe('etapa E', function () {
    beforeEach(function () {
        (require database_path('migrations/2026_12_15_221000_create_attention_manual_runs_table.php'))->up();
        (require database_path('migrations/2026_12_15_221001_create_attention_manual_items_table.php'))->up();
        (require database_path('migrations/2026_12_15_235200_create_attention_auto_replies_table.php'))->up(); // suma auto_reply a los temas
        (require database_path('migrations/2026_12_16_090000_add_always_to_attention.php'))->up();
        Setting::set(\App\Services\Attention\AlwaysAttendant::SETTING, ['enabled' => true, 'daily' => 300]);
        // un tema que la IA atiende siempre (sin ninguno, la E no anota nada)
        $this->tema = \App\Models\AttentionManualItem::create(['run_id' => 1, 'kind' => 'question', 'topic' => '¿Cuándo llega?', 'answer' => 'Te llega mañana mismo.',
            'status' => 'approved', 'seen' => 1]);
        $this->tema->forceFill(['always' => true, 'always_at' => now()])->save();
    });

    it('encendida: en horario anota el mensaje como de la E; de noche, con «Atiende sola» encendida, como de la D', function () {
        Carbon::setTestNow('2026-12-15 10:00:00');
        asEntrada(ClienteBase::webhook('wamid.E1', ClienteBase::texto('¿Para cuándo me llega?')));
        Carbon::setTestNow('2026-12-15 22:00:00');
        asEntrada(ClienteBase::webhook('wamid.E2', ClienteBase::texto('¿Para cuándo me llega?')));
        Setting::set(NightAttendant::SETTING, ['enabled' => false, 'daily' => 100]);
        asEntrada(ClienteBase::webhook('wamid.E3', ClienteBase::texto('¿Para cuándo me llega?')));

        expect(asFila('wamid.E1')->only(['status', 'scope', 'signed']))->toBe(['status' => 'queued', 'scope' => 'always', 'signed' => true])
            ->and(asFila('wamid.E2')->scope)->toBe('night')
            ->and(asFila('wamid.E3')->scope)->toBe('always')
            ->and(BotonBase::textos())->toBe([]);
    });

    it('apagada en horario, encendida sin ningún tema soltado, o sin la clave de la firma: no deja rastro', function () {
        Carbon::setTestNow('2026-12-15 10:00:00');
        Setting::set(\App\Services\Attention\AlwaysAttendant::SETTING, ['enabled' => false, 'daily' => 300]);
        asEntrada(ClienteBase::webhook('wamid.E4', ClienteBase::texto('¿Cuándo llega?')));
        Setting::set(\App\Services\Attention\AlwaysAttendant::SETTING, ['enabled' => true, 'daily' => 300]);
        $this->tema->forceFill(['always' => false])->save();
        asEntrada(ClienteBase::webhook('wamid.E6', ClienteBase::texto('¿Cuándo llega?')));
        $this->tema->forceFill(['always' => true])->save();
        config(['services.whatsapp.app_secret' => '']);
        asEntrada(ClienteBase::webhook('wamid.E5', ClienteBase::texto('¿Cuándo llega?')));

        expect(AttentionAutoReply::count())->toBe(0);
    });
});

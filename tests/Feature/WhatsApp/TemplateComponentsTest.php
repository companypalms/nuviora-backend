<?php

use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// Chats de WhatsApp (plan .232, whatsapp-14; dueño, 14/12/2026): «El chat del pedido manda la plantilla con datos equivocados».
// El servidor arma la plantilla igual desde «WhatsApp CRM» y desde el chat del pedido (WhatsappTemplate::sendComponents). Antes
// el chat del pedido le ponía la primera variable a un encabezado sin {{n}} y Meta la rechazaba. La ventana con casillas y vista
// previa del panel (TemplateSendDialog) se prueba a mano. En la base en memoria; Meta de mentira.

function tcPlantilla(string $name, ?string $header, string $body): WhatsappTemplate
{
    $components = array_values(array_filter([
        $header !== null ? ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $header] : null,
        ['type' => 'BODY', 'text' => $body],
    ]));

    return WhatsappTemplate::forceCreate(['name' => $name, 'label' => $name, 'body' => $body, 'is_official' => true, 'meta_components' => $components]);
}

describe('WhatsappTemplate::sendComponents', function () {
    beforeEach(fn () => ChatsBase::esquema(false));

    it('un encabezado de texto fijo no lleva parámetros: solo el cuerpo, con sus 2', function () {
        $tpl = tcPlantilla('seguimiento', 'Tu pedido', 'Hola {{1}}, tu {{2}}');

        expect(WhatsappTemplate::sendComponents($tpl, ['Ana', 'faja']))->toBe([
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => 'faja']]],
        ]);
    });

    it('un encabezado con {{1}} lleva el suyo, y el cuerpo el {{2}}', function () {
        $tpl = tcPlantilla('saludo', 'Hola {{1}}', 'tu {{2}}');

        expect(WhatsappTemplate::sendComponents($tpl, ['Ana', 'faja']))->toBe([
            ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => 'Ana']]],
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'faja']]],
        ]);
    });

    // Revisión de la .232 (15/12/2026): lo que todavía NO se arregla, para que la guía no lo prometa. Un encabezado de foto no
    // tiene {{n}}, así que no se manda (ni la foto ni la primera variable, como hacía antes el chat del pedido). Meta pide la foto
    // al enviar: esa plantilla sigue sin salir desde los dos chats, como ya pasaba en «WhatsApp CRM». Si algún día se manda la foto,
    // esta prueba se cambia junto con la regla 50 de whatsapp-y-n8n.
    it('un encabezado de foto todavía no se manda: solo el cuerpo (limitación conocida)', function () {
        $tpl = WhatsappTemplate::forceCreate(['name' => 'promo_foto', 'label' => 'promo_foto', 'body' => 'Hola {{1}}', 'is_official' => true,
            'meta_components' => [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Hola {{1}}']]]);

        expect(WhatsappTemplate::sendComponents($tpl, ['Ana']))->toBe([
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ana']]],
        ]);
    });

    it('sin la plantilla guardada, las variables van al cuerpo; sin variables, nada', function () {
        expect(WhatsappTemplate::sendComponents(null, ['Ana']))->toBe([['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ana']]]])
            ->and(WhatsappTemplate::sendComponents(null, null))->toBe([])
            ->and(WhatsappTemplate::sendComponents(null, []))->toBe([]);
    });
});

it('el chat del pedido y «WhatsApp CRM» le mandan a Meta los mismos componentes', function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    ClienteBase::meta();
    $gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    ChatsBase::cliente(1, 7);
    ChatsBase::pedido(10, 1, 7, 'Llamado 1');
    tcPlantilla('seguimiento', 'Tu pedido', 'Hola {{1}}, tu {{2}}');
    Sanctum::actingAs($gigi);

    $this->postJson('/api/orders/10/whatsapp-messages', ['body' => 'Hola *Ana*, tu *faja*', 'template_name' => 'seguimiento', 'vars' => ['Ana', 'faja']])->assertCreated();
    $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => 'Hola *Ana*, tu *faja*', 'template_name' => 'seguimiento', 'vars' => ['Ana', 'faja']])->assertCreated();

    $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => ($r->data()['template']['name'] ?? null) === 'seguimiento')
        ->map(fn (HttpRequest $r) => $r->data()['template']['components'])->values();
    expect($sent)->toHaveCount(2)
        ->and($sent[0])->toBe($sent[1])
        ->and($sent[0])->toBe([['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => 'faja']]]])
        ->and(WhatsappMessage::where('client_id', 1)->pluck('body')->all())->toBe(['Tu pedido' . "\n\n" . 'Hola Ana, tu faja', 'Tu pedido' . "\n\n" . 'Hola Ana, tu faja']);
    Carbon::setTestNow();
});

<?php

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// La plantilla con el título largo (23/12/2026; «confirmacion_basica», rechazada por Meta con el 132005). El título y el cuerpo
// tienen cada uno su {{1}}; con una sola casilla, el mensaje entero iba también al título, que acepta 60 letras. En la base en
// memoria; Meta de mentira.

function thPlantilla(?string $header = 'Hola {{1}}', string $body = 'Te escribo de la tienda. {{1}}', string $name = 'confirmacion_basica'): WhatsappTemplate
{
    return WhatsappTemplate::forceCreate(['name' => $name, 'label' => $name, 'body' => $body, 'is_official' => true, 'meta_components' => array_values(array_filter([
        $header !== null ? ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $header] : null,
        ['type' => 'BODY', 'text' => $body],
    ]))]);
}

function thTexto(array $components, string $type): ?string
{
    return collect($components)->firstWhere('type', $type)['parameters'][0]['text'] ?? null;
}

function thEnviadas(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0]->data())->filter(fn ($d) => ($d['type'] ?? null) === 'template')->values()->all();
}

describe('los datos del título van aparte', function () {
    beforeEach(fn () => ChatsBase::esquema(false));

    it('cada {{1}} lleva lo suyo, en lo que va a Meta y en lo que queda en el chat', function () {
        $tpl = thPlantilla();
        $sent = WhatsappTemplate::sendComponents($tpl, ['Tu pedido sale hoy'], ['Ana']);

        expect(thTexto($sent, 'header'))->toBe('Ana')
            ->and(thTexto($sent, 'body'))->toBe('Tu pedido sale hoy')
            ->and($tpl->render(['Tu pedido sale hoy'], ['Ana']))->toBe("Hola Ana\n\nTe escribo de la tienda. Tu pedido sale hoy");
    });

    it('sin header_vars, todo como antes', function () {
        $tpl = thPlantilla();
        $sent = WhatsappTemplate::sendComponents($tpl, ['Ana']);

        expect(thTexto($sent, 'header'))->toBe('Ana')->and(thTexto($sent, 'body'))->toBe('Ana')
            ->and($tpl->render(['Ana']))->toBe("Hola Ana\n\nTe escribo de la tienda. Ana");
    });

    it('60 letras justas salen y 61 no, contando lo fijo del título', function () {
        $tpl = thPlantilla(); // «Hola » son 5

        expect(WhatsappTemplate::headerProblem($tpl, ['x'], [str_repeat('ñ', 55)]))->toBeNull()
            ->and(WhatsappTemplate::headerProblem($tpl, ['x'], [str_repeat('ñ', 56)]))->toContain('lleva 61 letras')->toContain('título más corto')
            ->and(WhatsappTemplate::headerProblem($tpl, ['x'], [str_repeat('a', 54) . '😊']))->toContain('lleva 61 letras');
    });

    it('un título fijo, sin título o sin la plantilla guardada: no hay nada que frenar', function () {
        $long = [str_repeat('a', 300)];

        expect(WhatsappTemplate::headerProblem(thPlantilla('Tu pedido', 'Hola {{1}}', 'fijo'), $long))->toBeNull()
            ->and(WhatsappTemplate::headerProblem(thPlantilla(null, 'Hola {{1}}', 'sin_titulo'), $long))->toBeNull()
            ->and(WhatsappTemplate::headerProblem(null, $long))->toBeNull();
    });
});

describe('los dos envíos a mano', function () {
    beforeEach(function () {
        ChatsBase::esquema();
        PedidosBase::fingir(true);
        ClienteBase::meta();
        $gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
        ChatsBase::cliente(1, 7);
        ChatsBase::pedido(10, 1, 7, 'Llamado 1');
        thPlantilla();
        Sanctum::actingAs($gigi);
    });

    it('mandan cada texto en su lugar', function (string $url) {
        $this->postJson($url, ['body' => 'x', 'template_name' => 'confirmacion_basica', 'vars' => [str_repeat('texto ', 40)], 'header_vars' => ['Ana']])->assertCreated();

        $sent = thEnviadas();
        expect($sent)->toHaveCount(1)
            ->and(thTexto($sent[0]['template']['components'], 'header'))->toBe('Ana')
            ->and(mb_strlen(thTexto($sent[0]['template']['components'], 'body')))->toBeGreaterThan(200)
            ->and(WhatsappMessage::where('client_id', 1)->where('is_from_client', false)->value('status'))->toBe('sent');
    })->with(['/api/orders/10/whatsapp-messages', '/api/whatsapp-crm/conversations/1/messages']);

    it('con el título largo no sale nada y el chat sigue sin contestar', function (string $url, ?array $headerVars, string $says) {
        DB::table('whatsapp_messages')->insert(['client_id' => 1, 'order_id' => 10, 'body' => '¿Cuándo llega?', 'is_from_client' => true,
            'message_type' => WhatsappMessage::TYPE_INCOMING, 'status' => 'delivered', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $before = WhatsappMessage::count();

        $this->postJson($url, array_filter(['body' => 'x', 'template_name' => 'confirmacion_basica', 'vars' => [str_repeat('a', 200)], 'header_vars' => $headerVars]))
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'WhatsApp acepta 60') && str_contains($m, $says));

        expect(thEnviadas())->toBe([])
            ->and(WhatsappMessage::count())->toBe($before)
            ->and(WhatsappMessage::where('is_from_client', true)->value('status'))->toBe('delivered')
            ->and(\App\Services\ConversationBucketService::bucketFor(1))->toBe(WhatsappConversation::BUCKET_ATTENTION);
    })->with(['/api/orders/10/whatsapp-messages', '/api/whatsapp-crm/conversations/1/messages'])
        ->with(['panel nuevo' => [[str_repeat('a', 80)], 'título más corto'], 'panel de antes' => [null, 'Recarga la página']]);
});

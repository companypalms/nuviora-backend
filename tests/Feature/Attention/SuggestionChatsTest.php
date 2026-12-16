<?php

use App\Models\AttentionSuggestion;
use App\Models\Product;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Services\Attention\ReplySuggester;
use App\Services\StoreChat\StoreChatFacts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// La IA en WhatsApp, etapa C, en las dos pantallas de la vendedora: «WhatsApp CRM» y el chat del pedido. La sugerencia la pide
// quien puede contestar ese chat (nunca la agencia ni otra vendedora); «Usar» la manda como un mensaje suyo (la IA no manda nada
// sola) y el sistema cuenta si salió tal cual, cambiada o ignorada. La ficha del producto es fija (lo que la arma tiene sus
// propias pruebas), OpenAI y Meta son de mentira y nada sale a ningún lado. Base en memoria.

/** Lo que sabe la IA del producto (como lo arma StoreChatFacts), fijo para estas pruebas. */
function sugFichaFija(): void
{
    app()->instance(StoreChatFacts::class, new class extends StoreChatFacts {
        public function __construct()
        {
        }

        public function for(Product $product, CarbonImmutable $now, mixed $pageRate = null, ?string $pageUrl = null): array
        {
            return ['product_id' => $product->id, 'name' => 'Solo Brillo', 'ficha' => ['what_it_is' => 'Un limpiador para pisos', 'benefits' => 'Deja el piso brillante',
                'mechanism' => 'Fórmula con ácido suave', 'not_this' => 'No es para mármol', 'key_info' => null], 'price_usd' => 20.0, 'price_bs' => 7231,
                'price_issue' => null, 'rate' => 361.57, 'rate_source' => 'system', 'rate_at' => null, 'rate_fresh' => true, 'cities' => ['Caracas'],
                'other_cities' => [], 'courier' => null, 'prepaid' => false, 'prepaid_cities' => [], 'advisor' => false, 'available' => true, 'form_on' => true,
                'offers' => [], 'sizes' => ['on' => [], 'out' => []], 'details' => null, 'support_phone' => '0414-3581111',
                'hours' => 'lunes a sábado, de 8 a. m. a 7 p. m.', 'policies' => '', 'landing' => null];
        }
    });
}

function sugOpenAi(string $respuesta): void
{
    config(['services.openai.key' => 'sk-prueba']);
    Http::fake(['api.openai.com/*' => Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text',
        'text' => json_encode(['respuesta' => $respuesta, 'sabe' => true, 'temas' => []])]]]], 'usage' => ['input_tokens' => 150, 'output_tokens' => 30]])]);
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 12:00:00');
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    ClienteBase::meta();
    foreach (['2026_12_15_131323_create_ai_failures_table.php', '2026_12_15_221000_create_attention_manual_runs_table.php',
        '2026_12_15_221001_create_attention_manual_items_table.php', '2026_12_15_235100_create_attention_suggestions_table.php'] as $file) {
        (require database_path("migrations/{$file}"))->up();
    }
    sugFichaFija();
    sugOpenAi('¡Hola [nombre]! Te llega hoy mismo 😊');
    Setting::set(ReplySuggester::SETTING, ['enabled' => true, 'daily' => 300]);

    $this->gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
    $this->otra = PedidosBase::rol('Vendedor', 'Otra', 8);
    $this->agencia = PedidosBase::rol('Agencia', 'PYP', 4);
    ChatsBase::cliente(1, 7);
    ChatsBase::pedido(10, 1, 7, 'Llamado 1', ['agency_id' => 4]);
    PedidosBase::linea(10, 50);
    DB::table('clients')->where('id', 1)->update(['last_whatsapp_received_at' => now()->subMinutes(3)]);
    ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, now()->subMinutes(3)->toDateTimeString(), ['order_id' => 10, 'body' => '¿Para cuándo me llega?']);
    Sanctum::actingAs($this->gigi);
});

afterEach(fn () => Carbon::setTestNow());

it('en «WhatsApp CRM» la vendedora del chat ve la sugerencia; otra vendedora y la agencia no', function () {
    $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->assertOk()
        ->assertJsonPath('state', 'ready')
        ->assertJsonPath('suggestion.text', '¡Hola Ana! Te llega hoy mismo 😊')
        ->assertJsonPath('suggestion.example', false);

    foreach ([$this->otra, $this->agencia] as $user) {
        Sanctum::actingAs($user);
        $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->assertForbidden();
    }
    expect(AttentionSuggestion::count())->toBe(1);
});

it('«Usar» la manda como un mensaje suyo y cuenta «tal cual»: la IA no manda nada sola', function () {
    $s = $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->json('suggestion');
    expect(ClienteBase::$enviados)->toBe(0);                                      // sugerir no manda nada

    $sent = $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => $s['text'], 'suggestion_id' => $s['id']])->assertCreated();

    $row = AttentionSuggestion::find($s['id']);
    expect(ClienteBase::$enviados)->toBe(1)
        ->and([$row->outcome, $row->reply_message_id, $row->outcome_by])->toBe(['used', $sent->json('id'), $this->gigi->id])
        ->and(WhatsappMessage::find($sent->json('id'))->message_type)->toBe(WhatsappMessage::TYPE_AGENT);
    // ya contestado: no sale otra sugerencia hasta que el cliente vuelva a escribir
    $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->assertOk()->assertJsonPath('state', 'nothing')->assertJsonPath('suggestion', null);
});

it('«Editar» cuenta «cambiada»; contestar otra cosa cuenta «ignorada»', function () {
    $s = $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->json('suggestion');
    $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => $s['text'] . ' Antes de las 5', 'suggestion_id' => $s['id']])->assertCreated();
    expect(AttentionSuggestion::find($s['id'])->outcome)->toBe('edited');

    ChatsBase::mensaje(1, true, WhatsappMessage::TYPE_INCOMING, now()->toDateTimeString(), ['order_id' => 10, 'body' => '¿Y si no estoy en casa?']);
    $second = $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->json('suggestion');
    $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => 'Te llamo y lo vemos'])->assertCreated();

    expect($second['id'])->not->toBe($s['id'])
        ->and(AttentionSuggestion::find($second['id'])->outcome)->toBe('ignored');
});

it('en el chat del pedido es la misma sugerencia (una por mensaje) y «Usar» también cuenta', function () {
    $crm = $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->json('suggestion');
    $order = $this->postJson('/api/orders/10/whatsapp-suggestion')->assertOk()->assertJsonPath('state', 'ready')->json('suggestion');

    expect($order['id'])->toBe($crm['id']);
    Http::assertSentCount(1);                                                  // una sola llamada a OpenAI (Meta todavía nada)
    $this->post('/api/orders/10/whatsapp-messages', ['body' => $order['text'], 'is_from_client' => '0', 'suggestion_id' => (string) $order['id']],
        ['Accept' => 'application/json'])->assertCreated();

    expect(AttentionSuggestion::find($order['id'])->outcome)->toBe('used');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'graph.facebook.com') && ($r['text']['body'] ?? null) === '¡Hola Ana! Te llega hoy mismo 😊');
});

it('el chat del pedido: la agencia del pedido no pide sugerencias', function () {
    Sanctum::actingAs($this->agencia);
    $this->postJson('/api/orders/10/whatsapp-suggestion')->assertForbidden();
    expect(AttentionSuggestion::count())->toBe(0);
});

it('apagada: no sale nada en ninguno de los dos chats y contestar sigue igual', function () {
    Setting::set(ReplySuggester::SETTING, ['enabled' => false, 'daily' => 300]);

    $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->assertOk()->assertJsonPath('state', 'off')->assertJsonPath('suggestion', null);
    $this->postJson('/api/orders/10/whatsapp-suggestion')->assertOk()->assertJsonPath('state', 'off');
    $this->postJson('/api/whatsapp-crm/conversations/1/messages', ['body' => 'Hola, hoy te llega'])->assertCreated();

    expect(AttentionSuggestion::count())->toBe(0);
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.openai.com'));
});

it('las sugerencias llevan su propio contador del límite por minuto: abrir chats no gasta el cupo del asistente ni del manual', function () {
    foreach (range(1, 3) as $n) {
        $this->postJson('/api/whatsapp-crm/conversations/1/suggestion')->assertOk();
        $this->postJson('/api/orders/10/whatsapp-suggestion')->assertOk();
    }

    // el contador común (throttle sin nombre: el asistente, «Leer conversaciones», las subidas…) sigue en cero
    expect(RateLimiter::attempts(sha1((string) $this->gigi->id)))->toBe(0)
        ->and(RateLimiter::attempts('sugerencia' . sha1((string) $this->gigi->id)))->toBe(6);
});

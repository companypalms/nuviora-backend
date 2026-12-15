<?php

use App\Models\CompanyAccount;
use App\Models\Order;
use App\Models\PayNotice;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\PayNotices;
use App\Services\Payments\PaymentAccounts;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// CLIENTE · S9 «El cliente sabe a quién pagar» (dueño, 15/12/2026: «Solo pago móvil», al pasar a «En ruta»): el cliente recibe
// la cuenta de la tienda en una línea y el monto en bolívares, calculado por el sistema al mandarlo («Nunca» el monto en dólares,
// la tasa ni el BCV), con la nota «haz tu pago solo a esta cuenta, aunque en el momento te indiquen otra». En la base en memoria;
// Meta de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    ClienteBase::esquema();
    PedidosBase::fingir(true);
    ClienteBase::meta();
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    PedidosBase::rol('Agencia', 'PYP', 4);
    $this->vendedora = PedidosBase::rol('Vendedor', 'Gigi', 7);
    Setting::set('rate_binance_usd', '500');
    Setting::set(ClientTemplates::SWITCH_PAY, '2026-12-15 08:00:00');
    DB::table('company_accounts')->insert([
        ['id' => 1, 'name' => 'Banesco Tienda', 'method' => PaymentAccounts::KIND, 'details' => json_encode([
            ['label' => 'Banco', 'value' => 'Banesco'], ['label' => 'Teléfono', 'value' => '04141234567'], ['label' => 'Cédula', 'value' => 'V-12345678']])],
        ['id' => 2, 'name' => 'Bancamiga Tienda', 'method' => PaymentAccounts::KIND, 'details' => json_encode([
            ['label' => 'Banco', 'value' => 'Bancamiga'], ['label' => 'Teléfono', 'value' => '04249876543'], ['label' => 'Cédula', 'value' => 'J-50000000']])],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido que paga 10 US$ por pago móvil a 400 Bs (la tasa que se guardó al registrar el pago), con la cuenta 1. */
function arPedido(int $id = 601, array $extra = [], string $method = 'PAGOMOVIL'): Order
{
    $order = ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor'], $extra + ['payment_account_id' => 1, 'payment_account_at' => now()]);
    DB::table('order_payments')->insert(['order_id' => $id, 'method' => $method, 'amount' => 10, 'rate' => 400]);

    return $order;
}

function arEnRuta(int $id = 601): void
{
    ClienteBase::pasa($id, 'En ruta');
    app(PayNotices::class)->onStatusChange(Order::find($id), 'En ruta');
}

function arEnviados(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (HttpRequest $r) => str_contains($r->url(), '/P1/messages') && ($r->data()['template']['name'] ?? null) === ClientTemplates::PAY)->values()->all();
}

it('al pasar a «En ruta» sale con la cuenta en una línea y el monto en bolívares (sin dólares ni tasa)', function () {
    arPedido();
    arEnRuta();
    app(PayNotices::class)->run();

    $sent = arEnviados();
    expect($sent)->toHaveCount(1)
        ->and(collect($sent[0]->data()['template']['components'])->firstWhere('type', 'body')['parameters'])->toBe([
            ['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => 'Solo Brillo'],
            ['type' => 'text', 'text' => 'Banesco · 04141234567 · V-12345678'], ['type' => 'text', 'text' => '4.000,00']]);
    $body = WhatsappMessage::where('template_name', ClientTemplates::PAY)->value('body');
    expect($body)->toContain('Monto: 4.000,00 Bs')
        ->and($body)->toContain('haz tu pago solo a esta cuenta')
        ->and($body)->not->toContain('$')->and($body)->not->toContain('BCV')->and(mb_strtolower($body))->not->toContain('tasa')
        ->and(PayNotice::sole()->status)->toBe('sent')
        ->and((float) PayNotice::sole()->amount_bs)->toBe(4000.0);
});

it('sin la tasa guardada en el pago, usa la Binance del sistema de ese momento', function () {
    arPedido();
    DB::table('order_payments')->update(['rate' => null, 'binance_usd_rate' => null]);
    arEnRuta();
    app(PayNotices::class)->run();

    expect((float) PayNotice::sole()->amount_bs)->toBe(5000.0);
});

it('no sale si no paga por pago móvil, si ya pagó por adelantado o si es encomienda', function () {
    arPedido(602, [], 'DOLARES_EFECTIVO');
    arEnRuta(602);
    arPedido(603, ['prepaid_at' => now()->subDay()]);
    arEnRuta(603);
    arPedido(604, ['courier_shipment' => true]);
    arEnRuta(604);
    app(PayNotices::class)->run();

    expect(PayNotice::count())->toBe(0)->and(arEnviados())->toHaveCount(0);
});

it('una vez por pedido y cuenta: la salida siguiente no lo repite; si el Admin cambia la cuenta, sale otra vez con la nueva', function () {
    arPedido();
    arEnRuta();
    app(PayNotices::class)->run();
    ClienteBase::pasa(601, 'Novedades');
    ClienteBase::pasa(601, 'Novedad Solucionada');
    arEnRuta();
    app(PayNotices::class)->run();
    expect(arEnviados())->toHaveCount(1);

    app(PaymentAccounts::class)->change(Order::find(601), CompanyAccount::find(2), 1);
    app(PayNotices::class)->run();

    $sent = arEnviados();
    expect($sent)->toHaveCount(2)
        ->and(collect($sent[1]->data()['template']['components'])->firstWhere('type', 'body')['parameters'][2]['text'])->toBe('Bancamiga · 04249876543 · J-50000000');
});

it('si cuando le toca ya se entregó, o el interruptor está apagado, o la plantilla no está «Activa», no sale y lo dice', function () {
    arPedido(605);
    arEnRuta(605);
    ClienteBase::pasa(605, 'Entregado');
    app(PayNotices::class)->run();
    expect(PayNotice::where('order_id', 605)->value('status'))->toBe('skipped');

    ClienteBase::meta([ClientTemplates::PAY => 'PENDING']);
    arPedido(606);
    arEnRuta(606);
    app(PayNotices::class)->run();
    expect(PayNotice::where('order_id', 606)->value('reason'))->toContain('«Activa»');

    Setting::set(ClientTemplates::SWITCH_PAY, '');
    arPedido(607);
    arEnRuta(607);
    expect(PayNotice::where('order_id', 607)->exists())->toBeFalse()->and(arEnviados())->toHaveCount(0);
});

it('el pedido le dice al dueño y a la vendedora que el cliente recibió la cuenta; a la agencia no', function () {
    arPedido();
    arEnRuta();
    app(PayNotices::class)->run();

    Sanctum::actingAs($this->vendedora);
    $res = $this->getJson('/api/orders/601/client-messages')->assertOk();
    expect($res->json('data.pay_notice.status'))->toBe('sent')
        ->and($res->json('data.pay_notice.sent_at'))->toBe('15/12 10:00')
        ->and($res->json('data.pay_notice.account'))->toBe('Banesco Tienda');

    Sanctum::actingAs(\App\Models\User::find(4));
    $this->getJson('/api/orders/601/client-messages')->assertForbidden();
});

// Plan «.236» (dinero-17): «Pasar sus órdenes abiertas a otra cuenta» es lo mismo que cambiarla a mano, de una vez: si el cliente
// ya había recibido la cuenta que se desactivó y el pedido va en camino, le sale otra vez con la nueva
it('al pasar las órdenes abiertas de una cuenta desactivada, el cliente en camino recibe la nueva', function () {
    Illuminate\Support\Facades\Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->timestamps()]);
    Illuminate\Support\Facades\Schema::table('receipt_checks', function ($t) {
        $t->unsignedBigInteger('payment_receipt_id')->nullable();
        $t->string('kind')->nullable();
    });
    arPedido();
    arEnRuta();
    app(PayNotices::class)->run();
    expect(arEnviados())->toHaveCount(1);

    DB::table('company_accounts')->where('id', 1)->update(['is_active' => false]);
    $result = app(PaymentAccounts::class)->moveOpenOrders(CompanyAccount::find(1), CompanyAccount::find(2), 1);
    app(PayNotices::class)->run();

    $sent = arEnviados();
    expect($result['moved'])->toBe([601 => 2])
        ->and($sent)->toHaveCount(2)
        ->and(collect($sent[1]->data()['template']['components'])->firstWhere('type', 'body')['parameters'][2]['text'])->toBe('Bancamiga · 04249876543 · J-50000000');
});

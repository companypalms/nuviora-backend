<?php

use App\Models\CompanyAccount;
use App\Models\Order;
use App\Models\PayNotice;
use App\Models\Setting;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\PayNotices;
use App\Services\Payments\PaymentAccounts;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// CLIENTE · S9 «El cliente sabe a quién pagar», lo que encontraron las revisiones (15/12/2026): la cuenta llevaba también el
// titular (el dueño pidió «banco · teléfono · cédula»), «ya va en camino» salía con el pedido en Novedades, se le podía mandar
// una cuenta desactivada y la prueba sin cambiar nada (--dry-run) le daba cuenta al pedido. En la base en memoria; Meta de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    ClienteBase::esquema();
    PedidosBase::fingir(true);
    ClienteBase::meta();
    PedidosBase::rol('Admin', 'Dueño', 1);
    PedidosBase::rol('Agencia', 'PYP', 4);
    PedidosBase::rol('Vendedor', 'Gigi', 7);
    Setting::set('rate_binance_usd', '500');
    Setting::set(ClientTemplates::SWITCH_PAY, '2026-12-15 08:00:00');
    DB::table('company_accounts')->insert([
        ['id' => 1, 'name' => 'Banesco Tienda', 'method' => PaymentAccounts::KIND, 'is_active' => true, 'details' => json_encode([
            ['label' => 'Titular', 'value' => 'DEMO Nuviora'], ['label' => 'Banco', 'value' => 'Banesco (0134)'], ['label' => 'Teléfono', 'value' => '04141234567'],
            ['label' => 'Cédula', 'value' => 'V-12345678']])],
        ['id' => 2, 'name' => 'Bancamiga Tienda', 'method' => PaymentAccounts::KIND, 'is_active' => true, 'details' => json_encode([
            ['label' => 'Banco', 'value' => 'Bancamiga'], ['label' => 'Teléfono', 'value' => '04249876543'], ['label' => 'RIF', 'value' => 'J-50000000']])],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function raPagoMovil(int $id, ?int $account = 1): Order
{
    ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor'], ['payment_account_id' => $account, 'payment_account_at' => $account ? now() : null]);
    DB::table('order_payments')->insert(['order_id' => $id, 'method' => 'PAGOMOVIL', 'amount' => 10, 'rate' => 400]);

    return Order::find($id);
}

function raCuentaEnviada(): ?string
{
    $r = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (HttpRequest $r) => ($r->data()['template']['name'] ?? null) === ClientTemplates::PAY)->last();

    return $r ? collect($r->data()['template']['components'])->firstWhere('type', 'body')['parameters'][2]['text'] : null;
}

it('la cuenta va en una línea con banco, teléfono y cédula (sin el titular)', function () {
    raPagoMovil(601);
    ClienteBase::pasa(601, 'En ruta');
    app(PayNotices::class)->onStatusChange(Order::find(601), 'En ruta');
    app(PayNotices::class)->run();

    expect(raCuentaEnviada())->toBe('Banesco (0134) · 04141234567 · V-12345678');
});

it('«ya va en camino» no sale si el Admin cambia la cuenta de un pedido que está en Novedades: sale en la próxima «En ruta»', function () {
    raPagoMovil(601);
    ClienteBase::pasa(601, 'En ruta');
    app(PayNotices::class)->onStatusChange(Order::find(601), 'En ruta');
    app(PayNotices::class)->run();
    ClienteBase::pasa(601, 'Novedades');

    app(PaymentAccounts::class)->change(Order::find(601), CompanyAccount::find(2), 1);
    app(PayNotices::class)->run();
    expect(PayNotice::count())->toBe(1);

    ClienteBase::pasa(601, 'Novedad Solucionada');
    ClienteBase::pasa(601, 'En ruta');
    app(PayNotices::class)->onStatusChange(Order::find(601), 'En ruta');
    app(PayNotices::class)->run();
    expect(PayNotice::where('status', 'sent')->count())->toBe(2)->and(raCuentaEnviada())->toBe('Bancamiga · 04249876543 · J-50000000');
});

it('si la cuenta del pedido está desactivada no se la manda: le da una activa (y queda en el historial)', function () {
    DB::table('company_accounts')->where('id', 1)->update(['is_active' => false]);
    raPagoMovil(601);
    ClienteBase::pasa(601, 'En ruta');
    app(PayNotices::class)->onStatusChange(Order::find(601), 'En ruta');
    app(PayNotices::class)->run();

    expect(raCuentaEnviada())->toBe('Bancamiga · 04249876543 · J-50000000')
        ->and((int) Order::find(601)->payment_account_id)->toBe(2);
});

it('la prueba sin cambiar nada (--dry-run) no le da cuenta al pedido ni escribe en el historial', function () {
    raPagoMovil(601, null);
    ClienteBase::pasa(601, 'En ruta');
    app(PayNotices::class)->onStatusChange(Order::find(601), 'En ruta');
    $logs = DB::table('order_activity_logs')->count();

    Artisan::call('clientes:mensajes', ['--dry-run' => true]);

    expect(Order::find(601)->payment_account_id)->toBeNull()
        ->and(DB::table('order_activity_logs')->count())->toBe($logs)
        ->and(PayNotice::sole()->status)->toBe('pending')
        ->and(raCuentaEnviada())->toBeNull();
});

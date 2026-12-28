<?php

use App\Jobs\SendStorefrontEvent;
use App\Models\Order;
use App\Models\StorefrontOrder;
use App\Services\Orders\OrderIntake;
use App\Services\Orders\OrderSources;
use App\Services\Storefront\MetaCapi;
use App\Services\Storefront\PrepaidMessages;
use App\Services\Storefront\PurchaseRelease;
use App\Services\Storefront\ReceiptGate;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontDelivered;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TiendaBase;

// La foto que no es un comprobante (dueño, 28/12/2026; ficha guias/trabajo/FICHA-FOTO-QUE-NO-ES-COMPROBANTE.md), el servidor. La IA es
// de mentira: lo que lee de verdad se mira en el ambiente de pruebas.

const FOTO_RG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

beforeEach(function () {
    TiendaBase::armar();
    Schema::create('company_accounts', fn ($t) => [$t->id(), $t->string('name'), $t->string('icon')->nullable(), $t->string('method')->nullable(), $t->string('currency')->nullable(),
        $t->unsignedBigInteger('statement_source_id')->nullable(), $t->unsignedBigInteger('financial_account_id')->nullable(), $t->json('details')->nullable(),
        $t->boolean('is_active')->default(true), $t->boolean('takes_orders')->default(true), $t->timestamps()]);
    Schema::create('order_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('method'), $t->decimal('amount', 10, 2),
        $t->decimal('rate', 14, 4)->nullable(), $t->string('reference')->nullable(), $t->decimal('usd_rate', 14, 4)->nullable(), $t->decimal('eur_rate', 14, 4)->nullable(),
        $t->decimal('binance_usd_rate', 14, 4)->nullable(), $t->timestamps()]);
    Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path'), $t->string('original_name')->nullable(),
        $t->string('file_sha256')->nullable(), $t->string('image_dhash')->nullable(), $t->timestamps()]);
    Schema::create('receipt_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('payment_receipt_id')->nullable(), $t->unsignedBigInteger('order_id'), $t->string('status'),
        $t->text('error')->nullable(), $t->timestamp('reviewed_at')->nullable(), $t->timestamps()]);
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    DB::table('company_accounts')->insert(['id' => 6, 'name' => 'Pago móvil de prueba', 'method' => 'pago_movil', 'currency' => 'VES', 'details' => '[]']);
    Storage::fake('public');
    Bus::fake();
    config(['services.receipt_checks.mode' => 'observe', 'services.openai.key' => 'sk-prueba']);
    StorefrontCatalog::saveSettings(['prepaid_enabled' => true, 'advisor_enabled' => true, 'courier_enabled' => true, 'courier_origin_city_id' => 1,
        'pixel_id' => '1802353243804', 'capi_token' => 'EAAprueba']);
    $this->mock(OrderSources::class)->shouldReceive('record');
    $this->mock(OrderIntake::class)->shouldReceive('finish');
    Cache::flush();
});

/** La IA contesta esto; sin tipo, no contesta. */
function iaRG(?string $tipo, string $confianza = 'alta'): void
{
    Http::fake(['api.openai.com/*' => $tipo === null ? fn () => throw new Illuminate\Http\Client\ConnectionException('tardó')
        : Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text',
            'text' => json_encode(['tipo' => $tipo, 'confianza' => $confianza])]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);
}

function enviarRG($test, array $x = [], string $url = '/tienda/pedidos')
{
    static $n = 2000000;
    $ts = $x['ts'] ?? now()->subSeconds(10)->timestamp;

    return $test->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://solobrillo.com'], json_encode($x + [
        'p' => '7558816', 'offer' => 33, 'name' => 'María Pérez', 'phone' => '0414' . $n++, 'city' => 1, 'address' => 'Calle 3, casa 12', 'express' => false,
        'payment' => 'pago_movil', 'receipt' => FOTO_RG, 'rate' => '250', 'landing' => 'https://solobrillo.com/x', 'page' => 'https://solobrillo.com/x', 'hp' => '',
        'ts' => $ts, 'sig' => StorefrontRules::sign($ts, (string) config('app.key'))]));
}

const COURIER_RG = ['city' => null, 'address' => null, 'courier' => ['company' => 'MRW', 'office_text' => 'MRW Centro, Maracay', 'state' => 'Lara', 'id_number' => 'V-12345678']];

function comprasRG(): int
{
    return Bus::dispatched(SendStorefrontEvent::class, fn ($j) => $j->event === MetaCapi::PURCHASE)->count();
}

function lecturasRG(): int
{
    return Http::recorded(fn ($r) => str_contains($r->url(), 'openai'))->count();
}

describe('la foto, al subirla', function () {
    it('solo se rechaza lo que con seguridad no es un comprobante', function (?string $tipo, string $confianza, bool $pasa) {
        iaRG($tipo, $confianza);

        expect(enviarRG($this, [], '/tienda/comprobante')->assertOk()->json())->toBe($pasa ? ['ok' => true] : ['ok' => true, 'receipt' => false])
            ->and(StorefrontOrder::count())->toBe(0)
            ->and(Storage::disk('public')->allFiles())->toBe([]);
    })->with([
        'una cara, seguro' => ['no_comprobante', 'alta', false],
        'quizá no' => ['no_comprobante', 'media', true],
        'un comprobante' => ['comprobante', 'alta', true],
        'la duda' => ['duda', 'alta', true],
        'la IA no contesta' => [null, 'alta', true],
    ]);

    it('no se le pregunta a la IA con la revisión apagada, sin clave, con la firma mala ni pasado el tope del día', function () {
        iaRG('no_comprobante');
        config(['services.receipt_checks.mode' => 'off']);
        enviarRG($this, [], '/tienda/comprobante')->assertExactJson(['ok' => true]);
        config(['services.receipt_checks.mode' => 'observe', 'services.openai.key' => '']);
        enviarRG($this, [], '/tienda/comprobante')->assertExactJson(['ok' => true]);
        config(['services.openai.key' => 'sk-prueba']);
        enviarRG($this, ['sig' => 'mala'], '/tienda/comprobante');
        enviarRG($this, ['receipt' => 'data:image/png;base64,AAAA'], '/tienda/comprobante')->assertExactJson(['ok' => true]);
        Cache::put('nvf-foto-dia:' . now()->toDateString(), ReceiptGate::DAY_MAX, 3600);
        enviarRG($this, [], '/tienda/comprobante')->assertExactJson(['ok' => true]);

        expect(lecturasRG())->toBe(0);
    });

    it('la página lo sabe por la configuración', function () {
        expect($this->get('/tienda/productos/7558816?tasa=250')->assertOk()->json('pay.check_receipt'))->toBeTrue();
        config(['services.receipt_checks.mode' => 'off']);
        Cache::flush();
        expect($this->get('/tienda/productos/7558816?tasa=250')->json('pay.check_receipt'))->toBeFalse();
    });
});

describe('el pedido con una foto que no es un comprobante', function () {
    it('no entra, ni a domicilio ni por encomienda, y no se cuenta en Meta; la foto se lee una sola vez', function (array $x) {
        iaRG('no_comprobante');
        enviarRG($this, $x, '/tienda/comprobante');
        enviarRG($this, $x)->assertStatus(422)->assertExactJson(['ok' => false, 'fields' => ['receipt'], 'not_receipt' => true]);

        expect(StorefrontOrder::count())->toBe(0)->and(Order::count())->toBe(0)->and(lecturasRG())->toBe(1);
        Bus::assertNotDispatched(SendStorefrontEvent::class);
    })->with(['domicilio' => [[]], 'encomienda' => [COURIER_RG]]);

    it('sin pasar por la revisión al subirla (una página vieja), también se mira al enviar', function () {
        iaRG('no_comprobante');
        enviarRG($this)->assertStatus(422)->assertJsonPath('not_receipt', true);
        expect(StorefrontOrder::count())->toBe(0);
    });

    it('si la IA no contesta, el pedido entra como siempre', function () {
        iaRG(null);
        enviarRG($this)->assertOk();
        expect(Order::first()->prepaid_at)->not->toBeNull();
    });

    it('con una asesora entra aunque esa opción esté apagada, solo si de verdad se le rechazó una foto; su compra espera', function () {
        StorefrontCatalog::saveSettings(['advisor_enabled' => false]);
        iaRG('no_comprobante');
        $ts = now()->subSeconds(20)->timestamp;
        $ask = ['ts' => $ts, 'payment' => 'asesora', 'receipt' => null, 'help' => 1];
        enviarRG($this, $ask)->assertStatus(422)->assertJsonPath('fields', ['pay']);
        enviarRG($this, ['ts' => $ts], '/tienda/comprobante');
        enviarRG($this, ['help' => 0] + $ask)->assertStatus(422);
        $r = enviarRG($this, $ask)->assertOk();

        $front = StorefrontOrder::sole();
        expect([$front->payment, $front->purchase_receipt])->toBe(['asesora', 'waiting'])
            ->and($r->json('payment'))->toBe('asesora')
            ->and($r->json('whatsapp'))->toContain('wa.me')
            ->and(array_column($r->json('events'), 'name'))->toBe(['AddPaymentInfo'])
            ->and(Order::first()->prepaid_at)->toBeNull()
            ->and(DB::table('order_activity_logs')->where('description', 'like', '%no pudo subir su comprobante%')->count())->toBe(1)
            ->and(comprasRG())->toBe(0);
        PurchaseRelease::run();
        expect(comprasRG())->toBe(0);
        StorefrontDelivered::handle(Order::first());
        expect(comprasRG())->toBe(1);
    });

    it('el pedido con una asesora de siempre no cambia: su compra sale al pedir', function () {
        $r = enviarRG($this, ['payment' => 'asesora', 'receipt' => null])->assertOk();
        expect(array_column($r->json('events'), 'name'))->toBe(['AddPaymentInfo', 'Purchase'])
            ->and(StorefrontOrder::sole()->purchase_receipt)->toBeNull();
    });
});

describe('la compra para Meta, al validar el pago', function () {
    beforeEach(function () {
        iaRG('comprobante');
    });
    // la vuelta y la entrega: una sola
    $validate = fn (string $status, bool $reviewed = false) => DB::table('receipt_checks')->update(['status' => $status, 'reviewed_at' => $reviewed ? now() : null]);

    it('al pedir sale solo «AddPaymentInfo»; al verificar el comprobante, la compra: una vez y con la hora del pedido', function (array $x) use ($validate) {
        $r = enviarRG($this, $x)->assertOk();
        expect(array_column($r->json('events'), 'name'))->toBe(['AddPaymentInfo'])
            ->and($r->json('event'))->toBeNull()
            ->and(comprasRG())->toBe(0);
        $front = StorefrontOrder::sole();
        PurchaseRelease::run();
        expect(comprasRG())->toBe(0); // todavía se está leyendo

        // los mensajes de WhatsApp de esa misma vuelta tienen sus pruebas en StorefrontTest
        $this->partialMock(PrepaidMessages::class)->shouldReceive('run')->andReturn(['ack' => 0, 'confirmed' => 0, 'advisor' => 0, 'location' => 0, 'seller' => 0, 'no_stock' => 0, 'waiting' => 0, 'items' => []]);
        $validate('ok');
        $this->travel(2)->hours();
        $this->artisan('tienda:confirmar-pagos')->assertSuccessful();
        $this->artisan('tienda:confirmar-pagos')->assertSuccessful();
        StorefrontDelivered::handle(Order::first()->fresh());

        $jobs = Bus::dispatched(SendStorefrontEvent::class, fn ($j) => $j->event === MetaCapi::PURCHASE);
        expect($jobs->first()->time)->toBe($front->created_at->timestamp)
            ->and($front->fresh()->purchase_receipt)->toBe('released');
    })->with(['domicilio' => [[]], 'encomienda' => [COURIER_RG]]);

    it('sin validar no sale; aprobado por administración, sí', function () use ($validate) {
        enviarRG($this)->assertOk();
        $validate('mismatch');
        expect(PurchaseRelease::run())->toBe(0);
        $validate('mismatch', true);
        expect(PurchaseRelease::run())->toBe(1)->and(comprasRG())->toBe(1);
    });

    it('cancelado antes de validar no sale; con --dry-run tampoco', function () use ($validate) {
        enviarRG($this)->assertOk();
        $validate('ok');
        expect(PurchaseRelease::run(true))->toBe(1)->and(comprasRG())->toBe(0);
        DB::table('orders')->update(['status_id' => 3]);
        expect(PurchaseRelease::run())->toBe(0)->and(comprasRG())->toBe(0);
    });

    it('reenviar el mismo pedido no manda la compra por el píxel', function () {
        $x = ['phone' => '04149998877'];
        enviarRG($this, $x)->assertOk();
        $r = enviarRG($this, $x)->assertOk();
        expect($r->json('duplicate'))->toBeTrue()->and($r->json('event'))->toBeNull()->and(comprasRG())->toBe(0);
    });

    it('sin la clave de Meta, o con la revisión apagada, la compra sale al pedir como antes; y al recibir no cambia', function () {
        StorefrontCatalog::saveSettings(['capi_token' => '']);
        config(['services.meta.capi_token' => null]);
        if (StorefrontCatalog::capiToken(StorefrontCatalog::settings()) === null) {
            expect(array_column(enviarRG($this)->assertOk()->json('events'), 'name'))->toBe(['AddPaymentInfo', 'Purchase']);
        }
        StorefrontCatalog::saveSettings(['capi_token' => 'EAAprueba']);
        config(['services.receipt_checks.mode' => 'off']);
        expect(array_column(enviarRG($this)->assertOk()->json('events'), 'name'))->toBe(['AddPaymentInfo', 'Purchase']);
        config(['services.receipt_checks.mode' => 'observe']);
        expect(array_column(enviarRG($this, ['payment' => 'cod', 'receipt' => null])->assertOk()->json('events'), 'name'))->toBe(['AddPaymentInfo', 'Purchase']);
    });

    it('antes de la migración el pedido entra igual', function () {
        Schema::table('storefront_orders', fn ($t) => $t->dropIndex(['purchase_receipt']));
        Schema::dropColumns('storefront_orders', 'purchase_receipt');
        enviarRG($this)->assertOk();
        expect(StorefrontOrder::count())->toBe(1);
    });
});

describe('lo que encontró la revisión', function () {
    it('el pedido que ya entró con esa foto nunca recibe un «no» al reenviarlo', function () {
        $answers = [null, 'no_comprobante'];
        Http::fake(['api.openai.com/*' => function () use (&$answers) {
            $tipo = array_shift($answers) ?? throw new Illuminate\Http\Client\ConnectionException('tardó');

            return Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text',
                'text' => json_encode(['tipo' => $tipo, 'confianza' => 'alta'])]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }]);
        $x = ['phone' => '04149990011'];
        enviarRG($this, $x)->assertOk();
        $this->travel(6)->minutes();
        expect(enviarRG($this, $x)->assertOk()->json('duplicate'))->toBeTrue()->and($answers)->toBe([]);
        enviarRG($this, ['phone' => '04149990022'])->assertStatus(422); // otra persona con esa foto, no
    });

    it('la ayuda espera siempre, aunque el servidor no recuerde la foto; con la firma renovada, también abre la opción apagada', function () {
        iaRG('no_comprobante');
        $ask = ['payment' => 'asesora', 'receipt' => null, 'help' => 1];
        expect(array_column(enviarRG($this, $ask)->assertOk()->json('events'), 'name'))->toBe(['AddPaymentInfo'])
            ->and(StorefrontOrder::sole()->purchase_receipt)->toBe('waiting');

        StorefrontCatalog::saveSettings(['advisor_enabled' => false]);
        $old = now()->subSeconds(40)->timestamp;
        enviarRG($this, ['ts' => $old], '/tienda/comprobante')->assertJsonPath('receipt', false);
        enviarRG($this, $ask)->assertStatus(422);
        enviarRG($this, $ask + ['help_ts' => $old, 'help_sig' => StorefrontRules::sign($old, (string) config('app.key'))])->assertOk();
    });

    it('la ayuda sin la columna nueva: su compra tampoco sale al pedir', function () {
        Schema::table('storefront_orders', fn ($t) => $t->dropIndex(['purchase_receipt']));
        Schema::dropColumns('storefront_orders', 'purchase_receipt');
        expect(array_column(enviarRG($this, ['payment' => 'asesora', 'receipt' => null, 'help' => 1])->assertOk()->json('events'), 'name'))->toBe(['AddPaymentInfo'])
            ->and(comprasRG())->toBe(0);
    });

    it('la ayuda a domicilio que pagó después: sale al validar su pago completo, no con efectivo ni a medias', function (string $method, float $part, int $n) {
        enviarRG($this, ['payment' => 'asesora', 'receipt' => null, 'help' => 1])->assertOk();
        $order = Order::first();
        DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => $method, 'amount' => round($order->current_total_price * $part, 2)]);
        expect(PurchaseRelease::run())->toBe(0); // sin comprobante
        DB::table('receipt_checks')->insert(['order_id' => $order->id, 'status' => 'ok']);
        expect(PurchaseRelease::run())->toBe($n);
    })->with([['PAGOMOVIL', 1.0, 1], ['PAGOMOVIL', 0.5, 0], ['DOLARES_EFECTIVO', 1.0, 0]]);

    it('si Meta falló, se manda otra vez a los 10 minutos, hasta 6 días; sin píxel, espera', function () {
        iaRG('comprobante');
        enviarRG($this)->assertOk();
        DB::table('receipt_checks')->update(['status' => 'ok']);
        StorefrontCatalog::saveSettings(['pixel_id' => '']);
        expect(PurchaseRelease::run())->toBe(0);
        StorefrontCatalog::saveSettings(['pixel_id' => '1802353243804']);
        expect(PurchaseRelease::run())->toBe(1);
        StorefrontOrder::query()->update(['capi_status' => 'failed']);
        PurchaseRelease::run();
        expect(comprasRG())->toBe(1);
        $this->travel(11)->minutes();
        PurchaseRelease::run();
        PurchaseRelease::run();
        expect(comprasRG())->toBe(2);
        $this->travel(7)->days();
        PurchaseRelease::run();
        expect(comprasRG())->toBe(2);
    });

    it('una conexión no gasta las lecturas de todos', function () {
        iaRG('comprobante');
        for ($i = 0; $i < 60; $i++) {
            Illuminate\Support\Facades\RateLimiter::hit('nvf-foto-ip:' . sha1('1.2.3.4'), 3600);
        }
        $r = ['bytes' => 'x', 'ext' => 'jpg'];
        expect(ReceiptGate::refuses($r, '1.2.3.4'))->toBeFalse()->and(lecturasRG())->toBe(0);
        ReceiptGate::refuses($r, '1.2.3.5');
        expect(lecturasRG())->toBe(1);
    });

    it('«Meta ve los pedidos» no cuenta los que esperan su pago', function () {
        iaRG('comprobante');
        enviarRG($this)->assertOk();
        expect(StorefrontOrder::where('purchase_receipt', 'waiting')->count())->toBe(1);
        $w = ['orders' => 10, 'visits' => 100.0, 'meta_purchases' => 8.0, 'purchase_waiting' => 2, 'attributed' => 1, 'delivered' => 0, 'closed' => 0, 'duplicates' => 0, 'express' => 0,
            'capi_sent' => 8, 'capi_failed' => 0, 'fallback' => 0, 'days' => 1, 'funnel' => [], 'fields' => []];
        $kpi = collect(App\Services\Storefront\StorefrontKpis::evaluate($w, ['orders' => 0, 'visits' => 0.0, 'attributed' => 0, 'delivered' => 0, 'closed' => 0, 'duplicates' => 0, 'express' => 0, 'products' => 0])['kpis'])->firstWhere('key', 'meta');
        expect($kpi['value'])->toBe(100.0)->and($kpi['note'])->toContain('No cuenta 2 que esperan');
    });
});

it('la alarma del píxel no cuenta los pedidos que esperan su pago', function () {
    foreach (['meta_insights_daily', 'meta_campaigns', 'order_financials'] as $t) {
        Schema::dropIfExists($t);
    }
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->unsignedBigInteger('product_id')]);
    Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->string('level'), $t->string('campaign_meta_id'), $t->date('date'), $t->integer('purchases')]);
    Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('kind'), $t->date('created_date'), $t->unsignedBigInteger('product_id')]);
    DB::table('meta_campaigns')->insert(['meta_id' => 'c1', 'product_id' => 7]);
    DB::table('meta_insights_daily')->insert(['level' => 'campaign', 'campaign_meta_id' => 'c1', 'date' => today()->toDateString(), 'purchases' => 2]);
    iaRG('comprobante');
    enviarRG($this)->assertOk();
    foreach ([Order::first()->id, 9001, 9002] as $id) {
        DB::table('order_financials')->insert(['order_id' => $id, 'kind' => 'normal', 'created_date' => today()->toDateString(), 'product_id' => 7]);
    }
    $reader = (new ReflectionClass(App\Services\Meta\Decisions\Readers\AdFacts::class))->newInstanceWithoutConstructor();
    $tracking = fn () => (new ReflectionMethod($reader, 'tracking'))->invoke($reader, [7], [today()->toDateString(), today()->toDateString()])[7]['orders'];

    expect($tracking())->toBe(2);
    StorefrontOrder::query()->update(['purchase_receipt' => 'released']);
    expect($tracking())->toBe(3);
});

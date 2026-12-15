<?php

use App\Models\Order;
use App\Services\Payments\PaymentAccounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase as CB;
use Tests\Support\PedidosBase;

// Plan .236 (dinero-17, dueño 14/12/2026): una cuenta de pago móvil desactivada ya no se da. El Admin pasa sus órdenes abiertas
// a otra cuenta («Pasar sus órdenes abiertas a otra cuenta»): a una que elige o repartidas entre las que reciben órdenes (la
// que menos Bs lleva hoy). Las que ya le pagaron a esa cuenta se quedan con ella; las entregadas, canceladas, las que pagaron
// por adelantado y las que no pagan por pago móvil, también. Mientras quede alguna, «Tu día» lo dice. En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    CB::esquema();
    PedidosBase::fingir();
    Schema::table('orders', fn ($t) => $t->timestamp('payment_account_at')->nullable());
    Schema::table('company_accounts', function ($t) {
        $t->string('icon')->nullable();
        $t->unsignedBigInteger('statement_source_id')->nullable();
        $t->unsignedBigInteger('financial_account_id')->nullable();
    });
    Schema::create('statement_sources', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    foreach (['reconciliation_items', 'payable_payments', 'inventory_transfer_trips'] as $table) {
        Schema::create($table, fn ($t) => [$t->id(), $t->unsignedBigInteger('company_account_id')->nullable(), $t->timestamps()]);
    }
    DB::table('company_accounts')->delete(); // sin la cuenta de siempre: solo A, B y C

    $cuenta = fn (string $name, bool $active) => DB::table('company_accounts')->insertGetId(['name' => $name, 'method' => 'pago_movil', 'currency' => 'VES',
        'is_active' => $active, 'takes_orders' => true, 'details' => json_encode([['label' => 'Teléfono', 'value' => '0414-0000000']])]);
    $this->a = $cuenta('A', false);
    $this->b = $cuenta('B', true);
    $this->c = $cuenta('C', true);

    // B ya recibió hoy una orden de Bs 5.000; C, ninguna
    $hoy = PedidosBase::pedidoEn('Confirmado', ['payment_account_id' => $this->b, 'payment_account_at' => now()->subHour()]);
    DB::table('order_payments')->insert(['order_id' => $hoy->id, 'method' => 'PAGOMOVIL', 'amount' => 12.5, 'rate' => 400]);

    // Las órdenes de A (asignadas el 10/12), cada una de $10 por pago móvil a 360 (Bs 3.600)
    $this->o = [];
    foreach ([1 => ['Nuevo'], 2 => ['Confirmado'], 3 => ['Entregado'], 4 => ['Confirmado', ['prepaid_at' => now()->subDays(4)]], 5 => ['Cancelado'],
        6 => ['Nuevo'], 7 => ['Confirmado'], 8 => ['Nuevo', [], 'DOLARES_EFECTIVO']] as $n => $row) {
        $order = PedidosBase::pedidoEn($row[0], ($row[1] ?? []) + ['payment_account_id' => $this->a, 'payment_account_at' => '2026-12-10 09:00:00',
            'current_total_price' => 10]);
        DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => $row[2] ?? 'PAGOMOVIL', 'amount' => 10, 'rate' => 360]);
        $this->o[$n] = $order->id;
    }
    // #7 ya le pagó a A: su comprobante de pago móvil está «Verificado»
    CB::revision(Order::find($this->o[7]), 'ok', [], ['kind' => 'pago_movil']);

    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->cuentaDe = fn (int $n) => (int) DB::table('orders')->where('id', $this->o[$n])->value('payment_account_id');
    $this->mover = fn (?int $to, ?int $from = null) => $this->postJson('/api/company-accounts/' . ($from ?? $this->a) . '/move-open-orders', ['to' => $to]);
});

afterEach(fn () => Carbon::setTestNow());

describe('«Pasar sus órdenes abiertas a otra cuenta» (dinero-17)', function () {
    it('la lista dice cuántas órdenes abiertas tiene cada cuenta de pago móvil', function () {
        Sanctum::actingAs($this->admin);
        $rows = collect($this->getJson('/api/company-accounts')->assertOk()->json())->keyBy('id');
        expect($rows[$this->a]['open_orders'])->toBe(3)
            ->and($rows[$this->c]['open_orders'])->toBe(0);
    });

    it('a una cuenta elegida: pasan las 3 abiertas; la que ya pagó, las cerradas y la que no paga por pago móvil se quedan', function () {
        Sanctum::actingAs($this->admin);
        ($this->mover)($this->c)->assertOk()
            ->assertJson(['moved' => 3, 'kept' => 1, 'message' => 'Listo: 3 órdenes pasaron a «C». 1 ya pagó a «A» y se queda con ella.'])
            ->assertJsonPath('by_account', [['id' => $this->c, 'name' => 'C', 'count' => 3]]);

        foreach ([1, 2, 6] as $n) {
            expect(($this->cuentaDe)($n))->toBe($this->c);
        }
        foreach ([3, 4, 5, 7, 8] as $n) {
            expect(($this->cuentaDe)($n))->toBe($this->a);
        }
        $logs = DB::table('order_activity_logs')->where('description', 'Cambió la cuenta de pago móvil de «A» a «C»')->get();
        expect($logs)->toHaveCount(3)
            ->and($logs->pluck('user_id')->unique()->all())->toBe([1]);

        // Ya no le quedan
        ($this->mover)($this->c)->assertOk()->assertJson(['moved' => 0, 'message' => 'No le quedan órdenes abiertas.']);
    });

    it('la que administración aprobó a mano sin que la IA la leyera también ya pagó y se queda (revisión)', function () {
        // #1 quedó «Sin revisar» (OpenAI caído) y #6 «No se lee»; las dos las aprobó administración. #2 tiene aprobada una foto de
        // efectivo: eso no es un pago a la cuenta, así que sigue abierta
        CB::revision(Order::find($this->o[1]), 'error', [], ['kind' => null, 'reviewed_by' => 1, 'reviewed_at' => '2026-12-11 09:00:00']);
        CB::revision(Order::find($this->o[6]), 'unreadable', [], ['kind' => 'ilegible', 'reviewed_by' => 1, 'reviewed_at' => '2026-12-11 09:00:00']);
        CB::revision(Order::find($this->o[2]), 'fail', [], ['kind' => 'efectivo', 'reviewed_by' => 1, 'reviewed_at' => '2026-12-11 09:00:00']);
        expect(app(PaymentAccounts::class)->paidToAccount($this->a))->toBe(3);

        Sanctum::actingAs($this->admin);
        ($this->mover)($this->c)->assertOk()->assertJson(['moved' => 1, 'kept' => 3]);
        expect(($this->cuentaDe)(2))->toBe($this->c)
            ->and(($this->cuentaDe)(1))->toBe($this->a)
            ->and(($this->cuentaDe)(6))->toBe($this->a);
    });

    it('una sin aprobar que la IA no leyó sigue abierta y pasa', function () {
        CB::revision(Order::find($this->o[1]), 'error', [], ['kind' => null]);
        Sanctum::actingAs($this->admin);
        ($this->mover)($this->c)->assertOk()->assertJson(['moved' => 3, 'kept' => 1]);
        expect(($this->cuentaDe)(1))->toBe($this->c);
    });

    it('repartidas entre las que reciben: cada una a la que menos Bs lleva hoy', function () {
        Sanctum::actingAs($this->admin);
        ($this->mover)(null)->assertOk()->assertJson(['moved' => 3, 'kept' => 1])
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Listo: 3 órdenes repartidas: 2 a «C» y 1 a «B».'));
        expect([($this->cuentaDe)(1), ($this->cuentaDe)(2), ($this->cuentaDe)(6)])->toBe([$this->c, $this->c, $this->b]);
    });

    it('solo a una cuenta de pago móvil activa, y solo desde una desactivada', function () {
        Sanctum::actingAs($this->admin);
        ($this->mover)($this->a)->assertStatus(422)->assertJson(['message' => 'Elige una cuenta de pago móvil activa.']);
        ($this->mover)($this->c, $this->b)->assertStatus(422)->assertJson(['message' => 'Solo se pasan las órdenes de una cuenta de pago móvil desactivada.']);
        expect(($this->cuentaDe)(1))->toBe($this->a);
    });

    it('el Gerente no las pasa (cambiar la cuenta de una orden es del Admin)', function () {
        Sanctum::actingAs(PedidosBase::rol('Gerente', 'Geri', 2));
        ($this->mover)($this->c)->assertForbidden();
        expect(($this->cuentaDe)(1))->toBe($this->a);
    });

    it('sin otra cuenta que reciba órdenes, lo dice', function () {
        DB::table('company_accounts')->whereIn('id', [$this->b, $this->c])->update(['is_active' => false]);
        Sanctum::actingAs($this->admin);
        ($this->mover)(null)->assertStatus(422)
            ->assertJson(['message' => 'No hay otra cuenta de pago móvil activa que reciba órdenes: activa una o crea otra.']);
    });

    it('«Tu día»: las cuentas desactivadas que todavía tienen órdenes abiertas', function () {
        expect(app(PaymentAccounts::class)->inactiveWithOpenOrders())->toBe([['id' => $this->a, 'name' => 'A', 'open' => 3]]);
        Sanctum::actingAs($this->admin);
        ($this->mover)($this->c)->assertOk();
        expect(app(PaymentAccounts::class)->inactiveWithOpenOrders())->toBe([]);
    });
});

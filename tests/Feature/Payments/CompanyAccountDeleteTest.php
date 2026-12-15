<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// Plan .236 (datos-2, dueño 14/12/2026): borrar una cuenta de cobro ya no le quita la cuenta a todos sus pedidos. Solo el
// Admin borra, y solo una cuenta que nunca se usó (ningún pedido, comprobante, conciliación, pago ni aviso al cliente la
// tiene); una que ya recibió pagos solo se apaga. En la base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    Schema::create('statement_sources', fn ($t) => [$t->id(), $t->string('name'), $t->string('currency', 8)->nullable(), $t->timestamps()]);
    Schema::create('company_accounts', fn ($t) => [$t->id(), $t->string('name'), $t->string('icon')->nullable(), $t->string('method')->nullable(),
        $t->string('currency')->nullable(), $t->unsignedBigInteger('statement_source_id')->nullable(), $t->unsignedBigInteger('financial_account_id')->nullable(),
        $t->json('details')->nullable(), $t->boolean('is_active')->default(true), $t->boolean('takes_orders')->default(true), $t->timestamps()]);
    Schema::table('orders', fn ($t) => $t->timestamp('payment_account_at')->nullable());
    Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path')->nullable(), $t->timestamps()]);
    Schema::create('receipt_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('payment_receipt_id')->nullable(), $t->unsignedBigInteger('order_id')->nullable(),
        $t->string('status')->default('ok'), $t->string('kind')->nullable(), $t->unsignedBigInteger('company_account_id')->nullable(),
        $t->timestamp('reviewed_at')->nullable(), $t->timestamps()]);
    Schema::create('reconciliation_items', fn ($t) => [$t->id(), $t->unsignedBigInteger('company_account_id')->nullable(), $t->timestamps()]);
    Schema::create('payable_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('company_account_id')->nullable(), $t->timestamps()]);
    Schema::create('inventory_transfer_trips', fn ($t) => [$t->id(), $t->unsignedBigInteger('company_account_id')->nullable(), $t->timestamps()]);
    Schema::create('pay_notices', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('payment_account_id')->nullable(),
        $t->string('status')->default('pending'), $t->timestamps()]);

    $cuenta = fn (string $name) => DB::table('company_accounts')->insertGetId(['name' => $name, 'method' => 'pago_movil', 'currency' => 'VES',
        'details' => json_encode([['label' => 'Teléfono', 'value' => '0414-0000000']])]);
    $this->nueva = $cuenta('Nueva');
    $this->usada = $cuenta('Banesco Juan');
    $this->otra = $cuenta('Mercantil');
    $this->pedido = PedidosBase::pedidoEn('Confirmado', ['payment_account_id' => $this->usada]);
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
});

describe('borrar una cuenta de la empresa (datos-2)', function () {
    it('el Admin borra una cuenta que nunca se usó', function () {
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/company-accounts/{$this->nueva}")->assertNoContent();
        expect(DB::table('company_accounts')->count())->toBe(2);
    });

    it('una cuenta con pedidos no se borra: 422, y los pedidos siguen con su cuenta', function () {
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/company-accounts/{$this->usada}")->assertStatus(422)
            ->assertJsonPath('message', '«Banesco Juan» ya recibió pagos: no se puede borrar, porque se perdería a qué cuenta pagó cada cliente. Apágala con el interruptor «Activa».');
        expect(DB::table('company_accounts')->where('id', $this->usada)->exists())->toBeTrue()
            ->and((int) DB::table('orders')->where('id', $this->pedido->id)->value('payment_account_id'))->toBe($this->usada);
    });

    it('tampoco si solo la tiene un comprobante, una conciliación, un pago, un viaje o un aviso al cliente', function () {
        Sanctum::actingAs($this->admin);
        foreach ([['receipt_checks', 'company_account_id'], ['reconciliation_items', 'company_account_id'], ['payable_payments', 'company_account_id'],
            ['inventory_transfer_trips', 'company_account_id']] as [$table, $column]) {
            DB::table($table)->insert([$column => $this->otra]);
            $this->deleteJson("/api/company-accounts/{$this->otra}")->assertStatus(422);
            DB::table($table)->delete();
        }
        DB::table('pay_notices')->insert(['order_id' => $this->pedido->id, 'payment_account_id' => $this->otra, 'status' => 'sent']);
        $this->deleteJson("/api/company-accounts/{$this->otra}")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'ya recibió pagos'));
        expect(DB::table('company_accounts')->where('id', $this->otra)->exists())->toBeTrue();
    });

    it('el Gerente y el Master ya no borran', function () {
        foreach (['Gerente', 'Master'] as $i => $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol, $rol, 10 + $i));
            $this->deleteJson("/api/company-accounts/{$this->nueva}")->assertForbidden();
        }
        expect(DB::table('company_accounts')->where('id', $this->nueva)->exists())->toBeTrue();
    });

    it('la lista dice cuál se usó (solo a administración)', function () {
        Sanctum::actingAs($this->admin);
        $rows = collect($this->getJson('/api/company-accounts')->assertOk()->json())->keyBy('id');
        expect($rows[$this->nueva]['used'])->toBeFalse()
            ->and($rows[$this->usada]['used'])->toBeTrue();

        Sanctum::actingAs(PedidosBase::rol('Vendedor', 'Gigi', 7));
        $rows = collect($this->getJson('/api/company-accounts')->assertOk()->json());
        expect($rows->first())->not->toHaveKey('used')
            ->and($rows->first())->not->toHaveKey('open_orders');
    });
});

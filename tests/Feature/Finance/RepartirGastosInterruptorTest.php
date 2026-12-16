<?php

use App\Models\Role;
use App\Models\User;
use App\Services\Finance\FinancialCpa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// panel-y-reportes-3: el interruptor «Repartir los gastos de una ciudad o de un producto en el C y el BE». La migración lo
// enciende al publicar, con su anotación en la auditoría financiera (una sola vez; si ya tenía un valor, no lo toca), y su
// vuelta atrás lo apaga solo si sigue encendido por ella. El dueño lo apaga o enciende en Finanzas › «Configuración», y queda en
// la auditoría. En una base en memoria.

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->string('surnames')->default('');
        $t->string('phone')->default('');
        $t->string('address')->default('');
        $t->string('email')->unique();
        $t->string('password');
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->rememberToken();
        $t->timestamps();
    });
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('financial_audit_logs', fn ($t) => [$t->id(), $t->string('action', 40), $t->string('subject_type', 40), $t->unsignedBigInteger('subject_id')->nullable(),
        $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
        $t->timestamp('created_at')->nullable()]);
    $this->migration = require database_path('migrations/2026_12_16_140100_cpa_spread_on_at_publish.php');
});

it('al publicar lo enciende y lo anota; correrla otra vez no cambia nada; volver atrás lo apaga', function () {
    expect(FinancialCpa::spreadOn())->toBeFalse();

    $this->migration->up();
    $this->migration->up();
    expect(FinancialCpa::spreadOn())->toBeTrue()
        ->and(DB::table('financial_audit_logs')->where('action', 'finance_settings_updated')->count())->toBe(1)
        ->and(json_decode(DB::table('financial_audit_logs')->value('after'), true))->toBe(['cpa_spread_expenses' => true]);

    $this->migration->down();
    expect(FinancialCpa::spreadOn())->toBeFalse();
});

it('si el dueño ya lo había puesto (por ejemplo, apagado), la migración no lo toca', function () {
    DB::table('settings')->insert(['key' => FinancialCpa::SETTING_SPREAD, 'value' => '0']);
    $this->migration->up();

    expect(FinancialCpa::spreadOn())->toBeFalse()
        ->and(DB::table('financial_audit_logs')->count())->toBe(0);
});

it('el dueño lo apaga en Finanzas › «Configuración» y queda en la auditoría', function () {
    $this->migration->up();
    $role = Role::forceCreate(['description' => 'Admin']);
    Sanctum::actingAs(User::forceCreate(['names' => 'Dueño', 'email' => 'duenio@prueba.test', 'password' => 'x', 'role_id' => $role->id]));
    // Lo que el resto de la configuración lee: los productos y sus márgenes (vacío aquí)
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('product_financial_settings', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('target_type', 10)->default('sales'),
        $t->decimal('target_pct', 5, 2)->default(20), $t->timestamps()]);
    Schema::create('inventory_lots', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->decimal('unit_cost_usd', 12, 4)->nullable(),
        $t->string('cost_source', 20)->nullable(), $t->dateTime('received_at'), $t->timestamps()]);

    expect($this->getJson('/api/finance/settings')->assertOk()->json('cpa_spread_expenses'))->toBeTrue();

    $this->putJson('/api/finance/settings', ['maturity_lag_days' => 4, 'analysis_window_days' => 7, 'commission_order' => 1, 'commission_upsell_unit' => 1,
        'commission_deliverer' => 1, 'cpa_spread_expenses' => false])->assertOk();

    expect(FinancialCpa::spreadOn())->toBeFalse();
    $last = DB::table('financial_audit_logs')->orderByDesc('id')->first();
    expect(json_decode($last->before, true)['cpa_spread_expenses'])->toBeTrue()
        ->and(json_decode($last->after, true)['cpa_spread_expenses'])->toBeFalse();
});

<?php

namespace Tests\Support;

use App\Models\FinancialAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * .250 (dinero-9 y dinero-13): la base de las pruebas de la caja (ChangeAccountTest, RiderPayoutCashTest,
 * TeamPaymentsTest y, del Plan «.237», bloque 5, CenterCashAccountTest). Arma lo de PedidosBase (las órdenes, sus pagos y su
 * vuelto) y le suma la caja con sus migraciones de verdad (las cuentas, el libro y el historial de Finanzas), las cuentas de
 * la empresa, la conciliación, los gastos, los pagos a los repartidores propios, las entregas de la caja del centro y las
 * tablas que mira «todo de nuevo» (resyncAll) vacías. En la base en memoria: no toca la base local.
 */
final class CajaBase
{
    public static function esquema(): void
    {
        PedidosBase::esquema();
        Schema::create('statement_sources', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
        Schema::create('company_accounts', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('method')->nullable();
            $t->string('currency', 5)->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('takes_orders')->default(true);
            $t->json('details')->nullable();
            $t->unsignedBigInteger('statement_source_id')->nullable();
            $t->timestamps();
        });
        Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->timestamps()]);
        Schema::create('reconciliation_days', fn ($t) => [$t->id(), $t->date('date'), $t->timestamps()]);
        Schema::create('reconciliation_items', fn ($t) => [$t->id(), $t->unsignedBigInteger('reconciliation_day_id'), $t->unsignedBigInteger('company_account_id')->nullable(),
            $t->unsignedBigInteger('order_id')->nullable(), $t->string('status')->default('pending'), $t->timestamps()]);
        Schema::create('order_refunds', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->decimal('amount_usd', 10, 2), $t->string('method')->nullable(),
            $t->timestamp('refunded_at')->nullable(), $t->unsignedBigInteger('financial_account_id')->nullable(), $t->decimal('amount', 16, 2)->nullable(),
            $t->string('currency', 5)->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->timestamps()]);
        // Lo que mira «todo de nuevo» (resyncAll), vacío
        Schema::create('cash_movements', fn ($t) => [$t->id(), $t->timestamps()]);
        Schema::create('payable_payments', fn ($t) => [$t->id(), $t->date('paid_at')->nullable(), $t->timestamps()]);
        Schema::create('inventory_transfer_trips', fn ($t) => [$t->id(), $t->date('trip_date')->nullable(), $t->timestamps()]);
        Schema::create('recurring_expense_payments', fn ($t) => [$t->id(), $t->date('paid_at')->nullable(), $t->timestamps()]);
        Schema::create('receivable_collections', fn ($t) => [$t->id(), $t->date('collected_at')->nullable(), $t->timestamps()]);
        // Las comisiones (lo que ganó cada vendedora) y la del líder de editores
        Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
            $t->decimal('amount_usd', 10, 2), $t->string('currency', 10)->default('USD'), $t->decimal('rate', 10, 4)->default(1), $t->date('earning_date'), $t->timestamps()]);
        Schema::create('leader_commissions', fn ($t) => [$t->id(), $t->unsignedBigInteger('earning_id')->nullable(), $t->unsignedBigInteger('order_id')->nullable(),
            $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('leader_id'), $t->unsignedBigInteger('sales_group_id')->nullable(),
            $t->decimal('base_usd', 10, 2)->default(0), $t->decimal('pct', 5, 2)->default(0), $t->decimal('amount_usd', 10, 2), $t->date('earning_date'), $t->timestamps()]);
        Schema::create('editor_commissions', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id'), $t->date('period_start'), $t->date('period_end'), $t->date('payday'),
            $t->decimal('profit_usd', 12, 2)->default(0), $t->decimal('reserve_pct', 5, 2)->default(10), $t->decimal('pct', 5, 2)->default(1),
            $t->decimal('own_usd', 12, 2)->default(0), $t->decimal('carry_usd', 12, 2)->default(0), $t->decimal('amount_usd', 12, 2), $t->timestamp('frozen_at')->nullable(),
            $t->timestamps()]);
        (require database_path('migrations/2026_10_29_300000_create_calendar_tables.php'))->up();

        // La caja de verdad: el historial de Finanzas y los gastos, las cuentas y su libro, y los pagos a los repartidores propios
        (require database_path('migrations/2026_10_13_100000_create_expenses_tables.php'))->up();
        (require database_path('migrations/2026_10_14_170000_create_cash_ledger_tables.php'))->up();
        (require database_path('migrations/2026_10_24_300000_create_rider_trips_and_payouts_tables.php'))->up();
        // …y lo que la caja del centro le entregó al Admin («Me lo entregaron»; su migración también le suma columnas a los turnos)
        Schema::create('logistics_shifts', fn ($t) => [$t->id(), $t->timestamps()]);
        (require database_path('migrations/2026_10_27_400000_create_center_cash_tables.php'))->up();
        // .250: lo que se agrega (dos veces: tienen que poder correr otra vez sin romperse)
        foreach (self::MIGRATIONS as $file) {
            (require database_path("migrations/{$file}"))->up();
            (require database_path("migrations/{$file}"))->up();
        }
    }

    /** Las migraciones de la .250 y, la última, la del Plan «.237», bloque 5 (la caja del centro). */
    public const MIGRATIONS = [
        '2026_12_15_231000_add_change_account_to_order_change_extras.php',
        '2026_12_15_231001_create_team_payments_table.php',
        '2026_12_15_231002_add_financial_account_to_rider_payouts.php',
        '2026_12_15_211100_add_financial_accounts_to_center_cash_movements.php',
    ];

    /** Una cuenta de la caja, con su saldo inicial del 14/10/2026. */
    public static function cuenta(string $name, string $currency, string $kind = 'bank', bool $active = true, ?int $agency = null): int
    {
        return FinancialAccount::forceCreate(['name' => $name, 'kind' => $kind, 'currency' => $currency, 'agency_id' => $agency, 'opening_balance' => 0,
            'opening_date' => '2026-10-14', 'is_active' => $active])->id;
    }

    /** Una cuenta de la empresa (Módulo 1) de ese método, que entra a esa cuenta de la caja. */
    public static function cuentaEmpresa(string $name, string $method, string $currency, ?int $financialAccount): int
    {
        return DB::table('company_accounts')->insertGetId(['name' => $name, 'method' => $method, 'currency' => $currency, 'is_active' => true,
            'financial_account_id' => $financialAccount]);
    }

    /** Las tasas del día: la Binance (la última de currencies) y la BCV euro (la de settings). */
    public static function tasas(float $binance, float $euro): void
    {
        DB::table('currencies')->insert(['description' => 'binance_usd', 'value' => $binance, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('settings')->where('key', 'rate_bcv_eur')->delete();
        DB::table('settings')->insert(['key' => 'rate_bcv_eur', 'value' => (string) $euro, 'created_at' => now(), 'updated_at' => now()]);
    }
}

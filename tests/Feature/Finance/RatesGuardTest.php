<?php

use App\Models\FinancialAuditLog;
use App\Models\Setting;
use App\Services\Assistant\Actions\ActionContext;
use App\Services\Assistant\Actions\Tools\RatesChangeTool;
use App\Services\Assistant\Tools\ToolProblem;
use App\Services\Finance\ExchangeRates;
use App\Services\Finance\RateChangeNeedsConfirmation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// Plan .236 (dinero-5 = n8n-10, dueño 14/12/2026): la tasa del día ya no se guarda en 0 y, si una salta más de un 5 % contra la
// guardada, pregunta «¿Seguro? Ayer era Bs X…» antes de guardar (la pantalla y la tarjeta del asistente). En la base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 20, 2), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    Schema::create('financial_audit_logs', fn ($t) => [$t->id(), $t->string('action', 40), $t->string('subject_type', 40), $t->unsignedBigInteger('subject_id')->nullable(),
        $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamp('created_at')->nullable()]);
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    // Las tasas que se guardaron ayer a las 9: BCV 300, euro 320 y Binance 360
    Carbon::setTestNow('2026-12-13 09:00:00');
    app(ExchangeRates::class)->set(['bcv_usd' => 300, 'bcv_eur' => 320, 'binance_usd' => 360], 1);
    Carbon::setTestNow('2026-12-14 10:00:00');
    $this->tasas = fn (array $x = []) => $x + ['bcv_usd' => '300.00', 'bcv_eur' => '320.00', 'binance_usd' => '360.00'];
});

afterEach(fn () => Carbon::setTestNow());

describe('«Tasa del dólar» (POST /currency)', function () {
    it('no guarda una tasa en 0: 422 con «La tasa tiene que ser mayor que 0.»', function () {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/currency', ($this->tasas)(['binance_usd' => '0']))->assertStatus(422)
            ->assertJsonPath('errors.binance_usd.0', 'La tasa tiene que ser mayor que 0.');
        expect((float) Setting::get('rate_binance_usd'))->toBe(360.0)
            ->and(DB::table('currencies')->count())->toBe(3);
    });

    it('justo 5 % guarda sin preguntar', function () {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/currency', ($this->tasas)(['binance_usd' => '378.00']))->assertOk();
        expect((float) Setting::get('rate_binance_usd'))->toBe(378.0);
    });

    it('un poco más del 5 % pregunta y no guarda nada', function () {
        Sanctum::actingAs($this->admin);
        $r = $this->postJson('/api/currency', ($this->tasas)(['binance_usd' => '378.01']))->assertStatus(422)
            ->assertJsonPath('code', 'big_change');
        expect($r->json('changes.0'))->toMatchArray(['key' => 'binance_usd', 'before' => 360, 'after' => 378.01, 'pct' => 5])
            ->and($r->json('message'))->toStartWith('¿Seguro? Ayer era')
            ->and($r->json('changes.0.message'))->toStartWith('¿Seguro? Ayer era Bs 360,00 la Binance y ahora pones Bs 378,01')
            ->and((float) Setting::get('rate_binance_usd'))->toBe(360.0)
            ->and(DB::table('currencies')->count())->toBe(3);
    });

    it('un cero de menos (90 %) pregunta; con «Sí, guardar» (confirm=1) guarda y queda en el historial', function () {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/currency', ($this->tasas)(['binance_usd' => '36.00']))->assertStatus(422)->assertJsonPath('changes.0.pct', 90);
        $this->postJson('/api/currency', ($this->tasas)(['binance_usd' => '36.00', 'confirm' => '1']))->assertOk();
        expect((float) Setting::get('rate_binance_usd'))->toBe(36.0)
            ->and(FinancialAuditLog::where('action', 'rates_updated')->count())->toBe(2);
    });

    it('la primera vez (sin tasas guardadas) no compara', function () {
        DB::table('currencies')->delete();
        DB::table('settings')->whereIn('key', ['rate_bcv_usd', 'rate_bcv_eur', 'rate_binance_usd'])->delete();
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/currency', ['bcv_usd' => '36', 'bcv_eur' => '40', 'binance_usd' => '360'])->assertOk();
        expect((float) Setting::get('rate_bcv_usd'))->toBe(36.0);
    });

    it('el Gerente no guarda tasas', function () {
        Sanctum::actingAs(PedidosBase::rol('Gerente', 'Geri', 2));
        $this->postJson('/api/currency', ($this->tasas)(['binance_usd' => '361']))->assertForbidden();
    });
});

describe('ExchangeRates::set (lo que usan la pantalla y el asistente)', function () {
    it('con 0 no guarda nada; un salto sin confirmar pregunta; confirmado guarda', function () {
        $rates = app(ExchangeRates::class);
        expect(fn () => $rates->set(['bcv_usd' => 300, 'bcv_eur' => 320, 'binance_usd' => 0], 1))
            ->toThrow(InvalidArgumentException::class, 'La tasa Binance tiene que ser mayor que 0.');
        expect(DB::table('currencies')->count())->toBe(3);

        try {
            $rates->set(['bcv_usd' => 300, 'bcv_eur' => 320, 'binance_usd' => 36], 1);
            $this->fail('Tenía que preguntar');
        } catch (RateChangeNeedsConfirmation $e) {
            expect($e->changes[0]['pct'])->toBe(90.0)
                ->and($e->getMessage())->toStartWith('¿Seguro? Ayer era Bs 360,00 la Binance');
        }
        expect((float) Setting::get('rate_binance_usd'))->toBe(360.0);

        $rates->set(['bcv_usd' => 300, 'bcv_eur' => 320, 'binance_usd' => 36], 1, confirmed: true);
        expect((float) Setting::get('rate_binance_usd'))->toBe(36.0);
    });
});

describe('«Tu asistente»: la tarjeta de proponer_tasas', function () {
    beforeEach(function () {
        $this->contexto = new ActionContext($this->admin, null, [], CarbonImmutable::now());
        $this->tool = app(RatesChangeTool::class);
    });

    it('avisa desde el 5 % con la misma pregunta de la pantalla; con 2,8 %, nada', function () {
        $p = $this->tool->propose(['bcv_usd' => null, 'bcv_eur' => null, 'binance_usd' => 378.01], $this->contexto);
        expect($p->warnings)->toHaveCount(1)
            ->and($p->warnings[0])->toStartWith('¿Seguro? Ayer era Bs 360,00');
        expect($this->tool->propose(['bcv_usd' => null, 'bcv_eur' => null, 'binance_usd' => 370], $this->contexto)->warnings)->toBe([]);
    });

    it('con 0, el aviso de siempre; «Confirmar» guarda aunque salte (la tarjeta ya preguntó)', function () {
        expect(fn () => $this->tool->propose(['bcv_usd' => null, 'bcv_eur' => null, 'binance_usd' => 0], $this->contexto))
            ->toThrow(ToolProblem::class, 'La tasa Binance tiene que ser un número mayor que 0.');

        $p = $this->tool->propose(['bcv_usd' => null, 'bcv_eur' => null, 'binance_usd' => 36], $this->contexto);
        $this->tool->execute($p->payload, $this->contexto);
        expect((float) Setting::get('rate_binance_usd'))->toBe(36.0);
    });
});

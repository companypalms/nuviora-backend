<?php

use App\Jobs\ReadCourierGuide;
use App\Models\OrderCourierCost;
use App\Services\Finance\CourierCosts;
use App\Services\Finance\CourierGuideReader;
use App\Services\Orders\CourierZone;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CostosBase;
use Tests\Support\PedidosBase;

// Dueño, 22/12/2026 (FICHA-COSTOS-ENCOMIENDAS, paso 1): lo que cobró MRW o Zoom, leído de la foto de la guía en segundo plano. Con la
// Binance del día (200 Bs) y el promedio en $5. «Por revisar», sin clave o con la IA caída, cuenta el promedio.

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 15:00:00');
    CostosBase::esquema();
    PedidosBase::fingir(true);
    CostosBase::promedio(5);
    foreach (['admin' => ['Admin', 1], 'gerente' => ['Gerente', 2], 'agencia' => ['Agencia', 5], 'vendedor' => ['Vendedor', 7]] as $k => [$rol, $id]) {
        $this->{$k} = PedidosBase::rol($rol, null, $id);
    }
    Sanctum::actingAs($this->agencia);
});

afterEach(fn () => Carbon::setTestNow());

function costoFila($o): ?OrderCourierCost
{
    return OrderCourierCost::where('order_id', $o->id)->first();
}

function costoCuenta($o): array
{
    $f = CostosBase::numeros($o);

    return [(float) $f->courier_cost, $f->courier_cost_source, (float) $f->delivery_cost];
}

function costoMotivos($o): array
{
    return array_column(costoFila($o)->reasons ?? [], 'key');
}

function costoTasa(float $valor, string $dia): void
{
    DB::table('currencies')->insert(['description' => 'binance_usd', 'value' => $valor, 'created_at' => "{$dia} 08:00:00", 'updated_at' => "{$dia} 08:00:00"]);
    Carbon::setTestNow("{$dia} 10:00:00");
}

function costoCorregir($o, float $usd): void
{
    app(CourierCosts::class)->correct($o->fresh(), $usd, 'USD', 'La vi yo', test()->admin);
}

describe('la lectura de la guía', function () {
    it('en dólares: vale lo leído', function () {
        CostosBase::openAi(CostosBase::lectura());
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o)->assertOk();

        expect(costoFila($o)->status)->toBe('read')->and(costoFila($o)->guide_number)->toBe('0012345')
            ->and(costoCuenta($o))->toBe([6.5, 'guide', 6.5]);
        // la misma forma de llamar que los comprobantes: nada se guarda en OpenAI y no se manda nada del pedido
        Http::assertSent(fn ($r) => !str_contains($r->url(), 'openai') || ($r['store'] === false && $r['text']['format']['name'] === 'guia_encomienda'
            && !str_contains(json_encode([$r['instructions'], $r['input'][0]['content'][0]]), 'María')));
    });

    it('en bolívares: a dólares con la Binance de ese día, que queda guardada aunque mañana cambie', function () {
        CostosBase::openAi(CostosBase::lectura(['monto_tal_cual' => 'Bs. 1.400,00', 'monto' => 1400, 'moneda' => 'VES']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        DB::table('currencies')->insert(['description' => 'binance_usd', 'value' => 350, 'created_at' => '2026-12-23 08:00:00', 'updated_at' => '2026-12-23 08:00:00']);
        Carbon::setTestNow('2026-12-23 09:00:00');

        expect(costoFila($o)->rate)->toBe(200.0)->and(costoFila($o)->amount)->toBe(1400.0)
            ->and(costoCuenta($o))->toBe([7.0, 'guide', 7.0])
            ->and(CourierCosts::rateOn(Carbon::parse('2026-12-22')))->toBe(200.0);
    });

    it('queda «Por revisar» y cuenta el promedio', function (array $lectura, string $motivo) {
        CostosBase::openAi(CostosBase::lectura($lectura));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o)->assertOk();

        expect(costoFila($o)->status)->toBe('review')->and(costoMotivos($o))->toContain($motivo)
            ->and(costoCuenta($o))->toBe([5.0, 'review', 5.0]);
    })->with([
        'borrosa' => [['motivo_ilegible' => 'borrosa', 'confianza_campos' => ['monto' => 'media']], 'unsure'],
        'sin precio' => [['monto' => null, 'monto_tal_cual' => null, 'moneda' => null, 'confianza_campos' => ['monto' => 'baja']], 'no_price'],
        'el monto no es el que copió' => [['monto' => 65], 'unsure'],
        'otra moneda' => [['moneda' => 'otra'], 'currency'],
        'más del doble del promedio' => [['monto' => 10.01, 'monto_tal_cual' => '$ 10,01'], 'double'],
        'de la otra empresa' => [['empresa' => 'Zoom'], 'company'],
        'de una empresa que no usamos' => [['empresa' => 'otra'], 'company'],
        'no es una guía' => [['es_guia' => false], 'not_guide'],
    ]);

    // Dueño, 30/12/2026: 11 guías de MRW quedaron «Por revisar» porque su etiqueta no dice «MRW»
    describe('la etiqueta de MRW', function () {
        beforeEach(fn () => DB::table('currencies')->insert(['description' => 'binance_usd', 'value' => 1000, 'created_at' => now(), 'updated_at' => now()]));

        it('se reconoce aunque la IA diga Zoom, y el único motivo es que es de cobro a destino', function () {
            CostosBase::openAi(CostosBase::etiqueta());
            $o = CostosBase::encomienda();
            CostosBase::subir($this, $o)->assertOk();

            expect(costoMotivos($o))->toBe(['collect'])->and(costoFila($o)->guide_company)->toBe('MRW')->and(costoFila($o)->amount)->toBe(3512.68);
        });

        it('si el pedido dice Zoom, lo avisa', function () {
            CostosBase::openAi(CostosBase::etiqueta());
            $o = CostosBase::encomienda('Zoom');
            CostosBase::subir($this, $o)->assertOk();

            expect(costoMotivos($o))->toBe(['collect', 'company']);
        });

        it('con el envío pagado vale sola, por el total y no por «PRECIO CUP»', function (array $x) {
            CostosBase::openAi(CostosBase::etiqueta($x + ['pago_envio' => 'pagado', 'monto' => 1907.04, 'monto_tal_cual' => 'BS. 1.907,04']));
            $o = CostosBase::encomienda();
            CostosBase::subir($this, $o)->assertOk();

            expect(costoFila($o)->status)->toBe('read')->and(costoFila($o)->amount)->toBe(3512.68)->and(costoCuenta($o)[1])->toBe('guide');
        })->with(['el recuadro en cero' => [['mrw_cobro_en_destino' => 0]], 'sin el recuadro' => [['mrw_cobro_en_destino' => null]]]);

        it('con dudas nunca vale sola', function (array $x, string $duda) {
            $r = CourierGuideReader::parse(CostosBase::etiqueta($x));

            expect($r['secure'])->toBeFalse()->and($r['unsure'])->toContain($duda)->and($r['company'])->toBe('MRW');
        })->with([
            'el recuadro y la suma no dan lo mismo' => [['mrw_cobro_en_destino' => 8512.68], 'el monto'],
            'sin recuadro y sin uno de los montos' => [['mrw_cobro_en_destino' => null, 'mrw_md' => null, 'pago_envio' => 'pagado'], 'el monto'],
            'dice pagado, pero el recuadro tiene monto' => [['pago_envio' => 'pagado'], CourierGuideReader::UNSURE_PAID],
            'la foto corta el recuadro' => [['mrw_cobro_en_destino' => null, 'pago_envio' => null], CourierGuideReader::UNSURE_PAID],
        ]);

        it('el recuadro con monto manda: es de cobro a destino aunque la IA diga pagado', function () {
            expect(CourierGuideReader::parse(CostosBase::etiqueta(['pago_envio' => 'pagado']))['pays'])->toBe(CourierGuideReader::COLLECT);
        });

        it('la captura de un pago móvil sigue sin valer como guía', function () {
            CostosBase::openAi(CostosBase::lectura(['es_guia' => false, 'es_etiqueta_mrw' => false, 'empresa' => null]));
            $o = CostosBase::encomienda();
            CostosBase::subir($this, $o)->assertOk();

            expect(costoMotivos($o))->toBe(['not_guide']);
        });
    });

    it('justo el doble del promedio todavía vale', function () {
        CostosBase::openAi(CostosBase::lectura(['monto' => 10, 'monto_tal_cual' => '$ 10,00']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);

        expect(costoCuenta($o))->toBe([10.0, 'guide', 10.0]);
    });

    it('el número de guía de otro pedido, escrito distinto, queda «Por revisar» y dice cuál es', function () {
        CostosBase::openAi(CostosBase::lectura(), CostosBase::lectura(['numero_guia' => 'mrw 0012345']));
        [$a, $b] = [CostosBase::encomienda('MRW', ['name' => '#1001']), CostosBase::encomienda('MRW', ['name' => '#1002'])];
        CostosBase::subir($this, $a);
        CostosBase::subir($this, $b);

        expect(costoCuenta($a)[1])->toBe('guide')->and(costoMotivos($b))->toBe(['repeated'])
            ->and(costoFila($b)->reasons[0]['text'])->toContain('#1001')->and(costoCuenta($b))->toBe([5.0, 'review', 5.0]);
    });

    it('sin la tasa del día no inventa una', function () {
        DB::table('currencies')->delete();
        CostosBase::openAi(CostosBase::lectura(['monto_tal_cual' => 'Bs 1.400,00', 'monto' => 1400, 'moneda' => 'VES']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);

        expect(costoMotivos($o))->toBe(['no_rate'])->and(costoCuenta($o)[0])->toBe(5.0);
    });

    it('si el modelo principal no la lee con seguridad, la lee el de respaldo', function () {
        config(['services.openai.receipt_fallback_model' => 'el-de-respaldo']);
        CostosBase::openAi(CostosBase::lectura(['confianza_campos' => ['monto' => 'baja']]), CostosBase::lectura());
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);

        expect(costoCuenta($o))->toBe([6.5, 'guide', 6.5]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'openai') && $r['model'] === 'el-de-respaldo');
    });

    it('le cambian la empresa al pedido: se revisa otra vez, sin llamar a la IA', function () {
        CostosBase::openAi(CostosBase::lectura(['empresa' => 'Zoom']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        expect(costoMotivos($o))->toBe(['company']);

        $o->fresh()->forceFill(['courier_company' => 'Zoom'])->save();
        app(CourierCosts::class)->companyChanged($o->fresh());

        expect(costoFila($o)->status)->toBe('read')->and(costoCuenta($o))->toBe([6.5, 'guide', 6.5]);
    });
});

describe('lo que encontró la revisión', function () {
    $bs = fn (float $monto, array $x = []) => CostosBase::lectura(['monto_tal_cual' => 'Bs ' . number_format($monto, 2, ',', '.'), 'monto' => $monto, 'moneda' => 'VES'] + $x);

    it('otra foto de otra guía, con lo de antes corregido: la corrección nueva usa la tasa del día de la guía nueva', function () use ($bs) {
        CostosBase::openAi($bs(1400), $bs(2400, ['numero_guia' => '99887766']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        Sanctum::actingAs($this->admin);
        $url = "/api/orders/{$o->id}/courier-cost";
        $this->putJson($url, ['amount' => 1300, 'currency' => 'VES', 'reason' => 'uno'])->assertJsonPath('data.courier.usd', 6.5);
        costoTasa(400, '2026-12-27');
        // con la misma foto, corregir otra vez días después usa la tasa de esa foto
        $this->putJson($url, ['amount' => 1200, 'currency' => 'VES', 'reason' => 'dos'])->assertJsonPath('data.courier.rate', 200)->assertJsonPath('data.courier.usd', 6);
        Sanctum::actingAs($this->agencia);
        CostosBase::subir($this, $o->fresh())->assertOk();

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/orders/{$o->id}/costs")->assertJsonPath('data.courier.rate_for_day', 400)->assertJsonPath('data.courier.usd', 6);
        $this->putJson($url, ['amount' => 2400, 'currency' => 'VES', 'reason' => 'guía nueva'])->assertJsonPath('data.courier.rate', 400)->assertJsonPath('data.courier.usd', 6);
        expect(costoCuenta($o))->toBe([6.0, 'corrected', 6.0]);
    });

    it('otra foto de la misma guía, días después, no cambia su tasa', function () use ($bs) {
        CostosBase::openAi($bs(1400), $bs(1400, ['numero_guia' => null]), $bs(1400));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        costoTasa(280, '2026-12-29');
        CostosBase::subir($this, $o->fresh()); // borrosa: no se le ve el número
        expect(costoCuenta($o)[1])->toBe('review');
        CostosBase::subir($this, $o->fresh());

        expect(costoFila($o)->rate)->toBe(200.0)->and(costoCuenta($o))->toBe([7.0, 'guide', 7.0]);
    });

    it('la guía de un pedido ya corregido se detecta en otro, aunque se lea después de corregirlo', function () {
        Queue::fake();
        [$a, $b] = [CostosBase::encomienda('MRW', ['name' => '#1001']), CostosBase::encomienda('MRW', ['name' => '#1002'])];
        CostosBase::subir($this, $a);
        costoCorregir($a, 6.5);
        $lee = CourierGuideReader::parse(CostosBase::lectura());
        app(CourierCosts::class)->record($a->id, $a->fresh()->courier_guide_photo, $lee);
        CostosBase::subir($this, $b);
        app(CourierCosts::class)->record($b->id, $b->fresh()->courier_guide_photo, $lee);

        expect(costoCuenta($a))->toBe([6.5, 'corrected', 6.5])->and(costoFila($a)->guide_number)->toBe('0012345')->and(costoFila($a)->status)->toBe('pending')
            ->and(costoMotivos($b))->toBe(['repeated'])->and(costoCuenta($b))->toBe([5.0, 'review', 5.0]);
        // y en el corregido se avisa
        Sanctum::actingAs($this->gerente);
        $this->getJson("/api/orders/{$a->id}/costs")->assertJsonPath('data.courier.repeated_in', '#1002')->assertJsonPath('data.courier.reasons', []);
        $this->getJson("/api/orders/{$b->id}/costs")->assertJsonPath('data.courier.repeated_in', null);
    });

    it('otra foto en un pedido corregido: se lee su número nuevo, sin tocar el monto', function () {
        CostosBase::openAi(CostosBase::lectura(), CostosBase::lectura(['numero_guia' => '99887766', 'monto' => 7, 'monto_tal_cual' => '$7,00']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        costoCorregir($o, 4.2);
        CostosBase::subir($this, $o->fresh())->assertOk();

        expect(costoFila($o)->guide_number)->toBe('99887766')->and(costoFila($o)->amount)->toBe(4.2)->and(costoCuenta($o))->toBe([4.2, 'corrected', 4.2]);
    });

    it('la misma guía leída con el nombre de la empresa pegado, o sin verse la empresa, es la misma', function (array $primera) {
        CostosBase::openAi(CostosBase::lectura($primera), CostosBase::lectura(['numero_guia' => '0012345']));
        [$a, $b] = [CostosBase::encomienda(), CostosBase::encomienda()];
        CostosBase::subir($this, $a);
        CostosBase::subir($this, $b);

        expect(costoMotivos($b))->toBe(['repeated'])->and(costoCuenta($b)[1])->toBe('review');
    })->with(['MRW-0012345' => [['numero_guia' => 'MRW-0012345']], 'sin empresa' => [['numero_guia' => '0012345', 'empresa' => null]]]);

    it('una guía que da $0,00 queda «Por revisar»', function () use ($bs) {
        CostosBase::openAi($bs(0.6));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);

        expect(costoMotivos($o))->toBe(['zero'])->and(costoCuenta($o))->toBe([5.0, 'review', 5.0]);
    });

    it('«más del doble» se compara con el promedio que cuenta en el pedido, no con el de hoy', function () {
        CostosBase::openAi(CostosBase::lectura(), CostosBase::lectura(['numero_guia' => '777777', 'monto' => 15, 'monto_tal_cual' => '$15,00']));
        [$a, $b] = [CostosBase::encomienda(), CostosBase::encomienda()];
        CostosBase::numeros();
        CostosBase::promedio(2);
        CostosBase::subir($this, $a);
        expect(costoCuenta($a))->toBe([6.5, 'guide', 6.5]);
        CostosBase::promedio(9);
        CostosBase::subir($this, $b);
        expect(costoMotivos($b))->toBe(['double'])->and(costoCuenta($b))->toBe([5.0, 'review', 5.0]);
    });

    it('le cambian la empresa y se la devuelven: vuelve el promedio del día en que se entregó', function () {
        CostosBase::promedio(5, null, 8);
        [$o, $sin] = [CostosBase::encomienda(), CostosBase::encomienda('MRW', ['courier_company' => null])];
        CostosBase::numeros();
        CostosBase::promedio(9, 10, 11);
        $empresa = fn ($p, $c) => DB::table('orders')->where('id', $p->id)->update(['courier_company' => $c]);
        $empresa($o, 'Zoom');
        $empresa($sin, 'MRW');
        expect(costoCuenta($o)[0])->toBe(8.0)->and(costoCuenta($sin)[0])->toBe(5.0);
        $empresa($o, 'MRW');
        expect(costoCuenta($o)[0])->toBe(5.0);
    });

    it('un pedido que se vuelve a entregar toma el promedio de ese día', function () {
        $o = CostosBase::encomienda();
        CostosBase::numeros();
        CostosBase::promedio(9);
        PedidosBase::pedidoEn('Cancelado');
        $st = DB::table('statuses')->pluck('id', 'description');
        DB::table('orders')->where('id', $o->id)->update(['status_id' => $st['Cancelado']]);
        expect(costoCuenta($o)[0])->toBe(0.0);
        DB::table('orders')->where('id', $o->id)->update(['status_id' => $st['Entregado']]);

        expect(costoCuenta($o))->toBe([9.0, 'estimated', 9.0]);
    });

    it('al cambiar la empresa y al corregir, el recálculo queda pedido aunque otro acabe de pasar', function () {
        CostosBase::openAi(CostosBase::lectura(['empresa' => 'Zoom']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        $o->fresh()->forceFill(['courier_company' => 'Zoom'])->save();
        CostosBase::numeros($o);
        $espera = fn () => DB::table('order_financials')->where('order_id', $o->id)->value('stale_at');
        DB::table('order_financials')->update(['stale_at' => null]);
        app(CourierCosts::class)->companyChanged($o->fresh());
        expect($espera())->not->toBeNull()->and(costoFila($o)->status)->toBe('read');

        // el recálculo se pide con la corrección ya guardada, no a mitad
        $niveles = [];
        DB::listen(function ($q) use (&$niveles) {
            if (str_contains($q->sql, 'order_financials') && str_contains($q->sql, 'insert')) {
                $niveles[] = DB::transactionLevel();
            }
        });
        $base = DB::transactionLevel();
        costoCorregir($o, 6);
        expect(array_values(array_unique($niveles)))->toBe([$base]);
    });

    it('solo con los promedios de cada empresa avisa que falta: un pedido sin empresa contaría $0', function () {
        CostosBase::promedio(null, 5, 6);
        expect(CourierZone::feeMissing())->toBeTrue()->and(costoCuenta(CostosBase::encomienda('MRW', ['courier_company' => null]))[0])->toBe(0.0)
            ->and(costoCuenta(CostosBase::encomienda())[0])->toBe(5.0);
        CostosBase::promedio(5);
        expect(CourierZone::feeMissing())->toBeFalse();
    });

    it('al corregir, dice cuándo suma según cómo terminó el pedido', function (string $estado, string $cuenta, string $mensaje) {
        $o = PedidosBase::pedidoEn($estado, ['courier_shipment' => true, 'courier_company' => 'MRW', 'city_id' => 103, 'agency_id' => 5]);
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/orders/{$o->id}/costs")->assertJsonPath('data.courier.counts', $cuenta);
        $r = $this->putJson("/api/orders/{$o->id}/courier-cost", ['amount' => 6, 'currency' => 'USD', 'reason' => 'motivo'])->assertOk();
        expect($r->json('message'))->toContain($mensaje);
    })->with([['Rechazado', 'no', 'aunque el pedido no se entregó'], ['Cancelado', 'no', 'aunque el pedido no se entregó'], ['En ruta', 'later', 'se entregue o no'], ['Entregado', 'yes', 'ya cuenta']]);

    it('sin clave, el pedido dice que la lectura está apagada', function () {
        config(['services.openai.key' => null]);
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        Sanctum::actingAs($this->gerente);
        $this->getJson("/api/orders/{$o->id}/costs")->assertJsonPath('data.courier.note', 'La lectura automática de guías está apagada.');
    });
});

// Dueño, 23/12/2026 (pregunta 120; FICHA-CINCO-ARREGLOS-DE-DINERO, versión B): lo que cobró MRW o Zoom resta aunque el pedido no se entregue
describe('el pedido que no se entregó', function () {
    /** Una encomienda que terminó así, sin entregarse, con su guía (null = sin foto). */
    function costoNoEntregado(string $estado, ?array $lectura): App\Models\Order
    {
        $o = PedidosBase::pedidoEn('En ruta', ['courier_shipment' => true, 'courier_company' => 'MRW', 'city_id' => 103, 'agency_id' => 5, 'was_shipped' => true]);
        PedidosBase::linea($o, 50);
        if ($lectura !== null) {
            CostosBase::openAi(CostosBase::lectura($lectura));
            CostosBase::subir(test(), $o)->assertOk(); // la foto se sube mientras va en camino
        }
        DB::table('orders')->where('id', $o->id)->update(['status_id' => PedidosBase::estado($estado)]);

        return $o->fresh();
    }

    it('con la guía leída resta lo que cobraron, y nada más: ni venta, ni producto', function (string $estado) {
        $o = costoNoEntregado($estado, []);
        expect(costoCuenta($o))->toBe([6.5, 'guide', 6.5]);
        $f = CostosBase::numeros($o);
        expect([(float) $f->revenue_main, (float) $f->cogs_main, $f->outcome, $f->created_date])->toBe([0.0, 0.0, 'not_delivered', '2026-12-22']);
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/orders/{$o->id}/costs")->assertJsonPath('data.courier.adds', true)->assertJsonPath('data.courier.counts', 'no')
            ->assertJsonPath('data.courier.has_guide', true)->assertJsonPath('data.profit.courier', 6.5)->assertJsonPath('data.profit.result', -6.5);
    })->with(['Rechazado', 'Cancelado']);

    it('corregida resta lo corregido, y en $0 no resta', function () {
        $o = costoNoEntregado('Rechazado', null);
        costoCorregir($o, 5);
        expect(costoCuenta($o))->toBe([5.0, 'corrected', 5.0]);
        Sanctum::actingAs($this->admin);
        $r = $this->putJson("/api/orders/{$o->id}/courier-cost", ['amount' => 0, 'currency' => 'USD', 'reason' => 'Fue un solo cobro'])->assertOk();
        expect(costoCuenta($o))->toBe([0.0, 'corrected', 0.0])->and($r->json('message'))->toBe('Guardado. Este pedido no suma nada de envío.')
            // el historial no dice que antes contaba el promedio: no se sabía
            ->and(array_column($r->json('data.courier.history'), 'before_usd'))->toEqual([5, null])
            ->and(DB::table('order_activity_logs')->where('order_id', $o->id)->where('action', 'courier_cost_corrected')->orderBy('id')->value('description'))->toContain('(antes, no se sabía)');
    });

    it('dos guías, corregido con la suma: resta la suma, una vez', function () {
        CostosBase::openAi(CostosBase::lectura(), CostosBase::lectura(['numero_guia' => 'MRW-777', 'monto' => 7, 'monto_tal_cual' => '$ 7,00']));
        $o = costoNoEntregado('Rechazado', null);
        CostosBase::subir($this, $o)->assertOk();
        CostosBase::subir($this, $o)->assertOk();
        costoCorregir($o, 13.5);
        expect(costoCuenta($o))->toBe([13.5, 'corrected', 13.5]);
    });

    it('si no se sabe cuánto cobraron no resta nada, y nunca cuenta el promedio', function (?array $lectura, bool $foto) {
        $o = costoNoEntregado('Rechazado', $lectura);
        expect(costoCuenta($o))->toBe([0.0, null, 0.0]);
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/orders/{$o->id}/costs")->assertJsonPath('data.courier.adds', false)->assertJsonPath('data.courier.has_guide', $foto)
            ->assertJsonPath('data.profit.courier', 0)->assertJsonPath('data.profit.courier_source', null);
    })->with(['sin foto' => [null, false], 'por revisar' => [['empresa' => 'Zoom'], true]]);

    it('mientras está en camino no suma; al rechazarse sí, y si se entrega sigue igual', function () {
        $o = costoNoEntregado('En ruta', []);
        expect(costoCuenta($o))->toBe([0.0, null, 0.0]);
        DB::table('orders')->where('id', $o->id)->update(['status_id' => PedidosBase::estado('Rechazado')]);
        expect(costoCuenta($o))->toBe([6.5, 'guide', 6.5]);
        DB::table('orders')->where('id', $o->id)->update(['status_id' => PedidosBase::estado('Entregado'), 'delivered_at' => now()]);
        expect(costoCuenta($o))->toBe([6.5, 'guide', 6.5]);
    });

    it('si ya no es una encomienda, lo leído no resta', function () {
        $o = costoNoEntregado('Rechazado', []);
        DB::table('orders')->where('id', $o->id)->update(['courier_shipment' => false]);
        expect(costoCuenta($o))->toBe([0.0, null, 0.0]);
    });
});

describe('nunca frena la subida ni la entrega', function () {
    it('se lee en la cola, no al subirla', function () {
        Queue::fake();
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o)->assertOk();

        Queue::assertPushed(ReadCourierGuide::class, fn ($j) => $j->orderId === $o->id);
        expect(costoFila($o)->status)->toBe('pending')->and(costoCuenta($o))->toBe([5.0, 'estimated', 5.0]);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'openai'));
    });

    it('sin clave no se llama a nadie y cuenta el promedio', function () {
        config(['services.openai.key' => null]);
        Queue::fake();
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o)->assertOk();

        Queue::assertNotPushed(ReadCourierGuide::class);
        expect(costoFila($o)->status)->toBe('off')->and(costoCuenta($o))->toBe([5.0, 'estimated', 5.0]);
    });

    it('con la IA caída, la foto queda guardada y cuenta el promedio', function () {
        CostosBase::openAi(500, 500, 500);
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o)->assertOk();
        expect($o->fresh()->courier_guide_photo)->not->toBeNull()->and(costoFila($o)->status)->toBe('error')
            ->and(costoCuenta($o))->toBe([5.0, 'estimated', 5.0]);
    });

    it('sin la tabla todavía (el código llegó antes que la migración), todo sigue como hoy', function () {
        Illuminate\Support\Facades\Schema::drop('order_courier_costs');
        app()->forgetInstance('schema-check:order_courier_costs');
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o)->assertOk();

        expect((float) CostosBase::numeros($o)->delivery_cost)->toBe(5.0);
    });
});

describe('otra foto', function () {
    it('se vuelve a leer, y una lectura vieja que llega tarde no la pisa', function () {
        CostosBase::openAi(CostosBase::lectura(), CostosBase::lectura(['monto' => 7, 'monto_tal_cual' => '$7,00']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        $vieja = $o->fresh()->courier_guide_photo;
        CostosBase::subir($this, $o->fresh());
        app(CourierCosts::class)->record($o->id, $vieja, App\Services\Finance\CourierGuideReader::parse(CostosBase::lectura(['monto' => 3, 'monto_tal_cual' => '$3,00'])));

        expect(costoCuenta($o))->toBe([7.0, 'guide', 7.0]);
    });

    it('nunca pisa lo que corrigió una persona, y avisa que la cambiaron', function () {
        CostosBase::openAi(CostosBase::lectura(), CostosBase::lectura(['monto' => 7, 'monto_tal_cual' => '$7,00']));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        Sanctum::actingAs($this->gerente);
        $this->putJson("/api/orders/{$o->id}/courier-cost", ['amount' => 4.2, 'currency' => 'USD', 'reason' => 'La oficina hizo un descuento'])->assertOk();
        Sanctum::actingAs($this->agencia);
        CostosBase::subir($this, $o->fresh())->assertOk();

        expect(costoCuenta($o))->toBe([4.2, 'corrected', 4.2]);
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/orders/{$o->id}/costs")->assertOk()->assertJsonPath('data.courier.photo_changed', true)
            ->assertJsonPath('data.courier.label', 'Corregido por el Gerente');
    });
});

describe('la corrección', function () {
    it('del Admin o el Gerente, con motivo; queda en el historial con el antes y el después', function () {
        CostosBase::openAi(CostosBase::lectura(['confianza_campos' => ['monto' => 'baja']]));
        $o = CostosBase::encomienda();
        CostosBase::subir($this, $o);
        Sanctum::actingAs($this->admin);
        $url = "/api/orders/{$o->id}/courier-cost";
        $this->putJson($url, ['amount' => 6, 'currency' => 'USD'])->assertStatus(422);
        $this->putJson($url, ['amount' => -1, 'currency' => 'USD', 'reason' => 'motivo'])->assertStatus(422);
        $this->putJson($url, ['amount' => 6, 'currency' => 'EUR', 'reason' => 'motivo'])->assertStatus(422);
        $this->putJson($url, ['amount' => 1300, 'currency' => 'USD', 'reason' => 'eran bolívares'])->assertStatus(422);
        expect(costoCuenta($o)[1])->toBe('review');

        $this->putJson($url, ['amount' => 1300, 'currency' => 'VES', 'reason' => 'Es lo que dice la guía'])->assertOk()
            ->assertJsonPath('data.courier.usd', 6.5)->assertJsonPath('data.courier.label', 'Corregido por el Admin');
        Carbon::setTestNow('2026-12-22 15:05:00');
        $this->putJson($url, ['amount' => 6, 'currency' => 'USD', 'reason' => 'Me equivoqué'])->assertOk()
            ->assertJsonPath('data.courier.history.0.before_usd', 6.5)->assertJsonPath('data.courier.history.0.after_usd', 6)
            ->assertJsonPath('data.courier.history.1.before_usd', 5)->assertJsonPath('data.courier.history.1.reason', 'Es lo que dice la guía');

        expect(costoCuenta($o))->toBe([6.0, 'corrected', 6.0])
            ->and(DB::table('financial_audit_logs')->where('action', 'courier_cost_corrected')->count())->toBe(2)
            ->and(DB::table('order_activity_logs')->where('action', 'courier_cost_corrected')->value('description'))->toContain('$6,50')->toContain('$5,00');
    });

    it('solo en una encomienda', function () {
        $o = PedidosBase::pedidoEn('Entregado');
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/orders/{$o->id}/courier-cost", ['amount' => 6, 'currency' => 'USD', 'reason' => 'motivo'])->assertStatus(422);
        $this->getJson("/api/orders/{$o->id}/costs")->assertOk()->assertJsonPath('data.courier', null);
    });
});

describe('el promedio', function () {
    it('cada empresa puede tener el suyo; vacío, el de las dos, como hoy', function () {
        CostosBase::promedio(5, null, 8);
        [$mrw, $zoom, $sin] = [CostosBase::encomienda('MRW'), CostosBase::encomienda('Zoom'), CostosBase::encomienda('MRW', ['courier_company' => null])];

        expect(costoCuenta($mrw)[0])->toBe(5.0)->and(costoCuenta($zoom)[0])->toBe(8.0)->and(costoCuenta($sin)[0])->toBe(5.0);
    });

    it('cambiarlo no cambia lo ya entregado, solo lo que se entregue desde ahora', function () {
        $antes = CostosBase::encomienda();
        expect(costoCuenta($antes)[0])->toBe(5.0);
        CostosBase::promedio(9);
        $despues = CostosBase::encomienda();

        expect(costoCuenta($antes))->toBe([5.0, 'estimated', 5.0])->and(costoCuenta($despues))->toBe([9.0, 'estimated', 9.0]);
        // si le corrigen la empresa, vale el promedio que tenía la nueva el día en que se entregó
        CostosBase::promedio(9, null, 12);
        DB::table('orders')->where('id', $antes->id)->update(['courier_company' => 'Zoom']);
        expect(costoCuenta($antes)[0])->toBe(5.0);
    });

    it('un panel viejo que no manda los de cada empresa no los borra', function () {
        CostosBase::promedio(5, 6, 7);
        StorefrontCatalog::saveSettings(['courier_fee_usd' => 4]);

        expect(StorefrontCatalog::settings()['courier_fee_by_company'])->toBe(['MRW' => 6.0, 'Zoom' => 7.0]);
    });

    it('sin ningún promedio puesto dice que falta, y no que costó $0', function () {
        CostosBase::promedio(null);
        $o = CostosBase::encomienda();
        CostosBase::numeros($o);
        Sanctum::actingAs($this->gerente);
        $this->getJson("/api/orders/{$o->id}/costs")->assertOk()->assertJsonPath('data.courier.missing', true);
        CostosBase::promedio(5);
        expect(costoCuenta($o))->toBe([5.0, 'estimated', 5.0]);
    });
});

describe('quién lo ve', function () {
    it('la ganancia, solo el Admin; el costo del envío, también el Gerente; los demás, nada', function () {
        CostosBase::openAi(CostosBase::lectura());
        $o = CostosBase::encomienda('MRW', ['agent_id' => 7]);
        $subida = CostosBase::subir($this, $o)->getContent();
        CostosBase::numeros();
        expect($subida)->not->toContain('6.5')->not->toContain('courier_cost');

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/orders/{$o->id}/costs")->assertOk()->assertJsonPath('data.courier.usd', 6.5)->assertJsonPath('data.profit.courier', 6.5);
        Sanctum::actingAs($this->gerente);
        $this->getJson("/api/orders/{$o->id}/costs")->assertOk()->assertJsonPath('data.courier.usd', 6.5)->assertJsonMissingPath('data.profit');
        foreach (['Agencia' => $this->agencia, 'Vendedor' => $this->vendedor, 'Repartidor' => null, 'Master' => null, 'Operador logístico' => null] as $rol => $user) {
            Sanctum::actingAs($user ?? PedidosBase::rol($rol));
            $this->getJson("/api/orders/{$o->id}/costs")->assertForbidden();
            $this->putJson("/api/orders/{$o->id}/courier-cost", ['amount' => 1, 'currency' => 'USD', 'reason' => 'motivo'])->assertForbidden();
        }
        // ni el pedido entero (lo que reciben las pantallas y n8n) lo trae
        expect(json_encode($o->fresh()->toArray()))->not->toContain('courier_cost')->not->toContain('amount_usd');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'n8n.prueba') && str_contains($r->body(), 'courier_cost'));
    });
});

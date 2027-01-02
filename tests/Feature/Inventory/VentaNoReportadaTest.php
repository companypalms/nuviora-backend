<?php

use App\Models\AgencyCharge;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Models\OrderFinancial;
use App\Models\Setting;
use App\Services\Clients\ClientTemplates;
use App\Services\Delivery\Closures\ClosureList;
use App\Services\Finance\OrderEconomics;
use App\Services\Inventory\AgencyCharges;
use App\Services\Inventory\AgencyHolds;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\CustodyCases;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// CLIENTE · S5 «La venta no reportada se cobra» (estudio de la seguridad del inventario, pregunta 12 con las recomendadas;
// el dueño aprobó todo el 15/12/2026): cobrar el precio de venta, las carreras se anulan solas (o se suman al cobro si la
// semana ya se aprobó), lo retenido en el cierre con «Soltar», y la venta cobrada cuenta como venta. Nada se cobra solo: decide
// el dueño, con dos señales. En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes
    ClienteBase::esquema();
    if (!Schema::hasTable('order_delivery_routes')) { // el estimado de las semanas sin aprobar mira la distancia
        Schema::create('order_delivery_routes', fn ($t) => [$t->id(), $t->string('calculation_status')->nullable(), $t->decimal('expected_cost', 10, 2)->nullable()]);
    }
    PedidosBase::fingir(true);
    ClienteBase::meta();
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->agencia = PedidosBase::rol('Agencia', 'PYP', 4);
    PedidosBase::rol('Vendedor', 'Gigi', 7);
    Setting::set(ClientTemplates::SWITCH_QUESTION, '2026-12-15 08:00:00');
    Setting::set(PuntoCero::SETTING, '');
    Setting::set(CustodyCases::SETTING_SWITCH, '2026-12-01 08:00:00');
    DB::table('warehouses')->insert(['id' => 2, 'user_id' => 4, 'name' => 'Bodega PYP']);
    Sanctum::actingAs($this->admin);
});

afterEach(fn () => Carbon::setTestNow());

/** El cliente del pedido tocó «Sí, me lo entregaron» (S4): una posible venta no reportada por decidir. */
function vnrAlarma(int $id = 701, array $check = [], string $leftAt = '2026-12-15 07:00:00'): DeliveryCheck
{
    ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);

    return DeliveryCheck::create($check + ['order_id' => $id, 'agency_id' => 4, 'agent_id' => 7, 'rider_name' => 'Pedro', 'trigger' => 'Cancelado',
        'left_at' => $leftAt, 'triggered_at' => '2026-12-15 08:00:00', 'due_at' => '2026-12-15 09:00:00', 'phone' => '+584121234567',
        'status' => 'sent', 'sent_at' => '2026-12-15 09:00:00', 'wa_id' => "wamid.Q{$id}", 'answer' => 'yes', 'answered_at' => '2026-12-15 09:30:00',
        'alarm_at' => '2026-12-15 09:30:00']);
}

function vnrDecide($test, DeliveryCheck $check, string $decision, array $extra = [])
{
    return $test->postJson("/api/delivery-checks/{$check->id}/decide", ['decision' => $decision] + $extra);
}

function vnrCierre(string $start, string $status, float $total = 100): AgencyWeeklyClosure
{
    return AgencyWeeklyClosure::forceCreate(['agency_id' => 4, 'period_start' => $start, 'period_end' => Carbon::parse($start)->addDays(6)->toDateString(),
        'status' => $status, 'final_approved_total' => $total]);
}

describe('«Cobrar la venta a la agencia»', function () {
    it('deshacer es todo o nada: si el cierre cambia en ese instante, se puede tocar otra vez', function () {
        $check = vnrAlarma(701, ['leader_finding' => 'capture', 'leader_done_at' => now()]);
        DB::table('agency_trips')->insert(['id' => 90, 'order_id' => 701, 'agency_id' => 4, 'price_usd' => 3, 'trip_date' => '2026-12-15', 'started_at' => '2026-12-15 07:00:00']);
        vnrDecide($this, $check, 'charge')->assertOk();
        $charge = AgencyCharge::where('kind', 'charge')->sole();
        expect($check->fresh()->voided_trips)->toBe([90]);
        $choca = true;
        App\Models\AgencyTrip::updating(function () use (&$choca) {
            if ($choca) {
                throw new DomainException('El cierre de esa semana cambió mientras tanto: intenta otra vez.');
            }
        });
        $this->postJson("/api/custody/charges/{$charge->id}/cancel")->assertStatus(422)->assertJsonPath('message', 'El cierre de esa semana cambió mientras tanto: intenta otra vez.');
        expect($charge->fresh()->status)->toBe('pending')->and($check->fresh()->decision)->toBe('charge')->and(DB::table('agency_trips')->where('id', 90)->value('voided_at'))->not->toBeNull();
        $choca = false;
        $this->postJson("/api/custody/charges/{$charge->id}/cancel")->assertOk();
        expect($charge->fresh()->status)->toBe('cancelled')->and($check->fresh()->decision)->toBeNull()->and(DB::table('agency_trips')->where('id', 90)->value('voided_at'))->toBeNull();
        $this->postJson("/api/custody/charges/{$charge->id}/cancel")->assertStatus(422);
    });

    it('necesita dos señales: solo el botón no alcanza; con lo que encontró la líder, sí', function () {
        $check = vnrAlarma();

        vnrDecide($this, $check, 'charge')->assertStatus(422)->assertJsonFragment(['status' => false]);
        expect(AgencyCharge::count())->toBe(0);

        $check->update(['leader_finding' => 'capture', 'leader_done_at' => now()]);
        vnrDecide($this, $check, 'charge')->assertOk();

        $charge = AgencyCharge::where('kind', 'charge')->sole();
        expect((float) $charge->amount_usd)->toBe(20.0) // el precio de venta del pedido (sin el envío)
            ->and((int) $charge->delivery_check_id)->toBe($check->id)
            ->and($charge->description)->toBe('Venta no reportada: pedido #701 del 15/12 · Se comprobó la entrega')
            ->and($check->fresh()->decision)->toBe('charge')
            ->and(DB::table('orders')->where('id', 701)->value('unreported_sale_at'))->not->toBeNull();
    });

    it('con una nota del dueño (el porqué) también se cobra, y el dueño puede cambiar el monto', function () {
        $check = vnrAlarma();

        vnrDecide($this, $check, 'charge', ['note' => 'corto'])->assertStatus(422);
        vnrDecide($this, $check, 'charge', ['note' => 'Llamé al cliente: le pagó al motorizado', 'amount' => 35])->assertOk();

        expect((float) AgencyCharge::where('kind', 'charge')->sole()->amount_usd)->toBe(35.0);
    });

    it('las carreras de esa salida se anulan solas; la de una semana ya aprobada se suma al cobro; deshacerlo las devuelve', function () {
        $check = vnrAlarma(leftAt: '2026-12-11 09:00:00');
        $check->update(['leader_finding' => 'named']);
        vnrCierre('2026-12-08', AgencyWeeklyClosure::READY); // la semana del 08 al 14 ya se aprobó
        foreach ([['2026-12-11', '2026-12-11 09:05:00'], ['2026-12-15', '2026-12-15 07:05:00']] as $i => [$date, $start]) {
            $earning = DB::table('earnings')->insertGetId(['order_id' => 701, 'user_id' => 4, 'role_type' => 'agencia', 'amount_usd' => 3, 'earning_date' => $date]);
            DB::table('agency_trips')->insert(['id' => 90 + $i, 'order_id' => 701, 'agency_id' => 4, 'price_usd' => 3, 'trip_date' => $date, 'started_at' => $start,
                'earning_id' => $earning]);
        }

        vnrDecide($this, $check, 'charge')->assertOk();

        $charge = AgencyCharge::where('kind', 'charge')->sole();
        expect((float) $charge->amount_usd)->toBe(23.0) // 20 de la venta + 3 de la carrera de la semana aprobada
            ->and(DB::table('agency_trips')->where('id', 90)->value('voided_at'))->toBeNull()
            ->and(DB::table('agency_trips')->where('id', 91)->value('voided_at'))->not->toBeNull()
            ->and(DB::table('earnings')->where('order_id', 701)->count())->toBe(1);

        app(AgencyCharges::class)->cancel($charge, 1, 'me equivoqué');

        expect($check->fresh()->decision)->toBeNull()
            ->and(DB::table('orders')->where('id', 701)->value('unreported_sale_at'))->toBeNull()
            ->and(DB::table('agency_trips')->where('id', 91)->value('voided_at'))->toBeNull()
            ->and(DB::table('earnings')->where('order_id', 701)->count())->toBe(2);
    });

    it('si la pieza tampoco volvió, su caso «Por devolver» se cierra con el mismo cobro (un solo descuento)', function () {
        $check = vnrAlarma();
        DB::table('inventories')->insert(['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 5, 'defective_stock' => 1]);
        $case = CustodyCase::forceCreate(['kind' => 'return', 'order_id' => 701, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1,
            'status' => 'late', 'why' => 'Cancelado', 'left_at' => '2026-12-15 07:00:00', 'due_at' => '2026-12-14 19:00:00', 'late_at' => '2026-12-14 20:00:00',
            'created_at' => '2026-12-15 08:00:00']);

        expect(app(\App\Services\Clients\UnreportedSales::class)->signals($check))->toHaveCount(2); // la pieza que no volvió es la segunda señal
        vnrDecide($this, $check, 'charge')->assertOk();

        expect($case->fresh()->status)->toBe('charged')
            ->and(AgencyCharge::where('kind', 'charge')->count())->toBe(1);
    });

    it('la venta cobrada cuenta como entregada en las métricas (sin mover el stock)', function () {
        $st = ['delivered' => 14, 'cancelled' => 17, 'rejected' => 18];

        expect(OrderEconomics::outcome(17, $st))->toBe(OrderFinancial::NOT_DELIVERED)
            ->and(OrderEconomics::outcome(17, $st, '2026-12-15 10:00:00'))->toBe(OrderFinancial::DELIVERED)
            ->and(OrderEconomics::outcome(14, $st))->toBe(OrderFinancial::DELIVERED);
    });
});

describe('los otros botones', function () {
    it('«Marcar entregado» solo con un pago a la empresa; «Falsa alarma» cierra sin cobrar; «Esperar» vuelve en 2 días', function () {
        $sinPago = vnrAlarma(701);
        vnrDecide($this, $sinPago, 'delivered')->assertStatus(422);
        DB::table('receipt_checks')->insert(['order_id' => 701, 'status' => 'fail']);
        vnrDecide($this, $sinPago, 'delivered')->assertOk();

        $falsa = vnrAlarma(702);
        vnrDecide($this, $falsa, 'false_alarm')->assertOk();

        $espera = vnrAlarma(703);
        vnrDecide($this, $espera, 'wait')->assertOk();

        $owner = $this->getJson('/api/delivery-checks/owner')->assertOk();
        expect(AgencyCharge::where('kind', 'charge')->count())->toBe(0)
            ->and($owner->json('data.items'))->toHaveCount(0)
            ->and($owner->json('data.waiting'))->toHaveCount(1);

        Carbon::setTestNow(now()->addDays(2)->addMinute());
        expect($this->getJson('/api/delivery-checks/owner')->json('data.items.0.order'))->toBe('#703');
    });

    it('la agencia y la vendedora no deciden', function () {
        $check = vnrAlarma();
        Sanctum::actingAs($this->agencia);
        vnrDecide($this, $check, 'false_alarm')->assertForbidden();
    });
});

describe('lo retenido en el cierre', function () {
    it('lo que está en duda queda retenido en el cierre listo (se paga el resto) y «Soltar» lo paga', function () {
        vnrAlarma();
        $closure = vnrCierre('2026-12-08', AgencyWeeklyClosure::READY);

        app(AgencyHolds::class)->syncAgency(4, true);

        $row = app(ClosureList::class)->present($closure->fresh(), \App\Models\AgencyClosureSetting::make(['agency_id' => 4]));
        $hold = AgencyCharge::where('kind', 'hold')->sole();
        expect($row['to_pay'])->toBe(80.0)
            ->and(collect($row['charges'])->firstWhere('kind', 'hold')['releasable'])->toBeTrue()
            ->and($hold->description)->toBe(AgencyHolds::DESCRIPTION); // la agencia no ve el pedido ni de dónde salió la duda

        $this->postJson("/api/agency-holds/{$hold->id}/release")->assertOk();
        app(AgencyHolds::class)->syncAgency(4, true);

        $row = app(ClosureList::class)->present($closure->fresh(), \App\Models\AgencyClosureSetting::make(['agency_id' => 4]));
        expect($row['to_pay'])->toBe(100.0)->and(AgencyCharge::where('kind', 'hold')->whereIn('status', ['pending', 'applied'])->count())->toBe(0);
    });

    it('si el cierre se pagó con eso retenido y después es falsa alarma, se le devuelve en el próximo cierre', function () {
        $check = vnrAlarma();
        $paid = vnrCierre('2026-12-08', AgencyWeeklyClosure::READY);
        app(AgencyHolds::class)->syncAgency(4, true);
        app(AgencyCharges::class)->applyOnPay($paid);
        $paid->update(['status' => AgencyWeeklyClosure::PAID]);

        vnrDecide($this, $check, 'false_alarm')->assertOk();
        $next = vnrCierre('2026-12-15', AgencyWeeklyClosure::READY, 50);
        app(AgencyHolds::class)->syncAgency(4, true);

        $release = AgencyCharge::where('kind', 'release')->sole();
        expect((float) $release->amount_usd)->toBe(-20.0)
            ->and((int) $release->closure_id)->toBe($next->id)
            ->and(app(ClosureList::class)->present($next->fresh(), \App\Models\AgencyClosureSetting::make(['agency_id' => 4]))['to_pay'])->toBe(70.0);
    });

    it('si se cobra lo que ya se retuvo en un cierre pagado, no se cobra dos veces', function () {
        $check = vnrAlarma();
        $check->update(['leader_finding' => 'called']);
        $paid = vnrCierre('2026-12-08', AgencyWeeklyClosure::READY);
        app(AgencyHolds::class)->syncAgency(4, true);
        app(AgencyCharges::class)->applyOnPay($paid);
        $paid->update(['status' => AgencyWeeklyClosure::PAID]);

        vnrDecide($this, $check, 'charge')->assertOk();
        $next = vnrCierre('2026-12-15', AgencyWeeklyClosure::READY, 50);
        app(AgencyHolds::class)->syncAgency(4, true);

        // ya se le retuvieron 20: el cobro (20) y la devolución de lo retenido (−20) se cancelan entre sí en el cierre siguiente
        expect(app(ClosureList::class)->present($next->fresh(), \App\Models\AgencyClosureSetting::make(['agency_id' => 4]))['to_pay'])->toBe(50.0);
    });

    it('el pedido que ya está retenido por la venta no reportada no se retiene otra vez por su pieza', function () {
        vnrAlarma();
        CustodyCase::forceCreate(['kind' => 'return', 'order_id' => 701, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1,
            'status' => 'late', 'why' => 'Cancelado', 'left_at' => '2026-12-12 10:00:00', 'due_at' => '2026-12-12 19:00:00', 'late_at' => '2026-12-13 20:00:00']);
        vnrCierre('2026-12-08', AgencyWeeklyClosure::READY);

        app(AgencyHolds::class)->syncAgency(4, true);

        expect(AgencyCharge::where('kind', 'hold')->pluck('hold_key')->all())->toBe(['check:' . DeliveryCheck::sole()->id]);
    });

    it('también se retiene la pieza vencida que el dueño todavía no decide', function () {
        ClienteBase::pedido(720, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);
        CustodyCase::forceCreate(['kind' => 'return', 'order_id' => 720, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1,
            'status' => 'late', 'why' => 'Cancelado', 'left_at' => '2026-12-12 10:00:00', 'due_at' => '2026-12-12 19:00:00', 'late_at' => '2026-12-13 20:00:00']);
        vnrCierre('2026-12-08', AgencyWeeklyClosure::READY);

        app(AgencyHolds::class)->syncAgency(4, true);

        expect(AgencyCharge::where('kind', 'hold')->sole()->hold_key)->toStartWith('case:');
    });
});

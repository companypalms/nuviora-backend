<?php

use App\Models\AccountPayable;
use App\Models\AgencyCharge;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Models\Setting;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\UnreportedSales;
use App\Services\Finance\AgencyCash;
use App\Services\Inventory\AgencyCharges;
use App\Services\Inventory\AgencyHolds;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\PuntoCero;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// CLIENTE · S5, lo que encontraron las tres revisiones (15/12/2026): la agencia veía en vivo lo retenido de una alarma, el monto
// de la ventana no era el que se cobraba, deshacer dejaba la pieza sin pagar, una pieza en plazo contaba como señal, el doble
// clic, lo retenido de más, el cierre ya compensado con efectivo y lo retenido que arrancaba sin poder verlo antes. En la base en
// memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes
    ClienteBase::esquema();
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

function rvAlarma(int $id = 701, array $check = []): DeliveryCheck
{
    ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);

    return DeliveryCheck::create($check + ['order_id' => $id, 'agency_id' => 4, 'agent_id' => 7, 'rider_name' => 'Pedro', 'trigger' => 'Cancelado',
        'left_at' => '2026-12-15 07:00:00', 'triggered_at' => '2026-12-15 08:00:00', 'due_at' => '2026-12-15 09:00:00', 'phone' => '+584121234567',
        'status' => 'sent', 'sent_at' => '2026-12-15 09:00:00', 'wa_id' => "wamid.Q{$id}", 'answer' => 'yes', 'answered_at' => '2026-12-15 09:30:00',
        'alarm_at' => '2026-12-15 09:30:00']);
}

function rvCierre(string $start, string $status, float $total = 100): AgencyWeeklyClosure
{
    return AgencyWeeklyClosure::forceCreate(['agency_id' => 4, 'period_start' => $start, 'period_end' => Carbon::parse($start)->addDays(6)->toDateString(),
        'status' => $status, 'final_approved_total' => $total]);
}

function rvPieza(int $orderId, string $status, array $extra = []): CustodyCase
{
    return CustodyCase::forceCreate($extra + ['kind' => 'return', 'order_id' => $orderId, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1,
        'status' => $status, 'why' => 'Cancelado', 'left_at' => '2026-12-15 07:00:00', 'due_at' => '2026-12-15 19:00:00',
        'late_at' => $status === 'late' ? '2026-12-14 20:00:00' : null, 'created_at' => '2026-12-15 08:00:00']);
}

describe('lo que ve la agencia de lo retenido', function () {
    it('el «Sí» del cliente no crea nada en vivo: lo retenido se calcula una vez al día (y el comando de cada minuto no lo toca)', function () {
        rvCierre('2026-12-08', AgencyWeeklyClosure::READY);
        ClienteBase::pedido(701, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);
        $check = DeliveryCheck::create(['order_id' => 701, 'agency_id' => 4, 'agent_id' => 7, 'trigger' => 'Cancelado', 'left_at' => '2026-12-15 07:00:00',
            'triggered_at' => '2026-12-15 08:00:00', 'phone' => '+584121234567', 'status' => 'sent', 'sent_at' => '2026-12-15 09:00:00', 'wa_id' => 'wamid.Q1']);
        $this->postJson('/api/whatsapp/webhook', ClienteBase::webhook('wamid.C1', ClienteBase::boton('wamid.Q1', 'Sí, me lo entregaron', "ENTREGA|{$check->id}|SI")))->assertOk();
        expect($check->fresh()->alarm_at)->not->toBeNull();

        Artisan::call('clientes:mensajes');
        expect(AgencyCharge::where('kind', 'hold')->count())->toBe(0);

        Artisan::call('clientes:mensajes', ['--retener' => true]);
        expect(AgencyCharge::where('kind', 'hold')->count())->toBe(1);

        $daily = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'clientes:mensajes --retener'));
        expect($daily)->toHaveCount(1);
    });

    it('la agencia lo ve en una sola línea por cierre, sin fecha, sin pedido y solo cuando ya está en su cierre listo', function () {
        rvAlarma(701);
        ClienteBase::pedido(720, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);
        rvPieza(720, 'late');
        app(AgencyHolds::class)->syncAll();

        Sanctum::actingAs($this->agencia);
        expect($this->getJson('/api/custody/charges')->assertOk()->json('data'))->toHaveCount(0); // sin cierre listo: nada

        $closure = rvCierre('2026-12-08', AgencyWeeklyClosure::READY);
        app(AgencyCash::class)->syncClosure($closure);

        $rows = $this->getJson('/api/custody/charges')->assertOk()->json('data');
        expect($rows)->toHaveCount(1)
            ->and($rows[0]['kind'])->toBe('hold')
            ->and((float) $rows[0]['amount'])->toBe(40.0) // la venta (20) y la pieza vencida (20), juntas
            ->and($rows[0]['case_id'])->toBeNull()
            ->and($rows[0]['created'])->toBe('Semana del 08/12 al 14/12')
            ->and($rows[0]['description'])->toBe(AgencyHolds::DESCRIPTION);

        // el dueño sí ve cada una, con «Soltar»
        Sanctum::actingAs($this->admin);
        expect($this->getJson('/api/custody/charges?agency_id=4')->json('data'))->toHaveCount(2);
    });

    it('lo retenido por una venta descuenta lo que ya se cobró por su pieza', function () {
        $check = rvAlarma(701);
        $case = rvPieza(701, 'charged');
        AgencyCharge::create(['agency_id' => 4, 'custody_case_id' => $case->id, 'kind' => 'charge', 'quantity' => 1, 'amount_usd' => 15, 'description' => 'pieza', 'status' => 'pending']);

        expect(app(AgencyHolds::class)->desired(4)["check:{$check->id}"]['amount'])->toBe(5.0);
    });
});

describe('el cobro', function () {
    it('la ventana recibe el monto que de verdad se cobra, con su desglose', function () {
        $check = rvAlarma(701);
        $earning = DB::table('earnings')->insertGetId(['order_id' => 701, 'user_id' => 4, 'role_type' => 'agencia', 'amount_usd' => 3, 'earning_date' => '2026-12-11']);
        $check->update(['left_at' => '2026-12-11 09:00:00']);
        DB::table('agency_trips')->insert(['id' => 90, 'order_id' => 701, 'agency_id' => 4, 'price_usd' => 3, 'trip_date' => '2026-12-11', 'started_at' => '2026-12-11 09:05:00', 'earning_id' => $earning]);
        rvCierre('2026-12-08', AgencyWeeklyClosure::READY);
        $case = rvPieza(701, 'charged');
        AgencyCharge::create(['agency_id' => 4, 'custody_case_id' => $case->id, 'kind' => 'charge', 'quantity' => 1, 'amount_usd' => 5, 'description' => 'pieza', 'status' => 'pending']);

        $suggested = $this->getJson('/api/delivery-checks/owner')->assertOk()->json('data.items.0.suggested');

        expect($suggested)->toMatchArray(['sale' => 20, 'trips' => 3, 'already' => 5, 'total' => 18]);
    });

    it('una pieza que todavía está en su plazo no es segunda señal, y el cobro no la cierra (ni se cobra dos veces después)', function () {
        $check = rvAlarma(701);
        DB::table('inventories')->insert(['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 5, 'defective_stock' => 1]);
        $case = rvPieza(701, 'pending');

        expect(collect(app(UnreportedSales::class)->signals($check))->pluck('key')->all())->toBe(['button']);

        $check->update(['leader_finding' => 'called']);
        $this->postJson("/api/delivery-checks/{$check->id}/decide", ['decision' => 'charge'])->assertOk();
        expect($case->fresh()->status)->toBe('pending');

        // si después vence y el dueño decide descontarla, va con el mismo cobro de la venta
        $case->update(['status' => 'late', 'late_at' => '2026-12-15 20:00:00']);
        app(CustodyCases::class)->decide($case->fresh(), 'charge', 1);
        expect($case->fresh()->status)->toBe('charged')->and(AgencyCharge::where('kind', 'charge')->count())->toBe(1);
    });

    it('dos decisiones casi al mismo tiempo (doble clic, dos pestañas) cobran una sola vez', function () {
        $check = rvAlarma(701, ['leader_finding' => 'capture']);
        $a = DeliveryCheck::find($check->id);
        $b = DeliveryCheck::find($check->id); // la otra pestaña, con el pedido como estaba

        $first = app(UnreportedSales::class)->decide($a, 'charge', $this->admin);
        $second = app(UnreportedSales::class)->decide($b, 'charge', $this->admin);

        expect($first['ok'])->toBeTrue()->and($second['ok'])->toBeFalse()->and(AgencyCharge::where('kind', 'charge')->count())->toBe(1);
    });

    it('el cobro que también cerró la pieza que no volvió no se deshace (la pieza quedaría sin pagar)', function () {
        $check = rvAlarma(701);
        DB::table('inventories')->insert(['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 5, 'defective_stock' => 1]);
        $case = rvPieza(701, 'late');
        $this->postJson("/api/delivery-checks/{$check->id}/decide", ['decision' => 'charge'])->assertOk();
        $charge = AgencyCharge::where('kind', 'charge')->sole();

        expect(fn () => app(AgencyCharges::class)->cancel($charge, 1, 'me equivoqué'))->toThrow(ValidationException::class);
        expect($charge->fresh()->status)->toBe('pending')->and($check->fresh()->decision)->toBe('charge')->and($case->fresh()->status)->toBe('charged');
    });

    it('el historial del pedido no lleva el monto', function () {
        $check = rvAlarma(701, ['leader_finding' => 'capture']);
        $this->postJson("/api/delivery-checks/{$check->id}/decide", ['decision' => 'charge'])->assertOk();

        expect(DB::table('order_activity_logs')->where('order_id', 701)->where('action', 'unreported_sale')->value('description'))->not->toContain('$');
    });

    it('un cierre que ya se pagó en parte con el efectivo de la agencia no reserva más de lo que queda por pagar', function () {
        $closure = rvCierre('2026-12-08', AgencyWeeklyClosure::READY);
        app(AgencyCash::class)->syncClosure($closure);
        AccountPayable::where('source_id', $closure->id)->update(['paid_amount' => 90, 'paid_usd' => 90]); // 90 compensados con efectivo
        $charge = AgencyCharge::create(['agency_id' => 4, 'kind' => 'charge', 'quantity' => 1, 'amount_usd' => 20, 'description' => 'pieza', 'status' => 'pending']);

        app(AgencyCash::class)->syncClosure($closure->fresh());

        expect($charge->fresh()->closure_id)->toBeNull() // queda para el próximo cierre
            ->and((float) AccountPayable::where('source_id', $closure->id)->value('amount'))->toBe(100.0);
    });
});

it('la prueba de lo retenido (--dry-run --retener) dice cuánto se retendría por agencia, sin crear nada', function () {
    rvAlarma(701);
    rvCierre('2026-12-08', AgencyWeeklyClosure::READY);

    Artisan::call('clientes:mensajes', ['--dry-run' => true, '--retener' => true]);
    $output = Artisan::output();

    expect($output)->toContain('PYP')->and($output)->toContain('20,00')
        ->and(AgencyCharge::count())->toBe(0);
});

it('«Pagar a las agencias» (inventario-14): las piezas al precio de venta, lo pendiente de verdad y lo que no cabe en el cierre', function () {
    ClienteBase::pedido(720, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);
    rvPieza(720, 'late', ['unit_cost_usd' => 5]);
    $check = rvAlarma(701, ['leader_finding' => 'capture']);
    rvCierre('2026-12-08', AgencyWeeklyClosure::READY, 10);
    $this->postJson("/api/delivery-checks/{$check->id}/decide", ['decision' => 'charge'])->assertOk(); // 20: no cabe en un cierre de 10

    $row = app(CustodyCases::class)->unreturnedByAgency()['PYP'];

    expect($row['open'])->toBe(1)
        ->and($row['open_value'])->toBe(20.0) // al precio de venta, no al costo (5)
        ->and($row['charged_value'])->toBe(0.0) // revisión 2: la venta no reportada no es una pieza: va en su propio renglón
        ->and($row['sales'])->toBe(1)->and($row['sales_value'])->toBe(20.0)
        ->and($row['overflow'])->toBe(20.0);
});

it('«Pagar a las agencias» al unir con la S1: la pieza «Por confirmar» vencida también sale como «sin decidir», al precio de venta', function () {
    // CLIENTE (rebase sobre la .227): la S1 sumó la pieza «Por confirmar» que no volvió (no se descuenta: sigue apartada para su
    // pedido) y la S5 pasó todo al precio de venta. Las dos cosas quedan juntas
    ClienteBase::pedido(721, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades']);
    rvPieza(721, 'late', ['kind' => CustodyCases::HOLD, 'unit_cost_usd' => 5, 'why' => 'Novedades']);
    rvPieza(721, 'delivered', ['kind' => CustodyCases::HOLD, 'unit_cost_usd' => 5, 'why' => 'Novedades']); // ya entregada: no cuenta

    $row = app(CustodyCases::class)->unreturnedByAgency()['PYP'];

    expect($row['open'])->toBe(1)->and($row['open_value'])->toBe(20.0)->and($row['charged'])->toBe(0)->and($row['overflow'])->toBe(0.0);
});

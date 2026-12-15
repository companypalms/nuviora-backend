<?php

use App\Models\AgencyCharge;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Models\Setting;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Clients\UnreportedSales;
use App\Services\Inventory\AgencyHolds;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\PuntoCero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// Cierre de la .230 (P1S2 sobre la .229, la CLIENTE): la pieza que llegó dañada (S2) sigue abierta («missing», con damaged_at)
// hasta que decide el dueño, pero sí volvió. Lo de la CLIENTE la trataba como una pieza que no volvió: se retenía en el cierre
// de la agencia, era la «segunda señal» de una venta no reportada y el cobro de esa venta la cerraba con un descuento aparte (dos
// cobros por el mismo pedido). En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes
    ClienteBase::esquema();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2
    PedidosBase::fingir(true);
    ClienteBase::meta();
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    PedidosBase::rol('Agencia', 'PYP', 4);
    PedidosBase::rol('Vendedor', 'Gigi', 7);
    Setting::set(ClientTemplates::SWITCH_QUESTION, '2026-12-15 08:00:00');
    Setting::set(PuntoCero::SETTING, '');
    Setting::set(CustodyCases::SETTING_SWITCH, '2026-12-01 08:00:00');
    DB::table('warehouses')->insert(['id' => 2, 'user_id' => 4, 'name' => 'Bodega PYP']);
    // la pieza dañada está en revisión en la bodega de la agencia
    DB::table('inventories')->insert(['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 5, 'defective_stock' => 1]);
    Sanctum::actingAs($this->admin);
});

afterEach(fn () => Carbon::setTestNow());

function cpcAlarma(int $id = 701): DeliveryCheck
{
    ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);

    return DeliveryCheck::create(['order_id' => $id, 'agency_id' => 4, 'agent_id' => 7, 'rider_name' => 'Pedro', 'trigger' => 'Cancelado',
        'left_at' => '2026-12-14 07:00:00', 'triggered_at' => '2026-12-14 08:00:00', 'due_at' => '2026-12-14 09:00:00', 'phone' => '+584121234567',
        'status' => 'sent', 'sent_at' => '2026-12-14 09:00:00', 'wa_id' => "wamid.Q{$id}", 'answer' => 'yes', 'answered_at' => '2026-12-14 09:30:00',
        'alarm_at' => '2026-12-14 09:30:00']);
}

/** La pieza de ese pedido que la agencia confirmó dañada (después de vencer): la decide el dueño. */
function cpcDanada(int $orderId): CustodyCase
{
    return CustodyCase::forceCreate(['kind' => 'return', 'order_id' => $orderId, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1,
        'quantity_damaged' => 1, 'status' => 'missing', 'why' => 'Cancelado', 'left_at' => '2026-12-14 07:00:00', 'due_at' => '2026-12-14 19:00:00',
        'late_at' => '2026-12-14 20:00:00', 'damaged_at' => '2026-12-15 08:30:00', 'confirmed_at' => '2026-12-15 08:30:00', 'confirmed_by' => 4,
        'created_at' => '2026-12-14 08:00:00']);
}

it('la que llegó dañada sí volvió: no se retiene en el cierre de la agencia ni es la segunda señal de una venta no reportada', function () {
    ClienteBase::pedido(720, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);
    $sola = cpcDanada(720);
    $check = cpcAlarma(701);
    $conAlarma = cpcDanada(701);
    AgencyWeeklyClosure::forceCreate(['agency_id' => 4, 'period_start' => '2026-12-08', 'period_end' => '2026-12-14',
        'status' => AgencyWeeklyClosure::READY, 'final_approved_total' => 100]);

    expect(AgencyHolds::isOverdue($sola))->toBeFalse()
        ->and(collect(app(UnreportedSales::class)->signals($check))->pluck('key')->all())->toBe(['button'])
        ->and(app(DeliveryQuestion::class)->pieceBack($check))->toBeTrue(); // «La pieza volvió a la agencia»

    app(AgencyHolds::class)->syncAgency(4, true);

    // solo la venta en duda se retiene; la dañada (720) no
    expect(AgencyCharge::where('kind', 'hold')->pluck('hold_key')->all())->toBe(['check:' . $check->id])
        ->and($conAlarma->fresh()->status)->toBe('missing');
});

it('el cobro de la venta no reportada no cierra la dañada; si después el dueño la descuenta, va con ese mismo cobro', function () {
    $check = cpcAlarma(701);
    $case = cpcDanada(701);
    $check->update(['leader_finding' => 'capture', 'leader_done_at' => now()]);

    $this->postJson("/api/delivery-checks/{$check->id}/decide", ['decision' => 'charge'])->assertOk();
    expect($case->fresh()->status)->toBe('missing') // sigue esperando al dueño, con su foto
        ->and(AgencyCharge::where('kind', 'charge')->count())->toBe(1);

    $result = app(CustodyCases::class)->decide($case->fresh(), 'charge', 1);

    $sale = AgencyCharge::where('kind', 'charge')->sole();
    expect($result['ok'])->toBeTrue()
        ->and($case->fresh()->status)->toBe('charged')
        ->and((int) $sale->delivery_check_id)->toBe($check->id) // un solo descuento: el de la venta
        ->and(collect($case->fresh()->events)->firstWhere('kind', 'charged')['charge_id'])->toBe($sale->id)
        ->and(DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->value('defective_stock'))->toBe(0); // la dañada sale del stock
});

it('sin venta cobrada, «Descontar» de la dañada crea su propio descuento al precio de venta', function () {
    ClienteBase::pedido(720, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades', 'Cancelado']);
    $case = cpcDanada(720);

    expect(app(CustodyCases::class)->decide($case->fresh(), 'charge', 1)['ok'])->toBeTrue();

    $charge = AgencyCharge::where('kind', 'charge')->sole();
    expect((int) $charge->custody_case_id)->toBe($case->id)->and((float) $charge->amount_usd)->toBe(20.0)
        ->and($charge->description)->toContain('llegó dañada');
});

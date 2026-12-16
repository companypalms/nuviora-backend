<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// panel-y-reportes-4 (dueño, 14/12/2026): «Resumen del día» ya no trae «Déficit de inventario» ni «Stock bajo» (contaban
// distinto de la regla 42 de inventario, la de «Alertas de inventario»). Queda solo «Alertas de inventario», que ven el Admin,
// el Gerente y el Master. GET /api/dashboard deja de calcular los dos bucles (una consulta por pedido y por producto ×
// almacén) y «Sin Stock» queda como un conteo simple. En una base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    Schema::create('order_location_reviews', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('status')->default('pending'), $t->timestamps()]);
    Carbon::setTestNow('2026-12-14 15:00:00');
});

it('el Admin, el Gerente y el Master: sin déficit ni stock bajo, y «Sin Stock» contado', function () {
    $agencia = PedidosBase::rol('Agencia', 'Agencia Centro');
    $pedido = PedidosBase::pedidoEn('Sin Stock', ['agency_id' => $agencia->id]);
    PedidosBase::linea($pedido, 50, 3);
    PedidosBase::pedidoEn('Sin Stock');
    PedidosBase::stock($agencia->id, 50, 4); // 0 < 4 < 15: antes salía en «Stock bajo»

    foreach (['Admin', 'Gerente', 'Master'] as $rol) {
        Sanctum::actingAs(PedidosBase::rol($rol));
        $stats = $this->getJson('/api/dashboard')->assertOk()->json('data.stats');

        expect($stats)->not->toHaveKey('inventory_deficit')
            ->and($stats)->not->toHaveKey('low_stock_alerts')
            ->and($stats['orders_sin_stock_count'])->toBe(2)
            ->and($stats['pending_reviews'])->toBe(['rejections' => 0, 'locations' => 0]);
    }
});

it('«Validaciones» sigue contando las solicitudes de rechazo pendientes', function () {
    $pedido = PedidosBase::pedidoEn('Por aprobar rechazo');
    DB::table('order_rejection_reviews')->insert(['order_id' => $pedido->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs(PedidosBase::rol('Admin'));

    expect($this->getJson('/api/dashboard')->assertOk()->json('data.stats.pending_reviews.rejections'))->toBe(1);
});

<?php

use App\Models\AttentionManualRun;
use App\Services\Attention\ConversationSample;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ManualSetup.php';

// El «Manual de atención» (proyecto 4, etapa A): qué conversaciones lee la IA. Hasta 20 entregadas y 10 canceladas de los
// últimos 60 días, con respuesta de una vendedora, como mucho 4 por vendedora y 8 por producto, sin repetir lo leído.
// Base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    mdaBase();
});

afterEach(fn () => Carbon::setTestNow());

$pick = fn () => app(ConversationSample::class)->pick(ConversationSample::alreadyRead());

it('elige hasta 20 entregadas y 10 canceladas, las más nuevas primero, con los topes por vendedora y producto', function () use ($pick) {
    // 28 entregadas y 14 canceladas, de 8 vendedoras y 4 productos; la 1 es la más nueva
    foreach (range(1, 42) as $i) {
        mdaConversacion(100 + $i, 10 + ($i % 8), 1 + ($i % 4), $i % 3 === 0 ? 'Cancelado' : 'Entregado', $i / 2);
    }
    $sample = $pick();
    $out = collect($sample);

    expect($out->where('outcome', 'delivered'))->toHaveCount(20)
        ->and($out->where('outcome', 'cancelled'))->toHaveCount(10)
        ->and($out->countBy('seller_id')->max())->toBeLessThanOrEqual(4)
        ->and($out->countBy('product_id')->max())->toBeLessThanOrEqual(8)
        ->and($out->pluck('client_id')->unique())->toHaveCount(30)
        ->and($out->first()['order_id'])->toBe(101);                                   // la más nueva primero
    $created = $out->map(fn ($c) => DB::table('orders')->where('id', $c['order_id'])->value('created_at'));
    expect($created->all())->toBe($created->sortDesc()->values()->all());
});

it('como mucho 4 de una vendedora y 8 de un producto', function () use ($pick) {
    foreach (range(1, 10) as $i) {
        mdaConversacion(200 + $i, 10, 1 + ($i % 4), 'Entregado', $i / 4);            // todas de Lucía
    }
    foreach (range(1, 12) as $i) {
        mdaConversacion(300 + $i, 11 + ($i % 7), 2, 'Entregado', 5 + $i / 4);        // todas de Solo Brillo
    }
    $out = collect($pick());

    expect($out->where('seller_id', 10))->toHaveCount(4)
        ->and($out->where('product_id', 2))->toHaveCount(8);
});

it('no repite lo que ya leyó una lectura de verdad; lo de un ejemplo o de una lectura que falló sí se vuelve a leer', function () use ($pick) {
    foreach (range(1, 4) as $i) {
        mdaConversacion(400 + $i, 10 + $i, 1, 'Entregado', $i);
    }
    AttentionManualRun::create(['status' => 'done', 'example' => false, 'client_ids' => [401]]);
    AttentionManualRun::create(['status' => 'reading', 'example' => false, 'client_ids' => [402]]);
    AttentionManualRun::create(['status' => 'example', 'example' => true, 'client_ids' => [403]]);
    AttentionManualRun::create(['status' => 'failed', 'example' => false, 'client_ids' => [404]]);

    expect(collect($pick())->pluck('client_id')->sort()->values()->all())->toBe([403, 404]);
});

it('de cada cliente, una sola conversación: la de su pedido más nuevo', function () use ($pick) {
    mdaConversacion(501, 10, 1, 'Entregado', 1);
    // otro pedido del mismo cliente, más viejo
    DB::table('orders')->insert(['id' => 502, 'name' => '#502', 'status_id' => 4, 'client_id' => 501, 'agent_id' => 11, 'created_at' => now()->subDays(9), 'updated_at' => now()->subDays(9)]);
    DB::table('whatsapp_messages')->insert([['client_id' => 501, 'order_id' => 502, 'body' => 'hola', 'is_from_client' => true, 'message_type' => 'incoming_message', 'created_at' => now()->subDays(9)],
        ['client_id' => 501, 'order_id' => 502, 'body' => 'hola!', 'is_from_client' => false, 'message_type' => 'outgoing_agent_message', 'created_at' => now()->subDays(9)]]);

    expect(collect($pick())->pluck('order_id')->all())->toBe([501]);
});

it('no toma lo que no sirve: sin respuesta de una vendedora, sin mensaje del cliente, viejo, de prueba o sin terminar', function () use ($pick) {
    mdaConversacion(601, 10, 1, 'Entregado', 1);                                                        // sirve
    mdaConversacion(602, 10, 1, 'Entregado', 1, [['c', '¿Cuánto cuesta?', 0], ['auto', null, 2, ['template_name' => 'confirmacion_pedido']]]); // solo lo automático
    mdaConversacion(603, 11, 1, 'Entregado', 1, [['v', 'Hola, ¿sigues interesada?', 5]]);                 // el cliente nunca escribió
    mdaConversacion(604, 11, 1, 'Entregado', 61);                                                       // más de 60 días
    mdaConversacion(605, 12, 1, 'Entregado', 1, null, ['first_name' => 'Prueba n8n A']);                 // cliente de prueba
    mdaConversacion(606, 12, 1, 'Entregado', 1, null, [], ['name' => '#P9001']);                         // pedido de prueba de la copia local
    mdaConversacion(607, 13, 1, 'Asignar a agencia', 1);                                                 // todavía no terminó
    mdaConversacion(608, 13, 1, 'Rechazado', 1);                                                         // no es «Entregado» ni «Cancelado»
    mdaConversacion(609, 14, 1, 'Cancelado', 1, [['c', 'hola', 0], ['v', 'hola', -120]]);                 // la vendedora escribió antes de la ventana
    mdaConversacion(610, 14, 1, 'Entregado', 1, [['c', 'hola', 0], ['v', 'hola', 600]]);                  // …o después de que terminó

    expect(collect($pick())->pluck('order_id')->all())->toBe([601]);
});

it('nunca antes del 14/04/2026, cuando el sistema empezó a separar lo que escribe una persona', function () use ($pick) {
    Carbon::setTestNow('2026-05-01 10:00:00'); // 60 días atrás caería en marzo
    mdaConversacion(701, 10, 1, 'Entregado', 10);   // 21/04: sirve
    mdaConversacion(702, 11, 1, 'Entregado', 20);   // 11/04: antes del 14/04

    expect(collect($pick())->pluck('order_id')->all())->toBe([701]);
});

it('sin conversaciones, nada', function () use ($pick) {
    expect($pick())->toBe([]);
});

it('la mayor parte sale de «a domicilio, paga al recibir»: las encomiendas y las que ya pagaron son como mucho 5, y cada una dice su caso', function () use ($pick) {
    // 12 encomiendas o ya pagadas, las más nuevas, y después 12 a domicilio por pagar (de 8 vendedoras y 4 productos)
    foreach (range(1, 12) as $i) {
        mdaConversacion(800 + $i, 10 + ($i % 8), 1 + ($i % 4), 'Entregado', $i / 10, null, [],
            $i % 2 ? ['courier_shipment' => true] : ['prepaid_at' => now()->subDays(2)]);
    }
    foreach (range(1, 12) as $i) {
        mdaConversacion(900 + $i, 10 + ($i % 8), 1 + ($i % 4), 'Entregado', 2 + $i / 10);
    }
    $out = collect($pick());

    expect($out->where('case', '!=', 'domicilio_al_recibir'))->toHaveCount(ConversationSample::OTHER_CASES)
        ->and($out->where('case', 'domicilio_al_recibir'))->toHaveCount(12)
        ->and($out->pluck('case')->unique()->sort()->values()->all())->toBe(['domicilio_al_recibir', 'domicilio_pagado', 'encomienda_por_pagar']);
});

<?php

use App\Http\Controllers\OwnerPanelController;
use App\Services\Metrics\Filters;
use App\Services\Metrics\OwnerPanel;
use App\Services\Metrics\Period;
use App\Services\Metrics\GoalSettings;
use App\Services\Metrics\Readers\OrderFactsReader;
use App\Services\Metrics\Readers\TeamReader;
use App\Services\Metrics\Readers\WhatsappReader;
use App\Services\Metrics\Rules\GoalRules;
use App\Services\Metrics\Rules\WhatsappRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;

// Panel del dueño › WhatsApp y el «Tiempo de respuesta en WhatsApp» de Equipo (whatsapp-11 y n8n-11). Lo que lee
// Readers\WhatsappReader, en una base en memoria (no toca la base local, ni Meta, ni n8n). Las semanas del 07 y 08/12/2026.
// Estados: 1 Entregado, 2 En ruta, 3 Nuevo.

beforeEach(function () {
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('clients', function ($t) {
        $t->id();
        $t->string('first_name')->nullable();
        $t->unsignedBigInteger('agent_id')->nullable();
        $t->unsignedBigInteger('chat_agent_id')->nullable();
        $t->timestamps();
    });
    Schema::create('orders', function ($t) {
        $t->id();
        $t->unsignedBigInteger('client_id')->nullable();
        $t->unsignedBigInteger('agent_id')->nullable();
        $t->unsignedBigInteger('status_id')->nullable();
        $t->unsignedBigInteger('shop_id')->nullable();
        $t->unsignedBigInteger('city_id')->nullable();
        $t->boolean('is_return')->default(false);
        $t->boolean('is_exchange')->default(false);
        $t->timestamp('prepaid_at')->nullable(); // panel-y-reportes-11: «Pago adelantado»
        $t->unsignedBigInteger('parent_order_id')->nullable(); // un cambio va con el origen y el pago de su pedido original
        $t->timestamps();
    });
    // panel-y-reportes-11: «Formulario propio» = el pedido tiene su fila aquí
    Schema::create('storefront_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->timestamps()]);
    Schema::create('order_financials', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->unsignedBigInteger('city_id')->nullable();
        $t->unsignedBigInteger('product_id')->nullable();
        $t->string('kind')->default('normal');
        $t->timestamp('computed_at')->nullable();
        $t->timestamp('stale_at')->nullable();
    });
    Schema::create('order_tracking_comprehensive_logs', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->unsignedBigInteger('from_status_id')->nullable();
        $t->unsignedBigInteger('to_status_id')->nullable();
        $t->unsignedBigInteger('seller_id')->nullable();
        $t->unsignedBigInteger('previous_seller_id')->nullable();
        $t->boolean('was_reassigned')->default(false);
        $t->timestamps();
    });
    Schema::create('whatsapp_messages', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id')->nullable();
        $t->unsignedBigInteger('client_id')->nullable();
        $t->string('message_id')->nullable();
        $t->text('body')->nullable();
        $t->boolean('is_from_client')->default(false);
        // como en la base de verdad: lo que se guarda sin tipo queda como escrito a mano
        $t->string('message_type')->default('outgoing_agent_message');
        $t->string('template_name')->nullable();
        $t->string('status')->nullable();
        $t->timestamp('sent_at')->nullable();
        $t->timestamps();
    });
    Schema::create('whatsapp_chat_handoffs', function ($t) {
        $t->id();
        $t->unsignedBigInteger('client_id');
        $t->unsignedBigInteger('from_agent_id')->nullable();
        $t->unsignedBigInteger('to_agent_id');
        $t->string('reason', 20);
        $t->unsignedBigInteger('by_user_id')->nullable();
        $t->timestamps();
    });
    Schema::create('business_days', function ($t) {
        $t->id();
        $t->unsignedBigInteger('shop_id')->nullable();
        $t->date('date');
        $t->timestamp('open_at')->nullable();
        $t->timestamp('close_at')->nullable();
        $t->timestamps();
    });
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key'), $t->text('value')->nullable(), $t->timestamps()]);
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Entregado'], ['id' => 2, 'description' => 'En ruta'], ['id' => 3, 'description' => 'Nuevo']]);
});

const WAM_STATUS = ['Entregado' => 1, 'En ruta' => 2, 'Nuevo' => 3];

function wamClient(int $id, ?int $agent = null, ?int $chatAgent = null): void
{
    DB::table('clients')->insert(['id' => $id, 'first_name' => "Cliente {$id}", 'agent_id' => $agent, 'chat_agent_id' => $chatAgent,
        'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-11-01 08:00:00']);
}

/** Un pedido (tienda 1, ciudad 1, producto 1) con su fila de creación en el historial, como la deja OrderTrackingObserver. */
function wamOrder(int $id, int $client, ?int $seller, string $status, string $createdAt, array $extra = []): void
{
    DB::table('orders')->insert($extra + ['id' => $id, 'client_id' => $client, 'agent_id' => $seller, 'status_id' => WAM_STATUS[$status],
        'shop_id' => 1, 'city_id' => 1, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    DB::table('order_financials')->insert(['order_id' => $id, 'city_id' => 1, 'product_id' => 1, 'computed_at' => $createdAt]);
    wamLog($id, $seller, null, $createdAt);
}

function wamLog(int $order, ?int $seller, ?int $previous, string $at): void
{
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $order, 'seller_id' => $seller, 'previous_seller_id' => $previous,
        'was_reassigned' => $seller && $previous && $seller !== $previous, 'created_at' => $at, 'updated_at' => $at]);
}

/** Un mensaje: del cliente ('in'), escrito a mano por nosotros ('agent') o automático ('auto'). */
function wamMsg(int $client, string $kind, string $at, array $extra = []): int
{
    $type = ['in' => 'incoming_message', 'agent' => 'outgoing_agent_message', 'auto' => 'outgoing_automated_message'][$kind];

    return DB::table('whatsapp_messages')->insertGetId($extra + ['client_id' => $client, 'body' => 'Hola', 'is_from_client' => $kind === 'in',
        'message_type' => $type, 'status' => $kind === 'in' ? 'delivered' : 'sent', 'sent_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
}

function wamHandoff(int $client, int $to, string $at, string $reason = 'manual'): void
{
    DB::table('whatsapp_chat_handoffs')->insert(['client_id' => $client, 'to_agent_id' => $to, 'reason' => $reason, 'created_at' => $at, 'updated_at' => $at]);
}

function wamPeriod(string $from = '2026-12-07', string $to = '2026-12-08'): Period
{
    return Period::fromPreset('custom', $from, $to, CarbonImmutable::parse('2026-12-10 12:00:00'));
}

/** Las filas del lector como arreglos, con los números como números. */
function wamRows(iterable $rows): array
{
    return array_values(array_map(fn ($r) => array_map(fn ($v) => is_numeric($v) && !str_contains((string) $v, '-') ? (int) $v : $v, (array) $r),
        is_array($rows) ? $rows : iterator_to_array($rows, false)));
}

describe('Las esperas (tiempo de respuesta en WhatsApp)', function () {
    it('una respuesta que Meta rechazó no corta la espera, y le cuenta a la vendedora que tenía el pedido en ese momento', function () {
        wamClient(1);
        wamOrder(10, 1, 3, 'Entregado', '2026-12-06 09:00:00');
        wamLog(10, 4, 3, '2026-12-07 12:00:00'); // a las 12:00 el pedido pasó a la vendedora 4
        wamMsg(1, 'in', '2026-12-07 11:00:00', ['order_id' => 10]);
        wamMsg(1, 'agent', '2026-12-07 11:10:00', ['status' => 'failed']);
        wamMsg(1, 'agent', '2026-12-07 11:30:00');
        wamMsg(1, 'in', '2026-12-07 13:00:00', ['order_id' => 10]);

        $rows = wamRows(app(WhatsappReader::class)->waits(wamPeriod(), new Filters()));
        expect(array_map(fn ($r) => [$r['at'], $r['seller'], $r['prev_client'], $r['reply_at']], $rows))->toBe([
            ['2026-12-07 11:00:00', 3, null, '2026-12-07 11:30:00'],
            ['2026-12-07 13:00:00', 4, 0, null],
        ]);
    });

    it('un automático en medio no es respuesta ni corta la espera: varios mensajes seguidos son una sola', function () {
        wamClient(2, 5);
        wamMsg(2, 'in', '2026-12-07 15:00:00');
        wamMsg(2, 'auto', '2026-12-07 15:05:00', ['template_name' => 'confirmacion_pedido_nuevo_competencia']);
        wamMsg(2, 'in', '2026-12-07 15:10:00');
        wamMsg(2, 'agent', '2026-12-07 15:30:00');

        $rows = wamRows(app(WhatsappReader::class)->waits(wamPeriod(), new Filters()));
        expect(count($rows))->toBe(1);
        expect([$rows[0]['at'], $rows[0]['reply_at'], $rows[0]['seller']])->toBe(['2026-12-07 15:00:00', '2026-12-07 15:30:00', 5]);
    });

    it('le cuenta a la dueña del chat de ese momento (whatsapp-y-n8n › regla 2), con los traspasos', function () {
        // 3: pedido entregado de la vendedora 3 y su ficha dice 4 → 3 (la del pedido manda)
        wamClient(3, 4);
        wamOrder(20, 3, 3, 'Entregado', '2026-12-01 10:00:00');
        wamMsg(3, 'in', '2026-12-07 10:00:00');
        // 4: un pedido nuevo de la noche, sin vendedora, no le quita el chat a la del pedido anterior
        wamClient(4);
        wamOrder(21, 4, 3, 'Entregado', '2026-12-01 10:00:00');
        wamOrder(22, 4, null, 'Nuevo', '2026-12-07 22:00:00');
        wamMsg(4, 'in', '2026-12-07 22:05:00', ['order_id' => 22]);
        // 5: un lead puro: la vendedora de su ficha
        wamClient(5, 4);
        wamOrder(23, 5, null, 'Nuevo', '2026-12-07 22:00:00');
        wamMsg(5, 'in', '2026-12-07 22:05:00', ['order_id' => 23]);
        // 6: «Reasignar Agente» con el pedido cerrado (el 05/12, a la 4) → 4
        wamClient(6);
        wamOrder(24, 6, 3, 'Entregado', '2026-12-01 10:00:00');
        wamHandoff(6, 4, '2026-12-05 10:00:00');
        wamMsg(6, 'in', '2026-12-07 10:00:00');
        // 7: el traspaso a la 4 lo borró un pedido nuevo con la vendedora 5 (el 06/12) → 5
        wamClient(7);
        wamOrder(25, 7, 3, 'Entregado', '2026-12-01 10:00:00');
        wamHandoff(7, 4, '2026-12-05 10:00:00');
        wamOrder(26, 7, 5, 'En ruta', '2026-12-06 10:00:00');
        wamMsg(7, 'in', '2026-12-07 10:00:00');
        // 8: el traspaso de después del mensaje no cuenta para ese mensaje
        wamClient(8);
        wamOrder(27, 8, 3, 'Entregado', '2026-12-01 10:00:00');
        wamHandoff(8, 4, '2026-12-07 12:00:00');
        wamMsg(8, 'in', '2026-12-07 10:00:00');

        $rows = wamRows(app(WhatsappReader::class)->waits(wamPeriod(), new Filters()));
        expect(array_column($rows, 'seller', 'client_id'))->toBe([3 => 3, 4 => 3, 5 => 4, 6 => 4, 7 => 5, 8 => 3]);
    });

    it('con filtros, solo los mensajes unidos a un pedido de ese filtro; nada antes del 14/04/2026', function () {
        wamClient(1, 3);
        wamOrder(10, 1, 3, 'En ruta', '2026-12-06 09:00:00');
        wamMsg(1, 'in', '2026-12-07 11:00:00', ['order_id' => 10]);
        wamMsg(1, 'agent', '2026-12-07 11:30:00');
        $reader = app(WhatsappReader::class);
        expect(wamRows($reader->waits(wamPeriod(), new Filters(shopId: 99))))->toBe([]);
        expect(count(wamRows($reader->waits(wamPeriod(), new Filters(shopId: 1, cityId: 1, productId: 1)))))->toBe(1);

        // antes del 14/04 todo lo nuestro cuenta como escrito a mano (no se separaba): la respuesta del 02/04 cierra esa espera
        wamClient(2, 3);
        wamMsg(2, 'in', '2026-04-01 10:00:00');
        wamMsg(2, 'auto', '2026-04-02 10:00:00');
        wamMsg(2, 'in', '2026-04-15 10:00:00');
        $old = wamRows($reader->waits(wamPeriod('2026-03-25', '2026-04-20'), new Filters()));
        expect(array_column($old, 'at'))->toBe(['2026-04-15 10:00:00']);
        expect(wamRows($reader->waits(wamPeriod('2026-03-01', '2026-03-31'), new Filters())))->toBe([]);
    });

    it('las jornadas que se leen: desde el día antes del período, solo las que abrieron', function () {
        DB::table('business_days')->insert([
            ['shop_id' => 1, 'date' => '2026-12-05', 'open_at' => '2026-12-05 08:00:00', 'close_at' => '2026-12-05 19:00:00'],
            ['shop_id' => 1, 'date' => '2026-12-06', 'open_at' => '2026-12-06 08:00:00', 'close_at' => '2026-12-06 19:00:00'],
            ['shop_id' => 1, 'date' => '2026-12-07', 'open_at' => '2026-12-07 08:00:00', 'close_at' => null],
            ['shop_id' => 2, 'date' => '2026-12-07', 'open_at' => null, 'close_at' => null],
        ]);
        $days = app(WhatsappReader::class)->openDays(wamPeriod());
        expect(array_column($days, 'date'))->toBe(['2026-12-06', '2026-12-07']);
        expect($days[1]['close_at'])->toBeNull();
    });
});

describe('Personas que escribieron', function () {
    it('cada persona una vez, con si era nueva, si tiene vendedora, si le contestaron, si pidió y si se le entregó', function () {
        // 1: cliente de antes; su pedido 10 (creado antes) está unido a su mensaje y después se entregó; le contestaron
        wamClient(1);
        wamOrder(10, 1, 3, 'Entregado', '2026-12-06 09:00:00');
        wamMsg(1, 'in', '2026-12-07 11:00:00', ['order_id' => 10]);
        wamMsg(1, 'in', '2026-12-08 09:00:00', ['order_id' => 10]);
        wamMsg(1, 'agent', '2026-12-07 11:30:00');
        // 6: un lead de la noche, sin vendedora y sin respuesta
        wamClient(6);
        wamMsg(6, 'in', '2026-12-07 22:00:00');
        // 7: «gracias» con el pedido 30 ya entregado el 01/12
        wamClient(7);
        wamOrder(30, 7, 3, 'Entregado', '2026-12-01 10:00:00');
        wamMsg(7, 'in', '2026-12-07 10:00:00');
        wamMsg(7, 'agent', '2026-12-07 10:20:00', ['status' => 'failed']); // escrito a mano: cuenta como contestado (como las pestañas)
        // 8: solo recibió un automático
        wamClient(8, 2);
        wamMsg(8, 'in', '2026-12-07 10:00:00');
        wamMsg(8, 'auto', '2026-12-07 10:05:00', ['template_name' => 'pedido_recibido_fuera_de_horario']);
        // 9: el chat se lo dieron a mano (chat_agent_id), sin pedidos
        wamClient(9, null, 5);
        wamMsg(9, 'in', '2026-12-07 10:00:00');
        // 11: escribió y después hizo un pedido que va en camino; un cambio después no cuenta como pedido
        wamClient(11, 2);
        wamMsg(11, 'in', '2026-12-07 09:00:00');
        wamOrder(31, 11, 2, 'En ruta', '2026-12-07 12:00:00');
        wamOrder(32, 11, 2, 'Entregado', '2026-12-08 12:00:00', ['is_exchange' => true]);
        // 12: escribió antes del período: no cuenta
        wamClient(12, 2);
        wamMsg(12, 'in', '2026-12-05 09:00:00');

        $rows = array_column(wamRows(app(WhatsappReader::class)->persons(wamPeriod())), null, 'client_id');
        $pick = fn (int $id) => array_intersect_key($rows[$id], array_flip(['is_new', 'has_seller', 'replied', 'ordered', 'bought']));
        expect(array_keys($rows))->toBe([1, 6, 7, 8, 9, 11]);
        expect($rows[1]['first_at'])->toBe('2026-12-07 11:00:00');
        expect($pick(1))->toBe(['is_new' => 0, 'has_seller' => 1, 'replied' => 1, 'ordered' => 1, 'bought' => 1]);
        expect($pick(6))->toBe(['is_new' => 1, 'has_seller' => 0, 'replied' => 0, 'ordered' => 0, 'bought' => 0]);
        expect($pick(7))->toBe(['is_new' => 0, 'has_seller' => 1, 'replied' => 1, 'ordered' => 0, 'bought' => 0]);
        expect($pick(8))->toBe(['is_new' => 1, 'has_seller' => 1, 'replied' => 0, 'ordered' => 0, 'bought' => 0]);
        expect($pick(9))->toBe(['is_new' => 1, 'has_seller' => 1, 'replied' => 0, 'ordered' => 0, 'bought' => 0]);
        expect($pick(11))->toBe(['is_new' => 1, 'has_seller' => 1, 'replied' => 0, 'ordered' => 1, 'bought' => 0]);
    });
});

describe('Mensajes automáticos', function () {
    it('cada envío con su plantilla, si falló, si su pedido se entregó y cuándo escribió el cliente después', function () {
        wamClient(1, 3);
        wamOrder(10, 1, 3, 'Entregado', '2026-12-06 09:00:00');
        wamMsg(1, 'auto', '2026-12-07 10:00:00', ['order_id' => 10, 'template_name' => 'confirmacion_pedido_nuevo_competencia']);
        wamMsg(1, 'auto', '2026-12-07 10:30:00', ['order_id' => 10, 'template_name' => 'no_respondio_confirmacion_en_1_hora_2', 'status' => 'failed']);
        wamMsg(1, 'in', '2026-12-07 11:00:00', ['order_id' => 10]);
        wamMsg(1, 'auto', '2026-12-07 12:00:00', ['order_id' => 10]); // el PDF suelto, sin plantilla: no sale

        $reader = app(WhatsappReader::class);
        $rows = wamRows($reader->templates(wamPeriod(), new Filters()));
        expect(array_column($rows, 'template'))->toBe(['confirmacion_pedido_nuevo_competencia', 'no_respondio_confirmacion_en_1_hora_2']);
        expect([$rows[0]['failed'], $rows[0]['delivered'], $rows[0]['next_in_at'], $rows[0]['next_auto_at'], $rows[0]['order_id']])
            ->toBe([0, 1, '2026-12-07 11:00:00', null, 10]); // el recordatorio que falló no cuenta como «siguiente automático»
        expect($rows[1]['failed'])->toBe(1);

        expect(wamRows($reader->templates(wamPeriod(), new Filters(shopId: 99))))->toBe([]);
        expect(count(wamRows($reader->templates(wamPeriod(), new Filters(shopId: 1)))))->toBe(2);

        // panel-y-reportes-11: el origen y el pago del pedido de cada mensaje (el 10 es de Shopify y se paga al recibir)
        expect(count(wamRows($reader->templates(wamPeriod(), new Filters(origin: 'shopify', payment: 'cod')))))->toBe(2)
            ->and(wamRows($reader->templates(wamPeriod(), new Filters(origin: 'form'))))->toBe([])
            ->and(wamRows($reader->templates(wamPeriod(), new Filters(payment: 'prepaid'))))->toBe([]);
        DB::table('storefront_orders')->insert(['order_id' => 10]);
        DB::table('orders')->where('id', 10)->update(['prepaid_at' => '2026-12-06 09:30:00']);
        expect(count(wamRows($reader->templates(wamPeriod(), new Filters(origin: 'form', payment: 'prepaid')))))->toBe(2);
    });

    it('en el mismo segundo manda el orden en que se guardaron: «Sí, me lo entregaron» cuenta aunque las gracias salgan ese segundo', function () {
        // El webhook guarda el «Sí» y, en la misma petición, DeliveryQuestion guarda las gracias (casi siempre el mismo segundo)
        wamClient(1, 3);
        wamOrder(10, 1, 3, 'Entregado', '2026-12-06 09:00:00');
        wamMsg(1, 'auto', '2026-12-07 10:00:00', ['order_id' => 10, 'template_name' => 'pregunta_entrega_pedido']);
        wamMsg(1, 'in', '2026-12-07 11:00:05', ['order_id' => 10]);
        wamMsg(1, 'auto', '2026-12-07 11:00:05', ['order_id' => 10, 'template_name' => 'gracias_por_avisarnos']);
        // Al revés: el recordatorio se guardó antes que lo que escribió el cliente en ese segundo → le contestó al recordatorio
        wamClient(2, 3);
        wamOrder(20, 2, 3, 'En ruta', '2026-12-06 09:00:00');
        wamMsg(2, 'auto', '2026-12-07 10:00:00', ['order_id' => 20, 'template_name' => 'confirmacion_pedido_nuevo_competencia']);
        wamMsg(2, 'auto', '2026-12-07 12:00:00', ['order_id' => 20, 'template_name' => 'no_respondio_confirmacion_en_1_hora_2']);
        wamMsg(2, 'in', '2026-12-07 12:00:00', ['order_id' => 20]);

        $replied = array_column(WhatsappRules::templates(app(WhatsappReader::class)->templates(wamPeriod(), new Filters())), 'replied', 'template');
        ksort($replied);
        expect($replied)->toBe([
            'confirmacion_pedido_nuevo_competencia' => 0,
            'gracias_por_avisarnos' => 0,
            'no_respondio_confirmacion_en_1_hora_2' => 1,
            'pregunta_entrega_pedido' => 1,
        ]);
    });
});

describe('Lo que no usa los chats no los lee', function () {
    // Un TeamReader sin pedidos que cuenta cuántas veces se leen los chats de WhatsApp (sellerWhatsapp)
    $conLector = function (int &$reads): void {
        $reader = Mockery::mock(TeamReader::class);
        $reader->shouldReceive('sellerJourneys')->andReturn(LazyCollection::empty());
        $reader->shouldReceive('people')->andReturn([]);
        $reader->shouldReceive('salesGroups')->andReturn([]);
        $reader->shouldReceive('roleCounts')->andReturn([]);
        $reader->shouldReceive('sellerWhatsapp')->andReturnUsing(function () use (&$reads) {
            $reads++;

            return ['rows' => [], 'open' => [], 'now' => '2026-12-10 12:00:00'];
        });
        app()->instance(TeamReader::class, $reader);
        $goals = Mockery::mock(GoalSettings::class);
        $goals->shouldReceive('get')->andReturn(GoalRules::normalize(['team' => ['sellers.effectiveness' => ['value' => 60]]]));
        app()->instance(GoalSettings::class, $goals);
        $orders = Mockery::mock(OrderFactsReader::class);
        $orders->shouldReceive('pending')->andReturn(0);
        app()->instance(OrderFactsReader::class, $orders);
    };

    it('las alertas del panel (solo usan la efectividad)', function () use ($conLector) {
        $reads = 0;
        $conLector($reads);
        $alerts = app(OwnerPanel::class)->alerts(wamPeriod(), new Filters());
        expect($alerts['configured'])->toBeTrue();
        expect($alerts['alerts'])->toBe([]);
        expect($reads)->toBe(0);
    });

    it('el reporte de la noche pide Equipo sin los chats; la pantalla de Equipo sí los lee', function () use ($conLector) {
        $reads = 0;
        $conLector($reads);
        $team = app(OwnerPanel::class)->team(wamPeriod(), new Filters(), 'sellers', light: true);
        expect($team['role']['rows'])->toBe([]);
        expect($reads)->toBe(0);

        app(OwnerPanel::class)->team(wamPeriod(), new Filters(), 'sellers');
        expect($reads)->toBe(2); // el período y el anterior
    });
});

describe('La sección «WhatsApp» del Panel del dueño', function () {
    it('junta las personas (sin filtros), sus tarjetas, las plantillas y avisa de las fechas que no se pueden medir', function () {
        wamClient(1);
        wamOrder(10, 1, 3, 'Entregado', '2026-12-06 09:00:00');
        wamMsg(1, 'auto', '2026-12-07 10:00:00', ['order_id' => 10, 'template_name' => 'confirmacion_pedido_nuevo_competencia']);
        wamMsg(1, 'in', '2026-12-07 11:00:00', ['order_id' => 10]);
        wamClient(6);
        wamMsg(6, 'in', '2026-12-07 22:00:00');
        wamMsg(6, 'in', '2026-12-05 22:00:00'); // del período anterior (del 05 al 06/12)

        $panel = app(OwnerPanel::class);
        $d = $panel->whatsapp(wamPeriod(), new Filters(shopId: 1));
        expect($d['persons']['wrote'])->toBe(2);
        expect($d['persons']['wrote_before'])->toBe(1);
        expect($d['persons']['new'])->toBe(1);
        expect($d['persons']['filters_note'])->not->toBeNull();
        expect(array_column($d['cards'], 'key'))->toBe(['no_seller', 'no_reply', 'bought']);
        expect(array_column($d['cards'], 'value'))->toBe([1, 2, 1]);
        expect($d['templates']['rows'][0]['label'])->toBe('Confirma tu pedido');
        expect($d['templates']['rows'][0]['replied'])->toBe(1);
        expect(array_keys($d['templates']['columns']))->toBe(['sent', 'replied', 'delivered']);
        expect($d['since_note'])->toBeNull();
        expect($d)->toHaveKeys(['period', 'previous', 'filters', 'maturing', 'maturity_days', 'pending', 'updated_at']);

        expect($panel->whatsapp(wamPeriod('2026-04-01', '2026-04-20'), new Filters())['since_note'])->toContain('14/04/2026');
        $empty = $panel->whatsapp(wamPeriod('2026-12-01', '2026-12-02'), new Filters());
        expect($empty['persons']['wrote'])->toBe(0);
        expect($empty['templates']['rows'])->toBe([]);
        expect($empty['persons']['filters_note'])->toBeNull();
    });

    it('la migración solo agrega el índice; correrla dos veces no hace nada y el down() solo lo quita', function () {
        $migration = require database_path('migrations/2026_12_15_233000_add_type_sent_index_to_whatsapp_messages.php');
        $migration->up();
        $migration->up();
        expect(Schema::hasIndex('whatsapp_messages', 'wa_messages_type_sent_idx'))->toBeTrue();
        expect(Schema::getColumnListing('whatsapp_messages'))->toContain('message_type', 'sent_at');
        $migration->down();
        $migration->down();
        expect(Schema::hasIndex('whatsapp_messages', 'wa_messages_type_sent_idx'))->toBeFalse();
    });

    it('la ruta es solo del Admin', function () {
        $route = Route::getRoutes()->match(Request::create('/api/owner-panel/whatsapp', 'GET'));
        expect($route->getActionName())->toBe(OwnerPanelController::class . '@whatsapp');
        expect($route->gatherMiddleware())->toContain('role:Admin');
    });
});

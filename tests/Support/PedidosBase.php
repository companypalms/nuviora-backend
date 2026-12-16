<?php

namespace Tests\Support;

use App\Events\OrderUpdated;
use App\Events\WhatsappMessageReceived;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

/**
 * .222 (pedidos-23): la base de las pruebas del corazón de los pedidos (tests/Feature/Orders: FlujoPorRolTest,
 * CierreJornadaTest, PostponerOrdenTest, MenuDeEstadosTest, TableroTest y NuevoConVendedoraTest). En la base en memoria
 * (sqlite :memory: de phpunit.xml: no toca la base local) arma las tablas que leen los cambios de estado, el menú de
 * estados, el tablero, el cierre de la jornada y los observers, con los estados de la regla 6 y sus ids fijos. n8n es de
 * mentira (Http::fake) y las campanitas también (Notification::fake).
 */
final class PedidosBase
{
    /** Los estados de la regla 6, con el texto exacto de App\Constants\OrderStatus (sqlite compara mayúsculas). */
    public const ESTADOS = [
        1 => 'Nuevo', 2 => 'Asignado a vendedor', 3 => 'Llamado 1', 4 => 'Llamado 2', 5 => 'Llamado 3', 6 => 'Esperando Ubicacion',
        7 => 'Programado para mas tarde', 8 => 'Programado para otro dia', 9 => 'Reprogramado para hoy', 10 => 'Sin Stock',
        11 => 'Asignar a agencia', 12 => 'Asignado a repartidor', 13 => 'En ruta', 14 => 'Entregado', 15 => 'Novedades',
        16 => 'Novedad Solucionada', 17 => 'Cancelado', 18 => 'Rechazado', 19 => 'Por aprobar rechazo',
        20 => 'Por aprobar cambio de ubicacion', 21 => 'Cambio de ubicacion', 22 => 'Confirmado',
        23 => 'Pendiente de asignación a agencia', 24 => 'Asignar repartidor', 25 => 'Reprogramado',
    ];

    public const N8N = 'https://n8n.prueba/estados';

    public static function esquema(): void
    {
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
            $t->unsignedBigInteger('status_id')->nullable();
            $t->unsignedInteger('max_active_orders')->nullable();
            $t->boolean('agency_is_working')->nullable();
            $t->time('agency_works_from')->nullable();
            $t->time('agency_works_until')->nullable();
            $t->json('agency_schedule')->nullable();
            $t->boolean('is_lite_view')->default(false);
            $t->timestamp('deactivated_at')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });
        Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
        Schema::create('sales_groups', fn ($t) => [$t->id(), $t->string('name')->default(''), $t->boolean('is_active')->default(true), $t->timestamps()]);
        Schema::create('sales_group_members', fn ($t) => [$t->id(), $t->unsignedBigInteger('sales_group_id'), $t->unsignedBigInteger('user_id'), $t->string('role'),
            $t->timestamp('ended_at')->nullable(), $t->timestamps()]);
        // el candado del chat interno (agency.gate) los lee en cada pedido de una agencia
        Schema::create('internal_conversations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->timestamps()]);
        Schema::create('internal_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('conversation_id'), $t->unsignedBigInteger('sender_id')->nullable(), $t->timestamps()]);

        Schema::create('clients', function ($t) {
            $t->id();
            foreach (['first_name', 'last_name', 'phone', 'email', 'province', 'city', 'address1', 'address2'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->timestamp('last_whatsapp_received_at')->nullable();
            $t->timestamp('last_interaction_at')->nullable();
            $t->timestamps();
        });
        Schema::create('shops', fn ($t) => [$t->id(), $t->string('name')->default(''), $t->unsignedBigInteger('status_id')->nullable(),
            $t->boolean('auto_schedule_enabled')->default(false), $t->time('auto_open_at')->nullable(), $t->time('auto_close_at')->nullable(),
            $t->text('auto_open_days')->nullable(), $t->timestamps()]);
        Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->decimal('delivery_cost_usd', 8, 2)->default(0),
            $t->unsignedBigInteger('agency_id')->nullable(), $t->boolean('is_working')->nullable(), $t->timestamps()]);
        Schema::create('city_agency', fn ($t) => [$t->id(), $t->unsignedBigInteger('city_id'), $t->unsignedBigInteger('agency_id'),
            $t->decimal('weight', 5, 2)->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);

        Schema::create('orders', function ($t) {
            $t->id();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('order_number')->nullable();
            $t->string('name')->nullable();
            foreach (['client_id', 'shop_id', 'city_id', 'province_id', 'agency_id', 'agent_id', 'deliverer_id', 'warehouse_id', 'parent_order_id',
                'payment_account_id', 'previous_status_id'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            $t->unsignedBigInteger('status_id');
            $t->integer('reset_count')->default(0);
            $t->decimal('current_total_price', 10, 2)->default(0);
            $t->string('currency')->nullable();
            $t->string('payment_method')->nullable();
            $t->decimal('exchange_rate', 14, 4)->nullable();
            $t->string('payment_receipt')->nullable();
            foreach (['reminder_at', 'processed_at', 'cancelled_at', 'scheduled_for', 'received_at', 'delayed_notification_sent_at', 'shipped_at',
                'delivered_at', 'prepaid_at', 'courier_guide_at'] as $c) {
                $t->timestamp($c)->nullable();
            }
            $t->boolean('was_shipped')->default(false);
            $t->decimal('delivery_cost', 8, 2)->nullable();
            $t->boolean('agency_locked')->default(false);
            $t->text('location')->nullable();
            $t->decimal('location_lat', 10, 7)->nullable();
            $t->decimal('location_lng', 10, 7)->nullable();
            $t->string('location_status')->nullable();
            foreach (['cash_received', 'change_amount', 'change_amount_company', 'change_amount_agency', 'change_rate', 'express_fee'] as $c) {
                $t->decimal($c, 10, 2)->nullable();
            }
            foreach (['change_covered_by', 'change_method_company', 'change_method_agency', 'novedad_type', 'novedad_description', 'novedad_resolution',
                'courier_recipient_name', 'courier_recipient_id_number', 'courier_recipient_phone', 'courier_company', 'courier_office',
                'courier_guide_photo'] as $c) {
                $t->string($c)->nullable();
            }
            $t->json('receipts_summary')->nullable();
            $t->boolean('courier_shipment')->default(false);
            $t->boolean('is_return')->default(false);
            $t->boolean('is_exchange')->default(false);
            $t->timestamps();
        });
        Schema::create('products', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->string('title')->nullable(), $t->string('showable_name')->nullable(),
            $t->timestamps()]);
        Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title')->nullable(),
            $t->boolean('is_active')->default(true), $t->timestamps()]);
        Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id')->nullable(),
            $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('quantity')->default(1), $t->string('title')->nullable(),
            $t->string('showable_name')->nullable(), $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
        Schema::create('order_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('method'), $t->decimal('amount', 10, 2),
            $t->decimal('rate', 14, 4)->nullable(), $t->string('reference')->nullable(), $t->decimal('usd_rate', 14, 4)->nullable(),
            $t->decimal('eur_rate', 14, 4)->nullable(), $t->decimal('binance_usd_rate', 14, 4)->nullable(), $t->timestamps()]);
        Schema::create('order_change_extras', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->json('change_payment_details')->nullable(),
            $t->string('change_receipt')->nullable(), $t->unsignedBigInteger('change_approved_by')->nullable(), $t->timestamp('change_approved_at')->nullable(),
            $t->string('change_approved_signature')->nullable(), $t->timestamps()]);
        Schema::create('order_updates', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
            $t->text('message'), $t->string('image_path')->nullable(), $t->timestamps()]);
        Schema::create('order_postponements', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
            $t->text('reason')->nullable(), $t->dateTime('scheduled_for'), $t->timestamps()]);
        Schema::create('order_cancellations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
            $t->text('reason'), $t->string('category')->nullable(), $t->string('source')->nullable(), $t->string('status')->default('pending'),
            $t->unsignedBigInteger('reviewed_by')->nullable(), $t->timestamp('reviewed_at')->nullable(), $t->text('response_note')->nullable(),
            $t->unsignedBigInteger('previous_status_id')->nullable(), $t->timestamps()]);
        // la solicitud de rechazo del Master («Por aprobar rechazo») y su aprobación
        Schema::create('order_rejection_reviews', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
            $t->string('status')->default('pending'), $t->text('request_note')->nullable(), $t->text('response_note')->nullable(), $t->timestamps()]);
        Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
            $t->string('actor_role')->nullable(), $t->string('action')->nullable(), $t->text('description')->nullable(), $t->json('properties')->nullable(),
            $t->timestamps()]);
        // OrderTrackingObserver: la fila de cada cambio de estado o de vendedora (las métricas de Equipo)
        Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
            $t->unsignedBigInteger('to_status_id')->nullable(), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
            $t->boolean('was_unassigned')->default(false), $t->boolean('was_reassigned')->default(false), $t->unsignedBigInteger('previous_seller_id')->nullable(),
            $t->text('description')->nullable(), $t->timestamps()]);
        Schema::create('order_assignment_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('agent_id'),
            $t->string('strategy')->default('round_robin'), $t->unsignedBigInteger('assigned_by')->nullable(), $t->json('meta')->nullable(), $t->timestamps()]);
        Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->unique(), $t->timestamp('stale_at')->nullable(), $t->timestamps()]);
        // las carreras de la agencia, con sus columnas (.224: la lista de motorizados de la agencia las lee)
        Schema::create('agency_trips', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('agency_id')->nullable(),
            $t->unsignedBigInteger('delivery_route_id')->nullable(), $t->unsignedBigInteger('deliverer_id')->nullable(), $t->string('type')->nullable(),
            $t->string('result')->nullable(), $t->unsignedBigInteger('result_status_id')->nullable(), $t->decimal('price_usd', 10, 2)->default(0),
            $t->date('trip_date')->nullable(), $t->timestamp('started_at')->nullable(), $t->timestamp('closed_at')->nullable(),
            $t->unsignedBigInteger('earning_id')->nullable(), $t->timestamp('voided_at')->nullable(), $t->unsignedBigInteger('voided_by')->nullable(),
            $t->string('void_reason')->nullable(), $t->timestamps()]);
        Schema::create('whatsapp_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('client_id')->nullable(),
            $t->string('message_id')->nullable(), $t->text('body'), $t->boolean('is_from_client'), $t->string('message_type')->default('outgoing_agent_message'),
            $t->string('template_name', 120)->nullable(), $t->string('status')->default('sent'), $t->json('media')->nullable(), $t->timestamp('sent_at')->nullable(),
            $t->timestamps()]);
        Schema::create('whatsapp_conversations', fn ($t) => [$t->id(), $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('agent_id')->nullable(),
            $t->string('status')->default('open'), $t->timestamps()]);

        // la jornada (el cierre y el reparto)
        Schema::create('business_days', fn ($t) => [$t->id(), $t->unsignedBigInteger('shop_id'), $t->date('date'), $t->dateTime('open_at')->nullable(),
            $t->dateTime('close_at')->nullable(), $t->unsignedBigInteger('opened_by')->nullable(), $t->unsignedBigInteger('closed_by')->nullable(), $t->timestamps()]);
        Schema::create('daily_agent_rosters', fn ($t) => [$t->id(), $t->date('date'), $t->unsignedBigInteger('agent_id'), $t->unsignedBigInteger('shop_id'),
            $t->boolean('is_active')->default(true), $t->boolean('is_whatsapp_active')->default(false), $t->timestamps()]);
        Schema::create('settings', fn ($t) => [$t->id(), $t->string('key'), $t->text('value')->nullable(), $t->timestamps()]);
        Schema::create('webhooks', fn ($t) => [$t->id(), $t->string('name'), $t->string('url'), $t->string('event_type')->default('order.status_changed'),
            $t->unsignedBigInteger('status_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);

        // el stock
        Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('name')->default('Almacén'),
            $t->unsignedBigInteger('city_id')->nullable(), $t->boolean('is_active')->default(true), $t->boolean('is_main')->default(false),
            $t->decimal('latitude', 10, 7)->nullable(), $t->decimal('longitude', 10, 7)->nullable(), $t->timestamps()]);
        Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'),
            $t->integer('quantity')->default(0), $t->integer('reserved_stock')->default(0), $t->integer('defective_stock')->default(0),
            $t->integer('blocked_stock')->default(0), $t->timestamps()]);
        Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'),
            $t->unsignedBigInteger('variant_id'), $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
        Schema::create('inventory_movements', function ($t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('variant_id')->nullable();
            $t->unsignedBigInteger('from_warehouse_id')->nullable();
            $t->unsignedBigInteger('to_warehouse_id')->nullable();
            $t->integer('quantity');
            $t->string('size', 50)->nullable();
            $t->string('movement_type');
            $t->string('status')->default('completed');
            $t->string('reference_type')->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->text('notes')->nullable();
            $t->json('details')->nullable();
            $t->unsignedBigInteger('trip_id')->nullable();
            $t->string('reason')->nullable();
            $t->timestamps();
        });
        // la logística propia (sin centros en estas pruebas: el pedido va a la agencia)
        Schema::create('logistics_centers', fn ($t) => [$t->id(), $t->unsignedBigInteger('city_id'), $t->unsignedBigInteger('warehouse_id')->nullable(),
            $t->boolean('is_active')->default(true), $t->timestamps()]);
        Schema::create('logistics_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('center_id')->nullable(),
            $t->string('status')->default('en_ruta'), $t->timestamps()]);
        Schema::create('logistics_center_operators', fn ($t) => [$t->id(), $t->unsignedBigInteger('center_id'), $t->unsignedBigInteger('user_id'), $t->timestamps()]);

        // .224: el motorizado de cada salida (en el pedido y en la carrera)
        (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
        // pedidos-8: la foto del roster al cerrar y quién reabrió la jornada
        (require database_path('migrations/2026_12_15_162300_add_reopen_to_business_days.php'))->up();
        // panel-y-reportes-12: el motivo del rechazo (en el pedido y en la solicitud del Master)
        (require database_path('migrations/2026_12_16_140000_add_rejection_reason.php'))->up();

        foreach (self::ESTADOS as $id => $description) {
            DB::table('statuses')->insert(['id' => $id, 'description' => $description]);
        }
        DB::table('shops')->insert([['id' => 1, 'name' => 'Tienda 1'], ['id' => 2, 'name' => 'Tienda 2']]);
        DB::table('webhooks')->insert(['name' => 'Estados', 'url' => self::N8N, 'event_type' => 'order.status_changed', 'is_active' => true]);
    }

    /**
     * n8n y las campanitas de mentira. Con $observers, los observers de la orden corren (el historial, la fila de
     * seguimiento, el stock, n8n); si no, ningún evento sale (Event::fake completo).
     */
    public static function fingir(bool $observers = false): void
    {
        Http::preventStrayRequests();
        Http::fake(['n8n.prueba/*' => Http::response(['ok' => true], 200)]);
        Notification::fake();
        $observers ? Event::fake([OrderUpdated::class, WhatsappMessageReceived::class]) : Event::fake();
    }

    public static function estado(string $description): int
    {
        return (int) array_search($description, self::ESTADOS, true);
    }

    /** Un usuario con ese rol («Vendedor», «Agencia», «Admin»…); la líder es una «Vendedor» con su grupo (grupo()). */
    public static function rol(string $rol, ?string $nombre = null, ?int $id = null): User
    {
        $roleId = Role::where('description', $rol)->value('id') ?? Role::forceCreate(['description' => $rol])->id;
        $nombre ??= $rol;

        return User::forceCreate(array_filter(['id' => $id], fn ($v) => $v !== null) + ['names' => $nombre,
            'email' => strtolower(str_replace(' ', '.', $nombre)) . '.' . uniqid() . '@prueba.test', 'password' => 'x', 'role_id' => $roleId]);
    }

    /**
     * Un pedido de 50 US$ de la tienda 1 en ese estado, con su cliente. Se escribe directo en la base (sin observers):
     * lo que se prueba es lo que le pasa después.
     */
    public static function pedidoEn(string $estado, array $extra = []): Order
    {
        $client = DB::table('clients')->insertGetId(['first_name' => 'María', 'last_name' => 'Prueba', 'phone' => '+58412' . random_int(1000000, 9999999),
            'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('orders')->insertGetId($extra + ['order_id' => random_int(1, 999999999), 'name' => '#' . random_int(1000, 99999),
            'client_id' => $client, 'shop_id' => 1, 'status_id' => self::estado($estado), 'current_total_price' => 50,
            'created_at' => now()->subHour(), 'updated_at' => now()->subMinutes(5)]);

        return Order::find($id);
    }

    /** Un grupo de vendedoras con su líder; devuelve su id. */
    public static function grupo(User|int $lider, array $miembros): int
    {
        $group = DB::table('sales_groups')->insertGetId(['name' => 'Grupo de prueba', 'is_active' => true]);
        DB::table('sales_group_members')->insert(['sales_group_id' => $group, 'user_id' => $lider instanceof User ? $lider->id : $lider, 'role' => 'leader']);
        foreach ($miembros as $m) {
            DB::table('sales_group_members')->insert(['sales_group_id' => $group, 'user_id' => $m instanceof User ? $m->id : $m, 'role' => 'member']);
        }

        return $group;
    }

    /** El almacén de la agencia con $cantidad piezas del producto (lo crea si no tiene). Devuelve el id del almacén. */
    public static function stock(int $agencia, int $producto, int $cantidad): int
    {
        $warehouse = DB::table('warehouses')->where('user_id', $agencia)->value('id')
            ?? DB::table('warehouses')->insertGetId(['user_id' => $agencia, 'name' => "Almacén de {$agencia}", 'is_active' => true]);
        DB::table('products')->insertOrIgnore(['id' => $producto, 'name' => "Producto {$producto}", 'title' => "Producto {$producto}"]);
        DB::table('inventories')->insert(['warehouse_id' => $warehouse, 'product_id' => $producto, 'quantity' => $cantidad]);

        return $warehouse;
    }

    /** Una línea del pedido: $cantidad piezas del producto. */
    public static function linea(Order|int $pedido, int $producto, int $cantidad = 1): void
    {
        DB::table('products')->insertOrIgnore(['id' => $producto, 'name' => "Producto {$producto}", 'title' => "Producto {$producto}"]);
        DB::table('order_products')->insert(['order_id' => $pedido instanceof Order ? $pedido->id : $pedido, 'product_id' => $producto,
            'quantity' => $cantidad, 'title' => "Producto {$producto}"]);
    }
}

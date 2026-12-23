<?php

namespace Tests\Support;

use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Attention\AutoAccount;
use App\Services\Attention\ConfirmByButton;
use App\Services\Attention\ConfirmTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * La IA como primera línea, etapa B («Confirmar con el botón»): la base de sus pruebas. Arma lo de ClienteBase (los pedidos,
 * sus observers, la pregunta de la .229, las cuentas de pago móvil) y le suma la tabla de esta etapa, la ciudad con su
 * agencia y su stock, y un Meta de mentira que conoce sus dos plantillas. En la base en memoria: no toca la base local, ni
 * Meta, ni n8n.
 */
final class BotonBase
{
    /** El estado de cada plantilla en Meta (APPROVED, PENDING… o null: no existe). */
    public static array $plantillas = [];

    /** Los botones de la plantilla nueva como los tiene Meta (null: los del sistema, en su orden). */
    public static ?array $botones = null;

    public static int $enviados = 0;

    /** Si Meta rechaza los mensajes que salen. */
    public static bool $rechaza = false;

    /** Si el proceso se corta a mitad de un envío (un error que nadie atrapa, como un tiempo límite del servidor). */
    public static bool $corta = false;

    public static function esquema(): void
    {
        ClienteBase::esquema();
        // «Guardar Pagos» lee las tasas del día; la ubicación deja su historial; un lead nuevo guarda su número
        Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 20, 2), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
        // Efectivo sin validar (paso 1): un cambio de pagos anota en su nota «antes/ahora» el último comprobante del pedido
        Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path'), $t->string('original_name')->nullable(),
            $t->string('file_sha256')->nullable(), $t->timestamps()]);
        Schema::create('order_location_history', function ($t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->text('previous_url')->nullable();
            $t->decimal('previous_lat', 10, 7)->nullable();
            $t->decimal('previous_lng', 10, 7)->nullable();
            $t->text('new_url')->nullable();
            $t->decimal('new_lat', 10, 7)->nullable();
            $t->decimal('new_lng', 10, 7)->nullable();
            $t->string('new_status', 16)->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->string('reason', 300)->nullable();
            $t->boolean('after_attempt')->default(false);
            $t->timestamp('changed_at')->nullable();
        });
        Schema::table('clients', fn ($t) => $t->unsignedBigInteger('customer_number')->nullable());
        Schema::table('orders', fn ($t) => $t->string('location_note', 200)->nullable());
        // la ruta de cada pedido (al pasar a la agencia; sin Google en las pruebas, queda sin calcular)
        Schema::create('order_delivery_routes', function ($t) {
            $t->id();
            foreach (['order_id', 'agency_id', 'warehouse_id', 'city_id', 'agency_tariff_id', 'agency_tariff_range_id'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            foreach (['origin_lat', 'origin_lng', 'destination_lat', 'destination_lng'] as $c) {
                $t->decimal($c, 10, 7)->nullable();
            }
            $t->text('maps_url')->nullable();
            $t->unsignedInteger('distance_meters')->nullable();
            $t->decimal('distance_km', 10, 3)->nullable();
            $t->date('tariff_date')->nullable();
            $t->decimal('expected_cost', 10, 2)->nullable();
            $t->string('calculation_status', 24)->nullable();
            $t->string('error', 300)->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('last_attempt_at')->nullable();
            $t->timestamp('calculated_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('superseded_at')->nullable();
            $t->string('reason', 40)->nullable();
            $t->boolean('requires_review')->default(false);
            $t->string('review_note', 300)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('distance_approved_by')->nullable();
            $t->timestamp('distance_approved_at')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_09_24_120002_create_assignment_pools_table.php'))->up();
        // .240: la dueña de cada chat y sus traspasos (después de confirmar solo, lo que escribe el cliente vuelve a su vendedora)
        (require database_path('migrations/2026_12_15_163000_add_chat_agent_to_clients_table.php'))->up();
        (require database_path('migrations/2026_12_15_163010_create_whatsapp_chat_handoffs_table.php'))->up();
        (require database_path('migrations/2026_12_15_235000_create_button_confirmations_table.php'))->up();
        AutoAccount::forget();
    }

    public static function meta(?array $plantillas = null): void
    {
        self::$plantillas = $plantillas ?? [ConfirmTemplates::PAY => 'APPROVED', ConfirmTemplates::LOCATION => 'APPROVED'];
        self::$botones = null;
        self::$enviados = 0;
        self::$rechaza = false;
        self::$corta = false;
        ConfirmTemplates::forget();
        config(['services.whatsapp.access_token' => 'token-de-prueba', 'services.whatsapp.phone_number_id' => 'P1', 'services.whatsapp.waba_id' => 'W1']);
        Http::fake([
            'graph.facebook.com/v21.0/W1/message_templates*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $name = $q['name'] ?? '';
                $status = self::$plantillas[$name] ?? null;

                return Http::response(['data' => $status === null ? [] : [self::plantilla($name, $status)]]);
            },
            'graph.facebook.com/v21.0/P1/messages' => function () {
                if (self::$corta) {
                    throw new \Error('Se cortó el proceso a mitad del envío.');
                }

                return self::$rechaza
                    ? Http::response(['error' => ['code' => 131026, 'message' => 'Message undeliverable']], 400)
                    : Http::response(['messages' => [['id' => 'wamid.' . (++self::$enviados)]]]);
            },
        ]);
    }

    public static function plantilla(string $name, string $status): array
    {
        $components = [['type' => 'BODY', 'text' => ConfirmTemplates::text($name)]];
        if ($name === ConfirmTemplates::PAY) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => array_map(fn ($text) => ['type' => 'QUICK_REPLY', 'text' => $text],
                self::$botones ?? array_values(ConfirmTemplates::BUTTONS))];
        }

        return ['name' => $name, 'status' => $status, 'language' => 'es', 'category' => 'UTILITY', 'components' => $components, 'id' => "T-{$name}"];
    }

    /** El dueño, la agencia PYP (4) de Distrito Capital con 5 Solo Brillo, y Gigi (7), la vendedora. Martes 15/12, tienda abierta. */
    public static function negocio(): array
    {
        $admin = PedidosBase::rol('Admin', 'Dueño', 1);
        $agencia = PedidosBase::rol('Agencia', 'PYP', 4);
        $gigi = PedidosBase::rol('Vendedor', 'Gigi', 7);
        DB::table('cities')->insert(['id' => 1, 'name' => 'Distrito Capital', 'agency_id' => 4, 'delivery_cost_usd' => 3]);
        DB::table('city_agency')->insert(['city_id' => 1, 'agency_id' => 4, 'is_active' => true]);
        PedidosBase::stock(4, 50, 5);
        DB::table('products')->where('id', 50)->update(['title' => 'Solo Brillo', 'showable_name' => 'Solo Brillo']);
        DB::table('company_accounts')->insert(['id' => 1, 'name' => 'Banesco Tienda', 'method' => 'pago_movil', 'details' => json_encode([
            ['label' => 'Banco', 'value' => 'Banesco'], ['label' => 'Teléfono', 'value' => '04141234567'], ['label' => 'Cédula', 'value' => 'V-12345678']])]);
        Setting::set('rate_binance_usd', 400);
        ClienteBase::abrirTienda();

        return [$admin, $agencia, $gigi];
    }

    /** El dueño enciende «Confirmar con el botón» para Solo Brillo (50). */
    public static function encender(array $productos = [50]): void
    {
        $confirm = app(ConfirmByButton::class);
        $confirm->setOn(true);
        $confirm->setProducts($productos);
    }

    /**
     * Un pedido a domicilio que paga al recibir (25 US$, Solo Brillo) de Ana (cliente 9), con Gigi, y la confirmación de n8n
     * que le llegó hace 5 minutos (su número en Meta: «wamid.CONF{id}»).
     */
    public static function pedido(int $id = 701, array $extra = [], string $estado = 'Asignado a vendedor'): Order
    {
        DB::table('clients')->insertOrIgnore(['id' => 9, 'first_name' => 'Ana María', 'last_name' => 'Pérez', 'phone' => '+584121234567',
            'province' => 'Distrito Capital', 'agent_id' => 7]);
        DB::table('orders')->insert($extra + ['id' => $id, 'name' => "#{$id}", 'order_number' => (string) $id, 'status_id' => PedidosBase::estado($estado),
            'client_id' => 9, 'agent_id' => 7, 'shop_id' => 1, 'city_id' => 1, 'current_total_price' => 25, 'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10)]);
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 50, 'quantity' => 1, 'price' => 25, 'showable_name' => 'Solo Brillo', 'title' => 'Solo Brillo']);
        WhatsappMessage::create(['order_id' => $id, 'client_id' => 9, 'message_id' => "wamid.CONF{$id}", 'body' => 'Plantilla: confirmacion_pedido_nuevo_competencia',
            'is_from_client' => false, 'message_type' => WhatsappMessage::TYPE_AUTOMATED, 'template_name' => 'confirmacion_pedido_nuevo_competencia',
            'status' => 'read', 'sent_at' => now()->subMinutes(5)]);

        return Order::find($id);
    }

    /** Las plantillas que salieron por Meta con ese nombre (sus pedidos). */
    public static function enviadas(string $name): array
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/P1/messages') && ($pair[0]->data()['template']['name'] ?? null) === $name)
            ->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    /** Los textos libres que salieron. */
    public static function textos(): array
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/P1/messages') && ($pair[0]->data()['type'] ?? null) === 'text')
            ->map(fn ($pair) => $pair[0]->data()['text']['body'])->values()->all();
    }

    public static function cuenta(): User
    {
        return User::findOrFail(AutoAccount::id());
    }

    public static function ubicacion(float $lat = 10.4806, float $lng = -66.9036): array
    {
        return ['type' => 'location', 'location' => ['latitude' => $lat, 'longitude' => $lng]];
    }
}

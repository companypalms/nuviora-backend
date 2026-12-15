<?php

namespace Tests\Support;

use App\Models\Order;
use App\Services\Clients\ClientTemplates;
use App\Services\Inventory\OrderStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * CLIENTE (S4 + S5 + S9 del estudio de la seguridad del inventario): la base de sus pruebas (PreguntaAlClienteTest,
 * VentaNoReportadaTest y AvisoAntesDeRecibirTest). Arma lo de PedidosBase (los cambios de estado con sus observers) y le suma
 * las tablas de la pregunta, de lo retenido y de los cierres. WhatsApp de Meta es de mentira (Http::fake): las plantillas se
 * aprueban o no con ClienteBase::$plantillas, y cada envío contesta con su número («wamid.1», «wamid.2»…). En la base en
 * memoria: no toca la base local ni Meta.
 */
final class ClienteBase
{
    /** El estado de cada plantilla en Meta (APPROVED, PENDING… o null: no existe). */
    public static array $plantillas = [];

    /** Cuántos mensajes «salieron» por Meta. */
    public static int $enviados = 0;

    /** Revisión: los botones como los tiene Meta (null: los del sistema, en su orden), su idioma y si Meta no contesta. */
    public static ?array $botones = null;
    public static string $idioma = 'es';
    public static bool $metaCaida = false;

    public static function esquema(): void
    {
        PedidosBase::esquema();
        Schema::table('whatsapp_messages', function ($t) {
            $t->integer('error_code')->nullable();
            $t->string('error_reason', 500)->nullable();
        });
        Schema::table('orders', fn ($t) => $t->timestamp('payment_account_at')->nullable());
        Schema::table('whatsapp_conversations', function ($t) {
            $t->unsignedBigInteger('shop_id')->nullable();
            $t->string('conversation_bucket')->nullable();
            $t->timestamp('last_message_at')->nullable();
            $t->boolean('is_manual_bucket')->default(false);
        });
        Schema::table('products', fn ($t) => $t->decimal('price', 10, 2)->default(0));
        Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'),
            $t->timestamp('read_at')->nullable(), $t->timestamps()]);
        Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'),
            $t->string('entity_type')->nullable(), $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(),
            $t->text('reason')->nullable(), $t->timestamps()]);
        Schema::create('company_accounts', fn ($t) => [$t->id(), $t->string('name'), $t->string('icon')->nullable(), $t->string('method'),
            $t->string('currency')->default('VES'), $t->unsignedBigInteger('statement_source_id')->nullable(), $t->unsignedBigInteger('financial_account_id')->nullable(),
            $t->json('details')->nullable(), $t->boolean('is_active')->default(true), $t->boolean('takes_orders')->default(true), $t->timestamps()]);
        Schema::create('receipt_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('status')->default('ok'),
            $t->timestamp('reviewed_at')->nullable(), $t->timestamps()]);
        Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
            $t->string('role_type')->nullable(), $t->decimal('amount_usd', 10, 2)->default(0), $t->string('currency')->default('USD'),
            $t->decimal('rate', 14, 4)->default(1), $t->date('earning_date')->nullable(), $t->timestamps()]);
        Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->date('period_start'), $t->date('period_end'),
            $t->string('status', 24)->default('pendiente_archivo'), $t->decimal('final_approved_total', 12, 2)->nullable(),
            $t->timestamp('approved_at')->nullable(), $t->unsignedBigInteger('approved_by')->nullable(), $t->timestamps()]);
        // la deuda del cierre listo para pago (AgencyCash::syncClosure) y su registro
        Schema::create('accounts_payable', function ($t) {
            $t->id();
            foreach (['payee_type', 'payee_name', 'source_type', 'description', 'currency', 'terms', 'void_reason'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['supplier_id', 'agency_id', 'source_id', 'created_by'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            foreach (['amount', 'rate', 'amount_usd', 'paid_amount', 'paid_usd'] as $c) {
                $t->decimal($c, 14, 4)->default(0);
            }
            $t->date('issued_at')->nullable();
            $t->date('due_date')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->timestamps();
        });
        Schema::create('financial_audit_logs', fn ($t) => [$t->id(), $t->string('action', 40), $t->string('subject_type', 40), $t->unsignedBigInteger('subject_id')->nullable(),
            $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
            $t->timestamp('created_at')->nullable()]);
        (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
        (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
        (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();
        (require database_path('migrations/2026_12_15_070853_create_delivery_checks_and_pay_notices.php'))->up();
        (require database_path('migrations/2026_12_15_093428_create_pay_notice_bases.php'))->up(); // revisión 2: la base del aviso
    }

    /** Meta de mentira: las plantillas según $plantillas, y cada mensaje que sale con su número. */
    public static function meta(array $plantillas = [ClientTemplates::QUESTION => 'APPROVED', ClientTemplates::THANKS => 'APPROVED', ClientTemplates::PAY => 'APPROVED']): void
    {
        self::$plantillas = $plantillas;
        self::$enviados = 0;
        self::$botones = null;
        self::$idioma = 'es';
        self::$metaCaida = false;
        config(['services.whatsapp.access_token' => 'token-de-prueba', 'services.whatsapp.phone_number_id' => 'P1', 'services.whatsapp.waba_id' => 'W1']);
        Http::fake([
            'graph.facebook.com/v21.0/W1/message_templates*' => function ($request) {
                if (self::$metaCaida) {
                    return Http::response(['error' => ['message' => 'Meta no contesta']], 503);
                }
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $name = $q['name'] ?? '';
                $status = self::$plantillas[$name] ?? null;

                return Http::response(['data' => $status === null ? [] : [self::plantilla($name, $status)]]);
            },
            'graph.facebook.com/v21.0/P1/messages' => function () {
                return Http::response(['messages' => [['id' => 'wamid.' . (++self::$enviados)]]]);
            },
        ]);
    }

    /** Una plantilla como la devuelve Meta. */
    public static function plantilla(string $name, string $status): array
    {
        $components = [['type' => 'BODY', 'text' => ClientTemplates::TEXTS[$name]]];
        if ($name === ClientTemplates::QUESTION) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => array_map(fn ($text) => ['type' => 'QUICK_REPLY', 'text' => $text], self::$botones ?? array_values(ClientTemplates::BUTTONS))];
        }

        return ['name' => $name, 'status' => $status, 'language' => self::$idioma, 'category' => 'UTILITY', 'components' => $components, 'id' => "T-{$name}"];
    }

    /** La tienda 1 con la jornada abierta hoy (lo que el sistema manda solo, sale con la tienda abierta). */
    public static function abrirTienda(): void
    {
        DB::table('business_days')->insert(['shop_id' => 1, 'date' => now()->toDateString(), 'open_at' => now()->startOfDay()->setTime(8, 0)]);
    }

    /**
     * Un pedido de la agencia 4 (Solo Brillo, 20 US$) de Ana (cliente 9) que pasa por esos estados: cada uno con su fila en el
     * historial; «Asignar a agencia» saca la pieza de la bodega (el movimiento que mira «salió con el motorizado»).
     */
    public static function pedido(int $id, array $estados, array $extra = []): Order
    {
        DB::table('clients')->insertOrIgnore(['id' => 9, 'first_name' => 'Ana María', 'last_name' => 'Pérez', 'phone' => '+584121234567', 'agent_id' => 7]);
        DB::table('products')->insertOrIgnore(['id' => 50, 'title' => 'Solo Brillo', 'showable_name' => 'Solo Brillo', 'price' => 20]);
        DB::table('orders')->insert($extra + ['id' => $id, 'name' => "#{$id}", 'order_number' => (string) $id, 'status_id' => PedidosBase::estado('Nuevo'),
            'client_id' => 9, 'agent_id' => 7, 'agency_id' => 4, 'shop_id' => 1, 'current_total_price' => 25, 'rider_name' => 'Pedro',
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 50, 'quantity' => 1, 'price' => 20, 'showable_name' => 'Solo Brillo']);
        foreach ($estados as $i => $estado) {
            self::pasa($id, $estado, now()->subHours(count($estados) - $i));
        }

        return Order::find($id);
    }

    /** El pedido pasa a ese estado (escrito en la base, sin observers), con su fila del historial. */
    public static function pasa(int $id, string $estado, $at = null): void
    {
        $at ??= now();
        DB::table('orders')->where('id', $id)->update(['status_id' => PedidosBase::estado($estado), 'updated_at' => $at]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => PedidosBase::estado($estado), 'user_id' => 1,
            'created_at' => $at, 'updated_at' => $at]);
        if ($estado === 'Asignar a agencia') {
            DB::table('inventory_movements')->insert(['product_id' => 50, 'from_warehouse_id' => 2, 'quantity' => 1, 'movement_type' => 'out',
                'reference_type' => OrderStock::REFERENCE, 'reference_id' => $id, 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    /** La respuesta de WhatsApp de Meta: un botón de una plantilla (con el mensaje al que contesta) o un texto. */
    public static function webhook(string $messageId, array $message, string $from = '584121234567'): array
    {
        return ['entry' => [['changes' => [['value' => ['messages' => [['from' => $from, 'id' => $messageId, 'timestamp' => (string) now()->timestamp] + $message]]]]]]];
    }

    public static function boton(string $context, string $text, ?string $payload = null): array
    {
        return ['type' => 'button', 'context' => ['from' => '15550000000', 'id' => $context], 'button' => ['text' => $text, 'payload' => $payload ?? $text]];
    }

    public static function texto(string $body, ?string $context = null): array
    {
        return ['type' => 'text', 'text' => ['body' => $body]] + ($context ? ['context' => ['from' => '15550000000', 'id' => $context]] : []);
    }
}

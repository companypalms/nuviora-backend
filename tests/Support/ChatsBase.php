<?php

namespace Tests\Support;

use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chats de WhatsApp (plan `.232`): la base de sus pruebas (tests/Feature/WhatsApp). Arma lo de ClienteBase (los pedidos con sus
 * observers, la conversación con su pestaña, los ajustes, la auditoría y la pregunta «¿Te lo entregaron?» de la .229) y le suma
 * las 4 migraciones de la .232, corridas de verdad (así también se prueban). Meta es de mentira (ClienteBase::meta: cada envío
 * contesta «wamid.N»). En la base en memoria: no toca la base local ni Meta.
 */
final class ChatsBase
{
    public const MIGRACIONES = [
        '2026_12_15_131500_add_chat_agent_to_clients_table.php',
        '2026_12_15_131510_create_whatsapp_chat_handoffs_table.php',
        '2026_12_15_131520_add_kind_index_to_whatsapp_messages.php',
        '2026_12_15_131530_whatsapp_crm_switches_on_at_publish.php',
    ];

    public static function esquema(bool $migraciones = true): void
    {
        ClienteBase::esquema();
        Schema::create('provinces', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->timestamps()]);
        Schema::create('whatsapp_templates', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('label')->nullable();
            $t->text('body')->nullable();
            $t->string('language')->default('es');
            $t->boolean('is_official')->default(true);
            $t->boolean('visible_to_sellers')->default(true);
            $t->json('meta_components')->nullable();
            $t->timestamps();
        });
        Schema::table('clients', fn ($t) => [$t->unsignedBigInteger('customer_number')->nullable(), $t->string('country_name')->nullable(),
            $t->string('country_code')->nullable()]);
        if ($migraciones) {
            foreach (self::MIGRACIONES as $file) {
                (require database_path("migrations/{$file}"))->up();
            }
        }
    }

    /** Un cliente (con su teléfono venezolano) y, si se pide, su vendedora de lead. */
    public static function cliente(int $id, ?int $agente = null, string $telefono = '+584121234567', string $nombre = 'Ana Pérez'): Client
    {
        [$first, $last] = array_pad(explode(' ', $nombre, 2), 2, null);
        DB::table('clients')->insert(['id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone' => $telefono, 'agent_id' => $agente,
            'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);

        return Client::find($id);
    }

    /** Un pedido del cliente en ese estado, con esa vendedora (escrito directo en la base, sin observers). */
    public static function pedido(int $id, int $cliente, ?int $vendedora, string $estado, array $extra = []): Order
    {
        DB::table('orders')->insert($extra + ['id' => $id, 'name' => "#{$id}", 'order_number' => (string) $id, 'order_id' => $id,
            'client_id' => $cliente, 'agent_id' => $vendedora, 'shop_id' => 1, 'status_id' => PedidosBase::estado($estado),
            'current_total_price' => 25, 'created_at' => now()->subDays(2)->addMinutes($id), 'updated_at' => now()->subDay()]);

        return Order::find($id);
    }

    /** Un mensaje del chat (del cliente o nuestro, del tipo que sea). */
    public static function mensaje(int $cliente, bool $delCliente, string $tipo, string $cuando, array $extra = []): WhatsappMessage
    {
        return WhatsappMessage::forceCreate($extra + ['client_id' => $cliente, 'body' => $delCliente ? 'Hola' : 'Respuesta',
            'is_from_client' => $delCliente, 'message_type' => $tipo, 'status' => $delCliente ? 'delivered' : 'sent', 'sent_at' => $cuando]);
    }

    /** La tienda 1 abierta hoy y esas vendedoras en el roster, en ese orden. */
    public static function jornada(array $roster): void
    {
        ClienteBase::abrirTienda();
        foreach ($roster as $agent) {
            DB::table('daily_agent_rosters')->insert(['date' => now()->toDateString(), 'agent_id' => $agent instanceof User ? $agent->id : $agent,
                'shop_id' => 1, 'is_active' => true]);
        }
    }

    public static function desactivar(User|int $user): void
    {
        DB::table('users')->where('id', $user instanceof User ? $user->id : $user)->update(['deactivated_at' => now()->subDay()]);
    }

    /** El mensaje de texto que manda Meta cuando el cliente escribe (sin Meta real). */
    public static function texto(string $body = 'Hola, ¿cómo va mi pedido?', string $from = '584121234567', ?string $id = null): array
    {
        return ClienteBase::webhook($id ?? 'wamid.IN' . uniqid(), ClienteBase::texto($body), $from);
    }
}

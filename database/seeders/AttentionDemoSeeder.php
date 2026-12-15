<?php

namespace Database\Seeders;

use App\Constants\OrderStatus;
use App\Models\WhatsappMessage;
use App\Services\Clients\ClientTemplates;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Solo para la copia local: conversaciones de prueba para el «Manual de atención» (proyecto 4, etapa A), porque la base local
 * casi no tiene chats. **Fuera de `local` no hace nada.** Arma 40 pedidos «MA-0001»… (27 entregados y 13 cancelados, de los
 * últimos 46 días: con los topes de la muestra, salen 20 y 10) de 8 vendedoras de prueba **desactivadas** (no entran al sistema ni reciben pedidos), con clientes
 * inventados y sus mensajes: preguntas, objeciones, una llamada, una plantilla, una nota de voz, una foto, «Antes de recibir»
 * y «¿Te lo entregaron?» (lo privado, que el manual no debe leer). Todo se escribe directo en la base (sin Observers): no sale
 * ningún WhatsApp ni se avisa a nadie. Si ya están, no hace nada.
 *
 *   php artisan db:seed --class="Database\Seeders\AttentionDemoSeeder"
 */
class AttentionDemoSeeder extends Seeder
{
    private const SELLERS = ['Lucía Demo', 'Andrea Demo', 'Yorgelis Demo', 'Mariana Demo', 'Daniela Demo', 'Karla Demo', 'Rosmary Demo', 'Génesis Demo'];
    private const CLIENTS = [['Carla', 'Pérez', 'Av. Libertador 45, Edificio Miranda'], ['José', 'Ramírez', 'Calle Bolívar, casa 12, La Pastora'],
        ['María', 'González', 'Urbanización Los Samanes, torre B'], ['Luis', 'Hernández', 'Sector El Valle, vereda 3'],
        ['Ana', 'Del Valle', 'Calle Real de Sabana Grande, Torre Lido'], ['Pedro', 'Castillo', 'Av. Fuerzas Armadas, edificio Coromoto']];

    /** Cada guion: [quién, texto, minutos]. quién: c (cliente), v (vendedora), auto (plantilla), voz, foto. */
    private const SCRIPTS = [
        [['auto', 'confirmacion_pedido', 1], ['c', 'Hola buenas, ¿cuánto cuesta? ¿Y para cuándo me llega?', 5], ['v', 'Hola {cliente}, soy {vendedora}. Te llega hoy mismo y lo pagas al recibirlo', 12],
            ['c', 'Sí, confirmar pedido', 15], ['v', 'Listo, ¿me compartes tu ubicación para el motorizado?', 18], ['c', 'Estoy en {direccion}', 25]],
        [['c', '¿Qué talla me queda? Soy talla M de pantalón', 3], ['v', 'Te queda la talla M. ¿Te lo confirmo para hoy?', 9], ['c', 'Uy está caro, lo voy a pensar', 30],
            ['v', 'Lo revisas al recibirlo y lo pagas ahí mismo, sin adelantar nada', 34], ['c', 'Bueno dale', 50]],
        [['auto', 'confirmacion_pedido', 1], ['voz', '', 4], ['v', 'Hola, no puedo oír audios ahorita, te llamo para confirmar la dirección', 8],
            ['c', 'Ok llámame al 0414-555.12.34', 10], ['v', 'Listo, ya hablamos. Te llega en la tarde', 25]],
        [['c', '¿Cómo pago? ¿Aceptan pago móvil?', 2], ['v', 'Pagas al recibirlo, en efectivo o pago móvil', 6], ['foto', 'esta es mi casa', 9],
            ['c', '¿A qué hora llega?', 40], ['v', 'Entre 2 y 5 de la tarde', 44]],
        [['c', 'Hola, ¿para qué sirve?', 2], ['v', 'Te ayuda con lo que dice la ficha, y lo pagas al recibir', 7], ['c', 'Después te aviso', 60],
            ['v', '¿Lo pensaste? Hoy todavía te llega', 240]],
    ];

    public function run(): void
    {
        if (!app()->environment('local')) {
            $this->command?->error('El sembrador del «Manual de atención» solo corre en la copia local.');

            return;
        }
        if (DB::table('orders')->where('name', 'like', 'MA-%')->exists()) {
            $this->command?->info('Las conversaciones de prueba del «Manual de atención» ya están.');

            return;
        }
        $status = DB::table('statuses')->whereIn('description', [OrderStatus::ENTREGADO, OrderStatus::CANCELADO])->pluck('id', 'description');
        $role = DB::table('roles')->where('description', 'Vendedor')->value('id');
        // hasta 4 productos (como mucho 8 conversaciones por producto): primero los que tienen ficha
        $withFicha = DB::table('product_profiles')->pluck('product_id')->all();
        $products = DB::table('products')->orderBy('id')->pluck('id')->sortBy(fn ($id) => in_array($id, $withFicha) ? 0 : 1)->take(4)->values();
        if ($status->count() < 2 || !$role || $products->isEmpty()) {
            $this->command?->error('Faltan los estados, el rol Vendedor o algún producto.');

            return;
        }
        $sellers = [];
        foreach (self::SELLERS as $n => $name) {
            $email = 'demo-atencion-' . ($n + 1) . '@nuviora.test';
            $sellers[] = DB::table('users')->where('email', $email)->value('id') ?? DB::table('users')->insertGetId($this->only('users', [
                'names' => explode(' ', $name)[0], 'surnames' => 'Demo', 'phone' => '', 'address' => '', 'color' => '#0073FF', 'theme' => 'light',
                'email' => $email, 'password' => Hash::make(bin2hex(random_bytes(16))), 'role_id' => $role, 'deactivated_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]));
        }
        $hasChecks = Schema::hasTable('delivery_checks');
        foreach (range(1, 40) as $i) {
            $cancelled = $i % 3 === 0; // 13 canceladas y 27 entregadas
            $at = now()->subHours(6 + $i * 27);
            [$first, $last, $address] = self::CLIENTS[$i % count(self::CLIENTS)];
            $seller = $sellers[$i % count($sellers)];
            $clientId = DB::table('clients')->insertGetId($this->only('clients', ['customer_id' => 990000000 + $i, 'first_name' => $first, 'last_name' => $last,
                'phone' => '+58414' . str_pad((string) (7000000 + $i), 7, '0', STR_PAD_LEFT), 'address1' => $address, 'created_at' => $at, 'updated_at' => $at]));
            $statusId = $status[$cancelled ? OrderStatus::CANCELADO : OrderStatus::ENTREGADO];
            $orderId = DB::table('orders')->insertGetId($this->only('orders', ['order_id' => 990000000 + $i, 'name' => 'MA-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'current_total_price' => 30, 'currency' => 'USD', 'client_id' => $clientId, 'status_id' => $statusId, 'agent_id' => $seller,
                'created_at' => $at, 'updated_at' => $at->copy()->addHours(4)]));
            DB::table('order_products')->insert($this->only('order_products', ['order_id' => $orderId, 'product_id' => $products[$i % $products->count()],
                'quantity' => 1, 'price' => 30, 'created_at' => $at, 'updated_at' => $at]));
            if (Schema::hasTable('order_tracking_comprehensive_logs')) {
                DB::table('order_tracking_comprehensive_logs')->insert($this->only('order_tracking_comprehensive_logs', ['order_id' => $orderId,
                    'to_status_id' => $statusId, 'seller_id' => $seller, 'description' => 'Conversación de prueba del Manual de atención',
                    'created_at' => $at->copy()->addHours(4), 'updated_at' => $at->copy()->addHours(4)]));
            }
            $sellerName = explode(' ', self::SELLERS[$i % count(self::SELLERS)])[0];
            foreach (self::SCRIPTS[$i % count(self::SCRIPTS)] as [$who, $text, $minutes]) {
                $this->message($orderId, $clientId, $who, strtr($text, ['{cliente}' => $first, '{vendedora}' => $sellerName, '{direccion}' => $address]), $at->copy()->addMinutes($minutes));
            }
            if ($i % 9 === 0) { // «Antes de recibir»: desde aquí, nada entra al manual
                $this->message($orderId, $clientId, 'auto', ClientTemplates::PAY, $at->copy()->addMinutes(180));
                $this->message($orderId, $clientId, 'c', 'El motorizado me pide pagarle a otra cuenta', $at->copy()->addMinutes(190));
            }
            if ($cancelled && $hasChecks && $i % 2 === 0) { // «¿Te lo entregaron?»: privado
                $sentAt = $at->copy()->addMinutes(200);
                $this->message($orderId, $clientId, 'auto', ClientTemplates::QUESTION, $sentAt);
                $this->message($orderId, $clientId, 'c', 'No me lo entregaron, el motorizado me dijo que dijera eso', $sentAt->copy()->addMinutes(5));
                DB::table('delivery_checks')->insert($this->only('delivery_checks', ['order_id' => $orderId, 'agent_id' => $seller, 'trigger' => OrderStatus::CANCELADO,
                    'phone' => '+58414' . (7000000 + $i), 'status' => 'sent', 'sent_at' => $sentAt, 'created_at' => $sentAt, 'updated_at' => $sentAt]));
            }
            $this->message($orderId, $clientId, 'sys', 'Orden ' . ($cancelled ? OrderStatus::CANCELADO : OrderStatus::ENTREGADO), $at->copy()->addHours(4));
        }
        $this->command?->info('Listo: 40 conversaciones de prueba (MA-0001 a MA-0040) para el «Manual de atención».');
    }

    private function message(int $orderId, int $clientId, string $who, string $text, $at): void
    {
        $type = match ($who) {
            'c', 'voz', 'foto' => WhatsappMessage::TYPE_INCOMING,
            'v' => WhatsappMessage::TYPE_AGENT,
            'sys' => WhatsappMessage::TYPE_SYSTEM,
            default => WhatsappMessage::TYPE_AUTOMATED,
        };
        DB::table('whatsapp_messages')->insert($this->only('whatsapp_messages', [
            'order_id' => $orderId, 'client_id' => $clientId, 'is_from_client' => $type === WhatsappMessage::TYPE_INCOMING,
            'message_type' => $type, 'status' => 'delivered', 'sent_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            'body' => $who === 'auto' ? "Plantilla: {$text}" : $text,
            'template_name' => $who === 'auto' ? $text : null,
            'media' => match ($who) { 'voz' => json_encode(['type' => 'audio']), 'foto' => json_encode(['type' => 'image']), default => null },
        ]));
    }

    /** @var array<string, array<string, int>> */
    private array $columns = [];

    /** Solo las columnas que tiene la tabla (la base local y la de las pruebas no son iguales). */
    private function only(string $table, array $row): array
    {
        $this->columns[$table] ??= array_flip(Schema::getColumnListing($table));

        return array_intersect_key($row, $this->columns[$table]);
    }
}

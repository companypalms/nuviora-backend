<?php

// El «Manual de atención» (proyecto 4, etapa A): la base en memoria y las conversaciones de prueba que usan sus pruebas.
// No es una prueba (Pest solo corre los archivos que terminan en «Test.php»): cada prueba lo carga con require_once.

use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Las tablas que leen la muestra, el texto, la IA y la pantalla, y los datos fijos (estados, roles, vendedoras, productos). */
function mdaBase(): void
{
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('surnames')->default(''), $t->string('email')->unique(),
        $t->string('password')->default('x'), $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->boolean('is_lite_view')->default(false), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('clients', fn ($t) => [$t->id(), $t->string('first_name')->nullable(), $t->string('last_name')->nullable(), $t->string('phone')->nullable(),
        $t->string('address1')->nullable(), $t->string('address2')->nullable(), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id')->nullable(),
        $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('agent_id')->nullable(), $t->unsignedBigInteger('deliverer_id')->nullable(),
        $t->string('rider_name')->nullable(), $t->decimal('current_total_price', 10, 2)->default(0), $t->boolean('courier_shipment')->default(false),
        $t->string('courier_recipient_name', 150)->nullable(), $t->string('courier_recipient_id_number', 30)->nullable(),
        $t->string('courier_recipient_phone', 40)->nullable(), $t->timestamp('prepaid_at')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(1), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(),
        $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('product_profiles', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        foreach (['what_it_is', 'benefits', 'mechanism', 'not_this', 'key_info', 'chat_details'] as $k) {
            $t->text($k)->nullable();
        }
        $t->string('phase')->nullable(); // .242: «En testeo» se pide sin stock (StorefrontCatalog::sellsWithoutStock)
        $t->timestamps();
    });
    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('product_city_availability', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('city_id'),
        $t->boolean('is_available')->default(true), $t->timestamps()]);
    // La ficha que recibe la IA sale de StoreChatFacts, que desde la .247 lee lo que ofrece hoy el formulario (agencias, stock,
    // ofertas y tallas): sus tablas, vacías
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->unsignedBigInteger('shopify_variant_id')->nullable(),
        $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('city_agency', fn ($t) => [$t->id(), $t->unsignedBigInteger('city_id'), $t->unsignedBigInteger('agency_id'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('logistics_centers', fn ($t) => [$t->id(), $t->unsignedBigInteger('city_id'), $t->unsignedBigInteger('warehouse_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0),
        $t->integer('reserved_stock')->default(0), $t->integer('defective_stock')->default(0), $t->integer('blocked_stock')->default(0), $t->json('sizes_stock')->nullable(), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id'),
        $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('product_offers', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedTinyInteger('units'), $t->decimal('discount_pct', 5, 2)->default(0),
        $t->string('title')->nullable(), $t->string('badge')->nullable(), $t->boolean('is_default')->default(false), $t->unsignedTinyInteger('position')->default(0),
        $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('storefront_designs', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->json('texts')->nullable(), $t->json('colors')->nullable(),
        $t->string('font')->nullable(), $t->unsignedTinyInteger('radius')->nullable(), $t->text('custom_css')->nullable(), $t->timestamps()]);
    // La venta extra (2B): la configuración del formulario la lee (StorefrontCatalog::extraFor); aquí no hay ninguna
    Schema::create('storefront_extras', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('extra_product_id'),
        $t->unsignedTinyInteger('units')->default(1), $t->decimal('discount_pct', 5, 2)->default(0), $t->string('title', 120)->nullable(),
        $t->boolean('is_active')->default(false), $t->timestamps()]);
    Schema::create('whatsapp_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('client_id')->nullable(),
        $t->string('message_id')->nullable(), $t->text('body')->nullable(), $t->boolean('is_from_client')->default(false), $t->string('message_type')->nullable(),
        $t->string('template_name')->nullable(), $t->string('status')->nullable(), $t->integer('error_code')->nullable(), $t->string('error_reason')->nullable(),
        $t->json('media')->nullable(), $t->timestamp('sent_at')->nullable(), $t->timestamps()]);
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id'), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_15_131323_create_ai_failures_table.php'))->up();
    (require database_path('migrations/2026_12_15_221000_create_attention_manual_runs_table.php'))->up();
    (require database_path('migrations/2026_12_15_221001_create_attention_manual_items_table.php'))->up();

    foreach (['Nuevo', 'Asignar a agencia', 'En ruta', 'Entregado', 'Cancelado', 'Rechazado'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 2, 'description' => 'Gerente'], ['id' => 3, 'description' => 'Vendedor'],
        ['id' => 4, 'description' => 'Master'], ['id' => 5, 'description' => 'Agencia']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'email' => 'd@x', 'role_id' => 1], ['id' => 2, 'names' => 'Gerente', 'email' => 'g@x', 'role_id' => 2],
        ['id' => 4, 'names' => 'Master', 'email' => 'm@x', 'role_id' => 4], ['id' => 5, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 5]]);
    foreach (MDA_VENDEDORAS as $id => $name) {
        DB::table('users')->insert(['id' => $id, 'names' => $name, 'email' => "v{$id}@x", 'role_id' => 3]);
    }
    DB::table('products')->insert([['id' => 1, 'title' => 'Comprimax', 'showable_name' => 'Comprimax®', 'price' => 30],
        ['id' => 2, 'title' => 'Solo Brillo', 'showable_name' => null, 'price' => 20], ['id' => 3, 'title' => 'DrainBlast', 'showable_name' => null, 'price' => 25],
        ['id' => 4, 'title' => 'Wake Easy', 'showable_name' => null, 'price' => 22]]);
    DB::table('product_profiles')->insert(['product_id' => 1, 'what_it_is' => 'Chaleco que te ayuda a rebajar la barriga', 'benefits' => 'Reduce tallas desde la primera semana',
        'mechanism' => 'Aumenta la sudoración en el abdomen', 'not_this' => 'No es una faja médica', 'key_info' => 'Tallas de la S a la 3XL', 'chat_details' => 'Se lava a mano']);
    DB::table('cities')->insert([['id' => 1, 'name' => 'Caracas'], ['id' => 2, 'name' => 'Valencia']]);
    DB::table('settings')->insert(['key' => 'rate_binance_usd', 'value' => '361.57']);
}

/** Las vendedoras (id → nombre). */
const MDA_VENDEDORAS = [10 => 'Lucía Mendoza', 11 => 'Andrea Salas', 12 => 'Yorgelis Pinto', 13 => 'Mariana Rivas', 14 => 'Daniela Oropeza',
    15 => 'Karla Bermúdez', 16 => 'Rosmary Toro', 17 => 'Génesis Duarte'];

/**
 * Una conversación de prueba: el cliente $id con su pedido $id («#$id»), que terminó en $status hace $daysAgo días, de la
 * vendedora $seller y el producto $product. $messages: [quién, texto, minutos desde el pedido, lo demás]; quién = c (cliente),
 * v (vendedora), auto (plantilla) o sys (sistema). Sin $messages, una conversación que sirve.
 */
function mdaConversacion(int $id, int $seller = 10, ?int $product = 1, string $status = 'Entregado', float $daysAgo = 2, ?array $messages = null, array $client = [], array $order = []): void
{
    $at = now()->subMinutes((int) round($daysAgo * 1440));
    $statusId = (int) DB::table('statuses')->where('description', $status)->value('id');
    DB::table('clients')->insert(array_merge(['id' => $id, 'first_name' => 'Carla', 'last_name' => 'Pérez', 'phone' => '+584141112233',
        'address1' => 'Av. Libertador 45', 'address2' => 'Edificio Lido, piso 7', 'created_at' => $at, 'updated_at' => $at], $client));
    DB::table('orders')->insert(array_merge(['id' => $id, 'name' => "#{$id}", 'status_id' => $statusId, 'client_id' => $id, 'agent_id' => $seller,
        'created_at' => $at, 'updated_at' => $at->copy()->addHours(3)], $order));
    if ($product) {
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product]);
    }
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $statusId, 'created_at' => $at->copy()->addHours(3), 'updated_at' => $at->copy()->addHours(3)]);
    $messages ??= [
        ['c', 'Hola, ¿cuánto cuesta? ¿Y para cuándo me llega?', 0],
        ['auto', null, 2, ['template_name' => 'confirmacion_pedido_comprimax']],
        ['v', 'Hola, soy ' . explode(' ', MDA_VENDEDORAS[$seller] ?? 'Lucía')[0] . '. Te llega hoy mismo y lo pagas al recibir', 10],
        ['c', 'Sí, confirmar pedido', 20],
        ['v', 'Perfecto, te llamo para confirmar la dirección', 30],
        ['sys', "Orden {$status}", 180],
    ];
    foreach ($messages as $m) {
        [$who, $body, $minutes] = $m;
        DB::table('whatsapp_messages')->insert([
            'client_id' => $id, 'order_id' => $id, 'body' => $body, 'is_from_client' => $who === 'c',
            'message_type' => ['c' => WhatsappMessage::TYPE_INCOMING, 'v' => WhatsappMessage::TYPE_AGENT, 'auto' => WhatsappMessage::TYPE_AUTOMATED, 'sys' => WhatsappMessage::TYPE_SYSTEM][$who],
            'created_at' => $at->copy()->addMinutes($minutes), 'updated_at' => $at->copy()->addMinutes($minutes),
        ] + ($m[3] ?? []));
    }
}

/** La IA de mentira: contesta según el formato que le piden (la de cada conversación o la de juntar). */
function mdaIa(?array $one = null, ?array $all = null, int $tokensIn = 100, int $tokensOut = 20): void
{
    config(['services.openai.key' => 'sk-prueba']);
    $one ??= ['preguntas' => [['tema' => '¿Cuándo llega?', 'como_lo_dice' => '¿para cuándo me llega?', 'respuesta' => 'Hoy mismo', 'en_ficha' => true]],
        'objeciones' => [], 'cierre' => 'Confirmó la dirección', 'llamada' => 'Llamó para confirmar la dirección'];
    $all ??= ['temas' => [['tipo' => 'pregunta', 'general' => true, 'tema' => '¿Cuándo llega?', 'como_lo_dice' => '«¿para cuándo me llega?»',
        'respuesta' => 'Te llega hoy mismo, dentro de nuestro horario.', 'fuera_de_ficha' => false, 'conversaciones' => ['C1', 'C2']]]];
    $reply = fn (array $data) => Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($data)]]]],
        'usage' => ['input_tokens' => $tokensIn, 'output_tokens' => $tokensOut]]);
    Http::fake(['api.openai.com/*' => fn (\Illuminate\Http\Client\Request $r) => $reply(($r['text']['format']['name'] ?? '') === 'manual_atencion' ? $all : $one)]);
}

/** Todo lo que se mandó a OpenAI (de mentira), en un texto. */
function mdaEnviado(): string
{
    return collect(Http::recorded())->map(fn ($p) => json_encode($p[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->implode("\n");
}

/** Corre la lectura como el botón, sin la pantalla: la muestra, la lectura y sus pasos (la fila corre al momento en las pruebas). */
function mdaLeer(bool $example = false): \App\Models\AttentionManualRun
{
    $sample = app(\App\Services\Attention\ConversationSample::class)->pick(\App\Services\Attention\ConversationSample::alreadyRead());
    $run = \App\Models\AttentionManualRun::create(['status' => 'queued', 'example' => $example, 'wanted' => count($sample), 'sample' => $sample, 'client_ids' => []]);
    \App\Jobs\ReadAttentionConversations::dispatch($run->id);

    return $run->fresh();
}

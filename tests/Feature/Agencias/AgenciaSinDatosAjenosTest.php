<?php

use App\Events\OrderUpdated;
use App\Events\OrderUpdatedForAgency;
use App\Models\CustodyCase;
use App\Models\InventoryTransfer;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Agencies\AgencyPrivacy;
use App\Services\Finance\InventoryPurchases;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\CustodyStatement;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Receipts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .266 «La agencia no ve nada de otras agencias ni de los proveedores» (dueño, 17/12/2026: «las agencias no deben poder ver
// ningún dato de otra agencia con la que nosotros trabajemos… ningún tipo de nombre, ningún tipo de dato que les dé a ellos el
// indicio de poder averiguar con quién nosotros trabajamos» y «tampoco pueden tener ningún tipo de nombre ni de información
// sobre mis proveedores»; aprobó las recomendadas de guias/trabajo/PLAN-AGENCIA-SIN-DATOS-AJENOS.md).
//
// Arma una agencia propia («Propia Express», la que mira) y otra ajena («Zeta Fantasma Logistica»), cada una con su bodega,
// teléfono y correo únicos; un proveedor con nombre único; traslados en los dos sentidos (uno que llega y otro que sale y la
// ajena contó y firmó), uno cancelado con sus motivos, una compra sin nota y otra que espera el conteo; un faltante de traslado
// decidido «Se quedó en el origen» con nota; un conteo con faltante cuya explicación nombra a la ajena; un pedido que la ajena
// movió; un pedido en «Sin Stock» con stock en la ajena y en el principal; y una ciudad y una provincia de la ajena.
// Como la agencia propia llama todas las direcciones del punto 3 de la ficha (y el texto del PDF del justificante) y falla si
// aparece cualquier dato ajeno; como Admin, las mismas SÍ los traen (para que la prueba no pase por estar vacía). Prueba el
// aviso en vivo y lista las direcciones GET que la agencia puede llamar: una nueva sin revisar hace fallar la prueba.
// En la base en memoria (no toca la base local).

const SDA_AJENA = 'Zeta Fantasma Logistica';
const SDA_PRINCIPAL = 'Almacén Principal Bastion';
const SDA_PROVEEDOR = 'Proveedora Quimera CA';

/** Lo ajeno que nunca le llega a la agencia propia: de la otra agencia, de su bodega, del principal y del proveedor. */
const SDA_DATOS_AJENOS = [
    'Zeta Fantasma', 'zeta.fantasma', '584149998877', 'Calle Fantasma', 'AG-ZETA', 'Galpon Zeta', 'maps.zeta', // la otra agencia y su bodega
    'Bastion', 'MAIN-BAS', // el Almacén Principal (también es «Almacén de Nuviora» para ella)
    'Quimera', '582129990000', 'ventas@quimera', 'Nota secreta del proveedor', // el proveedor
    'Van para Propia desde', 'Sale hacia Zeta', 'no recibe hoy', 'Lo recibí yo porque', 'Nota del dueño sobre el faltante', // notas libres del dueño
];

/** El texto de una respuesta, sin escapar los acentos (si no, la «é» de «Almacén» viaja escapada y la búsqueda no la ve). */
function ajenosTexto($res): string
{
    return json_encode($res->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function sinAjenos(string $texto, string $donde): void
{
    foreach (SDA_DATOS_AJENOS as $dato) {
        expect(mb_stripos($texto, $dato))->toBeFalse("«{$dato}» le llegó a la agencia en {$donde}");
    }
}

/**
 * El número de cuenta de la ajena (5) y los de las bodegas que no son suyas (1 el principal, 3 la ajena) tampoco viajan: ni en
 * un campo de cuenta (user_id, agency_id, created_by…), ni en uno de bodega (warehouse_id, from_warehouse_id…), ni como el id
 * de una bodega.
 */
function sinCuentaAjena($valor, string $donde, ?string $clave = null): void
{
    if (!is_array($valor)) {
        return;
    }
    foreach ($valor as $k => $v) {
        $k = (string) $k;
        if (!is_array($v) && is_numeric($v)) {
            $cuenta = in_array($k, ['user_id', 'agency_id', 'agency_user_id', 'deliverer_id', 'signed_by', 'answered_by', 'confirmed_by'], true) || str_ends_with($k, '_by');
            $bodega = str_ends_with($k, 'warehouse_id') || ($k === 'id' && $clave !== null && str_ends_with($clave, 'warehouse'));
            expect($cuenta && (int) $v === 5)->toBeFalse("la cuenta de la otra agencia viajó en {$donde} ({$k})")
                ->and($bodega && in_array((int) $v, [1, 3], true))->toBeFalse("una bodega ajena viajó en {$donde} ({$k} = {$v})");
        }
        sinCuentaAjena($v, $donde, is_int($k) ? $clave : $k);
    }
}

function conAjenos(string $texto, array $datos, string $donde): void
{
    foreach ($datos as $dato) {
        expect(mb_stripos($texto, $dato))->not->toBeFalse("al Admin le falta «{$dato}» en {$donde}");
    }
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-17 10:00:00');
    PedidosBase::esquema();
    Http::preventStrayRequests();
    Http::fake(['n8n.prueba/*' => Http::response(['ok' => true], 200)]);
    Notification::fake();
    config(['broadcasting.default' => 'null']);

    // Lo que leen el inventario, las recepciones, el justificante, los proveedores y las ciudades (como RecepcionCiegaTest)
    Schema::table('users', fn ($t) => [$t->boolean('can_handle_no_stock')->default(false), $t->unsignedBigInteger('agency_id')->nullable()]);
    Schema::table('products', fn ($t) => [$t->string('sku')->nullable(), $t->decimal('price', 10, 2)->default(0), $t->decimal('cost_usd', 10, 2)->nullable(),
        $t->string('image')->nullable()]);
    Schema::table('product_variants', fn ($t) => [$t->string('key')->nullable()]);
    Schema::table('order_products', fn ($t) => [$t->string('size')->nullable(), $t->boolean('is_upsell')->default(false), $t->unsignedBigInteger('upsell_user_id')->nullable()]);
    Schema::table('warehouses', fn ($t) => [$t->unsignedBigInteger('warehouse_type_id')->default(1), $t->string('code')->nullable(), $t->string('location')->nullable(),
        $t->text('description')->nullable(), $t->text('maps_url')->nullable()]);
    Schema::table('logistics_orders', fn ($t) => [$t->unsignedBigInteger('rider_id')->nullable(), $t->unsignedBigInteger('pickup_rider_id')->nullable(),
        $t->timestamp('departed_at')->nullable()]);
    Schema::create('warehouse_types', fn ($t) => [$t->id(), $t->string('code'), $t->string('name')->nullable(), $t->timestamps()]);
    Schema::create('provinces', fn ($t) => [$t->id(), $t->string('name'), $t->decimal('delivery_cost_usd', 8, 2)->nullable(),
        $t->unsignedBigInteger('agency_id')->nullable(), $t->timestamps()]);
    Schema::create('suppliers', fn ($t) => [$t->id(), $t->string('name'), $t->string('contact_name')->nullable(), $t->string('phone')->nullable(),
        $t->string('email')->nullable(), $t->text('address')->nullable(), $t->string('currency', 5)->default('USD'), $t->integer('default_lead_time_days')->default(7),
        $t->text('notes')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamp('created_at')->nullable()]);
    Schema::create('inventory_transfers', fn ($t) => [$t->id(), $t->unsignedBigInteger('from_warehouse_id'), $t->unsignedBigInteger('to_warehouse_id'),
        $t->string('status')->default('pending'), $t->unsignedBigInteger('purchase_id')->nullable(), $t->string('notes', 500)->nullable(),
        $t->timestamp('dispatched_at')->nullable(), $t->unsignedBigInteger('dispatched_by')->nullable(), $t->timestamp('received_at')->nullable(),
        $t->unsignedBigInteger('received_by')->nullable(), $t->timestamp('cancelled_at')->nullable(), $t->unsignedBigInteger('cancelled_by')->nullable(),
        $t->string('cancel_reason', 500)->nullable(), $t->unsignedBigInteger('created_by')->nullable(), $t->timestamps()]);
    Schema::create('inventory_transfer_lines', fn ($t) => [$t->id(), $t->unsignedBigInteger('transfer_id'), $t->unsignedBigInteger('product_id'),
        $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('quantity'), $t->unsignedBigInteger('dispatch_movement_id')->nullable(),
        $t->unsignedBigInteger('receive_movement_id')->nullable(), $t->timestamps()]);
    Schema::create('inventory_purchases', fn ($t) => [$t->id(), $t->unsignedBigInteger('supplier_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('warehouse_id'),
        $t->integer('quantity'), $t->decimal('total_amount', 14, 2), $t->string('currency', 5), $t->decimal('rate', 14, 4)->default(1), $t->decimal('total_usd', 14, 2),
        $t->decimal('unit_cost_usd', 14, 4), $t->string('payment_type', 10)->nullable(), $t->timestamp('purchased_at')->nullable(), $t->date('due_date')->nullable(),
        $t->string('terms', 500)->nullable(), $t->string('receipt_path')->nullable(), $t->text('notes')->nullable(), $t->unsignedBigInteger('created_by')->nullable(),
        $t->string('status', 20)->default('received'), $t->date('expected_at')->nullable(), $t->timestamp('received_at')->nullable(), $t->integer('expected_quantity')->nullable(),
        $t->decimal('expected_total_amount', 14, 2)->nullable(), $t->json('expected_variants')->nullable(), $t->timestamp('cancelled_at')->nullable(),
        $t->unsignedBigInteger('cancelled_by')->nullable(), $t->string('cancel_reason', 500)->nullable(), $t->timestamps()]);
    Schema::create('accounts_payable', fn ($t) => [$t->id(), $t->string('payee_type', 20), $t->unsignedBigInteger('supplier_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->string('payee_name')->nullable(), $t->string('source_type', 30)->nullable(), $t->unsignedBigInteger('source_id')->nullable(), $t->string('description'),
        $t->string('currency', 5), $t->decimal('amount', 14, 2), $t->decimal('rate', 14, 4)->default(1), $t->decimal('amount_usd', 14, 2), $t->decimal('paid_amount', 14, 2)->default(0),
        $t->decimal('paid_usd', 14, 2)->default(0), $t->date('issued_at'), $t->date('due_date')->nullable(), $t->string('terms', 500)->nullable(),
        $t->unsignedBigInteger('created_by')->nullable(), $t->timestamps()]);
    Schema::create('financial_audit_logs', fn ($t) => [$t->id(), $t->string('action', 40), $t->string('subject_type', 40), $t->unsignedBigInteger('subject_id')->nullable(),
        $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamp('created_at')->nullable()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->date('period_start'), $t->date('period_end'),
        $t->string('status', 24)->default('pendiente_archivo'), $t->decimal('final_approved_total', 12, 2)->nullable(), $t->timestamps()]);
    // lo que también lee la ventana del pedido (show), como AgenciaSinFichaDeVendedoraTest
    Schema::create('storefront_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('extra_product_id')->nullable(),
        $t->string('payment')->nullable(), $t->string('confirm_status')->nullable(), $t->timestamp('confirm_sent_at')->nullable(), $t->timestamps()]);
    Schema::create('order_delivery_reviews', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->timestamps()]);
    Schema::create('order_location_reviews', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->timestamps()]);
    Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path'), $t->string('original_name')->nullable(),
        $t->string('file_sha256')->nullable(), $t->string('image_dhash')->nullable(), $t->timestamps()]);
    Schema::create('receipt_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('payment_receipt_id')->nullable(), $t->unsignedBigInteger('order_id'),
        $t->string('status')->default('pending'), $t->timestamps()]);
    (require database_path('migrations/2026_09_28_120000_create_order_refunds_table.php'))->up();
    (require database_path('migrations/2026_12_15_230000_add_return_reasons.php'))->up();
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up(); // .202
    (require database_path('migrations/2026_12_05_230000_add_signed_receipts.php'))->up();        // .204
    (require database_path('migrations/2026_12_16_120100_add_landed_costs_and_supplier_measures.php'))->up();
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up();        // .205
    (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();      // .206
    (require database_path('migrations/2026_12_05_235900_create_custody_learning.php'))->up();    // .208
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up(); // .224 (ahora también custody_cases)
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_070820_create_shelf_checks_table.php'))->up();
    Schema::table('custody_cases', fn ($t) => $t->text('explanation')->nullable()); // .207: el faltante en palabras (de la IA, para el dueño)

    // Las cuentas: el dueño, la agencia propia (la que mira), la ajena, una vendedora y un repartidor
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->propia = PedidosBase::rol('Agencia', 'Propia Express', 4);
    $this->ajena = PedidosBase::rol('Agencia', SDA_AJENA, 5);
    $this->vendedora = PedidosBase::rol('Vendedor', 'Valeria', 31);
    $this->repartidor = PedidosBase::rol('Repartidor', 'Ramón', 41);
    DB::table('users')->where('id', 4)->update(['phone' => '+584140000004', 'email' => 'propia.express@prueba.test', 'can_handle_no_stock' => true]);
    DB::table('users')->where('id', 5)->update(['phone' => '+584149998877', 'email' => 'zeta.fantasma@prueba.test', 'address' => 'Calle Fantasma 77']);
    $this->propia = User::find(4); // con su «Sin Stock» encendido
    // Una ciudad y una provincia de cada agencia
    DB::table('cities')->insert([['id' => 1, 'name' => 'Villa Propia', 'agency_id' => 4], ['id' => 2, 'name' => 'Villa Lejana', 'agency_id' => 5]]);
    DB::table('provinces')->insert([['id' => 1, 'name' => 'Provincia Propia', 'agency_id' => 4], ['id' => 2, 'name' => 'Provincia Lejana', 'agency_id' => 5]]);
    // Las bodegas: el principal, la de la propia, la de la ajena (con su ficha) y la de tránsito
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 2, 'code' => 'AGENCY'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-BAS', 'name' => SDA_PRINCIPAL, 'is_main' => true, 'user_id' => null, 'city_id' => null, 'location' => null, 'maps_url' => null],
        ['id' => 2, 'warehouse_type_id' => 2, 'code' => 'AG-PROPIA', 'name' => 'Bodega Agencia: Propia Express', 'is_main' => false, 'user_id' => 4, 'city_id' => 1,
            'location' => 'Local propio', 'maps_url' => null],
        ['id' => 3, 'warehouse_type_id' => 2, 'code' => 'AG-ZETA', 'name' => 'Bodega Agencia: ' . SDA_AJENA, 'is_main' => false, 'user_id' => 5, 'city_id' => 2,
            'location' => 'Galpon Zeta 9', 'maps_url' => 'https://maps.zeta/9'],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'user_id' => null, 'city_id' => null,
            'location' => null, 'maps_url' => null],
    ]);
    DB::table('warehouses')->where('id', 9)->update(['is_active' => false]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('suppliers')->insert(['id' => 1, 'name' => SDA_PROVEEDOR, 'contact_name' => 'Quimera Contacto', 'phone' => '+582129990000',
        'email' => 'ventas@quimera.test', 'notes' => 'Nota secreta del proveedor']);
    // Los productos: Comprimax (en las tres bodegas), Wake Easy (en el principal y en la ajena: la propia no tiene) y la tabla
    // Push Up (lo que va en camino a la propia: mientras no lo cuente, sus movimientos no se ven, S10 «a ciegas»)
    DB::table('products')->insert([['id' => 50, 'name' => 'Comprimax', 'title' => 'Comprimax', 'price' => 30], ['id' => 70, 'name' => 'Wake Easy', 'title' => 'Wake Easy', 'price' => 25],
        ['id' => 80, 'name' => 'Tabla Push Up', 'title' => 'Tabla Push Up', 'price' => 35]]);
    DB::table('inventories')->insert([
        ['warehouse_id' => 1, 'product_id' => 50, 'quantity' => 30], ['warehouse_id' => 1, 'product_id' => 70, 'quantity' => 12],
        ['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20],
        ['warehouse_id' => 3, 'product_id' => 50, 'quantity' => 40], ['warehouse_id' => 3, 'product_id' => 70, 'quantity' => 15], ['warehouse_id' => 3, 'product_id' => 80, 'quantity' => 9],
    ]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'from_warehouse_id' => null, 'to_warehouse_id' => 1, 'quantity' => 30, 'movement_type' => 'in', 'reference_type' => 'Manual', 'user_id' => null, 'notes' => null, 'created_at' => now()->subDays(60)],
        ['product_id' => 50, 'from_warehouse_id' => null, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'user_id' => null, 'notes' => null, 'created_at' => now()->subDays(60)],
        ['product_id' => 50, 'from_warehouse_id' => null, 'to_warehouse_id' => 3, 'quantity' => 40, 'movement_type' => 'in', 'reference_type' => 'Manual', 'user_id' => null, 'notes' => null, 'created_at' => now()->subDays(60)],
        ['product_id' => 80, 'from_warehouse_id' => null, 'to_warehouse_id' => 3, 'quantity' => 9, 'movement_type' => 'in', 'reference_type' => 'Manual', 'user_id' => null, 'notes' => null, 'created_at' => now()->subDays(60)],
        // dos traslados viejos hechos a mano (de antes de la .200, sin número): uno desde el principal con una nota cualquiera
        // y otro hacia la ajena cuya nota la nombra (esa nota no le llega)
        ['product_id' => 50, 'from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'quantity' => 2, 'movement_type' => 'transfer', 'reference_type' => null, 'user_id' => 1,
            'notes' => 'Reposición de la semana', 'created_at' => now()->subDays(50)],
        ['product_id' => 50, 'from_warehouse_id' => 2, 'to_warehouse_id' => 3, 'quantity' => 2, 'movement_type' => 'transfer', 'reference_type' => null, 'user_id' => 1,
            'notes' => 'Traslado viejo a mano para ' . SDA_AJENA, 'created_at' => now()->subDays(49)],
    ]);
    Setting::set(PuntoCero::SETTING, '');
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));

    Sanctum::actingAs($this->admin);
    $transfers = app(InventoryTransfers::class);

    // Una compra sin nota que ya entró a la bodega propia (antes de encender su recepción a ciegas): su movimiento dice «Compra a <proveedor>»
    $this->compraRecibida = app(InventoryPurchases::class)->create(['product_id' => 50, 'warehouse_id' => 2, 'quantity' => 10,
        'supplier_id' => 1, 'total_amount' => 70, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
    // Un movimiento a mano en la bodega propia que hizo la cuenta de la ajena (de antes de la .200)
    DB::table('inventory_movements')->insert(['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 1, 'movement_type' => 'in', 'user_id' => 5,
        'notes' => 'Ajuste de conteo', 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);
    // Revisión: dos movimientos a mano en la bodega propia, dentro de la ventana del conteo (7), cuya nota nombra a la ajena (una
    // salida y un traslado viejo sin número): ni el «Historial» ni el justificante del conteo (ni su PDF) le traen esa nota
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'from_warehouse_id' => 2, 'to_warehouse_id' => null, 'quantity' => 1, 'movement_type' => 'out', 'user_id' => 1,
            'notes' => 'Se la presté a ' . SDA_AJENA, 'created_at' => now()->subDays(5), 'updated_at' => now()->subDays(5)],
        ['product_id' => 50, 'from_warehouse_id' => 3, 'to_warehouse_id' => 2, 'quantity' => 1, 'movement_type' => 'transfer', 'user_id' => 1,
            'notes' => 'Traslado a mano desde ' . SDA_AJENA, 'created_at' => now()->subDays(4), 'updated_at' => now()->subDays(4)],
    ]);

    // Las dos agencias cuentan y firman lo que les llega
    app(Receipts::class)->setSwitch(4, true);
    app(Receipts::class)->setSwitch(5, true);
    Carbon::setTestNow('2026-12-17 10:05:00');

    // 1. De la ajena a la propia, en camino: espera el conteo de la propia («Mercancía en camino»)
    $this->llega = $transfers->create(3, 2, [['product_id' => 80, 'variant_id' => null, 'quantity' => 6]], 'Van para Propia desde Zeta Fantasma');
    // 2. De la propia a la ajena: salió y la ajena lo contó y lo firmó (su movimiento decía «Sale hacia Bodega Agencia: Zeta…»)
    $this->sale = $transfers->create(2, 3, [['product_id' => 50, 'variant_id' => null, 'quantity' => 4]], 'Sale hacia Zeta para reponer');
    app(Receipts::class)->countTransfer($this->sale, [['product_id' => 50, 'variant_id' => null, 'quantity' => 4]], 5, '10.0.0.5');
    // 3. De la ajena a la propia, llegó corto: la propia contó 3 de 5 y el dueño decidió «Se quedó en el origen», con nota
    $this->corto = $transfers->create(3, 2, [['product_id' => 50, 'variant_id' => null, 'quantity' => 5]]);
    app(Receipts::class)->countTransfer($this->corto, [['product_id' => 50, 'variant_id' => null, 'quantity' => 3]], 4, '10.0.0.4');
    $this->faltante = CustodyCase::where('transfer_id', $this->corto->id)->firstOrFail();
    Carbon::setTestNow('2026-12-17 10:10:00');
    expect(app(CustodyCases::class)->decide($this->faltante, 'origin', 1, 'Nota del dueño sobre el faltante: Zeta Fantasma se lo quedó')['ok'])->toBeTrue();
    // 4. Uno cancelado y otro recibido por la agencia, con sus motivos (los dos nombran a la ajena)
    $this->cancelado = InventoryTransfer::forceCreate(['from_warehouse_id' => 2, 'to_warehouse_id' => 3, 'status' => InventoryTransfer::CANCELLED,
        'notes' => 'Sale hacia Zeta otra vez', 'cancelled_at' => now(), 'cancel_reason' => 'Zeta Fantasma no recibe hoy', 'created_by' => 1]);
    $this->porElla = InventoryTransfer::forceCreate(['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'status' => InventoryTransfer::RECEIVED,
        'received_at' => now(), 'received_on_behalf_reason' => 'Lo recibí yo porque Zeta Fantasma avisó', 'created_by' => 1]);
    // 5. Una compra hacia la propia que espera su conteo («Mercancía en camino»)
    $this->compraEnCamino = app(InventoryPurchases::class)->create(['product_id' => 80, 'warehouse_id' => 2, 'quantity' => 8,
        'supplier_id' => 1, 'total_amount' => 56, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);

    // 5b. Otra compra hacia la propia que no cuadró (la factura dice 10 y contó 8): el dueño decidió con una nota que nombra al proveedor
    $noCuadra = app(InventoryPurchases::class)->create(['product_id' => 50, 'warehouse_id' => 2, 'quantity' => 10,
        'supplier_id' => 1, 'total_amount' => 70, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
    app(Receipts::class)->countPurchase($noCuadra, [['product_id' => 50, 'variant_id' => null, 'quantity' => 8]], 4, '10.0.0.4');
    $this->compraCorta = CustodyCase::where('purchase_id', $noCuadra->id)->firstOrFail();
    expect(app(CustodyCases::class)->decide($this->compraCorta, 'counted', 1, 'Quimera reconoce que mandó de menos')['ok'])->toBeTrue();

    // 6. Un pedido de la propia que la ajena movió antes (el historial de su pieza dice quién lo pasó a cada estado)
    $movido = PedidosBase::pedidoEn('Rechazado', ['id' => 702, 'name' => '#702', 'agency_id' => 4, 'agent_id' => 31, 'warehouse_id' => 2]);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 702, 'from_status_id' => PedidosBase::estado('Asignar a agencia'),
        'to_status_id' => PedidosBase::estado('En ruta'), 'user_id' => 5, 'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)]);
    $this->devolucion = CustodyCase::forceCreate(['kind' => 'return', 'order_id' => $movido->id, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50,
        'quantity' => 1, 'status' => 'charged', 'why' => 'Rechazado en la puerta', 'left_at' => now()->subHours(3),
        'events' => [['at' => now()->subHour()->format('Y-m-d H:i:s'), 'by' => 1, 'kind' => 'decided', 'text' => 'El dueño: se descuenta. Tampoco está en ' . SDA_AJENA]]]);

    // 7. Un conteo de la propia con faltante: la explicación de la IA (para el dueño) nombra a la ajena
    $count = DB::table('stock_counts')->insertGetId(['warehouse_id' => 2, 'agency_id' => 4, 'kind' => 'weekly', 'status' => 'accepted',
        'submitted_at' => now(), 'signed_by' => 4, 'created_at' => now(), 'updated_at' => now()]);
    $expected = (int) DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->value('quantity');
    $this->conteo = CustodyCase::forceCreate(['kind' => 'count_short', 'order_id' => 0, 'count_id' => $count, 'warehouse_id' => 2, 'agency_id' => 4,
        'product_id' => 50, 'quantity' => 1, 'status' => 'missing', 'why' => 'Faltó en el conteo', 'left_at' => now(), 'events' => [],
        'explanation' => 'Falta 1 Comprimax: el último traslado lo contó ' . SDA_AJENA . ' y no cuadra.']);
    DB::table('stock_count_lines')->insert(['count_id' => $count, 'product_id' => 50, 'expected' => $expected, 'counted' => $expected - 1,
        'final' => $expected - 1, 'diff' => -1, 'outcome' => 'short', 'case_id' => $this->conteo->id]);
    DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['verified_at' => now()->subDays(10), 'verified_source' => 'count']);

    // 8. Un pedido de la propia en «Sin Stock»: Wake Easy hay en el principal y en la ajena (en Villa Lejana), no en la propia
    $this->sinStock = PedidosBase::pedidoEn('Sin Stock', ['id' => 701, 'name' => '#701', 'agency_id' => 4, 'agent_id' => 31, 'warehouse_id' => 2, 'city_id' => 1]);
    DB::table('order_products')->insert(['order_id' => 701, 'product_id' => 70, 'quantity' => 2, 'title' => 'Wake Easy', 'price' => 25]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Las direcciones del punto 3 de la ficha que responden lo mismo a la agencia y al dueño, con su texto. */
function ajenosRespuestas($test): array
{
    $out = [];
    foreach (['/api/inventory-transfers?status=all', '/api/inventory-transfers', '/api/inventory-movements?per_page=100',
        "/api/custody/cases/{$test->faltante->id}/statement", "/api/custody/cases/{$test->devolucion->id}/statement",
        "/api/custody/cases/{$test->conteo->id}/statement", "/api/custody/cases/{$test->compraCorta->id}/statement", '/api/orders/701', '/api/orders?status=' . rawurlencode('Sin Stock'),
        '/api/kanban-data', '/api/cities', '/api/cities/2', '/api/provinces', '/api/products?paginate=false'] as $url) {
        $res = $test->getJson($url);
        expect($res->status())->toBe(200, "{$url} respondió {$res->status()}: " . mb_substr($res->getContent(), 0, 300));
        $out[$url] = $res;
    }

    return $out;
}

describe('como la agencia propia', function () {
    beforeEach(fn () => Sanctum::actingAs($this->propia));

    it('ninguna dirección de su pantalla le trae un dato de la otra agencia, del principal ni del proveedor', function () {
        foreach (ajenosRespuestas($this) as $url => $res) {
            sinAjenos(ajenosTexto($res), $url);
            sinCuentaAjena($res->json(), $url);
        }
    });

    it('«Mercancía en camino» y la barra: traslados y compras dicen que lo manda Nuviora, con su número', function () {
        $recibe = $this->getJson('/api/custody/receipts')->assertOk();
        $barra = $this->getJson('/api/custody/rider-bar')->assertOk();
        sinAjenos(ajenosTexto($recibe), 'Por recibir');
        sinAjenos(ajenosTexto($barra), 'la barra');
        sinCuentaAjena($recibe->json(), 'Por recibir');
        sinCuentaAjena($barra->json(), 'la barra');

        $porContar = collect($recibe->json('data'))->keyBy('label');
        expect($porContar->keys()->all())->toEqualCanonicalizing(["Traslado #{$this->llega->id}", "Compra #{$this->compraEnCamino->id}"])
            ->and($porContar->pluck('from')->unique()->values()->all())->toBe(['Nuviora']);
        $enLaBarra = collect($barra->json('data.receipts.items') ?? $barra->json('receipts.items'))->pluck('from', 'label');
        expect($enLaBarra->all())->toBe(["Traslado #{$this->llega->id}" => 'Nuviora', "Compra #{$this->compraEnCamino->id}" => 'Nuviora']);
    });

    it('«En camino»: lo que no es suyo es «Almacén de Nuviora», sin id, sin notas, sin quién lo creó ni motivos', function () {
        // el que reparte una compra: la agencia sabe que espera (waiting_purchase), pero no el número ni el estado de la compra
        $this->llega->forceFill(['purchase_id' => $this->compraEnCamino->id])->save();
        $filas = collect($this->getJson('/api/inventory-transfers?status=all')->assertOk()->json('transfers'))->keyBy('id');
        expect($filas[$this->llega->id]['waiting_purchase'])->toBeTrue()
            ->and($filas[$this->llega->id]['purchase_id'])->toBeNull()->and($filas[$this->llega->id]['purchase_status'])->toBeNull();
        Sanctum::actingAs($this->admin);
        $delAdmin = collect($this->getJson('/api/inventory-transfers?status=all')->assertOk()->json('transfers'))->keyBy('id');
        expect($delAdmin[$this->llega->id]['purchase_id'])->toBe($this->compraEnCamino->id)->and($delAdmin[$this->llega->id]['purchase_status'])->not->toBeNull();
        Sanctum::actingAs($this->propia);

        expect($filas->keys()->sort()->values()->all())->toBe(collect([$this->llega->id, $this->sale->id, $this->corto->id, $this->cancelado->id, $this->porElla->id])->sort()->values()->all());
        $llega = $filas[$this->llega->id];
        expect($llega['from_warehouse'])->toBe('Almacén de Nuviora')->and($llega['from_warehouse_id'])->toBeNull()
            ->and($llega['to_warehouse'])->toBe('Bodega Agencia: Propia Express')->and($llega['to_warehouse_id'])->toBe(2);
        expect($filas[$this->sale->id]['to_warehouse'])->toBe('Almacén de Nuviora')
            ->and($filas[$this->porElla->id]['from_warehouse'])->toBe('Almacén de Nuviora'); // el principal tampoco se distingue
        foreach ($filas as $fila) {
            expect($fila['notes'])->toBeNull()->and($fila['created_by'])->toBeNull()->and($fila['cancel_reason'])->toBeNull()
                ->and($fila['received_on_behalf_reason'])->toBeNull();
        }
        // Revisión: filtrar por una bodega que no es suya responde lo mismo sea cual sea (el principal, la de la otra agencia o una
        // que no existe): así no distingue de dónde sale cada envío. Por la suya, filtra como siempre
        $porBodega = fn ($id) => collect($this->getJson("/api/inventory-transfers?status=all&warehouse_id={$id}")->assertOk()->json('transfers'))->pluck('id')->all();
        expect($porBodega(1))->toBe([])->and($porBodega(3))->toBe([])->and($porBodega(9))->toBe([])->and($porBodega(99))->toBe([])
            ->and($porBodega(2))->toBe($filas->keys()->all());
    });

    it('«Historial»: Desde / Hacia con su bodega, «En tránsito» o «Almacén de Nuviora»; notas con el número; otra agencia es «Nuviora»', function () {
        $filas = collect($this->getJson('/api/inventory-movements?per_page=100')->assertOk()->json('data.data'));

        expect($filas)->not->toBeEmpty();
        $nombres = $filas->flatMap(fn ($m) => [$m['from_warehouse']['name'] ?? null, $m['to_warehouse']['name'] ?? null])->filter()->unique()->sort()->values()->all();
        expect($nombres)->toBe(['Almacén de Nuviora', 'Bodega Agencia: Propia Express', 'En tránsito']);
        foreach ($filas as $m) {
            foreach (['from', 'to'] as $end) {
                expect(in_array($m["{$end}_warehouse_id"], [null, 2, 9], true))->toBeTrue('un id de otra bodega viajó: ' . json_encode($m));
                if ($m["{$end}_warehouse"] !== null) {
                    expect(array_keys($m["{$end}_warehouse"]))->toBe(['id', 'name']); // sin código, ubicación, mapa ni coordenadas
                }
            }
            if ($m['user'] !== null) {
                expect(array_keys($m['user']))->toBe(['id', 'names']);
            }
        }
        $notas = $filas->pluck('notes')->filter()->values()->all();
        expect($notas)->toContain("Traslado #{$this->sale->id}")->toContain("Traslado #{$this->corto->id}")
            ->toContain("Compra #{$this->compraRecibida->id}")->toContain('Ajuste de conteo')->toContain('Reposición de la semana'); // lo de a mano, igual
        expect($filas->firstWhere('notes', 'Ajuste de conteo')['user'])->toBe(['id' => null, 'names' => 'Nuviora'])
            ->and($filas->firstWhere('notes', 'Reposición de la semana')['from_warehouse'])->toBe(['id' => null, 'name' => 'Almacén de Nuviora'])
            ->and($filas->firstWhere('notes', 'Reposición de la semana')['user'])->toBe(['id' => 1, 'names' => 'Dueño']);
        $viejo = $filas->first(fn ($m) => $m['movement_type'] === 'transfer' && $m['reference_type'] === null && $m['from_warehouse_id'] === 2);
        expect($viejo['notes'])->toBeNull()->and($viejo['to_warehouse'])->toBe(['id' => null, 'name' => 'Almacén de Nuviora']);
        expect($filas->pluck('product_id')->unique()->all())->not->toContain(80); // lo que tiene por contar, a ciegas (como antes)
        // Revisión: filtrar por una bodega que no es suya responde lo mismo sea cual sea; por la suya, filtra como siempre
        $porBodega = fn ($id) => collect($this->getJson("/api/inventory-movements?per_page=100&warehouse_id={$id}")->assertOk()->json('data.data'))->pluck('id')->all();
        expect($porBodega(1))->toBe([])->and($porBodega(3))->toBe([])->and($porBodega(9))->toBe([])->and($porBodega(99))->toBe([])
            ->and($porBodega(2))->toBe($filas->pluck('id')->all());

        // Al abrir uno, lo mismo
        foreach ($filas as $m) {
            sinAjenos(ajenosTexto($this->getJson("/api/inventory-movements/{$m['id']}")->assertOk()), "el movimiento {$m['id']}");
        }
    });

    it('el justificante y su PDF: sin «desde <bodega>», «el almacén de origen» y sin la nota del dueño; otra agencia es «Nuviora»', function () {
        $s = $this->getJson("/api/custody/cases/{$this->faltante->id}/statement")->assertOk()->json('data');
        expect($s['why'])->toBe("Traslado #{$this->corto->id}: la agencia contó 3 de 5");
        $historia = collect($s['history'])->pluck('text')->all();
        expect($historia)->toContain("Traslado #{$this->corto->id}: la agencia contó 3 de 5. Comprimax: lo decide el dueño.")
            ->toContain('El dueño: se quedó en el origen (2), vuelve a la venta en el almacén de origen.');

        $movido = collect($this->getJson("/api/custody/cases/{$this->devolucion->id}/statement")->assertOk()->json('data.history'))->pluck('text')->implode(' | ');
        expect($movido)->toContain('El pedido pasó a «En ruta» (Nuviora).')
            ->toContain('El dueño decidió qué hacer con esta pieza.'); // el texto guardado nombraba a la otra agencia

        $compra = collect($this->getJson("/api/custody/cases/{$this->compraCorta->id}/statement")->assertOk()->json('data.history'))->pluck('text')->all();
        expect($compra)->toContain('El dueño: entra lo que contó la agencia (8), al mismo precio por pieza; la deuda queda por lo que llegó.'); // sin su nota

        $conteo = $this->getJson("/api/custody/cases/{$this->conteo->id}/statement")->assertOk()->json('data');
        expect(collect($conteo['lines'])->pluck('text')->implode(' | '))->toContain("Salió: traslado #{$this->sale->id}, contado y firmado por Nuviora")
            ->and($conteo['explanation'])->toStartWith('Faltan 1 de Comprimax en Propia Express'); // la de los números
        // lo que se movió a mano en su bodega sale con quién lo hizo; la nota que nombra a la otra agencia, no (como en el «Historial»)
        expect(collect($conteo['lines'])->pluck('text')->all())->toContain('Salida a mano (Dueño)')->toContain('Entrada a mano (Dueño)')
            ->toContain('Entrada a mano (Nuviora): Ajuste de conteo');

        // El PDF sale del mismo texto (CustodyStatement::pdf): se revisa lo que lo arma, y que se descarga
        foreach ([$this->faltante, $this->devolucion, $this->conteo, $this->compraCorta] as $case) {
            $html = view('custody.statement-pdf', ['s' => app(CustodyStatement::class)->forCase($case->fresh(), true), 'today' => 'hoy'])->render();
            sinAjenos(html_entity_decode($html), "el PDF del justificante {$case->id}");
            $this->get("/api/custody/cases/{$case->id}/statement?pdf=1")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
    });

    it('en la pieza de un traslado, «Apareció» le llega sin el motivo que escribió el dueño (respuesta 3)', function () {
        Sanctum::actingAs($this->admin);
        $otro = app(InventoryTransfers::class)->create(3, 2, [['product_id' => 50, 'variant_id' => null, 'quantity' => 4]]);
        app(Receipts::class)->countTransfer($otro, [['product_id' => 50, 'variant_id' => null, 'quantity' => 3]], 4, '10.0.0.4');
        $caso = CustodyCase::where('transfer_id', $otro->id)->firstOrFail();
        expect(app(CustodyCases::class)->decide($caso, 'found', 1, 'Nota libre del dueño: estaba detrás del estante')['ok'])->toBeTrue();
        $delDueno = collect($this->getJson("/api/custody/cases/{$caso->id}/statement")->assertOk()->json('data.history'))->pluck('text')->implode(' | ');
        expect($delDueno)->toContain('El dueño la confirmó por la agencia: llegaron 1 pieza(s). Motivo: Nota libre del dueño'); // él sí la ve

        Sanctum::actingAs($this->propia);
        $historia = collect($this->getJson("/api/custody/cases/{$caso->id}/statement")->assertOk()->json('data.history'))->pluck('text');
        expect($historia->all())->toContain('El dueño la confirmó por la agencia: llegaron 1 pieza(s).')
            ->and($historia->implode(' | '))->not->toContain('Nota libre del dueño');
    });

    it('su orden en «Sin Stock» no le dice dónde más hay stock: ni en la ventana, ni en la lista, ni en el tablero', function () {
        expect($this->getJson('/api/orders/701')->assertOk()->json('order.stock_elsewhere'))->toBe([]);
        $lista = collect($this->getJson('/api/orders?status=' . rawurlencode('Sin Stock'))->assertOk()->json('data'))->firstWhere('id', 701);
        expect($lista)->not->toBeNull()->and($lista['stock_elsewhere'])->toBe([]);
        $tablero = collect($this->getJson('/api/kanban-data')->assertOk()->json('data')['Sin Stock']['items'])->firstWhere('id', 701);
        expect($tablero)->not->toBeNull()->and($tablero['stock_elsewhere'])->toBe([]);
        foreach (['/api/orders/701', '/api/orders?status=' . rawurlencode('Sin Stock'), '/api/kanban-data'] as $url) {
            expect(mb_stripos(ajenosTexto($this->getJson($url)), 'Villa Lejana'))->toBeFalse("la ciudad de la otra agencia viajó en {$url}");
        }
    });

    it('la ciudad de su pedido llega sin su agencia, aunque la atienda otra como principal', function () {
        DB::table('cities')->where('id', 1)->update(['agency_id' => 5]); // una ciudad compartida: la principal es la ajena
        $res = $this->getJson('/api/orders/701')->assertOk();

        expect($res->json('order.city.name'))->toBe('Villa Propia')->and($res->json('order.city'))->not->toHaveKey('agency_id');
        sinCuentaAjena($res->json(), '/api/orders/701');
    });

    it('las ciudades y las provincias llegan sin su agencia', function () {
        foreach ([...$this->getJson('/api/cities')->assertOk()->json(), $this->getJson('/api/cities/2')->assertOk()->json(),
            ...$this->getJson('/api/provinces')->assertOk()->json('data')] as $lugar) {
            expect($lugar)->not->toHaveKey('agency')->not->toHaveKey('agency_id');
        }
    });

    it('el buscador de productos con «Sin Stock» encendido: solo el stock de sus bodegas', function () {
        $productos = collect($this->getJson('/api/products?paginate=false')->assertOk()->json('data'));
        $bodegas = $productos->flatMap(fn ($p) => collect($p['inventories'] ?? [])->pluck('warehouse_id'))->unique()->values()->all();

        expect($bodegas)->toBe([2]);
        // .291: «Libres para vender» también es solo lo suyo (sin lo que está en revisión)
        foreach ($productos as $p) {
            expect($p['available_now'])->toBe((int) App\Models\Inventory::where('warehouse_id', 2)->where('product_id', $p['id'])->get()->sum('useful_stock'));
        }
    });

    it('las direcciones que ninguna pantalla suya usa le dicen que no', function () {
        foreach (['/api/suppliers', '/api/suppliers/1', '/api/users/role/Agencia', '/api/users/role/Repartidor', '/api/users/agents',
            '/api/deliverers/5/stock', '/api/reports/tracking-comprehensive', '/api/reports/tracking-comprehensive/filters',
            '/api/reports/tracking-comprehensive/cohort-metrics'] as $url) {
            $res = $this->getJson($url);
            expect($res->status())->toBe(403, "{$url} respondió {$res->status()}");
            sinAjenos(ajenosTexto($res), $url);
        }
    });

    it('si crea un pedido que va a otra agencia, no recibe su ficha', function () {
        Schema::table('clients', fn ($t) => [$t->unsignedBigInteger('customer_number')->nullable(), $t->string('country_name')->nullable()]);
        Schema::table('products', fn ($t) => [$t->string('product_id')->nullable()]);
        Schema::table('order_products', fn ($t) => [$t->string('product_number')->nullable(), $t->string('name')->nullable(), $t->string('sku')->nullable(),
            $t->string('image')->nullable()]);
        $this->mock(\App\Services\Orders\OrderIntake::class)->shouldReceive('finish');

        $res = $this->postJson('/api/orders', ['client_name' => 'Ana Prueba', 'client_phone' => '04141234567', 'client_province' => 'Villa Lejana',
            'products' => [['id' => 50, 'quantity' => 1, 'price' => 30]]]);

        expect($res->status())->toBe(200, mb_substr($res->getContent(), 0, 400));
        expect(Order::find($res->json('order.id'))->agency_id)->toBe(5); // el pedido sí quedó en la otra agencia
        // Revisión: ni su ficha, ni su número de cuenta, ni el de su bodega o su motorizado
        expect($res->json('order.agency'))->toBeNull()->and($res->json('order.agency_id'))->toBeNull()
            ->and($res->json('order.warehouse_id'))->toBeNull()->and($res->json('order.deliverer_id'))->toBeNull()
            ->and($res->json('order.deliverer'))->toBeNull();
        sinAjenos(ajenosTexto($res), 'crear un pedido');
        sinCuentaAjena($res->json(), 'crear un pedido');
    });
});

describe('como Admin, lo mismo SÍ trae los nombres (la prueba no pasa por estar vacía)', function () {
    it('cada dirección trae lo que a la agencia se le tapa', function () {
        $respuestas = ajenosRespuestas($this);
        conAjenos(ajenosTexto($respuestas['/api/inventory-transfers?status=all']), ['Bodega Agencia: ' . SDA_AJENA, SDA_PRINCIPAL, 'Van para Propia desde Zeta',
            'Zeta Fantasma no recibe hoy', 'Lo recibí yo porque Zeta Fantasma avisó'], 'En camino');
        conAjenos(ajenosTexto($respuestas['/api/inventory-movements?per_page=100']), ['Sale hacia Bodega Agencia: ' . SDA_AJENA, 'Compra a ' . SDA_PROVEEDOR,
            'AG-ZETA', 'Galpon Zeta', 'Traslado viejo a mano para ' . SDA_AJENA], 'Historial');
        conAjenos(ajenosTexto($respuestas["/api/custody/cases/{$this->faltante->id}/statement"]), ['desde Bodega Agencia: ' . SDA_AJENA,
            'vuelve a la venta en Bodega Agencia: ' . SDA_AJENA, 'Nota del dueño sobre el faltante'], 'el justificante del traslado');
        conAjenos(ajenosTexto($respuestas["/api/custody/cases/{$this->devolucion->id}/statement"]), ['(' . SDA_AJENA . ')'], 'el justificante del pedido');
        conAjenos(ajenosTexto($respuestas["/api/custody/cases/{$this->conteo->id}/statement"]), ['contado y firmado por ' . SDA_AJENA,
            'Salida a mano (Dueño): Se la presté a ' . SDA_AJENA, 'Entrada a mano (Dueño): Traslado a mano desde ' . SDA_AJENA], 'el justificante del conteo');
        conAjenos(ajenosTexto($respuestas["/api/custody/cases/{$this->compraCorta->id}/statement"]), ['Quimera reconoce'], 'el justificante de la compra');
        foreach (['/api/orders/701', '/api/orders?status=' . rawurlencode('Sin Stock'), '/api/kanban-data'] as $url) {
            conAjenos(ajenosTexto($respuestas[$url]), [SDA_AJENA, 'Villa Lejana', SDA_PRINCIPAL], $url);
        }
        expect($respuestas['/api/orders/701']->json('order.stock_elsewhere'))->toHaveCount(2)
            ->and($respuestas['/api/orders/701']->json('order.city.agency_id'))->toBe(4); // la agencia de la ciudad, para quien administra
        foreach (['/api/inventory-transfers?status=all', '/api/inventory-movements?per_page=100', '/api/orders/701', '/api/cities'] as $url) {
            // el revisor de números de cuenta y de bodegas sí los encuentra cuando están
            expect(fn () => sinCuentaAjena($respuestas[$url]->json(), $url))->toThrow(\PHPUnit\Framework\ExpectationFailedException::class);
        }
        conAjenos(ajenosTexto($respuestas['/api/cities']), [SDA_AJENA, 'zeta.fantasma'], 'las ciudades');
        conAjenos(ajenosTexto($respuestas['/api/cities/2']), [SDA_AJENA], 'una ciudad');
        conAjenos(ajenosTexto($respuestas['/api/provinces']), [SDA_AJENA], 'las provincias');
        conAjenos(ajenosTexto($respuestas['/api/products?paginate=false']), [SDA_PRINCIPAL, 'Bodega Agencia: ' . SDA_AJENA], 'el buscador de productos');
    });

    it('y las direcciones que a la agencia le dicen que no, a él le responden', function () {
        Schema::create('purchase_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('supplier_id'), $t->timestamps()]); // el conteo de órdenes del proveedor
        conAjenos(ajenosTexto($this->getJson('/api/suppliers')->assertOk()), [SDA_PROVEEDOR, 'ventas@quimera', 'Nota secreta del proveedor'], 'los proveedores');
        $this->getJson('/api/suppliers/1')->assertOk();
        conAjenos(ajenosTexto($this->getJson('/api/users/role/Agencia')->assertOk()), [SDA_AJENA, '584149998877', 'zeta.fantasma'], 'las agencias');
        $this->getJson('/api/users/agents')->assertOk();
        conAjenos(ajenosTexto($this->getJson('/api/deliverers/5/stock')->assertOk()), ['Comprimax'], 'el stock de la ajena');
    });
});

describe('el aviso en vivo', function () {
    it('a supervisión y a la vendedora, con dónde hay stock; a la agencia, uno aparte con el mismo nombre y sin eso', function () {
        Event::fake([OrderUpdatedForAgency::class]);
        // dos mensajes del cliente sin leer: la vendedora los ve en su tarjeta; a la agencia no le llega cuántos (como en lo que pide)
        DB::table('whatsapp_messages')->insert([
            ['order_id' => 701, 'body' => 'Hola', 'is_from_client' => true, 'status' => 'delivered', 'created_at' => now(), 'updated_at' => now()],
            ['order_id' => 701, 'body' => '¿Ya viene?', 'is_from_client' => true, 'status' => 'delivered', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $pedido = Order::find(701);

        event(new OrderUpdated($pedido));

        $general = new OrderUpdated(Order::find(701));
        expect(array_map(fn ($c) => $c->name, $general->broadcastOn()))->toBe(['private-orders', 'private-orders.agent.31'])
            ->and($general->broadcastWith()['order']['stock_elsewhere'])->toHaveCount(2)
            ->and($general->broadcastWith()['order']['agent']['names'])->toBe('Valeria')
            ->and($general->broadcastWith()['order']['whatsapp_unread_count'])->toBe(2);

        Event::assertDispatchedTimes(OrderUpdatedForAgency::class, 1);
        Event::assertDispatched(OrderUpdatedForAgency::class, function (OrderUpdatedForAgency $e) {
            $order = $e->broadcastWith()['order'];
            expect(array_map(fn ($c) => $c->name, $e->broadcastOn()))->toBe(['private-orders.agency.4'])
                ->and($e->broadcastAs())->toBe('App\\Events\\OrderUpdated') // el nombre que escuchan BroadcastMonitor y LiteBroadcastMonitor
                ->and(array_keys($e->broadcastWith()))->toBe(['order'])
                ->and($order['id'])->toBe(701)
                ->and($order['stock_elsewhere'])->toBe([])
                ->and($order['agent'])->toBeNull()
                ->and($order['whatsapp_unread_count'])->toBe(0)
                ->and($order['status']['description'])->toBe('Sin Stock');
            sinAjenos(json_encode($order, JSON_UNESCAPED_UNICODE), 'el aviso en vivo de la agencia');
            expect(mb_stripos(json_encode($order, JSON_UNESCAPED_UNICODE), 'Villa Lejana'))->toBeFalse()
                ->and(mb_stripos(json_encode($order, JSON_UNESCAPED_UNICODE), 'Valeria'))->toBeFalse();

            return true;
        });
    });

    it('a la agencia y al repartidor no les llega dónde más hay stock; a quien puede reasignar, sí', function () {
        // la regla que usan /orders, /orders/{id}, /kanban-data y /users (AgencyPrivacy::isField). Al repartidor hoy también se lo
        // niega RestrictLimitedRoles (solo /rider/*): esto cuida que no le llegue si un día se le abre una de esas direcciones
        expect(AgencyPrivacy::isField($this->propia))->toBeTrue()->and(AgencyPrivacy::isField($this->repartidor))->toBeTrue()
            ->and(AgencyPrivacy::isField($this->vendedora))->toBeFalse()->and(AgencyPrivacy::isField($this->admin))->toBeFalse()
            ->and(AgencyPrivacy::isField(null))->toBeFalse();
    });

    it('el del repartidor también va aparte; un pedido sin agencia ni repartidor no lo manda', function () {
        Event::fake([OrderUpdatedForAgency::class]);
        $conRepartidor = PedidosBase::pedidoEn('Sin Stock', ['agent_id' => 31, 'deliverer_id' => 41]);
        DB::table('order_products')->insert(['order_id' => $conRepartidor->id, 'product_id' => 70, 'quantity' => 1, 'title' => 'Wake Easy']);
        $solo = PedidosBase::pedidoEn('Llamado 1', ['agent_id' => 31]);

        event(new OrderUpdated($conRepartidor));
        event(new OrderUpdated($solo));

        Event::assertDispatchedTimes(OrderUpdatedForAgency::class, 1);
        Event::assertDispatched(OrderUpdatedForAgency::class, fn (OrderUpdatedForAgency $e) =>
            array_map(fn ($c) => $c->name, $e->broadcastOn()) === ["private-orders.deliverer.41"] && $e->broadcastWith()['order']['stock_elsewhere'] === []);
        expect(array_map(fn ($c) => $c->name, (new OrderUpdated($conRepartidor))->broadcastOn()))->not->toContain('private-orders.deliverer.41');
    });
});

it('la lista de direcciones GET que la agencia puede llamar: una nueva hace fallar la prueba hasta que se revise', function () {
    // .266: revisadas una por una. Cada dirección nueva que la agencia pueda llamar (sin «role:» o con «Agencia») se revisa
    // antes de sumarla aquí: que no le dé nada de otra agencia ni de un proveedor (guias/secciones/roles-y-permisos).
    // Las que dicen (403) le responden «No autorizado» por dentro; las de (paso 2) o (paso 3), van en esos pasos de la ficha.
    $revisadas = [
        'api/announcements/guides', // 30/12/2026: qué ventanitas de los viajes no ha visto esa cuenta; solo claves
        'api/announcements/pending', 'api/banks', 'api/banks/{bank}', 'api/broadcasting/auth', 'api/business/close-preview', // (403)
        'api/business/status', 'api/business/today', 'api/cities', 'api/cities/{city}', 'api/company-accounts', 'api/company-accounts/{company_account}',
        'api/config/flow', 'api/currency', 'api/custody/agency', 'api/custody/cases/{case}/statement', 'api/custody/charges', 'api/custody/morning',
        'api/custody/bad-pieces', 'api/custody/bad-pieces/{piece}/photo/{who}', // .315: lo que el chofer dice de una pieza mala de su bodega; de otra bodega, 403
        'api/custody/pickups', // .298: lo que el chofer dice que se llevó de su bodega, sin decir a dónde va
        'api/shipping-fund', 'api/shipping-fund/excel', 'api/shipping-fund/topups/{topup}/receipt', // 30/12/2026: solo su fondo de envíos (de otra agencia, 404): números de pedido y lo que cobró MRW o Zoom, sin clientes, precios de venta ni promedios
        'api/courier-trips', // sus viajes de encomiendas: solo números de pedido y qué falta, sin precios, clientes ni vendedoras; la lista de otra agencia no le llega
        'api/custody/receipts', 'api/custody/rider-bar', 'api/custody/riders', 'api/dashboard',
        'api/deliverer/stock', 'api/deliverer/stock/movements', 'api/deliverer/stock/own', 'api/deliverer/stock/today', 'api/deliverers/{id}/stock', // (403)
        'api/earnings/me', 'api/earnings/summary',
        'api/internal-chat/conversations', 'api/internal-chat/conversations/{conversation}/messages', 'api/internal-chat/gate-status',
        'api/internal-chat/orders/search', 'api/internal-chat/orders/{order}', 'api/internal-chat/unread-count', // (paso 3: el chat de un pedido que cambió de agencia)
        'api/inventory', 'api/inventory-movements', 'api/inventory-movements/{id}', 'api/inventory-transfers', 'api/inventory/by-city', // by-city: (403)
        'api/inventory/my', 'api/inventory/products', // (paso 2: el costo y el stock total)
        'api/kanban-data', 'api/logout', 'api/media-explorer', // (403)
        'api/my-closures', 'api/my-group', 'api/my-group/agencies', 'api/my-group/meetings', 'api/my-group/meetings/{meeting}/file', 'api/my-group/metrics',
        'api/my-group/notes', 'api/my-group/reassign/preview', 'api/my-group/report', // my-group: solo la líder (403)
        'api/order/{order}/products', 'api/orders', 'api/orders/lite/counts', // lite/counts: (paso 2)
        'api/orders/pending-vueltos', 'api/orders/{id}/products', 'api/orders/{order}', 'api/orders/{order}/activities', // activities: (paso 3)
        'api/orders/{order}/available-statuses', 'api/orders/{order}/client-history', 'api/orders/{order}/client-messages', 'api/orders/{order}/door-reasons',
        'api/orders/{order}/logistics', 'api/orders/{order}/receipt-checks', 'api/orders/{order}/refunds', 'api/orders/{order}/refunds/{refund}/receipt',
        'api/orders/{order}/upsell-options', 'api/orders/{order}/whatsapp-messages', 'api/product-warehouse-lead-times', // lead-times: (403)
        'api/products', 'api/products/{id}', 'api/products/{product}/movements', 'api/products/{product}/variants', // (paso 2) y movements: (paso 3)
        'api/provinces', 'api/provinces/{province}', 'api/purchase-orders', 'api/purchase-orders/{id}', // purchase-orders: (403)
        'api/reports/delivered-hours', 'api/reports/inventory-valuation', 'api/reports/orders-export', 'api/reports/profitability', 'api/reports/stock-export', // (403)
        'api/roles', 'api/roster/today', 'api/scm/dashboard', 'api/settings/business-hours', 'api/shops', // roster, scm y shops: (403)
        'api/statuses', 'api/statuses/{status}', 'api/stock-counts/agency', 'api/stock/movements', // stock/movements: (paso 3)
        'api/stock-counts/ready', // 25/12/2026: lo que le falta para recibir órdenes: sus pedidos y sus piezas, sin montos (ReadyToStart::steps, por su propio id)
        'api/stock-counts/ready/amounts', // 26/12/2026: lo que tiene anotado en su propia bodega, para decir si cambió algo (ReadyToStart::amounts, por su propio id; sin lo que Blind le esconde)
        'api/suppliers', 'api/suppliers/{supplier}', 'api/user/data', 'api/users/agents', 'api/users/deliverers', 'api/users/role/{role}', // (403); deliverers: solo los suyos
        'api/warehouse-types', 'api/warehouses', 'api/warehouses/{warehouse}', 'api/warehouses/{warehouse}/inventory', // solo las suyas
        'api/whatsapp-conversations', 'api/whatsapp-conversations/{client}/messages', 'api/whatsapp-crm/conversations',
        'api/whatsapp-crm/conversations/{clientId}/messages', 'api/whatsapp-templates', 'api/whatsapp-templates/{whatsapp_template}', // plantillas: (paso 3)
    ];

    $puede = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'api/'))
        ->filter(function ($r) {
            $mw = $r->gatherMiddleware();
            if (!in_array('auth:sanctum', $mw, true)) {
                return false; // las públicas no son de la agencia (las responde a cualquiera: la tienda, n8n con su clave)
            }
            $roles = collect($mw)->filter(fn ($m) => is_string($m) && str_starts_with($m, 'role:'))
                ->map(fn ($m) => explode(',', substr($m, 5)));

            return $roles->every(fn ($lista) => in_array('Agencia', $lista, true));
        })
        ->map(fn ($r) => $r->uri())->unique()->sort()->values()->all();

    $nuevas = array_values(array_diff($puede, $revisadas));
    $quitadas = array_values(array_diff($revisadas, $puede));
    expect($nuevas)->toBe([], 'Direcciones GET nuevas que la agencia puede llamar, sin revisar: ' . implode(', ', $nuevas))
        ->and($quitadas)->toBe([], 'Ya no existen (o ya no son de la agencia): quítalas de la lista: ' . implode(', ', $quitadas));
});

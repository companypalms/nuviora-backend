<?php

use App\Models\Order;
use App\Models\Setting;
use App\Notifications\OrderAssignedNotification;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\OrderAvailability;
use App\Services\Inventory\OrderStock;
use App\Services\Orders\OrderRelocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// 29/12/2026 (dueño: «aparece en el inventario que hay 30 y pico libres, pero no deja asignarlo… puede ser un error del sistema»).
// El #58996 llevaba 3 WakeEasy: PYP tenía 25, Dalgo 3 y Rapi2 2. El buscador sumaba las tres (30), y con las piezas apartadas en PYP
// «Cambiar ciudad o agencia» lo pasó a Rapi2, que quedó en −1. En la base en memoria, con los observers del stock.

const WAKE = 50;
const FIT = 60;

beforeEach(function () {
    PedidosBase::esquema();
    Schema::table('products', fn ($t) => [$t->string('sku')->nullable(), $t->text('description')->nullable(), $t->string('image')->nullable(),
        $t->unsignedBigInteger('product_id')->nullable(), $t->decimal('price', 10, 2)->default(0)]);
    Schema::table('product_variants', fn ($t) => [$t->string('key')->nullable()]);
    Schema::table('order_products', fn ($t) => [$t->string('name')->nullable(), $t->text('description')->nullable(), $t->string('image')->nullable(),
        $t->unsignedBigInteger('product_number')->nullable(), $t->boolean('is_upsell')->default(false), $t->unsignedBigInteger('upsell_user_id')->nullable()]);
    Schema::table('orders', fn ($t) => [$t->boolean('has_modified_original_products')->default(false)]);
    Schema::table('users', fn ($t) => [$t->boolean('can_handle_no_stock')->default(false)]);
    Schema::table('warehouses', fn ($t) => [$t->string('code')->default('AG')]);
    foreach (['2026_12_05_210000_create_custody_cases_table', '2026_12_14_171035_add_owed_to_custody_cases', '2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases'] as $m) {
        (require database_path("migrations/{$m}.php"))->up();
    }
    Schema::table('order_products', fn ($t) => $t->string('size')->nullable());
    Schema::create('assignment_pools', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->json('state')->nullable(), $t->timestamps()]);
    PedidosBase::fingir(true);

    $this->admin = PedidosBase::rol('Admin', 'Jose', 1);
    $this->gerente = PedidosBase::rol('Gerente', 'Gema', 2);
    $this->master = PedidosBase::rol('Master', 'Mauro', 3);
    $this->lider = PedidosBase::rol('Vendedor', 'Lara', 10);
    $this->budi = PedidosBase::rol('Vendedor', 'Budi', 11);
    PedidosBase::rol('Vendedor', 'Beto', 12);
    PedidosBase::grupo($this->lider, [$this->budi]);
    foreach ([20 => 'PYP', 21 => 'Rapi2', 22 => 'Dalgo'] as $id => $name) {
        PedidosBase::rol('Agencia', $name, $id);
    }
    DB::table('cities')->insert([['id' => 1, 'name' => 'Distrito Capital', 'agency_id' => 20], ['id' => 2, 'name' => 'Carabobo', 'agency_id' => 21],
        ['id' => 3, 'name' => 'Aragua', 'agency_id' => 22]]);
    DB::table('city_agency')->insert([['city_id' => 1, 'agency_id' => 20, 'weight' => 100], ['city_id' => 2, 'agency_id' => 21, 'weight' => 100],
        ['city_id' => 3, 'agency_id' => 22, 'weight' => 100]]);
    DB::table('products')->insert(['id' => WAKE, 'name' => 'WakeEasy', 'title' => 'WakeEasy', 'showable_name' => 'WakeEasy']);
    [$this->pyp, $this->rapi, $this->dalgo] = [PedidosBase::stock(20, WAKE, 25), PedidosBase::stock(21, WAKE, 2), PedidosBase::stock(22, WAKE, 3)];
});

/** Un pedido de Budi en PYP con $n WakeEasy; $aparta: con sus piezas ya fuera del almacén. */
function pedido335(string $estado, int $n = 3, bool $aparta = true, array $extra = []): Order
{
    $order = PedidosBase::pedidoEn($aparta ? 'Asignar a agencia' : $estado, $extra + ['agent_id' => 11, 'agency_id' => 20, 'warehouse_id' => test()->pyp, 'city_id' => 1,
        'agency_locked' => true]);
    PedidosBase::linea($order, WAKE, $n);
    if ($aparta) {
        app(OrderStock::class)->sync($order);
        DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado($estado)]);
    }

    return $order->fresh();
}

function libres335(int $producto = WAKE): array
{
    return DB::table('inventories')->where('product_id', $producto)->orderBy('warehouse_id')->pluck('quantity')->map(fn ($q) => (int) $q)->all();
}

function pasar335(Order $order, $quien, array $data)
{
    Sanctum::actingAs($quien);

    return test()->putJson("/api/orders/{$order->id}/logistics", $data);
}

const A_RAPI = ['city_id' => 2, 'agency_id' => 21];

describe('pasar a una agencia que no lo tiene', function () {
    it('Gerente, Master y la líder no pueden, y no cambia nada', function (string $quien, string $estado) {
        $order = pedido335($estado);

        pasar335($order, $this->{$quien}, A_RAPI + ['force' => true, 'force_stock' => true])->assertStatus(422)
            ->assertJsonPath('message', 'Rapi2 no tiene todo lo de este pedido: falta WakeEasy. Elige otra agencia.')->assertJsonPath('no_stock', false);

        expect($order->fresh()->only(['agency_id', 'city_id', 'status_id']))->toBe(['agency_id' => 20, 'city_id' => 1, 'status_id' => PedidosBase::estado($estado)])
            ->and(libres335())->toBe([22, 2, 3]);
        Notification::assertNothingSentTo(App\Models\User::find(21));
    })->with(['gerente', 'master', 'lider'])->with(['Asignar a agencia', 'Novedades', 'Novedad Solucionada', 'Programado para mas tarde', 'Reprogramado para hoy']);

    it('el Admin ve el aviso; si confirma, pasa, queda en negativo y queda escrito', function () {
        $order = pedido335('Asignar a agencia');

        pasar335($order, $this->admin, A_RAPI)->assertStatus(422)->assertJsonPath('no_stock', true)->assertJsonPath('full', false)
            ->assertJsonPath('message', 'Rapi2 no tiene todo lo de este pedido: falta WakeEasy. Si lo pasas igual, su inventario queda en negativo.');
        expect(libres335())->toBe([22, 2, 3]);

        pasar335($order, $this->admin, A_RAPI + ['force_stock' => true])->assertOk();
        expect(libres335())->toBe([25, -1, 3])->and((int) $order->fresh()->agency_id)->toBe(21)
            ->and(DB::table('order_activity_logs')->where('action', 'relocated')->value('description'))->toContain('El dueño lo pasó igual');
    });

    it('si lo tiene, pasa como siempre', function () {
        $order = pedido335('Asignar a agencia');
        pasar335($order, $this->lider, ['city_id' => 3, 'agency_id' => 22])->assertOk();
        expect(libres335())->toBe([25, 2, 0]);
        Notification::assertSentTo(App\Models\User::find(22), OrderAssignedNotification::class);
    });

    it('agencia llena y sin stock: son dos avisos distintos, y el del cupo no se salta el del stock', function () {
        DB::table('users')->where('id', 21)->update(['max_active_orders' => 0]);
        $order = pedido335('Asignar a agencia');
        pasar335($order, $this->admin, A_RAPI)->assertStatus(422)->assertJsonPath('full', true)->assertJsonPath('no_stock', false);
        pasar335($order, $this->admin, A_RAPI + ['force' => true])->assertStatus(422)->assertJsonPath('full', false)->assertJsonPath('no_stock', true);
        pasar335($order, $this->lider, A_RAPI + ['force' => true])->assertStatus(422)->assertJsonPath('no_stock', false);
        pasar335($order, $this->admin, A_RAPI + ['force' => true, 'force_stock' => true])->assertOk();
    });

    it('«Que la elija el sistema» tampoco lo pasa si ninguna lo tiene; si una lo tiene, sí', function () {
        $order = pedido335('Asignar a agencia');
        pasar335($order, $this->lider, ['city_id' => 2])->assertStatus(422)
            ->assertJsonPath('message', 'Ninguna agencia de Carabobo tiene todo lo de este pedido: falta WakeEasy. Elige otra ciudad.');
        pasar335($order, $this->lider, ['city_id' => 3])->assertOk();
        expect(libres335())->toBe([25, 2, 0]);
    });

    it('sin su pieza pero ya de la agencia («Asignar repartidor»), también: al pasar aparta', function () {
        $order = pedido335('Asignar repartidor', aparta: false);
        pasar335($order, $this->lider, A_RAPI)->assertStatus(422);
        expect(libres335())->toBe([25, 2, 3]);
    });

    it('un Llamado o un Sin Stock sin piezas se mueve como hoy', function (string $estado) {
        $order = pedido335($estado, aparta: false);
        pasar335($order, $this->lider, A_RAPI)->assertOk();
        expect((int) $order->fresh()->agency_id)->toBe(21)->and(libres335())->toBe([25, 2, 3]);
    })->with(['Llamado 1', 'Sin Stock']);

    it('desde el tablero (enseguida va a «Asignar a agencia») se frena antes: no queda a medias', function () {
        $order = pedido335('Llamado 1', aparta: false);
        pasar335($order, $this->lider, A_RAPI + ['send' => true])->assertStatus(422);
        expect((int) $order->fresh()->agency_id)->toBe(20);
        pasar335($order, $this->admin, A_RAPI + ['send' => true])->assertStatus(422)->assertJsonPath('no_stock', true);
    });

    it('entregado o devolución: no se revisa', function () {
        pasar335(pedido335('Entregado'), $this->admin, A_RAPI)->assertOk();
        $vuelta = pedido335('Asignar a agencia', aparta: false, extra: ['is_return' => true]);
        pasar335($vuelta, $this->lider, A_RAPI)->assertOk();
        expect(libres335())->toBe([22, 2, 3]); // solo las del entregado, donde salieron
    });

    it('un cambio sí se revisa', function () {
        pasar335(pedido335('Asignar a agencia', extra: ['is_exchange' => true]), $this->lider, A_RAPI)->assertStatus(422);
    });

    it('al centro logístico, igual', function () {
        $central = DB::table('warehouses')->insertGetId(['name' => 'Centro', 'is_active' => true, 'code' => 'CENTRO']);
        DB::table('logistics_centers')->insert(['city_id' => 2, 'warehouse_id' => $central, 'is_active' => true]);
        $order = pedido335('Novedades');
        pasar335($order, $this->lider, ['city_id' => 2])->assertStatus(422)
            ->assertJsonPath('message', 'El centro logístico no tiene todo lo de este pedido: falta WakeEasy. Elige otra ciudad.');
        DB::table('inventories')->insert(['warehouse_id' => $central, 'product_id' => WAKE, 'quantity' => 3]);
        pasar335($order, $this->lider, ['city_id' => 2])->assertOk();
    });

    it('la ruta vieja (assign-agency) también, y ahí un Llamado aparta', function () {
        foreach ([pedido335('Asignar a agencia'), pedido335('Llamado 1', aparta: false)] as $order) {
            Sanctum::actingAs($this->lider);
            $this->putJson("/api/orders/{$order->id}/assign-agency", ['agency_id' => 21, 'force_stock' => true])->assertStatus(422)->assertJsonPath('no_stock', false);
            Sanctum::actingAs($this->admin);
            $this->putJson("/api/orders/{$order->id}/assign-agency", ['agency_id' => 21])->assertStatus(422)->assertJsonPath('no_stock', true);
            expect((int) $order->fresh()->agency_id)->toBe(20);
        }
        $this->putJson("/api/orders/{$order->id}/assign-agency", ['agency_id' => 21, 'force_stock' => true])->assertOk();
        expect(libres335())->toBe([22, -1, 3]);
    });
});

describe('contar bien lo que hay', function () {
    it('dos productos: dice solo el que falta, con su talla', function () {
        DB::table('products')->insert(['id' => FIT, 'name' => 'Fit', 'title' => 'Fit Legs']);
        DB::table('product_variants')->insert([['id' => 601, 'product_id' => FIT, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => FIT, 'title' => 'M', 'key' => 'm']]);
        foreach ([$this->pyp => [5, 5], $this->rapi => [4, 1]] as $w => [$s, $m]) {
            DB::table('inventories')->insert(['warehouse_id' => $w, 'product_id' => FIT, 'quantity' => $s + $m]);
            DB::table('inventory_variants')->insert([['warehouse_id' => $w, 'product_id' => FIT, 'variant_id' => 601, 'quantity' => $s],
                ['warehouse_id' => $w, 'product_id' => FIT, 'variant_id' => 602, 'quantity' => $m]]);
        }
        $order = pedido335('Asignar a agencia', 2);
        foreach ([1, 2] as $_) { // dos líneas de la misma talla
            DB::table('order_products')->insert(['order_id' => $order->id, 'product_id' => FIT, 'variant_id' => 602, 'quantity' => 1, 'title' => 'Fit Legs']);
        }
        app(OrderStock::class)->sync($order);

        pasar335($order, $this->lider, A_RAPI)->assertStatus(422)
            ->assertJsonPath('message', 'Rapi2 no tiene todo lo de este pedido: falta Fit Legs (talla M). Elige otra agencia.');
    });

    it('solo cambia la ciudad, con la última pieza ya apartada en la misma agencia: sin falsa alarma', function () {
        DB::table('city_agency')->insert(['city_id' => 2, 'agency_id' => 20, 'weight' => 50]);
        $order = pedido335('Asignar a agencia', 25);
        expect(libres335()[0])->toBe(0);
        Sanctum::actingAs($this->lider);
        $city = collect($this->getJson("/api/orders/{$order->id}/logistics")->assertOk()->json('cities'))->firstWhere('id', 1);
        expect($city['agencies'][0]['stock'])->toBeTrue(); // la de hoy ya las tiene

        pasar335($order, $this->lider, ['city_id' => 2, 'agency_id' => 20])->assertOk();
        expect(libres335())->toBe([0, 2, 3]);
    });

    it('vuelve a la agencia donde dejó su pieza «Por devolver»: la puede usar', function () {
        Setting::updateOrCreate(['key' => CustodyCases::SETTING_SWITCH], ['value' => now()->subDay()->format('Y-m-d H:i:s')]);
        DB::table('inventories')->where('warehouse_id', $this->rapi)->update(['quantity' => 3, 'defective_stock' => 3]); // las 3 en revisión
        $order = pedido335('Asignar a agencia');
        expect(app(OrderAvailability::class)->missingAt($order, $this->rapi, true))->toBe(['WakeEasy']);
        DB::table('custody_cases')->insert(['order_id' => $order->id, 'agency_id' => 21, 'warehouse_id' => $this->rapi, 'product_id' => WAKE, 'quantity' => 3,
            'quantity_back' => 0, 'kind' => 'return', 'status' => 'pending', 'why' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        expect(app(OrderAvailability::class)->missingAt($order, $this->rapi, true))->toBe([])
            ->and(app(OrderAvailability::class)->missingAt($order, $this->rapi))->toBe(['WakeEasy']); // para el reparto automático no cuenta
    });
});

/** 3 piezas de ese pedido «Por devolver» (en revisión) en Rapi2, que no tiene ninguna libre. */
function porDevolver335(Order $order): void
{
    Setting::updateOrCreate(['key' => CustodyCases::SETTING_SWITCH], ['value' => now()->subDay()->format('Y-m-d H:i:s')]);
    DB::table('inventories')->where('warehouse_id', test()->rapi)->update(['quantity' => 3, 'defective_stock' => 3]);
    DB::table('custody_cases')->insert(['order_id' => $order->id, 'agency_id' => 21, 'warehouse_id' => test()->rapi, 'product_id' => WAKE, 'quantity' => 3,
        'quantity_back' => 0, 'kind' => 'return', 'status' => 'pending', 'why' => 'x', 'created_at' => now(), 'updated_at' => now()]);
}

describe('con su pieza «Por devolver» en la agencia nueva', function () {
    it('la ventana la marca con stock y «que la elija el sistema» la encuentra aunque otra tenga más %', function () {
        DB::table('city_agency')->insert(['city_id' => 3, 'agency_id' => 21, 'weight' => 10]);
        DB::table('inventories')->where('warehouse_id', $this->dalgo)->update(['quantity' => 0]);
        $order = pedido335('Novedades');
        porDevolver335($order);
        Sanctum::actingAs($this->lider);
        $city = collect($this->getJson("/api/orders/{$order->id}/logistics")->json('cities'))->firstWhere('id', 3);
        expect(collect($city['agencies'])->pluck('stock', 'id')->all())->toBe([22 => false, 21 => true]);
        pasar335($order, $this->lider, ['city_id' => 3])->assertOk();
        expect((int) $order->fresh()->agency_id)->toBe(21);
    });

    it('desde el tablero no queda a medias: el paso a «Asignar a agencia» también la acepta', function () {
        $order = pedido335('Llamado 1', aparta: false, extra: ['location' => 'https://maps.app.goo.gl/abc']);
        porDevolver335($order);
        pasar335($order, $this->lider, A_RAPI + ['send' => true])->assertOk();
        $r = $this->putJson("/api/orders/{$order->id}/status", ['status_id' => PedidosBase::estado('Asignar a agencia')]);
        expect($r->json('message'))->not->toBe('No hay suficiente stock en el almacén para procesar esta orden.');
    });
});

describe('subir la cantidad', function () {
    beforeEach(function () {
        $this->cambiar = function (Order $order, $quien, array $data) {
            Sanctum::actingAs($quien);

            return $this->putJson("/api/orders/{$order->id}/upsell/" . DB::table('order_products')->where('order_id', $order->id)->value('id'), $data);
        };
        $this->enRapi = ['agency_id' => 21, 'warehouse_id' => $this->rapi, 'city_id' => 2];
    });

    it('con la pieza apartada: de 1 a 2 sí, de 1 a 4 no (tampoco el Admin)', function () {
        $order = pedido335('Asignar a agencia', 1, extra: $this->enRapi);
        expect(libres335())->toBe([25, 1, 3]);
        foreach ([$this->budi, $this->admin] as $quien) {
            ($this->cambiar)($order, $quien, ['quantity' => 4])->assertStatus(422)
                ->assertJsonPath('message', 'De WakeEasy solo queda 1 más para este pedido: no alcanza para subirle 3.');
        }
        expect(libres335())->toBe([25, 1, 3])->and((bool) $order->fresh()->has_modified_original_products)->toBeFalse();

        ($this->cambiar)($order, $this->budi, ['quantity' => 2])->assertOk();
        expect(libres335())->toBe([25, 0, 3]);
        ($this->cambiar)($order, $this->budi, ['quantity' => 3])->assertStatus(422)
            ->assertJsonPath('message', 'No hay más de WakeEasy para este pedido: no se le puede subir la cantidad.');
    });

    it('sin apartar: cuenta lo que ya lleva; bajar y cambiar solo el precio no se revisan', function () {
        $order = pedido335('Llamado 1', 2, false, $this->enRapi);
        ($this->cambiar)($order, $this->budi, ['quantity' => 3])->assertStatus(422);
        DB::table('inventories')->where('warehouse_id', $this->rapi)->update(['quantity' => 0]);
        ($this->cambiar)($order, $this->budi, ['quantity' => 2, 'price' => 10])->assertOk();
        ($this->cambiar)($order, $this->budi, ['quantity' => 1])->assertOk();
    });
});

describe('tallas y entregados', function () {
    beforeEach(function () {
        DB::table('products')->insert(['id' => FIT, 'name' => 'Fit', 'title' => 'Fit Legs']);
        DB::table('product_variants')->insert([['id' => 601, 'product_id' => FIT, 'title' => 'L', 'key' => 'l'], ['id' => 602, 'product_id' => FIT, 'title' => 'M', 'key' => 'm']]);
        DB::table('inventories')->insert(['warehouse_id' => $this->rapi, 'product_id' => FIT, 'quantity' => 2]);
        DB::table('inventory_variants')->insert(['warehouse_id' => $this->rapi, 'product_id' => FIT, 'variant_id' => 601, 'quantity' => 2]);
        $this->order = pedido335('Llamado 1', 1, false, ['agency_id' => 21, 'warehouse_id' => $this->rapi, 'city_id' => 2]);
        $this->linea = fn (int $talla, int $n) => DB::table('order_products')->insertGetId(['order_id' => $this->order->id, 'product_id' => FIT, 'variant_id' => $talla,
            'quantity' => $n, 'title' => 'Fit Legs', 'price' => 10]);
        Sanctum::actingAs($this->budi);
    });

    it('el buscador mira talla por talla: lleva 2 M (no hay) y de la L quedan 2', function () {
        ($this->linea)(602, 2);
        $fit = fn () => $this->getJson("/api/products?search=Fit&order_id={$this->order->id}")->json('data.0.available_here');
        expect($fit())->toBe(2);
        ($this->linea)(601, 2);
        expect($fit())->toBe(0);
        // cargadas sin decir la talla: no se puede elegir ninguna
        DB::table('order_products')->where('variant_id', 601)->delete();
        DB::table('inventory_variants')->update(['quantity' => 0]);
        expect($fit())->toBe(0);
    });

    it('cambiar la talla cuenta lo que otra línea ya lleva de esa', function () {
        ($this->linea)(601, 1);
        $m = ($this->linea)(602, 1);
        $this->putJson("/api/orders/{$this->order->id}/upsell/{$m}", ['variant_id' => 601, 'quantity' => 2])->assertStatus(422);
        $this->putJson("/api/orders/{$this->order->id}/upsell/{$m}", ['variant_id' => 601])->assertOk();
    });

    it('de un entregado que cambió de agencia se mira de donde salieron sus piezas', function () {
        $order = pedido335('Entregado');
        DB::table('orders')->where('id', $order->id)->update(['agency_id' => 21, 'warehouse_id' => $this->rapi]);
        expect(app(OrderAvailability::class)->forProducts(Order::find($order->id), [WAKE]))->toBe([WAKE => 22]);
    });

    it('a la agencia no le da la cifra del pedido (podría ser lo de otra)', function () {
        Sanctum::actingAs(App\Models\User::find(21));
        $fila = $this->withoutMiddleware(App\Http\Middleware\EnforceAgencyChatGate::class)->getJson("/api/products?search=WakeEasy&order_id={$this->order->id}")->assertOk()->json('data.0');
        expect($fila['available_here'])->toBeNull()->and($fila['available_now'])->toBe(2);
    });
});

describe('el buscador dentro de un pedido', function () {
    beforeEach(function () {
        $this->buscar = function ($quien, string $extra = '') {
            Sanctum::actingAs($quien);

            return $this->getJson("/api/products?search=WakeEasy{$extra}")->assertOk()->json('data.0');
        };
    });

    it('dice lo de su agencia (2), no la suma (30); y es lo mismo con lo que se acepta', function () {
        $order = pedido335('Llamado 1', 1, false, ['agency_id' => 21, 'warehouse_id' => $this->rapi, 'city_id' => 2]);
        foreach ([$this->admin, $this->gerente, $this->budi, $this->lider] as $quien) {
            expect(($this->buscar)($quien, "&order_id={$order->id}")['available_here'])->toBe(1); // 2 menos la que ya lleva
        }
        $segundo = $this->getJson("/api/orders/{$order->id}/upsell-options?product_id=" . WAKE)->assertOk()->json('available');
        expect($segundo)->toBe(1);
        $this->postJson("/api/orders/{$order->id}/upsell", ['product_id' => WAKE, 'quantity' => 2, 'price' => 17])->assertStatus(422);
        $this->postJson("/api/orders/{$order->id}/upsell", ['product_id' => WAKE, 'quantity' => 1, 'price' => 17])->assertOk();
        expect(($this->buscar)($this->budi, "&order_id={$order->id}")['available_here'])->toBe(0);
    });

    it('sin pedido queda como hoy; de un pedido ajeno, de un cambio o de una devolución no da el número', function () {
        $sin = ($this->buscar)($this->budi);
        expect($sin['available_now'])->toBe(30)->and($sin)->not->toHaveKey('available_here');

        $ajeno = pedido335('Llamado 1', 1, false, ['agent_id' => 12]);
        $cambio = pedido335('Llamado 1', 1, false, ['is_exchange' => true]);
        $vuelta = pedido335('Llamado 1', 1, false, ['is_return' => true]);
        foreach ([$ajeno->id, $cambio->id, $vuelta->id, 999999] as $id) {
            expect(($this->buscar)($this->budi, "&order_id={$id}")['available_here'])->toBeNull();
        }
    });
});

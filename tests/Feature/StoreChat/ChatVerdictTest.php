<?php

use App\Models\Setting;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\StoreChat\StoreChat;
use App\Services\StoreChat\StoreChatRules;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// El chat en las landings, paso 2 (dueño, 15/12/2026, pregunta 4, la A: «a la mitad de las visitas, hasta juntar 100 pedidos de
// cada lado: si vende igual o más, pasa solo a todos; si vende 15 % menos, se apaga solo y te avisa»). El veredicto de cada
// mañana (tienda:chat-veredicto), con la base en memoria: Solo Brillo (7) y Gel (8), los dos con chat en la mitad desde el
// 01/12/2026. Solo cuentan las visitas y los pedidos marcados con su lado.

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->string('email')->nullable();
        $t->string('password')->nullable();
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->longText('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('status_id'), $t->timestamps()]);
    Schema::create('storefront_events', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->date('date');
        $t->string('kind', 40);
        $t->unsignedInteger('count')->default(0);
        $t->unique(['product_id', 'date', 'kind']);
    });
    Schema::create('storefront_orders', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id')->nullable();
        $t->unsignedBigInteger('product_id')->nullable();
        $t->string('visitor_id', 40)->nullable();
        $t->timestamps();
    });
    (require database_path('migrations/2026_12_16_140500_storefront_orders_chat_group.php'))->up();

    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 2, 'description' => 'Vendedor']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'role_id' => 1, 'deactivated_at' => null], ['id' => 2, 'names' => 'Ana', 'role_id' => 2, 'deactivated_at' => null],
        ['id' => 3, 'names' => 'Admin de antes', 'role_id' => 1, 'deactivated_at' => '2026-12-01 00:00:00']]);
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Nuevo'], ['id' => 2, 'description' => 'Entregado'], ['id' => 3, 'description' => 'Cancelado']]);
    DB::table('products')->insert([['id' => 7, 'title' => 'SOLO BRILLO', 'showable_name' => 'Solo Brillo'], ['id' => 8, 'title' => 'GEL', 'showable_name' => 'Gel']]);
    $since = '2026-12-01 09:00:00';
    StoreChat::saveSettings(['enabled' => true, 'product_ids' => [7, 8], 'rollout' => [
        7 => ['mode' => 'half', 'since' => $since], 8 => ['mode' => 'half', 'since' => $since]]]);
    $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00')); // la mañana del día 16 de la medición

    Notification::fake();
    // un lado: sus visitas (en un día) y sus pedidos (el primero entregado y el segundo cancelado, para la efectividad)
    $this->side = function (int $product, string $group, int $visits, int $orders, string $day = '2026-12-05') {
        DB::table('storefront_events')->insert(['product_id' => $product, 'date' => $day, 'kind' => 'chat_' . $group, 'count' => $visits]);
        foreach (range(1, $orders) as $i) {
            $id = DB::table('orders')->insertGetId(['status_id' => $i === 1 ? 2 : ($i === 2 ? 3 : 1), 'created_at' => "{$day} 12:00:00"]);
            DB::table('storefront_orders')->insert(['order_id' => $id, 'product_id' => $product, 'chat_group' => $group, 'chat_used' => $group === 'on' && $i % 2 === 0,
                'created_at' => "{$day} 12:00:00", 'updated_at' => "{$day} 12:00:00"]);
        }
    };
    $this->run = fn (string $args = '') => [Artisan::call(trim('tienda:chat-veredicto ' . $args)), Artisan::output()][1];
    $this->sent = fn () => collect(Notification::sent(User::find(1), MetaWorkNotification::class))->map(fn ($n) => $n->toDatabase(User::find(1)))->values()->all();
});

it('sin 100 pedidos de un lado (o sin 14 días) no decide: sigue en la mitad y no avisa', function () {
    ($this->side)(7, 'on', 4000, 120);
    ($this->side)(7, 'off', 4000, 99);
    $out = ($this->run)();

    expect($out)->toContain('Solo Brillo: midiendo (120 pedidos con chat y 99 sin chat; día 16).')
        ->and(StoreChat::settings()['rollout'][7]['mode'])->toBe('half')->and(StoreChat::settings()['rollout'][7]['verdict'])->toBeNull();
    Notification::assertNothingSent();

    // con 100 de cada lado pero en el día 13, tampoco
    StoreChat::saveSettings(['rollout' => [7 => ['mode' => 'half', 'since' => '2026-12-04 09:00:00'], 8 => StoreChat::settings()['rollout'][8]]]);
    ($this->side)(7, 'off', 0, 1, '2026-12-06');
    expect(($this->run)())->toContain('Solo Brillo: midiendo (120 pedidos con chat y 100 sin chat; día 13).');
    Notification::assertNothingSent();
});

it('«Va peor» (15 % menos de pedidos por cada 100 visitas): se apaga solo en ese producto y avisa con los números', function () {
    ($this->side)(7, 'on', 4000, 102);
    ($this->side)(7, 'off', 4000, 120);
    $version = (int) Cache::get('storefront:version');
    $out = ($this->run)();
    $s = StoreChat::settings();

    expect($out)->toContain('Solo Brillo: con el chat vende menos (con chat: 2,6 pedidos por cada 100 visitas · sin chat: 3). Se apaga en ese producto.')
        ->and($s['product_ids'])->toBe([8])
        ->and($s['rollout'][7])->toBe(['mode' => 'half', 'since' => '2026-12-01 09:00:00', 'decided_at' => '2026-12-16 06:00:00', 'verdict' => 'worse', 'warned_at' => null])
        ->and((int) Cache::get('storefront:version'))->toBe($version + 1)
        ->and(($this->sent)())->toBe([['type' => 'store_chat_off', 'message' => 'Con el chat, Solo Brillo vende menos (con chat: 2,6 pedidos por cada 100 visitas · sin chat: 3). '
            . 'Se apagó solo en ese producto: lo vuelves a prender en «Chat de la tienda» › «Ajustes».', 'url' => '/chat-tienda']]);
    // solo a los Admin activos
    Notification::assertNotSentTo(User::find(2), MetaWorkNotification::class);
    Notification::assertNotSentTo(User::find(3), MetaWorkNotification::class);
});

it('«Vende igual o más»: pasa solo a todas las visitas y avisa', function () {
    ($this->side)(7, 'on', 4000, 110);
    ($this->side)(7, 'off', 4000, 120);
    $out = ($this->run)();
    $s = StoreChat::settings();

    expect($out)->toContain('Solo Brillo: vende igual o más con el chat (con chat: 2,8 pedidos por cada 100 visitas · sin chat: 3). Pasa a todas las visitas.')
        ->and($s['product_ids'])->toBe([7, 8])
        ->and($s['rollout'][7]['mode'])->toBe('all')->and($s['rollout'][7]['verdict'])->toBe('better')
        ->and(($this->sent)()[0]['type'])->toBe('store_chat_all')
        ->and(($this->sent)()[0]['message'])->toBe('El chat de tus landings vende igual o más en Solo Brillo (con chat: 2,8 pedidos por cada 100 visitas · sin chat: 3). Desde hoy lo ven todas las visitas.');
    // ya decidido: no se vuelve a mirar
    Notification::fake();
    expect(($this->run)())->not->toContain('Solo Brillo');
    Notification::assertNothingSent();
});

it('a los 30 días sin muestra avisa una sola vez y sigue en la mitad', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 06:00:00'));
    ($this->side)(7, 'on', 900, 38);
    ($this->side)(7, 'off', 900, 41);
    ($this->run)();

    expect(StoreChat::settings()['rollout'][7]['mode'])->toBe('half')->and(StoreChat::settings()['rollout'][7]['warned_at'])->toBe('2026-12-30 06:00:00')
        ->and(collect(($this->sent)())->pluck('type')->all())->toBe(['store_chat_wait', 'store_chat_wait'])
        ->and(($this->sent)()[0]['message'])->toContain('Solo Brillo lleva 30 días sin juntar 100 pedidos de cada lado (38 con chat · 41 sin chat). Sigue en la mitad');

    Notification::fake();
    $this->travel(1)->day();
    expect(($this->run)())->toContain('Solo Brillo: sigue sin muestra (ya te avisé).');
    Notification::assertNothingSent();
});

it('solo cuenta lo marcado con su lado y desde que se empezó a medir', function () {
    ($this->side)(7, 'on', 4000, 102);
    ($this->side)(7, 'off', 4000, 120);
    // pedidos sin lado (con «todos», pruebas con ?nvf_chat=, chat apagado) y de antes de empezar: no cuentan
    foreach (range(1, 50) as $i) {
        DB::table('storefront_orders')->insert(['order_id' => 900 + $i, 'product_id' => 7, 'chat_group' => null, 'created_at' => '2026-12-05 12:00:00']);
        DB::table('storefront_orders')->insert(['order_id' => 1900 + $i, 'product_id' => 7, 'chat_group' => 'on', 'created_at' => '2026-11-30 12:00:00']);
    }
    DB::table('storefront_events')->insert(['product_id' => 7, 'date' => '2026-11-30', 'kind' => 'chat_off', 'count' => 9000]);

    expect(($this->run)('--dry-run'))->toContain('Solo Brillo: con el chat vende menos (con chat: 2,6 pedidos por cada 100 visitas · sin chat: 3). Se apagaría en ese producto.');
});

it('--dry-run dice lo que haría sin cambiar nada ni avisar; con el chat apagado no decide nada', function () {
    ($this->side)(7, 'on', 4000, 110);
    ($this->side)(7, 'off', 4000, 120);
    $before = Setting::get(StoreChatRules::SETTING);

    expect(($this->run)('--dry-run'))->toContain('Pasaría a todas las visitas.')
        ->and(Setting::get(StoreChatRules::SETTING))->toBe($before);
    Notification::assertNothingSent();

    StoreChat::saveSettings(['enabled' => false]);
    expect(($this->run)())->toContain('Apagado: «Prendido en tus landings» está apagado');
    Notification::assertNothingSent();
});

it('corre cada mañana a las 06:00, con su candado de 30 minutos', function () {
    Artisan::call('schedule:list');
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'tienda:chat-veredicto'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 6 * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(30);
});

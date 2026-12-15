<?php

use App\Models\User;
use App\Services\Announcements\Announcements;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// S3, el acuerdo de la agencia, YA NO SALE (dueño, 15/12/2026: «No mandes nada de ningún acuerdo, simplemente darles las
// notificaciones y ya»): a la agencia solo le salen sus «Novedades». Sin el acuerdo entre sus avisos, sin sus rutas, sin la
// sección del dueño y sin campanitas. La tabla agency_agreements de la migración .231 se queda, vacía y sin uso. En la base en
// memoria, con la migración de verdad.

const ACUERDO = 'acuerdo-agencia-1'; // la clave que tenía (la clase que la guardaba ya no existe)

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 09:40:00');
    Notification::fake();
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('surnames')->default(''), $t->string('phone')->default(''), $t->string('address')->default(''), $t->string('email')->nullable(),
        $t->string('password')->default('x'), $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->unsignedBigInteger('deactivated_by')->nullable(), $t->string('deactivation_reason', 300)->nullable(), $t->timestamps()]);
    // el candado cuenta solo los chats de pedidos abiertos (pedidos-13): mira el estado del pedido
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id')->nullable(), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    Schema::create('internal_conversations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->timestamps()]);
    Schema::create('internal_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('conversation_id'), $t->unsignedBigInteger('sender_id')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key'), $t->text('value')->nullable(), $t->timestamps()]);
    foreach (['Admin', 'Gerente', 'Vendedor', 'Agencia'] as $i => $role) {
        DB::table('roles')->insert(['id' => $i + 1, 'description' => $role]);
    }
    (require database_path('migrations/2026_12_15_061928_create_announcement_reads_table.php'))->up();
    (require database_path('migrations/2026_12_15_090445_s7_agency_riders_brake_and_agreement.php'))->up();

    $this->make = fn (string $name, int $roleId) => User::create(['names' => $name, 'email' => strtolower($name) . '@prueba.test', 'role_id' => $roleId]);
    $this->admin = ($this->make)('Dueno', 1);
    $this->seller = ($this->make)('Ana', 3);
    $this->pyp = ($this->make)('PYP', 4);
    $this->zoom = ($this->make)('Zoom', 4);
    // Las novedades ya leídas
    foreach ([$this->pyp, $this->zoom] as $agency) {
        foreach (Announcements::forRole('Agencia') as $key) {
            DB::table('announcement_reads')->insert(['user_id' => $agency->id, 'key' => $key, 'read_at' => now()]);
        }
    }
});

afterEach(fn () => Carbon::setTestNow());

it('a ninguna agencia le sale el acuerdo: solo sus «Novedades»; a los otros roles, nada', function () {
    DB::table('announcement_reads')->where('user_id', $this->pyp->id)->where('key', 'novedades-231')->delete();
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => ['novedades-231']]);
    $this->postJson('/api/announcements/novedades-231/read')->assertOk();
    $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => []]);

    // La que no leyó nada ve solo sus «Novedades», en orden, y nunca el acuerdo
    DB::table('announcement_reads')->where('user_id', $this->zoom->id)->delete();
    Sanctum::actingAs($this->zoom);
    expect($this->getJson('/api/announcements/pending')->assertOk()->json('data'))->toBe(Announcements::forRole('Agencia'))->not->toContain(ACUERDO);

    foreach ([$this->admin, $this->seller] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => []]);
    }
});

it('las rutas del acuerdo ya no existen (la agencia y el dueño)', function () {
    foreach ([$this->pyp, $this->admin] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/announcements/agreement')->assertNotFound();
        $this->postJson('/api/announcements/agreement', ['answer' => 'accept', 'name' => 'María'])->assertNotFound();
    }
    Sanctum::actingAs($this->admin);
    $this->postJson("/api/custody/agreements/{$this->zoom->id}/phone", ['note' => 'Hablé con Luis por teléfono'])->assertNotFound();

    expect(DB::table('agency_agreements')->count())->toBe(0);
    Notification::assertNothingSent();
});

it('«Entendido» con la clave del acuerdo no es para nadie: 404 y no guarda nada', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/' . ACUERDO . '/read')->assertNotFound()->assertJsonPath('message', 'Ese aviso no es para tu cuenta.');

    expect(DB::table('announcement_reads')->where('key', ACUERDO)->exists())->toBeFalse();
});

it('«Piezas en la calle» del dueño ya no trae el acuerdo de las agencias, y nada manda campanitas del acuerdo', function () {
    Sanctum::actingAs($this->admin);
    $this->getJson('/api/custody/riders/overview')->assertOk()->assertJsonMissingPath('data.agreements');
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/announcements/pending')->assertOk();

    expect(DB::table('agency_agreements')->count())->toBe(0);
    Notification::assertNothingSent();
});

it('a la agencia con el chat bloqueado igual le salen sus «Novedades», sin el acuerdo', function () {
    foreach (range(1, 5) as $i) {
        $orderId = DB::table('orders')->insertGetId(['agency_id' => $this->pyp->id]);
        $chatId = DB::table('internal_conversations')->insertGetId(['order_id' => $orderId]);
        DB::table('internal_messages')->insert(['conversation_id' => $chatId, 'sender_id' => $this->seller->id]);
    }
    DB::table('announcement_reads')->where('user_id', $this->pyp->id)->where('key', 'novedades-231')->delete();
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/users')->assertStatus(423);
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', ['novedades-231']);
});

it('sin la tabla del acuerdo, los avisos siguen saliendo (la tabla se queda sin uso)', function () {
    Schema::drop('agency_agreements');
    DB::table('announcement_reads')->where('user_id', $this->pyp->id)->where('key', 'novedades-231')->delete();
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', ['novedades-231']);
});

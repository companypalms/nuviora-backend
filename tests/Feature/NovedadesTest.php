<?php

use App\Models\User;
use App\Services\Announcements\Announcements;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .225 «Novedades» (dueño, 15/12/2026: «quiero que en su perfil, apenas ellas entran el día de hoy, les aparezca un pop-up bien
// estético, bien bonito… que sea un lenguaje de decidimos hacer estos cambios para ayudarte como agencia a hacer tu trabajo un
// poco más fácil»): el aviso sale una sola vez por persona, solo al rol que le toca; cada quien marca solo lo suyo y el dueño ve
// en Configuración › «Usuarios» cuándo lo leyó cada agencia. En la base en memoria, con la migración de verdad.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 07:10:00'); // hora de Venezuela, como todo el sistema
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('surnames')->default(''), $t->string('phone')->default(''), $t->string('address')->default(''), $t->string('email')->nullable(),
        $t->string('password')->default('x'), $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->unsignedBigInteger('deactivated_by')->nullable(), $t->string('deactivation_reason', 300)->nullable(), $t->timestamps()]);
    // el candado del chat interno de la agencia mira estas tablas en cada llamada de la agencia
    // el candado cuenta solo los chats de pedidos abiertos (pedidos-13): mira el estado del pedido
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id')->nullable(), $t->unsignedBigInteger('status_id')->nullable(), $t->timestamps()]);
    Schema::create('internal_conversations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->timestamps()]);
    Schema::create('internal_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('conversation_id'), $t->unsignedBigInteger('sender_id')->nullable(), $t->timestamps()]);
    foreach (['Admin', 'Gerente', 'Vendedor', 'Agencia'] as $i => $role) {
        DB::table('roles')->insert(['id' => $i + 1, 'description' => $role]);
    }

    $migration = require database_path('migrations/2026_12_15_061928_create_announcement_reads_table.php');
    $migration->up();
    $migration->up(); // se puede correr dos veces

    $this->make = fn (string $name, int $roleId) => User::create(['names' => $name, 'email' => strtolower($name) . '@prueba.test', 'role_id' => $roleId]);
    $this->admin = ($this->make)('Dueno', 1);
    $this->gerente = ($this->make)('Gema', 2);
    $this->seller = ($this->make)('Ana', 3);
    $this->pyp = ($this->make)('PYP', 4);
    $this->zoom = ($this->make)('Zoom', 4);
});

afterEach(fn () => Carbon::setTestNow());

it('el aviso de la .224 es para las agencias', function () {
    expect(Announcements::LIST)->toHaveKey('novedades-224');
    expect(Announcements::forRole('Agencia'))->toBe(['novedades-224', 'novedades-226', 'novedades-227', 'novedades-229', 'novedades-230', 'novedades-231', 'novedades-315']); // .226: el aviso de la S1; .227: el de la S10; .229: el de los cierres (S5 y S9); .230: el de la S2; .231: el de la S6 y la S7
    expect(Announcements::forRole('Vendedor'))->toBe([]);
    expect(Announcements::forRole(null))->toBe([]);
});

it('a la agencia le sale una sola vez: después de «Entendido» ya no está pendiente', function () {
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => ['novedades-224', 'novedades-226', 'novedades-227', 'novedades-229', 'novedades-230', 'novedades-231', 'novedades-315']]);

    $this->postJson('/api/announcements/novedades-224/read')->assertOk()
        ->assertJsonPath('data.key', 'novedades-224')
        ->assertJsonPath('data.read_at', Carbon::parse('2026-12-15 07:10:00')->toIso8601String());

    $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => ['novedades-226', 'novedades-227', 'novedades-229', 'novedades-230', 'novedades-231', 'novedades-315']]);
    // la otra agencia todavía no lo leyó
    Sanctum::actingAs($this->zoom);
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', ['novedades-224', 'novedades-226', 'novedades-227', 'novedades-229', 'novedades-230', 'novedades-231', 'novedades-315']);
});

it('tocar «Entendido» otra vez da lo mismo: una sola fila y queda la hora de la primera vez', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/novedades-224/read')->assertOk();
    Carbon::setTestNow('2026-12-15 09:30:00');
    $this->postJson('/api/announcements/novedades-224/read')->assertOk()
        ->assertJsonPath('data.read_at', Carbon::parse('2026-12-15 07:10:00')->toIso8601String());

    expect(DB::table('announcement_reads')->count())->toBe(1);
    expect(DB::table('announcement_reads')->where('user_id', $this->pyp->id)->value('read_at'))->toBe('2026-12-15 07:10:00');
});

it('cada quien marca solo lo suyo: no se puede marcar por otra persona', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/novedades-224/read', ['user_id' => $this->zoom->id])->assertOk();

    expect(DB::table('announcement_reads')->pluck('user_id')->all())->toBe([$this->pyp->id]);
    expect(Announcements::pending($this->zoom->load('role')))->toBe(['novedades-224', 'novedades-226', 'novedades-227', 'novedades-229', 'novedades-230', 'novedades-231', 'novedades-315']);
});

it('a los otros roles no les sale y no pueden marcarlo', function () {
    foreach ([$this->admin, $this->gerente, $this->seller] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => []]);
        $this->postJson('/api/announcements/novedades-224/read')->assertNotFound();
    }
    expect(DB::table('announcement_reads')->count())->toBe(0);
});

it('una clave que no existe no se guarda, y una mal escrita ni llega', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/novedades-999/read')->assertNotFound()->assertJsonPath('message', 'Ese aviso no es para tu cuenta.');
    $this->postJson('/api/announcements/Novedades_224/read')->assertNotFound();
    expect(DB::table('announcement_reads')->count())->toBe(0);
});

it('sin sesión no responde', function () {
    $this->getJson('/api/announcements/pending')->assertUnauthorized();
    $this->postJson('/api/announcements/novedades-224/read')->assertUnauthorized();
});

it('el dueño ve en «Usuarios» cuándo leyó cada agencia, y quién todavía no', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/novedades-315/read')->assertOk(); // la constancia es la del aviso más nuevo (el de las piezas buenas y malas)

    Sanctum::actingAs($this->admin);
    $rows = collect($this->getJson('/api/users')->assertOk()->json('data.data'))->keyBy('names');

    expect($rows['PYP']['announcement'])->toBe(['key' => 'novedades-315', 'read_at' => Carbon::parse('2026-12-15 07:10:00')->toIso8601String(), 'read_at_text' => '15/12 7:10']);
    expect($rows['Zoom']['announcement'])->toBe(['key' => 'novedades-315', 'read_at' => null, 'read_at_text' => null]);
    expect($rows['Ana']['announcement'])->toBeNull(); // a la vendedora no le toca ningún aviso
});

it('la constancia es solo para el dueño: el Gerente ve la lista igual que antes', function () {
    Sanctum::actingAs($this->gerente);
    $rows = $this->getJson('/api/users')->assertOk()->json('data.data');

    expect(collect($rows)->pluck('names')->all())->toContain('PYP');
    expect(collect($rows)->every(fn ($row) => !array_key_exists('announcement', $row)))->toBeTrue();
});

it('si el código llega antes que la migración, nada se rompe: el aviso no sale y «Usuarios» se ve como antes', function () {
    Schema::drop('announcement_reads');

    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => []]);
    // «Entendido» llamado directo, sin la tabla: no se guarda nada y no da error
    $this->postJson('/api/announcements/novedades-224/read')->assertNotFound();
    Sanctum::actingAs($this->admin);
    $rows = collect($this->getJson('/api/users')->assertOk()->json('data.data'))->keyBy('names');
    expect($rows['PYP']['announcement'])->toBeNull();
});

it('a la agencia con el chat bloqueado igual le sale el aviso primero y su «Entendido» queda guardado', function () {
    // 5 chats cuyo último mensaje es de la vendedora: el candado del chat interno está puesto
    foreach (range(1, 5) as $i) {
        $orderId = DB::table('orders')->insertGetId(['agency_id' => $this->pyp->id]);
        $chatId = DB::table('internal_conversations')->insertGetId(['order_id' => $orderId]);
        DB::table('internal_messages')->insert(['conversation_id' => $chatId, 'sender_id' => $this->seller->id]);
    }

    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/users')->assertStatus(423)->assertJsonPath('agency_chat_gate', true); // el resto sigue bloqueado
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', ['novedades-224', 'novedades-226', 'novedades-227', 'novedades-229', 'novedades-230', 'novedades-231', 'novedades-315']);
    $this->postJson('/api/announcements/novedades-224/read')->assertOk();
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', ['novedades-226', 'novedades-227', 'novedades-229', 'novedades-230', 'novedades-231', 'novedades-315']);
    expect(DB::table('announcement_reads')->where('user_id', $this->pyp->id)->count())->toBe(1);
});

it('una agencia desactivada no lleva la constancia en «Usuarios › Desactivadas»', function () {
    DB::table('users')->where('id', $this->zoom->id)->update(['deactivated_at' => '2026-12-10 10:00:00']);

    Sanctum::actingAs($this->admin);
    $active = collect($this->getJson('/api/users')->assertOk()->json('data.data'))->keyBy('names');
    $off = collect($this->getJson('/api/users?estado=desactivados')->assertOk()->json('data.data'))->keyBy('names');

    expect($active['PYP']['announcement'])->toBe(['key' => 'novedades-315', 'read_at' => null, 'read_at_text' => null]);
    expect($off->keys()->all())->toBe(['Zoom']);
    expect($off['Zoom']['announcement'])->toBeNull();
});

it('la agencia no ve la lista de usuarios', function () {
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/users')->assertForbidden();
});

// La guía de los editores (PLAN-CALIDAD-DE-CREATIVOS, paso 3): en la misma tabla, pero no es un aviso
describe('La guía encima de la pantalla', function () {
    beforeEach(function () {
        DB::table('roles')->insert([['id' => 5, 'description' => 'Editor líder'], ['id' => 6, 'description' => 'Editor de video']]);
        $this->leader = ($this->make)('Luz', 5);
        $this->editor = ($this->make)('Eva', 6);
        $this->deliver = ['guia-entregar-corregir', 'guia-entregar-cuida', 'guia-entregar-subir', 'guia-entregar-avisos', 'guia-entregar-origen', 'guia-entregar-etapa', 'guia-entregar-mirar', 'guia-entregar-checklist', 'guia-entregar-boton'];
    });

    it('el editor tiene la de entregar; el líder, además, la de revisar; los demás, ninguna', function () {
        Sanctum::actingAs($this->editor);
        $this->getJson('/api/announcements/guides')->assertOk()->assertExactJson(['status' => true, 'data' => $this->deliver]);
        Sanctum::actingAs($this->leader);
        $this->getJson('/api/announcements/guides')->assertOk()
            ->assertJsonPath('data', [...$this->deliver, 'guia-revisar-proposito', 'guia-revisar-corregir', 'guia-revisar-grave', 'guia-revisar-orden', 'guia-revisar-comparar', 'guia-revisar-puntos', 'guia-revisar-etapa', 'guia-revisar-origen', 'guia-revisar-avisos', 'guia-revisar-prueba', 'guia-revisar-boton']);
        Sanctum::actingAs($this->seller);
        $this->getJson('/api/announcements/guides')->assertForbidden();
        $this->postJson('/api/announcements/guia-entregar-subir/read')->assertNotFound();
        // 30/12/2026: la agencia tiene la suya, la de los viajes de encomiendas, y no puede marcar las de los editores
        Sanctum::actingAs($this->pyp);
        $this->getJson('/api/announcements/guides')->assertOk()->assertJsonPath('data', ['guia-viajes-tarjeta', 'guia-viajes-sale', 'guia-viajes-guias']);
        $this->postJson('/api/announcements/guia-entregar-subir/read')->assertNotFound();
    });

    it('la del calendario es solo del dueño: ni él tiene las de los editores, ni los editores la suya', function () {
        Sanctum::actingAs($this->admin);
        $keys = $this->getJson('/api/announcements/guides')->assertOk()->json('data');
        expect($keys)->toHaveCount(26)->toContain('guia-dia-vistas', 'guia-dia-entrevista', 'guia-dia-asistente', 'guia-semana-arrastrar', 'guia-mes-dia', 'guia-tarea-hora', 'guia-nota-repetir')
            ->not->toContain('guia-entregar-subir', 'guia-revisar-boton');
        $this->postJson('/api/announcements/guia-dia-vistas/read')->assertOk();
        expect($this->getJson('/api/announcements/guides')->json('data'))->toHaveCount(25)->not->toContain('guia-dia-vistas');
        $this->postJson('/api/announcements/guia-entregar-subir/read')->assertNotFound();
        Sanctum::actingAs($this->editor);
        $this->postJson('/api/announcements/guia-dia-vistas/read')->assertNotFound();
    });

    it('las paradas del calendario son las mismas en la pantalla y en el servidor', function () {
        $file = base_path('../nuviora-frontend/src/components/guide/stops.ts');
        if (!is_file($file)) $this->markTestSkipped('Sin el panel al lado.');
        preg_match_all('/^\s+stop\("((?:dia|semana|mes|tarea|nota)-[a-z-]+)"/m', file_get_contents($file), $m);
        expect(array_map(fn ($k) => "guia-{$k}", $m[1]))->toBe(array_keys(array_filter(\App\Services\Announcements\Announcements::GUIDES, fn ($roles) => $roles === ['Admin'])));
    });

    it('cada parada vista no vuelve a salir, solo a esa persona', function () {
        Sanctum::actingAs($this->editor);
        $this->postJson('/api/announcements/guia-entregar-subir/read')->assertOk();
        $this->postJson('/api/announcements/guia-entregar-subir/read')->assertOk();
        $this->getJson('/api/announcements/guides')->assertJsonPath('data', array_values(array_diff($this->deliver, ['guia-entregar-subir'])));
        $this->postJson('/api/announcements/guia-revisar-comparar/read')->assertNotFound(); // esa es del líder
        expect(DB::table('announcement_reads')->count())->toBe(1);

        Sanctum::actingAs($this->leader);
        $this->getJson('/api/announcements/guides')->assertJsonCount(20, 'data');
    });

    it('no es un aviso: no sale al entrar ni en la constancia de «Usuarios»', function () {
        Sanctum::actingAs($this->editor);
        $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', ['novedades-276-editor', 'novedades-278-editor', 'novedades-279-editor']);
        $this->postJson('/api/announcements/guia-entregar-subir/read')->assertOk();
        Sanctum::actingAs($this->admin);
        $rows = collect($this->getJson('/api/users')->assertOk()->json('data.data'))->keyBy('names');
        expect($rows['Eva']['announcement'])->toMatchArray(['key' => 'novedades-279-editor', 'read_at' => null]);
    });

    it('las bienvenidas de los editores: cada una para su rol, en orden, una sola vez, con su constancia', function () {
        foreach ([[$this->editor, 'editor', 'lider'], [$this->leader, 'lider', 'editor']] as [$user, $mine, $other]) {
            Sanctum::actingAs($user);
            $this->getJson('/api/announcements/pending')->assertJsonPath('data', ["novedades-276-{$mine}", "novedades-278-{$mine}", "novedades-279-{$mine}"]);
            foreach (['276', '278', '279'] as $n) {
                $this->postJson("/api/announcements/novedades-{$n}-{$other}/read")->assertNotFound();
            }
            $this->postJson("/api/announcements/novedades-276-{$mine}/read")->assertOk();
            $this->getJson('/api/announcements/pending')->assertJsonPath('data', ["novedades-278-{$mine}", "novedades-279-{$mine}"]);
            $this->postJson("/api/announcements/novedades-278-{$mine}/read")->assertOk();
            $this->postJson("/api/announcements/novedades-279-{$mine}/read")->assertOk();
            $this->getJson('/api/announcements/pending')->assertJsonPath('data', []);
        }
        Sanctum::actingAs($this->admin);
        $rows = collect($this->getJson('/api/users')->assertOk()->json('data.data'))->keyBy('names');
        expect($rows['Eva']['announcement']['read_at_text'])->toBe('15/12 7:10')->and($rows['Luz']['announcement']['read_at_text'])->toBe('15/12 7:10');
    });

    it('a quien entra a trabajar después no le sale la bienvenida, ni «Todavía no leyó» en «Usuarios»', function () {
        Carbon::setTestNow('2026-12-30 08:00:00');
        $new = ($this->make)('Nora', 6);
        Sanctum::actingAs($new);
        $this->getJson('/api/announcements/pending')->assertJsonPath('data', []);
        $this->postJson('/api/announcements/novedades-276-editor/read')->assertNotFound();
        $this->postJson('/api/announcements/novedades-278-editor/read')->assertNotFound();
        $this->postJson('/api/announcements/novedades-279-editor/read')->assertNotFound();
        $this->getJson('/api/announcements/guides')->assertJsonPath('data', $this->deliver); // la guía sí
        Sanctum::actingAs($this->admin);
        expect(collect($this->getJson('/api/users')->json('data.data'))->keyBy('names')['Nora']['announcement'])->toBeNull();
    });

    it('sin la tabla no sale la guía y no da error', function () {
        Schema::drop('announcement_reads');
        Sanctum::actingAs($this->editor);
        $this->getJson('/api/announcements/guides')->assertOk()->assertJsonPath('data', []);
    });
});

it('el aviso del reseteo sale solo en sus días: a las agencias y, de las vendedoras, solo a la líder', function () {
    \Illuminate\Support\Facades\Schema::create('sales_groups', fn ($t) => [$t->id(), $t->string('name'), $t->boolean('is_active')->default(true), $t->softDeletes(), $t->timestamps()]);
    \Illuminate\Support\Facades\Schema::create('sales_group_members', fn ($t) => [$t->id(), $t->unsignedBigInteger('sales_group_id'), $t->unsignedBigInteger('user_id'), $t->string('role'), $t->timestamp('ended_at')->nullable(), $t->timestamps()]);
    $role = DB::table('roles')->where('description', 'Vendedor')->value('id') ?? DB::table('roles')->insertGetId(['description' => 'Vendedor']);
    [$leader, $seller] = [($this->make)('Líder', $role), ($this->make)('Vendedora', $role)];
    DB::table('sales_groups')->insert(['id' => 1, 'name' => 'Grupo']);
    DB::table('sales_group_members')->insert([['sales_group_id' => 1, 'user_id' => $leader->id, 'role' => 'leader'], ['sales_group_id' => 1, 'user_id' => $seller->id, 'role' => 'member']]);
    Carbon::setTestNow('2026-12-23 12:00:00');
    expect(Announcements::pending($leader))->toBe(['reseteo-inventario-lider'])->and(Announcements::pending($seller))->toBe([])
        ->and(Announcements::pending($this->pyp)[0])->toBe('reseteo-inventario-agencia');
    Announcements::markRead($this->pyp, 'reseteo-inventario-agencia');
    expect(Announcements::pending($this->pyp))->not->toContain('reseteo-inventario-agencia');
    Carbon::setTestNow('2026-12-24 07:00:00');
    expect(Announcements::pending($this->zoom))->not->toContain('reseteo-inventario-agencia');
});

it('la tarea de enseñarle a la IA sale desde el lunes 28, una sola vez y solo al editor líder', function () {
    DB::table('roles')->insert([['id' => 5, 'description' => 'Editor líder'], ['id' => 6, 'description' => 'Editor de video']]);
    [$leader, $other, $editor] = [($this->make)('Lider', 5), ($this->make)('Lider2', 5), ($this->make)('Editor', 6)];
    Carbon::setTestNow('2026-12-27 23:59:00');
    expect(Announcements::pending($leader))->not->toContain('ensena-a-la-ia-lider');
    Carbon::setTestNow('2026-12-28 00:00:00');
    expect(Announcements::pending($leader)[0])->toBe('ensena-a-la-ia-lider');
    foreach ([$editor, $this->admin, $this->seller, $this->pyp] as $user) {
        expect(Announcements::pending($user))->not->toContain('ensena-a-la-ia-lider');
    }
    expect(Announcements::markRead($editor, 'ensena-a-la-ia-lider'))->toBeNull()->and(Announcements::markRead($leader, 'ensena-a-la-ia-lider'))->not->toBeNull();
    expect(Announcements::pending($leader))->not->toContain('ensena-a-la-ia-lider')->and(Announcements::pending($other))->toContain('ensena-a-la-ia-lider');
    Carbon::setTestNow('2027-01-05 00:00:00');
    expect(Announcements::pending($other))->not->toContain('ensena-a-la-ia-lider');
});

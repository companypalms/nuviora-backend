<?php

use App\Models\User;
use App\Notifications\RiderNoticeNotification;
use App\Services\Agencies\AgencyAgreements;
use App\Services\Announcements\Announcements;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// S3, el acuerdo de la agencia (dueño, 15/12/2026, aprobado con la recomendada de la pregunta 7: «Una vez, con «Acepto» o «Lo
// hablo con el dueño»»): sale como un aviso más, al final, hasta que la agencia lo acepta. «Acepto» pide el nombre de quien
// acepta; «Lo hablo con el dueño» le avisa al dueño y la deja trabajar 24 horas. Queda la constancia (quién, cuándo, qué eligió
// y el texto), y el dueño puede marcarlo «Aceptado por teléfono». En la base en memoria, con la migración de verdad.

const ACUERDO = AgencyAgreements::KEY;

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 09:40:00');
    Notification::fake();
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('surnames')->default(''), $t->string('phone')->default(''), $t->string('address')->default(''), $t->string('email')->nullable(),
        $t->string('password')->default('x'), $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->unsignedBigInteger('deactivated_by')->nullable(), $t->string('deactivation_reason', 300)->nullable(), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id')->nullable(), $t->timestamps()]);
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
    // Las novedades ya leídas: queda solo el acuerdo
    foreach ([$this->pyp, $this->zoom] as $agency) {
        foreach (Announcements::forRole('Agencia') as $key) {
            DB::table('announcement_reads')->insert(['user_id' => $agency->id, 'key' => $key, 'read_at' => now()]);
        }
    }
});

afterEach(fn () => Carbon::setTestNow());

it('a la agencia le sale el acuerdo al final de sus avisos; a los otros roles, no', function () {
    DB::table('announcement_reads')->where('user_id', $this->pyp->id)->where('key', 'novedades-231')->delete();
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => ['novedades-231', ACUERDO]]);

    foreach ([$this->admin, $this->seller] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/announcements/pending')->assertOk()->assertExactJson(['status' => true, 'data' => []]);
        $this->getJson('/api/announcements/agreement')->assertNotFound();
        $this->postJson('/api/announcements/agreement', ['answer' => 'accept', 'name' => 'Ana'])->assertForbidden();
    }
});

it('el texto viene del servidor, en el tono del dueño y sin amenazas ni montos', function () {
    Sanctum::actingAs($this->pyp);
    $data = $this->getJson('/api/announcements/agreement')->assertOk()->json('data');

    expect($data['version'])->toBe(ACUERDO)->and($data['pending'])->toBeTrue()->and($data['rules'])->toHaveCount(6)
        ->and($data['intro'])->toContain('para ayudarte como agencia')
        ->and($data['state'])->toMatchArray(['answer' => null, 'label' => 'Sin responder']);
    $all = json_encode($data, JSON_UNESCAPED_UNICODE);
    foreach (['$', 'IA', 'multa', 'denuncia', 'sanción', 'cliente nos', 'tasa'] as $word) {
        expect($all)->not->toContain($word);
    }
});

it('«Acepto» pide el nombre de quien acepta y deja la constancia completa; después ya no sale', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/agreement', ['answer' => 'accept'])->assertStatus(422)
        ->assertJsonPath('message', 'Escribe tu nombre para aceptar (al menos 2 letras).');
    $this->postJson('/api/announcements/agreement', ['answer' => 'other'])->assertStatus(422);

    $this->postJson('/api/announcements/agreement', ['answer' => 'accept', 'name' => '  maría   gonzález '])->assertOk()
        ->assertJsonPath('data.answer', 'accept')->assertJsonPath('data.name', 'María González')->assertJsonPath('data.at_text', '15/12 a las 9:40');

    $row = DB::table('agency_agreements')->sole();
    expect([(int) $row->agency_id, $row->version, $row->answer, $row->name, (int) $row->user_id, $row->answered_at])
        ->toBe([$this->pyp->id, ACUERDO, 'accept', 'María González', $this->pyp->id, '2026-12-15 09:40:00'])
        ->and(json_decode($row->text, true))->toBe(AgencyAgreements::text());
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', []);
    // Tocarlo otra vez no cambia nada
    $this->postJson('/api/announcements/agreement', ['answer' => 'talk'])->assertOk()->assertJsonPath('message', 'El acuerdo ya estaba aceptado.');
    expect(DB::table('agency_agreements')->count())->toBe(1);
    // La otra agencia todavía lo tiene pendiente
    Sanctum::actingAs($this->zoom);
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', [ACUERDO]);
});

it('«Lo hablo con el dueño» le avisa al dueño y la deja trabajar 24 horas; después le sale otra vez', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/agreement', ['answer' => 'talk'])->assertOk()->assertJsonPath('data.answer', 'talk');

    Notification::assertSentTo($this->admin, RiderNoticeNotification::class,
        fn ($n) => str_contains($n->toArray($this->admin)['message'], 'PYP tocó «Lo hablo con el dueño»'));
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', []);

    Carbon::setTestNow('2026-12-16 09:39:00');
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', []);
    Carbon::setTestNow('2026-12-16 09:40:00');
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', [ACUERDO]);
});

it('el dueño ve el acuerdo de cada agencia y marca «Aceptado por teléfono» con una nota', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/agreement', ['answer' => 'accept', 'name' => 'María'])->assertOk();

    Sanctum::actingAs($this->admin);
    $rows = collect($this->getJson('/api/custody/riders/overview')->assertOk()->json('data.agreements'))->keyBy('agency');
    expect($rows['PYP'])->toMatchArray(['answer' => 'accept', 'label' => 'Aceptó', 'name' => 'María', 'at_text' => '15/12 a las 9:40'])
        ->and($rows['Zoom'])->toMatchArray(['answer' => null, 'label' => 'Sin responder']);

    $this->postJson("/api/custody/agreements/{$this->zoom->id}/phone", ['note' => ''])->assertStatus(422);
    $this->postJson("/api/custody/agreements/{$this->seller->id}/phone", ['note' => 'Hablé con ella'])->assertStatus(422);
    $this->postJson("/api/custody/agreements/{$this->zoom->id}/phone", ['note' => 'Hablé con Luis por teléfono, está de acuerdo'])->assertOk()
        ->assertJsonPath('data.label', 'Aceptado por teléfono');

    Sanctum::actingAs($this->zoom);
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', []);
    Sanctum::actingAs($this->pyp);
    $this->postJson("/api/custody/agreements/{$this->zoom->id}/phone", ['note' => 'yo'])->assertForbidden();
});

it('no se cierra con «Entendido»: solo con «Acepto» o «Lo hablo con el dueño»', function () {
    Sanctum::actingAs($this->pyp);
    $this->postJson('/api/announcements/' . ACUERDO . '/read')->assertNotFound();
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', [ACUERDO]);
});

it('a la agencia con el chat bloqueado igual le sale el acuerdo y su respuesta queda guardada', function () {
    foreach (range(1, 5) as $i) {
        $orderId = DB::table('orders')->insertGetId(['agency_id' => $this->pyp->id]);
        $chatId = DB::table('internal_conversations')->insertGetId(['order_id' => $orderId]);
        DB::table('internal_messages')->insert(['conversation_id' => $chatId, 'sender_id' => $this->seller->id]);
    }
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/users')->assertStatus(423);
    $this->getJson('/api/announcements/agreement')->assertOk();
    $this->postJson('/api/announcements/agreement', ['answer' => 'accept', 'name' => 'María'])->assertOk();
});

it('si el código llega antes que la migración, el acuerdo no sale y nada se rompe', function () {
    Schema::drop('agency_agreements');
    Sanctum::actingAs($this->pyp);
    $this->getJson('/api/announcements/pending')->assertOk()->assertJsonPath('data', []);
    $this->postJson('/api/announcements/agreement', ['answer' => 'accept', 'name' => 'María'])->assertStatus(503);
});

describe('revisión de la S7', function () {
    it('la regla 4 dice lo mismo que el freno: desde qué día, sus tres motivos y que también se destraba si decide el dueño (fidelidad 8, trampa 11)', function () {
        Sanctum::actingAs($this->pyp);
        $rule = collect($this->getJson('/api/announcements/agreement')->json('data.rules'))->firstWhere('title', 'Sin devolver, no sale')['text'];

        expect($rule)->toStartWith('Desde el 29/12, un motorizado no lleva pedidos nuevos mientras tenga una pieza vencida sin devolver, un pedido entregado sin reportarlo o dos piezas perdidas en la calle en 30 días.')
            ->toContain('o cuando el dueño lo decide')->not->toContain('solo cuando');
        // Con el freno ya encendido, sin la fecha
        DB::table('settings')->where('key', 'riders.brake_from')->update(['value' => '2026-12-15 08:00:00']);
        expect(AgencyAgreements::text()['rules'][3]['text'])->toStartWith('Un motorizado no lleva pedidos nuevos mientras tenga');
    });

    it('«Lo hablo con el dueño» otra vez dentro de sus 24 horas no guarda otra constancia ni le avisa otra vez al dueño (trampa 8)', function () {
        Sanctum::actingAs($this->pyp);
        foreach (range(1, 3) as $i) {
            $this->postJson('/api/announcements/agreement', ['answer' => 'talk'])->assertOk()->assertJsonPath('data.answer', 'talk');
        }

        expect(DB::table('agency_agreements')->count())->toBe(1);
        Notification::assertSentToTimes($this->admin, RiderNoticeNotification::class, 1);
        // Pasadas las 24 horas sí cuenta otra vez
        Carbon::setTestNow('2026-12-16 09:41:00');
        $this->postJson('/api/announcements/agreement', ['answer' => 'talk'])->assertOk();
        expect(DB::table('agency_agreements')->count())->toBe(2);
    });

    it('la agencia no ve la nota del dueño de «Aceptado por teléfono» (trampa 5)', function () {
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/custody/agreements/{$this->zoom->id}/phone", ['note' => 'Nota interna: sospecho de esta agencia'])->assertOk();

        Sanctum::actingAs($this->zoom);
        $res = $this->getJson('/api/announcements/agreement')->assertOk();
        expect($res->json('data.state.answer'))->toBe('phone')->and($res->json('data.state.note'))->toBeNull();
        $this->postJson('/api/announcements/agreement', ['answer' => 'accept', 'name' => 'Luis'])->assertOk()->assertJsonPath('data.note', null);
    });
});

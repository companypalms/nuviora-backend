<?php

use App\Models\Setting;
use App\Models\WhatsappChatHandoff;
use App\Models\WhatsappMessage;
use App\Services\CrmAssignmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ChatsBase;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// Chats de WhatsApp (plan .232, whatsapp-2, regla 57; dueño, 14/12/2026): «Quien escribe con todo cerrado no recibe vendedora».
// Al abrir, cada minuto (whatsapp:repartir-leads), quien escribió en las últimas 72 horas sin pedido y sin vendedora (o con su
// vendedora desactivada) recibe una del turno. La líder ve en «Mi grupo» cuántos fueron. Se apaga con «Repartir al abrir» (solo
// el Admin). Encendido al publicar (su migración, con su auditoría). En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 08:30:00'); // martes, la tienda acaba de abrir
    ChatsBase::esquema();
    PedidosBase::fingir(true);
    Cache::flush();
    $this->admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->gerente = PedidosBase::rol('Gerente', 'Gera', 2);
    $this->eva = PedidosBase::rol('Vendedor', 'Eva', 5);
    $this->fio = PedidosBase::rol('Vendedor', 'Fio', 6);
    $this->ida = PedidosBase::rol('Vendedor', 'Ida', 7);  // desactivada en algunos casos
    $this->lider = PedidosBase::rol('Vendedor', 'Lia', 8);
});

afterEach(fn () => Carbon::setTestNow());

/** Un lead sin pedidos ni vendedora que escribió a esa hora. */
function laLead(int $id, string $at, ?int $agent = null): void
{
    ChatsBase::cliente($id, $agent, '+58412000' . str_pad((string) $id, 4, '0', STR_PAD_LEFT), "Lead {$id}");
    DB::table('clients')->where('id', $id)->update(['last_whatsapp_received_at' => $at]);
    ChatsBase::mensaje($id, true, WhatsappMessage::TYPE_INCOMING, $at);
}

function laRepartir(array $options = []): string
{
    test()->artisan('whatsapp:repartir-leads', $options)->assertSuccessful();

    return '';
}

it('al abrir reparte por turnos, del más viejo al más nuevo, y queda anotado como «opening»', function () {
    laLead(1, '2026-12-14 22:00:00');
    laLead(2, '2026-12-14 23:00:00');
    laLead(3, '2026-12-15 06:00:00');
    ChatsBase::jornada([$this->eva, $this->fio]);

    $this->artisan('whatsapp:repartir-leads')->expectsOutput('Repartidos: 3 (sin pedido: 3 · vendedora desactivada: 0).')->assertSuccessful();

    expect(DB::table('clients')->orderBy('id')->pluck('agent_id')->map(fn ($v) => (int) $v)->all())->toBe([5, 6, 5])
        ->and(WhatsappChatHandoff::where('reason', 'opening')->count())->toBe(3)
        ->and(DB::table('clients')->whereNotNull('chat_agent_id')->count())->toBe(0); // un lead sigue con la regla 5
});

it('no reparte a quien escribió hace más de 72 horas ni a quien tiene un pedido «Nuevo» sin vendedora (lo reparte su pedido)', function () {
    laLead(1, '2026-12-12 04:00:00');
    laLead(2, '2026-12-15 06:00:00');
    ChatsBase::pedido(20, 2, null, 'Nuevo');
    ChatsBase::jornada([$this->eva]);

    laRepartir();

    expect(DB::table('clients')->whereNotNull('agent_id')->count())->toBe(0)->and(WhatsappChatHandoff::count())->toBe(0);
});

it('sin tienda abierta, sin roster o con «Repartir al abrir» apagado, no reparte', function () {
    laLead(1, '2026-12-15 06:00:00');

    $this->artisan('whatsapp:repartir-leads')->expectsOutput('No se reparte: tiendas cerradas.')->assertSuccessful();
    ClienteBase::abrirTienda();
    $this->artisan('whatsapp:repartir-leads')->expectsOutput('No se reparte: sin vendedoras en el roster.')->assertSuccessful();
    DB::table('daily_agent_rosters')->insert(['date' => now()->toDateString(), 'agent_id' => 5, 'shop_id' => 1, 'is_active' => true]);
    Setting::set(CrmAssignmentService::SETTING_SWITCH, '0');
    $this->artisan('whatsapp:repartir-leads')->expectsOutput('No se reparte: apagado.')->assertSuccessful();

    expect(DB::table('clients')->where('id', 1)->value('agent_id'))->toBeNull();
});

it('si se corre dos veces, la segunda no reparte a nadie', function () {
    laLead(1, '2026-12-15 06:00:00');
    ChatsBase::jornada([$this->eva]);
    laRepartir();

    $this->artisan('whatsapp:repartir-leads')->expectsOutput('Repartidos: 0 (sin pedido: 0 · vendedora desactivada: 0).')->assertSuccessful();
    expect(WhatsappChatHandoff::count())->toBe(1);
});

it('los motivos, igual que en el webhook: el lead de una desactivada es «opening»; quien tuvo pedidos con ella, «deactivated»', function () {
    ChatsBase::desactivar($this->ida);
    laLead(1, '2026-12-15 06:00:00', 7);                       // lead sin pedidos de una desactivada
    laLead(2, '2026-12-15 06:30:00');                          // cliente con pedido de una desactivada
    ChatsBase::pedido(30, 2, 7, 'Entregado');
    laLead(3, '2026-12-15 07:00:00');                          // chat puesto a una desactivada
    ChatsBase::pedido(31, 3, 5, 'Entregado');
    DB::table('clients')->where('id', 3)->update(['chat_agent_id' => 7]);
    laLead(4, '2026-12-15 07:30:00');                          // con dueña activa: no se toca
    ChatsBase::pedido(32, 4, 6, 'Entregado');
    ChatsBase::jornada([$this->eva]);

    $this->artisan('whatsapp:repartir-leads')->expectsOutput('Repartidos: 3 (sin pedido: 1 · vendedora desactivada: 2).')->assertSuccessful();

    expect(WhatsappChatHandoff::where('client_id', 1)->value('reason'))->toBe('opening')
        ->and(WhatsappChatHandoff::where('client_id', 2)->value('reason'))->toBe('deactivated')
        ->and(WhatsappChatHandoff::where('client_id', 3)->value('reason'))->toBe('deactivated')
        ->and(WhatsappChatHandoff::where('client_id', 4)->exists())->toBeFalse()
        ->and((int) DB::table('clients')->where('id', 2)->value('chat_agent_id'))->toBe(5)
        ->and((int) DB::table('orders')->where('id', 30)->value('agent_id'))->toBe(7); // el pedido cerrado sigue con ella
});

it('con --dry-run no cambia nada y dice cuántos repartiría', function () {
    laLead(1, '2026-12-15 06:00:00');
    laLead(2, '2026-12-15 06:10:00');
    ChatsBase::jornada([$this->eva]);

    $this->artisan('whatsapp:repartir-leads', ['--dry-run' => true])
        ->expectsOutput('Repartiría: 2 (sin pedido: 2 · vendedora desactivada: 0) (prueba: no se cambió nada).')->assertSuccessful();

    expect(DB::table('clients')->whereNotNull('agent_id')->count())->toBe(0)->and(WhatsappChatHandoff::count())->toBe(0);
});

it('la líder ve en «Mi grupo» cuántos recibieron vendedora hoy al abrir y cuántos fueron a su grupo', function () {
    PedidosBase::grupo($this->lider, [$this->eva]);
    laLead(1, '2026-12-14 22:00:00');
    laLead(2, '2026-12-14 23:00:00');
    laLead(3, '2026-12-15 06:00:00');
    ChatsBase::desactivar($this->ida);
    laLead(4, '2026-12-15 07:00:00');
    ChatsBase::pedido(40, 4, 7, 'Entregado'); // «deactivated»: no cuenta en la línea
    ChatsBase::jornada([$this->eva, $this->fio]);
    laRepartir();
    WhatsappChatHandoff::forceCreate(['client_id' => 9, 'to_agent_id' => 5, 'reason' => 'opening', 'created_at' => '2026-12-14 09:00:00']); // de ayer
    // lo demás que lee «Mi grupo» (las tiendas de cada una y los cambios del roster)
    \Illuminate\Support\Facades\Schema::create('shop_user', fn ($t) => [$t->id(), $t->unsignedBigInteger('shop_id'), $t->unsignedBigInteger('user_id'), $t->timestamps()]);
    \Illuminate\Support\Facades\Schema::create('roster_changes', fn ($t) => [$t->id(), $t->date('date'), $t->unsignedBigInteger('shop_id'),
        $t->unsignedBigInteger('agent_id'), $t->boolean('is_active'), $t->string('reason')->nullable(), $t->unsignedBigInteger('changed_by')->nullable(),
        $t->string('changed_by_role')->nullable(), $t->timestamps()]);

    Sanctum::actingAs($this->lider);
    $data = $this->getJson('/api/my-group')->assertOk()->json('data.whatsapp_leads');

    expect($data['total'])->toBe(3)->and($data['members'])->toBe(['5' => 2]);
});

describe('el interruptor «Repartir al abrir»', function () {
    it('la migración lo deja encendido al publicar, con su auditoría, y correrla otra vez no cambia nada', function () {
        expect(Setting::where('key', CrmAssignmentService::SETTING_SWITCH)->value('value'))->toBe('1')
            ->and(Setting::where('key', WhatsappMessage::HUMAN_SINCE_SETTING)->value('value'))->toBe('2026-12-15 08:30:00')
            ->and(DB::table('inventory_audit_logs')->where('action', 'whatsapp_repartir_on')->count())->toBe(1)
            ->and(DB::table('inventory_audit_logs')->where('action', 'whatsapp_solo_personas_on')->count())->toBe(1);

        Carbon::setTestNow('2026-12-16 09:00:00');
        (require database_path('migrations/' . ChatsBase::MIGRACIONES[3]))->up();

        expect(Setting::where('key', WhatsappMessage::HUMAN_SINCE_SETTING)->value('value'))->toBe('2026-12-15 08:30:00')
            ->and(DB::table('inventory_audit_logs')->count())->toBe(2);
    });

    it('si el dueño ya lo había apagado, la migración no lo toca; volver atrás apaga solo lo que ella encendió', function () {
        Setting::set(CrmAssignmentService::SETTING_SWITCH, '0');
        (require database_path('migrations/' . ChatsBase::MIGRACIONES[3]))->up();
        expect(Setting::where('key', CrmAssignmentService::SETTING_SWITCH)->value('value'))->toBe('0');

        (require database_path('migrations/' . ChatsBase::MIGRACIONES[3]))->down();
        expect(Setting::where('key', CrmAssignmentService::SETTING_SWITCH)->value('value'))->toBe('0')
            ->and(Setting::where('key', WhatsappMessage::HUMAN_SINCE_SETTING)->value('value'))->toBe('');
    });

    it('solo el Admin lo ve y lo cambia; cada cambio queda en la auditoría', function () {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/whatsapp-crm/conversations')->assertOk()->assertJsonPath('settings.repartir_al_abrir', true);
        $this->putJson('/api/whatsapp-crm/settings', ['repartir_al_abrir' => false])->assertOk()
            ->assertJsonPath('message', 'Repartir al abrir: Apagado.');
        expect(CrmAssignmentService::distributeOn())->toBeFalse()
            ->and(DB::table('inventory_audit_logs')->where('action', 'whatsapp_repartir_off')->value('user_id'))->toBe(1);

        Sanctum::actingAs($this->gerente);
        $this->getJson('/api/whatsapp-crm/conversations')->assertOk()->assertJsonMissingPath('settings');
        $this->putJson('/api/whatsapp-crm/settings', ['repartir_al_abrir' => true])->assertForbidden()
            ->assertJsonPath('message', 'Solo el Admin cambia esto.');
        expect(CrmAssignmentService::distributeOn())->toBeFalse();
    });
});

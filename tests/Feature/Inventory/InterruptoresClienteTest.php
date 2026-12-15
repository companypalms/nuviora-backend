<?php

use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Clients\ClientTemplates;
use App\Services\Clients\DeliveryQuestion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClienteBase;
use Tests\Support\PedidosBase;

// CLIENTE · los dos interruptores de los mensajes al cliente (S4 «Preguntar al cliente» y S9 «Avisar al cliente antes de
// recibir") quedan APAGADOS al publicar: «Preguntar al cliente» espera a que el dueño importe el flujo nuevo de n8n (si no, el
// cliente recibe cancelado_basico y la pregunta). Para encenderlos sin buscar la pantalla: `php artisan clientes:interruptores
// --encender` (o en «Piezas en la calle», como siempre). Sin opciones solo dice cómo están, sin cambiar nada. Y lo que n8n lee
// en check-window (order.pregunta_entrega). En la base en memoria; Meta de mentira.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    ClienteBase::esquema();
    PedidosBase::fingir(true);
    ClienteBase::meta();
    PedidosBase::rol('Admin', 'Dueño', 1);
    PedidosBase::rol('Agencia', 'PYP', 4);
    PedidosBase::rol('Vendedor', 'Gigi', 7);
});

afterEach(fn () => Carbon::setTestNow());

function inEstado(): array
{
    return [ClientTemplates::on('question'), ClientTemplates::on('pay')];
}

function inSalida(array $options = []): array
{
    $code = Artisan::call('clientes:interruptores', $options);

    return [$code, Artisan::output()];
}

function inCheckWindow($test, int $order): array
{
    return $test->withHeader('X-API-KEY', 'clave-de-prueba')->getJson("/api/external/whatsapp/check-window?internal_id={$order}&client_id=9")->assertOk()->json();
}

function inCancelado(int $id = 501): void
{
    ClienteBase::pedido($id, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades']);
    ClienteBase::pasa($id, 'Cancelado');
    app(DeliveryQuestion::class)->onStatusChange(Order::find($id), 'Cancelado');
}

describe('ver cómo están', function () {
    it('sin opciones solo dice cómo están los dos y sus plantillas en Meta, sin cambiar nada', function () {
        [$code, $out] = inSalida();

        expect($code)->toBe(0)->and(inEstado())->toBe([false, false])
            ->and($out)->toContain('Preguntar al cliente: APAGADO')->and($out)->toContain('Avisar al cliente antes de recibir: APAGADO')
            ->and($out)->toContain(ClientTemplates::QUESTION . ': Activa en Meta.')->and($out)->toContain(ClientTemplates::PAY . ': Activa en Meta.')
            ->and(DB::table('inventory_audit_logs')->count())->toBe(0);
    });

    it('dice por qué una plantilla no está activa (la misma razón que la tarjeta de «Piezas en la calle»)', function () {
        ClienteBase::meta([ClientTemplates::QUESTION => 'PENDING', ClientTemplates::THANKS => 'APPROVED', ClientTemplates::PAY => null]);

        [, $out] = inSalida();

        expect($out)->toContain(ClientTemplates::QUESTION . ': Meta todavía no la aprueba (PENDING).')
            ->and($out)->toContain(ClientTemplates::PAY . ': La plantilla todavía no existe en Meta.');
    });
});

describe('encender y apagar', function () {
    it('--encender enciende los dos, queda en el registro del inventario y avisa lo de n8n', function () {
        [$code, $out] = inSalida(['--encender' => 'todos']);

        expect($code)->toBe(0)->and(inEstado())->toBe([true, true])
            ->and(Setting::get(ClientTemplates::SWITCH_QUESTION))->toBe('2026-12-15 10:00:00')
            ->and(DB::table('inventory_audit_logs')->pluck('action')->sort()->values()->all())->toBe(['clients_pay_on', 'clients_question_on'])
            ->and($out)->toContain('Preguntar al cliente: ENCENDIDO')->and($out)->toContain('listo: ya manda')
            ->and($out)->toContain('n8n');
    });

    it('--encender sin valor también enciende los dos', function () {
        inSalida(['--encender' => null]);

        expect(inEstado())->toBe([true, true]);
    });

    it('enciende uno solo: «pregunta» o «aviso»', function () {
        inSalida(['--encender' => 'aviso']);
        expect(inEstado())->toBe([false, true]);

        inSalida(['--encender' => 'pregunta']);
        expect(inEstado())->toBe([true, true]);
    });

    it('encenderlo otra vez no cambia el «desde» ni lo anota dos veces', function () {
        inSalida(['--encender' => 'todos']);
        Carbon::setTestNow('2026-12-16 09:00:00');
        inSalida(['--encender' => 'todos']);

        expect(Setting::get(ClientTemplates::SWITCH_QUESTION))->toBe('2026-12-15 10:00:00')
            ->and(DB::table('inventory_audit_logs')->count())->toBe(2);
    });

    it('encendido sin la plantilla «Activa»: queda encendido, pero dice que no manda nada y por qué', function () {
        ClienteBase::meta([ClientTemplates::QUESTION => 'APPROVED', ClientTemplates::THANKS => 'APPROVED', ClientTemplates::PAY => 'PENDING']);

        [$code, $out] = inSalida(['--encender' => 'aviso']);

        expect($code)->toBe(0)->and(inEstado())->toBe([false, true])
            ->and($out)->toContain('no manda nada')->and($out)->toContain('Meta todavía no la aprueba (PENDING).');
    });

    it('--apagar apaga (los dos o uno solo) y queda en el registro', function () {
        inSalida(['--encender' => 'todos']);

        inSalida(['--apagar' => 'pregunta']);
        expect(inEstado())->toBe([false, true]);

        [$code, $out] = inSalida(['--apagar' => null]);
        expect($code)->toBe(0)->and(inEstado())->toBe([false, false])->and($out)->toContain('APAGADO')
            ->and(DB::table('inventory_audit_logs')->where('action', 'like', '%_off')->count())->toBe(2);
    });

    it('un valor que no existe, o encender y apagar a la vez: no cambia nada', function () {
        [$code, $out] = inSalida(['--encender' => 'preguntas']);
        expect($code)->toBe(1)->and(inEstado())->toBe([false, false])->and($out)->toContain('pregunta, aviso o todos');

        [$code] = inSalida(['--encender' => 'todos', '--apagar' => 'todos']);
        expect($code)->toBe(1)->and(inEstado())->toBe([false, false]);
    });

    it('nunca muestra nombres ni teléfonos de clientes', function () {
        ClienteBase::pedido(501, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta']);

        [, $out] = inSalida(['--encender' => 'todos']);

        expect($out)->not->toContain('Ana')->and($out)->not->toContain('4121234567');
    });
});

describe('lo que n8n lee en check-window', function () {
    beforeEach(function () {
        config(['app.external_api_key' => 'clave-de-prueba']);
    });

    it('apagado (como queda al publicar): pregunta_entrega = false, y n8n manda cancelado_basico como siempre', function () {
        inCancelado();

        expect(DeliveryCheck::count())->toBe(0)->and(inCheckWindow($this, 501)['order']['pregunta_entrega'])->toBeFalse();
    });

    it('encendido con la plantilla «Activa»: pregunta_entrega = true (un booleano, que es lo que compara el flujo nuevo)', function () {
        inSalida(['--encender' => 'pregunta']);
        inCancelado();

        expect(inCheckWindow($this, 501)['order']['pregunta_entrega'])->toBeTrue();
    });

    it('encendido, pero la plantilla no está «Activa»: pregunta_entrega = false (el cliente nunca se queda sin mensaje)', function () {
        ClienteBase::meta([ClientTemplates::QUESTION => 'PENDING', ClientTemplates::THANKS => 'APPROVED']);
        inSalida(['--encender' => 'pregunta']);
        inCancelado();
        Cache::flush();

        expect(inCheckWindow($this, 501)['order']['pregunta_entrega'])->toBeFalse();
    });
});

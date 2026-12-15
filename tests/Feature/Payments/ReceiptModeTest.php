<?php

use App\Models\Setting;
use App\Services\Payments\ReceiptChecker;
use App\Services\Payments\ReceiptMode;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ComprobantesBase as CB;
use Tests\Support\PedidosBase;

// Plan .226, pregunta P3 (dueño, 15/12/2026: «Desde el mismo día que se publica»; y para todas las versiones, los interruptores
// encendidos al publicar): la revisión queda en «enforce» al publicar, sin tocar el .env. Un ajuste en settings que manda sobre
// el .env, con su «apagar» en la pantalla (solo el Admin) y su rastro en la auditoría.

beforeEach(function () {
    CB::esquema();
    PedidosBase::fingir();
    config(['services.receipt_checks.mode' => 'observe', 'services.openai.key' => 'sk-prueba']);
    $this->migracion = fn () => require database_path('migrations/2026_12_15_131326_receipt_checks_enforce_at_publish.php');
    $this->auditoria = fn () => DB::table('inventory_audit_logs')->where('action', 'receipt_checks_mode')->orderBy('id')->get();
});

it('al publicar queda en «enforce» aunque el .env diga «observe», y queda en la auditoría; correrla otra vez no cambia nada', function () {
    expect(ReceiptChecker::mode())->toBe('observe');
    ($this->migracion)()->up();

    expect(ReceiptChecker::mode())->toBe('enforce')
        ->and(Setting::get(ReceiptMode::SETTING))->toBe('enforce')
        ->and(($this->auditoria)())->toHaveCount(1)
        ->and(($this->auditoria)()->first()->reason)->toContain('Desde el mismo día que se publica')
        ->and(json_decode(($this->auditoria)()->first()->before, true))->toBe(['mode' => null, 'env' => 'observe']);

    ($this->migracion)()->up();
    expect(($this->auditoria)())->toHaveCount(1);
});

it('si el dueño ya eligió un modo, no lo toca; volver atrás solo deshace lo que puso la migración', function () {
    Setting::set(ReceiptMode::SETTING, 'off');
    ($this->migracion)()->up();
    expect(ReceiptChecker::mode())->toBe('off')
        ->and(($this->auditoria)())->toHaveCount(0);

    DB::table('settings')->where('key', ReceiptMode::SETTING)->delete();
    ($this->migracion)()->up();
    ($this->migracion)()->down();
    expect(ReceiptMode::chosen())->toBeNull()
        ->and(ReceiptChecker::mode())->toBe('observe'); // vuelve a mandar el .env

    // si el dueño lo cambió después, volver atrás no lo toca
    ($this->migracion)()->up();
    ReceiptMode::set('observe');
    ReceiptMode::set('enforce');
    ($this->migracion)()->down();
    expect(ReceiptMode::chosen())->toBe('enforce');
});

it('sin la clave de OpenAI sigue apagada, elija lo que elija', function () {
    ($this->migracion)()->up();
    config(['services.openai.key' => null]);
    expect(ReceiptChecker::mode())->toBe('off')
        ->and(ReceiptMode::state())->toMatchArray(['mode' => 'off', 'chosen' => 'enforce', 'key' => false]);
});

it('solo el Admin lo cambia en la pantalla («apagar»); queda en la auditoría y se ve desde cuándo', function () {
    ($this->migracion)()->up();
    $admin = PedidosBase::rol('Admin', 'Dueño', 1);
    $gerente = PedidosBase::rol('Gerente', 'Geri', 2);

    Sanctum::actingAs($gerente);
    $this->putJson('/api/receipt-checks/mode', ['mode' => 'off'])->assertForbidden();
    expect($this->getJson('/api/receipt-checks/mode')->assertOk()->json('mode_state.mode'))->toBe('enforce');

    Sanctum::actingAs($admin);
    $this->putJson('/api/receipt-checks/mode', ['mode' => 'rapido'])->assertStatus(422);
    $r = $this->putJson('/api/receipt-checks/mode', ['mode' => 'off'])->assertOk();
    expect($r->json('message'))->toBe('Listo: la revisión de comprobantes quedó en «Apagada».')
        ->and($r->json('mode_state'))->toMatchArray(['mode' => 'off', 'chosen' => 'off', 'env' => 'observe'])
        ->and($r->json('mode_state.since'))->not->toBeNull()
        ->and(ReceiptChecker::mode())->toBe('off')
        ->and(($this->auditoria)()->last()->user_id)->toBe(1)
        ->and(json_decode(($this->auditoria)()->last()->after, true)['mode'])->toBe('off');

    // el mismo modo otra vez no escribe nada nuevo
    $this->putJson('/api/receipt-checks/mode', ['mode' => 'off'])->assertOk();
    expect(($this->auditoria)())->toHaveCount(2);
});

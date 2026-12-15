<?php

use App\Models\Order;
use App\Models\ReceiptCheck;
use App\Models\User;
use App\Services\Payments\ReceiptChecker;
use Illuminate\Support\Carbon;

// Plan .226 (dueño, 14/12/2026 y 15/12/2026): qué comprobante frena la entrega (dinero-16, con el pago móvil mezclado de
// dinero-7), cuándo un «Revisando» está atascado (dinero-2), cuáles solo borra el Admin (datos-3), cuáles solo aprueba el Admin
// (P4: el pago fue a otra cuenta) y qué había dicho la IA de uno que se borra. Modelos en memoria, sin base de datos.

afterEach(fn () => Carbon::setTestNow());

/** Una revisión con su orden (sin base): el estado, el tipo, los avisos y lo demás que haga falta. */
function revision226(string $status, array $issues = [], array $extra = [], array $order = []): ReceiptCheck
{
    $check = new ReceiptCheck();
    $check->forceFill($extra + ['id' => 1, 'order_id' => 1, 'status' => $status, 'issues' => $issues, 'kind' => 'pago_movil']);
    $o = new Order();
    $o->forceFill($order + ['id' => 1, 'is_return' => false, 'is_exchange' => false, 'prepaid_at' => null]);
    $check->setRelation('order', $o);

    return $check;
}

$aviso = fn (string $code, string $text, string $level = 'warning') => ['level' => $level, 'code' => $code, 'text' => $text];

describe('blocksDelivery: lo que frena la entrega (dinero-16)', function () use ($aviso) {
    it('«No cuadra» frena hasta que se aprueba; en un cambio o una devolución, nunca', function () use ($aviso) {
        $fail = [$aviso('amount', 'Monto insuficiente: el comprobante dice Bs. 700,00…', 'fail')];
        expect(ReceiptChecker::blocksDelivery(revision226('fail', $fail)))->toBeTrue()
            ->and(ReceiptChecker::blocksDelivery(revision226('fail', $fail, ['reviewed_at' => now()])))->toBeFalse()
            ->and(ReceiptChecker::blocksDelivery(revision226('fail', $fail, [], ['is_exchange' => true])))->toBeFalse()
            ->and(ReceiptChecker::blocksDelivery(revision226('fail', $fail, [], ['is_return' => true])))->toBeFalse();
    });

    it('solo avisan: la fecha, el pago de más y el repetido en la misma orden', function () use ($aviso) {
        expect(ReceiptChecker::blocksDelivery(revision226('warning', [$aviso('date', 'El comprobante es del 01/12/2026, de 5 días antes de subirlo.')])))->toBeFalse()
            ->and(ReceiptChecker::blocksDelivery(revision226('warning', [$aviso('overpaid', 'Validado con advertencia: …')])))->toBeFalse()
            ->and(ReceiptChecker::blocksDelivery(revision226('warning', [$aviso('duplicate', 'Este comprobante está repetido en la orden (misma referencia); cuenta una sola vez.')])))->toBeFalse();
    });

    it('frenan: el posible duplicado, «Sin revisar», «Revisando» y el pago móvil mezclado (dinero-7)', function () use ($aviso) {
        expect(ReceiptChecker::blocksDelivery(revision226('warning', [$aviso('duplicate', 'Posible duplicado — requiere revisión: la orden #1002…')])))->toBeTrue()
            ->and(ReceiptChecker::blocksDelivery(revision226('error')))->toBeTrue()
            ->and(ReceiptChecker::blocksDelivery(revision226('pending')))->toBeTrue()
            ->and(ReceiptChecker::blocksDelivery(revision226('warning', [$aviso('destination', 'Revisa la foto: el teléfono de destino es 04249998877, aunque la cédula sí es la de la empresa (el banco no acepta un pago así).')])))->toBeTrue();
    });

    it('la transferencia mezclada y el destino que no se ve (con la foto nítida) solo avisan', function () use ($aviso) {
        $mixed = $aviso('destination', 'Revisa la foto: el número de cuenta de destino es 01340000000000000000, aunque la cédula sí es la de la empresa (el banco no acepta un pago así).');
        expect(ReceiptChecker::blocksDelivery(revision226('warning', [$mixed], ['kind' => 'transferencia'])))->toBeFalse()
            ->and(ReceiptChecker::blocksDelivery(revision226('warning', [$aviso('destination', 'No se ve a qué teléfono ni cédula se hizo el pago.')], ['extracted' => ['confianza' => 'alta']])))->toBeFalse();
    });
});

describe('stuck: un «Revisando» atascado (dinero-2)', function () {
    it('en la fila de siempre, a los 5 minutos; en la de «Revisar otra vez», a los 30', function () {
        Carbon::setTestNow('2026-12-15 10:00:00');
        expect(ReceiptChecker::stuck(revision226('pending', [], ['updated_at' => now()->subMinutes(6)])))->toBeTrue()
            ->and(ReceiptChecker::stuck(revision226('pending', [], ['updated_at' => now()->subMinutes(4)])))->toBeFalse()
            ->and(ReceiptChecker::stuck(revision226('pending', [], ['updated_at' => now()->subMinutes(20), 'retry_queued_at' => now()->subMinutes(20)])))->toBeFalse()
            ->and(ReceiptChecker::stuck(revision226('pending', [], ['updated_at' => now()->subMinutes(31), 'retry_queued_at' => now()->subMinutes(31)])))->toBeTrue()
            ->and(ReceiptChecker::stuck(revision226('ok', [], ['updated_at' => now()->subHour()])))->toBeFalse();
    });
});

describe('adminOnlyDelete: lo que solo borra el Admin (datos-3)', function () use ($aviso) {
    it('«No cuadra» y la copia de otro pago; el repetido en la orden, la fecha y lo demás, cualquiera que ve la orden', function () use ($aviso) {
        expect(ReceiptChecker::adminOnlyDelete(revision226('fail', [$aviso('amount', 'Monto insuficiente…', 'fail')])))->toBeTrue()
            ->and(ReceiptChecker::adminOnlyDelete(revision226('warning', [$aviso('duplicate', 'Posible duplicado — requiere revisión…')], ['duplicate_reason' => 'possible_same_reference'])))->toBeTrue()
            ->and(ReceiptChecker::adminOnlyDelete(revision226('fail', [], ['duplicate_reason' => 'exact_file_hash'])))->toBeTrue()
            ->and(ReceiptChecker::adminOnlyDelete(revision226('warning', [$aviso('duplicate', 'Este comprobante está repetido en la orden (el mismo archivo); cuenta una sola vez.')])))->toBeFalse()
            ->and(ReceiptChecker::adminOnlyDelete(revision226('warning', [$aviso('date', 'El comprobante es del…')])))->toBeFalse()
            ->and(ReceiptChecker::adminOnlyDelete(revision226('unreadable')))->toBeFalse()
            ->and(ReceiptChecker::adminOnlyDelete(revision226('pending')))->toBeFalse()
            ->and(ReceiptChecker::adminOnlyDelete(revision226('error')))->toBeFalse()
            // aprobado da igual: sigue siendo una prueba de un pago que no cuadraba
            ->and(ReceiptChecker::adminOnlyDelete(revision226('fail', [], ['reviewed_at' => now()])))->toBeTrue();
    });
});

describe('adminOnlyApproval: el pago a otra cuenta solo lo aprueba el Admin (P4, dueño 15/12/2026)', function () use ($aviso) {
    it('«No cuadra» porque no fue a la cuenta de la empresa (también leído con dudas); lo demás, el Admin, el Gerente o el Master', function () use ($aviso) {
        $otra = $aviso('destination', 'El pago móvil no fue a la cuenta de la empresa: el teléfono de destino es 04249998877.', 'fail');
        $correo = $aviso('destination', 'El pago por Zelle no fue a la cuenta de la empresa: el correo de destino es otro@correo.com.', 'fail');
        $dudosa = $aviso('destination', 'Lectura dudosa (la imagen no se ve del todo bien): el pago móvil no fue a la cuenta de la empresa: el teléfono de destino es 04249998877.');

        expect(ReceiptChecker::adminOnlyApproval(revision226('fail', [$otra])))->toContain('otra cuenta')
            ->and(ReceiptChecker::adminOnlyApproval(revision226('fail', [$correo], ['kind' => 'zelle'])))->toContain('otra cuenta')
            ->and(ReceiptChecker::adminOnlyApproval(revision226('warning', [$dudosa])))->toContain('otra cuenta')
            ->and(ReceiptChecker::adminOnlyApproval(revision226('fail', [$aviso('amount', 'Monto insuficiente…', 'fail')])))->toBeNull()
            // dinero-7 (un dato igual y el otro distinto) lo aprueba administración, como decidió el dueño el 14/12
            ->and(ReceiptChecker::adminOnlyApproval(revision226('warning', [$aviso('destination', 'Revisa la foto: el teléfono de destino es 04249998877, aunque la cédula sí es la de la empresa (el banco no acepta un pago así).')])))->toBeNull()
            // otra cuenta DE LA EMPRESA vale igual (la nota de la .60)
            ->and(ReceiptChecker::adminOnlyApproval(revision226('ok', [['level' => 'info', 'code' => 'other_account', 'text' => 'Pagó a la cuenta «Banesco 2»…']])))->toBeNull();
    });
});

describe('verdictText: lo que había dicho la IA de un comprobante que se borra (datos-3)', function () use ($aviso) {
    it('sin revisión, revisándose o sin poder revisarse', function () {
        expect(ReceiptChecker::verdictText(null))->toBe('No tenía revisión de la IA.')
            ->and(ReceiptChecker::verdictText(revision226('pending')))->toBe('La IA todavía lo estaba revisando.')
            ->and(ReceiptChecker::verdictText(revision226('error')))->toBe('La IA no lo pudo revisar.');
    });

    it('lo que dijo, lo que leyó y, si se aprobó, quién', function () use ($aviso) {
        $fail = revision226('fail', [$aviso('amount', 'Monto insuficiente: el comprobante dice Bs. 800,00 y el pago es de Bs. 1.000,00.', 'fail')],
            ['amount' => 800, 'currency' => 'VES', 'extracted' => ['banco_origen' => 'Banesco', 'referencia' => '123456789', 'fecha' => '2026-12-14']]);
        $text = ReceiptChecker::verdictText($fail);
        expect($text)->toContain('La IA había dicho: No cuadra con el pago')->toContain('Monto insuficiente')
            ->toContain('Leído: Bs. 800,00 · Banesco · Ref. 123456789 · 14/12/2026');

        $cash = revision226('ok', [], ['kind' => 'efectivo', 'amount' => 20, 'currency' => 'USD']);
        expect(ReceiptChecker::verdictText($cash))->toContain('Foto de billetes')->not->toContain('20');

        $approved = revision226('warning', [$aviso('date', 'El comprobante es del 01/12/2026.')], ['reviewed_at' => Carbon::parse('2026-12-14 11:05')]);
        $approved->setRelation('reviewer', (new User())->forceFill(['names' => 'Fran', 'surnames' => '-']));
        expect(ReceiptChecker::verdictText($approved))->toContain('Verificado con dudas')->toEndWith('Lo aprobó a mano Fran el 14/12/2026 11:05.');
    });
});

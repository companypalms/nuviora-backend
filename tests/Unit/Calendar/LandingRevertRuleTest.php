<?php

use App\Services\Calendar\Rules\ReminderRules;

// tienda-12 (dueño, 14/12/2026): un test de landing que «Perdió» crea en «Tu día» la tarea «Vuelve a la landing anterior de X»,
// que se confirma con «Ya la cambié». Hoy, en estas pruebas: lunes 14/12/2026.

$lost = fn (array $t = []) => $t + ['id' => 5, 'code' => 'L0105', 'product' => 'Comprimax',
    'numbers' => 'Compra 2,1 % antes → 1,5 % después (−28,6 %); visita 70 % → 71 %.',
    'how' => 'Se cambió en la misma dirección: en Shopify, vuelve a poner la versión de antes de comprimax.',
    'tested_at' => '2026-12-14 08:00:00', 'after_mark' => false];
$occ = fn (array $pending, array $confirmed = [], string $due = '2026-12-14', string $zone = 'America/Caracas') => ReminderRules::occurrence('landing_revert', $due, '2026-12-14',
    ['landing_reverts' => ['pending' => $pending, 'confirmed_today' => $confirmed], 'zone' => $zone, 'business_zone' => 'America/Caracas']);

describe('«Vuelve a la landing anterior de X»', function () use ($lost, $occ) {
    it('con un test perdido en la misma dirección: los números, cómo volver y «Ya la cambié»', function () use ($lost, $occ) {
        $o = $occ([$lost()]);
        expect($o['title'])->toBe('Vuelve a la landing anterior de Comprimax (L0105)')
            ->and($o['details'])->toBe('El test perdió: Compra 2,1 % antes → 1,5 % después (−28,6 %); visita 70 % → 71 %. La nueva vende menos con los mismos anuncios. '
                . 'Se cambió en la misma dirección: en Shopify, vuelve a poner la versión de antes de comprimax. Cuando la hayas cambiado, toca «Ya la cambié».')
            ->and($o['actions'])->toBe([['label' => 'Ya la cambié', 'mark' => 'done'], ['label' => 'Ir a encargos de landing', 'link' => '/meta-ads/landings?tab=encargos']])
            ->and($o['link'])->toBe('/meta-ads/landings?tab=encargos')
            ->and($o['lines'])->toBe([])
            ->and($o['auto_done'])->toBeFalse();
    });

    it('con una dirección nueva: cambiar el destino de los anuncios en Meta', function () use ($lost, $occ) {
        $o = $occ([$lost(['how' => 'Sus anuncios llevan a la nueva (https://nuviora.shop/products/comprimax-v2): en Meta, cámbiales el destino a la anterior (https://nuviora.shop/products/comprimax).'])]);
        expect($o['details'])->toContain('cámbiales el destino a la anterior (https://nuviora.shop/products/comprimax)');
    });

    it('con dos pendientes: una sola tarea, una línea por test y «Ya las cambié»', function () use ($lost, $occ) {
        $o = $occ([$lost(), $lost(['id' => 6, 'code' => 'L0106', 'product' => 'BuniCare', 'how' => 'Vuelve a poner la landing de antes.', 'tested_at' => '2026-12-14 09:00:00'])]);
        expect($o['title'])->toBe('Vuelve a las landings anteriores (2)')
            ->and($o['details'])->toBe('2 tests de landing perdieron: la nueva vende menos. Cuando las hayas cambiado todas, toca «Ya las cambié».')
            ->and($o['lines'])->toBe([
                ['label' => 'L0105 · Comprimax', 'value' => 'Perdió', 'note' => 'Se cambió en la misma dirección: en Shopify, vuelve a poner la versión de antes de comprimax.'],
                ['label' => 'L0106 · BuniCare', 'value' => 'Perdió', 'note' => 'Vuelve a poner la landing de antes.'],
            ])
            ->and($o['actions'][0])->toBe(['label' => 'Ya las cambié', 'mark' => 'done']);
    });

    it('uno confirmado hoy y otro que perdió después de marcar: dos líneas; el nuevo sale mañana', function () use ($lost, $occ) {
        $o = $occ([$lost(['id' => 6, 'code' => 'L0106', 'tested_at' => '2026-12-14 10:00:00', 'after_mark' => true])], [$lost()]);
        expect($o['lines'])->toHaveCount(2)
            ->and($o['lines'][0])->toMatchArray(['label' => 'L0105 · Comprimax', 'value' => 'Ya volviste'])
            ->and($o['lines'][1])->toMatchArray(['label' => 'L0106 · Comprimax', 'value' => 'Perdió',
                'note' => 'Perdió a las 10:00, después de que marcaste la tarea: sale otra vez mañana.']);
        // en «Tu hora» de Portugal, a las 14:00
        $pt = $occ([$lost(['id' => 6, 'code' => 'L0106', 'tested_at' => '2026-12-14 10:00:00', 'after_mark' => true])], [$lost()], '2026-12-14', 'Europe/Lisbon');
        expect($pt['lines'][1]['note'])->toBe('Perdió a las 14:00, después de que marcaste la tarea: sale otra vez mañana.');
        // con un solo test que perdió después de marcar, la frase va al final del detalle
        expect($occ([$lost(['after_mark' => true, 'tested_at' => '2026-12-14 10:00:00'])])['details'])
            ->toEndWith('Perdió a las 10:00, después de que marcaste la tarea: sale otra vez mañana.');
    });

    it('solo con lo confirmado hoy no se esconde (la marca la muestra hecha)', function () use ($lost, $occ) {
        $o = $occ([], [$lost()]);
        expect($o['hidden'] ?? false)->toBeFalse()
            ->and($o['title'])->toBe('Vuelve a la landing anterior de Comprimax (L0105)');
    });

    it('sin nada, u otro día, no sale', function () use ($lost, $occ) {
        expect($occ([])['hidden'])->toBeTrue()
            ->and(ReminderRules::occurrence('landing_revert', '2026-12-14', '2026-12-14', [])['hidden'])->toBeTrue()
            ->and($occ([$lost()], [], '2026-12-15')['hidden'])->toBeTrue();
    });
});

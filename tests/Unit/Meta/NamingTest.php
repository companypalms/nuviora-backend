<?php

use App\Services\Meta\Naming;

// .194 (dueño, 2026-11-29: "confirmo… RDV"): las campañas del resto del país llevan RDV, como ya las reconoce la clasificación.

describe('Los códigos de ciudad en los nombres', function () {
    it('las tres ciudades con entrega y el resto del país', function () {
        expect(Naming::city('Distrito Capital'))->toBe('CCS')
            ->and(Naming::city('Carabobo'))->toBe('CBOBO')
            ->and(Naming::city('Aragua'))->toBe('MCAY')
            ->and(Naming::city('Resto de Venezuela'))->toBe('RDV')
            ->and(Naming::city('  resto de VENEZUELA '))->toBe('RDV');
    });

    it('una ciudad sin código va con su nombre en mayúsculas', function () {
        expect(Naming::city('Lara'))->toBe('LARA');
    });

    it('la campaña nueva del resto del país', function () {
        expect(Naming::campaign('Termafit®', 'Resto de Venezuela', '2026-11-29'))->toBe('TERMAFIT | RDV | CBO | 29/11/2026');
    });
});

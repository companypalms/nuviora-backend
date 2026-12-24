<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Qué es un ganador (dueño, 24/12/2026): de 30 días, 5 copias y 500.000 vistas a 20, 3 y 100.000. Guardar «Reglas» guarda todos los
 * números juntos: el que siga igual al de antes se cambia; si el dueño puso otro, se queda el suyo.
 */
return new class extends Migration
{
    private const KEY = 'meta.decisions';

    private const CHANGES = ['ref_days' => [30, 20], 'ref_copies' => [5, 3], 'ref_views' => [500000, 100000]];

    public function up(): void
    {
        $values = Schema::hasTable('settings') ? Setting::get(self::KEY) : null;
        if (!is_array($values)) {
            return; // nunca se guardaron: valen los del código
        }
        $new = $values;
        foreach (self::CHANGES as $key => [$old, $now]) {
            if (isset($values[$key]) && (int) $values[$key] === $old) {
                $new[$key] = $now;
            }
        }
        if ($new !== $values) {
            Setting::set(self::KEY, $new);
        }
    }

    public function down(): void
    {
        // Los números se cambian en «Reglas»: volver atrás el código no los necesita
    }
};

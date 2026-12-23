<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Las fechas del reseteo del inventario (dueño, 23/12/2026). Solo agrega un ajuste; si ya está, no lo cambia. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings') && Setting::get('inventory.reset') === null) {
            Setting::set('inventory.reset', ['close_at' => '2026-12-23 23:30:00', 'count_at' => '2026-12-24 07:00:00', 'due_at' => '2026-12-24 20:00:00']);
        }
    }

    public function down(): void
    {
        Setting::where('key', 'inventory.reset')->delete();
    }
};

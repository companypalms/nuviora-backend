<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** La meta cuenta lo aprobado desde este momento (paso 15 de PLAN-CALIDAD-DE-CREATIVOS): lo de antes no se recalcula. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings') && Setting::get('meta.goal_approved_since') === null) {
            Setting::set('meta.goal_approved_since', now()->toIso8601String());
        }
    }

    public function down(): void
    {
        Setting::where('key', 'meta.goal_approved_since')->delete();
    }
};

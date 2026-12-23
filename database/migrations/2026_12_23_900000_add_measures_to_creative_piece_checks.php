<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que mide la computadora y lo que mira la IA de cada archivo, y los avisos que salen de ahí (dueño, 22/12/2026, pasos 17 a 20 de
 * PLAN-CALIDAD-DE-CREATIVOS). Solo agrega.
 */
return new class extends Migration
{
    private const CHECKS = [
        'measure_status' => ['string', 10], // pending, done, failed, skipped (muy largo o muy pesado)
        'measures' => ['json'], 'file_hash' => ['string', 64], 'measured_at' => ['timestamp'],
        'ai_status' => ['string', 10], 'ai_usage' => ['json'], 'ai_at' => ['timestamp'],
    ];

    private const ALERTS = [
        'code' => ['string', 30], 'spans' => ['json'], 'data' => ['json'],
        'evidence' => ['text'], // lo que vio la IA: solo el líder y el dueño
        'shown_to' => ['string', 10], // leader (en prueba), all (al editor), extra (no cupo: al que revisa)
        'seen_at' => ['timestamp'],
        'editor_answer' => ['string', 10], // fixed, kept, asked
        'editor_cause' => ['string', 12], // ai_wrong, on_purpose
        'answered_at' => ['timestamp'],
    ];

    public function up(): void
    {
        foreach (['creative_piece_checks' => self::CHECKS, 'creative_piece_alerts' => self::ALERTS] as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($name, $columns) {
                foreach ($columns as $column => $type) {
                    if (!Schema::hasColumn($name, $column)) {
                        $table->{$type[0]}($column, ...array_slice($type, 1))->nullable();
                    }
                }
                if ($name === 'creative_piece_alerts' && !Schema::hasColumn($name, 'late')) {
                    $table->boolean('late')->default(false); // llegó cuando ya se había entregado
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('creative_piece_checks', fn (Blueprint $table) => $table->dropColumn(array_keys(self::CHECKS)));
        Schema::table('creative_piece_alerts', fn (Blueprint $table) => $table->dropColumn([...array_keys(self::ALERTS), 'late']));
    }
};

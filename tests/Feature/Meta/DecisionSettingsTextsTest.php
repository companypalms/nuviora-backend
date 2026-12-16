<?php

use App\Http\Controllers\MetaAdsSetupController;
use App\Models\MetaAlertRule;
use App\Models\Role;
use App\Models\User;
use App\Services\Meta\Decisions\DecisionSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// Revisión en pantalla (16/12/2026): en Meta Ads › Reglas, un número fuera de rango decía «The floor tested max field must be at
// least 5.» (el servidor no tiene los textos en español). Ahora lo dice en español, con el límite. Sin base de datos: la
// validación corta antes de guardar.

function reglaFueraDeRango(array $body): array
{
    try {
        app(MetaAdsSetupController::class)->updateDecisionSettings(Request::create('/api/meta/decisions/settings', 'PUT', $body), new DecisionSettings());
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

it('debajo del mínimo y encima del máximo, el aviso sale en español con el límite', function () {
    expect(reglaFueraDeRango(['floor_tested_max' => 4])['floor_tested_max'][0])->toBe('Aquí el número más chico que se puede poner es 5.')
        ->and(reglaFueraDeRango(['batch_blocked_max_days' => 61])['batch_blocked_max_days'][0])->toBe('Aquí el número más grande que se puede poner es 60.')
        ->and(reglaFueraDeRango(['batch_blocked_max_days' => 'siete'])['batch_blocked_max_days'][0])->toBe('Escribe solo un número.');
});

// .265: las señales de abajo de la misma pestaña (el umbral y el gasto mínimo) decían «The threshold field must be at least 0.».
// Por la ruta de verdad, como el Admin: el panel muestra el «message» del 422 y la casilla vuelve a lo guardado.
describe('.265: las señales de «Reglas»', function () {
    beforeEach(function () {
        Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('names');
            $t->string('surnames')->default('');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('phone')->nullable();
            $t->string('address')->nullable();
            $t->unsignedBigInteger('role_id')->nullable();
            $t->timestamps();
        });
        // las de fábrica: ×1 alerta, ×2 crítica y la muestra limitada (desactivada, sin umbral)
        (require database_path('migrations/2026_10_08_120000_create_meta_alert_rules_table.php'))->up();
        (require database_path('migrations/2026_10_09_150000_meta_rules_link_metrics_and_min_spend.php'))->up();
        // la lista de reglas se ordena con FIELD() de MySQL; la base de prueba (SQLite) no lo tiene
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn ($v, ...$list) => (($i = array_search($v, $list, true)) === false ? 0 : $i + 1), -1);
        Sanctum::actingAs(User::forceCreate(['names' => 'Dueño', 'email' => 'd@test', 'password' => 'x', 'role_id' => Role::forceCreate(['description' => 'Admin'])->id]));
        $this->x1 = MetaAlertRule::where('type', 'spend_no_purchases')->where('threshold', 1)->first();
        $this->sample = MetaAlertRule::where('type', 'limited_sample')->first();
    });

    it('un umbral fuera de rango: 422 en español y la regla queda como estaba', function () {
        $this->putJson("/api/meta/rules/{$this->x1->id}", ['threshold' => -1])->assertStatus(422)
            ->assertJsonPath('message', 'Aquí el número más chico que se puede poner es 0.')
            ->assertJsonPath('errors.threshold.0', 'Aquí el número más chico que se puede poner es 0.');
        $this->putJson("/api/meta/rules/{$this->x1->id}", ['threshold' => 1001])->assertStatus(422)
            ->assertJsonPath('message', 'Aquí el número más grande que se puede poner es 1000.');
        $this->putJson("/api/meta/rules/{$this->x1->id}", ['threshold' => 'uno'])->assertStatus(422)
            ->assertJsonPath('message', 'Escribe solo un número.');

        expect($this->x1->fresh()->threshold)->toBe(1.0);
    });

    it('el gasto mínimo de la muestra limitada, la severidad y el interruptor, también en español', function () {
        $this->putJson("/api/meta/rules/{$this->sample->id}", ['min_spend' => 100001])->assertStatus(422)
            ->assertJsonPath('message', 'Aquí el número más grande que se puede poner es 100000.');
        $this->putJson("/api/meta/rules/{$this->sample->id}", ['severity' => 'urgente'])->assertStatus(422)
            ->assertJsonPath('message', 'Esa opción no está en la lista.');
        $this->putJson("/api/meta/rules/{$this->sample->id}", ['is_active' => 'quizás'])->assertStatus(422)
            ->assertJsonPath('message', 'Ese interruptor solo se puede encender o apagar.');

        expect($this->sample->fresh()->min_spend)->toBeNull();
    });

    it('un número válido se guarda como antes', function () {
        $this->putJson("/api/meta/rules/{$this->sample->id}", ['min_spend' => 50])->assertOk();

        expect($this->sample->fresh()->min_spend)->toBe(50.0);
    });

    it('una regla de tendencia nueva fuera de rango: 422 en español y no se crea', function () {
        $body = ['metric' => 'cpa', 'direction' => 'up', 'severity' => 'alert'];
        $this->postJson('/api/meta/rules', $body + ['threshold' => 0])->assertStatus(422)
            ->assertJsonPath('message', 'Aquí el número más chico que se puede poner es 0.1.');
        $this->postJson('/api/meta/rules', $body + ['threshold' => 2000])->assertStatus(422)
            ->assertJsonPath('message', 'Aquí el número más grande que se puede poner es 1000.');
        $this->postJson('/api/meta/rules', ['direction' => 'up', 'threshold' => 10, 'severity' => 'alert'])->assertStatus(422)
            ->assertJsonPath('errors.metric.0', 'Falta este dato.');

        expect(MetaAlertRule::where('type', 'trend')->count())->toBe(0);
        $this->postJson('/api/meta/rules', $body + ['threshold' => 10])->assertOk();
        expect(MetaAlertRule::where('type', 'trend')->count())->toBe(1);
    });
});

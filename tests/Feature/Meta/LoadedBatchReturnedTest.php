<?php

use App\Models\CreativeBatch;
use App\Models\Role;
use App\Models\User;
use App\Services\Meta\Queue\EditorFacts;
use App\Services\Meta\Queue\EditorTeam;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Metrics\Period;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// Paso 0b del plan de calidad de los creativos (22/12/2026): un batch que el líder cargó ya hecho y que después se devuelve
// es un encargo como cualquiera. Antes, al subir el primer archivo pasaba a producción y desaparecía de todas las pantallas.
// En una base en memoria. 2026-11-23 es lunes.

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
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('product_ad_settings', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('mode')->default('normal'), $t->timestamps()]);
    Schema::create('creative_batches', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id')->default(1);
        $t->unsignedInteger('number')->nullable();
        $t->string('status', 12);
        $t->string('source', 12)->nullable();
        $t->unsignedBigInteger('editor_id')->nullable();
        $t->timestamp('assigned_at')->nullable();
        $t->timestamp('status_at')->nullable();
        $t->timestamp('delivered_at')->nullable();
        $t->date('due_date')->nullable();
        $t->string('kind')->nullable();
        $t->unsignedInteger('testing_round')->nullable();
        $t->timestamp('sent_back_at')->nullable();
        $t->timestamps();
    });
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('creative_batch_pieces', function ($t) {
        $t->id();
        $t->unsignedBigInteger('creative_batch_id');
        $t->unsignedInteger('position')->default(1);
        $t->unsignedInteger('number')->nullable();
        $t->string('link', 1000)->nullable();
        $t->unsignedBigInteger('file_id')->nullable();
        $t->timestamps();
    });
    Schema::create('creative_batch_deliveries', function ($t) {
        $t->id();
        $t->unsignedBigInteger('creative_batch_id');
        $t->unsignedSmallInteger('version');
        $t->unsignedBigInteger('editor_id')->nullable();
        $t->json('pieces')->nullable();
        $t->string('review', 10)->default('pending');
        $t->timestamp('reviewed_at')->nullable();
        $t->timestamps();
    });
    (require database_path('migrations/2026_11_23_100000_editor_schedules.php'))->up();

    $role = fn (string $d) => Role::forceCreate(['description' => $d])->id;
    [$leaderRole, $editorRole, $admin] = [$role('Editor líder'), $role('Editor de video'), $role('Admin')];
    $user = fn (string $name, int $roleId) => User::forceCreate(['names' => $name, 'email' => "{$name}@test", 'password' => 'x', 'role_id' => $roleId]);
    $this->leader = $user('Leo', $leaderRole);
    $this->ana = $user('Ana', $editorRole);
    $this->owner = $user('Dueño', $admin);
    Carbon::setTestNow(Carbon::parse('2026-11-23 14:10:00', 'America/Caracas'));

    $this->batch = fn (array $b) => DB::table('creative_batches')->insertGetId($b + ['created_at' => now(), 'updated_at' => now()]);
    $this->deliver = fn (int $batch, int $editor, string $at, int $version = 1, string $review = 'approved', ?string $reviewedAt = null) => DB::table('creative_batch_deliveries')
        ->insertGetId(['creative_batch_id' => $batch, 'version' => $version, 'editor_id' => $editor, 'review' => $review, 'reviewed_at' => $reviewedAt, 'created_at' => $at, 'updated_at' => $at]);
});

afterEach(fn () => Carbon::setTestNow());

/** Un batch cargado, en producción. $files: si sus piezas ya tienen su video (la carga terminó). */
$loaded = function (object $t, int $editor, bool $files, array $over = []): int {
    $id = ($t->batch)($over + ['number' => 120, 'status' => 'production', 'source' => 'imported', 'editor_id' => $editor, 'assigned_at' => '2026-11-23 09:00:00', 'status_at' => '2026-11-23 09:00:00']);
    foreach ([1, 2] as $n) {
        DB::table('creative_batch_pieces')->insert(['creative_batch_id' => $id, 'position' => $n, 'file_id' => $files ? $id * 10 + $n : null]);
    }

    return $id;
};
$ids = function (object $t, User $who): array {
    Sanctum::actingAs($who);

    return [$t->getJson('/api/editor/summary')->assertOk()->json('pending')];
};

describe('Un batch cargado que se devuelve', function () use ($loaded, $ids) {
    it('mientras se carga no es un encargo de nadie (como siempre)', function () use ($loaded, $ids) {
        $loaded($this, $this->ana->id, false);
        expect(CreativeBatch::withoutLoading()->count())->toBe(0)
            ->and($ids($this, $this->ana)[0]['total'])->toBe(0)
            ->and(collect(EditorTeam::today())->firstWhere('id', $this->ana->id)['open'])->toBe(0);
    });

    it('lo devolvió el dueño y el editor subió un video sin entregar: lo sigue viendo y cuenta como suyo', function () use ($loaded, $ids) {
        $loaded($this, $this->ana->id, true, ['sent_back_at' => '2026-11-23 08:00:00']);
        expect($ids($this, $this->ana)[0]['total'])->toBe(1)
            ->and(collect(EditorTeam::today())->firstWhere('id', $this->ana->id)['open'])->toBe(1);
    });

    it('también si el líder devolvió la corrección, o si se corrigió con un enlace de Drive', function () use ($loaded, $ids) {
        $a = $loaded($this, $this->ana->id, true, ['sent_back_at' => '2026-11-22 08:00:00']);
        ($this->deliver)($a, $this->ana->id, '2026-11-23 10:00:00', 1, 'returned', '2026-11-23 11:00:00');
        $b = $loaded($this, $this->ana->id, false, ['number' => 121, 'sent_back_at' => '2026-11-22 08:00:00']);
        DB::table('creative_batch_pieces')->where('creative_batch_id', $b)->update(['link' => 'https://drive.google.com/x']);
        expect($ids($this, $this->ana)[0]['total'])->toBe(2);
    });

    it('no se puede descartar como si fuera una carga a medias', function () use ($loaded) {
        $id = $loaded($this, $this->ana->id, true, ['sent_back_at' => '2026-11-23 08:00:00']);
        expect(fn () => (new EditorWork())->cancelImport(CreativeBatch::find($id), $this->leader))->toThrow(ValidationException::class, 'ya no se está cargando')
            ->and(CreativeBatch::find($id)->status)->toBe('production');
    });

    it('el tiempo de corregirlo cuenta como tiempo con encargo; el de cargarlo, no', function () use ($loaded) {
        $loaded($this, $this->ana->id, true, ['number' => null, 'sent_back_at' => '2026-11-23 08:00:00']);
        $loaded($this, $this->leader->id, true, ['number' => null, 'status' => 'bank']);
        $facts = (new EditorFacts())->read(Period::fromPreset('custom', '2026-11-23', '2026-11-23', CarbonImmutable::now('America/Caracas')), [$this->ana->id, $this->leader->id])['pace'];
        expect($facts['editors'][$this->ana->id]['busy'])->toHaveCount(1)->and($facts['editors'][$this->leader->id]['busy'])->toBe([]);
    });
});

<?php

use App\Models\CreativeBatch;
use App\Models\MetaUpload;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Queue\BankArrival;
use App\Services\Meta\Upload\MetaUploads;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// Fallas viejas 17/12, 3 (dueño, 17/12/2026, con la recomendada: «el Master deja de recibir los avisos de Meta»): los avisos de
// Meta llevan a pantallas que son solo del Admin (todo /meta-ads/…); al Master le salía «403 — No autorizado» al tocarlos.
// «Salió X de tu cola…» se prueba en ProductQueueTest y los avisos de Meta (bloqueos, rechazos…) en MetaAlertsTest.

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id')->nullable(), $t->string('name')->nullable(), $t->unsignedBigInteger('product_id')->nullable(), $t->timestamps()]);
    Schema::create('meta_adsets', fn ($t) => [$t->id(), $t->string('meta_id'), $t->string('name')->nullable(), $t->string('effective_status')->nullable(), $t->timestamp('missing_since')->nullable()]);
    Schema::create('meta_analyses', function ($t) {
        $t->id();
        $t->date('date');
        $t->unsignedInteger('version')->default(1);
        $t->json('urgent')->nullable();
        $t->json('marks')->nullable();
        $t->timestamps();
    });
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->json('value')->nullable(), $t->timestamps()]);
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 2, 'description' => 'Master']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'role_id' => 1], ['id' => 2, 'names' => 'Master', 'role_id' => 2]]);
    Notification::fake();
    $this->onlyAdmin = function (string $url, string $start): void {
        Notification::assertSentTo(User::find(1), MetaWorkNotification::class,
            fn ($n) => $n->toDatabase(User::find(1))['url'] === $url && str_starts_with($n->toDatabase(User::find(1))['message'], $start));
        Notification::assertNotSentTo(User::find(2), MetaWorkNotification::class);
    };
});

it('lo que hizo «Aprobar…» le llega al Admin, no al Master', function () {
    MetaApply::bell('Listo: subí el presupuesto de TERMAFIT | CCS a $30.');
    ($this->onlyAdmin)('/meta-ads/analisis', 'Listo: subí el presupuesto');
});

it('una subida terminada le llega al Admin, no al Master', function () {
    $u = (new MetaUpload())->forceFill(['status' => 'failed', 'error' => 'Meta no contestó', 'plan' => ['batch' => ['code' => 'B0123']]]);
    MetaUploads::finished($u);
    ($this->onlyAdmin)('/meta-ads/analisis', 'No se pudo subir B0123 a Meta');
});

it('un batch que llegó a la banca y una ciudad necesita le llega al Admin, no al Master', function () {
    DB::table('meta_campaigns')->insert(['meta_id' => '120001', 'name' => 'FLEXISTEP | CCS | CBO', 'product_id' => 5]);
    $decisions = new class extends MetaDecisions {
        public function __construct()
        {
        }

        public function forProducts(array $productIds): array
        {
            return [5 => ['product' => ['id' => 5, 'name' => 'FlexiStep', 'mode' => 'normal'], 'campaigns' => ['120001' => ['active' => true, 'city' => 'Caracas',
                'action' => ['key' => 'hold'], 'numbers' => ['live' => 0, 'offers' => [['code' => 'B0108', 'how' => 'bank']]]]]]];
        }
    };
    $batch = (new CreativeBatch())->forceFill(['product_id' => 5, 'number' => 108, 'status' => 'bank', 'testing_round' => null]);
    expect(BankArrival::handle($batch, $decisions))->not->toBeNull();
    ($this->onlyAdmin)('/meta-ads/analisis', 'B0108 de FlexiStep ya llegó a la banca');
});

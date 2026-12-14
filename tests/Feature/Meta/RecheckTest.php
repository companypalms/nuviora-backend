<?php

use App\Jobs\SyncMetaConnection;
use App\Models\MetaSyncLog;
use App\Services\Meta\MetaSyncRunner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

// .224 (meta-ads-1; dueño, 14/12/2026: "relectura a las 4:10 (domingos 4:40), espera su turno y avisa en «Tu día» si no
// corrió"). Antes, la relectura caía en el mismo minuto que la lectura de cada 30 minutos y, como compartían el «único» de
// la cola, casi nunca llegaba a encolarse.

beforeEach(function () {
    Schema::create('meta_connections', function ($t) {
        $t->id();
        $t->string('name');
        $t->timestamps();
    });
    Schema::create('meta_ad_accounts', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_connection_id');
        $t->string('meta_id');
        $t->boolean('is_active')->default(false);
        $t->timestamps();
    });
    Schema::create('meta_sync_logs', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_connection_id');
        $t->string('kind', 16);
        $t->unsignedBigInteger('requested_by')->nullable();
        $t->timestamp('started_at')->nullable();
        $t->timestamp('finished_at')->nullable();
        $t->string('status', 16)->default('running');
        $t->string('error_kind', 24)->nullable();
        $t->text('error')->nullable();
        $t->unsignedInteger('records')->default(0);
        $t->unsignedInteger('calls')->default(0);
        $t->json('details')->nullable();
        $t->timestamps();
    });
    DB::table('meta_connections')->insert(['id' => 1, 'name' => 'BM 1', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('meta_ad_accounts')->insert(['meta_connection_id' => 1, 'meta_id' => '111', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    $this->travelTo(now()->setDate(2026, 12, 15)->setTime(4, 10));

    // El que corre la sincronización, sin llamar a Meta: start() crea el registro de verdad y run() termina en una parte
    app()->instance(MetaSyncRunner::class, new class extends MetaSyncRunner {
        public function __construct()
        {
        }

        public function run(MetaSyncLog $log, ?array $steps, int $budgetSeconds = 50): array
        {
            $log->update(['status' => 'ok', 'finished_at' => now()]);

            return [];
        }
    });
});

/** Una sincronización que está corriendo, empezada hace $minutes minutos. */
function recheckRunning(string $kind, int $minutes): void
{
    MetaSyncLog::create(['meta_connection_id' => 1, 'kind' => $kind, 'status' => 'running', 'started_at' => now()->subMinutes($minutes),
        'details' => ['options' => $kind === 'recheck' ? ['days' => 7] : []]]);
}

/** Corre un trabajo como lo haría la cola (sin la cola). */
function recheckHandle(SyncMetaConnection $job): void
{
    $job->handle(app(MetaSyncRunner::class));
}

describe('A qué hora corre', function () {
    it('la de 7 días a las 4:10, la de 30 los domingos a las 4:40 y la lectura normal cada 30 minutos: nunca en el mismo minuto', function () {
        Artisan::call('schedule:list');
        $by = [];
        foreach (app(Schedule::class)->events() as $e) {
            if (preg_match('/artisan["\']?\s+(meta:sync.*)$/', (string) $e->command, $m)) {
                $by[$m[1]] = $e->expression;
            }
        }
        expect($by)->toBe([
            'meta:sync' => '*/30 * * * *',
            'meta:sync --recheck=7' => '10 4 * * *',
            'meta:sync --recheck=30' => '40 4 * * 0',
        ]);
    });
});

describe('Su propio «único» en la cola', function () {
    it('la relectura de 7 y la de 30 no comparten el «único» con la lectura normal ni entre ellas', function () {
        expect((new SyncMetaConnection(1))->uniqueId())->toBe('1')
            ->and((new SyncMetaConnection(1, 'manual'))->uniqueId())->toBe('1')
            ->and((new SyncMetaConnection(1, 'recheck', null, ['days' => 7]))->uniqueId())->toBe('recheck7:1')
            ->and((new SyncMetaConnection(1, 'recheck', null, ['days' => 30]))->uniqueId())->toBe('recheck30:1');
    });

    it('con una parte de la lectura normal esperando en la cola, la relectura igual se encola', function () {
        Queue::fake();
        Cache::lock('laravel_unique_job:App\\Jobs\\SyncMetaConnection:1', 900)->get();

        Artisan::call('meta:sync');
        Queue::assertNothingPushed();

        Artisan::call('meta:sync', ['--recheck' => 7]);
        Queue::assertPushed(SyncMetaConnection::class, 1);
        Queue::assertPushed(SyncMetaConnection::class, fn (SyncMetaConnection $j) => $j->kind === 'recheck' && $j->options === ['days' => 7]);
    });
});

describe('Espera su turno por la sincronización que corre (meta_sync_logs)', function () {
    it('una relectura nueva, con otra sincronización corriendo, vuelve a la cola en 30 s y no crea registro', function () {
        Queue::fake();
        recheckRunning('scheduled', 2);

        recheckHandle(new SyncMetaConnection(1, 'recheck', null, ['days' => 7]));

        Queue::assertPushed(SyncMetaConnection::class, 1);
        Queue::assertPushed(SyncMetaConnection::class, fn (SyncMetaConnection $j) => $j->kind === 'recheck' && $j->options === ['days' => 7]
            && $j->turns === 1 && $j->logId === null && $j->delay->equalTo(now()->addSeconds(30)));
        expect(MetaSyncLog::count())->toBe(1);
    });

    it('después de 40 vueltas (20 minutos) se rinde: no vuelve a la cola', function () {
        Queue::fake();
        recheckRunning('scheduled', 2);

        recheckHandle(new SyncMetaConnection(1, 'recheck', null, ['days' => 7], null, null, SyncMetaConnection::WAIT_TURNS));

        Queue::assertNothingPushed();
        expect(SyncMetaConnection::WAIT_TURNS)->toBe(40)
            ->and(MetaSyncLog::count())->toBe(1);
    });

    it('una que lleva 25 minutos «corriendo» ya no cuenta (se cortó): la relectura corre', function () {
        Queue::fake();
        recheckRunning('scheduled', 25);

        recheckHandle(new SyncMetaConnection(1, 'recheck', null, ['days' => 7]));

        Queue::assertNothingPushed();
        $log = MetaSyncLog::latest('id')->first();
        expect(MetaSyncLog::count())->toBe(2)
            ->and($log->kind)->toBe('recheck')
            ->and($log->details['options'])->toBe(['days' => 7]);
    });

    it('una lectura normal que llega mientras corre la relectura también espera, en vez de descartarse', function () {
        Queue::fake();
        recheckRunning('recheck', 2);

        recheckHandle(new SyncMetaConnection(1));

        Queue::assertPushed(SyncMetaConnection::class, fn (SyncMetaConnection $j) => $j->kind === 'scheduled' && $j->turns === 1
            && $j->logId === null && $j->delay->equalTo(now()->addSeconds(30)));
        expect(MetaSyncLog::count())->toBe(1);
    });

    it('una lectura normal con otra normal corriendo sigue como siempre (consigue el candado y empieza)', function () {
        Queue::fake();
        recheckRunning('scheduled', 2);

        recheckHandle(new SyncMetaConnection(1, 'manual'));

        Queue::assertNothingPushed();
        expect(MetaSyncLog::count())->toBe(2)
            ->and(MetaSyncLog::latest('id')->value('kind'))->toBe('manual');
    });
});

describe('Con el candado de la parte que corre tomado (sin filas corriendo)', function () {
    it('una relectura nueva vuelve a la cola en 30 s; una normal nueva no (la que corre ya trae los datos)', function () {
        Queue::fake();
        Cache::lock('meta-sync:1', 120)->get();

        recheckHandle(new SyncMetaConnection(1, 'recheck', null, ['days' => 30]));
        Queue::assertPushed(SyncMetaConnection::class, fn (SyncMetaConnection $j) => $j->kind === 'recheck' && $j->options === ['days' => 30]
            && $j->turns === 1 && $j->delay->equalTo(now()->addSeconds(30)));

        recheckHandle(new SyncMetaConnection(1));
        Queue::assertPushed(SyncMetaConnection::class, 1);
        expect(MetaSyncLog::count())->toBe(0);
    });

    it('una parte siguiente vuelve a los 20 s, como siempre, y conserva su vuelta', function () {
        Queue::fake();
        Cache::lock('meta-sync:1', 120)->get();
        $steps = [['type' => 'hierarchy', 'account' => 1]];

        recheckHandle(new SyncMetaConnection(1, 'recheck', null, ['days' => 7], 5, $steps, 3));

        Queue::assertPushed(SyncMetaConnection::class, fn (SyncMetaConnection $j) => $j->logId === 5 && $j->steps === $steps
            && $j->turns === 3 && $j->delay->equalTo(now()->addSeconds(20)));
    });
});

describe('Revisión de la .224: los trabajos que ya estaban en la cola al publicar', function () {
    it('un trabajo guardado por el código de antes (sin «turns») se abre y corre con 0 vueltas', function () {
        Queue::fake();
        // Lo que guardó la cola antes de publicar la .224: la misma clase, sin la propiedad «turns»
        $viejo = preg_replace('/s:5:"turns";i:0;/', '', serialize(new SyncMetaConnection(1, 'recheck', null, ['days' => 7])), 1, $quitadas);
        $viejo = preg_replace_callback('/^O:(\d+):"([^"]+)":(\d+):/', fn ($m) => "O:{$m[1]}:\"{$m[2]}\":" . ((int) $m[3] - 1) . ':', $viejo);
        expect($quitadas)->toBe(1);

        $job = unserialize($viejo);
        expect($job->turns)->toBe(0);
        // con otra sincronización corriendo, vuelve a la cola con su primera vuelta (no se corta con un error)
        DB::table('meta_sync_logs')->insert(['meta_connection_id' => 1, 'kind' => 'scheduled', 'status' => 'running', 'started_at' => now()->subMinutes(2)]);
        recheckHandle($job);
        Queue::assertPushed(SyncMetaConnection::class, fn (SyncMetaConnection $j) => $j->kind === 'recheck' && $j->turns === 1);
    });
});

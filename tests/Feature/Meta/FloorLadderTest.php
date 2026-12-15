<?php

use App\Analysis\UrgentListProbe;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Meta\Apply\ApplyRules;
use App\Services\Meta\Apply\FakeChangeGateway;
use App\Services\Meta\CampaignCityCheck;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Decisions\Rules\CampaignRules;
use App\Services\Meta\Upload\MetaWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// .220 (dueño, 11/12/2026: "si no está dando dinero en 3 días, deberíamos lanzar un batch nuevo. Si en los próximos 2 días no se
// recupera, pues deberíamos bajar el presupuesto a $25 por día y darle 48 horas cerradas. Si todavía sigue sin ser rentable, pues
// entonces ahí sí pausamos la campaña"; y "arregla ese error de box beat… y asegúrate que no vuelva a pasar con ningún producto").

describe('.220: lo que se hizo desde que empezó a perder (PHP puro)', function () {
    // FlexiStep Caracas: pierde desde la ventana del 06 al 08/12 (racha desde el 08/12); entró B0187 el 07/12 y el 11/12 la bajaste a $30
    $h = ['daily' => ['2026-12-04' => ['spend' => 100.14, 'purchases' => 17], '2026-12-05' => ['spend' => 100.86, 'purchases' => 17],
        '2026-12-06' => ['spend' => 136.56, 'purchases' => 19], '2026-12-07' => ['spend' => 106.36, 'purchases' => 23], '2026-12-08' => ['spend' => 108.84, 'purchases' => 15],
        '2026-12-09' => ['spend' => 90.09, 'purchases' => 11], '2026-12-10' => ['spend' => 100.18, 'purchases' => 13]],
        'new_ads' => ['2026-12-04', '2026-12-07'], 'budget_events' => [['at' => '2026-12-11 08:00:00', 'date' => '2026-12-11', 'from' => 106.8, 'to' => 30.0]]];

    it('el último batch, la última bajada, los últimos 2 días cerrados y todo el tiempo perdido', function () use ($h) {
        $l = MetaDecisions::ladder($h, ['adsets' => []], '1', '2026-12-08', '2026-12-10', 2);

        expect($l['since'])->toBe('2026-12-06')
            ->and($l['batch'])->toBe(['date' => '2026-12-07', 'closed' => 3, 'name' => null])
            ->and($l['lowered'])->toBe(['date' => '2026-12-11', 'closed' => 0, 'from' => 106.8, 'to' => 30.0])
            ->and($l['recent'])->toBe(['spend' => 190.27, 'purchases' => 24.0])
            ->and($l['span'])->toBe(['days' => 5, 'spend' => 542.03, 'purchases' => 81.0])
            // .233 (meta-ads-3): sin el pedido anotado de verdad, no hay día del pedido (la .221 lo calculaba: el 09/12)
            ->and($l['asked'])->toBeNull()->and($l['blocked'])->toBeNull();
        // sin racha, no hay escalera
        expect(MetaDecisions::ladder($h, ['adsets' => []], '1', null, '2026-12-10', 2))->toBeNull();
    });

    it('.233: el día del pedido urgente es el que quedó anotado (meta_batch_asks), si es de esta racha; o por qué no se pudo pedir', function () use ($h) {
        $con = fn (?array $ask) => MetaDecisions::ladder($h, ['adsets' => []], '1', '2026-12-08', '2026-12-10', 2, INF, $ask);

        expect($con(['status' => 'asked', 'asked_on' => '2026-12-09'])['asked'])->toBe(['date' => '2026-12-09', 'closed' => 1])
            // de antes de esta racha (desde el 06/12): no cuenta
            ->and($con(['status' => 'asked', 'asked_on' => '2026-12-01'])['asked'])->toBeNull()
            ->and($con(['status' => 'blocked', 'blocked_reason' => 'X', 'blocked_on' => '2026-12-10'])['blocked'])->toBe('X')
            ->and($con(['status' => 'blocked', 'blocked_reason' => 'X', 'blocked_on' => '2026-12-10'])['asked'])->toBeNull()
            ->and($con(['status' => 'blocked', 'blocked_reason' => 'X', 'blocked_on' => '2026-12-02'])['blocked'])->toBeNull();
    });

    it('.233, el tope: desde cuándo sigue bloqueado, sus días cerrados y lo que gastó y vendió en esos días', function () use ($h) {
        $con = fn (array $ask) => MetaDecisions::ladder($h, ['adsets' => []], '1', '2026-12-08', '2026-12-10', 2, INF, ['status' => 'blocked', 'blocked_reason' => 'X',
            'blocked_on' => '2026-12-10'] + $ask)['blocked_for'];

        // bloqueado desde el 08/12: sus días cerrados son el 09 y el 10
        expect($con(['blocked_since' => '2026-12-08']))->toBe(['since' => '2026-12-08', 'closed' => 2, 'spend' => 190.27, 'purchases' => 24.0])
            // de antes de esta racha (desde el 06/12): cuenta desde la racha
            ->and($con(['blocked_since' => '2026-12-01']))->toBe(['since' => '2026-12-06', 'closed' => 4, 'spend' => 405.47, 'purchases' => 62.0])
            // sin el día en que empezó: desde el último en que se vio bloqueado
            ->and($con([]))->toBe(['since' => '2026-12-10', 'closed' => 0, 'spend' => 0.0, 'purchases' => 0.0])
            ->and(MetaDecisions::ladder($h, ['adsets' => []], '1', '2026-12-08', '2026-12-10', 2)['blocked_for'])->toBeNull();
    });

    it('revisión de la .233, el tope: una racha de más de 30 días (CampaignRules::streak mira 30) no corre el día en que empezó el bloqueo', function () {
        // pierde todos los días desde el 10/11; ayer, 31/12: la racha llega a su máximo (desde el 02/12) y sigue más atrás
        $daily = [];
        for ($d = '2026-11-10'; $d <= '2026-12-31'; $d = date('Y-m-d', strtotime("{$d} +1 day"))) {
            $daily[$d] = ['spend' => 25.0, 'purchases' => 2.0];
        }
        $start = CampaignRules::streak($daily, 8.83, '2026-12-31')['start'];
        $ask = ['status' => 'blocked', 'blocked_reason' => 'X', 'blocked_on' => '2026-12-31', 'blocked_since' => '2026-11-25'];
        $l = MetaDecisions::ladder(['daily' => $daily], ['adsets' => []], '1', $start, '2026-12-31', 2, INF, $ask);

        expect($start)->toBe('2026-12-02')
            // bloqueado desde el 25/11: 36 días cerrados (antes se cortaba en el inicio de la ventana y nunca pasaba de 31)
            ->and($l['blocked_for'])->toBe(['since' => '2026-11-25', 'closed' => 36, 'spend' => 900.0, 'purchases' => 72.0]);
        // un tope de 40: al día siguiente la fecha para pausar no se corre (antes se corría un día cada día)
        $daily['2027-01-01'] = ['spend' => 25.0, 'purchases' => 2.0];
        $l2 = MetaDecisions::ladder(['daily' => $daily], ['adsets' => []], '1', CampaignRules::streak($daily, 8.83, '2027-01-01')['start'], '2027-01-01', 2, INF,
            ['blocked_on' => '2027-01-01'] + $ask);
        expect($l2['blocked_for']['since'])->toBe('2026-11-25')->and($l2['blocked_for']['closed'])->toBe(37);
    });

    // .233 (meta-ads-7; dueño, 14/12/2026: "solo cuenta como «ya probé el mínimo» una bajada que dejó el presupuesto en $30 o menos")
    it('.233: solo una bajada a $30 o menos es el paso del mínimo; un −10 % a mano o «Devolver la subida», no', function () use ($h) {
        $con = fn (array $events, float $max = 30.0) => MetaDecisions::ladder(['budget_events' => $events] + $h, ['adsets' => []], '1', '2026-12-08', '2026-12-10', 2, $max)['lowered'];
        $ev = fn (string $date, float $from, float $to) => ['at' => "{$date} 08:00:00", 'date' => $date, 'from' => $from, 'to' => $to];

        expect($con([$ev('2026-12-09', 106.8, 96.12)]))->toBeNull()
            ->and($con([$ev('2026-12-11', 106.8, 30.0)]))->toBe(['date' => '2026-12-11', 'closed' => 0, 'from' => 106.8, 'to' => 30.0])
            // a $30, otra vez a $36 y un −10 % a $32,40: cuenta la de $30
            ->and($con([$ev('2026-12-09', 106.8, 30.0), $ev('2026-12-10', 30.0, 36.0), $ev('2026-12-11', 36.0, 32.4)]))
            ->toBe(['date' => '2026-12-09', 'closed' => 1, 'from' => 106.8, 'to' => 30.0])
            // con el mínimo en $35, una bajada a $35 cuenta (plan() le pasa el mayor de los dos)
            ->and($con([$ev('2026-12-09', 106.8, 35.0)], max(30.0, 35.0)))->toBe(['date' => '2026-12-09', 'closed' => 1, 'from' => 106.8, 'to' => 35.0])
            ->and($con([$ev('2026-12-09', 106.8, 35.0)]))->toBeNull();
    });
});

describe('.220: bajar al mínimo es la única bajada de más de un 20 % de una vez', function () {
    $ctx = fn (array $c) => ApplyRules::refusals($c + ['on' => true, 'can_write' => true, 'today' => true, 'latest' => true, 'marked' => null, 'kind' => 'decrease',
        'from' => 106.8, 'to' => 25.0, 'currency' => 'USD', 'live' => ['status' => 'ACTIVE', 'daily_budget' => '10680'], 'live_error' => null, 'new_ads' => 0,
        'recent' => false, 'min_spend' => 0.0]);

    it('con la marca de la escalera se puede; sin ella, no; y nunca para subir', function () use ($ctx) {
        expect($ctx(['floor' => true]))->toBe([])
            ->and($ctx([])[0])->toBe('El cambio es de más de 20 %: tu regla es nunca más de 20 % de una vez.')
            ->and($ctx(['floor' => true, 'kind' => 'scale', 'from' => 25.0, 'to' => 106.8])[0])->toStartWith('El cambio es de más de 20 %');

        $fake = new FakeChangeGateway();
        $fake->campaignBudget('120300000000001', 10680, 2500, true);
        expect(fn () => $fake->campaignBudget('120300000000001', 10680, 2500))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $fake->campaignBudget('120300000000001', 2500, 10680, true))->toThrow(InvalidArgumentException::class)
            ->and(fn () => (new MetaWriter('token'))->campaignBudget('120300000000001', 2500, 10680, true))->toThrow(InvalidArgumentException::class);
    });

    it('la misión de bajar al mínimo lleva la marca hasta «Aprobar y cambiar en Meta»', function () {
        $budget = (new ReflectionClass(\App\Services\Meta\Analysis\UrgentList::class))->getMethod('budget');
        expect($budget->invoke(null, 'decrease', ['from' => 106.8, 'to' => 25.0, 'floor' => true], '120300000000001', false))
            ->toBe(['campaign' => '120300000000001', 'from' => 106.8, 'to' => 25.0, 'floor' => true])
            ->and($budget->invoke(null, 'decrease', ['from' => 40.0, 'to' => 32.0], '120300000000001', false))->not->toHaveKey('floor');
    });
});

describe('.220: la campaña que tiene otra ciudad que la de su nombre se corrige sola', function () {
    beforeEach(function () {
        Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('names');
            $t->string('surnames')->nullable();
            $t->unsignedBigInteger('role_id')->nullable();
            $t->timestamp('deactivated_at')->nullable();
            $t->timestamps();
        });
        Schema::create('cities', fn ($t) => [$t->id(), $t->string('name')]);
        Schema::create('meta_campaigns', function ($t) {
            $t->id();
            $t->unsignedBigInteger('meta_ad_account_id');
            $t->string('meta_id');
            $t->string('name')->nullable();
            $t->unsignedBigInteger('city_id')->nullable();
            $t->timestamp('missing_since')->nullable();
            $t->timestamps();
        });
        DB::table('roles')->insert([['id' => 1, 'description' => 'Admin']]);
        DB::table('users')->insert([['id' => 1, 'names' => 'Jose', 'role_id' => 1]]);
        DB::table('cities')->insert([['id' => 1, 'name' => 'Distrito Capital'], ['id' => 2, 'name' => 'Aragua'], ['id' => 3, 'name' => 'Carabobo'], ['id' => 4, 'name' => 'Valencia']]);
        DB::table('meta_campaigns')->insert([
            ['id' => 1, 'meta_ad_account_id' => 7, 'meta_id' => '101', 'name' => 'BOXBEAT | CBOBO | CBO | 26/11/2026 CPA 15,8 BE 22,8', 'city_id' => 1],
            ['id' => 2, 'meta_ad_account_id' => 7, 'meta_id' => '102', 'name' => 'BOXBEAT | CCS | CBO | 26/11/2026 CPA 15,8 BE 22,8', 'city_id' => 1],
            // sin la regla de nombres: no se toca
            ['id' => 3, 'meta_ad_account_id' => 7, 'meta_id' => '103', 'name' => 'Escala FlexiStep CBO Caracas 28/08/2026 CPA 3,10', 'city_id' => 2],
            // un código que no es de ninguna ciudad: no se toca
            ['id' => 4, 'meta_ad_account_id' => 7, 'meta_id' => '104', 'name' => 'TERMAFIT | ZULIA | CBO | 03/11/2026', 'city_id' => 1],
            ['id' => 5, 'meta_ad_account_id' => 7, 'meta_id' => '105', 'name' => 'COMPRIMAX | MCAY | CBO | HV', 'city_id' => 2],
        ]);
        Notification::fake();
    });

    it('BoxBeat «CBOBO» en Distrito Capital pasa a Carabobo (no a Valencia), y te avisa; lo demás queda igual', function () {
        $fixed = CampaignCityCheck::run();

        expect($fixed)->toBe([['campaign' => 'BOXBEAT | CBOBO | CBO | 26/11/2026 CPA 15,8 BE 22,8', 'from' => 'Distrito Capital', 'to' => 'Carabobo']])
            ->and(DB::table('meta_campaigns')->orderBy('id')->pluck('city_id')->all())->toBe([3, 1, 2, 1, 2]);
        Notification::assertSentTo(User::find(1), MetaWorkNotification::class, fn ($n) => $n->toDatabase(User::find(1))['message']
            === 'Corregí la ciudad de «BOXBEAT | CBOBO | CBO | 26/11/2026 CPA 15,8 BE 22,8»: el nombre dice Carabobo y estaba en Distrito Capital. Desde ahora el análisis la juzga con los números de Carabobo.');

        // la segunda vez ya no hay nada que corregir
        expect(CampaignCityCheck::run())->toBe([]);
    });

    it('corre en cada sincronización con Meta, después de clasificar', function () {
        $sync = file_get_contents(app_path('Services/Meta/MetaHierarchySync.php'));

        expect(strpos($sync, 'CampaignCityCheck::run($account->id)'))->toBeGreaterThan(strpos($sync, 'CampaignAutoClassifier::run($account->id)'));
    });
});

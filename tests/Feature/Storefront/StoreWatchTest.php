<?php

use App\Models\CalendarDay;
use App\Models\CalendarMark;
use App\Models\LandingOutage;
use App\Models\LandingWatch;
use App\Models\Setting;
use App\Models\StoreDomain;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use App\Services\Storefront\StoreWatch;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Tests\Support\TiendaBase;

// tienda-11 (dueño, 14/12/2026): cada 10 minutos el sistema abre la landing de cada producto con campañas prendidas; si no
// abre en dos vueltas seguidas, suena la campanita de los Admin y sale en «Tu día» (un tropiezo de un minuto no avisa). Nada
// sale a internet (Http::fake). Diciembre de 2026: lunes 14, domingo 20. Las horas, de Venezuela.

const VIGIA_COMPRIMAX = 'https://www.nuviora.shop/products/comprimax';
const VIGIA_BUNICARE = 'https://www.nuviora.shop/products/bunicare';
const VIGIA_DRAIN = 'https://www.nuviora.shop/products/drainblast';
const VIGIA_CONTROL = 'https://www.google.com/generate_204';

beforeEach(function () {
    TiendaBase::esquema();
    // Lo que contesta cada dirección: una lista, una respuesta por pedido (la última se repite)
    $this->web = [VIGIA_COMPRIMAX => ['ok'], VIGIA_BUNICARE => ['ok'], VIGIA_DRAIN => ['ok'], VIGIA_CONTROL => [204]];
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $url = preg_replace('/\?.*$/', '', $request->url());
        $list = $this->web[$url] ?? null;
        if ($list === null) {
            return null;
        }
        $answer = count($list) > 1 ? array_shift($this->web[$url]) : $list[0];

        return match ($answer) {
            'ok' => Http::response('<html><script src="https://cdn.shopify.com/s/files/x.js"></script></html>', 200),
            'otra' => Http::response('<html>Este dominio está a la venta</html>', 200),
            'filtro' => Http::response('<title>Verifying your connection...</title>', 403, ['Cf-Mitigated' => 'challenge']),
            'connect' => Http::failedConnection()($request),
            'timeout' => Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out after 15001 milliseconds', $request->toPsrRequest())),
            'sin_conectar' => Create::rejectionFor(new ConnectException('cURL error 28: Connection timed out after 10001 milliseconds', $request->toPsrRequest())),
            default => Http::response('', (int) $answer),
        };
    });
    Notification::fake();
    Sleep::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 09:30:00'));
    $this->admin = TiendaBase::usuario('Dueño');
    $this->otroAdmin = TiendaBase::usuario('Socio');
    $this->viejo = TiendaBase::usuario('Exprogramador', 'Admin', false);
    $this->gerente = TiendaBase::usuario('Gerente', 'Gerente');
    $this->comprimax = TiendaBase::anuncio('Comprimax', VIGIA_COMPRIMAX . '?utm_source=fb&fbclid=x');
});

/** Una vuelta del vigilante a esa hora (de Venezuela). */
function vigiaVuelta($test, string $at, bool $dry = false): array
{
    $test->travelTo(CarbonImmutable::parse("2026-12-14 {$at}:00"));

    return app(StoreWatch::class)->run(CarbonImmutable::now(), $dry);
}

/** Los textos de la campanita que recibió ese usuario. */
function vigiaAvisos($user, string $type = 'store_down'): array
{
    return Notification::sent($user, MetaWorkNotification::class)->map(fn (MetaWorkNotification $n) => $n->toDatabase($user))
        ->filter(fn (array $d) => $d['type'] === $type)->pluck('message')->values()->all();
}

/** La tarea «La landing no abre» de hoy en «Tu día» (o null). */
function vigiaTarea(): ?array
{
    $today = app(Calendar::class)->today(CarbonImmutable::now(), true);

    return collect($today['items'])->firstWhere('item_key', 'rule:store_down');
}

/** Dos vueltas seguidas sin abrir (la de $at y la de 10 minutos después): ahí se da por caída. */
function vigiaCae($test, string $at): void
{
    vigiaVuelta($test, $at);
    vigiaVuelta($test, CarbonImmutable::parse("2026-12-14 {$at}:00")->addMinutes(10)->format('H:i'));
}

describe('Abre y cae', function () {
    it('abre: nada que decir; no abre: la pide otra vez a los 10 segundos y, si en la vuelta siguiente sigue igual, avisa a cada Admin activo una sola vez', function () {
        vigiaVuelta($this, '09:30');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === VIGIA_COMPRIMAX && str_contains($r->header('User-Agent')[0] ?? '', 'NuvioraVigilante'));
        expect(LandingWatch::sole()->state)->toBe('up')
            ->and(vigiaAvisos($this->admin))->toBe([])
            ->and(vigiaTarea())->toBeNull();
        Sleep::assertNeverSlept();

        // el primer fallo: todavía no avisa
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaVuelta($this, '09:40');
        Http::assertSentCount(3); // la primera vuelta y dos pedidos de esta, sin la página de control
        Sleep::assertSleptTimes(1);
        Sleep::assertSlept(fn ($d) => (int) $d->totalSeconds === 10);
        $w = LandingWatch::sole();
        expect($w->state)->toBe('failing')
            ->and($w->failing_since->format('H:i'))->toBe('09:40')
            ->and($w->down_since)->toBeNull()
            ->and($w->last_error)->toBe('Respondió con error 503.')
            ->and(vigiaAvisos($this->admin))->toBe([])
            ->and(vigiaTarea())->toBeNull();

        // 10 minutos después sigue sin abrir: caída desde el primer fallo
        vigiaVuelta($this, '09:50');
        $w = LandingWatch::sole();
        expect($w->state)->toBe('down')
            ->and($w->down_since->format('H:i'))->toBe('09:40')
            ->and($w->failing_since)->toBeNull()
            ->and($w->notified_down_at->format('H:i'))->toBe('09:50');
        $texto = 'La landing de Comprimax no abre desde las 9:40 (hora de Venezuela): Respondió con error 503. Sus anuncios siguen gastando: revisa la tienda.';
        expect(vigiaAvisos($this->admin))->toBe([$texto])
            ->and(vigiaAvisos($this->otroAdmin))->toBe([$texto])
            ->and(vigiaAvisos($this->viejo))->toBe([])
            ->and(vigiaAvisos($this->gerente))->toBe([]);
        Notification::assertSentTo($this->admin, MetaWorkNotification::class, fn ($n) => $n->toDatabase($this->admin)['url'] === '/calendario');

        // sigue sin abrir: no hay campanita nueva
        vigiaVuelta($this, '10:00');
        expect(vigiaAvisos($this->admin))->toHaveCount(1);
        $t = vigiaTarea();
        expect($t['status'])->toBe('pending')
            ->and($t['title'])->toBe('La landing de Comprimax no abre')
            ->and($t['priority'])->toBe('alta')
            ->and($t['minutes'])->toBe(5)
            ->and($t['actions'])->toBe([['label' => 'Ir a Landings', 'link' => '/meta-ads/landings']])
            ->and($t['lines'][0]['note'])->toContain('Respondió con error 503. · desde las 9:40 · ' . VIGIA_COMPRIMAX);
        expect(app(Calendar::class)->today(CarbonImmutable::now(), true)['counts']['pending'])->toBe(1);
    });

    it('un tropiezo de un minuto no avisa: no abre dos veces y en la vuelta siguiente ya abre', function () {
        $this->web[VIGIA_COMPRIMAX] = [503, 503, 'ok'];
        vigiaVuelta($this, '09:40');
        expect(LandingWatch::sole()->state)->toBe('failing')
            ->and(vigiaAvisos($this->admin))->toBe([])
            ->and(vigiaTarea())->toBeNull();

        vigiaVuelta($this, '09:50');
        $w = LandingWatch::sole();
        expect($w->state)->toBe('up')
            ->and($w->failing_since)->toBeNull()
            ->and($w->down_since)->toBeNull()
            ->and($w->recovered_at)->toBeNull()
            ->and($w->last_error)->toBeNull()
            ->and(vigiaAvisos($this->admin))->toBe([])
            ->and(vigiaAvisos($this->otroAdmin))->toBe([])
            ->and(vigiaTarea())->toBeNull();
    });

    it('un primer fallo viejo (el vigilante no corrió) no confirma nada: se cuenta otra vez desde el fallo nuevo', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaVuelta($this, '09:40');
        vigiaVuelta($this, '11:00');
        expect(LandingWatch::sole()->state)->toBe('failing')
            ->and(LandingWatch::sole()->failing_since->format('H:i'))->toBe('11:00')
            ->and(vigiaAvisos($this->admin))->toBe([]);

        vigiaVuelta($this, '11:10');
        expect(LandingWatch::sole()->state)->toBe('down')
            ->and(LandingWatch::sole()->down_since->format('H:i'))->toBe('11:00')
            ->and(vigiaAvisos($this->admin)[0])->toStartWith('La landing de Comprimax no abre desde las 11:00');
    });

    it('vuelve a abrir: la tarea se tilda sola con cuánto estuvo sin abrir; un tropiezo después no la cambia', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        $this->web[VIGIA_COMPRIMAX] = ['ok'];
        vigiaVuelta($this, '10:10');
        $w = LandingWatch::sole();
        expect($w->state)->toBe('up')
            ->and($w->recovered_at->format('H:i'))->toBe('10:10')
            ->and(vigiaAvisos($this->admin))->toHaveCount(1);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:15:00'));
        $t = vigiaTarea();
        expect($t['status'])->toBe('done')
            ->and($t['title'])->toBe('La landing de Comprimax volvió a abrir')
            ->and($t['mark']['note'])->toBe('Volvió a abrir a las 10:10 (estuvo cerca de 30 min sin abrir). Motivo: Respondió con error 503.');

        // un fallo suelto después: «Tu día» sigue igual (ni pendiente ni otra hora)
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaVuelta($this, '11:00');
        expect(LandingWatch::sole()->state)->toBe('failing')
            ->and(vigiaTarea()['mark']['note'])->toBe('Volvió a abrir a las 10:10 (estuvo cerca de 30 min sin abrir). Motivo: Respondió con error 503.');
        $this->web[VIGIA_COMPRIMAX] = ['ok'];
        vigiaVuelta($this, '11:10');
        expect(LandingWatch::sole()->recovered_at->format('H:i'))->toBe('10:10')
            ->and(LandingWatch::sole()->down_since->format('H:i'))->toBe('09:40')
            ->and(vigiaTarea()['mark']['note'])->toBe('Volvió a abrir a las 10:10 (estuvo cerca de 30 min sin abrir). Motivo: Respondió con error 503.')
            ->and(vigiaAvisos($this->admin))->toHaveCount(1);
    });

    it('en «Tu hora» de Portugal, la campanita dice la hora de Portugal', function () {
        Setting::set('calendar', Setting::get('calendar') + ['timezone' => 'Europe/Lisbon']);
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        expect(vigiaAvisos($this->admin)[0])->toStartWith('La landing de Comprimax no abre desde las 13:40 (hora de Portugal)');
        expect(vigiaTarea()['details'])->toContain('desde las 13:40 (hora de Portugal)');
    });
});

describe('Tildada a mano', function () {
    it('si la tildaste y después cae otra, vuelve a quedar pendiente (cuando se confirma la caída)', function () {
        $buni = TiendaBase::anuncio('BuniCare', VIGIA_BUNICARE);
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
        app(Calendar::class)->mark('rule:store_down', '2026-12-14', 'done', null, $this->admin);
        expect(vigiaTarea()['status'])->toBe('done');

        $this->web[VIGIA_COMPRIMAX] = ['ok'];
        vigiaVuelta($this, '10:10');
        expect(CalendarMark::count())->toBe(1);

        $this->web[VIGIA_BUNICARE] = [503];
        vigiaVuelta($this, '20:00');
        expect(CalendarMark::count())->toBe(1); // el primer fallo todavía no la cambia
        vigiaVuelta($this, '20:10');
        expect(CalendarMark::where('item_key', 'rule:store_down')->whereDate('occurs_on', '2026-12-14')->exists())->toBeFalse();
        $t = vigiaTarea();
        expect($t['status'])->toBe('pending')
            ->and($t['title'])->toBe('La landing de BuniCare no abre');
    });

    it('lo mismo si la habías descartado hoy; con --dry-run la marca no se borra', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        app(Calendar::class)->mark('rule:store_down', '2026-12-14', 'dismissed', null, $this->admin);
        $this->web[VIGIA_COMPRIMAX] = ['ok'];
        vigiaVuelta($this, '10:10');

        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaVuelta($this, '10:20', true);
        vigiaVuelta($this, '10:30', true);
        expect(CalendarMark::count())->toBe(1)
            ->and(LandingWatch::sole()->state)->toBe('up');

        vigiaCae($this, '10:40');
        expect(CalendarMark::count())->toBe(0)
            ->and(vigiaTarea()['status'])->toBe('pending');
    });
});

describe('La campanita no se repite', function () {
    it('la misma landing que vuelve a caer antes de 60 minutos no suena otra vez (la tarea igual vuelve a pendiente)', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40'); // suena a las 9:50
        $this->web[VIGIA_COMPRIMAX] = ['ok'];
        vigiaVuelta($this, '10:10');
        app(Calendar::class)->mark('rule:store_down', '2026-12-14', 'done', null, $this->admin);

        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '10:20'); // caída confirmada a las 10:30: 40 minutos después del aviso
        expect(LandingWatch::sole()->state)->toBe('down')
            ->and(vigiaAvisos($this->admin))->toHaveCount(1)
            ->and(CalendarMark::count())->toBe(0);

        $this->web[VIGIA_COMPRIMAX] = ['ok'];
        vigiaVuelta($this, '11:40');
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '11:50'); // confirmada a las 12:00: 130 minutos después del último aviso
        expect(vigiaAvisos($this->admin))->toHaveCount(2)
            ->and(vigiaAvisos($this->admin)[1])->toStartWith('La landing de Comprimax no abre desde las 11:50');
    });
});

describe('Reintento y página de control', function () {
    it('falla y a los 10 segundos abre: no pasa nada', function () {
        $this->web[VIGIA_COMPRIMAX] = [500, 'ok'];
        vigiaVuelta($this, '09:40');
        expect(LandingWatch::sole()->state)->toBe('up')
            ->and(LandingWatch::sole()->failing_since)->toBeNull()
            ->and(vigiaAvisos($this->admin))->toBe([]);
        Sleep::assertSleptTimes(1);
    });

    it('falla la conexión y la página de control tampoco responde: el problema es del servidor, no cambia nada', function () {
        vigiaVuelta($this, '09:30');
        $this->web[VIGIA_COMPRIMAX] = ['connect'];
        $this->web[VIGIA_CONTROL] = ['connect'];
        $r = vigiaVuelta($this, '09:40');
        expect($r['offline'])->toBeTrue()
            ->and(LandingWatch::sole()->state)->toBe('up')
            ->and(vigiaAvisos($this->admin))->toBe([]);
        Http::assertSent(fn (Request $req) => $req->url() === VIGIA_CONTROL);
        vigiaVuelta($this, '09:50');
        expect(LandingWatch::sole()->state)->toBe('up')
            ->and(vigiaAvisos($this->admin))->toBe([]);
    });

    it('falla la conexión pero el control responde: no abre, con su motivo; tardar más de 15 segundos también', function () {
        $this->web[VIGIA_COMPRIMAX] = ['connect'];
        vigiaVuelta($this, '09:40');
        expect(LandingWatch::sole()->last_error)->toBe('No se pudo conectar con la página (el dominio o el servidor no responden).')
            ->and(vigiaAvisos($this->admin))->toBe([]);
        vigiaVuelta($this, '09:50');
        expect(LandingWatch::sole()->state)->toBe('down')
            ->and(vigiaAvisos($this->admin))->toHaveCount(1);

        LandingWatch::query()->delete();
        $this->web[VIGIA_COMPRIMAX] = ['timeout'];
        vigiaVuelta($this, '10:00');
        expect(LandingWatch::sole()->last_error)->toBe('Tardó más de 15 segundos en responder.');

        // si ni siquiera llegó a conectar en 10 segundos, es «no se pudo conectar», no «tardó»
        LandingWatch::query()->delete();
        $this->web[VIGIA_COMPRIMAX] = ['sin_conectar'];
        vigiaVuelta($this, '10:10');
        expect(LandingWatch::sole()->last_error)->toBe('No se pudo conectar con la página (el dominio o el servidor no responden).');
    });

    it('una página que no es de Shopify no abre; un 429 no concluye nada (ni siquiera corta la cuenta de las dos vueltas)', function () {
        $this->web[VIGIA_COMPRIMAX] = ['otra'];
        vigiaVuelta($this, '09:40');
        expect(LandingWatch::sole()->last_error)->toBe('Abre una página que no es tu tienda (puede ser la del dominio vencido).');

        $this->web[VIGIA_COMPRIMAX] = [429];
        vigiaVuelta($this, '09:50');
        expect(LandingWatch::sole()->state)->toBe('failing')
            ->and(LandingWatch::sole()->last_checked_at->format('H:i'))->toBe('09:50')
            ->and(vigiaAvisos($this->admin))->toBe([]);

        $this->web[VIGIA_COMPRIMAX] = ['otra'];
        vigiaVuelta($this, '10:00');
        expect(LandingWatch::sole()->state)->toBe('down')
            ->and(LandingWatch::sole()->down_since->format('H:i'))->toBe('09:40');

        $this->web[VIGIA_COMPRIMAX] = [429];
        vigiaVuelta($this, '10:10');
        expect(LandingWatch::sole()->state)->toBe('down')
            // esta vuelta no la pudo revisar: queda la hora de la última vez que sí
            ->and(LandingWatch::sole()->last_checked_at->format('H:i'))->toBe('10:00');
    });
});

describe('Varias landings, anuncios apagados y el interruptor', function () {
    it('dos que caen en la misma vuelta: un solo aviso por Admin', function () {
        TiendaBase::anuncio('BuniCare', VIGIA_BUNICARE);
        TiendaBase::anuncio('DrainBlast', VIGIA_DRAIN); // esta sí abre
        $this->web[VIGIA_COMPRIMAX] = [503];
        $this->web[VIGIA_BUNICARE] = [404];
        vigiaCae($this, '09:40');
        expect(vigiaAvisos($this->admin))->toBe(['No abren 2 landings desde las 9:40 (hora de Venezuela). Comprimax: Respondió con error 503. BuniCare: La página no existe (error 404): ¿se borró el producto o cambió su dirección? Sus anuncios siguen gastando: revisa la tienda.']);
        expect(vigiaTarea()['title'])->toBe('2 landings no abren');
    });

    it('con el anuncio, la campaña o la cuenta apagados no se revisa nada; la que estaba caída pasa a «off» y deja «Tu día»', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        expect(vigiaTarea())->not->toBeNull();

        foreach ([
            fn () => DB::table('meta_ads')->update(['effective_status' => 'PAUSED']),
            fn () => DB::table('meta_campaigns')->update(['effective_status' => 'PAUSED']),
            fn () => DB::table('meta_ad_accounts')->update(['is_active' => false]),
        ] as $i => $turnOff) {
            DB::table('meta_ads')->update(['effective_status' => 'ACTIVE']);
            DB::table('meta_campaigns')->update(['effective_status' => 'ACTIVE']);
            DB::table('meta_ad_accounts')->update(['is_active' => true]);
            $turnOff();
            $before = count(Http::recorded());
            vigiaVuelta($this, '10:0' . $i);
            expect(count(Http::recorded()))->toBe($before);
            expect(LandingWatch::sole()->state)->toBe('off')
                ->and(vigiaTarea())->toBeNull();
        }
    });

    it('con «La landing no abre» apagado en «Recordatorios fijos» no pide ninguna página', function () {
        TiendaBase::calendario(['store_domain', 'landing_revert']);
        $r = vigiaVuelta($this, '09:40');
        expect($r['enabled'])->toBeFalse();
        Http::assertNothingSent();
        expect(LandingWatch::count())->toBe(0);
    });

    it('--dry-run no guarda filas ni avisa; la vuelta de verdad anota el dominio que vio', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        $r = vigiaVuelta($this, '09:40', true);
        expect($r['checked'][0])->toMatchArray(['product' => 'Comprimax', 'ok' => false, 'reason' => 'Respondió con error 503.'])
            ->and(LandingWatch::count())->toBe(0)
            ->and(StoreDomain::count())->toBe(0)
            ->and(vigiaAvisos($this->admin))->toBe([]);

        vigiaVuelta($this, '09:50');
        expect(StoreDomain::sole()->domain)->toBe('nuviora.shop')
            ->and(StoreDomain::sole()->last_seen_at->format('H:i'))->toBe('09:50');
    });

    it('el comando dice qué abre y qué no', function () {
        TiendaBase::anuncio('BuniCare', VIGIA_BUNICARE);
        $this->web[VIGIA_BUNICARE] = [503];
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:40:00'));
        $this->artisan('tienda:vigilar', ['--dry-run' => true])
            ->expectsOutputToContain('Comprimax · abre')
            ->expectsOutputToContain('BuniCare · no abre: Respondió con error 503.')
            ->assertSuccessful();
        TiendaBase::calendario([]);
        $this->artisan('tienda:vigilar')->expectsOutputToContain('Apagado')->assertSuccessful();
    });
});

describe('El motivo de cada falla queda guardado (dueño, 22/12/2026)', function () {
    it('desde el primer fallo hasta que vuelve a abrir, con cada motivo distinto y lo técnico', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaVuelta($this, '09:40');
        $o = LandingOutage::sole();
        expect($o->failed_at->format('H:i'))->toBe('09:40')->and($o->confirmed_at)->toBeNull()->and($o->ended_at)->toBeNull()
            ->and($o->reasons)->toBe([['at' => '2026-12-14 09:40:00', 'reason' => 'Respondió con error 503.', 'detail' => 'HTTP 503']]);

        vigiaVuelta($this, '09:50');
        $this->web[VIGIA_COMPRIMAX] = ['timeout'];
        vigiaVuelta($this, '10:00');
        $o = LandingOutage::sole();
        expect($o->confirmed_at->format('H:i'))->toBe('09:50')
            ->and($o->reason)->toBe('Tardó más de 15 segundos en responder.')
            ->and(array_column($o->reasons, 'at'))->toBe(['2026-12-14 09:40:00', '2026-12-14 10:00:00'])
            ->and($o->reasons[1]['detail'])->toBe('cURL error 28: Operation timed out after 15001 milliseconds');

        $this->web[VIGIA_COMPRIMAX] = ['ok'];
        vigiaVuelta($this, '10:10');
        expect(LandingOutage::sole()->ended_at->format('H:i'))->toBe('10:10')
            ->and(LandingOutage::sole()->reason)->toBe('Tardó más de 15 segundos en responder.')
            ->and(LandingWatch::sole()->last_error)->toBeNull();
    });

    it('un tropiezo también queda, sin aviso; un primer fallo viejo empieza otra; anuncios apagados la cierran; a los 90 días se borra', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaVuelta($this, '09:40');
        vigiaVuelta($this, '11:00');
        expect(LandingOutage::pluck('failed_at')->map->format('H:i')->all())->toBe(['09:40', '11:00'])
            ->and(LandingOutage::whereNotNull('confirmed_at')->count())->toBe(0);

        DB::table('meta_ads')->update(['effective_status' => 'PAUSED']);
        vigiaVuelta($this, '11:10');
        expect(LandingOutage::whereNull('ended_at')->count())->toBe(0);

        $this->travelTo(CarbonImmutable::parse('2027-04-01 09:00:00'));
        app(StoreWatch::class)->run(CarbonImmutable::now());
        expect(LandingOutage::count())->toBe(0);
    });

    it('sin la tabla (el código llegó antes que su migración) el vigilante sigue igual', function () {
        Illuminate\Support\Facades\Schema::drop('landing_outages');
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        $this->web[VIGIA_COMPRIMAX] = ['ok'];
        vigiaVuelta($this, '10:00');
        expect(vigiaAvisos($this->admin))->toHaveCount(1)
            ->and(vigiaTarea()['mark']['note'])->toBe('Volvió a abrir a las 10:00 (estuvo cerca de 20 min sin abrir).');
    });
});

describe('El filtro contra robots de Shopify no es una caída (dueño, 23/12/2026)', function () {
    beforeEach(function () {
        TiendaBase::anuncio('BuniCare', VIGIA_BUNICARE);
        $this->web[VIGIA_COMPRIMAX] = ['filtro'];
        $this->web[VIGIA_BUNICARE] = ['filtro'];
    });

    it('no suena en rojo, no sale en «Tu día», no se pide dos veces ni queda como falla', function () {
        vigiaCae($this, '09:40');
        Http::assertSentCount(4);
        Sleep::assertNeverSlept();
        expect(LandingWatch::pluck('state')->unique()->all())->toBe(['blocked'])
            ->and(LandingWatch::first()->failing_since->format('H:i'))->toBe('09:40')
            ->and(LandingWatch::first()->last_error)->toBe('No se pudo revisar: Shopify frenó la revisión automática.')
            ->and(vigiaAvisos($this->admin))->toBe([])
            ->and(vigiaAvisos($this->admin, 'store_blind'))->toBe([])
            ->and(vigiaTarea())->toBeNull()
            ->and(LandingOutage::count())->toBe(0);
        $this->artisan('tienda:vigilar --dry-run')
            ->expectsOutputToContain('Comprimax · no se pudo revisar: Shopify frenó la revisión automática (HTTP 403 · «Verifying your connection...»)')
            ->assertSuccessful();
    });

    it('un 429 es lo mismo: la que estaba en rojo por el filtro sale, y a las 3 horas el aviso tranquilo', function () {
        [$this->web[VIGIA_COMPRIMAX], $this->web[VIGIA_BUNICARE]] = [[403], [403]];
        vigiaCae($this, '09:00');
        [$this->web[VIGIA_COMPRIMAX], $this->web[VIGIA_BUNICARE]] = [[429], ['filtro']];
        vigiaVuelta($this, '09:20');
        expect(vigiaTarea())->toBeNull()
            ->and(LandingWatch::pluck('state')->unique()->all())->toBe(['blocked'])
            ->and(vigiaAvisos($this->admin, 'store_blind'))->toBe([]);
        vigiaVuelta($this, '12:00');
        expect(vigiaAvisos($this->admin, 'store_blind'))->toHaveCount(1);
    });

    it('un 403 que no es del filtro sí avisa, como siempre', function () {
        $this->web[VIGIA_COMPRIMAX] = [403];
        vigiaCae($this, '09:40');
        expect(vigiaAvisos($this->admin))->toBe(['La landing de Comprimax no abre desde las 9:40 (hora de Venezuela): Respondió con error 403. Sus anuncios siguen gastando: revisa la tienda.'])
            // la otra no se pudo revisar: no se sabe si «no abre ninguna»
            ->and(vigiaTarea()['title'])->toBe('La landing de Comprimax no abre');
    });

    it('a las 3 horas, un solo aviso tranquilo a cada Admin activo, y no se repite', function () {
        vigiaVuelta($this, '09:40');
        vigiaVuelta($this, '12:30');
        expect(vigiaAvisos($this->admin, 'store_blind'))->toBe([]);
        vigiaVuelta($this, '12:40');
        $texto = 'El sistema no puede revisar ninguna de tus 2 landings desde las 9:40 (hora de Venezuela): Shopify frena las visitas automáticas.'
            . ' No quiere decir que estén caídas: no apagues campañas por esto. Abre una en tu teléfono para salir de dudas.'
            . ' Mientras siga así, si se cae de verdad, el sistema no te puede avisar.';
        expect(vigiaAvisos($this->admin, 'store_blind'))->toBe([$texto])
            ->and(vigiaAvisos($this->otroAdmin, 'store_blind'))->toBe([$texto])
            ->and(vigiaAvisos($this->viejo, 'store_blind'))->toBe([])
            ->and(vigiaAvisos($this->gerente, 'store_blind'))->toBe([]);
        // también en «Tu día», sin rojo y para marcar: la campanita solo muestra lo que llega con el panel abierto
        $t = vigiaTarea();
        expect($t['status'])->toBe('pending')
            ->and($t['title'])->toBe('El sistema no puede revisar tus landings')
            ->and($t['details'])->toBe($texto)
            ->and($t['actions'])->toBe([['label' => 'Entendido', 'mark' => 'done']])
            ->and(array_column($t['lines'], 'note'))->toBe([VIGIA_COMPRIMAX, VIGIA_BUNICARE]);
        vigiaVuelta($this, '18:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-30 10:00:00'));
        app(StoreWatch::class)->run(CarbonImmutable::now());
        expect(vigiaAvisos($this->admin, 'store_blind'))->toHaveCount(1)
            ->and(vigiaAvisos($this->admin))->toBe([])
            ->and(vigiaTarea())->toBeNull();
    });

    it('en «Tu día» sigue al día siguiente solo si nadie lo marcó, y después no vuelve', function () {
        vigiaVuelta($this, '20:00');
        vigiaVuelta($this, '23:50');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 08:00:00'));
        expect(vigiaTarea()['title'])->toBe('El sistema no puede revisar tus landings');
        CalendarMark::create(['item_key' => 'rule:store_down', 'occurs_on' => '2026-12-14', 'status' => 'done', 'marked_by' => $this->admin->id]);
        Calendar::forgetToday();
        expect(vigiaTarea())->toBeNull();
        CalendarMark::query()->delete();
        $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00:00'));
        Calendar::forgetToday();
        expect(vigiaTarea())->toBeNull();
    });

    it('marcado «Entendido», una caída de verdad lo vuelve a poner pendiente y en rojo', function () {
        vigiaVuelta($this, '09:00');
        vigiaVuelta($this, '12:00');
        CalendarMark::create(['item_key' => 'rule:store_down', 'occurs_on' => '2026-12-14', 'status' => 'done', 'marked_by' => $this->admin->id]);
        Calendar::forgetToday();
        expect(vigiaTarea()['status'])->toBe('done');
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '12:10');
        expect(vigiaTarea()['status'])->toBe('pending')
            ->and(vigiaTarea()['title'])->toBe('La landing de Comprimax no abre');
    });

    it('si se pudieron revisar y el filtro vuelve, otro aviso, pero no antes de 7 días', function () {
        vigiaVuelta($this, '09:00');
        vigiaVuelta($this, '12:00');
        $vuelta = function (string $at) {
            $this->travelTo(CarbonImmutable::parse($at));
            app(StoreWatch::class)->run(CarbonImmutable::now());
        };
        [$this->web[VIGIA_COMPRIMAX], $this->web[VIGIA_BUNICARE]] = [['ok'], ['ok']];
        $vuelta('2026-12-14 13:00:00');
        [$this->web[VIGIA_COMPRIMAX], $this->web[VIGIA_BUNICARE]] = [['filtro'], ['filtro']];
        $vuelta('2026-12-14 14:00:00');
        $vuelta('2026-12-14 18:00:00');
        expect(vigiaAvisos($this->admin, 'store_blind'))->toHaveCount(1);
        $vuelta('2026-12-21 13:00:00');
        expect(vigiaAvisos($this->admin, 'store_blind'))->toHaveCount(2)
            ->and(vigiaAvisos($this->admin, 'store_blind')[1])->toContain('desde el lunes 14/12 a las 14:00 (hora de Venezuela)');
    });

    it('las que ya estaban en rojo por culpa del filtro dejan de estarlo sin decir que volvieron a abrir, y sale el aviso tranquilo', function () {
        [$this->web[VIGIA_COMPRIMAX], $this->web[VIGIA_BUNICARE]] = [[403], [403]];
        vigiaCae($this, '09:00');
        expect(vigiaTarea()['title'])->toBe('No abre ninguna de tus 2 landings');
        [$this->web[VIGIA_COMPRIMAX], $this->web[VIGIA_BUNICARE]] = [['filtro'], ['filtro']];
        vigiaVuelta($this, '12:10');
        expect(LandingWatch::pluck('state')->unique()->all())->toBe(['blocked'])
            ->and(vigiaTarea()['title'])->toBe('El sistema no puede revisar tus landings')
            ->and(LandingOutage::whereNull('ended_at')->count())->toBe(0)
            ->and(vigiaAvisos($this->admin, 'store_blind')[0])->toContain('desde las 9:00');
        [$this->web[VIGIA_COMPRIMAX], $this->web[VIGIA_BUNICARE]] = [['ok'], ['ok']];
        vigiaVuelta($this, '12:20');
        expect(LandingWatch::pluck('state')->unique()->all())->toBe(['up'])
            ->and(LandingWatch::first()->failing_since)->toBeNull()
            ->and(vigiaTarea())->toBeNull();
    });

    it('una caída de verdad sigue en rojo aunque después aparezca el filtro, hasta 3 horas sin poder revisarla', function () {
        $this->web[VIGIA_BUNICARE] = ['ok'];
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        $this->web[VIGIA_COMPRIMAX] = ['filtro'];
        vigiaVuelta($this, '10:00');
        vigiaVuelta($this, '12:40');
        expect(vigiaTarea()['title'])->toBe('La landing de Comprimax no abre')
            ->and(vigiaTarea()['lines'][0]['note'])->toContain('Respondió con error 503.');
        vigiaVuelta($this, '12:50');
        expect(LandingWatch::where('state', 'blocked')->count())->toBe(1)
            ->and(vigiaTarea()['title'])->toBe('El sistema no puede revisar tus landings')
            ->and(vigiaAvisos($this->admin))->toHaveCount(1)
            ->and(vigiaAvisos($this->admin, 'store_blind')[0])->toStartWith('El sistema no puede revisar la landing de Comprimax desde las 9:40');
    });

    it('el filtro en el medio no corta la cuenta de las dos vueltas', function () {
        $this->web[VIGIA_BUNICARE] = ['ok'];
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaVuelta($this, '09:40');
        $this->web[VIGIA_COMPRIMAX] = ['filtro'];
        vigiaVuelta($this, '09:50');
        expect(LandingWatch::where('state', 'failing')->count())->toBe(1);
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaVuelta($this, '10:00');
        expect(vigiaAvisos($this->admin))->toHaveCount(1)
            ->and(vigiaAvisos($this->admin)[0])->toContain('desde las 9:40');
    });

    it('después del aviso tranquilo, una caída de verdad suena igual', function () {
        vigiaVuelta($this, '09:00');
        vigiaVuelta($this, '12:00');
        expect(vigiaAvisos($this->admin, 'store_blind'))->toHaveCount(1);
        $this->web[VIGIA_COMPRIMAX] = [404];
        vigiaCae($this, '12:10');
        expect(vigiaAvisos($this->admin))->toHaveCount(1)
            ->and(vigiaAvisos($this->admin)[0])->toContain('La landing de Comprimax no abre desde las 12:10');
    });
});

describe('No abre ninguna (dueño, 22/12/2026)', function () {
    it('cuenta bien aunque el número de la fila no sea el de la landing', function () {
        TiendaBase::anuncio('BuniCare', VIGIA_BUNICARE);
        vigiaVuelta($this, '09:30');
        DB::table('landing_watch')->update(['id' => DB::raw('id + 500')]);
        [$this->web[VIGIA_COMPRIMAX], $this->web[VIGIA_BUNICARE]] = [[503], [503]];
        vigiaCae($this, '09:40');
        expect(vigiaAvisos($this->admin)[0])->toStartWith('No abre ninguna de tus 2 landings');
    });

    it('si fallan todas, el aviso lo dice y manda a mirar la tienda, no cada página', function () {
        TiendaBase::anuncio('BuniCare', VIGIA_BUNICARE);
        $this->web[VIGIA_COMPRIMAX] = [403];
        $this->web[VIGIA_BUNICARE] = [403];
        vigiaCae($this, '09:40');
        expect(vigiaAvisos($this->admin))->toBe(['No abre ninguna de tus 2 landings desde las 9:40 (hora de Venezuela). Comprimax y BuniCare: Respondió con error 403.'
            . ' Cuando fallan todas, casi siempre es la tienda entera o la conexión, no cada página: abre una en tu teléfono.'
            . ' Si te abre, espera a la próxima revisión (10 minutos) antes de apagar nada.']);
        expect(vigiaTarea()['title'])->toBe('No abre ninguna de tus 2 landings')
            ->and(vigiaTarea()['details'])->toContain('Si a ti tampoco te abre, revisa la tienda en Shopify');

        // vuelve una: ya no son todas
        $this->web[VIGIA_BUNICARE] = ['ok'];
        vigiaVuelta($this, '10:00');
        expect(vigiaTarea()['title'])->toBe('La landing de Comprimax no abre');
    });

    it('cae la que faltaba: ya no abre ninguna, aunque la otra se avisó antes', function () {
        TiendaBase::anuncio('BuniCare', VIGIA_BUNICARE);
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        $this->web[VIGIA_BUNICARE] = [503];
        vigiaCae($this, '10:00');
        expect(vigiaAvisos($this->admin))->toHaveCount(2)
            ->and(vigiaAvisos($this->admin)[1])->toStartWith('No abre ninguna de tus 2 landings');
    });
});

describe('El domingo y la racha (dueño, 15/12/2026: opción a)', function () {
    it('el domingo «La landing no abre» sale en «Tu día», pero sola no hace el día completo', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        $this->travelTo(CarbonImmutable::parse('2026-12-20 09:40:00'));
        app(StoreWatch::class)->run(CarbonImmutable::now());
        $this->travelTo(CarbonImmutable::parse('2026-12-20 09:50:00'));
        app(StoreWatch::class)->run(CarbonImmutable::now());
        expect(vigiaAvisos($this->admin))->toHaveCount(1);
        $today = app(Calendar::class)->today(CarbonImmutable::now(), true);
        expect(collect($today['items'])->pluck('item_key')->all())->toBe(['rule:store_down'])
            ->and($today['items'][0]['streak'])->toBeFalse() // la pantalla tampoco la cuenta para «Día completo»
            ->and($today['counts']['pending'])->toBe(1)
            ->and(CalendarDay::whereDate('date', '2026-12-20')->value('all_done_at'))->toBeNull();

        // se puede marcar el domingo (le toca ese día)
        app(Calendar::class)->mark('rule:store_down', '2026-12-20', 'done', null, $this->admin);
        app(Calendar::class)->today(CarbonImmutable::now(), true);
        expect(CalendarDay::whereDate('date', '2026-12-20')->value('all_done_at'))->toBeNull();
    });

    it('un día de trabajo con todo lo demás hecho queda completo aunque la landing siga sin abrir', function () {
        $this->web[VIGIA_COMPRIMAX] = [503];
        vigiaCae($this, '09:40');
        $note = app(Calendar::class)->createNote(['title' => 'Llamar al banco', 'date' => '2026-12-14', 'kind' => 'task', 'repeat' => 'none'], $this->admin);
        app(Calendar::class)->today(CarbonImmutable::now(), true);
        expect(CalendarDay::whereDate('date', '2026-12-14')->value('all_done_at'))->toBeNull();

        app(Calendar::class)->mark($note->itemKey(), '2026-12-14', 'done', null, $this->admin);
        $today = app(Calendar::class)->today(CarbonImmutable::now(), true);
        $landing = collect($today['items'])->firstWhere('item_key', 'rule:store_down');
        expect($landing['status'])->toBe('pending')
            ->and($landing['streak'])->toBeFalse()
            ->and(CalendarDay::whereDate('date', '2026-12-14')->value('all_done_at'))->not->toBeNull();
    });
});

it('las tareas automáticas: tienda:vigilar cada 10 minutos (candado de 9, en el fondo) y tienda:dominios a las 6:10 (candado de 30)', function () {
    Artisan::call('schedule:list');
    $ev = [];
    foreach (app(Schedule::class)->events() as $e) {
        if (preg_match('/artisan["\']?\s+(.+)$/', (string) $e->command, $m)) {
            $ev[$m[1]] = $e;
        }
    }
    /** @var Event $watch */
    $watch = $ev['tienda:vigilar'];
    expect($watch->expression)->toBe('*/10 * * * *')
        ->and($watch->withoutOverlapping)->toBeTrue()
        ->and($watch->expiresAt)->toBe(9)
        ->and($watch->runInBackground)->toBeTrue();
    expect($ev['tienda:dominios']->expression)->toBe('10 6 * * *')
        ->and($ev['tienda:dominios']->expiresAt)->toBe(30);
});

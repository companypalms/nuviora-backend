<?php

use App\Models\Setting;
use App\Models\StoreDomain;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use App\Services\Storefront\StoreDomains;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\TiendaBase;

// tienda-11 (dueño, 14/12/2026; el dominio de la tienda venció el 05/12/2026): cada mañana el sistema lee en el registro público
// (RDAP, sin claves) cuándo vence cada dominio de la tienda y avisa 30, 7 y 1 día antes. Nada sale a internet (Http::fake).
// Diciembre de 2026: lunes 14, sábado 19, domingo 20. Enero de 2027: miércoles 6, martes 12, miércoles 13.

beforeEach(function () {
    TiendaBase::esquema();
    $this->rdap = ['nuviora.shop' => ['events' => [['eventAction' => 'registration', 'eventDate' => '2025-12-05T10:00:00Z'],
        ['eventAction' => 'expiration', 'eventDate' => '2027-01-13T23:59:59Z']]]];
    $this->rdapStatus = 200;
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if ($request->url() === 'https://data.iana.org/rdap/dns.json') {
            return Http::response(['services' => [[['shop'], ['https://rdap.registro.test/rdap/']]]]);
        }
        if (preg_match('#^https://rdap\.registro\.test/rdap/domain/(.+)$#', $request->url(), $m)) {
            return $this->rdapStatus === 200 ? Http::response($this->rdap[$m[1]] ?? ['events' => []]) : Http::response('', $this->rdapStatus);
        }

        return null;
    });
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 06:10:00'));
    $this->admin = TiendaBase::usuario('Dueño');
    $this->otroAdmin = TiendaBase::usuario('Socio');
    $this->gerente = TiendaBase::usuario('Gerente', 'Gerente');
    // el vigilante vio una landing de nuviora.shop
    StoreDomain::create(['domain' => 'nuviora.shop', 'last_seen_at' => now()]);
});

/** Una corrida de tienda:dominios ese día, a las 6:10 (hora de Venezuela). */
function dominiosCorrida($test, string $day, bool $dry = false): array
{
    $test->travelTo(CarbonImmutable::parse("{$day} 06:10:00"));

    return app(StoreDomains::class)->run(CarbonImmutable::now(), $dry);
}

/** Los avisos del dominio que recibió ese usuario. */
function dominiosAvisos($user): array
{
    return Notification::sent($user, MetaWorkNotification::class)->map(fn (MetaWorkNotification $n) => $n->toDatabase($user))
        ->filter(fn (array $d) => $d['type'] === 'store_domain')->pluck('message')->values()->all();
}

function dominiosTarea(): ?array
{
    return collect(app(Calendar::class)->today(CarbonImmutable::now(), true)['items'])->firstWhere('item_key', 'rule:store_domain');
}

describe('Los avisos de 30, 7 y 1 día', function () {
    it('el primero: lee la fecha, avisa a cada Admin activo una sola vez y sale ese día en «Tu día»', function () {
        dominiosCorrida($this, '2026-12-14');
        $d = StoreDomain::sole();
        $texto = 'Tu dominio nuviora.shop vence en 30 días (el miércoles 13/1). Renuévalo donde lo compraste para que la tienda no se caiga.';
        expect($d->expires_on->toDateString())->toBe('2027-01-13')
            ->and($d->reminded)->toBe(['2027-01-13' => ['30' => '2026-12-14']])
            ->and($d->checked_at->format('Y-m-d H:i'))->toBe('2026-12-14 06:10')
            ->and(dominiosAvisos($this->admin))->toBe([$texto])
            ->and(dominiosAvisos($this->otroAdmin))->toBe([$texto])
            ->and(dominiosAvisos($this->gerente))->toBe([]);

        dominiosCorrida($this, '2026-12-14');
        expect(dominiosAvisos($this->admin))->toHaveCount(1);

        $t = dominiosTarea();
        expect($t['title'])->toBe('Renueva tu dominio nuviora.shop: vence en 30 días')
            ->and($t['actions'])->toBe([['label' => 'Ya lo renové', 'mark' => 'done']])
            ->and($t['status'])->toBe('pending');
        app(Calendar::class)->mark('rule:store_domain', '2026-12-14', 'done', null, $this->admin);
        expect(dominiosTarea()['status'])->toBe('done');

        dominiosCorrida($this, '2026-12-15');
        expect(dominiosTarea())->toBeNull()
            ->and(dominiosAvisos($this->admin))->toHaveCount(1);
    });

    it('a 7 días y el día antes («vence mañana»)', function () {
        dominiosCorrida($this, '2026-12-14');
        dominiosCorrida($this, '2027-01-06');
        dominiosCorrida($this, '2027-01-12');
        expect(dominiosAvisos($this->admin))->toHaveCount(3)
            ->and(dominiosAvisos($this->admin)[1])->toStartWith('Tu dominio nuviora.shop vence en 7 días (el miércoles 13/1).')
            ->and(dominiosAvisos($this->admin)[2])->toStartWith('Tu dominio nuviora.shop vence mañana (el miércoles 13/1).');
        expect(StoreDomain::sole()->reminded)->toBe(['2027-01-13' => ['30' => '2026-12-14', '7' => '2027-01-06', '1' => '2027-01-12']]);
    });

    it('el domingo lee pero no avisa; el aviso que caería domingo sale el sábado', function () {
        $this->rdap['nuviora.shop']['events'][1]['eventDate'] = '2027-01-19T12:00:00Z';
        dominiosCorrida($this, '2026-12-20'); // domingo: faltan 30 días
        expect(StoreDomain::sole()->expires_on->toDateString())->toBe('2027-01-19')
            ->and(dominiosAvisos($this->admin))->toBe([]);
        dominiosCorrida($this, '2026-12-21');
        expect(dominiosAvisos($this->admin))->toBe(['Tu dominio nuviora.shop vence en 29 días (el martes 19/1). Renuévalo donde lo compraste para que la tienda no se caiga.']);

        StoreDomain::query()->update(['reminded' => null, 'expires_on' => null]);
        dominiosCorrida($this, '2026-12-19'); // sábado: faltan 31 días, el de 30 caería el domingo
        expect(dominiosAvisos($this->admin)[1])->toStartWith('Tu dominio nuviora.shop vence en 31 días');
    });

    it('la primera vez, con 20 días, avisa «vence en 20 días» (el de 30 se perdió)', function () {
        $this->rdap['nuviora.shop']['events'][1]['eventDate'] = '2027-01-03T12:00:00Z';
        dominiosCorrida($this, '2026-12-14');
        expect(dominiosAvisos($this->admin))->toBe(['Tu dominio nuviora.shop vence en 20 días (el domingo 3/1). Renuévalo donde lo compraste para que la tienda no se caiga.']);
    });
});

describe('Sin fecha', function () {
    it('un dominio de «Direcciones de tu tienda» sin registro público: a los 7 días sale una vez «Mira cuándo vence», sin campanita', function () {
        StoreDomain::query()->delete();
        Setting::set('storefront_form', ['allowed_origins' => ['https://www.tienda.com.ve']]);
        $d = StoreDomain::create(['domain' => 'tienda.com.ve']);
        $d->forceFill(['created_at' => now()->subDays(8)])->save();

        dominiosCorrida($this, '2026-12-14');
        $d->refresh();
        expect($d->last_error)->toBe('Ese dominio no tiene registro público.')
            ->and($d->reminded)->toBe(['unknown' => '2026-12-14'])
            ->and(dominiosAvisos($this->admin))->toBe([]);
        $t = dominiosTarea();
        expect($t['title'])->toBe('Mira cuándo vence tu dominio tienda.com.ve')
            ->and($t['actions'])->toBe([['label' => 'Ya lo miré', 'mark' => 'done']]);

        dominiosCorrida($this, '2026-12-15');
        expect(dominiosTarea())->toBeNull()
            ->and($d->refresh()->reminded)->toBe(['unknown' => '2026-12-14']);
    });

    it('creado hace 3 días todavía no sale; uno nuevo de las direcciones se anota', function () {
        StoreDomain::query()->delete();
        Setting::set('storefront_form', ['allowed_origins' => ['https://tienda.com.ve']]);
        dominiosCorrida($this, '2026-12-14');
        expect(StoreDomain::sole()->domain)->toBe('tienda.com.ve')
            ->and(StoreDomain::sole()->reminded)->toBe([]);
        StoreDomain::query()->update(['created_at' => now()->subDays(3)]);
        dominiosCorrida($this, '2026-12-14');
        expect(dominiosTarea())->toBeNull();
    });

    it('un registro que contesta sin la fecha de vencimiento lo dice', function () {
        $this->rdap['nuviora.shop'] = ['events' => [['eventAction' => 'registration', 'eventDate' => '2025-12-05T10:00:00Z']]];
        dominiosCorrida($this, '2026-12-14');
        expect(StoreDomain::sole()->last_error)->toBe('El registro no dio la fecha de vencimiento.')
            ->and(StoreDomain::sole()->expires_on)->toBeNull();
    });
});

describe('Casos raros', function () {
    it('si se renovó (fecha nueva), los avisos empiezan de cero y hoy no avisa', function () {
        dominiosCorrida($this, '2026-12-14');
        $this->rdap['nuviora.shop']['events'][1]['eventDate'] = '2028-01-13T23:59:59Z';
        dominiosCorrida($this, '2026-12-16');
        expect(StoreDomain::sole()->expires_on->toDateString())->toBe('2028-01-13')
            ->and(StoreDomain::sole()->reminded)->toBe([])
            ->and(dominiosAvisos($this->admin))->toHaveCount(1);
    });

    it('si el registro no contesta, se queda la fecha de antes', function () {
        dominiosCorrida($this, '2026-12-14');
        $this->rdapStatus = 500;
        dominiosCorrida($this, '2026-12-15');
        expect(StoreDomain::sole()->last_error)->toBe('El registro no contestó (error 500).')
            ->and(StoreDomain::sole()->expires_on->toDateString())->toBe('2027-01-13');
    });

    it('los de Shopify no se consultan', function () {
        Setting::set('storefront_form', ['allowed_origins' => ['https://mi-tienda.myshopify.com']]);
        dominiosCorrida($this, '2026-12-14');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'myshopify'));
        expect(StoreDomain::pluck('domain')->all())->toBe(['nuviora.shop']);
    });

    it('un dominio sin anuncios prendidos hace más de 60 días ya no se mira', function () {
        StoreDomain::query()->update(['last_seen_at' => now()->subDays(61)]);
        dominiosCorrida($this, '2026-12-14');
        Http::assertNothingSent();
    });

    it('no depende del vigilante: con «La landing no abre» apagado, mira el dominio de los anuncios prendidos (sin abrir la landing)', function () {
        TiendaBase::calendario(['store_domain']);
        TiendaBase::anuncio('Comprimax', 'https://www.nuviora.shop/products/comprimax?utm_source=fb');
        StoreDomain::query()->update(['last_seen_at' => now()->subDays(61)]);
        $this->rdap['nuviora.shop']['events'][1]['eventDate'] = '2026-12-21T23:59:59Z';

        dominiosCorrida($this, '2026-12-14');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/products/'));
        expect(StoreDomain::sole()->last_seen_at->toDateString())->toBe('2026-12-14')
            ->and(StoreDomain::sole()->expires_on->toDateString())->toBe('2026-12-21')
            ->and(dominiosAvisos($this->admin))->toBe(['Tu dominio nuviora.shop vence en 7 días (el lunes 21/12). Renuévalo donde lo compraste para que la tienda no se caiga.']);

        // con --dry-run lo mira igual, pero no lo anota
        StoreDomain::query()->delete();
        expect(dominiosCorrida($this, '2026-12-15', true)['lines'])->toBe(['nuviora.shop · vence el 21/12/2026 (6 días)'])
            ->and(StoreDomain::count())->toBe(0);
    });

    it('con «Renovar el dominio» apagado no lee nada; con --dry-run lee pero no guarda ni avisa', function () {
        TiendaBase::calendario(['store_down', 'landing_revert']);
        expect(dominiosCorrida($this, '2026-12-14')['enabled'])->toBeFalse();
        Http::assertNothingSent();

        TiendaBase::calendario();
        $r = dominiosCorrida($this, '2026-12-14', true);
        expect($r['lines'])->toBe(['nuviora.shop · vence el 13/01/2027 (30 días)'])
            ->and(StoreDomain::sole()->expires_on)->toBeNull()
            ->and(dominiosAvisos($this->admin))->toBe([]);
        $this->artisan('tienda:dominios', ['--dry-run' => true])->expectsOutputToContain('nuviora.shop · vence el 13/01/2027 (30 días)')->assertSuccessful();
    });
});

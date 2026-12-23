<?php

use App\Models\InventoryAuditLog;
use App\Models\LandingWatch;
use App\Models\Setting;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use App\Services\StoreChat\LandingText;
use App\Services\Storefront\ShopifyPermit;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StoreWatch;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\TiendaBase;

// El «Permiso de Shopify» (dueño, 23/12/2026, «Sí, prográmalo»; ficha guias/trabajo/FICHA-PERMISO-DE-SHOPIFY.md): la firma de cada
// dominio, para que Shopify deje pasar al vigilante y al chat. Todas las firmas son inventadas y nada sale a internet (Http::fake).
// Diciembre de 2026: lunes 14. Las horas, de Venezuela.

const PERMISO_LANDING = 'https://nuviora.shop/products/comprimax';

beforeEach(function () {
    TiendaBase::esquema();
    // Shopify de mentira: por dominio, la firma que acepta (null = ninguna) y si hoy frena a quien no la muestra
    $this->acepta = ['nuviora.shop' => permisoFirma('buena')[1]];
    $this->frena = true;
    $this->pagina = 200;
    $this->manda = []; // dirección => a dónde manda
    Http::preventStrayRequests();
    Http::fake(function (Request $r) {
        $url = $r->url();
        if (isset($this->manda[$url])) {
            return Http::response('', 301, ['Location' => $this->manda[$url]]);
        }
        $host = parse_url($url, PHP_URL_HOST);
        $got = $r->header('Signature')[0] ?? null;
        $valid = $got !== null && $got === ($this->acepta[$host] ?? null);
        // una firma mala se frena siempre; sin firma, solo si hoy frena
        if (($got !== null && !$valid) || ($got === null && $this->frena)) {
            return Http::response('<title>Verifying your connection...</title>', 403, ['Cf-Mitigated' => 'challenge']);
        }

        return Http::response('<html><p>Crema de rodilla para todos los días</p><script src="https://cdn.shopify.com/x.js"></script></html>', $this->pagina);
    });
    Notification::fake();
    Sleep::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 09:30:00'));
    $this->admin = TiendaBase::usuario('Dueño');
    TiendaBase::anuncio('Comprimax', PERMISO_LANDING);
    StorefrontCatalog::saveSettings(['allowed_origins' => ['https://nuviora.shop']]);
    Sanctum::actingAs($this->admin);
});

/** Una firma inventada: [Signature-Input, Signature]. */
function permisoFirma(string $clave, string $vence = '2027-03-14 09:00:00'): array
{
    return ['sig1=("@authority" "signature-agent");created=1766500000;keyid="llave-' . $clave . '";expires=' . CarbonImmutable::parse($vence)->getTimestamp(), 'sig1=:' . base64_encode("secreto-{$clave}") . ':'];
}

function permisoGuardar($test, string $clave = 'buena', string $host = 'nuviora.shop', string $vence = '2027-03-14 09:00:00')
{
    [$input, $signature] = permisoFirma($clave, $vence);

    return $test->putJson('/api/store-form/shopify-permit', ['host' => $host, 'input' => $input, 'signature' => $signature]);
}

/** Una vuelta del vigilante. */
function permisoVuelta($test, string $at): array
{
    $test->travelTo(CarbonImmutable::parse($at));

    return app(StoreWatch::class)->run(CarbonImmutable::now());
}

function permisoTarea(string $key): ?array
{
    Calendar::forgetToday();

    return collect(app(Calendar::class)->today(CarbonImmutable::now(), true)['items'])->firstWhere('item_key', "rule:{$key}");
}

function permisoAvisos($user, string $type): array
{
    return Notification::sent($user, MetaWorkNotification::class)->map(fn ($n) => $n->toDatabase($user))->where('type', $type)->pluck('message')->values()->all();
}

/** A qué direcciones viajó una firma. */
function permisoViajes(): array
{
    return Http::recorded(fn (Request $r) => $r->hasHeader('Signature') || $r->hasHeader('Signature-Input') || $r->hasHeader('Signature-Agent'))
        ->map(fn ($x) => $x[0]->url())->values()->all();
}

describe('El vigilante', function () {
    it('sin permiso, Shopify lo frena; con él, abre aunque esté frenando', function () {
        permisoVuelta($this, '2026-12-14 09:30:00');
        expect(LandingWatch::sole()->state)->toBe('blocked')->and(permisoViajes())->toBe([]);
        permisoGuardar($this)->assertOk();
        permisoVuelta($this, '2026-12-14 09:40:00');
        expect(LandingWatch::sole()->state)->toBe('up')->and(app(ShopifyPermit::class)->state('nuviora.shop'))->toBe('ok');
        Http::assertSent(fn (Request $r) => $r->header('Signature-Agent') === ['"https://shopify.com"'] && $r->header('Signature-Input') === [permisoFirma('buena')[0]]
            && str_contains($r->header('User-Agent')[0], 'NuvioraVigilante'));
    });

    it('con el permiso, una caída de verdad suena en rojo a la segunda vuelta', function () {
        permisoGuardar($this)->assertOk();
        $this->pagina = 503;
        permisoVuelta($this, '2026-12-14 09:40:00');
        expect(permisoAvisos($this->admin, 'store_down'))->toBe([]);
        permisoVuelta($this, '2026-12-14 09:50:00');
        expect(permisoAvisos($this->admin, 'store_down')[0])->toContain('La landing de Comprimax no abre desde las 9:40')
            // que la tienda falle no dice que el permiso sea malo
            ->and(app(ShopifyPermit::class)->state('nuviora.shop'))->toBe('ok');
    });

    it('un permiso que Shopify deja de aceptar: nunca en rojo; el aviso tranquilo dice que es por el permiso', function () {
        permisoGuardar($this)->assertOk();
        $this->acepta = [];
        permisoVuelta($this, '2026-12-14 09:40:00');
        expect(app(ShopifyPermit::class)->state('nuviora.shop'))->toBe('refused')->and(LandingWatch::sole()->state)->toBe('blocked');
        permisoVuelta($this, '2026-12-14 12:40:00');
        $t = permisoTarea('store_down');
        expect(permisoAvisos($this->admin, 'store_down'))->toBe([])
            ->and(permisoAvisos($this->admin, 'store_blind')[0])->toContain('Shopify no acepta el permiso de nuviora.shop')
            ->and($t['title'])->toBe('El sistema no puede revisar tus landings')
            ->and(array_column($t['actions'], 'label'))->toBe(['Ir a «Permiso de Shopify»', 'Entendido']);
    });

    it('un permiso malo no deja peor que no tenerlo: si Shopify no está frenando, la landing abre igual', function () {
        permisoGuardar($this)->assertOk();
        [$this->acepta, $this->frena] = [[], false];
        permisoVuelta($this, '2026-12-14 09:40:00');
        expect(LandingWatch::sole()->state)->toBe('up')->and(app(ShopifyPermit::class)->state('nuviora.shop'))->toBe('refused');
    });

    it('vencido, no viaja más y el aviso tranquilo lo dice', function () {
        permisoGuardar($this, vence: '2026-12-14 10:00:00')->assertOk();
        $antes = count(permisoViajes());
        permisoVuelta($this, '2026-12-14 10:10:00');
        permisoVuelta($this, '2026-12-14 13:20:00');
        expect(permisoViajes())->toHaveCount($antes)
            ->and(permisoAvisos($this->admin, 'store_down'))->toBe([])
            ->and(permisoAvisos($this->admin, 'store_blind')[0])->toContain('Venció el permiso de Shopify de nuviora.shop');
    });

    it('si la landing manda a otra página, la firma no viaja allá', function () {
        permisoGuardar($this)->assertOk();
        $this->manda = [PERMISO_LANDING => 'https://otra-pagina.com/robar'];
        permisoVuelta($this, '2026-12-14 09:40:00');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://otra-pagina.com/robar');
        expect(array_unique(array_map(fn ($u) => parse_url($u, PHP_URL_HOST), permisoViajes())))->toBe(['nuviora.shop']);
        // ni al mismo dominio sin https
        $this->manda = [PERMISO_LANDING => 'http://nuviora.shop/products/comprimax'];
        permisoVuelta($this, '2026-12-14 09:50:00');
        expect(array_filter(permisoViajes(), fn ($u) => !str_starts_with($u, 'https://nuviora.shop/')))->toBe([]);
    });

    it('si manda a «www.», pide la firma de «www.» y cada una viaja a lo suyo', function () {
        permisoGuardar($this)->assertOk();
        $this->manda = [PERMISO_LANDING => 'https://www.nuviora.shop/products/comprimax'];
        permisoVuelta($this, '2026-12-14 09:40:00');
        permisoVuelta($this, '2026-12-14 12:50:00');
        expect(permisoAvisos($this->admin, 'store_blind')[0])->toContain('pon el permiso de www.nuviora.shop en')
            ->and(collect(app(ShopifyPermit::class)->panel())->firstWhere('host', 'www.nuviora.shop'))->toMatchArray(['landings' => 1, 'state' => 'none']);
        $this->acepta['www.nuviora.shop'] = permisoFirma('www')[1];
        permisoGuardar($this, 'www', 'www.nuviora.shop')->assertOk();
        permisoVuelta($this, '2026-12-14 13:00:00');
        expect(LandingWatch::sole()->state)->toBe('up');
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_HOST) === 'www.nuviora.shop' && $r->header('Signature') === [permisoFirma('buena')[1]]);
        $this->postJson('/api/store-form/shopify-permit/test', ['host' => 'nuviora.shop'])->assertOk()
            ->assertJsonPath('result', 'moved')->assertJsonPath('message', 'nuviora.shop manda a www.nuviora.shop: en Shopify, crea la firma para www.nuviora.shop.');
    });

    it('--dry-run no anota nada', function () {
        permisoGuardar($this)->assertOk();
        $antes = Setting::get(ShopifyPermit::CHECKS);
        $this->acepta = [];
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:40:00'));
        app(StoreWatch::class)->run(CarbonImmutable::now(), true);
        expect(Setting::get(ShopifyPermit::CHECKS))->toBe($antes);
    });
});

describe('El chat', function () {
    it('vuelve a leer la landing con el permiso, y no se lo lleva otra página de tu tienda', function () {
        expect(app(LandingText::class)->read(PERMISO_LANDING)['ok'])->toBeFalse();
        permisoGuardar($this)->assertOk();
        expect(app(LandingText::class)->read(PERMISO_LANDING, true))->toMatchArray(['ok' => true])
            ->and(app(LandingText::class)->read(PERMISO_LANDING, true)['text'])->toContain('Crema de rodilla');
        StorefrontCatalog::saveSettings(['allowed_origins' => ['https://nuviora.shop', 'https://meloon.store']]);
        $this->manda = [PERMISO_LANDING => 'https://meloon.store/products/x'];
        app(LandingText::class)->read(PERMISO_LANDING, true);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://meloon.store/products/x' && !$r->hasHeader('Signature'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'meloon.store') && $r->hasHeader('Signature'));
    });

    it('si Shopify no acepta el permiso y no está frenando, la lee sin él', function () {
        permisoGuardar($this)->assertOk();
        [$this->acepta, $this->frena] = [[], false];
        expect(app(LandingText::class)->read(PERMISO_LANDING, true)['ok'])->toBeTrue();
    });
});

describe('La pantalla', function () {
    it('guarda cifrado y no devuelve ni anota la firma en ningún lado', function () {
        Log::spy();
        $r = permisoGuardar($this)->assertOk()->assertJsonPath('message', 'Guardado el permiso de nuviora.shop. Funciona: Shopify frena al sistema sin la firma y con ella lo deja pasar.')
            ->assertJsonPath('permits.0', ['host' => 'nuviora.shop', 'landings' => 1, 'state' => 'ok', 'expires_on' => '2027-03-14', 'left' => 90, 'seen' => 'hoy a las 9:30 (hora de Venezuela)']);
        $malo = permisoGuardar($this, 'mala')->assertStatus(422);
        $prueba = $this->postJson('/api/store-form/shopify-permit/test', ['host' => 'nuviora.shop'])->assertOk()->assertJsonPath('result', 'works');
        $todo = $r->getContent() . $malo->getContent() . $prueba->getContent() . json_encode(Setting::all()) . json_encode(InventoryAuditLog::all());
        foreach (['buena', 'mala'] as $clave) {
            expect($todo)->not->toContain("llave-{$clave}")->not->toContain(base64_encode("secreto-{$clave}"));
        }
        $log = InventoryAuditLog::sole();
        expect($log->action)->toBe('storefront_shopify_permit')->and($log->user_id)->toBe($this->admin->id)
            ->and($log->before)->toBe(['domain' => 'nuviora.shop', 'set' => false, 'expires_on' => null])
            ->and($log->after)->toBe(['domain' => 'nuviora.shop', 'set' => true, 'expires_on' => '2027-03-14']);
        Log::shouldNotHaveReceived('error');
    });

    it('una firma que Shopify no acepta no se guarda y queda la que estaba', function () {
        permisoGuardar($this)->assertOk();
        expect(permisoGuardar($this, 'mala')->assertStatus(422)->json('message'))->toContain('Shopify no aceptó esa firma')->toContain('La que tenías sigue puesta.');
        permisoVuelta($this, '2026-12-14 09:40:00');
        expect(LandingWatch::sole()->state)->toBe('up');
    });

    it('si Shopify no está frenando, se guarda y se dice que todavía no se sabe', function () {
        $this->frena = false;
        expect(permisoGuardar($this)->assertOk()->json('message'))->toContain('todavía no se sabe si la acepta');
    });

    it('si la página no abre, se guarda y queda «sin probar»', function () {
        $this->pagina = 503;
        $this->frena = false;
        permisoGuardar($this)->assertOk()->assertJsonPath('permits.0.state', 'untested');
    });

    it('la que ya sirve no se pierde: si la nueva no se puede probar, queda la de antes', function () {
        permisoGuardar($this)->assertOk();
        $this->acepta['nuviora.shop'] = permisoFirma('nueva')[1];
        $this->pagina = 503;
        expect(permisoGuardar($this, 'nueva', vence: '2027-06-01 09:00:00')->assertStatus(422)->json('message'))->toContain('No la guardé todavía')->toContain('La que tenías sigue puesta.');
        expect(app(ShopifyPermit::class)->panel()[0]['expires_on'])->toBe('2027-03-14');
        $this->pagina = 200;
        permisoGuardar($this, 'nueva', vence: '2027-06-01 09:00:00')->assertOk()->assertJsonPath('permits.0.expires_on', '2027-06-01');
    });

    it('si el dominio manda a otro, no la guarda y dice para cuál crearla', function () {
        $this->manda = [PERMISO_LANDING => 'https://www.nuviora.shop/products/comprimax'];
        expect(permisoGuardar($this)->assertStatus(422)->json('message'))->toContain('crea la firma para www.nuviora.shop');
    });

    it('solo acepta dominios de tus anuncios o de «Direcciones de tu tienda»', function () {
        permisoGuardar($this, 'buena', 'otra-pagina.com')->assertStatus(422)->assertJsonPath('message', 'Ese dominio no es de tus anuncios ni está en «Direcciones de tu tienda».');
        $this->putJson('/api/store-form/shopify-permit', ['host' => 'nuviora.shop'])->assertStatus(422);
        Http::assertNothingSent();
    });

    it('«Quitar»: vuelve a como estaba, con su auditoría', function () {
        permisoGuardar($this)->assertOk();
        $this->deleteJson('/api/store-form/shopify-permit', ['host' => 'nuviora.shop'])->assertOk()->assertJsonPath('permits.0.state', 'none');
        $antes = count(permisoViajes());
        permisoVuelta($this, '2026-12-14 09:40:00');
        expect(permisoViajes())->toHaveCount($antes)->and(InventoryAuditLog::latest('id')->first()->after['set'])->toBeFalse();
        $this->postJson('/api/store-form/shopify-permit/test', ['host' => 'nuviora.shop'])->assertOk()->assertJsonPath('result', 'none');
    });

    it('solo el Admin', function (string $role) {
        Sanctum::actingAs(TiendaBase::usuario('Otra persona', $role));
        $this->withoutMiddleware(\App\Http\Middleware\EnforceAgencyChatGate::class); // el candado de la agencia lee sus pedidos
        permisoGuardar($this)->assertForbidden();
        $this->postJson('/api/store-form/shopify-permit/test', ['host' => 'nuviora.shop'])->assertForbidden();
        $this->deleteJson('/api/store-form/shopify-permit', ['host' => 'nuviora.shop'])->assertForbidden();
        $this->getJson('/api/store-form')->assertForbidden();
    })->with(['Gerente', 'Vendedor', 'Repartidor', 'Agencia', 'Master', 'Operador logístico', 'Editor']);
});

describe('«Tu día»', function () {
    it('avisa 7 y 1 día antes, y se va al pegar la nueva', function () {
        TiendaBase::calendario(['store_permit']);
        permisoGuardar($this, vence: '2026-12-23 09:00:00')->assertOk();
        expect(permisoTarea('store_permit'))->toBeNull();
        $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00:00'));
        expect(permisoTarea('store_permit'))->toMatchArray(['status' => 'pending', 'title' => 'Renueva el permiso de Shopify de nuviora.shop: vence en 7 días']);
        $this->travelTo(CarbonImmutable::parse('2026-12-17 08:00:00'));
        expect(permisoTarea('store_permit'))->toBeNull();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 08:00:00'));
        expect(permisoTarea('store_permit')['title'])->toBe('Renueva el permiso de Shopify de nuviora.shop: vence mañana');
        $this->acepta['nuviora.shop'] = permisoFirma('nueva')[1];
        permisoGuardar($this, 'nueva')->assertOk();
        expect(permisoTarea('store_permit'))->toBeNull();
    });
});

<?php

use App\Models\CalendarMark;
use App\Models\LandingTask;
use App\Services\Calendar\Calendar;
use App\Services\Meta\Landings\LandingReverts;
use App\Services\Meta\Landings\LandingTestTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\TiendaBase;

// tienda-12 (dueño, 14/12/2026: un test de landing perdido crea la tarea): «Vuelve a la landing anterior de X (L0105)» sale en
// «Tu día» hasta que el dueño toca «Ya la cambié». Solo los tests que pierden desde esta versión (llevan result.revert). Diciembre
// de 2026: lunes 14, martes 15. Las horas, de Venezuela.

const REVERT_TEXT = 'Perdió: Compra 2,1 % antes → 1,5 % después (−28,6 %); visita 70 % → 71 %. Volver a la anterior.';

beforeEach(function () {
    TiendaBase::esquema();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:30:00'));
    $this->admin = TiendaBase::usuario('Dueño');
    $this->product = TiendaBase::producto('Comprimax');
    DB::table('landings')->insert([
        ['id' => 7, 'product_id' => $this->product, 'url_hash' => sha1('a'), 'url' => 'https://nuviora.shop/products/comprimax', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 9, 'product_id' => $this->product, 'url_hash' => sha1('b'), 'url' => 'https://nuviora.shop/products/comprimax-v2', 'created_at' => now(), 'updated_at' => now()],
    ]);
});

/** Un encargo de landing de Comprimax («L0105» = 105). */
function revertEncargo(int $number, array $over = []): LandingTask
{
    return LandingTask::forceCreate($over + [
        'product_id' => DB::table('products')->value('id'), 'number' => $number, 'status' => 'tested', 'kind' => 'offer', 'landing_id' => 7,
        'test_landing_id' => 7, 'published_at' => '2026-12-05 10:00:00', 'tested_at' => '2026-12-14 08:00:00',
        'result' => ['state' => 'lost', 'label' => 'Perdió', 'done' => true, 'text' => REVERT_TEXT, 'revert' => true],
    ]);
}

function revertHoy(?string $at = null): ?array
{
    if ($at !== null) {
        test()->travelTo(CarbonImmutable::parse($at));
    }

    // 24/12/2026: va adentro de «Decisiones de hoy»
    $items = collect(app(Calendar::class)->today(CarbonImmutable::now(), true)['items']);

    return $items->concat($items->flatMap(fn (array $i) => $i['children'] ?? []))->firstWhere('item_key', 'rule:landing_revert');
}

function revertMarca(string $status, string $at): void
{
    test()->travelTo(CarbonImmutable::parse($at));
    app(Calendar::class)->mark('rule:landing_revert', substr($at, 0, 10), $status, null, test()->admin);
}

describe('La tarea y la confirmación', function () {
    it('un test perdido sale en «Tu día»; «Ya la cambié» lo confirma y al día siguiente no sale', function () {
        revertEncargo(105, ['tested_at' => '2026-12-14 10:00:00']);
        $t = revertHoy();
        expect($t['title'])->toBe('Vuelve a la landing anterior de Comprimax (L0105)')
            ->and($t['status'])->toBe('pending')
            ->and($t['group'])->toBe('meta')
            ->and($t['priority'])->toBe('alta')
            ->and($t['minutes'])->toBe(10)
            ->and($t['details'])->toContain('Compra 2,1 % antes → 1,5 % después (−28,6 %); visita 70 % → 71 %.')
            ->and($t['details'])->toContain('en Shopify, vuelve a poner la versión de antes de comprimax')
            ->and($t['details'])->not->toContain('Volver a la anterior.');

        revertMarca('done', '2026-12-14 11:00:00');
        $r = app(LandingReverts::class)->forCalendar(CarbonImmutable::now());
        expect($r['pending'])->toBe([])
            ->and(array_column($r['confirmed_today'], 'code'))->toBe(['L0105'])
            ->and(revertHoy()['status'])->toBe('done');
        expect(revertHoy('2026-12-15 09:00:00'))->toBeNull();
    });

    it('la marca de las 9:00 no confirma un test que perdió a las 10:00: hoy sale hecha con su línea, mañana sale ese', function () {
        revertEncargo(105);
        revertMarca('done', '2026-12-14 09:00:00');
        revertEncargo(106, ['tested_at' => '2026-12-14 10:00:00']);
        $t = revertHoy('2026-12-14 10:30:00');
        expect($t['status'])->toBe('done')
            ->and($t['lines'])->toHaveCount(2)
            ->and($t['lines'][0])->toMatchArray(['label' => 'L0105 · Comprimax', 'value' => 'Ya volviste'])
            ->and($t['lines'][1])->toMatchArray(['label' => 'L0106 · Comprimax', 'value' => 'Perdió',
                'note' => 'Perdió a las 10:00, después de que marcaste la tarea: sale otra vez mañana.']);

        $t = revertHoy('2026-12-15 09:00:00');
        expect($t['status'])->toBe('pending')
            ->and($t['title'])->toBe('Vuelve a la landing anterior de Comprimax (L0106)');
    });

    it('«Deshacer» la deja pendiente otra vez; «Descartar hoy» no confirma: sale mañana', function () {
        revertEncargo(105);
        revertMarca('done', '2026-12-14 11:00:00');
        app(Calendar::class)->unmark('rule:landing_revert', '2026-12-14');
        expect(revertHoy()['status'])->toBe('pending');

        revertMarca('dismissed', '2026-12-14 11:30:00');
        expect(revertHoy()['status'])->toBe('dismissed');
        expect(revertHoy('2026-12-15 09:00:00')['status'])->toBe('pending');
    });

    it('con dos pendientes, una sola tarea con dos líneas y «Ya las cambié»', function () {
        revertEncargo(105);
        revertEncargo(106, ['tested_at' => '2026-12-14 09:00:00', 'landing_id' => 9, 'test_landing_id' => 9]);
        $t = revertHoy();
        expect($t['title'])->toBe('Vuelve a las landings anteriores (2)')
            ->and($t['lines'])->toHaveCount(2)
            ->and($t['actions'][0])->toBe(['label' => 'Ya las cambié', 'mark' => 'done']);
    });
});

describe('Lo que no sale', function () {
    it('un test que gana, empata o queda sin muestra; uno perdido de antes (sin «revert»); con el recordatorio apagado', function () {
        foreach (['won' => 101, 'tie' => 102, 'no_sample' => 103] as $state => $n) {
            revertEncargo($n, ['result' => ['state' => $state, 'done' => true, 'text' => 'x']]);
        }
        revertEncargo(104, ['tested_at' => '2026-11-20 10:00:00', 'result' => ['state' => 'lost', 'done' => true, 'text' => REVERT_TEXT]]);
        expect(revertHoy())->toBeNull();

        revertEncargo(105);
        expect(revertHoy())->not->toBeNull();
        TiendaBase::calendario(['store_down', 'store_domain']);
        expect(revertHoy())->toBeNull();
    });

    it('deja de salir si después del test se publicó otro encargo en esa misma landing', function () {
        $lost = revertEncargo(105, ['tested_at' => '2026-12-14 10:00:00']);
        $newer = revertEncargo(108, ['status' => 'testing', 'published_at' => '2026-12-15 09:00:00', 'tested_at' => null, 'result' => null]);
        expect(revertHoy('2026-12-15 10:00:00'))->toBeNull();

        // a una dirección nueva (la 9): la reemplaza un encargo de la 9, o uno que vuelve a cambiar la anterior (la 7)
        $lost->update(['test_landing_id' => 9]);
        $newer->update(['landing_id' => 9, 'test_landing_id' => 9]);
        expect(revertHoy())->toBeNull();
        $newer->update(['landing_id' => null, 'test_landing_id' => 7]);
        expect(revertHoy())->toBeNull();

        // uno publicado antes del test no lo reemplaza
        $newer->update(['landing_id' => 7, 'published_at' => '2026-12-10 09:00:00']);
        expect(revertHoy())->not->toBeNull();
    });
});

describe('Cómo volver', function () {
    it('a una dirección nueva: cambiar en Meta el destino de sus anuncios a la anterior', function () {
        revertEncargo(105, ['landing_id' => 7, 'test_landing_id' => 9]);
        expect(revertHoy()['details'])->toContain('Sus anuncios llevan a la nueva (https://nuviora.shop/products/comprimax-v2): en Meta, cámbiales el destino a la anterior (https://nuviora.shop/products/comprimax).');
    });

    it('un encargo de landing nueva (sin la anterior): la que tenían sus anuncios el día antes de publicar', function () {
        $ad = TiendaBase::anuncio('Comprimax', 'https://nuviora.shop/products/comprimax')['ad'];
        DB::table('meta_ad_landing_changes')->delete();
        DB::table('meta_ad_landing_changes')->insert([
            ['meta_ad_id' => $ad, 'landing_id' => 7, 'url' => 'x', 'changed_at' => '2026-12-01 10:00:00', 'created_at' => now(), 'updated_at' => now()],
            ['meta_ad_id' => $ad, 'landing_id' => 9, 'url' => 'y', 'changed_at' => '2026-12-10 12:00:00', 'created_at' => now(), 'updated_at' => now()],
        ]);
        revertEncargo(110, ['kind' => 'new', 'landing_id' => null, 'test_landing_id' => 9, 'published_at' => '2026-12-10 11:00:00']);
        expect(revertHoy()['details'])->toContain('cámbiales el destino a la anterior (https://nuviora.shop/products/comprimax)');

        DB::table('meta_ad_landing_changes')->delete();
        expect(revertHoy()['details'])->toContain('Vuelve a poner la landing de antes.');
    });
});

it('el test que pierde lleva la marca «revert» y «Tu día» se entera enseguida; el que gana, no', function () {
    $tracker = new class extends LandingTestTracker {
        public array $states = [];

        public function evaluate(LandingTask $task, Carbon $now): array
        {
            $state = $this->states[$task->number];

            return ['state' => $state, 'label' => $state, 'done' => true, 'text' => $state === 'lost' ? REVERT_TEXT : 'Ganó: x'];
        }
    };
    $tracker->states = [105 => 'lost', 106 => 'won'];
    revertEncargo(105, ['status' => 'testing', 'tested_at' => null, 'result' => null]);
    revertEncargo(106, ['status' => 'testing', 'tested_at' => null, 'result' => null]);
    Cache::put('calendar.today.2026-12-14', ['viejo'], 60);

    expect($tracker->run(Carbon::now()))->toBe(2);
    expect(LandingTask::where('number', 105)->first()->result)->toMatchArray(['state' => 'lost', 'revert' => true])
        ->and(LandingTask::where('number', 105)->value('status'))->toBe('tested')
        ->and(LandingTask::where('number', 106)->first()->result)->not->toHaveKey('revert')
        ->and(Cache::has('calendar.today.2026-12-14'))->toBeFalse();
    expect(revertHoy()['title'])->toBe('Vuelve a la landing anterior de Comprimax (L0105)');
});

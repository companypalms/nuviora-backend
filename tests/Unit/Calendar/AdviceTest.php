<?php

use App\Services\Calendar\Rules\Advice;
use App\Services\Calendar\Rules\DayHours;

// 24/12/2026 «Tu asistente»: qué va primero, qué hacer con calma y qué puede esperar (sin base de datos). 540 = 9:00.

$it = fn (string $id, array $more = []) => $more + ['id' => $id, 'title' => ucfirst($id), 'start' => null, 'minutes' => 15, 'earliest' => null, 'stage' => 'normal',
    'late' => false, 'pay' => false, 'waiting' => false, 'group' => false, 'once' => false, 'later' => false, 'date' => '2026-12-23', 'reason' => 'Prioridad normal.'];
$on = fn (array $more = []) => $more + ['now' => 555, 'day_start' => 420, 'minutes_left' => 100, 'phrase' => 'Piensa en hacer mejores sistemas y en mejorar los que ya tienes', 'off' => false, 'day' => 1];

describe('Lo primero', function () use ($it, $on) {
    it('pago atrasado, dinero o clientes, atrasado, urgente y lo demás en su orden', function () use ($it) {
        $list = [$it('normal'), $it('urgente', ['stage' => 'urgent']), $it('atrasada', ['late' => true]), $it('decisiones', ['waiting' => true]), $it('pago', ['late' => true, 'pay' => true]), $it('otra')];

        expect(array_column(Advice::ranked($list, 555), 'id'))->toBe(['pago', 'decisiones', 'atrasada', 'urgente', 'normal', 'otra']);
    });

    it('lo que tiene su hora más tarde o dejó para «Más tarde» no va primero, ni un pago atrasado', function () use ($it) {
        $list = [$it('pago', ['late' => true, 'pay' => true, 'start' => 900]), $it('luego', ['late' => true, 'later' => true]), $it('normal'), $it('ya', ['stage' => 'urgent', 'start' => 570])];

        expect(array_column(Advice::ranked($list, 555), 'id'))->toBe(['ya', 'normal', 'pago', 'luego']);
    });

    it('dice por qué', function () use ($it, $on) {
        $why = fn (array $i) => Advice::build([$i], $on())['first']['reason'];

        expect($why($it('a', ['late' => true, 'pay' => true])))->toBe('Era del miércoles 23/12 y es dinero que alguien espera.')
            ->and($why($it('a', ['pay' => true])))->toContain('pago de hoy')
            ->and($why($it('a', ['waiting' => true])))->toBe('Hay dinero o clientes esperando por ti.')
            ->and($why($it('a', ['reason' => 'Atrasada: era del 4/11.', 'late' => true])))->toBe('Atrasada: era del 4/11.');
    });

    it('sin nada por hacer no aconseja nada', function () use ($on) {
        $r = Advice::build([], $on(['minutes_left' => 0]));

        expect($r['first'])->toBeNull()->and($r['calm'])->toBeNull()->and($r['wait'])->toBe([])->and($r['full'])->toBeNull()->and($r['cross'])->toBeNull();
    });
});

describe('Para hacer con calma', function () use ($it, $on) {
    it('la más larga sin hora; gana la que va con su frase, en el primer hueco después de lo primero', function () use ($it, $on) {
        $list = [$it('pago', ['late' => true, 'pay' => true]), $it('tasa', ['start' => 570, 'minutes' => 5]), $it('largo', ['minutes' => 120]), $it('form', ['title' => 'Mejorar el formulario', 'minutes' => 90])];
        $r = Advice::build($list, $on())['calm'];

        // 9:15 + 15 de lo primero = 9:30; la tasa ocupa hasta las 9:35
        expect($r['id'])->toBe('form')->and($r['start'])->toBe(585)->and($r['reason'])->toBe('Va con tu frase y es de lo más largo que tienes hoy. Cabe completa a las 9:45.');
        expect(Advice::build($list, $on(['phrase' => '']))['calm']['id'])->toBe('largo');
    });

    it('nunca una que ya tiene hora, un pago, las decisiones ni una corta; respeta desde qué hora se puede', function () use ($it, $on) {
        $list = [$it('a'), $it('b', ['minutes' => 60, 'start' => 700]), $it('c', ['minutes' => 60, 'pay' => true, 'start' => 900]), $it('d', ['minutes' => 60, 'group' => true]), $it('e', ['minutes' => 44])];
        expect(Advice::build($list, $on())['calm'])->toBeNull();
        expect(Advice::build([$it('a'), $it('f', ['minutes' => 45, 'earliest' => 660])], $on())['calm']['start'])->toBe(660);
    });

    it('si hoy ya no cabe, lo dice y no trae hora; después de las 19:00 no sale', function () use ($it, $on) {
        $list = [$it('a'), $it('b', ['minutes' => 90])];
        $r = Advice::build($list, $on(['now' => 1050]))['calm'];
        expect($r['start'])->toBeNull()->and($r['reason'])->toContain('Hoy ya no cabe completa.');
        expect(Advice::build($list, $on(['now' => 1150]))['calm'])->toBeNull();
    });

    it('reconoce las palabras de su frase sin acentos ni plurales, y no las de relleno', function () {
        expect(Advice::related('Mejorar el formulario', 'mejores sistemas'))->toBeTrue()
            ->and(Advice::related('El sístema de pedidos', 'mejores sistemas'))->toBeTrue()
            ->and(Advice::related('Hacer todas las cosas', 'Piensa en hacer cosas'))->toBeFalse()
            ->and(Advice::related('Comprar cajas', ''))->toBeFalse();
    });
});

describe('Puede esperar', function () use ($it, $on) {
    $note = fn (string $id, array $more = []) => $it($id, $more + ['once' => true, 'stage' => 'baja']);

    it('solo notas suyas de prioridad baja, hasta tres', function () use ($it, $on, $note) {
        $r = Advice::build([$it('primero', ['stage' => 'urgent']), $note('a'), $note('b'), $note('c'), $note('d'), $note('n', ['stage' => 'normal'])], $on());
        expect($r['wait'])->toBe(['a', 'b', 'c']);
    });

    it('nunca un pago, algo atrasado, con hora, que se repite, del sistema o que habla de dinero o clientes', function () use ($it, $on, $note) {
        $r = Advice::build([$it('primero', ['stage' => 'urgent']), $note('pago', ['pay' => true, 'start' => 900]), $note('tarde', ['late' => true]), $note('hora', ['start' => 800]), $it('sistema', ['stage' => 'baja']),
            $note('x', ['title' => 'Pagarle a Leonel']), $note('y', ['title' => 'Llamar a un cliente']), $note('z', ['title' => 'Ir al banco'])], $on());
        expect($r['wait'])->toBe([]);
    });

    it('si el día no cabe, también las de prioridad normal, después de las de baja', function () use ($it, $on, $note) {
        $list = [$it('primero', ['stage' => 'urgent']), $note('n', ['stage' => 'normal']), $note('a')];
        expect(Advice::build($list, $on())['wait'])->toBe(['a']);
        $r = Advice::build($list, $on(['now' => 1080, 'minutes_left' => 61]));
        expect($r['wait'])->toBe(['a', 'n'])->and($r['full'])->toBe(['work' => 61, 'left' => 60])->and(Advice::MINDS['full'])->toContain($r['mind']);
    });
});

describe('Se cruzan', function () use ($it, $on) {
    it('dice las dos y a qué hora empezaría la segunda', function () use ($it, $on) {
        $r = Advice::build([$it('a', ['start' => 900, 'minutes' => 30]), $it('b', ['start' => 915, 'minutes' => 30]), $it('c', ['start' => 600])], $on())['cross'];
        expect($r)->toBe(['first' => 'A', 'start' => 900, 'end' => 930, 'id' => 'b', 'second' => 'B', 'second_start' => 915, 'to' => 930]);
    });

    it('las que van juntas no se cruzan; lo que ya pasó no se nombra; si no cabe, sin hora', function () use ($it, $on) {
        expect(Advice::build([$it('a', ['start' => 900]), $it('b', ['start' => 900])], $on())['cross'])->toBeNull()
            ->and(Advice::build([$it('a', ['start' => 430, 'minutes' => 30]), $it('b', ['start' => 445])], $on())['cross'])->toBeNull()
            ->and(Advice::build([$it('a', ['start' => 1080, 'minutes' => 60]), $it('b', ['start' => 1095, 'minutes' => 30])], $on())['cross']['to'])->toBeNull();
    });
});

it('un domingo o un feriado dice que descanse y solo nombra un pago atrasado', function () use ($it, $on) {
    $r = Advice::build([$it('a', ['minutes' => 90, 'stage' => 'urgent'])], $on(['off' => true, 'minutes_left' => 2000]));
    expect($r['off'])->toBeTrue()->and($r['first'])->toBeNull()->and($r['calm'])->toBeNull()->and($r['full'])->toBeNull()->and(Advice::MINDS['off'])->toContain($r['mind']);
    expect(Advice::build([$it('a'), $it('p', ['late' => true, 'pay' => true])], $on(['off' => true]))['first']['id'])->toBe('p');
});

it('el primer hueco: salta lo que tiene hora y no pasa de las 19:00', function () use ($it) {
    expect(DayHours::gap([$it('a', ['start' => 540, 'minutes' => 60])], 45, 530))->toBe(600)
        ->and(DayHours::gap([], 60, 300))->toBe(420)
        ->and(DayHours::gap([], 60, 1085))->toBeNull();
});

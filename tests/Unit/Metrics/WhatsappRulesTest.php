<?php

use App\Services\Metrics\Rules\WhatsappRules;

// Panel del dueño › WhatsApp (whatsapp-11 y n8n-11): las reglas puras de la atención por WhatsApp. El reloj solo corre con
// alguna tienda abierta (la jornada), las esperas, las personas que escribieron y los mensajes automáticos. Sin base de datos.

$jornada = fn (array $days) => WhatsappRules::intervals(array_map(fn ($d) => ['date' => substr($d[0], 0, 10), 'open_at' => $d[0], 'close_at' => $d[1]], $days), '2026-12-20 12:00:00');

describe('El reloj de la jornada', function () use ($jornada) {
    it('arma los tramos abiertos: un día pasado sin cierre llega a las 23:59:59 y el de hoy, hasta ahora', function () {
        $days = [
            ['date' => '2026-12-07', 'open_at' => '2026-12-07 08:00:00', 'close_at' => '2026-12-07 19:00:00'],
            ['date' => '2026-12-08', 'open_at' => '2026-12-08 08:00:00', 'close_at' => null],
            ['date' => '2026-12-05', 'open_at' => '2026-12-05 08:00:00', 'close_at' => null],
        ];
        expect(WhatsappRules::intervals($days, '2026-12-08 10:00:00'))->toBe([
            ['2026-12-05 08:00:00', '2026-12-05 23:59:59'],
            ['2026-12-07 08:00:00', '2026-12-07 19:00:00'],
            ['2026-12-08 08:00:00', '2026-12-08 10:00:00'],
        ]);
    });

    it('lo que llega de noche empieza a contar al abrir', function () use ($jornada) {
        $open = $jornada([['2026-12-07 08:00:00', '2026-12-07 19:00:00'], ['2026-12-08 08:00:00', '2026-12-08 19:00:00']]);
        // 30 minutos el 07/12 (18:30 a 19:00) y 20 el 08/12 (8:00 a 8:20)
        expect(WhatsappRules::openHours('2026-12-07 18:30:00', '2026-12-08 08:20:00', $open))->toBe(0.8333);
    });

    it('dos tiendas abiertas a la vez cuentan una sola vez; con todo cerrado no suma nada', function () use ($jornada) {
        $open = $jornada([['2026-12-07 08:00:00', '2026-12-07 19:00:00'], ['2026-12-07 09:00:00', '2026-12-07 20:00:00']]);
        expect($open)->toBe([['2026-12-07 08:00:00', '2026-12-07 20:00:00']]);
        expect(WhatsappRules::openHours('2026-12-07 07:00:00', '2026-12-07 20:30:00', $open))->toBe(12.0);
        expect(WhatsappRules::openHours('2026-12-07 21:00:00', '2026-12-07 22:00:00', $open))->toBe(0.0);
    });

    it('un domingo sin jornada no suma nada', function () use ($jornada) {
        $open = $jornada([['2026-12-12 08:00:00', '2026-12-12 19:00:00'], ['2026-12-14 08:00:00', '2026-12-14 19:00:00']]);
        // 10 minutos el sábado y 10 el lunes
        expect(WhatsappRules::openHours('2026-12-12 18:50:00', '2026-12-14 08:10:00', $open))->toBe(0.3333);
    });

    it('sin ninguna jornada, o con la respuesta antes del mensaje, es 0', function () {
        expect(WhatsappRules::openHours('2026-12-07 10:00:00', '2026-12-07 11:00:00', []))->toBe(0.0);
        expect(WhatsappRules::openHours('2026-12-07 11:00:00', '2026-12-07 10:00:00', [['2026-12-07 08:00:00', '2026-12-07 19:00:00']]))->toBe(0.0);
    });
});

describe('Las esperas', function () use ($jornada) {
    it('varios mensajes seguidos del cliente son una sola espera, desde el primero; lo que nadie contestó sale sin horas', function () use ($jornada) {
        $open = $jornada([['2026-12-07 08:00:00', '2026-12-07 19:00:00']]);
        $rows = [
            ['client_id' => 5, 'at' => '2026-12-07 10:00:00', 'prev_client' => null, 'reply_at' => '2026-12-07 10:30:00', 'seller' => 1],
            // el segundo mensaje seguido: el anterior que cuenta es del cliente → no empieza otra espera
            ['client_id' => 5, 'at' => '2026-12-07 10:02:00', 'prev_client' => 1, 'reply_at' => '2026-12-07 10:30:00', 'seller' => 1],
            ['client_id' => 5, 'at' => '2026-12-07 11:00:00', 'prev_client' => 0, 'reply_at' => null, 'seller' => 1],
        ];
        expect(iterator_to_array(WhatsappRules::waits($rows, $open), false))->toBe([
            ['seller' => 1, 'hours' => 0.5],
            ['seller' => 1, 'hours' => null],
        ]);
    });

    it('acepta las filas como objetos (como llegan de la base) y sin vendedora', function () use ($jornada) {
        $open = $jornada([['2026-12-07 08:00:00', '2026-12-07 19:00:00']]);
        $rows = [(object) ['client_id' => 7, 'at' => '2026-12-07 21:00:00', 'prev_client' => null, 'reply_at' => '2026-12-08 08:10:00', 'seller' => null]];
        // contestó con todo cerrado (el 08/12 no tiene jornada en este ejemplo): 0 horas
        expect(iterator_to_array(WhatsappRules::waits($rows, $open), false))->toBe([['seller' => null, 'hours' => 0.0]]);
    });

    it('«todavía puede subir» si el período toca las últimas 24 horas', function () {
        expect(WhatsappRules::repliesOpen('2026-12-08 23:59:59', '2026-12-08 10:00:00'))->toBeTrue();
        expect(WhatsappRules::repliesOpen('2026-12-06 23:59:59', '2026-12-08 10:00:00'))->toBeFalse();
    });
});

describe('Personas que escribieron', function () {
    $rows = [
        // A: nueva, con vendedora, le contestaron, compró y se entregó
        ['is_new' => 1, 'has_seller' => 1, 'replied' => 1, 'ordered' => 1, 'bought' => 1],
        // B: nueva, sin nada (escribió de noche y nadie la tomó)
        ['is_new' => 1, 'has_seller' => 0, 'replied' => 0, 'ordered' => 0, 'bought' => 0],
        // C: de antes, con vendedora, nadie le contestó, su pedido va en camino
        ['is_new' => 0, 'has_seller' => 1, 'replied' => 0, 'ordered' => 1, 'bought' => 0],
        // D: de antes, con vendedora, contestada, pedido entregado
        ['is_new' => 0, 'has_seller' => 1, 'replied' => 1, 'ordered' => 1, 'bought' => 1],
        // E: nueva, con vendedora, contestada, sin pedido
        (object) ['is_new' => 1, 'has_seller' => 1, 'replied' => 1, 'ordered' => 0, 'bought' => 0],
    ];

    it('cuenta a todas, aparte las nuevas, y de ellas sin vendedora, sin respuesta y las que compraron', function () use ($rows) {
        expect(WhatsappRules::persons($rows))->toBe(['wrote' => 5, 'new' => 3, 'no_seller' => 1, 'no_reply' => 2, 'ordered' => 3, 'bought' => 2]);
        expect(WhatsappRules::persons([]))->toBe(['wrote' => 0, 'new' => 0, 'no_seller' => 0, 'no_reply' => 0, 'ordered' => 0, 'bought' => 0]);
    });

    it('las tres tarjetas: cuántas de cuántas, contra el período anterior y en gris si todavía cambian', function () use ($rows) {
        $now = WhatsappRules::persons($rows);
        $before = ['wrote' => 4, 'new' => 2, 'no_seller' => 2, 'no_reply' => 1, 'ordered' => 2, 'bought' => 1];
        $cards = array_column(WhatsappRules::personCards($now, $before, true), null, 'key');
        expect(array_keys($cards))->toBe(['no_seller', 'no_reply', 'bought']);

        expect($cards['no_seller']['label'])->toBe('Sin vendedora');
        expect($cards['no_seller']['value'])->toBe(1);
        expect($cards['no_seller']['detail'])->toBe('1 de 5 (20 %)');
        expect($cards['no_seller']['change'])->toBe(-50.0);
        expect($cards['no_seller']['better'])->toBe('lower');

        expect($cards['no_reply']['label'])->toBe('Nadie les contestó');
        expect($cards['no_reply']['value'])->toBe(2);
        expect($cards['no_reply']['detail'])->toBe('2 de 5 (40 %)');
        expect($cards['no_reply']['change'])->toBe(100.0);

        expect($cards['bought']['label'])->toBe('Compraron');
        expect($cards['bought']['value'])->toBe(2);
        expect($cards['bought']['detail'])->toBe('2 de 5 (40 %) · 3 tenían o hicieron un pedido');
        expect($cards['bought']['better'])->toBe('higher');
        expect($cards['bought']['neutral'])->toBeTrue();

        // Un período ya terminado se compara con color
        expect(WhatsappRules::personCards($now, $before, false)[2]['neutral'])->toBeFalse();
    });

    it('con una sola persona habla en singular, y sin nadie no inventa porcentajes', function () {
        $one = ['wrote' => 3, 'new' => 0, 'no_seller' => 0, 'no_reply' => 1, 'ordered' => 1, 'bought' => 1];
        $cards = array_column(WhatsappRules::personCards($one, $one, false), null, 'key');
        expect($cards['no_reply']['detail'])->toBe('1 de 3 (33,3 %)');
        expect($cards['bought']['detail'])->toBe('1 de 3 (33,3 %) · 1 tenía o hizo un pedido');

        $none = WhatsappRules::persons([]);
        $cards = array_column(WhatsappRules::personCards($none, $none, false), null, 'key');
        expect($cards['no_seller']['value'])->toBe(0);
        expect($cards['no_seller']['detail'])->toBe('0 de 0');
    });
});

describe('Mensajes automáticos', function () {
    $msg = fn (string $template, int $client, ?int $order, string $at, array $extra = []) => $extra + [
        'template' => $template, 'client_id' => $client, 'order_id' => $order, 'at' => $at, 'failed' => 0, 'delivered' => 0,
        'next_in_at' => null, 'next_auto_at' => null,
    ];

    it('salieron, contestaron (antes del siguiente automático y en 24 horas) y entregados, de la que más salió a la que menos', function () use ($msg) {
        $rows = [
            // Confirmación: A contesta a la media hora y su pedido se entregó
            $msg('confirmacion_pedido_nuevo_competencia', 1, 1, '2026-12-07 10:00:00', ['delivered' => 1, 'next_in_at' => '2026-12-07 10:30:00']),
            // B no contesta la confirmación: le llega el recordatorio a las 11:00 y contesta a las 11:20 (le cuenta al recordatorio)
            $msg('confirmacion_pedido_nuevo_competencia', 2, 2, '2026-12-07 10:00:00', ['next_in_at' => '2026-12-07 11:20:00', 'next_auto_at' => '2026-12-07 11:00:00']),
            // C: Meta la rechazó
            $msg('confirmacion_pedido_nuevo_competencia', 3, 3, '2026-12-07 10:00:00', ['failed' => 1]),
            $msg('no_respondio_confirmacion_en_1_hora_2', 2, 2, '2026-12-07 11:00:00', ['next_in_at' => '2026-12-07 11:20:00']),
            // D contesta el cancelado al día siguiente, pasadas las 24 horas
            (object) $msg('cancelado_basico', 4, 4, '2026-12-07 10:00:00', ['next_in_at' => '2026-12-08 10:01:00']),
        ];
        $out = WhatsappRules::templates($rows);
        expect(array_column($out, 'template'))->toBe(['confirmacion_pedido_nuevo_competencia', 'cancelado_basico', 'no_respondio_confirmacion_en_1_hora_2']);

        $confirm = $out[0];
        expect($confirm['label'])->toBe('Confirma tu pedido');
        expect([$confirm['sent'], $confirm['failed'], $confirm['replied'], $confirm['replied_pct']])->toBe([2, 1, 1, 50.0]);
        expect([$confirm['orders'], $confirm['delivered'], $confirm['delivered_pct'], $confirm['replied_orders'], $confirm['delivered_replied']])->toBe([2, 1, 50.0, 1, 1]);

        $cancel = $out[1];
        expect($cancel['label'])->toBe('Cancelado');
        expect([$cancel['sent'], $cancel['replied'], $cancel['replied_pct']])->toBe([1, 0, 0.0]);

        $reminder = $out[2];
        expect($reminder['label'])->toBe('Recordatorio de la 1 hora');
        expect([$reminder['sent'], $reminder['replied'], $reminder['replied_pct'], $reminder['delivered'], $reminder['delivered_pct']])->toBe([1, 1, 100.0, 0, 0.0]);
    });

    it('una plantilla que no está en la lista sale con su propio nombre; sin pedido no cuenta en «Entregados»', function () use ($msg) {
        $out = WhatsappRules::templates([$msg('plantilla_nueva_x', 9, null, '2026-12-07 10:00:00')]);
        expect($out[0]['label'])->toBe('plantilla_nueva_x');
        expect([$out[0]['sent'], $out[0]['orders'], $out[0]['delivered_pct']])->toBe([1, 0, null]);
    });

    it('una plantilla que solo falló sale con 0 salieron y sin porcentaje', function () use ($msg) {
        $out = WhatsappRules::templates([$msg('entregado_basico', 9, 9, '2026-12-07 10:00:00', ['failed' => 1])]);
        expect([$out[0]['sent'], $out[0]['failed'], $out[0]['replied_pct'], $out[0]['orders']])->toBe([0, 1, null, 0]);
    });
});

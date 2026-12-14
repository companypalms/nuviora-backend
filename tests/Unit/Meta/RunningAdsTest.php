<?php

use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Decisions\Rules\CampaignRules;

// .225 (meta-ads-2; dueño, 14/12/2026: "se arregla: el conteo de anuncios corriendo descuenta los que hoy se mandan a apagar en
// esa ciudad"): con 2 anuncios o menos corriendo, sin contar lo que se apaga hoy, no se baja ni se pausa mientras haya batches.

/** Un anuncio de la campaña $campaign con su creativo. */
function corriendoAd(string $campaign, ?int $creative, bool $active = true): array
{
    return ['campaign_meta_id' => $campaign, 'adset_meta_id' => 's1', 'creative_id' => $creative, 'active' => $active, 'name' => "A{$creative}"];
}

/** Un creativo con su veredicto general y, en la campaña C1, lo de esa ciudad. */
function corriendoCreativo(string $general, array $here = []): array
{
    return ['verdict' => ['key' => $general], 'cities' => [['campaign_meta_id' => 'C1', 'city' => 'Distrito Capital', 'active' => true] + $here,
        ['campaign_meta_id' => 'C2', 'city' => 'Aragua', 'active' => true, 'key' => 'loser']]];
}

describe('.225: los anuncios que siguen corriendo después de apagar lo de hoy (PHP puro)', function () {
    it('descuenta el anuncio perdedor, el ganador que para aquí y el creativo que aquí pierde; no el que perdió en otra ciudad', function () {
        $f = ['ads' => [
            'A1' => corriendoAd('C1', 10),
            'A2' => corriendoAd('C1', 11),     // su creativo pierde aquí (regla 9): «Apaga C… aquí pierde»
            'A3' => corriendoAd('C1', 12),     // un ganador que para aquí (stop)
            'A4' => corriendoAd('C1', 14),     // el anuncio, perdedor por su cuenta
            'A5' => corriendoAd('C1', 10, false),
            'A6' => corriendoAd('C1', 13),     // su creativo perdió en Aragua, aquí no (.183: aquí no se apaga)
            'A7' => corriendoAd('C2', 10),     // de otra campaña
        ]];
        $out = ['ads' => ['A4' => ['key' => 'loser']], 'creatives' => [
            10 => corriendoCreativo('proven', ['key' => 'proven']),
            11 => corriendoCreativo('failing', ['key' => 'loser']),
            12 => corriendoCreativo('proven', ['key' => 'failing', 'stop' => true]),
            13 => corriendoCreativo('loser', ['key' => 'intermediate']),
            14 => corriendoCreativo('intermediate', ['key' => 'intermediate']),
        ]];

        expect(MetaDecisions::running($f, $out, 'C1'))->toBe(2)
            // un creativo sin la ciudad (o sin creativo) cuenta si el anuncio no pierde
            ->and(MetaDecisions::running(['ads' => ['X' => corriendoAd('C9', null), 'Y' => corriendoAd('C9', 10)]], $out, 'C9'))->toBe(2);
    });

    it('Comprimax Caracas: 3 prendidos y uno de un creativo que ahí pierde: quedan 2 y se lanzan 2 batches', function () {
        $f = ['ads' => ['A1' => corriendoAd('C1', 10), 'A2' => corriendoAd('C1', 14), 'A3' => corriendoAd('C1', 11)]];
        $out = ['ads' => [], 'creatives' => [10 => corriendoCreativo('proven', ['key' => 'proven']), 11 => corriendoCreativo('failing', ['key' => 'loser']),
            14 => corriendoCreativo('intermediate', ['key' => 'intermediate'])]];
        $running = MetaDecisions::running($f, $out, 'C1');

        $a = (new CampaignRules(DecisionSettings::defaults()))->action(['c' => 4.72, 'be' => 6.40, 'mode' => 'normal', 'budget' => 43.20, 'spend3' => 108.88,
            'purchases3' => 13, 'running' => $running, 'bank_ready' => ['B0164', 'B0173', 'B0177'],
            'ladder' => ['batch' => null, 'lowered' => null, 'span' => null, 'recent' => null]]);

        expect($running)->toBe(2)
            ->and($a['key'])->toBe('intervene')->and($a['launch'])->toBe(2)
            ->and($a['reading'])->toEndWith('Solo quedan 2 anuncios corriendo (los demás están apagados, Meta los rechazó o se apagan hoy): no se juzga la campaña por tan pocos.');
    });
});

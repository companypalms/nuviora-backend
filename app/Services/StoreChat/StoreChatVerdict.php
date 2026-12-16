<?php

namespace App\Services\StoreChat;

use App\Models\Product;
use App\Models\Setting;
use App\Services\Storefront\StorefrontCatalog;
use Carbon\CarbonImmutable;

/**
 * El veredicto de cada día de «¿Vende más con el chat?» (`tienda:chat-veredicto`, a las 06:00; pregunta 4, la A). Mira los
 * productos con el chat prendido en la mitad de las visitas que todavía no tienen veredicto:
 * - con 100 pedidos de cada lado y al menos 14 días: si con chat vende igual o más, pasa solo a todos; si vende un 15 % menos
 *   (o todavía menos), se apaga solo en ese producto. Las dos, con su campanita y sus números;
 * - a los 30 días sin llegar a la muestra, avisa una sola vez y sigue en la mitad: decide el dueño.
 * Con --dry-run dice lo que haría, sin cambiar nada ni avisar.
 */
class StoreChatVerdict
{
    public function __construct(private StoreChatKpis $kpis)
    {
    }

    /** @return list<string> lo que pasó con cada producto, en palabras */
    public function run(CarbonImmutable $now, bool $dryRun = false): array
    {
        $s = StoreChat::settings();
        if (!$s['enabled']) {
            return ['Apagado: «Prendido en tus landings» está apagado en «Chat de la tienda» › «Ajustes». No se decidió nada.'];
        }
        $lines = [];
        $rollout = $s['rollout'];
        $ids = $s['product_ids'];
        $changed = false;
        foreach ($s['product_ids'] as $id) {
            $r = $rollout[$id] ?? null;
            if ($r === null || $r['mode'] !== StoreChatRules::HALF || $r['verdict'] !== null) {
                continue;
            }
            $k = $this->kpis->product($id, $r, $now);
            $name = ($p = Product::find($id)) ? StoreChatFacts::name($p) : "el producto {$id}";
            $numbers = 'con chat: ' . StoreChatKpis::num($k['on']['per100']) . ' pedidos por cada 100 visitas · sin chat: ' . StoreChatKpis::num($k['off']['per100']);
            $at = $now->toDateTimeString();
            switch ($k['verdict']['key']) {
                case 'better':
                    $lines[] = "{$name}: vende igual o más con el chat ({$numbers}). " . ($dryRun ? 'Pasaría a todas las visitas.' : 'Pasa a todas las visitas.');
                    if (!$dryRun) {
                        $rollout[$id] = ['mode' => StoreChatRules::ALL, 'decided_at' => $at, 'verdict' => 'better'] + $r;
                        StoreChatWidget::tell('store_chat_all', "El chat de tus landings vende igual o más en {$name} ({$numbers}). Desde hoy lo ven todas las visitas.");
                        $changed = true;
                    }
                    break;
                case 'worse':
                    $lines[] = "{$name}: con el chat vende menos ({$numbers}). " . ($dryRun ? 'Se apagaría en ese producto.' : 'Se apaga en ese producto.');
                    if (!$dryRun) {
                        $rollout[$id] = ['decided_at' => $at, 'verdict' => 'worse'] + $r;
                        $ids = array_values(array_diff($ids, [$id]));
                        StoreChatWidget::tell('store_chat_off', "Con el chat, {$name} vende menos ({$numbers}). Se apagó solo en ese producto: lo vuelves a prender en «Chat de la tienda» › «Ajustes».");
                        $changed = true;
                    }
                    break;
                case 'no_sample':
                    if ($r['warned_at'] !== null) {
                        $lines[] = "{$name}: sigue sin muestra (ya te avisé).";
                        break;
                    }
                    $lines[] = "{$name}: " . StoreChatKpis::NO_SAMPLE_DAYS . ' días sin juntar ' . StoreChatKpis::ORDERS . ' pedidos de cada lado ('
                        . "{$k['on']['orders']} con chat · {$k['off']['orders']} sin chat). " . ($dryRun ? 'Avisaría.' : 'Te aviso y sigue en la mitad.');
                    if (!$dryRun) {
                        $rollout[$id] = ['warned_at' => $at] + $r;
                        StoreChatWidget::tell('store_chat_wait', "El chat en {$name} lleva " . StoreChatKpis::NO_SAMPLE_DAYS . ' días sin juntar ' . StoreChatKpis::ORDERS
                            . " pedidos de cada lado ({$k['on']['orders']} con chat · {$k['off']['orders']} sin chat). Sigue en la mitad de las visitas: decide tú en «Chat de la tienda» › «Ajustes».");
                        $changed = true;
                    }
                    break;
                default:
                    $lines[] = "{$name}: midiendo ({$k['on']['orders']} pedidos con chat y {$k['off']['orders']} sin chat; día {$k['days']}).";
            }
        }
        if ($changed) {
            Setting::set(StoreChatRules::SETTING, StoreChatRules::settings(['rollout' => $rollout, 'product_ids' => $ids] + StoreChat::settings()));
            StorefrontCatalog::refresh();
        }

        return $lines !== [] ? $lines : ['Ningún producto se está midiendo en la mitad de las visitas.'];
    }
}

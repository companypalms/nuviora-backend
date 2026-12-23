<?php

namespace App\Console\Commands;

use App\Services\Storefront\CourierCampaigns;
use App\Services\Storefront\StoreWatch;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * tienda-11 (dueño, 14/12/2026): cada 10 minutos, el vigilante abre la landing de cada producto con campañas prendidas y avisa
 * si alguna no abre (Storefront\StoreWatch). Con --dry-run solo dice qué abre y qué no: no guarda ni avisa. Solo abre las
 * páginas como un visitante: nunca cambia nada en Shopify ni en Meta.
 *
 * Nunca «Agotado» (dueño, 22/12/2026): en la misma vuelta, y antes de abrir nada, mira si un producto que no se puede mandar por
 * encomienda tiene una campaña prendida al Resto de Venezuela (Storefront\CourierCampaigns). Cada uno con su interruptor: si uno
 * falla o está apagado, el otro corre igual.
 */
class StoreWatchCommand extends Command
{
    protected $signature = 'tienda:vigilar {--dry-run : Solo mostrar qué abre y qué no, sin guardar ni avisar}';

    protected $description = 'Tienda: abre las landings con campañas prendidas y avisa si alguna no abre';

    public function handle(StoreWatch $watch, CourierCampaigns $campaigns): int
    {
        try {
            $c = $campaigns->run(CarbonImmutable::now(), (bool) $this->option('dry-run'));
            foreach ($c['short'] as $product) {
                $this->line("{$product} · no hay para mandar por encomienda y su campaña del Resto de Venezuela sigue prendida");
            }
            if ($c['notified'] > 0) {
                $this->line("Avisos de campañas: {$c['notified']}");
            }
        } catch (Throwable $e) {
            report($e);
        }
        $r = $watch->run(CarbonImmutable::now(), (bool) $this->option('dry-run'));
        if (!$r['enabled']) {
            $this->line('Apagado: «La landing no abre» está apagado en «Tu día» › «Recordatorios fijos». No se revisó ninguna landing.');

            return self::SUCCESS;
        }
        if ($r['checked'] === []) {
            $this->line('Ninguna landing con campañas prendidas.');
        }
        foreach ($r['checked'] as $c) {
            $this->line("{$c['product']} · " . match ($c['ok']) {
                true => 'abre',
                false => 'no abre: ' . $c['reason'] . ($c['detail'] ? " ({$c['detail']})" : ''),
                null => $c['reason'] !== null ? 'no se pudo revisar: Shopify pidió comprobar que no es un robot' . ($c['detail'] ? " ({$c['detail']})" : '')
                    : 'no se pudo saber (la tienda pidió esperar): se mira en la próxima vuelta',
            } . " · {$c['url']}");
        }
        if ($r['offline']) {
            $this->line('Sin internet en el servidor: ninguna landing abrió y la página de control tampoco respondió. No se cambió nada.');
        }
        if ($r['notified'] > 0) {
            $this->line("Avisos: {$r['notified']}");
        }

        return self::SUCCESS;
    }
}

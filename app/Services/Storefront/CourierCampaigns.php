<?php

namespace App\Services\Storefront;

use App\Models\CalendarMark;
use App\Models\Product;
use App\Models\Setting;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\CalendarSettings;
use App\Services\Orders\CourierZone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Nunca «Agotado» (dueño, 22/12/2026): si ninguna ciudad que manda encomiendas tiene un producto, el formulario no se lo ofrece al
 * resto del país; si además tiene una campaña prendida al Resto de Venezuela, avisa al dueño para que la apague: suena la campanita
 * de los Admin activos (una vez por caso) y sale en «Tu día». El sistema no apaga nada en Meta.
 *
 * - Qué no se puede mandar lo dice el formulario mismo (StorefrontCatalog::stockNow, sin caché): así nunca dicen cosas distintas. Un
 *   producto «En testeo» (que se pide sin stock), con las encomiendas o «Nunca decir «Agotado»» apagados: no avisa.
 * - Una campaña está prendida si ella y alguno de sus anuncios están ACTIVE en una cuenta activa (como StoreWatch), y es del Resto
 *   de Venezuela si está clasificada en esa zona (CourierZone). Es lo último que leyó meta:sync (cada 30 minutos): aquí no se llama
 *   a Meta. Si se apaga desde el sistema, se nota al momento.
 * - Se mira cada 10 minutos, dentro de tienda:vigilar, y «Tu día» lo mira otra vez al abrirse: se tilda sola al apagar la campaña o
 *   al volver a haber. Los casos se guardan en settings (SETTING), sin tabla nueva.
 * - El interruptor es el recordatorio fijo «Apagar la campaña del Resto de Venezuela»: apagado, ni tarea ni campanita.
 */
class CourierCampaigns
{
    public const RULE = 'courier_campaign';

    public const ITEM = 'rule:' . self::RULE;

    /** Los casos: {id del producto: {product, since, notified_at, ended_at, why}}, con las horas en la del negocio. */
    public const SETTING = 'storefront_courier_campaigns';

    public function __construct(private StorefrontCatalog $catalog)
    {
    }

    public function enabled(): bool
    {
        return (bool) (app(CalendarSettings::class)->rules()[self::RULE]['on'] ?? true);
    }

    /**
     * Una vuelta. Con $dry solo dice cuáles hay que apagar: no guarda, no borra marcas ni avisa.
     *
     * @return array{enabled: bool, short: list<string>, notified: int}
     */
    public function run(CarbonImmutable $now, bool $dry = false): array
    {
        $enabled = $this->enabled();
        // Apagado (el recordatorio, las encomiendas o «Nunca decir «Agotado»»): se olvidan los casos; al prenderlo, vuelve a avisar
        $look = $enabled ? $this->look() : null;
        $result = ['enabled' => $enabled, 'short' => array_values(array_column($look['short'] ?? [], 'product')), 'notified' => 0];
        if ($dry) {
            return $result;
        }
        $state = self::state();
        $next = $look === null ? ['state' => [], 'started' => [], 'ring' => []]
            : CourierCampaignRules::next($state, $look['short'], $this->over($state, $look), $now->setTimezone(config('app.timezone')));
        if ($next['state'] == $state) { // sin importar el orden de las claves (la base puede devolverlas en otro)
            return $result;
        }
        // Primero se guarda y después suena: si el aviso falla, no se repite cada 10 minutos (la tarea queda igual en «Tu día»)
        Setting::set(self::SETTING, $next['state']);
        // Si hoy ya la había tildado o descartado y cae otro producto, vuelve a quedar pendiente (como «La landing no abre»)
        $today = $now->setTimezone(config('app.timezone'))->toDateString();
        if ($next['started'] !== [] && CalendarMark::where('item_key', self::ITEM)->whereDate('occurs_on', $today)->exists()) {
            app(Calendar::class)->unmark(self::ITEM, $today);
        }
        Calendar::forgetToday();
        if ($next['ring'] !== []) {
            $result['notified'] = $this->ring(array_map(fn (int $id) => $next['state'][$id]['product'], $next['ring']));
        }

        return $result;
    }

    /**
     * «Tu día»: las que hay que apagar ahora y las que se resolvieron hoy. Mira en el momento (no espera la vuelta de los 10
     * minutos), así se tilda sola apenas se apaga la campaña o vuelve a haber. null si está apagado.
     *
     * @return ?array{open: list<array>, closed: list<array>}
     */
    public function forCalendar(CarbonImmutable $now): ?array
    {
        $look = $this->enabled() ? $this->look() : null;
        if ($look === null) {
            return null;
        }
        $now = $now->setTimezone(config('app.timezone'));
        $before = self::state();
        $state = CourierCampaignRules::next($before, $look['short'], $this->over($before, $look), $now)['state'];
        $out = ['open' => [], 'closed' => []];
        foreach ($look['short'] as $id => $s) {
            // Recién visto aquí y todavía no en la vuelta de los 10 minutos: sin «desde»
            $known = isset($before[$id]) && $before[$id]['ended_at'] === null;
            $out['open'][] = $s + ['since' => $known ? $before[$id]['since'] : null];
        }
        foreach ($state as $row) {
            if ($row['ended_at'] !== null && str_starts_with($row['ended_at'], $now->toDateString())) {
                $out['closed'][] = ['product' => $row['product'], 'why' => $row['why'], 'at' => $row['ended_at']];
            }
        }
        usort($out['open'], fn ($a, $b) => $a['product'] <=> $b['product']);
        usort($out['closed'], fn ($a, $b) => $a['product'] <=> $b['product']);

        return $out;
    }

    /**
     * Lo de este momento: los productos con campaña prendida al Resto de Venezuela, los que se pueden mandar y los que no. null si
     * no aplica (las encomiendas o «Nunca decir «Agotado»» apagados).
     *
     * @return ?array{live: list<int>, stocked: list<int>, short: array<int, array{product: string, campaigns: list<string>, read_at: ?string}>}
     */
    private function look(): ?array
    {
        $s = StorefrontCatalog::settings();
        if (!$s['never_sold_out'] || StorefrontCatalog::courierOrigins($s) === []) {
            return null;
        }
        $live = $this->liveCampaigns();
        $out = ['live' => array_keys($live), 'stocked' => [], 'short' => []];
        foreach (Product::whereIn('id', $out['live'])->orderBy('id')->get() as $product) {
            // Va por producto: también el de otra tienda (sus ajustes son los de su tienda)
            $stock = $this->catalog->enabledFor($product, $s) ? $this->catalog->stockNow($product) : null;
            if ($stock === null) {
                continue; // no va en el formulario o está «En testeo»
            }
            if ($stock['courier'] !== null) {
                $out['stocked'][] = (int) $product->id;
            } else {
                $out['short'][(int) $product->id] = ['product' => StorefrontCatalog::nameOf($product)] + $live[(int) $product->id];
            }
        }

        return $out;
    }

    /** @return array<int, array{campaigns: list<string>, read_at: ?string}> por producto; read_at: cuándo se leyó Meta por última vez */
    private function liveCampaigns(): array
    {
        $zone = CourierZone::id();
        if ($zone === null) {
            return [];
        }
        $out = [];
        foreach (DB::table('meta_campaigns as c')->join('meta_ad_accounts as acc', 'acc.id', '=', 'c.meta_ad_account_id')
            ->where('acc.is_active', true)->where('c.city_id', $zone)->whereNotNull('c.product_id')
            ->where('c.effective_status', 'ACTIVE')->whereNull('c.missing_since')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('meta_ads as a')->whereColumn('a.campaign_meta_id', 'c.meta_id')
                ->where('a.effective_status', 'ACTIVE')->whereNull('a.missing_since'))
            ->orderBy('c.id')->get(['c.product_id', 'c.name', 'c.meta_id', 'acc.last_synced_at']) as $c) {
            $row = $out[(int) $c->product_id] ?? ['campaigns' => [], 'read_at' => null];
            $row['campaigns'][] = (string) ($c->name ?: $c->meta_id);
            // Con varias cuentas, la que se leyó hace más tiempo
            $row['read_at'] = $c->last_synced_at === null ? $row['read_at'] : min(array_filter([$row['read_at'], (string) $c->last_synced_at]));
            $out[(int) $c->product_id] = $row;
        }

        return $out;
    }

    /** Por qué terminó cada caso que ya no está (CourierCampaignRules::next). @return array<int, string> */
    private function over(array $state, array $look): array
    {
        $out = [];
        foreach (array_keys(array_diff_key($state, $look['short'])) as $id) {
            if (!in_array($id, $look['live'], true)) {
                $out[$id] = 'campaign';
            } elseif (in_array($id, $look['stocked'], true)) {
                $out[$id] = 'stock';
            }
        }

        return $out;
    }

    /** @return array<int, array{product: string, since: string, notified_at: ?string, ended_at: ?string, why: ?string}> */
    private static function state(): array
    {
        $saved = Setting::get(self::SETTING, []);

        return is_array($saved) ? $saved : [];
    }

    /** La campanita de cada Admin activo. Si con uno falla, a los demás les llega igual. */
    private function ring(array $products): int
    {
        $text = CourierCampaignRules::bell($products);
        $sent = 0;
        foreach (StoreWatch::owners() as $owner) {
            try {
                $owner->notify(new MetaWorkNotification(self::RULE, $text, '/calendario'));
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }
}

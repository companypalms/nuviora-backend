<?php

namespace App\Services\Meta\Products;

use App\Models\ProductPersona;
use App\Models\ProductProfile;
use App\Models\Setting;
use App\Services\Calendar\Calendar;
use Illuminate\Support\Facades\DB;

/**
 * Leer y guardar la ficha de los productos (`.64`). La pantalla (Configuración › Meta Ads › Ficha del producto) y la
 * tarjeta del asistente guardan con lo mismo (save). Las reglas, en ProductProfileRules.
 */
class ProductProfiles
{
    /**
     * La ficha obligatoria (.238; dueño, 15/12/2026): las fichas que quedaron completas hoy ({date, ids}), para que la tarea «Completa la
     * ficha de …» de «Tu día» se tilde sola el día que completas la última. Solo sirve para ese día.
     */
    public const COMPLETED = 'meta.profiles.completed';

    /**
     * La ficha obligatoria (.238; dueño, 15/12/2026: "Cada producto que se esté anunciando debe tener la ficha… apenas veamos que ese
     * producto se está anunciando, se debe validar si tiene ficha"): los productos que se están anunciando ahora, con una campaña
     * prendida en Meta (la parte de las campañas activas de MetaAnalyzer::products; el gasto de los últimos 7 días no cuenta: una
     * campaña ya apagada no se está anunciando), en cualquier modo.
     *
     * @return array<int, int> producto => campañas prendidas
     */
    public static function advertised(): array
    {
        $out = [];
        foreach (DB::table('meta_campaigns')->whereNotNull('product_id')->where('effective_status', 'ACTIVE')->whereNull('missing_since')
            ->selectRaw('product_id, count(*) as n')->groupBy('product_id')->get() as $r) {
            $out[(int) $r->product_id] = (int) $r->n;
        }

        return $out;
    }

    /** @return list<int> los productos cuya ficha quedó completa ese día (Y-m-d, en la hora del negocio) */
    public static function completedOn(string $date): array
    {
        $d = Setting::get(self::COMPLETED);

        return is_array($d) && ($d['date'] ?? null) === $date ? array_values(array_map('intval', $d['ids'] ?? [])) : [];
    }

    /** @return array{profile: ?array, personas: list<array>} la ficha y sus buyer personas activos, en orden */
    public static function get(int $productId): array
    {
        return self::many([$productId])[$productId];
    }

    /** @return array<int, array{profile: ?array, personas: list<array>}> por producto (todos los pedidos, aunque no tengan ficha) */
    public static function many(array $productIds): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        $profiles = ProductProfile::whereIn('product_id', $productIds)->get()->keyBy('product_id');
        $personas = ProductPersona::whereIn('product_id', $productIds)->whereNull('archived_at')->orderBy('position')->orderBy('id')->get()->groupBy('product_id');
        $out = [];
        foreach ($productIds as $pid) {
            $p = $profiles->get($pid);
            $out[$pid] = [
                'profile' => $p ? $p->only(array_keys(ProductProfileRules::FIELDS)) : null,
                'personas' => ($personas->get($pid) ?? collect())->map(fn (ProductPersona $x) => self::persona($x))->values()->all(),
            ];
        }

        return $out;
    }

    /** @return list<int> los productos con la ficha completa */
    public static function completeIds(array $productIds): array
    {
        return array_keys(array_filter(self::many($productIds), fn ($f) => ProductProfileRules::complete($f['profile'], $f['personas'])));
    }

    /** @return array<int, array> los buyer personas por id (también los archivados: un encargo viejo lo sigue mostrando) */
    public static function personasById(array $ids): array
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));

        return $ids === [] ? [] : ProductPersona::whereIn('id', $ids)->get()->mapWithKeys(fn (ProductPersona $x) => [$x->id => self::persona($x)])->all();
    }

    /**
     * Guarda la ficha completa. $personas es la lista que queda: los que traen id se actualizan, los nuevos se crean y
     * los activos que ya no están se archivan (nunca se borran).
     *
     * @param array $profile ProductProfileRules::normalize
     * @param list<array> $personas ProductProfileRules::normalizePersona
     */
    public static function save(int $productId, array $profile, array $personas, ?int $userId, string $source): void
    {
        // La ficha obligatoria: ¿estaba incompleta antes de guardar? (si queda completa, la tarea de «Tu día» lo sabe)
        $was = self::completeIds([$productId]) !== [];
        DB::transaction(function () use ($productId, $profile, $personas, $userId, $source) {
            ProductProfile::updateOrCreate(['product_id' => $productId],
                array_intersect_key($profile, ProductProfileRules::FIELDS) + ['source' => $source, 'updated_by' => $userId]);
            $active = ProductPersona::where('product_id', $productId)->whereNull('archived_at')->lockForUpdate()->get()->keyBy('id');
            $keep = [];
            foreach (array_values($personas) as $i => $p) {
                $row = isset($p['id']) ? $active->get($p['id']) : null;
                $row ??= new ProductPersona(['product_id' => $productId]);
                $row->fill(array_intersect_key($p, ProductProfileRules::PERSONA_FIELDS) + ['position' => $i + 1])->save();
                $keep[] = $row->id;
            }
            $gone = $active->keys()->diff($keep)->values()->all();
            if ($gone !== []) {
                ProductPersona::whereIn('id', $gone)->update(['archived_at' => now()]);
            }
        });
        if (!$was && self::completeIds([$productId]) !== []) {
            self::markCompleted($productId);
        }
    }

    /**
     * La ficha obligatoria (.238; dueño, 15/12/2026): anota que la ficha quedó completa hoy y pone «Tu día» al día al momento. Si falla,
     * la ficha ya quedó guardada: solo no se tilda la tarea de hoy.
     */
    private static function markCompleted(int $productId): void
    {
        try {
            $today = now(config('app.timezone'))->toDateString();
            Setting::set(self::COMPLETED, ['date' => $today, 'ids' => array_values(array_unique([...self::completedOn($today), $productId]))]);
            // la pantalla de la ficha guarda dentro de su transacción: «Tu día» se vuelve a calcular cuando ya quedó guardada
            DB::afterCommit(fn () => Calendar::forgetToday());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function persona(ProductPersona $x): array
    {
        return ['id' => $x->id] + $x->only(array_keys(ProductProfileRules::PERSONA_FIELDS));
    }
}

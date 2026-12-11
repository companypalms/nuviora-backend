<?php

namespace App\Services\Meta;

use App\Models\MetaCampaign;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * `.220` (dueño, 11/12/2026: "arregla ese error de box beat… y asegúrate que no vuelva a pasar con ningún producto"; la
 * campaña «BOXBEAT | CBOBO | CBO | 26/11/2026…» estaba en Distrito Capital y el análisis la juzgaba con los números de
 * Caracas): una campaña cuyo nombre sigue la regla de nombres ("PRODUCTO | CIUDAD | CBO | fecha") y dice una ciudad distinta
 * de la que tiene se corrige sola a la del nombre, y se le avisa al dueño en la campanita. Solo si el código del nombre es de
 * una ciudad que existe; si no, no se toca (una campaña sin la regla de nombres tampoco).
 */
class CampaignCityCheck
{
    /** @return list<array{campaign: string, from: ?string, to: string}> lo que corrigió */
    public static function run(?int $accountId = null): array
    {
        $cities = DB::table('cities')->get(['id', 'name']);
        $codes = self::codes($cities->all());
        if ($codes === []) {
            return [];
        }
        $names = $cities->pluck('name', 'id');
        $fixed = [];
        MetaCampaign::whereNotNull('city_id')->whereNotNull('name')->whereNull('missing_since')
            ->when($accountId !== null, fn ($q) => $q->where('meta_ad_account_id', $accountId))
            ->get(['id', 'meta_id', 'name', 'city_id'])
            ->each(function (MetaCampaign $c) use ($codes, $names, &$fixed) {
                $to = self::cityFor((string) $c->name, $codes);
                if ($to === null || $to === (int) $c->city_id) {
                    return;
                }
                $from = $names[$c->city_id] ?? null;
                $c->forceFill(['city_id' => $to])->save();
                $fixed[] = ['campaign' => (string) $c->name, 'from' => $from, 'to' => (string) $names[$to]];
            });
        foreach ($fixed as $f) {
            self::tell('Corregí la ciudad de «' . $f['campaign'] . '»: el nombre dice ' . $f['to'] . ($f['from'] ? ' y estaba en ' . $f['from'] : '')
                . '. Desde ahora el análisis la juzga con los números de ' . $f['to'] . '.');
        }

        return $fixed;
    }

    /**
     * El código de cada ciudad, como lo escribe la regla de nombres ("Distrito Capital" → CCS). Si dos ciudades tienen el mismo
     * código (Carabobo y Valencia), vale la primera de la lista de Naming (Carabobo).
     *
     * @param list<object{id: int, name: string}> $cities
     * @return array<string, int> código => ciudad
     */
    public static function codes(array $cities): array
    {
        $order = array_flip(array_keys(Naming::CITIES));
        usort($cities, fn ($a, $b) => ($order[mb_strtolower(trim(Str::ascii((string) $a->name)))] ?? PHP_INT_MAX)
            <=> ($order[mb_strtolower(trim(Str::ascii((string) $b->name)))] ?? PHP_INT_MAX));
        $out = [];
        foreach ($cities as $city) {
            $code = Naming::city((string) $city->name);
            if ($code !== '' && !isset($out[$code])) {
                $out[$code] = (int) $city->id;
            }
        }

        return $out;
    }

    /** La ciudad que dice el nombre ("BOXBEAT | CBOBO | CBO | …" → Carabobo), o null si el nombre no sigue la regla. */
    public static function cityFor(string $name, array $codes): ?int
    {
        $parts = array_map('trim', explode('|', $name));
        if (count($parts) < 3) {
            return null;
        }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($parts[1])));

        return $codes[$code] ?? null;
    }

    private static function tell(string $message): void
    {
        foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->get() as $u) {
            $u->notify(new MetaWorkNotification('meta_city_fixed', $message, '/admin/integraciones'));
        }
    }
}

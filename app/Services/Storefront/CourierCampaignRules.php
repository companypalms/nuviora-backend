<?php

namespace App\Services\Storefront;

use App\Services\Calendar\CalendarSettings;
use Carbon\CarbonImmutable;

/**
 * Nunca «Agotado» (dueño, 22/12/2026: «me debe aparecer una alerta y una tarea en mi calendario en el sistema para apagar la
 * campaña que va al resto de venezuela»), en PHP puro: cuándo empieza y cuándo termina cada caso, y qué dicen la campanita y
 * «Tu día». Lo usan CourierCampaigns (cada 10 minutos, dentro de tienda:vigilar) y ReminderRules::occurrence (fill).
 *
 * Un caso es un producto que no se puede mandar por encomienda y tiene una campaña prendida al Resto de Venezuela. Empieza cuando
 * se ve por primera vez (ahí suena la campanita, una sola vez) y termina cuando la campaña se apaga o vuelve a haber.
 */
final class CourierCampaignRules
{
    /**
     * El mismo producto que vuelve a quedarse sin nada antes de esto no hace sonar otra vez la campanita (horas): una unidad que
     * entra y sale no la hace sonar todo el día. La tarea sí vuelve a salir.
     */
    public const QUIET_HOURS = 12;

    /** Un caso terminado se recuerda estos días (para «Tu día» de hoy y para QUIET_HOURS). */
    public const KEEP_DAYS = 2;

    private const FORMAT = 'Y-m-d H:i:s';

    /**
     * Cómo quedan los casos después de una vuelta, y cuáles hacen sonar la campanita.
     *
     * @param array<int, array{product: string, since: string, notified_at: ?string, ended_at: ?string, why: ?string}> $state los de antes
     * @param array<int, array{product: string}> $short los que hoy no se pueden mandar y tienen su campaña prendida
     * @param array<int, string> $over por qué terminó cada uno de los que ya no están: «campaign» (se apagó) o «stock» (volvió a
     *                                 haber); el que no está aquí terminó por otra cosa (ya no va en el formulario) y se olvida
     * @return array{state: array<int, array>, started: list<int>, ring: list<int>}
     */
    public static function next(array $state, array $short, array $over, CarbonImmutable $now): array
    {
        $at = $now->format(self::FORMAT);
        $out = ['state' => [], 'started' => [], 'ring' => []];
        foreach ($state as $id => $row) {
            if (isset($short[$id])) {
                continue;
            }
            if ($row['ended_at'] === null) {
                if (isset($over[$id])) {
                    $out['state'][$id] = ['ended_at' => $at, 'why' => $over[$id]] + $row;
                }
            } elseif ($row['ended_at'] >= $now->subDays(self::KEEP_DAYS)->format(self::FORMAT)) {
                $out['state'][$id] = $row;
            }
        }
        foreach ($short as $id => $s) {
            $before = $state[$id] ?? null;
            if ($before !== null && $before['ended_at'] === null) {
                $out['state'][$id] = ['product' => $s['product']] + $before;
                continue;
            }
            $out['started'][] = $id;
            $notified = $before['notified_at'] ?? null;
            if ($notified === null || $notified <= $now->subHours(self::QUIET_HOURS)->format(self::FORMAT)) {
                $out['ring'][] = $id;
                $notified = $at;
            }
            $out['state'][$id] = ['product' => $s['product'], 'since' => $at, 'notified_at' => $notified, 'ended_at' => null, 'why' => null];
        }
        ksort($out['state']);

        return $out;
    }

    /**
     * La campanita: un solo aviso por vuelta, con todos los productos nuevos.
     *
     * @param list<string> $products
     */
    public static function bell(array $products): string
    {
        return count($products) === 1
            ? "Apaga la campaña del Resto de Venezuela de {$products[0]}: no hay para mandar por encomienda y sus anuncios siguen gastando."
            : 'Apaga las campañas del Resto de Venezuela de ' . self::join($products) . ': no hay para mandar por encomienda y sus anuncios siguen gastando.';
    }

    /**
     * «Apaga la campaña del Resto de Venezuela de X» en «Tu día». $facts es CourierCampaigns::forCalendar: los casos abiertos y los
     * que terminaron hoy, con las horas en la del negocio ($businessZone); se dicen en la del dueño ($zone).
     *
     * @param ?array{open: list<array{product: string, campaigns: list<string>, since: ?string, read_at: ?string}>, closed: list<array{product: string, why: string, at: string}>} $facts
     */
    public static function fill(array &$out, ?array $facts, string $zone, string $businessZone): void
    {
        $open = $facts['open'] ?? [];
        $closed = $facts['closed'] ?? [];
        if ($open === [] && $closed === []) {
            $out['hidden'] = true;

            return;
        }
        $zoneLabel = CalendarSettings::ZONES[$zone] ?? CalendarSettings::ZONES[CalendarSettings::BUSINESS_ZONE];
        $hour = fn (string $at) => CarbonImmutable::parse($at, $businessZone)->setTimezone($zone)->format('j/n, G:i');
        $done = fn (array $r) => $r['why'] === 'campaign' ? 'La campaña ya está apagada' : 'Ya hay otra vez para mandar por encomienda';
        $lines = [
            ...array_map(fn (array $r) => ['label' => $r['product'], 'value' => 'Prendida',
                'note' => implode(' · ', array_filter([...$r['campaigns'], $r['since'] !== null ? 'desde el ' . $hour($r['since']) : null]))], $open),
            ...array_map(fn (array $r) => ['label' => $r['product'], 'value' => 'Listo', 'note' => $done($r)], $closed),
        ];
        if ($open !== []) {
            $names = array_column($open, 'product');
            $one = count($open) === 1;
            $several = !$one || count($open[0]['campaigns']) > 1;
            $out['title'] = ($several ? 'Apaga las campañas' : 'Apaga la campaña') . ' del Resto de Venezuela de '
                . (count($names) <= 2 ? self::join($names) : count($names) . ' productos') . ': no hay para mandar por encomienda';
            $read = array_filter(array_column($open, 'read_at'));
            $out['details'] = 'Ninguna ciudad que manda encomiendas tiene ' . ($one ? 'este producto' : 'estos productos')
                . ', ni para el pedido más chico: el resto del país no puede pedir y los anuncios siguen gastando. '
                . ($several ? 'Apágalas' : 'Apágala') . ' en Meta (el sistema no apaga nada solo). El sistema lee Meta cada 30 minutos'
                . ($read !== [] ? ' (la última vez, el ' . $hour(min($read)) . ", hora de {$zoneLabel})" : '')
                . ': cuando ' . ($several ? 'las vea apagadas' : 'la vea apagada') . ' o vuelva a haber, esto se tilda solo.';
            $out['actions'] = [['label' => 'Ver mis campañas', 'link' => $out['link']]];
            $out['lines'] = $lines;

            return;
        }
        $one = count($closed) === 1;
        $out['title'] = $one ? "La campaña del Resto de Venezuela de {$closed[0]['product']}: listo" : 'Las campañas del Resto de Venezuela: listo';
        $out['details'] = $one ? $done($closed[0]) . '.' : 'Ya no hay ninguna prendida de un producto que no se puede mandar.';
        $out['auto_done'] = true;
        $out['auto_note'] = $one ? $done($closed[0]) . '.' : 'No queda ninguna por apagar.';
        $out['lines'] = $one ? [] : $lines;
    }

    private static function join(array $parts): string
    {
        $last = array_pop($parts);

        return $parts ? implode(', ', $parts) . ' y ' . $last : (string) $last;
    }
}

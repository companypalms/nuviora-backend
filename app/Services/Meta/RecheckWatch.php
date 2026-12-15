<?php

namespace App\Services\Meta;

use App\Jobs\SyncMetaConnection;
use App\Models\MetaConnection;
use App\Models\MetaSyncLog;
use App\Models\Setting;
use App\Services\Business\Holidays;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

/**
 * `.233` (meta-ads-1; dueño, 14/12/2026: "relectura a las 4:10 (domingos 4:40), espera su turno y avisa en «Tu día» si no
 * corrió"): qué relecturas de Meta tocaban y cuáles no terminaron bien. Lo lee el recordatorio 'meta_recheck' de «Tu día»
 * (Calendar\Readers\ReminderFacts → Calendar\Rules\MetaReminderRules).
 *
 * Todo en hora de Venezuela. Tocaba la de 7 días de hoy (desde las 05:00; antes, la de ayer) y, el lunes, además y todo
 * el día, la de 7 y la de 30 del domingo (los recordatorios de todos los días no salen el domingo: así no se pierde). Solo
 * las conexiones con alguna cuenta activa. Una relectura cuenta si empezó ese día desde las 04:00 (puede haber esperado
 * su turno). Con una 'ok', nada; con una 'running' de menos de 20 minutos, nada (todavía corre); con una 'running' de 20
 * o más, se interrumpió (SyncMetaAds la marca así en la vuelta siguiente); 'partial' y 'error', con su error; sin filas,
 * no corrió.
 *
 * No mira los días antes de meta.recheck_watch_from: la primera vez lo guarda con mañana, para no avisar el día de
 * publicar (esa madrugada todavía corría el código viejo).
 *
 * Revisión del ajuste del dueño (15/12/2026, «Tu día» no sale los feriados): un feriado (Business\Holidays) es como el
 * domingo también aquí. Ese día «Tu día» no sale, así que su relectura de 7 días se mira, todo el día, el siguiente día de
 * trabajo (el sábado 26/12 mira la del 24 y la del 25; el sábado 2/1, la del 31/12 y la del 1/1), como el lunes mira la del
 * domingo. Sin feriados, todo es como antes.
 */
final class RecheckWatch
{
    public const ZONE = 'America/Caracas';

    /** Desde esta hora se mira la relectura de 7 días de hoy (antes, la de ayer). */
    public const DUE_7 = '05:00';

    /** Desde esta hora de ese día cuenta una relectura (la de 7 días empieza a las 04:10; la de 30, los domingos a las 04:40). */
    public const STARTS = '04:00';

    /** Desde qué día (Y-m-d) se vigila. */
    public const SETTING = 'meta.recheck_watch_from';

    /**
     * @return list<array{connection: string, date: string, days: int, state: 'missing'|'error'|'partial', error: ?string}>
     */
    public function missing(CarbonImmutable $now): array
    {
        $now = $now->setTimezone(self::ZONE);
        $from = Setting::get(self::SETTING);
        if (!is_string($from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            Setting::set(self::SETTING, $now->addDay()->toDateString());

            return [];
        }
        $due = array_values(array_filter(self::due($now, Holidays::dates()), fn ($d) => $d['date'] >= $from));
        if ($due === []) {
            return [];
        }

        $dates = array_column($due, 'date');
        $connections = MetaConnection::whereHas('adAccounts', fn ($q) => $q->where('is_active', true))->orderBy('id')->pluck('name', 'id');
        $out = [];
        foreach ($connections as $id => $name) {
            $rows = MetaSyncLog::where('meta_connection_id', $id)->where('kind', 'recheck')
                ->where('started_at', '>=', CarbonImmutable::parse(min($dates), self::ZONE)->startOfDay())
                ->where('started_at', '<', CarbonImmutable::parse(max($dates), self::ZONE)->addDay()->startOfDay())
                ->orderBy('id')->get(['status', 'started_at', 'error', 'details'])
                ->map(fn (MetaSyncLog $r) => [
                    'at' => CarbonImmutable::instance($r->started_at)->setTimezone(self::ZONE)->format('Y-m-d H:i:s'),
                    'days' => (int) ($r->details['options']['days'] ?? 0),
                    'status' => $r->status,
                    'error' => $r->error,
                ])->all();
            foreach ($due as $d) {
                $mine = array_values(array_filter($rows, fn ($r) => $r['days'] === $d['days'] && substr($r['at'], 0, 10) === $d['date']
                    && substr($r['at'], 11, 5) >= self::STARTS));
                $state = self::state($mine, $now);
                if ($state !== null) {
                    $out[] = ['connection' => (string) $name, 'date' => $d['date'], 'days' => $d['days'], 'state' => $state[0], 'error' => $state[1]];
                }
            }
        }

        return $out;
    }

    /**
     * Las relecturas que tocaban a esta hora, sin repetir, por fecha y días. $holidays: los feriados «AAAA-MM-DD».
     *
     * @return list<array{date: string, days: int}>
     */
    public static function due(CarbonImmutable $now, array $holidays = []): array
    {
        $now = $now->setTimezone(self::ZONE);
        $list = [['date' => $now->format('H:i') >= self::DUE_7 ? $now->toDateString() : $now->subDay()->toDateString(), 'days' => 7]];
        // Lo de los días de antes en que no se trabaja (el domingo y, revisión del 15/12/2026, los feriados), todo el día: el
        // lunes mira la de 7 y la de 30 del domingo; el día después de uno o varios feriados, la de 7 de cada uno
        for ($d = $now->subDay(), $i = 0; $i < 7 && !Schedule::isWorkday($d, $holidays); $d = $d->subDay(), $i++) {
            $list[] = ['date' => $d->toDateString(), 'days' => 7];
            if ($d->isSunday()) {
                $list[] = ['date' => $d->toDateString(), 'days' => 30];
            }
        }
        $unique = [];
        foreach ($list as $d) {
            $unique[$d['date'] . ':' . $d['days']] = $d;
        }
        $unique = array_values($unique);
        usort($unique, fn ($a, $b) => [$a['date'], $a['days']] <=> [$b['date'], $b['days']]);

        return $unique;
    }

    /**
     * Cómo terminó la relectura de un día, a partir de sus filas (en orden): null si salió bien o todavía corre; si no,
     * [estado, error].
     *
     * @param list<array{at: string, status: string, error: ?string}> $rows "at" en hora de Venezuela
     * @return array{0: 'missing'|'error'|'partial', 1: ?string}|null
     */
    public static function state(array $rows, CarbonImmutable $now): ?array
    {
        if ($rows === []) {
            return ['missing', null];
        }
        $running = $now->setTimezone(self::ZONE)->subMinutes(SyncMetaConnection::RUNNING_MINUTES)->format('Y-m-d H:i:s');
        foreach ($rows as $r) {
            if ($r['status'] === 'ok' || ($r['status'] === 'running' && $r['at'] > $running)) {
                return null;
            }
        }
        $last = $rows[count($rows) - 1];

        return match ($last['status']) {
            'running' => ['error', 'Se interrumpió.'],
            'partial' => ['partial', $last['error'] ?: null],
            default => ['error', $last['error'] ?: null],
        };
    }
}

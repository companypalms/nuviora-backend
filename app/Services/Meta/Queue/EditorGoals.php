<?php

namespace App\Services\Meta\Queue;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué suma para la meta de batches por día (dueño, 22/12/2026, paso 15 de PLAN-CALIDAD-DE-CREATIVOS): cada batch, una vez, cuando se lo
 * aprueban, en el día en que entregó esa versión y a nombre de quien la entregó. Lo que espera revisión va aparte. Lo que el líder hace él
 * mismo suma al entregarlo; si el dueño se lo devuelve, deja de sumar hasta que se corrija. Un batch ya hecho que se cargó a la banca no suma.
 *
 * Lo que se entregó por primera vez antes de `goal_approved_since` ya sumó ese día, como antes: no se recalcula ni suma otra vez.
 */
final class EditorGoals
{
    public const SINCE = 'meta.goal_approved_since';

    /** Desde cuándo cuenta lo aprobado (vacío: todavía no, cuenta la primera entrega). */
    public static function since(): ?string
    {
        $at = Setting::get(self::SINCE);

        return $at ? CarbonImmutable::parse((string) $at)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s') : null;
    }

    /**
     * Lo aprobado y lo que espera revisión, de cada uno y por día.
     *
     * @return array{done: array<int, array<string, int>>, waiting: array<int, array<string, int>>}
     */
    public static function counts(array $ids, string $from, string $to): array
    {
        $out = ['done' => [], 'waiting' => []];
        $since = self::since();
        $table = fn () => DB::table('creative_batch_deliveries');
        $range = ["{$from} 00:00:00", "{$to} 23:59:59"];
        $add = function (string $list, ?object $d) use (&$out, $ids, $range) {
            $at = $d ? (string) $d->created_at : '';
            if ($d && in_array((int) $d->editor_id, $ids, true) && $at >= $range[0] && $at <= $range[1]) {
                $day = substr($at, 0, 10);
                $out[$list][(int) $d->editor_id][$day] = ($out[$list][(int) $d->editor_id][$day] ?? 0) + 1;
            }
        };
        if ($ids === []) {
            return $out;
        }
        if ($since === null) {
            $table()->where('version', 1)->whereIn('editor_id', $ids)->whereBetween('created_at', $range)->get(['editor_id', 'created_at'])->each(fn ($d) => $add('done', $d));

            return $out;
        }
        $batches = $table()->whereIn('editor_id', $ids)->whereBetween('created_at', $range)->distinct()->pluck('creative_batch_id')->all();
        foreach (array_chunk($batches, 500) as $chunk) {
            $about = DB::table('creative_batches')->whereIn('id', $chunk)->get(['id', 'source', 'sent_back_at'])->keyBy('id');
            $rows = $table()->whereIn('creative_batch_id', $chunk)->orderBy('version')->get(['creative_batch_id', 'editor_id', 'version', 'review', 'reviewed_by', 'created_at'])->groupBy('creative_batch_id');
            foreach ($rows as $batchId => $list) {
                $b = $about->get($batchId);
                if ((string) $list->first()->created_at < $since) {
                    $add('done', (int) $list->first()->version === 1 ? $list->first() : null);
                } elseif (($b->source ?? null) !== 'imported') {
                    $counted = self::counted($list, $b->sent_back_at ?? null);
                    $add('done', $counted);
                    $add('waiting', $counted === null && $list->last()->review === 'pending' ? $list->last() : null);
                }
            }
        }

        return $out;
    }

    /** La entrega que suma: la primera aprobada; si el líder se la aprobó a sí mismo y el dueño la devolvió, la que vino después. */
    private static function counted(Collection $deliveries, ?string $sentBackAt): ?object
    {
        $approved = $deliveries->where('review', 'approved');
        $first = $approved->first();
        $own = $first && $first->reviewed_by !== null && (int) $first->reviewed_by === (int) $first->editor_id;

        return $own && $sentBackAt !== null && (string) $first->created_at <= $sentBackAt ? $approved->first(fn ($d) => (string) $d->created_at > $sentBackAt) : $first;
    }

    /**
     * Los días que todavía no se juzgan: falta para la meta y hay algo esperando revisión. Se tratan como un día de permiso.
     *
     * @param array<string, int> $done
     * @param array<string, int> $waiting
     * @return list<string>
     */
    public static function undecided(array $done, array $waiting, int $goal): array
    {
        return array_values(array_filter(array_keys($waiting), fn (string $day) => $waiting[$day] > 0 && (int) ($done[$day] ?? 0) < $goal));
    }
}

<?php

namespace App\Services\Meta\Landings;

use App\Models\CalendarMark;
use App\Models\Landing;
use App\Models\LandingTask;
use App\Models\MetaAdLandingChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Volver a la landing anterior (tienda-12; dueño, 14/12/2026: un test de landing perdido crea la tarea). Los tests que dieron
 * «Perdió» desde esta versión (LandingTestTracker les pone result.revert) salen en «Tu día» hasta que el dueño confirma que
 * volvió: la confirmación es su marca «Hecho» de la tarea («Ya la cambié»), sin columna nueva, como la comisión del líder.
 *
 * - Una marca «Hecho» confirma lo que ya había perdido cuando se marcó (updated_at ≥ tested_at). Un test que pierde después
 *   de la marca de hoy sale mañana: hoy la marca gana (Calendar::withStatus) y borrarla dejaría sin confirmar los de antes.
 * - «Deshacer» borra la marca (vuelve a pendiente); «Descartar hoy» no confirma.
 * - Deja de salir si después del test se publicó otro encargo en esa misma landing (la nueva o la anterior): ya hay un cambio
 *   más nuevo, y volver a la de antes podría borrarlo.
 * El sistema no cambia nada en Shopify ni en Meta: solo dice cómo volver.
 */
class LandingReverts
{
    public const ITEM = 'rule:landing_revert';

    /**
     * @return array{pending: list<array>, confirmed_today: list<array>} cada test: id, code, product, numbers, how,
     *         tested_at ("Y-m-d H:i:s", hora del negocio) y after_mark (perdió después de la marca de hoy)
     */
    public function forCalendar(CarbonImmutable $now): array
    {
        $tz = config('app.timezone');
        $today = $now->setTimezone($tz)->toDateString();
        $out = ['pending' => [], 'confirmed_today' => []];
        $tasks = $this->lost();
        if ($tasks->isEmpty()) {
            return $out;
        }
        $marks = CalendarMark::where('item_key', self::ITEM)->where('status', 'done')
            ->whereDate('occurs_on', '>=', $tasks->min(fn (LandingTask $t) => $this->day($t)))->get(['occurs_on', 'updated_at']);
        foreach ($tasks as $task) {
            $day = $this->day($task);
            // el primer día en que una marca «Hecho» lo confirmó
            $first = $marks->filter(fn (CalendarMark $m) => $m->occurs_on->toDateString() >= $day && $m->updated_at->gte($task->tested_at))
                ->map(fn (CalendarMark $m) => $m->occurs_on->toDateString())->min();
            if ($first !== null && $first < $today) {
                continue; // confirmado antes de hoy
            }
            $row = [
                'id' => $task->id,
                'code' => $task->code() ?? 'L' . $task->id,
                'product' => (string) (($task->product?->showable_name ?: $task->product?->title) ?: 'el producto'),
                'numbers' => self::numbers((string) ($task->result['text'] ?? '')),
                'how' => $this->how($task),
                'tested_at' => $task->tested_at->copy()->setTimezone($tz)->format('Y-m-d H:i:s'),
                'after_mark' => $first === null && $marks->contains(fn (CalendarMark $m) => $m->occurs_on->toDateString() === $today && $m->updated_at->lt($task->tested_at)),
            ];
            $out[$first === null ? 'pending' : 'confirmed_today'][] = $row;
        }

        return $out;
    }

    /**
     * Cómo volver: la misma dirección se vuelve a poner en Shopify; una dirección nueva se cambia en Meta, en el destino de sus
     * anuncios, a la anterior (la del encargo o, en uno de landing nueva, la que tenían sus anuncios el día antes de publicar).
     */
    public function how(LandingTask $task): string
    {
        $test = $task->testLanding;
        if ($task->landing_id !== null && (int) $task->landing_id === (int) $task->test_landing_id) {
            return 'Se cambió en la misma dirección: en Shopify, vuelve a poner la versión de antes de ' . ($test?->label() ?? 'esa landing') . '.';
        }
        $previous = $task->landing ?? $this->previous($task);
        if ($previous !== null && $test !== null) {
            return "Sus anuncios llevan a la nueva ({$test->url}): en Meta, cámbiales el destino a la anterior ({$previous->url}).";
        }

        return 'Vuelve a poner la landing de antes.';
    }

    /** «Compra 2,1 % antes → 1,5 % después (−28,6 %); visita 70 % → 71 %.» (el texto del test sin «Perdió:» ni «Volver a la anterior.»). */
    public static function numbers(string $text): string
    {
        $text = preg_replace('/^Perdió:\s*/u', '', trim($text));

        return trim((string) preg_replace('/\s*Volver a la anterior\.$/u', '', (string) $text));
    }

    /** Los tests perdidos desde esta versión (con result.revert), sin los que ya reemplazó otro encargo publicado después. */
    private function lost(): Collection
    {
        return LandingTask::with(['product:id,title,showable_name', 'landing', 'testLanding'])
            ->where('status', 'tested')->whereNotNull('tested_at')->whereNotNull('test_landing_id')
            ->orderBy('tested_at')->orderBy('id')->get()
            ->filter(fn (LandingTask $t) => ($t->result['state'] ?? null) === 'lost' && ($t->result['revert'] ?? false) === true)
            ->reject(fn (LandingTask $t) => $this->superseded($t))
            ->values();
    }

    /** Otro encargo publicado después del test en la nueva o en la anterior. */
    private function superseded(LandingTask $task): bool
    {
        $ids = array_values(array_filter([$task->landing_id, $task->test_landing_id]));

        return LandingTask::whereKeyNot($task->id)->where('published_at', '>', $task->tested_at)
            ->where(fn ($q) => $q->whereIn('landing_id', $ids)->orWhereIn('test_landing_id', $ids))->exists();
    }

    /**
     * Un encargo de landing nueva no dice cuál era la anterior: es la que más tenían, el día antes de publicar, los anuncios del
     * producto que hoy llevan a la nueva.
     */
    private function previous(LandingTask $task): ?Landing
    {
        if ($task->published_at === null) {
            return null;
        }
        $adIds = DB::table('meta_ads as a')->join('meta_campaigns as c', 'c.meta_id', '=', 'a.campaign_meta_id')
            ->where('c.product_id', $task->product_id)->pluck('a.id');
        $changes = MetaAdLandingChange::whereIn('meta_ad_id', $adIds)->orderBy('changed_at')->orderBy('id')->get(['meta_ad_id', 'landing_id', 'changed_at'])
            ->groupBy('meta_ad_id')->map(fn ($rows) => $rows->map(fn ($r) => [(int) $r->landing_id, $r->changed_at->format('Y-m-d H:i:s')])->values()->all());
        $dayBefore = $task->published_at->copy()->setTimezone(config('app.timezone'))->subDay()->toDateString();
        $counts = [];
        foreach ($changes as $list) {
            if ((int) end($list)[0] !== (int) $task->test_landing_id) {
                continue;
            }
            $at = LandingRules::at($list, $dayBefore);
            if ($at !== null && $at !== (int) $task->test_landing_id) {
                $counts[$at] = ($counts[$at] ?? 0) + 1;
            }
        }
        if ($counts === []) {
            return null;
        }
        arsort($counts);

        return Landing::find(array_key_first($counts));
    }

    private function day(LandingTask $task): string
    {
        return $task->tested_at->copy()->setTimezone(config('app.timezone'))->toDateString();
    }
}

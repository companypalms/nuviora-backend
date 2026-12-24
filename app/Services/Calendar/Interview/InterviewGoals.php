<?php

namespace App\Services\Calendar\Interview;

use App\Services\Calendar\CalendarSettings;
use App\Services\Metrics\OwnerPanel;
use Carbon\CarbonImmutable;

/** Las metas de la entrevista: las suyas en palabras y las del mes, del Panel del dueño, que solo dicen si van a ritmo (sin montos). */
class InterviewGoals
{
    private const PACE = ['met' => 'ya cumplida', 'on_track' => 'va a ritmo', 'behind' => 'va atrasada', 'below' => 'va atrasada'];

    private const NAMES = ['Ganancia neta del mes' => 'Ganancia del mes', 'Efectividad general mínima' => 'Efectividad de las entregas'];

    public function __construct(private CalendarSettings $settings, private OwnerPanel $panel)
    {
    }

    /** @return array{own: list<string>, month: list<array{name: string, pace: ?string}>, due: bool} due: toca preguntárselas */
    public function show(CarbonImmutable $now): array
    {
        $saved = $this->settings->goals();

        return ['own' => $saved['list'], 'month' => $this->month(), 'due' => $saved['month'] !== $now->format('Y-m')];
    }

    /** @return list<array{name: string, pace: ?string}> */
    protected function month(): array
    {
        // Si el Panel falla o no tiene metas, la entrevista sigue con las suyas
        $cards = rescue(fn () => $this->panel->goalsSummary()['cards'], []);

        return array_values(array_map(function (array $c) {
            $label = (string) ($c['goal']['label'] ?? $c['label']);

            return ['name' => self::NAMES[$label] ?? $label, 'pace' => self::PACE[$c['goal']['status'] ?? ''] ?? null];
        }, $cards));
    }
}

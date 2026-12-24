<?php

namespace App\Services\Assistant\Tools;

use App\Services\Assistant\Present;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\Rules\DayGroups;
use App\Services\Calendar\Rules\DayHours;
use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

/** El calendario del dueño (Etapa 3): lo de hoy con lo atrasado, o lo de unas fechas. Cada cosa en una frase. */
class CalendarTool implements Tool
{
    private const MAX_DAYS = 31;

    private const STATUS = ['pending' => 'pendiente', 'done' => 'hecho', 'dismissed' => 'descartado', 'overdue' => 'atrasado'];

    public function __construct(private Calendar $calendar)
    {
    }

    public function name(): string
    {
        return 'calendario';
    }

    public function description(): string
    {
        return 'El calendario del dueño: sus pagos (vendedoras, agencias, gastos fijos), su rutina diaria, el trabajo de Meta Ads y de los editores (encargos por aprobar, entregas por revisar, lo atrasado, la banca, el trabajo de cada editor y lo que aprendimos), las revisiones de números y sus notas, con lo hecho, lo pendiente y lo atrasado, y la hora que el dueño le puso a cada una (en su hora). "hoy" trae lo de hoy y lo atrasado; "fechas" trae los días de desde a hasta (máximo 31). Solo lee: para anotar o tildar, usa proponer_nota_calendario y proponer_marca_calendario (con la clave y la fecha que trae cada cosa).';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'cuando' => ['type' => 'string', 'enum' => ['hoy', 'fechas'], 'description' => 'hoy, o unas fechas (desde y hasta).'],
                'desde' => ['type' => ['string', 'null'], 'description' => 'AAAA-MM-DD, solo con "fechas".'],
                'hasta' => ['type' => ['string', 'null'], 'description' => 'AAAA-MM-DD, solo con "fechas".'],
            ],
            'required' => ['cuando', 'desde', 'hasta'],
            'additionalProperties' => false,
        ];
    }

    public function working(array $args): string
    {
        return 'Revisando tu calendario…';
    }

    public function run(array $args): ToolResult
    {
        $now = CarbonImmutable::now();
        $link = [['type' => 'link', 'label' => 'Abrir el calendario', 'to' => '/calendario']];
        if (($args['cuando'] ?? 'hoy') !== 'fechas') {
            $d = $this->calendar->today($now);
            // 24/12/2026: la de ahora es la misma de la pantalla (el reloj, el bloque de esta hora o la primera del plan)
            $keyOf = fn (array $i) => $i['item_key'] . '|' . $i['due_date'];
            $firstItem = collect(array_merge($d['overdue'], $d['items']))->first(fn ($i) => $keyOf($i) === $d['focus']);
            $first = collect($d['plan'])->flatMap(fn ($s) => $s['items'])->first(fn ($i) => $keyOf($i) === $d['focus']);

            return new ToolResult([
                'hoy' => $d['label'],
                'resumen' => $d['text'] . (($d['minutes_left'] ?? 0) > 0 ? ' Tiempo de trabajo que falta: ' . DayPlan::minutesLabel((int) $d['minutes_left']) . '.' : ''),
                // .107: lo primero según el orden de "Tu día" (urgente → alta → normal → baja, la más corta primero)
                'lo_primero' => $firstItem ? $firstItem['title'] . ($first ? ' — ' . $first['reason'] : '') : null,
                'lo_de_hoy' => array_map([self::class, 'item'], $d['items']),
                'atrasado' => array_map([self::class, 'item'], $d['overdue']),
                'hora_del_dueno' => $d['zone']['label'],
                'programado_de_la_ia' => array_map(fn ($a) => DayHours::label($a['start']) . ' ' . $a['title'] . ($a['asks'] ? ' (espera su sí)' : ''), $d['agent']),
            ], $link);
        }

        [$from, $to] = [self::date($args['desde'] ?? null), self::date($args['hasta'] ?? null)];
        if ($to->lt($from)) {
            throw new ToolProblem('La fecha "hasta" no puede ser antes de "desde".');
        }
        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            throw new ToolProblem('Puedo revisar como mucho ' . self::MAX_DAYS . ' días de una vez.');
        }
        $days = [];
        foreach ($this->calendar->range($from, $to, $now)['days'] as $date => $items) {
            if ($items !== []) {
                $days[] = ['dia' => Schedule::dayName($date), 'cosas' => array_map([self::class, 'item'], $items)];
            }
        }

        return new ToolResult(['dias' => $days ?: 'No hay nada en esas fechas.'], $link);
    }

    /**
     * Una cosa del calendario en una frase, con su estado, su clave y el día que le toca (para tildarla con
     * proponer_marca_calendario). Lo que anotó una persona va sin teléfonos.
     */
    private static function item(array $i): string
    {
        $text = ($i['source'] ?? null) === 'system' ? $i['text'] : Present::mask((string) $i['text']);

        $plan = isset($i['priority']) ? ' · prioridad ' . $i['priority'] . ' · ' . DayPlan::minutesLabel((int) $i['minutes']) : '';

        // 24/12/2026: a qué hora la tiene en su día, y con cuál quedó libre si eran «una u otra»
        $hours = ($i['start'] ?? null) !== null ? ' · de ' . DayHours::label($i['start']) . ' a ' . DayHours::label($i['start'] + (int) $i['minutes']) : '';
        $hours .= isset($i['freed_by']) ? " · era una u otra con «{$i['freed_by']}», que ya está hecha" : '';

        // 24/12/2026: lo que va adentro («Decisiones de hoy») se dice una por una, con su clave: se marca cada una, no la línea
        $inside = array_map([self::class, 'item'], $i['children'] ?? []);
        $key = $i['item_key'] === DayGroups::DECISIONS ? '' : " · clave {$i['item_key']} · {$i['due_date']}";

        return $text . ' [' . (self::STATUS[$i['status']] ?? $i['status']) . $hours . $plan . $key . ']' . ($inside ? ' Adentro: ' . implode(' / ', $inside) : '');
    }

    private static function date(?string $value): CarbonImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new ToolProblem('Las fechas tienen que ser AAAA-MM-DD.');
        }

        return CarbonImmutable::parse($value);
    }
}

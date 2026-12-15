<?php

namespace App\Services\Meta\Queue;

use App\Models\CreativeBatch;
use App\Models\MetaBatchAsk;
use App\Services\Meta\Analysis\UrgentList;
use App\Services\Meta\Decisions\DecisionSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `.233` (meta-ads-3; dueño, 14/12/2026: "pedir el batch urgente también en testeo/sin stock/sin ficha; si no se puede, la
 * misión dice por qué y no cuenta los 3 días; los días desde que el pedido existe en la cola del líder"): el pedido urgente de
 * la escalera de Meta (secciones/meta-ads › regla 24), anotado de verdad en `meta_batch_asks`, una fila abierta por campaña.
 * - Lo anota QueueProposer al final de cada corrida (record): 'asked' cuando el batch que cubre el pedido de hoy está en la
 *   cola del líder (aprobado, en producción, en revisión o en la banca), con el día desde el que cuenta la espera; 'blocked'
 *   cuando de verdad no se pudo pedir, con el motivo en palabras del dueño.
 * - Un día suelto sin la marca de espera (una «Pausa» que todavía no aplicaste, una bajada frenada por las 24 horas, un día
 *   «se está recuperando») no cierra ni cambia la fila: la cuenta sigue desde el mismo día. Se cierra solo cuando su batch
 *   entra a la campaña, la campaña se pausa de verdad o vuelve a vender debajo del BE.
 * - Lo leen la escalera (OpsFacts → MetaDecisions::ladder), el testeo (reserved: ese batch no entra a la ronda) y «Tu día en
 *   Meta Ads» (live: el aviso del análisis de hoy se pone al día con el pedido real).
 * Sin la tabla (las pruebas que no la crean), nada: todo sigue como si no hubiera pedidos anotados.
 */
final class BatchAsks
{
    public const TABLE = 'meta_batch_asks';

    /** Revisión de la .233: la marca en el contenedor de que la tabla existe (ready). */
    private const READY = 'meta.batch_asks.ready';

    /** Por qué no se pudo pedir, como lo lee el dueño («No se pudo pedir el batch urgente al líder: …»). */
    public const MALO = 'el producto está Malo por su efectividad y no recibe encargos nuevos mientras decides en su misión';

    /**
     * Revisión de la .233: el motivo del batch urgente descartado, con el día del descarte (antes decía «hoy… mañana», y el día
     * siguiente quedaba mal). Al día siguiente del descarte se vuelve a pedir (DemandRules no lo pide el mismo día).
     */
    public static function discarded(string $date): string
    {
        return 'lo descartaste el ' . date('d/m', strtotime($date)) . ' en «Cola y banca»; al día siguiente se vuelve a pedir';
    }

    public const ANGLE = 'tienes que elegir el ángulo nuevo del producto (te sale en «Tu día»)';

    /**
     * La ficha obligatoria (.238; dueño, 15/12/2026: "eso de no tiene ficha no me parece que deba tomarse en cuenta porque la ficha debe
     * ser una tarea que coloque yo"): la misión remite a la tarea de «Tu día» y este motivo no cuenta para el tope de «Reglas»
     * (isProfile). Antes decía «complétala en «Ficha del producto»».
     */
    public const PROFILE = 'falta la ficha del producto y no hay un creativo libre para variar: complétala con la tarea «Completa la ficha de …» de «Tu día»';

    /** Cómo empieza PROFILE (también el texto de antes, que puede quedar en una fila de la `.233`). */
    private const PROFILE_START = 'falta la ficha del producto';

    public const CITY = 'no hay una ciudad prendida donde probarlo';

    /**
     * La ficha obligatoria (.238; dueño, 15/12/2026): ¿el pedido no se pudo pedir solo porque falta la ficha? Ese motivo no cuenta para el
     * tope de «Reglas» (`batch_blocked_max_days`): ni sus días (record, MetaDecisions::ladder) ni la pausa (CampaignRules). Los
     * demás (producto Malo, sin ángulo, sin ciudad, descartado) sí. PHP puro.
     */
    public static function isProfile(?string $reason): bool
    {
        return $reason !== null && str_starts_with($reason, self::PROFILE_START);
    }

    /**
     * Las campañas activas que hoy esperan su batch urgente (la marca `ladder.await` de CampaignRules), por producto. PHP puro.
     *
     * @param array<int, array> $decisions MetaDecisions::compute
     * @return array<int, list<array{campaign_meta_id: string, city: ?string}>>
     */
    public static function awaiting(array $decisions): array
    {
        $out = [];
        foreach ($decisions as $pid => $d) {
            foreach ($d['campaigns'] ?? [] as $id => $c) {
                if (($c['active'] ?? false) && !empty($c['action']['ladder']['await'])) {
                    $out[(int) $pid][] = ['campaign_meta_id' => (string) $id, 'city' => $c['city'] ?? null];
                }
            }
        }

        return $out;
    }

    /**
     * Revisión de la .233: el producto sin las campañas cuyo batch urgente no se pudo pedir (la marca `ladder.blocked`, también
     * la «Pausa» del tope). Para «Hoy necesitan un batch» de la cola de productos por montar (creativos › regla 6): nadie puede
     * hacer ese batch, así que no frena la salida del siguiente producto. PHP puro.
     */
    public static function unblocked(array $d): array
    {
        $d['campaigns'] = array_filter($d['campaigns'] ?? [], fn ($c) => ($c['action']['ladder']['blocked'] ?? null) === null);

        return $d;
    }

    /**
     * Las filas abiertas de esas campañas (si hubiera dos, la más nueva).
     *
     * @param list<string> $campaignIds
     * @return array<string, array{status: string, creative_batch_id: ?int, asked_on: ?string, blocked_reason: ?string, blocked_on: ?string, blocked_since: ?string}>
     */
    public static function open(array $campaignIds): array
    {
        $campaignIds = array_values(array_unique(array_map('strval', $campaignIds)));
        if ($campaignIds === [] || !self::ready()) {
            return [];
        }
        $rows = MetaBatchAsk::whereIn('campaign_meta_id', $campaignIds)->whereNull('closed_on')->orderBy('id')->get();
        // Revisión de la .233: un pedido cuyo batch descartaste en «Cola y banca» ya no está en la cola del líder: se lee como
        // bloqueado («lo descartaste el dd/mm…»), así la escalera no pausa por un batch que nunca llegó, conserva la marca de
        // espera y la corrida siguiente lo vuelve a pedir
        $gone = CreativeBatch::whereIn('id', $rows->where('status', 'asked')->pluck('creative_batch_id')->filter()->values()->all() ?: [0])->where('status', 'discarded')
            ->get(['id', 'status_at', 'updated_at'])->keyBy('id');
        $tz = config('app.timezone');
        $out = [];
        foreach ($rows as $r) {
            $row = ['status' => (string) $r->status, 'creative_batch_id' => $r->creative_batch_id !== null ? (int) $r->creative_batch_id : null,
                'asked_on' => $r->asked_on?->toDateString(), 'blocked_reason' => $r->blocked_reason, 'blocked_on' => $r->blocked_on?->toDateString(),
                'blocked_since' => $r->blocked_since?->toDateString()];
            if ($r->status === 'asked' && ($b = $gone[(int) $r->creative_batch_id] ?? null) !== null) {
                $on = ($b->status_at ?? $b->updated_at)?->copy()->setTimezone($tz)->toDateString() ?? now($tz)->toDateString();
                $row = ['status' => 'blocked', 'asked_on' => null, 'blocked_reason' => self::discarded($on), 'blocked_on' => $on, 'blocked_since' => null] + $row;
            }
            $out[(string) $r->campaign_meta_id] = $row;
        }

        return $out;
    }

    /**
     * La ficha obligatoria (.238; dueño, 15/12/2026): las ciudades cuyo batch urgente sigue sin poder pedirse porque falta la ficha, por
     * producto (la tarea «Completa la ficha de …» de «Tu día» las nombra; una ciudad sin nombre queda en null).
     *
     * @return array<int, list<?string>>
     */
    public static function profileBlocked(): array
    {
        if (!self::ready()) {
            return [];
        }
        $out = [];
        foreach (MetaBatchAsk::whereNull('closed_on')->where('status', 'blocked')->orderBy('id')->get(['product_id', 'city', 'blocked_reason']) as $r) {
            if (self::isProfile($r->blocked_reason) && !in_array($r->city, $out[(int) $r->product_id] ?? [], true)) {
                $out[(int) $r->product_id][] = $r->city;
            }
        }

        return $out;
    }

    /** Los batches que cubren un pedido abierto: no entran a la ronda de testeo (TestingPhase::adopt). @return list<int> */
    public static function reserved(): array
    {
        if (!self::ready()) {
            return [];
        }

        return MetaBatchAsk::whereNull('closed_on')->where('status', 'asked')->whereNotNull('creative_batch_id')->pluck('creative_batch_id')
            ->map(fn ($v) => (int) $v)->unique()->values()->all();
    }

    /** Para la llave del caché de MetaDecisions: cuándo cambió el último pedido. */
    public static function stamp(): ?string
    {
        return self::ready() ? DB::table(self::TABLE)->max('updated_at') : null;
    }

    /**
     * Lo que pasó hoy con el pedido urgente de cada campaña que espera su batch, al final de QueueProposer::run.
     *
     * @param array<int, array> $decisions MetaDecisions (con `ladder_facts` en cada campaña)
     * @param array<int, array> $demand DemandPlanner::plan
     * @param array<int, array<int, string>> $sentUsed lo que usó AnalysisSender (producto => batch => fecha)
     * @param array<int, list<array{id: int, due: string}>> $created lo que se creó en esta corrida, por producto
     * @param list<array{product_id: int, due: string, code?: string}> $unfilled lo que no se pudo pedir
     */
    public static function record(array $decisions, array $demand, array $sentUsed, array $created, array $unfilled, string $today): void
    {
        if (!self::ready()) {
            return;
        }
        $awaiting = self::awaiting($decisions);
        $active = [];
        $facts = [];
        foreach ($decisions as $d) {
            foreach ($d['campaigns'] ?? [] as $id => $c) {
                if ($c['active'] ?? false) {
                    $active[(string) $id] = true;
                    $facts[(string) $id] = $c['ladder_facts'] ?? null;
                }
            }
        }
        $cover = [];
        foreach (array_keys($awaiting) as $pid) {
            $cover[$pid] = self::cover($demand[$pid] ?? null, $sentUsed[$pid] ?? [], $created[$pid] ?? [], $today);
        }
        $missing = [];
        foreach ($unfilled as $u) {
            if ((string) ($u['due'] ?? '') <= $today) {
                $missing[(int) $u['product_id']] ??= self::reason((string) ($u['code'] ?? ''));
            }
        }

        DB::transaction(function () use ($awaiting, $active, $facts, $cover, $missing, $demand, $today) {
            $rows = MetaBatchAsk::whereNull('closed_on')->orderBy('id')->lockForUpdate()->get();
            $statuses = CreativeBatch::whereIn('id', array_values(array_unique(array_filter([...array_values($cover), ...$rows->pluck('creative_batch_id')->all()]))) ?: [0])
                ->pluck('status', 'id')->all();
            $open = [];
            // Se cierra solo si la campaña ya no está prendida, la racha terminó (o es otra) o le entró un batch. Si hubiera dos
            // abiertas (dos corridas juntas), queda la más nueva
            foreach ($rows as $row) {
                $cid = (string) $row->campaign_meta_id;
                $lf = $facts[$cid] ?? null;
                $since = $row->status === 'asked' ? $row->asked_on?->toDateString() : $row->blocked_on?->toDateString();
                if (!isset($active[$cid]) || $lf === null || ($lf['batch'] ?? null) !== null || ($since !== null && (string) $lf['since'] > $since)) {
                    $row->forceFill(['closed_on' => $today])->save();
                    continue;
                }
                if (isset($open[$cid])) {
                    $open[$cid]->forceFill(['closed_on' => $today])->save();
                }
                $open[$cid] = $row;
            }
            foreach ($awaiting as $pid => $list) {
                $batchId = $cover[$pid];
                $status = $batchId !== null ? ($statuses[$batchId] ?? null) : null;
                [$state, $reason] = match (true) {
                    in_array($status, DemandRules::OPEN, true) => ['asked', null],
                    // lo descartaste hoy (DemandRules lo cuenta como cubierto: no se vuelve a pedir el mismo día)
                    $status === 'discarded' => ['blocked', self::discarded($today)],
                    isset($missing[$pid]) => ['blocked', $missing[$pid]],
                    // DemandPlanner no lo tomó: el producto está Malo (con la ciudad que entrega bien, que sigue la escalera)
                    !isset($demand[$pid]) => ['blocked', self::MALO],
                    // Sin saber qué pasó (las propuestas fallaron a la mitad): no se anota nada y mañana se vuelve a intentar
                    default => [null, null],
                };
                if ($state === null) {
                    continue;
                }
                foreach ($list as $c) {
                    $cid = $c['campaign_meta_id'];
                    $row = $open[$cid] ?? null;
                    if ($state === 'asked') {
                        $askedOn = $today;
                        $kept = $row && $row->status === 'asked' && $row->asked_on !== null
                            && in_array($statuses[(int) $row->creative_batch_id] ?? null, DemandRules::OPEN, true);
                        if ($kept) {
                            $askedOn = $row->asked_on->toDateString();
                        } elseif ($row === null) {
                            // La misma racha y el mismo batch que antes (la fila se cerró de más): se reabre con su día
                            $last = MetaBatchAsk::where('campaign_meta_id', $cid)->whereNotNull('closed_on')->orderByDesc('id')->first();
                            if ($last && $last->status === 'asked' && (int) $last->creative_batch_id === $batchId && $last->asked_on !== null
                                && $last->asked_on->toDateString() >= (string) ($facts[$cid]['since'] ?? '9999-12-31')) {
                                $row = $last;
                                $askedOn = $last->asked_on->toDateString();
                            }
                        }
                        $values = ['status' => 'asked', 'creative_batch_id' => $batchId, 'asked_on' => $askedOn, 'blocked_since' => null];
                    } else {
                        // .233, el tope de «Reglas»: desde cuándo sigue bloqueado sin interrupción. La ficha obligatoria (.238; dueño, 15/12/2026):
                        // la ficha que falta no cuenta (sin día de inicio), y lo bloqueado por la ficha tampoco se arrastra a otro motivo
                        $kept = $row && $row->status === 'blocked' && $row->blocked_since !== null && !self::isProfile($row->blocked_reason);
                        $since = self::isProfile($reason) ? null : ($kept ? $row->blocked_since->toDateString() : $today);
                        $values = ['status' => 'blocked', 'creative_batch_id' => $status === 'discarded' ? $batchId : null, 'asked_on' => null,
                            'blocked_reason' => mb_substr((string) $reason, 0, 255), 'blocked_on' => $today, 'blocked_since' => $since];
                    }
                    $values += ['product_id' => (int) $pid, 'city' => $c['city'], 'closed_on' => null];
                    if ($row) {
                        $row->forceFill($values)->save();
                    } else {
                        $open[$cid] = MetaBatchAsk::create(['campaign_meta_id' => $cid] + $values);
                    }
                }
            }
        });
    }

    /**
     * «Tu día en Meta Ads»: el aviso de hoy que dice «Hoy se le pide un batch urgente al líder» se pone al día con el pedido
     * real, al abrirlo (las misiones con `ask`). Un análisis de otro día queda como estaba. La clave no cambia (las marcas
     * se conservan). Revisión de la .233: todas las misiones que esperan el batch urgente llevan `ask` y `ask_was` (lo que leyó
     * el análisis): se ponen al día cuando el pedido cambió después (se pidió, se volvió a pedir, lo descartaste o se bloqueó).
     * Lo que se puso al día queda también en `live` (el asistente lo lee junto al texto del análisis).
     */
    public static function live(array $urgent, string $date): array
    {
        if ($date !== now(config('app.timezone'))->toDateString()) {
            return $urgent;
        }
        $ids = array_values(array_unique(array_filter(array_map(fn ($u) => is_array($u) ? ($u['ask'] ?? null) : null, $urgent))));
        $rows = self::open($ids);
        if ($rows === []) {
            return $urgent;
        }
        $batches = CreativeBatch::whereIn('id', array_values(array_filter(array_column($rows, 'creative_batch_id'))) ?: [0])->get(['id', 'number', 'status'])->keyBy('id');
        // .233, el tope de «Reglas»: cuándo toca pausar una ciudad que sigue bloqueada (0 = nunca)
        $cap = (int) (new DecisionSettings())->get()['batch_blocked_max_days'];
        foreach ($urgent as &$u) {
            $row = $rows[(string) ($u['ask'] ?? '')] ?? null;
            if ($row === null) {
                continue;
            }
            $batch = $row['creative_batch_id'] !== null ? ($batches[$row['creative_batch_id']] ?? null) : null;
            $notice = ($u['group'] ?? null) === 'aviso';
            // Revisión de la .233: lo que leyó el análisis (ask_was: 'new', 'asked:Y-m-d' o 'blocked:motivo'); si sigue igual, su texto
            // ya está bien. Los análisis de antes, sin ask_was, eran del pedido de hoy
            $was = (string) ($u['ask_was'] ?? 'new');
            if ($row['status'] === 'asked' && $batch !== null && $batch->status !== 'discarded') {
                if ($was === 'asked:' . $row['asked_on']) {
                    continue;
                }
                $days = (int) ($u['ask_days'] ?? 0);
                $code = $batch->code();
                if ($notice) {
                    $u['title'] = UrgentList::waiting('hold_prune', null, null, ['hold' => true, 'since' => $row['asked_on'],
                        'when' => $row['asked_on'] === $date ? 'hoy' : null, 'what' => 'se le pidió un batch urgente al líder' . ($code ? " ({$code})" : ''),
                        'until' => date('Y-m-d', strtotime("{$row['asked_on']} +" . ($days + 1) . ' days')), 'days' => $days, 'check' => 'llega', 'next' => 'pausar la ciudad']);
                    $u['live'] = $u['title'];
                } else {
                    array_unshift($u['detail'], $u['live'] = 'El batch urgente ya está en la cola del líder' . ($code ? " ({$code})" : '') . '.');
                }
                continue;
            }
            $reason = $row['status'] === 'blocked' ? (string) $row['blocked_reason'] : null;
            if ($reason === null || $was === "blocked:{$reason}") {
                continue;
            }
            if ($notice) {
                // la ficha obligatoria: la ficha que falta no cuenta para el tope (una fila de la .233 puede traer su día de inicio)
                $since = $row['status'] === 'blocked' && !self::isProfile($reason) ? ($row['blocked_since'] ?? null) : null;
                $u['title'] = UrgentList::waiting('hold_prune', null, null, ['await' => true, 'blocked' => $reason]
                    + ($cap > 0 && $since !== null ? ['blocked_until' => date('Y-m-d', strtotime("{$since} +" . ($cap + 1) . ' days'))] : []));
                $u['live'] = $u['title'];
            } else {
                array_unshift($u['detail'], $u['live'] = "No se pudo pedir el batch urgente al líder: {$reason}.");
            }
        }
        unset($u);

        return $urgent;
    }

    /** El batch que cubre el pedido de hoy de un producto: lo creado hoy, lo que usó el análisis o lo que ya venía en camino. */
    private static function cover(?array $dm, array $used, array $made, string $today): ?int
    {
        foreach ($made as $m) {
            if ((string) ($m['due'] ?? '') <= $today) {
                return (int) $m['id'];
            }
        }
        foreach ($used as $id => $date) {
            if ((string) $date <= $today) {
                return (int) $id;
            }
        }
        foreach (['covered', 'advance'] as $k) {
            foreach ($dm['slots'][$k] ?? [] as $id => $date) {
                if ((string) $date <= $today) {
                    return (int) $id;
                }
            }
        }

        return null;
    }

    /** El motivo de lo que no se pudo pedir (QueueProposer, `code`), en palabras del dueño. */
    private static function reason(string $code): string
    {
        return match ($code) {
            'angle' => self::ANGLE,
            'reference', 'profile' => self::PROFILE,
            default => self::CITY,
        };
    }

    /**
     * Revisión de la .233: si la tabla existe se pregunta una vez por proceso (cada pedido web, cada trabajo de la cola); antes
     * era una consulta en cada llamada (y forProducts se llama dentro de bucles). Se guarda en el contenedor de la app, no en una
     * variable estática, para que cada prueba (con su base nueva) vuelva a preguntar. Solo se recuerda el «sí».
     */
    private static function ready(): bool
    {
        if (app()->bound(self::READY)) {
            return true;
        }
        if (!Schema::hasTable(self::TABLE)) {
            return false;
        }
        app()->instance(self::READY, true);

        return true;
    }
}

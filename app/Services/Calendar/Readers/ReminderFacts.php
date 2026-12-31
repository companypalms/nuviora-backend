<?php

namespace App\Services\Calendar\Readers;

use App\Models\AgencyWeeklyClosure;
use App\Models\Currency;
use App\Models\ReconciliationDay;
use App\Models\ReconciliationItem;
use App\Models\RecurringExpense;
use App\Models\Setting;
use App\Services\Editors\Commissions;
use App\Services\Finance\MissingAccounts;
use App\Services\Finance\OtherPayments;
use App\Services\Finance\TeamPayments;
use App\Services\Metrics\GoalSettings;
use App\Services\Metrics\PersonName;
use App\Services\Payments\ApprovalQueues;
use App\Services\Reconciliation\DayBuilder;
use App\Services\Replenishment\Coverage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Los datos del sistema que miran los recordatorios del calendario (Rules\ReminderRules y ExpenseRules). Solo lee: la tasa,
 * la conciliación, lo que hay por aprobar (las mismas colas de esa página), el inventario (lo mismo del cuadro del
 * Dashboard), las metas, lo que ganó cada vendedora, los cierres de las agencias y los gastos fijos de Finanzas.
 */
class ReminderFacts
{
    /** El análisis del inventario es pesado: se guarda unos minutos. */
    public const INVENTORY_CACHE_SECONDS = 300;

    public function __construct(
        private ApprovalQueues $approvals,
        private Coverage $coverage, // .214: el número único de días de stock
        private GoalSettings $goals,
        private DayBuilder $reconciliation,
        private OtherPayments $payments,
        private MetaReminderFacts $meta,
        private Commissions $commissions,
    ) {
    }

    /**
     * `.153`: la comisión del líder de editores de cada quincena (por su último día): cada líder con su monto, o null si
     * esa quincena no cuenta.
     *
     * @param list<string> $dues
     */
    public function editorCommissions(array $dues, CarbonImmutable $now): array
    {
        $out = [];
        foreach (array_unique($dues) as $due) {
            $out[$due] = $this->commissions->forReminder($due, $now);
        }

        return ['editor_commissions' => $out];
    }

    /** Lo que sirve para cualquier fecha: qué días se guardó una tasa y de qué meses hay metas. */
    public function forRange(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [
            'rate_days' => $this->rateDays($from, $to),
            'goal_months' => array_keys($this->goals->get()['months'] ?? []),
            'meta_analysis_days' => $this->metaAnalysisDays($from, $to),
            'report_views' => $this->reportViews($from, $to),
        ];
    }

    /**
     * Los pagos de cada semana que piden los recordatorios (por el lunes de la semana): lo que ganó cada vendedora y los
     * cierres de las agencias. .250: y lo que ya se le pagó a cada vendedora con «Registrar pago» (seller_payments; sin
     * semanas de vendedoras no se pregunta).
     *
     * @param list<string> $sellerWeeks lunes "Y-m-d"
     * @param list<string> $closureWeeks lunes "Y-m-d"
     */
    public function weeks(array $sellerWeeks, array $closureWeeks): array
    {
        $facts = ['sellers' => [], 'closures' => []];
        foreach (array_unique($sellerWeeks) as $monday) {
            $facts['sellers'][$monday] = $this->sellerWeek($monday);
        }
        $facts['seller_payments'] = TeamPayments::paidMap('seller_week', $sellerWeeks);
        if ($closureWeeks !== []) {
            $closures = AgencyWeeklyClosure::with('agency:id,names,surnames')
                ->whereIn('period_start', array_unique($closureWeeks))
                ->get()
                ->sortBy(fn (AgencyWeeklyClosure $c) => PersonName::of($c->agency?->names, $c->agency?->surnames));
            foreach (array_unique($closureWeeks) as $monday) {
                $facts['closures'][$monday] = $closures
                    ->filter(fn (AgencyWeeklyClosure $c) => $c->period_start->toDateString() === $monday)
                    ->map(fn (AgencyWeeklyClosure $c) => [
                        'agency' => PersonName::of($c->agency?->names, $c->agency?->surnames),
                        'status' => $c->status,
                        'status_label' => AgencyWeeklyClosure::STATUS_LABEL[$c->status] ?? $c->status,
                        // Lo aprobado; si todavía no se aprobó, lo que cobra la agencia o, si no, lo que calculó el sistema.
                        // .135 (dueño, 2026-11-11: "por qué no aparece cuánto le tengo que pagar a cada agencia?"): sin
                        // archivo, lo que ganó por sus carreras esa semana (el provisional de Finanzas › Agencias)
                        'amount' => $c->final_approved_total ?? $c->reported_total ?? $c->provisionalTotal(),
                        'estimated' => $c->final_approved_total === null && $c->reported_total === null && $c->expected_total === null,
                        'paid' => $c->status === AgencyWeeklyClosure::PAID,
                        // Lo subió y no se leyó por una falla nuestra: la campanita se puede perder, esta línea no (31/12/2026)
                        'unread' => $c->status === AgencyWeeklyClosure::FILE_RECEIVED && $c->processing_error !== null && !$c->needsNewFile(),
                    ])
                    ->values()
                    ->all();
            }
        }

        return $facts;
    }

    /**
     * Los gastos fijos de Finanzas que están activos, cada uno con sus vencimientos hasta esa fecha (desde el arranque de
     * la caja, con si ya se pagaron: OtherPayments::dueDates, lo mismo que la ventana de pago).
     *
     * @return list<array{id: int, name: string, category: ?string, frequency: string, schedule: string, dues: list<array>}>
     */
    public function expenses(CarbonImmutable $until): array
    {
        return RecurringExpense::with(['category:id,name', 'versions'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (RecurringExpense $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'category' => $r->category?->name,
                'frequency' => $r->frequency,
                'schedule' => $r->scheduleLabel(),
                'dues' => $this->payments->dueDates($r, $until->toDateString()),
            ])
            ->all();
    }

    /**
     * Lo que ganó cada vendedora esa semana (de lunes a domingo). .250: vive en Finance\TeamPayments, que también lo
     * usa para saber cuánto ganó cada una al registrar su pago.
     *
     * @return list<array{id: int, name: string, orders: float, upsells: float, leadership: float, total: float}>
     */
    private function sellerWeek(string $monday): array
    {
        return app(TeamPayments::class)->sellerWeek($monday);
    }

    /** Lo de ahora mismo, para los recordatorios de hoy. Si algo falla, ese recordatorio se muestra sin el dato. */
    public function now(CarbonImmutable $now): array
    {
        $facts = ['rates' => $this->rates()];
        $facts['reconciliation'] = $this->pendingReconciliation($now);
        $facts['approvals'] = $this->approvals->counts();
        // .234 (dinero-3 y dinero-2): si la IA falló hoy y si el lector de comprobantes está parado (si falla, no salen)
        try {
            $facts['ai_failures'] = app(\App\Services\Ai\AiHealth::class)->today();
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $facts['receipts_reader'] = $this->approvals->stuckReceipts(\App\Services\Payments\ReceiptChecker::READER_ALERT_MINUTES);
        } catch (\Throwable $e) {
            report($e);
        }
        $inventory = $this->inventory();
        if ($inventory !== null) {
            $facts['inventory'] = $inventory;
        }
        // El formulario sin terminar (5B): el freno, una plantilla pausada y el veredicto (si falla, el recordatorio no sale)
        try {
            $facts['abandoned_messages'] = app(\App\Services\Storefront\AbandonedMessages::class)->alerts();
        } catch (\Throwable $e) {
            report($e);
        }
        // La IA en WhatsApp, etapa E: los temas que el freno apagó y el dueño todavía no vio (si falla, el recordatorio no sale)
        try {
            $facts['ai_topic_brake'] = \App\Services\Attention\AlwaysAttendant::brakesForDay($now);
        } catch (\Throwable $e) {
            report($e);
        }
        // .161: los clientes del chat que dejaron su WhatsApp (si falla, el recordatorio no sale)
        try {
            $facts['store_chat_callbacks'] = \App\Services\StoreChat\StoreChatCallbacks::forCalendar($now);
        } catch (\Throwable $e) {
            report($e);
        }
        // .200: lo nuevo que no cuadra en la revisión de la noche del inventario (si falla, el recordatorio no sale)
        try {
            $facts['inventory_ledger'] = app(\App\Services\Inventory\LedgerCheck::class)->latest();
        } catch (\Throwable $e) {
            report($e);
        }
        // .202: las piezas que no volvieron a las agencias, y lo que no volvió por agencia para el día de pago (si falla, no sale)
        try {
            $custody = app(\App\Services\Inventory\CustodyCases::class);
            $facts['custody_missing'] = $custody->ownerFacts();
            $facts['custody_by_agency'] = $custody->unreturnedByAgency();
        } catch (\Throwable $e) {
            report($e);
        }
        // .204: lo que no cuadró al recibir y lo que lleva más de 24 horas sin contar (si falla, el recordatorio no sale)
        try {
            $facts['receipt_check'] = app(\App\Services\Inventory\Receipts::class)->facts();
        } catch (\Throwable $e) {
            report($e);
        }
        // .208: el conteo sorpresa por aprobar y la radiografía de las agencias (si falla, el recordatorio no sale)
        try {
            $facts['surprise_count'] = \App\Services\Inventory\Watch\Learner::pendingProposals();
            $facts['inventory_radiography'] = \App\Services\Inventory\Watch\Learner::latestRadiographies();
        } catch (\Throwable $e) {
            report($e);
        }
        // .207: el reporte de la mañana del vigilante del inventario (si falla, el recordatorio no sale)
        try {
            $facts['inventory_watch'] = \App\Services\Inventory\Watch\Watchman::today();
        } catch (\Throwable $e) {
            report($e);
        }
        // S8 + CLIENTE (S5): «Seguridad del inventario», una sola tarea con un solo dato: las alarmas de robo que esperan «Es real»
        // o «Falsa alarma» (count, items) y las posibles ventas no reportadas, del cliente que tocó «Sí, me lo entregaron»
        // (sales). Si una parte falla, la otra igual sale
        $security = ['count' => 0, 'items' => [], 'sales' => []];
        try {
            $security = \App\Services\Inventory\Watch\TheftAlarms::forDay() + $security;
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $security['sales'] = app(\App\Services\Clients\UnreportedSales::class)->forCalendar();
        } catch (\Throwable $e) {
            report($e);
        }
        $facts['inventory_security'] = $security;
        // S7 (revisión, fidelidad 5): los permisos que piden hoy las agencias por un motorizado frenado, en la misma tarea
        // «Seguridad del inventario» (si falla, la tarea sale con lo demás)
        try {
            $facts['rider_permits'] = \App\Services\Agencies\RiderBrakes::forDay();
        } catch (\Throwable $e) {
            report($e);
        }
        // .205: los conteos por revisar, los vencidos y lo que faltó en un conteo (si falla, el recordatorio no sale)
        try {
            $facts['stock_counts'] = app(\App\Services\Inventory\StockCounts::class)->facts();
        } catch (\Throwable $e) {
            report($e);
        }
        // .201: los pedidos que siguen con el motorizado después del cierre de su agencia (si falla, el recordatorio no sale);
        // .215: menos los de una agencia que hoy descansa (vuelven su siguiente día de trabajo)
        try {
            $facts['inventory_street'] = app(\App\Services\Inventory\HoldRelease::class)->streetToRemind();
        } catch (\Throwable $e) {
            report($e);
        }
        // .249: los traslados olvidados (más de 2 días en tránsito o más de 3 pendientes; si falla, el recordatorio no sale)
        try {
            $facts['inventory_transfers'] = app(\App\Services\Inventory\InventoryTransfers::class)->forgotten();
        } catch (\Throwable $e) {
            report($e);
        }
        // 24/12/2026: el día en que se pide la mercancía del viaje, solo lo que va mal (si falla, el recordatorio no sale)
        try {
            $facts['trip_order'] = app(\App\Services\Replenishment\SupplierAnswers::class)->problems();
        } catch (\Throwable $e) {
            report($e);
        }
        // .198 y .286: los pedidos pagados detenidos, sin stock o sin pasar a la agencia (si falla, el recordatorio no sale)
        try {
            $facts['sin_stock_paid'] = app(\App\Services\Orders\StaleSinStock::class)->paidWaiting();
        } catch (\Throwable $e) {
            report($e);
        }
        // 23/12/2026: el dinero de los pedidos pagados que no se entregaron (si falla, el recordatorio no sale)
        try {
            $facts['refund_due'] = \App\Services\Payments\UndeliveredRefunds::waiting();
        } catch (\Throwable $e) {
            report($e);
        }
        // .222 (pedidos-6): los pedidos en "Nuevo" con vendedora, que nadie ve: hasta 50 y cuántos son en total (si falla, el
        // recordatorio no sale)
        try {
            $facts['nuevo_con_vendedora'] = \App\Services\Orders\OrderStateRules::hiddenNew();
            $facts['nuevo_con_vendedora_total'] = \App\Services\Orders\OrderStateRules::hiddenNewCount();
        } catch (\Throwable $e) {
            report($e);
        }
        // .244 (dinero-17): las cuentas de pago móvil desactivadas que todavía tienen órdenes abiertas (si falla, el
        // recordatorio no sale)
        try {
            $facts['payment_accounts_off'] = app(\App\Services\Payments\PaymentAccounts::class)->inactiveWithOpenOrders();
        } catch (\Throwable $e) {
            report($e);
        }
        // 30/12/2026: el fondo de envíos de una agencia: queda poco, una carga que no llegó o guías que esperan
        try {
            $facts['shipping_fund'] = app(\App\Services\Finance\ShippingFunds::class)->forCalendar();
        } catch (\Throwable $e) {
            report($e);
        }
        // .250 (dinero-9 y dinero-13): los vueltos de la empresa y los pagos a los repartidores propios que no dicen de qué
        // cuenta salió el dinero, y (.251) el efectivo de la caja del centro que no dice a qué cuenta entró (si
        // falla, el recordatorio no sale)
        try {
            $facts['cash_without_account'] = app(MissingAccounts::class)->forCalendar();
        } catch (\Throwable $e) {
            report($e);
        }
        // .233: las relecturas de Meta que no terminaron bien (si falla, el recordatorio no sale)
        try {
            $facts['meta_recheck'] = app(\App\Services\Meta\RecheckWatch::class)->missing($now);
        } catch (\Throwable $e) {
            report($e);
        }
        // La ficha obligatoria (.238; dueño, 15/12/2026): los productos que se anuncian sin ficha completa, aparte de lo demás de Meta para
        // que la tarea salga aunque otra parte falle (si esto falla, la tarea no sale)
        try {
            $facts['meta_profiles'] = $this->meta->profiles($now);
        } catch (\Throwable $e) {
            report($e);
        }
        // .67: Meta Ads y los editores (si falla, esos recordatorios se muestran sin el dato)
        try {
            $facts['meta_work'] = $this->meta->now($now);
            $facts['meta_routine'] = $this->meta->routine($now);
        } catch (\Throwable $e) {
            report($e);
        }

        return $facts + $this->storeFacts($now);
    }

    /**
     * tienda-11 y tienda-12: la landing que no abre, el dominio y el permiso de Shopify por vencer y los tests de landing perdidos sin confirmar; y (nunca
     * «Agotado») la campaña prendida al Resto de Venezuela de un producto que no se puede mandar por encomienda. Si una
     * parte falla, esa tarea no sale y las demás sí.
     */
    public function storeFacts(CarbonImmutable $now): array
    {
        $facts = [];
        try {
            $facts['store_watch'] = app(\App\Services\Storefront\StoreWatch::class)->forCalendar($now);
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $facts['store_domains'] = app(\App\Services\Storefront\StoreDomains::class)->forCalendar($now);
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $facts['store_permits'] = app(\App\Services\Storefront\ShopifyPermit::class)->forCalendar($now);
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $facts['courier_campaigns'] = app(\App\Services\Storefront\CourierCampaigns::class)->forCalendar($now);
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $facts['landing_reverts'] = app(\App\Services\Meta\Landings\LandingReverts::class)->forCalendar($now);
        } catch (\Throwable $e) {
            report($e);
        }

        return $facts;
    }

    /**
     * .67: lo de cada semana de Meta Ads: el trabajo de los editores (por el lunes de la semana que se revisa) y los batches
     * que terminaron su test (por el día del recordatorio). Solo de lo que ya empezó.
     *
     * @param list<string> $editorWeeks lunes "Y-m-d"
     * @param list<string> $learningDays "Y-m-d"
     */
    public function metaWeeks(array $editorWeeks, array $learningDays): array
    {
        $facts = ['editor_weeks' => [], 'learnings' => []];
        try {
            foreach (array_unique($editorWeeks) as $monday) {
                $facts['editor_weeks'][$monday] = $this->meta->editorWeek($monday);
            }
            foreach (array_unique($learningDays) as $day) {
                $facts['learnings'][$day] = $this->meta->learnings($day);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $facts;
    }

    /**
     * Día => la hora de la última tasa guardada ese día ("9:12"). Cada vez que se guarda la tasa nacen filas nuevas en
     * currencies; además, por si se guardó solo en settings, cuenta "rate_updated_at".
     */
    private function rateDays(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];
        $rows = Currency::where('description', 'binance_usd')
            ->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])
            ->orderBy('created_at')
            ->pluck('created_at');
        foreach ($rows as $at) {
            $days[$at->toDateString()] = $this->clock($at);
        }
        $setting = Setting::get('rate_updated_at');
        if (is_string($setting) && $setting !== '') {
            $at = CarbonImmutable::parse($setting);
            if ($at->betweenIncluded($from->startOfDay(), $to->endOfDay())) {
                $days[$at->toDateString()] = $this->clock($at);
            }
        }

        return $days;
    }

    /** Día => la hora en que el dueño abrió el análisis de campañas de ese día (Etapa 5, paso 3a). */
    private function metaAnalysisDays(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];
        foreach (\App\Models\MetaAnalysis::whereBetween('date', [$from->toDateString(), $to->toDateString()])->whereNotNull('viewed_at')
            ->orderBy('viewed_at')->get(['date', 'viewed_at']) as $a) {
            $days[$a->date->toDateString()] ??= $this->clock($a->viewed_at);
        }

        return $days;
    }

    /**
     * .48b-2: "tipo|desde|hasta" => la hora en que el dueño abrió por primera vez el reporte del negocio de esas fechas. Un
     * reporte mira días de antes de su revisión (el mensual, hasta un mes y una semana antes).
     */
    private function reportViews(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        foreach (\App\Models\BusinessReport::whereNotNull('viewed_at')->where('period_to', '>=', $from->subDays(45)->toDateString())
            ->where('period_from', '<=', $to->toDateString())->orderBy('viewed_at')->get(['type', 'period_from', 'period_to', 'viewed_at']) as $r) {
            $out["{$r->type}|{$r->period_from->toDateString()}|{$r->period_to->toDateString()}"] ??= $this->clock($r->viewed_at);
        }

        return $out;
    }

    /** .108: una hora ("9:12") en la hora del dueño ("Tu hora" del calendario); el día sigue siendo el del negocio. */
    private function clock(\DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone(app(\App\Services\Calendar\CalendarSettings::class)->timezone())->format('G:i');
    }

    /** Las tasas que hay guardadas (las activas), y cuándo se guardaron. */
    private function rates(): array
    {
        $active = Currency::whereHas('status', fn ($s) => $s->where('description', 'Activo'))
            ->whereIn('description', ['bcv_usd', 'bcv_eur', 'binance_usd'])
            ->get(['description', 'value', 'created_at'])
            ->keyBy('description');
        if ($active->isEmpty()) {
            return [];
        }

        return [
            'bcv_usd' => $active->get('bcv_usd')?->value,
            'bcv_eur' => $active->get('bcv_eur')?->value,
            'binance_usd' => $active->get('binance_usd')?->value,
            'updated_at' => $active->max('created_at')?->toDateTimeString(),
        ];
    }

    /**
     * Los días anteriores a hoy que todavía no están conciliados, con lo que les falta: extractos por subir y pagos por
     * revisar (lo mismo que muestra la página de Conciliación).
     *
     * @return list<array{date: string, missing_statements: int, incidents: int}>
     */
    private function pendingReconciliation(CarbonImmutable $now): array
    {
        return ReconciliationDay::where('status', '!=', ReconciliationDay::COMPLETED)
            ->where('date', '<', $now->toDateString())
            ->orderBy('date')
            ->get()
            ->map(function (ReconciliationDay $day) {
                $uploaded = $day->statements()->current()->pluck('statement_source_id')->map(fn ($id) => (int) $id);

                return [
                    'date' => $day->date->toDateString(),
                    'missing_statements' => $this->reconciliation->neededSources($day, true)->diff($uploaded)->count(),
                    'incidents' => $day->items()->whereIn('status', [ReconciliationItem::NOT_FOUND, ReconciliationItem::REVIEW])->count(),
                ];
            })
            ->values()
            ->all();
    }

    /** Cuántos productos están en rojo y en naranja (el mismo análisis del cuadro de inventario del Dashboard). */
    private function inventory(): ?array
    {
        try {
            return Cache::remember('calendar.inventory', self::INVENTORY_CACHE_SECONDS, function () {
                $n = Coverage::counts($this->coverage->rows());

                return ['red' => $n['red'], 'orange' => $n['orange']];
            });
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}

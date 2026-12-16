<?php

namespace App\Services\Metrics\Reports;

use App\Models\BusinessReport;
use App\Models\Setting;
use App\Services\Finance\FinancialCpa;
use App\Services\Finance\OrderEconomics;
use App\Services\Calendar\CalendarSettings;
use App\Services\Metrics\Filters;
use App\Services\Metrics\NumbersCheck;
use App\Services\Metrics\OwnerPanel;
use App\Services\Metrics\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * El reporte del negocio (`.48b`, pedido del dueño del 2026-10-31: "los reportes me los debería dar mi agente de IA, con
 * datos 100 % correctos"). Como el análisis de Meta de la mañana:
 * 1. Los números salen del panel del dueño (sus mismas secciones y reglas) y de la revisión de los números (48a).
 * 2. La IA los explica (ReportWriter); si escribe un monto o un porcentaje que no está en los datos, queda un aviso
 *    (TextCheck). Sin IA, el texto lo arma una plantilla con los mismos números.
 * 3. Se guarda como una versión del período ("Volver a generar" crea otra).
 * Sale solo cada día (metrics:report, 00:45 desde la `.85`) en los días de las revisiones del calendario. Nada se manda a nadie.
 */
class BusinessReporter
{
    /** "Volver a generar": como mucho estas veces por día (entre los tres tipos). */
    public const MAX_RUNS_PER_DAY = 10;

    public function __construct(private OwnerPanel $panel, private NumbersCheck $check, private ?ReportWriter $writer = null)
    {
    }

    public function run(string $type, ?int $userId = null, ?CarbonImmutable $day = null): BusinessReport
    {
        $now = CarbonImmutable::now();
        $day ??= $now;
        [$from, $to] = ReportPeriods::for($type, $day);
        // El mensual se compara con el mes anterior completo; el diario y el semanal, con los mismos días justo antes
        $period = $type === 'monthly'
            ? Period::fromPreset('last_month', null, null, $day->endOfDay()->min($now))
            : Period::fromPreset('custom', $from->toDateString(), $to->toDateString(), $now);
        $all = new Filters();
        $panel = [
            'sales' => $this->panel->sales($period, $all),
            'money' => $this->panel->money($period, $all),
            'losses' => $this->panel->losses($period, $all),
            // Del equipo solo se usa el KPI del ranking (ReportFacts::team): sin los chats de WhatsApp, que pesan
            'sellers' => $this->panel->team($period, $all, 'sellers', light: true),
            'agencies' => $this->panel->team($period, $all, 'agencies', light: true),
            'alerts' => $this->panel->alerts($period, $all),
        ];
        $facts = ReportFacts::build($type, $from->toDateString(), $to->toDateString(), ReportPeriods::label($from, $to), $panel, $this->check->run($period),
            $type === 'daily' ? $this->settled($day, $now, $all) : null);
        $input = ReportFacts::input($facts);

        $row = ['status' => 'ok', 'text' => null, 'model' => null, 'tokens_in' => null, 'tokens_out' => null, 'error' => null, 'warnings' => []];
        if (!config('services.openai.key')) {
            $local = app()->environment('local');
            $row['status'] = $local ? 'example' : 'no_ai';
            $row['text'] = ReportWriter::template($facts, $local);
            $row['error'] = $local ? null : 'La IA no está configurada en este servidor (falta OPENAI_API_KEY): el texto lo armó el sistema con los mismos números.';
        } else {
            try {
                $ai = ($this->writer ?? new ReportWriter())->ask($input);
                $row = array_merge($row, ['text' => $ai['text'], 'model' => $ai['model'], 'tokens_in' => $ai['tokens_in'], 'tokens_out' => $ai['tokens_out']]);
                $row['warnings'] = TextCheck::unknown(json_encode($ai['text'], JSON_UNESCAPED_UNICODE), $input);
            } catch (RuntimeException $e) {
                report($e);
                $row['status'] = 'error';
                $row['text'] = ReportWriter::template($facts);
                $row['error'] = 'La IA no pudo escribir el reporte: el texto lo armó el sistema con los mismos números. (' . $e->getMessage() . ')';
            }
        }

        return DB::transaction(function () use ($type, $from, $to, $facts, $row, $userId) {
            $previous = BusinessReport::where('type', $type)->where('period_from', $from->toDateString())->where('period_to', $to->toDateString())
                ->lockForUpdate()->max('version');

            return BusinessReport::create($row + [
                'type' => $type, 'period_from' => $from->toDateString(), 'period_to' => $to->toDateString(),
                'version' => ((int) $previous) + 1, 'facts' => $facts, 'requested_by' => $userId,
            ]);
        });
    }

    /**
     * panel-y-reportes-6 (dueño, 14/12/2026): «Ya cerrados» del diario. Los pedidos creados hace «Ignorar los últimos» + 1 a
     * «Ignorar los últimos» + «Analizar los anteriores» días (la ventana corta del C y el BE): ya terminaron de entregarse, así
     * que sus números ya no cambian. Ventas y Dinero del Panel de esos días (dos cálculos más), sin filtros.
     */
    private function settled(CarbonImmutable $day, CarbonImmutable $now, Filters $all): array
    {
        $lag = max(0, (int) Setting::get(OrderEconomics::SETTING_MATURITY_LAG, 4));
        $window = FinancialCpa::shortDays();
        [$from, $to] = ReportPeriods::settled($day, $lag, $window);
        $period = Period::fromPreset('custom', $from->toDateString(), $to->toDateString(), $now);

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'lag' => $lag, 'window' => $window,
            'sales' => $this->panel->sales($period, $all), 'money' => $this->panel->money($period, $all)];
    }

    /** Los reportes que salen solos hoy, según las revisiones del calendario. */
    public static function dueToday(?CarbonImmutable $day = null): array
    {
        $rules = app(CalendarSettings::class)->rules();

        return ReportPeriods::dueOn($day ?? CarbonImmutable::now(), (int) ($rules['review_week']['weekday'] ?? 4),
            array_map(fn ($r) => (bool) ($r['on'] ?? true), $rules));
    }

    /** ¿Cuántas veces más se puede tocar "Volver a generar" hoy? */
    public static function runsLeft(): int
    {
        return max(0, self::MAX_RUNS_PER_DAY - BusinessReport::whereNotNull('requested_by')->whereDate('created_at', now()->toDateString())->count());
    }
}

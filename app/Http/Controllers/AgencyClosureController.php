<?php

namespace App\Http\Controllers;

use App\Models\AgencyClosureDiscrepancy;
use App\Models\AgencyClosureFile;
use App\Models\AgencyClosureRow;
use App\Models\AgencyClosureSetting;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\FinancialAccount;
use App\Models\DeliveryAuditLog;
use App\Models\User;
use App\Services\Agencies\CourierRuns;
use App\Services\Delivery\Closures\ClosureGap;
use App\Services\Delivery\Closures\ClosureList;
use App\Services\Delivery\Closures\ClosureMatcher;
use App\Services\Delivery\Closures\ClosureProcessor;
use App\Services\Delivery\Closures\ClosureReview;
use App\Services\Finance\AgencyCash;
use App\Jobs\ProcessClosureFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Los cierres semanales de las agencias, del lado de administración (Módulo 3 de Fran, §31 a §37 y §39). Solo el Admin
 * (respuesta de Fran a la pregunta 6); la agencia tiene su propia vista sin nada interno (MyClosureController, §38).
 */
class AgencyClosureController extends Controller
{
    /** §31: la lista de cierres con su resultado. */
    public function index(Request $request, ClosureList $list)
    {
        $closures = $list->list(
            $request->filled('agency_id') ? (int) $request->input('agency_id') : null,
            $request->filled('status') ? (string) $request->input('status') : null,
        );

        return response()->json([
            'closures' => $closures,
            // .136: el marcador de la semana más reciente (lo que calcula el sistema, lo que cobran y la diferencia)
            'week' => ClosureGap::week($closures),
            'agencies' => $this->agencies(),
            'statuses' => AgencyWeeklyClosure::STATUS_LABEL,
        ]);
    }

    /** Abrir a mano el cierre de una semana (si la agencia no tuvo carreras registradas o se quiere adelantar). */
    public function store(Request $request)
    {
        $data = $request->validate(['agency_id' => 'required|integer|exists:users,id', 'week' => 'required|date_format:Y-m-d']);
        abort_unless($this->isAgency($data['agency_id']), 422, 'Esa no es una agencia.');
        $start = ClosureProcessor::weekStart($data['week']);
        $closure = AgencyWeeklyClosure::firstOrCreate(
            ['agency_id' => $data['agency_id'], 'period_start' => $start->toDateString()],
            [
                'period_end' => $start->copy()->addDays(6)->toDateString(),
                'status' => AgencyWeeklyClosure::PENDING_FILE,
                'trips_count' => CourierRuns::countTrips(AgencyTrip::where('agency_id', $data['agency_id'])->whereNull('voided_at')
                    ->whereBetween('trip_date', [$start->toDateString(), $start->copy()->addDays(6)->toDateString()])->get()),
            ],
        );

        return response()->json(['status' => true, 'id' => $closure->id, 'created' => $closure->wasRecentlyCreated]);
    }

    /** §31 a §33: el resumen, las discrepancias, todas las filas y las versiones del archivo. */
    public function show(AgencyWeeklyClosure $closure, ClosureList $list)
    {
        $closure->load(['agency:id,names', 'approver:id,names', 'payer:id,names', 'currentFile']); // sin el archivo, la pantalla no muestra «Volver a procesar»
        $setting = AgencyClosureSetting::for($closure->agency_id);
        $rows = $closure->rows()->with([
            'trip:id,order_id,trip_date,result,type,started_at,voided_at',
            'order:id,name,location,client_id', 'order.client:id,first_name,last_name,phone',
            'route:id,distance_km,agency_tariff_id,agency_tariff_range_id,calculation_status,error,tariff_date',
            'route.tariff:id,version,valid_from', 'route.range',
            'discrepancy.resolver:id,names',
        ])->get();
        $runs = $this->courierRuns($rows->pluck('matched_trip_id'));
        $dead = app(CourierRuns::class)->dead($rows->filter(fn (AgencyClosureRow $r) => $r->isLinked())->pluck('matched_trip_id')->all());
        $voided = $rows->filter(fn (AgencyClosureRow $r) => $r->discrepancy?->status === 'open' && $dead->has($r->matched_trip_id));
        $unlinked = $rows->filter(fn (AgencyClosureRow $r) => !$r->isLinked() && (float) $r->reported_cost != 0.0);
        $sum = fn ($list) => ['count' => $list->count(), 'amount' => round($list->sum(fn (AgencyClosureRow $r) => (float) $r->reported_cost), 2)];

        return response()->json([
            'closure' => $list->present($closure, $setting) + [
                'approved_by' => $closure->approver?->names,
                'approved_at' => $closure->approved_at?->toDateTimeString(),
                'paid_by' => $closure->payer?->names,
                'payment' => $closure->paid_at ? [
                    'amount' => $closure->payment_amount, 'date' => $closure->payment_date?->toDateString(), 'method' => $closure->payment_method,
                    'reference' => $closure->payment_reference, 'has_receipt' => (bool) $closure->payment_receipt_path,
                    // de qué cuenta salió; null si no salió de ninguna (ya estaba descontado, o es de antes de la caja)
                    'account' => FinancialAccount::find(app(AgencyCash::class)->closurePayable($closure)?->payments()->whereNull('voided_at')->whereNotNull('financial_account_id')->latest('id')->value('financial_account_id'))?->name,
                ] : null,
                'tolerance' => ['amount' => $setting->tolerance_amount, 'percent' => $setting->tolerance_percent],
                // Módulo 4 (§101, §102, R16): la deuda del cierre (lo que ya se descontó del efectivo no se paga dos veces) y
                // las cuentas de la caja de donde puede salir el pago
                'debt' => ($debt = app(AgencyCash::class)->closurePayable($closure)) ? [
                    'amount' => $debt->amount, 'paid' => $debt->paid_amount, 'balance' => $debt->balance(),
                    'compensated' => round((float) $debt->payments()->whereNull('voided_at')->whereNotNull('cash_movement_id')->sum('applied_amount'), 2),
                ] : null,
                'pay_accounts' => \App\Models\FinancialAccount::where('is_active', true)->whereNotIn('kind', \App\Models\FinancialAccount::MANAGED)
                    ->whereIn('currency', ['USD', 'USDT', 'VES'])->orderBy('name')->get(['id', 'name', 'currency']),
                // «Ya lo pagué por fuera»: solo una semana que terminó y no tiene un archivo leído
                'can_pay_outside' => $closure->withoutReadFile() && $rows->isEmpty() && $closure->period_end->toDateString() < today(config('app.timezone'))->toDateString(),
                'cash_start_date' => \App\Services\Finance\CashLedger::startDate(),
                'binance_rate' => \App\Services\Finance\CashLedger::binanceRate(),
                // Aprobar el cierre completo (Fran, 15/10/2026): cuántos casos siguen abiertos y en cuánto quedaría el cierre
                // si se aprueba lo que cobra la agencia
                'approve_all' => [
                    'cases' => ($open = $rows->filter(fn (AgencyClosureRow $r) => $r->discrepancy?->status === 'open'))->count(),
                    'reported' => round($open->sum(fn (AgencyClosureRow $r) => (float) $r->reported_cost), 2),
                    'total' => round($rows->sum(fn (AgencyClosureRow $r) => (float) ($r->discrepancy?->status === 'open' ? $r->reported_cost : $r->approved_cost)), 2),
                ],
                // Antes de aprobar: las carreras anuladas que igual cobran, y las filas sin pedido (con otro monto, lo cargan los demás)
                'approve_warnings' => ['voided' => $sum($voided), 'unlinked' => $sum($unlinked)],
                // .136: de dónde sale la diferencia entre lo que cobra la agencia y lo que calcula el sistema
                'gap' => ClosureGap::parts(
                    $rows->map(fn (AgencyClosureRow $r) => ['kind' => $r->discrepancy?->kind, 'reported' => $r->reported_cost, 'expected' => $r->expected_cost])->all(),
                    (int) ($closure->summary['trips_without_row'] ?? 0),
                ),
            ],
            'rows' => $rows->map(fn (AgencyClosureRow $r) => $this->presentRow($r) + ['voided' => $dead->has($r->matched_trip_id), 'courier_run' => $runs[$r->matched_trip_id] ?? null]),
            'files' => $closure->files()->with('uploader:id,names')->get()->map(fn (AgencyClosureFile $f) => [
                'id' => $f->id, 'version' => $f->version, 'name' => $f->original_name, 'is_current' => $f->is_current,
                'uploaded_by' => $f->uploader?->names, 'uploaded_at' => $f->uploaded_at?->toDateTimeString(),
                'rows' => $f->rows_count, 'reported_total' => $f->reported_total, 'extraction' => $f->extraction,
            ]),
            'history' => DeliveryAuditLog::with('user:id,names')
                ->where(fn ($q) => $q->where(fn ($w) => $w->where('subject_type', 'agency_weekly_closure')->where('subject_id', $closure->id))
                    ->orWhere('after->closure_id', $closure->id))
                ->latest('id')->limit(100)->get()
                ->map(fn ($l) => ['action' => $l->action, 'user' => $l->user?->names, 'at' => $l->created_at?->toDateTimeString(), 'before' => $l->before, 'after' => $l->after]),
            'kinds' => AgencyClosureDiscrepancy::KIND_LABEL,
            'resolutions' => AgencyClosureDiscrepancy::RESOLUTION_LABEL,
        ]);
    }

    /** §23: administración también puede subir o reemplazar el archivo (§39). */
    public function upload(Request $request, AgencyWeeklyClosure $closure, ClosureProcessor $processor)
    {
        $request->validate(['file' => 'required|file|max:10240']);
        try {
            $file = $processor->upload($closure, $request->file('file'), Auth::id(), false);
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => "Archivo recibido (versión {$file->version}). Se está procesando."]);
    }

    /** Volver a procesar el archivo vigente (después de corregir el mapeo, o si falló la IA). */
    public function reprocess(AgencyWeeklyClosure $closure)
    {
        if ($closure->status === AgencyWeeklyClosure::PAID || !$closure->currentFile) {
            return response()->json(['status' => false, 'message' => 'No hay archivo para procesar, o el cierre ya está pagado.'], 422);
        }
        DeliveryAuditLog::record('closure_reprocessed', 'agency_weekly_closure', $closure->id, ['status' => $closure->status], null);
        $closure->update(['status' => AgencyWeeklyClosure::FILE_RECEIVED, 'processing_error' => null]);
        ProcessClosureFile::dispatch($closure->id);

        return response()->json(['status' => true, 'message' => 'Se está procesando otra vez.']);
    }

    public function resolve(Request $request, AgencyClosureDiscrepancy $discrepancy, ClosureReview $review)
    {
        $data = $request->validate([
            'option' => 'required|in:system,agency,manual,incident',
            'amount' => 'nullable|numeric|min:0|max:100000',
            'reason' => 'nullable|string|max:500',
        ]);
        try {
            $review->resolve($discrepancy, $data['option'], isset($data['amount']) ? (float) $data['amount'] : null, $data['reason'] ?? null, Auth::id());
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => 'Caso resuelto.']);
    }

    /**
     * Aprobar el cierre completo con un botón (Fran, 15/10/2026): con lo que cobra la agencia, o con otro monto y su motivo.
     */
    public function approve(Request $request, AgencyWeeklyClosure $closure, ClosureReview $review)
    {
        $data = $request->validate([
            'option' => 'required|in:agency,manual',
            'amount' => 'required_if:option,manual|nullable|numeric|min:0|max:1000000',
            'reason' => 'required_if:option,manual|nullable|string|max:500',
        ], ['amount.required_if' => 'Escribe el monto del cierre.', 'reason.required_if' => 'Escribe el motivo del otro monto.']);
        try {
            $closure = $review->approveAll($closure, $data['option'] === 'manual' ? (float) $data['amount'] : null,
                $data['option'] === 'manual' ? $data['reason'] : null, Auth::id());
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => 'Cierre aprobado por $' . number_format((float) $closure->final_approved_total, 2, ',', '.') . '. Queda listo para pago.']);
    }

    public function reopen(AgencyClosureDiscrepancy $discrepancy, ClosureReview $review)
    {
        try {
            $review->reopen($discrepancy, Auth::id());
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => 'El caso quedó abierto otra vez.']);
    }

    public function note(Request $request, AgencyClosureDiscrepancy $discrepancy, ClosureReview $review)
    {
        $data = $request->validate(['text' => 'required|string|max:1000']);
        $review->addNote($discrepancy, $data['text'], Auth::id(), (string) Auth::user()?->names);

        return response()->json(['status' => true, 'message' => 'Nota guardada.']);
    }

    /** §33: las carreras de la agencia alrededor de esa semana, para enlazar una fila a mano. */
    public function trips(Request $request, AgencyWeeklyClosure $closure)
    {
        $q = trim((string) $request->input('q'));
        $linked = AgencyClosureRow::where('closure_id', $closure->id)->where('is_current', true)->whereNotNull('matched_trip_id')
            ->whereIn('match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])->pluck('position', 'matched_trip_id');
        $ids = collect($request->input('ids', []))->map(fn ($id) => (int) $id)->filter()->all();
        $query = AgencyTrip::with(['order:id,name,client_id', 'order.client:id,first_name,last_name,phone'])
            ->where('agency_id', $closure->agency_id)->whereNull('voided_at');
        if ($ids) {
            $query->whereIn('id', $ids);
        } else {
            $query->whereBetween('trip_date', [$closure->period_start->copy()->subDays(7)->toDateString(), $closure->period_end->copy()->addDays(7)->toDateString()]);
            if ($q !== '') {
                $query->whereHas('order', fn ($o) => $o->where('name', 'like', "%{$q}%")
                    ->orWhereHas('client', fn ($c) => $c->where('first_name', 'like', "%{$q}%")->orWhere('last_name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")));
            }
        }
        $trips = $query->orderBy('trip_date')->orderBy('id')->limit(40)->get();

        $runs = $this->courierRuns($trips->pluck('id'));

        return response()->json(['trips' => $trips->map(function (AgencyTrip $t) use ($linked, $closure, $runs) {
            $route = ClosureMatcher::routeOf($t);
            return [
                'id' => $t->id,
                'order_id' => $t->order_id,
                'order_name' => $t->order?->name,
                'client' => trim(($t->order?->client?->first_name ?? '') . ' ' . ($t->order?->client?->last_name ?? '')),
                'phone' => $t->order?->client?->phone,
                'trip_date' => $t->trip_date->toDateString(),
                'in_week' => $t->trip_date->between($closure->period_start, $closure->period_end),
                'result' => $t->result ? (AgencyTrip::RESULTS[$t->result] ?? $t->result) : 'En curso',
                'expected_cost' => isset($runs[$t->id]) ? $runs[$t->id]['total_usd'] : $route?->expected_cost,
                'courier_run' => $runs[$t->id] ?? null,
                'linked_row' => $linked[$t->id] ?? null,
            ];
        })]);
    }

    public function link(Request $request, AgencyClosureRow $row, ClosureReview $review, ClosureMatcher $matcher)
    {
        $data = $request->validate(['trip_id' => 'required|integer|exists:agency_trips,id']);
        try {
            $review->link($row, AgencyTrip::findOrFail($data['trip_id']), Auth::id(), $matcher);
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => 'Fila enlazada.']);
    }

    /**
     * §37: registrar el pago. Módulo 4 (§102, caso 16): sale de una cuenta de la caja y salda la deuda del cierre; lo que ya se
     * descontó del efectivo de la agencia (R16) no se vuelve a pagar.
     */
    public function pay(Request $request, AgencyWeeklyClosure $closure, ClosureReview $review, AgencyCash $agencyCash)
    {
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'financial_account_id' => 'nullable|integer|exists:financial_accounts,id',
            'amount_ves' => 'nullable|numeric|min:0.01|max:99999999999',
            'method' => 'nullable|string|max:60',
            'reference' => 'nullable|string|max:120',
            'receipt' => 'nullable|file|max:10240|mimes:jpg,jpeg,png,webp,pdf',
        ], ['financial_account_id.required' => 'Elige la cuenta de donde sale el pago.']);
        if ($request->hasFile('receipt')) {
            $data['receipt_path'] = $request->file('receipt')->store("agency-closures/{$closure->agency_id}/pagos", 'local');
        }
        try {
            DB::transaction(function () use ($closure, $data, $review, $agencyCash) {
                if ($closure->status !== AgencyWeeklyClosure::READY) {
                    $review->pay($closure, $data, Auth::id()); // da el mensaje de por qué no se puede
                }
                $agencyCash->payClosure($closure, $data, $data['receipt_path'] ?? null, Auth::id());
                $review->pay($closure->fresh(), $data, Auth::id()); // .206: el monto es el final menos lo que se descuenta por faltantes
            });
        } catch (ValidationException $e) {
            if (isset($data['receipt_path'])) {
                Storage::disk('local')->delete($data['receipt_path']);
            }
            return response()->json(['status' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        } catch (RuntimeException $e) {
            if (isset($data['receipt_path'])) {
                Storage::disk('local')->delete($data['receipt_path']);
            }
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => 'Pago registrado.']);
    }

    /** Dueño, 31/12/2026: «yo le pago por fuera». Marca pagadas varias semanas sin archivo de una vez. */
    public function payOutside(Request $request, AgencyCash $agencyCash)
    {
        $today = today(config('app.timezone'))->toDateString();
        $data = $request->validate([
            'weeks' => 'required|array|min:1|max:60',
            'weeks.*.closure_id' => 'required|integer|distinct|exists:agency_weekly_closures,id',
            'weeks.*.amount' => 'required|numeric|min:0.01|max:1000000',
            'weeks.*.date' => "required|date_format:Y-m-d|before_or_equal:{$today}",
            'weeks.*.amount_ves' => 'nullable|numeric|min:0.01|max:99999999999',
            'already_out' => 'nullable|boolean',
            'financial_account_id' => 'nullable|integer|exists:financial_accounts,id',
            'reference' => 'nullable|string|max:120',
            'receipt' => 'nullable|file|max:10240|mimes:jpg,jpeg,png,webp,pdf',
        ], ['weeks.required' => 'Elige al menos una semana.', 'weeks.*.amount.*' => 'Escribe cuánto pagaste en cada semana.',
            'weeks.*.date.*' => 'Revisa las fechas: ninguna puede ser futura.', 'weeks.*.amount_ves.*' => 'Revisa los bolívares de cada semana.']);
        $data['already_out'] = (bool) ($data['already_out'] ?? false);
        if ($data['already_out']) {
            $data['financial_account_id'] = null;
        }
        $path = $request->hasFile('receipt') ? $request->file('receipt')->store('agency-closures/pagos-por-fuera', 'local') : null;
        try {
            $total = $agencyCash->payOutside($data['weeks'], ['receipt_path' => $path] + $data, Auth::id());
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            if (!$e instanceof RuntimeException) {
                throw $e;
            }

            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }
        $n = count($data['weeks']);

        return response()->json(['status' => true, 'message' => ($n === 1 ? 'Una semana marcada' : "{$n} semanas marcadas") . ' como pagada' . ($n === 1 ? '' : 's')
            . ' por $' . number_format($total, 2, ',', '.') . '.']);
    }

    public function undoOutside(AgencyWeeklyClosure $closure, AgencyCash $agencyCash)
    {
        try {
            $agencyCash->undoOutside($closure, Auth::id());
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => 'Listo: esa semana vuelve a estar por pagar.']);
    }

    public function download(AgencyClosureFile $file)
    {
        abort_unless(Storage::disk('local')->exists($file->path), 404, 'No se encontró el archivo.');

        return Storage::disk('local')->download($file->path, $file->original_name);
    }

    public function receipt(AgencyWeeklyClosure $closure)
    {
        abort_unless($closure->payment_receipt_path && Storage::disk('local')->exists($closure->payment_receipt_path), 404, 'No hay comprobante.');

        return Storage::disk('local')->download($closure->payment_receipt_path);
    }

    /** §21, §24, §30 y §39: la configuración de cada agencia. */
    public function settings()
    {
        $settings = AgencyClosureSetting::all()->keyBy('agency_id');

        return response()->json([
            'agencies' => $this->agencies()->map(fn ($a) => $a + ['settings' => $this->presentSetting($settings->get($a['id']) ?? AgencyClosureSetting::for($a['id']))]),
            'days' => AgencyClosureSetting::DAYS,
        ]);
    }

    public function updateSettings(Request $request, User $agency)
    {
        abort_unless($this->isAgency($agency->id), 404);
        $data = $request->validate([
            'closing_day' => 'required|integer|between:1,7',
            'closing_time' => 'required|date_format:H:i',
            'reminder_active' => 'required|boolean',
            'tolerance_amount' => 'required|numeric|min:0|max:1000',
            'tolerance_percent' => 'nullable|numeric|min:0|max:100',
            'review_distance_km' => 'nullable|numeric|min:1|max:1000',
            'mapping' => 'nullable|array',
            'mapping.header_row' => 'required_with:mapping|integer|min:0|max:100',
            'mapping.columns' => 'required_with:mapping|array',
            'mapping.columns.*' => ['nullable', 'string', 'regex:/^[A-Za-z]{1,2}$/'],
        ]);
        $setting = AgencyClosureSetting::for($agency->id);
        $before = $this->presentSetting($setting);
        $setting->fill([
            'closing_day' => $data['closing_day'],
            'closing_time' => $data['closing_time'] . ':00',
            'reminder_active' => $data['reminder_active'],
            'tolerance_amount' => round((float) $data['tolerance_amount'], 2),
            'tolerance_percent' => isset($data['tolerance_percent']) ? round((float) $data['tolerance_percent'], 2) : null,
            'review_distance_km' => isset($data['review_distance_km']) ? round((float) $data['review_distance_km'], 2) : $setting->review_distance_km,
            'updated_by' => Auth::id(),
        ]);
        if (array_key_exists('mapping', $data)) {
            $columns = array_filter(array_map(fn ($c) => $c ? strtoupper($c) : null, array_intersect_key($data['mapping']['columns'] ?? [], array_flip(\App\Services\Delivery\Closures\ClosureFileReader::FIELDS))));
            if ($data['mapping'] !== null && !isset($columns['monto'])) {
                return response()->json(['status' => false, 'message' => 'El mapeo necesita al menos la columna del monto.'], 422);
            }
            // Un mapeo a mano vale para cualquier archivo de la agencia (sin comparar los títulos)
            $setting->file_mapping = $data['mapping'] === null ? null : [
                'header_row' => (int) $data['mapping']['header_row'], 'columns' => $columns, 'signature' => null, 'source' => 'manual', 'manual' => true,
            ];
        }
        $setting->save();
        DeliveryAuditLog::record('closure_settings_updated', 'agency', $agency->id, $before, $this->presentSetting($setting));

        return response()->json(['status' => true, 'message' => 'Configuración guardada.', 'settings' => $this->presentSetting($setting)]);
    }

    // --- Presentación (cada cierre de la lista: Delivery\Closures\ClosureList, que también usa el asistente) ---

    /** El viaje de encomiendas de cada carrera, con los nombres de sus pedidos (solo las que van en uno). */
    private function courierRuns(\Illuminate\Support\Collection $tripIds): array
    {
        return array_map(fn ($run) => ['orders' => array_column($run['orders'], 'name')] + $run, app(CourierRuns::class)->present($tripIds->filter()->all()));
    }

    private function presentRow(AgencyClosureRow $r): array
    {
        $d = $r->discrepancy;
        $route = $r->route;

        return [
            'id' => $r->id,
            'position' => $r->position,
            'raw' => $r->raw_data,
            'external_order_id' => $r->external_order_id,
            'repeat_mark' => $r->repeat_mark,
            'client_name' => $r->client_name,
            'phone' => $r->phone,
            'zone' => $r->zone,
            'row_date' => $r->row_date?->toDateString(),
            'reported_cost' => $r->reported_cost,
            'expected_cost' => $r->expected_cost,
            'approved_cost' => $r->approved_cost,
            'profit_cost' => $r->profit_cost, // con otro monto, lo que carga su pedido
            'match_status' => $r->match_status,
            'match_status_label' => AgencyClosureRow::STATUS_LABEL[$r->match_status] ?? $r->match_status,
            'match_method' => $r->match_method,
            'match_method_label' => $r->match_method ? (AgencyClosureRow::METHOD_LABEL[$r->match_method] ?? $r->match_method) : null,
            'match_note' => $r->match_note,
            'candidate_trip_ids' => $r->candidate_trip_ids ?? [],
            'order' => $r->order ? [
                'id' => $r->order->id, 'name' => $r->order->name,
                'client' => trim(($r->order->client?->first_name ?? '') . ' ' . ($r->order->client?->last_name ?? '')),
                'phone' => $r->order->client?->phone,
                'location' => $r->order->location, // §33: el link del cliente, solo para administración
            ] : null,
            'trip' => $r->trip ? [
                'id' => $r->trip->id, 'date' => $r->trip->trip_date?->toDateString(),
                'type' => AgencyTrip::TYPES[$r->trip->type] ?? $r->trip->type,
                'result' => $r->trip->result ? (AgencyTrip::RESULTS[$r->trip->result] ?? $r->trip->result) : 'En curso',
            ] : null,
            // §33: distancia interna y tarifario aplicado, solo administración
            'route' => $route ? [
                'distance_km' => $route->distance_km,
                'status' => $route->calculation_status,
                'status_label' => \App\Models\OrderDeliveryRoute::STATUS_LABEL[$route->calculation_status] ?? $route->calculation_status,
                'error' => $route->error,
                'tariff_version' => $route->tariff?->version,
                'range' => $route->range?->label(),
                'tariff_date' => $route->tariff_date?->toDateString(),
            ] : null,
            'discrepancy' => $d ? [
                'id' => $d->id,
                'kind' => $d->kind,
                'kind_label' => AgencyClosureDiscrepancy::KIND_LABEL[$d->kind] ?? $d->kind,
                'status' => $d->status,
                'expected_cost' => $d->expected_cost,
                'reported_cost' => $d->reported_cost,
                'difference' => $d->difference,
                'resolution' => $d->resolution,
                'resolution_label' => $d->resolution ? (AgencyClosureDiscrepancy::RESOLUTION_LABEL[$d->resolution] ?? $d->resolution) : null,
                'approved_cost' => $d->approved_cost,
                'reason' => $d->reason,
                'resolved_by' => $d->resolver?->names,
                'resolved_at' => $d->resolved_at?->toDateTimeString(),
                'notes' => $d->notes ?? [],
            ] : null,
        ];
    }

    private function presentSetting(AgencyClosureSetting $s): array
    {
        return [
            'closing_day' => (int) $s->closing_day,
            'closing_time' => $s->timeLabel(),
            'reminder_active' => (bool) $s->reminder_active,
            'tolerance_amount' => (float) $s->tolerance_amount,
            'tolerance_percent' => $s->tolerance_percent !== null ? (float) $s->tolerance_percent : null,
            'review_distance_km' => (float) $s->review_distance_km,
            'mapping' => $s->file_mapping,
        ];
    }

    private function agencies()
    {
        return User::whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->orderBy('names')->get(['id', 'names'])
            ->map(fn ($a) => ['id' => $a->id, 'name' => $a->names]);
    }

    private function isAgency(int $userId): bool
    {
        return User::whereKey($userId)->whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->exists();
    }
}

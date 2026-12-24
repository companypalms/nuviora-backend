<?php

namespace App\Http\Controllers;

use App\Services\Replenishment\PlanApproval;
use App\Services\Replenishment\PlanEvaluator;
use App\Services\Replenishment\PlanMeasure;
use App\Services\Replenishment\PlanReviewer;
use App\Services\Replenishment\PlanRoutePdf;
use App\Services\Replenishment\PlanService;
use App\Services\Replenishment\PurchaseBatches;
use App\Services\Replenishment\SupplierAnswers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reabastecimiento › Plan (Módulo 5 de Fran, entregas 3 y 4). Solo Admin/propietario (§3): el grupo de rutas de Finanzas
 * ya lo exige. "Generar plan" con la cobertura objetivo (§4); cada plan queda guardado (§96). Entrega 4: aprobar el plan
 * (§89–§92), el PDF de ruta del chofer (§112–§120) y la precisión de los planes que ya terminaron (§97–§105).
 */
class ReplenishmentPlanController extends Controller
{
    private const SAID = ['quantity' => 'nullable|integer|min:0|max:100000', 'sizes' => 'nullable|array', 'sizes.*' => 'integer|min:0|max:100000',
        'expected_at' => 'nullable|date_format:Y-m-d|after_or_equal:today', 'hour' => 'nullable|date_format:H:i'];

    private const SAID_MESSAGES = ['expected_at.after_or_equal' => 'El día que llega no puede ser anterior a hoy.', 'hour.date_format' => 'Escribe la hora así: 15:30.'];

    public function __construct(private PlanService $plans)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json(['plans' => $this->plans->history()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['coverage_days' => 'nullable|numeric|min:1|max:90'], [
            'coverage_days.min' => 'La cobertura tiene que ser de al menos 1 día.',
            'coverage_days.max' => 'La cobertura máxima es de 90 días.',
        ]);
        $plan = $this->plans->generate(isset($data['coverage_days']) ? (float) $data['coverage_days'] : null);

        return response()->json(['message' => 'Plan generado.', 'plan' => $plan], 201);
    }

    public function show(int $forecast): JsonResponse
    {
        return response()->json(['plan' => $this->plans->show($forecast)]);
    }

    /** §89: aprobar todo o en parte, con las cantidades, el proveedor, el costo y el origen/destino que el Admin decida */
    /** .209 GET /replenishment/plans/{forecast}/check: si el plan todavía vale y cuánto tiene libre cada origen. */
    public function check(int $forecast, PlanApproval $approval): JsonResponse
    {
        return response()->json($approval->check($forecast));
    }

    public function approve(Request $request, int $forecast, PlanApproval $approval): JsonResponse
    {
        $data = $request->validate([
            'purchases' => 'present|array',
            'purchases.*.id' => 'required|integer',
            'purchases.*.qty' => 'required|integer|min:0|max:100000',
            'purchases.*.supplier_id' => 'nullable|integer',
            'purchases.*.receiving_warehouse_id' => 'nullable|integer',
            'purchases.*.unit_cost_usd' => 'nullable|numeric|min:0',
            'purchases.*.expected_at' => 'nullable|date',
            'transfers' => 'present|array',
            'transfers.*.id' => 'required|integer',
            'transfers.*.qty' => 'required|integer|min:0|max:100000',
            'transfers.*.from_warehouse_id' => 'nullable|integer',
            'transfers.*.to_warehouse_id' => 'nullable|integer',
        ], [
            'purchases.*.qty.min' => 'Las cantidades no pueden ser negativas.',
            'transfers.*.qty.min' => 'Las cantidades no pueden ser negativas.',
        ]);
        $summary = $approval->approve($forecast, $data['purchases'], $data['transfers']);

        return response()->json(['message' => $this->approvedMessage($summary), 'summary' => $summary, 'plan' => $this->plans->show($forecast)]);
    }

    /** .213: recalcular con los cambios del dueño, sin guardar nada */
    public function simulate(Request $request, int $forecast): JsonResponse
    {
        return response()->json(['plan' => $this->plans->simulate($forecast, $this->constraints($request))]);
    }

    /** .213: aprobar la versión del dueño (o el plan tal cual, si no cambió nada) */
    public function approveVersion(Request $request, int $forecast, PlanApproval $approval): JsonResponse
    {
        $summary = $approval->approveVersion($forecast, $this->constraints($request));

        return response()->json(['message' => $this->approvedMessage($summary), 'summary' => $summary, 'plan' => $this->plans->show($summary['forecast_id'])]);
    }

    /** .214: antes de aprobar, la revisión de tu versión del plan: los avisos con números y la IA (solo avisa) */
    public function review(Request $request, int $forecast, PlanReviewer $reviewer): JsonResponse
    {
        return response()->json($reviewer->review($this->plans->simulate($forecast, $this->constraints($request))));
    }

    /** .214: cuánto acierta el pronóstico de cada producto (lo que se mide cada noche) */
    public function accuracy(PlanMeasure $measure): JsonResponse
    {
        return response()->json(['products' => $measure->byProduct(), 'weeks' => PlanMeasure::WEEKS, 'min_days' => PlanMeasure::MIN_DAYS]);
    }

    /** .212: cuántos pedidos a proveedores nacieron */
    private function approvedMessage(array $summary): string
    {
        $n = count($summary['batches'] ?? []);
        $get = count(array_unique(array_column($summary['to_get'] ?? [], 'product_id'))); // .217
        // ajuste del dueño 1 (15/12/2026): cuántos traslados nacen al registrar la compra: uno por producto y destino, como los crea
        // ToGetTransfers (las tallas van juntas), para que diga el mismo número que «Se crearon solos N traslados»
        $build = count(array_unique(array_map(fn ($t) => "{$t['product_id']}|{$t['to']}", $summary['to_build'] ?? [])));

        return 'Plan aprobado.' . ($n ? ' ' . ($n === 1 ? 'Nació 1 pedido a un proveedor: mándalo' : "Nacieron {$n} pedidos a proveedores: mándalos") . ' desde «Pedidos».' : '')
            . ($get ? ' ' . ($get === 1 ? '1 producto sin proveedor quedó' : "{$get} productos sin proveedor quedaron") . ' en «Pedidos» › «Por conseguir».' : '')
            . ($build ? ' ' . ($build === 1 ? 'Su traslado se crea solo' : "Sus {$build} traslados se crean solos") . ' cuando registres la compra.' : '');
    }

    /** .213: lo que cambió el dueño, limpio */
    private function constraints(Request $request): array
    {
        $data = $request->validate([
            'constraints' => 'nullable|array',
            'constraints.purchases' => 'nullable|array',
            'constraints.purchases.*' => 'integer|min:0|max:1000000',
            'constraints.budget' => 'nullable|numeric|min:1|max:100000000',
            'constraints.product_budget' => 'nullable|array',
            'constraints.product_budget.*' => 'numeric|min:1|max:100000000',
            'constraints.fixed_transfers' => 'nullable|array',
            'constraints.fixed_transfers.*' => 'integer|min:1|max:1000000',
            'constraints.forbidden_transfers' => 'nullable|array',
            'constraints.forbidden_transfers.*' => 'string|max:60',
            'constraints.receiving' => 'nullable|array',
            'constraints.receiving.*' => 'integer',
            'constraints.cost' => 'nullable|array',
            'constraints.cost.*' => 'numeric|min:0.01|max:1000000',
            'constraints.supplier' => 'nullable|array',
            'constraints.supplier.*' => 'integer',
        ], ['constraints.budget.min' => 'El tope de dinero tiene que ser de al menos $1.']);
        $c = (array) ($data['constraints'] ?? []);

        return array_filter([
            'purchases' => array_map('intval', (array) ($c['purchases'] ?? [])),
            'budget' => isset($c['budget']) ? (float) $c['budget'] : null,
            'product_budget' => array_map('floatval', (array) ($c['product_budget'] ?? [])),
            'fixed_transfers' => array_map('intval', (array) ($c['fixed_transfers'] ?? [])),
            'forbidden_transfers' => array_values(array_map('strval', (array) ($c['forbidden_transfers'] ?? []))),
            'receiving' => array_map('intval', (array) ($c['receiving'] ?? [])),
            'cost' => array_map('floatval', (array) ($c['cost'] ?? [])),
            'supplier' => array_map('intval', (array) ($c['supplier'] ?? [])),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** §112: el PDF de ruta del chofer, solo de un plan aprobado */
    public function routePdf(int $forecast, PlanRoutePdf $pdf): Response
    {
        $content = $pdf->pdf($forecast);

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="ruta-plan-' . $forecast . '-' . date('Y-m-d') . '.pdf"',
        ]);
    }

    /** §98–§104: la precisión de los planes que ya terminaron su horizonte */
    public function evaluations(PlanEvaluator $evaluator): JsonResponse
    {
        return response()->json(['evaluations' => $evaluator->history(), 'pending' => count($evaluator->due())]);
    }

    /** .212: los pedidos a proveedores (uno por proveedor en cada plan aprobado), con el texto para WhatsApp */
    public function batches(PurchaseBatches $batches, SupplierAnswers $answers): JsonResponse
    {
        return response()->json(['batches' => $batches->list(), 'to_get' => $batches->toGet(), // .217: «Por conseguir»
            // 24/12/2026: el viaje que viene, lo que falta buscar con otro y los proveedores para elegir
            'trip' => $answers->trip(), 'shortages' => $answers->shortages(), 'suppliers' => $answers->suppliers(), 'today' => now()->toDateString()]);
    }

    /** 24/12/2026: «¿Qué te contestó?» de cada producto de un pedido */
    public function answer(Request $request, int $purchase, SupplierAnswers $answers): JsonResponse
    {
        $data = $request->validate(['answer' => 'required|in:all,less,none,silent'] + self::SAID, self::SAID_MESSAGES);

        return response()->json(['message' => $answers->answer($purchase, $data)]);
    }

    /** 24/12/2026: lo que faltó, con otro proveedor */
    public function cover(Request $request, int $shortage, SupplierAnswers $answers): JsonResponse
    {
        $data = $request->validate(['supplier_id' => 'required|integer|exists:suppliers,id', 'unit_cost_usd' => 'required|numeric|min:0.01|max:1000000', 'over_max' => 'sometimes|boolean'] + self::SAID,
            self::SAID_MESSAGES + ['supplier_id.required' => 'Elige el proveedor.', 'unit_cost_usd.required' => 'Escribe cuánto cuesta cada pieza.', 'unit_cost_usd.min' => 'Escribe cuánto cuesta cada pieza.']);

        return response()->json(['message' => $answers->cover($shortage, $data)]);
    }

    public function drop(int $shortage, SupplierAnswers $answers): JsonResponse
    {
        return response()->json(['message' => $answers->drop($shortage)]);
    }

    public function batchConfirmed(int $batch, PurchaseBatches $batches): JsonResponse
    {
        $batches->markConfirmed($batch);

        return response()->json(['message' => 'Anotado: pedido confirmado.']);
    }

    /** .212: el dueño tocó «Mandar por WhatsApp» */
    public function batchSent(int $batch, PurchaseBatches $batches): JsonResponse
    {
        $batches->markSent($batch);

        return response()->json(['message' => 'Anotado: pedido mandado.']);
    }
}

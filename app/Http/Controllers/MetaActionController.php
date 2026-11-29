<?php

namespace App\Http\Controllers;

use App\Models\MetaAnalysis;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Apply\MetaCreate;
use App\Services\Meta\Apply\MetaTurnOff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * `.190` "Aprobar" en las misiones de presupuesto (dueño, 2026-11-29: "si apruebo, entonces directamente modifica en
 * meta"); `.191` también en las que apagan anuncios o campañas y quitan el gasto mínimo; `.192` en revivir y duplicar.
 * Solo el Administrador.
 * - Lo que se va a cambiar de una misión, con lo que hay en Meta ahora (plan), y aprobarlo (store).
 * - Cómo terminaron los cambios de un análisis (index).
 * - El interruptor «Cambiar presupuestos» (settings), en Integraciones › Meta Ads › Conexiones.
 */
class MetaActionController extends Controller
{
    public function __construct(private MetaApply $apply, private MetaTurnOff $turnOff, private MetaCreate $create)
    {
    }

    public function index(Request $request)
    {
        $data = $request->validate(['analysis_id' => 'required|integer']);

        return response()->json(['on' => MetaApply::on(), 'actions' => $this->apply->view(MetaAnalysis::findOrFail($data['analysis_id']))]);
    }

    public function plan(Request $request)
    {
        [$analysis, $key] = $this->mission($request);

        return response()->json($this->service($analysis, $key)->plan($analysis, $key));
    }

    public function store(Request $request)
    {
        [$analysis, $key] = $this->mission($request);
        $action = $this->service($analysis, $key)->approve($analysis, $key, Auth::user());

        return response()->json(['action' => MetaApply::present($action), 'actions' => $this->apply->view($analysis)], 201);
    }

    /**
     * `.191`: las misiones que apagan algo van por MetaTurnOff; las de presupuesto, por MetaApply. `.192`: lo que se crea
     * (revivir, duplicar) llega con la clave + "#create" y va por MetaCreate.
     */
    private function service(MetaAnalysis $analysis, string $key): MetaApply|MetaTurnOff|MetaCreate
    {
        return match (true) {
            str_ends_with($key, MetaCreate::SUFFIX) => $this->create,
            MetaTurnOff::handles($analysis, $key) => $this->turnOff,
            default => $this->apply,
        };
    }

    public function settings(Request $request)
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        MetaApply::setOn((bool) $data['enabled']);

        return response()->json(['on' => MetaApply::on()]);
    }

    /** @return array{0: MetaAnalysis, 1: string} */
    private function mission(Request $request): array
    {
        $data = $request->validate(['analysis_id' => 'required|integer', 'key' => 'required|string|max:120']);

        return [MetaAnalysis::findOrFail($data['analysis_id']), $data['key']];
    }
}

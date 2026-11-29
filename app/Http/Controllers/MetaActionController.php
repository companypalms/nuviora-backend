<?php

namespace App\Http\Controllers;

use App\Models\MetaAnalysis;
use App\Services\Meta\Apply\MetaApply;
use App\Services\Meta\Apply\AdTextWriter;
use App\Services\Meta\Apply\MetaCreate;
use App\Services\Meta\Apply\MetaNewCampaigns;
use App\Services\Meta\Apply\MetaTurnOff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * `.190` "Aprobar" en las misiones de presupuesto (dueño, 2026-11-29: "si apruebo, entonces directamente modifica en
 * meta"); `.191` también en las que apagan anuncios o campañas y quitan el gasto mínimo; `.192` en revivir y duplicar;
 * `.193` en montar las campañas nuevas del testeo (con el texto que propone la IA, adText). Solo el Administrador.
 * - Lo que se va a cambiar de una misión, con lo que hay en Meta ahora (plan), y aprobarlo (store).
 * - Cómo terminaron los cambios de un análisis (index).
 * - El interruptor «Cambiar presupuestos» (settings), en Integraciones › Meta Ads › Conexiones.
 */
class MetaActionController extends Controller
{
    public function __construct(private MetaApply $apply, private MetaTurnOff $turnOff, private MetaCreate $create, private MetaNewCampaigns $campaigns)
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
        $service = $this->service($analysis, $key);

        return response()->json($service instanceof MetaNewCampaigns ? $service->plan($analysis, $key, $this->campaignInput($request)) : $service->plan($analysis, $key));
    }

    public function store(Request $request)
    {
        [$analysis, $key] = $this->mission($request);
        $service = $this->service($analysis, $key);
        $action = $service instanceof MetaNewCampaigns ? $service->approve($analysis, $key, Auth::user(), $this->campaignInput($request))
            : $service->approve($analysis, $key, Auth::user());

        return response()->json(['action' => MetaApply::present($action), 'actions' => $this->apply->view($analysis)], 201);
    }

    /**
     * `.191`: las misiones que apagan algo van por MetaTurnOff; las de presupuesto, por MetaApply. `.192`: lo que se crea
     * (revivir, duplicar) llega con la clave + "#create" y va por MetaCreate.
     */
    private function service(MetaAnalysis $analysis, string $key): MetaApply|MetaTurnOff|MetaCreate|MetaNewCampaigns
    {
        return match (true) {
            str_ends_with($key, MetaNewCampaigns::SUFFIX) => $this->campaigns, // .193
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

    /** `.193`: la IA propone el texto y el título de los anuncios de las campañas nuevas, con la ficha del producto. */
    public function adText(Request $request, AdTextWriter $writer)
    {
        [$analysis, $key] = $this->mission($request);
        $item = collect($analysis->urgent ?? [])->firstWhere('key', MetaNewCampaigns::base($key));
        if (empty($item['new_campaigns']['product_id'])) {
            return response()->json(['message' => 'Esta misión no monta campañas nuevas.'], 422);
        }
        try {
            return response()->json($writer->write((int) $item['new_campaigns']['product_id']));
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** `.193`: lo que eligió el dueño para las campañas nuevas: la cuenta de cada ciudad, el texto, el título y el link. */
    private function campaignInput(Request $request): array
    {
        return $request->validate([
            'accounts' => 'nullable|array', 'accounts.*' => 'integer',
            'title' => 'nullable|string|max:255', 'body' => 'nullable|string|max:' . MetaNewCampaigns::BODY_MAX, 'link' => 'nullable|string|max:1000',
        ]);
    }

    /** @return array{0: MetaAnalysis, 1: string} */
    private function mission(Request $request): array
    {
        $data = $request->validate(['analysis_id' => 'required|integer', 'key' => 'required|string|max:120']);

        return [MetaAnalysis::findOrFail($data['analysis_id']), $data['key']];
    }
}

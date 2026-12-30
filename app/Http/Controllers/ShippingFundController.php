<?php

namespace App\Http\Controllers;

use App\Models\ShippingFund;
use App\Models\ShippingFundTopup;
use App\Services\Finance\ShippingFundExcel;
use App\Services\Finance\ShippingFunds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * El «Fondo de envíos» (dueño, 30/12/2026). Las de /finance/shipping-funds, solo el Admin; las de /shipping-fund, solo la agencia y
 * solo su fondo (la ruta lo exige). Lo que se ve y se guarda lo decide Finance\ShippingFunds.
 */
class ShippingFundController extends Controller
{
    public function __construct(private ShippingFunds $funds)
    {
    }

    // --- El dueño

    /** GET /finance/shipping-funds?limit= */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->funds->forOwner(self::limit($request)));
    }

    /** POST /finance/shipping-funds/topups — «Cargar fondo», con la captura del pago móvil. */
    public function topUp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agency_id' => 'required|integer',
            'financial_account_id' => 'required|integer',
            'amount' => 'required|numeric|min:1|max:999999999',
            'paid_on' => 'required|date_format:Y-m-d',
            'reference' => 'required|string|max:60',
            'photo' => 'required|image|max:10240',
        ], [
            'agency_id.required' => 'Elige la agencia.',
            'financial_account_id.required' => 'Elige de qué cuenta salió.',
            'amount.required' => 'Escribe cuánto mandaste.',
            'amount.numeric' => 'Escribe el monto solo con números.',
            'amount.min' => 'Escribe cuánto mandaste.',
            'amount.max' => 'Ese monto es demasiado grande: revísalo.',
            'paid_on.required' => 'Pon la fecha del pago.',
            'paid_on.date_format' => 'Esa fecha no sirve.',
            'reference.required' => 'Escribe la referencia del pago móvil.',
            'photo.required' => 'Falta la captura del pago móvil.',
            'photo.image' => 'La captura tiene que ser una imagen.',
            'photo.max' => 'La captura pesa demasiado (hasta 10 MB).',
        ]);
        $this->funds->topUp($data, $request->file('photo'), $request->user());

        return response()->json(['message' => 'Fondo cargado. La agencia ya lo ve.'] + $this->funds->forOwner(self::limit($request)));
    }

    /** POST /finance/shipping-funds/topups/{topup}/void */
    public function void(Request $request, ShippingFundTopup $topup): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:300'], ['reason.required' => 'Escribe por qué la anulas.']);
        $this->funds->void($topup, trim($data['reason']), $request->user());

        return response()->json(['message' => 'Carga anulada. El dinero volvió a su cuenta.'] + $this->funds->forOwner(self::limit($request)));
    }

    /** PUT /finance/shipping-funds/{fund} { min_ves } — vacío: lo calcula el sistema. */
    public function update(Request $request, ShippingFund $fund): JsonResponse
    {
        $data = $request->validate(['min_ves' => 'present|nullable|numeric|min:0|max:999999999'], ['min_ves.numeric' => 'Escribe el monto solo con números.']);
        $this->funds->setMinimum($fund, $data['min_ves'] === null ? null : round((float) $data['min_ves'], 2), $request->user());

        return response()->json(['message' => 'Guardado.'] + $this->funds->forOwner(self::limit($request)));
    }

    /** GET /finance/shipping-funds/{fund}/excel */
    public function excel(ShippingFund $fund, ShippingFundExcel $excel)
    {
        return response()->download($excel->export($fund->load('agency:id,names')), ShippingFundExcel::filename($fund), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }

    // --- La agencia

    /** GET /shipping-fund?limit= — null si esa agencia no tiene fondo. */
    public function mine(Request $request): JsonResponse
    {
        return response()->json(['fund' => $this->funds->forAgency((int) $request->user()->id, self::limit($request))]);
    }

    /** POST /shipping-fund/topups/{topup}/answer { received } — «Me llegó» o «No me llegó». */
    public function answer(Request $request, ShippingFundTopup $topup): JsonResponse
    {
        $data = $request->validate(['received' => 'required|boolean']);
        $this->funds->answer($topup, (bool) $data['received'], $request->user());

        return response()->json(['message' => $data['received'] ? 'Gracias. Quedó anotado que te llegó.' : 'Listo. Ya le avisamos al dueño.',
            'fund' => $this->funds->forAgency((int) $request->user()->id, self::limit($request))]);
    }

    /** GET /shipping-fund/topups/{topup}/receipt — la captura de una carga de su fondo. */
    public function receipt(Request $request, ShippingFundTopup $topup)
    {
        $path = $topup->fund->agency_id === (int) $request->user()->id ? $topup->movement?->receipt_path : null;
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'La captura ya no está.');

        return Storage::disk('local')->response($path);
    }

    /** GET /shipping-fund/excel */
    public function myExcel(Request $request, ShippingFundExcel $excel)
    {
        abort_unless(ShippingFunds::ready(), 404);

        return $this->excel(ShippingFund::where('agency_id', $request->user()->id)->firstOrFail(), $excel);
    }

    private static function limit(Request $request): int
    {
        return min(500, max(5, (int) $request->input('limit', 20)));
    }
}

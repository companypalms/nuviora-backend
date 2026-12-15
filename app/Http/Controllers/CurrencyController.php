<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\Finance\ExchangeRates;
use App\Services\Finance\RateChangeNeedsConfirmation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CurrencyController extends Controller
{
    protected function ensureManagerOrAdmin()
    {
        $role = Auth::user()->role?->description;
        if (!in_array($role, ['Admin', 'Gerente', 'Vendedor', 'Agencia'])) {
            abort(403, 'No autorizado');
        }
    }

    public function show()
    {
        $this->ensureManagerOrAdmin();

        $bcv_usd = Currency::where(function ($q) {
            $q->whereHas('status', fn($s) => $s->where('description', 'Activo'))
                ->where('description', 'bcv_usd');
        })->first();
        $bcv_eur = Currency::where(function ($q) {
            $q->whereHas('status', fn($s) => $s->where('description', 'Activo'))
                ->where('description', 'bcv_eur');
        })->first();
        $binance_usd = Currency::where(function ($q) {
            $q->whereHas('status', fn($s) => $s->where('description', 'Activo'))
                ->where('description', 'binance_usd');
        })->first();

        $updatedAt  = $binance_usd->created_at;

        return response()->json([
            'status' => true,
            'data'   => [
                'bcv_usd'      => $bcv_usd !== null ?  $bcv_usd : null,
                'bcv_eur'      => $bcv_eur !== null ?  $bcv_eur : null,
                'binance_usd'  => $binance_usd !== null ?  $binance_usd : null,
                'updated_at'   => $updatedAt, // string o null
                'has_values'   => $bcv_usd !== null || $bcv_eur !== null || $binance_usd !== null,
            ],
        ]);
    }

    public function update(Request $request)
    {
        $this->ensureManagerOrAdmin();

        $data = $request->validate([
            'bcv_usd'     => ['required', 'numeric', 'min:0'],
            'bcv_eur'     => ['required', 'numeric', 'min:0'],
            'binance_usd' => ['required', 'numeric', 'min:0'],
        ]);

        Setting::set('rate_bcv_usd', $data['bcv_usd']);
        Setting::set('rate_bcv_eur', $data['bcv_eur']);
        Setting::set('rate_binance_usd', $data['binance_usd']);
        Setting::set('rate_updated_at', now()->toDateTimeString());

        return response()->json([
            'status'  => true,
            'message' => 'Tasas actualizadas correctamente',
            'data'    => [
                'bcv_usd'     => (float) $data['bcv_usd'],
                'bcv_eur'     => (float) $data['bcv_eur'],
                'binance_usd' => (float) $data['binance_usd'],
                'updated_at'  => now()->toDateTimeString(),
            ],
        ]);
    }
    public function get_last_currency()
    {
        $currency = Currency::whereHas('status', function ($query) {
            $query->where('description', 'Activo');
        })->get();
        return response()->json(['status' => true, 'data' => $currency], 200);
    }

    public function get_latest_currencies()
    {
        $currencies = Currency::all()->orderBy('created_at', 'DESC')->limit(5);
        return response()->json(['status' => true, 'data' => $currencies[0]], 200);
    }

    /**
     * Guarda las tasas del día (la pantalla "Tasa y pagos › Tasa del dólar"). Solo el Admin (por la ruta, desde el paso 5
     * del asistente: antes la API dejaba también a Gerente, Vendedor y Agencia). La lógica está en
     * Services\Finance\ExchangeRates, que comparte con el asistente.
     * Plan «.236» (dinero-5 = n8n-10, dueño 14/12/2026): ninguna tasa en 0 ('La tasa tiene que ser mayor que 0.'); si una cambia
     * más de un 5 %, responde 422 con code big_change y la pregunta de cada una (changes), y se guarda al reenviar con confirm=1
     * («Sí, guardar»).
     */
    public function create(Request $request, ExchangeRates $rates)
    {
        $rate = ['required', 'numeric', 'gt:0'];
        $request->validate([
            'bcv_usd'     => $rate,
            'bcv_eur'     => $rate,
            'binance_usd' => $rate,
            'confirm'     => ['nullable', 'boolean'],
        ], [
            '*.gt' => 'La tasa tiene que ser mayor que 0.',
        ]);
        try {
            $created = $rates->set($request->only(ExchangeRates::KEYS), Auth::id(), $request->boolean('confirm'));
        } catch (RateChangeNeedsConfirmation $e) {
            return response()->json(['status' => false, 'code' => 'big_change', 'message' => $e->getMessage(), 'changes' => $e->changes], 422);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $created], 200);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }
    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Currency $currency)
    {
        //
    }


    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Currency $currency)
    {
        //
    }
}

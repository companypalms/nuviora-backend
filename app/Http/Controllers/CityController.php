<?php

namespace App\Http\Controllers;

use App\Models\City;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CityController extends Controller
{
    public function index()
    {
        // .174: sin la zona "Resto de Venezuela" (solo para los números y Meta Ads: no se opera ahí)
        // .266: qué agencia atiende cada ciudad, solo para Admin, Gerente y Master (ver seesAgency)
        if (!self::seesAgency()) {
            return response()->json(City::operational()->get()->makeHidden('agency_id'));
        }

        return response()->json(City::operational()->with('agency')->get());
    }

    /**
     * .266 (dueño, 17/12/2026: «las agencias no deben poder ver ningún dato de otra agencia con la que nosotros trabajemos»): la
     * agencia de cada ciudad (con su ficha: teléfono, correo, dirección) es para quien administra. A los demás (la agencia, la
     * vendedora, el repartidor) les llega la ciudad sin su agencia: sus pantallas solo usan el nombre («Crear orden»).
     */
    public static function seesAgency(): bool
    {
        return in_array(Auth::user()?->role?->description, ['Admin', 'Gerente', 'Master'], true);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|unique:cities',
            'delivery_cost_usd' => 'required|numeric|min:0',
            'agency_id' => 'nullable|exists:users,id',
        ]);

        $city = City::create($data);
        return response()->json($city->load('agency'));
    }

    public function show(City $city)
    {
        if (!self::seesAgency()) {
            return response()->json($city->makeHidden('agency_id')); // .266
        }

        return response()->json($city->load('agency'));
    }

    public function update(Request $request, City $city)
    {
        $data = $request->validate([
            'name' => 'required|string|unique:cities,name,' . $city->id,
            'delivery_cost_usd' => 'required|numeric|min:0',
            'agency_id' => 'nullable|exists:users,id',
        ]);

        $city->update($data);
        return response()->json($city->load('agency'));
    }

    public function destroy(City $city)
    {
        $city->delete();
        return response()->json(['message' => 'Ciudad eliminada']);
    }
}

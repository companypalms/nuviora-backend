<?php

namespace App\Http\Controllers;

use App\Models\CompanyAccount;
use App\Models\StatementSource;
use App\Services\Calendar\Calendar;
use App\Services\Finance\CashAccounts;
use App\Services\Payments\PaymentAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Tasa y pagos › Cuentas de la empresa. Las reglas y el alta están en Services\Finance\CashAccounts (las comparte con el asistente). */
class CompanyAccountController extends Controller
{
    public function index(PaymentAccounts $payments)
    {
        $accounts = CompanyAccount::with('statementSource')->get();
        // .60: lo que lleva hoy cada cuenta de pago móvil (órdenes y Bs), para ver cómo se reparte. Solo administración
        if (in_array(Auth::user()?->role?->description, ['Admin', 'Gerente', 'Master'], true)) {
            $today = $payments->today();
            // Plan «.236» (dinero-17): y cuántas órdenes abiertas la tienen (en una desactivada, las que hay que pasar a otra)
            $open = $payments->openCounts($accounts->where('method', PaymentAccounts::KIND)->pluck('id')->all());
            foreach ($accounts->where('method', PaymentAccounts::KIND) as $a) {
                $a->setAttribute('today', $today[$a->id] ?? ['orders' => 0, 'bs' => 0.0]);
                $a->setAttribute('open_orders', $open[$a->id] ?? 0);
            }
            // Plan «.236» (datos-2): si ya recibió pagos (entonces no tiene el basurero: solo se apaga)
            $used = array_flip(CompanyAccount::usedIds($accounts->pluck('id')->all()));
            foreach ($accounts as $a) {
                $a->setAttribute('used', isset($used[$a->id]));
            }
        }

        return response()->json($accounts);
    }

    /**
     * Lo que se puede elegir al configurar una cuenta (documento de Fran del 2026-10-06, §2): el método, la moneda y el
     * extracto donde se verifica, uno de los que ya existen o uno nuevo.
     */
    public function options()
    {
        return response()->json([
            'methods' => CompanyAccount::methods(),
            'currencies' => CompanyAccount::CURRENCIES,
            'sources' => StatementSource::orderBy('name')->pluck('name'),
        ]);
    }

    public function store(Request $request, CashAccounts $accounts)
    {
        $validated = $request->validate($accounts->companyRules(true));

        $account = $accounts->createCompanyAccount($validated);

        return response()->json($account->load('statementSource'), 201);
    }

    public function show(CompanyAccount $companyAccount)
    {
        return response()->json($companyAccount->load('statementSource'));
    }

    /**
     * Plan «.236» (dinero-17): la respuesta de una cuenta de pago móvil trae cuántas órdenes abiertas la tienen (al desactivarla,
     * la pantalla ofrece pasarlas a otra cuenta), y «Tu día» se entera si se prendió o se apagó.
     */
    public function update(Request $request, CompanyAccount $companyAccount, CashAccounts $accounts, PaymentAccounts $payments)
    {
        $validated = $request->validate($accounts->companyRules(false));

        $companyAccount->update($accounts->withSource($validated));
        if ($companyAccount->wasChanged('is_active')) {
            rescue(fn () => Calendar::forgetToday(), null, false);
        }
        if ($companyAccount->method === PaymentAccounts::KIND) {
            $companyAccount->setAttribute('open_orders', $payments->openCounts([$companyAccount->id])[$companyAccount->id] ?? 0);
        }

        return response()->json($companyAccount->load('statementSource'));
    }

    /**
     * Plan «.236» (dinero-17, dueño 14/12/2026: «al desactivar una cuenta, botón «Pasar sus órdenes abiertas a otra cuenta»»).
     * Solo el Admin (la ruta: cambiar la cuenta de una orden es suyo, `secciones/dinero` › regla 16). Desde una cuenta de pago
     * móvil desactivada, a otra activa (to) o, sin to, repartidas entre las que reciben órdenes. Las que ya le pagaron a la
     * cuenta se quedan con ella.
     */
    public function moveOpenOrders(Request $request, CompanyAccount $companyAccount, PaymentAccounts $payments)
    {
        $data = $request->validate(['to' => 'nullable|integer|exists:company_accounts,id']);
        if ($companyAccount->method !== PaymentAccounts::KIND || $companyAccount->is_active) {
            return response()->json(['status' => false, 'message' => 'Solo se pasan las órdenes de una cuenta de pago móvil desactivada.'], 422);
        }
        $to = !empty($data['to']) ? CompanyAccount::find($data['to']) : null;
        if ($to && ($to->method !== PaymentAccounts::KIND || !$to->is_active || $to->id === $companyAccount->id)) {
            return response()->json(['status' => false, 'message' => 'Elige una cuenta de pago móvil activa.'], 422);
        }
        if (!$to && $payments->candidates()->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'No hay otra cuenta de pago móvil activa que reciba órdenes: activa una o crea otra.'], 422);
        }

        $result = $payments->moveOpenOrders($companyAccount, $to, Auth::id());
        $moved = count($result['moved']);
        if ($moved === 0) {
            return response()->json(['status' => true, 'moved' => 0, 'kept' => $result['kept'], 'by_account' => [], 'message' => 'No le quedan órdenes abiertas.']);
        }
        $names = CompanyAccount::whereIn('id', array_unique($result['moved']))->pluck('name', 'id');
        $byAccount = collect(array_count_values($result['moved']))
            ->map(fn (int $count, int $id) => ['id' => $id, 'name' => (string) $names[$id], 'count' => $count])
            ->sortBy([['count', 'desc'], ['name', 'asc']])->values()->all();
        $orders = $moved === 1 ? '1 orden' : "{$moved} órdenes";
        $message = count($byAccount) === 1
            ? "Listo: {$orders} " . ($moved === 1 ? 'pasó' : 'pasaron') . " a «{$byAccount[0]['name']}»."
            : "Listo: {$orders} repartidas: " . self::spanishList(array_map(fn ($a) => "{$a['count']} a «{$a['name']}»", $byAccount)) . '.';
        if ($result['kept'] > 0) {
            $message .= $result['kept'] === 1
                ? " 1 ya pagó a «{$companyAccount->name}» y se queda con ella."
                : " {$result['kept']} ya pagaron a «{$companyAccount->name}» y se quedan con ella.";
        }

        return response()->json(['status' => true, 'moved' => $moved, 'kept' => $result['kept'], 'by_account' => $byAccount, 'message' => $message]);
    }

    /** «2 a «C» y 1 a «B»». */
    private static function spanishList(array $items): string
    {
        return count($items) > 1 ? implode(', ', array_slice($items, 0, -1)) . ' y ' . end($items) : (string) ($items[0] ?? '');
    }

    /**
     * Plan «.236» (datos-2, dueño 14/12/2026): solo el Admin (la ruta) y solo una cuenta que nunca se usó. Borrar una que ya
     * recibió pagos les quitaba la cuenta a sus pedidos, comprobantes, conciliaciones y pagos (las llaves con nullOnDelete).
     */
    public function destroy(CompanyAccount $companyAccount)
    {
        if ($companyAccount->isUsed()) {
            return response()->json(['status' => false, 'message' => "«{$companyAccount->name}» ya recibió pagos: no se puede borrar, porque se perdería a qué cuenta pagó cada cliente. Apágala con el interruptor «Activa»."], 422);
        }
        $companyAccount->delete();

        return response()->json(null, 204);
    }
}

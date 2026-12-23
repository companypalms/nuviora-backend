<?php
// app/Http/Controllers/OrderDelivererController.php
namespace App\Http\Controllers;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Models\Status;
use App\Services\Agencies\AgencyRiders;
use App\Services\Orders\CancelledLock;
use App\Services\Orders\OrderLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OrderDelivererController extends Controller
{
    // PUT /orders/{order}/assign-deliverer
    public function assign(Request $request, Order $order)
    {
        return OrderLock::hold((int) $order->id, fn () => $this->assignLocked($request, $order->refresh())); // lo que quedó si esperó
    }

    private function assignLocked(Request $request, Order $order)
    {
        // 🔒 LOCK: No editar si está Entregado (excepto Admin)
        if ($order->status && $order->status->description === 'Entregado' && \Illuminate\Support\Facades\Auth::user()->role?->description !== 'Admin') {
            return response()->json(['status' => false, 'message' => 'No se puede modificar una orden entregada.'], 403);
        }
        // .241 (pedidos-4; el dueño, 15/12/2026, la (b) del cruce): esto pasa el pedido a «Asignado a repartidor», así que en un
        // cancelado solo lo hace el dueño, como desde el menú de estados (Orders\CancelledLock). Antes de guardar nada.
        if ($problem = CancelledLock::problem(Auth::user(), $order, OrderStatus::ASIGNADO_A_REPARTIDOR)) {
            return response()->json(['status' => false, 'message' => $problem], 403);
        }
        // 23/12/2026 (dueño): nada sale mientras la agencia no firme su inventario
        if ($waits = app(\App\Services\Inventory\InventoryPause::class)->blocks($order, OrderStatus::ASIGNADO_A_REPARTIDOR)) {
            return response()->json(['status' => false, 'message' => $waits], 422);
        }

        $request->validate([
            'deliverer_id' => 'required|exists:users,id',
        ]);

        $deliverer = User::findOrFail($request->deliverer_id);

        // Validar rol repartidor
        if ($deliverer->role?->description !== 'Repartidor') {
            return response()->json([
                'status'  => false,
                'message' => 'El usuario seleccionado no es un repartidor válido'
            ], 422);
        }

        if ($deliverer->isDeactivated()) {
            return response()->json(['status' => false, 'message' => "La cuenta de {$deliverer->names} está desactivada: elige otro repartidor."], 422);
        }

        // Un repartidor de una agencia solo lleva órdenes de esa agencia (tarea 6)
        if ($deliverer->agency_id && $order->agency_id && (int) $deliverer->agency_id !== (int) $order->agency_id) {
            return response()->json([
                'status'  => false,
                'message' => 'Ese repartidor trabaja para otra agencia.'
            ], 422);
        }

        // 23/12/2026: con el motorizado asignado ya aparta su pieza; sin stock no sale (como al pasarlo a la agencia). El Admin sí puede
        if ($request->user()?->role?->description !== 'Admin' && !$order->hasStock()) {
            return response()->json(['status' => false, 'message' => 'No hay suficiente stock en el almacén para procesar esta orden.'], 422);
        }

        // Cambiamos status a "Asignado a repartidor"
        $statusId = Status::where('description', 'Asignado a repartidor')->value('id');

        // .224: el motorizado de esa salida es el nombre que mandó el panel o, si no, el repartidor elegido (limpio y como ya
        // existe en la agencia). Con un repartidor de la lista nunca queda vacío.
        $rider = AgencyRiders::clean($request->input('rider_name'));
        if ($rider !== null && ($problem = AgencyRiders::problem($rider)) !== null) { // revisión de la .224: tampoco «x» o «.»
            return response()->json(['status' => false, 'message' => $problem, 'rider_name_required' => true], 422);
        }
        $rider ??= AgencyRiders::clean(mb_substr((string) $deliverer->names, 0, AgencyRiders::MAX));

        $order->deliverer_id = $deliverer->id;
        $order->status_id = $statusId;
        AgencyRiders::apply($order, ['set' => true, 'name' => $rider !== null
            ? app(AgencyRiders::class)->resolve($order->agency_id ? (int) $order->agency_id : null, $rider) : null]);
        $order->save();

        return response()->json([
            'status' => true,
            'message' => 'Repartidor asignado',
            'order'  => $order->load('client', 'agent', 'deliverer', 'status')
        ]);
    }
}

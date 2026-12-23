<?php

// app/Http/Controllers/OrderPostponementController.php
namespace App\Http\Controllers;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\OrderPostponement;
use App\Models\Status;
use App\Services\Orders\OrderLock;
use App\Services\Orders\PostponeRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OrderPostponementController extends Controller
{
    public function store(Request $request, Order $order)
    {
        return OrderLock::hold((int) $order->id, fn () => $this->storeLocked($request, $order->refresh())); // lo que quedó si esperó
    }

    private function storeLocked(Request $request, Order $order)
    {
        // .241 (pedidos-4; dueño, 14/12/2026: «"Postponer Orden" solo desde los estados en que cada rol ya reprograma; a la
        // agencia no le sale; revivir un cancelado solo el Admin»): quién reprograma y desde dónde lo decide PostponeRules (una
        // entregada, solo el Admin; la agencia nunca, como desde la .226; un cancelado, solo el Admin; los demás, con la regla 7).
        // Sin ningún Programado posible se niega antes de mirar la fecha. Un intento negado no deja fila en el historial ni le
        // avisa a n8n: se corta antes de crear la reprogramación y de guardar el pedido.
        $user = Auth::user();
        if (!PostponeRules::allowedTargets($user, $order)) {
            [$message, $code] = PostponeRules::problem($user, $order, OrderStatus::PROGRAMADO_OTRO_DIA);

            return response()->json(['status' => false, 'message' => $message], $code);
        }

        $data = $request->validate([
            'scheduled_for'      => 'required|date',
            'reason'             => 'nullable|string|max:2000',
            'novedad_resolution' => 'nullable|string|max:2000',
        ]);

        // Decidimos el status según el día (simple y útil):
        // - Si es hoy mismo => "Programado para mas tarde"
        // - Si es otro día => "Programado para otro dia"
        $scheduled = \Carbon\Carbon::parse($data['scheduled_for']);
        $statusDesc = PostponeRules::targetFor($scheduled);
        if ($problem = PostponeRules::problem($user, $order, $statusDesc)) {
            return response()->json(['status' => false, 'message' => $problem[0]], $problem[1]);
        }
        $statusId   = Status::where('description', $statusDesc)->value('id');

        // Guardamos historial
        $postponement = OrderPostponement::create([
            'order_id'     => $order->id,
            'user_id'      => Auth::id(),
            'reason'       => $data['reason'] ?? null,
            'scheduled_for' => $data['scheduled_for'],
        ]);

        // Persistimos en la orden (incluye scheduled_for)
        $updateData = [
            'status_id'     => $statusId,
            'scheduled_for' => $data['scheduled_for'],
        ];

        if ($request->filled('novedad_resolution')) {
            $updateData['novedad_resolution'] = $request->novedad_resolution;
        }

        // NOTA: La vendedora mantiene la orden hasta que se cierre la tienda.
        // La desasignación ocurre en el comando de cierre de tienda, no aquí al instante.
        /* 
        if (!$scheduled->isToday()) {
            $updateData['agent_id'] = null;
        } 
        */

        $order->update($updateData);

        // 🔔 Evento Global para actualizar Kanban
        event(new \App\Events\OrderUpdated($order));

        // 🔔 Notificar si es "Programado para mas tarde"
        if ($statusDesc === 'Programado para mas tarde') {
             // Notificar a Admins/Gerentes
             // $admins = \App\Models\User::whereHas('role', function($q){ $q->whereIn('description', ['Admin', 'Gerente']); })->get();
             // foreach ($admins as $admin) {
             //     $admin->notify(new \App\Notifications\OrderScheduledNotification($order, "Orden {$order->number_label} programada para más tarde"));
             // }
        }

        return response()->json([
            'status' => true,
            'message' => 'Orden pospuesta correctamente',
            'order'  => $order->load('client', 'agent', 'status', 'postponements'),
            'postponement' => $postponement,
        ]);
    }
}

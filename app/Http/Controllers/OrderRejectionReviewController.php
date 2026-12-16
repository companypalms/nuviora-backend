<?php

namespace App\Http\Controllers;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderRejectionReview;
use App\Models\Status;
use App\Services\Orders\CancelledLock;
use App\Services\Orders\Rejections;
use App\Support\SchemaCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OrderRejectionReviewController extends Controller
{
    public function approve(Request $request, OrderRejectionReview $review)
    {
        $this->ensureManagerOrAdmin();

        if ($review->status !== 'pending') {
            return response()->json(['status' => false, 'message' => 'Esta solicitud ya no está pendiente'], 422);
        }
        if ($stop = $this->cancelledStop($review, OrderStatus::RECHAZADO)) {
            return $stop;
        }

        $review->status = 'approved';
        $review->response_note = $request->response_note;
        $review->save();

        // Aplicar status "Rechazado". panel-y-reportes-12: con la relación order() (antes faltaba y esto fallaba), y con el motivo
        // y la nota que eligió el Master; si su solicitud no tiene motivo (las de antes), el pedido queda «Sin motivo elegido»
        $statusRechazado = Status::where('description', 'Rechazado')->first();
        $order = $review->order;

        if ($statusRechazado) {
            $order->status_id = $statusRechazado->id;
            $reason = Rejections::reason($review->reason ?? null);
            $note = Rejections::note($review->request_note);
            if (SchemaCheck::hasColumn('orders', 'rejection_reason')) {
                $order->forceFill(['rejection_reason' => $reason, 'rejection_note' => $reason !== null ? $note : null]);
            }
            $order->save();
            OrderActivityLog::create(['order_id' => $order->id, 'user_id' => Auth::id(), 'action' => 'rejected_at_door',
                'description' => Rejections::logLine($reason, $reason !== null ? $note : null), 'properties' => ['reason' => $reason, 'review_id' => $review->id]]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Rechazo aprobado y aplicado ✅',
            'order' => $order->load(['status', 'rejectionReviews']),
        ]);
    }

    public function reject(Request $request, OrderRejectionReview $review)
    {
        $this->ensureManagerOrAdmin();

        if ($review->status !== 'pending') {
            return response()->json(['status' => false, 'message' => 'Esta solicitud ya no está pendiente'], 422);
        }
        if ($stop = $this->cancelledStop($review, 'Confirmado')) {
            return $stop;
        }

        $review->status = 'rejected';
        $review->response_note = $request->response_note;
        $review->save();

        // Si se rechaza el rechazo, ¿a qué estado vuelve?
        // Debería volver a su estado válido anterior, pero quizás solo "Confirmado" o "Nuevo" o "Asignado"?
        // Por simplificación, podríamos no cambiar el estado si ya tenía uno "Por aprobar rechazo".
        // Sin embargo, si está en 'Por aprobar rechazo', y se rechaza esa petición, el orden debería volver a un estado operativo.
        // Asumamos que vuelve a "Confirmado" o lo dejamos en manos del Manager cambiarlo manualmente luego.
        // Pero para UI feedback, mejor regresarlo a algo neutro like "Confirmado" if possible, or force manual change.
        // Si no hacemos nada, se queda en "Por aprobar rechazo" pero con reviewrejected, lo cual es incoinherente.
        
        // Estrategia: Buscar "Confirmado" o dejarlo.
        // Safer: Switch to "Confirmado" default fallback.
        $statusConfirmado = Status::where('description', 'Confirmado')->first();
        $order = $review->order;
        if ($statusConfirmado) {
            $order->status_id = $statusConfirmado->id;
            $order->save();
        }

        return response()->json([
            'status' => true,
            'message' => 'Solicitud de rechazo denegada ❌ Orden vuelve a Confirmado',
            'order' => $order->load(['status', 'rejectionReviews']),
        ]);
    }

    /**
     * .241 (pedidos-4; el dueño, 15/12/2026, la (b) del cruce): aprobar o negar un rechazo mueve el pedido; si mientras tanto se
     * canceló, solo el dueño lo saca de «Cancelado» (Orders\CancelledLock). Se corta antes de tocar la solicitud: sigue pendiente.
     * El pedido se busca por su id (desde panel-y-reportes-12 el modelo también tiene la relación order()).
     */
    private function cancelledStop(OrderRejectionReview $review, string $target)
    {
        $order = Order::find($review->order_id);
        $problem = $order ? CancelledLock::problem(Auth::user(), $order, $target) : null;

        return $problem ? response()->json(['status' => false, 'message' => $problem], 403) : null;
    }

    private function ensureManagerOrAdmin()
    {
        $role = Auth::user()->role?->description;
        if (!in_array($role, ['Gerente', 'Admin'])) {
            abort(403, 'No tienes permiso para realizar esta acción.');
        }
    }
}

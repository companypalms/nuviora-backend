<?php

namespace App\Observers;

use App\Models\OrderRejectionReview;
use App\Models\OrderActivityLog;
use App\Services\Orders\Rejections;

class OrderRejectionReviewObserver
{
    public function created(OrderRejectionReview $review): void
    {
        // panel-y-reportes-12: el motivo de la lista que eligió el Master, y su nota si escribió una
        $reason = Rejections::label($review->reason ?? null);
        OrderActivityLog::create([
            'order_id' => $review->order_id,
            'user_id' => auth()->id(),
            'action' => 'rejection_review_requested',
            'description' => $reason !== null
                ? "Solicitó rechazar la orden. Motivo: {$reason}" . ($review->request_note ? " · Nota: {$review->request_note}" : '')
                : 'Solicitó rechazar la orden. Razón: ' . ($review->request_note ?? 'Sin nota'),
            'properties' => $review->toArray()
        ]);
    }

    public function updated(OrderRejectionReview $review): void
    {
        if ($review->isDirty('status')) {
            $status = $review->status === 'approved' ? 'APROBÓ' : 'RECHAZÓ';
            OrderActivityLog::create([
                'order_id' => $review->order_id,
                'user_id' => auth()->id(),
                'action' => "rejection_review_{$review->status}",
                'description' => "{$status} el rechazo de la orden. Nota: " . ($review->response_note ?? 'Sin nota'),
                'properties' => $review->toArray()
            ]);
        }
    }
}

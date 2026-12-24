<?php

namespace App\Services\Replenishment;

use App\Models\User;
use App\Notifications\CustodyReminderNotification;

/** La campanita del dueño para los avisos de los pedidos. Si falla, el trabajo sigue. */
class OwnerBell
{
    public static function ring(string $title, string $message, string $url): void
    {
        foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->get() as $user) {
            try {
                $user->notify(new CustodyReminderNotification($title, $message, $url));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}

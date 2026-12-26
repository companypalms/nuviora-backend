<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;

/**
 * .241 (pedidos-4; dueño, 14/12/2026: «"Postponer Orden" solo desde los estados en que cada rol ya reprograma; a la agencia no
 * le sale; revivir un cancelado solo el Admin»): quién reprograma un pedido y desde dónde. Reprogramar es «Postponer Orden»
 * (menú «Acciones» del pedido) o elegir uno de los dos «Programado…» en el menú de estados: los dos abren la misma ventana y
 * llaman a POST /orders/{id}/postpone (secciones/pedidos-y-reparto › regla 75).
 *
 * En orden:
 * - una orden entregada, solo el Admin (regla 8; el texto de siempre);
 * - la agencia nunca: reporta una novedad (la .226 ya se lo negaba en el servidor, con su texto);
 * - un pedido cancelado, solo el Admin (CancelledLock: la misma regla y el mismo mensaje que el menú de estados);
 * - Admin, Gerente y Master, desde cualquier otro estado;
 * - un rol sin lista de flujo (config/order_flow.php), sin límite, igual que al cambiar el estado (roles-y-permisos-1);
 * - cambiar solo la hora o el día del mismo Programado, siempre;
 * - si no, solo si la regla 7 (la lista del rol) lo deja pasar de su estado a ese Programado.
 *
 * Un intento negado se corta antes de guardar nada: no deja fila en order_postponements ni en el historial, y n8n no se
 * entera. Un PUT /orders/{id}/status con un «Programado…» llamado directo (el panel nunca lo hace: los dos «Programado…»
 * siempre abren la ventana) también pasa por aquí desde la revisión del 15/12/2026 (OrderController::applyStatus).
 */
final class PostponeRules
{
    public const TARGETS = [OrderStatus::PROGRAMADO_MAS_TARDE, OrderStatus::PROGRAMADO_OTRO_DIA];

    private const SUPER_ROLES = ['Admin', 'Gerente', 'Master'];

    /** El Programado que toca según la fecha: hoy, «Programado para mas tarde»; otro día, «Programado para otro dia». */
    public static function targetFor(Carbon $scheduled): string
    {
        return $scheduled->isToday() ? OrderStatus::PROGRAMADO_MAS_TARDE : OrderStatus::PROGRAMADO_OTRO_DIA;
    }

    /** A qué Programado puede llevar este rol el pedido (vacío: «Postponer Orden» y los dos «Programado…» no le salen). */
    public static function allowedTargets(?User $user, Order $order): array
    {
        return array_values(array_filter(self::TARGETS, fn (string $target) => self::problem($user, $order, $target) === null));
    }

    /**
     * Por qué este rol no puede llevar el pedido a ese Programado: [mensaje, código HTTP], o null si puede.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function problem(?User $user, Order $order, string $target): ?array
    {
        $role = $user?->role?->description;
        $current = self::current($order);

        if ($current === OrderStatus::ENTREGADO && $role !== 'Admin') {
            return ['No se puede modificar una orden entregada.', 403];
        }
        // Revisión de la S1 (15/12/2026, la trampa A3): la agencia no pospone. Si el pedido no se pudo entregar, lo marca en
        // «Novedades», que abre «Por confirmar» aunque no haya marcado la salida. Posponerlo dejaba la pieza sin confirmar.
        if ($role === 'Agencia') {
            return ['La agencia no pospone pedidos: si no se pudo entregar, márcalo en «Novedades».', 403];
        }
        // Un cancelado, solo el dueño, igual que desde el menú de estados (CancelledLock, la (b) del dueño del 15/12/2026). La
        // única excepción (StillWantsReopen) no es reprogramar: es reabrirlo en «Llamado 1», y el mensaje le dice cómo
        if ($message = CancelledLock::problem($user, $order, $target)) {
            return [$message, 403];
        }
        // 26/12/2026 (dueño): en el inventario completo, la novedad que salió espera a que la agencia diga si se entregó
        if ($waits = app(\App\Services\Inventory\DeliveredQuestions::class)->blocks($order, $target, $user)) {
            return [$waits, 422];
        }
        if (in_array($role, self::SUPER_ROLES, true) || self::flowAllows($user, $current, $target)) {
            return null;
        }

        $other = $target === OrderStatus::PROGRAMADO_MAS_TARDE ? OrderStatus::PROGRAMADO_OTRO_DIA : OrderStatus::PROGRAMADO_MAS_TARDE;
        if (self::flowAllows($user, $current, $other)) {
            return [$other === OrderStatus::PROGRAMADO_OTRO_DIA
                ? "Desde «{$current}» solo puedes programarlo para otro día."
                : "Desde «{$current}» solo puedes programarlo para más tarde hoy.", 422];
        }

        return ["Desde «{$current}» no puedes reprogramar este pedido.", 422];
    }

    /** El estado del pedido, como lo ve applyStatus: sin estado cuenta como «Nuevo». */
    private static function current(Order $order): string
    {
        return $order->status?->description ?? OrderStatus::NUEVO;
    }

    /** La regla 7 (o un rol sin lista): las claves se comparan en minúsculas y sin espacios, como el menú de estados. */
    private static function flowAllows(?User $user, string $current, string $target): bool
    {
        if ($current === $target) {
            return true; // solo cambia la hora o el día del mismo Programado
        }
        $role = (string) $user?->role?->description;
        $flow = config("order_flow.{$role}") ?? config('order_flow.' . ucfirst($role)) ?? config('order_flow.' . strtolower($role));
        $transitions = $flow['transitions'] ?? null;
        if (!$transitions) {
            return true; // rol sin lista: sin límite de flujo, como applyStatus
        }
        $normalize = fn (string $s) => strtolower(trim($s));
        foreach ($transitions as $from => $to) {
            if ($normalize($from) === $normalize($current)) {
                return in_array($normalize($target), array_map($normalize, $to), true);
            }
        }

        return false;
    }
}

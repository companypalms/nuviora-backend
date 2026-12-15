<?php

namespace App\Http\Middleware;

use App\Services\AgencyChatGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bloquea a las agencias con demasiados chats internos sin responder.
 *
 * Devuelve 423 (Locked) en todo el sistema EXCEPTO las rutas que la agencia
 * necesita para desbloquearse: el propio chat interno, la validación de sesión
 * y el logout. El frontend interpreta `agency_chat_gate` para mostrar el modal.
 */
class EnforceAgencyChatGate
{
    /** Rutas que la agencia SIEMPRE puede usar (para poder desbloquearse). */
    private const EXEMPT = [
        'api/internal-chat/*',
        // .202: confirmar lo que llegó a la agencia nunca se bloquea (si no, la pieza no se puede vender)
        'api/custody/*',
        // .205: el conteo de la semana tampoco
        'api/stock-counts/*',
        // .225: el aviso de «Novedades» tampoco (dueño: «apenas ellas entran el día de hoy, les aparezca un pop-up»): sale
        // primero aunque tenga chats sin responder, y su «Entendido» siempre queda guardado
        'api/announcements/*',
        'api/user/data',
        'api/logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && !$request->is(...self::EXEMPT) && AgencyChatGate::isAgency($user)) {
            // pedidos-13: la cuenta guardada 10 s (este chequeo corre en cada clic de la agencia)
            $pending = AgencyChatGate::pendingCount($user);

            if ($pending >= AgencyChatGate::threshold()) {
                return response()->json([
                    'message'          => 'Tienes mensajes del chat interno sin responder. Respóndelos para seguir usando el sistema.',
                    'agency_chat_gate' => true,
                    'pending_count'    => $pending,
                    'threshold'        => AgencyChatGate::threshold(),
                    'to_unlock'        => AgencyChatGate::toUnlock($pending),
                ], 423);
            }
        }

        return $next($request);
    }
}

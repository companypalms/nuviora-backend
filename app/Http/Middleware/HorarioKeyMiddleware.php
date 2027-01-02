<?php

namespace App\Http\Middleware;

use App\Services\Calendar\BusyHours;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El código de la app personal del dueño (cabecera X-HORARIO-KEY), que él crea y borra en «Tu día». Solo abre la puerta de sus horas
 * ocupadas: no lee nada de Nuviora ni vale para n8n ni para el espía. Sin código creado, siempre 401.
 */
class HorarioKeyMiddleware
{
    public function __construct(private BusyHours $busy)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->busy->accepts((string) $request->header('X-HORARIO-KEY'))) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La clave del espía de competencia (cabecera X-ESPIA-KEY, variable ESPIA_API_KEY). Solo abre su calculadora: no es la clave
 * de n8n (ApiKeyMiddleware), que puede mandar WhatsApp. Sin clave configurada, siempre 401.
 */
class EspiaKeyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('app.espia_api_key');

        if ($key === '' || !hash_equals($key, (string) $request->header('X-ESPIA-KEY'))) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}

<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // .164: el formulario de la tienda (público, sin sesión): https://api.nuviora.cloud/tienda/...
        then: function () {
            \Illuminate\Support\Facades\Route::middleware('api')->prefix('tienda')->group(base_path('routes/tienda.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Ensure CORS middleware runs first in the global stack
        $middleware->prepend(\Illuminate\Http\Middleware\HandleCors::class);
        $middleware->alias([
            'api_key'      => \App\Http\Middleware\ApiKeyMiddleware::class,
            'espia_key'    => \App\Http\Middleware\EspiaKeyMiddleware::class,
            'horario_key'  => \App\Http\Middleware\HorarioKeyMiddleware::class,
            'agency.gate'  => \App\Http\Middleware\EnforceAgencyChatGate::class,
            'role'         => \App\Http\Middleware\EnsureRole::class,
            'order.access' => \App\Http\Middleware\EnsureOrderAccess::class,
            'limited.roles' => \App\Http\Middleware\RestrictLimitedRoles::class,
        ]);
        // El candado del rider y del operador va antes de buscar los modelos de la ruta: 403 parejo, sin revelar qué ids existen
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\RestrictLimitedRoles::class);
    })
    ->withBroadcasting(
    __DIR__ . '/../routes/channels.php',
    ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withExceptions(function (Exceptions $exceptions): void {
        // Las credenciales de Meta nunca se guardan en la sesión al fallar una validación (Módulo 2 de Fran, §4)
        $exceptions->dontFlash(['access_token', 'app_secret']);

        // Add CORS headers to error responses so the browser can read them
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, Request $request) {
            $origin = $request->headers->get('Origin');
            if ($origin && in_array($origin, config('cors.allowed_origins', []), true)) {
                $response->headers->set('Access-Control-Allow-Origin', $origin);
                $response->headers->set('Access-Control-Allow-Credentials', 'true');
                $response->headers->set('Vary', 'Origin');
            }
            return $response;
        });
    })->create();

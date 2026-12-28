<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Lo que se sabe de las tablas dura lo que dura la petición (o el trabajo de la cola)
        $this->app->scoped(\App\Services\Meta\Queue\SchemaMemo::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Models\Order::observe(\App\Observers\OrderTrackingObserver::class);
        \App\Models\Order::observe(\App\Observers\OrderLogisticsObserver::class);
        // Módulo 3 de Fran: almacén de la orden, ubicación del cliente y ruta con su costo esperado
        \App\Models\Order::observe(\App\Observers\OrderDeliveryObserver::class);
        // Logística propia (Fran, 21/10): la orden entra al centro de su ciudad y su estado logístico la acompaña
        \App\Models\Order::observe(\App\Observers\LogisticsOrderObserver::class);
        // .222: las reglas del estado en cada guardado (la marca «Día anterior» se borra al confirmarse)
        \App\Models\Order::observe(\App\Observers\OrderStateObserver::class);
        // CLIENTE (S4 y S9): «¿Te lo entregaron?» al cancelar o rechazar lo que salió, y «Antes de recibir» al pasar a «En ruta»
        \App\Models\Order::observe(\App\Observers\ClientMessagesObserver::class);
        // Módulo 4 de Fran: la fecha de entrega y la economía de cada orden (order_financials) al día
        \App\Services\Finance\FinanceTriggers::register();
        // .234 (dinero-3, dueño 14/12/2026): cada llamada a OpenAI que vuelve con error o sin conexión se anota, y «Tu día»
        // dice «La IA falló N veces hoy» (las entregas siguen frenadas como eligió el dueño)
        \App\Services\Ai\AiHealth::listen();
        // Paso 6: una cuenta desactivada no entra con ninguna sesión vieja (además, al desactivarla se borran sus sesiones)
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(fn ($token, bool $isValid) => $isValid && $token->tokenable?->deactivated_at === null);
        // .164: los topes del formulario de la tienda (público), por IP. Generosos: en Venezuela muchos teléfonos comparten la IP.
        // .242 (tienda-5): el de la hora sale de «Ajustes» (ip_hour_max, 20 de entrada) y la respuesta la puede leer la
        // tienda (StorefrontController::busy: quien ya pagó no cae a Releasit y cada frenado se cuenta)
        \Illuminate\Support\Facades\RateLimiter::for('tienda-ver', function (\Illuminate\Http\Request $r) {
            $limit = \Illuminate\Cache\RateLimiting\Limit::perMinute(120)->by($r->ip());

            // Contar a cuántas cargas del formulario frena este tope: el cargador o, si ya lo tenía, su configuración (las demás rutas
            // contestan como siempre)
            return $r->is('tienda/productos/*', 'tienda/cargador.js') ? $limit->response(fn (\Illuminate\Http\Request $request, array $headers)
                => \App\Http\Controllers\StorefrontController::loadBusy($request, $headers)) : $limit;
        });
        // El formulario sin terminar (5A): el borrador sale cada 8 segundos mientras escribe y al salir de la página
        \Illuminate\Support\Facades\RateLimiter::for('tienda-borrador', fn (\Illuminate\Http\Request $r) => [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(30)->by('bm' . $r->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perHour(300)->by('bh' . $r->ip()),
        ]);
        // El chat en las landings (paso 2; tienda-21): 10 preguntas por minuto y 100 por hora desde una misma conexión, holgado
        // porque muchos teléfonos comparten la conexión. La ventanita lee la respuesta («Espera un momento») y cada frenado se cuenta
        \Illuminate\Support\Facades\RateLimiter::for('tienda-chat', function (\Illuminate\Http\Request $r) {
            $wait = fn (\Illuminate\Http\Request $request, array $headers) => \App\Http\Controllers\StorefrontChatController::wait($request, $headers);

            return [
                \Illuminate\Cache\RateLimiting\Limit::perMinute(\App\Services\StoreChat\StoreChatRules::IP_PER_MINUTE)->by('cm' . $r->ip())->response($wait),
                \Illuminate\Cache\RateLimiting\Limit::perHour(\App\Services\StoreChat\StoreChatRules::IP_PER_HOUR)->by('ch' . $r->ip())->response($wait),
            ];
        });
        // El formulario en 2 pasos (2A): la revisión antes de pagar (tienda/revisar), una por cada «CONTINUAR AL PAGO». Holgado
        // como los demás (muchos teléfonos comparten la conexión); la respuesta la puede leer la tienda (checkBusy)
        \Illuminate\Support\Facades\RateLimiter::for('tienda-revisar', function (\Illuminate\Http\Request $r) {
            $busy = fn (\Illuminate\Http\Request $request, array $headers) => \App\Http\Controllers\StorefrontController::checkBusy($request, $headers);

            return [
                \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('rm' . $r->ip())->response($busy),
                \Illuminate\Cache\RateLimiting\Limit::perHour(60)->by('rh' . $r->ip())->response($busy),
            ];
        });
        // La foto del comprobante al subirla (tienda/comprobante): cada una le cuesta a la IA. Pasado el tope, la página sigue igual y
        // la foto se mira al enviar el pedido
        \Illuminate\Support\Facades\RateLimiter::for('tienda-comprobante', function (\Illuminate\Http\Request $r) {
            $busy = fn (\Illuminate\Http\Request $request, array $headers) => \App\Http\Controllers\StorefrontController::checkBusy($request, $headers);

            return [
                \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('fm' . $r->ip())->response($busy),
                \Illuminate\Cache\RateLimiting\Limit::perHour(60)->by('fh' . $r->ip())->response($busy),
            ];
        });
        \Illuminate\Support\Facades\RateLimiter::for('tienda-pedidos', function (\Illuminate\Http\Request $r) {
            $busy = fn (\Illuminate\Http\Request $request, array $headers) => \App\Http\Controllers\StorefrontController::busy($request, $headers);
            // Píxel B (D2): el reenvío del mismo pedido (los reintentos de la página con mala señal) tiene su propio tope, holgado:
            // si gastara el de 5 por minuto, la página caería en Releasit con el pedido ya hecho
            if (($again = \App\Http\Controllers\StorefrontController::resendKey($r)) !== null) {
                return [
                    \Illuminate\Cache\RateLimiting\Limit::perMinute(30)->by('rm' . $again)->response($busy),
                    \Illuminate\Cache\RateLimiting\Limit::perHour(120)->by('rh' . $again)->response($busy),
                ];
            }

            return [
                \Illuminate\Cache\RateLimiting\Limit::perMinute(5)->by('m' . $r->ip())->response($busy),
                \Illuminate\Cache\RateLimiting\Limit::perHour(\App\Services\Storefront\StorefrontCatalog::settings()['ip_hour_max'])->by('h' . $r->ip())->response($busy),
            ];
        });
    }
}

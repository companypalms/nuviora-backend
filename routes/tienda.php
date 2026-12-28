<?php

use App\Http\Controllers\StorefrontChatController;
use App\Http\Controllers\StorefrontController;
use Illuminate\Support\Facades\Route;

/*
 * `.164`: lo público de nuestro formulario en la landing de la tienda (https://api.nuviora.cloud/tienda/...). Va fuera de
 * /api para manejar su propio CORS (solo los dominios de la tienda del dueño) y sin sesión ni cookies.
 */
Route::get('cargador.js', [StorefrontController::class, 'loader'])->middleware('throttle:tienda-ver');
Route::get('productos/{shopifyId}', [StorefrontController::class, 'config'])->whereNumber('shopifyId')->middleware('throttle:tienda-ver');
Route::post('pedidos', [StorefrontController::class, 'order'])->middleware('throttle:tienda-pedidos');
Route::post('eventos', [StorefrontController::class, 'events'])->middleware('throttle:tienda-ver');
// El formulario en 2 pasos (2A): antes de mostrarle la cuenta, ¿su pedido entraría? (topes, apagado y stock, sin crear nada)
Route::post('revisar', [StorefrontController::class, 'check'])->middleware('throttle:tienda-revisar');
// La foto del comprobante, al subirla: ¿parece un comprobante de pago?
Route::post('comprobante', [StorefrontController::class, 'photo'])->middleware('throttle:tienda-comprobante');
// .168: la cuenta de pago móvil para pagar por adelantado y las oficinas de MRW y Zoom
Route::get('pago', [StorefrontController::class, 'account'])->middleware('throttle:tienda-ver');
Route::get('oficinas', [StorefrontController::class, 'offices'])->middleware('throttle:tienda-ver');
// El formulario sin terminar (5A): el borrador mientras escribe, sus datos con el código (30 minutos después del botón) y
// «Terminar mi pedido», que lleva a su página
Route::post('borrador', [StorefrontController::class, 'draft'])->middleware('throttle:tienda-borrador');
Route::get('borrador/{codigo}', [StorefrontController::class, 'prefill'])->where('codigo', '[A-Za-z0-9]{6,12}')->middleware('throttle:tienda-ver');
Route::get('volver/{codigo}', [StorefrontController::class, 'back'])->where('codigo', '[A-Za-z0-9]{6,12}')->middleware('throttle:tienda-ver');
// El chat en las landings (paso 2): la ventanita que dibuja el cargador en un iframe (solo dentro de «Direcciones de tu tienda»)
// y la pregunta del cliente, con su tope por conexión (tienda-21)
Route::get('chat', [StorefrontChatController::class, 'window'])->middleware('throttle:tienda-ver');
Route::post('chat', [StorefrontChatController::class, 'ask'])->middleware('throttle:tienda-chat');

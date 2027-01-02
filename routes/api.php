<?php

use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BankController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\CompanyAccountController;
use App\Http\Controllers\CityController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\DelivererStockController;
use App\Http\Controllers\EarningsController;
use App\Http\Controllers\FacebookEventController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\InventoryMovementController;
use App\Http\Controllers\OrderCancellationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderDelivererController;
use App\Http\Controllers\OrderPostponementController;
use App\Http\Controllers\OrderUpdateController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RosterController;
use App\Http\Controllers\SalesGroupController;
use App\Http\Controllers\MyGroupController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ShopifyWebhookController;
use App\Http\Controllers\StatusController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\OrderTrackingComprehensiveController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;


// Login
Route::post('login', [AuthController::class, 'login']);
// La app Nuviora Rider, para descargar sin sesión (la página pública /app de la web)
Route::get('apps/rider/info', [\App\Http\Controllers\RiderAppDownloadController::class, 'info'])->middleware('throttle:60,1');
Route::get('apps/rider', [\App\Http\Controllers\RiderAppDownloadController::class, 'download'])->middleware('throttle:20,1');
Route::post('forgot-password', [\App\Http\Controllers\ForgotPasswordController::class, 'sendResetLinkEmail']);
Route::post('reset-password', [\App\Http\Controllers\ForgotPasswordController::class, 'reset']);

Route::post('order/webhook/{shop_id?}', [ShopifyWebhookController::class, 'handleOrderCreate']);

// 🔒 Comprobantes: sin sesión (se abren como <img> o en otra pestaña), pero solo con un enlace firmado
// que genera el backend al devolver la orden (payment_receipt_url, change_receipt_url, receipts[].url).
Route::get('/orders/{order}/payment-receipt', [OrderController::class, 'getPaymentReceipt'])->name('receipts.order');
// .173: la foto de la guía de una encomienda (link firmado; n8n la manda al cliente)
Route::get('/orders/{order}/courier-guide', [OrderController::class, 'getCourierGuide'])->name('courier.guide');
Route::get('/orders/receipt/{receipt}', [OrderController::class, 'getReceipt'])->name('receipts.show');
Route::get('/orders/{order}/change-receipt', [OrderController::class, 'getChangeReceipt'])->name('receipts.change');
// 🔒 Archivos del chat interno: igual, con el enlace firmado que entrega el chat (12 h)
Route::get('/internal-chat/attachments/{message}', [\App\Http\Controllers\InternalChatController::class, 'attachment'])->name('internal-chat.attachment');
// 🔒 Archivos del chat del asistente (solo los ve el Admin): igual, con el enlace firmado que entrega su chat (12 h)
Route::get('/assistant/attachments/{message}/{file}', [\App\Http\Controllers\AssistantController::class, 'attachment'])
    ->whereNumber(['message', 'file'])->name('assistant.attachment');
// 🔒 .90: los archivos de los creativos en el almacén de la PC de pruebas (en el servidor van directo a R2): subir y ver,
// solo con el enlace firmado que da el sistema
Route::match(['get', 'put'], '/files/local/{file}', [\App\Http\Controllers\FilesController::class, 'local'])->whereNumber('file')->name('files.local');

// --- WhatsApp Webhook (Meta) ---
Route::get('whatsapp/webhook', [WhatsAppWebhookController::class, 'verify']);
Route::post('whatsapp/webhook', [WhatsAppWebhookController::class, 'handle']);

// --- External API for n8n ---
Route::middleware('api_key')->prefix('external/whatsapp')->group(function () {
    Route::get('templates', [\App\Http\Controllers\External\ExternalWhatsAppController::class, 'index']);
    Route::post('send', [\App\Http\Controllers\External\ExternalWhatsAppController::class, 'send']);
    Route::match(['get', 'post'], 'check-window', [\App\Http\Controllers\External\ExternalWhatsAppController::class, 'checkWindow']);
    Route::get('media-library', [\App\Http\Controllers\External\ExternalWhatsAppController::class, 'listMedia']);
    // El formulario sin terminar (5B): lo que n8n pregunta antes de cada mensaje
    Route::get('sin-terminar', [\App\Http\Controllers\External\ExternalWhatsAppController::class, 'abandoned']);
});

// --- La calculadora de precio del espía de competencia: solo totales, solo lectura, con su clave propia ---
Route::get('external/espia/calculadora', \App\Http\Controllers\External\ExternalPriceCalculatorController::class)
    ->middleware(['throttle:10,1,espia', 'espia_key']);

// --- 02/01/2027: la app personal del dueño dice a qué horas ya está ocupado (sin decir con qué), con el código que él crea en «Tu día» ---
Route::put('external/horario', \App\Http\Controllers\External\ExternalBusyHoursController::class)
    ->middleware(['throttle:30,1,horario', 'horario_key']);

// Endpoints (limited.roles: el rider y el operador logístico solo llegan a lo suyo; ver RestrictLimitedRoles)
Route::middleware(['auth:sanctum', 'agency.gate', 'limited.roles'])->group(function () {
    Route::get('/kanban-data', [OrderController::class, 'kanban']);
    // Los viajes de encomiendas a MRW y a Zoom (30/12/2026)
    Route::get('/courier-trips', [\App\Http\Controllers\CourierTripController::class, 'index'])->middleware('role:Agencia,Admin,Gerente,Master');
    Route::post('/courier-trips/leave', [\App\Http\Controllers\CourierTripController::class, 'leave'])->middleware('role:Agencia');
    Route::post('/courier-trips/extra', [\App\Http\Controllers\CourierTripController::class, 'extra'])->middleware('role:Admin');

    /**---------------------
     * CHAT INTERNO POR ORDEN (vendedora <-> agencia)
     * ---------------------**/
    Route::prefix('internal-chat')->group(function () {
        Route::get('/conversations', [\App\Http\Controllers\InternalChatController::class, 'conversations']);
        Route::get('/unread-count', [\App\Http\Controllers\InternalChatController::class, 'unreadCount']);
        Route::get('/gate-status', [\App\Http\Controllers\InternalChatController::class, 'gateStatus']);
        Route::get('/orders/search', [\App\Http\Controllers\InternalChatController::class, 'searchOrders']);
        Route::post('/orders/{order}/open', [\App\Http\Controllers\InternalChatController::class, 'openByOrder']);
        Route::get('/orders/{order}', [\App\Http\Controllers\InternalChatController::class, 'byOrder']); // el hilo dentro de la ficha
        Route::get('/conversations/{conversation}/messages', [\App\Http\Controllers\InternalChatController::class, 'messages']);
        Route::post('/conversations/{conversation}/messages', [\App\Http\Controllers\InternalChatController::class, 'store']);
        Route::post('/conversations/{conversation}/read', [\App\Http\Controllers\InternalChatController::class, 'markRead']);
    });
    /**---------------------
     * USERS
     * ---------------------**/
    // Listar usuarios
    Route::get('users', [AuthController::class, 'get_all_users'])->middleware('role:Admin,Gerente,Master');
    // Crear usuario
    Route::post('users', [AuthController::class, 'store'])->middleware('role:Admin,Gerente,Master');
    // Desactivar y reactivar cuentas (paso 6): solo el Admin
    Route::middleware('role:Admin')->group(function () {
        Route::get('users/{user}/deactivation', [\App\Http\Controllers\UserAccountController::class, 'show'])->whereNumber('user');
        Route::post('users/{user}/deactivate', [\App\Http\Controllers\UserAccountController::class, 'deactivate'])->whereNumber('user');
        Route::post('users/{user}/reactivate', [\App\Http\Controllers\UserAccountController::class, 'reactivate'])->whereNumber('user');
    });
    // .225 «Novedades»: el aviso que sale una sola vez al entrar. Cada persona pregunta y marca solo lo suyo (la sesión dice
    // quién es); qué aviso es para qué rol, en App\Services\Announcements\Announcements
    Route::get('announcements/pending', [\App\Http\Controllers\AnnouncementController::class, 'pending']);
    Route::get('announcements/guides', [\App\Http\Controllers\AnnouncementController::class, 'guides'])
        ->middleware('role:Admin,Agencia,Editor líder,Editor de video'); // la de los editores, la del calendario (del dueño) y la de los viajes (de la agencia)
    Route::post('announcements/{key}/read', [\App\Http\Controllers\AnnouncementController::class, 'read'])->where('key', '[a-z0-9-]{1,64}');
    // Editar datos del usuario
    Route::put('user/{user}', [AuthController::class, 'edit_user_data']);
    // Validar token y obtener datos del usuario logueado
    Route::get('user/data', [AuthController::class, 'get_logged_user_data']);
    
    // Dashboard data
    // Dashboard data
    Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index']);
    
    // 🔥 CLIENT REQUEST: Payment reports by method
    Route::get('/reports/payments-by-method', [\App\Http\Controllers\PaymentReportController::class, 'paymentsByMethod'])->middleware('role:Admin,Gerente,Master');

    // ⏱️ Delivered Orders Hours Report (Admin only, temporary)
    Route::get('/reports/delivered-hours', [\App\Http\Controllers\DeliveredOrdersReportController::class, 'index']);

    // Comprehensive Tracking Report
    // .266: «Seguimiento» es del Admin y del Gerente (App.tsx); el servidor también se lo niega a los demás (a la agencia le daba
    // quién movió sus pedidos, con el nombre de otra agencia)
    Route::get('/reports/tracking-comprehensive', [OrderTrackingComprehensiveController::class, 'index'])->middleware('role:Admin,Gerente');
    Route::get('/reports/tracking-comprehensive/filters', [OrderTrackingComprehensiveController::class, 'getFilters'])->middleware('role:Admin,Gerente');
    Route::get('/reports/tracking-comprehensive/cohort-metrics', [OrderTrackingComprehensiveController::class, 'cohortMetrics'])->middleware('role:Admin,Gerente');

    // ── Fase 6: Valoración de Inventario ─────────────────────────────────────
    Route::get('/reports/inventory-valuation', [\App\Http\Controllers\InventoryValuationController::class, 'valuation']);
    Route::get('/reports/profitability', [\App\Http\Controllers\InventoryValuationController::class, 'profitability']);

    // ── Exportaciones ─────────────────────────────────────────────────────────
    // Órdenes por rango de fechas (?from=YYYY-MM-DD&to=YYYY-MM-DD)
    Route::get('/reports/orders-export', [\App\Http\Controllers\OrdersExportController::class, 'index']);
    // Stock actual con lead times
    Route::get('/reports/stock-export', [\App\Http\Controllers\StockExportController::class, 'stockExport']);
    // Lead times por producto/almacén
    Route::get('/product-warehouse-lead-times', [\App\Http\Controllers\StockExportController::class, 'listLeadTimes']);
    Route::put('/product-warehouse-lead-times', [\App\Http\Controllers\StockExportController::class, 'upsertLeadTime']);

    // Statuses
    Route::get('/statuses', [StatusController::class, 'index']);

    // Cambiar color
    Route::put('user/{user}/change/color', [AuthController::class, 'edit_color']);
    // Cambiar tema
    Route::put('user/{user}/change/theme', [AuthController::class, 'edit_theme']);
    // Cambiar password
    Route::put('user/{user}/change/password', [AuthController::class, 'edit_password']);
    // Registrar agente
    Route::post('register/agent', [AuthController::class, 'register_agent'])->middleware('role:Admin,Gerente,Master');
    // Cerrar sesion
    Route::get('logout', [AuthController::class, 'logout']);
    // Listar agentes
    Route::get('users/agents', [AuthController::class, 'agents']);
    Route::get('users/role/{role}', [AuthController::class, 'usersByRole']);
    // Asignar agente a la orden
    Route::put('orders/{order}/assign-agent', [OrderController::class, 'assignAgent'])->middleware('role:Admin,Gerente,Master');
    Route::put('orders/{order}/assign-agency', [OrderController::class, 'assignAgency'])->middleware('order.access');
    
    // Configuración de Flujo de Ordenes (Reglas de Status)
    Route::get('config/flow', function (\Illuminate\Http\Request $request) {
        $role = $request->user()->role?->description;
        
        // Intentar match con mayúscula, minúscula o exacto
        $flow = config("order_flow.{$role}") 
             ?? config("order_flow." . ucfirst($role)) 
             ?? config("order_flow." . strtolower($role));

        if (!$flow) {
            return response()->json(['transitions' => null, 'debug_role_received' => $role]);
        }

        return response()->json($flow);
    });

    /**---------------------
     * STATUS
     * ---------------------**/
    // Crear status nuevo
    Route::post('status', [StatusController::class, 'create'])->middleware('role:Admin,Master');
    /**---------------------
     * ROLES
     * ---------------------**/
    // Crear rol nuevo
    Route::post('role', [RoleController::class, 'create'])->middleware('role:Admin,Master');
    // Listar roles
    Route::get('roles', [RoleController::class, 'index']);
    // Repartidores: listar lo usan varios roles; crear/editar/eliminar solo Admin (pantalla /deliverers)
    Route::get('/users/deliverers', [AuthController::class, 'deliverers']);       // listar + buscar
    Route::post('/users/deliverers', [AuthController::class, 'storeDeliverer'])->middleware('role:Admin,Master');  // crear
    Route::put('/users/deliverers/{user}', [AuthController::class, 'updateDeliverer'])->middleware('role:Admin,Master'); // editar
    Route::delete('/users/deliverers/{user}', [AuthController::class, 'destroyDeliverer'])->middleware('role:Admin'); // desactivar (paso 6: ya no borra)

    Route::get('/products', [ProductController::class, 'index']);

    // Revisión de la .224 (hallazgo cadenas-7): solo el Admin, el Gerente y el Master (los únicos que ven «Asignar Repartidor»).
    // La agencia o la vendedora llamándola directo se saltaban el flujo y, desde la .224, cambiaban el motorizado anotado.
    Route::put('/orders/{order}/assign-deliverer', [OrderDelivererController::class, 'assign'])->middleware(['order.access', 'role:Admin,Gerente,Master']);

    /**---------------------
     * ORDERS
     * ---------------------**/
    Route::put('/orders/{order}/status', [OrderController::class, 'updateStatus'])->middleware('order.access');
    Route::get('/orders/{order}/available-statuses', [OrderController::class, 'getAvailableStatuses'])->middleware('order.access');
    // panel-y-reportes-12: antes de pedir el motivo, el panel pregunta si el pedido ya salió (la lista de la puerta) y si el Master ya eligió uno
    Route::get('/orders/{order}/door-reasons', [OrderController::class, 'doorReasons'])->middleware('order.access');
    // negocio-3: el historial del cliente de una tarjeta que llega en vivo (vendedora, Admin, Gerente y Master; la agencia no)
    Route::get('/orders/{order}/client-history', [OrderController::class, 'clientHistory'])->middleware('order.access');
    // .149 "Cambiar ciudad o agencia": quién y cuándo lo decide OrderRelocation (la líder igual que el dueño)
    Route::get('/orders/{order}/logistics', [OrderController::class, 'logisticsOptions'])->middleware('order.access');
    Route::put('/orders/{order}/logistics', [OrderController::class, 'updateLogistics'])->middleware('order.access');
    // Auto-asignación masiva de logística
    Route::post('/orders/auto-assign-logistics', [OrderController::class, 'autoAssignAllLogistics']);
    Route::get('/orders/pending-vueltos', [OrderController::class, 'getPendingVueltos']);
    // Vueltos de la agencia con pago mixto: administración los valida (Fran, 2026-10-03)
    Route::get('/orders/change-approvals', [\App\Http\Controllers\OrderChangeApprovalController::class, 'index'])->middleware('role:Admin,Gerente,Master');
    Route::post('/orders/{order}/change-approval', [\App\Http\Controllers\OrderChangeApprovalController::class, 'decide'])->middleware('role:Admin,Gerente,Master');
    Route::get('/orders/lite/counts', [OrderController::class, 'liteCounts']); // Lite Dashboard Counts
    // Ver detalles de la orden
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    // Agregar nota a la orden
    Route::post('/orders/{order}/updates', [OrderUpdateController::class, 'store'])->middleware('order.access');
    // Solicitar cancelación
    Route::post('orders/{order}/cancel', [OrderCancellationController::class, 'store'])->middleware('order.access');
    // Obtener productos de la orden
    Route::get('orders/{id}/products', [OrderController::class, 'getOrderProducts']);
    // Listar ordenes
    Route::get('orders', [OrderController::class, 'index']);
    // Crear orden manualmente
    Route::post('orders', [OrderController::class, 'store']);
    // Historial de actividades (Audit log)
    Route::get('orders/{order}/activities', [OrderController::class, 'getActivityLogs']);
    // Upselling
    Route::get('orders/{order}/upsell-options', [OrderController::class, 'upsellOptions'])->middleware('order.access');
    Route::post('orders/{order}/upsell', [OrderController::class, 'addUpsell'])->middleware('order.access');
    Route::delete('orders/{order}/upsell/{itemId}', [OrderController::class, 'removeUpsell'])->middleware('order.access');
    Route::put('orders/{order}/upsell/{itemId}', [OrderController::class, 'updateProductQuantity'])->middleware('order.access');
    // 🔥 CLIENT REQUEST: Admin can manually edit order total
    Route::put('orders/{order}/total', [OrderController::class, 'updateTotal'])->middleware('order.access');
    // Productos
    Route::get('products', [ProductController::class, 'index']);
    // .153: los grupos de editores que se pueden elegir en un producto (sus líderes)
    Route::get('products/editor-leaders', [ProductController::class, 'editorLeaders'])->middleware('role:Admin,Master');
    Route::get('products/{id}', [ProductController::class, 'show']);
    // Editar el catálogo (precio, costo, fotos): solo administración. Antes cualquier rol podía (análisis de seguridad, 26/10)
    Route::put('products/{id}', [ProductController::class, 'update'])->middleware('role:Admin,Gerente,Master');
    Route::post('products/{id}/gallery', [ProductController::class, 'uploadImage'])->middleware('role:Admin,Gerente,Master');
    Route::delete('products/{id}/gallery/{imageId}', [ProductController::class, 'deleteImage'])->middleware('role:Admin,Gerente,Master');
    // .106: el PDF que recibe el cliente al entregarle el producto (dueño, 2026-11-05)
    Route::get('products/{id}/delivery-pdf', [\App\Http\Controllers\ProductDeliveryPdfController::class, 'show'])->middleware('role:Admin,Master');
    Route::post('products/{id}/delivery-pdf', [\App\Http\Controllers\ProductDeliveryPdfController::class, 'store'])->middleware('role:Admin,Master');
    Route::put('products/{id}/delivery-pdf', [\App\Http\Controllers\ProductDeliveryPdfController::class, 'update'])->middleware('role:Admin,Master');
    Route::delete('products/{id}/delivery-pdf', [\App\Http\Controllers\ProductDeliveryPdfController::class, 'destroy'])->middleware('role:Admin,Master');

    /**---------------------
     * CURRENCY
     * ---------------------**/
    // Crear divisa
    // Route::post('currency', [CurrencyController::class, 'create']);
    // Obtener la ultima divisa
    // Route::get('currency', [CurrencyController::class, 'get_last_currency']);

    /*---------------------
     * CANCELACIONES DE ORDEN
     * ---------------------**/
    // Aprobar / Rechazar
    Route::put('cancellations/{cancellation}/review', [OrderCancellationController::class, 'review'])->middleware('role:Admin,Gerente,Master');
    // Listar cancelaciones
    Route::get('cancellations', [OrderCancellationController::class, 'index'])->middleware('role:Admin,Gerente,Master');

    // Productos 
    Route::get('/products', [ProductController::class, 'index']);

    // Stock
    Route::put('/products/{product}/stock', \App\Http\Controllers\RetiredController::class); // .200: ya no se usa (el stock viejo del producto)
    Route::get('/products/{product}/movements', [StockMovementController::class, 'index']);

    Route::post('facebook/events', [FacebookEventController::class, 'sendEvent']);
    Route::post('shopify/orders/create', [ShopifyWebhookController::class, 'orderCreated']);

    Route::get('/roster/today', [RosterController::class, 'today']); // GET roster actual
    Route::post('/roster/today', [RosterController::class, 'setToday']); // POST lista de agent_ids
    Route::post('/orders/assign-backlog', [AssignmentController::class, 'assignBacklog']);
    // Auto-assign Cities
    Route::post('orders/auto-assign-cities', [App\Http\Controllers\OrderController::class, 'autoAssignCities'])->middleware('role:Admin,Gerente,Master');

    Route::get('/settings/business-hours', [SettingsController::class, 'getBusinessHours']);
    Route::put('/settings/business-hours', [SettingsController::class, 'updateBusinessHours']);

    // ── Módulo 5, entrega 1: stock real y traslados con tránsito (§14, §15, §92, R1, R2) ──
    // Crear y ver traslados: como el traslado de siempre (la agencia, desde su almacén y viendo los suyos)
    Route::get('/inventory-transfers', [\App\Http\Controllers\InventoryTransferController::class, 'index']);
    Route::get('/inventory/stock-status', [\App\Http\Controllers\InventoryStockController::class, 'index'])->middleware('role:Admin,Gerente,Master');
    // .200: solo el Admin crea, saca, recibe o cancela un traslado (el dueño, 05/12/2026: "solo yo")
    Route::middleware('role:Admin')->group(function () {
        Route::post('/inventory-transfers', [\App\Http\Controllers\InventoryTransferController::class, 'store']);
        Route::post('/inventory-transfers/{transfer}/send', [\App\Http\Controllers\InventoryTransferController::class, 'send']);
        Route::post('/inventory-transfers/{transfer}/receive', [\App\Http\Controllers\InventoryTransferController::class, 'receive']);
        Route::post('/inventory-transfers/{transfer}/cancel', [\App\Http\Controllers\InventoryTransferController::class, 'cancel']);
        // .249 (inventario-12): los traslados olvidados, para «Tu día»
        Route::get('/inventory-transfers/forgotten', [\App\Http\Controllers\InventoryTransferController::class, 'forgotten']);
    });

    // ── .295: el viaje del chofer entre ciudades ──
    Route::middleware('role:Chofer')->prefix('driver')->group(function () {
        Route::get('/trip', [\App\Http\Controllers\DriverTripController::class, 'mine']);
        Route::post('/act', [\App\Http\Controllers\DriverTripController::class, 'act']);
        Route::get('/bad-pieces/{piece}/photo', [\App\Http\Controllers\DriverTripController::class, 'badPhoto'])->whereNumber('piece');
    });
    // La mercancía mala, para el dueño (inventario › regla 122)
    Route::middleware('role:Admin')->prefix('bad-pieces')->group(function () {
        Route::get('/', [\App\Http\Controllers\BadPieceController::class, 'index']);
        Route::put('/place', [\App\Http\Controllers\BadPieceController::class, 'setPlace']);
        Route::post('/discard', [\App\Http\Controllers\BadPieceController::class, 'discard']);
        Route::post('/bags', [\App\Http\Controllers\BadPieceController::class, 'addBag']);
        Route::post('/{piece}/remove-bag', [\App\Http\Controllers\BadPieceController::class, 'removeBag'])->whereNumber('piece');
        Route::post('/{piece}/take-over', [\App\Http\Controllers\BadPieceController::class, 'takeOver'])->whereNumber('piece');
        Route::post('/{piece}/decide', [\App\Http\Controllers\BadPieceController::class, 'decide'])->whereNumber('piece');
        Route::post('/trips/{trip}/received', [\App\Http\Controllers\BadPieceController::class, 'received'])->whereNumber('trip');
        Route::get('/{piece}/photo/{who}', [\App\Http\Controllers\BadPieceController::class, 'photo'])->whereNumber('piece')->whereIn('who', ['agency', 'driver']);
        Route::get('/stops/{stop}/photo', [\App\Http\Controllers\BadPieceController::class, 'dropPhoto'])->whereNumber('stop');
    });
    Route::middleware('role:Admin')->prefix('driver-trips')->group(function () {
        Route::get('/', [\App\Http\Controllers\DriverTripController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\DriverTripController::class, 'store']);
        Route::put('/call', [\App\Http\Controllers\DriverTripController::class, 'setCall']);
        Route::post('/{trip}/act', [\App\Http\Controllers\DriverTripController::class, 'actFor'])->whereNumber('trip');
        Route::post('/{trip}/cancel', [\App\Http\Controllers\DriverTripController::class, 'cancel'])->whereNumber('trip');
    });
    // La agencia que entrega contesta «El chofer dice que se llevó… ¿Es así?»
    Route::middleware('role:Agencia')->group(function () {
        Route::get('/custody/pickups', [\App\Http\Controllers\DriverTripController::class, 'questions']);
        Route::post('/custody/pickups/{stop}/answer', [\App\Http\Controllers\DriverTripController::class, 'answer'])->whereNumber('stop');
        // Una pieza mala: el chofer dice que está buena, o que no se la dieron
        Route::get('/custody/bad-pieces', [\App\Http\Controllers\DriverTripController::class, 'badQuestions']);
        Route::post('/custody/bad-pieces/{piece}/answer', [\App\Http\Controllers\DriverTripController::class, 'badAnswer'])->whereNumber('piece');
        Route::get('/custody/bad-pieces/{piece}/photo/{who}', [\App\Http\Controllers\DriverTripController::class, 'badQuestionPhoto'])->whereNumber('piece')->whereIn('who', ['agency', 'driver']);
    });

    // ── Reparto de órdenes por grupos (fase 4) ────────────────────────────────
    Route::middleware('role:Admin,Gerente,Master')->group(function () {
        Route::get('/assignment/overview',          [AssignmentController::class, 'overview']);
        Route::post('/assignment/reset',            [AssignmentController::class, 'reset']);
        Route::get('/assignment/reassign/preview',  [AssignmentController::class, 'reassignPreview']);
        Route::post('/assignment/reassign',         [AssignmentController::class, 'reassign']);
    });
    // Grupos, % y máximos: solo el Admin (Fran, segunda ronda §2)
    Route::middleware('role:Admin,Master')->group(function () {
        Route::get('/sales-groups',                        [SalesGroupController::class, 'index']);
        Route::post('/sales-groups',                       [SalesGroupController::class, 'store']);
        Route::put('/sales-groups/{salesGroup}',           [SalesGroupController::class, 'update']);
        Route::delete('/sales-groups/{salesGroup}',        [SalesGroupController::class, 'destroy']);
        Route::put('/sales-groups/{salesGroup}/members',   [SalesGroupController::class, 'members']);
        Route::put('/sales-groups/{salesGroup}/weights',   [SalesGroupController::class, 'weights']);
        Route::get('/sales-groups/notes',                  [SalesGroupController::class, 'notes']);
        Route::put('/assignment/sellers/{user}',           [AssignmentController::class, 'updateSeller']);
    });
    // "Mi grupo" de la Líder: el controlador comprueba que lidera un grupo activo y limita todo a ese grupo.
    Route::prefix('my-group')->group(function () {
        Route::get('/',                  [MyGroupController::class, 'show']);
        Route::get('/metrics',           [MyGroupController::class, 'metrics']);
        Route::get('/agencies',          [MyGroupController::class, 'agencies']);
        Route::get('/notes',             [MyGroupController::class, 'notes']);
        Route::post('/notes',            [MyGroupController::class, 'storeNote']);
        Route::get('/report',            [MyGroupController::class, 'report']);
        Route::put('/report',            [MyGroupController::class, 'saveReport']);
        Route::get('/meetings',          [MyGroupController::class, 'meetings']);
        Route::post('/meetings',         [MyGroupController::class, 'storeMeeting']);
        Route::get('/meetings/{meeting}/file', [MyGroupController::class, 'meetingFile']);
        Route::delete('/meetings/{meeting}',   [MyGroupController::class, 'destroyMeeting']);
        Route::put('/weights',           [MyGroupController::class, 'weights']);
        Route::put('/roster',            [MyGroupController::class, 'roster']);
        Route::get('/reassign/preview',  [MyGroupController::class, 'reassignPreview']);
        Route::post('/reassign',         [MyGroupController::class, 'reassign']);
        Route::put('/orders/{order}/agent', [MyGroupController::class, 'moveOrder']); // un pedido suelto (H4)
    });
    Route::put('/settings/strategy',             [SettingsController::class, 'updateStrategy']);
    Route::get('/business/today', [BusinessController::class, 'status']); // estado actual
    Route::get('/business/status', [BusinessController::class, 'status']); // estado actual
    Route::post('/business/open',   [BusinessController::class, 'open']);   // abrir jornada (ahora)
    Route::post('/business/close',  [BusinessController::class, 'close']);  // cerrar jornada (ahora)
    Route::get('/business/close-preview', [BusinessController::class, 'closePreview']); // pedidos-8: qué haría el cierre (Admin y Gerente)
    Route::post('/business/reopen', [BusinessController::class, 'reopen']); // pedidos-8: «Reabrir jornada» (solo el Admin)
    Route::get('/inventory', [InventoryController::class, 'index']);
    Route::get('/inventory/by-city', [\App\Http\Controllers\CityStockController::class, 'index']); // por ciudad, sin agencias (Fran 30-sep)
    Route::put('/inventory/{product}/adjust', \App\Http\Controllers\RetiredController::class); // .200: ya no se usa
    Route::post('/inventory/defective/resolve', [\App\Http\Controllers\DefectiveStockController::class, 'resolve'])->middleware('role:Admin'); // piezas defectuosas: vuelven a la venta o se dan de baja (Fran 2-oct); .200: solo el Admin
    Route::post('/inventory/defective/intake', [\App\Http\Controllers\DefectiveStockController::class, 'intake'])->middleware('role:Admin'); // dañada o perdida: pasa a revisión (Módulo 4, R8); .200: solo el Admin
    // .202 Por devolver: la columna del Kanban y la ventana del día siguiente de la agencia; «Piezas en la calle» del dueño
    Route::middleware('role:Admin,Agencia')->group(function () {
        Route::get('/custody/agency', [\App\Http\Controllers\CustodyController::class, 'agency']);
        Route::get('/custody/morning', [\App\Http\Controllers\CustodyController::class, 'morning']);
        // .224: la barra fija de la agencia («Pedro no ha devuelto 2 piezas…» y lo que sigue con el motorizado después del cierre)
        Route::get('/custody/rider-bar', [\App\Http\Controllers\CustodyController::class, 'riderBar']);
        Route::post('/custody/arrive', [\App\Http\Controllers\CustodyController::class, 'arrive']);
        Route::post('/custody/undo', [\App\Http\Controllers\CustodyController::class, 'undo']);
        // Revisión de la .224: «Sí, ya la trajo» (la pieza que el pedido volvió a usar sin que la agencia la confirmara)
        Route::post('/custody/owed', [\App\Http\Controllers\CustodyController::class, 'owed']);
        // S1: «Nunca salió: está en el estante» (la novedad marcada sin salir a la calle)
        Route::post('/custody/never-left', [\App\Http\Controllers\CustodyController::class, 'neverLeft']);
        Route::post('/custody/answer', [\App\Http\Controllers\CustodyController::class, 'answer']);
        // P1S2 (S2): la foto de la pieza que llegó dañada (o de la pieza de un cambio), antes de confirmarla
        // Revisión de la P1S2 (trampa 5): hasta 20 fotos por minuto (una agencia no llena el disco ni el historial)
        Route::post('/custody/cases/{case}/photo', [\App\Http\Controllers\CustodyController::class, 'photo'])->middleware('throttle:20,1');
        // .204: lo que llega a la agencia se cuenta y se firma
        Route::get('/custody/receipts', [\App\Http\Controllers\CustodyController::class, 'receipts']);
        Route::post('/custody/receipts/count', [\App\Http\Controllers\CustodyController::class, 'count']);
        // S10: la pregunta de un número («¿Cuántas Wake Easy tienes ahora en el estante?»), solo la agencia de la pregunta
        Route::post('/custody/shelf-checks/{check}/answer', [\App\Http\Controllers\CustodyController::class, 'shelfCheckAnswer']);
        // .206: el justificante y los descuentos (la agencia ve los suyos)
        Route::get('/custody/cases/{case}/statement', [\App\Http\Controllers\CustodyController::class, 'statement']);
        Route::get('/custody/charges', [\App\Http\Controllers\CustodyController::class, 'charges']);
        // .205: el conteo firmado de la agencia
        Route::get('/stock-counts/agency', [\App\Http\Controllers\StockCountController::class, 'agency']);
        Route::get('/stock-counts/ready', [\App\Http\Controllers\StockCountController::class, 'ready']); // 25/12/2026: lo que falta para recibir órdenes
        Route::get('/stock-counts/ready/amounts', [\App\Http\Controllers\StockCountController::class, 'readyAmounts']);
        Route::post('/stock-counts/ready/answer', [\App\Http\Controllers\StockCountController::class, 'readyAnswer']); // 26/12/2026: ¿cambió algo?
        Route::post('/stock-counts/ready/orders/{order}', [\App\Http\Controllers\StockCountController::class, 'readyOrder']); // ¿se lo entregaron al cliente?
        Route::post('/stock-counts/{count}/submit', [\App\Http\Controllers\StockCountController::class, 'submit']);
        Route::post('/stock-counts/{count}/start', [\App\Http\Controllers\StockCountController::class, 'start']); // .207
    });
    // CLIENTE (S4 + S5 + S9): «¿Te lo entregaron?», la venta no reportada y «Antes de recibir». La líder ve sus alarmas en el
    // Kanban (el controlador revisa que sea líder); el dueño, los interruptores y lo que decide; el pedido, lo que contestó el
    // cliente (nunca la agencia)
    Route::get('/delivery-checks/leader', [\App\Http\Controllers\ClientMessagesController::class, 'leader'])->middleware('role:Admin,Gerente,Master,Vendedor');
    Route::post('/delivery-checks/{check}/leader-done', [\App\Http\Controllers\ClientMessagesController::class, 'leaderDone'])->middleware('role:Admin,Gerente,Master,Vendedor');
    Route::get('/orders/{order}/client-messages', [\App\Http\Controllers\ClientMessagesController::class, 'forOrder'])->middleware('order.access');
    Route::middleware('role:Admin')->group(function () {
        Route::get('/clients/switches', [\App\Http\Controllers\ClientMessagesController::class, 'switches']);
        Route::post('/clients/switches', [\App\Http\Controllers\ClientMessagesController::class, 'toggle']);
        Route::get('/delivery-checks/owner', [\App\Http\Controllers\ClientMessagesController::class, 'owner']);
        Route::post('/delivery-checks/{check}/decide', [\App\Http\Controllers\ClientMessagesController::class, 'decide']);
        Route::post('/agency-holds/{charge}/release', [\App\Http\Controllers\ClientMessagesController::class, 'release']);
    });
    // La IA como primera línea, etapa B («Confirmar con el botón», dueño 15/12/2026): la pantalla «Atención automática», solo el
    // dueño. El interruptor nace apagado; cada cambio queda en la auditoría
    Route::middleware('role:Admin')->group(function () {
        Route::get('/attention/confirm', [\App\Http\Controllers\AutoAttentionController::class, 'show']);
        Route::post('/attention/confirm/switch', [\App\Http\Controllers\AutoAttentionController::class, 'toggle']);
        Route::post('/attention/confirm/products', [\App\Http\Controllers\AutoAttentionController::class, 'products']);
        Route::post('/attention/confirm/recheck', [\App\Http\Controllers\AutoAttentionController::class, 'recheck']);
    });
    // .224: los motorizados que la agencia ya usó, para el cuadro «¿Qué motorizado lo lleva?» (la agencia, solo los suyos). S6:
    // con la lista «Mis motorizados» (solo el nombre) y, S7, lo que frena a cada uno
    Route::get('/custody/riders', [\App\Http\Controllers\AgencyRiderController::class, 'index'])->middleware('role:Admin,Gerente,Master,Agencia');
    // S6 y S7: la agencia administra su lista y pide permiso por un motorizado frenado (solo los suyos)
    Route::middleware('role:Agencia')->group(function () {
        Route::post('/custody/riders', [\App\Http\Controllers\AgencyRiderController::class, 'store']);
        Route::put('/custody/riders/{rider}', [\App\Http\Controllers\AgencyRiderController::class, 'update'])->whereNumber('rider');
        Route::delete('/custody/riders/{rider}', [\App\Http\Controllers\AgencyRiderController::class, 'destroy'])->whereNumber('rider');
        Route::post('/custody/riders/{rider}/ask', [\App\Http\Controllers\AgencyRiderController::class, 'ask'])->whereNumber('rider');
    });
    Route::middleware('role:Admin')->group(function () {
        // S6 y S7: los motorizados (frenados, dudosos, «Dejar salir hoy», el freno)
        Route::get('/custody/riders/overview', [\App\Http\Controllers\AgencyRiderController::class, 'overview']);
        Route::post('/custody/riders/brake', [\App\Http\Controllers\AgencyRiderController::class, 'brake']);
        Route::post('/custody/riders/list', [\App\Http\Controllers\AgencyRiderController::class, 'listSwitch']); // revisión de la S7: «Anotar al motorizado nuevo en la lista»
        Route::post('/custody/riders/{rider}/pass', [\App\Http\Controllers\AgencyRiderController::class, 'pass'])->whereNumber('rider');
        Route::post('/custody/riders/{rider}/reviewed', [\App\Http\Controllers\AgencyRiderController::class, 'reviewed'])->whereNumber('rider');
        Route::get('/custody/overview', [\App\Http\Controllers\CustodyController::class, 'overview']);
        Route::post('/custody/switch', [\App\Http\Controllers\CustodyController::class, 'toggle']); // .218: el interruptor de «Por devolver»
        Route::post('/custody/receipts/switch', [\App\Http\Controllers\CustodyController::class, 'receiptsSwitch']); // S10: la recepción a ciegas, agencia por agencia
        Route::get('/custody/cases/{case}', [\App\Http\Controllers\CustodyController::class, 'show']);
        Route::post('/custody/cases/{case}/decide', [\App\Http\Controllers\CustodyController::class, 'decide']);
        Route::get('/custody/cases/{case}/photo', [\App\Http\Controllers\CustodyController::class, 'showPhoto']); // P1S2 (S2): la foto, solo el dueño
        Route::post('/custody/cases/{case}/swap', [\App\Http\Controllers\CustodyController::class, 'swap']);
        Route::post('/custody/charges/{charge}/cancel', [\App\Http\Controllers\CustodyController::class, 'cancelCharge']);
        // .205: «Conteos de las agencias»
        Route::get('/stock-counts/overview', [\App\Http\Controllers\StockCountController::class, 'overview']);
        Route::post('/stock-counts/ready/{agency}/allow', [\App\Http\Controllers\StockCountController::class, 'allow'])->whereNumber('agency');
        Route::get('/stock-counts/products', [\App\Http\Controllers\StockCountController::class, 'products']);
        Route::post('/stock-counts/spot', [\App\Http\Controllers\StockCountController::class, 'spot']);
        Route::post('/stock-counts/owner-entry', [\App\Http\Controllers\StockCountController::class, 'ownerEntry']);
        Route::post('/stock-counts/verify', [\App\Http\Controllers\StockCountController::class, 'verify']);
        Route::post('/stock-counts/{count}/accept', [\App\Http\Controllers\StockCountController::class, 'accept']);
        Route::post('/stock-counts/{count}/reopen', [\App\Http\Controllers\StockCountController::class, 'reopen']);
        // .207: el vigilante del inventario
        Route::get('/inventory-watch', [\App\Http\Controllers\InventoryWatchController::class, 'index']);
        Route::post('/inventory-watch/alerts/{id}/decide', [\App\Http\Controllers\InventoryWatchController::class, 'decide']);
        Route::post('/inventory-watch/toggle', [\App\Http\Controllers\InventoryWatchController::class, 'toggle']);
        // S8: las alarmas de robo, con su propio interruptor (sin el punto cero)
        Route::get('/inventory-watch/alarms', [\App\Http\Controllers\InventoryWatchController::class, 'alarms']);
        Route::post('/inventory-watch/alarms', [\App\Http\Controllers\InventoryWatchController::class, 'setAlarms']);
        // .208: el conteo sorpresa (lo aprueba el dueño)
        Route::post('/inventory-watch/proposals/{id}/approve', [\App\Http\Controllers\InventoryWatchController::class, 'approve']);
        Route::post('/inventory-watch/proposals/{id}/dismiss', [\App\Http\Controllers\InventoryWatchController::class, 'dismiss']);
    });

    Route::get('/deliverer/stock/today', [DelivererStockController::class, 'mineToday']); // para repartidor
    Route::post('/deliverer/stock/assign', \App\Http\Controllers\RetiredController::class); // .200: «Stock repartidores» ya no se usa
    Route::post('/deliverer/stock/return', \App\Http\Controllers\RetiredController::class);

    // Productos
    Route::get('/inventory/products', [ProductController::class, 'index']);
    Route::post('/inventory/products', [ProductController::class, 'store'])->middleware('role:Admin,Gerente,Master');
    Route::put('/inventory/products/{id}', [ProductController::class, 'update'])->middleware('role:Admin,Gerente,Master');
    // Variantes (tallas, colores) de cada producto (tarea 4)
    Route::get('/products/{product}/variants', [\App\Http\Controllers\ProductVariantController::class, 'index']);
    Route::post('/products/{product}/variants', [\App\Http\Controllers\ProductVariantController::class, 'store'])->middleware('role:Admin,Gerente,Master');
    Route::put('/product-variants/{variant}', [\App\Http\Controllers\ProductVariantController::class, 'update'])->middleware('role:Admin,Gerente,Master');
    Route::delete('/product-variants/{variant}', [\App\Http\Controllers\ProductVariantController::class, 'destroy'])->middleware('role:Admin,Gerente,Master');

    // Movimientos de stock
    Route::get('/stock/movements', [StockMovementController::class, 'index']); // opcional: filtro por fechas/sku
    Route::post('/stock/adjust', \App\Http\Controllers\RetiredController::class); // .200: el sistema viejo de movimientos ya no se usa
    Route::post('/stock/movements', \App\Http\Controllers\RetiredController::class);
    Route::get('/inventory', [InventoryController::class, 'index']);      // Admin / Gerente
    Route::get('/inventory/my', [InventoryController::class, 'myStock']); // Repartidor

    // ─── SCM: Supply Chain Management ─────────────────────────────────────────
    Route::prefix('scm')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\StockCoverageController::class, 'dashboard']); // .214: el número único de días de stock
        Route::put('/inventory/{id}', \App\Http\Controllers\RetiredController::class); // .200: cambiaba lo reservado, en revisión o bloqueado sin historial
        Route::put('/products/{id}', \App\Http\Controllers\RetiredController::class); // .214: el motor viejo (SupplyChainEngine) se quitó
    });
    Route::get('/deliverer/stock/today', [DelivererStockController::class, 'mineToday']);
    Route::post('/deliverer/stock/open', \App\Http\Controllers\RetiredController::class); // .200: ya no se usa

    // ─── FASE 5: Proveedores y Órdenes de Compra ──────────────────────────────
    Route::apiResource('suppliers', \App\Http\Controllers\SupplierController::class);

    Route::prefix('purchase-orders')->group(function () {
        Route::get('/',              [\App\Http\Controllers\PurchaseOrderController::class, 'index']);
        // .200: las órdenes de compra viejas ya no se crean ni se reciben (sumaban stock sin compra, sin costo y sin deuda)
        Route::post('/',             \App\Http\Controllers\RetiredController::class);
        Route::get('/{id}',          [\App\Http\Controllers\PurchaseOrderController::class, 'show']);
        Route::put('/{id}',          \App\Http\Controllers\RetiredController::class);
        Route::post('/{id}/status',  \App\Http\Controllers\RetiredController::class);
        Route::post('/{id}/receive', \App\Http\Controllers\RetiredController::class);
        Route::post('/{id}/cancel',  \App\Http\Controllers\RetiredController::class);
    });

    Route::post('/deliverer/stock/add-items', \App\Http\Controllers\RetiredController::class); // .200: «Stock repartidores» ya no se usa
    Route::post('/deliverer/stock/deliver', \App\Http\Controllers\RetiredController::class);
    Route::post('/deliverer/stock/close', \App\Http\Controllers\RetiredController::class);

    // Gerente/Admin (ver por repartidor / fecha)
    Route::get('/deliverer/stock', [DelivererStockController::class, 'index']); // ?date=YYYY-MM-DD&deliverer_id=...

    Route::get('/deliverer/stock/own', [DelivererStockController::class, 'myStock']);            // resumen por producto
    Route::post('/deliverer/stock/assign', \App\Http\Controllers\RetiredController::class); // .200: ya no se usa
    Route::post('/deliverer/stock/return', \App\Http\Controllers\RetiredController::class);
    Route::get('/deliverer/stock/movements', [DelivererStockController::class, 'myMovements']);

    Route::get('/earnings/summary', [EarningsController::class, 'summary']);
    Route::get('/earnings/me', [EarningsController::class, 'me']);

    // Ver stock de un repartidor (admin/gerente o el repartidor mismo)
    Route::get('/deliverers/{id}/stock', [DelivererStockController::class, 'show']);

    // .200: pasar stock a un repartidor y de vuelta, al momento y sin «En tránsito», ya no se usa
    Route::post('/deliverers/{id}/stock/assign', \App\Http\Controllers\RetiredController::class);
    Route::post('/deliverers/{id}/stock/return', \App\Http\Controllers\RetiredController::class);

    Route::put('/orders/{order}/payment', [OrderController::class, 'updatePayment'])->middleware('order.access');
    Route::put('/orders/{order}/payment-account', [OrderController::class, 'updatePaymentAccount'])->middleware('role:Admin');
    Route::put('/orders/{order}/change', [OrderController::class, 'updateChange'])->middleware('order.access');
    Route::get('/order/{order}/products', [OrderController::class, 'getOrderProducts']);
    Route::put('/orders/{order}/location', [OrderController::class, 'addLocation'])->middleware('order.access');
    Route::put('/orders/{order}/courier', [OrderController::class, 'updateCourier'])->middleware('order.access');
    Route::post('/orders/{order}/courier-guide', [OrderController::class, 'uploadCourierGuide'])->middleware('order.access');
    // Bancos: cualquiera los lista (vueltos/pagos); solo supervisión los edita
    Route::apiResource('banks', BankController::class)->only(['index', 'show']);
    Route::apiResource('banks', BankController::class)->except(['index', 'show'])->middleware('role:Admin,Gerente,Master');

    Route::post('/orders/{order}/payment-receipt', [OrderController::class, 'uploadPaymentReceipt'])->middleware('order.access');
    Route::delete('/orders/{order}/payment-receipt/{receiptId}', [OrderController::class, 'deletePaymentReceipt'])->middleware('order.access');
    // Revisión de comprobantes con IA (Fran, 2026-10-03)
    Route::get('/orders/{order}/receipt-checks', [\App\Http\Controllers\ReceiptCheckController::class, 'forOrder'])->middleware('order.access');
    Route::post('/orders/{order}/receipt-checks/{check}/retry', [\App\Http\Controllers\ReceiptCheckController::class, 'retry'])->middleware('order.access');
    Route::post('/orders/{order}/receipt-checks/{check}/approve', [\App\Http\Controllers\ReceiptCheckController::class, 'approve'])->middleware('role:Admin,Gerente,Master');
    Route::get('/receipt-checks', [\App\Http\Controllers\ReceiptCheckController::class, 'index'])->middleware('role:Admin,Gerente,Master');
    // .234 (dueño, 14/12 y 15/12/2026): «Revisar otra vez todos» (solo el Admin, desde «Tu día»); el modo de la revisión,
    // que manda sobre el .env (solo el Admin lo cambia); y «Aprobar el pago» con la tasa rara del formulario (solo el Admin)
    Route::post('/receipt-checks/retry-all', [\App\Http\Controllers\ReceiptCheckController::class, 'retryAll'])->middleware(['role:Admin', 'throttle:5,1']);
    Route::get('/receipt-checks/mode', [\App\Http\Controllers\ReceiptCheckController::class, 'mode'])->middleware('role:Admin,Gerente,Master');
    Route::put('/receipt-checks/mode', [\App\Http\Controllers\ReceiptCheckController::class, 'setMode'])->middleware('role:Admin');
    Route::post('/orders/{order}/prepaid-rate/approve', [\App\Http\Controllers\ReceiptCheckController::class, 'approveRate'])->middleware('role:Admin');
    Route::post('/orders/{order}/change-receipt', [OrderController::class, 'uploadChangeReceipt'])->middleware('order.access');
    Route::put('/orders/{order}/reminder', [OrderController::class, 'setReminder'])->middleware('order.access');
    Route::put('/orders/{order}/toggle-notification', [OrderController::class, 'toggleChangeNotification'])->middleware('order.access');

    /**---------------------
     * WHATSAPP MESSAGES
     * ---------------------**/
    // Plantillas: verlas, cualquiera (el chat de las vendedoras las usa); crearlas, editarlas, borrarlas e importarlas
    // de Meta, solo administración (la pantalla ya era solo del Admin; la API no lo cuidaba) (2026-11-02)
    Route::middleware('role:Admin,Master')->group(function () {
        Route::get('/whatsapp-templates/meta', [\App\Http\Controllers\WhatsappTemplateController::class, 'metaTemplates']);
        Route::post('/whatsapp-templates/import-meta', [\App\Http\Controllers\WhatsappTemplateController::class, 'importFromMeta']);
        Route::post('/whatsapp-templates', [\App\Http\Controllers\WhatsappTemplateController::class, 'store']);
        Route::put('/whatsapp-templates/{id}', [\App\Http\Controllers\WhatsappTemplateController::class, 'update']);
        Route::delete('/whatsapp-templates/{id}', [\App\Http\Controllers\WhatsappTemplateController::class, 'destroy']);
    });
    Route::apiResource('whatsapp-templates', \App\Http\Controllers\WhatsappTemplateController::class)->only(['index', 'show']);
    Route::get('/orders/{order}/whatsapp-messages', [\App\Http\Controllers\WhatsappMessageController::class, 'index'])->middleware('order.access');
    Route::post('/orders/{order}/whatsapp-messages', [\App\Http\Controllers\WhatsappMessageController::class, 'store'])->middleware('order.access');
    Route::post('/orders/{order}/whatsapp-media', [\App\Http\Controllers\WhatsappMessageController::class, 'sendMedia'])->middleware('order.access');
    Route::put('/orders/{order}/read-whatsapp', [\App\Http\Controllers\WhatsappMessageController::class, 'markAsRead'])->middleware('order.access');
    // La IA en WhatsApp, etapa C: la respuesta que sugiere la IA en el chat del pedido (la misma que en «WhatsApp CRM»). Su límite
    // por minuto lleva su propio contador («sugerencia»): sin él, abrir chats gastaba el mismo cupo que el asistente o el manual
    Route::post('/orders/{order}/whatsapp-suggestion', [\App\Http\Controllers\WhatsappMessageController::class, 'suggestion'])->middleware(['order.access', 'throttle:30,1,sugerencia']);

    // --- CENTRALIZED WHATSAPP VIEW (NEW) ---
    Route::get('/whatsapp-conversations', [\App\Http\Controllers\WhatsappConversationController::class, 'index']);
    Route::get('/whatsapp-conversations/{client}/messages', [\App\Http\Controllers\WhatsappConversationController::class, 'show']);
    Route::post('/whatsapp-conversations/{client}/messages', [\App\Http\Controllers\WhatsappConversationController::class, 'store']);
    Route::post('/whatsapp-conversations/{client}/media', [\App\Http\Controllers\WhatsappConversationController::class, 'sendMedia']);
    Route::post('/whatsapp-conversations/{client}/read', [\App\Http\Controllers\WhatsappConversationController::class, 'markAsRead']);
    Route::post('/whatsapp-conversations/{client}/move', [\App\Http\Controllers\WhatsappConversationController::class, 'moveToBucket']);
    Route::post('/whatsapp-conversations/{conversation}/assign', [\App\Http\Controllers\WhatsappConversationController::class, 'assignAgent']);

    // --- WHATSAPP CRM v2 (Lógica de permisos nueva — simple y robusta) ---
    Route::prefix('whatsapp-crm')->group(function () {
        Route::get('/conversations',                          [\App\Http\Controllers\WhatsappCrmController::class, 'index']);
        Route::get('/conversations/{clientId}/messages',      [\App\Http\Controllers\WhatsappCrmController::class, 'show']);
        Route::post('/conversations/{clientId}/messages',     [\App\Http\Controllers\WhatsappCrmController::class, 'store']);
        Route::post('/conversations/{clientId}/media',        [\App\Http\Controllers\WhatsappCrmController::class, 'sendMedia']);
        Route::post('/conversations/{clientId}/read',         [\App\Http\Controllers\WhatsappCrmController::class, 'markAsRead']);
        Route::post('/conversations/{clientId}/move',         [\App\Http\Controllers\WhatsappCrmController::class, 'moveToBucket']);
        Route::post('/conversations/{clientId}/assign',       [\App\Http\Controllers\WhatsappCrmController::class, 'assignAgent']);
        // La IA en WhatsApp, etapa C: la respuesta que sugiere la IA (una por mensaje del cliente; la IA no manda nada), con su
        // propio contador del límite por minuto («sugerencia»)
        Route::post('/conversations/{clientId}/suggestion',   [\App\Http\Controllers\WhatsappCrmController::class, 'suggestion'])->middleware('throttle:30,1,sugerencia');
        // .240 (whatsapp-2): «Repartir al abrir» (el controlador deja solo al rol Admin)
        Route::put('/settings',                               [\App\Http\Controllers\WhatsappCrmController::class, 'updateSettings']);
    });

    // --- Media Explorer (Filesystem) ---
    Route::get('/media-explorer', [\App\Http\Controllers\MediaExplorerController::class, 'index']);
    Route::post('/media-explorer/mkdir', [\App\Http\Controllers\MediaExplorerController::class, 'mkdir']);
    Route::post('/media-explorer/upload', [\App\Http\Controllers\MediaExplorerController::class, 'upload']);
    Route::post('/media-explorer/rename', [\App\Http\Controllers\MediaExplorerController::class, 'rename']);
    Route::post('/media-explorer/delete', [\App\Http\Controllers\MediaExplorerController::class, 'delete']);

    // --- CRM Assignment & Shift Management (Automated Roster) ---
    // Turnos y reparto de clientes: solo administración (la web ya solo se los muestra a ellos; la API no lo cuidaba)
    Route::middleware('role:Admin,Gerente,Master')->group(function () {
        Route::get('/crm/agents', [\App\Http\Controllers\CrmAssignmentController::class, 'index']);
        Route::post('/crm/agents/{id}/toggle', [\App\Http\Controllers\CrmAssignmentController::class, 'toggleStatus']);
        Route::post('/crm/clients/{clientId}/assign', [\App\Http\Controllers\CrmAssignmentController::class, 'assign']);
    });

    Route::get('/currency', [CurrencyController::class, 'show']);
    // Cambiar la tasa: solo el Admin (decisión del dueño, paso 5 del asistente). Verla, como siempre
    Route::post('/currency', [CurrencyController::class, 'create'])->middleware('role:Admin');

    /**---------------------
     * DELIVERY REVIEW
     * ---------------------**/
    Route::put('/orders/delivery-review/{review}/approve', [\App\Http\Controllers\OrderDeliveryReviewController::class, 'approve']);
    Route::put('/orders/delivery-review/{review}/reject', [\App\Http\Controllers\OrderDeliveryReviewController::class, 'reject']);

    /**---------------------
     * LOCATION REVIEW
     * ---------------------**/
    Route::put('/orders/location-review/{review}/approve', [\App\Http\Controllers\OrderLocationReviewController::class, 'approve']);
    Route::put('/orders/location-review/{review}/reject', [\App\Http\Controllers\OrderLocationReviewController::class, 'reject']);

    /**---------------------
     * REJECTION REVIEW
     * ---------------------**/
    Route::put('/orders/rejection-review/{review}/approve', [\App\Http\Controllers\OrderRejectionReviewController::class, 'approve']);
    Route::put('/orders/rejection-review/{review}/reject', [\App\Http\Controllers\OrderRejectionReviewController::class, 'reject']);

    Route::post('/orders/{order}/postpone', [OrderPostponementController::class, 'store'])->middleware('order.access');
    Route::post('/orders/{order}/create-return', [OrderController::class, 'createReturn'])->middleware('order.access');

    // Devoluciones = reembolsos (tarea 3b) y carreras de las agencias (tarea 5)
    Route::get('/orders/{order}/refunds', [\App\Http\Controllers\OrderRefundController::class, 'index'])->middleware('order.access');
    Route::post('/orders/{order}/refunds', [\App\Http\Controllers\OrderRefundController::class, 'store'])->middleware('order.access');
    Route::get('/orders/{order}/refunds/{refund}/receipt', [\App\Http\Controllers\OrderRefundController::class, 'receipt'])->middleware('order.access');
    Route::post('/orders/{order}/refunds/{refund}/void', [\App\Http\Controllers\OrderRefundController::class, 'void'])->middleware('role:Admin');
    Route::post('/orders/{order}/refund-debt/close', [\App\Http\Controllers\OrderRefundController::class, 'closeDebt'])->middleware(['role:Admin,Gerente', 'order.access']);
    Route::delete('/orders/{order}/refund-debt/close', [\App\Http\Controllers\OrderRefundController::class, 'undoClose'])->middleware('role:Admin');
    // Las carreras solo las ve el Admin; la agencia no (Fran, 2026-10-06)
    Route::get('/orders/{order}/trips', [\App\Http\Controllers\AgencyTripController::class, 'index'])->middleware('role:Admin,Master');
    // Lo que cobró MRW o Zoom (Admin y Gerente) y «Lo que te deja este pedido» (el controlador lo manda solo al Admin)
    Route::get('/orders/{order}/costs', [\App\Http\Controllers\OrderCostController::class, 'show'])->middleware('role:Admin,Gerente');
    Route::put('/orders/{order}/courier-cost', [\App\Http\Controllers\OrderCostController::class, 'correct'])->middleware('role:Admin,Gerente');
    Route::post('/agency-trips/{trip}/void', [\App\Http\Controllers\AgencyTripController::class, 'void'])->middleware('role:Admin,Master');
    // «Salió en otro viaje»: la encomienda pasa a otra carrera de ese día (solo el Admin)
    Route::post('/agency-trips/{trip}/courier-run', [\App\Http\Controllers\AgencyTripController::class, 'courierRun'])->middleware('role:Admin');

    /**---------------------
     * WAREHOUSES
     * ---------------------**/
    // Warehouse management
    Route::get('warehouse-types', [WarehouseController::class, 'getTypes']);
    // Ver, cualquiera; crear y borrar, administración; editar, administración o la agencia el suyo (lo cuida el controlador)
    Route::apiResource('warehouses', WarehouseController::class)->only(['index', 'show']);
    // .200: crear, editar y borrar almacenes, solo el Admin (la agencia podía cambiarle el dueño o apagar el suyo)
    Route::apiResource('warehouses', WarehouseController::class)->only(['store', 'update', 'destroy'])->middleware('role:Admin');
    Route::get('warehouses/{warehouse}/inventory', [WarehouseController::class, 'inventory']);

    /**---------------------
     * INVENTORY MOVEMENTS
     * ---------------------**/
    // Inventory movements
    Route::prefix('inventory-movements')->group(function () {
        Route::get('/', [InventoryMovementController::class, 'index']);
        Route::get('/{id}', [InventoryMovementController::class, 'show']);
        Route::post('/transfer', [InventoryMovementController::class, 'transfer']);
        Route::post('/in', [InventoryMovementController::class, 'stockIn']);
        Route::post('/out', [InventoryMovementController::class, 'stockOut']);
        Route::post('/adjust', [InventoryMovementController::class, 'adjust']);
        Route::post('/write-off', [InventoryMovementController::class, 'writeOff']); // Módulo 5, §94: muestra, regalo, uso interno
        // .200: el traslado viejo de confirmar o rechazar cambiaba movimientos ya guardados
        Route::post('/{id}/confirm', \App\Http\Controllers\RetiredController::class);
        Route::post('/{id}/reject', \App\Http\Controllers\RetiredController::class);
    });

    /**---------------------
     * SHOPS
     * ---------------------**/
    Route::get('shops', [\App\Http\Controllers\ShopController::class, 'index']);
    Route::post('shops', [\App\Http\Controllers\ShopController::class, 'store']);
    Route::put('shops/{shop}', [\App\Http\Controllers\ShopController::class, 'update']);
    Route::delete('shops/{shop}', [\App\Http\Controllers\ShopController::class, 'destroy']);
    Route::post('shops/{shop}/assign-sellers', [\App\Http\Controllers\ShopController::class, 'assignSellers']);

    /**---------------------
     * CITIES (lectura para todos; ciudades, agencias y precio por carrera solo los edita supervisión)
     * ---------------------**/
    Route::apiResource('cities', CityController::class)->only(['index', 'show']);
    Route::apiResource('cities', CityController::class)->except(['index', 'show'])->middleware('role:Admin,Gerente,Master');

    // Varias agencias por ciudad, su % y su máximo, y la reasignación en bloque (tareas 3c, 6 y 8)
    Route::get('agency-routing', [\App\Http\Controllers\AgencyRoutingController::class, 'index'])->middleware('role:Admin,Gerente,Master');
    Route::put('agency-routing/agencies/{agency}', [\App\Http\Controllers\AgencyRoutingController::class, 'updateAgency'])->middleware('role:Admin,Master');
    Route::put('agency-routing/cities/{city}', [\App\Http\Controllers\AgencyRoutingController::class, 'updateCity'])->middleware('role:Admin,Master');
    Route::put('agency-routing/cities/{city}/working', [\App\Http\Controllers\AgencyRoutingController::class, 'updateCityWorking'])->middleware('role:Admin,Master');
    Route::put('agency-routing/agencies/{agency}/hours', [\App\Http\Controllers\AgencyRoutingController::class, 'updateAgencyHours'])->middleware('role:Admin,Master');
    Route::get('agency-routing/agencies/{agency}/reassign', [\App\Http\Controllers\AgencyRoutingController::class, 'reassignPreview'])->middleware('role:Admin,Gerente,Master');
    Route::post('agency-routing/agencies/{agency}/reassign', [\App\Http\Controllers\AgencyRoutingController::class, 'reassign'])->middleware('role:Admin,Gerente,Master');

    /**---------------------
     * PROVINCES
     * ---------------------**/
    Route::apiResource('provinces', \App\Http\Controllers\ProvinceController::class)->only(['index', 'show']);
    Route::apiResource('provinces', \App\Http\Controllers\ProvinceController::class)->except(['index', 'show'])->middleware('role:Admin,Master');

    /**---------------------
     * COMPANY ACCOUNTS (las vendedoras las ven en la orden; solo supervisión las edita)
     * ---------------------**/
    Route::get('company-accounts-options', [CompanyAccountController::class, 'options'])->middleware('role:Admin,Gerente,Master');
    Route::apiResource('company-accounts', CompanyAccountController::class)->only(['index', 'show']);
    Route::apiResource('company-accounts', CompanyAccountController::class)->only(['store', 'update'])->middleware('role:Admin,Gerente,Master');
    // .244 (datos-2): borrar, solo el Admin y solo una cuenta que nunca se usó (el controlador lo revisa)
    Route::delete('company-accounts/{company_account}', [CompanyAccountController::class, 'destroy'])->middleware('role:Admin');
    // .244 (dinero-17): «Pasar sus órdenes abiertas a otra cuenta», solo el Admin (cambiar la cuenta de una orden es suyo)
    Route::post('company-accounts/{companyAccount}/move-open-orders', [CompanyAccountController::class, 'moveOpenOrders'])->middleware('role:Admin');

    /**---------------------
     * CONCILIACIÓN de pagos digitales con los extractos (documento de Fran del 2026-10-06, Módulo 1). Los extractos
     * tienen movimientos financieros y personales: solo el Administrador (§29).
     * ---------------------**/
    Route::middleware('role:Admin')->group(function () {
        Route::get('/reconciliations', [\App\Http\Controllers\ReconciliationController::class, 'index']);
        Route::get('/reconciliations/{date}', [\App\Http\Controllers\ReconciliationController::class, 'show']);
        Route::post('/reconciliations/{date}/statements', [\App\Http\Controllers\ReconciliationController::class, 'upload']);
        Route::get('/reconciliation-statements/{statement}/file', [\App\Http\Controllers\ReconciliationController::class, 'file']);
        Route::post('/reconciliation-items/{item}/resolve', [\App\Http\Controllers\ReconciliationController::class, 'resolve']);
        Route::get('/reconciliation-items/{item}/rows', [\App\Http\Controllers\ReconciliationController::class, 'rows']);
    });

    /**---------------------
     * META ADS (documento de Fran del 2026-10-08, Módulo 2). Credenciales de Meta, gasto y métricas del negocio: solo el
     * Administrador (§44). Todo es lectura de Meta: nada de esto modifica campañas, presupuestos ni anuncios (§1). Las
     * excepciones, solo con la aprobación del dueño: "Aprobar y subir" (.155, /uploads) crea ad sets y anuncios de los batches,
     * y "Aprobar" en las misiones de presupuesto (.190, /actions) cambia el presupuesto de una campaña (como mucho 20 %).
     * ---------------------**/
    Route::middleware('role:Admin')->prefix('meta')->group(function () {
        Route::get('/connections', [\App\Http\Controllers\MetaConnectionController::class, 'index']);
        Route::post('/connections', [\App\Http\Controllers\MetaConnectionController::class, 'store']);
        Route::get('/connections/{connection}', [\App\Http\Controllers\MetaConnectionController::class, 'show']);
        Route::put('/connections/{connection}', [\App\Http\Controllers\MetaConnectionController::class, 'update']);
        Route::post('/connections/{connection}/accounts/refresh', [\App\Http\Controllers\MetaConnectionController::class, 'refreshAccounts']);
        Route::get('/connections/{connection}/logs', [\App\Http\Controllers\MetaConnectionController::class, 'logs']);
        Route::post('/connections/{connection}/sync', [\App\Http\Controllers\MetaConnectionController::class, 'sync']);
        Route::put('/ad-accounts/{account}', [\App\Http\Controllers\MetaConnectionController::class, 'updateAccount']);
        // .189: los avisos de lo que Meta rechazó, restringió o desactivó (solo lee)
        Route::get('/alerts', [\App\Http\Controllers\MetaAlertController::class, 'index']);

        Route::get('/options', [\App\Http\Controllers\MetaAdsSetupController::class, 'options']);
        Route::get('/campaigns', [\App\Http\Controllers\MetaAdsSetupController::class, 'campaigns']);
        Route::put('/campaigns/{campaign}', [\App\Http\Controllers\MetaAdsSetupController::class, 'classify']);
        Route::put('/ads/{ad}/tracking-id', [\App\Http\Controllers\MetaAdsSetupController::class, 'setTrackingId']);
        Route::put('/creatives/{creative}/status', [\App\Http\Controllers\MetaAdsSetupController::class, 'setCreativeStatus']);
        // Etapa 5, paso 2: los números de las reglas del dueño
        Route::get('/decisions/settings', [\App\Http\Controllers\MetaAdsSetupController::class, 'decisionSettings']);
        Route::put('/decisions/settings', [\App\Http\Controllers\MetaAdsSetupController::class, 'updateDecisionSettings']);
        // Etapa 5, paso 3a: el análisis de la mañana
        Route::get('/analysis', [\App\Http\Controllers\MetaAnalysisController::class, 'index']);
        Route::post('/analysis/run', [\App\Http\Controllers\MetaAnalysisController::class, 'run'])->middleware('throttle:5,1');
        Route::put('/analysis/{analysis}/marks', [\App\Http\Controllers\MetaAnalysisController::class, 'mark']);
        Route::post('/new-product-mission/{mission}/done', [\App\Http\Controllers\MetaAnalysisController::class, 'missionDone'])->whereNumber('mission'); // .118
        Route::get('/analysis/videos', [\App\Http\Controllers\MetaAnalysisController::class, 'videos']); // .102
        // .131: el historial de cambios con su hipótesis
        Route::get('/changes', [\App\Http\Controllers\MetaChangesController::class, 'index']);
        Route::put('/changes/{change}/note', [\App\Http\Controllers\MetaChangesController::class, 'note'])->whereNumber('change');
        // Etapa 5, paso 4a: la cola de producción y la banca
        Route::get('/queue', [\App\Http\Controllers\MetaQueueController::class, 'index']);
        Route::get('/queue/options', [\App\Http\Controllers\MetaQueueController::class, 'options']);
        Route::post('/queue', [\App\Http\Controllers\MetaQueueController::class, 'store']);
        Route::post('/queue/propose', [\App\Http\Controllers\MetaQueueController::class, 'propose'])->middleware('throttle:5,1');
        Route::put('/queue/order', [\App\Http\Controllers\MetaQueueController::class, 'order']);
        Route::put('/queue/{batch}', [\App\Http\Controllers\MetaQueueController::class, 'update'])->whereNumber('batch');
        Route::post('/queue/{batch}/approve', [\App\Http\Controllers\MetaQueueController::class, 'approve'])->whereNumber('batch');
        Route::put('/queue/{batch}/status', [\App\Http\Controllers\MetaQueueController::class, 'status'])->whereNumber('batch');
        // Etapa 5, paso 5a: el dueño también asigna el editor y revisa las entregas (las del editor líder, solo él)
        Route::put('/queue/{batch}/editor', [\App\Http\Controllers\MetaQueueController::class, 'assign'])->whereNumber('batch');
        Route::post('/queue/{batch}/review', [\App\Http\Controllers\MetaQueueController::class, 'review'])->whereNumber('batch');
        // .148: devolver al líder un batch de la banca, con nota y piezas (desde la misión de lanzarlo)
        Route::post('/queue/{batch}/send-back', [\App\Http\Controllers\MetaQueueController::class, 'sendBack'])->whereNumber('batch');
        // .219 «Revisa los batches nuevos»: lo que llegó a la banca, revisado por el dueño (aprobar o devolver, con notas de voz)
        Route::middleware('role:Admin')->group(function () {
            Route::get('/owner-review', [\App\Http\Controllers\OwnerReviewController::class, 'index']);
            Route::get('/owner-review/{batch}', [\App\Http\Controllers\OwnerReviewController::class, 'show'])->whereNumber('batch');
            Route::post('/owner-review/{batch}', [\App\Http\Controllers\OwnerReviewController::class, 'decide'])->whereNumber('batch');
            Route::post('/owner-review/{batch}/voice', [\App\Http\Controllers\OwnerReviewController::class, 'voice'])->whereNumber('batch')->middleware('throttle:60,1');
            Route::post('/owner-review/files/{file}/confirm', [\App\Http\Controllers\OwnerReviewController::class, 'confirm'])->whereNumber('file');
            // Los ejemplos de cada punto (paso 13 de PLAN-CALIDAD-DE-CREATIVOS): los pone y los quita el dueño, y aprueba los del líder
            Route::get('/piece-alerts', [\App\Http\Controllers\PieceWatchController::class, 'index']);
            Route::get('/piece-results', [\App\Http\Controllers\PieceWatchController::class, 'results']);
            Route::put('/piece-alerts/{code}', [\App\Http\Controllers\PieceWatchController::class, 'set'])->where('code', '[a-z_]+');
            Route::post('/piece-alerts/{alert}/judge', [\App\Http\Controllers\PieceWatchController::class, 'judge'])->whereNumber('alert');
            Route::post('/piece-purpose/{check}/judge', [\App\Http\Controllers\PieceWatchController::class, 'judgePurpose'])->whereNumber('check');
            Route::get('/examples', [\App\Http\Controllers\PieceLessonsController::class, 'index']);
            Route::post('/examples', [\App\Http\Controllers\PieceLessonsController::class, 'store']);
            Route::post('/examples/upload', [\App\Http\Controllers\PieceLessonsController::class, 'upload'])->middleware('throttle:30,1');
            Route::post('/examples/files/{file}/confirm', [\App\Http\Controllers\PieceLessonsController::class, 'confirm'])->whereNumber('file');
            Route::post('/examples/{example}/approve', [\App\Http\Controllers\PieceLessonsController::class, 'approve'])->whereNumber('example');
            Route::delete('/examples/{example}', [\App\Http\Controllers\PieceLessonsController::class, 'archive'])->whereNumber('example');
            Route::post('/queue/{batch}/example', [\App\Http\Controllers\PieceLessonsController::class, 'fromReview'])->whereNumber('batch');
        });
        // .57: lo que "Subir a Meta" va a crear (el simulacro: no escribe nada en Meta)
        Route::post('/queue/{batch}/upload-plan', [\App\Http\Controllers\MetaQueueController::class, 'uploadPlan'])->whereNumber('batch')->middleware('throttle:20,1');
        // .155: "Aprobar y subir" desde la misión (lo único que escribe en Meta: crea ad sets y anuncios, nunca borra)
        Route::get('/uploads', [\App\Http\Controllers\MetaUploadController::class, 'index']);
        Route::post('/uploads/plan', [\App\Http\Controllers\MetaUploadController::class, 'plan'])->middleware('throttle:20,1');
        Route::post('/uploads', [\App\Http\Controllers\MetaUploadController::class, 'store'])->middleware('throttle:10,1');
        Route::post('/uploads/{upload}/retry', [\App\Http\Controllers\MetaUploadController::class, 'retry'])->whereNumber('upload')->middleware('throttle:10,1');
        Route::put('/uploads/settings', [\App\Http\Controllers\MetaUploadController::class, 'settings']);
        // .190: "Aprobar" en las misiones de presupuesto: el sistema cambia el presupuesto de la campaña en Meta (como mucho 20 %)
        Route::get('/actions', [\App\Http\Controllers\MetaActionController::class, 'index']);
        Route::post('/actions/plan', [\App\Http\Controllers\MetaActionController::class, 'plan'])->middleware('throttle:20,1');
        Route::post('/actions', [\App\Http\Controllers\MetaActionController::class, 'store'])->middleware('throttle:10,1');
        Route::post('/actions/ad-text', [\App\Http\Controllers\MetaActionController::class, 'adText'])->middleware('throttle:10,1'); // .193
        Route::put('/actions/settings', [\App\Http\Controllers\MetaActionController::class, 'settings']);
        // Etapa 5, paso 6a: las landings medidas una por una
        Route::get('/landings', [\App\Http\Controllers\MetaLandingsController::class, 'index']);
        Route::put('/landings/{landing}', [\App\Http\Controllers\MetaLandingsController::class, 'update'])->whereNumber('landing');
        // Etapa 5, paso 6b: los encargos de landing (por ahora las hace el dueño: también empieza, entrega y publica)
        Route::get('/landing-tasks', [\App\Http\Controllers\LandingTasksController::class, 'index']);
        Route::post('/landing-tasks', [\App\Http\Controllers\LandingTasksController::class, 'store']);
        Route::post('/landing-tasks/propose', [\App\Http\Controllers\LandingTasksController::class, 'propose'])->middleware('throttle:5,1'); // paso 6c
        Route::put('/landing-tasks/{task}', [\App\Http\Controllers\LandingTasksController::class, 'update'])->whereNumber('task');
        Route::post('/landing-tasks/{task}/approve', [\App\Http\Controllers\LandingTasksController::class, 'approve'])->whereNumber('task');
        Route::put('/landing-tasks/{task}/editor', [\App\Http\Controllers\LandingTasksController::class, 'assign'])->whereNumber('task');
        Route::post('/landing-tasks/{task}/start', [\App\Http\Controllers\LandingTasksController::class, 'start'])->whereNumber('task');
        Route::post('/landing-tasks/{task}/deliver', [\App\Http\Controllers\LandingTasksController::class, 'deliver'])->whereNumber('task')->middleware('throttle:30,1');
        Route::post('/landing-tasks/{task}/review', [\App\Http\Controllers\LandingTasksController::class, 'review'])->whereNumber('task');
        Route::post('/landing-tasks/{task}/publish', [\App\Http\Controllers\LandingTasksController::class, 'publish'])->whereNumber('task');
        Route::post('/landing-tasks/{task}/discard', [\App\Http\Controllers\LandingTasksController::class, 'discard'])->whereNumber('task');
        Route::get('/targets', [\App\Http\Controllers\MetaAdsSetupController::class, 'targets']);
        Route::post('/targets', [\App\Http\Controllers\MetaAdsSetupController::class, 'storeTarget']);
        Route::get('/rules', [\App\Http\Controllers\MetaAdsSetupController::class, 'rules']);
        Route::post('/rules', [\App\Http\Controllers\MetaAdsSetupController::class, 'storeRule']);
        Route::put('/rules/{rule}', [\App\Http\Controllers\MetaAdsSetupController::class, 'updateRule']);
        Route::delete('/rules/{rule}', [\App\Http\Controllers\MetaAdsSetupController::class, 'deleteRule']);
        // Etapa 5, paso 1b: el diccionario de ángulos y el modo de cada producto
        Route::get('/angles', [\App\Http\Controllers\MetaAnglesController::class, 'index']);
        Route::put('/angles/{angle}', [\App\Http\Controllers\MetaAnglesController::class, 'update']);
        Route::post('/angles/propose', [\App\Http\Controllers\MetaAnglesController::class, 'propose'])->middleware('throttle:10,1');
        // .116: el ángulo que la IA le propone al dueño cuando a un producto se le acaban los de su ficha
        Route::get('/angle-proposals/{proposal}', [\App\Http\Controllers\MetaAngleProposalController::class, 'show'])->whereNumber('proposal');
        Route::post('/angle-proposals/{proposal}/decide', [\App\Http\Controllers\MetaAngleProposalController::class, 'decide'])->whereNumber('proposal');
        Route::get('/product-modes', [\App\Http\Controllers\MetaAnglesController::class, 'modes']);
        Route::put('/product-modes/{product}', [\App\Http\Controllers\MetaAnglesController::class, 'setMode']);
        // .64: la ficha de cada producto (la lee la IA de los encargos y las landings)
        Route::get('/product-profiles', [\App\Http\Controllers\MetaProductProfileController::class, 'index']);
        Route::put('/product-profiles/{product}', [\App\Http\Controllers\MetaProductProfileController::class, 'update']);
        Route::post('/product-profiles/{product}/next-round', [\App\Http\Controllers\MetaProductProfileController::class, 'nextRound']); // .65
        // .175: el horario de los editores (el del líder lo pone el dueño) y sus días de permiso
        Route::get('/editor-team', [\App\Http\Controllers\EditorTeamController::class, 'index']);
        Route::put('/editor-team/{user}/schedule', [\App\Http\Controllers\EditorTeamController::class, 'schedule'])->whereNumber('user');
        Route::put('/editor-team/{user}/day-off', [\App\Http\Controllers\EditorTeamController::class, 'dayOff'])->whereNumber('user');
        // .154: la cola de productos por montar (sale sola al editor líder; el dueño la ordena o saca uno)
        Route::get('/product-queue', [\App\Http\Controllers\MetaProductQueueController::class, 'index']);
        Route::post('/product-queue/{product}/move', [\App\Http\Controllers\MetaProductQueueController::class, 'move']);
        Route::delete('/product-queue/{product}', [\App\Http\Controllers\MetaProductQueueController::class, 'remove']);
        // .90: las fotos y el documento de estrategia del producto, en el almacén; y "Probar el almacén"
        Route::post('/product-profiles/{product}/files', [\App\Http\Controllers\MetaProductProfileController::class, 'upload'])->middleware('throttle:60,1');
        Route::post('/files/{file}/confirm', [\App\Http\Controllers\MetaProductProfileController::class, 'confirm'])->whereNumber('file');
        Route::delete('/files/{file}', [\App\Http\Controllers\MetaProductProfileController::class, 'forget'])->whereNumber('file');
        Route::get('/files/status', [\App\Http\Controllers\FilesController::class, 'status']);
        Route::post('/files/check', [\App\Http\Controllers\FilesController::class, 'check'])->middleware('throttle:10,1');
        // .92: la biblioteca de referencias (el dueño la ve con los resultados y puede quitar una)
        Route::get('/references', [\App\Http\Controllers\CreativeReferenceController::class, 'index']);
        Route::get('/references/{reference}/uses', [\App\Http\Controllers\CreativeReferenceController::class, 'uses'])->whereNumber('reference');
        Route::delete('/references/{reference}', [\App\Http\Controllers\CreativeReferenceController::class, 'archive'])->whereNumber('reference');
        // Por qué es un ganador, y si es verdad (paso 11 de PLAN-CALIDAD-DE-CREATIVOS)
        Route::post('/references/{reference}/proof', [\App\Http\Controllers\CreativeReferenceController::class, 'proof'])->whereNumber('reference')->middleware('throttle:120,1');
        Route::post('/references/{reference}/verify', [\App\Http\Controllers\CreativeReferenceController::class, 'verify'])->whereNumber('reference');
        // .66: lo que sabemos de cada producto
        Route::get('/memory', [\App\Http\Controllers\MetaMemoryController::class, 'index']);
        Route::post('/memory/{product}/summarize', [\App\Http\Controllers\MetaMemoryController::class, 'summarize'])->middleware('throttle:10,1');
        Route::post('/memory/{product}/notes', [\App\Http\Controllers\MetaMemoryController::class, 'storeNote']);
        Route::put('/memory/notes/{note}', [\App\Http\Controllers\MetaMemoryController::class, 'updateNote'])->whereNumber('note');
        Route::delete('/memory/notes/{note}', [\App\Http\Controllers\MetaMemoryController::class, 'deleteNote'])->whereNumber('note');

        Route::get('/report/overview', [\App\Http\Controllers\MetaReportController::class, 'overview']);
        Route::get('/report/rows', [\App\Http\Controllers\MetaReportController::class, 'rows']);
        Route::get('/report/series', [\App\Http\Controllers\MetaReportController::class, 'series']);
        Route::get('/report/filters', [\App\Http\Controllers\MetaReportController::class, 'filters']);
        Route::get('/report/creatives/{creative}', [\App\Http\Controllers\MetaReportController::class, 'creative']);
    });

    /**---------------------
     * EDITOR DE LANDINGS (Etapa 5, paso 6b): "Mis encargos de landing". RestrictLimitedRoles no lo deja salir de
     * /landing-editor/*; cada encargo tiene además sus permisos (LandingTaskRules).
     * ---------------------**/
    Route::middleware('role:Editor de landings')->prefix('landing-editor')->group(function () {
        Route::get('/tasks', [\App\Http\Controllers\LandingTasksController::class, 'mine']);
        Route::get('/summary', [\App\Http\Controllers\LandingTasksController::class, 'summary']);
        Route::get('/results', [\App\Http\Controllers\LandingTasksController::class, 'results']); // paso 6c
        Route::post('/tasks/{task}/start', [\App\Http\Controllers\LandingTasksController::class, 'start'])->whereNumber('task');
        Route::post('/tasks/{task}/deliver', [\App\Http\Controllers\LandingTasksController::class, 'deliver'])->whereNumber('task')->middleware('throttle:30,1');
        Route::post('/tasks/{task}/publish', [\App\Http\Controllers\LandingTasksController::class, 'publish'])->whereNumber('task');
    });

    /**---------------------
     * EDITORES (Etapa 5, paso 5a): "Mis encargos" y, para el editor líder, asignar y revisar. RestrictLimitedRoles no
     * los deja salir de /editor/*; cada encargo tiene además sus permisos (EditorRules).
     * ---------------------**/
    Route::middleware('role:Editor líder,Editor de video')->prefix('editor')->group(function () {
        Route::get('/queue', [\App\Http\Controllers\EditorQueueController::class, 'index']);
        Route::get('/summary', [\App\Http\Controllers\EditorQueueController::class, 'summary']);
        Route::get('/results', [\App\Http\Controllers\EditorQueueController::class, 'results']); // paso 5b
        Route::post('/queue/{batch}/start', [\App\Http\Controllers\EditorQueueController::class, 'start'])->whereNumber('batch');
        Route::post('/queue/{batch}/deliver', [\App\Http\Controllers\EditorQueueController::class, 'deliver'])->whereNumber('batch')->middleware('throttle:30,1');
        // .90: cada pieza se sube al almacén (no más enlaces de Drive) y se confirma al terminar
        Route::post('/queue/{batch}/pieces/{piece}/upload', [\App\Http\Controllers\EditorQueueController::class, 'upload'])
            ->whereNumber(['batch', 'piece'])->middleware('throttle:60,1');
        // El video original que se varía, si no estaba en el sistema (paso 12)
        Route::post('/creatives/{creative}/original', [\App\Http\Controllers\EditorQueueController::class, 'original'])->whereNumber('creative')->middleware('throttle:30,1');
        Route::post('/queue/{batch}/original-missing', [\App\Http\Controllers\EditorQueueController::class, 'originalMissing'])->whereNumber('batch');
        Route::post('/files/{file}/confirm', [\App\Http\Controllers\EditorQueueController::class, 'confirm'])->whereNumber('file');
        // Lo que elige antes de entregar queda guardado (paso 2 de PLAN-CALIDAD-DE-CREATIVOS)
        Route::put('/queue/{batch}/draft', [\App\Http\Controllers\EditorQueueController::class, 'draft'])->whereNumber('batch')->middleware('throttle:120,1');
        // .92: la biblioteca de referencias (las suben los editores; el líder también las quita)
        Route::get('/references', [\App\Http\Controllers\CreativeReferenceController::class, 'index']);
        Route::post('/references/upload', [\App\Http\Controllers\CreativeReferenceController::class, 'upload'])->middleware('throttle:30,1');
        Route::post('/references', [\App\Http\Controllers\CreativeReferenceController::class, 'store'])->middleware('throttle:30,1');
        Route::post('/references/bulk', [\App\Http\Controllers\CreativeReferenceController::class, 'bulk'])->middleware('throttle:30,1'); // .97: subir varias
        Route::get('/references/{reference}/uses', [\App\Http\Controllers\CreativeReferenceController::class, 'uses'])->whereNumber('reference');
        Route::delete('/references/{reference}', [\App\Http\Controllers\CreativeReferenceController::class, 'archive'])->whereNumber('reference');
        // Por qué es un ganador, y si es verdad (paso 11 de PLAN-CALIDAD-DE-CREATIVOS)
        Route::post('/references/{reference}/proof', [\App\Http\Controllers\CreativeReferenceController::class, 'proof'])->whereNumber('reference')->middleware('throttle:120,1');
        Route::post('/references/{reference}/verify', [\App\Http\Controllers\CreativeReferenceController::class, 'verify'])->whereNumber('reference');
        Route::put('/queue/{batch}/editor', [\App\Http\Controllers\EditorQueueController::class, 'assign'])->whereNumber('batch');
        Route::post('/queue/{batch}/review', [\App\Http\Controllers\EditorQueueController::class, 'review'])->whereNumber('batch');
        // El líder vio completa una pieza (paso 9 de PLAN-CALIDAD-DE-CREATIVOS). Al dueño no se le exige: no tiene gemela
        Route::post('/queue/{batch}/pieces/{piece}/seen', [\App\Http\Controllers\EditorQueueController::class, 'seen'])->whereNumber(['batch', 'piece']);
        Route::post('/pieces/{piece}/bofu', [\App\Http\Controllers\EditorQueueController::class, 'bofu'])->whereNumber('piece'); // el líder dice si acepta una BOFU
        // Los ejemplos y lo que a cada uno le conviene cuidar (pasos 13 y 14)
        Route::post('/queue/{batch}/example', [\App\Http\Controllers\PieceLessonsController::class, 'fromReview'])->whereNumber('batch');
        Route::post('/lessons/{lesson}/pass', [\App\Http\Controllers\PieceLessonsController::class, 'pass'])->whereNumber('lesson');
        // Los avisos que salen solos de cada archivo (pasos 17 a 20): cómo va, qué contesta quien lo hizo y si acertó, para el líder
        Route::get('/queue/{batch}/watch', [\App\Http\Controllers\PieceWatchController::class, 'watch'])->whereNumber('batch');
        Route::post('/alerts/{alert}/answer', [\App\Http\Controllers\PieceWatchController::class, 'answer'])->whereNumber('alert');
        Route::post('/alerts/{alert}/judge', [\App\Http\Controllers\PieceWatchController::class, 'judge'])->whereNumber('alert');
        Route::post('/piece-purpose/{check}/judge', [\App\Http\Controllers\PieceWatchController::class, 'judgePurpose'])->whereNumber('check');
        Route::post('/lessons/{lesson}/talked', [\App\Http\Controllers\PieceLessonsController::class, 'talked'])->whereNumber('lesson');
        // .95: el líder carga a la banca los batches ya hechos (de antes del sistema)
        Route::get('/imports/options', [\App\Http\Controllers\EditorImportController::class, 'options']);
        Route::post('/imports', [\App\Http\Controllers\EditorImportController::class, 'store'])->middleware('throttle:30,1');
        Route::post('/imports/{batch}/pieces/{piece}/upload', [\App\Http\Controllers\EditorImportController::class, 'upload'])
            ->whereNumber(['batch', 'piece'])->middleware('throttle:60,1');
        Route::post('/imports/{batch}/finish', [\App\Http\Controllers\EditorImportController::class, 'finish'])->whereNumber('batch');
        Route::delete('/imports/{batch}', [\App\Http\Controllers\EditorImportController::class, 'cancel'])->whereNumber('batch');
        // .99: la banca del líder (en su menú)
        Route::get('/bank', [\App\Http\Controllers\EditorQueueController::class, 'bank']);
        // .153: la barra de la comisión del líder (solo él)
        Route::get('/commission', [\App\Http\Controllers\EditorQueueController::class, 'commission']);
        // .175: el líder pone el horario y los días de permiso de sus editores, y adelanta encargos
        Route::put('/team/{user}/schedule', [\App\Http\Controllers\EditorTeamController::class, 'schedule'])->whereNumber('user');
        Route::put('/team/{user}/day-off', [\App\Http\Controllers\EditorTeamController::class, 'dayOff'])->whereNumber('user');
        Route::post('/advance', [\App\Http\Controllers\EditorTeamController::class, 'advance'])->middleware('throttle:10,1');
        // .177: toda la cola de productos nuevos del dueño, con su ficha (solo el líder)
        Route::get('/products', [\App\Http\Controllers\EditorQueueController::class, 'products']);
        // .96: la ayuda "¿Dudas?" (la IA solo sabe el libro de ayuda de su rol)
        Route::get('/help', [\App\Http\Controllers\EditorHelpController::class, 'index']);
        Route::post('/help', [\App\Http\Controllers\EditorHelpController::class, 'store'])->middleware('throttle:10,1');
    });

    /**---------------------
     * TARIFAS DE DELIVERY (documento de Fran del 2026-10-09, Módulo 3). Almacenes con coordenadas, tarifarios y el
     * costo esperado de cada carrera: solo administración, controlado aquí y no en la pantalla (§14). La agencia no
     * puede ver ni el tarifario, ni la distancia, ni el precio calculado.
     * ---------------------**/
    Route::middleware('role:Admin')->prefix('delivery')->group(function () {
        Route::get('/warehouses', [\App\Http\Controllers\DeliveryTariffController::class, 'warehouses']);
        Route::put('/warehouses/{warehouse}', [\App\Http\Controllers\DeliveryTariffController::class, 'updateWarehouse']);
        Route::post('/resolve-link', [\App\Http\Controllers\DeliveryTariffController::class, 'resolveLink']);
        Route::get('/tariffs', [\App\Http\Controllers\DeliveryTariffController::class, 'tariffs']);
        Route::post('/tariffs', [\App\Http\Controllers\DeliveryTariffController::class, 'storeTariff']);
        Route::get('/routes', [\App\Http\Controllers\DeliveryTariffController::class, 'routes']);
        Route::post('/routes/{deliveryRoute}/retry', [\App\Http\Controllers\DeliveryTariffController::class, 'retryRoute']);
        Route::post('/routes/{deliveryRoute}/approve-distance', [\App\Http\Controllers\DeliveryTariffController::class, 'approveDistance']);

        // Cierres semanales de las agencias (§20 a §37): revisar, resolver, aprobar y pagar
        Route::get('/closures', [\App\Http\Controllers\AgencyClosureController::class, 'index']);
        Route::post('/closures', [\App\Http\Controllers\AgencyClosureController::class, 'store']);
        Route::get('/closures/settings', [\App\Http\Controllers\AgencyClosureController::class, 'settings']);
        Route::put('/closures/settings/{agency}', [\App\Http\Controllers\AgencyClosureController::class, 'updateSettings']);
        Route::post('/closures/pay-outside', [\App\Http\Controllers\AgencyClosureController::class, 'payOutside']);
        Route::get('/closures/{closure}', [\App\Http\Controllers\AgencyClosureController::class, 'show']);
        Route::post('/closures/{closure}/upload', [\App\Http\Controllers\AgencyClosureController::class, 'upload']);
        Route::post('/closures/{closure}/reprocess', [\App\Http\Controllers\AgencyClosureController::class, 'reprocess']);
        Route::get('/closures/{closure}/trips', [\App\Http\Controllers\AgencyClosureController::class, 'trips']);
        Route::post('/closures/{closure}/approve', [\App\Http\Controllers\AgencyClosureController::class, 'approve']);
        Route::post('/closures/{closure}/pay', [\App\Http\Controllers\AgencyClosureController::class, 'pay']);
        Route::post('/closures/{closure}/undo-outside', [\App\Http\Controllers\AgencyClosureController::class, 'undoOutside']);
        Route::get('/closures/{closure}/receipt', [\App\Http\Controllers\AgencyClosureController::class, 'receipt']);
        Route::get('/closure-files/{file}', [\App\Http\Controllers\AgencyClosureController::class, 'download']);
        Route::post('/closure-rows/{row}/link', [\App\Http\Controllers\AgencyClosureController::class, 'link']);
        Route::post('/closure-discrepancies/{discrepancy}/resolve', [\App\Http\Controllers\AgencyClosureController::class, 'resolve']);
        Route::post('/closure-discrepancies/{discrepancy}/reopen', [\App\Http\Controllers\AgencyClosureController::class, 'reopen']);
        Route::post('/closure-discrepancies/{discrepancy}/notes', [\App\Http\Controllers\AgencyClosureController::class, 'note']);
    });

    // Panel del dueño (Etapa 2, guias/DICCIONARIO-METRICAS.md): solo el Admin y solo lectura
    Route::middleware('role:Admin')->prefix('owner-panel')->group(function () {
        Route::get('/options', [\App\Http\Controllers\OwnerPanelController::class, 'options']);
        Route::get('/sales', [\App\Http\Controllers\OwnerPanelController::class, 'sales']);
        Route::get('/money', [\App\Http\Controllers\OwnerPanelController::class, 'money']);
        Route::get('/funnel', [\App\Http\Controllers\OwnerPanelController::class, 'funnel']);
        Route::get('/losses', [\App\Http\Controllers\OwnerPanelController::class, 'losses']);
        Route::get('/losses/insights', [\App\Http\Controllers\OwnerPanelController::class, 'lossesInsights']);
        Route::get('/team', [\App\Http\Controllers\OwnerPanelController::class, 'team']);
        Route::get('/whatsapp', [\App\Http\Controllers\OwnerPanelController::class, 'whatsapp']);
        Route::get('/team/person', [\App\Http\Controllers\OwnerPanelController::class, 'teamPerson']);
        Route::get('/alerts', [\App\Http\Controllers\OwnerPanelController::class, 'alerts']);
        Route::get('/goals', [\App\Http\Controllers\OwnerPanelController::class, 'goals']);
        Route::get('/goals/summary', [\App\Http\Controllers\OwnerPanelController::class, 'goalsSummary']);
        Route::put('/goals', [\App\Http\Controllers\OwnerPanelController::class, 'saveGoals']);
    });

    // .48b: los reportes del negocio del asistente (diario, semanal y mensual). Solo el Admin
    Route::middleware('role:Admin')->prefix('business-reports')->group(function () {
        Route::get('/', [\App\Http\Controllers\BusinessReportsController::class, 'index']);
        Route::post('/run', [\App\Http\Controllers\BusinessReportsController::class, 'run'])->middleware('throttle:5,1');
    });

    // .158: el chat con IA de la tienda: los ajustes, la página y el chat de prueba del dueño. Solo el Admin
    Route::middleware('role:Admin')->prefix('store-chat')->group(function () {
        Route::get('/', [\App\Http\Controllers\StoreChatController::class, 'index']);
        Route::put('/settings', [\App\Http\Controllers\StoreChatController::class, 'saveSettings']);
        Route::post('/test', [\App\Http\Controllers\StoreChatController::class, 'test'])->middleware('throttle:10,1');
        // El "Examen del chat": empezar, cada pregunta (van seguidas: hasta 60 por minuto) y las preguntas que cambia el dueño
        // .161: "Ya lo contacté" de un cliente que dejó su WhatsApp
        Route::post('/callbacks/{callback}/done', [\App\Http\Controllers\StoreChatController::class, 'callbackDone'])->whereNumber('callback');
        // El chat en las landings, paso 3: «Escribirle solo por WhatsApp» y su tope del día (queda en la auditoría)
        Route::put('/whatsapp', [\App\Http\Controllers\StoreChatController::class, 'saveWhatsapp']);
        // .159: "Lo que sabe el chat" de un producto y sus "Más detalles" (también desde su ficha)
        Route::get('/products/{product}/knowledge', [\App\Http\Controllers\StoreChatController::class, 'knowledge'])->whereNumber('product');
        Route::post('/products/{product}/landing/reread', [\App\Http\Controllers\StoreChatController::class, 'rereadLanding'])->whereNumber('product')->middleware('throttle:10,1');
        Route::put('/products/{product}/details', [\App\Http\Controllers\StoreChatController::class, 'saveDetails'])->whereNumber('product');
        Route::post('/exam/start', [\App\Http\Controllers\StoreChatController::class, 'examStart']);
        Route::post('/exam/ask', [\App\Http\Controllers\StoreChatController::class, 'examAsk'])->middleware('throttle:60,1');
        Route::post('/exam/questions', [\App\Http\Controllers\StoreChatController::class, 'examCreate']);
        Route::put('/exam/questions/{question}', [\App\Http\Controllers\StoreChatController::class, 'examUpdate'])->whereNumber('question');
        Route::delete('/exam/questions/{question}', [\App\Http\Controllers\StoreChatController::class, 'examDelete'])->whereNumber('question');
    });

    // «IA en WhatsApp» › «Manual de atención» (proyecto 4, etapa A): la IA lee conversaciones de las vendedoras (tapadas) y el dueño
    // aprueba cada tema. Solo el Admin. Leer: como mucho 3 por día y una a la vez (lo cuenta el controlador)
    Route::middleware('role:Admin')->prefix('attention/manual')->group(function () {
        Route::get('/', [\App\Http\Controllers\AttentionManualController::class, 'index']);
        Route::post('/read', [\App\Http\Controllers\AttentionManualController::class, 'read'])->middleware('throttle:10,1');
        Route::put('/items/{item}', [\App\Http\Controllers\AttentionManualController::class, 'update'])->whereNumber('item');
    });
    // «IA en WhatsApp» › «Sugerencias» (etapa C): el interruptor (nace apagado; queda en la auditoría), el tope del día y lo que
    // hicieron las vendedoras con cada sugerencia. Solo el Admin
    Route::middleware('role:Admin')->prefix('attention/suggestions')->group(function () {
        Route::get('/', [\App\Http\Controllers\AttentionSuggestionController::class, 'index']);
        Route::put('/settings', [\App\Http\Controllers\AttentionSuggestionController::class, 'update']);
    });
    // «IA en WhatsApp» › «Atiende sola» (etapa D: de noche y en lo simple, la IA contesta sola): el interruptor (nace apagado),
    // el tope del día, «La IA puede contestar sola» tema por tema (todo queda en la auditoría) y el marcador. Solo el Admin
    Route::middleware('role:Admin')->prefix('attention/alone')->group(function () {
        Route::get('/', [\App\Http\Controllers\AttentionAloneController::class, 'index']);
        Route::put('/settings', [\App\Http\Controllers\AttentionAloneController::class, 'update']);
        Route::put('/topics/{item}', [\App\Http\Controllers\AttentionAloneController::class, 'topic'])->whereNumber('item');
    });

    // «IA en WhatsApp» › «Atiende a todos» (etapa E: también en horario, la IA atiende los temas que el dueño suelta, con su
    // freno por tema): el interruptor general (nace apagado), el tope del día, «La IA lo atiende siempre» tema por tema (todo
    // queda en la auditoría), el marcador y los frenos. Solo el Admin
    Route::middleware('role:Admin')->prefix('attention/always')->group(function () {
        Route::get('/', [\App\Http\Controllers\AttentionAlwaysController::class, 'index']);
        Route::put('/settings', [\App\Http\Controllers\AttentionAlwaysController::class, 'update']);
        Route::put('/topics/{item}', [\App\Http\Controllers\AttentionAlwaysController::class, 'topic'])->whereNumber('item');
    });

    // .164: nuestro formulario de pedido en la landing de la tienda (lo público va en routes/tienda.php). Solo el Admin
    Route::middleware('role:Admin')->prefix('store-form')->group(function () {
        Route::get('/', [\App\Http\Controllers\StoreFormController::class, 'index']);
        Route::put('/settings', [\App\Http\Controllers\StoreFormController::class, 'saveSettings']);
        // El permiso de Shopify de cada dominio (dueño, 23/12/2026): guardar la firma, probarla o quitarla; nunca se devuelve
        Route::put('/shopify-permit', [\App\Http\Controllers\StoreFormController::class, 'savePermit'])->middleware('throttle:20,1');
        Route::post('/shopify-permit/test', [\App\Http\Controllers\StoreFormController::class, 'testPermit'])->middleware('throttle:20,1');
        Route::delete('/shopify-permit', [\App\Http\Controllers\StoreFormController::class, 'removePermit']);
        // El formulario sin terminar (5B): los mensajes de WhatsApp, su tope, su precio y el grupo sin mensajes
        Route::put('/sin-terminar', [\App\Http\Controllers\StoreFormController::class, 'saveAbandoned']);
        Route::put('/products/{product}/offers', [\App\Http\Controllers\StoreFormController::class, 'saveOffers'])->whereNumber('product');
        Route::put('/products/{product}/design', [\App\Http\Controllers\StoreFormController::class, 'saveDesign'])->whereNumber('product');
        // La venta extra de cada producto (dueño, 15/12/2026)
        Route::put('/products/{product}/extra', [\App\Http\Controllers\StoreFormController::class, 'saveExtra'])->whereNumber('product');
        // .168/.171: "Purchase según cómo paga" (por producto) y las oficinas de encomienda
        Route::put('/products/{product}/purchase-mode', [\App\Http\Controllers\StoreFormController::class, 'savePurchaseMode'])->whereNumber('product');
        // «¿Funciona?»: desde qué día se cuenta el formulario de este producto (sin fecha, la automática)
        Route::put('/products/{product}/count-from', [\App\Http\Controllers\StoreFormController::class, 'saveCountFrom'])->whereNumber('product');
        Route::get('/courier-offices', [\App\Http\Controllers\StoreFormController::class, 'offices']);
        Route::post('/courier-offices', [\App\Http\Controllers\StoreFormController::class, 'addOffice']);
        Route::put('/courier-offices/{office}', [\App\Http\Controllers\StoreFormController::class, 'updateOffice'])->whereNumber('office');
        // .170: el Purchase "al entregar" de un pedido de prueba, sin entregarlo
        Route::post('/orders/{front}/test-purchase', [\App\Http\Controllers\StoreFormController::class, 'testPurchase'])->whereNumber('front');
    });

    // Calendario del dueño (Etapa 3): sus notas, los recordatorios del sistema y lo que marca como hecho. Solo el Admin
    Route::middleware('role:Admin')->prefix('calendar')->group(function () {
        Route::get('/', [\App\Http\Controllers\CalendarController::class, 'index']);
        Route::get('/today', [\App\Http\Controllers\CalendarController::class, 'today']);
        Route::get('/options', [\App\Http\Controllers\CalendarController::class, 'options']);
        Route::get('/settings', [\App\Http\Controllers\CalendarController::class, 'settings']);
        Route::put('/settings', [\App\Http\Controllers\CalendarController::class, 'saveSettings']);
        Route::post('/notes', [\App\Http\Controllers\CalendarController::class, 'storeNote']);
        Route::put('/notes/{note}', [\App\Http\Controllers\CalendarController::class, 'updateNote']);
        Route::post('/notes/{note}/archive', [\App\Http\Controllers\CalendarController::class, 'archiveNote']);
        Route::post('/marks', [\App\Http\Controllers\CalendarController::class, 'mark']);
        Route::delete('/marks', [\App\Http\Controllers\CalendarController::class, 'unmark']);
        // .107 "Tu día": la prioridad, los minutos y el orden arrastrado de cada cosa (para todos los días)
        Route::put('/item-plan', [\App\Http\Controllers\CalendarController::class, 'savePlan']);
        Route::put('/order', [\App\Http\Controllers\CalendarController::class, 'reorder']);
        Route::delete('/order', [\App\Http\Controllers\CalendarController::class, 'resetOrder']);
        // 24/12/2026: la prioridad libre (pasar algo de Urgente a Normal, solo hoy o siempre) y la frase en grande
        Route::put('/move', [\App\Http\Controllers\CalendarController::class, 'move']);
        Route::post('/move/undo', [\App\Http\Controllers\CalendarController::class, 'undoMove']);
        Route::put('/phrase', [\App\Http\Controllers\CalendarController::class, 'savePhrase']);
        // 24/12/2026: el día por horas (poner hora, acomodar, quitar, juntar, pasar de día y «Hoy empiezo a las…»)
        Route::put('/hours', [\App\Http\Controllers\CalendarController::class, 'saveHours']);
        Route::post('/hours/arrange', [\App\Http\Controllers\CalendarController::class, 'arrangeHours']);
        Route::delete('/hours', [\App\Http\Controllers\CalendarController::class, 'arrangeHours']);
        Route::post('/hours/undo', [\App\Http\Controllers\CalendarController::class, 'undoHours']);
        Route::put('/blocks', [\App\Http\Controllers\CalendarController::class, 'saveBlock']);
        Route::put('/day', [\App\Http\Controllers\CalendarController::class, 'moveDay']);
        // 24/12/2026 «Tu asistente»: la IA escribe la frase del día, su interruptor, y pasar varias notas de una vez
        Route::post('/advice', [\App\Http\Controllers\CalendarController::class, 'writeAdvice'])->middleware('throttle:10,1');
        Route::put('/advice-ai', [\App\Http\Controllers\CalendarController::class, 'saveAdviceAi']);
        Route::put('/days', [\App\Http\Controllers\CalendarController::class, 'moveDays']);
        Route::put('/day-start', [\App\Http\Controllers\CalendarController::class, 'saveDayStart']);
        // 02/01/2027: la conexión con su app personal (sus horas ocupadas): cómo está, crear el código y desconectar
        Route::get('/busy', [\App\Http\Controllers\CalendarController::class, 'busy']);
        Route::post('/busy', [\App\Http\Controllers\CalendarController::class, 'linkBusy']);
        Route::delete('/busy', [\App\Http\Controllers\CalendarController::class, 'unlinkBusy']);
        // 24/12/2026 «Tu entrevista de la mañana»: cinco preguntas que arman el día según sus metas
        Route::prefix('interview')->controller(\App\Http\Controllers\CalendarInterviewController::class)->group(function () {
            Route::get('/', 'show');
            Route::post('/', 'begin');
            Route::post('/skip', 'skip');
            Route::put('/goals', 'goals');
            Route::put('/said', 'said')->middleware('throttle:20,1');
            Route::post('/voice', 'voice')->middleware('throttle:20,1');
            Route::put('/top', 'top')->middleware('throttle:20,1');
            Route::put('/answers', 'answers')->middleware('throttle:20,1');
            Route::put('/task', 'task');
            Route::put('/step', 'step');
            Route::post('/save', 'save');
            Route::post('/undo', 'undo');
            Route::put('/ai', 'saveAi');
        });
        Route::put('/venezuela', [\App\Http\Controllers\CalendarInterviewController::class, 'waits']);
        // .108: el reloj de cada tarea (empezar, pausar, +5 min, más tarde; "Hecho" es /marks)
        // 24/12/2026 «Qué automatizar»: qué dejaría de hacer el dueño y cómo (la IA, un sistema o una persona)
        Route::get('/automation', [\App\Http\Controllers\CalendarAutomationController::class, 'index']);
        Route::post('/automation/answer', [\App\Http\Controllers\CalendarAutomationController::class, 'answer']);
        Route::post('/automation/ideas', [\App\Http\Controllers\CalendarAutomationController::class, 'storeIdea']);
        Route::post('/automation/ideas/advise', [\App\Http\Controllers\CalendarAutomationController::class, 'adviseIdea'])->middleware('throttle:10,1');
        Route::delete('/automation/ideas', [\App\Http\Controllers\CalendarAutomationController::class, 'destroyIdea']);
        Route::post('/timer/{action}', [\App\Http\Controllers\CalendarController::class, 'timer'])->whereIn('action', ['start', 'pause', 'extend', 'later']);
        // .108 "Tu hora": la zona de las horas del calendario del dueño (lo demás del sistema sigue en la de Venezuela)
        Route::put('/timezone', [\App\Http\Controllers\CalendarController::class, 'saveTimezone']);
    });

    // El asistente del dueño (Etapa 4): su chat. Solo el Admin. Preguntar y limpiar tienen un límite por minuto; la
    // respuesta se consulta seguido mientras se arma, por eso esa no lo tiene
    Route::middleware('role:Admin')->prefix('assistant')->group(function () {
        Route::get('/', [\App\Http\Controllers\AssistantController::class, 'index']);
        Route::get('/messages/{message}', [\App\Http\Controllers\AssistantController::class, 'show'])->whereNumber('message');
        Route::post('/messages', [\App\Http\Controllers\AssistantController::class, 'store'])->middleware('throttle:30,1');
        Route::delete('/', [\App\Http\Controllers\AssistantController::class, 'clear'])->middleware('throttle:30,1');
        Route::post('/transcribe', [\App\Http\Controllers\AssistantController::class, 'transcribe'])->middleware('throttle:20,1');
        // Paso 5: las tarjetas de cambios ("Lo que hizo el asistente", Confirmar y Cancelar)
        Route::get('/actions', [\App\Http\Controllers\AssistantController::class, 'actions']);
        Route::post('/actions/{action}/confirm', [\App\Http\Controllers\AssistantController::class, 'confirm'])->whereNumber('action')->middleware('throttle:30,1');
        Route::post('/actions/{action}/cancel', [\App\Http\Controllers\AssistantController::class, 'cancel'])->whereNumber('action')->middleware('throttle:30,1');
    });

    // Finanzas (Módulo 4 de Fran): solo el Admin (§81). Gastos manuales y recurrentes (§24 a §33) y su historial (§82)
    Route::middleware('role:Admin')->prefix('finance')->group(function () {
        Route::get('/options', [\App\Http\Controllers\FinanceExpenseController::class, 'options']);
        Route::post('/expense-categories', [\App\Http\Controllers\FinanceExpenseController::class, 'storeCategory']);
        Route::get('/expenses', [\App\Http\Controllers\FinanceExpenseController::class, 'index']);
        Route::post('/expenses', [\App\Http\Controllers\FinanceExpenseController::class, 'store']);
        // POST y no PUT: la corrección puede traer un comprobante nuevo, y PHP no lee archivos en un PUT
        Route::post('/expenses/{expense}', [\App\Http\Controllers\FinanceExpenseController::class, 'update']);
        Route::post('/expenses/{expense}/void', [\App\Http\Controllers\FinanceExpenseController::class, 'void']);
        Route::get('/expenses/{expense}/receipt', [\App\Http\Controllers\FinanceExpenseController::class, 'receipt']);
        Route::get('/recurring-expenses', [\App\Http\Controllers\FinanceExpenseController::class, 'recurringIndex']);
        Route::post('/recurring-expenses', [\App\Http\Controllers\FinanceExpenseController::class, 'recurringStore']);
        Route::put('/recurring-expenses/{recurring}', [\App\Http\Controllers\FinanceExpenseController::class, 'recurringUpdate']);
        Route::post('/recurring-expenses/{recurring}/versions', [\App\Http\Controllers\FinanceExpenseController::class, 'recurringVersion']);
        Route::get('/audit', [\App\Http\Controllers\FinanceExpenseController::class, 'audit']);
        // Rentabilidad por niveles y su detalle hasta el pedido (§47 a §52, §57, §58)
        Route::get('/summary', [\App\Http\Controllers\FinanceReportController::class, 'summary']);
        Route::get('/profitability', [\App\Http\Controllers\FinanceReportController::class, 'profitability']);
        Route::get('/profitability/orders', [\App\Http\Controllers\FinanceReportController::class, 'orders']);
        Route::get('/profitability/orders/{order}', [\App\Http\Controllers\FinanceReportController::class, 'order']);
        // Cohortes, efectividad, CPA financiero y configuración (§59 a §74, §22, §66)
        Route::get('/cohorts', [\App\Http\Controllers\FinanceCpaController::class, 'cohorts']);
        Route::get('/cpa', [\App\Http\Controllers\FinanceCpaController::class, 'cpa']);
        Route::post('/cpa/recalculate', [\App\Http\Controllers\FinanceCpaController::class, 'recalculate']);
        Route::get('/cpa/history', [\App\Http\Controllers\FinanceCpaController::class, 'history']);
        Route::get('/settings', [\App\Http\Controllers\FinanceCpaController::class, 'settings']);
        Route::put('/settings', [\App\Http\Controllers\FinanceCpaController::class, 'updateSettings']);
        Route::put('/product-margins/{product}', [\App\Http\Controllers\FinanceCpaController::class, 'updateMargin']);
        // Proveedores, compras y deudas (entrega 2b; §10, §16, §17, §44). La compra nace en el ingreso de inventario
        Route::get('/suppliers', [\App\Http\Controllers\FinanceSupplierController::class, 'index']);
        Route::post('/suppliers', [\App\Http\Controllers\FinanceSupplierController::class, 'store']);
        Route::get('/suppliers/{supplier}', [\App\Http\Controllers\FinanceSupplierController::class, 'show']);
        Route::put('/suppliers/{supplier}', [\App\Http\Controllers\FinanceSupplierController::class, 'update']);
        Route::get('/payables', [\App\Http\Controllers\FinanceSupplierController::class, 'payables']);
        Route::post('/payables/{payable}/payments', [\App\Http\Controllers\FinanceSupplierController::class, 'pay']);
        Route::post('/payable-payments/{payment}/void', [\App\Http\Controllers\FinanceSupplierController::class, 'voidPayment']);
        Route::get('/payable-payments/{payment}/receipt', [\App\Http\Controllers\FinanceSupplierController::class, 'paymentReceipt']);
        Route::post('/purchases/{purchase}/receipt', [\App\Http\Controllers\FinanceSupplierController::class, 'uploadPurchaseReceipt']);
        Route::post('/purchases/{purchase}/correct', [\App\Http\Controllers\FinanceSupplierController::class, 'correctPurchase']);
        // Módulo 5, entrega 2: configuración del plan de inventario (§5, §6, §12, §13, §17–20, §24, §60–65, §95, §128)
        Route::get('/replenishment/config', [\App\Http\Controllers\ReplenishmentConfigController::class, 'index']);
        Route::put('/replenishment/settings', [\App\Http\Controllers\ReplenishmentConfigController::class, 'updateSettings']);
        Route::put('/replenishment/products/{product}', [\App\Http\Controllers\ReplenishmentConfigController::class, 'updateProduct']);
        Route::put('/replenishment/products/{product}/cities/{city}', [\App\Http\Controllers\ReplenishmentConfigController::class, 'setAvailability']);
        Route::post('/replenishment/supplier-products', [\App\Http\Controllers\ReplenishmentConfigController::class, 'storeSupplierProduct']);
        Route::put('/replenishment/supplier-products/{supplierProduct}', [\App\Http\Controllers\ReplenishmentConfigController::class, 'updateSupplierProduct']);
        Route::post('/replenishment/routes', [\App\Http\Controllers\ReplenishmentConfigController::class, 'storeRoute']);
        Route::put('/replenishment/routes/{route}', [\App\Http\Controllers\ReplenishmentConfigController::class, 'updateRoute']);
        Route::get('/replenishment/audit', [\App\Http\Controllers\ReplenishmentConfigController::class, 'audit']);
        // Entrega 3: el plan (§4, §96)
        Route::get('/replenishment/plans', [\App\Http\Controllers\ReplenishmentPlanController::class, 'index']);
        Route::post('/replenishment/plans', [\App\Http\Controllers\ReplenishmentPlanController::class, 'store']);
        Route::get('/replenishment/plans/{forecast}', [\App\Http\Controllers\ReplenishmentPlanController::class, 'show'])->whereNumber('forecast');
        // Entrega 4: aprobar (§89–§92), PDF del chofer (§112–§120) y precisión (§97–§105)
        Route::post('/replenishment/plans/{forecast}/approve', [\App\Http\Controllers\ReplenishmentPlanController::class, 'approve'])->whereNumber('forecast');
        Route::get('/replenishment/plans/{forecast}/check', [\App\Http\Controllers\ReplenishmentPlanController::class, 'check'])->whereNumber('forecast'); // .209
        Route::post('/replenishment/plans/{forecast}/simulate', [\App\Http\Controllers\ReplenishmentPlanController::class, 'simulate'])->whereNumber('forecast'); // .213
        Route::post('/replenishment/plans/{forecast}/approve-version', [\App\Http\Controllers\ReplenishmentPlanController::class, 'approveVersion'])->whereNumber('forecast'); // .213
        Route::post('/replenishment/plans/{forecast}/review', [\App\Http\Controllers\ReplenishmentPlanController::class, 'review'])->whereNumber('forecast'); // .214
        Route::get('/replenishment/accuracy', [\App\Http\Controllers\ReplenishmentPlanController::class, 'accuracy']); // .214
        Route::get('/replenishment/plans/{forecast}/route-pdf', [\App\Http\Controllers\ReplenishmentPlanController::class, 'routePdf'])->whereNumber('forecast');
        Route::get('/replenishment/evaluations', [\App\Http\Controllers\ReplenishmentPlanController::class, 'evaluations']);
        Route::get('/replenishment/batches', [\App\Http\Controllers\ReplenishmentPlanController::class, 'batches']); // .212
        Route::post('/replenishment/batches/{batch}/sent', [\App\Http\Controllers\ReplenishmentPlanController::class, 'batchSent'])->whereNumber('batch');
        // 24/12/2026: el día del pedido: qué contestó cada proveedor y lo que falta, con otro (SupplierAnswers)
        Route::post('/replenishment/batches/{batch}/confirmed', [\App\Http\Controllers\ReplenishmentPlanController::class, 'batchConfirmed'])->whereNumber('batch');
        Route::post('/replenishment/purchases/{purchase}/answer', [\App\Http\Controllers\ReplenishmentPlanController::class, 'answer'])->whereNumber('purchase');
        Route::post('/replenishment/shortages/{shortage}/cover', [\App\Http\Controllers\ReplenishmentPlanController::class, 'cover'])->whereNumber('shortage');
        Route::post('/replenishment/shortages/{shortage}/drop', [\App\Http\Controllers\ReplenishmentPlanController::class, 'drop'])->whereNumber('shortage');
        // Compras por recibir (Módulo 5, entrega 1; §16, §90, §91, R3)
        Route::get('/purchases', [\App\Http\Controllers\FinancePurchaseController::class, 'index']);
        Route::post('/purchases', [\App\Http\Controllers\FinancePurchaseController::class, 'store']);
        Route::post('/purchases/{purchase}/receive', [\App\Http\Controllers\FinancePurchaseController::class, 'receive']);
        Route::post('/purchases/{purchase}/cancel', [\App\Http\Controllers\FinancePurchaseController::class, 'cancel']);
        // Finanzas › Inventario (entrega 2e): valor FIFO, lotes, por completar, revisión, ajustes y cuadre
        Route::get('/inventory', [\App\Http\Controllers\FinanceInventoryController::class, 'index']);
        Route::put('/lots/{lot}/cost', [\App\Http\Controllers\FinanceInventoryController::class, 'updateCost']);
        Route::get('/purchases/{purchase}/receipt', [\App\Http\Controllers\FinanceSupplierController::class, 'purchaseReceipt']);
        // Viajes de traslado (entrega 2c; §13, §14, §15, R8)
        Route::get('/trips', [\App\Http\Controllers\FinanceTripController::class, 'index']);
        Route::get('/trips/candidates', [\App\Http\Controllers\FinanceTripController::class, 'candidates']);
        Route::post('/trips', [\App\Http\Controllers\FinanceTripController::class, 'store']);
        Route::post('/trips/{trip}', [\App\Http\Controllers\FinanceTripController::class, 'update']);
        Route::post('/trips/{trip}/void', [\App\Http\Controllers\FinanceTripController::class, 'void']);
        Route::get('/trips/{trip}/receipt', [\App\Http\Controllers\FinanceTripController::class, 'receipt']);
        // Caja (entrega 3; §34 a §36, §42, §75, §76, R14): cuentas, saldos y movimientos
        Route::get('/cash', [\App\Http\Controllers\FinanceCashController::class, 'index']);
        Route::get('/cash/dashboard', [\App\Http\Controllers\FinanceCashController::class, 'dashboard']); // §46, §48
        // Repartidores propios (R11): monto fijo o tarifario por distancia
        Route::get('/deliverers', [\App\Http\Controllers\FinanceDeliverersController::class, 'index']);
        Route::put('/deliverers/{user}', [\App\Http\Controllers\FinanceDeliverersController::class, 'update']);
        // Reportes (entrega 4; §53 a §58, §80, R18)
        Route::get('/reports', [\App\Http\Controllers\FinanceReportsController::class, 'index']);
        Route::post('/reports', [\App\Http\Controllers\FinanceReportsController::class, 'store']);
        Route::get('/reports-config', [\App\Http\Controllers\FinanceReportsController::class, 'config']);
        Route::put('/reports-config', [\App\Http\Controllers\FinanceReportsController::class, 'updateConfig']);
        Route::get('/export/excel', [\App\Http\Controllers\FinanceReportsController::class, 'export']);
        Route::get('/reports/{report}', [\App\Http\Controllers\FinanceReportsController::class, 'show']);
        Route::post('/reports/{report}/refresh', [\App\Http\Controllers\FinanceReportsController::class, 'refresh']);
        Route::get('/reports/{report}/pdf', [\App\Http\Controllers\FinanceReportsController::class, 'pdf']);
        Route::get('/reports/{report}/excel', [\App\Http\Controllers\FinanceReportsController::class, 'excel']);
        Route::post('/reports/{report}/whatsapp', [\App\Http\Controllers\FinanceReportsController::class, 'whatsapp']);
        Route::get('/cash/transactions', [\App\Http\Controllers\FinanceCashController::class, 'transactions']);
        Route::post('/cash/accounts', [\App\Http\Controllers\FinanceCashController::class, 'storeAccount']);
        Route::put('/cash/accounts/{account}', [\App\Http\Controllers\FinanceCashController::class, 'updateAccount']);
        Route::put('/cash/opening-balances', [\App\Http\Controllers\FinanceCashController::class, 'openingBalances']);
        Route::put('/cash/company-accounts/{companyAccount}', [\App\Http\Controllers\FinanceCashController::class, 'linkCompanyAccount']);
        // Movimientos a mano (entrega 3b; §37 a §41, §79, §83)
        Route::post('/cash/movements', [\App\Http\Controllers\FinanceCashController::class, 'storeMovement']);
        Route::post('/cash/movements/{movement}/void', [\App\Http\Controllers\FinanceCashController::class, 'voidMovement']);
        Route::get('/cash/movements/{movement}/receipt', [\App\Http\Controllers\FinanceCashController::class, 'movementReceipt']);
        // Agencias (entrega 3c; §43, §101 a §104, R16)
        Route::get('/agencies', [\App\Http\Controllers\FinanceCashController::class, 'agencies']);
        Route::post('/agencies/{agency}/settle', [\App\Http\Controllers\FinanceCashController::class, 'settle']);
        // Los demás pagos (entrega 3d; §28, §44, §45, §77)
        Route::get('/cash/payables', [\App\Http\Controllers\FinanceCashController::class, 'payables']);
        Route::get('/receivables', [\App\Http\Controllers\FinanceCashController::class, 'receivables']);
        Route::post('/receivables', [\App\Http\Controllers\FinanceCashController::class, 'storeReceivable']);
        Route::post('/receivables/{receivable}/collections', [\App\Http\Controllers\FinanceCashController::class, 'collect']);
        Route::post('/receivables/{receivable}/void', [\App\Http\Controllers\FinanceCashController::class, 'voidReceivable']);
        Route::post('/receivable-collections/{collection}/void', [\App\Http\Controllers\FinanceCashController::class, 'voidCollection']);
        Route::put('/refunds/{refund}/account', [\App\Http\Controllers\FinanceCashController::class, 'refundAccount']);
        // .250 (dinero-9 y dinero-13): de qué cuenta salió un vuelto de la empresa o un pago a un repartidor propio, y
        // «Registrar pago» al equipo (vendedoras y líder de editores) desde «Tu día»
        Route::put('/changes/{order}/account', [\App\Http\Controllers\FinanceCashController::class, 'changeAccount'])->whereNumber('order');
        Route::put('/rider-payouts/{payout}/account', [\App\Http\Controllers\FinanceCashController::class, 'riderPayoutAccount'])->whereNumber('payout');
        // .251: a qué cuenta entró el efectivo que entregó la caja del centro («Me lo entregaron»)
        Route::put('/center-cash/{movement}/account', [\App\Http\Controllers\FinanceCashController::class, 'centerCashAccount'])->whereNumber('movement');
        Route::post('/team-payments', [\App\Http\Controllers\FinanceTeamPaymentController::class, 'store']);
        Route::post('/team-payments/{payment}/void', [\App\Http\Controllers\FinanceTeamPaymentController::class, 'void'])->whereNumber('payment');
        // «Pagado a MRW y Zoom»: lo que se pagó por las guías de cada día sale de la caja, y la ganancia no cambia
        Route::get('/courier-payments', [\App\Http\Controllers\FinanceCourierPaymentController::class, 'index']);
        Route::post('/courier-payments', [\App\Http\Controllers\FinanceCourierPaymentController::class, 'store']);
        Route::put('/courier-payments/auto', [\App\Http\Controllers\FinanceCourierPaymentController::class, 'auto']);
        Route::post('/courier-payments/{payment}/refresh', [\App\Http\Controllers\FinanceCourierPaymentController::class, 'refresh'])->whereNumber('payment');
        Route::post('/courier-payments/{payment}/void', [\App\Http\Controllers\FinanceCourierPaymentController::class, 'void'])->whereNumber('payment');
        // El fondo de envíos (30/12/2026): lo que se le adelanta a una agencia para pagar en MRW y Zoom
        Route::get('/shipping-funds', [\App\Http\Controllers\ShippingFundController::class, 'index']);
        Route::post('/shipping-funds/topups', [\App\Http\Controllers\ShippingFundController::class, 'topUp']);
        Route::post('/shipping-funds/topups/{topup}/void', [\App\Http\Controllers\ShippingFundController::class, 'void'])->whereNumber('topup');
        Route::put('/shipping-funds/{fund}', [\App\Http\Controllers\ShippingFundController::class, 'update'])->whereNumber('fund');
        Route::get('/shipping-funds/{fund}/excel', [\App\Http\Controllers\ShippingFundController::class, 'excel'])->whereNumber('fund');
        Route::post('/recurring-expenses/{recurring}/payments', [\App\Http\Controllers\FinanceExpenseController::class, 'recurringPay']);
        Route::post('/recurring-payments/{payment}/void', [\App\Http\Controllers\FinanceExpenseController::class, 'recurringPaymentVoid']);
    });

    // "Cierres / Servicios" de la agencia (§22, §23, §38): sus semanas y subir su archivo, sin nada interno
    Route::middleware('role:Agencia')->group(function () {
        Route::get('/my-closures', [\App\Http\Controllers\MyClosureController::class, 'index']);
        Route::post('/my-closures/{closure}/upload', [\App\Http\Controllers\MyClosureController::class, 'upload']);
        // Su fondo de envíos (30/12/2026): cuánto tiene, cada guía que descontó y si le llegó cada carga
        Route::get('/shipping-fund', [\App\Http\Controllers\ShippingFundController::class, 'mine']);
        Route::get('/shipping-fund/excel', [\App\Http\Controllers\ShippingFundController::class, 'myExcel']);
        Route::post('/shipping-fund/topups/{topup}/answer', [\App\Http\Controllers\ShippingFundController::class, 'answer'])->whereNumber('topup');
        Route::get('/shipping-fund/topups/{topup}/receipt', [\App\Http\Controllers\ShippingFundController::class, 'receipt'])->whereNumber('topup');
    });

    // TEST NOTIFICATIONS (solo notifica al propio usuario)
    Route::post('/test/notifications', [\App\Http\Controllers\TestNotificationController::class, 'trigger']);

    Route::apiResource('statuses', \App\Http\Controllers\StatusController::class)->only(['index', 'show']);
    Route::apiResource('statuses', \App\Http\Controllers\StatusController::class)->except(['index', 'show'])->middleware('role:Admin,Master');

    /**---------------------
     * WEBHOOKS (OUTGOING) — solo Admin: pueden enviar datos de clientes a cualquier URL
     * ---------------------**/
    Route::apiResource('webhooks', \App\Http\Controllers\WebhookController::class)->middleware('role:Admin,Master');

    /**---------------------
     * LOGÍSTICA PROPIA (documento de Fran del 2026-10-21 y sus respuestas R1–R8). La configuración de los centros es
     * del Admin (§23); el turno, las órdenes y las alertas, del operador de su centro (§3, §4.2, §21).
     * ---------------------**/
    Route::middleware('role:Admin,Master')->prefix('logistics')->group(function () {
        Route::get('/centers', [\App\Http\Controllers\LogisticsCenterController::class, 'index']);
        Route::post('/centers', [\App\Http\Controllers\LogisticsCenterController::class, 'store']);
        Route::put('/centers/{center}', [\App\Http\Controllers\LogisticsCenterController::class, 'update']);
        Route::put('/centers/{center}/active', [\App\Http\Controllers\LogisticsCenterController::class, 'setActive']);
        Route::put('/centers/{center}/operators', [\App\Http\Controllers\LogisticsCenterController::class, 'syncOperators']);
        Route::post('/centers/{center}/exceptions', [\App\Http\Controllers\LogisticsCenterController::class, 'storeException']);
        Route::delete('/centers/{center}/exceptions/{exception}', [\App\Http\Controllers\LogisticsCenterController::class, 'destroyException']);
        Route::get('/centers/{center}/calendar-setup', [\App\Http\Controllers\LogisticsCenterController::class, 'calendarSetup']);
        Route::get('/centers/{center}/metrics', [\App\Http\Controllers\LogisticsMetricsController::class, 'show']);
        Route::get('/centers/{center}/review-sheet', [\App\Http\Controllers\LogisticsMetricsController::class, 'reviewSheet']);
        Route::post('/adjustments/{adjustment}/decide', [\App\Http\Controllers\LogisticsAdjustmentController::class, 'decide']);
        Route::post('/centers/{center}/cash/received', [\App\Http\Controllers\LogisticsShiftController::class, 'deliverCash']);
        Route::post('/centers/{center}/patterns', [\App\Http\Controllers\LogisticsCenterController::class, 'storePattern']);
        Route::put('/centers/{center}/patterns/{pattern}/disable', [\App\Http\Controllers\LogisticsCenterController::class, 'disablePattern']);
        Route::post('/centers/{center}/overrides', [\App\Http\Controllers\LogisticsCenterController::class, 'storeOverride']);
        Route::delete('/centers/{center}/overrides/{override}', [\App\Http\Controllers\LogisticsCenterController::class, 'destroyOverride']);
        Route::get('/settings', [\App\Http\Controllers\LogisticsCenterController::class, 'settings']);
        Route::put('/settings', [\App\Http\Controllers\LogisticsCenterController::class, 'updateSettings']);
        Route::get('/riders', [\App\Http\Controllers\LogisticsRiderController::class, 'index']);
        Route::put('/riders/{user}', [\App\Http\Controllers\LogisticsRiderController::class, 'update']);
        Route::post('/riders/{user}/test-push', [\App\Http\Controllers\LogisticsRiderController::class, 'testPush']);
    });
    Route::middleware('role:Admin,Master,Operador logístico')->prefix('logistics')->group(function () {
        Route::get('/my-centers', [\App\Http\Controllers\LogisticsShiftController::class, 'mine']);
        Route::get('/centers/{center}/board', [\App\Http\Controllers\LogisticsShiftController::class, 'show']);
        Route::get('/centers/{center}/orders', [\App\Http\Controllers\LogisticsShiftController::class, 'orders']);
        Route::post('/centers/{center}/shift/start', [\App\Http\Controllers\LogisticsShiftController::class, 'start']);
        Route::get('/centers/{center}/shift/pending', [\App\Http\Controllers\LogisticsShiftController::class, 'pending']);
        Route::post('/centers/{center}/shift/close', [\App\Http\Controllers\LogisticsShiftController::class, 'close']);
        Route::post('/centers/{center}/alerts/{alert}/resolve', [\App\Http\Controllers\LogisticsShiftController::class, 'resolveAlert']);
        Route::post('/road-reports/{report}/vote', [\App\Http\Controllers\LogisticsShiftController::class, 'voteRoadReport']);
        Route::get('/centers/{center}/calendar', [\App\Http\Controllers\LogisticsShiftController::class, 'calendar']);
        Route::get('/centers/{center}/riders', [\App\Http\Controllers\LogisticsRiderController::class, 'forCenter']);
        Route::post('/centers/{center}/riders/{user}/cash', [\App\Http\Controllers\LogisticsRiderController::class, 'receiveCash']);
        Route::get('/centers/{center}/payouts', [\App\Http\Controllers\LogisticsRiderController::class, 'payouts']);
        Route::post('/centers/{center}/riders/{user}/payout', [\App\Http\Controllers\LogisticsRiderController::class, 'payRider']);
        Route::get('/centers/{center}/route-proposals', [\App\Http\Controllers\LogisticsRouteController::class, 'proposals']);
        Route::get('/centers/{center}/adjustments', [\App\Http\Controllers\LogisticsAdjustmentController::class, 'index']);
        Route::get('/centers/{center}/adjustment-products', [\App\Http\Controllers\LogisticsAdjustmentController::class, 'products']);
        Route::post('/centers/{center}/adjustments', [\App\Http\Controllers\LogisticsAdjustmentController::class, 'store']);
        Route::post('/routes/approve', [\App\Http\Controllers\LogisticsRouteController::class, 'approve']);
        Route::post('/routes/{logisticsRoute}/reorder', [\App\Http\Controllers\LogisticsRouteController::class, 'reorder']);
        Route::get('/orders/{logisticsOrder}/candidates', [\App\Http\Controllers\LogisticsRiderController::class, 'candidates']);
        Route::get('/orders/{logisticsOrder}', [\App\Http\Controllers\LogisticsDispatchController::class, 'show']);
        Route::post('/orders/{logisticsOrder}/assign', [\App\Http\Controllers\LogisticsDispatchController::class, 'assign']);
        Route::post('/orders/{logisticsOrder}/to-agency', [\App\Http\Controllers\LogisticsDispatchController::class, 'toAgency']);
        Route::post('/orders/{logisticsOrder}/prepare', [\App\Http\Controllers\LogisticsDispatchController::class, 'prepare']);
        Route::post('/orders/{logisticsOrder}/ready', [\App\Http\Controllers\LogisticsDispatchController::class, 'ready']);
        Route::post('/orders/{logisticsOrder}/depart', [\App\Http\Controllers\LogisticsDispatchController::class, 'depart']);
        Route::post('/orders/{logisticsOrder}/hand-to-agency', [\App\Http\Controllers\LogisticsDispatchController::class, 'handToAgency']);
        Route::post('/orders/{logisticsOrder}/receive-return', [\App\Http\Controllers\LogisticsDispatchController::class, 'receiveReturn']);
        Route::post('/orders/{logisticsOrder}/review', [\App\Http\Controllers\LogisticsDispatchController::class, 'resolveReturn']);
        Route::post('/orders/{logisticsOrder}/transfer', [\App\Http\Controllers\LogisticsDispatchController::class, 'transfer']);
        Route::post('/incidents/{incident}/continue', [\App\Http\Controllers\LogisticsDispatchController::class, 'incidentContinue']);
        Route::post('/incidents/{incident}/interrupt', [\App\Http\Controllers\LogisticsDispatchController::class, 'incidentInterrupt']);
        Route::post('/novelties/{novelty}/comment', [\App\Http\Controllers\LogisticsDispatchController::class, 'commentNovelty']);
        Route::post('/novelties/{novelty}/resolve', [\App\Http\Controllers\LogisticsDispatchController::class, 'resolveNovelty']);
        Route::post('/novelties/{novelty}/escalate', [\App\Http\Controllers\LogisticsDispatchController::class, 'escalateNovelty']);
    });
    // La app del rider (logística propia, §22): solo lo suyo
    Route::middleware('role:Repartidor')->prefix('rider')->group(function () {
        Route::get('/me', [\App\Http\Controllers\RiderAppController::class, 'me']);
        Route::post('/device', [\App\Http\Controllers\RiderAppController::class, 'device']);
        Route::post('/locations', [\App\Http\Controllers\RiderAppController::class, 'locations']);
        Route::get('/offers', [\App\Http\Controllers\RiderAppController::class, 'offers']);
        Route::post('/offers/{offer}/seen', [\App\Http\Controllers\RiderAppController::class, 'seen']);
        Route::post('/offers/{offer}/confirm', [\App\Http\Controllers\RiderAppController::class, 'confirm']);
        Route::get('/assignment', [\App\Http\Controllers\RiderAppController::class, 'assignment']);
        Route::get('/novelty-types', [\App\Http\Controllers\RiderAppController::class, 'noveltyTypes']);
        Route::post('/assignment/{logisticsOrder}/novelty', [\App\Http\Controllers\RiderAppController::class, 'novelty']);
        Route::get('/incident-types', [\App\Http\Controllers\RiderAppController::class, 'incidentTypes']);
        Route::get('/road-reports', [\App\Http\Controllers\RiderAppController::class, 'roadReports']);
        Route::post('/road-reports', [\App\Http\Controllers\RiderAppController::class, 'roadReport']);
        Route::post('/road-reports/{report}/vote', [\App\Http\Controllers\RiderAppController::class, 'roadReportVote']);
        Route::post('/assignment/{logisticsOrder}/incident', [\App\Http\Controllers\RiderAppController::class, 'incident']);
        Route::post('/assignment/{logisticsOrder}/transfer', [\App\Http\Controllers\RiderAppController::class, 'transfer']);
    });
});


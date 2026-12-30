<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;
use App\Models\Setting;

try {
    // $open  = Setting::get('business_open_at', '09:00'); 
    $open = '09:00';
    
    Schedule::command('orders:assign-backlog')->dailyAt($open);
    Schedule::command('orders:check-waiting-location')->everyFiveMinutes();
    Schedule::command('orders:check-delayed')->everyMinute();
    Schedule::command('orders:check-novedad-timeout')->everyMinute();
    Schedule::command('shops:check-schedule')->everyMinute();

    Schedule::call(function () {
        app(\App\Services\Assignment\WeightedAssigner::class)->reset();
    })->dailyAt($open);

    // .233 (automatico-2; dueño, 14/12/2026: "candados de 5–10 min en tareas de cada minuto y 30–60 en las de cada
    // hora/noche"): ninguna tarea lleva el candado de 24 h de withoutOverlapping() sin minutos. Si el servidor se reinicia
    // justo cuando una corre, vuelve sola en 10 minutos (las de cada minuto), 15 (meta:sync), 30 (las de cada hora) o 60
    // (las de la noche). El nombre del candado no cambia: uno viejo ya pegado vence en su plazo de antes.
    // Fase 4: órdenes que esperan en "Nuevo" porque todas las vendedoras estaban en su máximo.
    Schedule::command('orders:assign-waiting')->everyMinute()->withoutOverlapping(10);
    // .240 (dueño, 14/12/2026): al abrir, los que escribieron por WhatsApp sin pedido y sin vendedora (o con la suya
    // desactivada) reciben una del turno. Se apaga con «Repartir al abrir» en «WhatsApp CRM» (solo el Admin)
    Schedule::command('whatsapp:repartir-leads')->everyMinute()->withoutOverlapping(10)->runInBackground();
    // Alerta de saturación de las vendedoras respecto de su grupo (spec de la Líder §9)
    Schedule::command('groups:check-saturation')->everyMinute()->withoutOverlapping(10);
    // Órdenes que esperan agencia porque todas las de su ciudad estaban llenas (tarea 6)
    Schedule::command('orders:assign-agencies')->everyMinute()->withoutOverlapping(10);
    // Órdenes que esperaban que su ciudad volviera a trabajar: apagada o fuera de horario (Fran, 2026-10-17)
    Schedule::command('agencies:release-waiting')->everyMinute()->withoutOverlapping(10);
    // .198 (dueño, 04/12/2026): lo que lleva más de 30 días en "Sin Stock" se cancela solo, de noche (los que pagaron, no)
    Schedule::command('orders:cancel-old-sin-stock')->dailyAt('03:10')->withoutOverlapping(30);
    // Logística propia (Fran, 21/10): sin operador y órdenes que esperan ventana. Una pasada por minuto hasta que el
    // proceso de supervisor (logistics:tick --loop) corra las rondas de 90 s (paso S4 del plan)
    Schedule::command('logistics:tick')->everyMinute()->withoutOverlapping(10); // .233: candado de 10 min
    // .106 (dueño, 2026-11-05): el PDF del producto al cliente 10 min después de Entregado, con la ventana de 24 h abierta
    Schedule::command('whatsapp:delivery-pdfs')->everyMinute()->withoutOverlapping(10)->runInBackground();
    // .168 (dueño, 2026-11-21): a quien pagó por adelantado en el formulario, el aviso de fuera de horario y "ya confirmamos tu pago"
    Schedule::command('tienda:confirmar-pagos')->everyMinute()->withoutOverlapping(10)->runInBackground();
    // tienda-11 (dueño, 14/12/2026): el vigilante de las landings con campaña prendida, cada 10 minutos, de día y de noche (su
    // candado vence antes de la vuelta siguiente; en la misma vuelta, la campaña del Resto de Venezuela de lo que no se puede mandar
    // por encomienda: dueño, 22/12/2026); y cada mañana, cuándo vence el dominio de la tienda (avisa 30, 7 y 1 día antes)
    Schedule::command('tienda:vigilar')->everyTenMinutes()->withoutOverlapping(9)->runInBackground();
    Schedule::command('tienda:dominios')->dailyAt('06:10')->withoutOverlapping(30);
    // El formulario sin terminar (5A, dueño 15/12/2026): 15 minutos sin tocarlo y sin pedido = «sin terminar»; un pedido de ese
    // teléfono lo cierra; a los 7 días se borran sus datos. No le escribe a nadie
    Schedule::command('tienda:sin-terminar')->everyMinute()->withoutOverlapping(10)->runInBackground();
    // El chat en las landings (paso 2; dueño 15/12/2026, pregunta 4, la A): cada mañana, «¿Vende más con el chat?» de cada
    // producto que se mide en la mitad de las visitas: igual o más pasa solo a todos; un 15 % menos se apaga solo. Avisa
    Schedule::command('tienda:chat-veredicto')->dailyAt('06:00')->withoutOverlapping(30);
    // El chat en las landings (paso 3; dueño 15/12/2026, pregunta 2, la A): a quien dejó su WhatsApp porque el chat no supo
    // responderle, la plantilla duda_del_chat con la tienda abierta; lo atiende la vendedora del turno cuando contesta. Con
    // «Escribirle solo por WhatsApp» apagado no manda nada
    Schedule::command('tienda:chat-whatsapp')->everyMinute()->withoutOverlapping(10)->runInBackground();
    // CLIENTE (S4 + S9): «¿Te lo entregaron?» (1 a 3 horas después de cancelar lo que salió) y «Antes de recibir» (al pasar a
    // «En ruta», pago móvil). Con los interruptores apagados no manda nada
    Schedule::command('clientes:mensajes')->everyMinute()->withoutOverlapping(10)->runInBackground();
    // La IA como primera línea, etapa B («Confirmar con el botón», dueño 15/12/2026): lo listo pasa a «Asignar a agencia» al
    // abrir y lo que espera más de 1 hora de trabajo pasa a su vendedora. Con el interruptor apagado no hay nada que hacer
    Schedule::command('atencion:confirmar')->everyMinute()->withoutOverlapping(10)->runInBackground();
    // La IA en WhatsApp, etapa D («La IA atiende sola», de noche y en lo simple; dueño 15/12/2026): contesta sola lo que marcó el
    // dueño y deja lo demás para la vendedora al abrir; la que no tuvo contestación en 1 hora de trabajo pasa a su vendedora.
    // Cada respuesta puede esperar a la IA hasta 30 segundos: su propio candado. Con el interruptor apagado no hay nada que hacer.
    // Etapa E («La IA atiende a todos»): el mismo comando atiende también en horario los temas que el dueño soltó, y cada 10
    // minutos mira el freno por tema (si un tema empeora, se apaga solo y sale en «Tu día»)
    Schedule::command('atencion:responder-sola')->everyMinute()->withoutOverlapping(15)->runInBackground();
    // CLIENTE (S5): lo retenido en los cierres de las agencias, una vez al día (no en vivo: la agencia no debe saber cuándo
    // habló un cliente). Lo decidido se suelta en el momento
    Schedule::command('clientes:mensajes --retener')->dailyAt('05:00')->withoutOverlapping(30);
    // Conciliación de pagos digitales: cada mañana, la del día anterior (documento de Fran del 2026-10-06, §12)
    Schedule::command('reconciliation:prepare')->dailyAt('06:00');
    // Meta Ads, solo lectura (documento de Fran del 2026-10-08, Módulo 2): cada 30 minutos (§7), y los días recientes
    // otra vez porque Meta corrige las compras atribuidas (§25)
    // .233: candado de 15 min, debajo de los 30 de su vuelta (un candado pegado nunca le quita una), como su worker
    Schedule::command('meta:sync')->everyThirtyMinutes()->withoutOverlapping(15);
    // .233 (meta-ads-1; dueño, 14/12/2026: "relectura a las 4:10 (domingos 4:40), espera su turno y avisa en «Tu día» si no
    // corrió"): a las 04:00 y 04:30 caía en el mismo minuto que la lectura de cada 30 minutos y casi nunca corría. Ahora
    // tiene su propio «único» en la cola y, si hay otra lectura de la conexión corriendo, espera su turno
    // (SyncMetaConnection::WAIT_TURNS). Si un día no corre, lo avisa «Tu día» (Meta\RecheckWatch).
    Schedule::command('meta:sync --recheck=7')->dailyAt('04:10');
    Schedule::command('meta:sync --recheck=30')->weeklyOn(0, '04:40');
    // Los trabajos de Meta van por su propia cola: los procesa este worker de corta vida, uno a la vez, y no los
    // workers de siempre (que leen los comprobantes de pago). Termina cuando la cola queda vacía.
    Schedule::command('queue:work --queue=meta --stop-when-empty --tries=1 --timeout=85 --max-time=540')
        ->everyMinute()->withoutOverlapping(15)->runInBackground();
    // .234 (dinero-2, dueño 14/12/2026): «Revisar otra vez» (uno por uno o «Revisar otra vez todos») va por su propia fila.
    // La lee este worker de corta vida, uno a la vez: no atrasa los avisos en vivo de la cola de siempre y funciona aunque el
    // worker fijo esté parado. No hay que reiniciarlo al publicar
    Schedule::command('queue:work --queue=receipts-retry --stop-when-empty --tries=3 --timeout=80 --max-time=540')
        ->everyMinute()->withoutOverlapping(15)->runInBackground();
    // Tarifas de delivery (Módulo 3 de Fran): las rutas de Google Routes y los enlaces de Maps van por su propia cola,
    // con un worker de corta vida como el de Meta. Cada hora se reintenta lo que Google no pudo responder (§42).
    Schedule::command('queue:work --queue=delivery --stop-when-empty --tries=3 --timeout=40 --max-time=300')
        ->everyMinute()->withoutOverlapping(10)->runInBackground();
    Schedule::command('delivery:retry')->hourly()->withoutOverlapping(30); // .233: candado de 30 min
    // Cierres semanales de las agencias (§20): al terminar la semana se abre el de cada agencia con carreras. Cada hora,
    // por si el servidor estuvo apagado el lunes. El archivo se procesa en su propia cola (la IA puede tardar).
    Schedule::command('delivery:closures')->hourly()->withoutOverlapping(30); // .233: candado de 30 min
    Schedule::command('queue:work --queue=closures --stop-when-empty --tries=1 --timeout=420 --max-time=500')
        ->everyMinute()->withoutOverlapping(15)->runInBackground();
    // El «Manual de atención» (la IA lee conversaciones de las vendedoras cuando el dueño lo pide): su propia fila, un trabajo
    // por conversación (cada uno hasta 2 minutos). Termina cuando no hay nada; nunca corre solo de noche
    Schedule::command('queue:work --queue=attention --stop-when-empty --tries=1 --timeout=120 --max-time=600')
        ->everyMinute()->withoutOverlapping(15)->runInBackground();
    // Medir los videos de los creativos y mirarlos con la IA (PLAN-CALIDAD-DE-CREATIVOS, pasos 17 y 19): su propia conexión, porque un trabajo
    // puede tardar minutos. Con los dos apagados en los ajustes, no hay nada en la fila. De a un video por fila
    Schedule::command('queue:work creatives --queue=creatives --stop-when-empty --tries=1 --timeout=300 --max-time=540')
        ->everyMinute()->withoutOverlapping(15)->runInBackground();
    Schedule::command('queue:work creatives --queue=creatives-ai --stop-when-empty --tries=1 --timeout=420 --max-time=540')
        ->everyMinute()->withoutOverlapping(18)->runInBackground();
    // Finanzas (Módulo 4 de Fran): la economía de cada orden se recalcula al minuto de cualquier cambio, y cada noche
    // se marcan todas por si algún cambio no pasó por los observers
    Schedule::command('finance:rebuild')->everyMinute()->withoutOverlapping(10)->runInBackground();
    Schedule::command('finance:rebuild --mark-all')->dailyAt('03:30');
    // Libro de lotes (entrega 2): reproduce los movimientos de inventario nuevos con FIFO por lote
    Schedule::command('finance:lots')->everyMinute()->withoutOverlapping(10)->runInBackground();
    // El costo sale solo de las compras registradas (2026-10-31): antes del recálculo de la noche, los lotes que no son de
    // una compra toman el costo de la última compra de su producto
    Schedule::command('finance:lots --recost')->dailyAt('03:20')->withoutOverlapping(10);
    // .200 (dueño, 05/12/2026): cada noche se revisa que el inventario cuadre (el libro, las tallas, lo que está en revisión,
    // los negativos y la ciudad de cada agencia); lo nuevo sale en "Tu día"
    Schedule::command('inventory:audit --check')->dailyAt('03:40')->withoutOverlapping(30);
    // .201 (dueño, 05/12/2026: "las piezas deberían ser liberadas lo más rápido posible"): cada hora vuelven a la venta las
    // piezas de "Programado para otro día" y las que llevan más de 48 horas apartadas en la bodega (desde el punto cero)
    Schedule::command('orders:soltar-apartados')->hourly()->withoutOverlapping(30);
    // .202 (dueño, 05/12/2026): lo por devolver. Al cierre de cada agencia, el aviso de lo que falta; lo vencido, un
    // recordatorio cada hora mientras la agencia trabaja
    Schedule::command('custody:tick')->everyFifteenMinutes()->withoutOverlapping(10);
    // S7 (dueño, 15/12/2026: «Sin devolver, no sale»): cada hora, la pieza que espera tu decisión más de 48 horas deja de frenar
    // a su motorizado y te avisa una vez (solo con el freno encendido)
    Schedule::command('riders:avisos')->hourlyAt(7)->withoutOverlapping(30);
    // .203 (dueño, 05/12/2026): la foto diaria del stock (por almacén, producto y talla) para Reabastecimiento; la primera
    // noche rellena los 60 días anteriores
    Schedule::command('inventory:foto-diaria')->dailyAt('23:55')->withoutOverlapping(30);
    // .205 (dueño, 05/12/2026: "que cuenten todos los sábados al finalizar la jornada"): el conteo de cada agencia
    Schedule::command('inventory:conteos')->everyFifteenMinutes()->withoutOverlapping(10);
    // El reseteo del inventario (dueño, 23/12/2026): el aviso, el cierre de las 11:30 p. m. y el inventario completo de la mañana siguiente
    Schedule::command('inventory:reseteo')->everyFiveMinutes()->withoutOverlapping(30);
    // .207 (dueño, 05/12/2026: "que el agente de ia vea cualquier cosa sospechosa y me haga un reporte en mi calendario"): el
    // vigilante del inventario, después de la revisión del libro (03:40)
    Schedule::command('inventory:vigilar')->dailyAt('04:30')->withoutOverlapping(60);
    // .208 (dueño, 05/12/2026): el sistema aprende: el riesgo, el conteo sorpresa de los miércoles y la radiografía de los lunes
    Schedule::command('inventory:aprender')->dailyAt('05:30')->withoutOverlapping(60);
    // Versión D (dueño, 23/12/2026): lo pagado a MRW y Zoom se registra solo, de la cuenta que eligió. Antes del repaso de la caja (03:45)
    Schedule::command('finance:courier-pay')->dailyAt('03:05')->withoutOverlapping(30);
    // El fondo de envíos (dueño, 30/12/2026): lo que no se descontó en el momento, en el repaso de cada hora
    Schedule::command('finance:shipping-fund')->hourlyAt(50)->withoutOverlapping(30);
    // Caja (entrega 3): los movimientos automáticos se cuadran solos con su origen; cada noche se revisan todos
    Schedule::command('finance:cash --resync')->dailyAt('03:45')->withoutOverlapping(60);
    // .85 (dueño, 2026-11-03, desde Portugal: "necesito que el reporte se haga todos los días a la 12:30 AM para que cuando
    // yo me levante ya esté listo"): el análisis a las 00:30 de Caracas (4:30 en Portugal), con el día anterior ya cerrado
    // (meta:sync trae ayer y hoy cada 30 minutos). Antes, en orden: el CPA y los estados de los creativos.
    // CPA objetivo y break-even reales, cada día antes del análisis de campañas (pedido del dueño, 2026-10-30)
    Schedule::command('finance:cpa')->dailyAt('00:15')->withoutOverlapping(60); // .233: candado de 60 min
    // Etapa 5, paso 2a: los estados automáticos de los creativos, con días cerrados y el CPA del día ya calculado
    Schedule::command('meta:creative-statuses')->dailyAt('00:20')->withoutOverlapping(60); // .233: candado de 60 min
    // .131: el historial de cambios con su hipótesis, antes del análisis
    Schedule::command('meta:changes')->dailyAt('00:25')->withoutOverlapping(30);
    // Etapa 5, paso 3a: el análisis de campañas del día, después del CPA y de los estados
    Schedule::command('meta:analyze')->dailyAt('00:30')->withoutOverlapping(30);
    // .48b: los reportes del negocio del asistente (los días de las revisiones del calendario), con el CPA y Meta al día.
    // .85: a las 00:45, después del análisis
    Schedule::command('metrics:report')->dailyAt('00:45')->withoutOverlapping(30);
    // «Qué automatizar» (dueño, 24/12/2026): los lunes, la IA les busca la manera a sus notas que se repiten y a lo que pidió
    Schedule::command('calendar:automatizar')->weeklyOn(1, '01:10')->withoutOverlapping(30);
    // .153: el día de pago (el 15 y el último), la comisión del líder de editores queda congelada
    Schedule::command('editors:comision')->dailyAt('00:50')->withoutOverlapping(30);
    // .55: los videos de los creativos ganadores (con sus estados de las 00:20 al día), hasta 40 por día.
    // .105 (dueño, 2026-11-05: "apágala también por el momento"): apagada mientras Meta no dé permiso para bajar los
    // videos (#10 en los 158). Para encenderla otra vez: VideoTranscriber::SCHEDULED = true.
    if (\App\Services\Meta\Videos\VideoTranscriber::SCHEDULED) {
        Schedule::command('meta:transcribe')->dailyAt('07:30')->withoutOverlapping(60);
    }
    // Reportes (entrega 4): los automáticos (diario D-3, semanal, mensual, §53 a §55) se generan solos cuando les toca;
    // cada noche, después de recalcular las órdenes, los recientes sacan versión nueva si cambiaron sus cifras (§20, §21)
    // `.48c` (decisión del dueño, 2026-10-31): apagados. Los reemplazan los reportes del negocio del asistente
    // (metrics:report). Los viejos quedan en Finanzas › Reportes, y ahí se puede hacer uno a mano.
    // Schedule::command('finance:reports')->everyTenMinutes()->withoutOverlapping(30)->runInBackground();
    // Schedule::command('finance:reports --refresh')->dailyAt('04:15')->withoutOverlapping(90);
    // Módulo 5 (entrega 4): autoevaluación de los planes que terminaron su horizonte (§98)
    Schedule::command('replenishment:medir')->dailyAt('04:00')->withoutOverlapping(60); // .214: el plan se mide solo y los días de stock de todo el sistema
    Schedule::command('replenishment:evaluate')->dailyAt('05:00')->withoutOverlapping(60);
    // Dueño, 24/12/2026: la mercancía de cada viaje se pide el día de trabajo anterior. Ese día, el plan sale solo a las 7:00 a. m.
    // y el sistema avisa si algo va mal: quién no contestó, qué no tiene nadie y qué no llegó
    Schedule::command('replenishment:auto-plan')->dailyAt('07:00')->withoutOverlapping(30);
    foreach (['10:00', '12:00', '17:00'] as $at) {
        Schedule::command('replenishment:order-day')->dailyAt($at)->withoutOverlapping(15);
    }

} catch (\Throwable $e) {
    // Fail silently if DB not ready
}

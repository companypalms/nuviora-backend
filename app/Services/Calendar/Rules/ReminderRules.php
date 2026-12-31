<?php

namespace App\Services\Calendar\Rules;

use App\Services\Calendar\CalendarSettings;
use App\Services\Editors\CommissionRules;
use App\Services\Storefront\CourierCampaignRules;
use App\Services\Storefront\ShopifyPermitRules;
use App\Services\Storefront\StoreWatchRules;
use Carbon\CarbonImmutable;

/**
 * Los recordatorios que el calendario pone solo (Etapa 3, paso 2; entrevista del dueño del 2026-10-29). PHP puro: qué es
 * cada uno, cuándo toca, qué dice en cada fecha y cuándo se tilda solo, a partir de los datos que le pasan (los lee
 * Readers\ReminderFacts).
 *
 * - Todos los días (de lunes a sábado), la rutina: la tasa, la conciliación, lo que hay por aprobar, el inventario bajo y
 *   los números de los últimos 3 días. No se acumulan: la de hoy reemplaza a la de ayer.
 * - Los jueves, la semana pasada (ya llegaron los cierres de las agencias); el día 8, el mes pasado; el último día hábil
 *   del mes, las metas del mes siguiente. Estos sí quedan atrasados si no se hacen.
 * - Los pagos de la semana (paso 3): los lunes, a las vendedoras (lo que ganó cada una de lunes a domingo, como en su
 *   pantalla de Ganancias); los miércoles, a las agencias (sus cierres de la semana pasada). Los gastos fijos de Finanzas
 *   van aparte (ExpenseRules).
 * - Se tildan solos cuando el sistema ve que ya está hecho (la tasa guardada, nada por conciliar, nada por aprobar, nada en
 *   rojo, las metas puestas). Las revisiones de números las tilda el dueño.
 * - `.67`: Meta Ads y los editores van en su propio bloque (group "meta"): el análisis de campañas, los encargos por
 *   aprobar, las entregas que esperan al dueño, que los editores vayan al día y la banca; y cada semana, el trabajo de los
 *   editores (lunes) y lo que aprendimos (sábado). Lo que dicen lo arma MetaReminderRules.
 * - `.116`: el ángulo que propone la IA, solo cuando hay uno por decidir (hidden: los demás días no sale).
 * - `.243` (tienda-11 y tienda-12): la landing que no abre (todos los días, también el domingo, sin contar para la racha), el dominio
 *   por vencer y volver a la landing anterior cuando su test perdió (solo si hay algo).
 * - `.153`: el 15 y el último, la comisión del líder de editores de esa quincena (Editors\Commissions); antes del 14/11 o
 *   sin líder, no sale.
 * - `.233`: la relectura de madrugada de Meta, solo el día que no corrió bien (hidden los demás días).
 * - La ficha obligatoria (.238; dueño, 15/12/2026): «Completa la ficha de …», solo cuando a un producto que se anuncia le falta (y
 *   tildada el día que completaste la última).
 * - .244: las órdenes abiertas que siguen con una cuenta de pago móvil desactivada, solo si hay alguna.
 * - .249 (inventario-12): los traslados olvidados (más de 2 días en tránsito o más de 3 pendientes), solo si hay alguno.
 * - .250 (dinero-13 = calendario-6): «Pagar a las vendedoras» y la comisión del líder de editores traen «Registrar
 *   pago» por persona y se tildan solas cuando cada una tiene su pago (a mano ya no: Calendar::PAID_BY_PAYMENT). Y
 *   (dinero-9) «Caja: … sin cuenta», solo si hay algún vuelto de la empresa o pago a un repartidor que no dice de qué cuenta
 *   salió, o (.251) una entrega de la caja del centro que no dice a qué cuenta entró.
 * - (.263) La IA en WhatsApp, etapa E («La IA atiende a todos»): «La IA dejó de atender un tema», solo el día que el freno
 *   apagó solo un tema porque empeoró (más pedidos que se caen, quejas o pases a una persona). Todos los días, también el domingo.
 * - Nunca «Agotado» (dueño, 22/12/2026): «Apaga la campaña del Resto de Venezuela de X», solo si no hay para mandar por encomienda.
 *   Todos los días, también el domingo.
 */
final class ReminderRules
{
    /** El día de la semana de la revisión semanal se puede cambiar (de lunes a sábado). */
    public const DEFAULT_WEEKDAY = 4;

    /** Los que son "cada semana" y su día por defecto (el dueño los puede mover de lunes a sábado). */
    public const WEEKDAY_RULES = ['sellers_pay' => 1, 'agencies_pay' => 3, 'review_week' => self::DEFAULT_WEEKDAY, 'editors_week' => 1, 'learnings_week' => 6];

    public const RULES = [
        // .250 (dinero-13 = calendario-6): se tilda sola cuando cada vendedora tiene su pago registrado
        'sellers_pay' => [
            'type' => 'payment', 'group' => null, 'repeat' => 'weekly', 'accumulates' => true, 'auto' => true,
            'title' => 'Pagar a las vendedoras',
            'help' => 'Lo que ganó cada vendedora de lunes a domingo de la semana pasada: sus comisiones, sus upsells y, si es líder, su parte del grupo (lo mismo que ve cada una en Ganancias). Con «Registrar pago» anotas cuánto le pagaste, cuándo y de qué cuenta: sale de la caja y la ganancia no cambia, porque la comisión ya se restó al entregar. Cuando todas tienen su pago, esto se tilda solo.',
            'link' => null,
        ],
        'agencies_pay' => [
            'type' => 'payment', 'group' => null, 'repeat' => 'weekly', 'accumulates' => true, 'auto' => true,
            'title' => 'Pagar a las agencias',
            'help' => 'El cierre de la semana pasada de cada agencia: lo que el sistema calculó y lo que cobra. Se paga desde Cierres de agencias; cuando todas quedan "Pagado", esto se tilda solo.',
            'link' => '/admin/cierres-agencias',
        ],
        // .153 (dueño, 2026-11-17: "la comisión se la pago cada 15 y último, por lo que tenemos que coordinar bien eso")
        'editor_leader_pay' => [
            'type' => 'payment', 'group' => null, 'repeat' => 'twice_monthly', 'accumulates' => true, 'auto' => true,
            'title' => 'Pagar la comisión del líder de editores',
            'help' => 'La ganancia neta de los productos de su grupo en la quincena (la de Reportes del negocio), menos el 10 %, por el 1 % (se cambian en Finanzas › Configuración). Se congela la madrugada del día de pago: lo que esa quincena suma después (los pedidos que se entregan más tarde) se le suma a la siguiente. Con «Registrar pago» anotas cuánto le pagaste, cuándo y de qué cuenta: sale de la caja. Cuando todos los líderes tienen su pago, esto se tilda solo y él ve «¡Cobrada!». Él solo ve su comisión.',
            'link' => null,
        ],
        'rate' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Revisar la tasa del día',
            // .223: también la de Shopify, si cobras por adelantado en el formulario de la tienda
            'help' => 'Los montos en bolívares salen de esta tasa. Si quedó vieja, se cobra de menos (o de más) en cada pedido. Si cobras por adelantado en el formulario, pon la misma Binance en Shopify: «Formulario de la tienda» › «La tasa de hoy» te dice si se alejan (más de 5 %: cada pago por adelantado va a «Por aprobar»).',
            'link' => '/admin/tasa-y-pagos',
        ],
        'reconciliation' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Conciliación',
            'help' => 'Confirma con los extractos del banco que los pagos digitales (pago móvil, Zelle, Binance…) llegaron de verdad. Lo que no aparece en el extracto puede ser un comprobante falso.',
            'link' => '/conciliacion',
        ],
        'approvals' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Comprobantes y vueltos por aprobar',
            // .234 (dinero-16): lo que frena y lo que solo avisa, por separado
            'help' => 'Los comprobantes que frenan la entrega no dejan entregar esa orden hasta que los apruebes o se revisen otra vez; los que solo avisan (fecha vieja, otro banco, pagó un poco de más, foto repetida) no frenan nada. Un vuelto por validar frena la orden; uno por pagar espera que se le devuelva al cliente.',
            'link' => '/por-aprobar',
        ],
        // .250 (dinero-9 y dinero-13; lo pidió el revisor: todo le llega al dueño dentro del sistema): los vueltos de la
        // empresa y los pagos a los repartidores propios que no dicen de qué cuenta salió el dinero (solo sale si hay alguno; se
        // va solo cuando no queda ninguno). Con la .251, también el efectivo que entregó la caja del centro sin decir a qué cuenta
        'cash_without_account' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Vueltos, pagos, reembolsos y entregas sin cuenta',
            'help' => 'Vueltos de la empresa, pagos a los repartidores propios y reembolsos a clientes que no dicen de qué cuenta salió el dinero, y el efectivo que te entregó la caja del centro que no dice a qué cuenta entró. Mientras no lo digas, la caja (y lo que puedes destinar a comprar inventario) no cuadra con lo que hay de verdad. Se elige en Finanzas › «Caja».',
            'link' => '/finanzas?tab=cash',
        ],
        // .234 (dinero-3 = ia-2; dueño, 14/12/2026): si OpenAI falla, las entregas siguen frenadas, pero aquí se dice (solo
        // sale si hoy falló alguna vez). Nunca se tilda solo: lo marca el dueño ('auto' false: no dice «se tilda solo»)
        'ai_failures' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => false,
            'title' => 'La IA falló hoy',
            'help' => 'OpenAI no contestó: puede ser la clave, el saldo o que OpenAI está caído. Mientras falle, los comprobantes quedan «Sin revisar» y, con la revisión en «Frena la entrega», esas entregas siguen frenadas hasta que los revises otra vez o los apruebes; los encargos, el análisis y los reportes salen con plantilla o con los números.',
            'link' => '/por-aprobar',
        ],
        // .234 (dinero-2): el trabajador de la cola que lee los comprobantes está parado o muy atrasado (solo sale si algún
        // comprobante lleva más de 10 minutos «Revisando» en la fila de siempre; se va solo)
        'receipts_reader' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'El lector de comprobantes no está corriendo',
            'help' => 'El programa del servidor que lee los comprobantes con la IA está parado o muy atrasado. Mientras tanto, con la revisión en «Frena la entrega», esas entregas siguen frenadas: «Revisar otra vez» en el pedido los lee por otra fila, o apruébalos en «Por aprobar» › «Comprobantes» si el pago está bien. Hay que volver a prenderlo en el servidor: avísale a Claude.',
            'link' => '/por-aprobar',
        ],
        // El formulario sin terminar (5B, dueño 15/12/2026): solo lo que pide tu mano, el día que pasa (ninguna tarea diaria): el
        // freno que apagó los mensajes, una plantilla que Meta pausó, n8n que no manda y el veredicto del grupo sin mensajes. Lo lee
        // Storefront\AbandonedMessages::alerts; lo marca el dueño
        'abandoned_messages' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => false,
            'title' => 'Mensajes del formulario sin terminar',
            'help' => 'Los mensajes de WhatsApp a quien dejó el formulario de la tienda sin terminar. Solo sale el día que se apagaron solos (muchos «No, gracias» o la nota de tu número en Meta bajó), que Meta pausó una de sus plantillas, que n8n no está mandando (prendidos, pero sin el flujo conectado o sin mandar) o que el grupo sin mensajes dio su veredicto. Lo decides en «Formulario de la tienda» › «Formularios sin terminar».',
            'link' => '/formulario-tienda',
        ],
        // .263, la IA en WhatsApp, etapa E («La IA atiende a todos»; el dueño, 15/12/2026): el freno por tema. Solo sale cuando un
        // tema que atendía la IA empeoró contra lo medido antes y se apagó solo: ese día y, si el dueño no lo marcó después del
        // freno, los siguientes (hasta 7: AlwaysAttendant::brakesForDay; el freno corre a toda hora, también de noche). La IA atiende
        // también los domingos: sale todos los días y no cuenta para la racha. Lo marca el dueño (nunca se vuelve a prender solo)
        'ai_topic_brake' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'all_days', 'accumulates' => false, 'auto' => false, 'streak' => false,
            'title' => 'La IA dejó de atender un tema',
            'help' => 'Un tema del Manual de atención que la IA atendía siempre empeoró contra lo que se midió antes de soltarlo (se cayeron más pedidos, hubo más quejas o más clientes pidieron una persona después de su respuesta) y se apagó solo: esos mensajes vuelven a las vendedoras, de día y de noche. El resto de los temas sigue igual. Si pasó de noche, sale también al día siguiente, hasta que lo marques. Míralo en «IA en WhatsApp» › «Atiende a todos»: tú decides si lo corriges en el manual, lo dejas apagado o lo vuelves a soltar.',
            'link' => '/ia-whatsapp?tab=todos',
        ],
        // .161: los clientes del chat de la tienda que dejaron su WhatsApp (solo sale si hay alguno esperando). El chat en las
        // landings, paso 3: con «Escribirle solo por WhatsApp» prendido, solo los que el sistema no pudo escribir
        'store_chat_callbacks' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Responder a los clientes del chat',
            'help' => 'El chat de la tienda no supo responderles y dejaron su WhatsApp: esperan que una asesora les escriba en el horario de atención. Con «Escribirle solo por WhatsApp» prendido, solo salen aquí los que el sistema no pudo escribir (con el motivo).',
            'link' => '/chat-tienda',
        ],
        // tienda-11 (dueño, 14/12/2026: el vigilante de las landings): solo sale si una landing con campañas prendidas no abre
        // (o si hoy volvió a abrir: tildada sola). Dueño, 15/12/2026 (los avisos del sistema el domingo, opción a): sale también
        // el domingo ('all_days') y no cuenta para la racha ('streak' false), porque no es trabajo del dueño. Apagado,
        // Storefront\StoreWatch no revisa las landings ni suena su campanita.
        'store_down' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'all_days', 'accumulates' => false, 'auto' => true, 'streak' => false,
            'title' => 'La landing no abre',
            'help' => 'Cada 10 minutos, de día y de noche, el sistema abre la landing de cada producto con campañas prendidas. Si no abre en dos revisiones seguidas (no responde, da error, pide contraseña o muestra una página que no es tu tienda), te avisa aquí y en la campanita: mientras no abra, los anuncios gastan sin traer pedidos. Se tilda sola cuando vuelve a abrir y se va si apagas sus anuncios; si la tildas y después se cae otra, vuelve a salir. Si Shopify frena la revisión porque es automática, no quiere decir que esté caída: si pasan 3 horas así, te lo dice una sola vez, con calma, aquí y en la campanita. Sale también el domingo y no cuenta para tu racha: no es trabajo tuyo. Si lo apagas, el sistema deja de revisar tus landings.',
            'link' => '/meta-ads/landings',
        ],
        // Nunca «Agotado» (dueño, 22/12/2026: «me debe aparecer una alerta y una tarea en mi calendario… para apagar la campaña que
        // va al resto de venezuela»): solo sale si un producto no se puede mandar por encomienda y su campaña del Resto de
        // Venezuela sigue prendida (o si hoy se resolvió: tildada sola). Como «La landing no abre», los anuncios gastan sin traer
        // pedidos: también el domingo, y no cuenta para la racha. Apagado, Storefront\CourierCampaigns no mira ni suena
        'courier_campaign' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'all_days', 'accumulates' => false, 'auto' => true, 'streak' => false,
            'title' => 'Apagar la campaña del Resto de Venezuela',
            'help' => 'Cuando ninguna ciudad que manda encomiendas tiene un producto, el resto del país no lo puede pedir en tu tienda. Si su campaña del Resto de Venezuela sigue prendida, gasta sin traer pedidos: te avisa aquí y una vez en la campanita para que la apagues en Meta (el sistema no apaga nada solo). Se tilda sola cuando apagas la campaña o vuelve a haber; si la tildas y después pasa con otro producto, vuelve a salir. Sale también el domingo y no cuenta para tu racha. No avisa de un producto «En testeo» que se pide sin stock, ni con las encomiendas apagadas.',
            'link' => '/meta-ads',
        ],
        // tienda-11: el aviso 30, 7 y 1 día antes de que venza el dominio de la tienda, o una vez si en 7 días no se pudo leer la
        // fecha (solo sale el día del aviso). Lo marca el dueño (auto false: no dice «se tilda solo»). Apagado,
        // Storefront\StoreDomains no lee las fechas ni avisa.
        'store_domain' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => false,
            'title' => 'Renovar el dominio',
            'help' => 'Si el dominio de tu tienda vence, la tienda deja de abrir y los anuncios siguen gastando (pasó el 05/12/2026). Cada mañana el sistema lee en el registro del dominio cuándo vence y te avisa 30, 7 y 1 día antes (si cae domingo, el sábado). Si en 7 días no logra leer la fecha, te avisa una vez para que la mires donde lo compraste. Si lo apagas, deja de avisar.',
            'link' => null,
        ],
        // El permiso de Shopify (dueño, 23/12/2026): 7 y 1 día antes de que venza la firma de cada dominio (solo sale el día del
        // aviso). Se va solo al pegar la nueva. Apagado, solo deja de avisar: el permiso sigue sirviendo hasta su fecha
        'store_permit' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => false,
            'title' => 'Renovar el permiso de Shopify',
            'help' => 'El permiso de Shopify es la firma que deja al sistema abrir tus landings sin que Shopify lo frene por robot: con ella te avisa si una se cae y el chat la puede leer. Dura hasta 90 días y no se alarga: se crea otra. Te avisa 7 y 1 día antes de que venza la de cada dominio (si cae domingo o feriado, el día de trabajo anterior), y el aviso se va al pegar la nueva. Si lo apagas, deja de avisar.',
            'link' => '/formulario-tienda',
        ],
        // .198 (dueño, 04/12/2026): lo que lleva más de 30 días en "Sin Stock" se cancela solo, salvo lo que ya pagó (solo
        // sale si hay alguno). .286 (23/12/2026): también lo «✅ Ya pagó» desde el primer día sin stock o 2 días sin ir a la agencia
        'sin_stock_paid' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Pedidos pagados detenidos',
            'help' => 'El cliente ya pagó y su pedido no avanza: está en «Sin Stock», o lleva más de 2 días sin pasar a la agencia. El sistema nunca cancela solo un pedido pagado: decide si se espera, o se cancela y se le devuelve el dinero.',
            'link' => '/ordenes',
        ],
        // Dueño, 23/12/2026 (devolver lo pagado, versión 2): el dinero de los que pagaron y no lo recibieron (solo sale si hay alguno)
        'refund_due' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Dinero por devolver',
            'help' => 'El cliente pagó y su pedido terminó «Cancelado» o «Rechazado»: ese dinero es suyo. Abre el pedido, devuélveselo y anótalo ahí. Si no hay nada que devolver (el comprobante era falso, ya se le había devuelto), ciérralo con «No hay más que devolver». Se va cuando no queda ninguno.',
            'link' => '/ordenes',
        ],
        // .222 (pedidos-6, dueño 14/12/2026): los pedidos en «Nuevo» con vendedora que quedan (los de antes del arreglo y los
        // que se pasan a «Nuevo» desde el menú; solo sale si hay alguno)
        'nuevo_con_vendedora' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Pedidos en «Nuevo» con vendedora',
            'help' => 'Un pedido en «Nuevo» con una vendedora puesta no lo ve nadie: ella no tiene esa columna y el reparto lo salta porque ya tiene vendedora.',
            'link' => '/ordenes',
        ],
        // .244 (dinero-17, dueño 14/12/2026): una cuenta de pago móvil desactivada que todavía tienen órdenes abiertas (solo
        // sale si hay alguna; también si la desactivó el Gerente, que no puede pasarlas)
        'payment_accounts_off' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Órdenes con una cuenta desactivada',
            'help' => 'Una cuenta de pago móvil desactivada todavía la tienen órdenes abiertas: la agencia les dice «pide la cuenta a la vendedora». Pásalas a otra cuenta con «Pasar sus órdenes abiertas a otra cuenta».',
            'link' => '/admin/tasa-y-pagos?seccion=cuentas',
        ],
        // Dueño, 30/12/2026: «necesito que me dé una alerta cuando el monto esté bajo» (solo sale si hay algo)
        'shipping_fund' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Fondo de envíos',
            'help' => 'El dinero que le adelantas a una agencia para pagar en MRW y Zoom. Sale cuando no alcanza para dos días de envíos (o baja del mínimo que pusiste), cuando la agencia dice que no le llegó una carga, y cuando hay guías que no se pudieron descontar.',
            'link' => '/finanzas?tab=cash',
        ],
        // .200 (dueño, 05/12/2026): la revisión de la noche encontró algo nuevo que no cuadra (solo sale si hay algo)
        'inventory_ledger' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'El libro del inventario no cuadra',
            'help' => 'Cada noche el sistema revisa que cada producto cuadre con su historial de movimientos, que las tallas sumen el total, que lo que está en revisión no pase del total y que no haya negativos. Esto es lo nuevo de anoche: cada línea dice el almacén, el producto y qué no cuadra.',
            'link' => '/inventory',
        ],
        // .202 (dueño, 05/12/2026: "luego de cierto tiempo me aparezca a mí en mi calendario para hacer algo"): las piezas que
        // no volvieron a la agencia (solo sale si hay alguna)
        'custody_missing' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Piezas que no han vuelto a las agencias',
            'help' => 'Todo lo que sale con un motorizado y no se entrega tiene que volver a la agencia. Estas piezas no volvieron ni con el plazo extra, o la agencia dijo que se perdieron o que las tiene el cliente. Decide qué hacer con cada una: «Apareció», «Pérdida», «Descontar a la agencia» o «Esperar». Las que faltan porque un pedido volvió a salir sin la pieza que el motorizado debía se apartan del estante (no se venden; si no había piezas, en cuanto entren) y tienen las mismas cuatro decisiones (la agencia también la puede cerrar desde su barra cuando la traiga; te llega la campanita). Las que llegaron dañadas traen la foto que tomó la agencia: en ellas «Apareció» se llama «Está buena, a la venta» (en la pieza de un cambio, «Queda en revisión»). Las «Por confirmar» (el pedido volvió de la calle como novedad o reprogramado y la sigue apartando) solo tienen «Ya volvió» y «Esperar»: «Pérdida» y «Descontar» moverían una pieza apartada para su pedido.',
            'link' => '/piezas-en-la-calle',
        ],
        // .204 (dueño, 05/12/2026): lo que no cuadró al recibir un traslado o una compra en una agencia, y lo que lleva más
        // de 24 horas en camino sin que la agencia lo cuente (solo sale si hay algo)
        'receipt_check' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Recepciones por aclarar',
            'help' => 'Lo que llega a una agencia entra solo cuando la agencia lo cuenta y lo firma. Aquí está lo que no cuadró (decide cada caso en «Piezas en la calle») y lo que lleva más de 24 horas en camino sin contar: mientras no lo cuente, esas piezas no se venden (puedes «Recibir por la agencia» en Inventario › En camino, con un motivo).',
            'link' => '/piezas-en-la-calle',
        ],
        // .205 (dueño, 05/12/2026: "que cuenten todos los sábados al finalizar la jornada"): los conteos por revisar, los
        // vencidos y lo que faltó en un conteo (solo sale si hay algo)
        'stock_counts' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Conteos de las agencias',
            'help' => 'Cada sábado, al cierre, cada agencia cuenta todo lo de su bodega y lo firma. Aquí está lo que tienes que revisar (los conteos con diferencias), los conteos que vencieron sin firmar y lo que faltó en un conteo de un producto que ya era cierto.',
            'link' => '/conteos-agencias',
        ],
        // .207 (dueño, 05/12/2026: "necesito que el agente de ia vea cualquier cosa sospechosa y me haga un reporte en mi
        // calendario"): el reporte de la mañana del vigilante del inventario (sale cada día que hay reporte)
        'inventory_watch' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Vigilante del inventario',
            'help' => 'Cada noche el vigilante revisa todo el inventario: el libro, lo que vuelve de la calle, los conteos, las recepciones y los mensajes de los clientes de los pedidos que volvieron. Te deja aquí lo sospechoso, con su prueba y qué hacer. Nunca mueve stock ni cobra: tú decides.',
            'link' => '/conteos-agencias',
        ],
        // S8 (dueño, 15/12/2026: «los motorizados… dicen que el cliente no quiso recibir, cuando el cliente sí recibió»): las
        // alarmas de robo, todas en una sola tarea (solo sale si hay alguna por decidir). CLIENTE · S5 (estudio de la seguridad
        // del inventario: «Todo va en una sola tarea de "Tu día": "Seguridad del inventario: N por decidir"»): la misma tarea
        // suma las posibles ventas no reportadas (el cliente tocó «Sí, me lo entregaron»). S7: y los permisos que piden hoy las
        // agencias para que un motorizado frenado salga («Sin devolver, no sale»)
        'inventory_security' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Seguridad del inventario',
            'help' => 'Las alarmas de robo: lo que un motorizado o una agencia hace distinto de los demás (muchos pedidos sin entregar, piezas que no vuelven o «Por confirmar» que no se confirman, un «Llegó» raro, lo que llega corto al recibir, un pago a otra cuenta o que no deja ver a dónde fue, el teléfono del cliente que cambió) y el cliente que escribió que sí lo recibió. Cada una trae su prueba: márcala «Es real» o «Falsa alarma». Nunca mueven stock, ni cobran, ni le dicen nada al cliente ni a la agencia. '
                . 'También las posibles ventas no reportadas: el cliente de un pedido que se canceló (o se rechazó) después de salir con el motorizado tocó «Sí, me lo entregaron». Puede ser una venta que el motorizado cobró en su cuenta. La líder de vendedoras lo revisa; tú decides en «Piezas en la calle»: «Cobrar la venta a la agencia» (con dos señales), «Marcar entregado», «Falsa alarma» o «Esperar». Mientras no decidas, su precio queda retenido en el cierre de la agencia. '
                . 'Y los permisos que piden hoy las agencias para que un motorizado frenado salga («Sin devolver, no sale»): se deciden en «Piezas en la calle» con «Dejar salir hoy».',
            'link' => '/conteos-agencias',
        ],
        // .208 (dueño, 05/12/2026): el conteo sorpresa de los miércoles, por aprobar (solo sale si hay alguno)
        'surprise_count' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Conteo sorpresa',
            'help' => 'Cada miércoles el sistema propone contar en cada agencia los 3 productos con más riesgo (los que más faltan, los de alertas reales, los que nunca se contaron). Solo se cuentan si lo apruebas.',
            'link' => '/conteos-agencias',
        ],
        // .208: la radiografía de cada agencia, los lunes (la escribe la IA; solo sale si hay)
        'inventory_radiography' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Radiografía de las agencias',
            'help' => 'Cada lunes, por agencia: qué está pasando con la mercancía, qué se repite, qué conviene hacer y lo que convendría cambiar. Las propuestas no cambian nada solas: tú decides.',
            'link' => '/conteos-agencias',
        ],
        // .201 (dueño, 05/12/2026: "los motorizados no deberían tener piezas acaparadas"): lo que sigue con el motorizado
        // después del cierre de su agencia (solo sale si hay algo)
        'inventory_street' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Pedidos que siguen en la calle',
            'help' => 'El motorizado solo sale con lo que entrega ese día: lo que no entregó vuelve a la bodega antes del cierre de su agencia. Mientras la pieza esté con él, nadie más la puede vender. Estos pedidos siguen «Asignado a repartidor» o «En ruta» después del cierre.',
            'link' => '/ordenes',
        ],
        // .249 (inventario-12; dueño, 14/12/2026): los traslados olvidados (solo sale si hay alguno)
        'inventory_transfers' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Traslados olvidados',
            'help' => 'Un traslado «En tránsito» que nadie marca «Recibido» deja la mercancía sin vender en el destino, y uno «Pendiente» que nunca sale hace que el plan lo siga contando como mercancía que viene. Aquí salen los que llevan más de 2 días en tránsito o más de 3 pendientes (también los de una compra que se canceló): resuélvelos ahí mismo con «Recibido», «Salió» (los que van a una agencia: ella lo cuenta al llegar) o «Cancelar».',
            'link' => '/inventory/in-transit',
        ],
        // 24/12/2026: la mercancía de cada viaje se pide el día de trabajo anterior (solo sale ese día y si algo falta o va mal)
        'trip_order' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Pedir la mercancía del viaje',
            'help' => 'La mercancía que recoge el chofer se pide el día de trabajo anterior, para que él llegue y se la lleve sin esperar. Aquí sale solo lo que falta: el plan por aprobar, un proveedor que no contesta, algo que nadie tiene o algo que no llegó. Si no falta nada, no sale.',
            'link' => '/reabastecimiento?tab=orders',
        ],
        'inventory' => [
            'type' => 'task', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Revisar el inventario bajo',
            'help' => 'Los productos en rojo o en naranja se agotan pronto: si no se reabastecen a tiempo, se pierden ventas.',
            'link' => '/reabastecimiento',
        ],
        'meta_analysis' => [
            'type' => 'review', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Revisar el análisis de campañas',
            'help' => 'Tu rutina de cada mañana (el análisis sale a las 12:30 a. m., hora de Venezuela): 1) lo urgente de tus campañas (qué subir, bajar o pausar en cada ciudad, con el monto); 2) qué hacer con cada creativo (ESCALAR, MANTENER, PARAR o ITERAR), que haces tú en el Administrador de anuncios; 3) lo que hay que iterar ya le llegó solo al editor líder, que lo reparte en "Encargos del equipo". Se tilda solo al abrirlo.',
            'link' => '/meta-ads/analisis',
        ],
        // .233 (meta-ads-1; dueño, 14/12/2026: "relectura a las 4:10 (domingos 4:40), espera su turno y avisa en «Tu día» si
        // no corrió"): solo sale el día que la relectura de Meta no terminó bien (lo del domingo, el lunes; lo lee
        // Meta\RecheckWatch). Lo marca el dueño (auto false: no tiene «se tilda solo»).
        'meta_recheck' => [
            'type' => 'task', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => false,
            'title' => 'La relectura de Meta no corrió',
            'help' => 'Cada madrugada, a las 4:10 (hora de Venezuela), el sistema vuelve a leer los últimos 7 días de Meta, y los domingos a las 4:40 los últimos 30, porque Meta suma compras tarde a días que ya pasaron. Sin esa relectura, el costo por compra de 3 y 7 días puede verse peor de lo que es. Solo sale el día que no corre (lo del domingo, el lunes); lo marcas tú.',
            'link' => null,
        ],
        // La ficha obligatoria (.238; dueño, 15/12/2026: "Cada producto que se esté anunciando debe tener la ficha. Eso de salir no esperar
        // a los 7 días, sino que apenas veamos que ese producto se está anunciando, se debe validar si tiene ficha y si no tiene
        // ficha. Yo debo poder colocar la ficha, me debe salir como tarea."): una sola tarea con todos los que se anuncian (en
        // cualquier modo) o están en testeo sin la ficha completa, con un botón a la ficha de cada uno. Solo sale si falta alguna, y
        // tildada el día que completaste la última (lo leen MetaReminderFacts::profiles y MetaReminderRules)
        'meta_profile' => [
            'type' => 'task', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Completa la ficha de los productos que se anuncian',
            'help' => 'Todo producto que se está anunciando (con una campaña prendida en Meta, en cualquier modo) o que está en testeo tiene que tener su ficha completa: qué es, para qué sirve, cómo funciona y al menos un buyer persona. Sin ficha, la IA no le escribe encargos ni landings, y si una ciudad necesita su batch urgente, solo se puede pedir una variación de un creativo que ya funciona. Si ni eso se puede, esa ciudad espera sin pausarse: la ficha que falta no cuenta para el tope de días de «Reglas». Sale apenas el producto se anuncia y se tilda sola cuando ya no falta ninguna.',
            'link' => null,
        ],
        // .67 (dueño, 2026-11-01): "que en el calendario se vea todo lo que tengo que revisar en sus respectivos tiempos,
        // por ejemplo, revisar lo que tenga que ver con el flujo correcto de trabajo del editor de contenido"
        'meta_queue' => [
            'type' => 'task', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Encargos por aprobar',
            'help' => 'Cada día, después de las 12:30 a. m., la IA propone los encargos del día: mientras no los apruebas, los editores no tienen trabajo nuevo. También avisa si un testeo terminó sin ganador y te toca decidir. Los productos sin ficha tienen su propia tarea («Completa la ficha de …»). Se tilda solo cuando no queda nada.',
            'link' => '/meta-ads/cola',
        ],
        // .116 (dueño, 2026-11-09): "me gustaría que me lo propusiera a mí solamente (en mi calendario y en mis tareas por hacer en el día)"
        'meta_angles' => [
            'type' => 'task', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Decidir el ángulo nuevo',
            'help' => 'A este producto ya no le quedan ángulos disponibles en su ficha y la IA te propone uno. Tú decides: ese, otro que recomiendes o uno de los que ya están. Mientras no decidas, no se piden batches nuevos de ese producto.',
            'link' => null,
        ],
        'meta_deliveries' => [
            'type' => 'review', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Entregas que esperan por ti',
            'help' => 'Lo que solo tú puedes revisar: las entregas del editor líder (no puede aprobarse a sí mismo), las de los editores si no hay otro líder y las de landings; y las landings aprobadas que falta publicar. Mientras esperan, no llegan a la banca ni a Meta. Se tilda solo cuando no queda ninguna.',
            'link' => '/meta-ads/cola',
        ],
        // tienda-12 (dueño, 14/12/2026: un test de landing perdido crea la tarea): los tests de landing que perdieron y que el dueño
        // todavía no confirmó (Meta\Landings\LandingReverts). Marcarla es la confirmación: no se tilda sola (auto false)
        'landing_revert' => [
            'type' => 'task', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => false,
            'title' => 'Volver a la landing anterior',
            'help' => 'Cuando el test de una landing da «Perdió», la nueva vende menos con los mismos anuncios y sigue publicada hasta que vuelvas a la anterior. Cuando la hayas cambiado, toca «Ya la cambié» (o «Hecho»): eso le dice al sistema que ya volviste. «Descartar hoy» no: mañana sale otra vez.',
            'link' => '/meta-ads/landings?tab=encargos',
        ],
        // .219 (dueño, 11/12/2026: "en mi calendario se debe colocar una tarea… para revisar todos esos creativos… si yo por
        // casualidad no lo reviso, pues no pasa absolutamente nada"; eligió una sola tarea con todos): lo nuevo de la banca que
        // el dueño no miró. Se abre ahí mismo (la acción "review"), no frena nada y no cuenta para la racha ("optional")
        'meta_owner_review' => [
            'type' => 'review', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true, 'optional' => true,
            'title' => 'Revisa los batches nuevos',
            'help' => 'Cada batch que llega a la banca (aprobado por el líder, hecho por él, cargado o corregido) queda aquí para que lo mires antes de publicarlo: pieza por pieza, con lo que se pidió, el ángulo y su referencia al lado. Si no lo revisas no pasa nada: se lanza igual y, al salir de la banca, deja de esperar. Si algo hay que cambiar, vuelve al líder con tus motivos, tus segundos marcados, tus notas y tus notas de voz (cada una dice para quién es). No cuenta para tu racha.',
            'link' => null,
        ],
        'meta_flow' => [
            'type' => 'review', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Que los editores vayan al día',
            'help' => 'El camino de cada encargo: aprobado → asignado → en producción → entregado → revisado. Avisa lo que se quedó quieto: un encargo atrasado (pasó su fecha y no se entregó), uno sin editor más de 1 día, una entrega esperando al líder más de 1 día o un devuelto que no se volvió a entregar en 2 días. Se tilda solo cuando todo va al día.',
            'link' => '/meta-ads/cola',
        ],
        'meta_bank' => [
            'type' => 'task', 'group' => 'meta', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Batches listos para lanzar',
            'help' => 'Los batches aprobados que esperan en la banca para lanzarse en Meta (primero los del testeo). El análisis de campañas te dice cuál lanzar en cada producto; si hoy no lanzas más, tíldalo tú. Se tilda solo cuando la banca está vacía.',
            'link' => '/meta-ads/cola',
        ],
        // .48b-2: cada revisión abre su reporte del negocio y se tilda sola al abrirlo (decisión del dueño, 2026-10-31)
        'review_3days' => [
            'type' => 'review', 'group' => 'daily', 'repeat' => 'daily', 'accumulates' => false, 'auto' => true,
            'title' => 'Analizar los últimos 3 días',
            'help' => 'Los números de los 3 días anteriores (hoy no cuenta, todavía no termina): sirven para corregir a tiempo lo que va mal. Tu reporte diario sale a las 12:45 a. m. (hora de Venezuela) y se tilda solo al abrirlo.',
            'link' => null,
        ],
        'review_week' => [
            'type' => 'review', 'group' => null, 'repeat' => 'weekly', 'accumulates' => true, 'auto' => true,
            'title' => 'Revisar la semana pasada',
            'help' => 'El jueves ya llegaron los cierres de las agencias: se puede ver cuánto se ganó, cuánto se perdió y por producto, de lunes a domingo. Tu reporte semanal sale a las 12:45 a. m. (hora de Venezuela) y se tilda solo al abrirlo.',
            'link' => null,
        ],
        'editors_week' => [
            'type' => 'review', 'group' => null, 'repeat' => 'weekly', 'accumulates' => true, 'auto' => true,
            'title' => 'Revisar el trabajo de los editores',
            'help' => 'La semana pasada de cada editor, de lunes a domingo: cuántos encargos entregó y cuántos a tiempo, cuántos se le devolvieron y cómo les fue a los que terminaron su test. Es lo mismo de Panel del dueño › Equipo. Se tilda solo si nadie tuvo trabajo esa semana.',
            'link' => '/panel-dueno',
        ],
        'learnings_week' => [
            'type' => 'review', 'group' => null, 'repeat' => 'weekly', 'accumulates' => true, 'auto' => true,
            'title' => 'Lo que aprendimos esta semana',
            'help' => 'Los batches que terminaron su test en los 7 días anteriores: qué ganó, qué perdió y lo que aprendimos de cada uno. Revisa que el aprendizaje esté bien (si no, "Corregir"): la IA lo usa en los encargos siguientes. Se tilda solo si ninguno terminó.',
            'link' => '/meta-ads/lo-que-sabemos',
        ],
        'review_month' => [
            'type' => 'review', 'group' => null, 'repeat' => 'monthly', 'day' => 8, 'accumulates' => true, 'auto' => true,
            'title' => 'Revisar el mes pasado',
            'help' => 'Pasada la primera semana, casi todo lo del mes anterior ya se entregó o se canceló y llegaron los cierres: sus números ya son casi definitivos. Tu reporte mensual sale a las 12:45 a. m. (hora de Venezuela) y se tilda solo al abrirlo.',
            'link' => null,
        ],
        'goals_month' => [
            'type' => 'task', 'group' => null, 'repeat' => 'last_workday', 'accumulates' => true, 'auto' => true,
            'title' => 'Poner las metas del mes siguiente',
            'help' => 'Cada mes empieza sin metas. Si las dejas puestas antes, el panel te dice desde el primer día si vas bien.',
            'link' => '/panel-dueno?metas=1',
        ],
    ];

    /**
     * Los ajustes guardados, completos: cada recordatorio encendido o apagado, y el día de la revisión semanal.
     *
     * @return array<string, array{on: bool, weekday?: int, apart?: bool}>
     */
    public static function normalizeSettings(mixed $saved): array
    {
        $saved = is_array($saved) ? $saved : [];
        $out = [];
        foreach (array_keys(self::RULES) as $key) {
            $row = is_array($saved[$key] ?? null) ? $saved[$key] : [];
            $out[$key] = ['on' => array_key_exists('on', $row) ? (bool) $row['on'] : true];
            // 24/12/2026: los que van dentro de otra línea («Decisiones de hoy»…) se pueden sacar a la suya (DayGroups)
            if (isset(DayGroups::PARENTS[$key]) && ($row['apart'] ?? false)) {
                $out[$key]['apart'] = true;
            }
            if (isset(self::WEEKDAY_RULES[$key])) {
                $weekday = (int) ($row['weekday'] ?? self::WEEKDAY_RULES[$key]);
                $out[$key]['weekday'] = $weekday >= 1 && $weekday <= 6 ? $weekday : self::WEEKDAY_RULES[$key];
            }
        }

        return $out;
    }

    /** Qué está mal en los ajustes que llegaron (vacío: se pueden guardar). */
    public static function settingsProblems(array $input): array
    {
        $problems = [];
        foreach ($input as $key => $row) {
            if (!isset(self::RULES[$key])) {
                $problems["rules.{$key}"] = 'Ese recordatorio no existe.';
                continue;
            }
            if (isset($row['weekday']) && (!is_numeric($row['weekday']) || (int) $row['weekday'] < 1 || (int) $row['weekday'] > 6)) {
                $problems["rules.{$key}.weekday"] = 'Elige un día de lunes a sábado.';
            }
        }

        return $problems;
    }

    /**
     * Si una cosa del calendario cuenta para la racha y para «Día completo» del resumen del día (Calendar::score). Dueño,
     * 15/12/2026: «La landing no abre» no es trabajo del dueño y no cuenta (tampoco el domingo, cuando es lo único que sale).
     */
    public static function countsForStreak(string $itemKey): bool
    {
        return !str_starts_with($itemKey, 'rule:') || (self::RULES[substr($itemKey, 5)]['streak'] ?? true) !== false;
    }

    /** El patrón de fechas de un recordatorio, para Schedule. */
    public static function pattern(string $key, array $settings): array
    {
        $rule = self::RULES[$key];
        // 24/12/2026: lo que va dentro de «Revisar la semana pasada» sale su mismo día
        $day = DayGroups::parentOf($key, $settings) === 'review_week' ? 'review_week' : $key;

        return [
            'repeat' => $rule['repeat'],
            'start' => '2020-01-01',
            'type' => $rule['type'],
            'weekday' => isset(self::WEEKDAY_RULES[$key]) ? ($settings[$day]['weekday'] ?? self::WEEKDAY_RULES[$day]) : null,
            'day' => $rule['day'] ?? null,
        ];
    }

    /**
     * Lo que dice un recordatorio en una fecha. $facts son los datos del sistema (ReminderFacts); los de "ahora" (la
     * conciliación, lo que hay por aprobar, el inventario) solo sirven para hoy: otro día se muestra lo general.
     *
     * Los pagos de la semana leen $facts['sellers'] y $facts['closures'] por el lunes de la semana que pagan.
     *
     * .250: en los pagos al equipo, cada línea puede traer 'pay' (a quién se le registra el pago, con «Registrar pago») o
     * 'paid' (su pago registrado: id y texto, con «Anular»); la acción 'team' es «Registrar pago» de la primera que falta.
     *
     * @return array{title: string, details: string, link: ?string, actions: list<array{label: string, link?: string, mark?: string, angle?: int, review?: bool, security?: bool, transfers?: bool, team?: array}>,
     *               lines: list<array{label: string, value: string, note: ?string, pay?: array, paid?: array{id: int, text: string}}>, auto_done: bool, auto_note: ?string, hidden?: bool}
     */
    public static function occurrence(string $key, string $due, string $today, array $facts): array
    {
        $rule = self::RULES[$key];
        $isToday = $due === $today;
        $out = ['title' => $rule['title'], 'details' => '', 'link' => $rule['link'], 'actions' => [], 'lines' => [], 'auto_done' => false, 'auto_note' => null];
        $d = CarbonImmutable::parse($due);

        switch ($key) {
            case 'sellers_pay':
                [$from, $to] = self::lastWeek($d);
                $rows = $facts['sellers'][$from->toDateString()] ?? [];
                // .250: lo que ya se le pagó a cada una con «Registrar pago»; se paga cuando la semana terminó
                $payments = $facts['seller_payments'][$from->toDateString()] ?? [];
                $ended = $to->toDateString() < $today;
                $period = self::weekLabel($from, $to);
                $paid = 0;
                $first = null;
                $out['lines'] = [];
                foreach ($rows as $r) {
                    $line = ['label' => $r['name'], 'value' => self::money($r['total']), 'note' => self::sellerParts($r)];
                    if ($payment = $payments[$r['id']] ?? null) {
                        $line['paid'] = ['id' => $payment['id'], 'text' => self::paidText($payment)];
                        $paid++;
                    } elseif ($ended) {
                        $line['pay'] = ['kind' => 'seller_week', 'user_id' => $r['id'], 'name' => $r['name'], 'start' => $from->toDateString(),
                            'end' => $to->toDateString(), 'earned' => (float) $r['total'], 'period' => $period];
                        $first ??= $line['pay'];
                    }
                    $out['lines'][] = $line;
                }
                $out['details'] = $period . ': ' . match (true) {
                    $from->toDateString() > $today => 'lo que gane cada vendedora esa semana (todavía no empieza).',
                    $to->toDateString() >= $today => self::sellersSummary($rows) . ' La semana todavía no termina: es lo de hasta ahora.',
                    default => self::sellersSummary($rows) . ($rows !== [] ? " Pagadas: {$paid} de " . count($rows) . '.' : ''),
                };
                if ($first) {
                    $out['actions'] = [['label' => 'Registrar pago', 'team' => $first]];
                }
                if ($ended && $paid === count($rows)) {
                    $out['auto_done'] = true;
                    $out['auto_note'] = $rows === [] ? 'Nadie ganó comisiones esa semana.' : 'Todas las vendedoras de esa semana tienen su pago registrado.';
                }
                break;

            case 'agencies_pay':
                [$from, $to] = self::lastWeek($d);
                $rows = $facts['closures'][$from->toDateString()] ?? [];
                $paid = count(array_filter($rows, fn ($r) => $r['paid']));
                $out['details'] = self::weekLabel($from, $to) . ': '
                    . ($rows === [] && $due > $today ? 'los cierres de esa semana todavía no llegan.' : self::closuresSummary($rows));
                $out['lines'] = array_map(fn (array $r) => [
                    'label' => $r['agency'],
                    'value' => $r['amount'] !== null ? self::money($r['amount']) : '—',
                    // .135: sin archivo, el monto es lo que calcula el sistema por sus carreras
                    'note' => $r['status_label'] . (!empty($r['estimated']) && !$r['paid'] ? ' · calculado por el sistema' : '')
                        . (!empty($r['unread']) ? ' · no se pudo leer: ábrelo para ver qué pasó, y vuelve a procesarlo o cambia el archivo' : ''),
                ], $rows);
                // Un miércoles que todavía no llega no se da por hecho aunque no haya cierres abiertos
                if ($due <= $today && ($rows === [] || $paid === count($rows))) {
                    $out['auto_done'] = true;
                    $out['auto_note'] = $rows === [] ? 'No hubo cierres de agencias esa semana.' : 'Todas las agencias de esa semana están pagadas.';
                }
                // .202 (dueño: "que en los días del pago me recuerde todos los productos que no llegaron"): lo que no volvió
                $custody = $facts['custody_by_agency'] ?? [];
                foreach ($custody as $agency => $c) {
                    // CLIENTE (S5): lo que hay que descontarle es más que su cierre listo: lo que no cabe pasa a la semana siguiente
                    if (($c['overflow'] ?? 0) > 0) {
                        // CLIENTE (revisión 2): son descuentos y lo retenido (que no es un descuento); se reservan en orden, del
                        // más viejo al más nuevo, y en el primero que no cabe se para (.206): lo demás espera al próximo cierre
                        $out['lines'][] = [
                            'label' => "{$agency}: descuentos y retenido que no caben en su cierre",
                            'value' => self::money($c['overflow']),
                            'note' => 'Se reservan del más viejo al más nuevo hasta que uno no cabe: esa parte pasa al próximo cierre.',
                        ];
                    }
                    // CLIENTE (revisión 2): las ventas no reportadas por descontar, en su propio renglón (no son piezas)
                    if (($c['sales'] ?? 0) > 0) {
                        $out['lines'][] = [
                            'label' => "{$agency}: ventas no reportadas por descontar",
                            'value' => self::money($c['sales_value'] ?? 0),
                            'note' => $c['sales'] === 1 ? '1 venta' : "{$c['sales']} ventas",
                        ];
                    }
                    if ($c['open'] + $c['charged'] === 0) {
                        continue;
                    }
                    $out['lines'][] = [
                        'label' => "{$agency}: piezas que no volvieron",
                        'value' => self::money($c['open_value'] + $c['charged_value']),
                        'note' => trim(($c['open'] ? "{$c['open']} sin decidir" : '') . ($c['open'] && $c['charged'] ? ' · ' : '')
                            . ($c['charged'] ? "{$c['charged']} para descontar (" . self::money($c['charged_value']) . ')' : '')),
                    ];
                }
                $out['actions'] = [['label' => 'Ir a cierres', 'link' => $rule['link']]];
                if (array_filter($custody, fn ($c) => $c['open'] + $c['charged'] + ($c['sales'] ?? 0) > 0)) {
                    $out['actions'][] = ['label' => 'Ver piezas que no volvieron', 'link' => '/piezas-en-la-calle'];
                }
                break;

            case 'editor_leader_pay':
                // .153: antes del 14/11 no hay nada que pagar con el sistema (lo pagó el dueño a mano; .157: el 14 y el 15 van el 30/11)
                $rows = $facts['editor_commissions'][$due] ?? null;
                if ($rows === null || $rows === []) {
                    $out['hidden'] = true;
                    break;
                }
                // .157: el periodo que se paga (el primero empezó el 14/11)
                $q = isset($rows[0]['start'], $rows[0]['end']) ? ['start' => $rows[0]['start'], 'end' => $rows[0]['end']] : CommissionRules::quincena($due);
                $frozen = count(array_filter($rows, fn ($r) => $r['frozen'])) === count($rows);
                $out['details'] = CommissionRules::periodLabel($q) . ': ' . match (true) {
                    $q['start'] > $today => 'la comisión de esa quincena (todavía no empieza).',
                    $frozen => count($rows) === 1 ? 'ya está congelada; es lo que le pagas.' : 'ya están congeladas; es lo que les pagas.',
                    default => 'lo de hasta ahora. Se congela la madrugada del día de pago.',
                };
                // .250: «Registrar pago» desde que la quincena se congela; se tilda sola cuando todos tienen su pago
                $settled = 0;
                $paid = 0;
                $first = null;
                $out['lines'] = [];
                foreach ($rows as $r) {
                    $line = ['label' => $r['name'], 'value' => $r['amount'] !== null ? self::money($r['amount']) : '—', 'note' => $r['frozen'] ? null : 'lo de hasta ahora'];
                    if ($payment = $r['payment'] ?? null) {
                        $line['paid'] = ['id' => $payment['id'], 'text' => self::paidText($payment)];
                        $settled++;
                        $paid++;
                    } elseif ($r['frozen'] && (float) $r['amount'] <= 0) {
                        $line['note'] = 'nada que pagar';
                        $settled++;
                    } elseif ($r['frozen']) {
                        $line['pay'] = ['kind' => 'editor_leader', 'user_id' => $r['id'], 'name' => $r['name'], 'start' => $r['start'], 'end' => $r['end'],
                            'earned' => (float) $r['amount'], 'period' => CommissionRules::periodLabel(['start' => $r['start'], 'end' => $r['end']])];
                        $first ??= $line['pay'];
                    }
                    $out['lines'][] = $line;
                }
                if ($first) {
                    $out['actions'] = [['label' => 'Registrar pago', 'team' => $first]];
                }
                if ($frozen && $settled === count($rows)) {
                    $out['auto_done'] = true;
                    $out['auto_note'] = $paid > 0 ? 'Todos los líderes tienen su pago registrado.' : 'No había nada que pagar esa quincena.';
                }
                break;

            case 'cash_without_account':
                // .250: solo hoy (lo de ahora), y solo si queda algo sin cuenta; nunca se tilda: se va cuando no queda ninguno
                $f = $isToday ? ($facts['cash_without_account'] ?? null) : null;
                $changes = (int) ($f['changes_count'] ?? 0);
                $payouts = (int) ($f['payouts_count'] ?? 0);
                $center = (int) ($f['center_count'] ?? 0); // .251: las entregas de la caja del centro
                $refunds = (int) ($f['refunds_count'] ?? 0); // 23/12/2026: los reembolsos que no salen de ninguna cuenta
                if ($changes + $payouts + $center + $refunds === 0) {
                    $out['hidden'] = true;
                    break;
                }
                $parts = [];
                if ($changes > 0) {
                    $parts[] = $changes === 1 ? '1 vuelto sin cuenta' : "{$changes} vueltos sin cuenta";
                }
                if ($payouts > 0) {
                    $parts[] = $payouts === 1 ? '1 pago a repartidores sin cuenta' : "{$payouts} pagos a repartidores sin cuenta";
                }
                if ($center > 0) {
                    $parts[] = $center === 1 ? '1 entrega del centro sin cuenta' : "{$center} entregas del centro sin cuenta";
                }
                if ($refunds > 0) {
                    $parts[] = $refunds === 1 ? '1 reembolso sin cuenta' : "{$refunds} reembolsos sin cuenta";
                }
                $out['title'] = 'Caja: ' . implode(' · ', $parts);
                $out['details'] = match (true) {
                    $center === 0 => 'No salen de la caja hasta que digas de qué cuenta salió el dinero.',
                    $changes + $payouts + $refunds === 0 => 'No entran a la caja hasta que digas a qué cuenta entró el dinero.',
                    $refunds > 0 => 'Lo que salió no se resta de la caja hasta que digas de qué cuenta fue, y las entregas del centro no entran hasta que digas a qué cuenta entraron.',
                    default => 'Los vueltos y los pagos no salen de la caja hasta que digas de qué cuenta salió el dinero, y las entregas del centro no entran hasta que digas a qué cuenta entraron.',
                };
                $dm = fn (string $ymd) => CarbonImmutable::parse($ymd)->format('j/n');
                foreach ($f['changes'] ?? [] as $c) {
                    $out['lines'][] = ['label' => ($c['order'] ?? "Orden {$c['order_id']}") . ' · vuelto', 'value' => self::money((float) $c['amount_usd']),
                        'note' => "{$c['method']} · entregado el {$dm($c['delivered_on'])} · " . ($c['paid'] ? 'ya pagado' : 'todavía por pagar')];
                }
                foreach ($f['payouts'] ?? [] as $p) {
                    $out['lines'][] = ['label' => "Pago a {$p['rider']}", 'value' => self::money((float) $p['amount_usd']),
                        'note' => "{$p['method_label']} · el {$dm($p['pay_date'])}" . ($p['center'] ? " ({$p['center']})" : '')];
                }
                foreach ($f['center'] ?? [] as $c) {
                    $amounts = array_filter([
                        (float) $c['usd'] > 0 ? self::money((float) $c['usd']) : null,
                        (float) $c['ves'] > 0 ? ExpenseRules::amount((float) $c['ves'], 'VES') : null,
                    ]);
                    // Solo cuando una parte ya entró a su cuenta y falta la otra
                    $missing = $c['usd_missing'] && (float) $c['ves'] > 0 && !$c['ves_missing'] ? 'falta la cuenta de los dólares'
                        : ($c['ves_missing'] && (float) $c['usd'] > 0 && !$c['usd_missing'] ? 'falta la cuenta de los bolívares' : null);
                    // Quién marcó «Me lo entregaron» (también lo marca el Master): es quien tiene el efectivo
                    $by = ($c['received_by'] ?? null) ? "lo recibió {$c['received_by']}" : null;
                    $out['lines'][] = ['label' => $c['center'] ? "Entrega de {$c['center']}" : 'Entrega del centro', 'value' => implode(' y ', $amounts),
                        'note' => implode(' · ', array_filter([$c['method'] ?? null, "el {$dm($c['delivered_on'])}", $by, $missing]))];
                }
                foreach ($f['refunds'] ?? [] as $r) {
                    $out['lines'][] = ['label' => ($r['order'] ?? "Orden {$r['order_id']}") . ' · reembolso', 'value' => self::money((float) $r['amount_usd']),
                        'note' => ($r['method'] ?: 'sin decir por dónde') . ($r['refunded_at'] ? " · el {$dm($r['refunded_at'])}" : '')];
                }
                $out['lines'] = array_slice($out['lines'], 0, 20);
                $out['actions'] = [['label' => 'Ir a Caja', 'link' => $rule['link']]];
                break;

            case 'rate':
                $saved = $facts['rate_days'][$due] ?? null;
                $out['auto_done'] = $saved !== null;
                $out['auto_note'] = $saved !== null ? "Se guardó una tasa ese día, a las {$saved}." : null;
                $out['details'] = $isToday && !empty($facts['rates'])
                    ? self::ratesText($facts['rates'])
                    : 'Confirma que la tasa BCV y la de Binance estén al día; si cambiaron, actualízalas.';
                $out['actions'] = [['label' => 'Están bien', 'mark' => 'done'], ['label' => 'Cambiar', 'link' => $rule['link']]];
                break;

            case 'reconciliation':
                if ($isToday && isset($facts['reconciliation'])) {
                    $pending = $facts['reconciliation'];
                    $out['auto_done'] = $pending === [];
                    $out['auto_note'] = $pending === [] ? 'No queda ningún día por conciliar.' : null;
                    $out['details'] = $pending === [] ? 'No queda ningún día por conciliar.' : self::reconciliationText($pending);
                } else {
                    $out['details'] = 'Sube los extractos del banco del día anterior y revisa los pagos que no aparecen.';
                }
                $out['actions'] = [['label' => 'Ir a conciliación', 'link' => $rule['link']]];
                break;

            case 'approvals':
                if ($isToday && isset($facts['approvals'])) {
                    $text = self::approvalsText($facts['approvals']);
                    $out['auto_done'] = $text === null;
                    $out['auto_note'] = $text === null ? 'No hay nada por aprobar.' : null;
                    $out['details'] = $text ?? 'No hay nada por aprobar.';
                } else {
                    $out['details'] = 'Revisa los comprobantes, los vueltos por validar y los vueltos por pagar.';
                }
                $out['actions'] = [['label' => 'Ir a Por aprobar', 'link' => $rule['link']]];
                // .234 (la decisión del dueño): el pago del formulario con la tasa rara se aprueba en el pedido o ahí
                if ($isToday && (int) ($facts['approvals']['rate_holds'] ?? 0) > 0) {
                    $out['actions'][] = ['label' => 'Ir a Formulario de la tienda', 'link' => '/formulario-tienda'];
                    // revisión de la .234 (15/12/2026): cuáles son, porque «Pedidos del formulario» solo lista los últimos 30
                    $out['lines'] = array_map(fn (string $name) => ['label' => $name, 'value' => '', 'note' => 'pagó con la tasa rara: no se entrega hasta que apruebes el pago'],
                        $facts['approvals']['rate_hold_orders'] ?? []);
                }
                break;

            case 'ai_failures':
                $ai = $isToday ? ($facts['ai_failures'] ?? null) : null;
                if (!$ai || (int) ($ai['total'] ?? 0) === 0) {
                    $out['hidden'] = true;
                    break;
                }
                $n = (int) $ai['total'];
                $out['title'] = $n === 1 ? 'La IA falló 1 vez hoy' : "La IA falló {$n} veces hoy";
                $out['details'] = 'OpenAI no contestó (un error o sin conexión). Revisa la clave o el saldo de OpenAI.';
                $unreviewed = (int) ($ai['receipts_unreviewed'] ?? 0);
                $out['lines'] = array_values(array_map(fn (string $area, int $count) => [
                    'label' => mb_strtoupper(mb_substr($area, 0, 1)) . mb_substr($area, 1),
                    'value' => $count === 1 ? '1 vez' : "{$count} veces",
                    'note' => $area === 'comprobantes' && $unreviewed > 0 ? ($unreviewed === 1 ? '1 quedó «Sin revisar»' : "{$unreviewed} quedaron «Sin revisar»") : null,
                ], array_keys($ai['by_area'] ?? []), array_values($ai['by_area'] ?? [])));
                if (!empty($ai['last_message'])) {
                    $out['lines'][] = ['label' => 'Lo último', 'value' => (string) ($ai['last_at'] ?? ''), 'note' => (string) $ai['last_message']];
                }
                $out['actions'] = [
                    ...((int) ($facts['approvals']['receipts_retryable'] ?? 0) > 0 ? [['label' => 'Revisar otra vez todos', 'retry' => 'receipts']] : []),
                    ['label' => 'Ir a Por aprobar', 'link' => $rule['link']],
                ];
                break;

            case 'receipts_reader':
                $stuck = $isToday ? ($facts['receipts_reader'] ?? []) : [];
                if ($stuck === []) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($stuck);
                $out['details'] = $n === 1 ? '1 comprobante lleva más de 10 minutos en «Revisando».' : "{$n} comprobantes llevan más de 10 minutos en «Revisando».";
                $out['lines'] = array_map(fn (array $s) => ['label' => (string) $s['order'], 'value' => '', 'note' => 'desde las ' . $s['since']], array_slice($stuck, 0, 20));
                $out['actions'] = [['label' => 'Ir a Por aprobar', 'link' => $rule['link']]];
                break;

            case 'abandoned_messages': // el formulario sin terminar (5B)
                $alerts = $isToday ? ($facts['abandoned_messages'] ?? []) : [];
                if ($alerts === []) {
                    $out['hidden'] = true;
                    break;
                }
                $kinds = array_column($alerts, 'kind');
                $out['title'] = in_array('brake', $kinds, true) ? 'Los mensajes del formulario sin terminar se apagaron solos'
                    : (in_array('n8n', $kinds, true) ? 'n8n no está mandando los mensajes del formulario sin terminar'
                    : (in_array('template', $kinds, true) ? 'Meta pausó una plantilla del formulario sin terminar' : 'El veredicto de los mensajes del formulario sin terminar'));
                $out['details'] = implode(' ', array_column($alerts, 'text'));
                $out['lines'] = array_map(fn (array $a) => ['label' => match ($a['kind']) { 'brake' => 'El freno', 'n8n' => 'n8n', 'template' => 'Plantilla', default => 'Veredicto' },
                    'value' => '', 'note' => $a['text']], $alerts);
                $out['actions'] = [['label' => in_array('brake', $kinds, true) ? 'Dejar apagado o volver a prender' : 'Ver la tarjeta', 'link' => $rule['link']]];
                break;

            case 'ai_topic_brake': // la IA en WhatsApp, etapa E: el freno por tema
                $brakes = $isToday ? ($facts['ai_topic_brake'] ?? []) : [];
                if ($brakes === []) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($brakes);
                $out['title'] = $n === 1 ? "La IA dejó de atender «{$brakes[0]['topic']}»" : "La IA dejó de atender {$n} temas";
                $out['details'] = 'Empeoraron contra lo medido antes de soltarlos y se apagaron solos: esos mensajes vuelven a las vendedoras. Los demás temas siguen igual.';
                // cuándo se frenó («hoy, 22:05» o «15/12, 22:05»): uno de un día anterior sale hasta que el dueño lo marca
                $when = fn (array $b) => !isset($b['at']) ? ''
                    : (substr($b['at'], 0, 10) === $today ? 'hoy' : substr($b['at'], 8, 2) . '/' . substr($b['at'], 5, 2)) . ', ' . substr($b['at'], 11, 5);
                $out['lines'] = array_map(fn (array $b) => ['label' => $b['topic'] . ($b['product'] ? " · {$b['product']}" : ''), 'value' => $when($b),
                    'note' => $b['text']], $brakes);
                $out['actions'] = [['label' => 'Ver «Atiende a todos»', 'link' => $rule['link']]];
                break;

            case 'store_chat_callbacks':
                $callbacks = $isToday ? ($facts['store_chat_callbacks'] ?? null) : null;
                if ($callbacks === null || ($callbacks['pending'] === [] && $callbacks['done_today'] === 0)) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($callbacks['pending']);
                // el título dice cuántos esperan, para verlo sin abrir la tarea
                if ($n > 0) {
                    $out['title'] = $n === 1 ? 'Responder a 1 cliente del chat' : "Responder a {$n} clientes del chat";
                }
                $out['auto_done'] = $n === 0;
                $out['auto_note'] = $n === 0 ? "Ya les escribiste a {$callbacks['done_today']} hoy." : null;
                $out['details'] = $n === 0 ? 'Nadie está esperando respuesta.'
                    : ($n === 1 ? 'Un cliente espera que le escribas por WhatsApp.' : "{$n} clientes esperan que les escribas por WhatsApp.");
                // la pregunta a todo lo ancho (es lo largo y en el teléfono se acomoda); debajo, el WhatsApp, el producto y la hora
                $out['lines'] = array_map(fn (array $c) => [
                    'label' => '«' . $c['question'] . '»',
                    'value' => '',
                    'note' => 'WhatsApp ' . $c['phone'] . ' · ' . $c['product']
                        . ($c['at'] ? ' · ' . CarbonImmutable::parse($c['at'])->setTimezone(config('app.timezone'))->format('d/m H:i') : '') . ($c['test'] ? ' (prueba)' : '')
                        // paso 3: por qué no le salió el mensaje del sistema
                        . (($c['whatsapp']['status'] ?? null) === 'failed' && ($c['whatsapp']['error'] ?? null) ? ' · No salió por WhatsApp: ' . $c['whatsapp']['error'] : ''),
                ], $callbacks['pending']);
                $out['actions'] = [['label' => 'Ir a Por contactar', 'link' => $rule['link']]];
                break;

            // tienda-11: la landing que no abre (StoreWatch::forCalendar) y el dominio por vencer (StoreDomains::forCalendar), solo hoy
            case 'store_down':
                if (!$isToday) {
                    $out['hidden'] = true;
                    break;
                }
                StoreWatchRules::fillDown($out, $facts['store_watch'] ?? null, $today, $facts['zone'] ?? CalendarSettings::BUSINESS_ZONE,
                    $facts['business_zone'] ?? CalendarSettings::BUSINESS_ZONE);
                break;

            case 'courier_campaign': // nunca «Agotado»: lo de ahora (CourierCampaigns::forCalendar), solo hoy
                CourierCampaignRules::fill($out, $isToday ? ($facts['courier_campaigns'] ?? null) : null,
                    $facts['zone'] ?? CalendarSettings::BUSINESS_ZONE, $facts['business_zone'] ?? CalendarSettings::BUSINESS_ZONE);
                break;

            case 'store_domain':
                if (!$isToday) {
                    $out['hidden'] = true;
                    break;
                }
                StoreWatchRules::fillDomain($out, $facts['store_domains'] ?? null);
                break;

            case 'store_permit': // el permiso de Shopify: solo hoy (ShopifyPermit::forCalendar)
                ShopifyPermitRules::fill($out, $isToday ? ($facts['store_permits'] ?? null) : null);
                break;

            case 'inventory_ledger':
                $found = $isToday ? ($facts['inventory_ledger'] ?? []) : [];
                if ($found === []) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($found);
                $out['title'] = $n === 1 ? 'El libro del inventario: 1 cosa nueva no cuadra' : "El libro del inventario: {$n} cosas nuevas no cuadran";
                $out['details'] = 'Lo encontró la revisión de anoche. Lo que ya se avisó y sigue igual no se repite; si empeora, vuelve a salir.';
                $kinds = ['ledger' => 'el libro', 'review' => 'en revisión', 'negative' => 'negativo', 'sizes' => 'tallas',
                    'size_negative' => 'tallas', 'size_review' => 'tallas', 'city' => 'ciudad', 'hold_closed' => 'apartado', 'hold_negative' => 'devolvió de más'];
                $out['lines'] = array_map(fn (array $f) => ['label' => $f['where'], 'value' => $kinds[strtok($f['key'], '|')] ?? '', 'note' => $f['text']], array_slice($found, 0, 20));
                $out['actions'] = [['label' => 'Ir a Inventario', 'link' => $rule['link']]];
                break;

            case 'custody_missing':
                $missing = $isToday ? ($facts['custody_missing'] ?? []) : [];
                if ($missing === []) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($missing);
                $value = array_sum(array_column($missing, 'value'));
                $out['title'] = ($n === 1 ? '1 pieza no ha vuelto a su agencia' : "{$n} piezas no han vuelto a sus agencias") . ' · ' . self::money($value);
                // Segunda revisión de la .224: la que falta porque un pedido volvió a salir sin la pieza del motorizado la puede
                // cerrar también la agencia desde su barra. P1S2 (P1): se aparta y tiene las cuatro decisiones.
                // Revisión de la P1S2 (fidelidad 7, regresiones 7): el texto dice lo de cada tipo de pieza que hay (las «Por
                // confirmar» solo tienen «Ya volvió» y «Esperar»; la dañada, «Está buena, a la venta») y solo dice «apartada» si
                // de verdad se apartó
                $owed = array_values(array_filter($missing, fn (array $c) => ($c['status'] ?? '') === 'owed_missing'));
                $owedN = count($owed);
                $holdN = count(array_filter($missing, fn (array $c) => ($c['kind'] ?? '') === 'street_hold'));
                $damagedN = count(array_filter($missing, fn (array $c) => !empty($c['damaged'])));
                $restN = $n - $owedN - $holdN - $damagedN;
                $allHeld = $owedN > 0 && count(array_filter($owed, fn (array $c) => (int) ($c['owed']['held'] ?? 0) >= (int) ($c['quantity'] ?? 1))) === $owedN;
                $parts = [$owedN === 0 ? 'La agencia no puede cerrarlas: lo decides tú en «Piezas en la calle».'
                    : ($owedN === $n ? 'Lo decides tú en «Piezas en la calle»; la agencia también la puede cerrar desde su barra cuando la traiga.'
                        : 'Lo decides tú en «Piezas en la calle»; la agencia solo puede cerrar, desde su barra, las de un pedido que volvió a salir sin la pieza que el motorizado debía.')];
                if ($restN > 0) {
                    $parts[] = ($restN === $n ? 'Para cada una' : 'Las que no volvieron') . ': «Apareció», «Pérdida», «Descontar a la agencia» o «Esperar».';
                }
                if ($owedN > 0) {
                    $parts[] = ($owedN === 1 ? 'La que falta porque un pedido volvió a salir sin la pieza del motorizado ' : 'Las que faltan porque un pedido volvió a salir sin la pieza del motorizado ')
                        . ($allHeld ? ($owedN === 1 ? 'ya está apartada' : 'ya están apartadas') . ' (no se venden)' : 'se apartan del estante en cuanto hay piezas (no se venden)')
                        . ': «Apareció», «Pérdida», «Descontar a la agencia» o «Esperar».';
                }
                if ($damagedN > 0) {
                    $parts[] = ($damagedN === 1 ? 'La que llegó dañada' : 'Las que llegaron dañadas') . ': mira la foto y elige «Está buena, a la venta» (en un cambio, «Queda en revisión»), «Pérdida», «Descontar a la agencia» o «Esperar».';
                }
                if ($holdN > 0) {
                    $parts[] = ($holdN === 1 ? 'La «Por confirmar» solo tiene' : 'Las «Por confirmar» solo tienen') . ' «Ya volvió» y «Esperar» (siguen apartadas para su pedido).';
                }
                $out['details'] = implode(' ', $parts);
                $out['lines'] = array_map(fn (array $c) => [
                    'label' => $c['order'] . ' · ' . $c['product'] . ($c['size'] ? " ({$c['size']})" : ''),
                    'value' => $c['agency'],
                    // Revisión de la .224: la que falta porque el pedido volvió a salir sin la pieza que el motorizado debía
                    'note' => (($c['status'] ?? '') === 'owed_missing' && !empty($c['owed']['note'])
                        ? $c['owed']['note'] . ': ' . ($c['rider'] ?? 'el motorizado') . ' todavía tiene la suya'
                        : (!empty($c['damaged']) ? 'Llegó dañada: mira la foto' // P1S2 (S2)
                        : ($c['no_reason_label'] ? 'La agencia dijo: ' . mb_strtolower($c['no_reason_label']) . ($c['no_note'] ? " ({$c['no_note']})" : '') : 'Vencida sin respuesta')))
                        . ' · salió ' . $c['left'],
                ], array_slice($missing, 0, 30));
                $out['actions'] = [['label' => 'Ir a Piezas en la calle', 'link' => $rule['link']]];
                break;

            case 'receipt_check':
                $receipts = $isToday ? ($facts['receipt_check'] ?? []) : [];
                $diffs = $receipts['differences'] ?? [];
                $waiting = $receipts['waiting'] ?? [];
                if ($diffs === [] && $waiting === []) {
                    $out['hidden'] = true;
                    break;
                }
                $parts = [];
                if ($diffs) {
                    $parts[] = count($diffs) === 1 ? '1 diferencia por decidir' : count($diffs) . ' diferencias por decidir';
                }
                if ($waiting) {
                    $parts[] = count($waiting) === 1 ? '1 recepción sin contar' : count($waiting) . ' recepciones sin contar';
                }
                $out['title'] = 'Recepciones: ' . implode(' · ', $parts);
                $out['details'] = 'Lo que no cuadró lo decides en «Piezas en la calle»; lo que sigue sin contar no se vende hasta que la agencia lo firme.';
                $out['lines'] = array_slice([
                    ...array_map(fn (array $c) => ['label' => $c['order'] . ' · ' . $c['product'] . ($c['size'] ? " ({$c['size']})" : ''),
                        'value' => $c['agency'], 'note' => $c['why']], $diffs),
                    ...array_map(fn (array $w) => ['label' => $w['label'], 'value' => $w['warehouse'], 'note' => 'En camino desde ' . $w['since'] . ', sin contar'], $waiting),
                ], 0, 30);
                $out['actions'] = [['label' => 'Ir a Piezas en la calle', 'link' => $rule['link']]];
                break;

            case 'surprise_count':
                $props = $isToday ? ($facts['surprise_count'] ?? []) : [];
                if ($props === []) {
                    $out['hidden'] = true;
                    break;
                }
                $out['title'] = count($props) === 1 ? 'Conteo sorpresa: 1 agencia por aprobar' : 'Conteo sorpresa: ' . count($props) . ' agencias por aprobar';
                $out['details'] = 'Si lo apruebas, la agencia cuenta y firma esos productos hoy.';
                $out['lines'] = array_map(fn (array $p) => ['label' => $p['agency'], 'value' => count($p['products']) . ' productos',
                    'note' => implode(', ', array_column($p['products'], 'product'))], $props);
                $out['actions'] = [['label' => 'Aprobar en Conteos de las agencias', 'link' => $rule['link']]];
                break;

            case 'inventory_radiography':
                $rads = $isToday ? array_filter($facts['inventory_radiography'] ?? [], fn ($r) => $r['this_week']) : [];
                if ($rads === []) {
                    $out['hidden'] = true;
                    break;
                }
                $out['title'] = 'Radiografía de las agencias de esta semana';
                $out['details'] = 'Lo que pasa en cada agencia, lo que se repite y qué hacer.';
                $out['lines'] = array_values(array_map(fn (array $r) => ['label' => $r['agency'], 'value' => $r['source'] === 'ai' ? 'IA' : '',
                    'note' => trim(($r['content']['que_pasa'] ?? '') . ' ' . implode(' ', $r['content']['que_hacer'] ?? []))], $rads));
                $out['actions'] = [['label' => 'Ver en Conteos de las agencias', 'link' => $rule['link']]];
                break;

            case 'inventory_watch':
                $report = $isToday ? ($facts['inventory_watch'] ?? null) : null;
                if (!$report) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($report['findings']);
                $out['title'] = match ($report['verdict']) {
                    'grave' => 'Vigilante del inventario: ' . ($n === 1 ? '1 cosa grave' : "{$n} cosas para revisar, algunas graves"),
                    'atencion' => 'Vigilante del inventario: ' . ($n === 1 ? '1 cosa para revisar' : "{$n} cosas para revisar"),
                    default => 'Vigilante del inventario: todo en orden',
                };
                $out['details'] = $report['summary'];
                $out['lines'] = array_map(fn (array $f) => ['label' => $f['titulo'], 'value' => ['alta' => 'Grave', 'media' => 'Revisar', 'baja' => 'Detalle'][$f['gravedad']] ?? '',
                    'note' => trim($f['prueba'] . ' → ' . $f['que_hacer'], ' →')], array_slice($report['findings'], 0, 20));
                $out['actions'] = [['label' => 'Ir al vigilante', 'link' => $rule['link']]];
                break;

            case 'inventory_security':
                // S8 + CLIENTE (S5): una sola tarea que suma las alarmas de robo que esperan «Es real» o «Falsa alarma» y las
                // posibles ventas no reportadas (el cliente tocó «Sí, me lo entregaron»). Si salió el reporte completo del vigilante
                // (con el punto cero), ese ya trae las alarmas: aquí quedan solo las ventas no reportadas, que el vigilante no trae.
                // Cierre de la .231: la misma tarea suma también los permisos de la S7 (un solo caso, como exige la prueba de la S8)
                $security = $isToday ? ($facts['inventory_security'] ?? null) : null;
                $alarms = $security && empty($facts['inventory_watch']) ? (int) ($security['count'] ?? 0) : 0;
                $sales = $security ? array_values($security['sales'] ?? []) : [];
                // S7 (revisión, fidelidad 5): también los permisos que piden hoy las agencias por un motorizado frenado («Dejar
                // salir hoy» en «Piezas en la calle»). No los trae el reporte del vigilante: salen aunque él salga
                $permits = $isToday ? ($facts['rider_permits'] ?? null) : null;
                $asks = $permits ? (int) $permits['count'] : 0;
                $total = $alarms + count($sales) + $asks;
                if ($total === 0) {
                    $out['hidden'] = true;
                    break;
                }
                $out['title'] = "Seguridad del inventario: {$total} por decidir";
                $salesText = count($sales) === 1
                    ? 'Un cliente dice que sí recibió su pedido, pero se canceló: puede ser una venta que no se reportó. Decide en «Piezas en la calle».'
                    : count($sales) . ' clientes dicen que sí recibieron su pedido, pero se cancelaron: pueden ser ventas que no se reportaron. Decide en «Piezas en la calle».';
                // Cierre de la .231: con solo las alarmas, la frase corta; con algo más, cuántas son (el número de arriba lo suma todo)
                $alarmsText = $sales === [] && $asks === 0 ? 'Cada una trae su prueba. Márcala «Es real» o «Falsa alarma» aquí mismo.'
                    : ($alarms === 1 ? '1 alarma de robo: trae su prueba; márcala «Es real» o «Falsa alarma» aquí mismo.'
                        : "{$alarms} alarmas de robo: cada una trae su prueba; márcalas «Es real» o «Falsa alarma» aquí mismo.");
                $out['details'] = implode(' ', array_filter([
                    $alarms ? $alarmsText : null,
                    $sales ? $salesText : null,
                    $asks ? ($asks === 1 ? 'Una agencia pide' : 'Las agencias piden') . ' permiso para que un motorizado frenado salga hoy: «Dejar salir hoy» en «Piezas en la calle».' : null,
                ]));
                // Primero los permisos de hoy (S7), después las alarmas (S8) y al final las ventas no reportadas (CLIENTE)
                $out['lines'] = [
                    ...($asks ? array_map(fn (array $p) => ['label' => "{$p['rider']} · {$p['agency']}", 'value' => 'Pide permiso',
                        'note' => '«' . $p['reason'] . '»' . ($p['short'] ? " · {$p['short']}" : '')], array_slice($permits['items'], 0, 20)) : []),
                    ...($alarms ? array_map(fn (array $a) => ['label' => $a['title'], 'value' => $a['score'] >= 80 ? 'Grave' : 'Revisar', 'note' => $a['kind_label']],
                        array_slice($security['items'] ?? [], 0, 20)) : []),
                    ...array_map(fn (array $c) => [
                        'label' => ($c['order'] ?? '') . (!empty($c['products']) ? ' · ' . $c['products'] : ''),
                        'value' => (string) ($c['agency'] ?? ''),
                        'note' => 'El cliente tocó «Sí, me lo entregaron»' . (!empty($c['answered_at']) ? ' el ' . $c['answered_at'] : '')
                            . (!empty($c['rider']) ? ' · lo llevaba ' . $c['rider'] : '')
                            . (!empty($c['leader']) ? ' · la líder: ' . mb_strtolower($c['leader']) : ' · la líder todavía no lo revisa'),
                    ], array_slice($sales, 0, 30)),
                ];
                $out['actions'] = [
                    ...($alarms ? [['label' => 'Decidir aquí', 'security' => true]] : []),
                    ...($asks ? [['label' => 'Ver los permisos', 'link' => '/piezas-en-la-calle']] : []),
                    ...($sales ? [['label' => 'Ir a Piezas en la calle', 'link' => '/piezas-en-la-calle']] : []),
                    ...($alarms ? [['label' => 'Ir al vigilante', 'link' => $rule['link']]] : []),
                ];
                $out['link'] = $alarms ? $rule['link'] : '/piezas-en-la-calle';
                break;

            case 'stock_counts':
                $counts = $isToday ? ($facts['stock_counts'] ?? []) : [];
                $review = $counts['review'] ?? [];
                $overdue = $counts['overdue'] ?? [];
                $short = $counts['short'] ?? [];
                if ($review === [] && $overdue === [] && $short === []) {
                    $out['hidden'] = true;
                    break;
                }
                $parts = array_filter([
                    $review ? (count($review) === 1 ? '1 por revisar' : count($review) . ' por revisar') : null,
                    $overdue ? (count($overdue) === 1 ? '1 vencido' : count($overdue) . ' vencidos') : null,
                    $short ? (count($short) === 1 ? '1 faltante por decidir' : count($short) . ' faltantes por decidir') : null,
                ]);
                $out['title'] = 'Conteos: ' . implode(' · ', $parts);
                $out['details'] = 'Los conteos se revisan en «Conteos de las agencias»; los faltantes se deciden en «Piezas en la calle».';
                $out['lines'] = array_slice([
                    ...array_map(fn (array $c) => ['label' => $c['agency'], 'value' => 'Por revisar', 'note' => "Firmado el {$c['when']} · " . ($c['diffs'] === 1 ? '1 diferencia' : "{$c['diffs']} diferencias")], $review),
                    ...array_map(fn (array $c) => ['label' => $c['agency'], 'value' => 'Vencido', 'note' => "Tenía que firmarlo antes del {$c['due']}"], $overdue),
                    ...array_map(fn (array $c) => ['label' => $c['order'] . ' · ' . $c['product'] . ($c['size'] ? " ({$c['size']})" : ''), 'value' => $c['agency'], 'note' => $c['why']], $short),
                ], 0, 30);
                $out['actions'] = [['label' => 'Ir a Conteos de las agencias', 'link' => $rule['link']]];
                break;

            case 'inventory_street':
                $street = $isToday ? ($facts['inventory_street'] ?? []) : [];
                if ($street === []) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($street);
                $out['title'] = $n === 1 ? '1 pedido sigue en la calle después del cierre' : "{$n} pedidos siguen en la calle después del cierre";
                $out['details'] = 'Aclara cada uno con su agencia: si se entregó, que lo marque «Entregado»; si no, que el motorizado devuelva la pieza y el pedido pase a su estado.';
                $out['lines'] = array_map(fn (array $o) => [
                    'label' => '#' . ltrim($o['name'], '#'),
                    'value' => $o['agency'],
                    'note' => $o['status'] . ' desde el ' . $o['since'] . ($o['product'] !== '' ? ' · ' . $o['product'] : ''),
                ], array_slice($street, 0, 30));
                $out['actions'] = [['label' => 'Ir a Órdenes', 'link' => $rule['link']]];
                break;

            case 'inventory_transfers':
                // .249: los traslados olvidados, con «Resolver aquí» (abre la ventana sin salir de «Tu día»)
                $forgotten = $isToday ? ($facts['inventory_transfers'] ?? []) : [];
                if ($forgotten === []) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($forgotten);
                $out['title'] = $n === 1 ? '1 traslado olvidado' : "{$n} traslados olvidados";
                $out['details'] = 'Márcalo «Recibido» si ya llegó, «Salió» si va a una agencia y ya lo mandaste, o «Cancelar» si no se va a hacer: mientras tanto, esa mercancía no se vende en el destino.';
                $out['lines'] = array_map(fn (array $t) => [
                    'label' => "#{$t['id']} · {$t['from']} → {$t['to']}",
                    'value' => "{$t['status_label']} {$t['days']} " . ((int) $t['days'] === 1 ? 'día' : 'días'),
                    'note' => $t['lines'] !== '' ? $t['lines'] : null,
                ], array_slice($forgotten, 0, 30));
                $out['actions'] = [['label' => 'Resolver aquí', 'transfers' => true], ['label' => 'Ir a En camino', 'link' => $rule['link']]];
                break;

            case 'trip_order':
                $order = $isToday ? ($facts['trip_order'] ?? null) : null;
                if (!$order) {
                    $out['hidden'] = true;
                    break;
                }
                $out['title'] = "Pedir la mercancía del viaje del {$order['trip']}";
                $out['details'] = 'Tiene que estar hoy en el almacén: el chofer no espera. Lo que no llegue sale en el viaje siguiente.';
                $out['lines'] = array_slice($order['lines'], 0, 30);
                $out['actions'] = [['label' => 'Ir a los pedidos', 'link' => $rule['link']]];
                break;

            case 'sin_stock_paid':
                $waiting = $isToday ? ($facts['sin_stock_paid'] ?? []) : [];
                if ($waiting === []) {
                    $out['hidden'] = true;
                    break;
                }
                $n = count($waiting);
                $out['title'] = $n === 1 ? '1 pedido pagado está detenido' : "{$n} pedidos pagados están detenidos";
                $out['details'] = 'El cliente ya pagó: el sistema no los cancela. Sin stock: espera la mercancía, o cancela el pedido y después anota la devolución en su ventana. Sin pasar a la agencia, o si volvió de ella: pregúntale a su vendedora qué falta. Antes de devolver, comprueba que el pago llegó.';
                $out['lines'] = array_map(fn (array $o) => [
                    'label' => '#' . ltrim($o['name'], '#'),
                    'value' => match ((int) $o['days']) { 0 => 'hoy', 1 => '1 día', default => $o['days'] . ' días' },
                    'note' => implode(' · ', array_filter([$o['why'] ?? '', $o['product']])) ?: null,
                ], array_slice($waiting, 0, 20));
                if ($n > 20) {
                    $out['lines'][] = ['label' => 'Y ' . ($n - 20) . ' más', 'value' => '', 'note' => 'Míralos en Órdenes'];
                }
                $out['actions'] = [['label' => 'Ir a Órdenes', 'link' => $rule['link']]];
                break;

            case 'refund_due':
                $rows = $isToday ? ($facts['refund_due'] ?? []) : [];
                if ($rows === []) {
                    $out['hidden'] = true;
                    break;
                }
                $owed = array_values(array_filter($rows, fn (array $o) => $o['kind'] === 'owed'));
                $n = count($owed);
                $check = count($rows) - $n;
                $lost = count(array_filter($rows, fn (array $o) => $o['kind'] === 'check' && ($o['not_found'] ?? false)));
                $unseen = $check - $lost;
                $out['title'] = match (true) {
                    $n === 1 => '1 cliente espera que le devuelvas su dinero',
                    $n > 1 => "{$n} clientes esperan que les devuelvas su dinero",
                    $check === 1 => 'Revisa si pagó el cliente de 1 pedido sin entregar',
                    default => "Revisa si pagaron los clientes de {$check} pedidos sin entregar",
                };
                $out['details'] = implode("\n", array_filter([
                    $n > 0 ? 'Pagaron y no recibieron su pedido. Por devolver: ' . self::money((float) array_sum(array_column($owed, 'usd'))) . '. Abre cada pedido, devuélvele y anótalo ahí.' : null,
                    $unseen > 0 ? "De {$unseen} nadie ha comprobado que el dinero llegó: búscalo en el banco antes de devolver." : null,
                    $lost > 0 ? "De {$lost} el dinero no apareció en el banco: resuélvelo primero en «Conciliación»." : null,
                ]));
                $out['lines'] = array_map(fn (array $o) => [
                    'label' => '#' . ltrim($o['name'], '#'),
                    'value' => self::money((float) $o['usd']),
                    'note' => implode(' · ', array_filter([$o['kind'] !== 'check' ? null : (($o['not_found'] ?? false) ? 'No apareció en el banco' : 'Revisa si pagó'),
                        match ((int) $o['days']) { 0 => 'desde hoy', 1 => 'hace 1 día', default => "hace {$o['days']} días" },
                        $o['doubt_usd'] > 0 ? 'y ' . self::money((float) $o['doubt_usd']) . ' por comprobar' : null, $o['product']])),
                    'order_id' => $o['id'], // la línea abre el pedido
                ], array_slice($rows, 0, 20));
                if (count($rows) > 20) {
                    $out['lines'][] = ['label' => 'Y ' . (count($rows) - 20) . ' más', 'value' => '', 'note' => 'Salen cuando resuelvas los de arriba'];
                }
                $out['actions'] = [['label' => 'Ir a Órdenes', 'link' => $rule['link']]];
                break;

            case 'payment_accounts_off':
                $off = $isToday ? ($facts['payment_accounts_off'] ?? []) : [];
                if ($off === []) {
                    $out['hidden'] = true;
                    break;
                }
                $n = array_sum(array_map(fn (array $a) => (int) $a['open'], $off));
                $out['title'] = $n === 1 ? '1 orden sigue con una cuenta desactivada' : "{$n} órdenes siguen con una cuenta desactivada";
                $out['details'] = 'La agencia les dice «pide la cuenta a la vendedora» hasta que las pases a otra cuenta.';
                $out['lines'] = array_map(fn (array $a) => [
                    'label' => (string) $a['name'],
                    'value' => (int) $a['open'] === 1 ? '1 orden' : "{$a['open']} órdenes",
                    'note' => null,
                ], array_slice($off, 0, 20));
                $out['actions'] = [['label' => 'Ir a Cuentas de la empresa', 'link' => $rule['link']]];
                break;

            case 'shipping_fund':
                $funds = $isToday ? ($facts['shipping_fund'] ?? []) : [];
                if ($funds === []) {
                    $out['hidden'] = true;
                    break;
                }
                $low = array_values(array_filter($funds, fn (array $f) => $f['low']));
                $missing = array_sum(array_map(fn (array $f) => count($f['missing']), $funds));
                $guides = array_sum(array_map(fn (array $f) => $f['review'] + $f['collect'], $funds));
                $out['title'] = match (true) {
                    count($low) === 1 => "Carga el fondo de envíos de {$low[0]['agency']}",
                    $low !== [] => 'Carga el fondo de envíos de ' . count($low) . ' agencias',
                    $missing > 0 => $missing === 1 ? 'Una carga del fondo de envíos no llegó' : "{$missing} cargas del fondo de envíos no llegaron",
                    default => $guides === 1 ? 'Fondo de envíos: 1 guía por mirar' : "Fondo de envíos: {$guides} guías por mirar",
                };
                $out['details'] = $low !== [] ? 'Haz el pago móvil y sube la captura en «Cargar fondo».' : 'Ábrelo y mira qué falta.';
                $out['lines'] = [];
                foreach ($funds as $f) {
                    if ($f['low']) {
                        $out['lines'][] = ['label' => $f['agency'], 'value' => 'Queda poco', 'note' => $f['text']];
                    }
                    foreach ($f['missing'] as $m) {
                        $out['lines'][] = ['label' => $f['agency'], 'value' => $m['amount'], 'note' => "Dice que no le llegó el pago móvil del {$m['day']} (referencia {$m['reference']})."];
                    }
                    if ($f['collect'] > 0) {
                        $out['lines'][] = ['label' => $f['agency'], 'value' => $f['collect'] === 1 ? '1 guía' : "{$f['collect']} guías",
                            'note' => 'Con cobro a destino: no se descuenta. Ya le avisamos para que la cambie.'];
                    }
                    if ($f['review'] > 0) {
                        $out['lines'][] = ['label' => $f['agency'], 'value' => $f['review'] === 1 ? '1 guía' : "{$f['review']} guías",
                            'note' => 'No se sabe cuánto cobró: corrige el monto en el pedido.'];
                    }
                }
                $out['actions'] = [['label' => 'Ir al fondo de envíos', 'link' => $rule['link']]];
                break;

            case 'nuevo_con_vendedora':
                $hidden = $isToday ? ($facts['nuevo_con_vendedora'] ?? []) : [];
                if ($hidden === []) {
                    $out['hidden'] = true;
                    break;
                }
                // Todos los que hay (la lista llega hasta 50)
                $n = max(count($hidden), (int) ($facts['nuevo_con_vendedora_total'] ?? 0));
                $out['title'] = $n === 1 ? '1 pedido en «Nuevo» con vendedora: nadie lo ve' : "{$n} pedidos en «Nuevo» con vendedora: nadie los ve";
                $out['details'] = 'Toca el círculo de la tarjeta y elige la vendedora (la misma u otra): pasa a «Asignado a vendedor», donde ella lo ve.';
                $out['lines'] = array_map(fn (array $o) => [
                    'label' => '#' . ltrim($o['name'], '#'),
                    'value' => $o['seller'],
                    'note' => $o['since'] !== '' ? "en «Nuevo» desde el {$o['since']}" : null,
                ], array_slice($hidden, 0, 20));
                $out['actions'] = [['label' => 'Ir a Órdenes', 'link' => $rule['link']]];
                break;

            case 'inventory':
                if ($isToday && isset($facts['inventory'])) {
                    $text = self::inventoryText($facts['inventory']);
                    // 24/12/2026: solo pide algo si hay productos en rojo; lo que está en naranja se dice, pero no urge
                    $red = (int) ($facts['inventory']['red'] ?? 0);
                    $out['auto_done'] = $red === 0;
                    $out['auto_note'] = $red === 0 ? ($text === null ? 'Ningún producto en rojo ni en naranja.' : 'Ningún producto en rojo. ' . $text) : null;
                    $out['details'] = $text ?? 'Ningún producto en rojo ni en naranja.';
                } else {
                    $out['details'] = 'Mira los productos en rojo o en naranja y si hay que reabastecer.';
                }
                $out['actions'] = [['label' => 'Ir a reabastecimiento', 'link' => $rule['link']]];
                break;

            case 'meta_analysis':
                $seen = $facts['meta_analysis_days'][$due] ?? null;
                $out['auto_done'] = $seen !== null;
                $out['auto_note'] = $seen !== null ? "Lo abriste a las {$seen}." : null;
                // .71: la rutina de la mañana, con lo de hoy
                $out['details'] = $isToday && isset($facts['meta_routine']) ? self::routineText($facts['meta_routine'])
                    : 'Lo urgente de tus campañas, qué hacer con cada creativo (ESCALAR, MANTENER, PARAR o ITERAR) y lo que le llegó solo al editor líder.';
                $out['actions'] = [['label' => 'Abrir el análisis', 'link' => $rule['link']]];
                break;

            case 'meta_recheck': // .233
            case 'meta_profile': // la ficha obligatoria
            case 'meta_queue':
            case 'meta_angles':
            case 'meta_deliveries':
            case 'landing_revert': // tienda-12
            case 'meta_owner_review':
            case 'meta_flow':
            case 'meta_bank':
            case 'editors_week':
            case 'learnings_week':
                MetaReminderRules::fill($key, $out, $due, $today, $facts);
                break;

            case 'review_3days':
                [$from, $to] = [$d->subDays(3), $d->subDay()];
                $out['details'] = 'Del ' . Schedule::dayName($from->toDateString()) . ' al ' . Schedule::dayName($to->toDateString()) . '.';
                self::reportReview($out, 'daily', $from, $to, $facts);
                break;

            case 'review_week':
                [$from, $to] = self::lastWeek($d);
                $out['details'] = 'Del ' . Schedule::dayName($from->toDateString()) . ' al ' . Schedule::dayName($to->toDateString())
                    . ': cuánto se ganó, cuánto se perdió y por producto.';
                self::reportReview($out, 'weekly', $from, $to, $facts);
                break;

            case 'review_month':
                $from = $d->startOfMonth()->subMonthNoOverflow();
                $to = $from->endOfMonth()->startOfDay();
                $out['title'] = 'Revisar el mes pasado (' . self::monthName($from) . ')';
                $out['details'] = 'Del ' . $from->format('j/n') . ' al ' . $to->format('j/n') . ': el mes completo.';
                self::reportReview($out, 'monthly', $from, $to, $facts);
                break;

            case 'goals_month':
                $next = $d->startOfMonth()->addMonthNoOverflow();
                $done = in_array($next->format('Y-m'), $facts['goal_months'] ?? [], true);
                $out['title'] = 'Poner las metas de ' . self::monthName($next);
                $out['details'] = 'Ventas, ganancia y efectividad de ' . self::monthName($next) . '. Tienes los números de este mes de referencia.';
                $out['auto_done'] = $done;
                $out['auto_note'] = $done ? 'Ya pusiste las metas de ' . self::monthName($next) . '.' : null;
                $out['actions'] = [['label' => 'Poner metas', 'link' => $rule['link']]];
                break;
        }

        return $out;
    }

    /**
     * `.71`: la rutina de hoy en una frase: "Lo urgente: 3 cosas. Creativos: 2 PARAR · 1 ESCALAR · 2 ITERAR. Al editor
     * líder le llegaron 2 encargos (1 espera cupo para mañana)."
     *
     * @param array{ready: bool, urgent: int, calls: array<string, int>, sent: int, waiting: int} $r
     */
    public static function routineText(array $r): string
    {
        if (!$r['ready']) {
            return 'El análisis de hoy sale a las 12:30 a. m. (hora de Venezuela): lo urgente, qué hacer con cada creativo y lo que le llega solo al editor líder.';
        }
        $parts = [$r['urgent'] > 0 ? 'Lo urgente: ' . ($r['urgent'] === 1 ? '1 cosa.' : "{$r['urgent']} cosas.") : 'Nada urgente en tus campañas.'];
        if ($r['calls']) {
            $parts[] = 'Creativos: ' . implode(' · ', array_map(fn ($label, $n) => "{$n} {$label}", array_keys($r['calls']), $r['calls'])) . '.';
        }
        if ($r['sent'] + $r['waiting'] > 0) {
            $parts[] = 'Al editor líder le ' . ($r['sent'] === 1 ? 'llegó 1 encargo' : "llegaron {$r['sent']} encargos")
                . ($r['waiting'] > 0 ? ' (' . $r['waiting'] . ' ' . ($r['waiting'] === 1 ? 'espera' : 'esperan') . ' cupo para mañana)' : '') . '.';
        }

        return implode(' ', $parts);
    }

    /** "BCV: $ 36,50 y € 39,80 · Binance: $ 40,10. Guardadas el 29/10 a las 9:12." */
    public static function ratesText(array $rates): string
    {
        $n = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', '.');
        $text = "BCV: \$ {$n($rates['bcv_usd'] ?? null)} y € {$n($rates['bcv_eur'] ?? null)} · Binance: \$ {$n($rates['binance_usd'] ?? null)}.";
        if (!empty($rates['updated_at'])) {
            $at = CarbonImmutable::parse($rates['updated_at']);
            $text .= ' Guardadas el ' . $at->format('j/n') . ' a las ' . $at->format('G:i') . '.';
        }

        return $text;
    }

    /**
     * "Faltan 2 días: lun 26/10 (falta 1 extracto), mar 27/10 (3 pagos por revisar)."
     *
     * @param list<array{date: string, missing_statements: int, incidents: int}> $days
     */
    public static function reconciliationText(array $days): string
    {
        $parts = array_map(function (array $day) {
            $why = [];
            if ($day['missing_statements'] > 0) {
                $why[] = $day['missing_statements'] === 1 ? 'falta 1 extracto' : "faltan {$day['missing_statements']} extractos";
            }
            if ($day['incidents'] > 0) {
                $why[] = $day['incidents'] === 1 ? '1 pago por revisar' : "{$day['incidents']} pagos por revisar";
            }

            return Schedule::dayName($day['date']) . ($why ? ' (' . implode(', ', $why) . ')' : ' (por terminar)');
        }, array_slice($days, 0, 5));
        $more = count($days) > 5 ? ' y ' . (count($days) - 5) . ' más' : '';

        return (count($days) === 1 ? 'Falta 1 día: ' : 'Faltan ' . count($days) . ' días: ') . implode(', ', $parts) . $more . '.';
    }

    /** "1 comprobante y 2 vueltos por pagar." (null: nada por aprobar). */
    public static function approvalsText(array $counts): ?string
    {
        $parts = [];
        if (array_key_exists('receipts_blocking', $counts)) {
            // .234 (dinero-16): lo que frena una entrega y lo que solo avisa, por separado (en «observe», lo que frenaría)
            $blocking = (int) $counts['receipts_blocking'];
            $notice = (int) ($counts['receipts_notice'] ?? 0);
            if ($blocking > 0) {
                // revisión de la .234 (15/12/2026): apagada no es «solo avisa»
                $why = ($counts['mode'] ?? 'enforce') === 'off' ? '(hoy la revisión está apagada)' : '(hoy la revisión solo avisa)';
                $parts[] = ($counts['mode'] ?? 'enforce') === 'enforce'
                    ? ($blocking === 1 ? '1 comprobante frena una entrega' : "{$blocking} comprobantes frenan una entrega")
                    : ($blocking === 1 ? "1 comprobante frenaría una entrega {$why}" : "{$blocking} comprobantes frenarían una entrega {$why}");
            }
            if ($notice > 0) {
                $parts[] = $notice === 1 ? '1 comprobante solo avisa' : "{$notice} comprobantes solo avisan";
            }
        } elseif (($counts['receipts'] ?? 0) > 0) {
            $parts[] = $counts['receipts'] === 1 ? '1 comprobante por revisar' : "{$counts['receipts']} comprobantes por revisar";
        }
        // .234, la decisión del dueño (14/12/2026): el pago del formulario con la tasa rara no se entrega sin su aprobación
        if (($holds = (int) ($counts['rate_holds'] ?? 0)) > 0) {
            $parts[] = $holds === 1 ? '1 pago del formulario con la tasa rara espera tu aprobación' : "{$holds} pagos del formulario con la tasa rara esperan tu aprobación";
        }
        if (($counts['to_validate'] ?? 0) > 0) {
            $parts[] = $counts['to_validate'] === 1 ? '1 vuelto por validar' : "{$counts['to_validate']} vueltos por validar";
        }
        if (($counts['to_pay'] ?? 0) > 0) {
            $parts[] = $counts['to_pay'] === 1 ? '1 vuelto por pagar' : "{$counts['to_pay']} vueltos por pagar";
        }

        return $parts ? self::joinList($parts) . '.' : null;
    }

    /** "2 productos en rojo y 1 en naranja." (null: ninguno). */
    public static function inventoryText(array $counts): ?string
    {
        $red = (int) ($counts['red'] ?? 0);
        $orange = (int) ($counts['orange'] ?? 0);
        if ($red === 0 && $orange === 0) {
            return null;
        }
        $parts = [];
        if ($red > 0) {
            $parts[] = ($red === 1 ? '1 producto' : "{$red} productos") . ' en rojo';
        }
        if ($orange > 0) {
            $parts[] = ($red > 0 ? $orange : ($orange === 1 ? '1 producto' : "{$orange} productos")) . ' en naranja';
        }

        return implode(' y ', $parts) . '.';
    }

    /** La semana de lunes a domingo anterior a ese día (la que se paga o se revisa). */
    public static function lastWeek(CarbonImmutable $day): array
    {
        $from = $day->startOfDay()->subDays($day->dayOfWeekIso - 1)->subWeek();

        return [$from, $from->addDays(6)];
    }

    /** "8 personas, total $282,50." */
    public static function sellersSummary(array $rows): string
    {
        if ($rows === []) {
            return 'nadie ganó comisiones esa semana.';
        }
        $total = array_sum(array_column($rows, 'total'));

        return (count($rows) === 1 ? '1 persona' : count($rows) . ' personas') . ', total ' . self::money($total) . '.';
    }

    /** "comisiones $15,00 · upsells $2,00 · líder $3,00" (sin las partes en cero). */
    public static function sellerParts(array $row): ?string
    {
        $parts = [];
        foreach (['orders' => 'comisiones', 'upsells' => 'upsells', 'leadership' => 'líder'] as $key => $label) {
            if (($row[$key] ?? 0) > 0.004) {
                $parts[] = $label . ' ' . self::money($row[$key]);
            }
        }

        return $parts ? implode(' · ', $parts) : null;
    }

    /** "3 agencias: 1 pagada y 2 por pagar ($240,00)." */
    public static function closuresSummary(array $rows): string
    {
        if ($rows === []) {
            return 'no hubo cierres de agencias.';
        }
        $unpaid = array_filter($rows, fn ($r) => !$r['paid']);
        $paid = count($rows) - count($unpaid);
        $owed = array_sum(array_map(fn ($r) => (float) ($r['amount'] ?? 0), $unpaid));
        $text = (count($rows) === 1 ? '1 agencia' : count($rows) . ' agencias') . ': ';
        if ($unpaid === []) {
            return $text . (count($rows) === 1 ? 'pagada.' : 'todas pagadas.');
        }
        $parts = [];
        if ($paid > 0) {
            $parts[] = $paid === 1 ? '1 pagada' : "{$paid} pagadas";
        }
        $parts[] = (count($unpaid) === 1 ? '1 por pagar' : count($unpaid) . ' por pagar') . ($owed > 0 ? ' (' . self::money($owed) . ')' : '');

        return $text . implode(' y ', $parts) . '.';
    }

    /**
     * .250: un pago al equipo registrado: "Pagado $20,50 el 14/12 desde Caja USD" o, en bolívares, "Pagado Bs 4.000,00
     * (≈ $10,00) el 14/12 desde Banesco".
     *
     * @param array{amount: float, currency: string, amount_usd: float, paid_at: string, account: ?string} $p
     */
    public static function paidText(array $p): string
    {
        return 'Pagado ' . ExpenseRules::amount((float) $p['amount'], $p['currency'])
            . ($p['currency'] === 'VES' ? ' (≈ ' . self::money((float) $p['amount_usd']) . ')' : '')
            . ' el ' . CarbonImmutable::parse($p['paid_at'])->format('j/n') . ($p['account'] ? " desde {$p['account']}" : '');
    }

    /** "$1.234,56" (como el resto del panel). */
    public static function money(float $value): string
    {
        return ($value < 0 ? '−$' : '$') . number_format(abs($value), 2, ',', '.');
    }

    public static function monthName(CarbonImmutable $d): string
    {
        return ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'][$d->month - 1];
    }

    /** "Del lunes 19/10 al domingo 25/10". */
    private static function weekLabel(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return 'Del ' . Schedule::dayName($from->toDateString()) . ' al ' . Schedule::dayName($to->toDateString());
    }

    /**
     * .48b-2: una revisión abre su reporte del negocio de esas fechas (y el Panel, de segundo) y se tilda sola cuando el
     * dueño abrió ese reporte (report_views: "tipo|desde|hasta" => la hora).
     */
    private static function reportReview(array &$out, string $type, CarbonImmutable $from, CarbonImmutable $to, array $facts): void
    {
        $seen = $facts['report_views']["{$type}|{$from->toDateString()}|{$to->toDateString()}"] ?? null;
        $out['auto_done'] = $seen !== null;
        $out['auto_note'] = $seen !== null ? "Abriste el reporte a las {$seen}." : null;
        $out['link'] = '/reportes-negocio?tipo=' . $type . '&desde=' . $from->toDateString() . '&hasta=' . $to->toDateString();
        $out['actions'] = [['label' => 'Abrir el reporte', 'link' => $out['link']], ['label' => 'Abrir panel', 'link' => self::panelLink($from, $to)]];
    }

    /** El Panel del dueño con esas fechas ya puestas. */
    private static function panelLink(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return '/panel-dueno?desde=' . $from->toDateString() . '&hasta=' . $to->toDateString();
    }

    private static function joinList(array $parts): string
    {
        $last = array_pop($parts);

        return $parts ? implode(', ', $parts) . ' y ' . $last : $last;
    }
}

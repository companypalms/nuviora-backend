<?php

namespace App\Services\Calendar\Rules;

/**
 * «Qué automatizar» (dueño, 24/12/2026: «hacer del negocio una máquina más automática que dependa menos de mí»). PHP puro: qué
 * se recomienda para cada tarea del sistema, qué sigue siendo del dueño y las cuentas de las horas.
 *
 * Los textos de CATALOG están escritos y revisados a mano: si algo de aquí se automatiza o cambia, se cambia su texto. La IA
 * solo escribe lo de sus notas y lo que él pide (Automation\AutomationWriter). Nada de esto enciende nada.
 * "left": los minutos que igual le quedarían al dueño cada vez. null: todavía no hay una manera elegida («Por resolver»).
 */
final class Automation
{
    /** Con menos días contados no se dan horas: serían inventadas. */
    public const NEEDED_DAYS = 14;

    public const MONTH = 30;

    /** «Todavía no» vuelve a salir a los 30 días. */
    public const LATER_DAYS = 30;

    /** Cuántas se ven a la vez (las que él pidió salen siempre). */
    public const MAX_SHOWN = 6;

    /** Una nota suya que se repite se le propone desde esta media hora al mes. */
    public const MIN_NOTE_MINUTES = 30;

    public const WAYS = ['ia', 'sistema', 'persona'];

    public const CATALOG = [
        'conciliacion' => [
            'title' => 'Conciliar los bancos', 'rules' => ['reconciliation'], 'best' => 'ia', 'left' => 5,
            'why' => 'Casi todo es bajar movimientos y buscar pagos, y eso no necesita tu criterio.',
            'ia' => 'Claude baja los movimientos, los sube y te pasa solo los casos dudosos.',
            'sistema' => 'Ya busca cada pago solo, pero no puede entrar al banco.',
            'persona' => 'Tendría que entrar a tus cuentas. Es lo más delicado.',
            'first' => 'Terminar la prueba con tus dos bancos.',
            'care' => 'La clave la escribes tú. Claude solo mira: nunca paga ni transfiere.',
            'you' => 'Entrar al banco y decidir los dudosos, unos 5 minutos.',
        ],
        'aprobaciones' => [
            'title' => 'Aprobar comprobantes y vueltos', 'rules' => ['approvals'], 'best' => 'persona', 'left' => 2,
            'why' => 'La mayoría se decide mirando la foto y el monto. No hace falta que seas siempre tú.',
            'ia' => 'Ya lee cada comprobante y dice si cuadra. No aprueba: eso lo hace una persona.',
            'sistema' => 'Ya junta en un solo lugar todo lo que espera.',
            'persona' => 'Un Gerente ya puede entrar a «Por aprobar» y resolver casi todo.',
            'first' => 'Decidir quién lo hace y hasta qué monto.',
            'care' => 'Que no apruebe la misma persona que entregó o vendió.',
            'you' => 'Los pagos con la tasa rara y los que fueron a otra cuenta: esos solo los apruebas tú.',
        ],
        'inventario' => [
            'title' => 'Seguir las recepciones, los conteos y las piezas que no vuelven',
            'rules' => ['custody_missing', 'receipt_check', 'stock_counts', 'surprise_count', 'inventory_street', 'inventory_transfers', 'inventory_watch', 'inventory_ledger', 'inventory_security', 'inventory_radiography'],
            'best' => 'persona', 'left' => 5,
            'why' => 'Es llamar, preguntar y comprobar. El sistema ya te dice qué falta, pero alguien tiene que perseguirlo.',
            'ia' => 'Puede escribir el mensaje y ordenar la lista. No puede ir a contar piezas.',
            'sistema' => 'Ya avisa qué no ha vuelto y qué falta contar.',
            'persona' => 'Una persona de operaciones llama a las agencias y te trae solo lo que no pudo resolver.',
            'first' => 'Mirar si estas horas alcanzan para un puesto. Si no, conviene juntarlas con otras tareas parecidas.',
            'care' => 'Que vea el inventario, pero no el dinero.',
            'you' => 'Decidir los casos que esa persona no pudo cerrar.',
        ],
        'chat' => [
            'title' => 'Contestar a los clientes del chat de la tienda', 'rules' => ['store_chat_callbacks'], 'best' => 'persona', 'left' => 0,
            'why' => 'Tus vendedoras ya hablan con clientes todo el día. Esto te llega a ti solo porque nadie más lo tiene asignado.',
            'ia' => 'Ya contesta lo que sabe. Esto es lo que no supo responder.',
            'sistema' => 'Puede repartir cada cliente a una vendedora y avisarte si pasan 3 días.',
            'persona' => 'Las vendedoras que ya tienes. No hace falta contratar.',
            'first' => 'Que el sistema les reparta esos clientes. Es un cambio pequeño.',
            'care' => 'Que ningún cliente se quede sin respuesta.',
            'you' => 'Nada, salvo lo que se quede quieto.',
        ],
        'videos' => [
            'title' => 'Revisar los videos que entregan', 'rules' => ['meta_deliveries'], 'best' => 'ia', 'left' => 5,
            'why' => 'La IA puede mirar cada video y avisar lo raro. Falta comprobar que acierta para que tú mires solo lo dudoso.',
            'ia' => 'Mira el video completo y te dice qué revisar y en qué segundo.',
            'sistema' => 'Ya comprueba que la entrega esté completa.',
            'persona' => 'El líder de editores puede revisar primero.',
            'first' => 'Marcar «Acertó» o «Se equivocó» en los primeros 30 videos.',
            'care' => 'Mientras no acierte casi siempre, decide una persona.',
            'you' => 'La última palabra en los dudosos.',
        ],
        'editores' => [
            'title' => 'Estar pendiente de que los editores vayan al día', 'rules' => ['meta_flow'], 'best' => 'persona', 'left' => 0,
            'why' => 'Es preguntar y recordar. Eso le toca a quien dirige a los editores.',
            'ia' => 'No hace falta: el sistema ya sabe quién va atrasado.',
            'sistema' => 'Podría avisarle solo al líder y al editor, y a ti únicamente si pasan varios días.',
            'persona' => 'El líder de editores, que ya reparte y revisa.',
            'first' => 'Acordar con el líder que esto es suyo.',
            'care' => 'Que te llegue un aviso si el atraso sigue.',
            'you' => 'Solo los atrasos largos.',
        ],
        'compras' => [
            'title' => 'Revisar el inventario bajo', 'rules' => ['inventory', 'trip_order'], 'best' => 'sistema', 'left' => 3,
            'why' => 'El sistema ya sabe cuánto se vende y cuánto queda. Mirar producto por producto es repetir esa cuenta.',
            'ia' => 'Puede explicarte el plan, pero la cuenta la hace mejor el sistema.',
            'sistema' => 'El plan de compras ya calcula qué comprar y cuánto. Puede prepararse solo cada semana.',
            'persona' => 'No hace falta para sacar la cuenta.',
            'first' => 'Revisar tú unas semanas si el plan propone bien.',
            'care' => 'Que nunca compre solo: comprar lo decides tú.',
            'you' => 'Leer el plan y aprobarlo.',
        ],
        'tasa' => [
            'title' => 'Revisar la tasa del día', 'rules' => ['rate'], 'best' => null, 'left' => null,
            'why' => 'Todavía no hay una manera elegida. Estas son tres para que las pienses.',
            'ia' => 'Puede avisarte si la tasa guardada se ve vieja o rara. No la cambia.',
            'sistema' => 'Podría traerte el número del día junto al tuyo. Tú lo miras y tocas «Guardar».',
            'persona' => 'Alguien de confianza la revisa cada mañana y la guarda con su nombre.',
            'first' => 'Que tú elijas la manera.',
            'care' => 'Una tasa mala cobra mal todos los pedidos de ese día. Por eso no se cambia sola.',
            'you' => 'Según la manera que elijas.',
        ],
        'fallas' => [
            'title' => 'Repetir lo que falló (la IA, Meta, los comprobantes)', 'rules' => ['ai_failures', 'meta_recheck', 'receipts_reader'], 'best' => 'sistema', 'left' => 0,
            'why' => 'Casi siempre se arregla repitiendo lo mismo.',
            'ia' => 'No hace falta pensar para repetir algo.',
            'sistema' => 'Lo repite solo, y te avisa únicamente si tampoco pudo.',
            'persona' => 'Sería pagar a alguien por tocar un botón.',
            'first' => 'Programarlo. Cada reintento se prueba aparte.',
            'care' => 'Que no repita algo que ya se hizo, como un pago.',
            'you' => 'Solo lo que falle varias veces.',
        ],
    ];

    /** Lo que sigue siendo del dueño: se cuenta, pero no se propone pasarlo. Lo demás va en «Avisos y notas sueltas». */
    public const MINE = [
        'campanas' => ['title' => 'Analizar las campañas', 'rules' => ['meta_analysis', 'review_3days', 'meta_bank', 'meta_angles', 'meta_queue', 'meta_owner_review', 'landing_revert']],
        'numeros' => ['title' => 'Revisar la semana y el mes', 'rules' => ['review_week', 'editors_week', 'learnings_week', 'review_month']],
        'metas' => ['title' => 'Poner las metas', 'rules' => ['goals_month']],
        'pagos' => ['title' => 'Pagar y mover dinero', 'rules' => ['sellers_pay', 'agencies_pay', 'editor_leader_pay', 'refund_due', 'cash_without_account', 'sin_stock_paid', 'shipping_fund']],
    ];

    public const OTHERS = 'Avisos y notas sueltas';

    /** De qué va una tarea del calendario: ['cat', 'conciliacion'], ['mine', 'metas'], ['note', 'note:12'] o ['others', '']. */
    public static function groupOf(string $itemKey): array
    {
        if (str_starts_with($itemKey, 'note:')) {
            return ['note', $itemKey];
        }
        if (str_starts_with($itemKey, 'expense:')) {
            return ['mine', 'pagos'];
        }
        $rule = str_starts_with($itemKey, 'rule:') ? substr($itemKey, 5) : '';
        foreach (['cat' => self::CATALOG, 'mine' => self::MINE] as $kind => $groups) {
            foreach ($groups as $key => $group) {
                if (in_array($rule, $group['rules'], true)) {
                    return [$kind, $key];
                }
            }
        }

        return ['others', ''];
    }

    /** Las veces de los días contados, llevadas a un mes de 30 días. */
    public static function perMonth(int $times, int $days): int
    {
        return $days >= self::MONTH || $days < 1 ? $times : (int) round($times * self::MONTH / $days);
    }

    /** Los minutos al mes que le devolvería; null si todavía no hay una manera elegida. */
    public static function back(int $times, int $minutes, ?int $left): ?int
    {
        return $left === null ? null : $times * max(0, $minutes - $left);
    }

    /** Lo que se contestó, como vale hoy: «Todavía no» deja de valer al mes. */
    public static function answerNow(?string $answer, ?\DateTimeInterface $at, \DateTimeInterface $now): ?string
    {
        return $answer === 'later' && ($at === null || $now->getTimestamp() - $at->getTimestamp() >= self::LATER_DAYS * 86400) ? null : $answer;
    }

    /** La tasa no se cambia sola, y buscarle la manera es decisión del dueño: nunca sale con una manera ya elegida. */
    public static function aboutRate(string $title): bool
    {
        return preg_match('/\b(tasas?|bcv|binance)\b/iu', $title) === 1;
    }
}

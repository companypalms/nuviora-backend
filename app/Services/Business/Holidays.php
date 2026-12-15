<?php

namespace App\Services\Business;

use App\Models\Setting;
use App\Support\SchemaCheck;
use Carbon\CarbonInterface;

/**
 * n8n-6 · Los feriados: días en que no trabaja nadie, ni las vendedoras ni las agencias (dueño, 15/12/2026, por el chat: «No
 * voy a trabajar ninguno de los 4 días de los feriados que tocan, es decir, ni 24, ni 25, ni 31, ni primero»). Para que esos
 * días no castiguen a nadie, el sistema los trata como un domingo (lo mínimo, revisando qué usa la jornada y el horario de
 * las agencias):
 * - la tienda no abre sola (Shop::opensOnDate: la apertura automática de CheckShopSchedule y «abierta» en Shop::is_open). Sin
 *   la jornada abierta no se reparte nada a las vendedoras, el cierre no cancela ni devuelve a «Nuevo» y «¿Te lo
 *   entregaron?» espera. A mano se puede abrir igual;
 * - «Por devolver»: el plazo y la última hora saltan el feriado (CustodyCases::dueAt y nextOpening), el día sin responder
 *   antes de pasar a «Vencida» no cuenta el feriado (CustodyCases::lateAt: sin retención, sin freno y con el plazo extra si
 *   responde el siguiente día de trabajo), el aviso del cierre dice ese día en vez de «Mañana», y no salen los recordatorios
 *   de cada hora a la agencia (CustodyCases y StockCounts, worksNow);
 * - el conteo del sábado vence al abrir el siguiente día de trabajo (StockCounts::weeklyWindow);
 * - «N pedidos siguen en la calle» de «Tu día» y la barra de la agencia: es el día libre de todas (HoldRelease::restToday);
 * - la alarma de «Asignar a agencia» no cuenta sus horas (TheftAlarms::hoursWithoutRestDays);
 * - la racha de «Tu día» no se corta (TimerRules::streak y best);
 * - «¿Te lo entregaron?» no sale, como n8n (DeliveryQuestion::windowToday).
 * - «Tu día» del dueño (ajuste del dueño del 15/12/2026, por el chat): el feriado es como un domingo: no salen la rutina, el
 *   bloque de Meta Ads ni los pagos; lo que se repite se corre (un pago al día de trabajo anterior, una tarea al siguiente) y
 *   «el último día hábil» no es un feriado (Calendar\Rules\Schedule, con la lista desde Calendar\Calendar::holidays);
 * - el día de pago de la comisión del líder de editores (revisión del 15/12/2026): se adelanta como el recordatorio (el del
 *   31/12 al 30/12) y la quincena se congela esa madrugada (Editors\CommissionRules, con la lista desde Editors\Commissions);
 * - el asistente encuentra lo que un feriado corrió hasta 3 días (Assistant\Actions\Tools\CalendarMarkTool);
 * - «La relectura de Meta no corrió» de un feriado sale el siguiente día de trabajo, como la del domingo (Meta\RecheckWatch).
 * Lo demás no cambia: el reparto a las agencias (si alguien vende un feriado, el pedido se reparte como siempre), lo que sale
 * con la entrega («Antes de recibir», al pasar a «En ruta») y los horarios de los editores.
 *
 * La lista es UNA: el ajuste «business.holidays», fechas «AAAA-MM-DD» de Venezuela, que sembró la migración
 * 2026_12_15_140000_seed_business_holidays con esas 4 fechas. Para los años siguientes (dueño, 14/12/2026: «a mano, sin marcar
 * feriados en el sistema») no hay pantalla: se cambia a mano y n8n tiene la MISMA lista escrita a mano en
 * C:\Nuviora\flujos-n8n\generador\libreria.js (FERIADOS). Si se cambia una, se cambia la otra y se vuelve a generar el flujo.
 */
final class Holidays
{
    public const SETTING = 'business.holidays';

    /** Lo leído se guarda un minuto (como SchemaCheck): sin preguntarle a la base por cada pedido, y un proceso que vive mucho se entera solo. */
    private const MEMO_SECONDS = 60;

    private const MEMO = 'business-holidays';

    /** @return list<string> las fechas «AAAA-MM-DD», sin repetir y en orden */
    public static function dates(): array
    {
        $app = app();
        $known = $app->bound(self::MEMO) ? $app->make(self::MEMO) : null;
        if (is_array($known) && abs(now()->getTimestamp() - $known['at']) < self::MEMO_SECONDS) {
            return $known['dates'];
        }
        $dates = self::read();
        $app->instance(self::MEMO, ['at' => now()->getTimestamp(), 'dates' => $dates]);

        return $dates;
    }

    /** Si ese día (el de Venezuela) es feriado. Acepta un momento o «AAAA-MM-DD». */
    public static function isHoliday(CarbonInterface|string $day): bool
    {
        $date = is_string($day) ? substr(trim($day), 0, 10) : $day->copy()->setTimezone(config('app.timezone'))->toDateString();

        return in_array($date, self::dates(), true);
    }

    /** Olvida lo leído (después de cambiar la lista, y en las pruebas). */
    public static function forget(): void
    {
        app()->forgetInstance(self::MEMO);
    }

    /**
     * Solo las fechas de verdad «AAAA-MM-DD»; lo demás no cuenta.
     *
     * @return list<string>
     */
    public static function clean(mixed $value): array
    {
        $dates = [];
        foreach (is_array($value) ? $value : [] as $d) {
            if (is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $dates[$d] = true;
            }
        }
        $dates = array_keys($dates);
        sort($dates);

        return $dates;
    }

    /** @return list<string> */
    private static function read(): array
    {
        if (!SchemaCheck::hasTable('settings')) {
            return [];
        }
        try {
            return self::clean(Setting::get(self::SETTING));
        } catch (\Throwable) {
            return []; // sin base de datos: sin feriados (como antes)
        }
    }
}

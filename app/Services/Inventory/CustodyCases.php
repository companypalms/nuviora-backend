<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Constants\ReturnReasons;
use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\OrderProduct;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\CustodyReminderNotification;
use App\Services\Agencies\AgencyPrivacy;
use App\Services\Agencies\AgencyRiders;
use App\Services\Agencies\RiderOwners;
use App\Services\Agencies\WorkingHours;
use App\Services\Business\Holidays;
use App\Services\Finance\PurchaseCost;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * .202 Por devolver (dueño, 05/12/2026: "todo motorizado que salga con una orden tiene que regresar a la agencia con los
 * productos que están en esa orden si no entregó… tienen que devolverse esos productos sí o sí"; "debe haber una forma de
 * asegurarnos de que siempre se marque"):
 *
 * - La pieza que salió con el motorizado («Asignado a repartidor» o «En ruta») y vuelve por cualquier camino (rechazo,
 *   cancelación, reprogramado, 48 horas, cambio de agencia, talla o producto) entra a su agencia "en revisión" y abre un
 *   caso «Por devolver»: no se vende hasta que la agencia toque «Llegó» en su Kanban. La que nunca salió vuelve directo.
 *   Si el pedido vuelve a salir, usa su misma pieza (reclaim). La pieza que la agencia retira en un cambio, igual.
 * - El plazo es el cierre de la agencia ese día. Al día siguiente, al abrir el sistema, la agencia responde por cada pieza
 *   (la ventana): «Sí, está aquí» o «No ha llegado» con el porqué. No ha llegado da un solo plazo extra, hasta el cierre de
 *   ese día; «Se perdió o se dañó en la calle» va directo al dueño, y «La tiene el cliente» le avisa en el momento.
 * - Vencido el plazo extra, la agencia recibe un recordatorio cada hora mientras trabaja, y al día siguiente le sale al
 *   dueño en «Tu día» para que decida: «Apareció», «Pérdida», «Descontar a la agencia» o «Esperar». La agencia no puede
 *   decir que una pieza no llegó: solo el dueño cierra lo que no vuelve. En los días de pago a las agencias, «Pagar a las
 *   agencias» le recuerda lo que no volvió.
 * - En el stock, lo por devolver está "en revisión" en su agencia (no se vende, no sale, conserva su lote); «Llegó» la
 *   devuelve a la venta (DefectiveReview restock), «Llegó dañada» la deja en revisión y la pérdida es una baja (merma).
 * - Todo empieza después del punto cero (PuntoCero::done).
 */
class CustodyCases
{
    /** Lo que todavía no se resolvió. */
    public const OPEN = ['pending', 'extended', 'late', 'missing'];

    /** .204: los casos cuyas piezas esperan en revisión en la agencia (un sobrante o una compra sin decidir no están en el stock). */
    public const IN_REVIEW_KINDS = ['return', 'exchange', 'transfer_short', 'purchase_short', 'count_short', 'pickup_short', BadPieces::KIND];

    /** Lo por devolver de verdad (lo que salió con el motorizado); lo demás es de una recepción (.204). */
    public const RETURN_KINDS = ['return', 'exchange'];

    /** Lo que la agencia ve en su columna (lo perdido en la calle ya lo decide el dueño). */
    public const IN_COLUMN = ['pending', 'extended', 'late'];

    public const REASONS = [
        'rider_has' => 'El motorizado todavía la tiene',
        'client_has' => 'La tiene el cliente',
        'lost_street' => 'Se perdió o se dañó en la calle',
        'other' => 'Otro',
    ];

    public const DECISIONS = ['found' => 'Apareció', 'lost' => 'Pérdida', 'charge' => 'Descontar a la agencia', 'wait' => 'Esperar'];

    // ── P1S2 ─────────────────────────────────────────────────────────────────────────────────────────────────────────
    //
    // Dueño (15/12/2026): aprobó hacer todo lo que falta del estudio de seguridad con las opciones recomendadas, «con los
    // interruptores encendidos». P1 (pregunta 35 de trabajo/PENDIENTES.md): la pieza en «Falta» se aparta y la decide el dueño
    // con las cuatro decisiones. S2 («Lo perdido y lo dañado no se cierran solos», pregunta 6): «Se perdió en la calle» y
    // «Llegó dañada» se quedan en la lista de la agencia hasta que decida el dueño, y «Llegó dañada» pide una foto.

    /**
     * P1: lo que el dueño decide de una pieza en «Falta» (el pedido salió con otro motorizado, la soltó sin volver a salir, o la
     * agencia respondió «No ha vuelto»). Como la «Falta» aparta su pieza (holdShort: pasa a revisión, no se vende), ya se puede
     * mover el stock: «Apareció» la devuelve a la venta; «Pérdida» y «Descontar a la agencia» (al precio de venta, regla 79) la
     * dan de baja; «Esperar» la deja apartada y vuelve a preguntar en 2 días.
     */
    public const OWED_DECISIONS = ['found', 'lost', 'charge', 'wait'];

    /** P1: cómo se cerró una «Falta» que decidió el dueño (owed_closed_how). */
    public const OWED_DECIDED = ['found', 'lost', 'charged'];

    /** S2: la foto de «Llegó dañada» (o de la pieza de un cambio) vale si se subió en estas horas. */
    public const PHOTO_HOURS = 24;

    /** S2: dónde se guardan las fotos (la carpeta privada del servidor: solo las ve el dueño, por su ruta). */
    public const PHOTO_DISK = 'local';

    /**
     * Revisión de la P1S2 (fidelidad 10): si el código nuevo llega al servidor antes que su migración, los cambios de estado de
     * los pedidos siguen funcionando: lo de la P1S2 (apartar la «Falta», la pieza dañada) espera a que estén las columnas.
     */
    public static function p1s2Ready(): bool
    {
        return self::schemaHas('custody.p1s2_ready', fn () => Schema::hasColumn('custody_cases', 'owed_out_due'));
    }

    /**
     * Mira una vez por aplicación si algo de la base ya está, y solo recuerda el «sí» (si no, mira otra vez la próxima: la
     * migración puede correr mientras el trabajador de la cola sigue encendido).
     */
    private static function schemaHas(string $key, \Closure $check): bool
    {
        $app = app();
        if ($app->bound($key)) {
            return true;
        }
        if (!$check()) {
            return false;
        }
        $app->instance($key, true);

        return true;
    }

    // ── S1 «Las novedades también se confirman» ──────────────────────────────────────────────────────────────────────
    //
    // Dueño (15/12/2026, aprobada con las opciones recomendadas: «Primero quiero que hagamos todo lo que acabas de decir…
    // vamos a hacerlo ya»; 14/12: «algo muy visible de que si el cliente canceló o cambió de producto o X o Y, el producto
    // que el motorizado tiene que regresar a la agencia y no le deja de aparecer el aviso a la agencia hasta que el motorizado
    // regrese el producto»): un pedido que salió con el motorizado y volvió como novedad o reprogramado abre «Por confirmar»
    // en el momento, SIN mover la pieza (sigue apartada para su pedido: no cae en «Sin Stock» y se puede entregar en la
    // re-entrega). Se cierra con «Llegó», con «Nunca salió: está en el estante» (solo la novedad sin salida marcada), con
    // «Entregado», o pasa a ser el «Por devolver» de hoy si el pedido se cancela o se rechaza. Volver a salir otro día (o con
    // otro motorizado) pide confirmar primero (holdQuestion).

    /** S1: la pieza por confirmar (kind de custody_cases). No está en revisión: la sigue apartando su pedido. */
    public const HOLD = 'street_hold';

    /** S1: lo que el motorizado tiene que traer a la agencia (la barra, «Piezas en la calle», «Tu día» y lo «a tiempo»). */
    public const RIDER_KINDS = ['return', 'exchange', self::HOLD];

    /** S1: los estados que abren «Por confirmar» si el pedido salió con el motorizado. */
    public const HOLD_STATUSES = [OrderStatus::NOVEDADES, OrderStatus::NOVEDAD_SOLUCIONADA, OrderStatus::PROGRAMADO_OTRO_DIA,
        OrderStatus::PROGRAMADO_MAS_TARDE, OrderStatus::REPROGRAMADO_HOY];

    /** S1: lo que el dueño decide de una pieza por confirmar: sin mover el stock (sigue apartada para su pedido). */
    public const HOLD_DECISIONS = ['found', 'wait'];

    /** S1: «con menos de 2 horas para el cierre, el plazo pasa a 2 horas después de abrir el siguiente día de trabajo». */
    public const LAST_HOURS = 2;

    /** S1: lo que deja confirmada la pieza en la bodega (la agencia, o el dueño). */
    public const HOLD_BACK = ['returned', 'never_left', 'found'];

    /** S1: lo que la agencia respondió antes de que el pedido volviera a salir («No ha vuelto»). */
    public const NOT_BACK_NOTE = 'La agencia respondió «No ha vuelto» antes de que el pedido saliera otra vez';

    /**
     * Revisión de la S1 (M2 de los casos): la pieza «Por confirmar» que el pedido soltó sin que nadie la confirmara (por
     * ejemplo, se canceló con «Por devolver» apagado): el sistema la cuenta en el estante, pero la tiene el motorizado.
     */
    public const RELEASED = 'released';

    /**
     * Revisión de la S1 (B2 y regresiones 1): cuándo se publicó la S1 (lo guarda su migración). Lo que salió antes no estaba
     * bajo estas reglas: su plazo se cuenta desde que se abre su tarjeta, no desde la salida (si no, nacería vencido).
     */
    public const SETTING_SINCE = 'custody.holds_since';

    /** Revisión de la S1 (B3): la respuesta «¿Está aquí?» de la agencia, hasta que el pedido de verdad sale (OrderController). */
    private static array $answers = [];

    /**
     * Revisión de la .224: la marca de lo que el motorizado todavía debe (owed_state) mientras no se cierra: open (el pedido
     * volvió a usar la pieza y la agencia no confirmó que llegó) o missing (además falta una pieza: la decide el dueño).
     */
    public const OWED_OPEN = ['open', 'missing'];

    public const UNDO_SECONDS = 60;

    /** «Esperar» vuelve a preguntarle al dueño después de estos días. */
    public const WAIT_DAYS = 2;

    /** Sin horario, los recordatorios de cada hora salen entre estas horas. */
    public const REMIND_HOURS = ['08:00', '20:00'];

    /** Arreglo de la .232 (.237): de quién es cada pieza y su nombre de hoy (se lee una vez por agencia en cada consulta). */
    private ?RiderOwners $owners = null;

    public function __construct(private DefectiveReview $review)
    {
    }

    /**
     * .218 (dueño, 09/12/2026: «No vamos a tener limpieza ni punto cero»; «con interruptor… solo por devolver»): el
     * interruptor de «Por devolver». Guarda cuándo lo encendió el dueño; vacío = apagado. Lo demás de la custodia (lo que
     * llega, el conteo del sábado, los apartados cortos, el vigilante) sigue esperando el punto cero.
     */
    public const SETTING_SWITCH = 'custody.returns_on_at';

    /** «Por devolver» funciona con el punto cero hecho o con su interruptor encendido (.218). */
    public static function enabled(): bool
    {
        return PuntoCero::done() || self::switchOn();
    }

    public static function switchOn(): bool
    {
        return (string) (Setting::get(self::SETTING_SWITCH) ?? '') !== '';
    }

    /** .218: cómo está el interruptor, para «Piezas en la calle». */
    public static function switchState(): array
    {
        $since = (string) (Setting::get(self::SETTING_SWITCH) ?? '');

        return ['on' => self::enabled(), 'switch' => $since !== '', 'since' => $since !== '' ? $since : null, 'by_punto_cero' => PuntoCero::done()];
    }

    /** .218: el dueño enciende o apaga «Por devolver». Al apagarlo, lo que ya está por devolver sigue hasta que lo decida. */
    public function setSwitch(bool $on): array
    {
        $before = self::switchState();
        if ($on !== $before['switch']) {
            Setting::set(self::SETTING_SWITCH, $on ? now()->format('Y-m-d H:i:s') : '');
            InventoryAuditLog::record($on ? 'custody_returns_on' : 'custody_returns_off', 'setting', null, $before, self::switchState());
        }

        return self::switchState();
    }

    /**
     * S6: la pieza guarda también qué motorizado de «Mis motorizados» la tenía (el del pedido, o el de antes si el pedido pasó
     * a otra agencia), para que el freno de la S7 lo siga aunque la agencia le corrija el nombre.
     */
    private static function copyRiderId(CustodyCase $case, Order $order): void
    {
        $id = $order->getAttribute('rider_name') !== null ? $order->getAttribute('agency_rider_id') : $order->getOriginal('agency_rider_id');
        if ($id !== null) {
            $case->agency_rider_id = (int) $id;
        }
    }

    /**
     * .249 (negocio-6): al confirmar que llegó (sin daño), ¿vuelve a la venta? Lo devuelto de un pedido y lo que faltó
     * al recibir o al contar, sí; la pieza de un cambio, solo si el cliente la devolvió por talla (está buena). La de un cambio
     * por defecto, por otro motivo o de antes (sin motivo) queda en revisión para el dueño. En un cambio por talla, solo la
     * pieza de una línea que de verdad cambió de talla (devuelve esta talla y se lleva otra): una línea agregada después o
     * vuelta a su misma talla también queda en revisión (como en OrderStock::intakeDefective).
     */
    public static function restocksOnArrival(CustodyCase $case): bool
    {
        if (in_array($case->kind, ['return', 'transfer_short', 'purchase_short', 'count_short', 'pickup_short'], true)) {
            return true;
        }
        if ($case->kind !== 'exchange' || !$case->order_id || !$case->variant_id) {
            return false;
        }

        // Solo para los cambios se mira la orden (todas sus columnas: los esquemas de antes, sin el motivo, se leen igual)
        return Order::find($case->order_id)?->exchange_reason === ReturnReasons::SIZE
            && OrderProduct::where('order_id', $case->order_id)->where('product_id', $case->product_id)
                ->where('returned_variant_id', $case->variant_id)->whereNotNull('variant_id')
                ->whereColumn('variant_id', '!=', 'returned_variant_id')->exists();
    }

    /** La agencia dueña del almacén, o null si no es el almacén de una agencia. */
    public static function agencyOf(int $warehouseId): ?int
    {
        $id = DB::table('warehouses as w')->join('users as u', 'u.id', '=', 'w.user_id')->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('w.id', $warehouseId)->where('r.description', 'Agencia')->value('u.id');

        return $id ? (int) $id : null;
    }

    /** Cuándo salió la pieza con el motorizado desde que se apartó por última vez, o null si nunca salió de la bodega. */
    public function leftWithRider(Order $order): ?Carbon
    {
        return $this->leftWithRiderMany([(int) $order->id])[(int) $order->id];
    }

    /**
     * Lo mismo para varios pedidos de una vez (.224: la barra de la agencia mira todas sus «Novedades»).
     *
     * @param  list<int>  $orderIds
     * @return array<int, ?Carbon>
     */
    public function leftWithRiderMany(array $orderIds): array
    {
        return array_map(fn (?array $d) => $d['at'] ?? null, $this->departuresMany($orderIds));
    }

    /** S1: la salida de la pieza que el pedido aparta ahora (cuándo y si se saltó la calle), o null si está en la bodega. */
    public function departure(Order $order): ?array
    {
        return $this->departuresMany([(int) $order->id])[(int) $order->id];
    }

    /**
     * La salida de la pieza que cada pedido aparta ahora: desde un minuto antes de la última salida de stock del pedido, la
     * vez que pasó a «Asignado a repartidor» o «En ruta». Sin eso, null: nunca salió con el motorizado.
     *
     * S1 (dueño, 15/12/2026, con la opción recomendada): «una novedad sin marcar la salida cuenta como salida»: si no pasó por
     * la calle, cuenta la primera vez que pasó a «Novedades» (por ejemplo, directo desde «Asignar a agencia»: skipped). Y lo que
     * ya se cerró de su «Por confirmar» marca desde dónde se mira: si la agencia confirmó que la pieza está en la bodega (llegó,
     * nunca salió, apareció) y el pedido no volvió a salir, no está con el motorizado; si volvió a salir o se entregó, cuenta la
     * salida de esa vez (la última que empezó: de un estado que no es la calle a la calle). Un cambio de vendedora (el registro
     * repite el mismo estado) no es una salida.
     *
     * Revisión de la S1 (15/12/2026):
     * - A1 (la trampa): la re-entrega desde «Novedad Solucionada» sale sin estado de calle (la agencia solo puede marcar
     *   «Entregado»). Si el pedido deja «Novedad Solucionada» sin entregarse (vuelve a «Novedades», se cancela, se reprograma),
     *   esa re-entrega cuenta como salida (resent), desde ese momento y sin motorizado anotado. Antes, un «Llegó» honesto
     *   borraba la primera salida y la pieza de la re-entrega volvía a la venta sin pasar por «Por devolver».
     * - M1 de la trampa: por eso la novedad que viene de «Novedad Solucionada» no es una novedad «sin salida» (no tiene «Nunca
     *   salió»): solo la que viene de un estado que no es la calle (casi siempre «Asignar a agencia»).
     * - A2: lo confirmado de su «Por confirmar» solo mueve el punto de partida si el pedido ya no tiene ninguna abierta (en un
     *   pedido de dos piezas, confirmar una no da por vuelta la otra). Lo ya confirmado de cada pieza se mira en confirmedBack.
     * - m1 de los casos: con «Por devolver» apagado, la novedad sin salida no cuenta como salida (como antes de la S1).
     *
     * @param  list<int>  $orderIds
     * @return array<int, ?array{at: Carbon, skipped: bool, resent: bool}>
     */
    public function departuresMany(array $orderIds): array
    {
        $out = array_fill_keys(array_map('intval', $orderIds), null);
        if (!$out) {
            return [];
        }
        $floor = DB::table('inventory_movements')->where('reference_type', OrderStock::REFERENCE)->whereIn('reference_id', array_keys($out))
            ->where('movement_type', 'out')->groupBy('reference_id')->selectRaw('reference_id, MAX(created_at) AS at')->pluck('at', 'reference_id')
            ->filter()->mapWithKeys(fn ($at, $id) => [(int) $id => Carbon::parse($at)->subMinute()]);
        if ($floor->isEmpty()) {
            return $out;
        }
        // S1: lo que ya se cerró de su «Por confirmar». Confirmada en la bodega: desde ese momento. Volvió a salir o se
        // entregó: desde un minuto antes (se cierra en el mismo cambio que la saca a la calle). Revisión de la S1 (A2): solo si
        // el pedido ya no tiene ninguna «Por confirmar» abierta
        $holds = CustodyCase::whereIn('order_id', $floor->keys()->all())->where('kind', self::HOLD)->get(['order_id', 'status', 'confirmed_at']);
        $stillOpen = $holds->whereIn('status', self::OPEN)->pluck('order_id')->map(fn ($id) => (int) $id)->flip();
        foreach ($holds->whereNotIn('status', self::OPEN)->filter(fn ($c) => $c->confirmed_at !== null) as $c) {
            if (isset($stillOpen[(int) $c->order_id])) {
                continue;
            }
            $at = in_array($c->status, self::HOLD_BACK, true) ? $c->confirmed_at->copy()->addSecond() : $c->confirmed_at->copy()->subMinute();
            if ($at->gt($floor[(int) $c->order_id])) {
                $floor[(int) $c->order_id] = $at;
            }
        }

        $st = DB::table('statuses')->pluck('description', 'id');
        $solved = $st->search(OrderStatus::NOVEDAD_SOLUCIONADA);
        $skips = self::enabled();
        $logs = DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $floor->keys()->all())
            ->where(fn ($q) => $q->whereNull('from_status_id')->orWhereColumn('from_status_id', '!=', 'to_status_id'))
            ->where('created_at', '>=', $floor->min())->orderBy('created_at')->orderBy('id')->get(['order_id', 'from_status_id', 'to_status_id', 'created_at']);
        $inStreet = [];
        $novedad = [];
        foreach ($logs as $log) {
            $id = (int) $log->order_id;
            $at = Carbon::parse($log->created_at);
            if ($at->lt($floor[$id])) {
                continue;
            }
            $status = $st[$log->to_status_id] ?? null;
            $from = $log->from_status_id !== null ? ($st[$log->from_status_id] ?? null) : null;
            $street = in_array($status, HoldRelease::STREET, true);
            if ($street && empty($inStreet[$id])) {
                $out[$id] = ['at' => $at, 'skipped' => false, 'resent' => false]; // empieza una salida (van en orden: queda la última)
            } elseif ($solved !== false && (int) $log->from_status_id === (int) $solved && !$street && $status !== OrderStatus::ENTREGADO) {
                $out[$id] = ['at' => $at, 'skipped' => false, 'resent' => true]; // A1: la re-entrega que no se entregó
            }
            if ($skips && $status === OrderStatus::NOVEDADES && !isset($novedad[$id]) && !in_array($from, [...HoldRelease::STREET, OrderStatus::NOVEDAD_SOLUCIONADA], true)) {
                $novedad[$id] = $at;
            }
            $inStreet[$id] = $street;
        }
        foreach ($novedad as $id => $at) {
            $out[$id] ??= ['at' => $at, 'skipped' => true, 'resent' => false]; // la agencia se saltó la calle: la novedad cuenta como salida
        }

        return $out;
    }

    /**
     * Revisión de la S1 (A2 y M5): cuántas piezas de esta bodega, producto y talla ya confirmó la agencia (o el dueño) en la
     * bodega desde esta salida: lo confirmado de sus «Por confirmar» cerradas y lo que ya llegó de la que sigue abierta. Esas
     * vuelven a la venta directo si el pedido las suelta; las demás quedan «Por devolver».
     */
    public function confirmedBack(Order $order, int $warehouseId, int $productId, ?int $variantId, Carbon $since): int
    {
        return (int) CustodyCase::where('order_id', $order->id)->where('kind', self::HOLD)->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->where(fn ($q) => $q->whereIn('status', self::OPEN)
                ->orWhere(fn ($w) => $w->whereIn('status', self::HOLD_BACK)->where('confirmed_at', '>=', $since)))
            ->sum('quantity_back');
    }

    /**
     * S1 (dueño, 15/12/2026, con la opción recomendada): el plazo de lo que salió con el motorizado se cuenta desde la salida:
     * el cierre del día en que salió. Si cuando vuelve faltan menos de 2 horas para ese cierre, el plazo pasa a 2 horas después
     * de abrir el siguiente día de trabajo (una novedad a las 18:20 en PYP, que cierra a las 19:00, vence el martes a las
     * 11:00). Un pedido que se quedó «En ruta» de un día para otro nace vencido: la pieza tenía que volver el día de la salida.
     * Vale para «Por confirmar» y para los rechazos y las cancelaciones («Por devolver»).
     */
    public static function returnDue(?User $agency, Carbon $leftAt, ?Carbon $now = null): Carbon
    {
        $now ??= now();
        $close = self::dueAt($agency, $leftAt);
        if ($now->gte($close)) {
            // Revisión de la S1 (M1 de los casos): después del cierre, pero el mismo día de ese cierre (una novedad a las 19:30
            // de un pedido que salió a las 10:00), es «menos de 2 horas para el cierre»: 2 horas después de abrir. Nace vencido
            // solo lo que pasó de un día para otro
            $tz = config('app.timezone');
            if ($now->copy()->setTimezone($tz)->toDateString() === $close->copy()->setTimezone($tz)->toDateString()) {
                return self::nextOpening($agency, $close)->addHours(self::LAST_HOURS);
            }

            return $close; // nace vencido
        }
        if ($now->copy()->addHours(self::LAST_HOURS)->gt($close)) {
            return self::nextOpening($agency, $close)->addHours(self::LAST_HOURS);
        }

        return $close;
    }

    /**
     * Revisión de la S1 (B2): desde cuándo se cuenta el plazo. Lo que salió antes de publicar la S1 (SETTING_SINCE, que guarda
     * su migración) no estaba bajo estas reglas: se cuenta desde que se abre su tarjeta. Lo demás, desde la salida.
     */
    private static function plazoFrom(Carbon $leftAt): Carbon
    {
        $since = (string) (Setting::get(self::SETTING_SINCE) ?? '');
        if ($since === '') {
            return $leftAt;
        }
        $since = Carbon::parse($since);

        return $leftAt->lt($since) && $since->lte(now()) ? now() : $leftAt;
    }

    /** S1: cuándo abre la agencia el siguiente día que trabaja después de ese cierre (sin hora de abrir: las 8:00). */
    private static function nextOpening(?User $agency, Carbon $close): Carbon
    {
        $schedule = $agency ? WorkingHours::weekSchedule($agency) : null;
        for ($i = 1; $i <= 8; $i++) {
            $day = $close->copy()->startOfDay()->addDays($i);
            $hours = $schedule === null ? [null, null] : ($schedule[$day->dayOfWeekIso] ?? null);
            if ($hours === null || Holidays::isHoliday($day)) {
                continue; // ese día no trabaja (n8n-6: un feriado no trabaja nadie, tenga horario o no)
            }

            return $day->setTimeFromTimeString($hours[0] ?: self::REMIND_HOURS[0]);
        }

        return $close->copy()->addDay()->startOfDay()->setTimeFromTimeString(self::REMIND_HOURS[0]);
    }

    /**
     * El plazo: el cierre de la agencia ese día; si ya cerró (o no trabaja), el cierre del siguiente día que trabaja. n8n-6
     * (dueño, 15/12/2026: «No voy a trabajar ninguno de los 4 días de los feriados que tocan»): un feriado no cuenta, como un
     * día que no trabaja (también para la agencia sin horario).
     */
    public static function dueAt(?User $agency, Carbon $from): Carbon
    {
        $schedule = $agency ? WorkingHours::weekSchedule($agency) : null;
        for ($i = 0; $i < 8; $i++) {
            $day = $from->copy()->startOfDay()->addDays($i);
            if (Holidays::isHoliday($day)) {
                continue;
            }
            if ($schedule === null) {
                $end = $day->copy()->endOfDay();
            } else {
                $hours = $schedule[$day->dayOfWeekIso] ?? null;
                if ($hours === null) {
                    continue;
                }
                $end = $hours[1] ? $day->copy()->setTimeFromTimeString($hours[1]) : $day->copy()->endOfDay();
            }
            if ($end->gt($from)) {
                return $end;
            }
        }

        return $from->copy()->endOfDay();
    }

    /**
     * Cuándo una pieza sin respuesta («pending») pasa a «Vencida»: un día después de su plazo, para que la agencia tenga la
     * ventana del día siguiente. Revisión de la n8n-6 (dueño, 15/12/2026: «No voy a trabajar ninguno de los 4 días de los
     * feriados que tocan»): cada feriado de por medio suma un día. Antes, lo que vencía el 23/12 a las 19:00 pasaba a «Vencida»
     * el 24 (feriado) y el 26 la agencia perdía el plazo extra, se le retenía la pieza y el motorizado amanecía frenado sin un
     * solo día de trabajo para responder. El domingo no cambia (sigue contando, como siempre).
     */
    public static function lateAt(Carbon $due): Carbon
    {
        $at = $due->copy()->addDay();
        $day = $due->copy()->startOfDay()->addDay();
        for ($i = 0; $i < 31 && $day->lte($at); $i++, $day->addDay()) {
            if (Holidays::isHoliday($day)) {
                $at->addDay();
            }
        }

        return $at;
    }

    /** El aviso del cierre: «Mañana» o, si mañana es feriado (n8n-6), el siguiente día que no lo es («El sábado 26/12»). */
    private static function nextAskDay(Carbon $now): string
    {
        $day = $now->copy()->setTimezone(config('app.timezone'))->startOfDay()->addDay();
        if (!Holidays::isHoliday($day)) {
            return 'Mañana';
        }
        for ($i = 0; $i < 31 && Holidays::isHoliday($day); $i++) {
            $day->addDay();
        }

        return 'El ' . ['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'][$day->dayOfWeekIso] . ' ' . $day->format('j/n');
    }

    /** Abre (o suma a) el caso de una pieza que vuelve a la agencia. Lo llama OrderStock con el movimiento ya hecho. */
    public function open(Order $order, int $warehouseId, int $productId, ?int $variantId, int $qty, string $why, string $kind = 'return'): ?CustodyCase
    {
        $agencyId = self::agencyOf($warehouseId);
        if (!$agencyId || $qty <= 0) {
            return null;
        }
        $what = $this->pieceLabel($productId, $variantId);
        // S1: si la pieza estaba «Por confirmar» (volvió de la calle como novedad o reprogramada), ese mismo caso pasa a ser el
        // «Por devolver» de hoy, con el plazo que ya tenía
        if ($kind === 'return' && ($held = $this->holdBecomesReturn($order, $warehouseId, $productId, $variantId, $qty, $why))) {
            return $this->mergeOwed($held, $order);
        }
        $existing = CustodyCase::where('order_id', $order->id)->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->where('kind', $kind)->whereIn('status', self::IN_COLUMN)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->first();
        if ($existing) {
            $existing->quantity += $qty;
            $this->event($existing, 'opened', "{$why}: vuelve {$qty} pieza(s) más de {$what}.");
            $existing->save();

            return $kind === 'return' ? $this->mergeOwed($existing, $order) : $existing;
        }

        $agency = User::find($agencyId);
        // S1: el plazo se cuenta desde la salida, con la regla de la última hora (antes: el cierre del día en que volvió)
        $departure = $this->departure($order);
        $leftAt = $departure['at'] ?? now();
        $due = self::returnDue($agency, self::plazoFrom($leftAt));
        // .224: quién tenía la pieza al abrirse (una copia: si después lo despacha otro, la pieza sigue siendo del primero). Si
        // el caso se abre porque el pedido pasó a otra agencia, el nombre ya se borró del pedido: vale el de antes.
        // Revisión de la S1 (A1): si salió sin marcarlo (la novedad sin salida o la re-entrega desde «Novedad Solucionada»), el
        // nombre del pedido es de una salida vieja: no se le carga a nadie
        $rider = !empty($departure['skipped']) || !empty($departure['resent']) ? null
            : ($order->getAttribute('rider_name') ?? $order->getOriginal('rider_name'));
        $case = new CustodyCase([
            'kind' => $kind,
            'order_id' => $order->id,
            'warehouse_id' => $warehouseId,
            'agency_id' => $agencyId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'quantity' => $qty,
            'status' => 'pending',
            'why' => mb_substr($why, 0, 160),
            'left_at' => $leftAt,
            'due_at' => $due,
            'unit_cost_usd' => $this->unitCost($productId),
        ]);
        if ($rider !== null) {
            $case->rider_name = $rider;
            self::copyRiderId($case, $order); // S6
        }
        $this->event($case, 'opened', "{$why}. {$qty} pieza(s) de {$what} quedan «Por devolver» en " . ($agency?->names ?? 'la agencia')
            . ': hay que traerlas antes del ' . $this->when($due) . '.' . ($rider !== null ? " Lo tiene: {$rider}." : ''));
        $case->save();

        return $kind === 'return' ? $this->mergeOwed($case, $order) : $case;
    }

    /**
     * Revisión de la S1 (M3 de los casos, el caso 11): el pedido volvió a usar una pieza que el motorizado todavía debía
     * («¿ya te la trajo?», owed open), salió otra vez y ahora vuelve como novedad o se rechaza: es la MISMA pieza física. Antes
     * la barra la contaba dos veces («Pedro no ha devuelto 2 piezas (1 por confirmar)») y, si se rechazaba, además le llegaba al
     * dueño como «Falta» con un texto falso («El pedido la soltó sin volver a salir»). Ahora queda una sola tarjeta: la nueva
     * («Por confirmar» o «Por devolver») toma lo que se debía, con el plazo más viejo de los dos, y confirmarla cierra todo. Lo
     * que ya faltaba (owed missing) es otra pieza y no se toca.
     */
    private function mergeOwed(CustodyCase $into, Order $order): CustodyCase
    {
        // Solo la que se sabe de quién es (sin owed_note: la pieza sin motorizado anotado de antes de la .224 puede ser otra) y
        // del mismo motorizado. Revisión del arreglo de la .232 (.237): el mismo motorizado es la misma fila de «Mis motorizados»
        // (RiderOwners), no el mismo nombre. Antes, si la agencia corregía «Pedro» a «Pedro G.» y el pedido salía con él y
        // volvía, la pieza que debía («Pedro») y la nueva («Pedro G.») no se juntaban: la barra la contaba dos veces
        $owed = CustodyCase::where('order_id', $order->id)->where('id', '!=', $into->id)->where('owed_state', 'open')->whereNull('owed_note')
            ->where('warehouse_id', $into->warehouse_id)->where('product_id', $into->product_id)
            ->when($into->variant_id, fn ($q) => $q->where('variant_id', $into->variant_id), fn ($q) => $q->whereNull('variant_id'))
            ->orderBy('id')->get()
            ->filter(fn (CustodyCase $o) => $into->rider_name === null || $o->rider_name === null
                || $this->owners()->same((int) $into->agency_id, [$into->getAttribute('agency_rider_id'), (string) $into->rider_name, $into->left_at ?? $into->created_at],
                    [$o->getAttribute('agency_rider_id'), (string) $o->rider_name, $o->left_at ?? $o->created_at]));
        foreach ($owed as $o) {
            $deadline = $this->owedDeadline($o);
            $card = $into->kind === self::HOLD ? '«Por confirmar»' : '«Por devolver»';
            $this->closeOwed($o, 'merged', null, "El pedido volvió otra vez con esta pieza: sigue en su tarjeta {$card} (una sola pieza).");
            $o->save();
            if ($deadline !== null && ($into->due_at === null || $deadline->lt($into->due_at))) {
                $into->due_at = $deadline;
            }
            if ($into->rider_name === null && $o->rider_name !== null) {
                $into->rider_name = $o->rider_name;
                if ($o->getAttribute('agency_rider_id') !== null) {
                    $into->agency_rider_id = $o->getAttribute('agency_rider_id'); // S6
                }
            }
            $this->event($into, 'merged', "Es la misma pieza que " . ($this->riderLabel($o) ?? 'el motorizado') . ' todavía debía desde el ' . $this->when($o->owed_at)
                . ($deadline ? ': conserva el plazo de entonces (' . $this->when($deadline) . ').' : '.'));
            $into->save();
        }

        return $into;
    }

    /**
     * .204: lo que no cuadró al recibir un traslado o una compra. Lo decide el dueño desde el primer momento (missing). Lo
     * llama Inventory\Receipts, con las piezas ya en revisión si faltaron.
     */
    public function openReceipt(string $kind, int $warehouseId, ?int $agencyId, int $productId, ?int $variantId, int $qty, string $why, ?Carbon $leftAt,
        ?int $transferId = null, ?int $purchaseId = null, ?int $driverId = null): CustodyCase
    {
        $case = new CustodyCase(($driverId ? ['driver_id' => $driverId] : []) + [ // .298: lo llevaba el chofer
            'kind' => $kind,
            'order_id' => null,
            'transfer_id' => $transferId,
            'purchase_id' => $purchaseId,
            'warehouse_id' => $warehouseId,
            'agency_id' => $agencyId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'quantity' => $qty,
            'status' => 'missing',
            'why' => mb_substr($why, 0, 160),
            'left_at' => $leftAt ?? now(),
            'unit_cost_usd' => $this->unitCost($productId),
        ]);
        $this->event($case, 'opened', "{$why}. " . $this->pieceLabel($productId, $variantId) . ': lo decide el dueño.');
        $case->save();

        return $case;
    }

    /** .204: anotar en el historial de una pieza (desde Inventory\Receipts). */
    public function addEvent(CustodyCase $case, string $kind, string $text, ?int $by = null, array $extra = []): void
    {
        $this->event($case, $kind, $text, $by, $extra);
    }

    // ── S1: «Por confirmar» ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * S1: lo que pasa con las piezas «Por confirmar» del pedido cada vez que cambia (lo llama OrderStock::sync). No mueve el
     * stock.
     * - Una novedad, un «Programado…» o «Reprogramado para hoy» de un pedido que salió con el motorizado: abre «Por confirmar»
     *   (una por producto y talla, con la pieza que el pedido aparta), si no tiene una abierta. Solo con «Por devolver» encendido.
     * - «Entregado»: se cierra (la pieza llegó al cliente).
     * - Vuelve a salir sin que nadie la confirmara (sin la pregunta: el dueño, el Gerente, o el mismo día con el mismo
     *   motorizado): queda lo que el motorizado todavía debe, como en la .224 (settleOwed decide: el mismo motorizado en plazo
     *   la quita; otro, falta; vencida, sigue preguntando «¿ya te la trajo?»).
     *
     * Revisión de la S1 (15/12/2026):
     * - B3: primero, la respuesta «¿Está aquí?» de la agencia, ahora que el pedido de verdad salió (OrderController la guarda
     *   hasta que el pedido se guarda: si no sale, no queda anotada).
     * - M2 de los casos: lo que cierra funciona aunque «Por devolver» esté apagado; solo abrir tarjetas nuevas depende del
     *   interruptor (si no, lo abierto se quedaba para siempre).
     * - G2: «Entregado» cierra solo lo que estaba en plazo. Una pieza vencida o que la agencia dio por perdida nunca se da por
     *   entregada sola (inventario-4): queda lo que el motorizado debe (la re-entrega desde «Novedad Solucionada» no pasa por
     *   la calle; la pregunta antes de entregar la hace OrderController con holdQuestion).
     * - Regresiones 2: si sale otra vez el mismo día, en plazo y con el mismo motorizado (Admin o Gerente sin escribir el
     *   nombre), es la misma pieza: se quita sola, como cuando la agencia lo escribe.
     * - A2 (red de seguridad): si el pedido suelta la pieza sin que se abra su «Por devolver» (con el interruptor apagado),
     *   ninguna «Por confirmar» queda abierta: se cierra y le llega al dueño como pieza que falta (la tiene el motorizado).
     */
    public function settleHolds(Order $order, ?string $status): void
    {
        $this->applyQueuedAnswer($order);
        if (in_array($status, self::HOLD_STATUSES, true)) {
            if (self::enabled()) {
                $this->openHolds($order, (string) $status);
            }

            return;
        }
        $open = CustodyCase::where('order_id', $order->id)->where('kind', self::HOLD)->whereIn('status', self::OPEN)->orderBy('id')->get();
        if ($open->isEmpty()) {
            return;
        }
        $street = in_array($status, HoldRelease::STREET, true);
        $out = $street || $status === OrderStatus::ENTREGADO;
        $rider = AgencyRiders::clean($order->getAttribute('rider_name'));
        $held = [];
        if (!$out) {
            foreach (app(OrderStock::class)->held($order) as $h) {
                $key = "{$h['warehouse_id']}|{$h['product_id']}|" . ($h['variant_id'] ?? 0);
                $held[$key] = ($held[$key] ?? 0) + max(0, (int) $h['quantity']);
            }
        }
        foreach ($open as $case) {
            $n = $case->remaining();
            $lost = $case->status === 'missing' && $case->no_reason === 'lost_street';
            $deadline = $this->owedDeadline($case);
            $overdue = in_array($case->status, ['late', 'missing'], true) || ($deadline !== null && $deadline->lt(now()));
            if ($status === OrderStatus::ENTREGADO && !$overdue) {
                $this->closeHold($case, 'delivered', null, 'Se entregó: la pieza llegó al cliente. Ya no hay que confirmarla.');
            } elseif ($out) {
                $this->closeHold($case, 'reclaimed', null, $street ? 'El pedido volvió a salir sin que la agencia confirmara que la pieza llegó.'
                    : 'Se entregó sin que la agencia confirmara que la pieza había vuelto, y ya estaba ' . ($lost ? 'dada por perdida' : 'vencida')
                        . ': no se da por entregada sola.');
                $this->markOwed($case, $n);
                if ($lost && $case->owed_state === 'open') {
                    $this->markOwedMissing($case, 'La agencia había dicho que se perdió en la calle', null, true);
                } elseif ($street && !$overdue && $this->sameOuting($case, $rider, $order->getAttribute('agency_rider_id'))) {
                    $this->closeOwed($case, 'same_rider', null, "Volvió a salir el mismo día con {$rider}: es la misma pieza. Se quita sola.");
                }
            } else {
                $key = "{$case->warehouse_id}|{$case->product_id}|" . ($case->variant_id ? (int) $case->variant_id : 0);
                if (($held[$key] ?? 0) >= $n) {
                    continue; // el pedido la sigue apartando
                }
                $this->closeHold($case, self::RELEASED, null, 'El pedido soltó la pieza (volvió a la venta) sin que la agencia confirmara que el motorizado la trajo.');
                $case->owed_qty = $n;
                $case->owed_at = now();
                $this->markOwedMissing($case, 'El pedido soltó la pieza «Por confirmar» sin que la agencia confirmara que volvió');
            }
            $case->save();
        }
    }

    /**
     * Revisión de la S1: la misma salida del mismo motorizado (salió hoy con él): es la misma pieza. holdQuestion no pregunta y
     * settleHolds la quita sola. Arreglo de la .232 (.237): «el mismo» es la misma fila de «Mis motorizados» (RiderOwners), no el mismo
     * nombre: si la agencia corrigió «Pedro» a «Pedro G.» y agregó a otro «Pedro», salir con el «Pedro» nuevo no es la misma
     * salida, y con «Pedro G.», sí.
     */
    private function sameOuting(CustodyCase $case, ?string $rider, mixed $riderId = null): bool
    {
        $tz = config('app.timezone');

        return $case->left_at !== null && $case->left_at->copy()->setTimezone($tz)->toDateString() === now()->setTimezone($tz)->toDateString()
            && $case->rider_name !== null && $rider !== null
            && $this->owners()->same((int) $case->agency_id, [$case->getAttribute('agency_rider_id'), (string) $case->rider_name, $case->left_at], [$riderId, $rider, now()]);
    }

    /** Arreglo de la .232 (.237): de quién es cada pieza (RiderOwners), leído una vez por agencia. */
    private function owners(): RiderOwners
    {
        return $this->owners ??= new RiderOwners();
    }

    /**
     * Arreglo de la .232 (.237): quién tiene la pieza, con su nombre de HOY («Pedro G.» aunque salió como «Pedro»); la de un nombre
     * suelto (sin fila de «Mis motorizados»), con el nombre con que salió. Null: sin motorizado anotado.
     */
    private function riderLabel(CustodyCase $c): ?string
    {
        return $c->rider_name === null ? null
            : $this->owners()->label((int) $c->agency_id, $c->getAttribute('agency_rider_id'), (string) $c->rider_name, $c->left_at ?? $c->created_at);
    }

    /** Lo mismo para el motorizado que lleva un pedido ahora. */
    private function orderRiderLabel(Order $order): ?string
    {
        $name = $order->getAttribute('rider_name');

        return $name === null || !$order->agency_id ? $name
            : $this->owners()->label((int) $order->agency_id, $order->getAttribute('agency_rider_id'), (string) $name, $order->getAttribute('rider_at'));
    }

    /** S1: abre «Por confirmar» con las piezas que el pedido aparta, si salió con el motorizado y no tiene una abierta. */
    private function openHolds(Order $order, string $status): void
    {
        if (CustodyCase::where('order_id', $order->id)->where('kind', self::HOLD)->whereIn('status', self::OPEN)->exists()) {
            return;
        }
        $departure = $this->departure($order);
        if ($departure === null) {
            return; // nunca salió de la bodega (o la agencia ya confirmó que volvió)
        }
        $skipped = $departure['skipped'];
        $resent = $departure['resent'] ?? false;
        // Si se saltó la calle (o es la re-entrega desde «Novedad Solucionada», que sale sin marcarlo), el nombre del pedido es
        // de una salida vieja: la pieza no se le carga a nadie
        $rider = $skipped || $resent ? null : AgencyRiders::clean($order->getAttribute('rider_name'));
        // Revisión de la S1 (regresiones 5): la novedad sin salida dice «Novedades» aunque la tarjeta se abra después (al
        // reprogramarla); la re-entrega lo dice (A1)
        $why = match (true) {
            $skipped => 'Pasó a «' . OrderStatus::NOVEDADES . '» sin marcar la salida',
            $resent => "La re-entrega volvió como «{$status}»",
            default => "Volvió de la calle como «{$status}»",
        };
        foreach (app(OrderStock::class)->held($order)->filter(fn ($h) => $h['quantity'] > 0) as $h) {
            $agencyId = self::agencyOf((int) $h['warehouse_id']);
            if (!$agencyId) {
                continue;
            }
            $agency = User::find($agencyId);
            $due = self::returnDue($agency, self::plazoFrom($departure['at']));
            $case = new CustodyCase([
                'kind' => self::HOLD,
                'order_id' => $order->id,
                'warehouse_id' => (int) $h['warehouse_id'],
                'agency_id' => $agencyId,
                'product_id' => (int) $h['product_id'],
                'variant_id' => $h['variant_id'],
                'quantity' => (int) $h['quantity'],
                'status' => 'pending',
                'why' => mb_substr($why, 0, 160),
                'left_at' => $departure['at'],
                'due_at' => $due,
                'unit_cost_usd' => $this->unitCost((int) $h['product_id']),
            ]);
            if ($rider !== null) {
                $case->rider_name = $rider;
                self::copyRiderId($case, $order); // S6
            }
            $this->event($case, 'opened', "{$why}. " . (int) $h['quantity'] . ' pieza(s) de ' . $this->pieceLabel((int) $h['product_id'], $h['variant_id'])
                . ' quedan «Por confirmar» en ' . ($agency?->names ?? 'la agencia') . ': el pedido la sigue apartando, y la agencia confirma que llegó antes del '
                . $this->when($due) . '.' . ($rider !== null ? " Lo tiene: {$rider}." : '')
                . ($skipped ? ' Si de verdad no salió, la agencia toca «Nunca salió: está en el estante».' : ''), null, ['skipped' => $skipped, 'resent' => $resent]);
            $case->save();
            // Revisión de la S1 (M3): la pieza que el motorizado ya debía de este pedido es la misma: una sola tarjeta. La
            // novedad sin salida no la toma («Nunca salió» no puede borrar lo que el motorizado debía)
            if (!$skipped) {
                $this->mergeOwed($case, $order);
            }
        }
    }

    /**
     * S1: el pedido se cancela, se rechaza o vuelve a ventas con la pieza «Por confirmar»: ese mismo caso pasa a ser el «Por
     * devolver» de hoy, con el plazo que ya tenía (y su motorizado). La pieza ya entró a revisión (OrderStock::sync). Si vuelven
     * menos piezas de las que esperaba, se parte: lo demás sigue «Por confirmar». Devuelve el caso, o null si no había.
     */
    private function holdBecomesReturn(Order $order, int $warehouseId, int $productId, ?int $variantId, int $qty, string $why): ?CustodyCase
    {
        $hold = CustodyCase::where('order_id', $order->id)->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->where('kind', self::HOLD)->whereIn('status', self::OPEN)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->orderBy('id')->first();
        if (!$hold) {
            return null;
        }
        $text = "{$why}: la pieza que estaba «Por confirmar» queda «Por devolver», con el mismo plazo (" . $this->when($this->owedDeadline($hold)) . ').';
        if ($qty < $hold->remaining()) {
            $hold->quantity -= $qty;
            $this->event($hold, 'split', "{$why}: {$qty} pieza(s) pasan a «Por devolver»; las demás siguen «Por confirmar».");
            $hold->save();
            $case = $hold->replicate();
            $case->quantity = $qty;
            $case->quantity_back = 0;
            $case->events = [];
        } else {
            $case = $hold;
            $case->quantity += $qty - $hold->remaining();
        }
        $case->kind = 'return';
        $case->why = mb_substr($why, 0, 160);
        $this->event($case, 'opened', $text);
        $case->save();

        return $case;
    }

    /**
     * S1 punto 4 (dueño, 15/12/2026: «Volver a salir otro día pide confirmar primero»): el pedido va a salir (de un estado que
     * no es la calle a «Asignado a repartidor» o «En ruta») con piezas «Por confirmar» que nadie tocó. Hay que preguntar por
     * las que salieron otro día, por las que no tienen motorizado anotado y por las que salen con otro motorizado: el mismo
     * día con el mismo motorizado es la misma pieza y sale sin preguntas. Devuelve null si no hay que preguntar, o los casos,
     * el texto («Antes de salir: ¿está aquí la Wake Easy del #55600?») y las piezas (sin montos).
     *
     * Revisión de la S1 (15/12/2026):
     * - G2: también antes de «Entregado» si el pedido no viene de la calle (la re-entrega desde «Novedad Solucionada» sale sin
     *   marcarlo): «Antes de marcarlo entregado: ¿volvió a la bodega la Wake Easy del #55600?» (delivering).
     * - M2 de la trampa: no se pregunta por lo que la agencia dio por perdido en la calle (ya lo decide el dueño): al salir
     *   pasa a «Falta» (settleHolds). Y cada pieza dice lo que la agencia respondió antes (said: «La tiene el cliente»).
     * - m2 de los casos: si no hay otra pieza de esa talla en el estante, no se puede responder «No ha vuelto» (not_back):
     *   el pedido sale cuando el motorizado traiga la suya.
     * - Regresiones 6: primero se mira si el pedido sale (barato) y después el interruptor.
     */
    public function holdQuestion(Order $order, ?string $from, ?string $to, ?string $rider, mixed $riderId = null): ?array
    {
        $delivering = $to === OrderStatus::ENTREGADO;
        if ((!$delivering && !in_array($to, HoldRelease::STREET, true)) || in_array($from, HoldRelease::STREET, true) || !self::enabled()) {
            return null;
        }
        $rider = AgencyRiders::clean($rider);
        $cases = CustodyCase::where('order_id', $order->id)->where('kind', self::HOLD)->whereIn('status', self::OPEN)->where('status', '!=', 'missing')
            ->orderBy('id')->get()->filter(fn (CustodyCase $c) => !$this->sameOuting($c, $rider, $riderId))->values();
        if ($cases->isEmpty()) {
            return null;
        }
        $label = $order->number_label;
        $first = $cases->first();
        $one = $cases->count() === 1 && $first->remaining() === 1;
        $message = match (true) {
            $delivering && $one => "Antes de marcarlo entregado: ¿volvió a la bodega la {$this->pieceLabel($first->product_id, $first->variant_id)} del {$label}?",
            $delivering => "Antes de marcarlo entregado: ¿volvieron a la bodega las piezas del {$label}?",
            $one => "Antes de salir: ¿está aquí la {$this->pieceLabel($first->product_id, $first->variant_id)} del {$label}?",
            default => "Antes de salir: ¿están aquí las piezas del {$label}?",
        };
        $pieces = $cases->map(fn (CustodyCase $c) => [
            'case_id' => (int) $c->id,
            'product' => $this->pieceLabel($c->product_id, null),
            'size' => $c->variant_id ? (string) ProductVariant::whereKey($c->variant_id)->value('title') : null,
            'quantity' => $c->remaining(),
            'rider' => $this->riderLabel($c), // arreglo de la .232 (.237): su nombre de hoy
            'left' => $c->left_at ? $this->near($c->left_at) : null,
            'said' => $c->no_reason ? self::REASONS[$c->no_reason] . ($c->no_note ? ": {$c->no_note}" : '') : null,
            'other_on_shelf' => $this->onShelf($c->warehouse_id, $c->product_id, $c->variant_id) >= $c->remaining(),
        ])->all();

        return [
            'cases' => $cases,
            'message' => $message,
            'delivering' => $delivering,
            'not_back' => !in_array(false, array_column($pieces, 'other_on_shelf'), true),
            'pieces' => $pieces,
        ];
    }

    /** Revisión de la S1 (m2): cuántas piezas de esa talla hay en el estante de esa bodega (lo que se vende: sin lo que está en revisión). */
    private function onShelf(int $warehouseId, int $productId, ?int $variantId): int
    {
        $row = $variantId
            ? DB::table('inventory_variants')->where('warehouse_id', $warehouseId)->where('product_id', $productId)->where('variant_id', $variantId)->first(['quantity', 'defective_stock'])
            : DB::table('inventories')->where('warehouse_id', $warehouseId)->where('product_id', $productId)->first(['quantity', 'defective_stock']);

        return $row ? max(0, (int) $row->quantity - (int) $row->defective_stock) : 0;
    }

    /** Revisión de la S1 (m2): por qué no se puede responder «No ha vuelto» (null si se puede). */
    public function notBackProblem(array $ask): ?string
    {
        foreach ($ask['cases'] as $i => $c) {
            if (empty($ask['pieces'][$i]['other_on_shelf'])) {
                return "No hay otra {$this->pieceLabel($c->product_id, $c->variant_id)} en el estante: el pedido sale cuando el motorizado traiga la suya. Cuando llegue, responde «Sí, está aquí».";
            }
        }

        return null;
    }

    /**
     * Revisión de la S1 (B3): la respuesta de la agencia se guarda aquí hasta que el pedido de verdad sale (settleHolds la
     * aplica cuando se mueve el pedido, o OrderController justo después de guardarlo). Si el pedido no se guarda, se descarta:
     * un «No ha vuelto» no deja una «Falta» de un pedido que nunca salió.
     */
    public static function queueAnswer(Order $order, Collection $cases, string $answer, ?int $by, ?string $rider): void
    {
        self::$answers[(int) $order->id] = ['ids' => $cases->pluck('id')->map(fn ($id) => (int) $id)->all(), 'answer' => $answer, 'by' => $by, 'rider' => $rider];
    }

    public static function dropAnswer(Order $order): void
    {
        unset(self::$answers[(int) $order->id]);
    }

    /** Revisión de la S1 (B3): aplica la respuesta guardada de este pedido, si queda alguna. */
    public function applyQueuedAnswer(Order $order): void
    {
        $a = self::$answers[(int) $order->id] ?? null;
        if ($a === null) {
            return;
        }
        unset(self::$answers[(int) $order->id]);
        $this->answerHold(CustodyCase::whereIn('id', $a['ids'])->orderBy('id')->get(), $a['answer'], $a['by'], $a['rider']);
    }

    /**
     * S1: la respuesta de la agencia antes de volver a salir. «Sí, está aquí» (here): la pieza queda confirmada en la bodega y
     * el pedido sale con ella. «No ha vuelto» (not_back): la tiene el motorizado de antes y el pedido sale con otra del estante:
     * falta una pieza y la decide el dueño (como «Falta» de la .224). El stock no cambia en ninguna de las dos.
     */
    public function answerHold(Collection $cases, string $answer, ?int $by, ?string $rider): void
    {
        $rider = AgencyRiders::clean($rider);
        foreach ($cases as $case) {
            if ($case->kind !== self::HOLD || !in_array($case->status, self::OPEN, true)) {
                continue;
            }
            if ($answer === 'delivered') { // la pregunta del inventario completo (DeliveredQuestions): aunque esté vencida, sí se entregó
                $this->closeHold($case, 'delivered', $by, 'Se contestó «Sí, se entregó»: la pieza la tiene el cliente.');
            } elseif ($answer === 'here') {
                $this->closeHold($case, 'returned', $by, 'Antes de volver a salir, la agencia respondió «Sí, está aquí»: la pieza volvió a la bodega.');
            } else {
                $n = $case->remaining();
                $this->closeHold($case, 'reclaimed', $by, 'Antes de volver a salir, la agencia respondió «No ha vuelto».');
                $who = $this->riderLabel($case) ?? 'el motorizado';
                $case->owed_qty = $n;
                $case->owed_at = now();
                $case->owed_state = 'missing';
                $case->owed_note = self::NOT_BACK_NOTE;
                $case->owed_rider = $rider !== null ? mb_substr($rider, 0, 80) : null;
                $case->owed_missing_at = now();
                $case->owed_closed_at = null;
                $case->owed_closed_by = null;
                $case->owed_closed_how = null;
                $this->event($case, 'owed_missing', self::NOT_BACK_NOTE . ($rider !== null ? " (sale con {$rider})" : '')
                    . ": {$who} todavía tiene la suya y el pedido sale con otra del estante. Falta una pieza: la decide el dueño.", $by,
                    ['qty' => $n]);
                // P1S2 (P1): la que falta se aparta del estante (el pedido ya tenía su pieza: no hay nada más que mover)
                $case->owed_held = 0;
                $case->owed_wait_until = null;
                $this->holdShort($case);
            }
            $case->save();
        }
    }

    /**
     * S1 punto 2: «Nunca salió: está en el estante». Solo para la novedad marcada sin salida («Asignar a agencia» →
     * «Novedades»), que el sistema cuenta como salida. Queda quién y cuándo; se deshace dentro del minuto. No mueve el stock.
     * Revisión de la S1 (M3 de la trampa): solo mientras está «Por confirmar» y antes de su plazo. Pasado el plazo, o si la
     * agencia ya respondió otra cosa en la ventana de la mañana, queda «Llegó» (que cuenta como tarde).
     *
     * @return array{ok: bool, message: string}
     */
    public function neverLeft(CustodyCase $case, int $by, ?string $note = null): array
    {
        if ($case->kind !== self::HOLD || !in_array($case->status, self::OPEN, true)) {
            return ['ok' => false, 'message' => 'Esa pieza ya estaba resuelta.'];
        }
        if (!self::skipped($case)) {
            return ['ok' => false, 'message' => 'Ese pedido salió con el motorizado: confirma la pieza con «Llegó» cuando vuelva.'];
        }
        if (!self::neverLeftOpen($case)) {
            return ['ok' => false, 'message' => 'Pasó el plazo: si la pieza está en la bodega, toca «Llegó».'];
        }
        $prev = $case->status;
        $this->closeHold($case, 'never_left', $by, ($note !== null ? 'El dueño anotó por la agencia' : 'La agencia confirmó') . ' que el pedido nunca salió: la pieza está en el estante'
            . ($note !== null ? ". Motivo: {$note}" : '') . '.', ['prev_status' => $prev, 'qty' => $case->quantity, 'undo' => 'never_left']);
        $case->save();

        return ['ok' => true, 'message' => 'Listo: nunca salió.'];
    }

    /** Revisión de la S1 (M3 de la trampa): «Nunca salió» se puede tocar (la novedad sin salida, sin responder y en plazo). */
    public static function neverLeftOpen(CustodyCase $case): bool
    {
        return $case->kind === self::HOLD && $case->status === 'pending' && self::skipped($case) && ($case->due_at === null || $case->due_at->gte(now()));
    }

    /** S1: la novedad se marcó sin salir a la calle (se puede responder «Nunca salió»). */
    public static function skipped(CustodyCase $case): bool
    {
        return (bool) (collect($case->events ?? [])->firstWhere('kind', 'opened')['skipped'] ?? false);
    }

    /** S1: cierra una pieza «Por confirmar» (returned, never_left, reclaimed o delivered): queda quién y cuándo. */
    private function closeHold(CustodyCase $case, string $status, ?int $by, string $text, array $extra = []): void
    {
        $case->status = $status;
        $case->quantity_back = (int) $case->quantity;
        $case->confirmed_at = now();
        $case->confirmed_by = $by;
        $this->event($case, $status === 'never_left' ? 'never_left' : 'hold_' . $status, $text, $by, $extra);
    }

    /**
     * S1 (y la regla 80): cuántas devoluciones de la agencia volvieron a tiempo: las que la agencia (o el dueño) confirmó en la
     * bodega antes de su plazo. «Volvió a salir sin confirmar» (reclaimed) ya no cuenta como a tiempo (inventario-4), y lo que
     * se entregó no es una devolución (no se mide).
     * Revisión de la S1 (M4 de los casos y de la trampa, regresiones 3): tampoco se mide lo que salió otra vez con el mismo
     * motorizado en la misma salida (era la misma pieza: reenviar rápido no es llegar tarde) ni «Nunca salió» (no es una
     * devolución, y nadie lo comprueba: abusar de él no puede subir el número). «Nunca salió» se cuenta aparte (never_left).
     *
     * @return array{on_time: int, total: int, never_left: int}
     */
    public static function onTime(Collection $closed): array
    {
        $measured = $closed->filter(fn ($c) => !in_array($c->status, ['delivered', 'never_left'], true) && $c->owed_closed_how !== 'same_rider');

        return [
            'on_time' => $measured->filter(fn ($c) => ($c->status === 'returned'
                && (!$c->due_at || ($c->confirmed_at && $c->confirmed_at->lte($c->due_at))))
                // P1S2 (S2): la que llegó dañada a tiempo también llegó a tiempo (aunque después la decida el dueño)
                || ($c->damaged_at !== null && (!$c->due_at || $c->damaged_at->lte($c->due_at))))->count(),
            'total' => $measured->count(),
            'never_left' => $closed->where('status', 'never_left')->count(),
        ];
    }

    /** Las piezas «Por devolver» de ese pedido en ese almacén que puede volver a usar. */
    private function reclaimCases(Order $order, int $warehouseId, int $productId)
    {
        return CustodyCase::where('order_id', $order->id)->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->where('kind', 'return')->whereIn('status', self::OPEN)
            // Revisión de la P1S2 (trampa 1, GRAVE): la que llegó dañada y espera al dueño está en revisión, pero no se usa: el
            // pedido toma otra del estante, como siempre. Si no, la dañada salía a la venta y el dueño ya no la podía decidir
            ->when(self::p1s2Ready(), fn ($q) => $q->whereNull('damaged_at'));
    }

    /** Cuántas de ellas (de una talla, o de todas): OrderAvailability::missingAt. */
    public function reclaimable(Order $order, int $warehouseId, int $productId, ?int $variantId = null): int
    {
        return (int) $this->reclaimCases($order, $warehouseId, $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))->get()->sum(fn (CustodyCase $c) => max(0, $c->remaining()));
    }

    /**
     * El pedido vuelve a salir: usa su misma pieza por devolver (vuelve a la venta y enseguida sale). Devuelve cuántas.
     *
     * Revisión de la .224 (dueño, 14/12/2026: «no le deja de aparecer el aviso a la agencia hasta que el motorizado regrese el
     * producto»; «que nunca pase por alto eso»): el stock se mueve igual que antes, pero la agencia nunca confirmó que esa
     * pieza volvió. Queda la marca de lo que el motorizado todavía debe (owed_*, markOwed): la barra le sigue preguntando a la
     * agencia «¿ya te la trajo?» hasta que la confirme o el pedido vuelva a salir con ese mismo motorizado (settleOwed).
     */
    public function reclaim(Order $order, int $warehouseId, int $productId, ?int $variantId, int $qty): int
    {
        $cases = $this->reclaimCases($order, $warehouseId, $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->orderBy('id')->get();
        $done = 0;
        foreach ($cases as $case) {
            $n = min($case->remaining(), $qty - $done);
            if ($n <= 0) {
                break;
            }
            $result = $this->review->resolve($warehouseId, $productId, $variantId ? ProductVariant::find($variantId) : null, $n, 'restock',
                "Vuelve a salir con el pedido {$order->number_label}: usa su misma pieza.");
            if (!$result['ok']) {
                Log::warning("custody: no se pudo usar la pieza por devolver del pedido {$order->id}: {$result['message']}");
                break;
            }
            $case->quantity_back += $n;
            $this->event($case, 'reclaimed', "El pedido volvió a salir con su misma pieza ({$n}).", null, ['qty' => $n]);
            $this->markOwed($case, $n); // revisión de la .224 (antes de cerrar el caso: mira si la agencia la dio por perdida)
            if ($case->remaining() === 0) {
                $case->status = 'reclaimed';
                $case->confirmed_at = now();
            }
            $case->save();
            $done += $n;
        }

        return $done;
    }

    // ── Revisión de la .224: lo que el motorizado todavía debe de un pedido que volvió a salir con su pieza ──────────────
    //
    // Dueño (14/12/2026): «no le deja de aparecer el aviso a la agencia hasta que el motorizado regrese el producto»; «que
    // nunca pase por alto eso». Ejemplo: Pedro sale con el pedido #1240, el cliente no atiende y el pedido vuelve: la pieza
    // queda «Por devolver». Si al día siguiente la vendedora lo vuelve a mandar («Asignar a agencia»), el sistema usa esa
    // misma pieza (reclaim): en el stock, el pedido la tiene apartada otra vez. Pero la tiene Pedro, y nadie confirmó que la
    // trajo. Antes el caso se cerraba y la barra se apagaba; ahora queda la marca (owed_*), sin mover el stock:
    // - open: la barra de la agencia sigue: «La pieza de #1240 la tiene Pedro: ¿ya te la trajo?», con «Sí, ya la trajo»;
    // - si el pedido vuelve a salir (o se entrega) con Pedro, anotado en esa salida, y lleva esa misma pieza, es la misma
    //   pieza: se quita sola (vale el último motorizado anotado en esa salida: settleOwed);
    // - si sale con otro motorizado (María llevó otra del estante), o sin el motorizado anotado, o el pedido la suelta sin
    //   volver a salir (o ya no la lleva: cambió la talla, el producto, la cantidad o la agencia), el sistema la cuenta en el
    //   estante pero la tiene Pedro: falta una pieza (missing). La barra sigue a nombre de Pedro y el dueño la ve en «Piezas
    //   en la calle» › «Te toca decidir» y en «Tu día». Lo que falta nunca se quita solo (salvo que la agencia corrija el
    //   nombre en esa misma salida): solo con «Sí, ya la trajo», que deja anotado quién;
    // - la pieza sin motorizado anotado (de antes de la .224) no se da por faltante al salir: sigue preguntando.
    // El stock no se toca en nada de esto, salvo la «Falta»: desde la P1S2 (pregunta 35, P1 del estudio) la pieza que falta se
    // aparta del estante (holdShort) y la decide el dueño con «Apareció», «Pérdida», «Descontar a la agencia» o «Esperar».

    /** Revisión de la .224: el pedido volvió a usar $n piezas de este caso sin que la agencia las confirmara. */
    private function markOwed(CustodyCase $case, int $n): void
    {
        $open = in_array($case->owed_state, self::OWED_OPEN, true);
        if ($case->owed_state === 'missing' && self::p1s2Ready()) {
            // P1S2: ya faltaba y ahora debe más: lo que se aparta se mira otra vez cuando el pedido termine de moverse (holdShorts)
            $case->owed_held_at = null;
        }
        $case->owed_qty = ($open ? (int) $case->owed_qty : 0) + $n;
        if (!$open) {
            $case->owed_state = 'open';
            $case->owed_at = now();
            $case->owed_note = null;
            $case->owed_rider = null;
            $case->owed_missing_at = null;
            $case->owed_closed_at = null;
            $case->owed_closed_by = null;
            $case->owed_closed_how = null;
        }
        $who = $this->riderLabel($case) ?? 'el motorizado';
        $this->event($case, 'owed', "La agencia no había confirmado que {$who} trajo la pieza: sigue en su barra («¿ya te la trajo?») hasta que la "
            . 'confirme o el pedido vuelva a salir con ' . rtrim($who, '.') . '. El stock no cambia.', null, ['qty' => $n]); // «Pedro G.», sin «G..»
        // La que la agencia dio por perdida en la calle (hallazgo inventario-4): el pedido usa una pieza que no está.
        // P1S2: aquí el pedido todavía no tomó su pieza (reclaim va antes de la salida): se aparta al terminar (holdShorts)
        if ($case->status === 'missing' && $case->no_reason === 'lost_street' && $case->owed_state === 'open') {
            $this->markOwedMissing($case, 'La agencia había dicho que se perdió en la calle', null, true, false);
        }
    }

    /**
     * Revisión de la .224: qué pasa con lo que el motorizado todavía debe de este pedido cada vez que cambia (lo llama
     * OrderStock::sync al moverse el stock o al salir a la calle o entregarse, y OrderStock::release). No mueve el stock.
     *
     * Segunda revisión (los huecos; dueño: «que nunca pase por alto eso»):
     * - Se quita sola solo si el pedido sale con el mismo motorizado Y lleva esa misma pieza (la misma bodega, producto y
     *   talla, y cuantas debía). Si le cambiaron la talla, el producto, la cantidad o la agencia, la de Pedro falta.
     * - Lo que ya faltaba antes de esta salida (el pedido la soltó, la agencia dijo que se perdió en la calle, o salió con otro
     *   en una salida anterior) nunca se quita solo: solo con «Sí, ya la trajo», que deja anotado quién.
     * - Cuenta el último motorizado anotado en esta misma salida (desde que el pedido dejó un estado que no es la calle ni
     *   «Entregado»): si la agencia lo asigna a Pedro y lo saca «En ruta» con María, falta; si corrige María por Pedro, es la
     *   misma pieza. Y el nombre anotado al empezar la salida vale aunque el pedido use la pieza después (Admin sin nombre).
     * - La pieza sin motorizado anotado (de antes de la .224) no se da por faltante al salir: no se sabe quién la tenía. La
     *   barra sigue preguntando «¿ya te la trajo?» (owed_note dice con quién salió) y no se cuenta dos veces si vuelve.
     */
    public function settleOwed(Order $order, ?string $status): void
    {
        $out = in_array($status, [...HoldRelease::STREET, OrderStatus::ENTREGADO], true);
        $cases = CustodyCase::where('order_id', $order->id)
            ->where(fn ($q) => $q->whereIn('owed_state', self::OWED_OPEN)
                ->when($out, fn ($w) => $w->orWhere(fn ($c) => $c->where('owed_state', 'closed')->where('owed_closed_how', 'same_rider'))))
            ->orderBy('id')->get();
        if ($cases->isEmpty()) {
            return;
        }
        $stint = $out ? $this->stintStart($order) : null;
        $covered = $this->owedCovered($order, $cases, $stint);
        if (!$out) {
            $this->settleBack($cases, $covered);

            return;
        }

        $delivered = $status === OrderStatus::ENTREGADO;
        $rider = AgencyRiders::clean($order->getAttribute('rider_name'));
        $riderAt = $order->getAttribute('rider_at') ? Carbon::parse($order->getAttribute('rider_at')) : null;
        $went = ($delivered ? 'Se entregó con ' : 'Volvió a salir con ') . $rider;
        $inStint = fn (?Carbon $at) => $at !== null && $stint !== null && $at->gte($stint);

        foreach ($cases as $case) {
            // El motorizado se anota en cada salida (Agencies\AgencyRiders). Vale el anotado en esta salida o después de que
            // el pedido volviera a usar la pieza; uno de antes es de una salida vieja y no dice quién lo lleva ahora
            $since = $case->owed_at?->copy()->subMinute();
            if ($stint !== null && ($since === null || $stint->lt($since))) {
                $since = $stint;
            }
            $fresh = $rider !== null && $riderAt !== null && $since !== null && $riderAt->gte($since);
            // Arreglo de la .232 (.237): el mismo motorizado es la misma fila de «Mis motorizados» (RiderOwners), no el mismo nombre
            $sameRider = $fresh && $case->rider_name !== null && $case->no_reason !== 'lost_street'
                && $this->owners()->same((int) $case->agency_id, [$case->getAttribute('agency_rider_id'), (string) $case->rider_name, $case->left_at ?? $case->created_at],
                    [$order->getAttribute('agency_rider_id'), $rider, $riderAt]);
            // S1 (inventario-4, adelantado con el «sí» del dueño del 15/12/2026): una pieza vencida nunca se da por recuperada
            // sola. Si el pedido la volvió a usar después de su plazo, salir con el mismo motorizado no la quita: sigue
            // preguntando «¿ya te la trajo?» hasta que la agencia (o el dueño) la confirme
            $same = $sameRider && !$this->owedWasLate($case);
            $holds = ($covered[$case->id] ?? 0) >= (int) $case->owed_qty;

            if ($case->owed_state === 'open') {
                if ($case->owed_note !== null) {
                    continue; // ya salió sin saberse quién tenía la pieza: la barra sigue preguntando
                }
                if (!$holds) {
                    $this->markOwedMissing($case, 'El pedido ya no lleva esa pieza (le cambiaron la talla, el producto, la cantidad o la agencia)');
                } elseif ($same) {
                    $this->closeOwed($case, 'same_rider', null, "{$went}: es la misma pieza que debía. Se quita sola.");
                } elseif ($sameRider) {
                    // S1: vencida, con el mismo motorizado: la barra sigue preguntando (una vez en su historial)
                    if ((collect($case->events ?? [])->last()['kind'] ?? null) === 'owed_late_same') {
                        continue;
                    }
                    $this->event($case, 'owed_late_same', "{$went}, pero la pieza ya estaba vencida: no se da por devuelta sola. La barra sigue preguntando «¿ya te la trajo?».");
                } elseif ($case->rider_name === null) {
                    $case->owed_note = mb_substr(($fresh ? "Salió con {$rider}" : ($delivered ? 'Se entregó sin el motorizado anotado' : 'Volvió a salir sin el motorizado anotado'))
                        . ' y no se sabe quién tenía la pieza', 0, 160);
                    $case->owed_rider = $fresh ? mb_substr((string) $rider, 0, 80) : null;
                    $this->event($case, 'owed_unknown', "{$case->owed_note}: la barra le sigue preguntando a la agencia «¿ya te la trajo?». No se da por faltante.");
                } else {
                    $this->markOwedMissing($case, match (true) {
                        $fresh => $went,
                        $delivered => 'Se entregó sin el motorizado anotado en esta salida',
                        default => 'Volvió a salir sin el motorizado anotado',
                    }, $fresh ? $rider : null);
                }
            } elseif ($case->owed_state === 'closed' && $inStint($case->owed_closed_at) && $fresh && !$same) {
                // Se quitó al asignarlo a Pedro, pero en esta misma salida lo sacan con otro: ya no es la misma pieza
                $this->event($case, 'owed_rider_changed', "En la misma salida se cambió el motorizado de {$this->riderLabel($case)} a {$rider}: ya no es la misma pieza.");
                $this->markOwedMissing($case, $went, $rider);
            } elseif ($case->owed_note === self::NOT_BACK_NOTE) {
                continue; // revisión de la S1 (G1): la agencia respondió «No ha vuelto»: le llega al dueño, nunca se quita sola
            } elseif ($case->owed_state === 'missing' && $case->owed_rider !== null && $inStint($case->owed_missing_at) && $same && $holds) {
                // La agencia corrigió el nombre en esta misma salida (María por Pedro) y el pedido lleva esa misma pieza
                $problem = $this->closeOwed($case, 'same_rider', null, "Se corrigió el motorizado en la misma salida: salió con {$rider}. Es la misma pieza que debía. Se quita sola.");
                if ($problem !== null) {
                    // Revisión de la P1S2 (fidelidad 6, trampa 10, regresiones 5): lo apartado no pudo volver a la venta: la «Falta»
                    // sigue y la decide el dueño (antes se cerraba igual, con la pieza trabada en revisión)
                    $this->event($case, 'owed_release_failed', "Se corrigió el motorizado en la misma salida (salió con {$rider}), pero lo apartado no pudo volver a la venta ({$problem}). Sigue en «Falta»: lo decide el dueño.");
                }
            } elseif ($case->owed_state === 'missing' && $case->owed_rider !== null && $inStint($case->owed_missing_at) && $fresh && !$same
                && AgencyRiders::key($rider) !== AgencyRiders::key((string) $case->owed_rider)) {
                $case->owed_rider = mb_substr((string) $rider, 0, 80); // de María a Luis en la misma salida: sigue faltando, con quién salió
                $case->owed_note = mb_substr($went, 0, 160);
                $this->event($case, 'owed_rider_changed', "En la misma salida se cambió el motorizado a {$rider}: la pieza de {$this->riderLabel($case)} sigue faltando.");
            } else {
                continue;
            }
            $case->save();
        }
    }

    /**
     * Revisión de la .224: el pedido no salió y ya no tiene apartada (o no toda) la pieza que el motorizado debía (se canceló
     * otra vez, cambió de agencia, de talla, de producto o de cantidad): el sistema la devolvió al estante, pero la tiene el
     * motorizado. Lo que ya volvió a salir sin saberse quién la tenía (owed_note) sigue preguntando: la pieza del pedido abrió
     * su propio «Por devolver».
     *
     * @param  array<int, int>  $covered
     */
    private function settleBack(Collection $cases, array $covered): void
    {
        foreach ($cases as $case) {
            $need = (int) $case->owed_qty;
            $have = $covered[$case->id] ?? 0;
            if ($case->owed_state !== 'open' || $case->owed_note !== null || $have >= $need) {
                continue;
            }
            $this->markOwedMissing($case, $have > 0 ? 'El pedido soltó ' . ($need - $have) . " de las {$need} piezas sin volver a salir" : 'El pedido la soltó sin volver a salir');
            $case->save();
        }
    }

    /**
     * Revisión de la .224: cuántas de las piezas que se deben tiene apartadas el pedido ahora (misma bodega, producto y talla),
     * repartidas en orden entre los casos que dependen de que el pedido lleve esa pieza: los abiertos que no han salido y los
     * que faltan desde esta misma salida (por si la agencia corrige el nombre).
     *
     * @return array<int, int> id del caso => piezas
     */
    private function owedCovered(Order $order, Collection $cases, ?Carbon $stint): array
    {
        $left = [];
        foreach (app(OrderStock::class)->held($order) as $h) {
            $key = "{$h['warehouse_id']}|{$h['product_id']}|" . ($h['variant_id'] ?? 0);
            $left[$key] = ($left[$key] ?? 0) + max(0, (int) $h['quantity']);
        }
        $out = [];
        foreach ($cases as $case) {
            $needs = ($case->owed_state === 'open' && $case->owed_note === null)
                || ($case->owed_state === 'missing' && $case->owed_rider !== null && $case->owed_note !== self::NOT_BACK_NOTE // revisión de la S1 (G1)
                    && $stint !== null && $case->owed_missing_at?->gte($stint));
            if (!$needs) {
                continue;
            }
            $key = "{$case->warehouse_id}|{$case->product_id}|" . ($case->variant_id ? (int) $case->variant_id : 0);
            $out[$case->id] = min($left[$key] ?? 0, (int) $case->owed_qty);
            $left[$key] = ($left[$key] ?? 0) - $out[$case->id];
        }

        return $out;
    }

    /**
     * Revisión de la .224: cuándo empezó esta salida a la calle: la última vez que el pedido pasó a un estado que no es
     * «Asignado a repartidor», «En ruta» ni «Entregado» (null si nunca). Lo anotado desde ahí es de esta salida.
     */
    private function stintStart(Order $order): ?Carbon
    {
        $out = DB::table('statuses')->whereIn('description', [...HoldRelease::STREET, OrderStatus::ENTREGADO])->pluck('id')->all();
        $at = DB::table('order_tracking_comprehensive_logs')->where('order_id', $order->id)->whereNotIn('to_status_id', $out)->max('created_at');

        return $at ? Carbon::parse($at) : null;
    }

    /**
     * Revisión de la .224: «Sí, ya la trajo» (la agencia, desde su barra) o el dueño por ella. Queda quién y cuándo. El stock
     * no cambia: el pedido ya había vuelto a usar la pieza (o el sistema ya la contaba en el estante). P1S2: si estaba en
     * «Falta», lo apartado vuelve a la venta (y, si fue la agencia, al dueño le llega la campanita).
     *
     * @return array{ok: bool, message: string}
     */
    public function owedBrought(CustodyCase $case, int $by, ?string $note = null, bool $byOwner = false): array
    {
        $this->lock($case); // revisión de la P1S2 (trampa 9)
        if (!in_array($case->owed_state, self::OWED_OPEN, true)) {
            return ['ok' => false, 'message' => 'Esa pieza ya estaba confirmada.'];
        }
        $who = $this->riderLabel($case) ?? 'el motorizado';
        $missing = $case->owed_state === 'missing';
        // Segunda revisión de la .224: si estaba en «Falta», la línea de tiempo dice que salió de «Te toca decidir» y por qué faltaba
        $wasMissing = $missing && $case->owed_note ? " (estaba en «Falta»: {$case->owed_note})" : '';
        // Revisión de la P1S2 (fidelidad 3, regresiones 6): si había piezas apartadas por la «Falta», vuelven a la venta
        $held = (int) $case->owed_held > 0;
        $problem = $this->closeOwed($case, $byOwner ? 'owner' : 'brought', $by, ($byOwner ? 'El dueño confirmó' : 'La agencia confirmó') . " que {$who} ya trajo la pieza"
            . $wasMissing . ($note ? ". Motivo: {$note}" : '') . ($held ? '. Lo apartado vuelve a la venta.' : '. El stock no cambia.'));
        if ($problem !== null) {
            // Revisión de la P1S2 (fidelidad 6, trampa 10): no se cierra si lo apartado no pudo volver a la venta
            return ['ok' => false, 'message' => "No se pudo devolver la pieza a la venta ({$problem}). " . ($byOwner ? 'Revísalo en Inventario.' : 'Avísale al dueño.')];
        }
        $case->save();
        // Revisión de la P1S2 (trampa 4, lo mínimo mientras el dueño decide la pregunta): la «Falta» la decide el dueño; si la
        // agencia la cierra con «Sí, ya la trajo», al dueño le llega la campanita en el momento (si no le cuadra, pide un conteo)
        if ($missing && !$byOwner) {
            $this->notifyOwner('La agencia dice que ya trajo una pieza que faltaba', $this->ownerLine($case) . ': '
                . (User::whereKey($case->agency_id)->value('names') ?? 'la agencia') . ' tocó «Sí, ya la trajo» y la pieza vuelve a la venta. '
                . 'Si no te cuadra, pide un conteo sorpresa en «Conteos de las agencias».');
        }

        return ['ok' => true, 'message' => 'Listo: ya no sale en la barra.'];
    }

    /** Revisión de la .224: el plazo de la pieza que el motorizado todavía debe (el del caso, o el plazo extra si lo tuvo). */
    public function owedDeadline(CustodyCase $case): ?Carbon
    {
        $dates = array_filter([$case->due_at, $case->extended_until]);

        return $dates ? max($dates) : null;
    }

    /** S1 (inventario-4): el pedido volvió a usar la pieza cuando ya había vencido su plazo. */
    private function owedWasLate(CustodyCase $case): bool
    {
        $deadline = $this->owedDeadline($case);

        return $deadline !== null && $case->owed_at !== null && $case->owed_at->gt($deadline);
    }

    /**
     * Cierra lo que el motorizado debía. Revisión de la P1S2 (fidelidad 6, trampa 10, regresiones 5): si lo apartado por la
     * «Falta» no pudo volver a la venta, devuelve el problema y no cierra nada (antes cerraba igual: la pieza quedaba trabada
     * en revisión y la pantalla decía «listo»). null si salió bien.
     */
    private function closeOwed(CustodyCase $case, string $how, ?int $by, string $text): ?string
    {
        $prev = $case->owed_state;
        // P1S2: lo que se apartó por la «Falta» vuelve a la venta si la pieza volvió (o no faltaba: se corrigió el nombre). Va
        // antes del evento de cierre: «Deshacer» mira el último evento («Sí, ya la trajo»)
        if ($prev === 'missing' && in_array($how, ['brought', 'owner', 'same_rider', 'found'], true)) {
            $problem = $this->releaseShort($case, 'restock', "Volvió la pieza que faltaba ({$this->sourceLabel($case)}).");
            if ($problem !== null) {
                return $problem;
            }
        }
        $case->owed_state = 'closed';
        $case->owed_closed_at = now();
        $case->owed_closed_by = $by;
        $case->owed_closed_how = $how;
        if (self::p1s2Ready()) {
            $case->owed_wait_until = null;
        }
        $this->event($case, match (true) {
            $how === 'same_rider' => 'owed_same_rider',
            $how === 'merged' => 'owed_merged',
            in_array($how, self::OWED_DECIDED, true) => 'owed_decided', // P1S2: lo decidió el dueño (no se deshace como «Sí, ya la trajo»)
            default => 'owed_brought',
        }, $text, $by, ['prev_state' => $prev, 'qty' => (int) $case->owed_qty]);

        return null;
    }

    /**
     * P1S2, P1 (pregunta 35; dueño, 15/12/2026, con la recomendada): la pieza en «Falta» se aparta. Tantas piezas como falten
     * (owed_qty) pasan del estante a revisión en esa bodega (no se venden ni salen), para que el sistema no cuente una pieza que
     * no está. Solo lo que hay en el estante: si no queda ninguna, no se aparta nada (lo dice el historial) y el dueño decide
     * igual. Queda cuándo se intentó (owed_held_at).
     *
     * Revisión de la P1S2:
     * - regresiones 4: lo que no se pudo apartar (el estante estaba vacío) se vuelve a intentar cada 15 minutos (tickShorts) y
     *   antes de «Pérdida» o «Descontar»: cuando entra stock, se aparta. Si no, el sistema seguía contando una pieza que no está
     *   y el conteo la daba otra vez por faltante. El historial solo lo dice cuando se aparta algo.
     * - trampa 8: si un conteo de ese producto y talla se firmó después de que empezó a faltar, ese conteo ya la contó (si
     *   faltaba, salió ahí como faltante): no se aparta ni se vuelve a intentar, para no restarla dos veces. Lo dice el historial.
     * - trampa 9, regresiones 9: el estante se mira con su fila bloqueada (dos «Falta» a la vez no apartan más de lo que hay).
     * La agencia no lo ve: para ella sigue siendo «Falta» en su barra, con «Sí, ya la trajo».
     */
    private function holdShort(CustodyCase $case): void
    {
        if ($case->owed_state !== 'missing' || !self::p1s2Ready()) {
            return;
        }
        $first = $case->owed_held_at === null;
        if ($first) {
            $case->owed_held_at = now(); // el primer intento (los de cada 15 minutos no tocan la pieza si no apartan nada)
        }
        $need = (int) $case->owed_qty - (int) $case->owed_held;
        if ($need <= 0) {
            return;
        }
        $variantId = $case->variant_id ? (int) $case->variant_id : null;
        $what = $this->pieceLabel((int) $case->product_id, $variantId);
        if ($count = $this->countedSince($case)) {
            if (!collect($case->events ?? [])->contains('kind', 'owed_short_counted')) {
                $this->event($case, 'owed_short_counted', "No se aparta: el conteo #{$count->id} ({$this->when(Carbon::parse($count->submitted_at))}) ya contó el estante "
                    . 'después de que empezó a faltar (si faltaba, salió ahí como faltante). Lo decide el dueño.');
            }

            return;
        }
        $who = $this->riderLabel($case) ?? 'el motorizado';
        $n = $this->takeFromShelf($case, $need, "Falta ({$this->sourceLabel($case)}): {$who} todavía tiene la suya. Se aparta del estante hasta que decida el dueño.");
        $case->owed_held = (int) $case->owed_held + $n;
        if ($n === 0 && !$first) {
            return; // sigue sin haber: no llena el historial cada 15 minutos
        }
        $this->event($case, 'owed_short', match (true) {
            !$first => "Entró stock: se apartó {$n} pieza(s) de {$what} que faltaba(n) (en revisión, no se vende).",
            $n === $need => "{$n} pieza(s) de {$what} se aparta del estante (en revisión, no se vende) mientras decide el dueño: el sistema ya no cuenta una pieza que no está.",
            $n > 0 => "Se apartó {$n} pieza(s) de {$what} (en revisión, no se vende): no había más en el estante. El resto se aparta cuando entre.",
            default => "No se apartó nada: en el estante no había ninguna {$what}. Se aparta cuando entre. Lo decide el dueño.",
        }, null, ['qty' => $n]);
    }

    /**
     * Revisión de la P1S2 (trampa 9, regresiones 9): pasa hasta $max piezas del estante a revisión, con las filas del inventario
     * bloqueadas mientras mira cuántas hay. Devuelve cuántas pasó.
     */
    private function takeFromShelf(CustodyCase $case, int $max, string $why): int
    {
        $w = (int) $case->warehouse_id;
        $p = (int) $case->product_id;
        $v = $case->variant_id ? (int) $case->variant_id : null;

        return DB::transaction(function () use ($w, $p, $v, $max, $why) {
            DB::table('inventories')->where('warehouse_id', $w)->where('product_id', $p)->lockForUpdate()->first(['id']);
            if ($v) {
                DB::table('inventory_variants')->where('warehouse_id', $w)->where('product_id', $p)->where('variant_id', $v)->lockForUpdate()->first(['id']);
            }
            $n = max(0, min($max, $this->onShelf($w, $p, $v)));
            if ($n > 0) {
                app(OrderStock::class)->intoReview($w, $p, $v, $n, $why);
            }

            return $n;
        });
    }

    /**
     * Revisión de la P1S2 (trampa 8): el primer conteo de ese producto y talla en esa bodega firmado después de que la pieza
     * empezó a faltar (ese conteo ya la contó). null si no hay.
     */
    private function countedSince(CustodyCase $case): ?object
    {
        if ($case->owed_missing_at === null || !self::schemaHas('custody.counts_ready', fn () => Schema::hasTable('stock_count_lines'))) {
            return null;
        }

        return DB::table('stock_count_lines as l')->join('stock_counts as c', 'c.id', '=', 'l.count_id')
            ->where('c.warehouse_id', $case->warehouse_id)->whereIn('c.status', ['review', 'accepted'])
            ->whereNotNull('c.submitted_at')->where('c.submitted_at', '>', $case->owed_missing_at)
            ->where('l.product_id', $case->product_id)
            ->when($case->variant_id, fn ($q) => $q->where('l.variant_id', $case->variant_id), fn ($q) => $q->whereNull('l.variant_id'))
            ->orderBy('c.submitted_at')->first(['c.id', 'c.submitted_at']);
    }

    /**
     * P1S2, P1: lo que todavía no se apartó de las «Falta» de este pedido (las que nacieron antes de que el pedido terminara de
     * moverse, como la pieza que la agencia dio por perdida y el pedido vuelve a usar). Lo llama OrderStock al terminar.
     */
    public function holdShorts(Order $order): void
    {
        if (!self::p1s2Ready()) {
            return; // revisión de la P1S2 (fidelidad 10): el código llegó antes que la migración
        }
        foreach (CustodyCase::where('order_id', $order->id)->where('owed_state', 'missing')->whereNull('owed_held_at')->orderBy('id')->pluck('id') as $id) {
            // Revisión de la P1S2 (regresiones 9): se vuelve a leer con su fila bloqueada (la tarea de cada 15 minutos puede estar
            // apartándola en ese mismo momento)
            DB::transaction(function () use ($id) {
                $case = CustodyCase::whereKey($id)->lockForUpdate()->first();
                if ($case && $case->owed_state === 'missing' && $case->owed_held_at === null) {
                    $this->holdShort($case);
                    $case->save();
                }
            });
        }
    }

    /**
     * P1S2, P1: lo apartado por la «Falta» sale de revisión: vuelve a la venta (restock: la pieza volvió, o no faltaba) o se da
     * de baja (discard: «Pérdida» o «Descontar a la agencia»; la nota dice «no volvió», como las demás bajas de lo que no
     * volvió, y así el justificante no la cuenta dos veces). Devuelve el problema, o null si salió bien.
     */
    private function releaseShort(CustodyCase $case, string $action, string $why): ?string
    {
        $n = (int) $case->owed_held;
        if ($n <= 0) {
            return null;
        }
        $result = $this->review->resolve((int) $case->warehouse_id, (int) $case->product_id, $case->variant_id ? ProductVariant::find($case->variant_id) : null,
            $n, $action, $why);
        if (!$result['ok']) {
            Log::warning("custody: no se pudo soltar lo apartado por la «Falta» del caso {$case->id}: {$result['message']}");

            return $result['message'];
        }
        $case->owed_held = 0;
        $this->event($case, $action === 'restock' ? 'owed_short_back' : 'owed_short_out', $action === 'restock'
            ? "Lo apartado ({$n}) vuelve a la venta." : "Lo apartado ({$n}) sale del stock.", null, ['qty' => $n]);
        if ($action === 'restock') {
            try {
                app(\App\Services\InventoryService::class)->recheckStock((int) $case->product_id, (int) $case->warehouse_id, false);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return null;
    }

    /**
     * P1S2, P1 (pregunta 35; dueño, 15/12/2026, con la recomendada): la decisión del dueño sobre una pieza en «Falta».
     * «Apareció» (la pieza volvió: lo apartado vuelve a la venta), «Pérdida» (lo apartado sale del stock como merma),
     * «Descontar a la agencia» (sale del stock y se descuenta de su cierre al precio de venta, o el monto que pone el dueño,
     * regla 79; se cobra lo que falta aunque no se haya podido apartar) o «Esperar» (sigue apartada y en la barra de la agencia;
     * le vuelve a salir al dueño en 2 días). Queda quién y cuándo.
     *
     * @return array{ok: bool, message: string}
     */
    public function decideOwed(CustodyCase $case, string $decision, int $by, ?string $note = null, ?float $amount = null): array
    {
        $this->lock($case); // revisión de la P1S2 (trampa 9): dos toques a la vez no descuentan dos veces
        if ($case->owed_state !== 'missing') {
            return ['ok' => false, 'message' => 'Esa pieza ya no está en «Falta».'];
        }
        if (!in_array($decision, self::OWED_DECISIONS, true)) {
            return ['ok' => false, 'message' => 'Elige qué hacer con esa pieza.'];
        }
        $note = trim((string) $note) ?: null;
        $who = $this->riderLabel($case) ?? 'el motorizado';
        $was = $case->owed_note ? " (estaba en «Falta»: {$case->owed_note})" : '';
        $extra = $note ? " {$note}" : '';
        if ($decision === 'wait') {
            $case->owed_wait_until = now()->addDays(self::WAIT_DAYS);
            $this->event($case, 'owed_wait', 'El dueño: esperar. Sigue apartada y en la barra de la agencia; vuelve a preguntarle el '
                . $this->when($case->owed_wait_until) . ".{$extra}", $by);
        } elseif ($decision === 'found') {
            // Revisión de la P1S2 (trampa 10): si lo apartado no puede volver a la venta, no dice «listo»
            $problem = $this->closeOwed($case, 'found', $by, "El dueño decidió «Apareció»: {$who} trajo la pieza{$was}. "
                . ((int) $case->owed_held > 0 ? 'Vuelve a la venta.' : 'El stock no cambia.') . $extra);
            if ($problem !== null) {
                return ['ok' => false, 'message' => "No se pudo devolver la pieza a la venta: {$problem}"];
            }
        } else {
            $charge = $decision === 'charge';
            // Revisión de la P1S2 (regresiones 4): antes de darla de baja, aparta lo que todavía falte si ya entró stock
            $this->holdShort($case);
            $taken = (int) $case->owed_held;
            $problem = $this->releaseShort($case, 'discard', ($charge ? 'Se descuenta a la agencia' : 'Pérdida') . ": no volvió ({$this->sourceLabel($case)}, «Falta»).");
            if ($problem !== null) {
                return ['ok' => false, 'message' => $problem];
            }
            // Lo que no se pudo apartar (no había en el estante) sale del stock solo cuando entre (tickShorts): si no, el sistema
            // seguía contando esa pieza y el conteo del sábado la daba otra vez por faltante (y se podía descontar dos veces)
            $short = (int) $case->owed_qty - $taken;
            if ($short > 0 && !$this->countedSince($case)) {
                $case->owed_out_due = (int) $case->owed_out_due + $short;
                $this->event($case, 'owed_out_due', "No había en el estante: {$short} pieza(s) salen del stock solas cuando entren.", $by, ['qty' => $short]);
            }
            if ($charge) {
                $row = app(AgencyCharges::class)->create($case, max(1, (int) $case->owed_qty), $amount, $by, $this->sourceLabel($case) . ' · Falta');
                $this->event($case, 'charged', 'Por descontar a la agencia: ' . $this->money((float) $row->amount_usd) . ' (precio de venta).', $by, ['charge_id' => $row->id]);
            }
            $this->closeOwed($case, $charge ? 'charged' : 'lost', $by, ($charge ? 'El dueño: se le descuenta a la agencia en su cierre' : 'El dueño: pérdida (sale del stock como merma)')
                . "{$was}.{$extra}");
        }
        $case->save();

        return ['ok' => true, 'message' => self::DECISIONS[$decision] . ': listo.'];
    }

    /**
     * Revisión de la P1S2 (trampa 9): vuelve a leer la pieza con su fila bloqueada (dentro de la transacción de quien llama),
     * para que dos toques a la vez no hagan lo mismo dos veces (dos descuentos, dos bajas).
     */
    private function lock(CustodyCase $case): void
    {
        if (!$case->exists) {
            return;
        }
        $row = CustodyCase::whereKey($case->id)->lockForUpdate()->first();
        if ($row) {
            $case->setRawAttributes($row->getAttributes(), true);
        }
    }

    private function markOwedMissing(CustodyCase $case, string $why, ?string $otherRider = null, bool $lost = false, bool $holdNow = true): void
    {
        $case->owed_state = 'missing';
        $case->owed_note = mb_substr($why, 0, 160);
        $case->owed_rider = $otherRider !== null ? mb_substr($otherRider, 0, 80) : null;
        $case->owed_missing_at = now();
        // Segunda revisión de la .224: también la que se había quitado al asignarla y se reabre (cambió el motorizado)
        $case->owed_closed_at = null;
        $case->owed_closed_by = null;
        $case->owed_closed_how = null;
        if (!self::p1s2Ready()) {
            // Revisión de la P1S2 (fidelidad 10): sin las columnas nuevas (el código llegó antes que la migración), como antes
            $who = $this->riderLabel($case) ?? 'el motorizado';
            $this->event($case, 'owed_missing', "{$why}: {$who} todavía tiene la suya y el sistema la cuenta en la bodega. Falta una pieza: la decide el dueño.");

            return;
        }
        $case->owed_wait_until = null;
        $who = $this->riderLabel($case) ?? 'el motorizado';
        $this->event($case, 'owed_missing', $lost
            ? "{$why} y el pedido la volvió a usar: el sistema la cuenta, pero no está. Falta una pieza: la decide el dueño."
            : "{$why}: {$who} todavía tiene la suya y el sistema la cuenta en la bodega. Falta una pieza: la decide el dueño.");
        // P1S2 (P1): se aparta ya, salvo que el pedido todavía no termine de moverse (entonces, holdShorts al terminar)
        $case->owed_held_at = null;
        if ($holdNow) {
            $this->holdShort($case);
        }
    }

    /**
     * «Llegó» (o «Llegó dañada»): la buena vuelve a la venta en ese instante; la dañada (y la pieza de un cambio) se queda en
     * revisión. Con $note, la confirma el dueño por la agencia.
     *
     * @return array{ok: bool, message: string}
     */
    public function arrive(CustodyCase $case, int $qty, bool $damaged, ?int $by, ?string $note = null, string $doneStatus = 'returned'): array
    {
        $this->lock($case); // revisión de la P1S2 (trampa 9)
        if (!in_array($case->status, self::OPEN, true)) {
            return ['ok' => false, 'message' => 'Esa pieza ya estaba resuelta.'];
        }
        $qty = min($qty, $case->remaining());
        if ($qty <= 0) {
            return ['ok' => false, 'message' => 'Esa pieza ya llegó.'];
        }
        // S1: la pieza por confirmar sigue apartada para su pedido: «Llegó» solo anota quién y cuándo (no se mueve). Dueño, 24/12/2026: si
        // llegó mala, pasa a revisión como cualquier otra y el pedido toma otra (o queda en «Sin Stock»)
        $badHold = $case->kind === self::HOLD && $damaged;
        // P1S2 (S2): la que ya llegó dañada la decide el dueño (la agencia no la vuelve a confirmar)
        if ($case->damaged_at !== null) {
            return ['ok' => false, 'message' => 'Esa pieza ya llegó dañada: la decide el dueño.'];
        }
        // Revisión de la P1S2 (trampa 2): lo que la agencia dijo que se perdió en la calle sale en gris, «Lo decide el dueño».
        // La pantalla no tiene botón y el servidor tampoco deja que la agencia la cierre por su cuenta. El dueño sí («Apareció» o
        // «Confirmar por la agencia», con su motivo)
        if ($note === null && $case->status === 'missing' && in_array($case->kind, self::RIDER_KINDS, true)) {
            return ['ok' => false, 'message' => 'Esa pieza la decide el dueño.'];
        }
        // P1S2 (S2, dueño 15/12/2026 con la recomendada): «Llegó dañada» pide una foto, y también el «Llegó» de la pieza que se
        // retira en un cambio (en un cambio de talla está buena y se podría vender por fuera). La agencia la sube antes de
        // confirmar (POST /custody/cases/{id}/photo); el dueño, cuando confirma por ella con su motivo, no. Desde la .249
        // (pregunta 1, la recomendada): el cambio por talla también la pide, aunque al confirmarla vuelva a la venta
        $rider = $badHold || in_array($case->kind, self::RETURN_KINDS, true);
        if ($rider && $note === null && ($damaged || $case->kind === 'exchange') && !$this->hasFreshPhoto($case)) {
            return ['ok' => false, 'message' => $damaged ? 'Toma una foto de la pieza mala antes de confirmarla.'
                : 'Toma una foto de la pieza que se retiró en el cambio antes de confirmarla.'];
        }
        // P1S2 (S2): la dañada ya no se cierra como devuelta: queda en revisión, abierta, y la decide el dueño (con «Descontar a la
        // agencia» posible). Se confirma toda su línea, como en la pantalla
        if ($rider && $damaged) {
            if ($qty < $case->remaining()) {
                return ['ok' => false, 'message' => 'Una pieza mala se confirma con toda su línea.'];
            }

            return $this->arriveDamaged($case, $qty, $by, $note);
        }
        // .249: también la pieza de un cambio por talla (restocksOnArrival), con su propia nota (no es defectuosa)
        $restocks = !$damaged && self::restocksOnArrival($case);
        if ($restocks) {
            $result = $this->review->resolve($case->warehouse_id, $case->product_id, $case->variant_id ? ProductVariant::find($case->variant_id) : null,
                $qty, 'restock', 'Llegó a la agencia (' . $this->sourceLabel($case) . ').',
                $case->kind === 'exchange' ? 'Pieza que el cliente devolvió por talla: {qty} de {what} llegó a la agencia y vuelve a la venta.' : null);
            if (!$result['ok']) {
                return ['ok' => false, 'message' => $result['message']];
            }
            // Lo vendible subió: los pedidos de esa agencia que esperaban este producto en "Sin Stock" pueden seguir
            try {
                app(\App\Services\InventoryService::class)->recheckStock($case->product_id, $case->warehouse_id, false);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $prev = $case->status;
        $case->quantity_back += $qty;
        $case->quantity_damaged += $damaged ? $qty : 0;
        $case->confirmed_at = now();
        $case->confirmed_by = $by;
        if ($case->remaining() === 0) {
            $case->status = $doneStatus;
        }
        $who = $note !== null ? 'El dueño la confirmó por la agencia' : 'La agencia confirmó';
        $this->event($case, 'arrived', "{$who}: llegaron {$qty} pieza(s)" . ($damaged ? ', dañadas (quedan en revisión)' : '')
            . ($case->kind === self::HOLD ? ' (sigue apartada para su pedido)' : '')
            . ($note ? ". Motivo: {$note}" : '') . '.', $by, ['qty' => $qty, 'damaged' => $damaged, 'prev_status' => $prev]);
        $case->save();
        // Un cambio por defecto que la agencia dice que está bueno no vuelve a la venta: lo revisa el chofer
        if (!$restocks && $case->kind === 'exchange') {
            app(BadPieces::class)->arrived($case, $qty, $doneStatus === 'found' ? null : ($damaged ? 'bad' : 'good'));
        }

        return ['ok' => true, 'message' => match (true) {
            $case->kind === self::HOLD => 'Listo: la pieza está en la bodega, apartada para su pedido.',
            $damaged => 'Anotado: llegó dañada y queda en revisión.',
            // .249: la de un cambio por defecto (u otro motivo) no vuelve a la venta: la revisa el dueño
            !$restocks && $case->kind === 'exchange' => BadPieces::on() ? 'Guárdala aparte: el chofer la revisa.' : 'Listo: queda en revisión (la revisa el dueño).',
            default => 'Listo: vuelve a la venta.',
        }];
    }

    /** Deshacer el último «Llegó» de esa persona, dentro del minuto. */
    public function undo(CustodyCase $case, int $by): array
    {
        $last = collect($case->events ?? [])->last();
        // Revisión de la .224: también «Sí, ya la trajo» (owedBrought), dentro del minuto: la pieza vuelve a la barra
        if ($last && ($last['kind'] ?? '') === 'owed_brought' && (int) ($last['by'] ?? 0) === $by
            && Carbon::parse($last['at'])->gte(now()->subSeconds(self::UNDO_SECONDS)) && $case->owed_state === 'closed') {
            $case->owed_state = in_array($last['prev_state'] ?? null, self::OWED_OPEN, true) ? $last['prev_state'] : 'open';
            $case->owed_closed_at = null;
            $case->owed_closed_by = null;
            $case->owed_closed_how = null;
            $this->event($case, 'undone', 'Se deshizo: la pieza vuelve a la barra de la agencia («¿ya te la trajo?»).', $by);
            if ($case->owed_state === 'missing' && self::p1s2Ready()) {
                $case->owed_held_at = null; // P1S2: si estaba en «Falta», se aparta otra vez (como la primera vez)
                $this->holdShort($case);
            }
            $case->save();

            return ['ok' => true, 'message' => 'Deshecho: vuelve a la barra.'];
        }
        // S1: también «Nunca salió: está en el estante», dentro del minuto (no movió el stock: solo vuelve «Por confirmar»)
        if ($last && ($last['kind'] ?? '') === 'never_left' && (int) ($last['by'] ?? 0) === $by
            && Carbon::parse($last['at'])->gte(now()->subSeconds(self::UNDO_SECONDS)) && $case->status === 'never_left') {
            $case->status = $last['prev_status'] ?? 'pending';
            $case->quantity_back = 0;
            $case->confirmed_at = null;
            $case->confirmed_by = null;
            $this->event($case, 'undone', 'Se deshizo: la pieza vuelve a «Por confirmar».', $by);
            $case->save();

            return ['ok' => true, 'message' => 'Deshecho: vuelve a «Por confirmar».'];
        }
        if (!$last || ($last['kind'] ?? '') !== 'arrived' || (int) ($last['by'] ?? 0) !== $by
            || Carbon::parse($last['at'])->lt(now()->subSeconds(self::UNDO_SECONDS))) {
            return ['ok' => false, 'message' => 'Ya no se puede deshacer: pasó más de un minuto. Si fue un error, avísale al dueño.'];
        }
        if (!empty($last['no_undo'])) { // el pedido ya tomó otra pieza
            return ['ok' => false, 'message' => 'Esta ya no se puede deshacer: el pedido tomó otra pieza. Si fue un error, avísale al dueño.'];
        }
        $qty = (int) $last['qty'];
        $order = Order::find($case->order_id);
        if (!app(BadPieces::class)->undoArrived($case, $qty)) {
            return ['ok' => false, 'message' => 'El chofer ya revisó esa pieza. Si fue un error, avísale al dueño.'];
        }
        // .249: la pieza de un cambio por talla volvió a la venta al confirmarla: vuelve a revisión, «Por devolver»
        if (($case->kind === 'return' || ($case->kind === 'exchange' && self::restocksOnArrival($case))) && empty($last['damaged'])) {
            try {
                app(OrderStock::class)->intoReview($case->warehouse_id, $case->product_id, $case->variant_id, $qty,
                    'Se deshizo «Llegó» del pedido ' . ($order?->number_label ?? "#{$case->order_id}") . ': vuelve a «Por devolver».');
            } catch (\Throwable $e) {
                report($e);

                return ['ok' => false, 'message' => 'No se pudo deshacer. Avísale al dueño.'];
            }
        }
        // P1S2 (S2): la dañada que esperaba al dueño no se había sumado como devuelta
        if (empty($last['held_for_owner'])) {
            $case->quantity_back = max(0, $case->quantity_back - $qty);
        } else {
            $case->damaged_at = null;
        }
        $case->quantity_damaged = max(0, $case->quantity_damaged - (!empty($last['damaged']) ? $qty : 0));
        $case->status = $last['prev_status'] ?? 'pending';
        $case->confirmed_at = null;
        $case->confirmed_by = null;
        // Revisión de la S1 (m6): la pieza «Por confirmar» vuelve a «Por confirmar». Revisión en pantalla (16/12/2026): la
        // agencia la tiene en «Por recibir» (el dueño la ve en «Por devolver»)
        $where = $case->kind === self::HOLD ? '«Por confirmar»'
            : (User::whereKey($by)->first()?->role?->description === 'Agencia' ? '«Por recibir»' : '«Por devolver»');
        $this->event($case, 'undone', "Se deshizo: {$qty} pieza(s) vuelven a {$where}.", $by, ['qty' => $qty]);
        $case->save();

        return ['ok' => true, 'message' => "Deshecho: vuelve a {$where}."];
    }

    /** La respuesta de la ventana del día siguiente. */
    public function answer(CustodyCase $case, bool $arrived, bool $damaged, ?string $reason, ?string $note, int $by): array
    {
        if (!($case->status === 'pending' || ($case->status === 'late' && $case->no_reason === null))) {
            return ['ok' => false, 'message' => 'Esa pieza ya tiene respuesta.'];
        }
        if ($arrived) {
            return $this->arrive($case, $case->remaining(), $damaged, $by);
        }
        if (!isset(self::REASONS[$reason])) {
            return ['ok' => false, 'message' => 'Elige por qué no ha llegado.'];
        }
        $note = trim((string) $note);
        if ($reason === 'other' && $note === '') {
            return ['ok' => false, 'message' => 'Escribe qué pasó.'];
        }
        $case->no_reason = $reason;
        $case->no_note = $note !== '' ? mb_substr($note, 0, 500) : null;
        $case->answered_at = now();
        $case->answered_by = $by;
        $said = 'La agencia respondió que no ha llegado: ' . mb_strtolower(self::REASONS[$reason]) . ($note !== '' ? " ({$note})" : '');
        // P1S2 (S2 punto 4): el plazo extra solo se gana respondiendo a tiempo. Si la agencia dejó pasar un día sin responder
        // (vencida), la respuesta queda anotada pero sigue vencida (los recordatorios y el dueño siguen)
        $late = $case->status === 'late';
        if ($reason === 'lost_street') {
            $case->status = 'missing';
            $this->event($case, 'answered', "{$said}. Lo decide el dueño.", $by);
        } elseif ($late) {
            $this->event($case, 'answered', "{$said}. Ya había vencido sin respuesta: sin plazo extra.", $by);
        } else {
            $case->status = 'extended';
            $case->extended_until = self::dueAt(User::find($case->agency_id), now());
            $this->event($case, 'answered', "{$said}. Plazo extra hasta el " . $this->when($case->extended_until) . '.', $by);
        }
        $case->save();
        // P1S2 (S2 punto 3): «Se perdió en la calle» y «La tiene el cliente» le llegan al dueño con la campanita, en el momento
        if (in_array($reason, ['lost_street', 'client_has'], true)) {
            $this->notifyOwner($reason === 'lost_street' ? 'Una pieza se perdió en la calle' : 'La agencia dice que la tiene el cliente',
                $this->ownerLine($case) . ': ' . (User::whereKey($case->agency_id)->value('names') ?? 'la agencia') . ' dice que '
                . ($reason === 'lost_street' ? 'se perdió o se dañó en la calle' : 'la tiene el cliente (puede ser una entrega sin marcar)')
                . ($note !== '' ? " («{$note}»)" : '') . '. Decide en «Piezas en la calle».');
        }

        return ['ok' => true, 'message' => match (true) {
            $reason === 'lost_street' => 'Anotado: lo decide el dueño.',
            $late => 'Anotado. Ya había vencido: no hay plazo extra.',
            default => 'Anotado: tiene plazo hasta el cierre de hoy.',
        }];
    }

    /**
     * P1S2 (S2, dueño 15/12/2026 con la recomendada: «Llegó dañada» pide foto y lo decides tú): la pieza llegó dañada. Queda en
     * revisión (no se vende) y el caso sigue abierto (missing, con damaged_at): sale en gris en «Por recibir» de la agencia
     * («Lo decide el dueño») y en «Te toca decidir» del dueño, con la foto y la campanita. Antes se cerraba como devuelta y ya no
     * se podía descontar: el motorizado podía vender la buena y traer una rota o una réplica. La barra de la agencia ya no la
     * cuenta (sí volvió) y el conteo la cuenta (está en el estante).
     */
    private function arriveDamaged(CustodyCase $case, int $qty, ?int $by, ?string $note): array
    {
        $prev = $case->status;
        // La que estaba apartada para su pedido pasa a ser una devolución mala; el pedido la suelta después de guardar el caso
        $order = $case->kind === self::HOLD ? Order::find($case->order_id) : null;
        if ($case->kind === self::HOLD) {
            $case->kind = 'return';
        }
        $driver = BadPieces::on();
        $case->quantity_damaged = (int) $case->quantity_damaged + $qty;
        $case->damaged_at = now();
        $case->status = 'missing';
        $case->confirmed_at = now();
        $case->confirmed_by = $by;
        $case->wait_until = null;
        $who = $note !== null ? 'El dueño la confirmó por la agencia' : 'La agencia confirmó';
        $this->event($case, 'arrived', "{$who}: llegaron {$qty} pieza(s), dañadas" . ($case->photo_path ? ' (con foto)' : '')
            . ($driver ? '. Quedan en revisión: el chofer las revisa y se las lleva.' : '. Quedan en revisión: lo decide el dueño.') . ($note ? " Motivo: {$note}." : ''), $by,
            ['qty' => $qty, 'damaged' => true, 'prev_status' => $prev, 'held_for_owner' => true] + ($order ? ['no_undo' => true] : []));
        $case->save();
        app(BadPieces::class)->arrived($case, $qty, 'bad');
        $swap = $order ? app(OrderStock::class)->dropBad($order, (int) $case->warehouse_id, (int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null, $qty) : null;
        if ($note === null && !$driver) {
            $this->notifyOwner('Llegó una pieza dañada', $this->ownerLine($case) . ': llegó dañada a ' . (User::whereKey($case->agency_id)->value('names') ?? 'la agencia')
                . '. Mira la foto y decide en «Piezas en la calle».' . ($this->samePhoto($case) ? ' Ojo: es la misma foto que se subió para otra pieza.' : ''));
        }

        return ['ok' => true, 'swap' => $swap, 'message' => ($driver ? 'Guárdala aparte: el chofer la revisa y se la lleva.' : 'Anotado: llegó dañada y queda en revisión. La decide el dueño.')
            . match ($swap) { 'other' => ' El pedido tomó otra pieza.', 'none' => ' No hay otra para el pedido: pasó a «Sin Stock».', default => '' }];
    }

    /** P1S2 (S2): la agencia subió la foto de esta pieza hace poco (PHOTO_HOURS). */
    public function hasFreshPhoto(CustodyCase $case): bool
    {
        return $case->photo_path !== null && $case->photo_at !== null && $case->photo_at->gte(now()->subHours(self::PHOTO_HOURS));
    }

    /**
     * P1S2 (S2): la foto que sube la agencia de una pieza dañada o de la pieza de un cambio, antes de confirmarla. Se guarda en la
     * carpeta privada (solo la ve el dueño) y queda en el historial. Una nueva reemplaza a la anterior en la pieza.
     *
     * @return array{ok: bool, message: string}
     */
    public function setPhoto(CustodyCase $case, UploadedFile $file, int $by): array
    {
        if (!in_array($case->kind, self::RIDER_KINDS, true) || !in_array($case->status, self::IN_COLUMN, true)) {
            return ['ok' => false, 'message' => 'Esa pieza ya no se puede confirmar.'];
        }
        $sha = @sha1_file((string) $file->getRealPath()) ?: null;
        $old = $case->photo_path;
        $path = $file->store("custody/{$case->id}", self::PHOTO_DISK);
        if (!$path) {
            return ['ok' => false, 'message' => 'No se pudo guardar la foto. Inténtalo otra vez.'];
        }
        // Revisión de la P1S2 (trampa 5, regresiones 10): la foto nueva reemplaza a la anterior también en el disco
        if ($old && $old !== $path) {
            try {
                Storage::disk(self::PHOTO_DISK)->delete($old);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $case->photo_path = $path;
        $case->photo_at = now();
        $case->photo_sha1 = $sha;
        $this->event($case, 'photo', 'La agencia subió una foto de la pieza.', $by);
        // Revisión de la P1S2 (trampa 5): la misma foto (el mismo archivo) ya se usó en una pieza de otro pedido: lo ve el dueño
        if ($same = $this->samePhoto($case)) {
            $this->event($case, 'photo_repeated', "Ojo: es la misma foto que se subió para {$this->sourceLabel($same)}.", $by);
        }
        $case->save();

        return ['ok' => true, 'message' => 'Foto guardada.'];
    }

    /** Revisión de la P1S2 (trampa 5): otra pieza, de otro pedido, con el mismo archivo de foto. null si no hay. */
    private function samePhoto(CustodyCase $case): ?CustodyCase
    {
        if (!$case->photo_sha1 || !self::p1s2Ready()) {
            return null;
        }

        return CustodyCase::where('photo_sha1', $case->photo_sha1)->where('id', '!=', $case->id)
            ->when($case->order_id, fn ($q) => $q->where(fn ($w) => $w->whereNull('order_id')->orWhere('order_id', '!=', $case->order_id)))
            ->orderByDesc('id')->first();
    }

    /** P1S2 (S2): «#1240 · Wake Easy (talla M) · lo tenía Pedro», para la campanita del dueño. */
    private function ownerLine(CustodyCase $case): string
    {
        $name = $case->order_id ? Order::whereKey($case->order_id)->value('name') : null;

        return ($name ? '#' . ltrim((string) $name, '#') : $this->sourceLabel($case))
            . ' · ' . $this->pieceLabel((int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null)
            . ($case->rider_name ? " · lo tenía {$this->riderLabel($case)}" : ''); // revisión del arreglo de la .232 (.237; hallazgo 3): su nombre de hoy
    }

    /** P1S2 (S2): la campanita del dueño (el Admin), con el enlace a «Piezas en la calle». Si falla, no traba lo demás. */
    private function notifyOwner(string $title, string $message): void
    {
        try {
            foreach (User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->get() as $owner) {
                $owner->notify(new CustodyReminderNotification($title, $message, '/piezas-en-la-calle'));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** La decisión del dueño sobre una pieza que no vuelve. */
    /**
     * CLIENTE (S5): con $coveredBy (el descuento de una venta no reportada), la pieza que tampoco volvió se cierra con ese mismo
     * cobro («si la pieza tampoco volvió, ese caso se cierra con el mismo cobro»): sale del stock como descontada y no se crea
     * otro descuento.
     */
    public function decide(CustodyCase $case, string $decision, int $by, ?string $note = null, ?float $amount = null, ?int $coveredBy = null): array
    {
        $this->lock($case); // revisión de la P1S2 (trampa 9): dos toques a la vez no descuentan dos veces
        if (!in_array($case->status, self::OPEN, true)) {
            return ['ok' => false, 'message' => 'Esa pieza ya estaba resuelta.'];
        }
        if (!in_array($decision, self::decisionsFor($case), true)) {
            return ['ok' => false, 'message' => $case->kind === self::HOLD
                ? 'Esta pieza sigue apartada para su pedido: «Pérdida» y «Descontar» todavía no están para ella (moverían el stock).'
                : 'Elige qué hacer con esa pieza.'];
        }
        $note = trim((string) $note) ?: null;
        // La que ya vio el chofer: «Está buena, a la venta», «Ya apareció» o «Está mala: que se la lleve»
        if (in_array($decision, ['found', 'send'], true) && ($piece = BadPieces::ownerPiece($case))) {
            return app(BadPieces::class)->decideOwner($case, $piece, $decision, $by, $note);
        }
        if (isset(Receipts::LABELS[$decision])) {
            return app(Receipts::class)->decide($case, $decision, $by, $note);
        }
        // P1S2 (S2): la que llegó dañada ya está en el estante, en revisión
        if ($case->damaged_at !== null && $decision !== 'wait') {
            return $this->decideDamaged($case, $decision, $by, $note, $amount, $coveredBy);
        }
        if ($decision === 'found') {
            $result = $this->arrive($case, $case->remaining(), false, $by, $note ?? 'apareció', 'found');
            if (!$result['ok']) {
                return $result;
            }
            $case->refresh();
        } elseif ($decision === 'wait') {
            $case->wait_until = now()->addDays(self::WAIT_DAYS);
        } else {
            $n = $case->remaining();
            $result = $this->review->resolve($case->warehouse_id, $case->product_id, $case->variant_id ? ProductVariant::find($case->variant_id) : null,
                $n, 'discard', match ($decision) { 'charge' => 'Se descuenta a la agencia', 'driver' => 'Es del chofer', default => 'Pérdida' } . ': '
                . ($case->order_id ? 'no volvió' : ($case->count_id ? 'faltó en el conteo' : 'faltó al recibir')) . ' (' . $this->sourceLabel($case) . ').');
            if (!$result['ok']) {
                return ['ok' => false, 'message' => $result['message']];
            }
            $case->status = match ($decision) { 'charge' => 'charged', 'driver' => 'driver', default => 'lost' };
            if ($decision === 'charge' && !$case->agency_id) { // .298: lo llevaba el chofer y el dueño decide que fue la agencia de esa bodega
                $case->agency_id = self::agencyOf((int) $case->warehouse_id);
            }
            // CLIENTE (revisión): si la venta no reportada de ese pedido ya se cobró, la pieza va con ese mismo cobro (no dos veces)
            if ($decision === 'charge' && !$coveredBy) {
                $coveredBy = \App\Services\Clients\UnreportedSales::saleChargeFor($case);
            }
            if ($decision === 'charge' && $coveredBy) {
                $this->event($case, 'charged', 'Se cobra con la venta no reportada de este pedido (un solo descuento).', $by, ['charge_id' => $coveredBy]);
            } elseif ($decision === 'charge') {
                // .206: se le descuenta del cierre semanal, al precio de venta (o el monto que puso el dueño)
                $charge = app(AgencyCharges::class)->create($case, $n, $amount, $by, $this->sourceLabel($case));
                $this->event($case, 'charged', 'Por descontar a la agencia: ' . $this->money((float) $charge->amount_usd) . ' (precio de venta).', $by, ['charge_id' => $charge->id]);
            }
        }
        $case->decision = $decision;
        $case->decided_at = now();
        $case->decided_by = $by;
        $case->decision_note = $note;
        $text = match ($decision) {
            'found' => $case->kind === self::HOLD ? 'El dueño: ya volvió a la bodega (sigue apartada para su pedido).' : 'El dueño: apareció, vuelve a la venta.',
            'lost' => 'El dueño: pérdida (sale del stock como merma).',
            'charge' => 'El dueño: se le descuenta a la agencia en su cierre.',
            'driver' => 'El dueño: queda a nombre del chofer (sale del stock como merma).',
            'wait' => 'El dueño: esperar. Vuelve a preguntarle el ' . $this->when($case->wait_until) . '.',
        };
        $this->event($case, 'decided', $text . ($note && $decision !== 'found' ? " {$note}" : ''), $by);
        $case->save();
        app(BadPieces::class)->caseDecided($case, $decision, $by);
        // CLIENTE (S5): lo retenido por esta pieza en el cierre de la agencia se suelta (o se le devuelve) al decidirla
        if ($decision !== 'wait' && $case->agency_id && AgencyHolds::enabled()) {
            app(AgencyHolds::class)->syncAgency((int) $case->agency_id);
        }

        return ['ok' => true, 'message' => self::decisionLabel($case, $decision) . ': listo.'];
    }

    /**
     * P1S2 (S2): la decisión del dueño sobre una pieza que llegó dañada (con su foto). Ya está en la bodega, en revisión:
     * «Está buena, a la venta» la devuelve a la venta (la de un cambio, «Queda en revisión»: se revisa en Inventario), «Pérdida»
     * la da de baja y «Descontar a la agencia» la da de baja y se descuenta de su cierre al precio de venta (regla 79). La baja
     * dice «llegó dañada» (no «no volvió»): estaba en el estante, y así el justificante la cuenta.
     *
     * @return array{ok: bool, message: string}
     */
    private function decideDamaged(CustodyCase $case, string $decision, int $by, ?string $note, ?float $amount, ?int $coveredBy = null): array
    {
        $n = $case->remaining();
        $variant = $case->variant_id ? ProductVariant::find($case->variant_id) : null;
        $source = $this->sourceLabel($case);
        if ($decision === 'found') {
            // .249: la de un cambio por talla también vuelve a la venta (el cliente la devolvió buena)
            if (self::restocksOnArrival($case)) {
                $result = $this->review->resolve($case->warehouse_id, $case->product_id, $variant, $n, 'restock', "Llegó dañada y el dueño la revisó: está buena ({$source}).");
                if (!$result['ok']) {
                    return ['ok' => false, 'message' => $result['message']];
                }
                try {
                    app(\App\Services\InventoryService::class)->recheckStock($case->product_id, $case->warehouse_id, false);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            $case->quantity_back = (int) $case->quantity_back + $n;
            $case->status = 'found';
        } else {
            $charge = $decision === 'charge';
            $result = $this->review->resolve($case->warehouse_id, $case->product_id, $variant, $n, 'discard',
                ($charge ? 'Se descuenta a la agencia' : 'Pérdida') . ": llegó dañada ({$source}).");
            if (!$result['ok']) {
                return ['ok' => false, 'message' => $result['message']];
            }
            $case->status = $charge ? 'charged' : 'lost';
            // Cierre de la .230 (con la CLIENTE de la .229): si la venta no reportada de ese pedido ya se cobró, la dañada va con
            // ese mismo cobro, como cualquier pieza del pedido (un solo descuento por pedido: UnreportedSales::saleChargeFor)
            if ($charge && !$coveredBy) {
                $coveredBy = \App\Services\Clients\UnreportedSales::saleChargeFor($case);
            }
            if ($charge && $coveredBy) {
                $this->event($case, 'charged', 'Se cobra con la venta no reportada de este pedido (un solo descuento).', $by, ['charge_id' => $coveredBy]);
            } elseif ($charge) {
                $row = app(AgencyCharges::class)->create($case, $n, $amount, $by, "{$source} · llegó dañada");
                $this->event($case, 'charged', 'Por descontar a la agencia: ' . $this->money((float) $row->amount_usd) . ' (precio de venta).', $by, ['charge_id' => $row->id]);
            }
        }
        $case->decision = $decision;
        $case->decided_at = now();
        $case->decided_by = $by;
        $case->decision_note = $note;
        $label = self::decisionLabel($case, $decision);
        $this->event($case, 'decided', match ($decision) {
            'found' => self::restocksOnArrival($case) ? 'El dueño: está buena, vuelve a la venta.' : 'El dueño: queda en revisión (se revisa en Inventario).',
            'lost' => 'El dueño: pérdida (llegó dañada; sale del stock como merma).',
            default => 'El dueño: llegó dañada, se le descuenta a la agencia en su cierre.',
        } . ($note ? " {$note}" : ''), $by);
        $case->save();
        app(BadPieces::class)->caseDecided($case, $decision, $by);
        // Cierre de la .230 (con la CLIENTE de la .229): como en decide(), lo retenido de la agencia se pone al día en el momento
        // (si esta pieza se retuvo cuando estaba vencida, antes de llegar dañada, se suelta ahora)
        if (AgencyHolds::enabled()) {
            app(AgencyHolds::class)->syncAgency((int) $case->agency_id);
        }

        return ['ok' => true, 'message' => "{$label}: listo."];
    }

    /**
     * Revisión de la P1S2 (regresiones 3): cuántas piezas faltaron de verdad en un caso, para los números de la agencia
     * («Conteos de las agencias», su riesgo): la «Falta» decidida como «Pérdida» o «Descontar», sus owed_qty; la que llegó
     * dañada, 0 (sí volvió); lo demás, su cantidad.
     */
    public static function shortPieces(CustodyCase $c): int
    {
        if (in_array($c->owed_closed_how, ['lost', 'charged'], true) && !in_array($c->status, ['lost', 'charged'], true)) {
            return (int) $c->owed_qty;
        }

        return $c->damaged_at !== null ? 0 : (int) $c->quantity;
    }

    /** Lo que el dueño puede decidir de esta pieza (S1: la que sigue apartada para su pedido, sin mover el stock). */
    public static function decisionsFor(CustodyCase $case): array
    {
        if ($case->kind === self::HOLD) {
            return self::HOLD_DECISIONS;
        }
        $keys = Receipts::DECISIONS[$case->kind] ?? array_keys(self::DECISIONS);
        if (($piece = BadPieces::ownerPiece($case)) && $piece->driver_said !== 'missing') {
            return ['found', 'send', 'lost', 'charge', 'wait'];
        }
        if ($case->transfer_id && in_array('origin', $keys, true) && BadPieces::isPlace((int) \App\Models\InventoryTransfer::whereKey($case->transfer_id)->value('from_warehouse_id'))) {
            $keys = array_values(array_diff($keys, ['origin'])); // salió de «Piezas malas»: ahí no se vende
        }

        // .298: lo que llevaba el chofer también puede quedar a su nombre (el sistema no le descuenta nada: solo lo anota)
        return $case->driver_id ? array_values(array_unique(['found', 'driver', ...$keys])) : $keys;
    }

    /** El nombre de la decisión, como lo lee el dueño (S1: «Ya volvió» en la pieza por confirmar). */
    public static function decisionLabel(CustodyCase $case, string $decision): string
    {
        if ($case->kind === self::HOLD && $decision === 'found') {
            return 'Ya volvió';
        }
        if (in_array($decision, ['found', 'send'], true) && ($piece = BadPieces::ownerPiece($case))) {
            return $decision === 'send' ? 'Está mala: que se la lleve el chofer' : ($piece->driver_said === 'missing' ? 'Ya apareció' : 'Está buena, a la venta');
        }
        // P1S2 (S2): la que llegó dañada ya está en la bodega
        if ($case->damaged_at !== null && $decision === 'found') {
            return self::restocksOnArrival($case) ? 'Está buena, a la venta' : 'Queda en revisión'; // .249: el cambio por talla, a la venta
        }

        return $decision === 'driver' ? 'Es del chofer' : (self::DECISIONS[$decision] ?? Receipts::LABELS[$decision] ?? $decision);
    }

    /**
     * Cada 15 minutos: al cierre, el aviso de lo que falta; un día sin responder o el plazo extra vencido, "vencida"; y lo
     * vencido, un recordatorio cada hora mientras la agencia trabaja.
     *
     * @return array{due: int, late: int, reminded: int}
     */
    public function tick(): array
    {
        $out = ['due' => 0, 'late' => 0, 'reminded' => 0];
        // P1S2, S2 punto 5 (inventario-6, adelantado con el «sí» del dueño del 15/12/2026): apagar «Por devolver» solo deja de
        // abrir casos nuevos. Lo que ya estaba abierto sigue venciendo, recordándole a la agencia y llegándole al dueño (antes,
        // apagado, todo se quedaba quieto). Sin nada abierto, no hace nada
        $now = now();
        if (self::p1s2Ready()) {
            $this->tickShorts(); // P1S2, P1: lo que está en «Falta» y todavía no se apartó
        }

        $due = CustodyCase::where('status', 'pending')->whereNull('overdue_notified_at')->where('due_at', '<=', $now)->get();
        foreach ($due->groupBy('agency_id') as $agencyId => $cases) {
            // S1: también las piezas «Por confirmar» (novedades y reprogramados que salieron con el motorizado)
            $this->notify((int) $agencyId, 'Piezas por devolver de hoy', 'Quedan ' . $cases->sum(fn ($c) => $c->remaining()) . ' pieza(s) por devolver'
                . ($cases->contains('kind', self::HOLD) ? ' o por confirmar' : '') . ': '
                . $this->list($cases) . '. ' . self::nextAskDay($now) . ', al abrir el sistema, te preguntamos por cada una.');
            foreach ($cases as $case) {
                $case->overdue_notified_at = $now;
                $this->event($case, 'due', 'Llegó el cierre de la agencia y la pieza no había vuelto: se le avisó.');
                $case->save();
            }
            $out['due'] += $cases->count();
        }

        // Revisión de la n8n-6: el día sin responder no cuenta los feriados (lateAt). La consulta trae lo de siempre (un día
        // después del plazo, como mínimo) y lateAt quita lo que todavía tiene un feriado de por medio
        $late = CustodyCase::where(fn ($q) => $q->where('status', 'pending')->where('due_at', '<', $now->copy()->subDay()))
            ->orWhere(fn ($q) => $q->where('status', 'extended')->where('extended_until', '<=', $now))->get()
            ->filter(fn (CustodyCase $c) => $c->status !== 'pending' || self::lateAt($c->due_at)->lt($now));
        foreach ($late as $case) {
            $text = $case->status === 'pending' ? 'Pasó un día sin que la agencia respondiera por la pieza.' : 'Venció el plazo extra y la pieza no llegó.';
            $case->status = 'late';
            $case->late_at = $now;
            $this->event($case, 'late', $text);
            $case->save();
            $out['late']++;
        }

        $remind = CustodyCase::where('status', 'late')
            ->where(fn ($q) => $q->whereNull('last_reminder_at')->orWhere('last_reminder_at', '<=', $now->copy()->subMinutes(59)))->get();
        foreach ($remind->groupBy('agency_id') as $agencyId => $cases) {
            $agency = User::find($agencyId);
            if (!$agency || !$this->worksNow($agency, $now)) {
                continue;
            }
            $this->notify((int) $agencyId, 'Siguen sin llegar', $cases->sum(fn ($c) => $c->remaining()) . ' pieza(s) siguen sin volver: '
                . $this->list($cases) . '. Márcalas en «Por devolver» cuando lleguen.');
            foreach ($cases as $case) {
                $case->last_reminder_at = $now;
                $case->reminders++;
                $case->save();
            }
            $out['reminded'] += $cases->count();
        }

        return $out;
    }

    /**
     * P1S2, P1, en la tarea de cada 15 minutos:
     * - lo que está en «Falta» y todavía no se apartó (lo de antes de publicar, o un pedido que no terminó de moverse);
     * - revisión (regresiones 4): lo que no se pudo apartar porque el estante estaba vacío, cuando entra stock;
     * - revisión (regresiones 4): lo que el dueño dio por «Pérdida» o «Descontar» sin piezas en el estante sale del stock cuando
     *   entran (owed_out_due), salvo que un conteo ya lo haya contado (trampa 8).
     * Cada pieza se vuelve a leer con su fila bloqueada (trampa 9, regresiones 9: la tarea y un pedido a la vez no la apartan
     * dos veces).
     */
    private function tickShorts(): void
    {
        $short = CustodyCase::where('owed_state', 'missing')
            ->where(fn ($q) => $q->whereNull('owed_held_at')->orWhereColumn('owed_held', '<', 'owed_qty'))->orderBy('id')->pluck('id');
        foreach ($short as $id) {
            try {
                DB::transaction(function () use ($id) {
                    $case = CustodyCase::whereKey($id)->lockForUpdate()->first();
                    if ($case && $case->owed_state === 'missing') {
                        $this->holdShort($case);
                        $case->save();
                    }
                });
            } catch (\Throwable $e) {
                report($e);
            }
        }
        foreach (CustodyCase::where('owed_out_due', '>', 0)->orderBy('id')->pluck('id') as $id) {
            try {
                DB::transaction(function () use ($id) {
                    $case = CustodyCase::whereKey($id)->lockForUpdate()->first();
                    if ($case && (int) $case->owed_out_due > 0) {
                        $this->takeOutDue($case);
                        $case->save();
                    }
                });
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** Revisión de la P1S2 (regresiones 4): saca del stock lo que el dueño ya decidió de una «Falta» y no estaba en el estante. */
    private function takeOutDue(CustodyCase $case): void
    {
        $due = (int) $case->owed_out_due;
        if ($count = $this->countedSince($case)) {
            $case->owed_out_due = 0;
            $this->event($case, 'owed_short_counted', "Ya no sale del stock: el conteo #{$count->id} ({$this->when(Carbon::parse($count->submitted_at))}) ya la contó como faltante.");

            return;
        }
        $what = $this->pieceLabel((int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null);
        $n = $this->takeFromShelf($case, $due, "Falta ({$this->sourceLabel($case)}): el dueño ya decidió; sale del stock al entrar.");
        if ($n <= 0) {
            return;
        }
        $result = $this->review->resolve((int) $case->warehouse_id, (int) $case->product_id, $case->variant_id ? ProductVariant::find($case->variant_id) : null,
            $n, 'discard', ($case->owed_closed_how === 'charged' ? 'Se descuenta a la agencia' : 'Pérdida') . ": no volvió ({$this->sourceLabel($case)}, «Falta»).");
        if (!$result['ok']) {
            throw new \RuntimeException("custody: no se pudo sacar del stock lo que faltaba del caso {$case->id}: {$result['message']}");
        }
        $case->owed_out_due = $due - $n;
        // Como al apartar (owed_short): el justificante del conteo lo cuenta como una pieza que sale del estante
        $this->event($case, 'owed_short', "Entró stock: {$n} pieza(s) de {$what} que faltaba(n) salen del stock (el dueño ya lo había decidido).", null, ['qty' => $n]);
    }

    // ── Lo que se lee ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * La columna «Por devolver» del Kanban de una agencia: un pedido por tarjeta, con sus piezas.
     * P1S2 (S2, dueño 15/12/2026 con la recomendada): también lo que dijo que se perdió en la calle y lo que llegó dañado, en
     * gris («Lo decide el dueño»), hasta que el dueño decide: ya no sale de su lista solo. Sin recordatorios (no está «vencida»).
     */
    public function forAgency(int $agencyId): array
    {
        return CustodyCase::where('agency_id', $agencyId)
            ->where(fn ($q) => $q->whereIn('status', self::IN_COLUMN)->orWhere(fn ($w) => $w->where('status', 'missing')->whereIn('kind', self::RIDER_KINDS)))
            ->orderBy('due_at')->get()
            ->pipe(function (Collection $cases) {
                $asked = app(DeliveredQuestions::class)->waitingMany($cases->where('kind', self::HOLD)->pluck('order_id')->all());

                // ask_delivered: se contesta en la pregunta del inventario, no con «Llegó»
                return $cases->map(fn (CustodyCase $c) => $this->present($c) + ['ask_delivered' => $c->kind === self::HOLD && isset($asked[(int) $c->order_id])]);
            })->values()->all();
    }

    /**
     * La ventana del día siguiente: lo que venció ayer (o antes) y todavía no tiene respuesta. Revisión de la S1 (regresiones
     * 1): solo lo que se abrió antes de hoy. Lo que nace vencido hoy (un rechazo de un pedido que salió ayer) ya sale en rojo en
     * la barra; la ventana, que no se cierra, no aparece a media jornada: pregunta por ella mañana al abrir.
     */
    public function morning(int $agencyId): array
    {
        // El inventario completo (23/12/2026): con él abierto pregunta por todas, aunque no hayan vencido (sin respuesta no se firma)
        $reset = Setting::get(InventoryReset::SETTING) && \App\Models\StockCount::where('agency_id', $agencyId)->where('kind', InventoryReset::KIND)->where('status', 'open')->exists();
        $cases = CustodyCase::where('agency_id', $agencyId)->when($reset, fn ($q) => $q->whereIn('kind', self::RIDER_KINDS),
            fn ($q) => $q->where('due_at', '<', now()->startOfDay())->where('created_at', '<', now()->startOfDay()))
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($w) => $w->where('status', 'late')->whereNull('no_reason')))
            ->orderBy('due_at')->get();
        // Las de una novedad que espera «¿se lo entregaron?» se contestan en su pregunta
        $asked = app(DeliveredQuestions::class)->waitingMany($cases->where('kind', self::HOLD)->pluck('order_id')->all());
        $cases = $cases->reject(fn (CustodyCase $c) => $c->kind === self::HOLD && isset($asked[(int) $c->order_id]))->values();
        $street = collect(app(HoldRelease::class)->streetOverdue())
            ->filter(fn ($o) => (int) Order::whereKey($o['id'])->value('agency_id') === $agencyId && $o['since_at'] < now()->startOfDay()->timestamp)
            ->values();
        // .224: con el motorizado anotado de cada pedido
        // Arreglo de la .232 (.237): con su nombre de hoy
        $riders = $street->isEmpty() ? collect() : Order::whereIn('id', $street->pluck('id')->all())->get()->mapWithKeys(fn (Order $o) => [$o->id => $this->orderRiderLabel($o)]);
        $street = $street->map(fn ($o) => $o + ['rider' => $riders[$o['id']] ?? null])->all();

        return ['pieces' => $cases->map(fn (CustodyCase $c) => $this->present($c))->values()->all(), 'street' => $street];
    }

    /** Lo que le toca al dueño: lo perdido en la calle, lo que tiene el cliente y lo vencido desde ayer. */
    public function needsOwner(): Collection
    {
        $today = now()->startOfDay();

        return CustodyCase::whereIn('status', self::OPEN)
            ->where(fn ($q) => $q->where('status', 'missing')->orWhere('no_reason', 'client_has')
                ->orWhere(fn ($w) => $w->where('status', 'late')->where('late_at', '<', $today)))
            ->where(fn ($q) => $q->whereNull('wait_until')->orWhere('wait_until', '<=', now()))
            ->whereNotIn('id', BadPieces::waitingCaseIds()) // la mala que espera al chofer: salen aparte, en «Piezas malas»
            ->orderBy('left_at')->get();
    }

    /**
     * Para «Tu día»: cada pieza que le toca al dueño. Revisión de la .224: también la que falta porque el pedido volvió a salir
     * con otro motorizado (o la soltó) mientras el primero todavía tenía la suya.
     */
    public function ownerFacts(): array
    {
        return $this->needsOwner()->whereIn('kind', [...self::RIDER_KINDS, BadPieces::KIND])->map(fn (CustodyCase $c) => $this->present($c))->values() // S1: también «Por confirmar»
            ->concat($this->owedMissing(null, false)->map(fn (CustodyCase $c) => $this->presentOwed($c)))->values()->all(); // P1S2: sin lo que espera
    }

    /**
     * Revisión de la .224: las piezas que faltan porque el pedido volvió a salir sin que el motorizado devolviera la suya.
     * P1S2: sin $waiting, sin las que el dueño dejó en «Esperar» (le vuelven a salir a los 2 días).
     */
    public function owedMissing(?int $agencyId = null, bool $waiting = true): Collection
    {
        return CustodyCase::where('owed_state', 'missing')->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))
            ->when(!$waiting, fn ($q) => $q->where(fn ($w) => $w->whereNull('owed_wait_until')->orWhere('owed_wait_until', '<=', now())))
            ->orderBy('owed_missing_at')->orderBy('id')->get();
    }

    /** Para «Pagar a las agencias»: por agencia, lo que no volvió (sin decidir, o descontado en los últimos 7 días). */
    public function unreturnedByAgency(): array
    {
        // CLIENTE (S5, `inventario-14`, aprobado con la pregunta 5 del estudio de la seguridad del inventario): todo al precio de
        // venta, como se descuenta de verdad; «para descontar» es lo que de verdad falta por descontar (AgencyCharges, también
        // las ventas no reportadas), no lo decidido en los últimos 7 días al costo. Y `overflow`: lo que no cupo en su cierre
        // listo para pago (pasa a la semana siguiente: el estudio pide avisarlo en «Tu día»).
        // S1: también la pieza «Por confirmar» que no volvió (no se puede descontar: sigue apartada para su pedido)
        // P1S2 (S2): la que llegó dañada sí volvió (está en la bodega): no sale como «no volvió» mientras se decide
        $cases = CustodyCase::whereIn('status', ['late', 'missing'])->when(self::p1s2Ready(), fn ($d) => $d->whereNull('damaged_at'))
            ->whereIn('kind', [...self::IN_REVIEW_KINDS, self::HOLD])->whereNotNull('agency_id')->get(); // .298: sin lo que llevaba el chofer
        $owed = $this->owedMissing(); // revisión de la .224: lo que falta porque el pedido volvió a salir sin la pieza del motorizado
        $charges = \App\Support\SchemaCheck::hasTable('agency_charges') ? \App\Models\AgencyCharge::where('status', 'pending')->get() : collect();
        $isCharge = fn ($c) => ($c->kind ?? 'charge') === 'charge';
        // el cierre listo de cada agencia (el más viejo, como AgencyCharges::resync): lo que ahí no cupo pasa a la semana siguiente
        $ready = $charges->isEmpty() ? collect() : \App\Models\AgencyWeeklyClosure::where('status', \App\Models\AgencyWeeklyClosure::READY)
            ->whereIn('agency_id', $charges->pluck('agency_id')->unique())->orderBy('period_start')->get()->unique('agency_id')->keyBy('agency_id');
        $names = User::whereIn('id', $cases->pluck('agency_id')->concat($owed->pluck('agency_id'))->concat($charges->pluck('agency_id'))->unique()->all())->pluck('names', 'id');
        $out = [];
        // CLIENTE (revisión 2): las ventas no reportadas van aparte de las piezas (`sales`): no son piezas que no volvieron
        $row = function ($agencyId) use (&$out, $names) {
            $key = (string) ($names[$agencyId] ?? $agencyId);
            $out[$key] ??= ['open' => 0, 'open_value' => 0.0, 'charged' => 0, 'charged_value' => 0.0, 'sales' => 0, 'sales_value' => 0.0, 'overflow' => 0.0];

            return $key;
        };
        foreach ($cases->groupBy('agency_id') as $agencyId => $open) {
            $key = $row($agencyId);
            $out[$key]['open'] += $open->sum(fn ($c) => $c->remaining());
            $out[$key]['open_value'] = round($out[$key]['open_value'] + $open->sum(fn ($c) => $c->remaining() * AgencyCharges::salePrice($c)), 2);
        }
        foreach ($owed->groupBy('agency_id') as $agencyId => $group) {
            $key = $row($agencyId);
            $out[$key]['open'] += (int) $group->sum('owed_qty');
            $out[$key]['open_value'] = round($out[$key]['open_value'] + $group->sum(fn ($c) => (int) $c->owed_qty * AgencyCharges::salePrice($c)), 2);
        }
        foreach ($charges->groupBy('agency_id') as $agencyId => $group) {
            $own = $group->filter($isCharge);
            $sales = $own->filter(fn ($c) => ($c->delivery_check_id ?? null) !== null);
            $pieces = $own->filter(fn ($c) => ($c->delivery_check_id ?? null) === null);
            // lo que no cupo en el cierre listo (los descuentos y lo retenido que quedaron sin reservar). Revisión 2: sin lo nuevo
            // retenido que espera al próximo cierre a propósito (AgencyCharges::waitsNextClosure): ese no es «no cabe»
            $closure = $ready[$agencyId] ?? null;
            $overflow = $closure ? round($group->whereNull('closure_id')->filter(fn ($c) => (float) $c->amount_usd > 0)
                ->reject(fn ($c) => AgencyCharges::waitsNextClosure($c, $closure))->sum('amount_usd'), 2) : 0.0;
            if ($own->isEmpty() && $overflow <= 0) {
                continue;
            }
            $key = $row($agencyId);
            $out[$key]['charged'] += (int) $pieces->sum('quantity');
            $out[$key]['charged_value'] = round($out[$key]['charged_value'] + $pieces->sum('amount_usd'), 2);
            $out[$key]['sales'] += $sales->count();
            $out[$key]['sales_value'] = round($out[$key]['sales_value'] + $sales->sum('amount_usd'), 2);
            $out[$key]['overflow'] = $overflow;
        }
        // P1S2 (P1): la «Falta» que el dueño descontó a la agencia ya está arriba, en sus descuentos pendientes (AgencyCharges, al
        // precio de venta). Cierre de la .230: antes se sumaba aparte (los últimos 7 días, al costo) y, con la CLIENTE de la .229,
        // se contaba dos veces

        return $out;
    }

    /**
     * Lo por devolver de cada almacén y producto ("almacén|producto" => piezas), para la tarjeta del producto. P1S2: también lo
     * apartado por una «Falta» (está en revisión y lo decide el dueño). Revisión de la P1S2 (trampa 6a): sin $withShort (la
     * agencia), sin lo apartado: eso es del dueño.
     */
    public static function openByStock(bool $withShort = true): array
    {
        $out = CustodyCase::whereIn('status', self::OPEN)->whereIn('kind', self::IN_REVIEW_KINDS)->groupBy('warehouse_id', 'product_id')
            ->selectRaw('warehouse_id, product_id, SUM(quantity - quantity_back) AS n')->get()
            ->mapWithKeys(fn ($r) => ["{$r->warehouse_id}|{$r->product_id}" => (int) $r->n])->all();
        if (!$withShort || !self::p1s2Ready()) {
            return $out;
        }
        foreach (CustodyCase::where('owed_state', 'missing')->where('owed_held', '>', 0)->groupBy('warehouse_id', 'product_id')
            ->selectRaw('warehouse_id, product_id, SUM(owed_held) AS n')->get() as $r) {
            $key = "{$r->warehouse_id}|{$r->product_id}";
            $out[$key] = ($out[$key] ?? 0) + (int) $r->n;
        }

        return $out;
    }

    /**
     * Lo por devolver de un almacén, producto y talla (lo que «Revisar» no puede tocar).
     * P1S2: también la pieza de un cambio que todavía no llegó (inventario-21, adelantado con el «sí» del dueño del 15/12/2026:
     * antes «Revisar» la podía poner a la venta), la dañada que espera la decisión del dueño (S2) y lo apartado por una «Falta»
     * (P1): todo eso se decide en «Piezas en la calle».
     */
    public static function openFor(int $warehouseId, int $productId, ?int $variantId): int
    {
        $cases = (int) CustodyCase::whereIn('status', self::OPEN)->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->whereIn('kind', self::IN_REVIEW_KINDS)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))
            ->sum(DB::raw('quantity - quantity_back'));
        if (!self::p1s2Ready()) {
            return $cases;
        }
        $short = (int) CustodyCase::where('owed_state', 'missing')->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))->sum('owed_held');

        return $cases + $short;
    }

    /** La pantalla del dueño «Piezas en la calle». */
    public function overview(?int $agencyId = null, ?string $search = null): array
    {
        $street = $this->streetPieces($agencyId);
        $open = CustodyCase::whereIn('status', self::OPEN)->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))->orderBy('due_at')->get();
        $owner = $this->needsOwner()->when($agencyId, fn ($c) => $c->where('agency_id', $agencyId));
        // Revisión de la .224: lo que el motorizado todavía debe de un pedido que volvió a salir con su pieza. La que la agencia
        // no ha confirmado va con lo por devolver; la que además falta (salió con otro motorizado), con lo que te toca decidir
        $owed = CustodyCase::whereIn('owed_state', self::OWED_OPEN)->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))
            ->orderBy('owed_at')->orderBy('id')->get();
        $owedOpen = $owed->where('owed_state', 'open');
        // P1S2 (P1): la «Falta» que el dueño dejó en «Esperar» va con lo por devolver hasta que vuelva a tocarle
        $waits = fn (CustodyCase $c) => $c->owed_wait_until !== null && $c->owed_wait_until->gt(now());
        $owedWaiting = $owed->where('owed_state', 'missing')->filter($waits);
        $owedMissing = $owed->where('owed_state', 'missing')->reject($waits);
        $history = CustodyCase::whereNotIn('status', self::OPEN)->where('updated_at', '>=', now()->subDays(30))
            ->where(fn ($q) => $q->where('kind', '!=', self::HOLD)->orWhere('status', '!=', 'delivered')) // revisión de la S1 (M5 de la trampa)
            ->where(fn ($q) => $q->whereNull('owed_state')->orWhereNotIn('owed_state', self::OWED_OPEN)) // revisión de la .224: lo que sigue debiendo, arriba
            ->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))
            ->when($search, fn ($q) => $q->whereIn('order_id', Order::where('name', 'like', '%' . ltrim($search, '#') . '%')->pluck('id')))
            ->orderByDesc('updated_at')->limit(200)->get();
        $overdue = $open->filter(fn ($c) => $c->status === 'late' || ($c->status === 'pending' && $c->due_at && $c->due_at->lt(now())));
        $owedOverdue = $owedOpen->filter(fn ($c) => ($d = $this->owedDeadline($c)) !== null && $d->lt(now()));

        return [
            'scoreboard' => [
                'street' => array_sum(array_column($street, 'pieces')),
                // Revisión de la P1S2 (trampa 11): sin la que ya llegó dañada (está en la bodega: la decide el dueño)
                'to_return' => $open->whereIn('kind', self::RIDER_KINDS)->whereNull('damaged_at')->sum(fn ($c) => $c->remaining()) + (int) $owedOpen->sum('owed_qty')
                    + (int) $owedWaiting->sum('owed_qty'), // S1: con «Por confirmar»; P1S2: y la «Falta» que espera
                'overdue' => $overdue->count() + $owedOverdue->count(),
                'to_decide_value' => round($owner->sum(fn ($c) => $c->remaining() * (float) $c->unit_cost_usd)
                    + $owedMissing->sum(fn ($c) => (int) $c->owed_qty * (float) $c->unit_cost_usd), 2),
                'to_decide' => $owner->count() + $owedMissing->count(),
            ],
            'street' => $street,
            // Lo que ya le toca al dueño sale arriba, no también aquí
            'open' => $open->whereNotIn('id', [...$owner->pluck('id')->all(), ...BadPieces::waitingCaseIds()])->map(fn ($c) => $this->present($c))->values()
                ->concat($owedOpen->concat($owedWaiting)->map(fn ($c) => $this->presentOwed($c)))->values()->all(),
            'to_decide' => $owner->map(fn ($c) => $this->present($c))->values()
                ->concat($owedMissing->map(fn ($c) => $this->presentOwed($c)))->values()->all(),
            'history' => $history->map(fn ($c) => $this->present($c))->values()->all(),
            'agencies' => User::whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->orderBy('names')->get(['id', 'names'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->names])->all(),
        ];
    }

    /**
     * Revisión de la P1S2 (fidelidad 5, trampa 6b): lo que la agencia no ve del historial de su pieza (en el justificante): lo
     * apartado por la «Falta» y lo que no había en el estante (diría el número del sistema: pregunta 45), y la foto repetida.
     */
    public const OWNER_ONLY_EVENTS = ['owed_short', 'owed_short_back', 'owed_short_out', 'owed_short_counted', 'owed_out_due', 'owed_wait',
        'owed_release_failed', 'photo_repeated'];

    /**
     * El historial de una pieza: lo que pasó con el pedido y con la pieza, en orden. Revisión de la P1S2: con $forAgency, sin lo
     * que solo ve el dueño (OWNER_ONLY_EVENTS).
     */
    public function history(CustodyCase $case, bool $forAgency = false): array
    {
        $statuses = DB::table('statuses')->pluck('description', 'id');
        // .266: para la agencia, otra cuenta Agencia (la que movió el pedido antes, por ejemplo) sale como «Nuviora»
        $users = $forAgency && $case->agency_id ? AgencyPrivacy::userNames((int) $case->agency_id) : DB::table('users')->pluck('names', 'id');
        // .266: y si un texto guardado nombra a otra agencia, otra bodega o un proveedor (la nota libre del dueño al decidir una
        // compra que no cuadró, por ejemplo), a la agencia le llega uno general
        $foreign = $forAgency && $case->agency_id ? AgencyPrivacy::foreignNames((int) $case->agency_id) : [];
        $from = ($case->left_at ?? $case->created_at)->copy()->subDays(2);
        $items = !$case->order_id ? [] : DB::table('order_tracking_comprehensive_logs')->where('order_id', $case->order_id)->where('created_at', '>=', $from)
            ->orderBy('created_at')->get(['to_status_id', 'user_id', 'created_at'])
            ->map(fn ($l) => ['at' => Carbon::parse($l->created_at)->format('Y-m-d H:i:s'),
                'text' => 'El pedido pasó a «' . ($statuses[$l->to_status_id] ?? '') . '»' . ($l->user_id ? ' (' . ($users[$l->user_id] ?? 'alguien') . ')' : ' (el sistema)') . '.'])
            ->all();
        foreach ($case->events ?? [] as $e) {
            if ($forAgency && in_array($e['kind'] ?? '', self::OWNER_ONLY_EVENTS, true)) {
                continue;
            }
            $text = $forAgency && $case->transfer_id ? $this->agencyEventText($case, $e) : (string) $e['text'];
            // .266: en una compra que no cuadró, la nota libre del dueño al decidir habla de la factura del proveedor: a la agencia
            // le llega la decisión sin la nota (como en los traslados, respuesta 3 del dueño)
            $note = trim((string) $case->decision_note);
            if ($forAgency && $case->purchase_id && ($e['kind'] ?? '') === 'decided' && $note !== '' && str_ends_with($text, " {$note}")) {
                $text = mb_substr($text, 0, mb_strlen($text) - mb_strlen($note) - 1);
            }
            if ($foreign && AgencyPrivacy::mentionsAny($text, $foreign)) {
                $text = ($e['kind'] ?? '') === 'decided' ? 'El dueño decidió qué hacer con esta pieza.' : 'Nuviora anotó un cambio en este caso.';
            }
            $items[] = ['at' => $e['at'], 'text' => $text . (!empty($e['by']) && !str_contains($text, 'dueño') ? ' (' . ($users[$e['by']] ?? 'alguien') . ')' : '')];
        }
        usort($items, fn ($a, $b) => $a['at'] <=> $b['at']);

        return array_map(fn ($i) => ['when' => $this->when(Carbon::parse($i['at'])), 'text' => $i['text']], $items);
    }

    /**
     * .266 (dueño, 17/12/2026: «las agencias no deben poder ver ningún dato de otra agencia con la que nosotros trabajemos»): de
     * dónde viene una pieza de un traslado, como la lee la agencia en su justificante: el número del traslado, lo que salió y lo
     * que contó ella, sin el almacén de origen. Se arma de nuevo con la línea del traslado: el texto guardado («Traslado #141
     * desde Bodega Agencia: Rapi2: la agencia contó 18 de 20») no se recorta, porque los nombres de las bodegas llevan «:» y el
     * texto está cortado a 160 letras (cortar por el primer «:» dejaría «Rapi2» a la vista).
     */
    public function agencyWhy(CustodyCase $case): string
    {
        $label = "Traslado #{$case->transfer_id}";
        $line = DB::table('inventory_transfer_lines')->where('transfer_id', $case->transfer_id)->where('product_id', $case->product_id)
            ->where(fn ($q) => $case->variant_id ? $q->where('variant_id', $case->variant_id) : $q->whereNull('variant_id'))->first();
        $sent = $line ? (int) $line->quantity : null;
        $got = $line && ($line->counted_quantity ?? null) !== null ? (int) $line->counted_quantity : null;

        return match (true) {
            $case->kind === 'transfer_short' && $sent !== null && $got !== null => "{$label}: la agencia contó {$got} de {$sent}",
            $case->kind === 'transfer_over' && $sent !== null && $got !== null => "{$label}: la agencia contó {$got} y salieron {$sent}",
            $case->kind === 'pickup_short' => "{$label}: faltó cuando el chofer recogió", // .298
            $case->kind === 'transfer_over' && $line === null => "{$label}: la agencia contó {$case->quantity} que no venían en el traslado",
            default => $label,
        };
    }

    /**
     * .266: una línea del historial de una pieza de un traslado, como la lee la agencia: sin el almacén de origen y sin la nota
     * libre del dueño al decidir (respuesta 3 del dueño: «la decisión la sigue viendo»). Lo guardado no cambia.
     */
    private function agencyEventText(CustodyCase $case, array $e): string
    {
        $text = (string) ($e['text'] ?? '');
        $kind = $e['kind'] ?? '';
        if ($kind === 'opened') {
            return $this->agencyWhy($case) . '. ' . $this->pieceLabel((int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null) . ': lo decide el dueño.';
        }
        if ($kind === 'arrived') {
            return (string) preg_replace('/\. Motivo: .*$/su', '.', $text); // «El dueño la confirmó por la agencia…», sin su motivo
        }
        if ($kind !== 'decided' || str_starts_with($text, 'El dueño: tallas cambiadas')) {
            return $text;
        }
        $qty = (int) ($e['qty'] ?? 0);
        $fixed = ['El dueño: apareció, vuelve a la venta.', 'El dueño: pérdida (sale del stock como merma).',
            'El dueño: se le descuenta a la agencia en su cierre.', 'El dueño: queda a nombre del chofer (sale del stock como merma).', 'El dueño: no se suman (se quedan fuera del sistema).', 'El dueño: esperar.'];

        return match (true) {
            ($e['decision'] ?? null) === 'origin' => "El dueño: se quedó en el origen ({$qty}), vuelve a la venta en el almacén de origen.",
            ($e['decision'] ?? null) === 'add' => "El dueño: se suman ({$qty}); salieron de más del almacén de origen y se le restan.",
            (bool) preg_match('/^El dueño: esperar\. Vuelve a preguntarle el \d{1,2}\/\d{1,2} \d{1,2}:\d{2} [ap]\. m\.\./u', $text, $hit) => $hit[0],
            default => collect($fixed)->first(fn ($f) => str_starts_with($text, $f)) ?? 'El dueño decidió qué hacer con esta pieza.',
        };
    }

    /** Una pieza, como la leen las pantallas. */
    public function present(CustodyCase $c): array
    {
        $order = $c->order_id ? Order::with('client:id,first_name')->find($c->order_id, ['id', 'name', 'client_id']) : null;
        $deadline = $c->status === 'extended' ? $c->extended_until : $c->due_at;
        $partner = Receipts::swapPartner($c);

        return [
            'id' => (int) $c->id,
            'kind' => $c->kind,
            // Revisión en pantalla (16/12/2026): la pieza de un cambio por talla está buena y vuelve a la venta al confirmarla; la
            // pantalla de la agencia ya no la llama «la defectuosa del cambio»
            'restocks' => $c->kind === 'exchange' && self::restocksOnArrival($c),
            'order_id' => (int) $c->order_id,
            'order' => $order ? $order->number_label : $this->sourceLabel($c),
            // .204: lo que el dueño puede decidir de esta pieza, y la talla cambiada con la que se puede corregir
            'decisions' => array_map(fn ($d) => ['key' => $d, 'label' => self::decisionLabel($c, $d)], self::decisionsFor($c)),
            'transfer_id' => $c->transfer_id ? (int) $c->transfer_id : null,
            'purchase_id' => $c->purchase_id ? (int) $c->purchase_id : null,
            'swap_with' => $partner ? ['id' => (int) $partner->id, 'size' => $partner->variant_id ? (string) ProductVariant::whereKey($partner->variant_id)->value('title') : 'sin talla',
                'quantity' => $partner->remaining()] : null,
            'client' => (string) ($order?->client?->first_name ?? ''),
            'agency_id' => (int) $c->agency_id,
            // .298: lo que llevaba el chofer no es de la agencia (agency_id vacío): aquí solo dice en qué bodega faltó
            'agency' => (string) (User::whereKey($c->agency_id ?? ($c->driver_id ? self::agencyOf((int) $c->warehouse_id) : null))->value('names') ?? ''),
            // .224: quién tenía la pieza al abrirse (null: «Sin motorizado anotado»). Arreglo de la .232 (.237): con su nombre de hoy
            // («Pedro G.» si la agencia lo corrigió), el mismo que dicen la barra y «Mis motorizados»
            'rider' => $this->riderLabel($c),
            'driver' => $c->driver_id ? (string) (User::whereKey($c->driver_id)->value('names') ?? '') : null, // .298
            'product' => $this->pieceLabel($c->product_id, null),
            'size' => $c->variant_id ? (string) ProductVariant::whereKey($c->variant_id)->value('title') : null,
            'remaining' => $c->remaining(),
            'quantity' => (int) $c->quantity,
            'status' => $c->status,
            'why' => (string) $c->why,
            'left_at' => $c->left_at?->format('Y-m-d H:i:s'),
            'left' => $c->left_at ? $this->near($c->left_at) : null,
            'deadline' => $deadline ? $this->near($deadline) : null,
            'deadline_at' => $deadline?->format('Y-m-d H:i:s'),
            'overdue' => $c->status === 'late' || ($deadline !== null && $deadline->lt(now())),
            'no_reason' => $c->no_reason,
            'no_reason_label' => $c->no_reason ? self::REASONS[$c->no_reason] : null,
            'no_note' => $c->no_note,
            'reminders' => (int) $c->reminders,
            'decision' => $c->decision,
            'value' => round($c->remaining() * (float) $c->unit_cost_usd, 2),
            // .206: lo que se le descuenta a la agencia (al precio de venta), por defecto
            'sale_value' => round(max(1, $c->remaining()) * AgencyCharges::salePrice($c), 2),
            'unit_cost' => $c->unit_cost_usd,
            'confirmed' => $c->confirmed_at ? $this->when($c->confirmed_at) : null,
            // Revisión de la S1 (M5 de la trampa): quién la confirmó y a cuánto de abrirse la tarjeta («confirmó PYP · a los 3 min»)
            'confirmed_by' => $c->confirmed_by ? (string) (User::whereKey($c->confirmed_by)->value('names') ?? '') : null,
            'confirmed_after' => $c->confirmed_at && $c->created_at ? self::after($c->created_at, $c->confirmed_at) : null,
            // Revisión de la S1 (B4 y regresiones 5): cuándo volvió (la novedad), y si se marcó sin la salida
            'opened' => $c->created_at ? $this->near($c->created_at) : null,
            'skipped' => $c->kind === self::HOLD && self::skipped($c),
            'can_undo' => $c->confirmed_at !== null && $c->confirmed_at->gte(now()->subSeconds(self::UNDO_SECONDS)) && empty(collect($c->events ?? [])->last()['no_undo']),
            'owed' => $this->owedInfo($c), // revisión de la .224: lo que el motorizado todavía debe (null si nada)
            // S1: la novedad marcada sin salir a la calle se puede cerrar con «Nunca salió: está en el estante»
            // Revisión de la S1 (M3 de la trampa): solo mientras está «Por confirmar» y antes de su plazo
            'never_left' => self::neverLeftOpen($c),
            // P1S2 (S2): lo decide el dueño (perdida en la calle o llegó dañada: en gris para la agencia), si llegó dañada y si
            // tiene foto (la foto solo la ve el dueño: GET /custody/cases/{id}/photo)
            'owner_decides' => $c->status === 'missing' && in_array($c->kind, self::RIDER_KINDS, true),
            'damaged' => $c->damaged_at !== null,
            // La mala que se lleva el chofer (la agencia la guarda aparte), y lo que dijo él si ya la vio (solo el dueño)
            'for_driver' => BadPieces::on(),
            'waiting_driver' => ($bad = BadPieces::ownerPiece($c)) === null && $c->damaged_at !== null && BadPieces::on(),
            'driver_check' => $bad ? ['said' => $bad->driver_said, 'photo' => $bad->driver_photo !== null, 'piece' => (int) $bad->id,
                'why' => $bad->driver_why, 'answer' => $bad->agency_answer, 'agency_why' => $bad->agency_why] : null,
            'photo' => $c->photo_path !== null,
            'photo_fresh' => $this->hasFreshPhoto($c),
            // Revisión de la P1S2 (trampa 5): la misma foto ya se usó en una pieza de otro pedido (solo el dueño: noMoney la quita)
            'photo_repeated' => $c->photo_path !== null && $this->samePhoto($c) !== null,
        ];
    }

    /**
     * Revisión de la .224: la pieza que el motorizado todavía debe, como la lee «Piezas en la calle» (y «Tu día»): la misma
     * pieza del caso, con lo que debe (owed_qty), su estado («owed»: la agencia no la ha confirmado; «owed_missing»: además
     * falta) y sus decisiones: «Ya la trajo» (POST /custody/owed) mientras la agencia no la confirma; P1S2 (P1), la que falta ya
     * está apartada y tiene las cuatro («Apareció», «Pérdida», «Descontar a la agencia», «Esperar»: POST .../decide con owed).
     */
    public function presentOwed(CustodyCase $c): array
    {
        $missing = $c->owed_state === 'missing';
        $qty = (int) $c->owed_qty;
        $deadline = $this->owedDeadline($c);

        return array_merge($this->present($c), [
            'status' => $missing ? 'owed_missing' : 'owed',
            'remaining' => $qty,
            'quantity' => $qty,
            'deadline' => $deadline ? $this->near($deadline) : null,
            'deadline_at' => $deadline?->format('Y-m-d H:i:s'),
            'overdue' => $missing || ($deadline !== null && $deadline->lt(now())),
            // P1S2 (P1): la que falta ya está apartada: el dueño la decide con las cuatro decisiones (POST .../decide con owed)
            'decisions' => $missing ? array_map(fn ($d) => ['key' => $d, 'label' => self::DECISIONS[$d]], self::OWED_DECISIONS)
                : [['key' => 'owed_brought', 'label' => 'Ya la trajo']],
            'wait_until' => $missing && $c->owed_wait_until !== null && $c->owed_wait_until->gt(now()) ? $this->near($c->owed_wait_until) : null,
            // P1S2 (P1): cuántas se apartaron del estante (solo el dueño: presentOwed no va a la agencia)
            'owed' => ($this->owedInfo($c) ?? []) + ['held' => (int) $c->owed_held],
            'swap_with' => null,
            'value' => round($qty * (float) $c->unit_cost_usd, 2),
            'sale_value' => round(max(1, $qty) * AgencyCharges::salePrice($c), 2),
            'confirmed' => null,
            'can_undo' => false,
        ]);
    }

    /** Revisión de la .224: la marca de lo que el motorizado todavía debe, en palabras (null si el caso no la tiene). */
    private function owedInfo(CustodyCase $c): ?array
    {
        if ((int) $c->owed_qty <= 0 || $c->owed_state === null) {
            return null;
        }
        $who = $this->riderLabel($c) ?? 'el motorizado'; // revisión del arreglo de la .232 (.237; hallazgo 3): su nombre de hoy
        $qty = (int) $c->owed_qty;
        // Segunda revisión de la .224: si se cerró una pieza que estaba en «Falta», el historial lo dice (y por qué faltaba)
        $wasMissing = $c->owed_missing_at !== null && $c->owed_note ? " (estaba en «Falta»: {$c->owed_note})" : '';
        $text = match ($c->owed_state) {
            'open' => "El pedido volvió a usar esta pieza el {$this->when($c->owed_at)} sin que la agencia confirmara que {$who} la trajo."
                . ($c->owed_note ? " {$c->owed_note}." : ''),
            // Revisión de la P1S2: lo apartado, en palabras (antes decía «el sistema la cuenta en la bodega»)
            'missing' => "{$c->owed_note}: {$who} todavía tiene la suya. " . ($qty > 1 ? "Faltan {$qty} piezas" : 'Falta una pieza')
                . (!self::p1s2Ready() ? ' y el sistema la cuenta en la bodega.' : match (true) {
                    (int) $c->owed_held >= $qty => ': ya está apartada del estante (no se vende).',
                    $c->owed_held_at !== null && collect($c->events ?? [])->contains('kind', 'owed_short_counted') => ': un conteo posterior ya contó el estante.',
                    (int) $c->owed_held > 0 => ": se apartaron {$c->owed_held}; el resto se aparta cuando entre.",
                    $c->owed_held_at !== null => ': no había en el estante para apartar; se aparta cuando entre.',
                    default => ': se aparta del estante en los próximos minutos.',
                }),
            default => match ($c->owed_closed_how) {
                'brought' => "La agencia confirmó que {$who} la trajo ({$this->when($c->owed_closed_at)}){$wasMissing}.",
                'same_rider' => "Volvió a salir con {$who}: era la misma pieza ({$this->when($c->owed_closed_at)}).",
                'owner' => "El dueño confirmó que {$who} la trajo ({$this->when($c->owed_closed_at)}){$wasMissing}.",
                // P1S2 (P1): lo que decidió el dueño de una pieza en «Falta»
                'found' => "El dueño decidió «Apareció»: {$who} la trajo ({$this->when($c->owed_closed_at)}){$wasMissing}.",
                'lost' => "El dueño la dio por perdida: salió del stock como merma ({$this->when($c->owed_closed_at)}){$wasMissing}.",
                'charged' => "El dueño se la descontó a la agencia, al precio de venta ({$this->when($c->owed_closed_at)}){$wasMissing}.",
                // Revisión de la S1 (M3): el pedido volvió otra vez con esta pieza: sigue en su tarjeta nueva (una sola pieza)
                'merged' => "El pedido volvió otra vez con esta pieza ({$this->when($c->owed_closed_at)}): sigue en la tarjeta nueva de este pedido.",
                default => null,
            },
        };

        return [
            'state' => $c->owed_state,
            'qty' => (int) $c->owed_qty,
            'since' => $c->owed_at ? $this->near($c->owed_at) : null,
            'note' => $c->owed_note,
            'other_rider' => $c->owed_rider,
            'closed_how' => $c->owed_closed_how,
            'text' => $text,
        ];
    }

    // ── Piezas sueltas ────────────────────────────────────────────────────────────────────────────────────────────

    /** Lo que está con los motorizados ahora: los pedidos de agencia en la calle con su pieza apartada. */
    private function streetPieces(?int $agencyId): array
    {
        $st = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('description', 'id');
        $orders = Order::whereIn('status_id', $st->keys()->all())->whereNotNull('agency_id')
            ->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))->get(); // .224: también el motorizado anotado
        if ($orders->isEmpty()) {
            return [];
        }
        $after = collect(app(HoldRelease::class)->streetOverdue())->pluck('id')->flip();
        $entered = DB::table('order_tracking_comprehensive_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->whereIn('l.order_id', $orders->pluck('id')->all())->whereColumn('l.to_status_id', 'o.status_id')
            ->groupBy('l.order_id')->selectRaw('l.order_id, MAX(l.created_at) AS at')->pluck('at', 'l.order_id');
        $names = User::whereIn('id', $orders->pluck('agency_id')->unique()->all())->pluck('names', 'id');
        $out = [];
        foreach ($orders as $order) {
            $held = app(OrderStock::class)->held($order)->filter(fn ($h) => $h['quantity'] > 0);
            $since = Carbon::parse($entered[$order->id] ?? $order->updated_at ?? now());
            $out[] = [
                'order_id' => (int) $order->id,
                'order' => $order->number_label,
                'agency' => (string) ($names[$order->agency_id] ?? ''),
                'rider' => $this->orderRiderLabel($order), // .224; arreglo de la .232 (.237): su nombre de hoy
                'status' => (string) $st[$order->status_id],
                'pieces' => (int) $held->sum('quantity'),
                'products' => $held->map(fn ($h) => $this->pieceLabel($h['product_id'], $h['variant_id']) . ($h['quantity'] > 1 ? " ×{$h['quantity']}" : ''))->implode(', '),
                'since' => $this->when($since),
                'since_at' => $since->format('Y-m-d H:i:s'),
                'after_close' => isset($after[$order->id]),
            ];
        }
        usort($out, fn ($a, $b) => $a['since_at'] <=> $b['since_at']);

        return $out;
    }

    private function worksNow(User $agency, Carbon $now): bool
    {
        if (Holidays::isHoliday($now)) {
            return false; // n8n-6: un feriado no se le recuerda nada a la agencia (no trabaja nadie)
        }
        $schedule = WorkingHours::weekSchedule($agency);
        if ($schedule === null) {
            return WorkingHours::inHours($now, self::REMIND_HOURS[0], self::REMIND_HOURS[1]);
        }
        $hours = $schedule[$now->dayOfWeekIso] ?? null;

        return $hours !== null && WorkingHours::inHours($now, $hours[0], $hours[1]);
    }

    private function notify(int $agencyId, string $title, string $message): void
    {
        try {
            User::find($agencyId)?->notify(new CustodyReminderNotification($title, $message));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function list(Collection $cases): string
    {
        $names = Order::whereIn('id', $cases->pluck('order_id')->all())->pluck('name', 'id');
        $parts = $cases->take(5)->map(fn (CustodyCase $c) => '#' . ltrim((string) ($names[$c->order_id] ?? $c->order_id), '#')
            . ' ' . $this->pieceLabel($c->product_id, $c->variant_id));

        return $parts->implode(', ') . ($cases->count() > 5 ? ' y ' . ($cases->count() - 5) . ' más' : '');
    }

    private function event(CustodyCase $case, string $kind, string $text, ?int $by = null, array $extra = []): void
    {
        $events = $case->events ?? [];
        $events[] = ['at' => now()->format('Y-m-d H:i:s'), 'by' => $by, 'kind' => $kind, 'text' => $text] + $extra;
        $case->events = $events;
    }

    /** De dónde viene la pieza: "pedido #1234", "Traslado #45" o "Compra #12". */
    public function sourceLabel(CustodyCase $case): string
    {
        return match (true) {
            (bool) $case->transfer_id => "Traslado #{$case->transfer_id}",
            (bool) $case->purchase_id => "Compra #{$case->purchase_id}",
            (bool) $case->count_id => "Conteo #{$case->count_id}",
            default => 'pedido ' . (Order::find($case->order_id)?->number_label ?? "#{$case->order_id}"),
        };
    }

    /** "Comprimax (talla M)". Pública desde la .224 (la barra de la agencia, Inventory\RiderDebts). */
    public function pieceLabel(int $productId, ?int $variantId): string
    {
        $p = DB::table('products')->where('id', $productId)->first(['title', 'showable_name']);
        $name = trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$productId}")));
        $size = $variantId ? ProductVariant::whereKey($variantId)->value('title') : null;

        return $name . ($size ? " (talla {$size})" : '');
    }

    private function unitCost(int $productId): ?float
    {
        try {
            return PurchaseCost::for([$productId])->at($productId, now()->toDateString());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** "hoy 3:20 p. m.", "ayer…", "mañana…" o "05/12 3:20 p. m." (hora de Venezuela): lo que se lee de un vistazo. Pública desde la .224. */
    public function near(Carbon $at): string
    {
        $at = $at->copy()->setTimezone(config('app.timezone'));
        $time = $at->format('g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');

        return match (true) {
            $at->isToday() => "hoy {$time}",
            $at->isYesterday() => "ayer {$time}",
            $at->isTomorrow() => "mañana {$time}",
            default => $at->format('d/m') . " {$time}",
        };
    }

    /** Revisión de la S1: «3 min», «2 h 10 min», «1 día»: cuánto pasó entre dos momentos. */
    public static function after(Carbon $from, Carbon $to): string
    {
        $m = max(0, (int) floor($from->diffInMinutes($to, true)));

        return match (true) {
            $m < 60 => "{$m} min",
            $m < 1440 => intdiv($m, 60) . ' h' . ($m % 60 ? ' ' . ($m % 60) . ' min' : ''),
            default => ($d = intdiv($m, 1440)) . ($d === 1 ? ' día' : ' días'),
        };
    }

    /** "05/12 3:20 p. m." (hora de Venezuela). */
    private function when(?Carbon $at): string
    {
        if (!$at) {
            return '';
        }
        $at = $at->copy()->setTimezone(config('app.timezone'));

        return $at->format('d/m g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');
    }

    private function money(float $usd): string
    {
        return '$' . number_format($usd, 2, ',', '.');
    }
}

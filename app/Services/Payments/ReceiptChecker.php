<?php

namespace App\Services\Payments;

use App\Models\CompanyAccount;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\ReceiptCheck;
use App\Services\Storefront\PrepaidState;
use App\Services\Storefront\StorefrontOrders;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Compara lo que la IA leyó de cada comprobante con los pagos de la orden y con las cuentas de la empresa
 * (Fran, 2026-10-03). La IA solo lee; aquí se decide:
 * - El tipo de comprobante tiene que coincidir con el método registrado (billetes = efectivo, capture de banco
 *   en bolívares = pago móvil, etc.).
 * - Un pago digital tiene que ir a la cuenta de la empresa (teléfono, cédula, número de cuenta o correo).
 * - Los comprobantes de un método tienen que sumar lo registrado (los bolívares, con la tasa del pago), con la regla
 *   del monto del documento de Fran del 2026-10-06 (amountVerdict). La venta y lo recibido se guardan en la orden.
 *   .244 (dinero-5): un pago en bolívares sin tasa no se puede comparar; queda «Revisar» con «No se pudo comparar el
 *   monto» (AMOUNT_UNKNOWN), que en «enforce» frena la entrega hasta que administración lo apruebe.
 * - Un pago no puede servir para dos órdenes. El duplicado lo decide el código, por capas (pedido de Fran del
 *   2026-10-09, después de un falso positivo): el mismo archivo exacto (SHA-256) o el mismo pago (referencia, monto,
 *   fecha y, en bolívares, banco) bloquean; si la referencia coincide pero algún dato no se puede comparar, o la imagen
 *   se parece mucho a otra y no hay referencia con qué comparar, es "Posible duplicado — requiere revisión" (desde el
 *   2026-10-17 tampoco deja entregar hasta que administración lo apruebe: "por nada del mundo"). La misma referencia
 *   con otro monto, otra fecha u otro banco es otro pago. Queda el motivo (duplicate_reason).
 * Si no cuadra el monto o el destino, la IA lee otra vez esos datos dígito por dígito (needsReread) y vale la
 * lectura que cuadre: leyó "3.705" donde decía 33.705. Si las dos dicen lo mismo, el pago no cuadra de verdad.
 * En modo "enforce" no se entrega la orden si algo de esto falla, si el monto queda en duda, si la imagen no se ve bien
 * o si el pago puede estar en otra orden (deliveryBlockMessage).
 * `.223`: el pago por adelantado del formulario de la tienda con una tasa que se aleja más de 5 % de la Binance del sistema
 * (PrepaidState::rateHold) lleva el aviso 'store_rate' en todos sus comprobantes leídos: queda en "Revisar" (y en "Por
 * aprobar") y el "ya confirmamos tu pago" espera a que se apruebe. No hace releer a la IA.
 *
 * `.234` (dueño, 14/12/2026 y 15/12/2026):
 * - La tasa rara frena «Entregado» en los tres modos hasta que el Admin apruebe el pago («Que no se entregue sin mi
 *   aprobación»; «Solo yo… soy el único que tiene ese poder»): PrepaidState::deliveryHold, antes del corte del modo.
 * - El modo lo elige el ajuste ReceiptMode (manda sobre el .env; al publicar queda en «enforce», P3).
 * - En pago móvil, la cédula de la empresa con otro teléfono (o al revés) frena hasta que administración lo apruebe (dinero-7).
 * - blocksDelivery (qué frena, para «Por aprobar» y «Tu día»), stuck (un «Revisando» atascado), adminOnlyDelete (el «No
 *   cuadra» y la copia de otro pago solo los borra el Admin), adminOnlyApproval (el pago a otra cuenta y el de la tasa rara solo
 *   los aprueba el Admin, P1 y P4) y verdictText (lo que dijo la IA, para el rastro al borrar).
 */
class ReceiptChecker
{
    public const METHOD_KIND = [
        'PAGOMOVIL' => 'pago_movil',
        'TRANSFERENCIA_BANCARIA_BOLIVARES' => 'transferencia',
        'BINANCE' => 'binance',
        'ZINLI' => 'zinli',
        'ZELLE' => 'zelle',
        'PAYPAL' => 'paypal',
        'DOLARES_EFECTIVO' => 'efectivo',
        'BOLIVARES_EFECTIVO' => 'efectivo',
        'EUROS_EFECTIVO' => 'efectivo',
    ];

    public const KIND_LABEL = [
        'pago_movil' => 'pago móvil', 'transferencia' => 'transferencia', 'binance' => 'Binance', 'zinli' => 'Zinli',
        'zelle' => 'Zelle', 'paypal' => 'PayPal', 'efectivo' => 'efectivo', 'otro' => 'otra cosa', 'ilegible' => 'ilegible',
    ];

    private const METHOD_LABEL = [
        'PAGOMOVIL' => 'pago móvil', 'TRANSFERENCIA_BANCARIA_BOLIVARES' => 'transferencia', 'BINANCE' => 'Binance',
        'ZINLI' => 'Zinli', 'ZELLE' => 'Zelle', 'PAYPAL' => 'PayPal', 'DOLARES_EFECTIVO' => 'dólares en efectivo',
        'BOLIVARES_EFECTIVO' => 'bolívares en efectivo', 'EUROS_EFECTIVO' => 'euros en efectivo',
    ];

    /** Efectivo sin validar (paso 1): el nombre de cada método como lo muestra el panel (PaymentMethod.tsx), para la nota «antes/ahora». */
    public const PAYMENT_LABEL = [
        'DOLARES_EFECTIVO' => 'Dólares efectivo', 'BOLIVARES_EFECTIVO' => 'Bolívares efectivo', 'EUROS_EFECTIVO' => 'Euros efectivo',
        'PAGOMOVIL' => 'Pago móvil', 'TRANSFERENCIA_BANCARIA_BOLIVARES' => 'Transferencia en bolívares', 'ZINLI' => 'Zinli', 'ZELLE' => 'Zelle',
        'BINANCE' => 'Binance', 'PAYPAL' => 'PayPal',
    ];

    /**
     * Efectivo sin validar (paso 1): la acción del historial (`order_activity_logs`) de cada cambio de pagos («antes/ahora»). Su
     * hora es «el último cambio de pagos» de la foto nueva (lastPaymentChange).
     */
    public const PAYMENTS_CHANGED = 'payments_changed';

    /** Los que se pagan en bolívares: el monto del comprobante se compara con el pago × su tasa. */
    private const VES_KINDS = ['pago_movil', 'transferencia'];

    /** Pagar de más hasta un 5 % es válido; más que eso, válido con advertencia (ver amountVerdict). */
    private const OVER_PERCENT = 5;

    private const MAX_AGE_DAYS = 3;

    /** Lo que se antepone a una falla de monto o destino cuando la IA dice que no ve bien la imagen (ver evaluate). */
    private const DOUBTFUL_READING = 'Lectura dudosa (la imagen no se ve del todo bien): ';

    /**
     * `.234` (dinero-7): el aviso de un dato del destino igual al de la empresa y el otro distinto (compareDestination). En
     * pago móvil frena la entrega (blockingDoubt); se busca por el texto, como DOUBTFUL_READING, así frenan también las
     * revisiones ya guardadas.
     */
    private const MIXED_DESTINATION = 'Revisa la foto: ';

    /**
     * .244 (dinero-5): el código del aviso «No se pudo comparar el monto» (un pago en bolívares sin tasa). Es una duda del
     * monto: frena la entrega en «enforce» (blockingDoubt), pero no pide otra lectura a la IA (needsReread solo mira 'amount').
     */
    public const AMOUNT_UNKNOWN = 'amount_unknown';

    /** `.234` (P4): lo que dice un «No cuadra» porque el pago no fue a ninguna cuenta de la empresa (compareDestination). */
    private const OTHER_ACCOUNT = 'no fue a la cuenta de la empresa';

    /** `.234` (dinero-2): un «Revisando» de la fila de siempre está atascado a los 5 minutos… */
    public const STUCK_MINUTES = 5;

    /** …«El lector de comprobantes no está corriendo» sale a los 10… */
    public const READER_ALERT_MINUTES = 10;

    /** …y uno de la fila de «Revisar otra vez» (AnalyzePaymentReceipt::RETRY_QUEUE) está atascado a los 30. */
    public const RETRY_LINE_MINUTES = 30;

    /** Un comprobante recién subido que todavía se lee: «Intenta de nuevo en unos segundos». */
    private const FRESH_MINUTES = 3;
    private const STILL_READING = 'Todavía se está revisando el comprobante. Intenta de nuevo en unos segundos.';

    /** Con dos lecturas de un dato de destino vale la mejor (que una coincida exacto con la empresa no es casualidad). */
    private const GRADE_RANK = ['different' => 0, 'unknown' => 1, 'near' => 2, 'exact' => 3];

    /**
     * La regla del monto del documento de Fran (Módulo 1, 2026-10-06):
     * - §5: en bolívares el mínimo es el monto esperado sin los decimales (33.550,71 → 33.550,00).
     * - §6: en otras monedas los decimales cuentan (32,57 USD → 32,56 no alcanza).
     * - §7 y §8: hasta un 5 % más es válido; más que eso, válido con advertencia (no se rechaza).
     * Se compara en céntimos para no depender de los decimales de un float.
     * @return 'short'|'ok'|'over'
     */
    public static function amountVerdict(float $expected, float $got, bool $ves): string
    {
        $expectedCents = (int) round($expected * 100);
        $gotCents = (int) round($got * 100);
        $minCents = $ves ? intdiv($expectedCents, 100) * 100 : $expectedCents;
        if ($gotCents < $minCents) {
            return 'short';
        }

        return $gotCents * 100 <= $expectedCents * (100 + self::OVER_PERCENT) ? 'ok' : 'over';
    }

    /**
     * Efectivo sin validar, regla 106 (dueño, 17/12/2026: «solo los pedidos que sean en dólares en efectivo o en bolívares en
     * efectivo, no me pida la validación del comprobante… sí debe pedir comprobante»): los métodos de un pedido «solo en
     * efectivo». Los «Euros efectivo» también, pero solo en un pedido con agencia (dueño, 23/12/2026): ahí cuentan en lo que ella
     * debe. Los que cobra un repartidor propio todavía no se le cuentan a nadie, así que su foto se sigue validando.
     */
    public const CASH_NO_APPROVAL = ['DOLARES_EFECTIVO', 'BOLIVARES_EFECTIVO'];
    private const EUROS = 'EUROS_EFECTIVO';

    /** Dueño, 28/12/2026 (la foto del efectivo, de la moneda anotada): el método de cada moneda que ve la IA, y su nombre. */
    private const CASH_CURRENCY = ['USD' => 'DOLARES_EFECTIVO', 'VES' => 'BOLIVARES_EFECTIVO', 'EUR' => self::EUROS];
    private const CURRENCY_NAME = ['DOLARES_EFECTIVO' => 'dólares', 'BOLIVARES_EFECTIVO' => 'bolívares', self::EUROS => 'euros'];

    /**
     * Regla 106: el pedido está pagado solo en efectivo (al menos un pago y ninguno de otro método, escrito exacto): dólares,
     * bolívares y, si lo lleva una agencia, euros. Se mira SIEMPRE con los pagos de la base en este momento y nunca se guarda (ni como aprobación, ni como
     * estado del comprobante): si alguien pone «efectivo» un momento, sube una foto cualquiera y después cambia a pago móvil,
     * la foto vuelve a revisarse y a frenar como siempre. La misma regla, en una consulta: whereNotCashOnly (una prueba las
     * compara). $loaded: usar los pagos ya cargados con el pedido (la cola los carga en la misma consulta; sin eso, una consulta
     * por comprobante); si no están cargados, se leen. Un pedido que no está guardado no tiene pagos guardados.
     */
    public static function cashOnly(Order $order, bool $loaded = false): bool
    {
        $methods = match (true) {
            $loaded && $order->relationLoaded('payments') => $order->payments->pluck('method'),
            $order->exists => $order->payments()->pluck('method'),
            default => collect(),
        };

        $cash = $order->agency_id !== null ? [...self::CASH_NO_APPROVAL, self::EUROS] : self::CASH_NO_APPROVAL;

        return $methods->isNotEmpty() && $methods->every(fn ($m) => in_array($m, $cash, true));
    }

    /**
     * Regla 106 dentro de una consulta de pedidos (la cola de «Por aprobar», que no puede llamar a cashOnly): deja los que NO
     * son solo en efectivo (sin pagos, o con algún pago de otro método). En MySQL la columna no distingue mayúsculas: se
     * compara exacto (CAST(… AS BINARY): el «BINARY columna» está obsoleto desde MySQL 8.0.27 y da un aviso), como in_array(…, true).
     */
    public static function whereNotCashOnly(Builder $orders): Builder
    {
        $method = in_array($orders->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'CAST(order_payments.method AS BINARY)' : 'order_payments.method';

        return $orders->where(fn ($q) => $q->whereDoesntHave('payments')
            ->orWhereHas('payments', fn ($p) => $p->whereRaw(
                "(order_payments.method IS NULL OR ({$method} NOT IN (?, ?) AND ({$method} <> ? OR orders.agency_id IS NULL)))",
                [...self::CASH_NO_APPROVAL, self::EUROS],
            )));
    }

    /**
     * Regla 106 (revisión): cuándo fue el último cambio de pagos del pedido: la última nota «antes/ahora» (PAYMENTS_CHANGED); si
     * los pagos se guardaron antes de esta versión y no hay nota, la hora de los pagos (la más nueva). No se usa siempre la hora
     * de los pagos porque «Guardar Pagos» los borra y los vuelve a crear aunque sean los mismos.
     */
    public static function lastPaymentChange(Order $order): ?Carbon
    {
        $at = OrderActivityLog::where('order_id', $order->id)->where('action', self::PAYMENTS_CHANGED)->max('created_at')
            ?? $order->payments()->max('created_at');

        return $at ? Carbon::parse($at) : null;
    }

    /**
     * Regla 106 (revisión; truco 23): en un pedido solo en efectivo, la foto del cobro tiene que ser nueva: al menos un
     * comprobante subido después del último cambio de pagos, sin contar las fotos del reenvío del formulario. Así la sube la
     * agencia al entregar y no sirve una foto vieja del pedido (la de la vendedora o el capture del pago adelantado).
     */
    public static function hasFreshReceipt(Order $order): bool
    {
        return self::freshReceipts($order)->exists();
    }

    /** Las fotos nuevas del pedido (ver hasFreshReceipt): solo esas cuentan para entregar un pedido solo en efectivo. */
    private static function freshReceipts(Order $order): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        $receipts = $order->paymentReceipts()->whereNotIn('id', StorefrontOrders::resentReceiptIds($order));
        // (revisión) la nota del último cambio guarda el último comprobante que tenía el pedido: la foto nueva es una posterior
        // (por número, no por hora: una subida en el mismo segundo, pero antes del cambio, no cuenta)
        $last = OrderActivityLog::where('order_id', $order->id)->where('action', self::PAYMENTS_CHANGED)->orderByDesc('id')->first();
        if ($last && array_key_exists('last_receipt_id', (array) $last->properties)) {
            return $receipts->where('id', '>', (int) $last->properties['last_receipt_id']);
        }
        // sin esa nota (pagos guardados antes de esta versión), por hora: estrictamente después (la del mismo segundo no cuenta)
        $since = self::lastPaymentChange($order);

        return $receipts->when($since, fn ($q) => $q->where('created_at', '>', $since));
    }

    /**
     * Dueño, 28/12/2026: el último comprobante que ya no cuenta como foto nueva, para la nota de un cambio de pagos (`last_receipt_id`).
     * Lo normal: el último que tiene el pedido (hace falta otra foto). La excepción: si solo se corrigió la moneda del efectivo, por
     * el mismo monto, queda una sola moneda y una foto que ya era nueva la muestra con seguridad, esa foto sigue valiendo y no se le
     * pide otra a la agencia. $before: los pagos de antes, con su hora (los de la base ya son los nuevos).
     */
    public static function lastReceiptAtChange(Order $order, Collection $before, Collection $after): int
    {
        $max = (int) $order->paymentReceipts()->max('id');
        $amounts = fn (Collection $list) => $list->map(fn ($p) => number_format((float) data_get($p, 'amount'), 2, '.', ''))->sort()->values()->all();
        $methods = $after->map(fn ($p) => data_get($p, 'method'));
        if (!self::allCash($before->map(fn ($p) => data_get($p, 'method'))) || !self::allCash($methods) || $methods->unique()->count() > 1 || $amounts($before) !== $amounts($after)) {
            return $max;
        }
        $last = OrderActivityLog::where('order_id', $order->id)->where('action', self::PAYMENTS_CHANGED)->orderByDesc('id')->first();
        $since = $last?->created_at ?? $before->max('created_at');
        $limit = $last && array_key_exists('last_receipt_id', (array) $last->properties) ? (int) $last->properties['last_receipt_id']
            : ($since ? (int) $order->paymentReceipts()->where('created_at', '<=', $since)->max('id') : $max);
        $good = $order->paymentReceipts()->whereNotIn('id', StorefrontOrders::resentReceiptIds($order))->where('id', '>', $limit)->with('check')->get()
            ->contains(fn ($r) => $r->check && self::sureOfCurrency($r->check) && $methods->contains(self::CASH_CURRENCY[$r->check->currency]));

        return $good ? $limit : $max;
    }

    // --- La foto del efectivo, de la moneda anotada (dueño, 28/12/2026) ---

    /** Todos los pagos son en efectivo (al menos uno), en la moneda que sea. */
    private static function allCash(Collection $methods): bool
    {
        return $methods->isNotEmpty() && $methods->every(fn ($m) => in_array($m, self::CASH_CURRENCY, true));
    }

    /** La IA vio billetes y está segura de lo que ve. */
    private static function sureOfCurrency(ReceiptCheck $check): bool
    {
        return $check->kind === 'efectivo' && isset(self::CASH_CURRENCY[$check->currency]) && ($check->extracted['confianza'] ?? null) === 'alta';
    }

    /**
     * Las fotos que frenan un pedido solo en efectivo por ser de otra moneda (dueño, 28/12/2026). Con los pagos de ahora y las fotos
     * nuevas; de lo guardado solo se usa lo que leyó la IA, no el estado. Solo lo claro: ninguna si hay una foto nueva de la moneda
     * anotada (aunque no se vea perfecta) o una aprobada a mano, ni si alguna no se pudo leer (IA apagada, caída o atrasada).
     */
    public static function wrongCurrency(Order $order): Collection
    {
        if ($order->is_return || $order->is_exchange || $order->courier_shipment) {
            return collect();
        }
        $methods = $order->payments()->pluck('method');

        return self::allCash($methods) ? self::wrongAmong(self::cashPhotos($order), $methods) : collect();
    }

    /**
     * Las fotos que se comparan: las nuevas; en los euros de un repartidor propio (no es cashOnly: «Entregado» no le exige una foto
     * nueva), todas. Una encomienda no se compara: ya no se paga en efectivo, y las viejas salen como antes (no se les puede corregir).
     */
    private static function cashPhotos(Order $order): Collection
    {
        return (self::cashOnly($order) ? self::freshReceipts($order) : $order->paymentReceipts())->with('check')->get();
    }

    private static function wrongAmong(Collection $receipts, Collection $methods): Collection
    {
        $checks = $receipts->pluck('check');
        if (self::goodPhoto($checks->filter(), $methods) || $checks->contains(fn ($c) => !$c || $c->kind === null)) {
            return collect();
        }

        return $checks->filter(fn ($c) => self::sureOfCurrency($c))->values();
    }

    /** Alguna es de una moneda anotada, o la aprobó administración. */
    private static function goodPhoto(Collection $checks, Collection $methods): bool
    {
        return $checks->contains(fn ($c) => $c->isApproved()
            || ($c->kind === 'efectivo' && $methods->contains(self::CASH_CURRENCY[$c->currency] ?? '-')));
    }

    /** Por qué no se entrega un pedido solo en efectivo: la foto es de otra moneda, o todavía se está leyendo (como mucho 3 minutos). */
    private static function cashBlockMessage(Order $order, ?string $role): ?string
    {
        if (self::mode() !== 'enforce' || $order->courier_shipment || $order->status?->description === 'Entregado') {
            return null;
        }
        $methods = $order->payments()->pluck('method');
        if (!self::allCash($methods)) {
            return null;
        }
        $receipts = self::cashPhotos($order);
        $checks = $receipts->pluck('check')->filter();
        if (self::goodPhoto($checks, $methods)) {
            return null;
        }
        if ($checks->contains(fn ($c) => self::justUploaded($c))) {
            return self::STILL_READING;
        }
        $wrong = self::wrongAmong($receipts, $methods)->first();
        if (!$wrong) {
            return null;
        }
        $seen = self::CURRENCY_NAME[self::CASH_CURRENCY[$wrong->currency]];

        // ya subieron otra después, pero la IA no ve de qué moneda es
        if ($checks->contains(fn ($c) => $c->id > $wrong->id && !self::sureOfCurrency($c))) {
            return "Hay una foto de {$seen} y en la otra no se ve bien de qué moneda es. " . ($role === 'Repartidor'
                ? 'Sube una más clara o pide a administración que apruebe la primera.'
                : "Borra la de {$seen}, sube una más clara o pide a administración que la apruebe.");
        }

        return "La foto es de {$seen} y el pago dice " . $methods->unique()->map(fn ($m) => self::CURRENCY_NAME[$m])->implode(' y ') . '. ' . match (true) {
            $role === 'Vendedor' => "Si el cliente pagó en {$seen}, corrige el pago: con el mismo monto, vale la misma foto. Si no, pide la foto correcta.",
            $role === null, in_array($role, ['Admin', 'Gerente', 'Master'], true) => 'Corrige el pago, pide la foto correcta o, si la foto está bien, apruébala.',
            default => 'Sube la foto correcta o pídele a la vendedora que corrija el pago. Si la foto está bien, pide a administración que la apruebe.',
        };
    }

    private static function justUploaded(ReceiptCheck $check): bool
    {
        return $check->status === ReceiptCheck::PENDING && !$check->isApproved() && $check->created_at > now()->subMinutes(self::FRESH_MINUTES);
    }

    /**
     * Efectivo sin validar (paso 1, dueño 17/12/2026): los pagos como «MÉTODO:monto», ordenados. Es la huella para saber si un
     * «Guardar Pagos» cambió el método o el monto (como ChangeRules::signature): volver a guardar los mismos no cambia nada.
     * Sirve para filas de la base y para lo que llega en la petición (arreglos con method y amount).
     */
    public static function paymentLines(iterable $payments): array
    {
        return collect($payments)->map(fn ($p) => data_get($p, 'method') . ':' . number_format((float) data_get($p, 'amount'), 2, '.', ''))
            ->sort()->values()->all();
    }

    /** Los pagos en palabras, para la nota «antes/ahora»: «Dólares efectivo $40,00 + Euros efectivo €10,00» (o «sin pagos»). */
    public static function paymentsText(iterable $payments): string
    {
        $parts = collect($payments)->map(fn ($p) => (self::PAYMENT_LABEL[data_get($p, 'method')] ?? (string) data_get($p, 'method'))
            . (data_get($p, 'method') === self::EUROS ? ' €' : ' $') . number_format((float) data_get($p, 'amount'), 2, ',', '.'))->all();

        return $parts ? implode(' + ', $parts) : 'sin pagos';
    }

    /** `.234` (P3): lo elige el ajuste de ReceiptMode (si no hay, el .env); sin la clave de OpenAI, siempre «off». */
    public static function mode(): string
    {
        $mode = ReceiptMode::configured();

        return in_array($mode, ['observe', 'enforce'], true) && config('services.openai.key') ? $mode : 'off';
    }

    /** Guarda lo que leyó la IA y vuelve a revisar toda la orden. */
    public function record(ReceiptCheck $check, array $result): void
    {
        $d = $result['data'];
        $reference = preg_replace('/\D/', '', (string) ($d['referencia'] ?? ''));
        $check->fill([
            'kind' => $d['tipo'],
            'extracted' => $d,
            'reference' => strlen($reference) >= 6 ? $reference : null,
            // De una foto de billetes no se toma el total: la IA los cuenta mal (2026-10-06, ver checkCash)
            'amount' => $d['tipo'] === 'efectivo' ? null : ($d['monto'] ?? null),
            'currency' => $d['tipo'] === 'efectivo' ? ($d['efectivo_moneda'] ?? null) : ($d['moneda'] ?? null),
            'model' => $result['model'] ?? null,
            'response_id' => $result['response_id'] ?? null,
            'input_tokens' => $result['input_tokens'] ?? null,
            'output_tokens' => $result['output_tokens'] ?? null,
            'error' => null,
        ])->save();

        $this->evaluateOrder($check->order);
    }

    /**
     * Si conviene leer otra vez el comprobante, dígito por dígito: no cuadró el monto, o el destino de un pago en
     * bolívares, y todavía no se releyó. Pasar la revisión recién leída de la BD.
     */
    public function needsReread(ReceiptCheck $check): bool
    {
        if (in_array($check->kind, ['efectivo', 'otro', 'ilegible', null], true) || isset($check->extracted['relectura'])) {
            return false;
        }
        $codes = array_column($check->issues ?? [], 'code');

        return array_intersect(['amount', 'overpaid'], $codes) || (in_array('destination', $codes, true) && in_array($check->kind, self::VES_KINDS, true));
    }

    /** Guarda la segunda lectura junto a la primera y vuelve a revisar toda la orden. */
    public function recordReread(ReceiptCheck $check, array $reread): void
    {
        $extracted = $check->extracted ?? [];
        $extracted['relectura'] = Arr::only($reread, ['monto', 'monto_tal_cual', 'monto_digitos', 'telefono', 'cedula', 'cuenta']);
        $check->forceFill([
            'extracted' => $extracted,
            'input_tokens' => (int) $check->input_tokens + (int) ($reread['input_tokens'] ?? 0),
            'output_tokens' => (int) $check->output_tokens + (int) ($reread['output_tokens'] ?? 0),
        ])->save();

        $this->evaluateOrder($check->order);
    }

    /**
     * Si conviene leer el comprobante otra vez con el modelo de respaldo (Fran, 2026-10-09: "Luna → Sol → revisión
     * manual"): baja confianza, referencia o monto que no se leen, o dos lecturas del monto que se contradicen. Una sola
     * vez por comprobante. Pasar la revisión recién leída de la BD.
     */
    public function needsEscalation(ReceiptCheck $check): bool
    {
        $d = $check->extracted ?? [];
        if (!ReceiptReader::fallbackModel() || isset($d['escalado']) || in_array($check->kind, ['efectivo', 'otro', null], true)) {
            return false;
        }
        if ($check->kind === 'ilegible' || ($d['confianza'] ?? 'alta') !== 'alta') {
            return true;
        }
        foreach (['monto', 'referencia'] as $field) {
            if (($d['confianza_campos'][$field] ?? 'alta') !== 'alta') {
                return true;
            }
        }
        if (empty($d['referencia']) || ($d['monto'] ?? null) === null) {
            return true;
        }
        // Las dos lecturas del monto dicen cosas distintas y ninguna cuadra con el pago
        $reread = $d['relectura']['monto'] ?? null;

        return $reread !== null && round((float) $reread, 2) !== round((float) $d['monto'], 2)
            && in_array('amount', array_column($check->issues ?? [], 'code'), true);
    }

    /** Guarda la lectura del modelo de respaldo en lugar de la primera (que queda guardada) y revisa la orden. */
    public function recordEscalation(ReceiptCheck $check, array $result): void
    {
        $first = $check->extracted ?? [];
        $result['data']['escalado'] = [
            'modelo' => $result['model'] ?? ReceiptReader::fallbackModel(),
            'primera_lectura' => Arr::except($first, ['escalado']) + ['modelo' => $check->model],
        ];
        $result['input_tokens'] = (int) $check->input_tokens + (int) ($result['input_tokens'] ?? 0);
        $result['output_tokens'] = (int) $check->output_tokens + (int) ($result['output_tokens'] ?? 0);
        $this->record($check, $result);
    }

    /** Órdenes ya revisadas en esta pasada (para no dar vueltas al revisar las que comparten un comprobante). */
    private array $visiting = [];

    /** Revisa otra vez todos los comprobantes leídos de la orden, sin llamar a la IA (p. ej. si cambiaron los pagos). */
    public function evaluateOrder(Order $order): void
    {
        $top = $this->visiting === [];
        $this->visiting[$order->id] = true;
        try {
            $this->evaluate($order);
        } finally {
            if ($top) {
                $this->visiting = [];
            }
        }
    }

    private function evaluate(Order $order): void
    {
        $checks = ReceiptCheck::where('order_id', $order->id)->whereNotNull('kind')->with('receipt:id,created_at,file_sha256,image_dhash')->orderBy('id')->get();
        if ($checks->isEmpty()) {
            $this->saveSummary($order, []);
            return;
        }
        $others = []; // órdenes con el mismo comprobante: también se marcan
        $payments = $order->payments()->get(['method', 'amount', 'rate']);
        // .223: pagó por adelantado en el formulario con una tasa que se aleja más de 5 % de la Binance del sistema: el aviso va
        // en todos los comprobantes leídos del pedido (no vuelve a llamar a la IA). .234: si el Admin ya aprobó el pago, no
        // (el comprobante queda «Verificado» y sale solo el «ya confirmamos»)
        $hold = $order->prepaid_at && !PrepaidState::rateApproved((int) $order->id) ? PrepaidState::rateHold($order->id) : null;
        $rateIssue = $hold ? $this->warn(StorefrontRules::rateIssue($hold->rate, $hold->system_rate, (float) $this->familyPayments($payments, 'pago_movil')->sum('amount')), 'store_rate') : null;
        $accounts = $this->accounts();
        $methodsText = $payments->isEmpty() ? 'nada (no hay pagos registrados)'
            : $payments->pluck('method')->unique()->map(fn ($m) => self::METHOD_LABEL[$m] ?? $m)->implode(' y ');

        $issues = [];
        $seenRefs = [];
        $seenFiles = [];
        $duplicates = []; // por comprobante: el motivo y el otro comprobante (duplicate_reason)
        $counted = []; // por tipo, los comprobantes que suman al monto (sin repetidos)
        $accountIds = []; // por comprobante, la cuenta de la empresa a la que fue el pago
        foreach ($checks as $check) {
            $d = $check->extracted ?? [];
            $kind = $check->kind;
            $list = [];

            if ($kind === 'ilegible') {
                $list[] = $this->warn('No se lee bien el comprobante' . (!empty($d['motivo_ilegible']) ? " ({$d['motivo_ilegible']})" : '') . '. Pide al cliente una foto o un capture más claro.', 'unreadable');
            } elseif ($kind === 'otro') {
                $list[] = $this->fail('La imagen no parece un comprobante de pago ni una foto de billetes.', 'kind');
            } elseif ($kind === 'efectivo') {
                $list = array_merge($list, $this->checkCash($d, $payments, $methodsText));
            } else {
                // Pago móvil y transferencia son lo mismo para la empresa: bolívares que llegan a su banco
                $kindPayments = $this->familyPayments($payments, $kind);
                if ($kindPayments->isEmpty()) {
                    $list[] = $this->fail('El comprobante es de ' . self::KIND_LABEL[$kind] . ", pero el pago está registrado como {$methodsText}.", 'kind');
                } else {
                    [$destination, $accountIds[$check->id]] = $this->checkDestination($kind, $d, $accounts->where('kind', $kind), $order->payment_account_id ? (int) $order->payment_account_id : null);
                    $list = array_merge($list, $destination);
                }
                if (($d['estado'] ?? null) === 'rechazada') {
                    $list[] = $this->fail('El comprobante dice que el pago fue rechazado.', 'state');
                } elseif (($d['estado'] ?? null) === 'pendiente') {
                    $list[] = $this->warn('El comprobante dice que el pago está pendiente.', 'state');
                }
                // Contra la fecha en que se subió el comprobante (no la de la revisión, que puede ser posterior)
                if ($dateIssue = $this->checkDate($d, $check->receipt?->created_at ?? $check->created_at)) {
                    $list[] = $dateIssue;
                }

                $duplicate = false;
                $sha = $check->receipt?->file_sha256;
                $sameFile = $sha && isset($seenFiles[$sha]);
                if ($sameFile || ($check->reference && isset($seenRefs[$check->reference]))) {
                    $duplicate = true;
                    $list[] = $this->warn('Este comprobante está repetido en la orden (' . ($sameFile ? 'el mismo archivo' : 'misma referencia') . '); cuenta una sola vez.', 'duplicate');
                } else {
                    if ($sha) {
                        $seenFiles[$sha] = true;
                    }
                    if ($check->reference) {
                        $seenRefs[$check->reference] = true;
                    }
                    if ($found = $this->otherOrderDuplicate($check, $order, $kind)) {
                        $list[] = $found['issue'];
                        $duplicates[$check->id] = ['reason' => $found['reason'], 'of' => $found['others']->first()->id];
                        foreach ($found['others'] as $o) {
                            $others[$o->order_id] = true;
                        }
                    }
                }
                // Para el monto solo cuenta lo que llegó de verdad: ni repetidos ni lo que no cuadra
                if (!$duplicate && !in_array('fail', array_column($list, 'level'), true)) {
                    $counted[self::family($kind)][] = $check;
                }
            }
            $issues[$check->id] = $list;
        }

        // Monto: lo que suman los comprobantes de cada método contra lo registrado, y la venta y lo recibido de cada uno
        $summary = [];
        foreach ($counted as $family => $kindChecks) {
            [$amountIssues, $summary[$family]] = $this->checkAmount($kindChecks[0]->kind, $kindChecks, $payments);
            foreach ($amountIssues as $checkId => $issue) {
                $issues[$checkId][] = $issue;
            }
        }
        $this->saveSummary($order, array_filter($summary));

        foreach ($checks as $check) {
            $list = $issues[$check->id] ?? [];
            // Si la IA dice que no ve bien la imagen, lo del monto y el destino queda como aviso ("Revisar", no "No cuadra")
            // (2026-10-03: en una foto chiquita y de lado leyó "2.214" donde decía 22.149,00), pero igual no deja
            // entregar hasta que se suba una foto clara o lo apruebe administración (Fran, 2026-10-16: deliveryBlockMessage)
            if (($check->extracted['confianza'] ?? 'alta') !== 'alta') {
                $list = array_map(fn ($i) => $i['level'] === 'fail' && in_array($i['code'] ?? null, ['destination', 'amount'], true)
                    ? ['level' => 'warning', 'text' => self::DOUBTFUL_READING . lcfirst($i['text']), 'code' => $i['code']]
                    : $i, $list);
            }
            // Fran (2026-10-09): si tampoco el modelo de respaldo lo lee con seguridad, revisión manual (sin inventar)
            if (isset($check->extracted['escalado']) && $this->lowConfidence($check->extracted)) {
                $list[] = $this->warn('Ni con la segunda IA se lee con seguridad (' . $this->doubtfulFields($check->extracted) . '): requiere revisión manual.', 'review');
            }
            // Fran (2026-10-17): "no puede dejar entregar ninguna orden en la que no se vea bien el comprobante". Aunque el
            // monto cuadre, queda en "Revisar" (y en la lista de Fran) y no deja entregar (deliveryBlockMessage)
            if (!in_array($check->kind, ['ilegible', 'otro'], true) && ($check->extracted['confianza'] ?? 'alta') !== 'alta'
                && !in_array('review', array_column($list, 'code'), true)) {
                $list[] = $this->warn('La imagen no se ve del todo bien. Pide al cliente una foto o un capture más claro.', 'blurry');
            }
            // .223: la tasa del formulario que se alejó, en cualquier comprobante leído (también el ilegible o el que no lo es)
            if ($rateIssue) {
                $list[] = $rateIssue;
            }
            // .60: fue a otra cuenta de la empresa, no a la de la orden: es dinero de la empresa y vale igual. Solo se
            // anota (nivel "info": no cambia el resultado ni la deja en "Revisar"), al final de la lista
            $paidTo = $accountIds[$check->id] ?? null;
            if ($paidTo && $order->payment_account_id && $paidTo !== (int) $order->payment_account_id
                && ($own = $accounts->firstWhere('id', (int) $order->payment_account_id)) && $own['kind'] === $check->kind) {
                $list[] = ['level' => 'info', 'code' => 'other_account',
                    'text' => 'Pagó a la cuenta «' . $accounts->firstWhere('id', $paidTo)['name'] . "», no a la de esta orden («{$own['name']}»). Es de la empresa: vale igual."];
            }
            $levels = array_column($list, 'level');
            $status = $check->kind === 'ilegible' ? ReceiptCheck::UNREADABLE
                : (in_array('fail', $levels, true) ? ReceiptCheck::FAIL
                    : (in_array('warning', $levels, true) ? ReceiptCheck::WARNING : ReceiptCheck::OK));
            // También el monto, si checkAmount se quedó con el de la segunda lectura
            $check->forceFill([
                'status' => $status, 'issues' => $list, 'company_account_id' => $accountIds[$check->id] ?? null,
                'duplicate_reason' => $duplicates[$check->id]['reason'] ?? null, 'duplicate_of_check_id' => $duplicates[$check->id]['of'] ?? null,
            ]);
            if ($check->isDirty()) {
                $check->save();
            }
        }

        // La otra orden con el mismo comprobante también queda marcada
        foreach (array_keys($others) as $otherId) {
            if (empty($this->visiting[$otherId]) && ($other = Order::find($otherId))) {
                $this->visiting[$otherId] = true;
                $this->evaluate($other);
            }
        }
    }

    // --- Duplicados entre órdenes (pedido de Fran del 2026-10-09) ---

    /** Desde cuándo se buscan capturas parecidas (la huella de imagen es solo un indicio). */
    private const SIMILAR_DAYS = 30;

    /**
     * El mismo comprobante en otra orden, por capas. Devuelve el aviso, el motivo y los comprobantes de las otras
     * órdenes, o null si no hay duplicado:
     *  1. exact_file_hash: el mismo archivo exacto → bloquea.
     *  2. same_transaction_reference: la misma referencia, el mismo monto, la misma fecha y, en bolívares, el mismo
     *     banco → bloquea. possible_same_reference: la misma referencia, pero algún dato falta, o uno solo es distinto
     *     y no se lee con seguridad → "Posible duplicado — requiere revisión" (no deja entregar sin aprobación,
     *     Fran 2026-10-17). Con un dato distinto leído con seguridad, o con dos distintos, es otro pago: no se marca.
     *  3. perceptual_similarity_only: la imagen es casi igual a la de otra orden y no hay dos referencias que comparar
     *     → posible duplicado (igual: sin aprobación no se entrega).
     * @return array{issue: array, reason: string, others: Collection}|null
     */
    private function otherOrderDuplicate(ReceiptCheck $check, Order $order, string $kind): ?array
    {
        $family = $this->familyKinds($kind);
        $sha = $check->receipt?->file_sha256;
        if ($sha) {
            $same = ReceiptCheck::where('order_id', '!=', $order->id)->whereIn('kind', $family)
                ->whereHas('receipt', fn ($q) => $q->where('file_sha256', $sha))->with('order:id,name')->orderBy('id')->get();
            if ($same->isNotEmpty()) {
                return [
                    'issue' => $this->fail('Este mismo archivo de comprobante está también en la orden ' . $this->orderNames($same) . ': un pago no puede servir para dos órdenes.', 'duplicate'),
                    'reason' => 'exact_file_hash',
                    'others' => $same,
                ];
            }
        }

        if ($check->reference) {
            $sameRef = ReceiptCheck::where('reference', $check->reference)->where('order_id', '!=', $order->id)
                ->whereIn('kind', $family)->with('order:id,name')->orderBy('id')->get();
            $verdicts = $sameRef->map(fn (ReceiptCheck $o) => ['check' => $o] + $this->sameTransaction($check, $o, $kind));
            $same = $verdicts->where('verdict', 'same');
            if ($same->isNotEmpty()) {
                $others = $same->pluck('check');
                $what = in_array($kind, self::VES_KINDS, true) ? 'monto, fecha y banco' : 'monto y fecha';

                return [
                    'issue' => $this->fail("Este mismo pago (referencia {$check->reference}, mismo {$what}) está también en la orden " . $this->orderNames($others) . ': un pago no puede servir para dos órdenes.', 'duplicate'),
                    'reason' => 'same_transaction_reference',
                    'others' => $others,
                ];
            }
            $unsure = $verdicts->where('verdict', 'unsure');
            if ($unsure->isNotEmpty()) {
                return [
                    'issue' => $this->warn('Posible duplicado — requiere revisión: la orden ' . $this->orderNames($unsure->pluck('check')) . " tiene un comprobante con la misma referencia ({$check->reference}), pero no se puede confirmar si es el mismo pago: " . $unsure->first()['why'] . '.', 'duplicate'),
                    'reason' => 'possible_same_reference',
                    'others' => $unsure->pluck('check'),
                ];
            }
        }

        // Sin dos referencias que comparar, una captura casi idéntica es un indicio (nunca bloquea). Con las dos
        // referencias ya lo decidió el paso anterior: distintas, o la misma con otro pago.
        $hash = $check->receipt?->image_dhash;
        if ($hash) {
            $similar = ReceiptCheck::where('order_id', '!=', $order->id)->whereIn('kind', $family)
                ->where('created_at', '>=', now()->subDays(self::SIMILAR_DAYS))
                ->whereHas('receipt', fn ($q) => $q->whereNotNull('image_dhash'))
                ->with(['order:id,name', 'receipt:id,image_dhash'])->orderBy('id')->get()
                ->filter(fn (ReceiptCheck $o) => !($check->reference && $o->reference)
                    && ReceiptFingerprint::distance($hash, $o->receipt->image_dhash) <= ReceiptFingerprint::NEAR_BITS);
            if ($similar->isNotEmpty()) {
                return [
                    'issue' => $this->warn('Posible duplicado — requiere revisión: la imagen es casi igual a un comprobante de la orden ' . $this->orderNames($similar) . ', y no hay referencia con qué comparar.', 'duplicate'),
                    'reason' => 'perceptual_similarity_only',
                    'others' => $similar->values(),
                ];
            }
        }

        return null;
    }

    /**
     * Si dos comprobantes con la misma referencia son el mismo pago: same (coincide todo lo que identifica al pago y se
     * lee con seguridad), different (es otro pago: un dato distinto leído con seguridad, o dos datos distintos a la vez)
     * o unsure (falta algún dato, o uno solo es distinto y no se lee bien).
     * @return array{verdict: string, why: ?string}
     */
    private function sameTransaction(ReceiptCheck $a, ReceiptCheck $b, string $kind): array
    {
        $da = $a->extracted ?? [];
        $db = $b->extracted ?? [];
        $sure = fn (array $d, string $field) => ($d['confianza_campos'][$field] ?? ($d['confianza'] ?? 'alta')) === 'alta';
        $label = ['monto' => 'el monto', 'fecha' => 'la fecha', 'banco' => 'el banco'];
        $results = [];
        $missing = [];

        // Monto: cualquiera de las lecturas de uno contra cualquiera del otro
        $amountsA = array_map(fn ($v) => number_format($v, 2, '.', ''), $this->amountReadings($a));
        $amountsB = array_map(fn ($v) => number_format($v, 2, '.', ''), $this->amountReadings($b));
        if (!$amountsA || !$amountsB) {
            $missing[] = 'el monto';
        } else {
            $results['monto'] = array_intersect($amountsA, $amountsB) ? 'same' : (($sure($da, 'monto') && $sure($db, 'monto')) ? 'different' : 'unsure');
        }

        // Fecha
        $dateA = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($da['fecha'] ?? '')) ? $da['fecha'] : null;
        $dateB = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($db['fecha'] ?? '')) ? $db['fecha'] : null;
        if (!$dateA || !$dateB) {
            $missing[] = 'la fecha';
        } else {
            $results['fecha'] = $dateA === $dateB ? 'same' : (($sure($da, 'fecha') && $sure($db, 'fecha')) ? 'different' : 'unsure');
        }

        // Banco, en bolívares: el de origen con el de origen y el de destino con el de destino
        if (in_array($kind, self::VES_KINDS, true)) {
            $pairs = [];
            foreach (['banco_origen', 'banco_destino'] as $f) {
                $x = $this->bankKey($da[$f] ?? null);
                $y = $this->bankKey($db[$f] ?? null);
                if ($x !== null && $y !== null) {
                    $pairs[] = $x === $y;
                }
            }
            if (!$pairs) {
                $missing[] = 'el banco';
            } else {
                $results['banco'] = !in_array(false, $pairs, true) ? 'same' : (($sure($da, 'banco') && $sure($db, 'banco')) ? 'different' : 'unsure');
            }
        }

        // Dos datos distintos a la vez (otro monto y otra fecha) no se explican con un error de lectura: es otro pago.
        // Pasó con #4910 / #8027 (2026-10-10): la lectura de #8027, de antes de la confianza por dato, tenía confianza
        // "media", y eso hacía dudosa cada diferencia.
        $differ = array_keys(array_filter($results, fn ($r) => $r !== 'same'));
        if (in_array('different', $results, true) || count($differ) >= 2) {
            return ['verdict' => 'different', 'why' => null];
        }
        $why = [];
        if ($missing) {
            $why[] = 'en uno de los dos no se ve' . (count($missing) > 1 ? 'n ' : ' ') . $this->spanishList($missing);
        }
        if ($differ) {
            $why[] = $label[$differ[0]] . ' no coincide, pero no se lee con seguridad';
        }
        if (!$sure($da, 'referencia') || !$sure($db, 'referencia')) {
            $why[] = 'la referencia no se lee con seguridad';
        }

        return $why ? ['verdict' => 'unsure', 'why' => implode('; ', $why)] : ['verdict' => 'same', 'why' => null];
    }

    /** "el monto", "el monto y la fecha", "el monto, la fecha y el banco". */
    private function spanishList(array $items): string
    {
        $last = array_pop($items);

        return $items ? implode(', ', $items) . " y {$last}" : $last;
    }

    /** El nombre del banco para comparar: sin tildes, sin "banco", "S.A." ni signos ("Banco de Venezuela" → "venezuela"). */
    private function bankKey(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }
        $words = array_filter(preg_split('/[^a-z0-9]+/', $this->norm($name)), fn ($w) => $w !== '' && !in_array($w, ['banco', 'bank', 'de', 'del', 'universal', 's', 'a', 'c', 'sa', 'ca', 'saca', 'el', 'la'], true));

        return $words ? implode(' ', $words) : null;
    }

    private function orderNames(Collection $checks): string
    {
        return $checks->map(fn ($o) => $o->order->name ?? "#{$o->order_id}")->unique()->implode(', ');
    }

    /** Si alguna lectura importante no es segura (para la revisión manual después del respaldo). */
    private function lowConfidence(array $d): bool
    {
        return ($d['confianza'] ?? 'alta') !== 'alta'
            || ($d['confianza_campos']['monto'] ?? 'alta') !== 'alta' || ($d['confianza_campos']['referencia'] ?? 'alta') !== 'alta';
    }

    private function doubtfulFields(array $d): string
    {
        $fields = array_keys(array_filter($d['confianza_campos'] ?? [], fn ($c) => $c !== 'alta'));

        return $fields ? implode(', ', $fields) : 'la imagen no se ve bien';
    }

    /**
     * Guarda en la orden la venta, lo recibido y el excedente de cada método (§9 del documento de Fran). Va directo
     * a la tabla: no es un cambio de la orden (ni observers ni updated_at).
     */
    private function saveSummary(Order $order, array $summary): void
    {
        $query = DB::table('orders')->where('id', $order->id);
        if (!$summary) {
            $query->whereNotNull('receipts_summary'); // la mayoría no tiene comprobantes: que no escriba por nada
        }
        $query->update(['receipts_summary' => $summary ? json_encode($summary) : null]);
    }

    /** Pago móvil y transferencia son la misma familia: bolívares que llegan al banco de la empresa. */
    private static function family(?string $kind): ?string
    {
        return in_array($kind, ['pago_movil', 'transferencia'], true) ? 'bs' : $kind;
    }

    private function familyPayments(Collection $payments, string $kind): Collection
    {
        $family = self::family($kind);

        return $payments->filter(fn ($p) => self::family(self::METHOD_KIND[$p->method] ?? null) === $family);
    }

    private function familyKinds(string $kind): array
    {
        return array_values(array_filter(ReceiptReader::KINDS, fn ($k) => self::family($k) === self::family($kind)));
    }

    /**
     * Si la orden no se puede marcar entregada por los comprobantes. Null si puede. Lo que se aprobó a mano cuenta como bueno.
     * - `.234`, la decisión del dueño (14/12/2026: «Que no se entregue sin mi aprobación»): el pedido del formulario con la
     *   tasa rara frena en los tres modos de la revisión y para todos los roles, hasta que el Admin apruebe el pago
     *   (PrepaidState::deliveryHold). P2 (15/12/2026): solo aquí, en «Entregado»; «Asignar a agencia» no se frena.
     * - Lo demás, solo en «enforce». Si la IA no pudo revisar (caída, error), también frena (dueño, 14/12/2026: las entregas
     *   siguen frenadas; «Tu día» avisa que la IA falló, Ai\AiHealth).
     * $canRetry: false para el repartidor, que no tiene «Revisar otra vez» ni puede borrar un comprobante (el mensaje solo le
     * dice que pida a administración que lo apruebe o lo borre). $role: quién lo lee (el freno de la tasa rara le dice a cada uno
     * qué hacer; null = el texto del Admin).
     */
    public function deliveryBlockMessage(Order $order, bool $canRetry = true, ?string $role = null): ?string
    {
        if ($order->is_return || $order->is_exchange) {
            return null;
        }
        if ($hold = PrepaidState::deliveryHold($order, $role)) {
            return $hold;
        }
        // Regla 106 (efectivo sin validar, dueño 17/12/2026): en un pedido pagado solo en efectivo (cashOnly) lo que
        // diga la revisión no frena (lo que debe la agencia sale de los pagos anotados, no de la foto). La foto sigue siendo
        // obligatoria y tiene que ser nueva: eso lo pide «Entregado» (OrderController, hasFreshReceipt). Lo único que frena desde
        // el 28/12/2026 (dueño), en «enforce»: que la foto sea claramente de otra moneda
        if (self::cashOnly($order)) {
            return self::cashBlockMessage($order, $role);
        }
        if (self::mode() !== 'enforce') {
            return null;
        }
        $receipts = $order->paymentReceipts()->with('check')->get();
        $checks = $receipts->pluck('check')->filter();

        if ($checks->contains(fn ($c) => self::justUploaded($c))) {
            return self::STILL_READING;
        }

        // Revisión de la .234 (15/12/2026): el repartidor no puede borrar un comprobante (RestrictLimitedRoles), y una foto
        // nueva no suelta la que frena: a él solo se le dice que lo pida
        $askToFix = fn (string $who = 'a administración') => "Pide {$who} que lo apruebe o lo borre.";
        $bad = $checks->first(fn ($c) => in_array($c->status, [ReceiptCheck::FAIL, ReceiptCheck::UNREADABLE], true) && !$c->isApproved());
        if ($bad) {
            $reason = collect($bad->issues ?? [])->firstWhere('level', 'fail')['text'] ?? ($bad->issues[0]['text'] ?? 'El comprobante no cuadra con el pago.');
            if ($bad->status === ReceiptCheck::FAIL) {
                // .234 (datos-3): un «No cuadra» ya no lo borra la vendedora ni la agencia, solo el Admin (el Gerente y el
                // Master lo aprueban, pero no lo borran). Y si el pago fue a otra cuenta, solo el Admin lo aprueba (P4, dueño
                // 15/12/2026)
                return "No se puede entregar: {$reason} " . (self::adminOnlyApproval($bad) ? 'Solo el Admin lo puede aprobar o borrar.' : 'Pide a administración que lo apruebe (borrarlo, solo el Admin).');
            }

            return "No se puede entregar: {$reason} " . ($canRetry ? 'Borra ese comprobante y sube el correcto, o pide a administración que lo apruebe.' : $askToFix());
        }

        // Fran (2026-10-16, #8885 de Meloon): con una lectura dudosa la revisión dice "Revisar", pero si el monto no se
        // confirma (lo leído no alcanza, dos lecturas que no cuadran o no se lee) o el pago fue a otra cuenta, tampoco
        // se entrega. Pasó con un pago móvil de Bs. 34.510 y un comprobante de Bs. 23.345 en una foto poco nítida.
        $doubtful = $checks->first(fn ($c) => $c->status === ReceiptCheck::WARNING && !$c->isApproved() && self::blockingDoubt($c));
        if ($doubtful) {
            $doubt = self::blockingDoubt($doubtful);
            // .234 (dinero-7): el pago móvil con la cédula de la empresa y otro teléfono (o al revés) no se arregla con
            // otra foto: puede ser un capture editado. Lo libera administración
            if (str_starts_with($doubt['text'] ?? '', self::MIXED_DESTINATION)) {
                return "No se puede entregar: {$doubt['text']} Pide a administración que lo apruebe.";
            }
            // .244 (dinero-5): sin tasa no se puede comparar; otra foto no lo arregla. Lo revisa y lo aprueba administración
            if (($doubt['code'] ?? null) === self::AMOUNT_UNKNOWN) {
                return "No se puede entregar: {$doubt['text']} Pide a administración que revise el monto y lo apruebe.";
            }

            $who = self::adminOnlyApproval($doubtful) ? 'al Admin' : 'a administración';

            return "No se puede entregar: {$doubt['text']} " . ($canRetry ? "Borra ese comprobante y sube una foto clara, o pide {$who} que lo apruebe." : $askToFix($who));
        }

        // Fran (2026-10-17, "por nada del mundo"): tampoco se entrega si un comprobante no se ve bien, aunque el monto
        // cuadre, ni si el pago puede estar ya en otra orden (el posible duplicado; el seguro ya bloquea arriba). Solo
        // administración lo libera, aprobándolo.
        if ($checks->contains(fn ($c) => !$c->isApproved() && self::unclear($c))) {
            return 'No se puede entregar: el comprobante no se ve bien. '
                . ($canRetry ? 'Borra ese comprobante y sube una foto o un capture claro, o pide a administración que lo apruebe.' : $askToFix());
        }
        $possibleDuplicate = $checks->filter(fn ($c) => !$c->isApproved())->flatMap(fn ($c) => $c->issues ?? [])
            ->first(fn ($i) => ($i['code'] ?? null) === 'duplicate' && str_starts_with($i['text'] ?? '', 'Posible duplicado'));
        if ($possibleDuplicate) {
            return "No se puede entregar: {$possibleDuplicate['text']} Un pago no puede servir para dos órdenes: si es otro pago, pide a administración que lo apruebe.";
        }
        // Un comprobante que no se pudo revisar tampoco: no se sabe si se ve bien (se puede revisar otra vez o aprobar). Plan
        // .234 (dinero-2): el que sigue «Revisando» tiene su propio mensaje, y el atascado ya tiene «Revisar otra vez»
        $waiting = $checks->filter(fn ($c) => !$c->isApproved() && in_array($c->status, [ReceiptCheck::PENDING, ReceiptCheck::ERROR], true));
        if ($waiting->isNotEmpty()) {
            $ask = 'Pide a administración que lo apruebe.';
            if ($waiting->contains(fn ($c) => $c->status === ReceiptCheck::ERROR)) {
                return 'No se puede entregar: el comprobante no se pudo revisar. ' . ($canRetry ? 'Vuelve a revisarlo o pide a administración que lo apruebe.' : $ask);
            }
            if ($waiting->contains(fn ($c) => self::stuck($c))) {
                return 'No se puede entregar: el comprobante lleva mucho rato revisándose. ' . ($canRetry ? 'Toca «Revisar otra vez» o pide a administración que lo apruebe.' : $ask);
            }

            return 'No se puede entregar: el comprobante todavía se está revisando. Espera unos minutos o pide a administración que lo apruebe.';
        }

        // Dueño, 28/12/2026: la foto de otra moneda, también en los euros en efectivo de un repartidor propio (no son cashOnly)
        if ($wrong = self::cashBlockMessage($order, $role)) {
            return $wrong;
        }

        // Cada método digital tiene que tener al menos un comprobante de ese tipo (o uno aprobado a mano, ver
        // abajo). Si hay comprobantes subidos antes de esta función (sin revisión), no se exige.
        if ($receipts->contains(fn ($r) => !$r->check)) {
            return null;
        }
        $paymentKinds = $order->payments()->pluck('method')->map(fn ($m) => self::METHOD_KIND[$m] ?? null)->filter();
        $kinds = $paymentKinds->filter(fn ($k) => $k !== 'efectivo')->unique(fn ($k) => self::family($k));
        // Lo que Fran aprobó a mano sin que se leyera como un método de la orden (ilegible, otra cosa, otro tipo)
        // cuenta como el comprobante del método que falte, uno por cada aprobado (2026-10-06: #8375 de Meloon,
        // ilegible y aprobado, seguía diciendo que faltaba el de pago móvil)
        $families = $paymentKinds->map(fn ($k) => self::family($k));
        $approvedSpare = $checks->filter(fn ($c) => $c->isApproved() && !$families->contains(self::family($c->kind)))->count();
        foreach ($kinds as $kind) {
            if ($checks->contains(fn ($c) => self::family($c->kind) === self::family($kind))) {
                continue;
            }
            if ($approvedSpare > 0) {
                $approvedSpare--;
                continue;
            }

            return 'No se puede entregar: falta el comprobante de ' . self::KIND_LABEL[$kind] . '. Ninguno de los comprobantes subidos es de ' . self::KIND_LABEL[$kind] . '.';
        }

        return null;
    }

    /**
     * El comprobante no se ve bien (Fran, 2026-10-17): la última lectura no es de confianza alta o ni la segunda IA lo
     * lee con seguridad. El ilegible y lo que no es un comprobante ya tienen su propio estado.
     */
    public static function unclear(ReceiptCheck $check): bool
    {
        if (in_array($check->kind, ['ilegible', 'otro', null], true)) {
            return false;
        }

        return ($check->extracted['confianza'] ?? 'alta') !== 'alta'
            || in_array('review', array_column($check->issues ?? [], 'code'), true);
    }

    /**
     * El aviso de monto o destino por el que un comprobante en "Revisar" no deja entregar (ver deliveryBlockMessage):
     * cualquier duda del monto (código amount) y un pago a otra cuenta leído con dudas. Desde el 2026-10-17 tampoco
     * entregan la imagen que no se ve bien ni el posible duplicado (unclear y deliveryBlockMessage). `.234` (dinero-7,
     * dueño 14/12/2026): tampoco el pago móvil con la cédula de la empresa y el teléfono de otra persona (o al revés), aunque
     * la foto sea nítida; en una transferencia sigue siendo solo un aviso (por decidir). .244 (dinero-5): tampoco
     * «No se pudo comparar el monto» (el pago en bolívares sin tasa, AMOUNT_UNKNOWN), que también es una duda del monto. Siguen
     * sin bloquear: el destino que no se ve o se parece al de la empresa con la imagen nítida, el banco, la fecha y el pago de
     * más (§8).
     */
    private static function blockingDoubt(ReceiptCheck $check): ?array
    {
        return collect($check->issues ?? [])->first(fn ($i) => in_array($i['code'] ?? null, ['amount', self::AMOUNT_UNKNOWN], true)
            || (($i['code'] ?? null) === 'destination' && str_starts_with($i['text'] ?? '', self::DOUBTFUL_READING))
            || (($i['code'] ?? null) === 'destination' && $check->kind === 'pago_movil' && str_starts_with($i['text'] ?? '', self::MIXED_DESTINATION)));
    }

    /** 23/12/2026: si tiene una duda que alguien debe mirar antes de darlo por bueno (también para devolver ese dinero). */
    public static function doubtful(ReceiptCheck $check): bool
    {
        return self::blockingDoubt($check) !== null || self::unclear($check);
    }

    // --- .234: qué frena, qué está atascado, quién borra y quién aprueba ---

    /**
     * Si este comprobante frena (o frenaría, en «observe») la entrega de su orden: lo mismo que deliveryBlockMessage para una
     * orden de un solo comprobante, sin mirar el modo (dinero-16). La orden tiene que venir cargada (is_return, is_exchange,
     * prepaid_at y su estado). $withRate = false deja fuera el freno de la tasa rara, que «Tu día» cuenta aparte (rate_holds).
     * Revisión de la .234 (15/12/2026): la de un pedido que ya está «Entregado» no frena nada (ya no hay entrega que frenar):
     * sigue en «Por aprobar» con su estado, pero sin «Frena la entrega» ni contar en «frenan una entrega», como la tasa rara
     * (ApprovalQueues::rateHeld).
     */
    public static function blocksDelivery(ReceiptCheck $check, bool $withRate = true): bool
    {
        $order = $check->order;
        if ($order && ($order->is_return || $order->is_exchange)) {
            return false; // un cambio o una devolución nunca frena
        }
        if ($order?->status?->description === 'Entregado') {
            return false;
        }
        if ($withRate && $order?->prepaid_at && PrepaidState::needsRateApproval((int) $check->order_id) !== null) {
            return true; // la decisión del dueño (14/12/2026), en cualquier modo
        }
        if ($order && self::cashOnly($order, true)) {
            return false; // regla 106: un pedido solo en efectivo no lo frena la revisión (como deliveryBlockMessage)
        }
        if ($check->isApproved()) {
            return false;
        }
        if (in_array($check->status, [ReceiptCheck::PENDING, ReceiptCheck::ERROR, ReceiptCheck::FAIL, ReceiptCheck::UNREADABLE], true)) {
            return true;
        }
        if ($check->status === ReceiptCheck::WARNING && self::blockingDoubt($check)) {
            return true;
        }

        // Dueño, 28/12/2026: la foto de otra moneda en los euros de un repartidor propio (como deliveryBlockMessage)
        if (self::sureOfCurrency($check)) {
            // con todas sus fotos: si otra es de la moneda anotada, no frena
            if ($order && self::allCash($order->payments->pluck('method')) && self::wrongCurrency($order)->contains('id', $check->id)) {
                return true;
            }
        }

        return self::unclear($check) || collect($check->issues ?? [])
            ->contains(fn ($i) => ($i['code'] ?? null) === 'duplicate' && str_starts_with($i['text'] ?? '', 'Posible duplicado'));
    }

    /**
     * Un «Revisando» atascado (dinero-2): más de 5 minutos en la fila de siempre (desde updated_at) o, si ya está en la fila de
     * «Revisar otra vez», más de 30 (desde retry_queued_at). Entonces tiene «Aprobar» y «Revisar otra vez» y entra en «Por
     * aprobar».
     */
    public static function stuck(ReceiptCheck $check): bool
    {
        if ($check->status !== ReceiptCheck::PENDING) {
            return false;
        }
        if ($check->retry_queued_at) {
            return $check->retry_queued_at->lte(now()->subMinutes(self::RETRY_LINE_MINUTES));
        }

        return $check->updated_at !== null && $check->updated_at->lte(now()->subMinutes(self::STUCK_MINUTES));
    }

    /**
     * Solo el Admin lo borra (datos-3, dueño 14/12/2026): un «No cuadra» o una copia de otro pago (el mismo archivo o pago en
     * otra orden, o un «Posible duplicado»), aprobado o no. El repetido dentro de la misma orden no: no frena, cuenta una sola
     * vez, y borrarlo es la limpieza normal.
     */
    public static function adminOnlyDelete(ReceiptCheck $check): bool
    {
        return $check->status === ReceiptCheck::FAIL || $check->duplicate_reason !== null;
    }

    /**
     * Por qué solo el Admin lo aprueba (null: lo aprueban el Admin, el Gerente y el Master):
     * - P1 (dueño, 15/12/2026: «Solo yo, más nadie aprueba nada con comprobantes de pago de tasas raras»): es de un pedido del
     *   formulario con la tasa rara sin aprobar;
     * - P4 (15/12/2026: «Si el cliente pagó otra cuenta, lo aprueba solo el admin»): el pago no fue a ninguna cuenta de la
     *   empresa («No cuadra»), o eso se leyó con dudas.
     */
    public static function adminOnlyApproval(ReceiptCheck $check): ?string
    {
        $order = $check->order;
        if ($order?->prepaid_at && !$order->is_return && !$order->is_exchange && PrepaidState::needsRateApproval((int) $check->order_id) !== null) {
            // revisión de la .234 (15/12/2026): sin decir «5 %», que no vale cuando el sistema no tenía la Binance del día
            return 'Es el pago de un pedido del formulario con la tasa rara (no cuadra con la Binance del sistema o no se pudo comparar): solo el Admin lo aprueba.';
        }
        $otherAccount = collect($check->issues ?? [])->contains(fn ($i) => ($i['code'] ?? null) === 'destination'
            && str_contains(mb_strtolower($i['text'] ?? ''), self::OTHER_ACCOUNT));

        return $otherAccount ? 'El pago fue a otra cuenta (no a la de la empresa): solo el Admin lo aprueba.' : null;
    }

    /** Lo que había dicho la IA de un comprobante, en una frase (datos-3: el rastro en el historial al borrarlo). */
    public static function verdictText(?ReceiptCheck $check): string
    {
        if ($check === null) {
            return 'No tenía revisión de la IA.';
        }
        if ($check->status === ReceiptCheck::PENDING) {
            return 'La IA todavía lo estaba revisando.';
        }
        if ($check->status === ReceiptCheck::ERROR) {
            return 'La IA no lo pudo revisar.';
        }
        $issues = $check->issues ?? [];
        $label = match ($check->status) {
            ReceiptCheck::OK => $check->kind === 'efectivo' ? 'Foto de billetes' : 'Verificado',
            ReceiptCheck::WARNING => $issues && collect($issues)->every(fn ($i) => ($i['code'] ?? null) === 'overpaid') ? 'Validado con advertencia' : 'Verificado con dudas',
            ReceiptCheck::FAIL => 'No cuadra con el pago',
            ReceiptCheck::UNREADABLE => 'No se lee bien',
            default => (string) $check->status,
        };
        $kind = $check->kind ? ' (' . (self::KIND_LABEL[$check->kind] ?? $check->kind) . ')' : '';
        $texts = trim(implode(' ', array_map(fn ($i) => rtrim((string) ($i['text'] ?? ''), '.') . '.', array_filter($issues, fn ($i) => ($i['text'] ?? '') !== ''))));
        $d = $check->extracted ?? [];
        $read = array_filter([
            // de una foto de billetes no se dice cuánto contó la IA (los cuenta mal)
            $check->kind !== 'efectivo' && $check->amount !== null ? self::money((float) $check->amount, $check->currency) : null,
            $d['banco_origen'] ?? null,
            !empty($d['referencia']) ? 'Ref. ' . $d['referencia'] : null,
            !empty($d['fecha']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d['fecha']) ? Carbon::parse($d['fecha'])->format('d/m/Y') : null,
        ], fn ($v) => $v !== null && $v !== '');
        $out = "La IA había dicho: {$label}{$kind}." . ($texts !== '' ? " {$texts}" : '') . ($read ? ' Leído: ' . implode(' · ', $read) . '.' : '');
        if ($check->isApproved()) {
            $who = $check->reviewer ? trim($check->reviewer->names . ' ' . ($check->reviewer->surnames === '-' ? '' : (string) $check->reviewer->surnames)) : 'administración';
            $out .= " Lo aprobó a mano {$who} el " . $check->reviewed_at->format('d/m/Y H:i') . '.';
        }

        return $out;
    }

    private static function money(float $amount, ?string $currency): string
    {
        return match ($currency) {
            'VES', null => 'Bs. ' . number_format($amount, 2, ',', '.'),
            'EUR' => '€' . number_format($amount, 2, '.', ','),
            default => '$' . number_format($amount, 2, '.', ','),
        };
    }

    // --- Revisiones ---

    /**
     * Foto de billetes: solo que haya efectivo registrado y que la moneda coincida. La cantidad no se revisa
     * (2026-10-06): la IA cuenta mal los billetes de fotos tomadas de cualquier forma (dos veces el que se ve por
     * las dos puntas, $20 por $100), y lo que se le cobra a la agencia sale del pago registrado.
     */
    private function checkCash(array $d, Collection $payments, string $methodsText): array
    {
        $cash = $payments->filter(fn ($p) => (self::METHOD_KIND[$p->method] ?? null) === 'efectivo');
        if ($cash->isEmpty()) {
            return [$this->fail("La foto es de billetes, pero el pago está registrado como {$methodsText}.", 'kind')];
        }
        $list = [];
        $currencyMethod = ['USD' => 'DOLARES_EFECTIVO', 'VES' => 'BOLIVARES_EFECTIVO', 'EUR' => 'EUROS_EFECTIVO'];
        $seen = $d['efectivo_moneda'] ?? null;
        if ($seen && isset($currencyMethod[$seen]) && !$cash->contains('method', $currencyMethod[$seen])) {
            $list[] = $this->warn('Los billetes parecen ser ' . self::METHOD_LABEL[$currencyMethod[$seen]] . ', pero el efectivo está registrado como ' . $cash->pluck('method')->unique()->map(fn ($m) => self::METHOD_LABEL[$m])->implode(' y ') . '.', 'cash');
        }

        return $list;
    }

    /**
     * A qué cuenta de la empresa fue el pago. Puede haber varias cuentas del mismo método (documento de Fran del
     * 2026-10-06, §13: Mercantil, Banesco…): vale la que mejor coincide con lo que muestra el comprobante, y cada
     * pago guarda su cuenta. Si el comprobante no la deja ver y el método tiene una sola cuenta activa, es esa; con
     * varias (`.60`: una por orden), la de la orden.
     * @return array{0: array, 1: ?int} los avisos y el id de la cuenta (null si no se sabe o no es de la empresa)
     */
    private function checkDestination(string $kind, array $d, Collection $accounts, ?int $orderAccountId = null): array
    {
        $label = self::KIND_LABEL[$kind];
        if ($accounts->isEmpty()) {
            return [[$this->warn("No hay una cuenta de {$label} en Cuentas bancarias para comparar.", 'account')], null];
        }
        $best = null;
        foreach ($accounts as $account) {
            $result = $this->compareDestination($kind, $d, $account);
            // A igual coincidencia, la que más datos tiene iguales (`.60`: las cuentas del dueño suelen tener la misma
            // cédula, y a veces el mismo teléfono en otro banco: entonces decide el banco), después la de la orden y
            // al final una activa
            $key = [$result['rank'], $result['score'], $orderAccountId && $account['id'] === $orderAccountId ? 1 : 0, $account['active'] ? 1 : 0];
            if ($best === null || ($key <=> $best['key']) > 0) {
                $best = $result + ['account' => $account, 'key' => $key];
            }
        }
        $list = $best['account']['active'] ? [] : [$this->warn("La cuenta de {$label} está desactivada en Cuentas bancarias.", 'account')];
        $active = $accounts->where('active', true);
        $accountId = match (true) {
            $best['rank'] >= 2 => $best['account']['id'],
            $best['rank'] === 1 && $active->count() === 1 => $active->first()['id'],
            $best['rank'] === 1 && $orderAccountId && $accounts->contains('id', $orderAccountId) => $orderAccountId,
            default => null,
        };

        return [array_merge($list, $best['issues']), $accountId];
    }

    /**
     * Compara el destino del comprobante con una cuenta de la empresa.
     * @return array{rank: int, score: int, issues: array} rank: 3 coincide, 2 parecido, 1 no se ve, 0 es otra cuenta;
     *         score: cuántos datos coinciden (para elegir entre varias cuentas con el mismo rank)
     */
    private function compareDestination(string $kind, array $d, array $account): array
    {
        $label = self::KIND_LABEL[$kind];
        $list = [];
        if (in_array($kind, ['pago_movil', 'transferencia'], true)) {
            $again = $d['relectura'] ?? [];
            $fields = $kind === 'pago_movil'
                ? ['el teléfono' => [[$d['receptor_telefono'] ?? null, $again['telefono'] ?? null], $account['phone'], 'phone']]
                : ['el número de cuenta' => [[$d['receptor_cuenta'] ?? null, $again['cuenta'] ?? null], $account['account'], 'digits']];
            $fields['la cédula'] = [[$d['receptor_identificacion'] ?? null, $again['cedula'] ?? null], $account['doc'], 'id'];
            $grades = [];
            foreach ($fields as $name => [$readings, $expected, $type]) {
                // Primera y segunda lectura: vale la que mejor coincide (la segunda lee dígito por dígito)
                $best = null;
                foreach (array_filter($readings, fn ($seen) => $seen !== null) as $seen) {
                    $grade = $this->compareId($seen, $expected, $type);
                    if ($best === null || self::GRADE_RANK[$grade] > self::GRADE_RANK[$best[0]]) {
                        $best = [$grade, $seen];
                    }
                }
                $grades[$name] = $best ?? ['unknown', null];
            }
            $levels = array_column($grades, 0);
            $bankRead = $d['banco_destino'] ?? null;
            $sameBank = $bankRead && $account['bank'] ? $this->sameBank($bankRead, $account['bank']) : null;
            $score = 2 * count(array_keys($levels, 'exact', true)) + count(array_keys($levels, 'near', true)) + ($sameBank === true ? 1 : ($sameBank === false ? -1 : 0));
            $read = fn (string $grade) => implode(' y ', array_map(fn ($name) => "{$name} de destino es {$grades[$name][1]}", array_keys(array_filter($grades, fn ($g) => $g[0] === $grade))));
            $wrong = false;
            if (in_array('exact', $levels, true)) {
                $rank = 3;
                // El banco solo acepta el pago si el teléfono (o la cuenta) y la cédula son del mismo afiliado: si uno
                // coincide exacto con la empresa, el pago llegó a la empresa y una diferencia de 1 o 2 dígitos en el
                // otro es de lectura (2026-10-03: la IA leía 0412-244948 por un teléfono con tres "4" seguidos).
                // Si el otro es otro número del todo, el banco no lo habría aceptado: puede ser un capture editado.
                // .234 (dinero-7): en pago móvil este aviso frena la entrega (blockingDoubt busca este mismo comienzo)
                if (in_array('different', $levels, true)) {
                    $okName = array_key_first(array_filter($grades, fn ($g) => $g[0] === 'exact'));
                    $list[] = $this->warn(self::MIXED_DESTINATION . $read('different') . ', aunque ' . $okName . ' sí es ' . (str_starts_with($okName, 'la ') ? 'la' : 'el') . ' de la empresa (el banco no acepta un pago así).', 'destination');
                }
            } elseif (in_array('different', $levels, true)) {
                $rank = 0;
                $wrong = true;
                // .234 (P4): este «No cuadra» solo lo aprueba el Admin (adminOnlyApproval busca OTHER_ACCOUNT)
                $list[] = $this->fail(($kind === 'pago_movil' ? 'El pago móvil' : 'La transferencia') . ' ' . self::OTHER_ACCOUNT . ': ' . $read('different') . '.', 'destination');
            } elseif (in_array('near', $levels, true)) {
                $rank = 2;
                $list[] = $this->warn('No se lee con seguridad a quién se hizo el pago: se leyó que ' . $read('near') . ', parecido al de la empresa. Revisa la foto.', 'destination');
            } else {
                $rank = 1;
                $list[] = $this->warn("No se ve a qué " . ($kind === 'pago_movil' ? 'teléfono' : 'cuenta') . ' ni cédula se hizo el pago.', 'destination');
            }
            $bank = $d['banco_destino'] ?? null;
            if (!$wrong && $bank && $account['bank'] && !$this->sameBank($bank, $account['bank'])) {
                $list[] = $this->warn("El banco de destino dice «{$bank}» y la cuenta de la empresa es de {$account['bank']}.", 'bank');
            }
        } else {
            $same = $this->sameMasked(mb_strtolower(trim((string) ($d['receptor_correo'] ?? ''))) ?: null, mb_strtolower((string) $account['email']) ?: null, true);
            $rank = $same === true ? 3 : ($same === null ? 1 : 0);
            $score = 0;
            if ($same === false) {
                $list[] = $this->fail("El pago por {$label} " . self::OTHER_ACCOUNT . ": el correo de destino es {$d['receptor_correo']}.", 'destination');
            } elseif ($same === null) {
                $list[] = $this->warn("No se ve a qué correo se hizo el pago por {$label}.", 'destination');
            }
        }

        return ['rank' => $rank, 'score' => $score, 'issues' => $list];
    }

    private function checkDate(array $d, $uploadedAt): ?array
    {
        if (empty($d['fecha']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['fecha'])) {
            return null;
        }
        $date = Carbon::parse($d['fecha'])->startOfDay();
        $uploaded = Carbon::parse($uploadedAt ?? now())->startOfDay();
        if ($date->gt($uploaded->copy()->addDay())) {
            return $this->warn('La fecha del comprobante (' . $date->format('d/m/Y') . ') es posterior a cuando se subió.', 'date');
        }
        $days = $date->diffInDays($uploaded);
        if ($days > self::MAX_AGE_DAYS) {
            return $this->warn('El comprobante es del ' . $date->format('d/m/Y') . ", de {$days} días antes de subirlo.", 'date');
        }

        return null;
    }

    /**
     * Lo que suman los comprobantes de un método contra lo registrado (amountVerdict), y lo que se guarda en la orden
     * (§9 del documento de Fran): la venta, lo recibido y el excedente, cada uno por su lado. El excedente no cambia
     * el total de la orden ni las ganancias.
     * @return array{0: array<int, array>, 1: ?array} issue por id de comprobante, y la venta y lo recibido (null si
     *   no se sabe cuánto se recibió)
     */
    private function checkAmount(string $kind, array $checks, Collection $payments): array
    {
        $kindPayments = $this->familyPayments($payments, $kind);
        if ($kindPayments->isEmpty()) {
            return [[], null];
        }
        $ves = in_array($kind, self::VES_KINDS, true);
        $kind = self::METHOD_KIND[$kindPayments->first()->method]; // el nombre, como está registrado el pago
        $out = [];
        if ($ves && $kindPayments->contains(fn ($p) => !(float) $p->rate)) {
            // Sin tasa guardada no se puede pasar a bolívares. .244 (dinero-5 = n8n-10, dueño 14/12/2026): ya no pasa
            // callado; queda el aviso, con su propio código (no 'amount': así no se le pide otra lectura a la IA, que no
            // ayudaría y costaría). No se guarda la venta: no se sabe cuántos Bs eran
            $text = 'No se pudo comparar el monto: el pago por ' . self::KIND_LABEL[$kind] . ' no tiene tasa guardada. Revisa a mano que el comprobante cubra los $'
                . $this->usd((float) $kindPayments->sum('amount')) . ' del pago, en bolívares.';
            foreach ($checks as $c) {
                $out[$c->id] = $this->warn($text, self::AMOUNT_UNKNOWN);
            }

            return [$out, null];
        }
        $expected = round($ves ? $kindPayments->sum(fn ($p) => (float) $p->amount * (float) $p->rate) : (float) $kindPayments->sum('amount'), 2);
        $readings = [];
        foreach ($checks as $c) {
            $readings[$c->id] = $this->amountReadings($c);
            if (!$readings[$c->id]) {
                $out[$c->id] = $this->warn('No se lee el monto del comprobante.', 'amount');
            } elseif ($ves && $c->currency && $c->currency !== 'VES') {
                $out[$c->id] = $this->warn("El comprobante está en {$c->currency} y el pago por " . self::KIND_LABEL[$kind] . ' se registra en bolívares.', 'currency');
            }
        }
        if (count(array_filter($readings)) < count($checks)) {
            return [$out, null]; // si falta leer algún monto no se puede sumar
        }
        $fits = fn (float $got) => self::amountVerdict($expected, $got, $ves) === 'ok';
        $first = array_map(fn ($r) => $r[0], $readings);
        // Con segunda lectura hay más de una combinación: si alguna cuadra, esa es la buena (la IA no recibe el
        // monto esperado, así que una lectura que cae justo en él no es casualidad)
        $chosen = Arr::first($this->combinations($readings), fn ($combo) => $fits(array_sum($combo))) ?? $first;
        foreach ($checks as $c) {
            $c->amount = $chosen[$c->id]; // el que se muestra como leído
        }
        $received = round(array_sum($chosen), 2);
        $summary = [
            'metodo' => $kind,
            'moneda' => $ves ? 'VES' : ($checks[0]->currency ?: 'USD'),
            'venta' => $expected,
            'recibido' => $received,
            'excedente' => max(0, round($received - $expected, 2)),
        ];
        if ($fits(array_sum($chosen))) {
            return [$out, $summary];
        }

        $got = array_sum($first);
        $fmt = fn ($n) => $ves ? 'Bs. ' . $this->bs($n) : '$' . $this->usd($n);
        $label = self::KIND_LABEL[$kind];
        $registered = $ves ? ' ($' . $this->usd((float) $kindPayments->sum('amount')) . ' a la tasa del pago)' : '';
        if (array_filter($readings, fn ($r) => count($r) > 1)) {
            // Las dos lecturas no coinciden y ninguna cuadra: que lo vea una persona, sin bloquear. No se sabe
            // cuánto se recibió, así que no se guarda.
            $second = array_sum(array_map(fn ($r) => $r[count($r) - 1], $readings));
            $text = 'Lectura dudosa: ' . (count($checks) > 1
                ? "los comprobantes de {$label} suman " . $fmt($got) . ' según la primera lectura y ' . $fmt($second) . ' según la segunda'
                : 'el monto se leyó como ' . $fmt($got) . ' y como ' . $fmt($second))
                . ", y el pago por {$label} es de " . $fmt($expected) . $registered . '. Revisa la foto.';
            foreach ($checks as $c) {
                $out[$c->id] ??= $this->warn($text, 'amount');
            }

            return [$out, null];
        }
        $paid = (count($checks) > 1 ? "los comprobantes de {$label} suman " : 'el comprobante dice ') . $fmt($got);
        if (self::amountVerdict($expected, $got, $ves) === 'short') {
            // §31, casos 3 y 6: "Monto insuficiente"
            $min = $ves && floor($expected) != $expected ? ' El mínimo es ' . $fmt(floor($expected)) . ' (sin los decimales).' : '';
            $text = "Monto insuficiente: {$paid} y el pago por {$label} es de " . $fmt($expected) . $registered . '.' . $min;
            foreach ($checks as $c) {
                $out[$c->id] = $this->fail($text, 'amount');
            }
        } else {
            // §8: más del 5 % no se rechaza; se acepta y se clasifica como "Validado con advertencia"
            $text = "Validado con advertencia: el cliente pagó un monto significativamente superior al esperado ({$paid} y el pago por {$label} es de "
                . $fmt($expected) . $registered . ', un ' . $this->percent($got / $expected - 1) . ' más).';
            foreach ($checks as $c) {
                $out[$c->id] ??= $this->warn($text, 'overpaid');
            }
        }

        return [$out, $summary];
    }

    /** 0.1 → "10 %", 0.052 → "5,2 %". */
    private function percent(float $ratio): string
    {
        return str_replace(',0', '', number_format(round($ratio * 100, 1), 1, ',', '.')) . ' %';
    }

    /** Los montos leídos de un comprobante: el de la primera lectura y, si la segunda dio otro, también ese. */
    private function amountReadings(ReceiptCheck $c): array
    {
        $readings = array_filter([$c->extracted['monto'] ?? null, $c->extracted['relectura']['monto'] ?? null], fn ($v) => $v !== null);

        return array_values(array_unique(array_map(fn ($v) => round((float) $v, 2), $readings), SORT_REGULAR));
    }

    /**
     * Las combinaciones de lecturas de varios comprobantes (uno o dos montos cada uno), empezando por la de las
     * primeras lecturas. @return array<int, array<int, float>> monto por id de revisión
     */
    private function combinations(array $readings): array
    {
        $combos = [[]];
        foreach ($readings as $id => $amounts) {
            $next = [];
            foreach ($combos as $combo) {
                foreach ($amounts as $amount) {
                    $next[] = $combo + [$id => $amount];
                }
            }
            $combos = $next;
        }

        return $combos;
    }

    // --- Cuentas de la empresa ---

    /**
     * Las cuentas de "Cuentas bancarias" con su método y los datos que se comparan. El método lo dice cada cuenta
     * (documento de Fran del 2026-10-06, §2): no se adivina por el nombre. Puede haber varias por método (§13).
     */
    private function accounts(): Collection
    {
        return CompanyAccount::whereNotNull('method')->get()->map(function (CompanyAccount $a) {
            $field = function (string $needle) use ($a) {
                foreach ((array) $a->details as $row) {
                    if (is_array($row) && str_contains($this->norm((string) ($row['label'] ?? '')), $needle)) {
                        return (string) ($row['value'] ?? '');
                    }
                }
                return null;
            };

            return [
                'id' => $a->id,
                'name' => $a->name,
                'kind' => $a->method,
                'active' => (bool) $a->is_active,
                'phone' => $field('telefono'),
                'doc' => $field('cedula') ?? $field('rif'),
                'account' => $field('cuenta'),
                'bank' => $field('banco'),
                'email' => $field('correo') ?? $field('email'),
            ];
        });
    }

    // --- Comparaciones ---

    /** Solo dígitos y "*" (dígitos que el banco tapa). Teléfonos al formato 04XX: +58 412… → 0412…. */
    private function clean(?string $value, string $type): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $v = preg_replace('/[^0-9*]/', '', preg_replace('/[xX•·●]/u', '*', $value));
        if ($type === 'phone') {
            if (str_starts_with($v, '58') && strlen($v) === 12) {
                $v = '0' . substr($v, 2);
            } elseif (strlen($v) === 10 && str_starts_with($v, '4')) {
                $v = '0' . $v;
            }
        }

        return $v === '' ? null : $v;
    }

    /**
     * Compara un dato de destino (teléfono, cédula o cuenta) con el de la empresa:
     * exact (igual, o igual en lo que el banco deja ver), near (a 1 o 2 dígitos: error de lectura),
     * unknown (no se ve, la IA no está segura o no tiene forma de ese dato) o different.
     */
    private function compareId(?string $seen, ?string $expected, string $type): string
    {
        if ($seen === null || trim($seen) === '' || str_contains($seen, '?')) {
            return 'unknown';
        }
        $a = $this->clean($seen, $type);
        $b = $this->clean($expected, $type);
        if ($a === null || $b === null) {
            return 'unknown';
        }
        $masked = $this->sameMasked($a, $b);
        if ($masked === true) {
            return 'exact';
        }
        if ($masked === null) {
            return 'unknown';
        }
        if (!str_contains($a, '*') && levenshtein($a, $b) <= 2) {
            return 'near';
        }
        // Largo de un teléfono (04XX + 7), una cédula o una cuenta de 20 dígitos; si no lo tiene, la IA leyó otra cosa
        [$min, $max] = ['phone' => [10, 12], 'id' => [6, 9], 'digits' => [16, 20]][$type];
        $length = strlen($a);

        return $length >= $min && $length <= $max ? 'different' : 'unknown';
    }

    /**
     * true si coinciden, false si no, null si no se puede saber (no se ve o se ve muy poco).
     * Lo tapado con "*" vale por cualquier cosa.
     */
    private function sameMasked(?string $seen, ?string $expected, bool $text = false): ?bool
    {
        if ($seen === null || $expected === null || $seen === '' || $expected === '') {
            return null;
        }
        $seen = $text ? preg_replace('/[•·●]/u', '*', $seen) : $seen;
        if (!str_contains($seen, '*')) {
            return $seen === $expected;
        }
        $visible = strlen(str_replace('*', '', $seen));
        if ($visible < ($text ? 3 : 4)) {
            return null;
        }
        $pattern = implode($text ? '.*' : '[0-9]*', array_map(fn ($part) => preg_quote($part, '/'), explode('*', $seen)));

        return (bool) preg_match('/^' . $pattern . '$/u', $expected);
    }

    private function sameBank(string $seen, string $expected): bool
    {
        $seenNorm = $this->norm($seen);
        if (preg_match('/\b(\d{4})\b/', $expected, $m) && str_contains($seenNorm, $m[1])) {
            return true;
        }
        // "Banco Universal S.A.C.A." solo no dice qué banco es: no se compara
        $generic = ['banco', 'universal', 's', 'a', 'c', 'sa', 'ca', 'saca', 'bank'];
        if (!array_filter(preg_split('/[^a-z0-9]+/', $seenNorm), fn ($w) => $w !== '' && !in_array($w, $generic, true))) {
            return true;
        }
        $name = trim(preg_replace('/\(.*?\)|\d+/', '', $this->norm($expected)));

        return $name !== '' && str_contains($seenNorm, $name);
    }

    private function norm(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', \Illuminate\Support\Str::ascii($s))));
    }

    private function bs(float $n): string
    {
        return number_format($n, 2, ',', '.');
    }

    private function usd(float $n): string
    {
        return number_format($n, 2, '.', ',');
    }

    /**
     * $code: kind, destination, account, bank, amount, overpaid, currency, duplicate, state, date, cash, unreadable
     * (para decidir qué se suaviza y qué se relee: destination, amount y overpaid). overpaid es el "Validado con
     * advertencia" del documento de Fran (§8): la ficha lo muestra con ese nombre. `.223`: store_rate, la tasa del
     * formulario que se alejó (no frena la entrega ni se relee). .244: amount_unknown, el pago en bolívares sin tasa
     * (frena la entrega en «enforce», pero no se relee).
     */
    private function fail(string $text, string $code = 'other'): array
    {
        return ['level' => 'fail', 'text' => $text, 'code' => $code];
    }

    private function warn(string $text, string $code = 'other'): array
    {
        return ['level' => 'warning', 'text' => $text, 'code' => $code];
    }
}

<?php

namespace App\Services\Finance;

use App\Constants\OrderStatus;
use App\Jobs\ReadCourierGuide;
use App\Models\Currency;
use App\Models\FinancialAuditLog;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderCourierCost;
use App\Models\OrderFinancial;
use App\Models\Setting;
use App\Models\User;
use App\Services\Orders\CourierZone;
use App\Services\Storefront\StorefrontRules;
use App\Support\SchemaCheck;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lo que cobró MRW o Zoom por cada encomienda (dueño, 22/12/2026; FICHA-COSTOS-ENCOMIENDAS, paso 1). El pedido dice siempre de dónde
 * sale el número:
 * - «Leído de la guía»: lo que leyó la IA en la foto. En bolívares, con la Binance de ese día, que queda guardada.
 * - «Corregido por el Admin» (o el Gerente): manda sobre todo lo demás; una foto nueva no lo cambia.
 * - «Estimado»: el promedio de esa empresa. Es lo que cuenta mientras se lee, si la IA falla o no hay clave, y si la lectura quedó
 *   «Por revisar» (reasons). Al entregarse, el promedio queda guardado con el pedido: cambiarlo después no lo toca.
 * OrderEconomics lo suma en delivery_cost, una sola vez, y guarda su parte en courier_cost. Desde el 23/12/2026 (pregunta 120) también en
 * el pedido que terminó sin entregarse, pero solo lo que cobraron de verdad (adds): ahí el promedio nunca cuenta.
 */
class CourierCosts
{
    /** De dónde sale el número (order_financials.courier_cost_source). */
    public const GUIDE = 'guide';
    public const CORRECTED = 'corrected';
    public const ESTIMATED = 'estimated';
    public const IN_REVIEW = 'review'; // cuenta el promedio, y hay que mirarlo

    /** Lo que de verdad se pagó: el resto es el promedio. */
    public const REAL = [self::GUIDE, self::CORRECTED];

    /** Lo más que puede costar un envío (USD): el mismo tope del promedio. Sin promedio puesto, lo que pase de esto se revisa. */
    public const MAX_USD = 100;

    /** Quienes corrigen (la ruta también lo exige). */
    public const CORRECTORS = ['Admin', 'Gerente'];

    /** Después de estos minutos «Leyendo la guía» ya no se cree: la cola no la leyó. */
    private const READING_MINUTES = 10;

    /** Si la tabla ya existe (el código puede llegar antes que su migración). */
    public static function ready(): bool
    {
        return SchemaCheck::hasTable('order_courier_costs');
    }

    /** Si ya se puede guardar la guía anterior de un pedido (su columna llega con la migración de «Pagado a MRW y Zoom»). */
    private static function keepsReplaced(): bool
    {
        return SchemaCheck::hasColumn('order_courier_costs', 'replaced');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Cuánto cuenta (lo usa OrderEconomics)

    /**
     * Lo que cuenta por el envío de una encomienda y de dónde sale (PHP puro).
     *
     * @param object|null $row su fila de order_courier_costs
     * @param float|null $fee el promedio de hoy de su empresa (null = falta)
     * @return array{usd: float, source: string}
     */
    public static function value(?object $row, ?float $fee, ?string $company): array
    {
        if ($row !== null && $row->corrected_at !== null && $row->amount_usd !== null) {
            return ['usd' => round((float) $row->amount_usd, 2), 'source' => self::CORRECTED];
        }
        if ($row !== null && $row->status === OrderCourierCost::READ && $row->amount_usd !== null) {
            return ['usd' => round((float) $row->amount_usd, 2), 'source' => self::GUIDE];
        }

        return ['usd' => round(self::kept($row, $company) ?? $fee ?? 0.0, 2),
            'source' => $row?->status === OrderCourierCost::REVIEW ? self::IN_REVIEW : self::ESTIMATED];
    }

    /**
     * Si lo del envío resta en la ganancia (PHP puro): la única regla, para OrderEconomics, la revisión de los números, el pedido y «Caja».
     * Entregado: siempre, aunque sea el promedio. Cancelado o rechazado: solo lo que cobraron de verdad. Abierto: todavía no.
     *
     * @param string $outcome OrderEconomics::outcome()
     */
    public static function adds(string $outcome, string $source): bool
    {
        return match ($outcome) {
            OrderFinancial::DELIVERED => true,
            OrderFinancial::NOT_DELIVERED => in_array($source, self::REAL, true),
            default => false,
        };
    }

    /** El promedio con el que se entregó, el de esa empresa (null = no quedó guardado). */
    public static function kept(?object $row, ?string $company): ?float
    {
        $value = self::estimates($row)[in_array($company, StorefrontRules::COURIERS, true) ? $company : 'all'] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /** Los promedios del día en que se entregó: «all» (sin empresa) y el de cada una, por si después le corrigen la empresa. */
    private static function estimates(?object $row): array
    {
        $kept = $row->estimates ?? null;

        return is_string($kept) ? (json_decode($kept, true) ?: []) : (array) $kept;
    }

    /**
     * Guarda los promedios con los que se entregó cada encomienda. Lo que ya estaba guardado no cambia: solo se completa lo que faltaba.
     *
     * @param array<int, ?object> $rows por order_id, su fila de order_courier_costs (null = todavía no tiene)
     * @param array<string, ?float> $fees los de hoy: «all» y cada empresa
     */
    public static function keepEstimates(array $rows, array $fees): void
    {
        if ($rows === []) {
            return;
        }
        $now = now()->toDateTimeString();
        $fees = array_filter($fees, fn ($v) => $v !== null);
        DB::table('order_courier_costs')->upsert(array_map(fn ($id, $row) => ['order_id' => $id, 'estimates' => json_encode(self::estimates($row) + $fees),
            'created_at' => $now, 'updated_at' => $now], array_keys($rows), $rows), ['order_id'], ['estimates', 'updated_at']);
    }

    /** Dejaron de contar como entregadas: si se vuelven a entregar, vale el promedio de ese día. */
    public static function forgetEstimates(array $orderIds): void
    {
        if ($orderIds !== []) {
            DB::table('order_courier_costs')->whereIn('order_id', $orderIds)->update(['estimates' => null, 'updated_at' => now()]);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // La lectura de la foto

    /**
     * Se subió (o se cambió) la foto de la guía: se manda a leer en segundo plano. Nunca frena la subida: si algo falla aquí, queda en
     * el log y cuenta el promedio. Lo que corrigió una persona no se toca: de la foto nueva solo se lee el número de guía, para que la
     * misma guía no cuente también en otro pedido. La guía que ya se había leído se guarda en `replaced`: si la nueva es otra, por la de
     * antes también cobraron.
     */
    public function photoUploaded(Order $order): void
    {
        try {
            if (!self::ready() || !$order->courier_guide_photo) {
                return;
            }
            $read = (bool) config('services.openai.key');
            $id = OrderCourierCost::firstOrCreate(['order_id' => $order->id])->id;
            // Con la fila apartada: una corrección que entra a la vez no se pierde
            $corrected = DB::transaction(function () use ($id, $order, $read) {
                $row = OrderCourierCost::whereKey($id)->lockForUpdate()->firstOrFail();
                $clean = ['guide_company' => null, 'guide_number' => null, 'updated_at' => now()];
                if ($row->corrected_at === null) {
                    $clean += ['photo' => $order->courier_guide_photo, 'status' => $read ? OrderCourierCost::PENDING : OrderCourierCost::OFF,
                        'amount' => null, 'currency' => null, 'rate' => null, 'amount_usd' => null, 'reasons' => null, 'read' => null, 'read_at' => null];
                    // la de cobro a destino no la pagamos nosotros: si la cambian por una pagada, no queda nada por sumar
                    if ($row->guide_number !== null && !self::isCollect($row->read) && self::keepsReplaced()) {
                        $clean['replaced'] = json_encode(self::withReplaced($row));
                    }
                }
                OrderCourierCost::whereKey($id)->update($clean);

                return $row->corrected_at !== null;
            });
            if (!$corrected) {
                OrderEconomics::markStale($order->id);
            }
            if ($read) {
                ReadCourierGuide::dispatch($order->id, $order->courier_guide_photo)->afterCommit();
            }
            ShippingFunds::touched($order->id);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Las guías que tuvo antes ese pedido, con la que se va a borrar (un número que ya estaba se reemplaza). */
    private static function withReplaced(OrderCourierCost $row): array
    {
        $dated = ($row->dated['number'] ?? null) === $row->guide_number ? $row->dated['day'] : null;

        return [...self::withoutNumber($row->replaced, $row->guide_number), ['number' => $row->guide_number, 'company' => $row->guide_company,
            'day' => $dated ?? ($row->read_at ?? now())->toDateString(), 'amount' => $row->amount, 'currency' => $row->currency, 'rate' => $row->rate,
            'usd' => $row->status === OrderCourierCost::READ ? $row->amount_usd : null, 'at' => now()->toDateTimeString()]];
    }

    private static function withoutNumber(?array $replaced, string $number): array
    {
        return array_values(array_filter($replaced ?? [], fn ($r) => ($r['number'] ?? null) !== $number));
    }

    /**
     * Las guías de antes que todavía hay que sumar: las que llegaron después de la última corrección (corregir el pedido las resuelve).
     *
     * @return list<array{number: string, usd: ?float}>
     */
    public static function replacedPending(?OrderCourierCost $row): array
    {
        return array_values(array_filter($row?->replaced ?? [], fn ($r) => $row->corrected_at === null || Carbon::parse($r['at'])->gt($row->corrected_at)));
    }

    /** Si lo que leyó la IA es una guía de cobro a destino: la pagaría el cliente (dueño, 30/12/2026). */
    public static function isCollect(?array $read): bool
    {
        return ($read['is_guide'] ?? false) && ($read['pays'] ?? null) === CourierGuideReader::COLLECT;
    }

    /** Si su guía, tal como está hoy, es de cobro a destino y nadie la ha corregido. */
    public static function awaitsCollect(?OrderCourierCost $row): bool
    {
        return $row !== null && $row->corrected_at === null && self::isCollect($row->read);
    }

    /** Si la IA todavía está leyendo su guía. */
    public static function isReading(?OrderCourierCost $row): bool
    {
        return $row !== null && $row->corrected_at === null && $row->status === OrderCourierCost::PENDING
            && (bool) $row->updated_at?->gt(now()->subMinutes(self::READING_MINUTES));
    }

    /** Si esa foto todavía espera su lectura: sigue siendo la del pedido. */
    public function waiting(int $orderId, string $photo): bool
    {
        return self::ready() && $this->reading($orderId, $photo)->exists() && Order::whereKey($orderId)->value('courier_guide_photo') === $photo;
    }

    /** La fila que espera esa foto (la corregida guarda la foto que había al corregir: puede ser otra). */
    private function reading(int $orderId, string $photo): Builder
    {
        return OrderCourierCost::where('order_id', $orderId)->where(fn ($q) => $q->where('photo', $photo)->orWhereNotNull('corrected_at'));
    }

    /** Guarda lo que leyó la IA y decide si vale o queda «Por revisar». Si una persona ya corrigió el monto, solo el número de guía. */
    public function record(int $orderId, string $photo, array $read): void
    {
        $order = Order::find($orderId);
        if (!$order || !$this->waiting($orderId, $photo)) {
            return;
        }
        // Primero el número de guía, solo: si dos pedidos con la misma guía se leen a la vez, al menos uno ve al otro
        $this->reading($orderId, $photo)->update(['guide_number' => $read['number'], 'guide_company' => $read['company']]);

        DB::transaction(function () use ($order, $photo, $read) {
            $row = $this->reading($order->id, $photo)->lockForUpdate()->first();
            if (!$row) {
                return;
            }
            $dated = self::dated($row, $read['number'], $order);
            if ($read['number'] !== null && !in_array('el número de guía', $read['unsure'], true)) {
                $row->dated = $dated;
            }
            if ($read['number'] !== null && $row->replaced) {
                $row->replaced = self::withoutNumber($row->replaced, $read['number']) ?: null; // era una foto mejor de la misma guía
            }
            if ($read['number'] !== null && $row->pay_skip && ($row->pay_skip['number'] ?? null) === null) {
                $row->pay_skip = ['number' => $read['number']] + $row->pay_skip; // la marcó antes de que se leyera (CourierAutoPay)
            }
            if ($row->corrected_at !== null) {
                $row->save();

                return;
            }
            // la primera lectura dijo sin dudas «cobro a destino» y la de respaldo dice que no: lo mira una persona
            if (self::isCollect($row->read) && !in_array(CourierGuideReader::UNSURE_PAID, $row->read['unsure'] ?? [], true)
                && !self::isCollect($read) && !in_array(CourierGuideReader::UNSURE_PAID, $read['unsure'], true)) {
                $read['unsure'][] = CourierGuideReader::UNSURE_PAID;
                $read['secure'] = false;
            }
            $currency = in_array($read['currency'], ['USD', 'VES'], true) ? $read['currency'] : null;
            $rate = $currency === 'VES' ? $dated['rate'] : null;
            $row->fill(['amount' => $read['amount'], 'currency' => $currency, 'rate' => $rate,
                'amount_usd' => $currency !== null ? self::usd($read['amount'], $currency, $rate) : null, 'read' => $read, 'read_at' => now()]);
            $this->decide($row, $order);
        });
        OrderEconomics::markStale($orderId);
        ShippingFunds::touched($orderId);
    }

    /** La IA no pudo con esa foto (después de sus intentos): cuenta el promedio. */
    public function failed(int $orderId, string $photo): void
    {
        if (self::ready()) {
            OrderCourierCost::where('order_id', $orderId)->where('photo', $photo)->whereNull('corrected_at')->where('status', OrderCourierCost::PENDING)
                ->update(['status' => OrderCourierCost::ERROR, 'updated_at' => now()]);
            ShippingFunds::touched($orderId);
        }
    }

    /** Cambió la empresa del pedido (MRW o Zoom): lo ya leído se revisa otra vez contra la nueva, sin llamar a la IA. */
    public function companyChanged(Order $order): void
    {
        try {
            if (!self::ready()) {
                return;
            }
            $row = OrderCourierCost::where('order_id', $order->id)->whereNull('corrected_at')
                ->whereIn('status', [OrderCourierCost::READ, OrderCourierCost::REVIEW])->first();
            if ($row) {
                $this->decide($row, $order);
                OrderEconomics::markStale($order->id); // después: si el recálculo pasó en medio, vuelve a pasar
            }
            ShippingFunds::touched($order->id);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function decide(OrderCourierCost $row, Order $order): void
    {
        // Contra el promedio que cuenta en ese pedido: el del día en que se entregó o, si no se ha entregado, el de hoy
        $company = $order->courier_company ?? $row->guide_company;
        $reasons = self::reasons((array) $row->read, $row->amount_usd, $order->courier_company, self::kept($row, $company) ?? CourierZone::feeUsd($company),
            self::repeatedIn($row));
        $row->fill(['reasons' => $reasons ?: null, 'status' => $reasons === [] ? OrderCourierCost::READ : OrderCourierCost::REVIEW])->save();
    }

    /** El otro pedido que ya tiene ese número de guía (si en uno no se vio la empresa, igual es la misma guía). Null = ninguno. */
    public static function repeatedIn(OrderCourierCost $row): ?string
    {
        if ($row->guide_number === null) {
            return null;
        }

        return DB::table('order_courier_costs as c')->join('orders as o', 'o.id', '=', 'c.order_id')->where('c.guide_number', $row->guide_number)
            ->when($row->guide_company !== null, fn ($q) => $q->where(fn ($w) => $w->where('c.guide_company', $row->guide_company)->orWhereNull('c.guide_company')))
            ->where('c.order_id', '!=', $row->order_id)->orderBy('c.order_id')->value('o.name');
    }

    /**
     * El día y la tasa de esa guía. Si la foto nueva trae el mismo número que ya se había leído, son los de la primera foto: una foto
     * mejor de la misma guía no cambia lo que se pagó.
     *
     * @return array{number: ?string, day: string, rate: ?float}
     */
    private static function dated(OrderCourierCost $row, ?string $number, Order $order): array
    {
        $day = $order->courier_guide_at ?? now();
        if ($number !== null && ($row->dated['number'] ?? null) === $number) {
            if (($row->dated['rate'] ?? null) !== null) {
                return ['rate' => (float) $row->dated['rate']] + $row->dated;
            }
            $day = Carbon::parse($row->dated['day']);
        }

        return ['number' => $number, 'day' => $day->toDateString(), 'rate' => self::rateOn($day)];
    }

    /** La tasa con la que se pasa a dólares lo que escribe una persona: la que ya tiene esa foto o, si la cambiaron, la de su guía. */
    private static function rateFor(?OrderCourierCost $row, Order $order): ?float
    {
        if ($row === null) {
            return self::rateOn($order->courier_guide_at ?? now());
        }

        return $row->rate && $row->photo === $order->courier_guide_photo ? $row->rate : self::dated($row, $row->guide_number, $order)['rate'];
    }

    /**
     * Por qué una lectura no vale sola (vacío = vale). PHP puro.
     *
     * @param array $read de CourierGuideReader::parse
     * @param float|null $usd lo leído, en dólares (null = sin monto, sin tasa u otra moneda)
     * @param float|null $average el promedio de esa empresa
     * @param string|null $repeated el pedido que ya tiene ese número de guía
     * @return list<array{key: string, text: string}>
     */
    public static function reasons(array $read, ?float $usd, ?string $orderCompany, ?float $average, ?string $repeated): array
    {
        $out = [];
        $add = function (string $key, string $text) use (&$out) {
            $out[] = ['key' => $key, 'text' => $text];
        };
        if (!($read['is_guide'] ?? false)) {
            $add('not_guide', 'La foto no parece una guía de MRW o Zoom.');

            return $out;
        }
        $unsure = $read['unsure'] ?? [];
        // Dueño, 30/12/2026: «la guía no puede ser de cobro a destino». Aunque se lea con dudas, no se paga ni se descuenta sola
        if (self::isCollect($read)) {
            $add('collect', 'La guía es de cobro a destino: el envío lo pagaría el cliente al retirar. No se paga ni se descuenta.');
            $unsure = array_values(array_diff($unsure, [CourierGuideReader::UNSURE_PAID]));
        }
        if (($read['amount'] ?? null) === null) {
            $add('no_price', 'La guía no muestra un precio que se pueda leer.');
            $unsure = array_values(array_diff($unsure, ['el monto']));
        } elseif (($read['currency'] ?? null) === 'otra') {
            $add('currency', 'El precio no está en bolívares ni en dólares.');
        } elseif ($usd === null && ($read['currency'] ?? null) === 'VES') {
            $add('no_rate', 'Falta la tasa Binance de ese día para pasarlo a dólares.');
        }
        if ($unsure !== []) {
            $add('unsure', 'No se lee con seguridad ' . (count($unsure) > 1 ? implode(', ', array_slice($unsure, 0, -1)) . ' ni ' : '') . end($unsure) . '.');
        }
        $company = $read['company'] ?? null;
        if ($company === 'otra') {
            $add('company', 'La guía no es de MRW ni de Zoom.');
        } elseif ($company !== null && $orderCompany && $company !== $orderCompany) {
            $add('company', "La guía es de {$company} y el pedido dice {$orderCompany}.");
        }
        if ($repeated !== null) {
            $add('repeated', "Ese número de guía ya está en el pedido {$repeated}.");
        }
        if ($usd !== null && $usd < 0.01) {
            $add('zero', 'En dólares da $0,00: puede ser otro monto u otra moneda.');
        }
        if ($usd !== null && $average !== null && $average > 0 && $usd > 2 * $average + 0.004) {
            $add('double', 'Son ' . self::money($usd) . ': más del doble del promedio (' . self::money($average) . ').');
        } elseif ($usd !== null && $usd > self::MAX_USD) {
            $add('double', 'Son ' . self::money($usd) . ': es mucho para un envío.');
        }

        return $out;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // La corrección de una persona

    /** El Admin o el Gerente escribe lo que costó de verdad, con su motivo. Queda en el historial del pedido y en la auditoría. */
    public function correct(Order $order, float $amount, string $currency, string $reason, User $user): OrderCourierCost
    {
        $role = (string) $user->role?->description;
        if (!in_array($role, self::CORRECTORS, true)) {
            throw new InvalidArgumentException('Solo el Admin o el Gerente corrigen lo que cobró MRW o Zoom.');
        }
        if (!$order->courier_shipment) {
            throw new InvalidArgumentException('Esta orden no es una encomienda.');
        }
        OrderCourierCost::firstOrCreate(['order_id' => $order->id]);

        $row = DB::transaction(function () use ($order, $amount, $currency, $reason, $user, $role) {
            $row = OrderCourierCost::where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            $before = self::value($row, CourierZone::feeUsd($order->courier_company), $order->courier_company);
            $beforeText = self::money($before['usd']) . ', ' . lcfirst(self::label($before['source'], $row->corrected_role));
            if (self::outcome($order) === OrderFinancial::NOT_DELIVERED && !self::adds(OrderFinancial::NOT_DELIVERED, $before['source'])) {
                $before['usd'] = null; // sin entregarse, el promedio no contaba: antes no se sabía
                $beforeText = 'no se sabía';
            }
            $rate = $currency === 'VES' ? self::rateFor($row, $order) : null;
            $usd = self::usd($amount, $currency, $rate);
            if ($usd === null) {
                throw new InvalidArgumentException('Falta la tasa Binance de ese día: escribe el monto en dólares.');
            }
            if ($usd > self::MAX_USD) {
                throw new InvalidArgumentException('Son ' . self::money($usd) . ': un envío no puede pasar de ' . self::money(self::MAX_USD) . '. Revisa el monto y la moneda.');
            }
            $row->fill(['amount' => round($amount, 2), 'currency' => $currency, 'rate' => $rate, 'amount_usd' => $usd, 'photo' => $order->courier_guide_photo,
                'corrected_by' => $user->id, 'corrected_role' => $role, 'corrected_at' => now(), 'correction_reason' => $reason])->save();
            FinancialAuditLog::record('courier_cost_corrected', 'order', $order->id, $before,
                ['usd' => $usd, 'source' => self::CORRECTED, 'amount' => round($amount, 2), 'currency' => $currency, 'rate' => $rate], $reason, $user->id);
            OrderActivityLog::create(['order_id' => $order->id, 'user_id' => $user->id, 'action' => 'courier_cost_corrected',
                'description' => 'Corrigió lo que cobró ' . ($order->courier_company ?: 'MRW o Zoom') . ': ' . self::money($usd) . ' (antes, ' . $beforeText
                    . "). Motivo: {$reason}"]);

            return $row;
        });
        OrderEconomics::markStale($order->id); // con la corrección ya guardada, para que el recálculo la vea
        ShippingFunds::touched($order->id);

        return $row;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lo que se ve en el pedido (solo Admin y Gerente)

    /** Cómo terminó el pedido, igual que en OrderEconomics::outcome(): la venta no reportada ya cobrada cuenta como entregada. */
    public static function outcome(Order $order): string
    {
        $status = $order->status?->description;

        return match (true) {
            $status === OrderStatus::ENTREGADO || $order->unreported_sale_at !== null => OrderFinancial::DELIVERED,
            in_array($status, [OrderStatus::CANCELADO, OrderStatus::RECHAZADO], true) => OrderFinancial::NOT_DELIVERED,
            default => OrderFinancial::OPEN,
        };
    }

    /** Lo mismo, para las pantallas: «yes» (entregado), «later» (no ha terminado) o «no» (no se entregó: resta solo lo que cobraron de verdad). */
    public static function counts(Order $order): string
    {
        return match (self::outcome($order)) {
            OrderFinancial::DELIVERED => 'yes',
            OrderFinancial::NOT_DELIVERED => 'no',
            default => 'later',
        };
    }

    public function payload(Order $order): ?array
    {
        if (!$order->courier_shipment || !self::ready()) {
            return null;
        }
        $row = OrderCourierCost::with('corrector:id,names')->where('order_id', $order->id)->first();
        $company = $order->courier_company;
        $fee = CourierZone::id() !== null ? CourierZone::feeUsd($company) : null;
        $value = self::value($row, $fee, $company);
        $corrected = $value['source'] === self::CORRECTED;
        $real = in_array($value['source'], self::REAL, true);

        return [
            'company' => $company,
            'usd' => $value['usd'],
            'source' => $value['source'],
            'label' => self::label($value['source'], $row?->corrected_role),
            // sin promedio puesto y sin guía leída no hay ningún número: nunca se dice que costó $0
            'missing' => !$real && $fee === null && self::kept($row, $company) === null,
            'counts' => self::counts($order),
            'adds' => self::adds(self::outcome($order), $value['source']),
            'has_guide' => $order->courier_guide_photo !== null,
            'reading' => self::isReading($row),
            'note' => match (true) {
                $real, $row === null => null,
                $row->status === OrderCourierCost::OFF => 'La lectura automática de guías está apagada.',
                $row->status === OrderCourierCost::ERROR => 'La IA no pudo leer la guía.',
                $row->status === OrderCourierCost::PENDING && !self::isReading($row) => 'La guía todavía no se pudo leer.',
                default => null,
            },
            'reasons' => $corrected ? [] : array_column($row?->reasons ?? [], 'text'),
            // lo que hay a mano: lo que vale, o lo que se leyó y espera revisión
            'amount' => $row?->amount, 'currency' => $row?->currency, 'rate' => $row?->rate, 'amount_usd' => $row?->amount_usd,
            'guide_number' => $row?->guide_number,
            'rate_for_day' => self::rateFor($row, $order),
            // corregido no queda «Por revisar»: si la misma guía está en otro pedido, solo se avisa
            'repeated_in' => $corrected ? self::repeatedIn($row) : null,
            'corrected' => $corrected ? ['by' => $row->corrector?->names, 'at' => $row->corrected_at?->format('Y-m-d H:i'), 'reason' => $row->correction_reason] : null,
            'photo_changed' => $corrected && $order->courier_guide_photo !== null && $row->photo !== $order->courier_guide_photo,
            'history' => FinancialAuditLog::with('user:id,names')->where('action', 'courier_cost_corrected')->where('subject_type', 'order')
                ->where('subject_id', $order->id)->orderByDesc('id')->limit(20)->get()->map(fn (FinancialAuditLog $l) => [
                    'at' => $l->created_at?->format('Y-m-d H:i'), 'user' => $l->user?->names, 'before_usd' => isset($l->before['usd']) ? (float) $l->before['usd'] : null,
                    'after_usd' => (float) ($l->after['usd'] ?? 0), 'reason' => $l->reason])->all(),
        ];
    }

    /** De dónde sale el número, como se le dice al dueño. Lo que está «Por revisar» cuenta el promedio: también es «Estimado». */
    public static function label(?string $source, ?string $role = null): string
    {
        return match ($source) {
            self::GUIDE => 'Leído de la guía',
            self::CORRECTED => 'Corregido por el ' . ($role ?: 'Admin'),
            default => 'Estimado',
        };
    }

    /** La Binance de ese día: la última que se guardó hasta el final de ese día. Null si no hay ninguna. */
    public static function rateOn(CarbonInterface $day): ?float
    {
        $rate = (float) Currency::where('description', 'binance_usd')->where('created_at', '<=', $day->copy()->endOfDay())
            ->orderByDesc('created_at')->orderByDesc('id')->value('value');
        $rate = $rate > 0 ? $rate : (float) (Setting::get('rate_binance_usd', 0) ?: 0);

        return $rate > 0 ? $rate : null;
    }

    private static function usd(?float $amount, string $currency, ?float $rate): ?float
    {
        return match (true) {
            $amount === null => null,
            $currency === 'USD' => round($amount, 2),
            $rate !== null && $rate > 0 => round($amount / $rate, 2),
            default => null,
        };
    }

    private static function money(float $v): string
    {
        return '$' . number_format($v, 2, ',', '.');
    }
}

<?php

namespace App\Services\Clients;

use App\Constants\OrderStatus;
use App\Models\CompanyAccount;
use App\Models\Order;
use App\Models\PayNotice;
use App\Models\Setting;
use App\Services\Payments\PaymentAccounts;
use App\Support\SchemaCheck;
use Illuminate\Support\Carbon;

/**
 * CLIENTE · S9 «El cliente sabe a quién pagar» (estudio de la seguridad del inventario; dueño, 15/12/2026: «Solo pago móvil»,
 * al pasar a «En ruta»). El motorizado ya no es el único que le dice al cliente a qué cuenta pagar:
 * - Cuando un pedido que paga por pago móvil pasa a «En ruta», el cliente recibe `antes_de_recibir_pago_movil`: la cuenta de la
 *   tienda en una línea (banco · teléfono · cédula) y el monto en bolívares, calculado por el sistema al mandarlo («Nunca» el
 *   monto en dólares, la tasa del día ni el BCV). La guía del producto no va (es el delivery normal contra entrega).
 * - Uno por pedido y cuenta: si el Admin le cambia la cuenta mientras va en camino, sale otra vez con la nueva (si está en
 *   «Novedades» o programado, sale en la próxima «En ruta»). No va a encomiendas ni a quien ya pagó por adelantado. Si cuando
 *   le toca el pedido ya no va en camino (se entregó, se canceló, volvió con una novedad…), no sale.
 * - La cuenta tiene que estar activa: si el dueño la desactivó, el pedido recibe otra activa (como al repartir las cuentas) y
 *   queda en su historial. Con --dry-run no se le da ninguna: solo se dice cuál le tocaría.
 * - Con «Avisar al cliente antes de recibir» apagado (al publicar queda encendido: lo apaga el dueño), o sin la plantilla «Activa» en Meta, no se manda nada y
 *   queda dicho por qué.
 * Sale en el minuto siguiente (el comando `clientes:mensajes`), a cualquier hora: el pedido ya va en camino.
 * CLIENTE (revisión 2): si paga por pago móvil y cuánto se mira en los pagos que dejó la vendedora (pay_notice_bases), no en
 * lo que cambie la agencia o el repartidor antes de salir (rememberBasis). Sin base (pedidos de antes), los del pedido.
 */
class PayNotices
{
    public function __construct(private ClientTemplates $templates, private PaymentAccounts $accounts)
    {
    }

    public function onStatusChange(Order $order, string $to): ?PayNotice
    {
        if ($to !== OrderStatus::EN_RUTA || !SchemaCheck::hasTable('pay_notices') || !ClientTemplates::on('pay')) {
            return null;
        }

        return $this->queue($order);
    }

    /** Mientras va en camino («ya va en camino» es verdad). */
    public const ON_THE_WAY = [OrderStatus::EN_RUTA, OrderStatus::ASIGNADO_A_REPARTIDOR];

    /**
     * El Admin le cambió la cuenta a un pedido que ya recibió el aviso: si va en camino, sale otra vez con la nueva. Si no
     * (Novedades, programado…), no: «ya va en camino» sería mentira; sale con la nueva en su próxima «En ruta».
     */
    public function onAccountChanged(Order $order): ?PayNotice
    {
        if (!SchemaCheck::hasTable('pay_notices') || !ClientTemplates::on('pay')
            || !PayNotice::where('order_id', $order->id)->where('status', 'sent')->exists()) {
            return null;
        }
        $order->loadMissing('status');

        return in_array($order->status?->description, self::ON_THE_WAY, true) ? $this->queue($order) : null;
    }

    private function queue(Order $order): ?PayNotice
    {
        if (!self::paysByPagoMovil($order) || PayNotice::where('order_id', $order->id)->where('status', 'pending')->exists()) {
            return null;
        }
        // La siguiente salida del mismo pedido, con la misma cuenta, no lo repite
        if ($order->payment_account_id && PayNotice::where('order_id', $order->id)->where('status', 'sent')
            ->where('payment_account_id', $order->payment_account_id)->exists()) {
            return null;
        }

        return PayNotice::create(['order_id' => $order->id, 'payment_account_id' => $order->payment_account_id, 'status' => 'pending']);
    }

    /**
     * La cuenta que se le manda: la del pedido si está activa. Si no tiene, o la desactivaron, le da una activa (la que le toca
     * por el reparto, y queda en su historial). Con $dryRun no le da nada: solo dice cuál le tocaría.
     */
    private function account(Order $order, bool $dryRun): ?CompanyAccount
    {
        $current = $order->payment_account_id ? CompanyAccount::find($order->payment_account_id) : null;
        if ($current && $current->is_active) {
            return $current;
        }
        if ($dryRun) {
            return $this->accounts->suggest();
        }
        if (!$current) {
            return $this->accounts->ensure($order);
        }
        $new = $this->accounts->suggest();
        if ($new) {
            $this->accounts->change($order, $new, null);
        }

        return $new;
    }

    /**
     * Si el cliente le paga al recibir por pago móvil (no la encomienda ni lo que ya pagó por adelantado). CLIENTE (revisión 2):
     * por lo que dejó la vendedora (la base) o por lo que tiene ahora: si la agencia le quita el pago móvil antes de «En ruta»,
     * el aviso igual sale; si lo agrega (el cliente decidió pagar así), también.
     */
    public static function paysByPagoMovil(Order $order): bool
    {
        return !$order->courier_shipment && !$order->prepaid_at
            && (self::basis($order)?->isNotEmpty() || $order->payments()->where('method', PaymentAccounts::METHOD)->where('amount', '>', 0)->exists());
    }

    /** Los roles que entregan: lo que ellos guardan en los pagos no cambia la base del aviso. */
    public const DELIVERY_ROLES = ['Agencia', 'Repartidor'];

    /**
     * CLIENTE (revisión 2): al guardar los pagos (PUT /orders/{id}/payment), lo que deja la vendedora (o el Admin, el Gerente o
     * el Master) queda como la base del aviso «Antes de recibir». Lo que guarda la agencia o el repartidor no: así no puede
     * cambiar «Pago Móvil» por «Dólares», ni bajar el monto, para que el cliente no reciba la cuenta de la tienda o reciba otro
     * monto. Si falla, los pagos igual quedan guardados (el aviso usa los pagos del pedido, como antes).
     */
    public static function rememberBasis(Order $order, ?\App\Models\User $by): void
    {
        if (!SchemaCheck::hasTable('pay_notice_bases') || in_array($by?->role?->description, self::DELIVERY_ROLES, true)) {
            return;
        }
        $payments = $order->payments()->where('method', PaymentAccounts::METHOD)->where('amount', '>', 0)->get()
            ->map(fn ($p) => ['amount' => (float) $p->amount, 'rate' => $p->rate !== null ? (float) $p->rate : null,
                'binance_usd_rate' => $p->binance_usd_rate !== null ? (float) $p->binance_usd_rate : null])->values()->all();
        \Illuminate\Support\Facades\DB::table('pay_notice_bases')->updateOrInsert(['order_id' => $order->id],
            ['payments' => json_encode($payments), 'saved_by' => $by?->id, 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Los pagos por pago móvil que dejó la vendedora, o null si nunca los guardó ella (entonces vale lo que tiene el pedido). */
    public static function basis(Order $order): ?\Illuminate\Support\Collection
    {
        if (!SchemaCheck::hasTable('pay_notice_bases')) {
            return null;
        }
        $row = \Illuminate\Support\Facades\DB::table('pay_notice_bases')->where('order_id', $order->id)->value('payments');
        $decoded = $row !== null ? json_decode((string) $row, true) : null;

        return is_array($decoded) ? collect($decoded)->filter(fn ($p) => is_array($p) && (float) ($p['amount'] ?? 0) > 0)->values() : null;
    }

    /** @return array{sent: int, skipped: int, failed: int, items: list<string>} */
    public function run(bool $dryRun = false): array
    {
        $out = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'items' => []];
        if (!SchemaCheck::hasTable('pay_notices')) {
            return $out;
        }
        foreach (PayNotice::where('status', 'pending')->orderBy('id')->limit(100)->get() as $notice) {
            $order = Order::with(['status', 'client'])->find($notice->order_id);
            $status = $order?->status?->description;
            $why = match (true) {
                !$order => 'El pedido ya no existe.',
                !ClientTemplates::on('pay') => 'Se apagó «Avisar al cliente antes de recibir» antes de que saliera.',
                in_array($status, PaymentAccounts::CLOSED, true) => "El pedido ya está en «{$status}».",
                !in_array($status, self::ON_THE_WAY, true) => "El pedido ya no va en camino (está en «{$status}»): sale en su próxima «En ruta».",
                !self::paysByPagoMovil($order) => 'El pedido ya no se paga por pago móvil al recibir.',
                $notice->created_at && $notice->created_at->lt(now()->subDay()) => 'Pasó más de un día sin poder mandarlo.',
                default => null,
            };
            if ($why === null && !($template = $this->templates->status(ClientTemplates::PAY))['active']) {
                if (!empty($template['unreachable'])) {
                    // CLIENTE (revisión): Meta no contestó un momento: espera al minuto siguiente (vence al día, como siempre)
                    $out['items'][] = "{$order->name}: esperando a que Meta conteste";
                    continue;
                }
                $why = 'La plantilla «' . ClientTemplates::PAY . "» no está «Activa» en Meta ({$template['status']}): no se mandó nada.";
            }
            $account = $why === null ? $this->account($order, $dryRun) : null;
            if ($why === null && !$account) {
                $why = 'No hay una cuenta de pago móvil activa para darle al pedido.';
            }
            $bs = $why === null ? self::amountBs($order) : 0.0;
            if ($why === null && $bs <= 0) {
                $why = 'No se pudo calcular el monto en bolívares (falta la tasa).';
            }
            if ($why !== null) {
                $out['items'][] = "{$order?->name}: no sale ({$why})";
                $dryRun ?: $notice->update(['status' => 'skipped', 'reason' => mb_substr($why, 0, 300)]);
                $out['skipped']++;
                continue;
            }
            $out['items'][] = "{$order->name}: la cuenta de la tienda";
            if ($dryRun) {
                continue;
            }
            [$message, $waId, $error] = $this->templates->send($order, (string) $order->client?->phone, ClientTemplates::PAY,
                [ClientTemplates::firstName($order), ClientTemplates::products($order), self::accountLine($account), self::bs($bs)]);
            $notice->update(['payment_account_id' => $account->id, 'amount_bs' => $bs, 'message_id' => $message->id,
                'status' => $waId ? 'sent' : 'failed', 'sent_at' => $waId ? now() : null, 'reason' => $waId ? null : mb_substr("No salió por WhatsApp: {$error}", 0, 300)]);
            $out[$waId ? 'sent' : 'failed']++;
        }

        return $out;
    }

    /**
     * Lo que paga por pago móvil, en bolívares: cada pago por su tasa (la del pago, la de Binance que guardó o la de Binance del
     * sistema de este momento). Es el mismo monto que copia la agencia y que busca la conciliación.
     */
    public static function amountBs(Order $order): float
    {
        // la misma cuenta de la conciliación (PaymentAccountRules::orderBs); el pago sin ninguna tasa guardada, con la de ahora.
        // CLIENTE (revisión 2): con los pagos que dejó la vendedora, si los guardó ella (no los que cambió la agencia)
        $today = (float) (Setting::get('rate_binance_usd') ?? 0);
        $basis = self::basis($order);
        $source = $basis !== null && $basis->isNotEmpty()
            ? $basis->map(fn (array $p) => (object) ['method' => PaymentAccounts::METHOD, 'amount' => $p['amount'] ?? 0, 'rate' => $p['rate'] ?? null, 'binance_usd_rate' => $p['binance_usd_rate'] ?? null])
            : $order->payments()->where('method', PaymentAccounts::METHOD)->get();
        $payments = $source
            ->map(fn ($p) => ['method' => $p->method, 'amount' => (float) $p->amount, 'rate' => (float) $p->rate ?: ((float) $p->binance_usd_rate ?: $today)]);

        return \App\Services\Payments\PaymentAccountRules::orderBs($payments);
    }

    /**
     * La cuenta en una sola línea, como la pidió el dueño: «banco · teléfono · cédula» («Banesco · 04141234567 · V-12345678»).
     * Se toman por el nombre de cada dato (Banco; Teléfono; Cédula, RIF o C.I.); el titular y lo demás no van. Si la cuenta no
     * tiene ninguno de esos nombres, van todos sus datos menos el titular.
     */
    public static function accountLine(CompanyAccount $account): string
    {
        $details = collect((array) $account->details)->filter(fn ($d) => is_array($d) && trim((string) ($d['value'] ?? '')) !== '')->values();
        $label = fn ($d) => mb_strtolower(\Illuminate\Support\Str::ascii((string) ($d['label'] ?? '')));
        $parts = [];
        foreach (['/banco|bank/', '/tel|celular|movil|phone/', '/cedula|rif|\bc\.?\s?i\b|documento/'] as $pattern) {
            $hit = $details->first(fn ($d) => preg_match($pattern, $label($d)) && !in_array(trim((string) $d['value']), $parts, true));
            if ($hit) {
                $parts[] = trim((string) $hit['value']);
            }
        }
        if ($parts === []) {
            $parts = $details->reject(fn ($d) => str_contains($label($d), 'titular'))->map(fn ($d) => trim((string) $d['value']))->all();
        }

        return mb_substr($parts === [] ? (string) $account->name : implode(' · ', $parts), 0, 200);
    }

    /** 4000 → «4.000,00» (el formato de Venezuela). */
    public static function bs(float $bs): string
    {
        return number_format($bs, 2, ',', '.');
    }

    /** Para el pedido (el dueño y la vendedora): «El cliente recibió la cuenta de la tienda: 14/12 10:05». */
    public function forOrder(Order $order): ?array
    {
        if (!SchemaCheck::hasTable('pay_notices')) {
            return null;
        }
        $n = PayNotice::where('order_id', $order->id)->latest('id')->first();
        if (!$n) {
            return null;
        }

        return [
            'status' => $n->status,
            'sent_at' => $n->sent_at ? Carbon::parse($n->sent_at)->setTimezone(config('app.timezone'))->format('d/m H:i') : null,
            'account' => $n->payment_account_id ? CompanyAccount::whereKey($n->payment_account_id)->value('name') : null,
            'reason' => $n->reason,
        ];
    }
}

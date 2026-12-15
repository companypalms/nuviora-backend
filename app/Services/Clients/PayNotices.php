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
 * - Uno por pedido y cuenta: si el Admin le cambia la cuenta, sale otra vez con la nueva. No va a encomiendas ni a quien ya
 *   pagó por adelantado. Si el pedido ya se entregó, se canceló o se rechazó cuando le toca, no sale.
 * - Con «Avisar al cliente antes de recibir» apagado (nace apagado), o sin la plantilla «Activa» en Meta, no se manda nada y
 *   queda dicho por qué.
 * Sale en el minuto siguiente (el comando `clientes:mensajes`), a cualquier hora: el pedido ya va en camino.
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

    /** El Admin le cambió la cuenta a un pedido que ya recibió el aviso y sigue abierto: sale otra vez, con la nueva. */
    public function onAccountChanged(Order $order): ?PayNotice
    {
        if (!SchemaCheck::hasTable('pay_notices') || !ClientTemplates::on('pay')
            || !PayNotice::where('order_id', $order->id)->where('status', 'sent')->exists()) {
            return null;
        }
        $order->loadMissing('status');

        return in_array($order->status?->description, PaymentAccounts::CLOSED, true) ? null : $this->queue($order);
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

    /** Si el cliente le paga al recibir por pago móvil (no la encomienda ni lo que ya pagó por adelantado). */
    public static function paysByPagoMovil(Order $order): bool
    {
        return !$order->courier_shipment && !$order->prepaid_at
            && $order->payments()->where('method', PaymentAccounts::METHOD)->where('amount', '>', 0)->exists();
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
                !self::paysByPagoMovil($order) => 'El pedido ya no se paga por pago móvil al recibir.',
                $notice->created_at && $notice->created_at->lt(now()->subDay()) => 'Pasó más de un día sin poder mandarlo.',
                default => null,
            };
            if ($why === null && !($template = $this->templates->status(ClientTemplates::PAY))['active']) {
                $why = 'La plantilla «' . ClientTemplates::PAY . "» no está «Activa» en Meta ({$template['status']}): no se mandó nada.";
            }
            $account = $why === null ? $this->accounts->ensure($order) : null;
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
        $today = (float) (Setting::get('rate_binance_usd') ?? 0);
        $bs = 0.0;
        foreach ($order->payments()->where('method', PaymentAccounts::METHOD)->get() as $p) {
            $bs += (float) $p->amount * ((float) $p->rate ?: ((float) $p->binance_usd_rate ?: $today));
        }

        return round($bs, 2);
    }

    /** La cuenta en una sola línea, como está en «Tasa y pagos › Cuentas»: «Banesco · 04141234567 · V-12345678». */
    public static function accountLine(CompanyAccount $account): string
    {
        $values = collect((array) $account->details)->filter(fn ($d) => is_array($d) && trim((string) ($d['value'] ?? '')) !== '')
            ->map(fn ($d) => trim((string) $d['value']))->values();

        return mb_substr($values->isEmpty() ? (string) $account->name : $values->implode(' · '), 0, 200);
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

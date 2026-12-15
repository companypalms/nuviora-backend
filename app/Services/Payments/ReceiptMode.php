<?php

namespace App\Services\Payments;

use App\Models\InventoryAuditLog;
use App\Models\Setting;
use App\Services\Calendar\Calendar;

/**
 * Plan `.226`, pregunta P3 (dueño, 15/12/2026: «Desde el mismo día que se publica»): el modo de la revisión de comprobantes
 * con IA ya no depende solo del .env del servidor. El ajuste «receipt_checks.mode» (off, observe o enforce) manda sobre
 * RECEIPT_CHECKS_MODE; vacío, manda el .env como antes. Lo enciende en «enforce» la migración al publicar
 * (2026_12_15_131326_receipt_checks_enforce_at_publish) y el dueño lo cambia o lo apaga en «Por aprobar» › «Comprobantes».
 * Cada cambio queda en la auditoría del inventario (receipt_checks_mode). Sin la clave de OpenAI, ReceiptChecker::mode() sigue
 * diciendo «off» elija lo que elija.
 */
final class ReceiptMode
{
    public const SETTING = 'receipt_checks.mode';

    public const MODES = ['off', 'observe', 'enforce'];

    public const LABELS = ['enforce' => 'Frena la entrega', 'observe' => 'Solo avisa', 'off' => 'Apagada'];

    /** Lo que eligió el dueño (o la migración al publicar); null = manda el .env. */
    public static function chosen(): ?string
    {
        try {
            $value = Setting::get(self::SETTING);
        } catch (\Throwable) {
            return null; // sin la tabla settings (una prueba con una base a medias): manda el .env
        }
        $value = is_string($value) ? trim($value) : '';

        return in_array($value, self::MODES, true) ? $value : null;
    }

    /** El modo pedido: el ajuste, o el del .env si no hay ajuste. Puede quedar apagado igual si falta la clave de OpenAI. */
    public static function configured(): string
    {
        return self::chosen() ?? (string) config('services.receipt_checks.mode', 'off');
    }

    /** Para la pantalla: el modo que vale, el elegido, el del .env, si hay clave y desde cuándo. */
    public static function state(): array
    {
        $since = null;
        try {
            $since = Setting::where('key', self::SETTING)->value('updated_at');
        } catch (\Throwable) {
            // sin la tabla: no hay fecha
        }
        $chosen = self::chosen();

        return [
            'mode' => ReceiptChecker::mode(),
            'chosen' => $chosen,
            'env' => (string) config('services.receipt_checks.mode', 'off'),
            'key' => (bool) config('services.openai.key'),
            'since' => $chosen !== null && $since ? \Illuminate\Support\Carbon::parse($since)->toDateTimeString() : null,
        ];
    }

    /** El dueño lo cambia. Queda en la auditoría; «Tu día» se vuelve a armar (cuenta distinto lo que frena). */
    public static function set(string $mode, ?string $reason = null): array
    {
        $before = ['mode' => self::chosen(), 'effective' => ReceiptChecker::mode()];
        if ($mode !== $before['mode']) {
            Setting::set(self::SETTING, $mode);
            InventoryAuditLog::record('receipt_checks_mode', 'setting', null, $before, ['mode' => $mode, 'effective' => ReceiptChecker::mode()], $reason);
            rescue(fn () => Calendar::forgetToday(), null, false);
        }

        return self::state();
    }
}

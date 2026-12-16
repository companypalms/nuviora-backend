<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Request;

/**
 * La firma de Meta de cada aviso de WhatsApp (cabecera X-Hub-Signature-256: «sha256=» y el HMAC del cuerpo tal cual llegó, hecho
 * con la clave secreta de la app de Meta). Hallazgo `whatsapp-5`: hoy la entrada no la mira y cualquiera que conozca la
 * dirección podría inventar un mensaje «del cliente».
 *
 * Aquí solo se comprueba: la entrada sigue aceptando todo como hoy (rechazar los avisos sin firma es el plan «.231», con su
 * interruptor). Lo usa la etapa D de la IA en WhatsApp: la IA solo le contesta sola a un mensaje cuyo aviso trajo la firma
 * buena (si no, cualquiera podría hacerla hablar). La clave va solo en el .env del servidor (WHATSAPP_APP_SECRET, el mismo
 * nombre que usará el plan «.231»); la pone el dueño, nunca Claude. Sin la clave, la IA no contesta nada sola.
 */
final class WebhookSignature
{
    public const OK = 'ok';
    /** Trae una firma, pero no cuadra con la clave. */
    public const BAD = 'bad';
    /** No trae firma (no viene de Meta: Meta siempre firma). */
    public const MISSING = 'missing';
    /** El servidor no tiene la clave: no se puede comprobar. */
    public const NO_SECRET = 'no_secret';

    public const HEADER = 'X-Hub-Signature-256';

    public static function hasSecret(): bool
    {
        return trim((string) config('services.whatsapp.app_secret')) !== '';
    }

    /** @return self::OK|self::BAD|self::MISSING|self::NO_SECRET */
    public static function check(Request $request): string
    {
        $secret = trim((string) config('services.whatsapp.app_secret'));
        if ($secret === '') {
            return self::NO_SECRET;
        }
        $header = trim((string) $request->header(self::HEADER));
        if ($header === '') {
            return self::MISSING;
        }
        $expected = 'sha256=' . hash_hmac('sha256', (string) $request->getContent(), $secret);

        return hash_equals($expected, strtolower($header)) ? self::OK : self::BAD;
    }
}

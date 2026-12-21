<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * El formulario sin terminar (5A, dueño 15/12/2026): el borrador de quien escribió su nombre y un WhatsApp válido en el
 * formulario de la tienda y no lo envió (sin casilla de permiso: decisión del dueño). Su nombre, su WhatsApp, su oferta, su
 * talla y su lugar; nunca la dirección, la cédula ni un pago (2C: de quien llegó al pago, solo la forma de pago: payment).
 * Su código corto lo devuelve a su página (/tienda/volver/{código}) y sus datos solo se abren en los 30 minutos después de tocarlo. A los 7 días se borran sus datos
 * personales (erased_at) y la fila queda para los números. Lo lleva Services\Storefront\StorefrontDrafts.
 */
class StorefrontDraft extends Model
{
    /** Escribiendo (todavía no pasaron 15 minutos sin tocarlo). */
    public const ABIERTO = 'abierto';

    /** Pidió: antes de irse o, si ya se había ido, volvió solo (sin mensaje). */
    public const PIDIO = 'pidio';

    /** Se fue: 15 minutos sin tocar el formulario y sin pedido. */
    public const SIN_TERMINAR = 'sin_terminar';

    /** Pidió después de recibir un mensaje (la 5B). */
    public const RECUPERADO = 'recuperado';

    /** Tocó «CONFIRMAR PEDIDO» y no entró (un tope, se agotó, falló el envío, le salió Releasit): necesita ayuda, no un recordatorio. */
    public const BLOQUEADO = 'bloqueado';

    /** Quedó abierto más de 7 días (no debería pasar: el comando lo cierra a los 15 minutos). */
    public const VENCIDO = 'vencido';

    /**
     * 5B: se fue y le tocó el grupo que no recibe mensajes (1 de cada 5, hasta juntar 50), para saber cuántos vuelven solos. Si
     * pide, sigue «control» (con su pedido): así se cuenta en su grupo.
     */
    public const CONTROL = 'control';

    /** 5B: se le escribió y contestó por WhatsApp (lo atiende una persona; los mensajes se paran). Si pide, «recuperado». */
    public const CONTESTO = 'contesto';

    /** 5B: tocó «No, gracias» (o tiene el marketing bloqueado en WhatsApp): nunca más estos mensajes a ese teléfono. */
    public const NO_QUIERE = 'no_quiere';

    /** Por qué quedó bloqueado (lo manda la página: el primero que pasó). */
    public const BLOCKED_REASONS = ['send_failed', 'contact', 'fallback', 'limite', 'stock'];

    /**
     * 2C (formulario en 2 pasos): «llegó al pago» = payment con una de estas (la forma de pago con la que llegó a ver la cuenta;
     * hoy solo el pago móvil del paso 2). Nunca la foto ni el teléfono del pago. Es la columna del G4 del M1a/M1b
     * (PLAN-PAGO-ANTICIPADO-LISTO, fila G4 corregida en la revisión del 2C): quiere decir SOLO «llegó al pago», no «la última forma
     * de pago elegida» (esa, si se hace, va en otra columna). Se marca al llegar a la pantalla de la cuenta (paso2:llego, cargue
     * o no la cuenta: se parece a pago:vio_datos + pago:sin_cuenta, pero no es la misma cuenta). En el formulario de un paso queda
     * vacía: el M1a no la usa (la página la pone solo al llegar al paso 2, draftData). Por eso «Formularios sin terminar › llegaron
     * al pago» existe solo en 2 pasos y no sirve para el antes y el después: para eso están los G4 del M1a (pago:*, envio:*), que
     * cuentan igual en los dos formularios. Solo si el pago existe hoy en la tienda (StorefrontDrafts::save). Una vez puesta no se
     * borra (pudo haber pagado).
     */
    public const PAY_REACHED = ['pago_movil'];

    /** 5B: el número no tiene WhatsApp (Meta lo avisa con el error 131026): la tanda termina. */
    public const NO_WHATSAPP = 'sin_whatsapp';

    protected $fillable = ['product_id', 'code', 'visitor_id', 'phone_last10', 'phone', 'name', 'offer_id', 'units', 'variant_id', 'city_id', 'state',
        'landing_url', 'referrer', 'page_url', 'fbp', 'fbc', 'last_activity_at', 'status', 'blocked_reason', 'abandoned_at', 'order_id', 'ordered_at',
        'notified_at', 'sent', 'opened_at', 'opened_count', 'prefill_count', 'erased_at', 'payment'];

    protected $casts = ['product_id' => 'integer', 'offer_id' => 'integer', 'units' => 'integer', 'variant_id' => 'integer', 'city_id' => 'integer',
        'order_id' => 'integer', 'last_activity_at' => 'datetime', 'abandoned_at' => 'datetime', 'ordered_at' => 'datetime', 'notified_at' => 'datetime',
        'sent' => 'array', 'opened_at' => 'datetime', 'opened_count' => 'integer', 'prefill_count' => 'integer', 'erased_at' => 'datetime'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Si ya se le escribió (la 5B anota cada mensaje en sent). */
    public function messaged(): bool
    {
        return is_array($this->sent) && $this->sent !== [];
    }

    /** 5B: el mensaje n que ya salió ({n, template, message_id, wa_id, at}), o null. */
    public function sentMessage(int $n): ?array
    {
        foreach (is_array($this->sent) ? $this->sent : [] as $m) {
            if ((int) ($m['n'] ?? 0) === $n) {
                return $m;
            }
        }

        return null;
    }
}

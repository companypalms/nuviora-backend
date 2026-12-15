<?php

namespace App\Services\Ai;

use App\Services\Inventory\Watch\TheftAlarms;
use App\Services\Metrics\Insights\CancellationInsights;

/**
 * El tapado de los datos personales antes de mandar un texto a la IA, en un solo lugar. Nació en el vigilante del inventario
 * (S8, las tres revisiones del 15/12/2026: «la IA lee al cliente con los datos personales tapados») y se mudó aquí sin cambiar
 * nada, para que lo usen también el «Manual de atención» (la IA que lee las conversaciones de las vendedoras) y lo que venga.
 *
 * Lo que tapa (además de los teléfonos y los correos de CancellationInsights::mask):
 * - primero cada dato entero («Carla Pérez», «Av. Libertador 45», «José Ruiz») y después sus palabras sueltas: de los
 *   nombres, las de 4 letras o más (y las de 3 que no son palabras comunes, como «Ana»); de la dirección, las de 5 o más
 *   que no son palabras de todos los días; nunca las partículas («del», «los») ni las que prueban una entrega (NEVER_MASK);
 * - sin importar los acentos ni las mayúsculas («perez» tapa «Pérez»);
 * - la ubicación que manda el cliente por WhatsApp (el enlace, las coordenadas y la «Dir:») va entera como [ubicación].
 * Lo que alguien escriba de otras personas va tal cual (secciones/ia › regla 15).
 */
final class PersonalMask
{
    /**
     * S8 (revisión, las tres revisiones del 15/12/2026): lo que nunca se tapa, aunque sea parte del nombre del motorizado o del
     * cliente o de la dirección: son las palabras que prueban (o niegan) una entrega, y las de todos los días. El nombre del
     * motorizado lo escribe la agencia: un «Llegó Gracias» no puede esconderle a la IA «ya me llegó, gracias». Sin acentos.
     */
    private const NEVER_MASK = ['llego', 'llegue', 'llegaron', 'llega', 'llegar', 'recibi', 'recibio', 'recibido', 'recibida', 'recibimos', 'recibe', 'recibir',
        'recibieron', 'gracias', 'pague', 'pago', 'pagado', 'pagada', 'pagar', 'pagamos', 'entrego', 'entregaron', 'entregado', 'entregada', 'entrega', 'entregar',
        'comprobante', 'capture', 'paquete', 'motorizado', 'motorizada', 'motorizados', 'delivery', 'producto', 'pedido', 'tengo', 'tiene', 'tenemos', 'chamo',
        'senor', 'senora', 'listo', 'lista', 'bien', 'buenas', 'buenos', 'hola', 'aqui', 'todo', 'ahora', 'manana', 'tarde', 'noche', 'vigilante', 'portero',
        'conserje', 'nombre', 'direccion', 'telefono', 'correo', 'ubicacion', 'foto', 'saludos', 'favor', 'dinero', 'transferencia', 'efectivo', 'dolares',
        'bolivares', 'cliente', 'compra', 'devolver', 'quiero', 'nada', 'nadie', 'mismo', 'misma', 'casa', 'edificio', 'despues', 'antes', 'todavia', 'nunca',
        'siempre', 'porque', 'cuando', 'donde', 'mucho', 'mucha', 'gente', 'persona', 'amigo', 'amiga', 'hijo', 'hija', 'mama', 'papa', 'esposo', 'esposa',
        'vecino', 'vecina', 'dios', 'bendiciones', 'gracia', 'rapido', 'llamar', 'llame', 'llamo', 'mensaje', 'espera', 'esperando', 'trajo', 'dejo', 'dejaron',
        'nuevo', 'nueva', 'grande', 'claro', 'perfecto', 'excelente', 'hermosa', 'hermoso', 'bello', 'bella', 'sola', 'solo'];

    /** S8 (revisión): partículas de un apellido o un nombre («Del Valle», «De Los Ríos»): nunca se tapan solas. */
    private const PARTICLES = ['de', 'del', 'la', 'las', 'los', 'el', 'y', 'e', 'da', 'das', 'do', 'dos', 'di', 'van', 'von', 'san', 'santa', 'santo', 'mc'];

    /** S8 (revisión): palabras de 3 letras que no son un nombre (las de 3 letras que sí lo son, como «Ana», se tapan). */
    private const COMMON3 = ['los', 'las', 'del', 'san', 'paz', 'luz', 'sol', 'mar', 'por', 'que', 'ver', 'dar', 'son', 'hay', 'muy', 'mas', 'sin', 'con',
        'una', 'uno', 'dos', 'mil', 'fin', 'voy', 'vas', 'ese', 'esa', 'eso', 'ahi', 'asi', 'dia', 'hoy', 'tus', 'sus', 'mis', 'les', 'nos', 'era', 'fue',
        'ser', 'sea', 'van', 'ven', 'dio', 'vio', 'oro', 'rey', 'ley', 'mes', 'pan', 'gas', 'red', 'sur', 'rio', 'ojo', 'pie', 'tia', 'tio', 'ama', 'amo',
        'ira', 'mio', 'mia', 'aca'];

    /** S8: lo que no se tapa en las palabras de una dirección (no dicen quién es). Sin acentos. */
    private const ADDRESS_COMMON = ['calle', 'avenida', 'sector', 'urbanizacion', 'edificio', 'frente', 'cerca', 'entre', 'esquina', 'residencias', 'residencia',
        'conjunto', 'quinta', 'local', 'centro', 'comercial', 'barrio', 'carrera', 'transversal', 'numero', 'torre', 'entrada', 'apartamento', 'planta',
        'detras', 'porton', 'puerta', 'norte', 'oeste', 'final', 'principal', 'vereda', 'manzana', 'parcela', 'galpon', 'oficina', 'nivel', 'diagonal',
        'plaza', 'iglesia', 'escuela', 'colegio', 'farmacia', 'panaderia', 'bodega', 'kiosko', 'modulo', 'bloque', 'sotano', 'mezzanina', 'callejon', 'pasaje',
        'carretera', 'autopista', 'kilometro', 'parroquia', 'municipio', 'estado', 'ciudad', 'hospital', 'clinica', 'mercado', 'supermercado', 'estacion',
        'metro', 'parada', 'subiendo', 'bajando', 'derecha', 'izquierda', 'segunda', 'primera', 'tercera', 'cuarta', 'ultima', 'color', 'blanco', 'blanca',
        'verde', 'rojo', 'amarillo', 'amarilla', 'negra', 'negro', 'rejas', 'piso', 'casa', 'lado', 'mano', 'zona', 'parte', 'grande', 'llamar', 'preguntar',
        'pregunta', 'avisar', 'despues', 'antes', 'horas'];

    /**
     * El tapado de lo que el sistema sabe de una conversación: el nombre y el apellido del cliente, sus direcciones y los
     * nombres de otras personas, cada uno con su etiqueta (el motorizado → «[motorizado]»; en el manual, cada vendedora →
     * «[vendedora A]»). El orden de las reglas es el del vigilante de la `.228` (con $others = [[motorizado, '[motorizado]']]
     * da exactamente lo mismo): las direcciones enteras, el nombre entero del cliente, los otros enteros, el apellido, las
     * palabras de los otros, las del cliente y las de la dirección.
     *
     * @param  list<?string>  $addresses
     * @param  list<array{0: ?string, 1: string}>  $others  [nombre, etiqueta]
     * @return \Closure(string): string
     */
    public static function for(?string $first, ?string $last, array $addresses, array $others = []): \Closure
    {
        $wordsOf = fn (?string $text) => preg_split('/[^\p{L}\p{N}]+/u', TheftAlarms::fold((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $keep = fn (string $w) => in_array($w, self::NEVER_MASK, true) || in_array($w, self::PARTICLES, true);
        $first = trim((string) $first);
        $last = trim((string) $last);
        $rules = [];
        $phrase = function (string $text, string $tag) use (&$rules, $wordsOf, $keep) {
            $words = $wordsOf($text);
            if (mb_strlen(trim($text)) >= 3 && array_filter($words, fn ($w) => !$keep($w)) !== []) {
                $rules[] = [self::loosePattern($words, true), $tag];
            }
        };
        foreach ($addresses as $address) {
            if (mb_strlen(trim((string) $address)) >= 5) {
                $phrase((string) $address, '[dirección]');
            }
        }
        $phrase(trim("{$first} {$last}"), '[nombre]');
        foreach ($others as [$name, $tag]) {
            $phrase((string) $name, $tag);
        }
        $phrase($last, '[nombre]');
        $nameWord = fn (string $w) => !$keep($w) && !ctype_digit($w) && (mb_strlen($w) >= 4 || (mb_strlen($w) === 3 && !in_array($w, self::COMMON3, true)));
        foreach ($others as [$name, $tag]) {
            foreach (array_unique(array_filter($wordsOf($name), $nameWord)) as $w) {
                $rules[] = [self::loosePattern([$w]), $tag];
            }
        }
        foreach (array_unique(array_filter([...$wordsOf($first), ...$wordsOf($last)], $nameWord)) as $w) {
            $rules[] = [self::loosePattern([$w]), '[nombre]'];
        }
        $addressWords = array_merge(...array_map(fn ($a) => $wordsOf($a), $addresses ?: [null]));
        foreach (array_unique(array_filter($addressWords, fn ($w) => mb_strlen($w) >= 5 && !$keep($w) && !in_array($w, self::ADDRESS_COMMON, true))) as $w) {
            $rules[] = [self::loosePattern([$w]), '[dirección]'];
        }

        return function (string $text) use ($rules): string {
            if (str_starts_with(ltrim($text), '📍')) {
                return '[ubicación]'; // .182: «📍 Ubicación: …maps?q=lat,lng» con su «Dir:»
            }
            $text = (string) preg_replace('~https?://\S*(maps|goo\.gl|maps\.app)\S*~iu', '[ubicación]', $text);
            $text = (string) preg_replace('/-?\d{1,3}\.\d{3,}\s*,\s*-?\d{1,3}\.\d{3,}/u', '[ubicación]', $text);
            foreach ($rules as [$pattern, $tag]) {
                $text = (string) preg_replace($pattern, $tag, $text);
            }

            return $text;
        };
    }

    /**
     * Todo junto, para un texto que va a la IA: los teléfonos y los correos (como el vigilante, antes que lo demás), lo
     * personal y, al final, cualquier otro enlace como «[enlace]» (un enlace puede llevar el número del pedido o el teléfono).
     *
     * @param  \Closure(string): string  $personal  lo que devuelve for()
     */
    public static function apply(string $text, \Closure $personal): string
    {
        return trim((string) preg_replace('~https?://\S+|www\.\S+~iu', '[enlace]', $personal(CancellationInsights::mask($text))));
    }

    /**
     * S8 (revisión): el patrón de unas palabras (ya sin acentos) que encuentra lo mismo con o sin acentos y mayúsculas, como
     * palabra entera; si $phrase, entre palabra y palabra puede haber espacios, puntos o comas («Av. Libertador 45»).
     *
     * @param  list<string>  $words
     */
    private static function loosePattern(array $words, bool $phrase = false): string
    {
        $map = ['a' => '[aáàäâ]', 'e' => '[eéèëê]', 'i' => '[iíìïî]', 'o' => '[oóòöô]', 'u' => '[uúùüû]', 'n' => '[nñ]', 'c' => '[cç]'];
        $parts = array_map(fn (string $w) => implode('', array_map(fn (string $ch) => $map[$ch] ?? preg_quote($ch, '/'), mb_str_split($w))), $words);

        return '/(?<![\p{L}\p{N}])' . implode($phrase ? '[^\p{L}\p{N}]{1,3}' : '', $parts) . '(?![\p{L}\p{N}])/iu';
    }
}

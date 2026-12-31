<?php

namespace App\Services\Delivery\Closures;

use RuntimeException;

/**
 * El archivo del cierre no sirve y la agencia lo puede arreglar subiendo otro (dueño, 31/12/2026: «debe mostrarle paso a paso cómo se
 * hace»). El mensaje es para administración; a la agencia se le dice ADVICE, sin nada interno. Cualquier otra falla (la IA, la base) es
 * nuestra: el archivo cuenta como entregado y se le avisa al Admin.
 */
class ClosureFileError extends RuntimeException
{
    public const BROKEN = 'no_abre';
    public const SCAN = 'escaneado';
    public const COLUMNS = 'columnas';
    public const EMPTY = 'sin_carreras';
    public const LONG = 'muy_largo';

    /** Qué pasó y cómo arreglarlo, como lo lee la agencia. */
    public const ADVICE = [
        self::BROKEN => 'El archivo no abre. Ábrelo en tu computadora, guárdalo otra vez y sube esa copia. No debe tener contraseña.',
        self::SCAN => 'Ese PDF es una foto o un escaneo, y así no se pueden leer las carreras. Sube el Excel, o el PDF que sale directo de tu sistema.',
        self::COLUMNS => 'No encontramos los datos de las carreras. Cada una debe traer el número del pedido o el nombre del cliente, y cuánto cobras.',
        self::EMPTY => 'El archivo abre, pero no encontramos ninguna carrera. Revisa que sea el de esa semana. Si es una foto o un escaneo, sube el Excel o el PDF que sale directo de tu sistema.',
        self::LONG => 'El PDF trae demasiadas páginas. Sube solo las carreras de esa semana, o el Excel.',
    ];

    public const ADVICE_DEFAULT = 'No pudimos leer el archivo. Sube el Excel de esa semana, o el PDF que sale directo de tu sistema.';

    /** La falla es nuestra, no del archivo. */
    public const OURS = 'nuestra';

    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}

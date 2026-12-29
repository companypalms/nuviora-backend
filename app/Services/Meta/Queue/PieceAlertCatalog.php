<?php

namespace App\Services\Meta\Queue;

/**
 * Los avisos que salen solos de cada archivo (D13 de PLAN-CALIDAD-DE-CREATIVOS): lo que lee el editor y qué hacer. PHP puro. El texto es
 * fijo: la IA solo elige uno de esta lista, y nunca dice qué poner. "by": quién lo encuentra (measured: se mide; ai: lo mira la IA;
 * purpose: la IA que comprueba lo que se pidió, PiecePurpose; compare: esa misma, en lo que no decide si cumple).
 *
 * Salen en dos grupos (dueño, 24/12/2026): «Edición», cómo está hecho; y «Referencia y objetivo», si es lo que se pidió.
 */
final class PieceAlertCatalog
{
    /** @var array<string, array{point: string, by: string, level: string, text: string, do: string}> en el orden en que se muestran */
    public const ALL = [
        'no_cumple' => ['point' => 'orden', 'by' => 'purpose', 'level' => 'grave', 'text' => 'No cumple lo que se pidió: {miss}', 'do' => 'Mira otra vez lo que se pidió y corrígelo.'],
        'producto_distinto' => ['point' => 'producto', 'by' => 'ai', 'level' => 'grave', 'text' => 'El producto se ve distinto al de las fotos', 'do' => 'Cambia esa toma por una con nuestro producto.'],
        'logo_ajeno' => ['point' => 'ajeno', 'by' => 'ai', 'level' => 'grave', 'text' => 'Se ve el logo o la marca de agua de otro', 'do' => 'Tápalo, recórtalo o cambia la toma.'],
        'texto_ajeno' => ['point' => 'ajeno', 'by' => 'ai', 'level' => 'grave', 'text' => 'Hay un texto o un subtítulo que no es nuestro', 'do' => 'Tápalo, recórtalo o cambia la toma.'],
        'voz_ajena' => ['point' => 'ajeno', 'by' => 'ai', 'level' => 'grave', 'text' => 'La voz habla en otro idioma, o nombra otra marca u otro país', 'do' => 'Cambia esa parte por nuestra voz.'],
        'monto' => ['point' => 'ajeno', 'by' => 'ai', 'level' => 'grave', 'text' => 'Aparece o se dice un monto de dinero', 'do' => 'Quítalo. Ningún creativo lleva montos.'],
        'falta_aida' => ['point' => 'aida', 'by' => 'ai', 'level' => 'grave', 'text' => 'No se encuentra {part}', 'do' => 'Agrégalo, o ajusta dónde lo marcaste.'],
        'archivo_mal' => ['point' => 'archivo', 'by' => 'measured', 'level' => 'amber', 'text' => '{what}', 'do' => 'Expórtalo otra vez: mp4, vertical y con sonido.'],
        'toma_larga' => ['point' => 'ritmo', 'by' => 'measured', 'level' => 'amber', 'text' => 'La misma toma dura {n} segundos. Lo máximo son {max}', 'do' => 'Mete otra toma, un acercamiento o un cambio de plano.'],
        'hueco_voz' => ['point' => 'voz', 'by' => 'measured', 'level' => 'amber', 'text' => '{n} segundos sin voz. Lo máximo es {max}', 'do' => 'Recorta ese espacio.'],
        'sin_voz' => ['point' => 'voz', 'by' => 'measured', 'level' => 'amber', 'text' => 'No se oye ninguna voz', 'do' => 'Revisa que la voz se haya exportado.'],
        'pantalla_parada' => ['point' => 'tomas', 'by' => 'measured', 'level' => 'amber', 'text' => 'La pantalla se queda negra o quieta {n} segundos', 'do' => 'Revisa esa parte.'],
        'sin_musica' => ['point' => 'musica', 'by' => 'measured', 'level' => 'amber', 'text' => 'Parece que no tiene música', 'do' => 'Revisa que se haya exportado.'],
        'voz_tapada' => ['point' => 'musica', 'by' => 'measured', 'level' => 'amber', 'text' => 'La música puede estar tapando la voz', 'do' => 'Bájale a la música en esa parte.'],
        'lo_que_no_es' => ['point' => 'informacion', 'by' => 'ai', 'level' => 'amber', 'text' => 'Dice algo que la ficha pone en «lo que NO es»', 'do' => 'Mira la ficha.'],
        'sin_subtitulos' => ['point' => 'subtitulos', 'by' => 'ai', 'level' => 'amber', 'text' => 'Faltan subtítulos en esta parte', 'do' => 'Agrégalos.'],
        'subtitulo_mal' => ['point' => 'subtitulos', 'by' => 'ai', 'level' => 'amber', 'text' => 'El subtítulo no dice lo mismo que la voz, o tiene una falta', 'do' => 'Léelo oyendo la voz.'],
        'hook_sin_cambio' => ['point' => 'hook', 'by' => 'measured', 'level' => 'amber', 'text' => 'El hook se parece mucho al del original, y había que cambiarlo', 'do' => 'Míralos juntos.'],
        'cambio_de_mas' => ['point' => 'orden', 'by' => 'measured', 'level' => 'amber', 'text' => 'Cambió algo que tenía que quedar igual', 'do' => 'Compáralo con el original.'],
        'hook_distinto_ref' => ['point' => 'hook', 'by' => 'ai', 'level' => 'amber', 'text' => 'El hook no se parece al de la referencia', 'do' => 'Míralos juntos.'],
        'hook_no_conecta' => ['point' => 'hook', 'by' => 'compare', 'level' => 'amber', 'text' => 'El hook puede no conectar con lo que sigue', 'do' => 'Mira seguidos los primeros 6 segundos.'],
        'tarda_problema' => ['point' => 'orden', 'by' => 'compare', 'level' => 'amber', 'text' => 'Tarda en mostrar el problema', 'do' => 'Mira el principio: si no engancha, muestra antes el problema.'],
        'otro_orden' => ['point' => 'orden', 'by' => 'compare', 'level' => 'amber', 'text' => 'Las escenas no van en el orden de la referencia', 'do' => 'Míralos juntos: lo que ya funcionó se copia igual.'],
        'dice_otra_cosa' => ['point' => 'orden', 'by' => 'compare', 'level' => 'amber', 'text' => 'Lo que se dice se aparta de la referencia', 'do' => 'Óyelos juntos: lo que ya funcionó se copia igual.'],
        'dura_distinto' => ['point' => 'orden', 'by' => 'compare', 'level' => 'amber', 'text' => 'Dura {n} segundos, y la referencia, {ref}', 'do' => 'Acércalo a lo que dura la referencia.'],
        'sin_emocion' => ['point' => 'convence', 'by' => 'compare', 'level' => 'amber', 'text' => 'Puede faltar lo que se siente: el dolor o el alivio', 'do' => '¿Se ve cómo le afecta el día, o cómo cambia después?'],
        'sin_logica' => ['point' => 'convence', 'by' => 'compare', 'level' => 'amber', 'text' => 'Puede faltar la razón: por qué el producto funciona', 'do' => '¿Dice qué hace el producto y cómo resuelve ese dolor? Está en la ficha.'],
        'sin_elementos' => ['point' => 'orden', 'by' => 'compare', 'level' => 'amber', 'text' => 'No se reconoce nada del original', 'do' => 'Compáralo con el original.'],
        'no_es_el_formato' => ['point' => 'orden', 'by' => 'ai', 'level' => 'amber', 'text' => 'No parece {format}', 'do' => 'Revisa el formato del encargo.'],
        'otro_angulo' => ['point' => 'angulo', 'by' => 'ai', 'level' => 'amber', 'text' => 'Esta parte puede estar hablando de otro ángulo', 'do' => 'Compárala con el ángulo del encargo.'],
        'speech_flojo' => ['point' => 'convence', 'by' => 'ai', 'level' => 'amber', 'text' => 'Lo que se dice puede sonar sin fuerza', 'do' => 'Óyelo otra vez: ¿da ganas de comprar?'],
        'toma_generica' => ['point' => 'tomas', 'by' => 'ai', 'level' => 'amber', 'text' => 'Esta toma puede ser de relleno', 'do' => '¿Muestra el problema, el producto, el uso o el resultado?'],
        'puede_aburrir' => ['point' => 'tomas', 'by' => 'ai', 'level' => 'amber', 'text' => 'Esta parte puede aburrir', 'do' => 'Mírala otra vez.'],
        'fuera_de_ficha' => ['point' => 'informacion', 'by' => 'ai', 'level' => 'amber', 'text' => 'Dice algo que la ficha no dice', 'do' => 'Mira la ficha.'],
        'deforme' => ['point' => 'limpia', 'by' => 'ai', 'level' => 'amber', 'text' => 'Se ve algo deforme', 'do' => 'Mírala en grande.'],
        'no_se_lee' => ['point' => 'legible', 'by' => 'ai', 'level' => 'amber', 'text' => 'Puede no leerse en el celular', 'do' => 'Agranda la letra o quita texto.'],
        'acento' => ['point' => 'voz', 'by' => 'ai', 'level' => 'amber', 'text' => 'La voz puede no sonar venezolana ni neutra', 'do' => 'Óyela otra vez.'],
    ];

    public const GROUPS = ['edicion' => 'Edición', 'objetivo' => 'Referencia y objetivo'];

    /** Cómo está hecho; lo demás es de la referencia y el objetivo. */
    private const EDITING = ['archivo_mal', 'toma_larga', 'hueco_voz', 'sin_voz', 'pantalla_parada', 'sin_musica', 'voz_tapada', 'sin_subtitulos', 'subtitulo_mal', 'toma_generica', 'puede_aburrir', 'deforme', 'no_se_lee', 'acento'];

    /** Los que la IA solo puede decir oyendo el video (paso 21): hasta entonces no se le piden. */
    public const HEARD = ['acento'];

    private const FILE = ['acostado' => 'No está en vertical', 'borroso' => 'Tiene muy poca calidad: se va a ver borroso', 'mudo' => 'No tiene sonido'];

    public const PARTS = ['interes' => 'el interés', 'deseo' => 'el deseo', 'llamado' => 'el llamado a comprar'];

    /** El nombre corto de cada aviso, para la pantalla del dueño. */
    public const SHORT = [
        'no_cumple' => 'No cumple lo que se pidió',
        'producto_distinto' => 'El producto es otro', 'logo_ajeno' => 'Logo de otro', 'texto_ajeno' => 'Texto que no es nuestro', 'voz_ajena' => 'La voz no es nuestra', 'monto' => 'Un monto de dinero', 'falta_aida' => 'Falta una parte de AIDA',
        'archivo_mal' => 'El archivo está mal', 'toma_larga' => 'Toma larga', 'hueco_voz' => 'Espacio sin voz', 'sin_voz' => 'Sin voz', 'pantalla_parada' => 'Pantalla negra o quieta', 'sin_musica' => 'Sin música',
        'voz_tapada' => 'La música tapa la voz', 'lo_que_no_es' => 'Dice lo que NO es', 'sin_subtitulos' => 'Faltan subtítulos', 'subtitulo_mal' => 'Subtítulo con error', 'hook_sin_cambio' => 'El hook no cambió',
        'cambio_de_mas' => 'Cambió de más', 'hook_distinto_ref' => 'El hook no es el de la referencia', 'hook_no_conecta' => 'El hook no conecta', 'tarda_problema' => 'Tarda en mostrar el problema', 'otro_orden' => 'Otro orden de escenas', 'dice_otra_cosa' => 'Dice otra cosa que la referencia', 'dura_distinto' => 'No dura lo mismo',
        'sin_emocion' => 'Falta lo que se siente', 'sin_logica' => 'Falta la razón', 'sin_elementos' => 'No se reconoce el original', 'no_es_el_formato' => 'No es el formato', 'otro_angulo' => 'Otro ángulo', 'speech_flojo' => 'No convence',
        'toma_generica' => 'Toma de relleno', 'puede_aburrir' => 'Puede aburrir', 'fuera_de_ficha' => 'No está en la ficha', 'deforme' => 'Algo deforme', 'no_se_lee' => 'No se lee', 'acento' => 'El acento',
    ];

    public static function group(string $code): string
    {
        return in_array($code, self::EDITING, true) ? 'edicion' : 'objetivo';
    }

    /** "5 segundos", "1 segundo", "2,5 segundos". */
    public static function seconds(float $n): string
    {
        $n = round($n, 1);

        return str_replace('.', ',', (string) $n) . ($n === 1.0 ? ' segundo' : ' segundos');
    }

    /** Lo que lee la persona. */
    public static function text(string $code, array $data = []): string
    {
        $n = fn (mixed $v) => str_replace('.', ',', (string) round((float) $v, 1));

        return strtr(self::ALL[$code]['text'] ?? $code, [
            '{n} segundos' => self::seconds((float) ($data['n'] ?? 0)),
            '{ref}' => $n($data['ref'] ?? 0),
            '{n}' => $n($data['n'] ?? 0),
            '{max}' => $code === 'hueco_voz' && (float) ($data['max'] ?? 0.5) === 0.5 ? 'medio segundo' : $n($data['max'] ?? 3) . ($code === 'hueco_voz' ? ' segundos' : ''),
            '{what}' => implode('. ', array_intersect_key(self::FILE, array_flip((array) ($data['what'] ?? [])))) ?: 'El archivo puede no abrir bien',
            '{miss}' => mb_strtolower(mb_substr($miss = implode('. ', (array) ($data['miss'] ?? [])) ?: 'algo no es lo del encargo', 0, 1)) . mb_substr($miss, 1),
            '{part}' => self::PARTS[$data['part'] ?? ''] ?? 'una parte',
            '{format}' => PieceOrder::styleName($data['format'] ?? null) ?? 'el formato que se pidió',
        ]);
    }

    /** El punto de la checklist, según sea video o imagen («deforme» es de las tomas en un video). */
    public static function point(string $code, string $kind): string
    {
        return $code === 'deforme' && $kind === 'video' ? 'tomas' : self::ALL[$code]['point'];
    }
}

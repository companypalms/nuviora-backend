<?php

namespace App\Services\Meta\Queue;

/**
 * Los puntos de la checklist de una pieza (dueño, 22/12/2026, paso 4 de PLAN-CALIDAD-DE-CREATIVOS), en PHP puro. Los textos los
 * aprobó el dueño (guias/trabajo/FICHA-CHECKLIST.md). La pantalla los recibe de aquí: no se copian en el panel.
 */
final class PieceCatalog
{
    /** Lo más grave (⚠): sale primero en lo que ve quien revisa. */
    public const GRAVE = ['producto', 'aida', 'ajeno'];

    /** Lo que se contesta otra vez si cambia el archivo: al exportar de nuevo se puede dañar otra parte. */
    public const SEEN = 'visto';

    /** Nombres cortos, para lo que lee quien revisa. */
    public const NAMES = [
        'orden' => 'Lo que se pidió', 'hook' => 'El hook', 'angulo' => 'El ángulo', 'producto' => 'El producto', 'informacion' => 'La información',
        'convence' => 'Que convenza', 'aida' => 'Las partes de AIDA', 'ajeno' => 'Logos, textos o precios', 'tomas' => 'Las tomas', 'ritmo' => 'El ritmo',
        'subtitulos' => 'Los subtítulos', 'voz' => 'La voz', 'musica' => 'La música', 'visto' => 'Verlo completo', 'legible' => 'Que se lea',
        'limpia' => 'Que se vea limpia', 'origen' => 'De dónde salió', 'etapa' => 'TOFU, MOFU o BOFU', 'archivo' => 'El archivo',
    ];

    /** La prueba de la referencia no era verdad (ReferenceProofs): no está en la checklist, sale al comprobarla. */
    public const ORIGIN = 'origen';

    /** La etapa que el líder no aceptó (PieceFunnel): tampoco sale de la checklist. Si la marcó el editor no pide archivo nuevo; si la vio la IA, sí. */
    public const STAGE = 'etapa';

    public const STAGE_FILE = 'etapa_video';

    public const STAGE_FILE_HELP = 'Así como está le habla a quien ya conoce el producto. Cámbialo para que atrape a quien todavía no se decide, y súbelo otra vez.';

    public const STAGE_HELP = 'Habla con quien todavía no se decide: elige TOFU o MOFU, y cambia lo que haga falta en el video.';

    public const ORIGIN_HELP = 'Abre el original y corrige desde cuándo está activo y cuántas copias tiene. O elige otra referencia.';

    /** La lista corta, de quien lleva muchas limpias seguidas (PieceLessons). La última mirada va siempre. */
    public const SHORT = ['orden', 'producto', 'convence', 'aida', 'ajeno', self::SEEN];

    private const PRODUCT = 'El producto es el nuestro, igual al de las fotos';

    private const FOREIGN = 'Sin logos, marcas de agua, textos ni precios. De nadie';

    /**
     * La lista de una pieza, en grupos.
     *
     * @param string $kind video o image (según el archivo que subió, no según lo que decía el encargo)
     * @param array{order: ?string, angle?: ?string, style?: ?string, varies?: bool, alone?: bool, own?: bool, look?: bool, short?: bool} $c order: la clave de su
     *     orden (PieceOrder), null si no se le pidió nada; varies: es la variación de un creativo; alone: el encargo tiene una sola
     *     pieza; own: la entrega el líder (no tiene a quién avisarle más que al dueño); look: lleva la última mirada (PieceLook), que
     *     reemplaza las partes de AIDA y «Lo vi completo»; short: la lista corta
     * @return list<array{title: ?string, points: list<array{key: string, label: string, help: string, grave: bool, reference: bool}>}>
     */
    public static function groups(string $kind, array $c): array
    {
        $angle = trim((string) ($c['angle'] ?? '')) ?: null;
        $order = self::order($kind, $c, $angle);
        $groups = $kind === 'image' ? [[null, [
            'orden' => $order,
            'angulo' => [$angle ? "Se entiende {$angle} sin explicarlo" : 'Se entiende el ángulo sin explicarlo', 'Mírala 3 segundos y tápala. ¿Quedó clara la idea?'],
            'producto' => [self::PRODUCT, 'Mira las fotos de al lado: color, forma, tamaño y empaque.'],
            'informacion' => ['Todo lo que dice está en la ficha', 'Revisa cada dato con la ficha. Si no está ahí, no lo digas.'],
            'ajeno' => [self::FOREIGN, 'Mira las esquinas y el fondo. No cuenta el texto que tú escribiste para el anuncio, siempre que no lleve precio.'],
            'legible' => ['Se lee completo en el celular', 'Mírala en el tamaño de celular que te mostramos. Si tienes que acercarte, agranda la letra.'],
            'limpia' => ['Sin deformaciones de IA, errores ni elementos de más', 'Mira manos, caras, letras y bordes del producto.'],
        ]]] : [
            ['Lo que se pidió', [
                'orden' => $order,
            ] + (self::newHook($c['order'] ?? null) ? [
                'hook' => ['Los primeros 3 segundos usan el hook de la referencia, con nuestro producto',
                    'Usa la misma idea y el mismo ritmo de la referencia. El producto que se ve es el nuestro, nunca el de ellos.'],
            ] : []) + [
                'angulo' => ['Todo el video habla de ' . ($angle ?? 'el ángulo del encargo'), 'Lee el ángulo y mira tu video: cada frase tiene que ayudar a esa idea. Si una frase habla de otra cosa, quítala.'],
            ]],
            ['Lo que dice y muestra', [
                'producto' => [self::PRODUCT, 'Mira las fotos de al lado: color, forma, tamaño y empaque. Si la IA lo cambió, usa una foto o una toma real.'],
                'informacion' => ['Todo lo que dice está en la ficha. No dice nada de lo que NO es', 'Revisa cada dato con la ficha: para qué sirve, medidas y resultados. Si no está ahí, no lo digas.'],
                'convence' => ['Convence: habla con fuerza y da ganas de comprar', 'Míralo como si fueras el cliente: ¿lo comprarías? La voz suena segura y con ganas, no leída.'],
                'aida' => ['Tiene las 4 partes: atención, interés, deseo y llamado a comprar',
                    'Atención: algo que detiene. Interés: su problema. Deseo: cómo mejora su vida. Al final, dile qué hacer: pedir o tocar el botón.'],
                'ajeno' => [self::FOREIGN, 'Mira las esquinas y el fondo de cada toma. Si aparece algo, recórtalo, tápalo o cambia la toma.'],
            ]],
            ['Cómo se ve', [
                'tomas' => ['Cada toma muestra el problema, el producto, el uso o el resultado. Ninguna es de un banco de videos',
                    'De cada toma, pregúntate qué cuenta. Si podría estar en el anuncio de cualquier producto, cámbiala.'],
                'ritmo' => ['Ninguna toma pasa de 3 segundos sin un cambio', 'Cuenta: uno, dos, tres. Un cambio es otra toma, un acercamiento o algo nuevo en pantalla.'],
                'subtitulos' => ['Tiene subtítulos de todo lo que se dice, sin faltas', 'Léelos sin sonido: se tiene que entender todo. Cuida los acentos y el nombre del producto.'],
            ]],
            ['Cómo se oye', [
                'voz' => ['Voz venezolana o neutra, clara, sin huecos de más de medio segundo', 'Escúchalo con audífonos. Entre frase y frase, corta los silencios.'],
                'musica' => ['Tiene música y no tapa la voz', 'Escúchalo en el celular. Si te cuesta entender una palabra, baja la música.'],
            ]],
            ['Para terminar', [
                self::SEEN => ['Lo vi completo, con sonido', 'Mira el archivo que subiste, no el del programa: al exportar a veces se daña una parte.'],
            ]],
        ];

        if ($c['short'] ?? false) {
            $groups = array_map(fn (array $g) => [$g[0], array_intersect_key($g[1], array_flip(self::SHORT))], $groups);
        }
        if ($c['look'] ?? false) {
            $groups = array_map(fn (array $g) => [$g[0], array_diff_key($g[1], array_flip(PieceLook::REPLACES))], $groups);
        }
        $groups = array_values(array_filter($groups, fn (array $g) => $g[1] !== []));

        return array_map(fn (array $g) => ['title' => $g[0], 'points' => array_map(fn (string $key, array $p) => [
            'key' => $key, 'label' => $p[0], 'help' => $p[1], 'grave' => in_array($key, self::GRAVE, true),
            // Solo si salió de una referencia: en «Una idea distinta» (y en «Idea propia», la de antes) no se sigue una al pie de la letra
            'reference' => $key === 'hook',
        ], array_keys($g[1]), $g[1])], $groups);
    }

    /** Cada formato con su artículo: "No se nota que es un testimonio". */
    private const A_STYLE = ['testimonio' => 'un testimonio', 'animado' => 'una animación con IA', 'venta_directa' => 'una venta directa', 'demostracion' => 'una demostración',
        'ugc' => 'UGC', 'antes_despues' => 'un antes y después', 'problema_solucion' => 'un problema–solución', 'entrevista' => 'una entrevista', 'imagen' => 'una imagen'];

    /** Lo que no está en la lista: se escribe en la nota. */
    public const OTHER = 'otra';

    /**
     * Lo mismo, dicho al revés: lo que toca quien revisa cuando la pieza no cumple (dueño, 22/12/2026, paso 5; los textos, en
     * guias/trabajo/FICHA-DEVOLVER.md). Primero, lo que se pidió en esa pieza; después, lo de siempre.
     *
     * @param array $c lo mismo que groups()
     * @param ?string $source de dónde salió la pieza: en «Una idea distinta» no se sigue la referencia: se tiene que notar la idea
     * @return list<array{title: ?string, asks: list<array{key: string, point: string, label: string, text: ?string, short: string, help: ?string, grave: bool, options: list<array{key: string, label: string, text: string, short: string}>}>}>
     *     label: lo que toca quien revisa; text: lo que lee el editor; short: lo que dice la campanita; options: si hay que decir cuál
     */
    public static function asks(string $kind, array $c, ?string $source = null): array
    {
        $image = $kind === 'image';
        $key = $c['order'] ?? null;
        $angle = trim((string) ($c['angle'] ?? '')) ?: null;
        $helps = array_column(array_merge(...array_column(self::groups($kind, ['look' => false] + $c), 'points')), 'help', 'key') + ['hook' => 'Mira solo los primeros 3 segundos. ¿Te quedarías a ver el resto?'];
        $ask = fn (string $ask, string $point, string $label, ?string $text = null, ?string $short = null, array $options = []) => [
            'key' => $ask, 'point' => $point, 'name' => self::NAMES[$point] ?? null, 'label' => $label, 'text' => $text ?? $label,
            'short' => $short ?? mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1), 'help' => $helps[$point] ?? null,
            'grave' => in_array($point, self::GRAVE, true), 'options' => $options,
        ];
        $groups = [['Lo que se pidió', self::orderAsks($ask, $key, $c, $angle, $image, $source)]];
        $product = $ask('producto', 'producto', 'No es nuestro producto', 'El producto no es el nuestro o no se ve igual al de las fotos');
        $foreign = $ask('ajeno', 'ajeno', 'Algo ajeno o un precio', 'Aparece un logo, una marca de agua, un texto de otro o un precio');
        $info = $ask('informacion', 'informacion', 'Dice algo que no es', 'Dice algo que no está en la ficha');
        if ($image) {
            $groups[] = ['Lo demás', [$product, $foreign, $info,
                $ask('angulo', 'angulo', 'No se entiende', 'El ángulo no se entiende sin explicarlo'),
                $ask('legible', 'legible', 'No se lee', 'No se lee completo en el celular'),
                $ask('limpia', 'limpia', 'Deforme', 'Tiene deformaciones de IA, errores o elementos de más'),
            ]];
        } else {
            $part = fn (string $k, string $label, string $text) => ['key' => "aida_{$k}", 'label' => $label, 'text' => $text, 'short' => mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1)];
            $groups[] = ['Lo que dice y muestra', array_values(array_filter([$product, $foreign,
                $ask('aida', 'aida', 'Le falta una parte', null, null, [
                    $part('atencion', 'Atención', 'Le falta la atención'), $part('interes', 'Interés', 'Le falta el interés'),
                    $part('deseo', 'Deseo', 'Le falta el deseo'), $part('llamado', 'Llamado', 'Le falta el llamado a comprar'),
                ]),
                // Si se pidió dejar el hook igual, no es del editor
                in_array($key, ['after_hook', 'middle', 'close', 'click'], true) ? null : $ask('hook', 'hook', 'Hook flojo', 'El hook no detiene a la gente'),
                $ask('angulo', 'angulo', 'Se sale del ángulo', 'Hay partes que hablan de otra cosa'),
                $info,
                $ask('convence', 'convence', 'No convence', 'Le falta fuerza: no da ganas de comprar'),
            ]))];
            $groups[] = ['Cómo se ve', [
                $ask('ritmo', 'ritmo', 'Lento', 'Hay tomas de más de 3 segundos sin un cambio', 'tomas largas'),
                $ask('tomas', 'tomas', 'Tomas de relleno', 'Hay tomas que no cuentan nada o son de un banco de videos'),
                $ask('subtitulos', 'subtitulos', 'Subtítulos', 'Faltan subtítulos, tienen faltas o no se leen', 'los subtítulos'),
            ]];
            $groups[] = ['Cómo se oye', [
                $ask('voz', 'voz', 'Voz', 'La voz no es clara, no suena venezolana o neutra, o tiene huecos', 'la voz'),
                $ask('musica', 'musica', 'Música', 'Falta la música o tapa la voz', 'la música'),
            ]];
        }
        $groups[] = [null, [array_replace($ask(self::OTHER, self::OTHER, 'Otra cosa'), ['text' => null])]];

        return array_map(fn (array $g) => ['title' => $g[0], 'asks' => $g[1]], $groups);
    }

    /** Lo que se pidió en esa pieza, dicho al revés: de 1 a 3 frases. */
    private static function orderAsks(\Closure $ask, ?string $key, array $c, ?string $angle, bool $image, ?string $source): array
    {
        $hook = $image ? 'Lo primero que se ve' : 'El hook';
        $order = fn (string $k, string $label, ?string $short = null) => $ask("orden_{$k}", 'orden', $label, null, $short);
        // En una imagen no hay punto del hook: lo primero que se ve es parte de lo que se pidió
        $first = fn (string $k, string $label) => $ask("hook_{$k}", $image ? 'orden' : 'hook', $label);
        $follow = fn () => match ($source) {
            'own' => null,
            PieceIdea::SOURCE => $order('idea', 'No se nota la idea que quería traer'),
            default => $first('referencia', 'No sigue la referencia'),
        };
        $rest = fn () => $order('resto', 'Lo demás no quedó igual');
        $before = fn () => $order('antes', 'Lo de antes cambió');
        $same = fn () => $order('mensaje', 'Ya no se entiende lo mismo');

        return array_values(array_filter(match (true) {
            $key === null => [$order('correccion', 'No corrigió lo que se le pidió')],
            in_array($key, ['hook', 'fatigue', 'winner_hook'], true) => [$rest(), $first('referencia', "{$hook} no es " . ($image ? 'lo' : 'el') . ' de la referencia'),
                $first('conecta', "{$hook} no conecta con lo que sigue")],
            $key === 'after_hook' => [$order('hook', "{$hook} cambió"), $order('directo', 'No va más rápido ni más directo'), $same()],
            $key === 'middle' => [$order('inicio', 'El inicio cambió'), $order('medio', 'El medio sigue lento'), $same()],
            $key === 'close' => [$before(), $order('cierre', 'El cierre sigue largo o llama tarde a comprar')],
            $key === 'click' => [$before(), $order('llamado', 'El llamado es casi el mismo'), $order('hacer', 'No dice qué hacer')],
            $key === 'format' => [$order('mensaje', 'No dice lo mismo'), $order('formato', isset(self::A_STYLE[$c['style'] ?? '']) ? 'No se nota que es ' . self::A_STYLE[$c['style']] : 'No se nota el formato que se pidió')],
            $key === 'new_concept' => [$order('angulo', $angle ? "No habla de {$angle}" : 'No habla del ángulo del encargo'),
                ($c['alone'] ?? false) ? null : $order('distinta', 'Se parece a otra pieza'), $follow()],
            $key === 'new_angle' => [$order('angulo', ($angle ?? 'El ángulo') . ' no se entiende al principio', $angle ? "{$angle} no se entiende al principio" : null), $follow()],
            $key === 'top_funnel' => [$order('problema', 'No empieza por el problema'), $order('inicio', 'No se entiende en los primeros segundos')],
            (bool) ($c['varies'] ?? false) => [$order('cambio', 'No se nota qué cambió'), $order('mensaje', 'El mensaje cambió')],
            default => [$order('encargo', 'No hace lo que dice el encargo')],
        }));
    }

    /** ¿Lleva un hook nuevo? Los que cambian solo el hook y todo lo que se hace desde cero. */
    private static function newHook(?string $order): bool
    {
        return in_array($order, ['hook', 'fatigue', 'winner_hook', 'new_concept', 'new_angle', 'top_funnel'], true);
    }

    /** @return array{0: string, 1: string} el punto de su orden: lo que se le pidió, dicho por quien lo hizo */
    private static function order(string $kind, array $c, ?string $angle): array
    {
        $image = $kind === 'image';
        $key = $c['order'] ?? null;
        $label = match (true) {
            $key === null => 'Corregí lo que me pidieron', // un batch ya hecho que se cargó y se devolvió
            in_array($key, ['hook', 'fatigue', 'winner_hook'], true) => $image ? 'Cambié solo lo primero que se ve y se lee; lo demás quedó igual' : 'Cambié solo el hook; lo demás quedó igual',
            $key === 'after_hook' => 'El hook quedó igual; cambié lo que sigue',
            $key === 'middle' => 'El inicio quedó igual; cambié el medio',
            $key === 'close' => 'Cambié solo el cierre',
            $key === 'click' => 'Cambié solo el llamado a comprar',
            $key === 'format' => 'Es el mismo mensaje, en ' . (PieceOrder::styleName($c['style'] ?? null) ?? 'otro formato'),
            in_array($key, ['new_concept', 'new_angle', 'top_funnel'], true) => 'Es una idea nueva' . ($angle ? " de {$angle}" : '') . (($c['alone'] ?? false) ? '' : ', distinta a las otras piezas'),
            default => 'Hice lo que dice el encargo',
        };
        $tell = ($c['own'] ?? false) ? 'avísalo' : 'avísale a tu líder';
        $help = match (true) {
            $key === null => 'Lee otra vez lo que te pidieron y compruébalo en tu archivo, punto por punto.',
            $image => "Compárala con lo que pide el encargo. Si cambiaste algo más, {$tell}.",
            (bool) ($c['varies'] ?? false) => "Compara tu video con el original, uno al lado del otro. Si cambiaste algo más, {$tell}.",
            default => "Compáralo con lo que pide el encargo. Si hiciste algo distinto, {$tell}.",
        };

        return [$label, $help];
    }
}

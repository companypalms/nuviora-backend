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
        'limpia' => 'Que se vea limpia',
    ];

    private const PRODUCT = 'El producto es el nuestro, igual al de las fotos';

    private const FOREIGN = 'Sin logos, marcas de agua, textos ni precios. De nadie';

    /**
     * La lista de una pieza, en grupos.
     *
     * @param string $kind video o image (según el archivo que subió, no según lo que decía el encargo)
     * @param array{order: ?string, angle?: ?string, style?: ?string, varies?: bool, alone?: bool, own?: bool} $c order: la clave de su
     *     orden (PieceOrder), null si no se le pidió nada; varies: es la variación de un creativo; alone: el encargo tiene una sola
     *     pieza; own: la entrega el líder (no tiene a quién avisarle más que al dueño)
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

        return array_map(fn (array $g) => ['title' => $g[0], 'points' => array_map(fn (string $key, array $p) => [
            'key' => $key, 'label' => $p[0], 'help' => $p[1], 'grave' => in_array($key, self::GRAVE, true),
            // Solo si salió de una referencia: con «Idea propia» no hay con qué compararlo
            'reference' => $key === 'hook',
        ], array_keys($g[1]), $g[1])], $groups);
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

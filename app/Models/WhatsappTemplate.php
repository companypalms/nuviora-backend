<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappTemplate extends Model
{
    /** Las letras que WhatsApp acepta en el título (el encabezado de texto) de una plantilla, contando lo fijo. */
    public const HEADER_MAX = 60;

    protected $fillable = [
        'name',
        'label',
        'body',
        'language',
        'is_official',
        'visible_to_sellers',
        'meta_components',
    ];

    protected $casts = [
        'is_official'        => 'boolean',
        'visible_to_sellers' => 'boolean',
        'meta_components'    => 'array',
    ];

    /**
     * .240 (whatsapp-14; dueño, 14/12/2026): los componentes que se le mandan a Meta para una plantilla, armados igual desde
     * «WhatsApp CRM» y desde el chat del pedido (antes el chat del pedido le ponía vars[0] a un encabezado de texto fijo, sin
     * {{n}}, y Meta la rechazaba). Un parámetro por cada {{n}} del encabezado y del cuerpo (vars[n-1], o vacío). Sin la
     * plantilla guardada (o sin sus componentes de Meta), las variables que lleguen van al cuerpo.
     * OJO (revisión de la .240, 15/12/2026): un encabezado de FOTO, video o documento no se manda (no tiene {{n}}), y Meta pide
     * ese archivo al enviar: esas plantillas siguen sin salir desde los dos chats, como ya pasaba en «WhatsApp CRM». Los envíos
     * automáticos que sí llevan archivo lo arman aparte (DeliveryPdfSender, ReportDelivery).
     * $headerVars (23/12/2026): los datos del título. Meta numera las casillas aparte en el título y en el cuerpo: los dos pueden
     * tener su {{1}}. Sin $headerVars, el título usa los del cuerpo, como siempre.
     */
    public static function sendComponents(?self $tpl, ?array $vars, ?array $headerVars = null): array
    {
        $vars = array_values($vars ?? []);
        $headerVars = $headerVars === null ? $vars : array_values($headerVars);
        $components = [];
        if ($tpl && !empty($tpl->meta_components)) {
            foreach ($tpl->meta_components as $component) {
                $rawType = strtoupper($component['type'] ?? '');
                if (!in_array($rawType, ['HEADER', 'BODY'], true)) {
                    continue;
                }
                preg_match_all('/\{\{(\d+)\}\}/u', (string) ($component['text'] ?? ''), $matches);
                $values = $rawType === 'HEADER' ? $headerVars : $vars;
                $parameters = [];
                foreach ($matches[1] ?? [] as $placeholderNum) {
                    $parameters[] = ['type' => 'text', 'text' => (string) ($values[(int) $placeholderNum - 1] ?? '')];
                }
                if ($parameters !== []) {
                    $components[] = ['type' => strtolower($rawType), 'parameters' => $parameters];
                }
            }

            return $components;
        }
        if ($vars !== []) {
            $components[] = ['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => (string) $v], $vars)];
        }

        return $components;
    }

    /**
     * Por qué el título no puede salir así, o null si cabe (23/12/2026; «confirmacion_basica»: Meta rechazaba la plantilla entera,
     * 132005, y el chat quedaba como contestado). Lo revisan los dos envíos a mano ANTES de crear el mensaje. Solo mira un título
     * con casillas: el fijo ya lo aprobó Meta. Cuenta como el panel (un emoji vale 2), para que los dos digan lo mismo.
     */
    public static function headerProblem(?self $tpl, ?array $vars, ?array $headerVars = null): ?string
    {
        foreach ($tpl?->meta_components ?? [] as $component) {
            $text = (string) ($component['text'] ?? '');
            if (strtoupper($component['type'] ?? '') !== 'HEADER' || !preg_match('/\{\{\d+\}\}/', $text)) {
                continue;
            }
            $length = intdiv(strlen(mb_convert_encoding(self::withVars($text, array_values($headerVars ?? $vars ?? [])), 'UTF-16LE', 'UTF-8')), 2);
            if ($length > self::HEADER_MAX) {
                return "El título de esta plantilla lleva {$length} letras y WhatsApp acepta " . self::HEADER_MAX . '. No se mandó nada. '
                    // sin header_vars es un panel abierto desde antes, con una sola casilla para el título y el mensaje
                    . ($headerVars === null ? 'Recarga la página para ver la casilla del título y escribe ahí algo corto.' : 'Escribe un título más corto.');
            }
        }

        return null;
    }

    /** El texto con cada {{n}} cambiado por su dato. Una casilla sin dato queda como está. */
    private static function withVars(string $text, array $vars): string
    {
        foreach ($vars as $index => $value) {
            $text = str_replace('{{' . ($index + 1) . '}}', (string) $value, $text);
        }

        return $text;
    }

    /**
     * Render the template body replacing placeholders {{1}}, {{2}}, etc. with provided vars.
     * $headerVars: los datos del título, si van aparte (ver sendComponents).
     */
    public function render(array $vars, ?array $headerVars = null): string
    {
        $renderedBody = $this->body;
        // Also check if there's a header to prepend
        $headerText = '';
        if (!empty($this->meta_components)) {
            foreach ($this->meta_components as $component) {
                if (($component['type'] ?? '') === 'HEADER') {
                    $headerText = ($component['text'] ?? '') . "\n\n";
                }
                // Fallback: If body string is empty or doesn't look like it has placeholders, try getting it from META
                if (($component['type'] ?? '') === 'BODY' && (empty($renderedBody) || !str_contains($renderedBody, '{{'))) {
                    $renderedBody = $component['text'] ?? '';
                }
            }
        }

        $fullText = self::withVars($headerText, $headerVars === null ? $vars : array_values($headerVars)) . self::withVars((string) $renderedBody, $vars);

        // If rendering still fails to find variables and it's mostly empty, just show the template name
        if (trim($fullText) === '') {
            return "Plantilla: " . $this->name;
        }

        return $fullText;
    }
}

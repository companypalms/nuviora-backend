<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappTemplate extends Model
{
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
     */
    public static function sendComponents(?self $tpl, ?array $vars): array
    {
        $vars = array_values($vars ?? []);
        $components = [];
        if ($tpl && !empty($tpl->meta_components)) {
            foreach ($tpl->meta_components as $component) {
                $rawType = strtoupper($component['type'] ?? '');
                if (!in_array($rawType, ['HEADER', 'BODY'], true)) {
                    continue;
                }
                preg_match_all('/\{\{(\d+)\}\}/u', (string) ($component['text'] ?? ''), $matches);
                $parameters = [];
                foreach ($matches[1] ?? [] as $placeholderNum) {
                    $parameters[] = ['type' => 'text', 'text' => (string) ($vars[(int) $placeholderNum - 1] ?? '')];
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
     * Render the template body replacing placeholders {{1}}, {{2}}, etc. with provided vars.
     */
    public function render(array $vars): string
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

        $fullText = $headerText . $renderedBody;

        foreach ($vars as $index => $value) {
            $placeholder = '{{' . ($index + 1) . '}}';
            $fullText = str_replace($placeholder, (string)$value, $fullText);
        }

        // If rendering still fails to find variables and it's mostly empty, just show the template name
        if (trim($fullText) === '') {
            return "Plantilla: " . $this->name;
        }

        return $fullText;
    }
}

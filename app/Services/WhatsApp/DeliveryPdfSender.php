<?php

namespace App\Services\WhatsApp;

use App\Constants\OrderStatus;
use App\Models\Client;
use App\Models\DeliveryPdfSend;
use App\Models\Product;
use App\Models\Status;
use App\Models\WhatsappMessage;
use App\Services\WhatsAppService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * `.106` (dueño, 2026-11-05): el PDF de un producto (ej. la guía de uso) al cliente que lo recibió. Sale 10 minutos después
 * de que el pedido se marca Entregado, a cualquier hora, si la orden sigue en Entregado y el cliente tiene la ventana de
 * 24 horas abierta (escribió en las últimas 24 h): un documento suelto, sin plantilla de Meta y gratis. Con la ventana
 * cerrada se sigue revisando hasta 24 horas después de la entrega (si el cliente escribe, sale en ese momento); si no
 * escribe, no se manda. Una sola vez por cliente y producto, y solo a los pedidos entregados desde que se subió el PDF.
 * Si Meta falla, se reintenta hasta 3 veces con 10 minutos entre intentos. n8n y su mensaje de Entregado no se tocan.
 *
 * `.195` (dueño, 2026-11-30, "A todos (plantilla)": la guía de cuidados del Solo Brillo tiene que llegarle a todos): con la
 * ventana cerrada sale con la plantilla de Meta TEMPLATE (el PDF en el encabezado y un texto fijo), en cuanto Meta la tenga
 * aprobada; mientras no lo esté, todo sigue como en la `.106`. Con la ventana abierta, igual que antes (gratis y con el
 * texto del producto).
 */
class DeliveryPdfSender
{
    public const WAIT_MINUTES = 10;
    public const LOOKBACK_HOURS = 24;
    public const MAX_ATTEMPTS = 3;
    public const DEFAULT_CAPTION = '¡Hola {nombre}! 💕 Gracias por tu compra. Aquí tienes la guía de tu {producto} para que le saques el máximo provecho. Si tienes alguna duda, escríbenos por aquí 😊';

    /** `.195`: la plantilla de Meta del PDF con la ventana cerrada (Utilidad, Español, encabezado Documento). */
    public const TEMPLATE = 'guia_de_tu_producto';
    public const TEMPLATE_TEXT = "¡Hola {{1}}! Te enviamos la guía de uso y cuidados de tu {{2}}. Léela antes de usarlo por primera vez: ahí están los pasos y las precauciones. Si tienes alguna duda, escríbenos por aquí 😊";
    public const TEMPLATE_EXAMPLES = ['María', 'Solo Brillo'];
    /** Cada cuánto se le vuelve a preguntar a Meta si la plantilla está aprobada (el comando corre cada minuto). */
    public const TEMPLATE_CHECK_MINUTES = 10;

    public function __construct(private WhatsAppService $whatsapp)
    {
    }

    /**
     * Los PDFs que ya les toca a los pedidos entregados, uno por cliente y producto (el pedido entregado primero).
     * @return Collection<int, object{order_id: int, client_id: int, product_id: int, delivered_at: string, window_open: bool}>
     */
    public function due(): Collection
    {
        $deliveredId = Status::where('description', OrderStatus::ENTREGADO)->value('id');
        if (!$deliveredId) {
            return collect();
        }
        $rows = DB::table('orders as o')
            ->join('order_products as op', 'op.order_id', '=', 'o.id')
            ->join('products as p', 'p.id', '=', 'op.product_id')
            ->where('o.status_id', $deliveredId)
            ->whereNotNull('o.client_id')
            ->whereNotNull('p.delivery_pdf_path')
            ->where('o.delivered_at', '>=', now()->subHours(self::LOOKBACK_HOURS)->toDateTimeString())
            ->where('o.delivered_at', '<=', now()->subMinutes(self::WAIT_MINUTES)->toDateTimeString())
            ->whereColumn('o.delivered_at', '>=', 'p.delivery_pdf_since')
            ->select('o.id as order_id', 'o.client_id', 'o.delivered_at', 'p.id as product_id')
            ->distinct()
            ->orderBy('o.delivered_at')
            ->get()
            ->unique(fn ($r) => "{$r->client_id}|{$r->product_id}")
            ->values();
        if ($rows->isEmpty()) {
            return $rows;
        }

        $sends = DeliveryPdfSend::whereIn('client_id', $rows->pluck('client_id')->unique())->get()
            ->keyBy(fn ($s) => "{$s->client_id}|{$s->product_id}");
        $clients = Client::whereIn('id', $rows->pluck('client_id')->unique())->get()->keyBy('id');

        return $rows->filter(function ($r) use ($sends) {
            $send = $sends["{$r->client_id}|{$r->product_id}"] ?? null;

            return !$send || ($send->status === DeliveryPdfSend::FAILED && $send->attempts < self::MAX_ATTEMPTS
                && (!$send->last_attempt_at || $send->last_attempt_at->lte(now()->subMinutes(self::WAIT_MINUTES))));
        })->map(function ($r) use ($clients) {
            $r->window_open = (bool) $clients->get($r->client_id)?->isWhatsappWindowOpen();

            return $r;
        })->values();
    }

    /**
     * CLIENTE (S4 del estudio de la seguridad del inventario, la tabla de respuestas: «Al cliente le manda gracias_por_avisarnos
     * y, si el producto tiene guía, la guía en PDF: decir la verdad le conviene»): cuando el cliente toca «Sí, me lo entregaron»
     * en «¿Te lo entregaron?», le llega la guía de cada producto del pedido que tenga PDF. Como la `.106`: una sola vez por
     * cliente y producto (si ya la recibió, no se repite) y, con la ventana cerrada, la plantilla de la `.195` si Meta la tiene
     * aprobada (si no, no sale). El botón le abre la ventana de 24 horas: casi siempre sale como PDF suelto, gratis.
     * @return int cuántas guías salieron
     */
    public function sendForConfirmedDelivery(\App\Models\Order $order): int
    {
        if (!$order->client_id || !\App\Support\SchemaCheck::hasTable('delivery_pdf_sends')
            || !\App\Support\SchemaCheck::hasColumn('products', 'delivery_pdf_path')) {
            return 0;
        }
        $client = Client::find($order->client_id);
        $products = DB::table('order_products as op')->join('products as p', 'p.id', '=', 'op.product_id')
            ->where('op.order_id', $order->id)->whereNotNull('p.delivery_pdf_path')->distinct()->pluck('p.id');
        $sent = 0;
        foreach ($products as $productId) {
            if (DeliveryPdfSend::where('client_id', $order->client_id)->where('product_id', $productId)->where('status', DeliveryPdfSend::SENT)->exists()) {
                continue; // ya le llegó esa guía (con una entrega anterior)
            }
            $viaTemplate = false;
            if (!$client?->isWhatsappWindowOpen()) {
                if (!$this->templateStatus()['active']) {
                    continue;
                }
                $viaTemplate = true;
            }
            $error = $this->send((object) ['order_id' => $order->id, 'client_id' => (int) $order->client_id, 'product_id' => (int) $productId], $viaTemplate);
            $sent += $error === null ? 1 : 0;
        }

        return $sent;
    }

    /**
     * Manda los que tocan (o, con $dryRun, solo dice cuáles). Los de ventana cerrada esperan: no gastan intentos.
     * @return array{sent: int, failed: int, waiting: int, items: array<int, array{order_id: int, product_id: int, result: string}>}
     */
    public function run(bool $dryRun = false): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'waiting' => 0, 'items' => []];
        $template = null; // se le pregunta a Meta solo si hace falta (alguien con la ventana cerrada)
        foreach ($this->due() as $r) {
            $viaTemplate = false;
            if (!$r->window_open) {
                $template ??= $this->templateStatus()['active'];
                if (!$template) {
                    $out['waiting']++;
                    $out['items'][] = ['order_id' => $r->order_id, 'product_id' => $r->product_id, 'result' => 'ventana cerrada y la plantilla no está activa en Meta: espera a que el cliente escriba'];
                    continue;
                }
                $viaTemplate = true;
            }
            $how = $viaTemplate ? 'con la plantilla' : 'como PDF suelto';
            if ($dryRun) {
                $out['items'][] = ['order_id' => $r->order_id, 'product_id' => $r->product_id, 'result' => "se mandaría ahora {$how}"];
                continue;
            }
            $error = $this->send($r, $viaTemplate);
            $out[$error ? 'failed' : 'sent']++;
            $out['items'][] = ['order_id' => $r->order_id, 'product_id' => $r->product_id, 'result' => $error ? "falló ({$how}): {$error}" : "enviado {$how}"];
        }

        return $out;
    }

    /**
     * `.195`: si Meta tiene aprobada la plantilla TEMPLATE con un documento en el encabezado. Se guarda unos minutos: el
     * comando corre cada minuto y la pantalla del producto también la muestra.
     * @return array{active: bool, status: string}
     */
    public function templateStatus(): array
    {
        return Cache::remember('delivery_pdf_template_status', now()->addMinutes(self::TEMPLATE_CHECK_MINUTES), function () {
            $list = $this->whatsapp->getMetaTemplates(self::TEMPLATE);
            if (!isset($list['data'])) {
                return ['active' => false, 'status' => 'No se pudo preguntar a Meta si la plantilla está activa.'];
            }
            $template = collect($list['data'])->first(fn ($t) => ($t['name'] ?? null) === self::TEMPLATE && str_starts_with((string) ($t['language'] ?? ''), 'es'));
            if (!$template) {
                return ['active' => false, 'status' => 'La plantilla todavía no existe en Meta.'];
            }
            if (($template['status'] ?? '') !== 'APPROVED') {
                return ['active' => false, 'status' => 'Meta todavía no la aprueba (' . ($template['status'] ?? 'sin estado') . ').'];
            }
            $header = collect($template['components'] ?? [])->firstWhere('type', 'HEADER');
            if (($header['format'] ?? null) !== 'DOCUMENT') {
                return ['active' => false, 'status' => 'La plantilla no lleva un documento en el encabezado: créala con encabezado «Documento».'];
            }

            return ['active' => true, 'status' => 'Activa en Meta.'];
        });
    }

    /** `.195`: las variables de la plantilla: el primer nombre y el producto (Meta no manda una variable vacía). */
    public static function templateParams(Product $product, ?Client $client): array
    {
        $name = trim(explode(' ', trim((string) $client?->first_name))[0] ?? '');

        return [$name ?: 'Cliente', $product->showable_name ?: ($product->name ?: ($product->title ?: 'producto'))];
    }

    /** El texto que acompaña al PDF, con {nombre} y {producto} ya puestos. */
    public static function caption(Product $product, ?Client $client): string
    {
        $name = trim(explode(' ', trim((string) $client?->first_name))[0] ?? '');
        $text = strtr(trim((string) $product->delivery_pdf_caption) ?: self::DEFAULT_CAPTION, [
            '{nombre}' => $name,
            '{producto}' => $product->showable_name ?: ($product->name ?: $product->title),
        ]);

        // Sin nombre no queda "¡Hola !": se quita el espacio antes del signo
        return trim(preg_replace('/ +([!,.])/u', '$1', $text));
    }

    /**
     * Manda uno: como PDF suelto (ventana abierta) o con la plantilla (`.195`, ventana cerrada). Devuelve null si salió, o el
     * motivo del fallo (queda anotado para reintentar).
     */
    private function send(object $r, bool $viaTemplate = false): ?string
    {
        $product = Product::find($r->product_id);
        $client = Client::find($r->client_id);
        $params = self::templateParams($product, $client);
        // En el chat queda el texto que le llegó: el del producto o el de la plantilla
        $body = $viaTemplate
            ? preg_replace_callback('/\{\{(\d+)\}\}/', fn ($m) => $params[(int) $m[1] - 1] ?? '', self::TEMPLATE_TEXT)
            : self::caption($product, $client);
        $disk = Storage::disk('public');

        $message = WhatsappMessage::create([
            'order_id' => $r->order_id,
            'client_id' => $client->id,
            'body' => $body,
            'media' => ['link' => $disk->url($product->delivery_pdf_path), 'type' => 'document'],
            'is_from_client' => false,
            'message_type' => WhatsappMessage::TYPE_AUTOMATED,
            'template_name' => $viaTemplate ? self::TEMPLATE : null,
            'status' => 'sending',
            'sent_at' => now(),
        ]);

        $error = null;
        $result = null;
        if (!$disk->exists($product->delivery_pdf_path)) {
            $error = 'el PDF no está en el servidor: vuelve a subirlo en el producto.';
        } else {
            $upload = $this->whatsapp->uploadMedia($disk->path($product->delivery_pdf_path), 'application/pdf');
            if (!is_array($upload) || empty($upload['id'])) {
                $error = 'no se pudo subir el PDF a WhatsApp' . ($this->whatsapp->lastError ? ": {$this->whatsapp->lastError}" : '.');
            } else {
                $result = $viaTemplate
                    ? $this->whatsapp->sendTemplate($client->phone, self::TEMPLATE, 'es', [
                        ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => ['id' => $upload['id'], 'filename' => $product->delivery_pdf_name]]]],
                        ['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => $p], $params)],
                    ])
                    : $this->whatsapp->sendMedia($client->phone, $upload['id'], 'document', $body, $product->delivery_pdf_name);
                if (empty($result['messages'][0]['id'])) {
                    $error = WhatsAppService::failureFields($result)['error_reason'];
                }
            }
        }

        if ($error) {
            $message->update(['status' => 'failed'] + ($result ? WhatsAppService::failureFields($result) : ['error_code' => null, 'error_reason' => mb_substr($error, 0, 500)]));
        } else {
            $message->update(['message_id' => $result['messages'][0]['id'], 'status' => 'sent']);
            event(new \App\Events\WhatsappMessageReceived($message->fresh()->load('client', 'order')));
        }

        $send = DeliveryPdfSend::firstOrNew(['client_id' => $client->id, 'product_id' => $product->id]);
        $send->fill([
            'order_id' => $r->order_id,
            'status' => $error ? DeliveryPdfSend::FAILED : DeliveryPdfSend::SENT,
            'attempts' => ($send->attempts ?? 0) + 1,
            'error' => $error ? mb_substr($error, 0, 500) : null,
            'last_attempt_at' => now(),
            'sent_at' => $error ? null : now(),
        ])->save();

        return $error;
    }
}

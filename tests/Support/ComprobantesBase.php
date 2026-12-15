<?php

namespace Tests\Support;

use App\Models\Order;
use App\Models\ReceiptCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Plan `.226` (los comprobantes con IA, dueño 14/12/2026 y 15/12/2026): la base de sus pruebas (ReceiptUploadTest,
 * ReceiptQueueTest, ReceiptDeleteTrailTest, AiHealthTest y ReceiptModeTest). Arma lo de PedidosBase (los cambios de estado) y
 * le suma los comprobantes, sus revisiones, la cuenta de pago móvil de la empresa, las fallas de la IA y el formulario de la
 * tienda. OpenAI es de mentira (Http::fake con la forma de la Responses API) y las fotos van a un disco de mentira. En la base
 * en memoria: no toca la base local ni OpenAI.
 */
final class ComprobantesBase
{
    /** La cuenta de pago móvil de la empresa: Banesco, 0414-1234567, V-12345678. */
    public const TELEFONO = '0414-1234567';

    public const CEDULA = 'V-12345678';

    public static function esquema(): void
    {
        PedidosBase::esquema();
        Schema::create('payment_receipts', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('path'), $t->string('original_name')->nullable(),
            $t->string('file_sha256')->nullable(), $t->string('image_dhash')->nullable(), $t->timestamps()]);
        Schema::create('receipt_checks', function ($t) {
            $t->id();
            $t->unsignedBigInteger('payment_receipt_id')->unique();
            $t->unsignedBigInteger('order_id');
            $t->string('status', 16)->default('pending');
            $t->string('kind', 16)->nullable();
            $t->json('extracted')->nullable();
            $t->json('issues')->nullable();
            $t->string('reference', 64)->nullable();
            $t->decimal('amount', 14, 2)->nullable();
            $t->string('currency', 8)->nullable();
            $t->unsignedBigInteger('company_account_id')->nullable();
            $t->string('duplicate_reason')->nullable();
            $t->unsignedBigInteger('duplicate_of_check_id')->nullable();
            $t->string('model', 64)->nullable();
            $t->string('response_id', 128)->nullable();
            $t->unsignedInteger('input_tokens')->nullable();
            $t->unsignedInteger('output_tokens')->nullable();
            $t->text('error')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 300)->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_15_131324_add_retry_queued_at_to_receipt_checks.php'))->up();
        (require database_path('migrations/2026_12_15_131323_create_ai_failures_table.php'))->up();
        Schema::create('company_accounts', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('method')->nullable();
            $t->string('currency')->nullable();
            $t->json('details')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('takes_orders')->default(true);
            $t->timestamps();
        });
        Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'),
            $t->string('entity_type')->nullable(), $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(),
            $t->string('reason', 500)->nullable(), $t->timestamp('created_at')->nullable()]);
        // el pedido del formulario de la tienda (la tasa rara): lo que lee Storefront\PrepaidState
        Schema::create('storefront_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->string('payment')->nullable(),
            $t->decimal('rate', 14, 4)->nullable(), $t->decimal('system_rate', 14, 4)->nullable(), $t->decimal('total_usd', 10, 2)->nullable(),
            $t->string('confirm_status')->nullable(), $t->timestamp('confirm_sent_at')->nullable(), $t->timestamps()]);
        (require database_path('migrations/2026_12_15_131325_add_rate_approval_to_storefront_orders.php'))->up();
        // lo que escribe «Entregado» (las comisiones)
        Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
            $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
        Schema::create('jobs', fn ($t) => [$t->id(), $t->string('queue')->index(), $t->longText('payload'), $t->unsignedTinyInteger('attempts'),
            $t->unsignedInteger('reserved_at')->nullable(), $t->unsignedInteger('available_at'), $t->unsignedInteger('created_at')]);
        DB::table('company_accounts')->insert(['id' => 6, 'name' => 'Pago móvil Banesco', 'method' => 'pago_movil', 'currency' => 'VES',
            'details' => json_encode([['label' => 'Banco', 'value' => 'Banesco (0134)'], ['label' => 'Teléfono', 'value' => self::TELEFONO],
                ['label' => 'Cédula', 'value' => self::CEDULA]])]);
        Storage::fake('public');
    }

    /** La revisión prendida en $mode, con una clave de mentira (nunca se llama a OpenAI de verdad). */
    public static function modo(string $mode): void
    {
        config(['services.receipt_checks.mode' => $mode, 'services.openai.key' => 'sk-prueba', 'services.openai.receipt_fallback_model' => null]);
    }

    /** Un pedido de $20 pagado por pago móvil a Bs 40 (Bs 800), en ese estado. */
    public static function pedido(string $estado = 'En ruta', array $extra = [], string $metodo = 'PAGOMOVIL'): Order
    {
        $order = PedidosBase::pedidoEn($estado, $extra + ['current_total_price' => 20]);
        DB::table('order_payments')->insert(['order_id' => $order->id, 'method' => $metodo, 'amount' => 20, 'rate' => 40]);

        return $order;
    }

    /** Un comprobante subido a la orden con su revisión ya guardada (sin la IA). Devuelve la revisión. */
    public static function revision(Order $order, string $status, array $issues = [], array $extra = []): ReceiptCheck
    {
        $receipt = DB::table('payment_receipts')->insertGetId(['order_id' => $order->id, 'path' => 'payment_receipts/' . uniqid() . '.jpg',
            'original_name' => $extra['original_name'] ?? 'captura.jpg', 'created_at' => $extra['created_at'] ?? now(), 'updated_at' => now()]);
        unset($extra['original_name']);
        DB::table('orders')->where('id', $order->id)->update(['payment_receipt' => 'payment_receipts/x.jpg']);
        $id = DB::table('receipt_checks')->insertGetId($extra + ['payment_receipt_id' => $receipt, 'order_id' => $order->id, 'status' => $status,
            'kind' => 'pago_movil', 'issues' => json_encode($issues), 'created_at' => now(), 'updated_at' => now()]);

        return ReceiptCheck::find($id);
    }

    public static function aviso(string $code, string $text, string $level = 'warning'): array
    {
        return ['level' => $level, 'code' => $code, 'text' => $text];
    }

    /** Lo que «lee» OpenAI de una foto: todos los campos del esquema, con un pago móvil de Bs 800 a la cuenta de la empresa. */
    public static function leido(array $x = []): array
    {
        return $x + ['tipo' => 'pago_movil', 'motivo_ilegible' => null, 'banco_origen' => 'Banesco', 'banco_destino' => 'Banesco', 'monto' => 800,
            'moneda' => 'VES', 'receptor_nombre' => null, 'receptor_telefono' => '04141234567', 'receptor_identificacion' => 'V12345678',
            'receptor_cuenta' => null, 'receptor_correo' => null, 'referencia' => '123456789', 'fecha' => today()->toDateString(), 'hora' => '10:30',
            'estado' => 'exitosa', 'efectivo_moneda' => null, 'efectivo_denominaciones' => [], 'efectivo_total_visible' => null, 'confianza' => 'alta',
            'confianza_campos' => ['monto' => 'alta', 'referencia' => 'alta', 'fecha' => 'alta', 'banco' => 'alta']];
    }

    /** La respuesta de la Responses API de OpenAI con ese JSON como texto. */
    public static function respuesta(array $data, int $status = 200): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['id' => 'resp_1', 'model' => 'gpt-6-luna', 'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($data)]]]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50]], $status);
    }

    /** Una foto «de verdad» (los bytes cuentan para la huella): $semilla cambia la imagen. */
    public static function foto(string $semilla = 'a', string $nombre = 'captura.jpg'): \Illuminate\Http\UploadedFile
    {
        $img = imagecreatetruecolor(80, 80);
        imagefill($img, 0, 0, imagecolorallocate($img, ord($semilla[0]) % 255, 120, 200));
        imagestring($img, 3, 5, 30, $semilla, imagecolorallocate($img, 0, 0, 0));
        ob_start();
        imagejpeg($img);
        $bytes = ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'nx226');
        file_put_contents($path, $bytes);

        return new \Illuminate\Http\UploadedFile($path, $nombre, 'image/jpeg', null, true);
    }
}

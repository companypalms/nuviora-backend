<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El formulario sin terminar (5A, dueño 15/12/2026; sin casilla de permiso: «No coloquemos ninguna casilla de permiso»): el
 * borrador de quien escribió su nombre y un WhatsApp válido en el formulario de la tienda y no lo envió. Guarda su nombre, su
 * WhatsApp, su oferta (y sus unidades: las ofertas cambian de número cuando el dueño las vuelve a guardar), su talla y su lugar,
 * de qué anuncio vino y un código corto para volver. **Nunca la dirección, los puntos de referencia, la cédula ni un pago: no
 * hay columnas para eso.** A los 7 días se borran sus datos personales (su nombre, su WhatsApp, las cookies de Meta, la visita y
 * el clic del anuncio que va en sus direcciones) y la fila queda para los números. Lo de los mensajes (notified_at, sent) lo usa
 * la 5B. Cada pedido del formulario guarda el borrador con el que volvió (draft_id).
 * Solo agrega: al volver atrás el código, la tabla y la columna se quedan sin uso.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('storefront_drafts')) {
            Schema::create('storefront_drafts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->string('code', 12)->unique();                       // para volver: 10 letras y números al azar
                $table->string('visitor_id', 40)->nullable();               // null a los 7 días
                $table->string('phone_last10', 10)->nullable()->index();    // null a los 7 días
                $table->string('phone', 20)->nullable();                    // +584141234567; null a los 7 días
                $table->string('name', 80)->nullable();                     // null a los 7 días
                $table->unsignedBigInteger('offer_id')->nullable();
                $table->unsignedTinyInteger('units')->nullable();           // las de esa oferta
                $table->unsignedBigInteger('variant_id')->nullable();
                $table->unsignedBigInteger('city_id')->nullable();          // a domicilio
                $table->string('state', 60)->nullable();                    // por encomienda (el resto del país)
                $table->string('landing_url', 500)->nullable();             // la primera página que vio, con las marcas del anuncio (sin el fbclid a los 7 días)
                $table->string('referrer', 500)->nullable();                // solo el sitio a los 7 días
                $table->string('page_url', 500)->nullable();                // la página donde se fue (sin el fbclid a los 7 días)
                $table->string('fbp', 120)->nullable();                     // null a los 7 días
                $table->string('fbc', 255)->nullable();                     // null a los 7 días
                $table->timestamp('last_activity_at')->nullable();
                $table->string('status', 16)->default('abierto');           // abierto, pidio, sin_terminar, recuperado, bloqueado, vencido
                $table->string('blocked_reason', 40)->nullable();           // send_failed, contact, fallback, limite, stock
                $table->timestamp('abandoned_at')->nullable();
                $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->timestamp('ordered_at')->nullable();
                $table->timestamp('notified_at')->nullable();               // 5B: el aviso a n8n
                $table->json('sent')->nullable();                           // 5B: [{n, template, message_id, at}]
                $table->timestamp('opened_at')->nullable();                 // la última vez que tocó «Terminar mi pedido»
                $table->unsignedSmallInteger('opened_count')->default(0);
                $table->unsignedSmallInteger('prefill_count')->default(0);
                $table->timestamp('erased_at')->nullable();
                $table->timestamps();
                $table->index(['product_id', 'visitor_id']);
                $table->index(['status', 'last_activity_at']);
                $table->index('abandoned_at');
            });
        }
        if (!Schema::hasColumn('storefront_orders', 'draft_id')) {
            Schema::table('storefront_orders', function (Blueprint $table) {
                $table->foreignId('draft_id')->nullable()->constrained('storefront_drafts')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('storefront_orders', 'draft_id')) {
            Schema::table('storefront_orders', function (Blueprint $table) {
                $table->dropConstrainedForeignId('draft_id');
            });
        }
        Schema::dropIfExists('storefront_drafts');
    }
};

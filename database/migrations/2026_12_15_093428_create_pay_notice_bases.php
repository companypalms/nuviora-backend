<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CLIENTE (revisión 2 de la S9 «El cliente sabe a quién pagar»): pay_notice_bases guarda, por pedido, los pagos por pago móvil
 * como los dejó la vendedora (o el Admin, el Gerente o el Master) la última vez que los guardó. El aviso «Antes de recibir» se
 * arma con eso: si la agencia (o el repartidor) cambia «Pago Móvil» por «Dólares» o baja el monto antes de «En ruta», el
 * cliente igual recibe la cuenta de la tienda con el monto de la vendedora (App\Services\Clients\PayNotices).
 *
 * Solo agrega una tabla: al volver atrás el código se queda sin molestar. Se revisa antes de crear, para poder correrla dos
 * veces. Sirve igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pay_notice_bases')) {
            return;
        }
        Schema::create('pay_notice_bases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->text('payments')->nullable();                   // [{amount, rate, binance_usd_rate}] de pago móvil; [] = no paga por pago móvil
            $table->unsignedBigInteger('saved_by')->nullable();     // quién los guardó (la vendedora, el Admin…)
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pay_notice_bases');
    }
};

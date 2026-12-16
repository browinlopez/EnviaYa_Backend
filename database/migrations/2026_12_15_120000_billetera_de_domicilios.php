<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LA BILLETERA DE DOMICILIOS GRATIS DEL COMPRADOR.
 *
 * Una fila por crédito. Un crédito está disponible si su `status` es 1, no lo
 * ha gastado ningún pedido (`used_sale_id` nulo) y no ha vencido. Lo usan el
 * bono de bienvenida (los otorga) y el armado del pedido (los consume para
 * dejar el domicilio en cero). No toca el reparto del domiciliario: el
 * domicilio gratis sale del subsidio de la plataforma, como el de un cupón.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_credits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->string('reason', 40)->default('bienvenida');
            $t->unsignedBigInteger('granted_sale_id')->nullable();
            $t->foreign('granted_sale_id')->references('id')->on('sales')->nullOnDelete();
            $t->unsignedBigInteger('used_sale_id')->nullable();
            $t->foreign('used_sale_id')->references('id')->on('sales')->nullOnDelete();
            $t->timestamp('used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->smallInteger('status')->default(1);
            $t->timestamps();

            $t->index(['user_id', 'status'], 'creditos_domicilio_usuario_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_credits');
    }
};

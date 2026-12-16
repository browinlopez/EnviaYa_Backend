<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EL PORCENTAJE DEL CONJUNTO, CONGELADO POR PEDIDO (P11).
 *
 * Dos columnas aditivas en el pedido: a qué conjunto pertenece la entrega y
 * cuánto le toca de comisión. El monto se calcula sobre la TARIFA BASE del
 * domicilio (sin importar descuento ni domicilio gratis) por el porcentaje
 * escalonado según el volumen del conjunto, y se congela al crear el pedido.
 * No entra en el total que paga el cliente: es un reparto interno, como el
 * reparto del domiciliario o la comisión de la plataforma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->unsignedBigInteger('complex_id')->nullable()->after('business_id');
            $t->foreign('complex_id')->references('id')->on('residential_complexes')->nullOnDelete();
            $t->decimal('complex_fee', 12, 2)->default(0)->after('platform_fee');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->dropForeign(['complex_id']);
            $t->dropColumn(['complex_id', 'complex_fee']);
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Decisión del dueño (2026-12-06): la promoción rebaja el mostrador y deja constancia.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas_mostrador', function (Blueprint $t) {
            $t->decimal('descuento', 10, 2)->default(0)->after('total');
        });

        Schema::create('ventas_mostrador_promociones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('venta_id')->constrained('ventas_mostrador', 'venta_id')->cascadeOnDelete();
            $t->unsignedBigInteger('promotion_id')->index();
            $t->decimal('ahorro', 10, 2);
            $t->tinyInteger('state')->default(1);
            $t->unique(['venta_id', 'promotion_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ventas_mostrador_promociones');
        Schema::table('ventas_mostrador', function (Blueprint $t) {
            $t->dropColumn('descuento');
        });
    }
};

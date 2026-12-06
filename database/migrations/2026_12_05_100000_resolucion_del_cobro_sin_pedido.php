<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Nulas: solo las llena el panel al resolver un cobro que Bold hizo sin pedido que lo esperara.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            $t->string('captura_resolucion', 20)->nullable();
            $t->string('captura_nota', 500)->nullable();
            $t->unsignedBigInteger('captura_resuelta_por')->nullable();
            $t->timestamp('captura_resuelta_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            $t->dropColumn(['captura_resolucion', 'captura_nota', 'captura_resuelta_por', 'captura_resuelta_at']);
        });
    }
};

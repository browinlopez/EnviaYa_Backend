<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// El corte del domiciliario cobra el cambio de su saldo de efectivo, no todo lo recaudado.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settlements', function (Blueprint $table) {
            // Null en los cortes viejos: así el corte siguiente sabe que no puede partir de ellos.
            $table->decimal('cash_balance', 12, 2)->nullable()->after('counter_qr');
            $table->decimal('cash_charged', 12, 2)->nullable()->after('cash_balance');
        });
    }

    public function down(): void
    {
        Schema::table('settlements', function (Blueprint $table) {
            $table->dropColumn(['cash_balance', 'cash_charged']);
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Quien ya vivía en el conjunto queda confirmado: hoy autoriza visitas y no debe dejar de hacerlo.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_address', function (Blueprint $t) {
            // pendiente | confirmada | rechazada; nula si la dirección no es de un conjunto.
            $t->string('residency_state', 12)->nullable()->after('apartment');
            $t->unsignedBigInteger('residency_reviewed_by')->nullable()->after('residency_state');
            $t->foreign('residency_reviewed_by')->references('user_id')->on('user')->nullOnDelete();
            $t->timestamp('residency_reviewed_at')->nullable()->after('residency_reviewed_by');
            $t->index(['complex_id', 'residency_state'], 'user_address_residencia_idx');
        });

        DB::table('user_address')
            ->whereNotNull('complex_id')
            ->update(['residency_state' => 'confirmada']);
    }

    public function down(): void
    {
        Schema::table('user_address', function (Blueprint $t) {
            $t->dropIndex('user_address_residencia_idx');
            $t->dropForeign(['residency_reviewed_by']);
            $t->dropColumn(['residency_state', 'residency_reviewed_by', 'residency_reviewed_at']);
        });
    }
};

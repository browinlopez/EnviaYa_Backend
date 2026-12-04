<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Nula en las afiliaciones de antes: se respetan aunque no se sepa desde qué dirección se hicieron.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_user_affiliations', function (Blueprint $t) {
            $t->unsignedBigInteger('address_id')->nullable()->after('busines_id');
            $t->foreign('address_id')->references('address_id')->on('user_address')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('business_user_affiliations', function (Blueprint $t) {
            $t->dropForeign(['address_id']);
            $t->dropColumn('address_id');
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «VECI INVITA VECI» (P14).
 *
 * Dos tablas. `referral_codes` guarda el código único de cada usuario, que se
 * crea la primera vez que lo pide. `referrals` ata a cada referido con quien lo
 * invitó: nace `status` 0 (pendiente) al registrarse con un código y pasa a 1
 * (calificado) cuando el referido completa su primera compra. El premio al que
 * invita —domicilios gratis por meta— sale de la billetera `delivery_credits`,
 * no de código nuevo de dinero. Un usuario sólo puede ser referido una vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_codes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->string('code', 16);
            $t->timestamp('created_at')->nullable();

            $t->unique('user_id', 'referral_codes_user_unq');
            $t->unique('code', 'referral_codes_code_unq');
        });

        Schema::create('referrals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('referrer_user_id');
            $t->foreign('referrer_user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->unsignedBigInteger('referred_user_id');
            $t->foreign('referred_user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->string('code', 16);
            $t->smallInteger('status')->default(0);
            $t->unsignedBigInteger('qualified_sale_id')->nullable();
            $t->foreign('qualified_sale_id')->references('id')->on('sales')->nullOnDelete();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('qualified_at')->nullable();

            $t->unique('referred_user_id', 'referrals_referido_unq');
            $t->index(['referrer_user_id', 'status'], 'referrals_referidor_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('referral_codes');
    }
};

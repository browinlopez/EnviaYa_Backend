<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Impulsadores (fuerza comercial) y las descargas que atribuye su código.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promoters', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('name');
            $t->string('phone', 30)->nullable();
            $t->string('email')->nullable();
            $t->string('code', 20)->unique();
            $t->smallInteger('status')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('promoter_downloads', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('promoter_id');
            $t->foreign('promoter_id')->references('id')->on('promoters')->cascadeOnDelete();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $t->integer('amount')->default(0);
            $t->timestamps();
            $t->index('promoter_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promoter_downloads');
        Schema::dropIfExists('promoters');
    }
};

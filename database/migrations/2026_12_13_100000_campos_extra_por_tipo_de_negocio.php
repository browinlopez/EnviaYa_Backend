<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// La definición vive en el tipo para que sus tiendas compartan campos; el valor, en cada negocio.
return new class extends Migration
{
    public function up(): void
    {
        // Definición de un campo para un tipo de negocio.
        Schema::create('business_category_fields', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('business_category_id');
            $t->string('name');
            // text | number | boolean | select
            $t->string('data_type', 16);
            // Opciones del desplegable cuando data_type = 'select'.
            $t->jsonb('options')->nullable();
            $t->boolean('required')->default(false);
            $t->integer('position')->default(0);
            $t->timestamps();

            $t->foreign('business_category_id')
                ->references('id')->on('business_categories')
                ->cascadeOnDelete();
            $t->index('business_category_id');
        });

        // Texto porque el tipo varía por campo; quien lo lee lo interpreta según data_type.
        Schema::create('business_field_values', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('field_id');
            $t->text('value')->nullable();
            $t->timestamps();

            $t->foreign('business_id')
                ->references('id')->on('businesses')
                ->cascadeOnDelete();
            $t->foreign('field_id')
                ->references('id')->on('business_category_fields')
                ->cascadeOnDelete();
            $t->unique(['business_id', 'field_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_field_values');
        Schema::dropIfExists('business_category_fields');
    }
};

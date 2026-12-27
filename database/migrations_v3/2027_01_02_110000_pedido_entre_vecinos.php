<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Marca el pedido cobrado con la tarifa del mismo conjunto: el valor solo no dice el porqué.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.sales ADD COLUMN IF NOT EXISTS same_complex_delivery boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.sales DROP COLUMN IF EXISTS same_complex_delivery');
    }
};

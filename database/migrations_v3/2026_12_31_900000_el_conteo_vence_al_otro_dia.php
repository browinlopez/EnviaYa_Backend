<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El conteo es de un solo día: el borrador de ayer se anula y queda marcado que venció.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(
            'ALTER TABLE app.inventory_counts ADD COLUMN IF NOT EXISTS expired_at timestamptz;'
        );
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(
            'ALTER TABLE app.inventory_counts DROP COLUMN IF EXISTS expired_at;'
        );
    }
};

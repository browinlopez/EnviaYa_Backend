<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Eliminar un área la marca y no la borra: sus permisos y su rastro en Auditoría se conservan.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(
            'ALTER TABLE app.areas ADD COLUMN IF NOT EXISTS deleted_at timestamptz;'
        );
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(
            'ALTER TABLE app.areas DROP COLUMN IF EXISTS deleted_at;'
        );
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Dónde vive la persona: una sola dirección. Las demás son lugares a donde pide.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.user_addresses ADD COLUMN IF NOT EXISTS is_primary boolean NOT NULL DEFAULT false;
            CREATE UNIQUE INDEX IF NOT EXISTS ux_user_addresses_primary
                ON app.user_addresses (user_id) WHERE is_primary AND status = 1;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.ux_user_addresses_primary;
            ALTER TABLE app.user_addresses DROP COLUMN IF EXISTS is_primary;
            SQL);
    }
};

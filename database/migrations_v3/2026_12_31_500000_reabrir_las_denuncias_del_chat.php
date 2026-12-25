<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Una denuncia revisada se puede reabrir: queda quién la reabrió y cuándo, sin perder la revisión.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.chat_reports ADD COLUMN IF NOT EXISTS reopened_by bigint
                REFERENCES app.users (id) ON DELETE SET NULL;
            ALTER TABLE app.chat_reports ADD COLUMN IF NOT EXISTS reopened_at timestamptz;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.chat_reports DROP COLUMN IF EXISTS reopened_at;
            ALTER TABLE app.chat_reports DROP COLUMN IF EXISTS reopened_by;
            SQL);
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El panel revisa las denuncias del chat: queda qué se concluyó, además de quién y cuándo.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.chat_reports ADD COLUMN IF NOT EXISTS review_note text;
            CREATE INDEX IF NOT EXISTS ix_chat_reports_status ON app.chat_reports (status, id DESC);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.ix_chat_reports_status;
            ALTER TABLE app.chat_reports DROP COLUMN IF EXISTS review_note;
            SQL);
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El cambio de torres que pide un conjunto se aplica desde el panel: queda quién y cuándo.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.complex_change_requests ADD COLUMN IF NOT EXISTS applied_at timestamptz;
            ALTER TABLE app.complex_change_requests ADD COLUMN IF NOT EXISTS applied_by bigint;
            ALTER TABLE app.complex_change_requests DROP CONSTRAINT IF EXISTS fk_complex_change_requests_applied_by;
            ALTER TABLE app.complex_change_requests ADD CONSTRAINT fk_complex_change_requests_applied_by
                FOREIGN KEY (applied_by) REFERENCES app.users(id) ON DELETE SET NULL;
            CREATE INDEX IF NOT EXISTS idx_complex_change_requests_applied_by
                ON app.complex_change_requests (applied_by);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.idx_complex_change_requests_applied_by;
            ALTER TABLE app.complex_change_requests DROP CONSTRAINT IF EXISTS fk_complex_change_requests_applied_by;
            ALTER TABLE app.complex_change_requests DROP COLUMN IF EXISTS applied_by;
            ALTER TABLE app.complex_change_requests DROP COLUMN IF EXISTS applied_at;
            SQL);
    }
};

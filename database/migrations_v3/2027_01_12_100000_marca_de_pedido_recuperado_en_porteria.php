<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// La marca separa lo que anotó la portería de lo que se unió después: así se puede deshacer.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(
            'ALTER TABLE app.complex_entry_sales ADD COLUMN IF NOT EXISTS recovered_at timestamptz;'
        );
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DELETE FROM app.complex_entry_sales WHERE recovered_at IS NOT NULL;
            ALTER TABLE app.complex_entry_sales DROP COLUMN IF EXISTS recovered_at;
            SQL);
    }
};

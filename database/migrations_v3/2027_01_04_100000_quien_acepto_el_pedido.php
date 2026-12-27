<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// La hora de aceptado ya estaba; faltaba quién: la tienda, su administrador o la central.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.sales ADD COLUMN IF NOT EXISTS accepted_by bigint;
            ALTER TABLE app.sales DROP CONSTRAINT IF EXISTS fk_sales_accepted_by;
            ALTER TABLE app.sales ADD CONSTRAINT fk_sales_accepted_by
                FOREIGN KEY (accepted_by) REFERENCES app.users(id) ON DELETE SET NULL;
            CREATE INDEX IF NOT EXISTS idx_sales_accepted_by ON app.sales (accepted_by);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.idx_sales_accepted_by;
            ALTER TABLE app.sales DROP CONSTRAINT IF EXISTS fk_sales_accepted_by;
            ALTER TABLE app.sales DROP COLUMN IF EXISTS accepted_by;
            SQL);
    }
};

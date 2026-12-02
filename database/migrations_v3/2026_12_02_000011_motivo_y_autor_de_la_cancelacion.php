<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // El historial lo escribe el trigger sin motivo ni autor: la venta cancelada los guarda ella misma.
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.sales ADD COLUMN cancellation_reason text;
            ALTER TABLE app.sales ADD COLUMN cancelled_by bigint;
            ALTER TABLE app.sales ADD CONSTRAINT fk_sales_cancelled_by
                FOREIGN KEY (cancelled_by) REFERENCES app.users(id) ON DELETE RESTRICT;
            ALTER TABLE app.sales ADD CONSTRAINT ck_sales_cancellation
                CHECK ((cancellation_reason IS NULL AND cancelled_by IS NULL) OR cancelled_at IS NOT NULL);
            ALTER TABLE app.sales ADD CONSTRAINT ck_sales_cancellation_reason_length
                CHECK (cancellation_reason IS NULL OR length(cancellation_reason) BETWEEN 1 AND 500);
            CREATE INDEX idx_sales_cancelled_by ON app.sales (cancelled_by);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.idx_sales_cancelled_by;
            ALTER TABLE app.sales DROP CONSTRAINT IF EXISTS ck_sales_cancellation_reason_length;
            ALTER TABLE app.sales DROP CONSTRAINT IF EXISTS ck_sales_cancellation;
            ALTER TABLE app.sales DROP CONSTRAINT IF EXISTS fk_sales_cancelled_by;
            ALTER TABLE app.sales DROP COLUMN IF EXISTS cancelled_by;
            ALTER TABLE app.sales DROP COLUMN IF EXISTS cancellation_reason;
            SQL);
    }
};

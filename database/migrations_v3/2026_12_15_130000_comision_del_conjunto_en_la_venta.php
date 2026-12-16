<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // La venta recuerda su conjunto y la comisión que le toca, congelada al crear el pedido. Mismo nombre que tuvo en database/migrations: producción ya la registró y no la repite.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.sales ADD COLUMN IF NOT EXISTS complex_id bigint;
            ALTER TABLE app.sales ADD COLUMN IF NOT EXISTS complex_fee numeric(12,2) NOT NULL DEFAULT 0;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'sales_complex_id_foreign') THEN
                ALTER TABLE app.sales ADD CONSTRAINT sales_complex_id_foreign
                  FOREIGN KEY (complex_id) REFERENCES app.residential_complexes(id) ON DELETE SET NULL;
              END IF;
            END $$;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.sales DROP CONSTRAINT IF EXISTS sales_complex_id_foreign;
            ALTER TABLE app.sales DROP COLUMN IF EXISTS complex_fee;
            ALTER TABLE app.sales DROP COLUMN IF EXISTS complex_id;
            SQL);
    }
};

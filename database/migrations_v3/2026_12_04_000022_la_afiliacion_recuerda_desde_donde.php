<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Regla del dueño (2026-12-04): la afiliación se hace desde una dirección; nula en las de antes.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.business_customers
                ADD COLUMN address_id bigint,
                ADD CONSTRAINT fk_business_customers_address_id FOREIGN KEY (address_id)
                    REFERENCES app.user_addresses (id) ON DELETE SET NULL;
            CREATE INDEX idx_business_customers_address_id ON app.business_customers (address_id);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.idx_business_customers_address_id;
            ALTER TABLE app.business_customers
                DROP CONSTRAINT IF EXISTS fk_business_customers_address_id,
                DROP COLUMN IF EXISTS address_id;
            SQL);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Lo aceptado por pesar sigue `pending` (sus líneas cambian) y la app lo ve en preparación.
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.sales ADD COLUMN accepted_at timestamptz;
            ALTER TABLE app.sales ADD CONSTRAINT ck_sales_accepted_at
                CHECK (accepted_at IS NULL OR accepted_at >= created_at);
            ALTER TABLE app.sale_addresses ADD COLUMN user_address_id bigint;
            ALTER TABLE app.sale_addresses ADD CONSTRAINT fk_sale_addresses_user_address_id
                FOREIGN KEY (user_address_id) REFERENCES app.user_addresses(id) ON DELETE RESTRICT;
            CREATE INDEX idx_sale_addresses_user_address_id ON app.sale_addresses (user_address_id);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.idx_sale_addresses_user_address_id;
            ALTER TABLE app.sale_addresses DROP CONSTRAINT IF EXISTS fk_sale_addresses_user_address_id;
            ALTER TABLE app.sale_addresses DROP COLUMN IF EXISTS user_address_id;
            ALTER TABLE app.sales DROP CONSTRAINT IF EXISTS ck_sales_accepted_at;
            ALTER TABLE app.sales DROP COLUMN IF EXISTS accepted_at;
            SQL);
    }
};

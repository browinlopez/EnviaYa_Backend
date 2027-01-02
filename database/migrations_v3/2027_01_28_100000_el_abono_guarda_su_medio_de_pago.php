<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El abono dice con qué medio de la tienda se pagó: en efectivo suma a la caja del día.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.store_credit_movements ADD COLUMN IF NOT EXISTS payment_method_id bigint;
            ALTER TABLE app.store_credit_movements DROP CONSTRAINT IF EXISTS fk_store_credit_movements_payment_method_id;
            ALTER TABLE app.store_credit_movements ADD CONSTRAINT fk_store_credit_movements_payment_method_id
                FOREIGN KEY (payment_method_id) REFERENCES app.payment_methods(id) ON DELETE RESTRICT;
            ALTER TABLE app.store_credit_movements DROP CONSTRAINT IF EXISTS ck_store_credit_movements_payment_method_abono;
            ALTER TABLE app.store_credit_movements ADD CONSTRAINT ck_store_credit_movements_payment_method_abono
                CHECK (payment_method_id IS NULL OR type = 'repayment');
            CREATE INDEX IF NOT EXISTS idx_store_credit_movements_payment_method_id
                ON app.store_credit_movements (payment_method_id);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.idx_store_credit_movements_payment_method_id;
            ALTER TABLE app.store_credit_movements DROP CONSTRAINT IF EXISTS ck_store_credit_movements_payment_method_abono;
            ALTER TABLE app.store_credit_movements DROP CONSTRAINT IF EXISTS fk_store_credit_movements_payment_method_id;
            ALTER TABLE app.store_credit_movements DROP COLUMN IF EXISTS payment_method_id;
            SQL);
    }
};

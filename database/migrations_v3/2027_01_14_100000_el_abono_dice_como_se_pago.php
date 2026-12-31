<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El abono en efectivo entra a la caja del día: sin esto, al contarla «sobraba» plata.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.store_credit_movements ADD COLUMN IF NOT EXISTS paid_with varchar(20);
            ALTER TABLE app.store_credit_movements DROP CONSTRAINT IF EXISTS ck_store_credit_movements_paid_with;
            ALTER TABLE app.store_credit_movements ADD CONSTRAINT ck_store_credit_movements_paid_with
                CHECK (paid_with IS NULL OR paid_with IN ('efectivo', 'transferencia'));
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.store_credit_movements DROP CONSTRAINT IF EXISTS ck_store_credit_movements_paid_with;
            ALTER TABLE app.store_credit_movements DROP COLUMN IF EXISTS paid_with;
            SQL);
    }
};

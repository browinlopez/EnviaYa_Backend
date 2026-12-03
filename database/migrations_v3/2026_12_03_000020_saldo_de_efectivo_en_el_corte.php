<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // El corte del domiciliario cobra el cambio de su saldo de efectivo: necesita saber desde dónde.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.settlements
                ADD COLUMN cash_balance numeric(16,2),
                ADD COLUMN cash_charged numeric(16,2);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.settlements DROP COLUMN IF EXISTS cash_balance, DROP COLUMN IF EXISTS cash_charged;
            SQL);
    }
};

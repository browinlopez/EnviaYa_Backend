<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Para pagarle y hacerle la cuenta de cobro, y la constancia de su autorización (Ley 1581).
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.promoters
                ADD COLUMN IF NOT EXISTS document_type       varchar(5),
                ADD COLUMN IF NOT EXISTS document_number     varchar(20),
                ADD COLUMN IF NOT EXISTS payout_method       varchar(15),
                ADD COLUMN IF NOT EXISTS payout_bank         varchar(60),
                ADD COLUMN IF NOT EXISTS payout_account_type varchar(10),
                ADD COLUMN IF NOT EXISTS payout_account      varchar(30),
                ADD COLUMN IF NOT EXISTS data_consent_at     timestamptz;
            ALTER TABLE app.promoters DROP CONSTRAINT IF EXISTS promoters_document_type_check;
            ALTER TABLE app.promoters ADD CONSTRAINT promoters_document_type_check
                CHECK (document_type IS NULL OR document_type IN ('CC', 'CE', 'PPT', 'PAS'));
            ALTER TABLE app.promoters DROP CONSTRAINT IF EXISTS promoters_payout_method_check;
            ALTER TABLE app.promoters ADD CONSTRAINT promoters_payout_method_check
                CHECK (payout_method IS NULL OR payout_method IN ('nequi', 'daviplata', 'banco'));
            ALTER TABLE app.promoters DROP CONSTRAINT IF EXISTS promoters_payout_account_type_check;
            ALTER TABLE app.promoters ADD CONSTRAINT promoters_payout_account_type_check
                CHECK (payout_account_type IS NULL OR payout_account_type IN ('ahorros', 'corriente'));
            CREATE UNIQUE INDEX IF NOT EXISTS promoters_document_unique
                ON app.promoters (document_type, document_number) WHERE document_number IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.promoters_document_unique;
            ALTER TABLE app.promoters
                DROP COLUMN IF EXISTS document_type,
                DROP COLUMN IF EXISTS document_number,
                DROP COLUMN IF EXISTS payout_method,
                DROP COLUMN IF EXISTS payout_bank,
                DROP COLUMN IF EXISTS payout_account_type,
                DROP COLUMN IF EXISTS payout_account,
                DROP COLUMN IF EXISTS data_consent_at;
            SQL);
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El datáfono que se queda en el Mostrador: el Mostrador cobra con él sin preguntar cuál.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.bold_terminals ADD COLUMN IF NOT EXISTS en_mostrador boolean NOT NULL DEFAULT false;
            -- Uno por tienda: el índice frena a dos personas que marcan otro en el mismo instante.
            CREATE UNIQUE INDEX IF NOT EXISTS uq_bold_terminals_mostrador
                ON app.bold_terminals (business_id) WHERE en_mostrador AND deleted_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.uq_bold_terminals_mostrador;
            ALTER TABLE app.bold_terminals DROP COLUMN IF EXISTS en_mostrador;
            SQL);
    }
};

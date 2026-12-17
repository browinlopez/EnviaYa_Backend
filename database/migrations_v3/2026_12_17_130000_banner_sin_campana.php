<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Sin pauta vendida no hay campaña, y la central también publica avisos propios en la app.
    public function up(): void
    {
        DB::connection($this->getConnection())
            ->statement('ALTER TABLE app.banners ALTER COLUMN campaign_id DROP NOT NULL');
    }

    // Volver a exigirla solo si ningún banner quedó sin campaña: si no, el rollback fallaría a medias.
    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM app.banners WHERE campaign_id IS NULL) THEN
                    ALTER TABLE app.banners ALTER COLUMN campaign_id SET NOT NULL;
                END IF;
            END
            $$;
            SQL);
    }
};

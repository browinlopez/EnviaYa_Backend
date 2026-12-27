<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// La tienda que está dentro de un conjunto: sus vecinos pagan el domicilio del mismo conjunto.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.businesses ADD COLUMN IF NOT EXISTS complex_id bigint NULL;
            DO $$ BEGIN
                ALTER TABLE app.businesses ADD CONSTRAINT fk_businesses_complex_id
                    FOREIGN KEY (complex_id) REFERENCES app.residential_complexes (id) ON DELETE SET NULL;
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_businesses_complex_id ON app.businesses (complex_id);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.ix_businesses_complex_id;
            ALTER TABLE app.businesses DROP CONSTRAINT IF EXISTS fk_businesses_complex_id;
            ALTER TABLE app.businesses DROP COLUMN IF EXISTS complex_id;
            SQL);
    }
};

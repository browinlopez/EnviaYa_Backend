<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Torres y apartamentos declarados: las filas de complex_towers/units solo nacen con residentes.
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.residential_complexes
                ADD COLUMN towers_count smallint,
                ADD COLUMN apartments_per_tower smallint,
                ADD COLUMN people_count integer NOT NULL DEFAULT 0;
            ALTER TABLE app.residential_complexes
                ADD CONSTRAINT ck_residential_complexes_towers_count_positive
                    CHECK (towers_count IS NULL OR towers_count > 0),
                ADD CONSTRAINT ck_residential_complexes_apartments_per_tower_positive
                    CHECK (apartments_per_tower IS NULL OR apartments_per_tower > 0),
                ADD CONSTRAINT ck_residential_complexes_people_count_nonnegative
                    CHECK (people_count >= 0);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.residential_complexes
                DROP CONSTRAINT IF EXISTS ck_residential_complexes_people_count_nonnegative,
                DROP CONSTRAINT IF EXISTS ck_residential_complexes_apartments_per_tower_positive,
                DROP CONSTRAINT IF EXISTS ck_residential_complexes_towers_count_positive,
                DROP COLUMN IF EXISTS people_count,
                DROP COLUMN IF EXISTS apartments_per_tower,
                DROP COLUMN IF EXISTS towers_count;
            SQL);
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// La tienda limita una promoción a una categoría de su surtido, sin escoger producto por producto.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.promotions ADD COLUMN IF NOT EXISTS category_id bigint NULL;
            DO $$ BEGIN
                ALTER TABLE app.promotions ADD CONSTRAINT fk_promotions_category_id
                    FOREIGN KEY (category_id) REFERENCES app.categories (id) ON DELETE SET NULL;
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_promotions_category_id ON app.promotions (category_id);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.ix_promotions_category_id;
            ALTER TABLE app.promotions DROP CONSTRAINT IF EXISTS fk_promotions_category_id;
            ALTER TABLE app.promotions DROP COLUMN IF EXISTS category_id;
            SQL);
    }
};

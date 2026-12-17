<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLAS = ['business_reviews', 'courier_reviews'];

    // Ocultar se deshace y deja rastro; borrar no. Nula = visible: ninguna reseña de hoy se esconde.
    public function up(): void
    {
        $c = DB::connection($this->getConnection());

        foreach (self::TABLAS as $t) {
            $c->unprepared(<<<SQL
                ALTER TABLE app.{$t}
                    ADD COLUMN IF NOT EXISTS hidden_at timestamptz,
                    ADD COLUMN IF NOT EXISTS hidden_by bigint,
                    ADD COLUMN IF NOT EXISTS hidden_reason text;

                DO \$\$
                BEGIN
                    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_{$t}_hidden_by') THEN
                        ALTER TABLE app.{$t} ADD CONSTRAINT fk_{$t}_hidden_by
                            FOREIGN KEY (hidden_by) REFERENCES app.users (id) ON DELETE SET NULL;
                    END IF;
                    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_{$t}_hidden_with_reason') THEN
                        ALTER TABLE app.{$t} ADD CONSTRAINT ck_{$t}_hidden_with_reason
                            CHECK (hidden_at IS NULL OR hidden_reason IS NOT NULL);
                    END IF;
                END
                \$\$;

                CREATE INDEX IF NOT EXISTS {$t}_hidden_by_idx ON app.{$t} (hidden_by);
                SQL);
        }
    }

    public function down(): void
    {
        $c = DB::connection($this->getConnection());

        foreach (self::TABLAS as $t) {
            $c->unprepared(<<<SQL
                DROP INDEX IF EXISTS app.{$t}_hidden_by_idx;
                ALTER TABLE app.{$t}
                    DROP CONSTRAINT IF EXISTS ck_{$t}_hidden_with_reason,
                    DROP CONSTRAINT IF EXISTS fk_{$t}_hidden_by,
                    DROP COLUMN IF EXISTS hidden_reason,
                    DROP COLUMN IF EXISTS hidden_by,
                    DROP COLUMN IF EXISTS hidden_at;
                SQL);
        }
    }
};

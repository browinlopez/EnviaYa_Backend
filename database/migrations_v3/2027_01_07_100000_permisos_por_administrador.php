<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El dueño elige qué partes de la tienda ve cada administrador; NULL es todo, como hasta hoy.
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared(<<<'SQL'
            ALTER TABLE app.business_memberships ADD COLUMN IF NOT EXISTS permissions jsonb;
            ALTER TABLE app.business_memberships ADD COLUMN IF NOT EXISTS last_seen_at timestamptz;
            ALTER TABLE app.business_memberships DROP CONSTRAINT IF EXISTS ck_business_memberships_permissions;
            ALTER TABLE app.business_memberships ADD CONSTRAINT ck_business_memberships_permissions
                CHECK (permissions IS NULL OR jsonb_typeof(permissions) = 'array');
            SQL);
        // Al administrador se le quita la tienda con is_active: la membresía no se borra.
        $db->unprepared('REVOKE DELETE ON app.business_memberships FROM '.$this->rol().';');
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');

        return '"'.str_replace('"', '""', $nombre).'"';
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.business_memberships DROP CONSTRAINT IF EXISTS ck_business_memberships_permissions;
            ALTER TABLE app.business_memberships DROP COLUMN IF EXISTS last_seen_at;
            ALTER TABLE app.business_memberships DROP COLUMN IF EXISTS permissions;
            SQL);
    }
};

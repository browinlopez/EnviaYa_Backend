<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rol = $this->rol();

        DB::connection($this->getConnection())->unprepared(<<<SQL
            GRANT USAGE ON SCHEMA app, audit TO {$rol};
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA app TO {$rol};
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA app, audit TO {$rol};
            REVOKE UPDATE, DELETE ON app.inventory_stocks FROM {$rol};
            REVOKE INSERT, UPDATE, DELETE ON app.sale_status_history, app.product_price_history FROM {$rol};
            REVOKE INSERT, UPDATE, DELETE ON app.roles, app.permissions, app.role_permissions FROM {$rol};
            REVOKE INSERT, UPDATE, DELETE ON app.migrations FROM {$rol};
            GRANT INSERT ON audit.audits TO {$rol};
            GRANT SELECT (id) ON audit.audits TO {$rol};
            ALTER DEFAULT PRIVILEGES IN SCHEMA app GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$rol};
            ALTER DEFAULT PRIVILEGES IN SCHEMA app GRANT USAGE, SELECT ON SEQUENCES TO {$rol};
            SQL);
    }

    public function down(): void
    {
        $rol = $this->rol();

        DB::connection($this->getConnection())->unprepared(<<<SQL
            ALTER DEFAULT PRIVILEGES IN SCHEMA app REVOKE ALL ON SEQUENCES FROM {$rol};
            ALTER DEFAULT PRIVILEGES IN SCHEMA app REVOKE ALL ON TABLES FROM {$rol};
            REVOKE ALL ON ALL TABLES IN SCHEMA app, audit FROM {$rol};
            REVOKE ALL ON ALL SEQUENCES IN SCHEMA app, audit FROM {$rol};
            REVOKE USAGE ON SCHEMA app, audit FROM {$rol};
            SQL);
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');
        $existe = DB::connection($this->getConnection())
            ->selectOne('SELECT 1 AS si FROM pg_roles WHERE rolname = ?', [$nombre]);

        // Sin el rol no hay a quién conceder: lo crea database/v3/aprovisionar.sql.
        if ($existe === null) {
            throw new RuntimeException("Falta el rol de runtime {$nombre}; corre el aprovisionamiento.");
        }

        return '"'.str_replace('"', '""', $nombre).'"';
    }
};

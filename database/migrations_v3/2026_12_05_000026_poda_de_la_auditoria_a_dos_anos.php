<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// ADR-009 hecho 12 (decisión del dueño del 2026-12-05): la auditoría se conserva dos años.
return new class extends Migration
{
    public function up(): void
    {
        $rol = $this->rol();

        DB::connection($this->getConnection())->unprepared(<<<SQL
            CREATE FUNCTION audit.guard_audits() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, audit AS \$\$
            BEGIN
             IF TG_OP = 'DELETE' AND current_setting('vecipaya.poda_auditoria', true) = 'on'
                AND OLD.created_at < now() - interval '2 years' THEN
              RETURN OLD;
             END IF;
             RAISE EXCEPTION 'Historical row is immutable: %', TG_TABLE_NAME USING ERRCODE = '23514';
            END;
            \$\$;
            DROP TRIGGER trg_audits_immutable ON audit.audits;
            CREATE TRIGGER trg_audits_immutable BEFORE UPDATE OR DELETE ON audit.audits
                FOR EACH ROW EXECUTE FUNCTION audit.guard_audits();

            CREATE FUNCTION audit.prune_audits(batch_size integer DEFAULT 1000) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, audit AS \$\$
            DECLARE removed integer;
            BEGIN
             IF batch_size IS NULL OR batch_size < 1 OR batch_size > 10000 THEN
              RAISE EXCEPTION 'batch_size must be between 1 and 10000' USING ERRCODE = '22023';
             END IF;
             PERFORM set_config('vecipaya.poda_auditoria', 'on', true);
             DELETE FROM audit.audits WHERE id IN (
              SELECT id FROM audit.audits WHERE created_at < now() - interval '2 years'
              ORDER BY created_at LIMIT batch_size);
             GET DIAGNOSTICS removed = ROW_COUNT;
             PERFORM set_config('vecipaya.poda_auditoria', 'off', true);
             RETURN removed;
            END;
            \$\$;
            COMMENT ON FUNCTION audit.prune_audits(integer) IS 'Borra auditoría de más de dos años (ADR-009 hecho 12).';
            REVOKE ALL ON FUNCTION audit.guard_audits() FROM PUBLIC;
            REVOKE ALL ON FUNCTION audit.prune_audits(integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.prune_audits(integer) TO {$rol};
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS audit.prune_audits(integer);
            DROP TRIGGER trg_audits_immutable ON audit.audits;
            CREATE TRIGGER trg_audits_immutable BEFORE UPDATE OR DELETE ON audit.audits
                FOR EACH ROW EXECUTE FUNCTION app.prevent_mutation();
            DROP FUNCTION IF EXISTS audit.guard_audits();
            SQL);
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');
        $existe = DB::connection($this->getConnection())
            ->selectOne('SELECT 1 AS si FROM pg_roles WHERE rolname = ?', [$nombre]);

        // Sin el rol no hay a quién conceder la poda: lo crea database/v3/aprovisionar.sql.
        if ($existe === null) {
            throw new RuntimeException("Falta el rol de runtime {$nombre}; corre el aprovisionamiento.");
        }

        return '"'.str_replace('"', '""', $nombre).'"';
    }
};

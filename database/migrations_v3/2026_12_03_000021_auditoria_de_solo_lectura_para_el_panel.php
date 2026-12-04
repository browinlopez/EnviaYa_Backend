<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LECTOR = 'vecipaya_lector_auditoria';

    public function up(): void
    {
        $this->exigirElLector();

        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE FUNCTION audit.redact_for_panel(value jsonb) RETURNS jsonb
            LANGUAGE plpgsql IMMUTABLE SET search_path = pg_catalog, audit AS $$
            DECLARE result jsonb;
            BEGIN
             IF value IS NULL THEN RETURN NULL; END IF;
             IF jsonb_typeof(value) = 'object' THEN
              SELECT coalesce(jsonb_object_agg(k, audit.redact_for_panel(v)), '{}'::jsonb) INTO result
              FROM jsonb_each(value) e(k, v) WHERE lower(k) !~ '(^|_)(pin|otp|totp|hash|two_factor)(_|$)';
              RETURN result;
             ELSIF jsonb_typeof(value) = 'array' THEN
              SELECT coalesce(jsonb_agg(audit.redact_for_panel(v) ORDER BY ord), '[]'::jsonb) INTO result
              FROM jsonb_array_elements(value) WITH ORDINALITY a(v, ord);
              RETURN result;
             END IF;
             RETURN value;
            END;
            $$;
            CREATE VIEW audit.audits_panel WITH (security_barrier = true) AS
            SELECT a.id, a.user_id, a.event, a.auditable_type, a.auditable_id,
                audit.redact_for_panel(audit.sanitize_payload(a.old_values)) AS old_values,
                audit.redact_for_panel(audit.sanitize_payload(a.new_values)) AS new_values,
                a.url, a.ip_address, a.created_at
            FROM audit.audits a;
            COMMENT ON VIEW audit.audits_panel IS 'Auditoría para el panel: solo lectura y sin valores sensibles.';
            REVOKE ALL ON audit.audits_panel FROM PUBLIC;
            REVOKE EXECUTE ON FUNCTION audit.redact_for_panel(jsonb) FROM PUBLIC;
            GRANT SELECT ON audit.audits_panel TO vecipaya_lector_auditoria;
            GRANT EXECUTE ON FUNCTION audit.sanitize_payload(jsonb), audit.redact_for_panel(jsonb)
                TO vecipaya_lector_auditoria;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP VIEW IF EXISTS audit.audits_panel;
            REVOKE EXECUTE ON FUNCTION audit.sanitize_payload(jsonb) FROM vecipaya_lector_auditoria;
            DROP FUNCTION IF EXISTS audit.redact_for_panel(jsonb);
            SQL);
    }

    private function exigirElLector(): void
    {
        $existe = DB::connection($this->getConnection())
            ->selectOne('SELECT 1 AS si FROM pg_roles WHERE rolname = ?', [self::LECTOR]);

        // El migrador no crea roles (NOCREATEROLE): lo crea y se lo da al runtime aprovisionar.sql.
        if ($existe === null) {
            throw new RuntimeException('Falta el rol '.self::LECTOR.'; corre el aprovisionamiento.');
        }
    }
};

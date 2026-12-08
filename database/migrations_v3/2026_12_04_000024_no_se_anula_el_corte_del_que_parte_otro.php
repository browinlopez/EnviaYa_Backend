<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Anular el corte del que partió otro vivo cobraba la deuda dos veces o perdía el efectivo.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(self::guarda(<<<'SQL'
             IF NEW.status='cancelled' AND EXISTS(SELECT 1 FROM app.settlements s WHERE s.status<>'cancelled' AND s.id<>NEW.id AND (s.carried_from_id=NEW.id OR (NEW.type='courier' AND NEW.cash_balance IS NOT NULL AND s.type='courier' AND s.courier_id=NEW.courier_id AND s.id>NEW.id AND s.cash_balance IS NOT NULL))) THEN RAISE EXCEPTION 'Cancel the later live settlement that starts from this one first' USING ERRCODE='23514'; END IF;
            SQL));
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(self::guarda(''));
    }

    private static function guarda(string $dependiente): string
    {
        return str_replace('__DEPENDIENTE__', $dependiente, <<<'SQL'
            CREATE OR REPLACE FUNCTION app.guard_settlement() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE line_net numeric; n bigint;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Settlement history cannot be deleted' USING ERRCODE='23514'; END IF;
             IF TG_OP='INSERT' THEN IF NEW.status<>'draft' THEN RAISE EXCEPTION 'Start draft settlement' USING ERRCODE='23514'; END IF; RETURN NEW; END IF;
             IF OLD.status<>'draft' THEN RAISE EXCEPTION 'Terminal settlement immutable' USING ERRCODE='23514'; END IF;
             IF NEW.type<>OLD.type OR NEW.business_id IS DISTINCT FROM OLD.business_id OR NEW.courier_id IS DISTINCT FROM OLD.courier_id OR NEW.currency<>OLD.currency THEN RAISE EXCEPTION 'Settlement recipient cannot change' USING ERRCODE='23514'; END IF;
             IF NEW.status='cancelled' AND EXISTS(SELECT 1 FROM app.settlement_items WHERE settlement_id=NEW.id) THEN RAISE EXCEPTION 'Remove draft settlement items before cancellation' USING ERRCODE='23514'; END IF;
            __DEPENDIENTE__
             IF NEW.status='approved' THEN SELECT count(*),coalesce(sum(net),0) INTO n,line_net FROM app.settlement_items WHERE settlement_id=NEW.id; IF n=0 OR NEW.net_payable<>line_net+NEW.carried_in THEN RAISE EXCEPTION 'Settlement total mismatch' USING ERRCODE='23514'; END IF; END IF;
             RETURN NEW;
            END;
            $$;
            SQL);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Regla del dueño (2026-12-04): el borrador con el cobro en línea fallido no gasta usos.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(self::guarda(
            "(s.status IN ('pending','confirmed','completed') OR (s.status='draft' AND EXISTS(SELECT 1 FROM app.payments p WHERE p.sale_id=s.id AND (p.status='succeeded' OR (p.status='pending' AND p.created_at>now()-interval '60 minutes')))))"
        ));
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(self::guarda("s.status<>'cancelled'"));
    }

    private static function guarda(string $cuenta): string
    {
        return str_replace('__CUENTA__', $cuenta, <<<'SQL'
            CREATE OR REPLACE FUNCTION app.guard_sale_discount() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE buyer_user bigint; sale_business bigint; max_total bigint; max_user bigint; actual_total bigint; actual_user bigint; active_status smallint; start_day date; end_day date; campaign_business bigint; old_id bigint;
            BEGIN
             IF TG_OP='UPDATE' THEN RAISE EXCEPTION 'Replace draft discount rather than edit' USING ERRCODE='23514'; END IF;
             IF TG_OP='DELETE' THEN RETURN OLD; END IF;
             SELECT s.business_id,b.user_id INTO sale_business,buyer_user FROM app.sales s LEFT JOIN app.buyers b ON b.id=s.buyer_id WHERE s.id=NEW.sale_id FOR UPDATE OF s;
             IF NEW.coupon_id IS NOT NULL THEN
              SELECT business_id,max_uses,max_uses_per_user,status,starts_at,ends_at INTO campaign_business,max_total,max_user,active_status,start_day,end_day FROM app.coupons WHERE id=NEW.coupon_id FOR UPDATE;
              IF NOT FOUND OR active_status<>1 OR CURRENT_DATE NOT BETWEEN start_day AND end_day OR (campaign_business IS NOT NULL AND campaign_business<>sale_business) OR buyer_user IS NULL THEN RAISE EXCEPTION 'Coupon is not applicable' USING ERRCODE='23514'; END IF;
              SELECT count(*),count(*) FILTER(WHERE b.user_id=buyer_user) INTO actual_total,actual_user FROM app.sale_discounts d JOIN app.sales s ON s.id=d.sale_id LEFT JOIN app.buyers b ON b.id=s.buyer_id WHERE d.coupon_id=NEW.coupon_id AND __CUENTA__;
              IF (max_total IS NOT NULL AND actual_total>=max_total) OR (max_user IS NOT NULL AND actual_user>=max_user) THEN RAISE EXCEPTION 'Coupon usage limit reached' USING ERRCODE='23514'; END IF;
             ELSIF NEW.promotion_id IS NOT NULL THEN
              SELECT max_uses,status,start_date::date,end_date::date INTO max_total,active_status,start_day,end_day FROM app.promotions WHERE id=NEW.promotion_id FOR UPDATE;
              IF NOT FOUND OR active_status IS DISTINCT FROM 1 OR (start_day IS NOT NULL AND CURRENT_DATE<start_day) OR (end_day IS NOT NULL AND CURRENT_DATE>end_day) THEN RAISE EXCEPTION 'Promotion inactive' USING ERRCODE='23514'; END IF;
              SELECT count(*) INTO actual_total FROM app.sale_discounts d JOIN app.sales s ON s.id=d.sale_id WHERE d.promotion_id=NEW.promotion_id AND __CUENTA__;
              IF max_total IS NOT NULL AND actual_total>=max_total THEN RAISE EXCEPTION 'Promotion limit reached' USING ERRCODE='23514'; END IF;
             END IF;
             RETURN NEW;
            END;
            $$;
            CREATE OR REPLACE VIEW app.v_coupon_usage WITH (security_invoker=true) AS
            SELECT c.id AS coupon_id,c.code,c.max_uses,count(d.id) FILTER (WHERE __CUENTA__) AS reserved_or_used FROM app.coupons c LEFT JOIN app.sale_discounts d ON d.coupon_id=c.id LEFT JOIN app.sales s ON s.id=d.sale_id GROUP BY c.id;
            SQL);
    }
};

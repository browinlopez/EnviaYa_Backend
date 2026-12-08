<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // ADR-007 §1: un despachado vuelve a «listo» solo si su asignación se cerró devolviéndolo.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.delivery_events DROP CONSTRAINT ck_delivery_events_type;
            ALTER TABLE app.delivery_events ADD CONSTRAINT ck_delivery_events_type CHECK (event_type = ANY (ARRAY['assigned'::text, 'accepted'::text, 'picked_up'::text, 'arrived'::text, 'delivered'::text, 'failed'::text, 'cancelled'::text, 'returned_to_store'::text]));

            CREATE OR REPLACE FUNCTION app.guard_fulfillment() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE sid bigint; st text; kind text;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Fulfillment is historical; cancel it' USING ERRCODE='23514'; END IF;
             SELECT status,fulfillment_type INTO st,kind FROM app.sales WHERE id=NEW.sale_id FOR UPDATE;
             IF NOT FOUND OR st IN ('completed','cancelled') OR kind<>NEW.type THEN RAISE EXCEPTION 'Fulfillment sale is invalid' USING ERRCODE='23514'; END IF;
             IF TG_OP='INSERT' THEN IF NEW.status<>'pending' THEN RAISE EXCEPTION 'Start a pending fulfillment' USING ERRCODE='23514'; END IF; RETURN NEW; END IF;
             IF NEW.sale_id<>OLD.sale_id OR NEW.business_id<>OLD.business_id OR NEW.type<>OLD.type OR OLD.status IN ('fulfilled','cancelled','failed') THEN RAISE EXCEPTION 'Terminal fulfillment or identity change' USING ERRCODE='23514'; END IF;
             -- ADR-007 §1: la última asignación terminó devuelta a la tienda, con su evento, y no queda otra viva.
             IF OLD.status='dispatched' AND NEW.status='ready' THEN
              IF NEW.dispatched_at IS NOT NULL OR EXISTS (SELECT 1 FROM app.delivery_assignments a WHERE a.sale_id=NEW.sale_id AND a.ended_at IS NULL)
                 OR NOT EXISTS (SELECT 1 FROM app.delivery_assignments a JOIN app.delivery_events e ON e.delivery_assignment_id=a.id
                   WHERE a.id=(SELECT max(x.id) FROM app.delivery_assignments x WHERE x.sale_id=NEW.sale_id)
                   AND a.end_reason='returned_to_store' AND e.event_type='returned_to_store')
              THEN RAISE EXCEPTION 'Only a dispatch returned to store goes back to ready' USING ERRCODE='23514'; END IF;
             ELSIF NEW.status<>OLD.status AND NOT ((OLD.status='pending' AND NEW.status IN ('ready','failed','cancelled')) OR (OLD.status='ready' AND NEW.status IN ('dispatched','fulfilled','failed','cancelled')) OR (OLD.status='dispatched' AND NEW.status IN ('arrived','fulfilled','failed','cancelled')) OR (OLD.status='arrived' AND NEW.status IN ('fulfilled','failed','cancelled'))) THEN RAISE EXCEPTION 'Invalid fulfillment transition' USING ERRCODE='23514'; END IF;
             IF NEW.status IN ('ready','dispatched','arrived','fulfilled') AND st<>'confirmed' THEN RAISE EXCEPTION 'Confirm sale before fulfillment' USING ERRCODE='23514'; END IF;
             IF NEW.type='pickup' AND NEW.status IN ('dispatched','arrived') THEN RAISE EXCEPTION 'Pickup has no dispatch' USING ERRCODE='23514'; END IF;
             IF NEW.type='delivery' AND NEW.status='fulfilled' AND NOT EXISTS (SELECT 1 FROM app.delivery_assignments a JOIN app.delivery_events e ON e.delivery_assignment_id=a.id WHERE a.sale_id=NEW.sale_id AND e.event_type='delivered') THEN RAISE EXCEPTION 'Delivery requires delivered event' USING ERRCODE='23514'; END IF;
             RETURN NEW;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.guard_fulfillment() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE sid bigint; st text; kind text;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Fulfillment is historical; cancel it' USING ERRCODE='23514'; END IF;
             SELECT status,fulfillment_type INTO st,kind FROM app.sales WHERE id=NEW.sale_id FOR UPDATE;
             IF NOT FOUND OR st IN ('completed','cancelled') OR kind<>NEW.type THEN RAISE EXCEPTION 'Fulfillment sale is invalid' USING ERRCODE='23514'; END IF;
             IF TG_OP='INSERT' THEN IF NEW.status<>'pending' THEN RAISE EXCEPTION 'Start a pending fulfillment' USING ERRCODE='23514'; END IF; RETURN NEW; END IF;
             IF NEW.sale_id<>OLD.sale_id OR NEW.business_id<>OLD.business_id OR NEW.type<>OLD.type OR OLD.status IN ('fulfilled','cancelled','failed') THEN RAISE EXCEPTION 'Terminal fulfillment or identity change' USING ERRCODE='23514'; END IF;
             IF NEW.status<>OLD.status AND NOT ((OLD.status='pending' AND NEW.status IN ('ready','failed','cancelled')) OR (OLD.status='ready' AND NEW.status IN ('dispatched','fulfilled','failed','cancelled')) OR (OLD.status='dispatched' AND NEW.status IN ('arrived','fulfilled','failed','cancelled')) OR (OLD.status='arrived' AND NEW.status IN ('fulfilled','failed','cancelled'))) THEN RAISE EXCEPTION 'Invalid fulfillment transition' USING ERRCODE='23514'; END IF;
             IF NEW.status IN ('ready','dispatched','arrived','fulfilled') AND st<>'confirmed' THEN RAISE EXCEPTION 'Confirm sale before fulfillment' USING ERRCODE='23514'; END IF;
             IF NEW.type='pickup' AND NEW.status IN ('dispatched','arrived') THEN RAISE EXCEPTION 'Pickup has no dispatch' USING ERRCODE='23514'; END IF;
             IF NEW.type='delivery' AND NEW.status='fulfilled' AND NOT EXISTS (SELECT 1 FROM app.delivery_assignments a JOIN app.delivery_events e ON e.delivery_assignment_id=a.id WHERE a.sale_id=NEW.sale_id AND e.event_type='delivered') THEN RAISE EXCEPTION 'Delivery requires delivered event' USING ERRCODE='23514'; END IF;
             RETURN NEW;
            END;
            $$;

            ALTER TABLE app.delivery_events DROP CONSTRAINT ck_delivery_events_type;
            ALTER TABLE app.delivery_events ADD CONSTRAINT ck_delivery_events_type CHECK (event_type = ANY (ARRAY['assigned'::text, 'accepted'::text, 'picked_up'::text, 'arrived'::text, 'delivered'::text, 'failed'::text, 'cancelled'::text]));
            SQL);
    }
};
